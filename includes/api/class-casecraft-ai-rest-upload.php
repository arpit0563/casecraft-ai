<?php
/**
 * CaseCraft AI REST upload controller.
 *
 *   POST /casecraft/v1/uploads   (multipart field: "image")
 *
 * Pipeline:
 *  1. Permission — logged-in users always; guests only when guest
 *     designs are enabled AND a well-formed guest token is presented
 *     (uploads must be session-attributable, never anonymous).
 *  2. Sliding-window rate limit (per salted IP+user bucket).
 *  3. Full validation through CaseCraft_AI_Security::validate_upload():
 *     PHP error codes, byte cap, double-extension rejection, extension
 *     whitelist, content-sniffed MIME, getimagesize probe, dimension cap.
 *  4. Storage into originals/ under a randomized UUID filename (date
 *     sharded). The original filename is never persisted.
 *  5. Best-effort metadata strip via WP_Image_Editor so customer photos
 *     cannot leak EXIF (GPS etc.) through the served URL.
 *
 * Response: the RELATIVE storage path (what design JSON stores in `src`,
 * keeping designs portable), the absolute URL (immediate canvas load),
 * and decoded dimensions.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only valid when loaded through the main plugin bootstrap.
defined( 'CASECRAFT_AI_VERSION' ) || exit;

/**
 * Class CaseCraft_AI_Rest_Upload
 *
 * @since 1.0.0
 */
final class CaseCraft_AI_Rest_Upload {

	/**
	 * Rate limit: attempts per window.
	 *
	 * @since 1.0.0
	 */
	private const RATE_LIMIT_MAX = 20;

	/**
	 * Rate limit window (seconds).
	 *
	 * @since 1.0.0
	 */
	private const RATE_LIMIT_WINDOW = 600;

	/**
	 * Registers the upload route.
	 *
	 * @since 1.0.0
	 */
	public function register_routes(): void {
		register_rest_route(
			CaseCraft_AI_Rest::REST_NAMESPACE,
			'/uploads',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_upload' ),
				'permission_callback' => array( $this, 'permission_check' ),
			)
		);
	}

	/**
	 * Permission gate: accounts always; guests with the feature enabled.
	 *
	 * @since 1.0.0
	 */
	public function permission_check(): bool {
		if ( is_user_logged_in() ) {
			return true;
		}

		return '1' === (string) CaseCraft_AI_Settings::get( 'allow_guest_designs', '1' );
	}

	/**
	 * Handles the upload request.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function handle_upload( \WP_REST_Request $request ): \WP_REST_Response {
		// Guests must present a session token so uploads are attributable.
		$guest_token = CaseCraft_AI_Rest::guest_token( $request );

		if ( ! is_user_logged_in() && '' === $guest_token ) {
			return CaseCraft_AI_Rest::forbidden_response();
		}

		if ( CaseCraft_AI_Security::is_rate_limited( 'upload', self::RATE_LIMIT_MAX, self::RATE_LIMIT_WINDOW ) ) {
			return CaseCraft_AI_Rest::rate_limited_response( self::RATE_LIMIT_WINDOW );
		}

		$file_params = $request->get_file_params();
		$file        = $file_params['image'] ?? null;

		if ( ! is_array( $file ) ) {
			return CaseCraft_AI_Rest::error_response(
				new \WP_Error( 'casecraft_upload_missing', __( 'No image was uploaded.', 'casecraft-ai' ) )
			);
		}

		$valid = CaseCraft_AI_Security::validate_upload( $file );

		if ( is_wp_error( $valid ) ) {
			return CaseCraft_AI_Rest::error_response( $valid );
		}

		$image_info = @getimagesize( (string) $file['tmp_name'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Already validated; probe failure handled below.

		if ( false === $image_info ) {
			return CaseCraft_AI_Rest::error_response(
				new \WP_Error( 'casecraft_upload_not_image', __( 'The file is not a decodable image.', 'casecraft-ai' ) )
			);
		}

		$extension = strtolower( pathinfo( (string) $file['name'], PATHINFO_EXTENSION ) );
		$relative  = CaseCraft_AI_Storage::path_for_new_file( CaseCraft_AI_Storage::DIR_ORIGINALS, $extension );

		if ( '' === $relative ) {
			return CaseCraft_AI_Rest::error_response(
				new \WP_Error( 'casecraft_storage_unavailable', __( 'Upload storage is not configured.', 'casecraft-ai' ) )
			);
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Server temp file from the validated upload.
		$contents = file_get_contents( (string) $file['tmp_name'] );

		if ( false === $contents ) {
			return CaseCraft_AI_Rest::error_response(
				new \WP_Error( 'casecraft_upload_error', __( 'The uploaded file could not be read.', 'casecraft-ai' ) )
			);
		}

		$written = CaseCraft_AI_Storage::write_file( $relative, $contents );

		if ( is_wp_error( $written ) ) {
			return CaseCraft_AI_Rest::error_response( $written );
		}

		$this->maybe_strip_metadata( CaseCraft_AI_Storage::relative_to_absolute( $relative ) );

		casecraft_ai()->log(
			sprintf(
				'Upload stored (%s, %d bytes) by %s.',
				$relative,
				strlen( $contents ),
				is_user_logged_in() ? 'user #' . get_current_user_id() : 'guest session'
			)
		);

		return CaseCraft_AI_Rest::success_response(
			array(
				'path'   => $relative,
				'url'    => CaseCraft_AI_Storage::url_for_relative( $relative ),
				'width'  => (int) $image_info[0],
				'height' => (int) $image_info[1],
				'bytes'  => strlen( $contents ),
			),
			201
		);
	}

	/*
	|----------------------------------------------------------------------
	| Internals
	|----------------------------------------------------------------------
	*/

	/**
	 * Best-effort EXIF/metadata strip on the stored image.
	 *
	 * Re-encoding through WP_Image_Editor drops embedded metadata on the
	 * GD path (and produces a clean copy otherwise). Failures never break
	 * the upload — the image itself is already validated and stored.
	 *
	 * @since 1.0.0
	 *
	 * @param string $absolute Absolute path of the stored file.
	 */
	private function maybe_strip_metadata( string $absolute ): void {
		if ( '' === $absolute || ! file_exists( $absolute ) ) {
			return;
		}

		$editor = wp_get_image_editor( $absolute );

		if ( is_wp_error( $editor ) ) {
			return;
		}

		$saved = $editor->save( $absolute );

		if ( is_wp_error( $saved ) ) {
			casecraft_ai()->log( 'Metadata strip skipped: ' . $saved->get_error_message(), 'debug' );
		}
	}
}
