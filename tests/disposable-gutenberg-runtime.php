<?php
/** Test-only: native Gutenberg and Runner on an isolated GitHub Actions WordPress. */
if (!defined('WP_CLI') || !WP_CLI || getenv('GITHUB_ACTIONS') !== 'true'
    || getenv('WPCONNECTOR_QA_DISPOSABLE') !== '1' || wp_get_environment_type() !== 'local'
    || home_url('/') !== 'http://127.0.0.1:8765/' || realpath(ABSPATH) !== realpath(getenv('RUNNER_TEMP') . '/connector-gutenberg-wordpress')
    || WPCONNECTOR_VERSION !== '1.20.19') {
    throw new RuntimeException('Unexpected fixture environment.');
}
use Webactueel\WordPressConnector\Adapters\GutenbergAdapter;
use Webactueel\WordPressConnector\Runtime\Registry;
use Webactueel\WordPressConnector\Runtime\Runner;
use Webactueel\WordPressConnector\Runtime\Request;
use Webactueel\WordPressConnector\Runtime\ProcessedStore;
use Webactueel\WordPressConnector\Runtime\SnapshotStore;
use Webactueel\WordPressConnector\Security\Policy;

$check = static function (bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
    echo "PASS $label\n";
};
$check(current_user_can('manage_options'), 'fixture administrator');
Policy::setPublicRepositoryContext(false);
putenv('WPCONNECTOR_ALLOW_WRITES=1');
putenv('WPCONNECTOR_ALLOW_PRIVILEGED=1');
$registry = new Registry();
$adapter = new GutenbergAdapter();
$adapter->register($registry);
$runner = new Runner($registry, new SnapshotStore(), new ProcessedStore());
$admin = get_current_user_id();
$subscriber = get_user_by('login', 'fixture-reader');
$check($subscriber instanceof WP_User && in_array('subscriber', $subscriber->roles, true), 'real subscriber account');
$original = '<!-- wp:group --><div class="wp-block-group"><!-- wp:paragraph --><p>Original fixture</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>Sibling fixture</p><!-- /wp:paragraph --></div><!-- /wp:group -->';
$id = wp_insert_post(wp_slash(array('post_title'=>'Gutenberg fixture', 'post_status'=>'publish', 'post_type'=>'page', 'post_content'=>$original)), true);
$check(is_int($id) && $id > 0 && get_post($id)->post_content === $original, 'native block document persisted');
$run = static function (string $request_id, string $action, array $payload, bool $dry=true, bool $confirm=false, ?string $fingerprint=null) use ($runner): array {
    $request = array('version'=>1,'request_id'=>$request_id,'action'=>$action,'payload'=>$payload,'dry_run'=>$dry,'confirm'=>$confirm);
    if ($fingerprint !== null) $request['expected_fingerprint'] = $fingerprint;
    return $runner->run(Request::fromArray($request));
};
$inspect = $run('gutenberg-read-fixture', 'gutenberg.inspect', array('id'=>$id));
$blocks = $inspect['data']['blocks'] ?? array();
$fp = $inspect['data']['fingerprint'] ?? '';
$check(($inspect['ok'] ?? false) === true && count($blocks) === 1 && count($blocks[0]['innerBlocks']) === 2 && preg_match('/^[a-f0-9]{64}$/', $fp) === 1, 'real nested Gutenberg parse and fingerprint');
$patch = array('id'=>$id,'path'=>array(0,0),'innerHTML'=>'<p>Changed fixture</p>');
$preview = $run('gutenberg-preview-fixture','gutenberg.patch',$patch);
$check(($preview['ok'] ?? false) === true && get_post($id)->post_content === $original, 'dry run does not persist');
$denied = $run('gutenberg-no-confirm-fixture','gutenberg.patch',$patch,false,false,$fp);
$check(($denied['ok'] ?? true) === false && get_post($id)->post_content === $original, 'unconfirmed mutation rejected');
wp_set_current_user($subscriber->ID);
$check(!current_user_can('edit_post', $id), 'subscriber lacks actual document edit capability');
foreach (array(true,false) as $dry) {
    $denied = $run('gutenberg-deny-'.($dry?'preview':'write'),'gutenberg.patch',$patch,$dry,!$dry,$fp);
    $check(($denied['ok'] ?? true) === false && get_post($id)->post_content === $original, 'subscriber preview/write rejected');
}
wp_set_current_user($admin);
$bad = $run('gutenberg-invalid-path','gutenberg.patch',array_replace($patch,array('path'=>array(0,'abc'))));
$check(($bad['ok'] ?? true) === false && get_post($id)->post_content === $original, 'invalid block path rejected');
$write = $run('gutenberg-write-fixture','gutenberg.patch',$patch,false,true,$fp);
$after = get_post($id)->post_content;
$parsed = parse_blocks($after);
$check(($write['ok'] ?? false) === true && ($write['data']['rollback_request_id'] ?? '') === 'gutenberg-write-fixture' && $parsed[0]['innerBlocks'][0]['innerHTML'] === '<p>Changed fixture</p>' && $parsed[0]['innerBlocks'][1]['innerHTML'] === '<p>Sibling fixture</p>', 'nested patch, database readback and sibling preservation');
$replay = $run('gutenberg-write-fixture','gutenberg.patch',$patch,false,true,$fp);
$check(($replay['ok'] ?? false) === true && ($replay['data']['idempotent_replay'] ?? false) === true && get_post($id)->post_content === $after, 'durable idempotent replay');
$stale = $run('gutenberg-stale-fixture','gutenberg.patch',array_replace($patch,array('innerHTML'=>'<p>Stale fixture</p>')),false,true,$fp);
$check(($stale['ok'] ?? true) === false && get_post($id)->post_content === $after, 'stale fingerprint blocks second write');
$rollback = $run('gutenberg-rollback-fixture','connector.rollback',array('request_id'=>'gutenberg-write-fixture'),false,true);
$check(($rollback['ok'] ?? false) === true && get_post($id)->post_content === $original, 'durable rollback restores exact serialized bytes');
Policy::setPublicRepositoryContext(true);
$blocked = $run('gutenberg-public-denied','gutenberg.patch',$patch,false,true,$fp);
$check(($blocked['ok'] ?? true) === false && get_post($id)->post_content === $original, 'public repository action remains denied');
Policy::setPublicRepositoryContext(false);
echo "GUTENBERG REAL DATABASE AND AUTHORIZATION PASS\n";
