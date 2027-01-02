<?php

declare(strict_types=1);

require_once __DIR__ . '/fixtures/wordpress-escape-fixture.php';

$root = dirname(__DIR__);
require_once $root . '/plugin/wordpressconnector/includes/Support/class-fingerprint.php';
require_once $root . '/plugin/wordpressconnector/includes/Support/Input.php';
require_once $root . '/plugin/wordpressconnector/includes/Runtime/class-registry.php';
require_once $root . '/plugin/wordpressconnector/includes/Adapters/ConnectorUpdateAdapter.php';

use Webactueel\WordPressConnector\Adapters\ConnectorUpdateAdapter;
use Webactueel\WordPressConnector\Runtime\Registry;
use Webactueel\WordPressConnector\Support\Input;

$expectFailure = static function (callable $callback, string $label): void {
    try {
        $callback();
    } catch (RuntimeException $error) {
        return;
    }
    fwrite(STDERR, "Expected security-boundary failure: {$label}.\n");
    exit(1);
};

$registry = new Registry();
$registry->register('test.secure', static fn(): array => array('ok' => true), array(
    'privileged' => true,
    'public_repository_safe' => true,
    'capability' => 'update_plugins',
));
$descriptor = $registry->descriptor('test.secure');
if (true !== $descriptor['public_repository_safe'] || 'update_plugins' !== $descriptor['capability']) {
    fwrite(STDERR, "Registry discarded security metadata.\n");
    exit(1);
}
$catalog = $registry->catalog();
if (true !== $catalog['test.secure']['public_repository_safe'] || 'update_plugins' !== $catalog['test.secure']['capability']) {
    fwrite(STDERR, "Registry catalog discarded security metadata.\n");
    exit(1);
}
// Untrusted action identifiers must not be reflected in exception text.
// The request already contains the attempted action; no raw identifier is
// needed in an error that could be displayed or written to a log.
$unsafe_names = array(
	array( 'register', "invalid<script>alert(1)</script>\r\n", 'Invalid action name.' ),
	array( 'descriptor', "unknown<script>alert(1)</script>\r\n", 'Unknown connector action.' ),
);
foreach ( $unsafe_names as $case ) {
	try {
		if ( 'register' === $case[0] ) {
			$registry->register( $case[1], static fn(): array => array() );
		} else {
			$registry->descriptor( $case[1] );
		}
		throw new RuntimeException( 'Untrusted Registry identifier unexpectedly accepted.' );
	} catch ( RuntimeException $error ) {
		if ( $error->getMessage() !== $case[2]
			|| false !== strpos( $error->getMessage(), '<script>' )
			|| false !== strpos( $error->getMessage(), "\r" )
			|| false !== strpos( $error->getMessage(), "\n" ) ) {
			throw new RuntimeException( 'Registry exposed untrusted action data in a user-facing error.' );
		}
	}
}
$expectFailure(static function (): void {
    $r = new Registry();
    $r->register('test.badcap', static fn(): array => array(), array('capability' => 'Bad Capability'));
}, 'invalid action capability');
$expectFailure(static fn() => Input::boolValue('false', 'payload.flag'), 'string boolean');
$expectFailure(static fn() => Input::boolValue(1, 'payload.flag'), 'integer boolean');
if (true !== Input::boolValue(true, 'payload.flag') || false !== Input::boolValue(false, 'payload.flag')) {
    fwrite(STDERR, "Strict boolean helper changed valid booleans.\n");
    exit(1);
}

$updates = new Registry();
(new ConnectorUpdateAdapter())->register($updates);
foreach (array('connector.update.check', 'connector.update.apply') as $action) {
    if (true !== $updates->descriptor($action)['public_repository_safe']) {
        fwrite(STDERR, "Canonical public self-update action lost its public_repository_safe marker: {$action}.\n");
        exit(1);
    }
}

