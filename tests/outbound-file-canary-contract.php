<?php
/**
 * Synthetic WordPress owner and Runner contract for the signed file canary.
 * The production class and real Sodium signatures are exercised. Native
 * filesystem/provider effects remain fixtures here, not live-site evidence.
 *
 * @package WordPressConnector
 */

declare(strict_types=1);

namespace Webactueel\WordPressConnector\Security {
	final class Policy {
		public static function publicRepositoryContext(): bool { return $GLOBALS['public_repository']; }
		public static function flag( string $name ): bool { return $GLOBALS['policy_flags'][ $name ] ?? false; }
	}
	final class OutboundReadClient {
		public static function setup_available(): bool { return $GLOBALS['enabled']; }
		public static function configured_keys(): array { return array( $GLOBALS['site_secret'], $GLOBALS['server_public'] ); }
		public static function scheduled_binding( string $a, string $b ): string { return $GLOBALS['binding']; }
	}
	final class OutboundLocalAuthorization {
		public static function current( string $a, string $b ): string { return $GLOBALS['read']; }
		public static function origin(): string { return 'https://fixture.example.org'; }
	}
	final class OutboundReadProtocol {
		public static function audience(): string { return 'https://gateway.example.org'; }
	}
}

namespace Webactueel\WordPressConnector\Runtime {
	final class ProcessedStore {
		public function get( string $id ): ?array { return $GLOBALS['claims'][ $id ] ?? null; }
		public function begin( string $id, string $fingerprint, string $action ): void {
			if ( isset( $GLOBALS['claims'][ $id ] ) ) {
				throw new \RuntimeException( 'Duplicate claim' );
			}
			$GLOBALS['claims'][ $id ] = array( 'state' => 'pending', 'fingerprint' => $fingerprint, 'action' => $action );
		}
		public function put( string $id, string $fingerprint, string $action, string $hash, bool $ok ): void {
			\check_canary( $GLOBALS['claims'][ $id ]['state'] === 'pending' && $GLOBALS['claims'][ $id ]['fingerprint'] === $fingerprint && $GLOBALS['claims'][ $id ]['action'] === $action && $ok, 'Finalize original reservation' );
			$GLOBALS['claims'][ $id ]['state'] = 'completed';
		}
	}
	final class Request {
		public array $data;
		public static function fromArray( array $data ): self {
			$r = new self();
			$r->data = $data;
			return $r;
		}
	}
	final class Runner {
		public function run( Request $request ): array {
			$r = $request->data;
			$p = $r['payload'];
			$g = $GLOBALS['opts']['wpconnector_outbound_file_canary'];
			\check_canary( 42 === $GLOBALS['user'] && $p['path'] === $g['path'], 'Only local owner and exact target' );
			\check_canary( $r['confirm'] === ! $r['dry_run'], 'Native confirmation required for writes' );
			$claim = 'outbound-canary-' . $g['id'];
			\check_canary( $GLOBALS['claims'][ $claim ]['state'] === 'pending', 'Reservation exists before native action' );
			$GLOBALS['calls'][] = $r;
			$ok = true;
			$data = array();
			$current = $GLOBALS['file'];
			switch ( $r['action'] ) {
				case 'filesystem.create_text':
					$ok = null === $current;
					$data = array( 'before' => array( 'exists' => false ) );
					if ( $ok && ! $r['dry_run'] ) {
						$GLOBALS['file'] = $p['content'];
					}
					break;
				case 'filesystem.read_text':
					$ok = is_string( $current );
					if ( $ok ) {
						$data = array( 'file' => array( 'path' => $p['path'], 'bytes' => strlen( $current ), 'sha256' => hash( 'sha256', $current ) ), 'content' => $current );
						if ( $GLOBALS['fail_verify'] && false !== strpos( $r['request_id'], '-verify' ) ) {
							$data['content'] = 'unexpected';
						}
					}
					break;
				case 'filesystem.write_text':
				case 'filesystem.delete_text':
					$ok = is_string( $current ) && hash( 'sha256', $current ) === $p['expected_sha256'] && ! $r['dry_run'];
					if ( $ok ) {
						$GLOBALS['file'] = $p['content'] ?? null;
						$data = array( 'after' => array( 'exists' => null !== $GLOBALS['file'] ) );
					}
					break;
				default:
					throw new \RuntimeException( 'Unexpected native action' );
			}
			return array( 'ok' => $ok, 'request_id' => $r['request_id'], 'action' => $r['action'], 'dry_run' => $r['dry_run'], 'data' => $data );
		}
	}
}

