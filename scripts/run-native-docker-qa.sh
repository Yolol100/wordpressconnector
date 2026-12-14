#!/bin/sh
# Dedicated disposable QA runner only; no published ports, host mounts or production credentials.
set -eu
umask 077
cd "$(dirname "$0")/.."
sha="$(git rev-parse HEAD)"
if [ -n "${GITHUB_SHA:-}" ] && [ "$sha" != "$GITHUB_SHA" ]; then
  echo "Checkout SHA mismatch" >&2; exit 1
fi
qa_profile="${WA_QA_PROFILE:-native}"
case "$qa_profile" in native|browser|matrix|provider-reads) ;; *) exit 2;; esac
printf 'NATIVE_QA_SHA=%s profile=%s\n' "$sha" "$qa_profile"
command -v docker >/dev/null
command -v curl >/dev/null
command -v python3 >/dev/null
docker info --format '{{.ServerVersion}}'
tmp="$(mktemp -d)"
suffix="$(python3 -c 'import secrets;print(secrets.token_hex(8))')"
prefix="wa-native-qa-$suffix"
net="$prefix-net"; db="$prefix-db"; wp="$prefix-wp"; browser="$prefix-browser"
dbvol="$prefix-dbdata"; wpvol="$prefix-wpdata"
cleanup() {
  status=$?
  trap - 0
  set +e
  bad=0
  for c in "$browser" "$wp" "$db"; do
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
expected_wp='7.1.5'; expected_php='8.3.37'; network_mode=single
if [ "$qa_profile" = matrix ]; then
  case "${WA_MATRIX_CASE:-}" in
    wp62-php80) wpimage='wordpress:6.2.2-php8.0-apache'; expected_wp='6.2.2'; expected_php='8.0';;
    wp69-php82) wpimage='wordpress:6.9.4-php8.2-apache'; expected_wp='6.9.4'; expected_php='8.2';;
    wp71-php84) wpimage='wordpress:7.1.5-php8.4-apache'; expected_php='8.4';;
    wp71-php85) wpimage='wordpress:7.1.5-php8.5-apache'; expected_php='8.5';;
    wp72-php86) wpimage='wordpress:7.2.0-php8.6-apache'; expected_wp='7.2.0'; expected_php='8.6';;
    multisite) network_mode=multi;;
    *) exit 2;;
  esac
fi
docker pull "$wpimage"
docker pull "$dbimage"
docker image inspect --format '{{json .RepoDigests}}' "$wpimage" "$dbimage"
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
if [ "$qa_profile" = native ] || [ "$qa_profile" = browser ]; then
  download elementor 4.4.3 f4132615ab68a50dcda3f00cbb0bde8b14e4fa70928710765b98bc1a5b0443fb
fi
if [ "$qa_profile" = native ]; then
  download woocommerce 11.3.2 fc14c4f29b37ce23074bddd243784dcffdd4f991cfe87c24c2a5ff3278881455
  download advanced-custom-fields 6.8.13 81a98b039075068324a794350c4272334526e0c2972a6892e89941c13f24bdae
elif [ "$qa_profile" = browser ]; then
  # Exact matching public Playwright browser image/package, test-only.
  browserimage='mcr.microsoft.com/playwright:v1.66.0-noble'
  docker pull "$browserimage"
  mkdir "$tmp/browser"
  npm install --prefix "$tmp/browser" --ignore-scripts --no-audit --no-fund --save-exact playwright-core@1.66.0
