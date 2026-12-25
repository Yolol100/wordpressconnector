<?php
/**
 * Registers and handles Core connector actions.
 *
 * @package WordPressConnector
 */

declare( strict_types = 1 );

namespace Webactueel\WordPressConnector\Adapters;

use RuntimeException;
use Webactueel\WordPressConnector\Runtime\Registry;
use Webactueel\WordPressConnector\Support\Input;

require_once __DIR__ . '/trait-coreadapteractions.php';

/**
 * Registers and handles Core connector actions.
 */
final class CoreAdapter {
	use CoreAdapterActions {
		post_list as postList;
		post_get as postGet;
		post_create as postCreate;
		post_update as postUpdate;
		post_literal_replace as postLiteralReplace;
		post_trash as postTrash;
		post_restore as postRestore;
		post_revisions as postRevisions;
		post_restore_revision as postRestoreRevision;
		meta_get as metaGet;
		meta_update as metaUpdate;
		meta_delete as metaDelete;
		term_list as termList;
		term_get as termGet;
		term_create as termCreate;
		term_update as termUpdate;
		term_delete as termDelete;
		term_assign as termAssign;
		menu_list as menuList;
		menu_get as menuGet;
		menu_create as menuCreate;
		menu_update as menuUpdate;
		menu_delete as menuDelete;
		menu_item_upsert as menuItemUpsert;
		menu_location_set as menuLocationSet;
		option_get as optionGet;
		option_update as optionUpdate;
		option_delete as optionDelete;
		network_option_get as networkOptionGet;
		network_option_update as networkOptionUpdate;
		network_option_delete as networkOptionDelete;
		theme_mod_get as themeModGet;
		theme_mod_update as themeModUpdate;
		theme_mod_remove as themeModRemove;
		comment_list as commentList;
		comment_get as commentGet;
		comment_update as commentUpdate;
		comment_trash as commentTrash;
	}

