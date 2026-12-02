#!/usr/bin/env bash
# Full files/database restore and native lifecycle regression for disposable CI only.
# No production access, no network deployment, no backup artifacts uploaded.
set -eEuo pipefail
trap 'echo "Restore fixture failed at line $LINENO" >&2' ERR
umask 077
[[ "${GITHUB_ACTIONS:-}" == true && "${WPCONNECTOR_QA_DISPOSABLE:-}" == 1 ]]
[[ -n "${RUNNER_TEMP:-}" && "$RUNNER_TEMP" == /* && "$RUNNER_TEMP" != / && -d "$RUNNER_TEMP" ]]
[[ -n "${GITHUB_WORKSPACE:-}" && -d "$GITHUB_WORKSPACE/plugin/wordpressconnector" ]]
cd "$GITHUB_WORKSPACE"
source_sha=32ba65c4ac7ed4d2a62816eaaa3a0b58440aabf2
git diff --exit-code "$source_sha" HEAD -- plugin/wordpressconnector
origin="$RUNNER_TEMP/connector-restore-origin"
restored="$RUNNER_TEMP/connector-restore-target"
backup="$RUNNER_TEMP/connector-restore-backup"
for dir in "$origin" "$restored" "$backup"; do
  [[ ! -e "$dir" && ! -L "$dir" ]]
  mkdir -m 700 "$dir"
done
url=http://127.0.0.1:8765
plugin=wordpressconnector/wordpressconnector.php
wp_origin() { wp --path="$origin" "$@"; }
wp_restored() { wp --path="$restored" "$@"; }
file_manifest() { (cd "$1" && find . -type f -print0 | LC_ALL=C sort -z | xargs -0 sha256sum); }
table_manifest() {
  local dir="$1" dbname table result
  dbname="$(wp --path="$dir" config get DB_NAME)"
  [[ "$dbname" == wordpress || "$dbname" == wordpress_restore ]]
  [[ "$(wp --path="$dir" config get DB_HOST)" == 127.0.0.1:3306 ]]
  local -a client=(mysql --protocol=TCP --host=127.0.0.1 --port=3306 --user=root --batch --skip-column-names --database="$dbname")
  MYSQL_PWD=root "${client[@]}" --execute='SHOW TABLES' | LC_ALL=C sort | while IFS= read -r table; do
    [[ "$table" =~ ^wp_[a-zA-Z0-9_]+$ ]] || { echo 'Invalid fixture table name' >&2; return 1; }
    result="$(MYSQL_PWD=root "${client[@]}" --execute="CHECKSUM TABLE $table EXTENDED" | cut -f2)"
    [[ "$result" =~ ^[0-9]+$ ]] || { echo "Invalid checksum for $table" >&2; return 1; }
    printf '%s\t%s\n' "$table" "$result"
  done
}
source_epoch="$(git show -s --format=%ct "$source_sha")"
python3 scripts/build-release-package.py --source plugin/wordpressconnector --zip "$backup/wordpressconnector.zip" --sbom "$backup/wordpressconnector.spdx.json" --source-commit "$source_sha" --source-date-epoch "$source_epoch"
python3 -B scripts/verify-release-supply-chain.py "$backup/wordpressconnector.zip" "$backup/wordpressconnector.spdx.json"
printf 'aae3314746365ae857693c88f1ccb7b7c9dbf3ab5a8a1db7b774af899bf2ab17  %s\n' "$backup/wordpressconnector.zip" | sha256sum -c -
wp core download --version=7.1.5 --path="$origin" --force
wp_origin config create --dbname=wordpress --dbuser=root --dbpass=root --dbhost=127.0.0.1:3306 --skip-check
wp_origin config set WP_ENVIRONMENT_TYPE local
wp_origin config set FS_METHOD direct
wp_origin config set DISABLE_WP_CRON true --raw
wp_origin config set WP_HTTP_BLOCK_EXTERNAL true --raw
wp_origin core install --url="$url" --title='Disposable restore fixture' --admin_user=admin --admin_password=disposable-ci-password --admin_email=admin@example.test --skip-email
wp_origin plugin install "$backup/wordpressconnector.zip" --activate --user=admin
test "$(wp_origin plugin get wordpressconnector --field=version)" = 1.20.19
wp_origin plugin is-active wordpressconnector
test "$(wp_origin option get home)" = "$url"
test "$(wp_origin config get DB_NAME)" = wordpress
test "$(wp_origin config get DB_HOST)" = 127.0.0.1:3306
wp_origin option update connector_restore_qa_marker baseline
wp_origin option update wpconnector_allow_writes 0
wp_origin option update wpconnector_snapshot_fixture restore-snapshot
wp_origin option update wpconnector_processed_fixture restore-processed
wp_origin eval 'wp_schedule_single_event(time() + HOUR_IN_SECONDS, "wpconnector_native_oauth_cleanup"); if (!wp_next_scheduled("wpconnector_native_oauth_cleanup")) throw new RuntimeException("Cron fixture missing");'
post_id="$(wp_origin post create --post_type=page --post_status=publish --post_title='Restore sentinel' --post_content='Original fixture content' --porcelain)"
[[ "$post_id" =~ ^[0-9]+$ ]]
mkdir -p "$origin/wp-content/uploads/restore-fixture"
printf 'original fixture bytes\n' > "$origin/wp-content/uploads/restore-fixture/sample.txt"
echo 'PASS exact source, real WordPress and synthetic data initialized'

# Freeze application writes by using only one offline WP-CLI process at a time.
# Save both files and all tables independently of the Connector itself.
wp_origin db export "$backup/database.sql" --add-drop-table --single-transaction --skip-comments
test -s "$backup/database.sql"
tar -C "$origin" -cf "$backup/files.tar" .
file_manifest "$origin" > "$backup/files.sha256"
echo "File manifest entries: $(wc -l < "$backup/files.sha256")"
table_manifest "$origin" > "$backup/tables.tsv"
echo "Table manifest entries: $(wc -l < "$backup/tables.tsv")"
test "$(wc -l < "$backup/tables.tsv")" -ge 12
(cd "$backup" && sha256sum database.sql files.tar files.sha256 tables.tsv > archive.sha256 && sha256sum -c archive.sha256)
echo 'PASS complete files and MySQL backup with independent SHA-256 manifest'

# Prove the recovery is from the snapshot, not from an unchanged source.
wp_origin option update connector_restore_qa_marker changed-after-backup
wp_origin post update "$post_id" --post_content='Changed after backup'
printf 'changed bytes\n' > "$origin/wp-content/uploads/restore-fixture/sample.txt"
wp_origin plugin deactivate wordpressconnector --user=admin
if wp_origin plugin is-active wordpressconnector; then exit 1; fi
echo 'PASS source changed and plugin deactivated after backup'

# Restore only to a new fixed disposable directory and a separate empty DB.
(cd "$backup" && sha256sum -c archive.sha256)
tar -C "$restored" -xf "$backup/files.tar"
file_manifest "$restored" > "$backup/restored-files.sha256"
cmp "$backup/files.sha256" "$backup/restored-files.sha256"
wp_restored config set DB_NAME wordpress_restore
test "$(wp_restored config get DB_NAME)" = wordpress_restore
test "$(wp_restored config get DB_HOST)" = 127.0.0.1:3306
wp_restored db create
wp_restored db import "$backup/database.sql"
table_manifest "$restored" > "$backup/restored-tables.tsv"
cmp "$backup/tables.tsv" "$backup/restored-tables.tsv"
wp_restored db check
echo 'PASS independent new database and complete file readback'
test "$(wp_restored option get home)" = "$url"
test "$(wp_restored option get connector_restore_qa_marker)" = baseline
test "$(wp_restored post get "$post_id" --field=post_content)" = 'Original fixture content'
test "$(cat "$restored/wp-content/uploads/restore-fixture/sample.txt")" = 'original fixture bytes'
test "$(wp_origin option get connector_restore_qa_marker)" = changed-after-backup
test "$(wp_origin post get "$post_id" --field=post_content)" = 'Changed after backup'
test "$(cat "$origin/wp-content/uploads/restore-fixture/sample.txt")" = 'changed bytes'
test "$(wp_restored plugin get wordpressconnector --field=version)" = 1.20.19
wp_restored plugin is-active wordpressconnector
wp_restored eval 'if (!defined("WPCONNECTOR_VERSION") || WPCONNECTOR_VERSION !== "1.20.19" || !defined("DISABLE_WP_CRON") || !DISABLE_WP_CRON || !wp_next_scheduled("wpconnector_native_oauth_cleanup") || !isset(rest_get_server()->get_routes()["/webactueel-wordpress-connector/v1/presence"])) throw new RuntimeException("Restored plugin bootstrap or cron fixture invalid");'
php -S 127.0.0.1:8765 -t "$restored" > "$backup/http.log" 2>&1 &
server_pid=$!
trap 'kill "$server_pid" 2>/dev/null || true' EXIT
curl --fail --silent --show-error --retry 5 --retry-connrefused "$url/" > /dev/null
status="$(curl --silent --show-error --output "$backup/http-presence.json" --write-out '%{http_code}' "$url/?rest_route=/webactueel-wordpress-connector/v1/presence")"
test "$status" = 403
python3 -c 'import json,sys; v=json.load(open(sys.argv[1])); assert v["code"]=="wpconnector_https_required"' "$backup/http-presence.json"
# Simulate HTTPS only in this isolated WP-CLI process, never claim real TLS.
wp_restored eval '$_SERVER["HTTPS"]="on"; if (!is_ssl()) throw new RuntimeException("HTTPS fixture precondition"); $r=rest_do_request(new WP_REST_Request("GET","/webactueel-wordpress-connector/v1/presence")); if ($r->get_status()!==200 || $r->get_data()["ok"]!==true) throw new RuntimeException("HTTPS presence failed"); $h=rest_do_request(new WP_REST_Request("GET","/webactueel-wordpress-connector/v1/health")); if ($h->get_status()!==401) throw new RuntimeException("Anonymous HTTPS health unexpectedly accepted");'
echo 'PASS restored page, HTTP denial, simulated HTTPS REST presence, plugin, cron and source isolation'
kill "$server_pid"
wait "$server_pid" || true
trap - EXIT

# Native lifecycle on the restored fixture only. No live account or credentials.
wp_restored plugin deactivate wordpressconnector --user=admin
if wp_restored plugin is-active wordpressconnector; then exit 1; fi
test -f "$restored/wp-content/plugins/$plugin"
test "$(wp_restored option get wpconnector_snapshot_fixture)" = restore-snapshot
test "$(wp_restored option get wpconnector_allow_writes)" = 0
wp_restored plugin activate wordpressconnector --user=admin
wp_restored plugin is-active wordpressconnector
test "$(wp_restored option get wpconnector_snapshot_fixture)" = restore-snapshot
echo 'PASS deactivate/reactivate retained state'
wp_restored plugin uninstall wordpressconnector --deactivate --user=admin
test ! -e "$restored/wp-content/plugins/wordpressconnector"
for option in wpconnector_allow_writes wpconnector_snapshot_fixture wpconnector_processed_fixture; do
  if wp_restored option get "$option" >/dev/null 2>&1; then
    echo "Connector-owned option was not removed: $option" >&2
    exit 1
  fi
done
wp_restored eval 'if (wp_next_scheduled("wpconnector_native_oauth_cleanup")) throw new RuntimeException("Connector uninstall left cron hook");'
test "$(wp_restored option get connector_restore_qa_marker)" = baseline
test "$(wp_restored post get "$post_id" --field=post_content)" = 'Original fixture content'
test "$(cat "$restored/wp-content/uploads/restore-fixture/sample.txt")" = 'original fixture bytes'
echo 'PASS native uninstall removes connector-owned state, preserves unrelated data and files'
echo 'DISPOSABLE FULL RESTORE AND LIFECYCLE PASS'
