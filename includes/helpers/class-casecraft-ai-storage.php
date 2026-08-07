<?php
/**
 * CaseCraft AI storage management.
 *
 * Owns the plugin's file tree inside the WordPress uploads directory:
 *
 *   wp-content/uploads/casecraft-ai/
 *   ├── originals/   Customer-uploaded source images (hardened static serving).
 *   ├── previews/    Small preview PNGs for cart/checkout/orders/admin.
 *   ├── print/       300 DPI print-ready PNGs (static-serving hardened).
 *   ├── .htaccess    Execution-blocked, directory-listing disabled.
 *   └── index.php    Guard.
 *
 * Conventions:
 *  - Database rows store RELATIVE paths (e.g. "previews/2026/08/xx.png")
 *    so site moves, domain changes and uploads filters never break data.
 *  - Every relative path passes is_safe_relative_path() before touching
 *    the filesystem — traversal is impossible by construction.
 *  - Directories are created lazily and self-healed on every write; the
 *    Activator also pre-creates them so filesystem issues surface early.
 *  - All subtrees serve static images only (code execution blocked, no
 *    directory listing). Customer originals are additionally protected
 *    by unguessable UUID filenames — the designer canvas must be able to
 *    load them directly.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only valid when loaded through the main plugin bootstrap.
defined( 'CASECRAFT_AI_VERSION' ) || exit;

/**
 * Class CaseCraft_AI_Storage
 *
 * Static-only utility. Never instantiated.
 *
 * @since 1.0.0
 */
final class CaseCraft_AI_Storage {

	/**
	 * Root folder name inside the uploads directory.
	 *
	 * @since 1.0.0
	 */
	public const ROOT = 'casecraft-ai';

	/**
	 * Subdirectory keys.
	 *
	 * @since 1.0.0
	 */
	public const DIR_ORIGINALS = 'originals';
	public const DIR_PREVIEWS  = 'previews';
	public const DIR_PRINT     = 'print';

	/**
	 * Per-request memo of ensure_directories().
	 *
	 * @since 1.0.0
	 */
	private static ?bool $ensured = null;

	/**
	 * Private constructor — static utility class.
	 *
	 * @since 1.0.0
	 */
	private function __construct() {
		// Intentionally empty.
	}

	/*
	|----------------------------------------------------------------------
	| Path resolution
	|----------------------------------------------------------------------
	*/

	/**
	 * WordPress uploads base directory (respects upload_dir filters).
	 *
	 * @since 1.0.0
	 */
	public static function base_dir(): string {
		$uploads = wp_upload_dir( null, false );

		return trailingslashit( (string) $uploads['basedir'] );
	}

	/**
	 * WordPress uploads base URL.
	 *
	 * @since 1.0.0
	 */
	public static function base_url(): string {
		$uploads = wp_upload_dir( null, false );

		return trailingslashit( (string) $uploads['baseurl'] );
	}

	/**
	 * Absolute path to the plugin storage root (trailing slash).
	 *
	 * @since 1.0.0
	 */
	public static function root_dir(): string {
		return self::base_dir() . self::ROOT . '/';
	}

	/**
	 * URL of the plugin storage root (trailing slash).
	 *
	 * @since 1.0.0
	 */
	public static function root_url(): string {
		return self::base_url() . self::ROOT . '/';
	}

	/**
	 * Absolute path of a managed subdirectory, ensuring it exists.
	 *
	 * @since 1.0.0
	 *
	 * @param string $sub One of the DIR_* constants.
	 * @return string Trailing-slashed path, or empty string for unknown keys.
	 */
	public static function dir( string $sub ): string {
		if ( ! in_array( $sub, self::subdirectories(), true ) ) {
			return '';
		}

		self::ensure_directories();

		return self::root_dir() . $sub . '/';
	}

	/**
	 * All managed subdirectory keys.
	 *
	 * @since 1.0.0
	 *
	 * @return string[]
	 */
	public static function subdirectories(): array {
		return array( self::DIR_ORIGINALS, self::DIR_PREVIEWS, self::DIR_PRINT );
	}

	/**
	 * Converts an absolute path inside the storage tree to its stored form.
	 *
	 * @since 1.0.0
	 *
	 * @param string $absolute Absolute filesystem path.
	 * @return string Relative path, or empty string when outside the tree.
	 */
	public static function absolute_to_relative( string $absolute ): string {
		$absolute = wp_normalize_path( $absolute );
		$root     = wp_normalize_path( untrailingslashit( self::root_dir() ) );

		if ( 0 !== strpos( $absolute, $root . '/' ) ) {
			return '';
		}

		return substr( $absolute, strlen( $root ) + 1 );
	}

