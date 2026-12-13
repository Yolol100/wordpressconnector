#!/bin/sh
# Dedicated disposable QA runner only; no published ports, host mounts or production credentials.
set -eu
umask 077
cd "$(dirname "$0")/.."
sha="$(git rev-parse HEAD)"
if [ -n "${GITHUB_SHA:-}" ] && [ "$sha" != "$GITHUB_SHA" ]; then
  echo "Checkout SHA mismatch" >&2; exit 1
fi
printf 'NATIVE_QA_SHA=%s\n' "$sha"
command -v docker >/dev/null
command -v curl >/dev/null
command -v python3 >/dev/null
docker info --format '{{.ServerVersion}}'
tmp="$(mktemp -d)"
suffix="$(python3 -c 'import secrets;print(secrets.token_hex(8))')"
prefix="wa-native-qa-$suffix"
net="$prefix-net"; db="$prefix-db"; wp="$prefix-wp"
dbvol="$prefix-dbdata"; wpvol="$prefix-wpdata"
cleanup() {
  status=$?
  trap - 0
  set +e
  bad=0
  for c in "$wp" "$db"; do
    if docker container inspect "$c" >/dev/null 2>&1; then
      docker rm -f "$c" >/dev/null || bad=1
    fi
  done
  for v in "$wpvol" "$dbvol"; do
    if docker volume inspect "$v" >/dev/null 2>&1; then
      docker volume rm "$v" >/dev/null || bad=1
    fi
  done
  if docker network inspect "$net" >/dev/null 2>&1; then
    docker network rm "$net" >/dev/null || bad=1
  fi
  rm -rf -- "$tmp" || bad=1
  if [ "$bad" -ne 0 ]; then echo 'NATIVE_QA_CLEANUP_FAIL' >&2; exit 1; fi
  echo 'NATIVE_QA_CLEANUP_PASS'
  exit "$status"
}
trap cleanup 0
trap 'exit 130' INT
trap 'exit 143' TERM
# WordPress and provider checksums from the historical native test; MariaDB exact patch tag (digest recorded by pull, version asserted below).
wpimage='wordpress@sha256:5514072bf6fadd563e98959724880fbc0afb99455a8644e878d373aabf7706d5'
dbimage='mariadb:11.4.14'
docker pull "$wpimage"
docker pull "$dbimage"
mkdir "$tmp/providers" "$tmp/source"
download() {
  slug="$1"; version="$2"; expected="$3"; archive="$tmp/$slug.zip"
  curl --silent --show-error --fail --location --proto '=https' --proto-redir '=https' \
    --connect-timeout 15 --max-time 120 --output "$archive" \
    "https://downloads.wordpress.org/plugin/$slug.$version.zip"
  printf '%s  %s\n' "$expected" "$archive" > "$tmp/checksum"
  sha256sum -c "$tmp/checksum"
  python3 - "$archive" "$tmp/providers" "$slug" <<'PY'
import pathlib, stat, sys, zipfile
archive, destination, slug = sys.argv[1:]
with zipfile.ZipFile(archive) as z:
    seen = set()
    total = 0
    for member in z.infolist():
        p = pathlib.PurePosixPath(member.filename)
        mode = member.external_attr >> 16
        if (not p.parts or p.parts[0] != slug or p.is_absolute()
                or ".." in p.parts or "\\" in member.filename
                or stat.S_ISLNK(mode) or str(p) in seen):
            raise SystemExit("Unsafe or duplicate provider archive member")
        seen.add(str(p))
        total += member.file_size
        if total > 300 * 1024 * 1024:
            raise SystemExit("Provider archive size limit exceeded")
    z.extractall(destination)
PY
}
download elementor 4.4.3 f4132615ab68a50dcda3f00cbb0bde8b14e4fa70928710765b98bc1a5b0443fb
download woocommerce 11.3.2 fc14c4f29b37ce23074bddd243784dcffdd4f991cfe87c24c2a5ff3278881455
download advanced-custom-fields 6.8.13 81a98b039075068324a794350c4272334526e0c2972a6892e89941c13f24bdae
git archive --output="$tmp/source.tar" "$sha"
tar -xf "$tmp/source.tar" -C "$tmp/source"
password="$(python3 -c 'import secrets;print(secrets.token_hex(24))')"
root_password="$(python3 -c 'import secrets;print(secrets.token_hex(24))')"
docker network create --internal "$net" >/dev/null
docker volume create "$dbvol" >/dev/null
docker volume create "$wpvol" >/dev/null
docker run -d --name "$db" --network "$net" --network-alias db \
  --mount "type=volume,source=$dbvol,target=/var/lib/mysql" \
  -e MARIADB_DATABASE=waqa -e MARIADB_USER=waqa \
  -e "MARIADB_PASSWORD=$password" -e "MARIADB_ROOT_PASSWORD=$root_password" \
  "$dbimage" >/dev/null
