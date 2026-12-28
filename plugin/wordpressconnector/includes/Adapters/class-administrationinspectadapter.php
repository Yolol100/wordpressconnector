<?php
/**
 * Bounded read-only WordPress core and settings inspections.
 *
 * @package WordPressConnector
 */

declare( strict_types = 1 );

namespace Webactueel\WordPressConnector\Adapters;

use RuntimeException;
use Webactueel\WordPressConnector\Runtime\Registry;
use Webactueel\WordPressConnector\Support\Fingerprint;

/**
 * Contract 21/26 inspection endpoints; writes require separate recovery contracts.
 */
final class AdministrationInspectAdapter {
	/** Nonsecret site options. Never include home, siteurl or Connector options. */
	private const SETTINGS = array(
		'blogname', 'blogdescription', 'WPLANG', 'timezone_string',
		'date_format', 'time_format', 'permalink_structure',
		'default_comment_status', 'comments_notify', 'moderation_notify',
		'thumbnail_size_w', 'thumbnail_size_h', 'medium_size_w',
		'medium_size_h', 'large_size_w', 'large_size_h',
		'posts_per_page', 'show_on_front', 'default_category', 'default_ping_status', 'page_on_front', 'page_for_posts',
	);

	/**
	 * Register bounded inspections.
	 *
	 * @param Registry $registry Action registry.
	 */
	public function register( Registry $registry ): void {
		$metadata = array(
			'privileged'  => true,
			'capability'  => 'manage_options',
			'description' => 'Read bounded WordPress configuration without secrets.',
		);
		$registry->register( 'settings.inspect', array( $this, 'settings' ), $metadata );
		$registry->register( 'settings.update', array( $this, 'update_settings' ), array_merge( $metadata, array( 'mutation' => true, 'description' => 'Update an explicit nonsecret WordPress settings allowlist with a before-image restore point.' ) ) );
		$registry->register( 'settings.restore', array( $this, 'restore_settings' ), array( 'mutation' => true, 'privileged' => true, 'capability' => 'manage_options', 'description' => 'Restore a settings before-image only through Connector rollback.' ) );
		$registry->register(
			'core.inspect',
			array( $this, 'core' ),
			array(
				'privileged'             => true,
				'public_repository_safe' => true,
				'capability'             => 'update_core',
				'description'            => 'Read installed WordPress version, cached Site Health counts and update availability.',
			)
		);
	}

	/**
	 * Read only the explicit nonsecret settings allowlist.
	 *
	 * @param array $payload Empty request.
	 * @param array $context Execution context.
	 * @return array Inspected settings and fingerprint.
	 * @throws \RuntimeException If validation or the requested operation fails.
	 */
	public function settings( array $payload, array $context ): array {
		unset( $context );
		if ( $payload ) {
			throw new RuntimeException( 'settings.inspect requires an empty payload.' );
		}
		$values = array();
		foreach ( self::SETTINGS as $key ) {
			$value = get_option( $key, '' );
			if ( ! is_scalar( $value ) ) {
				throw new RuntimeException( 'Unsupported WordPress settings value.' );
			}
			$values[ $key ] = (string) $value;
		}
		return array(
			'fields'      => $values,
			'fingerprint' => Fingerprint::make( $values ),
		);
	}


