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
	/**
	 * Observe one native option row and exact explicit autoload token.
	 * The core Options API exposes effective autoload membership but not
	 * the persisted token; read the fixed, prepared row, never caller SQL.
	 *
	 * @param string $name Already policy-allowed option name.
	 * @return array|null Exact reproducible scalar row or verified absence.
	 * @throws RuntimeException When native row state cannot be reproduced.
	 */
	public static function explicit_scalar_row( string $name ): ?array {
		if ( ! function_exists( 'wp_determine_option_autoload_value' ) || ! function_exists( 'wp_set_option_autoload' ) ) {
			throw new RuntimeException( 'Exact managed option recovery requires the native explicit autoload API.' );
		}
		foreach ( array( 'pre_update_option', 'pre_update_option_' . $name, 'sanitize_option_' . $name ) as $hook ) {
			if ( has_filter( $hook ) ) {
				throw new RuntimeException( 'Managed option recovery cannot use a transformed option.' );
			}
		}
		$observed = self::read( $name );
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT option_value, autoload FROM %i WHERE option_name = %s', $wpdb->options, $name ), ARRAY_A );
		if ( ! empty( $wpdb->last_error ) ) {
			throw new RuntimeException( 'Exact option row could not be observed.' );
		}
		if ( null === $row && null === $observed ) {
			return null;
		}
		if ( ! is_array( $row ) || ! is_array( $observed ) ||
			! is_string( $row['option_value'] ?? null ) || $row['option_value'] !== $observed['value'] ||
			is_serialized( $row['option_value'] ) || strlen( $row['option_value'] ) > 8192 ||
			! in_array( $row['autoload'] ?? null, array( 'on', 'off' ), true ) ) {
			throw new RuntimeException( 'Managed option recovery requires a bounded nonserialized scalar and explicit reproducible autoload token.' );
		}
		return array( 'value' => $row['option_value'], 'autoload' => $row['autoload'] );
	}

}
