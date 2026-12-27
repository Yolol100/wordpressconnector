<?php
/**
 * Classic-menu IDs must be exact before any lookup or mutation.
 */
declare(strict_types=1);

if (!defined('OBJECT')) define('OBJECT','OBJECT');
$GLOBALS['managed_menu_capability'] = true;
$GLOBALS['managed_menu'] = new WP_Term();
$GLOBALS['managed_menu_writes'] = 0;
$GLOBALS['managed_menu_shared'] = false;
$GLOBALS['managed_menu_conflict'] = null;
$GLOBALS['managed_menu_fault'] = '';
$GLOBALS['managed_menu_deleted'] = false;
$GLOBALS['menu_lookups'] = array();
$GLOBALS['menu_updates'] = 0;
$GLOBALS['menu_deletes'] = 0;
$GLOBALS['menu_item_reads'] = 0;
$GLOBALS['menu_item_meta_reads'] = 0;
$GLOBALS['menu_item_writes'] = 0;
$GLOBALS['menu_item_last_write'] = null;
$GLOBALS['menu_location_reads'] = 0;
$GLOBALS['menu_location_writes'] = 0;
$GLOBALS['menu_location_data'] = array('primary' => 101);
$GLOBALS['menu_fixture'] = (object) array('term_id' => 101, 'name' => 'Primary', 'slug' => 'primary');
function wp_get_nav_menu_object($id) {
    $GLOBALS['menu_lookups'][] = $id;
    // Core falls back to a slug or name when the requested numeric term is missing.
    if (101 === $id || 'Primary' === $id || 999 === $id) {
        return $GLOBALS['menu_fixture'];
    }
    if (998 === $id) {
        return (object) array('term_id' => '998junk');
    }
    return false;
}
function wp_get_nav_menu_items($id): array {
    if (101 !== $id) {
        throw new RuntimeException('Menu items requested for a different target.');
    }
    return array_values(array_map(static fn($id) => new WP_Post($id, $GLOBALS['menu_item_state'][$id]),
        array_keys(array_filter($GLOBALS['menu_item_state'] ?? array(), static fn($state) => 'publish' === $state['status']))));
}
function sanitize_text_field($value): string { return (string) $value; }
function sanitize_key($value): string { return strtolower((string) $value); }
function get_registered_nav_menus(): array {
    ++$GLOBALS['menu_location_reads'];
    return array('primary' => 'Primary navigation');
}
function get_stylesheet(): string { return $GLOBALS['menu_location_theme'] ?? 'test-theme'; }
function get_nav_menu_locations(): array {
    ++$GLOBALS['menu_location_reads'];
    return $GLOBALS['menu_location_data'];
}
function set_theme_mod($name, $value): bool {
    if ('nav_menu_locations' !== $name) {
        throw new RuntimeException('Unexpected theme mod target.');
    }
    ++$GLOBALS['menu_location_writes'];
    if (!empty($GLOBALS['menu_location_drop_write'])) {
        return false;
    }
    $GLOBALS['menu_location_data'] = $value;
    return true;
}
class WP_Error {
    public function get_error_message(): string { return 'private provider detail'; }
}
function is_wp_error($value): bool { return $value instanceof WP_Error; }
function wp_create_nav_menu($name) {
    return $GLOBALS['menu_provider_create'] ?? 404;
}
function wp_update_nav_menu_object($id, $args) {
    ++$GLOBALS['menu_updates'];
    if (101 !== $id) {
        throw new RuntimeException('Incorrect menu update target.');
    }
    if (array_key_exists('menu_provider_update', $GLOBALS)) {
        return $GLOBALS['menu_provider_update'];
    }
    $GLOBALS['menu_fixture']->name = $args['menu-name'];
    return $id;
}
function wp_delete_nav_menu($id) {
    ++$GLOBALS['menu_deletes'];
    if (101 !== $id) {
        throw new RuntimeException('Incorrect menu deletion target.');
    }
    if (array_key_exists('menu_provider_delete', $GLOBALS)) {
        return $GLOBALS['menu_provider_delete'];
    }
    return true;
}
function get_taxonomy($taxonomy) { return (object) array('cap' => (object) array('delete_terms' => 'edit_theme_options', 'assign_terms' => 'edit_theme_options')); }
function get_objects_in_term($term_id, $taxonomy) { return array(); }
function wp_json_encode($value, $flags = 0, $depth = 512) { return json_encode($value, $flags, $depth); }
function wp_delete_term($id, $taxonomy) {
    ++$GLOBALS['menu_deletes'];
    if (101 !== $id || 'nav_menu' !== $taxonomy) return false;
    if (array_key_exists('menu_provider_delete', $GLOBALS)) {
        return $GLOBALS['menu_provider_delete'];
    }
    $GLOBALS['managed_menu_deleted'] = true;
    return true;
}
$GLOBALS['menu_item_state'] = array(
    202 => array(
        'title' => 'Existing menu item', 'url' => 'https://example.test/existing',
        'description' => '', 'attr_title' => '', 'target' => '', 'xfn' => '',
        'status' => 'publish', 'type' => 'custom', 'object' => 'custom',
        'object_id' => 202, 'parent' => 0, 'position' => 1,
    ),
);
class WP_Post {
    public $ID;
    public $post_type = 'nav_menu_item';
    public $post_title;
    public $post_status;
    public $post_content;
    public $post_excerpt;
    public $title;
    public $url;
    public $type;
    public $object;
    public $object_id;
    public $target;
    public $classes = array();
    public $description;
    public $menu_item_parent = 0;
    public $menu_order;
    public function __construct($id, array $state) {
        $this->ID = $id;
        $this->post_title = $state['title'];
        $this->post_status = $state['status'];
        $this->post_content = $state['description'];
        $this->post_excerpt = $state['attr_title'];
        $this->title = $state['title'];
        $this->url = $state['url'];
        $this->type = $state['type'];
        $this->object = $state['object'];
        $this->object_id = $state['object_id'];
        $this->target = $state['target'];
        $this->description = $state['description'];
        $this->menu_order = $state['position'];
    }
}
function get_post($id) {
    ++$GLOBALS['menu_item_reads'];
    if (! is_int($id) || ! isset($GLOBALS['menu_item_state'][$id])) {
        throw new RuntimeException('Incorrect menu item lookup target.');
    }
    return new WP_Post($id, $GLOBALS['menu_item_state'][$id]);
}
function get_post_meta($id, $key = '', $single = false) {
    ++$GLOBALS['menu_item_meta_reads'];
    if (! isset($GLOBALS['menu_item_state'][$id])) {
        throw new RuntimeException('Incorrect menu item metadata target.');
    }
    $state = $GLOBALS['menu_item_state'][$id];
    $values = array(
        '_menu_item_url' => $state['url'],
        '_menu_item_description' => $state['description'],
        '_menu_item_attr_title' => $state['attr_title'],
        '_menu_item_target' => $state['target'],
        '_menu_item_xfn' => $state['xfn'],
        '_menu_item_type' => $state['type'],
        '_menu_item_object' => $state['object'],
        '_menu_item_object_id' => $state['object_id'],
        '_menu_item_menu_item_parent' => $state['parent'],
    );
    return '' === $key ? $values : ($values[$key] ?? '');
}
function wp_get_object_terms($id, $taxonomy, $args = array()) {
    if (! in_array($id, array(202, 303), true) || 'nav_menu' !== $taxonomy) {
        throw new RuntimeException('Incorrect menu item taxonomy lookup target.');
    }
    return array(101);
}
function wp_update_nav_menu_item($menu_id, $item_id, $args) {
    ++$GLOBALS['menu_item_writes'];
    if (101 !== $menu_id || (0 !== $item_id && 202 !== $item_id)) {
        throw new RuntimeException('Menu item target changed.');
    }
    if (array_key_exists('menu_provider_item', $GLOBALS)) {
        return $GLOBALS['menu_provider_item'];
    }
    $GLOBALS['menu_item_last_write'] = array($menu_id, $item_id, $args);
    $target_id = 0 === $item_id ? 303 : 202;
    $state = $GLOBALS['menu_item_state'][$target_id] ?? array(
        'title' => '', 'url' => '', 'description' => '', 'attr_title' => '',
        'target' => '', 'xfn' => '', 'status' => 'draft', 'type' => 'custom',
        'object' => 'custom', 'object_id' => 0, 'parent' => 0, 'position' => 0,
    );
    $mapping = array(
        'menu-item-title' => 'title', 'menu-item-url' => 'url',
        'menu-item-description' => 'description', 'menu-item-attr-title' => 'attr_title',
        'menu-item-target' => 'target', 'menu-item-xfn' => 'xfn',
        'menu-item-status' => 'status', 'menu-item-type' => 'type',
        'menu-item-object' => 'object', 'menu-item-object-id' => 'object_id',
        'menu-item-parent-id' => 'parent', 'menu-item-position' => 'position',
    );
    foreach ($mapping as $source => $target) {
        if (array_key_exists($source, $args)) $state[$target] = $args[$source];
    }
    if ('custom' === $state['type']) {
        $state['object_id'] = $target_id;
        $state['object'] = 'custom';
    }
    $GLOBALS['menu_item_state'][$target_id] = $state;
    return $target_id;
}

