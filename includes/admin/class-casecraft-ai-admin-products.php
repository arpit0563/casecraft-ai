<?php
/**
 * CaseCraft AI WooCommerce product integration (admin).
 *
 * Adds a "CaseCraft AI" tab to the WooCommerce product data panel:
 *  - Enable-customizer toggle.
 *  - Optional model whitelist (multi-select grouped by brand).
 *
 * Values are stored as product meta using the canonical keys defined in
 * CaseCraft_AI_Helper, which the product page, cart, checkout and REST
 * catalog all read.
 *
 * Save hook: `woocommerce_process_product_meta` — fired by WooCommerce
 * after its own nonce and capability verification, so fields persist on
 * the classic product editor. (The block-based product editor requires
 * WooCommerce's Product Block Editor field API; classic meta boxes are
 * the stable extension surface this plugin targets.)
 *
 * Bonus: a compact "CaseCraft" column on the products list table.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only valid when loaded through the main plugin bootstrap.
defined( 'CASECRAFT_AI_VERSION' ) || exit;

/**
 * Class CaseCraft_AI_Admin_Products
 *
 * @since 1.0.0
 */
final class CaseCraft_AI_Admin_Products {

	/**
	 * Field names submitted by the product panel.
	 *
	 * @since 1.0.0
	 */
	private const FIELD_ENABLED = 'casecraft_ai_enabled';
	private const FIELD_MODELS  = 'casecraft_ai_allowed_models';

	/**
	 * Model repository for the whitelist select.
	 *
	 * @since 1.0.0
	 */
	private CaseCraft_AI_Model_Repository $models;

	/**
	 * Constructor: wires product-tab and list-table hooks.
	 *
	 * @since 1.0.0
	 *
	 * @param CaseCraft_AI_Model_Repository|null $models Injectable for tests.
	 */
	public function __construct( ?CaseCraft_AI_Model_Repository $models = null ) {
		$this->models = $models ?? new CaseCraft_AI_Model_Repository();

		// Product data tab.
		add_filter( 'woocommerce_product_data_tabs', array( $this, 'add_product_tab' ) );
		add_action( 'woocommerce_product_data_panels', array( $this, 'render_product_panel' ) );
		add_action( 'woocommerce_process_product_meta', array( $this, 'save_product_fields' ), 10, 1 );

		// Products list column.
		add_filter( 'manage_edit-product_columns', array( $this, 'add_products_column' ), 20, 1 );
		add_action( 'manage_product_posts_custom_column', array( $this, 'render_products_column' ), 10, 2 );
	}

	/*
	|----------------------------------------------------------------------
	| Product data tab
	|----------------------------------------------------------------------
	*/

	/**
	 * Registers the CaseCraft AI tab in the product data panel.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $tabs Existing tabs.
	 * @return array<string, mixed>
	 */
	public function add_product_tab( array $tabs ): array {
		$tabs['casecraft_ai'] = array(
			'label'    => __( 'CaseCraft AI', 'casecraft-ai' ),
			'target'   => 'casecraft_ai_product_data',
			'class'    => array( 'casecraft-ai-product-tab' ),
			'priority' => 21, // Right after Inventory.
		);

		return $tabs;
	}

	/**
	 * Renders the panel content.
	 *
	 * @since 1.0.0
	 */
	public function render_product_panel(): void {
		global $post;

		$product_id = $post ? (int) $post->ID : 0;
		$enabled    = CaseCraft_AI_Helper::is_product_customizable( $product_id );
		$allowed    = CaseCraft_AI_Helper::get_allowed_model_ids( $product_id );

		echo '<div id="casecraft_ai_product_data" class="panel woocommerce_options_panel">';

		wp_nonce_field( 'casecraft_ai_product_panel', 'casecraft_ai_product_nonce' );

		woocommerce_wp_checkbox(
			array(
				'id'          => self::FIELD_ENABLED,
				'name'        => self::FIELD_ENABLED,
				'value'       => $enabled ? 'yes' : 'no',
				'label'       => __( 'Enable phone case customizer', 'casecraft-ai' ),
				'description' => __( 'Show the CaseCraft AI designer on this product page.', 'casecraft-ai' ),
			)
		);

		$this->render_models_select( $allowed );

		printf(
			'<p class="form-field"><span class="description">%s</span></p>',
			esc_html__( 'Customers only see enabled models that have a mockup assigned. Manage the catalog under CaseCraft AI → Brands / Models / Mockups.', 'casecraft-ai' )
		);

		echo '</div>';
	}

