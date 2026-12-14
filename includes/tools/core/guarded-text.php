<?php
defined( 'ABSPATH' ) || exit;
require_once __DIR__ . '/guarded-provider.php';

/**
 * Native, exact, narrow text mutations. The recovery journal only contains
 * these selected fields, never a generic option, full post, or provider secret.
 */
function cowboy_mcp_guarded_text_fields(): array|WP_Error {
    $fields = [];
    foreach ( [ 'blogname', 'blogdescription', 'timezone_string', 'WPLANG' ] as $key ) {
        $v = get_option( $key, '' );
        if ( ! is_string( $v ) || strlen( $v ) > 16384 || preg_match( '//u', $v ) !== 1 ) {
            return new WP_Error( 'provider_response', 'Site identity field is not bounded UTF-8 text.' );
        }
        $fields[$key] = $v;
    }
    return $fields;
}

function cowboy_mcp_guarded_text_policy( string $target ): ?WP_Error {
    if ( is_multisite() || ! current_user_can( Cowboy_MCP_Security::admin_capability() ) ) {
        return new WP_Error( 'forbidden', 'Guarded text writes require a single-site administrator.' );
    }
    if ( $target === 'identity' ) return null;
    if ( str_starts_with( $target, 'provider:' ) && cowboy_mcp_provider_write_descriptor( substr( $target, 9 ) ) !== null ) return null;
    if ( ! preg_match( '/\Apage:([1-9][0-9]{0,17})\z/D', $target, $m ) ||
         (string) (int) $m[1] !== $m[1] || ! current_user_can( 'edit_post', (int) $m[1] ) ) {
        return new WP_Error( 'forbidden', 'Exact editable page required.' );
    }
    return null;
}

function cowboy_mcp_guarded_text_safe_page( $text ): bool {
    return is_string( $text ) && strlen( $text ) <= 1048576 && preg_match( '//u', $text ) === 1 &&
        ! str_contains( $text, "\0" ) && Cowboy_MCP_Security::scrub_secrets( $text ) === $text &&
        wp_kses_post( $text ) === $text && Cowboy_MCP_Security::script_capable_count( $text ) === 0 &&
        ( ! has_blocks( $text ) || Cowboy_MCP_Security::blocks_attrs_risk( parse_blocks( $text ) ) === 0 );
}

function cowboy_mcp_guarded_text_state( string $target ): array|WP_Error {
    if ( $denied = cowboy_mcp_guarded_text_policy( $target ) ) return $denied;
    if ( str_starts_with( $target, 'provider:' ) ) return cowboy_mcp_provider_write_state( substr( $target, 9 ) );
    if ( $target === 'identity' ) {
        $fields = cowboy_mcp_guarded_text_fields();
        if ( is_wp_error( $fields ) ) return $fields;
        if ( Cowboy_MCP_Security::redact_option_value( $fields ) !== $fields ||
             ! is_string( get_option( 'blogname', null ) ) || ! is_string( get_option( 'blogdescription', null ) ) ) {
            return new WP_Error( 'protected_state', 'Exact existing nonsecret identity settings are required.' );
        }
        return [ 'fields' => $fields ];
    }
    $id = (int) substr( $target, 5 );
    clean_post_cache( $id );
    $p = get_post( $id );
    if ( ! $p instanceof WP_Post || (int) $p->ID !== $id || $p->post_type !== 'page' ||
         ! in_array( $p->post_status, [ 'publish', 'draft' ], true ) || $p->post_password !== '' ||
         get_post_meta( $id, '_elementor_edit_mode', true ) === 'builder' ||
         get_post_meta( $id, '_elementor_data', true ) !== '' ) {
        return new WP_Error( 'unsupported_target', 'Only an existing ordinary, non-password-protected published or draft page is supported.' );
    }
    if ( ! cowboy_mcp_guarded_text_safe_page( $p->post_content ) ) {
        return new WP_Error( 'protected_state', 'Page contains unsupported markup, secret-shaped text or exceeds the recovery limit.' );
    }
    return [ 'post_id' => $id, 'status' => $p->post_status, 'text' => $p->post_content ];
}