$root = dirname(__DIR__);
foreach (array('Support/Json.php', 'Support/class-fingerprint.php', 'Support/Input.php',
    'Security/Policy.php', 'Adapters/class-coreadapter.php') as $path) {
    require_once $root . '/plugin/wordpressconnector/includes/' . $path;
}
$adapter = new \Webactueel\WordPressConnector\Adapters\CoreAdapter();
$aliases = array(
    'postList' => 'post_list',
    'postGet' => 'post_get',
    'postCreate' => 'post_create',
    'postUpdate' => 'post_update',
    'postLiteralReplace' => 'post_literal_replace',
    'postTrash' => 'post_trash',
    'postRestore' => 'post_restore',
    'postRevisions' => 'post_revisions',
    'postRestoreRevision' => 'post_restore_revision',
    'metaGet' => 'meta_get',
    'metaUpdate' => 'meta_update',
    'metaDelete' => 'meta_delete',
    'termList' => 'term_list',
    'termGet' => 'term_get',
    'termCreate' => 'term_create',
    'termUpdate' => 'term_update',
    'termDelete' => 'term_delete',
    'termAssign' => 'term_assign',
    'menuList' => 'menu_list',
    'menuGet' => 'menu_get',
    'menuCreate' => 'menu_create',
    'menuUpdate' => 'menu_update',
    'menuDelete' => 'menu_delete',
    'menuItemUpsert' => 'menu_item_upsert',
    'menuLocationSet' => 'menu_location_set',
    'optionGet' => 'option_get',
    'optionUpdate' => 'option_update',
    'optionDelete' => 'option_delete',
    'networkOptionGet' => 'network_option_get',
    'networkOptionUpdate' => 'network_option_update',
    'networkOptionDelete' => 'network_option_delete',
    'themeModGet' => 'theme_mod_get',
    'themeModUpdate' => 'theme_mod_update',
    'themeModRemove' => 'theme_mod_remove',
    'commentList' => 'comment_list',
    'commentGet' => 'comment_get',
    'commentUpdate' => 'comment_update',
    'commentTrash' => 'comment_trash',
);
foreach (array('comment_moderate', 'menu_item_delete', 'menu_item_restore', 'menu_inspect', 'term_delete_restore', 'menu_delete_restore') as $nativeActionMethod) {
    if (! method_exists($adapter, $nativeActionMethod) || ! is_callable(array($adapter, $nativeActionMethod))) {
        throw new RuntimeException('New Core action handler is missing: ' . $nativeActionMethod);
    }
}
$class = new ReflectionClass($adapter);
$traitAliases = $class->getTraitAliases();
if (count($traitAliases) !== count($aliases)) throw new RuntimeException('Legacy Core action aliases are incomplete.');
foreach ($aliases as $legacy => $canonical) {
    if (!method_exists($adapter, $legacy) || !is_callable(array($adapter, $legacy)) ||
        !method_exists($adapter, $canonical) || !is_callable(array($adapter, $canonical)) ||
        ($traitAliases[$legacy] ?? '') !== 'Webactueel\\WordPressConnector\\Adapters\\CoreAdapterActions::'.$canonical) {
        throw new RuntimeException('Core public method compatibility failed: '.$legacy);
    }
    $old = new ReflectionMethod($adapter, $legacy);
    $new = new ReflectionMethod($adapter, $canonical);
    // PHP 7.4 reports the original trait method name when reflecting an alias.
    // The alias must still exist, be callable and retain its complete signature.
    $reflectedName = PHP_VERSION_ID < 80000 ? $canonical : $legacy;
    if ($old->getName() !== $reflectedName || $old->getDeclaringClass()->getName() !== $class->getName() ||
        !$old->isPublic() || $old->isStatic() !== $new->isStatic() ||
        (string)$old->getReturnType() !== (string)$new->getReturnType() ||
        count($old->getParameters()) !== count($new->getParameters())) {
        throw new RuntimeException('Core method reflection contract changed: '.$legacy);
    }
    foreach ($old->getParameters() as $index => $parameter) {
        $other = $new->getParameters()[$index];
        if ($parameter->getName() !== $other->getName() ||
            (string)$parameter->getType() !== (string)$other->getType() ||
            $parameter->isOptional() !== $other->isOptional() ||
            $parameter->isPassedByReference() !== $other->isPassedByReference() ||
            $parameter->isDefaultValueAvailable() !== $other->isDefaultValueAvailable() ||
            ($parameter->isDefaultValueAvailable() && $parameter->getDefaultValue() !== $other->getDefaultValue())) {
            throw new RuntimeException('Core named argument contract changed: '.$legacy);
        }
    }
}
require_once $root . '/plugin/wordpressconnector/includes/Runtime/class-registry.php';
$registry = new \Webactueel\WordPressConnector\Runtime\Registry();
$adapter->register($registry);
$registered = array();
foreach ($registry->catalog() as $action => $metadata) {
    $handler = $registry->descriptor($action)['handler'];
    if ($handler[0] !== $adapter || !method_exists($adapter, $handler[1]) || !is_callable(array($adapter, $handler[1]))) {
        throw new RuntimeException('Core action did not register its canonical implementation: '.$action);
    }
    $registered[] = $handler[1];
}
if (count($registered) !== count($registry->catalog())) {
    throw new RuntimeException('Core action registration count changed.');
}

