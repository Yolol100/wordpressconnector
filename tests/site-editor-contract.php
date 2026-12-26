<?php

declare(strict_types=1);

namespace {
    $root = dirname(__DIR__);
    require_once $root . '/plugin/wordpressconnector/includes/Support/Json.php';
    require_once $root . '/plugin/wordpressconnector/includes/Support/class-fingerprint.php';
    require_once $root . '/plugin/wordpressconnector/includes/Security/Policy.php';
    require_once $root . '/plugin/wordpressconnector/includes/Runtime/class-registry.php';
    require_once $root . '/plugin/wordpressconnector/includes/Adapters/class-siteeditoradapter.php';

    $GLOBALS['site_editor_test'] = array(
        'admin' => true, 'post' => true, 'rest_calls' => 0, 'post_calls' => 0,
        'allow_rest' => true, 'normalize_write' => false, 'normalize_once' => false, 'failure_post' => false,
        'record' => array('id' => 'testtheme//header', 'theme' => 'testtheme',
            'wp_id' => 44, 'slug' => 'header', 'title' => array('raw' => 'Header'),
            'source' => 'custom', 'modified' => '2026-10-18T10:00:00',
            'content' => array('raw' => '<!-- wp:paragraph --><p>Original</p><!-- /wp:paragraph -->')),
        'gs_post_id' => 63, 'gs_drop_once' => false, 'gs_drop_always' => false,
        'gs' => array('id' => 63,
            'settings' => array('color' => array('text' => true)),
            'styles' => array('typography' => array('fontSize' => '16px'))),
    );

    class WP_Theme_JSON_Resolver
    {
        public static function get_user_data_from_wp_global_styles($theme, $create = false): array
        {
            if ($create) throw new \RuntimeException('Inspect created a user record.');
            return empty($GLOBALS['site_editor_test']['gs_post_id']) ? array()
                : array('ID' => $GLOBALS['site_editor_test']['gs_post_id']);
        }
        public static function get_user_global_styles_post_id(): int
        {
            return (int) ($GLOBALS['site_editor_test']['gs_post_id'] ?? 0);
        }
    }

    class WP_REST_Request
    {
        private string $method;
        private string $route;
        private array $params = array();
        public function __construct(string $method, string $route)
        {
            $this->method = $method;
            $this->route = $route;
        }
        public function get_method(): string { return $this->method; }
        public function get_route(): string { return $this->route; }
        public function set_param(string $key, $value): void { $this->params[$key] = $value; }
        public function get_param(string $key) { return $this->params[$key] ?? null; }
    }

    class WP_REST_Response
    {
        private $data;
        private int $status;
        public function __construct($data, int $status = 200)
        {
            $this->data = $data;
            $this->status = $status;
        }
        public function get_data() { return $this->data; }
        public function get_status(): int { return $this->status; }
    }

    function wp_get_theme() { return (object) array('name' => 'testtheme'); }
    function get_stylesheet(): string { return 'testtheme'; }
    function wp_json_encode($value) { return json_encode($value); }
    function wp_strip_all_tags($value): string { return strip_tags((string) $value); }
    function current_user_can(string $capability, $id = null): bool
    {
        if ('edit_post' === $capability) {
            return $GLOBALS['site_editor_test']['post'] && in_array($id, array(44, 63), true);
        }
        return $GLOBALS['site_editor_test']['admin'] && 'edit_theme_options' === $capability;
    }
    function rest_do_request(WP_REST_Request $request): WP_REST_Response
    {
        ++$GLOBALS['site_editor_test']['rest_calls'];
        if (! $GLOBALS['site_editor_test']['allow_rest']) {
            return new WP_REST_Response(array('code' => 'rest_forbidden'), 403);
        }
        $path = $request->get_route();
        if ($path === '/wp/v2/global-styles/themes/testtheme') {
            return new WP_REST_Response(array('settings' => array('color' => array()),
                'styles' => array('typography' => array('fontSize' => '16px'))));
        }
        if ($path === '/wp/v2/global-styles/63') {
            if ('POST' === $request->get_method()) {
                ++$GLOBALS['site_editor_test']['post_calls'];
                if ($GLOBALS['site_editor_test']['failure_post']) {
                    return new WP_REST_Response(array('code' => 'rest_forbidden'), 403);
                }
                $styles = $request->get_param('styles');
                if ($GLOBALS['site_editor_test']['gs_drop_always'] || $GLOBALS['site_editor_test']['gs_drop_once']) {
                    unset($styles['typography']['fontSize']);
                    $GLOBALS['site_editor_test']['gs_drop_once'] = false;
                }
                $GLOBALS['site_editor_test']['gs']['settings'] = $request->get_param('settings');
                $GLOBALS['site_editor_test']['gs']['styles'] = $styles;
            }
            return new WP_REST_Response($GLOBALS['site_editor_test']['gs']);
        }
        if ($path === '/wp/v2/templates' || $path === '/wp/v2/template-parts') {
            return new WP_REST_Response(array($GLOBALS['site_editor_test']['record']));
        }
        if (preg_match('#^/wp/v2/(templates|template-parts)/testtheme//header\z#D', $path) !== 1) {
            return new WP_REST_Response(array('code' => 'rest_no_route'), 404);
        }
        if ('POST' === $request->get_method()) {
            ++$GLOBALS['site_editor_test']['post_calls'];
            if ($GLOBALS['site_editor_test']['failure_post']) {
                return new WP_REST_Response(array('code' => 'rest_forbidden'), 403);
            }
            $new = $request->get_param('content');
            $GLOBALS['site_editor_test']['record']['content']['raw'] =
                $GLOBALS['site_editor_test']['normalize_write'] || ! empty($GLOBALS['site_editor_test']['normalize_once'])
                    ? (string) $new . ' trimmed' : $new;
            $GLOBALS['site_editor_test']['normalize_once'] = false;
            $GLOBALS['site_editor_test']['record']['modified'] = '2026-10-18T11:00:00';
        }
        return new WP_REST_Response($GLOBALS['site_editor_test']['record']);
    }

