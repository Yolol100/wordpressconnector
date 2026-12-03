<?php
/**
 * Require a WordPress administrator's browser approval for each exact
 * Connector release before an OAuth client may request its installation.
 *
 * @package WordPressConnector
 */

declare(strict_types=1);

namespace Webactueel\WordPressConnector\Security;

use Throwable;
use Webactueel\WordPressConnector\Adapters\ConnectorUpdateAdapter;

require_once __DIR__ . '/trait-releaseapprovalmethods.php';

/**
 * A ChatGPT-provided confirm:true is NOT evidence of owner consent.
 *
 * Owner approval originates only from an authenticated wp-admin form with a
 * WordPress nonce, a live cookie session and the exact release fingerprint.
 */
final class ReleaseApproval {
	use ReleaseApprovalMethods {
		render_form_compat as public renderForm;
		id_for_fingerprint as idForFingerprint;
	}

	private const OPTION       = 'wpconnector_oauth_release_approval_v1';
	private const CLAIM_PREFIX = 'wpconnector_oauth_release_claim_';
	private const TTL_SECONDS  = 600;
	private const NONCE_ACTION = 'wpconnector_oauth_approve_release';

	/**
	 * A host administrator must pin the exact ZIP digest after verifying the
	 * trusted build attestation against protected main. The same administrator
	 * may perform this verification; no separate reviewer is required.
	 * A GitHub release checksum alone is not provenance proof. No pin: deny.
	 *
	 * @param string $digest Candidate release SHA-256 digest.
	 */
	private static function pinned_digest( string $digest ): bool {
		$pin = defined( 'WPCONNECTOR_OAUTH_ATTESTED_RELEASE_SHA256' )
			? constant( 'WPCONNECTOR_OAUTH_ATTESTED_RELEASE_SHA256' )
			: null;
		return is_string( $pin ) && preg_match( '/^sha256:[a-f0-9]{64}\z/', $pin )
			&& hash_equals( $pin, $digest );
	}

	/** Register the dashboard and POST-only owner consent flow. */
	public function register(): void {
		add_action( 'admin_notices', array( $this, 'renderForm' ) );
		add_action( 'admin_post_wpconnector_oauth_approve_release', array( $this, 'approve' ) );
	}

	/** Does the current authenticated browser belong to the explicitly linked owner? */
	private static function owner_browser(): bool {
		if ( ! is_ssl() || ! OAuthResourceServer::selfUpdateConfigured()
			|| ! is_user_logged_in() || ! current_user_can( 'manage_options' )
			|| ! current_user_can( 'update_plugins' )
			|| ! function_exists( 'wp_get_session_token' )
			|| '' === wp_get_session_token()
			|| ! defined( 'WPCONNECTOR_OAUTH_WORDPRESS_USER_ID' ) ) {
			return false;
		}
		$id = constant( 'WPCONNECTOR_OAUTH_WORDPRESS_USER_ID' );
		return is_int( $id ) && $id > 0 && get_current_user_id() === $id;
	}

	/**
	 * Compute the same release fingerprint that the existing self-updater
	 * enforces on a confirmed update. No release id/ZIP URL is user supplied.
	 *
	 * @return array{fingerprint:string,tag:string,digest:string}|null
	 */
	private static function preview(): ?array {
		try {
			$data = ( new ConnectorUpdateAdapter() )->apply(
				array(),
				array(
					'dry_run'                    => true,
					'require_release_provenance' => true,
				)
			);
		} catch ( Throwable $error ) {
			return null;
		}
		$fp   = $data['release_fingerprint'] ?? null;
		$plan = $data['would_update_connector'] ?? null;
		if ( ! is_string( $fp ) || ! preg_match( '/^[a-f0-9]{64}\z/', $fp )
			|| ! is_array( $plan ) || ( $data['_current_fingerprint'] ?? null ) !== $fp
			|| ! isset( $plan['tag'], $plan['github_asset_digest'] )
			|| ! is_string( $plan['tag'] ) || ! preg_match( '/^v[0-9]+\.[0-9]+\.[0-9]+\z/', $plan['tag'] )
			|| ! is_string( $plan['github_asset_digest'] )
			|| ! preg_match( '/^sha256:[a-f0-9]{64}\z/', $plan['github_asset_digest'] ) ) {
			return null;
		}
		if ( ! self::pinned_digest( $plan['github_asset_digest'] ) ) {
			return null;
		}
		return array(
			'fingerprint' => $fp,
			'tag'         => $plan['tag'],
			'digest'      => $plan['github_asset_digest'],
		);
	}

