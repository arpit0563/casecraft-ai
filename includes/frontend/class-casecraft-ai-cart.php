<?php
/**
 * CaseCraft AI cart integration.
 *
 * Makes customized line items first-class citizens in the cart, classic
 * and block alike (every hook used here feeds both surfaces):
 *
 *  - woocommerce_get_item_data         design summary rows (model,
 *                                      preview + edit-design links)
 *  - woocommerce_cart_item_thumbnail   preview PNG replaces the product
 *                                      thumbnail for customized items
 *  - woocommerce_check_cart_items      integrity validation: designs
 *                                      still exist, still owned, model
 *                                      still usable — broken items are
 *                                      removed or block checkout
 *  - woocommerce_cart_item_removed     clears the design ↔ cart linkage
 *                                      so retention and re-edit flows
 *                                      never chase dead references
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only valid when loaded through the main plugin bootstrap.
defined( 'CASECRAFT_AI_VERSION' ) || exit;

/**
 * Class CaseCraft_AI_Cart
 *
 * @since 1.0.0
 */
final class CaseCraft_AI_Cart {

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
	 * Constructor: hooks cart integration.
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

		add_filter( 'woocommerce_get_item_data', array( $this, 'render_item_data' ), 10, 2 );
		add_filter( 'woocommerce_cart_item_thumbnail', array( $this, 'filter_item_thumbnail' ), 10, 3 );
		add_action( 'woocommerce_check_cart_items', array( $this, 'validate_cart_items' ) );
		add_action( 'woocommerce_cart_item_removed', array( $this, 'on_item_removed' ), 10, 2 );
	}

	/*
	|----------------------------------------------------------------------
	| Line item display
	|----------------------------------------------------------------------
	*/

	/**
	 * Adds design summary rows to a customized line item.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, array<string, mixed>> $item_data  Existing item data.
	 * @param array<string, mixed>             $cart_item  Cart item.
	 * @return array<int, array<string, mixed>>
	 */
	public function render_item_data( array $item_data, array $cart_item ): array {
		$design = $this->item_design( $cart_item );

		if ( null === $design ) {
			return $item_data;
		}

		$model = (int) $design['model_id'] > 0 ? $this->models->get( (int) $design['model_id'] ) : null;

		if ( $model ) {
			$item_data[] = array(
				'key'   => __( 'Phone Model', 'casecraft-ai' ),
				'value' => trim( ( $model['brand_name'] ?? '' ) . ' ' . $model['name'] ),
			);
		}

		$parts = array();

		if ( '' !== $design['preview_path'] ) {
			$preview_url = CaseCraft_AI_Storage::url_for_relative( $design['preview_path'] );

			if ( '' !== $preview_url ) {
				$parts[] = sprintf(
					'<a href="%1$s" target="_blank" rel="noopener">%2$s</a>',
					esc_url( $preview_url ),
					esc_html__( 'View preview', 'casecraft-ai' )
				);
			}
		}

		$edit_url = $this->edit_design_url( $cart_item, $design );

		if ( '' !== $edit_url ) {
			$parts[] = sprintf(
				'<a href="%1$s">%2$s</a>',
				esc_url( $edit_url ),
				esc_html__( 'Edit design', 'casecraft-ai' )
			);
		}

		if ( array() !== $parts ) {
			$item_data[] = array(
				'key'     => __( 'Custom Design', 'casecraft-ai' ),
				'display' => implode( ' &middot; ', $parts ),
			);
		}

		return $item_data;
	}

	/**
	 * Swaps the line-item thumbnail for the design preview.
	 *
	 * @since 1.0.0
	 *
	 * @param string               $thumbnail     Existing thumbnail HTML.
	 * @param array<string, mixed> $cart_item     Cart item.
	 * @param string               $cart_item_key Cart item key.
	 * @return string
	 */
	public function filter_item_thumbnail( string $thumbnail, array $cart_item, string $cart_item_key ): string {
		$design = $this->item_design( $cart_item );

		if ( null === $design || '' === $design['preview_path'] ) {
			return $thumbnail;
		}

		$preview_url = CaseCraft_AI_Storage::url_for_relative( $design['preview_path'] );

		if ( '' === $preview_url ) {
			return $thumbnail;
		}

		return sprintf(
			'<img src="%1$s" alt="%2$s" class="casecraft-ai-cart-thumbnail" loading="lazy" />',
			esc_url( $preview_url ),
			esc_attr__( 'Custom design preview', 'casecraft-ai' )
		);
	}

	/*
	|----------------------------------------------------------------------
	| Validation
	|----------------------------------------------------------------------
	*/

	/**
	 * Validates all CaseCraft items in the cart.
	 *
	 * Runs on cart and checkout. Missing or unowned designs are removed
	 * with an explanatory notice; designs whose model vanished keep the
	 * item but raise an error, which blocks checkout until resolved.
	 *
	 * @since 1.0.0
	 */
	public function validate_cart_items(): void {
		$cart = function_exists( 'WC' ) && WC() instanceof \WooCommerce ? WC()->cart : null;

		if ( ! $cart instanceof \WC_Cart ) {
			return;
		}

		foreach ( $cart->get_cart() as $cart_item_key => $cart_item ) {
			$design_id = absint( $cart_item[ CaseCraft_AI_Pricing::CART_KEY_DESIGN_ID ] ?? 0 );

			if ( 0 >= $design_id ) {
				continue;
			}

			$design = $this->repository->get( $design_id );

			if ( null === $design ) {
				$cart->remove_cart_item( (string) $cart_item_key );

				wc_add_notice(
					__( 'A customized item was removed from your cart because its design is no longer available.', 'casecraft-ai' ),
					'error'
				);

				continue;
			}

			$guest_token = (string) ( $cart_item['casecraft_ai_guest_token'] ?? '' );

			if ( ! $this->repository->user_can_access( $design, get_current_user_id(), $guest_token ) ) {
				$cart->remove_cart_item( (string) $cart_item_key );

				wc_add_notice(
					__( 'A customized item was removed from your cart because its design could not be verified for this session.', 'casecraft-ai' ),
					'error'
				);

				continue;
			}

			$model = (int) $design['model_id'] > 0 ? $this->models->get( (int) $design['model_id'] ) : null;

			if ( null === $model ) {
				wc_add_notice(
					__( 'One of your customized items references a phone model that is no longer available. Please remove it or edit the design.', 'casecraft-ai' ),
					'error'
				);
			}
		}
	}

	/**
	 * Clears design ↔ cart linkage when an item is removed.
	 *
	 * @since 1.0.0
	 *
	 * @param string             $cart_item_key Removed item key.
	 * @param array<string,mixed> $cart_item    Removed item data.
	 */
	public function on_item_removed( string $cart_item_key, $cart_item ): void {
		if ( ! is_array( $cart_item ) ) {
			return;
		}

		$design_id = absint( $cart_item[ CaseCraft_AI_Pricing::CART_KEY_DESIGN_ID ] ?? 0 );

		if ( 0 >= $design_id ) {
			return;
		}

		$design = $this->repository->get( $design_id );

		if ( null === $design ) {
			return;
		}

		// Only clear when this cart item still owns the linkage — the
		// same design may legitimately sit in another line item.
		if ( hash_equals( (string) $design['cart_item_key'], $cart_item_key ) ) {
			$this->repository->update( $design_id, array( 'cart_item_key' => '' ) );
		}
	}

	/*
	|----------------------------------------------------------------------
	| Internals
	|----------------------------------------------------------------------
	*/

	/**
	 * Loads the design behind a cart item (memo-free; repository reads are
	 * cheap and cart loops are small).
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $cart_item Cart item.
	 * @return array<string, mixed>|null
	 */
	private function item_design( array $cart_item ): ?array {
		$design_id = absint( $cart_item[ CaseCraft_AI_Pricing::CART_KEY_DESIGN_ID ] ?? 0 );

		if ( 0 >= $design_id ) {
			return null;
		}

		return $this->repository->get( $design_id );
	}

	/**
	 * Builds the re-edit URL: the product page with design + cart item
	 * hints, which the designer script interprets to reopen the saved
	 * design and update the existing cart line instead of adding a new one.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $cart_item Cart item.
	 * @param array<string, mixed> $design    Design row.
	 */
	private function edit_design_url( array $cart_item, array $design ): string {
		$product = isset( $cart_item['data'] ) && $cart_item['data'] instanceof \WC_Product
			? $cart_item['data']
			: null;

		if ( null === $product ) {
			return '';
		}

		$permalink = (string) $product->get_permalink();

		if ( '' === $permalink ) {
			return '';
		}

		return add_query_arg(
			array(
				'casecraft_design'    => rawurlencode( (string) $design['design_key'] ),
				'casecraft_cart_item' => rawurlencode( (string) ( $cart_item['key'] ?? '' ) ),
			),
			$permalink
		);
	}
}
