<?php
/**
 * Read-only Redirection metadata. Inspired by Royal MCP Free Redirection.php,
 * GPL-2.0-or-later (938cc157a18792063359c27c646e2691443d6b44).
 * The SQL projection deliberately excludes source/destination, match_data,
 * titles, group names and request/log data. No redirect is followed or changed.
 */
defined( 'ABSPATH' ) || exit;

function cowboy_mcp_redirection_permission( bool $groups ): ?WP_Error {
    if ( ! current_user_can( Cowboy_MCP_Security::admin_capability() ) ) {
        return new WP_Error( 'insufficient_caps', 'Redirection metadata requires the site administrator.' );
    }
    if ( ! defined( 'REDIRECTION_VERSION' ) || ! class_exists( 'Red_Item' ) || ! class_exists( 'Red_Group' ) ) {
        return new WP_Error( 'provider_unavailable', 'The supported Redirection model API is unavailable.' );
    }
    $permission = $groups ? 'redirection_cap_group_manage' : 'redirection_cap_redirect_manage';
    try {
        // The provider's own permission filters must be honored even for an administrator.
        if ( is_callable( [ '\Redirection\Core\Capabilities', 'has_access' ] ) ) {
            $allowed = \Redirection\Core\Capabilities::has_access( $permission );
        } elseif ( is_callable( [ 'Redirection_Capabilities', 'has_access' ] ) ) {
            $allowed = Redirection_Capabilities::has_access( $permission );
        } else {
            return new WP_Error( 'provider_unavailable', 'The Redirection capability API is unavailable.' );
        }
        if ( ! $allowed ) return new WP_Error( 'insufficient_caps', 'Redirection provider permission is required.' );
    } catch ( \Throwable $e ) {
        return new WP_Error( 'insufficient_caps', 'Redirection provider permission could not be established.' );
    }
    return null;
}

/** Bounded, exact literal path; never evaluate user or provider regexes. */
function cowboy_mcp_redirection_literal_path( $value ): bool {
    return is_string( $value ) && strlen( $value ) <= 512 &&
        (bool) preg_match( '#^/(?!/)[a-zA-Z0-9._~/-]*$#D', $value ) &&
        ! str_contains( $value, '//' );
}

