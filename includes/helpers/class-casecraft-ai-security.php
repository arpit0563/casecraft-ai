<?php
/**
 * CaseCraft AI security utilities.
 *
 * Shared, battle-tested primitives consumed by REST controllers, AJAX
 * handlers, admin modules and the upload pipeline:
 *
 *  - Capability resolution (filterable admin capability).
 *  - Nonce creation/verification (form fields, query args, JSON headers).
 *  - Sliding-window rate limiting keyed on salted hashes of IP + user,
 *    for public endpoints (design saves, uploads, exports).
 *  - Strict upload validation: PHP error codes, size caps from plugin
 *    settings, extension + real-MIME verification via core's
 *    wp_check_filetype_and_ext(), getimagesize() probe, dimension caps.
 *  - Unpredictable identifier generation (design keys, guest tokens) and
 *    constant-time comparison.
 *
 * Everything is static; nothing here touches hooks.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only valid when loaded through the main plugin bootstrap.
defined( 'CASECRAFT_AI_VERSION' ) || exit;

/**
 * Class CaseCraft_AI_Security
 *
 * @since 1.0.0
 */
final class CaseCraft_AI_Security {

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
	| Capabilities
	|----------------------------------------------------------------------
	*/

	/**
	 * The capability required for all CaseCraft AI admin operations.
	 *
	 * @since 1.0.0
	 */
	public static function admin_capability(): string {
		/**
		 * Filters the admin capability used across the plugin.
		 *
		 * @since 1.0.0
		 *
		 * @param string $capability Capability name.
		 */
		return (string) apply_filters( 'casecraft_ai_admin_capability', CaseCraft_AI_Activator::CAPABILITY );
	}

	/**
	 * Whether the current user may manage the plugin.
	 *
	 * @since 1.0.0
	 */
	public static function user_can_manage(): bool {
		return current_user_can( self::admin_capability() );
	}

	/*
	|----------------------------------------------------------------------
	| Nonces
	|----------------------------------------------------------------------
	*/

	/**
	 * Creates a nonce for an action.
	 *
	 * @since 1.0.0
	 *
	 * @param string $action Action context.
	 */
	public static function create_nonce( string $action ): string {
		return (string) wp_create_nonce( $action );
	}

	/**
	 * Verifies a nonce from the current request.
	 *
	 * Lookup order: $_REQUEST[$field], then the `X-CaseCraft-Nonce`
	 * request header (used by the designer's fetch calls).
	 *
	 * @since 1.0.0
	 *
	 * @param string $action Action context the nonce was created for.
	 * @param string $field  Request field name.
	 */
	public static function verify_nonce( string $action, string $field = 'nonce' ): bool {
		$nonce = '';

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Nonce is exactly what this method verifies.
		if ( isset( $_REQUEST[ $field ] ) ) {
			$nonce = sanitize_text_field( wp_unslash( $_REQUEST[ $field ] ) );
		} elseif ( isset( $_SERVER['HTTP_X_CASECRAFT_NONCE'] ) ) {
			$nonce = sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_CASECRAFT_NONCE'] ) );
		}
		// phpcs:enable

		return '' !== $nonce && false !== wp_verify_nonce( $nonce, $action );
	}

	/*
	|----------------------------------------------------------------------
	| Rate limiting
	|----------------------------------------------------------------------
	*/

	/**
	 * Sliding-window rate limiter for public endpoints.
	 *
	 * Buckets are keyed on a salted SHA-256 of bucket + client IP + user
	 * ID, so raw IPs are never persisted and counters cannot be guessed or
	 * forged across sites. Each accepted request extends the window
	 * (sliding); sustained abuse therefore stays blocked.
	 *
	 * @since 1.0.0
	 *
	 * @param string $bucket         Logical endpoint name, e.g. 'design_save'.
	 * @param int    $max_attempts   Requests allowed per window.
	 * @param int    $window_seconds Window length in seconds.
	 * @return bool True when the caller exceeded the limit and must be rejected.
	 */
	public static function is_rate_limited( string $bucket, int $max_attempts, int $window_seconds ): bool {
		if ( $max_attempts <= 0 || $window_seconds <= 0 ) {
			return false;
		}

		$key   = self::rate_limit_key( $bucket );
		$count = get_transient( $key );

		if ( false === $count ) {
			set_transient( $key, 1, $window_seconds );

			return false;
		}

		if ( ( (int) $count ) + 1 > $max_attempts ) {
			return true;
		}

		set_transient( $key, ( (int) $count ) + 1, $window_seconds );

		return false;
	}

