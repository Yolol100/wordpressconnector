<?php
defined( 'ABSPATH' ) || exit;

/* ================================================================
 *  Helpers
 * ================================================================ */

/**
 * Detect which cache plugin is active.
 * Priority: WP Rocket > LiteSpeed Cache > W3 Total Cache.
 */
function cowboy_mcp_cache_get_provider(): ?array {
    if ( function_exists( 'rocket_clean_domain' ) ) {
        $version = defined( 'WP_ROCKET_VERSION' ) ? WP_ROCKET_VERSION : 'unknown';
        return [ 'provider' => 'wp-rocket', 'version' => $version ];
    }

    if ( class_exists( 'LiteSpeed_Cache_API' ) || defined( 'LSCWP_V' ) ) {
        $version = defined( 'LSCWP_V' ) ? LSCWP_V : 'unknown';
        return [ 'provider' => 'litespeed', 'version' => $version ];
    }

    if ( defined( 'W3TC_VERSION' ) ) {
        return [ 'provider' => 'w3tc', 'version' => W3TC_VERSION ];
    }

    return null;
}

/**
 * Availability predicates adapted from Royal MCP's GPL-2.0-or-later free
 * integrations (WPFastestCache, SiteGroundOptimizer, Breeze, Autoptimize,
 * RedisCache, WPOptimize), revision 938cc157a18792063359c27c646e2691443d6b44.
 * No provider settings, secrets or cache mutations are accessed.
 */
function cowboy_mcp_webactueel_cache_inventory(): array {
    $checks = [
        'wp-rocket' => function_exists( 'rocket_clean_domain' ),
        'litespeed' => class_exists( 'LiteSpeed_Cache_API' ) || defined( 'LSCWP_V' ),
        'w3tc' => defined( 'W3TC_VERSION' ),
        'wp-fastest-cache' => class_exists( 'WpFastestCache', false ) && function_exists( 'wpfc_clear_all_cache' ),
        'siteground-optimizer' => function_exists( 'sg_cachepress_purge_everything' ) && function_exists( 'sg_cachepress_purge_cache' ) && class_exists( '\SiteGround_Optimizer\Options\Options' ),
        'breeze' => defined( 'BREEZE_VERSION' ) && class_exists( 'Breeze_Admin', false ),
        'autoptimize' => defined( 'AUTOPTIMIZE_PLUGIN_VERSION' ) && class_exists( 'autoptimizeCache' ) && method_exists( 'autoptimizeCache', 'clearall' ),
        'redis-object-cache' => defined( 'WP_REDIS_VERSION' ) && function_exists( 'redis_object_cache' ),
        'wp-optimize' => defined( 'WPO_VERSION' ) && function_exists( 'WP_Optimize' ) && class_exists( 'WP_Optimize' ) && class_exists( 'WPO_Page_Cache' ),
    ];
    $providers = [];
    foreach ( $checks as $id => $available ) {
        $providers[] = [ 'provider' => $id, 'api_available' => $available ];
    }
    return [ 'providers' => $providers, 'note' => 'API availability only; not proof that caching is enabled or that purge works.' ];
}

/** Dispatch only an existing, explicitly selected API. Never retry on failure. */
function cowboy_mcp_cache_dispatch( $callback, array $args = [] ): array|WP_Error {
    if ( ! is_callable( $callback ) ) {
        return new WP_Error( 'unsupported', 'The exact requested cache API is unavailable. No wider operation was attempted.' );
    }
    try {
        $result = call_user_func_array( $callback, $args );
        if ( false === $result || is_wp_error( $result ) ) {
            return new WP_Error( 'provider_response', 'The provider reported failure. Cache state is unverified; no fallback was attempted.' );
        }
    } catch ( \Throwable $e ) {
        return new WP_Error( 'provider_response', 'The provider call failed. Cache state is unverified; no fallback was attempted.' );
    }
    return [ 'dispatched' => true ];
}

/** Only a hook that actually has a registered consumer may be dispatched. */
function cowboy_mcp_cache_hook( string $hook, array $args = [] ): array|WP_Error {
    if ( false === has_action( $hook ) ) {
        return new WP_Error( 'unsupported', 'The exact requested provider hook is unavailable. No wider operation was attempted.' );
    }
    return cowboy_mcp_cache_dispatch( 'do_action', array_merge( [ $hook ], $args ) );
}

