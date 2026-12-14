<?php
/**
 * Isolated owner-only read-check dispatch contract. Not cryptographic or live-site evidence.
 * Run: php tests/central-read-owner-check-contract.php
 */
declare(strict_types=1);
namespace Webactueel\WordPressConnector\Security {
	final class CentralService {
		public static function staging_public_key(): string {
			return sodium_bin2base64( str_repeat( 'S', 32 ), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING );
		}
	}
	final class OutboundLocalAuthorization {
		public static function origin(): string { return 'https://fixture.example'; }
		public static function current( string $site, string $server ): string {
			return $GLOBALS['grant'] && strlen( $site ) === 64 && strlen( $server ) === 32 ? str_repeat( 'a', 32 ) : '';
		}
	}
	final class OutboundReadClient {
		public const CRON_HOOK = 'wpconnector_outbound_read_tick';
		public static function setup_available(): bool { return true; }
		public static function configured_keys(): array { return array( str_repeat( 'K', 64 ), str_repeat( $GLOBALS['valid_key'] ? 'S' : 'X', 32 ) ); }
		public static function scheduled_binding( string $site, string $server ): string { return $GLOBALS['bound'] && OutboundLocalAuthorization::current( $site, $server ) !== '' ? str_repeat( 'b', 32 ) : ''; }
		public static function run( string $grant, string $binding, string $site, string $server ): string { ++$GLOBALS['runs']; return $GLOBALS['result']; }
		public static function start( string $grant, string $binding, string $site, string $server ): bool { ++$GLOBALS['starts']; return $GLOBALS['repair']; }
	}
}
namespace {
	use Webactueel\WordPressConnector\Admin\OutboundReadAdmin;
	// Test-only encoding stub if PHP lacks Sodium. Actual plugin still requires Sodium.
	if ( ! function_exists( 'sodium_bin2base64' ) ) {
		define( 'SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING', 7 );
		function sodium_bin2base64( string $raw, int $variant ): string {
			if ( 7 !== $variant ) { throw new \RuntimeException( 'Wrong encoding variant' ); }
			return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' );
		}
	}
	final class Back extends \RuntimeException {}
	final class Denied extends \RuntimeException {}
	function nocache_headers(): void {}
	function is_admin(): bool { return true; }
	function is_user_logged_in(): bool { return $GLOBALS['owner']; }
	function current_user_can( $cap ): bool { return $GLOBALS['owner'] && 'manage_options' === $cap; }
	function get_current_user_id(): int { return $GLOBALS['owner'] ? 1 : 0; }
	function wp_get_session_token(): string { return str_repeat( 't', 64 ); }
	function admin_url( $path ): string { return 'https://fixture.example/wp-admin/' . $path; }
	function sanitize_text_field( $v ): string { return $v; }
	function wp_unslash( $v ): string { return $v; }
	function sanitize_key( $v ): string { return $v; }
	function wp_die( $v ): void { throw new Denied( 'auth' ); }
	function check_admin_referer( $action ): void {
		if ( 'wpconnector_outbound_connect' !== $action || ! $GLOBALS['nonce'] ) { throw new Denied( 'nonce' ); }
	}
	function wp_next_scheduled( $hook ) { return $GLOBALS['scheduled'] ? 123456 : false; }
	function wp_create_nonce( $action ): string { return 'fixture-notice'; }
	function add_query_arg( $k, $v, $url ): string { return $url . '&' . $k . '=' . $v; }
	function wp_safe_redirect( $url, $status, $agent ): void {
		if ( 303 !== $status || ! preg_match( '/wpconnector_outbound_status=([a-z_]+)/', $url, $m ) ) { throw new \RuntimeException( 'Unexpected redirect' ); }
		throw new Back( $m[1] );
	}
	require __DIR__ . '/../plugin/wordpressconnector/includes/Admin/class-outboundreadadmin.php';
	function check_case( string $name, array $overrides, string $expected, int $runs, int $starts ): void {
		foreach ( array_merge( array(
			'owner' => true, 'nonce' => true, 'grant' => true, 'bound' => true,
			'valid_key' => true, 'scheduled' => true, 'result' => 'idle',
			'repair' => true, 'runs' => 0, 'starts' => 0,
		), $overrides ) as $k => $v ) { $GLOBALS[$k] = $v; }
		$_SERVER['REQUEST_METHOD'] = $overrides['method'] ?? 'POST';
		$_POST = array( 'wpconnector_outbound_decision' => 'read_check' );
		try {
			OutboundReadAdmin::connect();
			throw new \RuntimeException( 'No terminal result' );
		} catch ( Back | Denied $e ) {
			if ( $expected !== $e->getMessage() || $runs !== $GLOBALS['runs'] || $starts !== $GLOBALS['starts'] ) {
				throw new \RuntimeException( $name . ': expected ' . $expected . ', actual ' . $e->getMessage() . ', runs=' . $GLOBALS['runs'] . ', starts=' . $GLOBALS['starts'] );
			}
		}
	}
	check_case( 'idle', array(), 'read_check_idle', 1, 0 );
	check_case( 'submitted', array( 'result' => 'submitted' ), 'read_check_submitted', 1, 0 );
	check_case( 'unavailable', array( 'result' => 'unavailable' ), 'read_check_unavailable', 1, 0 );
	check_case( 'repair', array( 'scheduled' => false ), 'read_check_repaired', 0, 1 );
	check_case( 'repair failed', array( 'scheduled' => false, 'repair' => false ), 'read_check_unavailable', 0, 1 );
	check_case( 'no local grant', array( 'grant' => false ), 'read_check_unavailable', 0, 0 );
	check_case( 'no binding', array( 'bound' => false ), 'read_check_unavailable', 0, 0 );
	check_case( 'wrong key pin', array( 'valid_key' => false ), 'read_check_unavailable', 0, 0 );
	check_case( 'not owner', array( 'owner' => false ), 'auth', 0, 0 );
	check_case( 'no nonce', array( 'nonce' => false ), 'nonce', 0, 0 );
	check_case( 'GET', array( 'method' => 'GET' ), 'auth', 0, 0 );
	echo "OWNER_READ_CHECK_PASS 11/11\n";
}
