<?php
/**
 * Registers and handles Elementor Forms connector actions.
 *
 * @package WordPressConnector
 */

declare(strict_types=1);

namespace Webactueel\WordPressConnector\Adapters;

use RuntimeException;
use Throwable;
use Webactueel\WordPressConnector\Runtime\Registry;
use Webactueel\WordPressConnector\Support\ChainedFailure;
use Webactueel\WordPressConnector\Security\Policy;
use Webactueel\WordPressConnector\Support\Fingerprint;

require_once __DIR__ . '/../Support/class-chainedfailure.php';

/**
 * Registers and handles Elementor Forms connector actions.
 */
final class ElementorFormsAdapter {
	private const ATOMIC_CONFIG_KEYS = array(
		'atomic_controls',
		'atomic_props_schema',
		'atomic_style_states',
		'atomic_pseudo_states',
		'dependencies_per_target_mapping',
		'base_styles',
		'version',
		'show_in_panel',
		'default_children',
		'initial_attributes',
		'default_html_tag',
		'meta',
		'allowed_child_types',
	);

	/**
	 * Register the Elementor forms adapter actions and handlers.
	 *
	 * @param Registry $registry Connector action registry.
	 */
	public function register( Registry $registry ): void {
		$registry->register(
			'elementor.form_capabilities',
			array( $this, 'capabilities' ),
			array(
				'description' => 'Inspect target-runtime Elementor V3 Form and V4 Atomic Form schemas without exposing form defaults or site secrets.',
			)
		);
		$registry->register(
			'elementor.form_inspect',
			array( $this, 'inspect' ),
			array(
				'description' => 'Read complete V3 and V4 Elementor form subtrees from one document.',
			)
		);
		$registry->register(
			'elementor.form_upsert',
			array( $this, 'upsert' ),
			array(
				'mutation'    => true,
				'description' => 'Insert or fully replace one V3 Form widget or V4 Atomic Form subtree through the Elementor document API.',
			)
		);
	}

	/**
	 * Report supported Elementor form capabilities.
	 *
	 * @param array $payload Requested action payload.
	 * @param array $context Authorized execution context.
	 *
	 * @return array Result of the operation.
	 */
	public function capabilities( array $payload, array $context ): array {
		// This read is independent of request input; retain the common registry callback signature.
		unset( $payload, $context );

		$environment = $this->environment();
		if ( ! class_exists( 'Elementor\\Plugin' ) ) {
			return array(
				'available'          => false,
				'environment'        => $environment,
				'classic'            => array(
					'available'                 => false,
					'controls'                  => array(),
					'submit_action_choice_keys' => array(),
				),
				'atomic'             => array(
					'available' => false,
					'types'     => array(),
				),
				'recommended_family' => null,
				'schema_fingerprint' => null,
				'warnings'           => array( 'elementor_not_active' ),
			);
		}

		$warnings  = array();
		$elementor = \Elementor\Plugin::$instance;
		$classic   = $this->classic_capabilities( $elementor, $warnings );
		$atomic    = $this->atomic_capabilities( $elementor, $warnings );
		$available = ! empty( $classic['available'] ) || ! empty( $atomic['available'] );

		return array(
			'available'          => $available,
			'environment'        => $environment,
			'classic'            => $classic,
			'atomic'             => $atomic,
			'recommended_family' => ! empty( $atomic['available'] ) ? 'v4' : ( ! empty( $classic['available'] ) ? 'v3' : null ),
			'schema_fingerprint' => Fingerprint::make(
				array(
					'classic' => $classic,
					'atomic'  => $atomic,
				)
			),
			'warnings'           => array_values( array_unique( $warnings ) ),
		);
	}

	/**
	 * Inspect the requested state through the Elementor forms adapter.
	 *
	 * @param array $payload Requested action payload.
	 * @param array $context Authorized execution context.
	 *
	 * @return array Result of the operation.
	 */
	public function inspect( array $payload, array $context = array() ): array {
		// Registry supplies execution context; this read does not consume it.
		unset( $context );

		$post = $this->post( $payload );
		Policy::assertPostReadable( $post );
		$snapshot = $this->snapshot( (int) $post->ID );
		$forms    = array();
		$this->collect_forms( $snapshot['data'], $forms, array(), null );

		return array(
			'post_id'              => (int) $post->ID,
			'forms'                => $forms,
			'form_count'           => count( $forms ),
			'document_fingerprint' => Fingerprint::make( $snapshot ),
		);
	}