	/**
	 * Clears a rate-limit bucket (e.g. after successful auth changes).
	 *
	 * @since 1.0.0
	 *
	 * @param string $bucket Logical endpoint name.
	 */
	public static function reset_rate_limit( string $bucket ): void {
		delete_transient( self::rate_limit_key( $bucket ) );
	}

	/**
	 * Builds the unpredictable transient key for a rate-limit bucket.
	 *
	 * @since 1.0.0
	 *
	 * @param string $bucket Logical endpoint name.
	 */
	private static function rate_limit_key( string $bucket ): string {
		$material = sprintf(
			'%s|%s|%d|%s',
			$bucket,
			self::client_ip(),
			get_current_user_id(),
			wp_salt( 'auth' )
		);

		return 'casecraft_ai_rl_' . substr( hash( 'sha256', $material ), 0, 40 );
	}

	/**
	 * Best-effort client IP.
	 *
	 * Only REMOTE_ADDR is trusted by default: proxy headers are trivially
	 * spoofed. Hosts behind load balancers can opt in via the filter by
	 * validating their own trusted-proxy chain first.
	 *
	 * @since 1.0.0
	 */
	public static function client_ip(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] )
			? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) )
			: '';

		/**
		 * Filters the resolved client IP used for rate limiting.
		 *
		 * @since 1.0.0
		 *
		 * @param string $ip Resolved IP (may be empty).
		 */
		return (string) apply_filters( 'casecraft_ai_client_ip', $ip );
	}

	/*
	|----------------------------------------------------------------------
	| Upload validation
	|----------------------------------------------------------------------
	*/

	/**
	 * MIME types accepted for customer uploads, from plugin settings.
	 *
	 * @since 1.0.0
	 *
	 * @return string[]
	 */
	public static function allowed_mime_types(): array {
		$configured = CaseCraft_AI_Settings::get( 'allowed_upload_types', array( 'image/jpeg' ) );

		$known = array_keys( self::mime_extension_map() );

		return array_values( array_intersect( (array) $configured, $known ) );
	}

	/**
	 * Full MIME => extensions map the plugin understands.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, string[]>
	 */
	public static function mime_extension_map(): array {
		return array(
			'image/jpeg' => array( 'jpg', 'jpeg' ),
			'image/png'  => array( 'png' ),
			'image/webp' => array( 'webp' ),
		);
	}

	/**
	 * Validates a raw $_FILES entry against every plugin rule.
	 *
	 * Checks, in order: PHP upload error code, presence, byte-size cap,
	 * extension whitelist, real MIME type via wp_check_filetype_and_ext()
	 * (which sniffs file content, not just the name), decode probe via
	 * getimagesize(), and the configured maximum pixel dimension.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $file One $_FILES entry.
	 * @return true|\WP_Error True when the upload passes all checks.
	 */
	public static function validate_upload( array $file ) {
		$error_code = $file['error'] ?? UPLOAD_ERR_NO_FILE;

		if ( is_array( $error_code ) ) {
			return new WP_Error( 'casecraft_upload_invalid', __( 'Multi-file fields are not supported here.', 'casecraft-ai' ) );
		}

		switch ( (int) $error_code ) {
			case UPLOAD_ERR_OK:
				break;
			case UPLOAD_ERR_INI_SIZE:
			case UPLOAD_ERR_FORM_SIZE:
				return new WP_Error( 'casecraft_upload_too_large', __( 'The file exceeds the maximum allowed size.', 'casecraft-ai' ) );
			case UPLOAD_ERR_PARTIAL:
				return new WP_Error( 'casecraft_upload_partial', __( 'The file was only partially uploaded. Please try again.', 'casecraft-ai' ) );
			case UPLOAD_ERR_NO_FILE:
				return new WP_Error( 'casecraft_upload_missing', __( 'No file was uploaded.', 'casecraft-ai' ) );
			default:
				return new WP_Error( 'casecraft_upload_error', __( 'The upload failed on the server.', 'casecraft-ai' ) );
		}

		$tmp_name = (string) ( $file['tmp_name'] ?? '' );
		$name     = (string) ( $file['name'] ?? '' );
		$size     = (int) ( $file['size'] ?? 0 );

		if ( '' === $tmp_name || '' === $name ) {
			return new WP_Error( 'casecraft_upload_invalid', __( 'The upload is malformed.', 'casecraft-ai' ) );
		}

		$max_bytes = (int) CaseCraft_AI_Settings::get( 'max_upload_mb', 10 ) * 1024 * 1024;

		if ( $size <= 0 || $size > $max_bytes ) {
			return new WP_Error( 'casecraft_upload_too_large', __( 'The file exceeds the maximum allowed size.', 'casecraft-ai' ) );
		}

		// Reject double extensions (photo.php.jpg style) before anything else.
		$segments = explode( '.', strtolower( $name ) );

		if ( count( $segments ) > 2 ) {
			return new WP_Error( 'casecraft_upload_suspicious', __( 'File names with multiple extensions are not allowed.', 'casecraft-ai' ) );
		}

		$extension = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );

		$allowed_extensions = array();

		foreach ( self::allowed_mime_types() as $mime ) {
			$allowed_extensions = array_merge( $allowed_extensions, self::mime_extension_map()[ $mime ] );
		}

		if ( ! in_array( $extension, $allowed_extensions, true ) ) {
			return new WP_Error( 'casecraft_upload_type', __( 'Only JPG, PNG and WebP images are allowed.', 'casecraft-ai' ) );
		}

		// Core's deep check: real MIME from file contents, honoring allowed list.
		$checked = wp_check_filetype_and_ext( $tmp_name, $name, self::core_allowed_mimes() );

		if ( empty( $checked['type'] ) || ! in_array( $checked['type'], self::allowed_mime_types(), true ) ) {
			return new WP_Error( 'casecraft_upload_type', __( 'The file content does not match an allowed image type.', 'casecraft-ai' ) );
		}

		$image_info = @getimagesize( $tmp_name );

		if ( false === $image_info || empty( $image_info[0] ) || empty( $image_info[1] ) ) {
			return new WP_Error( 'casecraft_upload_not_image', __( 'The file is not a decodable image.', 'casecraft-ai' ) );
		}

		$max_dimension = (int) CaseCraft_AI_Settings::get( 'max_image_dimension', 6000 );

		if ( (int) $image_info[0] > $max_dimension || (int) $image_info[1] > $max_dimension ) {
			return new WP_Error(
				'casecraft_upload_dimensions',
				sprintf(
					/* translators: %d: maximum pixel dimension. */
					__( 'Images must be smaller than %d pixels on both sides.', 'casecraft-ai' ),
					$max_dimension
				)
			);
		}

		return true;
	}

	/**
	 * Extension => MIME map for core's wp_check_filetype_and_ext().
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, string>
	 */
	private static function core_allowed_mimes(): array {
		$mimes = array();

		foreach ( self::mime_extension_map() as $mime => $extensions ) {
			foreach ( $extensions as $extension ) {
				$mimes[ $extension ] = $mime;
			}
		}

		return $mimes;
	}

	/**
	 * Generates a safe, unique file name for a stored upload.
	 *
	 * Original customer file names are never reused on disk: they can
	 * collide, carry hostile characters, or leak personal data in URLs.
	 *
	 * @since 1.0.0
	 *
	 * @param string $extension File extension without dot (already validated).
	 */
	public static function generate_upload_filename( string $extension ): string {
		return 'ccai-' . wp_generate_uuid4() . '.' . strtolower( $extension );
	}

	/*
	|----------------------------------------------------------------------
	| Identifiers & comparison
	|----------------------------------------------------------------------
	*/

	/**
	 * Generates a public, unguessable design key (UUID v4).
	 *
	 * @since 1.0.0
	 */
	public static function generate_design_key(): string {
		return wp_generate_uuid4();
	}

	/**
	 * Generates a cryptographically random guest session token.
	 *
	 * Stored hashed (SHA-256); the raw value lives only in the customer's
	 * browser/storage and in transit.
	 *
	 * @since 1.0.0
	 */
	public static function generate_guest_token(): string {
		return bin2hex( random_bytes( 32 ) );
	}

	/**
	 * Hashes a guest token for storage/comparison.
	 *
	 * @since 1.0.0
	 *
	 * @param string $token Raw token.
	 */
	public static function hash_token( string $token ): string {
		return hash( 'sha256', $token );
	}

	/**
	 * Constant-time string comparison.
	 *
	 * @since 1.0.0
	 *
	 * @param string $known Expected value.
	 * @param string $user  Submitted value.
	 */
	public static function strings_equal( string $known, string $user ): bool {
		return hash_equals( $known, $user );
	}
}
