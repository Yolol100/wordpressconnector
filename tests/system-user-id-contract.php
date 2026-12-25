<?php
/**
 * Exact user target IDs and non-lossy reassignment regression contract.
 */
declare(strict_types=1);

class WP_User {
    public $ID;
    public $user_login = 'target';
    public $user_email = 'before@example.test';
    public $display_name = 'Before';
    public $first_name = 'First';
    public $last_name = 'Last';
    public $description = '';
    public $user_url = '';
    public $roles = array('editor');
    public $allcaps = array('read' => true);

    public function __construct(int $id) { $this->ID = $id; }
    public function set_role(string $role): void {
        ++$GLOBALS['role_writes'];
        $this->roles = array($role);
    }
    public function add_role(string $role): void {
        ++$GLOBALS['role_writes'];
        if (! in_array($role, $this->roles, true)) { $this->roles[] = $role; }
    }
    public function remove_role(string $role): void {
        ++$GLOBALS['role_writes'];
        $this->roles = array_values(array_diff($this->roles, array($role)));
    }
}
$GLOBALS['user_fixture'] = new WP_User(99);
$GLOBALS['other_admin_fixture'] = new WP_User(77);
$GLOBALS['user_lookups'] = 0;
$GLOBALS['user_updates'] = 0;
$GLOBALS['user_deletes'] = array();
$GLOBALS['user_resets'] = 0;
$GLOBALS['role_writes'] = 0;

function get_user_by($field, $id) {
    ++$GLOBALS['user_lookups'];
    if ('id' !== $field || ! is_int($id)) {
        throw new RuntimeException('User lookup received a coerced ID.');
    }
    if (99 === $id) { return $GLOBALS['user_fixture']; }
    return 77 === $id ? $GLOBALS['other_admin_fixture'] : false;
}
// The target fixture user is not the authenticated operator; current-user deletion is a separate protected boundary.
function get_current_user_id(): int { return 55; }
function current_user_can($capability, $id = null): bool { return true; }
function user_can($user, $capability): bool { return true === ($user->allcaps[$capability] ?? false); }
function get_current_blog_id(): int { return 42; }
function get_users($args): array {
    if (42 !== ($args['blog_id'] ?? null) || 'administrator' !== ($args['role'] ?? '') || array(99) !== ($args['exclude'] ?? null)) {
        throw new RuntimeException('Administrator query escaped the current site or did not exclude the target.');
    }
    return $GLOBALS['other_admins'] ?? array();
}

function sanitize_key($value): string { return strtolower((string) $value); }
function wp_update_user($fields) {
    ++$GLOBALS['user_updates'];
    if (99 !== ($fields['ID'] ?? null)) {
        throw new RuntimeException('Wrong user update target.');
    }
    if (array_key_exists('user_provider_result',$GLOBALS)) { return $GLOBALS['user_provider_result']; }
    $map = array(
        'user_email' => 'user_email',
        'display_name' => 'display_name',
        'first_name' => 'first_name',
        'last_name' => 'last_name',
        'description' => 'description',
        'user_url' => 'user_url',
    );
    foreach ($map as $field => $property) {
        if (array_key_exists($field, $fields)) {
            $GLOBALS['user_fixture']->$property = $fields[$field];
        }
    }
    if (! empty($GLOBALS['remove_other_admin_during_profile_hook'])) {
        $GLOBALS['other_admins'] = array();
    }
    return 99;
}
class WP_Error { public function get_error_message(): string { return 'private provider diagnostic'; } }
function is_wp_error($value): bool { return $value instanceof WP_Error; }
function wp_delete_user($id, $reassign = null): bool {
    if (99 !== $id || (null !== $reassign && ! is_int($reassign))) {
        throw new RuntimeException('Wrong user deletion or reassignment target.');
    }
    $GLOBALS['user_deletes'][] = array($id, $reassign);
    return true;
}
function wp_set_password($password, $id): void { ++$GLOBALS['user_resets']; }

$root = dirname(__DIR__);
foreach (array('Support/Json.php', 'Support/class-fingerprint.php',
    'Support/Input.php', 'Adapters/SystemAdapter.php') as $file) {
    require_once $root . '/plugin/wordpressconnector/includes/' . $file;
}
$adapter = new \Webactueel\WordPressConnector\Adapters\SystemAdapter();

$invalid = array(true, false, 99.5, -99, 0, '0', '',
    '99junk', '9.9e1', ' 99', "99\n",
    '999999999999999999999999999999', array(99), null);