	/**
	 * Renders the model whitelist multi-select grouped by brand.
	 *
	 * @since 1.0.0
	 *
	 * @param int[] $allowed Currently allowed model IDs.
	 */
	private function render_models_select( array $allowed ): void {
		$all_models = $this->models->get_all();

		// Group models under their brand for a readable select.
		$grouped = array();

		foreach ( $all_models as $model ) {
			$brand = '' !== $model['brand_name'] ? $model['brand_name'] : __( '(No brand)', 'casecraft-ai' );

			$grouped[ $brand ][] = $model;
		}

		?>
		<p class="form-field">
			<label for="<?php echo esc_attr( self::FIELD_MODELS ); ?>"><?php esc_html_e( 'Allowed phone models', 'casecraft-ai' ); ?></label>
			<select
				id="<?php echo esc_attr( self::FIELD_MODELS ); ?>"
				name="<?php echo esc_attr( self::FIELD_MODELS ); ?>[]"
				multiple="multiple"
				class="wc-enhanced-select casecraft-ai-models-select"
				data-placeholder="<?php esc_attr_e( 'All enabled models', 'casecraft-ai' ); ?>"
				style="width: 70%;"
			>
				<?php foreach ( $grouped as $brand => $models ) : ?>
					<optgroup label="<?php echo esc_attr( $brand ); ?>">
						<?php foreach ( $models as $model ) : ?>
							<option value="<?php echo esc_attr( (string) $model['id'] ); ?>" <?php selected( in_array( (int) $model['id'], $allowed, true ) ); ?>>
								<?php echo esc_html( $model['name'] . ( 1 === (int) $model['is_enabled'] ? '' : __( ' (disabled)', 'casecraft-ai' ) ) ); ?>
							</option>
						<?php endforeach; ?>
					</optgroup>
				<?php endforeach; ?>
			</select>
			<?php
			echo wc_help_tip( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wc_help_tip escapes internally.
				__( 'Optional whitelist. Leave empty to offer every enabled model. Disabled models are never offered regardless of this list.', 'casecraft-ai' )
			);
			?>
		</p>
		<?php
	}

	/*
	|----------------------------------------------------------------------
	| Saving
	|----------------------------------------------------------------------
	*/

	/**
	 * Persists the panel fields when a product is saved.
	 *
	 * WooCommerce verifies its save nonce and edit permissions before
	 * this hook fires; the extra capability check below is defense in
	 * depth for programmatic saves.
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id Product ID.
	 */
	public function save_product_fields( int $post_id ): void {
		if ( 0 >= $post_id || ! current_user_can( 'edit_product', $post_id ) ) {
			return;
		}

		if ( isset( $_POST['casecraft_ai_product_nonce'] ) && ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['casecraft_ai_product_nonce'] ) ), 'casecraft_ai_product_panel' ) ) {
			return;
		}

		$enabled = ! empty( $_POST[ self::FIELD_ENABLED ] ) ? 'yes' : '';

		update_post_meta( $post_id, CaseCraft_AI_Helper::META_PRODUCT_ENABLED, $enabled );

		$raw_models = isset( $_POST[ self::FIELD_MODELS ] ) && is_array( $_POST[ self::FIELD_MODELS ] )
			? wp_unslash( $_POST[ self::FIELD_MODELS ] ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized element-by-element below.
			: array();

		$model_ids = array_values(
			array_unique(
				array_filter(
					array_map( 'absint', $raw_models ),
					static fn ( int $model_id ): bool => $model_id > 0
				)
			)
		);

		update_post_meta( $post_id, CaseCraft_AI_Helper::META_PRODUCT_ALLOWED_MODELS, $model_ids );

		/**
		 * Fires after CaseCraft AI fields are saved on a product.
		 *
		 * @since 1.0.0
		 *
		 * @param int    $post_id   Product ID.
		 * @param bool   $enabled   Whether the customizer is enabled.
		 * @param int[]  $model_ids Whitelisted model IDs.
		 */
		do_action( 'casecraft_ai_product_fields_saved', $post_id, 'yes' === $enabled, $model_ids );
	}

	/*
	|----------------------------------------------------------------------
	| Products list column
	|----------------------------------------------------------------------
	*/

	/**
	 * Adds the CaseCraft column to the products list table.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, string> $columns Existing columns.
	 * @return array<string, string>
	 */
	public function add_products_column( array $columns ): array {
		$inserted = array();

		foreach ( $columns as $key => $label ) {
			$inserted[ $key ] = $label;

			if ( 'name' === $key ) {
				$inserted['casecraft_ai'] = __( 'CaseCraft', 'casecraft-ai' );
			}
		}

		return $inserted;
	}

	/**
	 * Renders the CaseCraft column cell.
	 *
	 * @since 1.0.0
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Product ID.
	 */
	public function render_products_column( string $column, int $post_id ): void {
		if ( 'casecraft_ai' !== $column ) {
			return;
		}

		if ( CaseCraft_AI_Helper::is_product_customizable( $post_id ) ) {
			printf(
				'<span class="dashicons dashicons-smartphone casecraft-ai-product-column-icon" style="color:#FF6A00;" title="%s" aria-hidden="true"></span><span class="screen-reader-text">%s</span>',
				esc_attr__( 'Phone case customizer enabled', 'casecraft-ai' ),
				esc_html__( 'Phone case customizer enabled', 'casecraft-ai' )
			);

			return;
		}

		echo '<span aria-hidden="true">&mdash;</span>';
	}
}
