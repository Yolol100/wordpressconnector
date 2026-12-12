<?php
/**
 * Removes connector-owned WordPress state during plugin uninstall.
 *
 * @package WordPressConnector
 */

declare(strict_types=1);

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$wpconnector_cleanup_current_site = static function (): void {
	foreach ( array(
		'wpconnector_rest_enabled',
		'wpconnector_allow_writes',
		'wpconnector_allow_privileged',
		'wpconnector_allow_sensitive',
		'wpconnector_allow_system_updates',
		'wpconnector_allow_filesystem_writes',
		'wpconnector_mutation_lock',
		'wpconnector_github_oidc_site_pairing_v1',
		'wpconnector_oauth_release_approval_v1',
		'wpconnector_native_oauth_enabled',
		'wpconnector_outbound_local_read',
		'wpconnector_outbound_read_keys',
		'wpconnector_outbound_connect_pending',
		'wpconnector_outbound_schedule',
		'wpconnector_native_oauth_revision',
		'wpconnector_native_oauth_installation',
		'wpconnector_native_oauth_registered_redirect',
	) as $option ) {
		delete_option( $option );
	}

	delete_transient( 'wpconnector_github_oidc_jwks_v1' );
	delete_transient( 'wpconnector_native_oauth_cimd_verified' );
	wp_clear_scheduled_hook( 'wpconnector_native_oauth_cleanup' );
	wp_clear_scheduled_hook( 'wpconnector_outbound_read_tick' );

	global $wpdb;
	foreach ( array(
		'wpconnector_snapshot_',
		'wpconnector_processed_',
		'wpconnector_oidc_replay_',
		'_transient_wpconnector_oidc_jti_',
		'_transient_timeout_wpconnector_oidc_jti_',
		'_transient_wpconnector_oauth_',
		'_transient_timeout_wpconnector_oauth_',
		'wpconnector_oauth_release_claim_',
		'wpconnector_native_oauth_',
		'_transient_wpconnector_native_oauth_',
		'_transient_timeout_wpconnector_native_oauth_',
		'_transient_wpconnector_nat_oauth_',
		'_transient_timeout_wpconnector_nat_oauth_',
	) as $prefix ) {
		$like = $wpdb->esc_like( $prefix ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall-only prepared options cleanup requires fresh data, not a stale cache.
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) );
		foreach ( (array) $names as $name ) {
			if ( is_string( $name ) && 0 === strpos( $name, $prefix ) ) {
				delete_option( $name );
			}
		}
	}
};

if ( is_multisite() && function_exists( 'get_sites' ) ) {
	$wpconnector_offset = 0;
	do {
		$wpconnector_site_ids = get_sites(
			array(
				'fields'  => 'ids',
				'number'  => 100,
				'offset'  => $wpconnector_offset,
				'orderby' => 'id',
				'order'   => 'ASC',
			)
		);
		foreach ( (array) $wpconnector_site_ids as $wpconnector_site_id ) {
			switch_to_blog( (int) $wpconnector_site_id );
			$wpconnector_cleanup_current_site();
			restore_current_blog();
		}
		$wpconnector_count   = count( (array) $wpconnector_site_ids );
		$wpconnector_offset += $wpconnector_count;
	} while ( 100 === $wpconnector_count );
} else {
	$wpconnector_cleanup_current_site();
}
