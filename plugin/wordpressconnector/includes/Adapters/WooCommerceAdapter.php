<?php
/**
 * Registers and handles Woo Commerce connector actions.
 *
 * @package WordPressConnector
 */

declare( strict_types = 1 );

namespace Webactueel\WordPressConnector\Adapters;

use RuntimeException;
use Webactueel\WordPressConnector\Runtime\Registry;
use Webactueel\WordPressConnector\Support\Fingerprint;
use Webactueel\WordPressConnector\Support\Input;

require_once __DIR__ . '/trait-woocommerceadapteractions.php';

/**
 * Registers and handles Woo Commerce connector actions.
 */
final class WooCommerceAdapter {
	use WooCommerceAdapterActions {
		customer_get_compat as public customerGet;
		shipping_zone_list_compat as public shippingZoneList;
		shipping_zone_get_compat as public shippingZoneGet;
		tax_rate_list_compat as public taxRateList;
		order_list as orderList;
		order_get as orderGet;
		tax_class_list as taxClassList;
		product_list as productList;
		product_get as productGet;
		product_create as productCreate;
		product_update as productUpdate;
		product_delete as productDelete;
		variation_list as variationList;
		variation_get as variationGet;
		variation_create as variationCreate;
		variation_update as variationUpdate;
		attribute_list as attributeList;
		attribute_create as attributeCreate;
		attribute_update as attributeUpdate;
		attribute_delete as attributeDelete;
		coupon_list as couponList;
		coupon_get as couponGet;
		coupon_create as couponCreate;
		coupon_update as couponUpdate;
	}

	/**
	 * Register connector actions and their handlers.
	 *
	 * @param Registry $registry Action registry to extend.
	 */
	public function register( Registry $registry ): void {
		$registry->register(
			'woocommerce.order.list',
			array( $this, 'orderList' ),
			array(
				'privileged'  => true,
				'sensitive'   => true,
				'capability'  => 'manage_woocommerce',
				'description' => 'List bounded WooCommerce order summaries without billing, shipping or line-item details.',
			)
		);
		$registry->register(
			'woocommerce.order.get',
			array( $this, 'orderGet' ),
			array(
				'privileged'  => true,
				'sensitive'   => true,
				'capability'  => 'manage_woocommerce',
				'description' => 'Read one WooCommerce order summary; personal data is omitted unless explicitly requested.',
			)
		);
		$registry->register(
			'woocommerce.customer.get',
			array( $this, 'customerGet' ),
			array(
				'privileged'  => true,
				'sensitive'   => true,
				'capability'  => 'manage_woocommerce',
				'description' => 'Read one WooCommerce customer summary; contact and address data requires an explicit per-customer request.',
			)
		);
		$registry->register(
			'woocommerce.shipping_zone.list',
			array( $this, 'shippingZoneList' ),
			array(
				'privileged'  => true,
				'capability'  => 'manage_woocommerce',
				'description' => 'List WooCommerce shipping zones and geographic locations without shipping method settings.',
			)
		);
		$registry->register(
			'woocommerce.shipping_zone.get',
			array( $this, 'shippingZoneGet' ),
			array(
				'privileged'  => true,
				'capability'  => 'manage_woocommerce',
				'description' => 'Read one WooCommerce shipping zone and geographic locations without shipping method settings.',
			)
		);
		$registry->register(
			'woocommerce.tax_class.list',
			array( $this, 'taxClassList' ),
			array(
				'privileged'  => true,
				'capability'  => 'manage_woocommerce',
				'description' => 'List WooCommerce tax classes.',
			)
		);
		$registry->register(
			'woocommerce.tax_rate.list',
			array( $this, 'taxRateList' ),
			array(
				'privileged'  => true,
				'capability'  => 'manage_woocommerce',
				'description' => 'List bounded WooCommerce tax rates for a registered tax class.',
			)
		);
		$registry->register( 'woocommerce.product.list', array( $this, 'productList' ), array( 'description' => 'List WooCommerce products through WooCommerce CRUD.' ) );
		$registry->register( 'woocommerce.product.get', array( $this, 'productGet' ), array( 'description' => 'Read a WooCommerce product.' ) );
		$registry->register(
			'woocommerce.product.create',
			array( $this, 'productCreate' ),
			array(
				'mutation'    => true,
				'description' => 'Create a WooCommerce product.',
			)
		);
		$registry->register(
			'woocommerce.product.update',
			array( $this, 'productUpdate' ),
			array(
				'mutation'    => true,
				'description' => 'Update a WooCommerce product.',
			)
		);
		$registry->register(
			'woocommerce.product.delete',
			array( $this, 'productDelete' ),
			array(
				'mutation'    => true,
				'privileged'  => true,
				'capability'  => 'manage_woocommerce',
				'description' => 'Delete a WooCommerce product only after its complete state is captured as a restorable snapshot package; restore recreates the product under a new ID.',
			)
		);
		$registry->register( 'woocommerce.variation.list', array( $this, 'variationList' ), array( 'description' => 'List product variations.' ) );
		$registry->register( 'woocommerce.variation.get', array( $this, 'variationGet' ), array( 'description' => 'Read a product variation.' ) );
		$registry->register(
			'woocommerce.variation.create',
			array( $this, 'variationCreate' ),
			array(
				'mutation'    => true,
				'description' => 'Create a product variation.',
			)
		);
		$registry->register(
			'woocommerce.variation.update',
			array( $this, 'variationUpdate' ),
			array(
				'mutation'    => true,
				'description' => 'Update a product variation.',
			)
		);
		$registry->register( 'woocommerce.attribute.list', array( $this, 'attributeList' ), array( 'description' => 'List global WooCommerce product attributes.' ) );
		$registry->register(
			'woocommerce.attribute.create',
			array( $this, 'attributeCreate' ),
			array(
				'mutation'    => true,
				'description' => 'Create a global WooCommerce product attribute.',
			)
		);
		$registry->register(
			'woocommerce.attribute.update',
			array( $this, 'attributeUpdate' ),
			array(
				'mutation'    => true,
				'description' => 'Update a global WooCommerce product attribute.',
			)
		);
		$registry->register(
			'woocommerce.attribute.delete',
			array( $this, 'attributeDelete' ),
			array(
				'mutation'    => true,
				'privileged'  => true,
				'description' => 'Delete a global WooCommerce product attribute.',
			)
		);
		$registry->register(
			'woocommerce.coupon.list',
			array( $this, 'couponList' ),
			array(
				'privileged'  => true,
				'description' => 'List WooCommerce coupons without customer/order data.',
			)
		);
		$registry->register(
			'woocommerce.coupon.get',
			array( $this, 'couponGet' ),
			array(
				'privileged'  => true,
				'description' => 'Read a WooCommerce coupon.',
			)
		);
		$registry->register(
			'woocommerce.coupon.create',
			array( $this, 'couponCreate' ),
			array(
				'mutation'    => true,
				'privileged'  => true,
				'description' => 'Create a WooCommerce coupon.',
			)
		);
		$registry->register(
			'woocommerce.coupon.update',
			array( $this, 'couponUpdate' ),
			array(
				'mutation'    => true,
				'privileged'  => true,
				'description' => 'Update a WooCommerce coupon.',
			)
		);
	}