fi
# Verify exact published provider files using the official SHA-256 inventory.
download_published() {
  slug="$1"; version="$2"; archive="$tmp/$slug.zip"
  printf 'PROVIDER_DOWNLOAD_PINNED_RELEASE %s %s\n' "$slug" "$version"
  curl --silent --show-error --fail --location --proto '=https' --proto-redir '=https' \
    --connect-timeout 15 --max-time 120 --output "$archive" \
    "https://downloads.wordpress.org/plugin/$slug.$version.zip"
  curl --silent --show-error --fail --location --proto '=https' --proto-redir '=https' \
    --connect-timeout 15 --max-time 120 --output "$tmp/$slug-checksums.json" \
    "https://downloads.wordpress.org/plugin-checksums/$slug/$version.json"
  python3 - "$archive" "$tmp/$slug-checksums.json" "$tmp/providers" "$slug" <<'PY'
import hashlib, json, pathlib, stat, sys, zipfile
archive, checksums, destination, slug = sys.argv[1:]
expected = json.loads(pathlib.Path(checksums).read_text())['files']
seen = set(); paths = set(); total = 0
with zipfile.ZipFile(archive) as z:
    for member in z.infolist():
        p = pathlib.PurePosixPath(member.filename)
        if (not p.parts or p.parts[0] != slug or p.is_absolute()
                or '..' in p.parts or '\\' in member.filename or stat.S_ISLNK(member.external_attr >> 16)
                or str(p) in paths):
            raise SystemExit('Unsafe or duplicate provider archive member')
        paths.add(str(p))
        if member.is_dir(): continue
        name = '/'.join(p.parts[1:])
        if not name or name in seen or name not in expected:
            raise SystemExit('Unexpected provider archive member')
        seen.add(name)
        total += member.file_size
        if total > 300 * 1024 * 1024:
            raise SystemExit('Provider archive size limit exceeded')
        digest = hashlib.sha256(z.read(member)).hexdigest()
        hashes = expected[name].get('sha256')
        if isinstance(hashes, str): hashes = [hashes]
        if not isinstance(hashes, list) or digest not in hashes:
            raise SystemExit('Provider published checksum mismatch: ' + slug)
    if seen != set(expected):
        raise SystemExit('Provider published inventory mismatch: ' + slug)
    z.extractall(destination)
print('PROVIDER_BYTES_PASS', slug, len(seen), hashlib.sha256(pathlib.Path(archive).read_bytes()).hexdigest())
PY
}
if [ "$qa_profile" = native ]; then
  download_published contact-form-7 6.1.7
  download_published updraftplus 1.26.17
  download_published redirection 5.10.1
  download_published w3-total-cache 2.11.1
elif [ "$qa_profile" = provider-reads ]; then
  case "${WA_PROVIDER_CASE:-}" in
    yoast) provider_slug=wordpress-seo; provider_version=29.0;;
    gtranslate) provider_slug=gtranslate; provider_version=5.0.2;;
    image-attributes) provider_slug=auto-image-attributes-from-filename-with-bulk-updater; provider_version=4.9.1;;
    ewww) provider_slug=ewww-image-optimizer; provider_version=8.9.4;;
    asset-cleanup) provider_slug=wp-asset-clean-up; provider_version=1.4.1.0;;
    *) exit 2;;
  esac
  download_published "$provider_slug" "$provider_version"
fi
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
docker run -d --name "$wp" --network "$net" --network-alias qa.invalid \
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
docker exec -i -u www-data -e "QA_EXPECTED_WP=$expected_wp" -e "QA_EXPECTED_PHP=$expected_php" "$wp" php <<'PHP'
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
$php=getenv('QA_EXPECTED_PHP');
$wp=getenv('QA_EXPECTED_WP');
// WordPress Core uses "7.2" for its zero patch release; its official Docker
// image tag is 7.2.0. Do not relax any nonzero patch identity.
$wpMatch=$actual[0]===$wp||($wp==='7.2.0'&&$actual[0]==='7.2');
if(!$wpMatch||!(PHP_VERSION===$php||str_starts_with(PHP_VERSION,$php.'.'))||$actual[2]!=='11.4.14'||!get_user_by('id',1))exit(1);
PHP
if [ "$network_mode" = multi ]; then
  docker exec -i -u www-data "$wp" php <<'PHP'
