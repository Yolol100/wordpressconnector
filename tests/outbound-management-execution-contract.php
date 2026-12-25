<?php
/**
 * Contract for the signed general management execution path.
 *
 * @package WordPressConnector
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$read = static function (string $path) use ($root): string {
    $content = file_get_contents($root . '/' . $path);
    if (!is_string($content)) {
        throw new RuntimeException('Unable to read execution contract source: ' . $path);
    }
    return $content;
};
$contains = static function (string $source, string $needle, string $message): void {
    if (strpos($source, $needle) === false) {
        throw new RuntimeException($message);
    }
};

$authorization = $read('plugin/wordpressconnector/includes/Security/class-outboundmanagementauthorization.php');
$managementRead = $read('plugin/wordpressconnector/includes/Security/class-outboundmanagementread.php');
$runner = $read('plugin/wordpressconnector/includes/Runtime/Runner.php');
$identity = $read('plugin/wordpressconnector/includes/Adapters/class-siteidentityadapter.php');
$pluginSettings = $read('plugin/wordpressconnector/includes/Adapters/class-pluginsettingsadapter.php');
$yoastFeatures = $read('plugin/wordpressconnector/includes/Adapters/class-yoastfeaturesettingsadapter.php');
$yoastTemplates = $read('plugin/wordpressconnector/includes/Adapters/class-yoasttemplatesettingsadapter.php');
$yoastAdapter = $read('plugin/wordpressconnector/includes/Adapters/class-yoastadapter.php');
$securityPolicy = $read('plugin/wordpressconnector/includes/Security/Policy.php');
$acfAdapter = $read('plugin/wordpressconnector/includes/Adapters/class-acfadapter.php');
$acfSchemaActions = $read('plugin/wordpressconnector/includes/Adapters/trait-acfadapteractions.php');
$settings = $read('plugin/wordpressconnector/includes/Admin/class-settings.php');
$settings .= $read('plugin/wordpressconnector/includes/Admin/trait-settingsmethods.php');
$execution = $read('central-mcp/src/outbound-management-execution.mjs');
$policy = $read('central-mcp/src/management-execution-policy.mjs');
$resource = $read('central-mcp/src/worker.mjs');
$oauth = $read('central-mcp/auth/src/direct-title-oauth-policy.mjs');
$schema = $read('central-mcp/schema-outbound-management-execution.sql');

$contains($authorization, 'public static function approved_actions(', 'Current owner-approved action projection is missing.');
$contains($authorization, 'self::eligible( $action, $owner, (string) $name )', 'Local action eligibility is not evaluated per registered action.');
$contains($managementRead, 'OutboundManagementAuthorization::approved_actions( $registry )', 'Signed poll does not use the exact local action grant.');
$contains($managementRead, 'private static function valid_execution_payload(', 'Signed execution payload validator is missing.');
$contains($managementRead, "'connector.rollback', 'connector.cleanup'", 'Manual rollback must remain outside the generic leaf-action envelope.');
$contains($managementRead, "'result' === \$kind ? 264192", 'Signed result request body limit is not aligned with the central queue.');
$contains($managementRead, 'strlen( $body ) > 264192', 'Signed job response size limit is not aligned with the central queue.');
$contains($managementRead, '\'connector.batch\' === ( $job[\'action\'] ?? null )', 'Signed lease does not recognize the batch envelope.');
$contains($managementRead, '\'action\'     => \'connector.batch\'', 'Native Runner is not called through connector.batch.');
$contains($managementRead, "array( 'management_execution' => true )", 'Native Runner is missing the central execution guard context.');
$contains($runner, 'Central management writes require the exact fingerprint returned by their approved preview.', 'Runner does not enforce the preview fingerprint.');
$contains($runner, '\'recovery_supported\'   => $recovery_supported', 'Runner does not report the recovery contract.');
$contains($runner, '\'readback_verified\'    => $readback_verified', 'Runner does not report adapter readback verification.');
$contains($runner, 'Nested batch, rollback or cleanup operations are not allowed.', 'Nested Runner controls must remain outside the generic management batch.');
$contains($runner, "'custom_css.update', 'custom_css.patch'", 'Protected management preflight must explicitly admit only the approved CSS actions.');
$contains($runner, "'custom_css.update' === ( \$rollback['action'] ?? null )", 'CSS recovery lacks an independent restore inspection route.');
$contains($runner, "'custom_css.inspect'", 'CSS recovery must read the restored state through the independent inspect action.');
$contains($runner, "\$event['recovery'] = 'pending';", 'Protected writes must remain uncertified until recovery and health checks finish.');
$contains($runner, "! \$recovery_supported || ! \$readback_verified || ! \$this->management_health()", 'CSS management writes must require rollback evidence, verified readback and site health.');
$contains($runner, "'preflight'     => true", 'CSS recovery checkpoint must be persisted before provider mutation.');
$contains($pluginSettings, "'expected_after_fingerprint'    => Fingerprint::make( \$after_safe )", 'Plugin settings preview must bind the recovery to the proposed after-state fingerprint.');
$contains($pluginSettings, "'expected_restored_fingerprint' => \$before_hash", 'Plugin settings rollback must retain the exact original-state fingerprint.');
$contains($pluginSettings, "'readback_verified'] = true", 'Plugin settings writes must report verified provider readback.');
$contains($pluginSettings, 'Plugin settings update outcome is unknown; recovery could not be independently verified.', 'Plugin settings must fail closed when compensation cannot be verified.');
$contains($pluginSettings, 'Plugin settings update failed; the original settings were restored and independently verified.', 'Plugin settings must distinguish verified recovery from an unknown outcome.');
$contains($runner, "'plugin.settings.update' === ( \$rollback['action'] ?? null )", 'Runner must independently inspect plugin settings after restoration.');
$contains($runner, "Plugin settings update failed; the original settings were restored and independently verified.", 'Runner must run health verification after plugin settings compensation.');
$contains($runner, "'plugin.settings.update' === \$action", 'Central Runner must recognize the plugin settings recovery contract.');
$contains($runner, "yoast\\.features", 'Yoast feature writes must be classified as protected management writes.');
$contains($runner, "yoast\\.templates", 'Yoast template writes must be classified as protected management writes.');
$contains($runner, "yoast(?=\\.update)", 'Per-post Yoast writes must be classified as protected management writes.');
$allowlist_start = strpos($runner, "if ( ! in_array( \$action, array(");
$allowlist_end   = false === $allowlist_start ? false : strpos($runner, "), true )", $allowlist_start);
$allowlist       = false === $allowlist_end ? '' : substr($runner, $allowlist_start, $allowlist_end - $allowlist_start);
$contains($allowlist, "'yoast.update'", 'Per-post Yoast update must be explicitly admitted by the central recovery allowlist.');
$contains($runner, "'yoast.update' === \$action", 'Runner must capture per-post Yoast rollback state before execution.');
if (1 !== preg_match('~' . preg_quote('$yoast_post_probe_invalid', '~') . '[ \t]+=' . preg_quote(" 'yoast.update' === " . '$action', '~') . '~', $runner)) {
    throw new RuntimeException('Yoast post preflight must validate the complete recovery snapshot.');
}
$contains($runner, "'yoast.update' === \$action ? false", 'Yoast post preflight must bypass the unrelated CSS snapshot branch.');
$contains($runner, "'yoast.update' === ( \$rollback['action'] ?? null )", 'Yoast post recovery must use an independent inspect and fingerprint check.');
$contains($runner, "'yoast.inspect'", 'Per-post Yoast recovery must be independently read back through inspect.');
$contains($runner, "Yoast post update failed; original metadata restored and independently verified.", 'Runner must verify and health-check failed per-post Yoast writes.');
$contains($yoastAdapter, "'expected_restored_fingerprint' => \$before_hash", 'Per-post Yoast rollback must retain the original-state fingerprint.');
$contains($yoastAdapter, "'readback_verified'] = true", 'Per-post Yoast writes must report verified metadata readback.');
$contains($yoastAdapter, "if ( ! empty( \$context['rollback_mode'] ) )", 'Per-post Yoast update action must support the guarded rollback mode.');
$contains($yoastAdapter, 'Yoast post update outcome is unknown; recovery could not be independently verified.', 'Per-post Yoast recovery must fail closed when compensation cannot be verified.');
$contains($securityPolicy, "'yoast.update'                     => 'yoast.update'", 'Signed management recovery must bind Yoast post writes to their exact rollback handler.');
$contains($runner, "acf(?=\\.update", 'ACF field writes must be classified as protected management writes.');
$contains($allowlist, "'acf.update'", 'ACF field updates must be explicitly admitted by the central recovery allowlist.');
if (1 !== preg_match('~' . preg_quote('$acf_probe_invalid', '~') . '[ \t]+=' . preg_quote(" 'acf.update' === " . '$action', '~') . '~', $runner)) {
    throw new RuntimeException('ACF preflight must validate the full field recovery snapshot.');
}
$contains($runner, "'acf.update' === \$action ? false", 'ACF preflight must bypass the unrelated CSS snapshot branch.');
$contains($runner, "'acf.update' === ( \$rollback['action'] ?? null )", 'ACF recovery must use an independent field readback and fingerprint check.');
$contains($runner, "'acf.get'", 'ACF recovery must independently read back field values.');
$contains($runner, "ACF update failed; original fields restored and independently verified.", 'Runner must verify and health-check failed ACF field writes.');
$contains($runner, "ACF update failed; original fields restored and independently verified.' === \$error->getMessage()", 'Runner must recognize only the independently verified ACF recovery result.');
$contains($runner, "\$this->management_health() ? 'restored' : 'unknown'", 'ACF recovery may be certified only after the site health check.');
$contains($acfAdapter, "Fingerprint::assert_prewrite_state( \$before, \$context )", 'ACF field writes must recheck the exact pre-write fingerprint.');
$contains($acfAdapter, "'ACF rollback readback fingerprint mismatch.'", 'ACF rollback must verify the restored field fingerprint.');
$contains($acfAdapter, 'ACF rollback outcome is unknown; manual reconciliation is required.', 'ACF rollback must fail closed when compensation cannot be verified.');
$contains($acfAdapter, "'expected_restored_fingerprint' => \$before_hash", 'ACF rollback must retain the exact original-state fingerprint.');
$contains($acfAdapter, "'readback_verified'] = true", 'ACF writes must report verified field readback.');
$contains($acfAdapter, "if ( ! empty( \$context['rollback_mode'] ) )", 'ACF update must support the guarded rollback mode.');
$contains($acfAdapter, 'ACF update outcome is unknown; recovery could not be independently verified.', 'ACF recovery must fail closed when compensation cannot be verified.');
$contains($securityPolicy, "'acf.update'                       => 'acf.update'", 'Signed management recovery must bind ACF field updates to their exact rollback handler.');
$contains($runner, "acf(?=\\.update|\\.schema\\.(create_field_group|delete_field_group))", 'Only approved ACF field and field-group mutations may enter protected management recovery.');
$contains($allowlist, "'acf.schema.create_field_group'", 'ACF field-group creation must be admitted by exact central recovery allowlist membership.');
$contains($allowlist, "'acf.schema.delete_field_group'", 'ACF field-group deletion must be admitted by exact central recovery allowlist membership.');
if (1 !== preg_match('~' . preg_quote('$acf_schema_create_probe_invalid', '~') . '[ \t]+=' . preg_quote(" 'acf.schema.create_field_group' === " . '$action', '~') . '~', $runner)) {
    throw new RuntimeException('ACF field-group creation preflight must validate the recovery snapshot.');
}
if (1 !== preg_match('~' . preg_quote('$acf_schema_delete_probe_invalid', '~') . '[ \t]+=' . preg_quote(" 'acf.schema.delete_field_group' === " . '$action', '~') . '~', $runner)) {
    throw new RuntimeException('ACF field-group deletion preflight must validate the recovery snapshot.');
}
$contains($runner, "0 === strpos( \$action, 'acf.schema.' ) ? false", 'ACF schema actions must bypass unrelated CSS snapshot validation.');
$contains($runner, "'acf.schema.create_field_group' === \$action || 'acf.schema.delete_field_group' === \$action", 'Runner must capture field-group recovery snapshots before writes.');
$contains($runner, "'acf.schema.delete_field_group' === ( \$rollback['action'] ?? null )", 'ACF create recovery must independently verify group absence.');
$contains($runner, "'acf.schema.create_field_group' === ( \$rollback['action'] ?? null )", 'ACF delete recovery must independently verify the restored group schema.');
$contains($acfSchemaActions, "'expected_after_fingerprint'", 'ACF field-group rollback payloads must be fingerprint-bound.');
$contains($acfSchemaActions, "'readback_verified' => true", 'ACF field-group writes and restores must return verified readback receipts.');
$contains($securityPolicy, "'acf.schema.create_field_group'    => 'acf.schema.delete_field_group'", 'Signed management recovery must bind ACF group creation to its exact delete handler.');
$contains($securityPolicy, "'acf.schema.delete_field_group'    => 'acf.schema.create_field_group'", 'Signed management recovery must bind ACF group deletion to its exact create handler.');
$elementorActions = $read('plugin/wordpressconnector/includes/Adapters/trait-elementoradapteractions.php');
$elementorForms = $read('plugin/wordpressconnector/includes/Adapters/class-elementorformsadapter.php');
$compactRunner = preg_replace('/\s+/', '', $runner);
$compactPolicy = preg_replace('/\s+/', '', $securityPolicy);
$compactElementor = preg_replace('/\s+/', '', $elementorActions);
$compactElementorForms = preg_replace('/\s+/', '', $elementorForms);
$contains($compactRunner, "elementor(?=\\.patch_element|\\.replace_document|\\.form_upsert)", 'Only approved Elementor document and form writes may enter protected management recovery.');
$contains($allowlist, "'elementor.patch_element'", 'Elementor element patches must be explicitly admitted by the central recovery allowlist.');
$contains($allowlist, "'elementor.replace_document'", 'Elementor document replacements must be explicitly admitted by the central recovery allowlist.');
$contains($allowlist, "'elementor.form_upsert'", 'Elementor form upserts must be explicitly admitted by the central recovery allowlist.');
$contains($compactRunner, '$elementor_probe_invalid=in_array($action,array(\'elementor.patch_element\',\'elementor.replace_document\',\'elementor.form_upsert\'),true)', 'Elementor preflight must validate a complete rollback snapshot for each write action.');
$contains($compactRunner, "elementor.inspect", 'Elementor recovery must independently inspect the restored document.');
$contains($compactPolicy, "'elementor.patch_element'=>'elementor.replace_document'", 'Signed management recovery must bind Elementor element patches to document restore.');
$contains($compactPolicy, "'elementor.replace_document'=>'elementor.replace_document'", 'Signed management recovery must bind document replacement to document restore.');
$contains($compactPolicy, "'elementor.form_upsert'=>'elementor.replace_document'", 'Signed management recovery must bind form upserts to document restore.');
$contains($compactElementor, "\$result['_rollback']=array('action'=>'elementor.replace_document','payload'=>\$this->rollback_payload(\$before),)", 'Elementor document preview must include its complete rollback snapshot.');
$contains($compactElementorForms, "\$result['_rollback']=array('action'=>'elementor.replace_document','payload'=>array('id'=>(int)\$post->ID,'data'=>\$before['data'],'page_settings'=>\$before['page_settings'],),)", 'Elementor form preview must include its complete rollback snapshot.');
$contains($compactElementor, "\$result['readback_verified']=true;", 'Elementor document writes must report verified readback.');
$contains($compactElementorForms, "\$result['readback_verified']=true;", 'Elementor form writes must report verified readback.');

$woocommerceAdapter = $read('plugin/wordpressconnector/includes/Adapters/WooCommerceAdapter.php');
$woocommerceActions = $read('plugin/wordpressconnector/includes/Adapters/trait-woocommerceadapteractions.php');
$compactWooRunner = preg_replace('/\s+/', '', $runner);
$compactWooPolicy = preg_replace('/\s+/', '', $securityPolicy);
$compactWooAdapter = preg_replace('/\s+/', '', $woocommerceAdapter);
$compactWooActions = preg_replace('/\s+/', '', $woocommerceActions);
$contains($compactWooRunner, "woocommerce(?=\\.product\\.(update|create|delete))", 'WooCommerce product writes must be classified as protected management writes.');
$contains($allowlist, "'woocommerce.product.update'", 'WooCommerce product updates must be explicitly admitted by the central recovery allowlist.');
$contains($allowlist, "'woocommerce.product.create'", 'WooCommerce product creation must be explicitly admitted by the central recovery allowlist.');
$contains($allowlist, "'woocommerce.product.delete'", 'WooCommerce product deletion must be explicitly admitted by the central recovery allowlist.');
$contains($compactWooRunner, '$woocommerce_product_create_probe_invalid=\'woocommerce.product.create\'===$action', 'WooCommerce product creation preflight must validate the exact previewed create.');
$contains($compactWooRunner, '$woocommerce_product_delete_probe_invalid=\'woocommerce.product.delete\'===$action', 'WooCommerce product deletion preflight must validate the complete restore package.');
$contains($compactWooPolicy, "'woocommerce.product.create'=>'woocommerce.product.delete'", 'Signed management recovery must bind product creation to its exact delete handler.');
$contains($compactWooPolicy, "'woocommerce.product.delete'=>'woocommerce.product.create'", 'Signed management recovery must bind product deletion to its exact recreate handler.');
$contains($compactWooRunner, "'woocommerce.product.delete'===(\$rollback['action']??null)", 'WooCommerce product create rollback must have an independent absence verification route.');
$contains($compactWooRunner, "'woocommerce.product.create'===(\$rollback['action']??null)", 'WooCommerce product delete rollback must have an independent recreate verification route.');
$contains($woocommerceActions, "WooCommerce product create failed; original absence restored and independently verified.", 'WooCommerce product creation must distinguish verified restoration.');
$contains($woocommerceActions, "WooCommerce product delete failed; original product state was restored and independently verified.", 'WooCommerce product deletion must distinguish verified restoration.');
$contains($runner, "WooCommerce product create failed; original absence restored and independently verified.", 'Runner failure audit must independently verify the create absence restoration.');
$contains($runner, "WooCommerce product delete failed; original product state was restored and independently verified.", 'Runner failure audit must independently verify the delete state restoration.');
$contains($compactWooRunner, '$woocommerce_product_probe_invalid=\'woocommerce.product.update\'===$action', 'WooCommerce product preflight must validate the complete product and stock before-image.');
$contains($compactWooRunner, "!in_array(\$action,array('elementor.patch_element','elementor.replace_document','elementor.form_upsert','woocommerce.product.update','woocommerce.product.create','woocommerce.product.delete','media.update','media.assign','media.import','media.rename','media.regenerate','gutenberg.patch','gutenberg.replace','site_editor.template.update','site_editor.global_styles.update','core.update'),true)&&", 'WooCommerce product preflight must bypass the unrelated CSS-only snapshot branch.');
$contains($compactWooRunner, "'woocommerce.product.update'===(\$rollback['action']??null)", 'WooCommerce product rollback must have an independent restore inspection route.');
$contains($compactWooRunner, "woocommerce.product.get", 'WooCommerce product rollback verification must use an independent product read.');
$contains($compactWooPolicy, "'woocommerce.product.update'=>'woocommerce.product.update'", 'Signed management recovery must bind product updates to their exact restore action.');
$contains($compactWooActions, "'_rollback'=>array('action'=>'woocommerce.product.update','payload'=>\$this->product_rollback_payload(\$before),),", 'Product preview and execution must carry the complete original product rollback snapshot.');
$contains($compactWooActions, "\$result['readback_verified']=hash_equals(Fingerprint::make(\$after),\$result['fingerprint']);", 'Product writes must compare the actual saved product readback to the proposed state.');

$contains($woocommerceActions, "\$write_error = new RuntimeException( 'WooCommerce product update readback did not match the requested state.' );", 'WooCommerce product writes must recover from readback mismatches.');
$contains($woocommerceActions, "WooCommerce product update failed; original product state was restored and independently verified.", 'WooCommerce product writes must distinguish verified restoration.');
$contains($woocommerceActions, "WooCommerce product update outcome is unknown; original product state could not be independently verified.", 'WooCommerce product writes must fail closed when restoration cannot be verified.');
$contains($runner, "WooCommerce product update failed; original product state was restored and independently verified.", 'Runner failure audit must independently verify restored product and stock state.');

$contains($compactWooAdapter, "'manage_stock'=>(bool)\$product->get_manage_stock()", 'Product snapshots must include stock-management state.');
$contains($compactWooAdapter, "'stock_quantity'=>\$product->get_stock_quantity()", 'Product snapshots must include stock quantity.');
$contains($compactWooAdapter, "'stock_status'=>(string)\$product->get_stock_status()", 'Product snapshots must include stock status.');
$contains($compactWooAdapter, "'backorders'=>(string)\$product->get_backorders()", 'Product snapshots must include backorder policy.');

$mediaAdapter = $read('plugin/wordpressconnector/includes/Adapters/class-mediaadapter.php');
$mediaActions = $read('plugin/wordpressconnector/includes/Adapters/trait-mediaadapteractions.php');
$compactMediaRunner = preg_replace('/\s+/', '', $runner);
$compactMediaPolicy = preg_replace('/\s+/', '', $securityPolicy);
$compactMediaAdapter = preg_replace('/\s+/', '', $mediaAdapter);
$compactMediaActions = preg_replace('/\s+/', '', $mediaActions);
$contains($compactMediaRunner, "media(?=\\.update|\\.assign|\\.import|\\.rename|\\.regenerate)", 'All media write routes must enter the protected management boundary.');
$contains($allowlist, "'media.update'", 'Media metadata updates must be explicitly admitted by the central recovery allowlist.');
$contains($allowlist, "'media.assign'", 'Media assignments must be explicitly admitted by the central recovery allowlist.');
$contains($allowlist, "'media.import'", 'Media imports must be explicitly admitted by the central recovery allowlist.');
$contains($allowlist, "'media.rename'", 'Media renames must be explicitly admitted by the central recovery allowlist.');
$contains($allowlist, "'media.regenerate'", 'Media regenerations must be explicitly admitted by the central recovery allowlist.');
$contains($compactMediaRunner, '$media_import_probe_invalid=\'media.import\'===$action', 'Media import preflight must validate the trash rollback template.');
$contains($compactMediaRunner, '$media_rename_probe_invalid=\'media.rename\'===$action', 'Media rename preflight must validate the exact original-name restore package.');
$contains($compactMediaRunner, '$media_regenerate_probe_invalid=\'media.regenerate\'===$action', 'Media regenerate preflight must validate the exact original-metadata restore package.');
$contains($compactMediaRunner, "in_array(\$action,array('media.import','media.rename','media.regenerate'),true)", 'Runner must derive media lifecycle recovery from the exact preview rollback package.');
$contains($compactMediaPolicy, "'media.import'=>'post.trash'", 'Signed management recovery must bind media imports to their exact trash handler.');
$contains($compactMediaPolicy, "'media.rename'=>'media.rename'", 'Signed management recovery must bind media renames to their exact restore handler.');
$contains($compactMediaPolicy, "'media.regenerate'=>'media.regenerate'", 'Signed management recovery must bind media regenerations to their exact restore handler.');
$contains($compactMediaRunner, "'post.trash'===(\$rollback['action']??null)", 'Media import recovery must independently verify the trashed attachment.');
$contains($compactMediaRunner, "in_array(\$rollback['action']??null,array('media.update','media.rename','media.regenerate'),true)", 'Media rename and regenerate recovery must independently read back the attachment snapshot.');
$contains($compactMediaActions, "'_rollback'=>array('action'=>'post.trash','payload'=>array('id'=>0),", 'Media import preview must bind the future trash rollback template.');
$contains($compactMediaActions, "'readback_verified'=>true", 'Media lifecycle writes must report verified readback.');
$contains($mediaActions, 'WordPress media import readback verification failed.', 'Media imports must verify the imported attachment against the requested state.');
$contains($compactMediaAdapter, "'rollback_supported'=>true", 'Media renames must now support the managed rollback contract.');
$contains($compactMediaAdapter, "privatefunctionmedia_rename_restore(int\$id,array\$payload,array\$context):array", 'Media rename must implement the guarded rollback restore mode.');
$contains($mediaAdapter, 'Media rename failed; original file name restored and independently verified.', 'Media rename must distinguish verified restoration.');
$contains($runner, 'Media rename failed; original file name restored and independently verified.', 'Runner failure audit must independently verify the rename restoration.');
$contains($mediaActions, 'Media regenerate failed; original attachment metadata was restored and independently verified.', 'Media regenerate must distinguish verified restoration.');
$contains($runner, 'Media regenerate failed; original attachment metadata was restored and independently verified.', 'Runner failure audit must independently verify the regenerate restoration.');
$contains($mediaActions, 'Media regenerate outcome is unknown; original attachment metadata could not be independently verified.', 'Media regenerate recovery must fail closed when restoration cannot be verified.');
$contains($compactMediaRunner, '$media_update_probe_invalid=\'media.update\'===$action', 'Media metadata preflight must validate the complete attachment snapshot.');
$contains($compactMediaRunner, '$media_assign_probe_invalid=\'media.assign\'===$action', 'Media assignment preflight must validate the target and before-image.');
$contains($compactMediaPolicy, "'media.update'=>'media.update'", 'Signed management recovery must bind media metadata updates to their exact restore handler.');
$contains($compactMediaPolicy, "'media.assign'=>'media.assign'", 'Signed management recovery must bind media assignments to their exact restore handler.');
$contains($compactMediaRunner, "media.get", 'Media metadata recovery must independently read back the attachment snapshot.');
$contains($compactMediaRunner, "post.get", 'Featured-image recovery must independently inspect the post thumbnail assignment.');
$contains($compactMediaRunner, "woocommerce.product.get", 'Product-gallery recovery must independently inspect the WooCommerce gallery assignment.');
$contains($compactMediaRunner, "theme_mod.get", 'Custom-logo recovery must independently inspect the theme modification.');
$contains($compactMediaRunner, "option.get", 'Site-icon recovery must independently inspect the WordPress option.');
$contains($compactMediaActions, "\$result['readback_verified']=true;", 'Media metadata writes must report verified attachment readback.');
$contains($compactMediaActions, "\$result['_rollback']=array('action'=>'media.update'", 'Media metadata updates must carry an exact original attachment rollback snapshot.');
$contains($compactMediaActions, "\$result['_rollback']=array('action'=>'media.assign'", 'Media assignments must carry an exact original target rollback snapshot.');

$contains($compactMediaActions, "'attachment_id'=>\$before", 'Featured-image snapshots must wrap the scalar attachment ID before fingerprinting.');
$contains($compactMediaActions, "'value'=>\$before", 'Logo and site-icon snapshots must wrap scalar settings before fingerprinting.');
$contains($compactMediaRunner, "Fingerprint::make(array('attachment_id'=>(int)\$post['featured_media']))", 'Featured-image recovery must compare the wrapped scalar snapshot fingerprint.');
$contains($compactMediaRunner, "Fingerprint::make(array('value'=>(int)(\$observed['value']??0)))", 'Logo and site-icon recovery must compare the wrapped scalar snapshot fingerprint.');


$contains($compactMediaActions, "Fingerprint::assert_prewrite_state(\$before,\$context)", 'Media writes must compare the current target fingerprint immediately before mutation.');
$contains($compactMediaAdapter, "privatefunctionapply_update(array\$payload,?bool&\$write_confirmed=null):void", 'Media metadata writes must track confirmed provider storage before deciding whether recovery is allowed.');
$contains($compactMediaAdapter, "'mime_type'=>(string)\$post->post_mime_type", 'Media rollback snapshots must preserve attachment identity and original file metadata.');
$contains($compactMediaAdapter, "'metadata'=>wp_get_attachment_metadata(\$id)", 'Media rollback snapshots must include the original attachment metadata.');

$contains($mediaActions, "Media update failed; original attachment metadata was restored and independently verified.", 'Media metadata mismatch recovery must distinguish verified restoration.');
$contains($mediaActions, "Media update outcome is unknown; original attachment state could not be independently verified.", 'Media metadata recovery must fail closed when restoration cannot be verified.');
$contains($mediaActions, "Media assignment failed; original assignment was restored and independently verified.", 'Media assignment mismatch recovery must distinguish verified restoration.');
$contains($mediaActions, "Media assignment outcome is unknown;", 'Media assignment recovery must fail closed when restoration cannot be verified.');



$contains($runner, "'yoast.features.update', 'yoast.templates.update',", 'Yoast template updates must be admitted only through verified recovery preflight.');
$contains($runner, "'yoast.templates.update' === \$action ? false", 'Yoast template preflight must validate the template snapshot without falling through to the CSS guard.');
$contains($runner, "'yoast.templates.restore' === ( \$rollback['action'] ?? null )", 'Yoast template recovery must have an independent restore inspection route.');
$contains($runner, "'yoast.templates.inspect'", 'Yoast template recovery must be independently read back through inspect.');
$contains($runner, "'yoast.templates.update' === \$action", 'Runner must recognize Yoast template recovery failures.');
$contains($yoastTemplates, "'expected_restored_fingerprint' => \$before_hash", 'Yoast template rollback must bind the original-state fingerprint.');
$contains($yoastTemplates, "'readback_verified'] = true", 'Yoast template writes must report verified provider readback.');
$contains($yoastTemplates, 'Yoast template update outcome is unknown; recovery could not be independently verified.', 'Yoast template recovery must fail closed when compensation cannot be verified.');
$contains($yoastTemplates, 'Yoast template update failed; original options restored and independently verified.', 'Yoast template recovery must distinguish verified restoration from unknown outcome.');
$contains($runner, "'plugin.settings.update', 'yoast.features.update',", 'Yoast feature updates must be admitted only through the verified recovery preflight.');
$contains($runner, "'yoast.features.restore' === ( \$rollback['action'] ?? null )", 'Yoast feature recovery must have an independent restore inspection route.');
$contains($runner, "'yoast.features.inspect'", 'Yoast feature recovery must be independently read back through its inspect action.');
$contains($runner, "'yoast.features.update' === \$action", 'Central Runner must recognize Yoast feature recovery failures.');
$contains($yoastFeatures, "'expected_restored_fingerprint' => \$before_hash", 'Yoast feature rollback must retain the original-state fingerprint.');
$contains($yoastFeatures, "'readback_verified'] = true", 'Yoast feature writes must report verified provider readback.');
$contains($yoastFeatures, 'Yoast feature update outcome is unknown; recovery could not be independently verified.', 'Yoast feature recovery must fail closed when compensation cannot be verified.');
$contains($yoastFeatures, 'Yoast feature update failed; original options restored and independently verified.', 'Yoast feature recovery must distinguish verified restoration from an unknown outcome.');
if (substr_count($yoastFeatures, 'public function restore(') !== 1) {
    throw new RuntimeException('Yoast feature adapter must expose exactly one compatible restore handler.');
}
$contains($yoastFeatures, "'Yoast feature rollback readback fingerprint mismatch.'", 'Yoast feature restore must verify the complete restored-state fingerprint.');
$contains($yoastFeatures, "'readback_verified'] = true", 'Yoast feature restore must return a verified readback receipt.');
$contains($runner, "Yoast feature update failed; original options restored and independently verified.", 'Runner must independently inspect and health-check failed Yoast feature writes.');
$contains($runner, "\$this->management_health() ? 'restored' : 'unknown'", 'Yoast feature recovery may be certified only after the site health check.');
$contains($identity, '\'_rollback\'            => array(', 'Site identity preview does not expose its restore snapshot.');
$contains($identity, '$result[\'readback_verified\'] = true;', 'Site identity write does not report readback verification.');
$contains($settings, 'OutboundManagementAuthorization::connection_selection( $this->registry )', 'Owner consent UI must derive the bounded owner selection from the live registry.');
$contains($settings, "echo '<div class=\"wrap wpconnector-admin\"><div id=\"wpconnector-admin-root\"></div></div>'", 'Admin settings must render the single React-owned mount point.');
$contains($settings, "wp_localize_script( 'wpconnector-admin-ui', 'WPConnectorAdminUI', \$config )", 'Admin settings must localize the native WordPress UI state.');
$contains($settings, "'wpconnector-admin-ui'", 'The native admin interface must enqueue its WordPress UI asset.');
$contains($policy, 'MANAGEMENT_EXECUTION_DOMAINS', 'Domain-scoped action policy is missing.');
$contains($policy, 'MANAGEMENT_EXECUTION_SENSITIVE_SCOPE', 'Sensitive action scope is missing.');
$contains($policy, 'MANAGEMENT_EXECUTION_SYSTEM_SCOPE', 'System-update scope is missing.');
$contains($execution, 'managementExecutionOriginAllowed(siteUrl,env.OUTBOUND_MANAGEMENT_PRODUCTION_ORIGIN)', 'Execution queue is not pinned to the approved staging origin.');
$contains($execution, 'managementExecutionTargetAllowed(env,siteUrl)', 'Every execution origin must pass the exact configured target gate.');
$contains($execution, 'managementExplicitApprovalRequired(env,siteUrl)', 'Only the exact previous shared origin may use its explicit approval gate.');
$contains($read('central-mcp/src/management-site-consent.mjs'), "s.manual_write_binding_epoch=b.id||':'||g.epoch", 'Shared-site writes require the matching manually approved binding and epoch.');
$contains($read('central-mcp/staging-config.mjs'), "extra!==EXISTING_SHARED_STAGING_ORIGIN", 'Shared compatibility must reject any other configured origin.');
$contains($execution, "state='dispatched'", 'Durable execution lease state is missing.');
$contains($execution, "Dispatch deadline expired; reconcile before retry", 'Ambiguous jobs are not marked unknown before retry.');
$contains($resource, "wordpress_management_'+domain.key+'_preview", 'Domain preview MCP tools are missing.');
$contains($resource, "wordpress_management_'+domain.key+'_apply", 'Domain apply MCP tools are missing.');
$contains($oauth, 'managementExecutionOriginAllowed(env.OUTBOUND_MANAGEMENT_EXECUTION_ORIGIN,env.OUTBOUND_MANAGEMENT_PRODUCTION_ORIGIN)', 'OAuth execution policy is not pinned to staging.');
$contains($schema, 'outbound_management_execution_read_retire', 'Read-grant revocation does not retire queued execution jobs.');
$contains($schema, 'outbound_management_execution_write_retire', 'Write-grant revocation does not retire queued execution jobs.');

$primaryAction = strpos($settings, 'Beheerverbinding beheren');
$advancedDetails = strpos($settings, 'echo \'<details class="wpconnector-profile-details"><summary>\'');
$revokeAction = strpos($settings, 'Beheerrechten intrekken');
if ( false === $primaryAction || false === $advancedDetails || false === $revokeAction ||
    ! ( $primaryAction < $advancedDetails && $advancedDetails < $revokeAction ) ) {
    throw new RuntimeException('The default management screen must expose one primary action and keep revocation available under Advanced.');
}
if ( false === strpos($settings, 'value="revoke"') ||
    false === strpos($settings, 'value="approve_all"') ) {
    throw new RuntimeException('The unified management UI must preserve both approval and revocation handlers.');
}
$contains($settings, 'Centrale schrijftoestemming en OAuth blijven afzonderlijk vereist.', 'Simplified UI must retain separate central write and OAuth authorization requirements.');

$gutenbergAdapter = $read('plugin/wordpressconnector/includes/Adapters/class-gutenbergadapter.php');
$siteEditorAdapter = $read('plugin/wordpressconnector/includes/Adapters/class-siteeditoradapter.php');
$compactGutenbergRunner = preg_replace('/\s+/', '', $runner);
$compactSiteEditorRunner = preg_replace('/\s+/', '', $runner);
$compactGutenbergAdapter = preg_replace('/\s+/', '', $gutenbergAdapter);
$compactSiteEditorAdapter = preg_replace('/\s+/', '', $siteEditorAdapter);
$contains($compactGutenbergRunner, "gutenberg(?=\\.patch|\\.replace)", 'Gutenberg block writes must be classified as protected management mutations.');
$contains($allowlist, "'gutenberg.patch'", 'Gutenberg patch must be admitted only through central recovery preflight.');
$contains($allowlist, "'gutenberg.replace'", 'Gutenberg replace must be admitted only through central recovery preflight.');
$contains($allowlist, "'site_editor.template.update'", 'Site Editor template updates must be admitted only through central recovery preflight.');
$contains($compactSiteEditorRunner, "site_editor(?=\\.template\\.update|\\.global_styles\\.update)", 'Site Editor template writes must be classified as protected management mutations.');
$contains($compactGutenbergRunner, '$gutenberg_probe_invalid=in_array($action,array(\'gutenberg.patch\',\'gutenberg.replace\'),true)', 'Gutenberg preflight must validate the full serialized document and exact rollback snapshot.');
$contains($compactSiteEditorRunner, '$site_editor_template_probe_invalid=\'site_editor.template.update\'===$action', 'Site Editor preflight must validate active-theme identity and original template bytes.');
$contains($compactMediaPolicy, "'gutenberg.patch'=>'gutenberg.replace'", 'Gutenberg patch must be bound to full-document restoration.');
$contains($compactMediaPolicy, "'gutenberg.replace'=>'gutenberg.replace'", 'Gutenberg replace must be bound to full-document restoration.');
$contains($compactMediaPolicy, "'site_editor.template.update'=>'site_editor.template.restore'", 'Site Editor updates must be bound to exact template restoration.');
$contains($compactGutenbergRunner, "gutenberg.inspect", 'Gutenberg recovery must independently inspect the restored block tree.');
$contains($compactSiteEditorRunner, "site_editor.template.inspect", 'Site Editor recovery must independently inspect restored template bytes.');
$contains($compactGutenbergAdapter, "Fingerprint::assert_prewrite_state(parse_blocks(\$before_content),\$context)", 'Gutenberg writes must compare the current block fingerprint immediately before mutation.');
$contains($compactGutenbergAdapter, "expected_after_fingerprint", 'Gutenberg rollback must bind to the exact post-write block fingerprint.');

$contains($compactGutenbergAdapter, "'expected_after_fingerprint'=>\$after_fingerprint", 'Gutenberg preview rollback must bind to the exact requested post-write block fingerprint.');
$contains($compactSiteEditorAdapter, "'expected_after_content_sha256'=>hash('sha256',\$content)", 'Site Editor preview rollback must bind to the requested post-write content hash.');
$contains($compactSiteEditorAdapter, "\$result['readback_verified']=true;", 'Site Editor writes must return an independently verified readback receipt.');

$contains($compactSiteEditorAdapter, "Fingerprint::assert_prewrite_state(\$before,\$context)", 'Site Editor writes must compare the complete template state immediately before mutation.');
$contains($compactSiteEditorAdapter, "expected_after_content_sha256", 'Site Editor rollback must bind to the exact post-write content hash.');
$contains($gutenbergAdapter, 'Gutenberg update failed; original block content was restored and independently verified.', 'Gutenberg content mismatch recovery must distinguish verified restoration.');
$contains($gutenbergAdapter, 'Gutenberg update outcome is unknown; original block content could not be independently verified.', 'Gutenberg recovery must fail closed when restoration cannot be verified.');
$contains($siteEditorAdapter, 'Site Editor template update failed; original content was restored and independently verified.', 'Site Editor mismatch recovery must distinguish verified restoration.');
$contains($siteEditorAdapter, 'Site Editor template update outcome is unknown; original content could not be independently verified.', 'Site Editor recovery must fail closed when restoration cannot be verified.');
$contains($allowlist, "'site_editor.global_styles.update'", 'Global styles updates must be admitted only through central recovery preflight.');
$contains($compactSiteEditorRunner, "site_editor(?=\\.template\\.update|\\.global_styles\\.update)", 'Global styles writes must be classified as protected management mutations.');
$contains($compactSiteEditorRunner, '$site_editor_global_styles_probe_invalid=\'site_editor.global_styles.update\'===$action', 'Global styles preflight must validate the complete before package and exact restore record.');
$contains($compactMediaPolicy, "'site_editor.global_styles.update'=>'site_editor.global_styles.restore'", 'Global styles updates must be bound to exact global styles restoration.');
$contains($compactSiteEditorRunner, "'site_editor.global_styles.restore'===(\$rollback['action']??null)", 'Global styles recovery must independently verify the restored configuration.');
$contains($compactSiteEditorRunner, "\$this->registry->execute('site_editor.global_styles.restore',\$expected,array_merge(\$read_context,array('rollback_mode'=>true)))", 'Global styles recovery must probe the comparable user-post state in restore dry-run mode.');
$siteEditorActions = $read('plugin/wordpressconnector/includes/Adapters/trait-siteeditoractions.php');
$compactSiteEditorActions = preg_replace('/\s+/', '', $siteEditorActions);
$contains($compactSiteEditorActions, 'publicfunctionglobal_styles_update(array$payload,array$context):array', 'Global styles update handler is missing.');
$contains($compactSiteEditorActions, 'publicfunctionglobal_styles_restore(array$payload,array$context):array', 'Global styles restore handler is missing.');
$contains($siteEditorActions, 'Global styles update failed; original settings and styles were restored and independently verified.', 'Global styles mismatch recovery must distinguish verified restoration.');
$contains($siteEditorActions, 'Global styles update outcome is unknown; original settings and styles could not be independently verified.', 'Global styles recovery must fail closed when restoration cannot be verified.');
$contains($runner, 'Global styles update failed; original settings and styles were restored and independently verified.', 'Runner failure audit must independently verify the global styles restoration.');
$contains($compactSiteEditorActions, "'expected_after_fingerprint'=>\$requested_fingerprint", 'Global styles preview rollback must bind to the exact requested post-write fingerprint.');

// Regression (live-found 2026-12-24): WordPress returns false from
// update_option() when the stored value is unchanged, so a failure event
// that did not change must never be reported as a persistence failure; the
// original operation error has to survive. The failure-audit path may only
// judge persistence by the independent read-back comparison.
if (strpos($runner, 'Management failure audit could not be persisted.') !== false) {
    throw new RuntimeException('Failure audit persistence must not be judged by the update_option return value; an unchanged failure event masked the original error.');
}
$contains($runner, 'verify_batch_audit( $audit_key, $event );', 'Failure audit must be proven by the independent read-back comparison.');


echo "PASS: domain-scoped signed management execution, exact owner grants, preview fingerprints, guarded rollback, readback and staging-only defaults\n";
