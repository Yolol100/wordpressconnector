<?php
/**
 * The Connect button maintains the owner management constants in wp-config.php.
 *
 * @package WordPressConnector
 */

declare( strict_types=1 );

namespace Webactueel\WordPressConnector\Security;

/**
 * One explicit owner click on the native Connect button is the complete
 * configuration step for central management. The three policy constants
 * below are written to wp-config.php by the plugin itself, so no site
 * ever needs a manual wp-config edit before the full management profile
 * can be approved.
 *
 * This only serves the local administrator in wp-admin. The public
 * GitHub transport never derives its context from these constants: its
 * per-request public-repository context keeps coming from the verified
 * token claims, exactly as before.
 */
final class OwnerConfig {
	/**
	 * Exact owner management constants, in write order.
	 * WPCONNECTOR_ALLOW_WRITES and WPCONNECTOR_ALLOW_PRIVILEGED need no
	 * define: Policy already auto-enables them. Sensitive actions and
	 * system updates additionally require an explicit define (see
	 * OutboundManagementAuthorization::explicit_flag), and the public
	 * repository flag must be off or every management action is refused.
	 *
	 * @var array<string, bool>
	 */
	private const DESIRED = array(
		'WPCONNECTOR_PUBLIC_REPOSITORY'    => false,
		'WPCONNECTOR_ALLOW_SENSITIVE'      => true,
		'WPCONNECTOR_ALLOW_SYSTEM_UPDATES' => true,
	);

	/**
	 * The exact constants the Connect button maintains, in write order.
	 *
	 * @return array<string, bool> Constant name mapped to its value.
	 */
	public static function desired_constants(): array {
		return self::DESIRED;
	}

	/**
	 * The canonical define statement for one maintained constant.
	 *
	 * @param string $name Constant name.
	 * @return string Canonical define line, or an empty string.
	 */
	public static function define_line( string $name ): string {
		if ( ! isset( self::DESIRED[ $name ] ) ) {
			return '';
		}
		return "define('" . $name . "', " . ( self::DESIRED[ $name ] ? 'true' : 'false' ) . ');';
	}