	/** Display exactly which published release the linked owner would approve. */
	public function render_form(): void {
		if ( ! function_exists( 'get_current_screen' ) || ! self::owner_browser() ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! is_object( $screen ) || 'plugins' !== ( $screen->id ?? null ) ) {
			return;
		}
		// The Plugins screen must never download release archives during normal rendering.
		// Only an owner-initiated, nonce-protected review performs full verification.
		$review = isset( $_GET['wpconnector_review_release'] ) && '1' === $_GET['wpconnector_review_release'];
		$nonce  = isset( $_GET['_wpnonce'] ) && is_string( $_GET['_wpnonce'] )
			? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		if ( ! $review || ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			$link = wp_nonce_url( admin_url( 'plugins.php?wpconnector_review_release=1' ), self::NONCE_ACTION );
			echo '<div class="notice notice-info"><p>';
			echo esc_html__( 'WordPress Connector: verify an available release before approving it.', 'wordpressconnector' );
			echo ' <a href="' . esc_url( $link ) . '">';
			echo esc_html__( 'Review Connector release', 'wordpressconnector' );
			echo '</a></p></div>';
			return;
		}
		$release = self::preview();
		if ( null === $release ) {
			echo '<div class="notice notice-warning"><p>';
			echo esc_html__( 'No verified Connector update is available for approval.', 'wordpressconnector' );
			echo '</p></div>';
			return;
		}
		echo '<div class="notice notice-warning"><p><strong>';
		echo esc_html__( 'WordPress Connector: approve one verified release', 'wordpressconnector' );
		echo '</strong></p><p>';
		echo esc_html( $release['tag'] . ' · ' . $release['digest'] );
		echo '</p><p>';
		echo esc_html__( 'Approving permits one installation of this exact release for 10 minutes, using the separately authorized ChatGPT update scope.', 'wordpressconnector' );
		echo '</p><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="wpconnector_oauth_approve_release" />';
		echo '<input type="hidden" name="expected_fingerprint" value="' . esc_attr( $release['fingerprint'] ) . '" />';
		wp_nonce_field( self::NONCE_ACTION, '_wpnonce', true, true );
		echo '<button type="submit" class="button button-primary">';
		echo esc_html__( 'Approve this Connector release', 'wordpressconnector' );
		echo '</button></form></div>';
	}

