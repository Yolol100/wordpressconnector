<?php
defined( 'ABSPATH' ) || exit;

/* ================================================================
 *  Guard — return empty when no supported form plugin active.
 * ================================================================ */

if ( ! Cowboy_MCP_Tools::domain_available( __FILE__ ) ) {
    return [ 'tools' => [], 'handlers' => [] ];
}

/* ================================================================
 *  Helpers
 * ================================================================ */

/**
 * Detect which form plugin is active.
 * Priority: WPForms > Gravity Forms > Contact Form 7.
 */
function cowboy_mcp_forms_get_provider(): ?array {
    if ( function_exists( 'wpforms' ) ) {
        $version     = defined( 'WPFORMS_VERSION' ) ? WPFORMS_VERSION : 'unknown';
        $has_entries = is_object( wpforms() ) && isset( wpforms()->entry );
        return [ 'provider' => 'wpforms', 'version' => $version, 'has_entries' => $has_entries ];
    }

    if ( class_exists( 'GFAPI' ) ) {
        $version = class_exists( 'GFCommon' ) && method_exists( 'GFCommon', 'get_version_info' )
            ? GFCommon::$version ?? 'unknown'
            : 'unknown';
        return [ 'provider' => 'gravity-forms', 'version' => $version, 'has_entries' => true ];
    }

    if ( class_exists( 'WPCF7_ContactForm' ) ) {
        $version = defined( 'WPCF7_VERSION' ) ? WPCF7_VERSION : 'unknown';
        return [ 'provider' => 'cf7', 'version' => $version, 'has_entries' => false ];
    }

    return null;
}


/**
 * Multi-provider discovery informed by the free GPL Royal MCP integrations
 * at 938cc157a18792063359c27c646e2691443d6b44. Presence is not a storage test.
 */
function cowboy_mcp_forms_inventory(): array {
    return [
        'wpforms' => function_exists( 'wpforms' ),
        'gravity-forms' => class_exists( 'GFAPI' ),
        'cf7' => class_exists( 'WPCF7_ContactForm' ),
        'fluent-forms' => defined( 'FLUENTFORM_VERSION' ) && defined( 'FLUENTFORM' ),
        'forminator' => defined( 'FORMINATOR_VERSION' ) && class_exists( 'Forminator_API' ),
        'ninja-forms' => function_exists( 'Ninja_Forms' ) && class_exists( 'NF_Database_Models_Submission' ),
        'sureforms' => defined( 'SRFM_VER' ) && class_exists( '\SRFM\Inc\Database\Tables\Entries' ),
    ];
}

/** No mail config, submission data, template, labels, options or defaults. */
function cowboy_mcp_cf7_permission( ?int $id = null ): ?WP_Error {
    if ( ! current_user_can( Cowboy_MCP_Security::admin_capability() ) ) {
        return new WP_Error( 'insufficient_caps', 'Form metadata requires a site or network administrator.' );
    }
    if ( ! class_exists( 'WPCF7_ContactForm' ) ) {
        return new WP_Error( 'provider_unavailable', 'Contact Form 7 is not active.' );
    }
    $allowed = $id === null ? current_user_can( 'wpcf7_read_contact_forms' ) : current_user_can( 'wpcf7_read_contact_form', $id );
    return $allowed ? null : new WP_Error( 'insufficient_caps', 'The native Contact Form 7 read capability is required.' );
}

function cowboy_mcp_cf7_list( array $args ): array|WP_Error {
    $denied = cowboy_mcp_cf7_permission();
    if ( $denied ) return $denied;
    $limit = $args['limit'] ?? 25;
    $offset = $args['offset'] ?? 0;
    if ( ! is_int( $limit ) || $limit < 1 || $limit > 100 || ! is_int( $offset ) || $offset < 0 || $offset > 100000 ) {
        return new WP_Error( 'invalid_params', 'Use an integer limit 1-100 and offset 0-100000.' );
    }
    try {
        $forms = WPCF7_ContactForm::find( [ 'posts_per_page' => $limit, 'offset' => $offset,
            'orderby' => 'ID', 'order' => 'ASC', 'no_found_rows' => true ] );
        if ( ! is_array( $forms ) || count( $forms ) > $limit ) {
            return new WP_Error( 'provider_response', 'Unexpected form list returned by the provider.' );
        }
        $items = [];
        foreach ( $forms as $form ) {
            if ( ! is_object( $form ) || ! is_callable( [ $form, 'id' ] ) ) continue;
            $id = (int) $form->id();
            if ( $id > 0 && current_user_can( 'wpcf7_read_contact_form', $id ) && get_post_type( $id ) === 'wpcf7_contact_form' ) {
                $items[] = [ 'id' => $id ];
            }
        }
        return [ 'provider' => 'cf7', 'forms' => $items, 'returned' => count( $items ),
            'next_offset' => count( $forms ) === $limit && $offset + $limit <= 100000 ? $offset + $limit : null,
            'note' => 'Only form IDs; titles, configuration, recipients and entries are not returned.' ];
    } catch ( \Throwable $e ) {
        return new WP_Error( 'provider_response', 'The form inventory could not be read.' );
    }
}