$invalid = array(true, false, 101.5, -101, 0, '0', '101junk', '1.01e2',
    ' 101', "101\n", '9999999999999999999999999', array(101));
foreach ($invalid as $id) {
    foreach (array('menuGet', 'menuUpdate', 'menuDelete') as $method) {
        foreach (array(true, false) as $dry_run) {
            $lookups = count($GLOBALS['menu_lookups']);
            $updates = $GLOBALS['menu_updates'];
            $deletes = $GLOBALS['menu_deletes'];
            try {
                if ('menuGet' === $method) {
                    $adapter->menuGet(array('id' => $id));
                } else {
                    $payload = 'menuDelete' === $method ? array('id' => $id) : array('id' => $id, 'name' => 'Bad');
                    $adapter->$method($payload, array('dry_run' => $dry_run));
                }
                throw new RuntimeException('Malformed menu ID was accepted.');
            } catch (RuntimeException $error) {
                if ('menuGet' === $method) {
                    if ('Invalid input: id must be a positive integer.' !== $error->getMessage()) throw $error;
                } elseif ('Menu not found.' !== $error->getMessage()) {
                    throw $error;
                }
            }
            if (count($GLOBALS['menu_lookups']) !== $lookups
                || $GLOBALS['menu_updates'] !== $updates
                || $GLOBALS['menu_deletes'] !== $deletes) {
                throw new RuntimeException('Invalid menu ID reached a WordPress API.');
            }
        }
    }
}
foreach (array(101, '101', '000101') as $id) {
    $snapshot = $adapter->menuGet(array('id' => $id));
    if (($snapshot['menu']['term_id'] ?? null) !== 101) {
        throw new RuntimeException('Valid menu ID lookup regressed.');
    }
}
// Both documented input names resolve through one canonical exact-ID path.
$aliasSnapshot = $adapter->menuGet(array('menu_id' => 101));
if (($aliasSnapshot['menu']['term_id'] ?? null) !== 101) {
    throw new RuntimeException('menu_id compatibility alias did not resolve the exact menu.');
}
try {
    $adapter->menuGet(array('id' => 101, 'menu_id' => 999));
    throw new RuntimeException('Conflicting menu identifiers were accepted.');
} catch (RuntimeException $error) {
    if ('Invalid input: id and menu_id must identify the same menu.' !== $error->getMessage()) throw $error;
}
try {
    $adapter->menuGet(array());
    throw new RuntimeException('Missing menu identifier was accepted.');
} catch (RuntimeException $error) {
    if ('Menu not found.' !== $error->getMessage()) throw $error;
}
foreach ($invalid as $id) {
    try {
        $adapter->menuGet(array('menu_id' => $id));
        throw new RuntimeException('Malformed menu_id alias was accepted.');
    } catch (RuntimeException $error) {
        if ('Invalid input: menu_id must be a positive integer.' !== $error->getMessage()) throw $error;
    }
}
foreach (array(
    array('id' => array(101), 'menu_id' => 101, 'error' => 'Invalid input: id must be a positive integer.'),
    array('id' => 101, 'menu_id' => array(101), 'error' => 'Invalid input: menu_id must be a positive integer.'),
    array('id' => null, 'menu_id' => 101, 'error' => 'Invalid input: id must be a positive integer.'),
    array('id' => '', 'menu_id' => 101, 'error' => 'Invalid input: id must be a positive integer.'),
    array('id' => 101, 'menu_id' => '', 'error' => 'Invalid input: menu_id must be a positive integer.'),
) as $case) {
    try {
        $adapter->menuGet(array('id' => $case['id'], 'menu_id' => $case['menu_id']));
        throw new RuntimeException('Invalid menu identifier pair was accepted.');
    } catch (RuntimeException $error) {
        if ($case['error'] !== $error->getMessage()) throw $error;
    }
}
$by_name = $adapter->menuGet(array('name' => 'Primary'));
if (($by_name['menu']['name'] ?? null) !== 'Primary') {
    throw new RuntimeException('Legacy menu name lookup regressed.');
}
$valid = array('id' => '000101', 'name' => 'Renamed');
$preview = $adapter->menuUpdate($valid, array('dry_run' => true));
if (($preview['after']['id'] ?? null) !== 101
    || $GLOBALS['menu_updates'] !== 0) {
    throw new RuntimeException('Menu update preview changed.');
}
$updated = $adapter->menuUpdate($valid, array('dry_run' => false));
if (($updated['menu_id'] ?? null) !== 101
    || ($updated['_rollback']['payload']['name'] ?? null) !== 'Primary'
    || $GLOBALS['menu_updates'] !== 1) {
    throw new RuntimeException('Valid menu update or rollback changed.');
}
$before_delete = $adapter->menuDelete(array('id' => '000101'), array('dry_run' => true));
if (($before_delete['before']['menu']['id'] ?? null) !== 101
    || $GLOBALS['menu_deletes'] !== 0) {
    throw new RuntimeException('Menu delete dry-run changed.');
}
$deleted = $adapter->menuDelete(array('id' => 101), array('dry_run' => false));
if (($deleted['deleted'] ?? null) !== 101
    || ($deleted['rollback_supported'] ?? null) !== true
    || $GLOBALS['menu_deletes'] !== 1) {
    throw new RuntimeException('Valid menu deletion behavior changed.');
}
$GLOBALS['managed_menu_deleted'] = false;
// menu.item_upsert must reject ambiguous IDs before WordPress is accessed.
$bad_ids = array(true, false, 202.5, -202, '202junk', '2.02e2',
    ' 202', "202\n", '99999999999999999999999999', array(202));
