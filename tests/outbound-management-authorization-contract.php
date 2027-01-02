<?php
/**
 * Local standing management authorization contract. No remote execution.
 *
 * @package WordPressConnector
 */
declare(strict_types=1);

namespace Webactueel\WordPressConnector\Security {
	final class OutboundReadClient {
		public static function setup_available(): bool { return $GLOBALS['connected']; }
		public static function configured_keys(): array { return $GLOBALS['fixture_keys'] ?? array( '', '' ); }
		public static function scheduled_binding( $a, $b ): string { return $GLOBALS['binding']; }
	}
	final class OutboundLocalAuthorization {
		public static function origin(): string { return $GLOBALS['origin']; }
		public static function current( $a, $b ): string { return $GLOBALS['read']; }
	}
	final class OutboundWake {
		public static function register( callable $callback ): void { $GLOBALS['fixture_wake_callback'] = $callback; }
	}
	final class OutboundReadProtocol {
		public static function audience(): string { return 'https://central.example.org'; }
	}
}

namespace Webactueel\WordPressConnector\Runtime {
	final class Runner {
		private Registry $registry;
		public function __construct( Registry $registry ) { $this->registry = $registry; }
		public function run( Request $request ): array {
			if ( 42 !== get_current_user_id() || ! $request->dryRun() || $request->confirm() || $request->payload() !== ( $GLOBALS['fixture_payloads'][ $request->action() ] ?? array() ) ) { throw new \RuntimeException( 'Unsafe Runner invocation' ); }
			$GLOBALS['fixture_calls'][] = $request->action();
			$descriptor = $this->registry->descriptor( $request->action() );
			\Webactueel\WordPressConnector\Security\Policy::assertActionAllowed( $descriptor, true, false );
			return array( 'ok' => true, 'request_id' => $request->id(), 'action' => $request->action(), 'dry_run' => true, 'data' => $this->registry->execute( $request->action(), $request->payload(), array( 'dry_run' => true ) ) );
		}
	}
}

