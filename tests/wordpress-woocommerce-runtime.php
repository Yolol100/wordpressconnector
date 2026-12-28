<?php

use Webactueel\WordPressConnector\Adapters\WooCommerceAdapter;
use Webactueel\WordPressConnector\Runtime\Registry;
use Webactueel\WordPressConnector\Security\Policy;

if (! defined('WPCONNECTOR_VERSION') || ! class_exists('WooCommerce') || ! function_exists('wc_create_order')) {
    throw new RuntimeException('Required WordPress Connector or WooCommerce runtime is not loaded.');
}

wp_set_current_user(1);
if (! current_user_can('manage_woocommerce')) {
    throw new RuntimeException('Runtime administrator lacks manage_woocommerce.');
}

// Exercise the provider factory in the real WooCommerce runtime, before any write.
final class WPC_Runtime_Custom_Product extends WC_Product_Simple
{
    public function get_type() { return 'wpc-runtime-custom'; }
}
final class WPC_Runtime_Custom_Variation extends WC_Product_Variation
{
    public function get_type() { return 'wpc-runtime-variation'; }
}
$factoryFilter = static function ($classname, $type) {
    switch ($type) {
        case 'wpc-runtime-custom':
            return WPC_Runtime_Custom_Product::class;
        case 'wpc-runtime-wrong':
            return WC_Product_Variable::class;
        case 'wpc-runtime-not-product':
            return stdClass::class;
        case 'wpc-runtime-variation':
            return WPC_Runtime_Custom_Variation::class;
        default:
            return $classname;
    }
};
add_filter('woocommerce_product_class', $factoryFilter, 10, 2);
try {
    $factoryAdapter = new WooCommerceAdapter();
    foreach (array('simple', 'variable', 'grouped', 'external', 'wpc-runtime-custom') as $type) {
        $preview = $factoryAdapter->product_create(array('type' => $type, 'name' => 'Runtime preview'), array('dry_run' => true));
        if ($type !== ($preview['would_create']['type'] ?? null) || 0 !== ($preview['would_create']['id'] ?? null)) {
            throw new RuntimeException('WooCommerce dry-run returned an unexpected product identity.');
        }
    }
    foreach (array('wpc-runtime-unknown', 'wpc-runtime-wrong', 'wpc-runtime-not-product', 'variation', 'wpc-runtime-variation') as $type) {
        $rejected = false;
        try {
            $factoryAdapter->product_create(array('type' => $type), array('dry_run' => true));
        } catch (RuntimeException $error) {
            if ('Unsupported product type.' !== $error->getMessage()) {
                throw $error;
            }
            $rejected = true;
        }
        if (!$rejected) {
            throw new RuntimeException('WooCommerce unsupported product type was accepted.');
        }
    }
    echo "WooCommerce native product factory and fallback guards OK\n";
} finally {
    remove_filter('woocommerce_product_class', $factoryFilter, 10);
}

// Native WooCommerce setters must never receive negative or structured prices.
$invalidAdapter = new WooCommerceAdapter();
$variableFixture = new WC_Product_Variable();
$variableFixture->set_name('Connector negative-price fixture');
$variableFixture->set_status('draft');
$variableFixture->save();
try {
    foreach (array('regular_price','sale_price') as $priceField) {
        foreach (array(true,false) as $dryRun) {
            foreach (array('product_create','variation_create') as $action) {
                $payload = array('name'=>'Rejected fixture','status'=>'draft','product_id'=>$variableFixture->get_id(),$priceField=>'-5');
                try {
                    $invalidAdapter->{$action}($payload,array('dry_run'=>$dryRun));
                    throw new RuntimeException('Negative WooCommerce price accepted.');
                } catch (RuntimeException $error) {
                    if (false === strpos($error->getMessage(),'Invalid input:')) throw $error;
                }
            }
        }
    }
    try {
        $invalidAdapter->variation_create(array('product_id'=>$variableFixture->get_id(),'attributes'=>array(array('id'=>1,'option'=>'blue'))),array('dry_run'=>false));
        throw new RuntimeException('Structured variation attributes accepted.');
    } catch (RuntimeException $error) {
        if (false === strpos($error->getMessage(),'Invalid input:')) throw $error;
    }
    if ($variableFixture->get_children()) throw new RuntimeException('Malformed variation created a child.');
} finally {
    $variableFixture->delete(true);
}
echo "Native WooCommerce price and attribute validation runtime OK.\n";

