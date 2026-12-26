<?php
/**
 * Registers and handles Site Editor connector actions.
 *
 * @package WordPressConnector
 */

declare( strict_types = 1 );

namespace Webactueel\WordPressConnector\Adapters;

use RuntimeException;
use Webactueel\WordPressConnector\Support\ChainedFailure;
use Webactueel\WordPressConnector\Support\Fingerprint;

/**
 * Canonical implementations of the public methods.
 *
 * The host class retains legacy PHP method aliases for compatibility.
 */
trait SiteEditorActions {
	/**
	 * List templates for the SiteEditor adapter.
	 *
	 * @param array $payload Requested action payload.
	 *
	 * @return array Operation result.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	public function list_templates( array $payload = array() ): array {
		$this->keys( $payload, array( 'kind', 'page' ) );
		$kind = $this->kind( $payload );
		$page = $payload['page'] ?? 1;
		if ( ! is_int( $page ) || $page < 1 || $page > 100 ) {
			throw new RuntimeException( 'Site Editor page must be an integer between 1 and 100.' );
		}
		$response = $this->request(
			'GET',
			$this->route( $kind ),
			array(
				'context'  => 'edit',
				'per_page' => 20,
				'page'     => $page,
			)
		);
		$data     = $this->data( $response );
		if ( ! is_array( $data ) ) {
			throw new RuntimeException( 'WordPress did not return template records.' );
		}
		$rows = array();
		foreach ( $data as $item ) {
			if ( ! is_array( $item ) || ( $item['theme'] ?? null ) !== get_stylesheet() ) {
				continue;
			}
			$rows[] = array(
				'id'         => (string) ( $item['id'] ?? '' ),
				'slug'       => (string) ( $item['slug'] ?? '' ),
				'title'      => $this->title( $item['title'] ?? '' ),
				'source'     => (string) ( $item['source'] ?? '' ),
				'customized' => 'custom' === ( $item['source'] ?? '' ) && (int) ( $item['wp_id'] ?? 0 ) > 0,
			);
		}
		return array(
			'kind'     => $kind,
			'theme'    => get_stylesheet(),
			'page'     => $page,
			'items'    => $rows,
			'count'    => count( $rows ),
			'per_page' => 20,
		);
	}

	/**
	 * Process the global styles operation in the SiteEditor adapter.
	 *
	 * @param array $payload Requested action payload.
	 *
	 * @return array Operation result.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	public function global_styles( array $payload = array() ): array {
		$this->keys( $payload, array() );
		$theme = get_stylesheet();
		if ( ! is_string( $theme ) || ! preg_match( '/^[A-Za-z0-9_-]{1,80}\z/', $theme ) ) {
			throw new RuntimeException( 'Global styles for this theme need a dedicated supported theme identity.' );
		}
		$result = $this->data( $this->request( 'GET', '/wp/v2/global-styles/themes/' . $theme ) );
		if ( ! is_array( $result ) ) {
			throw new RuntimeException( 'WordPress did not return global styles.' );
		}
		$settings = $result['settings'] ?? array();
		$styles   = $result['styles'] ?? array();
		if ( ! is_array( $settings ) || ! is_array( $styles ) ) {
			throw new RuntimeException( 'WordPress global styles format is unsupported.' );
		}
		// Resolve the existing user-origin record without creating one during inspect.
		$user = null;
		if ( ! class_exists( '\\WP_Theme_JSON_Resolver' ) || ! method_exists( '\\WP_Theme_JSON_Resolver', 'get_user_data_from_wp_global_styles' ) ) {
			throw new RuntimeException( 'WordPress user global styles resolver is unavailable.' );
		}
		$record = \WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles( wp_get_theme(), false );
		if ( ! is_array( $record ) || ( $record && (int) ( $record['ID'] ?? 0 ) <= 0 ) ) {
			throw new RuntimeException( 'WordPress user global styles identity is unverifiable.' );
		}
		if ( $record ) {
			$user = $this->global_styles_read( (int) $record['ID'] );
		}
		$json = wp_json_encode( array( $settings, $styles, $user ) );
		if ( ! is_string( $json ) || strlen( $json ) > self::MAX_CONTENT_BYTES ) {
			throw new RuntimeException( 'Global styles exceed the bounded response size.' );
		}
		return array(
			'theme'       => $theme,
			'settings'    => $settings,
			'styles'      => $styles,
			'user_settings' => $user['settings'] ?? array(),
			'user_styles' => $user['styles'] ?? array(),
			'user_fingerprint' => $user['fingerprint'] ?? null,
			'theme_fingerprint' => Fingerprint::make( array( $settings, $styles ) ),
			'fingerprint' => $user['fingerprint'] ?? Fingerprint::make( array( $settings, $styles ) ),
		);
	}

	/**
	 * Update the customized global styles through Core REST.
	 *
	 * Only a previously customized user global-styles post can be modified.
	 * The complete before package is captured as the restore record; the
	 * write is verified by an independent readback that must contain every
	 * requested value, and a mismatch restores the original package before
	 * the failure is reported.
	 *
	 * @param array $payload Requested action payload.
	 * @param array $context Authorized execution context.
	 *
	 * @return array Operation result.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	public function global_styles_update( array $payload, array $context ): array {
		$this->keys( $payload, array( 'settings', 'styles', 'expected_before_fingerprint' ) );
		$requested = $this->global_styles_package( $payload['settings'] ?? null, $payload['styles'] ?? null );
		$post_id   = $this->global_styles_post_id();
		$before    = $this->global_styles_read( $post_id );
		if ( null !== ( $payload['expected_before_fingerprint'] ?? null ) ) {
			$this->expected( $payload['expected_before_fingerprint'], $before['fingerprint'] );
		}
		$requested_fingerprint = Fingerprint::make( array( $requested['settings'], $requested['styles'] ) );
		$result                = array(
			'theme'                => get_stylesheet(),
			'id'                   => $post_id,
			'would_change'         => ! hash_equals( $before['fingerprint'], $requested_fingerprint ),
			'before'               => array(
				'settings'    => $before['settings'],
				'styles'      => $before['styles'],
				'fingerprint' => $before['fingerprint'],
			),
			'_current_fingerprint' => $before['fingerprint'],
			'_rollback'            => array(
				'action'  => 'site_editor.global_styles.restore',
				'payload' => array(
					'settings'                      => $before['settings'],
					'styles'                        => $before['styles'],
					'expected_after_fingerprint'    => $requested_fingerprint,
					'expected_restored_fingerprint' => $before['fingerprint'],
				),
			),
		);
		if ( ! empty( $context['dry_run'] ) ) {
			return $result;
		}
		$this->write_allowed();
		$fresh = $this->global_styles_read( $post_id );
		if ( ! hash_equals( $before['fingerprint'], $fresh['fingerprint'] ) ) {
			throw new RuntimeException( 'Global styles changed immediately before the write.' );
		}
		// A rejected Core write is pre-confirmation and keeps its own error;
		// only a confirmed write enters the verified recovery path.
		$this->global_styles_write( $post_id, $requested['settings'], $requested['styles'] );
		try {
			$after = $this->global_styles_read( $post_id );
			if ( ! $this->global_styles_contains( $requested['settings'], $after['settings'] ) ||
				! $this->global_styles_contains( $requested['styles'], $after['styles'] ) ) {
				throw new RuntimeException( 'WordPress did not retain the requested global styles.' );
			}
		} catch ( \Throwable $failure ) {
			try {
				$this->global_styles_write( $post_id, $before['settings'], $before['styles'] );
				$restored = $this->global_styles_read( $post_id );
				if ( ! hash_equals( $before['fingerprint'], $restored['fingerprint'] ) ) {
					throw new RuntimeException( 'Global styles recovery readback did not match the original state.' );
				}
			} catch ( \Throwable $restore_error ) {
				$unknown = ChainedFailure::create( 'Global styles update outcome is unknown; original settings and styles could not be independently verified.', $restore_error );
				throw $unknown;
			}
			$restored_failure = ChainedFailure::create( 'Global styles update failed; original settings and styles were restored and independently verified.', $failure );
			throw $restored_failure;
		}
		$result['updated']           = true;
		$result['readback_verified'] = true;
		$result['after']             = array( 'fingerprint' => $after['fingerprint'] );
		$result['_rollback']['payload']['expected_after_fingerprint'] = $after['fingerprint'];
		return $result;
	}

	/**
	 * Restore the recorded global styles package in rollback mode.
	 *
	 * Runs only as the compensating action of a managed
	 * site_editor.global_styles.update: the current state must still match
	 * the recorded after-state, then the recorded before package is written
	 * back through Core REST and verified by exact fingerprint readback.
	 *
	 * @param array $payload Recorded rollback payload.
	 * @param array $context Authorized execution context.
	 *
	 * @return array Operation result.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	public function global_styles_restore( array $payload, array $context ): array {
		$this->keys( $payload, array( 'settings', 'styles', 'expected_after_fingerprint', 'expected_restored_fingerprint' ) );
		if ( empty( $context['rollback_mode'] ) ) {
			throw new RuntimeException( 'Global styles restore is available only to a stored connector rollback.' );
		}
		$package           = $this->global_styles_package( $payload['settings'] ?? null, $payload['styles'] ?? null );
		$expected_restored = $payload['expected_restored_fingerprint'] ?? null;
		if ( ! is_string( $expected_restored ) || ! preg_match( '/^[a-f0-9]{64}\\z/', $expected_restored ) ) {
			throw new RuntimeException( 'Global styles recovery state is missing its fingerprint.' );
		}
		$post_id = $this->global_styles_post_id();
		$current = $this->global_styles_read( $post_id );
		if ( is_string( $payload['expected_after_fingerprint'] ?? null ) ) {
			$this->expected( $payload['expected_after_fingerprint'], $current['fingerprint'] );
		}
		if ( ! empty( $context['dry_run'] ) ) {
			return array(
				'would_restore'        => $post_id,
				'_current_fingerprint' => $current['fingerprint'],
			);
		}
		$this->write_allowed();
		if ( ! hash_equals( $expected_restored, $current['fingerprint'] ) ) {
			$this->global_styles_write( $post_id, $package['settings'], $package['styles'] );
			$restored = $this->global_styles_read( $post_id );
			if ( ! hash_equals( $expected_restored, $restored['fingerprint'] ) ) {
				throw new RuntimeException( 'Global styles rollback readback failed.' );
			}
		}
		return array(
			'restored'          => true,
			'readback_verified' => true,
			'fingerprint'       => $expected_restored,
			'id'                => $post_id,
		);
	}

	/**
	 * Resolve the previously customized user global-styles post.
	 *
	 * @return int Global styles post ID.
	 *
	 * @throws \RuntimeException If no editable customized post exists.
	 */
	private function global_styles_post_id(): int {
		$theme = get_stylesheet();
		if ( ! is_string( $theme ) || ! preg_match( '/^[A-Za-z0-9_-]{1,80}\\z/', $theme ) ) {
			throw new RuntimeException( 'Global styles for this theme need a dedicated supported theme identity.' );
		}
		if ( ! class_exists( '\\WP_Theme_JSON_Resolver' ) || ! method_exists( '\\WP_Theme_JSON_Resolver', 'get_user_global_styles_post_id' ) ) {
			throw new RuntimeException( 'WordPress global styles resolver is unavailable.' );
		}
		$post_id = \WP_Theme_JSON_Resolver::get_user_global_styles_post_id();
		if ( ! is_int( $post_id ) || $post_id <= 0 ) {
			throw new RuntimeException( 'Only a previously customized global styles configuration can be modified.' );
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			throw new RuntimeException( 'Only previously customized, editable global styles can be modified.' );
		}
		return $post_id;
	}

