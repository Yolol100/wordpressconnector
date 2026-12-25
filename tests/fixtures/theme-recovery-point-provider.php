<?php
declare(strict_types=1);

namespace Webactueel\WordPressConnector\Adapters;

/**
 * Test-only verified provider boundary for the isolated theme lifecycle test.
 * The signed recovery provider is covered by the dedicated provider contract.
 */
final class RecoveryPointProvider {
    public function verify($id, $signature, $action, $type, $target): array {
        return array(
            'id' => 'theme-fixture-recovery-point',
            'action' => (string) $action,
            'type' => (string) $type,
            'target' => (string) $target,
            'signature' => 'theme-fixture-signature',
        );
    }
}
