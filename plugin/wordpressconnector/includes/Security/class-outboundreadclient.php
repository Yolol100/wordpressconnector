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

	public const CRON_HOOK = 'wpconnector_outbound_read_tick';
	public const OPTION    = 'wpconnector_outbound_schedule';
	private const INTERVAL = 900;

	/**
	 * Read a key from explicitly configured local server settings.
	 *
	 * @param string $name Fixed server constant name.
	 * @param int    $length Required key length in bytes.
	 * @return string Empty string for missing or invalid key.
	 */
	private static function configured_key( string $name, int $length ): string {
		if ( ! defined( $name ) || ! function_exists( 'sodium_base642bin' ) || ! function_exists( 'sodium_bin2base64' ) ) {
			return '';
		}
		$value = constant( $name );
		if ( ! is_string( $value ) || 1 !== preg_match( '/^[a-zA-Z0-9_-]{43,86}$/D', $value ) ) {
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
	 * Read only the two fixed server keys, never a caller-selected constant.
	 *
	 * @return array Site secret and app public key bytes.
	 */
	public static function configured_keys(): array {
		return array(
			self::configured_key( 'WPCONNECTOR_OUTBOUND_READ_SITE_SECRET', 64 ),
			self::configured_key( 'WPCONNECTOR_OUTBOUND_READ_SERVER_PUBLIC', 32 ),
		);
	}

	/** Register one native WordPress cron callback, not a global custom recurrence. */
	public static function register(): void {
		add_action( self::CRON_HOOK, array( self::class, 'tick' ) );
	}

	/**
	 * Schedule the next single event in this installation's stable 15-minute phase.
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
		$phase = hexdec( substr( hash( 'sha256', $site ), 0, 6 ) ) % self::INTERVAL;
		$now   = time();
		$delay = ( $phase - $now % self::INTERVAL + self::INTERVAL ) % self::INTERVAL;
		$when  = $now + ( 60 > $delay ? $delay + self::INTERVAL : $delay );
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
	 * Run a single, synchronous poll/read/submit cycle.
	 *
	 * @param string $local_grant Local outbound-only authorization identifier (never sent).
	 * @param string $binding Site-scoped central enrollment identifier.
	 * @param string $site_key Site signing secret bytes.
	 * @param string $server_key Pinned central signing public key bytes.
	 * @return string A non-sensitive status only.
	 */
	public static function run( string $local_grant, string $binding, string $site_key, string $server_key ): string {
		if ( ! defined( 'WPCONNECTOR_OUTBOUND_READ_ENABLED' ) || true !== constant( 'WPCONNECTOR_OUTBOUND_READ_ENABLED' ) ||
			strlen( $site_key ) !== 64 || strlen( $server_key ) !== 32 || 1 !== preg_match( '/^[a-f0-9]{32}$/D', $binding ) ||
			! OutboundLocalAuthorization::active( $local_grant, $site_key, $server_key ) ) {
			return 'disabled';
		}
		$site = OutboundLocalAuthorization::origin();
		if ( '' === $site ) {
			return 'disabled';
		}
		$scope = array(
			'aud'   => OutboundReadProtocol::AUDIENCE,
			'site'  => $site,
			'grant' => $binding,
		);
		try {
			$nonce = bin2hex( random_bytes( 16 ) );
			$poll  = OutboundReadProtocol::sign_site_message( $scope, 'poll', array( 'nonce' => $nonce ), $site_key, time() );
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
			if ( null === $job || ! OutboundLocalAuthorization::active( $local_grant, $site_key, $server_key ) ) {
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
					'aud'   => OutboundReadProtocol::AUDIENCE,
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
			OutboundReadProtocol::AUDIENCE . $path,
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