	/**
	 * Handle the customer get connector action.
	 *
	 * @param array $payload Request parameters.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function customer_get( array $payload ): array {
		$this->assert_woo();
		if ( ! class_exists( 'WC_Customer' ) ) {
			throw new RuntimeException( 'WooCommerce customer API is unavailable.' );
		}
		$id   = array_key_exists( 'id', $payload ) ? $this->positive_integer_id( $payload['id'], 'A WooCommerce customer account id is required.' ) : 0;
		$user = $id > 0 ? get_user_by( 'id', $id ) : false;
		if ( ! $user ) {
			throw new RuntimeException( 'A WooCommerce customer account id is required.' );
		}
		$customer = new \WC_Customer( $id );
		if ( ! $customer->get_id() ) {
			throw new RuntimeException( 'WooCommerce customer not found.' );
		}
		$role = (string) $customer->get_role();
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Public extension hook is already used by consumers; retain its established name.
		$customer_roles = function_exists( 'apply_filters' ) ? apply_filters( 'wpc_connector_woocommerce_customer_roles', array( 'customer', 'subscriber' ) ) : array( 'customer', 'subscriber' );
		if ( ! is_array( $customer_roles ) ) {
			$customer_roles = array( 'customer', 'subscriber' );
		}
		$has_order_history = method_exists( $customer, 'get_order_count' ) && (int) $customer->get_order_count() > 0;
		if ( ! in_array( $role, $customer_roles, true ) && ! $has_order_history ) {
			throw new RuntimeException( 'A WooCommerce customer account id is required.' );
		}
		$snapshot = array(
			'id'                 => (int) $customer->get_id(),
			'is_paying_customer' => (bool) $customer->get_is_paying_customer(),
			'order_count'        => (int) $customer->get_order_count(),
			'total_spent'        => (string) $customer->get_total_spent(),
		);
		if ( Input::bool( $payload, 'include_personal_data', false ) ) {
			$snapshot['email']      = (string) $customer->get_email();
			$snapshot['first_name'] = (string) $customer->get_first_name();
			$snapshot['last_name']  = (string) $customer->get_last_name();
			$snapshot['billing']    = $this->customer_address_snapshot( $customer->get_billing() );
			$snapshot['shipping']   = $this->customer_address_snapshot( $customer->get_shipping() );
		}
		return array(
			'customer'    => $snapshot,
			'fingerprint' => Fingerprint::make( $snapshot ),
		);
	}

	/**
	 * Handle the shipping zone list connector action.
	 *
	 * @param array $payload Request parameters.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function shipping_zone_list( array $payload = array() ): array {
		global $wpdb;
		$this->assert_woo();
		if (
			! class_exists( 'WC_Shipping_Zones' ) ||
			! method_exists( 'WC_Shipping_Zones', 'get_zone' ) ||
			! isset( $wpdb ) ||
			! is_object( $wpdb ) ||
			! method_exists( $wpdb, 'prepare' ) ||
			! method_exists( $wpdb, 'get_results' ) ||
			! method_exists( $wpdb, 'get_var' )
		) {
			throw new RuntimeException( 'WooCommerce shipping zone API is unavailable.' );
		}
		$limit = isset( $payload['per_page'] ) ? max( 1, min( 50, (int) $payload['per_page'] ) ) : 25;
		$page  = isset( $payload['page'] ) ? max( 1, min( 100000, (int) $payload['page'] ) ) : 1;
		$table = $wpdb->prefix . 'woocommerce_shipping_zones';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared bounded live WooCommerce count; caching may return stale state.
		$total_value = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE `zone_id` > %d', $table, 0 ) );
		if ( null === $total_value || false === $total_value ) {
			throw new RuntimeException( 'WooCommerce shipping zones could not be counted.' );
		}
		$total = (int) $total_value + 1;
		$pages = max( 1, (int) ceil( $total / $limit ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared bounded live WooCommerce zone listing; avoid stale zone reads.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT `zone_id`, `zone_name`, `zone_order` FROM %i WHERE `zone_id` > 0 ORDER BY `zone_order` ASC, `zone_id` ASC LIMIT %d OFFSET %d',
				$table,
				$limit,
				( $page - 1 ) * $limit
			)
		);
		if ( ! is_array( $rows ) ) {
			throw new RuntimeException( 'WooCommerce shipping zones could not be read.' );
		}
		$zones = array();
		foreach ( $rows as $row ) {
			if ( is_object( $row ) && isset( $row->zone_id, $row->zone_name, $row->zone_order ) ) {
				$zones[] = $this->shipping_zone_snapshot( (int) $row->zone_id, (string) $row->zone_name, (int) $row->zone_order );
			}
		}
		if ( $page === $pages && method_exists( 'WC_Shipping_Zones', 'get_zone' ) ) {
			$default_zone = \WC_Shipping_Zones::get_zone( 0 );
			if ( $default_zone instanceof \WC_Shipping_Zone ) {
				$zones[] = $this->shipping_zone_snapshot( 0, (string) $default_zone->get_zone_name(), (int) $default_zone->get_zone_order() );
			}
		}
		return array(
			'zones'    => $zones,
			'page'     => $page,
			'per_page' => $limit,
			'total'    => $total,
			'pages'    => $pages,
		);
	}

	/**
	 * Handle the shipping zone get connector action.
	 *
	 * @param array $payload Request parameters.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function shipping_zone_get( array $payload ): array {
		$this->assert_woo();
		$id_value = $payload['id'] ?? null;
		if ( ! is_int( $id_value ) && ( ! is_string( $id_value ) || 1 !== preg_match( '/^(0|[1-9][0-9]*)$/D', $id_value ) ) ) {
			throw new RuntimeException( 'A valid shipping zone id is required.' );
		}
		$validated_id = filter_var( (string) $id_value, FILTER_VALIDATE_INT );
		global $wpdb;
		if (
			false === $validated_id ||
			$validated_id < 0 ||
			! class_exists( 'WC_Shipping_Zones' ) ||
			! isset( $wpdb ) ||
			! is_object( $wpdb ) ||
			! method_exists( $wpdb, 'prepare' ) ||
			! method_exists( $wpdb, 'get_results' ) ||
			! method_exists( $wpdb, 'get_var' )
		) {
			throw new RuntimeException( 'A valid shipping zone id is required.' );
		}
		$id = (int) $validated_id;
		if ( 0 === $id ) {
			$zone = \WC_Shipping_Zones::get_zone( 0 );
			if ( ! $zone instanceof \WC_Shipping_Zone ) {
				throw new RuntimeException( 'WooCommerce shipping zone not found.' );
			}
			$snapshot = $this->shipping_zone_snapshot( 0, (string) $zone->get_zone_name(), (int) $zone->get_zone_order() );
		} else {
			$table = $wpdb->prefix . 'woocommerce_shipping_zones';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared exact-ID WooCommerce zone lookup must return current data.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT `zone_id`, `zone_name`, `zone_order` FROM %i WHERE `zone_id` = %d LIMIT 1', $table, $id ) );
			if (
				! is_array( $rows ) ||
				empty( $rows[0] ) ||
				! is_object( $rows[0] ) ||
				! isset( $rows[0]->zone_id, $rows[0]->zone_name, $rows[0]->zone_order )
			) {
				throw new RuntimeException( 'WooCommerce shipping zone not found.' );
			}
			$snapshot = $this->shipping_zone_snapshot( (int) $rows[0]->zone_id, (string) $rows[0]->zone_name, (int) $rows[0]->zone_order );
		}
		return array(
			'zone'        => $snapshot,
			'fingerprint' => Fingerprint::make( $snapshot ),
		);
	}

	/**
	 * Handle the tax rate list connector action.
	 *
	 * @param array $payload Request parameters.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function tax_rate_list( array $payload ): array {
		global $wpdb;
		$this->assert_woo();
		if (
			! class_exists( 'WC_Tax' ) ||
			! method_exists( 'WC_Tax', 'get_tax_class_slugs' ) ||
			! isset( $wpdb ) ||
			! is_object( $wpdb ) ||
			! method_exists( $wpdb, 'prepare' ) ||
			! method_exists( $wpdb, 'get_results' ) ||
			! method_exists( $wpdb, 'get_var' )
		) {
			throw new RuntimeException( 'WooCommerce tax rate API is unavailable.' );
		}
		$class         = isset( $payload['tax_class'] ) ? sanitize_title( (string) $payload['tax_class'] ) : '';
		$valid_classes = array( '' => true );
		foreach ( \WC_Tax::get_tax_class_slugs() as $slug ) {
			$valid_classes[ (string) $slug ] = true;
		}
		if ( ! isset( $valid_classes[ $class ] ) ) {
			throw new RuntimeException( 'Unknown WooCommerce tax class.' );
		}
		$limit           = isset( $payload['per_page'] ) ? max( 1, min( 50, (int) $payload['per_page'] ) ) : 25;
		$page            = isset( $payload['page'] ) ? max( 1, min( 100000, (int) $payload['page'] ) ) : 1;
		$offset          = ( $page - 1 ) * $limit;
		$rates_table     = $wpdb->prefix . 'woocommerce_tax_rates';
		$locations_table = $wpdb->prefix . 'woocommerce_tax_rate_locations';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared WooCommerce tax count must reflect latest tax settings.
		$total_value = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE `tax_rate_class` = %s', $rates_table, $class ) );
		if ( null === $total_value || false === $total_value ) {
			throw new RuntimeException( 'WooCommerce tax rates could not be counted.' );
		}
		$total = (int) $total_value;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared bounded tax-rate listing must reflect latest tax settings.
		$rate_rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT `tax_rate_id`, `tax_rate_country`, `tax_rate_state`, `tax_rate`, `tax_rate_name`, `tax_rate_priority`, `tax_rate_compound`, `tax_rate_shipping`, `tax_rate_order` FROM %i WHERE `tax_rate_class` = %s ORDER BY `tax_rate_order` ASC, `tax_rate_id` ASC LIMIT %d OFFSET %d',
				$rates_table,
				$class,
				$limit,
				$offset
			)
		);
		if ( ! is_array( $rate_rows ) ) {
			throw new RuntimeException( 'WooCommerce tax rates could not be read.' );
		}
		$rate_ids = array();
		foreach ( $rate_rows as $rate_row ) {
			if ( is_object( $rate_row ) && isset( $rate_row->tax_rate_id ) ) {
				$rate_ids[] = (int) $rate_row->tax_rate_id;
			}
		}
		$location_counts = array();
		if ( $rate_ids ) {
			$placeholders = implode( ',', array_fill( 0, count( $rate_ids ), '%d' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared bounded tax-location count uses live rate IDs.
			$count_rows = $wpdb->get_results(
				$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- %i plus count($rate_ids) trusted %d placeholders; exact arguments supplied by spread.
					'SELECT `tax_rate_id`, COUNT(*) AS `location_count` FROM %i WHERE `tax_rate_id` IN (' . $placeholders . ') GROUP BY `tax_rate_id`', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $placeholders contains only internally generated %d markers; all IDs are separately bound by prepare().
					$locations_table,
					...array_map( 'intval', $rate_ids )
				)
			);
			if ( ! is_array( $count_rows ) ) {
				throw new RuntimeException( 'WooCommerce tax rate locations could not be counted.' );
			}
			foreach ( $count_rows as $count_row ) {
				if ( is_object( $count_row ) && isset( $count_row->tax_rate_id, $count_row->location_count ) ) {
					$location_counts[ (int) $count_row->tax_rate_id ] = (int) $count_row->location_count;
				}
			}
		}
		$items = array();
		foreach ( $rate_rows as $rate ) {
			$snapshot       = $this->tax_rate_snapshot( $rate );
			$rate_id        = isset( $rate->tax_rate_id ) ? (int) $rate->tax_rate_id : 0;
			$location_count = $location_counts[ $rate_id ] ?? 0;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared bounded tax-location list must reflect latest tax settings.
			$locations = $location_count > 0 ? $wpdb->get_results(
				$wpdb->prepare(
					'SELECT `location_type`, `location_code` FROM %i WHERE `tax_rate_id` = %d ORDER BY `location_type` ASC, `location_code` ASC LIMIT %d',
					$locations_table,
					$rate_id,
					100
				)
			) : array();
			if ( ! is_array( $locations ) ) {
				throw new RuntimeException( 'WooCommerce tax rate locations could not be read.' );
			}
			$snapshot['locations'] = array();
			foreach ( $locations as $location ) {
				if ( is_object( $location ) && isset( $location->location_type, $location->location_code ) ) {
					$snapshot['locations'][] = array(
						'type' => (string) $location->location_type,
						'code' => (string) $location->location_code,
					);
				}
			}
			$snapshot['location_count']      = $location_count;
			$snapshot['locations_truncated'] = $location_count > count( $snapshot['locations'] );
			$items[]                         = $snapshot;
		}
		return array(
			'tax_class' => $class,
			'rates'     => $items,
			'page'      => $page,
			'per_page'  => $limit,
			'total'     => $total,
			'pages'     => (int) ceil( $total / $limit ),
		);
	}

	/**
	 * Require the WooCommerce runtime to be available.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	private function assert_woo(): void {
		if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'wc_get_product' ) ) {
			throw new RuntimeException( 'WooCommerce is not active.' );
		}
	}

	/**
	 * Handle internal product logic.
	 *
	 * @param array $payload Request parameters.
	 *
	 * @return \WC_Product Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	private function product( array $payload ): \WC_Product {
		$this->assert_woo();
		try {
			$id = Input::positive_id( $payload['id'] ?? null );
		} catch ( RuntimeException $error ) {
			throw new RuntimeException( 'Product not found.' );
		}
		$product = wc_get_product( $id );
		if ( ! $product instanceof \WC_Product ) {
			throw new RuntimeException( 'Product not found.' );
		}
		return $product;
	}

	/**
	 * Handle internal variation logic.
	 *
	 * @param array $payload Request parameters.
	 *
	 * @return \WC_Product_Variation Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	private function variation( array $payload ): \WC_Product_Variation {
		$this->assert_woo();
		try {
			$id = Input::positive_id( $payload['id'] ?? null );
		} catch ( RuntimeException $error ) {
			throw new RuntimeException( 'Variation not found.' );
		}
		$variation = wc_get_product( $id );
		if ( ! $variation instanceof \WC_Product_Variation ) {
			throw new RuntimeException( 'Variation not found.' );
		}
		return $variation;
	}

	/**
	 * Handle internal new product logic.
	 *
	 * @param string $type Value used by this operation.
	 *
	 * @return \WC_Product Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	private function new_product( string $type ): \WC_Product {
		switch ( $type ) {
			case 'variable':
				return new \WC_Product_Variable();
			case 'grouped':
				return new \WC_Product_Grouped();
			case 'external':
				return new \WC_Product_External();
			case 'simple':
				return new \WC_Product_Simple();
			case 'variation':
				throw new RuntimeException( 'Unsupported product type.' );
			default:
				$class = \WC_Product_Factory::get_product_classname( 0, $type );
				if ( is_subclass_of( $class, \WC_Product::class ) && ! is_a( $class, \WC_Product_Variation::class, true ) ) {
					$product = new $class();
					// The factory falls back to a simple product for unknown types.
					if ( $type === $product->get_type() ) {
						return $product;
					}
				}
				throw new RuntimeException( 'Unsupported product type.' );
		}
	}

	/**
	 * Handle internal apply product logic.
	 *
	 * @param \WC_Product $product Value used by this operation.
	 * @param array       $payload Request parameters.
	 */
	private function apply_product( \WC_Product $product, array $payload ): void {
		$this->validate_prices( $payload );
		$setters = array(
			'name'               => 'set_name',
			'slug'               => 'set_slug',
			'status'             => 'set_status',
			'featured'           => 'set_featured',
			'catalog_visibility' => 'set_catalog_visibility',
			'description'        => 'set_description',
			'short_description'  => 'set_short_description',
			'sku'                => 'set_sku',
			'regular_price'      => 'set_regular_price',
			'sale_price'         => 'set_sale_price',
			'tax_status'         => 'set_tax_status',
			'tax_class'          => 'set_tax_class',
			'manage_stock'       => 'set_manage_stock',
			'stock_quantity'     => 'set_stock_quantity',
			'stock_status'       => 'set_stock_status',
			'backorders'         => 'set_backorders',
			'sold_individually'  => 'set_sold_individually',
			'weight'             => 'set_weight',
			'length'             => 'set_length',
			'width'              => 'set_width',
			'height'             => 'set_height',
			'shipping_class_id'  => 'set_shipping_class_id',
			'reviews_allowed'    => 'set_reviews_allowed',
			'purchase_note'      => 'set_purchase_note',
			'menu_order'         => 'set_menu_order',
			'parent_id'          => 'set_parent_id',
			'image_id'           => 'set_image_id',
			'virtual'            => 'set_virtual',
			'downloadable'       => 'set_downloadable',
			'download_limit'     => 'set_download_limit',
			'download_expiry'    => 'set_download_expiry',
		);
		foreach ( $setters as $key => $method ) {
			if ( array_key_exists( $key, $payload ) && method_exists( $product, $method ) ) {
				$product->{$method}( $payload[ $key ] );
			}
		}

		if ( array_key_exists( 'date_on_sale_from', $payload ) ) {
			$product->set_date_on_sale_from( $payload['date_on_sale_from'] ? $payload['date_on_sale_from'] : null );
		}
		if ( array_key_exists( 'date_on_sale_to', $payload ) ) {
			$product->set_date_on_sale_to( $payload['date_on_sale_to'] ? $payload['date_on_sale_to'] : null );
		}
		if ( isset( $payload['category_ids'] ) ) {
			$product->set_category_ids( array_map( 'intval', (array) $payload['category_ids'] ) );
		}
		if ( isset( $payload['tag_ids'] ) ) {
			$product->set_tag_ids( array_map( 'intval', (array) $payload['tag_ids'] ) );
		}
		if ( isset( $payload['gallery_image_ids'] ) ) {
			$product->set_gallery_image_ids( array_map( 'intval', (array) $payload['gallery_image_ids'] ) );
		}
		if ( isset( $payload['upsell_ids'] ) ) {
			$product->set_upsell_ids( array_map( 'intval', (array) $payload['upsell_ids'] ) );
		}
		if ( isset( $payload['cross_sell_ids'] ) ) {
			$product->set_cross_sell_ids( array_map( 'intval', (array) $payload['cross_sell_ids'] ) );
		}
		if ( isset( $payload['default_attributes'] ) && method_exists( $product, 'set_default_attributes' ) ) {
			$product->set_default_attributes( (array) $payload['default_attributes'] );
		}
		if ( isset( $payload['attributes'] ) && is_array( $payload['attributes'] ) ) {
			$product->set_attributes( $this->build_attributes( $payload['attributes'] ) );
		}
		if ( isset( $payload['downloads'] ) && is_array( $payload['downloads'] ) ) {
			$product->set_downloads( $this->build_downloads( $payload['downloads'] ) );
		}

		if ( $product instanceof \WC_Product_External ) {
			if ( isset( $payload['external_url'] ) ) {
				$product->set_product_url( (string) $payload['external_url'] );
			}
			if ( isset( $payload['button_text'] ) ) {
				$product->set_button_text( (string) $payload['button_text'] );
			}
		}
		if ( $product instanceof \WC_Product_Grouped && isset( $payload['children'] ) ) {
			$product->set_children( array_map( 'intval', (array) $payload['children'] ) );
		}
	}