$expectInvalidItem = static function (array $payload, string $errorMessage) use ($adapter): void {
    foreach (array(true, false) as $dryRun) {
        $lookups = count($GLOBALS['menu_lookups']);
        $itemReads = $GLOBALS['menu_item_reads'];
        $metaReads = $GLOBALS['menu_item_meta_reads'];
        $writes = $GLOBALS['menu_item_writes'];
        try {
            $adapter->menuItemUpsert($payload, array('dry_run' => $dryRun));
            throw new RuntimeException('Invalid menu item payload was accepted.');
        } catch (RuntimeException $error) {
            if ($errorMessage !== $error->getMessage()) {
                throw $error;
            }
        }
        if (count($GLOBALS['menu_lookups']) !== $lookups
            || $GLOBALS['menu_item_reads'] !== $itemReads
            || $GLOBALS['menu_item_meta_reads'] !== $metaReads
            || $GLOBALS['menu_item_writes'] !== $writes) {
            throw new RuntimeException('Invalid menu item payload accessed a WordPress API: ' . var_export($payload['menu_id'] ?? null, true) . '; lookups=' . count($GLOBALS['menu_lookups']) . '/' . $lookups . '; item_reads=' . $GLOBALS['menu_item_reads'] . '/' . $itemReads . '; meta_reads=' . $GLOBALS['menu_item_meta_reads'] . '/' . $metaReads . '; writes=' . $GLOBALS['menu_item_writes'] . '/' . $writes);
        }
    }
};
foreach (array_merge($bad_ids, array(0, '0', null)) as $badMenuId) {
    $expectInvalidItem(
        array('menu_id' => $badMenuId, 'item_id' => 0),
        'Menu not found.'
    );
}
foreach ($bad_ids as $badId) {
    $expectInvalidItem(
        array('menu_id' => 101, 'item_id' => $badId),
        'item_id must be a non-negative integer.'
    );
    foreach (array('object_id', 'parent', 'position') as $field) {
        $expectInvalidItem(
            array('menu_id' => 101, 'item_id' => 0, $field => $badId),
            'object_id, parent and position must be non-negative integers.'
        );
    }
}
// A zero item ID creates an item; zero-related fields and valid zero-padded
// IDs must remain available for legacy clients.
$emptyPreview = $adapter->menuItemUpsert(
    array('menu_id' => '000101', 'item_id' => '000', 'title' => 'New link', 'url' => 'https://example.test',
        'object_id' => '000', 'parent' => 0, 'position' => '000'),
    array('dry_run' => true)
);
if (($emptyPreview['would_upsert']['menu_id'] ?? null) !== 101
    || ($emptyPreview['would_upsert']['item_id'] ?? null) !== 0
    || ($emptyPreview['would_upsert']['args']['menu-item-object-id'] ?? null) !== 0
    || ($emptyPreview['would_upsert']['args']['menu-item-parent-id'] ?? null) !== 0
    || ($emptyPreview['would_upsert']['args']['menu-item-position'] ?? null) !== 0
    || $GLOBALS['menu_item_writes'] !== 0) {
    throw new RuntimeException('Valid zero/default menu item preview changed.');
}
$created = $adapter->menuItemUpsert(
    array('menu_id' => 101, 'title' => 'New link', 'url' => 'https://example.test', 'object_id' => 0,
        'parent' => '0', 'position' => 0),
    array('dry_run' => false)
);
if (($created['item_id'] ?? null) !== 303
    || ($created['_rollback']['action'] ?? null) !== 'menu.item_delete'
    || ($created['_rollback']['payload']['menu_id'] ?? null) !== 101
    || ($created['_rollback']['payload']['item_id'] ?? null) !== 303
    || ($GLOBALS['menu_item_last_write'][0] ?? null) !== 101
    || ($GLOBALS['menu_item_last_write'][1] ?? null) !== 0
    || ($GLOBALS['menu_item_last_write'][2]['menu-item-status'] ?? null) !== 'publish'
    || ($GLOBALS['menu_item_state'][303]['status'] ?? null) !== 'publish'
    || ($GLOBALS['menu_item_state'][303]['object_id'] ?? null) !== 303
    || $GLOBALS['menu_item_writes'] !== 1) {
    throw new RuntimeException('New menu item creation or rollback changed.');
}
$updatedPreview = $adapter->menuItemUpsert(
    array('menu_id' => 101, 'item_id' => '000202', 'title' => 'Edited',
        'object_id' => '00055', 'parent' => '000202', 'position' => '003'),
    array('dry_run' => true)
);
if (($updatedPreview['would_upsert']['item_id'] ?? null) !== 202
    || ($updatedPreview['would_upsert']['args']['menu-item-object-id'] ?? null) !== 55
    || ($updatedPreview['would_upsert']['args']['menu-item-parent-id'] ?? null) !== 202
    || ($updatedPreview['would_upsert']['args']['menu-item-position'] ?? null) !== 3
    || ! isset($updatedPreview['_current_fingerprint'])
    || $GLOBALS['menu_item_writes'] !== 1) {
    throw new RuntimeException('Existing menu item preview changed.');
}
$updatedItem = $adapter->menuItemUpsert(
    array('menu_id' => 101, 'item_id' => 202, 'title' => 'Edited',
        'object_id' => 55, 'parent' => 0, 'position' => 3),
    array('dry_run' => false)
);
if (($updatedItem['item_id'] ?? null) !== 202
    || ($updatedItem['_rollback']['action'] ?? null) !== 'menu.item_upsert'
    || ($updatedItem['_rollback']['payload']['item_id'] ?? null) !== 202
    || ($updatedItem['_rollback']['payload']['_restore'] ?? null) !== true
    || ($GLOBALS['menu_item_last_write'][1] ?? null) !== 202
    || ($GLOBALS['menu_item_last_write'][2]['menu-item-object-id'] ?? null) !== 202
    || $GLOBALS['menu_item_writes'] !== 2) {
    throw new RuntimeException('Existing menu item update or rollback changed.');
}
// Isolate menu-location tests from the preceding menu deletion lifecycle contract.
$GLOBALS['menu_location_data'] = array('primary' => 101);
$GLOBALS['menu_location_reads'] = 0;
$GLOBALS['menu_location_writes'] = 0;
// menu.location_set must fail closed for malformed menu IDs, including on a write.
$badLocationIds = array(true, false, 101.5, -101, '-1', '101junk',
    '1.01e2', ' 101', "101\n", '99999999999999999999999999', array(101));
