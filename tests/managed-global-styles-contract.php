<?php
/**
 * Contract 17: global styles update/restore under the managed route.
 *
 * Only a previously customized user global-styles post can be modified.
 * The update captures the complete before package as its restore record,
 * verifies the confirmed write by independent readback and restores the
 * original package on mismatch; the Runner independently verifies the
 * restored configuration through the read-only inspect action.
 *
 * @package WordPressConnector
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$read = static function (string $path) use ($root): string {
    $content = file_get_contents($root . '/' . $path);
    if (!is_string($content)) {
        throw new RuntimeException('Unable to read global styles source: ' . $path);
    }
    return $content;
};
$contains = static function (string $source, string $needle, string $message): void {
    if (strpos($source, $needle) === false) {
        throw new RuntimeException($message);
    }
};
$actions = $read('plugin/wordpressconnector/includes/Adapters/trait-siteeditoractions.php');
$adapter = $read('plugin/wordpressconnector/includes/Adapters/class-siteeditoradapter.php');
$policy  = $read('plugin/wordpressconnector/includes/Security/Policy.php');
$runner  = $read('plugin/wordpressconnector/includes/Runtime/Runner.php');
$catalog = $read('docs/ACTION-CATALOG.md');

$compactActions = preg_replace('/\s+/', '', $actions);
$compactAdapter = preg_replace('/\s+/', '', $adapter);
$compactPolicy  = preg_replace('/\s+/', '', $policy);
$compactRunner  = preg_replace('/\s+/', '', $runner);

// Registration: update and restore are privileged mutations; the restore
// stays rollback-only.
$contains($compactAdapter, "'site_editor.global_styles.update',array(\$this,'global_styles_update')", 'Global styles update must be registered.');
$contains($compactAdapter, "'site_editor.global_styles.restore',array(\$this,'global_styles_restore')", 'Global styles restore must be registered.');
$contains($catalog, '| `site_editor.global_styles.update` | mutation, privileged |', 'Global styles update must be catalogued with its exact security descriptor.');
$contains($catalog, '| `site_editor.global_styles.restore` | mutation, privileged |', 'Global styles restore must be catalogued with its exact security descriptor.');
$contains($actions, 'Global styles restore is available only to a stored connector rollback.', 'Global styles restore must refuse direct calls.');

// The update requires the previously customized post, bounds and scans
// the requested package and captures the full before package.
$contains($compactActions, 'WP_Theme_JSON_Resolver::get_user_global_styles_post_id()', 'Global styles writes must resolve the user post through the Core resolver.');
$contains($actions, 'Only a previously customized global styles configuration can be modified.', 'Global styles writes must require an existing customized post.');
$contains($compactActions, 'privatefunctionglobal_styles_package($settings,$styles):array', 'Global styles package validation is missing.');
$contains($actions, 'Global styles contain executable markup.', 'Global styles packages must reject executable markup.');
$contains($compactActions, "'settings'=>\$before['settings'],'styles'=>\$before['styles'],'expected_after_fingerprint'=>\$requested_fingerprint,'expected_restored_fingerprint'=>\$before['fingerprint'],", 'Global styles preview must bind the complete before package and requested fingerprint.');
$contains($compactActions, "\$result['_rollback']['payload']['expected_after_fingerprint']=\$after['fingerprint'];", 'Global styles result must bind the exact post-write fingerprint.');
$contains($actions, 'Global styles update failed; original settings and styles were restored and independently verified.', 'Global styles update must distinguish verified restoration.');
$contains($actions, 'Global styles update outcome is unknown; original settings and styles could not be independently verified.', 'Global styles update must fail closed when restoration cannot be verified.');
$contains($compactActions, "\$this->write_allowed();", 'Global styles writes must pass the explicit server opt-in gate.');

// Central bindings and Runner admission, derivation and verification.
$contains($compactPolicy, "'site_editor.global_styles.update'=>'site_editor.global_styles.restore'", 'Central recovery must bind global styles update to restore.');
$contains($compactRunner, "'site_editor.global_styles.update'", 'Runner allowlist must admit global styles updates.');
$contains($compactRunner, "\$site_editor_global_styles_probe_invalid='site_editor.global_styles.update'===\$action", 'Runner preflight must validate global styles previews.');
$contains($compactRunner, "in_array(\$action,array('site_editor.template.update','site_editor.global_styles.update'),true)", 'Runner must derive global styles recovery from the exact preview package.');
$contains($compactRunner, "'site_editor.global_styles.restore'===(\$rollback['action']??null)", 'Runner must recognize global styles restore records.');
$contains($compactRunner, "\$this->registry->execute('site_editor.global_styles.restore',\$expected,array_merge(\$read_context,array('rollback_mode'=>true)))", 'Runner must verify global styles restoration through the independent restore dry-run probe.');
$contains($runner, 'Global styles update failed; original settings and styles were restored and independently verified.', 'Runner failure audit must recognize verified global styles restoration.');

echo "PASS: managed global styles update/restore, exact before package and independent verification\n";