namespace {
	use Webactueel\WordPressConnector\Security\OutboundManagementAuthorization as Grant;
	use Webactueel\WordPressConnector\Security\Policy;
	use Webactueel\WordPressConnector\Security\OutboundManagementRead as ManagementRead;
	use Webactueel\WordPressConnector\Runtime\Runner;
	use Webactueel\WordPressConnector\Runtime\Registry;
	define( 'WPCONNECTOR_VERSION', '1.20.41' );
	$root = dirname( __DIR__ ) . '/plugin/wordpressconnector/includes/';
	require $root . 'Security/Policy.php';
	require $root . 'Runtime/class-registry.php';
	require $root . 'Security/class-outboundmanagementauthorization.php';
	require $root . 'Runtime/class-request.php';
	require $root . 'Security/class-outboundmanagementwrite.php';
	require $root . 'Security/class-outboundmanagementread.php';
	function __( $text, $domain = '' ) { return $text; }
	function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
	function sanitize_text_field( $value ) { return trim( strip_tags( $value ) ); }
	function wp_cache_delete( $key, $group ) { return true; }
	function get_option( $key, $default ) { return $GLOBALS['options'][ $key ] ?? $default; }
	function add_option( $key, $value, $deprecated, $autoload ) {
		if ( isset( $GLOBALS['options'][ $key ] ) || false !== $autoload ) { return false; }
		$GLOBALS['options'][ $key ] = $value;
		return true;
	}
	function delete_option( $key ) { unset( $GLOBALS['options'][ $key ] ); return true; }
	function get_current_user_id(): int { return $GLOBALS['owner']; }
	function get_userdata( $id ) { return 42 === $id && $GLOBALS['exists'] ? (object) array( 'ID' => 42 ) : false; }
	function user_can( $id, $cap ): bool { return 42 === $id && in_array( $cap, $GLOBALS['caps'], true ); }
	function current_user_can( $cap ): bool { return user_can( get_current_user_id(), $cap ); }
	function is_admin(): bool { return $GLOBALS['admin']; }
	function check_grant( bool $ok, string $msg ): void {
		if ( ! $ok ) { throw new RuntimeException( $msg ); }
	}
	function fixture_registry( bool $changed = false ): Registry {
		$r = new Registry();
		$handler = static function () { throw new RuntimeException( 'Authorization must never execute handlers' ); };
		$r->register( 'post.list', $handler, array( 'capability' => 'edit_posts' ) );
		$r->register( 'post.update', $handler, array( 'mutation' => true, 'capability' => 'edit_posts', 'description' => $changed ? 'changed' : 'original' ) );
		$r->register( 'filesystem.write_text', $handler, array( 'mutation' => true, 'privileged' => true ) );
		$r->register( 'system.update', $handler, array( 'mutation' => true, 'system_update' => true ) );
		$r->register( 'secret.read', $handler, array( 'sensitive' => true ) );
		return $r;
	}
	$GLOBALS['options'] = array();
	$GLOBALS['owner'] = 42;
	$GLOBALS['exists'] = true;
	$GLOBALS['admin'] = true;
	$GLOBALS['connected'] = true;
	$GLOBALS['caps'] = array( 'manage_options', 'edit_posts' );
	$GLOBALS['origin'] = 'https://fixture.example.org';
	$GLOBALS['read'] = str_repeat( 'a', 32 );
	$GLOBALS['binding'] = str_repeat( 'b', 32 );
	Policy::setPublicRepositoryContext( false );
	putenv( 'WPCONNECTOR_ALLOW_WRITES=true' );
	putenv( 'WPCONNECTOR_ALLOW_PRIVILEGED=false' );
	putenv( 'WPCONNECTOR_ALLOW_SENSITIVE' );
	putenv( 'WPCONNECTOR_ALLOW_SYSTEM_UPDATES' );
	$r = fixture_registry();
	$blocked = false;
	try { Policy::assertOptionKeyAllowed( Grant::OPTION ); } catch ( RuntimeException $e ) { $blocked = true; }
	check_grant( $blocked, 'Generic option access cannot modify owner authorization' );
	check_grant( null === Grant::authorization( $r, 'post.list' ), 'Existing read grant never implies management' );
	$initialProfile = Grant::connection_selection( $r );
	check_grant( array( 'post.list', 'post.update' ) === $initialProfile['actions'] && ! Grant::has_consent(), 'Initial connection displays a complete eligible profile without creating a grant' );
	$originalBinding = $GLOBALS['binding'];
	$GLOBALS['binding'] = '';
	check_grant( $initialProfile === Grant::connection_selection( $r ) && array() === Grant::bulk_selection( $r ), 'Profile snapshot may be shown before binding but no standing authorization can be saved' );
	$GLOBALS['binding'] = $originalBinding;
	check_grant( $initialProfile['fingerprint'] !== Grant::connection_selection( fixture_registry( true ) )['fingerprint'], 'Initial owner form detects descriptor changes before callback' );
	$GLOBALS['admin'] = false;
	check_grant( array() === Grant::connection_selection( $r ), 'No unattended consent snapshot' );
	$GLOBALS['admin'] = true;
	$catalog = Grant::catalog( $r );
	check_grant( count( $catalog ) === 5 && $catalog['post.update']['eligible'] && ! $catalog['secret.read']['eligible'] && ! $catalog['system.update']['eligible'] && ! isset( $catalog['post.update']['handler'] ), 'Actual registry projection, no handler export, separate high risk' );
	$bulk = Grant::bulk_selection( $r );
	check_grant( array( 'post.list', 'post.update' ) === $bulk['actions'] && 64 === strlen( $bulk['fingerprint'] ), 'Bulk form contains all and only currently eligible actions' );
	check_grant( ! Grant::has_consent(), 'Bulk form preparation grants nothing' );
	check_grant( $bulk['fingerprint'] !== Grant::bulk_selection( fixture_registry( true ) )['fingerprint'], 'Bulk form fingerprint rejects descriptor drift' );
	$GLOBALS['admin'] = false;
	check_grant( array() === Grant::bulk_selection( $r ), 'Cron and non-admin cannot prepare a bulk owner form' );
	$GLOBALS['admin'] = true;
	foreach ( array( array( '*' ), array( 'missing.action' ), array( 'post.list', 'post.list' ), array( 'system.update' ), array( 'secret.read' ), array( array( 'post.list' ) ) ) as $invalid ) {
		check_grant( ! Grant::approve( $r, $invalid ), 'Invalid or separate approval action denied' );
	}
	putenv( 'WPCONNECTOR_ALLOW_SENSITIVE=true' );
	putenv( 'WPCONNECTOR_ALLOW_SYSTEM_UPDATES=true' );
	check_grant( Grant::catalog( $r )['secret.read']['eligible'] && Grant::catalog( $r )['system.update']['eligible'], 'Explicit high-risk server opt-ins enable only eligibility' );
	$expanded = Grant::bulk_selection( $r );
	check_grant( array( 'post.list', 'post.update', 'secret.read', 'system.update' ) === $expanded['actions'] && $bulk['fingerprint'] !== $expanded['fingerprint'], 'Explicitly enabled high-risk actions are visible and invalidate an earlier bulk form' );
	check_grant( null === Grant::authorization( $r, 'secret.read' ) && null === Grant::authorization( $r, 'system.update' ), 'Server flags never create local action consent' );
	putenv( 'WPCONNECTOR_ALLOW_SENSITIVE' );
	putenv( 'WPCONNECTOR_ALLOW_SYSTEM_UPDATES' );
	check_grant( Grant::approve( $r, Grant::bulk_selection( $r )['actions'] ), 'Explicit bulk selection uses the same exact standing consent path' );
	$a = Grant::authorization( $r, 'post.update' );
	check_grant( is_array( $a ) && 42 === $a['owner'] && 64 === strlen( $a['epoch'] ), 'Current bounded local grant' );
	check_grant( null === Grant::authorization( $r, 'filesystem.write_text' ) && ! Grant::approve( $r, array( 'filesystem.write_text' ) ), 'No silent widening' );
	check_grant( null === Grant::authorization( fixture_registry( true ), 'post.update' ), 'Descriptor drift denied' );
	$GLOBALS['admin'] = false;
	$GLOBALS['owner'] = 0;
	check_grant( $a === Grant::authorization( $r, 'post.update' ) && ! Grant::revoke(), 'Cron can resolve stored owner but not approve or revoke' );
	$GLOBALS['admin'] = true;
	$GLOBALS['owner'] = 42;
	$GLOBALS['caps'] = array( 'manage_options' );
	check_grant( null === Grant::authorization( $r, 'post.update' ), 'Lost WordPress capability denied' );
	$GLOBALS['caps'] = array( 'manage_options', 'edit_posts' );
	$GLOBALS['exists'] = false;
	check_grant( null === Grant::authorization( $r, 'post.update' ), 'Deleted owner denied' );
	$GLOBALS['exists'] = true;
	putenv( 'WPCONNECTOR_ALLOW_WRITES=false' );
	check_grant( null === Grant::authorization( $r, 'post.update' ) && is_array( Grant::authorization( $r, 'post.list' ) ), 'Server write opt-out wins' );
	putenv( 'WPCONNECTOR_ALLOW_WRITES' );
	Policy::setPublicRepositoryContext( true );
	check_grant( null === Grant::authorization( $r, 'post.list' ), 'Public context cannot acquire private standing permission' );
	Policy::setPublicRepositoryContext( false );
	foreach ( array( 'origin' => 'https://other.example.org', 'binding' => str_repeat( 'c', 32 ), 'read' => str_repeat( 'd', 32 ), 'connected' => false ) as $key => $different ) {
		$before = $GLOBALS[ $key ];
		$GLOBALS[ $key ] = $different;
		check_grant( null === Grant::authorization( $r, 'post.update' ), 'Site/read binding change invalidates grant: ' . $key );
		$GLOBALS[ $key ] = $before;
	}
	$record = $GLOBALS['options'][ Grant::OPTION ];
	$GLOBALS['options'][ Grant::OPTION ]['expires_at'] = time() - 1;
	check_grant( null === Grant::authorization( $r, 'post.update' ), 'Expired grant denied' );
	$GLOBALS['options'][ Grant::OPTION ] = $record;
	foreach ( array( '1.20.36', '1.20.37', '1.20.38', '1.20.39', '1.20.40' ) as $compatible_version ) {
		$GLOBALS['options'][ Grant::OPTION ]['version'] = $compatible_version;
		$original_grant = $GLOBALS['options'][ Grant::OPTION ];
		check_grant( is_array( Grant::authorization( $r, 'post.list' ) ) && is_array( Grant::authorization( $r, 'post.update' ) ), 'Reviewed upgrade preserves the exact original grant' );
		check_grant( $original_grant === $GLOBALS['options'][ Grant::OPTION ], 'Compatible version does not rotate or extend stored consent' );
		check_grant( null === Grant::authorization( fixture_registry( true ), 'post.update' ), 'Descriptor drift still denied across reviewed upgrade' );
		check_grant( null === Grant::authorization( $r, 'filesystem.write_text' ), 'Compatible upgrade cannot add an action' );
		$GLOBALS['options'][ Grant::OPTION ]['expires_at'] = time() - 1;
		check_grant( null === Grant::authorization( $r, 'post.update' ), 'Compatible upgrade cannot revive expired approval' );
		$GLOBALS['options'][ Grant::OPTION ] = $record;
	}
	foreach ( array( 'old', '1.20.35', '1.20.42' ) as $unreviewed_version ) {
		$GLOBALS['options'][ Grant::OPTION ]['version'] = $unreviewed_version;
		check_grant( null === Grant::authorization( $r, 'post.update' ), 'Unreviewed plugin version denied until explicit renewal' );
	}
	check_grant( Grant::revoke() && null === Grant::authorization( $r, 'post.update' ), 'Revocation denies immediately' );
	check_grant( Grant::approve( $r, array( 'post.update' ) ) && $a['epoch'] !== Grant::authorization( $r, 'post.update' )['epoch'], 'Renewal uses distinct epoch' );
	echo "PASS: exact registry standing consent, capability/policy checks, revocation, binding and version drift; no native execution\n";
	function wp_doing_cron(): bool { return $GLOBALS['fixture_cron']; }
	function wp_set_current_user( $id ) { $GLOBALS['owner'] = $id; }
	function wp_remote_retrieve_response_code( $reply ) { return $reply['code']; }
	function wp_remote_retrieve_header( $reply, $name ) { return $reply['headers'][ $name ] ?? ''; }
	function wp_remote_retrieve_body( $reply ) { return $reply['body'] ?? ''; }
	function wp_safe_remote_post( $url, $args ) {
		$kind = basename( $url );
		$domain = 'webactueel/wordpress-outbound-management-read/v1';
		$p = json_decode( $args['body'], true );
		$pub = sodium_crypto_sign_publickey_from_secretkey( $GLOBALS['fixture_keys'][0] );
		if ( ! sodium_crypto_sign_verify_detached( sodium_base642bin( $args['headers']['X-WP-Read-Signature'], SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING ), $domain . "\n" . $kind . "\n" . $args['body'], $pub ) ) { throw new RuntimeException( 'Wrong local signature' ); }
		$GLOBALS['fixture_messages'][] = $p + array( 'kind' => $kind );
		if ( 'connect' === $kind ) {
			$receipt = $GLOBALS['fixture_grant_receipt'] ?? $p['grant'] . '.' . $p['epoch'];
			return array( 'code' => 204, 'headers' => array( 'x-wp-grant' => $receipt ) );
		}
		if ( 'poll' !== $kind ) { return array( 'code' => 'revoke' === $kind ? ( $GLOBALS['fixture_revoke_code'] ?? 204 ) : 204 ); }
		$job = array( 'aud' => $p['aud'], 'site' => $p['site'], 'grant' => $p['grant'], 'nonce' => $p['nonce'], 'epoch' => $p['epoch'], 'job' => str_repeat( 'e', 32 ), 'lease' => str_repeat( 'f', 32 ), 'exp' => time() + 25, 'action' => $GLOBALS['fixture_action'] );
		if ( 'wrong_nonce' === $GLOBALS['fixture_mode'] ) { $job['nonce'] = str_repeat( '1', 32 ); }
		if ( 'wrong_epoch' === $GLOBALS['fixture_mode'] ) { $job['epoch'] = str_repeat( '2', 64 ); }
		if ( 'revoked' === $GLOBALS['fixture_mode'] ) { unset( $GLOBALS['options'][ Grant::OPTION ] ); }
		$body = wp_json_encode( $job, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$signature = sodium_bin2base64( sodium_crypto_sign_detached( $domain . "\njob\n" . $body, $GLOBALS['fixture_server_secret'] ), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING );
		return array( 'code' => 200, 'headers' => array( 'content-type' => 'application/json', 'x-wp-read-signature' => $signature ), 'body' => $body );
	}
	check_grant( Grant::revoke(), 'Retire first fixture grant' );
	putenv( 'WPCONNECTOR_ALLOW_PRIVILEGED' );
	$site_pair = sodium_crypto_sign_keypair();
	$server_pair = sodium_crypto_sign_keypair();
	$GLOBALS['fixture_keys'] = array( sodium_crypto_sign_secretkey( $site_pair ), sodium_crypto_sign_publickey( $server_pair ) );
	$GLOBALS['fixture_server_secret'] = sodium_crypto_sign_secretkey( $server_pair );
	$GLOBALS['fixture_cron'] = true;
	$GLOBALS['fixture_calls'] = array();
	$GLOBALS['fixture_messages'] = array();
	$GLOBALS['fixture_mode'] = 'normal';
	$GLOBALS['fixture_action'] = 'connector.actions';
	$registry = new Registry();
	$registry->register( 'connector.actions', static function () use ( $registry ) { return array( 'actions' => $registry->catalog() ); } );
	$registry->register( 'plugin.list', static function () { return array( 'plugins' => array( array( 'file' => 'fixture/fixture.php', 'name' => 'Fixture plugin', 'version' => '1.0', 'active' => true, 'update_available' => null, 'available_version' => null, 'private' => 'not projected' ) ) ); } );
	$registry->register( 'post.update', static function () { throw new RuntimeException( 'Must never execute' ); }, array( 'mutation' => true ) );
	$registry->register( 'settings.restore', static function () { throw new RuntimeException( 'Must never execute generic restore' ); }, array( 'mutation' => true ) );
	$runner = new Runner( $registry );
	$GLOBALS['owner'] = 0;
	$GLOBALS['admin'] = false;
	ManagementRead::tick( $registry, $runner );
	check_grant( ! $GLOBALS['fixture_messages'], 'No grant: no management poll' );
	$GLOBALS['admin'] = true;
	$GLOBALS['owner'] = 42;
	check_grant( Grant::approve( $registry, array( 'connector.actions', 'plugin.list' ) ), 'Exact inventory approval' );
	check_grant( ! Grant::catalog( $registry )['settings.restore']['eligible'] && ! in_array( 'settings.restore', Grant::bulk_selection( $registry )['actions'], true ), 'Stored-source restore is not a standalone owner grant' );
	check_grant( ! Grant::approve( $registry, array( 'settings.restore' ) ) && null === Grant::authorization( $registry, 'settings.restore' ) && null !== Grant::authorization( $registry, 'connector.actions' ), 'Direct restore selection denied without disturbing valid grant' );
	$GLOBALS['admin'] = false;
	$GLOBALS['owner'] = 0;
	ManagementRead::tick( $registry, $runner );
	check_grant( array( 'connector.actions' ) === $GLOBALS['fixture_calls'] && 0 === get_current_user_id(), 'Signed catalog reaches existing Runner contract under owner; cron identity restored' );
	$receipt = end( $GLOBALS['fixture_messages'] );
	check_grant( 'result' === $receipt['kind'] && 4 === count( $receipt['data']['items'] ), 'Actual registry catalog projected' );
	$catalog = array_column( $receipt['data']['items'], null, 'name' );
	check_grant( false === $catalog['settings.restore']['transport_supported'] && false === $catalog['settings.restore']['approved'], 'Stored-source settings.restore stays catalogued, not generic-transport supported or approved' );
	$GLOBALS['fixture_action'] = 'plugin.list';
	ManagementRead::tick( $registry, $runner );
	$receipt = end( $GLOBALS['fixture_messages'] );
	check_grant( 'result' === $receipt['kind'] && 'fixture/fixture.php' === $receipt['data']['items'][0]['id'] && ! isset( $receipt['data']['items'][0]['private'] ), 'Native inventory projection contains no extra adapter fields' );
	// A verified wake selector reaches the same bounded Runner without native cron.
	ManagementRead::register_wake( $registry, $runner );
	$GLOBALS['fixture_cron'] = false;
	ManagementRead::tick( $registry, $runner );
	check_grant( count( $GLOBALS['fixture_calls'] ) === 2, 'Ordinary non-cron invocation remains denied' );
	( $GLOBALS['fixture_wake_callback'] )( 'refresh', null );
	check_grant( count( $GLOBALS['fixture_calls'] ) === 2 && 'announce' === end( $GLOBALS['fixture_messages'] )['kind'], 'Refresh cannot invoke Runner' );
	( $GLOBALS['fixture_wake_callback'] )( 'management', str_repeat( '1', 32 ) );
	check_grant( count( $GLOBALS['fixture_calls'] ) === 2, 'A different signed job may not reach Runner' );
	( $GLOBALS['fixture_wake_callback'] )( 'management', str_repeat( 'e', 32 ) );
	check_grant( count( $GLOBALS['fixture_calls'] ) === 3 && 'result' === end( $GLOBALS['fixture_messages'] )['kind'] && 0 === get_current_user_id(), 'Verified wake completes a signed native inventory cycle without cron' );
	array_pop( $GLOBALS['fixture_calls'] );
	$GLOBALS['fixture_cron'] = true;
	$GLOBALS['fixture_action'] = 'post.update';
	ManagementRead::tick( $registry, $runner );
	check_grant( count( $GLOBALS['fixture_calls'] ) === 2, 'Even signed mutation is refused' );
	$GLOBALS['fixture_action'] = 'connector.actions';
	foreach ( array( 'wrong_nonce', 'wrong_epoch', 'revoked' ) as $mode ) {
		$GLOBALS['fixture_mode'] = $mode;
		ManagementRead::tick( $registry, $runner );
		check_grant( count( $GLOBALS['fixture_calls'] ) === 2 && 0 === get_current_user_id(), 'Signed lease denied: ' . $mode );
	}
	// A write is a different signed envelope, not an inventory job with arbitrary payload.
	$scope = array( 'aud' => 'https://central.example.org', 'site' => $GLOBALS['origin'], 'grant' => $GLOBALS['binding'] );
	$epoch = str_repeat( 'a', 64 );
	$nonce = str_repeat( 'b', 32 );
	$allowed = array( 'site.identity.update' => array( 'epoch' => $epoch, 'owner' => 42, 'expires_at' => time() + 60 ) );
	$job = $scope + array( 'nonce' => $nonce, 'epoch' => $epoch, 'job' => str_repeat( 'c', 32 ), 'lease' => str_repeat( 'd', 32 ), 'exp' => time() + 25, 'action' => 'site.identity.update', 'payload' => array( 'fields' => array( 'blogname' => 'New fixture title' ), 'expected_fingerprint' => str_repeat( 'e', 64 ) ) );
	$verify = static function ( array $job, array $grants ) use ( $scope, $nonce ) {
		$body = wp_json_encode( $job, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$sig = sodium_bin2base64( sodium_crypto_sign_detached( "webactueel/wordpress-outbound-management-read/v1\njob\n" . $body, $GLOBALS['fixture_server_secret'] ), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING );
		return ManagementRead::verify_job( $scope, $grants, $nonce, $body, $sig, $GLOBALS['fixture_keys'][1] );
	};
	check_grant( $job === $verify( $job, $allowed ), 'Exact signed write lease accepted' );
	check_grant( null === $verify( $job, array() ), 'Write needs its own local grant' );
	$bad = $job;
	$bad['payload']['fields'] = array( 'siteurl' => 'https://other.example.org' );
	check_grant( null === $verify( $bad, $allowed ), 'Signed generic option rejected' );
	$bad = $job;
	$bad['payload']['expected_fingerprint'] = 'bad';
	check_grant( null === $verify( $bad, $allowed ), 'Signed write without exact state guard rejected' );
	$bad = $job;
	unset( $bad['payload'] );
	check_grant( null === $verify( $bad, $allowed ), 'Signed write without payload rejected' );
	$batch = $job;
	$batch['action'] = 'connector.batch';
	$batch['mode'] = 'preview';
	$batch['confirm'] = false;
	$batch['payload'] = array( 'operations' => array( array( 'action' => 'post.update', 'payload' => array( 'content' => str_repeat( 'x', 3000 ) ) ) ) );
	$batch_grants = array( 'connector.batch' => $allowed['site.identity.update'], 'post.update' => $allowed['site.identity.update'] );
	check_grant( $batch === $verify( $batch, $batch_grants ), 'Signed preview over 2 KiB with explicit false confirmation accepted' );
	foreach ( array( 'term.assign', 'menu.location_set', 'theme_mod.update', 'comment.update' ) as $action ) {
		$native = $batch;
		$native['mode'] = 'apply';
		$native['confirm'] = true;
		$native['payload']['operations'] = array( array(
			'action' => $action, 'payload' => array(), 'expected_fingerprint' => str_repeat( 'e', 64 ),
		) );
		$native_grants = array( 'connector.batch' => $batch_grants['connector.batch'], $action => $batch_grants['connector.batch'] );
		check_grant( $native === $verify( $native, $native_grants ), 'Existing action accepts only its exact synthetic signed grant' );
		check_grant( null === $verify( $native, array( 'connector.batch' => $native_grants['connector.batch'] ) ), 'No action grant: signed apply denied' );
		$native['rollback_of'] = str_repeat( 'f', 32 );
		unset( $native['payload']['operations'][0]['expected_fingerprint'] );
		check_grant( null === $verify( $native, $native_grants ), 'Internal compensation does not add a public signed undo' );
	}

	$direct = $batch;
	$direct['direct_control'] = 'core_control';
	$direct['confirm'] = true;
	$direct['payload'] = array( 'operations' => array( array( 'action' => 'core.update', 'payload' => array() ) ) );
	$direct_grants = $batch_grants + array( 'core.update' => $batch_grants['connector.batch'] );
	check_grant( $direct === $verify( $direct, $direct_grants ), 'Exact signed dedicated Core preview accepted' );
	$bad_direct = $direct;
	unset( $bad_direct['direct_control'] );
	check_grant( null === $verify( $bad_direct, $direct_grants ), 'Generic Core batch rejected' );
	$bad_direct = $direct;
	$bad_direct['confirm'] = false;
	check_grant( null === $verify( $bad_direct, $direct_grants ), 'Missing dedicated confirmation rejected' );
	$bad_direct = $direct;
	$bad_direct['mode'] = 'apply';
	check_grant( null === $verify( $bad_direct, $direct_grants ), 'Apply without exact pre-state fingerprint rejected' );
	$bad_direct['payload']['operations'][0]['expected_fingerprint'] = str_repeat( 'd', 64 );
	check_grant( $bad_direct === $verify( $bad_direct, $direct_grants ), 'Exact signed dedicated Core apply accepted' );
	$recovery_direct = $direct;
	$recovery_direct['direct_control'] = 'plugin_issue_control';
	$recovery_direct['payload']['operations'][0] = array( 'action' => 'recovery.issue', 'payload' => array( 'action' => 'plugin.update', 'type' => 'plugin', 'target' => 'fixture/fixture.php' ) );
	$recovery_direct_grants = $batch_grants + array( 'recovery.issue' => $batch_grants['connector.batch'], 'plugin.update' => $batch_grants['connector.batch'] );
	check_grant( $recovery_direct === $verify( $recovery_direct, $recovery_direct_grants ), 'Exact signed recovery issue with both grants accepted' );
	$bad_grants = $recovery_direct_grants;
	unset( $bad_grants['plugin.update'] );
	check_grant( null === $verify( $recovery_direct, $bad_grants ), 'Missing target action grant rejected' );
	$bad_grants = $recovery_direct_grants;
	$bad_grants['plugin.update']['owner'] = 99;
	check_grant( null === $verify( $recovery_direct, $bad_grants ), 'Mismatched target grant owner rejected' );
	$bad_direct = $recovery_direct;
	$bad_direct['payload']['operations'][0]['payload']['signature'] = str_repeat( 'b', 64 );
	check_grant( null === $verify( $bad_direct, $recovery_direct_grants ), 'Caller recovery signature rejected' );

	$unicode = $batch;
	$unicode['payload']['operations'][0]['payload']['content'] = str_repeat( "\xc3\xa9", 50000 );
	check_grant( $unicode === $verify( $unicode, $batch_grants ), 'UTF-8 transport size allows Unicode-heavy native payload' );

	$nested = array( 'value' => 'text' );
	for ( $i = 1; $i < 59; ++$i ) {
		$nested = array( 'child' => $nested );
	}
	$deep = $batch;
	$deep['payload']['operations'][0]['payload'] = $nested;
	check_grant( $deep === $verify( $deep, $batch_grants ), 'Signed depth-59 leaf reaches PHP with bounded envelope depth' );
	$deep['payload']['operations'][0]['payload'] = array( 'child' => $nested );
	check_grant( null === $verify( $deep, $batch_grants ), 'Signed payload above depth bound rejected' );

	$bad = $batch;
	unset( $bad['confirm'] );
	check_grant( null === $verify( $bad, $batch_grants ), 'Unsigned confirmation assumption refused' );
	$bad = $batch;
	$bad['mode'] = 'apply';
	check_grant( null === $verify( $bad, $batch_grants ), 'Apply without confirmation refused' );
	$bad['confirm'] = true;
	check_grant( $bad === $verify( $bad, $batch_grants ), 'Explicitly confirmed signed apply accepted at envelope boundary' );
	check_grant( null === $verify( $batch, array( 'connector.batch' => $batch_grants['connector.batch'] ) ), 'Batch transport permission alone cannot authorize a leaf' );
	$recovery = $batch;
	$recovery['mode'] = 'apply';
	$recovery['confirm'] = true;
	$recovery['rollback_of'] = str_repeat( 'a', 32 );
	$recovery['payload'] = array( 'operations' => array( array( 'action' => 'site.identity.update', 'payload' => array() ) ) );
	$recovery_grants = $allowed + array( 'connector.batch' => $allowed['site.identity.update'] );
	check_grant( $recovery === $verify( $recovery, $recovery_grants ), 'Exact signed recovery reference accepted' );
	check_grant( null === $verify( $recovery, $batch_grants ), 'Recovery requires original action grant' );
	$seo_recovery = $recovery;
	$seo_recovery['payload']['operations'][0]['action'] = 'yoast.snippet.update';
	$seo_grants = $recovery_grants + array( 'yoast.snippet.update' => $allowed['site.identity.update'] );
	check_grant( $seo_recovery === $verify( $seo_recovery, $seo_grants ), 'Exact signed Yoast recovery reference accepted with original action grant' );
	check_grant( null === $verify( $seo_recovery, $recovery_grants ), 'Settings grant does not authorize Yoast recovery' );
	$bad = $recovery;
	$bad['payload']['operations'][0]['payload'] = array( 'fields' => array( 'blogname' => 'arbitrary' ) );
	check_grant( null === $verify( $bad, $recovery_grants ), 'Recovery never accepts arbitrary restore payload' );
	$bad = $recovery;
	$bad['confirm'] = false;
	check_grant( null === $verify( $bad, $recovery_grants ), 'Recovery requires per-request confirmation' );

	echo "PASS: native signed management inventory, actual catalog, bounded projection, wrong lease and revoked grant denial; bounded signed write envelope\n";

	// Independent inventory extension: signed reads only, fixed queries and
	// minimal projection. Never execute a mutation or expose native content.
	final class WP_Post {
		public $post_type;
		public $post_status = 'publish';
		public $post_password = '';
		public function __construct( string $type, string $password = '' ) {
			$this->post_type = $type;
			$this->post_password = $password;
		}
	}
	function get_post( $id ) {
		return $GLOBALS['fixture_posts'][ $id ] ?? null;
	}
	function wp_is_file_mod_allowed( $context ) { return false; }
	$GLOBALS['fixture_posts'] = array(
		11 => new WP_Post( 'page' ),
		12 => new WP_Post( 'page', 'fixture-protected' ),
		13 => new WP_Post( 'product' ),
		14 => new WP_Post( 'product', 'fixture-protected' ),
		15 => new WP_Post( 'product' ),
	);
	$GLOBALS['fixture_payloads'] = array(
		'post.list' => array( 'post_type' => array( 'post', 'page' ), 'status' => 'publish', 'per_page' => 50, 'page' => 1 ),
		'woocommerce.product.list' => array( 'status' => 'publish', 'per_page' => 50, 'page' => 1 ),
	);
	$extended = array(
		'connector.discover' => array(
			'builders' => array( 'gutenberg' => true, 'elementor' => true, 'elementor_version' => '4.3.5', 'elementor_pro' => false, 'acf' => true, 'woocommerce' => true ),
			'unrelated' => 'never-export',
		),
		'filesystem.inspect' => array( 'write_gate' => true, 'read' => array( 'text_max_bytes' => 131072 ), 'private_path' => 'never-export' ),
		'post.list' => array( 'items' => array(
			array( 'id' => 11, 'type' => 'page', 'status' => 'publish', 'title' => 'Public page', 'slug' => 'public-page', 'content' => 'never-export', 'password_protected' => '[redacted]' ),
			array( 'id' => 12, 'type' => 'page', 'status' => 'publish', 'title' => 'never-export', 'slug' => 'protected-page', 'content' => 'never-export' ),
		) ),
		'acf.field_groups' => array( 'field_groups' => array(
			array( 'key' => 'group_fixture', 'title' => 'Example fields', 'fields' => array( array( 'name' => 'never-export', 'value' => 'never-export' ) ) ),
		) ),
		'woocommerce.product.list' => array( 'products' => array(
			array( 'id' => 13, 'type' => 'simple', 'status' => 'publish', 'name' => 'Public product', 'slug' => 'public-product', 'catalog_visibility' => 'visible', 'purchase_note' => 'never-export' ),
			array( 'id' => 14, 'type' => 'simple', 'status' => 'publish', 'name' => 'never-export', 'slug' => 'protected-product', 'catalog_visibility' => 'visible' ),
			array( 'id' => 15, 'type' => 'simple', 'status' => 'publish', 'name' => 'never-export', 'slug' => 'hidden-product', 'catalog_visibility' => 'hidden' ),
		) ),
	);
	$extended_registry = new Registry();
	foreach ( $extended as $action => $result ) {
		$extended_registry->register( $action, static function () use ( $result ) { return $result; } );
	}
	$extended_runner = new Runner( $extended_registry );
	$GLOBALS['admin'] = true;
	$GLOBALS['owner'] = 42;
	$GLOBALS['caps'] = array( 'manage_options', 'edit_themes' );
	$GLOBALS['fixture_mode'] = 'normal';
	check_grant( Grant::approve( $extended_registry, array_keys( $extended ) ), 'Explicit extended inventory grant' );
	$GLOBALS['admin'] = false;
	$GLOBALS['owner'] = 0;
	foreach ( array_keys( $extended ) as $action ) {
		$GLOBALS['fixture_action'] = $action;
		ManagementRead::tick( $extended_registry, $extended_runner );
		$receipt = end( $GLOBALS['fixture_messages'] );
		check_grant( 'result' === $receipt['kind'] && $action === $receipt['action'] && 0 === get_current_user_id(), 'Extended signed inventory reaches Runner: ' . $action );
		check_grant( false === strpos( wp_json_encode( $receipt['data'] ), 'never-export' ), 'Private data is not projected: ' . $action );
		$items = $receipt['data']['items'];
		if ( 'connector.discover' === $action ) {
			check_grant( 5 === count( $items ) && 'elementor' === $items[1]['name'] && '4.3.5' === $items[1]['version'], 'Builder metadata only' );
		} elseif ( 'filesystem.inspect' === $action ) {
			check_grant( 1 === count( $items ) && 131072 === $items[0]['text_max_bytes'] && true === $items[0]['edit_themes'] && false === $items[0]['edit_plugins'] && false === $items[0]['file_mod_allowed'], 'Actual permission prerequisites reported separately' );
		} elseif ( 'acf.field_groups' === $action ) {
			check_grant( 1 === count( $items ) && 1 === $items[0]['field_count'], 'No ACF field values exported' );
		} else {
			check_grant( 1 === count( $items ) && ( 'post.list' === $action ? 11 : 13 ) === $items[0]['id'], 'Password protected and hidden objects excluded' );
		}
	}
	// Same native owner form saves an explicit selection with no new transport.
	$GLOBALS['admin'] = true;
	$GLOBALS['owner'] = 42;
	$previous = $GLOBALS['options'][ Grant::OPTION ];
	$messages = count( $GLOBALS['fixture_messages'] );
	$selection = array_reverse( array_keys( $extended ) );
	check_grant( 'unchanged' === ManagementRead::save_selection( $extended_registry, $selection ), 'Unchanged selection is a no-op' );
	check_grant( $previous === $GLOBALS['options'][ Grant::OPTION ] && $messages === count( $GLOBALS['fixture_messages'] ), 'Unchanged save preserves grant and existing jobs' );
	foreach ( array( array(), array( '*' ), array( 'post.list', 'post.list' ), array( 'site.identity.update' ), array( 'post.update' ) ) as $bad ) {
		check_grant( 'unavailable' === ManagementRead::save_selection( $extended_registry, $bad ), 'Invalid selection refused before retiring grant' );
		check_grant( $previous === $GLOBALS['options'][ Grant::OPTION ] && $messages === count( $GLOBALS['fixture_messages'] ), 'Invalid selection never changes current grant' );
	}
	$selection = array( 'post.list', 'filesystem.inspect' );
	check_grant( 'approved' === ManagementRead::save_selection( $extended_registry, $selection ), 'Explicit changed selection saved in one submit' );
	$last = end( $GLOBALS['fixture_messages'] );
	check_grant( $messages + 1 === count( $GLOBALS['fixture_messages'] ) && 'revoke' === $last['kind'] && $previous['epoch'] === $last['epoch'], 'Previous epoch retired through existing signed route' );
	$next = $GLOBALS['options'][ Grant::OPTION ];
	$beforeSync = count( $GLOBALS['fixture_messages'] );
	$callsBeforeSync = $GLOBALS['fixture_calls'];
	check_grant( ManagementRead::synchronize( $extended_registry ), 'Existing explicit profile is immediately synchronized' );
	$notice = end( $GLOBALS['fixture_messages'] );
	check_grant( $beforeSync + 1 === count( $GLOBALS['fixture_messages'] ) && 'announce' === $notice['kind'] && $next['epoch'] === $notice['epoch'] && array( 'filesystem.inspect', 'post.list' ) === $notice['actions'], 'Announcement contains only exact current actions and epoch' );
	check_grant( $callsBeforeSync === $GLOBALS['fixture_calls'] && $next === $GLOBALS['options'][ Grant::OPTION ], 'Synchronization executes nothing and does not replace consent' );
	$GLOBALS['admin'] = false;
	check_grant( ! ManagementRead::synchronize( $extended_registry ), 'Manual synchronization is owner-only' );
	$GLOBALS['admin'] = true;
	check_grant( $previous['epoch'] !== $next['epoch'] && null !== Grant::authorization( $extended_registry, 'post.list' ) && null === Grant::authorization( $extended_registry, 'acf.field_groups' ), 'Only explicitly selected current actions retained' );
	check_grant( $previous['binding'] === $next['binding'] && $previous['read'] === $next['read'], 'No new connection or read authorization required' );
	$GLOBALS['fixture_revoke_code'] = 403;
	check_grant( 'local_revoked' === ManagementRead::save_selection( $extended_registry, array( 'acf.field_groups' ) ), 'No fresh grant when central retirement is unconfirmed' );
	check_grant( ! Grant::has_consent() && null === Grant::authorization( $extended_registry, 'acf.field_groups' ), 'Failed retirement cannot widen grant' );
	unset( $GLOBALS['fixture_revoke_code'] );
	// The callback helper receives only the exact nonce/session-bound profile
	// snapshot, not a remote-supplied action list. Exercise the real save path.
	require $root . 'Admin/class-outboundreadadmin.php';
	$adminClass = \Webactueel\WordPressConnector\Admin\OutboundReadAdmin::class;
	$property = new ReflectionProperty( $adminClass, 'registry' );
	$property->setAccessible( true );
	$property->setValue( null, $extended_registry );
	$finish = new ReflectionMethod( $adminClass, 'finish_management' );
	$finish->setAccessible( true );
	check_grant( 'connected' === $finish->invoke( null, '' ) && ! Grant::has_consent(), 'Legacy read-only callback never creates management permission' );
	$intent = Grant::connection_selection( $extended_registry );
	check_grant( 'management_unavailable' === $finish->invoke( null, str_repeat( '0', 64 ) ) && ! Grant::has_consent(), 'Changed or invalid profile snapshot cannot authorize' );
	$before = $GLOBALS['fixture_calls'];
	check_grant( ! Grant::has_write_actions( $extended_registry, $intent['actions'] ), 'Inventory profile has no mutation' );
	check_grant( false !== strpos( Grant::connection_description( $extended_registry, $intent ), 'geen schrijfmachtiging' ), 'Inventory owner disclosure is explicitly read-only' );
	check_grant( 'management_read_synced' === $finish->invoke( null, $intent['fingerprint'] ), 'Explicit inventory connection announces only, never requests a write receipt' );
	$notice = end( $GLOBALS['fixture_messages'] );
	check_grant( 'announce' === $notice['kind'] && false === $notice['has_write_actions'] && $intent['actions'] === $notice['actions'], 'Signed inventory announcement has exact read-only profile' );
	check_grant( Grant::revoke(), 'Retire inventory fixture before independently approving write' );
	$write_registry = new Registry();
	$never = static function () { throw new RuntimeException( 'Connection must not invoke native actions' ); };
	$write_registry->register( 'connector.batch', $never, array( 'mutation' => true ) );
	$write_registry->register( 'site.identity.update', $never, array( 'mutation' => true ) );
	$write_registry->register( 'post.list', $never );
	putenv( 'WPCONNECTOR_ALLOW_WRITES=true' );
	$property->setValue( null, $write_registry );
	$intent = Grant::connection_selection( $write_registry );
	check_grant( Grant::has_write_actions( $write_registry, $intent['actions'] ), 'Write-capable owner profile has a real mutation' );
	check_grant( false !== strpos( Grant::connection_description( $write_registry, $intent ), 'lezen en te wijzigen' ), 'Write-capable owner disclosure describes local mutation consent' );
	$GLOBALS['fixture_grant_receipt'] = 'wrong-binding';
	check_grant( 'management_pending' === $finish->invoke( null, $intent['fingerprint'] ), 'A wrong receipt cannot confirm central access' );
	unset( $GLOBALS['fixture_grant_receipt'] );
	check_grant( 'management_synced' === $finish->invoke( null, $intent['fingerprint'] ), 'Explicit write connection requires the correct binding and epoch receipt' );
	$notice = end( $GLOBALS['fixture_messages'] );
	check_grant( 'connect' === $notice['kind'] && true === $notice['has_write_actions'] && $intent['actions'] === $notice['actions'], 'Signed write connection binds the exact profile' );
	check_grant( $before === $GLOBALS['fixture_calls'] && array_keys( Grant::approved_actions( $write_registry ) ) === $intent['actions'], 'Combined connection does not run native actions or add unapproved rights' );
	check_grant( Grant::revoke(), 'Retire isolated fixture grant' );
	echo "PASS: extended signed read-only inventory for builders, filesystem, posts, ACF and WooCommerce; exact fixed queries, restricted output, protected objects excluded\n";
	echo "PASS: one-form explicit management selection, unchanged no-op, old epoch retirement, failed retirement denial\n";
}