	/**
	 * Update an explicit nonsecret WordPress settings allowlist.
	 *
	 * @param array $payload Requested settings fields.
	 * @param array $context Execution context.
	 * @return array Update result with a durable before-image.
	 * @throws \RuntimeException If validation or the requested operation fails.
	 */
	public function update_settings( array $payload, array $context ): array {
		if ( array_diff( array_keys( $payload ), array( 'fields' ) ) ) {
			throw new RuntimeException( 'settings.update accepts only fields.' );
		}
		$fields = $this->validate_settings_fields( $payload['fields'] ?? null );
		// Native get_option can return typed cached scalars in the writing
		// process, but persisted WordPress option scalars are strings.
		$projected = array();
		foreach ( $fields as $key => $value ) {
			if ( ! $this->setting_exists( $key ) ) {
				throw new RuntimeException( 'Settings without an existing persisted row require an existence-aware restore contract.' );
			}
			$clean = sanitize_option( $key, $value );
			if ( ! is_scalar( $clean ) ) {
				throw new RuntimeException( 'Unsupported sanitized WordPress setting value.' );
			}
			$projected[ $key ] = (string) $clean;
		}
		$before = $this->settings_snapshot();
		$after  = array_replace( $before, $projected );
		$result = array(
			'before'               => $before,
			'after'                => $after,
			'_current_fingerprint' => Fingerprint::make( $before ),
			'_rollback'            => array(
				'action'  => 'settings.restore',
				'payload' => array(
					'fields'                     => $before,
					'expected_after_fingerprint' => Fingerprint::make( $after ),
				),
			),
		);
		if ( ! empty( $context['dry_run'] ) ) {
			return $result;
		}
		foreach ( $fields as $key => $value ) {
			if ( $before[ $key ] !== $after[ $key ] ) {
				update_option( $key, $value );
			}
		}
		if ( $this->settings_snapshot() !== $after ) {
			foreach ( $before as $key => $value ) {
				if ( array_key_exists( $key, $fields ) && $before[ $key ] !== $after[ $key ] ) {
					update_option( $key, $value );
				}
			}
			throw new RuntimeException( 'WordPress settings readback failed; before-image restoration was attempted.' );
		}
		if ( array_key_exists( 'permalink_structure', $fields ) ) {
			flush_rewrite_rules( false );
		}
		$result['after']             = $this->settings_snapshot();
		$result['readback_verified'] = true;
		$result['_rollback']['payload']['expected_after_fingerprint'] = Fingerprint::make( $result['after'] );
		return $result;
	}

	/**
	 * Restore a settings before-image only through the Connector rollback path.
	 *
	 * @param array $payload Stored restore package.
	 * @param array $context Execution context.
	 * @return array Restore result.
	 * @throws \RuntimeException If validation or the requested operation fails.
	 */
	public function restore_settings( array $payload, array $context ): array {
		if ( empty( $context['rollback_mode'] ) || array_diff( array_keys( $payload ), array( 'fields', 'expected_after_fingerprint' ) ) ) {
			throw new RuntimeException( 'settings.restore is available only through a validated Connector rollback.' );
		}
		$before   = $this->settings_snapshot();
		$expected = $payload['expected_after_fingerprint'] ?? '';
		if ( ! is_string( $expected ) || ! preg_match( '/^[a-f0-9]{64}$/D', $expected )
			|| ! hash_equals( $expected, Fingerprint::make( $before ) ) ) {
			throw new RuntimeException( 'WordPress settings changed after the original update; restore refused.' );
		}
		$fields = $payload['fields'] ?? null;
		if ( ! is_array( $fields ) || array_diff( array_keys( $fields ), self::SETTINGS )
			|| array_diff( self::SETTINGS, array_keys( $fields ) ) ) {
			throw new RuntimeException( 'WordPress settings restore package is incomplete.' );
		}
		foreach ( $fields as $key => $value ) {
			if ( ! is_string( $value ) ) {
				throw new RuntimeException( 'WordPress settings restore package uses an unsupported scalar representation.' );
			}
			if ( $before[ $key ] !== $value && ! $this->setting_exists( $key ) ) {
				throw new RuntimeException( 'WordPress settings restore target no longer has a persisted row.' );
			}
		}
		if ( ! empty( $context['dry_run'] ) ) {
			return array( 'would_restore' => true, '_current_fingerprint' => Fingerprint::make( $before ) );
		}
		// Keep unrelated fields byte-untouched, including absent default
		// options. Restore only the differences bound to the saved fingerprint.
		foreach ( $fields as $key => $value ) {
			if ( $before[ $key ] !== $value ) {
				update_option( $key, $value );
			}
		}
		if ( $this->settings_snapshot() !== $fields ) {
			throw new RuntimeException( 'WordPress settings restore readback failed.' );
		}
		flush_rewrite_rules( false );
		return array( 'restored' => true, 'readback_verified' => true );
	}

	/**
	 * Read the complete safe settings snapshot.
	 *
	 * @return array Nonsecret settings.
	 * @throws \\RuntimeException If a stored value is not scalar.
	 */
	private function settings_snapshot(): array {
		$values = array();
		foreach ( self::SETTINGS as $key ) {
			$value = get_option( $key, '' );
			if ( ! is_scalar( $value ) ) {
				throw new RuntimeException( 'Unsupported WordPress settings value.' );
			}
			$values[ $key ] = (string) $value;
		}
		return $values;
	}

