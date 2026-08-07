<?php
/**
 * CaseCraft AI REST bootstrap.
 *
 * Registers the `casecraft/v1` namespace and wires the four controllers:
 *
 *   CaseCraft_AI_Rest_Catalog   GET  brands / models (public, cached)
 *   CaseCraft_AI_Rest_Upload    POST image upload (validated, rate-limited)
 *   CaseCraft_AI_Rest_Designs   design create/update/get (guest-aware)
 *   CaseCraft_AI_Rest_Export    POST print-ready export pipeline
 *
 * Shared contract helpers live here so every controller behaves
 * identically:
 *  - guest token extraction (header or body, strict 64-hex format);
 *  - uniform error responses mapping WP_Error codes to HTTP statuses;
 *  - rate-limit rejection responses.
 *
 * Controllers self-register their routes via register_routes() when the
 * class exists — partial installs degrade to fewer endpoints instead of
 * fatals.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only valid when loaded through the main plugin bootstrap.
defined( 'CASECRAFT_AI_VERSION' ) || exit;

/**
 * Class CaseCraft_AI_Rest
 *
 * @since 1.0.0
 */
final class CaseCraft_AI_Rest {

	/**
	 * REST namespace.
	 *
	 * @since 1.0.0
	 */
	public const REST_NAMESPACE = 'casecraft/v1';

	/**
	 * Header carrying the guest token.
	 *
	 * @since 1.0.0
	 */
	public const GUEST_TOKEN_HEADER = 'X_CASECRAFT_TOKEN';

	/**
	 * Body/query parameter carrying the guest token.
	 *
	 * @since 1.0.0
	 */
	public const GUEST_TOKEN_PARAM = 'guestToken';

	/**
	 * Live controllers.
	 *
	 * @since 1.0.0
	 * @var array<string, object>
	 */
	private array $controllers = array();

	/**
	 * Constructor: hooks route registration.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Instantiates and registers every controller.
	 *
	 * @since 1.0.0
	 */
	public function register_routes(): void {
		$map = array(
			'catalog' => 'CaseCraft_AI_Rest_Catalog',
			'upload'  => 'CaseCraft_AI_Rest_Upload',
			'designs' => 'CaseCraft_AI_Rest_Designs',
			'export'  => 'CaseCraft_AI_Rest_Export',
		);

		foreach ( $map as $key => $class ) {
			if ( ! class_exists( $class ) ) {
				casecraft_ai()->log( sprintf( 'REST controller "%s" skipped: class %s is missing.', $key, $class ), 'warning' );

				continue;
			}

			$controller = new $class();

			if ( method_exists( $controller, 'register_routes' ) ) {
				$controller->register_routes();
			}

			$this->controllers[ $key ] = $controller;
		}

		/**
		 * Fires after all CaseCraft AI REST routes are registered.
		 *
		 * @since 1.0.0
		 */
		do_action( 'casecraft_ai_rest_registered' );
	}

	/**
	 * Returns a registered controller, when present.
	 *
	 * @since 1.0.0
	 *
	 * @param string $key catalog|upload|designs|export.
	 */
	public function get_controller( string $key ): ?object {
		return $this->controllers[ $key ] ?? null;
	}

	/*
	|----------------------------------------------------------------------
	| Shared contract helpers (used by every controller)
	|----------------------------------------------------------------------
	*/

	/**
	 * Extracts the guest token from a request.
	 *
	 * Accepted transports: the X-CaseCraft-Token header or the
	 * `guestToken` parameter. Tokens must be exactly 64 lowercase hex
	 * characters (the client-side generator contract); anything else
	 * yields an empty string, which downstream treats as "no token".
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return string Raw token or empty string.
	 */
	public static function guest_token( \WP_REST_Request $request ): string {
		$token = (string) $request->get_header( 'X-CaseCraft-Token' );

		if ( '' === $token ) {
			$token = (string) $request->get_param( self::GUEST_TOKEN_PARAM );
		}

		$token = strtolower( trim( $token ) );

		if ( 1 === preg_match( '/^[a-f0-9]{64}$/', $token ) ) {
			return $token;
		}

		return '';
	}

	/**
	 * Maps a WP_Error to a uniform JSON error response.
	 *
	 * Response shape: { success: false, code, message }. Status is
	 * derived from the error code prefix/known codes; the message is the
	 * translated user-facing string carried by the WP_Error — internal
	 * details stay in the logs, never in responses.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_Error $error Error object.
	 * @return \WP_REST_Response
	 */
	public static function error_response( \WP_Error $error ): \WP_REST_Response {
		$code = (string) $error->get_error_code();

		$status_map = array(
			'permission'                => 403,
			'forbidden'                 => 403,
			'casecraft_rate_limited'    => 429,
			'casecraft_upload_too_large' => 413,
			'not_found'                 => 404,
			'casecraft_design_not_found' => 404,
			'duplicate_slug'            => 409,
		);

		$status = $status_map[ $code ] ?? 400;

		if ( 'not_found' !== $code && false !== strpos( $code, '_not_found' ) ) {
			$status = 404;
		}

		return new \WP_REST_Response(
			array(
				'success' => false,
				'code'    => $code,
				'message' => $error->get_error_message(),
			),
			$status
		);
	}

	/**
	 * Standard 429 response for rate-limited endpoints.
	 *
	 * @since 1.0.0
	 *
	 * @param int $retry_after Seconds until the window frees.
	 * @return \WP_REST_Response
	 */
	public static function rate_limited_response( int $retry_after = 60 ): \WP_REST_Response {
		$response = new \WP_REST_Response(
			array(
				'success' => false,
				'code'    => 'casecraft_rate_limited',
				'message' => __( 'Too many requests. Please slow down and try again shortly.', 'casecraft-ai' ),
			),
			429
		);

		$response->header( 'Retry-After', (string) max( 1, $retry_after ) );

		return $response;
	}

	/**
	 * Standard 403 response for permission failures.
	 *
	 * @since 1.0.0
	 *
	 * @return \WP_REST_Response
	 */
	public static function forbidden_response(): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'success' => false,
				'code'    => 'permission',
				'message' => __( 'You do not have permission to do that.', 'casecraft-ai' ),
			),
			403
		);
	}

	/**
	 * Standard success envelope for mutation endpoints.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $data Payload.
	 * @param int                  $status HTTP status.
	 * @return \WP_REST_Response
	 */
	public static function success_response( array $data, int $status = 200 ): \WP_REST_Response {
		return new \WP_REST_Response(
			array_merge( array( 'success' => true ), $data ),
			$status
		);
	}
}
