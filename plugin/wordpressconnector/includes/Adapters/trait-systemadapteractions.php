<?php
/**
 * Canonical action implementations for SystemAdapter.
 *
 * @package WordPressConnector
 */

declare( strict_types = 1 );

namespace Webactueel\WordPressConnector\Adapters;

use RuntimeException;
use Webactueel\WordPressConnector\Support\Fingerprint;
use Webactueel\WordPressConnector\Support\Input;
use Webactueel\WordPressConnector\Support\OptionStorage;

require_once __DIR__ . '/../Support/class-optionstorage.php';

/**
 * Canonical implementations with native legacy method aliases in the host.
 */
trait SystemAdapterActions {
	/**
	 * Handle the user list connector action.
	 *
	 * @param array $payload Request parameters.
	 *
	 * @return array Result of this operation.
	 */
	public function user_list( array $payload ): array {
		$users = get_users(
			array(
				'number' => isset( $payload['per_page'] ) ? max( 1, min( 100, (int) $payload['per_page'] ) ) : 50,
				'offset' => isset( $payload['offset'] ) ? max( 0, (int) $payload['offset'] ) : 0,
				'search' => isset( $payload['search'] ) ? '*' . sanitize_text_field( (string) $payload['search'] ) . '*' : '',
				'role'   => isset( $payload['role'] ) ? sanitize_key( (string) $payload['role'] ) : '',
			)
		);
		return array( 'users' => array_map( array( $this, 'user_snapshot' ), $users ) );
	}

	/**
	 * Handle the user get connector action.
	 *
	 * @param array $payload Request parameters.
	 *
	 * @return array Result of this operation.
	 */
	public function user_get( array $payload ): array {
		$user     = $this->user( $payload );
		$snapshot = $this->user_snapshot( $user );
		return array(
			'user'        => $snapshot,
			'fingerprint' => Fingerprint::make( $snapshot ),
		);
	}

	/**
	 * Handle the user create connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function user_create( array $payload, array $context ): array {
		$login = isset( $payload['login'] ) ? sanitize_user( (string) $payload['login'], true ) : '';
		$email = isset( $payload['email'] ) ? sanitize_email( (string) $payload['email'] ) : '';
		if ( '' === $login || '' === $email ) {
			throw new RuntimeException( 'login and email are required.' );
		}
		$plan = array(
			'login' => $login,
			'email' => $email,
			'role'  => isset( $payload['role'] ) ? sanitize_key( (string) $payload['role'] ) : get_option( 'default_role' ),
		);
		if ( isset( $payload['role'] ) && ! current_user_can( 'promote_users' ) ) {
			throw new RuntimeException( 'Current user is not allowed to assign roles.' );
		}
		if ( ! empty( $context['dry_run'] ) ) {
			return array(
				'would_create'         => $plan,
				'_current_fingerprint' => Fingerprint::make( array( 'new_user' => $login ) ),
			);
		}
		$password = wp_generate_password( 32, true, true );
		$id       = wp_create_user( $login, $password, $email );
		if ( is_wp_error( $id ) || ! is_int( $id ) || $id <= 0 ) {
			throw new RuntimeException( 'WordPress user creation failed.' );
		}
		$user = get_user_by( 'id', $id );
		if ( isset( $payload['role'] ) ) {
			$user->set_role( sanitize_key( (string) $payload['role'] ) );
		}
		$this->apply_user_fields( $id, $payload );
		return array(
			'user'                           => $this->user_snapshot( get_user_by( 'id', $id ) ),
			'password_generated_server_side' => true,
			'_rollback'                      => array(
				'action'  => 'user.delete',
				'payload' => array( 'id' => (int) $id ),
			),
		);
	}

	/**
	 * Handle the user update connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function user_update( array $payload, array $context ): array {
		$user          = $this->user( $payload );
		$before        = $this->user_snapshot( $user );
		$changes_roles = isset( $payload['role'] ) || isset( $payload['add_roles'] ) || isset( $payload['remove_roles'] );
		if ( $changes_roles && ! current_user_can( 'promote_users' ) ) {
			throw new RuntimeException( 'Current user is not allowed to change user roles.' );
		}
		$removes_administrator = ( isset( $payload['role'] ) && 'administrator' !== sanitize_key( (string) $payload['role'] ) ) ||
			in_array( 'administrator', array_map( 'sanitize_key', (array) ( $payload['remove_roles'] ?? array() ) ), true );
		if ( $removes_administrator ) {
			$this->require_other_administrator( $user );
		}
		$after = $before;
		foreach ( array( 'email', 'display_name', 'first_name', 'last_name', 'description', 'url' ) as $key ) {
			if ( array_key_exists( $key, $payload ) ) {
				$after[ $key ] = $payload[ $key ];
			}
		}
		if ( isset( $payload['role'] ) ) {
			$after['roles'] = array( sanitize_key( (string) $payload['role'] ) );
		}
		$result = array(
			'before'               => $before,
			'after'                => $after,
			'_current_fingerprint' => Fingerprint::make( $before ),
		);
		if ( ! empty( $context['dry_run'] ) ) {
			return $result;
		}
		$this->apply_user_fields( (int) $user->ID, $payload );
		if ( $removes_administrator ) {
			// Profile update hooks may have changed the role or the other administrator.
			$user = $this->user( $payload );
			$this->require_other_administrator( $user );
		}
		if ( isset( $payload['role'] ) ) {
			$user->set_role( sanitize_key( (string) $payload['role'] ) );
		}
		if ( isset( $payload['add_roles'] ) ) {
			foreach ( (array) $payload['add_roles'] as $role ) {
				$user->add_role( sanitize_key( (string) $role ) );
			}
		}
		if ( isset( $payload['remove_roles'] ) ) {
			foreach ( (array) $payload['remove_roles'] as $role ) {
				$user->remove_role( sanitize_key( (string) $role ) );
			}
		}
		$result['after'] = $this->user_snapshot( get_user_by( 'id', $user->ID ) );
		if ( $changes_roles ) {
			// A single role does not restore a user's complete role/capability set or hooks.
			$result['rollback_supported'] = false;
			return $result;
		}
		$restore = array( 'id' => (int) $user->ID );
		foreach ( array( 'email', 'display_name', 'first_name', 'last_name', 'description', 'url' ) as $key ) {
			if ( array_key_exists( $key, $payload ) ) {
				$restore[ $key ] = $before[ $key ];
			}
		}
		// A profile-only compensating operation must not change any role.
		$result['_rollback'] = array(
			'action'  => 'user.update',
			'payload' => $restore,
		);
		return $result;
	}

	/**
	 * Handle the user force password reset connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function user_force_password_reset( array $payload, array $context ): array {
		$user    = $this->user( $payload );
		$user_id = (int) $user->ID;
		if ( ! current_user_can( 'edit_user', $user_id ) ) {
			throw new RuntimeException( 'Current user is not allowed to reset this user password.' );
		}

		$before = $this->user_snapshot( $user );
		$result = array(
			'user_id'                         => $user_id,
			'login'                           => (string) $user->user_login,
			'would_rotate_password'           => true,
			'would_revoke_sessions'           => true,
			'would_send_password_reset_email' => true,
			'email_delivery_not_guaranteed'   => true,
			'rollback_supported'              => false,
			'_current_fingerprint'            => Fingerprint::make( $before ),
		);
		if ( ! empty( $context['dry_run'] ) ) {
			return $result;
		}

		$password = wp_generate_password( 64, true, true );
		wp_set_password( $password, $user_id );
		unset( $password );

		if ( class_exists( 'WP_Session_Tokens' ) ) {
			\WP_Session_Tokens::get_instance( $user_id )->destroy_all();
		}

		$key                        = get_password_reset_key( $user );
		$result['password_rotated'] = true;
		$result['sessions_revoked'] = true;
		if ( is_wp_error( $key ) ) {
			$result['reset_email_accepted_by_wp_mail'] = false;
			$result['reset_email_error']               = sanitize_text_field( $key->get_error_message() );
			return $result;
		}

		$site_name = wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
		$reset_url = network_site_url(
			'wp-login.php?action=rp&key=' . rawurlencode( (string) $key ) . '&login=' . rawurlencode( (string) $user->user_login ),
			'login'
		);
		/* translators: %s: WordPress site name. */
		$subject = sprintf( __( '[%s] Security password reset', 'wordpressconnector' ), $site_name );
		/* translators: %s: WordPress site name. */
		$message  = sprintf( __( 'An administrator reset the password for your account on %s as a security measure.', 'wordpressconnector' ), $site_name ) . "\r\n\r\n";
		$message .= __( 'All active sessions have been signed out. Set a new password using this link:', 'wordpressconnector' ) . "\r\n\r\n";
		$message .= $reset_url . "\r\n";

		$result['reset_email_accepted_by_wp_mail'] = (bool) wp_mail( (string) $user->user_email, $subject, $message );
		if ( ! $result['reset_email_accepted_by_wp_mail'] ) {
			$result['reset_email_error'] = 'WordPress mail transport rejected the reset notification.';
		}