foreach ($invalid as $id) {
    foreach (array('userGet', 'userUpdate', 'userDelete', 'userForcePasswordReset') as $method) {
        foreach (array(true, false) as $dryRun) {
            $lookups = $GLOBALS['user_lookups'];
            $updates = $GLOBALS['user_updates'];
            $deletes = count($GLOBALS['user_deletes']);
            $resets = $GLOBALS['user_resets'];
            try {
                if ('userGet' === $method) {
                    $adapter->userGet(array('id' => $id));
                } else {
                    $adapter->$method(array('id' => $id), array('dry_run' => $dryRun));
                }
                throw new RuntimeException('Malformed user ID accepted.');
            } catch (RuntimeException $error) {
                if ('User not found.' !== $error->getMessage()) {
                    throw $error;
                }
            }
            if ($lookups !== $GLOBALS['user_lookups']
                || $updates !== $GLOBALS['user_updates']
                || $deletes !== count($GLOBALS['user_deletes'])
                || $resets !== $GLOBALS['user_resets']) {
                throw new RuntimeException('Malformed user ID reached a WordPress API.');
            }
        }
    }
}
foreach (array(99, '99', '00099') as $id) {
    $read = $adapter->userGet(array('id' => $id));
    if (($read['user']['id'] ?? null) !== 99
        || ($read['user']['email'] ?? null) !== 'before@example.test'
        || ! preg_match('/\A[a-f0-9]{64}\z/', $read['fingerprint'] ?? '')) {
        throw new RuntimeException('Valid user read contract changed.');
    }
    $preview = $adapter->userForcePasswordReset(
        array('id' => $id), array('dry_run' => true)
    );
    if (($preview['user_id'] ?? null) !== 99
        || ($preview['rollback_supported'] ?? null) !== false
        || $GLOBALS['user_resets'] !== 0) {
        throw new RuntimeException('Password reset dry-run contract changed.');
    }
}
$preview = $adapter->userUpdate(
    array('id' => '00099', 'email' => 'after@example.test'),
    array('dry_run' => true)
);
if (($preview['before']['email'] ?? null) !== 'before@example.test'
    || ($preview['after']['email'] ?? null) !== 'after@example.test'
    || $GLOBALS['user_updates'] !== 0) {
    throw new RuntimeException('User update dry-run changed.');
}
$updated = $adapter->userUpdate(
    array('id' => '00099', 'email' => 'after@example.test'),
    array('dry_run' => false)
);
if (($updated['after']['email'] ?? null) !== 'after@example.test'
    || ($updated['_rollback']['action'] ?? null) !== 'user.update'
    || ($updated['_rollback']['payload']['email'] ?? null) !== 'before@example.test'
    || $GLOBALS['user_updates'] !== 1) {
    throw new RuntimeException('User update or rollback metadata changed.');
}
$rollback = $adapter->userUpdate($updated['_rollback']['payload'], array('dry_run' => false));
if (($rollback['after']['email'] ?? null) !== 'before@example.test'
    || $GLOBALS['user_updates'] !== 2) {
    throw new RuntimeException('User profile rollback did not restore the prior value.');
}
// Reassignment must reject malformed IDs before reaching wp_delete_user.
$badReassign = array(true, false, 77.5, -77, '-77', '',
    '77junk', '7.7e1', ' 77', "77\n",
    '999999999999999999999999999999', array(77));
