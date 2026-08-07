<?php
/**
 * CaseCraft AI Mockups admin module.
 *
 * Full CRUD for mockups — the visual stage every designer renders on:
 *  - List screen with thumbnail, mask indicator, printable area, DPI,
 *    model usage and row actions.
 *  - Add/Edit form with two media-library pickers (case PNG + printable
 *    mask PNG), DPI, and the printable-area editor.
 *  - The printable area is defined in mockup pixels through a
 *    drag-select editor (assets/js/admin/casecraft-ai-mockups.js binds
 *    to #casecraft-ai-print-area-editor) synchronized bidirectionally
 *    with four plain number inputs — fully functional without JS.
 *  - Delete with referential protection (repository refuses while models
 *    render through the mockup).
 *
 * Data flow: validation/sanitization here, all SQL in
 * CaseCraft_AI_Mockup_Repository.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only valid when loaded through the main plugin bootstrap.
defined( 'CASECRAFT_AI_VERSION' ) || exit;

/**
 * Class CaseCraft_AI_Admin_Mockups
 *
 * @since 1.0.0
 */
final class CaseCraft_AI_Admin_Mockups {

	/**
	 * Screen slug registered by the admin menu.
	 *
	 * @since 1.0.0
	 */
	private const SCREEN_SLUG = 'casecraft-ai-mockups';

	/**
	 * Upper bound for printable-area values (mockup pixels).
	 *
	 * @since 1.0.0
	 */
	private const MAX_PIXELS = 20000;

	/**
	 * Mockup repository.
	 *
	 * @since 1.0.0
	 */
	private CaseCraft_AI_Mockup_Repository $repository;

	/**
	 * Constructor: wires every hook owned by this module.
	 *
	 * @since 1.0.0
	 *
	 * @param CaseCraft_AI_Mockup_Repository|null $repository Injectable for tests.
	 */
	public function __construct( ?CaseCraft_AI_Mockup_Repository $repository = null ) {
		$this->repository = $repository ?? new CaseCraft_AI_Mockup_Repository();

		add_action( 'casecraft_ai_render_admin_screen_mockups', array( $this, 'render_screen' ) );
		add_action( 'casecraft_ai_admin_page_header_mockups', array( $this, 'render_header_actions' ) );

		add_action( 'admin_post_casecraft_ai_save_mockup', array( $this, 'handle_save' ) );
		add_action( 'admin_post_casecraft_ai_delete_mockup', array( $this, 'handle_delete' ) );
	}

	/*
	|----------------------------------------------------------------------
	| Submission handlers
	|----------------------------------------------------------------------
	*/

