<?php
/**
 * Signed native management operations on the existing outbound connection.
 *
 * @package WordPressConnector
 */

declare( strict_types=1 );

namespace Webactueel\WordPressConnector\Security;

use Throwable;
use Webactueel\WordPressConnector\Runtime\Registry;
use Webactueel\WordPressConnector\Runtime\Request;
use Webactueel\WordPressConnector\Runtime\Runner;

/** Bounded native inventory and explicitly supported management writes. */
final class OutboundManagementRead {
	public const ACTIONS = array( 'connector.actions', 'plugin.list', 'theme.list', OutboundManagementWrite::ACTION );
	private const DOMAIN = 'webactueel/wordpress-outbound-management-read/v1';

	/**
	 * Check a protocol identifier without coercion.
	 *
	 * @param mixed $value Input.
	 * @param int   $length Exact length.
	 * @return bool
	 */
	private static function hex( $value, int $length = 32 ): bool {
		return is_string( $value ) && strlen( $value ) === $length && 1 === preg_match( '/^[a-f0-9]+\z/', $value );
	}

	/**
	 * Gather only explicitly approved and currently eligible supported actions.
	 *
	 * @param Registry $registry Installed registry.
	 * @return array
	 */
	private static function active( Registry $registry ): array {
		$grants  = array();
		$catalog = $registry->catalog();
		foreach ( self::ACTIONS as $action ) {
			$descriptor = $catalog[ $action ] ?? null;
			if ( ! is_array( $descriptor ) || ( OutboundManagementWrite::ACTION === $action ) !== $descriptor['mutation'] || $descriptor['sensitive'] || $descriptor['system_update'] ) {
				continue;
			}
			$grant = OutboundManagementAuthorization::authorization( $registry, $action );
			if ( null !== $grant ) {
				$grants[ $action ] = $grant;
			}
		}
		return $grants;
	}

	/**
	 * Send only signed, bounded messages to the fixed existing service.
	 *
	 * @param string $kind Message type.
	 * @param array  $scope Site binding.
	 * @param array  $fields Protocol fields.
	 * @param string $site_key Signing key.
	 * @return mixed
	 */
	private static function send( string $kind, array $scope, array $fields, string $site_key ) {
		if ( ! in_array( $kind, array( 'poll', 'result', 'revoke' ), true ) || 64 !== strlen( $site_key ) ) {
			return null;
		}
		$body = wp_json_encode( $scope + $fields + array( 'ts' => time() ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $body ) || strlen( $body ) > ( 'result' === $kind ? 67584 : 2048 ) ) {
			return null;
		}
		$proof = sodium_bin2base64( sodium_crypto_sign_detached( self::DOMAIN . "\n" . $kind . "\n" . $body, $site_key ), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING );
		return wp_safe_remote_post(
			OutboundReadProtocol::audience() . '/wordpress/outbound/management-read/' . $kind,
			array(
				'headers'             => array(
					'Content-Type'        => 'application/json',
					'X-WP-Read-Binding'   => $scope['grant'],
					'X-WP-Read-Signature' => $proof,
				),
				'body'                => $body,
				'redirection'         => 0,
				'sslverify'           => true,
				'timeout'             => 5,
				'limit_response_size' => 2048,
			)
		);
	}

	/**
	 * Verify the exact signed read lease and originating poll.
	 *
	 * @param array  $scope Binding.
	 * @param array  $grants Local approvals.
	 * @param string $nonce Fresh poll nonce.
	 * @param string $body Response body.
	 * @param string $proof Response signature.
	 * @param string $server_key Pinned public key.
	 * @return array|null
	 */
	public static function verify_job( array $scope, array $grants, string $nonce, string $body, string $proof, string $server_key ): ?array {
		if ( strlen( $body ) > 2048 || 32 !== strlen( $server_key ) || ! self::hex( $nonce ) ||
			1 !== preg_match( '/^[A-Za-z0-9_-]{86}\z/', $proof ) ) {
			return null;
		}
		try {
			$signature = sodium_base642bin( $proof, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING );
			if ( sodium_bin2base64( $signature, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING ) !== $proof ||
				! sodium_crypto_sign_verify_detached( $signature, self::DOMAIN . "\njob\n" . $body, $server_key ) ) {
				return null;
			}
			$job  = json_decode( $body, true, 12, JSON_THROW_ON_ERROR );
			$keys = array( 'aud', 'site', 'grant', 'nonce', 'epoch', 'job', 'lease', 'exp', 'action' );
			if ( is_array( $job ) && OutboundManagementWrite::ACTION === ( $job['action'] ?? null ) ) {
				$keys[] = 'payload';
				if ( ! OutboundManagementWrite::valid_payload( $job['payload'] ?? null ) ) {
					return null;
				}
			}
			if ( ! is_array( $job ) || count( $keys ) !== count( $job ) || array_diff( $keys, array_keys( $job ) ) ||
				$job['aud'] !== $scope['aud'] || $job['site'] !== $scope['site'] || $job['grant'] !== $scope['grant'] ||
				$job['nonce'] !== $nonce || ! self::hex( $job['epoch'], 64 ) || ! self::hex( $job['job'] ) || ! self::hex( $job['lease'] ) ||
				! is_int( $job['exp'] ) || $job['exp'] <= time() || $job['exp'] > time() + 30 ||
				! is_string( $job['action'] ) || ! in_array( $job['action'], self::ACTIONS, true ) ||
				! isset( $grants[ $job['action'] ] ) || $grants[ $job['action'] ]['epoch'] !== $job['epoch'] ||
				$job['exp'] > $grants[ $job['action'] ]['expires_at'] ) {
				return null;
			}
			return $job;
		} catch ( Throwable $error ) {
			return null;
		}
	}

