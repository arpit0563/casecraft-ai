<?php
/**
 * CaseCraft AI REST print-export controller.
 *
 *   POST /casecraft/v1/designs/{key}/export   (body: printPng base64)
 *
 * Export strategy (fixed in the architecture step): the CLIENT renders
 * the artwork at the exact pixel dimensions required for the configured
 * DPI, computed from the model's physical print size:
 *
 *     px = round( mm / 25.4 * dpi )
 *
 * The server's job is verification and finalization, never trust:
 *  1. Ownership check on the design (identical semantics to the designs
 *     controller).
 *  2. Rate limiting.
 *  3. PNG signature + decodability + decoded-dimension verification
 *     against the model's expected print dimensions (small tolerance).
 *  4. Staging into print/ storage, then hand-off to the export pipeline
 *     (CaseCraft_AI_Export: metadata strip, pHYs DPI stamp, mask
 *     composition). Until the pipeline classes ship, the validated PNG
 *     is stored directly — graceful degradation, never a broken flow.
 *  5. Design row update: print_path (stale file replaced).
 *
 * The numeric design ID never appears in URLs or responses.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only valid when loaded through the main plugin bootstrap.
defined( 'CASECRAFT_AI_VERSION' ) || exit;

/**
 * Class CaseCraft_AI_Rest_Export
 *
 * @since 1.0.0
 */
final class CaseCraft_AI_Rest_Export {

	/**
	 * UUID route pattern.
	 *
	 * @since 1.0.0
	 */
	private const KEY_PATTERN = '(?P<design_key>[0-9a-fA-F-]{36})';

	/**
	 * Rate limit: exports per window.
	 *
	 * @since 1.0.0
	 */
	private const RATE_LIMIT_MAX = 10;

	/**
	 * Rate limit window (seconds).
	 *
	 * @since 1.0.0
	 */
	private const RATE_LIMIT_WINDOW = 600;

	/**
	 * Maximum decoded print PNG size (20 MB).
	 *
	 * @since 1.0.0
	 */
	private const MAX_PRINT_BYTES = 20971520;

	/**
	 * Absolute ceiling on print pixel dimensions.
	 *
	 * @since 1.0.0
	 */
	private const MAX_PIXELS = 12000;

	/**
	 * Design repository.
	 *
	 * @since 1.0.0
	 */
	private CaseCraft_AI_Design_Repository $repository;

	/**
	 * Model repository.
	 *
	 * @since 1.0.0
	 */
	private CaseCraft_AI_Model_Repository $models;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param CaseCraft_AI_Design_Repository|null $repository Injectable for tests.
	 * @param CaseCraft_AI_Model_Repository|null  $models     Injectable for tests.
	 */
	public function __construct(
		?CaseCraft_AI_Design_Repository $repository = null,
		?CaseCraft_AI_Model_Repository $models = null
	) {
		$this->repository = $repository ?? new CaseCraft_AI_Design_Repository();
		$this->models     = $models ?? new CaseCraft_AI_Model_Repository();
	}

