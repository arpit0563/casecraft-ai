<?php
/**
 * CaseCraft AI order designs panel (admin).
 *
 * Shows the customer artwork attached to an order directly on the order
 * edit screen — both the classic `shop_order` screen and the HPOS
 * (custom order tables) screen — so fulfillment never leaves wp-admin
 * to hunt for print files.
 *
 * Per line item carrying a design the panel renders:
 *  - preview thumbnail,
 *  - design key + status,
 *  - resolved model name,
 *  - one-click print-ready PNG download (reusing the Designs screen's
 *    nonced download endpoint),
 *  - deep link into the Designs screen filtered by key.
 *
 * Order item meta keys are owned by CaseCraft_AI_Order_Meta; this panel
 * only reads them through the WooCommerce order/item CRUD objects, which
 * keeps it storage-agnostic (HPOS-safe by construction).
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only valid when loaded through the main plugin bootstrap.
defined( 'CASECRAFT_AI_VERSION' ) || exit;

/**
 * Class CaseCraft_AI_Admin_Orders
 *
 * @since 1.0.0
 */
final class CaseCraft_AI_Admin_Orders {

	/**
	 * Meta box identifier.
	 *
	 * @since 1.0.0
	 */
	private const META_BOX_ID = 'casecraft-ai-order-designs';

	/**
	 * Design repository for row lookups.
	 *
	 * @since 1.0.0
	 */
	private CaseCraft_AI_Design_Repository $designs;

	/**
	 * Model repository for model name resolution.
	 *
	 * @since 1.0.0
	 */
	private CaseCraft_AI_Model_Repository $models;

	/**
	 * Constructor: hooks meta-box registration.
	 *
	 * @since 1.0.0
	 *
	 * @param CaseCraft_AI_Design_Repository|null $designs Injectable for tests.
	 * @param CaseCraft_AI_Model_Repository|null  $models  Injectable for tests.
	 */
	public function __construct(
		?CaseCraft_AI_Design_Repository $designs = null,
		?CaseCraft_AI_Model_Repository $models = null
	) {
		$this->designs = $designs ?? new CaseCraft_AI_Design_Repository();
		$this->models  = $models ?? new CaseCraft_AI_Model_Repository();

		add_action( 'add_meta_boxes', array( $this, 'register_meta_box' ) );
	}

	/*
	|----------------------------------------------------------------------
	| Meta box registration (classic + HPOS)
	|----------------------------------------------------------------------
	*/

	/**
	 * Registers the panel on whichever order screen the store uses.
	 *
	 * @since 1.0.0
	 */
	public function register_meta_box(): void {
		add_meta_box(
			self::META_BOX_ID,
			__( 'CaseCraft AI Designs', 'casecraft-ai' ),
			array( $this, 'render_meta_box' ),
			$this->order_screen_id(),
			'normal',
			'high'
		);
	}

	/**
	 * Resolves the current order edit screen ID.
	 *
	 * HPOS stores use WooCommerce's own screen; classic stores use the
	 * shop_order post screen. Falling back to the classic ID keeps the
	 * panel registered even when the HPOS controller is unavailable.
	 *
	 * @since 1.0.0
	 */
	private function order_screen_id(): string {
		if ( $this->hpos_enabled() ) {
			return 'woocommerce_page_wc-orders';
		}

		return 'shop_order';
	}

	/**
	 * Whether the store runs High-Performance Order Storage.
	 *
	 * @since 1.0.0
	 */
	private function hpos_enabled(): bool {
		$controller = '\Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController';

		if ( ! class_exists( $controller ) || ! function_exists( 'wc_get_container' ) ) {
			return false;
		}

		try {
			return (bool) wc_get_container()->get( $controller )->custom_orders_table_usage_is_enabled();
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Container failures must never break the order screen.
			casecraft_ai()->log( 'HPOS detection failed: ' . $e->getMessage(), 'warning' );

			return false;
		}
	}

	/*
	|----------------------------------------------------------------------
	| Rendering
	|----------------------------------------------------------------------
	*/

	/**
	 * Renders the designs panel for an order.
	 *
	 * Classic screens pass a WP_Post; HPOS passes the order object.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $post_or_order WP_Post (classic) or WC_Order (HPOS).
	 */
	public function render_meta_box( $post_or_order ): void {
		$order = $this->resolve_order( $post_or_order );

		if ( null === $order ) {
			echo '<p>' . esc_html__( 'Order could not be loaded.', 'casecraft-ai' ) . '</p>';

			return;
		}

		$entries = $this->collect_design_entries( $order );

		if ( array() === $entries ) {
			echo '<p>' . esc_html__( 'This order contains no CaseCraft AI customized items.', 'casecraft-ai' ) . '</p>';

			return;
		}

		echo '<div class="casecraft-ai-order-designs">';

		foreach ( $entries as $entry ) {
			$this->render_entry( $entry );
		}

		echo '</div>';
	}

