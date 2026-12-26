<?php
/**
 * Provides Processed Store behavior for connector request processing.
 *
 * @package WordPressConnector
 */

declare( strict_types = 1 );

namespace Webactueel\WordPressConnector\Runtime;

use Webactueel\WordPressConnector\Security\ReleaseApproval;

require_once __DIR__ . '/../Security/ReleaseApproval.php';
require_once __DIR__ . '/trait-processedstoremethods.php';

/**
 * Provides Processed Store behavior for connector request processing.
 */
final class ProcessedStore {
	use ProcessedStoreMethods {
		release_mutation_lock as releaseMutationLock;
	}

	private const PREFIX   = 'wpconnector_processed_';
	private const LOCK_KEY = 'wpconnector_mutation_lock';
	private const LOCK_TTL = 600;

	/**
	 * Reserve the request ID durably BEFORE calling a mutating provider.
	 * The insert-only claim relies on the options table's unique option_name.
	 * WordPress add_option() is an upsert and cannot enforce this invariant
	 * when simultaneous requests both observe a missing cached option.
	 *
	 * @param string $requestId Request identifier for durable execution state.
	 * @param string $fingerprint Expected request fingerprint.
	 * @param string $action Registered connector action.
	 *
	 * @throws \RuntimeException When the request reservation cannot be created.
	 */
	public function begin( string $requestId, string $fingerprint, string $action ): void {
		$key    = self::key( $requestId );
		$record = array(
			'created_at'     => time(),
			'fingerprint'    => $fingerprint,
			'action'         => $action,
			'actor'          => function_exists( 'get_current_user_id' ) && get_current_user_id() > 0 ? (int) get_current_user_id() : null,
			'state'          => 'pending',
			'result_hash'    => null,
			'ok'             => null,
			'terminal_error' => null,
		);
		if ( ! ReleaseApproval::insert_unique_claim( $key, $record ) || get_option( $key, null ) !== $record ) {
			throw new \RuntimeException( 'Mutation request could not be reserved. No mutation was started.' );
		}
	}

	/**
	 * Process the put operation in the ProcessedStore component.
	 *
	 * @param string      $requestId Input for the operation.
	 * @param string      $fingerprint Input for the operation.
	 * @param string      $action Input for the operation.
	 * @param string      $resultHash Input for the operation.
	 * @param bool        $ok Input for the operation.
	 * @param string|null $terminalError Input for the operation.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	public function put( string $requestId, string $fingerprint, string $action, string $resultHash, bool $ok = true, ?string $terminalError = null ): void {
		$key      = self::key( $requestId );
		$previous = get_option( $key, null );
		if ( ! is_array( $previous )
		|| ( $previous['state'] ?? null ) !== 'pending'
		|| ! is_string( $previous['fingerprint'] ?? null )
		|| ! hash_equals( $previous['fingerprint'], $fingerprint )
		|| ( $previous['action'] ?? null ) !== $action ) {
			throw new \RuntimeException( 'Mutation result cannot be finalized without its original pending reservation.' );
		}
		$record = array(
			'created_at'     => (int) $previous['created_at'],
			'fingerprint'    => $fingerprint,
			'action'         => $action,
			'actor'          => $previous['actor'] ?? null,
			'state'          => 'completed',
			'result_hash'    => $resultHash,
			'ok'             => $ok,
			'terminal_error' => $ok ? null : $this->bounded_terminal_error( $terminalError ),
		);
		update_option( $key, $record, false );
		if ( get_option( $key, null ) !== $record ) {
			// Retain the pending reservation: repeating this request could
			// execute a successful mutation twice after a database error.
			throw new \RuntimeException( 'Mutation result did not persist; execution outcome is uncertain. Do not retry automatically.' );
		}
	}

	/**
	 * Persist a caught failure without treating it as known failed or replayable.
	 * @param string $request_id Original request identifier.
	 * @param string $fingerprint Original request fingerprint.
	 * @param string $action Original action.
	 * @param string $result_hash Hash of the returned failure.
	 * @param string $message Bounded failure message.
	 * @throws \RuntimeException If the pending reservation cannot be verified or finalized.
	 */
	public function mark_uncertain( string $request_id, string $fingerprint, string $action, string $result_hash, string $message ): void {
		$key = self::key( $request_id );
		$record = get_option( $key, null );
		if ( ! is_array( $record ) || 'pending' !== ( $record['state'] ?? null )
			|| ! is_string( $record['fingerprint'] ?? null ) || ! hash_equals( $record['fingerprint'], $fingerprint )
			|| ( $record['action'] ?? null ) !== $action ) {
			throw new \RuntimeException( 'Original pending reservation cannot be finalized as uncertain.' );
		}
		$record['state'] = 'uncertain';
		$record['result_hash'] = $result_hash;
		$record['ok'] = false;
		$record['terminal_error'] = $this->bounded_terminal_error( $message );
		update_option( $key, $record, false );
		if ( get_option( $key, null ) !== $record ) {
			throw new \RuntimeException( 'Uncertain mutation result did not persist; do not retry automatically.' );
		}
	}

