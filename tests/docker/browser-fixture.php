<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('WEBACTUEEL_DOCKER_QA')!=='1')exit(1);
$_SERVER['HTTP_HOST']='qa.invalid';$_SERVER['REQUEST_URI']='/';$_SERVER['REMOTE_ADDR']='127.0.0.1';
require '/var/www/html/wp-load.php';
require_once ABSPATH.'wp-admin/includes/admin.php';
if(get_bloginfo('name')!=='Webactueel Docker QA'||home_url()!=='http://qa.invalid'||DB_NAME!=='waqa'||is_multisite()||!defined('ELEMENTOR_VERSION')||ELEMENTOR_VERSION!=='4.4.3')exit(3);
wp_set_current_user(1);
add_filter('pre_wp_mail','__return_true');
$mode=$argv[1]??'';
if($mode==='prepare'){
 // The browser suite models an installed provider, not its optional first-run
 // account/theme wizard. Use the pinned provider's own onboarding option in
 // this disposable database only, just as its completion handler does.
 $onboarding='Elementor\\App\\Modules\\Onboarding\\Module::ONBOARDING_OPTION';
 if(!defined($onboarding)||constant($onboarding)!=='elementor_onboarded')exit(7);
 update_option(constant($onboarding),true);
 if(!get_option(constant($onboarding)))exit(8);
 echo "BROWSER_PROVIDER_FIXTURE_ONBOARDED\n";
 update_option('elementor_experiment-e_atomic_elements','active');
 update_option('permalink_structure','/%postname%/');
 global $wp_rewrite;
 $wp_rewrite->init();flush_rewrite_rules(true);
 $settings=get_option('cowboy_mcp_settings',[]);
 $settings['oauth_enabled']=true;update_option('cowboy_mcp_settings',$settings);Cowboy_MCP_Tools::forget_settings();
 Cowboy_MCP_OAuth::open_registration_window();
 echo "BROWSER_FIXTURE_PREPARED\n";exit(0);
}
if($mode!=='create')exit(4);
$provider=\Elementor\Plugin::$instance;
if(!$provider->experiments->is_feature_active('e_atomic_elements')||!is_object($provider->widgets_manager->get_widget_types('e-heading')))exit(5);
$id=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>'Disposable browser V4 page','post_name'=>'wa-browser-atomic','post_content'=>''],true);
if(is_wp_error($id)||!is_int($id)||$id<1)exit(6);
$elements=[['id'=>'aa11111','elType'=>'e-flexbox','widgetType'=>'e-flexbox','settings'=>[],'elements'=>[
 ['id'=>'bb22222','elType'=>'widget','widgetType'=>'e-heading','settings'=>[
  'title'=>\Elementor\Modules\AtomicWidgets\PropTypes\Escaped_Html_Prop_Type::generate('WABrowserAtomic'),
  'tag'=>\Elementor\Modules\AtomicWidgets\PropTypes\Primitives\String_Prop_Type::generate('h2')
 ],'elements'=>[]]
]]];
update_post_meta($id,'_elementor_data',wp_slash(wp_json_encode($elements)));
update_post_meta($id,'_elementor_edit_mode','builder');
update_post_meta($id,'_elementor_template_type','wp-page');
update_post_meta($id,'_elementor_version',ELEMENTOR_VERSION);
$password=bin2hex(random_bytes(24));
wp_set_password($password,1);
echo json_encode(['login'=>get_userdata(1)->user_login,'password'=>$password,'pageId'=>$id],JSON_THROW_ON_ERROR);