function cowboy_mcp_guarded_text_fingerprint( string $target, array $state ): string {
    return $target === 'identity'
        ? hash( 'sha256', (string) wp_json_encode( $state['fields'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) )
        : Cowboy_MCP_Rollback::state_hash( $state );
}

function cowboy_mcp_guarded_text_identity_value( string $field, $value ): bool {
    if ( ! in_array( $field, [ 'blogname', 'blogdescription' ], true ) || ! is_string( $value ) ||
         strlen( $value ) > ( $field === 'blogname' ? 100 : 240 ) ||
         ( $field === 'blogname' && trim( $value ) === '' ) ||
         preg_match( '//u', $value ) !== 1 || preg_match( '/[\x00-\x1F\x7F<>]/', $value ) ||
         sanitize_text_field( $value ) !== $value || sanitize_option( $field, $value ) !== $value ||
         Cowboy_MCP_Security::scrub_secrets( $value ) !== $value ) return false;
    return true;
}

/** Validate both directions before writing; a corrupt journal cannot widen the target. */
function cowboy_mcp_guarded_text_transition( string $target, array $before, array $after ): bool {
    if ( str_starts_with( $target, 'provider:' ) ) return cowboy_mcp_provider_write_transition( substr( $target, 9 ), $before, $after );
    if ( $target === 'identity' ) {
        if ( array_keys( $before ) !== [ 'fields' ] || array_keys( $after ) !== [ 'fields' ] ||
             ! is_array( $before['fields'] ) || ! is_array( $after['fields'] ) ||
             array_keys( $before['fields'] ) !== [ 'blogname', 'blogdescription', 'timezone_string', 'WPLANG' ] ||
             array_keys( $after['fields'] ) !== array_keys( $before['fields'] ) ) return false;
        $changed = [];
        foreach ( $before['fields'] as $key => $value ) {
            if ( ! is_string( $value ) || ! is_string( $after['fields'][$key] ) ) return false;
            if ( $value !== $after['fields'][$key] ) $changed[] = $key;
        }
        return count( $changed ) === 1 &&
            cowboy_mcp_guarded_text_identity_value( $changed[0], $before['fields'][$changed[0]] ) &&
            cowboy_mcp_guarded_text_identity_value( $changed[0], $after['fields'][$changed[0]] );
    }
    if ( ! preg_match( '/\Apage:([1-9][0-9]{0,17})\z/D', $target, $m ) ) return false;
    return array_keys( $before ) === [ 'post_id', 'status', 'text' ] &&
        array_keys( $after ) === array_keys( $before ) &&
        $before['post_id'] === (int) $m[1] && $after['post_id'] === $before['post_id'] &&
        in_array( $before['status'], [ 'publish', 'draft' ], true ) && $after['status'] === $before['status'] &&
        $before['text'] !== $after['text'] && cowboy_mcp_guarded_text_safe_page( $before['text'] ) &&
        cowboy_mcp_guarded_text_safe_page( $after['text'] );
}

function cowboy_mcp_guarded_text_lock_name( string $target ): string {
    global $wpdb;
    return hash( 'sha256', DB_NAME . '|' . $wpdb->posts . '|cowboy-guarded-text|' . $target );
}
function cowboy_mcp_guarded_text_lock( string $target ): string|WP_Error {
    $name = cowboy_mcp_guarded_text_lock_name( $target );
    return '1' === (string) cowboy_mcp_webactueel_file_lock_query( 'SELECT GET_LOCK(%s, %d)', $name, 5 ) ? $name :
        new WP_Error( 'text_lock_unavailable', 'Guarded text target is busy or its lock is unavailable.' );
}
function cowboy_mcp_guarded_text_lock_owned( string $target, string $lock ): bool {
    return hash_equals( cowboy_mcp_guarded_text_lock_name( $target ), $lock ) && cowboy_mcp_webactueel_file_lock_owned( $lock );
}

/** Read-only planning, also used before the generic dispatcher dry-run intercept. */
function cowboy_mcp_guarded_text_plan( string $tool, array $a ): array|WP_Error {
    $identity = $tool === 'wp_site_identity_update';
    $provider = $tool === 'wp_provider_setting_update';
    if ( ! $identity && ! $provider && $tool !== 'wp_post_literal_replace' ) return new WP_Error( 'invalid_params', 'Unsupported guarded text tool.' );
    $allowed = $identity ? [ 'field', 'value', 'expected_fingerprint', 'confirm', 'dry_run' ] :
        ( $provider ? [ 'profile', 'field', 'value', 'expected_fingerprint', 'confirm', 'dry_run' ] :
        [ 'post_id', 'find', 'replace', 'expected_matches', 'expected_fingerprint', 'confirm', 'dry_run' ] );
    if ( array_diff( array_keys( $a ), $allowed ) ||
         ( array_key_exists( 'confirm', $a ) && ! is_bool( $a['confirm'] ) ) ||
         ( array_key_exists( 'dry_run', $a ) && ! is_bool( $a['dry_run'] ) ) ||
         ( array_key_exists( 'expected_fingerprint', $a ) &&
           ( ! is_string( $a['expected_fingerprint'] ) || ! preg_match( '/\A[a-f0-9]{64}\z/D', $a['expected_fingerprint'] ) ) ) ) {
        return new WP_Error( 'invalid_params', 'Invalid guarded text parameters.' );
    }
    if ( empty( Cowboy_MCP_Tools::get_settings()['undo_enabled'] ?? true ) ) {
        return new WP_Error( 'recovery_unavailable', 'Guarded text writes require the existing undo journal.' );
    }
    if ( $identity ) {
        $field = $a['field'] ?? null;
        if ( ! is_string( $field ) || ! cowboy_mcp_guarded_text_identity_value( $field, $a['value'] ?? null ) ) {
            return new WP_Error( 'invalid_params', 'Only a valid plain-text blogname or blogdescription may be changed.' );
        }
        $target = 'identity';
    } elseif ( $provider ) {
        $profile = $a['profile'] ?? null; $field = $a['field'] ?? null;
        if ( ! is_string( $profile ) || cowboy_mcp_provider_write_descriptor( $profile ) === null ||
             ! is_string( $field ) || ! array_key_exists( 'value', $a ) ) return new WP_Error( 'invalid_params', 'Exact writable provider profile and field required.' );
        $target = 'provider:' . $profile;
    } else {
        $id = $a['post_id'] ?? null;
        if ( ! is_int( $id ) || $id < 1 || ! is_string( $a['find'] ?? null ) || ! is_string( $a['replace'] ?? null ) ||
             ! preg_match( '/\A[A-Za-z0-9][A-Za-z0-9 &.,_-]{2,79}\z/D', $a['find'] ) ||
             ! preg_match( '/\A[A-Za-z0-9][A-Za-z0-9 &.,_-]{2,79}\z/D', $a['replace'] ) ||
             $a['find'] === $a['replace'] ||
             ( array_key_exists( 'expected_matches', $a ) &&
               ( ! is_int( $a['expected_matches'] ) || $a['expected_matches'] < 1 || $a['expected_matches'] > 25 ) ) ) {
            return new WP_Error( 'invalid_params', 'Exact positive page ID, distinct bounded plain-text phrases and a valid match count are required.' );
        }
        $target = 'page:' . $id;
    }
    $before = cowboy_mcp_guarded_text_state( $target );
    if ( is_wp_error( $before ) ) return $before;
    $fingerprint = cowboy_mcp_guarded_text_fingerprint( $target, $before );
    if ( array_key_exists( 'expected_fingerprint', $a ) && ! hash_equals( $fingerprint, $a['expected_fingerprint'] ) ) {
        return new WP_Error( 'stale_text', 'Exact state changed. Generate a new preview.' );
    }
    $after = $before;
    $public = [ 'target' => $target, 'before_fingerprint' => $fingerprint ];
    if ( $identity ) {
        $after['fields'][$field] = $a['value'];
        if ( ! cowboy_mcp_guarded_text_identity_value( $field, $before['fields'][$field] ) ) {
            return new WP_Error( 'recovery_unavailable', 'Existing identity value cannot be restored exactly under the native text policy.' );
        }
        $public['field'] = $field;
    } elseif ( $provider ) {
        $v = cowboy_mcp_provider_write_value( $profile, $field, $a['value'], $before );
        if ( is_wp_error( $v ) ) return $v;
        $after['fields'][$field] = $v;
        $public += [ 'profile' => $profile, 'field' => $field, 'version' => $before['version'], 'runtime_effect_verified' => false ];
    } else {
        $count = substr_count( $before['text'], $a['find'] );
        if ( $count < 1 || $count > 25 || ( array_key_exists( 'expected_matches', $a ) && $count !== $a['expected_matches'] ) ) {
            return new WP_Error( 'match_count_changed', 'Literal match count differs or is outside 1-25.' );
        }
        $after['text'] = str_replace( $a['find'], $a['replace'], $before['text'] );
        $public += [ 'post_id' => $id, 'match_count' => $count, 'before_content_sha256' => hash( 'sha256', $before['text'] ),
            'after_content_sha256' => hash( 'sha256', $after['text'] ) ];
    }
    if ( $before !== $after && ! cowboy_mcp_guarded_text_transition( $target, $before, $after ) ) {
        return new WP_Error( 'protected_state', 'Requested text would violate exact native restore or markup policy.' );
    }
    $public += [ 'after_fingerprint' => cowboy_mcp_guarded_text_fingerprint( $target, $after ), 'changed' => $before !== $after ];
    return [ 'target' => $target, 'before' => $before, 'after' => $after, 'public' => $public ];
}

function cowboy_mcp_guarded_text_check_identity( array $a ): array|WP_Error {
    $p = cowboy_mcp_guarded_text_plan( 'wp_site_identity_update', $a );
    return is_wp_error( $p ) ? $p : $a;
}
function cowboy_mcp_guarded_text_check_page( array $a ): array|WP_Error {
    $p = cowboy_mcp_guarded_text_plan( 'wp_post_literal_replace', $a );
    return is_wp_error( $p ) ? $p : $a;
}
function cowboy_mcp_guarded_text_check_provider( array $a ): array|WP_Error {
    $p = cowboy_mcp_guarded_text_plan( 'wp_provider_setting_update', $a );
    return is_wp_error( $p ) ? $p : $a;
}

/** Exact native API and readback; no SQL replacement or unrelated field restore. */
function cowboy_mcp_guarded_text_apply( string $target, array $before, array $after, string $lock ): bool|WP_Error {
    if ( ! cowboy_mcp_guarded_text_lock_owned( $target, $lock ) ||
         ! cowboy_mcp_guarded_text_transition( $target, $before, $after ) ||
         cowboy_mcp_guarded_text_state( $target ) !== $before ) {
        return new WP_Error( 'stale_text', 'Exact text target, policy or lock changed.' );
    }
    if ( str_starts_with( $target, 'provider:' ) ) {
        $saved = cowboy_mcp_provider_write_apply( substr( $target, 9 ), $before, $after );
        if ( is_wp_error( $saved ) ) return $saved;
    } elseif ( $target === 'identity' ) {
        foreach ( [ 'blogname', 'blogdescription' ] as $key ) {
            if ( $before['fields'][$key] !== $after['fields'][$key] ) {
                if ( ! update_option( $key, $after['fields'][$key] ) ) return new WP_Error( 'text_write_failed', 'Native option save was not verified.' );
                break;
            }
        }
    } else {
        $id = $before['post_id'];
        $r = wp_update_post( wp_slash( [ 'ID' => $id, 'post_content' => $after['text'] ] ), true );
        if ( is_wp_error( $r ) || $r !== $id ) return new WP_Error( 'text_write_failed', 'Native post save was not verified.' );
        clean_post_cache( $id );
    }
    if ( ! cowboy_mcp_guarded_text_lock_owned( $target, $lock ) || cowboy_mcp_guarded_text_state( $target ) !== $after ) {
        return new WP_Error( 'text_readback_failed', 'Exact native readback differs. Reconcile the recovery record before retrying.' );
    }
    return true;
}

function cowboy_mcp_guarded_text_mutate( string $tool, array $a ): array|WP_Error {
    if ( ( $a['confirm'] ?? null ) !== true || ! isset( $a['expected_fingerprint'] ) ||
         ( $tool === 'wp_post_literal_replace' && ! isset( $a['expected_matches'] ) ) ) {
        return new WP_Error( 'confirmation_required', 'Use the exact preview fingerprint, match count when applicable, and explicit confirmation.' );
    }
    $p = cowboy_mcp_guarded_text_plan( $tool, $a ); if ( is_wp_error( $p ) ) return $p;
    $target = $p['target']; $lock = cowboy_mcp_guarded_text_lock( $target );
    if ( is_wp_error( $lock ) ) return $lock;
    $id = null;
    try {
        $p = cowboy_mcp_guarded_text_plan( $tool, $a ); if ( is_wp_error( $p ) ) return $p;
        $pending = Cowboy_MCP_Rollback::pending_guarded_text_id( $target );
        if ( is_wp_error( $pending ) ) return $pending;
        if ( $pending !== null ) return new WP_Error( 'recovery_pending', 'Resolve guarded text recovery #' . $pending . ' before another mutation.' );
        if ( $p['before'] === $p['after'] ) return $p['public'] + [ 'readback_verified' => true ];
        $id = Cowboy_MCP_Rollback::reserve_guarded_text( $tool, $target, $p['before'], $p['after'], $lock );
        if ( is_wp_error( $id ) ) return $id;
        $r = cowboy_mcp_guarded_text_apply( $target, $p['before'], $p['after'], $lock );
        $settled = Cowboy_MCP_Rollback::settle_guarded_text( $id, $lock, ! is_wp_error( $r ) );
        if ( $settled !== 'active' ) return new WP_Error( 'text_recovery_required', 'Write was not verified. Inspect recovery #' . $id . ' before retrying.' );
        return $p['public'] + [ 'change_id' => $id, 'readback_verified' => true, 'recovery_recorded' => true, 'journal_status' => $settled ];
    } catch ( \Throwable $e ) {
        return new WP_Error( 'text_recovery_required', 'Guarded text execution failed.' . ( is_int( $id ) ? ' Inspect recovery #' . $id . ' before retrying.' : ' No verified write result.' ) );
    } finally {
        cowboy_mcp_webactueel_release_file_lock( $lock );
    }
}
