<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$source = file_get_contents($root . '/plugin/wordpressconnector/includes/Adapters/class-mediaadapter.php');
if (! is_string($source)) {
    throw new RuntimeException('MediaAdapter source missing.');
}
$implementation = file_get_contents($root . '/plugin/wordpressconnector/includes/Adapters/trait-mediaadapteractions.php');
if ($implementation === false) { throw new RuntimeException('Missing canonical media implementation.'); }
$source .= $implementation;
$compactSource = preg_replace('/\\s+/', '', $source);
if (! is_string($compactSource)) { throw new RuntimeException('Could not normalize media source.'); }


foreach (array(
    "current_user_can('upload_files')",
    "current_user_can('edit_post', \$id)",
    "current_user_can('edit_post', \$target_id)",
    "current_user_can('edit_theme_options')",
    "current_user_can('manage_options')",
    "current_user_can('edit_post', \$parent_id)",
    "isset(\$payload['id']) && 0 === (int) \$payload['id']",
    "empty(\$context['rollback_mode'])",
    'delete_post_thumbnail($target_id)',
    'get_post_thumbnail_id($target_id)',
    'Featured-image assignment readback failed.',
    'Image rename aborted and original WordPress attachment state could not be verified.',
    'New image copies have been retained to prevent broken references',
    'wp_get_attachment_metadata($id, true)',
    "new \\SplFileObject(\$new_path, 'xb')",
) as $needle) {
    if (false === strpos($compactSource, preg_replace('/\\s+/', '', $needle))) {
        throw new RuntimeException('Media assignment/rename safety guard missing: ' . $needle);
    }
}
// Exercise the real attachment resolver: invalid identifiers must be rejected
// before get_post(), not silently cast into an unrelated media attachment.
class WP_Post {
    public int $ID;
    public string $post_type;
    public string $post_title = 'Original title';
    public string $post_excerpt = '';
    public string $post_content = '';
    public int $post_parent = 0;
    public string $post_mime_type = 'image/jpeg';
    public function __construct(int $id, string $postType = 'attachment') {
        $this->ID = $id;
        $this->post_type = $postType;
    }
}
$GLOBALS['media_test_lookups'] = array();
$GLOBALS['media_test_posts'] = array(
    101 => new WP_Post(101),
    102 => new WP_Post(102, 'page'),
);
$GLOBALS['media_test_meta'] = array();
function get_post($id) {
    $GLOBALS['media_test_lookups'][] = $id;
    return $GLOBALS['media_test_posts'][$id] ?? null;
}
require_once $root . '/plugin/wordpressconnector/includes/Support/Json.php';
require_once $root . '/plugin/wordpressconnector/includes/Support/class-fingerprint.php';
require_once $root . '/plugin/wordpressconnector/includes/Support/Input.php';
require_once $root . '/plugin/wordpressconnector/includes/Adapters/class-mediaadapter.php';
$adapter = new \Webactueel\WordPressConnector\Adapters\MediaAdapter();
$resolve = new ReflectionMethod($adapter, 'attachment_id');
$resolve->setAccessible(true);
foreach (array(101, '101', '000101') as $validId) {
    if (101 !== $resolve->invoke($adapter, array('id' => $validId))) {
        throw new RuntimeException('Valid attachment ID no longer resolves.');
    }
}
foreach (array(true, false, 101.5, -101, 0, '0', '101junk', '1.01e2',
    ' 101', "101\n", '99999999999999999999999999', array(101), null) as $invalidId) {
    $before = count($GLOBALS['media_test_lookups']);
    try {
        $resolve->invoke($adapter, array('id' => $invalidId));
        throw new RuntimeException('Invalid media attachment ID was accepted.');
    } catch (RuntimeException $error) {
        if ('Attachment not found.' !== $error->getMessage()) {
            throw $error;
        }
    }
    if (count($GLOBALS['media_test_lookups']) !== $before) {
        throw new RuntimeException('Malformed attachment ID reached get_post().');
    }
}
try {
    $resolve->invoke($adapter, array('id' => 102));
    throw new RuntimeException('Non-attachment WordPress post was accepted as media.');
} catch (RuntimeException $error) {
    if ('Attachment not found.' !== $error->getMessage()) {
        throw $error;
    }
}

