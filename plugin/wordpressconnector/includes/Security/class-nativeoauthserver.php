<?php
/**
 * Opt-in WordPress-hosted OAuth server for pinned, owner-approved clients.
 *
 * @package WordPressConnector
 */

declare(strict_types=1);

namespace Webactueel\WordPressConnector\Security;

/** Native OAuth authorization server with grant-bound token lifecycle. */
final class NativeOAuthServer {
	private const NAMESPACE        = 'webactueel-wordpress-connector/v1';
	private const CLIENT_ID        = 'https://chatgpt.com/oauth/client.json';
	private const REDIRECT         = 'https://chatgpt.com/connector_platform_oauth_redirect';
	private const CENTRAL_CLIENT   = 'webactueel-central-mcp-staging';
	private const CENTRAL_REDIRECT = 'https://webactueel-central-auth-staging.andrew-baeten.workers.dev/wordpress/callback';

	private const PRODUCTION_CLIENT   = 'webactueel-central-mcp-production-read';
	private const PRODUCTION_REDIRECT = 'https://webactueel-central-auth-staging.andrew-baeten.workers.dev/wordpress/production-callback';
	private const PRODUCTION_MODE     = 'central-production-read';
	private const PRODUCTION_DISABLED = 'central-production-read-disabled';

	private const MANAGED_CLIENT   = 'webactueel-central-mcp-managed-read';
	private const MANAGED_REDIRECT = 'https://webactueel-central-auth-staging.andrew-baeten.workers.dev/wordpress/managed-callback';
	private const MANAGED_MODE     = 'central-managed-read';
	private const MANAGED_DISABLED = 'central-managed-read-disabled';

	private const OPT_ENABLED       = 'wpconnector_native_oauth_enabled';
	private const OPT_REVISION      = 'wpconnector_native_oauth_revision';
	private const OPT_INSTALLATION  = 'wpconnector_native_oauth_installation';
	private const OPT_REDIRECT      = 'wpconnector_native_oauth_registered_redirect';
	private const STORE_PREFIX      = 'wpconnector_native_oauth_';
	private const SCOPE             = 'wpconnector:read';
	private const FILES_SCOPE       = 'wpconnector:files';
	private const DRAFT_TITLE_SCOPE = 'wpconnector:draft-title';
	private const CODE_TTL          = 300;
	private const ACCESS_TTL        = 900;
	private const REFRESH_TTL       = 2592000;

