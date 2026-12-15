<?php

declare(strict_types=1);

require_once __DIR__ . '/fixtures/wordpress-escape-fixture.php';

define('ABSPATH', __DIR__ . '/');
define('HOUR_IN_SECONDS', 3600);
$GLOBALS['wpconnector_transients'] = array();
$GLOBALS['wpconnector_jwks'] = array();
$GLOBALS['wpconnector_oidc_claim_fail'] = false;
$GLOBALS['wpconnector_oidc_claim_read_fail'] = false;

class WP_REST_Request
{
    private array $headers;
    public function __construct(array $headers) { $this->headers = $headers; }
    public function get_header($name) { return $this->headers[strtolower((string) $name)] ?? ''; }
}
$GLOBALS['wpconnector_base_url'] = 'https://example.com';
$GLOBALS['wpconnector_blog_id'] = 1;
$GLOBALS['wpconnector_site_options'] = array();
$GLOBALS['block_pairing_option_write'] = false;
$GLOBALS['block_pairing_option_delete'] = false;
function rest_url($path = ''): string { return $GLOBALS['wpconnector_base_url'] . '/wp-json/' . ltrim((string) $path, '/'); }
function get_option($key, $default = false) {
    if ($GLOBALS['wpconnector_oidc_claim_read_fail'] && 0 === strpos((string) $key, 'wpconnector_oidc_replay_')) return $default;
    return $GLOBALS['wpconnector_site_options'][$GLOBALS['wpconnector_blog_id']][$key] ?? $default;
}
function add_option($key, $value, $deprecated = '', $autoload = false): bool {
    if ($GLOBALS['wpconnector_oidc_claim_fail'] && 0 === strpos((string) $key, 'wpconnector_oidc_replay_')) return false;
    // Core's cached pre-read followed by upsert, not an atomic claim.
    if (get_option($key, null) !== null) return false;
    $GLOBALS['wpconnector_site_options'][$GLOBALS['wpconnector_blog_id']][(string) $key] = $value;
    return true;
}
function maybe_serialize($value) { return is_array($value) ? serialize($value) : (string)$value; }
function wp_cache_delete($key, $group = ''): bool { return true; }
final class OidcAtomicClaimDb {
    public string $options = 'wp_options';
    public bool $errors_suppressed = false;
    public function suppress_errors($value = true): bool {
        $old = $this->errors_suppressed;
        $this->errors_suppressed = (bool)$value;
        return $old;
    }
    public function insert($table, $data, $format = null) {
        if ($GLOBALS['wpconnector_oidc_claim_fail']) return false;
        if ($table !== $this->options || ($data['autoload'] ?? null) !== 'no'
            || $format !== array('%s', '%s', '%s') || !$this->errors_suppressed) {
            throw new RuntimeException('Invalid replay insert.');
        }
        $key = $data['option_name'];
        $site = $GLOBALS['wpconnector_blog_id'];
        if (array_key_exists($key, $GLOBALS['wpconnector_site_options'][$site] ?? array())) return false;
        $GLOBALS['wpconnector_site_options'][$site][$key] = unserialize($data['option_value'], array('allowed_classes'=>false));
        return 1;
    }
}
$GLOBALS['wpdb'] = new OidcAtomicClaimDb();
function update_option($key, $value, $autoload = null) {
    if ($GLOBALS['block_pairing_option_write'] && $key === 'wpconnector_github_oidc_site_pairing_v1') return false;
    $old = get_option($key, null);
    $GLOBALS['wpconnector_site_options'][$GLOBALS['wpconnector_blog_id']][$key] = $value;
    return $old !== $value;
}
function delete_option($key) {
    if ($GLOBALS['block_pairing_option_delete'] && $key === 'wpconnector_github_oidc_site_pairing_v1') return false;
    unset($GLOBALS['wpconnector_site_options'][$GLOBALS['wpconnector_blog_id']][$key]);
    return true;
}
function get_transient($key) { return $GLOBALS['wpconnector_transients'][$key] ?? false; }
function set_transient($key, $value, $ttl): bool { $GLOBALS['wpconnector_transients'][$key] = $value; return true; }
function wp_safe_remote_get($url, $args = array()) { return array('response'=>array('code'=>200),'body'=>json_encode(array('keys'=>$GLOBALS['wpconnector_jwks']))); }
function is_wp_error($value): bool { return false; }
function wp_remote_retrieve_response_code($response): int { return (int)($response['response']['code'] ?? 0); }
function wp_remote_retrieve_body($response): string { return (string)($response['body'] ?? ''); }
function get_users($args = array()): array { return array(1); }
function apply_filters($name, $value) { return $value; }
function user_can($userId, $capability): bool { return 1 === (int)$userId && 'manage_options' === $capability; }
$GLOBALS['admin_activation_context'] = true;
$GLOBALS['admin_activation_user_id'] = 1;
$GLOBALS['can_activate_plugins'] = true;
function is_admin(): bool { return $GLOBALS['admin_activation_context']; }
function get_current_user_id(): int { return $GLOBALS['admin_activation_user_id']; }
function current_user_can($capability): bool {
    if ('activate_plugins' === $capability) return $GLOBALS['can_activate_plugins'];
    return true;
}