	/**
	 * Locate one constant's define statement inside a single config line.
	 * Commented-out lines never count as a define.
	 *
	 * @param string $line One line of wp-config.php, without its line ending.
	 * @param string $name Constant name.
	 * @return array|null Value span and literal value, or null when the line
	 *                    holds no define for this constant. The literal value
	 *                    is null when the define uses a non-literal expression.
	 */
	private static function inspect_line( string $line, string $name ): ?array {
		$trimmed = ltrim( $line );
		if ( '' === $trimmed || '/' === $trimmed[0] || '#' === $trimmed[0] || '*' === $trimmed[0] ) {
			return null;
		}
		$pattern = '/\bdefine\s*\(\s*([\'"])' . preg_quote( $name, '/' ) . '\1\s*,\s*/';
		if ( 1 !== preg_match( $pattern, $line, $match, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}
		$start = $match[0][1] + strlen( $match[0][0] );
		$depth = 1;
		$end   = null;
		$limit = strlen( $line );
		for ( $i = $start; $i < $limit; $i++ ) {
			if ( '(' === $line[ $i ] ) {
				++$depth;
			} elseif ( ')' === $line[ $i ] ) {
				--$depth;
				if ( 0 === $depth ) {
					$end = $i;
					break;
				}
			}
		}
		if ( null === $end ) {
			return null;
		}
		$rest = ltrim( substr( $line, $end + 1 ) );
		if ( '' === $rest || ';' !== $rest[0] ) {
			return null;
		}
		$raw   = strtolower( trim( substr( $line, $start, $end - $start ) ) );
		$value = null;
		if ( 'true' === $raw || '1' === $raw ) {
			$value = true;
		} elseif ( 'false' === $raw || '0' === $raw ) {
			$value = false;
		}
		return array(
			'start' => $start,
			'end'   => $end,
			'value' => $value,
		);
	}

	/**
	 * Whether the first define of every maintained constant already carries
	 * its exact value. The first define is the one PHP applies.
	 *
	 * @param string $contents wp-config.php contents.
	 * @return bool Whether the maintained constants are all in place.
	 */
	public static function contents_match( string $contents ): bool {
		$lines = preg_split( '/\r\n|\n|\r/', $contents );
		if ( false === $lines ) {
			return false;
		}
		foreach ( self::DESIRED as $name => $want ) {
			$found = false;
			foreach ( $lines as $line ) {
				$info = self::inspect_line( $line, $name );
				if ( null !== $info ) {
					$found = $want === $info['value'];
					break;
				}
			}
			if ( ! $found ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Rewrite wp-config.php contents so every maintained constant stands
	 * with its exact value. Existing defines are corrected in place and
	 * never duplicated; missing defines are inserted as one block before
	 * the wp-settings.php require, or before the "stop editing" comment
	 * when no require line exists.
	 *
	 * @param string $contents Current wp-config.php contents.
	 * @return string|null The rewritten contents, the untouched input when
	 *                     nothing had to change, or null when a change is
	 *                     needed but no insertion anchor exists.
	 */
	public static function rewrite_contents( string $contents ): ?string {
		$parts = preg_split( '/(\r\n|\n|\r)/', $contents, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( false === $parts ) {
			return null;
		}
		$changed = false;
		$missing = array();
		foreach ( self::DESIRED as $name => $want ) {
			$seen = false;
			foreach ( $parts as $index => $part ) {
				if ( 1 === $index % 2 ) {
					continue;
				}
				$info = self::inspect_line( $part, $name );
				if ( null === $info ) {
					continue;
				}
				$seen = true;
				if ( $want !== $info['value'] ) {
					$parts[ $index ] = substr( $part, 0, $info['start'] )
						. ( $want ? 'true' : 'false' )
						. substr( $part, $info['end'] );
					$changed         = true;
				}
			}
			if ( ! $seen ) {
				$missing[] = $name;
			}
		}
		if ( $missing ) {
			$anchor = null;
			$eol    = "\n";
			foreach ( $parts as $index => $part ) {
				if ( 1 === $index % 2 ) {
					$eol = $part;
					continue;
				}
				if ( 1 === preg_match( '/^\s*require(?:_once)?\s*\(?\s*ABSPATH\s*\.\s*([\'"])wp-settings\.php\1/', $part ) ) {
					$anchor = $index;
					break;
				}
			}
			if ( null === $anchor ) {
				foreach ( $parts as $index => $part ) {
					if ( 0 === $index % 2 && false !== stripos( $part, 'stop editing' ) ) {
						$anchor = $index;
						break;
					}
				}
			}
			if ( null === $anchor ) {
				return null;
			}
			$block = array( '// WordPress Connector: owner management constants, set by the Connect button.' );
			foreach ( $missing as $name ) {
				$block[] = self::define_line( $name );
			}
			$insert = array();
			foreach ( $block as $line ) {
				$insert[] = $line;
				$insert[] = $eol;
			}
			array_splice( $parts, $anchor, 0, $insert );
			$changed = true;
		}
		return $changed ? implode( '', $parts ) : $contents;
	}

	/**
	 * Resolve wp-config.php the same way wp-load.php does: in ABSPATH, or
	 * one level above it when the parent holds no wp-settings.php.
	 *
	 * @return string|null Absolute path, or null outside a real WordPress root.
	 */
	private static function config_path(): ?string {
		if ( ! defined( 'ABSPATH' ) ) {
			return null;
		}
		$direct = ABSPATH . 'wp-config.php';
		if ( is_file( $direct ) ) {
			return $direct;
		}
		$parent = dirname( rtrim( ABSPATH, '/\\' ) );
		if ( is_file( $parent . '/wp-config.php' ) && ! is_file( $parent . '/wp-settings.php' ) ) {
			return $parent . '/wp-config.php';
		}
		return null;
	}

	/**
	 * Backup contents: the original file with one restore instruction as a
	 * PHP comment directly after its first line.
	 *
	 * @param string $original Current wp-config.php contents.
	 * @return string Backup file contents.
	 */
	private static function backup_contents( string $original ): string {
		$position = strpos( $original, "\n" );
		if ( false === $position ) {
			return $original;
		}
		$eol     = $position > 0 && "\r" === $original[ $position - 1 ] ? "\r\n" : "\n";
		$comment = '// WordPress Connector backup of wp-config.php (' . gmdate( 'Y-m-d H:i:s' ) . ' UTC).'
			. ' Restore: remove this comment line and rename this file to wp-config.php.';
		return substr( $original, 0, $position + 1 ) . $comment . $eol . substr( $original, $position + 1 );
	}

	/**
	 * Replace a file atomically through a temporary file in the same
	 * directory, preserving the original permissions.
	 *
	 * @param string $path Target file.
	 * @param string $contents New contents.
	 * @return bool Whether the target now holds exactly the new contents.
	 */
	private static function write_atomic( string $path, string $contents ): bool {
		$temporary = @tempnam( dirname( $path ), 'wpconnector-config-' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- The false result is checked on the next line; a PHP warning would only duplicate that handled failure.
		if ( false === $temporary ) {
			return false;
		}
		$permissions = @fileperms( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- The false result is checked below; permissions are best-effort and the write itself is verified by readback.
		if ( false !== $permissions ) {
			@chmod( $temporary, $permissions & 0777 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Local temp file next to wp-config.php; WP_Filesystem is not reliably available for config writes and the atomic rename result is checked.
		}
		if ( @file_put_contents( $temporary, $contents ) !== strlen( $contents ) || ! @rename( $temporary, $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.rename_rename -- Atomic same-directory replace of wp-config.php must stay outside WP_Filesystem; byte count and rename result are checked and any failure restores the original.
			@unlink( $temporary ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Best-effort cleanup of this plugin's own temp file after a failed atomic write; no other path is ever deleted here.
			return false;
		}
		return true;
	}

	/**
	 * Define every maintained constant that bootstrap did not define, so
	 * policy reads later in this same request already see the new values.
	 * A constant bootstrap defined with the opposite value cannot change
	 * in-request; the caller handles that case with one return visit.
	 */
	private static function apply_runtime_constants(): void {
		foreach ( self::DESIRED as $name => $value ) {
			if ( ! defined( $name ) ) {
				define( $name, $value );
			}
		}
	}

	/**
	 * Make wp-config.php carry the exact owner management constants.
	 * A timestamped backup of the previous file is written first, the new
	 * file is verified by reading it back, and any failure restores the
	 * original bytes before reporting failure.
	 *
	 * @return string 'unchanged' when the file already matched (or no real
	 *                WordPress root exists in this context), 'updated' when
	 *                the file changed, 'failed' when it could not be made
	 *                to match safely.
	 */
	public static function ensure(): string {
		$path = self::config_path();
		if ( null === $path ) {
			return 'unchanged';
		}
		$original = is_readable( $path ) ? @file_get_contents( $path ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Resolved local wp-config.php path, never a URL; wp_remote_get() cannot read local files and the result is type-checked before use.
		if ( ! is_string( $original ) ) {
			self::apply_runtime_constants();
			return 'failed';
		}
		$updated = self::rewrite_contents( $original );
		if ( null === $updated ) {
			self::apply_runtime_constants();
			return 'failed';
		}
		if ( $updated === $original ) {
			self::apply_runtime_constants();
			return 'unchanged';
		}
		$directory = dirname( $path );
		if ( ! is_writable( $directory ) || ! is_writable( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Local config-path preflight only; the write below is attempted atomically and proven by readback, so a stale preflight cannot corrupt the file.
			self::apply_runtime_constants();
			return 'failed';
		}
		$backup = $directory . '/wp-config.wpconnector-backup-' . gmdate( 'YmdHis' ) . '.php';
		if ( false === @file_put_contents( $backup, self::backup_contents( $original ) ) || // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Timestamped backup in the same local directory before wp-config.php changes; the false result aborts the update and WP_Filesystem is not assumed for config files.
			! self::write_atomic( $path, $updated ) ) {
			self::apply_runtime_constants();
			return 'failed';
		}
		$readback = @file_get_contents( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Readback of the just-written local wp-config.php so the new contents are verified byte for byte; not a URL.
		if ( ! is_string( $readback ) || ! self::contents_match( $readback ) ) {
			self::write_atomic( $path, $original );
			self::apply_runtime_constants();
			return 'failed';
		}
		self::apply_runtime_constants();
		return 'updated';
	}
}
