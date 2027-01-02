<?php
/**
 * Separate, site-bound standing owner approval for registered native actions.
 * No remote endpoint, token issuance or action execution is provided here.
 *
 * @package WordPressConnector
 */

declare( strict_types=1 );

namespace Webactueel\WordPressConnector\Security;

use Webactueel\WordPressConnector\Runtime\Registry;

/**
 * Local half of the management authorization contract.
 * The signed transport must also enforce central scope, site and target grants.
 */
final class OutboundManagementAuthorization {
	public const OPTION = 'wpconnector_outbound_management_authorization';
	private const TTL   = 2592000;

	/**
	 * Resolve the current independently approved site connection.
	 *
	 * @return array|null Site, read grant and binding, or null.
	 */
	private static function context(): ?array {
		if ( ! OutboundReadClient::setup_available() ||
			( defined( 'WPCONNECTOR_OUTBOUND_MANAGEMENT_ENABLED' ) && true !== WPCONNECTOR_OUTBOUND_MANAGEMENT_ENABLED ) ) {
			return null;
		}
		list( $site_key, $server_key ) = OutboundReadClient::configured_keys();
		$site                          = OutboundLocalAuthorization::origin();
		$read                          = OutboundLocalAuthorization::current( $site_key, $server_key );
		$binding                       = OutboundReadClient::scheduled_binding( $site_key, $server_key );
		if ( '' === $site || 1 !== preg_match( '/^[a-f0-9]{32}\z/', $read ) ||
			1 !== preg_match( '/^[a-f0-9]{32}\z/', $binding ) || ! defined( 'WPCONNECTOR_VERSION' ) ) {
			return null;
		}
		return array(
			'site'    => $site,
			'read'    => $read,
			'binding' => $binding,
			'version' => WPCONNECTOR_VERSION,
		);
	}

	/**
	 * Read the non-autoloaded record without accepting a cached positive grant.
	 *
	 * @return mixed Current record or false.
	 */
	private static function saved() {
		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		return get_option( self::OPTION, false );
	}

	/**
	 * High-risk central management grants need an explicit local opt-in.
	 * Keep the normal direct native transport's zero-config policy unchanged.
	 *
	 * @param string $flag Existing site policy flag.
	 * @return bool
	 */
	private static function explicit_flag( string $flag ): bool {
		$environment = getenv( $flag );
		return ( defined( $flag ) || ( false !== $environment && '' !== $environment ) ) && Policy::flag( $flag );
	}

	/**
	 * A descriptor is evidence of registered implementation, not permission.
	 * Evaluate native policy for the actual approving WordPress identity.
	 * Sensitive actions and system updates require separate contracts.
	 *
	 * @param array  $action Native registry metadata.
	 * @param int    $owner WordPress owner identity.
	 * @param string $name Registered native action name.
	 * @return bool Whether the descriptor is eligible for routine approval.
	 */
	private static function eligible( array $action, int $owner, string $name = '' ): bool {
		if ( in_array( $name, array( 'connector.read_batch', 'connector.rollback', 'connector.cleanup', 'wordpress.ability.execute', 'wordpress.ability.execute_approved', 'settings.restore' ), true ) ||
			$owner <= 0 || ! get_userdata( $owner ) || ! user_can( $owner, 'manage_options' ) ||
			Policy::publicRepositoryContext() ) {
			return false;
		}
		// Sensitive and system-update actions remain unavailable unless their
		// distinct site-side gates are explicitly enabled by the owner/operator.
		if ( $action['sensitive'] && ! self::explicit_flag( 'WPCONNECTOR_ALLOW_SENSITIVE' ) ) {
			return false;
		}
		if ( $action['system_update'] && ! self::explicit_flag( 'WPCONNECTOR_ALLOW_SYSTEM_UPDATES' ) ) {
			return false;
		}
		if ( $action['privileged'] && ! Policy::flag( 'WPCONNECTOR_ALLOW_PRIVILEGED' ) ) {
			return false;
		}
		// connector.batch is a transport envelope, not a provider mutation.
		// Its leaf actions are independently granted and rechecked by Runner.
		if ( $action['mutation'] && 'connector.batch' !== $name && ! Policy::flag( 'WPCONNECTOR_ALLOW_WRITES' ) ) {
			return false;
		}
		return null === $action['capability'] || user_can( $owner, $action['capability'] );
	}