require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Security/Policy.php';
require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Security/SitePairing.php';
require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Security/GitHubOidc.php';

use Webactueel\WordPressConnector\Security\GitHubOidc;
use Webactueel\WordPressConnector\Security\Policy;
use Webactueel\WordPressConnector\Security\SitePairing;

if (!function_exists('openssl_pkey_new')) { echo "github oidc contract skipped: OpenSSL unavailable\n"; exit(0); }
$key=openssl_pkey_new(array('private_key_bits'=>2048,'private_key_type'=>OPENSSL_KEYTYPE_RSA));
if(false===$key){fwrite(STDERR,"Could not create test RSA key.\n");exit(1);}
$details=openssl_pkey_get_details($key);
if(!is_array($details)||!isset($details['rsa']['n'],$details['rsa']['e'])){fwrite(STDERR,"Could not read test RSA details.\n");exit(1);}
$b64url=static function(string $value):string{return rtrim(strtr(base64_encode($value),'+/','-_'),'=');};
$GLOBALS['wpconnector_jwks']=array(array('kty'=>'RSA','alg'=>'RS256','use'=>'sig','kid'=>'test-key','n'=>$b64url($details['rsa']['n']),'e'=>$b64url($details['rsa']['e'])));
$token=static function(array $overrides=array())use($key,$b64url):string{
    $now=time();$header=array('alg'=>'RS256','typ'=>'JWT','kid'=>'test-key');
    $claims=array_merge(array(
        'iss'=>'https://token.actions.githubusercontent.com','aud'=>'https://example.com/wp-json/webactueel-wordpress-connector/v1','exp'=>$now+300,'iat'=>$now,'nbf'=>$now-1,'jti'=>bin2hex(random_bytes(16)),
        'repository'=>'Yolol100/wordpressconnector','repository_id'=>'1341990468','repository_owner_id'=>'22932777','repository_visibility'=>'public','ref'=>'refs/heads/main',
        'workflow_ref'=>'Yolol100/wordpressconnector/.github/workflows/wordpress-zero-config-execute.yml@refs/heads/main','event_name'=>'workflow_dispatch','runner_environment'=>'github-hosted',
    ),$overrides);
    $segments=array($b64url(json_encode($header,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)),$b64url(json_encode($claims,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)));
    $input=implode('.',$segments);if(!openssl_sign($input,$signature,$key,OPENSSL_ALGO_SHA256))throw new RuntimeException('Could not sign test JWT.');
    return $input.'.'.$b64url($signature);
};
$auth=new GitHubOidc();
$jwt=$token();
// Installing the plugin alone must never grant remote administrator access.
try { $auth->authenticate(new WP_REST_Request(array('x-webactueel-github-oidc'=>$jwt))); throw new RuntimeException('Unpaired install accepted GitHub OIDC.'); }
catch (RuntimeException $e) { if (strpos($e->getMessage(),'not approved') === false) throw $e; }
// Uploading PHP files alone is not a grant, but normal WordPress admin
// activation is the single explicit site-owner action required.
SitePairing::approveOnActivation(false);
if (SitePairing::pairedAdministratorId() !== 1) throw new RuntimeException('Admin activation did not approve trusted GitHub OIDC.');
SitePairing::disable();
$GLOBALS['admin_activation_context'] = false;
SitePairing::approveOnActivation(false);
if (SitePairing::pairedAdministratorId() !== 0) throw new RuntimeException('CLI activation silently approved site.');
$GLOBALS['admin_activation_context'] = true;
$GLOBALS['can_activate_plugins'] = false;
SitePairing::approveOnActivation(false);
if (SitePairing::pairedAdministratorId() !== 0) throw new RuntimeException('Unprivileged activation approved site.');
$GLOBALS['can_activate_plugins'] = true;
SitePairing::approveOnActivation(true);
if (SitePairing::pairedAdministratorId() !== 0) throw new RuntimeException('Network activation automatically approved every site.');
$GLOBALS['admin_activation_user_id'] = 0;
SitePairing::approveOnActivation(false);
if (SitePairing::pairedAdministratorId() !== 0) throw new RuntimeException('Missing authenticated administrator was approved.');
$GLOBALS['admin_activation_user_id'] = 1;
SitePairing::enableForAdministrator(1);
if (SitePairing::pairedAdministratorId() !== 1) throw new RuntimeException('Site approval not retained.');

