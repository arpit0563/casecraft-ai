<?php
/**
 * CaseCraft AI — designer canvas stage.
 *
 * The visual heart of the designer. Layered stack (bottom → top):
 *
 *   1. mockup underlay   <img data-casecraft-mockup>    case render
 *   2. Fabric host       <canvas data-casecraft-canvas> artwork layers
 *   3. print-area frame  <div data-casecraft-print-area> dashed guide
 *
 * The canvas module (casecraft-ai-canvas.js) sizes the Fabric surface to
 * the mockup, positions the printable clip, and keeps the stack aligned
 * on resize. Until a device model is selected, an empty-state prompt
 * covers the stack.
 *
 * The hidden file input at the bottom serves BOTH the toolbar Upload
 * button and the Images panel dropzone (multiple images per spec).
 *
 * Override: {theme}/casecraft-ai/designer/designer-canvas.php
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="casecraft-ai-canvas-area">

	<div class="casecraft-ai-canvas-stage" data-casecraft-stage>

		<div class="casecraft-ai-canvas-stack" data-casecraft-stack>
			<!-- 1: case mockup underlay -->
			<img
				class="casecraft-ai-canvas-mockup"
				data-casecraft-mockup
				src=""
				alt=""
				draggable="false"
				hidden
			/>

			<!-- 2: Fabric.js artwork surface -->
			<div class="casecraft-ai-canvas-host" data-casecraft-canvas-host>
				<canvas
					data-casecraft-canvas
					aria-label="<?php esc_attr_e( 'Design canvas', 'casecraft-ai' ); ?>"
					role="application"
				></canvas>
			</div>

			<!-- 3: printable area guide (positioned by JS) -->
			<div
				class="casecraft-ai-canvas-print-area"
				data-casecraft-print-area
				aria-hidden="true"
				hidden
			>
				<span class="casecraft-ai-canvas-print-area__label"><?php esc_html_e( 'Print area', 'casecraft-ai' ); ?></span>
			</div>
		</div>

		<!-- Empty state: no device selected yet -->
		<div class="casecraft-ai-canvas-empty" data-casecraft-canvas-empty>
			<svg viewBox="0 0 24 24" width="40" height="40" fill="none" stroke="currentColor" stroke-width="1.4" aria-hidden="true">
				<rect x="7" y="2.5" width="10" height="19" rx="2.5"></rect>
				<line x1="10.5" y1="5.2" x2="13.5" y2="5.2"></line>
			</svg>
			<p><?php esc_html_e( 'Choose your phone brand and model to begin.', 'casecraft-ai' ); ?></p>
		</div>
	</div>

	<p class="casecraft-ai-canvas-hint">
		<?php esc_html_e( 'Drag to move · pinch or scroll to zoom · two fingers to rotate', 'casecraft-ai' ); ?>
	</p>

	<!-- Shared upload input: toolbar button + images panel + drag & drop -->
	<input
		type="file"
		class="casecraft-ai-canvas-file"
		data-casecraft-file-input
		accept="image/png,image/jpeg,image/webp"
		multiple
		tabindex="-1"
		aria-hidden="true"
		hidden
	/>
</div>
