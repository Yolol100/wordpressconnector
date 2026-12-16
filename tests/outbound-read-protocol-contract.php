<?php
/**
 * Contract for the disabled site-originated WordPress read envelope.
 *
 * @package WordPressConnector
 */

declare(strict_types=1);

use Webactueel\WordPressConnector\Security\OutboundReadProtocol as Protocol;

if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $value, $flags = 0 ) {
		return json_encode( $value, $flags );
	}
}

require_once __DIR__ . '/../plugin/wordpressconnector/includes/Security/class-outboundreadprotocol.php';

function assert_outbound_read( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

$now = 1720000000;
$scope = array( 'aud' => Protocol::audience(), 'site' => 'https://first.example.org', 'grant' => str_repeat( '1', 32 ) );
$nonce = str_repeat( '2', 32 );
if ( ! function_exists( 'sodium_crypto_sign_keypair' ) ) {
	assert_outbound_read( null === Protocol::sign_site_message( $scope, 'poll', array( 'nonce' => $nonce ), str_repeat( 'z', 64 ), $now ), 'no sodium must fail closed' );
	echo "PASS: fail closed without Sodium\n";
	exit( 0 );
}
$keypair = sodium_crypto_sign_keypair();
$key     = sodium_crypto_sign_secretkey( $keypair );
$pub     = sodium_crypto_sign_publickey( $keypair );
$job     = $scope + array(
	'nonce'  => $nonce,
	'job'    => str_repeat( '3', 32 ),
	'lease'  => str_repeat( '4', 32 ),
	'exp'    => $now + 30,
	'action' => Protocol::ACTION,
);
$sign_job = static function ( array $payload ) use ( $key ): array {
	$body  = json_encode( $payload, JSON_UNESCAPED_SLASHES );
	$proof = sodium_crypto_sign_detached( "webactueel/wordpress-outbound-read/v1\njob\n" . $body, $key );
	return array( $body, rtrim( strtr( base64_encode( $proof ), '+/', '-_' ), '=' ) );
};
list( $body, $proof ) = $sign_job( $job );
assert_outbound_read( Protocol::verify_job( $scope, $nonce, $body, $proof, $pub, $now ) === $job, 'accept correct job' );
assert_outbound_read( null === Protocol::verify_job( $scope, $nonce, $body . ' ', $proof, $pub, $now ), 'reject tamper' );
assert_outbound_read( null === Protocol::verify_job( $scope, $nonce, $body, $proof, $pub, $now + 30 ), 'reject expired job' );
assert_outbound_read( null === Protocol::verify_job( $scope, str_repeat( 'a', 32 ), $body, $proof, $pub, $now ), 'require original poll nonce' );
list( $write, $write_proof ) = $sign_job( array_replace( $job, array( 'action' => 'site.update' ) ) );
assert_outbound_read( null === Protocol::verify_job( $scope, $nonce, $write, $write_proof, $pub, $now ), 'no write even when signed' );
$poll = Protocol::sign_site_message( $scope, 'poll', array( 'nonce' => $nonce ), $key, $now );
assert_outbound_read( is_array( $poll ) && isset( $poll['signature'] ), 'valid signed poll' );
assert_outbound_read( null === Protocol::sign_site_message( $scope, 'poll', array( 'nonce' => $nonce, 'url' => 'https://example.org' ), $key, $now ), 'reject extra fields' );

$target = str_repeat( '3', 32 );
$wake = $scope + array( 'channel' => 'identity', 'job' => $target, 'exp' => $now + 20 );
$sign_wake = static function ( array $payload ) use ( $key ): array {
	$body = json_encode( $payload, JSON_UNESCAPED_SLASHES );
	$proof = sodium_crypto_sign_detached( "webactueel/wordpress-outbound-read/v1\nwake\n" . $body, $key );
	return array( $body, rtrim( strtr( base64_encode( $proof ), '+/', '-_' ), '=' ) );
};
list( $wake_body, $wake_proof ) = $sign_wake( $wake );
assert_outbound_read( $wake === Protocol::verify_wake( $scope, $wake_body, $wake_proof, $pub, $now ), 'correct targeted wake' );
assert_outbound_read( null === Protocol::verify_wake( $scope, $wake_body, $wake_proof, $pub, $now + 20 ), 'expired wake denied' );
assert_outbound_read( null === Protocol::verify_wake( $scope, $wake_body . ' ', $wake_proof, $pub, $now ), 'tampered wake denied' );
assert_outbound_read( null === Protocol::verify_wake( array_replace( $scope, array( 'site' => 'https://second.example.org' ) ), $wake_body, $wake_proof, $pub, $now ), 'cross-site wake denied' );
assert_outbound_read( null === Protocol::verify_wake( array_replace( $scope, array( 'grant' => str_repeat( '9', 32 ) ) ), $wake_body, $wake_proof, $pub, $now ), 'revoked or replaced binding denied' );
foreach ( array( array( 'action' => 'site.update' ), array( 'job' => null ), array( 'channel' => 'execute' ), array( 'exp' => $now + 21 ) ) as $bad ) {
	list( $bad_body, $bad_proof ) = $sign_wake( array_replace( $wake, $bad ) );
	assert_outbound_read( null === Protocol::verify_wake( $scope, $bad_body, $bad_proof, $pub, $now ), 'reject invalid signed wake' );
}
$refresh = array_replace( $wake, array( 'channel' => 'refresh', 'job' => null ) );
list( $refresh_body, $refresh_proof ) = $sign_wake( $refresh );
assert_outbound_read( $refresh === Protocol::verify_wake( $scope, $refresh_body, $refresh_proof, $pub, $now ), 'allow refresh without leasing' );
assert_outbound_read( is_array( Protocol::sign_site_message( $scope, 'poll', array( 'nonce' => $nonce, 'target' => $target ), $key, $now ) ), 'targeted poll signed' );
assert_outbound_read( null === Protocol::sign_site_message( $scope, 'poll', array( 'nonce' => $nonce, 'target' => 'bad' ), $key, $now ), 'invalid target denied' );
assert_outbound_read( null === Protocol::sign_site_message( $scope, 'revoke', array( 'nonce' => $nonce, 'target' => $target ), $key, $now ), 'target not permitted on revoke' );
echo "PASS: outbound read protocol contract and signed wake\n";
