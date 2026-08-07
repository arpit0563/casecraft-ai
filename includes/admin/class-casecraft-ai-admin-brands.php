<?php
/**
 * CaseCraft AI Phone Brand admin module.
 *
 * Full CRUD for phone brands:
 *  - List screen with logo, slug, model count, status and row actions.
 *  - Add/Edit form (name, slug, logo attachment, sort order, status).
 *  - Delete with referential-integrity protection (blocked while the
 *    brand still has models).
 *  - Enable/disable toggle exposed both as a no-JS admin-post action and
 *    as an AJAX endpoint (consumed by assets/js/admin/casecraft-ai-brands.js).
 *
 * Data flow: this class validates and sanitizes input, then delegates all
 * SQL to CaseCraft_AI_Brand_Repository. Repository contract relied upon:
 *
 *   get_all(): array<int, array<string, mixed>>   rows incl. `models_count`
 *   get( int $id ): ?array<string, mixed>
 *   create( array $data ): int|\WP_Error          new ID, or error
 *   update( int $id, array $data ): bool|\WP_Error
 *   delete( int $id ): bool|\WP_Error
 *   count_models( int $brand_id ): int
 *   flush_cache(): void                           (called inside mutations)
 *
 * Security on every entry point: nonce verification, capability check,
 * sanitization, escaped output. Forms target admin-post.php (PRG pattern),
 * so refreshes never resubmit.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only valid when loaded through the main plugin bootstrap.
defined( 'CASECRAFT_AI_VERSION' ) || exit;

/**
 * Class CaseCraft_AI_Admin_Brands
 *
 * @since 1.0.0
 */
final class CaseCraft_AI_Admin_Brands {

	/**
	 * Screen slug registered by the admin menu.
	 *
	 * @since 1.0.0
	 */
	private const SCREEN_SLUG = 'casecraft-ai-brands';

	/**
	 * Nonce action shared by in-screen AJAX requests.
	 *
	 * @since 1.0.0
	 */
	public const AJAX_ACTION = 'casecraft_ai_toggle_brand';

	/**
	 * Data repository.
	 *
	 * @since 1.0.0
	 */
	private CaseCraft_AI_Brand_Repository $repository;

