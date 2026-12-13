#!/bin/sh
# Matched benchmark: fresh private WordPress and MariaDB for each version.
# No published ports, host mounts, external tokens or live site traffic.
set -eu
umask 077
cd "$(dirname "$0")/.."
sha="$(git rev-parse HEAD)"
test "$sha" = "${GITHUB_SHA:-$sha}"
legacy='991cf64024eb75c9bc0a9760869424a7055a2d49'
test "$(git -C .qa-legacy rev-parse HEAD)" = "$legacy"
tmp="$(mktemp -d)"
suffix="$(python3 -c 'import secrets;print(secrets.token_hex(8))')"
prefix="wa-compare-$suffix"
cleanup() {
  status=$?
  trap - 0
  set +e
  bad=0
  for variant in old new; do
    for c in "$prefix-$variant-wp" "$prefix-$variant-db"; do
      if docker container inspect "$c" >/dev/null 2>&1; then docker rm -f "$c" >/dev/null || bad=1; fi
    done
    for v in "$prefix-$variant-wpdata" "$prefix-$variant-dbdata"; do
      if docker volume inspect "$v" >/dev/null 2>&1; then docker volume rm "$v" >/dev/null || bad=1; fi
    done
    n="$prefix-$variant-net"
    if docker network inspect "$n" >/dev/null 2>&1; then docker network rm "$n" >/dev/null || bad=1; fi
  done
  rm -rf -- "$tmp" || bad=1
  if [ "$bad" -ne 0 ]; then echo COMPARISON_CLEANUP_FAIL; exit 1; fi
  echo COMPARISON_CLEANUP_PASS
  exit "$status"
}
trap cleanup 0
trap 'exit 130' INT
trap 'exit 143' TERM
wpimage='wordpress@sha256:5514072bf6fadd563e98959724880fbc0afb99455a8644e878d373aabf7706d5'
dbimage='mariadb:11.4.14'
docker pull "$wpimage"
docker pull "$dbimage"
# Genuine TLS with the same temporary private trust anchor for both sites.
openssl req -x509 -nodes -newkey rsa:2048 -sha256 -days 1 \
  -subj '/CN=qa.invalid' -addext 'subjectAltName=DNS:qa.invalid' \
  -keyout "$tmp/qa.key" -out "$tmp/qa.crt" >/dev/null 2>&1
cat >"$tmp/qa-ssl.conf" <<'CONF'
<VirtualHost *:443>
 ServerName qa.invalid
 DocumentRoot /var/www/html
 SSLEngine on
 SSLCertificateFile /etc/ssl/certs/wa-qa.crt
 SSLCertificateKeyFile /etc/ssl/private/wa-qa.key
 <Directory /var/www/html>
   AllowOverride All
   Require all granted
 </Directory>
</VirtualHost>
CONF
mkdir "$tmp/old"
git -C .qa-legacy archive "$legacy" plugin/wordpressconnector | tar -xf - -C "$tmp/old"
python3 scripts/build-candidate.py --ref "$sha" --output-dir "$tmp/new"
archive="$(find "$tmp/new" -maxdepth 1 -name '*.zip' -type f -print)"
test -f "$archive"
python3 - "$archive" "$tmp/new" <<'PY'
import sys, zipfile
with zipfile.ZipFile(sys.argv[1]) as z:
    z.extractall(sys.argv[2])
PY
printf 'COMPARISON_SOURCES old=%s new=%s\n' "$legacy" "$sha"
for variant in old new; do
  net="$prefix-$variant-net"; db="$prefix-$variant-db"; wp="$prefix-$variant-wp"
  dbvol="$prefix-$variant-dbdata"; wpvol="$prefix-$variant-wpdata"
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
    -e "WORDPRESS_DB_PASSWORD=$password" \
    -e "WORDPRESS_CONFIG_EXTRA=define('DISABLE_WP_CRON',true); define('WP_HTTP_BLOCK_EXTERNAL',true);" \
    "$wpimage" >/dev/null
  unset password root_password
  ready=0
  for attempt in $(seq 1 60); do
    if docker exec "$db" healthcheck.sh --connect --innodb_initialized >/dev/null 2>&1 &&
       docker exec "$wp" test -f /var/www/html/wp-config.php; then ready=1; break; fi
    sleep 2
  done
  test "$ready" = 1
  docker cp "$tmp/qa.crt" "$wp:/etc/ssl/certs/wa-qa.crt"
  docker cp "$tmp/qa.key" "$wp:/etc/ssl/private/wa-qa.key"
  docker cp "$tmp/qa-ssl.conf" "$wp:/etc/apache2/sites-available/wa-qa-ssl.conf"
  docker exec "$wp" sh -c 'chmod 644 /etc/ssl/certs/wa-qa.crt; chmod 600 /etc/ssl/private/wa-qa.key; a2enmod ssl >/dev/null; a2ensite wa-qa-ssl >/dev/null; apache2ctl configtest; apache2ctl graceful'
  docker exec -i -u www-data "$wp" php <<'PHP'
