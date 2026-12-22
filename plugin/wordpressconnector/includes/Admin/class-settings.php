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
	private function render_retained_github_approval(): void {
		if ( ! SitePairing::has_stored_approval() ) {
			return;
		}
		echo '<div class="wpconnector-card"><h2>' . esc_html__( 'Existing GitHub Actions authorization', 'wordpressconnector' ) . '</h2>';
		$status = SitePairing::pairedAdministratorId() > 0
			? __( 'Your existing GitHub authorization has not changed.', 'wordpressconnector' )
			: __( 'The stored GitHub authorization is no longer valid for this site.', 'wordpressconnector' );
		echo '<p>' . esc_html( $status ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'wpconnector_site_pairing' );
		echo '<input type="hidden" name="action" value="wpconnector_site_pairing" />';
		echo '<input type="hidden" name="pairing_decision" value="disable" />';
		submit_button( __( 'Revoke GitHub Actions access', 'wordpressconnector' ), 'secondary' );
		echo '</form></div>';
	}

	/**
	 * Canonical navigation for all profiles and the no-JavaScript fallback.
	 *
	 * @return array<string, string>
	 */
	private static function navigation_tabs(): array {
		return array(
			'chatgpt'    => __( 'Verbinding', 'wordpressconnector' ),
			'management' => __( 'Beheer', 'wordpressconnector' ),
			'advanced'   => __( 'Geavanceerd', 'wordpressconnector' ),
		);
	}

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
			array( 'wp-element', 'wp-components' ),
			WPCONNECTOR_VERSION,
			true
		);
		$tab_config = array();
		foreach ( self::navigation_tabs() as $name => $title ) {
			$tab_config[] = array(
				'name'  => $name,
				'title' => $title,
			);
		}
		wp_localize_script(
			'wpconnector-admin-ui',
			'WPConnectorAdminUI',
			array(
				'tabs'     => $tab_config,
				'navLabel' => __( 'WordPress Connector', 'wordpressconnector' ),
				'search'   => __( 'Zoek acties', 'wordpressconnector' ),
				'all'      => __( 'Alle onderdelen', 'wordpressconnector' ),
				'kind'     => __( 'Actietype', 'wordpressconnector' ),
				'allKinds' => __( 'Alle acties', 'wordpressconnector' ),
				'read'     => __( 'Lezen', 'wordpressconnector' ),
				'write'    => __( 'Wijzigen', 'wordpressconnector' ),
				'visible'  => __( 'Zichtbare acties', 'wordpressconnector' ),
				'clear'    => __( 'Filters wissen', 'wordpressconnector' ),
				'empty'    => __( 'Geen acties gevonden. Pas de zoekterm of filters aan.', 'wordpressconnector' ),
			)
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
	private function render_connections(): void {
		$outbound = class_exists( OutboundReadAdmin::class ) && OutboundReadAdmin::available();
		if ( $outbound ) {
			OutboundReadAdmin::render();
			// The connection form owns both site consent and revocation.
		} elseif ( self::single_connection_profile() ) {
			$this->render_native_connection();
		} else {
			$this->render_connection_recovery_guide();
		}
	}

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
	private function render_management_read(): void {
		if ( null === $this->registry || ! class_exists( OutboundManagementRead::class ) ) {
			return;
		}
		$catalog  = OutboundManagementAuthorization::catalog( $this->registry );
		$stored   = OutboundManagementAuthorization::has_consent();
		$bulk     = OutboundManagementAuthorization::bulk_selection( $this->registry );
		$approved = $stored ? OutboundManagementAuthorization::approved_actions( $this->registry ) : array();
		$complete = $bulk && OutboundManagementAuthorization::selection_is_current( $this->registry, $bulk['actions'] );
		if ( ! $catalog && ! $stored ) {
			return;
		}
		$eligible_count = count( $bulk['actions'] ?? array() );
		$local_count    = count( $approved );
		$profile_state  = $complete ? __( 'Lokaal actief', 'wordpressconnector' ) : __( 'Autorisatie nodig', 'wordpressconnector' );
		echo '<section class="wpconnector-card wpconnector-profile" aria-labelledby="wpconnector-profile-title">';
		echo '<div class="wpconnector-card-heading"><div>';
		echo '<h3 id="wpconnector-profile-title">' . esc_html__( 'Beheer met ChatGPT', 'wordpressconnector' ) . '</h3></div>';
		echo '<span class="wpconnector-status ' . ( $complete ? 'is-ready' : 'is-pending' ) . '">' . esc_html( $profile_state ) . '</span></div>';
		echo '<p>' . esc_html__( 'Alle beschikbare beheeracties vormen één profiel. Je hoeft geen rechten afzonderlijk te selecteren.', 'wordpressconnector' ) . '</p>';
		$status = isset( $_GET['wpconnector_management_status'] ) && is_string( $_GET['wpconnector_management_status'] ) ? sanitize_key( wp_unslash( $_GET['wpconnector_management_status'] ) ) : '';
		if ( isset( $_GET['_wpnonce'] ) && is_string( $_GET['_wpnonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'wpconnector_management_status:' . $status ) ) {
			$messages = array(
				'synchronized'      => __( 'Beheerprofiel centraal gesynchroniseerd. Centrale schrijftoestemming en OAuth blijven afzonderlijk vereist.', 'wordpressconnector' ),
				'approved'          => __( 'Beheerprofiel lokaal geautoriseerd. Centrale synchronisatie is nog niet bevestigd.', 'wordpressconnector' ),
				'unchanged'         => __( 'Het beheerprofiel is al geldig. Er is niets gewijzigd.', 'wordpressconnector' ),
				'revoked_not_saved' => __( 'De oude toestemming is ingetrokken, maar het nieuwe profiel is niet opgeslagen.', 'wordpressconnector' ),
				'revoked'           => __( 'Lokale toestemming ingetrokken en centrale intrekking bevestigd.', 'wordpressconnector' ),
				'local_revoked'     => __( 'Lokaal ingetrokken. Centrale bevestiging ontbreekt; eerder ontvangen resultaten kunnen kort beschikbaar blijven.', 'wordpressconnector' ),
				'unconfirmed'       => __( 'Intrekking niet bevestigd. Controleer de huidige status.', 'wordpressconnector' ),
				'unavailable'       => __( 'Toestemming niet gewijzigd.', 'wordpressconnector' ),
			);
			if ( isset( $messages[ $status ] ) ) {
				$notice_type = in_array( $status, array( 'approved', 'unchanged', 'revoked', 'synchronized' ), true ) ? 'success' : 'warning';
				echo '<div class="notice notice-' . esc_attr( $notice_type ) . ' inline"><p role="status">' . esc_html( $messages[ $status ] ) . '</p></div>';
			}
		}
		if ( ! $complete ) {
			echo '<p>' . esc_html__( 'Activeer het beheerprofiel alleen als je deze website via ChatGPT wilt laten beheren.', 'wordpressconnector' ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'Lokale beheerrechten zijn geldig. Centrale toegang wordt afzonderlijk gecontroleerd.', 'wordpressconnector' ) . '</p>';
		}
		echo '<p class="description">' . esc_html__( 'Toegang is gebonden aan deze website en vervalt uiterlijk na 30 dagen. Je kunt de toegang altijd intrekken.', 'wordpressconnector' ) . '</p>';
		if ( $bulk && ! $complete ) {
			echo '<form class="wpconnector-profile-actions" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'wpconnector_management_read:' . OutboundManagementAuthorization::revocation_epoch() );
			wp_nonce_field( 'wpconnector_management_all:' . $bulk['fingerprint'], 'wpconnector_management_all_nonce', false );
			echo '<input type="hidden" name="action" value="wpconnector_management_read">';
			echo '<button name="wpconnector_management_decision" value="approve_all" class="button button-primary">' . esc_html__( 'Beheerverbinding activeren', 'wordpressconnector' ) . '</button>';
			echo '</form>';
		} elseif ( $complete ) {
			$url = add_query_arg( 'site', OutboundLocalAuthorization::origin(), CentralService::staging_issuer() . '/wordpress/outbound-configure/management' );
			echo '<p class="wpconnector-profile-actions"><a class="button button-primary" href="' . esc_url( $url ) . '" rel="noreferrer">' . esc_html__( 'Beheerverbinding beheren', 'wordpressconnector' ) . '</a></p>';
		}
		echo '<details class="wpconnector-profile-details"><summary>' . esc_html__( 'Rechten en technische details', 'wordpressconnector' ) . '</summary>';
		echo '<dl class="wpconnector-metrics">';
		$metrics = array(
			array( __( 'Geregistreerd', 'wordpressconnector' ), count( $catalog ) ),
			array( __( 'Beschikbaar', 'wordpressconnector' ), $eligible_count ),
			array( __( 'Lokaal toegestaan', 'wordpressconnector' ), $local_count ),
		);
		foreach ( $metrics as $metric ) {
			echo '<div><dt>' . esc_html( $metric[0] ) . '</dt><dd>' . esc_html( number_format_i18n( $metric[1] ) ) . '</dd></div>';
		}
		echo '</dl>';
		echo '<p class="wpconnector-profile-note">' . esc_html__( 'Gevoelige acties, systeemupdates en centrale schrijfacties behouden hun afzonderlijke beveiligingsvoorwaarden. Lokale toestemming is geen bewijs van centrale schrijftoegang.', 'wordpressconnector' ) . '</p>';
		if ( $bulk && ! $complete ) {
			echo '<p>' . esc_html__( 'Bij autorisatie worden alle onderstaande beschikbare acties opgeslagen.', 'wordpressconnector' ) . '</p>';
			echo '<ul class="wpconnector-action-summary">';
			foreach ( $catalog as $action => $descriptor ) {
				if ( ! empty( $descriptor['eligible'] ) ) {
					echo '<li><code>' . esc_html( $action ) . '</code></li>';
				}
			}
			echo '</ul>';
		}
		if ( $stored ) {
			echo '<form class="wpconnector-profile-revoke" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'wpconnector_management_read:' . OutboundManagementAuthorization::revocation_epoch() );
			echo '<input type="hidden" name="action" value="wpconnector_management_read">';
			echo '<button name="wpconnector_management_decision" value="revoke" class="button button-link-delete">' . esc_html__( 'Beheerrechten intrekken', 'wordpressconnector' ) . '</button>';
			echo '</form>';
		}
		echo '<p><a href="#wpconnector-management">' . esc_html__( 'Bekijk de volledige actiecatalogus', 'wordpressconnector' ) . '</a></p>';
		echo '</details></section>';
	}

	/**
	 * Native WordPress screens retain their own capabilities, forms and
	 * nonces. The catalog below documents registered actions, not grants.
	 */
	private function render_management_panel(): void {
		echo '<h2 id="wpconnector-heading-management">' . esc_html__( 'Websitebeheer', 'wordpressconnector' ) . '</h2>';
		echo '<p>' . esc_html__( 'Bekijk welke beheeracties de connector ondersteunt. Centrale toegang hangt af van de verbinding en autorisatie.', 'wordpressconnector' ) . '</p>';
		$links = array(
			array( __( 'Berichten', 'wordpressconnector' ), 'edit.php', 'edit_posts' ),
			array( __( 'Pagina’s', 'wordpressconnector' ), 'edit.php?post_type=page', 'edit_pages' ),
			array( __( 'Media', 'wordpressconnector' ), 'upload.php', 'upload_files' ),
			array( __( 'Reacties', 'wordpressconnector' ), 'edit-comments.php', 'moderate_comments' ),
			array( __( 'Plugins', 'wordpressconnector' ), 'plugins.php', 'activate_plugins' ),
			array( __( 'Nieuwe plugin', 'wordpressconnector' ), 'plugin-install.php', 'install_plugins' ),
			array( __( 'Thema’s', 'wordpressconnector' ), 'themes.php', 'switch_themes' ),
			array( __( 'Updates', 'wordpressconnector' ), 'update-core.php', 'update_core' ),
			array( __( 'Gebruikers', 'wordpressconnector' ), 'users.php', 'list_users' ),
			array( __( 'Instellingen', 'wordpressconnector' ), 'options-general.php', 'manage_options' ),
			array( __( 'Sitegezondheid', 'wordpressconnector' ), 'site-health.php', 'manage_options' ),
		);
		if ( function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() ) {
			$links[] = array( __( 'Site-editor', 'wordpressconnector' ), 'site-editor.php', 'edit_theme_options' );
		} else {
			$links[] = array( __( 'Menu’s', 'wordpressconnector' ), 'nav-menus.php', 'edit_theme_options' );
		}
		if ( defined( 'ELEMENTOR_VERSION' ) ) {
			$links[] = array( 'Elementor', 'admin.php?page=elementor', 'manage_options' );
			$links[] = array( __( 'Elementor templates', 'wordpressconnector' ), 'edit.php?post_type=elementor_library', 'edit_posts' );
		}
		if ( function_exists( 'acf_get_field_groups' ) ) {
			$links[] = array( 'ACF', 'edit.php?post_type=acf-field-group', 'manage_options' );
		}
		if ( class_exists( 'WooCommerce' ) ) {
			$links[] = array( __( 'Producten', 'wordpressconnector' ), 'edit.php?post_type=product', 'edit_products' );
			$links[] = array( 'WooCommerce', 'admin.php?page=wc-settings', 'manage_woocommerce' );
		}
		if ( defined( 'WPSEO_VERSION' ) ) {
			$links[] = array( 'Yoast SEO', 'admin.php?page=wpseo_dashboard', 'manage_options' );
		}
		echo '<details class="wpconnector-disclosure"><summary>' . esc_html__( 'Snelkoppelingen naar WordPress', 'wordpressconnector' ) . '</summary>';
		echo '<ul class="wpconnector-management-links">';
		foreach ( $links as $link ) {
			if ( current_user_can( $link[2] ) ) {
				echo '<li><a class="button" href="' . esc_url( admin_url( $link[1] ) ) . '">' . esc_html( $link[0] ) . '</a></li>';
			}
		}
		echo '</ul></details>';
		echo '<h3>' . esc_html__( 'Actiecatalogus', 'wordpressconnector' ) . '</h3>';
		if ( null === $this->registry ) {
			echo '<p>' . esc_html__( 'Actiecatalogus niet beschikbaar.', 'wordpressconnector' ) . '</p>';
			return;
		}
		$catalog   = $this->registry->catalog();
		$mutations = count(
			array_filter(
				$catalog,
				static function ( array $action ): bool {
					return $action['mutation'];
				}
			)
		);
		/* translators: 1: registered action count, 2: mutation count. */
		echo '<p class="description">' . esc_html( sprintf( __( '%1$d geregistreerde acties, waarvan %2$d wijzigingen. Beschikbaarheid hangt af van de actieve integratie, toestemming en het doelobject.', 'wordpressconnector' ), count( $catalog ), $mutations ) ) . '</p>';
		echo '<div id="wpconnector-catalog-controls"></div>';
		echo '<div class="wpconnector-table-scroll"><table class="widefat striped wpconnector-table" id="wpconnector-catalog"><caption class="screen-reader-text">' . esc_html__( 'Geregistreerde acties en vereiste rechten', 'wordpressconnector' ) . '</caption><thead><tr><th scope="col">' . esc_html__( 'Actie', 'wordpressconnector' ) . '</th><th scope="col">' . esc_html__( 'Type', 'wordpressconnector' ) . '</th><th scope="col">' . esc_html__( 'Omschrijving', 'wordpressconnector' ) . '</th></tr></thead><tbody>';
		foreach ( $catalog as $name => $action ) {
			$group  = explode( '.', $name, 2 )[0];
			$kind   = $action['mutation'] ? 'write' : 'read';
			$rights = array( $action['mutation'] ? __( 'Wijzigen', 'wordpressconnector' ) : __( 'Lezen', 'wordpressconnector' ) );
			if ( $action['privileged'] ) {
				$rights[] = __( 'Beheer', 'wordpressconnector' );
			}
			if ( $action['sensitive'] ) {
				$rights[] = __( 'Gevoelig', 'wordpressconnector' );
			}
			if ( $action['system_update'] ) {
				$rights[] = __( 'Systeemwijziging', 'wordpressconnector' );
			}
			if ( is_string( $action['capability'] ) && '' !== $action['capability'] ) {
				$rights[] = $action['capability'];
			}
			echo '<tr data-group="' . esc_attr( $group ) . '" data-kind="' . esc_attr( $kind ) . '"><th scope="row"><code>' . esc_html( $name ) . '</code></th><td>' . esc_html( implode( ' · ', $rights ) ) . '</td><td>' . esc_html( $action['description'] ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	/**
	 * Render the original GitHub pairing and release controls.
	 *
	 * @param bool $paired Whether site approval is recorded.
	 */
	private function render_github_panel( bool $paired ): void {
		echo '<h3>' . esc_html__( 'GitHub connection', 'wordpressconnector' ) . '</h3>';
		echo '<p class="description">' . esc_html__( 'This connection uses short-lived GitHub Actions OIDC tokens, not a stored API key.', 'wordpressconnector' ) . '</p>';
		echo '<div class="wpconnector-card"><h3>' . esc_html__( 'Site authorization', 'wordpressconnector' ) . '</h3>';
		echo '<p class="wpconnector-state">' . esc_html( $paired ? __( 'Trusted workflow authorized on this site', 'wordpressconnector' ) : __( 'Not connected', 'wordpressconnector' ) ) . '</p>';
		echo '<p>' . esc_html__( 'Administrator activation normally pairs this site with the pinned Webactueel WordPress Connector GitHub runtimes (public-safe and private full-action control plane). Only sites you manage should be paired. A moved or cloned site needs new authorization.', 'wordpressconnector' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'wpconnector_site_pairing' );
		echo '<input type="hidden" name="action" value="wpconnector_site_pairing" />';
		if ( $paired ) {
			echo '<input type="hidden" name="pairing_decision" value="disable" />';
			submit_button( __( 'Revoke GitHub Actions access for this site', 'wordpressconnector' ), 'secondary' );
		} else {
			echo '<input type="hidden" name="pairing_decision" value="enable" />';
			submit_button( __( 'Reconnect trusted GitHub Actions', 'wordpressconnector' ), 'primary' );
		}
		echo '</form></div>';
		echo '<details class="wpconnector-disclosure"><summary>' . esc_html__( 'Plugin updates through GitHub', 'wordpressconnector' ) . '</summary>';
		echo '<p>' . esc_html__( 'The Plugins screen checks verified GitHub releases when an administrator views it. Use Check GitHub update now for a manual refresh. A commit on main is not an installable update until CI and the versioned release ZIP are published.', 'wordpressconnector' ) . '</p>';
		echo '</details>';
	}

	/**
	 * Keep credential creation secondary and preserve security prerequisites.
	 *
	 * @param array $checks Installation prerequisite results.
	 * @param bool  $legacy Whether the old Elementor bridge is active.
	 * @param bool  $managed Whether the central connection is preferred.
	 */
	private function render_advanced_panel( array $checks, bool $legacy, bool $managed ): void {
		echo '<h2 id="wpconnector-heading-advanced">' . esc_html__( 'Advanced settings', 'wordpressconnector' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Diagnostiek en instellingen die alleen nodig zijn bij problemen of bijzondere toegang.', 'wordpressconnector' ) . '</p>';
		if ( $managed && class_exists( OutboundReadAdmin::class ) && OutboundReadAdmin::available() ) {
			OutboundReadAdmin::render_diagnostics();
			if ( NativeOAuthServer::has_prior_approval() || NativeOAuthServer::is_enabled() ) {
				echo '<details class="wpconnector-disclosure"><summary>' . esc_html__( 'Bestaande lokale OAuth-toegang', 'wordpressconnector' ) . '</summary>';
				$this->render_native_connection( false );
				echo '</details>';
			}
		}

		echo '<details class="wpconnector-disclosure"><summary>' . esc_html__( 'Direct MCP Application Password (advanced)', 'wordpressconnector' ) . '</summary>';
		echo '<p>' . esc_html__( 'A trusted direct REST/MCP client may use an Application Password. This is not needed for WordPress-hosted ChatGPT OAuth or GitHub OIDC. A password grants the same permissions as your WordPress account.', 'wordpressconnector' ) . '</p>';
		$current_id = get_current_user_id();
		$can_issue  = ! $managed && $current_id > 0 && current_user_can( 'create_app_password', $current_id )
			&& is_ssl()
			&& 'https' === strtolower( (string) wp_parse_url( rest_url( 'webactueel-wordpress-connector/v1/mcp' ), PHP_URL_SCHEME ) )
			&& function_exists( 'wp_is_application_passwords_available_for_user' )
			&& wp_is_application_passwords_available_for_user( $current_id );
		if ( $can_issue ) {
			$exists = \WP_Application_Passwords::application_name_exists_for_user( $current_id, self::DIRECT_MCP_PASSWORD_LABEL );
			if ( $exists ) {
				echo '<p>' . esc_html__( 'A direct MCP Application Password already exists for your account. Revoke it in your profile before requesting another; its value cannot be shown again.', 'wordpressconnector' ) . '</p>';
			} else {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
				wp_nonce_field( 'wpconnector_create_application_password' );
				echo '<input type="hidden" name="action" value="wpconnector_create_application_password" />';
				echo '<p><label><input type="checkbox" name="confirm_direct_access" value="1" required="required" /> ';
				echo esc_html__( 'I understand this password grants my WordPress account permissions and will only be displayed once.', 'wordpressconnector' ) . '</label></p>';
				submit_button( __( 'Generate my direct MCP password', 'wordpressconnector' ), 'secondary' );
				echo '</form>';
			}
		} elseif ( $managed ) {
			echo '<p>' . esc_html__( 'De centrale verbinding heeft geen toepassingswachtwoord nodig. Bestaande wachtwoorden kun je via je profiel intrekken.', 'wordpressconnector' ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'Direct Application Password setup is unavailable: check HTTPS, account capabilities, and WordPress settings.', 'wordpressconnector' ) . '</p>';
		}
		echo '<p><a href="' . esc_url( admin_url( 'profile.php' ) ) . '">' . esc_html__( 'Manage or revoke Application Passwords', 'wordpressconnector' ) . '</a></p></details>';

		echo '<div class="wpconnector-card"><h3>' . esc_html__( 'Installation readiness', 'wordpressconnector' ) . '</h3>';
		echo '<table class="widefat striped wpconnector-table"><tbody>';
		foreach ( $checks as $label => $ready ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . esc_html( $ready ? __( 'Ready', 'wordpressconnector' ) : __( 'Needs attention', 'wordpressconnector' ) ) . '</td></tr>';
		}
		if ( is_multisite() ) {
			echo '<tr><th scope="row">' . esc_html__( 'WordPress multisite blog ID', 'wordpressconnector' ) . '</th><td><code>' . esc_html( (string) get_current_blog_id() ) . '</code></td></tr>';
		}
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'Firewall rules, outbound GitHub JWKS, permalinks, and compatibility still need a separate end-to-end test.', 'wordpressconnector' ) . '</p></div>';

		echo '<details class="wpconnector-disclosure"><summary>' . esc_html__( 'Connection details', 'wordpressconnector' ) . '</summary>';
		echo '<p>' . esc_html__( 'After a WordPress administrator clicks Activate, this plugin records authorization for the pinned GitHub workflow. Remote OIDC validation remains a separate check.', 'wordpressconnector' ) . '</p>';
		echo '<p>' . esc_html__( 'Optional emergency policy overrides can disable connector actions without changing this connection status.', 'wordpressconnector' ) . '</p>';
		echo '<table class="widefat striped wpconnector-table"><tbody>';
		echo '<tr><th scope="row">' . esc_html__( 'Connector version', 'wordpressconnector' ) . '</th><td><code>' . esc_html( defined( 'WPCONNECTOR_VERSION' ) ? WPCONNECTOR_VERSION : '' ) . '</code></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Presence endpoint', 'wordpressconnector' ) . '</th><td><code>' . esc_html( rest_url( 'webactueel-wordpress-connector/v1/presence' ) ) . '</code></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'REST health endpoint', 'wordpressconnector' ) . '</th><td><code>' . esc_html( rest_url( 'webactueel-wordpress-connector/v1/health' ) ) . '</code></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'GitHub authentication', 'wordpressconnector' ) . '</th><td>' . esc_html__( 'Short-lived GitHub Actions OIDC token, normally enabled on administrator activation', 'wordpressconnector' ) . '</td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Persistent connector secrets', 'wordpressconnector' ) . '</th><td>' . esc_html__( 'None required', 'wordpressconnector' ) . '</td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Execution safety', 'wordpressconnector' ) . '</th><td>' . esc_html__( 'Capability checks, dry-run, confirmation, stale-state protection, readback, and rollback', 'wordpressconnector' ) . '</td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Supported integrations', 'wordpressconnector' ) . '</th><td>' . esc_html__( 'WordPress, Elementor, Gutenberg, WooCommerce, ACF, Yoast SEO, media, plugin settings', 'wordpressconnector' ) . '</td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Legacy bridge', 'wordpressconnector' ) . '</th><td>' . esc_html( $legacy ? __( 'Active — stage removal check required', 'wordpressconnector' ) : __( 'Not active', 'wordpressconnector' ) ) . '</td></tr>';
		echo '</tbody></table>';
		echo '<p>' . esc_html__( 'Suggested test sequence: presence → OIDC health → connector.discover → system.doctor → dry-run → approved staging write and rollback.', 'wordpressconnector' ) . '</p>';
		echo '</details>';
	}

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
	private function legacy_bridge_active(): bool {
		if ( class_exists( 'Webactueel\\ElementorJsonBridge\\Plugin' ) ) {
			return true; }
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php'; }
		foreach ( array( 'elementor-json-bridge/elementor-json-bridge.php', 'Elementorconnector/elementor-json-bridge.php' ) as $plugin_file ) {
			if ( function_exists( 'is_plugin_active' ) && is_plugin_active( $plugin_file ) ) {
				return true; }
		}
		return false;
	}
}