	/**
	 * Create or update the requested Elementor form.
	 *
	 * @param array $payload Requested action payload.
	 * @param array $context Authorized execution context.
	 *
	 * @return array Result of the operation.
	 *
	 * @throws \RuntimeException When the guarded operation cannot be completed safely.
	 */
	public function upsert( array $payload, array $context ): array {
		$post   = $this->post( $payload );
		$before = $this->snapshot( (int) $post->ID );
		$data   = $before['data'];

		if ( ! isset( $payload['form'] ) || ! is_array( $payload['form'] ) ) {
			throw new RuntimeException( 'form is required and must contain one complete Elementor form JSON element.' );
		}

		$form   = $payload['form'];
		$family = $this->form_family( $form );
		if ( null === $family ) {
			throw new RuntimeException( 'form must be a V3 widgetType=form element or a V4 elType=e-form element.' );
		}

		$requested_family = isset( $payload['family'] ) ? strtolower( (string) $payload['family'] ) : 'auto';
		if ( ! in_array( $requested_family, array( 'auto', 'v3', 'v4' ), true ) ) {
			throw new RuntimeException( 'family must be auto, v3 or v4.' );
		}
		if ( 'auto' !== $requested_family && $requested_family !== $family ) {
			throw new RuntimeException( 'Requested form family does not match the supplied form JSON.' );
		}

		$capabilities                = $this->capabilities( array(), array() );
		$expected_schema_fingerprint = isset( $payload['expected_schema_fingerprint'] ) ? (string) $payload['expected_schema_fingerprint'] : '';
		if ( '' !== $expected_schema_fingerprint && ! hash_equals( (string) $capabilities['schema_fingerprint'], $expected_schema_fingerprint ) ) {
			throw new RuntimeException( 'Elementor form schema fingerprint changed; refresh form capabilities before writing.' );
		}

		$this->validate_form( $form, $family, $capabilities );
		$form_id           = (string) $form['id'];
		$existing          = $this->find_element_copy( $data, $form_id );
		$existing_family   = is_array( $existing ) ? $this->form_family( $existing ) : null;
		$parent_element_id = isset( $payload['parent_element_id'] ) ? (string) $payload['parent_element_id'] : '';
		$position          = array_key_exists( 'position', $payload ) ? (int) $payload['position'] : null;
		$operation         = 'insert';
		$before_form       = null;

		if ( is_array( $existing ) ) {
			if ( null === $existing_family ) {
				throw new RuntimeException( 'The supplied form id already belongs to a non-form Elementor element.' );
			}
			if ( $existing_family !== $family && empty( $payload['allow_family_change'] ) ) {
				throw new RuntimeException( 'Changing an existing form between V3 and V4 requires allow_family_change=true.' );
			}
			if ( '' !== $parent_element_id || null !== $position ) {
				throw new RuntimeException( 'parent_element_id and position are only valid when inserting a new form id.' );
			}
			$before_form = $existing;
			if ( ! $this->replace_element_by_id( $data, $form_id, $form ) ) {
				throw new RuntimeException( 'Unable to replace the existing Elementor form.' );
			}
			$operation = 'replace';
		} else {
			if ( 'v3' === $family && '' === $parent_element_id ) {
				throw new RuntimeException( 'A new V3 Form widget requires parent_element_id so it is inserted into an existing Elementor layout element.' );
			}
			if ( '' !== $parent_element_id ) {
				if ( ! $this->insert_into_parent( $data, $parent_element_id, $form, $position ) ) {
					throw new RuntimeException( 'parent_element_id was not found in the Elementor document.' );
				}
			} else {
				$this->insert_at( $data, $form, $position );
			}
		}

		$this->assert_unique_element_ids( $data );
		$this->assert_no_nested_forms( $data );

		$result = array(
			'post_id'              => (int) $post->ID,
			'operation'            => $operation,
			'family'               => $family,
			'form_id'              => $form_id,
			'parent_element_id'    => '' !== $parent_element_id ? $parent_element_id : null,
			'position'             => $position,
			'before_form'          => $before_form,
			'after_form'           => $form,
			'schema_fingerprint'   => $capabilities['schema_fingerprint'],
			'_current_fingerprint' => Fingerprint::make( $before ),
		);

		$result['_rollback'] = array(
			'action'  => 'elementor.replace_document',
			'payload' => array(
				'id'            => (int) $post->ID,
				'data'          => $before['data'],
				'edit_mode'     => $before['edit_mode'],
				'template_type' => $before['template_type'],
				'page_settings' => $before['page_settings'],
				'conditions'    => $before['conditions'],
			),
		);
		if ( ! empty( $context['dry_run'] ) ) {
			return $result;
		}

		try {
			$this->save_document( (int) $post->ID, $data, $before['page_settings'] );
			$this->clear_cache();
			$after    = $this->snapshot( (int) $post->ID );
			$readback = $this->find_element_copy( $after['data'], $form_id );
			if ( ! is_array( $readback ) || ! hash_equals( Fingerprint::make( $form ), Fingerprint::make( $readback ) ) ) {
				throw new RuntimeException( 'Elementor form readback verification failed.' );
			}
			$this->assert_unique_element_ids( $after['data'] );
			$this->assert_no_nested_forms( $after['data'] );
		} catch ( Throwable $error ) {
			try {
				$this->restore_snapshot( $before );
			} catch ( Throwable $rollback_error ) {
				$failure = ChainedFailure::create(
					'Elementor form mutation failed and automatic rollback also failed. Manual recovery is required.',
					$error
				);
				throw $failure;
			}
			$failure = ChainedFailure::create( 'Elementor form mutation failed; previous document restored: ' . $error->getMessage(), $error );
			throw $failure;
		}

		$result['after_form']           = $readback;
		$result['document_fingerprint'] = Fingerprint::make( $after );
		$result['readback_verified']    = true;
		return $result;
	}

	/**
	 * Process the environment operation in the Elementor forms adapter.
	 *
	 * @return array Result of the operation.
	 */
	private function environment(): array {
		return array(
			'elementor'     => defined( 'ELEMENTOR_VERSION' ) ? ELEMENTOR_VERSION : null,
			'elementor_pro' => defined( 'ELEMENTOR_PRO_VERSION' ) ? ELEMENTOR_PRO_VERSION : null,
			'theme'         => function_exists( 'wp_get_theme' ) ? (string) wp_get_theme()->get( 'Name' ) : null,
			'theme_version' => function_exists( 'wp_get_theme' ) ? (string) wp_get_theme()->get( 'Version' ) : null,
		);
	}