foreach ($badLocationIds as $badLocationId) {
    foreach (array(true, false) as $dryRun) {
        $reads = $GLOBALS['menu_location_reads'];
        $writes = $GLOBALS['menu_location_writes'];
        try {
            $adapter->menuLocationSet(
                array('location' => 'primary', 'menu_id' => $badLocationId),
                array('dry_run' => $dryRun)
            );
            throw new RuntimeException('Invalid menu location ID was accepted.');
        } catch (RuntimeException $error) {
            if ('menu_id must be a non-negative integer.' !== $error->getMessage()) {
                throw $error;
            }
        }
        if ($reads !== $GLOBALS['menu_location_reads']
            || $writes !== $GLOBALS['menu_location_writes']) {
            throw new RuntimeException('Invalid menu location ID accessed a WordPress API.');
        }
    }
}
$locationPreview = $adapter->menuLocationSet(
    array('location' => 'primary', 'menu_id' => '000101'),
    array('dry_run' => true)
);
if (($locationPreview['before'] ?? null) !== 101
    || ($locationPreview['after'] ?? null) !== 101
    || ! isset($locationPreview['_current_fingerprint'])
    || $GLOBALS['menu_location_writes'] !== 0) {
    throw new RuntimeException('Valid menu location preview changed.');
}
$locationWrite = $adapter->menuLocationSet(
    array('location' => 'primary', 'menu_id' => 101),
    array('dry_run' => false)
);
if (($locationWrite['menu_id'] ?? null) !== 101
    || ($locationWrite['_rollback']['payload']['menu_id'] ?? null) !== 101
    || $GLOBALS['menu_location_writes'] !== 1) {
    throw new RuntimeException('Valid menu location assignment or rollback changed.');
}
$clearPreview = $adapter->menuLocationSet(
    array('location' => 'primary', 'menu_id' => '000'),
    array('dry_run' => true)
);
if (($clearPreview['after'] ?? null) !== 0
    || $GLOBALS['menu_location_writes'] !== 1) {
    throw new RuntimeException('Empty menu location preview changed.');
}
$cleared = $adapter->menuLocationSet(
    array('location' => 'primary', 'menu_id' => 0),
    array('dry_run' => false)
);
if (($cleared['menu_id'] ?? null) !== 0
    || ($cleared['_rollback']['payload']['menu_id'] ?? null) !== 101
    || ($GLOBALS['menu_location_data']['primary'] ?? null) !== 0
    || $GLOBALS['menu_location_writes'] !== 2) {
    throw new RuntimeException('Clearing a menu location or rollback changed.');
}
$omitted = $adapter->menuLocationSet(
    array('location' => 'primary', 'menu_id' => null),
    array('dry_run' => true)
);
if (($omitted['after'] ?? null) !== 0
    || $GLOBALS['menu_location_writes'] !== 2) {
    throw new RuntimeException('Optional menu ID default changed.');
}
try {
    $adapter->menuLocationSet(
        array('location' => 'unknown', 'menu_id' => 101),
        array('dry_run' => false)
    );
    throw new RuntimeException('Unknown location accepted.');
} catch (RuntimeException $error) {
    if ('Unknown menu location.' !== $error->getMessage()) {
        throw $error;
    }
}
if ($GLOBALS['menu_location_writes'] !== 2) {
    throw new RuntimeException('Unknown menu location changed theme state.');
}
$GLOBALS['managed_menu_capability'] = true;
// Exact numeric IDs must never select a different menu through Core's fallback.
// Both previews and writes must fail before reading items or changing state.
foreach (array(999, '000999', 998, 997) as $missingId) {
    foreach (array('menuGet', 'menuUpdate', 'menuDelete', 'menuItemUpsert', 'menuLocationSet') as $method) {
        foreach (array(true, false) as $dryRun) {
            $state = array($GLOBALS['menu_updates'], $GLOBALS['menu_deletes'],
                $GLOBALS['menu_item_reads'], $GLOBALS['menu_item_meta_reads'],
                $GLOBALS['menu_item_writes'], $GLOBALS['menu_location_writes'],
                $GLOBALS['menu_location_data']);
            try {
                if ('menuGet' === $method) {
                    $adapter->$method(array('id' => $missingId));
                } elseif ('menuItemUpsert' === $method) {
                    $adapter->$method(array('menu_id' => $missingId, 'item_id' => 101, 'title' => 'Wrong menu'), array('dry_run' => $dryRun));
                } elseif ('menuLocationSet' === $method) {
                    $adapter->$method(array('menu_id' => $missingId, 'location' => 'primary'), array('dry_run' => $dryRun));
                } elseif ('menuDelete' === $method) {
                    $adapter->$method(array('id' => $missingId), array('dry_run' => $dryRun));
                } else {
                    $adapter->$method(array('id' => $missingId, 'name' => 'Wrong menu'), array('dry_run' => $dryRun));
                }
                throw new RuntimeException('Missing or mismatched menu ID accepted: '.$method);
            } catch (RuntimeException $error) {
                if ('Menu not found.' !== $error->getMessage()) {
                    throw $error;
                }
            }
            if ($state !== array($GLOBALS['menu_updates'], $GLOBALS['menu_deletes'],
                $GLOBALS['menu_item_reads'], $GLOBALS['menu_item_meta_reads'],
                $GLOBALS['menu_item_writes'], $GLOBALS['menu_location_writes'],
                $GLOBALS['menu_location_data'])) {
                throw new RuntimeException('Missing menu ID changed state: '.$method);
            }
        }
    }
}
// A provider may return false when the requested value was already present.
// A failed write must not return a successful mutation or a rollback snapshot.
$GLOBALS['menu_location_drop_write'] = true;
try {
    $same = $adapter->menuLocationSet(array('location' => 'primary', 'menu_id' => 0), array('dry_run' => false));
    if (0 !== ($same['menu_id'] ?? null)) {
        throw new RuntimeException('Unchanged menu location was rejected.');
    }
    try {
        $adapter->menuLocationSet(array('location' => 'primary', 'menu_id' => 101), array('dry_run' => false));
        throw new RuntimeException('Unpersisted menu location reported success.');
    } catch (RuntimeException $error) {
        if ('WordPress menu location readback failed.' !== $error->getMessage()) {
            throw $error;
        }
    }
    if (0 !== $GLOBALS['menu_location_data']['primary']) {
        throw new RuntimeException('Failed provider write changed fixture state.');
    }
} finally {
    unset($GLOBALS['menu_location_drop_write']);
}
// Repairing an orphaned location cannot safely recreate its invalid old target.
$GLOBALS['menu_location_data'] = array('primary' => 999, 'secondary' => 101);
$repairPreview = $adapter->menuLocationSet(array('location' => 'primary', 'menu_id' => 101), array('dry_run' => true));
if (false !== ($repairPreview['rollback_supported'] ?? null) || 999 !== $repairPreview['before']) {
    throw new RuntimeException('Orphaned assignment preview promised invalid rollback.');
}
$repair = $adapter->menuLocationSet(array('location' => 'primary', 'menu_id' => 101), array('dry_run' => false));
if (false !== ($repair['rollback_supported'] ?? null) || isset($repair['_rollback']) ||
    array('primary' => 101, 'secondary' => 101) !== $GLOBALS['menu_location_data']) {
    throw new RuntimeException('Orphan repair returned unusable rollback or changed another location.');
}
$GLOBALS['menu_location_data']['primary'] = '101junk';
foreach (array(true, false) as $dryRun) {
    $writes = $GLOBALS['menu_location_writes'];
    try {
        $adapter->menuLocationSet(array('location' => 'primary', 'menu_id' => 101), array('dry_run' => $dryRun));
        throw new RuntimeException('Malformed existing assignment accepted.');
    } catch (RuntimeException $error) {
        if ('Existing menu location state is malformed.' !== $error->getMessage()) {
            throw $error;
        }
    }
    if ($writes !== $GLOBALS['menu_location_writes'] || '101junk' !== $GLOBALS['menu_location_data']['primary']) {
        throw new RuntimeException('Malformed existing location changed state.');
    }
}
$GLOBALS['menu_location_data'] = array('secondary' => 101);
$assignAbsent = $adapter->menuLocationSet(array('location'=>'primary','menu_id'=>101), array('dry_run'=>false));
$rollbackLocation = $assignAbsent['_rollback']['payload'];
$GLOBALS['menu_location_data']['secondary'] = 0;
$writes = $GLOBALS['menu_location_writes'];
try {
    $adapter->menuLocationSet($rollbackLocation, array('rollback_mode'=>true));
    throw new LogicException('A stale menu assignment rollback was accepted.');
} catch (RuntimeException $error) {
    if ('WordPress menu location rollback state changed.' !== $error->getMessage()) { throw $error; }
}
if ($writes !== $GLOBALS['menu_location_writes'] || 0 !== $GLOBALS['menu_location_data']['secondary']) {
    throw new LogicException('A stale restore changed an unrelated location.');
}
$GLOBALS['menu_location_data']['secondary'] = 101;
$GLOBALS['menu_location_theme'] = 'other-theme';
try {
    $adapter->menuLocationSet($rollbackLocation, array('rollback_mode'=>true));
    throw new LogicException('A rollback against another theme was accepted.');
} catch (RuntimeException $error) {
    if ('WordPress menu location rollback state changed.' !== $error->getMessage()) { throw $error; }
}
unset($GLOBALS['menu_location_theme']);
$restoredAbsent = $adapter->menuLocationSet($rollbackLocation, array('rollback_mode'=>true));
if (true !== ($restoredAbsent['readback_verified'] ?? false)
    || array('secondary'=>101) !== $GLOBALS['menu_location_data']) {
    throw new LogicException('Location recovery did not restore absence and the existing sibling.');
}
$GLOBALS['menu_location_data'] = array('primary'=>'0','secondary'=>101);
$assignZero = $adapter->menuLocationSet(array('location'=>'primary','menu_id'=>101), array('dry_run'=>false));
$adapter->menuLocationSet($assignZero['_rollback']['payload'], array('rollback_mode'=>true));
if (array('primary'=>'0','secondary'=>101) !== $GLOBALS['menu_location_data']) {
    throw new LogicException('Location recovery did not preserve the exact explicit zero.');
}

