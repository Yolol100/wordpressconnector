<?php
declare(strict_types=1);

namespace {
    $root = dirname(__DIR__);
    require_once $root . '/tests/fixtures/theme-recovery-point-provider.php';
    $tmp = sys_get_temp_dir() . '/wpconnector-theme-lifecycle-' . bin2hex(random_bytes(6));
    if (! mkdir($tmp . '/wp-admin/includes', 0700, true)) {
        throw new \RuntimeException('Could not create theme lifecycle test fixture.');
    }
    foreach (array('file.php', 'theme.php', 'update.php', 'class-wp-upgrader.php', 'theme-install.php') as $file) {
        $body = "<?php\n";
        if ('theme.php' === $file) {
            $body .= 'function themes_api($action, $args) { if (!empty($GLOBALS["theme_fixture"]["directory_error"])) return new ThemeLifecycleError(); return (object) array("slug"=>"new-theme", "download_link"=>"https://downloads.wordpress.org/theme/new-theme.1.0.zip"); }';
        } elseif ('file.php' === $file) {
            $body .= 'function request_filesystem_credentials() { return true; }';
        }
        if (false === file_put_contents($tmp . '/wp-admin/includes/' . $file, $body)) {
            throw new \RuntimeException('Could not create WordPress include fixture.');
        }
    }
    register_shutdown_function(static function () use ($tmp): void {
        foreach (array('file.php', 'theme.php', 'update.php', 'class-wp-upgrader.php', 'theme-install.php') as $file) {
            @unlink($tmp . '/wp-admin/includes/' . $file);
        }
        @rmdir($tmp . '/wp-admin/includes');
        @rmdir($tmp . '/wp-admin');
        @rmdir($tmp);
    });
    define('ABSPATH', $tmp . '/');
    $GLOBALS['theme_fixture'] = array(
        'active' => 'active-theme',
        'parent' => 'active-parent',
        'installed' => array(
            'active-theme' => '1.0',
            'active-parent' => '1.0',
            'candidate-theme' => '2.0',
            'twentytwenty' => '1.0',
        ),
        'delete_result' => null,
        'delete_effect' => false,
        'delete_calls' => 0,
        'cache_clears' => 0,
        'switch_effect' => false,
        'switch_hook_effects' => array(),
        'update_offer' => '2.5',
        'offer_after_refresh' => null,
        'upgrade_result' => true,
        'upgrade_version' => '2.5',
        'upgrade_calls' => 0,
        'updates_checked' => true,
        'can_update' => true,
    );

