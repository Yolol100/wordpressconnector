<?php
declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}

$GLOBALS['management_audit_options'] = array();
function add_option($name, $value, $deprecated = '', $autoload = 'yes'): bool {
	if ( array_key_exists( $name, $GLOBALS['management_audit_options'] ) ) {
		return false;
	}
	$GLOBALS['management_audit_options'][ $name ] = $value;
	return true;
}
function get_option($name, $default = false) {
	return $GLOBALS['management_audit_options'][ $name ] ?? $default;
}
function update_option($name, $value, $autoload = null): bool {
	if ( ! array_key_exists( $name, $GLOBALS['management_audit_options'] ) ) {
		return false;
	}
	$GLOBALS['management_audit_options'][ $name ] = $value;
	return true;
}
function wp_cache_delete($key, $group = ''): bool { return true; }
function get_current_blog_id(): int { return 42; }
function get_current_user_id(): int { return 77; }

$root = dirname( __DIR__ ) . '/plugin/wordpressconnector/includes/';
require_once $root . 'Support/Json.php';
require_once $root . 'Support/class-fingerprint.php';
require_once $root . 'Runtime/class-request.php';
require_once $root . 'Runtime/Runner.php';

use Webactueel\WordPressConnector\Runtime\Request;
use Webactueel\WordPressConnector\Runtime\Runner;

$runnerClass = new ReflectionClass( Runner::class );
$runner      = $runnerClass->newInstanceWithoutConstructor();
$begin       = $runnerClass->getMethod( 'begin_management_audit' );
$finish      = $runnerClass->getMethod( 'finish_management_audit' );
$begin->setAccessible( true );
$finish->setAccessible( true );
$request     = Request::fromArray( array(
	'version'   => 1,
	'request_id'=> 'audit-request-0001',
	'action'    => 'site.identity.update',
	'dry_run'   => false,
	'confirm'   => true,
	'payload'   => array( 'blogname' => 'private-value-must-not-be-logged' ),
) );
$key = $begin->invoke( $runner, $request, array( 'management_execution' => true ) );
$row = $GLOBALS['management_audit_options'][ $key ] ?? null;
if ( ! is_string( $key ) || ! is_array( $row ) || 42 !== $row['site'] || 77 !== $row['user'] ||
	'site.identity.update' !== $row['action'] || 'unknown' !== $row['result'] ||
	isset( $row['payload'] ) || strpos( json_encode( $row, JSON_THROW_ON_ERROR ), 'private-value-must-not-be-logged' ) !== false ) {
	throw new RuntimeException( 'Management audit did not reserve a private, payload-free start event.' );
}
$finish->invoke( $runner, $key, 'completed', array( 'ok' => true, 'private' => 'must-not-be-stored' ), 'none' );
$row = $GLOBALS['management_audit_options'][ $key ];
if ( 'completed' !== $row['result'] || 'none' !== $row['recovery'] ||
	! is_string( $row['after'] ) || 1 !== preg_match( '/^[a-f0-9]{64}$/', $row['after'] ) ||
	strpos( json_encode( $row, JSON_THROW_ON_ERROR ), 'must-not-be-stored' ) !== false ) {
	throw new RuntimeException( 'Management audit did not record a hashed completion safely.' );
}
$replayKey = $begin->invoke( $runner, $request, array( 'management_execution' => true ) );
if ( ! is_string( $replayKey ) || $key === $replayKey || ! isset( $GLOBALS['management_audit_options'][ $replayKey ] ) ) {
	throw new RuntimeException( 'An idempotent retry was not given a separate management audit event.' );
}
$ordinary = $begin->invoke( $runner, $request, array() );
if ( '' !== $ordinary ) {
	throw new RuntimeException( 'Non-management actions were unexpectedly audited as central management.' );
}
echo "Management audit reservation, payload privacy, completion hash and retry coverage passed\n";
