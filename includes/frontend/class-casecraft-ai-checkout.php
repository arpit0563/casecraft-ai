<?php
/**
 * CaseCraft AI checkout pipeline.
 *
 * Carries customer designs from the cart into the order, tamper-proof:
 *
 *  - woocommerce_checkout_process            re-validates every CaseCraft
 *                                            item before an order may be
 *                                            placed (existence, ownership,
 *                                            model integrity) — errors here
 *                                            block checkout
 *  - woocommerce_checkout_create_order_line_item
 *                                            copies design ID + key onto
 *                                            the line item and extends the
 *                                            order-level design list (via
 *                                            CaseCraft_AI_Order_Meta)
 *  - woocommerce_checkout_order_processed    transitions attached designs
 *                                            to `ordered` and clears cart
 *                                            linkage immediately
 *
 * The block checkout uses the same order-creation pipeline, so all three
 * hooks fire identically there — no block-specific branch needed.
 *
 * Defense in depth: the WC Compat layer ALSO marks designs ordered on
 * paid status transitions, covering orders created outside checkout
 * (admin/manual orders, programmatic payments). Both paths are
 * idempotent.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only valid when loaded through the main plugin bootstrap.
defined( 'CASECRAFT_AI_VERSION' ) || exit;

/**
 * Class CaseCraft_AI_Checkout
 *
 * @since 1.0.0
 */
final class CaseCraft_AI_Checkout {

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
	 * Constructor: hooks the checkout pipeline.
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

		add_action( 'woocommerce_checkout_process', array( $this, 'validate_checkout_designs' ) );
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'attach_design_to_line_item' ), 20, 4 );
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'finalize_order_designs' ), 10, 2 );

		// Customer-facing design display on order-received + View Order.
		add_action( 'woocommerce_order_details_after_order_table', array( $this, 'render_order_designs' ), 10, 1 );
	}

	/**
	 * Renders the customer-facing design details block on order pages.
	 *
	 * Fires on both the order-received (thank you) page and My Account →
	 * View Order; renders nothing for orders without designs.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $order WC_Order (classic) or order object.
	 */
	public function render_order_designs( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		if ( ! CaseCraft_AI_Order_Meta::order_has_designs( $order ) ) {
			return;
		}

		CaseCraft_AI_Helper::get_template(
			'order/order-design-details.php',
			array( 'order' => $order )
		);
	}

	/*
	|----------------------------------------------------------------------
	| Validation
	|----------------------------------------------------------------------
	*/

	/**
	 * Blocks checkout when any CaseCraft item fails integrity checks.
	 *
	 * Items stay in the cart (visible for the customer to fix or remove);
	 * error notices alone prevent order placement.
	 *
	 * @since 1.0.0
	 */
	public function validate_checkout_designs(): void {
		$cart = function_exists( 'WC' ) && WC() instanceof \WooCommerce ? WC()->cart : null;

		if ( ! $cart instanceof \WC_Cart ) {
			return;
		}

		foreach ( $cart->get_cart() as $cart_item ) {
			$design_id = absint( $cart_item[ CaseCraft_AI_Pricing::CART_KEY_DESIGN_ID ] ?? 0 );

			if ( 0 >= $design_id ) {
				continue;
			}

			$design = $this->repository->get( $design_id );

			if ( null === $design ) {
				wc_add_notice(
					__( 'One of your customized items has a design that is no longer available. Please remove it from the cart.', 'casecraft-ai' ),
					'error'
				);

				continue;
			}

			$guest_token = (string) ( $cart_item['casecraft_ai_guest_token'] ?? '' );

			if ( ! $this->repository->user_can_access( $design, get_current_user_id(), $guest_token ) ) {
				wc_add_notice(
					__( 'One of your customized items could not be verified for this session. Please remove it from the cart and create the design again.', 'casecraft-ai' ),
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

	/*
	|----------------------------------------------------------------------
	| Order creation
	|----------------------------------------------------------------------
	*/

	/**
	 * Copies the design linkage onto the order line item.
	 *
	 * Ownership is re-verified here (not just at `checkout_process`)
	 * because order creation can be reached by flows that bypass the
	 * process hook.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order_Item_Product $item      Line item being created.
	 * @param string                 $item_key  Cart item key.
	 * @param array<string, mixed>   $values    Cart item data.
	 * @param \WC_Order              $order     Order under construction.
	 */
	public function attach_design_to_line_item( $item, string $item_key, array $values, $order ): void {
		if ( ! $item instanceof \WC_Order_Item_Product || ! $order instanceof \WC_Order ) {
			return;
		}

		$design_id = absint( $values[ CaseCraft_AI_Pricing::CART_KEY_DESIGN_ID ] ?? 0 );

		if ( 0 >= $design_id ) {
			return;
		}

		$design = $this->repository->get( $design_id );

		if ( null === $design ) {
			casecraft_ai()->log(
				sprintf( 'Checkout referenced missing design #%d on cart item %s; linkage skipped.', $design_id, $item_key ),
				'warning'
			);

			return;
		}

		$guest_token = (string) ( $values['casecraft_ai_guest_token'] ?? '' );

		if ( ! $this->repository->user_can_access( $design, get_current_user_id(), $guest_token ) ) {
			casecraft_ai()->log(
				sprintf( 'Checkout design #%d failed ownership verification; linkage skipped.', $design_id ),
				'warning'
			);

			return;
		}

		CaseCraft_AI_Order_Meta::attach_to_item( $item, $order, $design );
	}

	/**
	 * Transitions attached designs to `ordered` once the order exists.
	 *
	 * Placed orders (any payment state) protect their artwork from the
	 * retention sweep; cart linkage is cleared in the same pass. The WC
	 * Compat paid-status hook remains as idempotent coverage for orders
	 * created outside checkout.
	 *
	 * @since 1.0.0
	 *
	 * @param int   $order_id    Order ID.
	 * @param mixed $posted_data Posted checkout data (unused).
	 */
	public function finalize_order_designs( int $order_id, $posted_data = null ): void {
		$order = $order_id > 0 && function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;

		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		if ( ! CaseCraft_AI_Order_Meta::order_has_designs( $order ) ) {
			return;
		}

		CaseCraft_AI_Order_Meta::mark_designs_ordered( $order );
	}
}
