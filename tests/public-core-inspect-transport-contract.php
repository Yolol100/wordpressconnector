<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$validator = $root . '/scripts/validate-public-request.php';
$builder = $root . '/scripts/build-public-receipt.php';
$tmp = sys_get_temp_dir() . '/wpc-public-core-inspect-' . bin2hex(random_bytes(6));
if (! mkdir($tmp, 0700, true) && ! is_dir($tmp)) {
    throw new RuntimeException('Cannot create isolated core inspect fixture.');
}
register_shutdown_function(static function () use ($tmp): void {
    foreach (glob($tmp . '/*') ?: array() as $path) @unlink($path);
    @rmdir($tmp);
});
$store = static function (string $name, array $value) use ($tmp): string {
    $path = $tmp . '/' . $name . '.json';
    file_put_contents($path, json_encode($value, JSON_THROW_ON_ERROR));
    return $path;
};
$run = static function (string $script, array $arguments): array {
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script);
    foreach ($arguments as $arg) $command .= ' ' . escapeshellarg($arg);
    $output = array();
    $code = 0;
    exec($command . ' 2>&1', $output, $code);
    return array($code, implode("\n", $output));
};
$request = array(
    'version' => 1,
    'site_url' => 'https://example.test',
    'request_id' => 'core-inspect-transport-0001',
    'action' => 'core.inspect',
    'payload' => array(),
    'dry_run' => true,
    'confirm' => false,
);
list($code, $log) = $run($validator, array($store('request', $request)));
if (0 !== $code) throw new RuntimeException('Bounded public core inspection rejected: ' . $log);
$invalid = array();
$x = $request; $x['payload'] = array('plugins' => true); $invalid[] = $x;
$x = $request; $x['dry_run'] = false; $x['confirm'] = true; $x['expected_fingerprint'] = str_repeat('a',64); $invalid[] = $x;
$x = $request; $x['expected_state_token'] = 'private'; $invalid[] = $x;
$x = $request; $x['confirm'] = true; $invalid[] = $x;
foreach ($invalid as $index => $case) {
    list($code) = $run($validator, array($store('invalid-' . $index, $case)));
    if (0 === $code) throw new RuntimeException('Unsafe public core inspection passed case ' . $index);
}
$result = array(
    'version' => 1, 'ok' => true, 'request_id' => $request['request_id'],
    'action' => 'core.inspect', 'dry_run' => true,
    'data' => array('version' => '6.9.0', 'update_available' => false,
        'site_health' => array('status' => 'cached', 'good' => 8, 'recommended' => 1, 'critical' => 0)),
);
$out = $tmp . '/receipt.json';
list($code, $log) = $run($builder, array($store('receipt-request', $request), $store('result', $result), $out));
$receipt = 0 === $code ? json_decode((string) file_get_contents($out), true, 512, JSON_THROW_ON_ERROR) : array();
if (0 !== $code || ($receipt['action'] ?? null) !== 'core.inspect'
    || ($receipt['full_result_persisted'] ?? null) !== false
    || ($receipt['version'] ?? null) !== 1
    || array_intersect(array('site_health','update_available'), array_keys($receipt))) {
    throw new RuntimeException('Public core receipt leaked source data or failed: ' . $log);
}
echo "Public core.inspect request and sanitized receipt contract PASS.\n";
