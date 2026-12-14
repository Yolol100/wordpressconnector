<?php
defined( 'ABSPATH' ) || exit;

/** Only the exact provider releases verified in native QA are writable. */
function cowboy_mcp_provider_write_descriptor( string $profile ): ?array {
    return match ( $profile ) {
        'yoast_features' => [ 'file' => 'wordpress-seo/wp-seo.php', 'version' => '29.0', 'option' => 'wpseo',
            'types' => array_fill_keys( [ 'keyword_analysis_active', 'content_analysis_active', 'inclusive_language_analysis_active',
                'enable_admin_bar_menu', 'enable_cornerstone_content' ], 'bool' ) ],
        // A single group and lock for titles AND organization data: neither
        // operation may race or silently supersede the other's recovery.
        'yoast_titles' => [ 'file' => 'wordpress-seo/wp-seo.php', 'version' => '29.0', 'option' => 'wpseo_titles',
            'types' => [ 'title-page' => 'title', 'metadesc-page' => 'text', 'title-post' => 'title', 'metadesc-post' => 'text',
                'title-tax-category' => 'term_title', 'metadesc-tax-category' => 'text', 'company_name' => 'text', 'org-description' => 'text' ] ],
        'gtranslate' => [ 'file' => 'gtranslate/gtranslate.php', 'version' => '5.0.2', 'option' => 'GTranslate',
            'types' => [ 'default_language' => 'language', 'detect_browser_language' => 'bool' ] ],
        'auto_image_attributes' => [ 'file' => 'auto-image-attributes-from-filename-with-bulk-updater/auto-image-attributes-from-filename-with-bulk-updater.php',
            'slug' => 'auto-image-attributes-from-filename-with-bulk-updater', 'version' => '4.9.1', 'option' => 'iaff_settings',
            'types' => array_fill_keys( [ 'image_title', 'image_caption', 'image_description', 'image_alttext', 'image_title_to_html',
                'hyphens', 'under_score', 'clean_filename', 'bu_image_title', 'bu_image_caption', 'bu_image_description', 'bu_image_alttext',
                'bu_title_location_ml', 'bu_title_location_post', 'bu_alt_text_location_ml', 'bu_alt_text_location_post',
                'bu_caption_location_ml', 'bu_description_location_ml' ], 'bool' ) ],
        'ewww' => [ 'file' => 'ewww-image-optimizer/ewww-image-optimizer.php', 'version' => '8.9.4', 'option' => null,
            'types' => [ 'ewww_image_optimizer_lazy_load' => 'bool', 'ewww_image_optimizer_ll_autoscale' => 'bool',
                'ewww_image_optimizer_ll_abovethefold' => 'count', 'ewww_image_optimizer_add_missing_dims' => 'bool' ] ],
        default => null,
    };
}

function cowboy_mcp_provider_write_active( array $d ): bool {
    require_once ABSPATH . 'wp-admin/includes/plugin.php';
    $plugins = get_plugins();
    if ( isset( $d['slug'] ) ) {
        $matches = [];
        foreach ( $plugins as $file => $entry ) {
            if ( str_starts_with( $file, $d['slug'] . '/' ) && is_plugin_active( $file ) ) $matches[] = $entry;
        }
        return count( $matches ) === 1 && ( $matches[0]['Version'] ?? null ) === $d['version'] && function_exists( 'iaff_get_settings' );
    }
    return is_plugin_active( $d['file'] ) && ( $plugins[$d['file']]['Version'] ?? null ) === $d['version'];
}

function cowboy_mcp_provider_write_stored_valid( string $type, $v ): bool {
    return match ( $type ) {
        'bool' => in_array( $v, [ true, false, 0, 1, '0', '1' ], true ),
        'language' => in_array( $v, [ 'nl', 'en' ], true ),
        'title', 'term_title', 'text' => is_string( $v ) && strlen( $v ) <= 512 && preg_match( '//u', $v ) === 1 &&
            ! preg_match( '/[\x00-\x1f\x7f<>]/', $v ) && sanitize_text_field( $v ) === $v &&
            Cowboy_MCP_Security::scrub_secrets( $v ) === $v &&
            ( $type === 'text' || str_contains( $v, $type === 'title' ? '%%title%%' : '%%term_title%%' ) ),
        'count' => ( is_int( $v ) && $v >= 0 && $v <= 6 ) || ( is_string( $v ) && preg_match( '/\A[0-6]\z/D', $v ) === 1 ),
        default => false,
    };
}