	/**
	 * Collects design entries from the order's line items.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order $order Order object.
	 * @return array<int, array<string, mixed>> Entries: item_name + design row.
	 */
	private function collect_design_entries( \WC_Order $order ): array {
		$entries = array();
		$seen    = array();

		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}

			$design_id = (int) $item->get_meta( CaseCraft_AI_Order_Meta::ITEM_META_DESIGN_ID, true );

			if ( 0 >= $design_id || isset( $seen[ $design_id ] ) ) {
				continue;
			}

			$design = $this->designs->get( $design_id );

			if ( null === $design ) {
				continue;
			}

			$seen[ $design_id ] = true;

			$entries[] = array(
				'item_name' => (string) $item->get_name(),
				'design'    => $design,
			);
		}

		return $entries;
	}

	/**
	 * Renders one design entry.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $entry Entry with item_name + design.
	 */
	private function render_entry( array $entry ): void {
		$design    = $entry['design'];
		$id        = (int) $design['id'];
		$preview   = '' !== $design['preview_path'] ? CaseCraft_AI_Storage::url_for_relative( $design['preview_path'] ) : '';
		$model     = (int) $design['model_id'] > 0 ? $this->models->get( (int) $design['model_id'] ) : null;

		$download_url = wp_nonce_url(
			add_query_arg(
				array(
					'action' => 'casecraft_ai_download_design',
					'design' => $id,
				),
				admin_url( 'admin-post.php' )
			),
			'casecraft_ai_download_design_' . $id
		);

		$designs_screen_url = add_query_arg(
			array(
				'page'       => 'casecraft-ai-designs',
				'design_key' => $design['design_key'],
			),
			self_admin_url( 'admin.php' )
		);

		?>
		<div class="casecraft-ai-order-design" style="display:flex;gap:16px;align-items:center;padding:10px 0;border-bottom:1px solid #f0f0f1;">
			<?php if ( $preview ) : ?>
				<a href="<?php echo esc_url( $preview ); ?>" target="_blank" rel="noopener">
					<img src="<?php echo esc_url( $preview ); ?>" alt="" width="64" height="64" style="object-fit:cover;border:1px solid #dcdcde;border-radius:4px;" />
				</a>
			<?php endif; ?>

			<div style="flex:1;min-width:0;">
				<strong><?php echo esc_html( (string) $entry['item_name'] ); ?></strong>
				<br />
				<code><?php echo esc_html( (string) $design['design_key'] ); ?></code>
				<?php if ( $model ) : ?>
					<span class="description"> — <?php echo esc_html( (string) $model['name'] ); ?></span>
				<?php endif; ?>
				<br />
				<span class="casecraft-ai-status casecraft-ai-status--<?php echo esc_attr( (string) $design['status'] ); ?>">
					<?php echo esc_html( ucfirst( (string) $design['status'] ) ); ?>
				</span>
			</div>

			<div>
				<a class="button button-primary" href="<?php echo esc_url( $download_url ); ?>">
					<?php '' !== $design['print_path'] ? esc_html_e( 'Download Print PNG', 'casecraft-ai' ) : esc_html_e( 'Download Preview PNG', 'casecraft-ai' ); ?>
				</a>
				<a class="button" href="<?php echo esc_url( $designs_screen_url ); ?>">
					<?php esc_html_e( 'Open in Designs', 'casecraft-ai' ); ?>
				</a>
			</div>
		</div>
		<?php
	}

	/*
	|----------------------------------------------------------------------
	| Internals
	|----------------------------------------------------------------------
	*/

	/**
	 * Normalizes the meta-box argument into a WC_Order.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $post_or_order WP_Post (classic) or WC_Order (HPOS).
	 */
	private function resolve_order( $post_or_order ): ?\WC_Order {
		if ( $post_or_order instanceof \WC_Order ) {
			return $post_or_order;
		}

		$post_id = is_object( $post_or_order ) && isset( $post_or_order->ID ) ? (int) $post_or_order->ID : 0;

		if ( 0 >= $post_id ) {
			return null;
		}

		$order = wc_get_order( $post_id );

		return ( $order instanceof \WC_Order ) ? $order : null;
	}
}
