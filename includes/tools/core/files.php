<?php
defined( 'ABSPATH' ) || exit;

/**
 * Resolve a relative path to an absolute wp-content path, with security check.
 */
function cowboy_mcp_resolve_wp_content_path( string $relative ): string|WP_Error {
    // Reject null bytes before any path resolution (never useful, even in Power mode).
    if ( str_contains( $relative, "\0" ) ) {
        return new WP_Error( 'path_escape', 'Path must not contain null bytes.' );
    }

    // Power mode: allow absolute paths and '..' traversal; no wp-content containment
    // check. Absolute paths are used as-is; relative paths still anchor to wp-content
    // for backward compatibility. The PHP process's file permissions are the boundary.
    if ( Cowboy_MCP_Security::power_mode_enabled() ) {
        $candidate = ( $relative !== '' && $relative[0] === '/' )
            ? $relative
            : Cowboy_MCP_Compat::content_dir() . '/' . $relative;
        $full = realpath( $candidate );
        if ( $full === false ) {
            $parent = realpath( dirname( $candidate ) );
            $full   = ( $parent !== false ) ? $parent . '/' . basename( $candidate ) : $candidate;
        }
        if ( Cowboy_MCP_Security::is_protected_storage_path( $full ) ) {
            return new WP_Error( 'path_protected', 'This path is inside Cowboy MCP private storage and cannot be accessed via file tools.' );
        }
        return $full;
    }

    // Standard mode: reject '..' and confine to wp-content.
    if ( str_contains( $relative, '..' ) ) {
        return new WP_Error( 'path_escape', 'Path must not contain ".." segments.' );
    }

    $base      = Cowboy_MCP_Compat::content_dir() . '/';
    $base_real = realpath( Cowboy_MCP_Compat::content_dir() ) ?: Cowboy_MCP_Compat::content_dir();
    $full      = realpath( $base . $relative );

    // For not-yet-existing targets (e.g. wp_write_file), resolve the closest existing
    // ancestor so a symlinked parent directory can't escape via the lexical fallback.
    if ( $full === false ) {
        $parent_real = realpath( dirname( $base . $relative ) );
        $full = ( $parent_real !== false )
            ? $parent_real . '/' . basename( $relative )
            : $base . $relative;
    }

    // Ensure the path stays inside wp-content. The trailing separator prevents
    // sibling-prefix matches (e.g. wp-content-evil).
    if ( ! str_starts_with( $full . '/', $base_real . '/' ) ) {
        return new WP_Error( 'path_escape', 'Path must be within wp-content/.' );
    }
    if ( Cowboy_MCP_Security::is_protected_storage_path( $full ) ) {
        return new WP_Error( 'path_protected', 'This path is inside Cowboy MCP private storage and cannot be accessed via file tools.' );
    }
    return $full;
}

/**
 * Whether a resolved path would write an executable file into the uploads directory
 * (a web-served webshell vector). Theme/plugin .php editing elsewhere stays allowed.
 */
function cowboy_mcp_is_blocked_upload_write( string $full ): bool {
    // Power mode lifts the uploads webshell-write guard.
    if ( Cowboy_MCP_Security::power_mode_enabled() ) {
        return false;
    }
    $uploads = wp_upload_dir();
    $base    = $uploads['basedir'] ?? '';
    if ( $base === '' ) {
        return false;
    }
    // Multisite: a sub-site's basedir is uploads/sites/N; every site's files sit
    // under the network's uploads root and are served the same way.
    $roots = [ $base, (string) preg_replace( '#[/\\\\]sites[/\\\\]\d+$#', '', $base ) ];
    $in    = false;
    foreach ( array_unique( $roots ) as $root ) {
        if ( Cowboy_MCP_Security::path_within_folded( $full, realpath( $root ) ?: $root ) || Cowboy_MCP_Security::path_within_folded( $full, $root ) ) {
            $in = true;
        }
    }
    if ( ! $in ) {
        return false; // not in uploads
    }
    return cowboy_mcp_is_executable_name( basename( str_replace( '\\', '/', $full ) ) );
}