$GLOBALS['menu_location_data'] = array('primary' => 101);
$GLOBALS['managed_menu_capability'] = true;
$providerCases = array(
    array('menuCreate', array('name' => 'New'), 'create', 'WordPress menu creation failed.', array(new WP_Error(), false, 0, -1, '404')),
    array('menuUpdate', array('id' => 101, 'name' => 'New'), 'update', 'WordPress menu update failed.', array(new WP_Error(), false, 0, 999, '101')),
    array('menuDelete', array('id' => 101), 'delete', 'Term deletion failed; previous object assignments were restored.', array(new WP_Error(), false, null, 1)),
    array('menuItemUpsert', array('menu_id' => 101, 'item_id' => 202, 'title' => 'Changed item'), 'item', 'WordPress menu item update failed.', array(new WP_Error(), false, 0, 999, '202')),
    array('menuItemUpsert', array('menu_id' => 101, 'title' => 'New item', 'url' => 'https://example.test/new'), 'item', 'WordPress menu item update failed.', array(new WP_Error(), false, 0, -1, '303')),
);
foreach ($providerCases as list($method, $payload, $key, $expected, $results)) {
    foreach ($results as $result) {
        $GLOBALS['menu_provider_' . $key] = $result;
        try {
            $adapter->$method($payload, array('dry_run' => false));
            throw new RuntimeException('Invalid provider result accepted: ' . $method);
        } catch (RuntimeException $error) {
            if ($expected !== $error->getMessage()) {
                throw $error;
            }
        } finally {
            unset($GLOBALS['menu_provider_' . $key]);
        }
    }
}
if (404 !== ($adapter->menuCreate(array('name' => 'New'), array('dry_run' => false))['menu_id'] ?? null)) {
    throw new RuntimeException('Valid menu creation changed.');
}
echo "Classic-menu exact ID and rollback contract OK\n";

