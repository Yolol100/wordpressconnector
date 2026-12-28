<?php
/**
 * Issues, verifies and restores protected WordPress plugin/theme recovery copies.
 *
 * @package WordPressConnector
 */

declare( strict_types = 1 );

namespace Webactueel\WordPressConnector\Adapters;

use RuntimeException;

/**
 * Binds a native upgrader backup to one exact update target.
 */
final class RecoveryPointProvider {
	private const OPTION_PREFIX = 'wpconnector_recovery_point_';
	private const MAX_FILES    = 10000;
	private const MAX_BYTES    = 536870912;

	/**
	 * Issue a durable, target-bound recovery point.
	 *
	 * @param array $payload Recovery target.
	 * @param array $context Authorized execution context.
	 * @return array Recovery point reference.
	 * @throws RuntimeException If the target cannot be backed up and verified.
	 * @throws \Throwable If the recovery verification provider raises an unexpected failure.
	 */
	public function issue( array $payload, array $context ): array {
		$action = isset( $payload['action'] ) && is_string( $payload['action'] ) ? $payload['action'] : '';
		$type   = isset( $payload['type'] ) && is_string( $payload['type'] ) ? $payload['type'] : '';
		$target = isset( $payload['target'] ) && is_string( $payload['target'] ) ? $payload['target'] : '';
		if ( array_diff( array_keys( $payload ), array( 'action', 'type', 'target' ) )
			|| ! in_array( $action, array( 'plugin.update', 'theme.update' ), true )
			|| ! in_array( $type, array( 'plugin', 'theme' ), true )
			|| ( 'plugin' === $type && 'plugin.update' !== $action )
			|| ( 'theme' === $type && 'theme.update' !== $action )
			|| '' === $target ) {
			throw new RuntimeException( 'recovery.issue requires an exact supported update action and target.' );
		}
		$target = $this->normalize_target( $type, $target );
		$scope = $this->managed_scope( $context );
		if ( null !== $scope ) {
			if ( 'plugin' === $type ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
				$installed = get_plugins();
				if ( ! isset( $installed[ $target ] ) || ! is_file( WP_PLUGIN_DIR . DIRECTORY_SEPARATOR . $target ) || is_link( WP_PLUGIN_DIR . DIRECTORY_SEPARATOR . $target ) ) {
					throw new RuntimeException( 'Managed recovery requires the exact installed plugin file.' );
				}
			} elseif ( ! wp_get_theme( $target )->exists() ) {
				throw new RuntimeException( 'Managed recovery requires the exact installed theme.' );
			}
			$actual = $this->directory_fingerprint( $this->target_path( $type, $target ) );
			if ( ! empty( $context['dry_run'] ) ) {
				return array( 'would_issue' => true, 'action' => $action, 'type' => $type, 'target' => $target,
					'current_fingerprint' => $actual, '_current_fingerprint' => $actual );
			}
			if ( ! is_string( $context['expected_prewrite_fingerprint'] ?? null ) || ! hash_equals( $actual, $context['expected_prewrite_fingerprint'] ) ) {
				throw new RuntimeException( 'Recovery target changed after preview; no point issued.' );
			}
		}
		if ( ! empty( $context['dry_run'] ) ) {
			return array(
				'would_issue' => true,
				'action' => $action,
				'type' => $type,
				'target' => $target,
				'target_fingerprint' => hash( 'sha256', $action . ':' . $type . ':' . $target ),
			);
		}
		if ( null === $scope ) {
			$this->cleanup_expired();
			// Preserve ordinary native maintenance, never broaden a scoped job.
			$this->migrate_legacy_recovery_points();
		}
		$normalized = $this->normalize_target( $type, $target );
		$source     = $this->target_path( $type, $normalized );
		$before     = $this->directory_fingerprint( $source );
		if ( null !== $scope && ! hash_equals( $before, $context['expected_prewrite_fingerprint'] ) ) {
			throw new RuntimeException( 'Recovery target changed before copy.' );
		}
		$this->filesystem_ready();
		$id          = bin2hex( random_bytes( 16 ) );
		$backup_root_kind = '';
		$backup_root = $this->backup_root( null, $backup_root_kind );
		$backup_path = $backup_root . DIRECTORY_SEPARATOR . $id;
		if ( ! $this->copy_directory( $source, $backup_path ) ) {
			throw new RuntimeException( 'The original plugin or theme could not be copied to protected recovery storage.' );
		}
		$backup_fingerprint = $this->directory_fingerprint( $backup_path );
		if ( ! hash_equals( $before, $backup_fingerprint ) ) {
			$this->remove_directory( $backup_path, $backup_root );
			throw new RuntimeException( 'Recovery backup failed independent content verification.' );
		}
		$record = array(
			'id' => $id,
			'provider' => 'wordpress-connector-protected-copy',
			'action' => $action,
			'type' => $type,
			'target' => $normalized,
			'backup' => array(
				'path' => $id,
				'root' => $backup_root_kind,
				'root_path' => $backup_root,
			),
			'fingerprint' => $before,
			'created_at' => time(),
			'expires_at' => time() + DAY_IN_SECONDS * 7,
			'state' => 'issued',
		);
		if ( null !== $scope ) {
			$record['management_scope'] = $scope;
		}
		$signature = $this->sign( $record );
		$record['signature'] = $signature;
		update_option( self::OPTION_PREFIX . $id, $record, false );
		if ( get_option( self::OPTION_PREFIX . $id, null ) !== $record ) {
			delete_option( self::OPTION_PREFIX . $id );
			$this->remove_directory( $backup_path, $backup_root );
			throw new RuntimeException( 'Recovery point metadata did not persist.' );
		}
		try {
			$this->index_recovery_point( $id );
			$this->verify( $id, $signature, $action, $type, $normalized, $scope );
		} catch ( \Throwable $error ) {
			delete_option( self::OPTION_PREFIX . $id );
			$this->remove_directory( $backup_path, $backup_root );
			if ( file_exists( $backup_path ) || is_link( $backup_path ) ) {
				throw new RuntimeException( 'Failed recovery snapshot remains on disk and its index entry was retained for cleanup.' );
			}
			$this->unindex_recovery_point( $id );
			throw $error;
		}
		if ( null !== $scope ) {
			return array( 'recovery_id' => $id, 'action' => $action, 'type' => $type, 'target' => $normalized,
				'backup_fingerprint' => $before, 'verified' => true, 'readback_verified' => true );
		}
		return array(
			'id' => $id,
			'signature' => $signature,
			'provider' => $record['provider'],
			'action' => $action,
			'type' => $type,
			'target' => $normalized,
			'expires_at' => $record['expires_at'],
			'verified' => true,
		);
	}

	/**
	 * Verify the signed recovery point and its still-present backup bytes.
	 *
	 * @param string $id Recovery point ID.
	 * @param string $signature Recovery point signature.
	 * @param string $action Expected update action.
	 * @param string $type Expected target type.
	 * @param string $target Expected target identity.
	 * @param array|null $scope Exact managed owner scope or null for ordinary native recovery.
	 * @return array Verified recovery record.
	 * @throws RuntimeException If the record or backup is missing or changed.
	 */
	public function verify( string $id, string $signature, string $action, string $type, string $target, ?array $scope = null ): array {
		if ( ! preg_match( '/^[a-f0-9]{32}$/D', $id ) || ! preg_match( '/^[a-f0-9]{64}$/D', $signature ) ) {
			throw new RuntimeException( 'Recovery point reference is malformed.' );
		}
		$record = get_option( self::OPTION_PREFIX . $id, null );
		if ( ! is_array( $record ) || ( $record['management_scope'] ?? null ) !== $scope || ! $this->record_accepts_signature( $record, $signature ) ) {
			throw new RuntimeException( 'Recovery point was not issued by this WordPress site.' );
		}
		$saved_signature = $record['signature'];
		unset( $record['signature'] );
		if ( ! hash_equals( $this->sign( $record ), $saved_signature )
			|| ( $record['state'] ?? null ) !== 'issued'
			|| (int) ( $record['expires_at'] ?? 0 ) < time()
			|| ( $record['action'] ?? null ) !== $action
			|| ( $record['type'] ?? null ) !== $type
			|| ( $record['target'] ?? null ) !== $this->normalize_target( $type, $target ) ) {
			throw new RuntimeException( 'Recovery point signature, scope or expiry is invalid.' );
		}
		$backup_path = $this->backup_path( $record['backup'] );
		if ( ! hash_equals( (string) $record['fingerprint'], $this->directory_fingerprint( $backup_path ) ) ) {
			throw new RuntimeException( 'Recovery backup is missing or its contents changed.' );
		}
		$record['signature'] = $saved_signature;
		return $record;
	}

