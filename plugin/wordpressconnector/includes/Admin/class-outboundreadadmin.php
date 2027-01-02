<?php
/**
 * Single private WordPress connection action, with an automatic browser return.
 *
 * @package WordPressConnector
 */

declare(strict_types=1);

namespace Webactueel\WordPressConnector\Admin;

use Throwable;
use Webactueel\WordPressConnector\Security\CentralService;
use Webactueel\WordPressConnector\Security\OutboundLocalAuthorization;
use Webactueel\WordPressConnector\Security\OutboundReadClient;
use Webactueel\WordPressConnector\Security\OutboundReadEnrollment;
use Webactueel\WordPressConnector\Security\OutboundFileCanary;
use Webactueel\WordPressConnector\Security\OutboundManagementAuthorization;
use Webactueel\WordPressConnector\Security\OwnerConfig;
use Webactueel\WordPressConnector\Security\OutboundManagementRead;
use Webactueel\WordPressConnector\Runtime\Registry;

/**
 * The owner approves the exact site and the displayed connection profile.
 * No private key, proof, registration form or binding code is exposed.
 */
final class OutboundReadAdmin {
	private const PAGE        = 'wordpressconnector';
	private const LEGACY_PAGE = 'wpconnector-outbound-read';
	private const CONNECT     = 'wpconnector_outbound_connect';
	private const RETURN_TO   = 'wpconnector_outbound_return';
	private const SETUP       = '/wordpress/outbound-configure';

	public const PENDING_OPTION = 'wpconnector_outbound_connect_pending';

	/**
	 * Installed action registry for the owner form.
	 *
	 * @var Registry|null
	 */
	private static ?Registry $registry = null;

	/**
	 * Register native authenticated admin handlers using the actual action catalog.
	 *
	 * @param Registry|null $registry Installed native actions.
	 */
	public static function register( ?Registry $registry = null ): void {
		self::$registry = $registry;
		add_action( 'admin_init', array( self::class, 'redirect_legacy_page' ) );
		add_action( 'load-settings_page_wordpressconnector', array( self::class, 'prepare_settings_page' ) );
		add_action( 'admin_post_' . self::CONNECT, array( self::class, 'connect' ) );
		add_action( 'admin_post_' . self::RETURN_TO, array( self::class, 'return_from_app' ) );
		if ( defined( 'WPCONNECTOR_FILE' ) ) {
			add_filter( 'plugin_action_links_' . plugin_basename( WPCONNECTOR_FILE ), array( self::class, 'plugin_link' ) );
		}
	}