	/**
	 * Handle internal apply variation logic.
	 *
	 * @param \WC_Product_Variation $variation Value used by this operation.
	 * @param array                 $payload Request parameters.
	 * @throws RuntimeException When requested attributes do not have the expected mapping shape.
	 */
	private function apply_variation( \WC_Product_Variation $variation, array $payload ): void {
		$this->validate_prices( $payload );
		if ( array_key_exists( 'attributes', $payload ) ) {
			if ( ! is_array( $payload['attributes'] ) ) {
				throw new RuntimeException( 'Invalid input: variation attributes must be a name-to-string mapping.' );
			}
			foreach ( $payload['attributes'] as $name => $value ) {
				if ( ! is_string( $name ) || '' === $name || ! is_string( $value ) ) {
					throw new RuntimeException( 'Invalid input: variation attributes must be a name-to-string mapping.' );
				}
			}
		}
		$setters = array(
			'status'          => 'set_status',
			'sku'             => 'set_sku',
			'regular_price'   => 'set_regular_price',
			'sale_price'      => 'set_sale_price',
			'tax_status'      => 'set_tax_status',
			'tax_class'       => 'set_tax_class',
			'manage_stock'    => 'set_manage_stock',
			'stock_quantity'  => 'set_stock_quantity',
			'stock_status'    => 'set_stock_status',
			'backorders'      => 'set_backorders',
			'weight'          => 'set_weight',
			'length'          => 'set_length',
			'width'           => 'set_width',
			'height'          => 'set_height',
			'image_id'        => 'set_image_id',
			'virtual'         => 'set_virtual',
			'downloadable'    => 'set_downloadable',
			'download_limit'  => 'set_download_limit',
			'download_expiry' => 'set_download_expiry',
			'description'     => 'set_description',
		);
		foreach ( $setters as $key => $method ) {
			if ( array_key_exists( $key, $payload ) ) {
				$variation->{$method}( $payload[ $key ] );
			}
		}
		if ( isset( $payload['attributes'] ) ) {
			$variation->set_attributes( (array) $payload['attributes'] );
		}
		if ( isset( $payload['downloads'] ) && is_array( $payload['downloads'] ) ) {
			$variation->set_downloads( $this->build_downloads( $payload['downloads'] ) );
		}
		if ( array_key_exists( 'date_on_sale_from', $payload ) ) {
			$variation->set_date_on_sale_from( $payload['date_on_sale_from'] ? $payload['date_on_sale_from'] : null );
		}
		if ( array_key_exists( 'date_on_sale_to', $payload ) ) {
			$variation->set_date_on_sale_to( $payload['date_on_sale_to'] ? $payload['date_on_sale_to'] : null );
		}
	}