function cowboy_mcp_cache_safe_features( string $provider ): array {
    // Explicit feature allowlist, strict boolean conversion. Never enumerate
    // provider options, return arbitrary strings or deserialize raw SQL blobs.
    $keys = match ( $provider ) {
        'wp-rocket' => [ 'cache_mobile', 'cache_logged_user', 'cache_ssl', 'minify_css', 'minify_js', 'minify_concatenate_css', 'minify_concatenate_js', 'defer_all_js', 'delay_js', 'lazyload', 'lazyload_iframes', 'cdn' ],
        'litespeed' => [ 'cache', 'cache-priv', 'cache-mobile', 'optm-css_min', 'optm-css_comb', 'optm-js_min', 'optm-js_comb', 'optm-html_min' ],
        'w3tc' => [ 'pgcache.enabled', 'dbcache.enabled', 'objectcache.enabled', 'minify.enabled', 'browsercache.enabled', 'cdn.enabled' ],
        default => [],
    };
    $raw = match ( $provider ) {
        'wp-rocket' => get_option( 'wp_rocket_settings', [] ),
        'w3tc' => get_option( 'w3tc_config', [] ),
        default => [],
    };
    // W3TC 2.11.x persists configuration in its native config store, not
    // necessarily in a WordPress option. Only request our fixed feature keys.
    $native = 'w3tc' === $provider && function_exists( 'w3tc_config' ) ? w3tc_config() : null;
    // LiteSpeed's native Conf reader resolves typed configured values/defaults;
    // raw wp_options can be absent or encode a disabled boolean as an empty string.
    // Ask only our fixed keys, using the provider's original/configured value.
    $ls_native = 'litespeed' === $provider && is_callable( [ '\LiteSpeed\Conf', 'get_instance' ] )
        ? \LiteSpeed\Conf::get_instance() : null;
    $settings = [];
    foreach ( $keys as $key ) {
        $value = 'litespeed' === $provider
            ? ( is_object( $ls_native ) && is_callable( [ $ls_native, 'conf' ] )
                ? $ls_native->conf( $key, true )
                : get_option( 'litespeed.conf.' . $key, null ) )
            : ( is_object( $native ) && is_callable( [ $native, 'get' ] )
                ? $native->get( $key )
                : ( is_array( $raw ) ? ( $raw[$key] ?? null ) : null ) );
        if ( in_array( $value, [ true, 1, '1' ], true ) ) $settings[$key] = true;
        elseif ( in_array( $value, [ false, 0, '0' ], true ) ) $settings[$key] = false;
    }
    return $settings;
}

/* ================================================================
 *  Tool definitions & handlers
 * ================================================================ */

