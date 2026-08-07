<?php
/**
 * CaseCraft AI mask compositor.
 *
 * Applies a mockup's printable mask to the print-ready artwork:
 *
 *   mask opaque   → printable  → artwork pixel kept (its own alpha kept)
 *   mask transparent → never printed → artwork pixel fully clipped
 *   mask semi-transparent → proportional clip (destination alpha
 *                           multiplied by mask alpha)
 *
 * The result stays a transparent PNG; nothing outside the printable
 * region survives, so production ink can never fall on non-printable
 * case surfaces.
 *
 * Engine choice: GD, deliberately. GD is effectively universal in
 * WordPress environments and its alpha semantics are version-stable,
 * whereas Imagick's channel APIs differ materially between ImageMagick
 * 6 and 7. Exports are infrequent and rate-limited, so deterministic
 * correctness wins over engine-specific fast paths.
 *
 * Safety rails:
 *  - both inputs verified as decodable PNGs first;
 *  - pixel-area ceiling before any allocation (memory protection);
 *  - mask resampled to the artwork's exact dimensions;
 *  - atomic replacement of the artwork file.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only valid when loaded through the main plugin bootstrap.
defined( 'CASECRAFT_AI_VERSION' ) || exit;

/**
 * Class CaseCraft_AI_Mask_Compositor
 *
 * Static-only utility. Never instantiated.
 *
 * @since 1.0.0
 */
final class CaseCraft_AI_Mask_Compositor {

	/**
	 * Maximum pixel area composited in one pass (40 MP ≈ 6324×6324).
	 *
	 * @since 1.0.0
	 */
	private const MAX_PIXEL_AREA = 40000000;

	/**
	 * Private constructor — static utility class.
	 *
	 * @since 1.0.0
	 */
	private function __construct() {
		// Intentionally empty.
	}

