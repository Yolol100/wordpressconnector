<?php
declare(strict_types=1);

$root = sys_get_temp_dir() . '/wpconnector-core-fixture-' . bin2hex(random_bytes(6));
mkdir($root . '/wp-includes', 0700, true);
mkdir($root . '/wp-admin/includes', 0700, true);
foreach (array('update.php','file.php','class-wp-upgrader.php') as $file) {
    file_put_contents($root . '/wp-admin/includes/' . $file, "<?php\n");
}
define('ABSPATH', $root . '/');
define('WPINC', 'wp-includes');
$GLOBALS['core_fixture_offer'] = '7.2';
$GLOBALS['core_fixture_allowed'] = true;
$GLOBALS['core_fixture_upgrade'] = true;
$GLOBALS['core_fixture_health'] = 200;
$GLOBALS['core_fixture_calls'] = 0;
function fixture_core_version(string $version): void {
    file_put_contents(ABSPATH . WPINC . '/version.php', '<?php' . "\n" . '$wp_version = ' . var_export($version, true) . ';' . "\n");
}
function current_user_can($cap): bool { return 'update_core' === $cap && $GLOBALS['core_fixture_allowed']; }
function get_core_updates($args): array { return array((object) array('response' => 'upgrade', 'current' => $GLOBALS['core_fixture_offer'], 'locale' => 'en_US')); }
function wp_version_check(): void {}
function is_wp_error($value): bool { return false; }
function home_url($path): string { return 'https://core-fixture.example.test' . $path; }
function wp_safe_remote_get($url, $args): array { return array('status'=>$GLOBALS['core_fixture_health'],'body'=>'fixture'); }
function wp_remote_retrieve_response_code($response): int { return $response['status']; }
function wp_remote_retrieve_body($response): string { return $response['body']; }
function wp_json_encode($value,$flags=0): string { return json_encode($value,$flags); }
class Automatic_Upgrader_Skin {}
class Core_Upgrader {
    public function __construct($skin) {}
    public function upgrade($offer): bool {
        ++$GLOBALS['core_fixture_calls'];
        if ($GLOBALS['core_fixture_upgrade']) fixture_core_version($offer->current);
        return true;
    }
}
require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Support/Json.php';
require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Support/class-fingerprint.php';
require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Adapters/SystemAdapter.php';
$check = static function (bool $ok, string $reason): void { if (!$ok) throw new RuntimeException($reason); };
$reject = static function (callable $call) use ($check): void { try { $call(); } catch (RuntimeException $error) { return; } $check(false,'Invalid Core state accepted'); };
$adapter = new \Webactueel\WordPressConnector\Adapters\SystemAdapter();
$ctx = array('management_direct_core'=>true,'confirm'=>true);
try {
    fixture_core_version('6.8.5');
    $before = $adapter->core_update(array(),$ctx + array('dry_run'=>true));
    $check($before['target_version']==='7.2' && $before['rollback_supported']===false && $GLOBALS['core_fixture_calls']===0,'Preview not exact/read-only');
    $reject(fn()=>$adapter->core_update(array('backup'=>'x'),$ctx + array('dry_run'=>true)));
    $GLOBALS['core_fixture_allowed']=false;
    $reject(fn()=>$adapter->core_update(array(),$ctx + array('dry_run'=>true)));
    $GLOBALS['core_fixture_allowed']=true;
    $GLOBALS['core_fixture_offer']='7.3';
    $reject(fn()=>$adapter->core_update(array(),$ctx + array('expected_prewrite_fingerprint'=>$before['current_fingerprint'])));
    $check($GLOBALS['core_fixture_calls']===0,'Stale offer started upgrade');
    $GLOBALS['core_fixture_offer']='7.2';
    $after=$adapter->core_update(array(),$ctx + array('expected_prewrite_fingerprint'=>$before['current_fingerprint']));
    $check($after['installed_version']==='7.2' && $after['readback_verified']===true && $after['health_verified']===true && $after['rollback_supported']===false && !isset($after['rollback_request_id']),'Installed-version/health readback missing');
    fixture_core_version('6.8.5');
    $GLOBALS['core_fixture_upgrade']=false;
    $reject(fn()=>$adapter->core_update(array(),$ctx + array('expected_prewrite_fingerprint'=>$before['current_fingerprint'])));
    $GLOBALS['core_fixture_upgrade']=true;
    $GLOBALS['core_fixture_health']=503;
    $reject(fn()=>$adapter->core_update(array(),$ctx + array('expected_prewrite_fingerprint'=>$before['current_fingerprint'])));
    echo "PASS direct Core isolated native adapter, exact version/offer, no recovery, failure readback\n";
} finally {
    foreach (array('update.php','file.php','class-wp-upgrader.php') as $file) unlink($root . '/wp-admin/includes/' . $file);
    unlink($root . '/wp-includes/version.php');
    rmdir($root . '/wp-admin/includes');rmdir($root . '/wp-admin');rmdir($root . '/wp-includes');rmdir($root);
}