	/**
	 * Process the get operation in the ProcessedStore component.
	 *
	 * @param string $requestId Input for the operation.
	 *
	 * @return array|null Operation result.
	 */
	public function get( string $requestId ): ?array {
		$value = get_option( self::key( $requestId ), null );
		return is_array( $value ) ? $value : null;
	}

	/**
	 * Read-only, sanitized observation for an authenticated recovery inspection.
	 * A missing option is not proof that a previous operation did not run.
	 *
	 * @param string $requestId Request identifier for durable execution state.
	 */
	public function mutationLockStatus( string $requestId ): string {
		$value = get_option( self::LOCK_KEY, null );
		if ( null === $value ) {
			return 'not_observed';
		}
		if ( ! is_string( $value ) ) {
			return 'unverifiable';
		}
		$lock = json_decode( $value, true );
		if ( ! is_array( $lock )
		|| ! is_string( $lock['token'] ?? null )
		|| '' === $lock['token']
		|| ! is_numeric( $lock['created_at'] ?? null ) ) {
			return 'unverifiable';
		}
		$owner = $lock['request_id'] ?? null;
		if ( ! is_string( $owner ) || '' === $owner ) {
			return 'legacy_or_unverifiable';
		}
		return hash_equals( $owner, $requestId ) ? 'held_for_request' : 'held_for_another_request';
	}

	/**
	 * Process the acquire mutation lock operation in the ProcessedStore component.
	 *
	 * @param string $requestId Input for the operation.
	 *
	 * @return string Operation result.
	 */
	public function acquireMutationLock( string $requestId = '' ): string {
		$token = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : bin2hex( random_bytes( 16 ) );
		$value = wp_json_encode(
			array(
				'token'      => $token,
				'request_id' => $requestId,
				'created_at' => time(),
			)
		);
		if ( ! is_string( $value ) ) {
			return '';
		}

		if ( ReleaseApproval::insert_unique_claim( self::LOCK_KEY, $value ) ) {
			return $token;
		}

		$existing = get_option( self::LOCK_KEY, '' );
		$data     = is_string( $existing ) ? json_decode( $existing, true ) : null;
		if (
			! is_string( $existing )
		|| ! is_array( $data )
		|| time() - (int) ( $data['created_at'] ?? time() ) <= self::LOCK_TTL
		) {
			return '';
		}

		// Time alone does not prove that the previous request finished.
		// A long-running upgrade may still be modifying the filesystem.
		// Reclaim only when its unique persisted request ID has an explicit,
		// successfully finalized outcome. Unknown/legacy locks are deliberately
		// left for administrator reconciliation rather than a second write.
		$owner_request_id = isset( $data['request_id'] ) && is_string( $data['request_id'] )
			? $data['request_id'] : '';
		if ( '' === $owner_request_id ) {
			return '';
		}
		$owner = $this->get( $owner_request_id );
		if ( ! is_array( $owner ) || ( $owner['state'] ?? null ) !== 'completed'
		|| ! is_string( $owner['result_hash'] ?? null )
		|| '' === $owner['result_hash'] ) {
			return '';
		}

		return $this->compare_and_swap_lock( $existing, $value ) ? $token : '';
	}

