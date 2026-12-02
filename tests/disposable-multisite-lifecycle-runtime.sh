#!/usr/bin/env bash
# Real WordPress multisite lifecycle fixture, isolated GitHub Actions only.
set -eEuo pipefail
trap 'echo "Multisite fixture failed at line $LINENO" >&2' ERR
umask 077
[[ "${GITHUB_ACTIONS:-}" == true && "${WPCONNECTOR_QA_DISPOSABLE:-}" == 1 ]]
[[ -n "${RUNNER_TEMP:-}" && "$RUNNER_TEMP" == /* && "$RUNNER_TEMP" != / && -d "$RUNNER_TEMP" ]]
[[ -n "${GITHUB_WORKSPACE:-}" && -d "$GITHUB_WORKSPACE/plugin/wordpressconnector" ]]
cd "$GITHUB_WORKSPACE"
source_sha=cf02f39d9ce33f0f1d4dc59c41fa0760d77ca75b
git diff --exit-code "$source_sha" HEAD -- plugin/wordpressconnector
root="$RUNNER_TEMP/connector-multisite-fixture"
package="$RUNNER_TEMP/connector-multisite-package"
for dir in "$root" "$package"; do
  [[ ! -e "$dir" && ! -L "$dir" ]]
  mkdir -m 700 "$dir"
done
source_epoch="$(git show -s --format=%ct "$source_sha")"
python3 scripts/build-release-package.py --source plugin/wordpressconnector --zip "$package/wordpressconnector.zip" --sbom "$package/wordpressconnector.spdx.json" --source-commit "$source_sha" --source-date-epoch "$source_epoch"
python3 -B scripts/verify-release-supply-chain.py "$package/wordpressconnector.zip" "$package/wordpressconnector.spdx.json"
printf 'da0416d4d0d9e7422d8089359dacbe29028c5e8b783d125f50771a557ccb3093  %s\n' "$package/wordpressconnector.zip" | sha256sum -c -
wp core download --version=7.1.5 --path="$root" --force
wpn() { wp --path="$root" "$@"; }
wpn config create --dbname=wordpress --dbuser=root --dbpass=root --dbhost=127.0.0.1:3306 --skip-check
wpn config set WP_ENVIRONMENT_TYPE local
wpn config set FS_METHOD direct
wpn config set DISABLE_WP_CRON true --raw
wpn config set WP_HTTP_BLOCK_EXTERNAL true --raw
main_url=http://network.example.test
second_url=http://network.example.test/second
wpn core multisite-install --url="$main_url" --title='Disposable multisite fixture' --admin_user=admin --admin_password=disposable-ci-password --admin_email=admin@example.test --skip-email
test "$(wpn config get DB_NAME)" = wordpress
test "$(wpn config get DB_HOST)" = 127.0.0.1:3306
wpn eval 'if (!is_multisite() || !defined("DISABLE_WP_CRON") || !DISABLE_WP_CRON) throw new RuntimeException("Expected disposable multisite");'
second_id="$(wpn site create --slug=second --title='Second fixture' --email=admin@example.test --porcelain)"
[[ "$second_id" =~ ^[0-9]+$ && "$second_id" != 1 ]]
test "$(wpn --url="$second_url" eval 'echo get_current_blog_id();')" = "$second_id"
wpn plugin install "$package/wordpressconnector.zip"
test "$(wpn plugin get wordpressconnector --field=version)" = 1.20.19
wpn plugin activate wordpressconnector --network --user=admin
wpn plugin is-active wordpressconnector --network
for url in "$main_url" "$second_url"; do
  wpn --url="$url" eval 'if (!defined("WPCONNECTOR_VERSION") || WPCONNECTOR_VERSION!=="1.20.19" || \Webactueel\WordPressConnector\Security\SitePairing::pairedAdministratorId()!==0 || get_option("wpconnector_github_oidc_site_pairing_v1",null)!==null) throw new RuntimeException("Network activation granted site pairing or failed to load");'
  wpn --url="$url" option update connector_multisite_qa_marker "marker-$url"
  wpn --url="$url" option update wpconnector_allow_writes 0
  wpn --url="$url" option update wpconnector_snapshot_fixture synthetic-snapshot
  wpn --url="$url" option update wpconnector_processed_fixture synthetic-processed
  wpn --url="$url" eval 'wp_schedule_single_event(time() + HOUR_IN_SECONDS,"wpconnector_native_oauth_cleanup"); if (!wp_next_scheduled("wpconnector_native_oauth_cleanup")) throw new RuntimeException("Cron fixture missing");'
done
echo 'PASS network activation loads both sites without implicit site OIDC pairing'
wpn plugin deactivate wordpressconnector --network --user=admin
if wpn plugin is-active wordpressconnector --network; then exit 1; fi
for url in "$main_url" "$second_url"; do
  wpn --url="$url" eval 'if (defined("WPCONNECTOR_VERSION")) throw new RuntimeException("Connector still loaded");'
  test "$(wpn --url="$url" option get wpconnector_snapshot_fixture)" = synthetic-snapshot
  test "$(wpn --url="$url" option get connector_multisite_qa_marker)" = "marker-$url"
done
wpn plugin activate wordpressconnector --network --user=admin
wpn plugin is-active wordpressconnector --network
for url in "$main_url" "$second_url"; do
  wpn --url="$url" eval 'if (!defined("WPCONNECTOR_VERSION") || \Webactueel\WordPressConnector\Security\SitePairing::pairedAdministratorId()!==0) throw new RuntimeException("Reactivation state invalid");'
  test "$(wpn --url="$url" option get wpconnector_processed_fixture)" = synthetic-processed
done
echo 'PASS network deactivate/reactivate preserves both sites and remains unpaired'
wpn plugin deactivate wordpressconnector --network --user=admin
wpn plugin uninstall wordpressconnector --user=admin
test ! -e "$root/wp-content/plugins/wordpressconnector"
for url in "$main_url" "$second_url"; do
  for option in wpconnector_allow_writes wpconnector_snapshot_fixture wpconnector_processed_fixture; do
    if wpn --url="$url" option get "$option" >/dev/null 2>&1; then
      echo "Connector-owned option was not removed: $option" >&2
      exit 1
    fi
  done
  wpn --url="$url" eval 'if (wp_next_scheduled("wpconnector_native_oauth_cleanup")) throw new RuntimeException("Connector uninstall left cron hook");'
  test "$(wpn --url="$url" option get connector_multisite_qa_marker)" = "marker-$url"
done
test "$(wpn site list --field=blog_id | wc -l)" -eq 2
echo 'PASS network uninstall removes only connector-owned options and cron hooks on both sites'
echo 'DISPOSABLE WORDPRESS MULTISITE LIFECYCLE PASS'