    $adapter = new \Webactueel\WordPressConnector\Adapters\SiteEditorAdapter();
    $registry = new \Webactueel\WordPressConnector\Runtime\Registry();
    $adapter->register($registry);

    $assert = static function (bool $condition, string $message): void {
        if (! $condition) throw new \RuntimeException($message);
    };
    $fails = static function (callable $operation, string $message): void {
        try { $operation(); } catch (\RuntimeException $error) { return; }
        throw new \RuntimeException('Expected failure: ' . $message);
    };
    foreach (array('site_editor.template.list', 'site_editor.template.inspect',
        'site_editor.template.update', 'site_editor.template.restore',
        'site_editor.global_styles.inspect', 'site_editor.global_styles.update',
        'site_editor.global_styles.restore') as $name) {
        $desc = $registry->descriptor($name);
        $assert($desc['privileged'] && $desc['capability'] === 'edit_theme_options'
            && ! $desc['public_repository_safe'], 'Site Editor must stay private and privileged: ' . $name);
    }
    $assert($registry->descriptor('site_editor.template.update')['mutation']
        && $registry->descriptor('site_editor.template.restore')['mutation']
        && $registry->descriptor('site_editor.global_styles.update')['mutation']
        && $registry->descriptor('site_editor.global_styles.restore')['mutation'],
        'Site Editor mutations must be classified as writes.');

    $items = $adapter->listTemplates(array('kind' => 'template_part'));
    $assert($items['count'] === 1 && $items['items'][0]['customized'], 'Custom template inventory failed.');
    $GLOBALS['site_editor_test']['gs']['styles']['color']['background'] = '#A1B2C3';
    $styles = $adapter->globalStyles();
    $assert(($styles['user_styles']['color']['background'] ?? '') === '#A1B2C3'
        && ($styles['user_settings']['color']['text'] ?? null) === true,
        'Inspect omitted the independently read user-origin record.');
    $GLOBALS['site_editor_test']['gs_post_id'] = 0;
    $emptyStyles = $adapter->globalStyles();
    $assert($emptyStyles['user_styles'] === array() && $emptyStyles['user_fingerprint'] === null,
        'Inspect falsely claimed missing user styles.');
    $GLOBALS['site_editor_test']['gs_post_id'] = 63;
    unset($GLOBALS['site_editor_test']['gs']['styles']['color']);
    $assert(($styles['styles']['typography']['fontSize'] ?? '') === '16px',
        'Global styles read did not use the native Core API.');

    $payload = array('kind' => 'template_part', 'id' => 'testtheme//header');
    $before = $adapter->inspect($payload);
    $assert(strlen($before['fingerprint']) === 64
        && $before['content_sha256'] === hash('sha256', $before['content']),
        'Template inspect fingerprint failed.');
    $newContent = '<!-- wp:paragraph --><p>New</p><!-- /wp:paragraph -->';
    $request = $payload + array('content' => $newContent,
        'expected_before_fingerprint' => $before['fingerprint']);
    $calls = $GLOBALS['site_editor_test']['rest_calls'];
    $preview = $adapter->update($request, array('dry_run' => true));
    $assert($preview['would_change'] && $GLOBALS['site_editor_test']['rest_calls'] > $calls
        && $GLOBALS['site_editor_test']['record']['content']['raw'] === $before['content']
        && 'site_editor.template.restore' === ($preview['_rollback']['action'] ?? null)
        && $preview['_rollback']['payload']['content'] === $before['content']
        && hash('sha256', $before['content']) === ($preview['_rollback']['payload']['expected_restored_content_sha256'] ?? null),
        'Dry run must expose an exact Site Editor rollback snapshot without mutating content.');
    $fails(static function () use ($adapter, $request): void {
        $adapter->update($request, array('dry_run' => false));
    }, 'server opt-in missing');
    $assert($GLOBALS['site_editor_test']['record']['content']['raw'] === $before['content'],
        'No site mutation is permitted without opt-in.');