	/**
	 * Resolve the exact owner binding and epoch from a trusted dispatch context.
	 *
	 * @param array $context Trusted execution context.
	 * @return array|null
	 * @throws RuntimeException If the operation cannot be verified.
	 */
	private function managed_scope( array $context ): ?array {
		if ( ! array_key_exists( 'management_recovery_scope', $context ) ) {
			return null;
		}
		$scope = $context['management_recovery_scope'];
		if ( ! is_array( $scope ) || array_keys( $scope ) !== array( 'binding', 'epoch', 'owner' ) ||
			! is_string( $scope['binding'] ) || 1 !== preg_match( '/^[a-f0-9]{32}\z/', $scope['binding'] ) ||
			! is_string( $scope['epoch'] ) || 1 !== preg_match( '/^[a-f0-9]{64}\z/', $scope['epoch'] ) ||
			! is_int( $scope['owner'] ) || $scope['owner'] < 1 || get_current_user_id() !== $scope['owner'] ) {
			throw new RuntimeException( 'Invalid recovery owner binding.' );
		}
		return $scope;
	}

	/**
	 * Read only an opaque reference bound to the current signed owner grant.
	 *
	 * @param string $id Opaque recovery point ID.
	 * @param string $action Exact update action.
	 * @param string $type Target kind.
	 * @param string $target Exact target ID.
	 * @param array $context Trusted execution context.
	 * @return array
	 * @throws RuntimeException If the operation cannot be verified.
	 */
	public function managed_reference( string $id, string $action, string $type, string $target, array $context ): array {
		$scope = $this->managed_scope( $context );
		if ( null === $scope || 1 !== preg_match( '/^[a-f0-9]{32}\z/', $id ) ) {
			throw new RuntimeException( 'Managed recovery requires an exact owner grant and point ID.' );
		}
		$record = get_option( self::OPTION_PREFIX . $id, null );
		if ( ! is_array( $record ) || ! is_string( $record['signature'] ?? null ) ) {
			throw new RuntimeException( 'Managed recovery reference unavailable.' );
		}
		return $this->verify( $id, $record['signature'], $action, $type, $target, $scope );
	}

	/**
	 * Read back a local bounded target directory under the same signed point.
	 *
	 * @param array $record Verified recovery point record.
	 * @return string
	 */
	public function managed_target_fingerprint( array $record ): string {
		return $this->directory_fingerprint( $this->target_path( $record['type'], $record['target'] ) );
	}

	/**
	 * Bind successful update provenance to the consumed update entitlement.
	 *
	 * @param string $id Opaque recovery point ID.
	 * @param string $action Exact update action.
	 * @param string $type Target kind.
	 * @param string $target Exact target ID.
	 * @param array $context Trusted execution context.
	 * @return string
	 * @throws RuntimeException If the operation cannot be verified.
	 */
	public function managed_mark_updated( string $id, string $action, string $type, string $target, array $context ): string {
		$record = $this->managed_reference( $id, $action, $type, $target, $context );
		$request = $context['request_id'] ?? null;
		if ( isset( $record['managed_update_job'] ) || ! is_string( $request ) || 1 !== preg_match( '/^management-exec-[a-f0-9]{32}\z/', $request ) ) {
			throw new RuntimeException( 'Recovery update entitlement was already used or is invalid.' );
		}
		$after = $this->managed_target_fingerprint( $record );
		if ( hash_equals( $record['fingerprint'], $after ) ) {
			throw new RuntimeException( 'Updated target did not change; reconcile before retrying.' );
		}
		$record['managed_update_job'] = $request;
		$record['managed_post_fingerprint'] = $after;
		unset( $record['signature'] );
		$record['signature'] = $this->sign( $record );
		update_option( self::OPTION_PREFIX . $id, $record, false );
		if ( get_option( self::OPTION_PREFIX . $id, null ) !== $record ) {
			throw new RuntimeException( 'Managed update provenance could not be verified; reconcile before retrying.' );
		}
		return $after;
	}

	/**
	 * Restore one verified native recovery point.
	 *
	 * @param array $payload Recovery reference.
	 * @param array $context Execution context.
	 * @return array Restore result.
	 * @throws RuntimeException If restore readback fails.
	 */
	public function restore( array $payload, array $context ): array {
		if ( empty( $context['rollback_mode'] )
			|| array_diff( array_keys( $payload ), array( 'id', 'signature', 'action', 'type', 'target' ) ) ) {
			throw new RuntimeException( 'recovery.restore is available only through a validated Connector rollback.' );
		}
		$id        = (string) ( $payload['id'] ?? '' );
		$signature = (string) ( $payload['signature'] ?? '' );
		$action    = (string) ( $payload['action'] ?? '' );
		$type      = (string) ( $payload['type'] ?? '' );
		$target    = (string) ( $payload['target'] ?? '' );
		$scope = $this->managed_scope( $context );
		if ( null !== $scope ) {
			$record = $this->managed_reference( $id, $action, $type, $target, $context );
			if ( ! is_string( $record['managed_update_job'] ?? null ) || ! is_string( $record['managed_post_fingerprint'] ?? null ) ||
				! hash_equals( $record['signature'], $signature ) || ! hash_equals( $record['managed_post_fingerprint'], $this->managed_target_fingerprint( $record ) ) ) {
				throw new RuntimeException( 'Managed restoration lacks verified update provenance or target changed.' );
			}
			$expected = $record['managed_post_fingerprint'];
			if ( ! empty( $context['dry_run'] ) ) {
				return array( 'would_restore' => true, 'verified' => true, 'recovery_id' => $id, 'action' => $action,
					'type' => $type, 'target' => $record['target'], 'backup_fingerprint' => $record['fingerprint'], 'current_fingerprint' => $expected, '_current_fingerprint' => $expected );
			}
			if ( ! is_string( $context['expected_prewrite_fingerprint'] ?? null ) || ! hash_equals( $expected, $context['expected_prewrite_fingerprint'] ) ) {
				throw new RuntimeException( 'Managed recovery fingerprint does not match approved preview.' );
			}
		}
		try {
			$record = $this->verify( $id, $signature, $action, $type, $target, $scope );
		} catch ( RuntimeException $verification_error ) {
			$legacy_record = get_option( self::OPTION_PREFIX . $id, null );
			$legacy_backup = is_array( $legacy_record ) ? ( $legacy_record['backup'] ?? null ) : null;
			$authenticated_legacy = null === $scope && 'Recovery backup ID exists in more than one external root.' === $verification_error->getMessage()
				&& is_array( $legacy_record )
				&& is_array( $legacy_backup )
				&& in_array( $legacy_backup['root'] ?? 'legacy-wp-content', array( 'legacy-wp-content', 'wp-content-protected-v1' ), true )
				&& $this->record_accepts_signature( $legacy_record, $signature )
				&& ( $legacy_record['id'] ?? null ) === $id
				&& ( $legacy_record['action'] ?? null ) === $action
				&& ( $legacy_record['type'] ?? null ) === $type
				&& ( $legacy_record['target'] ?? null ) === $this->normalize_target( $type, $target )
				&& 'issued' === ( $legacy_record['state'] ?? null )
				&& (int) ( $legacy_record['expires_at'] ?? 0 ) >= time();
			if ( ! $authenticated_legacy ) {
				throw $verification_error;
			}
			// A signed legacy record plus one verified external copy is an
			// interrupted migration. Authenticate before resuming it here.
			$this->cleanup_expired();
			$this->migrate_legacy_recovery_points();
			$record = $this->verify( $id, $signature, $action, $type, $target, $scope );
		}
		if ( in_array( $record['backup']['root'] ?? 'legacy-wp-content', array( 'legacy-wp-content', 'wp-content-protected-v1' ), true ) ) {
			// Authenticate the original reference above before this authorized
			// rollback path performs cleanup or any legacy storage migration.
			$this->cleanup_expired();
			$this->migrate_legacy_recovery_points();
			$record = $this->verify(
				$id,
				$signature,
				$action,
				$type,
				$target,
				$scope
			);
		}
		if ( isset( $record['legacy_record'], $record['legacy_signature'] ) ) {
			// Finish any authenticated source cleanup before changing the signed
			// record to restored, so a later issue can safely retry cleanup.
			$this->migrate_legacy_recovery_points();
			$record = $this->verify( $id, $signature, $action, $type, $target, $scope );
		}
		$this->filesystem_ready();
		$backup_path = $this->backup_path( $record['backup'] );
		$target_path = $this->target_path( $record['type'], $record['target'] );
		$rollback_path = dirname( $target_path ) . DIRECTORY_SEPARATOR . '.wpconnector-restore-' . $record['id'];
		if ( null !== $scope && ! hash_equals( $expected, $this->directory_fingerprint( $target_path ) ) ) {
			throw new RuntimeException( 'Managed target changed before restore.' );
		}
		$had_target = file_exists( $target_path );
		if ( file_exists( $rollback_path ) || ( $had_target && ! $this->filesystem()->move( $target_path, $rollback_path, false ) ) ) {
			throw new RuntimeException( 'Current update files could not be quarantined before recovery.' );
		}
		try {
			if ( ! $this->copy_directory( $backup_path, $target_path )
				|| ! hash_equals( $record['fingerprint'], $this->directory_fingerprint( $target_path ) ) ) {
				throw new RuntimeException( 'Restored files failed independent content verification.' );
			}
		} catch ( \Throwable $error ) {
			$failed_path = dirname( $target_path ) . DIRECTORY_SEPARATOR . '.wpconnector-failed-' . $record['id'];
			if ( is_dir( $target_path ) && ! $this->filesystem()->move( $target_path, $failed_path, false ) ) {
				throw new RuntimeException( 'Recovery failed and the partial target could not be quarantined; manual filesystem recovery is required.' );
			}
			$this->remove_directory( $failed_path, dirname( $target_path ) );
			if ( $had_target && ! $this->filesystem()->move( $rollback_path, $target_path, false ) ) {
				throw new RuntimeException( 'Recovery failed and the updated files could not be put back; manual filesystem recovery is required.' );
			}
			throw new RuntimeException( $had_target
				? 'Recovery copy failed; the previous update target was restored.'
				: 'Recovery copy failed; the partial target was removed. The original target was already missing.' );
		}
		if ( $had_target ) {
			$this->remove_directory( $rollback_path, dirname( $target_path ) );
		}
		$record['state'] = 'restored';
		$record['restored_at'] = time();
		unset( $record['signature'] );
		$record['signature'] = $this->sign( $record );
		update_option( self::OPTION_PREFIX . $record['id'], $record, false );
		$saved = get_option( self::OPTION_PREFIX . $record['id'], null );
		$saved_signature = is_array( $saved ) ? (string) ( $saved['signature'] ?? '' ) : '';
		if ( ! is_array( $saved ) || 'restored' !== ( $saved['state'] ?? null )
			|| ! hash_equals( (string) $record['signature'], $saved_signature ) ) {
			throw new RuntimeException( 'Recovery restore state did not persist; manual reconciliation is required.' );
		}
		unset( $saved['signature'] );
		if ( ! hash_equals( $saved_signature, $this->sign( $saved ) ) ) {
			throw new RuntimeException( 'Persisted recovery restore state failed its signature readback.' );
		}
		if ( null !== $scope ) {
			$restored = $this->directory_fingerprint( $target_path );
			if ( ! hash_equals( $record['fingerprint'], $restored ) ) {
				throw new RuntimeException( 'Managed restored target changed before final readback.' );
			}
			return array( 'restored' => true, 'readback_verified' => true, 'verified' => true, 'recovery_id' => $id,
				'action' => $action, 'type' => $type, 'target' => $record['target'], 'backup_fingerprint' => $record['fingerprint'], 'restored_fingerprint' => $restored );
		}
		return array( 'restored' => true, 'readback_verified' => true, 'target' => $record['target'] );
	}


