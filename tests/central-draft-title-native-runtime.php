<?php
/**
 * Disposable real WordPress/MariaDB native draft-title MCP fixture.
 * Run only in the isolated test container with synthetic data.
 *
 * @package WordPressConnector
 */

declare(strict_types=1);

if ( PHP_SAPI !== 'cli' || '1' !== getenv( 'WPCONNECTOR_DRAFT_FIXTURE' ) || ! is_file( '/tmp/wp/wp-load.php' ) ) {
	throw new RuntimeException( 'Disposable fixture only.' );
}
$_SERVER['HTTPS'] = 'on';
$_SERVER['HTTP_HOST'] = '1' === getenv( 'WPCONNECTOR_DRAFT_BRIDGE' ) ? 'draft-fixture.example.org' : 'draft-fixture.invalid';
$_SERVER['SERVER_PORT'] = '443';
$_SERVER['REQUEST_METHOD'] = 'POST';
$mode = $argv[1] ?? '';
if ( 'bridge' === $mode ) {
	ob_start();
}

if ( 'install' === $mode ) {
	if ( is_file( '/tmp/wp/wp-config.php' ) ) {
		throw new RuntimeException( 'Refusing an existing installation.' );
	}
	$config = <<<'CONFIG'
<?php
define('DB_NAME','fixture');
define('DB_USER','fixture');
define('DB_PASSWORD','fixture-only');
define('DB_HOST','db');
define('DB_CHARSET','utf8mb4');
define('DB_COLLATE','');
define('WP_HOME','https://draft-fixture.invalid');
define('WP_SITEURL','https://draft-fixture.invalid');
define('WP_ENVIRONMENT_TYPE','staging');
define('WPCONNECTOR_CENTRAL_STAGING_ORIGIN','https://draft-fixture.invalid');
define('WP_DEBUG',false);
define('DISABLE_WP_CRON',true);
define('AUTH_KEY','fixture-only-local-auth-key');
define('AUTH_SALT','fixture-only-local-auth-salt');
define('SECURE_AUTH_KEY','fixture-only-local-secure-key');
define('SECURE_AUTH_SALT','fixture-only-local-secure-salt');
define('LOGGED_IN_KEY','fixture-only-local-login-key');
define('LOGGED_IN_SALT','fixture-only-local-login-salt');
define('NONCE_KEY','fixture-only-local-nonce-key');
define('NONCE_SALT','fixture-only-local-nonce-salt');
$table_prefix='wp_';
if (!defined('ABSPATH')) { define('ABSPATH',__DIR__.'/'); }
require_once ABSPATH.'wp-settings.php';
CONFIG;
	file_put_contents( '/tmp/wp/wp-config.php', str_replace( 'draft-fixture.invalid', $_SERVER['HTTP_HOST'], $config ) );
	define( 'WP_INSTALLING', true );
	require '/tmp/wp/wp-load.php';
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	if ( is_blog_installed() ) {
		throw new RuntimeException( 'Refusing existing database.' );
	}
	add_filter( 'pre_wp_mail', '__return_true' );
	$install = wp_install( 'Disposable draft fixture', 'fixture-owner', 'fixture@example.invalid', false, '', 'fixture-only-password' );
	if ( empty( $install['user_id'] ) ) {
		throw new RuntimeException( 'WordPress install failed.' );
	}
	update_option( 'permalink_structure', '/%postname%/' );
	update_option( 'active_plugins', array( 'wordpressconnector/wordpressconnector.php' ) );
	echo "Fixture installed.\n";
	exit;
}

if ( ! in_array( $mode, array( 'test', 'bridge' ), true ) ) {
	throw new RuntimeException( 'Unknown fixture mode.' );
}
require '/tmp/wp/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

use Webactueel\WordPressConnector\Security\NativeOAuthServer;
use Webactueel\WordPressConnector\Security\OAuthResourceServer;
use Webactueel\WordPressConnector\Runtime\SnapshotStore;