function cowboy_mcp_redirection_read( array $args, bool $groups ): array|WP_Error {
    $error = cowboy_mcp_redirection_permission( $groups );
    if ( $error ) return $error;

    $limit = $args['limit'] ?? 20;
    $after = $args['after_id'] ?? 0;
    if ( ! is_int( $limit ) || $limit < 1 || $limit > 100 ||
         ! is_int( $after ) || $after < 0 || $after > 4294967295 ) {
        return new WP_Error( 'invalid_params', 'Use integer limit 1-100 and after_id 0-4294967295.' );
    }

    global $wpdb;
    // WordPress >= 6.2 provides safe identifier placeholders.
    if ( ! $wpdb->has_cap( 'identifier_placeholders' ) ) {
        return new WP_Error( 'provider_unavailable', 'The database identifier API is unavailable.' );
    }
    $table = $wpdb->prefix . ( $groups ? 'redirection_groups' : 'redirection_items' );
    $values = [ $table, $after ];
    $sql = $groups
        ? 'SELECT id, module_id, status, position FROM %i WHERE id > %d'
        : 'SELECT id, group_id, status, position, regex, action_code, action_type, match_type FROM %i WHERE id > %d';
    if ( ! $groups && array_key_exists( 'group_id', $args ) ) {
        if ( ! is_int( $args['group_id'] ) || $args['group_id'] < 1 || $args['group_id'] > 2147483647 ) {
            return new WP_Error( 'invalid_params', 'group_id must be a positive integer.' );
        }
        $sql .= ' AND group_id = %d';
        $values[] = $args['group_id'];
    }
    if ( ! $groups && array_key_exists( 'source_path', $args ) ) {
        if ( ! cowboy_mcp_redirection_literal_path( $args['source_path'] ) ) {
            return new WP_Error( 'invalid_params', 'source_path must be a literal ASCII path without query, fragment, encoding, regex or host.' );
        }
        // Exact stored value, case-sensitive even under a case-insensitive collation.
        // This does not simulate the provider's matching logic.
        $sql .= ' AND regex = 0 AND BINARY url = BINARY %s';
        $values[] = $args['source_path'];
    }
    $sql .= ' ORDER BY id ASC LIMIT %d';
    $values[] = $limit + 1;
    $previous = $wpdb->suppress_errors( true );
    try {
        $query = $wpdb->prepare( $sql, $values );
        if ( ! is_string( $query ) || $query === '' ) {
            return new WP_Error( 'provider_response', 'The Redirection metadata query could not be prepared.' );
        }
        $rows = $wpdb->get_results( $query, ARRAY_A );
        if ( $wpdb->last_error !== '' || ! is_array( $rows ) || count( $rows ) > $limit + 1 ) {
            return new WP_Error( 'provider_response', 'Redirection metadata is unavailable. The schema may not be installed or supported.' );
        }
    } catch ( \Throwable $e ) {
        return new WP_Error( 'provider_response', 'Redirection metadata could not be read.' );
    } finally {
        $wpdb->suppress_errors( $previous );
    }
    $more = count( $rows ) > $limit;
    $records = [];
    foreach ( array_slice( $rows, 0, $limit ) as $r ) {
        $id = (int) $r['id'];
        if ( $id <= $after || $id > 4294967295 ) {
            return new WP_Error( 'provider_response', 'Unexpected Redirection record identifier.' );
        }
        $after = $id;
        $record = [
            'id' => $id,
            'status' => in_array( $r['status'], [ 'enabled', 'disabled' ], true ) ? $r['status'] : 'unknown',
            'position' => max( 0, (int) $r['position'] ),
        ];
        if ( $groups ) {
            $record['module_id'] = max( 0, (int) $r['module_id'] );
        } else {
            $record['group_id'] = max( 0, (int) $r['group_id'] );
            $record['regex'] = (int) $r['regex'] !== 0;
            $http = (int) $r['action_code'];
            $record['http_code'] = $http >= 100 && $http <= 599 ? $http : null;
            $record['action_type'] = in_array( $r['action_type'], [ 'url', 'error', 'pass', 'random', 'nothing' ], true ) ? $r['action_type'] : 'other';
            $record['match_type'] = $r['match_type'] === 'url' ? 'url' : 'conditional_or_other';
        }
        $records[] = $record;
    }
    return [
        'provider' => 'redirection', 'records' => $records,
        'count' => count( $records ), 'next_after_id' => $more ? $after : null,
        'verification' => 'stored_metadata_only',
        'note' => 'Stored rules/groups only. A source_path filter matches the exact stored non-regex path, not effective routing. No redirect was followed.',
    ];
}

$pagination = [
    'limit' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20 ],
    'after_id' => [ 'type' => 'integer', 'minimum' => 0, 'maximum' => 4294967295, 'default' => 0 ],
];
$annotations = [ 'readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false ];
return [
    'tools' => [
        Cowboy_MCP_Tools::tool( 'wp_redirection_list_rules', '[SEO] Read stored Redirection rule IDs, group, status, regex flag, action and HTTP code. Optional exact non-regex source path filter. No URLs, targets, logs or routing simulation.', $pagination + [
            'group_id' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 2147483647 ],
            'source_path' => [ 'type' => 'string', 'description' => 'Exact stored literal path without query, fragment, encoding, regex or host, e.g. /old-page/' ],
        ], [ 'title' => 'List Redirection Rule Metadata' ] + $annotations ),
        Cowboy_MCP_Tools::tool( 'wp_redirection_list_groups', '[SEO] Read stored Redirection group IDs, module, position and status. No group names, URLs or changes.', $pagination, [ 'title' => 'List Redirection Group Metadata' ] + $annotations ),
    ],
    'handlers' => [
        'wp_redirection_list_rules' => static fn( array $args ) => cowboy_mcp_redirection_read( $args, false ),
        'wp_redirection_list_groups' => static fn( array $args ) => cowboy_mcp_redirection_read( $args, true ),
    ],
];
