<?php
/**
 * Existing theme modification contract: exact raw state, recovery, and scope.
 */
declare(strict_types=1);

$GLOBALS['theme_fixture'] = 'fixture-one';
$GLOBALS['theme_mod_fixture'] = array('sibling' => 'preserved');
$GLOBALS['theme_mod_writes'] = 0;
function get_stylesheet(): string { return $GLOBALS['theme_fixture']; }
function get_theme_mods(): array { return $GLOBALS['theme_mod_fixture']; }
function get_theme_mod($name, $default = false) { return $GLOBALS['theme_mod_fixture'][$name] ?? $default; }
function set_theme_mod($name, $value): void {
    ++$GLOBALS['theme_mod_writes'];
    if (!empty($GLOBALS['drop_theme_write'])) { return; }
    $GLOBALS['theme_mod_fixture'][$name] = $value;
}
function remove_theme_mod($name): void {
    ++$GLOBALS['theme_mod_writes'];
    unset($GLOBALS['theme_mod_fixture'][$name]);
}
function sanitize_key($name): string { return strtolower((string) $name); }

$root = dirname(__DIR__);
foreach (array('Support/Json.php', 'Support/class-fingerprint.php', 'Support/Input.php',
    'Security/Policy.php', 'Adapters/class-coreadapter.php') as $path) {
    require_once $root . '/plugin/wordpressconnector/includes/' . $path;
}
$adapter = new \Webactueel\WordPressConnector\Adapters\CoreAdapter();
$normal = array('name'=>'layout_mode', 'value'=>'wide');
$before = $adapter->themeModUpdate($normal, array('dry_run'=>true));
$added = $adapter->themeModUpdate($normal, array('dry_run'=>false));
if (1 !== $GLOBALS['theme_mod_writes'] || true !== ($added['readback_verified'] ?? null)) {
    throw new LogicException('Stored theme modification was not verified.');
}
$undo = $added['_rollback']['payload'];
$GLOBALS['theme_fixture'] = 'fixture-other';
try {
    $adapter->themeModUpdate($undo, array('rollback_mode'=>true));
    throw new LogicException('Theme rollback was not tied to the source theme.');
} catch (RuntimeException $error) {
    if ('WordPress theme modification rollback state changed.' !== $error->getMessage()) { throw $error; }
}
$GLOBALS['theme_fixture'] = 'fixture-one';
$GLOBALS['theme_mod_fixture']['layout_mode'] = 'later-value';
try {
    $adapter->themeModUpdate($undo, array('rollback_mode'=>true));
    throw new LogicException('A stale theme modification rollback was accepted.');
} catch (RuntimeException $error) {
    if ('WordPress theme modification rollback state changed.' !== $error->getMessage()) { throw $error; }
}
if (1 !== $GLOBALS['theme_mod_writes']) { throw new LogicException('Stale recovery wrote to WordPress.'); }
$GLOBALS['theme_mod_fixture']['layout_mode'] = 'wide';
$adapter->themeModUpdate($undo, array('rollback_mode'=>true));
if (array('sibling'=>'preserved') !== $GLOBALS['theme_mod_fixture']) {
    throw new LogicException('Recovery did not restore absence while preserving the sibling.');
}
$GLOBALS['theme_mod_fixture']['layout_mode'] = null;
$null = $adapter->themeModUpdate($normal, array('dry_run'=>true));
if (($before['_current_fingerprint'] ?? null) === ($null['_current_fingerprint'] ?? null)) {
    throw new LogicException('A present null theme modification collided with absence.');
}
$changed = $adapter->themeModUpdate($normal, array('dry_run'=>false));
$adapter->themeModUpdate($changed['_rollback']['payload'], array('rollback_mode'=>true));
if (!array_key_exists('layout_mode', $GLOBALS['theme_mod_fixture'])
    || null !== $GLOBALS['theme_mod_fixture']['layout_mode']) {
    throw new LogicException('Recovery did not restore an explicitly present null.');
}
$GLOBALS['drop_theme_write'] = true;
try {
    $adapter->themeModUpdate($normal, array('dry_run'=>false));
    throw new LogicException('Dropped theme modification was treated as a success.');
} catch (RuntimeException $error) {
    if ('WordPress theme modification readback failed.' !== $error->getMessage()) { throw $error; }
}
echo "Core theme-mod exact readback, absence/null restore, stale and switched-theme denial OK\n";