// Real provider success path for exact create/update identity and rollback.
$crudAdapter = new WooCommerceAdapter();
$crudId = 0;
try {
    $created = $crudAdapter->productCreate(array(
        'type' => 'simple', 'status' => 'draft',
        'name' => 'Connector identity fixture', 'regular_price' => '3.50',
        'manage_stock' => true, 'stock_quantity' => 8, 'stock_status' => 'instock',
        'backorders' => 'no',
    ), array('dry_run' => false));
    $crudId = (int) ($created['product']['id'] ?? 0);
    $saved = $crudId > 0 ? wc_get_product($crudId) : false;
    if (!$saved instanceof WC_Product_Simple || $crudId !== $saved->get_id()
        || 'draft' !== $saved->get_status() || 'Connector identity fixture' !== $saved->get_name()
        || $crudId !== ($created['_rollback']['payload']['id'] ?? null)) {
        throw new RuntimeException('Native WooCommerce product create identity failed.');
    }
    $stockPreview = $crudAdapter->productUpdate(array(
        'id' => (string) $crudId, 'stock_quantity' => 3,
    ), array('dry_run' => true));
    if (8.0 !== (float) ($stockPreview['before']['stock_quantity'] ?? null)
        || true !== ($stockPreview['before']['manage_stock'] ?? null)) {
        throw new RuntimeException('WooCommerce stock dry-run did not include the exact original stock snapshot.');
    }
    if (($stockPreview['_rollback']['action'] ?? null) !== 'woocommerce.product.update'
        || ($stockPreview['_rollback']['payload'] ?? null) !== $stockPreview['before']) {
        throw new RuntimeException('WooCommerce product update dry-run did not carry the exact rollback snapshot the managed preflight requires.');
    }
    $updated = $crudAdapter->productUpdate(array(
        'id' => (string) $crudId, 'name' => 'Connector identity updated', 'stock_quantity' => 3,
    ), array('dry_run' => false));
    $freshProduct = wc_get_product($crudId);
    if (!$freshProduct instanceof WC_Product_Simple || $crudId !== ($updated['after']['id'] ?? null)
        || 'simple' !== ($updated['after']['type'] ?? null)
        || 'Connector identity updated' !== $freshProduct->get_name()
        || 3.0 !== (float) $freshProduct->get_stock_quantity()
        || true !== ($updated['readback_verified'] ?? false)) {
        throw new RuntimeException('Native WooCommerce product and stock update readback failed.');
    }
    $restoredProduct = $crudAdapter->productUpdate($updated['_rollback']['payload'], array('dry_run' => false));
    $freshProduct = wc_get_product($crudId);
    if (!$freshProduct instanceof WC_Product_Simple || $crudId !== ($restoredProduct['after']['id'] ?? null)
        || 'Connector identity fixture' !== $freshProduct->get_name()
        || 8.0 !== (float) $freshProduct->get_stock_quantity()
        || true !== ($restoredProduct['readback_verified'] ?? false)) {
        throw new RuntimeException('Native WooCommerce product and stock rollback failed.');
    }
    echo "WooCommerce native product create/update and rollback identity OK\n";
} finally {
    if ($crudId > 0) {
        $crudProduct = wc_get_product($crudId);
        if ($crudProduct instanceof WC_Product) {
            $crudProduct->delete(true);
        }
    }
}

