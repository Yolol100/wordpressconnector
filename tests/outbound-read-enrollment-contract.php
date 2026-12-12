<?php
/**
 * Contracts for the disabled outbound registration signer.
 *
 * @package WordPressConnector
 */

declare(strict_types=1);

namespace Webactueel\WordPressConnector\Security {
	final class NativeOAuthServer {
		public static function issuer(): string {
			return $GLOBALS['fixture_site'];
		}
	}
}

namespace {
	use Webactueel\WordPressConnector\Security\OutboundReadEnrollment;
	use Webactueel\WordPressConnector\Security\OutboundReadProtocol;
	use Webactueel\WordPressConnector\Security\OutboundLocalAuthorization as Authorization;
	use Webactueel\WordPressConnector\Security\OutboundReadClient as Client;

	require __DIR__ . '/../plugin/wordpressconnector/includes/Security/class-outboundreadprotocol.php';
	require __DIR__ . '/../plugin/wordpressconnector/includes/Security/class-outboundreadenrollment.php';
	require __DIR__ . '/../plugin/wordpressconnector/includes/Security/class-outboundlocalauthorization.php';
	require __DIR__ . '/../plugin/wordpressconnector/includes/Security/class-outboundreadclient.php';

	function is_admin(): bool {
		return $GLOBALS['fixture_admin'];
	}

	function current_user_can( $cap ): bool {
		return 'manage_options' === $cap && $GLOBALS['fixture_admin'];
	}

	function is_ssl(): bool { return $GLOBALS['fixture_ssl']; }
	function is_multisite(): bool { return false; }
	function home_url( $path ): string { return $GLOBALS['fixture_site'] . $path; }
	function get_current_user_id(): int { return 42; }
	function wp_cache_delete( $key, $group ): bool { return true; }
	function get_userdata( $id ) { return 42 === $id ? (object) array( 'ID' => $id ) : false; }
	function user_can( $id, $cap ): bool { return 42 === $id && 'manage_options' === $cap && $GLOBALS['fixture_owner']; }
	function get_option( $key, $default ) { return $GLOBALS['fixture_options'][$key] ?? $default; }
	function add_option( $key, $value, $deprecated, $autoload ): bool {
		if ( isset( $GLOBALS['fixture_options'][$key] ) || false !== $autoload ) {
			return false;
		}
		$GLOBALS['fixture_options'][$key] = $value;
		return true;
	}
	function delete_option( $key ): bool {
		unset( $GLOBALS['fixture_options'][$key] );
		return true;
	}

	function add_action( $hook, $callback ): void { $GLOBALS['fixture_actions'][$hook] = $callback; }
	function wp_doing_cron(): bool { return $GLOBALS['fixture_cron']; }
	function wp_next_scheduled( $hook ) { return $GLOBALS['fixture_events'][$hook]['time'] ?? false; }
	function wp_schedule_single_event( $when, $hook ): bool {
		if ( $GLOBALS['fixture_schedule_fail'] ) { return false; }
		$GLOBALS['fixture_events'][$hook] = array( 'time' => $when );
		return true;
	}
	function wp_clear_scheduled_hook( $hook ): int {
		unset( $GLOBALS['fixture_events'][$hook] );
		return 1;
	}
	function wp_safe_remote_post( $url, $args ): array {
		check_enrollment( OutboundReadProtocol::AUDIENCE . '/wordpress/outbound/read/poll' === $url, 'Only fixed app poll' );
		check_enrollment( 0 === $args['redirection'] && true === $args['sslverify'], 'Verified HTTPS without redirect' );
		$GLOBALS['fixture_requests']++;
		$body = json_decode( $args['body'], true );
		check_enrollment( $GLOBALS['fixture_site'] === $body['site'] && $args['headers']['X-WP-Read-Binding'] === $body['grant'], 'Exact signed site and binding' );
		check_enrollment( sodium_crypto_sign_verify_detached(
			sodium_base642bin( $args['headers']['X-WP-Read-Signature'], SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING ),
			"webactueel/wordpress-outbound-read/v1\npoll\n" . $args['body'],
			$GLOBALS['fixture_public']
		), 'Scheduled request is signed by local installation' );
		return array( 'status' => $GLOBALS['fixture_http'] );
	}
	function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
	function is_wp_error( $value ): bool { return false; }
	function wp_remote_retrieve_response_code( $reply ): int { return $reply['status']; }

	function check_enrollment( bool $ok, string $why ): void {
		if ( ! $ok ) {
			throw new RuntimeException( $why );
		}
	}