	/**
	 * Process the classic capabilities operation in the Elementor forms adapter.
	 *
	 * @param object $elementor Value used by this operation.
	 * @param array  $warnings Value updated by reference.
	 *
	 * @return array Result of the operation.
	 */
	private function classic_capabilities( object $elementor, array &$warnings ): array {
		$widgets = $this->manager_types( $elementor, 'widgets_manager', 'get_widget_types', $warnings, 'classic_widgets' );
		if ( ! isset( $widgets['form'] ) || ! is_object( $widgets['form'] ) ) {
			return array(
				'available'                 => false,
				'widget_type'               => 'form',
				'controls'                  => array(),
				'field_type_choice_keys'    => array(),
				'submit_action_choice_keys' => array(),
			);
		}

		$controls       = $this->collect_control_schema( $widgets['form'], $warnings );
		$field_types    = isset( $controls['form_fields']['fields']['field_type']['choice_keys'] )
			? $controls['form_fields']['fields']['field_type']['choice_keys']
			: array();
		$submit_actions = isset( $controls['submit_actions']['choice_keys'] ) ? $controls['submit_actions']['choice_keys'] : array();

		return array(
			'available'                 => true,
			'widget_type'               => 'form',
			'class'                     => get_class( $widgets['form'] ),
			'controls'                  => $controls,
			'field_type_choice_keys'    => $field_types,
			'submit_action_choice_keys' => $submit_actions,
		);
	}

	/**
	 * Process the atomic capabilities operation in the Elementor forms adapter.
	 *
	 * @param object $elementor Value used by this operation.
	 * @param array  $warnings Value updated by reference.
	 *
	 * @return array Result of the operation.
	 */
	private function atomic_capabilities( object $elementor, array &$warnings ): array {
		$components = $this->all_registered_components( $elementor, $warnings );
		$types      = array();
		foreach ( $components as $name => $component ) {
			if ( 'e-form' !== $name && 0 !== strpos( $name, 'e-form-' ) ) {
				continue;
			}
			$types[ $name ] = array(
				'class'  => get_class( $component ),
				'config' => $this->collect_atomic_config( $component, $warnings, $name ),
			);
		}
		ksort( $types, SORT_STRING );

		$form_available = isset( $types['e-form'] );
		$form_config    = $form_available ? $types['e-form']['config'] : array();
		$props          = isset( $form_config['atomic_props_schema'] ) && is_array( $form_config['atomic_props_schema'] )
			? array_keys( $form_config['atomic_props_schema'] )
			: array();
		sort( $props, SORT_STRING );

		return array(
			'available'            => $form_available,
			'root_type'            => 'e-form',
			'types'                => $types,
			'root_setting_keys'    => $props,
			'required_descendants' => array( 'e-form-submit-button', 'e-form-success-message', 'e-form-error-message' ),
		);
	}

	/**
	 * Collect control schema in the Elementor forms adapter.
	 *
	 * @param object $component Value used by this operation.
	 * @param array  $warnings Value updated by reference.
	 *
	 * @return array Result of the operation.
	 */
	private function collect_control_schema( object $component, array &$warnings ): array {
		if ( ! method_exists( $component, 'get_controls' ) ) {
			return array();
		}
		try {
			$raw = (array) $component->get_controls();
		} catch ( Throwable $error ) {
			$warnings[] = 'form_controls_inventory_failed';
			return array();
		}

		$result = array();
		foreach ( $raw as $name => $control ) {
			if ( is_array( $control ) ) {
				$result[ (string) $name ] = $this->control_record( (string) $name, $control );
			}
		}
		ksort( $result, SORT_STRING );
		return $result;
	}

	/**
	 * Process the control record operation in the Elementor forms adapter.
	 *
	 * @param string $name Value used by this operation.
	 * @param array  $control Value used by this operation.
	 *
	 * @return array Result of the operation.
	 */
	private function control_record( string $name, array $control ): array {
		$record = array(
			'name'           => $name,
			'type'           => isset( $control['type'] ) && is_scalar( $control['type'] ) ? (string) $control['type'] : null,
			'responsive'     => ! empty( $control['responsive'] ) || ! empty( $control['is_responsive'] ),
			'dynamic_active' => ! empty( $control['dynamic']['active'] ),
		);
		if ( isset( $control['responsive']['devices'] ) && is_array( $control['responsive']['devices'] ) ) {
			$record['responsive_devices'] = array_values( array_filter( array_map( 'strval', $control['responsive']['devices'] ) ) );
		}
		if ( isset( $control['options'] ) && is_array( $control['options'] ) ) {
			$record['choice_keys'] = array_slice( array_map( 'strval', array_keys( $control['options'] ) ), 0, 250 );
		}
		if ( isset( $control['fields'] ) && is_array( $control['fields'] ) ) {
			$record['fields'] = array();
			foreach ( $control['fields'] as $field_name => $field ) {
				if ( ! is_array( $field ) ) {
					continue;
				}
				$key                      = isset( $field['name'] ) && is_scalar( $field['name'] ) ? (string) $field['name'] : (string) $field_name;
				$record['fields'][ $key ] = $this->control_record( $key, $field );
			}
			ksort( $record['fields'], SORT_STRING );
		}
		return $record;
	}

	/**
	 * Collect atomic config in the Elementor forms adapter.
	 *
	 * @param object $component Value used by this operation.
	 * @param array  $warnings Value updated by reference.
	 * @param string $name Value used by this operation.
	 *
	 * @return array Result of the operation.
	 */
	private function collect_atomic_config( object $component, array &$warnings, string $name ): array {
		if ( ! method_exists( $component, 'get_config' ) ) {
			return array();
		}
		try {
			$config = (array) $component->get_config();
		} catch ( Throwable $error ) {
			$warnings[] = 'atomic_form_config_failed:' . sanitize_key( $name );
			return array();
		}

		$result = array();
		foreach ( self::ATOMIC_CONFIG_KEYS as $key ) {
			if ( ! array_key_exists( $key, $config ) ) {
				continue;
			}
			$normalized = $this->normalize_json_value( $config[ $key ] );
			if ( null !== $normalized ) {
				$result[ $key ] = $this->redact_secrets( $normalized );
			}
		}
		return $result;
	}

