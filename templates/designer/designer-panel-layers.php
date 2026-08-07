<?php
/**
 * CaseCraft AI — designer layers panel.
 *
 * Layer management surface (spec: layer management, bring forward, send
 * backward). Rows are rendered by the layers module from the live canvas
 * stack — topmost layer first. A <template> row blueprint is provided so
 * the module clones instead of building HTML strings (XSS-safe by
 * construction: no innerHTML from data).
 *
 * Row anatomy:
 *   icon (type) · name · up · down · visibility · lock · delete
 *
 * Selection sync: clicking a row selects the object on canvas; selecting
 * on canvas highlights the row.
 *
 * Override: {theme}/casecraft-ai/designer/designer-panel-layers.php
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

defined( 'ABSPATH' ) || exit;
?>
<section
	class="casecraft-ai-panel"
	data-casecraft-panel="layers"
	role="tabpanel"
	aria-label="<?php esc_attr_e( 'Layers', 'casecraft-ai' ); ?>"
	hidden
>
	<div class="casecraft-ai-panel__heading-row">
		<h3 class="casecraft-ai-panel__heading"><?php esc_html_e( 'Layers', 'casecraft-ai' ); ?></h3>
		<span class="casecraft-ai-panel__count" data-casecraft-layer-count aria-live="polite">0</span>
	</div>

	<ul class="casecraft-ai-layer-list" data-casecraft-layer-list role="list" aria-label="<?php esc_attr_e( 'Design layers, topmost first', 'casecraft-ai' ); ?>"></ul>

	<p class="casecraft-ai-panel__empty" data-casecraft-layer-empty>
		<?php esc_html_e( 'No layers yet. Add an image or text to get started.', 'casecraft-ai' ); ?>
	</p>

	<p class="casecraft-ai-panel__tip">
		<?php esc_html_e( 'Tip: layers higher in this list appear in front. Use the arrows to reorder.', 'casecraft-ai' ); ?>
	</p>

	<!-- Row blueprint (cloned by the layers module) -->
	<template data-casecraft-layer-template>
		<li class="casecraft-ai-layer" data-casecraft-layer-id="" tabindex="0">
			<span class="casecraft-ai-layer__icon" data-casecraft-layer-icon aria-hidden="true"></span>
			<span class="casecraft-ai-layer__name" data-casecraft-layer-name></span>

			<span class="casecraft-ai-layer__actions">
				<button type="button" class="casecraft-ai-layer__btn" data-casecraft-layer-up title="<?php esc_attr_e( 'Bring Forward', 'casecraft-ai' ); ?>" aria-label="<?php esc_attr_e( 'Bring forward', 'casecraft-ai' ); ?>">
					<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m18 15-6-6-6 6"></path></svg>
				</button>
				<button type="button" class="casecraft-ai-layer__btn" data-casecraft-layer-down title="<?php esc_attr_e( 'Send Backward', 'casecraft-ai' ); ?>" aria-label="<?php esc_attr_e( 'Send backward', 'casecraft-ai' ); ?>">
					<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m6 9 6 6 6-6"></path></svg>
				</button>
				<button type="button" class="casecraft-ai-layer__btn" data-casecraft-layer-visibility aria-pressed="true" title="<?php esc_attr_e( 'Show / Hide', 'casecraft-ai' ); ?>" aria-label="<?php esc_attr_e( 'Toggle visibility', 'casecraft-ai' ); ?>">
					<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6-10-6-10-6Z"></path><circle cx="12" cy="12" r="2.5"></circle></svg>
				</button>
				<button type="button" class="casecraft-ai-layer__btn" data-casecraft-layer-lock aria-pressed="false" title="<?php esc_attr_e( 'Lock / Unlock', 'casecraft-ai' ); ?>" aria-label="<?php esc_attr_e( 'Toggle lock', 'casecraft-ai' ); ?>">
					<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"><rect x="5" y="11" width="14" height="9" rx="2"></rect><path d="M8 11V8a4 4 0 0 1 8 0v3"></path></svg>
				</button>
				<button type="button" class="casecraft-ai-layer__btn casecraft-ai-layer__btn--danger" data-casecraft-layer-delete title="<?php esc_attr_e( 'Delete Layer', 'casecraft-ai' ); ?>" aria-label="<?php esc_attr_e( 'Delete layer', 'casecraft-ai' ); ?>">
					<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M5 5l14 14M19 5 5 19"></path></svg>
				</button>
			</span>
		</li>
	</template>
</section>