// An option write failure must not falsely report administrator approval.
SitePairing::disable();
$GLOBALS['block_pairing_option_write'] = true;
$blockedWriteReported = false;
try {
    SitePairing::enableForAdministrator(1);
} catch (RuntimeException $error) {
    $blockedWriteReported = strpos($error->getMessage(), 'Could not store site-specific') !== false;
}
$GLOBALS['block_pairing_option_write'] = false;
if (!$blockedWriteReported || SitePairing::pairedAdministratorId() !== 0) {
    throw new RuntimeException('Failed pairing write incorrectly reported success.');
}
SitePairing::enableForAdministrator(1);
$GLOBALS['block_pairing_option_delete'] = true;
$blockedDeleteReported = false;
try {
    SitePairing::disable();
} catch (RuntimeException $error) {
    $blockedDeleteReported = strpos($error->getMessage(), 'Could not revoke site-specific') !== false;
}
$GLOBALS['block_pairing_option_delete'] = false;
if (!$blockedDeleteReported || SitePairing::pairedAdministratorId() !== 1) {
    throw new RuntimeException('Failed pairing deletion incorrectly reported revocation.');
}
$GLOBALS['wpconnector_blog_id'] = 2;
if (SitePairing::pairedAdministratorId() !== 0) throw new RuntimeException('Pairing crossed multisite blog boundary.');
$GLOBALS['wpconnector_blog_id'] = 1;
$GLOBALS['wpconnector_base_url'] = 'https://moved.example.com';
if (SitePairing::pairedAdministratorId() !== 0) throw new RuntimeException('Pairing survived site URL change.');
$GLOBALS['wpconnector_base_url'] = 'https://example.com';
$userId=$auth->authenticate(new WP_REST_Request(array('x-webactueel-github-oidc'=>$jwt)));
if(1!==$userId||!Policy::publicRepositoryContext()){fwrite(STDERR,"Valid GitHub OIDC token was not accepted.\n");exit(1);}
try{$auth->authenticate(new WP_REST_Request(array('x-webactueel-github-oidc'=>$jwt)));fwrite(STDERR,"Replayed token accepted.\n");exit(1);}catch(RuntimeException $e){if(false===strpos($e->getMessage(),'already used'))throw $e;}

// Database-backed one-use claims must survive cache loss and reject failed
// writes, bad readback and tokens already consumed by the legacy transient.
$readJti = static function (string $jwt): string {
    $parts = explode('.', $jwt);
    $claimSet = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
    return (string) ($claimSet['jti'] ?? '');
};
$claimed = 'wpconnector_oidc_replay_' . hash('sha256', $readJti($jwt));
if (! is_array(get_option($claimed, null))) throw new RuntimeException('Signed token was accepted without a durable replay claim.');
$GLOBALS['wpconnector_transients'] = array(); // loss of object cache cannot release an already consumed JWT.
try {
    $auth->authenticate(new WP_REST_Request(array('x-webactueel-github-oidc' => $jwt)));
    throw new RuntimeException('Replay succeeded after transient cache loss.');
} catch (RuntimeException $error) {
    if (false === strpos($error->getMessage(), 'already used')) throw $error;
}