function cowboy_mcp_provider_write_language_ok( array $raw ): bool {
    $source = $raw['default_language'] ?? null;
    if ( ! in_array( $source, [ 'nl', 'en' ], true ) ) return false;
    foreach ( [ 'incl_langs', 'fincl_langs' ] as $key ) {
        if ( ! is_array( $raw[$key] ?? null ) || count( $raw[$key] ) > 80 || ! in_array( $source, $raw[$key], true ) ) return false;
        foreach ( $raw[$key] as $language ) if ( ! is_string( $language ) || strlen( $language ) > 20 ) return false;
    }
    return true;
}

/**
 * Yoast merges defaults and filters get_option(); compare the actual existing
 * row too, without disabling any provider hooks or reading arbitrary options.
 * No raw data leaves this helper except to the internal guarded write path.
 */
function cowboy_mcp_provider_yoast_raw( string $group ): array|WP_Error {
    if ( ! in_array( $group, [ 'wpseo', 'wpseo_titles' ], true ) ) return new WP_Error( 'protected_option', 'Unsupported Yoast group.' );
    global $wpdb;
    $stored = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $group ) );
    if ( ! is_string( $stored ) || strlen( $stored ) > 250000 || $wpdb->last_error !== '' ) return new WP_Error( 'provider_response', 'Existing bounded Yoast option row required.' );
    $raw = maybe_unserialize( $stored );
    if ( ! is_array( $raw ) || count( $raw ) > 300 ) return new WP_Error( 'provider_response', 'Invalid Yoast option group.' );
    ksort( $raw, SORT_STRING );
    return $raw;
}
function cowboy_mcp_provider_yoast_schema( string $group ) {
    if ( ! class_exists( 'WPSEO_Options' ) || ! method_exists( 'WPSEO_Options', 'get_option_instance' ) ||
         ! current_user_can( 'wpseo_manage_options' ) ) return null;
    $schema = WPSEO_Options::get_option_instance( $group );
    return is_object( $schema ) && method_exists( $schema, 'get_defaults' ) && method_exists( $schema, 'is_disabled' ) ? $schema : null;
}

/**
 * Scope to one provider group. Persist only permitted scalar values plus a
 * keyed fingerprint of the rest; never journal credentials or raw options.
 */
function cowboy_mcp_provider_write_state( string $profile ): array|WP_Error {
    $d = cowboy_mcp_provider_write_descriptor( $profile );
    if ( $d === null || ! cowboy_mcp_provider_write_active( $d ) ) {
        return new WP_Error( 'provider_unavailable', 'The exact tested active provider release is required.' );
    }
    $fields = []; $other = [];
    if ( $profile === 'ewww' ) {
        if ( ! function_exists( 'ewww_image_optimizer_get_option' ) || ! function_exists( 'ewww_image_optimizer_set_option' ) ) {
            return new WP_Error( 'provider_unavailable', 'Native EWWW option accessors unavailable.' );
        }
        foreach ( $d['types'] as $key => $type ) {
            $v = get_option( $key, null );
            // A config constant may override the stored value. Never change it.
            if ( defined( strtoupper( $key ) ) || ! is_string( $v ) ||
                 ! cowboy_mcp_provider_write_stored_valid( $type, $v ) ||
                 ewww_image_optimizer_get_option( $key, null ) !== $v ) continue;
            $fields[$key] = $v;
        }
    } else {
        $yoast = str_starts_with( $profile, 'yoast_' );
        $raw = $yoast ? cowboy_mcp_provider_yoast_raw( $d['option'] ) : get_option( $d['option'], null );
        if ( is_wp_error( $raw ) ) return $raw;
        if ( ! is_array( $raw ) || count( $raw ) > 300 ) return new WP_Error( 'provider_response', 'Provider option group is unavailable or outside bounds.' );
        $encoded = wp_json_encode( $raw );
        if ( ! is_string( $encoded ) || strlen( $encoded ) > 250000 ) return new WP_Error( 'provider_response', 'Provider option group exceeds safe bounds.' );
        if ( $profile === 'gtranslate' && ! cowboy_mcp_provider_write_language_ok( $raw ) ) {
            return new WP_Error( 'protected_state', 'GTranslate source must be present in both existing language lists.' );
        }
        $effective = $yoast ? get_option( $d['option'], null ) : ( $profile === 'auto_image_attributes' ? iaff_get_settings() : $raw );
        if ( $yoast ) {
            $schema = cowboy_mcp_provider_yoast_schema( $d['option'] );
            if ( $schema === null || ! is_array( $defaults = $schema->get_defaults() ) ) return new WP_Error( 'provider_unavailable', 'Native Yoast option schema and capability required.' );
        }
        if ( ! is_array( $effective ) ) return new WP_Error( 'provider_response', 'Native provider option accessor unavailable.' );
        foreach ( $d['types'] as $key => $type ) {
            if ( $yoast && ( ! array_key_exists( $key, $defaults ) || $schema->is_disabled( $key ) ||
                ( in_array( $key, [ 'company_name', 'org-description' ], true ) && ( $raw['company_or_person'] ?? null ) !== 'company' ) ) ) continue;
            $v = $raw[$key] ?? null; $e = $effective[$key] ?? null;
            if ( ! cowboy_mcp_provider_write_stored_valid( $type, $v ) ||
                 ! cowboy_mcp_provider_write_stored_valid( $type, $e ) ||
                 ( $type === 'bool' ? (bool) $v !== (bool) $e : $v !== $e ) ) continue;
            $fields[$key] = $v;
        }
        $other = array_diff_key( $raw, $fields );
    }
    return [ 'profile' => $profile, 'version' => $d['version'], 'fields' => $fields,
        'other_hmac' => hash_hmac( 'sha256', serialize( $other ), wp_salt( 'auth' ) ) ];
}