function cowboy_mcp_cf7_schema( array $args ): array|WP_Error {
    $denied = cowboy_mcp_cf7_permission();
    if ( $denied ) return $denied;
    $id = $args['form_id'] ?? null;
    if ( ! is_int( $id ) || $id <= 0 ) return new WP_Error( 'invalid_target', 'An exact positive integer form_id is required.' );
    $denied = cowboy_mcp_cf7_permission( $id );
    if ( $denied ) return $denied;
    if ( get_post_type( $id ) !== 'wpcf7_contact_form' ) return new WP_Error( 'invalid_target', 'The target is not a Contact Form 7 form.' );
    try {
        $form = WPCF7_ContactForm::get_instance( $id );
        if ( ! is_object( $form ) || ! is_callable( [ $form, 'scan_form_tags' ] ) || ! is_callable( [ $form, 'prop' ] ) ) {
            return new WP_Error( 'provider_response', 'The native form scanner is unavailable.' );
        }
        $template = $form->prop( 'form' );
        if ( ! is_string( $template ) || strlen( $template ) > 262144 ) return new WP_Error( 'schema_limit', 'Form template exceeds the scan limit or is invalid.' );
        $tags = $form->scan_form_tags();
        if ( ! is_array( $tags ) || count( $tags ) > 300 ) return new WP_Error( 'schema_limit', 'Form tag count exceeds the scan limit.' );
        $fields = [];
        foreach ( $tags as $tag ) {
            $type = $tag->basetype ?? null;
            if ( ! is_string( $type ) || ! preg_match( '/^[a-zA-Z0-9_-]{1,48}$/D', $type ) || ! is_callable( [ $tag, 'is_required' ] ) ) continue;
            $name = $tag->name ?? '';
            // Only simple definition identifiers; never return field values, labels or raw tags.
            $fields[] = [ 'type' => $type, 'name' => is_string( $name ) && preg_match( '/^[A-Za-z0-9_-]{1,64}$/D', $name ) ? $name : null,
                'required' => (bool) $tag->is_required() ];
        }
        return [ 'provider' => 'cf7', 'form_id' => $id, 'fields' => $fields,
            'note' => 'Native form-tag definitions only. Required reflects the provider tag marker, not complete validation behavior.' ];
    } catch ( \Throwable $e ) {
        return new WP_Error( 'provider_response', 'The form structure could not be read.' );
    }
}

/* ================================================================
 *  Tool definitions & handlers
 * ================================================================ */

return [
    'tools' => [
        Cowboy_MCP_Tools::tool( 'wp_forms_get_inventory', '[Forms] Inspect seven form provider APIs and whether the Flamingo storage add-on is present. No submission reads or writes.', [], [
            'title' => 'Get Forms Inventory', 'readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false,
        ] ),
        Cowboy_MCP_Tools::tool( 'wp_cf7_list_forms', '[Forms] List Contact Form 7 form IDs with bounded pagination. No titles, entries or recipients.', [
            'limit' => [ 'type' => 'integer' ], 'offset' => [ 'type' => 'integer' ],
        ], [ 'title' => 'List Contact Form 7 Forms', 'readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false ] ),
        Cowboy_MCP_Tools::tool( 'wp_cf7_get_schema', '[Forms] Read native Contact Form 7 field types, identifiers and required markers without values, mail or raw templates.', [
            'form_id' => [ 'type' => 'integer', 'required' => true ],
        ], [ 'title' => 'Get Contact Form 7 Schema', 'readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false ] ),
        Cowboy_MCP_Tools::tool( 'wp_forms_get_provider', '[Forms] Detect which form plugin is active (WPForms, Gravity Forms, or Contact Form 7), its version, and whether it supports entry storage.', [], [
            'title'           => 'Get Forms Provider',
            'readOnlyHint'    => true,
            'destructiveHint' => false,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ] ),
    ],

    'handlers' => [
        'wp_forms_get_inventory' => function ( array $a ): array|WP_Error {
            if ( ! current_user_can( Cowboy_MCP_Security::admin_capability() ) ) return new WP_Error( 'insufficient_caps', 'Form inventory requires a site or network administrator.' );
            return [ 'providers' => cowboy_mcp_forms_inventory(),
                'flamingo_available' => defined( 'FLAMINGO_VERSION' ) && class_exists( 'Flamingo_Inbound_Message' ),
                'note' => 'API presence only. CF7 does not store submissions natively; no storage or delivery claim.' ];
        },
        'wp_cf7_list_forms' => 'cowboy_mcp_cf7_list',
        'wp_cf7_get_schema' => 'cowboy_mcp_cf7_schema',
        'wp_forms_get_provider' => function ( array $a ): array {
            $provider = cowboy_mcp_forms_get_provider();
            return $provider ?? [ 'provider' => 'none', 'version' => null, 'has_entries' => false ];
        },
    ],
];