// The real media.assign handler must reject malformed featured-image and
// product-gallery target IDs before fetching or changing another post.
function current_user_can($capability, ...$args): bool { return true; }
function sanitize_key($value): string { return is_string($value) ? strtolower($value) : ''; }
$GLOBALS['media_test_thumbnails'] = array(102 => 0);
$GLOBALS['media_test_thumbnail_mode'] = 'save';

$logoPreview = $adapter->mediaAssign(array(
    'id' => 101, 'target_type' => 'custom_logo',
), array('dry_run' => true));
if (($logoPreview['before'] ?? null) !== array('value' => 0)
    || ($logoPreview['after'] ?? null) !== array('value' => 101)
    || ($logoPreview['_current_fingerprint'] ?? null) !== \Webactueel\WordPressConnector\Support\Fingerprint::make(array('value' => 0))) {
    throw new RuntimeException('Custom-logo dry-run must expose the wrapped scalar snapshot and fingerprint.');
}
$logoWrite = $adapter->mediaAssign(array(
    'id' => 101, 'target_type' => 'custom_logo',
), array(
    'dry_run' => false,
    'expected_prewrite_fingerprint' => \Webactueel\WordPressConnector\Support\Fingerprint::make(array('value' => 0)),
));
if (101 !== get_theme_mod('custom_logo', 0)
    || ($logoWrite['after'] ?? null) !== array('value' => 101)
    || true !== ($logoWrite['readback_verified'] ?? null)) {
    throw new RuntimeException('Custom-logo assignment must write and verify the wrapped state.');
}
$logoRestore = $adapter->mediaAssign($logoWrite['_rollback']['payload'], array(
    'dry_run' => false, 'rollback_mode' => true,
));
if (0 !== get_theme_mod('custom_logo', 0) || true !== ($logoRestore['readback_verified'] ?? null)) {
    throw new RuntimeException('Custom-logo rollback must restore the original wrapped state.');
}
$iconPreview = $adapter->mediaAssign(array(
    'id' => 101, 'target_type' => 'site_icon',
), array('dry_run' => true));
if (($iconPreview['before'] ?? null) !== array('value' => 0)
    || ($iconPreview['after'] ?? null) !== array('value' => 101)
    || ($iconPreview['_current_fingerprint'] ?? null) !== \Webactueel\WordPressConnector\Support\Fingerprint::make(array('value' => 0))) {
    throw new RuntimeException('Site-icon dry-run must expose the wrapped scalar snapshot and fingerprint.');
}
$iconWrite = $adapter->mediaAssign(array(
    'id' => 101, 'target_type' => 'site_icon',
), array(
    'dry_run' => false,
    'expected_prewrite_fingerprint' => \Webactueel\WordPressConnector\Support\Fingerprint::make(array('value' => 0)),
));
if (101 !== get_option('site_icon', 0)
    || ($iconWrite['after'] ?? null) !== array('value' => 101)
    || true !== ($iconWrite['readback_verified'] ?? null)) {
    throw new RuntimeException('Site-icon assignment must write and verify the wrapped state.');
}
$iconRestore = $adapter->mediaAssign($iconWrite['_rollback']['payload'], array(
    'dry_run' => false, 'rollback_mode' => true,
));
if (0 !== get_option('site_icon', 0) || true !== ($iconRestore['readback_verified'] ?? null)) {
    throw new RuntimeException('Site-icon rollback must restore the original wrapped state.');
}

function get_post_thumbnail_id($id): int { return (int) ($GLOBALS['media_test_thumbnails'][$id] ?? 0); }
function set_post_thumbnail($id, $attachmentId): bool {
    if ('reject' === $GLOBALS['media_test_thumbnail_mode']) { return false; }
    if ('ignore' !== $GLOBALS['media_test_thumbnail_mode']) {
        $GLOBALS['media_test_thumbnails'][$id] = $attachmentId;
    }
    return true;
}
function delete_post_thumbnail($id): bool {
    $GLOBALS['media_test_thumbnails'][$id] = 0;
    return true;
}
$GLOBALS['media_test_theme_mods'] = array('custom_logo' => 0);
$GLOBALS['media_test_options'] = array('site_icon' => 0);
function get_theme_mod($name, $default = false) {
    return $GLOBALS['media_test_theme_mods'][$name] ?? $default;
}
function set_theme_mod($name, $value) {
    $GLOBALS['media_test_theme_mods'][$name] = $value;
}
function get_option($name, $default = false) {
    return $GLOBALS['media_test_options'][$name] ?? $default;
}
function update_option($name, $value, $autoload = null): bool {
    $before = $GLOBALS['media_test_options'][$name] ?? null;
    $GLOBALS['media_test_options'][$name] = $value;
    return $before !== $value;
}
require_once $root . '/plugin/wordpressconnector/includes/Support/Json.php';
require_once $root . '/plugin/wordpressconnector/includes/Support/class-fingerprint.php';
$badTargets = array(true, 102.5, '102junk', '1.02e2', ' 102', -102,
    0, '0', array(102), '9999999999999999999999999', null);