	/**
	 * Reject negative and malformed prices before invoking WooCommerce setters.
	 * An empty string deliberately removes a price.
	 * @param array $payload Requested product or variation fields.
	 * @throws RuntimeException When a price is not a finite nonnegative decimal.
	 */
	private function validate_prices( array $payload ): void {
		foreach ( array( 'regular_price', 'sale_price' ) as $field ) {
			if ( ! array_key_exists( $field, $payload ) || '' === $payload[ $field ] ) {
				continue;
			}
			$value = $payload[ $field ];
			if ( ( ! is_int( $value ) && ! is_float( $value ) && ! is_string( $value ) )
				|| ! is_numeric( $value ) || ! is_finite( (float) $value ) || (float) $value < 0
				|| ( is_string( $value ) && ! preg_match( '/^(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)\z/', $value ) ) ) {
				throw new RuntimeException( 'Invalid input: regular_price and sale_price must be finite nonnegative decimals or empty strings.' );
			}
		}
	}

	/**
	 * Handle internal order snapshot logic.
	 *
	 * @param \WC_Order $order Value used by this operation.
	 * @param bool      $include_personal_data Value used by this operation.
	 * @param bool      $include_items Value used by this operation.
	 *
	 * @return array Result of this operation.
	 */
	private function order_snapshot( \WC_Order $order, bool $include_personal_data, bool $include_items = true ): array {
		$item_details = $include_items
			? $this->order_items_snapshot( $order )
			: array(
				'items'           => array(),
				'item_count'      => 0,
				'items_truncated' => false,
			);
		$snapshot     = array(
			'id'              => (int) $order->get_id(),
			'status'          => (string) $order->get_status(),
			'currency'        => (string) $order->get_currency(),
			'total'           => (string) $order->get_total(),
			'total_tax'       => (string) $order->get_total_tax(),
			'shipping_total'  => (string) $order->get_shipping_total(),
			'discount_total'  => (string) $order->get_discount_total(),
			'date_created'    => $this->date_value( $order->get_date_created() ),
			'date_modified'   => $this->date_value( $order->get_date_modified() ),
			'payment_method'  => (string) $order->get_payment_method(),
			'shipping_method' => (string) $order->get_shipping_method(),
		);
		if ( $include_items ) {
			$snapshot['items']           = $item_details['items'];
			$snapshot['item_count']      = $item_details['item_count'];
			$snapshot['items_truncated'] = $item_details['items_truncated'];
		}
		if ( $include_personal_data ) {
			$snapshot['customer_id'] = (int) $order->get_customer_id();
			$snapshot['billing']     = array(
				'first_name' => (string) $order->get_billing_first_name(),
				'last_name'  => (string) $order->get_billing_last_name(),
				'company'    => (string) $order->get_billing_company(),
				'address_1'  => (string) $order->get_billing_address_1(),
				'address_2'  => (string) $order->get_billing_address_2(),
				'city'       => (string) $order->get_billing_city(),
				'state'      => (string) $order->get_billing_state(),
				'postcode'   => (string) $order->get_billing_postcode(),
				'country'    => (string) $order->get_billing_country(),
				'email'      => (string) $order->get_billing_email(),
				'phone'      => (string) $order->get_billing_phone(),
			);
			$snapshot['shipping']    = array(
				'first_name' => (string) $order->get_shipping_first_name(),
				'last_name'  => (string) $order->get_shipping_last_name(),
				'company'    => (string) $order->get_shipping_company(),
				'address_1'  => (string) $order->get_shipping_address_1(),
				'address_2'  => (string) $order->get_shipping_address_2(),
				'city'       => (string) $order->get_shipping_city(),
				'state'      => (string) $order->get_shipping_state(),
				'postcode'   => (string) $order->get_shipping_postcode(),
				'country'    => (string) $order->get_shipping_country(),
			);
		}
		return $snapshot;
	}

