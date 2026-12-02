#!/usr/bin/env bash
set -eEuo pipefail
trap 'echo "Combined fixture failed at line $LINENO" >&2' ERR
umask 077
[[ "$GITHUB_ACTIONS" == true && "$WPCONNECTOR_QA_DISPOSABLE" == 1 && -d "$RUNNER_TEMP" && "$RUNNER_TEMP" != / ]]
cd "$GITHUB_WORKSPACE"
source_sha=43baaa03c6209ea49156a981b2729ce67dd7ae58
git diff --exit-code "$source_sha" HEAD -- plugin/wordpressconnector
root="$RUNNER_TEMP/connector-combined-wordpress"
package="$RUNNER_TEMP/combined-package"
[[ ! -e "$root" && ! -L "$root" && ! -e "$package" && ! -L "$package" ]]
mkdir -m 700 "$root" "$package"
source_epoch="$(git show -s --format=%ct "$source_sha")"
python3 -I -B scripts/build-release-package.py --source plugin/wordpressconnector --zip "$package/wordpressconnector.zip" --sbom "$package/wordpressconnector.spdx.json" --source-commit "$source_sha" --source-date-epoch "$source_epoch"
printf 'e74900486ad8e7a5bf8f8c4665b6aabcc8d098cb47fd5c5ebc8d2aa80a8079aa  %s\n' "$package/wordpressconnector.zip" | sha256sum -c -
wp_local() { wp --path="$root" "$@"; }
url=http://127.0.0.1:8765
wp_local core download --version=7.1.5 --force
wp_local config create --dbname=wordpress --dbuser=root --dbpass=root --dbhost=127.0.0.1:3306 --skip-check
wp_local config set WP_ENVIRONMENT_TYPE local
wp_local config set FS_METHOD direct
wp_local config set DISABLE_WP_CRON true --raw
wp_local core install --url="$url" --title='Disposable combined providers' --admin_user=admin --admin_password=disposable-ci-password --admin_email=admin@example.test --skip-email
wp_local plugin install "$package/wordpressconnector.zip" --activate --user=admin
wp_local option update elementor_mcp_enabled 1
wp_local plugin install elementor --version=4.3.5 --activate
wp_local plugin install woocommerce --version=11.3.1 --activate
wp_local plugin install advanced-custom-fields --version=6.8.12 --activate
wp_local plugin install wordpress-seo --version=28.7 --activate
wp_local plugin install redis-cache --version=3.0.2 --activate
wp_local config set WP_REDIS_HOST 127.0.0.1
wp_local config set WP_REDIS_PORT 6379 --raw
wp_local config set WP_REDIS_PREFIX connector-combined-fixture
wp_local config set WP_REDIS_CLIENT phpredis
wp_local redis enable
wp_local config set WP_HTTP_BLOCK_EXTERNAL true --raw
wp_local config set WP_MEMORY_LIMIT 256M
wp_local config set WP_MAX_MEMORY_LIMIT 256M
wp_local option update woocommerce_custom_orders_table_enabled yes
wp_local eval 'if (!wp_using_ext_object_cache() || !extension_loaded("redis") || !wp_cache_set("cross_process","retained","connector_fixture",120)) throw new RuntimeException("Object cache precondition");'
wp_local eval 'if (!wp_using_ext_object_cache() || wp_cache_get("cross_process","connector_fixture") !== "retained") throw new RuntimeException("Persistent cache not retained");'
echo 'PASS real persistent Redis cache across two PHP processes'
provider_status=0
php -d memory_limit=256M "$GITHUB_WORKSPACE/tests/disposable-provider-cache-runtime.php" | tee "$package/provider.log" || provider_status=$?
if [[ "$provider_status" == 0 ]]; then
  grep -q '^COMBINED PROVIDERS AND CACHE PASS$' "$package/provider.log" || provider_status=1
  wp_local eval '$p=get_page_by_path("combined-provider-fixture"); if(!$p || get_post_meta($p->ID,"fixture_text",true)!=="After fixture" || get_post_meta($p->ID,"_fixture_text",true)!=="field_connector_fixture" || get_post_meta($p->ID,"_yoast_wpseo_title",true)!=="Fixture SEO") throw new RuntimeException("Fresh provider readback failed");' || provider_status=$?
  [[ "$provider_status" != 0 ]] || echo 'PASS ACF and Yoast readback after independent process and cache'
fi
echo "Combined provider result: $provider_status"
# Isolated concurrent lock acceptance. Never call a mutation provider or real site.
wp_local eval 'if (get_option("wpconnector_mutation_lock",null)!==null) throw new RuntimeException("Unexpected existing lock");'
export WPCONNECTOR_QA_RACE_DIR="$package/race"
mkdir -m 700 "$WPCONNECTOR_QA_RACE_DIR"
WPCONNECTOR_QA_WORKER=one wp_local eval-file "$GITHUB_WORKSPACE/tests/disposable-mutation-exclusion-worker.php" --user=admin > "$package/worker-one.log" 2>&1 &
first=$!
WPCONNECTOR_QA_WORKER=two wp_local eval-file "$GITHUB_WORKSPACE/tests/disposable-mutation-exclusion-worker.php" --user=admin > "$package/worker-two.log" 2>&1 &
second=$!
first_status=0
second_status=0
wait "$first" || first_status=$?
wait "$second" || second_status=$?
if [[ "$first_status" != 0 || "$second_status" != 0 ]]; then
  cat "$package/worker-one.log" "$package/worker-two.log"
  exit 1
fi
test -f "$WPCONNECTOR_QA_RACE_DIR/one.ready"
test -f "$WPCONNECTOR_QA_RACE_DIR/two.ready"
python3 - "$WPCONNECTOR_QA_RACE_DIR" <<'PY'
from pathlib import Path
import sys
root=Path(sys.argv[1])
values=[(root / (name+".result")).read_text().strip() for name in ("one","two")]
assert all(value in ("acquired","denied") for value in values)
count=values.count("acquired")
print("Concurrent lock acquisitions:",count)
if count != 1:
    raise SystemExit("FAIL: exclusive mutation lock contract violated in controlled fixture")
print("PASS exclusive concurrent lock contract")
PY
exit "$provider_status"
