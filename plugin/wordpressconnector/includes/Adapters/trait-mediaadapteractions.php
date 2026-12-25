<?php
/**
 * Canonical public method implementations for MediaAdapter.
 *
 * @package WordPressConnector
 */

declare(strict_types=1);

namespace Webactueel\WordPressConnector\Adapters;

use RuntimeException;
use Webactueel\WordPressConnector\Security\Policy;
use Webactueel\WordPressConnector\Support\ChainedFailure;
use Webactueel\WordPressConnector\Support\Fingerprint;
use Webactueel\WordPressConnector\Support\Input;

/**
 * Canonical implementations with native legacy method aliases in the host.
 */
trait MediaAdapterActions {
	/**
	 * Process the media list operation in the Media adapter.
	 *
	 * @param array $payload Requested action payload.
	 *
	 * @return array Operation result.
	 */
	public function media_list( array $payload ): array {
		$query = new \WP_Query(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'posts_per_page' => isset( $payload['per_page'] ) ? max( 1, min( 100, (int) $payload['per_page'] ) ) : 50,
				'paged'          => isset( $payload['page'] ) ? max( 1, (int) $payload['page'] ) : 1,
				'post_mime_type' => isset( $payload['mime_type'] ) ? sanitize_mime_type( (string) $payload['mime_type'] ) : '',
				's'              => isset( $payload['search'] ) ? sanitize_text_field( (string) $payload['search'] ) : '',
			)
		);