	/**
	 * Applies the mask to the artwork file, replacing it in place.
	 *
	 * @since 1.0.0
	 *
	 * @param string $artwork_path Absolute path of the print PNG.
	 * @param string $mask_path    Absolute path of the mask PNG.
	 * @return true|\WP_Error
	 */
	public static function apply_mask( string $artwork_path, string $mask_path ) {
		if ( ! self::gd_available() ) {
			return new \WP_Error( 'casecraft_mask_no_gd', __( 'The server lacks the GD image library required for print masking.', 'casecraft-ai' ) );
		}

		$artwork_info = CaseCraft_AI_Image_Processor::verify_png( $artwork_path );

		if ( is_wp_error( $artwork_info ) ) {
			return $artwork_info;
		}

		$mask_info = CaseCraft_AI_Image_Processor::verify_png( $mask_path );

		if ( is_wp_error( $mask_info ) ) {
			return $mask_info;
		}

		$width  = (int) $artwork_info['width'];
		$height = (int) $artwork_info['height'];

		if ( $width * $height > self::MAX_PIXEL_AREA ) {
			return new \WP_Error( 'casecraft_mask_too_large', __( 'The print file is too large to mask on this server.', 'casecraft-ai' ) );
		}

		$artwork = @imagecreatefrompng( $artwork_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Verified immediately before.

		if ( ! $artwork instanceof \GdImage ) {
			return new \WP_Error( 'casecraft_mask_decode_failed', __( 'The print file could not be decoded.', 'casecraft-ai' ) );
		}

		$mask_source = @imagecreatefrompng( $mask_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Verified immediately before.

		if ( ! $mask_source instanceof \GdImage ) {
			imagedestroy( $artwork );

			return new \WP_Error( 'casecraft_mask_decode_failed', __( 'The mask file could not be decoded.', 'casecraft-ai' ) );
		}

		try {
			$composed = self::compose( $artwork, $mask_source, $width, $height );
		} catch ( \Throwable $e ) {
			imagedestroy( $artwork );
			imagedestroy( $mask_source );

			casecraft_ai()->log( 'Mask composition failed: ' . $e->getMessage(), 'error' );

			return new \WP_Error( 'casecraft_mask_failed', __( 'The printable mask could not be applied.', 'casecraft-ai' ) );
		}

		imagedestroy( $artwork );
		imagedestroy( $mask_source );

		$saved = self::save_png( $composed, $artwork_path );

		imagedestroy( $composed );

		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		casecraft_ai()->log(
			sprintf( 'Printable mask applied to %s (%d×%d).', basename( $artwork_path ), $width, $height )
		);

		return true;
	}

	/*
	|----------------------------------------------------------------------
	| Composition
	|----------------------------------------------------------------------
	*/

	/**
	 * Multiplies artwork alpha by mask alpha, pixel by pixel.
	 *
	 * Color channels are taken from the artwork untouched; only opacity
	 * is clipped. A fully opaque mask therefore composes to the identity.
	 *
	 * @since 1.0.0
	 *
	 * @param \GdImage $artwork Artwork image (truecolor).
	 * @param \GdImage $mask    Mask image (any size).
	 * @param int      $width   Artwork width.
	 * @param int      $height  Artwork height.
	 * @return \GdImage Composed truecolor image with alpha.
	 */
	private static function compose( \GdImage $artwork, \GdImage $mask, int $width, int $height ): \GdImage {
		// Resample the mask onto the artwork's exact dimensions.
		$mask_resized = imagecreatetruecolor( $width, $height );

		if ( ! $mask_resized instanceof \GdImage ) {
			throw new \RuntimeException( 'Mask canvas allocation failed.' );
		}

		imagealphablending( $mask_resized, false );
		imagesavealpha( $mask_resized, true );

		$mask_w = imagesx( $mask );
		$mask_h = imagesy( $mask );

		if ( ! imagecopyresampled( $mask_resized, $mask, 0, 0, 0, 0, $width, $height, $mask_w, $mask_h ) ) {
			imagedestroy( $mask_resized );

			throw new \RuntimeException( 'Mask resampling failed.' );
		}

		// Compose into a fresh alpha-aware canvas.
		$result = imagecreatetruecolor( $width, $height );

		if ( ! $result instanceof \GdImage ) {
			imagedestroy( $mask_resized );

			throw new \RuntimeException( 'Result canvas allocation failed.' );
		}

		imagealphablending( $result, false );
		imagesavealpha( $result, true );

		$transparent = imagecolorallocatealpha( $result, 0, 0, 0, 127 );
		imagefill( $result, 0, 0, $transparent );

		for ( $y = 0; $y < $height; ++$y ) {
			for ( $x = 0; $x < $width; ++$x ) {
				$art_pixel   = (int) imagecolorat( $artwork, $x, $y );
				$mask_pixel  = (int) imagecolorat( $mask_resized, $x, $y );

				// GD alpha: 0 = opaque, 127 = fully transparent.
				$art_alpha  = ( $art_pixel >> 24 ) & 0x7F;
				$mask_alpha = ( $mask_pixel >> 24 ) & 0x7F;

				// Keep probability = (1 - art_alpha) * (1 - mask_alpha);
				// combined transparency in GD scale (0..127).
				$combined_alpha = 127 - (int) round( ( ( 127 - $art_alpha ) * ( 127 - $mask_alpha ) ) / 127 );

				if ( $combined_alpha >= 127 ) {
					continue; // Fully clipped: leave the transparent fill.
				}

				$red   = ( $art_pixel >> 16 ) & 0xFF;
				$green = ( $art_pixel >> 8 ) & 0xFF;
				$blue  = $art_pixel & 0xFF;

				imagesetpixel(
					$result,
					$x,
					$y,
					(int) imagecolorallocatealpha( $result, $red, $green, $blue, $combined_alpha )
				);
			}
		}

		imagedestroy( $mask_resized );

		return $result;
	}

	/*
	|----------------------------------------------------------------------
	| Helpers
	|----------------------------------------------------------------------
	*/

	/**
	 * Whether GD with PNG support is available.
	 *
	 * @since 1.0.0
	 */
	private static function gd_available(): bool {
		return function_exists( 'imagecreatetruecolor' ) && function_exists( 'imagecreatefrompng' );
	}

	/**
	 * Saves a truecolor image as PNG, atomically replacing the target.
	 *
	 * @since 1.0.0
	 *
	 * @param \GdImage $image Image resource.
	 * @param string   $path  Target path.
	 * @return true|\WP_Error
	 */
	private static function save_png( \GdImage $image, string $path ) {
		imagealphablending( $image, false );
		imagesavealpha( $image, true );

		$tmp = $path . '.tmp-' . wp_generate_password( 12, false );

		if ( ! imagepng( $image, $tmp, 6 ) ) {
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Cleanup of our own temp file.

			return new \WP_Error( 'casecraft_mask_write_failed', __( 'The masked print file could not be written.', 'casecraft-ai' ) );
		}

		if ( ! rename( $tmp, $path ) ) {
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Cleanup of our own temp file.

			return new \WP_Error( 'casecraft_mask_write_failed', __( 'The masked print file could not be finalized.', 'casecraft-ai' ) );
		}

		@chmod( $path, 0644 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Best-effort normalization.

		return true;
	}
}