	/**
	 * Handle internal order items snapshot logic.
	 *
	 * @param \WC_Order $order Value used by this operation.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	private function order_items_snapshot( \WC_Order $order ): array {
		$selection    = $this->bounded_core_order_item_ids( $order );
		$selected_ids = $selection['ids'];

		if ( $selected_ids && ! class_exists( 'WC_Order_Factory' ) ) {
			throw new RuntimeException( 'WooCommerce order item factory is unavailable.' );
		}

		$items = array();
		foreach ( $selected_ids as $item_id ) {
			try {
				$item = \WC_Order_Factory::get_order_item( $item_id );
			} catch ( \Throwable $error ) {
				throw new RuntimeException( 'WooCommerce order items could not be read.' );
			}
			if ( ! $item instanceof \WC_Order_Item_Product || (int) $item->get_order_id() !== (int) $order->get_id() ) {
				throw new RuntimeException( 'WooCommerce order items could not be read.' );
			}

			$items[] = array(
				'product_id'   => (int) $item->get_product_id(),
				'variation_id' => (int) $item->get_variation_id(),
				'name'         => (string) $item->get_name(),
				'quantity'     => (int) $item->get_quantity(),
				'subtotal'     => (string) $item->get_subtotal(),
				'total'        => (string) $item->get_total(),
			);
		}

		return array(
			'items'           => $items,
			'item_count'      => $selection['total'],
			'items_truncated' => $selection['truncated'],
		);
	}

	/**
	 * Handle internal bounded core order item ids logic.
	 *
	 * @param \WC_Order $order Value used by this operation.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	private function bounded_core_order_item_ids( \WC_Order $order ): array {
		if ( ! method_exists( $order, 'get_data_store' ) ) {
			throw new RuntimeException( 'WooCommerce bounded order item data store API is unavailable.' );
		}

		$data_store = $order->get_data_store();
		if ( ! is_object( $data_store ) || ! method_exists( $data_store, 'get_current_class_name' ) ) {
			throw new RuntimeException( 'WooCommerce bounded order item data store API is unavailable.' );
		}

		$data_store_class = ltrim( (string) $data_store->get_current_class_name(), '\\' );
		$core_data_stores = array(
			'WC_Order_Data_Store_CPT',
			'Automattic\\WooCommerce\\Internal\\DataStores\\Orders\\OrdersTableDataStore',
		);
		if ( ! in_array( $data_store_class, $core_data_stores, true ) ) {
			throw new RuntimeException( 'WooCommerce bounded order item data store API is unavailable.' );
		}

		global $wpdb;
		if ( ! is_object( $wpdb ) || ! isset( $wpdb->prefix ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_var' ) || ! method_exists( $wpdb, 'get_col' ) ) {
			throw new RuntimeException( 'WooCommerce bounded order item query API is unavailable.' );
		}

		$order_id = (int) $order->get_id();
		if ( $order_id < 1 ) {
			throw new RuntimeException( 'WooCommerce order items could not be read.' );
		}
		$table = (string) $wpdb->prefix . 'woocommerce_order_items';

		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded order-item count uses prepared SQL and requires fresh data.
			$total_raw = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(*) FROM %i WHERE order_id = %d AND order_item_type = %s',
					$table,
					$order_id,
					'line_item'
				)
			);
		} catch ( \Throwable $error ) {
			throw new RuntimeException( 'WooCommerce order items could not be read.' );
		}

		if ( ! is_numeric( $total_raw ) || (int) $total_raw < 0 ) {
			throw new RuntimeException( 'WooCommerce order items could not be read.' );
		}
		$total = (int) $total_raw;
		if ( $total > 10000 ) {
			throw new RuntimeException( 'WooCommerce order item count exceeds the safety limit.' );
		}

		if ( 0 === $total ) {
			return array(
				'ids'       => array(),
				'total'     => 0,
				'truncated' => false,
			);
		}

		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded order-item ID lookup uses prepared SQL and requires fresh data.
			$raw_item_ids = $wpdb->get_col(
				$wpdb->prepare(
					'SELECT order_item_id FROM %i WHERE order_id = %d AND order_item_type = %s ORDER BY order_item_id ASC LIMIT %d',
					$table,
					$order_id,
					'line_item',
					50
				)
			);
		} catch ( \Throwable $error ) {
			throw new RuntimeException( 'WooCommerce order items could not be read.' );
		}

		if ( ! is_array( $raw_item_ids ) || ( isset( $wpdb->last_error ) && '' !== (string) $wpdb->last_error ) ) {
			throw new RuntimeException( 'WooCommerce order items could not be read.' );
		}

		$item_ids = array();
		foreach ( $raw_item_ids as $item_id ) {
			if ( ! is_int( $item_id ) && ( ! is_string( $item_id ) || 1 !== preg_match( '/^[1-9][0-9]*$/D', $item_id ) ) ) {
				throw new RuntimeException( 'WooCommerce order items could not be read.' );
			}
			$validated_id = filter_var( (string) $item_id, FILTER_VALIDATE_INT );
			if ( false === $validated_id || $validated_id < 1 ) {
				throw new RuntimeException( 'WooCommerce order items could not be read.' );
			}
			$item_ids[ (int) $validated_id ] = (int) $validated_id;
		}

		$item_ids = array_values( $item_ids );
		if ( count( $item_ids ) !== min( 50, $total ) ) {
			throw new RuntimeException( 'WooCommerce order items could not be read.' );
		}

		return array(
			'ids'       => $item_ids,
			'total'     => $total,
			'truncated' => $total > 50,
		);
	}

	/**
	 * Handle internal positive integer id logic.
	 *
	 * @param mixed  $value Value used by this operation.
	 * @param string $message Value used by this operation.
	 *
	 * @return int Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	private function positive_integer_id( $value, string $message ): int {
		if ( ! is_int( $value ) && ( ! is_string( $value ) || 1 !== preg_match( '/^[1-9][0-9]*$/D', $value ) ) ) {
			throw new RuntimeException( esc_html( $message ) );
		}
		$validated = filter_var( (string) $value, FILTER_VALIDATE_INT );
		if ( false === $validated || $validated < 1 ) {
			throw new RuntimeException( esc_html( $message ) );
		}
		return (int) $validated;
	}

	/**
	 * Handle internal customer address snapshot logic.
	 *
	 * @param array $address Value used by this operation.
	 *
	 * @return array Result of this operation.
	 */
	private function customer_address_snapshot( array $address ): array {
		$safe = array();
		foreach ( array( 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'email', 'phone' ) as $key ) {
			if ( isset( $address[ $key ] ) && is_scalar( $address[ $key ] ) ) {
				$safe[ $key ] = (string) $address[ $key ];
			}
		}
		return $safe;
	}