<?php
define('WP_INSTALLING_NETWORK',true);
$_SERVER['HTTP_HOST']='qa.invalid';$_SERVER['REQUEST_URI']='/';$_SERVER['REMOTE_ADDR']='127.0.0.1';
require '/var/www/html/wp-load.php';
require_once ABSPATH.'wp-admin/includes/upgrade.php';
if(is_multisite()||get_bloginfo('name')!=='Webactueel Docker QA'||DB_NAME!=='waqa'||home_url()!=='http://qa.invalid')exit(3);
wp_set_current_user(1);
// The native wp-admin/network.php sets these multisite table properties
// explicitly on the single-site bootstrap before install_network().
global $wpdb;
foreach($wpdb->tables('ms_global') as $table=>$prefixed)$wpdb->$table=$prefixed;
install_network();
foreach($wpdb->tables('ms_global') as $table=>$prefixed){
 $actual=$wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($prefixed)));
 if($actual!==$prefixed)throw new RuntimeException('Native network table creation failed');
}
$r=populate_network(1,'qa.invalid','qa@example.invalid','Webactueel Docker QA Network','/',false);
$network=$wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE domain=%s AND path=%s',$wpdb->site,'qa.invalid','/'));
$root=$wpdb->get_var($wpdb->prepare('SELECT blog_id FROM %i WHERE domain=%s AND path=%s',$wpdb->blogs,'qa.invalid','/'));
if(is_wp_error($r)||$r!==true||(int)$network!==1||(int)$root!==1||$wpdb->last_error!=='')throw new RuntimeException('Native network population did not create verified identity');
echo 'MATRIX_NETWORK_POPULATED'.PHP_EOL;
PHP
  docker exec -i -u 0 "$wp" php <<'PHP'
<?php
$file='/var/www/html/wp-config.php';
$old=file_get_contents($file);$marker="require_once ABSPATH . 'wp-settings.php';";
if(!is_string($old)||substr_count($old,$marker)!==1)exit(3);
$extra="define('WP_ALLOW_MULTISITE',true);\ndefine('MULTISITE',true);\ndefine('SUBDOMAIN_INSTALL',false);\ndefine('DOMAIN_CURRENT_SITE','qa.invalid');\ndefine('PATH_CURRENT_SITE','/');\ndefine('SITE_ID_CURRENT_SITE',1);\ndefine('BLOG_ID_CURRENT_SITE',1);\ndefine('DISABLE_WP_CRON',true);\n";
$new=str_replace($marker,$extra.$marker,$old);
if(file_put_contents($file,$new)!==strlen($new))exit(4);
PHP
  docker exec -i -u www-data "$wp" sh -c 'cat > /var/www/html/.htaccess' <<'HT'
RewriteEngine On
RewriteRule ^index\.php$ - [L]
RewriteRule ^([_0-9a-zA-Z-]+/)?wp-admin$ $1wp-admin/ [R=301,L]
RewriteCond %{REQUEST_FILENAME} -f [OR]
RewriteCond %{REQUEST_FILENAME} -d
RewriteRule ^ - [L]
RewriteRule ^([_0-9a-zA-Z-]+/)?(wp-(content|admin|includes).*) $2 [L]
RewriteRule ^([_0-9a-zA-Z-]+/)?(.*\.php)$ $2 [L]
RewriteRule . index.php [L]
HT
  docker exec -i -u www-data "$wp" php <<'PHP'