namespace {
	use Webactueel\WordPressConnector\Security\OutboundFileCanary as Canary;
	use Webactueel\WordPressConnector\Security\OutboundReadProtocol as Protocol;
	use Webactueel\WordPressConnector\Runtime\Runner;

	require __DIR__ . '/../plugin/wordpressconnector/includes/Security/class-outboundfilecanary.php';
	if ( ! function_exists( 'sodium_crypto_sign_keypair' ) ) {
		echo "SKIP: Sodium unavailable\n";
		exit;
	}
	function check_canary( bool $ok, string $message ): void {
		if ( ! $ok ) { throw new RuntimeException( $message ); }
	}
	function wp_get_environment_type(): string { return $GLOBALS['environment']; }
	function is_admin(): bool { return $GLOBALS['admin']; }
	function current_user_can( $cap ): bool { return 42 === $GLOBALS['user'] && in_array( $cap, array( 'manage_options', 'edit_themes' ), true ) && $GLOBALS['owner'] && ( 'edit_themes' !== $cap || $GLOBALS['theme_edit'] ); }
	function get_current_user_id(): int { return $GLOBALS['user']; }
	function get_userdata( $id ) { return 42 === $id ? (object) array( 'ID' => 42 ) : false; }
	function user_can( $id, $cap ): bool { return 42 === $id && $GLOBALS['owner'] && in_array( $cap, array( 'manage_options', 'edit_themes' ), true ) && ( 'edit_themes' !== $cap || $GLOBALS['theme_edit'] ); }
	function wp_is_file_mod_allowed( $context ): bool { return 'connector_filesystem' === $context && $GLOBALS['file_mod_allowed']; }
	function wp_set_current_user( $id ): void { $GLOBALS['user'] = $id; }
	function get_stylesheet(): string { return $GLOBALS['theme']; }
	function wp_cache_delete( $key, $group ): bool { return true; }
	function get_option( $key, $default ) { return $GLOBALS['opts'][ $key ] ?? $default; }
	function add_option( $key, $value, $unused, $autoload ): bool {
		if ( isset( $GLOBALS['opts'][ $key ] ) || false !== $autoload ) { return false; }
		$GLOBALS['opts'][ $key ] = $value;
		return true;
	}
	function delete_option( $key ): bool { unset( $GLOBALS['opts'][ $key ] ); return true; }
	function wp_doing_cron(): bool { return ! $GLOBALS['admin']; }
	function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
	function is_wp_error( $value ): bool { return false; }
	function wp_remote_retrieve_response_code( $reply ): int { return $reply['status']; }
	function wp_remote_retrieve_header( $reply, $name ): string { return $reply['headers'][ $name ] ?? ''; }
	function wp_remote_retrieve_body( $reply ): string { return $reply['body'] ?? ''; }
	function sign_canary_job( array $job, string $domain = 'webactueel/wordpress-outbound-file-canary/v1' ): array {
		$body = json_encode( $job, JSON_UNESCAPED_SLASHES );
		$signature = sodium_bin2base64( sodium_crypto_sign_detached( $domain . "\njob\n" . $body, $GLOBALS['server_secret'] ), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING );
		return array( 'status' => 200, 'body' => $body, 'headers' => array( 'content-type' => 'application/json', 'x-wp-read-signature' => $signature ) );
	}
	function wp_safe_remote_post( $url, $args ): array {
		check_canary( 0 === $args['redirection'] && true === $args['sslverify'], 'Fixed TLS transport' );
		$body = $args['body'];
		$p = json_decode( $body, true );
		$kind = basename( $url );
		$g = $GLOBALS['opts'][ Canary::OPTION ];
		$successor = isset( $g['job'] );
		$domain = $successor ? 'webactueel/wordpress-outbound-file-canary/v2' : 'webactueel/wordpress-outbound-file-canary/v1';
		check_canary( in_array( $kind, array( 'poll', 'result' ), true ) && $url === Protocol::audience() . '/wordpress/outbound/file-canary/' . ( $successor ? 'v2/' : '' ) . $kind, 'No generic transport' );
		if ( $successor ) {
			check_canary( $p['job'] === $g['job'], 'Exact new job ID' );
			if ( 'poll' === $kind ) {
				check_canary( $p['approved_at'] === $g['approved_at'] && $p['consent_exp'] === $g['approved_at'] + 1800, 'Fresh owner timestamp bound to poll' );
			}
		}
		check_canary( $p['grant'] === $GLOBALS['binding'] && $args['headers']['X-WP-Read-Binding'] === $p['grant'], 'Exact signed binding' );
		check_canary( sodium_crypto_sign_verify_detached( sodium_base642bin( $args['headers']['X-WP-Read-Signature'], SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING ), $domain . "\n" . $kind . "\n" . $body, $GLOBALS['site_public'] ), 'Real site signature' );
		++$GLOBALS['requests'];
		if ( 'result' === $kind ) {
			$GLOBALS['receipt'] = $p['result'];
			return array( 'status' => 204 );
		}
		$j = array(
			'aud' => $p['aud'], 'site' => $p['site'], 'grant' => $p['grant'], 'nonce' => $p['nonce'],
			'consent' => $p['consent'], 'path' => $p['path'], 'job' => $successor ? $g['job'] : str_repeat( 'c', 32 ),
			'exp' => time() + 20, 'action' => Canary::ACTION,
		);
		if ( 'server-denied' === $GLOBALS['mode'] ) { return array( 'status' => 403 ); }
		if ( 'wrong-origin' === $GLOBALS['mode'] ) { $j['site'] = 'https://other.example.org'; }
		if ( 'wrong-path' === $GLOBALS['mode'] ) { $j['path'] = 'wp-content/themes/fixture/style.css'; }
		if ( 'wrong-nonce' === $GLOBALS['mode'] ) { $j['nonce'] = str_repeat( 'd', 32 ); }
		if ( 'expired' === $GLOBALS['mode'] ) { $j['exp'] = time() - 1; }
		if ( 'revoke' === $GLOBALS['mode'] ) { unset( $GLOBALS['opts'][ Canary::OPTION ] ); }
		if ( 'wrong-job' === $GLOBALS['mode'] ) { $j['job'] = str_repeat( 'd', 32 ); }
		if ( 'old-frame' === $GLOBALS['mode'] ) { $domain = 'webactueel/wordpress-outbound-file-canary/v1'; }
		return sign_canary_job( $j, 'read-frame' === $GLOBALS['mode'] ? 'webactueel/wordpress-outbound-read/v1' : $domain );
	}
	function reset_canary(): void {
		$GLOBALS['opts'] = array();
		$GLOBALS['claims'] = array();
		$GLOBALS['calls'] = array();
		$GLOBALS['file'] = null;
		$GLOBALS['requests'] = 0;
		$GLOBALS['receipt'] = null;
		$GLOBALS['user'] = 42;
		$GLOBALS['admin'] = true;
		$GLOBALS['owner'] = true;
		$GLOBALS['theme_edit'] = true;
		$GLOBALS['file_mod_allowed'] = true;
		$GLOBALS['public_repository'] = false;
		$GLOBALS['policy_flags'] = array(
			'WPCONNECTOR_ALLOW_PRIVILEGED' => true,
			'WPCONNECTOR_ALLOW_WRITES' => true,
			'WPCONNECTOR_ALLOW_FILESYSTEM_WRITES' => true,
		);
		$GLOBALS['enabled'] = true;
		$GLOBALS['environment'] = 'staging';
		$GLOBALS['binding'] = str_repeat( 'a', 32 );
		$GLOBALS['read'] = str_repeat( 'b', 32 );
		$GLOBALS['theme'] = 'fixture';
		$GLOBALS['mode'] = 'normal';
		$GLOBALS['fail_verify'] = false;
	}
	function tick_canary(): void {
		$GLOBALS['admin'] = false;
		$GLOBALS['user'] = 0;
		Canary::tick( new Runner() );
		check_canary( 0 === $GLOBALS['user'], 'Cron identity restored' );
		$GLOBALS['admin'] = true;
		$GLOBALS['user'] = 42;
	}
	$site = sodium_crypto_sign_keypair();
	$server = sodium_crypto_sign_keypair();
	$GLOBALS['site_secret'] = sodium_crypto_sign_secretkey( $site );
	$GLOBALS['site_public'] = sodium_crypto_sign_publickey( $site );
	$GLOBALS['server_secret'] = sodium_crypto_sign_secretkey( $server );
	$GLOBALS['server_public'] = sodium_crypto_sign_publickey( $server );
	reset_canary();
	tick_canary();
	check_canary( 0 === $GLOBALS['requests'], 'Read-only grant sends no write poll' );
	$expected_path = Canary::approval_path();
	check_canary( '' !== $expected_path && 'ready' === Canary::approval_status()['status'], 'Connected administrator has a bounded test target' );
	foreach ( array(
		'theme_edit' => 'theme_capability_denied',
		'file_mod_allowed' => 'file_modifications_denied',
		'WPCONNECTOR_ALLOW_PRIVILEGED' => 'privileged_denied',
		'WPCONNECTOR_ALLOW_WRITES' => 'writes_denied',
		'WPCONNECTOR_ALLOW_FILESYSTEM_WRITES' => 'filesystem_writes_denied',
	) as $gate => $reason ) {
		reset_canary();
		check_canary( Canary::approve( Canary::approval_path() ), 'Existing independent consent' );
		if ( array_key_exists( $gate, $GLOBALS['policy_flags'] ) ) {
			$GLOBALS['policy_flags'][ $gate ] = false;
		} else {
			$GLOBALS[ $gate ] = false;
		}
		check_canary( array( 'status' => $reason, 'path' => '' ) === Canary::approval_status(), 'Exact local denial status: ' . $reason );
		tick_canary();
		check_canary( 0 === $GLOBALS['requests'] && array() === $GLOBALS['calls'] && array() === $GLOBALS['claims'], 'Denied policy cannot dispatch or mutate: ' . $reason );
	}
	reset_canary();
	$GLOBALS['theme_edit'] = false;
	check_canary( 'theme_capability_denied' === Canary::approval_status()['status'] && ! Canary::approve( $expected_path ), 'Administrator consent cannot override a denied WordPress capability' );
	reset_canary();
	$GLOBALS['public_repository'] = true;
	check_canary( 'privileged_denied' === Canary::approval_status()['status'], 'Public repository is not an authorized private write context' );
	reset_canary();
	$GLOBALS['read'] = '';
	check_canary( 'connection_required' === Canary::approval_status()['status'], 'Missing binding or read consent is visible' );
	reset_canary();
	foreach ( array( 'production', 'staging', 'development', 'local' ) as $label ) {
		$GLOBALS['environment'] = $label;
		check_canary( $expected_path === Canary::approval_path() && ! Canary::approve( 'anything' ), 'Environment label cannot change the exact consent target' );
	}
	$GLOBALS['enabled'] = false;
	check_canary( '' === Canary::approval_path() && ! Canary::approve( $expected_path ), 'Disabled local connection cannot authorize a test' );
	$GLOBALS['enabled'] = true;
	$GLOBALS['environment'] = 'production';
	$GLOBALS['owner'] = false;
	check_canary( '' === Canary::approval_path(), 'Owner capability required' );
	$GLOBALS['owner'] = true;
	$path = Canary::approval_path();
	check_canary( '' !== $path && false !== strpos( $path, 'wp-content/themes/fixture/wpconnector-canary-' ), 'Exact derived inert file path' );
	check_canary( ! Canary::approve( $path . "\n" ) && ! Canary::approve( 'wp-content/themes/fixture/style.css' ), 'No alternate path' );
	foreach ( array( 'server-denied', 'wrong-origin', 'wrong-path', 'wrong-nonce', 'expired', 'read-frame', 'revoke' ) as $case ) {
		reset_canary();
		$GLOBALS['environment'] = 'production';
		check_canary( Canary::approve( Canary::approval_path() ), 'Separate consent' );
		$GLOBALS['mode'] = $case;
		tick_canary();
		check_canary( array() === $GLOBALS['calls'] && array() === $GLOBALS['claims'] && null === $GLOBALS['file'], 'Invalid/revoked job cannot reach native I/O: ' . $case );
	}
	reset_canary();
	$GLOBALS['environment'] = 'production';
	check_canary( Canary::approve( Canary::approval_path() ), 'Explicit consent for approved synthetic target without staging label' );
	tick_canary();
	$receipt = $GLOBALS['receipt'];
	check_canary( 'complete' === $receipt['status'] && true === $receipt['removed'] && null === $GLOBALS['file'], 'Roundtrip and removal verified' );
	check_canary( 'already_claimed' === Canary::approval_status()['status'] && '' === Canary::approval_path(), 'Completed test is visible but cannot be approved again' );
	check_canary( hash( 'sha256', "Webactueel connector canary: original\n" ) === $receipt['original_sha256'] && $receipt['original_sha256'] === $receipt['restored_sha256'] && $receipt['original_sha256'] !== $receipt['changed_sha256'], 'Exact original and restored hashes' );
	$writes = array_values( array_filter( $GLOBALS['calls'], static function ( array $r ): bool { return ! $r['dry_run']; } ) );
	check_canary( array_column( $writes, 'action' ) === array( 'filesystem.create_text', 'filesystem.write_text', 'filesystem.write_text', 'filesystem.delete_text' ), 'Four fixed mutations only' );
	$before = count( $GLOBALS['calls'] );
	tick_canary();
	check_canary( count( $GLOBALS['calls'] ) === $before, 'No repeated execution' );
	reset_canary();
	check_canary( Canary::approve( Canary::approval_path() ), 'Explicit staging consent' );
	$GLOBALS['file'] = 'foreign existing file';
	tick_canary();
	check_canary( 'unknown' === $GLOBALS['receipt']['status'] && 'foreign existing file' === $GLOBALS['file'] && 1 === count( $GLOBALS['calls'] ), 'Existing file never overwritten' );
	reset_canary();
	check_canary( Canary::approve( Canary::approval_path() ), 'Explicit staging consent' );
	$GLOBALS['fail_verify'] = true;
	tick_canary();
	check_canary( 'unknown' === $GLOBALS['receipt']['status'] && 'verify' === $GLOBALS['receipt']['step'], 'Ambiguous readback remains unknown' );
	$before = count( $GLOBALS['calls'] );
	tick_canary();
	check_canary( count( $GLOBALS['calls'] ) === $before, 'Unknown outcome not retried' );
	reset_canary();
	$job = str_repeat( 'e', 32 );
	check_canary( ! Canary::approve( Canary::approval_path(), 'INVALID' ), 'Malformed successor ID denied' );
	check_canary( Canary::approve( Canary::approval_path(), $job ), 'Fresh explicit successor owner consent' );
	check_canary( ! Canary::approve( $path, str_repeat( 'f', 32 ) ), 'Cannot replace a saved grant' );
	tick_canary();
	check_canary( 'complete' === $GLOBALS['receipt']['status'] && null === $GLOBALS['file'], 'V2 signed successor completes existing native roundtrip' );
	$before = count( $GLOBALS['calls'] );
	tick_canary();
	check_canary( count( $GLOBALS['calls'] ) === $before, 'V2 replay denied locally' );
	foreach ( array( 'wrong-job', 'old-frame', 'wrong-path', 'wrong-origin', 'wrong-nonce', 'revoke' ) as $case ) {
		reset_canary();
		check_canary( Canary::approve( Canary::approval_path(), $job ), 'Explicit successor approval' );
		$GLOBALS['mode'] = $case;
		tick_canary();
		check_canary( array() === $GLOBALS['calls'] && array() === $GLOBALS['claims'] && null === $GLOBALS['file'], 'V2 invalid job cannot reach I/O: ' . $case );
	}
	reset_canary();
	check_canary( Canary::approve( Canary::approval_path(), $job ), 'Successor grant' );
	$GLOBALS['opts'][ Canary::OPTION ]['approved_at'] -= 1;
	tick_canary();
	check_canary( 0 === $GLOBALS['requests'] && array() === $GLOBALS['calls'], 'Altered timestamp is not accepted' );
	echo "PASS: successor job identity, new signed domain, owner timestamp, invalid and replay cases\n";
	echo "PASS: local native policy preflight, visible denial reasons, no blocked dispatch, exact signed consent, fixed Runner actions, readback, restoration and no replay\n";
}
