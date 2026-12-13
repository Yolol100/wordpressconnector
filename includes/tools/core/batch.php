<?php
defined( 'ABSPATH' ) || exit;

return [
    'tools' => [
        Cowboy_MCP_Tools::tool( 'wp_read_batch', '[Content] Read 1-25 published page/post details or lists in one request. All leaf names, arguments, permissions and exact post targets are preflighted before dispatch. No writes, nested batches, password-protected post content or post metadata. Reads are sequential, not an atomic database snapshot.', [
            'calls' => [
                'type' => 'array', 'required' => true, 'minItems' => 1, 'maxItems' => 25,
                'description' => 'Each call is wp_get_post (post_id) or wp_list_posts (published posts/pages, bounded filters).',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'name' => [ 'type' => 'string', 'enum' => [ 'wp_get_post', 'wp_list_posts' ] ],
                        'arguments' => [ 'type' => 'object' ],
                    ],
                    'required' => [ 'name', 'arguments' ],
                ],
            ],
        ], [
            'title' => 'Read Batch', 'readOnlyHint' => true, 'destructiveHint' => false,
            'idempotentHint' => true, 'openWorldHint' => false,
        ] ),

        Cowboy_MCP_Tools::tool( 'wp_batch_execute', '[System] Execute multiple tools sequentially in a single request. Each call runs in order; errors do not stop subsequent calls. Recursive batch calls are not allowed. Max 50 calls per batch. dry_run: false on the batch reaches each call that does not set its own dry_run.', [
            'calls' => [
                'type'        => 'array',
                'description' => 'Array of tool calls to execute sequentially',
                'required'    => true,
                'items'       => [
                    'type' => 'object',
                    'properties' => [
                        'name'      => [ 'type' => 'string', 'description' => 'Tool name to call (e.g. "wp_site_info")' ],
                        'arguments' => [ 'type' => 'object', 'description' => 'Arguments to pass to the tool' ],
                    ],
                    'required' => [ 'name', 'arguments' ],
                ],
            ],
        ], [
            'title'           => 'Batch Execute Tools',
            'readOnlyHint'    => false,
            'destructiveHint' => true,
            'idempotentHint'  => false,
            'openWorldHint'   => false,
        ]),

        Cowboy_MCP_Tools::tool( 'cowboy_mcp_get_audit_log', '[System] Query the MCP audit log. Returns timestamped entries for tool calls, errors, and auth events.', [
            'event'     => [ 'type' => 'string',  'description' => 'Filter by event type (e.g. tool_call, tool_error, auth_invalid_key)' ],
            'tool'      => [ 'type' => 'string',  'description' => 'Filter by tool name' ],
            'key_id'    => [ 'type' => 'string',  'description' => 'Filter by API key ID' ],
            'date_from' => [ 'type' => 'string',  'description' => 'Start date (YYYY-MM-DD)' ],
            'date_to'   => [ 'type' => 'string',  'description' => 'End date (YYYY-MM-DD)' ],
            'per_page'  => [ 'type' => 'integer', 'description' => 'Results per page', 'default' => 50 ],
            'page'      => [ 'type' => 'integer', 'description' => 'Page number', 'default' => 1 ],
        ], [
            'title'           => 'Get Audit Log',
            'readOnlyHint'    => true,
            'destructiveHint' => false,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ], [
            'type' => 'object',
            'properties' => [
                'total'   => [ 'type' => 'integer' ],
                'page'    => [ 'type' => 'integer' ],
                'entries' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'id'         => [ 'type' => 'integer' ],
                            'event'      => [ 'type' => 'string' ],
                            'tool'       => [ 'type' => 'string' ],
                            'key_id'     => [ 'type' => 'string' ],
                            'context'    => [ 'type' => 'object' ],
                            'created_at' => [ 'type' => 'string' ],
                        ],
                    ],
                ],
            ],
        ]),
    ],
    'handlers' => [
        'wp_read_batch' => function ( array $a ): array|WP_Error {
            $calls = $a['calls'] ?? null;
            if ( array_diff( array_keys( $a ), [ 'calls' ] ) || ! is_array( $calls ) ||
                 array_values( $calls ) !== $calls || count( $calls ) < 1 || count( $calls ) > 25 ) {
                return new WP_Error( 'invalid_read_batch', 'Provide only 1-25 ordered read calls.' );
            }
            $plan = [];
            foreach ( $calls as $index => $call ) {
                $name = is_array( $call ) ? ( $call['name'] ?? null ) : null;
                $args = is_array( $call ) ? ( $call['arguments'] ?? null ) : null;
                if ( ! is_array( $call ) || array_diff( array_keys( $call ), [ 'name', 'arguments' ] ) ||
                     ! in_array( $name, [ 'wp_get_post', 'wp_list_posts' ], true ) || ! is_array( $args ) ) {
                    return new WP_Error( 'invalid_read_batch', 'Unsupported leaf at index ' . $index . '.' );
                }
                if ( ! Cowboy_MCP_Tools::tool_permitted( $name ) ) {
                    return new WP_Error( 'read_batch_leaf_denied', 'Read leaf is not allowed at index ' . $index . '.' );
                }
                if ( 'wp_get_post' === $name ) {
                    $id = $args['post_id'] ?? null;
                    if ( array_keys( $args ) !== [ 'post_id' ] || ! is_int( $id ) || $id < 1 ) {
                        return new WP_Error( 'invalid_read_batch', 'Expected an exact positive post_id at index ' . $index . '.' );
                    }
                    $post = get_post( $id );
                    if ( ! $post instanceof WP_Post || ! in_array( $post->post_type, [ 'post', 'page' ], true ) ||
                         'publish' !== $post->post_status || '' !== $post->post_password || ! current_user_can( 'read_post', $id ) ) {
                        return new WP_Error( 'read_batch_leaf_denied', 'Published readable post/page required at index ' . $index . '.' );
                    }
                } else {
                    $allowed = [ 'post_type', 'status', 'search', 'orderby', 'order', 'per_page', 'page' ];
                    if ( array_diff( array_keys( $args ), $allowed ) ) {
                        return new WP_Error( 'invalid_read_batch', 'Unexpected list parameter at index ' . $index . '.' );
                    }
                    $args += [ 'post_type' => 'post', 'status' => 'publish', 'per_page' => 20, 'page' => 1, 'orderby' => 'date', 'order' => 'DESC' ];
                    if ( ! in_array( $args['post_type'], [ 'post', 'page' ], true ) || 'publish' !== $args['status'] ||
                         ! is_int( $args['per_page'] ) || $args['per_page'] < 1 || $args['per_page'] > 50 ||
                         ! is_int( $args['page'] ) || $args['page'] < 1 || $args['page'] > 1000 ||
                         ! in_array( $args['orderby'], [ 'ID', 'date', 'title', 'modified', 'menu_order' ], true ) ||
                         ! in_array( $args['order'], [ 'ASC', 'DESC' ], true ) ||
                         ( array_key_exists( 'search', $args ) && ( ! is_string( $args['search'] ) || strlen( $args['search'] ) > 200 ) ) ) {
                        return new WP_Error( 'invalid_read_batch', 'Invalid bounded published list at index ' . $index . '.' );
                    }
                }
                $plan[] = [ 'name' => $name, 'arguments' => $args ];
            }
            $results = [];
            $bytes = 0;
            foreach ( $plan as $index => $leaf ) {
                // Never invoke handlers directly. Every concrete read still goes through
                // the normal live tool, scope, policy and audit checks.
                $result = Cowboy_MCP_Tools::call_tool( $leaf );
                if ( is_wp_error( $result ) || ! is_array( $result ) || ! empty( $result['isError'] ) ) {
                    $results[] = [ 'index' => $index, 'tool' => $leaf['name'], 'ok' => false ];
                    continue;
                }
                $data = $result['structuredContent'] ?? json_decode( $result['content'][0]['text'] ?? '', true );
                if ( ! is_array( $data ) ) {
                    $results[] = [ 'index' => $index, 'tool' => $leaf['name'], 'ok' => false ];
                    continue;
                }
                if ( 'wp_get_post' === $leaf['name'] ) {
                    $id = $leaf['arguments']['post_id'];
                    $post = get_post( $id );
                    if ( ! $post instanceof WP_Post || $id !== ( $data['ID'] ?? null ) ||
                         ! in_array( $post->post_type, [ 'post', 'page' ], true ) || 'publish' !== $post->post_status ||
                         '' !== $post->post_password || ! current_user_can( 'read_post', $id ) ||
                         'publish' !== ( $data['status'] ?? null ) || ! in_array( $data['type'] ?? null, [ 'post', 'page' ], true ) ) {
                        $results[] = [ 'index' => $index, 'tool' => $leaf['name'], 'ok' => false ];
                        continue;
                    }
                    $data = array_intersect_key( $data, array_flip( [ 'ID', 'title', 'slug', 'status', 'type', 'content', 'excerpt', 'date', 'modified', 'permalink' ] ) );
                } else {
                    if ( ! is_array( $data['posts'] ?? null ) ) {
                        $results[] = [ 'index' => $index, 'tool' => $leaf['name'], 'ok' => false ];
                        continue;
                    }
                    $items = [];
                    foreach ( $data['posts'] as $row ) {
                        $id = is_array( $row ) ? ( $row['ID'] ?? null ) : null;
                        $post = is_int( $id ) && $id > 0 ? get_post( $id ) : null;
                        if ( ! $post instanceof WP_Post || $leaf['arguments']['post_type'] !== $post->post_type ||
                             'publish' !== $post->post_status || '' !== $post->post_password || ! current_user_can( 'read_post', $id ) ) {
                            continue;
                        }
                        $items[] = array_intersect_key( $row, array_flip( [ 'ID', 'title', 'slug', 'status', 'type', 'date', 'modified', 'permalink' ] ) );
                    }
                    $data = [ 'posts' => $items, 'page' => $leaf['arguments']['page'], 'per_page' => $leaf['arguments']['per_page'],
                        'returned' => count( $items ), 'filtered' => count( $data['posts'] ) - count( $items ),
                        'has_more' => (int) ( $data['pages'] ?? 0 ) > $leaf['arguments']['page'] ];
                }
                $encoded = wp_json_encode( $data, JSON_UNESCAPED_SLASHES );
                if ( ! is_string( $encoded ) || $bytes + strlen( $encoded ) > 1048576 ) {
                    return new WP_Error( 'read_batch_response_limit', 'Read batch response exceeds 1 MiB. Request fewer or smaller reads.' );
                }
                $bytes += strlen( $encoded );
                $results[] = [ 'index' => $index, 'tool' => $leaf['name'], 'ok' => true, 'data' => $data ];
            }
            return [ 'results' => $results, 'total' => count( $results ), 'all_succeeded' => ! in_array( false, array_column( $results, 'ok' ), true ) ];
        },

        'wp_batch_execute' => function ( array $a ) {
            // Request-scoped guard: blocks ANY nested batch, including one smuggled in
            // via cowboy_run (whose sub-call name is "cowboy_run", not "wp_batch_execute").
            static $in_batch = false;
            if ( $in_batch ) {
                return new WP_Error( 'recursive_batch', 'Nested batch execution is not allowed.' );
            }

            $calls   = $a['calls'] ?? [];
            $max     = 50;
            $results = [];

            if ( count( $calls ) > $max ) {
                return new WP_Error( 'too_many_calls', "Batch limited to {$max} calls." );
            }

            $in_batch = true;
            $batch_uuid = null;
            if ( class_exists( 'Cowboy_MCP_Rollback' ) ) {
                $batch_uuid                    = wp_generate_uuid4();
                Cowboy_MCP_Rollback::$batch_id = $batch_uuid;
            }
            try {
                foreach ( $calls as $i => $call ) {
                    $name = $call['name'] ?? '';
                    $args = $call['arguments'] ?? [];

                    // Prevent recursive batch calls (direct by name).
                    if ( $name === 'wp_batch_execute' ) {
                        $results[] = [ 'index' => $i, 'tool' => $name, 'error' => 'Recursive batch not allowed.' ];
                        continue;
                    }

                    // An explicit false comes only from a caller who means it. A step's own
                    // value wins, and cowboy_run's step is the tool it carries.
                    if ( false === ( $a['dry_run'] ?? null ) && is_array( $args ) ) {
                        if ( 'cowboy_run' !== $name ) {
                            $args += [ 'dry_run' => false ];
                        } elseif ( is_array( $args['arguments'] ?? [] ) ) {
                            $args['arguments'] = (array) ( $args['arguments'] ?? [] ) + [ 'dry_run' => false ];
                        }
                    }

                    $result = Cowboy_MCP_Tools::call_tool([
                        'name'      => $name,
                        'arguments' => $args,
                    ]);

                    $results[] = [
                        'index'  => $i,
                        'tool'   => $name,
                        'result' => $result,
                    ];
                }
            } finally {
                $in_batch = false;
                if ( class_exists( 'Cowboy_MCP_Rollback' ) ) {
                    Cowboy_MCP_Rollback::$batch_id = null;
                }
            }

            return [ 'results' => $results, 'total' => count( $results ), 'batch_id' => $batch_uuid ];
        },

        'cowboy_mcp_get_audit_log' => function ( array $a ) {
            if ( ! class_exists( 'Cowboy_MCP_Audit_Log' ) ) {
                return new WP_Error( 'unavailable', 'Audit log is not available.' );
            }
            return Cowboy_MCP_Audit_Log::query( $a );
        },
    ],
];