	/**
	 * Register connector actions and their handlers.
	 *
	 * @param Registry $registry Action registry to extend.
	 */
	public function register( Registry $registry ): void {
		$registry->register( 'post.list', array( $this, 'post_list' ), array( 'description' => 'List posts, pages or custom post types.' ) );
		$registry->register( 'post.get', array( $this, 'post_get' ), array( 'description' => 'Read one post object.' ) );
		$registry->register(
			'post.create',
			array( $this, 'post_create' ),
			array(
				'mutation'    => true,
				'description' => 'Create a post, page or custom post type object.',
			)
		);
		$registry->register(
			'post.update',
			array( $this, 'post_update' ),
			array(
				'mutation'    => true,
				'description' => 'Update a post, page or custom post type object.',
			)
		);
		$registry->register(
			'post.literal_replace',
			array( $this, 'post_literal_replace' ),
			array(
				'mutation'    => true,
				'description' => 'Replace one literal phrase in an existing published page with bounded readback and rollback.',
			)
		);
		$registry->register(
			'post.trash',
			array( $this, 'post_trash' ),
			array(
				'mutation'    => true,
				'description' => 'Move a post object to Trash.',
			)
		);
		$registry->register(
			'post.restore',
			array( $this, 'post_restore' ),
			array(
				'mutation'    => true,
				'description' => 'Restore a trashed post object.',
			)
		);
		$registry->register( 'post.revisions', array( $this, 'post_revisions' ), array( 'description' => 'List WordPress revisions for a post.' ) );
		$registry->register( 'post.revisions_prune', array( $this, 'post_revisions_prune' ), array( 'mutation' => true, 'privileged' => true, 'capability' => 'edit_posts', 'description' => 'Prune older WordPress revisions while storing a verified restore package.' ) );
		$registry->register( 'post.revisions_restore', array( $this, 'post_revisions_restore' ), array( 'mutation' => true, 'privileged' => true, 'capability' => 'edit_posts', 'description' => 'Restore pruned WordPress revisions through Connector rollback.' ) );
		$registry->register(
			'post.restore_revision',
			array( $this, 'post_restore_revision' ),
			array(
				'mutation'    => true,
				'description' => 'Restore a WordPress post revision.',
			)
		);

		$registry->register(
			'meta.get',
			array( $this, 'meta_get' ),
			array(
				'privileged'  => true,
				'description' => 'Read generic post, term, user or comment metadata.',
			)
		);
		$registry->register(
			'meta.update',
			array( $this, 'meta_update' ),
			array(
				'mutation'    => true,
				'privileged'  => true,
				'description' => 'Update generic post, term, user or comment metadata.',
			)
		);
		$registry->register(
			'meta.delete',
			array( $this, 'meta_delete' ),
			array(
				'mutation'    => true,
				'privileged'  => true,
				'description' => 'Delete generic post, term, user or comment metadata.',
			)
		);

		$registry->register( 'term.list', array( $this, 'term_list' ), array( 'description' => 'List terms in any registered taxonomy.' ) );
		$registry->register( 'term.get', array( $this, 'term_get' ), array( 'description' => 'Read one taxonomy term.' ) );
		$registry->register(
			'term.create',
			array( $this, 'term_create' ),
			array(
				'mutation'    => true,
				'description' => 'Create a taxonomy term.',
			)
		);
		$registry->register(
			'term.update',
			array( $this, 'term_update' ),
			array(
				'mutation'    => true,
				'description' => 'Update a taxonomy term.',
			)
		);
		$registry->register(
			'term.delete',
			array( $this, 'term_delete' ),
			array(
				'mutation'    => true,
				'privileged'  => true,
				'description' => 'Delete a taxonomy term.',
			)
		);
		$registry->register( 'term.delete_restore', array( $this, 'term_delete_restore' ), array( 'mutation' => true, 'privileged' => true, 'description' => 'Restore a deleted taxonomy term and its original object assignments through Connector rollback.' ) );
		$registry->register(
			'term.assign',
			array( $this, 'term_assign' ),
			array(
				'mutation'    => true,
				'description' => 'Assign taxonomy terms to an object.',
			)
		);

		$registry->register( 'menu.list', array( $this, 'menu_list' ), array( 'description' => 'List classic navigation menus and locations.' ) );
		$registry->register( 'menu.get', array( $this, 'menu_get' ), array( 'description' => 'Read a classic navigation menu and items.' ) );
		$registry->register(
			'menu.create',
			array( $this, 'menu_create' ),
			array(
				'mutation'    => true,
				'privileged'  => true,
				'capability'  => 'edit_theme_options',
				'description' => 'Create a classic navigation menu.',
			)
		);
		$registry->register(
			'menu.update',
			array( $this, 'menu_update' ),
			array(
				'mutation'    => true,
				'privileged'  => true,
				'capability'  => 'edit_theme_options',
				'description' => 'Rename a classic navigation menu.',
			)
		);
		$registry->register(
			'menu.delete',
			array( $this, 'menu_delete' ),
			array(
				'mutation'    => true,
				'privileged'  => true,
				'capability'  => 'edit_theme_options',
				'description' => 'Delete a classic navigation menu after explicit item reassignment; supports rollback.',
			)
		);
		$registry->register(
			'menu.item_upsert',
			array( $this, 'menu_item_upsert' ),
			array(
				'mutation'    => true,
				'privileged'  => true,
				'capability'  => 'edit_theme_options',
				'description' => 'Create, update or reorder a classic navigation menu item with rollback.',
			)
		);
		$registry->register( 'menu.item_delete', array( $this, 'menu_item_delete' ), array( 'mutation' => true, 'privileged' => true, 'capability' => 'edit_theme_options', 'description' => 'Move one exact menu item to Trash with a verified restore action.' ) );
		$registry->register( 'menu.delete_restore', array( $this, 'menu_delete_restore' ), array( 'mutation' => true, 'privileged' => true, 'capability' => 'edit_theme_options', 'description' => 'Restore a deleted classic menu and its object assignments through Connector rollback.' ) );
		$registry->register( 'menu.item_restore', array( $this, 'menu_item_restore' ), array( 'mutation' => true, 'privileged' => true, 'capability' => 'edit_theme_options', 'description' => 'Restore one menu item only through Connector rollback.' ) );

		$registry->register(
			'menu.location_set',
			array( $this, 'menu_location_set' ),
			array(
				'mutation'    => true,
				'privileged'  => true,
				'capability'  => 'edit_theme_options',
				'description' => 'Assign a classic menu to a theme location.',
			)
		);

		$registry->register(
			'option.get',
			array( $this, 'option_get' ),
			array(
				'privileged'  => true,
				'description' => 'Read a WordPress option.',
			)
		);
		$registry->register(
			'option.update',
			array( $this, 'option_update' ),
			array(
				'mutation'    => true,
				'privileged'  => true,
				'description' => 'Update a WordPress option.',
			)
		);
		$registry->register(
			'option.delete',
			array( $this, 'option_delete' ),
			array(
				'mutation'    => true,
				'privileged'  => true,
				'description' => 'Delete a WordPress option.',
			)
		);
		$registry->register(
			'network_option.get',
			array( $this, 'network_option_get' ),
			array(
				'privileged'  => true,
				'description' => 'Read a multisite network option.',
			)
		);
		$registry->register(
			'network_option.update',
			array( $this, 'network_option_update' ),
			array(
				'mutation'    => true,
				'privileged'  => true,
				'description' => 'Update a multisite network option.',
			)
		);
		$registry->register(
			'network_option.delete',
			array( $this, 'network_option_delete' ),
			array(
				'mutation'    => true,
				'privileged'  => true,
				'description' => 'Delete a multisite network option.',
			)
		);
		$registry->register(
			'theme_mod.get',
			array( $this, 'theme_mod_get' ),
			array(
				'privileged'  => true,
				'description' => 'Read a theme modification.',
			)
		);
		$registry->register(
			'theme_mod.update',
			array( $this, 'theme_mod_update' ),
			array(
				'mutation'    => true,
				'privileged'  => true,
				'description' => 'Update a theme modification.',
			)
		);
		$registry->register(
			'theme_mod.remove',
			array( $this, 'theme_mod_remove' ),
			array(
				'mutation'    => true,
				'privileged'  => true,
				'description' => 'Remove a theme modification.',
			)
		);

		$registry->register(
			'comment.list',
			array( $this, 'comment_list' ),
			array(
				'privileged'  => true,
				'sensitive'   => true,
				'description' => 'List comments including private author metadata.',
			)
		);
		$registry->register(
			'comment.get',
			array( $this, 'comment_get' ),
			array(
				'privileged'  => true,
				'sensitive'   => true,
				'description' => 'Read one comment.',
			)
		);
		$registry->register(
			'comment.update',
			array( $this, 'comment_update' ),
			array(
				'mutation'    => true,
				'privileged'  => true,
				'sensitive'   => true,
				'description' => 'Update a comment.',
			)
		);
		$registry->register(
			'comment.trash',
			array( $this, 'comment_trash' ),
			array(
				'mutation'    => true,
				'privileged'  => true,
				'sensitive'   => true,
				'description' => 'Trash a comment.',
			)
		);
		// Contract 22-24 canonical inspection/moderation names reuse Core handlers.
		$registry->register( 'menu.inspect', array( $this, 'menu_inspect' ), array( 'description' => 'Inspect classic menus, their items and registered locations.' ) );
		$registry->register( 'comment.inspect', array( $this, 'comment_list' ), array( 'privileged' => true, 'sensitive' => true, 'capability' => 'moderate_comments', 'description' => 'Inspect comments.' ) );
		$registry->register( 'comment.moderate', array( $this, 'comment_moderate' ), array( 'mutation' => true, 'privileged' => true, 'sensitive' => true, 'capability' => 'moderate_comments', 'description' => 'Approve, reject, mark as spam or trash a comment.' ) );
		$registry->register( 'term.inspect', array( $this, 'term_list' ), array( 'description' => 'Inspect terms in registered taxonomies.' ) );

	}


