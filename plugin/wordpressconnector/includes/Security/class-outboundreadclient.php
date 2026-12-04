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
 * This class registers no hooks. Call only with an enrollment created by
 * trusted administrator-approved provisioning, never with HTTP input.
 */
final class OutboundReadClient {
	private const SITE        = 'https://andrewbaeten.nl';
	private const POLL_PATH   = '/wordpress/outbound/read/poll';
	private const RESULT_PATH = '/wordpress/outbound/read/result';

	/**
	 * Run a single, synchronous poll/read/submit cycle.
	 *
	 * @param string $native_grant Local native OAuth grant identifier (never sent).
	 * @param string $binding Site-scoped central enrollment identifier.
	 * @param string $site_key Site signing secret bytes.
	 * @param string $server_key Pinned central signing public key bytes.
	 * @return string A non-sensitive status only.
	 */
	public static function run( string $native_grant, string $binding, string $site_key, string $server_key ): string {
		if ( ! defined( 'WPCONNECTOR_OUTBOUND_READ_ENABLED' ) || true !== constant( 'WPCONNECTOR_OUTBOUND_READ_ENABLED' ) ||
			strlen( $site_key ) !== 64 || strlen( $server_key ) !== 32 || 1 !== preg_match( '/^[a-f0-9]{32}$/D', $binding ) ||
			! NativeOAuthServer::outbound_grant_active( $native_grant, self::SITE ) ) {
			return 'disabled';
		}
		$scope = array(
			'aud'   => OutboundReadProtocol::AUDIENCE,
			'site'  => self::SITE,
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
			if ( null === $job || ! NativeOAuthServer::outbound_grant_active( $native_grant, self::SITE ) ) {
				return 'unavailable';
			}
			// Reuse only the registered semantics for this empty-payload read.
			$identity = ( new SiteIdentityAdapter() )->inspect();
			if ( $job['exp'] <= time() || ! NativeOAuthServer::outbound_grant_active( $native_grant, self::SITE ) ) {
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
			if ( null === $result || ! NativeOAuthServer::outbound_grant_active( $native_grant, self::SITE ) ) {
				return 'unavailable';
			}
			$submitted = self::send( self::RESULT_PATH, $binding, $result );
			return ! is_wp_error( $submitted ) && 204 === wp_remote_retrieve_response_code( $submitted ) ? 'submitted' : 'unavailable';
		} catch ( Throwable $error ) {
			return 'unavailable';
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