	/** Create short-lived, single-use consent through the real wp-admin session. */
	public function approve(): void {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] || ! self::owner_browser() ) {
			wp_die( esc_html__( 'A logged-in owner session is required.', 'wordpressconnector' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::NONCE_ACTION );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Type checked, wp_unslash+sanitize_text_field and strict hex regex before use.
		$raw       = $_POST['expected_fingerprint'] ?? null;
		$requested = is_string( $raw ) ? sanitize_text_field( wp_unslash( $raw ) ) : '';
		if ( ! preg_match( '/^[a-f0-9]{64}\z/', $requested ) ) {
			wp_die( esc_html__( 'Invalid release approval request.', 'wordpressconnector' ), '', array( 'response' => 400 ) );
		}
		$release = self::preview();
		if ( null === $release || ! hash_equals( $release['fingerprint'], $requested ) ) {
			wp_die( esc_html__( 'The release changed. Reload and approve the current version.', 'wordpressconnector' ), '', array( 'response' => 409 ) );
		}
		$approval_id = str_replace( '-', '', wp_generate_uuid4() );
		if ( ! preg_match( '/^[a-f0-9]{32}\z/', $approval_id ) ) {
			wp_die( esc_html__( 'Unable to create a secure approval.', 'wordpressconnector' ), '', array( 'response' => 500 ) );
		}
		$now      = time();
		$approval = array(
			'id'          => $approval_id,
			'fingerprint' => $release['fingerprint'],
			'digest'      => $release['digest'],
			'owner'       => get_current_user_id(),
			'issued'      => $now,
			'expires'     => $now + self::TTL_SECONDS,
		);
		if ( ! update_option( self::OPTION, $approval, false ) ) {
			wp_die( esc_html__( 'The approval could not be saved.', 'wordpressconnector' ), '', array( 'response' => 503 ) );
		}
		wp_safe_redirect( admin_url( 'plugins.php' ) );
		exit;
	}

	/**
	 * Read-only availability preflight, called under Runner's mutation lock
	 * before it writes a pending idempotency record. Approval is NOT consumed.
	 *
	 * @param string $fingerprint Exact release fingerprint.
	 */
	public static function available( string $fingerprint ): bool {
		return null !== self::idForFingerprint( $fingerprint );
	}

	/**
	 * Check the exact owner, release pin and expiry without claiming consent.
	 *
	 * @param string $fingerprint Exact release fingerprint.
	 */
	private static function current_approval( string $fingerprint ): ?array {
		if ( ! OAuthResourceServer::selfUpdateConfigured() || ! preg_match( '/^[a-f0-9]{64}\z/', $fingerprint )
			|| ! is_user_logged_in() || ! current_user_can( 'update_plugins' ) ) {
			return null;
		}
		$record = get_option( self::OPTION, false );
		$now    = time();
		if ( ! is_array( $record )
			|| ! isset( $record['id'], $record['fingerprint'], $record['digest'], $record['owner'], $record['issued'], $record['expires'] )
			|| ! is_string( $record['id'] ) || ! preg_match( '/^[a-f0-9]{32}\z/', $record['id'] )
			|| ! is_string( $record['fingerprint'] )
			|| ! hash_equals( $record['fingerprint'], $fingerprint )
			|| ! is_string( $record['digest'] ) || ! self::pinned_digest( $record['digest'] )
			|| ! is_int( $record['owner'] ) || get_current_user_id() !== $record['owner']
			|| ! is_int( $record['issued'] ) || $record['issued'] > $now
			|| ! is_int( $record['expires'] ) || $record['expires'] <= $now
			|| self::TTL_SECONDS !== $record['expires'] - $record['issued'] ) {
			return null;
		}
		if ( false !== get_option( self::CLAIM_PREFIX . $record['id'], false ) ) {
			return null;
		}
		return $record;
	}

	/**
	 * Atomically consume the consent after package verification, update
	 * preconditions and Runner's lock/replay handling have all succeeded.
	 *
	 * @param string $fingerprint          Exact release fingerprint.
	 * @param string $expected_approval_id Single-use owner approval identifier.
	 */
	public static function consume( string $fingerprint, string $expected_approval_id ): bool {
		if ( 1 !== preg_match( '/^[a-f0-9]{32}\\z/', $expected_approval_id ) ) {
			return false;
		}
		$record = self::current_approval( $fingerprint );
		if ( null === $record || ! hash_equals( $record['id'], $expected_approval_id ) ) {
			return false;
		}
		// Never delete the shared approval slot here: another owner's newer
		// approval may have replaced it between our read and the atomic claim.
		return self::insert_unique_claim( self::CLAIM_PREFIX . $record['id'], (string) time() );
	}

	/**
	 * Shared insert-only primitive for Connector security claims.
	 *
	 * This is internal PHP storage, not a registered Connector action. Only
	 * lock, request reservation, OIDC replay and release-consent claim keys
	 * are accepted. WordPress add_option() is an upsert; its cached pre-read
	 * cannot guarantee exclusivity across workers.
	 *
	 * @internal
	 * @param string $key   Exact internal claim option name.
	 * @param mixed  $value Native option value (scalar-only record or string).
	 * @return bool Whether a new database row was inserted.
	 */
	public static function insert_unique_claim( string $key, $value ): bool {
		if ( ! preg_match( '/\A(?:wpconnector_mutation_lock|wpconnector_processed_[a-f0-9]{64}|wpconnector_oidc_replay_[a-f0-9]{64}|wpconnector_oauth_release_claim_[a-f0-9]{32})\z/D', $key )
			|| ( ! is_string( $value ) && ! is_array( $value ) ) ) {
			return false;
		}
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! isset( $wpdb->options ) || ! method_exists( $wpdb, 'insert' ) || ! method_exists( $wpdb, 'suppress_errors' ) ) {
			return false;
		}

		// Duplicate contention is expected. Never expose raw database errors,
		// and restore the caller's error policy on every path.
		$previous = $wpdb->suppress_errors( true );
		try {
			$claimed = $wpdb->insert(
				$wpdb->options,
				array(
					'option_name'  => $key,
					'option_value' => maybe_serialize( $value ),
					'autoload'     => 'no',
				),
				array( '%s', '%s', '%s' )
			);
		} finally {
			$wpdb->suppress_errors( $previous );
		}

		// Coordination rows are never autoloaded. Clear individual and
		// negative option cache entries; a failed readback remains closed.
		wp_cache_delete( $key, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		return 1 === $claimed;
	}
}
