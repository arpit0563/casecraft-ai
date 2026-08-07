<?php
/**
 * CaseCraft AI design JSON schema.
 *
 * The single gate every saved design passes through. The client submits
 * an envelope:
 *
 *   {
 *     "version": 1,
 *     "modelId": 123,
 *     "canvas": { "width": …, "height": …, "background": …, "objects": [ … ] },
 *     "meta":   { "zoom": … }
 *   }
 *
 * Validation strategy is WHITELIST + CANONICAL RE-ENCODING:
 *  - envelope and object keys are whitelisted; unknown keys are dropped;
 *  - numbers are bounded, colors format-checked, text length-capped;
 *  - image `src` values must reference plugin storage (originals/) —
 *    relative path or plugin storage URL, normalized to the relative
 *    form; external URLs are rejected outright;
 *  - the sanitized structure is re-encoded and THAT string is stored, so
 *    nothing smuggled in the raw payload can persist.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only valid when loaded through the main plugin bootstrap.
defined( 'CASECRAFT_AI_VERSION' ) || exit;

/**
 * Class CaseCraft_AI_Design_Schema
 *
 * Static-only utility. Never instantiated.
 *
 * @since 1.0.0
 */
final class CaseCraft_AI_Design_Schema {

	/**
	 * Current schema version. Bump + add a migration branch in validate()
	 * when the envelope changes.
	 *
	 * @since 1.0.0
	 */
	public const VERSION = 1;

	/**
	 * Hard cap on the submitted JSON payload (2 MB).
	 *
	 * @since 1.0.0
	 */
	public const MAX_JSON_BYTES = 2097152;

	/**
	 * Maximum layers in one design.
	 *
	 * @since 1.0.0
	 */
	public const MAX_OBJECTS = 50;

	/**
	 * Maximum characters in one text layer.
	 *
	 * @since 1.0.0
	 */
	public const MAX_TEXT_LENGTH = 500;

	/**
	 * Maximum nesting depth (group → group → leaf).
	 *
	 * @since 1.0.0
	 */
	public const MAX_DEPTH = 3;

	/**
	 * Object types the designer is allowed to persist.
	 *
	 * @since 1.0.0
	 * @var string[]
	 */
	private const ALLOWED_TYPES = array(
		'image',
		'textbox',
		'i-text',
		'text',
		'group',
		'rect',
		'circle',
		'ellipse',
		'triangle',
		'line',
	);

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
	| Public API
	|----------------------------------------------------------------------
	*/

