<?php
/**
 * CaseCraft AI extra-pricing engine.
 *
 * Phone models may carry a surcharge (`extra_price`). When a customer
 * orders a customized case, the surcharge of the selected model is added
 * to the product price.
 *
 * Server-side authority rules:
 *  - The price is ALWAYS recomputed from the database on cart totals:
 *    the design row yields the model, the model row yields the surcharge.
 *    Client-submitted prices are never consulted.
 *  - The base price is read from a FRESH product instance, never from
 *    the cart's mutated product object — this makes recalculation
 *    idempotent and sale-price-safe.
 *  - The design's model must be permitted for the product (customizer
 *    enabled + whitelist respected). Mismatches are logged and the
 *    surcharge is withheld rather than guessed.
 *
 * Canonical cart-item data keys live here too, so the cart flow and the
 * pricing engine can never drift apart.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only valid when loaded through the main plugin bootstrap.
defined( 'CASECRAFT_AI_VERSION' ) || exit;

/**
 * Class CaseCraft_AI_Pricing
 *
 * @since 1.0.0
 */
final class CaseCraft_AI_Pricing {

	/**
	 * Cart item data key: design ID.
	 *
	 * @since 1.0.0
	 */
	public const CART_KEY_DESIGN_ID = 'casecraft_ai_design_id';

	/**
	 * Cart item data key: public design key.
	 *
	 * @since 1.0.0
	 */
	public const CART_KEY_DESIGN_KEY = 'casecraft_ai_design_key';

	/**
	 * Model repository.
	 *
	 * @since 1.0.0
	 */
	private CaseCraft_AI_Model_Repository $models;

	/**
	 * Design repository.
	 *
	 * @since 1.0.0
	 */
	private CaseCraft_AI_Design_Repository $designs;

	/**
	 * Constructor: hooks cart price recalculation.
	 *
	 * @since 1.0.0
	 *
	 * @param CaseCraft_AI_Model_Repository|null  $models  Injectable for tests.
	 * @param CaseCraft_AI_Design_Repository|null $designs Injectable for tests.
	 */
	public function __construct(
		?CaseCraft_AI_Model_Repository $models = null,
		?CaseCraft_AI_Design_Repository $designs = null
	) {
		$this->models  = $models ?? new CaseCraft_AI_Model_Repository();
		$this->designs = $designs ?? new CaseCraft_AI_Design_Repository();

		add_action( 'woocommerce_before_calculate_totals', array( $this, 'apply_cart_prices' ), 20, 1 );
	}

	/*
	|----------------------------------------------------------------------
	| Cart price application
	|----------------------------------------------------------------------
	*/

	/**
	 * Applies model surcharges to customized cart items.
	 *
	 * Runs on every totals calculation. Each customized item's price is
	 * set to `fresh_base_price + model_surcharge`; untouched items are
	 * skipped, so the routine is safe to run repeatedly.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Cart $cart Cart object.
	 */
	public function apply_cart_prices( \WC_Cart $cart ): void {
		foreach ( $cart->get_cart() as $cart_item ) {
			if ( ! isset( $cart_item['data'] ) || ! $cart_item['data'] instanceof \WC_Product ) {
				continue;
			}

			$surcharge = $this->surcharge_for_cart_item( $cart_item );

			if ( null === $surcharge ) {
				continue;
			}

			$base_price = $this->fresh_base_price( (int) $cart_item['product_id'], $cart_item['data'] );

			$cart_item['data']->set_price(
				wc_format_decimal( $base_price + $surcharge )
			);
		}
	}

