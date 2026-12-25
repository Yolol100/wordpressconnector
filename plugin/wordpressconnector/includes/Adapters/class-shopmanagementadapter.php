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
	 * Change one order status; the returned before-image is a rollback request.
	 *
	 * @param array $payload Order ID and target status.
	 * @param array $context Execution context.
	 * @return array Status change result.
	 */
	public function update_order( array $payload, array $context ): array {
		$this->require_woocommerce();
		if ( array_diff( array_keys( $payload ), array( 'id', 'status' ) ) || ! is_int( $payload['id'] ?? null ) || $payload['id'] < 1 ) {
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
		$after = array( 'id' => (int) $order->get_id(), 'status' => $status );
		if ( ! empty( $context['dry_run'] ) ) {
			return array( 'before' => $state, 'after' => $after, '_current_fingerprint' => Fingerprint::make( $state ) );
		}
		if ( $before !== $status ) {
			$order->update_status( $status );
		}
		$readback = wc_get_order( $payload['id'] );
		if ( ! $readback || (string) $readback->get_status() !== $status ) {
			throw new RuntimeException( 'WooCommerce order status readback failed.' );
		}
		return array(
			'order' => array( 'id' => (int) $readback->get_id(), 'status' => (string) $readback->get_status() ),
			'readback_verified' => true,
			'_rollback' => array( 'action' => 'shop.order_update', 'payload' => array( 'id' => (int) $readback->get_id(), 'status' => $before ) ),
		);
	}
}
