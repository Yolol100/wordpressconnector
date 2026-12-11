<?php
/**
 * Narrow staging-only draft title port for the existing Connector Runner.
 *
 * @package WordPressConnector
 */

declare(strict_types=1);

namespace Webactueel\WordPressConnector\Adapters;

use RuntimeException;
use Webactueel\WordPressConnector\Runtime\Registry;
use Webactueel\WordPressConnector\Runtime\SnapshotStore;
use Webactueel\WordPressConnector\Security\OAuthResourceServer;
use Webactueel\WordPressConnector\Support\Fingerprint;

require_once __DIR__ . '/trait-centraldrafttitletransactionmethods.php';

/** Authenticated central staging draft title operations. */
final class CentralDraftTitleAdapter {
	use CentralDraftTitleTransactionMethods;

	/**
	 * Register the narrow actions. No action accepts a general post payload.
	 *
	 * @param Registry $registry Action registry.
	 */
	public function register( Registry $registry ): void {
		$registry->register(
			'post.draft_title.read',
			function ( array $payload, array $context ): array {
				return $this->execute( 'read', $payload, $context );
			},
			array(
				'description' => 'Private, exact native OAuth staging draft title read.',
				'capability'  => 'manage_options',
				'mutation'    => false,
			)
		);
		$registry->register(
			'post.draft_title.prepare',
			function ( array $payload, array $context ): array {
				return $this->execute( 'prepare', $payload, $context );
			},
			array(
				'description' => 'Private, exact native OAuth staging draft title preparation.',
				'capability'  => 'manage_options',
				'mutation'    => true,
			)
		);
		$registry->register(
			'post.draft_title.apply',
			function ( array $payload, array $context ): array {
				return $this->execute( 'apply', $payload, $context );
			},
			array(
				'description' => 'Private, exact native OAuth staging draft title write.',
				'capability'  => 'manage_options',
				'mutation'    => true,
			)
		);
	}

	/**
	 * Derive stable native request IDs. Different operations never share a
	 * preparation or mutation reservation.
	 *
	 * @param string $mode Request phase.
	 * @param int    $id Native post ID.
	 * @param string $operation_id Central request identity.
	 * @return string Native request ID.
	 */
	private static function request_id( string $mode, int $id, string $operation_id ): string {
		return 'wpdt-' . $mode . '-' . hash( 'sha256', $id . ':' . $operation_id );
	}

	/**
	 * Revalidate the exact authenticated native OAuth grant.
	 *
	 * @param array $context Trusted Runner context, not caller payload.
	 * @param int   $id Native target.
	 * @return array Verified current grant.
	 * @throws RuntimeException When the grant or target is unavailable.
	 */
	private static function claims( array $context, int $id ): array {
		$resource = $context['native_draft_resource'] ?? null;
		wp_cache_delete( $id, 'posts' );
		$claims = $resource instanceof OAuthResourceServer ? $resource->draft_title_claims( $id ) : null;
		if ( null === $claims || 'mcp' !== ( $context['transport'] ?? '' )
			|| ! empty( $context['rollback_mode'] ) || wp_using_ext_object_cache()
			|| is_multisite() || ! current_user_can( 'edit_post', $id ) ) {
			throw new RuntimeException( 'Native draft-title grant or supported staging runtime unavailable.' );
		}
		return $claims;
	}

	/**
	 * Validate plain UTF-8 title text against the central contract.
	 *
	 * @param mixed $title Proposed or original title.
	 * @return bool Whether the exact text is supported.
	 */
	private static function valid_title( $title ): bool {
		return is_string( $title ) && '' !== $title && trim( $title ) === $title
			&& 1 === preg_match( '/\A[^\x00-\x1f\x7f<>\x{202a}-\x{202e}\x{2066}-\x{2069}]{1,160}\z/uD', $title );
	}

	/**
	 * Derive a state token without disclosing post content.
	 *
	 * @param array $row Persisted exact post row.
	 * @return string Site-bound snapshot.
	 */
	private static function snapshot( array $row ): string {
		return Fingerprint::siteToken( $row );
	}

