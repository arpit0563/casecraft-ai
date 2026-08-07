<?php
/**
 * CaseCraft AI — cart/checkout line-item design card.
 *
 * Richer presentation of a customized line item than the filter-built
 * item-data strings, for surfaces that prefer template rendering
 * (block cart extensions, theme integrations, order previews).
 *
 * Available vars (via CaseCraft_AI_Helper::get_template):
 *   array       $design    Design row (required; renders nothing without it).
 *   array|null  $model     Model row for the brand/model line.
 *   string      $edit_url  Re-edit URL ('' hides the link).
 *
 * Override: {theme}/casecraft-ai/cart/cart-item-design.php
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

defined( 'ABSPATH' ) || exit;

if ( ! isset( $design ) || ! is_array( $design ) ) {
	return;
}

$casecraft_preview_url = '';

if ( ! empty( $design['preview_path'] ) && is_string( $design['preview_path'] ) ) {
	$casecraft_preview_url = CaseCraft_AI_Storage::url_for_relative( $design['preview_path'] );
}

$casecraft_model_line = '';

if ( isset( $model ) && is_array( $model ) && ! empty( $model['name'] ) ) {
	$casecraft_model_line = trim( ( (string) ( $model['brand_name'] ?? '' ) ) . ' ' . (string) $model['name'] );
}

$casecraft_edit_url   = isset( $edit_url ) && is_string( $edit_url ) ? $edit_url : '';
$casecraft_has_print  = ! empty( $design['print_path'] );
?>
<div class="casecraft-ai-cart-design">
	<?php if ( '' !== $casecraft_preview_url ) : ?>
		<a class="casecraft-ai-cart-design__thumb" href="<?php echo esc_url( $casecraft_preview_url ); ?>" target="_blank" rel="noopener">
			<img src="<?php echo esc_url( $casecraft_preview_url ); ?>" alt="<?php esc_attr_e( 'Custom design preview', 'casecraft-ai' ); ?>" loading="lazy" />
		</a>
	<?php endif; ?>

	<div class="casecraft-ai-cart-design__body">
		<strong class="casecraft-ai-cart-design__title"><?php esc_html_e( 'Custom Design', 'casecraft-ai' ); ?></strong>

		<?php if ( '' !== $casecraft_model_line ) : ?>
			<span class="casecraft-ai-cart-design__model"><?php echo esc_html( $casecraft_model_line ); ?></span>
		<?php endif; ?>

		<span class="casecraft-ai-cart-design__meta">
			<?php if ( $casecraft_has_print ) : ?>
				<span class="casecraft-ai-badge casecraft-ai-badge--success"><?php esc_html_e( 'Print-ready', 'casecraft-ai' ); ?></span>
			<?php else : ?>
				<span class="casecraft-ai-badge"><?php esc_html_e( 'Preview only', 'casecraft-ai' ); ?></span>
			<?php endif; ?>
		</span>

		<?php if ( '' !== $casecraft_edit_url ) : ?>
			<a class="casecraft-ai-cart-design__edit" href="<?php echo esc_url( $casecraft_edit_url ); ?>">
				<?php esc_html_e( 'Edit design', 'casecraft-ai' ); ?>
			</a>
		<?php endif; ?>
	</div>
</div>