<?php
$_SERVER['HTTP_HOST']='qa.invalid';$_SERVER['REQUEST_URI']='/';$_SERVER['REMOTE_ADDR']='127.0.0.1';
require '/var/www/html/wp-load.php';
if(!is_multisite()||get_current_blog_id()!==1||!is_super_admin(1)||DB_NAME!=='waqa')exit(3);
wp_set_current_user(1);add_filter('pre_wp_mail','__return_true');
$id=wp_insert_site(['domain'=>'qa.invalid','path'=>'/qa-child/','network_id'=>1,'user_id'=>1,'title'=>'Webactueel Docker QA child','public'=>0]);
if(is_wp_error($id)||!$id||!wp_is_site_initialized($id))throw new RuntimeException('Child site creation failed');
echo 'MATRIX_MULTISITE_CREATED '.(int)$id.PHP_EOL;
PHP
fi
# Build twice from the exact Git commit; byte-identical archive and manifest.
python3 scripts/build-candidate.py --ref "$sha" --output-dir "$tmp/package-a"
python3 scripts/build-candidate.py --ref "$sha" --output-dir "$tmp/package-b"
archive="$(find "$tmp/package-a" -maxdepth 1 -type f -name '*.zip' -print)"
test -f "$archive"
cmp "$archive" "$tmp/package-b/$(basename "$archive")"
cmp "$tmp/package-a/manifest.json" "$tmp/package-b/manifest.json"
echo 'CANDIDATE_REPRODUCIBLE_PASS'
expected="$(sha256sum "$archive" | cut -d ' ' -f 1)"
docker cp "$archive" "$wp:/tmp/webactueel-candidate.zip"
docker exec "$wp" chown www-data:www-data /tmp/webactueel-candidate.zip
docker exec "$wp" chmod 600 /tmp/webactueel-candidate.zip
actual="$(docker exec "$wp" sha256sum /tmp/webactueel-candidate.zip | cut -d ' ' -f 1)"
test "$actual" = "$expected"
# Native WordPress installer, not a direct source copy.
docker exec -i -u www-data "$wp" php <<'PHP'
<?php
$_SERVER['HTTP_HOST']='qa.invalid';$_SERVER['REQUEST_URI']='/';$_SERVER['REMOTE_ADDR']='127.0.0.1';
require '/var/www/html/wp-load.php';
if(get_bloginfo('name')!=='Webactueel Docker QA'||wp_parse_url(home_url(),PHP_URL_HOST)!=='qa.invalid')exit(3);
wp_set_current_user(1);
define('FS_METHOD','direct');
require_once ABSPATH.'wp-admin/includes/admin.php';
require_once ABSPATH.'wp-admin/includes/class-wp-upgrader.php';
if(is_dir(WP_PLUGIN_DIR.'/webactueel-mcp'))exit(4);
$skin=new Automatic_Upgrader_Skin();
$upgrader=new Plugin_Upgrader($skin);
$result=$upgrader->install('/tmp/webactueel-candidate.zip');
if(is_wp_error($result)||$result!==true||$upgrader->plugin_info()!=='webactueel-mcp/cowboy-mcp.php') {
    fwrite(STDERR,"Candidate install failed\n");exit(1);
}
$plugin=WP_PLUGIN_DIR.'/webactueel-mcp/cowboy-mcp.php';
$info=get_plugin_data($plugin,false,false);
if(($info['Version']??'')!=='1.7.11-dev.2'||($info['UpdateURI']??'')!=='https://github.com/Yolol100/wordpressconnector'||
   !is_file(dirname($plugin).'/LICENSE')||!is_file(dirname($plugin).'/NOTICE.md')||
   is_dir(dirname($plugin).'/tests')||is_dir(dirname($plugin).'/scripts')||is_dir(dirname($plugin).'/.git'))exit(5);
echo 'NATIVE_PACKAGE_INSTALL_PASS'.PHP_EOL;
PHP
# Compare every installed file to the archive manifest and reject extra entries.
docker cp "$tmp/package-a/manifest.json" "$wp:/tmp/wa-candidate-manifest.json"
docker exec "$wp" chown www-data:www-data /tmp/wa-candidate-manifest.json
docker exec "$wp" chmod 600 /tmp/wa-candidate-manifest.json
docker exec -i -u www-data "$wp" php <<'PHP'
<?php
$manifest=json_decode(file_get_contents('/tmp/wa-candidate-manifest.json'),true,512,JSON_THROW_ON_ERROR);
$root='/var/www/html/wp-content/plugins';
$expected=[];
foreach($manifest['files'] as $entry){
    $path=$root.'/'.$entry['path'];
    if(!is_file($path)||is_link($path)||filesize($path)!==$entry['bytes']||hash_file('sha256',$path)!==$entry['sha256'])exit(1);
    $expected[]=$path;
}
$actual=[];
$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/webactueel-mcp',FilesystemIterator::SKIP_DOTS));
foreach($it as $item){if(!$item->isFile()||$item->isLink())exit(1);$actual[]=$item->getPathname();}
sort($actual);sort($expected);
if($actual!==$expected)exit(1);
echo 'NATIVE_PACKAGE_BYTE_MATCH '.count($expected).PHP_EOL;
PHP
docker exec "$wp" rm -f /tmp/webactueel-candidate.zip /tmp/wa-candidate-manifest.json
# Test harness stays outside the installed plugin tree.
docker cp "$tmp/source/tests/docker" "$wp:/tmp/wa-native-qa-tests"
docker exec "$wp" chmod -R a+rX /tmp/wa-native-qa-tests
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
if [ "$qa_profile" = provider-reads ]; then
  docker cp "$tmp/providers/$provider_slug" "$wp:/var/www/html/wp-content/plugins/"
  docker exec "$wp" chown -R www-data:www-data "/var/www/html/wp-content/plugins/$provider_slug"
  plugin="$(docker exec -i -u www-data -e "QA_PROVIDER_SLUG=$provider_slug" -e "QA_PROVIDER_VERSION=$provider_version" "$wp" php <<'PHP'