/**
 * Whether a file name could be run by the web server rather than served as data:
 * a handler-mapped extension in ANY position (Apache AddHandler runs `x.php.jpg`),
 * or a per-directory server config file. Windows ignores trailing dots/spaces and
 * the `::$DATA` stream suffix, so those are removed first.
 */
function cowboy_mcp_is_executable_name( string $name ): bool {
    $name = strtolower( (string) preg_replace( '/(::\$data)?[. ]*$/i', '', $name ) );
    if ( in_array( $name, [ '.htaccess', '.htpasswd', '.user.ini', 'web.config', 'php.ini' ], true ) ) {
        return true;
    }
    $parts = explode( '.', ltrim( $name, '.' ) );
    array_shift( $parts ); // the base name
    $last  = (string) array_pop( $parts );
    $php   = [ 'php', 'php2', 'php3', 'php4', 'php5', 'php6', 'php7', 'php8', 'phtml', 'phtm', 'pht', 'phps', 'phar' ];
    $exec  = array_merge( $php, [ 'inc', 'shtml', 'shtm', 'stm', 'cgi', 'pl', 'py', 'asp', 'aspx', 'jsp', 'htaccess' ] );
    // The final extension against every handler; earlier ones against PHP's (the
    // AddHandler case), so `invoice.pl.pdf` stays an ordinary upload.
    return in_array( $last, $exec, true ) || (bool) array_intersect( $parts, $php );
}

/**
 * Whether a resolved path lands inside wp-content/mu-plugins/ (any depth).
 *
 * Must-use plugins load on every request — front end, wp-admin, REST, and this
 * MCP endpoint — before regular plugins, and WordPress recovery mode cannot pause
 * them. A broken file there locks the agent out of the undo journal that would
 * fix it, so writes are refused unless a human has enabled Power mode in wp-admin.
 */
function cowboy_mcp_is_blocked_mu_plugin_write( string $full ): bool {
    if ( Cowboy_MCP_Security::power_mode_enabled() ) {
        return false;
    }
    $content = realpath( Cowboy_MCP_Compat::content_dir() ) ?: Cowboy_MCP_Compat::content_dir();
    $mu      = $content . '/mu-plugins';
    $mu_real = realpath( $mu ) ?: $mu; // dir may not exist yet, or be a symlink
    // Case-folded: on macOS/Windows `MU-Plugins/x.php` is the real mu-plugins.
    return Cowboy_MCP_Security::path_within_folded( $full, $mu_real ) || Cowboy_MCP_Security::path_within_folded( $full, $mu );
}

/**
 * Pure-PHP syntax check for PHP file content (no shell, no admin includes).
 * Returns null when the content parses, or "message on line N" otherwise.
 * The tokenizer is the same C code PHP compiles the file with, so an unclosed
 * brace or string from a truncated agent payload is caught before any byte lands.
 */
function cowboy_mcp_php_syntax_error( string $content ): ?string {
    try {
        token_get_all( $content, TOKEN_PARSE );
    } catch ( ParseError $e ) {
        $msg = $e->getMessage(); // some messages already carry "on line N" (e.g. Unclosed '{')
        return str_contains( $msg, ' on line ' ) ? $msg : $msg . ' on line ' . $e->getLine();
    }
    return null;
}

/** Whether a file is one whose whole job is to hold credentials or a database copy. */
function cowboy_mcp_is_secret_file( string $full ): bool {
    $name = strtolower( basename( str_replace( '\\', '/', $full ) ) );
    return (bool) preg_match( '/\.(sql|sql\.gz|sql\.zip|sqlite|sqlite3|db|dump|env|pem|key|p12|pfx|bak|old|orig|swp)$|^\.env(\..*)?$|^\.htpasswd$|^wp-config.*\.php|^\.?my\.cnf$|^auth\.json$|^id_(rsa|ed25519|ecdsa)/', $name );
}

/** Whether a path is executed by PHP (used to decide when to lint before writing). */
function cowboy_mcp_is_php_path( string $full ): bool {
    $ext = strtolower( pathinfo( $full, PATHINFO_EXTENSION ) );
    return in_array( $ext, [ 'php', 'phtml', 'php3', 'php4', 'php5', 'php7', 'phps', 'pht' ], true );
}

