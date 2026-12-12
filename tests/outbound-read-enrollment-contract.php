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

	require __DIR__ . '/../plugin/wordpressconnector/includes/Security/class-outboundreadprotocol.php';
	require __DIR__ . '/../plugin/wordpressconnector/includes/Security/class-outboundreadenrollment.php';
	require __DIR__ . '/../plugin/wordpressconnector/includes/Security/class-outboundlocalauthorization.php';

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
	$GLOBALS['fixture_site'] = 'https://second.example.org/path';
	check_enrollment( '' === Authorization::origin(), 'Non-root site denied' );
	echo "PASS: outbound enrollment signer, independent origins\n";
}
