<?php
/**
 * Exact native persisted option observation.
 *
 * @package WordPressConnector
 */

declare( strict_types = 1 );

namespace Webactueel\WordPressConnector\Support;

use RuntimeException;

/**
 * Share the existing option storage guard with bounded settings recovery.
 */
final class OptionStorage {

	/**
	 * Read a native persisted value, rejecting filters and invalidating caches.
	 *
	 * @param string $name Already policy-allowed option name.
	 * @return array|null Normalized stored value or verified absence.
	 * @throws RuntimeException When native database observation is unavailable.
	 */
	public static function read( string $name ): ?array {
		// These hooks can bypass storage or fabricate a default. Only admit
		// exact recovery when the native Options API can observe the row.
		foreach ( array( 'pre_option', 'pre_option_' . $name, 'default_option_' . $name, 'option_' . $name, 'pre_wp_load_alloptions', 'pre_cache_alloptions', 'alloptions' ) as $hook ) {
			if ( function_exists( 'has_filter' ) && has_filter( $hook ) ) {
				throw new RuntimeException( 'Exact WordPress option storage cannot be verified with active option filters.' );
			}
		}
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		$missing = new \stdClass();
		$value   = get_option( $name, $missing );
		global $wpdb;
		if ( ! empty( $wpdb->last_error ) ) {
			throw new RuntimeException( 'Exact WordPress option storage could not be verified.' );
		}
		if ( $value === $missing ) {
			return null;
		}
		// Core stores scalars as strings and serializes arrays/objects.
		// Normalize to that encoding, independent of same-request cache types.
		return array( 'value' => (string) maybe_serialize( $value ) );
	}
}