	/**
	 * Moderate a comment using WordPress' native status field.
	 *
	 * @param array $payload Comment ID and moderation decision.
	 * @param array $context Execution context.
	 * @return array Moderation result.
	 * @throws \RuntimeException If validation or the requested operation fails.
	 */
	public function comment_moderate( array $payload, array $context ): array {
		if ( array_diff( array_keys( $payload ), array( 'id', 'status' ) ) || ! is_string( $payload['status'] ?? null ) ) {
			throw new RuntimeException( 'comment.moderate requires id and status.' );
		}
		$statuses = array(
			'approve' => '1',
			'reject'  => '0',
			'spam'    => 'spam',
			'delete'  => 'trash',
		);
		$decision = $payload['status'];
		if ( ! isset( $statuses[ $decision ] ) ) {
			throw new RuntimeException( 'Comment status must be approve, reject, spam or delete.' );
		}
		return $this->comment_update( array( 'id' => $payload['id'], 'approved' => $statuses[ $decision ] ), $context );
	}


	/**
	 * Trash one exact item from one classic navigation menu.
	 *
	 * @param array $payload Menu and item IDs.
	 * @param array $context Execution context.
	 * @return array Delete result and restore point.
	 * @throws RuntimeException When the menu item cannot be safely changed.
	 */
	public function menu_item_delete( array $payload, array $context ): array {
		if ( array_diff( array_keys( $payload ), array( 'menu_id', 'item_id', 'expected_fingerprint' ) )
			|| ( ! empty( $context['rollback_mode'] ) && ! is_string( $payload['expected_fingerprint'] ?? null ) ) ) {
			throw new RuntimeException( 'menu.item_delete accepts only menu_id, item_id and its rollback fingerprint.' );
		}
		$menu_id = $this->require_menu_id( array( 'id' => $payload['menu_id'] ?? null ) );
		try {
			$item_id = Input::positive_id( $payload['item_id'] ?? null );
		} catch ( RuntimeException $error ) {
			throw new RuntimeException( 'Menu item ID must be a positive integer.' );
		}
		$this->require_exact_menu( $menu_id );
		$item = get_post( $item_id );
		$menus = wp_get_object_terms( $item_id, 'nav_menu', array( 'fields' => 'ids' ) );
		if ( ! $item instanceof \WP_Post || 'nav_menu_item' !== $item->post_type
			|| is_wp_error( $menus ) || ! in_array( $menu_id, array_map( 'intval', (array) $menus ), true )
			|| 'trash' === $item->post_status ) {
			throw new RuntimeException( 'Menu item does not belong to the requested menu.' );
		}
		$before = array(
			'menu_id' => $menu_id,
			'item_id' => $item_id,
			'item' => $this->menu_item_snapshot( $item_id ),
		);
		$fingerprint = Fingerprint::make( $before );
		if ( ! empty( $context['expected_prewrite_fingerprint'] )
			&& ( ! is_string( $context['expected_prewrite_fingerprint'] )
				|| ! hash_equals( $context['expected_prewrite_fingerprint'], $fingerprint ) ) ) {
			throw new RuntimeException( 'Menu item changed after the confirmed preview.' );
		}
		if ( ! empty( $context['rollback_mode'] )
			&& ! hash_equals( $fingerprint, (string) $payload['expected_fingerprint'] ) ) {
			throw new RuntimeException( 'New menu item changed before the create rollback could remove it.' );
		}
		$result = array(
			'before' => $before,
			'_current_fingerprint' => $fingerprint,
			'_rollback' => array( 'action' => 'menu.item_restore', 'payload' => array( 'menu_id' => $menu_id, 'item_id' => $item_id, 'expected_status' => (string) $item->post_status, 'expected_snapshot' => array_replace( $before['item'], array( 'status' => 'trash' ) ) ) ),
		);
		if ( ! empty( $context['dry_run'] ) ) {
			$result['would_delete'] = true;
			return $result;
		}
		$trashed = wp_trash_post( $item_id );
		if ( ! $trashed || 'trash' !== get_post_status( $item_id ) ) {
			throw new RuntimeException( 'Menu item could not be moved to Trash and verified.' );
		}
		$result['trashed'] = $item_id;
		$result['readback_verified'] = true;
		return $result;
	}

