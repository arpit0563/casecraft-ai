<?php
/**
 * CaseCraft AI print export orchestrator.
 *
 * Implements the contract called by the REST export controller:
 *
 *   CaseCraft_AI_Export::process( int $design_id, string $staged_relative )
 *
 * Pipeline for a staged print PNG:
 *  1. Resolve design → model → mockup (mask optional).
 *  2. Verify + sanitize the staged file, strip metadata, stamp the
 *     configured DPI into the pHYs chunk (Image Processor).
 *  3. When the model's mockup carries a printable mask, compose it
 *     over the artwork (Mask Compositor). Masking is best-effort by
 *     design — the mask is an optional refinement (documented in the
 *     mockup form); a missing/undecodable mask logs a warning and the
 *     artwork proceeds unmasked rather than failing the customer's save.
 *  4. Fire casecraft_ai_print_exported for extensions (fulfillment
 *     hooks, print-provider integrations).
 *
 * The staged file is mutated in place; the caller persists the path on
 * the design row after this returns success.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only valid when loaded through the main plugin bootstrap.
defined( 'CASECRAFT_AI_VERSION' ) || exit;

/**
 * Class CaseCraft_AI_Export
 *
 * Static-only orchestrator. Never instantiated.
 *
 * @since 1.0.0
 */
final class CaseCraft_AI_Export {

	/**
	 * Private constructor — static utility class.
	 *
	 * @since 1.0.0
	 */
	private function __construct() {
		// Intentionally empty.
	}

	/**
	 * Runs the full print pipeline on a staged PNG.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $design_id       Design row ID (internal).
	 * @param string $staged_relative Storage-relative path of the staged PNG.
	 * @return true|\WP_Error
	 */
	public static function process( int $design_id, string $staged_relative ) {
		if ( ! CaseCraft_AI_Storage::is_safe_relative_path( $staged_relative ) ) {
			return new \WP_Error( 'casecraft_storage_unsafe_path', __( 'Refusing to process an unsafe path.', 'casecraft-ai' ) );
		}

		$absolute = CaseCraft_AI_Storage::relative_to_absolute( $staged_relative );

		if ( '' === $absolute || ! file_exists( $absolute ) ) {
			return new \WP_Error( 'casecraft_export_missing', __( 'The staged print file is missing.', 'casecraft-ai' ) );
		}

		$dpi = (int) CaseCraft_AI_Settings::get( 'output_dpi', 300 );

		// Step 1+2: verification, metadata strip, DPI stamp.
		$processed = CaseCraft_AI_Image_Processor::process_print_file( $absolute, $dpi );

		if ( is_wp_error( $processed ) ) {
			return $processed;
		}

		// Step 3: printable mask composition (best-effort).
		$mask_path = self::resolve_mask_path( $design_id );

		if ( '' !== $mask_path ) {
			$masked = CaseCraft_AI_Mask_Compositor::apply_mask( $absolute, $mask_path );

			if ( is_wp_error( $masked ) ) {
				casecraft_ai()->log(
					sprintf(
						'Mask composition skipped for design #%d: %s',
						$design_id,
						$masked->get_error_message()
					),
					'warning'
				);
			}
		}

		/**
		 * Fires after a print-ready file has been finalized.
		 *
		 * @since 1.0.0
		 *
		 * @param int    $design_id       Design ID.
		 * @param string $staged_relative Storage-relative path of the print PNG.
		 * @param int    $dpi             Stamped DPI.
		 */
		do_action( 'casecraft_ai_print_exported', $design_id, $staged_relative, $dpi );

		return true;
	}

	/**
	 * Resolves the printable mask file for a design's model, when present.
	 *
	 * Empty string means "no usable mask" (no model, no mockup, no mask
	 * attachment, or a missing file) — callers proceed unmasked.
	 *
	 * @since 1.0.0
	 *
	 * @param int $design_id Design row ID.
	 * @return string Absolute mask path or empty string.
	 */
	private static function resolve_mask_path( int $design_id ): string {
		$design = ( new CaseCraft_AI_Design_Repository() )->get( $design_id );

		if ( null === $design || (int) $design['model_id'] <= 0 ) {
			return '';
		}

		$model = ( new CaseCraft_AI_Model_Repository() )->get( (int) $design['model_id'] );

		if ( null === $model || (int) $model['mockup_id'] <= 0 ) {
			return '';
		}

		$mockup = ( new CaseCraft_AI_Mockup_Repository() )->get( (int) $model['mockup_id'] );

		if ( null === $mockup || (int) $mockup['mask_attachment_id'] <= 0 ) {
			return '';
		}

		$mask_file = get_attached_file( (int) $mockup['mask_attachment_id'] );

		if ( ! is_string( $mask_file ) || '' === $mask_file || ! file_exists( $mask_file ) ) {
			casecraft_ai()->log(
				sprintf( 'Mask attachment #%d has no file on disk.', (int) $mockup['mask_attachment_id'] ),
				'warning'
			);

			return '';
		}

		return $mask_file;
	}

	/**
	 * Convenience wrapper: full pipeline + design row update in one call.
	 *
	 * Used by admin tools and future re-export flows (the REST controller
	 * manages staging itself and calls process() directly).
	 *
	 * @since 1.0.0
	 *
	 * @param int    $design_id       Design row ID.
	 * @param string $staged_relative Storage-relative path of the staged PNG.
	 * @return true|\WP_Error
	 */
	public static function process_and_persist( int $design_id, string $staged_relative ) {
		$result = self::process( $design_id, $staged_relative );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$repository = new CaseCraft_AI_Design_Repository();
		$design     = $repository->get( $design_id );

		if ( null === $design ) {
			return new \WP_Error( 'casecraft_design_not_found', __( 'Design not found.', 'casecraft-ai' ) );
		}

		if ( '' !== $design['print_path'] && $design['print_path'] !== $staged_relative ) {
			CaseCraft_AI_Storage::delete_file( $design['print_path'] );
		}

		return $repository->update( $design_id, array( 'print_path' => $staged_relative ) );
	}
}