	/**
	 * Check exact persisted existence without trusting filtered option defaults.
	 *
	 * @param string $key Already allowlisted native option name.
	 * @return bool
	 */
	private function setting_exists( string $key ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- exact read-only existence proof.
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT option_id FROM %i WHERE option_name = %s', $wpdb->options, $key ) );
	}

	/**
	 * Validate the bounded settings payload.
	 *
	 * @param mixed $fields Requested fields.
	 * @return array Validated fields.
	 * @throws \RuntimeException If validation or the requested operation fails.
	 */
	private function validate_settings_fields( $fields ): array {
		if ( ! is_array( $fields ) || ! $fields || count( $fields ) > count( self::SETTINGS )
			|| array_keys( $fields ) === range( 0, count( $fields ) - 1 ) ) {
			throw new RuntimeException( 'settings.update requires named fields.' );
		}
		$validated = array();
		foreach ( $fields as $key => $value ) {
			if ( ! in_array( $key, self::SETTINGS, true ) ) {
				throw new RuntimeException( 'Protected or unsupported WordPress setting.' );
			}
			if ( in_array( $key, array( 'comments_notify', 'moderation_notify' ), true ) ) {
				if ( ! is_bool( $value ) ) {
					throw new RuntimeException( 'Discussion flags must be booleans.' );
				}
			} elseif ( in_array( $key, array( 'thumbnail_size_w', 'thumbnail_size_h', 'medium_size_w', 'medium_size_h', 'large_size_w', 'large_size_h', 'posts_per_page', 'default_category', 'page_on_front', 'page_for_posts' ), true ) ) {
				if ( ! is_int( $value ) || $value < 0 || $value > 10000 ) {
					throw new RuntimeException( 'Numeric WordPress setting is outside its allowed range.' );
				}
			} elseif ( 'show_on_front' === $key ) {
				if ( ! in_array( $value, array( 'posts', 'page' ), true ) ) {
					throw new RuntimeException( 'show_on_front must be posts or page.' );
				}
			} elseif ( in_array( $key, array( 'default_comment_status', 'default_ping_status' ), true ) ) {
				if ( ! in_array( $value, array( 'open', 'closed' ), true ) ) {
					throw new RuntimeException( 'Discussion status must be open or closed.' );
				}
			} elseif ( ! is_string( $value ) || strlen( $value ) > 200 || preg_match( '/[\x00-\x1F\x7F]/', $value ) ) {
				throw new RuntimeException( 'WordPress setting must be bounded plain text.' );
			}
			$validated[ $key ] = $value;
		}
		return $validated;
	}

	/**
	 * Inspect core without triggering updates or exposing site health details.
	 *
	 * @param array $payload Empty request.
	 * @param array $context Execution context.
	 * @return array Core version and update availability.
	 * @throws \RuntimeException If validation or the requested operation fails.
	 */
	public function core( array $payload, array $context ): array {
		unset( $context );
		if ( $payload ) {
			throw new RuntimeException( 'core.inspect requires an empty payload.' );
		}
		$updates = get_site_transient( 'update_core' );
		$available = false;
		if ( is_object( $updates ) && isset( $updates->updates ) && is_array( $updates->updates ) ) {
			foreach ( $updates->updates as $update ) {
				if ( is_object( $update ) && 'upgrade' === ( $update->response ?? '' ) ) {
					$available = true;
					break;
				}
			}
		}
		$health_raw = get_transient( 'health-check-site-status-result' );
		$health = is_string( $health_raw ) ? json_decode( $health_raw, true ) : null;
		$health_summary = is_array( $health )
			&& isset( $health['good'], $health['recommended'], $health['critical'] )
			? array(
				'status'      => 'cached',
				'good'        => max( 0, (int) $health['good'] ),
				'recommended' => max( 0, (int) $health['recommended'] ),
				'critical'    => max( 0, (int) $health['critical'] ),
			)
			: array( 'status' => 'unavailable' );
		return array(
			'version'          => get_bloginfo( 'version' ),
			'update_available' => $available,
			'site_health'      => $health_summary,
		);
	}
}
