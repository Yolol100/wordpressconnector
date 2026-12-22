<?php
/**
 * Bounded, server-initiated WordPress read client, disabled unless configured.
 *
 * @package WordPressConnector
 */

declare(strict_types=1);

namespace Webactueel\WordPressConnector\Security;

use Throwable;
use Webactueel\WordPressConnector\Adapters\SiteIdentityAdapter;

/**
 * Read one site identity under existing local consent.
 *
 * Manual and scheduled reads share the exact same signed client.
 * Scheduling requires an explicitly authorized administrator enrollment.
 */
final class OutboundReadClient {
	private const POLL_PATH   = '/wordpress/outbound/read/poll';
	private const RESULT_PATH = '/wordpress/outbound/read/result';
	private const REVOKE_PATH = '/wordpress/outbound/read/revoke';

	public const CRON_HOOK     = 'wpconnector_outbound_read_tick';
	public const OPTION        = 'wpconnector_outbound_schedule';
	private const INTERVAL     = 900;
	private const MIN_INTERVAL = 120;

	/** Non-autoloaded, origin-bound encrypted local key material. */
	public const KEY_OPTION = 'wpconnector_outbound_read_keys';

	/** Permit only the exact local HTTPS installation; a server opt-out always wins. */
	public static function setup_available(): bool {
		return '' !== OutboundLocalAuthorization::origin() &&
			( ! defined( 'WPCONNECTOR_OUTBOUND_READ_ENABLED' ) || true === constant( 'WPCONNECTOR_OUTBOUND_READ_ENABLED' ) );
	}

	/** Does the server explicitly supply either legacy key? Never shadow it. */
	private static function legacy_keys(): bool {
		return defined( 'WPCONNECTOR_OUTBOUND_READ_SITE_SECRET' ) || defined( 'WPCONNECTOR_OUTBOUND_READ_SERVER_PUBLIC' );
	}

	/**
	 * Decode an exact canonical base64url key or encrypted record.
	 *
	 * @param mixed $value Encoded bytes.
	 * @param int   $length Required decoded byte count.
	 * @return string Empty string for invalid data.
	 */
	private static function decode( $value, int $length ): string {
		if ( ! function_exists( 'sodium_base642bin' ) || ! function_exists( 'sodium_bin2base64' ) ||
			! is_string( $value ) || strlen( $value ) !== (int) ceil( $length * 4 / 3 ) ||
			1 !== preg_match( '/^[a-zA-Z0-9_-]+$/D', $value ) ) {
			return '';
		}
		try {
			$raw = sodium_base642bin( $value, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING );
			return strlen( $raw ) === $length && sodium_bin2base64( $raw, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING ) === $value ? $raw : '';
		} catch ( Throwable $error ) {
			return '';
		}
	}

	/**
	 * Derive a domain-separated storage key from explicitly configured WordPress
	 * authentication secrets. Never fall back to database-stored salts.
	 *
	 * @param string $origin Exact local HTTPS installation.
	 * @return string Empty if secure server configuration is unavailable.
	 */
	private static function storage_key( string $origin ): string {
		if ( '' === $origin || ! function_exists( 'sodium_crypto_secretbox' ) || ! function_exists( 'sodium_crypto_secretbox_open' ) ) {
			return '';
		}
		$parts = array();
		foreach ( array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT' ) as $name ) {
			$value = defined( $name ) ? constant( $name ) : '';
			if ( ! is_string( $value ) || strlen( $value ) < 32 || strlen( $value ) > 1024 || false !== strpos( $value, "\0" ) ||
				false !== stripos( $value, 'put your unique phrase here' ) || count( count_chars( $value, 1 ) ) < 12 ) {
				return '';
			}
			$parts[] = $value;
		}
		if ( 4 !== count( array_unique( $parts ) ) ) {
			return '';
		}
		return hash_hkdf( 'sha256', implode( "\0", $parts ), 32, 'webactueel/wordpress-outbound-key-storage/v1', $origin );
	}

	/**
	 * Read an uncached encrypted configuration, never an arbitrary option.
	 *
	 * @return mixed Stored option or false.
	 */
	private static function key_record() {
		wp_cache_delete( self::KEY_OPTION, 'options' );
		return get_option( self::KEY_OPTION, false );
	}