	if ( ! function_exists( 'sodium_crypto_sign_keypair' ) ) {
		echo "SKIP: Sodium absent\n";
		exit;
	}
	$GLOBALS['fixture_admin'] = true;
	$GLOBALS['fixture_owner']   = true;
	$GLOBALS['fixture_ssl']     = true;
	$GLOBALS['fixture_site']    = 'https://first.example.org';
	$GLOBALS['fixture_options'] = array();
	$site_keys   = sodium_crypto_sign_keypair();
	$site_secret = sodium_crypto_sign_secretkey( $site_keys );
	$site_public = sodium_crypto_sign_publickey( $site_keys );
	$server      = sodium_crypto_sign_publickey( sodium_crypto_sign_keypair() );
	$claim       = array(
		'id'                => str_repeat( 'a', 32 ),
		'challenge'         => str_repeat( 'b', 64 ),
		'expires_at'        => time() + 120,
		'origin'            => 'https://first.example.org',
		'audience'          => OutboundReadProtocol::AUDIENCE,
		'server_public_key' => sodium_bin2base64( $server, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING ),
	);
	$local = str_repeat( 'c', 32 );
	check_enrollment( null === OutboundReadEnrollment::proof( $claim, $local, $site_secret, $server ), 'Disabled by default' );
	check_enrollment( ! Authorization::approve( $site_secret, $server ), 'Disabled setup cannot issue local consent' );
	// First-time administrator-managed provisioning. Real sodium; only
	// synthetic local salts and a synthetic site; no network or credentials.
	$public_key = sodium_bin2base64( $server, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING );
	check_enrollment( ! Client::prepare_keys( $public_key ), 'No storage key fallback to weak or missing server salts' );
	foreach ( array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT' ) as $salt_name ) {
		define( $salt_name, bin2hex( random_bytes( 32 ) ) );
	}
	$GLOBALS['fixture_admin'] = false;
	check_enrollment( ! Client::prepare_keys( $public_key ), 'No local provisioning by a non-admin' );
	$GLOBALS['fixture_admin'] = true;
	$GLOBALS['fixture_ssl'] = false;
	check_enrollment( ! Client::prepare_keys( $public_key ), 'No local provisioning over HTTP' );
	$GLOBALS['fixture_ssl'] = true;
	check_enrollment( ! Client::prepare_keys( str_repeat( 'A', 42 ) . 'B' ), 'Reject noncanonical app verification key' );
	check_enrollment( false === get_option( Client::KEY_OPTION, false ), 'Rejected provisioning is read-only' );
	check_enrollment( Client::prepare_keys( $public_key ), 'Prepare and read back independent encrypted local keys' );
	list( $managed_site, $managed_server ) = Client::configured_keys();
	check_enrollment( 64 === strlen( $managed_site ) && $managed_server === $server && $managed_site !== $site_secret, 'Site key generated locally and independently' );
	$record = get_option( Client::KEY_OPTION, false );
	check_enrollment( array_keys( $record ) === array( 'v', 'origin', 'nonce', 'sealed' ), 'Only encrypted record persisted, no raw private key' );
	check_enrollment( false === strpos( serialize( $record ), sodium_bin2base64( $managed_site, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING ) ), 'Plaintext private key absent from stored option' );
	check_enrollment( false === get_option( Authorization::OPTION, false ) && false === wp_next_scheduled( Client::CRON_HOOK ), 'Preparation does not approve or schedule' );
	check_enrollment( ! Client::prepare_keys( $public_key ) && get_option( Client::KEY_OPTION, false ) === $record, 'Duplicate preparation cannot rotate keys' );
	check_enrollment( ! Authorization::approve( $site_secret, $server ), 'Unconfigured key cannot obtain managed consent' );
	check_enrollment( Authorization::approve( $managed_site, $managed_server ), 'Independent explicit managed read approval' );
	$managed_grant = Authorization::current( $managed_site, $managed_server );
	check_enrollment( '' !== $managed_grant && is_array( OutboundReadEnrollment::proof( $claim, $managed_grant, $managed_site, $managed_server ) ), 'Managed keys sign only after consent' );
	$GLOBALS['fixture_site'] = 'https://copied.example.org';
	check_enrollment( array( '', '' ) === Client::configured_keys() && ! Authorization::active( $managed_grant, $managed_site, $managed_server ), 'Copied encrypted config and consent are denied' );
	$GLOBALS['fixture_site'] = 'https://first.example.org';
	$GLOBALS['fixture_options'][Client::KEY_OPTION]['sealed'] = str_repeat( 'A', strlen( $record['sealed'] ) );
	check_enrollment( array( '', '' ) === Client::configured_keys() && ! Authorization::active( $managed_grant, $managed_site, $managed_server ), 'Tampered ciphertext denies consent' );
	check_enrollment( ! Client::prepare_keys( $public_key ), 'Corrupt existing state is never silently overwritten' );
	$GLOBALS['fixture_options'][Client::KEY_OPTION] = $record;
	check_enrollment( Authorization::revoke() && ! Authorization::active( $managed_grant, $managed_site, $managed_server ), 'Revocation stops managed reads; key remains for explicit retirement' );
	check_enrollment( get_option( Client::KEY_OPTION, false ) === $record, 'Revocation does not silently rotate site key' );
	delete_option( Client::KEY_OPTION ); // Disposable test fixture only; exercise legacy compatibility below.
	echo "PASS: owner-only local encrypted key preparation, tamper/clone denial, no implicit consent, no rotation\n";
	define( 'WPCONNECTOR_OUTBOUND_READ_ENABLED', true );
	check_enrollment( '' === Authorization::current( $site_secret, $server ), 'No implicit local consent' );
	$GLOBALS['fixture_admin'] = false;
	check_enrollment( ! Authorization::approve( $site_secret, $server ), 'Approval requires administrator' );
	$GLOBALS['fixture_admin'] = true;
	check_enrollment( Authorization::approve( $site_secret, $server ), 'Owner grants only this local read' );
	$local = Authorization::current( $site_secret, $server );
	check_enrollment( '' !== $local, 'Current local grant available' );
	$GLOBALS['fixture_site'] = 'https://second.example.org';
	check_enrollment( ! Authorization::active( $local, $site_secret, $server ), 'Copied grant is not valid for a different origin' );
	$GLOBALS['fixture_site'] = 'https://first.example.org';
	check_enrollment( ! Authorization::approve( $site_secret, $server ), 'No overwrite of existing consent' );
	check_enrollment( '' === Authorization::current( $site_secret, random_bytes( 32 ) ), 'Wrong app signing key removes permission' );
	$GLOBALS['fixture_ssl'] = false;
	check_enrollment( ! Authorization::active( $local, $site_secret, $server ), 'Without SSL no permission' );
	$GLOBALS['fixture_ssl'] = true;
	$GLOBALS['fixture_owner'] = false;
	check_enrollment( ! Authorization::active( $local, $site_secret, $server ), 'Administrator privilege removed' );
	$GLOBALS['fixture_owner'] = true;