// Managed product delete/restore lifecycle: delete captures the complete
// snapshot package, restore recreates the product under a new ID.
$deleteAdapter = new WooCommerceAdapter();
$deleteId = 0;
$restoredId = 0;
try {
    $fixture = $deleteAdapter->productCreate(array(
        'type' => 'simple', 'status' => 'draft',
        'name' => 'Connector delete fixture', 'sku' => 'WPC-DELETE-FIXTURE',
        'regular_price' => '4.25',
        'manage_stock' => true, 'stock_quantity' => 5, 'stock_status' => 'instock',
    ), array('dry_run' => false));
    $deleteId = (int) ($fixture['product']['id'] ?? 0);
    if ($deleteId <= 0 || true !== ($fixture['readback_verified'] ?? false)
        || 'woocommerce.product.delete' !== ($fixture['_rollback']['action'] ?? null)
        || $deleteId !== ($fixture['_rollback']['payload']['id'] ?? null)) {
        throw new RuntimeException('Managed product create did not return a verified delete rollback record.');
    }
    $preview = $deleteAdapter->productDelete(array('id' => (string) $deleteId), array('dry_run' => true));
    if (($preview['before']['id'] ?? null) !== $deleteId
        || ($preview['after'] ?? null) !== array('id' => $deleteId, 'current' => null)
        || 'woocommerce.product.create' !== ($preview['_rollback']['action'] ?? null)
        || $deleteId !== ($preview['_rollback']['payload']['restored_from_id'] ?? null)) {
        throw new RuntimeException('Managed product delete preview did not carry the complete restore package.');
    }
    $deleted = $deleteAdapter->productDelete(array('id' => (string) $deleteId), array('dry_run' => false));
    if (true !== ($deleted['deleted'] ?? false) || true !== ($deleted['readback_verified'] ?? false)
        || wc_get_product($deleteId) instanceof WC_Product || null !== get_post($deleteId)) {
        throw new RuntimeException('Managed product delete was not independently verified.');
    }
    $restored = $deleteAdapter->productCreate($deleted['_rollback']['payload'], array('dry_run' => false, 'rollback_mode' => true));
    $restoredId = (int) ($restored['product']['id'] ?? 0);
    $freshRestored = $restoredId > 0 ? wc_get_product($restoredId) : false;
    if (true !== ($restored['restored'] ?? false) || $deleteId !== ($restored['restored_from_id'] ?? null)
        || $restoredId <= 0 || $restoredId === $deleteId
        || !$freshRestored instanceof WC_Product
        || 'Connector delete fixture' !== $freshRestored->get_name()
        || 'WPC-DELETE-FIXTURE' !== $freshRestored->get_sku()
        || '4.25' !== (string) $freshRestored->get_regular_price('edit')
        || 5.0 !== (float) $freshRestored->get_stock_quantity()) {
        throw new RuntimeException('Managed product restore did not recreate the deleted product under a new ID.');
    }
    echo "WooCommerce managed product delete/restore lifecycle OK\n";
} finally {
    foreach (array($deleteId, $restoredId) as $cleanupId) {
        if ($cleanupId > 0) {
            $cleanupProduct = wc_get_product($cleanupId);
            if ($cleanupProduct instanceof WC_Product) {
                $cleanupProduct->delete(true);
            }
        }
    }
}

$expectHpos = 'yes' === getenv('WPC_RUNTIME_EXPECT_HPOS');
$product = new WC_Product_Simple();
$product->set_name('Connector runtime product');
$product->set_status('publish');
$product->set_regular_price('1.00');
$productId = $product->save();
if ($productId < 1) {
    throw new RuntimeException('Runtime product creation failed.');
}

$order = wc_create_order();
if (! $order instanceof WC_Order) {
    throw new RuntimeException('Runtime order creation failed.');
}

