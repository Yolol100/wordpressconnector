<?php
defined( 'ABSPATH' ) || exit;
require_once __DIR__ . '/guarded-text.php';

return [
    'tools' => [
        Cowboy_MCP_Tools::tool( 'wp_provider_setting_update', '[Settings] Change ONE existing allowlisted Yoast, GTranslate, Auto Image Attributes or EWWW setting on the exact tested provider release. Preview first, then exact fingerprint and confirm: true. No secrets, no arbitrary options, no multisite, no Asset CleanUp writes. Exact stored/native accessor readback and scoped recovery; frontend effect not verified.', [
            'profile' => [ 'type' => 'string', 'enum' => [ 'yoast_features', 'yoast_titles', 'gtranslate', 'auto_image_attributes', 'ewww' ], 'required' => true ],
            'field' => [ 'type' => 'string', 'required' => true ],
            'value' => [ 'type' => [ 'boolean', 'integer', 'string' ], 'required' => true, 'description' => 'Native option key; strict boolean, bounded count, supported language, or safe Yoast text/template' ],
            'expected_fingerprint' => [ 'type' => 'string', 'description' => 'Exact before_fingerprint from dry-run preview' ],
        ], [ 'readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true, 'openWorldHint' => false ] ),
        Cowboy_MCP_Tools::tool( 'wp_site_identity_update', '[Settings] Change only the existing single-site title or tagline. Preview first, then send its exact fingerprint and confirm: true. Native save, persistent recovery and readback. Does not change timezone, locale, URLs or other settings.', [
            'field' => [ 'type' => 'string', 'enum' => [ 'blogname', 'blogdescription' ], 'required' => true ],
            'value' => [ 'type' => 'string', 'required' => true ],
            'expected_fingerprint' => [ 'type' => 'string', 'description' => 'Exact before_fingerprint from preview or identity inspection' ],
        ], [ 'readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true, 'openWorldHint' => false ] ),
        Cowboy_MCP_Tools::tool( 'wp_provider_settings_inspect', '[Settings] Read a fixed nonsecret settings profile for an active supported provider: Yoast features/templates/site representation, GTranslate, Image Attributes, EWWW or Asset CleanUp. No arbitrary keys, credentials, settings writes or multisite network settings. Stored projections are not effective runtime proof.', [
            'profile' => [ 'type' => 'string', 'enum' => [ 'yoast_features', 'yoast_templates', 'yoast_site_representation', 'gtranslate', 'auto_image_attributes', 'ewww', 'asset_cleanup' ], 'required' => true ],
        ], [ 'readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false ] ),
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
        'wp_provider_setting_update' => static function ( array $a ): array|WP_Error {
            return cowboy_mcp_guarded_text_mutate( 'wp_provider_setting_update', $a );
        },
        'wp_site_identity_update' => static function ( array $a ): array|WP_Error {
            return cowboy_mcp_guarded_text_mutate( 'wp_site_identity_update', $a );
        },
        'wp_provider_settings_inspect' => static function ( array $a ): array|WP_Error {
            if ( is_multisite() || ! current_user_can( Cowboy_MCP_Security::admin_capability() ) ) return new WP_Error( 'forbidden', 'Provider settings inspection requires a single-site administrator.' );
            $profile = $a['profile'] ?? null;
            $profiles = [
                'yoast_features' => [ 'wordpress-seo', '~\A29\.[0-9]+(?:\.[0-9]+)?\z~D' ],
                'yoast_templates' => [ 'wordpress-seo', '~\A29\.[0-9]+(?:\.[0-9]+)?\z~D' ],
                'yoast_site_representation' => [ 'wordpress-seo', '~\A29\.[0-9]+(?:\.[0-9]+)?\z~D' ],
                'gtranslate' => [ 'gtranslate', '~\A5\.0\.[0-9]+\z~D' ],
                'auto_image_attributes' => [ 'auto-image-attributes-from-filename-with-bulk-updater', '~\A4\.9(?:\.[0-9]+)?\z~D' ],
                'ewww' => [ 'ewww-image-optimizer', '~\A8\.9\.[0-9]+\z~D' ],
                'asset_cleanup' => [ 'wp-asset-clean-up', '~\A1\.4\.[0-9]+\.[0-9]+\z~D' ],
            ];
            if ( array_diff( array_keys( $a ), [ 'profile' ] ) || ! is_string( $profile ) || ! isset( $profiles[$profile] ) ) return new WP_Error( 'invalid_params', 'Choose one fixed provider profile.' );
            [ $slug, $version_pattern ] = $profiles[$profile];
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
            $active = [];
            foreach ( get_plugins() as $file => $entry ) {
                if ( str_starts_with( $file, $slug . '/' ) && is_plugin_active( $file ) ) $active[] = $entry;
            }
            if ( count( $active ) !== 1 || ! is_string( $active[0]['Version'] ?? null ) || ! preg_match( $version_pattern, $active[0]['Version'] ) ) return new WP_Error( 'provider_unavailable', 'An exact active supported provider version is required.' );
            $version = $active[0]['Version']; $fields = []; $source = 'stored_option_only';
            $safe = static function ( $v ) {
                if ( $v === null || is_bool( $v ) || is_int( $v ) || is_float( $v ) ) return $v;
                if ( is_string( $v ) && strlen( $v ) <= 4096 ) return Cowboy_MCP_Security::redact_url_query( Cowboy_MCP_Security::scrub_secrets( $v ) );
                if ( is_array( $v ) && count( $v ) <= 80 ) {
                    $out = [];
                    foreach ( $v as $x ) {
                        if ( ! is_string( $x ) || strlen( $x ) > 100 ) return '[unsupported_value_withheld]';
                        $out[] = Cowboy_MCP_Security::scrub_secrets( $x );
                    }
                    return $out;
                }
                return '[unsupported_value_withheld]';
            };
            if ( str_starts_with( $profile, 'yoast_' ) ) {
                if ( ! class_exists( 'WPSEO_Options' ) ) return new WP_Error( 'provider_unavailable', 'Native Yoast options provider is unavailable.' );
                $titles = get_option( 'wpseo_titles', null );
                if ( ! is_array( $titles ) ) return new WP_Error( 'provider_response', 'Yoast titles options unavailable.' );
                if ( $profile === 'yoast_features' ) {
                    $options = get_option( 'wpseo', null );
                    if ( ! is_array( $options ) ) return new WP_Error( 'provider_response', 'Yoast feature options unavailable.' );
                    $groups = [ 'wpseo' => $options, 'wpseo_titles' => $titles ];
                    $map = [
                    'seo_analysis_enabled' => ['wpseo', 'keyword_analysis_active'],
                    'readability_analysis_enabled' => ['wpseo', 'content_analysis_active'],
                    'inclusive_language_enabled' => ['wpseo', 'inclusive_language_analysis_active'],
                    'cornerstone_content_enabled' => ['wpseo', 'enable_cornerstone_content'],
                    'xml_sitemaps_enabled' => ['wpseo', 'enable_xml_sitemap'],
                    'text_link_counter_enabled' => ['wpseo', 'enable_text_link_counter'],
                    'indexnow_enabled' => ['wpseo', 'enable_index_now'],
                    'headless_rest_enabled' => ['wpseo', 'enable_headless_rest_endpoints'],
                    'admin_bar_enabled' => ['wpseo', 'enable_admin_bar_menu'],
                    'slack_sharing_enabled' => ['wpseo', 'enable_enhanced_slack_sharing'],
                    'semrush_integration_enabled' => ['wpseo', 'semrush_integration_active'],
                    'wincher_integration_enabled' => ['wpseo', 'wincher_integration_active'],
                    'schema_enabled' => ['wpseo', 'enable_schema'],
                    'schema_aggregation_enabled' => ['wpseo', 'enable_schema_aggregation_endpoint'],
                    'task_list_enabled' => ['wpseo', 'enable_task_list'],
                    'llms_txt_enabled' => ['wpseo', 'enable_llms_txt'],
                    'breadcrumbs_enabled' => ['wpseo_titles', 'breadcrumbs-enable'],
                    'breadcrumbs_bold_last' => ['wpseo_titles', 'breadcrumbs-boldlast'],
                    'breadcrumbs_show_blog_page' => ['wpseo_titles', 'breadcrumbs-display-blog-page'],
                    'author_archive_disabled' => ['wpseo_titles', 'disable-author'],
                    'date_archive_disabled' => ['wpseo_titles', 'disable-date'],
                    'post_format_archive_disabled' => ['wpseo_titles', 'disable-post_format'],
                    'attachment_pages_disabled' => ['wpseo_titles', 'disable-attachment'],
                    'author_archive_noindex' => ['wpseo_titles', 'noindex-author-wpseo'],
                    'date_archive_noindex' => ['wpseo_titles', 'noindex-archive-wpseo'],
                    'category_noindex' => ['wpseo_titles', 'noindex-tax-category'],
                    'tag_noindex' => ['wpseo_titles', 'noindex-tax-post_tag'],
                    'post_noindex' => ['wpseo_titles', 'noindex-post'],
                    'page_noindex' => ['wpseo_titles', 'noindex-page'],
                ];
                    foreach ( $map as $name => [ $group, $key ] ) {
                        $v = $groups[$group][$key] ?? null;
                        $fields[$name] = in_array( $v, [ true, 1, '1' ], true ) ? true : ( in_array( $v, [ false, 0, '0' ], true ) ? false : null );
                    }
                } elseif ( $profile === 'yoast_templates' ) {
                    $map = [
                    'home_title' => 'title-home-wpseo',
                    'home_description' => 'metadesc-home-wpseo',
                    'page_title' => 'title-page',
                    'page_description' => 'metadesc-page',
                    'post_title' => 'title-post',
                    'post_description' => 'metadesc-post',
                    'product_title' => 'title-product',
                    'product_description' => 'metadesc-product',
                    'category_title' => 'title-tax-category',
                    'category_description' => 'metadesc-tax-category',
                    'tag_title' => 'title-tax-post_tag',
                    'tag_description' => 'metadesc-tax-post_tag',
                    'author_title' => 'title-author-wpseo',
                    'author_description' => 'metadesc-author-wpseo',
                    'date_archive_title' => 'title-archive-wpseo',
                    'date_archive_description' => 'metadesc-archive-wpseo',
                    'search_results_title' => 'title-search-wpseo',
                    'not_found_title' => 'title-404-wpseo',
                    'home_social_title' => 'open_graph_frontpage_title',
                    'home_social_description' => 'open_graph_frontpage_desc',
                    'post_social_title' => 'social-title-post',
                    'post_social_description' => 'social-description-post',
                    'page_social_title' => 'social-title-page',
                    'page_social_description' => 'social-description-page',
                    'product_social_title' => 'social-title-product',
                    'product_social_description' => 'social-description-product',
                    'category_social_title' => 'social-title-tax-category',
                    'category_social_description' => 'social-description-tax-category',
                    'tag_social_title' => 'social-title-tax-post_tag',
                    'tag_social_description' => 'social-description-tax-post_tag',
                    'author_social_title' => 'social-title-author-wpseo',
                    'author_social_description' => 'social-description-author-wpseo',
                    'date_archive_social_title' => 'social-title-archive-wpseo',
                    'date_archive_social_description' => 'social-description-archive-wpseo',
                    'breadcrumb_home_label' => 'breadcrumbs-home',
                    'breadcrumb_separator' => 'breadcrumbs-sep',
                    'breadcrumb_prefix' => 'breadcrumbs-prefix',
                    'breadcrumb_archive_prefix' => 'breadcrumbs-archiveprefix',
                    'breadcrumb_search_prefix' => 'breadcrumbs-searchprefix',
                    'breadcrumb_404_label' => 'breadcrumbs-404crumb',
                    'product_category_title' => 'title-tax-product_cat',
                    'product_category_description' => 'metadesc-tax-product_cat',
                ];
                    foreach ( $map as $name => $key ) {
                        $v = $titles[$key] ?? null;
                        $fields[$name] = is_string( $v ) || $v === null ? $safe( $v ) : '[unsupported_value_withheld]';
                    }
                } else {
                    foreach ( [ 'company_or_person', 'company_name', 'company_logo', 'company_logo_id', 'org-description' ] as $key ) {
                        $fields[$key === 'org-description' ? 'org_description' : $key] = $safe( $titles[$key] ?? null );
                    }
                }
            } elseif ( $profile === 'gtranslate' ) {
                $raw = get_option( 'GTranslate', null );
                if ( ! is_array( $raw ) || count( $raw ) > 150 ) return new WP_Error( 'provider_response', 'GTranslate stored settings are unavailable.' );
                foreach ( [ 'default_language', 'incl_langs', 'fincl_langs', 'detect_browser_language', 'widget_look', 'flag_style', 'show_in_menu', 'float_switcher_open_direction' ] as $key ) $fields[$key] = $safe( $raw[$key] ?? null );
            } elseif ( $profile === 'auto_image_attributes' ) {
                if ( ! function_exists( 'iaff_get_settings' ) ) return new WP_Error( 'provider_unavailable', 'Native image attributes accessor unavailable.' );
                $raw = iaff_get_settings(); $source = 'native_provider_accessor';
                if ( ! is_array( $raw ) ) return new WP_Error( 'provider_response', 'Image attributes options unavailable.' );
                foreach ( ['image_title', 'image_caption', 'image_description', 'image_alttext', 'image_title_to_html', 'hyphens', 'under_score', 'clean_filename', 'bu_image_title', 'bu_image_caption', 'bu_image_description', 'bu_image_alttext', 'bu_title_location_ml', 'bu_title_location_post', 'bu_alt_text_location_ml', 'bu_alt_text_location_post', 'bu_caption_location_ml', 'bu_description_location_ml'] as $key ) {
                    $v = $raw[$key] ?? null;
                    $fields[$key] = in_array( $v, [ true, 1, '1', 'yes', 'on', 'true' ], true ) ? true : ( in_array( $v, [ false, 0, '0', 'no', 'off', 'false' ], true ) ? false : null );
                }
            } elseif ( $profile === 'ewww' ) {
                if ( ! function_exists( 'ewww_image_optimizer_get_option' ) ) return new WP_Error( 'provider_unavailable', 'Native EWWW accessor unavailable.' );
                $source = 'native_provider_accessor';
                foreach ( ['ewww_image_optimizer_lazy_load', 'ewww_image_optimizer_ll_autoscale', 'ewww_image_optimizer_ll_abovethefold', 'ewww_image_optimizer_add_missing_dims', 'ewww_image_optimizer_maxmediawidth', 'ewww_image_optimizer_maxmediaheight', 'ewww_image_optimizer_metadata_remove', 'ewww_image_optimizer_webp', 'ewww_image_optimizer_backup_files', 'ewww_image_optimizer_webp_conversion_method'] as $key ) $fields[$key] = $safe( ewww_image_optimizer_get_option( $key, null ) );
            } else {
                $raw = get_option( 'wpassetcleanup_settings', null );
                if ( is_string( $raw ) && strlen( $raw ) <= 250000 ) $raw = json_decode( $raw, true );
                if ( ! is_array( $raw ) || count( $raw ) > 250 ) return new WP_Error( 'provider_response', 'Asset CleanUp stored settings unavailable.' );
                foreach ( ['minify_loaded_css', 'minify_loaded_js', 'combine_loaded_css', 'combine_loaded_js', 'inline_css_files', 'critical_css_status'] as $key ) $fields[$key] = $safe( $raw[$key] ?? null );
            }
            return [ 'profile' => $profile, 'provider' => $slug, 'version' => $version, 'settings_source' => $source, 'fields' => $fields, 'field_count' => count( $fields ), 'runtime_effect_verified' => false, 'write_supported' => false ];
        },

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