	/** Is first-time key preparation available, without granting read access? */
	public static function can_prepare_keys(): bool {
		if ( ! self::setup_available() || ! is_admin() || ! current_user_can( 'manage_options' ) ||
			self::legacy_keys() || false !== self::key_record() ||
			! function_exists( 'sodium_crypto_sign_keypair' ) || ! function_exists( 'sodium_crypto_sign_secretkey' ) ||
			! function_exists( 'sodium_crypto_sign_publickey_from_secretkey' ) ) {
			return false;
		}
		wp_cache_delete( OutboundLocalAuthorization::OPTION, 'options' );
		wp_cache_delete( self::OPTION, 'options' );
		return false === get_option( OutboundLocalAuthorization::OPTION, false ) &&
			false === get_option( self::OPTION, false ) && false === wp_next_scheduled( self::CRON_HOOK ) &&
			'' !== self::storage_key( OutboundLocalAuthorization::origin() );
	}

	/**
	 * Generate an independent signing key locally. Caller must verify the private
	 * admin form nonce. The only operator input is the independently verified
	 * public app signing key. Do not grant consent or start polling here.
	 *
	 * @param string $public_key Canonical public app signing key.
	 * @return bool Whether a new encrypted record was independently read back.
	 */
	public static function prepare_keys( string $public_key ): bool {
		$server = self::decode( $public_key, 32 );
		if ( '' === $server || ! self::can_prepare_keys() ) {
			return false;
		}
		try {
			$origin = OutboundLocalAuthorization::origin();
			$key    = self::storage_key( $origin );
			if ( '' === $key ) {
				return false;
			}
			$secret = sodium_crypto_sign_secretkey( sodium_crypto_sign_keypair() );
			if ( hash_equals( sodium_crypto_sign_publickey_from_secretkey( $secret ), $server ) ) {
				return false;
			}
			$nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$sealed = sodium_crypto_secretbox( $secret . $server, $nonce, $key );
			$record = array(
				'v'      => 1,
				'origin' => $origin,
				'nonce'  => sodium_bin2base64( $nonce, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING ),
				'sealed' => sodium_bin2base64( $sealed, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING ),
			);
			if ( ! add_option( self::KEY_OPTION, $record, '', false ) ) {
				return false;
			}
			list( $saved_site, $saved_server ) = self::configured_keys();
			return hash_equals( $secret, $saved_site ) && hash_equals( $server, $saved_server );
		} catch ( Throwable $error ) {
			// Never disclose cryptographic inputs or retry an uncertain write.
			return false;
		}
	}

	/**
	 * Read only the two fixed legacy constants or the exact local encrypted record.
	 *
	 * @return array Site secret and app public key bytes, or two empty strings.
	 */
	public static function configured_keys(): array {
		$empty = array( '', '' );
		if ( ! self::setup_available() ) {
			return $empty;
		}
		if ( self::legacy_keys() ) {
			if ( ! defined( 'WPCONNECTOR_OUTBOUND_READ_ENABLED' ) || ! defined( 'WPCONNECTOR_OUTBOUND_READ_SITE_SECRET' ) ||
				! defined( 'WPCONNECTOR_OUTBOUND_READ_SERVER_PUBLIC' ) ) {
				return $empty;
			}
			$site   = self::decode( constant( 'WPCONNECTOR_OUTBOUND_READ_SITE_SECRET' ), 64 );
			$server = self::decode( constant( 'WPCONNECTOR_OUTBOUND_READ_SERVER_PUBLIC' ), 32 );
			return '' !== $site && '' !== $server ? array( $site, $server ) : $empty;
		}
		$origin = OutboundLocalAuthorization::origin();
		$record = self::key_record();
		if ( ! is_array( $record ) || 4 !== count( $record ) || 1 !== ( $record['v'] ?? null ) ||
			( $record['origin'] ?? null ) !== $origin || ! function_exists( 'sodium_crypto_sign_publickey_from_secretkey' ) ) {
			return $empty;
		}
		try {
			$key    = self::storage_key( $origin );
			$nonce  = self::decode( $record['nonce'] ?? null, 24 );
			$sealed = self::decode( $record['sealed'] ?? null, 112 );
			if ( '' === $key || '' === $nonce || '' === $sealed ) {
				return $empty;
			}
			$raw = sodium_crypto_secretbox_open( $sealed, $nonce, $key );
			if ( ! is_string( $raw ) || 96 !== strlen( $raw ) ) {
				return $empty;
			}
			$site   = substr( $raw, 0, 64 );
			$server = substr( $raw, 64 );
			return hash_equals( sodium_crypto_sign_publickey_from_secretkey( $site ), $server ) ? $empty : array( $site, $server );
		} catch ( Throwable $error ) {
			return $empty;
		}
	}