    final class ThemeLifecycleError
    {
        public function get_error_message(): string { return 'qa_private_theme_provider_detail_758e'; }
    }
    final class ThemeLifecycleTheme
    {
        private string $name;
        public function __construct(string $name) { $this->name = $name; }
        public function exists(): bool { return isset($GLOBALS['theme_fixture']['installed'][$this->name]); }
        public function errors(): bool { return false; }
        public function get(string $key): string
        {
            if ('Version' === $key) {
                return (string) ($GLOBALS['theme_fixture']['installed'][$this->name] ?? '');
            }
            return 'Name' === $key ? $this->name : '';
        }
        public function get_template(): string { return $this->name; }
    }
    function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
    function sanitize_text_field($value): string { return trim((string) $value); }
    function get_stylesheet(): string { return $GLOBALS['theme_fixture']['active']; }
    function get_template(): string { return $GLOBALS['theme_fixture']['parent']; }
    function wp_get_theme(string $name): ThemeLifecycleTheme { return new ThemeLifecycleTheme($name); }
    function wp_get_themes(): array
    {
        $themes = array();
        foreach (array_keys($GLOBALS['theme_fixture']['installed']) as $name) {
            $themes[$name] = wp_get_theme($name);
        }
        return $themes;
    }
    function current_user_can(string $cap): bool { return $GLOBALS['theme_fixture']['can_update']; }
    function wp_is_file_mod_allowed(string $context): bool {
        if (isset($GLOBALS['theme_fixture']['inventory_file_mod_allowed'])) {
            if ('theme_update' !== $context) {
                throw new \RuntimeException('Theme inventory must query the native theme update policy context.');
            }
            return $GLOBALS['theme_fixture']['inventory_file_mod_allowed'];
        }
        return $GLOBALS['theme_fixture']['can_update'];
    }
    function is_wp_error($value): bool { return $value instanceof ThemeLifecycleError; }
    function wp_clean_themes_cache(): void { ++$GLOBALS['theme_fixture']['cache_clears']; }
    function delete_theme(string $name)
    {
        ++$GLOBALS['theme_fixture']['delete_calls'];
        $result = $GLOBALS['theme_fixture']['delete_result'];
        if (true === $result && $GLOBALS['theme_fixture']['delete_effect']) {
            unset($GLOBALS['theme_fixture']['installed'][$name]);
        }
        return $result;
    }
    function switch_theme(string $name): void
    {
        $GLOBALS['theme_fixture']['switch_calls'] = ($GLOBALS['theme_fixture']['switch_calls'] ?? 0) + 1;
        if ($GLOBALS['theme_fixture']['switch_effect']) {
            $GLOBALS['theme_fixture']['active'] = $name;
            // Representative persisted or externally emitted theme-switch effect.
            $GLOBALS['theme_fixture']['switch_hook_effects'][] = $name;
        }
    }
    function get_site_transient(string $key) {
        if ('update_themes' !== $key || ! $GLOBALS['theme_fixture']['updates_checked']) return false;
        return (object) array(
            'last_checked' => 1760710000,
            'response' => array(
                'candidate-theme' => array('new_version' => $GLOBALS['theme_fixture']['update_offer']),
            ),
        );
    }
    function wp_update_themes(): void {
        if (null !== $GLOBALS['theme_fixture']['offer_after_refresh']) {
            $GLOBALS['theme_fixture']['update_offer'] = $GLOBALS['theme_fixture']['offer_after_refresh'];
            $GLOBALS['theme_fixture']['offer_after_refresh'] = null;
        }
    }
    class Automatic_Upgrader_Skin {}
    class Theme_Upgrader {
        public function __construct($skin) {}
        public function install($url) {
            if (!function_exists('request_filesystem_credentials')) throw new \LogicException('REST filesystem include missing.');
            if (!empty($GLOBALS['theme_fixture']['install_effect'])) {
                $GLOBALS['theme_fixture']['installed']['new-theme'] = '1.0';
            }
            return $GLOBALS['theme_fixture']['install_result'];
        }
        public function upgrade($stylesheet) {
            if (!function_exists('request_filesystem_credentials')) throw new \LogicException('REST filesystem include missing.');
            ++$GLOBALS['theme_fixture']['upgrade_calls'];
            $result = $GLOBALS['theme_fixture']['upgrade_result'];
            if (true === $result) {
                $GLOBALS['theme_fixture']['installed'][$stylesheet] =
                    $GLOBALS['theme_fixture']['upgrade_version'];
            }
            return $result;
        }
    }

    require_once $root . '/plugin/wordpressconnector/includes/Support/Json.php';
    require_once $root . '/plugin/wordpressconnector/includes/Support/class-fingerprint.php';
    require_once $root . '/plugin/wordpressconnector/includes/Adapters/SystemAdapter.php';
    $adapter = new \Webactueel\WordPressConnector\Adapters\SystemAdapter();

    $expectFailure = static function (callable $operation, string $reason): void {
        try {
            $operation();
        } catch (\RuntimeException $error) {
            return;
        }
        throw new \RuntimeException('Expected failure: ' . $reason);
    };
    $delete = static function () use ($adapter): array {
        return $adapter->themeDelete(array('stylesheet' => 'candidate-theme'), array('dry_run' => false));
    };

    // WordPress Core can return null when it needs interactive filesystem
    // credentials, or false on failure; neither is successful deletion.
    foreach (array(null, false, new ThemeLifecycleError()) as $result) {
        $GLOBALS['theme_fixture']['delete_result'] = $result;
        $expectFailure($delete, 'WordPress delete_theme() did not succeed');
    }
    $GLOBALS['theme_fixture']['delete_result'] = true;
    $GLOBALS['theme_fixture']['delete_effect'] = false;
    $expectFailure($delete, 'WordPress reported success without removing theme');
    if (0 === $GLOBALS['theme_fixture']['cache_clears']) {
        throw new \RuntimeException('Successful delete did not invalidate theme cache.');
    }