$originalClaim = get_option($claimed, null);
$GLOBALS['wpconnector_oidc_claim_read_fail'] = true;
try {
    $auth->authenticate(new WP_REST_Request(array('x-webactueel-github-oidc' => $jwt)));
    throw new RuntimeException('A consumed JWT was reused under a stale negative option cache.');
} catch (RuntimeException $error) {
    if (strpos($error->getMessage(), 'storage unavailable') === false && strpos($error->getMessage(), 'already used') === false) throw $error;
}
$GLOBALS['wpconnector_oidc_claim_read_fail'] = false;
if (get_option($claimed, null) !== $originalClaim || $GLOBALS['wpdb']->errors_suppressed) throw new RuntimeException('Duplicate JWT changed claim or DB error policy.');
$GLOBALS['wpconnector_oidc_claim_fail'] = true;
try {
    $auth->authenticate(new WP_REST_Request(array('x-webactueel-github-oidc' => $token())));
    throw new RuntimeException('OIDC accepted a token without database storage.');
} catch (RuntimeException $error) {
    if (false === strpos($error->getMessage(), 'storage unavailable')) throw $error;
}
$GLOBALS['wpconnector_oidc_claim_fail'] = false;

$GLOBALS['wpconnector_oidc_claim_read_fail'] = true;
$unreadableClaim = $token();
try {
    $auth->authenticate(new WP_REST_Request(array('x-webactueel-github-oidc' => $unreadableClaim)));
    throw new RuntimeException('OIDC accepted unverified replay state.');
} catch (RuntimeException $error) {
    if (false === strpos($error->getMessage(), 'readback failed')) throw $error;
}
$GLOBALS['wpconnector_oidc_claim_read_fail'] = false;
try {
    $auth->authenticate(new WP_REST_Request(array('x-webactueel-github-oidc' => $unreadableClaim)));
    throw new RuntimeException('Unverified consumed token was reused.');
} catch (RuntimeException $error) {
    if (false === strpos($error->getMessage(), 'already used')) throw $error;
}

$legacyJwt = $token();
$legacyKey = 'wpconnector_oidc_jti_' . hash('sha256', $readJti($legacyJwt));
$GLOBALS['wpconnector_transients'][$legacyKey] = '1';
try {
    $auth->authenticate(new WP_REST_Request(array('x-webactueel-github-oidc' => $legacyJwt)));
    throw new RuntimeException('Legacy transient-consumed token was accepted after upgrade.');
} catch (RuntimeException $error) {
    if (false === strpos($error->getMessage(), 'already used')) throw $error;
}
unset($GLOBALS['wpconnector_transients'][$legacyKey]);

try {
    $auth->authenticate(new WP_REST_Request(array('x-webactueel-github-oidc' => $token(array('exp' => time() + 50000)))));
    throw new RuntimeException('Unbounded JWT expiry was accepted.');
} catch (RuntimeException $error) {
    if (false === strpos($error->getMessage(), 'lifetime')) throw $error;
}
try{$auth->authenticate(new WP_REST_Request(array('x-webactueel-github-oidc'=>$token(array('aud'=>'https://evil.example/wp-json/webactueel-wordpress-connector/v1')))));fwrite(STDERR,"Wrong audience accepted.\n");exit(1);}catch(RuntimeException $e){if(false===strpos($e->getMessage(),'audience'))throw $e;}