	/**
	 * Process the cleanup operation in the ProcessedStore component.
	 *
	 * @param int $olderThanSeconds Input for the operation.
	 *
	 * @return int Operation result.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	public function cleanup( int $olderThanSeconds ): int {
		$rows = $this->scan_processed_rows();
		$deleted = 0;
		foreach ( $rows as $row ) {
			$name = isset( $row->option_name ) && is_string( $row->option_name ) ? $row->option_name : '';
			if ( 1 !== preg_match( '/^wpconnector_processed_[a-f0-9]{64}\z/', $name ) ) {
				continue;
			}
			$value = maybe_unserialize( $row->option_value );
			if ( ! is_array( $value ) || ! is_int( $value['created_at'] ?? null )
			|| $value['created_at'] >= time() - $olderThanSeconds ) {
				continue;
			}
			// Only proven terminal states may expire. An unknown or malformed
			// record is a replay barrier, not safe garbage to discard.
			$completed = ( $value['state'] ?? null ) === 'completed'
			|| ( ! array_key_exists( 'state', $value ) && is_bool( $value['ok'] ?? null ) );
			if ( ! $completed
			|| ! is_bool( $value['ok'] ?? null )
			|| ! is_string( $value['result_hash'] ?? null )
			|| '' === $value['result_hash'] ) {
				continue;
			}
			if ( delete_option( (string) $row->option_name ) ) {
				++$deleted;
			}
		}
		return $deleted;
	}

	/**
	 * Quarantine old pending claims while this cleanup request owns the global lock.
	 * Keep them as replay barriers; age never proves that a mutation did not run.
	 * @param int    $older_than_seconds Minimum claim age.
	 * @param string $request_id Current cleanup request.
	 * @return int Number of claims marked uncertain.
	 * @throws \RuntimeException When quarantine readback fails.
	 */
	public function quarantine_stale_pending( int $older_than_seconds, string $request_id ): int {
		if ( '' === $request_id || 'held_for_request' !== $this->mutationLockStatus( $request_id ) ) {
			return 0;
		}
		$rows = $this->scan_processed_rows();
		$count = 0;
		foreach ( $rows as $row ) {
			$name = isset( $row->option_name ) && is_string( $row->option_name ) ? $row->option_name : '';
			if ( 1 !== preg_match( '/^wpconnector_processed_[a-f0-9]{64}\z/', $name ) || self::key( $request_id ) === $name ) {
				continue;
			}
			$value = maybe_unserialize( $row->option_value );
			if ( ! is_array( $value ) || 'pending' !== ( $value['state'] ?? null )
				|| ! is_int( $value['created_at'] ?? null ) || $value['created_at'] >= time() - max( self::LOCK_TTL, $older_than_seconds )
				|| ! is_string( $value['fingerprint'] ?? null ) || ! is_string( $value['action'] ?? null )
				|| get_option( $name, null ) !== $value ) {
				continue;
			}
			$value['actor'] = $value['actor'] ?? null;
			$value['state'] = 'uncertain';
			$value['ok'] = false;
			$value['terminal_error'] = 'Interrupted mutation outcome is unknown. Reconcile site state; do not retry automatically.';
			update_option( $name, $value, false );
			if ( get_option( $name, null ) !== $value ) {
				throw new \RuntimeException( 'Pending reservation quarantine could not be verified.' );
			}
			++$count;
		}
		return $count;
	}

	/**
	 * Read existing Connector-only processed claims for maintenance.
	 * @return array Verified option rows.
	 * @throws \RuntimeException If storage cannot be inspected.
	 */
	private function scan_processed_rows(): array {
		global $wpdb;
		$like = $wpdb->esc_like( self::PREFIX ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared cleanup scan must see latest idempotency reservations; caching is unsafe.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) );
		if ( ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Mutation cleanup could not inspect WordPress options storage.' );
		}
		return $rows;
	}

	/**
	 * Process the compare and swap lock operation in the ProcessedStore component.
	 *
	 * @param string $expected Input for the operation.
	 * @param string $replacement Input for the operation.
	 *
	 * @return bool Operation result.
	 */
	private function compare_and_swap_lock( string $expected, string $replacement ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Atomic compare-and-swap on the options row is necessary for the mutation lock; cache invalidated below.
		$updated = $wpdb->update(
			$wpdb->options,
			array( 'option_value' => $replacement ),
			array(
				'option_name'  => self::LOCK_KEY,
				'option_value' => $expected,
			),
			array( '%s' ),
			array( '%s', '%s' )
		);
		if ( 1 !== $updated ) {
			return false;
		}

		wp_cache_delete( self::LOCK_KEY, 'options' );
		return true;
	}

	/**
	 * Delete lock if value for the ProcessedStore component.
	 *
	 * @param string $expected Input for the operation.
	 *
	 * @return bool Operation result.
	 */
	private function delete_lock_if_value( string $expected ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Conditional lock deletion must be atomic; the options cache is invalidated on success.
		$deleted = $wpdb->delete(
			$wpdb->options,
			array(
				'option_name'  => self::LOCK_KEY,
				'option_value' => $expected,
			),
			array( '%s', '%s' )
		);
		if ( 1 !== $deleted ) {
			return false;
		}

		wp_cache_delete( self::LOCK_KEY, 'options' );
		return true;
	}

	/**
	 * Process the bounded terminal error operation in the ProcessedStore component.
	 *
	 * @param string|null $message Input for the operation.
	 *
	 * @return string Operation result.
	 */
	private function bounded_terminal_error( ?string $message ): string {
		$message = is_string( $message ) ? trim( $message ) : '';
		if ( '' === $message ) {
			return 'Completed mutation ended with a terminal execution failure.';
		}
		return strlen( $message ) > 500 ? substr( $message, 0, 500 ) : $message;
	}

	/**
	 * Process the key operation in the ProcessedStore component.
	 *
	 * @param string $request_id Input for the operation.
	 *
	 * @return string Operation result.
	 */
	private static function key( string $request_id ): string {
		return self::PREFIX . hash( 'sha256', $request_id );
	}
}