	/**
	 * Project the real registry into an explicit set of potential local grants.
	 * No handlers or caller-selected capabilities are exported.
	 *
	 * @param Registry $registry Installed action registry.
	 * @return array Exact action descriptors and local eligibility.
	 */
	public static function catalog( Registry $registry ): array {
		if ( ! is_admin() || ! current_user_can( 'manage_options' ) || null === self::context() ) {
			return array();
		}
		$owner   = get_current_user_id();
		$catalog = array();
		foreach ( $registry->catalog() as $name => $action ) {
			$catalog[ $name ] = $action + array( 'eligible' => self::eligible( $action, $owner, (string) $name ) );
		}
		return $catalog;
	}

	/**
	 * Snapshot all currently eligible actions for one explicit owner form.
	 * Bind its nonce to the exact identity, connection and descriptor set.
	 * This neither saves consent nor executes any action.
	 *
	 * @param Registry $registry Actual installed registry.
	 * @return array Exact names and a form fingerprint, or an empty array.
	 */
	public static function bulk_selection( Registry $registry ): array {
		$context = self::context();
		if ( null === $context || ! is_admin() || ! current_user_can( 'manage_options' ) ) {
			return array();
		}
		return self::selection_snapshot( $registry, $context );
	}

	/**
	 * Describe the complete eligible profile before a new connection is established.
	 * This is an owner-form snapshot only; it cannot create any authorization.
	 *
	 * @param Registry $registry Actual installed registry.
	 * @return array Exact action names and form fingerprint.
	 */
	public static function connection_selection( Registry $registry ): array {
		$origin = OutboundLocalAuthorization::origin();
		if ( '' === $origin || ! OutboundReadClient::setup_available() || ! is_admin() ||
			! current_user_can( 'manage_options' ) || ! defined( 'WPCONNECTOR_VERSION' ) ||
			( defined( 'WPCONNECTOR_OUTBOUND_MANAGEMENT_ENABLED' ) && true !== WPCONNECTOR_OUTBOUND_MANAGEMENT_ENABLED ) ) {
			return array();
		}
		return self::selection_snapshot(
			$registry,
			array(
				'purpose' => 'connect_management',
				'site'    => $origin,
				'version' => WPCONNECTOR_VERSION,
			)
		);
	}