	/**
	 * Remove expired local recovery copies and their non-autoloaded records.
	 *
	 * @throws RuntimeException If recovery storage cannot be inspected safely.
	 */
	private function cleanup_expired(): void {
		$index = get_option( 'wpconnector_recovery_point_index', array() );
		if ( ! is_array( $index ) ) {
			throw new RuntimeException( 'Recovery point expiry index is invalid.' );
		}
		$ids = array();
		foreach ( $index as $id ) {
			if ( is_string( $id ) && preg_match( '/^[a-f0-9]{32}$/D', $id ) ) {
				$ids[] = $id;
			}
		}
		$external_roots = array_values( $this->external_backup_roots() );
		$legacy_roots = $this->legacy_backup_roots();
		$roots = array_merge( $external_roots, $legacy_roots );
		foreach ( $roots as $root ) {
			if ( ! is_dir( $root ) ) {
				continue;
			}
			$real_root = realpath( $root );
			if ( false === $real_root || is_link( $root ) ) {
				throw new RuntimeException( 'Recovery storage root cannot be inspected safely.' );
			}
			$entries = new \DirectoryIterator( $real_root );
			$count = 0;
			foreach ( $entries as $entry ) {
				if ( $entry->isDot() ) {
					continue;
				}
				$name = $entry->getFilename();
				if ( ! preg_match( '/^[a-f0-9]{32}$/D', $name ) ) {
					continue;
				}
				if ( $entry->isLink() || ! $entry->isDir() ) {
					throw new RuntimeException( 'A recovery storage entry is not a regular directory.' );
				}
				$ids[] = $name;
				++$count;
				if ( $count > 1000 ) {
					throw new RuntimeException( 'Recovery cleanup exceeded its bounded directory scan.' );
				}
			}
		}
		$ids = array_values( array_unique( $ids ) );
		if ( count( $ids ) > 1000 ) {
			throw new RuntimeException( 'Recovery cleanup exceeded its bounded record scan.' );
		}
		$remaining = array();
		foreach ( $ids as $id ) {
			$name = self::OPTION_PREFIX . $id;
			$record = get_option( $name, null );
			if ( ! is_array( $record ) ) {
				// Only private per-site roots can prove an unowned directory is
				// ours to remove; shared legacy roots may belong to another site.
				foreach ( $external_roots as $root ) {
					$orphan = $root . DIRECTORY_SEPARATOR . $id;
					if ( file_exists( $orphan ) || is_link( $orphan ) ) {
						$this->remove_directory( $orphan );
						if ( file_exists( $orphan ) || is_link( $orphan ) ) {
							throw new RuntimeException( 'An unregistered recovery directory could not be removed.' );
						}
					}
				}
				continue;
			}
			$expired = (int) ( $record['expires_at'] ?? 0 ) < time();
			if ( $expired && 'wordpress-connector-protected-copy' === ( $record['provider'] ?? null )
				&& is_array( $record['backup'] ?? null ) ) {
				if ( ! $this->record_accepts_signature( $record, (string) ( $record['signature'] ?? '' ) ) ) {
					throw new RuntimeException( 'An expired recovery record signature is invalid.' );
				}
				if ( isset( $record['legacy_record'], $record['legacy_signature'] ) ) {
					$saved_record = $record;
					$this->migrate_legacy_recovery_points();
					$record = get_option( $name, null );
					if ( ! is_array( $record ) || $record !== $saved_record
						|| ! $this->record_accepts_signature( $record, (string) ( $record['signature'] ?? '' ) ) ) {
						throw new RuntimeException( 'An expired migrated recovery record changed while legacy cleanup resumed.' );
					}
				}
				$backup_path = $this->backup_path( $record['backup'], true );
				if ( file_exists( $backup_path ) || is_link( $backup_path ) ) {
					$this->remove_directory( $backup_path, dirname( $backup_path ) );
					if ( file_exists( $backup_path ) || is_link( $backup_path ) ) {
						throw new RuntimeException( 'An expired recovery directory could not be removed.' );
					}
				}
				delete_option( $name );
				if ( null !== get_option( $name, null ) ) {
					throw new RuntimeException( 'An expired recovery record could not be deleted.' );
				}
				continue;
			}
			$remaining[] = $id;
		}
		$remaining = array_values( array_unique( $remaining ) );
		update_option( 'wpconnector_recovery_point_index', $remaining, false );
		if ( get_option( 'wpconnector_recovery_point_index', null ) !== $remaining ) {
			throw new RuntimeException( 'Recovery point expiry index cleanup did not persist.' );
		}
	}