	/**
	 * Process the manager types operation in the Elementor forms adapter.
	 *
	 * @param object $elementor Value used by this operation.
	 * @param string $manager_name Value used by this operation.
	 * @param string $method Value used by this operation.
	 * @param array  $warnings Value updated by reference.
	 * @param string $warning_prefix Value used by this operation.
	 *
	 * @return array Result of the operation.
	 */
	private function manager_types( object $elementor, string $manager_name, string $method, array &$warnings, string $warning_prefix ): array {
		if ( ! isset( $elementor->{$manager_name} ) || ! is_object( $elementor->{$manager_name} ) || ! method_exists( $elementor->{$manager_name}, $method ) ) {
			return array();
		}
		try {
			return (array) $elementor->{$manager_name}->{$method}();
		} catch ( Throwable $error ) {
			$warnings[] = $warning_prefix . '_inventory_failed';
			return array();
		}
	}

	/**
	 * Process the all registered components operation in the Elementor forms adapter.
	 *
	 * @param object $elementor Value used by this operation.
	 * @param array  $warnings Value updated by reference.
	 *
	 * @return array Result of the operation.
	 */
	private function all_registered_components( object $elementor, array &$warnings ): array {
		$result = array();
		foreach ( array(
			array( 'elements_manager', 'get_element_types', 'atomic_elements' ),
			array( 'widgets_manager', 'get_widget_types', 'widgets' ),
		) as $source ) {
			$types = $this->manager_types( $elementor, $source[0], $source[1], $warnings, $source[2] );
			foreach ( $types as $name => $component ) {
				if ( is_object( $component ) ) {
					$result[ (string) $name ] = $component;
				}
			}
		}
		ksort( $result, SORT_STRING );
		return $result;
	}

	/**
	 * Validate form in the Elementor forms adapter.
	 *
	 * @param array  $form Value used by this operation.
	 * @param string $family Value used by this operation.
	 * @param array  $capabilities Value used by this operation.
	 *
	 * @throws \RuntimeException When the guarded operation cannot be completed safely.
	 */
	private function validate_form( array $form, string $family, array $capabilities ): void {
		$this->assert_element_id( $form, 'form' );
		if ( ! array_key_exists( 'settings', $form ) || ! is_array( $form['settings'] ) ) {
			throw new RuntimeException( 'Form settings must be an array/object.' );
		}
		if ( ! array_key_exists( 'elements', $form ) || ! is_array( $form['elements'] ) ) {
			throw new RuntimeException( 'Form elements must be an array.' );
		}

		if ( 'v3' === $family ) {
			if ( empty( $capabilities['classic']['available'] ) ) {
				throw new RuntimeException( 'The V3 Elementor Form widget is not registered in the target runtime.' );
			}
			$this->validate_classic_form( $form, $capabilities['classic'] );
		} else {
			if ( empty( $capabilities['atomic']['available'] ) ) {
				throw new RuntimeException( 'The V4 Atomic Form element is not registered in the target runtime.' );
			}
			$this->validate_atomic_form( $form, $capabilities['atomic'] );
		}

		$ids = array();
		$this->collect_element_ids( $form, $ids, 'form' );
	}

	/**
	 * Validate classic form in the Elementor forms adapter.
	 *
	 * @param array $form Value used by this operation.
	 * @param array $capabilities Value used by this operation.
	 *
	 * @throws \RuntimeException When the guarded operation cannot be completed safely.
	 */
	private function validate_classic_form( array $form, array $capabilities ): void {
		if ( 'widget' !== (string) ( $form['elType'] ?? '' ) || 'form' !== (string) ( $form['widgetType'] ?? '' ) ) {
			throw new RuntimeException( 'V3 forms must use elType=widget and widgetType=form.' );
		}
		if ( ! empty( $form['elements'] ) ) {
			throw new RuntimeException( 'V3 Form widgets are leaf widgets; form fields belong in settings.form_fields.' );
		}

		$settings = $form['settings'];
		if ( isset( $settings['form_fields'] ) ) {
			if ( ! is_array( $settings['form_fields'] ) ) {
				throw new RuntimeException( 'V3 settings.form_fields must be an array.' );
			}
			$seen_ids        = array();
			$seen_custom_ids = array();
			foreach ( $settings['form_fields'] as $field ) {
				if ( ! is_array( $field ) ) {
					throw new RuntimeException( 'Each V3 form field must be an object/array.' );
				}
				if ( isset( $field['_id'] ) && ! is_scalar( $field['_id'] ) ) {
					throw new RuntimeException( 'V3 form field _id must be scalar.' );
				}
				$id = isset( $field['_id'] ) ? (string) $field['_id'] : '';
				if ( '' !== $id ) {
					if ( isset( $seen_ids[ $id ] ) ) {
						throw new RuntimeException( 'Duplicate V3 form field _id.' );
					}
					$seen_ids[ $id ] = true;
				}
				if ( isset( $field['custom_id'] ) && ! is_scalar( $field['custom_id'] ) ) {
					throw new RuntimeException( 'V3 form field custom_id must be scalar.' );
				}
				$custom_id = isset( $field['custom_id'] ) ? (string) $field['custom_id'] : '';
				if ( '' !== $custom_id ) {
					if ( isset( $seen_custom_ids[ $custom_id ] ) ) {
						throw new RuntimeException( 'Duplicate V3 form field custom_id.' );
					}
					$seen_custom_ids[ $custom_id ] = true;
				}
			}
		}

		if ( isset( $settings['submit_actions'] ) ) {
			if ( ! is_array( $settings['submit_actions'] ) ) {
				throw new RuntimeException( 'V3 settings.submit_actions must be an array.' );
			}
			$available = isset( $capabilities['submit_action_choice_keys'] ) && is_array( $capabilities['submit_action_choice_keys'] )
				? $capabilities['submit_action_choice_keys']
				: array();
			if ( ! empty( $settings['submit_actions'] ) && empty( $available ) ) {
				throw new RuntimeException( 'V3 submit actions cannot be validated against the target runtime.' );
			}
			foreach ( $settings['submit_actions'] as $action ) {
				if ( ! is_scalar( $action ) || ! in_array( (string) $action, $available, true ) ) {
					throw new RuntimeException( 'V3 submit action is not registered in the target runtime.' );
				}
			}
		}
	}