/**
 * Webactueel legacy Connector: verify current native bytes rather than
 * trusting a successful API call. Bounded to the existing 10 MiB write limit.
 */
function cowboy_mcp_webactueel_current_file_hash( string $path ): string|WP_Error {
    clearstatcache( true, $path );
    $size = is_file( $path ) ? filesize( $path ) : false;
    if ( $size === false || $size > 10 * 1024 * 1024 ) {
        return new WP_Error( 'file_hash_unavailable', 'File missing, unreadable or over the guarded limit.' );
    }
    $hash = hash_file( 'sha256', $path );
    return is_string( $hash ) ? $hash : new WP_Error( 'file_hash_unavailable', 'Cannot hash current file bytes.' );
}

/**
 * Resolve exact file operations inside wp-content, never through symbolic links.
 * The site's wp-content root itself may be mounted or symlinked by its host.
 * This check is intentionally independent of Power mode.
 */
function cowboy_mcp_webactueel_resolve_file_target( string $relative ): string|WP_Error {
    if ( $relative === '' || strlen( $relative ) > 2048 || str_contains( $relative, '\\' ) ||
         preg_match( '/[\x00-\x1f\x7f:]/', $relative ) ) {
        return new WP_Error( 'invalid_path', 'Use a relative wp-content file path.' );
    }
    $root = realpath( Cowboy_MCP_Compat::content_dir() );
    if ( $root === false ) return new WP_Error( 'invalid_path', 'wp-content is unavailable.' );
    $candidate = $root;
    foreach ( explode( '/', $relative ) as $part ) {
        if ( $part === '' || $part === '.' || $part === '..' ) {
            return new WP_Error( 'path_escape', 'Empty, absolute and dot path segments are not allowed.' );
        }
        $candidate .= DIRECTORY_SEPARATOR . $part;
        clearstatcache( true, $candidate );
        if ( is_link( $candidate ) ) return new WP_Error( 'path_link', 'Symbolic links are not allowed for exact file operations.' );
    }
    return cowboy_mcp_resolve_wp_content_path( $relative );
}

/** Cross-request exact-target lock on the native MySQL/MariaDB connection.
 * Bind to the canonical physical path (also shared multisite paths).
 * Unsupported database locks fail closed, never silently allow a write.
 */
function cowboy_mcp_webactueel_file_lock_name( string $full ): string {
    return hash( 'sha256', 'cowboy-mcp-file:' . strtolower( str_replace( '\\', '/', $full ) ) );
}

function cowboy_mcp_webactueel_file_lock_query( string $sql, string $name, ...$args ) {
    global $wpdb;
    if ( ! is_object( $wpdb ) ) return null;
    $previous = $wpdb->suppress_errors( true );
    try {
        return $wpdb->get_var( $wpdb->prepare( $sql, $name, ...$args ) );
    } catch ( \Throwable $e ) {
        return null;
    } finally {
        $wpdb->suppress_errors( $previous );
    }
}

function cowboy_mcp_webactueel_acquire_file_lock( string $relative ): string|WP_Error {
    $full = cowboy_mcp_webactueel_resolve_file_target( $relative );
    if ( is_wp_error( $full ) ) return $full;
    $name = cowboy_mcp_webactueel_file_lock_name( $full );
    $got = cowboy_mcp_webactueel_file_lock_query( 'SELECT GET_LOCK(%s, %d)', $name, 5 );
    return '1' === (string) $got ? $name :
        new WP_Error( 'file_lock_unavailable', 'File lock unavailable or busy. Re-read the exact target before planning another change.' );
}

function cowboy_mcp_webactueel_file_lock_owned( string $name ): bool {
    return '1' === (string) cowboy_mcp_webactueel_file_lock_query( 'SELECT IS_USED_LOCK(%s) = CONNECTION_ID()', $name );
}

function cowboy_mcp_webactueel_release_file_lock( string $name ): void {
    cowboy_mcp_webactueel_file_lock_query( 'SELECT RELEASE_LOCK(%s)', $name );
}

