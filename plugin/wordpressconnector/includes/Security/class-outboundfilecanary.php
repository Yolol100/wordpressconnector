<?php
/**
 * One separately consented, signed text-file roundtrip on an explicitly approved test target.
 *
 * @package WordPressConnector
 */

declare(strict_types=1);

namespace Webactueel\WordPressConnector\Security;

use RuntimeException;
use Throwable;
use Webactueel\WordPressConnector\Runtime\ProcessedStore;
use Webactueel\WordPressConnector\Runtime\Request;
use Webactueel\WordPressConnector\Runtime\Runner;

/**
 * The existing outbound reader never executes a write. This narrow canary
 * shares its keys, binding and cron hook but has distinct consent and frames.
 */
final class OutboundFileCanary {
	public const OPTION            = 'wpconnector_outbound_file_canary';
	public const ACTION            = 'filesystem.canary.roundtrip';
	private const DOMAIN           = 'webactueel/wordpress-outbound-file-canary/v1';
	private const SUCCESSOR_DOMAIN = 'webactueel/wordpress-outbound-file-canary/v2';
	private const ORIGINAL         = "Webactueel connector canary: original\n";
	private const CHANGED          = "Webactueel connector canary: changed\n";
	private const TTL              = 1800;

	/** Local eligibility is independent of the WordPress environment label. */
	public static function available(): bool {
		// Dispatch still requires the gateway's exact approved test origin,
		// its signed job and the independent local owner consent below.
		return OutboundReadClient::setup_available() &&
			( ! defined( 'WPCONNECTOR_OUTBOUND_FILE_CANARY_ENABLED' ) || true === constant( 'WPCONNECTOR_OUTBOUND_FILE_CANARY_ENABLED' ) );
	}

	/**
	 * Validate a fixed lowercase identifier.
	 *
	 * @param mixed $value Identifier.
	 * @return bool
	 */
	private static function hex( $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/^[a-f0-9]{32}\z/', $value );
	}

	/**
	 * Derive the only possible file from the existing local enrollment.
	 *
	 * @param string $binding Exact active central binding.
	 * @param string $read Local read consent.
	 * @return array|null Consent ID and target path.
	 */
	private static function target( string $binding, string $read ): ?array {
		$theme = get_stylesheet();
		if ( ! self::hex( $binding ) || ! self::hex( $read ) || ! is_string( $theme ) ||
			1 !== preg_match( '/^[A-Za-z0-9_-]{1,80}\z/', $theme ) ) {
			return null;
		}
		$id   = substr( hash( 'sha256', self::DOMAIN . "\n" . $binding . "\n" . $read . "\n" . $theme ), 0, 32 );
		$path = 'wp-content/themes/' . $theme . '/wpconnector-canary-' . $id . '.txt';
		return array(
			'id'   => $id,
			'path' => $path,
		);
	}

	/**
	 * Fresh, non-autoloaded local consent.
	 *
	 * @return mixed
	 */
	private static function saved() {
		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		return get_option( self::OPTION, false );
	}

	/**
	 * Resolve the same currently approved connection without exposing keys.
	 *
	 * @param string $site_key Local signing key.
	 * @param string $server_key Pinned service key.
	 * @return array|null
	 */
	private static function context( string $site_key, string $server_key ): ?array {
		if ( ! self::available() ) {
			return null;
		}
		$read    = OutboundLocalAuthorization::current( $site_key, $server_key );
		$binding = OutboundReadClient::scheduled_binding( $site_key, $server_key );
		$target  = self::target( $binding, $read );
		if ( null === $target ) {
			return null;
		}
		return $target + array(
			'binding' => $binding,
			'read'    => $read,
			'origin'  => OutboundLocalAuthorization::origin(),
		);
	}

	/**
	 * Read the existing native write policy under the current WordPress identity.
	 * Consent is an additional gate, never a grant of WordPress capabilities.
	 *
	 * @return string Stable local denial reason, or empty when eligible.
	 */
	private static function local_write_blocker(): string {
		if ( ! current_user_can( 'manage_options' ) ) {
			return 'admin_required';
		}
		if ( ! current_user_can( 'edit_themes' ) ) {
			if ( defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT ) {
				return 'file_edit_disabled';
			}
			if ( defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS ) {
				return 'file_modifications_denied';
			}
			return 'theme_capability_denied';
		}
		if ( function_exists( 'wp_is_file_mod_allowed' ) && ! wp_is_file_mod_allowed( 'connector_filesystem' ) ) {
			return 'file_modifications_denied';
		}
		if ( Policy::publicRepositoryContext() || ! Policy::flag( 'WPCONNECTOR_ALLOW_PRIVILEGED' ) ) {
			return 'privileged_denied';
		}
		if ( ! Policy::flag( 'WPCONNECTOR_ALLOW_WRITES' ) ) {
			return 'writes_denied';
		}
		if ( ! Policy::flag( 'WPCONNECTOR_ALLOW_FILESYSTEM_WRITES' ) ) {
			return 'filesystem_writes_denied';
		}
		return '';
	}