<?php
$_SERVER['HTTP_HOST']='qa.invalid';$_SERVER['REQUEST_URI']='/';$_SERVER['REMOTE_ADDR']='127.0.0.1';
require '/var/www/html/wp-load.php';
require_once ABSPATH.'wp-admin/includes/plugin.php';
if(get_bloginfo('name')!=='Webactueel Docker QA'||DB_NAME!=='waqa'||is_multisite())exit(3);
$slug=getenv('QA_PROVIDER_SLUG');$version=getenv('QA_PROVIDER_VERSION');$matches=[];
foreach(get_plugins() as $file=>$data)if(str_starts_with($file,$slug.'/')&&($data['Version']??'')===$version)$matches[]=$file;
if(count($matches)!==1)exit(4);
echo $matches[0];
PHP
)"
  test -n "$plugin"
  activate "$plugin"
  docker exec -e WEBACTUEEL_DOCKER_QA=1 -e "WA_PROVIDER_CASE=$WA_PROVIDER_CASE" -e "WA_PROVIDER_WRITES=${WA_PROVIDER_WRITES:-0}" -e "WA_YOAST_GUARD_ONLY=${WA_YOAST_GUARD_ONLY:-0}" -e "QA_PROVIDER_VERSION=$provider_version" -u www-data "$wp" php /tmp/wa-native-qa-tests/provider-settings-contract.php
  echo NATIVE_PROVIDER_SETTINGS_QA_PASS
  exit 0
fi
if [ "$qa_profile" = matrix ]; then
  if [ "$network_mode" = multi ]; then
    docker exec -i -u www-data "$wp" php <<'PHP'
<?php
$_SERVER['HTTP_HOST']='qa.invalid';$_SERVER['REQUEST_URI']='/';$_SERVER['REMOTE_ADDR']='127.0.0.1';
require '/var/www/html/wp-load.php';
require_once ABSPATH.'wp-admin/includes/plugin.php';
if(!is_multisite()||get_bloginfo('name')!=='Webactueel Docker QA'||DB_NAME!=='waqa'||!is_super_admin(1))exit(3);
$child=get_site_by_path('qa.invalid','/qa-child/');
if(!$child||(string)$child->path!=='/qa-child/')exit(4);
switch_to_blog((int)$child->blog_id);
try{
 wp_set_current_user(1);
 $r=activate_plugin('webactueel-mcp/cowboy-mcp.php');
 if(is_wp_error($r)||!is_plugin_active('webactueel-mcp/cowboy-mcp.php'))exit(5);
 echo 'MATRIX_CHILD_ACTIVATION_PASS'.PHP_EOL;
}finally{restore_current_blog();}
PHP
  fi
  docker exec -e WEBACTUEEL_DOCKER_QA=1 -e "WA_MATRIX_CASE=$WA_MATRIX_CASE" -u www-data "$wp" php /tmp/wa-native-qa-tests/runtime-matrix-contract.php
  echo NATIVE_MATRIX_QA_PASS
  exit 0