	/**
	 * Retain the explicit legacy server gate. A managed installation is enabled
	 * only for its exact configured key pair, never merely by opening the UI.
	 *
	 * @param string $site_key Site signing secret bytes.
	 * @param string $server_key Pinned app public key bytes.
	 * @return bool Whether local key preparation has been enabled.
	 */
	public static function keys_enabled( string $site_key, string $server_key ): bool {
		if ( ! self::setup_available() ) {
			return false;
		}
		list( $site, $server ) = self::configured_keys();
		return '' !== $site && '' !== $server && hash_equals( $site, $site_key ) && hash_equals( $server, $server_key );
	}

	/** Register one native WordPress cron callback, not a global custom recurrence. */
	public static function register(): void {
		add_action( self::CRON_HOOK, array( self::class, 'tick' ) );
	}

	/**
	 * Schedule the next single event in this installation's stable bounded phase.
	 * Core consumes the current event before invoking its callback.
	 *
	 * @param string $site Exact local HTTPS origin.
	 * @return bool Whether a next event exists.
	 */
	private static function schedule_next( string $site ): bool {
		if ( '' === $site ) {
			return false;
		}
		if ( false !== wp_next_scheduled( self::CRON_HOOK ) ) {
			return true;
		}
		// Keep the fleet default unless this exact installation opts in at the server.
		$configured = defined( 'WPCONNECTOR_OUTBOUND_POLL_INTERVAL' ) ? constant( 'WPCONNECTOR_OUTBOUND_POLL_INTERVAL' ) : getenv( 'WPCONNECTOR_OUTBOUND_POLL_INTERVAL' );
		$interval   = filter_var(
			$configured,
			FILTER_VALIDATE_INT,
			array(
				'options' => array(
					'min_range' => self::MIN_INTERVAL,
					'max_range' => self::INTERVAL,
				),
			)
		);
		$interval   = false === $interval ? self::INTERVAL : $interval;
		$phase      = hexdec( substr( hash( 'sha256', $site ), 0, 6 ) ) % $interval;
		$now        = time();
		$delay      = ( $phase - $now % $interval + $interval ) % $interval;
		$when       = $now + ( 60 > $delay ? $delay + $interval : $delay );
		return true === wp_schedule_single_event( $when, self::CRON_HOOK ) && wp_next_scheduled( self::CRON_HOOK ) === $when;
	}

	/**
	 * Read the exact site's saved binding, even if local consent expired.
	 * Keeping the binding until confirmed retirement permits safe revocation retry.
	 *
	 * @return array Empty when no valid local binding is recorded.
	 */
	private static function schedule_state(): array {
		wp_cache_delete( self::OPTION, 'options' );
		$state = get_option( self::OPTION, false );
		$site  = OutboundLocalAuthorization::origin();
		if ( '' === $site || ! is_array( $state ) || ( $state['site'] ?? null ) !== $site ||
			! is_string( $state['grant'] ?? null ) || 1 !== preg_match( '/^[a-f0-9]{32}$/D', $state['grant'] ) ||
			! is_string( $state['binding'] ?? null ) || 1 !== preg_match( '/^[a-f0-9]{32}$/D', $state['binding'] ) ) {
			return array();
		}
		return $state;
	}

	/**
	 * Return the saved site-scoped binding for local revocation.
	 *
	 * @return string Exact binding, or empty.
	 */
	public static function saved_binding(): string {
		return self::schedule_state()['binding'] ?? '';
	}

	/**
	 * Read schedule state only while the same local authorization remains active.
	 *
	 * @param string $site_key Site secret bytes.
	 * @param string $server_key Pinned app public key bytes.
	 * @return string Exact binding, or empty.
	 */
	public static function scheduled_binding( string $site_key, string $server_key ): string {
		$state = self::schedule_state();
		$grant = OutboundLocalAuthorization::current( $site_key, $server_key );
		return '' !== $grant && ( $state['grant'] ?? null ) === $grant ? $state['binding'] : '';
	}