<?php
define('WP_INSTALLING',true);
$_SERVER['HTTP_HOST']='qa.invalid';$_SERVER['REQUEST_URI']='/';$_SERVER['HTTPS']='on';$_SERVER['REMOTE_ADDR']='127.0.0.1';
require '/var/www/html/wp-load.php';
require_once ABSPATH.'wp-admin/includes/upgrade.php';
add_filter('pre_wp_mail','__return_true');
if(is_blog_installed())exit(3);
wp_install('Webactueel Docker QA','waqa','qa@example.invalid',false,'',wp_generate_password(32,true,true));
update_option('home','https://qa.invalid');update_option('siteurl','https://qa.invalid');
global $wpdb;
if([get_bloginfo('version'),PHP_VERSION,$wpdb->db_version()]!==['7.1.5','8.3.37','11.4.14'])exit(4);
PHP
  if [ "$variant" = old ]; then
    slug='wordpressconnector'; plugin='wordpressconnector/wordpressconnector.php'
    docker cp "$tmp/old/plugin/$slug" "$wp:/var/www/html/wp-content/plugins/"
  else
    slug='webactueel-mcp'; plugin='webactueel-mcp/cowboy-mcp.php'
    docker cp "$tmp/new/$slug" "$wp:/var/www/html/wp-content/plugins/"
  fi
  docker exec "$wp" chown -R www-data:www-data "/var/www/html/wp-content/plugins/$slug"
  docker cp tests/docker/connector-comparison.php "$wp:/tmp/wa-connector-comparison.php"
  docker exec "$wp" chmod 644 /tmp/wa-connector-comparison.php
  docker exec -i -u www-data -e WEBACTUEEL_DOCKER_QA=1 -e "QA_PLUGIN=$plugin" "$wp" php <<'PHP'
<?php
$_SERVER['HTTP_HOST']='qa.invalid';$_SERVER['REQUEST_URI']='/';$_SERVER['HTTPS']='on';$_SERVER['REMOTE_ADDR']='127.0.0.1';
require '/var/www/html/wp-load.php';
require_once ABSPATH.'wp-admin/includes/plugin.php';
if(getenv('WEBACTUEEL_DOCKER_QA')!=='1'||get_bloginfo('name')!=='Webactueel Docker QA'||home_url()!=='https://qa.invalid'||DB_NAME!=='waqa'||is_multisite())exit(3);
wp_set_current_user(1);
add_filter('pre_wp_mail','__return_true');
$p=getenv('QA_PLUGIN');
if(!in_array($p,['wordpressconnector/wordpressconnector.php','webactueel-mcp/cowboy-mcp.php'],true))exit(4);
$r=activate_plugin($p);
if(is_wp_error($r)||!is_plugin_active($p))exit(5);
echo 'COMPARISON_ACTIVATE_PASS '.$p.PHP_EOL;
PHP
  docker exec -e WEBACTUEEL_DOCKER_QA=1 -u www-data "$wp" php /tmp/wa-connector-comparison.php "$variant" | tee "$tmp/$variant.log"
  # Shell pipeline may hide a nonzero PHP exit; require a terminal proof marker.
  grep -qx 'COMPARISON_VARIANT_PASS' "$tmp/$variant.log"
  docker rm -f "$wp" "$db" >/dev/null
  docker volume rm "$wpvol" "$dbvol" >/dev/null
  docker network rm "$net" >/dev/null
done
python3 - "$tmp/old.log" "$tmp/new.log" <<'PY'
import json, pathlib, sys
def result(path):
    lines = pathlib.Path(path).read_text().splitlines()
    r = [json.loads(line.removeprefix('COMPARISON_RESULT ')) for line in lines if line.startswith('COMPARISON_RESULT ')]
    assert len(r) == 1
    return r[0]