	/**
	 * Local administrator-only status; no keys, binding IDs or consent records.
	 *
	 * @return array Stable status code and the exact path only when approvable.
	 */
	public static function approval_status(): array {
		$status = static function ( string $reason ): array {
			return array(
				'status' => $reason,
				'path'   => '',
			);
		};
		if ( ! is_admin() || ! current_user_can( 'manage_options' ) || get_current_user_id() <= 0 ) {
			return $status( 'admin_required' );
		}
		if ( ! self::available() ) {
			return $status( 'disabled' );
		}
		$blocker = self::local_write_blocker();
		if ( '' !== $blocker ) {
			return $status( $blocker );
		}
		list( $site_key, $server_key ) = OutboundReadClient::configured_keys();
		$context                       = self::context( $site_key, $server_key );
		if ( null === $context ) {
			return $status( 'connection_required' );
		}
		if ( null !== ( new ProcessedStore() )->get( 'outbound-canary-' . $context['id'] ) ) {
			return $status( 'already_claimed' );
		}
		if ( false !== self::saved() ) {
			return $status( null === self::current( $site_key, $server_key ) ? 'consent_inactive' : 'consent_recorded' );
		}
		return array(
			'status' => 'ready',
			'path'   => $context['path'],
		);
	}

	/**
	 * Exact target for the native administrator consent form; read only.
	 *
	 * @return string Empty when the first test cannot be approved.
	 */
	public static function approval_path(): string {
		return self::approval_status()['path'];
	}

	/**
	 * Called only after the distinct authenticated admin form nonce.
	 *
	 * @param string $path Exact target shown in the owner's form.
	 * @param string $job Fresh successor job ID, or empty for the original test.
	 * @return bool
	 */
	public static function approve( string $path, string $job = '' ): bool {
		if ( ( '' !== $job && ! self::hex( $job ) ) || '' === $path || self::approval_path() !== $path || get_current_user_id() <= 0 ) {
			return false;
		}
		list( $site_key, $server_key ) = OutboundReadClient::configured_keys();
		$context                       = self::context( $site_key, $server_key );
		if ( null === $context || $path !== $context['path'] ) {
			return false;
		}
		$now    = time();
		$record = $context + array(
			'owner'   => get_current_user_id(),
			'expires' => $now + self::TTL,
		);
		if ( '' !== $job ) {
			$record['job']         = $job;
			$record['approved_at'] = $now;
		}
		return add_option( self::OPTION, $record, '', false ) && self::saved() === $record;
	}

	/** Whether the local form has an existing consent to revoke. */
	public static function has_consent(): bool {
		return false !== self::saved();
	}