	/**
	 * Converts a stored relative path to an absolute filesystem path.
	 *
	 * @since 1.0.0
	 *
	 * @param string $relative Stored relative path.
	 * @return string Absolute path, or empty string when unsafe.
	 */
	public static function relative_to_absolute( string $relative ): string {
		if ( ! self::is_safe_relative_path( $relative ) ) {
			return '';
		}

		return self::root_dir() . ltrim( wp_normalize_path( $relative ), '/' );
	}

	/**
	 * Public URL for a stored relative path.
	 *
	 * Only meaningful for web-accessible subdirectories (previews, print).
	 *
	 * @since 1.0.0
	 *
	 * @param string $relative Stored relative path.
	 * @return string URL, or empty string when unsafe.
	 */
	public static function url_for_relative( string $relative ): string {
		if ( ! self::is_safe_relative_path( $relative ) ) {
			return '';
		}

		return self::root_url() . ltrim( wp_normalize_path( $relative ), '/' );
	}

	/**
	 * Validates a relative path against traversal and hostile characters.
	 *
	 * Rules: no leading slash or drive, no "..", no backslashes, no null
	 * bytes, charset limited to [A-Za-z0-9._/-], and the normalized form
	 * must equal the input (no double dots or redundant segments).
	 *
	 * @since 1.0.0
	 *
	 * @param string $relative Candidate path.
	 */
	public static function is_safe_relative_path( string $relative ): bool {
		if ( '' === $relative || strlen( $relative ) > 255 ) {
			return false;
		}

		if ( false !== strpos( $relative, "\0" ) || false !== strpos( $relative, '\\' ) ) {
			return false;
		}

		if ( '/' === $relative[0] || preg_match( '#^[A-Za-z]:#', $relative ) ) {
			return false;
		}

		if ( 1 !== preg_match( '#^[A-Za-z0-9._/-]+$#', $relative ) ) {
			return false;
		}

		if ( false !== strpos( $relative, '..' ) ) {
			return false;
		}

		return wp_normalize_path( $relative ) === $relative;
	}

	/*
	|----------------------------------------------------------------------
	| Directory creation & hardening
	|----------------------------------------------------------------------
	*/

	/**
	 * Creates the full storage tree and writes hardening files.
	 *
	 * Idempotent and memoized per request. Called by the Activator and
	 * lazily before every write.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True when the tree is ready.
	 */
	public static function ensure_directories(): bool {
		if ( null !== self::$ensured ) {
			return self::$ensured;
		}

		$root = untrailingslashit( self::root_dir() );
		$dirs = array_merge( array( $root ), array_map( static fn ( string $sub ): string => $root . '/' . $sub, self::subdirectories() ) );

		foreach ( $dirs as $dir ) {
			if ( ! wp_mkdir_p( $dir ) ) {
				casecraft_ai()->log( sprintf( 'Storage directory could not be created: %s', $dir ), 'error' );

				self::$ensured = false;

				return false;
			}
		}

		self::write_hardening_files( $root );

		self::$ensured = true;

		return true;
	}

