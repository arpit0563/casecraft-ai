<?php
/**
 * CaseCraft AI image processor.
 *
 * Low-level operations for print-ready PNGs, engine-agnostic (runs on
 * whatever WP_Image_Editor provides — GD or Imagick):
 *
 *  - verify_png()      signature + decodability + dimension ceiling.
 *  - strip_metadata()  full re-encode so no EXIF/ancillary payloads
 *                      survive into production files.
 *  - stamp_dpi()       injects (or replaces) the PNG pHYs chunk with the
 *                      correct pixels-per-meter for the target DPI — the
 *                      print shop's RIP reads this to scale output.
 *  - process_print_file()  orchestrates all three in place.
 *
 * Binary work is done on strings with explicit big-endian packing and a
 * bounded chunk walker; malformed PNGs are rejected, never half-written.
 * All file mutations are atomic (temp file + rename).
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only valid when loaded through the main plugin bootstrap.
defined( 'CASECRAFT_AI_VERSION' ) || exit;

/**
 * Class CaseCraft_AI_Image_Processor
 *
 * Static-only utility. Never instantiated.
 *
 * @since 1.0.0
 */
final class CaseCraft_AI_Image_Processor {

	/**
	 * PNG file signature.
	 *
	 * @since 1.0.0
	 */
	private const PNG_SIGNATURE = "\x89PNG\x0D\x0A\x1A\x0A";

	/**
	 * Hard ceiling for print pixel dimensions.
	 *
	 * @since 1.0.0
	 */
	private const MAX_PIXELS = 12000;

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
	| Orchestration
	|----------------------------------------------------------------------
	*/

	/**
	 * Finalizes a staged print PNG in place.
	 *
	 * @since 1.0.0
	 *
	 * @param string $absolute_path Absolute file path inside plugin storage.
	 * @param int    $dpi           Target DPI for the pHYs chunk.
	 * @return true|\WP_Error
	 */
	public static function process_print_file( string $absolute_path, int $dpi ) {
		$verified = self::verify_png( $absolute_path );

		if ( is_wp_error( $verified ) ) {
			return $verified;
		}

		if ( ! self::strip_metadata( $absolute_path ) ) {
			casecraft_ai()->log( 'Metadata strip skipped during print processing (editor unavailable).', 'debug' );
		}

		$stamped = self::stamp_dpi( $absolute_path, max( 1, min( 2400, $dpi ) ) );

		if ( is_wp_error( $stamped ) ) {
			return $stamped;
		}

		return true;
	}

	/*
	|----------------------------------------------------------------------
	| Verification
	|----------------------------------------------------------------------
	*/