// The canonical connector repository may be private while retaining exactly
// the same repository ID and pinned trusted workflow. Private mode must be
// derived from a verified GitHub visibility claim, never a request flag.
$sameRepoPrivateJwt=$token(array('repository_visibility'=>'private'));
$sameRepoPrivateId=$auth->authenticate(new WP_REST_Request(array('x-webactueel-github-oidc'=>$sameRepoPrivateJwt)));
if(1!==$sameRepoPrivateId||Policy::publicRepositoryContext()){
    fwrite(STDERR,"Canonical private GitHub OIDC claim did not enter private policy mode.\\n");exit(1);
}
Policy::assertActionAllowed(array(
    'name'=>'user.create',
    'mutation'=>true,
    'privileged'=>true,
    'sensitive'=>true,
    'capability'=>'manage_options',
),false,true);
try {
    $auth->authenticate(new WP_REST_Request(array('x-webactueel-github-oidc'=>$token(array(
        'repository_visibility'=>'private',
        'workflow_ref'=>'Yolol100/wordpressconnector/.github/workflows/another.yml@refs/heads/main',
    )))));
    fwrite(STDERR,"Private canonical repository accepted an untrusted workflow.\\n");exit(1);
} catch (RuntimeException $e) {
    if (false===strpos($e->getMessage(),'workflow_ref')) throw $e;
}
$restoredPublicId=$auth->authenticate(new WP_REST_Request(array('x-webactueel-github-oidc'=>$token())));
if(1!==$restoredPublicId||!Policy::publicRepositoryContext()){
    fwrite(STDERR,"Public canonical repo must retain public safety mode.\\n");exit(1);
}
try {
    Policy::assertActionAllowed(array('name'=>'site.identity.inspect','sensitive'=>true),true,true);
    fwrite(STDERR,"Public canonical repository exposed sensitive actions.\\n");exit(1);
} catch (RuntimeException $e) {
    if(false===strpos($e->getMessage(),'Sensitive actions are blocked')) throw $e;
}

$privateJwt=$token(array(
    'repository'=>'Yolol100/webactueel-wordpress-control-plane',
    'repository_id'=>'1496408450',
    'repository_visibility'=>'private',
    'ref'=>'refs/heads/oidc-runtime-v1',
    'workflow_ref'=>'Yolol100/webactueel-wordpress-control-plane/.github/workflows/wordpressconnector-zero-config-execute.yml@refs/heads/oidc-runtime-v1',
    'workflow_sha'=>'be22e4a14d3ac0a03483819e43e592fb754d24a0',
));
$privateUserId=$auth->authenticate(new WP_REST_Request(array('x-webactueel-github-oidc'=>$privateJwt)));
if(1!==$privateUserId||Policy::publicRepositoryContext()){fwrite(STDERR,"Trusted private control-plane token was not accepted as private runtime.\n");exit(1);}

// The private runtime must reject the default main ref even when the workflow SHA is valid.
try {
    $auth->authenticate(new WP_REST_Request(array('x-webactueel-github-oidc'=>$token(array(
        'repository'=>'Yolol100/webactueel-wordpress-control-plane',
        'repository_id'=>'1496408450',
        'repository_visibility'=>'private',
        'ref'=>'refs/heads/main',
        'workflow_ref'=>'Yolol100/webactueel-wordpress-control-plane/.github/workflows/wordpressconnector-zero-config-execute.yml@refs/heads/oidc-runtime-v1',
        'workflow_sha'=>'be22e4a14d3ac0a03483819e43e592fb754d24a0',
    )))));
    throw new RuntimeException('Private control-plane accepted an unpinned ref.');
} catch (RuntimeException $error) {
    if (false === strpos($error->getMessage(), 'claim is not trusted: ref')) throw $error;
}

// The trusted private executor is pinned to one dedicated branch and exact commit.
try {
    $auth->authenticate(new WP_REST_Request(array('x-webactueel-github-oidc'=>$token(array(
        'repository'=>'Yolol100/webactueel-wordpress-control-plane',
        'repository_id'=>'1496408450',
        'repository_visibility'=>'private',
        'ref'=>'refs/heads/oidc-runtime-v1',
        'workflow_ref'=>'Yolol100/webactueel-wordpress-control-plane/.github/workflows/wordpressconnector-zero-config-execute.yml@refs/heads/oidc-runtime-v1',
        'workflow_sha'=>str_repeat('0', 40),
    )))));
    fwrite(STDERR,"Private control-plane accepted an unpinned workflow SHA.\n");exit(1);
} catch (RuntimeException $e) {
    if (false === strpos($e->getMessage(), 'workflow_sha')) throw $e;
}
// The former public Wordpress repository must not retain private trust.
try {
    $auth->authenticate(new WP_REST_Request(array('x-webactueel-github-oidc'=>$token(array(
        'repository'=>'Yolol100/Wordpress',
        'repository_id'=>'933904076',
        'repository_visibility'=>'private',
        'workflow_ref'=>'Yolol100/Wordpress/.github/workflows/wordpressconnector-zero-config-execute.yml@refs/heads/main',
    )))));
    fwrite(STDERR,"Retired public Wordpress repository was accepted as a private runtime.\n");exit(1);
} catch (RuntimeException $e) {
    if (false === strpos($e->getMessage(), 'repository is not trusted')) throw $e;
}

