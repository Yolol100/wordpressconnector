<?php
/**
 * Issues, verifies and restores protected WordPress plugin/theme recovery copies.
 *
 * @package WordPressConnector
 */

declare( strict_types = 1 );

namespace Webactueel\WordPressConnector\Adapters;

/* phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Directory-level copies, permission preservation and byte verification are required for a recoverable update; WP_Filesystem does not provide the required atomic directory operations. */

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
	 */
	public function issue( array $payload, array $context ): array {
		$action = isset( $payload['action'] ) && is_string( $payload['action'] ) ? $payload['action'] : '';
		$type   = isset( $payload['type'] ) && is_string( $payload['type'] ) ? $payload['type'] : '';
		$target = isset( $payload['target'] ) && is_string( $payload['target'] ) ? $payload['target'] : '';
		if ( array_diff( array_keys( $payload ), array( 'action', 'type', 'target' ) )
			|| ! in_array( $action, array( 'plugin.update', 'theme.update', 'core.update' ), true )
			|| ! in_array( $type, array( 'plugin', 'theme', 'core' ), true )
			|| ( 'plugin' === $type && 'plugin.update' !== $action )
			|| ( 'theme' === $type && 'theme.update' !== $action )
			|| ( 'core' === $type && 'core.update' !== $action )
			|| '' === $target ) {
			throw new RuntimeException( 'recovery.issue requires an exact supported update action and target.' );
		}
		if ( 'core' === $type && 'wordpress-core' !== $target ) {
			throw new RuntimeException( 'Core recovery target must be the exact wordpress-core identity.' );
		}
		if ( 'core' !== $type ) {
			$target = $this->normalize_target( $type, $target );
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
		if ( 'core' === $type ) {
			$external = apply_filters( 'wpconnector_recovery_point_issue', null, $action, $type, $target, $context );
			if ( ! is_array( $external ) || ! $this->valid_external_reference( $external, $action, $type, $target ) ) {
				throw new RuntimeException( 'Core update requires a configured external full-site backup provider with a verifiable restore point.' );
			}
			$verified = apply_filters( 'wpconnector_recovery_point_verify', null, $external['id'], $external['signature'], $action, $type, $target );
			if ( ! is_array( $verified ) || ! $this->valid_external_reference( $verified, $action, $type, $target )
				|| ! hash_equals( (string) $external['id'], (string) $verified['id'] )
				|| ! hash_equals( (string) $external['signature'], (string) $verified['signature'] ) ) {
				throw new RuntimeException( 'External full-site recovery point did not pass immediate exact-scope verification.' );
			}
			return $external;
		}
		$this->cleanup_expired();
		$normalized = $this->normalize_target( $type, $target );
		$source     = $this->target_path( $type, $normalized );
		$before     = $this->directory_fingerprint( $source );
		$this->filesystem_ready();
		$id          = bin2hex( random_bytes( 16 ) );
		$backup_path = $this->backup_root() . DIRECTORY_SEPARATOR . $id;
		if ( ! $this->copy_directory( $source, $backup_path ) ) {
			throw new RuntimeException( 'The original plugin or theme could not be copied to protected recovery storage.' );
		}
		$backup_fingerprint = $this->directory_fingerprint( $backup_path );
		if ( ! hash_equals( $before, $backup_fingerprint ) ) {
			$this->remove_directory( $backup_path );
			throw new RuntimeException( 'Recovery backup failed independent content verification.' );
		}
		$record = array(
			'id' => $id,
			'provider' => 'wordpress-connector-protected-copy',
			'action' => $action,
			'type' => $type,
			'target' => $normalized,
			'backup' => array( 'path' => $id ),
			'fingerprint' => $before,
			'created_at' => time(),
			'expires_at' => time() + DAY_IN_SECONDS * 7,
			'state' => 'issued',
		);
		$signature = $this->sign( $record );
		$record['signature'] = $signature;
		update_option( self::OPTION_PREFIX . $id, $record, false );
		if ( get_option( self::OPTION_PREFIX . $id, null ) !== $record ) {
			$this->remove_directory( $backup_path );
			throw new RuntimeException( 'Recovery point metadata did not persist.' );
		}
		try {
			$this->verify( $id, $signature, $action, $type, $normalized );
		} catch ( \Throwable $error ) {
			delete_option( self::OPTION_PREFIX . $id );
			$this->remove_directory( $backup_path );
			throw $error;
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
	 * @return array Verified recovery record.
	 * @throws RuntimeException If the record or backup is missing or changed.
	 */
	public function verify( string $id, string $signature, string $action, string $type, string $target ): array {
		if ( 'core' === $type ) {
			if ( 'wordpress-core' !== $target ) {
				throw new RuntimeException( 'External Core recovery target identity is invalid.' );
			}
			$external = apply_filters( 'wpconnector_recovery_point_verify', null, $id, $signature, $action, $type, $target );
			if ( ! is_array( $external ) || ! $this->valid_external_reference( $external, $action, $type, $target )
				|| ! hash_equals( (string) $external['id'], $id )
				|| ! hash_equals( (string) $external['signature'], $signature ) ) {
				throw new RuntimeException( 'External full-site recovery point could not be verified for this exact action and target.' );
			}
			return $external;
		}
		if ( ! preg_match( '/^[a-f0-9]{32}$/D', $id ) || ! preg_match( '/^[a-f0-9]{64}$/D', $signature ) ) {
			throw new RuntimeException( 'Recovery point reference is malformed.' );
		}
		$record = get_option( self::OPTION_PREFIX . $id, null );
		if ( ! is_array( $record ) || ! hash_equals( (string) ( $record['signature'] ?? '' ), $signature ) ) {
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
		$record = $this->verify(
			(string) ( $payload['id'] ?? '' ),
			(string) ( $payload['signature'] ?? '' ),
			(string) ( $payload['action'] ?? '' ),
			(string) ( $payload['type'] ?? '' ),
			(string) ( $payload['target'] ?? '' )
		);
		if ( 'core' === $record['type'] ) {
			$external = apply_filters( 'wpconnector_recovery_point_restore', null, $record, $context );
			if ( ! is_array( $external ) || true !== ( $external['readback_verified'] ?? false )
				|| ! $this->valid_external_reference( $external, $record['action'], $record['type'], $record['target'] )
				|| ! hash_equals( (string) $record['id'], (string) $external['id'] )
				|| ! hash_equals( (string) $record['signature'], (string) $external['signature'] ) ) {
				throw new RuntimeException( 'External full-site recovery provider did not verify the exact restore target and reference.' );
			}
			return $external + array( 'restored' => true );
		}
		$this->filesystem_ready();
		$backup_path = $this->backup_path( $record['backup'] );
		$target_path = $this->target_path( $record['type'], $record['target'] );
		$rollback_path = $this->backup_root() . DIRECTORY_SEPARATOR . '.restore-' . $record['id'];
		$had_target = file_exists( $target_path );
		if ( file_exists( $rollback_path ) || ( $had_target && ! rename( $target_path, $rollback_path ) ) ) {
			throw new RuntimeException( 'Current update files could not be quarantined before recovery.' );
		}
		try {
			if ( ! $this->copy_directory( $backup_path, $target_path )
				|| ! hash_equals( $record['fingerprint'], $this->directory_fingerprint( $target_path ) ) ) {
				throw new RuntimeException( 'Restored files failed independent content verification.' );
			}
		} catch ( \Throwable $error ) {
			$failed_path = $this->backup_root() . DIRECTORY_SEPARATOR . '.failed-' . $record['id'];
			if ( is_dir( $target_path ) && ! rename( $target_path, $failed_path ) ) {
				throw new RuntimeException( 'Recovery failed and the partial target could not be quarantined; manual filesystem recovery is required.' );
			}
			$this->remove_directory( $failed_path );
			if ( $had_target && ! rename( $rollback_path, $target_path ) ) {
				throw new RuntimeException( 'Recovery failed and the updated files could not be put back; manual filesystem recovery is required.' );
			}
			throw new RuntimeException( $had_target
				? 'Recovery copy failed; the previous update target was restored.'
				: 'Recovery copy failed; the partial target was removed. The original target was already missing.' );
		}
		if ( $had_target ) {
			$this->remove_directory( $rollback_path );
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
		return array( 'restored' => true, 'readback_verified' => true, 'target' => $record['target'] );
	}


	/**
	 * Remove expired local recovery copies and their non-autoloaded records.
	 *
	 * @throws RuntimeException If recovery storage cannot be inspected safely.
	 */
	private function cleanup_expired(): void {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_col' ) ) {
			return;
		}
		$like = $wpdb->esc_like( self::OPTION_PREFIX ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded read-only discovery of non-autoloaded recovery metadata.
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 1000", $like ) );
		if ( ! is_array( $names ) ) {
			throw new RuntimeException( 'Recovery point expiry scan failed.' );
		}
		foreach ( $names as $name ) {
			$record = get_option( (string) $name, null );
			if ( ! is_array( $record ) || (int) ( $record['expires_at'] ?? 0 ) >= time()
				|| 'wordpress-connector-protected-copy' !== ( $record['provider'] ?? null )
				|| ! is_array( $record['backup'] ?? null ) ) {
				continue;
			}
			try {
				$this->remove_directory( $this->backup_path( $record['backup'] ) );
				delete_option( (string) $name );
			} catch ( RuntimeException $error ) {
				// Keep the record and backup if safe cleanup cannot be verified.
			}
		}
	}

	/** Validate an external provider response without trusting its labels. */
	private function valid_external_reference( array $reference, string $action, string $type, string $target ): bool {
		return true === ( $reference['verified'] ?? false )
			&& is_string( $reference['id'] ?? null )
			&& preg_match( '/^[A-Za-z0-9_-]{8,128}$/D', $reference['id'] )
			&& is_string( $reference['signature'] ?? null )
			&& preg_match( '/^[a-f0-9]{64}$/D', $reference['signature'] )
			&& ( $reference['action'] ?? null ) === $action
			&& ( $reference['type'] ?? null ) === $type
			&& ( $reference['target'] ?? null ) === $target
			&& is_int( $reference['expires_at'] ?? null )
			&& $reference['expires_at'] > time();
	}

	/** Normalize and validate an installed plugin file or theme stylesheet. */
	private function normalize_target( string $type, string $target ): string {
		if ( 'plugin' === $type && preg_match( '/^[A-Za-z0-9._-]+\/[A-Za-z0-9._-]+\.php$/D', $target ) && '.' !== dirname( $target ) ) {
			return $target;
		}
		if ( 'theme' === $type && preg_match( '/^[a-z0-9][a-z0-9._-]{0,79}$/D', $target ) ) {
			return $target;
		}
		throw new RuntimeException( 'Recovery target identity is invalid.' );
	}

	/** Resolve the exact target directory. */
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


	/** Require direct filesystem access for deterministic backup verification. */
	private function filesystem_ready(): void {
		if ( ! function_exists( 'get_filesystem_method' ) || 'direct' !== get_filesystem_method() || true !== WP_Filesystem() ) {
			throw new RuntimeException( 'Recovery points require direct WordPress filesystem access.' );
		}
	}

	/** Resolve the private WordPress temporary recovery directory. */
	private function backup_root(): string {
		$root = trailingslashit( WP_CONTENT_DIR ) . 'wpconnector-recovery';
		if ( ! is_dir( $root ) && ! wp_mkdir_p( $root ) ) {
			throw new RuntimeException( 'Protected WordPress recovery storage could not be created.' );
		}
		$real = realpath( $root );
		$content = realpath( WP_CONTENT_DIR );
		if ( is_link( $root ) || false === $real || false === $content || 0 !== strpos( $real, rtrim( $content, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR ) ) {
			throw new RuntimeException( 'Recovery storage resolved outside the WordPress content directory.' );
		}
		$rules = "Options -Indexes\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n";
		$guard = $real . DIRECTORY_SEPARATOR . '.htaccess';
		if ( ! is_file( $guard ) && false === file_put_contents( $guard, $rules, LOCK_EX ) ) {
			throw new RuntimeException( 'Recovery storage web-access protection could not be written.' );
		}
		if ( ! is_file( $guard ) || ! hash_equals( $rules, (string) file_get_contents( $guard ) ) ) {
			throw new RuntimeException( 'Recovery storage web-access protection is missing or was modified.' );
		}
		$index = $real . DIRECTORY_SEPARATOR . 'index.php';
		if ( ! is_file( $index ) && false === file_put_contents( $index, "<?php\nexit;\n", LOCK_EX ) ) {
			throw new RuntimeException( 'Recovery storage index guard could not be written.' );
		}
		$web_config = $real . DIRECTORY_SEPARATOR . 'web.config';
		$xml = '<?xml version="1.0" encoding="UTF-8"?><configuration><system.webServer><security><authorization><remove users="*" roles="" verbs="" /><add accessType="Deny" users="*" /></authorization></security></system.webServer></configuration>';
		if ( ! is_file( $web_config ) && false === file_put_contents( $web_config, $xml, LOCK_EX ) ) {
			throw new RuntimeException( 'Recovery storage IIS access protection could not be written.' );
		}
		if ( ! is_file( $web_config ) || ! hash_equals( $xml, (string) file_get_contents( $web_config ) ) ) {
			throw new RuntimeException( 'Recovery storage IIS access protection is missing or was modified.' );
		}
		$server = isset( $_SERVER['SERVER_SOFTWARE'] ) && is_string( $_SERVER['SERVER_SOFTWARE'] ) ? $_SERVER['SERVER_SOFTWARE'] : '';
		$default_private = 1 === preg_match( '/Apache|LiteSpeed|Microsoft-IIS/i', $server );
		if ( ! apply_filters( 'wpconnector_recovery_storage_is_private', $default_private, $real ) ) {
			throw new RuntimeException( 'Recovery storage needs an explicit host-level private-directory guarantee.' );
		}
		if ( ! chmod( $real, 0700 ) ) {
			throw new RuntimeException( 'Recovery storage directory permissions could not be restricted.' );
		}
		return $real;
	}

	/** Resolve and constrain one stored recovery directory. */
	private function backup_path( array $backup ): string {
		$id = isset( $backup['path'] ) && is_string( $backup['path'] ) ? $backup['path'] : '';
		if ( ! preg_match( '/^[a-f0-9]{32}$/D', $id ) ) {
			throw new RuntimeException( 'Recovery backup path reference is invalid.' );
		}
		$path = $this->backup_root() . DIRECTORY_SEPARATOR . $id;
		$real = realpath( $path );
		if ( false === $real || ! is_dir( $real ) || dirname( $real ) !== $this->backup_root() ) {
			throw new RuntimeException( 'Protected recovery backup directory is missing or changed.' );
		}
		return $real;
	}

	/** Copy a bounded directory without following symbolic links. */
	private function copy_directory( string $source, string $destination ): bool {
		$source_real = realpath( $source );
		if ( false === $source_real || ! is_dir( $source_real ) || file_exists( $destination ) || ! mkdir( $destination, ( fileperms( $source_real ) & 0777 ), true ) ) {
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
					if ( ! is_dir( $target ) && ! mkdir( $target, ( $entry->getPerms() & 0777 ), true ) ) {
						throw new RuntimeException( 'Recovery directory could not be copied.' );
					}
					continue;
				}
				++$count;
				$bytes += $entry->getSize();
				if ( $count > self::MAX_FILES || $bytes > self::MAX_BYTES || ! copy( $entry->getPathname(), $target ) ) {
					throw new RuntimeException( 'Recovery source exceeds its copy budget or a file could not be copied.' );
				}
			}
			return true;
		} catch ( \Throwable $error ) {
			$this->remove_directory( $destination );
			return false;
		}
	}

	/** Remove one verified local recovery directory recursively. */
	private function remove_directory( string $directory ): void {
		$real = realpath( $directory );
		if ( is_link( $directory ) || false === $real || ! is_dir( $real ) ) {
			return;
		}
		$roots = array( $this->backup_root() );
		if ( defined( 'WP_PLUGIN_DIR' ) && is_dir( WP_PLUGIN_DIR ) ) {
			$roots[] = realpath( WP_PLUGIN_DIR );
		}
		if ( function_exists( 'get_theme_root' ) && is_dir( get_theme_root() ) ) {
			$roots[] = realpath( get_theme_root() );
		}
		$allowed = false;
		foreach ( $roots as $root ) {
			if ( is_string( $root ) && 0 === strpos( $real, rtrim( $root, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR ) ) {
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
				unlink( $entry->getPathname() );
			} elseif ( $entry->isDir() ) {
				rmdir( $entry->getPathname() );
			} else {
				unlink( $entry->getPathname() );
			}
		}
		rmdir( $real );
	}

	/** Hash every regular file in a bounded directory tree. */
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

	/** Sign the immutable recovery record with this site's WordPress auth salt. */
	private function sign( array $record ): string {
		unset( $record['signature'] );
		ksort( $record );
		return hash_hmac( 'sha256', (string) wp_json_encode( $record ), wp_salt( 'auth' ) );
	}
}