	/**
	 * Validate atomic form in the Elementor forms adapter.
	 *
	 * @param array $form Value used by this operation.
	 * @param array $capabilities Value used by this operation.
	 *
	 * @throws \RuntimeException When the guarded operation cannot be completed safely.
	 */
	private function validate_atomic_form( array $form, array $capabilities ): void {
		if ( 'e-form' !== (string) ( $form['elType'] ?? '' ) ) {
			throw new RuntimeException( 'V4 Atomic forms must use elType=e-form.' );
		}
		$registered_types = $this->registered_type_names();
		$counts           = array();
		$this->validate_atomic_node( $form, $registered_types, $counts, true );

		foreach ( array( 'e-form-success-message', 'e-form-error-message' ) as $required ) {
			if ( empty( $counts[ $required ] ) ) {
				throw new RuntimeException( 'V4 Atomic Form is missing required descendant: ' . esc_html( $required ) );
			}
		}
		$submit_count = isset( $counts['e-form-submit-button'] ) ? (int) $counts['e-form-submit-button'] : 0;
		if ( 1 !== $submit_count ) {
			throw new RuntimeException( 'V4 Atomic Form must contain exactly one e-form-submit-button.' );
		}
		foreach ( array( 'e-form-success-message', 'e-form-error-message' ) as $message_type ) {
			$this->assert_message_has_paragraph( $form, $message_type );
		}
		if ( ! isset( $capabilities['types']['e-form'] ) ) {
			throw new RuntimeException( 'V4 Atomic Form root is not available in the target form capability inventory.' );
		}
	}

	/**
	 * Validate atomic node in the Elementor forms adapter.
	 *
	 * @param array $node Value used by this operation.
	 * @param array $registered Value used by this operation.
	 * @param array $counts Value updated by reference.
	 * @param bool  $root Value used by this operation.
	 *
	 * @throws \RuntimeException When the guarded operation cannot be completed safely.
	 */
	private function validate_atomic_node( array $node, array $registered, array &$counts, bool $root ): void {
		$this->assert_element_id( $node, $root ? 'atomic form' : 'atomic form child' );
		$type = isset( $node['elType'] ) && is_scalar( $node['elType'] ) ? (string) $node['elType'] : '';
		if ( '' === $type || 0 !== strpos( $type, 'e-' ) ) {
			throw new RuntimeException( 'V4 Atomic Form descendants must use registered Atomic e-* element types.' );
		}
		if ( ! $root && 'e-form' === $type ) {
			throw new RuntimeException( 'V4 Atomic Forms cannot be nested inside another e-form.' );
		}
		if ( ! in_array( $type, $registered, true ) ) {
			throw new RuntimeException( 'Atomic element type is not registered in the target runtime.' );
		}
		$counts[ $type ] = isset( $counts[ $type ] ) ? $counts[ $type ] + 1 : 1;

		if ( ! isset( $node['version'] ) || ! is_scalar( $node['version'] ) || '' === (string) $node['version'] ) {
			throw new RuntimeException( 'Atomic element is missing its schema version.' );
		}
		foreach ( array( 'settings', 'editor_settings', 'styles', 'elements' ) as $key ) {
			if ( ! array_key_exists( $key, $node ) || ! is_array( $node[ $key ] ) ) {
				throw new RuntimeException( 'Atomic element ' . esc_html( $type ) . ' must contain array/object key: ' . esc_html( $key ) );
			}
		}
		if ( array_key_exists( 'interactions', $node ) && ! is_array( $node['interactions'] ) ) {
			throw new RuntimeException( 'Atomic element interactions must be an array/object when present.' );
		}
		$this->validate_atomic_settings( $node['settings'] );

		foreach ( $node['elements'] as $child ) {
			if ( ! is_array( $child ) ) {
				throw new RuntimeException( 'Atomic form child entries must be objects/arrays.' );
			}
			$this->validate_atomic_node( $child, $registered, $counts, false );
		}
	}

	/**
	 * Validate atomic settings in the Elementor forms adapter.
	 *
	 * @param array $settings Value used by this operation.
	 *
	 * @throws \RuntimeException When the guarded operation cannot be completed safely.
	 */
	private function validate_atomic_settings( array $settings ): void {
		foreach ( $settings as $value ) {
			if ( ! is_array( $value ) ) {
				throw new RuntimeException( 'Atomic setting must be a typed prop object.' );
			}
			$is_typed = isset( $value['$$type'] ) && is_string( $value['$$type'] ) && array_key_exists( 'value', $value );
			$is_multi = ! empty( $value['$$multi-props'] ) && array_key_exists( 'value', $value );
			if ( ! $is_typed && ! $is_multi ) {
				throw new RuntimeException( 'Atomic setting is missing $$type/value metadata.' );
			}
		}
	}

