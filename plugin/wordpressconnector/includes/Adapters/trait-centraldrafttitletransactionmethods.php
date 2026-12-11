<?php
/**
 * Fixed native draft-title database operations; no caller-supplied SQL.
 *
 * @package WordPressConnector
 */

declare(strict_types=1);

namespace Webactueel\WordPressConnector\Adapters;

use RuntimeException;

/** Internal transaction implementation for CentralDraftTitleAdapter only. */
trait CentralDraftTitleTransactionMethods {
	/**
	 * Read the exact persisted row, optionally taking its InnoDB lock.
	 * WordPress has no equivalent cache-independent row-locking API.
	 *
	 * @param int  $id Exact post ID.
	 * @param bool $lock Acquire the row lock inside our transaction.
	 * @return array Actual persisted state.
	 * @throws RuntimeException When the exact unpublished draft is unavailable.
	 */
	private static function row( int $id, bool $lock = false ): array {
		global $wpdb;
		$row = $lock
			? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE ID = %d FOR UPDATE', $wpdb->posts, $id ), ARRAY_A )
			: $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE ID = %d', $wpdb->posts, $id ), ARRAY_A );
		if ( ! is_array( $row ) || (int) ( $row['ID'] ?? 0 ) !== $id
			|| 'post' !== ( $row['post_type'] ?? '' ) || 'draft' !== ( $row['post_status'] ?? '' )
			|| '' !== ( $row['post_password'] ?? null ) || ! is_string( $row['post_title'] ?? null ) ) {
			throw new RuntimeException( 'Exact unpublished draft unavailable.' );
		}
		return $row;
	}

	/**
	 * Read fresh connection identity and transaction settings.
	 *
	 * @return array Verified database session settings.
	 * @throws RuntimeException When the database session cannot be verified.
	 */
	private static function transaction_session(): array {
		global $wpdb;
		$state = $wpdb->get_row( 'SELECT CONNECTION_ID() AS connection_id, @@session.in_transaction AS in_transaction, @@session.autocommit AS autocommit, @@session.innodb_lock_wait_timeout AS lock_wait_timeout', ARRAY_A );
		if ( ! is_array( $state )
			|| ! ctype_digit( (string) ( $state['connection_id'] ?? '' ) ) || (int) $state['connection_id'] < 1
			|| ! in_array( (string) ( $state['in_transaction'] ?? '' ), array( '0', '1' ), true )
			|| ! in_array( (string) ( $state['autocommit'] ?? '' ), array( '0', '1' ), true )
			|| ! ctype_digit( (string) ( $state['lock_wait_timeout'] ?? '' ) ) || (int) $state['lock_wait_timeout'] < 1 ) {
			throw new RuntimeException( 'Supported standalone database session required.' );
		}
		return array(
			'connection_id'     => (string) $state['connection_id'],
			'in_transaction'    => '1' === (string) $state['in_transaction'],
			'autocommit'        => '1' === (string) $state['autocommit'],
			'lock_wait_timeout' => (int) $state['lock_wait_timeout'],
		);
	}

	/**
	 * Require the same connection, transaction state and timeout.
	 *
	 * @param array $original Original session.
	 * @param bool  $active Expected transaction state.
	 * @param int   $timeout Expected lock wait limit.
	 * @throws RuntimeException When the transaction session changes.
	 */
	private static function assert_transaction_session( array $original, bool $active, int $timeout ): void {
		$state = self::transaction_session();
		if ( $original['connection_id'] !== $state['connection_id'] || $active !== $state['in_transaction']
			|| ! $state['autocommit'] || $timeout !== $state['lock_wait_timeout'] ) {
			throw new RuntimeException( 'Native transaction interrupted; outcome requires reconciliation.' );
		}
	}

	/**
	 * Restore only our own session. Never rollback a replacement connection.
	 *
	 * @param array $original Original session.
	 * @param bool  $attempted Whether we attempted to start a transaction.
	 * @throws RuntimeException When rollback or session restoration cannot be verified.
	 */
	private static function restore_transaction_session( array $original, bool $attempted ): void {
		global $wpdb;
		$state = self::transaction_session();
		if ( $original['connection_id'] !== $state['connection_id'] || ( ! $attempted && $state['in_transaction'] ) ) {
			throw new RuntimeException( 'Native database session changed; outcome requires reconciliation.' );
		}
		if ( $state['in_transaction'] ) {
			if ( false === $wpdb->query( 'ROLLBACK' ) ) {
				throw new RuntimeException( 'Native rollback failed; outcome requires reconciliation.' );
			}
			$state = self::transaction_session();
		}
		if ( $original['connection_id'] !== $state['connection_id'] || $state['in_transaction'] ) {
			throw new RuntimeException( 'Native rollback state unknown; reconciliation required.' );
		}
		if ( ! $state['autocommit'] && false === $wpdb->query( 'SET SESSION autocommit = 1' ) ) {
			throw new RuntimeException( 'Native session cleanup failed; outcome requires reconciliation.' );
		}
		if ( false === $wpdb->query( $wpdb->prepare( 'SET SESSION innodb_lock_wait_timeout = %d', $original['lock_wait_timeout'] ) ) ) {
			throw new RuntimeException( 'Native session cleanup failed; outcome requires reconciliation.' );
		}
		self::assert_transaction_session( $original, false, $original['lock_wait_timeout'] );
	}

