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
use Webactueel\WordPressConnector\Support\Input;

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
		$registry->register( 'widget.instance', array( $this, 'manage_instance' ), array( 'mutation' => true, 'privileged' => true, 'capability' => 'edit_theme_options', 'description' => 'Create, update, delete or restore one registered widget instance.' ) );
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
		global $wp_registered_sidebars, $wp_registered_widgets, $wp_widget_factory;
		$layout = wp_get_sidebars_widgets();
		$sidebars = array();
		foreach ( (array) $wp_registered_sidebars as $id => $sidebar ) {
			$sidebars[ $id ] = array(
				'name' => sanitize_text_field( (string) ( $sidebar['name'] ?? $id ) ),
				'widgets' => array_values( array_filter( (array) ( $layout[ $id ] ?? array() ), 'is_string' ) ),
			);
		}
		$sidebars['wp_inactive_widgets'] = array(
			'name' => __( 'Inactive widgets', 'wordpressconnector' ),
			'widgets' => array_values( array_filter( (array) ( $layout['wp_inactive_widgets'] ?? array() ), 'is_string' ) ),
		);
		$instances = array();
		foreach ( (array) $wp_registered_widgets as $id => $registered ) {
			$callback = $registered['callback'] ?? null;
			$widget = is_array( $callback ) && isset( $callback[0] ) && $callback[0] instanceof \WP_Widget ? $callback[0] : null;
			if ( $widget ) {
				$instances[] = array(
					'id' => (string) $id,
					'id_base' => (string) $widget->id_base,
					'number' => (int) $widget->number,
					'name' => sanitize_text_field( (string) $widget->name ),
				);
			}
		}
		$types = array();
		foreach ( (array) ( $wp_widget_factory->widgets ?? array() ) as $widget ) {
			if ( $widget instanceof \WP_Widget ) {
				$types[] = array( 'id_base' => (string) $widget->id_base, 'name' => sanitize_text_field( (string) $widget->name ) );
			}
		}
		return array(
			'sidebars' => $sidebars,
			'instances' => $instances,
			'types' => $types,
			'fingerprint' => Fingerprint::make( array( 'layout' => $layout, 'instances' => $instances ) ),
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
		if ( array_diff( array_keys( $payload ), array( 'sidebars', 'expected_fingerprint' ) ) || ! is_array( $payload['sidebars'] ?? null ) ) {
			throw new RuntimeException( 'widget.update requires a sidebars mapping.' );
		}
		global $wp_registered_sidebars, $wp_registered_widgets;
		$before = wp_get_sidebars_widgets();
		$next = $before;
		$registered_sidebar_ids = array_keys( (array) $wp_registered_sidebars );
		$registered_sidebar_ids[] = 'wp_inactive_widgets';
		$registered_widget_ids = array_keys( (array) $wp_registered_widgets );
		$seen = array();
		foreach ( $payload['sidebars'] as $sidebar_id => $widget_ids ) {
			if ( ! is_string( $sidebar_id ) || ! in_array( $sidebar_id, $registered_sidebar_ids, true ) || ! is_array( $widget_ids ) ) {
				throw new RuntimeException( 'widget.update contains an unknown sidebar or invalid widget list.' );
			}
			if ( count( $widget_ids ) > 100 ) {
				throw new RuntimeException( 'widget.update is limited to 100 instances per sidebar.' );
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
		if ( count( $seen ) > 500 ) {
			throw new RuntimeException( 'widget.update is limited to 500 moved instances per request.' );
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
		if ( ! empty( $context['rollback_mode'] )
			&& ( ! is_string( $payload['expected_fingerprint'] ?? null ) || ! hash_equals( $fingerprint, $payload['expected_fingerprint'] ) ) ) {
			throw new RuntimeException( 'Widget sidebar layout changed since the original mutation; restore refused.' );
		}
		if ( ! empty( $context['expected_prewrite_fingerprint'] )
			&& ( ! is_string( $context['expected_prewrite_fingerprint'] )
				|| ! hash_equals( $context['expected_prewrite_fingerprint'], $fingerprint ) ) ) {
			throw new RuntimeException( 'Widget layout changed after the confirmed preview.' );
		}
		$result = array(
			'before' => $before,
			'after' => $next,
			'_current_fingerprint' => $fingerprint,
			'_rollback' => array( 'action' => 'widget.update', 'payload' => array( 'sidebars' => $before, 'expected_fingerprint' => Fingerprint::make( $next ) ) ),
		);
		if ( ! empty( $context['dry_run'] ) ) {
			return $result;
		}
		wp_set_sidebars_widgets( $next );
		$readback = wp_get_sidebars_widgets();
		if ( $readback !== $next ) {
			wp_set_sidebars_widgets( $before );
			if ( wp_get_sidebars_widgets() !== $before ) {
				throw new RuntimeException( 'Widget layout readback failed and previous placement could not be restored; manual review required.' );
			}
			throw new RuntimeException( 'Widget layout readback failed; previous placement was restored.' );
		}
		$result['readback_verified'] = true;
		return $result;
	}

	/**
	 * Manage one registered widget instance through its native update callback.
	 *
	 * @param array $payload Widget operation.
	 * @param array $context Execution context.
	 * @return array Widget mutation result.
	 * @throws RuntimeException If the widget provider or state is invalid.
	 */
	public function manage_instance( array $payload, array $context ): array {
		if ( ! current_user_can( 'edit_theme_options' ) ) {
			throw new RuntimeException( 'Widget management requires edit_theme_options.' );
		}
		$operation = isset( $payload['operation'] ) && is_string( $payload['operation'] ) ? $payload['operation'] : '';
		$restore = 'restore' === $operation;
		if ( ! in_array( $operation, array( 'create', 'update', 'delete', 'restore' ), true )
			|| ( $restore && empty( $context['rollback_mode'] ) ) ) {
			throw new RuntimeException( 'Unsupported widget instance operation.' );
		}
		$allowed = 'create' === $operation ? array( 'operation', 'id_base', 'instance', 'sidebar_id', 'position' )
			: ( 'update' === $operation || 'delete' === $operation
				? array( 'operation', 'widget_id', 'instance', 'expected_fingerprint' )
				: array( 'operation', 'widget_id', 'id_base', 'number', 'instance', 'sidebar_id', 'position', 'expected_fingerprint' ) );
		if ( array_diff( array_keys( $payload ), $allowed ) ) {
			throw new RuntimeException( 'Widget instance request contains unsupported fields.' );
		}
		$instance = isset( $payload['instance'] ) && is_array( $payload['instance'] ) ? $payload['instance'] : array();
		if ( in_array( $operation, array( 'create', 'update', 'restore' ), true )
			&& strlen( (string) wp_json_encode( $instance ) ) > 65536 ) {
			throw new RuntimeException( 'Widget instance data exceeds 64 KiB.' );
		}
		$id_base = isset( $payload['id_base'] ) && is_string( $payload['id_base'] ) ? sanitize_key( $payload['id_base'] ) : '';
		$widget_id = isset( $payload['widget_id'] ) && is_string( $payload['widget_id'] ) ? sanitize_text_field( $payload['widget_id'] ) : '';
		if ( 'create' === $operation ) {
			$widget = $this->widget_prototype( $id_base );
			$settings = $widget->get_settings();
			$numbers = array_filter( array_keys( $settings ), 'is_int' );
			$number  = empty( $numbers ) ? 2 : max( $numbers ) + 1;
			$widget_id = $id_base . '-' . $number;
		} else {
			if ( ! preg_match( '/^[a-z0-9_-]{1,80}-[0-9]{1,5}$/D', $widget_id ) ) {
				throw new RuntimeException( 'Widget instance ID is invalid.' );
			}
			$requested_id_base = '';
			$requested_number = 0;
			if ( $restore ) {
				$requested_id_base = isset( $payload['id_base'] ) && is_string( $payload['id_base'] ) ? sanitize_key( $payload['id_base'] ) : '';
				try {
					$requested_number = Input::positive_id( $payload['number'] ?? null );
				} catch ( RuntimeException $error ) {
					throw new RuntimeException( 'Widget restore requires its exact positive instance number.' );
				}
			}
			$id_base = preg_replace( '/-[0-9]{1,5}$/', '', $widget_id );
			$number = (int) substr( $widget_id, strrpos( $widget_id, '-' ) + 1 );
			if ( $restore && ( $requested_id_base !== $id_base || $requested_number !== $number ) ) {
				throw new RuntimeException( 'Widget restore identity does not match its exact instance ID.' );
			}
			$widget = $this->widget_object( $widget_id, $id_base );
			$settings = $widget->get_settings();
		}
		$before = isset( $settings[ $number ] ) && is_array( $settings[ $number ] ) ? $settings[ $number ] : null;
		if ( in_array( $operation, array( 'update', 'delete' ), true ) && null === $before ) {
			throw new RuntimeException( 'Widget instance is not installed.' );
		}
		$layout = wp_get_sidebars_widgets();
		$sidebar = $this->find_sidebar( $widget_id, $layout );
		$position = null === $sidebar ? null : array_search( $widget_id, $layout[ $sidebar ], true );
		$state = array(
			'id_base' => $id_base,
			'number' => $number,
			'widget_id' => $widget_id,
			'instance' => $before,
			'sidebar_id' => $sidebar,
			'position' => false === $position ? null : $position,
		);
		$fingerprint = Fingerprint::make( $state );
		if ( ! empty( $context['expected_prewrite_fingerprint'] )
			&& ( ! is_string( $context['expected_prewrite_fingerprint'] )
				|| ! hash_equals( $context['expected_prewrite_fingerprint'], $fingerprint ) ) ) {
			throw new RuntimeException( 'Widget instance changed after the confirmed preview.' );
		}
		if ( $restore || ( 'delete' === $operation && ! empty( $context['rollback_mode'] ) ) ) {
			if ( ! is_string( $payload['expected_fingerprint'] ?? null ) || ! hash_equals( $fingerprint, $payload['expected_fingerprint'] ) ) {
				throw new RuntimeException( 'Widget instance changed after the original mutation.' );
			}
		}

		$desired = 'delete' === $operation ? null : $instance;
		if ( null !== $desired ) {
			$updated = $widget->update( $desired, $before ?? array() );
			if ( ! is_array( $updated ) ) {
				throw new RuntimeException( 'Registered widget rejected the requested instance data.' );
			}
			$desired = $updated;
		}
		$after_sidebar = null === $desired ? null : $sidebar;
		$after_position = null === $desired ? null : ( false === $position ? null : $position );
		if ( in_array( $operation, array( 'create', 'restore' ), true ) ) {
			$requested_sidebar = isset( $payload['sidebar_id'] ) && is_string( $payload['sidebar_id'] )
				? sanitize_key( $payload['sidebar_id'] ) : '';
			if ( '' !== $requested_sidebar ) {
				global $wp_registered_sidebars;
				if ( ! isset( $wp_registered_sidebars[ $requested_sidebar ] ) && 'wp_inactive_widgets' !== $requested_sidebar ) {
					throw new RuntimeException( 'Widget sidebar is not registered.' );
				}
				$target_widgets = array_values( array_diff( (array) ( $layout[ $requested_sidebar ] ?? array() ), array( $widget_id ) ) );
				try {
					$requested_position = isset( $payload['position'] ) ? Input::non_negative_id( $payload['position'] ) : count( $target_widgets );
				} catch ( RuntimeException $error ) {
					throw new RuntimeException( 'Widget position must be a non-negative integer.' );
				}
				$after_sidebar = $requested_sidebar;
				$after_position = min( count( $target_widgets ), $requested_position );
			} else {
				$after_sidebar = null;
				$after_position = null;
			}
		}
		$after_state = array(
			'id_base' => $id_base,
			'number' => $number,
			'widget_id' => $widget_id,
			'instance' => $desired,
			'sidebar_id' => $after_sidebar,
			'position' => $after_position,
		);
		$rollback = 'create' === $operation
			? array( 'action' => 'widget.instance', 'payload' => array( 'operation' => 'delete', 'widget_id' => $widget_id, 'expected_fingerprint' => Fingerprint::make( $after_state ) ) )
			: ( 'delete' === $operation || 'update' === $operation
				? array( 'action' => 'widget.instance', 'payload' => array(
					'operation' => 'restore',
					'widget_id' => $widget_id,
					'id_base' => $id_base,
					'number' => $number,
					'instance' => $before,
					'sidebar_id' => $sidebar,
					'position' => false === $position ? null : $position,
					'expected_fingerprint' => Fingerprint::make( $after_state ),
				) )
				: null );
		$result = array(
			'widget_id' => $widget_id,
			'before' => $state,
			'after' => $after_state,
			'_current_fingerprint' => $fingerprint,
			'_rollback' => $rollback,
		);
		if ( ! empty( $context['dry_run'] ) ) {
			$result['would_' . $operation] = true;
			return $result;
		}
		try {
			if ( null === $desired ) {
				unset( $settings[ $number ] );
				$widget->save_settings( $settings );
				$this->remove_widget( $widget_id );
				if ( function_exists( 'wp_unregister_sidebar_widget' ) ) {
					wp_unregister_sidebar_widget( $widget_id );
				}
			} else {
				$settings[ $number ] = $desired;
				$widget->save_settings( $settings );
				$widget->number = $number;
				$widget->id = $widget_id;
				$widget->_register_one( $number );
				if ( in_array( $operation, array( 'create', 'restore' ), true ) ) {
					$this->place_widget( $widget_id, (string) ( $payload['sidebar_id'] ?? '' ), isset( $payload['position'] ) ? (int) $payload['position'] : null );
				}
			}
			$settings_after = $widget->get_settings();
			if ( $settings_after !== $settings ) {
				throw new RuntimeException( 'Widget instance settings did not persist.' );
			}
			$observed_sidebar = null === $desired ? null : $this->find_sidebar( $widget_id, wp_get_sidebars_widgets() );
			$observed_position = null === $desired ? null : $this->find_position( $widget_id, wp_get_sidebars_widgets() );
			$observed = array(
				'id_base' => $id_base,
				'number' => $number,
				'widget_id' => $widget_id,
				'instance' => $desired,
				'sidebar_id' => $observed_sidebar,
				'position' => $observed_position,
			);
			if ( $observed !== $after_state ) {
				throw new RuntimeException( 'Widget instance placement readback failed.' );
			}
		} catch ( \Throwable $error ) {
			try {
				$widget->save_settings( $settings );
				if ( null !== $before ) {
					$widget->number = $number;
					$widget->id = $widget_id;
					$widget->_register_one( $number );
				} elseif ( function_exists( 'wp_unregister_sidebar_widget' ) ) {
					wp_unregister_sidebar_widget( $widget_id );
				}
				wp_set_sidebars_widgets( $layout );
				if ( $widget->get_settings() !== $settings || wp_get_sidebars_widgets() !== $layout ) {
					throw new RuntimeException( 'Widget compensation readback failed.' );
				}
			} catch ( \Throwable $restore_error ) {
				throw new RuntimeException( 'Widget mutation failed and automatic restoration could not be verified; manual review required.' );
			}
			throw new RuntimeException( 'Widget mutation failed; the previous instance and placement were restored.' );
		}
		$result['after'] = $observed;
		$result['readback_verified'] = true;
		return $result;
	}

	/**
	 * Find the registered prototype for an exact widget base.
	 *
	 * @param string $id_base Widget type.
	 * @return \\WP_Widget Registered widget prototype.
	 * @throws \\RuntimeException If the widget type is not registered.
	 */
	private function widget_prototype( string $id_base ): \WP_Widget {
		if ( ! preg_match( '/^[a-z0-9_-]{1,80}$/D', $id_base ) ) {
			throw new RuntimeException( 'Widget id_base is invalid.' );
		}
		global $wp_widget_factory;
		foreach ( (array) ( $wp_widget_factory->widgets ?? array() ) as $widget ) {
			if ( $widget instanceof \WP_Widget && $widget->id_base === $id_base ) {
				return clone $widget;
			}
		}
		throw new RuntimeException( 'Widget type is not registered by WordPress.' );
	}

	/**
	 * Find the registered object for an existing widget instance.
	 *
	 * @param string $widget_id Exact instance ID.
	 * @param string $id_base Widget type.
	 * @return \\WP_Widget Existing widget object.
	 */
	private function widget_object( string $widget_id, string $id_base ): \WP_Widget {
		global $wp_registered_widgets;
		$callback = $wp_registered_widgets[ $widget_id ]['callback'] ?? null;
		$widget = is_array( $callback ) && isset( $callback[0] ) && $callback[0] instanceof \WP_Widget ? $callback[0] : null;
		if ( ! $widget || $widget->id_base !== $id_base ) {
			$widget = $this->widget_prototype( $id_base );
			$widget->number = (int) substr( $widget_id, strrpos( $widget_id, '-' ) + 1 );
			$widget->id = $widget_id;
		}
		return $widget;
	}

	/**
	 * Find the sidebar containing a widget ID.
	 *
	 * @param string $widget_id Exact widget instance ID.
	 * @param array  $layout Sidebar layout.
	 * @return string|null Sidebar ID or null when inactive.
	 */
	private function find_sidebar( string $widget_id, array $layout ): ?string {
		foreach ( $layout as $sidebar => $widgets ) {
			if ( is_array( $widgets ) && in_array( $widget_id, $widgets, true ) ) {
				return (string) $sidebar;
			}
		}
		return null;
	}

	/**
	 * Find the current widget position.
	 *
	 * @param string $widget_id Exact widget instance ID.
	 * @param array  $layout Sidebar layout.
	 * @return int|null Zero-based position or null when inactive.
	 */
	private function find_position( string $widget_id, array $layout ): ?int {
		$sidebar = $this->find_sidebar( $widget_id, $layout );
		if ( null === $sidebar ) {
			return null;
		}
		$position = array_search( $widget_id, (array) ( $layout[ $sidebar ] ?? array() ), true );
		return false === $position ? null : (int) $position;
	}

	/**
	 * Place one widget instance in a registered sidebar.
	 *
	 * @param string   $widget_id Exact widget instance ID.
	 * @param string   $sidebar_id Registered sidebar ID.
	 * @param int|null $position Optional zero-based position.
	 * @throws \\RuntimeException If the sidebar or placement is invalid.
	 */
	private function place_widget( string $widget_id, string $sidebar_id, ?int $position ): void {
		if ( '' === $sidebar_id ) {
			return;
		}
		global $wp_registered_sidebars;
		if ( ! isset( $wp_registered_sidebars[ $sidebar_id ] ) && 'wp_inactive_widgets' !== $sidebar_id ) {
			throw new RuntimeException( 'Widget sidebar is not registered.' );
		}
		$layout = wp_get_sidebars_widgets();
		$this->remove_widget( $widget_id );
		$layout = wp_get_sidebars_widgets();
		$items = array_values( (array) ( $layout[ $sidebar_id ] ?? array() ) );
		$at = null === $position ? count( $items ) : max( 0, min( count( $items ), $position ) );
		array_splice( $items, $at, 0, array( $widget_id ) );
		$layout[ $sidebar_id ] = $items;
		wp_set_sidebars_widgets( $layout );
		if ( ! in_array( $widget_id, (array) ( wp_get_sidebars_widgets()[ $sidebar_id ] ?? array() ), true ) ) {
			throw new RuntimeException( 'Widget placement readback failed.' );
		}
	}

	/**
	 * Remove one widget from all sidebars.
	 *
	 * @param string $widget_id Exact widget instance ID.
	 */
	private function remove_widget( string $widget_id ): void {
		$layout = wp_get_sidebars_widgets();
		foreach ( $layout as $sidebar => $widgets ) {
			if ( is_array( $widgets ) ) {
				$layout[ $sidebar ] = array_values( array_diff( $widgets, array( $widget_id ) ) );
			}
		}
		wp_set_sidebars_widgets( $layout );
	}

}
