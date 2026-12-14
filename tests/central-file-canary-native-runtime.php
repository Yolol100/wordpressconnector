<?php
/**
 * Disposable real WordPress and MariaDB file-canary integration.
 * Never run on a live site. Synthetic owner, keys and gateway HTTP responses.
 *
 * @package WordPressConnector
 */
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' || '1' !== getenv( 'WPCONNECTOR_FILE_CANARY_FIXTURE' ) || ! is_file( '/tmp/wp/wp-load.php' ) ) {
	throw new RuntimeException( 'Disposable fixture only.' );
}
$_SERVER['HTTPS'] = 'on';
$_SERVER['HTTP_HOST'] = 'file-canary.example.org';
$_SERVER['SERVER_PORT'] = '443';
$_SERVER['REQUEST_METHOD'] = 'POST';
define( 'WP_ADMIN', true );
$mode = $argv[1] ?? '';
if ( 'install' === $mode ) {
	if ( is_file( '/tmp/wp/wp-config.php' ) ) {
		throw new RuntimeException( 'Refusing an existing installation.' );
	}
	$config = <<<'CONFIG'
<?php
define('DB_NAME','fixture');
define('DB_USER','fixture');
define('DB_PASSWORD','fixture-only');
define('DB_HOST','127.0.0.1');
define('DB_CHARSET','utf8mb4');
define('DB_COLLATE','');
define('WP_HOME','https://file-canary.example.org');
define('WP_SITEURL','https://file-canary.example.org');
define('FS_METHOD','direct');
define('WP_DEBUG',false);
define('DISABLE_WP_CRON',true);
CONFIG;
	foreach ( array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT' ) as $name ) {
		$config .= "\ndefine('" . $name . "','" . bin2hex( random_bytes( 32 ) ) . "');";
	}
	$config .= "\n\$table_prefix='wp_';\nif (!defined('ABSPATH')) { define('ABSPATH',__DIR__.'/'); }\nrequire_once ABSPATH.'wp-settings.php';\n";
	file_put_contents( '/tmp/wp/wp-config.php', $config );
	define( 'WP_INSTALLING', true );
	require '/tmp/wp/wp-load.php';
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	if ( is_blog_installed() ) {
		throw new RuntimeException( 'Refusing existing database.' );
	}
	add_filter( 'pre_wp_mail', '__return_true' );
	add_filter( 'pre_http_request', static function () { return new WP_Error( 'fixture_no_external_http' ); } );
	$install = wp_install( 'Disposable file canary', 'fixture-owner', 'fixture@example.invalid', false, '', 'fixture-only-password' );
	if ( empty( $install['user_id'] ) ) {
		throw new RuntimeException( 'WordPress install failed.' );
	}
	update_option( 'active_plugins', array( 'wordpressconnector/wordpressconnector.php' ) );
	echo "Fixture installed.\n";
	exit;
}
$successor = 'test-successor' === $mode;
if ( 'test' !== $mode && ! $successor ) {
	throw new RuntimeException( 'Unknown fixture mode.' );
}
require '/tmp/wp/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
use Webactueel\WordPressConnector\Security\OutboundReadClient as Client;
use Webactueel\WordPressConnector\Security\OutboundLocalAuthorization as ReadGrant;
use Webactueel\WordPressConnector\Security\OutboundReadProtocol as Protocol;
use Webactueel\WordPressConnector\Security\OutboundFileCanary as Canary;
use Webactueel\WordPressConnector\Security\OutboundManagementAuthorization as ManagementGrant;
use Webactueel\WordPressConnector\Runtime\Registry;
use Webactueel\WordPressConnector\Adapters\FilesystemAdapter;
use Webactueel\WordPressConnector\Runtime\ProcessedStore;
use Webactueel\WordPressConnector\Runtime\SnapshotStore;
function require_canary( bool $value, string $label ): void {
	if ( ! $value ) {
		throw new RuntimeException( 'FAILED: ' . $label );
	}
	echo "PASS: $label\n";
}
require_canary( is_plugin_active( 'wordpressconnector/wordpressconnector.php' ) && 'production' === wp_get_environment_type() && is_ssl(), 'real active WordPress plugin in isolated fixture with default environment label' );
require_canary( 'https://file-canary.example.org' === ReadGrant::origin(), 'exact native HTTPS origin' );
$owner = get_user_by( 'login', 'fixture-owner' );
wp_set_current_user( (int) $owner->ID );
$pair = sodium_crypto_sign_keypair();
$secret = sodium_crypto_sign_secretkey( $pair );
$public = sodium_crypto_sign_publickey( $pair );
require_canary( Client::prepare_keys( sodium_bin2base64( $public, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING ) ), 'native encrypted key preparation' );
list( $site_secret, $server_public ) = Client::configured_keys();
require_canary( ReadGrant::approve( $site_secret, $server_public ), 'separate native read consent' );
$read = ReadGrant::current( $site_secret, $server_public );
$binding = bin2hex( random_bytes( 16 ) );
require_canary( Client::remember_binding( $read, $binding, $site_secret, $server_public ), 'native saved binding' );
$job_id = bin2hex( random_bytes( 16 ) );
$site_public = sodium_crypto_sign_publickey_from_secretkey( $site_secret );
$polls = 0;
$receipt = null;
$actual_path = '';
$mode = 'normal';
add_filter( 'pre_http_request', static function ( $pre, array $args, string $url ) use ( $secret, $site_public, $binding, $job_id, $successor, &$polls, &$receipt, &$actual_path, &$mode ) {
	if ( Protocol::audience() . '/wordpress/outbound/read/poll' === $url ) {
		return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 204, 'message' => 'No Content' ), 'cookies' => array(), 'filename' => null );
	}
	$kind = basename( $url );
	$domain = $successor ? 'webactueel/wordpress-outbound-file-canary/v2' : 'webactueel/wordpress-outbound-file-canary/v1';
	if ( ! in_array( $kind, array( 'poll', 'result' ), true ) || Protocol::audience() . '/wordpress/outbound/file-canary/' . ( $successor ? 'v2/' : '' ) . $kind !== $url ) {
		return new WP_Error( 'fixture_no_external_http' );
	}
	$p = json_decode( $args['body'], true );
	if ( $p['grant'] !== $binding || $p['site'] !== 'https://file-canary.example.org' || ! sodium_crypto_sign_verify_detached( sodium_base642bin( $args['headers']['X-WP-Read-Signature'], SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING ), $domain . "\n" . $kind . "\n" . $args['body'], $site_public ) ) {
		throw new RuntimeException( 'Invalid local signature or identity.' );
	}
	if ( $successor && ( ( $p['job'] ?? '' ) !== $job_id || ( 'poll' === $kind && ( ! is_int( $p['approved_at'] ?? null ) || $p['consent_exp'] !== $p['approved_at'] + 1800 ) ) ) ) {
		throw new RuntimeException( 'Fresh job-specific consent missing.' );
	}
	if ( 'result' === $kind ) {
		$receipt = $p['result'];
		return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 204, 'message' => 'No Content' ), 'cookies' => array(), 'filename' => null );
	}
	++$polls;
	$actual_path = $p['path'];
	$j = array(
		'aud' => $p['aud'], 'site' => $p['site'], 'grant' => $p['grant'], 'nonce' => $p['nonce'],
		'consent' => $p['consent'], 'path' => $p['path'], 'job' => $job_id, 'exp' => time() + 25, 'action' => Canary::ACTION,
	);
	if ( 'bad-path' === $mode ) {
		$j['path'] = 'wp-content/themes/' . get_stylesheet() . '/style.css';
	}
	$body = wp_json_encode( $j, JSON_UNESCAPED_SLASHES );
	$sig = sodium_bin2base64( sodium_crypto_sign_detached( $domain . "\njob\n" . $body, $secret ), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING );
	return array( 'headers' => array( 'content-type' => 'application/json', 'x-wp-read-signature' => $sig ), 'body' => $body, 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
}, 10, 3 );
require_canary( Client::start( $read, $binding, $site_secret, $server_public ), 'native signed read cron scheduled' );
add_filter( 'wp_doing_cron', '__return_true' );
wp_set_current_user( 0 );
do_action( Client::CRON_HOOK );
require_canary( 0 === $polls, 'existing read consent alone does not send write poll' );
wp_set_current_user( (int) $owner->ID );
// Exercise the new grant against real registered native adapter metadata,
// real WordPress user capabilities, non-autoloaded options and the read binding.
$management_registry = new Registry();
( new FilesystemAdapter() )->register( $management_registry );
require_canary( null === ManagementGrant::authorization( $management_registry, 'filesystem.read_text' ), 'read pairing is not standing management consent' );
$management_catalog = ManagementGrant::catalog( $management_registry );
require_canary( isset( $management_catalog['filesystem.read_text'] ) && $management_catalog['filesystem.read_text']['eligible'] && ! isset( $management_catalog['filesystem.read_text']['handler'] ), 'native registry metadata projects into local management policy' );
require_canary( ManagementGrant::approve( $management_registry, array( 'filesystem.read_text' ) ), 'independent local standing management grant saved' );
require_canary( is_array( ManagementGrant::authorization( $management_registry, 'filesystem.read_text' ) ) && null === ManagementGrant::authorization( $management_registry, 'filesystem.write_text' ), 'standing permission does not authorize another native action' );
$deny_owner = static function ( array $caps, string $cap ): array {
	return 'manage_options' === $cap ? array( 'do_not_allow' ) : $caps;
};
add_filter( 'map_meta_cap', $deny_owner, 99, 2 );
require_canary( null === ManagementGrant::authorization( $management_registry, 'filesystem.read_text' ), 'real owner capability downgrade invalidates management permission' );
remove_filter( 'map_meta_cap', $deny_owner, 99 );
require_canary( ManagementGrant::revoke() && null === ManagementGrant::authorization( $management_registry, 'filesystem.read_text' ), 'native standing management consent independently revoked' );
$path = Canary::approval_path();
require_canary( '' !== $path && ! file_exists( ABSPATH . $path ), 'unique test file absent initially' );
$deny_theme = static function ( array $caps, string $cap ): array {
	return 'edit_themes' === $cap ? array( 'do_not_allow' ) : $caps;
};
add_filter( 'map_meta_cap', $deny_theme, 99, 2 );
require_canary( 'theme_capability_denied' === Canary::approval_status()['status'] && ! Canary::approve( $path ), 'real WordPress capability denial cannot be overridden by consent' );
remove_filter( 'map_meta_cap', $deny_theme, 99 );
$deny_files = static function ( bool $allowed, string $context ): bool {
	return 'connector_filesystem' === $context ? false : $allowed;
};
add_filter( 'file_mod_allowed', $deny_files, 99, 2 );
require_canary( 'file_modifications_denied' === Canary::approval_status()['status'] && ! Canary::approve( $path ), 'real WordPress file-modification policy denial is visible' );
remove_filter( 'file_mod_allowed', $deny_files, 99 );
$style = get_stylesheet_directory() . '/style.css';
$before = hash_file( 'sha256', $style );
require_canary( Canary::approve( $path, $successor ? $job_id : '' ), 'separate real local file approval' );
add_filter( 'file_mod_allowed', $deny_files, 99, 2 );
wp_set_current_user( 0 );
do_action( Client::CRON_HOOK );
require_canary( 0 === $polls && ! file_exists( ABSPATH . $path ) && 0 === get_current_user_id(), 'revoked native file policy blocks dispatch and restores cron identity' );
remove_filter( 'file_mod_allowed', $deny_files, 99 );
$mode = 'bad-path';
do_action( Client::CRON_HOOK );
require_canary( 1 === $polls && null === $receipt && ! file_exists( ABSPATH . $path ) && hash_file( 'sha256', $style ) === $before, 'wrong signed path denied by real plugin' );
$mode = 'normal';
do_action( Client::CRON_HOOK );
require_canary( is_array( $receipt ) && 'complete' === ( $receipt['status'] ?? '' ), 'native signed roundtrip receipt: ' . wp_json_encode( $receipt ) );
require_canary( true === $receipt['removed'] && ! file_exists( ABSPATH . $path ) && ! is_link( ABSPATH . $path ), 'verified actual removal of disposable file' );
require_canary( $receipt['original_sha256'] === hash( 'sha256', "Webactueel connector canary: original\n" ) && $receipt['changed_sha256'] === hash( 'sha256', "Webactueel connector canary: changed\n" ) && $receipt['original_sha256'] === $receipt['restored_sha256'], 'real checksum verification' );
require_canary( hash_file( 'sha256', $style ) === $before, 'active stylesheet unchanged' );
$store = new ProcessedStore();
$snapshots = new SnapshotStore();
foreach ( array( 'create', 'write', 'restore', 'remove' ) as $step ) {
	$id = 'file-canary-' . $job_id . '-' . $step;
	$row = $store->get( $id );
	require_canary( 'completed' === ( $row['state'] ?? null ) && true === ( $row['ok'] ?? null ) && is_array( $snapshots->get( $id ) ), 'durable native receipt and recovery: ' . $step );
}
require_canary( 0 === get_current_user_id(), 'original cron identity restored' );
$last = $polls;
do_action( Client::CRON_HOOK );
require_canary( $last === $polls && ! file_exists( ABSPATH . $path ), 'repeat hook cannot dispatch second write' );
echo $successor ? "REAL_WORDPRESS_FILE_CANARY_SUCCESSOR_PASS\n" : "REAL_WORDPRESS_FILE_CANARY_PASS\n";
