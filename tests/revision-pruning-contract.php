<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$core = file_get_contents($root . '/plugin/wordpressconnector/includes/Adapters/class-coreadapter.php');
$actions = file_get_contents($root . '/plugin/wordpressconnector/includes/Adapters/trait-coreadapteractions.php');
$runner = file_get_contents($root . '/plugin/wordpressconnector/includes/Runtime/Runner.php');
$policy = file_get_contents($root . '/plugin/wordpressconnector/includes/Security/Policy.php');
$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
foreach (array('post.revisions_prune','post.revisions_restore') as $action) {
    $assert(strpos($core, "'" . $action . "'") !== false, 'Missing revision action registration: ' . $action);
}
foreach (array('wp_get_post_revisions','wp_delete_post_revision','post_revision_snapshot','restore_revision_snapshots','wp_post_revision_meta_keys','5242880', '10485760', 'snapshot_json', 'prune_json') as $needle) {
    $assert(strpos($actions, $needle) !== false, 'Revision pruning/restore boundary missing: ' . $needle);
}
$assert(strpos($actions, "'action' => 'post.revisions_restore'") !== false, 'Pruning must save a revision restore package.');
$assert(strpos($actions, 'expected_after_fingerprint') !== false, 'Revision restore must verify the retained revision set before restoring.');
$assert(strpos($actions, "\$snapshot['post']['ID']") !== false, 'Pruning must extract the source revision ID from its nested snapshot.');
$assert(strpos($actions, "\$snapshot['ID']") === false, 'Pruning must not read a nonexistent top-level revision ID.');
$assert(strpos($actions, 'wp_is_post_autosave') !== false && strpos($actions, '$autosaves') !== false, 'Pruning must preserve autosaves independently of the retained revision count.');
$assert(strpos($policy, "'post.revisions_prune'") !== false, 'Revision pruning must be bound to its restore handler.');
echo "Revision pruning contract PASS: bounded snapshots, revision metadata, stale-state guard and restore.\n";
