<?php
/**
 * CaseCraft AI — order design details (customer-facing).
 *
 * Read-only presentation of the custom artwork attached to an order, for
 * the order-received page and My Account → View Order. Deliberately
 * customer-safe: previews, model names and status only — no storage
 * paths, no download links, no internal IDs.
 *
 * Available vars (via CaseCraft_AI_Helper::get_template):
 *   WC_Order $order  The order being displayed (required).
 *
 * Reads flow through the established layers (Order Meta helper +
 * repositories); the template itself holds no SQL and no business rules.
 *
 * Override: {theme}/casecraft-ai/order/order-design-details.php
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

defined( 'ABSPATH' ) || exit;

if ( ! isset( $order ) || ! $order instanceof WC_Order ) {
	return;
}

$casecraft_entries = array();

foreach ( $order->get_items( 'line_item' ) as $casecraft_item ) {
	if ( ! $casecraft_item instanceof WC_Order_Item_Product ) {
		continue;
	}

	$casecraft_design_id = CaseCraft_AI_Order_Meta::get_item_design_id( $casecraft_item );

	if ( 0 >= $casecraft_design_id ) {
		continue;
	}

	$casecraft_design = ( new CaseCraft_AI_Design_Repository() )->get( $casecraft_design_id );

	if ( null === $casecraft_design ) {
		continue;
	}

	$casecraft_entries[] = array(
		'item_name' => (string) $casecraft_item->get_name(),
		'design'    => $casecraft_design,
	);
}

if ( array() === $casecraft_entries ) {
	return;
}

$casecraft_models = new CaseCraft_AI_Model_Repository();
?>
<section class="casecraft-ai-order-designs">
	<h2 class="casecraft-ai-order-designs__title"><?php esc_html_e( 'Your Custom Designs', 'casecraft-ai' ); ?></h2>

	<div class="casecraft-ai-order-designs__grid">
		<?php foreach ( $casecraft_entries as $casecraft_entry ) : ?>
			<?php
			$casecraft_design      = $casecraft_entry['design'];
			$casecraft_preview_url = '' !== $casecraft_design['preview_path']
				? CaseCraft_AI_Storage::url_for_relative( $casecraft_design['preview_path'] )
				: '';
			$casecraft_model       = (int) $casecraft_design['model_id'] > 0
				? $casecraft_models->get( (int) $casecraft_design['model_id'] )
				: null;
			?>
			<article class="casecraft-ai-order-design">
				<?php if ( '' !== $casecraft_preview_url ) : ?>
					<a class="casecraft-ai-order-design__thumb" href="<?php echo esc_url( $casecraft_preview_url ); ?>" target="_blank" rel="noopener">
						<img src="<?php echo esc_url( $casecraft_preview_url ); ?>" alt="<?php esc_attr_e( 'Custom design preview', 'casecraft-ai' ); ?>" loading="lazy" />
					</a>
				<?php endif; ?>

				<div class="casecraft-ai-order-design__body">
					<strong><?php echo esc_html( $casecraft_entry['item_name'] ); ?></strong>

					<?php if ( $casecraft_model ) : ?>
						<span class="casecraft-ai-order-design__model">
							<?php echo esc_html( trim( ( (string) $casecraft_model['brand_name'] ) . ' ' . ( (string) $casecraft_model['name'] ) ) ); ?>
						</span>
					<?php endif; ?>

					<span class="casecraft-ai-badge casecraft-ai-badge--success"><?php esc_html_e( 'Added to your order', 'casecraft-ai' ); ?></span>
				</div>
			</article>
		<?php endforeach; ?>
	</div>

	<p class="casecraft-ai-order-designs__note">
		<?php esc_html_e( 'Your artwork will be printed exactly as previewed here.', 'casecraft-ai' ); ?>
	</p>
</section>
