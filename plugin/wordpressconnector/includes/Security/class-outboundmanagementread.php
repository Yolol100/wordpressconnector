<?php
/**
 * Signed native management operations on the existing outbound connection.
 *
 * @package WordPressConnector
 */

declare( strict_types=1 );

namespace Webactueel\WordPressConnector\Security;

use Throwable;
use Webactueel\WordPressConnector\Adapters\RecoveryPointProvider;
use Webactueel\WordPressConnector\Runtime\Registry;
use Webactueel\WordPressConnector\Runtime\Request;
use Webactueel\WordPressConnector\Runtime\Runner;

/** Bounded native inventory and explicitly supported management writes. */
final class OutboundManagementRead {
	public const ACTIONS = array( 'connector.actions', 'plugin.list', 'theme.list', 'connector.discover', 'filesystem.inspect', 'post.list', 'acf.field_groups', 'woocommerce.product.list', OutboundManagementWrite::ACTION );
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
		// The owner grant is the source of truth. Inventory actions and all
		// explicitly selected native actions share the same signed poll.
		return OutboundManagementAuthorization::approved_actions( $registry );
	}

	/**
	 * Whether the approved installed action descriptors contain a real mutation.
	 *
	 * @param Registry $registry Installed registry.
	 * @param array    $grants Approved action descriptors.
	 * @return bool
	 */
	private static function has_write_actions( Registry $registry, array $grants ): bool {
		foreach ( array_keys( $grants ) as $name ) {
			if ( 'connector.batch' !== $name && true === ( $registry->descriptor( $name )['mutation'] ?? false ) ) {
				return true;
			}
		}
		return false;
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
		if ( ! in_array( $kind, array( 'poll', 'announce', 'connect', 'result', 'revoke' ), true ) || 64 !== strlen( $site_key ) ) {
			return null;
		}
		$body = wp_json_encode( $scope + $fields + array( 'ts' => time() ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $body ) || strlen( $body ) > ( 'result' === $kind ? 264192 : ( in_array( $kind, array( 'poll', 'announce', 'connect' ), true ) ? 32768 : 2048 ) ) ) {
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
				'limit_response_size' => 'poll' === $kind ? 264192 : 2048,
			)
		);
	}

	/**
	 * Immediately synchronize an existing owner-approved profile.
	 * This signed announcement can never claim a job or invoke Runner.
	 * Normal cron remains responsible for subsequent work and retry.
	 *
	 * @param Registry $registry Actual installed registry.
	 * @param bool     $connect Require a binding-specific central write receipt.
	 * @return bool Whether the central service acknowledged the current grant.
	 */
	public static function synchronize( Registry $registry, bool $connect = false ): bool {
		if ( ! is_admin() || ! current_user_can( 'manage_options' ) || ! OutboundReadClient::setup_available() ) {
			return false;
		}
		return self::announce( $registry, $connect );
	}

	/**
	 * Send only the existing local grant; this operation never claims a job.
	 *
	 * @param Registry $registry Installed registry.
	 * @param bool     $connect Existing explicit admin connection path.
	 * @return bool
	 */
	private static function announce( Registry $registry, bool $connect ): bool {
		list( $site_key, $server_key ) = OutboundReadClient::configured_keys();
		$binding                       = OutboundReadClient::scheduled_binding( $site_key, $server_key );
		$grants                        = self::active( $registry );
		if ( ! $grants || ! self::hex( $binding ) || 64 !== strlen( $site_key ) || 32 !== strlen( $server_key ) ) {
			return false;
		}
		$first = reset( $grants );
		try {
			$reply = self::send(
				$connect ? 'connect' : 'announce',
				array(
					'aud'   => OutboundReadProtocol::audience(),
					'site'  => OutboundLocalAuthorization::origin(),
					'grant' => $binding,
				),
				array(
					'nonce'             => bin2hex( random_bytes( 16 ) ),
					'epoch'             => $first['epoch'],
					'consent_exp'       => $first['expires_at'],
					'actions'           => array_keys( $grants ),
					'has_write_actions' => self::has_write_actions( $registry, $grants ),
				),
				$site_key
			);
			return is_array( $reply ) && 204 === wp_remote_retrieve_response_code( $reply ) &&
				( ! $connect || hash_equals( $binding . '.' . $first['epoch'], (string) wp_remote_retrieve_header( $reply, 'x-wp-grant' ) ) ) &&
				self::active( $registry ) === $grants;
		} catch ( Throwable $error ) {
			return false;
		}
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
		if ( strlen( $body ) > 264192 || 32 !== strlen( $server_key ) || ! self::hex( $nonce ) ||
			1 !== preg_match( '/^[A-Za-z0-9_-]{86}\z/', $proof ) ) {
			return null;
		}
		try {
			$signature = sodium_base642bin( $proof, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING );
			if ( sodium_bin2base64( $signature, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING ) !== $proof ||
				! sodium_crypto_sign_verify_detached( $signature, self::DOMAIN . "\njob\n" . $body, $server_key ) ) {
				return null;
			}
			$job = json_decode( $body, true, 64, JSON_THROW_ON_ERROR );
			if ( ! is_array( $job ) || ( 'connector.batch' !== ( $job['action'] ?? null ) && strlen( $body ) > 2048 ) ) {
				return null;
			}
			$keys = array( 'aud', 'site', 'grant', 'nonce', 'epoch', 'job', 'lease', 'exp', 'action' );
			if ( is_array( $job ) && OutboundManagementWrite::ACTION === ( $job['action'] ?? null ) ) {
				$keys[] = 'payload';
				if ( ! OutboundManagementWrite::valid_payload( $job['payload'] ?? null ) ) {
					return null;
				}
			} elseif ( is_array( $job ) && 'connector.batch' === ( $job['action'] ?? null ) ) {
				$keys[] = 'mode';
				$keys[] = 'confirm';
				$keys[] = 'payload';
				if ( array_key_exists( 'rollback_of', $job ) ) {
					$keys[] = 'rollback_of';

					$payload  = $job['payload'] ?? null;
					$action   = $payload['operations'][0]['action'] ?? null;
					$expected = array(
						'operations' => array(
							array(
								'action'  => $action,
								'payload' => array(),
							),
						),
					);
					if ( ! self::hex( $job['rollback_of'] ) || 'apply' !== ( $job['mode'] ?? null ) ||
						true !== ( $job['confirm'] ?? null ) || ! is_string( $action ) ||
						! isset( Policy::MANAGEMENT_RESTORE_ACTIONS[ $action ] ) ||
						$expected !== $payload ) {
						return null;
					}
				}
				if ( array_key_exists( 'direct_control', $job ) ) {
					$keys[] = 'direct_control';
					if ( isset( $job['rollback_of'] ) || ! self::valid_direct_control( $job, $grants ) ) {
						return null;
					}
				}
				if ( ! in_array( $job['mode'] ?? null, array( 'preview', 'apply' ), true ) ||
					! is_bool( $job['confirm'] ?? null ) || ( 'apply' === $job['mode'] && ! $job['confirm'] ) ||
					( ! isset( $job['direct_control'] ) && ! self::valid_execution_payload( $job['payload'] ?? null, $job['mode'], $grants ) ) ) {
					return null;
				}
			}
			if ( ! is_array( $job ) || count( $keys ) !== count( $job ) || array_diff( $keys, array_keys( $job ) ) ||
				$job['aud'] !== $scope['aud'] || $job['site'] !== $scope['site'] || $job['grant'] !== $scope['grant'] ||
				$job['nonce'] !== $nonce || ! self::hex( $job['epoch'], 64 ) || ! self::hex( $job['job'] ) || ! self::hex( $job['lease'] ) ||
				! is_int( $job['exp'] ) || $job['exp'] <= time() || $job['exp'] > time() + ( isset( $job['direct_control'] ) && 'apply' === $job['mode'] ? 305 : 30 ) ||
				! is_string( $job['action'] ) || ( ! in_array( $job['action'], self::ACTIONS, true ) && 'connector.batch' !== $job['action'] ) ||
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
	 * Return only the explicit dedicated control identifiers.
	 *
	 * @param mixed $key Dedicated route key.
	 * @return array|null
	 */
	private static function direct_control( $key ): ?array {
		if ( 'core_control' === $key ) {
			return array( 'kind' => 'core', 'action' => 'core.update', 'target_action' => 'core.update' );
		}
		if ( ! is_string( $key ) || 1 !== preg_match( '/^(plugin|theme)_(issue|verify|update|restore)_control\z/', $key, $match ) ) {
			return null;
		}
		return array( 'kind' => $match[2], 'type' => $match[1], 'action' => 'update' === $match[2] ? $match[1] . '.update' : 'recovery.' . $match[2], 'target_action' => $match[1] . '.update' );
	}

	/**
	 * Validate the signed typed control and every local grant under the same owner epoch.
	 *
	 * @param array $job Signed work lease.
	 * @param array $grants Current local owner grants.
	 * @return bool
	 */
	private static function valid_direct_control( array $job, array $grants ): bool {
		$payload = $job['payload'] ?? null;
		$mode = $job['mode'] ?? null;
		$control = self::direct_control( $job['direct_control'] ?? null );
		if ( null === $control || true !== ( $job['confirm'] ?? null ) || ! in_array( $mode, array( 'preview', 'apply' ), true ) ||
			( 'verify' === $control['kind'] && 'apply' === $mode ) || ! is_array( $payload ) || array_keys( $payload ) !== array( 'operations' ) ||
			! is_array( $payload['operations'] ) || array_keys( $payload['operations'] ) !== array( 0 ) ) {
			return false;
		}
		$op = $payload['operations'][0];
		$expected_keys = 'preview' === $mode ? array( 'action', 'payload' ) : array( 'action', 'payload', 'expected_fingerprint' );
		if ( ! is_array( $op ) || count( $op ) !== count( $expected_keys ) || array_diff( $expected_keys, array_keys( $op ) ) ||
			! in_array( ( $op['action'] ?? null ), array( $control['action'] ), true ) || ! is_array( $op['payload'] ?? null ) ||
			( 'apply' === $mode && ! self::hex( $op['expected_fingerprint'] ?? null, 64 ) ) ) {
			return false;
		}
		$fields = $op['payload'];
		if ( 'core' === $control['kind'] ) {
			if ( array() !== $fields ) {
				return false;
			}
		} else {
			$keys = array( 'action', 'type', 'target' );
			if ( 'issue' !== $control['kind'] ) { $keys[] = 'recovery_id'; }
			if ( 'update' === $control['kind'] ) { $keys[] = 'expected_target_version'; }
			if ( count( $keys ) !== count( $fields ) || array_diff( $keys, array_keys( $fields ) ) ||
				! in_array( ( $fields['action'] ?? null ), array( $control['target_action'] ), true ) || ! in_array( ( $fields['type'] ?? null ), array( $control['type'] ), true ) ||
				! is_string( $fields['target'] ?? null ) || strlen( $fields['target'] ) > 160 ||
				1 !== preg_match( 'plugin' === $control['type'] ? '/^[A-Za-z0-9_-]+\/[A-Za-z0-9._-]+\.php\z/' : '/^[A-Za-z0-9_-]+\z/', $fields['target'] ) ||
				( 'issue' !== $control['kind'] && ! self::hex( $fields['recovery_id'] ?? null ) ) ||
				( 'update' === $control['kind'] && ( ! is_string( $fields['expected_target_version'] ?? null ) || 1 !== preg_match( '/^[0-9][0-9A-Za-z.+-]{0,79}\z/', $fields['expected_target_version'] ) ) ) ) {
				return false;
			}
		}
		$batch = $grants['connector.batch'] ?? null;
		if ( ! is_array( $batch ) || ! is_int( $batch['owner'] ?? null ) || $batch['owner'] < 1 ) {
			return false;
		}
		foreach ( array( 'connector.batch', $control['action'], $control['target_action'] ) as $action ) {
			$grant = $grants[ $action ] ?? null;
			if ( ! is_array( $grant ) || ! in_array( ( $grant['epoch'] ?? null ), array( ( $job['epoch'] ?? null ) ), true ) || ! in_array( ( $grant['owner'] ?? null ), array( $batch['owner'] ), true ) ||
				! is_int( $grant['expires_at'] ?? null ) || ( $job['exp'] ?? PHP_INT_MAX ) > $grant['expires_at'] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Validate the bounded generic batch envelope before it reaches Runner.
	 * Every leaf must be independently selected in the same local owner epoch.
	 *
	 * @param mixed  $payload Signed batch payload.
	 * @param string $mode Preview or apply.
	 * @param array  $grants Current owner grants.
	 * @return bool
	 */
	private static function valid_execution_payload( $payload, string $mode, array $grants ): bool {
		if ( ! is_array( $payload ) || 1 !== count( $payload ) || ! isset( $payload['operations'] ) ||
			! is_array( $payload['operations'] ) || ! $payload['operations'] ||
			count( $payload['operations'] ) > 25 || array_values( $payload['operations'] ) !== $payload['operations'] ||
			strlen( (string) wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) > 262144 ) {
			return false;
		}
		foreach ( $payload['operations'] as $operation ) {
			if ( ! is_array( $operation ) || ! isset( $operation['action'], $operation['payload'] ) ||
				! is_string( $operation['action'] ) || ! is_array( $operation['payload'] ) ||
				array_diff( array_keys( $operation ), array( 'action', 'payload', 'expected_fingerprint', 'expected_state_token' ) ) ||
				in_array( $operation['action'], array( 'connector.batch', 'connector.read_batch', 'connector.rollback', 'connector.cleanup', 'wordpress.ability.execute', 'wordpress.ability.execute_approved', 'core.update', 'plugin.update', 'theme.update', 'recovery.issue', 'recovery.verify', 'recovery.restore', 'settings.restore', 'woocommerce.coupon.create', 'woocommerce.coupon.update' ), true ) ||
				! isset( $grants[ $operation['action'] ] ) ) {
				return false;
			}
			foreach ( array( 'expected_fingerprint', 'expected_state_token' ) as $key ) {
				if ( isset( $operation[ $key ] ) && ! self::hex( $operation[ $key ], 64 ) ) {
					return false;
				}
			}
		}
		return true;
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
	 * Fixed read-only queries. No remote-supplied native payload is accepted.
	 *
	 * @param string $action Registered inventory action.
	 * @return array
	 */
	private static function inventory_payload( string $action ): array {
		if ( 'post.list' === $action ) {
			return array(
				'post_type' => array( 'post', 'page' ),
				'status'    => 'publish',
				'per_page'  => 50,
				'page'      => 1,
			);
		}
		if ( 'woocommerce.product.list' === $action ) {
			return array(
				'status'   => 'publish',
				'per_page' => 50,
				'page'     => 1,
			);
		}
		return array();
	}

	/**
	 * Project only installed builder availability, not the complete discovery
	 * result, which can contain unrelated registered objects and metadata.
	 *
	 * @param array $data Native discovery result.
	 * @return array|null
	 */
	private static function builder_inventory( array $data ): ?array {
		$items = array();
		foreach ( array( 'gutenberg', 'elementor', 'elementor_pro', 'acf', 'woocommerce' ) as $name ) {
			$available = $data['builders'][ $name ] ?? null;
			$version   = $data['builders'][ $name . '_version' ] ?? null;
			if ( ! is_bool( $available ) || ( null !== $version && ! self::text( $version, 100 ) ) ) {
				return null;
			}
			$items[] = array(
				'name'      => $name,
				'available' => $available,
				'version'   => $version,
			);
		}
		return $items;
	}

	/**
	 * Report actual native filesystem prerequisites separately, without any
	 * absolute paths, file names, credentials, file content or write attempt.
	 *
	 * @param array $data Native filesystem inspection result.
	 * @return array|null
	 */
	private static function filesystem_inventory( array $data ): ?array {
		$limit = $data['read']['text_max_bytes'] ?? null;
		if ( ! is_bool( $data['write_gate'] ?? null ) || ! is_int( $limit ) || $limit < 1 || $limit > 1048576 ) {
			return null;
		}
		return array(
			array(
				'write_gate'         => $data['write_gate'],
				'text_max_bytes'     => $limit,
				'edit_themes'        => current_user_can( 'edit_themes' ),
				'edit_plugins'       => current_user_can( 'edit_plugins' ),
				'file_mod_allowed'   => function_exists( 'wp_is_file_mod_allowed' ) ? wp_is_file_mod_allowed( 'connector_filesystem' ) : null,
				'disallow_file_edit' => defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT,
			),
		);
	}

	/**
	 * Project published post/page and public catalogue-product identifiers.
	 * Exclude password-protected or hidden objects and all raw content.
	 *
	 * @param string $action Inventory action.
	 * @param array  $data Native read result.
	 * @return array|null
	 */
	private static function object_inventory( string $action, array $data ): ?array {
		$product = 'woocommerce.product.list' === $action;
		$list    = $data[ $product ? 'products' : 'items' ] ?? null;
		if ( ! is_array( $list ) || count( $list ) > 50 ) {
			return null;
		}
		$items = array();
		foreach ( $list as $item ) {
			if ( ! is_array( $item ) || ! is_int( $item['id'] ?? null ) || $item['id'] <= 0 ||
				'publish' !== ( $item['status'] ?? null ) || ! self::text( $item['slug'] ?? null, 240 ) ) {
				return null;
			}
			$post  = get_post( $item['id'] );
			$types = $product ? array( 'product' ) : array( 'post', 'page' );
			if ( ! $post instanceof \WP_Post || ! in_array( $post->post_type, $types, true ) ||
				'publish' !== $post->post_status || '' !== (string) $post->post_password ) {
				continue;
			}
			if ( $product && ! in_array( $item['catalog_visibility'] ?? null, array( 'visible', 'catalog', 'search' ), true ) ) {
				continue;
			}
			if ( ! $product && ( $item['type'] ?? null ) !== $post->post_type ) {
				continue;
			}
			$title = $item[ $product ? 'name' : 'title' ] ?? null;
			$type  = $item['type'] ?? null;
			if ( ! self::text( $title, 512 ) || ! self::text( $type, 80 ) || 1 !== preg_match( '/^[a-z0-9_-]+$/D', $type ) ) {
				return null;
			}
			$items[] = array(
				'id'    => $item['id'],
				'type'  => $type,
				'title' => $title,
				'slug'  => $item['slug'],
			);
		}
		return $items;
	}

	/**
	 * Project ACF group summaries without field values, names or settings.
	 *
	 * @param array $data Native schema discovery.
	 * @return array|null
	 */
	private static function acf_inventory( array $data ): ?array {
		$groups = $data['field_groups'] ?? null;
		if ( ! is_array( $groups ) || count( $groups ) > 300 ) {
			return null;
		}
		$items = array();
		foreach ( $groups as $group ) {
			if ( ! is_array( $group ) || ! self::text( $group['key'] ?? null, 100 ) ||
				1 !== preg_match( '/^group_[A-Za-z0-9_-]+$/D', $group['key'] ) ||
				! self::text( $group['title'] ?? null, 240 ) || ! is_array( $group['fields'] ?? null ) ) {
				return null;
			}
			$items[] = array(
				'key'         => $group['key'],
				'title'       => $group['title'],
				'field_count' => count( $group['fields'] ),
			);
		}
		return $items;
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
					'transport_supported' => ! in_array( $name, array( 'connector.read_batch', 'connector.rollback', 'connector.cleanup', 'wordpress.ability.execute', 'wordpress.ability.execute_approved', 'settings.restore' ), true ),
					'approved'            => isset( $active[ $name ] ),
				);
			}
			if ( count( $items ) > 600 ) {
				return null;
			}
		} elseif ( 'connector.discover' === $action ) {
			$items = self::builder_inventory( $data );
		} elseif ( 'filesystem.inspect' === $action ) {
			$items = self::filesystem_inventory( $data );
		} elseif ( in_array( $action, array( 'post.list', 'woocommerce.product.list' ), true ) ) {
			$items = self::object_inventory( $action, $data );
		} elseif ( 'acf.field_groups' === $action ) {
			$items = self::acf_inventory( $data );
		} elseif ( in_array( $action, array( 'plugin.list', 'theme.list' ), true ) ) {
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
		} else {
			return null;
		}
		if ( ! is_array( $items ) ) {
			return null;
		}
		$out = array( 'items' => $items );
		$raw = wp_json_encode( $out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		return is_string( $raw ) && strlen( $raw ) <= 65536 ? $out : null;
	}

	/**
	 * Execute one exact signed control under the current owner.
	 *
	 * @param Registry $registry Installed native registry.
	 * @param Runner $runner Existing native runner.
	 * @param array $job Signed work lease.
	 * @param array $active Current local owner grants.
	 * @return array|null
	 * @throws RuntimeException If the operation cannot be verified.
	 */
	private static function execute_direct_control( Registry $registry, Runner $runner, array $job, array $active ): ?array {
		if ( ! self::valid_direct_control( $job, $active ) ) { return null; }
		$control = self::direct_control( $job['direct_control'] );
		foreach ( array( 'connector.batch', $control['action'], $control['target_action'] ) as $action ) {
			if ( OutboundManagementAuthorization::authorization( $registry, $action ) !== $active[ $action ] ) { return null; }
		}
		// The corresponding update capability and the system policy must be
		// current even for a recovery verification whose native descriptor is read-only.
		Policy::assertActionAllowed( $registry->descriptor( $control['target_action'] ), true, true );
		$id = 'management-exec-' . $job['job'];
		$op = $job['payload']['operations'][0];
		$payload = $op['payload'];
		$context = array( 'management_execution' => true );
		if ( 'core' === $control['kind'] ) {
			$context['management_direct_core'] = true;
		} else {
			$context['management_recovery_scope'] = array( 'binding' => $job['grant'], 'epoch' => $job['epoch'], 'owner' => $active['connector.batch']['owner'] );
			if ( 'issue' !== $control['kind'] ) {
				$point = ( new RecoveryPointProvider() )->managed_reference( $payload['recovery_id'], $payload['action'], $payload['type'], $payload['target'], $context );
				if ( 'update' === $control['kind'] ) {
					$payload = array( 'plugin' === $payload['type'] ? 'file' : 'stylesheet' => $payload['target'],
						'expected_target_version' => $payload['expected_target_version'], 'recovery_point_id' => $point['id'], 'recovery_point_signature' => $point['signature'] );
				} else {
					$payload = array( 'id' => $point['id'], 'signature' => $point['signature'], 'action' => $point['action'], 'type' => $point['type'], 'target' => $point['target'] );
					if ( 'restore' === $control['kind'] ) { $context['rollback_mode'] = true; }
				}
			}
		}
		$data = $runner->run(
			Request::fromArray(
				array( 'version' => 1, 'request_id' => $id, 'action' => $control['action'], 'payload' => $payload,
					'dry_run' => 'preview' === $job['mode'], 'confirm' => true ) +
				( isset( $op['expected_fingerprint'] ) ? array( 'expected_fingerprint' => $op['expected_fingerprint'] ) : array() )
			),
			$context
		);
		if ( true !== ( $data['ok'] ?? false ) || ( $data['request_id'] ?? null ) !== $id ||
			! in_array( ( $data['action'] ?? null ), array( $control['action'] ), true ) || ! in_array( ( $data['dry_run'] ?? null ), array( ( 'preview' === $job['mode'] ) ), true ) ) { return null; }
		foreach ( array( 'connector.batch', $control['action'], $control['target_action'] ) as $action ) {
			if ( OutboundManagementAuthorization::authorization( $registry, $action ) !== $active[ $action ] ) { return null; }
		}
		return $data;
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
		self::poll( $registry, $runner );
	}

	/**
	 * Connect the staging-only authenticated wake to the existing private workers.
	 *
	 * @param Registry $registry Installed registry.
	 * @param Runner   $runner Existing native runner.
	 */
	public static function register_wake( Registry $registry, Runner $runner ): void {
		OutboundWake::register(
			static function ( string $purpose, ?string $job ) use ( $registry, $runner ): bool {
				if ( 'refresh' === $purpose ) {
					return self::announce( $registry, false );
				} elseif ( 'management' === $purpose ) {
					self::poll( $registry, $runner, $job );
					return true;
				} elseif ( 'identity' === $purpose ) {
					list( $site_key, $server_key ) = OutboundReadClient::configured_keys();
					$binding                       = OutboundReadClient::scheduled_binding( $site_key, $server_key );
					$grant                         = OutboundLocalAuthorization::current( $site_key, $server_key );
					return in_array( OutboundReadClient::run( $grant, $binding, $site_key, $server_key, $job ), array( 'submitted', 'idle' ), true );
				}
				return false;
			}
		);
	}

	/**
	 * One bounded signed management poll; only native cron or verified wake may call.
	 *
	 * @param Registry    $registry Installed registry.
	 * @param Runner      $runner Existing native runner.
	 * @param string|null $wake_job Exact queued job for an authenticated wake.
	 */
	private static function poll( Registry $registry, Runner $runner, ?string $wake_job = null ): void {
		if ( ! OutboundReadClient::setup_available() ) {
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
					'nonce'             => $nonce,
					'epoch'             => $first['epoch'],
					'consent_exp'       => $first['expires_at'],
					'actions'           => array_keys( $grants ),
					'has_write_actions' => self::has_write_actions( $registry, $grants ),
				) + ( null === $wake_job ? array() : array( 'wake_job' => $wake_job ) ),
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
			if ( null === $job || ( null !== $wake_job && $job['job'] !== $wake_job ) ) {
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
				} elseif ( 'connector.batch' === $job['action'] && isset( $job['direct_control'] ) ) {
					$data = self::execute_direct_control( $registry, $runner, $job, $active );
					if ( null === $data ) { return; }

				} elseif ( 'connector.batch' === $job['action'] ) {
					if ( ! self::valid_execution_payload( $job['payload'], $job['mode'], $active ) ) {
						return;
					}
					foreach ( $job['payload']['operations'] as $operation ) {
						if ( OutboundManagementAuthorization::authorization( $registry, $operation['action'] ) !== $active[ $operation['action'] ] ) {
							return;
						}
						$descriptor = $registry->descriptor( $operation['action'] );
						if ( ( ! empty( $descriptor['sensitive'] ) || ! empty( $descriptor['system_update'] ) ) && ! $job['confirm'] ) {
							return;
						}
					}
					$id = 'management-exec-' . $job['job'];
					if ( isset( $job['rollback_of'] ) ) {
						$rollback_context = array( 'management_rollback' => true );

						$rollback_context['management_rollback_action'] = $job['payload']['operations'][0]['action'];

						$data = $runner->run(
							Request::fromArray(
								array(
									'version'    => 1,
									'request_id' => $id,
									'action'     => 'connector.rollback',
									'payload'    => array( 'request_id' => 'management-exec-' . $job['rollback_of'] ),
									'dry_run'    => false,
									'confirm'    => true,
								)
							),
							$rollback_context
						);
					} else {
						$data = $runner->run(
							Request::fromArray(
								array(
									'version'    => 1,
									'request_id' => $id,
									'action'     => 'connector.batch',
									'payload'    => $job['payload'],
									'dry_run'    => 'preview' === $job['mode'],
									'confirm'    => $job['confirm'],
								)
							),
							array( 'management_execution' => true )
						);
					}
					if ( true !== ( $data['ok'] ?? false ) || ( $data['request_id'] ?? null ) !== $id ||
						( $data['action'] ?? null ) !== ( isset( $job['rollback_of'] ) ? 'connector.rollback' : 'connector.batch' ) ||
						( $data['dry_run'] ?? null ) !== ( 'preview' === $job['mode'] ) ||
						! is_array( $data['data'] ?? null ) ) {
						return;
					}
				} else {
					$id     = 'management-read-' . $job['job'];
					$result = $runner->run(
						Request::fromArray(
							array(
								'version'    => 1,
								'request_id' => $id,
								'action'     => $job['action'],
								'payload'    => self::inventory_payload( $job['action'] ),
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
	 * Save an administrator's explicitly selected supported actions in one form.
	 * Reuse the existing approval and revocation contracts. A replacement must
	 * retire the old central epoch successfully before a fresh grant is created.
	 * Caller must first authenticate the native admin session and form nonce.
	 *
	 * @param Registry $registry Installed native registry.
	 * @param array    $actions Exact selected action names.
	 * @return string Fixed, non-secret outcome.
	 */
	public static function save_selection( Registry $registry, array $actions ): string {
		$catalog = OutboundManagementAuthorization::catalog( $registry );
		$seen    = array();
		if ( ! $actions || count( $actions ) > 2048 || array_values( $actions ) !== $actions ) {
			return 'unavailable';
		}
		foreach ( $actions as $action ) {
			if ( ! is_string( $action ) || isset( $seen[ $action ] ) || ! isset( $catalog[ $action ] ) ||
				empty( $catalog[ $action ]['eligible'] ) ) {
				return 'unavailable';
			}
			$seen[ $action ] = true;
		}
		if ( OutboundManagementAuthorization::selection_is_current( $registry, $actions ) ) {
			return 'unchanged';
		}
		$replacing = OutboundManagementAuthorization::has_consent();
		if ( $replacing ) {
			$status = self::revoke();
			if ( 'revoked' !== $status ) {
				return $status;
			}
		}
		if ( OutboundManagementAuthorization::approve( $registry, $actions ) ) {
			return 'approved';
		}
		return $replacing ? 'revoked_not_saved' : 'unavailable';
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
