<?php
/**
 * WordPress-native admin UI is isolated to one privileged settings screen.
 * Existing security decisions remain server-rendered and nonce protected.
 */
declare(strict_types=1);

if (!defined('ABSPATH')) {
    define('ABSPATH', dirname(__DIR__) . '/');
}
if (!defined('WPCONNECTOR_FILE')) {
    define('WPCONNECTOR_FILE', dirname(__DIR__) . '/plugin/wordpressconnector/wordpressconnector.php');
}
if (!defined('WPCONNECTOR_VERSION')) {
    define('WPCONNECTOR_VERSION', '1.20.18-test');
}
require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Admin/class-settings.php';

$GLOBALS['admin_ui_fixture'] = array('allow' => false, 'styles' => array(), 'scripts' => array(), 'data' => array());
function current_user_can(string $cap): bool {
    return $GLOBALS['admin_ui_fixture']['allow'] && 'manage_options' === $cap;
}
function plugins_url(string $path, string $file = ''): string {
    return 'https://fixture.invalid/wp-content/plugins/wordpressconnector/' . $path;
}
function wp_enqueue_style(string $name, string $url, array $deps, $version): void {
    $GLOBALS['admin_ui_fixture']['styles'][] = array($name, $url, $deps, $version);
}
function wp_enqueue_script(string $name, string $url, array $deps, $version, bool $footer): void {
    $GLOBALS['admin_ui_fixture']['scripts'][] = array($name, $url, $deps, $version, $footer);
}
function wp_localize_script(string $name, string $global, array $data): void {
    $GLOBALS['admin_ui_fixture']['data'][] = array($name, $global, $data);
}
function __($text, $domain = ''): string { return (string)$text; }

$check = static function (bool $value, string $message): void {
    if (!$value) {
        throw new RuntimeException($message);
    }
};
$page = new \Webactueel\WordPressConnector\Admin\Settings();
$page->enqueue_admin_interface('settings_page_wordpressconnector');
$check(!$GLOBALS['admin_ui_fixture']['scripts'], 'Unprivileged users do not load React UI.');
$GLOBALS['admin_ui_fixture']['allow'] = true;
$page->enqueue_admin_interface('settings_page_other');
$check(!$GLOBALS['admin_ui_fixture']['scripts'], 'React UI must not be enqueued on unrelated admin screens.');
$page->enqueue_admin_interface('settings_page_wordpressconnector');

$styles = $GLOBALS['admin_ui_fixture']['styles'];
$scripts = $GLOBALS['admin_ui_fixture']['scripts'];
$data = $GLOBALS['admin_ui_fixture']['data'];
$check(count($styles) === 1 && count($scripts) === 1 && count($data) === 1, 'Exactly one scoped style, script, and config.');
$check($styles[0][0] === 'wpconnector-admin-ui' && $styles[0][2] === array('wp-components'), 'WordPress component CSS dependency.');
$check($scripts[0][0] === 'wpconnector-admin-ui' && $scripts[0][2] === array('wp-element','wp-components'), 'WordPress React dependencies; no duplicate React runtime.');
$check($scripts[0][4] === true && $data[0][1] === 'WPConnectorAdminUI', 'Foot-loaded script and safe config.');
$tabs = array_column($data[0][2]['tabs'], 'name');
$check($tabs === array('chatgpt','management','advanced'), 'One connection page with three tabs.');

$settings = file_get_contents(dirname(__DIR__) . '/plugin/wordpressconnector/includes/Admin/class-settings.php');
$settingsImplementation = file_get_contents(dirname(__DIR__) . '/plugin/wordpressconnector/includes/Admin/trait-settingsmethods.php');
if ($settingsImplementation === false) { throw new RuntimeException('Missing canonical Settings implementation.'); }
$settings .= $settingsImplementation;
$js = file_get_contents(dirname(__DIR__) . '/plugin/wordpressconnector/assets/admin-ui.js');
$css = file_get_contents(dirname(__DIR__) . '/plugin/wordpressconnector/assets/admin-ui.css');
foreach ($tabs as $tab) {
    $check(strpos($settings, 'id="wpconnector-' . $tab . '"') !== false, 'Missing progressive-enhancement panel ' . $tab);
    $check(strpos($settings, 'wpconnector-heading-' . $tab) !== false, 'Accessible heading for panel ' . $tab);
}
foreach (array(
    'wp_nonce_field( \'wpconnector_site_pairing\' )',
    'wp_nonce_field( \'wpconnector_native_oauth_mode\' )',
    'wp_nonce_field( \'wpconnector_create_application_password\' )',
    'name="confirm_direct_access"',
    'name="native_oauth_decision"',
    'name="pairing_decision"',
    'wpconnector-test-mcp',
    'wpconnector-copy-mcp'
) as $needle) {
    $check(strpos($settings, $needle) !== false, 'Security or test form removed: ' . $needle);
}
$check(strpos($settings, 'wpconnector-tab-fallback') !== false, 'Functional HTML fallback if React fails.');
$check(substr_count($settings, 'NativeOAuthServer::staging_files_enabled()') >= 1,
    'OAuth status and permissions must describe only server-enabled staging grants.');
$check(strpos($settings, 'Staging file-edit scope available') !== false &&
    strpos($settings, 'wpconnector:files') !== false, 'Consent-specific file editing status must be visible.');