function cowboy_mcp_provider_write_value( string $profile, string $field, $value, array $before ): mixed {
    $d = cowboy_mcp_provider_write_descriptor( $profile );
    $type = $d['types'][$field] ?? null;
    if ( $type === null || ! array_key_exists( $field, $before['fields'] ) ) {
        return new WP_Error( 'protected_option', 'Field must be an existing supported provider setting.' );
    }
    $old = $before['fields'][$field];
    if ( $type === 'bool' && is_bool( $value ) ) {
        return is_string( $old ) ? ( $value ? '1' : '0' ) : ( is_int( $old ) ? (int) $value : $value );
    }
    if ( $type === 'count' && is_int( $value ) && $value >= 0 && $value <= 6 ) return is_string( $old ) ? (string) $value : $value;
    if ( $type === 'language' && in_array( $value, [ 'nl', 'en' ], true ) ) return $value;
    if ( in_array( $type, [ 'title', 'term_title', 'text' ], true ) && cowboy_mcp_provider_write_stored_valid( $type, $value ) ) return $value;
    return new WP_Error( 'invalid_params', 'Use the selected field type: boolean, bounded count, supported language or safe text/template.' );
}

/** Validate the exact transition in both directions, including current provider policy. */
function cowboy_mcp_provider_write_transition( string $profile, array $before, array $after ): bool {
    $d = cowboy_mcp_provider_write_descriptor( $profile );
    if ( $d === null || array_keys( $before ) !== [ 'profile', 'version', 'fields', 'other_hmac' ] ||
         array_keys( $after ) !== array_keys( $before ) || $before['profile'] !== $profile || $after['profile'] !== $profile ||
         $before['version'] !== $d['version'] || $after['version'] !== $d['version'] ||
         ! is_string( $before['other_hmac'] ) || $after['other_hmac'] !== $before['other_hmac'] ||
         ! is_array( $before['fields'] ) || ! is_array( $after['fields'] ) ||
         array_keys( $before['fields'] ) !== array_keys( $after['fields'] ) ) return false;
    $changed = [];
    foreach ( $before['fields'] as $key => $old ) {
        $type = $d['types'][$key] ?? null; $new = $after['fields'][$key];
        if ( $type === null || gettype( $old ) !== gettype( $new ) ||
             ! cowboy_mcp_provider_write_stored_valid( $type, $old ) || ! cowboy_mcp_provider_write_stored_valid( $type, $new ) ) return false;
        if ( $old !== $new ) $changed[] = $key;
    }
    if ( count( $changed ) !== 1 ) return false;
    $key = $changed[0]; $new = $after['fields'][$key];
    if ( str_starts_with( $profile, 'yoast_' ) ) {
        $schema = cowboy_mcp_provider_yoast_schema( $d['option'] );
        if ( $schema === null || ! array_key_exists( $key, $schema->get_defaults() ) || $schema->is_disabled( $key ) ) return false;
    }
    if ( $profile === 'gtranslate' ) {
        $raw = get_option( 'GTranslate', null );
        if ( ! is_array( $raw ) ) return false;
        $raw[$key] = $new;
        if ( ! cowboy_mcp_provider_write_language_ok( $raw ) ) return false;
    }
    if ( $profile === 'ewww' && (bool) $new ) {
        // Do not enable overlapping image optimization with WP Rocket. If
        // LiteSpeed or another provider is detected, its ownership is unknown.
        if ( in_array( $key, [ 'ewww_image_optimizer_lazy_load', 'ewww_image_optimizer_add_missing_dims' ], true ) ) {
            $rocket_key = $key === 'ewww_image_optimizer_lazy_load' ? 'lazyload' : 'image_dimensions';
            if ( function_exists( 'get_rocket_option' ) && (bool) get_rocket_option( $rocket_key, 0 ) ) return false;
            if ( defined( 'LSCWP_V' ) || defined( 'AUTOPTIMIZE_PLUGIN_VERSION' ) || defined( 'WPO_VERSION' ) ) return false;
        }
    }
    return true;
}