	/**
	 * Update through WordPress Core under an exact, bounded InnoDB row lock.
	 *
	 * @param int    $id Exact draft.
	 * @param string $title Requested title.
	 * @param array  $backup Persisted prior state.
	 * @param array  $context Trusted Runner context.
	 * @throws RuntimeException When the guarded mutation or its cleanup cannot be verified.
	 */
	private function apply_locked( int $id, string $title, array $backup, array $context ): void {
		global $wpdb;
		$original = self::transaction_session();
		if ( $original['in_transaction'] || ! $original['autocommit'] ) {
			throw new RuntimeException( 'Supported standalone database session required.' );
		}
		foreach ( array( $wpdb->posts, $wpdb->postmeta, $wpdb->options, $wpdb->terms, $wpdb->term_taxonomy, $wpdb->term_relationships ) as $table ) {
			$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) );
			if ( 'InnoDB' !== $engine ) {
				throw new RuntimeException( 'Transactional WordPress tables required.' );
			}
		}
		self::assert_transaction_session( $original, false, $original['lock_wait_timeout'] );
		$attempted = false;
		try {
			if ( false === $wpdb->query( 'SET SESSION innodb_lock_wait_timeout = 1' ) ) {
				throw new RuntimeException( 'Native row-lock timeout unavailable.' );
			}
			self::assert_transaction_session( $original, false, 1 );
			$attempted = true;
			if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
				throw new RuntimeException( 'Native row-lock transaction unavailable.' );
			}
			self::assert_transaction_session( $original, true, 1 );
			$before = self::row( $id, true );
			if ( self::claims( $context, $id ) !== $backup['claims']
				|| ! hash_equals( $backup['snapshot'], self::snapshot( $before ) )
				|| $backup['title'] !== $before['post_title'] ) {
				throw new RuntimeException( 'Stale native draft or revoked grant.' );
			}
			// Advisory WordPress editor lock, in addition to the SQL row lock.
			wp_cache_delete( $id, 'post_meta' );
			$edit_lock = get_post_meta( $id, '_edit_lock', true );
			if ( is_string( $edit_lock ) && '' !== $edit_lock ) {
				$parts = explode( ':', $edit_lock );
				if ( isset( $parts[0] ) && ctype_digit( $parts[0] ) && (int) $parts[0] > time() - 150 ) {
					throw new RuntimeException( 'Draft is being edited in WordPress.' );
				}
			}
			wp_cache_delete( $id, 'posts' );
			self::assert_transaction_session( $original, true, 1 );
			if ( $title !== $before['post_title'] ) {
				$updated = wp_update_post(
					wp_slash(
						array(
							'ID'         => $id,
							'post_title' => $title,
							'edit_date'  => true,
						)
					),
					true
				);
				if ( is_wp_error( $updated ) || $id !== $updated ) {
					throw new RuntimeException( 'Native draft title write failed.' );
				}
			}
			self::assert_transaction_session( $original, true, 1 );
			$after = self::row( $id );
			self::assert_after( $before, $after, $title );
			if ( self::claims( $context, $id ) !== $backup['claims'] ) {
				throw new RuntimeException( 'Native grant not verified.' );
			}
			self::assert_transaction_session( $original, true, 1 );
			if ( false === $wpdb->query( 'COMMIT' ) ) {
				throw new RuntimeException( 'Native commit not verified.' );
			}
			self::assert_transaction_session( $original, false, 1 );
			$attempted = false;
			self::assert_after( $before, self::row( $id ), $title );
			self::assert_transaction_session( $original, false, 1 );
		} finally {
			try {
				self::restore_transaction_session( $original, $attempted );
			} finally {
				wp_cache_delete( $id, 'posts' );
				wp_cache_delete( $id, 'post_meta' );
			}
		}
	}

	/**
	 * Require exact title and no unrelated persisted row changes.
	 * Core may refresh its two modification timestamps.
	 *
	 * @param array  $before Prior exact row.
	 * @param array  $after Current exact row.
	 * @param string $title Expected title.
	 * @throws RuntimeException When readback does not match the exact permitted mutation.
	 */
	private static function assert_after( array $before, array $after, string $title ): void {
		$before['post_title'] = $title;
		unset( $before['post_modified'], $before['post_modified_gmt'], $after['post_modified'], $after['post_modified_gmt'] );
		if ( $before !== $after ) {
			throw new RuntimeException( 'Native draft readback did not match the exact title-only mutation.' );
		}
	}
}