fi
if [ "$qa_profile" = browser ]; then
  docker cp "$tmp/providers/elementor" "$wp:/var/www/html/wp-content/plugins/"
  docker exec "$wp" chown -R www-data:www-data /var/www/html/wp-content/plugins/elementor
  activate elementor/elementor.php
  docker exec -e WEBACTUEEL_DOCKER_QA=1 -u www-data "$wp" php /tmp/wa-native-qa-tests/browser-fixture.php prepare
  docker exec -e WEBACTUEEL_DOCKER_QA=1 -u www-data "$wp" php /tmp/wa-native-qa-tests/browser-fixture.php create >"$tmp/browser-fixture.json"
  test -s "$tmp/browser-fixture.json"
  docker run -d --name "$browser" --network "$net" --init --shm-size=512m --user pwuser --security-opt no-new-privileges --entrypoint sleep "$browserimage" 600 >/dev/null
  docker cp "$tmp/browser" "$browser:/tmp/wa-browser"
  docker cp "$tmp/source/tests/docker/browser-acceptance.cjs" "$browser:/tmp/wa-browser/browser-acceptance.cjs"
  docker exec -u 0 "$browser" chown -R pwuser:pwuser /tmp/wa-browser
  if ! docker exec -i -u pwuser "$browser" node /tmp/wa-browser/browser-acceptance.cjs <"$tmp/browser-fixture.json"; then
    # Only fatal classifications and plugin/core filename:line; never log
    # request URLs, authorization values, full PHP stack or fixture secrets.
    docker logs "$wp" 2>&1 | python3 -c 'import re,sys
for line in sys.stdin:
    if "PHP Fatal error" in line or "PHP Parse error" in line:
        kind=re.search(r"Uncaught (?:[A-Za-z_\\\\]+)",line)
        loc=re.search(r"(/var/www/html/(?:wp-content/plugins/[a-zA-Z0-9_./-]+|wp-includes/[a-zA-Z0-9_./-]+|wp-admin/[a-zA-Z0-9_./-]+))(?::| on line )(\d+)",line)
        print("BROWSER_PHP_FATAL",kind.group(0) if kind else "PHP error",loc.group(1)+":"+loc.group(2) if loc else "location unavailable")'
    exit 1
  fi
  echo BROWSER_QA_PASS
  exit 0
