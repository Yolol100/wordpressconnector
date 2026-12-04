<?php
/**
 * Private WordPress handoff for the optional outbound read setup.
 *
 * @package WordPressConnector
 */

declare(strict_types=1);

namespace Webactueel\WordPressConnector\Admin;

use Throwable;
use Webactueel\WordPressConnector\Security\NativeOAuthServer;
use Webactueel\WordPressConnector\Security\OutboundLocalAuthorization;
use Webactueel\WordPressConnector\Security\OutboundReadClient;
use Webactueel\WordPressConnector\Security\OutboundReadEnrollment;

/**
 * Administrator-only, nonce-checked enrollment proof screen.
 */
final class OutboundReadAdmin {
	private const SITE = 'https://andrewbaeten.nl';
	private const PAGE = 'wpconnector-outbound-read';

	/** Register the optional private screen only on the explicitly enabled site. */
	public static function register(): void {
		if ( ! defined( 'WPCONNECTOR_OUTBOUND_READ_ENABLED' ) || true !== constant( 'WPCONNECTOR_OUTBOUND_READ_ENABLED' ) ) {
			return;
		}
		add_action( 'admin_menu', array( self::class, 'add_page' ) );
	}

	/** Add the page beneath WordPress Settings. */
	public static function add_page(): void {
		if ( self::SITE !== NativeOAuthServer::issuer() ) {
			return;
		}
		add_options_page( 'Webactueel leestoegang', 'Webactueel leestoegang', 'manage_options', self::PAGE, array( self::class, 'render' ) );
	}

	/**
	 * Read a key from explicitly configured local server settings.
	 *
	 * @param string $name Fixed server constant name.
	 * @param int    $length Required key length in bytes.
	 * @return string Empty string for missing or invalid key.
	 */
	private static function configured_key( string $name, int $length ): string {
		if ( ! defined( $name ) || ! function_exists( 'sodium_base642bin' ) || ! function_exists( 'sodium_bin2base64' ) ) {
			return '';
		}
		$value = constant( $name );
		if ( ! is_string( $value ) || 1 !== preg_match( '/^[a-zA-Z0-9_-]{43,86}$/D', $value ) ) {
			return '';
		}
		try {
			$raw = sodium_base642bin( $value, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING );
			return strlen( $raw ) === $length && sodium_bin2base64( $raw, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING ) === $value ? $raw : '';
		} catch ( Throwable $error ) {
			return '';
		}
	}

	/** Render the fixed host's owner-approved handoff, without exposing local keys. */
	public static function render(): void {
		nocache_headers();
		if ( ! current_user_can( 'manage_options' ) || self::SITE !== NativeOAuthServer::issuer() || ! is_ssl() ||
			! defined( 'WPCONNECTOR_OUTBOUND_READ_ENABLED' ) || true !== constant( 'WPCONNECTOR_OUTBOUND_READ_ENABLED' ) ) {
			wp_die( 'Geen toegang.' );
		}
		$site_key   = self::configured_key( 'WPCONNECTOR_OUTBOUND_READ_SITE_SECRET', 64 );
		$server_key = self::configured_key( 'WPCONNECTOR_OUTBOUND_READ_SERVER_PUBLIC', 32 );
		echo '<div class="wrap"><h1>Webactueel: andrewbaeten.nl alleen lezen</h1>';
		$decision = isset( $_POST['wpconnector_outbound_decision'] ) && is_string( $_POST['wpconnector_outbound_decision'] )
			? sanitize_key( wp_unslash( $_POST['wpconnector_outbound_decision'] ) ) : '';
		if ( '' !== $decision ) {
			check_admin_referer( self::PAGE );
			if ( 'revoke' === $decision ) {
				$binding = isset( $_POST['wpconnector_outbound_binding'] ) && is_string( $_POST['wpconnector_outbound_binding'] )
					? sanitize_text_field( wp_unslash( $_POST['wpconnector_outbound_binding'] ) ) : '';
				if ( ! OutboundLocalAuthorization::revoke() ) {
					echo '<p>Lokale intrekking kon niet worden bevestigd.</p>';
				} elseif ( '' !== $binding && OutboundReadClient::revoke_central( $binding, $site_key ) ) {
					echo '<p>WordPress en Cloudflare hebben de leestoegang ingetrokken.</p>';
				} else {
					echo '<p>WordPress geeft geen leestoegang meer. Intrekking in Cloudflare is niet bevestigd.</p>';
				}
			} elseif ( 'approve' === $decision ) {
				echo OutboundLocalAuthorization::approve( $site_key, $server_key )
					? '<p>Lokale toestemming voor alleen lezen vastgelegd. Je website is nog niet centraal gekoppeld.</p>'
					: '<p>Er is geen nieuwe toestemming vastgelegd. Controleer de lokale sleutels.</p>';
			}
		}
		$grant = OutboundLocalAuthorization::current( $site_key, $server_key );
		if ( '' === $site_key || '' === $server_key || ! function_exists( 'sodium_crypto_sign_publickey_from_secretkey' ) ) {
			echo '<p>De lokale sleutels zijn nog niet geconfigureerd. Er is niets gekoppeld.</p>';
			self::consent_buttons( false );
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
		echo '<form method="post"><p><label for="wpconnector-outbound-binding">Koppelcode voor een eenmalige leesproef</label></p>';
		wp_nonce_field( self::PAGE );
		echo '<input id="wpconnector-outbound-binding" name="wpconnector_outbound_binding" maxlength="32" required>';
		echo '<p><button name="wpconnector_outbound_decision" value="poll" class="button">Haal één leesopdracht op</button></p></form></div>';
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
