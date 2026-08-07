<?php
/**
 * CaseCraft AI WooCommerce coordinator.
 *
 * Registered by the core loader in EVERY context (admin, frontend, REST,
 * cron) as soon as WooCommerce is ready — which makes it the correct
 * always-available home for context-neutral WooCommerce wiring:
 *
 *  1. Boots the pricing engine (cart totals recalculation).
 *  2. Transitions order designs to `ordered` when payment lands
 *     (order status → processing/completed, filterable).
 *  3. Owns the design-retention cron HANDLER (scheduling lives in the
 *     Admin bootstrap; the static runner is CaseCraft_AI_Admin::run_design_retention).
 *     Registering the handler here guarantees REST-spawned cron runs find
 *     the callback even when the admin layer never loads.
 *  4. Version probes for version-dependent behavior elsewhere.
 *
 * Cart & Checkout block compatibility was declared in the loader via
 * FeaturesUtil; the cart flows themselves rely on filter-based cart item
 * data that renders identically in classic and block contexts.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only valid when loaded through the main plugin bootstrap.
defined( 'CASECRAFT_AI_VERSION' ) || exit;

/**
 * Class CaseCraft_AI_WC_Compat
 *
 * @since 1.0.0
 */
final class CaseCraft_AI_WC_Compat {

	/**
	 * Pricing engine instance.
	 *
	 * @since 1.0.0
	 */
	private ?CaseCraft_AI_Pricing $pricing = null;

	/**
	 * Constructor: wires the WooCommerce layer.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		$this->pricing = new CaseCraft_AI_Pricing();

		add_action( 'woocommerce_order_status_changed', array( $this, 'on_order_status_changed' ), 10, 3 );

		// Retention cron handler (single owner — see class docblock).
		add_action( CaseCraft_AI_Deactivator::CRON_HOOKS[0], array( 'CaseCraft_AI_Admin', 'run_design_retention' ) );

		/**
		 * Fires after the WooCommerce coordinator is wired.
		 *
		 * @since 1.0.0
		 *
		 * @param CaseCraft_AI_WC_Compat $compat This instance.
		 */
		do_action( 'casecraft_ai_wc_compat_loaded', $this );
	}

	/*
	|----------------------------------------------------------------------
	| Order lifecycle
	|----------------------------------------------------------------------
	*/

	/**
	 * Marks order designs `ordered` once payment lands.
	 *
	 * Runs on every status change but acts only on transitions INTO a
	 * paid status, and only when the order actually carries designs.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $order_id   Order ID.
	 * @param string $old_status Previous status slug.
	 * @param string $new_status New status slug.
	 */
	public function on_order_status_changed( int $order_id, string $old_status, string $new_status ): void {
		if ( $old_status === $new_status || ! in_array( $new_status, $this->paid_statuses(), true ) ) {
			return;
		}

		$order = wc_get_order( $order_id );

		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		if ( ! CaseCraft_AI_Order_Meta::order_has_designs( $order ) ) {
			return;
		}

		CaseCraft_AI_Order_Meta::mark_designs_ordered( $order );
	}

	/**
	 * Order statuses considered paid for design transitions.
	 *
	 * @since 1.0.0
	 *
	 * @return string[]
	 */
	public function paid_statuses(): array {
		/**
		 * Filters the statuses that transition designs to `ordered`.
		 *
		 * @since 1.0.0
		 *
		 * @param string[] $statuses Status slugs.
		 */
		return (array) apply_filters( 'casecraft_ai_paid_statuses', array( 'processing', 'completed' ) );
	}

	/*
	|----------------------------------------------------------------------
	| Accessors & probes
	|----------------------------------------------------------------------
	*/

	/**
	 * The pricing engine, when booted.
	 *
	 * @since 1.0.0
	 */
	public function get_pricing(): ?CaseCraft_AI_Pricing {
		return $this->pricing;
	}

	/**
	 * Whether the running WooCommerce meets a minimum version.
	 *
	 * @since 1.0.0
	 *
	 * @param string $version Version to compare against.
	 */
	public static function is_wc_at_least( string $version ): bool {
		return defined( 'WC_VERSION' ) && version_compare( (string) WC_VERSION, $version, '>=' );
	}
}