    // Active theme and active parent must never be deletable.
    foreach (array('active-theme', 'active-parent') as $protected) {
        $priorCalls = $GLOBALS['theme_fixture']['delete_calls'];
        $expectFailure(static function () use ($adapter, $protected): void {
            $adapter->themeDelete(array('stylesheet' => $protected), array('dry_run' => false));
        }, 'protected active theme or parent');
        if ($priorCalls !== $GLOBALS['theme_fixture']['delete_calls']) {
            throw new \RuntimeException('Protected theme reached delete_theme().');
        }
    }

    $GLOBALS['theme_fixture']['delete_effect'] = true;
    $removed = $delete();
    if (($removed['deleted'] ?? null) !== 'candidate-theme'
        || ($removed['readback_verified'] ?? false) !== true
        || ($removed['rollback_supported'] ?? true) !== false) {
        throw new \RuntimeException('Verified theme removal contract failed.');
    }

    $GLOBALS['theme_fixture']['installed']['candidate-theme'] = '2.0';
    $GLOBALS['theme_fixture']['switch_effect'] = false;
    $expectFailure(static function () use ($adapter): void {
        $adapter->themeSwitch(array('stylesheet' => 'candidate-theme'), array('dry_run' => false));
    }, 'theme switch did not persist');
    $GLOBALS['theme_fixture']['switch_effect'] = true;
    $effectsBefore = $GLOBALS['theme_fixture']['switch_hook_effects'];
    $switched = $adapter->themeSwitch(array('stylesheet' => 'candidate-theme'), array('dry_run' => false));
    if (($switched['active'] ?? null) !== 'candidate-theme'
        || ($switched['readback_verified'] ?? false) !== true
        || ($switched['_rollback']['payload']['stylesheet'] ?? null) !== 'active-theme') {
        throw new \RuntimeException('Verified theme activation or rollback contract failed.');
    }
    // The inverse native switch restores the stylesheet only. A hook effect
    // may survive both switches; this must not be called full recovery.
    $switchedBack = $adapter->themeSwitch($switched['_rollback']['payload'], array('dry_run' => false));
    if (true !== ($switchedBack['readback_verified'] ?? null) || 'active-theme' !== get_stylesheet()
        || array_merge($effectsBefore, array('candidate-theme', 'active-theme')) !== $GLOBALS['theme_fixture']['switch_hook_effects']) {
        throw new \RuntimeException('Inverse stylesheet switch obscured irreversible theme hook side effects.');
    }
    $adapter->themeSwitch(array('stylesheet' => 'candidate-theme'), array('dry_run' => false));
    echo "PASS: native inverse theme switch restores stylesheet, not hook effects\n";

