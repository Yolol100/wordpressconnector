<?php
/**
 * Native implementations of the Core connector action methods.
 *
 * @package WordPressConnector
 */

declare( strict_types = 1 );

namespace Webactueel\WordPressConnector\Adapters;

use RuntimeException;
use Webactueel\WordPressConnector\Security\Policy;
use Webactueel\WordPressConnector\Support\Fingerprint;
use Webactueel\WordPressConnector\Support\Input;
use Webactueel\WordPressConnector\Support\OptionStorage;

require_once __DIR__ . '/../Support/class-optionstorage.php';

/**
 * Native action implementations shared with the Core adapter's legacy PHP aliases.
 *
 * The host adapter owns the registry and validation helpers.
 */
trait CoreAdapterActions {
	/**
	 * Handle the post list connector action.
	 *
	 * @param array $payload Request parameters.
	 *
	 * @return array Result of this operation.
	 */
	public function post_list( array $payload ): array {
		$post_type = isset( $payload['post_type'] ) ? $payload['post_type'] : 'post';
		$status    = isset( $payload['status'] ) ? $payload['status'] : ( Policy::publicRepositoryContext() ? 'publish' : 'any' );
		$per_page  = isset( $payload['per_page'] ) ? max( 1, min( 100, (int) $payload['per_page'] ) ) : 50;
		$page      = isset( $payload['page'] ) ? max( 1, (int) $payload['page'] ) : 1;

		$query = new \WP_Query(
			array(
				'post_type'      => $post_type,
				'post_status'    => $status,
				's'              => isset( $payload['search'] ) ? sanitize_text_field( (string) $payload['search'] ) : '',
				'posts_per_page' => $per_page,
				'paged'          => $page,
				'orderby'        => isset( $payload['orderby'] ) ? sanitize_key( (string) $payload['orderby'] ) : 'ID',
				'order'          => isset( $payload['order'] ) && 'ASC' === strtoupper( (string) $payload['order'] ) ? 'ASC' : 'DESC',
			)
		);

		$items = array();
		foreach ( $query->posts as $post ) {
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			try {
				Policy::assertPostReadable( $post );
				$items[] = $this->post_snapshot( $post );
			} catch ( RuntimeException $error ) {
				continue;
			}
		}

		return array(
			'items'    => $items,
			'page'     => $page,
			'per_page' => $per_page,
			'total'    => (int) $query->found_posts,
			'pages'    => (int) $query->max_num_pages,
		);
	}

	/**
	 * Handle the post get connector action.
	 *
	 * @param array $payload Request parameters.
	 *
	 * @return array Result of this operation.
	 */
	public function post_get( array $payload ): array {
		$post = $this->require_post( $payload );
		Policy::assertPostReadable( $post );
		return array(
			'post'        => $this->post_snapshot( $post ),
			'fingerprint' => Fingerprint::make( $this->post_snapshot( $post ) ),
		);
	}