    define('WPCONNECTOR_ALLOW_SITE_EDITOR_WRITES', true);
    $fails(static function () use ($adapter, $request): void {
        $changed = $request;
        $changed['expected_before_fingerprint'] = str_repeat('a', 64);
        $adapter->update($changed, array('dry_run' => false));
    }, 'stale fingerprint');
    $GLOBALS['site_editor_test']['post'] = false;
    $fails(static function () use ($adapter, $request): void {
        $adapter->update($request, array('dry_run' => false));
    }, 'WordPress edit_post missing');
    $GLOBALS['site_editor_test']['post'] = true;

    // A rejected Core write is pre-confirmation: preserve its exact error and do not retry.
    $GLOBALS['site_editor_test']['failure_post'] = true;
    $post_calls = $GLOBALS['site_editor_test']['post_calls'];
    try {
        $adapter->update($request, array('dry_run' => false));
        throw new RuntimeException('Rejected Site Editor write was accepted.');
    } catch (RuntimeException $error) {
        $assert('Native WordPress Site Editor API denied or could not complete the request.' === $error->getMessage(),
            'Pre-confirmation Site Editor provider errors must retain their exact message.');
    }
    $assert($GLOBALS['site_editor_test']['post_calls'] === $post_calls + 1
        && $GLOBALS['site_editor_test']['record']['content']['raw'] === $before['content'],
        'Pre-confirmation Site Editor failure must not trigger a recovery write.');
    $GLOBALS['site_editor_test']['failure_post'] = false;

    foreach (array(
        array('kind' => 'template', 'id' => 'othertheme//header'),
        array('kind' => 'template_part', 'id' => 'testtheme//../wp-config'),
        array('kind' => 'template_part', 'id' => 'testtheme//header', 'unexpected' => true),
    ) as $invalid) {
        $fails(static function () use ($adapter, $invalid): void {
            $adapter->inspect($invalid);
        }, 'invalid target or extra arguments');
    }
    $fails(static function () use ($adapter, $request): void {
        $r = $request; $r['content'] = '<script>alert(1)</script>';
        $adapter->update($r, array('dry_run' => false));
    }, 'arbitrary script');
    $fails(static function () use ($adapter, $request): void {
        $r = $request; $r['content'] = str_repeat('x', 65537);
        $adapter->update($r, array('dry_run' => false));
    }, 'oversize content');

    $GLOBALS['site_editor_test']['allow_rest'] = false;
    $fails(static function () use ($adapter, $payload): void {
        $adapter->inspect($payload);
    }, 'native WordPress REST permissions');
    $GLOBALS['site_editor_test']['allow_rest'] = true;

    $GLOBALS['site_editor_test']['record']['source'] = 'theme';
    $fails(static function () use ($adapter, $request): void {
        $adapter->update($request, array('dry_run' => false));
    }, 'unmodified theme file must not be overwritten');
    $GLOBALS['site_editor_test']['record']['source'] = 'custom';

    $result = $adapter->update($request, array('dry_run' => false));
    $assert($result['updated'] === true
        && true === ($result['readback_verified'] ?? false)
        && $GLOBALS['site_editor_test']['record']['content']['raw'] === $newContent
        && $result['_rollback']['action'] === 'site_editor.template.restore'
        && hash('sha256', $newContent) === ($result['_rollback']['payload']['expected_after_content_sha256'] ?? null)
        && hash('sha256', $before['content']) === ($result['_rollback']['payload']['expected_restored_content_sha256'] ?? null),
        'Site Editor confirmed mutation failed.');
    $rollback = $result['_rollback']['payload'];
    $fails(static function () use ($adapter, $rollback): void {
        $adapter->restore($rollback, array('rollback_mode' => false));
    }, 'direct rollback');
    $restored = $adapter->restore($rollback, array('rollback_mode' => true));
    $assert($restored['readback_verified']
        && $GLOBALS['site_editor_test']['record']['content']['raw'] === $before['content'],
        'Site Editor explicit rollback did not restore exact previous bytes.');

