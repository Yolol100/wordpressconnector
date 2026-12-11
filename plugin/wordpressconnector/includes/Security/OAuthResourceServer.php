<?php
/**
 * OAuth 2.1 protected-resource authentication for direct MCP clients.
 *
 * The owner-approved native server may issue site-bound OAuth tokens.
 * Otherwise a separately configured external issuer is introspected.
 * Neither mode treats an arbitrary JWT as a WordPress administrator.
 *
 * @package WordPressConnector
 */

declare(strict_types=1);

namespace Webactueel\WordPressConnector\Security;

require_once __DIR__ . '/trait-oauthresourceservermethods.php';

/**
 * Authenticate native site-bound OAuth grants or externally issued bearers
 * through trusted introspection and explicit WordPress account binding.
 */
final class OAuthResourceServer {
	use OAuthResourceServerMethods {
		is_configured as isConfigured;
		self_update_configured as selfUpdateConfigured;
		well_known_url as wellKnownUrl;
		register_routes as registerRoutes;
		serve_well_known as serveWellKnown;
		resource_metadata as resourceMetadata;
		challenge_header as challengeHeader;
		can_self_update as canSelfUpdate;
		is_authenticated as isAuthenticated;
	}

	private const NAMESPACE               = 'webactueel-wordpress-connector/v1';
	private const SCOPE                   = 'wpconnector:read';
	private const UPDATE_SCOPE            = 'wpconnector:update';
	private const FILES_SCOPE             = 'wpconnector:files';
	private const DRAFT_TITLE_SCOPE       = 'wpconnector:draft-title';
	private const MAX_TOKEN_AGE           = 3600;
	private const MAX_INTROSPECTION_BYTES = 16384;
	private const RATE_LIMIT_PER_IP       = 12;
	private const RATE_LIMIT_GLOBAL       = 60;
	/**
	 * Whether the current bearer completed protected-resource authentication.
	 *
	 * @var bool
	 */
	private bool $authenticated = false;
	/**
	 * Whether the current bearer also has plugin-update permission.
	 *
	 * @var bool
	 */
	private bool $update_authorized = false;
	/**
	 * Whether the current bearer has staging file-edit scope.
	 *
	 * @var bool
	 */
	private bool $staging_files_authorized = false;

	/**
	 * Ephemeral native bearer for revalidation immediately before a scoped
	 * draft operation. Never persisted, logged or returned.
	 *
	 * @var string|null
	 */
	private ?string $draft_title_bearer = null;