	$proof = OutboundReadEnrollment::proof( $claim, $local, $site_secret, $server );
	check_enrollment( is_array( $proof ) && array_keys( $proof ) === array( 'id', 'challenge', 'signature' ), 'Bounded proof only' );
	$signed = implode( "\n", array( 'webactueel/wordpress-outbound-enrollment/v1', $claim['audience'], $claim['origin'], $claim['id'], $claim['challenge'], $claim['server_public_key'], (string) $claim['expires_at'] ) );
	check_enrollment( sodium_crypto_sign_verify_detached( sodium_base642bin( $proof['signature'], SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING ), $signed, $site_public ), 'Signature interoperates with fixed canonical byte frame' );
	foreach ( array(
		array( 'origin' => 'https://other.example' ),
		array( 'audience' => 'https://other.example' ),
		array( 'expires_at' => time() - 1 ),
		array( 'server_public_key' => str_repeat( 'a', 43 ) ),
		array( 'url' => 'https://other.example' ),
	) as $patch ) {
		check_enrollment( null === OutboundReadEnrollment::proof( array_replace( $claim, $patch ), $local, $site_secret, $server ), 'Wrong claims denied' );
	}
	$GLOBALS['fixture_admin'] = false;
	check_enrollment( null === OutboundReadEnrollment::proof( $claim, $local, $site_secret, $server ), 'Requires administrator' );
	$GLOBALS['fixture_admin'] = true;
	check_enrollment( Authorization::revoke(), 'Local approval deletes with readback' );
	check_enrollment( null === OutboundReadEnrollment::proof( $claim, $local, $site_secret, $server ), 'Revoked local grant denied' );
	check_enrollment( Authorization::approve( $site_secret, $server ), 'Fresh consent uses a new ID' );
	check_enrollment( ! Authorization::active( $local, $site_secret, $server ), 'New consent cannot restore old in-flight local grant' );
	check_enrollment( Authorization::revoke(), 'First site consent removed' );
	$GLOBALS['fixture_site'] = 'https://second.example.org';
	check_enrollment( ! Authorization::approve( $site_secret, $site_public ), 'Site and app key must differ' );
	$second_secret = sodium_crypto_sign_secretkey( sodium_crypto_sign_keypair() );
	check_enrollment( Authorization::approve( $second_secret, $server ), 'Second independent origin may approve' );
	$second_local = Authorization::current( $second_secret, $server );
	check_enrollment( null === OutboundReadEnrollment::proof( $claim, $second_local, $second_secret, $server ), 'First site challenge denied on second site' );
	$claim['origin'] = $GLOBALS['fixture_site'];
	check_enrollment( is_array( OutboundReadEnrollment::proof( $claim, $second_local, $second_secret, $server ) ), 'Second site challenge signed with own key' );
	$GLOBALS['fixture_cron'] = false;
	$GLOBALS['fixture_events'] = array();
	$GLOBALS['fixture_schedule_fail'] = false;
	$GLOBALS['fixture_requests'] = 0;
	$GLOBALS['fixture_http'] = 204;
	$GLOBALS['fixture_public'] = sodium_crypto_sign_publickey_from_secretkey( $second_secret );
	define( 'WPCONNECTOR_OUTBOUND_READ_SITE_SECRET', sodium_bin2base64( $second_secret, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING ) );
	define( 'WPCONNECTOR_OUTBOUND_READ_SERVER_PUBLIC', sodium_bin2base64( $server, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING ) );
	Client::register();
	check_enrollment( isset( $GLOBALS['fixture_actions'][Client::CRON_HOOK] ), 'One native cron callback registered' );
	$binding = str_repeat( 'e', 32 );
	Client::tick();
	check_enrollment( 0 === $GLOBALS['fixture_requests'], 'No frontend polling' );
	$GLOBALS['fixture_admin'] = false;
	check_enrollment( ! Client::start( $second_local, $binding, $second_secret, $server ), 'Only administrator starts scheduling' );
	$GLOBALS['fixture_admin'] = true;
	$GLOBALS['fixture_http'] = 403;
	check_enrollment( ! Client::start( $second_local, $binding, $second_secret, $server ), 'Unverified central connection cannot schedule' );
	check_enrollment( false === get_option( Client::OPTION, false ), 'Denied poll stores no configuration' );
	$GLOBALS['fixture_http'] = 204;
	$GLOBALS['fixture_schedule_fail'] = true;
	check_enrollment( ! Client::start( $second_local, $binding, $second_secret, $server ), 'Scheduling failure is not success' );
	check_enrollment( false === get_option( Client::OPTION, false ), 'Failed schedule rolled back' );
	$GLOBALS['fixture_schedule_fail'] = false;
	check_enrollment( Client::start( $second_local, $binding, $second_secret, $server ), 'Explicit consent and verified binding schedule one native event' );
	$scheduled = wp_next_scheduled( Client::CRON_HOOK );
	check_enrollment( $scheduled > time() && $scheduled <= time() + 960, 'Spread first tick within bounded interval' );
	$requests = $GLOBALS['fixture_requests'];
	check_enrollment( Client::start( $second_local, $binding, $second_secret, $server ), 'Idempotent schedule' );
	check_enrollment( ! Client::start( $second_local, str_repeat( 'f', 32 ), $second_secret, $server ), 'Cannot overwrite scheduled binding' );
	check_enrollment( $requests === $GLOBALS['fixture_requests'] && $scheduled === wp_next_scheduled( Client::CRON_HOOK ), 'No duplicate HTTP or cron event' );
	$GLOBALS['fixture_cron'] = true;
	$GLOBALS['fixture_admin'] = false;
	wp_clear_scheduled_hook( Client::CRON_HOOK ); // Core consumed the due single event.
	$GLOBALS['fixture_ssl'] = false;
	Client::tick();
	check_enrollment( $requests === $GLOBALS['fixture_requests'], 'No polling without HTTPS even from cron' );
	$GLOBALS['fixture_ssl'] = true;
	Client::tick();
	check_enrollment( $requests + 1 === $GLOBALS['fixture_requests'], 'Cron uses same signed client without administrator session' );
	check_enrollment( false !== wp_next_scheduled( Client::CRON_HOOK ), 'Cron schedules exactly one successor before polling' );
	$GLOBALS['fixture_owner'] = false;
	Client::tick();
	check_enrollment( $requests + 1 === $GLOBALS['fixture_requests'], 'Removed administrator blocks future poll' );
	check_enrollment( false === wp_next_scheduled( Client::CRON_HOOK ), 'Invalid local authorization unschedules processing' );
	check_enrollment( $binding === Client::saved_binding(), 'Retain exact binding for central revocation retry' );
	$GLOBALS['fixture_owner'] = true;
	$GLOBALS['fixture_admin'] = true;
	check_enrollment( Client::stop() && false === get_option( Client::OPTION, false ), 'Lifecycle cleanup removes schedule and state' );
	echo "PASS: native outbound cron lifecycle and owner authorization\n";
	$GLOBALS['fixture_site'] = 'https://second.example.org/path';
	check_enrollment( '' === Authorization::origin(), 'Non-root site denied' );
	echo "PASS: outbound enrollment signer, independent origins\n";
}