docker run -d --name "$wp" --network "$net" \
  --mount "type=volume,source=$wpvol,target=/var/www/html" \
  -e WORDPRESS_DB_HOST=db:3306 -e WORDPRESS_DB_NAME=waqa -e WORDPRESS_DB_USER=waqa \
  -e "WORDPRESS_DB_PASSWORD=$password" "$wpimage" >/dev/null
unset password root_password
ready=0
for attempt in $(seq 1 60); do
  if docker exec "$db" healthcheck.sh --connect --innodb_initialized >/dev/null 2>&1 &&
     docker exec "$wp" test -f /var/www/html/wp-config.php; then ready=1; break; fi
  sleep 2
done
test "$ready" = 1
docker exec -i -u www-data "$wp" php <<'PHP'
<?php
define('WP_INSTALLING',true);
$_SERVER['HTTP_HOST']='qa.invalid';
$_SERVER['REQUEST_URI']='/';
$_SERVER['REMOTE_ADDR']='127.0.0.1';
require '/var/www/html/wp-load.php';
require_once ABSPATH.'wp-admin/includes/upgrade.php';
add_filter('pre_wp_mail','__return_true');
if(is_blog_installed())throw new RuntimeException('Expected fresh database');
wp_install('Webactueel Docker QA','waqa','qa@example.invalid',false,'',wp_generate_password(32,true,true));
update_option('home','http://qa.invalid');
update_option('siteurl','http://qa.invalid');
global $wpdb;
$actual=[get_bloginfo('version'),PHP_VERSION,$wpdb->db_version()];
echo 'NATIVE_RUNTIME='.json_encode($actual,JSON_THROW_ON_ERROR).PHP_EOL;
if($actual!==['7.1.5','8.3.37','11.4.14']||!get_user_by('id',1))exit(1);
PHP
docker exec "$wp" mkdir -p /var/www/html/wp-content/plugins/webactueel-mcp
docker cp "$tmp/source/." "$wp:/var/www/html/wp-content/plugins/webactueel-mcp/"
docker exec "$wp" chown -R www-data:www-data /var/www/html/wp-content/plugins/webactueel-mcp
activate() {
  docker exec -i -u www-data -e "QA_PLUGIN=$1" "$wp" php <<'PHP'
<?php
$_SERVER['HTTP_HOST']='qa.invalid';$_SERVER['REQUEST_URI']='/';$_SERVER['REMOTE_ADDR']='127.0.0.1';
require '/var/www/html/wp-load.php';
require_once ABSPATH.'wp-admin/includes/plugin.php';
if(get_bloginfo('name')!=='Webactueel Docker QA'||wp_parse_url(home_url(),PHP_URL_HOST)!=='qa.invalid')exit(3);
wp_set_current_user(1);
add_filter('pre_wp_mail','__return_true');
$plugin=getenv('QA_PLUGIN');
$result=activate_plugin($plugin);
if(is_wp_error($result)||!is_plugin_active($plugin)){fwrite(STDERR,"Activation failed: ".$plugin.PHP_EOL);exit(1);}
echo 'ACTIVATION_PASS '.$plugin.PHP_EOL;
PHP
}
activate webactueel-mcp/cowboy-mcp.php
run_contract() {
  docker exec -e WEBACTUEEL_DOCKER_QA=1 -u www-data "$wp" php \
    "/var/www/html/wp-content/plugins/webactueel-mcp/tests/docker/$1.php"
}
run_contract native-contract
run_contract oauth-contract
for provider in elementor woocommerce advanced-custom-fields; do
  docker cp "$tmp/providers/$provider" "$wp:/var/www/html/wp-content/plugins/"
  docker exec "$wp" chown -R www-data:www-data "/var/www/html/wp-content/plugins/$provider"
done
activate elementor/elementor.php
activate woocommerce/woocommerce.php
activate advanced-custom-fields/acf.php
docker exec -i -u www-data "$wp" php <<'PHP'
<?php
$_SERVER['HTTP_HOST']='qa.invalid';$_SERVER['REQUEST_URI']='/';
require '/var/www/html/wp-load.php';
$actual=[defined('ELEMENTOR_VERSION')?ELEMENTOR_VERSION:null,defined('WC_VERSION')?WC_VERSION:null,defined('ACF_VERSION')?ACF_VERSION:null];
echo 'NATIVE_PROVIDERS='.json_encode($actual,JSON_THROW_ON_ERROR).PHP_EOL;
if($actual!==['4.4.3','11.3.2','6.8.13'])exit(1);
PHP
run_contract provider-contract
run_contract concurrency-contract
echo 'NATIVE_QA_PASS'
