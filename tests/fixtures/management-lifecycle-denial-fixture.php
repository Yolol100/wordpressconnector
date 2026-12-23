<?php
/**
 * Extends durable-persistence-contract.php with signed central lifecycle cases.
 * All capabilities, installed targets, state and hook effects are local fixtures.
 */
declare(strict_types=1);

use Webactueel\WordPressConnector\Adapters\SystemAdapter;
use Webactueel\WordPressConnector\Runtime\Registry;
use Webactueel\WordPressConnector\Runtime\Request;
use Webactueel\WordPressConnector\Runtime\Runner;
use Webactueel\WordPressConnector\Security\OutboundManagementAuthorization as ManagementGrant;
use Webactueel\WordPressConnector\Support\Fingerprint;

require_once $root . '/Adapters/SystemAdapter.php';

// Preserve the real action metadata; replace only the WordPress provider with
// an instrumented fixture. The Runner, signed grant validator, and persistence
// stores are real. A confirmed provider entry would emit a non-reversible effect.
$nativeLifecycleRegistry = new Registry();
(new SystemAdapter())->register($nativeLifecycleRegistry);
$lifecycleRegistry = new Registry();
$lifecycleRunner = new Runner($lifecycleRegistry, $snap, $proc);
$lifecycleCases = array(
    'plugin.activate' => array('payload' => array('file' => 'fixture/fixture.php', 'network_wide' => false), 'before' => false, 'after' => true),
    'plugin.deactivate' => array('payload' => array('file' => 'fixture/fixture.php', 'network_wide' => false), 'before' => true, 'after' => false),
    'theme.switch' => array('payload' => array('stylesheet' => 'fixture-candidate'), 'before' => 'fixture-original', 'after' => 'fixture-candidate'),
);
$lifecycleProviderCalls = array();
$lifecycleHookEffects = array();
$lifecycleState = array();
$GLOBALS['durable_lifecycle_caps'] = true; // grants in memory only for this synthetic case.
foreach ($lifecycleCases as $action => $case) {
    $lifecycleProviderCalls[$action] = 0;
    $lifecycleState[$action] = $case['before'];
    $metadata = $nativeLifecycleRegistry->catalog()[$action];
    durableAssert(true === $metadata['mutation'] && true === $metadata['privileged'],
        'Lifecycle fixture lost its native mutation/privilege boundary.');
    $lifecycleRegistry->register($action, static function (array $payload, array $context) use (
        $action, $case, &$lifecycleProviderCalls, &$lifecycleHookEffects, &$lifecycleState
    ): array {
        ++$lifecycleProviderCalls[$action];
        if (empty($context['dry_run'])) {
            $lifecycleHookEffects[] = array('irreversible_hook_effect', $action);
            $lifecycleState[$action] = $case['after'];
        }
        $before = $case['before'];
        $after = $case['after'];
        if ('theme.switch' === $action) {
            return array('before' => $before, 'after' => $after, '_current_fingerprint' => Fingerprint::make($before));
        }
        return array('before_active' => $before, 'after_active' => $after, 'network_wide' => false,
            '_current_fingerprint' => Fingerprint::make($before));
    }, $metadata);
}