	/**
	 * Route only the three fixed operations through the existing Runner.
	 *
	 * @param string $mode Fixed operation.
	 * @param array  $payload Exact native payload.
	 * @param array  $context Trusted Runner context.
	 * @return array Minimal native result.
	 * @throws RuntimeException When any contract check fails.
	 */
	private function execute( string $mode, array $payload, array $context ): array {
		$keys = array( 'id', 'operation_id' );
		if ( 'apply' === $mode ) {
			$keys = array_merge( $keys, array( 'title', 'snapshot', 'recovery_id' ) );
		}
		$id = $payload['id'] ?? null;
		$op = $payload['operation_id'] ?? null;
		if ( count( $payload ) !== count( $keys ) || array_diff( array_keys( $payload ), $keys )
			|| ! is_int( $id ) || $id <= 0 || ! is_string( $op ) || 1 !== preg_match( '/\A[A-Za-z0-9_-]{12,80}\z/D', $op )
			|| ( $context['request_id'] ?? '' ) !== self::request_id( $mode, $id, $op )
			|| ( 'read' === $mode ? ( empty( $context['dry_run'] ) || ! empty( $context['confirm'] ) )
				: ( ! empty( $context['dry_run'] ) || empty( $context['confirm'] ) ) ) ) {
			throw new RuntimeException( 'Invalid exact draft-title request.' );
		}

		$claims = self::claims( $context, $id );
		$row    = self::row( $id );
		$result = array(
			'post_id' => $id,
			'type'    => 'post',
			'status'  => 'draft',
		);
		if ( ! self::valid_title( $row['post_title'] ) ) {
			throw new RuntimeException( 'Original title cannot be restored under this narrow contract.' );
		}
		if ( 'read' === $mode ) {
			$result['title'] = $row['post_title'];
			return $result;
		}
		$store       = new SnapshotStore();
		$recovery_id = self::request_id( 'apply', $id, $op );
		if ( 'prepare' === $mode ) {
			if ( null !== $store->getRecord( $recovery_id ) ) {
				throw new RuntimeException( 'Native recovery record already exists. Do not retry automatically.' );
			}
			$snapshot = self::snapshot( $row );
			$record   = array(
				'draft_title_recovery' => array(
					'claims'       => $claims,
					'operation_id' => $op,
					'snapshot'     => $snapshot,
					'title'        => $row['post_title'],
				),
			);
			// Store under the future apply reservation, not the already
			// completed prepare ID: unresolved applies retain their backup.
			$store->put( $recovery_id, $record, array( 'source_action' => 'post.draft_title.prepare' ) );
			$persisted = $store->getRecord( $recovery_id );
			if ( ! is_array( $persisted ) || ( $persisted['rollback'] ?? null ) !== $record
				|| 'post.draft_title.prepare' !== ( $persisted['source_action'] ?? '' ) ) {
				throw new RuntimeException( 'Native recovery record not verified.' );
			}
			return $result + array(
				'snapshot'    => $snapshot,
				'recovery_id' => $recovery_id,
			);
		}

		$record = $store->getRecord( $recovery_id );
		$backup = $record['rollback']['draft_title_recovery'] ?? null;
		if ( ( $payload['recovery_id'] ?? null ) !== $recovery_id
			|| ! is_string( $payload['snapshot'] ?? null ) || 1 !== preg_match( '/\A[a-f0-9]{64}\z/D', $payload['snapshot'] )
			|| ! self::valid_title( $payload['title'] ?? null )
			|| ! is_array( $backup ) || 'post.draft_title.prepare' !== ( $record['source_action'] ?? '' )
			|| ( $backup['claims'] ?? null ) !== $claims || ( $backup['operation_id'] ?? null ) !== $op
			|| ( $backup['snapshot'] ?? null ) !== $payload['snapshot'] || ! self::valid_title( $backup['title'] ?? null ) ) {
			throw new RuntimeException( 'Exact native recovery record is missing or invalid.' );
		}
		$this->apply_locked( $id, $payload['title'], $backup, $context );
		return $result;
	}
}