	/**
	 * Return strictly configured, site-local OAuth settings.
	 *
	 * Secrets belong in wp-config.php or server configuration, never the DB,
	 * JavaScript, GitHub, a URL query or a ChatGPT conversation.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function config(): ?array {
		if ( class_exists( NativeOAuthServer::class ) && NativeOAuthServer::is_enabled() ) {
			return array(
				'native' => true,
				'issuer' => NativeOAuthServer::issuer(),
			);
		}
		$names = array(
			'issuer'        => 'WPCONNECTOR_OAUTH_ISSUER',
			'introspection' => 'WPCONNECTOR_OAUTH_INTROSPECTION_URL',
			'client_id'     => 'WPCONNECTOR_OAUTH_CLIENT_ID',
			'client_secret' => 'WPCONNECTOR_OAUTH_CLIENT_SECRET',
			'subject'       => 'WPCONNECTOR_OAUTH_ACCOUNT_SUBJECT',
			'user_id'       => 'WPCONNECTOR_OAUTH_WORDPRESS_USER_ID',
		);
		$data  = array();
		foreach ( $names as $key => $name ) {
			if ( ! defined( $name ) ) {
				return null;
			}
			$data[ $key ] = constant( $name );
		}
		if ( ! defined( 'WPCONNECTOR_OAUTH_ACCOUNT_LINK_APPROVED' )
			|| true !== constant( 'WPCONNECTOR_OAUTH_ACCOUNT_LINK_APPROVED' ) ) {
			return null;
		}
		foreach ( array( 'issuer', 'introspection', 'client_id', 'client_secret', 'subject' ) as $name ) {
			if ( ! is_string( $data[ $name ] ) || '' === $data[ $name ]
				|| strlen( $data[ $name ] ) > ( 'client_secret' === $name ? 1024 : 512 )
				|| preg_match( '/[\x00-\x20\x7f]/', $data[ $name ] ) ) {
				return null;
			}
		}
		if ( ! is_int( $data['user_id'] ) || $data['user_id'] <= 0 ) {
			return null;
		}
		// The OAuth authorization client is distinct from the introspection
		// credentials. Pin it only for providers exposing RFC 7662 client_id;
		// dynamic client registration must be bound by the issuer's own policy.
		if ( defined( 'WPCONNECTOR_OAUTH_EXPECTED_TOKEN_CLIENT_ID' ) ) {
			$token_client_id = constant( 'WPCONNECTOR_OAUTH_EXPECTED_TOKEN_CLIENT_ID' );
			if ( ! is_string( $token_client_id ) || '' === $token_client_id
				|| strlen( $token_client_id ) > 512
				|| preg_match( '/[\\x00-\\x20\\x7f]/', $token_client_id ) ) {
				return null;
			}
			$data['token_client_id'] = $token_client_id;
		}
		$issuer = wp_parse_url( $data['issuer'] );
		$target = wp_parse_url( $data['introspection'] );
		foreach ( array( $issuer, $target ) as $url ) {
			if ( ! is_array( $url ) || 'https' !== ( $url['scheme'] ?? null )
				|| empty( $url['host'] ) || isset( $url['user'] ) || isset( $url['pass'] )
				|| isset( $url['query'] ) || isset( $url['fragment'] ) ) {
				return null;
			}
		}
		if ( strtolower( $issuer['host'] ) !== strtolower( $target['host'] )
			|| ( $issuer['port'] ?? 443 ) !== ( $target['port'] ?? 443 ) ) {
			return null;
		}
		return $data;
	}

	/** Exact OAuth audience used by this site and its MCP resource. */
	public static function resource(): string {
		return rest_url( self::NAMESPACE . '/mcp' );
	}

	/** RFC 9728 resource metadata; the authorization server lives elsewhere. */
	public static function metadata(): array {
		$config = self::config();
		if ( null === $config ) {
			return array();
		}
		$scopes = array( self::SCOPE );
		if ( self::selfUpdateConfigured() ) {
			$scopes[] = self::UPDATE_SCOPE;
		}
		if ( ! empty( $config['native'] ) && NativeOAuthServer::staging_files_enabled() ) {
			$scopes[] = self::FILES_SCOPE;
		}
		if ( ! empty( $config['native'] ) && null !== NativeOAuthServer::central_draft_title_binding() ) {
			$scopes[] = self::DRAFT_TITLE_SCOPE;
		}
		return array(
			'resource'                 => self::resource(),
			'authorization_servers'    => array( $config['issuer'] ),
			'bearer_methods_supported' => array( 'header' ),
			'scopes_supported'         => $scopes,
		);
	}