		$items = array();
		foreach ( $query->posts as $post ) {
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			try {
				Policy::assertPostReadable( $post );
				$items[] = $this->snapshot( (int) $post->ID );
			} catch ( RuntimeException $error ) {
				continue;
			}
		}
		return array(
			'media' => $items,
			'total' => (int) $query->found_posts,
			'pages' => (int) $query->max_num_pages,
		);
	}

	/**
	 * Process the media get operation in the Media adapter.
	 *
	 * @param array $payload Requested action payload.
	 *
	 * @return array Operation result.
	 */
	public function media_get( array $payload ): array {
		$id   = $this->attachment_id( $payload );
		$post = get_post( $id );
		Policy::assertPostReadable( $post );
		$snapshot = $this->snapshot( $id );
		return array(
			'media'       => $snapshot,
			'fingerprint' => Fingerprint::make( $snapshot ),
		);
	}

	/**
	 * Process the media import operation in the Media adapter.
	 *
	 * @param array $payload Requested action payload.
	 * @param array $context Authorized execution context.
	 *
	 * @return array Operation result.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	public function media_import( array $payload, array $context ): array {
		if ( ! current_user_can( 'upload_files' ) ) {
			throw new RuntimeException( 'Uploading media requires upload_files permission.' );
		}
		$parent     = isset( $payload['parent'] )
			? $this->validated_parent_id( $payload['parent'], true )
			: 0;
		$asset_root = isset( $context['asset_root'] ) ? (string) $context['asset_root'] : '';
		if ( '' === $asset_root ) {
			throw new RuntimeException( 'media.import requires --asset-root in the CLI context.' );
		}
		$source = isset( $payload['source_path'] ) ? (string) $payload['source_path'] : '';
		if ( '' === $source ) {
			throw new RuntimeException( 'source_path is required.' );
		}
		$candidate = $asset_root . DIRECTORY_SEPARATOR . ltrim( str_replace( array( '/', '\\' ), DIRECTORY_SEPARATOR, $source ), DIRECTORY_SEPARATOR );
		$real      = Policy::assertLocalAssetPath( $candidate, $asset_root );

		$configured_limit = getenv( 'WPCONNECTOR_MAX_MEDIA_BYTES' );
		$max_bytes        = (int) ( $configured_limit ? $configured_limit : 20971520 );
		$size             = filesize( $real );
		if ( false === $size || $size <= 0 || $size > $max_bytes ) {
			throw new RuntimeException( 'Media file size is invalid or exceeds the configured limit.' );
		}

		$checked = wp_check_filetype_and_ext( $real, basename( $real ) );
		if ( empty( $checked['type'] ) || empty( $checked['ext'] ) ) {
			throw new RuntimeException( 'WordPress rejected the media MIME type or extension.' );
		}

		$planned = array(
			'source_path' => $source,
			'filename'    => basename( $real ),
			'mime_type'   => $checked['type'],
			'bytes'       => (int) $size,
			'parent'      => $parent,
		);
		if ( ! empty( $context['dry_run'] ) ) {
			return array(
				'would_import'         => $planned,
				'_current_fingerprint' => Fingerprint::make(
					array(
						'source' => $source,
						'size'   => $size,
						'mtime'  => filemtime( $real ),
					)
				),
				'_rollback'            => array(
					'action'  => 'post.trash',
					'payload' => array( 'id' => 0 ),
				),
			);
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$tmp = wp_tempnam( basename( $real ) );
		if ( ! $tmp || ! copy( $real, $tmp ) ) {
			throw new RuntimeException( 'Could not prepare temporary media file.' );
		}

		$file_array    = array(
			'name'     => basename( $real ),
			'tmp_name' => $tmp,
		);
		$attachment_id = media_handle_sideload( $file_array, $planned['parent'], isset( $payload['description'] ) ? (string) $payload['description'] : null );
		if ( is_wp_error( $attachment_id ) || ! is_int( $attachment_id ) || $attachment_id <= 0 ) {
			wp_delete_file( $tmp );
			throw new RuntimeException( 'WordPress media import failed.' );
		}

		$update = array( 'id' => (int) $attachment_id );
		foreach ( array( 'title', 'alt', 'caption', 'description', 'parent' ) as $field ) {
			if ( array_key_exists( $field, $payload ) ) {
				$update[ $field ] = $payload[ $field ];
			}
		}
		if ( count( $update ) > 1 ) {
			$this->apply_update( $update );
		}

		$readback = $this->snapshot( (int) $attachment_id );
		$verified = $planned['mime_type'] === $readback['mime_type']
			&& basename( (string) $readback['file'] ) === $planned['filename']
			&& $planned['parent'] === $readback['parent'];
		foreach ( array( 'title', 'alt' ) as $field ) {
			if ( $verified && array_key_exists( $field, $payload ) ) {
				$verified = sanitize_text_field( (string) $payload[ $field ] ) === $readback[ $field ];
			}
		}
		foreach ( array( 'caption', 'description' ) as $field ) {
			if ( $verified && array_key_exists( $field, $payload ) ) {
				$verified = (string) $payload[ $field ] === $readback[ $field ];
			}
		}
		if ( $verified && array_key_exists( 'parent', $payload ) ) {
			$verified = $this->validated_parent_id( $payload['parent'], true ) === $readback['parent'];
		}
		if ( ! $verified ) {
			throw new RuntimeException( 'WordPress media import readback verification failed.' );
		}

		return array(
			'media'             => $readback,
			'readback_verified' => true,
			'_rollback'         => array(
				'action'  => 'post.trash',
				'payload' => array( 'id' => (int) $attachment_id ),
			),
		);
	}

	/**
	 * Process the media update operation in the Media adapter.
	 *
	 * @param array $payload Requested action payload.
	 * @param array $context Authorized execution context.
	 *
	 * @return array Operation result.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 * @throws \Throwable If the underlying provider fails before a confirmed write.
	 */
	public function media_update( array $payload, array $context ): array {
		$id = $this->attachment_id( $payload );
		if ( ! current_user_can( 'upload_files' ) || ! current_user_can( 'edit_post', $id ) ) {
			throw new RuntimeException( 'You cannot edit this media attachment.' );
		}
		$before = $this->snapshot( $id );
		$after  = $before;
		foreach ( array( 'title', 'alt', 'caption', 'description' ) as $field ) {
			if ( array_key_exists( $field, $payload ) ) {
				$after[ $field ] = $payload[ $field ];
			}
		}
		if ( array_key_exists( 'title', $payload ) ) {
			$after['title'] = sanitize_text_field( (string) $payload['title'] );
		}
		if ( array_key_exists( 'alt', $payload ) ) {
			$after['alt'] = sanitize_text_field( (string) $payload['alt'] );
		}
		if ( array_key_exists( 'caption', $payload ) ) {
			$after['caption'] = (string) $payload['caption'];
		}
		if ( array_key_exists( 'description', $payload ) ) {
			$after['description'] = (string) $payload['description'];
		}
		if ( array_key_exists( 'parent', $payload ) ) {
			$after['parent'] = $this->validated_parent_id( $payload['parent'], false );
		}
		$result = array(
			'before'               => $before,
			'after'                => $after,
			'_current_fingerprint' => Fingerprint::make( $before ),
		);
		if ( ! empty( $context['dry_run'] ) ) {
			return $result;
		}
		if ( empty( $context['rollback_mode'] ) ) {
			Fingerprint::assert_prewrite_state( $before, $context );
		}

		$write_confirmed = false;
		try {
			$this->apply_update( $payload, $write_confirmed );
			$readback = $this->snapshot( $id );
			if ( ! hash_equals( Fingerprint::make( $after ), Fingerprint::make( $readback ) ) ||
				( ! empty( $context['rollback_mode'] ) && ! hash_equals( (string) ( $payload['expected_restored_fingerprint'] ?? '' ), Fingerprint::make( $readback ) ) ) ) {
				if ( ! $write_confirmed ) {
					throw new RuntimeException( 'WordPress media attachment update failed.' );
				}
				throw new RuntimeException( 'Media attachment update readback did not match the requested state.' );
			}
		} catch ( \Throwable $write_error ) {
			if ( ! $write_confirmed || ! empty( $context['rollback_mode'] ) ) {
				throw $write_error;
			}
			try {
				$restore_confirmed = false;
				$this->apply_update(
					array(
						'id'          => $id,
						'title'       => $before['title'],
						'alt'         => $before['alt'],
						'caption'     => $before['caption'],
						'description' => $before['description'],
						'parent'      => $before['parent'],
					),
					$restore_confirmed
				);
				$restored = $this->snapshot( $id );
				if ( ! hash_equals( Fingerprint::make( $before ), Fingerprint::make( $restored ) ) ) {
					throw new RuntimeException( 'Media attachment recovery readback did not match the original state.' );
				}
			} catch ( \Throwable $restore_error ) {
				$failure = ChainedFailure::create( 'Media update outcome is unknown; original attachment state could not be independently verified.', $restore_error );
				throw $failure;
			}
			$failure = ChainedFailure::create( 'Media update failed; original attachment metadata was restored and independently verified.', $write_error );
			throw $failure;
		}

		$result['after']             = $readback;
		$result['fingerprint']       = Fingerprint::make( $readback );
		$result['readback_verified'] = true;
		if ( ! empty( $context['rollback_mode'] ) ) {
			$result['restored'] = true;
			return $result;
		}
		$result['_rollback'] = array(
			'action'  => 'media.update',
			'payload' => array(
				'id'                            => $id,
				'title'                         => $before['title'],
				'alt'                           => $before['alt'],
				'caption'                       => $before['caption'],
				'description'                   => $before['description'],
				'parent'                        => $before['parent'],
				'expected_restored_fingerprint' => Fingerprint::make( $before ),
			),
		);
		return $result;
	}
	/**
	 * Process the media assign operation in the Media adapter.
	 *
	 * @param array $payload Requested action payload.
	 * @param array $context Authorized execution context.
	 *
	 * @return array Operation result.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	public function media_assign( array $payload, array $context ): array {
		$target_type     = isset( $payload['target_type'] ) ? sanitize_key( (string) $payload['target_type'] ) : '';
		$rollback        = ! empty( $context['rollback_mode'] );
		$clear_featured  = 'featured_image' === $target_type && ! empty( $context['rollback_mode'] ) && isset( $payload['id'] ) && 0 === (int) $payload['id'];
		$rollback_id     = $rollback && array_key_exists( 'id', $payload ) && 0 === (int) $payload['id'];
		$restore_gallery = $rollback && 'product_gallery' === $target_type && is_array( $payload['gallery_image_ids'] ?? null );
		$attachment_id   = ( $rollback_id || $restore_gallery ) ? 0 : $this->attachment_id( $payload );
		$target_id       = 0;

		if ( ! current_user_can( 'upload_files' )
			|| ( $attachment_id > 0 && ! current_user_can( 'edit_post', $attachment_id ) ) ) {
			throw new RuntimeException( 'You cannot assign this media attachment.' );
		}

		if ( in_array( $target_type, array( 'featured_image', 'product_gallery' ), true ) ) {
			try {
				$target_id = Input::positive_id( $payload['target_id'] ?? null );
			} catch ( RuntimeException $error ) {
				throw new RuntimeException(
					'featured_image' === $target_type
						? 'You cannot edit the featured-image target.'
						: 'You cannot edit the product gallery target.'
				);
			}
		}

		switch ( $target_type ) {
			case 'featured_image':
				if ( $target_id <= 0 || ! get_post( $target_id ) || ! current_user_can( 'edit_post', $target_id ) ) {
					throw new RuntimeException( 'You cannot edit the featured-image target.' );
				}
				$before_value = (int) get_post_thumbnail_id( $target_id );
				$after_value  = $attachment_id;
				$before       = $before_value;
				$after        = $after_value;
				$result       = array(
					'before'               => $before,
					'after'                => $after,
					'_current_fingerprint' => Fingerprint::make( array( 'attachment_id' => $before ) ),
				);
				if ( ! empty( $context['dry_run'] ) ) {
					return $result;
				}
				if ( empty( $context['rollback_mode'] ) ) {
					Fingerprint::assert_prewrite_state( array( 'attachment_id' => $before ), $context );
				}
				if ( $before_value === $after_value ) {
					$result['unchanged']         = true;
					$result['readback_verified'] = true;
				} else {
					if ( $clear_featured ) {
						$changed = 0 === $after_value
							? delete_post_thumbnail( $target_id )
							: set_post_thumbnail( $target_id, $after_value );
						if ( ! $changed ) {
							throw new RuntimeException( 0 === $after_value ? 'Could not clear featured image during rollback.' : 'Could not assign featured image.' );
						}
					} elseif ( ! set_post_thumbnail( $target_id, $after_value ) ) {
						throw new RuntimeException( 'Could not assign featured image.' );
					}
					$readback = (int) get_post_thumbnail_id( $target_id );
					if ( $readback !== $after_value ) {
						if ( $rollback ) {
							throw new RuntimeException( 'Featured-image rollback readback failed.' );
						}
						try {
							$restored = 0 === $before_value
								? delete_post_thumbnail( $target_id )
								: set_post_thumbnail( $target_id, $before_value );
							if ( ! $restored || (int) get_post_thumbnail_id( $target_id ) !== $before_value ) {
								throw new RuntimeException( 'Featured-image recovery readback failed.' );
							}
						} catch ( \Throwable $restore_error ) {
							$failure = ChainedFailure::create( 'Media assignment outcome is unknown; original featured-image assignment could not be independently verified.', $restore_error );
							throw $failure;
						}
						$failure = ChainedFailure::create( 'Media assignment failed; original assignment was restored and independently verified.', new RuntimeException( 'Featured-image assignment readback failed.' ) );
						throw $failure;
					}
					$result['after']             = $readback;
					$result['readback_verified'] = true;
					$result['fingerprint']       = Fingerprint::make( array( 'attachment_id' => $readback ) );
				}
				if ( empty( $context['rollback_mode'] ) ) {
					$result['_rollback'] = array(
						'action'  => 'media.assign',
						'payload' => array(
							'id'          => $before_value,
							'target_type' => 'featured_image',
							'target_id'   => $target_id,
							'expected_restored_fingerprint' => Fingerprint::make( array( 'attachment_id' => $before ) ),
						),
					);
				}
				return $result;

			case 'product_gallery':
				if ( $target_id <= 0 || ! get_post( $target_id ) || ! current_user_can( 'edit_post', $target_id ) ) {
					throw new RuntimeException( 'You cannot edit the product gallery target.' );
				}
				if ( ! function_exists( 'wc_get_product' ) ) {
					throw new RuntimeException( 'WooCommerce is not active.' );
				}
				$product = wc_get_product( $target_id );
				if ( ! $product instanceof \WC_Product ) {
					throw new RuntimeException( 'Product not found.' );
				}
				$product_type = $product->get_type();
				$before       = array_map( 'intval', $product->get_gallery_image_ids() );
				if ( $restore_gallery ) {
					$after = array_values( $payload['gallery_image_ids'] );
					foreach ( $after as $gallery_id ) {
						if ( ! is_int( $gallery_id ) || $gallery_id <= 0 ) {
							throw new RuntimeException( 'Invalid product gallery rollback snapshot.' );
						}
					}
				} else {
					$mode = isset( $payload['mode'] ) ? (string) $payload['mode'] : 'append';
					if ( ! in_array( $mode, array( 'append', 'replace' ), true ) ) {
						throw new RuntimeException( 'Gallery mode must be append or replace.' );
					}
					$after = 'replace' === $mode ? array( $attachment_id ) : array_values( array_unique( array_merge( $before, array( $attachment_id ) ) ) );
				}
				$result = array(
					'before'               => $before,
					'after'                => $after,
					'_current_fingerprint' => Fingerprint::make( $before ),
				);
				if ( ! empty( $context['dry_run'] ) ) {
					return $result;
				}
				if ( empty( $context['rollback_mode'] ) ) {
					Fingerprint::assert_prewrite_state( $before, $context );
				}
				if ( $before === $after ) {
					$result['unchanged']         = true;
					$result['readback_verified'] = true;
				} else {
					$product->set_gallery_image_ids( $after );
					$saved_id = $product->save();
					if ( $target_id !== $saved_id ) {
						throw new RuntimeException( 'Product gallery assignment save failed.' );
					}
					$saved = wc_get_product( $target_id );
					if ( ! $saved instanceof \WC_Product || $target_id !== $saved->get_id() || $product_type !== $saved->get_type() ) {
						throw new RuntimeException( 'Product gallery assignment identity could not be verified.' );
					}
					$readback = array_map( 'intval', $saved->get_gallery_image_ids() );
					if ( $readback !== $after ) {
						if ( $rollback ) {
							throw new RuntimeException( 'Product gallery assignment readback failed.' );
						}
						try {
							$saved->set_gallery_image_ids( $before );
							if ( $target_id !== $saved->save() ) {
								throw new RuntimeException( 'Product gallery recovery save failed.' );
							}
							$restored = wc_get_product( $target_id );
							if ( ! $restored instanceof \WC_Product || $target_id !== $restored->get_id() ||
								$product_type !== $restored->get_type() || array_map( 'intval', $restored->get_gallery_image_ids() ) !== $before ) {
								throw new RuntimeException( 'Product gallery recovery readback failed.' );
							}
						} catch ( \Throwable $restore_error ) {
							$failure = ChainedFailure::create( 'Media assignment outcome is unknown; original product gallery could not be independently verified.', $restore_error );
							throw $failure;
						}
						$failure = ChainedFailure::create( 'Media assignment failed; original assignment was restored and independently verified.', new RuntimeException( 'Product gallery assignment readback failed.' ) );
						throw $failure;
					}
					$result['after']             = $readback;
					$result['readback_verified'] = true;
					$result['fingerprint']       = Fingerprint::make( $readback );
				}
				if ( ! $rollback ) {
					$result['_rollback'] = array(
						'action'  => 'media.assign',
						'payload' => array(
							'id'                => 0,
							'target_type'       => 'product_gallery',
							'target_id'         => $target_id,
							'gallery_image_ids' => $before,
							'expected_restored_fingerprint' => Fingerprint::make( $before ),
						),
					);
				}
				return $result;

			case 'custom_logo':
				if ( ! current_user_can( 'edit_theme_options' ) ) {
					throw new RuntimeException( 'Changing the custom logo requires edit_theme_options permission.' );
				}
				$before_value = (int) get_theme_mod( 'custom_logo', 0 );
				$before       = $before_value;
				$after        = $attachment_id;
				$result       = array(
					'before'               => $before,
					'after'                => $after,
					'_current_fingerprint' => Fingerprint::make( array( 'value' => $before ) ),
				);
				if ( ! empty( $context['dry_run'] ) ) {
					return $result;
				}
				if ( empty( $context['rollback_mode'] ) ) {
					Fingerprint::assert_prewrite_state( array( 'value' => $before ), $context );
				}
				if ( $before_value !== $attachment_id ) {
					set_theme_mod( 'custom_logo', $attachment_id );
					$readback = (int) get_theme_mod( 'custom_logo', 0 );
					if ( $readback !== $attachment_id ) {
						if ( $rollback ) {
							throw new RuntimeException( 'Custom logo assignment readback failed.' );
						}
						try {
							set_theme_mod( 'custom_logo', $before_value );
							if ( (int) get_theme_mod( 'custom_logo', 0 ) !== $before_value ) {
								throw new RuntimeException( 'Custom logo recovery readback failed.' );
							}
						} catch ( \Throwable $restore_error ) {
							$failure = ChainedFailure::create( 'Media assignment outcome is unknown; original custom logo could not be independently verified.', $restore_error );
							throw $failure;
						}
						$failure = ChainedFailure::create( 'Media assignment failed; original assignment was restored and independently verified.', new RuntimeException( 'Custom logo assignment readback failed.' ) );
						throw $failure;
					}
				}
				$result['after']             = (int) get_theme_mod( 'custom_logo', 0 );
				$result['readback_verified'] = true;
				if ( ! $rollback ) {
					$result['_rollback'] = array(
						'action'  => 'media.assign',
						'payload' => array(
							'id'          => $before_value,
							'target_type' => 'custom_logo',
							'expected_restored_fingerprint' => Fingerprint::make( array( 'value' => $before ) ),
						),
					);
				}
				return $result;

			case 'site_icon':
				if ( ! current_user_can( 'manage_options' ) ) {
					throw new RuntimeException( 'Changing the site icon requires manage_options permission.' );
				}
				$before_value = (int) get_option( 'site_icon', 0 );
				$before       = $before_value;
				$after        = $attachment_id;
				$result       = array(
					'before'               => $before,
					'after'                => $after,
					'_current_fingerprint' => Fingerprint::make( array( 'value' => $before ) ),
				);
				if ( ! empty( $context['dry_run'] ) ) {
					return $result;
				}
				if ( empty( $context['rollback_mode'] ) ) {
					Fingerprint::assert_prewrite_state( array( 'value' => $before ), $context );
				}
				if ( $before_value !== $attachment_id ) {
					$updated  = update_option( 'site_icon', $attachment_id, false );
					$readback = (int) get_option( 'site_icon', 0 );
					if ( $readback !== $attachment_id ) {
						if ( $rollback || false === $updated ) {
							throw new RuntimeException( 'Could not update site icon.' );
						}
						try {
							update_option( 'site_icon', $before_value, false );
							if ( (int) get_option( 'site_icon', 0 ) !== $before_value ) {
								throw new RuntimeException( 'Site icon recovery readback failed.' );
							}
						} catch ( \Throwable $restore_error ) {
							$failure = ChainedFailure::create( 'Media assignment outcome is unknown; original site icon could not be independently verified.', $restore_error );
							throw $failure;
						}
						$failure = ChainedFailure::create( 'Media assignment failed; original assignment was restored and independently verified.', new RuntimeException( 'Site icon assignment readback failed.' ) );
						throw $failure;
					}
				}
				$result['after']             = (int) get_option( 'site_icon', 0 );
				$result['readback_verified'] = true;
				if ( ! $rollback ) {
					$result['_rollback'] = array(
						'action'  => 'media.assign',
						'payload' => array(
							'id'          => $before_value,
							'target_type' => 'site_icon',
							'expected_restored_fingerprint' => Fingerprint::make( array( 'value' => $before ) ),
						),
					);
				}
				return $result;

			default:
				throw new RuntimeException( 'target_type must be featured_image, product_gallery, custom_logo or site_icon. Use acf.update, elementor.patch_element or gutenberg.patch for builder-specific assignments.' );
		}
	}
	/**
	 * Process the media regenerate operation in the Media adapter.
	 *
	 * @param array $payload Requested action payload.
	 * @param array $context Authorized execution context.
	 *
	 * @return array Operation result.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	public function media_regenerate( array $payload, array $context ): array {
		$id = $this->attachment_id( $payload );
		if ( ! current_user_can( 'upload_files' ) || ! current_user_can( 'edit_post', $id ) ) {
			throw new RuntimeException( 'You cannot regenerate this media attachment.' );
		}
		$before = wp_get_attachment_metadata( $id );
		$file   = get_attached_file( $id );
		if ( ! $file || ! is_file( $file ) ) {
			throw new RuntimeException( 'Attachment file is missing.' );
		}
		if ( ! wp_attachment_is_image( $id ) ) {
			throw new RuntimeException( 'Attachment is not an image.' );
		}
		if ( ! empty( $context['rollback_mode'] ) ) {
			return $this->media_regenerate_restore( $id, $payload, $context );
		}
		$before_snapshot = $this->snapshot( $id );
		$rollback        = array(
			'action'  => 'media.regenerate',
			'payload' => array(
				'id'                            => $id,
				'metadata'                      => $before,
				'expected_restored_fingerprint' => Fingerprint::make( $before_snapshot ),
			),
		);
		if ( ! empty( $context['dry_run'] ) ) {
			return array(
				'would_regenerate'     => $id,
				'before'               => $before,
				'_current_fingerprint' => Fingerprint::make( $before ),
				'_rollback'            => $rollback,
			);
		}
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$metadata = wp_generate_attachment_metadata( $id, $file );
		if ( ! is_array( $metadata ) ) {
			throw new RuntimeException( 'Image metadata regeneration failed.' );
		}
		// Generation may already have persisted the identical metadata
		// while creating sub-sizes, in which case the update call reports
		// false for "no change"; the readback comparison below is the gate.
		wp_update_attachment_metadata( $id, $metadata );
		$readback = wp_get_attachment_metadata( $id );
		if ( ! hash_equals( Fingerprint::make( $metadata ), Fingerprint::make( $readback ) ) ) {
			$write_error = new RuntimeException( 'Image metadata regeneration readback did not match the generated metadata.' );
			try {
				wp_update_attachment_metadata( $id, $before );
				$restored = $this->snapshot( $id );
				if ( ! hash_equals( Fingerprint::make( $before_snapshot ), Fingerprint::make( $restored ) ) ) {
					throw new RuntimeException( 'Image metadata regeneration recovery readback did not match the original state.' );
				}
			} catch ( \Throwable $restore_error ) {
				$failure = ChainedFailure::create( 'Media regenerate outcome is unknown; original attachment metadata could not be independently verified.', $restore_error );
				throw $failure;
			}
			$failure = ChainedFailure::create( 'Media regenerate failed; original attachment metadata was restored and independently verified.', $write_error );
			throw $failure;
		}
		$after_snapshot                                    = $this->snapshot( $id );
		$rollback['payload']['expected_after_fingerprint'] = Fingerprint::make( $after_snapshot );
		return array(
			'attachment_id'      => $id,
			'metadata'           => $readback,
			'rollback_supported' => true,
			'readback_verified'  => true,
			'_rollback'          => $rollback,
		);
	}

	/**
	 * Restore the pre-regeneration attachment metadata in rollback mode.
	 *
	 * Runs only as the compensating action of a managed media.regenerate:
	 * the recorded before-metadata is written back through WordPress and
	 * the restored attachment snapshot must match the recorded fingerprint.
	 *
	 * @param int   $id Attachment ID.
	 * @param array $payload Recorded rollback payload.
	 * @param array $context Authorized execution context.
	 *
	 * @return array Operation result.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	private function media_regenerate_restore( int $id, array $payload, array $context ): array {
		$metadata          = $payload['metadata'] ?? null;
		$expected_after    = $payload['expected_after_fingerprint'] ?? null;
		$expected_restored = $payload['expected_restored_fingerprint'] ?? null;
		if ( ! is_array( $metadata ) || ! is_string( $expected_restored ) ||
			( null !== $expected_after && ! is_string( $expected_after ) ) ) {
			throw new RuntimeException( 'Media regenerate recovery state is missing its metadata or fingerprint.' );
		}
		$current = $this->snapshot( $id );
		if ( is_string( $expected_after ) && ! hash_equals( $expected_after, Fingerprint::make( $current ) ) ) {
			throw new RuntimeException( 'Media regenerate recovery state changed since the managed write.' );
		}
		if ( ! empty( $context['dry_run'] ) ) {
			return array(
				'would_restore'        => $id,
				'_current_fingerprint' => Fingerprint::make( $current ),
			);
		}
		wp_update_attachment_metadata( $id, $metadata );
		$restored = $this->snapshot( $id );
		if ( ! hash_equals( $expected_restored, Fingerprint::make( $restored ) ) ) {
			throw new RuntimeException( 'Media regenerate rollback readback did not match the original state.' );
		}
		return array(
			'restored'          => true,
			'readback_verified' => true,
			'fingerprint'       => $expected_restored,
			'attachment_id'     => $id,
			'metadata'          => $restored['metadata'],
		);
	}

	/**
	 * Preserve the legacy PHP entrypoint; delegate to the canonical implementation.
	 *
	 * @param array $payload Requested action payload.
	 * @param array $context Authorized execution context.
	 * @return array Operation result.
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	private function media_rename_compat( array $payload, array $context ): array {
		return $this->media_rename( $payload, $context );
	}
}
