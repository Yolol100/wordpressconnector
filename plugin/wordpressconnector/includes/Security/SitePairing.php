<?php
/**
 * Applies Site Pairing safeguards to connector operations.
 *
 * @package WordPressConnector
 */

declare(strict_types=1);

namespace Webactueel\WordPressConnector\Security;

use RuntimeException;

require_once __DIR__ . '/trait-sitepairingmethods.php';

/**
 * Ordinary WordPress admin activation pairs this site with the pinned GitHub
 * OIDC control plane, without a second approval screen. A database clone or
 * WordPress URL change never inherits authorization.
 * Direct authenticated WordPress REST/MCP is intentionally unaffected.
 */
final class SitePairing {
	use SitePairingMethods {
		paired_administrator_id as pairedAdministratorId;
		approve_on_activation as approveOnActivation;
	}

	private const OPTION    = 'wpconnector_github_oidc_site_pairing_v1';
	private const NAMESPACE = 'webactueel-wordpress-connector/v1';

	/** Whether any older site approval is stored, even if it is now invalid. */
	public static function has_stored_approval(): bool {
		return null !== get_option( self::OPTION, null );
	}

	/**
	 * Process the audience operation in the SitePairing component.
	 *
	 * @return string Operation result.
	 */
	public static function audience(): string {
		return rtrim( (string) rest_url( self::NAMESPACE ), '/' );
	}

	/**
	 * Process the fingerprint operation in the SitePairing component.
	 *
	 * @return string Operation result.
	 */
	private static function fingerprint(): string {
		return hash( 'sha256', self::audience() );
	}

	/**
	 * Process the enable for administrator operation in the SitePairing component.
	 *
	 * @param int $administratorId Input for the operation.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	public static function enableForAdministrator( int $administratorId ): void {
		if ( $administratorId <= 0 || ! user_can( $administratorId, 'manage_options' ) ) {
			throw new RuntimeException( 'Only a current site administrator may approve GitHub OIDC.' );
		}
		$state = array(
			'enabled'          => 1,
			'audience_sha256'  => self::fingerprint(),
			'administrator_id' => $administratorId,
		);
		update_option( self::OPTION, $state, false );
		// A WordPress option update can be unchanged, fail, or be filtered.
		// Only the exact stored approval and current administrator rights count.
		if ( get_option( self::OPTION, null ) !== $state
			|| self::pairedAdministratorId() !== $state['administrator_id'] ) {
			throw new RuntimeException( 'Could not store site-specific GitHub OIDC approval.' );
		}
	}

	/**
	 * Revoke the stored GitHub OIDC pairing; never report a failed delete as success.
	 *
	 * @throws \RuntimeException If the approval is still stored.
	 */
	public static function disable(): void {
		delete_option( self::OPTION );
		// A failed option deletion must never report a successful revocation.
		if ( null !== get_option( self::OPTION, null ) ) {
			throw new RuntimeException( 'Could not revoke site-specific GitHub OIDC approval.' );
		}
	}
}
