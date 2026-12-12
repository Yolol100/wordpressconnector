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
		public static function configured_keys(): array { return array( '', '' ); }
		public static function scheduled_binding( $a, $b ): string { return $GLOBALS['binding']; }
	}
	final class OutboundLocalAuthorization {
		public static function origin(): string { return $GLOBALS['origin']; }
		public static function current( $a, $b ): string { return $GLOBALS['read']; }
	}
}

namespace {
	use Webactueel\WordPressConnector\Security\OutboundManagementAuthorization as Grant;
	use Webactueel\WordPressConnector\Security\Policy;
	use Webactueel\WordPressConnector\Runtime\Registry;
	define( 'WPCONNECTOR_VERSION', 'fixture' );
	$root = dirname( __DIR__ ) . '/plugin/wordpressconnector/includes/';
	require $root . 'Security/Policy.php';
	require $root . 'Runtime/class-registry.php';
	require $root . 'Security/class-outboundmanagementauthorization.php';
	function wp_json_encode( $value ) { return json_encode( $value ); }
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
	$r = fixture_registry();
	$blocked = false;
	try { Policy::assertOptionKeyAllowed( Grant::OPTION ); } catch ( RuntimeException $e ) { $blocked = true; }
	check_grant( $blocked, 'Generic option access cannot modify owner authorization' );
	check_grant( null === Grant::authorization( $r, 'post.list' ), 'Existing read grant never implies management' );
	$catalog = Grant::catalog( $r );
	check_grant( count( $catalog ) === 5 && $catalog['post.update']['eligible'] && ! $catalog['secret.read']['eligible'] && ! $catalog['system.update']['eligible'] && ! isset( $catalog['post.update']['handler'] ), 'Actual registry projection, no handler export, separate high risk' );
	foreach ( array( array( '*' ), array( 'missing.action' ), array( 'post.list', 'post.list' ), array( 'system.update' ), array( 'secret.read' ), array( array( 'post.list' ) ) ) as $invalid ) {
		check_grant( ! Grant::approve( $r, $invalid ), 'Invalid or separate approval action denied' );
	}
	check_grant( Grant::approve( $r, array( 'post.list', 'post.update' ) ), 'Explicit selected names' );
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
	$GLOBALS['options'][ Grant::OPTION ]['version'] = 'old';
	check_grant( null === Grant::authorization( $r, 'post.update' ), 'Changed plugin version denied until explicit renewal' );
	check_grant( Grant::revoke() && null === Grant::authorization( $r, 'post.update' ), 'Revocation denies immediately' );
	check_grant( Grant::approve( $r, array( 'post.update' ) ) && $a['epoch'] !== Grant::authorization( $r, 'post.update' )['epoch'], 'Renewal uses distinct epoch' );
	echo "PASS: exact registry standing consent, capability/policy checks, revocation, binding and version drift; no native execution\n";
}
