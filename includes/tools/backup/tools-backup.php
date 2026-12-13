<?php
/**
 * Read-only backup provider status.
 * Availability predicates and UpdraftPlus metadata design informed by Royal MCP,
 * GPL-2.0-or-later, pinned 938cc157a18792063359c27c646e2691443d6b44,
 * includes/Integrations/{BackupStatus,UpdraftPlus}.php.
 * Do not expose archive names, nonces, paths, storage credentials or arbitrary
 * provider strings. History is not proof an archive exists or is restorable.
 */
defined( 'ABSPATH' ) || exit;

function cowboy_mcp_backup_inventory(): array {
    return [
        'updraftplus' => class_exists( 'UpdraftPlus' ),
        'all-in-one-wp-migration' => defined( 'AI1WM_VERSION' ) && class_exists( 'Ai1wm_Backups' ),
        'wpvivid' => defined( 'WPVIVID_PLUGIN_VERSION' ),
        'jetpack-backup' => defined( 'JETPACK_BACKUP_PLUGIN_DIR' ),
        'backwpup' => class_exists( 'BackWPup', false ) && defined( 'BACKWPUP_PLUGIN_FILE' ),
    ];
}

function cowboy_mcp_updraft_option( string $name, $default ) {
    // Use the provider's network-aware option reader; never enumerate arbitrary
    // options or invoke backup/history refresh/rescan methods.
    return UpdraftPlus_Options::get_updraft_option( $name, $default );
}

function cowboy_mcp_updraft_permission(): ?WP_Error {
    if ( ! current_user_can( Cowboy_MCP_Security::admin_capability() ) ) {
        return new WP_Error( 'insufficient_caps', 'Backup metadata requires the site or network administrator.' );
    }
    if ( ! class_exists( 'UpdraftPlus' ) || ! is_callable( [ 'UpdraftPlus_Options', 'get_updraft_option' ] ) ) {
        return new WP_Error( 'provider_unavailable', 'The UpdraftPlus option reader is unavailable.' );
    }
    return null;
}

/** Return only a bounded numerical timestamp or null. */
function cowboy_mcp_backup_timestamp( $value ): ?int {
    if ( ! is_int( $value ) && !( is_string( $value ) && preg_match( '/^[0-9]{1,10}$/D', $value ) ) ) return null;
    $n = (int) $value;
    return $n > 0 && $n <= 4102444800 ? $n : null;
}

function cowboy_mcp_updraft_history( array $args ): array|WP_Error {
    $error = cowboy_mcp_updraft_permission();
    if ( $error ) return $error;
    $limit = $args['limit'] ?? 20;
    $offset = $args['offset'] ?? 0;
    if ( ! is_int( $limit ) || $limit < 1 || $limit > 100 || ! is_int( $offset ) || $offset < 0 || $offset > 10000 ) {
        return new WP_Error( 'invalid_params', 'Use integer limit 1-100 and offset 0-10000.' );
    }
    try {
        $history = cowboy_mcp_updraft_option( 'updraft_backup_history', [] );
        if ( ! is_array( $history ) || count( $history ) > 10000 ) {
            return new WP_Error( 'history_limit', 'Backup history is invalid or exceeds the supported record limit.' );
        }
        $valid = [];
        $skipped = 0;
        foreach ( $history as $timestamp => $row ) {
            $time = cowboy_mcp_backup_timestamp( $timestamp );
            if ( $time === null || ! is_array( $row ) ) {
                ++$skipped;
                continue;
            }
            $valid[$time] = $row;
        }
        krsort( $valid, SORT_NUMERIC );
        $items = [];
        foreach ( array_slice( $valid, $offset, $limit, true ) as $timestamp => $row ) {
            $entities = [];
            foreach ( [ 'db', 'plugins', 'themes', 'uploads', 'others', 'mu-plugins' ] as $key ) {
                $value = $row[$key] ?? null;
                // Updraft stores archive references as strings or arrays.
                // Never return those references.
                $present = is_string( $value ) && $value !== '';
                if ( is_array( $value ) ) {
                    foreach ( $value as $part ) {
                        if ( is_string( $part ) && $part !== '' ) {
                            $present = true;
                            break;
                        }
                    }
                }
                $entities[$key] = $present;
            }
            $items[] = [ 'recorded_at' => (int) $timestamp, 'entities_recorded' => $entities ];
        }
        $total = count( $valid );
        return [
            'provider' => 'updraftplus', 'records' => $items, 'total' => $total,
            'skipped_invalid_records' => $skipped, 'offset' => $offset,
            'next_offset' => $offset + $limit < $total ? $offset + $limit : null,
            'verification' => 'history_metadata_only',
            'note' => 'Recorded references only; archive availability, completeness, integrity and restore readiness are not verified.',
        ];
    } catch ( \Throwable $e ) {
        return new WP_Error( 'provider_response', 'UpdraftPlus backup history could not be read.' );
    }
}