	/**
	 * Restore a trashed menu item through the Connector rollback path only.
	 *
	 * @param array $payload Menu and item IDs.
	 * @param array $context Execution context.
	 * @return array Restore result.
	 * @throws RuntimeException When the restore cannot be independently verified.
	 */
	public function menu_item_restore( array $payload, array $context ): array {
		if ( empty( $context['rollback_mode'] ) || array_diff( array_keys( $payload ), array( 'menu_id', 'item_id', 'expected_status', 'expected_snapshot' ) ) ) {
			throw new RuntimeException( 'menu.item_restore is available only through a validated Connector rollback.' );
		}
		$menu_id = $this->require_menu_id( array( 'id' => $payload['menu_id'] ?? null ) );
		try {
			$item_id = Input::positive_id( $payload['item_id'] ?? null );
		} catch ( RuntimeException $error ) {
			throw new RuntimeException( 'Menu item ID must be a positive integer.' );
		}
		$this->require_exact_menu( $menu_id );
		$item = get_post( $item_id );
		$menus = wp_get_object_terms( $item_id, 'nav_menu', array( 'fields' => 'ids' ) );
		if ( ! $item instanceof \WP_Post || 'nav_menu_item' !== $item->post_type
			|| 'trash' !== $item->post_status || is_wp_error( $menus )
			|| ! in_array( $menu_id, array_map( 'intval', (array) $menus ), true )
			|| ! is_string( $payload['expected_status'] ?? null )
			|| ! in_array( $payload['expected_status'], array( 'publish', 'draft', 'pending', 'private' ), true )
			|| ! is_array( $payload['expected_snapshot'] ?? null )
			|| Fingerprint::make( $this->menu_item_snapshot( $item_id ) ) !== Fingerprint::make( $payload['expected_snapshot'] )
			|| get_post_meta( $item_id, '_wp_trash_meta_status', true ) !== $payload['expected_status'] ) {
			throw new RuntimeException( 'Trashed menu item restore target changed.' );
		}
		if ( ! empty( $context['dry_run'] ) ) {
			return array( 'would_restore' => true );
		}
		$restored = wp_untrash_post( $item_id );
		$expected_snapshot = $payload['expected_snapshot'];
		$expected_snapshot['status'] = $payload['expected_status'];
		if ( ! $restored || 'nav_menu_item' !== get_post_type( $item_id ) || $payload['expected_status'] !== get_post_status( $item_id )
			|| Fingerprint::make( $this->menu_item_snapshot( $item_id ) ) !== Fingerprint::make( $expected_snapshot ) ) {
			throw new RuntimeException( 'Menu item restore readback failed.' );
		}
		return array( 'restored' => $item_id, 'readback_verified' => true );
	}


	/**
	 * Inspect all classic menus and their bounded item lists.
	 *
	 * @param array $payload Empty request.
	 * @param array $context Execution context.
	 * @return array Menu inventory.
	 * @throws RuntimeException If a menu cannot be read exactly.
	 */
	public function menu_inspect( array $payload, array $context ): array {
		unset( $context );
		if ( $payload ) {
			throw new RuntimeException( 'menu.inspect requires an empty payload.' );
		}
		$inventory = $this->menu_list();
		$menus = array();
		foreach ( (array) ( $inventory['menus'] ?? array() ) as $menu ) {
			$id = isset( $menu['term_id'] ) ? (int) $menu['term_id'] : 0;
			if ( $id <= 0 ) {
				continue;
			}
			$detail = $this->menu_get( array( 'id' => $id ) );
			$menus[] = array(
				'menu' => $detail['menu'],
				'items' => $detail['items'],
			);
		}
		return array(
			'menus' => $menus,
			'locations' => $inventory['locations'] ?? array(),
			'registered_locations' => $inventory['registered_locations'] ?? array(),
		);
	}


	/**
	 * Read the exact bounded fields used by the menu item updater.
	 *
	 * @param int $item_id Existing menu item ID.
	 * @return array Menu item snapshot.
	 * @throws RuntimeException If the item is missing or not a menu item.
	 */
	private function menu_item_snapshot( int $item_id ): array {
		$item = get_post( $item_id );
		if ( ! $item instanceof \WP_Post || 'nav_menu_item' !== $item->post_type ) {
			throw new RuntimeException( 'Menu item snapshot target is invalid.' );
		}
		$meta = static function ( string $key ) use ( $item_id ) {
			return get_post_meta( $item_id, '_menu_item_' . $key, true );
		};
		return array(
			'title' => (string) $item->post_title,
			'url' => (string) $meta( 'url' ),
			'description' => (string) $meta( 'description' ),
			'attr_title' => (string) $meta( 'attr_title' ),
			'target' => (string) $meta( 'target' ),
			'xfn' => (string) $meta( 'xfn' ),
			'status' => (string) $item->post_status,
			'type' => (string) $meta( 'type' ),
			'object' => (string) $meta( 'object' ),
			'object_id' => (int) $meta( 'object_id' ),
			'parent' => (int) $meta( 'menu_item_parent' ),
			'position' => (int) $item->menu_order,
		);
	}


