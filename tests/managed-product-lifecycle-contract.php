<?php
/**
 * Contract 15: WooCommerce product create/delete under the managed route.
 *
 * Product creation must verify identity plus core fields by independent
 * readback and compensate to the original absence on mismatch. Product
 * deletion is a high-risk write: the complete product state is captured as
 * a durable restore package before removal, and restore recreates the
 * product from that package under a new ID, linked to the original ID.
 *
 * @package WordPressConnector
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$read = static function (string $path) use ($root): string {
    $content = file_get_contents($root . '/' . $path);
    if (!is_string($content)) {
        throw new RuntimeException('Unable to read product lifecycle source: ' . $path);
    }
    return $content;
};
$contains = static function (string $source, string $needle, string $message): void {
    if (strpos($source, $needle) === false) {
        throw new RuntimeException($message);
    }
};
$actions = $read('plugin/wordpressconnector/includes/Adapters/trait-woocommerceadapteractions.php');
$adapter = $read('plugin/wordpressconnector/includes/Adapters/WooCommerceAdapter.php');
$policy  = $read('plugin/wordpressconnector/includes/Security/Policy.php');
$runner  = $read('plugin/wordpressconnector/includes/Runtime/Runner.php');
$catalog = $read('docs/ACTION-CATALOG.md');

$compactActions = preg_replace('/\s+/', '', $actions);
$compactAdapter = preg_replace('/\s+/', '', $adapter);
$compactPolicy  = preg_replace('/\s+/', '', $policy);

// Registration: delete is a privileged (owner-gated) mutation; create stays
// a plain mutation whose managed admission comes from the Runner allowlist.
$contains($compactAdapter, "'woocommerce.product.delete',array(\$this,'productDelete'),array('mutation'=>true,'privileged'=>true,", 'Product delete must be registered as a privileged mutation.');
$contains($catalog, '| `woocommerce.product.delete` | mutation, privileged |', 'Product delete must be catalogued with its exact security descriptor.');
$contains($compactActions, 'publicfunctionproduct_delete(array$payload,array$context):array', 'Product delete handler is missing.');

// Delete captures the complete snapshot package before any mutation, and
// the restore package links the original product ID to its recreation.
$contains($compactActions, "\$restore_payload['restored_from_id']=\$id;", 'Delete restore package must record the original product ID.');
$contains($compactActions, "\$restore_payload['expected_after_fingerprint']=Fingerprint::make(\$absence);", 'Delete restore package must bind the post-delete absence fingerprint.');
$contains($compactActions, "\$restore_payload['expected_restored_fingerprint']=Fingerprint::make(\$identity);", 'Delete restore package must bind the original product identity fingerprint.');
$deletePos   = strpos($compactActions, 'functionproduct_delete');
$snapshotPos = strpos($compactActions, '$before=$this->product_snapshot($product);', $deletePos);
$deleteCall  = strpos($compactActions, '$product->delete(true)', $deletePos);
if (false === $deletePos || false === $snapshotPos || false === $deleteCall || ! ($snapshotPos < $deleteCall)) {
    throw new RuntimeException('Product delete must snapshot the complete product state before deleting.');
}
$contains($actions, 'WooCommerce product variations are removed through their parent product.', 'Product delete must refuse standalone variations.');
$contains($actions, 'WooCommerce variable products with variations cannot be deleted through this action.', 'Product delete must refuse variable products that still own variations.');
$contains($actions, 'WooCommerce product delete failed; original product state was restored and independently verified.', 'Product delete must distinguish verified restoration.');
$contains($actions, 'WooCommerce product delete outcome is unknown; manual reconciliation is required.', 'Product delete must fail closed when the outcome cannot be verified.');

// Create verifies identity plus core fields on a fresh readback and
// compensates back to the original absence when the readback mismatches.
$contains($compactActions, "'readback_verified'=>true,", 'Product create must report verified readback.');
$contains($actions, 'WooCommerce product create readback did not match the requested state.', 'Product create must detect readback mismatches.');
$contains($actions, 'WooCommerce product create failed; original absence restored and independently verified.', 'Product create must distinguish verified absence restoration.');
$contains($actions, 'WooCommerce product create outcome is unknown; manual reconciliation is required.', 'Product create must fail closed when compensation cannot be verified.');
$contains($compactActions, "'action'=>'woocommerce.product.delete',", 'Product create must carry the exact delete rollback record.');
$createPos  = strpos($actions, 'public function product_create');
$deleteFnPos = strpos($actions, 'public function product_delete');
if (false === $createPos || false === $deleteFnPos || false !== strpos(substr($actions, $createPos, $deleteFnPos - $createPos), 'post.trash')) {
    throw new RuntimeException('Product create must no longer fall back to a bare trash rollback.');
}

// Both directions support the guarded rollback mode with exact receipts.
$contains($compactActions, "'restored'=>true,'readback_verified'=>true,'fingerprint'=>\$expected_restored,'restored_from_id'=>\$restored_from_id,", 'Product restore must return the exact verified restore receipt linking old and new IDs.');
$contains($actions, 'WooCommerce product restore refused: the original product still exists.', 'Product restore must refuse to overwrite a live product.');
$contains($actions, 'WooCommerce product delete recovery state changed or is missing its fingerprint.', 'Product delete recovery must fail closed on fingerprint drift.');

// Central bindings are symmetric and the Runner independently verifies
// both restorations instead of trusting handler self-reports.
$contains($compactPolicy, "'woocommerce.product.create'=>'woocommerce.product.delete'", 'Central recovery must bind create to delete.');
$contains($compactPolicy, "'woocommerce.product.delete'=>'woocommerce.product.create'", 'Central recovery must bind delete to create.');
$compactRunner = preg_replace('/\s+/', '', $runner);
$contains($compactRunner, "'id'=>0,'would_create'=>\$probe['would_create'],'expected_after_fingerprint'=>Fingerprint::make(\$probe['would_create']),'expected_restored_fingerprint'=>\$probe['_current_fingerprint'],", 'Runner must bind the future delete to the exact previewed create.');
$contains($runner, 'management_product_candidates', 'Runner must independently search the catalog when verifying a recreated product.');
$contains($runner, "'woocommerce.product.create' === \$action", 'Runner must recognize product create recovery failures.');
$contains($runner, "'woocommerce.product.delete' === \$action", 'Runner must recognize product delete recovery failures.');

echo "PASS: managed WooCommerce product create/delete lifecycle, snapshot restore package and independent verification\n";