// Managed rename: WordPress's legacy menu API cannot restore an arbitrary original
// slug; the bounded managed path must use the exact term API and verify state.
class WP_Term {
    public int $term_id = 101;
    public int $term_taxonomy_id = 301;
    public string $taxonomy = 'nav_menu';
    public string $name = 'Primary Menu';
    public string $slug = 'custom-original-slug';
    public string $description = 'Keep this description';
    public int $parent = 0;
    public int $term_group = 0;
    public int $count = 3;
}
$GLOBALS['managed_menu'] = new WP_Term();
$GLOBALS['managed_menu_writes'] = 0;
$GLOBALS['managed_menu_capability'] = true;
$GLOBALS['managed_menu_shared'] = false;
$GLOBALS['managed_menu_conflict'] = null;
$GLOBALS['managed_menu_fault'] = '';
function get_term($id, $tax) {
    return ! $GLOBALS['managed_menu_deleted'] && 101 === $id && 'nav_menu' === $tax ? clone $GLOBALS['managed_menu'] : false;
}
function wp_term_is_shared($id): bool { return $GLOBALS['managed_menu_shared']; }
function current_user_can($cap, ...$args): bool {
    return $GLOBALS['managed_menu_capability'] && in_array($cap, array('edit_theme_options', 'edit_term'), true);
}
function sanitize_title($value): string { return strtolower(preg_replace('/[^A-Za-z0-9-]+/', '-', trim($value))); }
function get_term_by($field, $value, $tax) {
    if ('nav_menu' !== $tax) throw new LogicException('Wrong taxonomy lookup.');
    if ($GLOBALS['managed_menu_conflict'] === $value) {
        $other = new WP_Term();
        $other->term_id = 102;
        return $other;
    }
    $term = $GLOBALS['managed_menu'];
    return $term->$field === $value ? clone $term : false;
}
function wp_slash($value) { return $value; }
function wp_update_term($id, $tax, $args) {
    if (101 !== $id || 'nav_menu' !== $tax || array('name','slug') !== array_keys($args)) {
        throw new LogicException('Managed menu provider received unbounded fields.');
    }
    ++$GLOBALS['managed_menu_writes'];
    $fault = $GLOBALS['managed_menu_fault'];
    $GLOBALS['managed_menu_fault'] = '';
    if ('drop' !== $fault) {
        $GLOBALS['managed_menu']->name = $args['name'];
        $GLOBALS['managed_menu']->slug = 'third-state' === $fault ? 'concurrent-slug' : $args['slug'];
    }
    if ('throw-after' === $fault) throw new RuntimeException('Synthetic provider failure.');
    return array('term_id' => 101, 'term_taxonomy_id' => 301);
}
$managedContext = array('management_execution'=>true, 'dry_run'=>true);
$originalManaged = (array)$GLOBALS['managed_menu'];
$rename = array('id'=>101,'name'=>'Renamed Menu');
$managedPreview = $adapter->menuUpdate($rename,$managedContext);
$managedFingerprint = $managedPreview['_current_fingerprint'];
$managedRollback = $managedPreview['_rollback']['payload'];
if ('custom-original-slug' !== ($managedPreview['before']['slug'] ?? null)
    || 'renamed-menu' !== ($managedPreview['after']['slug'] ?? null)
    || 'custom-original-slug' !== ($managedRollback['_menu_restore']['slug'] ?? null)
    || $managedFingerprint !== ($managedRollback['_menu_restore']['expected_restored_fingerprint'] ?? null)
    || 0 !== $GLOBALS['managed_menu_writes']) {
    throw new LogicException('Managed menu preview did not bind exact original and proposed slug.');
}
$managedWrite = array('management_execution'=>true, 'expected_prewrite_fingerprint'=>$managedFingerprint);
$expectManagedFailure = static function(array $payload,array $context,string $message) use ($adapter): void {
    try {
        $adapter->menuUpdate($payload,$context);
        throw new LogicException('Managed menu unsafe action accepted.');
    } catch (RuntimeException $error) {
        if ($message !== $error->getMessage()) throw $error;
    }
};
$expectManagedFailure($rename,array_merge($managedWrite,array('expected_prewrite_fingerprint'=>str_repeat('0',64))),
    'WordPress native management pre-write state changed.');