    $inventory = $adapter->themeList();
    $themes = array();
    foreach ($inventory['themes'] as $theme) {
        $themes[$theme['stylesheet']] = $theme;
    }
    if (($themes['candidate-theme']['available_version'] ?? null) !== '2.5'
        || ($themes['candidate-theme']['update_available'] ?? null) !== true
        || ($themes['candidate-theme']['can_update'] ?? null) !== true
        || ($themes['active-parent']['update_available'] ?? null) !== false
        || ($themes['candidate-theme']['active'] ?? null) !== true
        || ($themes['candidate-theme']['in_use'] ?? null) !== true
        || ($themes['candidate-theme']['active_parent'] ?? null) !== false
        || ($themes['active-parent']['active'] ?? null) !== false
        || ($themes['active-parent']['in_use'] ?? null) !== true
        || ($themes['active-parent']['active_parent'] ?? null) !== true
        || ($themes['active-theme']['in_use'] ?? null) !== false
        || ($inventory['update_state'] ?? null) !== 'cached_wordpress_update_snapshot') {
        throw new \RuntimeException('Native theme inventory did not expose bounded update availability.');
    }
    $GLOBALS['theme_fixture']['can_update'] = false;
    if (($adapter->themeList()['themes'][0]['can_update'] ?? true) !== false) {
        throw new \RuntimeException('Theme inventory ignored denied update permissions.');
    }
    $GLOBALS['theme_fixture']['can_update'] = true;
    $GLOBALS['theme_fixture']['inventory_file_mod_allowed'] = false;
    foreach ($adapter->themeList()['themes'] as $theme) {
        if (false !== $theme['can_update']) {
            throw new \RuntimeException('Theme inventory must honor denied native policy independently of capabilities.');
        }
    }
    $GLOBALS['theme_fixture']['inventory_file_mod_allowed'] = true;
    foreach ($adapter->themeList()['themes'] as $theme) {
        if (true !== $theme['can_update']) {
            throw new \RuntimeException('Theme inventory must report permitted updates when capability and native policy agree.');
        }
    }
    unset($GLOBALS['theme_fixture']['inventory_file_mod_allowed']);
    $GLOBALS['theme_fixture']['updates_checked'] = false;
    $switch_calls = $GLOBALS['theme_fixture']['switch_calls'];
    $already = $adapter->themeSwitch(array('stylesheet'=>'candidate-theme'), array('dry_run'=>false));
    if (false !== ($already['changed'] ?? null) || isset($already['_rollback'])
        || $switch_calls !== $GLOBALS['theme_fixture']['switch_calls']) {
        throw new \RuntimeException('Already active theme invoked provider or advertised a rollback.');
    }

    $inventory = $adapter->themeList();
    if (($inventory['update_state'] ?? null) !== 'not_checked'
        || ! array_key_exists('update_available', $inventory['themes'][0])
        || null !== $inventory['themes'][0]['update_available']) {
        throw new \RuntimeException('Unverified theme update cache was reported as an available update.');
    }
    $GLOBALS['theme_fixture']['updates_checked'] = true;
    $preview = $adapter->themeUpdate(array(
        'stylesheet' => 'candidate-theme', 'expected_target_version' => '2.5',
    ), array('dry_run' => true));
    if (($preview['available_version'] ?? null) !== '2.5'
        || ($preview['from_version'] ?? null) !== '2.0') {
        throw new \RuntimeException('Pinned theme preview did not disclose update offer.');
    }
    $expectFailure(static function () use ($adapter): void {
        $adapter->themeUpdate(array('stylesheet' => 'candidate-theme',
            'expected_target_version' => '2.6'), array('dry_run' => true));
    }, 'different theme update offer');
    $expectFailure(static function () use ($adapter): void {
        $adapter->themeUpdate(array('stylesheet' => 'candidate-theme',
            'expected_target_version' => 'dangerous/version'), array('dry_run' => true));
    }, 'invalid theme target version');
    $expectFailure(static function () use ($adapter): void {
        $adapter->themeUpdate(array('stylesheet' => 'candidate-theme',
            'extra' => 123), array('dry_run' => true));
    }, 'unknown theme update argument');

