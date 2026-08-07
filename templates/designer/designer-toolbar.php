<?php
/**
 * CaseCraft AI — designer toolbar.
 *
 * Every tool is a button with a `data-casecraft-tool` hook; the toolbar
 * module (assets/js/designer/casecraft-ai-toolbar.js) binds commands and
 * manages enabled/disabled state:
 *
 *   data-casecraft-needs-selection  enabled only with an active object
 *   data-casecraft-needs-image      enabled only with an image object
 *
 * Tools covered: select/move, upload, duplicate, delete, snap-to-center,
 * rotate (±90°), flip H/V, zoom in/out + reset view, crop, bring forward
 * / send backward. Resize happens via Fabric selection handles; the
 * select tool is its explicit entry point.
 *
 * Override: {theme}/casecraft-ai/designer/designer-toolbar.php
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="casecraft-ai-toolbar" role="toolbar" aria-label="<?php esc_attr_e( 'Design tools', 'casecraft-ai' ); ?>">

	<!-- Interaction -->
	<div class="casecraft-ai-toolbar__group">
		<button type="button" class="casecraft-ai-toolbar__btn is-active" data-casecraft-tool="select" title="<?php esc_attr_e( 'Select & Move', 'casecraft-ai' ); ?>" aria-label="<?php esc_attr_e( 'Select and move', 'casecraft-ai' ); ?>" aria-pressed="true">
			<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M5 3l14 8-6.5 1.5L9 19 5 3Z"></path></svg>
		</button>

		<button type="button" class="casecraft-ai-toolbar__btn" data-casecraft-tool="upload" title="<?php esc_attr_e( 'Upload Image', 'casecraft-ai' ); ?>" aria-label="<?php esc_attr_e( 'Upload image', 'casecraft-ai' ); ?>">
			<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 16V4"></path><path d="m6 10 6-6 6 6"></path><path d="M4 20h16"></path></svg>
		</button>
	</div>

	<span class="casecraft-ai-toolbar__divider" aria-hidden="true"></span>

	<!-- Object operations -->
	<div class="casecraft-ai-toolbar__group">
		<button type="button" class="casecraft-ai-toolbar__btn" data-casecraft-tool="duplicate" data-casecraft-needs-selection title="<?php esc_attr_e( 'Duplicate', 'casecraft-ai' ); ?>" aria-label="<?php esc_attr_e( 'Duplicate layer', 'casecraft-ai' ); ?>" disabled>
			<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"><rect x="9" y="9" width="11" height="11" rx="2"></rect><path d="M5 15V6a2 2 0 0 1 2-2h9"></path></svg>
		</button>

		<button type="button" class="casecraft-ai-toolbar__btn casecraft-ai-toolbar__btn--danger" data-casecraft-tool="delete" data-casecraft-needs-selection title="<?php esc_attr_e( 'Delete', 'casecraft-ai' ); ?>" aria-label="<?php esc_attr_e( 'Delete layer', 'casecraft-ai' ); ?>" disabled>
			<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 7h16"></path><path d="M9 7V5a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"></path><path d="m6 7 1 13a1 1 0 0 0 1 1h8a1 1 0 0 0 1-1l1-13"></path><path d="M10 11v6M14 11v6"></path></svg>
		</button>

		<button type="button" class="casecraft-ai-toolbar__btn" data-casecraft-tool="snap-center" data-casecraft-needs-selection title="<?php esc_attr_e( 'Snap to Center', 'casecraft-ai' ); ?>" aria-label="<?php esc_attr_e( 'Snap to center of print area', 'casecraft-ai' ); ?>" disabled>
			<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><circle cx="12" cy="12" r="3"></circle><path d="M12 2v4M12 18v4M2 12h4M18 12h4"></path></svg>
		</button>
	</div>

	<span class="casecraft-ai-toolbar__divider" aria-hidden="true"></span>

	<!-- Transform -->
	<div class="casecraft-ai-toolbar__group">
		<button type="button" class="casecraft-ai-toolbar__btn" data-casecraft-tool="rotate-left" data-casecraft-needs-selection title="<?php esc_attr_e( 'Rotate Left 90°', 'casecraft-ai' ); ?>" aria-label="<?php esc_attr_e( 'Rotate left 90 degrees', 'casecraft-ai' ); ?>" disabled>
			<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 9a8 8 0 1 1-1 6"></path><path d="M4 4v5h5"></path></svg>
		</button>

		<button type="button" class="casecraft-ai-toolbar__btn" data-casecraft-tool="rotate-right" data-casecraft-needs-selection title="<?php esc_attr_e( 'Rotate Right 90°', 'casecraft-ai' ); ?>" aria-label="<?php esc_attr_e( 'Rotate right 90 degrees', 'casecraft-ai' ); ?>" disabled>
			<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M20 9a8 8 0 1 0 1 6"></path><path d="M20 4v5h-5"></path></svg>
		</button>

		<button type="button" class="casecraft-ai-toolbar__btn" data-casecraft-tool="flip-h" data-casecraft-needs-selection title="<?php esc_attr_e( 'Flip Horizontal', 'casecraft-ai' ); ?>" aria-label="<?php esc_attr_e( 'Flip horizontal', 'casecraft-ai' ); ?>" disabled>
			<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"><path d="M12 3v18" stroke-dasharray="2 3"></path><path d="M8 7 3 12l5 5V7Z"></path><path d="m16 7 5 5-5 5V7Z" fill="currentColor" stroke="none"></path></svg>
		</button>

		<button type="button" class="casecraft-ai-toolbar__btn" data-casecraft-tool="flip-v" data-casecraft-needs-selection title="<?php esc_attr_e( 'Flip Vertical', 'casecraft-ai' ); ?>" aria-label="<?php esc_attr_e( 'Flip vertical', 'casecraft-ai' ); ?>" disabled>
			<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"><path d="M3 12h18" stroke-dasharray="2 3"></path><path d="M7 8 12 3l5 5H7Z"></path><path d="m7 16 5 5 5-5H7Z" fill="currentColor" stroke="none"></path></svg>
		</button>

		<button type="button" class="casecraft-ai-toolbar__btn" data-casecraft-tool="crop" data-casecraft-needs-image title="<?php esc_attr_e( 'Crop', 'casecraft-ai' ); ?>" aria-label="<?php esc_attr_e( 'Crop image', 'casecraft-ai' ); ?>" disabled>
			<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M6 2v14a2 2 0 0 0 2 2h14"></path><path d="M18 22V8a2 2 0 0 0-2-2H2"></path></svg>
		</button>
	</div>

	<span class="casecraft-ai-toolbar__divider" aria-hidden="true"></span>

	<!-- View zoom -->
	<div class="casecraft-ai-toolbar__group">
		<button type="button" class="casecraft-ai-toolbar__btn" data-casecraft-tool="zoom-in" title="<?php esc_attr_e( 'Zoom In', 'casecraft-ai' ); ?>" aria-label="<?php esc_attr_e( 'Zoom in', 'casecraft-ai' ); ?>">
			<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><circle cx="11" cy="11" r="7"></circle><path d="m21 21-4.3-4.3"></path><path d="M8 11h6M11 8v6"></path></svg>
		</button>

		<button type="button" class="casecraft-ai-toolbar__btn" data-casecraft-tool="zoom-out" title="<?php esc_attr_e( 'Zoom Out', 'casecraft-ai' ); ?>" aria-label="<?php esc_attr_e( 'Zoom out', 'casecraft-ai' ); ?>">
			<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><circle cx="11" cy="11" r="7"></circle><path d="m21 21-4.3-4.3"></path><path d="M8 11h6"></path></svg>
		</button>

		<button type="button" class="casecraft-ai-toolbar__btn" data-casecraft-tool="view-reset" title="<?php esc_attr_e( 'Reset View', 'casecraft-ai' ); ?>" aria-label="<?php esc_attr_e( 'Reset view', 'casecraft-ai' ); ?>">
			<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M3 12a9 9 0 1 0 3-6.7"></path><path d="M3 4v5h5"></path><rect x="9.5" y="9.5" width="5" height="5" rx="1"></rect></svg>
		</button>
	</div>

	<span class="casecraft-ai-toolbar__divider" aria-hidden="true"></span>

	<!-- Layer order -->
	<div class="casecraft-ai-toolbar__group">
		<button type="button" class="casecraft-ai-toolbar__btn" data-casecraft-tool="forward" data-casecraft-needs-selection title="<?php esc_attr_e( 'Bring Forward', 'casecraft-ai' ); ?>" aria-label="<?php esc_attr_e( 'Bring forward', 'casecraft-ai' ); ?>" disabled>
			<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"><rect x="4" y="9" width="10" height="10" rx="1.5"></rect><rect x="10" y="5" width="10" height="10" rx="1.5" fill="currentColor" stroke="none" opacity="0.85"></rect></svg>
		</button>

		<button type="button" class="casecraft-ai-toolbar__btn" data-casecraft-tool="backward" data-casecraft-needs-selection title="<?php esc_attr_e( 'Send Backward', 'casecraft-ai' ); ?>" aria-label="<?php esc_attr_e( 'Send backward', 'casecraft-ai' ); ?>" disabled>
			<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"><rect x="10" y="5" width="10" height="10" rx="1.5"></rect><rect x="4" y="9" width="10" height="10" rx="1.5" fill="currentColor" stroke="none" opacity="0.85"></rect></svg>
		</button>
	</div>
</div>
