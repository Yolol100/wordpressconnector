<?php
/**
 * Native one-click browser handoff, synthetic WordPress and HTTPS fixtures.
 *
 * @package WordPressConnector
 */

declare(strict_types=1);
namespace Webactueel\WordPressConnector\Security {
	final class NativeOAuthServer {
		public static function issuer(): string { return 'https://fixture.example.org'; }
	}
}
namespace {
	use Webactueel\WordPressConnector\Admin\OutboundReadAdmin as Admin;
	use Webactueel\WordPressConnector\Security\OutboundReadClient as Client;
	use Webactueel\WordPressConnector\Security\OutboundLocalAuthorization as Authorization;
	use Webactueel\WordPressConnector\Security\OutboundReadProtocol as Protocol;
	require __DIR__ . '/../plugin/wordpressconnector/includes/Security/class-outboundreadprotocol.php';
	require __DIR__ . '/../plugin/wordpressconnector/includes/Security/class-outboundlocalauthorization.php';
	require __DIR__ . '/../plugin/wordpressconnector/includes/Security/class-outboundreadclient.php';
	require __DIR__ . '/../plugin/wordpressconnector/includes/Security/class-outboundreadenrollment.php';
	require __DIR__ . '/../plugin/wordpressconnector/includes/Admin/class-outboundreadadmin.php';
	if ( ! function_exists( 'sodium_crypto_sign_keypair' ) ) { echo "SKIP: Sodium absent\n"; exit; }
	final class Redirected extends RuntimeException {}
	final class Denied extends RuntimeException {}
	$GLOBALS['opts'] = array();
	$GLOBALS['event'] = false;
	$GLOBALS['admin'] = true;
	$GLOBALS['session'] = str_repeat( 's', 43 );
	$GLOBALS['requests'] = 0;
	$GLOBALS['nonce_ok'] = true;
	$GLOBALS['binding'] = str_repeat( 'b', 32 );
	$GLOBALS['status'] = 204;
	foreach ( array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT' ) as $name ) { define( $name, bin2hex( random_bytes( 32 ) ) ); }
	function check( bool $condition, string $message ): void { if ( ! $condition ) throw new RuntimeException( $message ); }
	function is_admin(): bool { return $GLOBALS['admin']; }
	function is_user_logged_in(): bool { return $GLOBALS['admin']; }
	function current_user_can( $cap ): bool { return $GLOBALS['admin'] && 'manage_options' === $cap; }
	function is_ssl(): bool { return true; }
	function is_multisite(): bool { return false; }
	function home_url( $path ): string { return 'https://fixture.example.org' . $path; }
	function admin_url( $path ): string { return home_url( '/wp-admin/' . $path ); }
	function get_current_user_id(): int { return 42; }
	function wp_get_session_token(): string { return $GLOBALS['session']; }
	function get_userdata( $id ) { return 42 === $id ? (object) array( 'ID' => $id ) : false; }
	function user_can( $id, $cap ): bool { return 42 === $id && 'manage_options' === $cap; }
	function wp_cache_delete( $key, $group ): bool { return true; }
	function get_option( $key, $default ) { return $GLOBALS['opts'][$key] ?? $default; }
	function add_option( $key, $value, $deprecated, $autoload ): bool {
		if ( isset( $GLOBALS['opts'][$key] ) || false !== $autoload ) return false;
		$GLOBALS['opts'][$key] = $value; return true;
	}
	function delete_option( $key ): bool {
		$has = isset( $GLOBALS['opts'][$key] ); unset( $GLOBALS['opts'][$key] ); return $has;
	}
	function wp_next_scheduled( $hook ) { return $GLOBALS['event']; }
	function wp_schedule_single_event( $when, $hook ): bool { $GLOBALS['event'] = $when; return true; }
	function wp_clear_scheduled_hook( $hook ): int { $GLOBALS['event'] = false; return 1; }
	function nocache_headers(): void {}
	function wp_die( $message ): void { throw new Denied( 'denied' ); }
	function check_admin_referer( $action ): void {
		if ( 'wpconnector_outbound_connect' !== $action || ! $GLOBALS['nonce_ok'] ) throw new Denied( 'nonce' );
	}
	function sanitize_key( $value ): string { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( $value ) ); }
	function sanitize_text_field( $value ): string { return trim( strip_tags( $value ) ); }
	function wp_unslash( $value ) { return stripslashes( $value ); }
	function wp_nonce_field( $action ): void { echo '<input type="hidden" name="_wpnonce" value="fixture">'; }
	function wp_create_nonce( $action ): string { return hash_hmac( 'sha256', $action, $GLOBALS['session'] ); }
	function wp_verify_nonce( $nonce, $action ): bool { return hash_equals( wp_create_nonce( $action ), $nonce ); }
	function esc_html( $value ): string { return htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' ); }
	function __( $value, $domain = '' ): string { return (string) $value; }
	function esc_html__( $value, $domain = '' ): string { return esc_html( $value ); }
	function esc_url( $value ): string { return esc_html( $value ); }
	function wp_parse_url( $value, $component = -1 ) { return parse_url( $value, $component ); }
	function add_action( $hook, $cb ): void {}
	function add_filter( $hook, $cb ): void {}
	function remove_filter( $hook, $cb ): void {}
	function add_query_arg( $key, $value, $url ): string { $parts = explode( '#', $url, 2 ); return $parts[0] . ( false === strpos( $parts[0], '?' ) ? '?' : '&' ) . rawurlencode( $key ) . '=' . rawurlencode( $value ) . ( isset( $parts[1] ) ? '#' . $parts[1] : '' ); }
	function wp_safe_redirect( $url, $status, $by ): bool { if ( '' === $GLOBALS['redirect'] ) $GLOBALS['redirect'] = $url; throw new Redirected( 'redirect' ); }
	function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
	function is_wp_error( $value ): bool { return false; }
	function wp_remote_retrieve_response_code( $reply ): int { return $reply['status']; }
	function wp_remote_retrieve_header( $reply, $name ): string { return $reply['type'] ?? ''; }
	function wp_remote_retrieve_body( $reply ): string { return $reply['body'] ?? ''; }
	function wp_safe_remote_post( $url, $args ): array {
		$GLOBALS['requests']++;
		check( 0 === $args['redirection'] && true === $args['sslverify'], 'Fixed TLS request with no redirect' );
		$payload = json_decode( $args['body'], true );
		$auth = \Webactueel\WordPressConnector\Security\CentralService::staging_issuer() . '/wordpress/outbound-configure/';
		if ( $auth . 'exchange' === $url || $auth . 'finish' === $url ) {
			check( 4096 === $args['limit_response_size'] && 'https://fixture.example.org' === $payload['site'], 'Bounded local origin exchange' );
			check( hash( 'sha256', $payload['verifier'] ) === $GLOBALS['challenge'], 'Verifier matches originating browser session' );
			list( $secret, $server ) = Client::configured_keys();
			if ( $auth . 'exchange' === $url ) {
				check( $payload['code'] === str_repeat( 'c', 64 ), 'Exact one-use code' );
				$claim = array(
					'id' => str_repeat( 'd', 32 ), 'challenge' => str_repeat( 'e', 64 ), 'expires_at' => time() + 120,
					'origin' => $payload['site'], 'audience' => Protocol::audience(),
					'server_public_key' => sodium_bin2base64( $server, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING ),
				);
				$GLOBALS['claim'] = $claim;
				return array( 'status' => 200, 'type' => 'application/json', 'body' => json_encode( array( 'code' => str_repeat( 'f', 64 ), 'claim' => $claim ) ) );
			}
			$c = $GLOBALS['claim']; $proof = $payload['proof'];
			$signed = implode( "\n", array( 'webactueel/wordpress-outbound-enrollment/v1', $c['audience'], $c['origin'], $c['id'], $c['challenge'], $c['server_public_key'], (string) $c['expires_at'] ) );
			check( str_repeat( 'f', 64 ) === $payload['code'] && sodium_crypto_sign_verify_detached(
				sodium_base642bin( $proof['signature'], SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING ), $signed, sodium_crypto_sign_publickey_from_secretkey( $secret )
			), 'Actual independent local signature reaches only the trusted server' );
			return array( 'status' => 200, 'type' => 'application/json', 'body' => json_encode( array(
				'site_id' => 'site-' . str_repeat( '1', 32 ), 'binding_id' => $GLOBALS['binding'], 'origin' => $payload['site'], 'access' => 'read',
			) ) );
		}
		check( in_array( $url, array( Protocol::audience() . '/wordpress/outbound/read/poll', Protocol::audience() . '/wordpress/outbound/read/revoke' ), true ), 'No arbitrary HTTP action' );
		check( $payload['grant'] === $GLOBALS['binding'], 'Saved exact binding' );
		return array( 'status' => $GLOBALS['status'] );
	}
	function attempt( string $method, array $params ): string {
		$_SERVER['REQUEST_METHOD'] = $method;
		$_POST = 'POST' === $method ? $params : array();
		$_GET = 'GET' === $method ? $params : array();
		$GLOBALS['redirect'] = '';
		try {
			'POST' === $method ? Admin::connect() : Admin::return_from_app();
			throw new RuntimeException( 'Expected redirect or denial' );
		} catch ( Redirected $e ) { return $GLOBALS['redirect']; }
	}
	// No output before header handling.
	ob_start();
	Admin::render();
	$screen = ob_get_clean();
	check( 1 === substr_count( $screen, 'Verbind met ChatGPT' ) && ! str_contains( $screen, '<textarea' ) && ! str_contains( $screen, 'Koppelcode' ), 'No manual setup fields' );
	check( str_contains( $screen, 'Niet verbonden' ) && ! str_contains( $screen, 'Lokale planning actief' ), 'Unconnected screen does not claim active processing' );
	check( str_contains( $screen, 'Het leesprofiel geeft alleen toegang tot de site-identiteit.' ) && str_contains( $screen, 'Conceptberichten, pagina’s en media bewerken zijn via dit leesprofiel niet beschikbaar.' ), 'Read profile clearly excludes content editing' );
	check( ! $GLOBALS['opts'] && 0 === $GLOBALS['requests'], 'Opening page is read-only' );
	$link = Admin::plugin_link( array() );
	check( count( $link ) === 1 && str_contains( $link[0], 'page=wordpressconnector#wpconnector-chatgpt' ), 'Plugin row points to the sole settings screen' );
	$GLOBALS['nonce_ok'] = false;
	try { attempt( 'POST', array( 'wpconnector_outbound_decision' => 'connect' ) ); throw new RuntimeException( 'Expected nonce failure' ); } catch ( Denied $e ) {}
	check( ! $GLOBALS['opts'], 'No state before actual owner consent' );
	$GLOBALS['nonce_ok'] = true;
	$redirect = attempt( 'POST', array( 'wpconnector_outbound_decision' => 'connect' ) );
	// The redirect mock throws inside the handler's catch; retain first redirect for fixtures.
	check( false !== strpos( $redirect, '/wordpress/outbound-configure?' ), 'Existing app redirect' );
	parse_str( parse_url( $redirect, PHP_URL_QUERY ), $q );
	check( array_keys( $q ) === array( 'site', 'site_key', 'state', 'code_challenge' ), 'Only public parameters and opaque state in URL' );
	$GLOBALS['challenge'] = $q['code_challenge'];
	check( 0 === $GLOBALS['requests'] && false !== get_option( Authorization::OPTION, false ) && false === get_option( Client::OPTION, false ), 'Local consent only; no implicit central access' );
	$state = get_option( Admin::PENDING_OPTION, false );
	check( $state['state'] === hash( 'sha256', $q['state'] ) && ! isset( $state['verifier'] ), 'Session-bound hashed state, no saved verifier' );
	$callback = array( 'state' => $q['state'], 'code' => str_repeat( 'c', 64 ) );
	$GLOBALS['session'] = str_repeat( 'x', 43 );
	attempt( 'GET', $callback );
	check( 0 === $GLOBALS['requests'] && get_option( Admin::PENDING_OPTION, false ) === $state, 'Different WP login session denied before exchange' );
	$GLOBALS['session'] = str_repeat( 's', 43 );
	$bad = $callback; $bad['state'] = str_repeat( 'a', 64 ); attempt( 'GET', $bad );
	check( 0 === $GLOBALS['requests'], 'Wrong state denied' );
	$GLOBALS['status'] = 403;
	attempt( 'GET', $callback );
	check( 3 === $GLOBALS['requests'] && Client::saved_binding() === $GLOBALS['binding'] && false === $GLOBALS['event'], 'Acknowledged binding retained when initial poll fails' );
	attempt( 'GET', $callback );
	check( 3 === $GLOBALS['requests'], 'Local callback replay causes no requests' );
	$render_options = $GLOBALS['opts'];
	$render_event = $GLOBALS['event'];
	$render_requests = $GLOBALS['requests'];
	ob_start();
	Admin::render();
	$screen = ob_get_clean();
	check( str_contains( $screen, 'Koppeling opgeslagen; verwerking onbevestigd' ) && ! str_contains( $screen, 'Lokale planning actief' ), 'Saved binding does not imply active processing' );
	check( $render_options === $GLOBALS['opts'] && $render_event === $GLOBALS['event'] && $render_requests === $GLOBALS['requests'], 'Rendering stored binding is read-only' );
	$GLOBALS['status'] = 204;
	attempt( 'POST', array( 'wpconnector_outbound_decision' => 'connect' ) );
	check( 4 === $GLOBALS['requests'] && false !== $GLOBALS['event'], 'Explicit retry schedules same acknowledged binding' );
	// Rendering an already scheduled connection must not imply execution or change state.
	$render_options = $GLOBALS['opts'];
	$render_event   = $GLOBALS['event'];
	$render_requests = $GLOBALS['requests'];
	ob_start();
	Admin::render();
	$screen = ob_get_clean();
	check( str_contains( $screen, 'Lokale planning actief' ) && ! str_contains( $screen, 'Koppeling opgeslagen; verwerking onbevestigd' ), 'Scheduled screen displays only the local planning status' );
	check( str_contains( $screen, 'Automatische verwerking is ingepland. Dit bevestigt niet dat een opdracht is uitgevoerd. Het laatste bevestigde uitvoeringsmoment is hier niet beschikbaar.' ), 'Scheduled status does not claim a confirmed execution' );
	check( $render_options === $GLOBALS['opts'] && $render_event === $GLOBALS['event'] && $render_requests === $GLOBALS['requests'], 'Rendering scheduled status is read-only' );
	attempt( 'POST', array( 'wpconnector_outbound_decision' => 'disconnect' ) );
	check( 5 === $GLOBALS['requests'] && false === $GLOBALS['event'] && '' === Client::saved_binding() && false === get_option( Authorization::OPTION, false ), 'One revoke stops local and central processing' );
	echo "PASS: single owner Connect, real local key/proof, session-bound PKCE callback, replay denial, stored binding recovery and revoke\n";
}
