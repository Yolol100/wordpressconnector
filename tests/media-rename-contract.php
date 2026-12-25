<?php
declare(strict_types=1);
$root = dirname(__DIR__);
$source = file_get_contents($root.'/plugin/wordpressconnector/includes/Adapters/class-mediaadapter.php');
if (! is_string($source)) { throw new RuntimeException('MediaAdapter missing.'); }
$implementation = file_get_contents($root . '/plugin/wordpressconnector/includes/Adapters/trait-mediaadapteractions.php');
if ($implementation === false) { throw new RuntimeException('Missing canonical media implementation.'); }
$source .= $implementation;
$compactSource = preg_replace('/\\s+/', '', $source);
if (! is_string($compactSource)) { throw new RuntimeException('Could not normalize media source.'); }

foreach (array(
    "'media.rename'",
    "'capability' => 'manage_options'",
    "current_user_can('upload_files')",
    "wp_attachment_is_image(",
    "wp_get_upload_dir()",
    "realpath(",
    "is_link(",
    "file_exists(",
    "wp_get_attachment_metadata(",
    "wp_update_attachment_metadata(",
    "update_attached_file(",
    "old_urls_preserved",
    "rollback_supported' => true",
    "readback_verified' => true",
    "media_rename_restore",
    "Media rename failed; original file name restored and independently verified.",
    "Image rename readback verification failed",
    "Images with a separate original_image require manual migration",
) as $marker) {
    if (false === strpos($compactSource, preg_replace('/\\s+/', '', $marker))) {
        throw new RuntimeException('Missing safe image rename marker: '.$marker);
    }
}
if (false !== strpos($compactSource, 'rename($source_real')) {
    throw new RuntimeException('Old image paths must not be moved or deleted.');
}

