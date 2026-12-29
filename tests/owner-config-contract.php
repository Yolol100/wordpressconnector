<?php
/**
 * Owner config contract: the Connect button maintains the three owner
 * management constants in wp-config.php itself.
 *
 * Run: php tests/owner-config-contract.php
 *
 * @package WordPressConnector
 */

declare(strict_types=1);

namespace {
	require_once dirname( __DIR__ ) . '/plugin/wordpressconnector/includes/Security/class-ownerconfig.php';

	use Webactueel\WordPressConnector\Security\OwnerConfig;

	$checks   = 0;
	$failures = array();
	$assert   = static function ( bool $ok, string $message ) use ( &$checks, &$failures ): void {
		++$checks;
		if ( ! $ok ) {
			$failures[] = $message;
		}
	};
	$count_defines = static function ( string $contents, string $name ): int {
		return (int) preg_match_all( '/\bdefine\s*\(\s*[\'"]' . $name . '[\'"]\s*,/', $contents );
	};

	$base = "<?php\n"
		. "define('DB_NAME', 'wordpress');\n"
		. "\$table_prefix = 'wp_';\n"
		. "if ( ! defined( 'ABSPATH' ) ) {\n"
		. "\tdefine( 'ABSPATH', __DIR__ . '/' );\n"
		. "}\n"
		. "/* That's all, stop editing! Happy publishing. */\n"
		. "require_once ABSPATH . 'wp-settings.php';\n";

	// The maintained set and its canonical lines.
	$assert(
		OwnerConfig::desired_constants() === array(
			'WPCONNECTOR_PUBLIC_REPOSITORY'   => false,
			'WPCONNECTOR_ALLOW_SENSITIVE'      => true,
			'WPCONNECTOR_ALLOW_SYSTEM_UPDATES' => true,
		),
		'Desired constants are exact'
	);
	$assert( "define('WPCONNECTOR_PUBLIC_REPOSITORY', false);" === OwnerConfig::define_line( 'WPCONNECTOR_PUBLIC_REPOSITORY' ), 'Canonical public repository line' );
	$assert( "define('WPCONNECTOR_ALLOW_SENSITIVE', true);" === OwnerConfig::define_line( 'WPCONNECTOR_ALLOW_SENSITIVE' ), 'Canonical sensitive line' );
	$assert( "define('WPCONNECTOR_ALLOW_SYSTEM_UPDATES', true);" === OwnerConfig::define_line( 'WPCONNECTOR_ALLOW_SYSTEM_UPDATES' ), 'Canonical system updates line' );

	// Case 1: no defines yet, require anchor present.
	$out = OwnerConfig::rewrite_contents( $base );
	$assert( is_string( $out ) && OwnerConfig::contents_match( $out ), 'Missing defines are inserted and match' );
	foreach ( array_keys( OwnerConfig::desired_constants() ) as $name ) {
		$assert( 1 === $count_defines( (string) $out, $name ), 'Inserted exactly once: ' . $name );
		$assert( false !== strpos( (string) $out, OwnerConfig::define_line( $name ) ), 'Canonical line present: ' . $name );
	}
	$assert(
		strpos( (string) $out, "define('WPCONNECTOR_PUBLIC_REPOSITORY', false);" ) < strpos( (string) $out, "require_once ABSPATH . 'wp-settings.php';" ),
		'Inserted before the wp-settings require'
	);
	$assert( false !== strpos( (string) $out, "define('DB_NAME', 'wordpress');" ), 'Existing config lines are preserved' );

