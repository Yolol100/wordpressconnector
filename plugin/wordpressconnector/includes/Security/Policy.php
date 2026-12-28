<?php
/**
 * Applies Policy safeguards to connector operations.
 *
 * @package WordPressConnector
 */

declare( strict_types = 1 );

namespace Webactueel\WordPressConnector\Security;

use RuntimeException;

require_once __DIR__ . '/trait-policymethods.php';

/**
 * Applies Policy safeguards to connector operations.
 */
final class Policy {
	/** Exact write-to-restore bindings supported by the signed central queue. */
	public const MANAGEMENT_RESTORE_ACTIONS = array(
		'site.identity.update'             => 'site.identity.restore',
		'yoast.snippet.update'             => 'yoast.snippet.restore',
		'acf.update'                       => 'acf.update',
		'acf.schema.create_field_group'    => 'acf.schema.delete_field_group',
		'acf.schema.delete_field_group'    => 'acf.schema.create_field_group',
		'elementor.patch_element'          => 'elementor.replace_document',
		'elementor.replace_document'       => 'elementor.replace_document',
		'elementor.form_upsert'            => 'elementor.replace_document',
		'yoast.update'                     => 'yoast.update',
		'yoast.site_representation.update' => 'yoast.site_representation.restore',
		'gtranslate.settings.update'       => 'gtranslate.settings.restore',
		'optimizer.settings.update'        => 'optimizer.settings.restore',
		'woocommerce.settings.update'      => 'woocommerce.settings.restore',
		'woocommerce.product.update'       => 'woocommerce.product.update',
		'woocommerce.product.create'       => 'woocommerce.product.delete',
		'woocommerce.product.delete'       => 'woocommerce.product.create',
		'media.update'                     => 'media.update',
		'media.assign'                     => 'media.assign',
		'media.import'                     => 'post.trash',
		'media.rename'                     => 'media.rename',
		'media.regenerate'                 => 'media.regenerate',
		'gutenberg.patch'                  => 'gutenberg.replace',
		'gutenberg.replace'                => 'gutenberg.replace',
		'site_editor.template.update'      => 'site_editor.template.restore',
		'site_editor.global_styles.update' => 'site_editor.global_styles.restore',
		'settings.update'                => 'settings.restore',
		'theme_mod.remove'               => 'theme_mod.update',
		'filesystem.create_text'         => 'filesystem.delete_text',
		'filesystem.write_text'          => 'filesystem.write_text',
		'filesystem.delete_text'         => 'filesystem.create_text',
		'option.update'                  => 'option.update',
		'option.delete'                  => 'option.update',
		'role.create'                    => 'role.delete',
		'role.update'                    => 'role.update',
		'role.delete'                    => 'role.create',
		'widget.update'                  => 'widget.update',
		'menu.item_delete'               => 'menu.item_restore',
		'menu.delete'                    => 'menu.delete_restore',
		'menu.item_upsert'               => 'menu.item_upsert',
		'post.revisions_prune'          => 'post.revisions_restore',
		'term.delete'                    => 'term.delete_restore',
		'widget.instance'                => 'widget.instance',
		'comment.moderate'               => 'comment.update',
		'shop.order_update'              => 'shop.order_update',
		'shop.coupon'                    => 'shop.coupon',
		'plugin.update'                  => 'recovery.restore',
		'theme.update'                   => 'recovery.restore',

	);

	use PolicyMethods {
		assert_public_action_target as assertPublicActionTarget;
		assert_post_readable as assertPostReadable;
		assert_key_allowed as assertKeyAllowed;
		assert_meta_key_allowed as assertMetaKeyAllowed;
		assert_option_key_allowed as assertOptionKeyAllowed;
		public_repository_context as publicRepositoryContext;
	}

	private const SENSITIVE_POST_TYPES = array(
		'shop_order',
		'shop_order_refund',
		'shop_subscription',
		'wp_user_request',
	);

	private const BLOCKED_OPTION_KEYS = array(
		'active_plugins',
		'active_sitewide_plugins',
		'allowedthemes',
		'cron',
		'current_theme',
		'default_role',
		'home',
		'recently_activated',
		'rewrite_rules',
		'site_admins',
		'siteurl',
		'stylesheet',
		'template',
		'uninstall_plugins',
		'upload_path',
		'upload_url_path',
		'users_can_register',
		'wp_user_roles',
	);

	private const AUTO_ENABLED_FLAGS = array(
		'WPCONNECTOR_ALLOW_WRITES',
		'WPCONNECTOR_ALLOW_PRIVILEGED',
		'WPCONNECTOR_ALLOW_SENSITIVE',
		'WPCONNECTOR_ALLOW_SYSTEM_UPDATES',
		'WPCONNECTOR_ALLOW_FILESYSTEM_WRITES',
	);