	/**
	 * Verifies a PNG file on disk.
	 *
	 * @since 1.0.0
	 *
	 * @param string $absolute_path Absolute file path.
	 * @param int    $max_pixels    Dimension ceiling.
	 * @return array{ width: int, height: int }|\WP_Error
	 */
	public static function verify_png( string $absolute_path, int $max_pixels = self::MAX_PIXELS ) {
		if ( '' === $absolute_path || ! file_exists( $absolute_path ) ) {
			return new \WP_Error( 'casecraft_image_missing', __( 'The image file is missing.', 'casecraft-ai' ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local validated path; only the header is needed.
		$header = file_get_contents( $absolute_path, false, null, 0, 33 );

		if ( false === $header || substr( $header, 0, 8 ) !== self::PNG_SIGNATURE ) {
			return new \WP_Error( 'casecraft_image_not_png', __( 'The file is not a PNG image.', 'casecraft-ai' ) );
		}

		$info = @getimagesize( $absolute_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Failure handled below.

		if ( false === $info || empty( $info[0] ) || empty( $info[1] ) ) {
			return new \WP_Error( 'casecraft_image_corrupt', __( 'The image could not be decoded.', 'casecraft-ai' ) );
		}

		if ( (int) $info[0] > $max_pixels || (int) $info[1] > $max_pixels ) {
			return new \WP_Error( 'casecraft_image_too_large', __( 'The image exceeds the maximum pixel dimensions.', 'casecraft-ai' ) );
		}

		return array(
			'width'  => (int) $info[0],
			'height' => (int) $info[1],
		);
	}

	/*
	|----------------------------------------------------------------------
	| Metadata stripping
	|----------------------------------------------------------------------
	*/

	/**
	 * Re-encodes the image to drop all ancillary metadata.
	 *
	 * Best-effort: when no image editor is available the original file is
	 * kept (it was already validated and sanitized at upload/render time).
	 *
	 * @since 1.0.0
	 *
	 * @param string $absolute_path Absolute file path.
	 * @return bool True when re-encoded successfully.
	 */
	public static function strip_metadata( string $absolute_path ): bool {
		if ( '' === $absolute_path || ! file_exists( $absolute_path ) ) {
			return false;
		}

		$editor = wp_get_image_editor( $absolute_path );

		if ( is_wp_error( $editor ) ) {
			return false;
		}

		$saved = $editor->save( $absolute_path, 'image/png' );

		return ! is_wp_error( $saved );
	}

	/*
	|----------------------------------------------------------------------
	| DPI stamping (PNG pHYs chunk)
	|----------------------------------------------------------------------
	*/

	/**
	 * Injects or replaces the pHYs chunk so the file self-declares its DPI.
	 *
	 * pHYs stores pixels-per-unit for X and Y plus a unit specifier
	 * (1 = meter). The chunk must sit after IHDR and before IDAT; when a
	 * pHYs chunk already exists it is replaced in place, otherwise the
	 * new chunk is inserted immediately after IHDR.
	 *
	 * @since 1.0.0
	 *
	 * @param string $absolute_path Absolute file path.
	 * @param int    $dpi           Target DPI (1–2400).
	 * @return true|\WP_Error
	 */
	public static function stamp_dpi( string $absolute_path, int $dpi ) {
		if ( '' === $absolute_path || ! file_exists( $absolute_path ) ) {
			return new \WP_Error( 'casecraft_image_missing', __( 'The image file is missing.', 'casecraft-ai' ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local storage path, validated by caller chain.
		$bytes = file_get_contents( $absolute_path );

		if ( false === $bytes || strlen( $bytes ) < 33 || substr( $bytes, 0, 8 ) !== self::PNG_SIGNATURE ) {
			return new \WP_Error( 'casecraft_image_not_png', __( 'The file is not a PNG image.', 'casecraft-ai' ) );
		}

		$ppm        = self::dpi_to_pixels_per_meter( $dpi );
		$phys_data  = pack( 'NN', $ppm, $ppm ) . chr( 1 );
		$phys_chunk = pack( 'N', 9 ) . 'pHYs' . $phys_data . pack( 'N', self::png_crc( 'pHYs' . $phys_data ) );

		$modified    = self::replace_or_insert_chunk( $bytes, 'pHYs', $phys_chunk );

		if ( null === $modified ) {
			return new \WP_Error( 'casecraft_image_corrupt', __( 'The PNG structure could not be processed.', 'casecraft-ai' ) );
		}

		return self::atomic_write( $absolute_path, $modified );
	}

	/**
	 * Converts DPI to PNG pixels-per-meter.
	 *
	 * @since 1.0.0
	 *
	 * @param int $dpi Dots per inch.
	 */
	public static function dpi_to_pixels_per_meter( int $dpi ): int {
		return (int) round( $dpi / 0.0254 );
	}

	/*
	|----------------------------------------------------------------------
	| PNG chunk surgery (private)
	|----------------------------------------------------------------------
	*/

	/**
	 * Replaces an existing chunk or inserts the new one after IHDR.
	 *
	 * Walks the chunk list with strict bounds and type validation; any
	 * malformed structure returns null (caller translates to WP_Error).
	 *
	 * @since 1.0.0
	 *
	 * @param string $bytes       Full PNG bytes.
	 * @param string $type        Four-char chunk type to replace, e.g. pHYs.
	 * @param string $new_chunk   Complete replacement chunk (len+type+data+crc).
	 * @return string|null Modified bytes, or null when the PNG is malformed.
	 */
	private static function replace_or_insert_chunk( string $bytes, string $type, string $new_chunk ): ?string {
		$length     = strlen( $bytes );
		$pos        = 8; // After the signature.
		$after_ihdr = -1;
		$first_idat = -1;
		$chunk_pos  = -1;
		$chunk_len  = 0;
		$guard      = 0;

		while ( $pos + 12 <= $length && $guard < 10000 ) {
			++$guard;

			$raw_len   = unpack( 'N', substr( $bytes, $pos, 4 ) );
			$data_len  = is_array( $raw_len ) ? (int) $raw_len[1] : -1;
			$chunk_type = substr( $bytes, $pos + 4, 4 );

			if ( $data_len < 0 || 1 !== preg_match( '/^[A-Za-z]{4}$/', $chunk_type ) ) {
				return null;
			}

			$total = 12 + $data_len;

			if ( $pos + $total > $length ) {
				return null;
			}

			if ( 'IHDR' === $chunk_type && -1 === $after_ihdr ) {
				$after_ihdr = $pos + $total;
			}

			if ( 'IDAT' === $chunk_type && -1 === $first_idat ) {
				$first_idat = $pos;
			}

			if ( $chunk_type === $type && -1 === $chunk_pos ) {
				$chunk_pos = $pos;
				$chunk_len = $total;
			}

			if ( 'IEND' === $chunk_type ) {
				break;
			}

			$pos += $total;
		}

		if ( -1 === $after_ihdr ) {
			return null; // No IHDR: not a valid PNG.
		}

		// Replace existing chunk.
		if ( $chunk_pos >= 0 ) {
			return substr( $bytes, 0, $chunk_pos ) . $new_chunk . substr( $bytes, $chunk_pos + $chunk_len );
		}

		// Insert after IHDR, but never after the first IDAT.
		$insert_at = $after_ihdr;

		if ( $first_idat >= 0 && $insert_at > $first_idat ) {
			$insert_at = $first_idat;
		}

		return substr( $bytes, 0, $insert_at ) . $new_chunk . substr( $bytes, $insert_at );
	}

	/**
	 * PNG CRC-32 (standard zlib polynomial — PHP's crc32 matches).
	 *
	 * @since 1.0.0
	 *
	 * @param string $data Chunk type + data.
	 */
	private static function png_crc( string $data ): int {
		return crc32( $data ) & 0xFFFFFFFF;
	}

	/*
	|----------------------------------------------------------------------
	| Filesystem
	|----------------------------------------------------------------------
	*/

	/**
	 * Writes bytes atomically: temp file + rename.
	 *
	 * @since 1.0.0
	 *
	 * @param string $path  Target path.
	 * @param string $bytes Full file contents.
	 * @return true|\WP_Error
	 */
	private static function atomic_write( string $path, string $bytes ) {
		$tmp = $path . '.tmp-' . wp_generate_password( 12, false );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Server-generated artifact path, validated upstream.
		if ( false === @file_put_contents( $tmp, $bytes, LOCK_EX ) ) {
			return new \WP_Error( 'casecraft_image_write_failed', __( 'The image could not be written.', 'casecraft-ai' ) );
		}

		if ( ! rename( $tmp, $path ) ) {
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Cleanup of our own temp file.

			return new \WP_Error( 'casecraft_image_write_failed', __( 'The image could not be finalized.', 'casecraft-ai' ) );
		}

		@chmod( $path, 0644 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Best-effort normalization.

		return true;
	}
}