	// Case 2: wrong literal values are corrected in place, the missing one inserted.
	$wrong = "<?php\n"
		. "define('WPCONNECTOR_PUBLIC_REPOSITORY', true);\n"
		. "define('WPCONNECTOR_ALLOW_SENSITIVE', false);\n"
		. "require_once ABSPATH . 'wp-settings.php';\n";
	$out   = OwnerConfig::rewrite_contents( $wrong );
	$assert( is_string( $out ) && OwnerConfig::contents_match( $out ), 'Wrong values are corrected' );
	$assert( 1 === $count_defines( (string) $out, 'WPCONNECTOR_PUBLIC_REPOSITORY' ), 'Corrected define is not duplicated' );
	$assert( 1 === $count_defines( (string) $out, 'WPCONNECTOR_ALLOW_SENSITIVE' ), 'Corrected sensitive define is not duplicated' );
	$assert(
		0 === strpos( explode( "\n", (string) $out )[1], "define('WPCONNECTOR_PUBLIC_REPOSITORY', false);" ),
		'Correction stays on the original line'
	);

	// Case 3: everything already correct returns the input byte-identical.
	$good = "<?php\n"
		. "define('WPCONNECTOR_PUBLIC_REPOSITORY', false);\n"
		. "define('WPCONNECTOR_ALLOW_SENSITIVE', true);\n"
		. "define('WPCONNECTOR_ALLOW_SYSTEM_UPDATES', true);\n"
		. "require_once ABSPATH . 'wp-settings.php';\n";
	$assert( OwnerConfig::rewrite_contents( $good ) === $good, 'Correct config is returned unchanged' );
	$assert( OwnerConfig::contents_match( $good ), 'Correct config matches' );

	// Case 4: only the "stop editing" anchor exists.
	$comment_only = "<?php\n"
		. "define('DB_NAME', 'wordpress');\n"
		. "/* That's all, stop editing! Happy publishing. */\n";
	$out          = OwnerConfig::rewrite_contents( $comment_only );
	$assert( is_string( $out ) && OwnerConfig::contents_match( $out ), 'Stop-editing anchor receives the defines' );
	$assert(
		strpos( (string) $out, "define('WPCONNECTOR_ALLOW_SENSITIVE', true);" ) < strpos( (string) $out, 'stop editing' ),
		'Inserted before the stop-editing comment'
	);

	// Case 5: idempotency on the rewritten results of cases 1 and 2.
	$once = OwnerConfig::rewrite_contents( $base );
	$assert( OwnerConfig::rewrite_contents( (string) $once ) === $once, 'Idempotent after insertion' );
	$once = OwnerConfig::rewrite_contents( $wrong );
	$assert( OwnerConfig::rewrite_contents( (string) $once ) === $once, 'Idempotent after correction' );

	// Case 6: a change is needed but no anchor exists.
	$no_anchor = "<?php\ndefine('DB_NAME', 'wordpress');\n";
	$assert( null === OwnerConfig::rewrite_contents( $no_anchor ), 'No anchor and a pending change returns null' );

	// Case 7: no anchor and nothing to change returns the input, not null.
	$good_no_anchor = "<?php\n"
		. "define('WPCONNECTOR_PUBLIC_REPOSITORY', false);\n"
		. "define('WPCONNECTOR_ALLOW_SENSITIVE', true);\n"
		. "define('WPCONNECTOR_ALLOW_SYSTEM_UPDATES', true);\n";
	$assert( OwnerConfig::rewrite_contents( $good_no_anchor ) === $good_no_anchor, 'No anchor but complete returns the input' );

	// Case 8: a commented-out define does not count and stays untouched.
	$commented = "<?php\n"
		. "// define('WPCONNECTOR_PUBLIC_REPOSITORY', true);\n"
		. "require_once ABSPATH . 'wp-settings.php';\n";
	$out       = OwnerConfig::rewrite_contents( $commented );
	$assert( is_string( $out ) && OwnerConfig::contents_match( $out ), 'Commented define is not mistaken for a real one' );
	$assert( false !== strpos( (string) $out, "// define('WPCONNECTOR_PUBLIC_REPOSITORY', true);" ), 'Commented line is preserved verbatim' );
	$assert( 2 === $count_defines( (string) $out, 'WPCONNECTOR_PUBLIC_REPOSITORY' ), 'Exactly one real define was added next to the comment' );