// Exercise the actual adapter with real local files and controlled provider
// metadata. A bad filter result must fail before either file or post writes.
class WP_Post {
    public int $ID = 101;
    public string $post_type = 'attachment';
    public string $post_title = 'Fixture';
    public string $post_excerpt = '';
    public string $post_content = '';
    public int $post_parent = 0;
    public string $post_mime_type = 'image/png';
}
function get_post($id) { return 101 === $id ? new WP_Post() : null; }
function current_user_can($capability, ...$args): bool { return true; }
function wp_attachment_is_image($id): bool { return 101 === $id; }
function get_attached_file($id, $unfiltered = false): string { return $GLOBALS['rename_fixture']['file']; }
function wp_get_upload_dir(): array { return array('basedir' => $GLOBALS['rename_fixture']['root']); }
function wp_get_attachment_metadata($id, $unfiltered = false) { return $GLOBALS['rename_fixture']['metadata']; }
function get_post_meta($id, $key, $single): string { return ''; }
function wp_get_attachment_url($id): string { return 'https://example.test/' . basename(get_attached_file($id)); }
function update_attached_file($id, $file): bool {
    ++$GLOBALS['rename_fixture']['writes'];
    $GLOBALS['rename_fixture']['file'] = $file;
    return true;
}
function wp_update_attachment_metadata($id, $metadata): bool {
    ++$GLOBALS['rename_fixture']['writes'];
    $GLOBALS['rename_fixture']['metadata'] = $metadata;
    return true;
}
function clean_post_cache($id): void {}
require_once $root . '/plugin/wordpressconnector/includes/Support/Input.php';
require_once $root . '/plugin/wordpressconnector/includes/Support/Json.php';
require_once $root . '/plugin/wordpressconnector/includes/Support/class-fingerprint.php';
require_once $root . '/plugin/wordpressconnector/includes/Adapters/class-mediaadapter.php';
$adapter = new \Webactueel\WordPressConnector\Adapters\MediaAdapter();
$directory = sys_get_temp_dir() . '/wpconnector-media-rename-' . bin2hex(random_bytes(8));
if (!mkdir($directory, 0700)) {
    throw new RuntimeException('Could not create isolated media fixture.');
}
$directory = realpath($directory);
$old = $directory . '/old-image.png';
$child = $directory . '/old-image-10x10.png';
$new = $directory . '/new-image.png';
$newChild = $directory . '/new-image-10x10.png';
$metadata = array('file' => 'old-image.png', 'sizes' => array('thumbnail' => array('file' => 'old-image-10x10.png')));
$payload = array('id' => 101, 'filename' => 'new-image.png');
try {
    if (false === file_put_contents($old, 'fixture-main') || false === file_put_contents($child, 'fixture-derivative')) {
        throw new RuntimeException('Could not initialize isolated media fixture.');
    }
    $GLOBALS['rename_fixture'] = array('root' => $directory, 'file' => $old, 'metadata' => $metadata, 'writes' => 0);
    $invalid = array(
        array(false, 'Image metadata does not match the attachment file.'),
        array(array('file' => 'unrelated.png'), 'Image metadata does not match the attachment file.'),
        array(array_replace($metadata, array('sizes' => 'invalid')), 'Invalid image size metadata.'),
        array(array_replace($metadata, array('sizes' => false)), 'Invalid image size metadata.'),
        array(array_replace($metadata, array('sizes' => (object) array())), 'Invalid image size metadata.'),
        array(array_replace($metadata, array('sizes' => array('thumbnail' => 42))), 'Invalid image size metadata.'),
        array(array_replace($metadata, array('original_image' => array())), 'Invalid original image metadata.'),
        array(array_replace($metadata, array('original_image' => true)), 'Invalid original image metadata.'),
        array(array_replace($metadata, array('original_image' => 'original.png')), 'Images with a separate original_image require manual migration.'),
    );
    set_error_handler(static function ($level, $message, $file, $line): bool {
        throw new ErrorException($message, 0, $level, $file, $line);
    });
    try {
        foreach ($invalid as $case) {
            $GLOBALS['rename_fixture']['metadata'] = $case[0];
            foreach (array(true, false) as $dryRun) {
                try {
                    $adapter->mediaRename($payload, array('dry_run' => $dryRun));
                    throw new RuntimeException('Invalid media metadata was accepted.');
                } catch (RuntimeException $error) {
                    if ($case[1] !== $error->getMessage()) {
                        throw $error;
                    }
                }
                if (0 !== $GLOBALS['rename_fixture']['writes'] || $old !== get_attached_file(101)
                    || $case[0] !== wp_get_attachment_metadata(101) || file_exists($new) || file_exists($newChild)
                    || 'fixture-main' !== file_get_contents($old) || 'fixture-derivative' !== file_get_contents($child)) {
                    throw new RuntimeException('Invalid metadata must leave paths, contents and provider state unchanged.');
                }
            }
        }
        foreach (array(array('file' => 'old-image.png'), array('file' => 'old-image.png', 'sizes' => null),
            array('file' => 'old-image.png', 'sizes' => array(), 'original_image' => '')) as $valid) {
            $GLOBALS['rename_fixture']['metadata'] = $valid;
            $preview = $adapter->mediaRename($payload, array('dry_run' => true));
            if (1 !== ($preview['would_rename']['copies'] ?? null) || 0 !== $GLOBALS['rename_fixture']['writes'] || file_exists($new)) {
                throw new RuntimeException('Optional empty metadata must preserve existing dry-run compatibility.');
            }
        }
        $GLOBALS['rename_fixture']['metadata'] = $metadata;
        $preview = $adapter->mediaRename($payload, array('dry_run' => true));
        if (2 !== ($preview['would_rename']['copies'] ?? null) || 0 !== $GLOBALS['rename_fixture']['writes'] || file_exists($new) || file_exists($newChild)) {
            throw new RuntimeException('Valid derivative dry-run must be complete and nonmutating.');
        }
        $result = $adapter->mediaRename($payload, array('dry_run' => false));
        if (2 !== ($result['renamed']['copies'] ?? null) || true !== ($result['old_urls_preserved'] ?? null)
            || 2 !== $GLOBALS['rename_fixture']['writes'] || $new !== get_attached_file(101)
            || 'new-image.png' !== wp_get_attachment_metadata(101)['file']
            || 'new-image-10x10.png' !== wp_get_attachment_metadata(101)['sizes']['thumbnail']['file']
            || 'fixture-main' !== file_get_contents($new) || 'fixture-derivative' !== file_get_contents($newChild)
            || 'fixture-main' !== file_get_contents($old) || 'fixture-derivative' !== file_get_contents($child)) {
            throw new RuntimeException('Valid metadata rename must copy bytes, update exact metadata and preserve old URLs.');
        }
    } finally {
        restore_error_handler();
    }
} finally {
    unset($GLOBALS['rename_fixture']);
    foreach (array($old, $child, $new, $newChild) as $fixtureFile) {
        if (is_file($fixtureFile)) { unlink($fixtureFile); }
    }
    rmdir($directory);
}
echo "Media rename metadata boundary and local file contracts OK\n";
