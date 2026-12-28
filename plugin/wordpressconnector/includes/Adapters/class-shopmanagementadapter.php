<?php
/**
 * Narrow WooCommerce order administration actions.
 *
 * @package WordPressConnector
 */

declare( strict_types = 1 );

namespace Webactueel\WordPressConnector\Adapters;

use RuntimeException;
use Webactueel\WordPressConnector\Runtime\Registry;
use Webactueel\WordPressConnector\Support\Fingerprint;

/**
 * Exposes only order status management and bounded shop inventory summaries.
 */
final class ShopManagementAdapter {
	/**
	 * Register shop actions. WooCommerce remains an optional runtime dependency.
	 *
	 * @param Registry $registry Action registry.
	 */
	public function register( Registry $registry ): void {
		$registry->register(
			'shop.inspect',
			array( $this, 'inspect' ),
			array( 'privileged' => true, 'sensitive' => true, 'capability' => 'manage_woocommerce', 'description' => 'Inspect bounded order status and coupon summaries.' )
		);
		$registry->register(
			'shop.order_update',
			array( $this, 'update_order' ),
			array( 'mutation' => true, 'privileged' => true, 'sensitive' => true, 'capability' => 'manage_woocommerce', 'description' => 'Change one WooCommerce order status with fingerprint guard and status rollback.' )
		);
		$registry->register(
			'shop.coupon',
			array( $this, 'manage_coupon' ),
			array( 'mutation' => true, 'privileged' => true, 'sensitive' => true, 'capability' => 'manage_woocommerce', 'description' => 'Create, update, trash or restore a WooCommerce coupon with a bounded before-image.' )
		);

	}

