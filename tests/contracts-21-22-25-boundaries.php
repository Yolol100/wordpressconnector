<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$shop = file_get_contents($root . '/plugin/wordpressconnector/includes/Adapters/class-shopmanagementadapter.php');
$widget = file_get_contents($root . '/plugin/wordpressconnector/includes/Adapters/class-widgetadapter.php');
$settings = file_get_contents($root . '/plugin/wordpressconnector/includes/Adapters/class-administrationinspectadapter.php');
$bootstrap = file_get_contents($root . '/plugin/wordpressconnector/includes/class-plugin.php');

foreach (array('shop.inspect','shop.order_update','shop.coupon') as $action) {
    if (strpos($shop, "'" . $action . "'") === false) {
        throw new RuntimeException('Missing shop action: ' . $action);
    }
}
foreach (array('widget.inspect','widget.update') as $action) {
    if (strpos($widget, "'" . $action . "'") === false) {
        throw new RuntimeException('Missing widget action: ' . $action);
    }
}
foreach (array('settings.update','settings.restore') as $action) {
    if (strpos($settings, "'" . $action . "'") === false) {
        throw new RuntimeException('Missing settings action: ' . $action);
    }
}
foreach (array('ShopManagementAdapter','WidgetAdapter','AdministrationInspectAdapter') as $adapter) {
    if (strpos($bootstrap, 'new ' . $adapter . '()') === false) {
        throw new RuntimeException('Adapter is not registered: ' . $adapter);
    }
}
if (strpos($settings, "'siteurl'") !== false || strpos($settings, "'home'") !== false) {
    throw new RuntimeException('Protected site URL options must not be writable through settings.');
}
echo "PASS: settings, widget and WooCommerce shop action registration boundaries\n";
