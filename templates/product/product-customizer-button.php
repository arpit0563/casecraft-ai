<?php
/**
 * CaseCraft AI — product page "Customize Your Case" CTA.
 *
 * Rendered directly above the add-to-cart button (hook:
 * woocommerce_before_add_to_cart_button) and inside the designer
 * shortcode surface. The product-page module listens for
 * [data-casecraft-open-designer] and boots the overlay.
 *
 * Available vars (via CaseCraft_AI_Helper::get_template):
 *   int    $product_id  Target product.
 *   string $label       Filterable button label (already passed through
 *                       the casecraft_ai_customize_button_label filter).
 *
 * Override: {theme}/casecraft-ai/product/product-customizer-button.php
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

defined( 'ABSPATH' ) || exit;

$casecraft_product_id = isset( $product_id ) ? (int) $product_id : 0;
$casecraft_label      = isset( $label ) && '' !== (string) $label ? (string) $label : __( 'Customize Your Case', 'casecraft-ai' );
?>
<div class="casecraft-ai-product-cta" data-casecraft-cta data-casecraft-product-id="<?php echo esc_attr( (string) $casecraft_product_id ); ?>">
	<button
		type="button"
		class="casecraft-ai-btn casecraft-ai-btn--accent casecraft-ai-product-cta__btn"
		data-casecraft-open-designer
	>
		<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
			<rect x="7" y="2.5" width="10" height="19" rx="2.5"></rect>
			<path d="M9.5 8.5c1-1.2 2-1.2 2.5 0s1.5 1.2 2.5 0"></path>
			<circle cx="10" cy="13" r="0.6" fill="currentColor" stroke="none"></circle>
			<circle cx="12" cy="15.5" r="0.6" fill="currentColor" stroke="none"></circle>
			<circle cx="14" cy="13" r="0.6" fill="currentColor" stroke="none"></circle>
		</svg>
		<span><?php echo esc_html( $casecraft_label ); ?></span>
	</button>
	<p class="casecraft-ai-product-cta__note">
		<?php esc_html_e( 'Add your photos and text — preview your design in real time.', 'casecraft-ai' ); ?>
	</p>
</div>