$count = 0;
function verify_fixture( bool $condition, string $label ): void {
	global $count;
	if ( ! $condition ) {
		throw new RuntimeException( 'FAILED: ' . $label );
	}
	++$count;
	echo "PASS: $label\n";
}
verify_fixture( is_plugin_active( 'wordpressconnector/wordpressconnector.php' ) && defined( 'WPCONNECTOR_VERSION' ), 'real WordPress active Connector' );
verify_fixture( 'staging' === wp_get_environment_type() && is_ssl() && 'https://' . $_SERVER['HTTP_HOST'] === home_url(), 'isolated HTTPS staging context' );
global $wpdb;
verify_fixture( is_string( $wpdb->get_var( 'SELECT VERSION()' ) ), 'real database connection' );
$owner = get_user_by( 'login', 'fixture-owner' );
wp_set_current_user( (int) $owner->ID );
$original = 'Original fixture title';
$post_id = wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => $original, 'post_content' => 'Unrelated fixture body', 'post_excerpt' => 'Unrelated excerpt' ), true );
$other_id = wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Other fixture' ), true );
verify_fixture( is_int( $post_id ) && $post_id > 0 && is_int( $other_id ) && $other_id > 0, 'real fixture posts created' );
$grant = array( 'post_id' => $post_id, 'epoch' => str_repeat( 'f', 64 ), 'expires_at' => time() + 1800 );
define( 'WPCONNECTOR_CENTRAL_DRAFT_TITLE_GRANT', $grant );
update_option( 'wpconnector_native_oauth_enabled', array( 'site' => NativeOAuthServer::issuer(), 'approved_by' => (int) $owner->ID, 'mode' => 'central' ), false );
update_option( 'wpconnector_native_oauth_installation', str_repeat( 'a', 64 ), false );
verify_fixture( NativeOAuthServer::is_enabled() && $grant === NativeOAuthServer::central_draft_title_binding(), 'native exact staging grant configuration' );

function native_pair( string $scope, ?array $binding, int $owner_id ): array {
	$verifier = str_repeat( 'v', 43 );
	$code_record = array(
		'user_id' => $owner_id,
		'client_id' => 'webactueel-central-mcp-staging',
		'redirect_uri' => \Webactueel\WordPressConnector\Security\CentralService::staging_issuer() . '/wordpress/callback',
		'code_challenge' => rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' ),
		'resource' => OAuthResourceServer::resource(),
		'scope' => $scope,
	);
	if ( null !== $binding ) {
		$code_record['draft_binding'] = $binding;
	}
	// Test-only issuance after synthetic consent. The actual token exchange,
	// native introspection, REST routing and DB are not mocked.
	$issue = new ReflectionMethod( NativeOAuthServer::class, 'issue' );
	if ( PHP_VERSION_ID < 80100 ) {
		$issue->setAccessible( true );
	}
	$code = $issue->invoke( null, 'code', $code_record, 300 );
	verify_fixture( is_string( $code ), 'fixture authorization code' );
	$request = new WP_REST_Request( 'POST', '/webactueel-wordpress-connector/v1/oauth/token' );
	$request->set_header( 'Content-Type', 'application/x-www-form-urlencoded' );
	$request->set_body_params( array(
		'grant_type' => 'authorization_code',
		'client_id' => $code_record['client_id'],
		'redirect_uri' => $code_record['redirect_uri'],
		'resource' => $code_record['resource'],
		'code' => $code,
		'code_verifier' => $verifier,
	) );
	$response = rest_do_request( $request );
	verify_fixture( 200 === $response->get_status(), 'actual native OAuth token route: ' . $response->get_status() . ' ' . ( $response->get_data()['error'] ?? $response->get_data()['code'] ?? '' ) );
	return $response->get_data();
}

$read_pair = native_pair( 'wpconnector:read', null, (int) $owner->ID );
$draft_pair = native_pair( 'wpconnector:read wpconnector:draft-title', $grant, (int) $owner->ID );

