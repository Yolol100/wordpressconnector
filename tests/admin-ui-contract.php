<?php
declare(strict_types=1);

if (!defined('ABSPATH')) define('ABSPATH', dirname(__DIR__) . '/');
if (!defined('WPCONNECTOR_FILE')) define('WPCONNECTOR_FILE', dirname(__DIR__) . '/plugin/wordpressconnector/wordpressconnector.php');
if (!defined('WPCONNECTOR_VERSION')) define('WPCONNECTOR_VERSION', '1.21.1-test');
$GLOBALS['admin_ui_fixture'] = array('allow' => false, 'styles' => array(), 'scripts' => array());
function current_user_can(string $cap): bool { return $GLOBALS['admin_ui_fixture']['allow'] && 'manage_options' === $cap; }
function plugins_url(string $path, string $file = ''): string { return 'https://fixture.invalid/' . $path; }
function wp_enqueue_style(string $name, string $url, array $deps, $version): void { $GLOBALS['admin_ui_fixture']['styles'][] = array($name,$deps); }
function wp_enqueue_script(string $name, string $url, array $deps, $version, bool $footer): void { $GLOBALS['admin_ui_fixture']['scripts'][] = array($name,$deps,$footer); }
function __($text, $domain = ''): string { return (string)$text; }

require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Admin/class-settings.php';
$assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$page = new \Webactueel\WordPressConnector\Admin\Settings();
$page->enqueue_admin_interface('settings_page_wordpressconnector');
$assert(!$GLOBALS['admin_ui_fixture']['scripts'], 'Unprivileged users must not load the admin app.');
$GLOBALS['admin_ui_fixture']['allow'] = true;
$page->enqueue_admin_interface('settings_page_other');
$assert(!$GLOBALS['admin_ui_fixture']['scripts'], 'Admin app must be scoped to the Connector settings page.');
$page->enqueue_admin_interface('settings_page_wordpressconnector');
$assert(count($GLOBALS['admin_ui_fixture']['styles']) === 1, 'Exactly one scoped style is loaded.');
$assert(count($GLOBALS['admin_ui_fixture']['scripts']) === 1, 'Exactly one scoped script is loaded.');
$assert($GLOBALS['admin_ui_fixture']['scripts'][0][0] === 'wpconnector-admin-ui', 'The expected admin app handle is enqueued.');
$assert($GLOBALS['admin_ui_fixture']['scripts'][0][1] === array('wp-element','wp-components'), 'Admin app dependencies must be limited to stock WordPress registered handles.');
$assert($GLOBALS['admin_ui_fixture']['scripts'][0][2] === true, 'Admin app is loaded in the footer.');

$trait = file_get_contents(dirname(__DIR__) . '/plugin/wordpressconnector/includes/Admin/trait-settingsmethods.php');
$js = file_get_contents(dirname(__DIR__) . '/plugin/wordpressconnector/assets/admin-ui.js');
$css = file_get_contents(dirname(__DIR__) . '/plugin/wordpressconnector/assets/admin-ui.css');
$assert(strpos($trait, 'id="wpconnector-admin-root"') !== false, 'Screen must have one React mount point inside .wrap.');
$assert(strpos($trait, 'wp_localize_script( \'wpconnector-admin-ui\', \'WPConnectorAdminUI\', $config )') !== false, 'Screen state is passed as bounded localized data.');
$assert(strpos($trait, "'events' => \$events") !== false && strpos($trait, "'snapshots' => \$snapshots") !== false, 'Only projected event and snapshot metadata is exposed.');
$assert(strpos($trait, 'wpconnector_event_index') !== false && strpos($trait, 'wpconnector_recovery_point_index') !== false, 'Recent actions and recovery points are read through bounded option indexes.');
$assert(strpos($trait, '$wpdb->get_col') === false, 'The admin screen does not query the options table directly.');
$assert(strpos($trait, "'rollback' =>") === false, 'Raw rollback payloads must never be localized.');
$assert(strpos($js, 'const Heading = components.Heading || components.__experimentalHeading || function (props) {') !== false, 'Heading must fall back to the WP 7.2 experimental component or semantic HTML.');
$assert(strpos($js, "return h('h' + level, null, props && props.children);") !== false, 'Heading fallback must render a semantic heading with its children.');
$assert(strpos($js, 'wp.dataviews') !== false && strpos($js, 'DataViews') !== false, 'Action and recovery lists use WordPress DataViews.');
$assert(strpos($js, 'wp.icons') !== false && strpos($js, 'wp.components') !== false, 'The UI uses WordPress icons and components.');
$assert(strpos($js, 'ReactDOM') === false && strpos($js, 'createElement( \'table\'') === false, 'No bundled React or custom table renderer.');
$assert(!preg_match('/#[0-9a-f]{3,8}\\b/i', $css), 'No fixed hex colors are allowed.');
$assert(strpos($css, '--wp-admin-theme-color') !== false, 'Accent colors follow the active WordPress color scheme.');
$assert(strpos($trait, 'wpconnector_outbound_connect') !== false && strpos($trait, 'wpconnector_native_oauth_mode') !== false && strpos($trait, 'wpconnector_site_pairing') !== false, 'Connect and emergency disconnect forms retain server-side nonces.');
echo "WordPress native single-screen admin UI contract PASS.\n";