foreach ($badReassign as $id) {
    foreach (array(true, false) as $dryRun) {
        $deletes = count($GLOBALS['user_deletes']);
        try {
            $adapter->userDelete(
                array('id' => 77, 'reassign' => $id), array('dry_run' => $dryRun)
            );
            throw new RuntimeException('Malformed reassign ID accepted.');
        } catch (RuntimeException $error) {
            if ('reassign must be a non-negative user ID.' !== $error->getMessage()) {
                throw $error;
            }
        }
        if ($deletes !== count($GLOBALS['user_deletes'])) {
            throw new RuntimeException('Malformed reassignment reached user deletion.');
        }
    }
}
foreach (array(77, '77', '00077', 0, '0', '0000') as $id) {
    $expected = in_array($id, array(0, '0', '0000'), true) ? 0 : 77;
    $preview = $adapter->userDelete(
        array('id' => '00077', 'reassign' => $id), array('dry_run' => true)
    );
    if (($preview['before']['id'] ?? null) !== 77
        || ($preview['reassign'] ?? null) !== $expected) {
        throw new RuntimeException('Valid reassignment preview changed.');
    }
}
foreach (array(array(), array('reassign' => null)) as $optional) {
    $preview = $adapter->userDelete(
        array_merge(array('id' => 99), $optional), array('dry_run' => true)
    );
    if (! array_key_exists('reassign', $preview) || null !== $preview['reassign']) {
        throw new RuntimeException('Optional reassignment default changed.');
    }
}
// The actual delete path uses a disposable WordPress include shim and a stub.
// No real WordPress user, email or site is accessed.
$temp = sys_get_temp_dir() . '/wpconn-user-ids-' . getmypid() . '-' . bin2hex(random_bytes(4));
$stubDir = $temp . '/wp-admin/includes';
if (! mkdir($stubDir, 0700, true)
    || false === file_put_contents($stubDir . '/user.php', "<?php\n")) {
    throw new RuntimeException('Could not create isolated user deletion test shim.');
}
define('ABSPATH', $temp . '/');
try {
    $deleted = $adapter->userDelete(
        array('id' => '00099', 'reassign' => '00077'), array('dry_run' => false)
    );
    if (($deleted['deleted'] ?? null) !== 99
        || ($deleted['rollback_supported'] ?? null) !== false
        || end($GLOBALS['user_deletes']) !== array(99, 77)) {
        throw new RuntimeException('Valid user delete or reassignment contract changed.');
    }
    $deletedDefault = $adapter->userDelete(
        array('id' => 99), array('dry_run' => false)
    );
    if (($deletedDefault['deleted'] ?? null) !== 99
        || end($GLOBALS['user_deletes']) !== array(99, null)) {
        throw new RuntimeException('Legacy null reassignment behavior changed.');
    }
} finally {
    unlink($stubDir . '/user.php');
    rmdir($stubDir);
    rmdir($temp . '/wp-admin');
    rmdir($temp);
}
foreach (array(new WP_Error(), false, 0, 100, '99') as $failure) {
    $GLOBALS['user_provider_result'] = $failure;
    $before = clone $GLOBALS['user_fixture'];
    try {
        $adapter->userUpdate(array('id'=>99,'email'=>'unsafe@example.test','role'=>'administrator'),array('dry_run'=>false));
        throw new RuntimeException('Rejected user provider result accepted.');
    } catch (RuntimeException $error) {
        if ('WordPress user profile update failed.' !== $error->getMessage()) throw $error;
    }
    if ($GLOBALS['user_fixture']->user_email !== $before->user_email || $GLOBALS['user_fixture']->roles !== $before->roles) {
        throw new RuntimeException('Rejected provider result changed user or roles.');
    }
}
unset($GLOBALS['user_provider_result']);
$GLOBALS['user_fixture']->roles = array('editor','administrator');
$originalRoles = $GLOBALS['user_fixture']->roles;
$updates = $GLOBALS['user_updates'];
$deletes = count($GLOBALS['user_deletes']);
$roleWrites = $GLOBALS['role_writes'];
$other = $GLOBALS['other_admin_fixture'];

