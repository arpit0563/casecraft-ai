<?php
/**
 * CaseCraft AI — designer text panel.
 *
 * Text layer creation + typography controls. All controls below the
 * "Add Text" button act on the SELECTED text layer; the text module
 * (casecraft-ai-text.js) enables/disables them with selection state and
 * syncs their values both ways.
 *
 *   - font family: select filled from CaseCraftAIConfig.fonts (Google
 *     Fonts); options carry the family name so previews render in-style
 *     once the stylesheet loads.
 *   - size slider + numeric readout.
 *   - color: curated swatches + native color input.
 *   - alignment: left / center / right.
 *   - curved text: toggle + radius slider (custom `cc` schema fields).
 *   - emoji: quick-insert strip + paste support note (native rendering).
 *
 * Override: {theme}/casecraft-ai/designer/designer-panel-text.php
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

defined( 'ABSPATH' ) || exit;
?>
<section
	class="casecraft-ai-panel"
	data-casecraft-panel="text"
	role="tabpanel"
	aria-label="<?php esc_attr_e( 'Text', 'casecraft-ai' ); ?>"
	hidden
>
	<button type="button" class="casecraft-ai-btn casecraft-ai-btn--primary casecraft-ai-panel__cta" data-casecraft-add-text>
		<?php esc_html_e( '+ Add Text', 'casecraft-ai' ); ?>
	</button>

	<!-- Typography controls (active on a selected text layer) -->
	<div class="casecraft-ai-text-controls" data-casecraft-text-controls>

		<!-- Font family -->
		<div class="casecraft-ai-control">
			<label class="casecraft-ai-control__label" for="casecraft-ai-font-family"><?php esc_html_e( 'Font', 'casecraft-ai' ); ?></label>
			<select id="casecraft-ai-font-family" class="casecraft-ai-control__select" data-casecraft-font-family>
				<option value=""><?php esc_html_e( 'Loading fonts…', 'casecraft-ai' ); ?></option>
			</select>
		</div>

		<!-- Font size -->
		<div class="casecraft-ai-control">
			<label class="casecraft-ai-control__label" for="casecraft-ai-font-size"><?php esc_html_e( 'Size', 'casecraft-ai' ); ?></label>
			<div class="casecraft-ai-control__slider-row">
				<input type="range" id="casecraft-ai-font-size" data-casecraft-font-size min="8" max="200" step="1" value="32" />
				<output class="casecraft-ai-control__output" data-casecraft-font-size-out for="casecraft-ai-font-size">32</output>
			</div>
		</div>

		<!-- Font color -->
		<div class="casecraft-ai-control">
			<span class="casecraft-ai-control__label"><?php esc_html_e( 'Color', 'casecraft-ai' ); ?></span>
			<div class="casecraft-ai-swatches" data-casecraft-swatches role="group" aria-label="<?php esc_attr_e( 'Text color', 'casecraft-ai' ); ?>">
				<button type="button" class="casecraft-ai-swatch" data-casecraft-color="#000000" style="background:#000000;" aria-label="<?php esc_attr_e( 'Black', 'casecraft-ai' ); ?>"></button>
				<button type="button" class="casecraft-ai-swatch" data-casecraft-color="#FFFFFF" style="background:#FFFFFF;" aria-label="<?php esc_attr_e( 'White', 'casecraft-ai' ); ?>"></button>
				<button type="button" class="casecraft-ai-swatch" data-casecraft-color="#FF6A00" style="background:#FF6A00;" aria-label="<?php esc_attr_e( 'Orange', 'casecraft-ai' ); ?>"></button>
				<button type="button" class="casecraft-ai-swatch" data-casecraft-color="#E11D48" style="background:#E11D48;" aria-label="<?php esc_attr_e( 'Red', 'casecraft-ai' ); ?>"></button>
				<button type="button" class="casecraft-ai-swatch" data-casecraft-color="#2563EB" style="background:#2563EB;" aria-label="<?php esc_attr_e( 'Blue', 'casecraft-ai' ); ?>"></button>
				<button type="button" class="casecraft-ai-swatch" data-casecraft-color="#16A34A" style="background:#16A34A;" aria-label="<?php esc_attr_e( 'Green', 'casecraft-ai' ); ?>"></button>
				<button type="button" class="casecraft-ai-swatch" data-casecraft-color="#FACC15" style="background:#FACC15;" aria-label="<?php esc_attr_e( 'Yellow', 'casecraft-ai' ); ?>"></button>
				<button type="button" class="casecraft-ai-swatch" data-casecraft-color="#9333EA" style="background:#9333EA;" aria-label="<?php esc_attr_e( 'Purple', 'casecraft-ai' ); ?>"></button>
				<label class="casecraft-ai-swatch casecraft-ai-swatch--custom" aria-label="<?php esc_attr_e( 'Custom color', 'casecraft-ai' ); ?>">
					<input type="color" data-casecraft-font-color value="#000000" />
				</label>
			</div>
		</div>

		<!-- Alignment -->
		<div class="casecraft-ai-control">
			<span class="casecraft-ai-control__label"><?php esc_html_e( 'Alignment', 'casecraft-ai' ); ?></span>
			<div class="casecraft-ai-segmented" role="group" aria-label="<?php esc_attr_e( 'Text alignment', 'casecraft-ai' ); ?>">
				<button type="button" class="casecraft-ai-segmented__btn" data-casecraft-align="left" aria-label="<?php esc_attr_e( 'Align left', 'casecraft-ai' ); ?>">
					<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M4 6h16M4 12h10M4 18h13"></path></svg>
				</button>
				<button type="button" class="casecraft-ai-segmented__btn is-active" data-casecraft-align="center" aria-label="<?php esc_attr_e( 'Align center', 'casecraft-ai' ); ?>">
					<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M4 6h16M7 12h10M5.5 18h13"></path></svg>
				</button>
				<button type="button" class="casecraft-ai-segmented__btn" data-casecraft-align="right" aria-label="<?php esc_attr_e( 'Align right', 'casecraft-ai' ); ?>">
					<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M4 6h16M10 12h10M7 18h13"></path></svg>
				</button>
			</div>
		</div>

		<!-- Curved text -->
		<div class="casecraft-ai-control">
			<label class="casecraft-ai-control__label casecraft-ai-control__label--inline" for="casecraft-ai-curved-toggle">
				<input type="checkbox" id="casecraft-ai-curved-toggle" data-casecraft-curved-toggle />
				<?php esc_html_e( 'Curved text', 'casecraft-ai' ); ?>
			</label>
			<div class="casecraft-ai-control__slider-row" data-casecraft-curve-row hidden>
				<label class="screen-reader-text" for="casecraft-ai-curve-radius"><?php esc_html_e( 'Curve radius', 'casecraft-ai' ); ?></label>
				<input type="range" id="casecraft-ai-curve-radius" data-casecraft-curve-radius min="40" max="600" step="5" value="180" />
				<output class="casecraft-ai-control__output" data-casecraft-curve-radius-out for="casecraft-ai-curve-radius">180</output>
			</div>
		</div>

		<!-- Emoji quick insert -->
		<div class="casecraft-ai-control">
			<span class="casecraft-ai-control__label"><?php esc_html_e( 'Emoji', 'casecraft-ai' ); ?></span>
			<div class="casecraft-ai-emoji-row" data-casecraft-emoji-row role="group" aria-label="<?php esc_attr_e( 'Insert emoji', 'casecraft-ai' ); ?>">
				<button type="button" class="casecraft-ai-emoji" data-casecraft-emoji="❤️">❤️</button>
				<button type="button" class="casecraft-ai-emoji" data-casecraft-emoji="⭐">⭐</button>
				<button type="button" class="casecraft-ai-emoji" data-casecraft-emoji="🔥">🔥</button>
				<button type="button" class="casecraft-ai-emoji" data-casecraft-emoji="✨">✨</button>
				<button type="button" class="casecraft-ai-emoji" data-casecraft-emoji="🌸">🌸</button>
				<button type="button" class="casecraft-ai-emoji" data-casecraft-emoji="🎉">🎉</button>
				<button type="button" class="casecraft-ai-emoji" data-casecraft-emoji="👑">👑</button>
				<button type="button" class="casecraft-ai-emoji" data-casecraft-emoji="😍">😍</button>
			</div>
			<p class="casecraft-ai-panel__tip"><?php esc_html_e( 'You can also type or paste any emoji directly into your text.', 'casecraft-ai' ); ?></p>
		</div>
	</div>
</section>