	private const PUBLIC_REPOSITORY_ACTIONS = array(
		'post.list',
		'post.get',
		'core.inspect',
		'post.update',
		'post.literal_replace',
		'plugin.audit.inspect',
		'site.identity.inspect',
		'site.identity.update',
		'gtranslate.settings.inspect',
		'gtranslate.settings.update',
		'yoast.site_representation.inspect',
		'yoast.site_representation.update',
		'yoast.snippet.inspect',
		'yoast.snippet.update',
		'yoast.templates.inspect',
		'yoast.templates.update',
		'acf.update',
		'acf.portfolio_stats_update',
		'portfolio.case_text_update',
		'acf.field_groups',
		'acf.schema.ensure_text_fields',
		'elementor.inspect',
		'elementor.patch_element',
		'elementor.header_links.replace',
		'elementor.header_links.inspect',
		'connector.batch',
		'connector.read_batch',
		'connector.rollback',
		'connector.update.check',
		'connector.update.apply',
		'code_snippets.patch',
		'maintenance.cache_capabilities',
		'maintenance.cache_flush',
		'custom_css.inspect',
		'custom_css.patch',
		'plugin.install_package',
		'theme.install_package',
	);

	/**
	 * Runtime public repository maintained by the connector.
	 *
	 * @var ?bool
	 */
	private static ?bool $runtime_public_repository = null;
	/**
	 * Request confirmed maintained by the connector.
	 *
	 * @var bool
	 */
	private static bool $request_confirmed = false;

	/**
	 * Ensure action allowed for the Policy component.
	 *
	 * @param array $descriptor Input for the operation.
	 * @param bool  $dryRun Input for the operation.
	 * @param bool  $confirm Input for the operation.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	public static function assertActionAllowed( array $descriptor, bool $dryRun, bool $confirm ): void {
		self::$request_confirmed = $confirm;

		if ( self::publicRepositoryContext() ) {
			$action = isset( $descriptor['name'] ) ? (string) $descriptor['name'] : '';
			if ( ! in_array( $action, self::PUBLIC_REPOSITORY_ACTIONS, true ) ) {
				throw new RuntimeException( 'Action is not allowed in public-repository mode: ' . esc_html( $action ) );
			}
		}

		if ( ! empty( $descriptor['sensitive'] ) ) {
			if ( self::publicRepositoryContext() ) {
				throw new RuntimeException( 'Sensitive actions are blocked in public-repository mode.' );
			}
			if ( ! self::flag( 'WPCONNECTOR_ALLOW_SENSITIVE' ) ) {
				throw new RuntimeException( 'Sensitive actions are disabled by server policy.' );
			}
			if ( ! $confirm ) {
				throw new RuntimeException( 'Sensitive actions require confirm=true for the current request.' );
			}
		}

		if ( ! empty( $descriptor['privileged'] ) ) {
			if ( self::publicRepositoryContext() && empty( $descriptor['public_repository_safe'] ) ) {
				throw new RuntimeException( 'Privileged actions are blocked in public-repository mode unless explicitly marked public_repository_safe.' );
			}
			if ( ! self::flag( 'WPCONNECTOR_ALLOW_PRIVILEGED' ) ) {
				throw new RuntimeException( 'Privileged actions are disabled by server policy.' );
			}
		}

		if ( ! empty( $descriptor['capability'] ) ) {
			$capability = (string) $descriptor['capability'];
			if ( ! function_exists( 'current_user_can' ) || ! current_user_can( $capability ) ) {
				throw new RuntimeException( 'Current user lacks the required WordPress capability: ' . esc_html( $capability ) . '.' );
			}
		}

		if ( ! empty( $descriptor['system_update'] ) && ! self::flag( 'WPCONNECTOR_ALLOW_SYSTEM_UPDATES' ) ) {
			throw new RuntimeException( 'System update actions are disabled by server policy.' );
		}

		if ( empty( $descriptor['mutation'] ) || $dryRun ) {
			return;
		}
		if ( ! $confirm ) {
			throw new RuntimeException( 'Mutation requires confirm=true.' );
		}
		if ( ! self::flag( 'WPCONNECTOR_ALLOW_WRITES' ) ) {
			throw new RuntimeException( 'Writes are disabled by server policy.' );
		}
	}

	/**
	 * Ensure public content target for the Policy component.
	 *
	 * @param \WP_Post $post Input for the operation.
	 * @param bool     $requiresEdit Input for the operation.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	public static function assertPublicContentTarget( \WP_Post $post, bool $requiresEdit = false ): void {
		self::assertReadablePostType( (string) $post->post_type );
		$post_type = get_post_type_object( (string) $post->post_type );
		if ( ! $post_type || ! $post_type->public ) {
			throw new RuntimeException( 'Only public post types may be targeted in public-repository mode.' );
		}
		if ( 'publish' !== (string) $post->post_status || '' !== (string) $post->post_password ) {
			throw new RuntimeException( 'Only published, non-password-protected public content may be targeted in public-repository mode.' );
		}
		if ( $requiresEdit && ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'edit_post', (int) $post->ID ) ) ) {
			throw new RuntimeException( 'Current user lacks permission to edit the public connector target.' );
		}
	}

	/**
	 * Ensure readable post type for the Policy component.
	 *
	 * @param string $postType Input for the operation.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	public static function assertReadablePostType( string $postType ): void {
		if ( in_array( $postType, self::SENSITIVE_POST_TYPES, true ) && ! self::sensitive_export_allowed() ) {
			throw new RuntimeException( 'Sensitive post type export requires confirm=true on a non-public transport.' );
		}
		if ( (bool) preg_match( '/(medical|patient|intake|consult|questionnaire|prescription|submission|order_request)/i', $postType ) && ! self::sensitive_export_allowed() ) {
			throw new RuntimeException( 'Potentially sensitive post type export requires confirm=true on a non-public transport.' );
		}
	}

	/**
	 * Ensure local asset path for the Policy component.
	 *
	 * @param string $path Input for the operation.
	 * @param string $assetRoot Input for the operation.
	 *
	 * @return string Operation result.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	public static function assertLocalAssetPath( string $path, string $assetRoot ): string {
		// Reject lexical symlinks before realpath() erases the path components.
		$base = rtrim( $assetRoot, DIRECTORY_SEPARATOR );
		if ( '' === $base || ( $path !== $base && 0 !== strpos( $path, $base . DIRECTORY_SEPARATOR ) ) ) {
			throw new RuntimeException( 'Asset path does not belong to the request root.' );
		}
		$cursor = $path;
		while ( $cursor !== $base ) {
			if ( is_link( $cursor ) ) {
				throw new RuntimeException( 'Symlink assets are not allowed.' );
			}
			$parent = dirname( $cursor );
			if ( $cursor === $parent ) {
				throw new RuntimeException( 'Asset path does not belong to the request root.' );
			}
			$cursor = $parent;
		}
		if ( is_link( $base ) ) {
			throw new RuntimeException( 'Symlink assets are not allowed.' );
		}
		$root = realpath( $assetRoot );
		$real = realpath( $path );
		if ( false === $root || false === $real ) {
			throw new RuntimeException( 'Asset path does not exist.' );
		}
		$root = rtrim( $root, DIRECTORY_SEPARATOR );
		if ( $real !== $root && 0 !== strpos( $real, $root . DIRECTORY_SEPARATOR ) ) {
			throw new RuntimeException( 'Asset path escapes the allowed asset root.' );
		}
		return $real;
	}


	/**
	 * Return the exact recovery action for a central managed write.
	 *
	 * @param string $action Source action.
	 * @param array  $payload Source payload.
	 * @return string|null Required recovery action.
	 */
	public static function management_restore_action( string $action, array $payload = array() ): ?string {
		if ( 'menu.item_upsert' === $action ) {
			return (int) ( $payload['item_id'] ?? 0 ) > 0 ? 'menu.item_upsert' : 'menu.item_delete';
		}
		return self::MANAGEMENT_RESTORE_ACTIONS[ $action ] ?? null;
	}

