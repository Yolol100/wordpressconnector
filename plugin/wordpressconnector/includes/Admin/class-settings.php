<?php
/**
 * Supports Settings workflows in WordPress administration.
 *
 * @package WordPressConnector
 */

declare( strict_types = 1 );

namespace Webactueel\WordPressConnector\Admin;

use Webactueel\WordPressConnector\Security\NativeOAuthServer;
use Webactueel\WordPressConnector\Security\SitePairing;
use Webactueel\WordPressConnector\Security\OutboundManagementAuthorization;
use Webactueel\WordPressConnector\Security\OutboundManagementRead;
use Webactueel\WordPressConnector\Security\CentralService;
use Webactueel\WordPressConnector\Security\OutboundLocalAuthorization;
use Webactueel\WordPressConnector\Adapters\ConnectionReadinessAdapter;
use Webactueel\WordPressConnector\Runtime\Registry;

require_once __DIR__ . '/trait-settingsmethods.php';

/**
 * Supports Settings workflows in WordPress administration.
 */
final class Settings {
	use SettingsMethods {
		unpaired_notice as unpairedNotice;
		register_page as registerPage;
		enqueue_connection_doctor as enqueueConnectionDoctor;
		save_site_pairing as saveSitePairing;
		create_application_password as createApplicationPassword;
		render_page as renderPage;
	}

	private const PAGE                      = 'wordpressconnector';
	private const DIRECT_MCP_PASSWORD_LABEL = 'WordPress Connector - Direct MCP';

	/**
	 * Canonical runtime registry, no duplicate action list.
	 *
	 * @var Registry|null
	 */
	private ?Registry $registry;

	/**
	 * Initialize the administration screen.
	 *
	 * @param Registry|null $registry Current registered native actions.
	 */
	public function __construct( ?Registry $registry = null ) {
		$this->registry = $registry;
	}

	/**
	 * Register the Settings component actions and handlers.
	 */
	public function register(): void {
		if ( ! is_admin() ) {
			return; }
		add_action( 'admin_menu', array( $this, 'registerPage' ) );
		add_action( 'admin_init', array( $this, 'start_central_after_activation' ) );
		add_action( 'admin_notices', array( $this, 'unpairedNotice' ) );
		add_action( 'admin_post_wpconnector_management_read', array( $this, 'handle_management_read' ) );
		add_action( 'admin_post_wpconnector_site_pairing', array( $this, 'saveSitePairing' ) );
		add_action( 'admin_post_wpconnector_create_application_password', array( $this, 'createApplicationPassword' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueueConnectionDoctor' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_interface' ) );
	}

	/** The legacy admin contracts are preserved for already connected sites. */
	private static function single_connection_profile(): bool {
		return class_exists( NativeOAuthServer::class ) && NativeOAuthServer::central_only_profile();
	}

	/** Begin enrollment after Core completes an ordinary activation redirect. */
	public function start_central_after_activation(): void {
		global $pagenow;
		// The short-lived, per-admin activation record is the trigger; no
		// untrusted activation query parameter is needed for navigation.
		if ( ! self::single_connection_profile() || 'plugins.php' !== $pagenow || 'GET' !== self::request_method()
			|| wp_doing_ajax() || is_network_admin() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$url = NativeOAuthServer::take_central_activation();
		if ( '' === $url ) {
			return;
		}
		$host  = wp_parse_url( $url, PHP_URL_HOST );
		$allow = static function ( array $hosts ) use ( $host ): array {
			$hosts[] = $host;
			return $hosts;
		};
		add_filter( 'allowed_redirect_hosts', $allow );
		$redirected = wp_safe_redirect( $url, 302, 'WordPress Connector' );
		remove_filter( 'allowed_redirect_hosts', $allow );
		if ( $redirected ) {
			exit;
		}
	}

	/**
	 * Preserve existing native authorization without advertising another route.
	 *
	 * @param bool $show_connect Whether this is the primary available connection.
	 */
	private function render_native_connection( bool $show_connect = true ): void {
		$url = NativeOAuthServer::central_connection_url();
		echo '<div class="wpconnector-card"><h3>' . esc_html__( 'Existing central authorization', 'wordpressconnector' ) . '</h3>';
		if ( NativeOAuthServer::is_enabled() ) {
			echo '<p><strong>' . esc_html__( 'Local authorization enabled. Ask ChatGPT to read this website to verify the complete connection.', 'wordpressconnector' ) . '</strong></p>';
		} elseif ( '' === $url ) {
			echo '<p><strong>' . esc_html__( 'Connection unavailable: the approved central site configuration is missing or invalid.', 'wordpressconnector' ) . '</strong></p>';
		} else {
			echo '<p>' . esc_html__( 'Complete the one-time authorization for this website. This ChatGPT connection grants read-only access.', 'wordpressconnector' ) . '</p>';
		}
		if ( $show_connect && '' !== $url ) {
			echo '<p><a class="button button-primary" rel="noreferrer" href="' . esc_url( $url ) . '">' . esc_html__( 'Connect ChatGPT', 'wordpressconnector' ) . '</a></p>';
		}
		if ( NativeOAuthServer::has_prior_approval() ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'wpconnector_native_oauth_mode' );
			echo '<input type="hidden" name="action" value="wpconnector_native_oauth_mode" />';
			echo '<input type="hidden" name="native_oauth_decision" value="disable" />';
			submit_button( __( 'Revoke local ChatGPT access', 'wordpressconnector' ), 'secondary' );
			echo '</form>';
		}
		echo '</div>';
	}

