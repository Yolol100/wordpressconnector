<?php
defined( 'ABSPATH' ) || exit;

// The native getter may populate a theme mod on a read; query the exact Core
// custom_css post without that side effect. Reject ambiguous or mismatched
// active-theme cached identity rather than repairing someone else's theme mod.
function cowboy_mcp_custom_css_state( string $stylesheet ): array|WP_Error|null {
    if ( $stylesheet === '' || strlen( $stylesheet ) > 191 || ! array_key_exists( $stylesheet, wp_get_themes() ) ) {
        return new WP_Error( 'invalid_target', 'Specify an exact installed theme stylesheet.' );
    }
    $slug = sanitize_title( $stylesheet );
    $posts = get_posts( [
        'post_type' => 'custom_css', 'name' => $slug, 'post_status' => array_values( get_post_stati() ),
        'posts_per_page' => 2, 'cache_results' => false, 'update_post_meta_cache' => false,
        'update_post_term_cache' => false, 'suppress_filters' => true,
    ] );
    if ( count( $posts ) > 1 ) return new WP_Error( 'ambiguous_target', 'Multiple native Additional CSS posts match this stylesheet.' );
    $post = $posts[0] ?? null;
    if ( $post !== null && ( ! $post instanceof WP_Post || $post->post_type !== 'custom_css' ||
         $post->post_name !== $slug || $post->post_title !== $stylesheet || $post->post_status !== 'publish' ) ) {
        return new WP_Error( 'invalid_target', 'Native Additional CSS post identity or status does not match this theme.' );
    }
    if ( $stylesheet === get_stylesheet() ) {
        $cached = get_theme_mod( 'custom_css_post_id', false );
        if ( ( (int) $cached > 0 && (int) $cached !== (int) ( $post->ID ?? 0 ) ) ||
             ( (int) $cached === -1 && $post !== null ) ) {
            return new WP_Error( 'ambiguous_target', 'Native Additional CSS theme-mod identity is stale. Resolve in WordPress before editing.' );
        }
    }
    if ( $post === null ) return null;
    $css = $post->post_content;
    $pre = $post->post_content_filtered;
    if ( ! is_string( $css ) || ! is_string( $pre ) || strlen( $css ) > 524288 || strlen( $pre ) > 524288 ||
         preg_match( '//u', $css ) !== 1 || preg_match( '//u', $pre ) !== 1 ||
         str_contains( $css, "\0" ) || str_contains( $pre, "\0" ) ) {
        return new WP_Error( 'content_limit', 'Stored Additional CSS is not complete bounded UTF-8 text.' );
    }
    return [ 'stylesheet' => $stylesheet, 'post_id' => (int) $post->ID, 'css' => $css, 'preprocessed' => $pre ];
}
function cowboy_mcp_custom_css_redact( string $css ): string {
    return Cowboy_MCP_Security::redact_url_query( Cowboy_MCP_Security::scrub_cli_output( $css ) );
}
function cowboy_mcp_custom_css_policy(): ?WP_Error {
    if ( ! current_user_can( Cowboy_MCP_Security::admin_capability() ) || ! current_user_can( 'edit_css' ) ) {
        return new WP_Error( 'insufficient_caps', 'Additional CSS requires the site administrator and edit_css.' );
    }
    return null;
}
function cowboy_mcp_custom_css_validate( $css, int $max = 524288 ): ?WP_Error {
    if ( ! is_string( $css ) || strlen( $css ) > $max || preg_match( '//u', $css ) !== 1 ||
         preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $css ) ||
         stripos( $css, '</style' ) !== false || preg_match( '~<(?:/(?:s(?:t(?:y(?:l)?)?)?)?)?\s*\z~i', $css ) ) {
        return new WP_Error( 'invalid_css', 'CSS must be bounded UTF-8 text without unsafe control characters or a style-closing tag/prefix.' );
    }
    if ( cowboy_mcp_custom_css_redact( $css ) !== $css ) {
        return new WP_Error( 'secret_css', 'CSS contains a known credential-shaped value; use the WordPress administrator UI.' );
    }
    return null;
}
/** Only exact standalone managed comments, never markers inside quoted text. */
function cowboy_mcp_custom_css_patch_text( string $css, string $id, string $op, ?string $fragment ): string|WP_Error {
    $markers = []; $open = null; $len = strlen( $css );
    $prefix_count = substr_count( strtolower( $css ), 'wpconnector:' );
    $found = 0;
    for ( $i = 0; $i < $len; ++$i ) {
        $c = $css[$i];
        if ( $c === '\\' ) { ++$i; continue; }
        if ( $c === '"' || $c === "'" ) {
            $quote = $c; $closed = false;
            for ( ++$i; $i < $len; ++$i ) {
                if ( $css[$i] === '\\' ) { ++$i; continue; }
                if ( $css[$i] === $quote ) { $closed = true; break; }
            }
            if ( ! $closed ) return new WP_Error( 'invalid_css', 'Unclosed CSS string; managed patch refused.' );
            continue;
        }
        if ( $c !== '/' || ( $css[$i + 1] ?? '' ) !== '*' ) continue;
        $end = strpos( $css, '*/', $i + 2 );
        if ( $end === false ) return new WP_Error( 'invalid_css', 'Unclosed CSS comment; managed patch refused.' );
        $comment = substr( $css, $i, $end + 2 - $i );
        if ( stripos( $comment, 'wpconnector:' ) !== false ) {
            if ( ! preg_match( '~\A/\* (/?)(?:wpconnector:)([A-Za-z0-9][A-Za-z0-9._-]{2,63}) \*/\z~D', $comment, $m ) ||
                 ( $i !== 0 && $css[$i - 1] !== "\n" ) ||
                 ! in_array( $css[$end + 2] ?? '', [ '', "\r", "\n" ], true ) ) {
                return new WP_Error( 'invalid_patch_markers', 'Managed CSS marker is malformed or is not on its own line.' );
            }
            ++$found; $marker = $m[2];
            if ( $m[1] === '' ) {
                if ( $open !== null || isset( $markers[$marker] ) ) return new WP_Error( 'invalid_patch_markers', 'Managed CSS blocks overlap or repeat.' );
                $open = [ 'id' => $marker, 'start' => $i ];
            } else {
                if ( $open === null || $open['id'] !== $marker ) return new WP_Error( 'invalid_patch_markers', 'Managed CSS closing marker has no matching start.' );
                $markers[$marker] = [ $open['start'], $end + 2 ]; $open = null;
            }
        }
        $i = $end + 1;
    }
    if ( $open !== null || $prefix_count !== $found ) return new WP_Error( 'invalid_patch_markers', 'Incomplete or non-comment managed CSS markers.' );
    $span = $markers[$id] ?? null;
    if ( $op === 'remove' ) return $span === null ? $css : substr( $css, 0, $span[0] ) . substr( $css, $span[1] );
    $block = '/* wpconnector:' . $id . " */\n" . rtrim( (string) $fragment ) . "\n/* /wpconnector:" . $id . ' */';
    if ( $span !== null ) return substr( $css, 0, $span[0] ) . $block . substr( $css, $span[1] );
    return $css . ( $css === '' ? '' : ( str_ends_with( $css, "\n" ) ? "\n" : "\n\n" ) ) . $block . "\n";
}
function cowboy_mcp_custom_css_lock_name( string $stylesheet ): string {
    global $wpdb;
    return hash( 'sha256', DB_NAME . '|' . $wpdb->posts . '|cowboy-css|' . $stylesheet );
}
function cowboy_mcp_custom_css_lock( string $stylesheet ): string|WP_Error {
    $name = cowboy_mcp_custom_css_lock_name( $stylesheet );
    return '1' === (string) cowboy_mcp_webactueel_file_lock_query( 'SELECT GET_LOCK(%s, %d)', $name, 5 ) ? $name :
        new WP_Error( 'css_lock_unavailable', 'Additional CSS target is busy or its lock is unavailable.' );
}
function cowboy_mcp_custom_css_lock_owned( string $stylesheet, string $lock ): bool {
    return hash_equals( cowboy_mcp_custom_css_lock_name( $stylesheet ), $lock ) && cowboy_mcp_webactueel_file_lock_owned( $lock );
}
function cowboy_mcp_custom_css_plan( array $a, bool $patch ): array|WP_Error {
    if ( $denied = cowboy_mcp_custom_css_policy() ) return $denied;
    $allowed = $patch ? [ 'stylesheet', 'expected_post_id', 'expected_sha256', 'patch_id', 'operation', 'css', 'confirm', 'dry_run' ] :
        [ 'stylesheet', 'expected_post_id', 'expected_sha256', 'css', 'confirm', 'dry_run' ];
    if ( array_diff( array_keys( $a ), $allowed ) || ! is_string( $a['stylesheet'] ?? null ) ||
         ! is_int( $a['expected_post_id'] ?? null ) || $a['expected_post_id'] < 1 ||
         ! is_string( $a['expected_sha256'] ?? null ) || ! preg_match( '/\A[a-f0-9]{64}\z/D', $a['expected_sha256'] ) ||
         ( array_key_exists( 'confirm', $a ) && ! is_bool( $a['confirm'] ) ) ||
         ( array_key_exists( 'dry_run', $a ) && ! is_bool( $a['dry_run'] ) ) ) {
        return new WP_Error( 'invalid_params', 'Exact stylesheet, existing post ID, SHA-256 and typed arguments are required.' );
    }
    if ( empty( Cowboy_MCP_Tools::get_settings()['undo_enabled'] ?? true ) || has_filter( 'update_custom_css_data' ) !== false ) {
        return new WP_Error( 'recovery_unavailable', 'Additional CSS writes require undo enabled and no custom CSS preprocessor filter.' );
    }
    $before = cowboy_mcp_custom_css_state( $a['stylesheet'] );
    if ( is_wp_error( $before ) ) return $before;
    if ( $before === null || $before['preprocessed'] !== '' || $before['post_id'] !== $a['expected_post_id'] ||
         ! hash_equals( hash( 'sha256', $before['css'] ), $a['expected_sha256'] ) ) {
        return new WP_Error( 'stale_css', 'Read the exact existing plain Additional CSS post again. Creation and preprocessed CSS are not supported.' );
    }
    if ( $err = cowboy_mcp_custom_css_validate( $before['css'] ) ) return $err;
    if ( $patch ) {
        $id = $a['patch_id'] ?? null; $op = $a['operation'] ?? null;
        if ( ! is_string( $id ) || ! preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._-]{2,63}\z/D', $id ) ||
             ! in_array( $op, [ 'upsert', 'remove' ], true ) ||
             ( $op === 'remove' && array_key_exists( 'css', $a ) ) ) {
            return new WP_Error( 'invalid_params', 'Provide a valid managed patch ID and upsert/remove operation.' );
        }
        if ( $op === 'upsert' ) {
            if ( $err = cowboy_mcp_custom_css_validate( $a['css'] ?? null, 65536 ) ) return $err;
            if ( trim( $a['css'] ) === '' || stripos( $a['css'], 'wpconnector:' ) !== false ) return new WP_Error( 'invalid_params', 'Patch CSS must be nonempty and cannot contain managed markers.' );
            // A fragment may not add incomplete quotes/comments or manufacture a
            // marker in a string that crosses the block boundary.
            $probe = cowboy_mcp_custom_css_patch_text( $a['css'], $id, 'remove', null );
            if ( is_wp_error( $probe ) ) return $probe;
        }
        $new = cowboy_mcp_custom_css_patch_text( $before['css'], $id, $op, $a['css'] ?? null );
        if ( is_wp_error( $new ) ) return $new;
    } else { $new = $a['css'] ?? null; }
    if ( $err = cowboy_mcp_custom_css_validate( $new ) ) return $err;
    $after = $before; $after['css'] = $new;
    return [ 'before' => $before, 'after' => $after ];
}
function cowboy_mcp_custom_css_check_update( array $a ): array|WP_Error {
    $p = cowboy_mcp_custom_css_plan( $a, false ); return is_wp_error( $p ) ? $p : $a;
}
function cowboy_mcp_custom_css_check_patch( array $a ): array|WP_Error {
    $p = cowboy_mcp_custom_css_plan( $a, true ); return is_wp_error( $p ) ? $p : $a;
}
/** Exact existing post only. Native APIs retain the normal WordPress hooks. */
function cowboy_mcp_custom_css_apply( string $stylesheet, array $before, array $after, string $lock ): bool|WP_Error {
    if ( $denied = cowboy_mcp_custom_css_policy() ) return $denied;
    if ( ! cowboy_mcp_custom_css_lock_owned( $stylesheet, $lock ) || has_filter( 'update_custom_css_data' ) !== false ||
         ($before['stylesheet'] ?? null) !== $stylesheet || ($after['stylesheet'] ?? null) !== $stylesheet ||
         ($before['post_id'] ?? null) !== ($after['post_id'] ?? null) || ($before['preprocessed'] ?? null) !== '' ||
         ($after['preprocessed'] ?? null) !== '' || cowboy_mcp_custom_css_state( $stylesheet ) !== $before ) {
        return new WP_Error( 'stale_css', 'Exact native CSS target, lock or preprocessor policy changed.' );
    }
    if ( $err = cowboy_mcp_custom_css_validate( $after['css'] ?? null ) ) return $err;
    $native = wp_get_custom_css_post( $stylesheet );
    if ( ! $native instanceof WP_Post || (int) $native->ID !== $before['post_id'] || $native->post_type !== 'custom_css' ||
         ! cowboy_mcp_custom_css_lock_owned( $stylesheet, $lock ) ) return new WP_Error( 'stale_css', 'Native WordPress CSS identity changed.' );
    $r = wp_update_custom_css_post( $after['css'], [ 'stylesheet' => $stylesheet, 'preprocessed' => '' ] );
    if ( ! $r instanceof WP_Post || (int) $r->ID !== $before['post_id'] ) return new WP_Error( 'css_write_failed', 'Native CSS save result was not verified.' );
    clean_post_cache( (int) $r->ID );
    if ( ! cowboy_mcp_custom_css_lock_owned( $stylesheet, $lock ) || cowboy_mcp_custom_css_state( $stylesheet ) !== $after ) {
        return new WP_Error( 'css_readback_failed', 'Exact CSS readback did not match the requested state.' );
    }
    return true;
}
function cowboy_mcp_custom_css_mutate( array $a, bool $patch ): array|WP_Error {
    if ( ( $a['confirm'] ?? null ) !== true ) return new WP_Error( 'confirmation_required', 'Explicit confirmation is required for Additional CSS writes.' );
    $p = cowboy_mcp_custom_css_plan( $a, $patch ); if ( is_wp_error( $p ) ) return $p;
    $stylesheet = $a['stylesheet']; $lock = cowboy_mcp_custom_css_lock( $stylesheet );
    if ( is_wp_error( $lock ) ) return $lock;
    $id = null;
    try {
        $p = cowboy_mcp_custom_css_plan( $a, $patch ); if ( is_wp_error( $p ) ) return $p;
        $before = $p['before']; $after = $p['after'];
        $pending = Cowboy_MCP_Rollback::pending_css_id( $stylesheet );
        if ( is_wp_error( $pending ) ) return $pending;
        if ( $pending !== null ) return new WP_Error( 'recovery_pending', 'Resolve CSS recovery #' . $pending . ' before another mutation.' );
        $result = [ 'stylesheet' => $stylesheet, 'post_id' => $after['post_id'], 'changed' => $before !== $after,
                    'bytes' => strlen( $after['css'] ), 'sha256' => hash( 'sha256', $after['css'] ), 'readback_verified' => true ];
        if ( $before === $after ) return $result;
        $id = Cowboy_MCP_Rollback::reserve_css( $patch ? 'wp_custom_css_patch' : 'wp_custom_css_update', $before, $after, $lock );
        if ( is_wp_error( $id ) ) return $id;
        $r = cowboy_mcp_custom_css_apply( $stylesheet, $before, $after, $lock );
        $settled = Cowboy_MCP_Rollback::settle_css( $id, $lock, ! is_wp_error( $r ) );
        if ( $settled !== 'active' ) return new WP_Error( 'css_recovery_required', 'CSS write was not verified. Inspect recovery #' . $id . ' before retrying.' );
        return $result + [ 'change_id' => $id, 'recovery_recorded' => true, 'journal_status' => $settled ];
    } catch ( \Throwable $e ) {
        return new WP_Error( 'css_recovery_required', 'CSS execution failed.' . ( is_int( $id ) ? ' Inspect recovery #' . $id . ' before retrying.' : ' No verified write result.' ) );
    } finally {
        cowboy_mcp_webactueel_release_file_lock( $lock );
    }
}