	/**
	 * Ensure message has paragraph in the Elementor forms adapter.
	 *
	 * @param array  $form Value used by this operation.
	 * @param string $message_type Requested type.
	 *
	 * @throws \RuntimeException When the guarded operation cannot be completed safely.
	 */
	private function assert_message_has_paragraph( array $form, string $message_type ): void {
		$message = $this->find_first_by_type( $form, $message_type );
		if ( ! is_array( $message ) ) {
			throw new RuntimeException( 'V4 Atomic Form is missing ' . esc_html( $message_type ) . '.' );
		}
		foreach ( $message['elements'] as $child ) {
			if ( is_array( $child ) && 'e-paragraph' === (string) ( $child['elType'] ?? '' ) ) {
				return;
			}
		}
		throw new RuntimeException( esc_html( $message_type ) . ' must contain an e-paragraph child.' );
	}

	/**
	 * Process the registered type names operation in the Elementor forms adapter.
	 *
	 * @return array Result of the operation.
	 */
	private function registered_type_names(): array {
		if ( ! class_exists( 'Elementor\\Plugin' ) ) {
			return array();
		}
		$warnings = array();
		return array_keys( $this->all_registered_components( \Elementor\Plugin::$instance, $warnings ) );
	}

	/**
	 * Process the form family operation in the Elementor forms adapter.
	 *
	 * @param array $element Value used by this operation.
	 *
	 * @return string|null Result of the operation.
	 */
	private function form_family( array $element ): ?string {
		$el_type     = isset( $element['elType'] ) ? (string) $element['elType'] : '';
		$widget_type = isset( $element['widgetType'] ) ? (string) $element['widgetType'] : '';
		if ( 'widget' === $el_type && 'form' === $widget_type ) {
			return 'v3';
		}
		if ( 'e-form' === $el_type || 'e-form' === $widget_type ) {
			return 'v4';
		}
		return null;
	}

