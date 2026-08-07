<?php
/**
 * CaseCraft AI shared utilities.
 *
 * Cross-layer helpers with no state and no hooks:
 *
 *  - Template location & rendering with child-theme overrides
 *    ({child-theme}/casecraft-ai/… takes precedence over the plugin).
 *  - Canonical WooCommerce product meta keys and probes used by the
 *    product tab, product page, cart, checkout and REST layers.
 *  - Formatting (millimeters, bytes, money) and time helpers so every
 *    layer produces identical output.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only valid when loaded through the main plugin bootstrap.
defined( 'CASECRAFT_AI_VERSION' ) || exit;

/**
 * Class CaseCraft_AI_Helper
 *
 * Static-only utility. Never instantiated.
 *
 * @since 1.0.0
 */
final class CaseCraft_AI_Helper {

	/**
	 * Product meta: customizer enabled flag ('yes'/'').
	 *
	 * @since 1.0.0
	 */
	public const META_PRODUCT_ENABLED = '_casecraft_ai_enabled';

	/**
	 * Product meta: optional whitelist of allowed model IDs (int[]).
	 * Empty means every enabled model is allowed.
	 *
	 * @since 1.0.0
	 */
	public const META_PRODUCT_ALLOWED_MODELS = '_casecraft_ai_allowed_models';

	/**
	 * Theme-side override directory name.
	 *
	 * @since 1.0.0
	 */
	public const THEME_DIR = 'casecraft-ai';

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
	| Templates
	|----------------------------------------------------------------------
	*/

	/**
	 * Locates a template honoring child-theme overrides.
	 *
	 * Resolution order:
	 *  1. {child-theme}/casecraft-ai/{template}
	 *  2. {parent-theme}/casecraft-ai/{template}
	 *  3. {plugin}/templates/{template}
	 *
	 * @since 1.0.0
	 *
	 * @param string $template Template path relative to the templates root.
	 * @return string Absolute path, or empty string when not found.
	 */
	public static function locate_template( string $template ): string {
		$template = ltrim( wp_normalize_path( $template ), '/' );

		if ( '' === $template || false !== strpos( $template, '..' ) ) {
			return '';
		}

		$candidates = array(
			trailingslashit( get_stylesheet_directory() ) . self::THEME_DIR . '/' . $template,
			trailingslashit( get_template_directory() ) . self::THEME_DIR . '/' . $template,
			CASECRAFT_AI_TEMPLATES_DIR . $template,
		);

		foreach ( $candidates as $candidate ) {
			if ( file_exists( $candidate ) ) {
				return $candidate;
			}
		}

		return '';
	}

	/**
	 * Renders a template with variables extracted into its scope.
	 *
	 * Callers own the safety of $args values: pass already-escaped data
	 * for anything that will be echoed. Missing templates log an error
	 * and render nothing instead of failing the request.
	 *
	 * @since 1.0.0
	 *
	 * @param string               $template Template path relative to the templates root.
	 * @param array<string, mixed> $args     Variables exposed to the template.
	 */
	public static function get_template( string $template, array $args = array() ): void {
		$located = self::locate_template( $template );

		if ( '' === $located ) {
			casecraft_ai()->log( sprintf( 'Template not found: %s', $template ), 'error' );

			return;
		}

		if ( array() !== $args ) {
			// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Controlled template scope, EXTR_SKIP prevents clobbering.
			extract( $args, EXTR_SKIP );
		}

		include $located;
	}

	/**
	 * Renders a template and returns its output as a string.
	 *
	 * @since 1.0.0
	 *
	 * @param string               $template Template path relative to the templates root.
	 * @param array<string, mixed> $args     Variables exposed to the template.
	 * @return string Rendered HTML (may be empty).
	 */
	public static function get_template_html( string $template, array $args = array() ): string {
		ob_start();
		self::get_template( $template, $args );

		return (string) ob_get_clean();
	}

	/*
	|----------------------------------------------------------------------
	| WooCommerce product probes
	|----------------------------------------------------------------------
	*/

