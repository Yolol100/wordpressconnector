<?php
/**
 * Contracts for the disabled outbound registration signer.
 *
 * @package WordPressConnector
 */

declare(strict_types=1);

namespace Webactueel\WordPressConnector\Security {
	final class NativeOAuthServer {
		public static function outbound_grant_active( string $id, string $origin ): bool {
			return 'fixture-native-grant' === $id && 'https://andrewbaeten.nl' === $origin && $GLOBALS['fixture_grant'];
		}
	}
}

namespace {
	use Webactueel\WordPressConnector\Security\OutboundReadEnrollment;
	use Webactueel\WordPressConnector\Security\OutboundReadProtocol;

	require __DIR__ . '/../plugin/wordpressconnector/includes/Security/class-outboundreadprotocol.php';
	require __DIR__ . '/../plugin/wordpressconnector/includes/Security/class-outboundreadenrollment.php';

	function is_admin(): bool {
		return $GLOBALS['fixture_admin'];
	}

	function current_user_can( $cap ): bool {
		return 'manage_options' === $cap && $GLOBALS['fixture_admin'];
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
	$GLOBALS['fixture_grant'] = true;
	$site_keys   = sodium_crypto_sign_keypair();
	$site_secret = sodium_crypto_sign_secretkey( $site_keys );
	$site_public = sodium_crypto_sign_publickey( $site_keys );
	$server      = sodium_crypto_sign_publickey( sodium_crypto_sign_keypair() );
	$claim       = array(
		'id'                => str_repeat( 'a', 32 ),
		'challenge'         => str_repeat( 'b', 64 ),
		'expires_at'        => time() + 120,
		'origin'            => 'https://andrewbaeten.nl',
		'audience'          => OutboundReadProtocol::AUDIENCE,
		'server_public_key' => sodium_bin2base64( $server, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING ),
	);
	$native = 'fixture-native-grant';
	check_enrollment( null === OutboundReadEnrollment::proof( $claim, $native, $site_secret, $server ), 'Disabled by default' );
	define( 'WPCONNECTOR_OUTBOUND_READ_ENABLED', true );
	$proof = OutboundReadEnrollment::proof( $claim, $native, $site_secret, $server );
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
		check_enrollment( null === OutboundReadEnrollment::proof( array_replace( $claim, $patch ), $native, $site_secret, $server ), 'Wrong claims denied' );
	}
	$GLOBALS['fixture_admin'] = false;
	check_enrollment( null === OutboundReadEnrollment::proof( $claim, $native, $site_secret, $server ), 'Requires administrator' );
	$GLOBALS['fixture_admin'] = true;
	$GLOBALS['fixture_grant'] = false;
	check_enrollment( null === OutboundReadEnrollment::proof( $claim, $native, $site_secret, $server ), 'Revoked native grant denied' );
	echo "PASS: outbound enrollment signer\n";
}
