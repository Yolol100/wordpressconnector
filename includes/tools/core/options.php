<?php
defined( 'ABSPATH' ) || exit;

return [
    'tools' => [
        Cowboy_MCP_Tools::tool( 'wp_site_identity_inspect', '[Settings] Read exactly four nonsecret identity fields for this site and a fingerprint of the unredacted stored values. No network or cross-site option access.', [], [ 'readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false ] ),

        Cowboy_MCP_Tools::tool( 'wp_get_option', '[Settings] Read one allowlisted nonsecret scalar WordPress Core option only. No arbitrary plugin options, secrets or role settings.', [ 'option_name' => [ 'type' => 'string', 'required' => true ] ], [ 'readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false ] ),

        Cowboy_MCP_Tools::tool( 'wp_update_option', '[Settings] Update a WordPress option value. Protected options (core URLs, admin email, credentials, API keys, role/capability maps, mail relay, and plugin internals) are blocked from modification.', [
            'option_name'  => [ 'type' => 'string', 'description' => 'Option name', 'required' => true ],
            'option_value' => [ 'type' => [ 'string', 'number', 'integer', 'boolean', 'array', 'object', 'null' ], 'description' => 'New value (string, number, integer, boolean, array, object, or null)', 'required' => true ],
        ], [
            'title'           => 'Update Option',
            'readOnlyHint'    => false,
            'destructiveHint' => false,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ], [
            'type' => 'object',
            'properties' => [
                'updated'     => [ 'type' => 'boolean' ],
                'option_name' => [ 'type' => 'string' ],
            ],
        ]),
    ],
    'handlers' => [
        'wp_site_identity_inspect' => static function ( array $a ): array|WP_Error {
            if ( $a || ! current_user_can( Cowboy_MCP_Security::admin_capability() ) ) return new WP_Error( 'forbidden', 'Site identity requires administrator and an empty argument object.' );
            $fields = [];
            foreach ( [ 'blogname', 'blogdescription', 'timezone_string', 'WPLANG' ] as $key ) {
                $v = get_option( $key, '' );
                if ( ! is_scalar( $v ) || strlen( (string) $v ) > 16384 ) return new WP_Error( 'provider_response', 'Unexpected site identity field.' );
                $fields[$key] = (string) $v;
            }
            $safe = Cowboy_MCP_Security::redact_option_value( $fields );
            return [ 'fields' => $safe, 'fingerprint' => $safe === $fields ? hash( 'sha256', (string) wp_json_encode( $fields, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) : null, 'fingerprint_algorithm' => 'sha256-ordered-json-v1', 'site_id' => get_current_blog_id() ];
        },

        'wp_get_option' => static function ( array $a ): array|WP_Error {
            if ( ! current_user_can( Cowboy_MCP_Security::admin_capability() ) ) return new WP_Error( 'forbidden', 'Site administrator required.' );
            $name = $a['option_name'] ?? null;
            $allowed = [ 'blogname', 'blogdescription', 'WPLANG', 'timezone_string', 'gmt_offset', 'date_format', 'time_format', 'start_of_week', 'posts_per_page', 'show_on_front', 'page_on_front', 'page_for_posts', 'blog_public', 'permalink_structure', 'default_category', 'default_comment_status', 'default_ping_status' ];
            if ( ! is_string( $name ) || ! in_array( $name, $allowed, true ) ) return new WP_Error( 'protected_option', 'Option is outside the nonsecret Core read allowlist.' );
            $v = get_option( $name, null );
            if ( $v !== null && ! is_scalar( $v ) ) return new WP_Error( 'provider_response', 'Unexpected non-scalar option value.' );
            if ( is_string( $v ) && strlen( $v ) > 16384 ) return new WP_Error( 'content_limit', 'Option exceeds the read limit.' );
            return [ 'option_name' => $name, 'exists' => $v !== null, 'value' => Cowboy_MCP_Security::redact_option_value( $v ) ];
        },

        'wp_update_option' => function ( array $a ) {
            $opt   = (string) ( $a['option_name'] ?? '' );
            $block = Cowboy_MCP_Security::option_write_block( $opt );
            if ( 'invalid' === $block ) {
                return new WP_Error( 'invalid_option_name', 'Option names must be plain ASCII (letters, digits, punctuation), at most 191 characters.' );
            }
            if ( 'hard' === $block || ( 'soft' === $block && ! Cowboy_MCP_Security::power_mode_enabled() ) ) {
                $hint = 'hard' === $block ? '' : ' An administrator can enable Power mode to allow this.';
                return new WP_Error( 'option_blocked', "Option '{$opt}' is protected and cannot be modified via MCP.{$hint}" );
            }

            update_option( $a['option_name'], $a['option_value'] );
            return [ 'updated' => true, 'option_name' => $a['option_name'] ];
        },
    ],
];
