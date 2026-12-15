<?php
/**
 * Native bounded management mutation on the existing signed outbound lease.
 *
 * @package WordPressConnector
 */

declare( strict_types=1 );

namespace Webactueel\WordPressConnector\Security;

use RuntimeException;
use Throwable;
use Webactueel\WordPressConnector\Runtime\ProcessedStore;
use Webactueel\WordPressConnector\Runtime\Registry;
use Webactueel\WordPressConnector\Runtime\Request;
use Webactueel\WordPressConnector\Runtime\Runner;
use Webactueel\WordPressConnector\Runtime\SnapshotStore;
use Webactueel\WordPressConnector\Support\Fingerprint;

/** Exact site title/tagline update; no generic option or arbitrary action port. */
final class OutboundManagementWrite {
	public const ACTION = 'site.identity.update';

	/** Exact write-to-restore bindings supported by the signed central queue. */
	public const MANAGEMENT_RESTORE_ACTIONS = array(
		'site.identity.update' => 'site.identity.restore',
		'yoast.snippet.update' => 'yoast.snippet.restore',
	);

	/**
	 * Check a fingerprint without accepting an alternate format.
	 *
	 * @param mixed $value Input.
	 * @return bool
	 */
	private static function fingerprint( $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/^[a-f0-9]{64}\z/', $value );
	}

