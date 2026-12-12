<?php
/**
 * Isolated WordPress-hosted OAuth security contract, no real users or secrets.
 *
 * @package WordPressConnector
 */
declare(strict_types=1);

$GLOBALS['options'] = array();
$GLOBALS['transients'] = array();
$GLOBALS['transient_expires'] = array();
$GLOBALS['user_allowed'] = true;
$GLOBALS['ssl_ready'] = true;
$GLOBALS['environment'] = 'production';
$GLOBALS['file_edit_allowed'] = false;
$GLOBALS['home_origin'] = 'https://example.invalid';
$GLOBALS['client_response_ok'] = true;
$GLOBALS['http_calls'] = array();
$GLOBALS['methods'] = array();
$GLOBALS['stored_deletions'] = 0;
$GLOBALS['blocked_option_write'] = '';
$GLOBALS['blocked_grant_delete'] = false;

final class WP_Error {
	private string $code;
	private array $data;
	public function __construct( string $code, string $message, array $data = array() ) {
		$this->code = $code;
		$this->data = $data;
	}
	public function get_error_code(): string { return $this->code; }
	public function get_error_data(): array { return $this->data; }
}
final class WP_REST_Server {
	public const READABLE = 'GET';
	public const CREATABLE = 'POST';
}
final class WP_REST_Response {
	private array $data;
	private int $status;
	private array $headers = array();
	public function __construct( array $data, int $status ) { $this->data = $data; $this->status = $status; }
	public function header( string $name, string $value ): void { $this->headers[$name] = $value; }
	public function get_data(): array { return $this->data; }
	public function get_status(): int { return $this->status; }
	public function get_headers(): array { return $this->headers; }
}
final class WP_REST_Request {
	private array $headers;
	private array $body;
	public function __construct( array $headers = array(), array $body = array() ) {
		$this->headers = array_change_key_case( $headers, CASE_LOWER );
		$this->body = $body;
	}
	public function get_header( string $key ): ?string { return isset( $this->headers[strtolower( $key )] ) ? (string) $this->headers[strtolower( $key )] : null; }
	public function get_body_params(): array { return $this->body; }
}
final class FakeWpdb {
	public string $options = 'wp_options';
	public function prepare( string $query, string $param ): string {
		return str_replace( '%s', "'" . str_replace( "'", "''", $param ) . "'", $query );
	}
	public function query( string $sql ): int {
		if ( ! preg_match( "/WHERE option_name = '([^']+)'/", $sql, $match ) ) {
			throw new RuntimeException( 'Unexpected SQL query' );
		}
		$key = $match[1];
		if ( ! array_key_exists( $key, $GLOBALS['options'] ) ) {
			return 0;
		}
		unset( $GLOBALS['options'][$key] );
		++$GLOBALS['stored_deletions'];
		return 1;
	}
	public function esc_like( string $str ): string { return $str; }
	public function get_col( string $query ): array {
		return array_filter( array_keys( $GLOBALS['options'] ), static function ( string $key ): bool {
			return strpos( $key, 'wpconnector_native_oauth_' ) === 0;
		} );
	}
}
$GLOBALS['wpdb'] = new FakeWpdb();

function get_option( string $name, $default = false ) { return $GLOBALS['options'][$name] ?? $default; }
function add_option( string $name, $value, string $deprecated = '', $autoload = false ): bool {
	if ( array_key_exists( $name, $GLOBALS['options'] ) ) { return false; }
	$GLOBALS['options'][$name] = $value;
	return true;
}
function update_option( string $name, $value, $autoload = false ): bool {
	if ( $name === $GLOBALS['blocked_option_write'] ) { return false; }
	$GLOBALS['options'][$name] = $value;
	return true;
}
function delete_option( string $name ): bool { unset( $GLOBALS['options'][$name] ); return true; }
function wp_cache_delete( string $name, string $group ): void {}
function get_transient( string $name ) {
	if ( isset( $GLOBALS['transient_expires'][$name] ) && $GLOBALS['transient_expires'][$name] <= time() ) {
		unset( $GLOBALS['transients'][$name], $GLOBALS['transient_expires'][$name] );
	}
	return $GLOBALS['transients'][$name] ?? false;
}
function set_transient( string $name, $value, int $seconds ): bool {
	$GLOBALS['transients'][$name] = $value;
	$GLOBALS['transient_expires'][$name] = time() + $seconds;
	return true;
}
function delete_transient( string $name ): bool {
	if ( $GLOBALS['blocked_grant_delete'] && 0 === strpos( $name, 'wpconnector_native_oauth_grant_' ) ) { return false; }
	if ( false === get_transient( $name ) ) { return false; }
	unset( $GLOBALS['transients'][$name], $GLOBALS['transient_expires'][$name] );
	++$GLOBALS['stored_deletions'];
	return true;
}
function delete_expired_transients(): void {
	foreach ( array_keys( $GLOBALS['transient_expires'] ) as $name ) {
		get_transient( $name );
	}
}
function wp_parse_url( string $url, int $component = -1 ) {
	return -1 === $component ? parse_url( $url ) : parse_url( $url, $component );
}
function home_url( string $path = '' ): string { return $GLOBALS['home_origin'] . '/' . ltrim( $path, '/' ); }
function rest_url( string $path ): string { return 'https://example.invalid/wp-json/' . ltrim( $path, '/' ); }
function admin_url( string $path ): string { return 'https://example.invalid/wp-admin/' . $path; }
function is_multisite(): bool { return $GLOBALS['multisite'] ?? false; }
function is_ssl(): bool { return $GLOBALS['ssl_ready']; }
function wp_get_environment_type(): string { return $GLOBALS['environment']; }
function wp_salt( string $scheme ): string { return 'synthetic-secret-for-tests-only'; }
function is_wp_error( $result ): bool { return $result instanceof WP_Error; }
function wp_safe_remote_get( string $url, array $args ) {
	$GLOBALS['http_calls'][] = array( 'url' => $url, 'args' => $args );
	if ( ! $GLOBALS['client_response_ok'] ) {
		return new WP_Error( 'unavailable', 'No external metadata' );
	}
	return array(
		'response' => array( 'code' => 200 ),
		'body' => json_encode(
			array(
				'client_id' => 'https://chatgpt.com/oauth/client.json',
				'redirect_uris' => array( 'https://chatgpt.com/connector_platform_oauth_redirect' ),
				'token_endpoint_auth_methods_supported' => array( 'none', 'private_key_jwt' ),
				// ChatGPT's singular preference can be private_key_jwt while its plural supported methods include none.
				'token_endpoint_auth_method' => 'private_key_jwt',
				'grant_types' => array( 'authorization_code', 'refresh_token' ),
			)
		),
	);
}
function wp_safe_remote_post(): void { throw new RuntimeException( 'Native validation must not call remote token introspection' ); }
function wp_remote_retrieve_response_code( array $response ): int { return $response['response']['code']; }
function wp_remote_retrieve_body( array $response ): string { return $response['body']; }
function get_userdata( int $user_id ) { return 123 === $user_id ? (object) array( 'ID' => $user_id ) : false; }
function user_can( int $user_id, string $permission, ...$args ): bool {
	return 123 === $user_id && $GLOBALS['user_allowed']
		&& ( 'manage_options' === $permission || ( 'edit_plugins' === $permission && $GLOBALS['file_edit_allowed'] )
			|| ( 'edit_post' === $permission && ( $args[0] ?? null ) === 41 && ! empty( $GLOBALS['draft_edit_allowed'] ) ) );
}
final class WP_Post {
	public int $ID = 41;
	public string $post_type = 'post';
	public string $post_status = 'draft';
	public string $post_password = '';
}
function get_post( int $id ) {
	return 41 === $id ? ( $GLOBALS['draft_post'] ?? null ) : null;
}
function current_user_can( string $permission ): bool { return 'activate_plugins' === $permission ? $GLOBALS['user_allowed'] : user_can( 123, $permission ); }
function is_admin(): bool { return true; }
function is_network_admin(): bool { return false; }
function wp_next_scheduled( string $hook ): bool { return true; }
function wp_set_current_user( int $id ): void { $GLOBALS['current_user'] = $id; }
function __return_true(): bool { return true; }
function register_rest_route( string $namespace, string $route, array $args ): void {
	$GLOBALS['routes'][$route] = array( $namespace, $args );
}
function add_action( string $name, $callback, int $priority = 10 ): void { $GLOBALS['actions'][$name][] = $callback; }
function wp_unslash( $value ) { return $value; }
function sanitize_text_field( $value ): string { return (string) $value; }
function get_current_user_id(): int { return 123; }
function check_admin_referer( string $action ): void {
	if ( 'wpconnector_native_oauth_mode' !== $action ) { throw new RuntimeException( 'Unexpected OAuth settings nonce action.' ); }
}
function wp_die( string $message, string $title = '', array $args = array() ): void {
	throw new RuntimeException( $message, (int) ( $args['response'] ?? 0 ) );
}
function wp_json_encode( $value, int $flags = 0 ): string { return (string) json_encode( $value, $flags ); }
function wp_safe_redirect( string $target ): void {
	throw new RuntimeException( $target, 302 );
}

require dirname( __DIR__ ) . '/plugin/wordpressconnector/includes/Security/SitePairing.php';
require dirname( __DIR__ ) . '/plugin/wordpressconnector/includes/Security/class-nativeoauthserver.php';
require dirname( __DIR__ ) . '/plugin/wordpressconnector/includes/Security/OAuthResourceServer.php';

use Webactueel\WordPressConnector\Security\NativeOAuthServer;
use Webactueel\WordPressConnector\Security\OAuthResourceServer;

