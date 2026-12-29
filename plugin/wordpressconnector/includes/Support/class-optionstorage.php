<?php
/**
 * Exact native persisted option observation.
 *
 * @package WordPressConnector
 */

declare( strict_types = 1 );

namespace Webactueel\WordPressConnector\Support;

use RuntimeException;
use Webactueel\WordPressConnector\Security\Policy;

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
	 * Observe one scalar and effective native alloptions membership.
	 *
	 * This verifier never establishes a raw autoload token or an exact
	 * recovery contract. Aliases, heuristics and unknown raw states remain
	 * unproven for recovery; this method is not a connector action.
	 * @param string $name Exact policy-allowed option key.
	 * @return array|null Effective observation or stable verified absence.
	 * @throws RuntimeException When native observation cannot be verified.
	 */
	public static function effective_scalar_state( string $name ): ?array {
		Policy::assertOptionKeyAllowed( $name );
		if ( ! function_exists( 'wp_load_alloptions' ) || ! function_exists( 'has_filter' ) ||
			! function_exists( 'wp_using_ext_object_cache' ) || wp_using_ext_object_cache() ) {
			throw new RuntimeException( 'Effective option verification requires native observable storage without external cache.' );
		}
		foreach ( array( 'pre_update_option', 'pre_update_option_' . $name, 'sanitize_option_' . $name, 'wp_autoload_values_to_autoload' ) as $hook ) {
			if ( has_filter( $hook ) ) {
				throw new RuntimeException( 'Effective option verification cannot use a transformed option.' );
			}
		}
		$before = self::effective_observation( $name );
		$after  = self::effective_observation( $name );
		if ( $before !== $after ) {
			throw new RuntimeException( 'Effective option observation changed during verification.' );
		}
		return $after;
	}

	/**
	 * Read one option, then check freshly loaded native membership.
	 * @param string $name Policy-allowed key.
	 * @return array|null Effective observation only, never raw recovery proof.
	 * @throws RuntimeException When the observed states disagree.
	 */
	private static function effective_observation( string $name ): ?array {
		$observed = self::read( $name );
		$loaded   = wp_load_alloptions( true );
		global $wpdb;
		if ( ! is_array( $loaded ) || ! empty( $wpdb->last_error ) ) {
			throw new RuntimeException( 'Effective option membership could not be observed.' );
		}
		$member = array_key_exists( $name, $loaded );
		if ( null === $observed ) {
			if ( $member ) {
				throw new RuntimeException( 'Effective option membership disagrees with existence.' );
			}
			return null;
		}
		if ( ! is_string( $observed['value'] ?? null ) || is_serialized( $observed['value'] ) ||
			strlen( $observed['value'] ) > 8192 || ( $member && $observed['value'] !== $loaded[ $name ] ) ) {
			throw new RuntimeException( 'Effective option verification requires matching bounded scalar values.' );
		}
		return array( 'value' => $observed['value'], 'effective_autoload' => $member, 'raw_token_verified' => false, 'exact_recovery_supported' => false );
	}

}