	/**
	 * Process the redact operation in the Policy component.
	 *
	 * @param mixed $value Input for the operation.
	 *
	 * @return mixed Operation result.
	 */
	public static function redact( $value ) {
		if ( ! is_array( $value ) ) {
			return $value; }
		$redacted = array();
		foreach ( $value as $key => $item ) {
			$name = (string) $key;
			if ( (bool) preg_match( '/(password|passwd|secret|token|api[_-]?key|private[_-]?key|consumer_secret|authorization|cookie)/i', $name ) ) {
				$redacted[ $key ] = '[redacted]';
				continue;
			}
			$redacted[ $key ] = self::redact( $item );
		}
		return $redacted;
	}

	/**
	 * Process the set public repository context operation in the Policy component.
	 *
	 * @param bool $isPublic Input for the operation.
	 */
	public static function setPublicRepositoryContext( bool $isPublic ): void {
		self::$runtime_public_repository = $isPublic; }

	/**
	 * Process the flag operation in the Policy component.
	 *
	 * @param string $name Input for the operation.
	 *
	 * @return bool Operation result.
	 */
	public static function flag( string $name ): bool {
		if ( defined( $name ) ) {
			return self::truthy( constant( $name ) ); }
		$environment = getenv( $name );
		if ( false !== $environment && '' !== (string) $environment ) {
			return self::truthy( $environment ); }
		if ( in_array( $name, self::AUTO_ENABLED_FLAGS, true ) ) {
			return true; }
		return false;
	}

	/**
	 * Process the truthy operation in the Policy component.
	 *
	 * @param mixed $value Input for the operation.
	 *
	 * @return bool Operation result.
	 */
	private static function truthy( $value ): bool {
		if ( true === $value || 1 === $value ) {
			return true; }
		return in_array( strtolower( (string) $value ), array( '1', 'true', 'yes', 'on' ), true );
	}

	/**
	 * Process the sensitive export allowed operation in the Policy component.
	 *
	 * @return bool Operation result.
	 */
	private static function sensitive_export_allowed(): bool {
		return self::$request_confirmed && ! self::publicRepositoryContext() && self::flag( 'WPCONNECTOR_ALLOW_SENSITIVE' );
	}
}