function must( bool $test, string $why ): void {
	if ( ! $test ) { throw new RuntimeException( $why ); }
}
function internal( string $method, array $args = array() ) {
	$r = new ReflectionMethod( NativeOAuthServer::class, $method );
	if ( PHP_VERSION_ID < 80100 ) {
		$r->setAccessible( true ); // Private reflection requires this before PHP 8.1.
	}
	return $r->invokeArgs( null, $args );
}
function token_request( array $data, string $content_type = 'application/x-www-form-urlencoded' ): WP_REST_Request {
	return new WP_REST_Request( array( 'content-type' => $content_type ), $data );
}
function base_token( string $grant, string $token, string $verifier = '' ): array {
	return array(
		'grant_type' => $grant,
		'client_id' => 'https://chatgpt.com/oauth/client.json',
		'redirect_uri' => 'https://chatgpt.com/connector_platform_oauth_redirect',
		'resource' => OAuthResourceServer::resource(),
		'code' => $token,
		'code_verifier' => $verifier,
	);
}

must( ! NativeOAuthServer::is_enabled(), 'Native OAuth is off by default' );
must( ! NativeOAuthServer::has_prior_approval(), 'No prior native approval by default' );
must( array() === NativeOAuthServer::metadata(), 'No authorization metadata before consent toggle' );
must( ! OAuthResourceServer::isConfigured(), 'External mode must remain disabled by default' );
$server = new NativeOAuthServer();
$server->register();
foreach ( $GLOBALS['actions']['rest_api_init'] as $callback ) {
	call_user_func( $callback );
}
must( isset( $GLOBALS['routes']['/oauth/token'], $GLOBALS['routes']['/oauth/revoke'] ), 'OAuth routes registered' );
must( 404 === $server->rest_metadata()->get_error_data()['status'], 'Disabled metadata must be 404' );

update_option( 'wpconnector_native_oauth_enabled', array( 'site' => 'https://example.invalid', 'approved_by' => 123 ) );
must( ! NativeOAuthServer::is_enabled(), 'Approval without a fresh installation identifier cannot activate OAuth' );
update_option( 'wpconnector_native_oauth_installation', str_repeat( 'a', 64 ) );
must( NativeOAuthServer::is_enabled(), 'Owner opt-in and installation generation enable HTTPS-native mode' );
must( NativeOAuthServer::has_prior_approval(), 'Prior approval is tracked for later revocation' );
$GLOBALS['home_origin'] = 'https://cloned-site.example.invalid';
must( ! NativeOAuthServer::is_enabled(), 'Cloned site must not inherit OAuth approval' );
$GLOBALS['home_origin'] = 'https://example.invalid';
$meta = NativeOAuthServer::metadata();
must( $meta['issuer'] === 'https://example.invalid', 'Issuer must be exact canonical origin' );
must( NativeOAuthServer::discovery_url() === 'https://example.invalid/.well-known/oauth-authorization-server', 'Root issuer metadata discovery' );
$GLOBALS['home_origin'] = 'https://example.invalid/blog';
update_option( 'wpconnector_native_oauth_enabled', array( 'site' => NativeOAuthServer::issuer(), 'approved_by' => 123 ) );
must( NativeOAuthServer::discovery_url() === 'https://example.invalid/.well-known/oauth-authorization-server/blog', 'Issuer subpath follows RFC 8414' );
$GLOBALS['home_origin'] = 'https://example.invalid';
update_option( 'wpconnector_native_oauth_enabled', array( 'site' => NativeOAuthServer::issuer(), 'approved_by' => 123 ) );
must( $meta['authorization_response_iss_parameter_supported'] === true, 'Issuer response must be protected' );
must( $meta['client_id_metadata_document_supported'] === true, 'CIMD required' );
must( $meta['code_challenge_methods_supported'] === array( 'S256' ), 'No plain PKCE fallback' );
must( $meta['token_endpoint_auth_methods_supported'] === array( 'none' ), 'No shared client secret required' );
must( $meta['revocation_endpoint_auth_methods_supported'] === array( 'none' ), 'Public client revocation does not require a shared secret' );
must( OAuthResourceServer::metadata()['authorization_servers'] === array( $meta['issuer'] ), 'Resource must advertise the matching issuer' );

$resource = OAuthResourceServer::resource();
// Regression vectors prevent custom Base64URL encoding drift.
foreach ( array( '', 'f', 'fo', 'foo', "\0\xff", random_bytes( 32 ), random_bytes( 64 ) ) as $bytes ) {
	$expected = rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
	must( internal( 'base64_url_encode', array( $bytes ) ) === $expected, 'RFC 4648 URL-safe encoding vector' );
}
$verifier = str_repeat( 'v', 50 );
$challenge = rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' );
$params = array(
	'client_id' => 'https://chatgpt.com/oauth/client.json',
	'redirect_uri' => 'https://chatgpt.com/connector_platform_oauth_redirect',
	'response_type' => 'code',
	'state' => 'opaque-state-0123456789',
	'code_challenge' => $challenge,
	'code_challenge_method' => 'S256',
	'resource' => $resource,
	'scope' => 'wpconnector:read',
);
must( internal( 'authorization_params', array( $params ) ) === $params, 'Valid authorization request accepted' );
$filesParams = $params;
$filesParams['scope'] = 'wpconnector:read wpconnector:files';
must( null === internal( 'authorization_params', array( $filesParams ) ),
    'Staging file grant must not be requested on a production runtime.' );
define( 'WPCONNECTOR_OAUTH_ALLOW_STAGING_FILES', true );
must( null === internal( 'authorization_params', array( $filesParams ) ),
    'A server opt-in alone must never grant file access outside staging.' );
$GLOBALS['environment'] = 'staging';
must( null === internal( 'authorization_params', array( $filesParams ) ),
    'A staging environment without an exact owner-pinned origin still denies file grants.' );
define( 'WPCONNECTOR_OAUTH_STAGING_ORIGIN', 'https://example.invalid' );
must( null !== internal( 'authorization_params', array( $filesParams ) ) && NativeOAuthServer::staging_files_enabled(),
    'Only server opt-in, exact origin and staging environment enable file grants.' );
must( 'wpconnector:read' === internal( 'consent_scope', array( 'wpconnector:read', 'approve', false ) ),
    'Normal read-only consent remains available without file-editor permission.' );
must( 'wpconnector:read' === internal( 'consent_scope', array( $filesParams['scope'], 'approve', false ) ),
    'A staging file request may be safely downscoped to read-only when WordPress blocks file editors.' );
must( 'wpconnector:read' === internal( 'consent_scope', array( $filesParams['scope'], 'approve', true ) ),
    'An editor-capable administrator can still choose a read-only grant.' );
must( null === internal( 'consent_scope', array( $filesParams['scope'], 'approve_files', false ) ),
    'Explicit staging file consent is refused without WordPress file-editor permission.' );
must( $filesParams['scope'] === internal( 'consent_scope', array( $filesParams['scope'], 'approve_files', true ) ),
    'File scope is issued only after distinct consent and WordPress capabilities.' );
must( null === internal( 'consent_scope', array( 'wpconnector:read', 'approve_files', true ) ),
    'An attacker cannot add unrequested file scope using a forged consent decision.' );
must( null === internal( 'consent_scope', array( $filesParams['scope'], 'deny', true ) ),
    'Deny never issues a read or file grant.' );
$GLOBALS['home_origin'] = 'https://other.example.invalid';
must( null === internal( 'authorization_params', array( $filesParams ) ),
    'Cloned or misdirected origin cannot inherit file editing even when marked staging.' );
$GLOBALS['home_origin'] = 'https://example.invalid';
$reversedScopes = $filesParams;
$reversedScopes['scope'] = 'wpconnector:files wpconnector:read';
must( internal( 'authorization_params', array( $reversedScopes ) ) === $filesParams,
    'OAuth scope ordering does not change permission; persist canonical read-then-files order.' );
foreach ( array(
    'wpconnector:files',
    'wpconnector:read wpconnector:read',
    'wpconnector:read wpconnector:files wpconnector:files',
    'wpconnector:read wpconnector:update',
    'wpconnector:read  wpconnector:files',
) as $invalidScope ) {
    $invalidRequest = $filesParams;
    $invalidRequest['scope'] = $invalidScope;
    must( null === internal( 'authorization_params', array( $invalidRequest ) ),
        'Reject duplicate, unknown or malformed staging OAuth scopes.' );
}
must( in_array( 'wpconnector:files', NativeOAuthServer::metadata()['scopes_supported'], true ),
    'Staging metadata advertises a distinct files permission.' );
must( in_array( 'wpconnector:files', OAuthResourceServer::metadata()['scopes_supported'], true ),
    'Protected resource metadata advertises the same files permission.' );
$oauthChallengeBuilder = new ReflectionMethod( OAuthResourceServer::class, 'build_challenge_header' );
if ( PHP_VERSION_ID < 80100 ) {
    $oauthChallengeBuilder->setAccessible( true );
}
$filesChallenge = $oauthChallengeBuilder->invoke( null, false, true );
must( false !== strpos( $filesChallenge, 'scope="wpconnector:read wpconnector:files"' )
    && false !== strpos( $filesChallenge, 'resource_metadata="' ),
    'OAuth 403 step-up advertises the exact read and staging-file scopes.' );

$GLOBALS['environment'] = 'production';
must( null === internal( 'authorization_params', array( $filesParams ) ) && ! NativeOAuthServer::staging_files_enabled(),
    'Changing the runtime to production revokes eligibility immediately.' );