return [
    'tools' => [
        Cowboy_MCP_Tools::tool( 'wp_get_theme_mod', '[Themes] Read one nonsecret allowlisted active-theme modification. No arbitrary or inactive-theme setting access.', [ 'name' => [ 'type' => 'string', 'required' => true ] ], [ 'readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false ] ),

        Cowboy_MCP_Tools::tool( 'wp_custom_css_inspect', '[Themes] Read stored WordPress Additional CSS for one exact installed stylesheet using Core custom_css APIs. Requires site administrator and edit_css. Does not read or modify theme files. Known secret-shaped values are redacted; only exact complete output includes a SHA-256.', [
            'stylesheet' => [ 'type' => 'string', 'description' => 'Exact installed stylesheet key; defaults to active theme when omitted' ],
        ], [
            'title'           => 'Inspect Additional CSS',
            'readOnlyHint'    => true,
            'destructiveHint' => false,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ] ),
        Cowboy_MCP_Tools::tool( 'wp_custom_css_update', '[Themes] Replace plain Additional CSS of one EXISTING installed theme CSS post. Read with wp_custom_css_inspect first. Requires exact post ID, current SHA-256 and explicit confirmation; uses native WordPress save, exact readback and durable scoped undo. No creation, preprocessors or theme file edits.', [
            'stylesheet' => [ 'type' => 'string', 'required' => true ],
            'expected_post_id' => [ 'type' => 'integer', 'required' => true ],
            'expected_sha256' => [ 'type' => 'string', 'required' => true ],
            'css' => [ 'type' => 'string', 'required' => true ],
        ], [ 'title' => 'Update Additional CSS', 'readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => false, 'openWorldHint' => false ] ),
        Cowboy_MCP_Tools::tool( 'wp_custom_css_patch', '[Themes] Upsert/remove one named managed Additional CSS block in an EXISTING plain theme CSS post. Preserves bytes outside the selected block; fails closed for malformed/overlapping markers. Read first, require exact post ID, SHA-256 and confirmation, durable scoped undo. No CSS post creation or preprocessors.', [
            'stylesheet' => [ 'type' => 'string', 'required' => true ],
            'expected_post_id' => [ 'type' => 'integer', 'required' => true ],
            'expected_sha256' => [ 'type' => 'string', 'required' => true ],
            'patch_id' => [ 'type' => 'string', 'required' => true ],
            'operation' => [ 'type' => 'string', 'enum' => [ 'upsert', 'remove' ], 'required' => true ],
            'css' => [ 'type' => 'string', 'description' => 'Nonempty CSS for upsert only; omit for remove' ],
        ], [ 'title' => 'Patch Additional CSS', 'readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => false, 'openWorldHint' => false ] ),
        Cowboy_MCP_Tools::tool( 'wp_list_themes', '[Themes] List all installed themes with activation status, version, metadata, and available updates.', [], [
            'readOnlyHint'    => true,
            'destructiveHint' => false,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ] ),

        Cowboy_MCP_Tools::tool( 'wp_switch_theme', '[Themes] Switch the active theme.', [
            'stylesheet' => [ 'type' => 'string', 'description' => 'Theme directory name / stylesheet slug (e.g. "twentytwentyfour")', 'required' => true ],
        ], [
            'readOnlyHint'    => false,
            'destructiveHint' => true,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ] ),

        Cowboy_MCP_Tools::tool( 'wp_install_theme', '[Themes] Install a theme from the WordPress.org directory by slug. Optionally pin a version or activate (switch to it) after install. Works without WP-CLI or shell access.', [
            'slug'     => [ 'type' => 'string', 'description' => 'WordPress.org theme slug (e.g. "twentytwentyfour")', 'required' => true ],
            'version'  => [ 'type' => 'string', 'description' => 'Specific version to install (default: latest)' ],
            'activate' => [ 'type' => 'boolean', 'description' => 'Switch to the theme after install (default false)', 'default' => false ],
        ], [
            'readOnlyHint'    => false,
            'destructiveHint' => true,
            'idempotentHint'  => false,
            'openWorldHint'   => true,
        ] ),

        Cowboy_MCP_Tools::tool( 'wp_update_theme', '[Themes] Update an installed theme from WordPress.org — one theme, or all with pending updates (all: true). Takes a file backup and DB checkpoint first, health-checks the site after updating the active theme, and auto-restores the old version if the site breaks. Undoable via wp_undo_change.', [
            'stylesheet' => [ 'type' => 'string', 'description' => 'Theme directory name (e.g. "twentytwentyfour"). Omit when using all: true.' ],
            'all'        => [ 'type' => 'boolean', 'description' => 'Update every theme that has a pending update (default false)', 'default' => false ],
            'version'    => [ 'type' => 'string', 'description' => 'Pin a specific version (downgrades allowed). Only with stylesheet.' ],
        ], [
            'readOnlyHint'    => false,
            'destructiveHint' => true,
            'idempotentHint'  => false,
            'openWorldHint'   => true,
        ] ),

        Cowboy_MCP_Tools::tool( 'wp_delete_theme', '[Themes] Delete an installed theme (not the active theme or its parent). Files are removed; a backup zip is kept so the deletion is undoable via wp_undo_change.', [
            'stylesheet' => [ 'type' => 'string', 'description' => 'Theme directory name / stylesheet slug (e.g. "twentytwentythree")', 'required' => true ],
        ], [
            'readOnlyHint'    => false,
            'destructiveHint' => true,
            'idempotentHint'  => false,
            'openWorldHint'   => false,
        ] ),
    ],

    'handlers' => [
        'wp_get_theme_mod' => static function ( array $a ): array|WP_Error {
            if ( ! current_user_can( 'edit_theme_options' ) ) return new WP_Error( 'forbidden', 'Theme capability required.' );
            $name = $a['name'] ?? null;
            if ( ! is_string( $name ) || ! in_array( $name, [ 'custom_logo', 'background_color', 'header_textcolor', 'nav_menu_locations' ], true ) ) return new WP_Error( 'protected_option', 'Theme modification is outside the nonsecret allowlist.' );
            $mods = get_theme_mods(); $v = is_array( $mods ) ? ( $mods[$name] ?? null ) : null;
            if ( $name === 'nav_menu_locations' && $v !== null ) {
                if ( ! is_array( $v ) || count( $v ) > 1000 ) return new WP_Error( 'provider_response', 'Unexpected menu locations.' );
                foreach ( $v as $slug => $mid ) if ( ! is_string( $slug ) || ! is_numeric( $mid ) ) return new WP_Error( 'provider_response', 'Unexpected menu location value.' );
                $v = array_map( 'intval', $v );
            } elseif ( $v !== null && ( ! is_scalar( $v ) || strlen( (string) $v ) > 1024 ) ) return new WP_Error( 'provider_response', 'Unexpected theme modification value.' );
            return [ 'stylesheet' => get_stylesheet(), 'name' => $name, 'exists' => $v !== null, 'value' => Cowboy_MCP_Security::redact_option_value( $v ) ];
        },


        'wp_custom_css_inspect' => static function ( array $a ): array|WP_Error {
            if ( $denied = cowboy_mcp_custom_css_policy() ) return $denied;
            $stylesheet = array_key_exists( 'stylesheet', $a ) ? $a['stylesheet'] : get_stylesheet();
            if ( ! is_string( $stylesheet ) ) return new WP_Error( 'invalid_target', 'Specify an exact stylesheet.' );
            $state = cowboy_mcp_custom_css_state( $stylesheet );
            if ( is_wp_error( $state ) ) return $state;
            $css = $state['css'] ?? '';
            $safe = cowboy_mcp_custom_css_redact( $css );
            $complete = $safe === $css;
            return [
                'stylesheet' => $stylesheet, 'active' => $stylesheet === get_stylesheet(),
                'post_id' => $state['post_id'] ?? null, 'css' => $safe, 'bytes' => strlen( $css ),
                'sha256' => $complete ? hash( 'sha256', $css ) : null, 'content_complete' => $complete,
                'has_preprocessed_source' => ( $state['preprocessed'] ?? '' ) !== '',
                'verification' => 'stored_native_post_only',
                'note' => 'Stored CSS only; runtime CSS filters and actual browser output are not verified.',
            ];
        },
        'wp_custom_css_update' => static fn( array $a ) => cowboy_mcp_custom_css_mutate( $a, false ),
        'wp_custom_css_patch' => static fn( array $a ) => cowboy_mcp_custom_css_mutate( $a, true ),

        'wp_list_themes' => function ( array $a ): array {
            $all_themes        = wp_get_themes();
            $active_stylesheet = get_stylesheet();
            $updates           = get_site_transient( 'update_themes' );

            $themes = [];
            foreach ( $all_themes as $slug => $theme ) {
                $upd      = $updates->response[ $slug ] ?? null;
                $themes[] = [
                    'stylesheet'       => $slug,
                    'name'             => $theme->get( 'Name' ),
                    'version'          => $theme->get( 'Version' ),
                    'description'      => $theme->get( 'Description' ),
                    'author'           => $theme->get( 'Author' ),
                    'theme_uri'        => $theme->get( 'ThemeURI' ),
                    'parent'           => $theme->parent() ? $theme->parent()->get_stylesheet() : null,
                    'active'           => $slug === $active_stylesheet,
                    'update_available' => $upd !== null,
                    'new_version'      => is_array( $upd ) ? ( $upd['new_version'] ?? null ) : ( $upd->new_version ?? null ),
                ];
            }

            return [
                'themes'            => $themes,
                'total'             => count( $themes ),
                'active'            => $active_stylesheet,
                'updates_available' => count( array_filter( $themes, static fn( $t ) => $t['update_available'] ) ),
            ];
        },

        'wp_switch_theme' => function ( array $a ): array|WP_Error {
            if ( ! current_user_can( 'switch_themes' ) ) {
                return new WP_Error( 'forbidden', 'Current user lacks the switch_themes capability.' );
            }

            $stylesheet = sanitize_text_field( $a['stylesheet'] );

            // Validate the theme is installed (WP_Theme::exists() alone accepts any existing path).
            $theme = Cowboy_MCP_Installer::installed_theme( $stylesheet );
            if ( is_wp_error( $theme ) ) {
                return $theme;
            }

            $previous = get_stylesheet();

            // Already active — no-op.
            if ( $stylesheet === $previous ) {
                return [
                    'switched'            => true,
                    'stylesheet'          => $stylesheet,
                    'name'                => $theme->get( 'Name' ),
                    'previous_stylesheet' => $previous,
                    'already_active'      => true,
                ];
            }

            switch_theme( $stylesheet );

            return [
                'switched'            => true,
                'stylesheet'          => $stylesheet,
                'name'                => $theme->get( 'Name' ),
                'previous_stylesheet' => $previous,
            ];
        },

        'wp_install_theme' => function ( array $a ): array|WP_Error {
            if ( ! current_user_can( 'install_themes' ) ) {
                return new WP_Error( 'forbidden', 'Current user lacks the install_themes capability.' );
            }
            return Cowboy_MCP_Installer::install(
                'theme',
                sanitize_key( $a['slug'] ?? '' ),
                isset( $a['version'] ) ? sanitize_text_field( (string) $a['version'] ) : null,
                ! empty( $a['activate'] )
            );
        },

        'wp_update_theme' => function ( array $a ): array|WP_Error {
            if ( ! current_user_can( 'update_themes' ) ) {
                return new WP_Error( 'forbidden', 'Current user lacks the update_themes capability.' );
            }
            if ( ! empty( $a['all'] ) ) {
                if ( isset( $a['version'] ) ) {
                    return new WP_Error( 'invalid_params', 'version cannot be combined with all: true — pin versions one target at a time.' );
                }
                return Cowboy_MCP_Installer::update_all( 'theme' );
            }
            $stylesheet = sanitize_text_field( $a['stylesheet'] ?? '' );
            if ( $stylesheet === '' ) {
                return new WP_Error( 'invalid_params', 'Provide stylesheet, or all: true to update everything with a pending update.' );
            }
            return Cowboy_MCP_Installer::update_one(
                'theme',
                $stylesheet,
                isset( $a['version'] ) ? sanitize_text_field( (string) $a['version'] ) : null
            );
        },

        'wp_delete_theme' => function ( array $a ): array|WP_Error {
            if ( ! current_user_can( 'delete_themes' ) ) {
                return new WP_Error( 'forbidden', 'Current user lacks the delete_themes capability.' );
            }
            return Cowboy_MCP_Installer::delete( 'theme', sanitize_text_field( $a['stylesheet'] ?? '' ) );
        },

    ],
];