	/**
	 * Collect forms in the Elementor forms adapter.
	 *
	 * @param array       $elements Value used by this operation.
	 * @param array       $forms Value updated by reference.
	 * @param array       $path Value used by this operation.
	 * @param string|null $parent_id Identifier of the requested object.
	 */
	private function collect_forms( array $elements, array &$forms, array $path, ?string $parent_id ): void {
		foreach ( $elements as $index => $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}
			$element_path = array_merge( $path, array( (int) $index ) );
			$family       = $this->form_family( $element );
			if ( null !== $family ) {
				$forms[] = array(
					'id'                => isset( $element['id'] ) ? (string) $element['id'] : '',
					'family'            => $family,
					'parent_element_id' => $parent_id,
					'path'              => $element_path,
					'form'              => $element,
				);
			}
			if ( isset( $element['elements'] ) && is_array( $element['elements'] ) ) {
				$this->collect_forms(
					$element['elements'],
					$forms,
					array_merge( $element_path, array( 'elements' ) ),
					isset( $element['id'] ) ? (string) $element['id'] : $parent_id
				);
			}
		}
	}

	/**
	 * Find element copy in the Elementor forms adapter.
	 *
	 * @param array  $elements Value used by this operation.
	 * @param string $id Identifier of the requested object.
	 *
	 * @return array|null Result of the operation.
	 */
	private function find_element_copy( array $elements, string $id ): ?array {
		foreach ( $elements as $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}
			if ( isset( $element['id'] ) && hash_equals( (string) $element['id'], $id ) ) {
				return $element;
			}
			if ( isset( $element['elements'] ) && is_array( $element['elements'] ) ) {
				$found = $this->find_element_copy( $element['elements'], $id );
				if ( is_array( $found ) ) {
					return $found;
				}
			}
		}
		return null;
	}

	/**
	 * Process the replace element by id operation in the Elementor forms adapter.
	 *
	 * @param array  $elements Value updated by reference.
	 * @param string $id Identifier of the requested object.
	 * @param array  $replacement Value used by this operation.
	 *
	 * @return bool Result of the operation.
	 */
	private function replace_element_by_id( array &$elements, string $id, array $replacement ): bool {
		foreach ( $elements as $index => &$element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}
			if ( isset( $element['id'] ) && hash_equals( (string) $element['id'], $id ) ) {
				$elements[ $index ] = $replacement;
				unset( $element );
				return true;
			}
			if ( isset( $element['elements'] ) && is_array( $element['elements'] ) && $this->replace_element_by_id( $element['elements'], $id, $replacement ) ) {
				unset( $element );
				return true;
			}
		}
		unset( $element );
		return false;
	}

	/**
	 * Process the insert into parent operation in the Elementor forms adapter.
	 *
	 * @param array    $elements Value updated by reference.
	 * @param string   $parent_id Identifier of the requested object.
	 * @param array    $form Value used by this operation.
	 * @param int|null $position Value used by this operation.
	 *
	 * @return bool Result of the operation.
	 *
	 * @throws \RuntimeException When the guarded operation cannot be completed safely.
	 */
	private function insert_into_parent( array &$elements, string $parent_id, array $form, ?int $position ): bool {
		foreach ( $elements as &$element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}
			if ( isset( $element['id'] ) && hash_equals( (string) $element['id'], $parent_id ) ) {
				if ( ! isset( $element['elements'] ) || ! is_array( $element['elements'] ) ) {
					throw new RuntimeException( 'Target parent cannot contain Elementor child elements.' );
				}
				$this->insert_at( $element['elements'], $form, $position );
				unset( $element );
				return true;
			}
			if ( isset( $element['elements'] ) && is_array( $element['elements'] ) && $this->insert_into_parent( $element['elements'], $parent_id, $form, $position ) ) {
				unset( $element );
				return true;
			}
		}
		unset( $element );
		return false;
	}

	/**
	 * Process the insert at operation in the Elementor forms adapter.
	 *
	 * @param array    $elements Value updated by reference.
	 * @param array    $form Value used by this operation.
	 * @param int|null $position Value used by this operation.
	 *
	 * @throws \RuntimeException When the guarded operation cannot be completed safely.
	 */
	private function insert_at( array &$elements, array $form, ?int $position ): void {
		if ( null === $position ) {
			$elements[] = $form;
			return;
		}
		if ( $position < 0 || $position > count( $elements ) ) {
			throw new RuntimeException( 'position is outside the valid child range.' );
		}
		array_splice( $elements, $position, 0, array( $form ) );
	}

	/**
	 * Ensure unique element ids in the Elementor forms adapter.
	 *
	 * @param array $elements Value used by this operation.
	 */
	private function assert_unique_element_ids( array $elements ): void {
		$ids = array();
		foreach ( $elements as $element ) {
			if ( is_array( $element ) ) {
				$this->collect_element_ids( $element, $ids, 'document' );
			}
		}
	}

	/**
	 * Collect element ids in the Elementor forms adapter.
	 *
	 * @param array  $element Value used by this operation.
	 * @param array  $ids Value updated by reference.
	 * @param string $context Authorized execution context.
	 *
	 * @throws \RuntimeException When the guarded operation cannot be completed safely.
	 */
	private function collect_element_ids( array $element, array &$ids, string $context ): void {
		$this->assert_element_id( $element, $context );
		$id = (string) $element['id'];
		if ( isset( $ids[ $id ] ) ) {
			throw new RuntimeException( 'Duplicate Elementor element id.' );
		}
		$ids[ $id ] = true;
		if ( isset( $element['elements'] ) && is_array( $element['elements'] ) ) {
			foreach ( $element['elements'] as $child ) {
				if ( is_array( $child ) ) {
					$this->collect_element_ids( $child, $ids, $context );
				}
			}
		}
	}

	/**
	 * Ensure no nested forms in the Elementor forms adapter.
	 *
	 * @param array $elements Value used by this operation.
	 * @param bool  $inside_form Value used by this operation.
	 *
	 * @throws \RuntimeException When the guarded operation cannot be completed safely.
	 */
	private function assert_no_nested_forms( array $elements, bool $inside_form = false ): void {
		foreach ( $elements as $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}
			$is_form = null !== $this->form_family( $element );
			if ( $inside_form && $is_form ) {
				throw new RuntimeException( 'Elementor forms cannot be nested inside another form.' );
			}
			if ( isset( $element['elements'] ) && is_array( $element['elements'] ) ) {
				$this->assert_no_nested_forms( $element['elements'], $inside_form || $is_form );
			}
		}
	}

	/**
	 * Ensure element id in the Elementor forms adapter.
	 *
	 * @param array  $element Value used by this operation.
	 * @param string $context Authorized execution context.
	 *
	 * @throws \RuntimeException When the guarded operation cannot be completed safely.
	 */
	private function assert_element_id( array $element, string $context ): void {
		$id = isset( $element['id'] ) && is_scalar( $element['id'] ) ? (string) $element['id'] : '';
		if ( '' === $id || ! preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $id ) ) {
			throw new RuntimeException( 'Invalid or missing Elementor element id in ' . esc_html( $context ) . '.' );
		}
	}

	/**
	 * Find first by type in the Elementor forms adapter.
	 *
	 * @param array  $node Value used by this operation.
	 * @param string $type Requested type.
	 *
	 * @return array|null Result of the operation.
	 */
	private function find_first_by_type( array $node, string $type ): ?array {
		if ( isset( $node['elType'] ) && $type === (string) $node['elType'] ) {
			return $node;
		}
		if ( isset( $node['elements'] ) && is_array( $node['elements'] ) ) {
			foreach ( $node['elements'] as $child ) {
				if ( is_array( $child ) ) {
					$found = $this->find_first_by_type( $child, $type );
					if ( is_array( $found ) ) {
						return $found;
					}
				}
			}
		}
		return null;
	}

	/**
	 * Process the post operation in the Elementor forms adapter.
	 *
	 * @param array $payload Requested action payload.
	 *
	 * @return \WP_Post Result of the operation.
	 *
	 * @throws \RuntimeException When the guarded operation cannot be completed safely.
	 */
	private function post( array $payload ): \WP_Post {
		$post = get_post( isset( $payload['id'] ) ? (int) $payload['id'] : 0 );
		if ( ! $post instanceof \WP_Post ) {
			throw new RuntimeException( 'Post not found.' );
		}
		Policy::assertReadablePostType( (string) $post->post_type );
		return $post;
	}

	/**
	 * Process the snapshot operation in the Elementor forms adapter.
	 *
	 * @param int $post_id Identifier of the requested object.
	 *
	 * @return array Result of the operation.
	 */
	private function snapshot( int $post_id ): array {
		$document = $this->document_or_null( $post_id );
		if ( $document ) {
			$data          = method_exists( $document, 'get_elements_data' ) ? $document->get_elements_data() : array();
			$page_settings = method_exists( $document, 'get_db_document_settings' ) ? $document->get_db_document_settings() : array();
			return array(
				'post_id'       => $post_id,
				'data'          => is_array( $data ) ? $data : array(),
				'page_settings' => is_array( $page_settings ) ? $page_settings : array(),
			);
		}
		$raw  = get_post_meta( $post_id, '_elementor_data', true );
		$data = is_array( $raw ) ? $raw : json_decode( (string) $raw, true );
		return array(
			'post_id'       => $post_id,
			'data'          => is_array( $data ) ? $data : array(),
			'page_settings' => $this->normalize_meta_array( get_post_meta( $post_id, '_elementor_page_settings', true ) ),
		);
	}

	/**
	 * Process the document or null operation in the Elementor forms adapter.
	 *
	 * @param int $post_id Identifier of the requested object.
	 *
	 * @return object|null Result of the operation.
	 */
	private function document_or_null( int $post_id ): ?object {
		if ( ! class_exists( 'Elementor\\Plugin' ) ) {
			return null;
		}
		$plugin  = \Elementor\Plugin::$instance;
		$manager = isset( $plugin->documents ) ? $plugin->documents : null;
		if ( ! is_object( $manager ) || ! method_exists( $manager, 'get' ) ) {
			return null;
		}
		try {
			$document = $manager->get( $post_id );
			return is_object( $document ) ? $document : null;
		} catch ( Throwable $error ) {
			return null;
		}
	}

	/**
	 * Process the document operation in the Elementor forms adapter.
	 *
	 * @param int $post_id Identifier of the requested object.
	 *
	 * @return object Result of the operation.
	 *
	 * @throws \RuntimeException When the guarded operation cannot be completed safely.
	 */
	private function document( int $post_id ): object {
		$document = $this->document_or_null( $post_id );
		if ( ! $document || ! method_exists( $document, 'save' ) ) {
			throw new RuntimeException( 'Elementor document save API is unavailable for this document.' );
		}
		return $document;
	}

	/**
	 * Process the save document operation in the Elementor forms adapter.
	 *
	 * @param int   $post_id Identifier of the requested object.
	 * @param array $data Value used by this operation.
	 * @param array $page_settings Value used by this operation.
	 *
	 * @throws \RuntimeException When the guarded operation cannot be completed safely.
	 */
	private function save_document( int $post_id, array $data, array $page_settings ): void {
		if ( function_exists( 'is_user_logged_in' ) && is_user_logged_in() && ! current_user_can( 'edit_post', $post_id ) ) {
			throw new RuntimeException( 'You are not allowed to edit this Elementor document.' );
		}
		$result = $this->document( $post_id )->save(
			array(
				'elements' => $data,
				'settings' => $page_settings,
			)
		);
		if ( function_exists( 'is_wp_error' ) && is_wp_error( $result ) ) {
			throw new RuntimeException( 'Elementor rejected the form document save.' );
		}
		if ( false === $result || null === $result ) {
			throw new RuntimeException( 'Elementor rejected the form document save.' );
		}
		if ( function_exists( 'clean_post_cache' ) ) {
			clean_post_cache( $post_id );
		}
	}

	/**
	 * Restore snapshot in the Elementor forms adapter.
	 *
	 * @param array $snapshot Value used by this operation.
	 *
	 * @throws \RuntimeException When the guarded operation cannot be completed safely.
	 */
	private function restore_snapshot( array $snapshot ): void {
		$this->save_document( (int) $snapshot['post_id'], $snapshot['data'], $snapshot['page_settings'] );
		$this->clear_cache();
		$restored = $this->snapshot( (int) $snapshot['post_id'] );
		if ( ! hash_equals( Fingerprint::make( $snapshot['data'] ), Fingerprint::make( $restored['data'] ) )
			|| ! hash_equals( Fingerprint::make( $snapshot['page_settings'] ), Fingerprint::make( $restored['page_settings'] ) ) ) {
			throw new RuntimeException( 'Elementor form rollback readback verification failed.' );
		}
	}

	/**
	 * Process the clear cache operation in the Elementor forms adapter.
	 */
	private function clear_cache(): void {
		if ( ! class_exists( 'Elementor\\Plugin' ) ) {
			return;
		}
		$plugin = \Elementor\Plugin::$instance;
		if ( isset( $plugin->files_manager ) && is_object( $plugin->files_manager ) && method_exists( $plugin->files_manager, 'clear_cache' ) ) {
			$plugin->files_manager->clear_cache();
		}
	}

	/**
	 * Normalize meta array in the Elementor forms adapter.
	 *
	 * @param mixed $value Value used by this operation.
	 *
	 * @return array Result of the operation.
	 */
	private function normalize_meta_array( $value ): array {
		if ( is_array( $value ) ) {
			return $value;
		}
		if ( is_string( $value ) && '' !== trim( $value ) ) {
			$decoded = json_decode( $value, true );
			return is_array( $decoded ) ? $decoded : array();
		}
		return array();
	}

	/**
	 * Normalize json value in the Elementor forms adapter.
	 *
	 * @param mixed $value Value used by this operation.
	 *
	 * @return mixed Result of the operation.
	 */
	private function normalize_json_value( $value ) {
		$encoded = wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( false === $encoded ) {
			return null;
		}
		$decoded = json_decode( $encoded, true );
		return JSON_ERROR_NONE === json_last_error() ? $decoded : null;
	}

	/**
	 * Process the redact secrets operation in the Elementor forms adapter.
	 *
	 * @param mixed $value Value used by this operation.
	 *
	 * @return mixed Result of the operation.
	 */
	private function redact_secrets( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$result = array();
		foreach ( $value as $key => $item ) {
			if ( preg_match( '/(password|passwd|secret|token|api[_-]?key|private[_-]?key|consumer_secret|authorization|cookie)/i', (string) $key ) ) {
				$result[ $key ] = '[redacted]';
				continue;
			}
			$result[ $key ] = $this->redact_secrets( $item );
		}
		return $result;
	}
}