foreach ( array(
	array( 'redirect_uri', 'https://evil.invalid/callback' ),
	array( 'resource', 'https://evil.invalid/mcp' ),
	array( 'code_challenge_method', 'plain' ),
	array( 'scope', 'wpconnector:update' ),
	array( 'response_type', 'token' ),
	array( 'state', 'tiny' ),
	array( 'code_challenge', str_repeat( 'X', 42 ) ),
	array( 'client_id', 'https://evil.invalid/client.json' ),
) as $change ) {
	$bad = $params;
	$bad[$change[0]] = $change[1];
	must( null === internal( 'authorization_params', array( $bad ) ), 'Reject invalid ' . $change[0] );
}
must( ! internal( 'client_valid', array( 'https://evil.invalid/client.json', $params['redirect_uri'] ) ), 'Unknown client denied without fetching' );
must( ! internal( 'client_valid', array( $params['client_id'], 'https://evil.invalid/redirect' ) ), 'Redirect swap denied' );
must( internal( 'client_valid', array( $params['client_id'], $params['redirect_uri'] ) ), 'Verified OpenAI CIMD is accepted' );
must( count( $GLOBALS['http_calls'] ) === 1
	&& $GLOBALS['http_calls'][0]['url'] === $params['client_id']
	&& $GLOBALS['http_calls'][0]['args']['sslverify'] === true
	&& $GLOBALS['http_calls'][0]['args']['redirection'] === 0, 'CIMD fetch must be pinned, HTTPS and no redirects' );

// Pre-registration never enables wildcards or unapproved callback substitutions.
$registered_callback = 'https://chatgpt.com/connector/oauth/SyntheticCallbackId123';
$custom_request = $params;
$custom_request['redirect_uri'] = $registered_callback;
must( null === internal( 'authorization_params', array( $custom_request ) ), 'Unregistered callback is rejected by default' );
foreach ( array(
	'https://chatgpt.com/connector/oauth/small',
	'https://evil.invalid/connector/oauth/SyntheticCallbackId123',
	'https://chatgpt.com/connector/oauth/SyntheticCallbackId123/extra',
	'https://chatgpt.com/connector/oauth/SyntheticCallbackId123?query=1',
	'https://chatgpt.com.evil.invalid/connector/oauth/SyntheticCallbackId123',
) as $bad_callback ) {
	must( ! internal( 'is_registered_callback', array( $bad_callback ) ), 'Malformed and untrusted callback cannot be pre-registered' );
}
must( internal( 'is_registered_callback', array( $registered_callback ) ), 'Exact ChatGPT callback format is accepted for registration' );
update_option( 'wpconnector_native_oauth_registered_redirect', $registered_callback );
must( NativeOAuthServer::registered_redirect() === $registered_callback, 'Stored registration is an exact URL' );
must( internal( 'authorization_params', array( $custom_request ) ) === $custom_request, 'Admin-approved pre-registered callback accepted' );
must( internal( 'client_valid', array( $params['client_id'], $registered_callback ) ), 'CIMD identity verified for the one pre-registered callback' );
must( ! internal( 'client_valid', array( $params['client_id'], 'https://chatgpt.com/connector/oauth/UnregisteredCallbackId' ) ), 'Other ChatGPT callback identities remain forbidden' );
delete_option( 'wpconnector_native_oauth_registered_redirect' );
must( null === internal( 'authorization_params', array( $custom_request ) ), 'Removing registration immediately blocks old callback' );

$owner = array(
	'user_id' => 123,
	'client_id' => $params['client_id'],
	'redirect_uri' => $params['redirect_uri'],
	'code_challenge' => $challenge,
	'resource' => $resource,
	'scope' => 'wpconnector:read',
);

// Emulate an interleaved admin callback change after a code was consumed
// but before grant issuance. The new generation must never adopt old codes.
$original_generation = get_option( 'wpconnector_native_oauth_installation' );
$race_code            = internal( 'issue', array( 'code', $owner, 300 ) );
$race_owner           = internal( 'stored', array( 'code', $race_code, true ) );
must( is_array( $race_owner ) && $race_owner['_oauth_installation'] === $original_generation, 'Consumed code retains original generation' );
update_option( 'wpconnector_native_oauth_installation', str_repeat( 'b', 64 ) );
$race_grant = internal( 'issue', array(
	'grant',
	array(
		'user_id' => 123,
		'client_id' => $params['client_id'],
		'resource' => $resource,
		'scope' => 'wpconnector:read',
		'_oauth_installation' => $race_owner['_oauth_installation'],
	),
	300,
) );
must( null === $race_grant, 'Consumed old callback code cannot mint a grant in new generation' );
must( null === internal( 'issue', array( 'refresh', $race_owner, 300 ) ), 'Old exchange cannot mint refresh after callback rotation' );
update_option( 'wpconnector_native_oauth_installation', $original_generation );
must( is_string( $original_generation ) && strlen( $original_generation ) === 64, 'Original generation restored for later contract tests' );

$code = internal( 'issue', array( 'code', $owner, 300 ) );
must( is_string( $code ) && strlen( $code ) === 43, '256-bit code generated' );
must( ! in_array( $code, array_keys( $GLOBALS['options'] ), true ), 'Bearer secrets never become option names' );
$issued = $server->token( token_request( base_token( 'authorization_code', $code, $verifier ) ) );
must( 200 === $issued->get_status(), 'Code exchange accepted with PKCE S256' );
$pair = $issued->get_data();
must( strlen( $pair['access_token'] ) === 43 && strlen( $pair['refresh_token'] ) === 43, 'Opaque token pair returned' );
must( $pair['expires_in'] === 900 && $pair['scope'] === 'wpconnector:read', 'Least privilege, short expiry' );
must( $issued->get_headers()['Cache-Control'] === 'no-store', 'OAuth response is noncacheable' );
$claims = NativeOAuthServer::introspect( $pair['access_token'] );
must( is_array( $claims ) && $claims['sub'] === 'wp:123' && $claims['aud'] === array( $resource ), 'Native bearer bound to origin and account' );
must( $claims['iss'] === NativeOAuthServer::issuer(), 'Token issuer binding' );

// Emulate a transient backend that refuses grant deletion. Never claim a
// successful RFC 7009 revocation while a known grant remains active.
$failure_code = internal( 'issue', array( 'code', $owner, 300 ) );
$failure_issued = $server->token( token_request( base_token( 'authorization_code', $failure_code, $verifier ) ) );
must( 200 === $failure_issued->get_status(), 'Independent grant issued for failed revocation fixture' );
$failure_pair = $failure_issued->get_data();
$GLOBALS['blocked_grant_delete'] = true;
$failure_revoke = $server->revoke( token_request( array(
	'client_id' => $params['client_id'],
	'token' => $failure_pair['access_token'],
) ) );
must( 503 === $failure_revoke->get_status() && 'server_error' === $failure_revoke->get_data()['error'],
	'Failed grant deletion must return 503, not false successful revocation' );
must( null !== NativeOAuthServer::introspect( $failure_pair['access_token'] ),
	'Transient deletion failure leaves token active and must be observable' );
$GLOBALS['blocked_grant_delete'] = false;
$recovered_revoke = $server->revoke( token_request( array(
	'client_id' => $params['client_id'],
	'token' => $failure_pair['access_token'],
) ) );
must( 200 === $recovered_revoke->get_status() && null === NativeOAuthServer::introspect( $failure_pair['access_token'] ),
	'Subsequent verified grant deletion revokes the token' );

// Authorization codes are bound to the exact administrator-registered redirect.
update_option( 'wpconnector_native_oauth_registered_redirect', $registered_callback );
$custom_owner = $owner;
$custom_owner['redirect_uri'] = $registered_callback;
$custom_code = internal( 'issue', array( 'code', $custom_owner, 300 ) );
$custom_body = base_token( 'authorization_code', $custom_code, $verifier );
$custom_body['redirect_uri'] = $registered_callback;
$custom_pair = $server->token( token_request( $custom_body ) );
must( 200 === $custom_pair->get_status(), 'Authorization code exchange succeeds for exact pre-registered redirect' );
$swapped_code = internal( 'issue', array( 'code', $custom_owner, 300 ) );
$swapped_body = base_token( 'authorization_code', $swapped_code, $verifier );
must( 'invalid_grant' === $server->token( token_request( $swapped_body ) )->get_data()['error'], 'Code cannot be exchanged using another registered redirect' );
delete_option( 'wpconnector_native_oauth_registered_redirect' );
must( null === internal( 'authorization_params', array( $custom_request ) ), 'Removed callback is denied again' );

// Issue an actual reduced-scope token from an optional file request.
$GLOBALS['environment'] = 'staging';
$GLOBALS['file_edit_allowed'] = false;
$downscopedOwner = $owner;
$downscopedOwner['scope'] = internal( 'consent_scope', array( $filesParams['scope'], 'approve', false ) );
$downscopedCode = internal( 'issue', array( 'code', $downscopedOwner, 300 ) );
$downscopedToken = $server->token( token_request( base_token( 'authorization_code', $downscopedCode, $verifier ) ) );
must( 200 === $downscopedToken->get_status() && 'wpconnector:read' === $downscopedToken->get_data()['scope'],
    'OAuth token response reports reduced read-only scope instead of silently granting file rights.' );
$downscopedResource = new OAuthResourceServer();
must( true === $downscopedResource->authenticate( new WP_REST_Request( array( 'authorization' => 'Bearer ' . $downscopedToken->get_data()['access_token'] ) ) )
    && ! $downscopedResource->can_edit_staging_files(),
    'Downscoped bearer can authenticate without file-editor rights but cannot access files.' );
$GLOBALS['environment'] = 'production';