function cowboy_mcp_webactueel_check_owned_file_lock( string $full, string $name ): bool {
    return hash_equals( cowboy_mcp_webactueel_file_lock_name( $full ), $name ) &&
        cowboy_mcp_webactueel_file_lock_owned( $name );
}

/** Native file policy shared by guarded writes, deletes and recovery. */
function cowboy_mcp_webactueel_check_file_policy( string $path ): ?WP_Error {
    if ( ! current_user_can( Cowboy_MCP_Security::admin_capability() ) ||
         ( defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT ) ||
         ( defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS ) ||
         ( function_exists( 'wp_is_file_mod_allowed' ) && ! wp_is_file_mod_allowed( 'cowboy_mcp_file_edit' ) ) ) {
        return new WP_Error( 'file_policy_denied', 'Native administrator or file modification policy denies the write.' );
    }
    $root = realpath( Cowboy_MCP_Compat::content_dir() );
    $parent = realpath( dirname( $path ) );
    if ( $root === false || $parent === false || ! str_starts_with( $parent . '/', $root . '/' ) ||
         ! str_starts_with( $path, $root . '/' ) || is_link( $path ) ||
         ( defined( 'COWBOY_MCP_PATH' ) && Cowboy_MCP_Security::path_within_folded( $path, realpath( COWBOY_MCP_PATH ) ?: COWBOY_MCP_PATH ) ) ) {
        return new WP_Error( 'file_policy_denied', 'Guarded file changes require an existing directory within wp-content, outside this Connector.' );
    }
    if ( cowboy_mcp_is_secret_file( $path ) ) {
        return new WP_Error( 'secret_file', 'Credential, configuration and backup files cannot be changed by this tool.' );
    }
    $relative = strtolower( substr( $path, strlen( $root ) + 1 ) );
    if ( ( str_starts_with( $relative, 'themes/' ) && ! current_user_can( 'edit_themes' ) ) ||
         ( str_starts_with( $relative, 'plugins/' ) && ! current_user_can( 'edit_plugins' ) ) ) {
        return new WP_Error( 'file_policy_denied', 'Native theme or plugin edit capability is missing.' );
    }
    return null;
}

/** Verify the exact before-image immediately before a mutation. */
function cowboy_mcp_webactueel_check_file_write( string $path, array $a ): ?WP_Error {
    $policy = cowboy_mcp_webactueel_check_file_policy( $path );
    if ( is_wp_error( $policy ) ) return $policy;
    clearstatcache( true, $path );
    $expected = $a['expected_sha256'] ?? null;
    if ( ! file_exists( $path ) ) {
        return ( $expected === null && ! is_link( $path ) ) ? null : new WP_Error( 'stale_file', 'Expected existing file is missing or the path is a link.' );
    }
    if ( ! is_string( $expected ) || ! preg_match( '/^[a-f0-9]{64}$/D', $expected ) ) {
        return new WP_Error( 'file_checksum_required', 'Existing files require the exact expected_sha256 from an unredacted read.' );
    }
    $hash = cowboy_mcp_webactueel_current_file_hash( $path );
    if ( is_wp_error( $hash ) ) return $hash;
    return hash_equals( $hash, $expected ) ? null : new WP_Error( 'stale_file', 'File bytes changed; read again before planning a new write.' );
}

function cowboy_mcp_webactueel_write_args( array $a ): array|WP_Error {
    if ( ! is_string( $a['path'] ?? null ) || ! is_string( $a['content'] ?? null ) ||
         strlen( $a['content'] ) > 10 * 1024 * 1024 ) {
        return new WP_Error( 'invalid_params', 'A path and at most 10 MiB of text are required.' );
    }
    $path = cowboy_mcp_webactueel_resolve_file_target( $a['path'] );
    if ( is_wp_error( $path ) ) return $path;
    $guard = cowboy_mcp_webactueel_check_file_write( $path, $a );
    return is_wp_error( $guard ) ? $guard : $a;
}