	/**
	 * Validate the exact signed native write payload.
	 *
	 * @param mixed $payload Input.
	 * @return bool
	 */
	public static function valid_payload( $payload ): bool {
		if ( ! is_array( $payload ) || 2 !== count( $payload ) ||
			! self::fingerprint( $payload['expected_fingerprint'] ?? null ) ||
			! is_array( $payload['fields'] ?? null ) || ! $payload['fields'] ||
			count( $payload['fields'] ) > 2 ) {
			return false;
		}
		foreach ( $payload['fields'] as $name => $value ) {
			$max = 'blogname' === $name ? 100 : ( 'blogdescription' === $name ? 240 : 0 );
			if ( 0 === $max || ! is_string( $value ) || '' === $value || trim( $value ) !== $value ||
				strlen( $value ) > $max || 0 !== preg_match( '/[\x00-\x1f\x7f<>\x{202a}-\x{202e}\x{2066}-\x{2069}]/u', $value ) ||
				sanitize_text_field( $value ) !== $value ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Run only an already constructed native request and verify its envelope.
	 *
	 * @param Runner $runner Existing Runner.
	 * @param array  $request Exact native request.
	 * @return array Native result data.
	 * @throws RuntimeException When the outcome is not verified.
	 */
	private static function run( Runner $runner, array $request ): array {
		$result = $runner->run( Request::fromArray( $request ) );
		if ( true !== ( $result['ok'] ?? false ) || ( $result['request_id'] ?? null ) !== $request['request_id'] ||
			( $result['action'] ?? null ) !== $request['action'] ||
			( $result['dry_run'] ?? null ) !== $request['dry_run'] ||
			! is_array( $result['data'] ?? null ) || ! empty( $result['data']['idempotent_replay'] ) ) {
			throw new RuntimeException( 'Native management result unavailable.' );
		}
		return $result['data'];
	}

	/**
	 * Validate the existing adapter's complete bounded identity snapshot.
	 *
	 * @param mixed $fields Native snapshot.
	 * @return bool
	 */
	private static function snapshot_valid( $fields ): bool {
		if ( ! is_array( $fields ) || 4 !== count( $fields ) ||
			array_diff( array( 'blogname', 'blogdescription', 'timezone_string', 'WPLANG' ), array_keys( $fields ) ) ) {
			return false;
		}
		foreach ( $fields as $value ) {
			if ( ! is_string( $value ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Execute one already authenticated write lease under the consented owner.
	 * The shared transport verifies the signature, site, binding and epoch.
	 * The central ledger never renews a write lease. The native Runner
	 * retains its mutation lock, policy, durable reservation and stale-state
	 * enforcement. An interrupted write is not automatically repeated.
	 *
	 * @param Registry $registry Current native registry.
	 * @param Runner   $runner Existing native Runner.
	 * @param array    $job Verified signed job.
	 * @param array    $grant Current independent local approval.
	 * @return array Minimal terminal receipt.
	 */
	public static function execute( Registry $registry, Runner $runner, array $job, array $grant ): array {
		$started = false;
		try {
			if ( ( $job['action'] ?? null ) !== self::ACTION || ! self::valid_payload( $job['payload'] ?? null ) ||
				! is_string( $job['job'] ?? null ) || 1 !== preg_match( '/^[a-f0-9]{32}\z/', $job['job'] ) ||
				! is_int( $job['exp'] ?? null ) || $job['exp'] <= time() ||
				( $job['epoch'] ?? null ) !== ( $grant['epoch'] ?? null ) ||
				get_current_user_id() !== ( $grant['owner'] ?? null ) ||
				OutboundManagementAuthorization::authorization( $registry, self::ACTION ) !== $grant ) {
				return array( 'status' => 'denied' );
			}
			$descriptor = $registry->descriptor( self::ACTION );
			if ( empty( $descriptor['mutation'] ) || empty( $descriptor['privileged'] ) ||
				'manage_options' !== ( $descriptor['capability'] ?? null ) ||
				! empty( $descriptor['sensitive'] ) || ! empty( $descriptor['system_update'] ) ) {
				return array( 'status' => 'denied' );
			}
			$id        = 'management-write-' . $job['job'];
			$store     = new SnapshotStore();
			$processed = new ProcessedStore();
			if ( null !== $processed->get( $id ) || null !== $store->getRecord( $id ) ) {
				return array( 'status' => 'unknown' );
			}
			$payload = array( 'fields' => $job['payload']['fields'] );
			$preview = self::run(
				$runner,
				array(
					'version'    => 1,
					'request_id' => $id . '-preview',
					'action'     => self::ACTION,
					'payload'    => $payload,
					'dry_run'    => true,
					'confirm'    => false,
				)
			);
			$before  = $preview['before'] ?? null;
			$after   = $preview['after'] ?? null;
			$expect  = $job['payload']['expected_fingerprint'];
			if ( ! self::snapshot_valid( $before ) || ! self::snapshot_valid( $after ) ||
				! hash_equals( $expect, Fingerprint::make( $before ) ) ||
				array_replace( $before, $payload['fields'] ) !== $after ) {
				return array( 'status' => 'denied' );
			}
			$after_hash = Fingerprint::make( $after );
			$rollback   = array(
				'action'  => 'site.identity.restore',
				'payload' => array(
					'fields'                     => $before,
					'expected_after_fingerprint' => $after_hash,
				),
			);
			// The existing snapshot API stores the exact before-image before
			// mutation. Runner overwrites it only with the verified rollback
			// record after a successful native change.
			$store->put( $id, $rollback, array( 'source_action' => self::ACTION ) );
			if ( $store->get( $id ) !== $rollback ||
				OutboundManagementAuthorization::authorization( $registry, self::ACTION ) !== $grant ||
				$job['exp'] <= time() ) {
				return array( 'status' => 'denied' );
			}
			$started = true;
			$result  = self::run(
				$runner,
				array(
					'version'              => 1,
					'request_id'           => $id,
					'action'               => self::ACTION,
					'payload'              => $payload,
					'dry_run'              => false,
					'confirm'              => true,
					'expected_fingerprint' => $expect,
				)
			);
			if ( true !== ( $result['readback_verified'] ?? false ) || ( $result['after'] ?? null ) !== $after ||
				( $result['rollback_request_id'] ?? null ) !== $id || $store->get( $id ) !== $rollback ) {
				return array( 'status' => 'unknown' );
			}
			$record = $processed->get( $id );
			if ( 'completed' !== ( $record['state'] ?? null ) || true !== ( $record['ok'] ?? false ) ) {
				return array( 'status' => 'unknown' );
			}
			// Independent native read of persisted state after Runner completes.
			$readback = self::run(
				$runner,
				array(
					'version'    => 1,
					'request_id' => $id . '-readback',
					'action'     => 'site.identity.inspect',
					'payload'    => array(),
					'dry_run'    => true,
					'confirm'    => false,
				)
			);
			if ( ( $readback['fields'] ?? null ) !== $after || ( $readback['fingerprint'] ?? null ) !== $after_hash ||
				OutboundManagementAuthorization::authorization( $registry, self::ACTION ) !== $grant ) {
				return array( 'status' => 'unknown' );
			}
			return array(
				'status'             => 'verified',
				'before_fingerprint' => $expect,
				'after_fingerprint'  => $after_hash,
				'recovery_id'        => $id,
				'fields'             => $payload['fields'],
			);
		} catch ( Throwable $error ) {
			return array( 'status' => $started ? 'unknown' : 'denied' );
		}
	}
}
