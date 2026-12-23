<?php

declare(strict_types=1);

require_once __DIR__ . '/fixtures/wordpress-escape-fixture.php';

final class WP_Post
{
    public $ID;
    public $post_type = 'post';

    public function __construct(int $id)
    {
        $this->ID = $id;
    }
}

$GLOBALS['yoast_post_meta'] = array(
    51 => array(
        '_yoast_wpseo_title' => 'Before title',
        '_yoast_wpseo_metadesc' => 'Before description',
        '_yoast_wpseo_focuskw' => 'before keyword',
    ),
);
$GLOBALS['yoast_post_fail_once'] = false;

function get_post($id)
{
    return 51 === (int) $id ? new WP_Post(51) : null;
}
function get_post_meta($post_id, $key, $single = true)
{
    return $GLOBALS['yoast_post_meta'][$post_id][$key] ?? '';
}
function update_post_meta($post_id, $key, $value)
{
    if ($GLOBALS['yoast_post_fail_once'] && '_yoast_wpseo_metadesc' === $key) {
        $GLOBALS['yoast_post_fail_once'] = false;
        return false;
    }
    $GLOBALS['yoast_post_meta'][$post_id][$key] = $value;
    return true;
}
function delete_post_meta($post_id, $key)
{
    unset($GLOBALS['yoast_post_meta'][$post_id][$key]);
    return true;
}
function clean_post_cache($post_id)
{
    return true;
}
function sanitize_text_field($value)
{
    return trim(strip_tags((string) $value));
}
function esc_url_raw($value)
{
    return filter_var($value, FILTER_VALIDATE_URL) ? $value : '';
}

$root = dirname(__DIR__) . '/plugin/wordpressconnector/includes/';
require $root . 'Support/Json.php';
require $root . 'Support/class-fingerprint.php';
require $root . 'Security/Policy.php';
require $root . 'Runtime/class-registry.php';
require $root . 'Adapters/class-yoastadapter.php';

use Webactueel\WordPressConnector\Adapters\YoastAdapter;
use Webactueel\WordPressConnector\Runtime\Registry;
use Webactueel\WordPressConnector\Support\Fingerprint;

$registry = new Registry();
(new YoastAdapter())->register($registry);
$descriptor = $registry->descriptor('yoast.update');
if (empty($descriptor['mutation']) || empty($descriptor['privileged'])) {
    throw new RuntimeException('Per-post Yoast update must remain privileged and mutating.');
}
$expectFailure = static function (callable $callback, string $fragment): void {
    try {
        $callback();
    } catch (RuntimeException $error) {
        if (false === strpos($error->getMessage(), $fragment)) {
            throw new RuntimeException('Unexpected Yoast failure: ' . $error->getMessage());
        }
        return;
    }
    throw new RuntimeException('Expected Yoast failure: ' . $fragment);
};

$before = $registry->execute('yoast.inspect', array('id' => 51));
$changes = array('title' => 'Updated title', 'description' => 'Updated description');
$preview = $registry->execute('yoast.update', array('id' => 51, 'fields' => $changes), array('dry_run' => true));
if ($preview['_current_fingerprint'] !== $before['fingerprint']
    || $preview['after']['title'] !== $changes['title']
    || $registry->execute('yoast.inspect', array('id' => 51))['fingerprint'] !== $before['fingerprint']) {
    throw new RuntimeException('Yoast post dry-run changed state or returned an invalid preview.');
}
if (($preview['_rollback']['action'] ?? null) !== 'yoast.update'
    || ($preview['_rollback']['payload']['id'] ?? null) !== 51
    || ($preview['_rollback']['payload']['expected_after_fingerprint'] ?? null) !== Fingerprint::make($preview['after'])
    || ($preview['_rollback']['payload']['expected_restored_fingerprint'] ?? null) !== $before['fingerprint']) {
    throw new RuntimeException('Yoast post dry-run did not prepare a fingerprint-bound recovery point.');
}

$applied = $registry->execute('yoast.update', array('id' => 51, 'fields' => $changes), array('dry_run' => false));
if (true !== ($applied['readback_verified'] ?? false)
    || $registry->execute('yoast.inspect', array('id' => 51))['fields']['title'] !== 'Updated title') {
    throw new RuntimeException('Yoast post update did not verify provider readback.');
}
$restored = $registry->execute('yoast.update', $applied['_rollback']['payload'], array('rollback_mode' => true));
if (true !== ($restored['restored'] ?? false)
    || true !== ($restored['readback_verified'] ?? false)
    || $registry->execute('yoast.inspect', array('id' => 51))['fingerprint'] !== $before['fingerprint']) {
    throw new RuntimeException('Yoast post rollback did not restore and verify the original metadata.');
}

$staleApply = $registry->execute('yoast.update', array('id' => 51, 'fields' => $changes), array('dry_run' => false));
$GLOBALS['yoast_post_meta'][51]['_yoast_wpseo_title'] = 'External concurrent change';
$expectFailure(static function () use ($registry, $staleApply): void {
    $registry->execute('yoast.update', $staleApply['_rollback']['payload'], array('rollback_mode' => true));
}, 'changed since write');

$GLOBALS['yoast_post_meta'][51]['_yoast_wpseo_title'] = 'Before title';
$GLOBALS['yoast_post_meta'][51]['_yoast_wpseo_metadesc'] = 'Before description';
$GLOBALS['yoast_post_meta'][51]['_yoast_wpseo_focuskw'] = 'before keyword';
$legacyApply = $registry->execute('yoast.update', array('id' => 51, 'fields' => $changes), array('dry_run' => false));
unset($legacyApply['_rollback']['payload']['expected_restored_fingerprint']);
$legacyRestore = $registry->execute('yoast.update', $legacyApply['_rollback']['payload'], array('rollback_mode' => true));
if (true !== ($legacyRestore['readback_verified'] ?? false)) {
    throw new RuntimeException('Legacy direct Yoast rollback payload compatibility failed.');
}
$emptyApply = $registry->execute('yoast.update', array('id' => 51, 'fields' => array('title' => '')), array('dry_run' => false));
if (null !== $emptyApply['after']['title']) {
    throw new RuntimeException('Empty Yoast metadata value must normalize to a deleted field.');
}
$registry->execute('yoast.update', $emptyApply['_rollback']['payload'], array('rollback_mode' => true));

$baseline = $registry->execute('yoast.inspect', array('id' => 51))['fingerprint'];
$GLOBALS['yoast_post_fail_once'] = true;
$expectFailure(static function () use ($registry): void {
    $registry->execute('yoast.update', array(
        'id' => 51,
        'fields' => array('title' => 'Partial write', 'description' => 'Rejected description'),
    ), array('dry_run' => false));
}, 'Yoast post update failed; original metadata restored and independently verified');
if ($registry->execute('yoast.inspect', array('id' => 51))['fingerprint'] !== $baseline) {
    throw new RuntimeException('Failed Yoast post write left residual metadata after recovery.');
}

echo "Yoast per-post update, dry-run, fingerprint, readback, rollback and recovery OK\\n";