Policy::assertActionAllowed(array(
    'name'=>'user.create',
    'mutation'=>true,
    'privileged'=>true,
    'sensitive'=>true,
    'capability'=>'manage_options',
), false, true);

try{
    $auth->authenticate(new WP_REST_Request(array('x-webactueel-github-oidc'=>$token(array(
        'repository'=>'Yolol100/webactueel-wordpress-control-plane',
        'repository_id'=>'1496408450',
        'repository_visibility'=>'public',
        'ref'=>'refs/heads/oidc-runtime-v1',
        'workflow_ref'=>'Yolol100/webactueel-wordpress-control-plane/.github/workflows/wordpressconnector-zero-config-execute.yml@refs/heads/oidc-runtime-v1',
    'workflow_sha'=>'be22e4a14d3ac0a03483819e43e592fb754d24a0',
    )))));
    fwrite(STDERR,"Private control-plane accepted public visibility.\n");exit(1);
}catch(RuntimeException $e){if(false===strpos($e->getMessage(),'visibility'))throw $e;}

try{
    $auth->authenticate(new WP_REST_Request(array('x-webactueel-github-oidc'=>$token(array(
        'repository'=>'Yolol100/Other',
        'repository_id'=>'999999999',
        'repository_visibility'=>'private',
        'workflow_ref'=>'Yolol100/Other/.github/workflows/wordpressconnector-zero-config-execute.yml@refs/heads/main',
    )))));
    fwrite(STDERR,"Untrusted repository token was accepted.\n");exit(1);
}catch(RuntimeException $e){if(false===strpos($e->getMessage(),'repository'))throw $e;}


// Expired database replay claims are removed only via privileged bounded
// cleanup. Fresh and malformed records must never be removed automatically.
if (! defined('DAY_IN_SECONDS')) define('DAY_IN_SECONDS', 86400);
function maybe_unserialize($value) { return is_string($value) ? @unserialize($value) : $value; }
final class OidcCleanupContractDb {
    public string $options = 'wp_options';
    public function esc_like($value): string { return (string) $value; }
    public function prepare($query, ...$params): string { return (string) $query; }
    public function get_results($query): array {
        $rows = array();
        foreach (($GLOBALS['wpconnector_site_options'][$GLOBALS['wpconnector_blog_id']] ?? array()) as $name => $value) {
            if (0 !== strpos((string) $name, 'wpconnector_oidc_replay_')) continue;
            $rows[] = (object) array('option_name' => $name, 'option_value' => serialize($value));
        }
        return $rows;
    }
}
$GLOBALS['wpdb'] = new OidcCleanupContractDb();
$oldKey = 'wpconnector_oidc_replay_' . hash('sha256', 'long-expired');
$invalidKey = 'wpconnector_oidc_replay_' . hash('sha256', 'malformed');
$GLOBALS['wpconnector_site_options'][1][$oldKey] = array(
    'created_at' => time() - 60 * DAY_IN_SECONDS,
    'expires_at' => time() - 60 * DAY_IN_SECONDS + 300,
);
$GLOBALS['wpconnector_site_options'][1][$invalidKey] = array(
    'created_at' => 'untrusted', 'expires_at' => 0,
);
$removed = GitHubOidc::cleanupReplayClaims(30 * DAY_IN_SECONDS);
if ($removed !== 1 || null !== get_option($oldKey, null)
    || ! is_array(get_option($claimed, null))
    || ! is_array(get_option($invalidKey, null))) {
    throw new RuntimeException('OIDC cleanup removed live or malformed replay claims, or retained expired claims.');
}

SitePairing::disable();
if (SitePairing::pairedAdministratorId() !== 0) throw new RuntimeException('Revoked OIDC pairing remained active.');
try { $auth->authenticate(new WP_REST_Request(array('x-webactueel-github-oidc'=>$token()))); throw new RuntimeException('Revoked OIDC authentication succeeded.'); }
catch (RuntimeException $e) { if (strpos($e->getMessage(),'not approved') === false) throw $e; }

echo "github oidc contract OK\n";