	/**
	 * Restore a deleted term and the exact object-to-term relationships.
	 *
	 * @param array $payload Stored term and assignment before-image.
	 * @param array $context Execution context.
	 * @return array Restore result.
	 * @throws RuntimeException If the term or its assignments cannot be restored exactly.
	 */
	public function term_delete_restore( array $payload, array $context ): array {
		$allowed = array( 'term', 'assignments_before', 'assignments_after', 'expected_fingerprint' );
		if ( empty( $context['rollback_mode'] ) || array_diff( array_keys( $payload ), $allowed )
			|| ! is_array( $payload['term'] ?? null ) || ! is_array( $payload['assignments_before'] ?? null )
			|| ! is_array( $payload['assignments_after'] ?? null ) ) {
			throw new RuntimeException( 'term.delete_restore is available only through a validated Connector rollback.' );
		}
		$term = $payload['term'];
		$old_id = isset( $term['id'] ) ? (int) $term['id'] : 0;
		$taxonomy = isset( $term['taxonomy'] ) && is_string( $term['taxonomy'] ) ? sanitize_key( $term['taxonomy'] ) : '';
		$tax = get_taxonomy( $taxonomy );
		if ( $old_id <= 0 || ! $tax || ! is_string( $term['name'] ?? null ) || ! is_string( $term['slug'] ?? null )
			|| ! is_string( $term['description'] ?? null ) || ! is_int( $term['parent'] ?? null )
			|| ! current_user_can( $tax->cap->delete_terms ) || ! current_user_can( $tax->cap->assign_terms ) ) {
			throw new RuntimeException( 'Stored taxonomy term identity or permissions are invalid.' );
		}
		if ( term_exists( $term['slug'], $taxonomy ) ) {
			throw new RuntimeException( 'A term with the original slug already exists; automatic restore refused.' );
		}
		$before = $payload['assignments_before'];
		$after = $payload['assignments_after'];
		if ( count( $before ) > 1000 || count( $before ) !== count( $after ) ) {
			throw new RuntimeException( 'Stored term assignment package is incomplete or exceeds the safety limit.' );
		}
		$after_state = array( 'term_deleted' => array( 'id' => $old_id, 'taxonomy' => $taxonomy ), 'assignments' => $after );
		$expected = $payload['expected_fingerprint'] ?? null;
		if ( ! is_string( $expected ) || ! hash_equals( Fingerprint::make( $after_state ), $expected ) ) {
			throw new RuntimeException( 'Stored term deletion fingerprint is invalid.' );
		}
		foreach ( $after as $index => $assignment ) {
			$original = $before[ $index ] ?? null;
			if ( ! is_array( $assignment ) || ! is_array( $original )
				|| ! is_int( $assignment['object_id'] ?? null ) || $assignment['object_id'] !== ( $original['object_id'] ?? null )
				|| ! is_array( $assignment['terms'] ?? null ) || ! is_array( $original['terms'] ?? null )
				|| ! in_array( $old_id, $original['terms'], true ) || in_array( $old_id, $assignment['terms'], true )
				|| count( $original['terms'] ) > 1000 || count( $assignment['terms'] ) > 1000 ) {
				throw new RuntimeException( 'Stored term assignment rows do not match.' );
			}
			$object = get_post( $assignment['object_id'] );
			if ( ! $object instanceof \WP_Post || ! is_object_in_taxonomy( $object->post_type, $taxonomy ) ) {
				throw new RuntimeException( 'Stored taxonomy object no longer exists or does not support the taxonomy.' );
			}
			$current = wp_get_object_terms( $assignment['object_id'], $taxonomy, array( 'fields' => 'ids' ) );
			if ( is_wp_error( $current ) || ! is_array( $current ) || $this->term_assignment_ids( $current ) !== $assignment['terms'] ) {
				throw new RuntimeException( 'Object term assignments changed after deletion; restore refused.' );
			}
		}
		if ( ! empty( $context['dry_run'] ) ) {
			return array( 'would_restore' => true, 'objects' => count( $before ) );
		}
		$created = wp_insert_term(
			$term['name'],
			$taxonomy,
			array( 'slug' => $term['slug'], 'description' => $term['description'], 'parent' => $term['parent'] )
		);
		if ( is_wp_error( $created ) || ! is_array( $created ) || empty( $created['term_id'] ) ) {
			throw new RuntimeException( 'WordPress could not recreate the deleted taxonomy term.' );
		}
		$new_id = (int) $created['term_id'];
		$changed = array();
		try {
			foreach ( $before as $index => $assignment ) {
				$terms = array_map( 'intval', $assignment['terms'] );
				$terms = array_map( static function ( int $term_id ) use ( $old_id, $new_id ): int {
					return $old_id === $term_id ? $new_id : $term_id;
				}, $terms );
				$terms = array_values( array_unique( $terms ) );
				sort( $terms );
				$changed[] = array( 'object_id' => $assignment['object_id'], 'terms' => $after[ $index ]['terms'] );
				$set = wp_set_object_terms( $assignment['object_id'], $terms, $taxonomy, false );
				if ( is_wp_error( $set ) ) {
					throw new RuntimeException( 'WordPress failed to restore an object taxonomy assignment.' );
				}
				$readback = wp_get_object_terms( $assignment['object_id'], $taxonomy, array( 'fields' => 'ids' ) );
				if ( is_wp_error( $readback ) || $this->term_assignment_ids( $readback ) !== $terms ) {
					throw new RuntimeException( 'Restored object taxonomy assignment failed readback.' );
				}
			}
		} catch ( \Throwable $error ) {
			$compensated = true;
			foreach ( $changed as $assignment ) {
				$reverted = wp_set_object_terms( $assignment['object_id'], $assignment['terms'], $taxonomy, false );
				$readback = wp_get_object_terms( $assignment['object_id'], $taxonomy, array( 'fields' => 'ids' ) );
				if ( is_wp_error( $reverted ) || is_wp_error( $readback ) || $this->term_assignment_ids( $readback ) !== $assignment['terms'] ) {
					$compensated = false;
				}
			}
			$removed = wp_delete_term( $new_id, $taxonomy );
			if ( is_wp_error( $removed ) || false === $removed || ! $compensated ) {
				throw new RuntimeException( 'Term restore failed and assignment compensation was incomplete; manual reconciliation is required.' );
			}
			throw new RuntimeException( 'Term restore failed; best-effort assignment compensation was attempted. ' . $error->getMessage() );
		}
		$restored = get_term( $new_id, $taxonomy );
		if ( ! $restored instanceof \WP_Term || $restored->name !== $term['name'] || $restored->slug !== $term['slug'] ) {
			throw new RuntimeException( 'Recreated taxonomy term failed independent readback.' );
		}
		return array( 'restored' => true, 'readback_verified' => true, 'term_id' => $new_id, 'objects_restored' => count( $changed ) );
	}