	/**
	 * Writes .htaccess and index.php hardening files into the tree.
	 *
	 * Existing files are never overwritten, so custom server rules added
	 * by operators survive.
	 *
	 * @since 1.0.0
	 *
	 * @param string $root Absolute storage root (no trailing slash).
	 */
	private static function write_hardening_files( string $root ): void {
		$guard = "<?php\n// Silence is golden.\n";

		$files = array(
			// Root: allow static serving, block execution + sensitive types.
			$root . '/.htaccess'                       => self::htaccess_static_only(),
			$root . '/index.php'                       => $guard,

			// Originals: hardened static serving (the designer canvas loads
			// them directly); UUID filenames keep them unguessable.
			$root . '/' . self::DIR_ORIGINALS . '/.htaccess' => self::htaccess_static_only(),
			$root . '/' . self::DIR_ORIGINALS . '/index.php' => $guard,

			// Public-but-hardened subtrees.
			$root . '/' . self::DIR_PREVIEWS . '/.htaccess'  => self::htaccess_static_only(),
			$root . '/' . self::DIR_PREVIEWS . '/index.php'  => $guard,
			$root . '/' . self::DIR_PRINT . '/.htaccess'     => self::htaccess_static_only(),
			$root . '/' . self::DIR_PRINT . '/index.php'     => $guard,
		);

		foreach ( $files as $path => $contents ) {
			if ( file_exists( $path ) ) {
				continue;
			}

			if ( false === @file_put_contents( $path, $contents ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Hardening files; failure logged below.
				casecraft_ai()->log( sprintf( 'Hardening file could not be written: %s', $path ), 'warning' );
			}
		}
	}

	/**
	 * .htaccess allowing static images while blocking code execution.
	 *
	 * Written for Apache; on NGINX/LiteSpeed deployments the same intent
	 * must be mirrored in server config (documented in readme.txt).
	 *
	 * @since 1.0.0
	 */
	private static function htaccess_static_only(): string {
		return implode(
			"\n",
			array(
				'# CaseCraft AI — static images only.',
				'Options -Indexes',
				'<FilesMatch "\.(?i:php|phtml|php3|php4|php5|php7|phar|pl|py|cgi|sh|htaccess|json|log|sql)$">',
				'    <IfModule mod_authz_core.c>',
				'        Require all denied',
				'    </IfModule>',
				'    <IfModule !mod_authz_core.c>',
				'        Order deny,allow',
				'        Deny from all',
				'    </IfModule>',
				'</FilesMatch>',
				'',
			)
		);
	}

	/*
	|----------------------------------------------------------------------
	| File operations
	|----------------------------------------------------------------------
	*/

	/**
	 * Generates a safe relative path for a new file, sharded by date.
	 *
	 * Example: previews/2026/08/ccai-8f14e45f-….png. Date sharding keeps
	 * directories small on high-volume stores.
	 *
	 * @since 1.0.0
	 *
	 * @param string $sub       One of the DIR_* constants.
	 * @param string $extension Validated extension without dot.
	 * @return string Relative path, or empty string for unknown subdirs.
	 */
	public static function path_for_new_file( string $sub, string $extension ): string {
		if ( ! in_array( $sub, self::subdirectories(), true ) ) {
			return '';
		}

		return sprintf(
			'%s/%s/%s',
			$sub,
			gmdate( 'Y/m' ),
			CaseCraft_AI_Security::generate_upload_filename( $extension )
		);
	}

	/**
	 * Writes binary/string content to a stored relative path.
	 *
	 * Creates intermediate directories, writes atomically with an
	 * exclusive lock, and normalizes permissions.
	 *
	 * @since 1.0.0
	 *
	 * @param string $relative Stored relative path.
	 * @param string $contents Raw bytes.
	 * @return true|\WP_Error
	 */
	public static function write_file( string $relative, string $contents ) {
		if ( ! self::is_safe_relative_path( $relative ) ) {
			return new WP_Error( 'casecraft_storage_unsafe_path', __( 'Refusing to write to an unsafe path.', 'casecraft-ai' ) );
		}

		if ( ! self::ensure_directories() ) {
			return new WP_Error( 'casecraft_storage_unavailable', __( 'The upload storage is not writable.', 'casecraft-ai' ) );
		}

		$absolute = self::relative_to_absolute( $relative );

		if ( ! wp_mkdir_p( dirname( $absolute ) ) ) {
			return new WP_Error( 'casecraft_storage_unavailable', __( 'The upload storage is not writable.', 'casecraft-ai' ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Server-generated artifacts, not user uploads.
		if ( false === @file_put_contents( $absolute, $contents, LOCK_EX ) ) {
			casecraft_ai()->log( sprintf( 'Storage write failed: %s', $relative ), 'error' );

			return new WP_Error( 'casecraft_storage_write_failed', __( 'The file could not be written to storage.', 'casecraft-ai' ) );
		}

		@chmod( $absolute, 0644 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Best-effort permission normalization.

		return true;
	}

	/**
	 * Whether a stored file exists.
	 *
	 * @since 1.0.0
	 *
	 * @param string $relative Stored relative path.
	 */
	public static function exists( string $relative ): bool {
		if ( ! self::is_safe_relative_path( $relative ) ) {
			return false;
		}

		return is_file( self::relative_to_absolute( $relative ) );
	}

	/**
	 * Reads a stored file's contents.
	 *
	 * @since 1.0.0
	 *
	 * @param string $relative Stored relative path.
	 * @return string|null Contents, or null when unavailable.
	 */
	public static function read_file( string $relative ): ?string {
		if ( ! self::exists( $relative ) ) {
			return null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local path only, validated above.
		$contents = file_get_contents( self::relative_to_absolute( $relative ) );

		return false === $contents ? null : $contents;
	}

	/**
	 * Deletes a stored file.
	 *
	 * @since 1.0.0
	 *
	 * @param string $relative Stored relative path.
	 * @return bool True when deleted or already absent.
	 */
	public static function delete_file( string $relative ): bool {
		if ( ! self::is_safe_relative_path( $relative ) ) {
			return false;
		}

		$absolute = self::relative_to_absolute( $relative );

		if ( ! is_file( $absolute ) ) {
			return true;
		}

		return @unlink( $absolute ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Validated path inside the storage tree.
	}
}
