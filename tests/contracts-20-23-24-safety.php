<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$core = file_get_contents($root . '/plugin/wordpressconnector/includes/Adapters/class-coreadapter.php');
$coreActions = file_get_contents($root . '/plugin/wordpressconnector/includes/Adapters/trait-coreadapteractions.php');
$systemActions = file_get_contents($root . '/plugin/wordpressconnector/includes/Adapters/trait-systemadapteractions.php');
if (strpos($core, "'comment.moderate'") === false || strpos($core, 'function comment_moderate') === false) {
    throw new RuntimeException('Comment moderation must expose a bounded canonical action.');
}
foreach (array("'approve' => '1'","'reject'  => '0'","'spam'    => 'spam'","'delete'  => 'trash'") as $status) {
    if (strpos($core, $status) === false) {
        throw new RuntimeException('Comment moderation status allowlist is incomplete.');
    }
}
if (strpos($coreActions, 'reassign_to') === false || strpos($coreActions, 'get_objects_in_term') === false
    || strpos($coreActions, 'term.delete_restore') === false || strpos($coreActions, 'wp_set_object_terms') === false) {
    throw new RuntimeException('Term deletion must reassign content and retain a verified restore package.');
}
if (strpos($systemActions, 'current or Connector-paired administrator account') === false) {
    throw new RuntimeException('Current and Connector-paired administrator accounts must be protected.');
}
$coreAdapter = file_get_contents($root . '/plugin/wordpressconnector/includes/Adapters/class-coreadapter.php');
if (strpos($coreAdapter, 'function term_delete_restore') === false || strpos($coreAdapter, 'wp_insert_term') === false
    || strpos($coreAdapter, 'expected_fingerprint') === false) {
    throw new RuntimeException('Term delete must restore the term and original assignments with a stale-state guard.');
}
echo "PASS: comment moderation, term deletion and connected administrator safeguards\n";
