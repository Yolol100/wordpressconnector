<?php
/**
 * Issues, verifies and restores WordPress Core temporary recovery points.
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
		if ( ! empty( $context['dry_run'] ) ) {
			return array(
				'would_issue' => true,
				'action' => $action,
				'type' => $type,
				'target_fingerprint' => hash( 'sha256', $action . ':' . $type . ':' . $target ),
			);
		}
		if ( 'core' === $type ) {
			$external = apply_filters( 'wpconnector_recovery_point_issue', null, $action, $type, $target, $context );
			if ( ! is_array( $external ) || ! $this->valid_external_reference( $external, $action, $type, $target ) ) {
				throw new RuntimeException( 'Core update requires a configured external full-site backup provider with a verifiable restore point.' );
			}
			return $external;
		}
		$normalized = $this->normalize_target( $type, $target );
		$source     = $this->target_path( $type, $normalized );
		$before     = $this->directory_fingerprint( $source );
		$backup     = array(
			'slug' => 'plugin' === $type ? dirname( $normalized ) : $normalized,
			'src'  => 'plugin' === $type ? WP_PLUGIN_DIR : get_theme_root( $normalized ),
			'dir'  => 'plugin' === $type ? 'plugins' : 'themes',
		);
		$upgrader = $this->upgrader( $type );
		$upgrader->init();
		$this->filesystem_ready();
		global $wp_filesystem;
		$backup_path = trailingslashit( $wp_filesystem->wp_content_dir() ) . 'upgrade-temp-backup/' . $backup['dir'] . '/' . $backup['slug'];
		if ( $wp_filesystem->exists( $backup_path ) ) {
			throw new RuntimeException( 'An unresolved WordPress recovery backup already exists for this target.' );
		}
		if ( true !== $upgrader->move_to_temp_backup_dir( $backup ) ) {
			throw new RuntimeException( 'WordPress Core could not create the temporary recovery backup.' );
		}
		$backup_fingerprint = $this->directory_fingerprint( $backup_path );
		if ( ! hash_equals( $before, $backup_fingerprint ) ) {
			$upgrader->restore_temp_backup( array( $backup ) );
			throw new RuntimeException( 'WordPress recovery backup failed independent content verification.' );
		}
		$id = bin2hex( random_bytes( 16 ) );
		$record = array(
			'id' => $id,
			'provider' => 'wordpress-core-temp-backup',
			'action' => $action,
			'type' => $type,
			'target' => $normalized,
			'backup' => $backup,
			'fingerprint' => $before,
			'created_at' => time(),
			'expires_at' => time() + DAY_IN_SECONDS * 7,
			'state' => 'issued',
		);
		$signature = $this->sign( $record );
		$record['signature'] = $signature;
		update_option( self::OPTION_PREFIX . $id, $record, false );
		if ( get_option( self::OPTION_PREFIX . $id, null ) !== $record ) {
			$upgrader->restore_temp_backup( array( $backup ) );
			throw new RuntimeException( 'Recovery point metadata did not persist.' );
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
			$external = apply_filters( 'wpconnector_recovery_point_verify', null, $id, $signature, $action, $type, $target );
			if ( ! is_array( $external ) || empty( $external['verified'] ) ) {
				throw new RuntimeException( 'External full-site recovery point could not be verified.' );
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
			if ( ! is_array( $external ) || empty( $external['readback_verified'] ) ) {
				throw new RuntimeException( 'External full-site recovery provider did not verify the restore.' );
			}
			return $external + array( 'restored' => true );
		}
		$upgrader = $this->upgrader( $record['type'] );
		$this->filesystem_ready();
		$restored = $upgrader->restore_temp_backup( array( $record['backup'] ) );
		$target_path = $this->target_path( $record['type'], $record['target'] );
		if ( true !== $restored || ! hash_equals( $record['fingerprint'], $this->directory_fingerprint( $target_path ) ) ) {
			throw new RuntimeException( 'WordPress recovery restore failed independent content verification.' );
		}
		$record['state'] = 'restored';
		$record['restored_at'] = time();
		unset( $record['signature'] );
		$record['signature'] = $this->sign( $record );
		update_option( self::OPTION_PREFIX . $record['id'], $record, false );
		return array( 'restored' => true, 'readback_verified' => true, 'target' => $record['target'] );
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
		$path = 'plugin' === $type
			? WP_PLUGIN_DIR . DIRECTORY_SEPARATOR . dirname( $target )
			: trailingslashit( get_theme_root( $target ) ) . $target;
		$real = realpath( $path );
		if ( false === $real || ! is_dir( $real ) ) {
			throw new RuntimeException( 'Recovery target directory is missing or not a real directory.' );
		}
		return $real;
	}

	/** Create the correct native upgrader for one target type. */
	private function upgrader( string $type ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		$upgrader = 'plugin' === $type
			? new \\Plugin_Upgrader( new \\Automatic_Upgrader_Skin() )
			: new \\Theme_Upgrader( new \\Automatic_Upgrader_Skin() );
		if ( ! method_exists( $upgrader, 'move_to_temp_backup_dir' ) || ! method_exists( $upgrader, 'restore_temp_backup' ) ) {
			throw new RuntimeException( 'This WordPress version does not provide verified temporary backup and restore support.' );
		}
		return $upgrader;
	}

	/** Require direct filesystem access for deterministic backup verification. */
	private function filesystem_ready(): void {
		if ( ! function_exists( 'get_filesystem_method' ) || 'direct' !== get_filesystem_method() || true !== WP_Filesystem() ) {
			throw new RuntimeException( 'Recovery points require direct WordPress filesystem access.' );
		}
	}

	/** Resolve Core's protected temporary backup directory. */
	private function backup_path( array $backup ): string {
		global $wp_filesystem;
		$base = trailingslashit( $wp_filesystem->wp_content_dir() ) . 'upgrade-temp-backup/' . $backup['dir'] . '/' . $backup['slug'];
		$real = realpath( $base );
		if ( false === $real || ! is_dir( $real ) ) {
			throw new RuntimeException( 'WordPress temporary recovery backup directory is missing.' );
		}
		return $real;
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