	/**
	 * Accept only small, clean text metadata.
	 *
	 * @param mixed $value Input.
	 * @param int   $max Maximum bytes.
	 * @return bool
	 */
	private static function text( $value, int $max ): bool {
		return is_string( $value ) && strlen( $value ) <= $max && 0 === preg_match( '/[\x00-\x1f\x7f]/', $value );
	}

	/**
	 * Project registered action metadata or native inventory results.
	 * Never return arbitrary adapter data, provider URLs or private options.
	 *
	 * @param Registry $registry Current registry.
	 * @param string   $action Exact inventory action.
	 * @param array    $data Native result.
	 * @return array|null
	 */
	private static function project( Registry $registry, string $action, array $data ): ?array {
		$items = array();
		if ( 'connector.actions' === $action ) {
			if ( ! is_array( $data['actions'] ?? null ) ) {
				return null;
			}
			$active = self::active( $registry );
			foreach ( $registry->catalog() as $name => $descriptor ) {
				$items[] = array(
					'name'                => $name,
					'mutation'            => $descriptor['mutation'],
					'privileged'          => $descriptor['privileged'],
					'sensitive'           => $descriptor['sensitive'],
					'system_update'       => $descriptor['system_update'],
					'capability'          => $descriptor['capability'],
					'transport_supported' => in_array( $name, self::ACTIONS, true ),
					'approved'            => isset( $active[ $name ] ),
				);
			}
			if ( count( $items ) > 600 ) {
				return null;
			}
		} else {
			$key = 'plugin.list' === $action ? 'plugins' : 'themes';
			$id  = 'plugin.list' === $action ? 'file' : 'stylesheet';
			if ( ! is_array( $data[ $key ] ?? null ) || count( $data[ $key ] ) > 300 ) {
				return null;
			}
			foreach ( $data[ $key ] as $item ) {
				if ( ! is_array( $item ) || ! self::text( $item[ $id ] ?? null, 240 ) || '' === $item[ $id ] ||
					! self::text( $item['name'] ?? null, 240 ) || ! self::text( $item['version'] ?? null, 100 ) ||
					! is_bool( $item['active'] ?? null ) || ! array_key_exists( 'update_available', $item ) ||
					( null !== $item['update_available'] && ! is_bool( $item['update_available'] ) ) ||
					! array_key_exists( 'available_version', $item ) ||
					( null !== $item['available_version'] && ! self::text( $item['available_version'], 100 ) ) ) {
					return null;
				}
				$items[] = array(
					'id'                => $item[ $id ],
					'name'              => $item['name'],
					'version'           => $item['version'],
					'active'            => $item['active'],
					'update_available'  => $item['update_available'],
					'available_version' => $item['available_version'],
				);
			}
		}
		$out = array( 'items' => $items );
		$raw = wp_json_encode( $out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		return is_string( $raw ) && strlen( $raw ) <= 65536 ? $out : null;
	}

	/**
	 * Use the existing scheduled connection to execute one signed read lease.
	 *
	 * @param Registry $registry Current action registry.
	 * @param Runner   $runner Current native runner.
	 */
	public static function tick( Registry $registry, Runner $runner ): void {
		if ( ! wp_doing_cron() || ! OutboundReadClient::setup_available() ) {
			return;
		}
		list( $site_key, $server_key ) = OutboundReadClient::configured_keys();
		$binding                       = OutboundReadClient::scheduled_binding( $site_key, $server_key );
		if ( ! self::hex( $binding ) || 64 !== strlen( $site_key ) || 32 !== strlen( $server_key ) ) {
			return;
		}
		$scope  = array(
			'aud'   => OutboundReadProtocol::audience(),
			'site'  => OutboundLocalAuthorization::origin(),
			'grant' => $binding,
		);
		$grants = self::active( $registry );
		try {
			if ( ! $grants ) {
				$epoch = OutboundManagementAuthorization::revocation_epoch();
				if ( self::hex( $epoch, 64 ) ) {
					self::send(
						'revoke',
						$scope,
						array(
							'nonce' => bin2hex( random_bytes( 16 ) ),
							'epoch' => $epoch,
						),
						$site_key
					);
				}
				return;
			}
			$first = reset( $grants );
			$nonce = bin2hex( random_bytes( 16 ) );
			$reply = self::send(
				'poll',
				$scope,
				array(
					'nonce'       => $nonce,
					'epoch'       => $first['epoch'],
					'consent_exp' => $first['expires_at'],
					'actions'     => array_keys( $grants ),
				),
				$site_key
			);
			if ( ! is_array( $reply ) || 200 !== wp_remote_retrieve_response_code( $reply ) ||
				'application/json' !== wp_remote_retrieve_header( $reply, 'content-type' ) ) {
				return;
			}
			$body  = wp_remote_retrieve_body( $reply );
			$proof = wp_remote_retrieve_header( $reply, 'x-wp-read-signature' );
			if ( ! is_string( $body ) || ! is_string( $proof ) ) {
				return;
			}
			$job = self::verify_job( $scope, $grants, $nonce, $body, $proof, $server_key );
			if ( null === $job ) {
				return;
			}
			$grant = $grants[ $job['action'] ];
			$prior = get_current_user_id();
			try {
				wp_set_current_user( $grant['owner'] );
				if ( get_current_user_id() !== $grant['owner'] || OutboundManagementAuthorization::authorization( $registry, $job['action'] ) !== $grant ||
					$job['exp'] <= time() ) {
					return;
				}
				$active = self::active( $registry );
				if ( ( $active[ $job['action'] ] ?? null ) !== $grant ) {
					return;
				}
				if ( OutboundManagementWrite::ACTION === $job['action'] ) {
					$data = OutboundManagementWrite::execute( $registry, $runner, $job, $grant );
				} else {
					$id     = 'management-read-' . $job['job'];
					$result = $runner->run(
						Request::fromArray(
							array(
								'version'    => 1,
								'request_id' => $id,
								'action'     => $job['action'],
								'payload'    => array(),
								'dry_run'    => true,
								'confirm'    => false,
							)
						)
					);
					if ( true !== ( $result['ok'] ?? false ) || ( $result['request_id'] ?? null ) !== $id ||
						( $result['action'] ?? null ) !== $job['action'] || true !== ( $result['dry_run'] ?? null ) ||
						! is_array( $result['data'] ?? null ) ) {
						return;
					}
					$data = self::project( $registry, $job['action'], $result['data'] );
				}
			} finally {
				wp_set_current_user( $prior );
			}
			if ( null === $data || ( OutboundManagementWrite::ACTION !== $job['action'] && $job['exp'] <= time() ) || OutboundManagementAuthorization::authorization( $registry, $job['action'] ) !== $grant ) {
				return;
			}
			self::send(
				'result',
				$scope,
				array(
					'nonce'  => bin2hex( random_bytes( 16 ) ),
					'epoch'  => $job['epoch'],
					'job'    => $job['job'],
					'lease'  => $job['lease'],
					'action' => $job['action'],
					'data'   => $data,
				),
				$site_key
			);
		} catch ( Throwable $error ) {
			// Fail closed. Never report an unverified read as completed.
			return;
		}
	}

	/**
	 * Revoke local permission first and separately acknowledge central retirement.
	 * Caller must have authenticated the native administrator and form nonce.
	 *
	 * @return string Fixed non-secret outcome.
	 */
	public static function revoke(): string {
		$epoch = OutboundManagementAuthorization::revocation_epoch();
		if ( ! OutboundManagementAuthorization::revoke() ) {
			return 'unconfirmed';
		}
		if ( ! self::hex( $epoch, 64 ) ) {
			return 'local_revoked';
		}
		try {
			list( $site_key, $server_key ) = OutboundReadClient::configured_keys();
			$binding                       = OutboundReadClient::scheduled_binding( $site_key, $server_key );
			if ( ! self::hex( $binding ) ) {
				return 'local_revoked';
			}
			$reply = self::send(
				'revoke',
				array(
					'aud'   => OutboundReadProtocol::audience(),
					'site'  => OutboundLocalAuthorization::origin(),
					'grant' => $binding,
				),
				array(
					'nonce' => bin2hex( random_bytes( 16 ) ),
					'epoch' => $epoch,
				),
				$site_key
			);
			return is_array( $reply ) && 204 === wp_remote_retrieve_response_code( $reply ) ? 'revoked' : 'local_revoked';
		} catch ( Throwable $error ) {
			return 'local_revoked';
		}
	}
}