/** Validate deletion with the same policy and checksum as an overwrite. */
function cowboy_mcp_webactueel_delete_args( array $a ): array|WP_Error {
    if ( ! is_string( $a['path'] ?? null ) ||
         ! is_string( $a['expected_sha256'] ?? null ) ||
         ! preg_match( '/^[a-f0-9]{64}$/D', $a['expected_sha256'] ) ) {
        return new WP_Error( 'file_checksum_required', 'Deletion requires a relative path and its current SHA-256.' );
    }
    $path = cowboy_mcp_webactueel_resolve_file_target( $a['path'] );
    if ( is_wp_error( $path ) ) return $path;
    if ( ! is_file( $path ) ) return new WP_Error( 'not_found', 'The exact file does not exist.' );
    $guard = cowboy_mcp_webactueel_check_file_write( $path, $a );
    if ( is_wp_error( $guard ) ) return $guard;
    if ( cowboy_mcp_is_blocked_mu_plugin_write( $path ) ) {
        return new WP_Error( 'mu_plugins_blocked', 'Must-use plugin deletion is refused by the current policy.' );
    }
    return $a;
}

/**
 * Dry-run plan for wp_write_file: runs the same path guards and PHP lint the
 * real write runs, so a preview of a write that would be refused says so
 * instead of "Would write file". Never touches the filesystem.
 */
function cowboy_mcp_write_file_plan( array $a ): array {
    $rel     = (string) ( $a['path'] ?? '' );
    $content = (string) ( $a['content'] ?? '' );
    $plan    = [ 'path' => $rel, 'bytes' => strlen( $content ), 'would_fail' => null, 'reason' => null ];

    $full = cowboy_mcp_webactueel_resolve_file_target( $rel );
    if ( is_wp_error( $full ) ) {
        $plan['would_fail'] = $full->get_error_code();
        $plan['reason']     = $full->get_error_message();
        return $plan;
    }
    $plan['exists'] = is_file( $full );
    $guard = cowboy_mcp_webactueel_check_file_write( $full, $a );
    if ( is_wp_error( $guard ) ) {
        $plan['would_fail'] = $guard->get_error_code();
        $plan['reason'] = $guard->get_error_message();
        return $plan;
    }
    if ( cowboy_mcp_is_blocked_upload_write( $full ) ) {
        $plan['would_fail'] = 'blocked_extension';
        $plan['reason']     = 'Executable files cannot be written into the uploads directory.';
    } elseif ( cowboy_mcp_is_blocked_mu_plugin_write( $full ) ) {
        $plan['would_fail'] = 'mu_plugins_blocked';
        $plan['reason']     = 'Writes into mu-plugins/ are refused unless Power mode is on. Write a regular plugin under plugins/<slug>/ and activate it with wp_activate_plugin instead.';
    } elseif ( cowboy_mcp_is_php_path( $full ) ) {
        $err              = cowboy_mcp_php_syntax_error( $content );
        $plan['php_lint'] = $err === null ? 'ok' : $err;
        if ( $err !== null ) {
            $plan['would_fail'] = 'php_syntax_error';
            $plan['reason']     = 'PHP syntax error - ' . $err . '. If the content was cut off, resend the complete file.';
        }
    }
    return $plan;
}

