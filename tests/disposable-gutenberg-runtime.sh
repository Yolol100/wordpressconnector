#!/usr/bin/env bash
set -eEuo pipefail
trap 'echo "Gutenberg fixture failed at line $LINENO" >&2' ERR
umask 077
[[ "$GITHUB_ACTIONS" == true && "$WPCONNECTOR_QA_DISPOSABLE" == 1 && -d "$RUNNER_TEMP" && "$RUNNER_TEMP" != / ]]
cd "$GITHUB_WORKSPACE"
source_sha=43baaa03c6209ea49156a981b2729ce67dd7ae58
git diff --exit-code "$source_sha" HEAD -- plugin/wordpressconnector
root="$RUNNER_TEMP/connector-gutenberg-wordpress"
package="$RUNNER_TEMP/gutenberg-package"
[[ ! -e "$root" && ! -L "$root" && ! -e "$package" && ! -L "$package" ]]
mkdir -m 700 "$root" "$package"
source_epoch="$(git show -s --format=%ct "$source_sha")"
python3 -I -B scripts/build-release-package.py --source plugin/wordpressconnector --zip "$package/wordpressconnector.zip" --sbom "$package/wordpressconnector.spdx.json" --source-commit "$source_sha" --source-date-epoch "$source_epoch"
printf 'e74900486ad8e7a5bf8f8c4665b6aabcc8d098cb47fd5c5ebc8d2aa80a8079aa  %s\n' "$package/wordpressconnector.zip" | sha256sum -c -
python3 -I -B scripts/verify-release-supply-chain.py "$package/wordpressconnector.zip" "$package/wordpressconnector.spdx.json"
wp_local() { wp --path="$root" "$@"; }
url=http://127.0.0.1:8765
wp_local core download --version=7.1.5 --force
wp_local config create --dbname=wordpress --dbuser=root --dbpass=root --dbhost=127.0.0.1:3306 --skip-check
wp_local config set WP_ENVIRONMENT_TYPE local
wp_local config set FS_METHOD direct
wp_local config set DISABLE_WP_CRON true --raw
wp_local config set WP_HTTP_BLOCK_EXTERNAL true --raw
wp_local core install --url="$url" --title='Disposable Gutenberg fixture' --admin_user=admin --admin_password=disposable-ci-password --admin_email=admin@example.test --skip-email
wp_local plugin install "$package/wordpressconnector.zip" --activate --user=admin
wp_local user create fixture-reader reader@example.test --role=subscriber --user_pass=disposable-reader-password
wp_local eval-file "$GITHUB_WORKSPACE/tests/disposable-gutenberg-runtime.php" --user=admin
# Actual WordPress admin HTTP login/role/nonce boundary, on loopback only.
php -S 127.0.0.1:8765 -t "$root" > "$package/http.log" 2>&1 &
server_pid=$!
trap 'kill "$server_pid" 2>/dev/null || true' EXIT
curl --fail --silent --show-error --retry 5 --retry-connrefused "$url/" >/dev/null
login() {
  local user="$1" password="$2" jar="$3"
  curl -fsS -c "$jar" "$url/wp-login.php" -o /dev/null
  curl -sS -b "$jar" -c "$jar" --data-urlencode "log=$user" --data-urlencode "pwd=$password" --data-urlencode "redirect_to=$url/wp-admin/" --data-urlencode testcookie=1 "$url/wp-login.php" -o /dev/null
  grep -q wordpress_logged_in_ "$jar"
}
login admin disposable-ci-password "$package/admin.cookies"
login fixture-reader disposable-reader-password "$package/reader.cookies"
admin_status="$(curl -sS -b "$package/admin.cookies" -o "$package/admin.html" -w '%{http_code}' "$url/wp-admin/options-general.php?page=wordpressconnector")"
test "$admin_status" = 200
grep -q 'wpconnector_site_pairing' "$package/admin.html"
reader_status="$(curl -sS -b "$package/reader.cookies" -o /dev/null -w '%{http_code}' "$url/wp-admin/options-general.php?page=wordpressconnector")"
test "$reader_status" = 403
echo 'PASS actual wp-admin page and subscriber capability rejection'
before="$(wp_local eval 'echo hash("sha256",serialize(get_option("wpconnector_github_oidc_site_pairing_v1",null)));')"
for jar in "$package/admin.cookies" "$package/reader.cookies"; do
  status="$(curl -sS -b "$jar" -o /dev/null -w '%{http_code}' --data 'action=wpconnector_site_pairing&pairing_decision=disable&_wpnonce=invalid-fixture' "$url/wp-admin/admin-post.php")"
  test "$status" = 403
done
after="$(wp_local eval 'echo hash("sha256",serialize(get_option("wpconnector_github_oidc_site_pairing_v1",null)));')"
test "$before" = "$after"
echo 'PASS invalid nonce and unauthorized role cannot change actual pairing state'
# Execute an actual due WordPress cron callback; no scheduler or live host.
wp_local eval '$hook="wpconnector_native_oauth_cleanup"; if (!has_action($hook)) throw new RuntimeException("Cleanup callback not registered"); wp_clear_scheduled_hook($hook); if (true!==wp_schedule_single_event(time()-5,$hook)) throw new RuntimeException("Could not schedule due callback"); if (!wp_next_scheduled($hook)) throw new RuntimeException("Missing due event");'
wp_local cron event run wpconnector_native_oauth_cleanup --due-now
wp_local eval 'if (wp_next_scheduled("wpconnector_native_oauth_cleanup") && wp_next_scheduled("wpconnector_native_oauth_cleanup") <= time()) throw new RuntimeException("Due cleanup event still queued");'
echo 'PASS actual due cleanup cron callback on disposable WordPress'
browser_id="$(wp_local post create --post_type=page --post_status=publish --post_title='Browser editor fixture' --post_content='<!-- wp:paragraph --><p>Browser initial fixture</p><!-- /wp:paragraph -->' --porcelain --user=admin)"
[[ "$browser_id" =~ ^[0-9]+$ ]]
command -v google-chrome >/dev/null
google-chrome --version
node "$GITHUB_WORKSPACE/tests/disposable-gutenberg-browser.mjs" "$browser_id"
browser_content="$(wp_local post get "$browser_id" --field=post_content)"
[[ "$browser_content" == *'Browser initial fixture'* && "$browser_content" == *'Browser saved fixture'* ]]
wp_local eval '$id=(int)get_page_by_path("browser-editor-fixture")->ID; $blocks=parse_blocks(get_post($id)->post_content); $texts=[]; foreach($blocks as $block){if($block["blockName"]==="core/paragraph")$texts[]=$block["innerHTML"];} if(count($texts)!==2 || strpos($texts[0],"Browser initial fixture")===false || strpos($texts[1],"Browser saved fixture")===false) throw new RuntimeException("Browser database readback failed");'
echo 'PASS real browser editor saved two blocks, independent PHP database readback'
echo 'DISPOSABLE GUTENBERG ADMIN CRON AND BROWSER PASS'
