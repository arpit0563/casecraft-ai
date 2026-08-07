<?php
/**
 * CaseCraft AI — designer images panel.
 *
 * Upload surface + session image library:
 *
 *   - dropzone/click target wired to the shared hidden file input from
 *     designer-canvas.php (data-casecraft-file-input); drag & drop lands
 *     on [data-casecraft-dropzone].
 *   - upload status line (aria-live) for progress and errors.
 *   - library grid [data-casecraft-image-list]: thumbnails of every image
 *     uploaded this session; the images module adds per-item actions
 *     (insert again / remove).
 *
 * Multiple images per design are fully supported (spec).
 *
 * Override: {theme}/casecraft-ai/designer/designer-panel-images.php
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

defined( 'ABSPATH' ) || exit;

$casecraft_max_mb = (string) CaseCraft_AI_Settings::get( 'max_upload_mb', '10' );
?>
<section
	class="casecraft-ai-panel"
	data-casecraft-panel="images"
	role="tabpanel"
	aria-label="<?php esc_attr_e( 'Images', 'casecraft-ai' ); ?>"
	hidden
>
	<!-- Dropzone / picker trigger -->
	<div class="casecraft-ai-dropzone" data-casecraft-dropzone role="button" tabindex="0" aria-label="<?php esc_attr_e( 'Upload images', 'casecraft-ai' ); ?>">
		<svg viewBox="0 0 24 24" width="26" height="26" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
			<path d="M12 16V4"></path>
			<path d="m6 10 6-6 6 6"></path>
			<path d="M4 20h16"></path>
		</svg>
		<span class="casecraft-ai-dropzone__title"><?php esc_html_e( 'Upload Images', 'casecraft-ai' ); ?></span>
		<span class="casecraft-ai-dropzone__hint">
			<?php
			echo esc_html(
				sprintf(
					/* translators: 1: allowed formats, 2: maximum file size. */
					__( '%1$s · up to %2$s MB each · you can add several', 'casecraft-ai' ),
					'JPG / PNG / WebP',
					$casecraft_max_mb
				)
			);
			?>
		</span>
	</div>

	<!-- Upload progress / error line -->
	<p class="casecraft-ai-panel__status" data-casecraft-upload-status aria-live="polite" hidden></p>

	<!-- Session image library -->
	<div class="casecraft-ai-panel__step">
		<h3 class="casecraft-ai-panel__heading"><?php esc_html_e( 'Your Images', 'casecraft-ai' ); ?></h3>

		<div class="casecraft-ai-image-grid" data-casecraft-image-list role="list" aria-label="<?php esc_attr_e( 'Uploaded images', 'casecraft-ai' ); ?>"></div>

		<p class="casecraft-ai-panel__empty" data-casecraft-image-empty>
			<?php esc_html_e( 'No images yet. Upload one to place it on your case.', 'casecraft-ai' ); ?>
		</p>
	</div>

	<p class="casecraft-ai-panel__tip">
		<?php esc_html_e( 'Tip: after placing an image, drag to move, pinch or use handles to resize, and crop from the toolbar.', 'casecraft-ai' ); ?>
	</p>
</section>