	/** Keep existing GitHub approval independently visible and revocable. */


	/**
	 * Canonical navigation for all profiles and the no-JavaScript fallback.
	 *
	 * @return array<string, string>
	 */


	/**
	 * Load the WordPress-native admin presentation only on this settings screen.
	 * React handles navigation; existing nonce-protected PHP forms remain canonical.
	 *
	 * @param string $hook Current admin screen.
	 */
	public function enqueue_admin_interface( string $hook ): void {
		if ( 'settings_page_' . self::PAGE !== $hook || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_enqueue_style(
			'wpconnector-admin-ui',
			plugins_url( 'assets/admin-ui.css', WPCONNECTOR_FILE ),
			array( 'wp-components' ),
			WPCONNECTOR_VERSION
		);
		wp_enqueue_script(
			'wpconnector-admin-ui',
			plugins_url( 'assets/admin-ui.js', WPCONNECTOR_FILE ),
			array( 'wp-element', 'wp-components', 'wp-icons', 'wp-dataviews' ),
			WPCONNECTOR_VERSION,
			true
		);
	}

	/**
	 * Read a validated request method for administration-only write handlers.
	 */
	private static function request_method(): string {
		return isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] )
			? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) )
			: '';
	}

	/**
	 * Local connection panel. Existing native approvals remain visible and
	 * revocable, but never advertise a second connection for a managed site.
	 */


	/** Process the separate native management inventory owner form. */
	public function handle_management_read(): void {
		if ( ! OutboundReadAdmin::available() || null === $this->registry || 'POST' !== self::request_method() ) {
			wp_die( 'Geen toegang.' );
		}
		check_admin_referer( 'wpconnector_management_read:' . OutboundManagementAuthorization::revocation_epoch() );
		$decision = isset( $_POST['wpconnector_management_decision'] ) && is_string( $_POST['wpconnector_management_decision'] )
			? sanitize_key( wp_unslash( $_POST['wpconnector_management_decision'] ) ) : '';
		$status   = 'unavailable';
		if ( 'revoke' === $decision ) {
			$status = OutboundManagementRead::revoke();
		} elseif ( 'approve_all' === $decision ) {
			$bulk = OutboundManagementAuthorization::bulk_selection( $this->registry );
			if ( $bulk ) {
				check_admin_referer( 'wpconnector_management_all:' . $bulk['fingerprint'], 'wpconnector_management_all_nonce' );
				$status = OutboundManagementRead::save_selection( $this->registry, $bulk['actions'] );
				if ( in_array( $status, array( 'approved', 'unchanged' ), true ) && OutboundManagementRead::synchronize( $this->registry ) ) {
					$status = 'synchronized';
				}
			}
		}
		$url = add_query_arg( 'wpconnector_management_status', $status, admin_url( 'options-general.php?page=wordpressconnector' ) );
		$url = add_query_arg( '_wpnonce', wp_create_nonce( 'wpconnector_management_status:' . $status ), $url );
		wp_safe_redirect( $url, 303, 'WordPress Connector' );
		exit;
	}

	/** Show the fixed full management profile, not individual permission switches. */


	/**
	 * Native WordPress screens retain their own capabilities, forms and
	 * nonces. The catalog below documents registered actions, not grants.
	 */


	/**
	 * Render the original GitHub pairing and release controls.
	 *
	 * @param bool $paired Whether site approval is recorded.
	 */


	/**
	 * Keep credential creation secondary and preserve security prerequisites.
	 *
	 * @param array $checks Installation prerequisite results.
	 * @param bool  $legacy Whether the old Elementor bridge is active.
	 * @param bool  $managed Whether the central connection is preferred.
	 */


	/**
	 * Guided setup does not create OAuth credentials, trigger backups,
	 * connect hosting accounts, or claim that a staging restore was tested.
	 * It reuses the private read-only connector readiness facts.
	 */
	private function render_connection_recovery_guide(): void {
		$status   = ( new ConnectionReadinessAdapter() )->inspect();
		$site     = $status['wordpress'];
		$oauth    = $status['chatgpt'];
		$recovery = $status['recovery'];

		echo '<div class="wpconnector-card wpconnector-oauth-card">';
		$this->render_native_oauth_controls();
		echo '</div>';
		echo '<div class="wpconnector-card"><h3>' . esc_html__( 'MCP address and browser check', 'wordpressconnector' ) . '</h3>';
		echo '<p>' . esc_html__( 'This page tests only WordPress data; it cannot log in to ChatGPT or prove that an offsite backup can be restored.', 'wordpressconnector' ) . '</p>';
		echo '<div class="wpconnector-connection-doctor">';
		echo '<p><label for="wpconnector-mcp-address"><strong>' . esc_html__( 'Your WordPress MCP endpoint', 'wordpressconnector' ) . '</strong></label></p>';
		echo '<input id="wpconnector-mcp-address" class="regular-text" readonly="readonly" type="url" value="' . esc_attr( rest_url( 'webactueel-wordpress-connector/v1/mcp' ) ) . '" />';
		echo '<p class="wpconnector-doctor-actions"><button type="button" class="button button-secondary" id="wpconnector-copy-mcp">' . esc_html__( 'Copy endpoint', 'wordpressconnector' ) . '</button> ';
		echo '<button type="button" class="button button-secondary" id="wpconnector-test-mcp">' . esc_html__( 'Test MCP connection from this WordPress browser', 'wordpressconnector' ) . '</button></p>';
		echo '<p role="status" aria-live="polite" id="wpconnector-mcp-doctor-result"></p>';
		echo '<p><small>' . esc_html__( 'This test only uses your current signed-in WordPress session. It does NOT connect ChatGPT, authorize OAuth, test public access from ChatGPT, or make changes.', 'wordpressconnector' ) . '</small></p>';
		echo '<p>' . esc_html__( 'ChatGPT error: This app does not provide a browser configuration URL? This is a ChatGPT app/reconnect setting, not the WordPress MCP address. Do not use Configure browser. In ChatGPT Plugins, add a new custom MCP server with the MCP endpoint shown above and OAuth, then verify the new connection before removing the old one. Updating WordPress alone cannot repair a cached ChatGPT app.', 'wordpressconnector' ) . '</p>';
		echo '</div></div>';
		echo '<details class="wpconnector-disclosure"><summary>' . esc_html__( 'ChatGPT connection and recovery setup', 'wordpressconnector' ) . '</summary>';
		echo '<table class="widefat striped wpconnector-table"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Setup step', 'wordpressconnector' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Current evidence', 'wordpressconnector' ) . '</th>';
		echo '</tr></thead><tbody>';

		$rows = array(
			__( 'HTTPS for WordPress and MCP', 'wordpressconnector' ) =>
				$site['https_ready'] ? __( 'Available', 'wordpressconnector' ) : __( 'Needs attention', 'wordpressconnector' ),
			__( 'GitHub site pairing', 'wordpressconnector' ) =>
				$site['github_pairing_recorded'] ? __( 'Recorded in WordPress (remote OIDC requires its own test)', 'wordpressconnector' ) : __( 'Not recorded', 'wordpressconnector' ),
			__( 'Direct ChatGPT OAuth', 'wordpressconnector' ) =>
				$oauth['oauth_21_ready'] ? __( 'Verified', 'wordpressconnector' ) : ( ! empty( $oauth['oauth_provider_configured'] ) ? __( 'OAuth resource configured; external login and consent have not been verified', 'wordpressconnector' ) : __( 'Not configured: enable WordPress-hosted OAuth or configure a trusted external provider', 'wordpressconnector' ) ),
			__( 'Full database and files backup', 'wordpressconnector' ) =>
				__( 'Not independently verified', 'wordpressconnector' ),
			__( 'Copy stored outside this hosting account', 'wordpressconnector' ) =>
				__( 'Not independently verified', 'wordpressconnector' ),
			__( 'Full restore tested on staging', 'wordpressconnector' ) =>
				__( 'Not independently verified', 'wordpressconnector' ),
		);
		foreach ( $rows as $label => $value ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
		}
		echo '</tbody></table>';

		$providers = $recovery['active_backup_plugins_detected'];
		if ( count( $providers ) > 0 ) {
			echo '<p>' . esc_html__( 'Active backup plugin detected (not proof of a usable backup):', 'wordpressconnector' ) . ' <strong>' . esc_html( implode( ', ', $providers ) ) . '</strong>.</p>';
		} else {
			echo '<p>' . esc_html__( 'No recognized backup plugin is active. Your hosting company may still provide backups; WordPress cannot verify their contents or restore status by itself.', 'wordpressconnector' ) . '</p>';
		}

		echo '<ol>';
		echo '<li>' . esc_html__( 'Enable the WordPress-hosted OAuth server here, or configure a trusted external OAuth provider. Then use explicit WordPress consent with PKCE. Never share Application Passwords.', 'wordpressconnector' ) . '</li>';
		echo '<li>' . esc_html__( 'In a ChatGPT workspace that permits custom MCP connections, an admin must add the HTTPS MCP endpoint and approve OAuth linking.', 'wordpressconnector' ) . '</li>';
		echo '<li>' . esc_html__( 'Configure a full backup with the hosting or backup provider: files plus database, with an independent offsite copy.', 'wordpressconnector' ) . '</li>';
		echo '<li>' . esc_html__( 'Restore that backup on a separate staging site and confirm that content, files, plugins and the database are intact before high-risk writes.', 'wordpressconnector' ) . '</li>';
		echo '</ol>';
		echo '<p><a href="' . esc_url( admin_url( 'plugins.php' ) ) . '">' . esc_html__( 'Review backup plugins', 'wordpressconnector' ) . '</a> | ';
		echo '<a href="' . esc_url( 'https://help.openai.com/en/articles/12584461-connecting-custom-mcp-servers-in-chatgpt' ) . '">' . esc_html__( 'Official ChatGPT MCP connection instructions', 'wordpressconnector' ) . '</a> | ';
		echo '<a href="' . esc_url( 'https://developer.wordpress.org/advanced-administration/security/backup/' ) . '">' . esc_html__( 'WordPress full-site backup guidance', 'wordpressconnector' ) . '</a></p>';
		echo '<p><strong>' . esc_html__( 'High-risk actions must remain on a tested staging and backup path.', 'wordpressconnector' ) . '</strong> ';
		echo esc_html__( 'An installed backup plugin, the WordPress temporary update backup, or a green CI run are not proof that a complete site can be restored.', 'wordpressconnector' ) . '</p>';
		echo '</details>';
	}

	/**
	 * Render the opt-in native OAuth status and administrator controls.
	 */
	private function render_native_oauth_controls(): void {
		$enabled          = NativeOAuthServer::is_enabled();
		$prior_approval   = NativeOAuthServer::has_prior_approval();
		$revocation_ready = $enabled || $prior_approval;
		echo '<h3>' . esc_html__( 'WordPress-hosted ChatGPT OAuth (explicit consent)', 'wordpressconnector' ) . '</h3>';
		echo '<p>' . esc_html__( 'No additional provider account or API key is needed. Only your signed-in administrator account can approve a ChatGPT connection. Read-only access is the default; file editing requires an independently approved staging-only scope. OAuth does not authorize content updates or plugin installs.', 'wordpressconnector' ) . '</p>';
		if ( NativeOAuthServer::staging_files_enabled() && ( current_user_can( 'edit_plugins' ) || current_user_can( 'edit_themes' ) ) ) {
			echo '<p><strong>' . esc_html__( 'Staging file-edit scope available', 'wordpressconnector' ) . '</strong>: ' . esc_html__( 'A new ChatGPT OAuth approval must explicitly include wpconnector:files. Existing read-only grants do not gain file-write permissions automatically.', 'wordpressconnector' ) . '</p>';
		} elseif ( NativeOAuthServer::staging_files_enabled() ) {
			echo '<p>' . esc_html__( 'Staging file editing is configured, but your WordPress account has no plugin/theme file-editor permission. ChatGPT can still connect read-only. WordPress security remains enforced.', 'wordpressconnector' ) . '</p>';
		}
		if ( defined( 'WPCONNECTOR_OAUTH_ISSUER' ) ) {
			echo '<p>' . esc_html__( 'An external OAuth provider is already configured. Native OAuth cannot be enabled at the same time.', 'wordpressconnector' ) . '</p>';
			if ( ! $prior_approval ) {
				return;
			}
			echo '<p>' . esc_html__( 'A previous native OAuth approval is still stored. Revoke it to prevent old grants from becoming active again when external OAuth is removed.', 'wordpressconnector' ) . '</p>';
		}
		$managed_connection = '';
		if ( ! $revocation_ready ) {
			$managed_connection = NativeOAuthServer::central_connection_url();
			if ( '' !== $managed_connection ) {
				echo '<p>' . esc_html__( 'Use the existing Webactueel connector with separate read-only approval for this website. No wp-config.php changes are required for managed registration.', 'wordpressconnector' ) . '</p>';
				echo '<p><a class="button button-primary" rel="noreferrer" href="' . esc_url( $managed_connection ) . '">' . esc_html__( 'Connect ChatGPT', 'wordpressconnector' ) . '</a></p>';
			}
		}
		$state = $enabled ? __( 'Enabled: consent required for each link', 'wordpressconnector' ) : ( $prior_approval ? __( 'Inactive: revoke previous native approval', 'wordpressconnector' ) : __( 'Disabled', 'wordpressconnector' ) );
		echo '<p><strong>' . esc_html( $state ) . '</strong></p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'wpconnector_native_oauth_mode' );
		echo '<input type="hidden" name="action" value="wpconnector_native_oauth_mode" />';
		echo '<input type="hidden" name="native_oauth_decision" value="' . esc_attr( $revocation_ready ? 'disable' : 'enable' ) . '" />';
		submit_button(
			$revocation_ready
			? __( 'Disable and revoke all ChatGPT OAuth tokens', 'wordpressconnector' )
			: __( 'Enable WordPress-hosted OAuth', 'wordpressconnector' ),
			$revocation_ready || '' !== $managed_connection ? 'secondary' : 'primary'
		);
		echo '</form>';
		if ( $enabled ) {
			$central_connection = NativeOAuthServer::central_connection_url();
			if ( '' !== $central_connection ) {
				echo '<p>' . esc_html__( 'Connect this approved staging site to the existing Webactueel Management app. Sign in centrally and approve read-only WordPress access.', 'wordpressconnector' ) . '</p>';
				echo '<p><a class="button button-primary" rel="noreferrer" href="' . esc_url( $central_connection ) . '">' . esc_html__( 'Connect Webactueel Management', 'wordpressconnector' ) . '</a></p>';
			}
			echo '<p><strong>' . esc_html__( 'Authorization server', 'wordpressconnector' ) . ':</strong> <code>' . esc_html( NativeOAuthServer::discovery_url() ) . '</code></p>';
			echo '<p>' . esc_html__( 'Tokens expire after 15 minutes and rotate on refresh. Disable OAuth here to immediately revoke all previously issued connections. Live ChatGPT consent must be tested separately.', 'wordpressconnector' ) . '</p>';
			echo '<details class="wpconnector-disclosure"><summary>' . esc_html__( 'Custom ChatGPT callback (advanced)', 'wordpressconnector' ) . '</summary>';
			echo '<p>' . esc_html__( 'Use only the exact callback URL shown in the ChatGPT plugin settings when your custom plugin uses a user-provided OAuth client. Saving a new callback revokes existing native OAuth tokens.', 'wordpressconnector' ) . '</p>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'wpconnector_native_oauth_mode' );
			echo '<input type="hidden" name="action" value="wpconnector_native_oauth_mode" />';
			echo '<input type="hidden" name="native_oauth_decision" value="register_redirect" />';
			echo '<p><label for="wpconnector_native_oauth_redirect">' . esc_html__( 'Exact ChatGPT callback URL', 'wordpressconnector' ) . '</label></p>';
			echo '<p><input class="regular-text" type="url" id="wpconnector_native_oauth_redirect" name="native_oauth_redirect" value="' . esc_attr( NativeOAuthServer::registered_redirect() ) . '" required /></p>';
			submit_button( __( 'Register callback and revoke existing tokens', 'wordpressconnector' ), 'secondary' );
			echo '</form></details>';
		}
	}

	/** Report whether the legacy OAuth bridge is active. */


}