old, new = map(result, sys.argv[1:])
assert old['variant'] == 'old' and new['variant'] == 'new'
assert old['runtime'] == new['runtime'] and old['fixture_sha256'] == new['fixture_sha256']
assert old['sample_count'] == new['sample_count'] == 20
assert old['entrypoint_count'] == 3 and new['entrypoint_count'] == 2
assert new['catalog_count'] > new['entrypoint_count']
assert old['min_request_gap_ms'] == new['min_request_gap_ms'] == 600
assert old['anonymous_denied'] and new['anonymous_denied']
assert old['fixture_unchanged'] and new['fixture_unchanged']
assert new['id_sort'] == {'ASC':True,'DESC':True}
assert set(old['id_sort']) == {'ASC','DESC'}
assert set(old['metrics']) == set(new['metrics'])
metrics = {}
for name in old['metrics']:
    a, b = old['metrics'][name], new['metrics'][name]
    assert a['success'] == b['success'] == 20
    metrics[name] = {'old': a, 'new': b, 'new_vs_old_p50_ratio': round(b['p50_ms']/a['p50_ms'], 3)}
print('COMPARISON_MATCHED_RESULT', json.dumps({'runtime':old['runtime'],'fixture_pages':20,'id_sort_regression':{'old':old['id_sort'],'new':new['id_sort']},'list_order':'date DESC, unique dates opposite insertion IDs','samples_per_operation_per_version':20,'min_request_gap_ms':600,'metrics':metrics,'catalog_counts':{'old_semantic_actions':old['catalog_count'],'new_semantic_tools':new['catalog_count']},'entrypoint_counts':{'old':old['entrypoint_count'],'new':new['entrypoint_count']},'profile':'documented client routes; catalog resource plus cowboy_run','authentication':{'old':'WordPress application password over TLS','new':'native Connector bearer over TLS'},'frontend_cache':'not_tested','external_oauth':'not_tested','provider_parity':'not_tested','note':'Different API payloads, counts, auth mechanisms and sequential order; no claim of equivalent coverage or live hosting performance.'},separators=(',',':')))
def batch_result(path):
    lines = pathlib.Path(path).read_text().splitlines()
    r = [json.loads(line.removeprefix('COMPARISON_READ_BATCH_RESULT ')) for line in lines if line.startswith('COMPARISON_READ_BATCH_RESULT ')]
    assert len(r) == 1
    return r[0]
old_batch, new_batch = map(batch_result, sys.argv[1:])
assert old_batch['variant'] == 'old' and new_batch['variant'] == 'new'
assert old_batch['operations_per_sample'] == new_batch['operations_per_sample'] == 20
assert old_batch['samples'] == new_batch['samples'] == 5
assert old_batch['fixture_unchanged'] and new_batch['fixture_unchanged']
assert old_batch['metrics']['batch']['requests'] == new_batch['metrics']['batch']['requests'] == 1
assert old_batch['metrics']['sequential_20']['requests'] == new_batch['metrics']['sequential_20']['requests'] == 20
batch_metrics = {}
for variant, result in [('old',old_batch),('new',new_batch)]:
    m = result['metrics']
    batch_metrics[variant] = m
    assert m['batch']['p50_request_ms'] > 0 and m['sequential_20']['p50_sum_request_ms'] > 0
    assert m['batch']['p50_elapsed_ms'] > 0 and m['sequential_20']['p50_elapsed_ms'] > 0
print('COMPARISON_READ_BATCH_MATCHED', json.dumps({
    'operations_per_sample':20,'samples':5,'min_request_gap_ms':600,
    'metrics':batch_metrics,
    'new_batch_vs_sequential':{
      'request_count_reduction':20,
      'server_request_time_ratio':round(new_batch['metrics']['batch']['p50_request_ms']/new_batch['metrics']['sequential_20']['p50_sum_request_ms'],3),
      'end_to_end_time_ratio':round(new_batch['metrics']['batch']['p50_elapsed_ms']/new_batch['metrics']['sequential_20']['p50_elapsed_ms'],3)
    },
    'note':'One MCP request carrying 20 read leaves versus 20 separate HTTPS MCP requests. Response projections differ: new batch intentionally omits metadata and author fields. Timings are local disposable Docker HTTPS, not hosted SLA.'
},separators=(',',':')))
print('COMPARISON_PASS')
PY
