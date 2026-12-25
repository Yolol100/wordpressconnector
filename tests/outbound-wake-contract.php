<?php
/** Signed wake gate fixture: no real site or network. @package WordPressConnector */
declare(strict_types=1);
namespace Webactueel\WordPressConnector\Security {
	final class OutboundReadClient {
		public static function setup_available(): bool { return true; }
		public static function configured_keys(): array { return $GLOBALS['wake_keys']; }
		public static function scheduled_binding( $a, $b ): string { return $GLOBALS['wake_binding']; }
	}
	final class OutboundLocalAuthorization {
		public static function origin(): string { return $GLOBALS['wake_origin']; }
		public static function current( $a, $b ): string { return $GLOBALS['wake_grant']; }
	}
	final class OutboundReadProtocol {
		public static function audience(): string { return 'https://central.example.org'; }
	}
}
namespace Webactueel\WordPressConnector\Runtime {
	final class ProcessedStore {
		public function begin( $id, $hash, $action ) {
			if ( isset( $GLOBALS['wake_claims'][ $id ] ) ) { throw new \RuntimeException( 'replay' ); }
			$GLOBALS['wake_claims'][ $id ] = $hash;
		}
		public function put( $id, $hash, $action, $result ) {
			if ( $GLOBALS['wake_claims'][ $id ] !== $hash || $result !== $hash ) { throw new \RuntimeException( 'invalid claim' ); }
		}
	}
}
namespace {
	use Webactueel\WordPressConnector\Security\OutboundWake as Wake;
	require dirname( __DIR__ ) . '/plugin/wordpressconnector/includes/Security/class-outboundwake.php';
	final class WP_REST_Server { public const CREATABLE = 'POST'; }
	final class WP_REST_Response {
		public $status;
		public function __construct( $body, $status ) { $this->status = $status; }
	}
	final class WP_REST_Request {
		private $body; private $headers;
		public function __construct( $body, $sig, $headers = array() ) { $this->body = $body; $this->headers = $headers + array( 'content-type' => 'application/json', 'x-wp-wake-signature' => $sig ); }
		public function get_method() { return 'POST'; }
		public function get_body() { return $this->body; }
		public function get_header( $name ) { return $this->headers[ $name ] ?? ''; }
	}
	function is_ssl(): bool { return true; }
	function add_action( $action, $handler ) { $handler(); }
	function register_rest_route( $namespace, $path, $route ) { $GLOBALS['wake_route'] = $route; }
	function check_wake( $yes, $msg ) { if ( ! $yes ) { throw new RuntimeException( $msg ); } }
	$GLOBALS['wake_origin'] = 'https://test.vroomrijscholen.nl';
	$GLOBALS['wake_binding'] = str_repeat( 'a', 32 );
	$GLOBALS['wake_grant'] = 'fixture-grant';
	$pair = sodium_crypto_sign_keypair();
	$GLOBALS['wake_keys'] = array( str_repeat( 'x', 64 ), sodium_crypto_sign_publickey( $pair ) );
	$secret = sodium_crypto_sign_secretkey( $pair );
	$GLOBALS['wake_claims'] = array();
	$calls = array();
	$dispatch = static function ( $purpose ) use ( &$calls ) { $calls[] = $purpose; };
	Wake::register( $dispatch );
	check_wake( ! isset( $GLOBALS['wake_route'] ), 'Default is off' );
	define( 'WPCONNECTOR_OUTBOUND_WAKE_ENABLED', true );
	Wake::register( $dispatch );
	$route = $GLOBALS['wake_route'];
	$packet = array( 'aud' => 'https://central.example.org', 'site' => $GLOBALS['wake_origin'], 'grant' => $GLOBALS['wake_binding'], 'nonce' => str_repeat( 'b', 32 ), 'purpose' => 'management', 'job' => str_repeat( 'f', 32 ), 'ts' => time() );
	$make = static function ( array $fields, $extra = array() ) use ( $secret ) {
		$body = json_encode( $fields, JSON_UNESCAPED_SLASHES );
		$sig = sodium_bin2base64( sodium_crypto_sign_detached( "webactueel/wordpress-outbound-wake/v1\n" . $body, $secret ), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING );
		return new WP_REST_Request( $body, $sig, $extra );
	};
	$call = static function ( $req ) use ( $route ) {
		return ( $route['permission_callback'] )( $req ) ? ( $route['callback'] )( $req )->status : 403;
	};
	foreach ( array(
		array( 'site' => 'https://other.example.org' ),
		array( 'grant' => str_repeat( 'c', 32 ) ),
		array( 'aud' => 'https://other.example.org' ),
		array( 'ts' => time() - 31 ),
		array( 'purpose' => 'site.identity.update' ),
		array( 'job' => 'not-a-job' ),
		array( 'action' => 'site.identity.update' ),
	) as $diff ) {
		check_wake( 403 === $call( $make( array_replace( $packet, $diff ) ) ), 'Invalid signed envelope refused' );
	}
	check_wake( 403 === $call( $make( $packet, array( 'authorization' => 'Bearer invalid' ) ) ), 'No actor token forwarding' );
	check_wake( 403 === $call( new WP_REST_Request( json_encode( $packet ), str_repeat( 'A', 86 ) ) ), 'Tamper denied' );
	check_wake( array() === $calls, 'No dispatch for an invalid signal' );
	check_wake( 204 === $call( $make( $packet ) ) && array( 'management' ) === $calls, 'Immediate exact management wake without cron' );
	check_wake( 403 === $call( $make( $packet ) ) && 1 === count( $calls ), 'Replay cannot dispatch twice' );
	$packet['nonce'] = str_repeat( 'd', 32 );
	$packet['purpose'] = 'refresh';
	$packet['job'] = null;
	check_wake( 204 === $call( $make( $packet ) ) && array( 'management', 'refresh' ) === $calls, 'Refresh distinct from dispatch' );
	$GLOBALS['wake_grant'] = '';
	$packet['nonce'] = str_repeat( 'e', 32 );
	check_wake( 403 === $call( $make( $packet ) ) && 2 === count( $calls ), 'Revoked local grant denies' );
	$GLOBALS['wake_grant'] = 'fixture-grant';
	$GLOBALS['wake_origin'] = 'https://production.example.org';
	check_wake( 403 === $call( $make( $packet ) ), 'No other website can enable staging wake' );
	echo "PASS: signed, one-use staging wake; immediate dispatch, rejection/replay/revocation and refresh separation\n";
}