function cowboy_mcp_updraft_schedule( array $args ): array|WP_Error {
    $error = cowboy_mcp_updraft_permission();
    if ( $error ) return $error;
    try {
        $result = [ 'provider' => 'updraftplus' ];
        foreach ( [
            'files' => [ 'updraft_interval', 'updraft_retain', 'updraft_backup' ],
            'database' => [ 'updraft_interval_database', 'updraft_retain_db', 'updraft_backup_database' ],
        ] as $kind => $keys ) {
            $interval = cowboy_mcp_updraft_option( $keys[0], false );
            $retain = cowboy_mcp_updraft_option( $keys[1], false );
            $allowed = [ 'manual', 'hourly', 'twicedaily', 'daily', 'weekly', 'fortnightly', 'monthly', 'every_2hours', 'every_4hours', 'every_8hours', 'every_12hours' ];
            if ( $interval === false || $interval === '' ) $interval = 'not_configured';
            elseif ( ! is_string( $interval ) || ! in_array( $interval, $allowed, true ) ) $interval = 'custom_or_unknown';
            $retention = is_int( $retain ) || ( is_string( $retain ) && preg_match( '/^[0-9]{1,6}$/D', $retain ) ) ? (int) $retain : null;
            if ( $retention !== null && ( $retention < 0 || $retention > 100000 ) ) $retention = null;
            $result[$kind] = [
                'interval' => $interval, 'retention_count_configured' => $retention,
                'next_run_at' => cowboy_mcp_backup_timestamp( wp_next_scheduled( $keys[2] ) ),
            ];
        }
        $result['note'] = 'Configured schedule and WP-Cron timestamps only. Future execution is not guaranteed.';
        return $result;
    } catch ( \Throwable $e ) {
        return new WP_Error( 'provider_response', 'UpdraftPlus schedule could not be read.' );
    }
}

return [
    'tools' => [
        Cowboy_MCP_Tools::tool( 'wp_backup_get_inventory', '[Backup] Detect five backup-provider APIs. No archive access, remote request or backup operation.', [], [
            'title' => 'Get Backup Provider Inventory', 'readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false,
        ] ),
        Cowboy_MCP_Tools::tool( 'wp_updraft_list_backups', '[Backup] Read recorded UpdraftPlus backup dates and component presence. No file names, nonces, paths, labels, credentials or restore-readiness claims.', [
            'limit' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20 ],
            'offset' => [ 'type' => 'integer', 'minimum' => 0, 'maximum' => 10000, 'default' => 0 ],
        ], [ 'title' => 'List UpdraftPlus Backup History', 'readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false ] ),
        Cowboy_MCP_Tools::tool( 'wp_updraft_get_schedule', '[Backup] Read UpdraftPlus interval, retention and next WP-Cron run, without changing configuration or triggering a backup.', [], [
            'title' => 'Get UpdraftPlus Schedule', 'readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false,
        ] ),
    ],
    'handlers' => [
        'wp_backup_get_inventory' => function ( array $args ): array|WP_Error {
            if ( ! current_user_can( Cowboy_MCP_Security::admin_capability() ) ) return new WP_Error( 'insufficient_caps', 'Backup inventory requires the site or network administrator.' );
            return [ 'providers' => cowboy_mcp_backup_inventory(), 'note' => 'Provider API presence only; no backup or restore verification.' ];
        },
        'wp_updraft_list_backups' => 'cowboy_mcp_updraft_history',
        'wp_updraft_get_schedule' => 'cowboy_mcp_updraft_schedule',
    ],
];