$authenticated = new OAuthResourceServer();
$GLOBALS['environment'] = 'staging';
$GLOBALS['file_edit_allowed'] = true;
$filesOwner = $owner;
$filesOwner['scope'] = 'wpconnector:read wpconnector:files';
$filesCode = internal( 'issue', array( 'code', $filesOwner, 300 ) );
$filesPair = $server->token( token_request( base_token( 'authorization_code', $filesCode, $verifier ) ) );
must( 200 === $filesPair->get_status()
    && 'wpconnector:read wpconnector:files' === $filesPair->get_data()['scope'],
    'Opted-in staging admin can issue separately consented file scope.' );
$fileBearer = $filesPair->get_data()['access_token'];
$filesResource = new OAuthResourceServer();
must( true === $filesResource->authenticate( new WP_REST_Request( array( 'authorization' => 'Bearer ' . $fileBearer ) ) )
    && $filesResource->can_edit_staging_files(), 'File scope enables ONLY separately consented staging file operations.' );
$GLOBALS['environment'] = 'production';
must( null === NativeOAuthServer::introspect( $fileBearer ),
    'Existing staging file token is revoked immediately when runtime changes to production.' );
$GLOBALS['environment'] = 'staging';
$GLOBALS['file_edit_allowed'] = false;
must( null === NativeOAuthServer::introspect( $fileBearer ),
    'Removing WordPress file edit permission revokes the file grant.' );
$GLOBALS['file_edit_allowed'] = true;
$filesReadOnlyResource = new OAuthResourceServer();
must( true === $filesReadOnlyResource->authenticate( new WP_REST_Request( array( 'authorization' => 'Bearer ' . $pair['access_token'] ) ) )
    && ! $filesReadOnlyResource->can_edit_staging_files(),
    'An original read-only token cannot inherit staging file permission.' );
$GLOBALS['environment'] = 'production';
$GLOBALS['file_edit_allowed'] = false;
$result = $authenticated->authenticate( new WP_REST_Request( array( 'authorization' => 'Bearer ' . $pair['access_token'] ) ) );
must( true === $result && $authenticated->isAuthenticated() && $GLOBALS['current_user'] === 123, 'Existing MCP resource server accepts native token' );
must( ! $authenticated->canSelfUpdate(), 'Native token cannot update WordPress' );
// Native local lookups must never consume the shared external-introspection rate quota.
for ( $i = 0; $i < 75; ++$i ) {
	$bad_bearer = ( new OAuthResourceServer() )->authenticate( new WP_REST_Request( array( 'authorization' => 'Bearer ' . str_repeat( 'z', 43 ) ) ) );
	must( $bad_bearer instanceof WP_Error && 'wpconnector_oauth_invalid_token' === $bad_bearer->get_error_code(), 'Native invalid bearer stays a 401, not a shared 429' );
}
$still_authenticated = new OAuthResourceServer();
must( true === $still_authenticated->authenticate( new WP_REST_Request( array( 'authorization' => 'Bearer ' . $pair['access_token'] ) ) ), 'Valid native bearer survives 75 invalid submissions' );

$replay = $server->token( token_request( base_token( 'authorization_code', $code, $verifier ) ) );
must( 400 === $replay->get_status() && $replay->get_data()['error'] === 'invalid_grant', 'Code replay denied' );
$wrong_code = internal( 'issue', array( 'code', $owner, 300 ) );
$wrong = $server->token( token_request( base_token( 'authorization_code', $wrong_code, str_repeat( 'z', 50 ) ) ) );
must( $wrong->get_data()['error'] === 'invalid_grant', 'Wrong PKCE verifier rejected' );
$wrong_again = $server->token( token_request( base_token( 'authorization_code', $wrong_code, $verifier ) ) );
must( $wrong_again->get_data()['error'] === 'invalid_grant', 'Failed PKCE cannot be retried' );
$expired_code = internal( 'issue', array( 'code', $owner, -5 ) );
$expired = $server->token( token_request( base_token( 'authorization_code', $expired_code, $verifier ) ) );
must( $expired->get_data()['error'] === 'invalid_grant', 'Expired authorization code denied' );
$expiring = internal( 'issue', array( 'access', array(
	'user_id' => 123, 'client_id' => $params['client_id'], 'resource' => $resource,
	'scope' => 'wpconnector:read', 'issued_at' => time() - 1000, 'expires_at' => time() - 100,
), -100 ) );
must( null === NativeOAuthServer::introspect( $expiring ), 'Expired access token denied' );

$refresh_request = array(
	'grant_type' => 'refresh_token',
	'client_id' => $params['client_id'],
	'resource' => $resource,
	'refresh_token' => $pair['refresh_token'],
);
$rotated = $server->token( token_request( $refresh_request ) );
must( 200 === $rotated->get_status(), 'Refresh grant accepted' );
$rotated_data = $rotated->get_data();
must( $rotated_data['refresh_token'] !== $pair['refresh_token'], 'Refresh token rotated' );
$reused = $server->token( token_request( $refresh_request ) );
must( $reused->get_data()['error'] === 'invalid_grant', 'Old refresh cannot be replayed' );
must( null === NativeOAuthServer::introspect( $rotated_data['access_token'] ), 'Refresh replay revokes entire active grant, including access token' );
$after_replay = $server->token( token_request( array(
	'grant_type' => 'refresh_token', 'client_id' => $params['client_id'],
	'resource' => $resource, 'refresh_token' => $rotated_data['refresh_token'],
) ) );
must( $after_replay->get_data()['error'] === 'invalid_grant', 'Refresh replay revokes rotated descendant' );
$revoke = $server->revoke( token_request( array(
	'client_id' => $params['client_id'],
	'token' => $rotated_data['access_token'],
	'token_type_hint' => 'access_token',
) ) );
must( 200 === $revoke->get_status(), 'RFC 7009 revocation succeeded' );
must( null === NativeOAuthServer::introspect( $rotated_data['access_token'] ), 'Revoked access token refused' );
$revoke_without_hint = $server->revoke( token_request( array(
	'client_id' => $params['client_id'],
	'token' => $rotated_data['refresh_token'],
) ) );
must( 200 === $revoke_without_hint->get_status(), 'Revocation without hint accepted' );
$reusing_revoked = $server->token( token_request( array(
	'grant_type' => 'refresh_token', 'client_id' => $params['client_id'],
	'resource' => $resource, 'refresh_token' => $rotated_data['refresh_token'],
) ) );
must( $reusing_revoked->get_data()['error'] === 'invalid_grant', 'Revoked refresh token denied' );

$GLOBALS['user_allowed'] = false;
must( null === NativeOAuthServer::introspect( $pair['access_token'] ), 'Role downgrade blocks access immediately' );
$GLOBALS['user_allowed'] = true;
$noresource = base_token( 'authorization_code', 'invalid', $verifier );
$noresource['resource'] = 'https://evil.invalid/mcp';
must( $server->token( token_request( $noresource ) )->get_status() === 400, 'Foreign resource rejected' );
must( $server->token( token_request( array(), 'application/json' ) )->get_status() === 400, 'JSON token request rejected' );
must( $server->token( new WP_REST_Request( array( 'content-type' => 'application/x-www-form-urlencoded', 'authorization' => 'Basic synthetic' ), base_token( 'authorization_code', 'invalid', $verifier ) ) )->get_data()['error'] === 'invalid_client', 'No Basic token endpoint authentication supported' );
must( $server->token( token_request( array( 'client_id' => 'https://evil.invalid/client.json' ) ) )->get_status() === 400, 'Unknown client rejected' );
must( $server->token( token_request( array(
	'grant_type' => 'client_credentials', 'client_id' => $params['client_id'],
) ) )->get_data()['error'] === 'unsupported_grant_type', 'Machine-to-machine grant rejected' );

// Cleanup must remove more than 100 expired token rows in one pass.
for ( $i = 0; $i < 225; ++$i ) {
	set_transient( 'wpconnector_native_oauth_fixture_' . $i, array( 'expired' => true ), -5 );
}
set_transient( 'wpconnector_native_oauth_fixture_live', array( 'live' => true ), 600 );
$server->cleanup();
for ( $i = 0; $i < 225; ++$i ) {
	must( ! isset( $GLOBALS['transients']['wpconnector_native_oauth_fixture_' . $i] ), 'Expired transient fixture removed' );
}
must( false !== get_transient( 'wpconnector_native_oauth_fixture_live' ), 'Valid transient is kept' );

// Simulate uninstall/reinstall with external Redis transients surviving the plugin.
$before_reinstall_code = internal( 'issue', array( 'code', $owner, 300 ) );
$before_reinstall = $server->token( token_request( base_token( 'authorization_code', $before_reinstall_code, $verifier ) ) );
must( 200 === $before_reinstall->get_status(), 'Issue cached grant before simulated reinstall' );
$cached_pair = $before_reinstall->get_data();
$cached_access_key = internal( 'option_key', array( 'access', $cached_pair['access_token'] ) );
$cached_refresh_key = internal( 'option_key', array( 'refresh', $cached_pair['refresh_token'] ) );
must( isset( $GLOBALS['transients'][ $cached_access_key ], $GLOBALS['transients'][ $cached_refresh_key ] ), 'Opaque token entries exist in synthetic persistent cache' );
delete_option( 'wpconnector_native_oauth_installation' );
delete_option( 'wpconnector_native_oauth_revision' );
update_option( 'wpconnector_native_oauth_enabled', '0' );
must( ! NativeOAuthServer::is_enabled(), 'Uninstall disables native OAuth even if external cache survives' );
must( isset( $GLOBALS['transients'][ $cached_access_key ], $GLOBALS['transients'][ $cached_refresh_key ] ), 'Uninstall left external cache token entries in place' );
update_option( 'wpconnector_native_oauth_installation', str_repeat( 'b', 64 ) );
update_option( 'wpconnector_native_oauth_enabled', array( 'site' => NativeOAuthServer::issuer(), 'approved_by' => 123 ) );
must( NativeOAuthServer::is_enabled(), 'Fresh installation generation permits a new opt-in' );
must( null === NativeOAuthServer::introspect( $cached_pair['access_token'] ), 'Old access token is denied after reinstall despite cached entry and reset revision' );
$old_refresh = $server->token( token_request( array(
    'grant_type' => 'refresh_token',
    'client_id' => $params['client_id'],
    'resource' => $resource,
    'refresh_token' => $cached_pair['refresh_token'],
) ) );
must( 400 === $old_refresh->get_status() && 'invalid_grant' === $old_refresh->get_data()['error'], 'Old refresh token cannot be replayed after reinstall' );
must( isset( $GLOBALS['transients'][ $cached_access_key ], $GLOBALS['transients'][ $cached_refresh_key ] ), 'Denial is due to installation identity, not cache removal' );
$new_install_code = internal( 'issue', array( 'code', $owner, 300 ) );
$new_install_pair = $server->token( token_request( base_token( 'authorization_code', $new_install_code, $verifier ) ) );
must( 200 === $new_install_pair->get_status() && is_array( NativeOAuthServer::introspect( $new_install_pair->get_data()['access_token'] ) ), 'New installation issues independent valid tokens' );