	/**
	 * Preserve an acknowledged exact binding before scheduling so a failed
	 * first poll cannot lose the identifier needed for safe revocation.
	 *
	 * @param string $grant Current local authorization.
	 * @param string $binding Central binding returned by the verified exchange.
	 * @param string $site_key Site signing secret.
	 * @param string $server_key Pinned app signing public key.
	 * @return bool Whether the exact local binding is saved.
	 */
	public static function remember_binding( string $grant, string $binding, string $site_key, string $server_key ): bool {
		if ( ! is_admin() || ! current_user_can( 'manage_options' ) ||
			! OutboundLocalAuthorization::active( $grant, $site_key, $server_key ) ||
			1 !== preg_match( '/^[a-f0-9]{32}$/D', $binding ) ) {
			return false;
		}
		wp_cache_delete( self::OPTION, 'options' );
		$state = get_option( self::OPTION, false );
		if ( false !== $state ) {
			return self::scheduled_binding( $site_key, $server_key ) === $binding;
		}
		if ( false !== wp_next_scheduled( self::CRON_HOOK ) ) {
			return false;
		}
		$state = array(
			'grant'   => $grant,
			'binding' => $binding,
			'site'    => OutboundLocalAuthorization::origin(),
		);
		return add_option( self::OPTION, $state, '', false ) && self::scheduled_binding( $site_key, $server_key ) === $binding;
	}

	/**
	 * Start one recurring read only after a successful signed cycle and owner approval.
	 * Caller must have checked the private administrator form nonce.
	 *
	 * @param string $grant Current local authorization identifier.
	 * @param string $binding Exact central enrollment.
	 * @param string $site_key Site secret bytes.
	 * @param string $server_key Pinned app public key bytes.
	 * @return bool
	 */
	public static function start( string $grant, string $binding, string $site_key, string $server_key ): bool {
		if ( ! is_admin() || ! current_user_can( 'manage_options' ) ||
			! OutboundLocalAuthorization::active( $grant, $site_key, $server_key ) ||
			1 !== preg_match( '/^[a-f0-9]{32}$/D', $binding ) ) {
			return false;
		}
		wp_cache_delete( self::OPTION, 'options' );
		$existing = get_option( self::OPTION, false );
		if ( false !== $existing ) {
			// Only an explicit administrator request for the same valid binding can repair a missing event.
			if ( self::scheduled_binding( $site_key, $server_key ) !== $binding ) {
				return false;
			}
			if ( false !== wp_next_scheduled( self::CRON_HOOK ) ) {
				return true;
			}
		} elseif ( false !== wp_next_scheduled( self::CRON_HOOK ) ) {
			return false;
		}
		$status = self::run( $grant, $binding, $site_key, $server_key );
		if ( ! in_array( $status, array( 'idle', 'submitted' ), true ) ||
			! OutboundLocalAuthorization::active( $grant, $site_key, $server_key ) ) {
			return false;
		}
		$state = array(
			'grant'   => $grant,
			'binding' => $binding,
			'site'    => OutboundLocalAuthorization::origin(),
		);
		if ( false === $existing && ! add_option( self::OPTION, $state, '', false ) ) {
			return false;
		}
		if ( ! self::schedule_next( $state['site'] ) || self::scheduled_binding( $site_key, $server_key ) !== $binding ) {
			if ( false === $existing ) {
				self::stop();
			} else {
				self::pause();
			}
			return false;
		}
		return true;
	}

	/** Execute only within native cron, with the same HTTPS and consent guards. */
	public static function tick(): void {
		if ( ! wp_doing_cron() || ! is_ssl() ) {
			return;
		}
		list( $site_key, $server_key ) = self::configured_keys();

		$binding = self::scheduled_binding( $site_key, $server_key );
		$grant   = OutboundLocalAuthorization::current( $site_key, $server_key );
		if ( '' === $binding || '' === $grant ) {
			self::pause();
			return;
		}
		// Arrange the next event before network I/O; never loop within a cron request.
		self::schedule_next( OutboundLocalAuthorization::origin() );
		if ( self::scheduled_binding( $site_key, $server_key ) !== $binding ) {
			self::pause();
			return;
		}
		self::run( $grant, $binding, $site_key, $server_key );
	}

	/**
	 * Unschedule future polling but retain the binding for explicit revocation.
	 *
	 * @return bool Whether no event remains.
	 */
	public static function pause(): bool {
		wp_clear_scheduled_hook( self::CRON_HOOK );
		return false === wp_next_scheduled( self::CRON_HOOK );
	}