		return $result;
	}

	/**
	 * Handle the user delete connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function user_delete( array $payload, array $context ): array {
		$user   = $this->user( $payload );
		$before = $this->user_snapshot( $user );
		if ( 1 === (int) $user->ID ) {
			throw new RuntimeException( 'Refusing to delete user ID 1.' );
		}
		$connected_administrator = class_exists( \Webactueel\WordPressConnector\Security\SitePairing::class )
			? (int) \Webactueel\WordPressConnector\Security\SitePairing::pairedAdministratorId()
			: 0;
		if ( (int) get_current_user_id() === (int) $user->ID || ( $connected_administrator > 0 && (int) $user->ID === $connected_administrator ) ) {
			throw new RuntimeException( 'Refusing to delete the current or Connector-paired administrator account.' );
		}
		$this->require_other_administrator( $user );
		$reassign = null;
		if ( isset( $payload['reassign'] ) ) {
			try {
				$reassign = Input::non_negative_id( $payload['reassign'] );
			} catch ( RuntimeException $error ) {
				throw new RuntimeException( 'reassign must be a non-negative user ID.' );
			}
		}
		if ( ! empty( $context['dry_run'] ) ) {
			return array(
				'before'               => $before,
				'reassign'             => $reassign,
				'_current_fingerprint' => Fingerprint::make( $before ),
			);
		}
		require_once ABSPATH . 'wp-admin/includes/user.php';
		if ( ! wp_delete_user( (int) $user->ID, $reassign ) ) {
			throw new RuntimeException( 'User deletion failed.' );
		}
		return array(
			'deleted'            => (int) $user->ID,
			'rollback_supported' => false,
		);
	}

	/**
	 * Handle the role list connector action.
	 *
	 * @return array Result of this operation.
	 */
	public function role_list(): array {
		global $wp_roles;
		return array( 'roles' => $wp_roles->roles );
	}

	/**
	 * Handle the role create connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function role_create( array $payload, array $context ): array {
		if ( ! empty( $context['management_execution'] ) || ! empty( $context['management_rollback'] ) ) {
			return $this->managed_role_mutation( 'role.create', $payload, $context );
		}
		$role = isset( $payload['role'] ) ? sanitize_key( (string) $payload['role'] ) : '';
		$name = isset( $payload['name'] ) ? sanitize_text_field( (string) $payload['name'] ) : '';
		$caps = isset( $payload['capabilities'] ) && is_array( $payload['capabilities'] ) ? $payload['capabilities'] : array();
		foreach ( $caps as $cap => $grant ) {
			if ( ! is_string( $cap ) || sanitize_key( $cap ) !== $cap || '' === $cap ) {
				throw new RuntimeException( 'Role capability keys must be safe strings.' );
			}
			$caps[ $cap ] = Input::boolValue( $grant, 'payload.capabilities.' . $cap );
		}
		if ( '' === $role || '' === $name ) {
			throw new RuntimeException( 'role and name are required.' );
		}
		if ( ! empty( $context['dry_run'] ) ) {
			return array(
				'would_create'         => array(
					'role'         => $role,
					'name'         => $name,
					'capabilities' => $caps,
				),
				'_current_fingerprint' => Fingerprint::make( array( 'new_role' => $role ) ),
			);
		}
		if ( ! add_role( $role, $name, $caps ) ) {
			throw new RuntimeException( 'Could not create role.' );
		}
		return array(
			'role'      => $role,
			'_rollback' => array(
				'action'  => 'role.delete',
				'payload' => array( 'role' => $role ),
			),
		);
	}

	/**
	 * Handle the role update connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function role_update( array $payload, array $context ): array {
		if ( ! empty( $context['management_execution'] ) || ! empty( $context['management_rollback'] ) ) {
			return $this->managed_role_mutation( 'role.update', $payload, $context );
		}
		$role_name = isset( $payload['role'] ) ? sanitize_key( (string) $payload['role'] ) : '';
		// Role capabilities affect every holder, including the last administrator.
		if ( 'administrator' === $role_name ) {
			throw new RuntimeException( 'Refusing to change the WordPress administrator role through the connector.' );
		}
		$role = get_role( $role_name );
		if ( ! $role ) {
			throw new RuntimeException( 'Role not found.' );
		}
		$before = $role->capabilities;
		if ( ! empty( $context['dry_run'] ) ) {
			return array(
				'before'               => $before,
				'add'                  => $payload['add'] ?? array(),
				'remove'               => $payload['remove'] ?? array(),
				'_current_fingerprint' => Fingerprint::make( $before ),
			);
		}
		foreach ( (array) ( $payload['add'] ?? array() ) as $cap => $grant ) {
			if ( is_int( $cap ) ) {
				$role->add_cap( (string) $grant, true );
			} else {
				$role->add_cap( (string) $cap, Input::boolValue( $grant, 'payload.add.' . (string) $cap ) );
			}
		}
		foreach ( (array) ( $payload['remove'] ?? array() ) as $cap ) {
			$role->remove_cap( (string) $cap );
		}
		return array(
			'role'               => $role_name,
			'capabilities'       => get_role( $role_name )->capabilities,
			'rollback_supported' => false,
		);
	}

	/**
	 * Handle the role delete connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function role_delete( array $payload, array $context ): array {
		if ( ! empty( $context['management_execution'] ) || ! empty( $context['management_rollback'] ) ) {
			return $this->managed_role_mutation( 'role.delete', $payload, $context );
		}
		$role_name = isset( $payload['role'] ) ? sanitize_key( (string) $payload['role'] ) : '';
		$role      = get_role( $role_name );
		if ( ! $role ) {
			throw new RuntimeException( 'Role not found.' );
		}
		if ( in_array( $role_name, array( 'administrator', 'editor', 'author', 'contributor', 'subscriber' ), true ) ) {
			throw new RuntimeException( 'Refusing to delete a WordPress core role.' );
		}
		$before = $role->capabilities;
		if ( ! empty( $context['dry_run'] ) ) {
			return array(
				'before'               => $before,
				'_current_fingerprint' => Fingerprint::make( $before ),
			);
		}
		remove_role( $role_name );
		return array(
			'deleted'            => $role_name,
			'rollback_supported' => false,
		);
	}

	/**
	 * Signed, bounded role blueprint lifecycle. Never touch core/default
	 * roles, any assigned role, or a role whose native storage is filtered.
	 *
	 * @param string $action Exact registered action.
	 * @param array  $payload Request or stored rollback.
	 * @param array  $context Authenticated Runner context.
	 * @return array Preview or verified result.
	 * @throws RuntimeException When a reversible role blueprint is unavailable.
	 */
	private function managed_role_mutation( string $action, array $payload, array $context ): array {
		$name = $payload['role'] ?? null;
		if ( ! is_string( $name ) || ! preg_match( '/^[a-z][a-z0-9_]{2,63}\z/', $name ) ||
			! current_user_can( 'promote_users' ) || ! current_user_can( 'manage_options' ) ||
			in_array( $name, array( 'administrator', 'editor', 'author', 'contributor', 'subscriber' ), true ) ) {
			throw new RuntimeException( 'Managed role requires an unassigned non-core role blueprint and administrator capability.' );
		}
		$restoring = ! empty( $context['rollback_mode'] );
		$restore   = $payload['_role_restore'] ?? null;
		$allowed   = $restoring ? array( 'role', '_role_restore' ) : ( 'role.create' === $action ? array( 'role', 'name', 'capabilities' ) : ( 'role.delete' === $action ? array( 'role' ) : array( 'role', 'add', 'remove' ) ) );
		if ( array_diff( array_keys( $payload ), $allowed ) ) {
			throw new RuntimeException( 'Unsupported managed role fields or unsolicited restore payload.' );
		}
		$roles = $this->managed_roles_snapshot( $name );
		$entry = $roles[ $name ] ?? null;
		if ( null !== $entry &&
			( ! is_array( $entry ) || array_keys( $entry ) !== array( 'name', 'capabilities' ) ||
				! is_string( $entry['name'] ) || '' === $entry['name'] || strlen( $entry['name'] ) > 100 ||
				sanitize_text_field( $entry['name'] ) !== $entry['name'] ||
				$this->managed_role_caps( $entry['capabilities'] ) !== $entry['capabilities'] ) ) {
			throw new RuntimeException( 'Existing role blueprint cannot be restored exactly.' );
		}
		$state = array( 'site' => get_current_blog_id(), 'role' => $name, 'roles' => Fingerprint::make( $roles ) );
		$hash  = Fingerprint::make( $state );
		if ( ! empty( $context['management_native_readback'] ) && ! empty( $context['dry_run'] ) ) {
			return array( '_current_fingerprint' => $hash );
		}
		if ( $restoring ) {
			if ( ! is_array( $restore ) || ! array_key_exists( 'entry', $restore ) ||
				! is_string( $restore['expected_current_fingerprint'] ?? null ) ||
				! is_string( $restore['expected_restored_fingerprint'] ?? null ) ||
				! hash_equals( $restore['expected_current_fingerprint'], $hash ) ) {
				throw new RuntimeException( 'Stored-source role recovery state changed.' );
			}
			$after = $restore['entry'];
		} elseif ( 'role.create' === $action ) {
			if ( null !== $entry || ! is_string( $payload['name'] ?? null ) ) {
				throw new RuntimeException( 'Managed role create requires an absent role and exact display name.' );
			}
			$after = array( 'name' => $payload['name'], 'capabilities' => $this->managed_role_caps( $payload['capabilities'] ?? array() ) );
		} elseif ( 'role.delete' === $action ) {
			if ( null === $entry ) {
				throw new RuntimeException( 'Managed role delete requires an existing role.' );
			}
			$after = null;
		} else {
			if ( ! is_array( $entry ) ) {
				throw new RuntimeException( 'Managed role update requires an existing role.' );
			}
			$after  = $entry;
			$add    = $this->managed_role_caps( $payload['add'] ?? array() );
			$remove = $payload['remove'] ?? array();
			if ( ! is_array( $remove ) || count( $remove ) > 1 || count( $add ) > 1 || count( $remove ) + count( $add ) !== 1 ) {
				throw new RuntimeException( 'Managed role update requires exactly one native capability change.' );
			}
			foreach ( $add as $cap => $grant ) {
				$after['capabilities'][ $cap ] = $grant;
			}
			foreach ( $remove as $cap ) {
				if ( ! is_string( $cap ) || ! array_key_exists( $cap, $after['capabilities'] ) ) {
					throw new RuntimeException( 'Managed role removal requires an existing capability.' );
				}
				unset( $after['capabilities'][ $cap ] );
			}
		}
		if ( null !== $after &&
			( ! is_array( $after ) || ! is_string( $after['name'] ?? null ) || '' === $after['name'] ||
				strlen( $after['name'] ) > 100 || sanitize_text_field( $after['name'] ) !== $after['name'] ||
				! is_array( $after['capabilities'] ?? null ) ||
				$this->managed_role_caps( $after['capabilities'] ) !== $after['capabilities'] ) ) {
			throw new RuntimeException( 'Managed role before-image cannot be reproduced safely.' );
		}
		$projected_roles = $roles;
		if ( null === $after ) {
			unset( $projected_roles[ $name ] );
		} else {
			$projected_roles[ $name ] = $after;
		}
		$projected = Fingerprint::make( array_merge( $state, array( 'roles' => Fingerprint::make( $projected_roles ) ) ) );
		if ( $restoring && ! hash_equals( $restore['expected_restored_fingerprint'], $projected ) ) {
			throw new RuntimeException( 'Stored-source role before-image is invalid.' );
		}
		if ( ! $restoring && empty( $context['dry_run'] ) &&
			( ! is_string( $context['expected_prewrite_fingerprint'] ?? null ) || ! hash_equals( $context['expected_prewrite_fingerprint'], $hash ) ) ) {
			throw new RuntimeException( 'Managed role pre-write state changed.' );
		}
		$inverse  = 'role.create' === $action ? 'role.delete' : ( 'role.delete' === $action ? 'role.create' : 'role.update' );
		$rollback = array( 'action' => $inverse, 'payload' => array( 'role' => $name, '_role_restore' => array( 'entry' => $entry, 'expected_current_fingerprint' => $projected, 'expected_restored_fingerprint' => $hash ) ) );
		$result   = array( 'before' => $state, 'after' => array( 'role' => $name, 'present' => null !== $after, 'fingerprint' => $projected ), '_current_fingerprint' => $hash, '_rollback' => $rollback );
		if ( ! empty( $context['dry_run'] ) ) {
			return $result;
		}
		if ( ! hash_equals( $hash, Fingerprint::make( array_merge( $state, array( 'roles' => Fingerprint::make( $this->managed_roles_snapshot( $name ) ) ) ) ) ) ) {
			throw new RuntimeException( 'Managed role changed before native write.' );
		}
		if ( null === $entry && null !== $after ) {
			add_role( $name, $after['name'], $after['capabilities'] );
		} elseif ( null === $after && null !== $entry ) {
			remove_role( $name );
		} elseif ( null !== $entry && null !== $after ) {
			$role = get_role( $name );
			$add  = array_diff_assoc( $after['capabilities'], $entry['capabilities'] );
			$drop = array_diff_key( $entry['capabilities'], $after['capabilities'] );
			if ( ! $role instanceof \WP_Role || $entry['name'] !== $after['name'] || count( $add ) + count( $drop ) > 1 ) {
				throw new RuntimeException( 'Managed role update cannot restore more than one native capability.' );
			}
			foreach ( $add as $capability => $grant ) {
				$role->add_cap( $capability, $grant );
			}
			foreach ( array_keys( $drop ) as $capability ) {
				$role->remove_cap( $capability );
			}
		}
		if ( ! hash_equals( $projected, Fingerprint::make( array_merge( $state, array( 'roles' => Fingerprint::make( $this->managed_roles_snapshot( $name ) ) ) ) ) ) ) {
			throw new RuntimeException( 'Managed role exact readback failed; reconcile before retrying.' );
		}
		return $result + array( 'readback_verified' => true, 'restored' => $restoring );
	}

	/**
	 * Observe persisted and current role map; no assigned or default role.
	 *
	 * @param string $name Exact custom role key.
	 * @return array Native persisted role map.
	 * @throws RuntimeException When native role ownership cannot be verified.
	 */
	private function managed_roles_snapshot( string $name ): array {
		$roles = wp_roles();
		if ( ! $roles instanceof \WP_Roles || ! $roles->use_db || ! is_array( $roles->roles ) ||
			get_option( 'default_role' ) === $name ||
			has_filter( 'pre_get_users' ) || has_filter( 'users_pre_query' ) || has_filter( 'pre_user_query' ) ) {
			throw new RuntimeException( 'Managed role storage, default role or holder lookup is not verifiable.' );
		}
		$stored = OptionStorage::read( $roles->role_key );
		if ( ! is_array( $stored ) || maybe_serialize( $roles->roles ) !== $stored['value'] ) {
			throw new RuntimeException( 'Runtime role map differs from persisted storage.' );
		}
		$holders = get_users( array( 'role' => $name, 'number' => 1, 'fields' => 'ID', 'count_total' => false ) );
		global $wpdb;
		if ( ! empty( $wpdb->last_error ) || ! is_array( $holders ) || $holders ) {
			throw new RuntimeException( 'Managed role has assigned users or holder lookup is unavailable.' );
		}
		return $roles->roles;
	}

	/**
	 * Validate bounded capability keys and grants; never synthesize authority.
	 *
	 * @param mixed $caps Requested capability map.
	 * @return array Validated native capability map.
	 * @throws RuntimeException When grant inputs are invalid.
	 */
	private function managed_role_caps( $caps ): array {
		if ( ! is_array( $caps ) || count( $caps ) > 100 ) {
			throw new RuntimeException( 'Managed role capability map is invalid.' );
		}
		$normalized = array();
		foreach ( $caps as $cap => $grant ) {
			if ( is_int( $cap ) && is_string( $grant ) ) {
				$cap   = $grant;
				$grant = true;
			}
			if ( ! is_string( $cap ) || ! preg_match( '/^[a-z][a-z0-9_]{0,80}\z/', $cap ) ||
				! is_bool( $grant ) || ( $grant && ! current_user_can( $cap ) ) ) {
				throw new RuntimeException( 'Managed role capability is not owned by the current administrator.' );
			}
			$normalized[ $cap ] = $grant;
		}
		return $normalized;
	}

	/**
	 * Handle the plugin list connector action.
	 *
	 * @return array Result of this operation.
	 */
	public function plugin_list(): array {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$transient  = get_site_transient( 'update_plugins' );
		$offers     = is_object( $transient ) && isset( $transient->response ) && is_array( $transient->response )
			? $transient->response : array();
		$checked_at = is_object( $transient ) && isset( $transient->last_checked )
			? (int) $transient->last_checked : 0;
		$can_modify = wp_is_file_mod_allowed( 'plugin_update' );
		$items      = array();
		foreach ( get_plugins() as $file => $data ) {
			// Match WordPress Core's REST plugin visibility for multisite site administrators.
			// Inactive network-only plugins are visible to network plugin managers only.
			if ( is_multisite() && ! current_user_can( 'manage_network_plugins' )
			&& ! is_plugin_active( $file ) && is_network_only_plugin( $file ) ) {
				continue;
			}
			$network      = is_multisite() ? is_plugin_active_for_network( $file ) : false;
			$active       = is_plugin_active( $file ) || $network;
			$offer        = $offers[ $file ] ?? null;
			$new_version  = is_object( $offer ) ? ( $offer->new_version ?? $offer->version ?? null )
				: ( is_array( $offer ) ? ( $offer['new_version'] ?? $offer['version'] ?? null ) : null );
			$is_connector = 'wordpressconnector/wordpressconnector.php' === $file;
			$items[]      = array(
				'file'              => $file,
				'name'              => sanitize_text_field( (string) ( $data['Name'] ?? $file ) ),
				'version'           => (string) ( $data['Version'] ?? '' ),
				'active'            => $active,
				'network_active'    => $network,
				'update_available'  => $checked_at > 0 ? ( null !== $new_version ) : null,
				'available_version' => is_string( $new_version ) ? $new_version : null,
				'can_activate'      => ! $active && current_user_can( 'activate_plugins' ),
				'can_deactivate'    => $active && ! $network && ! $is_connector && current_user_can( 'activate_plugins' ),
				'can_update'        => $can_modify && current_user_can( 'update_plugins' ),
				'can_delete'        => ! $active && ! $is_connector && $can_modify && current_user_can( 'delete_plugins' ),
			);
		}
		return array(
			'plugins'             => $items,
			'updates_checked_gmt' => $checked_at > 0 ? gmdate( 'c', $checked_at ) : null,
			'update_state'        => $checked_at > 0 ? 'cached_wordpress_update_snapshot' : 'not_checked',
			'update_listing_is_not_an_install_or_health_test' => true,
		);
	}

	/**
	 * Handle the plugin activate connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function plugin_activate( array $payload, array $context ): array {
		$file = $this->plugin_file( $payload );
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$before       = is_plugin_active( $file );
		$network_wide = Input::bool( $payload, 'network_wide' );
		if ( ! empty( $context['dry_run'] ) ) {
			return array(
				'before_active'        => $before,
				'after_active'         => true,
				'network_wide'         => $network_wide,
				'_current_fingerprint' => Fingerprint::make( $before ),
			);
		}
		if ( $network_wide && ( ! is_multisite() || ! current_user_can( 'manage_network_plugins' ) ) ) {
			throw new RuntimeException( 'Network-wide plugin activation requires network plugin administrator permission.' );
		}
		$already_active = $network_wide ? is_plugin_active_for_network( $file ) : $before;
		if ( $already_active ) {
			return array(
				'file'              => $file,
				'active'            => true,
				'readback_verified' => true,
				'changed'           => false,
			);
		}
		// Normal activation must execute register_activation_hook callbacks.
		// Silent activation is appropriate for Core upgrades, not user-requested activation.
		$result = activate_plugin( $file, '', $network_wide, false );
		if ( is_wp_error( $result ) ) {
			throw new RuntimeException( 'Plugin activation failed; check plugin requirements or security restrictions.' );
		}
		$active_now = $network_wide && is_multisite() ? is_plugin_active_for_network( $file ) : is_plugin_active( $file );
		if ( ! $active_now ) {
			throw new RuntimeException( 'Plugin activation did not persist; check plugin requirements or security restrictions.' );
		}
		return array(
			'file'              => $file,
			'active'            => true,
			'readback_verified' => true,
			'_rollback'         => array(
				'action'  => 'plugin.deactivate',
				'payload' => array(
					'file'         => $file,
					'network_wide' => $network_wide,
				),
			),
		);
	}

	/**
	 * Handle the plugin deactivate connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function plugin_deactivate( array $payload, array $context ): array {
		$file = $this->plugin_file( $payload );
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		if ( 'wordpressconnector/wordpressconnector.php' === $file ) {
			throw new RuntimeException( 'The Connector cannot deactivate its own management connection; use WordPress admin for intentional removal.' );
		}
		$network_wide = Input::bool( $payload, 'network_wide' );
		if ( $network_wide && ( ! is_multisite() || ! current_user_can( 'manage_network_plugins' ) ) ) {
			throw new RuntimeException( 'Network plugin deactivation requires network plugin administrator permission.' );
		}
		if ( ! $network_wide && is_multisite() && is_plugin_active_for_network( $file ) ) {
			throw new RuntimeException( 'Network-activated plugins must be managed by the network administrator.' );
		}
		$before = $network_wide && is_multisite() ? is_plugin_active_for_network( $file ) : is_plugin_active( $file );
		if ( ! empty( $context['dry_run'] ) ) {
			return array(
				'before_active'        => $before,
				'after_active'         => false,
				'network_wide'         => $network_wide,
				'_current_fingerprint' => Fingerprint::make( $before ),
			);
		}
		deactivate_plugins( $file, false, $network_wide );
		$still_active = $network_wide && is_multisite() ? is_plugin_active_for_network( $file ) : is_plugin_active( $file );
		if ( $still_active ) {
			throw new RuntimeException( 'Plugin deactivation did not persist; check dependency or security policy.' );
		}
		return array(
			'file'              => $file,
			'active'            => false,
			'readback_verified' => true,
			'_rollback'         => $before ? array(
				'action'  => 'plugin.activate',
				'payload' => array(
					'file'         => $file,
					'network_wide' => $network_wide,
				),
			) : null,
		);
	}

	/**
	 * Handle the plugin install connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function plugin_install( array $payload, array $context ): array {
		$slug = isset( $payload['slug'] ) && is_string( $payload['slug'] ) ? $payload['slug'] : '';
		if ( ! preg_match( '/^[a-z0-9][a-z0-9-]{0,79}\z/', $slug ) ) {
			throw new RuntimeException( 'WordPress.org plugin slug must be an exact lowercase directory slug.' );
		}
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		$api = plugins_api(
			'plugin_information',
			array(
				'slug'   => $slug,
				'fields' => array( 'sections' => false ),
			)
		);
		if ( is_wp_error( $api ) || ! is_object( $api ) || ! is_string( $api->download_link ?? null ) ) {
			throw new RuntimeException( 'Official WordPress.org plugin package not found.' );
		}
		if ( isset( $api->slug ) && (string) $api->slug !== $slug ) {
			throw new RuntimeException( 'Plugin directory response identity does not match requested slug.' );
		}
		$url = $this->official_directory_package_url( $api->download_link, $slug, 'plugin' );
		if ( ! empty( $context['dry_run'] ) ) {
			return array(
				'would_install'           => $slug,
				'verified_package_origin' => 'downloads.wordpress.org',
				'_current_fingerprint'    => Fingerprint::make( array( 'plugin_install' => $slug ) ),
			);
		}
		$upgrader  = new \Plugin_Upgrader( new \Automatic_Upgrader_Skin() );
		$installed = $upgrader->install( $url );
		if ( true !== $installed ) {
			throw new RuntimeException( 'WordPress plugin installation failed; check filesystem permissions or existing destination.' );
		}
		wp_clean_plugins_cache( true );
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$installed_files = array();
		foreach ( get_plugins() as $installed_file => $plugin_data ) {
			if ( dirname( $installed_file ) === $slug || $installed_file === $slug . '.php' ) {
				$installed_files[] = $installed_file;
			}
		}
		if ( ! $installed_files ) {
			throw new RuntimeException( 'Plugin installer returned success, but the requested WordPress.org slug was not found afterward.' );
		}
		return array(
			'installed'          => $slug,
			'installed_files'    => $installed_files,
			'readback_verified'  => true,
			'rollback_supported' => false,
		);
	}

	/**
	 * Handle the plugin update connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function plugin_update( array $payload, array $context ): array {
		$expected_target = $this->expected_update_version( $payload, array( 'file', 'expected_target_version', 'recovery_point_id', 'recovery_point_signature' ) );
		$file            = $this->plugin_file( $payload );
		if ( 'wordpressconnector/wordpressconnector.php' === $file ) {
			throw new RuntimeException( 'Update WordPress Connector through connector.update.apply or the verified native Plugins updater.' );
		}
		$previous_version = $this->plugin_version( $file );
		if ( null !== $expected_target && ! version_compare( $expected_target, $previous_version, '>' ) ) {
			throw new RuntimeException( 'Pinned plugin update target must be newer than the installed version.' );
		}
		$offered_version = $this->available_update_version( 'update_plugins', $file );
		$managed_preview = $this->managed_update_preview( $payload, $context, 'plugin.update', 'plugin', $file, $previous_version, $offered_version );
		if ( null !== $managed_preview && ! empty( $context['dry_run'] ) ) {
			return $managed_preview;
		}
		if ( ! empty( $context['dry_run'] ) ) {
			if ( null !== $expected_target && $offered_version !== $expected_target ) {
				throw new RuntimeException( 'Plugin update offer differs from the pinned target version.' );
			}
			return array(
				'would_update'         => $file,
				'from_version'         => $previous_version,
				'available_version'    => $offered_version,
				'_current_fingerprint' => Fingerprint::make( $previous_version ),
			);
		}
		$recovery_rollback = $this->require_verified_recovery_point( $payload, 'plugin.update', 'plugin', $file, $context );
		require_once ABSPATH . 'wp-admin/includes/update.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		wp_update_plugins();
		if ( null !== $expected_target
		&& $this->available_update_version( 'update_plugins', $file ) !== $expected_target ) {
			throw new RuntimeException( 'Plugin update offer changed before execution; no update was started.' );
		}
		if ( null !== $managed_preview ) {
			$this->managed_update_preview( $payload, $context, 'plugin.update', 'plugin', $file, $previous_version, $this->available_update_version( 'update_plugins', $file ) );
		}
		$upgrader = new \Plugin_Upgrader( new \Automatic_Upgrader_Skin() );
		$updated  = $upgrader->upgrade( $file );
		if ( true !== $updated ) {
			throw new RuntimeException( 'Plugin update failed or no update is available.' );
		}
		wp_clean_plugins_cache( true );
		$version = $this->plugin_version( $file );
		if ( ! version_compare( $version, $previous_version, '>' ) ) {
			throw new RuntimeException( 'Plugin update could not be verified: installed version did not increase.' );
		}
		if ( null !== $expected_target && ! hash_equals( $expected_target, $version ) ) {
			throw new RuntimeException( 'Plugin update installed an unexpected version; inspect live state before retrying.' );
		}
		if ( null !== $managed_preview ) {
			return $this->managed_update_result( $payload, $context, 'plugin.update', 'plugin', $file, $version );
		}
		return array(
			'updated'            => $file,
			'version'            => $version,
			'readback_verified'  => true,
			'rollback_supported' => true,
			'_rollback'          => $recovery_rollback,
		);
	}

	/**
	 * Handle the plugin delete connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function plugin_delete( array $payload, array $context ): array {
		$file = $this->plugin_file( $payload );
		if ( 'wordpressconnector/wordpressconnector.php' === $file ) {
			throw new RuntimeException( 'The Connector cannot delete its own management connection.' );
		}
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		if ( is_plugin_active( $file ) || ( is_multisite() && is_plugin_active_for_network( $file ) ) ) {
			throw new RuntimeException( 'Plugin must be inactive before deletion.' );
		}
		if ( ! empty( $context['dry_run'] ) ) {
			return array(
				'would_delete'         => $file,
				'_current_fingerprint' => Fingerprint::make( $this->plugin_version( $file ) ),
			);
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$deleted = delete_plugins( array( $file ) );
		if ( true !== $deleted ) {
			throw new RuntimeException( 'WordPress could not complete plugin deletion; filesystem credentials or server permission may be required.' );
		}
		wp_clean_plugins_cache( true );
		if ( isset( get_plugins()[ $file ] ) ) {
			throw new RuntimeException( 'Plugin deletion did not persist: plugin still appears in WordPress inventory.' );
		}
		return array(
			'deleted'            => $file,
			'readback_verified'  => true,
			'rollback_supported' => false,
		);
	}

	/**
	 * Handle the theme list connector action.
	 *
	 * @return array Result of this operation.
	 */
	public function theme_list(): array {
		$active        = get_stylesheet();
		$active_parent = get_template();
		$transient     = get_site_transient( 'update_themes' );
		$offers        = is_object( $transient ) && isset( $transient->response ) && is_array( $transient->response )
			? $transient->response : array();
		$checked_at    = is_object( $transient ) && isset( $transient->last_checked )
			? (int) $transient->last_checked : 0;
		$can_modify    = wp_is_file_mod_allowed( 'theme_update' );
		$items         = array();
		foreach ( wp_get_themes() as $stylesheet => $theme ) {
			$offer       = $offers[ $stylesheet ] ?? null;
			$new_version = is_array( $offer ) ? ( $offer['new_version'] ?? $offer['version'] ?? null )
				: ( is_object( $offer ) ? ( $offer->new_version ?? $offer->version ?? null ) : null );
			$items[]     = array(
				'stylesheet'        => $stylesheet,
				'name'              => $theme->get( 'Name' ),
				'version'           => $theme->get( 'Version' ),
				'active'            => $stylesheet === $active,
				'active_parent'     => $stylesheet !== $active && $stylesheet === $active_parent,
				'in_use'            => $stylesheet === $active || $stylesheet === $active_parent,
				'template'          => $theme->get_template(),
				'update_available'  => $checked_at > 0 ? ( is_string( $new_version ) && '' !== $new_version ) : null,
				'available_version' => is_string( $new_version ) && '' !== $new_version ? $new_version : null,
				'can_update'        => $can_modify && current_user_can( 'update_themes' ),
			);
		}
		return array(
			'themes'              => $items,
			'updates_checked_gmt' => $checked_at > 0 ? gmdate( 'c', $checked_at ) : null,
			'update_state'        => $checked_at > 0 ? 'cached_wordpress_update_snapshot' : 'not_checked',
			'update_listing_is_not_an_install_or_health_test' => true,
		);
	}

	/**
	 * Handle the theme switch connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function theme_switch( array $payload, array $context ): array {
		$stylesheet = isset( $payload['stylesheet'] ) ? sanitize_text_field( (string) $payload['stylesheet'] ) : '';
		$theme      = wp_get_theme( $stylesheet );
		if ( ! $theme->exists() || $theme->errors() ) {
			throw new RuntimeException( 'Theme not found or invalid.' );
		}
		$before = get_stylesheet();
		if ( ! empty( $context['dry_run'] ) ) {
			return array(
				'before'               => $before,
				'after'                => $stylesheet,
				'_current_fingerprint' => Fingerprint::make( $before ),
			);
		}
		if ( $before === $stylesheet ) {
			return array(
				'active'            => $stylesheet,
				'readback_verified' => true,
				'changed'           => false,
			);
		}
		switch_theme( $stylesheet );
		if ( get_stylesheet() !== $stylesheet ) {
			throw new RuntimeException( 'Theme activation did not persist; check WordPress theme requirements and site restrictions.' );
		}
		return array(
			'active'            => $stylesheet,
			'readback_verified' => true,
			'_rollback'         => array(
				'action'  => 'theme.switch',
				'payload' => array( 'stylesheet' => $before ),
			),
		);
	}

	/**
	 * Handle the theme install connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function theme_install( array $payload, array $context ): array {
		$slug = isset( $payload['slug'] ) && is_string( $payload['slug'] ) ? $payload['slug'] : '';
		if ( ! preg_match( '/^[a-z0-9][a-z0-9-]{0,79}\z/', $slug ) ) {
			throw new RuntimeException( 'WordPress.org theme slug must be an exact lowercase directory slug.' );
		}
		require_once ABSPATH . 'wp-admin/includes/theme.php';
		require_once ABSPATH . 'wp-admin/includes/theme-install.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		$api = themes_api( 'theme_information', array( 'slug' => $slug ) );
		if ( is_wp_error( $api ) || ! is_object( $api ) || ! is_string( $api->download_link ?? null ) ) {
			throw new RuntimeException( 'Official WordPress.org theme package not found.' );
		}
		if ( isset( $api->slug ) && (string) $api->slug !== $slug ) {
			throw new RuntimeException( 'Theme directory response identity does not match requested slug.' );
		}
		$url = $this->official_directory_package_url( $api->download_link, $slug, 'theme' );
		if ( ! empty( $context['dry_run'] ) ) {
			return array(
				'would_install'           => $slug,
				'verified_package_origin' => 'downloads.wordpress.org',
				'_current_fingerprint'    => Fingerprint::make( array( 'theme_install' => $slug ) ),
			);
		}
		$upgrader  = new \Theme_Upgrader( new \Automatic_Upgrader_Skin() );
		$installed = $upgrader->install( $url );
		if ( true !== $installed ) {
			throw new RuntimeException( 'WordPress theme installation failed; check filesystem permissions.' );
		}
		wp_clean_themes_cache();
		$installed_theme = wp_get_theme( $slug );
		if ( ! $installed_theme->exists() || $installed_theme->errors() ) {
			throw new RuntimeException( 'Theme installer returned success, but the requested WordPress.org slug was not found afterward.' );
		}
		return array(
			'installed'          => $slug,
			'readback_verified'  => true,
			'rollback_supported' => false,
		);
	}

	/**
	 * Handle the theme update connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function theme_update( array $payload, array $context ): array {
		$expected_target = $this->expected_update_version( $payload, array( 'stylesheet', 'expected_target_version', 'recovery_point_id', 'recovery_point_signature' ) );
		if ( ! is_string( $payload['stylesheet'] ?? null ) ) {
			throw new RuntimeException( 'Invalid input: theme stylesheet must be a string.' );
		}
		$stylesheet = sanitize_text_field( $payload['stylesheet'] );
		$theme           = wp_get_theme( $stylesheet );
		if ( ! $theme->exists() ) {
			throw new RuntimeException( 'Theme not found.' );
		}
		$previous_version = (string) $theme->get( 'Version' );
		if ( null !== $expected_target && ! version_compare( $expected_target, $previous_version, '>' ) ) {
			throw new RuntimeException( 'Pinned theme update target must be newer than the installed version.' );
		}
		$offered_version = $this->available_update_version( 'update_themes', $stylesheet );
		$managed_preview = $this->managed_update_preview( $payload, $context, 'theme.update', 'theme', $stylesheet, $previous_version, $offered_version );
		if ( null !== $managed_preview && ! empty( $context['dry_run'] ) ) {
			return $managed_preview;
		}
		if ( ! empty( $context['dry_run'] ) ) {
			if ( null !== $expected_target && $offered_version !== $expected_target ) {
				throw new RuntimeException( 'Theme update offer differs from the pinned target version.' );
			}
			return array(
				'would_update'         => $stylesheet,
				'from_version'         => $previous_version,
				'available_version'    => $offered_version,
				'_current_fingerprint' => Fingerprint::make( $previous_version ),
			);
		}
		$recovery_rollback = $this->require_verified_recovery_point( $payload, 'theme.update', 'theme', $stylesheet, $context );
		require_once ABSPATH . 'wp-admin/includes/theme.php';
		require_once ABSPATH . 'wp-admin/includes/update.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		wp_update_themes();
		if ( null !== $expected_target
		&& $this->available_update_version( 'update_themes', $stylesheet ) !== $expected_target ) {
			throw new RuntimeException( 'Theme update offer changed before execution; no update was started.' );
		}
		if ( null !== $managed_preview ) {
			$this->managed_update_preview( $payload, $context, 'theme.update', 'theme', $stylesheet, $previous_version, $this->available_update_version( 'update_themes', $stylesheet ) );
		}
		$upgrader = new \Theme_Upgrader( new \Automatic_Upgrader_Skin() );
		$updated  = $upgrader->upgrade( $stylesheet );
		if ( true !== $updated ) {
			throw new RuntimeException( 'Theme update failed or no update is available.' );
		}
		wp_clean_themes_cache();
		$after   = wp_get_theme( $stylesheet );
		$version = $after->exists() ? (string) $after->get( 'Version' ) : '';
		if ( '' === $version || ! version_compare( $version, $previous_version, '>' ) ) {
			throw new RuntimeException( 'Theme update could not be verified: installed version did not increase.' );
		}
		if ( null !== $expected_target && ! hash_equals( $expected_target, $version ) ) {
			throw new RuntimeException( 'Theme update installed an unexpected version; inspect live state before retrying.' );
		}
		if ( null !== $managed_preview ) {
			return $this->managed_update_result( $payload, $context, 'theme.update', 'theme', $stylesheet, $version );
		}
		return array(
			'updated'            => $stylesheet,
			'version'            => $version,
			'readback_verified'  => true,
			'rollback_supported' => true,
			'_rollback'          => $recovery_rollback,
		);
	}

	/**
	 * Handle the theme delete connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function theme_delete( array $payload, array $context ): array {
		$stylesheet = isset( $payload['stylesheet'] ) ? sanitize_text_field( (string) $payload['stylesheet'] ) : '';
		if ( get_stylesheet() === $stylesheet || get_template() === $stylesheet ) {
			throw new RuntimeException( 'Refusing to delete the active theme or its parent.' );
		}
		$theme = wp_get_theme( $stylesheet );
		if ( ! $theme->exists() ) {
			throw new RuntimeException( 'Theme not found.' );
		}
		$has_default_fallback = false;
		foreach ( wp_get_themes() as $installed_stylesheet => $installed_theme ) {
			if ( 0 === strpos( (string) $installed_stylesheet, 'twentytwenty' )
				&& $installed_theme->exists()
				&& ! $installed_theme->errors()
				&& $installed_stylesheet !== $stylesheet ) {
				$has_default_fallback = true;
				break;
			}
		}
		if ( ! $has_default_fallback ) {
			throw new RuntimeException( 'Refusing to delete the last installed Twenty Twenty fallback theme.' );
		}
		if ( ! empty( $context['dry_run'] ) ) {
			return array(
				'would_delete'         => $stylesheet,
				'_current_fingerprint' => Fingerprint::make( $theme->get( 'Version' ) ),
			);
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/theme.php';
		$deleted = delete_theme( $stylesheet );
		if ( true !== $deleted ) {
			throw new RuntimeException( 'Theme deletion was not confirmed; filesystem credentials or permissions may be required.' );
		}
		wp_clean_themes_cache();
		if ( wp_get_theme( $stylesheet )->exists() ) {
			throw new RuntimeException( 'Theme deletion readback failed: the theme is still installed.' );
		}
		return array(
			'deleted'            => $stylesheet,
			'readback_verified'  => true,
			'rollback_supported' => false,
		);
	}

	/**
	 * Handle the core check updates connector action.
	 *
	 * @return array Result of this operation.
	 */
	public function core_check_updates(): array {
		require_once ABSPATH . 'wp-admin/includes/update.php';
		wp_version_check();
		$updates = get_core_updates( array( 'dismissed' => false ) );
		$items   = array();
		if ( is_array( $updates ) ) {
			foreach ( $updates as $update ) {
				$items[] = array(
					'response' => $update->response ?? null,
					'current'  => $update->current ?? null,
					'locale'   => $update->locale ?? null,
					'package'  => ! empty( $update->package ),
				);
			}
		}
		return array( 'updates' => $items );
	}

	/**
	 * Handle the core update connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function core_update( array $payload, array $context ): array {
		if ( ! empty( $context['management_direct_core'] ) ) {
			return $this->direct_core_update( $payload, $context );
		}
		if ( $payload ) {
			throw new RuntimeException( 'core.update does not accept a recovery point or backup reference.' );
		}
		global $wp_version;
		$current_fingerprint = Fingerprint::make( $wp_version );
		if ( ! empty( $context['dry_run'] ) ) {
			return array(
				'current_version' => $wp_version,
				'would_update' => true,
				'rollback_supported' => false,
				'_current_fingerprint' => $current_fingerprint,
			);
		}
		require_once ABSPATH . 'wp-admin/includes/update.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		wp_version_check();
		$updates = get_core_updates( array( 'dismissed' => false ) );
		if ( ! is_array( $updates ) ) {
			throw new RuntimeException( 'No core update information available.' );
		}
		$candidate = null;
		foreach ( $updates as $update ) {
			if ( isset( $update->response ) && 'upgrade' === $update->response ) {
				$candidate = $update;
				break;
			}
		}
		if ( ! $candidate ) {
			return array(
				'updated' => false,
				'message' => 'No core update available.',
				'rollback_supported' => false,
			);
		}
		$upgrader = new \Core_Upgrader( new \Automatic_Upgrader_Skin() );
		$updated = $upgrader->upgrade( $candidate );
		if ( is_wp_error( $updated ) || false === $updated ) {
			throw new RuntimeException( 'Core update failed.' );
		}
		return array(
			'updated' => true,
			'target_version' => $candidate->current ?? null,
			'rollback_supported' => false,
		);
	}
	/**
	 * Read installed version from the Core version file, not the pre-update global.
	 *
	 * @return string
	 * @throws RuntimeException If the operation cannot be verified.
	 */
	private function direct_core_disk_version(): string {
		$source = file_get_contents( ABSPATH . WPINC . '/version.php' );
		if ( ! is_string( $source ) || 1 !== preg_match( '/^\s*\$wp_version\s*=\s*[\'"]([0-9][0-9A-Za-z.+-]{0,79})[\'"]\s*;/m', $source, $match ) ) {
			throw new RuntimeException( 'Cannot independently read installed Core version.' );
		}
		return $match[1];
	}

	/**
	 * The dedicated managed Core contract never creates a recovery point.
	 *
	 * @param array $payload Exact empty payload.
	 * @param array $context Trusted execution context.
	 * @return array
	 * @throws RuntimeException If the operation cannot be verified.
	 */
	private function direct_core_update( array $payload, array $context ): array {
		if ( $payload || empty( $context['confirm'] ) || ! current_user_can( 'update_core' ) ) {
			throw new RuntimeException( 'Direct Core requires explicit confirmation, exact empty payload and update_core capability.' );
		}
		require_once ABSPATH . 'wp-admin/includes/update.php';
		$current = $this->direct_core_disk_version();
		if ( empty( $context['dry_run'] ) ) {
			wp_version_check();
		}
		$candidate = null;
		$updates = get_core_updates( array( 'dismissed' => false ) );
		foreach ( is_array( $updates ) ? $updates : array() as $update ) {
			if ( 'upgrade' === ( $update->response ?? null ) && is_string( $update->current ?? null ) &&
				is_string( $update->locale ?? null ) && version_compare( $update->current, $current, '>' ) ) {
				$candidate = $update;
				break;
			}
		}
		if ( null === $candidate ) {
			throw new RuntimeException( 'No verified Core upgrade offer is available.' );
		}
		$fingerprint = Fingerprint::make( array( 'current' => $current, 'target' => $candidate->current, 'locale' => $candidate->locale ) );
		if ( ! empty( $context['dry_run'] ) ) {
			return array( 'would_update' => true, 'current_version' => $current, 'target_version' => $candidate->current,
				'rollback_supported' => false, 'current_fingerprint' => $fingerprint, '_current_fingerprint' => $fingerprint );
		}
		if ( ! is_string( $context['expected_prewrite_fingerprint'] ?? null ) ||
			! hash_equals( $fingerprint, $context['expected_prewrite_fingerprint'] ) ) {
			throw new RuntimeException( 'Core version or upgrade offer changed; no update started.' );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		$upgrader = new \Core_Upgrader( new \Automatic_Upgrader_Skin() );
		$updated = $upgrader->upgrade( $candidate );
		if ( is_wp_error( $updated ) || false === $updated ) {
			throw new RuntimeException( 'Core update failed; reconcile the installed version.' );
		}
		clearstatcache( true, ABSPATH . WPINC . '/version.php' );
		$installed = $this->direct_core_disk_version();
		$response = wp_safe_remote_get( home_url( '/' ), array( 'timeout' => 5, 'redirection' => 0,
			'limit_response_size' => 8192, 'headers' => array( 'Cache-Control' => 'no-cache' ) ) );
		if ( ! hash_equals( $candidate->current, $installed ) || is_wp_error( $response ) ||
			200 !== wp_remote_retrieve_response_code( $response ) || '' === trim( wp_remote_retrieve_body( $response ) ) ) {
			throw new RuntimeException( 'Core version or health readback failed; reconcile before retrying.' );
		}
		return array( 'updated' => true, 'target_version' => $candidate->current, 'installed_version' => $installed,
			'rollback_supported' => false, 'readback_verified' => true, 'health_verified' => true );
	}

	/**
	 * Handle the cron list connector action.
	 *
	 * @return array Result of this operation.
	 */
	public function cron_list(): array {
		$cron  = _get_cron_array();
		$items = array();
		foreach ( (array) $cron as $timestamp => $hooks ) {
			foreach ( (array) $hooks as $hook => $events ) {
				foreach ( (array) $events as $key => $event ) {
								$items[] = array(
									'timestamp' => (int) $timestamp,
									'hook'      => (string) $hook,
									'schedule'  => $event['schedule'] ?? false,
									'args'      => $event['args'] ?? array(),
									'interval'  => $event['interval'] ?? null,
									'key'       => (string) $key,
								);
				}
			}
		}
		return array( 'events' => $items );
	}

	/**
	 * Handle the cron delete connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function cron_delete( array $payload, array $context ): array {
		if ( ! empty( $context['management_execution'] ) || ! empty( $context['management_rollback'] ) ) {
			return $this->managed_cron_mutation( 'cron.delete', $payload, $context );
		}
		$hook = isset( $payload['hook'] ) ? sanitize_key( (string) $payload['hook'] ) : '';
		if ( '' === $hook ) {
			throw new RuntimeException( 'hook is required.' );
		}
		if ( ! empty( $context['dry_run'] ) ) {
			return array(
				'would_clear'          => $hook,
				'_current_fingerprint' => Fingerprint::make( wp_next_scheduled( $hook ) ),
			);
		}
		$count = wp_clear_scheduled_hook( $hook, isset( $payload['args'] ) && is_array( $payload['args'] ) ? $payload['args'] : array(), true );
		if ( is_wp_error( $count ) || ! is_int( $count ) || $count < 0 ) {
			throw new RuntimeException( 'WordPress cron deletion failed.' );
		}
		return array(
			'cleared'            => (int) $count,
			'rollback_supported' => false,
		);
	}

	/**
	 * Handle the cron schedule connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function cron_schedule( array $payload, array $context ): array {
		if ( ! empty( $context['management_execution'] ) || ! empty( $context['management_rollback'] ) ) {
			return $this->managed_cron_mutation( 'cron.schedule', $payload, $context );
		}
		$hook       = isset( $payload['hook'] ) ? sanitize_key( (string) $payload['hook'] ) : '';
		$timestamp  = isset( $payload['timestamp'] ) ? (int) $payload['timestamp'] : time();
		$recurrence = isset( $payload['recurrence'] ) ? sanitize_key( (string) $payload['recurrence'] ) : '';
		$args       = isset( $payload['args'] ) && is_array( $payload['args'] ) ? $payload['args'] : array();
		if ( '' === $hook ) {
			throw new RuntimeException( 'hook is required.' );
		}
		$existing = wp_get_scheduled_event( $hook, $args );
		if ( ! $existing ) {
			throw new RuntimeException( 'cron.schedule only reschedules an existing hook with the exact argument set.' );
		}
		$state = array(
			'hook'               => $hook,
			'timestamp'          => $timestamp,
			'recurrence'         => $recurrence,
			'args'               => $args,
			'existing_timestamp' => (int) $existing->timestamp,
		);
		if ( ! empty( $context['dry_run'] ) ) {
			return array(
				'would_schedule'       => $state,
				'_current_fingerprint' => Fingerprint::make(
					array(
						'timestamp' => (int) $existing->timestamp,
						'schedule'  => $existing->schedule,
						'args'      => $existing->args,
					)
				),
			);
		}
		$result = '' === $recurrence ? wp_schedule_single_event( $timestamp, $hook, $args, true ) : wp_schedule_event( $timestamp, $recurrence, $hook, $args, true );
		if ( is_wp_error( $result ) || true !== $result ) {
			throw new RuntimeException( 'WordPress cron schedule failed.' );
		}
		return array(
			'scheduled'          => true,
			'event'              => $state,
			'rollback_supported' => false,
		);
	}

	/**
	 * Bounded future one-shot native cron recovery; never execute a hook.
	 * @param string $action Exact schedule/delete action.
	 * @param array  $payload Requested event identity.
	 * @param array  $context Trusted execution context.
	 * @return array Guarded result.
	 * @throws RuntimeException When native recovery cannot be verified.
	 */
	private function managed_cron_mutation( string $action, array $payload, array $context ): array {
		$hook = $payload['hook'] ?? null;
		$args = $payload['args'] ?? array();
		if ( ! current_user_can( 'manage_options' ) || ! is_string( $hook ) ||
			! preg_match( '/^[a-z][a-z0-9_]{2,100}\z/', $hook ) || 0 === strpos( $hook, 'wordpressconnector' ) ||
			! is_array( $args ) || array_values( $args ) !== $args || count( $args ) > 8 ) {
			throw new RuntimeException( 'Managed cron requires a bounded native event identity.' );
		}
		foreach ( $args as $arg ) {
			if ( ! is_int( $arg ) && ! is_bool( $arg ) && ( ! is_string( $arg ) || strlen( $arg ) > 256 ) ) {
				throw new RuntimeException( 'Managed cron requires bounded scalar arguments.' );
			}
		}
		$restoring = ! empty( $context['rollback_mode'] );
		$restore   = $payload['_cron_restore'] ?? null;
		$allowed   = $restoring ? array( 'hook', 'args', 'timestamp', '_cron_restore' ) : array( 'hook', 'args', 'timestamp', 'recurrence' );
		if ( array_diff( array_keys( $payload ), $allowed ) || '' !== ( $payload['recurrence'] ?? '' ) ) {
			throw new RuntimeException( 'Managed cron only supports one-shot events; unsolicited restore denied.' );
		}
		$cron   = $this->managed_cron_snapshot();
		$hash   = Fingerprint::make( array( 'site' => get_current_blog_id(), 'cron' => $cron ) );
		$key    = md5( maybe_serialize( $args ) );
		$margin = $restoring ? 300 : 90000;
		$times  = array();
		if ( ! empty( $context['management_native_readback'] ) && ! empty( $context['dry_run'] ) ) {
			return array( '_current_fingerprint' => $hash );
		}
		foreach ( $cron as $time => $hooks ) {
			if ( isset( $hooks[ $hook ][ $key ] ) ) {
				$event = $hooks[ $hook ][ $key ];
				if ( array( 'schedule' => false, 'args' => $args ) !== $event || ! is_int( $time ) || $time <= time() + $margin ) {
					throw new RuntimeException( 'Managed cron requires exact one-shot events beyond the recovery window.' );
				}
				$times[] = $time;
			}
		}
		$timestamp = $payload['timestamp'] ?? null;
		if ( $restoring ) {
			if ( ! is_array( $restore ) || ! is_string( $restore['expected_current_fingerprint'] ?? null ) ||
				! is_string( $restore['expected_restored_fingerprint'] ?? null ) || ! hash_equals( $restore['expected_current_fingerprint'], $hash ) ) {
				throw new RuntimeException( 'Stored-source cron recovery state changed.' );
			}
		} else {
			if ( 1 !== count( $times ) ) {
				throw new RuntimeException( 'Managed cron requires exactly one existing matching one-shot event.' );
			}
			if ( 'cron.delete' === $action && null === $timestamp ) {
				$timestamp = $times[0];
			}
			if ( 'cron.schedule' === $action && ( ! is_int( $timestamp ) || abs( $timestamp - $times[0] ) <= 600 ) ) {
				throw new RuntimeException( 'Managed cron schedule requires a distinct timestamp outside native duplicate window.' );
			}
		}
		if ( ! is_int( $timestamp ) || $timestamp <= time() + $margin ) {
			throw new RuntimeException( 'Managed cron timestamp is inside the recovery window.' );
		}
		$projected_cron = $cron;
		if ( 'cron.schedule' === $action ) {
			if ( in_array( $timestamp, $times, true ) ) {
				throw new RuntimeException( 'Managed cron target already exists.' );
			}
			$projected_cron[ $timestamp ][ $hook ][ $key ] = array( 'schedule' => false, 'args' => $args );
		} else {
			if ( ! in_array( $timestamp, $times, true ) ) {
				throw new RuntimeException( 'Managed cron deletion target is absent.' );
			}
			unset( $projected_cron[ $timestamp ][ $hook ][ $key ] );
			if ( empty( $projected_cron[ $timestamp ][ $hook ] ) ) {
				unset( $projected_cron[ $timestamp ][ $hook ] );
			}
			if ( empty( $projected_cron[ $timestamp ] ) ) {
				unset( $projected_cron[ $timestamp ] );
			}
		}
		$projected = Fingerprint::make( array( 'site' => get_current_blog_id(), 'cron' => $projected_cron ) );
		if ( $restoring && ! hash_equals( $restore['expected_restored_fingerprint'], $projected ) ) {
			throw new RuntimeException( 'Stored-source cron projection differs from original state.' );
		}
		$inverse  = 'cron.schedule' === $action ? 'cron.delete' : 'cron.schedule';
		$rollback = array( 'action' => $inverse, 'payload' => array( 'hook' => $hook, 'args' => $args, 'timestamp' => $timestamp, '_cron_restore' => array( 'expected_current_fingerprint' => $projected, 'expected_restored_fingerprint' => $hash ) ) );
		$result   = array( 'before' => array( 'fingerprint' => $hash ), 'after' => array( 'timestamp' => $timestamp, 'fingerprint' => $projected ), '_current_fingerprint' => $hash, '_rollback' => $rollback );
		if ( ! empty( $context['dry_run'] ) ) {
			return $result;
		}
		if ( ( ! $restoring && ( ! is_string( $context['expected_prewrite_fingerprint'] ?? null ) || ! hash_equals( $context['expected_prewrite_fingerprint'], $hash ) ) ) ||
			! hash_equals( $hash, Fingerprint::make( array( 'site' => get_current_blog_id(), 'cron' => $this->managed_cron_snapshot() ) ) ) ) {
			throw new RuntimeException( 'Managed cron changed before native write.' );
		}
		$changed = 'cron.schedule' === $action ? wp_schedule_single_event( $timestamp, $hook, $args, true ) : wp_unschedule_event( $timestamp, $hook, $args, true );
		if ( true !== $changed || ! hash_equals( $projected, Fingerprint::make( array( 'site' => get_current_blog_id(), 'cron' => $this->managed_cron_snapshot() ) ) ) ) {
			throw new RuntimeException( 'Managed cron exact native readback failed; reconcile before retrying.' );
		}
		return $result + array( 'readback_verified' => true, 'restored' => $restoring );
	}

	/**
	 * Observe exact native cron storage without scheduling, clearing or running it.
	 * @return array Persisted native cron map.
	 * @throws RuntimeException When native storage or scheduling hooks introduce uncertainty.
	 */
	private function managed_cron_snapshot(): array {
		foreach ( array( 'pre_schedule_event', 'schedule_event', 'pre_unschedule_event', 'pre_get_scheduled_event', 'pre_update_option_cron', 'pre_update_option' ) as $filter ) {
			if ( has_filter( $filter ) ) {
				throw new RuntimeException( 'Managed cron rejects overridden native scheduling or storage.' );
			}
		}
		$stored = OptionStorage::read( 'cron' );
		$map    = get_option( 'cron' );
		if ( ! is_array( $stored ) || ! is_array( $map ) || 2 !== ( $map['version'] ?? null ) ||
			maybe_serialize( $map ) !== $stored['value'] || strlen( $stored['value'] ) > 1000000 ) {
			throw new RuntimeException( 'Managed cron storage cannot be observed exactly.' );
		}
		unset( $map['version'] );
		return $map;
	}

	/**
	 * Handle the rewrite flush connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 */
	public function rewrite_flush( array $payload, array $context ): array {
		$hard = Input::bool( $payload, 'hard' );
		if ( ! empty( $context['dry_run'] ) ) {
			return array(
				'would_flush'          => true,
				'hard'                 => $hard,
				'_current_fingerprint' => Fingerprint::make( get_option( 'rewrite_rules', array() ) ),
			);
		}
		flush_rewrite_rules( $hard );
		return array(
			'flushed'            => true,
			'rollback_supported' => false,
		);
	}

	/**
	 * Handle the cache flush connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 */
	public function cache_flush( array $payload, array $context ): array {
		if ( ! empty( $context['dry_run'] ) ) {
			return array(
				'would_flush'          => true,
				'_current_fingerprint' => Fingerprint::make( array( 'cache' => 'current' ) ),
			);
		}
		return array(
			'flushed'            => wp_cache_flush(),
			'rollback_supported' => false,
		);
	}

	/**
	 * Handle the site list connector action.
	 *
	 * @param array $payload Request parameters.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function site_list( array $payload ): array {
		if ( ! is_multisite() ) {
			throw new RuntimeException( 'Not a multisite installation.' );
		}
		$sites = get_sites(
			array(
				'number' => isset( $payload['per_page'] ) ? max( 1, min( 100, (int) $payload['per_page'] ) ) : 50,
				'offset' => isset( $payload['offset'] ) ? max( 0, (int) $payload['offset'] ) : 0,
			)
		);
		return array( 'sites' => array_map( array( $this, 'site_snapshot' ), $sites ) );
	}

	/**
	 * Handle the site create connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function site_create( array $payload, array $context ): array {
		if ( ! is_multisite() ) {
			throw new RuntimeException( 'Not a multisite installation.' );
		}
		$domain = isset( $payload['domain'] ) ? strtolower( trim( (string) $payload['domain'] ) ) : '';
		$path   = isset( $payload['path'] ) ? '/' . trim( (string) $payload['path'], '/' ) . '/' : '/';
		if ( '' === $domain ) {
			throw new RuntimeException( 'domain is required.' );
		}
		$public = Input::bool( $payload, 'public', true );
		if ( ! empty( $context['dry_run'] ) ) {
			return array(
				'would_create'         => compact( 'domain', 'path', 'public' ),
				'_current_fingerprint' => Fingerprint::make( array( 'new_site' => $domain . $path ) ),
			);
		}
		$site_id = wp_insert_site(
			array(
				'domain'     => $domain,
				'path'       => $path,
				'network_id' => isset( $payload['network_id'] ) ? (int) $payload['network_id'] : get_current_network_id(),
				'public'     => (int) $public,
			)
		);
		if ( is_wp_error( $site_id ) || ! is_int( $site_id ) || $site_id <= 0 ) {
			throw new RuntimeException( 'WordPress site creation failed.' );
		}
		return array(
			'site'      => $this->site_snapshot( get_site( $site_id ) ),
			'_rollback' => array(
				'action'  => 'multisite.site.delete',
				'payload' => array( 'id' => (int) $site_id ),
			),
		);
	}

	/**
	 * Handle the site update connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function site_update( array $payload, array $context ): array {
		if ( ! is_multisite() ) {
			throw new RuntimeException( 'Not a multisite installation.' );
		}
		$id   = $this->require_site_id( $payload );
		$site = get_site( $id );
		if ( ! $site ) {
			throw new RuntimeException( 'Site not found.' );
		}
		$before = $this->site_snapshot( $site );
		$data   = array();
		foreach ( array( 'domain', 'path', 'registered', 'last_updated' ) as $field ) {
			if ( array_key_exists( $field, $payload ) ) {
				$data[ $field ] = (string) $payload[ $field ];
			}
		}
		foreach ( array( 'public', 'archived', 'mature', 'spam', 'deleted' ) as $field ) {
			if ( array_key_exists( $field, $payload ) ) {
				$data[ $field ] = (int) Input::bool( $payload, $field );
			}
		}
		if ( ! empty( $context['dry_run'] ) ) {
			return array(
				'before'               => $before,
				'changes'              => $data,
				'_current_fingerprint' => Fingerprint::make( $before ),
			);
		}
		$updated = wp_update_site( $id, $data );
		if ( is_wp_error( $updated ) || $id !== $updated ) {
			throw new RuntimeException( 'WordPress site update failed.' );
		}
		return array(
			'site'      => $this->site_snapshot( get_site( $id ) ),
			'_rollback' => array(
				'action'  => 'multisite.site.update',
				'payload' => $before,
			),
		);
	}

	/**
	 * Handle the site delete connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function site_delete( array $payload, array $context ): array {
		if ( ! is_multisite() ) {
			throw new RuntimeException( 'Not a multisite installation.' );
		}
		$id = $this->require_site_id( $payload );
		if ( get_main_site_id() === $id ) {
			throw new RuntimeException( 'Refusing to delete the main site.' );
		}
		$site = get_site( $id );
		if ( ! $site ) {
			throw new RuntimeException( 'Site not found.' );
		}
		$before = $this->site_snapshot( $site );
		if ( ! empty( $context['dry_run'] ) ) {
			return array(
				'before'               => $before,
				'_current_fingerprint' => Fingerprint::make( $before ),
			);
		}
		$deleted = wp_delete_site( $id );
		if ( is_wp_error( $deleted ) || ! $deleted instanceof \WP_Site || $id !== (int) $deleted->blog_id ) {
			throw new RuntimeException( 'WordPress site delete failed.' );
		}
		return array(
			'deleted'            => $id,
			'rollback_supported' => false,
		);
	}

	/**
	 * Handle the plugin directory search connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function plugin_directory_search( array $payload, array $context = array() ): array {
		// Registry supplies execution context; this read does not consume it.
		unset( $context );

		if ( array_diff( array_keys( $payload ), array( 'search', 'page', 'per_page' ) ) ) {
			throw new RuntimeException( 'Plugin directory search accepts only search, page and per_page.' );
		}
		$search = isset( $payload['search'] ) && is_string( $payload['search'] )
			? trim( sanitize_text_field( $payload['search'] ) ) : '';
		if ( strlen( $search ) < 2 || strlen( $search ) > 70 || preg_match( '/[\x00-\x1F\x7F<>]/', $search ) ) {
			throw new RuntimeException( 'Plugin directory query must contain 2–70 plain-text bytes.' );
		}
		$page  = isset( $payload['page'] ) && is_int( $payload['page'] ) ? $payload['page'] : 1;
		$limit = isset( $payload['per_page'] ) && is_int( $payload['per_page'] ) ? $payload['per_page'] : 10;
		if ( $page < 1 || $page > 20 || $limit < 1 || $limit > 20 ) {
			throw new RuntimeException( 'Plugin directory pagination is out of bounds.' );
		}
		require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
		$result = plugins_api(
			'query_plugins',
			array(
				'search'   => $search,
				'page'     => $page,
				'per_page' => $limit,
				'fields'   => array(
					'sections'          => false,
					'description'       => false,
					'short_description' => true,
				),
			)
		);
		if ( is_wp_error( $result ) || ! is_object( $result ) || ! isset( $result->plugins ) || ! is_array( $result->plugins ) ) {
			throw new RuntimeException( 'WordPress.org plugin directory could not be queried.' );
		}
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$installed = get_plugins();
		$items     = array();
		foreach ( array_slice( $result->plugins, 0, $limit ) as $plugin ) {
			if ( ! is_object( $plugin ) ) {
				continue;
			}
			$slug = isset( $plugin->slug ) ? (string) $plugin->slug : '';
			if ( ! preg_match( '/^[a-z0-9][a-z0-9-]{0,79}\z/', $slug ) ) {
				continue;
			}
			$matches = array();
			foreach ( $installed as $file => $meta ) {
				if ( dirname( $file ) === $slug || $file === $slug . '.php' ) {
					$matches[] = $file;
				}
			}
			$items[] = array(
				'slug'                   => $slug,
				'name'                   => sanitize_text_field( (string) ( $plugin->name ?? $slug ) ),
				'version'                => sanitize_text_field( (string) ( $plugin->version ?? '' ) ),
				'short_description'      => substr( sanitize_text_field( (string) ( $plugin->short_description ?? '' ) ), 0, 240 ),
				'requires'               => sanitize_text_field( (string) ( $plugin->requires ?? '' ) ),
				'requires_php'           => sanitize_text_field( (string) ( $plugin->requires_php ?? '' ) ),
				'tested'                 => sanitize_text_field( (string) ( $plugin->tested ?? '' ) ),
				'active_installs'        => isset( $plugin->active_installs ) ? (int) $plugin->active_installs : null,
				'already_installed'      => ! empty( $matches ),
				'installed_plugin_files' => $matches,
				'directory_url'          => 'https://wordpress.org/plugins/' . $slug . '/',
			);
		}
		return array(
			'source'        => 'WordPress.org plugins_api (filterable by installed plugins)',
			'query'         => $search,
			'page'          => $page,
			'plugins'       => $items,
			'results_total' => isset( $result->info ) && is_array( $result->info ) && isset( $result->info['results'] )
				? (int) $result->info['results']
				: ( isset( $result->info ) && is_object( $result->info ) && isset( $result->info->results )
					? (int) $result->info->results : null ),
			'read_only'     => true,
		);
	}

	/**
	 * Preserve the legacy PHP entrypoint; delegate to the canonical implementation.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 * @return array Result of this operation.
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	private function cron_run_compat( array $payload, array $context ): array {
		return $this->cron_run( $payload, $context );
	}

	/**
	 * Keep an administrator on the current site.
	 *
	 * @param \WP_User $user Account targeted by the operation.
	 * @throws RuntimeException When there is no other administrator.
	 */
	private function require_other_administrator( $user ): void {
		if ( ! in_array( 'administrator', (array) $user->roles, true ) ) {
			return;
		}
		$others = get_users(
			array(
				'blog_id' => get_current_blog_id(),
				'role'    => 'administrator',
				'exclude' => array( (int) $user->ID ),
				'number'  => 1,
				'fields'  => 'ID',
			)
		);
		try {
			$other_id = Input::positive_id( $others[0] ?? null );
		} catch ( RuntimeException $error ) {
			throw new RuntimeException( 'The last site administrator must remain an administrator.' );
		}
		$other = get_user_by( 'id', $other_id );
		if ( (int) $user->ID === $other_id || ! $other instanceof \WP_User || (int) $other->ID !== $other_id ||
			! in_array( 'administrator', (array) $other->roles, true ) ||
			! user_can( $other, 'manage_options' ) || ! user_can( $other, 'promote_users' ) ) {
			throw new RuntimeException( 'The last site administrator must remain an administrator.' );
		}
	}
}