update_option( 'wpconnector_native_oauth_revision', 2 );
must( null === NativeOAuthServer::introspect( $pair['access_token'] ), 'Owner revocation generation invalidates tokens' );
update_option( 'wpconnector_native_oauth_enabled', '0' );
must( ! NativeOAuthServer::has_prior_approval(), 'Disabling native OAuth removes prior approval' );
must( ! OAuthResourceServer::isConfigured() && array() === OAuthResourceServer::metadata(), 'Owner disable revokes OAuth discovery' );
must( null === NativeOAuthServer::introspect( $pair['access_token'] ), 'Disabled server refuses all token validation' );
// A failed WordPress option write must never look like successful OAuth setup or revocation.
$saved_options = $GLOBALS['options'];
$saved_method  = $_SERVER['REQUEST_METHOD'] ?? null;
$saved_post    = $_POST;
$_SERVER['REQUEST_METHOD'] = 'POST';
$GLOBALS['ssl_ready'] = true;
$_POST = array( 'native_oauth_decision' => 'enable' );
$GLOBALS['blocked_option_write'] = 'wpconnector_native_oauth_enabled';
try {
	$server->update_mode();
	throw new RuntimeException( 'Failed OAuth enable unexpectedly returned.', 599 );
} catch ( RuntimeException $error ) {
	must( 503 === $error->getCode() && false !== strpos( $error->getMessage(), 'Unable to persist native OAuth approval.' ),
		'Failed native OAuth enable must return a 503 instead of announcing success.' );
}
must( ! NativeOAuthServer::is_enabled(), 'Rejected activation must not enable a new OAuth grant.' );
$GLOBALS['options'] = $saved_options;
$_POST = array( 'native_oauth_decision' => 'disable' );
$GLOBALS['blocked_option_write'] = '';
update_option( 'wpconnector_native_oauth_enabled', array( 'site' => NativeOAuthServer::issuer(), 'approved_by' => 123 ) );
$GLOBALS['blocked_option_write'] = 'wpconnector_native_oauth_enabled';
must( NativeOAuthServer::is_enabled(), 'Existing OAuth grant is active before simulated revocation failure.' );
try {
	$server->update_mode();
	throw new RuntimeException( 'Failed OAuth disable unexpectedly returned.', 599 );
} catch ( RuntimeException $error ) {
	must( 503 === $error->getCode() && false !== strpos( $error->getMessage(), 'Unable to revoke native OAuth approval.' ),
		'Failed native OAuth revocation must return a 503, not a success redirect.' );
}
must( NativeOAuthServer::is_enabled(), 'Mocked failed revocation leaves OAuth active and cannot be reported as success.' );
$GLOBALS['blocked_option_write'] = '';
$GLOBALS['options'] = $saved_options;
$_POST = $saved_post;
if ( null === $saved_method ) {
	unset( $_SERVER['REQUEST_METHOD'] );
} else {
	$_SERVER['REQUEST_METHOD'] = $saved_method;
}

$GLOBALS['ssl_ready'] = false;
update_option( 'wpconnector_native_oauth_enabled', array( 'site' => 'https://example.invalid', 'approved_by' => 123 ) );
must( ! NativeOAuthServer::is_enabled(), 'Plain HTTP never enables OAuth' );
must( NativeOAuthServer::has_prior_approval(), 'Stored approval remains visible for revocation even when native mode is blocked' );
$GLOBALS['ssl_ready'] = true;
// Uniform registration fixture: the Core environment may be the default
// production value on an explicitly approved test installation. Do not
// reclassify that environment or inherit staging-file or draft scopes.
$managed_saved_options = $GLOBALS['options'];
$managed_saved_transients = $GLOBALS['transients'];
$managed_saved_expiry = $GLOBALS['transient_expires'];
$managed_saved_environment = $GLOBALS['environment'];
$GLOBALS['options'] = array();
$GLOBALS['transients'] = array();
$GLOBALS['transient_expires'] = array();
$GLOBALS['environment'] = 'production';
$managed = array_merge( $params, array(
    'client_id' => 'webactueel-central-mcp-managed-read',
    'redirect_uri' => \Webactueel\WordPressConnector\Security\CentralService::staging_issuer() . '/wordpress/managed-callback',
) );
must( ! defined( 'WPCONNECTOR_CENTRAL_STAGING_ORIGIN' ) && ! defined( 'WPCONNECTOR_CENTRAL_PRODUCTION_READ_ORIGIN' ), 'Managed fixture uses neither server origin pin' );
must( ! NativeOAuthServer::is_enabled(), 'Fresh installation does not grant access' );
must( false !== strpos( NativeOAuthServer::central_connection_url(), '/wordpress/managed-connect?origin=https%3A%2F%2Fexample.invalid' ), 'Administrator receives fixed managed connection link with no wp-config settings' );
must( $managed === internal( 'authorization_params', array( $managed, true ) ), 'Managed setup accepts exact public client, callback and PKCE' );
must( null === internal( 'authorization_params', array( $managed ) ), 'Initial enrollment is not a token grant' );
foreach ( array(
    array( 'scope' => 'wpconnector:read wpconnector:files' ),
    array( 'scope' => 'wpconnector:read wpconnector:draft-title' ),
    array( 'redirect_uri' => $managed['redirect_uri'] . '?other=1' ),
    array( 'resource' => 'https://other.invalid/wp-json/webactueel-wordpress-connector/v1/mcp' ),
    array( 'code_challenge_method' => 'plain' ),
) as $invalid ) {
    must( null === internal( 'authorization_params', array( array_merge( $managed, $invalid ), true ) ), 'Managed rejects wider scope, foreign audience, callback or weak PKCE' );
}
$GLOBALS['ssl_ready'] = false;
must( null === internal( 'authorization_params', array( $managed, true ) ), 'Managed refuses HTTP' );
$GLOBALS['ssl_ready'] = true;
$GLOBALS['multisite'] = true;
must( null === internal( 'authorization_params', array( $managed, true ) ), 'Managed refuses unverified multisite configuration' );
$GLOBALS['multisite'] = false;
$GLOBALS['user_allowed'] = false;
must( '' === NativeOAuthServer::central_connection_url(), 'Nonadministrator receives no connection link' );
try {
    internal( 'initialize_mode', array( 'central-managed-read' ) );
    must( false, 'Nonadministrator cannot initialize managed mode' );
} catch ( RuntimeException $error ) {
    must( 403 === $error->getCode(), 'Managed setup rejects nonadministrator' );
}
$GLOBALS['user_allowed'] = true;
$GLOBALS['options']['wpconnector_native_oauth_enabled'] = array( 'site' => 'https://example.invalid', 'approved_by' => 123 );
must( null === internal( 'authorization_params', array( $managed, true ) ), 'Managed cannot replace an existing native approval' );
$GLOBALS['options'] = array();
must( 404 === $server->token( token_request( array() ) )->get_status(), 'No token exchange before consent' );
internal( 'initialize_mode', array( 'central-managed-read' ) ); // Authenticated administrator and nonce-protected consent fixture.
$managed_approval = get_option( 'wpconnector_native_oauth_enabled' );
must( NativeOAuthServer::is_enabled() && NativeOAuthServer::central_only_profile(), 'Managed profile enabled only after explicit consent' );
must( 'central-managed-read' === $managed_approval['mode'] && 'production' === $managed_approval['environment'], 'Actual environment is bound without changing Core configuration' );
must( null === internal( 'authorization_params', array( $params, true ) ), 'Managed approval does not enable standalone OAuth' );
must( ! NativeOAuthServer::staging_files_enabled() && null === NativeOAuthServer::central_draft_title_binding(), 'Managed profile never grants staging write features' );
$managed_owner = array_merge( $owner, array( 'client_id' => $managed['client_id'], 'redirect_uri' => $managed['redirect_uri'], 'scope' => 'wpconnector:read' ) );
$managed_code = internal( 'issue', array( 'code', $managed_owner, 300 ) );
$managed_body = base_token( 'authorization_code', $managed_code, $verifier );
$managed_body['client_id'] = $managed['client_id'];
$managed_body['redirect_uri'] = $managed['redirect_uri'];
$managed_pair = $server->token( token_request( $managed_body ) );
must( 200 === $managed_pair->get_status(), 'Managed fixed client exchanges valid PKCE code' );
$managed_tokens = $managed_pair->get_data();
$managed_claims = NativeOAuthServer::introspect( $managed_tokens['access_token'] );
must( is_array( $managed_claims ) && 'wpconnector:read' === $managed_claims['scope'] && $managed['client_id'] === $managed_claims['client_id'], 'Managed token retains exact client and read scope' );
$managed_resource = new OAuthResourceServer();
must( true === $managed_resource->authenticate( new WP_REST_Request( array( 'authorization' => 'Bearer ' . $managed_tokens['access_token'] ) ) ), 'Managed native bearer authenticates' );
must( ! $managed_resource->canSelfUpdate() && ! $managed_resource->can_edit_staging_files() && null === $managed_resource->draft_title_claims( 1 ), 'No update, file or draft privileges' );
$GLOBALS['home_origin'] = 'https://other.invalid';
must( null === NativeOAuthServer::introspect( $managed_tokens['access_token'] ), 'Copied site cannot inherit managed token' );
$GLOBALS['home_origin'] = 'https://example.invalid';
$GLOBALS['environment'] = 'staging';
must( null === NativeOAuthServer::introspect( $managed_tokens['access_token'] ), 'Changed Core environment invalidates prior approval' );
$GLOBALS['environment'] = 'production';
$GLOBALS['user_allowed'] = false;
must( null === NativeOAuthServer::introspect( $managed_tokens['access_token'] ), 'Administrator downgrade revokes eligibility' );
$GLOBALS['user_allowed'] = true;
must( 200 === $server->revoke( token_request( array( 'client_id' => $managed['client_id'], 'token' => $managed_tokens['refresh_token'] ) ) )->get_status() && null === NativeOAuthServer::introspect( $managed_tokens['access_token'] ), 'Managed native revocation invalidates whole grant' );
$GLOBALS['options'] = $managed_saved_options;
$GLOBALS['transients'] = $managed_saved_transients;
$GLOBALS['transient_expires'] = $managed_saved_expiry;
$GLOBALS['environment'] = $managed_saved_environment;
echo "Uniform managed read-only OAuth contract OK.\n";