	/**
	 * Normalize and validate an installed plugin file or theme stylesheet.
	 *
	 * @param string $type Recovery target type.
	 * @param string $target Recovery target identity.
	 * @return string Normalized target.
	 * @throws RuntimeException If the target identity is invalid.
	 */
	private function normalize_target( string $type, string $target ): string {
		if ( 'plugin' === $type && preg_match( '/^[A-Za-z0-9._-]+\/[A-Za-z0-9._-]+\.php$/D', $target ) && '.' !== dirname( $target ) ) {
			return $target;
		}
		if ( 'theme' === $type && preg_match( '/^[a-z0-9][a-z0-9._-]{0,79}$/D', $target ) ) {
			return $target;
		}
		throw new RuntimeException( 'Recovery target identity is invalid.' );
	}

	/**
	 * Resolve the exact target directory.
	 *
	 * @param string $type Recovery target type.
	 * @param string $target Recovery target identity.
	 * @return string Resolved or future target path.
	 * @throws RuntimeException If the target root is outside WordPress content.
	 */
	private function target_path( string $type, string $target ): string {
		$root = realpath( 'plugin' === $type ? WP_PLUGIN_DIR : get_theme_root( $target ) );
		$content_root = realpath( WP_CONTENT_DIR );
		if ( false === $root || false === $content_root
			|| 0 !== strpos( $root, rtrim( $content_root, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR ) ) {
			throw new RuntimeException( 'Recovery target root is missing or outside the WordPress content filesystem.' );
		}
		$relative = 'plugin' === $type ? dirname( $target ) : $target;
		$path = $root . DIRECTORY_SEPARATOR . $relative;
		if ( file_exists( $path ) ) {
			$real = realpath( $path );
			if ( is_link( $path ) || false === $real || ! is_dir( $real ) || dirname( $real ) !== $root ) {
				throw new RuntimeException( 'Recovery target directory is unsafe or outside its WordPress root.' );
			}
			return $real;
		}
		return $path;
	}


	/**
	 * Require direct filesystem access for deterministic backup verification.
	 *
	 * @throws RuntimeException If direct filesystem access is unavailable.
	 */
	private function filesystem_ready(): void {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		if ( ! function_exists( 'get_filesystem_method' ) || ! function_exists( 'WP_Filesystem' ) || 'direct' !== get_filesystem_method() || true !== WP_Filesystem() ) {
			throw new RuntimeException( 'Recovery points require direct WordPress filesystem access.' );
		}
	}

	/**
	 * Resolve a private recovery directory outside the public document root.
	 *
	 * @param string|null $temporary_root_override Optional temporary-root test override.
	 * @param string|null $root_kind Output typed root ID.
	 * @return string Protected recovery root.
	 * @throws RuntimeException If no private external location can be secured.
	 */
	private function backup_root( ?string $temporary_root_override = null, ?string &$root_kind = null ): string {
		try {
			$document_root = $this->document_root();
		} catch ( \Throwable $error ) {
			unset( $error );
			throw new RuntimeException( 'recovery_storage_unavailable: the public document root could not be established safely.' );
		}
		foreach ( $this->external_backup_roots( $temporary_root_override ) as $kind => $candidate_root ) {
			$parent = realpath( dirname( $candidate_root ) );
			if ( false === $parent || ! is_dir( $parent ) || $this->path_is_within( $parent, $document_root ) ) {
				continue;
			}
			$root = $parent . DIRECTORY_SEPARATOR . basename( $candidate_root );
			try {
				if ( is_link( $root ) || ( ! is_dir( $root ) && ! wp_mkdir_p( $root ) ) ) {
					throw new RuntimeException( 'Recovery storage directory could not be created safely.' );
				}
				$real = realpath( $root );
				if ( false === $real || dirname( $real ) !== $parent || $this->path_is_within( $real, $document_root )
					|| ! $this->filesystem()->chmod( $real, 0700 ) ) {
					throw new RuntimeException( 'Recovery storage directory could not be secured outside the document root.' );
				}
				$permissions = fileperms( $real );
				if ( false === $permissions || 0700 !== ( $permissions & 0777 ) ) {
					throw new RuntimeException( 'Recovery storage permissions did not verify as 0700.' );
				}
				$root_kind = $kind;
				return $real;
			} catch ( \Throwable $error ) {
				unset( $error );
				continue;
			}
		}
		throw new RuntimeException(
			'recovery_storage_unavailable: no writable, verified directory exists outside the document root.',
			0
		);
	}

	/**
	 * Return deterministic external roots without creating or changing them.
	 *
	 * @param string|null $temporary_root_override Optional test-only temporary-root override.
	 * @return array<string,string> Typed root IDs mapped to expected paths.
	 */
	private function external_backup_roots( ?string $temporary_root_override = null ): array {
		$document_root = $this->document_root();
		$site_key = hash( 'sha256', $this->site_identity() );
		$temporary_root = null === $temporary_root_override
			? ( function_exists( 'apply_filters' ) ? apply_filters( 'wpconnector_recovery_temporary_root', sys_get_temp_dir() ) : sys_get_temp_dir() )
			: $temporary_root_override;
		$roots = array(
			'external-sibling-v1' => dirname( $document_root ) . DIRECTORY_SEPARATOR . '.wpconnector-recovery-' . $site_key,
		);
		$temporary_parent = is_string( $temporary_root ) && '' !== $temporary_root ? realpath( $temporary_root ) : false;
		if ( false !== $temporary_parent && is_dir( $temporary_parent ) && ! $this->path_is_within( $temporary_parent, $document_root ) ) {
			$roots['external-temporary-v1'] = $temporary_parent . DIRECTORY_SEPARATOR . 'wpconnector-recovery-' . $site_key;
		}
		return $roots;
	}

	/**
	 * Resolve a stable per-site identity without requiring a full WordPress URL API in contract contexts.
	 *
	 * @return string Stable site identity.
	 */
	private function site_identity(): string {
		if ( function_exists( 'home_url' ) ) {
			$identity = home_url( '/' );
		} elseif ( function_exists( 'site_url' ) ) {
			$identity = site_url( '/' );
		} else {
			$identity = ABSPATH;
		}
		return rtrim( (string) $identity, '/\\' );
	}
	/**
	 * Resolve the active web root for HTTP and WP-CLI requests.
	 *
	 * In WP-CLI, the WordPress installation may be nested below the public
	 * document root. Derive that boundary from the site_url() path and ABSPATH,
	 * or require an explicit WPCONNECTOR_RECOVERY_DOCUMENT_ROOT override.
	 *
	 * @return string Canonical document root.
	 * @throws RuntimeException If the web root cannot be established.
	 */
	private function document_root(): string {
		$is_cli = ( defined( 'WP_CLI' ) && WP_CLI ) || in_array( PHP_SAPI, array( 'cli', 'phpdbg' ), true );
		if ( ! $is_cli ) {
			if ( ! isset( $_SERVER['DOCUMENT_ROOT'] ) || ! is_string( $_SERVER['DOCUMENT_ROOT'] ) || '' === $_SERVER['DOCUMENT_ROOT'] ) {
				throw new RuntimeException( 'The HTTP document root is unavailable; recovery storage is disabled.' );
			}
			$root = realpath( sanitize_text_field( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) ) );
			if ( false !== $root && is_dir( $root ) ) {
				return $root;
			}
			throw new RuntimeException( 'The HTTP document root could not be resolved safely.' );
		}
		if ( defined( 'WPCONNECTOR_RECOVERY_DOCUMENT_ROOT' ) && is_string( WPCONNECTOR_RECOVERY_DOCUMENT_ROOT ) && '' !== WPCONNECTOR_RECOVERY_DOCUMENT_ROOT ) {
			$configured_root = realpath( WPCONNECTOR_RECOVERY_DOCUMENT_ROOT );
			if ( false !== $configured_root && is_dir( $configured_root ) ) {
				return $configured_root;
			}
			throw new RuntimeException( 'The configured WP-CLI document root could not be resolved safely.' );
		}
		$wordpress_root = realpath( ABSPATH );
		if ( false === $wordpress_root || ! is_dir( $wordpress_root ) ) {
			throw new RuntimeException( 'The WordPress installation root could not be resolved safely.' );
		}
		if ( ! function_exists( 'site_url' ) ) {
			throw new RuntimeException( 'WP-CLI recovery requires site_url() to establish the public document root.' );
		}
		$site_path = function_exists( 'wp_parse_url' ) ? wp_parse_url( site_url( '/' ), PHP_URL_PATH ) : false;
		$site_path = is_string( $site_path ) ? trim( rawurldecode( $site_path ), '/' ) : '';
		if ( '' === $site_path ) {
			if ( is_file( $wordpress_root . DIRECTORY_SEPARATOR . 'index.php' )
				&& is_dir( $wordpress_root . DIRECTORY_SEPARATOR . 'wp-admin' )
				&& is_dir( $wordpress_root . DIRECTORY_SEPARATOR . 'wp-includes' ) ) {
				return $wordpress_root;
			}
			throw new RuntimeException( 'WP-CLI could not establish the public document root for this installation.' );
		}
		$suffix = DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $site_path );
		$matches = DIRECTORY_SEPARATOR === '\\'
			? 0 === strcasecmp( substr( $wordpress_root, -strlen( $suffix ) ), $suffix )
			: substr( $wordpress_root, -strlen( $suffix ) ) === $suffix;
		if ( ! $matches ) {
			throw new RuntimeException( 'WP-CLI site_url() path does not match ABSPATH; configure WPCONNECTOR_RECOVERY_DOCUMENT_ROOT explicitly.' );
		}
		$root_path = substr( $wordpress_root, 0, -strlen( $suffix ) );
		$root = realpath( $root_path );
		if ( false === $root || ! is_dir( $root ) ) {
			throw new RuntimeException( 'WP-CLI could not resolve the public parent directory.' );
		}
		return $root;
	}

	/**
	 * Check whether a canonical path is the same as or nested under a parent.
	 *
	 * @param string $path Candidate path.
	 * @param string $parent_path Parent path.
	 * @return bool Whether the candidate is inside the parent.
	 */
	private function path_is_within( string $path, string $parent_path ): bool {
		$path = rtrim( $path, DIRECTORY_SEPARATOR );
		$parent_path = rtrim( $parent_path, DIRECTORY_SEPARATOR );
		if ( '\\' === DIRECTORY_SEPARATOR ) {
			$path = strtolower( $path );
			$parent_path = strtolower( $parent_path );
		}
		if ( DIRECTORY_SEPARATOR === $parent_path ) {
			return 0 === strpos( $path, DIRECTORY_SEPARATOR );
		}
		return $path === $parent_path || 0 === strpos( $path, $parent_path . DIRECTORY_SEPARATOR );
	}

	/**
	 * Resolve legacy wp-content roots for authenticated migration and cleanup.
	 *
	 * @return array<string> Legacy recovery roots.
	 * @throws RuntimeException If the legacy root is unsafe.
	 */
	private function legacy_backup_roots(): array {
		$content = realpath( WP_CONTENT_DIR );
		if ( false === $content || is_link( WP_CONTENT_DIR ) ) {
			throw new RuntimeException( 'recovery_migration_failed: WordPress content root is unsafe.' );
		}
		$roots = array(
			$content . DIRECTORY_SEPARATOR . 'wpconnector-recovery',
			$content . DIRECTORY_SEPARATOR . '.wpconnector-recovery' . DIRECTORY_SEPARATOR . hash( 'sha256', $this->site_identity() ),
		);
		if ( is_link( $content . DIRECTORY_SEPARATOR . '.wpconnector-recovery' ) ) {
			throw new RuntimeException( 'recovery_migration_failed: the hidden legacy recovery parent is a symbolic link.' );
		}
		foreach ( $roots as $root ) {
			if ( is_link( $root ) ) {
				throw new RuntimeException( 'recovery_migration_failed: a legacy recovery root is a symbolic link.' );
			}
			$real = realpath( $root );
			if ( false !== $real && ( dirname( $real ) !== $content && dirname( dirname( $real ) ) !== $content ) ) {
				throw new RuntimeException( 'recovery_migration_failed: a legacy recovery root resolved outside wp-content.' );
			}
		}
		return $roots;
	}

	/**
	 * Move valid legacy recovery copies only from an authorized mutation path.
	 *
	 * @throws RuntimeException If a legacy point cannot be migrated safely.
	 */
	private function migrate_legacy_recovery_points(): void {
		$this->filesystem_ready();
		$destination_root_kind = '';
		$destination_root = $this->backup_root( null, $destination_root_kind );
		$external_roots = $this->external_backup_roots();
		foreach ( $this->legacy_backup_roots() as $legacy_root ) {
			if ( ! is_dir( $legacy_root ) ) {
				continue;
			}
			$entries = new \DirectoryIterator( $legacy_root );
			foreach ( $entries as $entry ) {
				if ( $entry->isDot() ) {
					continue;
				}
				$id = $entry->getFilename();
				if ( ! preg_match( '/^[a-f0-9]{32}$/D', $id ) ) {
					continue;
				}
				if ( $entry->isLink() || ! $entry->isDir() ) {
					throw new RuntimeException( 'recovery_migration_failed: a legacy recovery entry is not a regular directory.' );
				}
				$source = $legacy_root . DIRECTORY_SEPARATOR . $id;
				$record_key = self::OPTION_PREFIX . $id;
				$record = get_option( $record_key, null );
				if ( ! is_array( $record ) ) {
					continue;
				}
				if ( ( $record['id'] ?? null ) !== $id || ! is_array( $record['backup'] ?? null )
					|| ( $record['backup']['path'] ?? null ) !== $id ) {
					throw new RuntimeException( 'recovery_migration_failed: legacy recovery record identity is invalid.' );
				}
				$has_migration_metadata = array_key_exists( 'legacy_record', $record )
					|| array_key_exists( 'legacy_signature', $record )
					|| array_key_exists( 'migration_manifest', $record );
				if ( $has_migration_metadata ) {
					$legacy_record    = $record['legacy_record'] ?? null;
					$legacy_signature = $record['legacy_signature'] ?? null;
					if ( ! is_array( $legacy_record ) || ! is_string( $legacy_signature )
						|| ! $this->record_accepts_signature( $record, $legacy_signature )
						|| ( $legacy_record['id'] ?? null ) !== $id
						|| ! is_array( $legacy_record['backup'] ?? null )
						|| ( $legacy_record['backup']['path'] ?? null ) !== $id ) {
						throw new RuntimeException( 'recovery_migration_failed: committed migration metadata is not bound to its original legacy reference.' );
					}
					$external_path = $this->backup_path( $record['backup'] );
					$fingerprint   = (string) ( $record['fingerprint'] ?? '' );
					$manifest      = $record['migration_manifest'] ?? null;
					if ( '' === $fingerprint || ! is_dir( $external_path )
						|| ! hash_equals( $fingerprint, $this->directory_fingerprint( $external_path ) ) ) {
						throw new RuntimeException( 'recovery_migration_failed: committed external snapshot failed full verification.' );
					}
					if ( is_array( $manifest ) ) {
						$this->assert_migration_manifest( $external_path, $manifest, false );
					}
					if ( file_exists( $source ) || is_link( $source ) ) {
						if ( is_link( $source ) ) {
							throw new RuntimeException( 'recovery_migration_failed: legacy cleanup source became a symbolic link.' );
						}
						if ( is_array( $manifest ) ) {
							$this->assert_migration_manifest( $source, $manifest, true );
						} elseif ( ! hash_equals( $fingerprint, $this->directory_fingerprint( $source ) ) ) {
							throw new RuntimeException( 'recovery_migration_failed: legacy source is partial but has no authenticated migration manifest.' );
						}
						$this->remove_directory( $source );
						if ( file_exists( $source ) || is_link( $source ) ) {
							throw new RuntimeException( 'recovery_migration_failed: authenticated legacy source cleanup is incomplete.' );
						}
					}
					continue;
				}
				$root_kind = $record['backup']['root'] ?? 'legacy-wp-content';
				if ( ! in_array( $root_kind, array( 'legacy-wp-content', 'wp-content-protected-v1', 'outside-document-root-v1', 'external-sibling-v1', 'external-temporary-v1' ), true ) ) {
					throw new RuntimeException( 'recovery_migration_failed: legacy recovery layout marker is unsupported.' );
				}
				$saved_signature = (string) ( $record['signature'] ?? '' );
				$unsigned_record = $record;
				unset( $unsigned_record['signature'] );
				if ( '' === $saved_signature || ! hash_equals( $this->sign( $unsigned_record ), $saved_signature ) ) {
					throw new RuntimeException( 'recovery_migration_failed: legacy recovery record signature is invalid.' );
				}
				$state = $record['state'] ?? null;
				if ( ! in_array( $state, array( 'issued', 'restored' ), true )
					|| ( 'issued' === $state && (int) ( $record['expires_at'] ?? 0 ) < time() )
					|| ! in_array( $record['action'] ?? null, array( 'plugin.update', 'theme.update' ), true )
					|| ! in_array( $record['type'] ?? null, array( 'plugin', 'theme' ), true )
					|| ( 'plugin' === $record['type'] && 'plugin.update' !== $record['action'] )
					|| ( 'theme' === $record['type'] && 'theme.update' !== $record['action'] )
					|| ! is_string( $record['target'] ?? null )
					|| $record['target'] !== $this->normalize_target( $record['type'], $record['target'] ) ) {
					throw new RuntimeException( 'recovery_migration_failed: legacy recovery scope or expiry is invalid.' );
				}
				$expected = (string) ( $record['fingerprint'] ?? '' );
				if ( '' === $expected || ! hash_equals( $expected, $this->directory_fingerprint( $source ) ) ) {
					throw new RuntimeException( 'recovery_migration_failed: legacy recovery bytes failed fingerprint verification.' );
				}
				$manifest = $this->migration_manifest( $source );
				if ( 'restored' === $state ) {
					$this->remove_directory( $source );
					if ( file_exists( $source ) || is_link( $source ) ) {
						throw new RuntimeException( 'recovery_migration_failed: consumed legacy recovery copy could not be removed.' );
					}
					delete_option( $record_key );
					if ( null !== get_option( $record_key, null ) ) {
						throw new RuntimeException( 'recovery_migration_failed: consumed legacy recovery metadata could not be retired.' );
					}
					$this->unindex_recovery_point( $id );
					continue;
				}
				$existing_candidates = array();
				foreach ( $external_roots as $external_kind => $external_root ) {
					$existing_path = $external_root . DIRECTORY_SEPARATOR . $id;
					if ( ! file_exists( $existing_path ) && ! is_link( $existing_path ) ) {
						continue;
					}
					if ( is_link( $external_root ) || is_link( $existing_path ) || ! is_dir( $existing_path ) ) {
						throw new RuntimeException( 'recovery_migration_failed: an existing external copy is unsafe or ambiguous.' );
					}
					$real_root   = realpath( $external_root );
					$real_parent = realpath( dirname( $external_root ) );
					$real_copy   = realpath( $existing_path );
					$permissions = false !== $real_root ? fileperms( $real_root ) : false;
					if ( false === $real_root || false === $real_parent || false === $real_copy
						|| dirname( $real_root ) !== $real_parent || dirname( $real_copy ) !== $real_root
						|| $this->path_is_within( $real_parent, $this->document_root() )
						|| false === $permissions || 0700 !== ( $permissions & 0777 ) ) {
						throw new RuntimeException( 'recovery_migration_failed: an existing external root is not the validated private location.' );
					}
					$existing_candidates[] = array( 'kind' => $external_kind, 'root' => $real_root, 'path' => $real_copy );
				}
				if ( count( $existing_candidates ) > 1 ) {
					throw new RuntimeException( 'recovery_migration_failed: multiple existing external copies make migration ambiguous.' );
				}
				$existing_copies = array();
				if ( ! empty( $existing_candidates ) ) {
					$candidate = $existing_candidates[0];
					$candidate_manifest = $this->migration_manifest( $candidate['path'] );
					if ( $candidate_manifest === $manifest
						&& hash_equals( $expected, $this->directory_fingerprint( $candidate['path'] ) ) ) {
						$existing_copies[] = $candidate;
					} else {
						// A process can stop while copying a verified legacy snapshot.
						// Discard only a strict subset of the signed source; changed or
						// unknown entries still fail closed and are never removed.
						$this->assert_migration_manifest( $candidate['path'], $manifest, true );
						$this->remove_directory( $candidate['path'], $candidate['root'] );
						if ( file_exists( $candidate['path'] ) || is_link( $candidate['path'] ) ) {
							throw new RuntimeException( 'recovery_migration_failed: incomplete external recovery copy could not be safely discarded.' );
						}
					}
				}
				$created_destination = false;
				if ( ! empty( $existing_copies ) ) {
					$destination_root_kind = $existing_copies[0]['kind'];
					$destination_root      = $existing_copies[0]['root'];
					$destination            = $existing_copies[0]['path'];
				} else {
					$destination = $destination_root . DIRECTORY_SEPARATOR . $id;
					if ( file_exists( $destination ) || is_link( $destination ) ) {
						throw new RuntimeException( 'recovery_migration_failed: destination exists outside the validated external-root scan.' );
					}
					if ( ! $this->copy_directory( $source, $destination ) ) {
						throw new RuntimeException( 'recovery_migration_failed: legacy recovery copy could not be moved outside the webroot.' );
					}
					$created_destination = true;
					$this->assert_migration_manifest( $destination, $manifest, false );
					if ( ! hash_equals( $expected, $this->directory_fingerprint( $destination ) ) ) {
						$this->remove_directory( $destination, $destination_root );
						throw new RuntimeException( 'recovery_migration_failed: migrated recovery bytes failed independent verification.' );
					}
				}
				$updated = $unsigned_record;
				$updated['backup']['root'] = $destination_root_kind;
				$updated['backup']['root_path'] = $destination_root;
				$updated['legacy_record'] = $unsigned_record;
				$updated['legacy_signature'] = $saved_signature;
				$updated['migration_manifest'] = $manifest;
				$updated['signature'] = $this->sign( $updated );
				update_option( $record_key, $updated, false );
				if ( get_option( $record_key, null ) !== $updated ) {
					if ( $created_destination ) {
						$this->remove_directory( $destination, $destination_root );
					}
					throw new RuntimeException( 'recovery_migration_failed: migrated recovery metadata did not persist.' );
				}
				$this->assert_migration_manifest( $destination, $manifest, false );
				$this->assert_migration_manifest( $source, $manifest, true );
				$this->remove_directory( $source );
				if ( file_exists( $source ) || is_link( $source ) ) {
					throw new RuntimeException( 'recovery_migration_failed: authenticated legacy source cleanup is incomplete.' );
				}
			}
		}
	}

	/**
	 * Capture every directory and regular file in one bounded recovery snapshot.
	 *
	 * @param string $directory Recovery directory to inspect.
	 * @return array<string,string> Sorted typed relative paths and file hashes.
	 * @throws RuntimeException If an entry is unsafe or exceeds the recovery budget.
	 */
	private function migration_manifest( string $directory ): array {
		$real = realpath( $directory );
		if ( false === $real || ! is_dir( $real ) || is_link( $directory ) ) {
			throw new RuntimeException( 'Recovery migration manifest source is unsafe or unavailable.' );
		}
		$manifest = array();
		$bytes    = 0;
		$files    = 0;
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $real, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::SELF_FIRST
		);
		foreach ( $iterator as $entry ) {
			if ( $entry->isLink() ) {
				throw new RuntimeException( 'Recovery migration manifest refuses a symbolic link.' );
			}
			$relative = str_replace( DIRECTORY_SEPARATOR, '/', ltrim( substr( $entry->getPathname(), strlen( $real ) ), DIRECTORY_SEPARATOR ) );
			if ( '' === $relative || false !== strpos( $relative, '../' ) || 0 === strpos( $relative, '/' ) ) {
				throw new RuntimeException( 'Recovery migration manifest contains an invalid relative path.' );
			}
			if ( $entry->isDir() ) {
				$manifest[ 'd:' . $relative ] = '';
				continue;
			}
			if ( ! $entry->isFile() ) {
				throw new RuntimeException( 'Recovery migration manifest contains a non-regular filesystem entry.' );
			}
			++$files;
			$bytes += $entry->getSize();
			$hash = hash_file( 'sha256', $entry->getPathname() );
			if ( $files > self::MAX_FILES || $bytes > self::MAX_BYTES || ! is_string( $hash ) ) {
				throw new RuntimeException( 'Recovery migration manifest exceeded its bounded file budget.' );
			}
			$manifest[ 'f:' . $relative ] = $hash;
			if ( count( $manifest ) > self::MAX_FILES * 2 ) {
				throw new RuntimeException( 'Recovery migration manifest exceeded its bounded entry budget.' );
			}
		}
		ksort( $manifest, SORT_STRING );
		return $manifest;
	}

	/**
	 * Verify a complete external copy or a safe subset left by interrupted deletion.
	 *
	 * @param string               $directory Directory to compare.
	 * @param array<string,string> $expected Authenticated original contents.
	 * @param bool                 $allow_subset Allow only known surviving entries.
	 * @throws RuntimeException If current contents are unknown, changed or unsafe.
	 */
	private function assert_migration_manifest( string $directory, array $expected, bool $allow_subset ): void {
		$current = $this->migration_manifest( $directory );
		if ( ! $allow_subset && $current !== $expected ) {
			throw new RuntimeException( 'Recovery migration copy does not match its authenticated original manifest.' );
		}
		if ( $allow_subset ) {
			foreach ( $current as $path => $hash ) {
				if ( ! array_key_exists( $path, $expected ) || $expected[ $path ] !== $hash ) {
					throw new RuntimeException( 'Recovery migration source contains unknown or changed content.' );
				}
			}
		}
	}

	/**
	 * Resolve and constrain one stored recovery directory without creating storage.
	 *
	 * @param array $backup Stored backup reference.
	 * @param bool $allow_missing Whether an absent snapshot is allowed.
	 * @return string Resolved backup path.
	 * @throws RuntimeException If the backup path is invalid or missing.
	 */
	private function backup_path( array $backup, bool $allow_missing = false ): string {
		$id = isset( $backup['path'] ) && is_string( $backup['path'] ) ? $backup['path'] : '';
		$kind = $backup['root'] ?? 'legacy-wp-content';
		if ( ! preg_match( '/^[a-f0-9]{32}$/D', $id ) || ! is_string( $kind ) ) {
			throw new RuntimeException( 'Recovery backup reference is malformed.' );
		}
		$external = $this->external_backup_roots();
		$legacy = $this->legacy_backup_roots();
		$root = null;
		$recorded_root = $backup['root_path'] ?? null;
		if ( is_string( $recorded_root ) && in_array( $kind, array( 'external-sibling-v1', 'external-temporary-v1' ), true ) ) {
			$expected_name = 'external-sibling-v1' === $kind
				? '.wpconnector-recovery-' . hash( 'sha256', $this->site_identity() )
				: 'wpconnector-recovery-' . hash( 'sha256', $this->site_identity() );
			$is_absolute = DIRECTORY_SEPARATOR === '\\'
				? (bool) preg_match( '/^(?:[A-Za-z]:\\\\|\\\\\\\\)/', $recorded_root )
				: '/' === substr( $recorded_root, 0, 1 );
			if ( basename( $recorded_root ) !== $expected_name || ! $is_absolute ) {
				throw new RuntimeException( 'Recovery backup root path does not match its typed external root ID.' );
			}
			$root = rtrim( $recorded_root, DIRECTORY_SEPARATOR );
		} elseif ( isset( $external[ $kind ] ) ) {
			$root = $external[ $kind ];
		} elseif ( 'legacy-wp-content' === $kind ) {
			$root = $legacy[0];
		} elseif ( 'wp-content-protected-v1' === $kind ) {
			$root = $legacy[1];
		} elseif ( 'outside-document-root-v1' === $kind ) {
			$matches = array();
			foreach ( $external as $candidate ) {
				$path = $candidate . DIRECTORY_SEPARATOR . $id;
				if ( file_exists( $path ) || is_link( $path ) ) {
					$matches[] = $candidate;
				}
			}
			if ( count( $matches ) > 1 ) {
				throw new RuntimeException( 'Recovery backup location is ambiguous.' );
			}
			$root = $matches[0] ?? reset( $external );
		} else {
			throw new RuntimeException( 'recovery_storage_unavailable: recovery point storage marker is unsupported.' );
		}
		if ( ! is_string( $root ) ) {
			throw new RuntimeException( 'Recovery backup root is unavailable.' );
		}
		$path = $root . DIRECTORY_SEPARATOR . $id;
		if ( is_link( $root ) || is_link( $path ) ) {
			throw new RuntimeException( 'Recovery backup path contains a symbolic link.' );
		}
		foreach ( $external as $other_root ) {
			if ( $other_root === $root ) {
				continue;
			}
			$other_path = $other_root . DIRECTORY_SEPARATOR . $id;
			if ( file_exists( $other_path ) || is_link( $other_path ) ) {
				throw new RuntimeException( 'Recovery backup ID exists in more than one external root.' );
			}
		}
		$parent = realpath( dirname( $root ) );
		$document_root = $this->document_root();
		$is_legacy_root = in_array( $kind, array( 'legacy-wp-content', 'wp-content-protected-v1' ), true );
		if ( $is_legacy_root ) {
			$content_root = realpath( WP_CONTENT_DIR );
			$expected_parent = 'legacy-wp-content' === $kind
				? $content_root
				: $content_root . DIRECTORY_SEPARATOR . '.wpconnector-recovery';
			if ( false === $content_root || dirname( $root ) !== $expected_parent || is_link( dirname( $root ) ) ) {
				throw new RuntimeException( 'Legacy recovery root is outside the validated WordPress content location.' );
			}
			if ( false === $parent && $allow_missing && ! file_exists( $root ) ) {
				return $root . DIRECTORY_SEPARATOR . $id;
			}
			if ( false === $parent || $parent !== $expected_parent ) {
				throw new RuntimeException( 'Legacy recovery root parent is unsafe.' );
			}
		} else {
			if ( false === $parent && $allow_missing && ! file_exists( $root ) && ! is_link( $root ) ) {
				return $root . DIRECTORY_SEPARATOR . $id;
			}
			if ( false === $parent || ! is_dir( $parent ) || $this->path_is_within( $parent, $document_root ) ) {
				throw new RuntimeException( 'Recovery backup root is not a validated private external location.' );
			}
			if ( dirname( $root ) !== $parent ) {
				throw new RuntimeException( 'Recovery backup root parent is not canonical.' );
			}
		}
		if ( file_exists( $root ) ) {
			$real_root = realpath( $root );
			$permissions = false !== $real_root ? fileperms( $real_root ) : false;
			if ( false === $real_root || dirname( $real_root ) !== $parent || ! is_dir( $real_root )
				|| false === $permissions || 0700 !== ( $permissions & 0777 ) ) {
				throw new RuntimeException( 'Recovery backup root is unsafe.' );
			}
		}
		$real = realpath( $path );
		if ( false === $real ) {
			if ( $allow_missing ) {
				return $path;
			}
			throw new RuntimeException( 'Protected recovery backup directory is missing.' );
		}
		if ( ! is_dir( $real ) || dirname( $real ) !== realpath( $root ) ) {
			throw new RuntimeException( 'Protected recovery backup directory is unsafe or changed.' );
		}
		return $real;
	}

	/**
	 * Copy a bounded directory without following symbolic links.
	 *
	 * @param string $source Source directory.
	 * @param string $destination Destination directory.
	 * @return bool Whether the complete copy succeeded.
	 * @throws RuntimeException If the source contains unsafe entries.
	 */
	private function copy_directory( string $source, string $destination ): bool {
		$source_real = realpath( $source );
		if ( false === $source_real || ! is_dir( $source_real ) || file_exists( $destination ) || ! $this->filesystem()->mkdir( $destination, fileperms( $source_real ) & 0777 ) ) {
			return false;
		}
		$bytes = 0;
		$count = 0;
		try {
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $source_real, \FilesystemIterator::SKIP_DOTS ),
				\RecursiveIteratorIterator::SELF_FIRST
			);
			foreach ( $iterator as $entry ) {
				if ( $entry->isLink() ) {
					throw new RuntimeException( 'Recovery source contains a symbolic link.' );
				}
				$relative = ltrim( substr( $entry->getPathname(), strlen( $source_real ) ), DIRECTORY_SEPARATOR );
				$target = $destination . DIRECTORY_SEPARATOR . $relative;
				if ( $entry->isDir() ) {
					if ( ! is_dir( $target ) && ! $this->filesystem()->mkdir( $target, $entry->getPerms() & 0777 ) ) {
						throw new RuntimeException( 'Recovery directory could not be copied.' );
					}
					continue;
				}
				++$count;
				$bytes += $entry->getSize();
				if ( $count > self::MAX_FILES || $bytes > self::MAX_BYTES || ! $this->filesystem()->copy( $entry->getPathname(), $target, false, $entry->getPerms() & 0777 ) ) {
					throw new RuntimeException( 'Recovery source exceeds its copy budget or a file could not be copied.' );
				}
			}
			return true;
		} catch ( \Throwable $error ) {
			$this->remove_directory( $destination );
			return false;
		}
	}

	/**
	 * Remove one verified local recovery directory recursively.
	 *
	 * @param string $directory Recovery directory to remove.
	 * @param string|null $trusted_storage_root Additional verified storage root.
	 * @throws RuntimeException If storage cannot be inspected safely.
	 */
	private function remove_directory( string $directory, ?string $trusted_storage_root = null ): void {
		if ( is_link( $directory ) ) {
			throw new RuntimeException( 'Recovery cleanup refuses a symbolic-link path.' );
		}
		if ( ! file_exists( $directory ) ) {
			return;
		}
		$real = realpath( $directory );
		if ( false === $real || ! is_dir( $real ) ) {
			throw new RuntimeException( 'Recovery cleanup path cannot be inspected safely.' );
		}
		$roots = array_merge( array_values( $this->external_backup_roots() ), $this->legacy_backup_roots() );
		if ( is_string( $trusted_storage_root ) ) {
			$roots[] = $trusted_storage_root;
		}
		if ( defined( 'WP_PLUGIN_DIR' ) && is_dir( WP_PLUGIN_DIR ) ) {
			$roots[] = realpath( WP_PLUGIN_DIR );
		}
		if ( function_exists( 'get_theme_root' ) && is_dir( get_theme_root() ) ) {
			$roots[] = realpath( get_theme_root() );
		}
		$allowed = false;
		foreach ( $roots as $root ) {
			$real_root = is_string( $root ) ? realpath( $root ) : false;
			if ( is_string( $real_root ) && $real !== $real_root && $this->path_is_within( $real, $real_root ) ) {
				$allowed = true;
				break;
			}
		}
		if ( ! $allowed ) {
			return;
		}
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $real, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $iterator as $entry ) {
			if ( $entry->isLink() ) {
				$this->filesystem()->delete( $entry->getPathname(), false, 'f' );
			} elseif ( $entry->isDir() ) {
				$this->filesystem()->delete( $entry->getPathname(), false, 'd' );
			} else {
				$this->filesystem()->delete( $entry->getPathname(), false, 'f' );
			}
		}
		$this->filesystem()->delete( $real, false, 'd' );
	}

	/**
	 * Hash every regular file in a bounded directory tree.
	 *
	 * @param string $directory Directory to fingerprint.
	 * @return string SHA-256 fingerprint.
	 * @throws RuntimeException If a file is unsafe or exceeds the verification budget.
	 */
	private function directory_fingerprint( string $directory ): string {
		$real = realpath( $directory );
		if ( false === $real || ! is_dir( $real ) ) {
			throw new RuntimeException( 'Recovery directory is unavailable.' );
		}
		$files = array();
		$bytes = 0;
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $real, \FilesystemIterator::SKIP_DOTS )
		);
		foreach ( $iterator as $entry ) {
			if ( $entry->isLink() ) {
				throw new RuntimeException( 'Recovery directory contains a symbolic link.' );
			}
			if ( ! $entry->isFile() ) {
				continue;
			}
			$bytes += $entry->getSize();
			if ( count( $files ) >= self::MAX_FILES || $bytes > self::MAX_BYTES ) {
				throw new RuntimeException( 'Recovery directory exceeds the verification budget.' );
			}
			$hash = hash_file( 'sha256', $entry->getPathname() );
			if ( ! is_string( $hash ) ) {
				throw new RuntimeException( 'Recovery file could not be hashed.' );
			}
			$relative = ltrim( substr( $entry->getPathname(), strlen( $real ) ), DIRECTORY_SEPARATOR );
			$files[ str_replace( DIRECTORY_SEPARATOR, '/', $relative ) ] = $hash;
		}
		ksort( $files );
		return hash( 'sha256', (string) wp_json_encode( $files ) );
	}


	/**
	 * Get WordPress' direct filesystem adapter for validated local paths.
	 *
	 * @return \WP_Filesystem_Direct Direct filesystem adapter.
	 * @throws RuntimeException If the direct filesystem adapter cannot be loaded.
	 */
	private function filesystem(): \WP_Filesystem_Direct {
		if ( ! class_exists( '\WP_Filesystem_Direct' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		}
		if ( ! class_exists( '\WP_Filesystem_Direct' ) ) {
			throw new RuntimeException( 'WordPress direct filesystem adapter is unavailable.' );
		}
		return new \WP_Filesystem_Direct( null );
	}

	/**
	 * Keep a bounded index of issued recovery point IDs.
	 *
	 * @param string $id Verified recovery point ID.
	 * @throws RuntimeException If the recovery point index cannot be updated safely.
	 */
	private function index_recovery_point( string $id ): void {
		$index = get_option( 'wpconnector_recovery_point_index', array() );
		if ( ! is_array( $index ) ) {
			throw new RuntimeException( 'Recovery point expiry index is invalid.' );
		}
		$index = array_filter( $index, static function ( $value ): bool {
			return is_string( $value ) && preg_match( '/^[a-f0-9]{32}$/D', $value );
		} );
		$index = array_values( array_unique( $index ) );
		if ( count( $index ) >= 1000 ) {
			throw new RuntimeException( 'Recovery point capacity is full; existing recovery points must be safely expired first.' );
		}
		$index[] = $id;
		$index = array_values( array_unique( $index ) );
		update_option( 'wpconnector_recovery_point_index', $index, false );
		if ( get_option( 'wpconnector_recovery_point_index', null ) !== $index ) {
			throw new RuntimeException( 'Recovery point index did not persist.' );
		}
	}

	/**
	 * Remove one failed recovery point from the bounded index.
	 *
	 * @param string $id Recovery point ID.
	 * @throws RuntimeException If the recovery point index cannot be updated safely.
	 */
	private function unindex_recovery_point( string $id ): void {
		$index = get_option( 'wpconnector_recovery_point_index', array() );
		if ( ! is_array( $index ) ) {
			return;
		}
		$remaining = array_values( array_filter( $index, static function ( $value ) use ( $id ): bool {
			return $value !== $id;
		} ) );
		update_option( 'wpconnector_recovery_point_index', $remaining, false );
		if ( get_option( 'wpconnector_recovery_point_index', null ) !== $remaining ) {
			throw new RuntimeException( 'Failed recovery point index entry could not be removed.' );
		}
	}

	/**
	 * Authenticate the current record and, when retained, its original legacy reference.
	 *
	 * @param array  $record Stored signed record.
	 * @param string $signature Caller-supplied reference signature.
	 * @return bool Whether the signature authenticates this exact record identity.
	 */
	private function record_accepts_signature( array $record, string $signature ): bool {
		$current_signature = is_string( $record['signature'] ?? null ) ? $record['signature'] : '';
		$current_unsigned = $record;
		unset( $current_unsigned['signature'] );
		if ( '' === $current_signature || ! hash_equals( $this->sign( $current_unsigned ), $current_signature ) ) {
			return false;
		}
		if ( hash_equals( $current_signature, $signature ) ) {
			return true;
		}
		$legacy_record = $record['legacy_record'] ?? null;
		$legacy_signature = is_string( $record['legacy_signature'] ?? null ) ? $record['legacy_signature'] : '';
		if ( ! is_array( $legacy_record ) || '' === $legacy_signature
			|| ! hash_equals( $this->sign( $legacy_record ), $legacy_signature )
			|| ! hash_equals( $legacy_signature, $signature ) ) {
			return false;
		}
		foreach ( array( 'id', 'action', 'type', 'target', 'created_at', 'expires_at', 'fingerprint' ) as $key ) {
			if ( ! array_key_exists( $key, $record ) || ! array_key_exists( $key, $legacy_record ) || $record[ $key ] !== $legacy_record[ $key ] ) {
				return false;
			}
		}
		$legacy_state = $legacy_record['state'] ?? null;
		$current_state = $record['state'] ?? null;
		$valid_state_transition = $legacy_state === $current_state
			|| ( 'issued' === $legacy_state && 'restored' === $current_state
				&& is_int( $record['restored_at'] ?? null ) && $record['restored_at'] >= (int) $record['created_at'] );
		if ( ! $valid_state_transition ) {
			return false;
		}
		return is_array( $legacy_record['backup'] ?? null )
			&& ( $legacy_record['backup']['path'] ?? null ) === ( $record['backup']['path'] ?? null );
	}

	/**
	 * Sign the immutable recovery record with this site's WordPress auth salt.
	 *
	 * @param array $record Immutable recovery record.
	 * @return string HMAC signature.
	 */
	private function sign( array $record ): string {
		unset( $record['signature'] );
		ksort( $record );
		return hash_hmac( 'sha256', (string) wp_json_encode( $record ), wp_salt( 'auth' ) );
	}
}