$additionalOrderIds = array();
try {
    for ($i = 0; $i < 51; $i++) {
        $order->add_product($product, 1);
    }
    $order->calculate_totals();
    $order->save();

    $fresh = wc_get_order($order->get_id());
    if (! $fresh instanceof WC_Order) {
        throw new RuntimeException('Runtime order readback failed.');
    }
    $dataStore = $fresh->get_data_store();
    if (! is_object($dataStore) || ! method_exists($dataStore, 'get_current_class_name')) {
        throw new RuntimeException('Active WooCommerce order data store cannot be identified.');
    }
    $storeClass = ltrim((string) $dataStore->get_current_class_name(), '\\');
    $isHposStore = 'Automattic\\WooCommerce\\Internal\\DataStores\\Orders\\OrdersTableDataStore' === $storeClass;
    if ($expectHpos !== $isHposStore) {
        throw new RuntimeException('Unexpected WooCommerce authoritative order store: ' . $storeClass);
    }

    putenv('WPCONNECTOR_ALLOW_PRIVILEGED=1');
    putenv('WPCONNECTOR_ALLOW_SENSITIVE=1');
    $registry = new Registry();
    $adapter = new WooCommerceAdapter();
    $adapter->register($registry);
    Policy::assertActionAllowed($registry->descriptor('woocommerce.order.get'), false, true);

    $detail = $adapter->orderGet(array('id' => (int) $fresh->get_id()));
    if (51 !== ($detail['order']['item_count'] ?? null) ||
        true !== ($detail['order']['items_truncated'] ?? null) ||
        50 !== count($detail['order']['items'] ?? array())) {
        throw new RuntimeException('Bounded WooCommerce order detail runtime contract failed.');
    }
    if (isset($detail['order']['billing']) || isset($detail['order']['shipping']) || isset($detail['order']['customer_id'])) {
        throw new RuntimeException('Order detail exposed personal data without explicit opt-in.');
    }

    $list = $adapter->orderList(array('per_page' => 5, 'page' => 1));
    foreach ($list['orders'] ?? array() as $summary) {
        if (isset($summary['items']) || isset($summary['billing']) || isset($summary['shipping']) || isset($summary['customer_id'])) {
            throw new RuntimeException('Order list exposed bounded-detail or personal-data fields.');
        }
    }

    // Disposable runtime only: exercise distinct provider-native order states,
    // pagination, guest vs registered customer, explicit detail privacy and
    // error handling without touching payments, fulfillment or real data.
    $statusIds = array();
    foreach (array('processing', 'completed', 'on-hold', 'cancelled', 'failed', 'refunded') as $index => $status) {
        $fixture = wc_create_order(array('status' => $status, 'customer_id' => 1));
        if (! $fixture instanceof WC_Order) {
            throw new RuntimeException('Synthetic order creation failed: ' . $status);
        }
        $fixtureId = (int) $fixture->get_id();
        $additionalOrderIds[] = $fixtureId;
        $fixture->set_date_created(time() - 3600 - 60 * $index);
        $fixture->set_billing_first_name('Synthetic');
        $fixture->set_billing_last_name('Fixture');
        $fixture->set_billing_email('order-fixture@example.test');
        $fixture->set_shipping_city('Fixture City');
        if ('processing' === $status) {
            $fixture->add_product($product, 2);
        }
        $fixture->calculate_totals();
        $fixture->save();

        $savedFixture = wc_get_order($fixtureId);
        if (! $savedFixture instanceof WC_Order || $status !== $savedFixture->get_status()) {
            throw new RuntimeException('Synthetic order status readback failed: ' . $status);
        }
        $statusIds[$status] = $fixtureId;
        $individual = $adapter->orderGet(array('id' => (string) $fixtureId));
        $expectedItems = 'processing' === $status ? 1 : 0;
        if ($fixtureId !== ($individual['order']['id'] ?? null)
            || $status !== ($individual['order']['status'] ?? null)
            || $expectedItems !== ($individual['order']['item_count'] ?? null)
            || false !== ($individual['order']['items_truncated'] ?? null)
            || isset($individual['order']['billing']) || isset($individual['order']['shipping'])
            || isset($individual['order']['customer_id'])
            || false !== strpos(wp_json_encode($individual), 'order-fixture@example.test')) {
            throw new RuntimeException('Order state/detail/privacy contract failed: ' . $status);
        }
        if ('processing' === $status && 2 !== ($individual['order']['items'][0]['quantity'] ?? null)) {
            throw new RuntimeException('Order quantity readback failed.');
        }

        $filtered = $adapter->orderList(array('status' => 'wc-' . $status, 'per_page' => 5));
        $matched = false;
        foreach ($filtered['orders'] as $summary) {
            if ($status !== $summary['status'] || isset($summary['items']) || isset($summary['billing']) || isset($summary['shipping']) || isset($summary['customer_id'])) {
                throw new RuntimeException('Status filter leaked or returned incorrect data.');
            }
            $matched = $matched || $fixtureId === $summary['id'];
        }
        if (!$matched) {
            throw new RuntimeException('Status filter did not return the expected order.');
        }
    }

    $personal = $adapter->orderGet(array('id' => $statusIds['processing'], 'include_personal_data' => true));
    if (1 !== ($personal['order']['customer_id'] ?? null)
        || 'order-fixture@example.test' !== ($personal['order']['billing']['email'] ?? null)
        || 'Fixture City' !== ($personal['order']['shipping']['city'] ?? null)) {
        throw new RuntimeException('Explicit single-order personal-data scope failed.');
    }
    $registeredIds = array();
    for ($pageNumber = 1; $pageNumber <= 3; $pageNumber++) {
        $pageResult = $adapter->orderList(array('customer_id' => 1, 'page' => $pageNumber, 'per_page' => 2));
        if (2 !== count($pageResult['orders']) || 6 !== $pageResult['total'] || 3 !== $pageResult['pages'] || $pageNumber !== $pageResult['page']) {
            throw new RuntimeException('Registered order pagination failed.');
        }
        foreach ($pageResult['orders'] as $summary) {
            if (isset($summary['billing']) || isset($summary['shipping']) || isset($summary['customer_id']) || isset($summary['items'])) {
                throw new RuntimeException('Paged order summary exposed private or detail fields.');
            }
            $registeredIds[] = $summary['id'];
        }
    }
    $expectedIds = array_values($statusIds);
    sort($registeredIds, SORT_NUMERIC);
    sort($expectedIds, SORT_NUMERIC);
    if ($registeredIds !== $expectedIds || in_array((int) $fresh->get_id(), $registeredIds, true)) {
        throw new RuntimeException('Pagination omitted, duplicated, or crossed customer scope.');
    }
    foreach (array(
        array('list', array('status' => 'fixture-not-a-real-status')),
        array('list', array('customer_id' => 0)),
        array('get', array('id' => 0)),
        array('get', array('id' => 'not-an-id')),
    ) as $invalid) {
        $denied = false;
        try {
            if ('list' === $invalid[0]) {
                $adapter->orderList($invalid[1]);
            } else {
                $adapter->orderGet($invalid[1]);
            }
        } catch (RuntimeException $error) {
            $denied = true;
        }
        if (!$denied) {
            throw new RuntimeException('Invalid synthetic order query was accepted.');
        }
    }
    echo "WooCommerce six synthetic order states, customer pagination, scoped personal data and invalid input guards OK\n";

    echo wp_json_encode(array(
        'ok' => true,
        'wordpress' => get_bloginfo('version'),
        'woocommerce' => defined('WC_VERSION') ? WC_VERSION : '',
        'store' => $storeClass,
        'hpos' => $isHposStore,
        'item_count' => $detail['order']['item_count'],
        'returned_items' => count($detail['order']['items']),
    ), JSON_UNESCAPED_SLASHES) . PHP_EOL;
} finally {
    foreach ($additionalOrderIds as $additionalOrderId) {
        $additionalOrder = wc_get_order($additionalOrderId);
        if ($additionalOrder instanceof WC_Order) {
            $additionalOrder->delete(true);
        }
    }
    $storedOrder = wc_get_order($order->get_id());
    if ($storedOrder instanceof WC_Order) {
        $storedOrder->delete(true);
    }
    $storedProduct = wc_get_product($productId);
    if ($storedProduct instanceof WC_Product) {
        $storedProduct->delete(true);
    }
}