return [
    'tools' => [
        Cowboy_MCP_Tools::tool( 'wp_read_file', '[Files] Read the contents of a theme or plugin file.', [
            'path' => [ 'type' => 'string', 'description' => 'Path relative to wp-content/ (e.g. themes/flavor/style.css)', 'required' => true ],
        ], [ 'title' => 'Read File', 'readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false ], [
            // Declared so call_tool() also emits structuredContent: ChatGPT's connector
            // renders a text-only result whose JSON has a top-level "content" key as {}
            // (live-verified 2026-10-18); structuredContent is read correctly.
            'type'       => 'object',
            'properties' => [
                'path'     => [ 'type' => 'string',  'description' => 'Path relative to wp-content/' ],
                'size'     => [ 'type' => 'integer', 'description' => 'File size in bytes' ],
                'modified' => [ 'type' => 'string',  'description' => 'Last modified, UTC, Y-m-d H:i:s' ],
                'content'  => [ 'type' => 'string',  'description' => 'File content (a placeholder message when the file is over 500 KB)' ],
                'sha256'   => [ 'type' => [ 'string', 'null' ], 'description' => 'SHA-256 only if exact unredacted bytes were returned.' ],
                'content_complete' => [ 'type' => 'boolean' ],
            ],
            'required'   => [ 'path', 'size', 'modified', 'content' ],
        ]),

        Cowboy_MCP_Tools::tool( 'wp_write_file', '[Files] Write a file in an existing wp-content directory. Overwriting requires the current SHA-256 and a rollback capture; new directories are not created. PHP content is syntax-checked before it lands. Writes into mu-plugins/ are refused unless Power mode is on (must-use plugins load on every request, including this endpoint, and cannot be paused by WordPress recovery mode) - write a regular plugin under plugins/ and activate it with wp_activate_plugin instead.', [
            'path'    => [ 'type' => 'string', 'description' => 'Path relative to wp-content/', 'required' => true ],
            'content' => [ 'type' => 'string', 'description' => 'File content', 'required' => true ],
            'expected_sha256' => [ 'type' => 'string', 'description' => 'Required for overwrites: exact SHA-256 of the current unredacted file. Omit for new files.' ],
        ], [ 'title' => 'Write File', 'readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true, 'openWorldHint' => false ]),

        Cowboy_MCP_Tools::tool( 'wp_list_directory', '[Files] List files and subdirectories in a wp-content path.', [
            'path'      => [ 'type' => 'string',  'description' => 'Path relative to wp-content/', 'default' => '' ],
            'recursive' => [ 'type' => 'boolean', 'description' => 'Include subdirectories', 'default' => false ],
        ], [ 'title' => 'List Directory', 'readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false ]),

        Cowboy_MCP_Tools::tool( 'wp_delete_file', '[Files] Delete an exact file inside wp-content with its current checksum and a matching recovery capture.', [
            'path' => [ 'type' => 'string', 'description' => 'Path relative to wp-content/', 'required' => true ],
            'expected_sha256' => [ 'type' => 'string', 'description' => 'Exact SHA-256 of the current file.', 'required' => true ],
        ], [ 'title' => 'Delete File', 'readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true, 'openWorldHint' => false ]),
    ],
    'handlers' => [
        'wp_read_file' => function ( array $a ) {
            if ( ! is_string( $a['path'] ?? null ) ) return new WP_Error( 'invalid_path', 'A relative file path is required.' );
            $path = cowboy_mcp_webactueel_resolve_file_target( $a['path'] );
            if ( is_wp_error( $path ) ) return $path;
            if ( ! is_file( $path ) ) {
                return new WP_Error( 'not_found', "File not found: {$a['path']}" );
            }
            // Never disclose known credential or backup files, regardless of scope.
            if ( cowboy_mcp_is_secret_file( $path ) ) {
                return new WP_Error( 'secret_file', 'Credential, configuration and backup files cannot be read by this tool.' );
            }
            // Read-only credentials still receive the existing output redaction.
            $confined = null !== Cowboy_MCP_Security::current_scope() && ! Cowboy_MCP_Tools::tool_permitted( 'wp_write_file' );
            clearstatcache( true, $path );
            $size = filesize( $path );
            if ( $size === false ) return new WP_Error( 'read_failed', 'Cannot stat file.' );
            $raw = $size > 512000 ? null : file_get_contents( $path, false, null, 0, 512001 );
            if ( $raw === false ) return new WP_Error( 'read_failed', 'Cannot read file.' );
            if ( is_string( $raw ) && ( preg_match( '//u', $raw ) !== 1 || str_contains( $raw, "\0" ) ) ) {
                return new WP_Error( 'binary_file_unsupported', 'Binary or invalid UTF-8 bytes cannot be returned as exact text.' );
            }
            $complete = is_string( $raw ) && strlen( $raw ) === $size && strlen( $raw ) <= 512000;
            $content = $complete ? $raw : '(File too large or changed during read.)';
            $exact = $complete && ! $confined && ! cowboy_mcp_is_secret_file( $path );
            return [
                'path'     => $a['path'],
                'size'     => $size,
                'modified' => gmdate( 'Y-m-d H:i:s', filemtime( $path ) ),
                'content'  => $confined ? Cowboy_MCP_Security::scrub_cli_output( $content ) : $content,
                'content_complete' => $exact,
                'sha256' => $exact ? hash( 'sha256', $raw ) : null,
            ];
        },

        'wp_write_file' => function ( array $a ) {
            $checked = cowboy_mcp_webactueel_write_args( $a );
            if ( is_wp_error( $checked ) ) return $checked;
            $content_len = strlen( $a['content'] );
            if ( $content_len > 10 * 1024 * 1024 ) {
                return new WP_Error( 'file_too_large', 'Content exceeds 10 MB write limit (' . size_format( $content_len ) . ').' );
            }

            $path = cowboy_mcp_webactueel_resolve_file_target( $a['path'] );
            if ( is_wp_error( $path ) ) return $path;

            if ( cowboy_mcp_is_blocked_upload_write( $path ) ) {
                return new WP_Error( 'blocked_extension', 'Refusing to write executable files (.php/.phar/.htaccess) into the uploads directory.' );
            }
            if ( cowboy_mcp_is_blocked_mu_plugin_write( $path ) ) {
                return new WP_Error( 'mu_plugins_blocked', 'Refusing to write into mu-plugins/. Must-use plugins run on every request (front end, wp-admin, and this MCP endpoint) and WordPress recovery mode cannot pause them, so a single fatal error there locks the site and the undo journal out at once. Write a regular plugin under plugins/<slug>/ and activate it with wp_activate_plugin instead. A site administrator can lift this restriction by enabling Power mode in wp-admin > Cowboy MCP > Settings.' );
            }
            if ( cowboy_mcp_is_php_path( $path ) ) {
                $syntax_error = cowboy_mcp_php_syntax_error( $a['content'] );
                if ( $syntax_error !== null ) {
                    return new WP_Error( 'php_syntax_error', "Refusing to write {$a['path']}: PHP syntax error - {$syntax_error}. Nothing was written. If the content was cut off, resend the complete file." );
                }
            }

            $dir = dirname( $path );
            // Use a same-directory random temporary name, not an executable extension.
            $tmp = tempnam( $dir, '.cowboy-' );
            if ( $tmp === false ) return new WP_Error( 'write_failed', 'Cannot create temporary file.' );
            if ( realpath( dirname( $tmp ) ) !== realpath( $dir ) ) {
                wp_delete_file( $tmp );
                return new WP_Error( 'write_failed', 'Temporary file is not on the target filesystem.' );
            }
            $bytes = file_put_contents( $tmp, $a['content'] );
            if ( $bytes === false ) {
                wp_delete_file( $tmp );
                return new WP_Error( 'write_failed', "Could not write to {$a['path']}. Check permissions." );
            }
            if ( $bytes !== $content_len ) {
                // Short write (disk full / quota) — never rename a truncated file live.
                wp_delete_file( $tmp );
                return new WP_Error( 'write_failed', "Short write for {$a['path']}: {$bytes} of {$content_len} bytes. Nothing was changed. Check free disk space or quota." );
            }
            $tmp_hash = cowboy_mcp_webactueel_current_file_hash( $tmp );
            if ( is_wp_error( $tmp_hash ) || ! hash_equals( hash( 'sha256', $a['content'] ), $tmp_hash ) ) {
                wp_delete_file( $tmp );
                return new WP_Error( 'write_failed', 'Temporary file checksum failed; original was not replaced.' );
            }
            $current = cowboy_mcp_webactueel_resolve_file_target( $a['path'] );
            if ( is_wp_error( $current ) || $current !== $path ) {
                wp_delete_file( $tmp );
                return new WP_Error( 'stale_file', 'The exact target path changed before placement.' );
            }
            $guard = cowboy_mcp_webactueel_check_file_write( $path, $a );
            if ( is_wp_error( $guard ) ) {
                wp_delete_file( $tmp );
                return $guard;
            }
            if ( isset( $a['expected_sha256'] ) ) {
                $mode = fileperms( $path );
                if ( $mode === false || ! chmod( $tmp, $mode & 0777 ) ) {
                    wp_delete_file( $tmp );
                    return new WP_Error( 'write_failed', 'Cannot preserve the original file permissions.' );
                }
            }
            // Atomic replace via native rename. $tmp lives in the same directory as
            // $path, so this is atomic and needs no WP_Filesystem/admin include.
            // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
            $existing = isset( $a['expected_sha256'] );
            if ( isset( $a['_wa_file_lock'] ) && ! cowboy_mcp_webactueel_check_owned_file_lock( $path, $a['_wa_file_lock'] ) ) {
                wp_delete_file( $tmp );
                return new WP_Error( 'file_lock_lost', 'File lock ownership was lost before placement.' );
            }
            $placed = $existing ? @rename( $tmp, $path ) : @link( $tmp, $path );
            if ( ! $placed ) {
                wp_delete_file( $tmp );
                return new WP_Error( 'write_failed', 'Atomic placement failed; a new target must not already exist.' );
            }
            if ( ! $existing ) wp_delete_file( $tmp );
            $actual_hash = cowboy_mcp_webactueel_current_file_hash( $path );
            $verified = is_string( $actual_hash ) && hash_equals( hash( 'sha256', $a['content'] ), $actual_hash );
            // Preserve rollback capture even if a possible write cannot be verified.
            return [
                'written' => $verified,
                'status' => $verified ? 'verified' : 'unknown',
                'path' => $a['path'],
                'bytes' => $bytes,
                'sha256' => is_string( $actual_hash ) ? $actual_hash : null,
                'readback_verified' => $verified,
            ];
        },

        'wp_list_directory' => function ( array $a ): array|WP_Error {
            $path = $a['path'] ?? '';
            if ( $path === '' ) {
                $base = Cowboy_MCP_Compat::content_dir();
            } else {
                $base = cowboy_mcp_resolve_wp_content_path( $path );
                if ( is_wp_error( $base ) ) return $base;
            }
            if ( ! is_dir( $base ) ) return [];

            $recursive = ! empty( $a['recursive'] );
            $items     = [];

            $iterator = $recursive
                ? new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $base, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::SELF_FIRST )
                : new DirectoryIterator( $base );

            $count = 0;
            foreach ( $iterator as $item ) {
                // The recursive iterator already skips dots (FilesystemIterator::SKIP_DOTS)
                // and yields SplFileInfo, which has no isDot() — only DirectoryIterator does.
                if ( ! $recursive && $item->isDot() ) continue;
                if ( Cowboy_MCP_Security::is_protected_storage_path( $item->getPathname() ) ) {
                    continue;
                }
                if ( ++$count > 500 ) break;    // safety limit

                $relative = str_replace( Cowboy_MCP_Compat::content_dir() . '/', '', $item->getPathname() );
                $items[]  = [
                    'name'     => $item->getFilename(),
                    'path'     => $relative,
                    'type'     => $item->isDir() ? 'directory' : 'file',
                    'size'     => $item->isFile() ? $item->getSize() : null,
                    'modified' => gmdate( 'Y-m-d H:i:s', $item->getMTime() ),
                ];
            }
            return $items;
        },

        'wp_delete_file' => function ( array $a ) {
            $checked = cowboy_mcp_webactueel_delete_args( $a );
            if ( is_wp_error( $checked ) ) return $checked;
            $path = cowboy_mcp_webactueel_resolve_file_target( $a['path'] );
            if ( is_wp_error( $path ) ) return $path;
            $guard = cowboy_mcp_webactueel_check_file_write( $path, $a );
            if ( is_wp_error( $guard ) ) return $guard;
            if ( isset( $a['_wa_file_lock'] ) && ! cowboy_mcp_webactueel_check_owned_file_lock( $path, $a['_wa_file_lock'] ) ) {
                return new WP_Error( 'file_lock_lost', 'File lock ownership was lost before deletion.' );
            }
            wp_delete_file( $path );
            clearstatcache( true, $path );
            $verified = ! file_exists( $path ) && ! is_link( $path );
            return [
                'deleted' => $verified,
                'status' => $verified ? 'verified' : 'unknown',
                'path' => $a['path'],
                'readback_verified' => $verified,
            ];
        },
    ],
];