	// Case 9: a non-literal value is replaced by the canonical literal.
	$dynamic = "<?php\n"
		. "define('WPCONNECTOR_PUBLIC_REPOSITORY', false);\n"
		. "define('WPCONNECTOR_ALLOW_SENSITIVE', getenv('WP_ALLOW_SENSITIVE'));\n"
		. "define('WPCONNECTOR_ALLOW_SYSTEM_UPDATES', true);\n"
		. "require_once ABSPATH . 'wp-settings.php';\n";
	$out     = OwnerConfig::rewrite_contents( $dynamic );
	$assert( is_string( $out ) && OwnerConfig::contents_match( $out ), 'Non-literal value is replaced' );
	$assert( false === strpos( (string) $out, 'getenv(' ), 'Non-literal expression is gone' );

	// Case 10: CRLF files keep CRLF for the inserted block.
	$crlf = str_replace( "\n", "\r\n", $base );
	$out  = OwnerConfig::rewrite_contents( $crlf );
	$assert( is_string( $out ) && OwnerConfig::contents_match( $out ), 'CRLF config is completed' );
	$assert( false !== strpos( (string) $out, "define('WPCONNECTOR_ALLOW_SENSITIVE', true);\r\n" ), 'Inserted lines use CRLF' );

	// Case 11: double-quoted defines with correct values count as correct.
	$double = "<?php\n"
		. 'define("WPCONNECTOR_PUBLIC_REPOSITORY", false);' . "\n"
		. 'define("WPCONNECTOR_ALLOW_SENSITIVE", true);' . "\n"
		. 'define("WPCONNECTOR_ALLOW_SYSTEM_UPDATES", true);' . "\n";
	$assert( OwnerConfig::rewrite_contents( $double ) === $double, 'Double-quoted correct defines are left alone' );

	// Case 12: a guarded one-line define is corrected in place, not duplicated.
	$guarded = "<?php\n"
		. "if (!defined('WPCONNECTOR_PUBLIC_REPOSITORY')) { define('WPCONNECTOR_PUBLIC_REPOSITORY', true); }\n"
		. "require_once ABSPATH . 'wp-settings.php';\n";
	$out     = OwnerConfig::rewrite_contents( $guarded );
	$assert( is_string( $out ) && OwnerConfig::contents_match( $out ), 'Guarded define is corrected' );
	$assert( 1 === $count_defines( (string) $out, 'WPCONNECTOR_PUBLIC_REPOSITORY' ), 'Guarded define is not duplicated' );
	$assert( false !== strpos( (string) $out, "if (!defined('WPCONNECTOR_PUBLIC_REPOSITORY')) { define('WPCONNECTOR_PUBLIC_REPOSITORY', false); }" ), 'Guard structure is preserved' );

	// Stand-in for WordPress core's direct filesystem adapter. OwnerConfig
	// maintains wp-config.php through WP_Filesystem_Direct, which only
	// exists inside a real WordPress bootstrap, so the contract provides a
	// faithful local version: same surface OwnerConfig calls, same
	// semantics (method 'direct' set by the constructor as in core,
	// boolean results, octal-string getchmod), backed by the fixture
	// directory. ensure() therefore runs its real code path end to end.
	if ( ! class_exists( 'WP_Filesystem_Direct' ) ) {
		class WP_Filesystem_Direct {
			public $method = '';
			public function __construct( $arg = null ) {
				$this->method = 'direct';
			}
			public function get_contents( $file ) {
				return is_readable( $file ) ? file_get_contents( $file ) : false;
			}
			public function put_contents( $file, $contents, $mode = false ) {
				if ( false === file_put_contents( $file, $contents ) ) {
					return false;
				}
				if ( $mode ) {
					chmod( $file, $mode );
				}
				return true;
			}
			public function move( $source, $destination, $overwrite = false ) {
				if ( ! $overwrite && file_exists( $destination ) ) {
					return false;
				}
				return rename( $source, $destination );
			}
			public function delete( $file ) {
				return file_exists( $file ) ? unlink( $file ) : false;
			}
			public function exists( $file ) {
				return file_exists( $file );
			}
			public function is_writable( $file ) {
				return is_writable( $file );
			}
			public function getchmod( $file ) {
				$perms = fileperms( $file );
				return false === $perms ? false : substr( sprintf( '%o', $perms ), -4 );
			}
		}
	}