	/**
	 * Whether a selected installed profile contains a real mutation.
	 *
	 * @param Registry $registry Installed registry.
	 * @param array    $actions Exact selected action names.
	 * @return bool
	 */
	public static function has_write_actions( Registry $registry, array $actions ): bool {
		foreach ( $actions as $name ) {
			if ( 'connector.batch' !== $name && true === ( $registry->descriptor( $name )['mutation'] ?? false ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Describe the exact consent snapshot identically in both owner screens.
	 *
	 * @param Registry|null $registry Installed registry.
	 * @param array         $selection Exact selected profile.
	 * @return string
	 */
	public static function connection_description( ?Registry $registry, array $selection ): string {
		if ( ! $registry || empty( $selection['actions'] ) ) {
			return __( 'Deze verbinding geeft toegang tot de site-identiteit. Aanvullend beheer heeft een eigen autorisatie.', 'wordpressconnector' );
		}
		if ( self::has_write_actions( $registry, $selection['actions'] ) ) {
			return __( 'Bij verbinden geef je voor deze website lokale toestemming om te lezen en te wijzigen via de beschikbare beheeracties. De sitegebonden toestemming geldt maximaal 30 dagen en is intrekbaar. Centrale bevestiging en de vereiste rechten worden per actie gecontroleerd.', 'wordpressconnector' );
		}
		return __( 'Bij verbinden geef je voor deze website lokale leestoestemming via de beschikbare beheeracties. De sitegebonden toestemming geldt maximaal 30 dagen en is intrekbaar. Er wordt geen schrijfmachtiging gegeven.', 'wordpressconnector' );
	}

	/**
	 * Build a nonce-bound owner snapshot using the exact installed descriptors.
	 *
	 * @param Registry $registry Actual installed registry.
	 * @param array    $context Form-specific scope.
	 * @return array
	 */
	private static function selection_snapshot( Registry $registry, array $context ): array {
		$eligible = array();
		$owner    = get_current_user_id();
		foreach ( $registry->catalog() as $name => $descriptor ) {
			if ( self::eligible( $descriptor, $owner, (string) $name ) ) {
				$fingerprint = self::fingerprint( $descriptor );
				if ( '' === $fingerprint ) {
					return array();
				}
				$eligible[ $name ] = $fingerprint;
			}
		}
		if ( ! $eligible || count( $eligible ) > 2048 ) {
			return array();
		}
		ksort( $eligible, SORT_STRING );
		$fingerprint = self::fingerprint(
			$context + array(
				'owner'   => get_current_user_id(),
				'actions' => $eligible,
			)
		);
		return '' === $fingerprint ? array() : array(
			'actions'     => array_keys( $eligible ),
			'fingerprint' => $fingerprint,
		);
	}

	/**
	 * Hash the exact native descriptor, including its permission requirements.
	 *
	 * @param array $action Registry descriptor without handler.
	 * @return string Fingerprint of the approved descriptor.
	 */
	private static function fingerprint( array $action ): string {
		$encoded = wp_json_encode( $action );
		return is_string( $encoded ) ? hash( 'sha256', $encoded ) : '';
	}

	/**
	 * Save new explicit standing consent. The caller must independently verify
	 * an authenticated, nonce-protected owner form showing the exact actions.
	 * An existing approval is never silently widened or replaced.
	 *
	 * @param Registry $registry Actual installed registry.
	 * @param array    $actions Exact action names selected by the owner.
	 * @return bool Whether the new local record was durably saved.
	 */
	public static function approve( Registry $registry, array $actions ): bool {
		$context = self::context();
		if ( ! is_admin() || ! current_user_can( 'manage_options' ) || null === $context ||
			false !== self::saved() || ! $actions || count( $actions ) > 2048 ||
			array_values( $actions ) !== $actions ) {
			return false;
		}
		$owner   = get_current_user_id();
		$catalog = $registry->catalog();
		$grants  = array();
		foreach ( $actions as $name ) {
			if ( ! is_string( $name ) || isset( $grants[ $name ] ) || ! isset( $catalog[ $name ] ) ||
				! self::eligible( $catalog[ $name ], $owner, $name ) ) {
				return false;
			}
			$fingerprint = self::fingerprint( $catalog[ $name ] );
			if ( '' === $fingerprint ) {
				return false;
			}
			$grants[ $name ] = $fingerprint;
		}
		ksort( $grants, SORT_STRING );
		$record = $context + array(
			'epoch'      => bin2hex( random_bytes( 32 ) ),
			'owner'      => $owner,
			'expires_at' => time() + self::TTL,
			'actions'    => $grants,
		);
		return add_option( self::OPTION, $record, '', false ) && self::saved() === $record;
	}

	/**
	 * Preserve an existing, unexpired exact grant across reviewed compatible releases.
	 * Releases 1.20.36 and 1.20.37 to 1.20.38 change the connection UI and
	 * grant synchronization, not the registered native action implementations.
	 * Release 1.20.39 changes scheduling and receipt retention, not action implementations.
	 * Release 1.20.40 adds scoped recovery for an existing action without changing its descriptor.
	 * Release 1.20.41 supplies preview and readback evidence without changing action descriptors.
	 * Unknown releases remain version-bound and every action fingerprint, owner,
	 * capability, policy, site binding and original expiry is still checked below.
	 * This neither rewrites nor renews the stored grant.
	 *
	 * @param mixed  $approved_version Version in the original owner grant.
	 * @param string $current_version Installed connector version.
	 * @return bool Whether this exact version transition is reviewed.
	 */
	private static function compatible_grant_version( $approved_version, string $current_version ): bool {
		return $approved_version === $current_version ||
			( '1.20.38' === $current_version && in_array( $approved_version, array( '1.20.36', '1.20.37' ), true ) ) ||
			( '1.20.39' === $current_version && in_array( $approved_version, array( '1.20.36', '1.20.37', '1.20.38' ), true ) ) ||
			( '1.20.40' === $current_version && in_array( $approved_version, array( '1.20.36', '1.20.37', '1.20.38', '1.20.39' ), true ) ) ||
			( '1.20.41' === $current_version && in_array( $approved_version, array( '1.20.36', '1.20.37', '1.20.38', '1.20.39', '1.20.40' ), true ) );
	}

	/**
	 * Validate the current exact local grant and return its epoch and owner.
	 * This is only one input to a trusted native port, never an execution
	 * decision. The port still needs independently authenticated central and
	 * target grants, signed jobs, native Runner checks and durable recovery.
	 *
	 * @param Registry $registry Current native registry.
	 * @param string   $name Exact registered native action.
	 * @return array|null Current grant identity or null.
	 */
	public static function authorization( Registry $registry, string $name ): ?array {
		$context = self::context();
		$record  = self::saved();
		if ( null === $context || ! is_array( $record ) || count( $record ) !== count( $context ) + 4 ||
			! is_int( $record['owner'] ?? null ) || ! is_int( $record['expires_at'] ?? null ) ||
			$record['expires_at'] <= time() || $record['expires_at'] > time() + self::TTL ||
			! is_string( $record['epoch'] ?? null ) || 1 !== preg_match( '/^[a-f0-9]{64}\z/', $record['epoch'] ) ||
			! is_array( $record['actions'] ?? null ) || ! is_string( $record['actions'][ $name ] ?? null ) ||
			1 !== preg_match( '/^[a-f0-9]{64}\z/', $record['actions'][ $name ] ) ) {
			return null;
		}
		foreach ( $context as $key => $value ) {
			if ( 'version' === $key && self::compatible_grant_version( $record['version'] ?? null, $value ) ) {
				continue;
			}
			if ( ( $record[ $key ] ?? null ) !== $value ) {
				return null;
			}
		}
		$catalog = $registry->catalog();
		if ( ! isset( $catalog[ $name ] ) || ! self::eligible( $catalog[ $name ], $record['owner'], $name ) ||
			! hash_equals( $record['actions'][ $name ], self::fingerprint( $catalog[ $name ] ) ) ) {
			return null;
		}
		return array(
			'epoch'      => $record['epoch'],
			'owner'      => $record['owner'],
			'expires_at' => $record['expires_at'],
		);
	}

	/**
	 * Return every exact, currently valid owner-approved action for the current
	 * connection. The signed outbound poll uses this list; no caller can widen it.
	 *
	 * @param Registry $registry Current installed action registry.
	 * @return array<string, array> Action names mapped to their owner grant.
	 */
	public static function approved_actions( Registry $registry ): array {
		$record = self::saved();
		if ( ! is_array( $record ) || ! is_array( $record['actions'] ?? null ) ) {
			return array();
		}
		$approved = array();
		foreach ( array_keys( $record['actions'] ) as $name ) {
			if ( is_string( $name ) ) {
				$grant = self::authorization( $registry, $name );
				if ( null !== $grant ) {
					$approved[ $name ] = $grant;
				}
			}
		}
		ksort( $approved, SORT_STRING );
		return $approved;
	}

	/**
	 * Recognize an identical, still valid selection by the same administrator.
	 * Saving an unchanged form must not rotate an active grant or cancel jobs.
	 *
	 * @param Registry $registry Actual installed registry.
	 * @param array    $actions Validated explicit selection.
	 * @return bool Whether the existing grant already matches exactly.
	 */
	public static function selection_is_current( Registry $registry, array $actions ): bool {
		$record = self::saved();
		if ( ! is_admin() || ! current_user_can( 'manage_options' ) || ! is_array( $record ) ||
			get_current_user_id() !== ( $record['owner'] ?? null ) ||
			! is_array( $record['actions'] ?? null ) || ! $actions ) {
			return false;
		}
		$stored = array_keys( $record['actions'] );
		sort( $stored, SORT_STRING );
		sort( $actions, SORT_STRING );
		if ( $stored !== $actions ) {
			return false;
		}
		foreach ( $actions as $action ) {
			$grant = self::authorization( $registry, $action );
			if ( null === $grant || ( $record['epoch'] ?? null ) !== $grant['epoch'] ) {
				return false;
			}
		}
		return self::saved() === $record;
	}

	/** Whether a stored grant can be explicitly retired. */
	public static function has_consent(): bool {
		return false !== self::saved();
	}

	/**
	 * Return the epoch only for the current exact connection, even if expired.
	 * This is for retirement, never authorization.
	 *
	 * @return string Epoch or empty string.
	 */
	public static function revocation_epoch(): string {
		$record  = self::saved();
		$context = self::context();
		if ( null === $context || ! is_array( $record ) ||
			( $record['site'] ?? null ) !== $context['site'] ||
			( $record['binding'] ?? null ) !== $context['binding'] ||
			( $record['read'] ?? null ) !== $context['read'] ||
			! is_string( $record['epoch'] ?? null ) || 1 !== preg_match( '/^[a-f0-9]{64}\z/', $record['epoch'] ) ) {
			return '';
		}
		return $record['epoch'];
	}

	/**
	 * Retire all local standing management permission.
	 * Caller must first verify the authenticated admin form nonce.
	 *
	 * @return bool Whether no record remains.
	 */
	public static function revoke(): bool {
		if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
			return false;
		}
		delete_option( self::OPTION );
		return false === self::saved();
	}
}
