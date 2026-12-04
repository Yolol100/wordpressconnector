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
		$grant      = defined( 'WPCONNECTOR_OUTBOUND_READ_LOCAL_GRANT' ) ? constant( 'WPCONNECTOR_OUTBOUND_READ_LOCAL_GRANT' ) : '';
		echo '<div class="wrap"><h1>Webactueel: andrewbaeten.nl alleen lezen</h1>';
		if ( '' === $site_key || '' === $server_key || ! is_string( $grant ) ||
			! function_exists( 'sodium_crypto_sign_publickey_from_secretkey' ) ||
			! NativeOAuthServer::outbound_grant_active( $grant, self::SITE ) ) {
			echo '<p>De lokale leestoestemming of beveiligde registratie is nog niet geconfigureerd. Er is niets gekoppeld.</p></div>';
			return;
		}
		$proof = null;
		if ( isset( $_POST['wpconnector_outbound_challenge'] ) && is_string( $_POST['wpconnector_outbound_challenge'] ) ) {
			check_admin_referer( self::PAGE );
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
		echo '<p>Controleer deze openbare sitesleutel in de vertrouwde app. Je geeft uitsluitend toestemming om de site-identiteit te lezen.</p><code>';
		echo esc_html( sodium_bin2base64( sodium_crypto_sign_publickey_from_secretkey( $site_key ), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING ) );
		echo '</code>';
		$proof_json = is_array( $proof ) ? wp_json_encode( $proof ) : false;
		if ( is_string( $proof_json ) ) {
			echo '<p>Kopieer dit eenmalige bewijs alleen terug naar de privé-instelpagina.</p><textarea aria-label="Eenmalig WordPress-bewijs" readonly rows="5" cols="55">';
			echo esc_textarea( $proof_json );
			echo '</textarea>';
		}
		echo '<form method="post"><p><label for="wpconnector-outbound-challenge">Eenmalige registratie uit de privé-instelpagina</label></p>';
		wp_nonce_field( self::PAGE );
		echo '<textarea id="wpconnector-outbound-challenge" name="wpconnector_outbound_challenge" required maxlength="1024" rows="8" cols="55"></textarea>';
		echo '<p><button class="button button-primary">Geef toestemming voor alleen lezen</button></p></form></div>';
	}
}