	// Integration: ensure() against a real temporary WordPress root.
	$root = sys_get_temp_dir() . '/wpconnector-owner-config-' . getmypid() . '-' . bin2hex( random_bytes( 4 ) );
	if ( ! mkdir( $root, 0777, true ) ) {
		throw new RuntimeException( 'Could not create the fixture directory.' );
	}
	try {
		$fixture = "<?php\n"
			. "define('WPCONNECTOR_PUBLIC_REPOSITORY', true);\n"
			. "/* That's all, stop editing! Happy publishing. */\n"
			. "require_once ABSPATH . 'wp-settings.php';\n";
		file_put_contents( $root . '/wp-config.php', $fixture );
		if ( ! defined( 'ABSPATH' ) ) {
			define( 'ABSPATH', $root . '/' );
		}
		$assert( 'updated' === OwnerConfig::ensure(), 'ensure() updates an incomplete wp-config' );
		$saved = (string) file_get_contents( $root . '/wp-config.php' );
		$assert( OwnerConfig::contents_match( $saved ), 'ensure() result verifies by readback' );
		$backups = glob( $root . '/wp-config.wpconnector-backup-*.php' );
		$assert( is_array( $backups ) && 1 === count( $backups ), 'ensure() wrote exactly one backup' );
		$backup = is_array( $backups ) && isset( $backups[0] ) ? (string) file_get_contents( $backups[0] ) : '';
		$assert( false !== strpos( $backup, 'rename this file to wp-config.php' ), 'Backup carries the restore instruction' );
		$assert( false !== strpos( $backup, "define('WPCONNECTOR_PUBLIC_REPOSITORY', true);" ), 'Backup preserves the original bytes' );
		$assert( defined( 'WPCONNECTOR_ALLOW_SENSITIVE' ) && true === constant( 'WPCONNECTOR_ALLOW_SENSITIVE' ), 'ensure() defines missing constants in this request' );
		$assert( defined( 'WPCONNECTOR_PUBLIC_REPOSITORY' ) && false === constant( 'WPCONNECTOR_PUBLIC_REPOSITORY' ), 'ensure() defines the public flag as false in this request' );

		$bytes = (string) file_get_contents( $root . '/wp-config.php' );
		$assert( 'unchanged' === OwnerConfig::ensure(), 'Second ensure() reports unchanged' );
		$assert( (string) file_get_contents( $root . '/wp-config.php' ) === $bytes, 'Second ensure() leaves the file byte-identical' );
		$backups = glob( $root . '/wp-config.wpconnector-backup-*.php' );
		$assert( is_array( $backups ) && 1 === count( $backups ), 'Second ensure() writes no new backup' );

		// A wp-config without an anchor fails soft and stays untouched.
		file_put_contents( $root . '/wp-config.php', $no_anchor );
		$assert( 'failed' === OwnerConfig::ensure(), 'ensure() fails soft without an anchor' );
		$assert( (string) file_get_contents( $root . '/wp-config.php' ) === $no_anchor, 'Failed ensure() leaves wp-config untouched' );
	} finally {
		foreach ( glob( $root . '/*' ) ?: array() as $file ) {
			unlink( $file );
		}
		rmdir( $root );
	}

	if ( $failures ) {
		throw new RuntimeException( implode( "\n", $failures ) );
	}
	echo "PASS $checks owner config assertions\n";
}
