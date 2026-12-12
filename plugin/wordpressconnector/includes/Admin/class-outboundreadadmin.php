<?php
/**
 * Private WordPress handoff for the optional outbound read setup.
 *
 * @package WordPressConnector
 */

declare(strict_types=1);

namespace Webactueel\WordPressConnector\Admin;

use Webactueel\WordPressConnector\Security\OutboundLocalAuthorization;
use Webactueel\WordPressConnector\Security\OutboundReadClient;
use Webactueel\WordPressConnector\Security\OutboundReadEnrollment;

/**
 * Administrator-only, nonce-checked enrollment proof screen.
 */
final class OutboundReadAdmin {
	private const PAGE = 'wpconnector-outbound-read';

	/** Register the private screen; opening it grants no access. */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_page' ) );
	}

	/** Add the page beneath WordPress Settings. */
	public static function add_page(): void {
		if ( ! OutboundReadClient::setup_available() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		add_options_page( 'Webactueel leestoegang', 'Webactueel leestoegang', 'manage_options', self::PAGE, array( self::class, 'render' ) );
	}

	/** Render the fixed host's owner-approved handoff, without exposing local keys. */
	public static function render(): void {
		nocache_headers();
		$site = OutboundLocalAuthorization::origin();
		if ( ! current_user_can( 'manage_options' ) || '' === $site ||
			! OutboundReadClient::setup_available() ) {
			wp_die( 'Geen toegang.' );
		}
		list( $site_key, $server_key ) = OutboundReadClient::configured_keys();
		echo '<div class="wrap"><h1>Webactueel: ' . esc_html( $site ) . ' alleen lezen</h1>';
		$decision = isset( $_POST['wpconnector_outbound_decision'] ) && is_string( $_POST['wpconnector_outbound_decision'] )
			? sanitize_key( wp_unslash( $_POST['wpconnector_outbound_decision'] ) ) : '';
		if ( '' !== $decision ) {
			check_admin_referer( self::PAGE );
			if ( 'prepare_keys' === $decision ) {
				$public = isset( $_POST['wpconnector_outbound_server_public'] ) && is_string( $_POST['wpconnector_outbound_server_public'] )
					? sanitize_text_field( wp_unslash( $_POST['wpconnector_outbound_server_public'] ) ) : '';
				$ready  = OutboundReadClient::prepare_keys( $public );
				echo $ready
					? '<p>De lokale sleutels zijn veilig opgeslagen. Er is nog geen leestoegang verleend.</p>'
					: '<p>De sleutelconfiguratie is niet bevestigd. Er is niets gekoppeld.</p>';
				list( $site_key, $server_key ) = OutboundReadClient::configured_keys();
			} elseif ( 'revoke' === $decision ) {
				$binding = isset( $_POST['wpconnector_outbound_binding'] ) && is_string( $_POST['wpconnector_outbound_binding'] )
					? sanitize_text_field( wp_unslash( $_POST['wpconnector_outbound_binding'] ) ) : '';
				$saved   = OutboundReadClient::saved_binding();
				if ( '' !== $saved ) {
					$binding = $saved;
				}
				if ( ! OutboundLocalAuthorization::revoke() ) {
					echo '<p>Lokale intrekking kon niet worden bevestigd.</p>';
				} else {
					OutboundReadClient::pause();
					if ( '' !== $binding && OutboundReadClient::revoke_central( $binding, $site_key ) ) {
						OutboundReadClient::stop();
						echo '<p>WordPress en Cloudflare hebben de leestoegang ingetrokken.</p>';
					} else {
						echo '<p>WordPress geeft geen leestoegang meer. Intrekking in Cloudflare is niet bevestigd.</p>';
					}
				}
			} elseif ( 'approve' === $decision ) {
				echo OutboundLocalAuthorization::approve( $site_key, $server_key )
					? '<p>Lokale toestemming voor alleen lezen vastgelegd. Je website is nog niet centraal gekoppeld.</p>'
					: '<p>Er is geen nieuwe toestemming vastgelegd. Controleer de lokale sleutels.</p>';
			}
		}
		$grant = OutboundLocalAuthorization::current( $site_key, $server_key );
		if ( '' === $site_key || '' === $server_key || ! function_exists( 'sodium_crypto_sign_publickey_from_secretkey' ) ) {
			echo '<p>De lokale sleutels zijn niet beschikbaar. Er is niets gekoppeld.</p>';
			if ( OutboundReadClient::can_prepare_keys() ) {
				echo '<p>Gebruik uitsluitend de onafhankelijk gecontroleerde openbare verificatiesleutel van de centrale staging-app. WordPress genereert zelf een afzonderlijke sitesleutel; geen privésleutel wordt getoond.</p>';
				echo '<form method="post">';
				wp_nonce_field( self::PAGE );
				echo '<p><label for="wpconnector-outbound-server-public">Openbare verificatiesleutel van de app</label><br><input id="wpconnector-outbound-server-public" name="wpconnector_outbound_server_public" type="text" maxlength="43" minlength="43" required autocomplete="off" spellcheck="false"></p>';
				echo '<p><button name="wpconnector_outbound_decision" value="prepare_keys" class="button button-primary">Bereid lokale sleutels voor</button></p></form>';
			} else {
				echo '<p>Controleer de serverconfiguratie of laat de beheerder een bestaande koppeling veilig herstellen. Een oude sleutel wordt niet automatisch vervangen.</p>';
				self::consent_buttons( false );
			}
			echo '</div>';
			return;
		}
		self::consent_buttons( '' !== $grant );
		echo '<p>Controleer deze openbare sitesleutel in de vertrouwde app.</p><code>';
		echo esc_html( sodium_bin2base64( sodium_crypto_sign_publickey_from_secretkey( $site_key ), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING ) );
		echo '</code>';
		if ( '' === $grant ) {
			echo '<p>Geef eerst apart toestemming voor de lokale leesactie.</p></div>';
			return;
		}
		$proof = null;
		if ( 'sign' === $decision && isset( $_POST['wpconnector_outbound_challenge'] ) && is_string( $_POST['wpconnector_outbound_challenge'] ) ) {
			$raw = sanitize_textarea_field( wp_unslash( $_POST['wpconnector_outbound_challenge'] ) );
			if ( strlen( $raw ) <= 1024 ) {
				$claim = json_decode( $raw, true, 8 );
				if ( is_array( $claim ) ) {
					$proof = OutboundReadEnrollment::proof( $claim, $grant, $site_key, $server_key );
				}
			}
			if ( null === $proof ) {
				echo '<p>Verzoek geweigerd. Er is geen nieuwe toegang verleend.</p>';
			}
		}
		if ( 'schedule' === $decision && isset( $_POST['wpconnector_outbound_binding'] ) && is_string( $_POST['wpconnector_outbound_binding'] ) ) {
			$binding = sanitize_text_field( wp_unslash( $_POST['wpconnector_outbound_binding'] ) );
			echo OutboundReadClient::start( $grant, $binding, $site_key, $server_key )
				? '<p>Automatische verwerking ingepland; uitvoering is afhankelijk van WordPress Cron.</p>'
				: '<p>Automatische verwerking is niet bevestigd. Controleer de koppeling.</p>';
		}
		if ( 'poll' === $decision && isset( $_POST['wpconnector_outbound_binding'] ) && is_string( $_POST['wpconnector_outbound_binding'] ) ) {
			$binding = sanitize_text_field( wp_unslash( $_POST['wpconnector_outbound_binding'] ) );
			$result  = OutboundReadClient::run( $grant, $binding, $site_key, $server_key );
			echo 'submitted' === $result ? '<p>De aangevraagde site-identiteit is verstuurd.</p>' : '<p>Er is geen leesantwoord verstuurd.</p>';
		}
		$proof_json = is_array( $proof ) ? wp_json_encode( $proof ) : false;
		if ( is_string( $proof_json ) ) {
			echo '<p>Kopieer dit eenmalige bewijs alleen terug naar de privé-instelpagina.</p><textarea aria-label="Eenmalig WordPress-bewijs" readonly rows="5" cols="55">';
			echo esc_textarea( $proof_json );
			echo '</textarea>';
		}
		echo '<form method="post"><p><label for="wpconnector-outbound-challenge">Eenmalige registratie uit de privé-instelpagina</label></p>';
		wp_nonce_field( self::PAGE );
		echo '<textarea id="wpconnector-outbound-challenge" name="wpconnector_outbound_challenge" required maxlength="1024" rows="8" cols="55"></textarea>';
		echo '<p><button name="wpconnector_outbound_decision" value="sign" class="button">Maak eenmalig bewijs</button></p></form>';
		$scheduled = OutboundReadClient::scheduled_binding( $site_key, $server_key );
		if ( '' !== $scheduled && wp_next_scheduled( OutboundReadClient::CRON_HOOK ) ) {
			echo '<p>Automatische verwerking is ingepland (iedere 15 minuten, afhankelijk van WordPress Cron). Intrekken stopt toekomstige verwerking.</p>';
		}
		echo '<form method="post"><p><label for="wpconnector-outbound-binding">Koppelcode voor automatische verwerking of een eenmalige leesproef</label></p>';
		wp_nonce_field( self::PAGE );
		echo '<input id="wpconnector-outbound-binding" name="wpconnector_outbound_binding" maxlength="32" required>';
		echo '<p><button name="wpconnector_outbound_decision" value="poll" class="button">Haal één leesopdracht op</button> <button name="wpconnector_outbound_decision" value="schedule" class="button button-primary">Verwerk automatisch</button></p></form></div>';
	}
	/**
	 * Offer explicit local approval and revocation actions.
	 *
	 * @param bool $active Whether the current grant is active.
	 */
	private static function consent_buttons( bool $active ): void {
		echo '<form method="post"><p>Leestoegang is beperkt tot de site-identiteit.</p>';
		wp_nonce_field( self::PAGE );
		if ( ! $active ) {
			echo '<button name="wpconnector_outbound_decision" value="approve" class="button button-primary">Geef WordPress alleen-leestoegang</button> ';
		}
		echo '<p><label for="wpconnector-revoke-binding">Koppelcode (om ook Cloudflare in te trekken)</label><br><input id="wpconnector-revoke-binding" name="wpconnector_outbound_binding" maxlength="32"></p>';
		echo '<button name="wpconnector_outbound_decision" value="revoke" class="button">Trek leestoegang in</button></form>';
	}
}