	/**
	 * Whether a product has the case customizer enabled.
	 *
	 * Accepts a product ID or a WC_Product instance. Unknown or
	 * non-product input resolves to false rather than erroring.
	 *
	 * @since 1.0.0
	 *
	 * @param int|\WC_Product|null $product Product or ID.
	 */
	public static function is_product_customizable( $product ): bool {
		$product_id = self::resolve_product_id( $product );

		if ( 0 === $product_id ) {
			return false;
		}

		return 'yes' === get_post_meta( $product_id, self::META_PRODUCT_ENABLED, true );
	}

	/**
	 * Model IDs a product explicitly allows.
	 *
	 * Empty array = no whitelist (every enabled model with a mockup is
	 * offered). Invalid entries are dropped silently.
	 *
	 * @since 1.0.0
	 *
	 * @param int $product_id Product ID.
	 * @return int[]
	 */
	public static function get_allowed_model_ids( int $product_id ): array {
		if ( 0 >= $product_id ) {
			return array();
		}

		$raw = get_post_meta( $product_id, self::META_PRODUCT_ALLOWED_MODELS, true );

		if ( ! is_array( $raw ) ) {
			return array();
		}

		$ids = array_filter(
			array_map( 'absint', $raw ),
			static fn ( int $id ): bool => $id > 0
		);

		return array_values( array_unique( $ids ) );
	}

	/**
	 * Resolves a product ID from mixed input.
	 *
	 * @since 1.0.0
	 *
	 * @param int|\WC_Product|null $product Product or ID.
	 */
	private static function resolve_product_id( $product ): int {
		if ( is_numeric( $product ) ) {
			return absint( $product );
		}

		if ( is_object( $product ) && method_exists( $product, 'get_id' ) ) {
			return (int) $product->get_id();
		}

		return 0;
	}

	/*
	|----------------------------------------------------------------------
	| Formatting
	|----------------------------------------------------------------------
	*/

	/**
	 * Formats millimeters without trailing zeros: "71.50" → "71.5".
	 *
	 * @since 1.0.0
	 *
	 * @param float|string $mm Millimeter value.
	 */
	public static function format_mm( $mm ): string {
		if ( ! is_numeric( $mm ) ) {
			return '0';
		}

		return rtrim( rtrim( number_format( (float) $mm, 2, '.', '' ), '0' ), '.' );
	}

	/**
	 * Formats a byte count for humans via core's size_format().
	 *
	 * @since 1.0.0
	 *
	 * @param int $bytes Byte count.
	 */
	public static function format_bytes( int $bytes ): string {
		$formatted = size_format( $bytes );

		return is_string( $formatted ) ? $formatted : (string) $bytes;
	}

	/**
	 * Formats money using the store currency when WooCommerce is live.
	 *
	 * @since 1.0.0
	 *
	 * @param float|string $amount Amount.
	 * @return string HTML-safe when WooCommerce formats; escaped plain number otherwise.
	 */
	public static function format_price( $amount ): string {
		if ( ! is_numeric( $amount ) ) {
			$amount = 0;
		}

		if ( function_exists( 'wc_price' ) ) {
			return wp_kses_post( wc_price( (float) $amount ) );
		}

		return esc_html( number_format( (float) $amount, 2 ) );
	}

	/*
	|----------------------------------------------------------------------
	| Time & misc
	|----------------------------------------------------------------------
	*/

	/**
	 * Canonical UTC timestamp for all database writes.
	 *
	 * @since 1.0.0
	 */
	public static function gm_timestamp(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * Lenient boolean parsing for meta and request values.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $value Raw value.
	 */
	public static function parse_bool( $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}

		if ( is_int( $value ) ) {
			return 0 !== $value;
		}

		if ( is_string( $value ) ) {
			return in_array( strtolower( trim( $value ) ), array( '1', 'true', 'yes', 'on' ), true );
		}

		return false;
	}
}