$check(strpos($settings, "current_user_can( 'edit_plugins' )") !== false &&
    strpos($settings, "current_user_can( 'edit_themes' )") !== false,
    'Staging file editing eligibility must use current WordPress capabilities.');
$check(strpos($settings, 'your WordPress account has no plugin/theme file-editor permission.') !== false &&
    strpos($settings, 'ChatGPT can still connect read-only.') !== false,
    'Admin must explain why editing is disabled without blocking read-only OAuth.');
$check(strpos($settings, 'This app does not provide a browser configuration URL') !== false &&
    strpos($settings, 'Updating WordPress alone cannot repair a cached ChatGPT app.') !== false,
    'Browser configuration error must be explained without a false WordPress fix.');
$check(strpos($settings, 'add a new custom MCP server') !== false &&
    strpos($settings, 'verify the new connection before removing the old one') !== false,
    'Connection recovery must preserve the existing working client during relinking.');
$check(strpos($settings, '<details class="wpconnector-disclosure">') !== false, 'Advanced technical controls stay collapsible.');
foreach (array('role: \'tablist\'', "'aria-controls'", 'ArrowRight', 'ArrowLeft', 'Home', 'End', 'hashchange', 'wp.element') as $needle) {
    $check(strpos($js, $needle) !== false, 'WordPress React tab accessibility contract: ' . $needle);
}
$check(strpos($js, 'Authorization') === false && strpos($js, 'localStorage') === false && strpos($js, 'wp.apiFetch') === false, 'Admin nav never handles credentials or mutations.');
$check(strpos($css, '.wpconnector-panel[hidden]') !== false && strpos($css, '.wpconnector-admin ') !== false, 'Scoped styles and hidden panel enforcement.');
foreach (array('wpconnector-management-links', 'wpconnector-catalog-controls', 'wpconnector-catalog', 'wpconnector-doctor-actions', 'render_connections') as $needle) {
    $check(strpos($settings, $needle) !== false, 'Shared native workspace markup: ' . $needle);
}
$check(strpos($js, 'popstate') !== false && strpos($js, 'pushState') !== false && strpos($js, 'pendingPanelFocus') !== false,
    'History navigation and cross-link focus remain explicit.');
$check(strpos($css, 'forced-colors: active') !== false && strpos($css, 'min-height: 44px') !== false,
    'Native focus/touch layout contract.');
$outbound = file_get_contents(dirname(__DIR__) . '/plugin/wordpressconnector/includes/Admin/class-outboundreadadmin.php');
$check(substr_count($settings, 'add_options_page(') === 1 && strpos($outbound, 'add_options_page(') === false, 'Single real settings menu.');
$check(strpos($outbound, 'redirect_legacy_page') !== false && strpos($outbound, 'wpconnector-outbound-read') !== false, 'Legacy links redirected, not a second screen.');
$check(strpos($settings, '$this->registry->catalog()') !== false, 'Management catalog uses actual runtime registry.');
$check(strpos($js, 'SearchControl') !== false && strpos($js, 'SelectControl') !== false, 'Native WordPress filter components.');
$check(strpos($outbound, 'connect_management') !== false && strpos($outbound, 'wpconnector_outbound_management_nonce') !== false && strpos($outbound, 'finish_management( $p[\'owner_v1\'] ?? \'\' )') !== false, 'Initial owner connection includes the exact profile without a separate local consent form.');
$check(strpos($settings, 'OutboundManagementRead::synchronize( $this->registry )') !== false, 'Existing approval immediately synchronizes the same profile.');
$check(strpos($outbound, 'public static function render_diagnostics()') !== false && strpos($settings, 'OutboundReadAdmin::render_diagnostics();') !== false, 'Rare file test stays in advanced diagnostics.');
$check(strpos($settings, 'Rechten en technische details') !== false && strpos($settings, 'Snelkoppelingen naar WordPress') !== false, 'Secondary information uses native disclosure.');
$check(strpos($settings, '$this->render_management_read();') === false && strpos($outbound, 'Verbind met ChatGPT') !== false && strpos($outbound, 'Verbinding verbreken') !== false && strpos($settings, 'Centrale verbinding controleren') === false, 'One primary management action is not mislabeled as a read check.');
$check(strpos($outbound, 'OutboundFileCanary::approval_status()') !== false && strpos($outbound, "'theme_capability_denied'") !== false && strpos($outbound, "'file_modifications_denied'") !== false, 'Existing connection screen renders explicit local policy denial without granting permission.');
$check(strpos($outbound, 'wpconnector_canary_job') !== false && strpos($outbound, 'FILTER_VALIDATE_REGEXP') !== false && strpos($outbound, 'OutboundFileCanary::approve( $path, $job )') !== false, 'Successor consent input is validated and bound to the exact job.');
$jobPattern = array('options' => array('regexp' => '/^(?:[a-f0-9]{32})?\\z/'));
foreach (array('', str_repeat('a', 32)) as $validJob) {
    $check(filter_var($validJob, FILTER_VALIDATE_REGEXP, $jobPattern) === $validJob, 'Exact optional successor ID remains unchanged.');
}
foreach (array(' ', str_repeat('A', 32), '<b></b>', str_repeat('a', 32) . "\n", str_repeat('a', 31), array('')) as $badJob) {
    $check(filter_var($badJob, FILTER_VALIDATE_REGEXP, $jobPattern) === false, 'Malformed successor ID cannot fall back to original consent.');
}
echo "WordPress-native admin UI contract PASS: scoped React, safe forms, accessible tabs and no secrets.\n";