	/**
	 * Read the current user global styles with their exact fingerprint.
	 *
	 * @param int $post_id Global styles post ID.
	 *
	 * @return array Settings, styles and fingerprint.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	private function global_styles_read( int $post_id ): array {
		$result = $this->data(
			$this->request(
				'GET',
				'/wp/v2/global-styles/' . $post_id,
				array( 'context' => 'edit' )
			)
		);
		if ( ! is_array( $result ) ) {
			throw new RuntimeException( 'WordPress did not return global styles.' );
		}
		if ( isset( $result['id'] ) && (int) $result['id'] !== $post_id ) {
			throw new RuntimeException( 'WordPress global styles returned an unexpected post identity.' );
		}
		$settings = $this->global_styles_normalize( $result['settings'] ?? array() );
		$styles   = $this->global_styles_normalize( $result['styles'] ?? array() );
		if ( ! is_array( $settings ) || ! is_array( $styles ) ) {
			throw new RuntimeException( 'WordPress global styles format is unsupported.' );
		}
		$json = wp_json_encode( array( $settings, $styles ) );
		if ( ! is_string( $json ) || strlen( $json ) > self::MAX_CONTENT_BYTES ) {
			throw new RuntimeException( 'Global styles exceed the bounded content size.' );
		}
		return array(
			'settings'    => $settings,
			'styles'      => $styles,
			'fingerprint' => Fingerprint::make( array( $settings, $styles ) ),
		);
	}

	/**
	 * Normalize a decoded JSON value tree to plain PHP arrays.
	 *
	 * The edit-context global styles response decodes JSON objects to
	 * stdClass instances; fingerprints and comparisons need the same array
	 * shape the view-context inspect action returns.
	 *
	 * @param mixed $value Value to normalize.
	 *
	 * @return mixed Normalized value.
	 */
	private function global_styles_normalize( $value ) {
		if ( is_object( $value ) ) {
			$value = (array) $value;
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $item ) {
				$value[ $key ] = $this->global_styles_normalize( $item );
			}
		}
		return $value;
	}

	/**
	 * Validate a requested global styles package.
	 *
	 * @param mixed $settings Candidate settings value.
	 * @param mixed $styles Candidate styles value.
	 *
	 * @return array Validated settings and styles.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	private function global_styles_package( $settings, $styles ): array {
		if ( ! is_array( $settings ) || ! is_array( $styles ) ) {
			throw new RuntimeException( 'Global styles settings and styles must be objects.' );
		}
		$json = wp_json_encode( array( $settings, $styles ) );
		if ( ! is_string( $json ) || strlen( $json ) > self::MAX_CONTENT_BYTES ) {
			throw new RuntimeException( 'Global styles exceed the bounded content size.' );
		}
		$this->global_styles_scan( $settings );
		$this->global_styles_scan( $styles );
		return array(
			'settings' => $settings,
			'styles'   => $styles,
		);
	}

	/**
	 * Reject executable markup anywhere in a global styles value tree.
	 *
	 * @param mixed $value Value to inspect.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	private function global_styles_scan( $value ): void {
		if ( is_string( $value ) ) {
			if ( strpos( $value, '<?' ) !== false ||
				preg_match( '/<\s*script\b|on(?:load|error|click)\s*=/i', $value ) ) {
				throw new RuntimeException( 'Global styles contain executable markup.' );
			}
			return;
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				$this->global_styles_scan( $item );
			}
		}
	}

	/**
	 * Write a global styles package through Core REST.
	 *
	 * @param int   $post_id Global styles post ID.
	 * @param array $settings Settings to write.
	 * @param array $styles Styles to write.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	private function global_styles_write( int $post_id, array $settings, array $styles ): void {
		$this->request(
			'POST',
			'/wp/v2/global-styles/' . $post_id,
			array(
				'settings' => $settings,
				'styles'   => $styles,
			)
		);
	}

	/**
	 * Check that every requested value is present in the readback.
	 *
	 * @param array $requested Requested value tree.
	 * @param mixed $actual Readback value tree.
	 *
	 * @return bool Whether the readback contains the requested values.
	 */
	private function global_styles_contains( array $requested, $actual ): bool {
		if ( ! is_array( $actual ) ) {
			return false;
		}
		foreach ( $requested as $key => $value ) {
			if ( ! array_key_exists( $key, $actual ) ) {
				return false;
			}
			if ( is_array( $value ) ) {
				if ( ! $this->global_styles_contains( $value, $actual[ $key ] ) ) {
					return false;
				}
			} elseif ( $value !== $actual[ $key ] ) {
				return false;
			}
		}
		return true;
	}
}