$lifecycleRequest = static function (string $requestId, array $operation, bool $dryRun) use ($lifecycleRunner): array {
    return $lifecycleRunner->run(Request::fromArray(array(
        'version' => 1, 'request_id' => $requestId, 'action' => 'connector.batch',
        'payload' => array('operations' => array($operation)), 'dry_run' => $dryRun, 'confirm' => true,
    )), array('management_execution' => true));
};
$lifecycleIndex = 0;
foreach ($lifecycleCases as $action => $case) {
    $operation = array('action' => $action, 'payload' => $case['payload']);
    $deniedBody = array('operations' => array($operation));
    durableAssert(false === $management_reader->invoke(null, $deniedBody, 'apply', ManagementGrant::approved_actions($lifecycleRegistry)),
        'A lifecycle action passed the signed validator without its grant.');
    durableAssert(ManagementGrant::approve($lifecycleRegistry, array('connector.batch', $action)),
        'Could not set up an explicit synthetic lifecycle grant.');
    $grants = ManagementGrant::approved_actions($lifecycleRegistry);
    durableAssert(true === $management_reader->invoke(null, $deniedBody, 'preview', $grants),
        'The exact signed preview was not eligible in the synthetic grant fixture.');
    $previewId = 'management-exec-' . sprintf('%032x', 500 + ++$lifecycleIndex);
    $preview = $lifecycleRequest($previewId, $operation, true);
    durableAssert(true === ($preview['ok'] ?? false) && 1 === $lifecycleProviderCalls[$action]
        && $case['before'] === $lifecycleState[$action] && array() === $lifecycleHookEffects,
        'Preview ran a hook, changed state, or did not inspect the exact lifecycle target.');
    $operation['expected_fingerprint'] = $preview['data']['operations'][0]['expected_fingerprint'] ?? '';
    durableAssert(Fingerprint::make($case['before']) === $operation['expected_fingerprint'],
        'The eligible lifecycle preview did not return its exact native fingerprint.');
    durableAssert(true === $management_reader->invoke(null, array('operations' => array($operation)), 'apply', $grants),
        'Confirmed operation was not eligible in the exact synthetic signed grant.');
    $applyId = 'management-exec-' . sprintf('%032x', 500 + ++$lifecycleIndex);
    $beforeCalls = $lifecycleProviderCalls;
    $blocked = $lifecycleRequest($applyId, $operation, false);
    $audit = get_option('wpconnector_event_' . hash('sha256', $applyId . ':0'));
    durableAssert(false === ($blocked['ok'] ?? true)
        && false !== strpos($blocked['error'] ?? '', 'No verified pre-write recovery adapter')
        && $beforeCalls === $lifecycleProviderCalls && array() === $lifecycleHookEffects
        && $case['before'] === $lifecycleState[$action]
        && 'blocked_before_execution' === ($audit['result'] ?? null) && 'none' === ($audit['recovery'] ?? null)
        && null === $snap->get('pre-' . $applyId) && null === $snap->get($applyId),
        'Uncertified lifecycle apply reached a provider or advertised recovery: ' . json_encode($blocked));
    // Even a fabricated recent durable snapshot with the exact inverse action
    // cannot authorize signed manual lifecycle recovery: the action itself has
    // no complete independently verified restore contract.
    $inverseAction = array('plugin.activate' => 'plugin.deactivate',
        'plugin.deactivate' => 'plugin.activate', 'theme.switch' => 'theme.switch')[$action];
    $inversePayload = 'theme.switch' === $action ? array('stylesheet' => $case['before']) : $case['payload'];
    $forgedId = 'management-exec-' . sprintf('%032x', 500 + ++$lifecycleIndex);
    $snap->put($forgedId, array('action' => 'connector.batch', 'payload' => array('operations' => array(
        array('action' => $inverseAction, 'payload' => $inversePayload),
    ))), array('source_action' => 'connector.batch', 'management_actions' => array($action)));
    $restoreId = 'management-exec-' . sprintf('%032x', 500 + ++$lifecycleIndex);
    $restore = $lifecycleRunner->run(Request::fromArray(array(
        'version' => 1, 'request_id' => $restoreId, 'action' => 'connector.rollback',
        'payload' => array('request_id' => $forgedId), 'dry_run' => false, 'confirm' => true,
    )), array('management_rollback' => true, 'management_rollback_action' => $action));
    durableAssert(false === ($restore['ok'] ?? true)
        && false !== strpos($restore['error'] ?? '', 'Central recovery requires a recent verified snapshot for the exact approved action')
        && $beforeCalls === $lifecycleProviderCalls && array() === $lifecycleHookEffects && $case['before'] === $lifecycleState[$action],
        'A forged central lifecycle restore snapshot reached its provider: ' . json_encode($restore));
    durableAssert(ManagementGrant::revoke(), 'Could not revoke the synthetic lifecycle grant.');
    durableAssert(false === $management_reader->invoke(null, array('operations' => array($operation)), 'apply',
        ManagementGrant::approved_actions($lifecycleRegistry)), 'Revoked lifecycle grant stayed usable.');
}
$GLOBALS['durable_lifecycle_caps'] = false;
durableAssert(array('plugin.activate' => false, 'plugin.deactivate' => true, 'theme.switch' => 'fixture-original') === $lifecycleState,
    'A lifecycle operation changed the original synthetic state.');
echo "PASS: exact signed plugin activation/deactivation and theme-switch previews accepted; all three confirmed writes and forged signed restores denied before provider/hooks, no false rollback receipt\n";
