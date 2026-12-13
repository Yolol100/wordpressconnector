<?php
// SPDX-License-Identifier: GPL-2.0-or-later
// Capability design informed by GoBuildWP's public GPL Elementor schema readers,
// pinned at 1cd77f670ee88a2176c97097537d646bd9a214ee. Uses the live native registry.
declare(strict_types=1);
namespace Webactueel\Cowboy\Elementor\Schema;
defined('ABSPATH') || exit;

function widget(array $args): array|\WP_Error {
    $name = $args['widget_type'] ?? null;
    if (!is_string($name) || !preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $name)) {
        return new \WP_Error('invalid_params', 'An exact widget type is required.');
    }
    if (!current_user_can('edit_posts')) {
        return new \WP_Error('insufficient_caps', 'The current user cannot inspect editor control definitions.');
    }
    $manager = \Elementor\Plugin::$instance->widgets_manager ?? null;
    if (!is_object($manager) || !is_callable([$manager, 'get_widget_types'])) {
        return new \WP_Error('elementor_unavailable', 'The native widget registry is unavailable.');
    }
    try {
        $widgets = $manager->get_widget_types();
        $widget = is_array($widgets) ? ($widgets[$name] ?? null) : null;
        if (!is_object($widget) || !is_callable([$widget, 'get_controls'])) {
            return new \WP_Error('unknown_widget', 'Widget is not registered with readable native controls.');
        }
        $raw = $widget->get_controls();
        if (!is_array($raw) || count($raw) > 1500) {
            return new \WP_Error('schema_limit', 'Native widget controls are invalid or too large.');
        }
        $controls = [];
        foreach ($raw as $key => $control) {
            if (!is_string($key) || !preg_match('/^[A-Za-z0-9_-]{1,150}$/D', $key) ||
                !is_array($control) || !is_string($control['type'] ?? null)) continue;
            $item = ['type' => substr($control['type'], 0, 80)];
            if (is_string($control['tab'] ?? null)) $item['tab'] = substr($control['tab'], 0, 80);
            if (is_array($control['options'] ?? null)) {
                // Return only bounded static identifiers, never labels/defaults, arbitrary
                // objects, callbacks, or document values from third-party controls.
                $options = array_keys($control['options']);
                $options = array_values(array_filter(array_map('strval', $options),
                    static fn($v) => preg_match('/^[A-Za-z0-9_.%-]{1,80}$/D', $v)));
                $item['option_keys'] = array_slice($options, 0, 100);
                if (count($options) > 100) $item['options_truncated'] = true;
            }
            $controls[$key] = $item;
        }
        $result = ['widget_type' => $name, 'version' => defined('ELEMENTOR_VERSION') ? ELEMENTOR_VERSION : null,
            'controls' => $controls, 'source' => 'native_widget_controls',
            'note' => 'Registered controls only; atomic style properties are exposed separately. No write or render validation.'];
        $encoded = wp_json_encode($result);
        if (!is_string($encoded) || strlen($encoded) > 131072) {
            return new \WP_Error('schema_limit', 'Widget control response exceeds the safe limit.');
        }
        return $result;
    } catch (\Throwable $e) {
        return new \WP_Error('elementor_schema_error', 'The provider could not describe this widget.');
    }
}

function atomic_styles(array $args): array|\WP_Error {
    if (!current_user_can('edit_posts')) {
        return new \WP_Error('insufficient_caps', 'The current user cannot inspect editor style definitions.');
    }
    $provider = '\Elementor\Modules\AtomicWidgets\Styles\Style_Schema';
    if (!class_exists($provider) || !is_callable([$provider, 'get'])) {
        return new \WP_Error('atomic_unavailable', 'The native Elementor atomic style schema is not available.');
    }
    $properties = $args['properties'] ?? [];
    if (!is_array($properties) || count($properties) > 30) {
        return new \WP_Error('invalid_params', 'Supply up to 30 exact property names, or omit for overview.');
    }
    foreach ($properties as $p) {
        if (!is_string($p) || !preg_match('/^[a-zA-Z0-9_-]{1,100}$/D', $p)) {
            return new \WP_Error('invalid_params', 'Invalid style property name.');
        }
    }
    try {
        $raw = $provider::get();
        if (!is_array($raw) || count($raw) > 500) {
            return new \WP_Error('schema_limit', 'Native style schema is invalid or too large.');
        }
        $out = []; $missing = [];
        $wanted = $properties === [] ? array_keys($raw) : array_values(array_unique($properties));
        $budget = 1500;
        foreach ($wanted as $name) {
            if (!is_string($name)) continue;
            if (!array_key_exists($name, $raw)) { $missing[] = $name; continue; }
            if (!is_object($raw[$name]) || !is_callable([$raw[$name], 'get_key'])) {
                return new \WP_Error('elementor_schema_error', 'Provider returned an unsupported style type.');
            }
            $out[$name] = $properties === [] ? $raw[$name]::get_key() : describe($raw[$name], 0, $budget);
        }
        $result = ['mode' => $properties === [] ? 'overview' : 'detail',
            'version' => defined('ELEMENTOR_VERSION') ? ELEMENTOR_VERSION : null,
            'schema' => $out, 'unknown_properties' => $missing,
            'source' => 'native_atomic_style_schema'];
        $encoded = wp_json_encode($result);
        if (!is_string($encoded) || strlen($encoded) > 131072) {
            return new \WP_Error('schema_limit', 'Style schema response exceeds the safe limit; request fewer properties.');
        }
        return $result;
    } catch (\Throwable $e) {
        return new \WP_Error('elementor_schema_error', 'The provider schema could not be safely described.');
    }
}

/** Translate the provider's public prop types into bounded JSON metadata only. */
function describe(object $type, int $depth, int &$budget): array {
    if ($depth > 12 || --$budget < 0 || !is_callable([$type, 'get_key'])) {
        throw new \RuntimeException('Unsupported or excessive schema structure');
    }
    $kind = $type::get_key();
    if (!is_string($kind) || strlen($kind) > 100) throw new \RuntimeException('Invalid prop kind');
    $out = ['$$type' => $kind];
    if ($type instanceof \Elementor\Modules\AtomicWidgets\PropTypes\Primitives\String_Prop_Type) {
        $enum = $type->get_enum();
        if (is_array($enum)) $out['enum'] = $enum;
        $regex = $type->get_regex();
        if (is_string($regex)) $out['regex'] = $regex;
    }
    if ($type instanceof \Elementor\Modules\AtomicWidgets\PropTypes\Union_Prop_Type) {
        $out['alternatives'] = [];
        foreach ($type->get_prop_types() as $key => $child) $out['alternatives'][$key] = describe($child, $depth + 1, $budget);
    }
    if ($type instanceof \Elementor\Modules\AtomicWidgets\PropTypes\Base\Object_Prop_Type) {
        $out['shape'] = [];
        foreach ($type->get_shape() as $key => $child) $out['shape'][$key] = describe($child, $depth + 1, $budget);
    }
    if ($type instanceof \Elementor\Modules\AtomicWidgets\PropTypes\Base\Array_Prop_Type) {
        $out['item'] = describe($type->get_item_type(), $depth + 1, $budget);
    }
    if ($type instanceof \Elementor\Modules\AtomicWidgets\PropTypes\Size_Prop_Type) {
        $settings = $type->get_settings();
        if (is_array($settings['units'] ?? null)) $out['units'] = array_values($settings['units']);
    }
    return $out;
}