	/**
	 * Stop local scheduled processing without claiming remote revocation.
	 *
	 * @return bool Local cleanup verified.
	 */
	public static function stop(): bool {
		delete_option( self::OPTION );
		wp_cache_delete( self::OPTION, 'options' );
		return self::pause() && false === get_option( self::OPTION, false );
	}

	/**
	 * Enable signed request-time delivery automatically on real HTTPS sites.
	 * The central signature, exact local grant and active binding remain required;
	 * an explicit false constant is retained only as an emergency local opt-out.
	 *
	 * @return bool
	 */
	private static function wake_enabled(): bool {
		return ( ! defined( 'WPCONNECTOR_OUTBOUND_WAKE_ENABLED' ) || true === constant( 'WPCONNECTOR_OUTBOUND_WAKE_ENABLED' ) ) &&
			function_exists( 'wp_get_environment_type' ) &&
			in_array( wp_get_environment_type(), array( 'staging', 'production' ), true ) && is_ssl();
	}

	/**
	 * Authenticate a signed wake on the existing REST execute route.
	 * No WordPress user, native action, capability or credential is granted.
	 *
	 * @param \WP_REST_Request $request Exact signed request.
	 * @return array|null
	 */
	public static function wake_envelope( \WP_REST_Request $request ): ?array {
		if ( ! self::wake_enabled() ||
			'POST' !== $request->get_method() || '/webactueel-wordpress-connector/v1/execute' !== $request->get_route() ||
			'application/json' !== $request->get_header( 'content-type' ) || $request->get_header( 'authorization' ) ||
			$request->get_header( 'cookie' ) || $request->get_header( 'x-wpconnector-public-repository' ) ||
			$request->get_header( 'x-webactueel-github-oidc' ) ) {
			return null;
		}
		list( $site_key, $server_key ) = self::configured_keys();
		$binding                       = self::scheduled_binding( $site_key, $server_key );
		if ( '' === $binding || '' === OutboundLocalAuthorization::current( $site_key, $server_key ) ) {
			return null;
		}
		return OutboundReadProtocol::verify_wake(
			array(
				'aud'   => OutboundReadProtocol::audience(),
				'site'  => OutboundLocalAuthorization::origin(),
				'grant' => $binding,
			),
			(string) $request->get_body(),
			(string) $request->get_header( 'x-wpconnector-wake-signature' ),
			$server_key,
			time()
		);
	}

	/**
	 * Run only the exact approved identity job targeted by a signed wake.
	 *
	 * @param \WP_REST_Request $request Authenticated wake request.
	 * @return bool Whether a verified wake was accepted, not job completion.
	 */
	public static function wake_identity( \WP_REST_Request $request ): bool {
		$wake = self::wake_envelope( $request );
		if ( null === $wake || 'identity' !== $wake['channel'] ) {
			return false;
		}
		list( $site_key, $server_key ) = self::configured_keys();
		$grant                         = OutboundLocalAuthorization::current( $site_key, $server_key );
		if ( '' === $grant || self::scheduled_binding( $site_key, $server_key ) !== $wake['grant'] ) {
			return false;
		}
		self::run( $grant, $wake['grant'], $site_key, $server_key, $wake['job'] );
		return true;
	}

