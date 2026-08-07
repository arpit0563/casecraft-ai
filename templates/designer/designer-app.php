<?php
/**
 * CaseCraft AI — designer app shell (full-screen overlay).
 *
 * Rendered once per eligible page by CaseCraft_AI_Product_Page or the
 * designer shortcode. All behavior attaches via data attributes
 * (assets/js/designer/casecraft-ai-core.js boots from #casecraft-ai-designer);
 * this template contains zero logic.
 *
 * Available vars (via CaseCraft_AI_Helper::get_template):
 *   int $product_id  The product this designer session targets.
 *
 * Structure:
 *   backdrop → dialog → header (title + primary actions)
 *                     → body (sidebar panels + stage with toolbar/canvas)
 *                     → footer (price, save, add to cart, notes)
 *                     → toast region + loading overlay (aria-live)
 *
 * Override: {theme}/casecraft-ai/designer/designer-app.php
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

defined( 'ABSPATH' ) || exit;

$casecraft_product_id = isset( $product_id ) ? (int) $product_id : 0;
?>
<div
	id="casecraft-ai-designer"
	class="casecraft-ai-designer"
	role="dialog"
	aria-modal="true"
	aria-label="<?php esc_attr_e( 'Phone case designer', 'casecraft-ai' ); ?>"
	data-casecraft-designer
	data-casecraft-product-id="<?php echo esc_attr( (string) $casecraft_product_id ); ?>"
	hidden
>
	<div class="casecraft-ai-designer__backdrop" data-casecraft-close></div>

	<div class="casecraft-ai-designer__dialog">

		<!-- ============ Header ============ -->
		<header class="casecraft-ai-designer__header">
			<div class="casecraft-ai-designer__branding">
				<span class="casecraft-ai-designer__logo" aria-hidden="true">
					<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
						<rect x="7" y="2.5" width="10" height="19" rx="2.5"></rect>
						<line x1="10.5" y1="5.2" x2="13.5" y2="5.2"></line>
					</svg>
				</span>
				<h2 class="casecraft-ai-designer__title"><?php esc_html_e( 'Design Your Case', 'casecraft-ai' ); ?></h2>
			</div>

			<div class="casecraft-ai-designer__header-actions">
				<button type="button" class="casecraft-ai-designer__icon-btn" data-casecraft-undo title="<?php esc_attr_e( 'Undo', 'casecraft-ai' ); ?>" aria-label="<?php esc_attr_e( 'Undo', 'casecraft-ai' ); ?>" disabled>
					<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 14 4 9l5-5"></path><path d="M4 9h10a6 6 0 0 1 0 12h-3"></path></svg>
				</button>
				<button type="button" class="casecraft-ai-designer__icon-btn" data-casecraft-redo title="<?php esc_attr_e( 'Redo', 'casecraft-ai' ); ?>" aria-label="<?php esc_attr_e( 'Redo', 'casecraft-ai' ); ?>" disabled>
					<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m15 14 5-5-5-5"></path><path d="M20 9H10a6 6 0 0 0 0 12h3"></path></svg>
				</button>

				<button type="button" class="casecraft-ai-designer__icon-btn casecraft-ai-designer__close" data-casecraft-close title="<?php esc_attr_e( 'Close', 'casecraft-ai' ); ?>" aria-label="<?php esc_attr_e( 'Close designer', 'casecraft-ai' ); ?>">
					<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><line x1="5" y1="5" x2="19" y2="19"></line><line x1="19" y1="5" x2="5" y2="19"></line></svg>
				</button>
			</div>
		</header>

		<!-- ============ Body ============ -->
		<div class="casecraft-ai-designer__body">

			<!-- Sidebar: panel tabs + panels -->
			<aside class="casecraft-ai-designer__sidebar">
				<nav class="casecraft-ai-designer__tabs" role="tablist" aria-label="<?php esc_attr_e( 'Designer panels', 'casecraft-ai' ); ?>">
					<button type="button" class="casecraft-ai-designer__tab is-active" role="tab" aria-selected="true" data-casecraft-tab="device">
						<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="7" y="2.5" width="10" height="19" rx="2.5"></rect></svg>
						<span><?php esc_html_e( 'Device', 'casecraft-ai' ); ?></span>
					</button>
					<button type="button" class="casecraft-ai-designer__tab" role="tab" aria-selected="false" data-casecraft-tab="images">
						<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="3" y="3" width="18" height="18" rx="2"></rect><circle cx="9" cy="9" r="2"></circle><path d="m21 15-4.5-4.5L7 20"></path></svg>
						<span><?php esc_html_e( 'Images', 'casecraft-ai' ); ?></span>
					</button>
					<button type="button" class="casecraft-ai-designer__tab" role="tab" aria-selected="false" data-casecraft-tab="text">
						<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M5 5h14M12 5v14"></path></svg>
						<span><?php esc_html_e( 'Text', 'casecraft-ai' ); ?></span>
					</button>
					<button type="button" class="casecraft-ai-designer__tab" role="tab" aria-selected="false" data-casecraft-tab="layers">
						<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"><path d="m12 3 9 5-9 5-9-5 9-5Z"></path><path d="m3 13 9 5 9-5"></path></svg>
						<span><?php esc_html_e( 'Layers', 'casecraft-ai' ); ?></span>
					</button>
				</nav>

				<div class="casecraft-ai-designer__panels">
					<?php CaseCraft_AI_Helper::get_template( 'designer/designer-panel-device.php', array( 'product_id' => $casecraft_product_id ) ); ?>
					<?php CaseCraft_AI_Helper::get_template( 'designer/designer-panel-images.php', array( 'product_id' => $casecraft_product_id ) ); ?>
					<?php CaseCraft_AI_Helper::get_template( 'designer/designer-panel-text.php', array( 'product_id' => $casecraft_product_id ) ); ?>
					<?php CaseCraft_AI_Helper::get_template( 'designer/designer-panel-layers.php', array( 'product_id' => $casecraft_product_id ) ); ?>
				</div>
			</aside>

			<!-- Stage: toolbar + canvas -->
			<main class="casecraft-ai-designer__stage">
				<?php CaseCraft_AI_Helper::get_template( 'designer/designer-toolbar.php', array( 'product_id' => $casecraft_product_id ) ); ?>
				<?php CaseCraft_AI_Helper::get_template( 'designer/designer-canvas.php', array( 'product_id' => $casecraft_product_id ) ); ?>
			</main>
		</div>

		<!-- ============ Footer ============ -->
		<footer class="casecraft-ai-designer__footer">
			<div class="casecraft-ai-designer__footer-info">
				<span class="casecraft-ai-designer__price" data-casecraft-price aria-live="polite"></span>
				<span class="casecraft-ai-designer__note"><?php esc_html_e( 'Artwork outside the print area may be trimmed.', 'casecraft-ai' ); ?></span>
			</div>

			<div class="casecraft-ai-designer__footer-actions">
				<button type="button" class="casecraft-ai-btn casecraft-ai-btn--ghost" data-casecraft-save-for-later hidden>
					<?php esc_html_e( 'Save Design', 'casecraft-ai' ); ?>
				</button>
				<button type="button" class="casecraft-ai-btn casecraft-ai-btn--primary" data-casecraft-add-to-cart disabled>
					<?php esc_html_e( 'Add to Cart', 'casecraft-ai' ); ?>
				</button>
			</div>
		</footer>
	</div>

	<!-- Toast notifications (JS-managed) -->
	<div class="casecraft-ai-designer__toasts" data-casecraft-toasts aria-live="polite" aria-atomic="false"></div>

	<!-- Loading overlay (JS-managed) -->
	<div class="casecraft-ai-designer__loading" data-casecraft-loading hidden>
		<span class="casecraft-ai-designer__spinner" aria-hidden="true"></span>
		<span class="casecraft-ai-designer__loading-text"><?php esc_html_e( 'Working…', 'casecraft-ai' ); ?></span>
	</div>
</div>