	/** Prevent future dispatch. Already started work is not automatically replayed. */
	public static function revoke(): bool {
		if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
			return false;
		}
		delete_option( self::OPTION );
		return false === self::saved();
	}

	/**
	 * Revalidate the exact local owner, live read binding, origin and path.
	 *
	 * @param string $site_key Local signing key.
	 * @param string $server_key Pinned service key.
	 * @return array|null
	 */
	private static function current( string $site_key, string $server_key ): ?array {
		$context   = self::context( $site_key, $server_key );
		$g         = self::saved();
		$successor = is_array( $g ) && ( array_key_exists( 'job', $g ) || array_key_exists( 'approved_at', $g ) );
		if ( $successor && ( ! self::hex( $g['job'] ?? null ) || ! is_int( $g['approved_at'] ?? null ) ||
			! is_int( $g['expires'] ?? null ) || $g['approved_at'] > time() || $g['expires'] !== $g['approved_at'] + self::TTL ) ) {
			return null;
		}
		if ( null === $context || ! is_array( $g ) || count( $g ) !== count( $context ) + ( $successor ? 4 : 2 ) ||
			! is_int( $g['owner'] ?? null ) || $g['owner'] <= 0 ||
			! is_int( $g['expires'] ?? null ) || $g['expires'] <= time() || $g['expires'] > time() + self::TTL ||
			! get_userdata( $g['owner'] ) || ! user_can( $g['owner'], 'manage_options' ) || ! user_can( $g['owner'], 'edit_themes' ) ) {
			return null;
		}
		foreach ( $context as $key => $value ) {
			if ( ( $g[ $key ] ?? null ) !== $value ) {
				return null;
			}
		}
		return $g;
	}

	/**
	 * Validate the distinct signed server job and exact owner-approved target.
	 *
	 * @param array  $grant Current local consent.
	 * @param string $nonce Original poll nonce.
	 * @param string $body Raw response bytes.
	 * @param string $proof Canonical detached signature.
	 * @param string $server_key Pinned public key bytes.
	 * @param int    $now Current UNIX seconds.
	 * @return array|null
	 */
	public static function verify_job( array $grant, string $nonce, string $body, string $proof, string $server_key, int $now ): ?array {
		if ( strlen( $body ) > 1024 || strlen( $server_key ) !== 32 || ! self::hex( $nonce ) ||
			1 !== preg_match( '/^[A-Za-z0-9_-]{86}\z/', $proof ) ) {
			return null;
		}
		$domain = isset( $grant['job'] ) ? self::SUCCESSOR_DOMAIN : self::DOMAIN;
		try {
			$sig = sodium_base642bin( $proof, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING );
			if ( strlen( $sig ) !== 64 || sodium_bin2base64( $sig, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING ) !== $proof ||
				! sodium_crypto_sign_verify_detached( $sig, $domain . "\njob\n" . $body, $server_key ) ) {
				return null;
			}
		} catch ( Throwable $error ) {
			return null;
		}
		$j        = json_decode( $body, true, 8 );
		$expected = array(
			'aud'     => OutboundReadProtocol::audience(),
			'site'    => $grant['origin'],
			'grant'   => $grant['binding'],
			'nonce'   => $nonce,
			'consent' => $grant['id'],
			'path'    => $grant['path'],
			'action'  => self::ACTION,
		);
		if ( ! is_array( $j ) || count( $j ) !== count( $expected ) + 2 || ! self::hex( $j['job'] ?? null ) ||
			! is_int( $j['exp'] ?? null ) || $j['exp'] <= $now || $j['exp'] > $now + 30 || $j['exp'] > $grant['expires'] ) {
			return null;
		}
		if ( isset( $grant['job'] ) && $j['job'] !== $grant['job'] ) {
			return null;
		}
		foreach ( $expected as $key => $value ) {
			if ( ( $j[ $key ] ?? null ) !== $value ) {
				return null;
			}
		}
		return $j;
	}

	/**
	 * Send only a fixed, bounded, domain-separated request.
	 *
	 * @param string $kind Poll or result.
	 * @param array  $g Existing local consent.
	 * @param array  $fields Purpose-specific data.
	 * @param string $site_key Local signing key.
	 * @return array|\WP_Error|null
	 */
	private static function send( string $kind, array $g, array $fields, string $site_key ) {
		if ( ! in_array( $kind, array( 'poll', 'result' ), true ) ) {
			return null;
		}
		$successor = isset( $g['job'] );
		$domain    = $successor ? self::SUCCESSOR_DOMAIN : self::DOMAIN;
		if ( $successor && 'poll' === $kind ) {
			$fields['job']         = $g['job'];
			$fields['approved_at'] = $g['approved_at'];
		}
		if ( $successor && 'result' === $kind && ( $fields['job'] ?? null ) !== $g['job'] ) {
			return null;
		}
		$body = wp_json_encode(
			array(
				'aud'     => OutboundReadProtocol::audience(),
				'site'    => $g['origin'],
				'grant'   => $g['binding'],
				'nonce'   => $fields['nonce'] ?? bin2hex( random_bytes( 16 ) ),
				'ts'      => time(),
				'consent' => $g['id'],
				'path'    => $g['path'],
			) + $fields,
			JSON_UNESCAPED_SLASHES
		);
		if ( ! is_string( $body ) || strlen( $body ) > 2048 ) {
			return null;
		}
		$proof = sodium_bin2base64( sodium_crypto_sign_detached( $domain . "\n" . $kind . "\n" . $body, $site_key ), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING );
		return wp_safe_remote_post(
			OutboundReadProtocol::audience() . '/wordpress/outbound/file-canary/' . ( $successor ? 'v2/' : '' ) . $kind,
			array(
				'headers'             => array(
					'Content-Type'        => 'application/json',
					'X-WP-Read-Binding'   => $g['binding'],
					'X-WP-Read-Signature' => $proof,
				),
				'body'                => $body,
				'redirection'         => 0,
				'sslverify'           => true,
				'timeout'             => 5,
				'limit_response_size' => 1024,
			)
		);
	}

	/**
	 * Run the fixed registered action through the existing Runner guards.
	 *
	 * @param Runner $runner Existing authorized native Runner.
	 * @param string $job Exact signed job ID.
	 * @param string $step Fixed step suffix.
	 * @param string $action Fixed registered native action.
	 * @param array  $payload Fixed target and bytes/checksum.
	 * @param bool   $dry_run Whether this is a read or preview.
	 * @return array
	 * @throws RuntimeException On any unverified or replayed result.
	 */
	private static function run( Runner $runner, string $job, string $step, string $action, array $payload, bool $dry_run ): array {
		$id     = 'file-canary-' . $job . '-' . $step;
		$result = $runner->run(
			Request::fromArray(
				array(
					'version'    => 1,
					'request_id' => $id,
					'action'     => $action,
					'payload'    => $payload,
					'dry_run'    => $dry_run,
					'confirm'    => ! $dry_run,
				)
			)
		);
		if ( true !== ( $result['ok'] ?? false ) || ( $result['request_id'] ?? null ) !== $id ||
			( $result['action'] ?? null ) !== $action || ( $result['dry_run'] ?? null ) !== $dry_run ||
			! is_array( $result['data'] ?? null ) || ! empty( $result['data']['idempotent_replay'] ) ) {
			throw new RuntimeException( 'File canary native outcome unavailable.' );
		}
		return $result['data'];
	}

	/**
	 * Verify exact content through a separate native read.
	 *
	 * @param Runner $runner Existing Runner.
	 * @param string $job Signed job ID.
	 * @param string $step Fixed step suffix.
	 * @param string $path Exact target.
	 * @param string $content Expected synthetic bytes.
	 * @return string Verified SHA-256.
	 * @throws RuntimeException When readback differs.
	 */
	private static function read( Runner $runner, string $job, string $step, string $path, string $content ): string {
		$data = self::run( $runner, $job, $step, 'filesystem.read_text', array( 'path' => $path ), true );
		$sha  = hash( 'sha256', $content );
		if ( ( $data['file']['path'] ?? null ) !== $path || ( $data['file']['sha256'] ?? null ) !== $sha ||
			( $data['file']['bytes'] ?? null ) !== strlen( $content ) || ( $data['content'] ?? null ) !== $content ) {
			throw new RuntimeException( 'File canary readback unavailable.' );
		}
		return $sha;
	}

	/**
	 * Process one signed test from the existing cron hook. A durable native
	 * reservation precedes every mutation. Unknown outcomes are never retried.
	 *
	 * @param Runner $runner Existing Runner from Plugin::boot.
	 * @throws RuntimeException On a failed native step; caught before submitting the receipt.
	 */
	public static function tick( Runner $runner ): void {
		if ( ! wp_doing_cron() || ! self::available() ) {
			return;
		}
		list( $site_key, $server_key ) = OutboundReadClient::configured_keys();
		$g                             = self::current( $site_key, $server_key );
		if ( null === $g ) {
			return;
		}
		// Check the consented owner's current policy before polling the gateway.
		// Never change capabilities or dispatch a known-blocked test.
		$prior_user = get_current_user_id();
		try {
			wp_set_current_user( $g['owner'] );
			if ( get_current_user_id() !== $g['owner'] || '' !== self::local_write_blocker() ) {
				return;
			}
		} finally {
			wp_set_current_user( $prior_user );
		}
		$store = new ProcessedStore();
		$claim = 'outbound-canary-' . $g['id'];
		if ( null !== $store->get( $claim ) ) {
			return;
		}
		try {
			// The nonce is retained only for this synchronous request.
			$nonce = bin2hex( random_bytes( 16 ) );
			$reply = self::send(
				'poll',
				$g,
				array(
					'consent_exp' => $g['expires'],
					'nonce'       => $nonce,
				),
				$site_key
			);
			if ( null === $reply || is_wp_error( $reply ) || 200 !== wp_remote_retrieve_response_code( $reply ) ||
				'application/json' !== wp_remote_retrieve_header( $reply, 'content-type' ) ) {
				return;
			}
			$body  = wp_remote_retrieve_body( $reply );
			$proof = wp_remote_retrieve_header( $reply, 'x-wp-read-signature' );
			$j     = is_string( $body ) && is_string( $proof ) ? self::verify_job( $g, $nonce, $body, $proof, $server_key, time() ) : null;
			if ( null === $j || self::current( $site_key, $server_key ) !== $g ) {
				return;
			}
			$step        = 'claim';
			$fingerprint = hash( 'sha256', $body );
			// Atomic insert-only reservation, using the existing processed store.
			$store->begin( $claim, $fingerprint, self::ACTION );
		} catch ( Throwable $error ) {
			// No new native action is attempted when the dispatch is uncertain.
			return;
		}
		$prior_user = get_current_user_id();
		$result     = array(
			'status' => 'unknown',
			'step'   => $step,
		);
		try {
			wp_set_current_user( $g['owner'] );
			if ( get_current_user_id() !== $g['owner'] || '' !== self::local_write_blocker() ) {
				throw new RuntimeException( 'File canary native write permission changed.' );
			}
			$path    = $g['path'];
			$job     = $j['job'];
			$step    = 'create';
			$create  = array(
				'path'    => $path,
				'content' => self::ORIGINAL,
			);
			$preview = self::run( $runner, $job, 'create-preview', 'filesystem.create_text', $create, true );
			if ( ( $preview['before']['exists'] ?? null ) !== false || $j['exp'] <= time() ||
				self::current( $site_key, $server_key ) !== $g || '' !== self::local_write_blocker() ) {
				throw new RuntimeException( 'File canary consent or target changed.' );
			}
			// One approved, synchronous transaction. The lease limits the start,
			// not the already authorized restoration and cleanup.
			self::run( $runner, $job, 'create', 'filesystem.create_text', $create, false );
			$step     = 'read';
			$original = self::read( $runner, $job, 'read', $path, self::ORIGINAL );
			$step     = 'write';
			self::run(
				$runner,
				$job,
				'write',
				'filesystem.write_text',
				array(
					'path'            => $path,
					'content'         => self::CHANGED,
					'expected_sha256' => $original,
				),
				false
			);
			$step    = 'verify';
			$changed = self::read( $runner, $job, 'verify', $path, self::CHANGED );
			$step    = 'restore';
			self::run(
				$runner,
				$job,
				'restore',
				'filesystem.write_text',
				array(
					'path'            => $path,
					'content'         => self::ORIGINAL,
					'expected_sha256' => $changed,
				),
				false
			);
			$step     = 'restore_verify';
			$restored = self::read( $runner, $job, 'restore-verify', $path, self::ORIGINAL );
			$step     = 'remove';
			$removed  = self::run(
				$runner,
				$job,
				'remove',
				'filesystem.delete_text',
				array(
					'path'            => $path,
					'expected_sha256' => $restored,
				),
				false
			);
			$absence  = self::run( $runner, $job, 'absence', 'filesystem.create_text', $create, true );
			if ( ( $removed['after']['exists'] ?? null ) !== false || ( $absence['before']['exists'] ?? null ) !== false ) {
				throw new RuntimeException( 'File canary removal unverified.' );
			}
			$step     = 'finalize';
			$complete = array(
				'status'          => 'complete',
				'original_sha256' => $original,
				'changed_sha256'  => $changed,
				'restored_sha256' => $restored,
				'removed'         => true,
			);
			$store->put( $claim, $fingerprint, self::ACTION, hash( 'sha256', (string) wp_json_encode( $complete ) ), true );
			$result = $complete;
		} catch ( Throwable $error ) {
			// Keep the pending claim and native recovery records. Never guess
			// ownership or retry a failed write/delete after an ambiguous result.
			$result = array(
				'status' => 'unknown',
				'step'   => $step,
			);
		} finally {
			wp_set_current_user( $prior_user );
		}
		try {
			self::send(
				'result',
				$g,
				array(
					'job'    => $j['job'],
					'result' => $result,
				),
				$site_key
			);
		} catch ( Throwable $error ) {
			// The central job stays dispatched/unknown. No new mutation.
			return;
		}
	}
}