    foreach (array('2.0', '1.9') as $oldTarget) {
        try {
            $adapter->themeUpdate(array('stylesheet' => 'candidate-theme',
                'expected_target_version' => $oldTarget), array('dry_run' => true));
            throw new \RuntimeException('Pinned theme downgrade/no-op was accepted.');
        } catch (\RuntimeException $error) {
            if (strpos($error->getMessage(), 'must be newer') === false) {
                throw $error;
            }
        }
    }
    $calls = $GLOBALS['theme_fixture']['upgrade_calls'];
    $GLOBALS['theme_fixture']['offer_after_refresh'] = '2.6';
    $expectFailure(static function () use ($adapter): void {
        $adapter->themeUpdate(array('stylesheet' => 'candidate-theme',
            'expected_target_version' => '2.5'), array('dry_run' => false));
    }, 'theme offer changed before execution');
    if ($GLOBALS['theme_fixture']['upgrade_calls'] !== $calls
        || $GLOBALS['theme_fixture']['installed']['candidate-theme'] !== '2.0') {
        throw new \RuntimeException('Theme update offer drift started an unapproved upgrade.');
    }
    $GLOBALS['theme_fixture']['update_offer'] = '2.5';
    $GLOBALS['theme_fixture']['upgrade_result'] = false;
    $expectFailure(static function () use ($adapter): void {
        $adapter->themeUpdate(array('stylesheet' => 'candidate-theme',
            'expected_target_version' => '2.5'), array('dry_run' => false));
    }, 'failed native Theme_Upgrader');
    $GLOBALS['theme_fixture']['upgrade_result'] = true;
    $GLOBALS['theme_fixture']['upgrade_version'] = '2.0';
    $expectFailure(static function () use ($adapter): void {
        $adapter->themeUpdate(array('stylesheet' => 'candidate-theme',
            'expected_target_version' => '2.5'), array('dry_run' => false));
    }, 'theme updater no version change');
    $GLOBALS['theme_fixture']['upgrade_version'] = '2.6';
    $expectFailure(static function () use ($adapter): void {
        $adapter->themeUpdate(array('stylesheet' => 'candidate-theme',
            'expected_target_version' => '2.5'), array('dry_run' => false));
    }, 'theme installed unexpected target');
    $GLOBALS['theme_fixture']['installed']['candidate-theme'] = '2.0';
    $GLOBALS['theme_fixture']['upgrade_version'] = '2.5';
    $updated = $adapter->themeUpdate(array(
        'stylesheet' => 'candidate-theme', 'expected_target_version' => '2.5',
    ), array('dry_run' => false));
    if (($updated['version'] ?? '') !== '2.5' || empty($updated['readback_verified'])
        || ($updated['rollback_supported'] ?? false) !== true) {
        throw new \RuntimeException('Pinned native theme update did not verify the exact version.');
    }

    $assertProviderError = static function(callable $operation, string $expected): void {
        try { $operation(); }
        catch (RuntimeException $error) {
            if ($expected === $error->getMessage()) return;
            throw new LogicException('Incorrect theme provider failure diagnostic: ' . $expected);
        }
        throw new LogicException('Theme provider failure incorrectly reported as success.');
    };
    $GLOBALS['theme_fixture']['active'] = 'active-theme';
    $GLOBALS['theme_fixture']['delete_result'] = new ThemeLifecycleError();
    $assertProviderError($delete, 'Theme deletion was not confirmed; filesystem credentials or permissions may be required.');
    foreach (array(new ThemeLifecycleError(), null, 0, 'true', array()) as $badResult) {
        $GLOBALS['theme_fixture']['upgrade_result'] = $badResult;
        $assertProviderError(static function() use($adapter): void {
            $adapter->themeUpdate(array('stylesheet'=>'candidate-theme'), array('dry_run'=>false));
        }, 'Theme update failed or no update is available.');
        if ('2.5' !== $GLOBALS['theme_fixture']['installed']['candidate-theme']) throw new LogicException('Failed theme upgrade changed state.');
    }
    $install = static function() use($adapter): array {
        return $adapter->themeInstall(array('slug'=>'new-theme'), array('dry_run'=>false));
    };
    $GLOBALS['theme_fixture']['directory_error'] = true;
    $assertProviderError($install, 'Official WordPress.org theme package not found.');
    $GLOBALS['theme_fixture']['directory_error'] = false;
    $GLOBALS['theme_fixture']['install_effect'] = false;
    $GLOBALS['theme_fixture']['install_result'] = new ThemeLifecycleError();
    $assertProviderError($install, 'WordPress theme installation failed; check filesystem permissions.');
    $GLOBALS['theme_fixture']['install_result'] = true;
    $assertProviderError($install, 'Theme installer returned success, but the requested WordPress.org slug was not found afterward.');
    $GLOBALS['theme_fixture']['install_effect'] = true;
    $installed = $install();
    if ('new-theme' !== $installed['installed'] || true !== ($installed['readback_verified'] ?? null)
        || false !== $installed['rollback_supported'] || !wp_get_theme('new-theme')->exists()) {
        throw new LogicException('Verified theme install changed contract.');
    }

    echo "theme lifecycle readback and provider result contract OK\n";
}