foreach (array('featured_image', 'product_gallery') as $targetType) {
    $expectedError = 'featured_image' === $targetType
        ? 'You cannot edit the featured-image target.'
        : 'You cannot edit the product gallery target.';
    foreach ($badTargets as $badTarget) {
        $before = count($GLOBALS['media_test_lookups']);
        try {
            $adapter->mediaAssign(array(
                'id' => 101, 'target_type' => $targetType, 'target_id' => $badTarget,
            ), array('dry_run' => true));
            throw new RuntimeException('Malformed media assignment target was accepted.');
        } catch (RuntimeException $error) {
            if ($expectedError !== $error->getMessage()) { throw $error; }
        }
        if (count($GLOBALS['media_test_lookups']) !== $before + 1) {
            throw new RuntimeException('Malformed media target ID reached get_post().');
        }
    }
}
// Preserve canonical numeric strings and the connector-owned rollback-only
// ID=0 for clearing an existing featured image, without any write.
$preview = $adapter->mediaAssign(array(
    'id' => 101, 'target_type' => 'featured_image', 'target_id' => '000102',
), array('dry_run' => true));
if (($preview['before'] ?? null) !== 0 || ($preview['after'] ?? null) !== 101) {
    throw new RuntimeException('Valid media target ID compatibility regressed.');
}
$rollbackPreview = $adapter->mediaAssign(array(
    'id' => 0, 'target_type' => 'featured_image', 'target_id' => 102,
), array('dry_run' => true, 'rollback_mode' => true));
if (($rollbackPreview['before'] ?? null) !== array('attachment_id' => 0)
    || ($rollbackPreview['after'] ?? null) !== array('attachment_id' => 0)
    || empty($rollbackPreview['_current_fingerprint'])) {
    throw new RuntimeException('Featured-image rollback zero-ID contract regressed.');
}

$assignedFeatured = $adapter->mediaAssign(array(
    'id' => 101, 'target_type' => 'featured_image', 'target_id' => 102,
), array('dry_run' => false));
if (array('attachment_id' => 0) !== ($assignedFeatured['before'] ?? null)
    || empty($assignedFeatured['_rollback']['payload']['expected_restored_fingerprint'])) {
    throw new RuntimeException('Featured-image snapshots and rollback fingerprint must use the same wrapped state.');
}
if (101 !== get_post_thumbnail_id(102)
    || array('attachment_id' => 101) !== ($assignedFeatured['after'] ?? null)
    || true !== ($assignedFeatured['readback_verified'] ?? null)
    || 'media.assign' !== ($assignedFeatured['_rollback']['action'] ?? null)
    || 0 !== ($assignedFeatured['_rollback']['payload']['id'] ?? null)) {
    throw new RuntimeException('Featured-image assignment did not return its verified original-state rollback snapshot.');
}
$restoredFeatured = $adapter->mediaAssign($assignedFeatured['_rollback']['payload'], array(
    'dry_run' => false, 'rollback_mode' => true,
));
if (0 !== get_post_thumbnail_id(102) || true !== ($restoredFeatured['readback_verified'] ?? null)) {
    throw new RuntimeException('Featured-image rollback did not independently restore the original assignment.');
}
$GLOBALS['media_test_thumbnail_mode'] = 'reject';
try {
    $adapter->mediaAssign(array(
        'id' => 101, 'target_type' => 'featured_image', 'target_id' => 102,
    ), array('dry_run' => false));
    throw new RuntimeException('Rejected featured-image write was accepted.');
} catch (RuntimeException $error) {
    if ('Could not assign featured image.' !== $error->getMessage()) { throw $error; }
}
if (0 !== get_post_thumbnail_id(102)) {
    throw new RuntimeException('Rejected featured-image write changed the original assignment.');
}
$GLOBALS['media_test_thumbnail_mode'] = 'ignore';
try {
    $adapter->mediaAssign(array(
        'id' => 101, 'target_type' => 'featured_image', 'target_id' => 102,
    ), array('dry_run' => false));
    throw new RuntimeException('Ignored featured-image write was accepted.');
} catch (RuntimeException $error) {
    if ('Media assignment failed; original assignment was restored and independently verified.' !== $error->getMessage()) {
        throw $error;
    }
}
if (0 !== get_post_thumbnail_id(102)) {
    throw new RuntimeException('Ignored featured-image write did not restore the original assignment.');
}
$GLOBALS['media_test_thumbnail_mode'] = 'save';