return [
    'tools' => [
        Cowboy_MCP_Tools::tool( 'wp_cache_get_inventory', '[Cache] Detect nine cache provider APIs, including WP Fastest Cache, SiteGround, Breeze, Autoptimize, Redis and WP-Optimize. No purge or credential access.', [], [ 'title' => 'Get Cache Inventory', 'readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false ] ),
        Cowboy_MCP_Tools::tool( 'wp_cache_get_provider', '[Cache] Detect which page-cache plugin is active (WP Rocket, LiteSpeed Cache, or W3 Total Cache) and its version. Returns provider "none" when no supported plugin is active.', [], [
            'title'           => 'Get Cache Provider',
            'readOnlyHint'    => true,
            'destructiveHint' => false,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ], [
            'type' => 'object',
            'properties' => [
                'provider' => [ 'type' => 'string' ],
                'version'  => [ 'type' => 'string' ],
            ],
        ] ),

        Cowboy_MCP_Tools::tool( 'wp_cache_flush', '[Cache] Request the explicitly selected provider cache scope: all, post or home. Never falls back from a narrow request to an all-cache operation. All requires confirm: true. Without a supported provider only native post-object invalidation or explicitly confirmed nonpersistent single-site object cache flush is available. Dispatch is not proof of cache removal.', [
            'scope'   => [ 'type' => 'string', 'description' => 'Explicit cache scope; all requires confirm: true', 'enum' => [ 'all', 'post', 'home' ], 'required' => true ],
            'post_id' => [ 'type' => 'integer', 'description' => 'Post ID — required when scope is "post"' ],
        ], [
            'title'           => 'Flush Cache',
            'readOnlyHint'    => false,
            'destructiveHint' => true,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ] ),

        Cowboy_MCP_Tools::tool( 'wp_cache_preload', '[Cache] Trigger cache preload/warmup. Supported by WP Rocket and LiteSpeed Cache. W3 Total Cache does not expose a preload API.', [], [
            'title'           => 'Preload Cache',
            'readOnlyHint'    => false,
            'destructiveHint' => false,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ] ),

        Cowboy_MCP_Tools::tool( 'wp_cache_get_settings', '[Cache] Read only allowlisted boolean feature settings from the active cache plugin. Unknown/unset values, credentials, URLs, paths and arbitrary settings are omitted.', [], [
            'title'           => 'Get Cache Settings',
            'readOnlyHint'    => true,
            'destructiveHint' => false,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ], [
            'type' => 'object',
            'properties' => [
                'provider' => [ 'type' => 'string' ],
                'version'  => [ 'type' => 'string' ],
                'settings' => [ 'type' => 'object' ],
            ],
        ] ),
    ],

    'handlers' => [
        'wp_cache_get_inventory' => function ( array $a ): array|WP_Error {
            if ( ! current_user_can( Cowboy_MCP_Security::admin_capability() ) ) {
                return new WP_Error( 'insufficient_caps', 'Cache inventory requires the site or network administrator.' );
            }
            return cowboy_mcp_webactueel_cache_inventory();
        },
        /* ---------- Get Provider ---------- */

        'wp_cache_get_provider' => function ( array $a ): array {
            $provider = cowboy_mcp_cache_get_provider();
            return $provider ?? [ 'provider' => 'none', 'version' => null ];
        },

        /* ---------- Flush ---------- */

        'wp_cache_flush' => function ( array $a ): array|WP_Error {
            if ( ! current_user_can( Cowboy_MCP_Security::admin_capability() ) ) {
                return new WP_Error( 'insufficient_caps', 'Cache invalidation requires the site or network administrator.' );
            }
            $scope = $a['scope'] ?? null;
            if ( ! in_array( $scope, [ 'all', 'post', 'home' ], true ) ) {
                return new WP_Error( 'invalid_params', 'Specify scope explicitly as all, post or home.' );
            }
            if ( array_key_exists( 'confirm', $a ) && ! is_bool( $a['confirm'] ) ) {
                return new WP_Error( 'invalid_params', 'confirm must be a boolean.' );
            }
            if ( 'all' === $scope && true !== ( $a['confirm'] ?? false ) ) {
                return new WP_Error( 'confirmation_required', 'An all-cache request requires explicit confirm: true.' );
            }
            $post_id = $a['post_id'] ?? null;
            if ( 'post' === $scope ) {
                if ( ! is_int( $post_id ) || $post_id <= 0 ) {
                    return new WP_Error( 'invalid_params', 'post_id must be a positive integer for post scope.' );
                }
                if ( ! get_post( $post_id ) ) {
                    return new WP_Error( 'not_found', 'The selected post does not exist.' );
                }
            } elseif ( array_key_exists( 'post_id', $a ) ) {
                return new WP_Error( 'invalid_params', 'post_id is only valid with post scope.' );
            }

            $provider = cowboy_mcp_cache_get_provider();
            $id = $provider['provider'] ?? 'none';
            $type = 'page_cache';
            if ( 'none' === $id ) {
                $type = 'wordpress_object_cache';
                if ( 'home' === $scope ) {
                    return new WP_Error( 'unsupported', 'No supported front-page cache API. A global object-cache flush will not be substituted.' );
                }
                if ( 'post' === $scope ) {
                    if ( ! empty( $GLOBALS['_wp_suspend_cache_invalidation'] ) ) {
                        return new WP_Error( 'unsupported', 'WordPress cache invalidation is suspended.' );
                    }
                    $result = cowboy_mcp_cache_dispatch( 'clean_post_cache', [ $post_id ] );
                } else {
                    // Persistent object caches may be shared by sites or applications.
                    if ( is_multisite() || wp_using_ext_object_cache() ) {
                        return new WP_Error( 'unsupported', 'Global object-cache flush is refused for multisite or external object caches.' );
                    }
                    $result = cowboy_mcp_cache_dispatch( 'wp_cache_flush' );
                }
            } else {
                $result = match ( $id ) {
                    'wp-rocket' => match ( $scope ) {
                        'all' => cowboy_mcp_cache_dispatch( 'rocket_clean_domain' ),
                        'post' => cowboy_mcp_cache_dispatch( 'rocket_clean_post', [ $post_id ] ),
                        'home' => cowboy_mcp_cache_dispatch( 'rocket_clean_home' ),
                    },
                    'litespeed' => match ( $scope ) {
                        'all' => is_callable( [ 'LiteSpeed_Cache_API', 'purge_all' ] )
                            ? cowboy_mcp_cache_dispatch( [ 'LiteSpeed_Cache_API', 'purge_all' ] )
                            : cowboy_mcp_cache_hook( 'litespeed_purge_all' ),
                        'post' => is_callable( [ 'LiteSpeed_Cache_API', 'purge_post' ] )
                            ? cowboy_mcp_cache_dispatch( [ 'LiteSpeed_Cache_API', 'purge_post' ], [ $post_id ] )
                            : cowboy_mcp_cache_hook( 'litespeed_purge_post', [ $post_id ] ),
                        'home' => cowboy_mcp_cache_hook( 'litespeed_purge_url', [ home_url( '/' ) ] ),
                    },
                    'w3tc' => match ( $scope ) {
                        'all' => cowboy_mcp_cache_dispatch( 'w3tc_flush_all' ),
                        'post' => cowboy_mcp_cache_dispatch( 'w3tc_flush_post', [ $post_id ] ),
                        'home' => cowboy_mcp_cache_dispatch( 'w3tc_flush_url', [ home_url( '/' ) ] ),
                    },
                    default => new WP_Error( 'unsupported', 'No supported exact cache API.' ),
                };
            }
            if ( is_wp_error( $result ) ) return $result;

            return [
                'flushed' => null,
                'purge_dispatched' => true,
                'verification' => 'not_verified',
                'scope' => $scope,
                'post_id' => 'post' === $scope ? $post_id : null,
                'provider' => $id,
                'cache_type' => $type,
                'note' => 'Requested native API returned without reporting failure. Cache removal is not verified. Provider hooks may invalidate related entries; no broader fallback was invoked.',
            ];
        },

        /* ---------- Preload ---------- */

        'wp_cache_preload' => function ( array $a ): array|WP_Error {
            if ( ! current_user_can( Cowboy_MCP_Security::admin_capability() ) ) {
                return new WP_Error( 'insufficient_caps', 'Cache preload requires the site or network administrator.' );
            }
            $provider = cowboy_mcp_cache_get_provider();
            if ( ! $provider ) {
                return new WP_Error( 'no_provider', 'No supported cache plugin detected.' );
            }
            $result = match ( $provider['provider'] ) {
                'wp-rocket' => is_callable( 'run_rocket_bot' )
                    ? cowboy_mcp_cache_dispatch( 'run_rocket_bot' )
                    : cowboy_mcp_cache_dispatch( 'rocket_preload_cache' ),
                'litespeed' => cowboy_mcp_cache_hook( 'litespeed_crawl_trigger' ),
                default => new WP_Error( 'unsupported', 'No supported preload API.' ),
            };
            if ( is_wp_error( $result ) ) return $result;
            return [
                'preload_triggered' => true,
                'provider' => $provider['provider'],
                'verification' => 'not_verified',
                'message' => 'Preload request dispatched; completion is not verified.',
            ];
        },

        /* ---------- Get Settings ---------- */

        'wp_cache_get_settings' => function ( array $a ): array|WP_Error {
            if ( ! current_user_can( Cowboy_MCP_Security::admin_capability() ) ) {
                return new WP_Error( 'insufficient_caps', 'Cache settings require the site or network administrator.' );
            }
            $provider = cowboy_mcp_cache_get_provider();
            if ( ! $provider ) {
                return new WP_Error( 'no_provider', 'No supported cache plugin detected.' );
            }
            try {
                $settings = cowboy_mcp_cache_safe_features( $provider['provider'] );
            } catch ( \Throwable $e ) {
                return new WP_Error( 'provider_response', 'Cache feature settings could not be read.' );
            }
            return [
                'provider' => $provider['provider'],
                'version' => $provider['version'],
                'settings' => $settings,
                'note' => 'Allowlisted boolean configured feature flags only (native provider defaults may be included); absent values are unknown, not disabled. Not a complete or live configuration audit.',
            ];
        },
    ],
];
