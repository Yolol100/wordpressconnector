<?php
/**
 * Bounded sidebar widget layout management.
 *
 * @package WordPressConnector
 */

declare( strict_types = 1 );

namespace Webactueel\WordPressConnector\Adapters;

use RuntimeException;
use Webactueel\WordPressConnector\Runtime\Registry;
use Webactueel\WordPressConnector\Support\Fingerprint;

/**
 * Manages placement of already registered widgets; never edits widget code/settings.
 */
final class WidgetAdapter {
	/**
	 * Register widget actions.
	 *
	 * @param Registry $registry Action registry.
	 */
	public function register( Registry $registry ): void {
		$registry->register( 'widget.inspect', array( $this, 'inspect' ), array( 'privileged' => true, 'capability' => 'edit_theme_options', 'description' => 'Inspect registered sidebars and widget placement.' ) );
		$registry->register( 'widget.update', array( $this, 'update' ), array( 'mutation' => true, 'privileged' => true, 'capability' => 'edit_theme_options', 'description' => 'Update placement and order of existing widgets with a before-image restore point.' ) );
	}

	/**
	 * Read sidebar/widget placement.
	 *
	 * @param array $payload Empty request.
	 * @param array $context Execution context.
	 * @return array Widget placement.
	 * @throws \RuntimeException If validation or the requested operation fails.
	 */
	public function inspect( array $payload, array $context ): array {
		unset( $context );
		if ( $payload ) {
			throw new RuntimeException( 'widget.inspect requires an empty payload.' );
		}
		global $wp_registered_sidebars, $wp_registered_widgets;
		$layout = wp_get_sidebars_widgets();
		$sidebars = array();
		foreach ( (array) $wp_registered_sidebars as $id => $sidebar ) {
			$sidebars[ $id ] = array(
				'name' => sanitize_text_field( (string) ( $sidebar['name'] ?? $id ) ),
				'widgets' => array_values( array_filter( (array) ( $layout[ $id ] ?? array() ), 'is_string' ) ),
			);
		}
		return array(
			'sidebars' => $sidebars,
			'registered_widget_count' => count( (array) $wp_registered_widgets ),
			'fingerprint' => Fingerprint::make( $layout ),
		);
	}

	/**
	 * Move, reorder or unassign existing widget instances.
	 *
	 * @param array $payload Sidebar-to-widget mapping.
	 * @param array $context Execution context.
	 * @return array Update result and rollback package.
	 * @throws \RuntimeException If validation or the requested operation fails.
	 */
	public function update( array $payload, array $context ): array {
		if ( array_diff( array_keys( $payload ), array( 'sidebars' ) ) || ! is_array( $payload['sidebars'] ?? null ) ) {
			throw new RuntimeException( 'widget.update requires a sidebars mapping.' );
		}
		global $wp_registered_sidebars, $wp_registered_widgets;
		$before = wp_get_sidebars_widgets();
		$next = $before;
		$registered_sidebar_ids = array_keys( (array) $wp_registered_sidebars );
		$registered_widget_ids = array_keys( (array) $wp_registered_widgets );
		$seen = array();
		foreach ( $payload['sidebars'] as $sidebar_id => $widget_ids ) {
			if ( ! is_string( $sidebar_id ) || ! in_array( $sidebar_id, $registered_sidebar_ids, true ) || ! is_array( $widget_ids ) ) {
				throw new RuntimeException( 'widget.update contains an unknown sidebar or invalid widget list.' );
			}
			$next[ $sidebar_id ] = array();
			foreach ( $widget_ids as $widget_id ) {
				if ( ! is_string( $widget_id ) || ! in_array( $widget_id, $registered_widget_ids, true ) || isset( $seen[ $widget_id ] ) ) {
					throw new RuntimeException( 'widget.update contains an unknown or duplicate widget instance.' );
				}
				$seen[ $widget_id ] = true;
				$next[ $sidebar_id ][] = $widget_id;
			}
		}
		// A widget not mentioned by the caller stays in its original sidebar.
		foreach ( $before as $sidebar_id => $widget_ids ) {
			if ( ! is_array( $widget_ids ) ) {
				continue;
			}
			foreach ( $widget_ids as $widget_id ) {
				if ( is_string( $widget_id ) && ! isset( $seen[ $widget_id ] ) ) {
					$next[ $sidebar_id ][] = $widget_id;
				}
			}
		}
		$fingerprint = Fingerprint::make( $before );
		$result = array(
			'before' => $before,
			'after' => $next,
			'_current_fingerprint' => $fingerprint,
			'_rollback' => array( 'action' => 'widget.update', 'payload' => array( 'sidebars' => $before ) ),
		);
		if ( ! empty( $context['dry_run'] ) ) {
			return $result;
		}
		wp_set_sidebars_widgets( $next );
		$readback = wp_get_sidebars_widgets();
		if ( $readback !== $next ) {
			wp_set_sidebars_widgets( $before );
			throw new RuntimeException( 'Widget layout readback failed; previous placement restoration was attempted.' );
		}
		$result['readback_verified'] = true;
		return $result;
	}
}