// Exact media parent IDs must be checked before a dry-run or real write.
// Use the production validator rather than duplicating its parsing rules.
$parentValidator = new ReflectionMethod($adapter, 'validated_parent_id');
if (PHP_VERSION_ID < 80100) {
    $parentValidator->setAccessible(true);
}
$invalidParents = array(true, false, 102.5, -102, '-1', '102junk',
    '1.02e2', ' 102', "102\\n", '9999999999999999999999999', array(102));
foreach ($invalidParents as $candidate) {
    $lookups = count($GLOBALS['media_test_lookups']);
    foreach (array(true, false) as $forImport) {
        $message = $forImport
            ? 'You cannot attach media to this parent item.'
            : 'You cannot assign this media attachment to the requested parent.';
        try {
            $parentValidator->invoke($adapter, $candidate, $forImport);
            throw new RuntimeException('Invalid media parent ID was accepted.');
        } catch (RuntimeException $error) {
            if ($message !== $error->getMessage()) {
                throw $error;
            }
        }
    }
    if ($lookups !== count($GLOBALS['media_test_lookups'])) {
        throw new RuntimeException('Malformed media parent reached get_post().');
    }
    try {
        $adapter->mediaImport(array('parent' => $candidate), array('dry_run' => true));
        throw new RuntimeException('Media import accepted an invalid parent.');
    } catch (RuntimeException $error) {
        if ('You cannot attach media to this parent item.' !== $error->getMessage()) {
            throw $error;
        }
    }
}
foreach (array(0 => 0, 'root' => '0000', 'positive' => 102,
    'padded' => '000102') as $parent) {
    $expected = ('0000' === $parent || 0 === $parent) ? 0 : 102;
    if ($parentValidator->invoke($adapter, $parent,
        false) !== $expected) {
        throw new RuntimeException('Valid media parent ID compatibility regressed.');
    }
}
$lookups = count($GLOBALS['media_test_lookups']);
try {
    $parentValidator->invoke($adapter, '000999',
        false);
    throw new RuntimeException('Unknown media parent was accepted.');
} catch (RuntimeException $error) {
    if ('You cannot assign this media attachment to the requested parent.' !== $error->getMessage()) {
        throw $error;
    }
}
if (count($GLOBALS['media_test_lookups']) !== $lookups + 1) {
    throw new RuntimeException('Unknown media parent was not checked.');
}
// Existing snapshot fields are still returned, but malformed parents are
// rejected before preview can promise an unsafe future media write.
function get_post_meta($id, $key, $single): string { return (string) ($GLOBALS['media_test_meta'][$id][$key] ?? ''); }
function wp_get_attachment_url($id): string { return 'https://example.test/image.jpg'; }
function get_attached_file($id): string { return '/tmp/image.jpg'; }
function wp_get_attachment_metadata($id): array { return array(); }
$badParentPreview = array('id' => 101, 'parent' => '102junk');
try {
    $adapter->mediaUpdate($badParentPreview, array('dry_run' => true));
    throw new RuntimeException('Media update preview accepted a coerced parent.');
} catch (RuntimeException $error) {
    if ('You cannot assign this media attachment to the requested parent.' !== $error->getMessage()) {
        throw $error;
    }
}
$goodParentPreview = $adapter->mediaUpdate(array(
    'id' => 101, 'parent' => '000102',
), array('dry_run' => true));
if (102 !== ($goodParentPreview['after']['parent'] ?? null)
    || 0 !== ($goodParentPreview['before']['parent'] ?? null)
    || empty($goodParentPreview['_current_fingerprint'])) {
    throw new RuntimeException('Media parent dry-run normalization or fingerprint changed.');
}