// Actual WooCommerce managed coupon update and before-image rollback. Synthetic CI fixture only.
if (getenv('GITHUB_ACTIONS') !== 'true' || realpath(ABSPATH) !== realpath(getenv('RUNNER_TEMP') . '/wordpress') || home_url() !== 'http://wordpress.test') {
    throw new RuntimeException('Managed coupon runtime requires the isolated CI WordPress fixture.');
}
$managedCoupon = new WC_Coupon();
$managedCoupon->set_code('connector-ci-' . bin2hex(random_bytes(6)));
$managedCoupon->set_discount_type('fixed_cart');
$managedCoupon->set_amount('5');
$originalExpiry = strtotime('2031-02-14 16:37:19 UTC');
$managedCoupon->set_date_expires($originalExpiry);
$managedCoupon->set_description(str_repeat('x',1001));
$managedCouponId = (int)$managedCoupon->save();
$collision = new WC_Coupon();
$collision->set_code('connector-ci-collision-' . bin2hex(random_bytes(6)));
$collision->set_discount_type('fixed_cart');
$collision->set_amount('1');
$collisionId = (int)$collision->save();
try {
    $couponAdapter = new \Webactueel\WordPressConnector\Adapters\ShopManagementAdapter();
    $managed = array('management_execution'=>true);
    $couponPayload = array('operation'=>'update','id'=>$managedCouponId,'fields'=>array('amount'=>'8.00','description'=>'Synthetic CI managed coupon','date_expires'=>'2032-03-19'));
    try {
        $couponAdapter->manage_coupon($couponPayload,$managed + array('dry_run'=>true));
        throw new LogicException('Non-restorable existing description accepted');
    } catch (RuntimeException $error) { }
    $originalCoupon = new WC_Coupon($managedCouponId);
    $originalCoupon->set_description('Original bounded synthetic description');
    $originalCoupon->save();
    $previewCoupon = $couponAdapter->manage_coupon($couponPayload,$managed + array('dry_run'=>true));
    if ((new WC_Coupon($managedCouponId))->get_amount() !== '5') throw new RuntimeException('Coupon preview performed a save.');
    $rejectCoupon = static function (callable $call): void {
        try { $call(); } catch (RuntimeException $error) { return; }
        throw new RuntimeException('Managed invalid coupon operation unexpectedly accepted.');
    };
    $rejectCoupon(fn()=>$couponAdapter->manage_coupon($couponPayload,$managed + array('expected_prewrite_fingerprint'=>str_repeat('0',64))));
    $rejectCoupon(fn()=>$couponAdapter->manage_coupon(array('operation'=>'update','id'=>$managedCouponId,'fields'=>array('code'=>$collision->get_code())),$managed + array('dry_run'=>true)));
    $rejectCoupon(fn()=>$couponAdapter->manage_coupon(array('operation'=>'delete','id'=>$managedCouponId),$managed + array('dry_run'=>true)));
    $rejectCoupon(fn()=>$couponAdapter->manage_coupon(array('operation'=>'create','fields'=>array()),$managed + array('dry_run'=>true)));
    $resultCoupon = $couponAdapter->manage_coupon($couponPayload,$managed + array('expected_prewrite_fingerprint'=>$previewCoupon['_current_fingerprint']));
    if (($resultCoupon['readback_verified'] ?? false)!==true || $resultCoupon['coupon']!==$previewCoupon['after'] || $previewCoupon['before']['date_expires']!==$originalExpiry || $resultCoupon['coupon']['id']!==$managedCouponId) {
        throw new RuntimeException('Managed coupon exact after-image did not match native provider readback.');
    }
    $rollbackCoupon = $couponAdapter->manage_coupon($resultCoupon['_rollback']['payload'],array('management_rollback'=>true,'rollback_mode'=>true));
    if (($rollbackCoupon['readback_verified'] ?? false)!==true || ($rollbackCoupon['restored'] ?? false)!==true || $rollbackCoupon['coupon']!==$previewCoupon['before'] || (new WC_Coupon($managedCouponId))->get_date_expires('edit')->getTimestamp()!==$originalExpiry) {
        throw new RuntimeException('Managed coupon rollback did not restore the exact original bounded state.');
    }
    echo "PASS actual Woo managed coupon exact update/rollback including expiration epoch, stale/duplicate/unsupported/create/delete denial\n";
} finally {
    (new WC_Coupon($managedCouponId))->delete(true);
    (new WC_Coupon($collisionId))->delete(true);
}
