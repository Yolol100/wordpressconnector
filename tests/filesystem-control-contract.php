<?php

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/plugin/wordpressconnector/includes/Security/class-filesystempolicy.php';
use Webactueel\WordPressConnector\Security\FilesystemPolicy;
$mustContain = array(
    'plugin/wordpressconnector/wordpressconnector.php' => array('includes/Security/class-filesystempolicy.php', 'includes/Adapters/class-filesystemadapter.php'),
    'plugin/wordpressconnector/includes/class-plugin.php' => array('new FilesystemAdapter()'),
    'plugin/wordpressconnector/includes/Security/Policy.php' => array('WPCONNECTOR_ALLOW_FILESYSTEM_WRITES', 'AUTO_ENABLED_FLAGS'),
    'plugin/wordpressconnector/includes/Admin/class-settings.php' => array('After a WordPress administrator clicks Activate,', 'Optional emergency policy overrides', 'Reconnect trusted GitHub Actions'),
    'plugin/wordpressconnector/includes/REST/Controller.php' => array('filesystem_writes', 'WPCONNECTOR_ALLOW_FILESYSTEM_WRITES'),
    'plugin/wordpressconnector/includes/Adapters/class-filesystemadapter.php' => array('filesystem.inspect', 'filesystem.list', 'filesystem.read_text', 'filesystem.write_text', 'WP_Filesystem', "'direct' !== \$method", 'expected_sha256', 'TOKEN_PARSE', 'JSON_THROW_ON_ERROR', 'readback verification failed', "'_rollback'", 'assert_no_embedded_secrets', "'private_ajax_reused' => false"),
    'plugin/wordpressconnector/includes/Adapters/class-pluginsettingsadapter.php' => array('shared_filesystem_interface', 'filesystem.inspect', 'filesystem.write_text', 'bounded_filesystem_bridge'),
    'docs/PLUGIN-CONTROL.md' => array('WP File Manager and controlled filesystem access', 'WP_Filesystem', 'expected_sha256', 'WordPress core'),
);
$settingsImplementation = file_get_contents($root . '/plugin/wordpressconnector/includes/Admin/trait-settingsmethods.php');
if ($settingsImplementation === false) { throw new RuntimeException('Missing Settings implementation.'); }
foreach ($mustContain as $relative => $needles) { $source = file_get_contents($root . '/' . $relative); if (is_string($source) && 'plugin/wordpressconnector/includes/Admin/class-settings.php' === $relative) { $source .= $settingsImplementation; } if ($source === false) { fwrite(STDERR, "Unable to read {$relative}.\n"); exit(1); } foreach ($needles as $needle) { $code = substr($relative, -4) === '.php'; $haystack = $code ? preg_replace('/\\s+/', '', $source) : $source; $pattern = $code ? preg_replace('/\\s+/', '', $needle) : $needle; if (! is_string($haystack) || ! is_string($pattern) || strpos($haystack, $pattern) === false) { fwrite(STDERR, "Missing filesystem contract fragment in {$relative}: {$needle}\n"); exit(1); } } }
$settings=(string)file_get_contents($root.'/plugin/wordpressconnector/includes/Admin/class-settings.php');
$settings .= $settingsImplementation;
foreach(array('register_setting(','renderCheckbox','wpconnector_allow_filesystem_writes') as $legacy){if(strpos($settings,$legacy)!==false){fwrite(STDERR,"Legacy filesystem setup remains in WordPress settings: {$legacy}\n");exit(1);}}
$writable = array('wp-content/plugins/example-plugin/example.php', 'wp-content/themes/example-theme/style.css');
foreach ($writable as $path) { if (FilesystemPolicy::assertWritableText($path) !== $path) { fwrite(STDERR, "Expected writable filesystem path rejected: {$path}\n"); exit(1); } }
$blockedWrites = array('../wp-config.php','wp-config.php','wp-admin/includes/file.php','wp-includes/load.php','wp-content/uploads/private.txt','wp-content/cache/cache.txt','wp-content/wflogs/attack-data.php','wp-content/updraft/backup.txt','wp-content/plugins/wordpressconnector/wordpressconnector.php','wp-content/plugins/example-plugin/.env','wp-content/plugins/example-plugin/private.pem','wp-content/plugins/example-plugin/image.png','/etc/passwd','wp-content/plugins/example-plugin/../other.php');
foreach ($blockedWrites as $path) { try { FilesystemPolicy::assertWritableText($path); fwrite(STDERR, "Unsafe filesystem write path accepted: {$path}\n"); exit(1); } catch (RuntimeException $error) {} }
$blockedListings = array('wp-content/uploads','wp-content/cache','wp-content/wflogs','wp-content/updraft');
foreach ($blockedListings as $path) { try { FilesystemPolicy::assertListable($path); fwrite(STDERR, "Managed data path unexpectedly listable: {$path}\n"); exit(1); } catch (RuntimeException $error) {} }
if (FilesystemPolicy::assertListable('.') !== '.') { fwrite(STDERR, "WordPress root listing contract failed.\n"); exit(1); }
if (FilesystemPolicy::assertReadableText('wp-admin/includes/file.php') !== 'wp-admin/includes/file.php') { fwrite(STDERR, "Read-only core inspection contract failed.\n"); exit(1); }
$adapter = file_get_contents($root . '/plugin/wordpressconnector/includes/Adapters/class-filesystemadapter.php');
$filesystemImplementation = file_get_contents($root . '/plugin/wordpressconnector/includes/Adapters/trait-filesystemadapteractions.php');
if ($adapter === false || $filesystemImplementation === false) { exit(1); }
$adapter .= $filesystemImplementation;
foreach (array('mk_file_folder_manager_action_callback','elFinderConnector','shell_exec(','exec(','passthru(','proc_open(','popen(') as $forbidden) { if (strpos($adapter, $forbidden) !== false) { fwrite(STDERR, "Forbidden filesystem adapter primitive/protocol found: {$forbidden}\n"); exit(1); } }
// The same WordPress Filesystem backend must read back both successful
// writes and attempted recovery; raw PHP reads can bypass the write API.
$writeStart = strpos($adapter, 'public function write_text(');
$writeEnd = false !== $writeStart ? strpos($adapter, 'public function create_text(', $writeStart) : false;
if (false === $writeStart || false === $writeEnd) {
    fwrite(STDERR, "Filesystem write method boundaries are missing.\n");
    exit(1);
}
$writeMethod = substr($adapter, $writeStart, $writeEnd - $writeStart);
if (2 !== substr_count($writeMethod, '$filesystem->get_contents( $absolute )')
    || false !== strpos($writeMethod, '$readback = file_get_contents( $absolute )')
    || false !== strpos($writeMethod, '$restored = @file_get_contents( $absolute )')) {
    fwrite(STDERR, "Filesystem write or rollback bypasses WP_Filesystem readback.\n");
    exit(1);
}
$docs = file_get_contents($root . '/docs/PLUGIN-CONTROL.md'); if ($docs === false) { exit(1); }
foreach (array('Observed version','observed on 2026-') as $residue) { if (stripos($docs, $residue) !== false) { fwrite(STDERR, "Client/runtime residue remains in generic plugin-control docs: {$residue}\n"); exit(1); } }
// The documentation is site-independent; only public reference and synthetic domains may occur.
preg_match_all('/(?<![a-z0-9.-])(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+(?:nl|com|net|org|io|dev)\b/i', $docs, $domains);
foreach (array_unique(array_map('strtolower', $domains[0])) as $domain) {
    if (!preg_match('/(?:^|\.)(?:example\.(?:com|net|org)|wordpress\.org|github\.com)$/D', $domain)) {
        fwrite(STDERR, "Non-generic website domain remains in plugin-control documentation.\n");
        exit(1);
    }
}
// Read the actual filesystem timestamp, and fail safely if the file vanishes.
require_once $root . '/plugin/wordpressconnector/includes/Adapters/class-filesystemadapter.php';
$timestampMethod = new ReflectionMethod(\Webactueel\WordPressConnector\Adapters\FilesystemAdapter::class, 'modified_gmt');
$timestampMethod->setAccessible(true);
$instance = new \Webactueel\WordPressConnector\Adapters\FilesystemAdapter();
$fixture = tempnam(sys_get_temp_dir(), 'wpconnector-time-');
if (!is_string($fixture)) { throw new RuntimeException('Cannot create timestamp fixture.'); }
set_error_handler(static function ($severity, $message) {
    throw new ErrorException($message, 0, $severity);
});
try {
    if (!touch($fixture, 1234567890) ||
        $timestampMethod->invoke($instance, $fixture) !== gmdate('c', 1234567890)) {
        throw new RuntimeException('Exact filesystem timestamp changed.');
    }
    unlink($fixture);
    clearstatcache(true, $fixture);
    if (null !== $timestampMethod->invoke($instance, $fixture)) {
        throw new RuntimeException('Missing file did not return a null timestamp.');
    }
} finally {
    restore_error_handler();
    if (is_file($fixture)) { unlink($fixture); }
}
echo "filesystem zero-config control contract OK\n";