	/** Register. */
	public function register(): void {
		add_action( 'init', array( $this, 'serve_discovery' ), 1 );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'admin_post_wpconnector_oauth_authorize', array( $this, 'authorize' ) );
		add_action( 'admin_post_nopriv_wpconnector_oauth_authorize', array( $this, 'authorize' ) );
		add_action( 'admin_post_wpconnector_native_oauth_mode', array( $this, 'update_mode' ) );
		add_action( 'wpconnector_native_oauth_cleanup', array( $this, 'cleanup' ) );
	}

	/** Is enabled. */
	public static function is_enabled(): bool {
		$approval = get_option( self::OPT_ENABLED, array() );
		$home     = home_url( '/' );
		$mode     = $approval['mode'] ?? '';
		$mcp      = rest_url( self::NAMESPACE . '/mcp' );
		$admin    = admin_url( 'admin-post.php' );
		return is_array( $approval )
			&& ( $approval['site'] ?? '' ) === self::issuer()
			&& is_int( $approval['approved_by'] ?? null )
			&& $approval['approved_by'] > 0
			&& null !== self::installation_id()
			&& ( 'central' !== $mode || self::central_setup_available() )
			&& ( self::PRODUCTION_MODE !== $mode || self::production_setup_available() )
			&& ( self::MANAGED_MODE !== $mode || ( self::managed_setup_available()
				&& ( $approval['environment'] ?? null ) === wp_get_environment_type() ) )
			&& ! defined( 'WPCONNECTOR_OAUTH_ISSUER' )
			&& is_ssl()
			&& 'https' === wp_parse_url( $home, PHP_URL_SCHEME )
			&& 'https' === wp_parse_url( $mcp, PHP_URL_SCHEME )
			&& 'https' === wp_parse_url( $admin, PHP_URL_SCHEME )
			&& wp_parse_url( $home, PHP_URL_HOST ) === wp_parse_url( $mcp, PHP_URL_HOST )
			&& wp_parse_url( $home, PHP_URL_HOST ) === wp_parse_url( $admin, PHP_URL_HOST );
	}

	/** Report any prior owner approval, including when external OAuth is now selected. */
	public static function has_prior_approval(): bool {
		$approval = get_option( self::OPT_ENABLED, array() );
		return is_array( $approval )
			&& is_int( $approval['approved_by'] ?? null )
			&& $approval['approved_by'] > 0;
	}

	/**
	 * File editing over ChatGPT OAuth is never enabled automatically.
	 * It requires both an explicit site-owner server constant and WordPress
	 * identifying this installation as staging. No production fallback.
	 */
	public static function staging_files_enabled(): bool {
		return self::is_enabled()
			&& ! self::central_only_profile()
			&& defined( 'WPCONNECTOR_OAUTH_ALLOW_STAGING_FILES' )
			&& true === constant( 'WPCONNECTOR_OAUTH_ALLOW_STAGING_FILES' )
			&& defined( 'WPCONNECTOR_OAUTH_STAGING_ORIGIN' )
			&& is_string( constant( 'WPCONNECTOR_OAUTH_STAGING_ORIGIN' ) )
			&& hash_equals( self::issuer(), constant( 'WPCONNECTOR_OAUTH_STAGING_ORIGIN' ) )
			&& function_exists( 'wp_get_environment_type' )
			&& 'staging' === wp_get_environment_type();
	}

	/**
	 * Verify the exact set of OAuth scopes before issuing or renewing a grant.
	 *
	 * @param string $scope Requested exact grant scope.
	 * @return bool Whether this scope is currently authorized.
	 */
	private static function scope_allowed( string $scope ): bool {
		return self::SCOPE === $scope
			|| ( self::SCOPE . ' ' . self::FILES_SCOPE === $scope && self::staging_files_enabled() );
	}

	/**
	 * Return the exact, expiring owner-configured staging target. This flag
	 * alone never issues a token. The administrator must consent separately.
	 *
	 * @return array|null Current private target binding.
	 */
	public static function central_draft_title_binding(): ?array {
		if ( ! self::central_client_enabled( self::CENTRAL_CLIENT ) || ! self::central_only_profile()
			|| ! defined( 'WPCONNECTOR_CENTRAL_DRAFT_TITLE_GRANT' ) ) {
			return null;
		}
		$grant = constant( 'WPCONNECTOR_CENTRAL_DRAFT_TITLE_GRANT' );
		$now   = time();
		if ( ! is_array( $grant ) || 3 !== count( $grant )
			|| ! is_int( $grant['post_id'] ?? null ) || $grant['post_id'] <= 0
			|| ! is_string( $grant['epoch'] ?? null ) || 1 !== preg_match( '/\A[a-f0-9]{64}\z/D', $grant['epoch'] )
			|| ! is_int( $grant['expires_at'] ?? null ) || $grant['expires_at'] <= $now
			|| $grant['expires_at'] > $now + self::REFRESH_TTL ) {
			return null;
		}
		return array(
			'post_id'    => $grant['post_id'],
			'epoch'      => $grant['epoch'],
			'expires_at' => $grant['expires_at'],
		);
	}

	/**
	 * Recheck the actual draft and account for every grant use.
	 *
	 * @param int   $user_id Verified WordPress administrator.
	 * @param array $binding Current exact target binding.
	 * @return bool Whether the exact unpublished post is editable.
	 */
	private static function draft_title_target_allowed( int $user_id, array $binding ): bool {
		$id = $binding['post_id'];
		if ( ! user_can( $user_id, 'manage_options' ) || ! user_can( $user_id, 'edit_post', $id ) ) {
			return false;
		}
		$post = get_post( $id );
		return $post instanceof \WP_Post && (int) $post->ID === $id
			&& 'post' === $post->post_type && 'draft' === $post->post_status
			&& '' === (string) $post->post_password;
	}

	/** Issuer. */
	public static function issuer(): string {
		return rtrim( home_url( '/' ), '/' );
	}

	/** Metadata. */
	public static function metadata(): array {
		if ( ! self::is_enabled() ) {
			return array();
		}
		return array(
			'issuer'                                     => self::issuer(),
			'authorization_endpoint'                     => admin_url( 'admin-post.php?action=wpconnector_oauth_authorize' ),
			'token_endpoint'                             => rest_url( self::NAMESPACE . '/oauth/token' ),
			'revocation_endpoint'                        => rest_url( self::NAMESPACE . '/oauth/revoke' ),
			'response_types_supported'                   => array( 'code' ),
			'grant_types_supported'                      => array( 'authorization_code', 'refresh_token' ),
			'code_challenge_methods_supported'           => array( 'S256' ),
			'token_endpoint_auth_methods_supported'      => array( 'none' ),
			'revocation_endpoint_auth_methods_supported' => array( 'none' ),
			'client_id_metadata_document_supported'      => true,
			'authorization_response_iss_parameter_supported' => true,
			'scopes_supported'                           => self::supported_scopes(),
		);
	}

	/** Return the currently configured OAuth scope catalog, not a token grant. */
	private static function supported_scopes(): array {
		$scopes = array( self::SCOPE );
		if ( self::staging_files_enabled() ) {
			$scopes[] = self::FILES_SCOPE;
		}
		if ( null !== self::central_draft_title_binding() ) {
			$scopes[] = self::DRAFT_TITLE_SCOPE;
		}
		return $scopes;
	}

	/** Discovery path. */
	private static function discovery_path(): string {
		// RFC 8414 inserts .well-known between the host and the issuer subpath.
		$issuer_path = wp_parse_url( self::issuer(), PHP_URL_PATH );
		$suffix      = is_string( $issuer_path ) ? rtrim( $issuer_path, '/' ) : '';
		return '/.well-known/oauth-authorization-server' . $suffix;
	}

	/** Return the canonical RFC 8414 discovery URL, including issuer subpaths. */
	public static function discovery_url(): string {
		$parts = wp_parse_url( self::issuer() );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] )
			|| isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return '';
		}
		$port = isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '';
		return $parts['scheme'] . '://' . $parts['host'] . $port . self::discovery_path();
	}

	/** Serve discovery. */
	public function serve_discovery(): void {
		// The web server must route this canonical path into WordPress.
		$uri      = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$path     = wp_parse_url( $uri, PHP_URL_PATH );
		$expected = self::discovery_path();
		if ( ! is_string( $path ) || $path !== $expected ) {
			return;
		}
		if ( 'GET' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) : '' ) ) {
			status_header( 405 );
			header( 'Allow: GET', true );
			exit;
		}
		$metadata = self::metadata();
		if ( empty( $metadata ) || null !== wp_parse_url( $uri, PHP_URL_QUERY ) ) {
			status_header( 404 );
			exit;
		}
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8', true );
		status_header( 200 );
		echo wp_json_encode( $metadata, JSON_UNESCAPED_SLASHES );
		exit;
	}

	/** Register routes. */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/oauth/authorization-server',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'rest_metadata' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/oauth/token',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'token' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/oauth/revoke',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'revoke' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/** Rest metadata. */
	public function rest_metadata() {
		$metadata = self::metadata();
		if ( empty( $metadata ) ) {
			return new \WP_Error( 'wpconnector_native_oauth_disabled', 'OAuth is not enabled.', array( 'status' => 404 ) );
		}
		return new \WP_REST_Response( $metadata, 200 );
	}

	/**
	 * Validate an owner-pre-registered ChatGPT callback with exact URI matching.
	 *
	 * @param string $redirect Absolute callback URL.
	 */
	private static function is_registered_callback( string $redirect ): bool {
		return 1 === preg_match( '#\Ahttps://chatgpt\.com/connector/oauth/[A-Za-z0-9_-]{8,128}\z#D', $redirect );
	}

	/** Read the exact callback approved by the WordPress administrator. */
	public static function registered_redirect(): string {
		$value = get_option( self::OPT_REDIRECT, '' );
		return is_string( $value ) && self::is_registered_callback( $value ) ? $value : '';
	}

	/**
	 * Explicit site-local staging registration for the existing central OAuth
	 * client. A deployed WordPress production site, a copied configuration or
	 * plugin activation alone must never authorize this client.
	 */
	private static function central_setup_available(): bool {
		$origin = self::issuer();
		return defined( 'WPCONNECTOR_CENTRAL_STAGING_ORIGIN' )
			&& ! defined( 'WPCONNECTOR_OAUTH_ISSUER' )
			&& is_ssl()
			&& 'staging' === wp_get_environment_type()
			&& constant( 'WPCONNECTOR_CENTRAL_STAGING_ORIGIN' ) === $origin
			&& OAuthResourceServer::resource() === $origin . '/wp-json/' . self::NAMESPACE . '/mcp'
			&& admin_url( 'admin-post.php' ) === $origin . '/wp-admin/admin-post.php'
			&& 'https' === wp_parse_url( $origin, PHP_URL_SCHEME );
	}

	/**
	 * Uniform, strictly read-only registration. The central operator still
	 * approves the exact origin and independently verifies the real consent.
	 * This does not classify a WordPress installation as staging, enable a
	 * write scope, or override any legacy server-side policy.
	 */
	private static function managed_setup_available(): bool {
		$origin = self::issuer();
		return ! defined( 'WPCONNECTOR_OAUTH_ISSUER' )
			&& ! defined( 'WPCONNECTOR_CENTRAL_STAGING_ORIGIN' )
			&& ! defined( 'WPCONNECTOR_CENTRAL_PRODUCTION_READ_ORIGIN' )
			&& is_ssl() && ! is_multisite()
			&& 1 === preg_match( '#\Ahttps://[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?\z#D', $origin )
			&& OAuthResourceServer::resource() === $origin . '/wp-json/' . self::NAMESPACE . '/mcp'
			&& admin_url( 'admin-post.php' ) === $origin . '/wp-admin/admin-post.php'
			&& in_array( wp_get_environment_type(), array( 'local', 'development', 'staging', 'production' ), true );
	}

	/** The production client requires an independent, exact server-side opt-in. */
	private static function production_setup_available(): bool {
		$origin = self::issuer();
		return defined( 'WPCONNECTOR_CENTRAL_PRODUCTION_READ_ORIGIN' )
			&& ! defined( 'WPCONNECTOR_OAUTH_ISSUER' )
			&& is_ssl() && ! is_multisite()
			&& 'production' === wp_get_environment_type()
			&& constant( 'WPCONNECTOR_CENTRAL_PRODUCTION_READ_ORIGIN' ) === $origin
			&& OAuthResourceServer::resource() === $origin . '/wp-json/' . self::NAMESPACE . '/mcp'
			&& admin_url( 'admin-post.php' ) === $origin . '/wp-admin/admin-post.php'
			&& 'https' === wp_parse_url( $origin, PHP_URL_SCHEME )
			&& 1 === preg_match( '#\Ahttps://[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?\z#D', $origin );
	}

	/**
	 * The two statically registered clients never share a redirect path.
	 *
	 * @param string $client_id Exact OAuth client identifier.
	 */
	private static function central_redirect( string $client_id ): string {
		if ( self::PRODUCTION_CLIENT === $client_id ) {
			return self::PRODUCTION_REDIRECT;
		}
		if ( self::MANAGED_CLIENT === $client_id ) {
			return self::MANAGED_REDIRECT;
		}
		return self::CENTRAL_CLIENT === $client_id ? self::CENTRAL_REDIRECT : '';
	}

	/** The centrally managed installation has exactly one enrollment route. */
	public static function central_only_profile(): bool {
		$approval = get_option( self::OPT_ENABLED, null );
		if ( in_array( $approval, array( 'central-disabled', self::PRODUCTION_DISABLED, self::MANAGED_DISABLED ), true )
			|| ( is_array( $approval ) && in_array( $approval['mode'] ?? '', array( 'central', self::PRODUCTION_MODE, self::MANAGED_MODE ), true ) ) ) {
			return true;
		}
		// An existing native authorization is never overwritten by a new profile.
		if ( null !== $approval && '0' !== $approval ) {
			return false;
		}
		// An exact production opt-in may retain a valid, site-bound GitHub approval.
		// Staging and invalid legacy records keep their existing behavior.
		if ( SitePairing::has_stored_approval() ) {
			return self::production_setup_available() && SitePairing::pairedAdministratorId() > 0;
		}
		return self::central_setup_available() || self::production_setup_available();
	}

	/**
	 * A local, approved native mode is still required for every token operation.
	 *
	 * @param string $client_id Exact OAuth client identifier.
	 */
	private static function central_client_enabled( string $client_id ): bool {
		if ( ! self::is_enabled() ) {
			return false;
		}
		if ( self::MANAGED_CLIENT === $client_id ) {
			$approval = get_option( self::OPT_ENABLED, array() );
			return self::MANAGED_MODE === ( $approval['mode'] ?? '' ) && self::managed_setup_available();
		}
		if ( self::PRODUCTION_CLIENT === $client_id ) {
			$approval = get_option( self::OPT_ENABLED, array() );
			return self::PRODUCTION_MODE === ( $approval['mode'] ?? '' ) && self::production_setup_available();
		}
		return self::CENTRAL_CLIENT === $client_id && self::central_setup_available();
	}

	/**
	 * Allow only the initial consent request before native mode is enabled.
	 * This cannot issue, exchange or refresh a token.
	 *
	 * @param string $client_id Exact client.
	 * @param string $redirect  Exact callback.
	 */
	private static function central_setup_request( string $client_id, string $redirect ): bool {
		if ( self::MANAGED_CLIENT === $client_id ) {
			// No existing native approval can be overwritten. A legacy GitHub
			// pairing is independent and remains visible and revocable.
			return self::MANAGED_REDIRECT === $redirect
				&& self::managed_setup_available()
				&& ! self::has_prior_approval()
				&& in_array( get_option( self::OPT_ENABLED, null ), array( null, '0', self::MANAGED_DISABLED ), true );
		}
		if ( '' === $redirect || self::central_redirect( $client_id ) !== $redirect
			|| ! self::central_only_profile() || self::has_prior_approval() ) {
			return false;
		}
		$approval = get_option( self::OPT_ENABLED, null );
		if ( self::PRODUCTION_CLIENT === $client_id ) {
			return self::production_setup_available()
				&& in_array( $approval, array( null, '0', self::PRODUCTION_DISABLED ), true )
				&& ( ! SitePairing::has_stored_approval() || SitePairing::pairedAdministratorId() > 0 );
		}
		return self::central_setup_available() && in_array( $approval, array( null, '0', 'central-disabled' ), true );
	}

	/**
	 * Queue one setup navigation after a fresh, ordinary administrator activation.
	 * No authorization, credential, outbound HTTP call or native mode is created.
	 *
	 * @param bool $network_wide Whether activation is network-wide.
	 */
	public static function queue_central_activation( bool $network_wide ): void {
		if ( $network_wide || ! self::central_only_profile() || ! self::central_setup_available()
			|| null !== get_option( self::OPT_ENABLED, null ) || ! is_admin() || is_network_admin()
			|| ( defined( 'WP_CLI' ) && WP_CLI ) || ! current_user_can( 'activate_plugins' )
			|| ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$id = get_current_user_id();
		if ( $id > 0 ) {
			set_transient( 'wpconnector_central_start_' . $id, hash( 'sha256', self::issuer() ), 120 );
		}
	}

	/** Consume the per-administrator, short-lived activation navigation. */
	public static function take_central_activation(): string {
		$url = self::central_connection_url();
		$id  = get_current_user_id();
		if ( '' === $url || ! self::central_only_profile() || null !== get_option( self::OPT_ENABLED, null )
			|| $id <= 0 || ! current_user_can( 'activate_plugins' ) ) {
			return '';
		}
		$key = 'wpconnector_central_start_' . $id;
		if ( hash( 'sha256', self::issuer() ) !== get_transient( $key ) || ! delete_transient( $key ) ) {
			return '';
		}
		return $url;
	}

	/**
	 * Offer the fixed central setup link only to a local administrator.
	 * The managed flow independently requires central exact-origin approval.
	 * Activation or navigation alone grants nothing.
	 *
	 * @return string Empty when central enrollment is unavailable.
	 */
	public static function central_connection_url(): string {
		if ( ! current_user_can( 'manage_options' ) ) {
			return '';
		}
		$client_id = self::production_setup_available() ? self::PRODUCTION_CLIENT : self::CENTRAL_CLIENT;
		if ( self::managed_setup_available() && ( self::central_client_enabled( self::MANAGED_CLIENT )
			|| self::central_setup_request( self::MANAGED_CLIENT, self::MANAGED_REDIRECT ) ) ) {
			return 'https://webactueel-central-auth-staging.andrew-baeten.workers.dev/wordpress/managed-connect?origin=' . rawurlencode( self::issuer() );
		}
		if ( ! self::central_client_enabled( $client_id ) && ! self::central_setup_request( $client_id, self::central_redirect( $client_id ) ) ) {
			return '';
		}
		$path = self::PRODUCTION_CLIENT === $client_id ? '/wordpress/production-connect' : '/wordpress/connect';
		return 'https://webactueel-central-auth-staging.andrew-baeten.workers.dev' . $path . '?origin=' . rawurlencode( self::issuer() );
	}

	/**
	 * Resolve only the pre-registered clients; never fetch caller-selected URLs.
	 *
	 * @param string $client_id Exact OAuth client identifier.
	 */
	private static function client_allowed( string $client_id ): bool {
		return ( self::CLIENT_ID === $client_id && ! self::central_only_profile() )
			|| self::central_client_enabled( $client_id );
	}

	/**
	 * The central client remains read-only by default. Its distinct draft
	 * scope requires an exact owner-configured staging target; file scope
	 * never applies to this client.
	 *
	 * @param string $client_id Exact OAuth client identifier.
	 * @param string $scope Canonical requested or granted scope.
	 */
	private static function client_scope_allowed( string $client_id, string $scope ): bool {
		if ( ! self::client_allowed( $client_id ) ) {
			return false;
		}
		if ( self::CENTRAL_CLIENT === $client_id ) {
			return self::SCOPE === $scope
				|| ( self::SCOPE . ' ' . self::DRAFT_TITLE_SCOPE === $scope && null !== self::central_draft_title_binding() );
		}
		return '' !== self::central_redirect( $client_id ) ? self::SCOPE === $scope : self::scope_allowed( $scope );
	}

	/**
	 * Accept only a callback registered for this exact OAuth client.
	 *
	 * @param string $redirect Callback in the OAuth request.
	 * @param string $client_id Exact OAuth client identifier.
	 */
	private static function redirect_valid( string $redirect, string $client_id = self::CLIENT_ID ): bool {
		$central = self::central_redirect( $client_id );
		if ( '' !== $central ) {
			return self::central_client_enabled( $client_id ) && $central === $redirect;
		}
		if ( self::CLIENT_ID !== $client_id || self::central_only_profile() ) {
			return false;
		}
		$registered = self::registered_redirect();
		return self::REDIRECT === $redirect
			|| ( '' !== $registered && hash_equals( $registered, $redirect ) );
	}

	/**
	 * Client valid.
	 *
	 * @param string $client_id client id.
	 * @param string $redirect redirect.
	 */
	private static function client_valid( string $client_id, string $redirect ): bool {
		if ( ! self::redirect_valid( $redirect, $client_id ) ) {
			return false;
		}
		// This public client is statically registered by the site owner, with
		// one fixed callback and mandatory PKCE. It has no dynamic metadata URL.
		if ( '' !== self::central_redirect( $client_id ) ) {
			return true;
		}
		$cached = get_transient( 'wpconnector_native_oauth_cimd_verified' );
		if ( '1' === (string) $cached ) {
			return true;
		}
		$result = wp_safe_remote_get(
			self::CLIENT_ID,
			array(
				'timeout'             => 5,
				'redirection'         => 0,
				'limit_response_size' => 16385,
				'sslverify'           => true,
				'headers'             => array( 'Accept' => 'application/json' ),
			)
		);
		if ( is_wp_error( $result ) || 200 !== (int) wp_remote_retrieve_response_code( $result ) ) {
			return false;
		}
		$body = (string) wp_remote_retrieve_body( $result );
		if ( strlen( $body ) > 16384 ) {
			return false;
		}
		$data = json_decode( $body, true );
		if ( ! is_array( $data ) || ( $data['client_id'] ?? null ) !== self::CLIENT_ID
			|| ! isset( $data['redirect_uris'] ) || ! is_array( $data['redirect_uris'] )
			|| ! in_array( self::REDIRECT, $data['redirect_uris'], true )
			|| ! in_array( 'none', (array) ( $data['token_endpoint_auth_methods_supported'] ?? array() ), true )
			|| ! in_array( 'authorization_code', (array) ( $data['grant_types'] ?? array() ), true ) ) {
			return false;
		}
		set_transient( 'wpconnector_native_oauth_cimd_verified', 1, 300 );
		return true;
	}

	/**
	 * Authorization params.
	 *
	 * @param array $source      Source parameters.
	 * @param bool  $allow_setup Whether this is the initial consent endpoint.
	 */
	private static function authorization_params( array $source, bool $allow_setup = false ): ?array {
		$keys = array( 'client_id', 'redirect_uri', 'response_type', 'state', 'code_challenge', 'code_challenge_method', 'resource', 'scope' );
		$data = array();
		foreach ( $keys as $key ) {
			$value = $source[ $key ] ?? '';
			if ( ! is_string( $value ) || strlen( $value ) > 2048 ) {
				return null;
			}
			$data[ $key ] = wp_unslash( $value );
		}
		$setup = $allow_setup && self::central_setup_request( $data['client_id'], $data['redirect_uri'] );
		if ( ( ! $setup && ! self::redirect_valid( $data['redirect_uri'], $data['client_id'] ) )
			|| 'code' !== $data['response_type'] || 'S256' !== $data['code_challenge_method']
			|| ! preg_match( '/\A[A-Za-z0-9_-]{43}\z/D', $data['code_challenge'] )
			|| ! preg_match( '/\A[A-Za-z0-9._~-]{8,1024}\z/D', $data['state'] )
			|| OAuthResourceServer::resource() !== $data['resource'] ) {
			return null;
		}
		// OAuth scopes are sets, not an ordered phrase. Persist one canonical
		// representation so PKCE consent, refresh and grant binding stay exact.
		if ( '' === $data['scope'] ) {
			$data['scope'] = self::SCOPE;
		} elseif ( self::FILES_SCOPE . ' ' . self::SCOPE === $data['scope'] ) {
			$data['scope'] = self::SCOPE . ' ' . self::FILES_SCOPE;
		} elseif ( self::DRAFT_TITLE_SCOPE . ' ' . self::SCOPE === $data['scope'] ) {
			$data['scope'] = self::SCOPE . ' ' . self::DRAFT_TITLE_SCOPE;
		}
		if ( $setup ? self::SCOPE !== $data['scope'] : ! self::client_scope_allowed( $data['client_id'], $data['scope'] ) ) {
			return null;
		}
		return $data;
	}

	/**
	 * Consent nonce.
	 *
	 * @param array $params params.
	 */
	private static function consent_nonce( array $params ): string {
		// A new target or grant epoch invalidates an old displayed consent.
		if ( self::SCOPE . ' ' . self::DRAFT_TITLE_SCOPE === ( $params['scope'] ?? '' ) ) {
			$params['draft_binding'] = self::central_draft_title_binding();
		}
		return 'wpconnector_native_oauth_consent_' . hash( 'sha256', wp_json_encode( $params ) );
	}

	/**
	 * Send callback.
	 *
	 * @param array $params params.
	 * @param array $values values.
	 */
	private static function send_callback( array $params, array $values ): void {
		$setup_denial = isset( $values['error'] ) && ! isset( $values['code'] )
			&& self::central_setup_request( $params['client_id'], $params['redirect_uri'] );
		if ( ! $setup_denial && ! self::redirect_valid( $params['redirect_uri'], $params['client_id'] ) ) {
			wp_die( 'The OAuth callback is no longer approved.', 'OAuth unavailable', array( 'response' => 403 ) );
		}
		nocache_headers();
		header( 'Referrer-Policy: no-referrer', true );
		$url = add_query_arg(
			array_merge(
				$values,
				array(
					'state' => $params['state'],
					'iss'   => self::issuer(),
				)
			),
			$params['redirect_uri']
		);
		// Allow only the already-pinned OAuth callback host for this redirect.
		$callback_host  = wp_parse_url( $params['redirect_uri'], PHP_URL_HOST );
		$allow_callback = static function ( array $hosts ) use ( $callback_host ): array {
			$hosts[] = $callback_host;
			return $hosts;
		};
		add_filter( 'allowed_redirect_hosts', $allow_callback );
		wp_safe_redirect( $url, 302, 'WordPress Connector OAuth' );
		remove_filter( 'allowed_redirect_hosts', $allow_callback );
		exit;
	}

	/**
	 * Decide the granted scope after explicit consent. Read-only consent must
	 * remain available when a client requested optional staging file access
	 * but the account lacks WordPress file-editor capabilities.
	 *
	 * @param string $requested_scope Canonical OAuth request scope.
	 * @param string $decision        Submitted consent action.
	 * @param bool   $files_permitted Whether WordPress permits file editing.
	 * @param bool   $draft_permitted Whether the exact central draft is editable.
	 * @return string|null Scope to grant, or null to deny.
	 */
	private static function consent_scope( string $requested_scope, string $decision, bool $files_permitted, bool $draft_permitted = false ): ?string {
		$draft_scope = self::SCOPE . ' ' . self::DRAFT_TITLE_SCOPE === $requested_scope;
		if ( ! self::scope_allowed( $requested_scope ) && ! ( $draft_scope && null !== self::central_draft_title_binding() ) ) {
			return null;
		}
		if ( 'approve' === $decision ) {
			return self::SCOPE;
		}
		if ( 'approve_files' === $decision && self::SCOPE . ' ' . self::FILES_SCOPE === $requested_scope
			&& $files_permitted && self::staging_files_enabled() ) {
			return $requested_scope;
		}
		if ( 'approve_draft_title' === $decision && $draft_scope && $draft_permitted ) {
			return $requested_scope;
		}
		return null;
	}

	/** Authorize. */
	public function authorize(): void {
		if ( ! self::is_enabled() && ! self::central_setup_available() && ! self::production_setup_available() && ! self::managed_setup_available() ) {
			wp_die( 'OAuth authorization is disabled.', 'OAuth unavailable', array( 'response' => 404 ) );
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) : '';
		if ( ! in_array( $method, array( 'GET', 'POST' ), true ) ) {
			wp_die( 'Unsupported HTTP method.', 'Method not allowed', array( 'response' => 405 ) );
		}
		// OAuth's initial GET request intentionally has no WordPress nonce.
		// Read HTTP input without bypassing authentication or POST consent checks.
		$source = filter_input_array( 'POST' === $method ? INPUT_POST : INPUT_GET, FILTER_UNSAFE_RAW );
		$params = is_array( $source ) ? self::authorization_params( $source, true ) : null;
		if ( null === $params ) {
			wp_die( 'Invalid authorization request.', 'OAuth request rejected', array( 'response' => 400 ) );
		}
		$setup = self::central_setup_request( $params['client_id'], $params['redirect_uri'] );
		if ( ! $setup && ! self::is_enabled() ) {
			wp_die( 'OAuth authorization is disabled.', 'OAuth unavailable', array( 'response' => 404 ) );
		}
		if ( ! is_user_logged_in() ) {
			if ( 'POST' === $method ) {
				wp_die( 'Please sign in again.', 'OAuth session expired', array( 'response' => 403 ) );
			}
			$back = add_query_arg( array_merge( $params, array( 'action' => 'wpconnector_oauth_authorize' ) ), admin_url( 'admin-post.php' ) );
			wp_safe_redirect( wp_login_url( $back ) );
			exit;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'An administrator account is required.', 'Access denied', array( 'response' => 403 ) );
		}
		if ( ! $setup && ! self::client_valid( $params['client_id'], $params['redirect_uri'] ) ) {
			wp_die( 'Untrusted OAuth client metadata.', 'OAuth request rejected', array( 'response' => 400 ) );
		}
		$files_requested = self::SCOPE . ' ' . self::FILES_SCOPE === $params['scope'];
		$files_permitted = $files_requested && self::staging_files_enabled()
			&& ( current_user_can( 'edit_plugins' ) || current_user_can( 'edit_themes' ) );
		$draft_requested = self::CENTRAL_CLIENT === $params['client_id']
			&& self::SCOPE . ' ' . self::DRAFT_TITLE_SCOPE === $params['scope'];
		$draft_binding   = $draft_requested ? self::central_draft_title_binding() : null;
		$draft_permitted = null !== $draft_binding && self::draft_title_target_allowed( get_current_user_id(), $draft_binding );
		if ( 'POST' === $method ) {
			check_admin_referer( self::consent_nonce( $params ) );
			$decision = isset( $_POST['wpconnector_oauth_decision'] ) && is_string( $_POST['wpconnector_oauth_decision'] )
				? sanitize_text_field( wp_unslash( $_POST['wpconnector_oauth_decision'] ) ) : '';

			$granted_scope = self::consent_scope( $params['scope'], $decision, $files_permitted, $draft_permitted );
			if ( null === $granted_scope ) {
				self::send_callback( $params, array( 'error' => 'access_denied' ) );
			}
			// The single WordPress consent POST also enables the local native
			// mode on first enrollment. No separate settings toggle is needed.
			if ( $setup ) {
				$mode = 'central';
				if ( self::PRODUCTION_CLIENT === $params['client_id'] ) {
					$mode = self::PRODUCTION_MODE;
				} elseif ( self::MANAGED_CLIENT === $params['client_id'] ) {
					$mode = self::MANAGED_MODE;
				}
				self::initialize_mode( $mode );
			}
			if ( ! self::client_scope_allowed( $params['client_id'], $granted_scope ) ) {
				self::send_callback( $params, array( 'error' => 'access_denied' ) );
			}
			$owner = array(
				'user_id'        => get_current_user_id(),
				'client_id'      => $params['client_id'],
				'redirect_uri'   => $params['redirect_uri'],
				'code_challenge' => $params['code_challenge'],
				'resource'       => $params['resource'],
				'scope'          => $granted_scope,
			);
			if ( self::SCOPE . ' ' . self::DRAFT_TITLE_SCOPE === $granted_scope ) {
				if ( ! $draft_permitted || self::central_draft_title_binding() !== $draft_binding ) {
					self::send_callback( $params, array( 'error' => 'access_denied' ) );
				}
				$owner['draft_binding'] = $draft_binding;
			}
			$code = self::issue( 'code', $owner, self::CODE_TTL );
			if ( null === $code ) {
				wp_die( 'Unable to issue authorization code.', 'OAuth unavailable', array( 'response' => 503 ) );
			}
			self::send_callback( $params, array( 'code' => $code ) );
		}
		nocache_headers();
		header( 'Referrer-Policy: no-referrer', true );
		header( 'X-Frame-Options: DENY', true );
		$is_central = self::CENTRAL_CLIENT === $params['client_id'];
		$html       = '<h1>' . ( $is_central ? esc_html__( 'Connect Webactueel Management to this staging site', 'wordpressconnector' ) : esc_html__( 'Connect ChatGPT to this WordPress site', 'wordpressconnector' ) ) . '</h1>';
		if ( self::MANAGED_CLIENT === $params['client_id'] ) {
			$html .= '<p>' . esc_html__( 'Authorize Webactueel to read the identity and connector status of this exact website. No content edits, file edits, updates or access to other websites. The WordPress environment of this site is not changed.', 'wordpressconnector' ) . '</p>';
		} elseif ( self::PRODUCTION_CLIENT === $params['client_id'] ) {
			$html .= '<p>' . esc_html__( 'Allow Webactueel to read the identity and connector status of this live site. This connection cannot edit content or files, install updates, or access another site.', 'wordpressconnector' ) . '</p>';
		} elseif ( $draft_requested && $draft_permitted ) {
			/* translators: %d: exact unpublished post ID. */
			$html .= '<p>' . esc_html( sprintf( __( 'Allow the registered Webactueel staging server to read and change only the title of existing draft post ID %d. No publishing, other posts, files or updates. The grant expires or can be revoked.', 'wordpressconnector' ), $draft_binding['post_id'] ) ) . '</p>';
		} elseif ( $is_central ) {
			$html .= '<p>' . esc_html__( 'Authorize the registered Webactueel staging server to inspect this exact site. This connection cannot edit files or content, install updates or authorize another site.', 'wordpressconnector' ) . '</p>';
		} elseif ( $files_requested && $files_permitted ) {
			$html .= '<p>' . esc_html__( 'Optional staging file editing is available for this administrator. It is limited to existing CSS, TXT and Markdown files and still requires explicit confirmation, SHA-256 checks and rollback.', 'wordpressconnector' ) . '</p>';
		} elseif ( $files_requested ) {
			$html .= '<p>' . esc_html__( 'WordPress does not allow this account to edit plugin or theme files. You can safely connect ChatGPT with read-only access instead. File editing remains blocked.', 'wordpressconnector' ) . '</p>';
		} else {
			$html .= '<p>' . esc_html__( 'Allow the verified ChatGPT client to inspect this site with your current administrator permissions. This connection cannot edit content or install updates.', 'wordpressconnector' ) . '</p>';
		}
		$html .= '<p><strong>' . esc_html( home_url( '/' ) ) . '</strong></p>';
		$html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$html .= '<input type="hidden" name="action" value="wpconnector_oauth_authorize" />';
		foreach ( $params as $name => $value ) {
			$html .= '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" />';
		}
		$html .= wp_nonce_field( self::consent_nonce( $params ), '_wpnonce', true, false );
		$html .= '<p><button type="submit" name="wpconnector_oauth_decision" value="approve">' . esc_html__( 'Allow read-only access', 'wordpressconnector' ) . '</button> ';
		if ( $files_permitted ) {
			$html .= '<button type="submit" name="wpconnector_oauth_decision" value="approve_files">' . esc_html__( 'Allow staging file edits', 'wordpressconnector' ) . '</button> ';
		}
		if ( $draft_permitted ) {
			$html .= '<button type="submit" name="wpconnector_oauth_decision" value="approve_draft_title">' . esc_html__( 'Allow this draft title only', 'wordpressconnector' ) . '</button> ';
		}
		$html .= '<button type="submit" name="wpconnector_oauth_decision" value="deny">' . esc_html__( 'Deny', 'wordpressconnector' ) . '</button></p></form>';
		wp_die(
			wp_kses(
				$html,
				array(
					'h1'     => array(),
					'p'      => array(),
					'strong' => array(),
					'form'   => array(
						'method' => true,
						'action' => true,
					),
					'input'  => array(
						'type'  => true,
						'name'  => true,
						'value' => true,
					),
					'button' => array(
						'type'  => true,
						'name'  => true,
						'value' => true,
					),
				)
			),
			esc_html__( 'WordPress Connector OAuth consent', 'wordpressconnector' ),
			array(
				'response'  => 200,
				'back_link' => false,
			)
		);
	}

	/**
	 * Encode bytes using the unpadded RFC 4648 URL-safe alphabet.
	 *
	 * @param string $bytes Raw bytes to encode.
	 */
	private static function base64_url_encode( string $bytes ): string {
		// RFC 4648 encoding is not encryption. Avoid optional PHP extensions.
		$alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';
		$output   = '';
		$length   = strlen( $bytes );
		for ( $i = 0; $i < $length; $i += 3 ) {
			$a       = ord( $bytes[ $i ] );
			$b       = $i + 1 < $length ? ord( $bytes[ $i + 1 ] ) : 0;
			$c       = $i + 2 < $length ? ord( $bytes[ $i + 2 ] ) : 0;
			$output .= $alphabet[ $a >> 2 ];
			$output .= $alphabet[ ( ( $a & 3 ) << 4 ) | ( $b >> 4 ) ];
			if ( $i + 1 < $length ) {
				$output .= $alphabet[ ( ( $b & 15 ) << 2 ) | ( $c >> 6 ) ];
			}
			if ( $i + 2 < $length ) {
				$output .= $alphabet[ $c & 63 ];
			}
		}
		return $output;
	}

	/**
	 * Get the random installation identifier, never a default reusable generation.
	 * A new value is required after uninstall or re-enabling native OAuth.
	 */
	private static function installation_id(): ?string {
		$value = get_option( self::OPT_INSTALLATION, '' );
		return is_string( $value ) && 1 === preg_match( '/\A[a-f0-9]{64}\z/D', $value ) ? $value : null;
	}

	/** Revision. */
	private static function revision(): int {
		return max( 1, (int) get_option( self::OPT_REVISION, 1 ) );
	}

	/**
	 * Option key.
	 *
	 * @param string $kind kind.
	 * @param string $token token.
	 */
	private static function option_key( string $kind, string $token ): string {
		return self::STORE_PREFIX . $kind . '_' . hash_hmac( 'sha256', home_url( '/' ) . ':' . $token, wp_salt( 'auth' ) );
	}

	/**
	 * Issue.
	 *
	 * @param string $kind kind.
	 * @param array  $data data.
	 * @param int    $ttl ttl.
	 */
	private static function issue( string $kind, array $data, int $ttl ): ?string {
		$installation = self::installation_id();
		$original     = $data['_oauth_installation'] ?? $installation;
		if ( null === $installation || ! is_string( $original ) || ! hash_equals( $installation, $original ) ) {
			return null;
		}
		// Code issuance must not inherit a callback withdrawn during consent.
		if ( 'code' === $kind && ( ! is_string( $data['redirect_uri'] ?? null ) || ! is_string( $data['client_id'] ?? null )
			|| ! self::redirect_valid( $data['redirect_uri'], $data['client_id'] ) ) ) {
			return null;
		}
		// Preserve the initiating grant epoch across concurrent mode changes.
		// Never mint a record for an old authorization under the new epoch.
		$data['_oauth_installation'] = $original;
		for ( $i = 0; $i < 3; ++$i ) {
			try {
				$token = self::base64_url_encode( random_bytes( 32 ) );
			} catch ( \Throwable $error ) {
				return null;
			}
			$key   = self::option_key( $kind, $token );
			$value = array(
				'data'         => $data,
				'installation' => $installation,
				'revision'     => self::revision(),
				'created'      => time(),
				'expires'      => time() + $ttl,
			);
			// Core transients have a real TTL, including external object caches.
			// A collision is negligible with 256 random bits; still refuse overwrites.
			if ( false === get_transient( $key ) && set_transient( $key, $value, $ttl ) ) {
				return $token;
			}
		}
		return null;
	}

	/**
	 * Stored.
	 *
	 * @param string $kind kind.
	 * @param string $token token.
	 * @param bool   $consume consume.
	 */
	private static function stored( string $kind, string $token, bool $consume = false ): ?array {
		if ( 1 !== preg_match( '/\A[A-Za-z0-9_-]{43}\z/D', $token ) ) {
			return null;
		}
		$key    = self::option_key( $kind, $token );
		$record = get_transient( $key );
		if ( ! is_array( $record ) ) {
			return null;
		}
		$installation = self::installation_id();
		if ( null === $installation || ! isset( $record['expires'], $record['revision'], $record['data'], $record['installation'] )
			|| ! is_string( $record['installation'] ) || ! hash_equals( $installation, $record['installation'] )
			|| ! is_int( $record['expires'] ) || $record['expires'] <= time()
			|| self::revision() !== (int) $record['revision'] || ! is_array( $record['data'] ) ) {
			return null;
		}
		// delete_transient returns false for a concurrent losing redeemer.
		// The result must be checked before trusting a single-use credential.
		if ( $consume && ! delete_transient( $key ) ) {
			return null;
		}
		$data                        = $record['data'];
		$data['_oauth_installation'] = $record['installation'];
		return $data;
	}

	/**
	 * Introspect.
	 *
	 * @param string $token token.
	 */
	public static function introspect( string $token ): ?array {
		if ( ! self::is_enabled() ) {
			return null;
		}
		$data = self::stored( 'access', $token );
		if ( null === $data || ! self::account_valid( $data ) || ! self::grant_active( $data ) ) {
			return null;
		}
		$claims = array(
			'active'     => true,
			'iss'        => self::issuer(),
			'sub'        => 'wp:' . (string) $data['user_id'],
			'user_id'    => (int) $data['user_id'],
			'client_id'  => $data['client_id'],
			'aud'        => array( OAuthResourceServer::resource() ),
			'scope'      => $data['scope'],
			'exp'        => $data['expires_at'],
			'iat'        => $data['issued_at'],
			'token_type' => 'Bearer',
		);
		if ( isset( $data['draft_binding'] ) ) {
			$claims['draft_post_id'] = $data['draft_binding']['post_id'];
			$claims['draft_epoch']   = $data['draft_binding']['epoch'];
		}
		return $claims;
	}

	/**
	 * Grant active.
	 *
	 * @param array $owner owner.
	 */
	private static function grant_active( array $owner ): bool {
		$id = $owner['grant_id'] ?? '';
		if ( ! is_string( $id ) || '' === $id ) {
			return false;
		}
		$grant = self::stored( 'grant', $id );
		return is_array( $grant )
			&& ( $grant['user_id'] ?? null ) === ( $owner['user_id'] ?? null )
			&& is_string( $owner['client_id'] ?? null )
			&& ( $grant['client_id'] ?? '' ) === $owner['client_id']
			&& ( $grant['resource'] ?? '' ) === OAuthResourceServer::resource()
			&& ( $grant['scope'] ?? '' ) === ( $owner['scope'] ?? '' )
			&& ( $grant['draft_binding'] ?? null ) === ( $owner['draft_binding'] ?? null )
			&& is_string( $owner['scope'] ?? null )
			&& self::client_scope_allowed( $owner['client_id'], $owner['scope'] );
	}

	/**
	 * Revoke a grant and verify that the persisted grant is no longer active.
	 *
	 * @param array $owner Grant-bound token owner.
	 * @return bool Whether the grant is no longer stored.
	 */
	private static function revoke_grant( array $owner ): bool {
		$id = $owner['grant_id'] ?? '';
		if ( ! is_string( $id ) || '' === $id ) {
			return false;
		}
		// Absence is already revoked. A failed transient deletion must not
		// silently report success while existing access tokens still work.
		if ( null === self::stored( 'grant', $id ) ) {
			return true;
		}
		$removed = self::stored( 'grant', $id, true );
		return null !== $removed && null === self::stored( 'grant', $id );
	}

	/**
	 * Account valid.
	 *
	 * @param array $data data.
	 */
	private static function account_valid( array $data ): bool {
		$id = $data['user_id'] ?? 0;
		return is_int( $id ) && $id > 0
			&& is_string( $data['client_id'] ?? null )
			&& ( $data['resource'] ?? '' ) === OAuthResourceServer::resource()
			&& is_string( $data['scope'] ?? null )
			&& self::client_scope_allowed( $data['client_id'], $data['scope'] )
			&& self::account_scope_valid( $id, $data )
			&& (bool) get_userdata( $id )
			&& user_can( $id, 'manage_options' );
	}

	/**
	 * Enforce the action-specific account and immutable grant binding.
	 *
	 * @param int   $id Verified account ID.
	 * @param array $data Token or authorization code record.
	 * @return bool Whether the scope is still authorized.
	 */
	private static function account_scope_valid( int $id, array $data ): bool {
		if ( self::SCOPE . ' ' . self::DRAFT_TITLE_SCOPE === $data['scope'] ) {
			$binding = self::central_draft_title_binding();
			return self::CENTRAL_CLIENT === $data['client_id'] && null !== $binding
				&& ( $data['draft_binding'] ?? null ) === $binding
				&& self::draft_title_target_allowed( $id, $binding );
		}
		return ! isset( $data['draft_binding'] )
			&& ( self::SCOPE === $data['scope'] || user_can( $id, 'edit_plugins' ) || user_can( $id, 'edit_themes' ) );
	}

	/**
	 * Throttle.
	 *
	 * @param string $operation operation.
	 * @param int    $limit limit.
	 */
	private static function throttle( string $operation, int $limit ): bool {
		$address = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) ) : '';
		$address = is_string( $address ) && filter_var( $address, FILTER_VALIDATE_IP ) ? $address : 'unknown';
		$bucket  = (string) floor( time() / 60 );
		$keys    = array(
			'wpconnector_nat_oauth_' . $operation . '_' . substr( hash( 'sha256', $address ), 0, 20 ) . '_' . $bucket => $limit,
			'wpconnector_nat_oauth_all_' . $operation . '_' . $bucket => 300,
		);
		foreach ( $keys as $key => $max ) {
			$count = get_transient( $key );
			if ( false !== $count && ( ! is_numeric( $count ) || (int) $count >= $max ) ) {
				return false;
			}
			if ( ! set_transient( $key, (int) ( false === $count ? 0 : $count ) + 1, 70 ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Token error.
	 *
	 * @param string $code code.
	 * @param int    $status status.
	 */
	private static function token_error( string $code, int $status = 400 ): \WP_REST_Response {
		$response = new \WP_REST_Response( array( 'error' => $code ), $status );
		$response->header( 'Cache-Control', 'no-store' );
		$response->header( 'Pragma', 'no-cache' );
		return $response;
	}

	/**
	 * Body.
	 *
	 * @param \WP_REST_Request $request request.
	 */
	private static function body( \WP_REST_Request $request ): ?array {
		$ctype = (string) $request->get_header( 'content-type' );
		if ( 0 !== stripos( $ctype, 'application/x-www-form-urlencoded' ) ) {
			return null;
		}
		$data = $request->get_body_params();
		if ( ! is_array( $data ) ) {
			return null;
		}
		foreach ( $data as $key => $value ) {
			if ( ! is_string( $key ) || ! is_string( $value ) || strlen( $value ) > 4096 ) {
				return null;
			}
		}
		return $data;
	}

	/**
	 * Valid client body.
	 *
	 * @param array $body body.
	 */
	private static function valid_client_body( array $body ): bool {
		return is_string( $body['client_id'] ?? null )
			&& self::client_allowed( $body['client_id'] )
			&& ! isset( $body['client_secret'] )
			&& ! isset( $body['client_assertion'] )
			&& ( ! isset( $body['resource'] ) || OAuthResourceServer::resource() === $body['resource'] );
	}

	/**
	 * Token response.
	 *
	 * @param array $owner owner.
	 */
	private static function token_response( array $owner ): \WP_REST_Response {
		if ( ! self::grant_active( $owner ) ) {
			return self::token_error( 'invalid_grant' );
		}
		$now     = time();
		$payload = array(
			'grant_id'            => $owner['grant_id'],
			'user_id'             => $owner['user_id'],
			'client_id'           => $owner['client_id'],
			'resource'            => OAuthResourceServer::resource(),
			'scope'               => $owner['scope'],
			'_oauth_installation' => $owner['_oauth_installation'],
			'issued_at'           => $now,
			'expires_at'          => $now + self::ACCESS_TTL,
		);
		if ( isset( $owner['draft_binding'] ) ) {
			$payload['draft_binding'] = $owner['draft_binding'];
		}
		$access = self::issue( 'access', $payload, self::ACCESS_TTL );
		if ( null === $access ) {
			return self::token_error( 'server_error', 503 );
		}
		$refresh = self::issue( 'refresh', $owner, self::REFRESH_TTL );
		if ( null === $refresh ) {
			// Revoke the issued access token if issuing the pair fails.
			self::stored( 'access', $access, true );
			return self::token_error( 'server_error', 503 );
		}
		$result = new \WP_REST_Response(
			array(
				'access_token'  => $access,
				'token_type'    => 'Bearer',
				'expires_in'    => self::ACCESS_TTL,
				'refresh_token' => $refresh,
				'scope'         => $owner['scope'],
			),
			200
		);
		$result->header( 'Cache-Control', 'no-store' );
		$result->header( 'Pragma', 'no-cache' );
		return $result;
	}

	/**
	 * Token.
	 *
	 * @param \WP_REST_Request $request request.
	 */
	public function token( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! self::is_enabled() ) {
			return self::token_error( 'invalid_request', 404 );
		}
		if ( ! self::throttle( 'token', 30 ) ) {
			return self::token_error( 'temporarily_unavailable', 429 );
		}
		$body = self::body( $request );
		if ( '' !== (string) $request->get_header( 'authorization' )
			|| null === $body || ! self::valid_client_body( $body ) ) {
			return self::token_error( 'invalid_client' );
		}
		$grant = $body['grant_type'] ?? '';
		if ( 'authorization_code' === $grant ) {
			if ( ! isset( $body['resource'] )
				|| ! self::redirect_valid( $body['redirect_uri'] ?? '', $body['client_id'] )
				|| ! isset( $body['code'], $body['code_verifier'] )
				|| ! preg_match( '/\A[A-Za-z0-9._~-]{43,128}\z/D', $body['code_verifier'] ) ) {
				return self::token_error( 'invalid_request' );
			}
			// A different client must not consume even a known authorization code.
			$data = self::stored( 'code', $body['code'] );
			if ( null === $data || ( $data['client_id'] ?? null ) !== $body['client_id'] ) {
				return self::token_error( 'invalid_grant' );
			}
			$data = self::stored( 'code', $body['code'], true );
			if ( null === $data || ( $data['client_id'] ?? null ) !== $body['client_id'] || ! self::account_valid( $data )
				|| ( $data['redirect_uri'] ?? '' ) !== $body['redirect_uri']
				|| ! isset( $data['code_challenge'] )
				|| ! hash_equals(
					$data['code_challenge'],
					self::base64_url_encode( hash( 'sha256', $body['code_verifier'], true ) )
				) ) {
				return self::token_error( 'invalid_grant' );
			}
			$grant_id = self::issue(
				'grant',
				array(
					'user_id'             => $data['user_id'],
					'client_id'           => $data['client_id'],
					'resource'            => OAuthResourceServer::resource(),
					'scope'               => $data['scope'],
					'_oauth_installation' => $data['_oauth_installation'],
					'draft_binding'       => $data['draft_binding'] ?? null,
				),
				self::REFRESH_TTL
			);
			if ( null === $grant_id ) {
				return self::token_error( 'server_error', 503 );
			}
			$data['grant_id'] = $grant_id;
			$response         = self::token_response( $data );
			if ( 200 !== $response->get_status() ) {
				self::revoke_grant( $data );
			}
			return $response;
		}
		if ( 'refresh_token' === $grant ) {
			if ( ! isset( $body['resource'], $body['refresh_token'] ) ) {
				return self::token_error( 'invalid_request' );
			}
			$refresh = $body['refresh_token'];
			$data    = self::stored( 'refresh', $refresh );
			if ( null === $data ) {
				// Preserve spent-token ancestry to revoke the active grant on reuse.
				$spent = self::stored( 'spent', $refresh );
				if ( null !== $spent && ( $spent['client_id'] ?? null ) === $body['client_id'] && ! self::revoke_grant( $spent ) ) {
					return self::token_error( 'server_error', 503 );
				}
				return self::token_error( 'invalid_grant' );
			}
			if ( ( $data['client_id'] ?? null ) !== $body['client_id'] || ! self::account_valid( $data ) || ! self::grant_active( $data ) ) {
				return self::token_error( 'invalid_grant' );
			}
			$now         = time();
			$spent_key   = self::option_key( 'spent', $refresh );
			$spent_value = array(
				'data'         => $data,
				'installation' => $data['_oauth_installation'],
				'revision'     => self::revision(),
				'created'      => $now,
				'expires'      => $now + self::REFRESH_TTL,
			);
			if ( false !== get_transient( $spent_key ) ) {
				if ( ! self::revoke_grant( $data ) ) {
					return self::token_error( 'server_error', 503 );
				}
				return self::token_error( 'invalid_grant' );
			}
			if ( ! set_transient( $spent_key, $spent_value, self::REFRESH_TTL ) ) {
				return self::token_error( 'server_error', 503 );
			}
			if ( null === self::stored( 'refresh', $refresh, true ) ) {
				if ( ! self::revoke_grant( $data ) ) {
					return self::token_error( 'server_error', 503 );
				}
				return self::token_error( 'invalid_grant' );
			}
			return self::token_response( $data );
		}
		return self::token_error( 'unsupported_grant_type' );
	}

	/**
	 * Revoke.
	 *
	 * @param \WP_REST_Request $request request.
	 */
	public function revoke( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! self::is_enabled() ) {
			return self::token_error( 'invalid_request', 404 );
		}
		if ( ! self::throttle( 'revoke', 30 ) ) {
			return self::token_error( 'temporarily_unavailable', 429 );
		}
		$body = self::body( $request );
		if ( '' !== (string) $request->get_header( 'authorization' )
			|| null === $body || ! self::valid_client_body( $body )
			|| ! isset( $body['token'] ) ) {
			return self::token_error( 'invalid_request' );
		}
		// RFC 7009: any known token identifies its entire authorization grant.
		foreach ( array( 'access', 'refresh', 'spent' ) as $kind ) {
			$owner = self::stored( $kind, $body['token'] );
			if ( null !== $owner && ( $owner['client_id'] ?? null ) === $body['client_id'] ) {
				if ( ! self::revoke_grant( $owner ) ) {
					return self::token_error( 'server_error', 503 );
				}
				break;
			}
		}
		$response = new \WP_REST_Response( array(), 200 );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * Establish a fresh local OAuth epoch only after explicit admin consent.
	 *
	 * @param string $mode Exact approved native profile.
	 */
	private static function initialize_mode( string $mode ): void {
		$client_id = self::PRODUCTION_MODE === $mode ? self::PRODUCTION_CLIENT : self::CENTRAL_CLIENT;
		if ( self::MANAGED_MODE === $mode ) {
			$client_id = self::MANAGED_CLIENT;
		}
		if ( ! current_user_can( 'manage_options' )
			|| ! in_array( $mode, array( 'standalone', 'central', self::PRODUCTION_MODE, self::MANAGED_MODE ), true )
			|| ( 'standalone' !== $mode && ! self::central_setup_request( $client_id, self::central_redirect( $client_id ) ) ) ) {
			wp_die( 'Native OAuth setup is not authorized.', 'Forbidden', array( 'response' => 403 ) );
		}
		if ( ! is_ssl() || 'https' !== wp_parse_url( rest_url( self::NAMESPACE . '/mcp' ), PHP_URL_SCHEME )
			|| defined( 'WPCONNECTOR_OAUTH_ISSUER' ) ) {
			wp_die( 'HTTPS and a non-conflicting native OAuth setup are required.', 'OAuth blocked', array( 'response' => 403 ) );
		}
		// Never reuse the previous installation's token generation, even if a
		// persistent Redis/Memcached transient cache survives uninstall.
		try {
			$installation = bin2hex( random_bytes( 32 ) );
		} catch ( \Throwable $error ) {
			wp_die( 'Unable to establish a new OAuth installation identity.', 'OAuth unavailable', array( 'response' => 503 ) );
		}
		if ( ! update_option( self::OPT_INSTALLATION, $installation, false )
			&& get_option( self::OPT_INSTALLATION, '' ) !== $installation ) {
			wp_die( 'Unable to store the OAuth installation identity.', 'OAuth unavailable', array( 'response' => 503 ) );
		}
		// Never retain a prior connection's callback during a new opt-in.
		delete_option( self::OPT_REDIRECT );
		$approval = array(
			'site'        => self::issuer(),
			'approved_by' => get_current_user_id(),
		);
		if ( 'standalone' !== $mode ) {
			$approval['mode'] = $mode;
		}
		if ( self::MANAGED_MODE === $mode ) {
			// A changed runtime environment requires a fresh approval; never
			// spoof wp_get_environment_type() for a centrally managed site.
			$approval['environment'] = wp_get_environment_type();
		}
		update_option( self::OPT_ENABLED, $approval, false );
		if ( ! self::is_enabled() || get_option( self::OPT_ENABLED, null ) !== $approval ) {
			wp_die( 'Unable to persist native OAuth approval.', 'OAuth unavailable', array( 'response' => 503 ) );
		}
		if ( ! wp_next_scheduled( 'wpconnector_native_oauth_cleanup' ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', 'wpconnector_native_oauth_cleanup' );
		}
	}

	/** Update mode. */
	public function update_mode(): void {
		if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) : '' ) || ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Unauthorized OAuth settings operation.', 'Forbidden', array( 'response' => 403 ) );
		}
		check_admin_referer( 'wpconnector_native_oauth_mode' );
		$decision = isset( $_POST['native_oauth_decision'] ) && is_string( $_POST['native_oauth_decision'] )
			? sanitize_text_field( wp_unslash( $_POST['native_oauth_decision'] ) ) : '';
		if ( 'enable' === $decision ) {
			if ( self::central_only_profile() ) {
				wp_die( 'Use the single central connection.', 'OAuth unavailable', array( 'response' => 403 ) );
			}
			self::initialize_mode( 'standalone' );
		} elseif ( 'register_redirect' === $decision ) {
			if ( ! self::is_enabled() || self::central_only_profile() ) {
				wp_die( 'Enable native OAuth before registering a callback.', 'OAuth unavailable', array( 'response' => 403 ) );
			}
			$redirect = isset( $_POST['native_oauth_redirect'] ) && is_string( $_POST['native_oauth_redirect'] )
				? sanitize_text_field( wp_unslash( $_POST['native_oauth_redirect'] ) ) : '';
			if ( ! self::is_registered_callback( $redirect ) ) {
				wp_die( 'Only an exact ChatGPT callback URL is allowed.', 'Invalid callback', array( 'response' => 400 ) );
			}
			if ( self::registered_redirect() !== $redirect ) {
				// Rotate the opaque installation epoch BEFORE saving a new redirect.
				// Concurrent old-grant exchanges retain their original epoch and fail
				// validation even if they finish after the option change.
				try {
					$next_installation = bin2hex( random_bytes( 32 ) );
				} catch ( \Throwable $error ) {
					wp_die( 'Unable to rotate callback generation.', 'OAuth unavailable', array( 'response' => 503 ) );
				}
				if ( ! update_option( self::OPT_INSTALLATION, $next_installation, false )
					&& self::installation_id() !== $next_installation ) {
					wp_die( 'Unable to persist callback generation.', 'OAuth unavailable', array( 'response' => 503 ) );
				}
				if ( ! update_option( self::OPT_REDIRECT, $redirect, false )
					&& self::registered_redirect() !== $redirect ) {
					wp_die( 'Unable to save callback registration.', 'OAuth unavailable', array( 'response' => 503 ) );
				}
				$next_revision = self::revision() + 1;
				if ( ! update_option( self::OPT_REVISION, $next_revision, false )
					&& self::revision() !== $next_revision ) {
					wp_die( 'Unable to persist callback revocation.', 'OAuth unavailable', array( 'response' => 503 ) );
				}
			}
		} elseif ( 'disable' === $decision ) {
			$approval = get_option( self::OPT_ENABLED, null );
			$disabled = self::central_only_profile() ? 'central-disabled' : '0';
			if ( self::MANAGED_DISABLED === $approval || ( is_array( $approval ) && self::MANAGED_MODE === ( $approval['mode'] ?? '' ) ) ) {
				$disabled = self::MANAGED_DISABLED;
			}
			if ( self::PRODUCTION_DISABLED === $approval || ( is_array( $approval ) && self::PRODUCTION_MODE === ( $approval['mode'] ?? '' ) )
				|| ( 'central-disabled' !== $approval && ! self::has_prior_approval() && self::production_setup_available() && self::central_only_profile() ) ) {
				$disabled = self::PRODUCTION_DISABLED;
			}
			update_option( self::OPT_ENABLED, $disabled, false );
			if ( get_option( self::OPT_ENABLED, null ) !== $disabled ) {
				wp_die( 'Unable to revoke native OAuth approval.', 'OAuth unavailable', array( 'response' => 503 ) );
			}
			update_option( self::OPT_REVISION, self::revision() + 1, false );
			delete_option( self::OPT_INSTALLATION );
			delete_option( self::OPT_REDIRECT );
		} else {
			wp_die( 'Unknown OAuth settings operation.', 'Invalid request', array( 'response' => 400 ) );
		}
		wp_safe_redirect( admin_url( 'options-general.php?page=wordpressconnector&native_oauth_saved=1' ) );
		exit;
	}

	/**
	 * Purge expired native token transients using WordPress's own storage API.
	 * Core removes the full expired set (not just the first 100 keys).
	 */
	public function cleanup(): void {
		delete_expired_transients();
	}
}