	/**
	 * Constructor: wires every hook owned by this module.
	 *
	 * @since 1.0.0
	 *
	 * @param CaseCraft_AI_Brand_Repository|null $repository Injectable for tests.
	 */
	public function __construct( ?CaseCraft_AI_Brand_Repository $repository = null ) {
		$this->repository = $repository ?? new CaseCraft_AI_Brand_Repository();

		// Screen rendering (thin template fires these hooks).
		add_action( 'casecraft_ai_render_admin_screen_brands', array( $this, 'render_screen' ) );
		add_action( 'casecraft_ai_admin_page_header_brands', array( $this, 'render_header_actions' ) );

		// Form submissions (no-JS safe, PRG).
		add_action( 'admin_post_casecraft_ai_save_brand', array( $this, 'handle_save' ) );
		add_action( 'admin_post_casecraft_ai_delete_brand', array( $this, 'handle_delete' ) );
		add_action( 'admin_post_casecraft_ai_toggle_brand', array( $this, 'handle_toggle' ) );

		// AJAX enhancement of the toggle (assets/js/admin/casecraft-ai-brands.js).
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( $this, 'handle_toggle_ajax' ) );
	}

	/*
	|----------------------------------------------------------------------
	| Submission handlers
	|----------------------------------------------------------------------
	*/

	/**
	 * Handles brand create/update form submissions.
	 *
	 * @since 1.0.0
	 */
	public function handle_save(): void {
		check_admin_referer( 'casecraft_ai_save_brand' );

		if ( ! current_user_can( CaseCraft_AI_Activator::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage phone brands.', 'casecraft-ai' ) );
		}

		$id = isset( $_POST['brand_id'] ) ? absint( $_POST['brand_id'] ) : 0;

		$data = array(
			'name'               => isset( $_POST['brand_name'] ) ? sanitize_text_field( wp_unslash( $_POST['brand_name'] ) ) : '',
			'slug'               => isset( $_POST['brand_slug'] ) ? sanitize_title( wp_unslash( $_POST['brand_slug'] ) ) : '',
			'logo_attachment_id' => isset( $_POST['logo_attachment_id'] ) ? absint( $_POST['logo_attachment_id'] ) : 0,
			'sort_order'         => isset( $_POST['sort_order'] ) ? max( 0, min( 65535, (int) $_POST['sort_order'] ) ) : 0,
			'is_enabled'         => ! empty( $_POST['is_enabled'] ) ? 1 : 0,
		);

		if ( '' === $data['name'] ) {
			$this->redirect( array( 'casecraft_notice' => 'brand_name_required', 'action' => $id ? 'edit' : 'new', 'brand' => $id ) );
		}

		if ( '' === $data['slug'] ) {
			$data['slug'] = sanitize_title( $data['name'] );
		}

		$result = ( 0 < $id )
			? $this->repository->update( $id, $data )
			: $this->repository->create( $data );

		if ( is_wp_error( $result ) ) {
			$notice = 'duplicate_slug' === $result->get_error_code() ? 'brand_slug_exists' : 'brand_save_failed';

			casecraft_ai()->log( 'Brand save failed: ' . $result->get_error_message(), 'warning' );
			$this->redirect( array( 'casecraft_notice' => $notice, 'action' => $id ? 'edit' : 'new', 'brand' => $id ) );
		}

		$saved_id = ( 0 < $id ) ? $id : (int) $result;

		$this->redirect(
			array(
				'casecraft_notice' => ( 0 < $id ) ? 'brand_updated' : 'brand_created',
				'brand'            => $saved_id,
			)
		);
	}

	/**
	 * Handles brand deletion.
	 *
	 * Blocked while the brand still owns models — deleting would orphan
	 * them and break assigned mockups on live products.
	 *
	 * @since 1.0.0
	 */
	public function handle_delete(): void {
		$id = isset( $_POST['brand_id'] ) ? absint( $_POST['brand_id'] ) : 0;

		check_admin_referer( 'casecraft_ai_delete_brand_' . $id );

		if ( ! current_user_can( CaseCraft_AI_Activator::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage phone brands.', 'casecraft-ai' ) );
		}

		if ( 0 >= $id || null === $this->repository->get( $id ) ) {
			$this->redirect( array( 'casecraft_notice' => 'brand_not_found' ) );
		}

		if ( $this->repository->count_models( $id ) > 0 ) {
			$this->redirect( array( 'casecraft_notice' => 'brand_delete_blocked', 'brand' => $id ) );
		}

		$deleted = $this->repository->delete( $id );

		if ( is_wp_error( $deleted ) || ! $deleted ) {
			casecraft_ai()->log( sprintf( 'Brand #%d deletion failed.', $id ), 'error' );
			$this->redirect( array( 'casecraft_notice' => 'brand_delete_failed', 'brand' => $id ) );
		}

		$this->redirect( array( 'casecraft_notice' => 'brand_deleted' ) );
	}

	/**
	 * Handles the no-JS enable/disable toggle (admin-post, PRG).
	 *
	 * @since 1.0.0
	 */
	public function handle_toggle(): void {
		$id = isset( $_POST['brand_id'] ) ? absint( $_POST['brand_id'] ) : 0;

		check_admin_referer( 'casecraft_ai_toggle_brand_' . $id );

		if ( ! current_user_can( CaseCraft_AI_Activator::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage phone brands.', 'casecraft-ai' ) );
		}

		$enabled = ! empty( $_POST['enable'] );
		$result  = $this->perform_toggle( $id, $enabled );

		$this->redirect(
			array(
				'casecraft_notice' => is_wp_error( $result ) ? 'brand_toggle_failed' : ( $enabled ? 'brand_enabled' : 'brand_disabled' ),
				'brand'            => $id,
			)
		);
	}

	/**
	 * AJAX variant of the toggle for the enhanced admin UI.
	 *
	 * @since 1.0.0
	 */
	public function handle_toggle_ajax(): void {
		check_ajax_referer( 'casecraft_ai_admin', 'nonce' );

		if ( ! current_user_can( CaseCraft_AI_Activator::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'casecraft-ai' ) ), 403 );
		}

		$id      = isset( $_POST['brand_id'] ) ? absint( $_POST['brand_id'] ) : 0;
		$enabled = ! empty( $_POST['enable'] );
		$result  = $this->perform_toggle( $id, $enabled );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}

		wp_send_json_success(
			array(
				'id'      => $id,
				'enabled' => $enabled,
				'label'   => $enabled ? __( 'Enabled', 'casecraft-ai' ) : __( 'Disabled', 'casecraft-ai' ),
			)
		);
	}

	/**
	 * Shared toggle implementation.
	 *
	 * @since 1.0.0
	 *
	 * @param int  $id      Brand ID.
	 * @param bool $enabled Target state.
	 * @return true|\WP_Error
	 */
	private function perform_toggle( int $id, bool $enabled ) {
		if ( 0 >= $id || null === $this->repository->get( $id ) ) {
			return new WP_Error( 'brand_not_found', __( 'Brand not found.', 'casecraft-ai' ) );
		}

		$updated = $this->repository->update( $id, array( 'is_enabled' => $enabled ? 1 : 0 ) );

		if ( is_wp_error( $updated ) ) {
			return $updated;
		}

		return true;
	}

	/*
	|----------------------------------------------------------------------
	| Rendering
	|----------------------------------------------------------------------
	*/

	/**
	 * Renders header action buttons for the Brands screen.
	 *
	 * @since 1.0.0
	 */
	public function render_header_actions(): void {
		if ( $this->current_view() !== 'list' ) {
			printf(
				'<a href="%s" class="page-title-action">%s</a>',
				esc_url( $this->screen_url() ),
				esc_html__( 'Back to Brands', 'casecraft-ai' )
			);

			return;
		}

		printf(
			'<a href="%s" class="page-title-action">%s</a>',
			esc_url( $this->screen_url( array( 'action' => 'new' ) ) ),
			esc_html__( 'Add Brand', 'casecraft-ai' )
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
				$id    = isset( $_GET['brand'] ) ? absint( $_GET['brand'] ) : 0;
				$brand = $this->repository->get( $id );

				if ( null === $brand ) {
					echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Brand not found.', 'casecraft-ai' ) . '</p></div>';
					return;
				}

				$this->render_form( $brand );
				break;

			default:
				$this->render_list();
		}
	}

	/**
	 * Renders the brands list table.
	 *
	 * @since 1.0.0
	 */
	private function render_list(): void {
		$brands = $this->repository->get_all();

		if ( array() === $brands ) {
			printf(
				'<div class="casecraft-ai-empty-state"><p>%s</p><a class="button button-primary" href="%s">%s</a></div>',
				esc_html__( 'No phone brands yet. Add your first brand to start building the device catalog.', 'casecraft-ai' ),
				esc_url( $this->screen_url( array( 'action' => 'new' ) ) ),
				esc_html__( 'Add Brand', 'casecraft-ai' )
			);

			return;
		}

		?>
		<table class="widefat striped casecraft-ai-table">
			<thead>
				<tr>
					<th scope="col" class="casecraft-ai-col-logo"><?php esc_html_e( 'Logo', 'casecraft-ai' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Brand', 'casecraft-ai' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Slug', 'casecraft-ai' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Models', 'casecraft-ai' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Sort', 'casecraft-ai' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'casecraft-ai' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Actions', 'casecraft-ai' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $brands as $brand ) : ?>
					<?php $this->render_list_row( $brand ); ?>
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
	 * @param array<string, mixed> $brand Brand row.
	 */
	private function render_list_row( array $brand ): void {
		$id        = (int) $brand['id'];
		$is_active = (int) $brand['is_enabled'] === 1;
		$logo_id   = (int) $brand['logo_attachment_id'];
		$logo_url  = $logo_id ? wp_get_attachment_image_url( $logo_id, 'thumbnail' ) : '';

		?>
		<tr data-brand-id="<?php echo esc_attr( (string) $id ); ?>">
			<td class="casecraft-ai-col-logo">
				<?php if ( $logo_url ) : ?>
					<img src="<?php echo esc_url( $logo_url ); ?>" alt="" width="40" height="40" class="casecraft-ai-logo-thumb" />
				<?php else : ?>
					<span class="casecraft-ai-logo-placeholder" aria-hidden="true">&mdash;</span>
				<?php endif; ?>
			</td>
			<td>
				<strong>
					<a href="<?php echo esc_url( $this->screen_url( array( 'action' => 'edit', 'brand' => $id ) ) ); ?>">
						<?php echo esc_html( (string) $brand['name'] ); ?>
					</a>
				</strong>
			</td>
			<td><code><?php echo esc_html( (string) $brand['slug'] ); ?></code></td>
			<td><?php echo esc_html( (string) ( $brand['models_count'] ?? 0 ) ); ?></td>
			<td><?php echo esc_html( (string) $brand['sort_order'] ); ?></td>
			<td>
				<?php if ( $is_active ) : ?>
					<span class="casecraft-ai-status casecraft-ai-status--enabled"><?php esc_html_e( 'Enabled', 'casecraft-ai' ); ?></span>
				<?php else : ?>
					<span class="casecraft-ai-status casecraft-ai-status--disabled"><?php esc_html_e( 'Disabled', 'casecraft-ai' ); ?></span>
				<?php endif; ?>
			</td>
			<td class="casecraft-ai-row-actions">
				<a class="button button-small" href="<?php echo esc_url( $this->screen_url( array( 'action' => 'edit', 'brand' => $id ) ) ); ?>">
					<?php esc_html_e( 'Edit', 'casecraft-ai' ); ?>
				</a>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="casecraft-ai-inline-form" onsubmit="return confirm('<?php echo esc_js( __( 'Delete this brand? This cannot be undone.', 'casecraft-ai' ) ); ?>');">
					<input type="hidden" name="action" value="casecraft_ai_delete_brand" />
					<input type="hidden" name="brand_id" value="<?php echo esc_attr( (string) $id ); ?>" />
					<?php wp_nonce_field( 'casecraft_ai_delete_brand_' . $id ); ?>
					<button type="submit" class="button button-small button-link-delete"><?php esc_html_e( 'Delete', 'casecraft-ai' ); ?></button>
				</form>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="casecraft-ai-inline-form">
					<input type="hidden" name="action" value="casecraft_ai_toggle_brand" />
					<input type="hidden" name="brand_id" value="<?php echo esc_attr( (string) $id ); ?>" />
					<input type="hidden" name="enable" value="<?php echo $is_active ? '0' : '1'; ?>" />
					<?php wp_nonce_field( 'casecraft_ai_toggle_brand_' . $id ); ?>
					<button type="submit" class="button button-small" data-casecraft-toggle="<?php echo esc_attr( (string) $id ); ?>" data-casecraft-nonce="<?php echo esc_attr( wp_create_nonce( 'casecraft_ai_admin' ) ); ?>">
						<?php echo $is_active ? esc_html__( 'Disable', 'casecraft-ai' ) : esc_html__( 'Enable', 'casecraft-ai' ); ?>
					</button>
				</form>
			</td>
		</tr>
		<?php
	}

	/**
	 * Renders the add/edit form.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed>|null $brand Existing brand row, or null for create.
	 */
	private function render_form( ?array $brand ): void {
		$id      = $brand ? (int) $brand['id'] : 0;
		$is_edit = null !== $brand;

		$name    = $brand ? (string) $brand['name'] : '';
		$slug    = $brand ? (string) $brand['slug'] : '';
		$logo_id = $brand ? (int) $brand['logo_attachment_id'] : 0;
		$sort    = $brand ? (int) $brand['sort_order'] : 0;
		$enabled = $brand ? (int) $brand['is_enabled'] === 1 : true;
		$logo_url = $logo_id ? wp_get_attachment_image_url( $logo_id, 'medium' ) : '';

		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="casecraft-ai-form">
			<input type="hidden" name="action" value="casecraft_ai_save_brand" />
			<input type="hidden" name="brand_id" value="<?php echo esc_attr( (string) $id ); ?>" />
			<?php wp_nonce_field( 'casecraft_ai_save_brand' ); ?>

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="brand_name"><?php esc_html_e( 'Brand Name', 'casecraft-ai' ); ?></label></th>
					<td>
						<input type="text" id="brand_name" name="brand_name" value="<?php echo esc_attr( $name ); ?>" class="regular-text" required maxlength="190" />
						<p class="description"><?php esc_html_e( 'Displayed to customers in the designer, e.g. Apple, Samsung.', 'casecraft-ai' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="brand_slug"><?php esc_html_e( 'Slug', 'casecraft-ai' ); ?></label></th>
					<td>
						<input type="text" id="brand_slug" name="brand_slug" value="<?php echo esc_attr( $slug ); ?>" class="regular-text" maxlength="190" />
						<p class="description"><?php esc_html_e( 'Unique identifier. Leave empty to generate from the name.', 'casecraft-ai' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="logo_attachment_id"><?php esc_html_e( 'Logo', 'casecraft-ai' ); ?></label></th>
					<td>
						<input type="hidden" id="logo_attachment_id" name="logo_attachment_id" value="<?php echo esc_attr( (string) $logo_id ); ?>" />
						<?php if ( $logo_url ) : ?>
							<img src="<?php echo esc_url( $logo_url ); ?>" alt="" class="casecraft-ai-logo-preview" data-casecraft-logo-preview style="max-width:120px;height:auto;display:block;margin-bottom:8px;" />
						<?php endif; ?>
						<button type="button" class="button" data-casecraft-media-select data-casecraft-target="#logo_attachment_id" data-casecraft-preview=".casecraft-ai-logo-preview">
							<?php esc_html_e( 'Select Logo', 'casecraft-ai' ); ?>
						</button>
						<button type="button" class="button button-link-delete" data-casecraft-media-clear data-casecraft-target="#logo_attachment_id" data-casecraft-preview=".casecraft-ai-logo-preview">
							<?php esc_html_e( 'Remove', 'casecraft-ai' ); ?>
						</button>
						<p class="description"><?php esc_html_e( 'Optional square logo shown in the designer brand picker.', 'casecraft-ai' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="sort_order"><?php esc_html_e( 'Sort Order', 'casecraft-ai' ); ?></label></th>
					<td>
						<input type="number" id="sort_order" name="sort_order" value="<?php echo esc_attr( (string) $sort ); ?>" class="small-text" min="0" max="65535" step="1" />
						<p class="description"><?php esc_html_e( 'Lower values appear first.', 'casecraft-ai' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Status', 'casecraft-ai' ); ?></th>
					<td>
						<label for="is_enabled">
							<input type="checkbox" id="is_enabled" name="is_enabled" value="1" <?php checked( $enabled ); ?> />
							<?php esc_html_e( 'Enabled (visible to customers)', 'casecraft-ai' ); ?>
						</label>
					</td>
				</tr>
			</table>

			<p class="submit">
				<button type="submit" class="button button-primary">
					<?php echo $is_edit ? esc_html__( 'Update Brand', 'casecraft-ai' ) : esc_html__( 'Add Brand', 'casecraft-ai' ); ?>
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
			'brand_created'         => array( 'success', __( 'Brand created.', 'casecraft-ai' ) ),
			'brand_updated'         => array( 'success', __( 'Brand updated.', 'casecraft-ai' ) ),
			'brand_deleted'         => array( 'success', __( 'Brand deleted.', 'casecraft-ai' ) ),
			'brand_enabled'         => array( 'success', __( 'Brand enabled.', 'casecraft-ai' ) ),
			'brand_disabled'        => array( 'success', __( 'Brand disabled.', 'casecraft-ai' ) ),
			'brand_name_required'   => array( 'error', __( 'A brand name is required.', 'casecraft-ai' ) ),
			'brand_slug_exists'     => array( 'error', __( 'That slug is already in use by another brand.', 'casecraft-ai' ) ),
			'brand_save_failed'     => array( 'error', __( 'The brand could not be saved. Please try again.', 'casecraft-ai' ) ),
			'brand_not_found'       => array( 'error', __( 'Brand not found.', 'casecraft-ai' ) ),
			'brand_delete_blocked'  => array( 'error', __( 'This brand still has models assigned. Delete or reassign its models first.', 'casecraft-ai' ) ),
			'brand_delete_failed'   => array( 'error', __( 'The brand could not be deleted. Please try again.', 'casecraft-ai' ) ),
			'brand_toggle_failed'   => array( 'error', __( 'The brand status could not be changed.', 'casecraft-ai' ) ),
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