	/**
	 * Handles mockup create/update form submissions.
	 *
	 * @since 1.0.0
	 */
	public function handle_save(): void {
		check_admin_referer( 'casecraft_ai_save_mockup' );

		if ( ! current_user_can( CaseCraft_AI_Activator::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage mockups.', 'casecraft-ai' ) );
		}

		$id = isset( $_POST['mockup_id'] ) ? absint( $_POST['mockup_id'] ) : 0;

		$data = array(
			'name'                => isset( $_POST['mockup_name'] ) ? sanitize_text_field( wp_unslash( $_POST['mockup_name'] ) ) : '',
			'image_attachment_id' => isset( $_POST['image_attachment_id'] ) ? absint( $_POST['image_attachment_id'] ) : 0,
			'mask_attachment_id'  => isset( $_POST['mask_attachment_id'] ) ? absint( $_POST['mask_attachment_id'] ) : 0,
			'print_x'             => $this->clamp_pixels( $_POST['print_x'] ?? 0 ),
			'print_y'             => $this->clamp_pixels( $_POST['print_y'] ?? 0 ),
			'print_width'         => $this->clamp_pixels( $_POST['print_width'] ?? 0 ),
			'print_height'        => $this->clamp_pixels( $_POST['print_height'] ?? 0 ),
			'dpi'                 => isset( $_POST['dpi'] ) ? max( 72, min( 1200, (int) $_POST['dpi'] ) ) : 300,
		);

		$view_args = array( 'action' => $id ? 'edit' : 'new', 'mockup' => $id );

		if ( '' === $data['name'] ) {
			$this->redirect( array_merge( $view_args, array( 'casecraft_notice' => 'mockup_name_required' ) ) );
		}

		$result = ( 0 < $id )
			? $this->repository->update( $id, $data )
			: $this->repository->create( $data );

		if ( is_wp_error( $result ) ) {
			$code_map = array(
				'missing_name'  => 'mockup_name_required',
				'invalid_image' => 'mockup_image_invalid',
				'invalid_mask'  => 'mockup_mask_invalid',
			);

			$notice = $code_map[ $result->get_error_code() ] ?? 'mockup_save_failed';

			casecraft_ai()->log( 'Mockup save failed: ' . $result->get_error_message(), 'warning' );
			$this->redirect( array_merge( $view_args, array( 'casecraft_notice' => $notice ) ) );
		}

		$saved_id = ( 0 < $id ) ? $id : (int) $result;

		$this->redirect(
			array(
				'casecraft_notice' => ( 0 < $id ) ? 'mockup_updated' : 'mockup_created',
				'mockup'           => $saved_id,
			)
		);
	}

	/**
	 * Handles mockup deletion.
	 *
	 * @since 1.0.0
	 */
	public function handle_delete(): void {
		$id = isset( $_POST['mockup_id'] ) ? absint( $_POST['mockup_id'] ) : 0;

		check_admin_referer( 'casecraft_ai_delete_mockup_' . $id );

		if ( ! current_user_can( CaseCraft_AI_Activator::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage mockups.', 'casecraft-ai' ) );
		}

		$deleted = ( 0 < $id ) ? $this->repository->delete( $id ) : new WP_Error( 'not_found', '' );

		if ( is_wp_error( $deleted ) ) {
			$notice = 'has_models' === $deleted->get_error_code() ? 'mockup_delete_blocked' : 'mockup_delete_failed';

			if ( 'not_found' === $deleted->get_error_code() ) {
				$notice = 'mockup_not_found';
			}

			$this->redirect( array( 'casecraft_notice' => $notice, 'mockup' => $id ) );
		}

		if ( ! $deleted ) {
			$this->redirect( array( 'casecraft_notice' => 'mockup_delete_failed', 'mockup' => $id ) );
		}

		$this->redirect( array( 'casecraft_notice' => 'mockup_deleted' ) );
	}

	/*
	|----------------------------------------------------------------------
	| Rendering
	|----------------------------------------------------------------------
	*/

	/**
	 * Renders header action buttons for the Mockups screen.
	 *
	 * @since 1.0.0
	 */
	public function render_header_actions(): void {
		if ( 'list' !== $this->current_view() ) {
			printf(
				'<a href="%s" class="page-title-action">%s</a>',
				esc_url( $this->screen_url() ),
				esc_html__( 'Back to Mockups', 'casecraft-ai' )
			);

			return;
		}

		printf(
			'<a href="%s" class="page-title-action">%s</a>',
			esc_url( $this->screen_url( array( 'action' => 'new' ) ) ),
			esc_html__( 'Add Mockup', 'casecraft-ai' )
		);
	}

	/**
	 * Routes the screen between list and form views.
	 *
	 * @since 1.0.0
	 */
	public function render_screen(): void {
		$this->render_notices();

		switch ( $this->current_view() ) {
			case 'new':
				$this->render_form( null );
				break;

			case 'edit':
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view routing.
				$id     = isset( $_GET['mockup'] ) ? absint( $_GET['mockup'] ) : 0;
				$mockup = $this->repository->get( $id );

				if ( null === $mockup ) {
					echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Mockup not found.', 'casecraft-ai' ) . '</p></div>';
					return;
				}

				$this->render_form( $mockup );
				break;

			default:
				$this->render_list();
		}
	}

	/**
	 * Renders the mockups list table.
	 *
	 * @since 1.0.0
	 */
	private function render_list(): void {
		$mockups = $this->repository->get_all();

		if ( array() === $mockups ) {
			printf(
				'<div class="casecraft-ai-empty-state"><p>%s</p><a class="button button-primary" href="%s">%s</a></div>',
				esc_html__( 'No mockups yet. Upload a transparent PNG case render to build your first mockup.', 'casecraft-ai' ),
				esc_url( $this->screen_url( array( 'action' => 'new' ) ) ),
				esc_html__( 'Add Mockup', 'casecraft-ai' )
			);

			return;
		}

		?>
		<table class="widefat striped casecraft-ai-table">
			<thead>
				<tr>
					<th scope="col" class="casecraft-ai-col-logo"><?php esc_html_e( 'Preview', 'casecraft-ai' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Mockup', 'casecraft-ai' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Mask', 'casecraft-ai' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Printable Area', 'casecraft-ai' ); ?></th>
					<th scope="col"><?php esc_html_e( 'DPI', 'casecraft-ai' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Models', 'casecraft-ai' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Actions', 'casecraft-ai' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $mockups as $mockup ) : ?>
					<?php $this->render_list_row( $mockup ); ?>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Renders one list row.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $mockup Mockup row.
	 */
	private function render_list_row( array $mockup ): void {
		$id       = (int) $mockup['id'];
		$image_id = (int) $mockup['image_attachment_id'];
		$thumb    = $image_id ? wp_get_attachment_image_url( $image_id, 'thumbnail' ) : '';
		$has_mask = (int) $mockup['mask_attachment_id'] > 0;

		?>
		<tr data-mockup-id="<?php echo esc_attr( (string) $id ); ?>">
			<td class="casecraft-ai-col-logo">
				<?php if ( $thumb ) : ?>
					<img src="<?php echo esc_url( $thumb ); ?>" alt="" width="40" height="40" class="casecraft-ai-logo-thumb" />
				<?php else : ?>
					<span class="casecraft-ai-logo-placeholder" aria-hidden="true">&mdash;</span>
				<?php endif; ?>
			</td>
			<td>
				<strong>
					<a href="<?php echo esc_url( $this->screen_url( array( 'action' => 'edit', 'mockup' => $id ) ) ); ?>">
						<?php echo esc_html( (string) $mockup['name'] ); ?>
					</a>
				</strong>
			</td>
			<td>
				<?php if ( $has_mask ) : ?>
					<span class="casecraft-ai-status casecraft-ai-status--enabled"><?php esc_html_e( 'Uploaded', 'casecraft-ai' ); ?></span>
				<?php else : ?>
					<span class="casecraft-ai-status casecraft-ai-status--disabled"><?php esc_html_e( 'Missing', 'casecraft-ai' ); ?></span>
				<?php endif; ?>
			</td>
			<td>
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: width px, 2: height px, 3: x offset, 4: y offset. */
						__( '%1$d × %2$d px at (%3$d, %4$d)', 'casecraft-ai' ),
						(int) $mockup['print_width'],
						(int) $mockup['print_height'],
						(int) $mockup['print_x'],
						(int) $mockup['print_y']
					)
				);
				?>
			</td>
			<td><?php echo esc_html( (string) $mockup['dpi'] ); ?></td>
			<td><?php echo esc_html( (string) ( $mockup['models_count'] ?? 0 ) ); ?></td>
			<td class="casecraft-ai-row-actions">
				<a class="button button-small" href="<?php echo esc_url( $this->screen_url( array( 'action' => 'edit', 'mockup' => $id ) ) ); ?>">
					<?php esc_html_e( 'Edit', 'casecraft-ai' ); ?>
				</a>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="casecraft-ai-inline-form" onsubmit="return confirm('<?php echo esc_js( __( 'Delete this mockup? This cannot be undone.', 'casecraft-ai' ) ); ?>');">
					<input type="hidden" name="action" value="casecraft_ai_delete_mockup" />
					<input type="hidden" name="mockup_id" value="<?php echo esc_attr( (string) $id ); ?>" />
					<?php wp_nonce_field( 'casecraft_ai_delete_mockup_' . $id ); ?>
					<button type="submit" class="button button-small button-link-delete"><?php esc_html_e( 'Delete', 'casecraft-ai' ); ?></button>
				</form>
			</td>
		</tr>
		<?php
	}

	/**
	 * Renders the add/edit form with the printable-area editor.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed>|null $mockup Existing mockup row, or null for create.
	 */
	private function render_form( ?array $mockup ): void {
		$id       = $mockup ? (int) $mockup['id'] : 0;
		$is_edit  = null !== $mockup;
		$name     = $mockup ? (string) $mockup['name'] : '';
		$image_id = $mockup ? (int) $mockup['image_attachment_id'] : 0;
		$mask_id  = $mockup ? (int) $mockup['mask_attachment_id'] : 0;
		$x        = $mockup ? (int) $mockup['print_x'] : 0;
		$y        = $mockup ? (int) $mockup['print_y'] : 0;
		$width    = $mockup ? (int) $mockup['print_width'] : 0;
		$height   = $mockup ? (int) $mockup['print_height'] : 0;
		$dpi      = $mockup ? (int) $mockup['dpi'] : 300;

		$image_url = $image_id ? (string) wp_get_attachment_image_url( $image_id, 'large' ) : '';
		$mask_url  = $mask_id ? (string) wp_get_attachment_image_url( $mask_id, 'large' ) : '';

		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="casecraft-ai-form">
			<input type="hidden" name="action" value="casecraft_ai_save_mockup" />
			<input type="hidden" name="mockup_id" value="<?php echo esc_attr( (string) $id ); ?>" />
			<?php wp_nonce_field( 'casecraft_ai_save_mockup' ); ?>

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="mockup_name"><?php esc_html_e( 'Mockup Name', 'casecraft-ai' ); ?></label></th>
					<td>
						<input type="text" id="mockup_name" name="mockup_name" value="<?php echo esc_attr( $name ); ?>" class="regular-text" required maxlength="190" />
						<p class="description"><?php esc_html_e( 'Internal label, e.g. "iPhone 15 Pro — Clear Case (back)".', 'casecraft-ai' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="image_attachment_id"><?php esc_html_e( 'Mockup PNG', 'casecraft-ai' ); ?></label></th>
					<td>
						<input type="hidden" id="image_attachment_id" name="image_attachment_id" value="<?php echo esc_attr( (string) $image_id ); ?>" />
						<?php if ( $image_url ) : ?>
							<img src="<?php echo esc_url( $image_url ); ?>" alt="" class="casecraft-ai-mockup-preview" style="max-width:220px;height:auto;display:block;margin-bottom:8px;" />
						<?php endif; ?>
						<button type="button" class="button" data-casecraft-media-select data-casecraft-target="#image_attachment_id" data-casecraft-preview=".casecraft-ai-mockup-preview">
							<?php esc_html_e( 'Select Mockup PNG', 'casecraft-ai' ); ?>
						</button>
						<button type="button" class="button button-link-delete" data-casecraft-media-clear data-casecraft-target="#image_attachment_id" data-casecraft-preview=".casecraft-ai-mockup-preview">
							<?php esc_html_e( 'Remove', 'casecraft-ai' ); ?>
						</button>
						<p class="description"><?php esc_html_e( 'Transparent PNG of the case as customers see it in the designer.', 'casecraft-ai' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="mask_attachment_id"><?php esc_html_e( 'Printable Mask PNG', 'casecraft-ai' ); ?></label></th>
					<td>
						<input type="hidden" id="mask_attachment_id" name="mask_attachment_id" value="<?php echo esc_attr( (string) $mask_id ); ?>" />
						<?php if ( $mask_url ) : ?>
							<img src="<?php echo esc_url( $mask_url ); ?>" alt="" class="casecraft-ai-mask-preview" style="max-width:220px;height:auto;display:block;margin-bottom:8px;background:#f0f0f1;" />
						<?php endif; ?>
						<button type="button" class="button" data-casecraft-media-select data-casecraft-target="#mask_attachment_id" data-casecraft-preview=".casecraft-ai-mask-preview">
							<?php esc_html_e( 'Select Mask PNG', 'casecraft-ai' ); ?>
						</button>
						<button type="button" class="button button-link-delete" data-casecraft-media-clear data-casecraft-target="#mask_attachment_id" data-casecraft-preview=".casecraft-ai-mask-preview">
							<?php esc_html_e( 'Remove', 'casecraft-ai' ); ?>
						</button>
						<p class="description"><?php esc_html_e( 'Optional. Opaque white = printable, transparent = never printed. Applied to the print-ready export.', 'casecraft-ai' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="dpi"><?php esc_html_e( 'Mockup DPI', 'casecraft-ai' ); ?></label></th>
					<td>
						<input type="number" id="dpi" name="dpi" value="<?php echo esc_attr( (string) $dpi ); ?>" class="small-text" min="72" max="1200" step="1" />
						<p class="description"><?php esc_html_e( 'Assumed resolution of the mockup source image. Used for accurate on-screen placement.', 'casecraft-ai' ); ?></p>
					</td>
				</tr>
			</table>

			<h2><?php esc_html_e( 'Printable Area', 'casecraft-ai' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'Drag on the mockup to draw the printable rectangle, or type exact pixel values. Coordinates are measured on the mockup image itself.', 'casecraft-ai' ); ?>
			</p>

			<?php if ( $image_url ) : ?>
				<div
					id="casecraft-ai-print-area-editor"
					class="casecraft-ai-print-area-editor"
					data-image-url="<?php echo esc_url( $image_url ); ?>"
					data-x-field="#print_x"
					data-y-field="#print_y"
					data-width-field="#print_width"
					data-height-field="#print_height"
				></div>
			<?php else : ?>
				<div class="notice notice-info inline">
					<p><?php esc_html_e( 'Select a mockup PNG and save to unlock the visual printable-area editor.', 'casecraft-ai' ); ?></p>
				</div>
			<?php endif; ?>

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Coordinates (px)', 'casecraft-ai' ); ?></th>
					<td>
						<label for="print_x">X</label>
						<input type="number" id="print_x" name="print_x" value="<?php echo esc_attr( (string) $x ); ?>" class="small-text" min="0" max="20000" step="1" />
						<label for="print_y">Y</label>
						<input type="number" id="print_y" name="print_y" value="<?php echo esc_attr( (string) $y ); ?>" class="small-text" min="0" max="20000" step="1" />
						<label for="print_width"><?php esc_html_e( 'Width', 'casecraft-ai' ); ?></label>
						<input type="number" id="print_width" name="print_width" value="<?php echo esc_attr( (string) $width ); ?>" class="small-text" min="0" max="20000" step="1" />
						<label for="print_height"><?php esc_html_e( 'Height', 'casecraft-ai' ); ?></label>
						<input type="number" id="print_height" name="print_height" value="<?php echo esc_attr( (string) $height ); ?>" class="small-text" min="0" max="20000" step="1" />
					</td>
				</tr>
			</table>

			<p class="submit">
				<button type="submit" class="button button-primary">
					<?php echo $is_edit ? esc_html__( 'Update Mockup', 'casecraft-ai' ) : esc_html__( 'Add Mockup', 'casecraft-ai' ); ?>
				</button>
				<a class="button" href="<?php echo esc_url( $this->screen_url() ); ?>"><?php esc_html_e( 'Cancel', 'casecraft-ai' ); ?></a>
			</p>
		</form>
		<?php
	}

	/**
	 * Renders feedback notices carried through redirect query args.
	 *
	 * @since 1.0.0
	 */
	private function render_notices(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only notice flag.
		$notice = isset( $_GET['casecraft_notice'] ) ? sanitize_key( wp_unslash( $_GET['casecraft_notice'] ) ) : '';

		if ( '' === $notice ) {
			return;
		}

		$map = array(
			'mockup_created'         => array( 'success', __( 'Mockup created.', 'casecraft-ai' ) ),
			'mockup_updated'         => array( 'success', __( 'Mockup updated.', 'casecraft-ai' ) ),
			'mockup_deleted'         => array( 'success', __( 'Mockup deleted.', 'casecraft-ai' ) ),
			'mockup_name_required'   => array( 'error', __( 'A mockup name is required.', 'casecraft-ai' ) ),
			'mockup_image_invalid'   => array( 'error', __( 'The mockup image must be an existing image attachment.', 'casecraft-ai' ) ),
			'mockup_mask_invalid'    => array( 'error', __( 'The printable mask must be an existing image attachment.', 'casecraft-ai' ) ),
			'mockup_save_failed'     => array( 'error', __( 'The mockup could not be saved. Please try again.', 'casecraft-ai' ) ),
			'mockup_not_found'       => array( 'error', __( 'Mockup not found.', 'casecraft-ai' ) ),
			'mockup_delete_blocked'  => array( 'error', __( 'This mockup is assigned to models. Reassign those models first.', 'casecraft-ai' ) ),
			'mockup_delete_failed'   => array( 'error', __( 'The mockup could not be deleted. Please try again.', 'casecraft-ai' ) ),
		);

		if ( ! isset( $map[ $notice ] ) ) {
			return;
		}

		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( $map[ $notice ][0] ),
			esc_html( $map[ $notice ][1] )
		);
	}

	/*
	|----------------------------------------------------------------------
	| Helpers
	|----------------------------------------------------------------------
	*/

	/**
	 * Clamps printable-area pixel values.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $value Raw input.
	 */
	private function clamp_pixels( $value ): int {
		if ( ! is_numeric( $value ) ) {
			return 0;
		}

		return max( 0, min( self::MAX_PIXELS, (int) $value ) );
	}

	/**
	 * Determines the current view from the query string.
	 *
	 * @since 1.0.0
	 *
	 * @return string list|new|edit
	 */
	private function current_view(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view routing.
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : 'list';

		if ( 'new' === $action ) {
			return 'new';
		}

		if ( 'edit' === $action ) {
			return 'edit';
		}

		return 'list';
	}

	/**
	 * Builds a URL to this screen with extra query args.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $args Query args.
	 */
	private function screen_url( array $args = array() ): string {
		$args['page'] = self::SCREEN_SLUG;

		return add_query_arg( $args, self_admin_url( 'admin.php' ) );
	}

	/**
	 * Redirects to this screen with query args and stops execution.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $args Query args.
	 */
	private function redirect( array $args ): void {
		wp_safe_redirect( $this->screen_url( $args ) );
		exit;
	}
}