	/**
	 * Registers the export route.
	 *
	 * @since 1.0.0
	 */
	public function register_routes(): void {
		register_rest_route(
			CaseCraft_AI_Rest::REST_NAMESPACE,
			'/designs/' . self::KEY_PATTERN . '/export',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_export' ),
				'permission_callback' => array( $this, 'permission_check' ),
			)
		);
	}

	/**
	 * Write gate: accounts always; guests when the feature is enabled.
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
	 * Handles the export request.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function handle_export( \WP_REST_Request $request ): \WP_REST_Response {
		$design = $this->resolve_owned_design( $request );

		if ( $design instanceof \WP_REST_Response ) {
			return $design;
		}

		if ( CaseCraft_AI_Security::is_rate_limited( 'export', self::RATE_LIMIT_MAX, self::RATE_LIMIT_WINDOW ) ) {
			return CaseCraft_AI_Rest::rate_limited_response( self::RATE_LIMIT_WINDOW );
		}

		$binary = $this->extract_png( (string) $request->get_param( 'printPng' ) );

		if ( is_wp_error( $binary ) ) {
			return CaseCraft_AI_Rest::error_response( $binary );
		}

		$info = getimagesizefromstring( $binary );

		if ( false === $info || empty( $info[0] ) || empty( $info[1] ) ) {
			return CaseCraft_AI_Rest::error_response(
				new \WP_Error( 'casecraft_export_not_image', __( 'The print file is not a decodable PNG.', 'casecraft-ai' ) )
			);
		}

		$width  = (int) $info[0];
		$height = (int) $info[1];

		if ( $width > self::MAX_PIXELS || $height > self::MAX_PIXELS ) {
			return CaseCraft_AI_Rest::error_response(
				new \WP_Error( 'casecraft_export_dimensions', __( 'The print file exceeds the maximum pixel dimensions.', 'casecraft-ai' ) )
			);
		}

		$dpi      = (int) CaseCraft_AI_Settings::get( 'output_dpi', 300 );
		$model    = (int) $design['model_id'] > 0 ? $this->models->get( (int) $design['model_id'] ) : null;
		$expected = $this->expected_dimensions( $model, $dpi );

		if ( null !== $expected ) {
			$tolerance_w = max( 2, (int) ceil( $expected[0] * 0.005 ) );
			$tolerance_h = max( 2, (int) ceil( $expected[1] * 0.005 ) );

			if ( abs( $width - $expected[0] ) > $tolerance_w || abs( $height - $expected[1] ) > $tolerance_h ) {
				return CaseCraft_AI_Rest::error_response(
					new \WP_Error(
						'casecraft_export_dimensions',
						sprintf(
							/* translators: 1: expected width, 2: expected height, 3: received width, 4: received height. */
							__( 'Print dimensions do not match this model. Expected about %1$d × %2$d px, received %3$d × %4$d px.', 'casecraft-ai' ),
							$expected[0],
							$expected[1],
							$width,
							$height
						)
					)
				);
			}
		}

		$relative = CaseCraft_AI_Storage::path_for_new_file( CaseCraft_AI_Storage::DIR_PRINT, 'png' );

		if ( '' === $relative ) {
			return CaseCraft_AI_Rest::error_response(
				new \WP_Error( 'casecraft_storage_unavailable', __( 'Upload storage is not configured.', 'casecraft-ai' ) )
			);
		}

		$written = CaseCraft_AI_Storage::write_file( $relative, $binary );

		if ( is_wp_error( $written ) ) {
			return CaseCraft_AI_Rest::error_response( $written );
		}

		// Full pipeline (metadata strip + DPI stamp + mask) when available.
		if ( class_exists( 'CaseCraft_AI_Export' ) ) {
			$processed = CaseCraft_AI_Export::process( (int) $design['id'], $relative );

			if ( is_wp_error( $processed ) ) {
				CaseCraft_AI_Storage::delete_file( $relative );

				casecraft_ai()->log(
					sprintf( 'Export pipeline failed for design #%d: %s', (int) $design['id'], $processed->get_error_message() ),
					'error'
				);

				return CaseCraft_AI_Rest::error_response( $processed );
			}
		}

		// Replace any previous print file, then persist the path.
		if ( '' !== $design['print_path'] ) {
			CaseCraft_AI_Storage::delete_file( $design['print_path'] );
		}

		$updated = $this->repository->update( (int) $design['id'], array( 'print_path' => $relative ) );

		if ( is_wp_error( $updated ) ) {
			return CaseCraft_AI_Rest::error_response( $updated );
		}

		casecraft_ai()->log(
			sprintf( 'Print export stored for design #%d (%s, %d×%d @ %d DPI).', (int) $design['id'], $relative, $width, $height, $dpi )
		);

		return CaseCraft_AI_Rest::success_response(
			array(
				'designKey' => (string) $design['design_key'],
				'printUrl'  => CaseCraft_AI_Storage::url_for_relative( $relative ),
				'width'     => $width,
				'height'    => $height,
				'dpi'       => $dpi,
			)
		);
	}

	/*
	|----------------------------------------------------------------------
	| Internals
	|----------------------------------------------------------------------
	*/

	/**
	 * Computes expected print pixel dimensions for a model at the given DPI.
	 *
	 * Returns null when the model has no physical print size configured —
	 * in that case only the absolute pixel ceiling applies.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed>|null $model Model row.
	 * @param int                       $dpi   Output DPI.
	 * @return array{ 0: int, 1: int }|null [width, height] in px.
	 */
	private function expected_dimensions( ?array $model, int $dpi ): ?array {
		if ( null === $model ) {
			return null;
		}

		$width_mm  = (float) $model['print_width_mm'];
		$height_mm = (float) $model['print_height_mm'];

		if ( $width_mm <= 0 || $height_mm <= 0 ) {
			return null;
		}

		return array(
			(int) round( $width_mm / 25.4 * $dpi ),
			(int) round( $height_mm / 25.4 * $dpi ),
		);
	}

	/**
	 * Decodes a base64 PNG payload with strict checks.
	 *
	 * @since 1.0.0
	 *
	 * @param string $base64 Data URL or raw base64.
	 * @return string|\WP_Error Binary PNG on success.
	 */
	private function extract_png( string $base64 ) {
		$data = trim( $base64 );

		if ( '' === $data ) {
			return new \WP_Error( 'casecraft_export_missing', __( 'The print file is missing.', 'casecraft-ai' ) );
		}

		if ( 0 === strpos( $data, 'data:' ) ) {
			$comma = strpos( $data, ',' );

			if ( false === $comma ) {
				return new \WP_Error( 'casecraft_export_invalid', __( 'The print file is malformed.', 'casecraft-ai' ) );
			}

			$data = substr( $data, $comma + 1 );
		}

		$binary = base64_decode( $data, true );

		if ( false === $binary || '' === $binary ) {
			return new \WP_Error( 'casecraft_export_invalid', __( 'The print file is malformed.', 'casecraft-ai' ) );
		}

		if ( strlen( $binary ) > self::MAX_PRINT_BYTES ) {
			return new \WP_Error( 'casecraft_export_too_large', __( 'The print file is too large.', 'casecraft-ai' ) );
		}

		if ( substr( $binary, 0, 8 ) !== "\x89PNG\x0D\x0A\x1A\x0A" ) {
			return new \WP_Error( 'casecraft_export_invalid', __( 'The print file must be a PNG image.', 'casecraft-ai' ) );
		}

		return $binary;
	}

	/**
	 * Resolves the route's design key to an OWNED design row.
	 *
	 * Ownership failures return the same 404 shape as missing keys so
	 * probes cannot reveal key existence.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, mixed>|\WP_REST_Response
	 */
	private function resolve_owned_design( \WP_REST_Request $request ) {
		$key    = strtolower( (string) $request->get_param( 'design_key' ) );
		$design = $this->repository->get_by_key( $key );

		if ( null === $design ) {
			return CaseCraft_AI_Rest::error_response(
				new \WP_Error( 'casecraft_design_not_found', __( 'Design not found.', 'casecraft-ai' ) )
			);
		}

		$guest_token = CaseCraft_AI_Rest::guest_token( $request );

		if ( ! $this->repository->user_can_access( $design, get_current_user_id(), $guest_token ) ) {
			return CaseCraft_AI_Rest::error_response(
				new \WP_Error( 'casecraft_design_not_found', __( 'Design not found.', 'casecraft-ai' ) )
			);
		}

		return $design;
	}
}