// Independent central-client fixture. No real site, credential, callback or
// deployment is used. Reuse the native grant lifecycle, never a second issuer.
$GLOBALS['options'] = array(
    'wpconnector_native_oauth_enabled' => array( 'site' => 'https://example.invalid', 'approved_by' => 123 ),
    'wpconnector_native_oauth_installation' => str_repeat( 'c', 64 ),
);
$GLOBALS['transients'] = array();
$GLOBALS['transient_expires'] = array();
$GLOBALS['environment'] = 'staging';
$GLOBALS['file_edit_allowed'] = true;
$central = $params;
$central['client_id'] = 'webactueel-central-mcp-staging';
$central['redirect_uri'] = \Webactueel\WordPressConnector\Security\CentralService::staging_issuer() . '/wordpress/callback';
must( null === internal( 'authorization_params', array( $central ) ), 'Central client disabled by default even on staging' );
must( '' === NativeOAuthServer::central_connection_url(), 'No setup link before explicit staging pin' );
define( 'WPCONNECTOR_CENTRAL_STAGING_ORIGIN', 'https://example.invalid' );
// Fresh centrally prepared installations use one route and no local grant
// until the nonce-protected WordPress consent step actually approves it.
$legacy_options = $GLOBALS['options'];
$GLOBALS['options'] = array();
must( NativeOAuthServer::central_only_profile(), 'Fresh pinned site selects single central route' );
must( ! NativeOAuthServer::is_enabled(), 'Fresh central profile does not silently authorize tokens' );
must( '' !== NativeOAuthServer::central_connection_url(), 'Fresh pinned site needs no separate OAuth settings toggle' );
NativeOAuthServer::queue_central_activation( true );
must( '' === NativeOAuthServer::take_central_activation(), 'Network activation does not start central pairing' );
$GLOBALS['user_allowed'] = false;
NativeOAuthServer::queue_central_activation( false );
must( '' === NativeOAuthServer::take_central_activation(), 'Non-admin activation cannot start pairing' );
$GLOBALS['user_allowed'] = true;
NativeOAuthServer::queue_central_activation( false );
must( NativeOAuthServer::central_connection_url() === NativeOAuthServer::take_central_activation(), 'Ordinary fresh activation queues exactly the existing central connection' );
must( '' === NativeOAuthServer::take_central_activation(), 'Activation navigation consumed once' );
must( array() === $GLOBALS['options'], 'Activation did not create an approval or token epoch' );
must( null === internal( 'authorization_params', array( $central ) ), 'Token-mode parsing still rejects unapproved central client' );
must( $central === internal( 'authorization_params', array( $central, true ) ), 'Initial consent accepts only the pinned central request' );
must( null === internal( 'authorization_params', array( $params, true ) ), 'Standalone client cannot enroll on a fresh central installation' );
$bad_setup = array_merge( $central, array( 'scope' => 'wpconnector:read wpconnector:files' ) );
must( null === internal( 'authorization_params', array( $bad_setup, true ) ), 'Fresh setup never grants file scope' );
must( 404 === $server->token( token_request( array() ) )->get_status(), 'Token endpoint disabled before central consent' );
$GLOBALS['options']['wpconnector_github_oidc_site_pairing_v1'] = array( 'prior' => true );
must( ! NativeOAuthServer::central_only_profile(), 'A stored legacy connection is not silently hidden or migrated' );
unset( $GLOBALS['options']['wpconnector_github_oidc_site_pairing_v1'] );
internal( 'initialize_mode', array( 'central' ) ); // Simulates the already authenticated and nonce-checked consent POST.
must( NativeOAuthServer::is_enabled(), 'Explicit central consent establishes the existing native OAuth epoch' );
must( 'central' === get_option( 'wpconnector_native_oauth_enabled' )['mode'], 'Central profile is recorded locally' );
must( ! NativeOAuthServer::staging_files_enabled(), 'Central-only native mode exposes no standalone file scope' );
must( null === internal( 'authorization_params', array( $params, true ) ), 'No alternate ChatGPT OAuth enrollment after central consent' );
must( $central === internal( 'authorization_params', array( $central ) ), 'Existing token lifecycle accepts central client after consent' );
$GLOBALS['environment'] = 'production';
must( NativeOAuthServer::central_only_profile() && ! NativeOAuthServer::is_enabled() && '' === NativeOAuthServer::central_connection_url(), 'A moved central profile fails closed rather than falling back to legacy setup' );
$GLOBALS['environment'] = 'staging';
$GLOBALS['options'] = $legacy_options;
must( ! NativeOAuthServer::central_only_profile(), 'Existing standalone grants retain their prior profile' );
must( internal( 'authorization_params', array( $central ) ) === $central, 'Owner-pinned staging client accepted' );
must( ( \Webactueel\WordPressConnector\Security\CentralService::staging_issuer() . '/wordpress/connect?origin=https%3A%2F%2Fexample.invalid' ) === NativeOAuthServer::central_connection_url(),
    'Administrator sees only the fixed existing central enrollment link' );
$GLOBALS['user_allowed'] = false;
must( '' === NativeOAuthServer::central_connection_url(), 'Non-administrator does not receive central setup link' );
$GLOBALS['user_allowed'] = true;
$http_before = count( $GLOBALS['http_calls'] );
must( internal( 'client_valid', array( $central['client_id'], $central['redirect_uri'] ) ), 'Exact central public client statically registered' );
must( count( $GLOBALS['http_calls'] ) === $http_before, 'Central client does not fetch arbitrary client metadata' );
foreach ( array(
    array( 'redirect_uri', $params['redirect_uri'] ),
    array( 'redirect_uri', $central['redirect_uri'] . '?extra=1' ),
    array( 'client_id', $params['client_id'] ),
    array( 'scope', 'wpconnector:read wpconnector:files' ),
    array( 'scope', 'wpconnector:update' ),
    array( 'code_challenge_method', 'plain' ),
    array( 'resource', 'https://other.example.invalid/wp-json/webactueel-wordpress-connector/v1/mcp' ),
) as $change ) {
    $bad = $central;
    $bad[ $change[0] ] = $change[1];
    must( null === internal( 'authorization_params', array( $bad ) ), 'Central client rejects ' . $change[0] );
}
$GLOBALS['home_origin'] = 'https://other.example.invalid';
must( null === internal( 'authorization_params', array( $central ) ), 'Copied origin cannot inherit central registration' );
$GLOBALS['home_origin'] = 'https://example.invalid';
$GLOBALS['environment'] = 'production';
must( null === internal( 'authorization_params', array( $central ) ), 'Production cannot authorize central staging client' );
must( '' === NativeOAuthServer::central_connection_url(), 'Production does not expose staging setup link' );
$GLOBALS['environment'] = 'staging';
$central_owner = array_merge( $owner, array( 'client_id' => $central['client_id'], 'redirect_uri' => $central['redirect_uri'] ) );
$central_code = internal( 'issue', array( 'code', $central_owner, 300 ) );
must( is_string( $central_code ), 'Central authorization code can be issued after the existing admin consent path' );
$central_body = base_token( 'authorization_code', $central_code, $verifier );
$central_body['client_id'] = $central['client_id'];
$central_body['redirect_uri'] = $central['redirect_uri'];
must( 'invalid_grant' === $server->token( token_request( base_token( 'authorization_code', $central_code, $verifier ) ) )->get_data()['error'],
    'Another OAuth client cannot consume a known central authorization code' );
$central_result = $server->token( token_request( $central_body ) );
must( 200 === $central_result->get_status(), 'Central client exchanges exact code using PKCE' );
$central_pair = $central_result->get_data();
$central_claims = NativeOAuthServer::introspect( $central_pair['access_token'] );
must( is_array( $central_claims ) && $central_claims['client_id'] === $central['client_id']
    && $central_claims['scope'] === 'wpconnector:read' && $central_claims['aud'] === array( $resource ),
    'Native access claims retain central client, exact audience and read scope' );