	/**
	 * Restore a deleted classic menu and its item assignments.
	 *
	 * @param array $payload Stored term, assignment and location before-image.
	 * @param array $context Execution context.
	 * @return array Restored menu identity.
	 * @throws RuntimeException If the menu or its original locations cannot be restored.
	 */
	public function menu_delete_restore( array $payload, array $context ): array {
		$allowed = array( 'term', 'assignments_before', 'assignments_after', 'expected_fingerprint', 'menu_id', 'locations_before', 'locations_after', 'theme' );
		if ( empty( $context['rollback_mode'] ) || array_diff( array_keys( $payload ), $allowed )
			|| ! is_array( $payload['term'] ?? null ) || ! is_array( $payload['assignments_before'] ?? null )
			|| ! is_array( $payload['assignments_after'] ?? null ) || ! is_array( $payload['locations_before'] ?? null )
			|| ! is_array( $payload['locations_after'] ?? null ) || ! is_string( $payload['theme'] ?? null )
			|| ! is_int( $payload['menu_id'] ?? null ) || (int) ( $payload['term']['id'] ?? 0 ) !== $payload['menu_id']
			|| 'nav_menu' !== ( $payload['term']['taxonomy'] ?? null ) ) {
			throw new RuntimeException( 'menu.delete_restore is available only through a validated menu rollback.' );
		}
		if ( get_stylesheet() !== $payload['theme']
			|| Fingerprint::make( get_nav_menu_locations() ) !== Fingerprint::make( $payload['locations_after'] ) ) {
			throw new RuntimeException( 'Classic menu locations or active theme changed after deletion; restore refused.' );
		}
		if ( ! empty( $context['dry_run'] ) ) {
			return array( 'would_restore' => true, 'menu_id' => $payload['menu_id'] );
		}
		$term_payload = array(
			'term' => $payload['term'],
			'assignments_before' => $payload['assignments_before'],
			'assignments_after' => $payload['assignments_after'],
			'expected_fingerprint' => $payload['expected_fingerprint'],
		);
		$restored = $this->term_delete_restore( $term_payload, $context );
		$new_id = Input::positive_id( $restored['term_id'] ?? null );
		$locations = $payload['locations_before'];
		foreach ( $locations as $location => $menu_id ) {
			if ( (int) $menu_id === $payload['menu_id'] ) {
				$locations[ $location ] = $new_id;
			}
		}
		set_theme_mod( 'nav_menu_locations', $locations );
		if ( get_stylesheet() !== $payload['theme']
			|| Fingerprint::make( get_nav_menu_locations() ) !== Fingerprint::make( $locations )
			|| ! $this->require_exact_menu( $new_id ) ) {
			throw new RuntimeException( 'Restored menu or original theme locations failed readback; manual review required.' );
		}
		return array(
			'restored' => true,
			'menu_id' => $new_id,
			'original_menu_id' => $payload['menu_id'],
			'readback_verified' => true,
			'locations_restored' => true,
		);
	}

	/**
	 * Validate an exact classic menu ID before a lookup or mutation.
	 *
	 * @param array $payload Requested menu identifier.
	 *
	 * @return int Exact positive menu ID.
	 *
	 * @throws \RuntimeException If the menu identifier is invalid.
	 */
	private function require_menu_id( array $payload ): int {
		try {
			return Input::positive_id( $payload['id'] ?? null );
		} catch ( RuntimeException $error ) {
			throw new RuntimeException( 'Menu not found.' );
		}
	}