	/**
	 * Handle internal shipping zone snapshot logic.
	 *
	 * @param int    $zone_id Value used by this operation.
	 * @param string $zone_name Value used by this operation.
	 * @param int    $zone_order Value used by this operation.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	private function shipping_zone_snapshot( int $zone_id, string $zone_name, int $zone_order ): array {
		global $wpdb;
		$locations      = array();
		$location_count = 0;
		if ( $zone_id > 0 && isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'prepare' ) && method_exists( $wpdb, 'get_results' ) && method_exists( $wpdb, 'get_var' ) ) {
			$table = $wpdb->prefix . 'woocommerce_shipping_zone_locations';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared zone-location count must reflect current shipping settings.
			$count_value = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE `zone_id` = %d', $table, $zone_id ) );
			if ( null === $count_value || false === $count_value ) {
				throw new RuntimeException( 'WooCommerce shipping zone locations could not be counted.' );
			}
			$location_count = (int) $count_value;
			if ( $location_count > 0 ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared bounded shipping-location list must reflect current settings.
				$location_rows = $wpdb->get_results(
					$wpdb->prepare(
						'SELECT `location_code`, `location_type` FROM %i WHERE `zone_id` = %d ORDER BY `location_type` ASC, `location_code` ASC LIMIT %d',
						$table,
						$zone_id,
						100
					)
				);
				if ( ! is_array( $location_rows ) ) {
					throw new RuntimeException( 'WooCommerce shipping zone locations could not be read.' );
				}
				foreach ( $location_rows as $location ) {
					if ( is_object( $location ) && isset( $location->location_code, $location->location_type ) ) {
						$locations[] = array(
							'code' => (string) $location->location_code,
							'type' => (string) $location->location_type,
						);
					}
				}
			}
		}
		return array(
			'id'                  => $zone_id,
			'name'                => $zone_name,
			'order'               => $zone_order,
			'locations'           => $locations,
			'location_count'      => $location_count,
			'locations_truncated' => $location_count > count( $locations ),
		);
	}

	/**
	 * Handle internal tax rate snapshot logic.
	 *
	 * @param mixed $rate Value used by this operation.
	 *
	 * @return array Result of this operation.
	 */
	private function tax_rate_snapshot( $rate ): array {
		$values   = is_object( $rate ) ? get_object_vars( $rate ) : ( is_array( $rate ) ? $rate : array() );
		$fields   = array(
			'tax_rate_id'       => 'id',
			'tax_rate_country'  => 'country',
			'tax_rate_state'    => 'state',
			'tax_rate'          => 'rate',
			'tax_rate_name'     => 'name',
			'tax_rate_priority' => 'priority',
			'tax_rate_compound' => 'compound',
			'tax_rate_shipping' => 'shipping',
			'tax_rate_order'    => 'order',
		);
		$snapshot = array();
		foreach ( $fields as $source => $target ) {
			if ( array_key_exists( $source, $values ) && is_scalar( $values[ $source ] ) ) {
				$snapshot[ $target ] = $values[ $source ];
			}
		}
		return $snapshot;
	}