fi
run_contract() {
  contract="$1"; shift
  docker exec -e WEBACTUEEL_DOCKER_QA=1 -u www-data "$wp" php \
    "/tmp/wa-native-qa-tests/$contract.php" "$@"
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
# Enable the native V4 atomic feature only in this disposable site before a
# fresh PHP process. Do not change production configuration.
docker exec -i -u www-data "$wp" php <<'PHP'
<?php
$_SERVER['HTTP_HOST']='qa.invalid';$_SERVER['REQUEST_URI']='/';
require '/var/www/html/wp-load.php';
if(get_bloginfo('name')!=='Webactueel Docker QA'||wp_parse_url(home_url(),PHP_URL_HOST)!=='qa.invalid'||is_multisite())exit(3);
update_option('elementor_experiment-e_atomic_elements','active');
PHP
run_contract workflow-acceptance
run_contract concurrency-contract
docker cp "$tmp/providers/contact-form-7" "$wp:/var/www/html/wp-content/plugins/"
docker exec "$wp" chown -R www-data:www-data /var/www/html/wp-content/plugins/contact-form-7
activate contact-form-7/wp-contact-form-7.php
run_contract cf7-contract
docker cp "$tmp/providers/updraftplus" "$wp:/var/www/html/wp-content/plugins/"
docker exec "$wp" chown -R www-data:www-data /var/www/html/wp-content/plugins/updraftplus
activate updraftplus/updraftplus.php
run_contract updraft-contract
docker cp "$tmp/providers/redirection" "$wp:/var/www/html/wp-content/plugins/"
docker exec "$wp" chown -R www-data:www-data /var/www/html/wp-content/plugins/redirection
activate redirection/redirection.php
run_contract redirection-contract
run_contract checkpoint-acceptance
# Native version transitions between the pinned proven baseline and this candidate.
baseline_sha='9e801d906e86add8a18420f16ffe33c2834aab4f'
baseline_dir="$PWD/.qa-baseline"
test "$(git -C "$baseline_dir" rev-parse HEAD)" = "$baseline_sha"
python3 "$baseline_dir/scripts/build-candidate.py" --ref "$baseline_sha" --output-dir "$tmp/package-baseline"
baseline_archive="$(find "$tmp/package-baseline" -maxdepth 1 -type f -name '*.zip' -print)"
test -f "$baseline_archive"
package_qa() {
  docker exec -e WEBACTUEEL_DOCKER_QA=1 -u www-data "$wp" php /tmp/wa-native-qa-tests/package-upgrade-contract.php "$@"
}
verify_package() {
  local_manifest="$1"
  docker cp "$local_manifest" "$wp:/tmp/wa-package-transition-manifest.json"
  docker exec "$wp" chown www-data:www-data /tmp/wa-package-transition-manifest.json
  docker exec "$wp" chmod 600 /tmp/wa-package-transition-manifest.json
  docker exec -i -u www-data "$wp" php <<'PHP'
<?php
$m=json_decode(file_get_contents('/tmp/wa-package-transition-manifest.json'),true,512,JSON_THROW_ON_ERROR);
$root='/var/www/html/wp-content/plugins';$expected=[];$actual=[];
foreach($m['files'] as $e){$p=$root.'/'.$e['path'];if(!is_file($p)||is_link($p)||filesize($p)!==$e['bytes']||hash_file('sha256',$p)!==$e['sha256'])exit(1);$expected[]=$p;}
$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/webactueel-mcp',FilesystemIterator::SKIP_DOTS));
foreach($it as $item){if(!$item->isFile()||$item->isLink())exit(1);$actual[]=$item->getPathname();}
sort($actual);sort($expected);if($actual!==$expected)exit(1);
echo 'PACKAGE_TRANSITION_BYTES_PASS '.$m['version'].' '.count($expected).PHP_EOL;
PHP
  docker exec "$wp" rm -f /tmp/wa-package-transition-manifest.json
}
swap_package() {
  mode="$1"; target="$2"; local_archive="$3"; local_manifest="$4"
  sha_package="$(sha256sum "$local_archive" | cut -d ' ' -f 1)"
  docker cp "$local_archive" "$wp:/tmp/wa-package-update.zip"
  docker exec "$wp" chown www-data:www-data /tmp/wa-package-update.zip
  docker exec "$wp" chmod 600 /tmp/wa-package-update.zip
  docker exec -e WEBACTUEEL_DOCKER_QA=1 -e "WA_PACKAGE_SHA256=$sha_package" -u www-data "$wp" php \
    /tmp/wa-native-qa-tests/package-upgrade-contract.php "$mode" "$target"
  docker exec "$wp" rm -f /tmp/wa-package-update.zip
  package_qa verify "$target"
  verify_package "$local_manifest"
}
package_qa seed
# First restore the proven baseline, then update from it with WP's core upgrader.
swap_package rollback 1.7.11-dev.1 "$baseline_archive" "$tmp/package-baseline/manifest.json"
swap_package upgrade 1.7.11-dev.2 "$archive" "$tmp/package-a/manifest.json"
# Restore the exact old package following the update and reapply the candidate.
swap_package rollback 1.7.11-dev.1 "$baseline_archive" "$tmp/package-baseline/manifest.json"
swap_package upgrade 1.7.11-dev.2 "$archive" "$tmp/package-a/manifest.json"
package_qa cleanup
echo 'NATIVE_PACKAGE_TRANSITIONS_PASS'
# Last suite: provider config/drop-ins are confined to this disposable site.
docker cp "$tmp/providers/w3-total-cache" "$wp:/var/www/html/wp-content/plugins/"
docker exec "$wp" chown -R www-data:www-data /var/www/html/wp-content/plugins/w3-total-cache
activate w3-total-cache/w3-total-cache.php
run_contract w3tc-acceptance configure
run_contract w3tc-acceptance verify
echo 'NATIVE_QA_PASS'
