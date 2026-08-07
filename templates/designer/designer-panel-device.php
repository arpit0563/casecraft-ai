<?php
/**
 * CaseCraft AI — designer device panel (brand → model).
 *
 * Pure container markup. The device module renders the actual options
 * from the inline catalog (CaseCraftAIConfig.catalog):
 *
 *   - brand buttons (logo + name) into [data-casecraft-brand-list]
 *   - that brand's models (name + surcharge) into [data-casecraft-model-list]
 *
 * Selection events bubble through the app bus; the canvas module reacts
 * by swapping the mockup + print area, and the footer price updates.
 *
 * This is the default-active panel (matches the shell's active tab).
 *
 * Override: {theme}/casecraft-ai/designer/designer-panel-device.php
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

defined( 'ABSPATH' ) || exit;
?>
<section
	class="casecraft-ai-panel is-active"
	data-casecraft-panel="device"
	role="tabpanel"
	aria-label="<?php esc_attr_e( 'Choose your device', 'casecraft-ai' ); ?>"
>
	<!-- Current selection summary -->
	<div class="casecraft-ai-panel__summary" data-casecraft-device-summary hidden>
		<span class="casecraft-ai-panel__summary-label"><?php esc_html_e( 'Selected device', 'casecraft-ai' ); ?></span>
		<strong class="casecraft-ai-panel__summary-value" data-casecraft-device-name>&mdash;</strong>
		<button type="button" class="casecraft-ai-btn casecraft-ai-btn--text" data-casecraft-device-change>
			<?php esc_html_e( 'Change', 'casecraft-ai' ); ?>
		</button>
	</div>

	<!-- Step 1: brands -->
	<div class="casecraft-ai-panel__step" data-casecraft-device-step-brands>
		<h3 class="casecraft-ai-panel__heading"><?php esc_html_e( 'Brand', 'casecraft-ai' ); ?></h3>

		<div class="casecraft-ai-brand-grid" data-casecraft-brand-list role="listbox" aria-label="<?php esc_attr_e( 'Phone brands', 'casecraft-ai' ); ?>">
			<p class="casecraft-ai-panel__loading"><?php esc_html_e( 'Loading brands…', 'casecraft-ai' ); ?></p>
		</div>

		<p class="casecraft-ai-panel__empty" data-casecraft-brand-empty hidden>
			<?php esc_html_e( 'No phone brands are available yet.', 'casecraft-ai' ); ?>
		</p>
	</div>

	<!-- Step 2: models (revealed after a brand is picked) -->
	<div class="casecraft-ai-panel__step" data-casecraft-device-step-models hidden>
		<div class="casecraft-ai-panel__heading-row">
			<h3 class="casecraft-ai-panel__heading"><?php esc_html_e( 'Model', 'casecraft-ai' ); ?></h3>
			<button type="button" class="casecraft-ai-btn casecraft-ai-btn--text" data-casecraft-device-back>
				<?php esc_html_e( '← Brands', 'casecraft-ai' ); ?>
			</button>
		</div>

		<div class="casecraft-ai-panel__search">
			<label class="screen-reader-text" for="casecraft-ai-model-search"><?php esc_html_e( 'Search models', 'casecraft-ai' ); ?></label>
			<input
				type="search"
				id="casecraft-ai-model-search"
				data-casecraft-model-search
				placeholder="<?php esc_attr_e( 'Search models…', 'casecraft-ai' ); ?>"
				autocomplete="off"
			/>
		</div>

		<div class="casecraft-ai-model-list" data-casecraft-model-list role="listbox" aria-label="<?php esc_attr_e( 'Phone models', 'casecraft-ai' ); ?>">
			<p class="casecraft-ai-panel__loading"><?php esc_html_e( 'Loading models…', 'casecraft-ai' ); ?></p>
		</div>

		<p class="casecraft-ai-panel__empty" data-casecraft-model-empty hidden>
			<?php esc_html_e( 'No matching models found.', 'casecraft-ai' ); ?>
		</p>
	</div>
</section>
