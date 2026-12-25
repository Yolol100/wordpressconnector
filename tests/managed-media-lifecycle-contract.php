<?php
/**
 * Contract 16: media import/rename/regenerate under the managed route.
 *
 * Imports verify the imported attachment against the requested state and
 * are compensated by trashing the new attachment. Renames and metadata
 * regenerations capture an exact before-state restore package, verify by
 * fresh readback and restore through a guarded rollback mode; the Runner
 * independently verifies every restoration instead of trusting receipts.
 *
 * @package WordPressConnector
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$read = static function (string $path) use ($root): string {
    $content = file_get_contents($root . '/' . $path);
    if (!is_string($content)) {
        throw new RuntimeException('Unable to read media lifecycle source: ' . $path);
    }
    return $content;
};
$contains = static function (string $source, string $needle, string $message): void {
    if (strpos($source, $needle) === false) {
        throw new RuntimeException($message);
    }
};
$actions = $read('plugin/wordpressconnector/includes/Adapters/trait-mediaadapteractions.php');
$adapter = $read('plugin/wordpressconnector/includes/Adapters/class-mediaadapter.php');
$core    = $read('plugin/wordpressconnector/includes/Adapters/trait-coreadapteractions.php');
$policy  = $read('plugin/wordpressconnector/includes/Security/Policy.php');
$runner  = $read('plugin/wordpressconnector/includes/Runtime/Runner.php');

$compactActions = preg_replace('/\s+/', '', $actions);
$compactAdapter = preg_replace('/\s+/', '', $adapter);
$compactCore    = preg_replace('/\s+/', '', $core);
$compactPolicy  = preg_replace('/\s+/', '', $policy);
$compactRunner  = preg_replace('/\s+/', '', $runner);

// Import: the preview binds a placeholder trash rollback; the applied
// import verifies identity, file, parent and requested fields on a fresh
// snapshot before reporting verified readback.
$contains($compactActions, "'_rollback'=>array('action'=>'post.trash','payload'=>array('id'=>0),", 'Media import preview must bind the placeholder trash rollback.');
$contains($compactActions, "'_rollback'=>array('action'=>'post.trash','payload'=>array('id'=>(int)\$attachment_id),", 'Media import must carry the exact trash rollback for the new attachment.');
$contains($actions, 'WordPress media import readback verification failed.', 'Media import must detect readback mismatches against the requested state.');
$contains($compactActions, "'media'=>\$readback,'readback_verified'=>true,", 'Media import must report the verified fresh snapshot.');

// Post trash gains a rollback-mode receipt so an import compensation is
// proven by the trash status readback, never by self-report alone.
$contains($compactCore, "if(!empty(\$context['rollback_mode'])){if('trash'!==(\$result['post']['status']??null))", 'Post trash rollback mode must verify the trash status readback.');
$contains($compactCore, "\$result['restored']=true;\$result['readback_verified']=true;", 'Post trash rollback mode must return the verified restore receipt.');

// Rename: preview and applied results carry the exact original-name
// restore package; rollback mode renames back through the guarded path.
$contains($compactAdapter, "'rollback_supported'=>true", 'Media rename must declare rollback support.');
$contains($compactAdapter, "'filename'=>\$old_name,'expected_restored_fingerprint'=>Fingerprint::make(\$before)", 'Media rename preview must bind the original file name and fingerprint.');
$contains($compactAdapter, "'metadata'=>\$before['metadata']", 'Media rename restore package must carry the complete original metadata.');
$contains($compactAdapter, "'expected_after_fingerprint'=>Fingerprint::make(\$readback)", 'Media rename must bind the renamed-state fingerprint for recovery.');
$contains($compactAdapter, "privatefunctionmedia_rename_restore(int\$id,array\$payload,array\$context):array", 'Media rename rollback restore handler is missing.');
$contains($adapter, 'Media rename recovery state changed since the managed write.', 'Media rename recovery must fail closed on after-state drift.');
$contains($adapter, 'Media rename failed; original file name restored and independently verified.', 'Media rename must distinguish verified restoration.');
$contains($adapter, 'Image rename aborted and original WordPress attachment state could not be verified.', 'Media rename must fail closed when restoration cannot be verified.');

// Regenerate: preview and applied results carry the original-metadata
// restore package; rollback mode writes the recorded metadata back and
// verifies the complete attachment snapshot fingerprint.
$contains($compactActions, "privatefunctionmedia_regenerate_restore(int\$id,array\$payload,array\$context):array", 'Media regenerate rollback restore handler is missing.');
$contains($compactActions, "'metadata'=>\$before,'expected_restored_fingerprint'=>Fingerprint::make(\$before_snapshot)", 'Media regenerate must bind the original metadata restore package.');
$contains($compactActions, "\$rollback['payload']['expected_after_fingerprint']=Fingerprint::make(\$after_snapshot);", 'Media regenerate must bind the regenerated-state fingerprint for recovery.');
$contains($actions, 'Media regenerate failed; original attachment metadata was restored and independently verified.', 'Media regenerate must distinguish verified restoration.');
$contains($actions, 'Media regenerate outcome is unknown; original attachment metadata could not be independently verified.', 'Media regenerate must fail closed when restoration cannot be verified.');
$contains($actions, 'Media regenerate recovery state changed since the managed write.', 'Media regenerate recovery must fail closed on after-state drift.');

// Central bindings and Runner admission, derivation and verification.
$contains($compactPolicy, "'media.import'=>'post.trash'", 'Central recovery must bind media import to post trash.');
$contains($compactPolicy, "'media.rename'=>'media.rename'", 'Central recovery must bind media rename to itself.');
$contains($compactPolicy, "'media.regenerate'=>'media.regenerate'", 'Central recovery must bind media regenerate to itself.');
$contains($compactRunner, "'media.import','media.rename','media.regenerate'", 'Runner allowlist must admit the media lifecycle actions.');
$contains($compactRunner, "in_array(\$rollback['action']??null,array('media.update','media.rename','media.regenerate'),true)", 'Runner must verify rename and regenerate restorations through the independent media read.');
$contains($compactRunner, "'post.trash'===(\$rollback['action']??null)", 'Runner must verify import compensation through the independent post read.');
$contains($runner, 'Media rename failed; original file name restored and independently verified.', 'Runner failure audit must recognize verified rename restoration.');
$contains($runner, 'Media regenerate failed; original attachment metadata was restored and independently verified.', 'Runner failure audit must recognize verified regenerate restoration.');

echo "PASS: managed media import/rename/regenerate lifecycle, restore packages and independent verification\n";