$system = (string) file_get_contents($root . '/plugin/wordpressconnector/includes/Adapters/SystemAdapter.php');
$system .= (string) file_get_contents($root . '/plugin/wordpressconnector/includes/Adapters/trait-systemadapteractions.php');
$core = (string) file_get_contents($root . '/plugin/wordpressconnector/includes/Adapters/class-coreadapter.php');
$core .= (string) file_get_contents($root . '/plugin/wordpressconnector/includes/Adapters/trait-coreadapteractions.php');
$filesystem = (string) file_get_contents($root . '/plugin/wordpressconnector/includes/Adapters/class-filesystemadapter.php');
$filesystem .= (string) file_get_contents($root . '/plugin/wordpressconnector/includes/Adapters/trait-filesystemadapteractions.php');
$systemCompact = preg_replace('/\\s+/', '', $system);
$coreCompact = preg_replace('/\\s+/', '', $core);
$filesystemCompact = preg_replace('/\\s+/', '', $filesystem);
if (! is_string($systemCompact) || ! is_string($coreCompact) || ! is_string($filesystemCompact)) { throw new RuntimeException('Could not normalize security-boundary sources.'); }

foreach (array(
    "'capability' => 'create_users'",
    "'capability' => 'edit_users'",
    "'capability' => 'delete_users'",
    "'capability' => 'promote_users'",
    "'capability' => 'activate_plugins'",
    "'capability' => 'install_plugins'",
    "'capability' => 'update_plugins'",
    "'capability' => 'delete_plugins'",
    "'capability' => 'switch_themes'",
    "'capability' => 'install_themes'",
    "'capability' => 'update_themes'",
    "'capability' => 'delete_themes'",
    "'capability' => 'update_core'",
    'wp_get_scheduled_event($hook, $args)',
    'cron.run only accepts an existing scheduled hook with the exact argument set.',
    'cron.schedule only reschedules an existing hook with the exact argument set.',
    "Input::boolValue(\$grant, 'payload.capabilities.' . \$cap)",
) as $needle) {
    if (strpos($systemCompact, preg_replace('/\\s+/', '', $needle)) === false) {
        fwrite(STDERR, "Missing SystemAdapter boundary: {$needle}\n");
        exit(1);
    }
}
// The four network-site operations were deliberately retired. The security
// boundary now requires absence from the actual SystemAdapter registry, not
// a capability descriptor that would reintroduce an exposed action.
require_once $root . '/plugin/wordpressconnector/includes/Adapters/SystemAdapter.php';
$systemRegistry = new Registry();
(new \Webactueel\WordPressConnector\Adapters\SystemAdapter())->register($systemRegistry);
foreach (array('multisite.site.list', 'multisite.site.create', 'multisite.site.update', 'multisite.site.delete') as $retired) {
    if (isset($systemRegistry->catalog()[$retired])) {
        throw new RuntimeException('Retired network-site action exposed in registry.');
    }
    $expectFailure(static fn() => $systemRegistry->descriptor($retired), 'retired network-site action');
}
if (substr_count($systemCompact, 'wp_get_scheduled_event($hook,$args)') < 2) {
    fwrite(STDERR, "Cron run and schedule must both bind to an existing exact event.\n");
    exit(1);
}
if (substr_count($coreCompact, 'Policy::assertMetaKeyAllowed($key);') !== 3) {
    fwrite(STDERR, "All three generic meta actions must reject protected/internal metadata.\n");
    exit(1);
}
if (substr_count($coreCompact, 'Policy::assertOptionKeyAllowed($name);') !== 6) {
    fwrite(STDERR, "Site and network generic option actions must reject system-owned options.\n");
    exit(1);
}
foreach (array("'edit_plugins'", "'edit_themes'", 'Current user lacks the required filesystem capability') as $needle) {
    if (strpos($filesystemCompact, preg_replace('/\\s+/', '', $needle)) === false) {
        fwrite(STDERR, "Missing filesystem capability boundary: {$needle}\n");
        exit(1);
    }
}

echo "security boundary contract OK\n";
