<?php
/**
 * CaseCraft AI frontend bootstrap.
 *
 * Instantiated by the core loader on every non-admin request when
 * WooCommerce is ready. Wires the storefront components:
 *
 *  - CaseCraft_AI_Product_Page   designer CTA + mount + config output
 *  - CaseCraft_AI_Cart           cart item data, thumbnails, validation
 *  - CaseCraft_AI_Checkout       design → order meta pipeline
 *  - CaseCraft_AI_Shortcodes     [casecraft_ai_designer] + helpers
 *
 * Each component hooks itself; this class never touches hooks on their
 * behalf. Missing classes degrade to a logged warning, never a fatal —
 * a partially uploaded install keeps serving the store.
 *
 * Asset discipline: nothing is enqueued here. The asset registry
 * (CaseCraft_AI_Assets) decides placement; components only declare
 * needs. That keeps this bootstrap side-effect-free and cache-friendly.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only valid when loaded through the main plugin bootstrap.
defined( 'CASECRAFT_AI_VERSION' ) || exit;

/**
 * Class CaseCraft_AI_Frontend
 *
 * @since 1.0.0
 */
final class CaseCraft_AI_Frontend {

	/**
	 * Live components keyed by identifier.
	 *
	 * @since 1.0.0
	 * @var array<string, object>
	 */
	private array $components = array();

	/**
	 * Constructor: boots the storefront layer.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		$this->make( 'product_page', CaseCraft_AI_Product_Page::class );
		$this->make( 'cart', CaseCraft_AI_Cart::class );
		$this->make( 'checkout', CaseCraft_AI_Checkout::class );
		$this->make( 'shortcodes', CaseCraft_AI_Shortcodes::class );

		/**
		 * Fires after the CaseCraft AI frontend layer is wired.
		 *
		 * @since 1.0.0
		 *
		 * @param CaseCraft_AI_Frontend $frontend This bootstrap instance.
		 */
		do_action( 'casecraft_ai_frontend_loaded', $this );
	}

	/*
	|----------------------------------------------------------------------
	| Component registry
	|----------------------------------------------------------------------
	*/

	/**
	 * Instantiates a component when its class exists.
	 *
	 * @since 1.0.0
	 *
	 * @param string $key   Registry identifier.
	 * @param string $class Component class name.
	 */
	private function make( string $key, string $class ): void {
		if ( ! class_exists( $class ) ) {
			casecraft_ai()->log(
				sprintf( 'Frontend component "%s" skipped: class %s is missing.', $key, $class ),
				'warning'
			);

			return;
		}

		$this->components[ $key ] = new $class();
	}

	/**
	 * Returns a registered frontend component, when present.
	 *
	 * @since 1.0.0
	 *
	 * @param string $key product_page|cart|checkout|shortcodes.
	 */
	public function get( string $key ): ?object {
		return $this->components[ $key ] ?? null;
	}

	/*
	|----------------------------------------------------------------------
	| Context probes
	|----------------------------------------------------------------------
	*/

	/**
	 * Whether the current request is a product page with the customizer enabled.
	 *
	 * Used by the asset registry to scope designer scripts/CSS to exactly
	 * the pages that need them — nothing loads elsewhere.
	 *
	 * @since 1.0.0
	 */
	public static function is_customizable_product_page(): bool {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return false;
		}

		$product_id = (int) get_the_ID();

		return $product_id > 0 && CaseCraft_AI_Helper::is_product_customizable( $product_id );
	}

	/**
	 * Whether the current visitor may use the designer.
	 *
	 * Mirrors the rule baked into the designer config so PHP-side gates
	 * (shortcodes, buttons) and the client stay in lockstep.
	 *
	 * @since 1.0.0
	 */
	public static function visitor_may_design(): bool {
		if ( is_user_logged_in() ) {
			return true;
		}

		return '1' === (string) CaseCraft_AI_Settings::get( 'allow_guest_designs', '1' );
	}
}