	/**
	 * Resolve a numeric menu target without accepting Core's slug/name fallback.
	 *
	 * @param int $menu_id Exact requested menu ID.
	 * @return object Validated WordPress menu.
	 * @throws \RuntimeException If the requested menu cannot be resolved exactly.
	 */
	private function require_exact_menu( int $menu_id ): object {
		$menu = wp_get_nav_menu_object( $menu_id );
		try {
			$resolved_id = Input::positive_id( is_object( $menu ) ? ( $menu->term_id ?? null ) : null );
		} catch ( RuntimeException $error ) {
			throw new RuntimeException( 'Menu not found.' );
		}
		if ( $menu_id !== $resolved_id ) {
			throw new RuntimeException( 'Menu not found.' );
		}
		return $menu;
	}

	/**
	 * Resolve a comment using its exact positive ID; never cast untrusted
	 * content into the ID of a different comment.
	 *
	 * @param array $payload Request parameters.
	 *
	 * @return \WP_Comment Validated comment.
	 *
	 * @throws \RuntimeException When the ID is invalid or absent.
	 */
	private function require_comment( array $payload ): \WP_Comment {
		try {
			$id = Input::positive_id( $payload['id'] ?? null );
		} catch ( RuntimeException $error ) {
			throw new RuntimeException( 'Comment not found.' );
		}
		$comment = get_comment( $id );
		if ( ! $comment instanceof \WP_Comment ) {
			throw new RuntimeException( 'Comment not found.' );
		}
		return $comment;
	}

	/**
	 * Resolve and validate the requested WordPress post.
	 *
	 * @param array $payload Request parameters.
	 *
	 * @return \WP_Post Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	private function require_post( array $payload ): \WP_Post {
		try {
			$id = Input::positive_id( $payload['id'] ?? null );
		} catch ( RuntimeException $error ) {
			// Keep the historical public error contract for missing/invalid IDs.
			throw new RuntimeException( 'Post not found.' );
		}
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post ) {
			throw new RuntimeException( 'Post not found.' );
		}
		return $post;
	}

	/**
	 * Validate and sanitize post fields for the requested operation.
	 *
	 * @param array $payload Request parameters.
	 * @param bool  $partial Whether partial updates are allowed.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When author or parent identifiers are invalid.
	 */
	private function sanitize_post_fields( array $payload, bool $partial ): array {
		$fields     = array();
		$string_map = array(
			'title'          => 'post_title',
			'content'        => 'post_content',
			'excerpt'        => 'post_excerpt',
			'status'         => 'post_status',
			'slug'           => 'post_name',
			'type'           => 'post_type',
			'password'       => 'post_password',
			'comment_status' => 'comment_status',
			'ping_status'    => 'ping_status',
			'date'           => 'post_date',
			'date_gmt'       => 'post_date_gmt',
		);
		foreach ( $string_map as $source => $target ) {
			if ( array_key_exists( $source, $payload ) ) {
				$fields[ $target ] = (string) $payload[ $source ];
			}
		}
		if ( isset( $payload['author'] ) ) {
			try {
				$fields['post_author'] = Input::non_negative_id( $payload['author'] );
			} catch ( RuntimeException $error ) {
				throw new RuntimeException( 'author must be a non-negative integer.' );
			}
		}
		if ( isset( $payload['parent'] ) ) {
			try {
				$fields['post_parent'] = Input::non_negative_id( $payload['parent'] );
			} catch ( RuntimeException $error ) {
				throw new RuntimeException( 'parent must be a non-negative integer.' );
			}
		}
		if ( isset( $payload['menu_order'] ) ) {
			$fields['menu_order'] = (int) $payload['menu_order'];
		}
		if ( ! $partial && ! isset( $fields['post_status'] ) ) {
			$fields['post_status'] = 'draft';
		}
		return $fields;
	}

	/**
	 * Build a stable snapshot of a WordPress post.
	 *
	 * @param \WP_Post $post WordPress post to inspect.
	 *
	 * @return array Result of this operation.
	 */
	private function post_snapshot( \WP_Post $post ): array {
		return array(
			'id'                 => (int) $post->ID,
			'type'               => (string) $post->post_type,
			'status'             => (string) $post->post_status,
			'title'              => (string) $post->post_title,
			'slug'               => (string) $post->post_name,
			'content'            => (string) $post->post_content,
			'excerpt'            => (string) $post->post_excerpt,
			'author'             => (int) $post->post_author,
			'parent'             => (int) $post->post_parent,
			'menu_order'         => (int) $post->menu_order,
			'date'               => (string) $post->post_date,
			'date_gmt'           => (string) $post->post_date_gmt,
			'modified'           => (string) $post->post_modified,
			'modified_gmt'       => (string) $post->post_modified_gmt,
			'comment_status'     => (string) $post->comment_status,
			'ping_status'        => (string) $post->ping_status,
			'password_protected' => '' !== (string) $post->post_password,
			'featured_media'     => (int) get_post_thumbnail_id( (int) $post->ID ),
			'permalink'          => get_permalink( (int) $post->ID ),
		);
	}

	/**
	 * Build payload data for a guarded post rollback.
	 *
	 * @param array $snapshot Previously captured state.
	 *
	 * @return array Result of this operation.
	 */
	private function post_rollback_payload( array $snapshot ): array {
		return array(
			'id'             => $snapshot['id'],
			'title'          => $snapshot['title'],
			'content'        => $snapshot['content'],
			'excerpt'        => $snapshot['excerpt'],
			'status'         => $snapshot['status'],
			'slug'           => $snapshot['slug'],
			'author'         => $snapshot['author'],
			'parent'         => $snapshot['parent'],
			'menu_order'     => $snapshot['menu_order'],
			'comment_status' => $snapshot['comment_status'],
			'ping_status'    => $snapshot['ping_status'],
		);
	}