$central_resource = new OAuthResourceServer();
must( true === $central_resource->authenticate( new WP_REST_Request( array( 'authorization' => 'Bearer ' . $central_pair['access_token'] ) ) ),
    'Existing MCP protected-resource authentication accepts the site-scoped central read token' );
must( ! $central_resource->can_edit_staging_files() && ! $central_resource->canSelfUpdate(),
    'Central read token never implies files or updates even when staging editor is available' );
must( 'invalid_grant' === $server->token( token_request( array(
    'grant_type' => 'authorization_code', 'client_id' => $central['client_id'],
    'redirect_uri' => $central['redirect_uri'], 'resource' => $resource,
    'code' => $central_code, 'code_verifier' => $verifier,
) ) )->get_data()['error'], 'Central code replay denied' );
$central_refresh = array( 'grant_type' => 'refresh_token', 'client_id' => $central['client_id'],
    'resource' => $resource, 'refresh_token' => $central_pair['refresh_token'] );
$cross_refresh = array_merge( $central_refresh, array( 'client_id' => $params['client_id'] ) );
must( 'invalid_grant' === $server->token( token_request( $cross_refresh ) )->get_data()['error'], 'Other client cannot refresh central grant' );
must( 200 === $server->revoke( token_request( array( 'client_id' => $params['client_id'], 'token' => $central_pair['access_token'] ) ) )->get_status()
    && null !== NativeOAuthServer::introspect( $central_pair['access_token'] ), 'Cross-client revocation does not affect central grant' );
$central_rotated = $server->token( token_request( $central_refresh ) );
must( 200 === $central_rotated->get_status(), 'Central refresh rotates its own tokens' );
$central_next = $central_rotated->get_data();
must( 'invalid_grant' === $server->token( token_request( $cross_refresh ) )->get_data()['error']
    && null !== NativeOAuthServer::introspect( $central_next['access_token'] ), 'Other client cannot trigger spent-token grant revocation' );
$GLOBALS['user_allowed'] = false;
must( null === NativeOAuthServer::introspect( $central_next['access_token'] ), 'Administrator role downgrade denies central token' );
$GLOBALS['user_allowed'] = true;
$GLOBALS['environment'] = 'production';
must( null === NativeOAuthServer::introspect( $central_next['access_token'] ), 'Central token cannot be used on production' );
must( 'invalid_client' === $server->token( token_request( array_merge( $central_refresh, array( 'refresh_token' => $central_next['refresh_token'] ) ) ) )->get_data()['error'],
    'Central refresh cannot issue production credentials' );
$GLOBALS['environment'] = 'staging';
must( 'invalid_grant' === $server->token( token_request( $central_refresh ) )->get_data()['error']
    && null === NativeOAuthServer::introspect( $central_next['access_token'] ), 'Same-client refresh reuse revokes its own grant' );
$chatgpt_code = internal( 'issue', array( 'code', $owner, 300 ) );
$chatgpt_body = base_token( 'authorization_code', $chatgpt_code, $verifier );
$central_cross = array_merge( $chatgpt_body, array( 'client_id' => $central['client_id'], 'redirect_uri' => $central['redirect_uri'] ) );
must( 'invalid_grant' === $server->token( token_request( $central_cross ) )->get_data()['error'], 'Central client cannot consume ChatGPT code' );
$chatgpt_pair = $server->token( token_request( $chatgpt_body ) );
must( 200 === $chatgpt_pair->get_status()
    && NativeOAuthServer::introspect( $chatgpt_pair->get_data()['access_token'] )['client_id'] === $params['client_id'], 'Original ChatGPT client retains independent grant' );
$central_new = internal( 'issue', array( 'code', $central_owner, 300 ) );
$central_body['code'] = $central_new;
$central_new_result = $server->token( token_request( $central_body ) );
must( 200 === $central_new_result->get_status(), 'Independent central grant reissued' );
$central_new_pair = $central_new_result->get_data();
must( 200 === $server->revoke( token_request( array( 'client_id' => $central['client_id'], 'token' => $central_new_pair['refresh_token'] ) ) )->get_status()
    && null === NativeOAuthServer::introspect( $central_new_pair['access_token'] ), 'Central client revokes its complete grant' );
must( null !== NativeOAuthServer::introspect( $chatgpt_pair->get_data()['access_token'] ), 'Central revocation preserves ChatGPT grant' );
// Opt-in draft-title scope: a separate exact staging grant, never inferred
// from an existing central read token or from an administrator role.
$GLOBALS['environment'] = 'staging';
update_option( 'wpconnector_native_oauth_enabled', array( 'site' => NativeOAuthServer::issuer(), 'approved_by' => 123, 'mode' => 'central' ) );
$draft_scope = 'wpconnector:read wpconnector:draft-title';
$draft_params = array_merge( $central, array( 'scope' => $draft_scope ) );
must( null === internal( 'authorization_params', array( $draft_params ) ), 'Draft scope is unavailable by default' );
must( null === NativeOAuthServer::central_draft_title_binding(), 'No server target is implicitly authorized' );
$draft_grant = array( 'post_id' => 41, 'epoch' => str_repeat( 'd', 64 ), 'expires_at' => time() + 3600 );
define( 'WPCONNECTOR_CENTRAL_DRAFT_TITLE_GRANT', $draft_grant );
$GLOBALS['draft_post'] = new WP_Post();
$GLOBALS['draft_edit_allowed'] = true;
must( $draft_grant === NativeOAuthServer::central_draft_title_binding(), 'Exact owner-configured staging target available' );
must( $draft_params === internal( 'authorization_params', array( $draft_params ) ), 'Pinned central client may request exact separate scope' );
must( in_array( 'wpconnector:draft-title', NativeOAuthServer::metadata()['scopes_supported'], true ), 'Opt-in scope advertised by issuer' );
must( null === internal( 'authorization_params', array( array_merge( $params, array( 'scope' => $draft_scope ) ) ) ), 'Standalone ChatGPT client cannot request central draft scope' );
must( 'wpconnector:read' === internal( 'consent_scope', array( $draft_scope, 'approve', false, true ) ), 'Read consent cannot upgrade scope' );
must( null === internal( 'consent_scope', array( $draft_scope, 'approve_draft_title', false, false ) ), 'Missing post edit capability denies draft consent' );
must( $draft_scope === internal( 'consent_scope', array( $draft_scope, 'approve_draft_title', false, true ) ), 'Separate owner decision can consent to exact draft scope' );
$draft_owner = array_merge( $central_owner, array( 'scope' => $draft_scope, 'draft_binding' => $draft_grant ) );
$draft_body = $central_body;
$issue_draft = static function ( array $record ) use ( $server, $draft_body ) {
	$body = $draft_body;
	$body['code'] = internal( 'issue', array( 'code', $record, 300 ) );
	must( is_string( $body['code'] ), 'Test authorization code issued' );
	return $server->token( token_request( $body ) );
};
foreach ( array(
	array_merge( $draft_owner, array( 'draft_binding' => null ) ),
	array_merge( $draft_owner, array( 'draft_binding' => array_merge( $draft_grant, array( 'post_id' => 42 ) ) ) ),
	array_merge( $draft_owner, array( 'draft_binding' => array_merge( $draft_grant, array( 'epoch' => str_repeat( 'e', 64 ) ) ) ) ),
	array_merge( $draft_owner, array( 'draft_binding' => array_merge( $draft_grant, array( 'expires_at' => time() - 1 ) ) ) ),
) as $invalid_owner ) {
	must( 'invalid_grant' === $issue_draft( $invalid_owner )->get_data()['error'], 'Missing, changed, expired or differently bound consent rejected' );
}
$draft_response = $issue_draft( $draft_owner );
must( 200 === $draft_response->get_status(), 'Native scoped authorization code exchanged' );
$draft_pair = $draft_response->get_data();
$draft_claims = NativeOAuthServer::introspect( $draft_pair['access_token'] );
must( $draft_scope === $draft_pair['scope'] && is_array( $draft_claims ) && 41 === $draft_claims['draft_post_id']
	&& $draft_grant['epoch'] === $draft_claims['draft_epoch'], 'Native access token preserves exact target and grant epoch' );
$draft_refresh = array( 'grant_type' => 'refresh_token', 'client_id' => $central['client_id'], 'resource' => $resource, 'refresh_token' => $draft_pair['refresh_token'] );
foreach ( array( 'publish', 'private', 'trash' ) as $bad_status ) {
	$GLOBALS['draft_post']->post_status = $bad_status;
	must( null === NativeOAuthServer::introspect( $draft_pair['access_token'] ), 'Non-draft target denies token' );
	must( 'invalid_grant' === $server->token( token_request( $draft_refresh ) )->get_data()['error'], 'Non-draft target denies refresh' );
}
$GLOBALS['draft_post']->post_status = 'draft';
$GLOBALS['draft_post']->post_password = 'not-a-public-value';
must( null === NativeOAuthServer::introspect( $draft_pair['access_token'] ), 'Password-protected draft denied' );
$GLOBALS['draft_post']->post_password = '';
$GLOBALS['draft_post']->post_type = 'page';
must( null === NativeOAuthServer::introspect( $draft_pair['access_token'] ), 'Different post type denied' );
$GLOBALS['draft_post']->post_type = 'post';
$GLOBALS['draft_edit_allowed'] = false;
must( null === NativeOAuthServer::introspect( $draft_pair['access_token'] ), 'Edit capability revocation denies draft token' );
$GLOBALS['draft_edit_allowed'] = true;
$GLOBALS['environment'] = 'production';
must( null === NativeOAuthServer::introspect( $draft_pair['access_token'] ), 'Draft token fails closed in production' );
$GLOBALS['environment'] = 'staging';
$draft_rotated = $server->token( token_request( $draft_refresh ) );
must( 200 === $draft_rotated->get_status(), 'Authorized scoped refresh succeeds' );
$draft_new = $draft_rotated->get_data();
must( 41 === NativeOAuthServer::introspect( $draft_new['access_token'] )['draft_post_id'], 'Refresh cannot change target' );
must( 200 === $server->revoke( token_request( array( 'client_id' => $central['client_id'], 'token' => $draft_new['refresh_token'] ) ) )->get_status()
	&& null === NativeOAuthServer::introspect( $draft_new['access_token'] ), 'Revocation removes exact draft grant' );