	/**
	 * Resolves the validated surcharge for a cart item.
	 *
	 * Returns null when the item is not customized or fails validation —
	 * callers must treat null as "leave the price untouched".
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $cart_item Cart item.
	 */
	public function surcharge_for_cart_item( array $cart_item ): ?float {
		$design_id = absint( $cart_item[ self::CART_KEY_DESIGN_ID ] ?? 0 );

		if ( 0 >= $design_id ) {
			return null;
		}

		$product_id = absint( $cart_item['product_id'] ?? 0 );
		$design     = $this->designs->get( $design_id );

		if ( null === $design ) {
			casecraft_ai()->log( sprintf( 'Cart references missing design #%d; surcharge withheld.', $design_id ), 'warning' );

			return null;
		}

		// Ownership: designs attached to carts belong to the current session.
		if ( ! $this->design_matches_session( $design, $cart_item ) ) {
			casecraft_ai()->log( sprintf( 'Design #%d failed session validation in cart; surcharge withheld.', $design_id ), 'warning' );

			return null;
		}

		if ( ! CaseCraft_AI_Helper::is_product_customizable( $product_id ) ) {
			casecraft_ai()->log( sprintf( 'Design #%d attached to non-customizable product #%d; surcharge withheld.', $design_id, $product_id ), 'warning' );

			return null;
		}

		$model_id = (int) $design['model_id'];
		$allowed  = CaseCraft_AI_Helper::get_allowed_model_ids( $product_id );

		if ( $model_id <= 0 || ( array() !== $allowed && ! in_array( $model_id, $allowed, true ) ) ) {
			casecraft_ai()->log( sprintf( 'Design #%d uses model #%d not allowed for product #%d; surcharge withheld.', $design_id, $model_id, $product_id ), 'warning' );

			return null;
		}

		$model = $this->models->get( $model_id );

		if ( null === $model ) {
			casecraft_ai()->log( sprintf( 'Design #%d references missing model #%d; surcharge withheld.', $design_id, $model_id ), 'warning' );

			return null;
		}

		return (float) $model['extra_price'];
	}

	/**
	 * Verifies the design belongs to the current session.
	 *
	 * Account designs must belong to the logged-in account; guest designs
	 * must match the guest token carried in the cart item (set when the
	 * design was attached).
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $design    Design row.
	 * @param array<string, mixed> $cart_item Cart item.
	 */
	private function design_matches_session( array $design, array $cart_item ): bool {
		$owner_id = (int) $design['user_id'];

		if ( $owner_id > 0 ) {
			return get_current_user_id() === $owner_id;
		}

		$item_token = (string) ( $cart_item['casecraft_ai_guest_token'] ?? '' );

		if ( '' === $item_token ) {
			return false;
		}

		return hash_equals( (string) $design['session_token'], CaseCraft_AI_Security::hash_token( $item_token ) );
	}

	/**
	 * Reads the product's base price from a fresh instance.
	 *
	 * The cart's product object may already carry a mutated price from a
	 * previous totals pass; reading the database copy keeps the math
	 * idempotent and honors sale prices.
	 *
	 * @since 1.0.0
	 *
	 * @param int         $product_id  Product ID.
	 * @param \WC_Product $fallback    Cart product object (fallback source).
	 */
	private function fresh_base_price( int $product_id, \WC_Product $fallback ): float {
		$fresh = $product_id > 0 ? wc_get_product( $product_id ) : false;

		if ( $fresh instanceof \WC_Product ) {
			return (float) $fresh->get_price();
		}

		return (float) $fallback->get_regular_price();
	}

	/*
	|----------------------------------------------------------------------
	| Display helpers
	|----------------------------------------------------------------------
	*/

	/**
	 * Raw surcharge for a model.
	 *
	 * @since 1.0.0
	 *
	 * @param int $model_id Model ID.
	 */
	public function surcharge_for_model( int $model_id ): float {
		$model = $this->models->get( $model_id );

		return $model ? (float) $model['extra_price'] : 0.0;
	}

	/**
	 * Total price a customer pays for a product with a given model.
	 *
	 * Used by the product page script and the REST catalog serializer to
	 * show live prices before anything reaches the cart.
	 *
	 * @since 1.0.0
	 *
	 * @param int $product_id Product ID.
	 * @param int $model_id   Model ID.
	 */
	public function price_for_model( int $product_id, int $model_id ): float {
		$product = $product_id > 0 ? wc_get_product( $product_id ) : false;
		$base    = ( $product instanceof \WC_Product ) ? (float) $product->get_price() : 0.0;

		return $base + $this->surcharge_for_model( $model_id );
	}

	/**
	 * Formatted total price for a product + model combination.
	 *
	 * @since 1.0.0
	 *
	 * @param int $product_id Product ID.
	 * @param int $model_id   Model ID.
	 * @return string HTML-safe formatted price.
	 */
	public function formatted_price_for_model( int $product_id, int $model_id ): string {
		return CaseCraft_AI_Helper::format_price( $this->price_for_model( $product_id, $model_id ) );
	}
}