function mcp_call( string $token, string $action, array $payload, string $request_id, bool $write ): array {
	wp_set_current_user( 0 );
	$request = new WP_REST_Request( 'POST', '/webactueel-wordpress-connector/v1/mcp' );
	$request->set_header( 'Content-Type', 'application/json' );
	$request->set_header( 'MCP-Protocol-Version', '2025-11-25' );
	$request->set_header( 'Authorization', 'Bearer ' . $token );
	$request->set_body( wp_json_encode( array(
		'jsonrpc' => '2.0',
		'id' => $request_id,
		'method' => 'tools/call',
		'params' => array(
			'name' => 'wordpress_connector_execute',
			'arguments' => array(
				'action' => $action,
				'payload' => $payload,
				'request_id' => $request_id,
				'dry_run' => ! $write,
				'confirm' => $write,
			),
		),
	) ) );
	$response = rest_do_request( $request );
	$body = $response->get_data();
	if ( 200 !== $response->get_status() || ! empty( $body['error'] ) || ! isset( $body['result'] ) ) {
		return array( 'ok' => false, 'error' => 'MCP route denied', 'http_status' => $response->get_status() );
	}
	$data = json_decode( $body['result']['content'][0]['text'] ?? '', true );
	return is_array( $data ) ? $data : array( 'ok' => false, 'error' => 'Invalid MCP result' );
}