// A rejected native metadata post update must not continue to the alt-text writer.
class WP_Error {
    public function get_error_message(): string { return 'qa_private_media_provider_detail_758e'; }
}
function is_wp_error($value): bool { return $value instanceof WP_Error; }
function sanitize_text_field($value): string { return trim((string)$value); }
function wp_slash($value) { return $value; }
function wp_update_post($fields, $return_error = false) {
    ++$GLOBALS['media_test_update_calls'];
    if (101 === $GLOBALS['media_test_update_result'] && is_array($fields)) {
        foreach (array('post_title' => 'post_title', 'post_excerpt' => 'post_excerpt', 'post_content' => 'post_content', 'post_parent' => 'post_parent') as $key => $property) {
            if (array_key_exists($key, $fields)) {
                $GLOBALS['media_test_posts'][101]->{$property} = $fields[$key];
            }
        }
    }
    return $GLOBALS['media_test_update_result'];
}
$GLOBALS['media_test_meta_mode'] = 'save';
function update_post_meta($id, $key, $value) {
    ++$GLOBALS['media_test_alt_calls'];
    $before = $GLOBALS['media_test_meta'][$id][$key] ?? '';
    if ('ignore' !== $GLOBALS['media_test_meta_mode']) {
        $GLOBALS['media_test_meta'][$id][$key] = $value;
    }
    return $before === $value ? false : 1;
}
$GLOBALS['media_test_update_calls'] = 0;
$GLOBALS['media_test_alt_calls'] = 0;
foreach (array(new WP_Error(), 0, false, 102, '101') as $providerResult) {
    $GLOBALS['media_test_update_result'] = $providerResult;
    $beforeWrites = $GLOBALS['media_test_update_calls'];
    try {
        $adapter->mediaUpdate(array('id'=>101, 'title'=>'New title', 'alt'=>'New alt'), array('dry_run'=>false));
        throw new RuntimeException('Invalid media update result was accepted.');
    } catch (RuntimeException $error) {
        if ('WordPress media attachment update failed.' !== $error->getMessage()) {
            throw $error;
        }
    }
    if ($GLOBALS['media_test_update_calls'] !== $beforeWrites + 1 || 0 !== $GLOBALS['media_test_alt_calls']) {
        throw new RuntimeException('Rejected native media post update continued to alt-text writes or retried.');
    }
}
$GLOBALS['media_test_update_result'] = 101;
$updated = $adapter->mediaUpdate(array('id'=>101, 'title'=>'New title', 'alt'=>'New alt'), array('dry_run'=>false));
if (1 !== $GLOBALS['media_test_alt_calls'] || ($updated['_rollback']['action'] ?? '') !== 'media.update'
    || true !== ($updated['readback_verified'] ?? null)
    || 'New title' !== ($updated['after']['title'] ?? null)
    || 'New alt' !== ($updated['after']['alt'] ?? null)) {
    throw new RuntimeException('Successful native media update no longer preserves verified readback and rollback contract.');
}

$GLOBALS['media_test_meta_mode'] = 'ignore';
try {
    $adapter->mediaUpdate(array('id'=>101, 'title'=>'Partially changed title', 'alt'=>'Ignored alt'), array('dry_run'=>false));
    throw new RuntimeException('Silently ignored media alt-text write was accepted.');
} catch (RuntimeException $error) {
    if ('Media update failed; original attachment metadata was restored and independently verified.' !== $error->getMessage()) {
        throw $error;
    }
}
if ('New title' !== get_post(101)->post_title
    || 'New alt' !== get_post_meta(101, '_wp_attachment_image_alt', true)) {
    throw new RuntimeException('Media metadata mismatch did not restore the original attachment snapshot.');
}
$GLOBALS['media_test_meta_mode'] = 'save';


echo "Media assignment, guarded rollback and rename safety contract OK\n";