// WordPress can return filtered IDs; only a distinct, read-back-verified current-site
// administrator with effective administrative capabilities may permit demotion.
$blockedOthers = array(
    array('ids'=>array(), 'candidate'=>$other),
    array('ids'=>array('99'), 'candidate'=>$other),
    array('ids'=>array(true), 'candidate'=>$other),
    array('ids'=>array('77junk'), 'candidate'=>$other),
    array('ids'=>array('78'), 'candidate'=>$other),
    array('ids'=>array('77'), 'candidate'=>false),
    array('ids'=>array('77'), 'candidate'=>new WP_User(78)),
    array('ids'=>array('77'), 'candidate'=>new WP_User(77)),
);
$weakAdmin = new WP_User(77);
$weakAdmin->roles = array('administrator');
$weakAdmin->allcaps = array('manage_options'=>true, 'promote_users'=>false);
$blockedOthers[] = array('ids'=>array('77'), 'candidate'=>$weakAdmin);
foreach ($blockedOthers as $case) {
    $GLOBALS['other_admins'] = $case['ids'];
    $GLOBALS['other_admin_fixture'] = $case['candidate'];
    foreach (array(true, false) as $dryRun) {
        foreach (array(
            static fn() => $adapter->userUpdate(array('id'=>99,'role'=>'editor'),array('dry_run'=>$dryRun)),
            static fn() => $adapter->userUpdate(array('id'=>99,'role'=>'administrator','remove_roles'=>array('administrator')),array('dry_run'=>$dryRun)),
            static fn() => $adapter->userUpdate(array('id'=>99,'remove_roles'=>array('administrator')),array('dry_run'=>$dryRun)),
            static fn() => $adapter->userDelete(array('id'=>99),array('dry_run'=>$dryRun)),
        ) as $remove) {
            try {
                $remove();
                throw new RuntimeException('The last administrator was not protected.');
            } catch (RuntimeException $error) {
                if ('The last site administrator must remain an administrator.' !== $error->getMessage()) throw $error;
            }
        }
        try {
            $adapter->role_update(array('role'=>'administrator','remove'=>array('manage_options')),array('dry_run'=>$dryRun));
            throw new RuntimeException('Administrator role mutation was not blocked.');
        } catch (RuntimeException $error) {
            if ('Refusing to change the WordPress administrator role through the connector.' !== $error->getMessage()) throw $error;
        }
    }
    if ($updates !== $GLOBALS['user_updates'] || $roleWrites !== $GLOBALS['role_writes']
        || $deletes !== count($GLOBALS['user_deletes']) || $originalRoles !== $GLOBALS['user_fixture']->roles) {
        throw new RuntimeException('A rejected administrator action reached a write or changed native state.');
    }
}
echo "PASS: 9 unverified alternate-admin states; 72 demotion/deletion denials and 18 administrator capability denials before provider writes\n";

// A profile-only rollback must not silently discard the last administrator role.
$originalName = $GLOBALS['user_fixture']->display_name;
$profile = $adapter->userUpdate(array('id'=>99,'display_name'=>'Temporary'),array('dry_run'=>false));
if (array('id'=>99,'display_name'=>$originalName) !== ($profile['_rollback']['payload'] ?? null)) {
    throw new RuntimeException('Profile rollback claims unrelated roles or untouched profile fields.');
}
$restored = $adapter->userUpdate($profile['_rollback']['payload'],array('dry_run'=>false));
if ($originalName !== $restored['after']['display_name'] || $originalRoles !== $restored['after']['roles']
    || $roleWrites !== $GLOBALS['role_writes']) {
    throw new RuntimeException('Profile compensation failed or changed the last administrator role.');
}
echo "PASS: multi-role last administrator profile compensation restores touched field without a role write\n";

$other->roles = array('administrator');
$other->allcaps = array('manage_options'=>true,'promote_users'=>true);
$GLOBALS['other_admin_fixture'] = $other;
$GLOBALS['other_admins'] = array('77');
$preview = $adapter->userUpdate(array('id'=>99,'role'=>'editor'),array('dry_run'=>true));
if (array('editor') !== $preview['after']['roles'] || $originalRoles !== $GLOBALS['user_fixture']->roles) {
    throw new RuntimeException('A verified separate site administrator should allow a harmless demotion preview.');
}

// A profile update hook can make previously valid role preconditions stale.
$GLOBALS['remove_other_admin_during_profile_hook'] = true;
try {
    $adapter->userUpdate(array('id'=>99,'display_name'=>'Hook fixture','role'=>'editor'),array('dry_run'=>false));
    throw new RuntimeException('Stale alternate administrator accepted after profile hook.');
} catch (RuntimeException $error) {
    if ('The last site administrator must remain an administrator.' !== $error->getMessage()) throw $error;
}
unset($GLOBALS['remove_other_admin_during_profile_hook']);
if ($originalRoles !== $GLOBALS['user_fixture']->roles || $roleWrites !== $GLOBALS['role_writes']) {
    throw new RuntimeException('The hook race reached a role write.');
}
$GLOBALS['user_fixture']->display_name = $originalName;
$GLOBALS['other_admins'] = array('77');
$demoted = $adapter->userUpdate(array('id'=>99,'role'=>'editor'),array('dry_run'=>false));
if (array('editor') !== ($demoted['after']['roles'] ?? null)
    || false !== ($demoted['rollback_supported'] ?? null)
    || array_key_exists('_rollback',$demoted) || $roleWrites + 1 !== $GLOBALS['role_writes']) {
    throw new RuntimeException('A role mutation falsely advertises exact rollback metadata.');
}
echo "PASS: alternate-admin readback and recheck after profile hook; role changes explicitly non-rollbackable\n";
echo "System user exact ID, reassignment, rollback and dry-run contract OK\n";