	/**
	 * Build a snapshot from accepted update fields.
	 *
	 * @param array $fields Input fields to inspect.
	 *
	 * @return array Result of this operation.
	 */
	private function snapshot_from_update_fields( array $fields ): array {
		$reverse = array(
			'post_title'     => 'title',
			'post_content'   => 'content',
			'post_excerpt'   => 'excerpt',
			'post_status'    => 'status',
			'post_name'      => 'slug',
			'post_author'    => 'author',
			'post_parent'    => 'parent',
			'menu_order'     => 'menu_order',
			'comment_status' => 'comment_status',
			'ping_status'    => 'ping_status',
		);
		$result  = array();
		foreach ( $reverse as $field => $key ) {
			if ( array_key_exists( $field, $fields ) ) {
				$result[ $key ] = $fields[ $field ];
			}
		}
		return $result;
	}

	/**
	 * Resolve the requested WordPress metadata target.
	 *
	 * @param array $payload Request parameters.
	 *
	 * @return array Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	private function meta_target( array $payload ): array {
		$type = isset( $payload['object_type'] ) ? sanitize_key( (string) $payload['object_type'] ) : '';
		if ( ! in_array( $type, array( 'post', 'term', 'user', 'comment' ), true ) ) {
			throw new RuntimeException( 'object_type must be post, term, user or comment.' );
		}
		try {
			$id = Input::positive_id( $payload['object_id'] ?? null );
		} catch ( RuntimeException $error ) {
			// Keep the established error wording for invalid or missing targets.
			throw new RuntimeException( 'object_id is required.' );
		}
		$key = $this->require_key( $payload, 'key' );
		return array( $type, $id, $key );
	}

	/**
	 * Resolve an existing taxonomy term without coercing an untrusted ID.
	 *
	 * @param array  $payload  Requested term identifier.
	 * @param string $taxonomy Optional taxonomy constraint.
	 *
	 * @return \WP_Term Exact target term.
	 *
	 * @throws \RuntimeException When the requested term is invalid or absent.
	 */
	private function require_term( array $payload, string $taxonomy ): \WP_Term {
		try {
			$id = Input::positive_id( $payload['id'] ?? null );
		} catch ( RuntimeException $error ) {
			throw new RuntimeException( 'Term not found.' );
		}
		$term = get_term( $id, $taxonomy );
		if ( ! $term instanceof \WP_Term ) {
			throw new RuntimeException( 'Term not found.' );
		}
		return $term;
	}

	/**
	 * Validate an explicit taxonomy parent without converting malformed IDs.
	 *
	 * Parent zero selects the taxonomy root; other IDs must be exact integers.
	 *
	 * @param mixed $parent_id Untrusted parent term ID.
	 *
	 * @return int Valid parent term ID.
	 *
	 * @throws \RuntimeException When the parent ID is malformed.
	 */
	private function term_parent_id( $parent_id ): int {
		try {
			return Input::non_negative_id( $parent_id );
		} catch ( RuntimeException $error ) {
			throw new RuntimeException( 'parent must be a non-negative term ID.' );
		}
	}

	/**
	 * Build a snapshot of a taxonomy term.
	 *
	 * @param \WP_Term $term Taxonomy term to inspect.
	 *
	 * @return array Result of this operation.
	 */
	private function term_snapshot( \WP_Term $term ): array {
		return array(
			'id'          => (int) $term->term_id,
			'taxonomy'    => (string) $term->taxonomy,
			'name'        => (string) $term->name,
			'slug'        => (string) $term->slug,
			'description' => (string) $term->description,
			'parent'      => (int) $term->parent,
			'count'       => (int) $term->count,
		);
	}

	/**
	 * Build a snapshot of a WordPress comment.
	 *
	 * @param \WP_Comment $comment WordPress comment to inspect.
	 *
	 * @return array Result of this operation.
	 */
	private function comment_snapshot( \WP_Comment $comment ): array {
		return array(
			'id'           => (int) $comment->comment_ID,
			'post_id'      => (int) $comment->comment_post_ID,
			'author'       => (string) $comment->comment_author,
			'author_email' => (string) $comment->comment_author_email,
			'author_url'   => (string) $comment->comment_author_url,
			'author_ip'    => (string) $comment->comment_author_IP,
			'date'         => (string) $comment->comment_date,
			'content'      => (string) $comment->comment_content,
			'approved'     => (string) $comment->comment_approved,
			'type'         => (string) $comment->comment_type,
			'parent'       => (int) $comment->comment_parent,
			'user_id'      => (int) $comment->user_id,
		);
	}

	/**
	 * Handle internal require key logic.
	 *
	 * @param array  $payload Request parameters.
	 * @param string $field Value used by this operation.
	 *
	 * @return string Result of this operation.
	 *
	 * @throws \RuntimeException When validation or the requested operation fails.
	 */
	private function require_key( array $payload, string $field ): string {
		$value = isset( $payload[ $field ] ) ? (string) $payload[ $field ] : '';
		if ( '' === $value || strlen( $value ) > 191 ) {
			throw new RuntimeException( esc_html( $field ) . ' is required and must be <= 191 characters.' );
		}
		return $value;
	}
}