	/**
	 * Validates a raw design payload and returns its canonical form.
	 *
	 * @since 1.0.0
	 *
	 * @param string $json Raw submitted JSON.
	 * @return array{ model_id: int, canvas: array<string, mixed>, json: string }|\WP_Error
	 *         Canonical envelope on success (json = re-encoded string to store).
	 */
	public static function validate( string $json ) {
		if ( '' === $json || strlen( $json ) > self::MAX_JSON_BYTES ) {
			return new WP_Error( 'casecraft_design_size', __( 'The design payload is empty or too large.', 'casecraft-ai' ) );
		}

		$decoded = json_decode( $json, true, 32 );

		if ( ! is_array( $decoded ) ) {
			return new WP_Error( 'casecraft_design_json', __( 'The design payload is not valid JSON.', 'casecraft-ai' ) );
		}

		$version = (int) ( $decoded['version'] ?? 0 );

		if ( self::VERSION !== $version ) {
			return new WP_Error(
				'casecraft_design_version',
				sprintf(
					/* translators: %d: supported schema version. */
					__( 'Unsupported design schema version. This designer saves version %d designs.', 'casecraft-ai' ),
					self::VERSION
				)
			);
		}

		$model_id = absint( $decoded['modelId'] ?? 0 );

		if ( 0 >= $model_id ) {
			return new WP_Error( 'casecraft_design_model', __( 'The design must reference a phone model.', 'casecraft-ai' ) );
		}

		$raw_canvas = $decoded['canvas'] ?? null;

		if ( ! is_array( $raw_canvas ) ) {
			return new WP_Error( 'casecraft_design_canvas', __( 'The design canvas is missing.', 'casecraft-ai' ) );
		}

		$canvas = self::sanitize_canvas( $raw_canvas );

		if ( is_wp_error( $canvas ) ) {
			return $canvas;
		}

		$meta = array();

		if ( isset( $decoded['meta']['zoom'] ) && is_numeric( $decoded['meta']['zoom'] ) ) {
			$meta['zoom'] = max( 0.1, min( 10.0, (float) $decoded['meta']['zoom'] ) );
		}

		$canonical = array(
			'version' => self::VERSION,
			'modelId' => $model_id,
			'canvas'  => $canvas,
			'meta'    => $meta,
		);

		return array(
			'model_id' => $model_id,
			'canvas'   => $canvas,
			'json'     => (string) wp_json_encode( $canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
		);
	}

	/*
	|----------------------------------------------------------------------
	| Canvas sanitization
	|----------------------------------------------------------------------
	*/

	/**
	 * Sanitizes the canvas block.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $raw Raw canvas object.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function sanitize_canvas( array $raw ) {
		$objects = $raw['objects'] ?? array();

		if ( ! is_array( $objects ) ) {
			return new WP_Error( 'casecraft_design_objects', __( 'The design canvas has no object list.', 'casecraft-ai' ) );
		}

		if ( count( $objects ) > self::MAX_OBJECTS ) {
			return new WP_Error(
				'casecraft_design_too_many_layers',
				sprintf(
					/* translators: %d: layer cap. */
					__( 'Designs are limited to %d layers.', 'casecraft-ai' ),
					self::MAX_OBJECTS
				)
			);
		}

		$sanitized_objects = array();

		foreach ( $objects as $object ) {
			if ( ! is_array( $object ) ) {
				continue;
			}

			$clean = self::sanitize_object( $object, 1 );

			if ( null !== $clean ) {
				$sanitized_objects[] = $clean;
			}
		}

		$canvas = array(
			'objects' => $sanitized_objects,
		);

		$width = $raw['width'] ?? null;
		if ( is_numeric( $width ) ) {
			$canvas['width'] = max( 1, min( 20000, (int) $width ) );
		}

		$height = $raw['height'] ?? null;
		if ( is_numeric( $height ) ) {
			$canvas['height'] = max( 1, min( 20000, (int) $height ) );
		}

		$background = isset( $raw['background'] ) ? self::sanitize_color( $raw['background'] ) : null;
		if ( null !== $background ) {
			$canvas['background'] = $background;
		}

		return $canvas;
	}

	/**
	 * Sanitizes one canvas object against the whitelist.
	 *
	 * Returns null for objects that fail validation — invalid layers are
	 * dropped rather than failing the whole save, matching how corrupted
	 * layers should behave in a resilient editor.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $object Raw object.
	 * @param int                  $depth  Current nesting depth.
	 * @return array<string, mixed>|null
	 */
	private static function sanitize_object( array $object, int $depth ) {
		if ( $depth > self::MAX_DEPTH ) {
			return null;
		}

		$type = (string) ( $object['type'] ?? '' );

		if ( ! in_array( $type, self::ALLOWED_TYPES, true ) ) {
			return null;
		}

		$clean = array( 'type' => $type );

		// Geometry.
		foreach ( array( 'left', 'top' ) as $key ) {
			if ( isset( $object[ $key ] ) && is_numeric( $object[ $key ] ) ) {
				$clean[ $key ] = max( -10000.0, min( 10000.0, (float) $object[ $key ] ) );
			}
		}

		foreach ( array( 'width', 'height', 'radius', 'rx', 'ry', 'x1', 'y1', 'x2', 'y2' ) as $key ) {
			if ( isset( $object[ $key ] ) && is_numeric( $object[ $key ] ) ) {
				$clean[ $key ] = max( 0.0, min( 20000.0, (float) $object[ $key ] ) );
			}
		}

		foreach ( array( 'scaleX', 'scaleY' ) as $key ) {
			if ( isset( $object[ $key ] ) && is_numeric( $object[ $key ] ) ) {
				$clean[ $key ] = max( 0.01, min( 100.0, (float) $object[ $key ] ) );
			}
		}

		if ( isset( $object['angle'] ) && is_numeric( $object['angle'] ) ) {
			$clean['angle'] = fmod( (float) $object['angle'], 360.0 );
		}

		foreach ( array( 'skewX', 'skewY' ) as $key ) {
			if ( isset( $object[ $key ] ) && is_numeric( $object[ $key ] ) ) {
				$clean[ $key ] = max( -85.0, min( 85.0, (float) $object[ $key ] ) );
			}
		}

		if ( isset( $object['opacity'] ) && is_numeric( $object['opacity'] ) ) {
			$clean['opacity'] = max( 0.0, min( 1.0, (float) $object['opacity'] ) );
		}

		// Flags.
		foreach ( array( 'flipX', 'flipY', 'visible' ) as $key ) {
			if ( isset( $object[ $key ] ) ) {
				$clean[ $key ] = (bool) $object[ $key ];
			}
		}

		foreach ( array( 'originX', 'originY' ) as $key ) {
			if ( isset( $object[ $key ] ) && in_array( $object[ $key ], array( 'left', 'center', 'right', 'top', 'bottom' ), true ) ) {
				$clean[ $key ] = (string) $object[ $key ];
			}
		}

		// Paint.
		foreach ( array( 'fill', 'stroke' ) as $key ) {
			if ( isset( $object[ $key ] ) ) {
				$color = self::sanitize_color( $object[ $key ] );

				if ( null !== $color ) {
					$clean[ $key ] = $color;
				}
			}
		}

		if ( isset( $object['strokeWidth'] ) && is_numeric( $object['strokeWidth'] ) ) {
			$clean['strokeWidth'] = max( 0.0, min( 500.0, (float) $object['strokeWidth'] ) );
		}

		// Image layers.
		if ( 'image' === $type ) {
			$src = is_string( $object['src'] ?? null ) ? self::sanitize_src( (string) $object['src'] ) : null;

			if ( null === $src ) {
				return null; // Images without a valid stored source are unusable.
			}

			$clean['src'] = $src;

			foreach ( array( 'cropX', 'cropY' ) as $key ) {
				if ( isset( $object[ $key ] ) && is_numeric( $object[ $key ] ) ) {
					$clean[ $key ] = max( 0.0, min( 20000.0, (float) $object[ $key ] ) );
				}
			}
		}

		// Text layers.
		if ( in_array( $type, array( 'textbox', 'i-text', 'text' ), true ) ) {
			$text = is_string( $object['text'] ?? null ) ? $object['text'] : '';
			$text = wp_strip_all_tags( $text );

			if ( function_exists( 'mb_substr' ) ) {
				$text = mb_substr( $text, 0, self::MAX_TEXT_LENGTH );
			} else {
				$text = substr( $text, 0, self::MAX_TEXT_LENGTH );
			}

			$clean['text'] = $text;

			if ( isset( $object['fontFamily'] ) && is_string( $object['fontFamily'] ) ) {
				$family = sanitize_text_field( $object['fontFamily'] );

				if ( '' !== $family && strlen( $family ) <= 100 && 1 === preg_match( '/^[A-Za-z0-9 \-_]+$/', $family ) ) {
					$clean['fontFamily'] = $family;
				}
			}

			if ( isset( $object['fontSize'] ) && is_numeric( $object['fontSize'] ) ) {
				$clean['fontSize'] = max( 1, min( 2000, (int) $object['fontSize'] ) );
			}

			if ( isset( $object['fontWeight'] ) ) {
				$weight = (string) $object['fontWeight'];

				if ( in_array( $weight, array( 'normal', 'bold', '100', '200', '300', '400', '500', '600', '700', '800', '900' ), true ) ) {
					$clean['fontWeight'] = $weight;
				}
			}

			if ( isset( $object['fontStyle'] ) && in_array( $object['fontStyle'], array( 'normal', 'italic', 'oblique' ), true ) ) {
				$clean['fontStyle'] = (string) $object['fontStyle'];
			}

			if ( isset( $object['textAlign'] ) && in_array( $object['textAlign'], array( 'left', 'center', 'right', 'justify' ), true ) ) {
				$clean['textAlign'] = (string) $object['textAlign'];
			}

			if ( isset( $object['textDecoration'] ) && in_array( $object['textDecoration'], array( '', 'underline', 'line-through', 'overline' ), true ) ) {
				$clean['textDecoration'] = (string) $object['textDecoration'];
			}

			if ( isset( $object['lineHeight'] ) && is_numeric( $object['lineHeight'] ) ) {
				$clean['lineHeight'] = max( 0.1, min( 10.0, (float) $object['lineHeight'] ) );
			}

			if ( isset( $object['charSpacing'] ) && is_numeric( $object['charSpacing'] ) ) {
				$clean['charSpacing'] = max( -1000.0, min( 2000.0, (float) $object['charSpacing'] ) );
			}

			// CaseCraft curved-text extension object.
			if ( isset( $object['cc'] ) && is_array( $object['cc'] ) ) {
				$cc = array();

				if ( isset( $object['cc']['curved'] ) ) {
					$cc['curved'] = (bool) $object['cc']['curved'];
				}

				if ( isset( $object['cc']['radius'] ) && is_numeric( $object['cc']['radius'] ) ) {
					$cc['radius'] = max( 1.0, min( 5000.0, (float) $object['cc']['radius'] ) );
				}

				if ( array() !== $cc ) {
					$clean['cc'] = $cc;
				}
			}
		}

		// Group children.
		if ( 'group' === $type ) {
			$children = $object['objects'] ?? array();

			if ( ! is_array( $children ) ) {
				return null;
			}

			$clean_children = array();

			foreach ( array_slice( $children, 0, self::MAX_OBJECTS ) as $child ) {
				if ( ! is_array( $child ) ) {
					continue;
				}

				$clean_child = self::sanitize_object( $child, $depth + 1 );

				if ( null !== $clean_child ) {
					$clean_children[] = $clean_child;
				}
			}

			$clean['objects'] = $clean_children;
		}

		return $clean;
	}

	/*
	|----------------------------------------------------------------------
	| Value validators
	|----------------------------------------------------------------------
	*/

	/**
	 * Validates a color value.
	 *
	 * Accepts hex (#RGB/#RGBA/#RRGGBB/#RRGGBBAA), rgb()/rgba(), and the
	 * `transparent` keyword. Anything else (including url()/gradient
	 * smuggles) is rejected.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $value Raw value.
	 */
	private static function sanitize_color( $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}

		$value = trim( $value );

		if ( 'transparent' === $value || '' === $value ) {
			return 'transparent' === $value ? $value : null;
		}

		if ( 1 === preg_match( '/^#([0-9a-f]{3}|[0-9a-f]{4}|[0-9a-f]{6}|[0-9a-f]{8})$/i', $value ) ) {
			return $value;
		}

		if ( 1 === preg_match( '/^rgba?\(\s*\d{1,3}\s*,\s*\d{1,3}\s*,\s*\d{1,3}\s*(,\s*(?:0|1|0?\.\d+)\s*)?\)$/i', $value ) ) {
			return $value;
		}

		return null;
	}

	/**
	 * Validates and normalizes an image source.
	 *
	 * Only files inside the plugin's `originals/` storage are permitted.
	 * Absolute storage URLs are normalized to their relative form so
	 * designs stay portable across domains.
	 *
	 * @since 1.0.0
	 *
	 * @param string $src Raw src value.
	 * @return string Relative storage path, or null when invalid.
	 */
	private static function sanitize_src( string $src ): ?string {
		$src = trim( $src );
		$originals_prefix = CaseCraft_AI_Storage::DIR_ORIGINALS . '/';

		// Preferred form: relative storage path.
		if ( 0 === strpos( $src, $originals_prefix ) ) {
			return CaseCraft_AI_Storage::is_safe_relative_path( $src ) ? $src : null;
		}

		// Tolerated form: absolute URL of this site's storage root.
		$root_url = CaseCraft_AI_Storage::root_url();

		if ( 0 === strpos( $src, $root_url ) ) {
			$relative = substr( $src, strlen( $root_url ) );

			if ( 0 === strpos( $relative, $originals_prefix ) && CaseCraft_AI_Storage::is_safe_relative_path( $relative ) ) {
				return $relative;
			}
		}

		return null;
	}
}
