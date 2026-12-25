<?php

declare(strict_types=1);

require_once __DIR__ . '/fixtures/wordpress-escape-fixture.php';

define('ABSPATH', __DIR__ . '/');
$GLOBALS['wpconnector_test_caps'] = array();
function current_user_can($capability): bool { return in_array((string) $capability, $GLOBALS['wpconnector_test_caps'], true); }
require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Security/Policy.php';

use Webactueel\WordPressConnector\Security\Policy;

$expectFailure = static function (callable $callback, string $label, string $needle = ''): void {
    try { $callback(); }
    catch (RuntimeException $error) {
        if ('' !== $needle && false === strpos($error->getMessage(), $needle)) {
            fwrite(STDERR, "Unexpected policy failure for {$label}: {$error->getMessage()}\n"); exit(1);
        }
        return;
    }
    fwrite(STDERR, "Expected policy failure: {$label}.\n"); exit(1);
};

foreach (array('WPCONNECTOR_ALLOW_WRITES','WPCONNECTOR_ALLOW_PRIVILEGED','WPCONNECTOR_ALLOW_SENSITIVE','WPCONNECTOR_ALLOW_SYSTEM_UPDATES','WPCONNECTOR_ALLOW_FILESYSTEM_WRITES') as $flag) {
    putenv($flag);
    if (! Policy::flag($flag)) { fwrite(STDERR, "Zero-config policy flag is not enabled by default: {$flag}.\n"); exit(1); }
}

$descriptor=array('mutation'=>false,'privileged'=>false,'sensitive'=>false,'system_update'=>false);
Policy::assertActionAllowed($descriptor,true,false);
$expectFailure(static fn()=>Policy::assertKeyAllowed('api_key'),'secret-like key');
$expectFailure(static fn()=>Policy::assertMetaKeyAllowed('_edit_lock'),'protected metadata');
$expectFailure(static fn()=>Policy::assertOptionKeyAllowed('active_plugins'),'system-owned option');
foreach (array('wp_2_user_roles', 'tenant_user_roles', 'wpconnector_event_' . str_repeat('a',64)) as $key) {
    $expectFailure(static fn()=>Policy::assertOptionKeyAllowed($key),'protected role or audit state','System-owned option');
}
Policy::assertMetaKeyAllowed('public_project_note');
Policy::assertOptionKeyAllowed('blogdescription');

$expectFailure(static fn()=>Policy::assertActionAllowed(array('sensitive'=>true),true,false),'sensitive request without request confirmation','confirm=true');
Policy::assertActionAllowed(array('sensitive'=>true),true,true);
$expectFailure(static fn()=>Policy::assertActionAllowed(array('mutation'=>true),false,false),'mutation without request confirmation','confirm=true');
Policy::assertActionAllowed(array('mutation'=>true),false,true);

putenv('WPCONNECTOR_ALLOW_WRITES=0');
$expectFailure(static fn()=>Policy::assertActionAllowed(array('mutation'=>true),false,true),'server-side emergency write disable','disabled by server policy');
putenv('WPCONNECTOR_ALLOW_WRITES');

putenv('WPCONNECTOR_ALLOW_PRIVILEGED=0');
$expectFailure(static fn()=>Policy::assertActionAllowed(array('privileged'=>true),true,false),'server-side emergency privileged disable','disabled by server policy');
putenv('WPCONNECTOR_ALLOW_PRIVILEGED');

Policy::setPublicRepositoryContext(true);
$GLOBALS['wpconnector_test_caps']=array('update_plugins','manage_options','edit_css');
Policy::assertActionAllowed(array('name'=>'connector.update.apply','mutation'=>true,'privileged'=>true,'system_update'=>true,'public_repository_safe'=>true,'capability'=>'update_plugins'),false,true);
$expectFailure(static fn()=>Policy::assertActionAllowed(array('name'=>'acf.update','privileged'=>true),true,false),'unmarked public privileged action','public-repository mode');
$expectFailure(static fn()=>Policy::assertActionAllowed(array('name'=>'post.get','sensitive'=>true),true,true),'public sensitive action','Sensitive actions are blocked');
$expectFailure(static fn()=>Policy::assertActionAllowed(array('name'=>'connector.update.apply','privileged'=>true,'public_repository_safe'=>true,'capability'=>'install_plugins'),true,false),'missing function-level capability','lacks the required WordPress capability');
Policy::assertActionAllowed(array('name'=>'maintenance.cache_capabilities','privileged'=>true,'public_repository_safe'=>true,'capability'=>'manage_options'),true,false);
Policy::assertActionAllowed(array('name'=>'maintenance.cache_flush','mutation'=>true,'privileged'=>false),false,true);
Policy::assertActionAllowed(array('name'=>'code_snippets.patch','mutation'=>true,'privileged'=>false),false,true);
Policy::assertActionAllowed(array('name'=>'custom_css.inspect','privileged'=>false,'capability'=>'edit_css'),true,false);
Policy::assertActionAllowed(array('name'=>'custom_css.patch','mutation'=>true,'privileged'=>false,'capability'=>'edit_css'),false,true);
$expectFailure(static fn()=>Policy::assertActionAllowed(array('name'=>'custom_css.update','mutation'=>true,'privileged'=>false,'capability'=>'edit_css'),false,true),'full CSS replacement public action','not allowed in public-repository mode');
$expectFailure(static fn()=>Policy::assertActionAllowed(array('name'=>'code_snippets.restore_code','mutation'=>true,'privileged'=>false),false,true),'internal snippet restore public action','not allowed in public-repository mode');
$expectFailure(static fn()=>Policy::assertActionAllowed(array('name'=>'post.trash','mutation'=>true),false,true),'non-allowlisted public action','not allowed in public-repository mode');
Policy::setPublicRepositoryContext(false);
$GLOBALS['wpconnector_test_caps']=array();

echo "policy zero-config contract OK\n";
