<?php
/**
 * CaseCraft AI order meta layer.
 *
 * Single owner of every order / order-item meta key the plugin uses,
 * plus the typed helpers to read and write them. All access goes through
 * WooCommerce CRUD objects ($order->update_meta_data(), $item->add_meta_data(),
 * $item->get_meta()), which makes every operation HPOS-safe by
 * construction — no direct postmeta or order-table SQL anywhere.
 *
 * Meta keys:
 *  - ITEM_META_DESIGN_ID   int     Design ID behind a line item.
 *  - ITEM_META_DESIGN_KEY  string  Public UUID of that design.
 *  - ORDER_META_DESIGN_IDS int[]   All design IDs on the order (fast
 *                                  order-level lookups for fulfillment).
 *
 * Underscore-prefixed keys stay hidden from WooCommerce's generic meta
 * rendering; the plugin controls exactly where designs surface (order
 * panel, customer order details, emails).
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only valid when loaded through the main plugin bootstrap.
defined( 'CASECRAFT_AI_VERSION' ) || exit;

/**
 * Class CaseCraft_AI_Order_Meta
 *
 * Static-only utility. Never instantiated.
 *
 * @since 1.0.0
 */
final class CaseCraft_AI_Order_Meta {

	/**
	 * Order item meta: design ID.
	 *
	 * @since 1.0.0
	 */
	public const ITEM_META_DESIGN_ID = '_casecraft_ai_design_id';

	/**
	 * Order item meta: public design key (UUID).
	 *
	 * @since 1.0.0
	 */
	public const ITEM_META_DESIGN_KEY = '_casecraft_ai_design_key';

	/**
	 * Order meta: all design IDs attached to the order.
	 *
	 * @since 1.0.0
	 */
	public const ORDER_META_DESIGN_IDS = '_casecraft_ai_design_ids';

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
	| Writing
	|----------------------------------------------------------------------
	*/

	/**
	 * Attaches a design to an order line item.
	 *
	 * Writes item meta only; the caller persists the order. Also extends
	 * the order-level design ID list.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order_Item_Product $item   Line item.
	 * @param \WC_Order              $order  Parent order.
	 * @param array<string, mixed>   $design Design row (id + design_key required).
	 */
	public function attach_to_item( \WC_Order_Item_Product $item, \WC_Order $order, array $design ): void {
		$design_id  = absint( $design['id'] ?? 0 );
		$design_key = sanitize_text_field( (string) ( $design['design_key'] ?? '' ) );

		if ( 0 >= $design_id || '' === $design_key ) {
			return;
		}

		$item->add_meta_data( self::ITEM_META_DESIGN_ID, $design_id, true );
		$item->add_meta_data( self::ITEM_META_DESIGN_KEY, $design_key, true );

		$existing   = self::get_order_design_ids( $order );
		$existing[] = $design_id;

		$order->update_meta_data( self::ORDER_META_DESIGN_IDS, array_values( array_unique( $existing ) ) );
	}

	/**
	 * Marks every design on an order as `ordered`.
	 *
	 * Called when an order reaches a paid status. Idempotent: designs
	 * already ordered are skipped. Also clears cart linkage so retention
	 * sweeps never treat ordered artwork as abandoned drafts.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order $order Order object.
	 * @return int Number of designs transitioned.
	 */
	public static function mark_designs_ordered( \WC_Order $order ): int {
		$design_ids = self::get_order_design_ids( $order );

		if ( array() === $design_ids ) {
			return 0;
		}

		$repository  = new CaseCraft_AI_Design_Repository();
		$transitioned = 0;

		foreach ( $design_ids as $design_id ) {
			$design = $repository->get( $design_id );

			if ( null === $design ) {
				continue;
			}

			if ( 'ordered' === $design['status'] ) {
				continue;
			}

			$result = $repository->update(
				$design_id,
				array(
					'status'        => 'ordered',
					'cart_item_key' => '',
				)
			);

			if ( ! is_wp_error( $result ) && $result ) {
				++$transitioned;
			}
		}

		if ( $transitioned > 0 ) {
			/**
			 * Fires after order designs were transitioned to `ordered`.
			 *
			 * @since 1.0.0
			 *
			 * @param int   $order_id   Order ID.
			 * @param int[] $design_ids Design IDs attached to the order.
			 */
			do_action( 'casecraft_ai_order_designs_marked', $order->get_id(), $design_ids );
		}

		return $transitioned;
	}

	/*
	|----------------------------------------------------------------------
	| Reading
	|----------------------------------------------------------------------
	*/

	/**
	 * Design ID behind a line item (0 = not customized).
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order_Item $item Order item.
	 */
	public static function get_item_design_id( \WC_Order_Item $item ): int {
		return absint( $item->get_meta( self::ITEM_META_DESIGN_ID, true ) );
	}

	/**
	 * Public design key behind a line item ('' = not customized).
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order_Item $item Order item.
	 */
	public static function get_item_design_key( \WC_Order_Item $item ): string {
		return (string) $item->get_meta( self::ITEM_META_DESIGN_KEY, true );
	}

	/**
	 * All design IDs attached to an order.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order $order Order object.
	 * @return int[]
	 */
	public static function get_order_design_ids( \WC_Order $order ): array {
		$raw = $order->get_meta( self::ORDER_META_DESIGN_IDS, true );

		if ( ! is_array( $raw ) ) {
			return array();
		}

		return array_values(
			array_filter(
				array_map( 'absint', $raw ),
				static fn ( int $id ): bool => $id > 0
			)
		);
	}

	/**
	 * Whether an order carries at least one CaseCraft design.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order $order Order object.
	 */
	public static function order_has_designs( \WC_Order $order ): bool {
		return array() !== self::get_order_design_ids( $order );
	}

	/**
	 * Full design row for a line item, when present.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order_Item $item Order item.
	 * @return array<string, mixed>|null
	 */
	public static function get_item_design( \WC_Order_Item $item ): ?array {
		$design_id = self::get_item_design_id( $item );

		if ( 0 >= $design_id ) {
			return null;
		}

		return ( new CaseCraft_AI_Design_Repository() )->get( $design_id );
	}
}