	/**
	 * Add the connection link to this plugin's existing native Plugins row.
	 *
	 * @param array $links Existing plugin action links.
	 * @return array The same links plus the private setup link.
	 */
	public static function plugin_link( array $links ): array {
		if ( '' !== self::owner_session() ) {
			$links[] = '<a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Instellingen', 'wordpressconnector' ) . '</a>';
		}
		return $links;
	}

	/** Keep old bookmarks working without a second menu or renderer. */
	public static function redirect_legacy_page(): void {
		global $pagenow, $plugin_page;
		if ( 'options-general.php' !== $pagenow || 'GET' !== self::method() || self::LEGACY_PAGE !== $plugin_page || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		self::private_headers();
		wp_safe_redirect( self::page_url(), 302, 'WordPress Connector' );
		exit;
	}

	/** Apply the privacy headers before the canonical page emits HTML. */
	public static function prepare_settings_page(): void {
		self::private_headers();
	}

	/** Is the existing central connection screen usable by this administrator? */
	public static function available(): bool {
		return '' !== self::owner_session();
	}

	/** Exact authenticated admin browser session; reject alternate admin hosts. */
	private static function owner_session(): string {
		$site = OutboundLocalAuthorization::origin();
		if ( '' === $site || ! OutboundReadClient::setup_available() || ! is_admin() ||
			! is_user_logged_in() || ! current_user_can( 'manage_options' ) || get_current_user_id() <= 0 ||
			admin_url( 'admin-post.php' ) !== $site . '/wp-admin/admin-post.php' ||
			! function_exists( 'wp_get_session_token' ) ) {
			return '';
		}
		$session = wp_get_session_token();
		return is_string( $session ) && strlen( $session ) >= 32 && strlen( $session ) <= 256 ? $session : '';
	}

	/** Native settings URL, never caller supplied. */
	private static function page_url(): string {
		return admin_url( 'options-general.php?page=' . self::PAGE ) . '#wpconnector-chatgpt';
	}

	/** Request method from the native admin request. */
	private static function method(): string {
		return isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] )
			? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
	}

	/** Disable caching and referrer disclosure before handling browser state. */
	private static function private_headers(): void {
		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );
	}

	/**
	 * Return a non-secret status to the local settings page.
	 *
	 * @param string $status Fixed internal result code.
	 */
	private static function back( string $status ): void {
		$url = add_query_arg( 'wpconnector_outbound_status', $status, self::page_url() );
		$url = add_query_arg( '_wpnonce', wp_create_nonce( 'wpconnector_outbound_notice:' . $status ), $url );
		wp_safe_redirect( $url, 303, 'WordPress Connector' );
		exit;
	}

	/**
	 * Generate a PKCE verifier bound to the original WordPress login session.
	 * Neither the session token nor the verifier is persisted or sent in a URL.
	 *
	 * @param string $state One-use local browser state.
	 * @param string $session Local WordPress session token.
	 * @return string Hexadecimal verifier.
	 */
	private static function verifier( string $state, string $session ): string {
		return hash_hmac( 'sha256', "webactueel/outbound-connect/v1\n" . $state, $session );
	}

	/**
	 * Read a fresh, fixed pending option.
	 *
	 * @return mixed Pending record or false.
	 */
	private static function pending() {
		wp_cache_delete( self::PENDING_OPTION, 'options' );
		return get_option( self::PENDING_OPTION, false );
	}

	/**
	 * Encode the exact local site public key, not a supplied origin or key.
	 *
	 * @param string $secret Local site secret bytes.
	 * @return string Public site key.
	 */
	private static function public_key( string $secret ): string {
		return sodium_bin2base64( sodium_crypto_sign_publickey_from_secretkey( $secret ), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING );
	}

	/**
	 * Prepare the existing key and local grant only after the Connect form.
	 *
	 * @return array Configured keys or an empty pair on failure.
	 */
	private static function keys_for_connection(): array {
		list( $site, $server ) = OutboundReadClient::configured_keys();
		if ( '' === $site && '' === $server && OutboundReadClient::can_prepare_keys() ) {
			OutboundReadClient::prepare_keys( CentralService::staging_public_key() );
			list( $site, $server ) = OutboundReadClient::configured_keys();
		}
		if ( 64 !== strlen( $site ) || 32 !== strlen( $server ) ||
			! function_exists( 'sodium_bin2base64' ) || ! function_exists( 'sodium_crypto_sign_publickey_from_secretkey' ) ||
			! hash_equals( CentralService::staging_public_key(), sodium_bin2base64( $server, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING ) ) ) {
			return array( '', '' );
		}
		return array( $site, $server );
	}

	/**
	 * Complete the explicitly approved initial management profile after binding.
	 * An old read-only form, changed registry or changed owner never grants it.
	 *
	 * @param string $fingerprint Exact pre-enrollment owner snapshot.
	 * @return string Non-secret status.
	 */
	private static function finish_management( string $fingerprint ): string {
		if ( '' === $fingerprint || null === self::$registry ) {
			return 'connected';
		}
		$intent = OutboundManagementAuthorization::connection_selection( self::$registry );
		$bulk   = OutboundManagementAuthorization::bulk_selection( self::$registry );
		if ( ! $intent || ! $bulk || ! hash_equals( $intent['fingerprint'], $fingerprint ) || $intent['actions'] !== $bulk['actions'] ) {
			return 'management_unavailable';
		}
		$status = OutboundManagementRead::save_selection( self::$registry, $bulk['actions'] );
		if ( ! in_array( $status, array( 'approved', 'unchanged' ), true ) ) {
			return 'management_unavailable';
		}
		return OutboundManagementRead::synchronize( self::$registry, true ) ? 'management_synced' : 'management_pending';
	}

	/** Start or disconnect from the single native owner form. */
	public static function connect(): void {
		self::private_headers();
		$session = self::owner_session();
		if ( '' === $session || 'POST' !== self::method() ) {
			wp_die( 'Geen toegang.' );
		}
		$decision = isset( $_POST['wpconnector_outbound_decision'] ) && is_string( $_POST['wpconnector_outbound_decision'] )
			? sanitize_key( wp_unslash( $_POST['wpconnector_outbound_decision'] ) ) : '';
		// Distinct local consent. The normal read approval cannot authorize this.
		if ( in_array( $decision, array( 'canary_approve', 'canary_revoke' ), true ) ) {
			check_admin_referer( 'wpconnector_outbound_file_canary' );
			if ( ! class_exists( OutboundFileCanary::class ) ) {
				self::back( 'canary_unavailable' );
			}
			if ( 'canary_revoke' === $decision ) {
				self::back( OutboundFileCanary::revoke() ? 'canary_revoked' : 'canary_unavailable' );
			}
			$path = isset( $_POST['wpconnector_canary_path'] ) && is_string( $_POST['wpconnector_canary_path'] )
				? sanitize_text_field( wp_unslash( $_POST['wpconnector_canary_path'] ) ) : '';
			// The sanitized path is not a free-form target. It must also match
			// the exact locally derived path shown by this form.
			$job = '';
			if ( isset( $_POST['wpconnector_canary_job'] ) ) {
				$job = is_string( $_POST['wpconnector_canary_job'] )
					? filter_var( wp_unslash( $_POST['wpconnector_canary_job'] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/^(?:[a-f0-9]{32})?\\z/' ) ) ) : false;
				if ( false === $job ) {
					self::back( 'canary_unavailable' );
					return;
				}
			}
			self::back( OutboundFileCanary::approve( $path, $job ) ? 'canary_approved' : 'canary_unavailable' );
		}
		check_admin_referer( self::CONNECT );
		if ( 'read_check' === $decision ) {
			// Existing identity read only: never renew a grant or enroll here.
			list( $site_key, $server_key ) = OutboundReadClient::configured_keys();
			if ( 64 !== strlen( $site_key ) || 32 !== strlen( $server_key ) ||
				! function_exists( 'sodium_bin2base64' ) ||
				! hash_equals( CentralService::staging_public_key(), sodium_bin2base64( $server_key, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING ) ) ) {
				self::back( 'read_check_unavailable' );
			}
			$grant   = OutboundLocalAuthorization::current( $site_key, $server_key );
			$binding = OutboundReadClient::scheduled_binding( $site_key, $server_key );
			if ( '' === $grant || '' === $binding ) {
				self::back( 'read_check_unavailable' );
			}
			if ( false === wp_next_scheduled( OutboundReadClient::CRON_HOOK ) ) {
				// start() performs one signed identity cycle before repairing the event.
				self::back( OutboundReadClient::start( $grant, $binding, $site_key, $server_key ) ? 'read_check_repaired' : 'read_check_unavailable' );
			}
			$status = OutboundReadClient::run( $grant, $binding, $site_key, $server_key );
			self::back( in_array( $status, array( 'idle', 'submitted' ), true ) ? 'read_check_' . $status : 'read_check_unavailable' );
		}
		if ( 'disconnect' === $decision ) {
			if ( class_exists( \Webactueel\WordPressConnector\Security\OutboundManagementAuthorization::class ) &&
				! \Webactueel\WordPressConnector\Security\OutboundManagementAuthorization::revoke() ) {
				self::back( 'unconfirmed' );
			}
			if ( class_exists( OutboundFileCanary::class ) && ! OutboundFileCanary::revoke() ) {
				self::back( 'unconfirmed' );
			}
			list( $site_key ) = OutboundReadClient::configured_keys();

			$binding = OutboundReadClient::saved_binding();
			delete_option( self::PENDING_OPTION );
			if ( ! OutboundLocalAuthorization::revoke() ) {
				self::back( 'unconfirmed' );
			}
			OutboundReadClient::pause();
			if ( '' === $binding || OutboundReadClient::revoke_central( $binding, $site_key ) ) {
				self::back( OutboundReadClient::stop() ? 'disconnected' : 'unconfirmed' );
			}
			self::back( 'revocation_pending' );
		}
		if ( ! in_array( $decision, array( 'connect', 'connect_management' ), true ) ) {
			self::back( 'unconfirmed' );
		}
		// The Connect button itself maintains the owner management constants
		// in wp-config.php, before any selection is built: no site needs a
		// manual wp-config edit. When the file changed, this form was rendered
		// under the old configuration and its owner nonce is bound to the exact
		// selection shown then, so return once and let the settings page render
		// the new exact selection for the owner's next click.
		if ( class_exists( OwnerConfig::class ) ) {
			$owner_config = OwnerConfig::ensure();
			if ( 'updated' === $owner_config ) {
				self::back( 'config_enabled' );
			}
			if ( 'failed' === $owner_config ) {
				self::back( 'config_manual' );
			}
		}
		$management = '';
		if ( 'connect_management' === $decision ) {
			$intent = null !== self::$registry ? OutboundManagementAuthorization::connection_selection( self::$registry ) : array();
			if ( ! $intent ) {
				self::back( 'management_unavailable' );
			}
			check_admin_referer( 'wpconnector_outbound_owner_v1:' . $intent['fingerprint'], 'wpconnector_outbound_management_nonce' );
			$management = $intent['fingerprint'];
		}
		try {
			list( $site_key, $server_key ) = self::keys_for_connection();
			if ( '' === $site_key || '' === $server_key ) {
				self::back( 'unavailable' );
			}
			$grant = OutboundLocalAuthorization::current( $site_key, $server_key );
			if ( '' === $grant && OutboundLocalAuthorization::approve( $site_key, $server_key ) ) {
				$grant = OutboundLocalAuthorization::current( $site_key, $server_key );
			}
			if ( '' === $grant ) {
				self::back( 'consent_required' );
			}
			$saved = OutboundReadClient::saved_binding();
			if ( '' !== $saved ) {
				$started = OutboundReadClient::start( $grant, $saved, $site_key, $server_key );
				self::back( $started ? self::finish_management( $management ) : 'unconfirmed' );
			}
			$previous = self::pending();
			if ( false !== $previous ) {
				if ( ! is_array( $previous ) || ! is_int( $previous['expires'] ?? null ) || $previous['expires'] >= time() ) {
					self::back( 'pending' );
				}
				delete_option( self::PENDING_OPTION );
			}
			$state   = bin2hex( random_bytes( 32 ) );
			$origin  = OutboundLocalAuthorization::origin();
			$pending = array(
				'state'   => hash( 'sha256', $state ),
				'session' => hash( 'sha256', $session ),
				'user'    => get_current_user_id(),
				'origin'  => $origin,
				'grant'   => $grant,
				'expires' => time() + 300,
				'nonce'   => wp_create_nonce( self::RETURN_TO . ':' . hash( 'sha256', $state ) ),
			);
			if ( '' !== $management ) {
				$pending['owner_v1'] = $management;
			}
			if ( ! add_option( self::PENDING_OPTION, $pending, '', false ) || self::pending() !== $pending ) {
				self::back( 'pending' );
			}
			$url = CentralService::staging_issuer() . self::SETUP . '?' . http_build_query(
				array(
					'site'           => $origin,
					'site_key'       => self::public_key( $site_key ),
					'state'          => $state,
					'code_challenge' => hash( 'sha256', self::verifier( $state, $session ) ),
				),
				'',
				'&',
				PHP_QUERY_RFC3986
			);
			// The sole cross-origin redirect is to the compiled trusted app host.
			$allow = static function ( array $hosts ): array {
				$hosts[] = (string) wp_parse_url( CentralService::staging_issuer(), PHP_URL_HOST );
				return $hosts;
			};
			add_filter( 'allowed_redirect_hosts', $allow );
			$redirected = wp_safe_redirect( $url, 303, 'WordPress Connector' );
			remove_filter( 'allowed_redirect_hosts', $allow );
			if ( $redirected ) {
				exit;
			}
		} catch ( Throwable $error ) {
			// Deliberately omit exception details and secret-bearing inputs.
			self::back( 'unconfirmed' );
		}
		self::back( 'unconfirmed' );
	}

	/**
	 * Verify exact response shape.
	 *
	 * @param array $value Response object.
	 * @param array $keys Allowed keys.
	 * @return bool Whether all keys match.
	 */
	private static function exact( array $value, array $keys ): bool {
		return count( $value ) === count( $keys ) && ! array_diff( $keys, array_keys( $value ) );
	}

	/**
	 * A fixed, bounded server-to-server exchange, never a caller-provided URL.
	 *
	 * @param string $step Fixed exchange or finish step.
	 * @param array  $input One-use code, verifier and optional signed proof.
	 * @return array|null Exact JSON response object or null.
	 */
	private static function exchange( string $step, array $input ): ?array {
		if ( ! in_array( $step, array( 'exchange', 'finish' ), true ) ) {
			return null;
		}
		$response = wp_safe_remote_post(
			CentralService::staging_issuer() . self::SETUP . '/' . $step,
			array(
				'headers'             => array(
					'Content-Type'  => 'application/json',
					'Cache-Control' => 'no-store',
				),
				'body'                => wp_json_encode( $input ),
				'timeout'             => 10,
				'redirection'         => 0,
				'sslverify'           => true,
				'limit_response_size' => 4096,
			)
		);
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ||
			'application/json' !== wp_remote_retrieve_header( $response, 'content-type' ) ) {
			return null;
		}
		$raw = wp_remote_retrieve_body( $response );
		if ( ! is_string( $raw ) || strlen( $raw ) > 4096 ) {
			return null;
		}
		$value = json_decode( $raw, true, 8 );
		return is_array( $value ) ? $value : null;
	}

	/** Complete the one-use app return with the same authenticated WP owner. */
	public static function return_from_app(): void {
		self::private_headers();
		$session = self::owner_session();
		if ( '' === $session || 'GET' !== self::method() ) {
			wp_die( 'Geen toegang.' );
		}
		$p = self::pending();
		// Revalidate the initiating native session and nonce before consuming
		// any callback parameter. The one-use OAuth state is checked below.
		if ( ! is_array( $p ) || ! is_string( $p['state'] ?? null ) || ! is_string( $p['nonce'] ?? null ) ||
			! wp_verify_nonce( $p['nonce'], self::RETURN_TO . ':' . $p['state'] ) ) {
			self::back( 'unconfirmed' );
		}
		$state = isset( $_GET['state'] ) && is_string( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$code  = isset( $_GET['code'] ) && is_string( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		$site  = OutboundLocalAuthorization::origin();
		$keys  = array( 'state', 'session', 'user', 'origin', 'grant', 'expires', 'nonce' );
		if ( array_key_exists( 'owner_v1', $p ) ) {
			if ( ! is_string( $p['owner_v1'] ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $p['owner_v1'] ) ) {
				self::back( 'unconfirmed' );
			}
			$keys[] = 'owner_v1';
		}
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/D', $state ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $code ) ||
			! is_array( $p ) || ! self::exact( $p, $keys ) ||
			! is_string( $p['state'] ) || ! hash_equals( $p['state'], hash( 'sha256', $state ) ) ||
			! is_string( $p['session'] ) || ! hash_equals( $p['session'], hash( 'sha256', $session ) ) ||
			get_current_user_id() !== $p['user'] || $p['origin'] !== $site || ! is_string( $p['grant'] ) ||
			! is_int( $p['expires'] ) || $p['expires'] <= time() || $p['expires'] > time() + 300 ) {
			self::back( 'unconfirmed' );
		}
		list( $site_key, $server_key ) = OutboundReadClient::configured_keys();

		$grant = $p['grant'];
		if ( ! OutboundLocalAuthorization::active( $grant, $site_key, $server_key ) ||
			! delete_option( self::PENDING_OPTION ) ) {
			self::back( 'unconfirmed' );
		}
		try {
			$verifier = self::verifier( $state, $session );
			$exchange = self::exchange(
				'exchange',
				array(
					'code'     => $code,
					'verifier' => $verifier,
					'site'     => $site,
				)
			);
			if ( ! is_array( $exchange ) || ! self::exact( $exchange, array( 'code', 'claim' ) ) ||
				! is_string( $exchange['code'] ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $exchange['code'] ) ||
				! is_array( $exchange['claim'] ) ) {
				self::back( 'unconfirmed' );
			}
			$proof = OutboundReadEnrollment::proof( $exchange['claim'], $grant, $site_key, $server_key );
			if ( null === $proof || ! OutboundLocalAuthorization::active( $grant, $site_key, $server_key ) ) {
				self::back( 'unconfirmed' );
			}
			$result = self::exchange(
				'finish',
				array(
					'code'     => $exchange['code'],
					'verifier' => $verifier,
					'site'     => $site,
					'proof'    => $proof,
				)
			);
			if ( ! is_array( $result ) || ! self::exact( $result, array( 'site_id', 'binding_id', 'origin', 'access' ) ) ||
				$result['origin'] !== $site || 'read' !== $result['access'] || ! is_string( $result['site_id'] ) ||
				1 !== preg_match( '/^site-[a-f0-9]{32}$/D', $result['site_id'] ) || ! is_string( $result['binding_id'] ) ||
				1 !== preg_match( '/^[a-f0-9]{32}$/D', $result['binding_id'] ) ) {
				self::back( 'unconfirmed' );
			}
			$binding = $result['binding_id'];
			if ( ! OutboundReadClient::remember_binding( $grant, $binding, $site_key, $server_key ) ) {
				// Do not leave an acknowledged central binding when the original
				// local grant has been revoked during the browser return.
				if ( ! OutboundLocalAuthorization::active( $grant, $site_key, $server_key ) ) {
					OutboundReadClient::revoke_central( $binding, $site_key );
				}
				self::back( 'unconfirmed' );
			}
			if ( ! OutboundReadClient::start( $grant, $binding, $site_key, $server_key ) ) {
				self::back( 'unconfirmed' );
			}
			$management_status = self::finish_management( $p['owner_v1'] ?? '' );
			self::back( $management_status );
		} catch ( Throwable $error ) {
			// The next explicitly approved connection may recover the exact
			// existing binding, but no uncertain server request is replayed.
			self::back( 'unconfirmed' );
		}
		self::back( 'unconfirmed' );
	}

	/** Render only the connection status and native owner approval buttons. */
	public static function render(): void {
		if ( ! self::available() ) {
			return;
		}
		$site = OutboundLocalAuthorization::origin();

		list( $site_key, $server_key ) = OutboundReadClient::configured_keys();

		$binding   = OutboundReadClient::saved_binding();
		$scheduled = OutboundReadClient::scheduled_binding( $site_key, $server_key );
		$connected = '' !== $scheduled && false !== wp_next_scheduled( OutboundReadClient::CRON_HOOK );
		$grant     = OutboundLocalAuthorization::current( $site_key, $server_key );
		echo '<section class="wpconnector-card" aria-labelledby="wpconnector-connection-title"><div class="wpconnector-card-heading"><h3 id="wpconnector-connection-title">' . esc_html__( 'ChatGPT-verbinding', 'wordpressconnector' ) . '</h3>';
		echo '<span class="wpconnector-status ' . ( $connected ? 'is-ready' : 'is-pending' ) . '">' . esc_html( $connected ? __( 'Lokaal verbonden', 'wordpressconnector' ) : __( 'Niet verbonden', 'wordpressconnector' ) ) . '</span></div>';
		echo '<p class="description">' . esc_html( $site ) . '</p>';
		self::render_status();
		if ( $connected ) {
			echo '<p>' . esc_html__( 'Automatische verwerking is ingepland. Controleer de verbinding met een leesopdracht in ChatGPT.', 'wordpressconnector' ) . '</p>';
		} elseif ( '' !== $binding ) {
			echo '<p>De koppeling is opgeslagen, maar automatische verwerking is niet bevestigd.</p>';
		} else {
			echo '<p>Deze website is nog niet centraal verbonden.</p>';
		}
		if ( ! $connected && ( '' !== $grant || '' !== $binding || false !== self::pending() || ( class_exists( OutboundManagementAuthorization::class ) && OutboundManagementAuthorization::has_consent() ) ) ) {
			echo '<p>De verbinding is nog niet volledig bevestigd. Probeer opnieuw nadat een eerdere poging is verlopen, of trek de toegang in.</p>';
		}
		$intent = ! $connected && null !== self::$registry ? OutboundManagementAuthorization::connection_selection( self::$registry ) : array();
		if ( $intent ) {
			if ( in_array( 'connector.batch', $intent['actions'], true ) && in_array( 'site.identity.update', $intent['actions'], true ) ) {
				echo '<p>' . esc_html__( 'Bij verbinden geef je voor deze website toestemming om te lezen en te wijzigen via de beschikbare beheeracties. De sitegebonden toestemming geldt maximaal 30 dagen en is intrekbaar. Centrale bevestiging en de vereiste rechten worden per actie gecontroleerd.', 'wordpressconnector' ) . '</p>';
			} else {
				echo '<p>' . esc_html__( 'Bij verbinden geef je voor deze website toestemming voor de beschikbare beheeracties. De sitegebonden toestemming geldt maximaal 30 dagen en is intrekbaar. Centrale bevestiging en de vereiste rechten worden per actie gecontroleerd.', 'wordpressconnector' ) . '</p>';
			}
			echo '<details class="wpconnector-profile-details"><summary>' . esc_html__( 'Bekijk het volledige beheerprofiel', 'wordpressconnector' ) . '</summary><ul class="wpconnector-action-summary">';
			foreach ( $intent['actions'] as $action ) {
				echo '<li><code>' . esc_html( $action ) . '</code></li>';
			}
			echo '</ul></details>';
		} else {
			echo '<p>' . esc_html__( 'Deze verbinding geeft toegang tot de site-identiteit. Aanvullend beheer heeft een eigen autorisatie.', 'wordpressconnector' ) . '</p>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( self::CONNECT );
		echo '<input type="hidden" name="action" value="wpconnector_outbound_connect">';
		if ( ! $connected ) {
			if ( $intent ) {
				wp_nonce_field( 'wpconnector_outbound_owner_v1:' . $intent['fingerprint'], 'wpconnector_outbound_management_nonce', false );
				echo '<button name="wpconnector_outbound_decision" value="connect_management" class="button button-primary">' . esc_html__( 'Verbind met ChatGPT', 'wordpressconnector' ) . '</button> ';
			} else {
				echo '<button name="wpconnector_outbound_decision" value="connect" class="button button-primary">' . esc_html__( 'Verbind met ChatGPT', 'wordpressconnector' ) . '</button> ';
			}
		}

		if ( '' !== $grant || '' !== $binding || false !== self::pending() || ( class_exists( OutboundManagementAuthorization::class ) && OutboundManagementAuthorization::has_consent() ) ) {
			echo '<button name="wpconnector_outbound_decision" value="disconnect" class="button">Verbinding verbreken</button>';
		}
		echo '</form>';
		if ( class_exists( OutboundFileCanary::class ) && OutboundFileCanary::has_consent() ) {
			echo '<p><a href="#wpconnector-advanced">' . esc_html__( 'Er is een afzonderlijke bestandstest geautoriseerd. Bekijk of trek deze in bij Geavanceerd.', 'wordpressconnector' ) . '</a></p>';
		}
		echo '</section>';
	}

	/** Keep rare diagnostic operations on the existing privileged advanced panel. */
	public static function render_diagnostics(): void {
		if ( ! self::available() || ! class_exists( OutboundFileCanary::class ) ) {
			return;
		}
		echo '<details class="wpconnector-disclosure"' . ( OutboundFileCanary::has_consent() ? ' open' : '' ) . '><summary>' . esc_html__( 'Eenmalige bestandstest', 'wordpressconnector' ) . '</summary>';
		self::render_canary();
		echo '</details>';
	}

	/** Explain only known local outcomes; never infer a remote read or write. */
	private static function render_status(): void {
		if ( ! isset( $_GET['_wpnonce'] ) || ! is_string( $_GET['_wpnonce'] ) || ! isset( $_GET['wpconnector_outbound_status'] ) || ! is_string( $_GET['wpconnector_outbound_status'] ) ) {
			return;
		}
		$status = sanitize_key( wp_unslash( $_GET['wpconnector_outbound_status'] ) );
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'wpconnector_outbound_notice:' . $status ) ) {
			return;
		}
		$messages = array(
			'config_enabled'         => __( 'Beheerinstellingen aangezet — klik nogmaals op Verbind met ChatGPT om het beheer te verbinden.', 'wordpressconnector' ),
			'config_manual'          => __( 'De beheerinstellingen konden niet automatisch in wp-config.php worden gezet. Voeg deze drie regels handmatig toe boven de regel met "stop editing": define(\'WPCONNECTOR_PUBLIC_REPOSITORY\', false); define(\'WPCONNECTOR_ALLOW_SENSITIVE\', true); define(\'WPCONNECTOR_ALLOW_SYSTEM_UPDATES\', true);', 'wordpressconnector' ),
			'management_synced'      => __( 'Verbonden. De centrale dienst heeft de schrijfmachtiging voor deze site bevestigd.', 'wordpressconnector' ),
			'management_pending'     => __( 'Alleen lokaal verbonden. Centrale schrijftoestemming is niet bevestigd. Controleer het serverprofiel en verbreek de verbinding voordat je opnieuw verbindt.', 'wordpressconnector' ),
			'management_unavailable' => __( 'Het beheerprofiel is niet gewijzigd. Controleer de verbinding en de actuele rechten.', 'wordpressconnector' ),
			'connected'              => __( 'Controleer de lokale status hieronder en laat ChatGPT een leesopdracht uitvoeren.', 'wordpressconnector' ),
			'disconnected'           => __( 'Controleer hieronder of de lokale verbinding is ingetrokken.', 'wordpressconnector' ),
			'canary_approved'        => __( 'Controleer de afzonderlijke toestemming hieronder. Dit is geen bewijs van een uitgevoerde schrijftest.', 'wordpressconnector' ),
			'canary_revoked'         => __( 'Controleer de status van de afzonderlijke toestemming hieronder.', 'wordpressconnector' ),
			'canary_unavailable'     => __( 'Bestandstest niet beschikbaar. Controleer de lokale verbinding, beheerrechten en afzonderlijke toestemming.', 'wordpressconnector' ),
			'pending'                => __( 'Een eerdere verbindingspoging is nog niet afgerond.', 'wordpressconnector' ),
			'consent_required'       => __( 'Afzonderlijke toestemming is vereist.', 'wordpressconnector' ),
			'unconfirmed'            => __( 'De verbinding is niet bevestigd. Controleer de status voordat je opnieuw verbindt.', 'wordpressconnector' ),
			'unavailable'            => __( 'De verbinding is niet beschikbaar.', 'wordpressconnector' ),
			'read_check_idle'        => __( 'De beveiligde leesverbinding antwoordt. Er was geen leesopdracht beschikbaar.', 'wordpressconnector' ),
			'read_check_submitted'   => __( 'Een leesresultaat is verzonden. Controleer het resultaat in ChatGPT.', 'wordpressconnector' ),
			'read_check_repaired'    => __( 'De leesverbinding antwoordt en de automatische planning is hersteld. Controleer een leesopdracht in ChatGPT.', 'wordpressconnector' ),
			'read_check_unavailable' => __( 'Leescontrole niet beschikbaar. Controleer de bestaande toestemming, HTTPS-verbinding en planning. Er is geen nieuwe toegang aangemaakt.', 'wordpressconnector' ),
			'revocation_pending'     => __( 'Intrekking is nog niet centraal bevestigd.', 'wordpressconnector' ),
		);
		if ( isset( $messages[ $status ] ) ) {
			echo '<div class="notice notice-info inline"><p role="status">' . esc_html( $messages[ $status ] ) . '</p></div>';
		}
	}

	/** Render a separate owner authorization for the exact test target. */
	private static function render_canary(): void {
		$status   = OutboundFileCanary::approval_status();
		$path     = $status['path'];
		$existing = OutboundFileCanary::has_consent();
		$messages = array(
			'admin_required'            => __( 'Een aangemelde WordPress-beheerder met manage_options is vereist.', 'wordpressconnector' ),
			'disabled'                  => __( 'De bestandstest is niet beschikbaar volgens de lokale verbindingsinstellingen of het serverbeleid.', 'wordpressconnector' ),
			'file_edit_disabled'        => __( 'WordPress weigert edit_themes en DISALLOW_FILE_EDIT is actief. De connector omzeilt dit niet.', 'wordpressconnector' ),
			'file_modifications_denied' => __( 'WordPress of het beveiligingsbeleid staat bestandswijzigingen niet toe (DISALLOW_FILE_MODS of file_mod_allowed).', 'wordpressconnector' ),
			'theme_capability_denied'   => __( 'WordPress weigert edit_themes voor deze gebruiker. De connector verruimt geen rechten en schakelt geen beveiligingsplugins uit.', 'wordpressconnector' ),
			'privileged_denied'         => __( 'Het connectorbeleid staat geen geprivilegieerde bestandsacties toe.', 'wordpressconnector' ),
			'writes_denied'             => __( 'Het connectorbeleid staat geen schrijfacties toe.', 'wordpressconnector' ),
			'filesystem_writes_denied'  => __( 'Het connectorbeleid staat geen bestandswijzigingen toe.', 'wordpressconnector' ),
			'connection_required'       => __( 'Er is geen geldige actuele lokale koppeling voor het exacte testbestand.', 'wordpressconnector' ),
			'already_claimed'           => __( 'De test is eerder opgehaald of uitgevoerd. Controleer het bestaande resultaat; start geen tweede test.', 'wordpressconnector' ),
			'consent_inactive'          => __( 'De opgeslagen afzonderlijke toestemming is niet meer geldig. Controleer de bestaande opdracht voordat je deze intrekt.', 'wordpressconnector' ),
			'consent_recorded'          => __( 'De afzonderlijke lokale toestemming is geldig. Uitvoering is pas bewezen door het centrale resultaat.', 'wordpressconnector' ),
			'ready'                     => __( 'Lokale rechten zijn geschikt. Afzonderlijke toestemming en centrale goedkeuring van deze website blijven verplicht.', 'wordpressconnector' ),
		);
		echo '<div class="wpconnector-card"><h3>' . esc_html__( 'Eenmalige bestandstest', 'wordpressconnector' ) . '</h3>';
		echo '<p role="status"><strong>' . esc_html( $messages[ $status['status'] ] ?? __( 'Bestandstest niet beschikbaar.', 'wordpressconnector' ) ) . '</strong></p>';
		echo '<p>Dit is aparte toestemming om deze exacte website als testdoel te gebruiken voor één tijdelijk TXT-bestand. Uitvoering vereist daarnaast dat de centrale dienst deze website afzonderlijk heeft goedgekeurd. De test maakt het bestand aan, leest het terug, wijzigt het, controleert de wijziging, herstelt de originele inhoud en verwijdert alleen dit eigen bestand. Geen bestaande bestanden of code worden aangepast. De toestemming vervalt na 30 minuten. Intrekken stopt nieuwe opdrachten; een al gestarte test mag alleen de afgesproken cyclus afronden. Bij een onzekere uitkomst is handmatige controle nodig.</p>';
		if ( '' === $path && ! $existing ) {
			echo '</div>';
			return;
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'wpconnector_outbound_file_canary' );
		echo '<input type="hidden" name="action" value="wpconnector_outbound_connect">';
		if ( '' !== $path ) {
			echo '<p>Exact testbestand: <code>' . esc_html( $path ) . '</code></p>';
			echo '<input type="hidden" name="wpconnector_canary_path" value="' . esc_attr( $path ) . '">';
			echo '<p><label>Opvolgopdracht-ID (alleen bij een verlopen, nooit uitgevoerde centrale opdracht): <input type="text" name="wpconnector_canary_job" maxlength="32" pattern="[a-f0-9]{32}" autocomplete="off"></label></p>';
			echo '<p>Vul uitsluitend het nieuwe centrale opdracht-ID in. Leeg laten geldt alleen voor de oorspronkelijke test. De toestemming is gebonden aan dit exacte bestand en het opgegeven opvolgopdracht-ID.</p>';
			echo '<button name="wpconnector_outbound_decision" value="canary_approve" class="button">Sta eenmalige bestandstest toe</button>';
		}
		if ( $existing ) {
			echo '<p>De afzonderlijke toestemming is opgeslagen. Dit bewijst nog geen uitgevoerde test.</p>';
			echo '<button name="wpconnector_outbound_decision" value="canary_revoke" class="button">Trek toestemming voor bestandstest in</button>';
		}
		echo '</form></div>';
	}
}