function draft_call( string $token, string $phase, int $id, string $op, array $extra = array() ): array {
	return mcp_call( $token, 'post.draft_title.' . $phase, array_merge( array( 'id' => $id, 'operation_id' => $op ), $extra ), 'wpdt-' . $phase . '-' . hash( 'sha256', $id . ':' . $op ), 'read' !== $phase );
}
function need_ok( array $reply, string $label ): array {
	verify_fixture( true === ( $reply['ok'] ?? false ), $label . ( ! empty( $reply['error'] ) ? ' [' . (string) $reply['error'] . ']' : '' ) );
	return $reply['data'];
}
function title_from_db( int $id ): string {
	global $wpdb;
	return (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_title FROM {$wpdb->posts} WHERE ID = %d", $id ) );
}
function prepare_fixture( string $token, int $id, string $op ): array {
	$data = need_ok( draft_call( $token, 'prepare', $id, $op ), 'real native recovery preparation' );
	verify_fixture( is_string( $data['recovery_id'] ?? null ) && is_string( $data['snapshot'] ?? null ), 'exact recovery receipt' );
	$stored = ( new SnapshotStore() )->getRecord( $data['recovery_id'] );
	verify_fixture( is_array( $stored ) && $stored['rollback']['draft_title_recovery']['title'] === title_from_db( $id ), 'durable pre-write original title' );
	return array( 'snapshot' => $data['snapshot'], 'recovery_id' => $data['recovery_id'] );
}
if ( 'bridge' === $mode ) {
	if ( '1' !== getenv( 'WPCONNECTOR_DRAFT_BRIDGE' ) || 'https://draft-fixture.example.org' !== home_url() ) {
		throw new RuntimeException( 'Isolated central/native bridge only.' );
	}
	ob_end_clean();
	// This pipe contains only disposable credentials and synthetic content.
	// The Node test consumes it privately; never display or persist it.
	echo wp_json_encode( array(
		'ready' => true,
		'post_id' => $post_id,
		'token' => $draft_pair['access_token'],
		'grant_expires_at' => $grant['expires_at'] * 1000,
	) ) . "\n";
	flush();
	while ( false !== ( $line = fgets( STDIN ) ) ) {
		$packet = json_decode( $line, true, 512, JSON_THROW_ON_ERROR );
		if ( ! is_array( $packet ) || ! is_string( $packet['body'] ?? null ) || ! is_array( $packet['headers'] ?? null ) || strlen( $packet['body'] ) > 4096 ) {
			throw new RuntimeException( 'Invalid fixture packet.' );
		}
		$rpc = json_decode( $packet['body'], true, 512, JSON_THROW_ON_ERROR );
		$args = $rpc['params']['arguments'] ?? array();
		if ( 'wordpress_connector_execute' !== ( $rpc['params']['name'] ?? '' )
			|| ! in_array( $args['action'] ?? '', array( 'post.draft_title.prepare', 'post.draft_title.apply', 'post.draft_title.read' ), true )
			|| $post_id !== ( $args['payload']['id'] ?? null ) ) {
			throw new RuntimeException( 'Fixture target refused.' );
		}
		wp_set_current_user( 0 );
		$request = new WP_REST_Request( 'POST', '/webactueel-wordpress-connector/v1/mcp' );
		foreach ( array( 'content-type', 'accept', 'mcp-protocol-version', 'mcp-method', 'mcp-name', 'authorization' ) as $header ) {
			$value = $packet['headers'][ $header ] ?? null;
			if ( ! is_string( $value ) ) {
				throw new RuntimeException( 'Missing fixture header.' );
			}
			$request->set_header( $header, $value );
		}
		$request->set_body( $packet['body'] );
		$response = rest_do_request( $request );
		wp_cache_delete( $post_id, 'posts' );
		$persisted = get_post( $post_id );
		echo wp_json_encode( array(
			'status' => $response->get_status(),
			'body' => $response->get_data(),
			'persisted' => array(
				'title' => title_from_db( $post_id ),
				'status' => $persisted->post_status,
				'content' => $persisted->post_content,
				'excerpt' => $persisted->post_excerpt,
				'other_title' => title_from_db( $other_id ),
			),
		) ) . "\n";
		flush();
	}
	exit;
}

$token = $draft_pair['access_token'];
$read_token = $read_pair['access_token'];
$reply = need_ok( draft_call( $token, 'read', $post_id, 'fixture-read-001' ), 'scoped MCP read' );
verify_fixture( $original === $reply['title'], 'original title read through native MCP' );
verify_fixture( empty( draft_call( $read_token, 'prepare', $post_id, 'fixture-deny-read' )['ok'] ), 'central read token cannot prepare a write' );
verify_fixture( empty( draft_call( $token, 'read', $other_id, 'fixture-other-id' )['ok'] ), 'wrong draft ID denied' );
verify_fixture( empty( mcp_call( $token, 'post.update', array( 'id' => $post_id, 'title' => 'Not permitted' ), 'fixture-general-update', true )['ok'] ), 'scoped token cannot use generic post.update' );
verify_fixture( empty( draft_call( $token, 'prepare', $post_id, 'fixture-extra-key', array( 'status' => 'publish' ) )['ok'] ), 'unexpected native payload rejected' );
$op = 'fixture-change-001';
$prep = prepare_fixture( $token, $post_id, $op );
verify_fixture( $original === title_from_db( $post_id ), 'preparation did not modify the post' );
$new_title = "Nieuwe titel \u{03A9} ' veilig";
need_ok( draft_call( $token, 'apply', $post_id, $op, $prep + array( 'title' => $new_title ) ), 'native MCP title write' );
verify_fixture( $new_title === title_from_db( $post_id ), 'independent actual DB title readback' );
verify_fixture( $new_title === need_ok( draft_call( $token, 'read', $post_id, 'fixture-read-002' ), 'MCP independent readback' )['title'], 'exact new title returned' );
$op = 'fixture-restore-001';
$prep = prepare_fixture( $token, $post_id, $op );
need_ok( draft_call( $token, 'apply', $post_id, $op, $prep + array( 'title' => $original ) ), 'native MCP title restoration' );
verify_fixture( $original === title_from_db( $post_id ), 'original title restored in actual database' );
verify_fixture( $original === need_ok( draft_call( $token, 'read', $post_id, 'fixture-read-003' ), 'MCP restoration readback' )['title'], 'restored title verified through MCP' );
wp_cache_delete( $post_id, 'posts' );
$post = get_post( $post_id );
verify_fixture( 'draft' === $post->post_status && 'Unrelated fixture body' === $post->post_content && 'Unrelated excerpt' === $post->post_excerpt, 'draft status and unrelated content retained' );
verify_fixture( 'Other fixture' === title_from_db( $other_id ), 'unrelated draft unchanged' );

$op = 'fixture-stale-001';
$prep = prepare_fixture( $token, $post_id, $op );
wp_set_current_user( (int) $owner->ID );
wp_update_post( array( 'ID' => $post_id, 'post_excerpt' => 'Concurrent native editor change' ), true );
verify_fixture( empty( draft_call( $token, 'apply', $post_id, $op, $prep + array( 'title' => 'Must not write' ) )['ok'] ) && $original === title_from_db( $post_id ), 'changed native snapshot denied' );
$op = 'fixture-lock-001';
$prep = prepare_fixture( $token, $post_id, $op );
update_post_meta( $post_id, '_edit_lock', time() . ':' . (int) $owner->ID );
verify_fixture( empty( draft_call( $token, 'apply', $post_id, $op, $prep + array( 'title' => 'Must not write' ) )['ok'] ) && $original === title_from_db( $post_id ), 'active WordPress editor lock denied' );
delete_post_meta( $post_id, '_edit_lock' );

$op = 'fixture-hook-001';
$prep = prepare_fixture( $token, $post_id, $op );
$filter = static function ( array $data ): array {
	if ( 'Hook fixture title' === $data['post_title'] ) {
		$data['post_content'] = 'Unexpected hook change';
	}
	return $data;
};
add_filter( 'wp_insert_post_data', $filter, 99 );
verify_fixture( empty( draft_call( $token, 'apply', $post_id, $op, $prep + array( 'title' => 'Hook fixture title' ) )['ok'] ), 'unexpected native hook mutation rejected' );
remove_filter( 'wp_insert_post_data', $filter, 99 );
wp_cache_delete( $post_id, 'posts' );
verify_fixture( $original === title_from_db( $post_id ) && 'Unrelated fixture body' === get_post( $post_id )->post_content, 'database transaction restored title and content on hook mismatch' );

$op = 'fixture-db-lock-001';
$prep = prepare_fixture( $token, $post_id, $op );
$other_db = new mysqli( 'db', 'fixture', 'fixture-only', 'fixture' );
$other_db->begin_transaction();
$other_db->query( 'SELECT ID FROM wp_posts WHERE ID=' . (int) $post_id . ' FOR UPDATE' );
try {
	verify_fixture( empty( draft_call( $token, 'apply', $post_id, $op, $prep + array( 'title' => 'Must not write' ) )['ok'] ), 'independent database connection blocks concurrent write' );
} finally {
	$other_db->rollback();
	$other_db->close();
}
verify_fixture( $original === title_from_db( $post_id ), 'lock contention leaves original title unchanged' );
$revoke = new WP_REST_Request( 'POST', '/webactueel-wordpress-connector/v1/oauth/revoke' );
$revoke->set_header( 'Content-Type', 'application/x-www-form-urlencoded' );
$revoke->set_body_params( array( 'client_id' => 'webactueel-central-mcp-staging', 'token' => $draft_pair['refresh_token'] ) );
verify_fixture( 200 === rest_do_request( $revoke )->get_status() && null === NativeOAuthServer::introspect( $token ), 'actual native grant revoked' );
verify_fixture( empty( draft_call( $token, 'read', $post_id, 'fixture-revoked-001' )['ok'] ), 'revoked token cannot use MCP' );
echo 'NATIVE_DRAFT_RUNTIME_PASS ' . $count . ' PHP=' . PHP_VERSION . ' WP=' . get_bloginfo( 'version' ) . ' DB=' . $wpdb->get_var( 'SELECT VERSION()' ) . "\n";
