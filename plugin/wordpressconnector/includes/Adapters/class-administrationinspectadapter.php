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
		'posts_per_page', 'show_on_front', 'default_category',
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
		$registry->register(
			'core.inspect',
			array( $this, 'core' ),
			array(
				'privileged'  => true,
				'capability'  => 'update_core',
				'description' => 'Read installed WordPress version and available core update.',
			)
		);
	}

	/**
	 * Read only the explicit nonsecret settings allowlist.
	 *
	 * @param array $payload Empty request.
	 * @param array $context Execution context.
	 * @return array Inspected settings and fingerprint.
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
	 * Inspect core without triggering updates or exposing site health details.
	 *
	 * @param array $payload Empty request.
	 * @param array $context Execution context.
	 * @return array Core version and update availability.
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
		return array(
			'version'          => get_bloginfo( 'version' ),
			'update_available' => $available,
			'site_health'      => 'not_evaluated',
		);
	}
}