function cowboy_mcp_provider_write_apply( string $profile, array $before, array $after ): bool|WP_Error {
    $d = cowboy_mcp_provider_write_descriptor( $profile );
    if ( $d === null || ! cowboy_mcp_provider_write_transition( $profile, $before, $after ) ||
         cowboy_mcp_provider_write_state( $profile ) !== $before ) return new WP_Error( 'stale_text', 'Provider state or policy changed.' );
    foreach ( $before['fields'] as $key => $old ) if ( $old !== $after['fields'][$key] ) break;
    $new = $after['fields'][$key];
    if ( $profile === 'ewww' ) {
        if ( ! ewww_image_optimizer_set_option( $key, $new ) ) return new WP_Error( 'provider_write_failed', 'Native EWWW setting save failed.' );
    } else {
        $yoast = str_starts_with( $profile, 'yoast_' );
        $raw = $yoast ? cowboy_mcp_provider_yoast_raw( $d['option'] ) : get_option( $d['option'], null );
        if ( ! is_array( $raw ) || ( $raw[$key] ?? null ) !== $old ||
             ! hash_equals( $before['other_hmac'], hash_hmac( 'sha256', serialize( array_diff_key( $raw, $before['fields'] ) ), wp_salt( 'auth' ) ) ) ) {
            return new WP_Error( 'stale_text', 'Provider stored option group changed.' );
        }
        foreach ( $before['fields'] as $name => $v ) if ( ( $raw[$name] ?? null ) !== $v ) return new WP_Error( 'stale_text', 'Provider selected fields changed.' );
        $raw[$key] = $new;
        if ( $yoast ) {
            // Yoast's native sanitizer can normalize unrelated option keys.
            // Abort BEFORE the database update if it does so. Compare the
            // complete raw group without exposing it; never bypass sanitation.
            $group = $d['option'];
            $expected = $raw; ksort( $expected, SORT_STRING );
            $guard = static function ( $candidate, $option, $previous ) use ( $group, $expected ) {
                if ( $option !== $group ) return $candidate;
                if ( ! is_array( $candidate ) ) return $previous;
                $check = $candidate; ksort( $check, SORT_STRING );
                return $check === $expected ? $candidate : $previous;
            };
            add_filter( 'pre_update_option', $guard, PHP_INT_MAX, 3 );
            try { $saved = update_option( $group, $raw ); }
            finally { remove_filter( 'pre_update_option', $guard, PHP_INT_MAX ); }
            if ( ! $saved ) return new WP_Error( 'provider_write_failed', 'Yoast declined the exact save or would normalize unrelated fields.' );
        } elseif ( ! update_option( $d['option'], $raw ) ) return new WP_Error( 'provider_write_failed', 'Native provider option save failed.' );
    }
    return true;
}