	/**
	 * Run a single, synchronous poll/read/submit cycle.
	 *
	 * @param string $local_grant Local outbound-only authorization identifier (never sent).
	 * @param string $binding Site-scoped central enrollment identifier.
	 * @param string $site_key Site signing secret bytes.
	 * @param string $server_key Pinned central signing public key bytes.
	 * @param string $target Optional exact queued job identifier.
	 * @return string A non-sensitive status only.
	 */
	public static function run( string $local_grant, string $binding, string $site_key, string $server_key, string $target = '' ): string {
		if ( ! self::keys_enabled( $site_key, $server_key ) ||
			strlen( $site_key ) !== 64 || strlen( $server_key ) !== 32 || 1 !== preg_match( '/^[a-f0-9]{32}$/D', $binding ) ||
			! OutboundLocalAuthorization::active( $local_grant, $site_key, $server_key ) ) {
			return 'disabled';
		}
		$site = OutboundLocalAuthorization::origin();
		if ( '' === $site ) {
			return 'disabled';
		}
		$scope = array(
			'aud'   => OutboundReadProtocol::audience(),
			'site'  => $site,
			'grant' => $binding,
		);
		try {
			$nonce  = bin2hex( random_bytes( 16 ) );
			$fields = array( 'nonce' => $nonce );
			if ( '' !== $target ) {
				$fields['target'] = $target;
			}
			$poll = OutboundReadProtocol::sign_site_message( $scope, 'poll', $fields, $site_key, time() );
			if ( null === $poll ) {
				return 'unavailable';
			}
			$reply = self::send( self::POLL_PATH, $binding, $poll );
			if ( is_wp_error( $reply ) ) {
				return 'unavailable';
			}
			$status = wp_remote_retrieve_response_code( $reply );
			if ( 204 === $status ) {
				return 'idle';
			}
			if ( 200 !== $status || 'application/json' !== wp_remote_retrieve_header( $reply, 'content-type' ) ) {
				return 'unavailable';
			}
			$body  = wp_remote_retrieve_body( $reply );
			$proof = wp_remote_retrieve_header( $reply, 'x-wp-read-signature' );
			if ( ! is_string( $body ) || ! is_string( $proof ) ) {
				return 'unavailable';
			}
			$job = OutboundReadProtocol::verify_job( $scope, $nonce, $body, $proof, $server_key, time() );
			if ( null === $job || ( '' !== $target && $target !== $job['job'] ) || ! OutboundLocalAuthorization::active( $local_grant, $site_key, $server_key ) ) {
				return 'unavailable';
			}
			// Reuse only the registered semantics for this empty-payload read.
			$identity = ( new SiteIdentityAdapter() )->inspect();
			if ( $job['exp'] <= time() || ! OutboundLocalAuthorization::active( $local_grant, $site_key, $server_key ) ) {
				return 'unavailable';
			}
			$result = OutboundReadProtocol::sign_site_message(
				$scope,
				'result',
				array(
					'nonce'    => bin2hex( random_bytes( 16 ) ),
					'job'      => $job['job'],
					'lease'    => $job['lease'],
					'identity' => $identity,
				),
				$site_key,
				time()
			);
			if ( null === $result || ! OutboundLocalAuthorization::active( $local_grant, $site_key, $server_key ) ) {
				return 'unavailable';
			}
			$submitted = self::send( self::RESULT_PATH, $binding, $result );
			return ! is_wp_error( $submitted ) && 204 === wp_remote_retrieve_response_code( $submitted ) ? 'submitted' : 'unavailable';
		} catch ( Throwable $error ) {
			return 'unavailable';
		}
	}

	/**
	 * Retire one central binding after locally removing access.
	 *
	 * @param string $binding Central read binding.
	 * @param string $site_key Site signing secret.
	 * @return bool Whether Cloudflare acknowledged retirement.
	 */
	public static function revoke_central( string $binding, string $site_key ): bool {
		$site = OutboundLocalAuthorization::origin();
		if ( ! is_admin() || ! current_user_can( 'manage_options' ) ||
			'' === $site || 1 !== preg_match( '/^[a-f0-9]{32}$/D', $binding ) ) {
			return false;
		}
		try {
			$packet = OutboundReadProtocol::sign_site_message(
				array(
					'aud'   => OutboundReadProtocol::audience(),
					'site'  => $site,
					'grant' => $binding,
				),
				'revoke',
				array( 'nonce' => bin2hex( random_bytes( 16 ) ) ),
				$site_key,
				time()
			);
			if ( null === $packet ) {
				return false;
			}
			$reply = self::send( self::REVOKE_PATH, $binding, $packet );
			return ! is_wp_error( $reply ) && 204 === wp_remote_retrieve_response_code( $reply );
		} catch ( Throwable $error ) {
			return false;
		}
	}

	/**
	 * Post a signed request to the fixed first-party app only.
	 *
	 * @param string $path Internal path.
	 * @param string $binding Central enrollment identifier.
	 * @param array  $packet Signed message.
	 * @return array|\WP_Error
	 */
	private static function send( string $path, string $binding, array $packet ) {
		return wp_safe_remote_post(
			OutboundReadProtocol::audience() . $path,
			array(
				'headers'             => array(
					'Content-Type'        => 'application/json',
					'X-WP-Read-Binding'   => $binding,
					'X-WP-Read-Signature' => $packet['signature'],
				),
				'body'                => $packet['body'],
				'redirection'         => 0,
				'sslverify'           => true,
				'timeout'             => 5,
				'limit_response_size' => 1100,
			)
		);
	}
}