	/** Register only the public resource metadata endpoint. */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'registerRoutes' ) );
		add_action( 'init', array( $this, 'serveWellKnown' ), 1 );
	}

	/**
	 * Build a bounded, trusted OAuth challenge for the requested capability.
	 *
	 * @param bool $include_update Advertise a release-update scope.
	 * @param bool $include_files  Advertise a staging file-edit scope.
	 * @return string HTTP header value.
	 */
	private static function build_challenge_header( bool $include_update, bool $include_files ): string {
		$url = self::wellKnownUrl();
		if ( ! is_string( $url ) || 'https' !== wp_parse_url( $url, PHP_URL_SCHEME )
			|| preg_match( '/[\r\n"]/', $url ) ) {
			return '';
		}
		$scopes = self::SCOPE;
		if ( $include_update && self::selfUpdateConfigured() ) {
			$scopes .= ' ' . self::UPDATE_SCOPE;
		}
		if ( $include_files && class_exists( NativeOAuthServer::class ) && NativeOAuthServer::staging_files_enabled() ) {
			$scopes .= ' ' . self::FILES_SCOPE;
		}
		return 'Bearer resource_metadata="' . $url . '", scope="' . $scopes . '"';
	}

	/**
	 * Advertise OAuth only for configured sites, never as a substitute for auth.
	 *
	 * @param string $reason        Optional allowlisted OAuth error reason.
	 * @param bool   $include_files Advertise staging file scope for step-up.
	 */
	public static function challenge( string $reason = '', bool $include_files = false ): void {
		if ( self::isConfigured() && ! headers_sent() ) {
			$header = self::build_challenge_header( false, $include_files );
			if ( '' !== $header ) {
				if ( in_array( $reason, array( 'invalid_token', 'insufficient_scope' ), true ) ) {
					$header .= ', error="' . $reason . '"';
				}
				header( 'WWW-Authenticate: ' . $header, true );
			}
		}
	}

	/**
	 * Return a sanitized refusal and advertise the OAuth resource challenge.
	 *
	 * @param string $code    Internal error code.
	 * @param string $message Sanitized public failure reason.
	 * @param int    $status  HTTP status.
	 */
	private static function deny( string $code, string $message, int $status ): \WP_Error {
		$reason = 401 === $status ? 'invalid_token' : ( 'wpconnector_oauth_scope_denied' === $code ? 'insufficient_scope' : '' );
		self::challenge( $reason );
		return new \WP_Error( $code, $message, array( 'status' => $status ) );
	}

	/**
	 * Bound introspection load by trusted webserver IP and a site-wide cap.
	 * Persistent transients are advisory under concurrency; hosts should
	 * additionally configure an edge/WAF limit for this MCP endpoint.
	 */
	private static function can_introspect(): bool {
		$address = 'unknown';
		if ( isset( $_SERVER['REMOTE_ADDR'] ) && is_string( $_SERVER['REMOTE_ADDR'] ) ) {
			$validated = filter_var( wp_unslash( $_SERVER['REMOTE_ADDR'] ), FILTER_VALIDATE_IP );
			// Never turn malformed raw input into a different valid IP.
			if ( false !== $validated && $_SERVER['REMOTE_ADDR'] === $validated ) {
				$address = $validated;
			}
		}
		$bucket = (string) floor( time() / 60 );
		$limits = array(
			'wpconnector_oauth_ip_' . substr( hash( 'sha256', $address ), 0, 24 ) . '_' . $bucket => self::RATE_LIMIT_PER_IP,
			'wpconnector_oauth_all_' . $bucket => self::RATE_LIMIT_GLOBAL,
		);
		$counts = array();
		foreach ( $limits as $key => $limit ) {
			$value = get_transient( $key );
			if ( false !== $value && ! is_int( $value )
				&& ( ! is_string( $value ) || 1 !== preg_match( '/\A(?:0|[1-9][0-9]{0,2})\z/', $value ) ) ) {
				return false;
			}
			$count = false === $value ? 0 : (int) $value;
			if ( $count >= $limit ) {
				return false;
			}
			$counts[ $key ] = $count + 1;
		}
		foreach ( $counts as $key => $count ) {
			if ( ! set_transient( $key, $count, 70 ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Revalidate the native grant for this exact post and current user.
	 * External issuers, read tokens and other clients cannot enter this lane.
	 *
	 * @param int $post_id Exact requested native post ID.
	 * @return array|null Minimal verified target binding.
	 */
	public function draft_title_claims( int $post_id ): ?array {
		if ( ! $this->authenticated || null === $this->draft_title_bearer || $post_id <= 0 ) {
			return null;
		}
		$claims = NativeOAuthServer::introspect( $this->draft_title_bearer );
		if ( ! is_array( $claims ) || ( $claims['draft_post_id'] ?? null ) !== $post_id
			|| ( $claims['scope'] ?? '' ) !== self::SCOPE . ' ' . self::DRAFT_TITLE_SCOPE
			|| ( $claims['client_id'] ?? '' ) !== 'webactueel-central-mcp-staging'
			|| ( $claims['user_id'] ?? null ) !== get_current_user_id()
			|| ! is_string( $claims['draft_epoch'] ?? null ) ) {
			return null;
		}
		return array(
			'user_id' => $claims['user_id'],
			'post_id' => $post_id,
			'epoch'   => $claims['draft_epoch'],
		);
	}

	/** Authorizes ONLY native-OAuth staging file actions under a separate consented scope. */
	public function can_edit_staging_files(): bool {
		return $this->authenticated && $this->staging_files_authorized;
	}

	/**
	 * Return null when no bearer is supplied, true on valid bearer, WP_Error
	 * otherwise. Invalid bearers never fall back to a logged-in browser session.
	 *
	 * @param \WP_REST_Request $request Incoming MCP request.
	 * @return bool|\WP_Error|null
	 */
	public function authenticate( \WP_REST_Request $request ) {
		$this->authenticated            = false;
		$this->update_authorized        = false;
		$this->staging_files_authorized = false;
		$this->draft_title_bearer       = null;

		$authorization = (string) $request->get_header( 'authorization' );
		if ( '' === $authorization || 0 !== stripos( $authorization, 'bearer' ) ) {
			return null;
		}
		if ( ! is_ssl() ) {
			return self::deny( 'wpconnector_https_required', 'OAuth requires HTTPS.', 403 );
		}
		$config = self::config();
		if ( null === $config || 1 !== preg_match( '/\ABearer +([A-Za-z0-9._~+\/=-]{1,4096})\z/iD', $authorization, $match ) ) {
			return self::deny( 'wpconnector_oauth_invalid_token', 'OAuth access token is invalid.', 401 );
		}
		$access_token = $match[1];
		if ( ! empty( $config['native'] ) ) {
			$claims = NativeOAuthServer::introspect( $access_token );
			unset( $access_token );
			$user_id = is_array( $claims ) ? ( $claims['user_id'] ?? null ) : null;
			if ( ! is_int( $user_id ) || $user_id <= 0
				|| ! is_array( $claims ) || ( $claims['sub'] ?? null ) !== 'wp:' . (string) $user_id ) {
				return self::deny( 'wpconnector_oauth_invalid_token', 'OAuth access token is invalid.', 401 );
			}
			$config['subject'] = 'wp:' . (string) $user_id;
			$config['user_id'] = $user_id;
		} else {
			// Only remote introspection consumes the shared outbound-provider quota.
			// Native opaque-token checks are local and cannot exhaust it.
			if ( ! self::can_introspect() ) {
				unset( $access_token );
				return self::deny( 'wpconnector_oauth_rate_limited', 'OAuth validation is rate limited.', 429 );
			}
			// Remote validation is mandatory: never decode and trust unsigned JWT claims.
			$result = wp_safe_remote_post(
				$config['introspection'],
				array(
					'timeout'             => 5,
					'redirection'         => 0,
					'limit_response_size' => self::MAX_INTROSPECTION_BYTES + 1,
					'sslverify'           => true,
					'headers'             => array(
						'Accept'        => 'application/json',
						'Authorization' => 'Basic ' . base64_encode(
							rawurlencode( $config['client_id'] ) . ':' . rawurlencode( $config['client_secret'] )
						),
					),
					'body'                => array(
						'token'           => $access_token,
						'token_type_hint' => 'access_token',
					),
				)
			);
			unset( $access_token );
			if ( is_wp_error( $result ) || 200 !== (int) wp_remote_retrieve_response_code( $result ) ) {
				return self::deny( 'wpconnector_oauth_provider_unavailable', 'OAuth token validation is unavailable.', 503 );
			}
			$body = (string) wp_remote_retrieve_body( $result );
			if ( strlen( $body ) > self::MAX_INTROSPECTION_BYTES ) {
				return self::deny( 'wpconnector_oauth_invalid_token', 'OAuth access token is invalid.', 401 );
			}
			$claims = json_decode( $body, true );
		}
		$now = time();
		if ( ! is_array( $claims ) || true !== ( $claims['active'] ?? false )
			|| ( $claims['iss'] ?? null ) !== $config['issuer']
			|| ( $claims['sub'] ?? null ) !== $config['subject']
			|| ! isset( $claims['exp'] ) || ! is_int( $claims['exp'] )
			|| $claims['exp'] <= $now || $claims['exp'] > $now + self::MAX_TOKEN_AGE
			|| ( isset( $claims['nbf'] ) && ( ! is_int( $claims['nbf'] ) || $claims['nbf'] > $now + 60 ) )
			|| ( isset( $claims['iat'] ) && ( ! is_int( $claims['iat'] ) || $claims['iat'] > $now + 60 ) )
			|| ( isset( $claims['token_type'] ) && ( ! is_string( $claims['token_type'] )
				|| 0 !== strcasecmp( $claims['token_type'], 'Bearer' ) ) ) ) {
			return self::deny( 'wpconnector_oauth_invalid_token', 'OAuth access token is invalid.', 401 );
		}
		// Optional strict authorization-client binding. Never compare the
		// token's client_id against the *introspection* client credentials.
		// If the provider omits client_id, a configured pin must fail closed.
		if ( isset( $config['token_client_id'] ) ) {
			$token_client_id = $claims['client_id'] ?? null;
			if ( ! is_string( $token_client_id )
				|| ! hash_equals( $config['token_client_id'], $token_client_id ) ) {
				return self::deny( 'wpconnector_oauth_client_denied', 'OAuth token client is not authorized.', 401 );
			}
		}
		$audiences = $claims['aud'] ?? null;
		$audiences = is_string( $audiences ) ? array( $audiences ) : $audiences;
		if ( ! is_array( $audiences ) || 1 !== count( $audiences )
			|| self::resource() !== reset( $audiences ) ) {
			return self::deny( 'wpconnector_oauth_invalid_audience', 'OAuth token audience is invalid.', 401 );
		}
		$scope = $claims['scope'] ?? null;
		if ( ! is_string( $scope ) || ! in_array( self::SCOPE, preg_split( '/ +/', $scope ), true ) ) {
			return self::deny( 'wpconnector_oauth_scope_denied', 'OAuth read scope is required.', 403 );
		}
		$user = get_userdata( $config['user_id'] );
		if ( ! $user || ! user_can( $config['user_id'], 'manage_options' ) ) {
			return self::deny( 'wpconnector_oauth_account_unavailable', 'Linked WordPress account is unavailable.', 403 );
		}
		$this->update_authorized        = self::selfUpdateConfigured()
			&& in_array( self::UPDATE_SCOPE, preg_split( '/ +/', $scope ), true )
			&& user_can( $config['user_id'], 'update_plugins' );
		$this->staging_files_authorized = ! empty( $config['native'] )
			&& NativeOAuthServer::staging_files_enabled()
			&& in_array( self::FILES_SCOPE, preg_split( '/ +/', $scope ), true )
			&& ( user_can( $config['user_id'], 'edit_plugins' ) || user_can( $config['user_id'], 'edit_themes' ) );
		// Keep the token only within this authenticated request. Revalidation
		// checks the current native grant again under the mutation lock.
		if ( ! empty( $config['native'] ) && self::SCOPE . ' ' . self::DRAFT_TITLE_SCOPE === $scope
			&& 'webactueel-central-mcp-staging' === ( $claims['client_id'] ?? null )
			&& is_int( $claims['draft_post_id'] ?? null ) ) {
			$this->draft_title_bearer = $match[1];
		}
		wp_set_current_user( $config['user_id'] );
		$this->authenticated = true;
		return true;
	}
}