	/**
	 * Handle internal product snapshot logic.
	 *
	 * @param \WC_Product $product Value used by this operation.
	 *
	 * @return array Result of this operation.
	 */
	private function product_snapshot( \WC_Product $product ): array {
		$data = array(
			'id'                 => (int) $product->get_id(),
			'type'               => (string) $product->get_type(),
			'name'               => (string) $product->get_name(),
			'slug'               => (string) $product->get_slug(),
			'status'             => (string) $product->get_status(),
			'featured'           => (bool) $product->get_featured(),
			'catalog_visibility' => (string) $product->get_catalog_visibility(),
			'description'        => (string) $product->get_description(),
			'short_description'  => (string) $product->get_short_description(),
			'sku'                => (string) $product->get_sku(),
			'regular_price'      => (string) $product->get_regular_price( 'edit' ),
			'sale_price'         => (string) $product->get_sale_price( 'edit' ),
			'date_on_sale_from'  => $this->date_value( $product->get_date_on_sale_from( 'edit' ) ),
			'date_on_sale_to'    => $this->date_value( $product->get_date_on_sale_to( 'edit' ) ),
			'tax_status'         => (string) $product->get_tax_status(),
			'tax_class'          => (string) $product->get_tax_class(),
			'manage_stock'       => (bool) $product->get_manage_stock(),
			'stock_quantity'     => $product->get_stock_quantity(),
			'stock_status'       => (string) $product->get_stock_status(),
			'backorders'         => (string) $product->get_backorders(),
			'sold_individually'  => (bool) $product->get_sold_individually(),
			'weight'             => (string) $product->get_weight(),
			'length'             => (string) $product->get_length(),
			'width'              => (string) $product->get_width(),
			'height'             => (string) $product->get_height(),
			'shipping_class_id'  => (int) $product->get_shipping_class_id(),
			'reviews_allowed'    => (bool) $product->get_reviews_allowed(),
			'purchase_note'      => (string) $product->get_purchase_note(),
			'menu_order'         => (int) $product->get_menu_order(),
			'parent_id'          => (int) $product->get_parent_id(),
			'category_ids'       => array_map( 'intval', $product->get_category_ids() ),
			'tag_ids'            => array_map( 'intval', $product->get_tag_ids() ),
			'image_id'           => (int) $product->get_image_id(),
			'gallery_image_ids'  => array_map( 'intval', $product->get_gallery_image_ids() ),
			'upsell_ids'         => array_map( 'intval', $product->get_upsell_ids() ),
			'cross_sell_ids'     => array_map( 'intval', $product->get_cross_sell_ids() ),
			'attributes'         => $this->attributes_snapshot( $product->get_attributes() ),
			'default_attributes' => method_exists( $product, 'get_default_attributes' ) ? $product->get_default_attributes() : array(),
			'virtual'            => (bool) $product->get_virtual(),
			'downloadable'       => (bool) $product->get_downloadable(),
			'downloads'          => $this->downloads_snapshot( $product->get_downloads() ),
			'download_limit'     => (int) $product->get_download_limit(),
			'download_expiry'    => (int) $product->get_download_expiry(),
		);
		if ( $product instanceof \WC_Product_External ) {
			$data['external_url'] = (string) $product->get_product_url();
			$data['button_text']  = (string) $product->get_button_text();
		}
		if ( $product instanceof \WC_Product_Grouped ) {
			$data['children'] = array_map( 'intval', $product->get_children() );
		}
		return $data;
	}

	/**
	 * Handle internal product rollback payload logic.
	 *
	 * @param array $snapshot Previously captured state.
	 *
	 * @return array Result of this operation.
	 */
	private function product_rollback_payload( array $snapshot ): array {
		return $snapshot;
	}

	/**
	 * Compare one saved product field against the value a create payload
	 * requested, using the normalization WooCommerce itself applies.
	 *
	 * @param mixed $actual   Saved snapshot value.
	 * @param mixed $expected Requested payload value.
	 *
	 * @return bool Whether the saved value matches the requested value.
	 */
	private function product_field_matches( $actual, $expected ): bool {
		if ( is_array( $expected ) ) {
			if ( ! is_array( $actual ) || count( $actual ) !== count( $expected ) ) {
				return false;
			}
			$actual_ids   = array_map( 'intval', $actual );
			$expected_ids = array_map( 'intval', $expected );
			sort( $actual_ids );
			sort( $expected_ids );
			return $actual_ids === $expected_ids;
		}
		if ( is_bool( $expected ) ) {
			return (bool) $actual === $expected;
		}
		if ( is_numeric( $expected ) && is_numeric( $actual ) ) {
			return (float) $actual === (float) $expected;
		}
		return (string) $actual === (string) $expected;
	}

	/**
	 * Handle internal variation snapshot logic.
	 *
	 * @param \WC_Product_Variation $variation Value used by this operation.
	 *
	 * @return array Result of this operation.
	 */
	private function variation_snapshot( \WC_Product_Variation $variation ): array {
		return array(
			'id'                => (int) $variation->get_id(),
			'product_id'        => (int) $variation->get_parent_id(),
			'status'            => (string) $variation->get_status(),
			'sku'               => (string) $variation->get_sku(),
			'regular_price'     => (string) $variation->get_regular_price( 'edit' ),
			'sale_price'        => (string) $variation->get_sale_price( 'edit' ),
			'date_on_sale_from' => $this->date_value( $variation->get_date_on_sale_from( 'edit' ) ),
			'date_on_sale_to'   => $this->date_value( $variation->get_date_on_sale_to( 'edit' ) ),
			'tax_status'        => (string) $variation->get_tax_status(),
			'tax_class'         => (string) $variation->get_tax_class(),
			'manage_stock'      => (bool) $variation->get_manage_stock(),
			'stock_quantity'    => $variation->get_stock_quantity(),
			'stock_status'      => (string) $variation->get_stock_status(),
			'backorders'        => (string) $variation->get_backorders(),
			'weight'            => (string) $variation->get_weight(),
			'length'            => (string) $variation->get_length(),
			'width'             => (string) $variation->get_width(),
			'height'            => (string) $variation->get_height(),
			'image_id'          => (int) $variation->get_image_id(),
			'attributes'        => $variation->get_attributes(),
			'virtual'           => (bool) $variation->get_virtual(),
			'downloadable'      => (bool) $variation->get_downloadable(),
			'downloads'         => $this->downloads_snapshot( $variation->get_downloads() ),
			'download_limit'    => (int) $variation->get_download_limit(),
			'download_expiry'   => (int) $variation->get_download_expiry(),
			'description'       => (string) $variation->get_description(),
		);
	}

	/**
	 * Process the variation rollback payload operation in the WooCommerce adapter.
	 *
	 * @param array $snapshot Input for the operation.
	 *
	 * @return array Operation result.
	 */
	private function variation_rollback_payload( array $snapshot ): array {
		return $snapshot; }

	/**
	 * Handle internal build attributes logic.
	 *
	 * @param array $input Value used by this operation.
	 *
	 * @return array Result of this operation.
	 */
	private function build_attributes( array $input ): array {
		$attributes = array();
		foreach ( $input as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$attribute = new \WC_Product_Attribute();
			$attribute->set_id( isset( $item['id'] ) ? (int) $item['id'] : 0 );
			$attribute->set_name( isset( $item['name'] ) ? (string) $item['name'] : '' );
			$attribute->set_options( isset( $item['options'] ) ? (array) $item['options'] : array() );
			$attribute->set_position( isset( $item['position'] ) ? (int) $item['position'] : 0 );
			$attribute->set_visible( isset( $item['visible'] ) ? (bool) $item['visible'] : true );
			$attribute->set_variation( isset( $item['variation'] ) ? (bool) $item['variation'] : false );
			$attributes[] = $attribute;
		}
		return $attributes;
	}

	/**
	 * Handle internal attributes snapshot logic.
	 *
	 * @param array $attributes Value used by this operation.
	 *
	 * @return array Result of this operation.
	 */
	private function attributes_snapshot( array $attributes ): array {
		$items = array();
		foreach ( $attributes as $attribute ) {
			if ( $attribute instanceof \WC_Product_Attribute ) {
				$items[] = array(
					'id'        => (int) $attribute->get_id(),
					'name'      => (string) $attribute->get_name(),
					'options'   => array_values( $attribute->get_options() ),
					'position'  => (int) $attribute->get_position(),
					'visible'   => (bool) $attribute->get_visible(),
					'variation' => (bool) $attribute->get_variation(),
				);
			}
		}
		return $items;
	}