	/**
	 * Handle the post create connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function post_create( array $payload, array $context ): array {
		$fields = $this->sanitize_post_fields( $payload, false );
		if ( empty( $fields['post_type'] ) ) {
			$fields['post_type'] = 'post';
		}

		if ( ! post_type_exists( $fields['post_type'] ) ) {
			throw new RuntimeException( 'Unknown post type.' );
		}
		Policy::assertReadablePostType( $fields['post_type'] );

		if ( ! empty( $context['dry_run'] ) ) {
			return array(
				'would_create'         => $fields,
				'_current_fingerprint' => Fingerprint::make(
					array(
						'new'       => true,
						'post_type' => $fields['post_type'],
					)
				),
			);
		}

		$id = wp_insert_post( wp_slash( $fields ), true );
		if ( is_wp_error( $id ) || ! is_int( $id ) || $id <= 0 ) {
			throw new RuntimeException( 'WordPress post creation failed.' );
		}

		$post = get_post( (int) $id );
		return array(
			'post'      => $this->post_snapshot( $post ),
			'_rollback' => array(
				'action'  => 'post.trash',
				'payload' => array( 'id' => (int) $id ),
			),
		);
	}

	/**
	 * Handle the post update connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function post_update( array $payload, array $context ): array {
		$post = $this->require_post( $payload );
		Policy::assertReadablePostType( (string) $post->post_type );
		$before       = $this->post_snapshot( $post );
		$fields       = $this->sanitize_post_fields( $payload, true );
		$fields['ID'] = (int) $post->ID;

		$requested = $this->snapshot_from_update_fields( $fields );
		$after     = array_merge( $before, $requested );
		$result    = array(
			'before'               => $before,
			'after'                => $after,
			'_current_fingerprint' => Fingerprint::make( $before ),
		);

		if ( ! empty( $context['dry_run'] ) ) {
			return $result;
		}

		Fingerprint::assert_prewrite_state( $before, $context );

		$updated = wp_update_post( wp_slash( $fields ), true );
		if ( is_wp_error( $updated ) || $fields['ID'] !== $updated ) {
			throw new RuntimeException( 'WordPress post update failed.' );
		}

		$result['after']             = $this->post_snapshot( get_post( (int) $updated ) );
		$result['fingerprint']       = Fingerprint::make( $result['after'] );
		$result['readback_verified'] = ! empty( $requested ) && count( $requested ) + 1 === count( $fields ) &&
			hash_equals( Fingerprint::make( $requested ), Fingerprint::make( array_intersect_key( $result['after'], $requested ) ) );
		$result['_rollback']         = array(
			'action'  => 'post.update',
			'payload' => $this->post_rollback_payload( $before ),
		);
		return $result;
	}

	/**
	 * Surgical public page copy correction. The caller never receives raw page
	 * content, and the original is held only in the site's rollback snapshot.
	 *
	 * @param array $payload Validated action payload.
	 * @param array $context Authorized execution context.
	 *
	 * @throws \RuntimeException When the requested operation cannot be completed safely.
	 */
	public function post_literal_replace( array $payload, array $context ): array {
		if ( array_diff( array_keys( $payload ), array( 'id', 'find', 'replace', 'expected_matches' ) ) ) {
			throw new RuntimeException( 'Literal replacement contains unsupported fields.' );
		}
		$post = $this->require_post( $payload );
		if ( 'page' !== (string) $post->post_type ) {
			throw new RuntimeException( 'Literal replacement is limited to existing pages.' );
		}
		Policy::assertPublicContentTarget( $post, true );
		$find    = isset( $payload['find'] ) && is_string( $payload['find'] ) ? $payload['find'] : '';
		$replace = isset( $payload['replace'] ) && is_string( $payload['replace'] ) ? $payload['replace'] : '';
		if ( ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9 &.,_-]{2,79}$/D', $find )
		|| ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9 &.,_-]{2,79}$/D', $replace )
		|| hash_equals( $find, $replace ) ) {
			throw new RuntimeException( 'Literal replacement requires distinct, safe plain-text phrases.' );
		}
		$expected = $payload['expected_matches'] ?? null;
		if ( null !== $expected && ( ! is_int( $expected ) || $expected < 1 || $expected > 25 ) ) {
			throw new RuntimeException( 'expected_matches must be an integer between 1 and 25.' );
		}
		if ( empty( $context['dry_run'] ) && null === $expected ) {
			throw new RuntimeException( 'Confirmed literal replacement requires an exact expected_matches value.' );
		}
		$original = (string) $post->post_content;
		if ( strlen( $original ) > 1048576 ) {
			throw new RuntimeException( 'Page content exceeds the bounded replacement limit.' );
		}
		$count = substr_count( $original, $find );
		if ( $count < 1 || $count > 25 || ( null !== $expected && $count !== $expected ) ) {
			throw new RuntimeException( 'Literal match count is missing, changed or outside the safe range.' );
		}
		$state              = array(
			'id'      => (int) $post->ID,
			'status'  => (string) $post->post_status,
			'content' => $original,
		);
		$before_fingerprint = Fingerprint::make( $state );
		$next               = str_replace( $find, $replace, $original );
		$result             = array(
			'post_id'               => (int) $post->ID,
			'match_count'           => $count,
			'before_fingerprint'    => $before_fingerprint,
			'before_content_sha256' => hash( 'sha256', $original ),
			'after_content_sha256'  => hash( 'sha256', $next ),
			'_current_fingerprint'  => $before_fingerprint,
		);
		if ( ! empty( $context['dry_run'] ) ) {
			return $result;
		}
		$guard = isset( $context['expected_prewrite_fingerprint'] ) ? (string) $context['expected_prewrite_fingerprint'] : '';
		if ( '' === $guard || ! hash_equals( $guard, $before_fingerprint ) ) {
			throw new RuntimeException( 'Literal replacement must match the confirmed dry-run fingerprint.' );
		}
		$updated = wp_update_post(
			wp_slash(
				array(
					'ID'           => (int) $post->ID,
					'post_content' => $next,
				)
			),
			true
		);
		if ( is_wp_error( $updated ) || (int) $post->ID !== $updated ) {
			throw new RuntimeException( 'WordPress literal post update failed.' );
		}
		$actual = get_post( (int) $post->ID );
		if ( ! $actual instanceof \WP_Post || (string) $actual->post_content !== $next ) {
			wp_update_post(
				wp_slash(
					array(
						'ID'           => (int) $post->ID,
						'post_content' => $original,
					)
				),
				true
			);
			throw new RuntimeException( 'Literal replacement readback failed; prior content restore attempted.' );
		}
		$result['readback_verified'] = true;
		$result['_rollback']         = array(
			'action'  => 'post.update',
			'payload' => array(
				'id'      => (int) $post->ID,
				'content' => $original,
			),
		);
		return $result;
	}

	/**
	 * Handle the post trash connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function post_trash( array $payload, array $context ): array {
		$post   = $this->require_post( $payload );
		$before = $this->post_snapshot( $post );
		$result = array(
			'before'               => $before,
			'would_status'         => 'trash',
			'_current_fingerprint' => Fingerprint::make( $before ),
		);
		if ( ! empty( $context['dry_run'] ) ) {
			return $result;
		}

		$trashed = wp_trash_post( (int) $post->ID );
		if ( ! $trashed ) {
			throw new RuntimeException( 'Could not trash post.' );
		}
		$result['post']      = $this->post_snapshot( get_post( (int) $post->ID ) );
		$result['_rollback'] = array(
			'action'  => 'post.restore',
			'payload' => array( 'id' => (int) $post->ID ),
		);
		if ( ! empty( $context['rollback_mode'] ) ) {
			if ( 'trash' !== ( $result['post']['status'] ?? null ) ) {
				throw new RuntimeException( 'Post trash rollback readback did not reach the trash status.' );
			}
			$result['restored']          = true;
			$result['readback_verified'] = true;
			$result['fingerprint']       = Fingerprint::make( $result['post'] );
		}
		return $result;
	}

	/**
	 * Handle the post restore connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function post_restore( array $payload, array $context ): array {
		$post   = $this->require_post( $payload );
		$before = $this->post_snapshot( $post );
		$result = array(
			'before'               => $before,
			'_current_fingerprint' => Fingerprint::make( $before ),
		);
		if ( ! empty( $context['dry_run'] ) ) {
			$result['would_restore'] = true;
			return $result;
		}

		$restored = wp_untrash_post( (int) $post->ID );
		if ( ! $restored ) {
			throw new RuntimeException( 'Could not restore post.' );
		}
		$result['post']      = $this->post_snapshot( get_post( (int) $post->ID ) );
		$result['_rollback'] = array(
			'action'  => 'post.trash',
			'payload' => array( 'id' => (int) $post->ID ),
		);
		return $result;
	}

	/**
	 * Handle the post revisions connector action.
	 *
	 * @param array $payload Request parameters.
	 *
	 * @return array Result of this operation.
	 */
	public function post_revisions( array $payload ): array {
		$post = $this->require_post( $payload );
		Policy::assertPostReadable( $post );
		$items = array();
		foreach ( wp_get_post_revisions( (int) $post->ID ) as $revision ) {
			$items[] = $this->post_snapshot( $revision );
		}
		return array( 'revisions' => $items );
	}


	/**
	 * Prune older post revisions while retaining a complete local restore package.
	 *
	 * @param array $payload Post ID and retention count.
	 * @param array $context Execution context.
	 * @return array Pruning plan and recovery package.
	 * @throws RuntimeException If revisions cannot be snapshotted or removed safely.
	 */
	public function post_revisions_prune( array $payload, array $context ): array {
		if ( array_diff( array_keys( $payload ), array( 'post_id', 'keep' ) ) ) {
			throw new RuntimeException( 'post.revisions_prune accepts only post_id and keep.' );
		}
		try {
			$post_id = Input::positive_id( $payload['post_id'] ?? null );
		} catch ( RuntimeException $error ) {
			throw new RuntimeException( 'Post ID is invalid.' );
		}
		$keep = isset( $payload['keep'] ) && is_int( $payload['keep'] ) ? $payload['keep'] : 0;
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || 'revision' === $post->post_type || ! current_user_can( 'edit_post', $post_id )
			|| ! post_type_supports( $post->post_type, 'revisions' ) || ! wp_revisions_enabled( $post ) || $keep < 1 || $keep > 100 ) {
			throw new RuntimeException( 'Post is not revision-enabled, not editable or keep must be between 1 and 100.' );
		}
		$revisions = array_values( wp_get_post_revisions( $post_id ) );
		$autosaves = array();
		$regular = array();
		foreach ( $revisions as $revision ) {
			if ( wp_is_post_autosave( (int) $revision->ID ) ) {
				$autosaves[] = $revision;
			} else {
				$regular[] = $revision;
			}
		}
		$sort_revisions = static function ( \WP_Post $left, \WP_Post $right ): int {
			$date = strcmp( $right->post_date_gmt, $left->post_date_gmt );
			return 0 !== $date ? $date : ( (int) $right->ID <=> (int) $left->ID );
		};
		usort( $regular, $sort_revisions );
		usort( $autosaves, $sort_revisions );
		$pruned_revisions = array_slice( $regular, $keep );
		$retained_revisions = array_merge( array_slice( $regular, 0, $keep ), $autosaves );
		usort( $retained_revisions, $sort_revisions );
		$snapshots = array_map( array( $this, 'post_revision_snapshot' ), array_merge( $regular, $autosaves ) );
		$prune = array_map( array( $this, 'post_revision_snapshot' ), $pruned_revisions );
		$retained = array_map( array( $this, 'post_revision_snapshot' ), $retained_revisions );
		$snapshot_json = wp_json_encode( $snapshots );
		$prune_json = wp_json_encode( $prune );
		if ( ! is_string( $snapshot_json ) || strlen( $snapshot_json ) > 10485760
			|| ! is_string( $prune_json ) || strlen( $prune_json ) > 5242880 ) {
			throw new RuntimeException( 'Revision recovery package exceeds the 5 MiB safety limit.' );
		}
		$before_hash = Fingerprint::make( $snapshots );
		$after_hash = Fingerprint::make( $retained );
		$this->assert_managed_native_prewrite( $context, $before_hash );
		$rollback_payload = array(
			'post_id' => $post_id,
			'revisions' => $prune,
			'expected_after_fingerprint' => $after_hash,
		);
		$result = array(
			'post_id' => $post_id,
			'keep' => $keep,
			'before_count' => count( $snapshots ),
			'prune_count' => count( $prune ),
			'after_count' => count( $retained ),
			'_current_fingerprint' => $before_hash,
			'_rollback' => array( 'action' => 'post.revisions_restore', 'payload' => $rollback_payload ),
		);
		if ( ! $prune ) {
			$result['pruned'] = 0;
			$result['readback_verified'] = true;
			return $result;
		}
		if ( ! empty( $context['dry_run'] ) ) {
			$result['would_prune_revision_ids'] = array_map(
				static function ( array $snapshot ): int {
					return (int) ( $snapshot['post']['ID'] ?? 0 );
				},
				$prune
			);
			return $result;
		}
		$deleted = array();
		try {
			foreach ( $prune as $snapshot ) {
				$revision_id = (int) ( $snapshot['post']['ID'] ?? 0 );
				if ( $revision_id <= 0 ) {
					throw new RuntimeException( 'Revision recovery snapshot has no exact source revision ID.' );
				}
				if ( ! wp_delete_post_revision( $revision_id ) || wp_get_post_revision( $revision_id ) ) {
					throw new RuntimeException( 'A selected revision could not be deleted and verified.' );
				}
				$deleted[] = $snapshot;
			}
		} catch ( \Throwable $error ) {
			$this->restore_revision_snapshots( $post_id, $deleted );
			throw new RuntimeException( 'Revision pruning failed; previously deleted revisions were restored where possible.' );
		}
		$observed = array_values( wp_get_post_revisions( $post_id ) );
		usort( $observed, static function ( \WP_Post $left, \WP_Post $right ): int {
			$date = strcmp( $right->post_date_gmt, $left->post_date_gmt );
			return 0 !== $date ? $date : ( (int) $right->ID <=> (int) $left->ID );
		} );
		$observed_snapshots = array_map( array( $this, 'post_revision_snapshot' ), $observed );
		if ( Fingerprint::make( $observed_snapshots ) !== $after_hash ) {
			$this->restore_revision_snapshots( $post_id, $deleted );
			throw new RuntimeException( 'Revision pruning readback differed from the retained revision set; recovery was attempted.' );
		}
		$result['pruned'] = count( $deleted );
		$result['readback_verified'] = true;
		$result['_rollback']['payload']['revisions'] = $deleted;
		return $result;
	}

	/**
	 * Restore a verified revision before-image through Connector rollback.
	 *
	 * @param array $payload Post ID and saved revision records.
	 * @param array $context Execution context.
	 * @return array Restore result.
	 * @throws RuntimeException If the current revision set changed or restoration fails.
	 */
	public function post_revisions_restore( array $payload, array $context ): array {
		if ( empty( $context['rollback_mode'] )
			|| array_diff( array_keys( $payload ), array( 'post_id', 'revisions', 'expected_after_fingerprint' ) )
			|| ! is_array( $payload['revisions'] ?? null ) || count( $payload['revisions'] ) > 100 ) {
			throw new RuntimeException( 'post.revisions_restore is available only through a bounded Connector rollback.' );
		}
		$post_id = Input::positive_id( $payload['post_id'] ?? null );
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || ! current_user_can( 'edit_post', $post_id ) ) {
			throw new RuntimeException( 'Revision parent post is missing or not editable.' );
		}
		$current = array_values( wp_get_post_revisions( $post_id ) );
		usort( $current, static function ( \WP_Post $left, \WP_Post $right ): int {
			$date = strcmp( $right->post_date_gmt, $left->post_date_gmt );
			return 0 !== $date ? $date : ( (int) $right->ID <=> (int) $left->ID );
		} );
		$current_snapshots = array_map( array( $this, 'post_revision_snapshot' ), $current );
		$expected = $payload['expected_after_fingerprint'] ?? null;
		if ( ! is_string( $expected ) || ! hash_equals( Fingerprint::make( $current_snapshots ), $expected )
			|| strlen( (string) wp_json_encode( $payload['revisions'] ) ) > 5242880 ) {
			throw new RuntimeException( 'Current revision set or stored recovery package changed; restore refused.' );
		}
		if ( ! empty( $context['dry_run'] ) ) {
			return array( 'would_restore' => count( $payload['revisions'] ), 'readback_verified' => false );
		}
		$restored = $this->restore_revision_snapshots( $post_id, $payload['revisions'] );
		return array( 'restored' => count( $restored ), 'revision_ids' => $restored, 'readback_verified' => true );
	}

	/**
	 * Capture one revision and its registered revision metadata.
	 *
	 * @param \WP_Post $revision Revision object.
	 * @return array Revision snapshot.
	 * @throws RuntimeException If the revision does not belong to a real parent post.
	 */
	private function post_revision_snapshot( \WP_Post $revision ): array {
		if ( 'revision' !== $revision->post_type || (int) $revision->post_parent <= 0 ) {
			throw new RuntimeException( 'Revision snapshot target is invalid.' );
		}
		$fields = array(
			'post_author', 'post_date', 'post_date_gmt', 'post_content', 'post_title',
			'post_excerpt', 'post_status', 'post_name', 'post_modified', 'post_modified_gmt',
			'post_parent', 'guid', 'menu_order', 'post_type', 'post_mime_type',
			'comment_status', 'ping_status', 'post_password', 'to_ping', 'pinged', 'post_content_filtered',
		);
		$post = array( 'ID' => (int) $revision->ID );
		foreach ( $fields as $field ) {
			$post[ $field ] = $revision->{$field};
		}
		$parent = get_post( (int) $revision->post_parent );
		$meta = array();
		if ( $parent instanceof \WP_Post && function_exists( 'wp_post_revision_meta_keys' ) ) {
			foreach ( wp_post_revision_meta_keys( $parent->post_type ) as $key ) {
				$values = get_post_meta( (int) $revision->ID, $key, false );
				if ( $values ) {
					$meta[ $key ] = $values;
				}
			}
		}
		return array( 'post' => $post, 'meta' => $meta );
	}

	/**
	 * Recreate saved revision posts and their registered revision metadata.
	 *
	 * @param int   $post_id Parent post ID.
	 * @param array $snapshots Saved revision records.
	 * @return array Restored revision IDs.
	 * @throws RuntimeException If a revision cannot be recreated and verified.
	 */
	private function restore_revision_snapshots( int $post_id, array $snapshots ): array {
		$created = array();
		try {
			foreach ( $snapshots as $snapshot ) {
				$post = isset( $snapshot['post'] ) && is_array( $snapshot['post'] ) ? $snapshot['post'] : array();
				$meta = isset( $snapshot['meta'] ) && is_array( $snapshot['meta'] ) ? $snapshot['meta'] : array();
				if ( (int) ( $post['post_parent'] ?? 0 ) !== $post_id || 'revision' !== ( $post['post_type'] ?? null ) ) {
					throw new RuntimeException( 'Stored revision does not match the expected parent post.' );
				}
				unset( $post['ID'] );
				$post['post_parent'] = $post_id;
				$new_id = wp_insert_post( $post, true );
				if ( is_wp_error( $new_id ) || ! is_int( $new_id ) || $new_id <= 0 ) {
					throw new RuntimeException( 'WordPress could not recreate a deleted revision.' );
				}
				$created[] = $new_id;
				foreach ( $meta as $key => $values ) {
					if ( ! is_string( $key ) || ! is_array( $values ) ) {
						throw new RuntimeException( 'Stored revision metadata is malformed.' );
					}
					delete_post_meta( $new_id, $key );
					foreach ( $values as $value ) {
						add_post_meta( $new_id, $key, $value );
					}
				}
				$readback = wp_get_post_revision( $new_id );
				if ( ! $readback instanceof \WP_Post ) {
					throw new RuntimeException( 'Restored revision could not be read back.' );
				}
				$observed = $this->post_revision_snapshot( $readback );
				$expected_post = $snapshot['post'];
				unset( $expected_post['ID'] );
				unset( $observed['post']['ID'] );
				if ( $observed['post'] !== $expected_post || $observed['meta'] !== $meta ) {
					throw new RuntimeException( 'Restored revision content or metadata failed readback.' );
				}
			}
		} catch ( \Throwable $error ) {
			foreach ( $created as $revision_id ) {
				wp_delete_post_revision( $revision_id );
			}
			throw new RuntimeException( 'Revision restore failed; partially recreated revisions were removed.' );
		}
		return $created;
	}

	/**
	 * Handle the post restore revision connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function post_restore_revision( array $payload, array $context ): array {
		try {
			$revision_id = Input::positive_id( $payload['revision_id'] ?? null );
		} catch ( RuntimeException $error ) {
			throw new RuntimeException( 'Revision not found.' );
		}
		$revision = wp_get_post_revision( $revision_id );
		if ( ! $revision ) {
			throw new RuntimeException( 'Revision not found.' );
		}
		$post = get_post( (int) $revision->post_parent );
		if ( ! $post instanceof \WP_Post ) {
			throw new RuntimeException( 'Revision parent not found.' );
		}
		$before = $this->post_snapshot( $post );
		$result = array(
			'before'               => $before,
			'revision'             => $this->post_snapshot( $revision ),
			'_current_fingerprint' => Fingerprint::make( $before ),
		);
		if ( ! empty( $context['dry_run'] ) ) {
			return $result;
		}
		$restored = wp_restore_post_revision( $revision_id );
		if ( ! $restored ) {
			throw new RuntimeException( 'Could not restore revision.' );
		}
		$result['after']     = $this->post_snapshot( get_post( (int) $post->ID ) );
		$result['_rollback'] = array(
			'action'  => 'post.update',
			'payload' => $this->post_rollback_payload( $before ),
		);
		return $result;
	}

	/**
	 * Handle the meta get connector action.
	 *
	 * @param array $payload Request parameters.
	 *
	 * @return array Result of this operation.
	 */
	public function meta_get( array $payload ): array {
		list( $type, $id, $key ) = $this->meta_target( $payload );
		Policy::assertMetaKeyAllowed( $key );
		return array( 'value' => get_metadata( $type, $id, $key, true ) );
	}

	/**
	 * Handle the meta update connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function meta_update( array $payload, array $context ): array {
		list( $type, $id, $key ) = $this->meta_target( $payload );
		Policy::assertMetaKeyAllowed( $key );
		$before = get_metadata( $type, $id, $key, true );
		$after  = array_key_exists( 'value', $payload ) ? $payload['value'] : null;
		$result = array(
			'before'               => $before,
			'after'                => $after,
			'_current_fingerprint' => Fingerprint::make( $before ),
		);
		if ( ! empty( $context['dry_run'] ) ) {
			return $result;
		}
		if ( false === update_metadata( $type, $id, $key, $after ) ) {
			$current = get_metadata( $type, $id, $key, true );
			if ( $current !== $after ) {
				throw new RuntimeException( 'Metadata update failed.' );
			}
		}
		$result['_rollback'] = array(
			'action'  => 'meta.update',
			'payload' => array(
				'object_type' => $type,
				'object_id'   => $id,
				'key'         => $key,
				'value'       => $before,
			),
		);
		return $result;
	}

	/**
	 * Handle the meta delete connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 */
	public function meta_delete( array $payload, array $context ): array {
		list( $type, $id, $key ) = $this->meta_target( $payload );
		Policy::assertMetaKeyAllowed( $key );
		$before = get_metadata( $type, $id, $key, true );
		$result = array(
			'before'               => $before,
			'_current_fingerprint' => Fingerprint::make( $before ),
		);
		if ( ! empty( $context['dry_run'] ) ) {
			return $result;
		}
		delete_metadata( $type, $id, $key );
		$result['_rollback'] = array(
			'action'  => 'meta.update',
			'payload' => array(
				'object_type' => $type,
				'object_id'   => $id,
				'key'         => $key,
				'value'       => $before,
			),
		);
		return $result;
	}

	/**
	 * Handle the term list connector action.
	 *
	 * @param array $payload Request parameters.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function term_list( array $payload ): array {
		$taxonomy = isset( $payload['taxonomy'] ) ? sanitize_key( (string) $payload['taxonomy'] ) : 'category';
		if ( ! taxonomy_exists( $taxonomy ) ) {
			throw new RuntimeException( 'Unknown taxonomy.' );
		}
		$taxonomy_object = get_taxonomy( $taxonomy );
		if ( Policy::publicRepositoryContext() && ( ! $taxonomy_object || ! $taxonomy_object->public ) ) {
			throw new RuntimeException( 'Non-public taxonomies cannot be exported in public-repository mode.' );
		}
		$args  = array(
			'taxonomy'   => $taxonomy,
			'hide_empty' => Input::bool( $payload, 'hide_empty' ),
			'number'     => isset( $payload['per_page'] ) ? max( 1, min( 200, (int) $payload['per_page'] ) ) : 100,
			'offset'     => isset( $payload['offset'] ) ? max( 0, (int) $payload['offset'] ) : 0,
			'search'     => isset( $payload['search'] ) ? sanitize_text_field( (string) $payload['search'] ) : '',
		);
		$terms = get_terms( $args );
		if ( is_wp_error( $terms ) ) {
			throw new RuntimeException( 'WordPress term listing failed.' );
		}
		return array( 'terms' => array_map( array( $this, 'term_snapshot' ), $terms ) );
	}

	/**
	 * Handle the term get connector action.
	 *
	 * @param array $payload Request parameters.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function term_get( array $payload ): array {
		$taxonomy        = isset( $payload['taxonomy'] ) ? sanitize_key( (string) $payload['taxonomy'] ) : '';
		$term            = $this->require_term( $payload, $taxonomy );
		$taxonomy_object = get_taxonomy( (string) $term->taxonomy );
		if ( Policy::publicRepositoryContext() && ( ! $taxonomy_object || ! $taxonomy_object->public ) ) {
			throw new RuntimeException( 'Non-public taxonomies cannot be exported in public-repository mode.' );
		}
		$snapshot = $this->term_snapshot( $term );
		return array(
			'term'        => $snapshot,
			'fingerprint' => Fingerprint::make( $snapshot ),
		);
	}

	/**
	 * Handle the term create connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function term_create( array $payload, array $context ): array {
		$taxonomy = isset( $payload['taxonomy'] ) ? sanitize_key( (string) $payload['taxonomy'] ) : '';
		$name     = isset( $payload['name'] ) ? sanitize_text_field( (string) $payload['name'] ) : '';
		if ( ! taxonomy_exists( $taxonomy ) || '' === $name ) {
			throw new RuntimeException( 'taxonomy and name are required.' );
		}
		$args = array();
		foreach ( array( 'slug', 'description' ) as $field ) {
			if ( isset( $payload[ $field ] ) ) {
				$args[ $field ] = 'slug' === $field ? sanitize_title( (string) $payload[ $field ] ) : sanitize_textarea_field( (string) $payload[ $field ] );
			}
		}
		if ( isset( $payload['parent'] ) ) {
			$args['parent'] = $this->term_parent_id( $payload['parent'] );
		}
		if ( ! empty( $context['dry_run'] ) ) {
			return array(
				'would_create'         => array(
					'taxonomy' => $taxonomy,
					'name'     => $name,
					'args'     => $args,
				),
				'_current_fingerprint' => Fingerprint::make(
					array(
						'new'      => true,
						'taxonomy' => $taxonomy,
					)
				),
			);
		}
		$created = wp_insert_term( $name, $taxonomy, $args );
		if ( is_wp_error( $created ) ) {
			throw new RuntimeException( 'WordPress term creation failed.' );
		}
		$id = (int) $created['term_id'];
		return array(
			'term'      => $this->term_snapshot( get_term( $id, $taxonomy ) ),
			'_rollback' => array(
				'action'  => 'term.delete',
				'payload' => array(
					'taxonomy' => $taxonomy,
					'id'       => $id,
				),
			),
		);
	}

	/**
	 * Handle the term update connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function term_update( array $payload, array $context ): array {
		$taxonomy = isset( $payload['taxonomy'] ) ? sanitize_key( (string) $payload['taxonomy'] ) : '';
		$term     = $this->require_term( $payload, $taxonomy );
		$id       = (int) $term->term_id;
		$before   = $this->term_snapshot( $term );
		$args     = array();
		if ( isset( $payload['name'] ) ) {
			$args['name'] = sanitize_text_field( (string) $payload['name'] );
		}
		if ( isset( $payload['slug'] ) ) {
			$args['slug'] = sanitize_title( (string) $payload['slug'] );
		}
		if ( isset( $payload['description'] ) ) {
			$args['description'] = sanitize_textarea_field( (string) $payload['description'] );
		}
		if ( isset( $payload['parent'] ) ) {
			$args['parent'] = $this->term_parent_id( $payload['parent'] );
		}
		$result = array(
			'before'               => $before,
			'changes'              => $args,
			'_current_fingerprint' => Fingerprint::make( $before ),
		);
		if ( ! empty( $context['dry_run'] ) ) {
			return $result;
		}
		$updated = wp_update_term( $id, $taxonomy, $args );
		if ( is_wp_error( $updated ) ) {
			throw new RuntimeException( 'WordPress term update failed.' );
		}
		$result['after']     = $this->term_snapshot( get_term( $id, $taxonomy ) );
		$result['_rollback'] = array(
			'action'  => 'term.update',
			'payload' => array_merge(
				array(
					'taxonomy' => $taxonomy,
					'id'       => $id,
				),
				$before
			),
		);
		return $result;
	}

	/**
	 * Handle the term delete connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	/**
	 * Delete a term after moving every assigned object to another term.
	 *
	 * @param array $payload Taxonomy term and optional reassignment target.
	 * @param array $context Execution context.
	 * @return array Deletion result and recovery package.
	 * @throws RuntimeException If content cannot be moved and verified safely.
	 */
	public function term_delete( array $payload, array $context ): array {
		if ( array_diff( array_keys( $payload ), array( 'taxonomy', 'id', 'slug', 'name', 'reassign_to' ) ) ) {
			throw new RuntimeException( 'term.delete contains unsupported fields.' );
		}
		$taxonomy = isset( $payload['taxonomy'] ) ? sanitize_key( (string) $payload['taxonomy'] ) : '';
		$term = $this->require_term( $payload, $taxonomy );
		$id = (int) $term->term_id;
		$before = $this->term_snapshot( $term );
		$tax = get_taxonomy( $taxonomy );
		if ( ! $tax || ! current_user_can( $tax->cap->delete_terms ) ) {
			throw new RuntimeException( 'Current user cannot delete terms in this taxonomy.' );
		}
		$objects = get_objects_in_term( $id, $taxonomy );
		if ( is_wp_error( $objects ) || ! is_array( $objects ) || count( $objects ) > 1000 ) {
			throw new RuntimeException( 'Term content inventory failed or exceeds the 1,000-object safety limit.' );
		}
		$replacement_id = 0;
		if ( $objects ) {
			try {
				$replacement_id = Input::positive_id( $payload['reassign_to'] ?? null );
			} catch ( RuntimeException $error ) {
				throw new RuntimeException( 'Assigned content requires an explicit reassign_to term ID.' );
			}
			$replacement = get_term( $replacement_id, $taxonomy );
			if ( $replacement_id === $id || ! $replacement instanceof \WP_Term
				|| $replacement_id !== (int) $replacement->term_id || $replacement->taxonomy !== $taxonomy
				|| ! current_user_can( $tax->cap->assign_terms ) ) {
				throw new RuntimeException( 'reassign_to must be another existing term in the same taxonomy and assignable by the current user.' );
			}
		} elseif ( isset( $payload['reassign_to'] ) ) {
			try {
				$replacement_id = Input::positive_id( $payload['reassign_to'] );
			} catch ( RuntimeException $error ) {
				throw new RuntimeException( 'reassign_to must be a positive term ID.' );
			}
			$replacement = get_term( $replacement_id, $taxonomy );
			if ( $replacement_id === $id || ! $replacement instanceof \WP_Term || $replacement->taxonomy !== $taxonomy ) {
				throw new RuntimeException( 'reassign_to must be another term in the same taxonomy.' );
			}
		}
		$assignments_before = array();
		$assignments_after = array();
		foreach ( array_values( array_unique( array_map( 'intval', $objects ) ) ) as $object_id ) {
			$object = $object_id > 0 ? get_post( $object_id ) : null;
			if ( ! $object instanceof \WP_Post || ! is_object_in_taxonomy( $object->post_type, $taxonomy ) ) {
				throw new RuntimeException( 'Term content inventory contains an invalid or unsupported object.' );
			}
			$assigned = wp_get_object_terms( $object_id, $taxonomy, array( 'fields' => 'ids' ) );
			if ( is_wp_error( $assigned ) || ! is_array( $assigned ) ) {
				throw new RuntimeException( 'Existing object term assignments could not be read.' );
			}
			$original = $this->term_assignment_ids( $assigned );
			if ( ! in_array( $id, $original, true ) ) {
				throw new RuntimeException( 'Term content inventory changed during preflight.' );
			}
			$next = array_values( array_unique( array_merge( array_values( array_diff( $original, array( $id ) ) ), $replacement_id > 0 ? array( $replacement_id ) : array() ) ) );
			sort( $next );
			$assignments_before[] = array( 'object_id' => $object_id, 'terms' => $original );
			$assignments_after[] = array( 'object_id' => $object_id, 'terms' => $next );
		}
		$before_state = array( 'term' => $before, 'assignments' => $assignments_before );
		$after_state = array( 'term_deleted' => array( 'id' => $id, 'taxonomy' => $taxonomy ), 'assignments' => $assignments_after );
		$this->assert_managed_native_prewrite( $context, Fingerprint::make( $before_state ) );
		$rollback_payload = array(
			'term' => $before,
			'assignments_before' => $assignments_before,
			'assignments_after' => $assignments_after,
			'expected_fingerprint' => Fingerprint::make( $after_state ),
		);
		$rollback_json = wp_json_encode( $rollback_payload );
		if ( ! is_string( $rollback_json ) || strlen( $rollback_json ) > 5242880 ) {
			throw new RuntimeException( 'Term recovery package exceeds the 5 MiB safety limit.' );
		}
		$result = array(
			'before' => $before_state,
			'after' => $after_state,
			'_current_fingerprint' => Fingerprint::make( $before_state ),
			'reassigned_objects' => count( $assignments_before ),
			'reassign_to' => $replacement_id > 0 ? $replacement_id : null,
			'_rollback' => array( 'action' => 'term.delete_restore', 'payload' => $rollback_payload ),
		);
		if ( ! empty( $context['dry_run'] ) ) {
			return $result;
		}
		$changed = array();
		try {
			foreach ( $assignments_after as $assignment ) {
				$changed[] = $assignment;
				$assigned = wp_set_object_terms( $assignment['object_id'], $assignment['terms'], $taxonomy, false );
				if ( is_wp_error( $assigned ) ) {
					throw new RuntimeException( 'WordPress could not reassign all objects from the term.' );
				}
				$readback = wp_get_object_terms( $assignment['object_id'], $taxonomy, array( 'fields' => 'ids' ) );
				if ( is_wp_error( $readback ) || $this->term_assignment_ids( $readback ) !== $assignment['terms'] ) {
					throw new RuntimeException( 'Term content reassignment readback failed.' );
				}
			}
			$deleted = wp_delete_term( $id, $taxonomy );
			if ( true !== $deleted || get_term( $id, $taxonomy ) instanceof \WP_Term ) {
				throw new RuntimeException( 'WordPress could not delete and verify the emptied taxonomy term.' );
			}
		} catch ( \Throwable $error ) {
			$compensated = true;
			foreach ( array_reverse( $changed ) as $assignment ) {
				$original = array_values( array_filter( $assignments_before, static function ( array $row ) use ( $assignment ): bool {
					return $row['object_id'] === $assignment['object_id'];
				} ) );
				if ( ! $original ) {
					$compensated = false;
					continue;
				}
				$restored = wp_set_object_terms( $assignment['object_id'], $original[0]['terms'], $taxonomy, false );
				$readback = wp_get_object_terms( $assignment['object_id'], $taxonomy, array( 'fields' => 'ids' ) );
				if ( is_wp_error( $restored ) || is_wp_error( $readback ) || $this->term_assignment_ids( $readback ) !== $original[0]['terms'] ) {
					$compensated = false;
				}
			}
			if ( ! $compensated ) {
				throw new RuntimeException( 'Term deletion failed and one or more original object assignments could not be restored; manual reconciliation is required.' );
			}
			throw new RuntimeException( 'Term deletion failed; previous object assignments were restored.' );
		}
		$result['readback_verified'] = true;
		return $result;
	}

	/**
	 * Handle the term assign connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function term_assign( array $payload, array $context ): array {
		try {
			$object_id = Input::positive_id( $payload['object_id'] ?? null );
		} catch ( RuntimeException $error ) {
			throw new RuntimeException( 'object_id and valid taxonomy are required.' );
		}
		$taxonomy = isset( $payload['taxonomy'] ) ? sanitize_key( (string) $payload['taxonomy'] ) : '';
		if ( ! array_key_exists( 'terms', $payload ) || ! is_array( $payload['terms'] ) ) {
			throw new RuntimeException( 'terms must be an array of positive term IDs.' );
		}
		$terms  = $payload['terms'];
		$append = Input::bool( $payload, 'append' );
		if ( ! taxonomy_exists( $taxonomy ) ) {
			throw new RuntimeException( 'object_id and valid taxonomy are required.' );
		}
		$term_ids = array();
		foreach ( $terms as $key => $term_id ) {
			try {
				$term_ids[ $key ] = Input::positive_id( $term_id );
			} catch ( RuntimeException $error ) {
				throw new RuntimeException( 'terms must contain positive term IDs.' );
			}
		}
		$managed = ! empty( $context['management_execution'] ) || ! empty( $context['management_rollback'] );
		if ( $managed ) {
			$this->require_managed_term_assignment_target( $object_id, $taxonomy, $term_ids );
		}
		$before = wp_get_object_terms( $object_id, $taxonomy, array( 'fields' => 'ids' ) );
		if ( ! is_array( $before ) ) {
			throw new RuntimeException( 'WordPress term assignment lookup failed.' );
		}
		$canonical_before = $this->term_assignment_ids( $before );
		$expected_hash    = Fingerprint::make( $canonical_before );
		$this->assert_managed_native_prewrite( $context, $expected_hash );
		if ( ! empty( $context['rollback_mode'] ) &&
			( ! is_string( $payload['_expected_assignment_fingerprint'] ?? null ) ||
				! hash_equals( $expected_hash, $payload['_expected_assignment_fingerprint'] ) )
		) {
			throw new RuntimeException( 'WordPress term assignment rollback state changed.' );
		}
		$result          = array(
			'before'               => $before,
			'after'                => $append ? array_values( array_unique( array_merge( $before, $term_ids ) ) ) : $term_ids,
			'_current_fingerprint' => $managed ? $expected_hash : Fingerprint::make( $before ),
		);
		$canonical_after = $this->term_assignment_ids( $result['after'] );
		$after_hash      = Fingerprint::make( $canonical_after );
		$rollback        = array(
			'action'  => 'term.assign',
			'payload' => array(
				'object_id'                        => $object_id,
				'taxonomy'                         => $taxonomy,
				'terms'                            => $canonical_before,
				'append'                           => false,
				'_expected_assignment_fingerprint' => $after_hash,
				'_expected_restored_assignment_fingerprint' => $expected_hash,
			),
		);
		if ( $managed && ! empty( $context['rollback_mode'] ) &&
			( ! is_string( $payload['_expected_restored_assignment_fingerprint'] ?? null ) ||
				! hash_equals( $after_hash, $payload['_expected_restored_assignment_fingerprint'] ) )
		) {
			throw new RuntimeException( 'WordPress term assignment rollback state changed.' );
		}
		if ( $managed ) {
			$this->require_managed_term_assignment_target( $object_id, $taxonomy, $canonical_before );
			$result['_rollback'] = $rollback;
		}
		if ( ! empty( $context['dry_run'] ) ) {
			return $result;
		}
		$preflight = wp_get_object_terms( $object_id, $taxonomy, array( 'fields' => 'ids' ) );
		if ( ! $this->term_assignment_matches( $preflight, $canonical_before ) ) {
			throw new RuntimeException( 'WordPress term assignment preflight state changed.' );
		}
		$assigned = wp_set_object_terms( $object_id, $term_ids, $taxonomy, $append );
		$observed = wp_get_object_terms( $object_id, $taxonomy, array( 'fields' => 'ids' ) );
		if ( is_wp_error( $assigned ) && $this->term_assignment_matches( $observed, $canonical_before ) ) {
			throw new RuntimeException( 'WordPress term assignment failed.' );
		}
		if ( ! is_array( $assigned ) || ! $this->term_assignment_matches( $observed, $canonical_after ) ) {
			throw new RuntimeException( 'WordPress term assignment outcome is unknown; persisted terms could not be independently verified.' );
		}
		$result['readback_verified'] = true;
		$result['_rollback']         = $rollback;
		if ( ! empty( $context['rollback_mode'] ) ) {
			$result['restored'] = true;
		}
		return $result;
	}

	/**
	 * Bind native managed writes to the Runner's final preview, not a later state.
	 *
	 * @param array  $context Authorized execution context.
	 * @param string $observed Fresh native state fingerprint.
	 * @throws RuntimeException When the state changed after preflight.
	 */
	private function assert_managed_native_prewrite( array $context, string $observed ): void {
		if ( empty( $context['dry_run'] ) && empty( $context['rollback_mode'] )
			&& ( ! empty( $context['management_execution'] ) || isset( $context['expected_prewrite_fingerprint'] ) )
			&& ( ! is_string( $context['expected_prewrite_fingerprint'] ?? null )
				|| ! hash_equals( $context['expected_prewrite_fingerprint'], $observed ) )
		) {
			throw new RuntimeException( 'WordPress native management pre-write state changed.' );
		}
	}

	/**
	 * Bound managed assignment to editable posts and existing built-in terms.
	 *
	 * @param int    $object_id Exact post ID.
	 * @param string $taxonomy Registered taxonomy.
	 * @param array  $term_ids Exact validated terms.
	 * @throws RuntimeException When the site principal or target cannot be verified.
	 */
	private function require_managed_term_assignment_target( int $object_id, string $taxonomy, array $term_ids ): void {
		$post       = get_post( $object_id );
		$descriptor = get_taxonomy( $taxonomy );
		if ( ! in_array( $taxonomy, array( 'category', 'post_tag' ), true ) ||
			! $post instanceof \WP_Post || $object_id !== (int) $post->ID ||
			! is_object_in_taxonomy( $post->post_type, $taxonomy ) ||
			! is_string( $descriptor->cap->assign_terms ?? null ) ||
			! current_user_can( 'edit_post', $object_id ) ||
			! current_user_can( $descriptor->cap->assign_terms )
		) {
			throw new RuntimeException( 'WordPress term assignment target is not authorized.' );
		}
		foreach ( $term_ids as $id ) {
			$term = get_term( $id, $taxonomy );
			if ( ! $term instanceof \WP_Term || $id !== (int) $term->term_id || $taxonomy !== $term->taxonomy ) {
				throw new RuntimeException( 'WordPress term assignment target is not authorized.' );
			}
		}
	}

	/**
	 * Normalize an assignment set to a stable list of exact native term IDs.
	 *
	 * @param array $ids Term IDs supplied by WordPress or the validated request.
	 * @return array
	 * @throws RuntimeException When a term identifier is invalid.
	 */
	private function term_assignment_ids( array $ids ): array {
		$normalized = array();
		foreach ( $ids as $id ) {
			$normalized[] = Input::positive_id( $id );
		}
		$normalized = array_values( array_unique( $normalized ) );
		sort( $normalized, SORT_NUMERIC );
		return $normalized;
	}

	/**
	 * Compare a newly read provider assignment with the bound expected set.
	 *
	 * @param mixed $observed Provider response.
	 * @param array $expected Canonical expected term IDs.
	 * @return bool
	 */
	private function term_assignment_matches( $observed, array $expected ): bool {
		if ( ! is_array( $observed ) ) {
			return false;
		}
		try {
			return $expected === $this->term_assignment_ids( $observed );
		} catch ( RuntimeException $error ) {
			return false;
		}
	}

	/**
	 * Handle the menu list connector action.
	 *
	 * @return array Result of this operation.
	 */
	public function menu_list(): array {
		$menus = array();
		foreach ( wp_get_nav_menus() as $menu ) {
			$menus[] = array(
				'term_id' => (int) $menu->term_id,
				'name'    => (string) $menu->name,
				'slug'    => (string) $menu->slug,
				'count'   => (int) $menu->count,
			);
		}
		return array(
			'menus'                => $menus,
			'locations'            => get_nav_menu_locations(),
			'registered_locations' => get_registered_nav_menus(),
		);
	}

	/**
	 * Handle the menu get connector action.
	 *
	 * @param array $payload Request parameters.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function menu_get( array $payload ): array {
		$menu_ids = array();
		foreach ( array( 'id', 'menu_id' ) as $key ) {
			if ( ! array_key_exists( $key, $payload ) ) {
				continue;
			}
			try {
				$menu_ids[ $key ] = Input::positive_id( $payload[ $key ] );
			} catch ( RuntimeException $error ) {
				if ( 'id' === $key ) {
					throw new RuntimeException( 'Invalid input: id must be a positive integer.' );
				}
				throw new RuntimeException( 'Invalid input: menu_id must be a positive integer.' );
			}
		}
		if ( isset( $menu_ids['id'], $menu_ids['menu_id'] ) && $menu_ids['id'] !== $menu_ids['menu_id'] ) {
			throw new RuntimeException( 'Invalid input: id and menu_id must identify the same menu.' );
		}
		if ( ! empty( $menu_ids ) ) {
			$menu = $this->require_exact_menu( $menu_ids['id'] ?? $menu_ids['menu_id'] );
		} else {
			$menu = wp_get_nav_menu_object( $payload['name'] ?? 0 );
		}
		if ( ! $menu ) {
			throw new RuntimeException( 'Menu not found.' );
		}
		$items = array();
		foreach ( (array) wp_get_nav_menu_items( $menu->term_id ) as $item ) {
			$items[] = array(
				'ID'               => (int) $item->ID,
				'title'            => (string) $item->title,
				'url'              => (string) $item->url,
				'menu_item_parent' => (int) $item->menu_item_parent,
				'object'           => (string) $item->object,
				'object_id'        => (int) $item->object_id,
				'type'             => (string) $item->type,
				'target'           => (string) $item->target,
				'classes'          => array_values( array_filter( (array) $item->classes ) ),
				'description'      => (string) $item->description,
			);
		}
		return array(
			'menu'  => array(
				'term_id' => (int) $menu->term_id,
				'name'    => (string) $menu->name,
				'slug'    => (string) $menu->slug,
			),
			'items' => $items,
		);
	}

	/**
	 * Handle the menu create connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function menu_create( array $payload, array $context ): array {
		$name = isset( $payload['name'] ) ? sanitize_text_field( (string) $payload['name'] ) : '';
		if ( '' === $name ) {
			throw new RuntimeException( 'name is required.' );
		}
		if ( ! empty( $context['dry_run'] ) ) {
			return array(
				'would_create'         => $name,
				'_current_fingerprint' => Fingerprint::make( array( 'new_menu' => $name ) ),
			);
		}
		$id = wp_create_nav_menu( $name );
		if ( is_wp_error( $id ) || ! is_int( $id ) || $id <= 0 ) {
			throw new RuntimeException( 'WordPress menu creation failed.' );
		}
		return array(
			'menu_id'   => (int) $id,
			'_rollback' => array(
				'action'  => 'menu.delete',
				'payload' => array( 'id' => (int) $id ),
			),
		);
	}

	/**
	 * Handle the menu update connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function menu_update( array $payload, array $context ): array {
		$id = $this->require_menu_id( $payload );
		if ( ! empty( $context['management_execution'] ) ||
			( ! empty( $context['rollback_mode'] ) && array_key_exists( '_menu_restore', $payload ) )
		) {
			return $this->managed_menu_update( $id, $payload, $context );
		}
		$menu   = $this->require_exact_menu( $id );
		$name   = isset( $payload['name'] ) ? sanitize_text_field( (string) $payload['name'] ) : (string) $menu->name;
		$before = array(
			'id'   => $id,
			'name' => (string) $menu->name,
		);
		if ( ! empty( $context['dry_run'] ) ) {
			return array(
				'before'               => $before,
				'after'                => array(
					'id'   => $id,
					'name' => $name,
				),
				'_current_fingerprint' => Fingerprint::make( $before ),
			);
		}
		$updated = wp_update_nav_menu_object( $id, array( 'menu-name' => $name ) );
		if ( is_wp_error( $updated ) || $id !== $updated ) {
			throw new RuntimeException( 'WordPress menu update failed.' );
		}
		return array(
			'menu_id'   => (int) $updated,
			'_rollback' => array(
				'action'  => 'menu.update',
				'payload' => $before,
			),
		);
	}

	/**
	 * Read the complete bounded nav-menu term state without slug or name fallback.
	 *
	 * @param int $id Exact menu ID.
	 * @return array Native term state.
	 * @throws RuntimeException When the target or its identity cannot be verified.
	 */
	private function managed_menu_state( int $id ): array {
		$term = get_term( $id, 'nav_menu' );
		if ( ! $term instanceof \WP_Term || $id !== (int) $term->term_id ||
			'nav_menu' !== $term->taxonomy || wp_term_is_shared( $id ) ||
			! is_string( $term->name ) || '' === $term->name ||
			! is_string( $term->slug ) || '' === $term->slug ||
			! is_string( $term->description ) ||
			sanitize_text_field( $term->name ) !== $term->name ||
			sanitize_title( $term->slug ) !== $term->slug
		) {
			throw new RuntimeException( 'WordPress menu term state cannot be safely restored.' );
		}
		return array(
			'id'               => $id,
			'term_taxonomy_id' => Input::positive_id( $term->term_taxonomy_id ),
			'taxonomy'         => $term->taxonomy,
			'name'             => $term->name,
			'slug'             => $term->slug,
			'description'      => $term->description,
			'parent'           => Input::non_negative_id( $term->parent ),
			'term_group'       => Input::non_negative_id( $term->term_group ),
			'count'            => Input::non_negative_id( $term->count ),
		);
	}

	/**
	 * Reject a duplicate name or slug rather than asking WordPress to uniquify it.
	 *
	 * @param array $state Proposed native menu state.
	 * @throws RuntimeException When the requested name or slug is not available.
	 */
	private function assert_managed_menu_available( array $state ): void {
		foreach ( array( 'name', 'slug' ) as $field ) {
			$existing = get_term_by( $field, $state[ $field ], 'nav_menu' );
			if ( false !== $existing && ( ! $existing instanceof \WP_Term ||
				'nav_menu' !== $existing->taxonomy || $state['id'] !== (int) $existing->term_id )
			) {
				throw new RuntimeException( 'WordPress menu name or slug conflicts with another term.' );
			}
		}
	}

	/**
	 * Rename a known unshared term without implicit term creation or slug generation.
	 *
	 * A central rollback uses the saved original slug, not a recomputed slug.
	 * The direct legacy menu API remains unchanged.
	 *
	 * @param int   $id Exact menu ID.
	 * @param array $payload Authorized rename or internal rollback payload.
	 * @param array $context Authorized execution context.
	 * @return array Preview or readback-verified result.
	 * @throws RuntimeException When state, authorization or readback cannot be verified.
	 */
	private function managed_menu_update( int $id, array $payload, array $context ): array {
		$restoring = ! empty( $context['rollback_mode'] );
		$restore   = $payload['_menu_restore'] ?? null;
		$allowed   = $restoring ? array( 'id', 'name', '_menu_restore' ) : array( 'id', 'name' );
		if ( array_diff( array_keys( $payload ), $allowed ) || ! is_string( $payload['name'] ?? null ) ||
			! current_user_can( 'edit_theme_options' ) || ! current_user_can( 'edit_term', $id )
		) {
			throw new RuntimeException( 'WordPress menu rename target is not authorized.' );
		}
		$before = $this->managed_menu_state( $id );
		$hash   = Fingerprint::make( $before );
		$this->assert_managed_native_prewrite( $context, $hash );
		$name = $restoring ? $payload['name'] : sanitize_text_field( $payload['name'] );
		$slug = $restoring ? ( $restore['slug'] ?? null ) :
			( $name === $before['name'] ? $before['slug'] : sanitize_title( $name ) );
		if ( '' === $name || ! is_string( $slug ) || '' === $slug ||
			sanitize_text_field( $name ) !== $name || sanitize_title( $slug ) !== $slug
		) {
			throw new RuntimeException( 'WordPress menu name or slug cannot be safely restored.' );
		}
		$after         = array_merge(
			$before,
			array(
				'name' => $name,
				'slug' => $slug,
			)
		);
		$expected_hash = Fingerprint::make( $after );
		if ( $restoring && ( ! is_array( $restore ) ||
			! is_string( $restore['expected_current_fingerprint'] ?? null ) ||
			! hash_equals( $hash, $restore['expected_current_fingerprint'] ) ||
			! is_string( $restore['expected_restored_fingerprint'] ?? null ) ||
			! hash_equals( $expected_hash, $restore['expected_restored_fingerprint'] ) ) ) {
			throw new RuntimeException( 'WordPress menu rename rollback state changed.' );
		}
		$this->assert_managed_menu_available( $before );
		$this->assert_managed_menu_available( $after );
		$rollback = array(
			'action'  => 'menu.update',
			'payload' => array(
				'id'            => $id,
				'name'          => $before['name'],
				'_menu_restore' => array(
					'slug'                          => $before['slug'],
					'expected_current_fingerprint'  => $expected_hash,
					'expected_restored_fingerprint' => $hash,
				),
			),
		);
		if ( ! empty( $context['dry_run'] ) ) {
			return array(
				'before'               => $before,
				'after'                => $after,
				'_current_fingerprint' => $hash,
				'_rollback'            => $rollback,
			);
		}
		if ( ! hash_equals( $hash, Fingerprint::make( $this->managed_menu_state( $id ) ) ) ) {
			throw new RuntimeException( 'WordPress menu rename preflight state changed.' );
		}
		try {
			if ( $before !== $after ) {
				$updated = wp_update_term(
					$id,
					'nav_menu',
					wp_slash(
						array(
							'name' => $name,
							'slug' => $slug,
						)
					)
				);
				if ( is_wp_error( $updated ) || ! is_array( $updated ) ||
					array( $id, $before['term_taxonomy_id'] ) !== array( $updated['term_id'] ?? null, $updated['term_taxonomy_id'] ?? null )
				) {
					throw new RuntimeException( 'WordPress menu rename provider outcome could not be verified.' );
				}
			}
			$observed = $this->managed_menu_state( $id );
			if ( ! hash_equals( $expected_hash, Fingerprint::make( $observed ) ) ) {
				throw new RuntimeException( 'WordPress menu rename readback failed.' );
			}
		} catch ( \Throwable $error ) {
			if ( ! $restoring ) {
				$this->recover_managed_menu_failure( $id, $rollback['payload'], $context, $hash, $expected_hash );
			}
			throw new RuntimeException( 'WordPress menu rename outcome is unknown; manual review required.' );
		}
		return array(
			'menu_id'           => $id,
			'after'             => $observed,
			'readback_verified' => true,
			'_rollback'         => $rollback,
			'restored'          => $restoring,
		);
	}

	/**
	 * Compensate for a provider exception only against the exact written candidate.
	 *
	 * A third state may be a concurrent edit or hook effect and must not be replaced.
	 * This proves the bounded term state only, never reversal of arbitrary hooks.
	 *
	 * @param int    $id Exact menu ID.
	 * @param array  $payload Recorded original term identity and fingerprints.
	 * @param array  $context Authorized execution context.
	 * @param string $before Saved original state fingerprint.
	 * @param string $after Exact proposed state fingerprint.
	 * @throws RuntimeException Always reports the failed mutation, even if recovered.
	 */
	private function recover_managed_menu_failure( int $id, array $payload, array $context, string $before, string $after ): void {
		try {
			$observed = Fingerprint::make( $this->managed_menu_state( $id ) );
			if ( ! hash_equals( $before, $observed ) && hash_equals( $after, $observed ) ) {
				$this->managed_menu_update( $id, $payload, array_merge( $context, array( 'rollback_mode' => true ) ) );
				$observed = Fingerprint::make( $this->managed_menu_state( $id ) );
			}
		} catch ( \Throwable $error ) {
			throw new RuntimeException( 'WordPress menu rename outcome is unknown; manual review required.' );
		}
		if ( hash_equals( $before, $observed ) ) {
			throw new RuntimeException( 'WordPress menu rename failed; original term state independently verified.' );
		}
		throw new RuntimeException( 'WordPress menu rename outcome is unknown; manual review required.' );
	}

	/**
	 * Handle the menu delete connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function menu_delete( array $payload, array $context ): array {
		if ( array_diff( array_keys( $payload ), array( 'id', 'reassign_to' ) ) || ! current_user_can( 'edit_theme_options' ) ) {
			throw new RuntimeException( 'menu.delete accepts only id and optional reassign_to with edit_theme_options.' );
		}
		$id = $this->require_menu_id( $payload );
		$this->require_exact_menu( $id );
		$menu_state = $this->managed_menu_state( $id );
		$locations_before = get_nav_menu_locations();
		$locations_after = $locations_before;
		foreach ( $locations_after as $location => $menu_id ) {
			if ( (int) $menu_id === $id ) {
				unset( $locations_after[ $location ] );
			}
		}
		$term_payload = array(
			'taxonomy' => 'nav_menu',
			'id' => $id,
		);
		if ( array_key_exists( 'reassign_to', $payload ) ) {
			$term_payload['reassign_to'] = $payload['reassign_to'];
		}
		$preview = $this->term_delete( $term_payload, array_merge( $context, array( 'dry_run' => true ) ) );
		$before_state = array(
			'menu' => $menu_state,
			'assignments' => $preview['before']['assignments'] ?? array(),
			'locations' => $locations_before,
			'theme' => get_stylesheet(),
		);
		$this->assert_managed_native_prewrite( $context, Fingerprint::make( $before_state ) );
		$after_state = array(
			'menu_deleted' => $id,
			'assignments' => $preview['after']['assignments'] ?? array(),
			'locations' => $locations_after,
			'theme' => get_stylesheet(),
		);
		$preview_rollback = $preview['_rollback']['payload'] ?? null;
		if ( ! is_array( $preview_rollback ) ) {
			throw new RuntimeException( 'Menu deletion preview did not produce a recoverable term snapshot.' );
		}
		$menu_restore_payload = array(
			'term' => $preview_rollback['term'],
			'assignments_before' => $preview_rollback['assignments_before'],
			'assignments_after' => $preview_rollback['assignments_after'],
			'expected_fingerprint' => $preview_rollback['expected_fingerprint'],
			'menu_id' => $id,
			'locations_before' => $locations_before,
			'locations_after' => $locations_after,
			'theme' => $before_state['theme'],
		);
		if ( ! empty( $context['dry_run'] ) ) {
			return array(
				'before' => $before_state,
				'after' => $after_state,
				'_current_fingerprint' => Fingerprint::make( $before_state ),
				'_rollback' => array( 'action' => 'menu.delete_restore', 'payload' => $menu_restore_payload ),
				'would_clear_locations' => array_keys( array_diff_key( $locations_before, $locations_after ) ),
				'reassign_to' => $preview['reassign_to'] ?? null,
			);
		}
		if ( get_stylesheet() !== $before_state['theme']
			|| Fingerprint::make( get_nav_menu_locations() ) !== Fingerprint::make( $locations_before )
			|| Fingerprint::make( $this->managed_menu_state( $id ) ) !== Fingerprint::make( $menu_state ) ) {
			throw new RuntimeException( 'WordPress menu preflight state changed.' );
		}
		$term_context = array_merge( $context, array( 'expected_prewrite_fingerprint' => $preview['_current_fingerprint'] ) );
		$result = $this->term_delete( $term_payload, $term_context );
		$term_rollback = $result['_rollback']['payload'] ?? null;
		if ( ! is_array( $term_rollback ) ) {
			throw new RuntimeException( 'Menu deletion did not produce a recoverable term snapshot.' );
		}
		set_theme_mod( 'nav_menu_locations', $locations_after );
		if ( get_stylesheet() !== $before_state['theme']
			|| Fingerprint::make( get_nav_menu_locations() ) !== Fingerprint::make( $locations_after )
			|| get_term( $id, 'nav_menu' ) instanceof \WP_Term ) {
			try {
				$restored = $this->term_delete_restore( $term_rollback, array_merge( $context, array( 'rollback_mode' => true ) ) );
				$restored_id = Input::positive_id( $restored['term_id'] ?? null );
				$restore_locations = $locations_before;
				foreach ( $restore_locations as $location => $menu_id ) {
					if ( (int) $menu_id === $id ) {
						$restore_locations[ $location ] = $restored_id;
					}
				}
				set_theme_mod( 'nav_menu_locations', $restore_locations );
				if ( Fingerprint::make( get_nav_menu_locations() ) !== Fingerprint::make( $restore_locations ) ) {
					throw new RuntimeException( 'Original menu locations did not recover.' );
				}
			} catch ( \Throwable $error ) {
				throw new RuntimeException( 'Menu deletion readback failed and automatic restoration was incomplete; manual review required.' );
			}
			throw new RuntimeException( 'Menu deletion failed readback; original menu and item assignments were restored.' );
		}
		$result['deleted'] = $id;
		$result['_rollback'] = array(
			'action' => 'menu.delete_restore',
			'payload' => array_replace( $menu_restore_payload, $term_rollback ),
		);
		$result['_current_fingerprint'] = Fingerprint::make( $before_state );
		$result['readback_verified'] = true;
		$result['rollback_supported'] = true;
		return $result;
	}

	/**
	 * Handle the menu item upsert connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	/**
	 * Create, update or reorder one exact classic navigation menu item.
	 *
	 * @param array $payload Menu item fields.
	 * @param array $context Execution context.
	 * @return array Update result and rollback package.
	 * @throws RuntimeException If the menu item is invalid or cannot be verified.
	 */
	public function menu_item_upsert( array $payload, array $context ): array {
		$allowed = array( 'menu_id', 'item_id', 'object_id', 'parent', 'position', 'title', 'url', 'description', 'attr_title', 'target', 'xfn', 'status', 'type', 'object', '_restore', '_expected_current_fingerprint' );
		if ( array_diff( array_keys( $payload ), $allowed ) || ! current_user_can( 'edit_theme_options' ) ) {
			throw new RuntimeException( 'menu.item_upsert contains unsupported fields or the current user lacks edit_theme_options.' );
		}
		if ( empty( $context['rollback_mode'] ) && ( isset( $payload['_restore'] ) || isset( $payload['_expected_current_fingerprint'] ) ) ) {
			throw new RuntimeException( 'Internal menu item restore fields are not accepted in ordinary requests.' );
		}
		$menu_id = $this->require_menu_id( array( 'id' => $payload['menu_id'] ?? null ) );
		try {
			$item_id = Input::non_negative_id( $payload['item_id'] ?? 0 );
		} catch ( RuntimeException $error ) {
			throw new RuntimeException( 'item_id must be a non-negative integer.' );
		}
		$map = array(
			'title' => 'menu-item-title',
			'url' => 'menu-item-url',
			'description' => 'menu-item-description',
			'attr_title' => 'menu-item-attr-title',
			'target' => 'menu-item-target',
			'xfn' => 'menu-item-xfn',
			'status' => 'menu-item-status',
			'type' => 'menu-item-type',
			'object' => 'menu-item-object',
		);
		$args = array();
		foreach ( $map as $source => $target ) {
			if ( array_key_exists( $source, $payload ) ) {
				if ( ! is_string( $payload[ $source ] ) || ( 'status' === $source && ! in_array( $payload[ $source ], array( 'publish', 'draft' ), true ) ) ) {
					throw new RuntimeException( 'Invalid input: menu item fields require strings and status publish or draft.' );
				}
				$args[ $target ] = sanitize_text_field( $payload[ $source ] );
			}
		}
		foreach ( array( 'object_id' => 'menu-item-object-id', 'parent' => 'menu-item-parent-id', 'position' => 'menu-item-position' ) as $source => $target ) {
			if ( array_key_exists( $source, $payload ) ) {
				try {
					$args[ $target ] = Input::non_negative_id( $payload[ $source ] );
				} catch ( RuntimeException $error ) {
					throw new RuntimeException( 'object_id, parent and position must be non-negative integers.' );
				}
			}
		}
		if ( ! $args ) {
			throw new RuntimeException( 'menu.item_upsert requires at least one item field to change.' );
		}
		if ( 0 === $item_id && ( ! isset( $args['menu-item-title'], $args['menu-item-url'] ) || '' === $args['menu-item-title'] || '' === $args['menu-item-url'] ) ) {
			throw new RuntimeException( 'Creating a menu item requires a nonempty title and URL.' );
		}
		// Validate every scalar identifier and field before asking WordPress
		// to resolve the menu or inspect an existing menu item.
		$this->require_exact_menu( $menu_id );
		$before = array();
		if ( $item_id > 0 ) {
			$item = get_post( $item_id );
			$menu_ids = wp_get_object_terms( $item_id, 'nav_menu', array( 'fields' => 'ids' ) );
			if ( ! $item instanceof \WP_Post || 'nav_menu_item' !== $item->post_type
				|| is_wp_error( $menu_ids ) || ! in_array( $menu_id, array_map( 'intval', (array) $menu_ids ), true ) ) {
				throw new RuntimeException( 'The requested menu item does not belong to the exact menu.' );
			}
			$before = $this->menu_item_snapshot( $item_id );
		}
		if ( 0 === $item_id && ! isset( $args['menu-item-status'] ) ) {
			$args['menu-item-status'] = 'publish';
		}
		if ( 0 === $item_id && ! isset( $args['menu-item-position'] ) ) {
			$args['menu-item-position'] = 0;
		}
		$after = array_replace( $before, array(
			'title' => $args['menu-item-title'] ?? ( $before['title'] ?? '' ),
			'url' => $args['menu-item-url'] ?? ( $before['url'] ?? '' ),
			'description' => $args['menu-item-description'] ?? ( $before['description'] ?? '' ),
			'attr_title' => $args['menu-item-attr-title'] ?? ( $before['attr_title'] ?? '' ),
			'target' => $args['menu-item-target'] ?? ( $before['target'] ?? '' ),
			'xfn' => $args['menu-item-xfn'] ?? ( $before['xfn'] ?? '' ),
			'status' => $args['menu-item-status'] ?? ( $before['status'] ?? 'publish' ),
			'type' => $args['menu-item-type'] ?? ( $before['type'] ?? 'custom' ),
			'object' => $args['menu-item-object'] ?? ( $before['object'] ?? 'custom' ),
			'object_id' => $args['menu-item-object-id'] ?? ( $before['object_id'] ?? 0 ),
			'parent' => $args['menu-item-parent-id'] ?? ( $before['parent'] ?? 0 ),
			'position' => $args['menu-item-position'] ?? ( $before['position'] ?? 0 ),
		) );
		// Core assigns custom links their own post ID and appends zero-position items.
		if ( 'custom' === $after['type'] ) {
			$after['object']    = 'custom';
			$after['object_id'] = $item_id;
		}
		if ( 0 === $after['position'] ) {
			$items = (array) wp_get_nav_menu_items( $menu_id, array( 'post_status' => 'publish,draft', 'output' => OBJECT ) );
			$last  = end( $items );
			$after['position'] = $last && isset( $last->menu_order ) ? 1 + (int) $last->menu_order : 1;
		}
		$current_hash = $item_id > 0 ? Fingerprint::make( array( 'menu_id' => $menu_id, 'item' => $before ) ) : Fingerprint::make( array( 'menu_id' => $menu_id, 'new_item' => true ) );
		$this->assert_managed_native_prewrite( $context, $current_hash );
		$restoring = ! empty( $context['rollback_mode'] ) && Input::bool( $payload, '_restore' );
		if ( ! empty( $context['rollback_mode'] ) && ! $restoring ) {
			throw new RuntimeException( 'menu.item_upsert rollback requires its internal restore package.' );
		}
		if ( $restoring && ( ! is_string( $payload['_expected_current_fingerprint'] ?? null )
			|| ! hash_equals( $current_hash, $payload['_expected_current_fingerprint'] ) ) ) {
			throw new RuntimeException( 'Menu item update rollback state changed.' );
		}
		$rollback = $item_id > 0
			? array( 'action' => 'menu.item_upsert', 'payload' => array_merge(
				array( 'menu_id' => $menu_id, 'item_id' => $item_id, '_restore' => true, '_expected_current_fingerprint' => Fingerprint::make( array( 'menu_id' => $menu_id, 'item' => $after ) ) ),
				array(
					'title' => $before['title'], 'url' => $before['url'], 'description' => $before['description'],
					'attr_title' => $before['attr_title'], 'target' => $before['target'], 'xfn' => $before['xfn'],
					'status' => $before['status'], 'type' => $before['type'], 'object' => $before['object'],
					'object_id' => $before['object_id'], 'parent' => $before['parent'], 'position' => $before['position'],
				)
			) )
			: null;
		if ( ! empty( $context['dry_run'] ) ) {
			return array(
				'would_upsert' => array( 'menu_id' => $menu_id, 'item_id' => $item_id, 'args' => $args ),
				'before' => $before,
				'after' => $after,
				'_current_fingerprint' => $current_hash,
				'_rollback' => $rollback,
			);
		}
		foreach ( $map as $source => $target ) {
			$args[ $target ] = $after[ $source ];
		}
		foreach ( array( 'object_id' => 'menu-item-object-id', 'parent' => 'menu-item-parent-id', 'position' => 'menu-item-position' ) as $source => $target ) {
			$args[ $target ] = $after[ $source ];
		}
		if ( $item_id > 0 ) {
			$args['menu-item-classes'] = implode( ' ', (array) get_post_meta( $item_id, '_menu_item_classes', true ) );
		}
		$updated = wp_update_nav_menu_item( $menu_id, $item_id, wp_slash( $args ) );
		if ( is_wp_error( $updated ) || ! is_int( $updated ) || $updated <= 0 || ( 0 !== $item_id && $item_id !== $updated ) ) {
			throw new RuntimeException( 'WordPress menu item update failed.' );
		}
		$observed = $this->menu_item_snapshot( (int) $updated );
		if ( 'custom' === $after['type'] ) {
			$after['object'] = 'custom';
			$after['object_id'] = $updated;
		}
		$expected_hash = Fingerprint::make( array( 'menu_id' => $menu_id, 'item' => $after ) );
		if ( ! hash_equals( $expected_hash, Fingerprint::make( array( 'menu_id' => $menu_id, 'item' => $observed ) ) ) ) {
			throw new RuntimeException( 'WordPress menu item readback failed.' );
		}
		if ( 'publish' === $after['status'] && ! in_array( $updated, array_map( static fn( $menu_item ): int => (int) $menu_item->ID, (array) wp_get_nav_menu_items( $menu_id ) ), true ) ) {
			throw new RuntimeException( 'Published menu item was not visible in the menu readback.' );
		}
		if ( $item_id <= 0 ) {
			$rollback = array(
				'action' => 'menu.item_delete',
				'payload' => array(
					'menu_id' => $menu_id,
					'item_id' => (int) $updated,
					'expected_fingerprint' => Fingerprint::make( array( 'menu_id' => $menu_id, 'item_id' => (int) $updated, 'item' => $observed ) ),
				),
			);
		}
		return array(
			'item_id' => (int) $updated,
			'after' => $observed,
			'readback_verified' => true,
			'_rollback' => $rollback,
			'restored' => $restoring,
		);
	}

	/**
	 * Handle the menu location set connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function menu_location_set( array $payload, array $context ): array {
		$location = isset( $payload['location'] ) ? sanitize_key( (string) $payload['location'] ) : '';
		try {
			$menu_id = isset( $payload['menu_id'] ) ? Input::non_negative_id( $payload['menu_id'] ) : 0;
		} catch ( RuntimeException $error ) {
			throw new RuntimeException( 'menu_id must be a non-negative integer.' );
		}
		$registered = get_registered_nav_menus();
		if ( ! isset( $registered[ $location ] ) ) {
			throw new RuntimeException( 'Unknown menu location.' );
		}
		if ( 0 !== $menu_id ) {
			$this->require_exact_menu( $menu_id );
		}
		$theme            = get_stylesheet();
		$locations        = get_nav_menu_locations();
		$original_present = array_key_exists( $location, $locations );
		$original_value   = $locations[ $location ] ?? 0;
		$managed          = ! empty( $context['management_execution'] );
		$state_hash       = static fn( array $map ): string => Fingerprint::make(
			$managed ? array(
				'theme'     => $theme,
				'locations' => $map,
			) : $map
		);
		$original_hash    = $state_hash( $locations );
		$this->assert_managed_native_prewrite( $context, $original_hash );
		$restoring     = ! empty( $context['rollback_mode'] );
		$restore_state = $payload['_location_restore'] ?? null;
		if ( $restoring &&
			( ! is_array( $restore_state ) ||
				( $restore_state['theme'] ?? null ) !== $theme ||
				! is_bool( $restore_state['location_present'] ?? null ) ||
				! is_string( $restore_state['expected_current_fingerprint'] ?? null ) ||
				! hash_equals( $original_hash, $restore_state['expected_current_fingerprint'] ) ||
				! is_string( $restore_state['expected_restored_fingerprint'] ?? null )
			)
		) {
			throw new RuntimeException( 'WordPress menu location rollback state changed.' );
		}
		try {
			$before = Input::non_negative_id( $locations[ $location ] ?? 0 );
		} catch ( RuntimeException $error ) {
			throw new RuntimeException( 'Existing menu location state is malformed.' );
		}
		if ( $managed && ! current_user_can( 'edit_theme_options' ) ) {
			throw new RuntimeException( 'WordPress menu location target is not authorized.' );
		}
		$rollback_supported = true;
		if ( 0 !== $before && $menu_id !== $before ) {
			try {
				$this->require_exact_menu( $before );
			} catch ( RuntimeException $error ) {
				$rollback_supported = false;
			}
		}
		if ( $restoring && ! $restore_state['location_present'] ) {
			unset( $locations[ $location ] );
		} elseif ( $restoring ) {
			$locations[ $location ] = $restore_state['original_value'] ?? null;
		} else {
			$locations[ $location ] = $menu_id;
		}
		$target_hash = $state_hash( $locations );
		$rollback    = array(
			'action'  => 'menu.location_set',
			'payload' => array(
				'location'          => $location,
				'menu_id'           => $before,
				'_location_restore' => array(
					'theme'                         => $theme,
					'location_present'              => $original_present,
					'original_value'                => $original_value,
					'expected_current_fingerprint'  => $target_hash,
					'expected_restored_fingerprint' => $original_hash,
				),
			),
		);
		if ( ! empty( $context['dry_run'] ) ) {
			$preview = array(
				'before'               => $before,
				'after'                => $menu_id,
				'_current_fingerprint' => $original_hash,
			);
			if ( ! $rollback_supported ) {
				$preview['rollback_supported'] = false;
			} elseif ( $managed ) {
				$preview['_rollback'] = $rollback;
			}
			return $preview;
		}
		if ( $restoring &&
			( ! hash_equals( $target_hash, $restore_state['expected_restored_fingerprint'] ) ||
				( $restore_state['location_present'] && Input::non_negative_id( $locations[ $location ] ) !== $menu_id ) )
		) {
			throw new RuntimeException( 'WordPress menu location rollback state changed.' );
		}
		if ( get_stylesheet() !== $theme || ! hash_equals( $original_hash, $state_hash( get_nav_menu_locations() ) ) ) {
			throw new RuntimeException( 'WordPress menu location preflight state changed.' );
		}
		set_theme_mod( 'nav_menu_locations', $locations );
		if ( get_stylesheet() !== $theme || ! hash_equals( $target_hash, $state_hash( get_nav_menu_locations() ) ) ) {
			throw new RuntimeException( 'WordPress menu location readback failed.' );
		}
		if ( ! $rollback_supported ) {
			return array(
				'location'           => $location,
				'menu_id'            => $menu_id,
				'rollback_supported' => false,
			);
		}
		return array(
			'location'          => $location,
			'menu_id'           => $menu_id,
			'readback_verified' => true,
			'_rollback'         => $rollback,
			'restored'          => $restoring,
		);
	}

	/**
	 * Handle the option get connector action.
	 *
	 * @param array $payload Request parameters.
	 *
	 * @return array Result of this operation.
	 */
	public function option_get( array $payload ): array {
		$name = $this->require_key( $payload, 'name' );
		Policy::assertOptionKeyAllowed( $name );
		return array(
			'name'  => $name,
			'value' => get_option( $name, null ),
		);
	}

	/**
	 * Handle the option update connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 * @throws RuntimeException When managed recovery cannot be verified.
	 */
	public function option_update( array $payload, array $context ): array {
		if ( ! empty( $context['management_execution'] ) || ! empty( $context['management_rollback'] ) ) {
			return $this->managed_option_mutation( 'option.update', $payload, $context );
		}
		$name = $this->require_key( $payload, 'name' );
		Policy::assertOptionKeyAllowed( $name );
		$existed = null !== $this->option_storage_state( $name );
		$before  = $existed ? get_option( $name, null ) : null;
		$value  = $payload['value'] ?? null;
		if ( ! empty( $context['dry_run'] ) ) {
			return array(
				'before'               => $before,
				'after'                => $value,
				'_current_fingerprint' => Fingerprint::make( $before ),
			);
		}
		$autoload = array_key_exists( 'autoload', $payload ) ? Input::bool( $payload, 'autoload' ) : null;
		if ( $existed ) {
			update_option( $name, $value, $autoload );
		} elseif ( ! add_option( $name, $value, '', $autoload ) ) {
			// Core update_option(false) treats an absent option as unchanged.
			// Use the explicit native creation path, refusing an existing row.
			throw new RuntimeException( 'WordPress option creation failed; the target may already exist.' );
		}
		$observed_row = $this->option_storage_state( $name );
		$observed     = get_option( $name, null );
		if ( null === $observed_row ) {
			throw new RuntimeException( 'WordPress option update readback failed.' );
		}
		return array(
			'name'      => $name,
			'value'     => $observed,
			'_rollback' => array(
				'action'  => $existed ? 'option.update' : 'option.delete',
				'payload' => $existed ? array( 'name' => $name, 'value' => $before ) : array( 'name' => $name, 'expected_created_fingerprint' => Fingerprint::make( $observed_row ) ),
			),
		);
	}

	/**
	 * Handle the option delete connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 * @throws RuntimeException When deletion or rollback state cannot be verified.
	 */
	public function option_delete( array $payload, array $context ): array {
		if ( ! empty( $context['management_execution'] ) || ! empty( $context['management_rollback'] ) ) {
			return $this->managed_option_mutation( 'option.delete', $payload, $context );
		}
		$name = $this->require_key( $payload, 'name' );
		Policy::assertOptionKeyAllowed( $name );
		$storage_before = $this->option_storage_state( $name );
		$before = null !== $storage_before ? get_option( $name, null ) : null;
		if ( array_key_exists( 'expected_created_fingerprint', $payload ) ) {
			if ( empty( $context['rollback_mode'] ) || ! is_string( $payload['expected_created_fingerprint'] )
				|| ! hash_equals( $payload['expected_created_fingerprint'], Fingerprint::make( $storage_before ) ) ) {
				throw new RuntimeException( 'Option creation rollback target changed or is not a recorded restore.' );
			}
		}
		if ( ! empty( $context['dry_run'] ) ) {
			return array(
				'before'               => $before,
				'_current_fingerprint' => Fingerprint::make( $before ),
			);
		}
		delete_option( $name );
		if ( null !== $this->option_storage_state( $name ) ) {
			throw new RuntimeException( 'WordPress option deletion readback failed.' );
		}
		return array(
			'deleted'   => $name,
			'_rollback' => array(
				'action'  => 'option.update',
				'payload' => array(
					'name'  => $name,
					'value' => $before,
				),
			),
		);
	}

	/**
	 * Exact native scalar option mutation for the signed central route.
	 * Restore the native presence, value and explicit autoload token rather
	 * than an effective cached value. No direct SQL writes are performed.
	 *
	 * @param string $action Exact registered source action.
	 * @param array  $payload Request or stored recovery payload.
	 * @param array  $context Authenticated Runner context.
	 * @return array Preview or verified result.
	 * @throws RuntimeException When the exact option state cannot be reproduced.
	 */
	private function managed_option_mutation( string $action, array $payload, array $context ): array {
		$name = $this->require_key( $payload, 'name' );
		Policy::assertOptionKeyAllowed( $name );
		if ( ! current_user_can( 'manage_options' ) ||
			! preg_match( '/^[a-z][a-z0-9_.-]{2,100}\z/', $name ) ||
			0 === strpos( $name, 'wpconnector_' ) ||
			preg_match( '/^(widget_|theme_mods_|transient_|site_transient_|wp_|woocommerce_|rewrite_|active_|cron$|sidebars_widgets$)/', $name ) ) {
			throw new RuntimeException( 'Managed generic option requires a non-system, policy-allowed scalar option.' );
		}
		$restoring = ! empty( $context['rollback_mode'] );
		$restore   = $payload['_option_restore'] ?? null;
		$allowed   = $restoring ? array( 'name', '_option_restore' ) : ( 'option.delete' === $action ? array( 'name' ) : array( 'name', 'value', 'autoload' ) );
		if ( array_diff( array_keys( $payload ), $allowed ) ) {
			throw new RuntimeException( 'Unsupported managed option fields or unsolicited restore payload.' );
		}
		$before = OptionStorage::explicit_scalar_row( $name );
		$state  = array( 'name' => $name, 'row' => $before );
		$hash   = Fingerprint::make( $state );
		if ( ! empty( $context['management_native_readback'] ) && ! empty( $context['dry_run'] ) ) {
			return array( '_current_fingerprint' => $hash );
		}
		if ( $restoring ) {
			if ( ! is_array( $restore ) ||
				! array_key_exists( 'row', $restore ) ||
				! is_string( $restore['expected_current_fingerprint'] ?? null ) ||
				! is_string( $restore['expected_restored_fingerprint'] ?? null ) ||
				! hash_equals( $restore['expected_current_fingerprint'], $hash ) ) {
				throw new RuntimeException( 'Stored-source option recovery state changed.' );
			}
			$after = $restore['row'];
		} elseif ( 'option.delete' === $action ) {
			if ( null === $before ) {
				throw new RuntimeException( 'Managed option delete requires an existing persisted row.' );
			}
			$after = null;
		} else {
			$autoload = array_key_exists( 'autoload', $payload ) ? ( Input::bool( $payload, 'autoload' ) ? 'on' : 'off' ) : ( $before['autoload'] ?? 'off' );
			$after    = array( 'value' => $payload['value'] ?? null, 'autoload' => $autoload );
		}
		if ( null !== $after &&
			( ! is_array( $after ) || array_keys( $after ) !== array( 'value', 'autoload' ) ||
				! is_string( $after['value'] ) || strlen( $after['value'] ) > 8192 ||
				is_serialized( $after['value'] ) || wp_check_invalid_utf8( $after['value'] ) !== $after['value'] ||
				sanitize_option( $name, $after['value'] ) !== $after['value'] ||
				! in_array( $after['autoload'], array( 'on', 'off' ), true ) ) ) {
			throw new RuntimeException( 'Managed option value or autoload mode is not exactly reproducible.' );
		}
		$projected = Fingerprint::make( array( 'name' => $name, 'row' => $after ) );
		if ( $restoring && ! hash_equals( $restore['expected_restored_fingerprint'], $projected ) ) {
			throw new RuntimeException( 'Stored-source option before-image is invalid.' );
		}
		$this->assert_managed_native_prewrite( $context, $hash );
		$rollback = array(
			'action'  => 'option.update',
			'payload' => array(
				'name'            => $name,
				'_option_restore' => array( 'row' => $before, 'expected_current_fingerprint' => $projected, 'expected_restored_fingerprint' => $hash ),
			),
		);
		// Do not return old or new value in preview receipts. The exact
		// private before-image lives only in the native rollback snapshot.
		$result = array( 'before' => array( 'present' => null !== $before, 'fingerprint' => $hash ), 'after' => array( 'present' => null !== $after, 'fingerprint' => $projected ), '_current_fingerprint' => $hash, '_rollback' => $rollback );
		if ( ! empty( $context['dry_run'] ) ) {
			return $result;
		}
		if ( ! hash_equals( $hash, Fingerprint::make( array( 'name' => $name, 'row' => OptionStorage::explicit_scalar_row( $name ) ) ) ) ) {
			throw new RuntimeException( 'Managed option changed before native write.' );
		}
		if ( null === $after ) {
			if ( null !== $before ) {
				delete_option( $name );
			}
		} elseif ( null === $before ) {
			add_option( $name, $after['value'], '', 'on' === $after['autoload'] );
		} elseif ( $before['value'] !== $after['value'] ) {
			update_option( $name, $after['value'], 'on' === $after['autoload'] );
		} elseif ( $before['autoload'] !== $after['autoload'] ) {
			wp_set_option_autoload( $name, 'on' === $after['autoload'] );
		}
		$observed = OptionStorage::explicit_scalar_row( $name );
		if ( ! hash_equals( $projected, Fingerprint::make( array( 'name' => $name, 'row' => $observed ) ) ) ) {
			throw new RuntimeException( 'Managed option exact readback failed; reconcile before retrying.' );
		}
		return $result + array( 'readback_verified' => true, 'restored' => $restoring );
	}

	/**
	 * Read native persisted-value identity, refusing filters and invalidating caches.
	 * Used only for policy-allowed private option recovery; raw autoload remains unsupported.
	 * @param string $name Exact option name.
	 * @return array|null Normalized stored value or verified absence.
	 * @throws RuntimeException When the database observation is unavailable.
	 */
	private function option_storage_state( string $name ): ?array {
		return OptionStorage::read( $name );
	}

	/**
	 * Handle the network option get connector action.
	 *
	 * @param array $payload Request parameters.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function network_option_get( array $payload ): array {
		if ( ! is_multisite() ) {
			throw new RuntimeException( 'Not a multisite installation.' );
		}
		$name = $this->require_key( $payload, 'name' );
		Policy::assertOptionKeyAllowed( $name );
		return array(
			'name'  => $name,
			'value' => get_site_option( $name, null ),
		);
	}

	/**
	 * Handle the network option update connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function network_option_update( array $payload, array $context ): array {
		if ( ! is_multisite() ) {
			throw new RuntimeException( 'Not a multisite installation.' );
		}
		$name = $this->require_key( $payload, 'name' );
		Policy::assertOptionKeyAllowed( $name );
		$before = get_site_option( $name, null );
		$value  = $payload['value'] ?? null;
		if ( ! empty( $context['dry_run'] ) ) {
			return array(
				'before'               => $before,
				'after'                => $value,
				'_current_fingerprint' => Fingerprint::make( $before ),
			);
		}
		update_site_option( $name, $value );
		return array(
			'name'      => $name,
			'value'     => get_site_option( $name, null ),
			'_rollback' => array(
				'action'  => 'network_option.update',
				'payload' => array(
					'name'  => $name,
					'value' => $before,
				),
			),
		);
	}

	/**
	 * Handle the network option delete connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function network_option_delete( array $payload, array $context ): array {
		if ( ! is_multisite() ) {
			throw new RuntimeException( 'Not a multisite installation.' );
		}
		$name = $this->require_key( $payload, 'name' );
		Policy::assertOptionKeyAllowed( $name );
		$before = get_site_option( $name, null );
		if ( ! empty( $context['dry_run'] ) ) {
			return array(
				'before'               => $before,
				'_current_fingerprint' => Fingerprint::make( $before ),
			);
		}
		delete_site_option( $name );
		return array(
			'deleted'   => $name,
			'_rollback' => array(
				'action'  => 'network_option.update',
				'payload' => array(
					'name'  => $name,
					'value' => $before,
				),
			),
		);
	}

	/**
	 * Handle the theme mod get connector action.
	 *
	 * @param array $payload Request parameters.
	 *
	 * @return array Result of this operation.
	 */
	public function theme_mod_get( array $payload ): array {
		$name = $this->require_key( $payload, 'name' );
		Policy::assertKeyAllowed( $name );
		return array(
			'name'  => $name,
			'value' => get_theme_mod( $name, null ),
		);
	}

	/**
	 * Handle the theme mod update connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 * @throws RuntimeException When preflight, save, or recovery cannot be verified.
	 */
	public function theme_mod_update( array $payload, array $context ): array {
		return $this->theme_mod_contract_write( $payload, $context, false );
	}

	/**
	 * Execute the existing exact theme modification before-image contract.
	 *
	 * @param array $payload Requested modification.
	 * @param array $context Native execution context.
	 * @param bool  $remove Whether the authorized operation removes the key.
	 * @return array
	 * @throws RuntimeException When native preflight, write or recovery cannot be verified.
	 */
	private function theme_mod_contract_write( array $payload, array $context, bool $remove ): array {
		$name = $this->require_key( $payload, 'name' );
		Policy::assertKeyAllowed( $name );
		$managed = ! empty( $context['management_execution'] ) || ! empty( $context['management_rollback'] );
		if ( $managed && ( 'custom_logo' !== $name || ! current_user_can( 'edit_theme_options' ) ) ) {
			throw new RuntimeException( 'WordPress theme modification target is not authorized.' );
		}
		$before    = $this->theme_mod_contract_state( $name );
		$value     = $payload['value'] ?? null;
		$restoring = ! empty( $context['rollback_mode'] );
		$restore   = $payload['_theme_mod_restore'] ?? null;
		if ( $managed &&
			( ( ! $remove && ( ! $restoring || null !== $value ) && ( ! is_int( $value ) || $value < 0 ) ) ||
				( is_int( $value ) && 0 < $value && ! wp_attachment_is_image( $value ) ) ||
				( null !== $before['value'] && ! is_int( $before['value'] ) ) ||
				( is_int( $before['value'] ) && ( $before['value'] < 0 || ( 0 < $before['value'] && ! wp_attachment_is_image( $before['value'] ) ) ) )
			)
		) {
			throw new RuntimeException( 'WordPress theme modification target is not authorized.' );
		}
		$after                = array(
			'theme'   => $before['theme'],
			'name'    => $name,
			'present' => ! $remove,
			'value'   => $remove ? null : $value,
		);
		$original_fingerprint = Fingerprint::make( $before );
		$this->assert_managed_native_prewrite( $context, $original_fingerprint );
		if ( $restoring ) {
			if ( ! is_array( $restore ) ||
				! is_bool( $restore['present'] ?? null ) ||
				! is_string( $restore['expected_current_fingerprint'] ?? null ) ||
				! is_string( $restore['expected_restored_fingerprint'] ?? null ) ||
				! hash_equals( $original_fingerprint, $restore['expected_current_fingerprint'] )
			) {
				throw new RuntimeException( 'WordPress theme modification rollback state changed.' );
			}
			$after['present'] = $restore['present'];
			$after['value']   = $after['present'] ? $value : null;
			if ( ! hash_equals( $restore['expected_restored_fingerprint'], Fingerprint::make( $after ) ) ) {
				throw new RuntimeException( 'WordPress theme modification rollback state changed.' );
			}
		}
		$expected = Fingerprint::make( $after );
		$rollback = array(
			'action'  => 'theme_mod.update',
			'payload' => array(
				'name'               => $name,
				'value'              => $before['value'],
				'_theme_mod_restore' => array(
					'present'                       => $before['present'],
					'expected_current_fingerprint'  => $expected,
					'expected_restored_fingerprint' => $original_fingerprint,
				),
			),
		);
		if ( ! empty( $context['dry_run'] ) ) {
			$preview = array(
				'before'               => $before['value'],
				'after'                => $after['value'],
				'_current_fingerprint' => $original_fingerprint,
			);
			if ( $managed ) {
				$preview['_rollback'] = $rollback;
			}
			return $preview;
		}
		if ( ! hash_equals( $original_fingerprint, Fingerprint::make( $this->theme_mod_contract_state( $name ) ) ) ) {
			throw new RuntimeException( 'WordPress theme modification preflight state changed.' );
		}
		if ( $after['present'] ) {
			set_theme_mod( $name, $value );
		} else {
			remove_theme_mod( $name );
		}
		$observed = $this->theme_mod_contract_state( $name );
		if ( ! hash_equals( $expected, Fingerprint::make( $observed ) ) ) {
			throw new RuntimeException( 'WordPress theme modification readback failed.' );
		}
		return array(
			'name'              => $name,
			'value'             => get_theme_mod( $name, null ),
			'readback_verified' => true,
			'_rollback'         => $rollback,
			'restored'          => $restoring,
		);
	}

	/**
	 * Read the exact persisted theme modification, including key presence.
	 *
	 * @param string $name The previously validated key.
	 * @return array
	 */
	private function theme_mod_contract_state( string $name ): array {
		$theme = get_stylesheet();
		$mods  = get_theme_mods();
		return array(
			'theme'   => $theme,
			'name'    => $name,
			'present' => is_array( $mods ) && array_key_exists( $name, $mods ),
			'value'   => $mods[ $name ] ?? null,
		);
	}

	/**
	 * Handle the theme mod remove connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 * @throws RuntimeException When managed removal is outside its exact scope.
	 */
	public function theme_mod_remove( array $payload, array $context ): array {
		if ( ! empty( $context['management_execution'] ) ) {
			if ( array_diff( array_keys( $payload ), array( 'name' ) ) || ! empty( $context['rollback_mode'] ) ) {
				throw new RuntimeException( 'WordPress theme modification removal requires only an authorized name.' );
			}
			$result = $this->theme_mod_contract_write( $payload, $context, true );
			if ( empty( $context['dry_run'] ) ) {
				$result['removed'] = $payload['name'];
			}
			return $result;
		}
		$name = $this->require_key( $payload, 'name' );
		Policy::assertKeyAllowed( $name );
		$before = get_theme_mod( $name, null );
		if ( ! empty( $context['dry_run'] ) ) {
			return array(
				'before'               => $before,
				'_current_fingerprint' => Fingerprint::make( $before ),
			);
		}
		remove_theme_mod( $name );
		return array(
			'removed'   => $name,
			'_rollback' => array(
				'action'  => 'theme_mod.update',
				'payload' => array(
					'name'  => $name,
					'value' => $before,
				),
			),
		);
	}

	/**
	 * Handle the comment list connector action.
	 *
	 * @param array $payload Request parameters.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When the optional post ID is invalid.
	 */
	public function comment_list( array $payload ): array {
		try {
			$post_id = isset( $payload['post_id'] ) ? Input::non_negative_id( $payload['post_id'] ) : 0;
		} catch ( RuntimeException $error ) {
			throw new RuntimeException( 'post_id must be a non-negative integer.' );
		}
		$comments = get_comments(
			array(
				'post_id' => $post_id,
				'status'  => isset( $payload['status'] ) ? sanitize_key( (string) $payload['status'] ) : 'all',
				'number'  => isset( $payload['per_page'] ) ? max( 1, min( 100, (int) $payload['per_page'] ) ) : 50,
				'offset'  => isset( $payload['offset'] ) ? max( 0, (int) $payload['offset'] ) : 0,
			)
		);
		return array( 'comments' => array_map( array( $this, 'comment_snapshot' ), $comments ) );
	}

	/**
	 * Handle the comment get connector action.
	 *
	 * @param array $payload Request parameters.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function comment_get( array $payload ): array {
		$comment = $this->require_comment( $payload );
		return array( 'comment' => $this->comment_snapshot( $comment ) );
	}

	/**
	 * Handle the comment update connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function comment_update( array $payload, array $context ): array {
		$comment   = $this->require_comment( $payload );
		$managed   = ! empty( $context['management_execution'] );
		$restoring = ! empty( $context['rollback_mode'] );
		if ( $managed &&
			( ! is_string( $payload['content'] ?? null ) ||
				array_diff( array_keys( $payload ), $restoring ? array( 'id', 'content', '_comment_restore' ) : array( 'id', 'content' ) ) ||
				! current_user_can( 'edit_comment', (int) $comment->comment_ID )
			)
		) {
			throw new RuntimeException( 'WordPress comment target is not authorized.' );
		}
		$before   = $this->comment_snapshot( $comment );
		$fields   = array( 'comment_ID' => (int) $comment->comment_ID );
		$map      = array(
			'content'      => 'comment_content',
			'author'       => 'comment_author',
			'author_email' => 'comment_author_email',
			'author_url'   => 'comment_author_url',
			'approved'     => 'comment_approved',
		);
		$expected = $before;
		foreach ( $map as $source => $target ) {
			if ( isset( $payload[ $source ] ) ) {
				$fields[ $target ]   = (string) $payload[ $source ];
				$expected[ $source ] = $fields[ $target ];
			}
		}
		$before_fingerprint = Fingerprint::make( $before );
		$this->assert_managed_native_prewrite( $context, $before_fingerprint );
		$after_fingerprint = Fingerprint::make( $expected );
		$restore           = $payload['_comment_restore'] ?? null;
		if ( ! empty( $context['rollback_mode'] ) &&
			( ! is_array( $restore ) ||
				! is_string( $restore['expected_current_fingerprint'] ?? null ) ||
				! is_string( $restore['expected_restored_fingerprint'] ?? null ) ||
				! hash_equals( $before_fingerprint, $restore['expected_current_fingerprint'] ) ||
				! hash_equals( $after_fingerprint, $restore['expected_restored_fingerprint'] )
			)
		) {
			throw new RuntimeException( 'WordPress comment rollback state changed.' );
		}
		$rollback = array(
			'action'  => 'comment.update',
			'payload' => array(
				'id'               => (int) $comment->comment_ID,
				'content'          => $before['content'],
				'_comment_restore' => array(
					'expected_current_fingerprint'  => $after_fingerprint,
					'expected_restored_fingerprint' => $before_fingerprint,
				),
			),
		);
		if ( ! $managed ) {
			foreach ( array( 'author', 'author_email', 'author_url', 'approved' ) as $field ) {
				$rollback['payload'][ $field ] = $before[ $field ];
			}
		}
		if ( ! empty( $context['dry_run'] ) ) {
			$preview = array(
				'before'               => $before,
				'changes'              => $fields,
				'_current_fingerprint' => $before_fingerprint,
			);
			if ( $managed ) {
				$preview['_rollback'] = $rollback;
			}
			return $preview;
		}
		$id        = (int) $comment->comment_ID;
		$preflight = get_comment( $id );
		if ( ! $preflight instanceof \WP_Comment || ! hash_equals( $before_fingerprint, Fingerprint::make( $this->comment_snapshot( $preflight ) ) ) ) {
			throw new RuntimeException( 'WordPress comment preflight state changed.' );
		}
		$updated = wp_update_comment( wp_slash( $fields ), true );
		if ( is_wp_error( $updated ) || ! in_array( $updated, array( 0, 1 ), true ) ) {
			throw new RuntimeException( 'WordPress comment update failed.' );
		}
		$readback = get_comment( $id );
		if ( ! $readback instanceof \WP_Comment ) {
			throw new RuntimeException( 'WordPress comment update readback failed.' );
		}
		$observed = $this->comment_snapshot( $readback );
		if ( ! hash_equals( $after_fingerprint, Fingerprint::make( $observed ) ) ) {
			throw new RuntimeException( 'WordPress comment update readback failed.' );
		}
		return array(
			'comment'           => $observed,
			'readback_verified' => true,
			'_rollback'         => $rollback,
			'restored'          => $restoring,
		);
	}

	/**
	 * Handle the comment trash connector action.
	 *
	 * @param array $payload Request parameters.
	 * @param array $context Execution context, including dry-run state.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	public function comment_trash( array $payload, array $context ): array {
		$comment = $this->require_comment( $payload );
		$id      = (int) $comment->comment_ID;
		$before  = $this->comment_snapshot( $comment );
		if ( ! empty( $context['dry_run'] ) ) {
			return array(
				'before'               => $before,
				'_current_fingerprint' => Fingerprint::make( $before ),
			);
		}
		if ( ! wp_trash_comment( $id ) ) {
			throw new RuntimeException( 'Could not trash comment.' );
		}
		return array(
			'trashed'            => $id,
			'rollback_supported' => false,
		);
	}
}
