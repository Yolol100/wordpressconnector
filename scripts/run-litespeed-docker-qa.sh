#!/bin/sh
# Disposable GitHub runner only; no published ports, host mounts, account data or external calls from the test site.
set -eu
umask 077
cd "$(dirname "$0")/.."
sha="$(git rev-parse HEAD)"
test "$sha" = "$GITHUB_SHA"
tmp="$(mktemp -d)"
prefix="wa-lsqa-$(python3 -c 'import secrets;print(secrets.token_hex(8))')"
net="$prefix-net"; db="$prefix-db"; ols="$prefix-ols"; core="$prefix-core"; dbvol="$prefix-dbdata"
cleanup(){
 status=$?; trap - 0; set +e; bad=0
 for c in "$ols" "$db" "$core"; do
  if docker container inspect "$c" >/dev/null 2>&1; then docker rm -fv "$c" >/dev/null || bad=1; fi
 done
 if docker volume inspect "$dbvol" >/dev/null 2>&1; then docker volume rm "$dbvol" >/dev/null || bad=1; fi
 if docker network inspect "$net" >/dev/null 2>&1; then docker network rm "$net" >/dev/null || bad=1; fi
 rm -rf -- "$tmp" || bad=1
 if [ "$bad" -ne 0 ]; then echo LITESPEED_CLEANUP_FAIL; exit 1; fi
 echo LITESPEED_CLEANUP_PASS; exit "$status"
}
trap cleanup 0
trap 'exit 130' INT
trap 'exit 143' TERM
wpimage='wordpress@sha256:5514072bf6fadd563e98959724880fbc0afb99455a8644e878d373aabf7706d5'
olsimage='litespeedtech/openlitespeed:1.9.5-lsphp85'
dbimage='mariadb:11.4.14'
for img in "$wpimage" "$olsimage" "$dbimage"; do
 docker pull "$img"
 docker image inspect --format '{{json .RepoDigests}}' "$img"
done
mkdir "$tmp/providers" "$tmp/core"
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
download_published litespeed-cache 7.9.5
python3 scripts/build-candidate.py --ref "$sha" --output-dir "$tmp/package"
archive="$(find "$tmp/package" -maxdepth 1 -type f -name '*.zip' -print)"
test -f "$archive"
docker create --name "$core" --network none --entrypoint /bin/true "$wpimage" >/dev/null
docker cp "$core:/usr/src/wordpress/." "$tmp/core/"
docker rm -v "$core" >/dev/null
docker network create --internal "$net" >/dev/null
docker volume create "$dbvol" >/dev/null
pw="$(python3 -c 'import secrets;print(secrets.token_hex(24))')"
rootpw="$(python3 -c 'import secrets;print(secrets.token_hex(24))')"
adminpw="$(python3 -c 'import secrets;print(secrets.token_hex(24))')"
docker run -d --name "$db" --network "$net" --network-alias db \
 --mount "type=volume,source=$dbvol,target=/var/lib/mysql" \
 -e MARIADB_DATABASE=waqa -e MARIADB_USER=waqa \
 -e "MARIADB_PASSWORD=$pw" -e "MARIADB_ROOT_PASSWORD=$rootpw" "$dbimage" >/dev/null
docker run -d --name "$ols" --network "$net" --network-alias qa.invalid "$olsimage" >/dev/null
ready=0
for attempt in $(seq 1 60); do
 if docker exec "$db" healthcheck.sh --connect --innodb_initialized >/dev/null 2>&1 && docker exec "$ols" test -d /var/www/vhosts/localhost/html; then ready=1; break; fi
 sleep 2
done
test "$ready" = 1
root=/var/www/vhosts/localhost/html
docker exec "$ols" sh -c 'rm -f /var/www/vhosts/localhost/html/index.html; test -f /usr/bin/wp; php -r "exit(extension_loaded(\"mysqli\")&&extension_loaded(\"curl\")?0:1);"'
docker cp "$tmp/core/." "$ols:$root/"
wp(){ docker exec "$ols" wp --allow-root --path="$root" --url=http://qa.invalid "$@"; }
wp config create --dbname=waqa --dbuser=waqa --dbpass="$pw" --dbhost=db:3306 --skip-check --quiet
wp config set DISABLE_WP_CRON true --raw --quiet
wp config set WP_HTTP_BLOCK_EXTERNAL true --raw --quiet
wp config set FS_METHOD direct --quiet
wp core install --url=http://qa.invalid --title='Webactueel LiteSpeed Docker QA' --admin_user=waqa --admin_password="$adminpw" --admin_email=qa@example.invalid --skip-email --quiet
unset pw rootpw adminpw
test "$(wp core version)" = '7.1.5'
echo LITESPEED_WP_INSTALL_PASS
docker cp "$archive" "$ols:/tmp/wa-candidate.zip"
test "$(sha256sum "$archive" | cut -d ' ' -f 1)" = "$(docker exec "$ols" sha256sum /tmp/wa-candidate.zip | cut -d ' ' -f 1)"
wp plugin install /tmp/wa-candidate.zip --activate --quiet
docker exec "$ols" rm -f /tmp/wa-candidate.zip
docker cp "$tmp/providers/litespeed-cache" "$ols:$root/wp-content/plugins/"
wp plugin activate litespeed-cache --quiet
wp rewrite structure '/%postname%/' --hard --quiet
docker exec -i "$ols" sh -c 'cat > /var/www/vhosts/localhost/html/.htaccess' <<'HT'
<IfModule LiteSpeed>
CacheLookup on
</IfModule>
# BEGIN WordPress
<IfModule mod_rewrite.c>
RewriteEngine On
RewriteBase /
RewriteRule ^index\.php$ - [L]
RewriteCond %{REQUEST_FILENAME} !-f
RewriteCond %{REQUEST_FILENAME} !-d
RewriteRule . /index.php [L]
</IfModule>
# END WordPress
HT
wp litespeed-option set cache 1
wp litespeed-option set cache-priv 0
wp litespeed-option set cache-rest 0
wp litespeed-option set guest 0
# Record native related-page purge policy, then disable only those additional
# scopes in this disposable strict-scope fixture. A production policy is not changed.
printf 'LITESPEED_DEFAULT_ALL_PAGES '; wp litespeed-option get purge-post_p
printf 'LITESPEED_DEFAULT_RECENT_POST_PAGES '; wp litespeed-option get purge-post_pwrp
wp litespeed-option set purge-post_p 0
wp litespeed-option set purge-post_pwrp 0
docker exec "$ols" chown -R 1000:1000 /var/www/vhosts/localhost
docker exec "$ols" sh -c 'grep -q "module cache" /usr/local/lsws/conf/httpd_config.conf && grep -qi "CacheLookup" /var/www/vhosts/localhost/html/.htaccess'
docker exec "$ols" /usr/local/lsws/bin/lswsctrl restart
docker cp tests/docker/litespeed-acceptance.php "$ols:/tmp/wa-litespeed-acceptance.php"
docker exec "$ols" chmod 644 /tmp/wa-litespeed-acceptance.php
ready=0
for attempt in $(seq 1 30); do
 if docker exec "$ols" curl -fsS --max-time 5 -H 'Host: qa.invalid' http://127.0.0.1/ -o /dev/null; then ready=1; break; fi
 sleep 2
done
test "$ready" = 1
docker exec -e WEBACTUEEL_LITESPEED_QA=1 -u 1000:1000 "$ols" php /tmp/wa-litespeed-acceptance.php
echo LITESPEED_QA_PASS