	/**
	 * Handle internal build downloads logic.
	 *
	 * @param array $input Value used by this operation.
	 *
	 * @return array Result of this operation.
	 */
	private function build_downloads( array $input ): array {
		$downloads = array();
		foreach ( $input as $item ) {
			if ( ! is_array( $item ) || empty( $item['file'] ) ) {
				continue;
			}
			$download = new \WC_Product_Download();
			if ( ! empty( $item['id'] ) ) {
				$download->set_id( (string) $item['id'] );
			}
			$download->set_name( isset( $item['name'] ) ? (string) $item['name'] : basename( (string) $item['file'] ) );
			$download->set_file( (string) $item['file'] );
			$downloads[ $download->get_id() ] = $download;
		}
		return $downloads;
	}

	/**
	 * Handle internal downloads snapshot logic.
	 *
	 * @param array $downloads Value used by this operation.
	 *
	 * @return array Result of this operation.
	 */
	private function downloads_snapshot( array $downloads ): array {
		$items = array();
		foreach ( $downloads as $download ) {
			if ( $download instanceof \WC_Product_Download ) {
				$items[] = array(
					'id'   => (string) $download->get_id(),
					'name' => (string) $download->get_name(),
					'file' => (string) $download->get_file(),
				);
			}
		}
		return $items;
	}

	/**
	 * Handle internal attribute args logic.
	 *
	 * @param array $payload Request parameters.
	 * @param bool  $partial Whether partial updates are allowed.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	private function attribute_args( array $payload, bool $partial ): array {
		$args = array();
		if ( isset( $payload['name'] ) ) {
			$args['name'] = sanitize_text_field( (string) $payload['name'] );
		}
		if ( isset( $payload['slug'] ) ) {
			$args['slug'] = wc_sanitize_taxonomy_name( (string) $payload['slug'] );
		}
		if ( isset( $payload['type'] ) ) {
			$args['type'] = sanitize_key( (string) $payload['type'] );
		}
		if ( isset( $payload['order_by'] ) ) {
			$args['order_by'] = sanitize_key( (string) $payload['order_by'] );
		}
		if ( array_key_exists( 'has_archives', $payload ) ) {
			$args['has_archives'] = Input::bool( $payload, 'has_archives' );
		}
		if ( ! $partial && empty( $args['name'] ) ) {
			throw new RuntimeException( 'Attribute name is required.' );
		}
		return $args;
	}

	/**
	 * Find attribute for the WooCommerce adapter.
	 *
	 * @param int $id Input for the operation.
	 *
	 * @return mixed Operation result.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	private function find_attribute( int $id ) {
		foreach ( wc_get_attribute_taxonomies() as $attribute ) {
			if ( (int) $attribute->attribute_id === $id ) {
				return $attribute;
			}
		}
		throw new RuntimeException( 'Attribute not found.' );
	}

	/**
	 * Handle internal attribute snapshot logic.
	 *
	 * @param mixed $attribute Value used by this operation.
	 *
	 * @return array Result of this operation.
	 */
	private function attribute_snapshot( $attribute ): array {
		return array(
			'id'           => (int) $attribute->attribute_id,
			'name'         => (string) $attribute->attribute_label,
			'slug'         => (string) $attribute->attribute_name,
			'type'         => (string) $attribute->attribute_type,
			'order_by'     => (string) $attribute->attribute_orderby,
			'has_archives' => (bool) $attribute->attribute_public,
			'taxonomy'     => wc_attribute_taxonomy_name( (string) $attribute->attribute_name ),
		);
	}

	/**
	 * Handle internal apply coupon logic.
	 *
	 * @param \WC_Coupon $coupon Value used by this operation.
	 * @param array      $payload Request parameters.
	 */
	private function apply_coupon( \WC_Coupon $coupon, array $payload ): void {
		$setters = array(
			'code'                   => 'set_code',
			'description'            => 'set_description',
			'discount_type'          => 'set_discount_type',
			'amount'                 => 'set_amount',
			'individual_use'         => 'set_individual_use',
			'usage_limit'            => 'set_usage_limit',
			'usage_limit_per_user'   => 'set_usage_limit_per_user',
			'limit_usage_to_x_items' => 'set_limit_usage_to_x_items',
			'free_shipping'          => 'set_free_shipping',
			'exclude_sale_items'     => 'set_exclude_sale_items',
			'minimum_amount'         => 'set_minimum_amount',
			'maximum_amount'         => 'set_maximum_amount',
		);
		foreach ( $setters as $key => $method ) {
			if ( array_key_exists( $key, $payload ) ) {
				$coupon->{$method}( $payload[ $key ] );
			}
		}
		if ( isset( $payload['product_ids'] ) ) {
			$coupon->set_product_ids( array_map( 'intval', (array) $payload['product_ids'] ) );
		}
		if ( isset( $payload['excluded_product_ids'] ) ) {
			$coupon->set_excluded_product_ids( array_map( 'intval', (array) $payload['excluded_product_ids'] ) );
		}
		if ( isset( $payload['product_categories'] ) ) {
			$coupon->set_product_categories( array_map( 'intval', (array) $payload['product_categories'] ) );
		}
		if ( isset( $payload['excluded_product_categories'] ) ) {
			$coupon->set_excluded_product_categories( array_map( 'intval', (array) $payload['excluded_product_categories'] ) );
		}
		if ( isset( $payload['email_restrictions'] ) ) {
			$coupon->set_email_restrictions( array_map( 'sanitize_email', (array) $payload['email_restrictions'] ) );
		}
		if ( array_key_exists( 'date_expires', $payload ) ) {
			$coupon->set_date_expires( $payload['date_expires'] ? $payload['date_expires'] : null );
		}
	}

	/**
	 * Handle internal coupon snapshot logic.
	 *
	 * @param \WC_Coupon $coupon Value used by this operation.
	 *
	 * @return array Result of this operation.
	 */
	private function coupon_snapshot( \WC_Coupon $coupon ): array {
		return array(
			'id'                          => (int) $coupon->get_id(),
			'code'                        => (string) $coupon->get_code(),
			'description'                 => (string) $coupon->get_description(),
			'discount_type'               => (string) $coupon->get_discount_type(),
			'amount'                      => (string) $coupon->get_amount(),
			'date_expires'                => $this->date_value( $coupon->get_date_expires() ),
			'individual_use'              => (bool) $coupon->get_individual_use(),
			'product_ids'                 => array_map( 'intval', $coupon->get_product_ids() ),
			'excluded_product_ids'        => array_map( 'intval', $coupon->get_excluded_product_ids() ),
			'usage_limit'                 => $coupon->get_usage_limit(),
			'usage_limit_per_user'        => $coupon->get_usage_limit_per_user(),
			'limit_usage_to_x_items'      => $coupon->get_limit_usage_to_x_items(),
			'free_shipping'               => (bool) $coupon->get_free_shipping(),
			'product_categories'          => array_map( 'intval', $coupon->get_product_categories() ),
			'excluded_product_categories' => array_map( 'intval', $coupon->get_excluded_product_categories() ),
			'exclude_sale_items'          => (bool) $coupon->get_exclude_sale_items(),
			'minimum_amount'              => (string) $coupon->get_minimum_amount(),
			'maximum_amount'              => (string) $coupon->get_maximum_amount(),
			'email_restrictions'          => $coupon->get_email_restrictions(),
		);
	}

	/**
	 * Handle internal date value logic.
	 *
	 * @param mixed $date Value used by this operation.
	 *
	 * @return string|null Result of this operation.
	 */
	private function date_value( $date ): ?string {
		return $date instanceof \WC_DateTime ? $date->date( 'c' ) : null;
	}
}
