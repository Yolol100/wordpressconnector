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
if (strpos($coreActions, 'Term contains assigned content; reassign that content to another term before deletion.') === false) {
    throw new RuntimeException('Terms carrying content must not be deleted without reassignment.');
}
if (strpos($systemActions, 'current or Connector-paired administrator account') === false) {
    throw new RuntimeException('Current and Connector-paired administrator accounts must be protected.');
}
echo "PASS: comment moderation, term deletion and connected administrator safeguards\n";