	/**
	 * Require the WooCommerce runtime.
	 *
	 * @throws RuntimeException When WooCommerce is inactive.
	 */
	private function require_woocommerce(): void {
		if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'wc_get_orders' ) || ! function_exists( 'wc_get_order' ) ) {
			throw new RuntimeException( 'WooCommerce is not active; shop actions are unavailable.' );
		}
	}

	/**
	 * Read bounded non-personal shop summaries.
	 *
	 * @param array $payload Pagination limits.
	 * @param array $context Execution context.
	 * @return array Shop summary.
	 * @throws \RuntimeException If validation or the requested operation fails.
	 */
	public function inspect( array $payload, array $context ): array {
		unset( $context );
		$this->require_woocommerce();
		if ( array_diff( array_keys( $payload ), array( 'per_page' ) ) ) {
			throw new RuntimeException( 'shop.inspect accepts only per_page.' );
		}
		$limit = isset( $payload['per_page'] ) ? $payload['per_page'] : 20;
		if ( ! is_int( $limit ) || $limit < 1 || $limit > 50 ) {
			throw new RuntimeException( 'shop.inspect per_page must be between 1 and 50.' );
		}
		$orders = wc_get_orders( array( 'limit' => $limit, 'orderby' => 'date', 'order' => 'DESC', 'return' => 'objects' ) );
		$order_rows = array();
		foreach ( $orders as $order ) {
			if ( ! is_object( $order ) || ! method_exists( $order, 'get_id' ) ) {
				continue;
			}
			$order_rows[] = array( 'id' => (int) $order->get_id(), 'status' => (string) $order->get_status(), 'date_modified_gmt' => $order->get_date_modified() ? $order->get_date_modified()->date( 'c' ) : null );
		}
		$coupon_rows = array();
		$coupons = get_posts( array( 'post_type' => 'shop_coupon', 'post_status' => array( 'publish', 'draft', 'private' ), 'numberposts' => $limit, 'orderby' => 'date', 'order' => 'DESC', 'fields' => 'ids' ) );
		foreach ( $coupons as $coupon_id ) {
			$coupon = new \WC_Coupon( (int) $coupon_id );
			if ( $coupon->get_id() ) {
				$coupon_rows[] = array( 'id' => (int) $coupon->get_id(), 'code' => (string) $coupon->get_code(), 'status' => get_post_status( (int) $coupon_id ) );
			}
		}
		return array( 'orders' => $order_rows, 'coupons' => $coupon_rows, 'woocommerce_active' => true );
	}


	/**
	 * Create, update, trash or restore a coupon through WooCommerce CRUD.
	 *
	 * @param array $payload Coupon operation and bounded fields.
	 * @param array $context Execution context.
	 * @return array Coupon result.
	 * @throws \RuntimeException If validation or the requested operation fails.
	 */
	public function manage_coupon( array $payload, array $context ): array {
		$this->require_woocommerce();
		$operation = isset( $payload['operation'] ) && is_string( $payload['operation'] ) ? $payload['operation'] : '';
		$managed = ! empty( $context['management_execution'] ) || ! empty( $context['management_rollback'] );
		if ( $managed && 'update' !== $operation ) {
			throw new RuntimeException( 'Managed coupon create/delete requires a separately verified native recovery contract.' );
		}
		if ( 'restore' === $operation ) {
			if ( empty( $context['rollback_mode'] )
				|| array_diff( array_keys( $payload ), array( 'operation', 'id', 'expected_status' ) )
				|| ! is_string( $payload['expected_status'] ?? null )
				|| ! in_array( $payload['expected_status'], array( 'publish', 'draft', 'private' ), true )
				|| ! is_int( $payload['id'] ?? null ) || $payload['id'] < 1 ) {
				throw new RuntimeException( 'Coupon restore is available only through a validated Connector rollback.' );
			}
			$restored = wp_untrash_post( $payload['id'] );
			if ( ! $restored || 'shop_coupon' !== get_post_type( $payload['id'] ) || 'trash' === get_post_status( $payload['id'] )
				|| get_post_meta( $payload['id'], '_wp_trash_meta_status', true ) !== $payload['expected_status'] ) {
				throw new RuntimeException( 'Coupon restore could not be verified.' );
			}
			return array( 'restored' => $payload['id'], 'readback_verified' => true );
		}
		if ( ! in_array( $operation, array( 'create', 'update', 'delete' ), true ) ) {
			throw new RuntimeException( 'shop.coupon operation must be create, update or delete.' );
		}
		$allowed = array( 'code', 'discount_type', 'amount', 'individual_use', 'product_ids', 'excluded_product_ids', 'usage_limit', 'usage_limit_per_user', 'date_expires', 'description', 'free_shipping' );
		$fields = isset( $payload['fields'] ) && is_array( $payload['fields'] ) ? $payload['fields'] : array();
		if ( array_diff( array_keys( $payload ), array( 'operation', 'id', 'fields', 'expected_fingerprint' ) ) || array_diff( array_keys( $fields ), $allowed ) ) {
			throw new RuntimeException( 'shop.coupon contains unsupported fields.' );
		}
		if ( 'delete' === $operation && $fields ) {
			throw new RuntimeException( 'shop.coupon delete does not accept fields.' );
		}
		if ( in_array( $operation, array( 'create', 'update' ), true ) && ! $fields ) {
			throw new RuntimeException( 'shop.coupon create and update require bounded fields.' );
		}
		if ( 'create' === $operation && ( ! isset( $fields['code'], $fields['discount_type'], $fields['amount'] ) ) ) {
			throw new RuntimeException( 'Coupon creation requires code, discount_type and amount.' );
		}
		$id = $payload['id'] ?? null;
		$coupon = null;
		if ( 'create' !== $operation ) {
			if ( ! is_int( $id ) || $id < 1 ) {
				throw new RuntimeException( 'Coupon id must be a positive integer.' );
			}
			$coupon = new \WC_Coupon( $id );
			if ( ! $coupon->get_id() || 'shop_coupon' !== get_post_type( $id ) || 'trash' === get_post_status( $id ) ) {
				throw new RuntimeException( 'WooCommerce coupon not found.' );
			}
		} else {
			$coupon = new \WC_Coupon();
		}
		$before = 'create' === $operation ? null : $this->coupon_snapshot( $coupon, $managed );
		if ( in_array( $operation, array( 'update', 'delete' ), true ) && ! empty( $context['rollback_mode'] )
			&& ( ! is_string( $payload['expected_fingerprint'] ?? null )
				|| ! hash_equals( $payload['expected_fingerprint'], Fingerprint::make( $before ) ) ) ) {
			throw new RuntimeException( 'WooCommerce coupon changed after the original mutation; rollback refused.' );
		}
		$validated = $this->validate_coupon_fields( $fields, $managed && ! empty( $context['rollback_mode'] ) );
		$after = array_replace( $before ?? array(), $validated );
		if ( $managed ) {
			$restore_fields = $before;
			unset( $restore_fields['id'] );
			$restore_fields = $this->validate_coupon_fields( $restore_fields, true );
			$roundtrip = clone $coupon;
			foreach ( $restore_fields as $key => $value ) {
				$setter = 'set_' . $key;
				if ( ! method_exists( $roundtrip, $setter ) ) {
					throw new RuntimeException( 'Managed coupon before-image cannot be restored by this provider.' );
				}
				$roundtrip->{$setter}( $value );
			}
			if ( ! hash_equals( Fingerprint::make( $before ), Fingerprint::make( $this->coupon_snapshot( $roundtrip, true ) ) ) ) {
				throw new RuntimeException( 'Managed coupon before-image cannot roundtrip exactly; no update allowed.' );
			}
			// WooCommerce normalizes coupon fields in memory before save. Preview
			// the exact native after-image, not the caller's raw JSON representation.
			foreach ( $validated as $key => $value ) {
				$setter = 'set_' . $key;
				if ( ! method_exists( $coupon, $setter ) ) {
					throw new RuntimeException( 'WooCommerce coupon field is not supported by this runtime.' );
				}
				$coupon->{$setter}( $value );
			}
			$after = $this->coupon_snapshot( $coupon, true );
			if ( '' === $after['code'] || ! function_exists( 'wc_get_coupon_id_by_code' ) || wc_get_coupon_id_by_code( $after['code'], $id ) ) {
				throw new RuntimeException( 'Managed coupon code uniqueness could not be verified.' );
			}
		}
		if ( ! empty( $context['dry_run'] ) ) {
			$preview = array( 'operation' => $operation, 'before' => $before, 'after' => $after, '_current_fingerprint' => Fingerprint::make( $before ) );
			if ( $managed ) {
				$restore_fields = $before;
				unset( $restore_fields['id'] );
				$preview['_rollback'] = array( 'action' => 'shop.coupon', 'payload' => array( 'operation' => 'update', 'id' => $id, 'fields' => $restore_fields, 'expected_fingerprint' => Fingerprint::make( $after ) ) );
			}
			return $preview;
		}
		if ( 'delete' === $operation ) {
			$deleted_id = (int) $coupon->get_id();
			$original_status = (string) get_post_status( $deleted_id );
			$trashed = wp_trash_post( $deleted_id );
			if ( ! $trashed || 'trash' !== get_post_status( $deleted_id ) ) {
				throw new RuntimeException( 'WooCommerce coupon could not be moved to Trash.' );
			}
			return array(
				'trashed' => $deleted_id,
				'readback_verified' => true,
				'_rollback' => array( 'action' => 'shop.coupon', 'payload' => array( 'operation' => 'restore', 'id' => $deleted_id, 'expected_status' => $original_status ) ),
			);
		}
		if ( $managed ) {
			$expected = $context['expected_prewrite_fingerprint'] ?? ( ! empty( $context['rollback_mode'] ) ? ( $payload['expected_fingerprint'] ?? null ) : null );
			$observed = $this->coupon_snapshot( new \WC_Coupon( $id ), true );
			if ( ! is_string( $expected ) || ! hash_equals( $expected, Fingerprint::make( $before ) ) ||
				! hash_equals( $expected, Fingerprint::make( $observed ) ) || wc_get_coupon_id_by_code( $after['code'], $id ) ) {
				throw new RuntimeException( 'Managed coupon changed before save or code is no longer unique.' );
			}
		} else {
			foreach ( $validated as $key => $value ) {
				$setter = 'set_' . $key;
				if ( ! method_exists( $coupon, $setter ) ) {
					throw new RuntimeException( 'WooCommerce coupon field is not supported by this runtime.' );
				}
				$coupon->{$setter}( $value );
			}
		}
		$saved_id = $coupon->save();
		if ( ! $saved_id ) {
			throw new RuntimeException( 'WooCommerce coupon save failed.' );
		}
		$readback = new \WC_Coupon( (int) $saved_id );
		if ( ! $readback->get_id() ) {
			throw new RuntimeException( 'WooCommerce coupon save readback failed.' );
		}
		$snapshot = $this->coupon_snapshot( $readback, $managed );
		if ( $managed && ( $id !== (int) $saved_id || ! hash_equals( Fingerprint::make( $after ), Fingerprint::make( $snapshot ) ) ||
			wc_get_coupon_id_by_code( $snapshot['code'], $id ) ) ) {
			throw new RuntimeException( 'Managed coupon exact after-image or code uniqueness failed readback; reconcile before retrying.' );
		}
		$restore_fields = $before;
		if ( is_array( $restore_fields ) ) {
			unset( $restore_fields['id'] );
		}
		return array(
			'coupon' => $snapshot,
			'readback_verified' => true,
			'woocommerce_emails_suppressed' => true,
			'_rollback' => 'create' === $operation
				? array( 'action' => 'shop.coupon', 'payload' => array( 'operation' => 'delete', 'id' => (int) $saved_id, 'expected_fingerprint' => Fingerprint::make( $snapshot ) ) )
				: array( 'action' => 'shop.coupon', 'payload' => array( 'operation' => 'update', 'id' => (int) $saved_id, 'fields' => $restore_fields, 'expected_fingerprint' => Fingerprint::make( $snapshot ) ) ),
		) + ( $managed && ! empty( $context['rollback_mode'] ) ? array( 'restored' => true ) : array() );
	}

	/**
	 * Build a bounded coupon before-image.
	 *
	 * @param object $coupon WooCommerce coupon.
	 * @param bool $managed Use persisted edit-context values and exact expiration epoch.
	 * @return array Safe coupon fields.
	 */
	private function coupon_snapshot( object $coupon, bool $managed = false ): array {
		$context = $managed ? 'edit' : 'view';
		$expiry  = $coupon->get_date_expires( $context );
		return array(
			'id' => (int) $coupon->get_id(),
			'code' => (string) $coupon->get_code( $context ),
			'discount_type' => (string) $coupon->get_discount_type( $context ),
			'amount' => (string) $coupon->get_amount( $context ),
			'individual_use' => (bool) $coupon->get_individual_use( $context ),
			'product_ids' => array_map( 'intval', $coupon->get_product_ids( $context ) ),
			'excluded_product_ids' => array_map( 'intval', $coupon->get_excluded_product_ids( $context ) ),
			'usage_limit' => (int) $coupon->get_usage_limit( $context ),
			'usage_limit_per_user' => (int) $coupon->get_usage_limit_per_user( $context ),
			'date_expires' => $expiry ? ( $managed ? $expiry->getTimestamp() : $expiry->date( 'Y-m-d' ) ) : null,
			'description' => (string) $coupon->get_description( $context ),
			'free_shipping' => (bool) $coupon->get_free_shipping( $context ),
		);
	}

	/**
	 * Validate bounded coupon fields before calling WooCommerce CRUD.
	 *
	 * @param array $fields Requested coupon fields.
	 * @param bool $native_restore Permit exact saved epoch only for trusted managed native restore.
	 * @return array Validated coupon fields.
	 * @throws \\RuntimeException If a field is outside the allowlist or invalid.
	 */
	private function validate_coupon_fields( array $fields, bool $native_restore = false ): array {
		$validated = array();
		foreach ( $fields as $key => $value ) {
			if ( in_array( $key, array( 'individual_use', 'free_shipping' ), true ) ) {
				if ( ! is_bool( $value ) ) {
					throw new RuntimeException( 'Coupon flags must be booleans.' );
				}
			} elseif ( in_array( $key, array( 'product_ids', 'excluded_product_ids' ), true ) ) {
				if ( ! is_array( $value ) || count( $value ) > 100 ) {
					throw new RuntimeException( 'Coupon product ID lists are invalid.' );
				}
				foreach ( $value as $id ) {
					if ( ! is_int( $id ) || $id < 1 ) {
						throw new RuntimeException( 'Coupon product IDs must be positive integers.' );
					}
				}
			} elseif ( in_array( $key, array( 'usage_limit', 'usage_limit_per_user' ), true ) ) {
				if ( ! is_int( $value ) || $value < 0 || $value > 1000000 ) {
					throw new RuntimeException( 'Coupon usage limit is invalid.' );
				}
			} elseif ( 'amount' === $key ) {
				if ( ! is_string( $value ) || ! preg_match( '/^[0-9]{1,8}(?:\\.[0-9]{1,4})?$/D', $value ) ) {
					throw new RuntimeException( 'Coupon amount is invalid.' );
				}
			} elseif ( 'discount_type' === $key ) {
				if ( ! in_array( $value, array( 'percent', 'fixed_cart', 'fixed_product' ), true ) ) {
					throw new RuntimeException( 'Coupon discount type is invalid.' );
				}
			} elseif ( 'date_expires' === $key ) {
				if ( null !== $value && ! ( $native_restore && is_int( $value ) && $value > 0 ) &&
					( ! is_string( $value ) || ! preg_match( '/^\\d{4}-\\d{2}-\\d{2}$/D', $value ) ) ) {
					throw new RuntimeException( 'Coupon expiry must be an ISO date or null.' );
				}
			} elseif ( ! is_string( $value ) || strlen( $value ) > ( 'description' === $key ? 1000 : 100 ) || preg_match( '/[\\x00-\\x1F\\x7F]/', $value ) ) {
				throw new RuntimeException( 'Coupon text field is invalid.' );
			}
			$validated[ $key ] = $value;
		}
		return $validated;
	}

	/**
	 * Change one order status; the returned before-image is a rollback request.
	 *
	 * @param array $payload Order ID and target status.
	 * @param array $context Execution context.
	 * @return array Status change result.
	 * @throws \RuntimeException If validation or the requested operation fails.
	 */
	public function update_order( array $payload, array $context ): array {
		$this->require_woocommerce();
		if ( array_diff( array_keys( $payload ), array( 'id', 'status', 'expected_fingerprint' ) ) || ! is_int( $payload['id'] ?? null ) || $payload['id'] < 1 ) {
			throw new RuntimeException( 'shop.order_update requires a positive integer id and status.' );
		}
		$order = wc_get_order( $payload['id'] );
		if ( ! $order || ! method_exists( $order, 'get_status' ) ) {
			throw new RuntimeException( 'WooCommerce order not found.' );
		}
		$status = isset( $payload['status'] ) && is_string( $payload['status'] ) ? sanitize_key( $payload['status'] ) : '';
		$allowed = array();
		foreach ( wc_get_order_statuses() as $key => $label ) {
			$allowed[] = preg_replace( '/^wc-/', '', (string) $key );
		}
		if ( ! in_array( $status, $allowed, true ) ) {
			throw new RuntimeException( 'Requested WooCommerce order status is not registered.' );
		}
		$before = (string) $order->get_status();
		$state = array( 'id' => (int) $order->get_id(), 'status' => $before );
		if ( ! empty( $context['rollback_mode'] )
			&& ( ! is_string( $payload['expected_fingerprint'] ?? null )
				|| ! hash_equals( Fingerprint::make( $state ), $payload['expected_fingerprint'] ) ) ) {
			throw new RuntimeException( 'WooCommerce order status changed after the original mutation; rollback refused.' );
		}
		$after = array( 'id' => (int) $order->get_id(), 'status' => $status );
		if ( ! empty( $context['dry_run'] ) ) {
			return array( 'before' => $state, 'after' => $after, '_current_fingerprint' => Fingerprint::make( $state ) );
		}
		if ( $before !== $status ) {
			$mailer = function_exists( 'WC' ) && WC() && method_exists( WC(), 'mailer' ) ? WC()->mailer() : null;
			$email_ids = array();
			if ( is_object( $mailer ) && method_exists( $mailer, 'get_emails' ) ) {
				foreach ( (array) $mailer->get_emails() as $email ) {
					if ( is_object( $email ) && isset( $email->id ) && is_string( $email->id ) ) {
						$email_ids[] = $email->id;
						add_filter( 'woocommerce_email_enabled_' . $email->id, '__return_false', PHP_INT_MAX );
					}
				}
			}
			try {
				$order->update_status( $status );
			} finally {
				foreach ( $email_ids as $email_id ) {
					remove_filter( 'woocommerce_email_enabled_' . $email_id, '__return_false', PHP_INT_MAX );
				}
			}
		}
		$readback = wc_get_order( $payload['id'] );
		if ( ! $readback || (string) $readback->get_status() !== $status ) {
			throw new RuntimeException( 'WooCommerce order status readback failed.' );
		}
		return array(
			'order' => array( 'id' => (int) $readback->get_id(), 'status' => (string) $readback->get_status() ),
			'readback_verified' => true,
			'_rollback' => array( 'action' => 'shop.order_update', 'payload' => array( 'id' => (int) $readback->get_id(), 'status' => $before, 'expected_fingerprint' => Fingerprint::make( array( 'id' => (int) $readback->get_id(), 'status' => $status ) ) ) ),
		);
	}
}