foreach (array('name'=>'Renamed Menu','slug'=>'renamed-menu') as $field=>$value) {
    $GLOBALS['managed_menu_conflict'] = $value;
    $expectManagedFailure($rename,$managedWrite,'WordPress menu name or slug conflicts with another term.');
}
$GLOBALS['managed_menu_conflict'] = null;
$GLOBALS['managed_menu_shared'] = true;
$expectManagedFailure($rename,$managedWrite,'WordPress menu term state cannot be safely restored.');
$GLOBALS['managed_menu_shared'] = false;
$GLOBALS['managed_menu_capability'] = false;
$expectManagedFailure($rename,$managedWrite,'WordPress menu rename target is not authorized.');
$GLOBALS['managed_menu_capability'] = true;
$expectManagedFailure(array_merge($rename,array('slug'=>'arbitrary')), $managedWrite,
    'WordPress menu rename target is not authorized.');
if (0 !== $GLOBALS['managed_menu_writes']) throw new LogicException('Unsafe menu reached provider.');
$managedResult = $adapter->menuUpdate($rename,$managedWrite);
if (true !== ($managedResult['readback_verified'] ?? false)
    || $managedPreview['after'] !== ($managedResult['after'] ?? null)
    || 'renamed-menu' !== $GLOBALS['managed_menu']->slug
    || 'Keep this description' !== $GLOBALS['managed_menu']->description
    || $managedRollback !== ($managedResult['_rollback']['payload'] ?? null)
    || 1 !== $GLOBALS['managed_menu_writes']) {
    throw new LogicException('Managed menu verified rename failed or changed unrelated state.');
}
$managedRestore = array('management_execution'=>true,'rollback_mode'=>true);
$GLOBALS['managed_menu']->slug = 'concurrent-slug';
$expectManagedFailure($managedRollback,$managedRestore,'WordPress menu rename rollback state changed.');
if (1 !== $GLOBALS['managed_menu_writes']) throw new LogicException('Stale restore reached provider.');
$GLOBALS['managed_menu']->slug = 'renamed-menu';
$GLOBALS['managed_menu_conflict'] = 'custom-original-slug';
$expectManagedFailure($managedRollback,$managedRestore,'WordPress menu name or slug conflicts with another term.');
$GLOBALS['managed_menu_conflict'] = null;
$restoredManaged = $adapter->menuUpdate($managedRollback,$managedRestore);
$observedManaged = $adapter->menuUpdate(array('id'=>101,'name'=>'Primary Menu'),$managedContext);
if (true !== ($restoredManaged['restored'] ?? false) || 2 !== $GLOBALS['managed_menu_writes']
    || $originalManaged !== (array)$GLOBALS['managed_menu']
    || $managedFingerprint !== $observedManaged['_current_fingerprint']) {
    throw new LogicException('Managed menu restore did not recover exact original slug and term state.');
}
foreach (array('drop','throw-after') as $fault) {
    $GLOBALS['managed_menu_fault'] = $fault;
    $beforeWrites = $GLOBALS['managed_menu_writes'];
    $expectManagedFailure($rename,$managedWrite,'WordPress menu rename failed; original term state independently verified.');
    if ($originalManaged !== (array)$GLOBALS['managed_menu']
        || $beforeWrites + ('drop' === $fault ? 1 : 2) !== $GLOBALS['managed_menu_writes']) {
        throw new LogicException('Failed menu mutation was not correctly bounded or restored.');
    }
}
$GLOBALS['managed_menu_fault'] = 'third-state';
$beforeWrites = $GLOBALS['managed_menu_writes'];
$expectManagedFailure($rename,$managedWrite,'WordPress menu rename outcome is unknown; manual review required.');
if ($beforeWrites + 1 !== $GLOBALS['managed_menu_writes'] || 'concurrent-slug' !== $GLOBALS['managed_menu']->slug) {
    throw new LogicException('Unrecognized concurrent menu state was overwritten.');
}
echo "PASS: managed menu exact name/slug preview, grant capability, collision and stale guards, independent readback, exact rollback, provider-failure recovery and third-state denial\n";