    // A confirmed write with a one-time transformed readback must restore exact original bytes.
    $before = $adapter->inspect($payload);
    $changed = $payload + array('content' => $newContent,
        'expected_before_fingerprint' => $before['fingerprint']);
    $GLOBALS['site_editor_test']['normalize_once'] = true;
    try {
        $adapter->update($changed, array('dry_run' => false));
        throw new RuntimeException('Transformed Site Editor write was accepted.');
    } catch (RuntimeException $error) {
        $assert('Site Editor template update failed; original content was restored and independently verified.' === $error->getMessage(),
            'Confirmed Site Editor readback mismatch must report verified recovery.');
    }
    $assert($GLOBALS['site_editor_test']['record']['content']['raw'] === $before['content'],
        'Site Editor mismatch recovery did not restore the original bytes.');

    // If Core keeps transforming both the write and the recovery, report unknown.
    $before = $adapter->inspect($payload);
    $changed = $payload + array('content' => $newContent,
        'expected_before_fingerprint' => $before['fingerprint']);
    $GLOBALS['site_editor_test']['normalize_write'] = true;
    try {
        $adapter->update($changed, array('dry_run' => false));
        throw new RuntimeException('Persistently transformed Site Editor write was accepted.');
    } catch (RuntimeException $error) {
        $assert('Site Editor template update outcome is unknown; original content could not be independently verified.' === $error->getMessage(),
            'Failed Site Editor recovery must fail closed with the unknown-outcome message.');
    }
    $GLOBALS['site_editor_test']['normalize_write'] = false;
    $assert($GLOBALS['site_editor_test']['record']['content']['raw'] !== $before['content'],
        'Persistent provider transformation fixture did not retain its mismatched state.');

    // Contract 17: global styles write route with exact restore package.
    $gsOriginal = $GLOBALS['site_editor_test']['gs'];
    $gsRequest = array(
        'settings' => array('color' => array('text' => true)),
        'styles' => array('typography' => array('fontSize' => '18px')),
    );
    $gsPreview = $adapter->globalStylesUpdate($gsRequest, array('dry_run' => true));
    $assert($gsPreview['would_change'] === true
        && 'site_editor.global_styles.restore' === ($gsPreview['_rollback']['action'] ?? null)
        && $gsPreview['_rollback']['payload']['styles'] === $gsOriginal['styles']
        && $GLOBALS['site_editor_test']['gs'] === $gsOriginal,
        'Global styles dry run must expose the exact rollback package without mutating state.');
    $fails(static function () use ($adapter, $gsRequest): void {
        $bad = $gsRequest;
        $bad['styles'] = array('typography' => array('fontFamily' => '<script>alert(1)</script>'));
        $adapter->globalStylesUpdate($bad, array('dry_run' => true));
    }, 'executable markup in global styles');
    $gsResult = $adapter->globalStylesUpdate($gsRequest, array('dry_run' => false));
    $assert($gsResult['updated'] === true && true === ($gsResult['readback_verified'] ?? false)
        && ($GLOBALS['site_editor_test']['gs']['styles']['typography']['fontSize'] ?? null) === '18px',
        'Global styles confirmed mutation failed.');
    $gsRollback = $gsResult['_rollback']['payload'];
    $fails(static function () use ($adapter, $gsRollback): void {
        $adapter->globalStylesRestore($gsRollback, array('rollback_mode' => false));
    }, 'direct global styles rollback');
    $gsRestored = $adapter->globalStylesRestore($gsRollback, array('rollback_mode' => true));
    $assert($gsRestored['restored'] === true && $gsRestored['readback_verified'] === true
        && $GLOBALS['site_editor_test']['gs'] === $gsOriginal,
        'Global styles rollback did not restore the exact original package.');

    // A confirmed write whose readback loses a requested value must restore.
    $GLOBALS['site_editor_test']['gs_drop_once'] = true;
    try {
        $adapter->globalStylesUpdate($gsRequest, array('dry_run' => false));
        throw new RuntimeException('Transformed global styles write was accepted.');
    } catch (RuntimeException $error) {
        $assert('Global styles update failed; original settings and styles were restored and independently verified.' === $error->getMessage(),
            'Confirmed global styles readback mismatch must report verified recovery.');
    }
    $assert($GLOBALS['site_editor_test']['gs'] === $gsOriginal,
        'Global styles mismatch recovery did not restore the original package.');

    // If Core keeps dropping the value on the recovery write too, report unknown.
    $GLOBALS['site_editor_test']['gs_drop_always'] = true;
    try {
        $adapter->globalStylesUpdate($gsRequest, array('dry_run' => false));
        throw new RuntimeException('Persistently transformed global styles write was accepted.');
    } catch (RuntimeException $error) {
        $assert('Global styles update outcome is unknown; original settings and styles could not be independently verified.' === $error->getMessage(),
            'Failed global styles recovery must fail closed with the unknown-outcome message.');
    }
    $GLOBALS['site_editor_test']['gs_drop_always'] = false;
    $GLOBALS['site_editor_test']['gs'] = $gsOriginal;

    echo "Site Editor Core REST, permission, opt-in, dry-run, rollback contract OK\n";
}