echo "Central native OAuth draft scope contract OK.\n";
$GLOBALS['environment'] = 'production';
must( null === NativeOAuthServer::central_draft_title_binding(), 'Configured draft target never applies to production profile' );

// Production is never implemented by changing the staging environment label.
$production = array_merge( $central, array(
    'client_id' => 'webactueel-central-mcp-production-read',
    'redirect_uri' => \Webactueel\WordPressConnector\Security\CentralService::staging_issuer() . '/wordpress/production-callback',
) );
$GLOBALS['options'] = array();
must( null === internal( 'authorization_params', array( $production, true ) ), 'Production opt-in absent by default' );
must( '' === NativeOAuthServer::central_connection_url(), 'No production connection offered without independent pin' );
define( 'WPCONNECTOR_CENTRAL_PRODUCTION_READ_ORIGIN', 'https://example.invalid' );
$GLOBALS['options'] = $legacy_options;
must( ! NativeOAuthServer::central_only_profile()
    && null === internal( 'authorization_params', array( $production, true ) ), 'Existing native owner approval cannot implicitly migrate to production central mode' );
$GLOBALS['options'] = array( 'wpconnector_github_oidc_site_pairing_v1' => array( 'prior' => true ) );
must( ! NativeOAuthServer::central_only_profile()
    && null === internal( 'authorization_params', array( $production, true ) ), 'Invalid GitHub approval blocks production enrollment' );
$GLOBALS['options'] = array();
$GLOBALS['transients'] = array();
$GLOBALS['transient_expires'] = array();
must( NativeOAuthServer::central_only_profile() && ! NativeOAuthServer::is_enabled(), 'Exact live origin pin selects a read profile without granting access' );
must( 404 === $server->token( token_request( array() ) )->get_status(), 'No production token exchange before consent' );
must( $production === internal( 'authorization_params', array( $production, true ) ), 'Production consent accepts the pinned live client only' );
must( null === internal( 'authorization_params', array( $central, true ) ), 'Staging consent is denied by the live profile' );
must( null === internal( 'authorization_params', array( $params, true ) ), 'Existing standalone client cannot enroll onto the production profile' );
must( ( \Webactueel\WordPressConnector\Security\CentralService::staging_issuer() . '/wordpress/production-connect?origin=https%3A%2F%2Fexample.invalid' ) === NativeOAuthServer::central_connection_url(),
    'Production start route stays on the existing issuer, distinct from staging' );
NativeOAuthServer::queue_central_activation( false );
must( '' === NativeOAuthServer::take_central_activation(), 'Fresh production activation never redirects or grants access' );
foreach ( array(
    'redirect_uri' => $central['redirect_uri'],
    'resource' => 'https://copy.example.invalid/wp-json/webactueel-wordpress-connector/v1/mcp',
    'scope' => 'wpconnector:read wpconnector:files',
    'code_challenge_method' => 'plain',
) as $key => $value ) {
    must( null === internal( 'authorization_params', array( array_merge( $production, array( $key => $value ) ), true ) ), 'Production rejects modified ' . $key );
}
$invalid_site_contexts = array(
    'ssl_ready' => false,
    'environment' => 'staging',
    'home_origin' => 'https://copy.example.invalid',
    'multisite' => true,
);
foreach ( $invalid_site_contexts as $key => $value ) {
    $previous = $GLOBALS[ $key ] ?? null;
    $GLOBALS[ $key ] = $value;
    must( null === internal( 'authorization_params', array( $production, true ) ), 'Production rejects context ' . $key );
    $GLOBALS[ $key ] = $previous;
}
$GLOBALS['user_allowed'] = false;
try {
    internal( 'initialize_mode', array( 'central-production-read' ) );
    throw new RuntimeException( 'Non-admin production initialization should fail.' );
} catch ( RuntimeException $error ) {
    must( 403 === $error->getCode(), 'Production initialization rejects non-admin' );
}
$GLOBALS['user_allowed'] = true;
$site_pairing = Webactueel\WordPressConnector\Security\SitePairing::class;
$github_option = 'wpconnector_github_oidc_site_pairing_v1';
$site_pairing::enableForAdministrator( 123 );
$github_before = get_option( $github_option );
must( NativeOAuthServer::central_only_profile() && ! NativeOAuthServer::is_enabled()
    && $production === internal( 'authorization_params', array( $production, true ) ), 'Valid GitHub pairing permits only an explicit second consent' );
must( 404 === $server->token( token_request( array() ) )->get_status()
    && null === internal( 'authorization_params', array( $params, true ) ), 'Paired production cannot exchange tokens or start standalone OAuth before consent' );
internal( 'initialize_mode', array( 'central-production-read' ) ); // Simulates the administrator's nonce-checked consent.
must( $github_before === get_option( $github_option ) && 123 === $site_pairing::pairedAdministratorId(),
    'Production consent does not change GitHub pairing or its current authorization' );
must( NativeOAuthServer::is_enabled() && ! NativeOAuthServer::staging_files_enabled(), 'Local production consent persists read-only approval' );
must( 'central-production-read' === get_option( 'wpconnector_native_oauth_enabled' )['mode'], 'Approval stores a distinct production mode' );
$prod_owner = array_merge( $owner, array( 'client_id' => $production['client_id'], 'redirect_uri' => $production['redirect_uri'] ) );
$prod_code = internal( 'issue', array( 'code', $prod_owner, 300 ) );
must( is_string( $prod_code ), 'Production consent can issue a code for the exact resource' );
$prod_body = array_merge( base_token( 'authorization_code', $prod_code, $verifier ), array(
    'client_id' => $production['client_id'], 'redirect_uri' => $production['redirect_uri'],
) );
must( 200 !== $server->token( token_request( array_merge( $prod_body, array( 'client_id' => $central['client_id'], 'redirect_uri' => $central['redirect_uri'] ) ) ) )->get_status(),
    'Staging cannot exchange a production code' );
$prod_result = $server->token( token_request( $prod_body ) );
must( 200 === $prod_result->get_status(), 'Exact production client exchanges code with PKCE' );
$prod_pair = $prod_result->get_data();
$prod_claims = NativeOAuthServer::introspect( $prod_pair['access_token'] );
must( is_array( $prod_claims ) && $production['client_id'] === $prod_claims['client_id']
    && 'wpconnector:read' === $prod_claims['scope'] && array( $resource ) === $prod_claims['aud'], 'Production token is client, scope and audience bound' );
$prod_resource = new OAuthResourceServer();
must( true === $prod_resource->authenticate( new WP_REST_Request( array( 'authorization' => 'Bearer ' . $prod_pair['access_token'] ) ) )
    && ! $prod_resource->can_edit_staging_files() && ! $prod_resource->canSelfUpdate(), 'Actual protected-resource verifier accepts only production reader rights' );
$GLOBALS['environment'] = 'staging';
must( null === NativeOAuthServer::introspect( $prod_pair['access_token'] ), 'Production token cannot survive an environment switch' );
$GLOBALS['environment'] = 'production';
$prod_refresh = array( 'grant_type' => 'refresh_token', 'client_id' => $production['client_id'], 'resource' => $resource, 'refresh_token' => $prod_pair['refresh_token'] );
$prod_rotation = $server->token( token_request( $prod_refresh ) );
must( 200 === $prod_rotation->get_status(), 'Production read grant refresh rotates the credential' );
$prod_next = $prod_rotation->get_data();
must( $prod_pair['refresh_token'] !== $prod_next['refresh_token'], 'Production never reuses a refresh token' );
$site_pairing::disable();
must( 0 === $site_pairing::pairedAdministratorId() && is_array( NativeOAuthServer::introspect( $prod_next['access_token'] ) ),
    'Revoking GitHub does not revoke the separately approved production reader' );
$site_pairing::enableForAdministrator( 123 );
must( 200 === $server->revoke( token_request( array( 'client_id' => $production['client_id'], 'token' => $prod_next['refresh_token'] ) ) )->get_status()
    && null === NativeOAuthServer::introspect( $prod_next['access_token'] ), 'Revocation terminates production access' );

define( 'WPCONNECTOR_OAUTH_ISSUER', 'https://external-issuer.example.invalid' );
must( ! NativeOAuthServer::is_enabled(), 'External OAuth temporarily suppresses native mode' );
must( NativeOAuthServer::has_prior_approval(), 'Old native approval remains revocable while external mode is selected' );
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST['native_oauth_decision'] = 'disable';
try {
    $server->update_mode();
    throw new RuntimeException( 'Expected production revocation redirect.' );
} catch ( RuntimeException $error ) {
    must( 302 === $error->getCode(), 'Admin revocation completes even while external mode is selected' );
}
unset( $_POST['native_oauth_decision'], $_SERVER['REQUEST_METHOD'] );
must( ! NativeOAuthServer::has_prior_approval()
    && $github_before === get_option( $github_option ) && 123 === $site_pairing::pairedAdministratorId(),
    'Revoking local native OAuth leaves GitHub pairing unchanged' );

echo "WordPress-hosted ChatGPT OAuth contract OK: opt-in, discovery, CIMD, PKCE, expiry, refresh rotation, role downgrade, replay, scope, revocation.\n";
