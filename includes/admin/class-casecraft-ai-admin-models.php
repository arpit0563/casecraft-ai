<?php
/**
 * CaseCraft AI Phone Model admin module.
 *
 * Full CRUD for phone models (the sellable device variants):
 *  - List screen filterable by brand, with mockup, print size, extra
 *    pricing, status and row actions.
 *  - Add/Edit form: name, slug, brand, mockup, physical print size
 *    (millimeters), extra price, sort order, status.
 *  - Delete with referential-integrity protection (blocked while saved
 *    customer designs reference the model).
 *  - Enable/disable toggle exposed as a no-JS admin-post action and as an
 *    AJAX endpoint (consumed by assets/js/admin/casecraft-ai-models.js).
 *
 * The physical print size stored here drives the 300 DPI export math on
 * both client and server, so values are validated as bounded decimals.
 *
 * Data flow: validation/sanitization here, all SQL in the repositories.
 * Repository contracts relied upon:
 *
 *   CaseCraft_AI_Model_Repository:
 *     get_all( array $args = [] ): array  rows incl. brand_name, mockup_name
 *     get( int $id ): ?array
 *     create( array $data ): int|\WP_Error
 *     update( int $id, array $data ): bool|\WP_Error
 *     delete( int $id ): bool|\WP_Error
 *     count_designs( int $model_id ): int
 *
 *   CaseCraft_AI_Brand_Repository::get_all() / ::get( int $id )
 *   CaseCraft_AI_Mockup_Repository::get_all() / ::get( int $id )
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only valid when loaded through the main plugin bootstrap.
defined( 'CASECRAFT_AI_VERSION' ) || exit;

/**
 * Class CaseCraft_AI_Admin_Models
 *
 * @since 1.0.0
 */
final class CaseCraft_AI_Admin_Models {

	/**
	 * Screen slug registered by the admin menu.
	 *
	 * @since 1.0.0
	 */
	private const SCREEN_SLUG = 'casecraft-ai-models';

	/**
	 * AJAX endpoint name for the status toggle.
	 *
	 * @since 1.0.0
	 */
	public const AJAX_ACTION = 'casecraft_ai_toggle_model';

	/**
	 * Maximum accepted physical print dimension, in millimeters.
	 *
	 * @since 1.0.0
	 */
	private const MAX_PRINT_MM = 500.0;

	/**
	 * Maximum accepted surcharge.
	 *
	 * @since 1.0.0
	 */
	private const MAX_PRICE = 99999.99;

	/**
	 * Model repository.
	 *
	 * @since 1.0.0
	 */
	private CaseCraft_AI_Model_Repository $repository;

	/**
	 * Brand repository (for selects and existence checks).
	 *
	 * @since 1.0.0
	 */
	private CaseCraft_AI_Brand_Repository $brands;

	/**
	 * Mockup repository (for selects and existence checks).
	 *
	 * @since 1.0.0
	 */
	private CaseCraft_AI_Mockup_Repository $mockups;

	/**
	 * Constructor: wires every hook owned by this module.
	 *
	 * @since 1.0.0
	 *
	 * @param CaseCraft_AI_Model_Repository|null  $repository Injectable for tests.
	 * @param CaseCraft_AI_Brand_Repository|null  $brands     Injectable for tests.
	 * @param CaseCraft_AI_Mockup_Repository|null $mockups    Injectable for tests.
	 */
	public function __construct(
		?CaseCraft_AI_Model_Repository $repository = null,
		?CaseCraft_AI_Brand_Repository $brands = null,
		?CaseCraft_AI_Mockup_Repository $mockups = null
	) {
		$this->repository = $repository ?? new CaseCraft_AI_Model_Repository();
		$this->brands     = $brands ?? new CaseCraft_AI_Brand_Repository();
		$this->mockups    = $mockups ?? new CaseCraft_AI_Mockup_Repository();

		// Screen rendering (thin template fires these hooks).
		add_action( 'casecraft_ai_render_admin_screen_models', array( $this, 'render_screen' ) );
		add_action( 'casecraft_ai_admin_page_header_models', array( $this, 'render_header_actions' ) );

		// Form submissions (no-JS safe, PRG).
		add_action( 'admin_post_casecraft_ai_save_model', array( $this, 'handle_save' ) );
		add_action( 'admin_post_casecraft_ai_delete_model', array( $this, 'handle_delete' ) );
		add_action( 'admin_post_casecraft_ai_toggle_model', array( $this, 'handle_toggle' ) );

		// AJAX enhancement of the toggle.
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( $this, 'handle_toggle_ajax' ) );
	}

	/*
	|----------------------------------------------------------------------
	| Submission handlers
	|----------------------------------------------------------------------
	*/

	/**
	 * Handles model create/update form submissions.
	 *
	 * @since 1.0.0
	 */
	public function handle_save(): void {
		check_admin_referer( 'casecraft_ai_save_model' );

		if ( ! current_user_can( CaseCraft_AI_Activator::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage phone models.', 'casecraft-ai' ) );
		}

		$id = isset( $_POST['model_id'] ) ? absint( $_POST['model_id'] ) : 0;

		$data = array(
			'name'            => isset( $_POST['model_name'] ) ? sanitize_text_field( wp_unslash( $_POST['model_name'] ) ) : '',
			'slug'            => isset( $_POST['model_slug'] ) ? sanitize_title( wp_unslash( $_POST['model_slug'] ) ) : '',
			'brand_id'        => isset( $_POST['brand_id'] ) ? absint( $_POST['brand_id'] ) : 0,
			'mockup_id'       => isset( $_POST['mockup_id'] ) ? absint( $_POST['mockup_id'] ) : 0,
			'print_width_mm'  => $this->sanitize_decimal( $_POST['print_width_mm'] ?? null, self::MAX_PRINT_MM ),
			'print_height_mm' => $this->sanitize_decimal( $_POST['print_height_mm'] ?? null, self::MAX_PRINT_MM ),
			'extra_price'     => $this->sanitize_decimal( $_POST['extra_price'] ?? null, self::MAX_PRICE ),
			'sort_order'      => isset( $_POST['sort_order'] ) ? max( 0, min( 65535, (int) $_POST['sort_order'] ) ) : 0,
			'is_enabled'      => ! empty( $_POST['is_enabled'] ) ? 1 : 0,
		);

		$view_args = array( 'action' => $id ? 'edit' : 'new', 'model' => $id );

		if ( '' === $data['name'] ) {
			$this->redirect( array_merge( $view_args, array( 'casecraft_notice' => 'model_name_required' ) ) );
		}

		if ( 0 >= $data['brand_id'] || null === $this->brands->get( $data['brand_id'] ) ) {
			$this->redirect( array_merge( $view_args, array( 'casecraft_notice' => 'model_brand_required' ) ) );
		}

		if ( $data['mockup_id'] > 0 && null === $this->mockups->get( $data['mockup_id'] ) ) {
			$this->redirect( array_merge( $view_args, array( 'casecraft_notice' => 'model_mockup_missing' ) ) );
		}

		if ( '' === $data['slug'] ) {
			$data['slug'] = sanitize_title( $data['name'] );
		}

		$result = ( 0 < $id )
			? $this->repository->update( $id, $data )
			: $this->repository->create( $data );

		if ( is_wp_error( $result ) ) {
			$notice = 'duplicate_slug' === $result->get_error_code() ? 'model_slug_exists' : 'model_save_failed';

			casecraft_ai()->log( 'Model save failed: ' . $result->get_error_message(), 'warning' );
			$this->redirect( array_merge( $view_args, array( 'casecraft_notice' => $notice ) ) );
		}

		$saved_id = ( 0 < $id ) ? $id : (int) $result;

		$this->redirect(
			array(
				'casecraft_notice' => ( 0 < $id ) ? 'model_updated' : 'model_created',
				'model'            => $saved_id,
			)
		);
	}

	/**
	 * Handles model deletion.
	 *
	 * Blocked while saved customer designs reference the model — their
	 * print geometry and re-edit linkage depend on it.
	 *
	 * @since 1.0.0
	 */
	public function handle_delete(): void {
		$id = isset( $_POST['model_id'] ) ? absint( $_POST['model_id'] ) : 0;

		check_admin_referer( 'casecraft_ai_delete_model_' . $id );

		if ( ! current_user_can( CaseCraft_AI_Activator::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage phone models.', 'casecraft-ai' ) );
		}

		if ( 0 >= $id || null === $this->repository->get( $id ) ) {
			$this->redirect( array( 'casecraft_notice' => 'model_not_found' ) );
		}

		if ( $this->repository->count_designs( $id ) > 0 ) {
			$this->redirect( array( 'casecraft_notice' => 'model_delete_blocked', 'model' => $id ) );
		}

		$deleted = $this->repository->delete( $id );

		if ( is_wp_error( $deleted ) || ! $deleted ) {
			casecraft_ai()->log( sprintf( 'Model #%d deletion failed.', $id ), 'error' );
			$this->redirect( array( 'casecraft_notice' => 'model_delete_failed', 'model' => $id ) );
		}

		$this->redirect( array( 'casecraft_notice' => 'model_deleted' ) );
	}

	/**
	 * Handles the no-JS enable/disable toggle (admin-post, PRG).
	 *
	 * @since 1.0.0
	 */
	public function handle_toggle(): void {
		$id = isset( $_POST['model_id'] ) ? absint( $_POST['model_id'] ) : 0;

		check_admin_referer( 'casecraft_ai_toggle_model_' . $id );

		if ( ! current_user_can( CaseCraft_AI_Activator::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage phone models.', 'casecraft-ai' ) );
		}

		$enabled = ! empty( $_POST['enable'] );
		$result  = $this->perform_toggle( $id, $enabled );

		$this->redirect(
			array(
				'casecraft_notice' => is_wp_error( $result ) ? 'model_toggle_failed' : ( $enabled ? 'model_enabled' : 'model_disabled' ),
				'model'            => $id,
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

		$id      = isset( $_POST['model_id'] ) ? absint( $_POST['model_id'] ) : 0;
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
	 * @param int  $id      Model ID.
	 * @param bool $enabled Target state.
	 * @return true|\WP_Error
	 */
	private function perform_toggle( int $id, bool $enabled ) {
		if ( 0 >= $id || null === $this->repository->get( $id ) ) {
			return new WP_Error( 'model_not_found', __( 'Model not found.', 'casecraft-ai' ) );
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
	 * Renders header action buttons for the Models screen.
	 *
	 * @since 1.0.0
	 */
	public function render_header_actions(): void {
		if ( 'list' !== $this->current_view() ) {
			printf(
				'<a href="%s" class="page-title-action">%s</a>',
				esc_url( $this->screen_url() ),
				esc_html__( 'Back to Models', 'casecraft-ai' )
			);

			return;
		}

		printf(
			'<a href="%s" class="page-title-action">%s</a>',
			esc_url( $this->screen_url( array( 'action' => 'new' ) ) ),
			esc_html__( 'Add Model', 'casecraft-ai' )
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
				$id    = isset( $_GET['model'] ) ? absint( $_GET['model'] ) : 0;
				$model = $this->repository->get( $id );

				if ( null === $model ) {
					echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Model not found.', 'casecraft-ai' ) . '</p></div>';
					return;
				}

				$this->render_form( $model );
				break;

			default:
				$this->render_list();
		}
	}

	/**
	 * Renders the models list table with the brand filter.
	 *
	 * @since 1.0.0
	 */
	private function render_list(): void {
		$all_brands = $this->brands->get_all();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter.
		$brand_filter = isset( $_GET['brand'] ) ? absint( $_GET['brand'] ) : 0;

		$this->render_filter_bar( $all_brands, $brand_filter );

		$models = $this->repository->get_all( $brand_filter ? array( 'brand_id' => $brand_filter ) : array() );

		if ( array() === $models ) {
			printf(
				'<div class="casecraft-ai-empty-state"><p>%s</p><a class="button button-primary" href="%s">%s</a></div>',
				esc_html__( 'No phone models found. Add a model to make a device customizable.', 'casecraft-ai' ),
				esc_url( $this->screen_url( array( 'action' => 'new' ) ) ),
				esc_html__( 'Add Model', 'casecraft-ai' )
			);

			return;
		}

		?>
		<table class="widefat striped casecraft-ai-table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Model', 'casecraft-ai' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Brand', 'casecraft-ai' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Mockup', 'casecraft-ai' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Print Area', 'casecraft-ai' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Extra Price', 'casecraft-ai' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Sort', 'casecraft-ai' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'casecraft-ai' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Actions', 'casecraft-ai' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $models as $model ) : ?>
					<?php $this->render_list_row( $model ); ?>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Renders the brand filter bar above the list.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, array<string, mixed>> $brands       All brands.
	 * @param int                              $brand_filter Currently selected brand ID.
	 */
	private function render_filter_bar( array $brands, int $brand_filter ): void {
		?>
		<form method="get" action="<?php echo esc_url( self_admin_url( 'admin.php' ) ); ?>" class="casecraft-ai-filter-bar">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::SCREEN_SLUG ); ?>" />
			<label for="casecraft-ai-model-brand-filter" class="screen-reader-text"><?php esc_html_e( 'Filter by brand', 'casecraft-ai' ); ?></label>
			<select id="casecraft-ai-model-brand-filter" name="brand">
				<option value="0"><?php esc_html_e( 'All Brands', 'casecraft-ai' ); ?></option>
				<?php foreach ( $brands as $brand ) : ?>
					<option value="<?php echo esc_attr( (string) $brand['id'] ); ?>" <?php selected( $brand_filter, (int) $brand['id'] ); ?>>
						<?php echo esc_html( (string) $brand['name'] ); ?>
					</option>
				<?php endforeach; ?>
			</select>
			<button type="submit" class="button"><?php esc_html_e( 'Filter', 'casecraft-ai' ); ?></button>
			<?php if ( $brand_filter > 0 ) : ?>
				<a class="button button-link" href="<?php echo esc_url( $this->screen_url() ); ?>"><?php esc_html_e( 'Clear', 'casecraft-ai' ); ?></a>
			<?php endif; ?>
		</form>
		<?php
	}

	/**
	 * Renders one list row.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $model Model row.
	 */
	private function render_list_row( array $model ): void {
		$id        = (int) $model['id'];
		$is_active = (int) $model['is_enabled'] === 1;

		?>
		<tr data-model-id="<?php echo esc_attr( (string) $id ); ?>">
			<td>
				<strong>
					<a href="<?php echo esc_url( $this->screen_url( array( 'action' => 'edit', 'model' => $id ) ) ); ?>">
						<?php echo esc_html( (string) $model['name'] ); ?>
					</a>
				</strong>
				<br /><code><?php echo esc_html( (string) $model['slug'] ); ?></code>
			</td>
			<td><?php echo esc_html( (string) ( $model['brand_name'] ?? __( '—', 'casecraft-ai' ) ) ); ?></td>
			<td><?php echo esc_html( (string) ( $model['mockup_name'] ?? '' ) ?: __( '—', 'casecraft-ai' ) ); ?></td>
			<td>
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: width in mm, 2: height in mm. */
						__( '%1$s × %2$s mm', 'casecraft-ai' ),
						(string) $model['print_width_mm'],
						(string) $model['print_height_mm']
					)
				);
				?>
			</td>
			<td><?php echo wp_kses_post( $this->format_price( (string) $model['extra_price'] ) ); ?></td>
			<td><?php echo esc_html( (string) $model['sort_order'] ); ?></td>
			<td>
				<?php if ( $is_active ) : ?>
					<span class="casecraft-ai-status casecraft-ai-status--enabled"><?php esc_html_e( 'Enabled', 'casecraft-ai' ); ?></span>
				<?php else : ?>
					<span class="casecraft-ai-status casecraft-ai-status--disabled"><?php esc_html_e( 'Disabled', 'casecraft-ai' ); ?></span>
				<?php endif; ?>
			</td>
			<td class="casecraft-ai-row-actions">
				<a class="button button-small" href="<?php echo esc_url( $this->screen_url( array( 'action' => 'edit', 'model' => $id ) ) ); ?>">
					<?php esc_html_e( 'Edit', 'casecraft-ai' ); ?>
				</a>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="casecraft-ai-inline-form" onsubmit="return confirm('<?php echo esc_js( __( 'Delete this model? This cannot be undone.', 'casecraft-ai' ) ); ?>');">
					<input type="hidden" name="action" value="casecraft_ai_delete_model" />
					<input type="hidden" name="model_id" value="<?php echo esc_attr( (string) $id ); ?>" />
					<?php wp_nonce_field( 'casecraft_ai_delete_model_' . $id ); ?>
					<button type="submit" class="button button-small button-link-delete"><?php esc_html_e( 'Delete', 'casecraft-ai' ); ?></button>
				</form>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="casecraft-ai-inline-form">
					<input type="hidden" name="action" value="casecraft_ai_toggle_model" />
					<input type="hidden" name="model_id" value="<?php echo esc_attr( (string) $id ); ?>" />
					<input type="hidden" name="enable" value="<?php echo $is_active ? '0' : '1'; ?>" />
					<?php wp_nonce_field( 'casecraft_ai_toggle_model_' . $id ); ?>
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
	 * @param array<string, mixed>|null $model Existing model row, or null for create.
	 */
	private function render_form( ?array $model ): void {
		$all_brands  = $this->brands->get_all();
		$all_mockups = $this->mockups->get_all();

		if ( array() === $all_brands ) {
			printf(
				'<div class="notice notice-warning inline"><p>%s <a href="%s">%s</a></p></div>',
				esc_html__( 'A model must belong to a brand, but no brands exist yet.', 'casecraft-ai' ),
				esc_url( add_query_arg( array( 'page' => 'casecraft-ai-brands', 'action' => 'new' ), self_admin_url( 'admin.php' ) ) ),
				esc_html__( 'Add a brand first', 'casecraft-ai' )
			);

			return;
		}

		$id        = $model ? (int) $model['id'] : 0;
		$is_edit   = null !== $model;
		$name      = $model ? (string) $model['name'] : '';
		$slug      = $model ? (string) $model['slug'] : '';
		$brand_id  = $model ? (int) $model['brand_id'] : (int) $all_brands[0]['id'];
		$mockup_id = $model ? (int) $model['mockup_id'] : 0;
		$width_mm  = $model ? (string) $model['print_width_mm'] : '0.00';
		$height_mm = $model ? (string) $model['print_height_mm'] : '0.00';
		$price     = $model ? (string) $model['extra_price'] : '0.00';
		$sort      = $model ? (int) $model['sort_order'] : 0;
		$enabled   = $model ? (int) $model['is_enabled'] === 1 : true;

		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="casecraft-ai-form">
			<input type="hidden" name="action" value="casecraft_ai_save_model" />
			<input type="hidden" name="model_id" value="<?php echo esc_attr( (string) $id ); ?>" />
			<?php wp_nonce_field( 'casecraft_ai_save_model' ); ?>

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="model_name"><?php esc_html_e( 'Model Name', 'casecraft-ai' ); ?></label></th>
					<td>
						<input type="text" id="model_name" name="model_name" value="<?php echo esc_attr( $name ); ?>" class="regular-text" required maxlength="190" />
						<p class="description"><?php esc_html_e( 'Displayed to customers, e.g. iPhone 15 Pro Max.', 'casecraft-ai' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="model_slug"><?php esc_html_e( 'Slug', 'casecraft-ai' ); ?></label></th>
					<td>
						<input type="text" id="model_slug" name="model_slug" value="<?php echo esc_attr( $slug ); ?>" class="regular-text" maxlength="190" />
						<p class="description"><?php esc_html_e( 'Unique within the brand. Leave empty to generate from the name.', 'casecraft-ai' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="brand_id"><?php esc_html_e( 'Brand', 'casecraft-ai' ); ?></label></th>
					<td>
						<select id="brand_id" name="brand_id" required>
							<?php foreach ( $all_brands as $brand ) : ?>
								<option value="<?php echo esc_attr( (string) $brand['id'] ); ?>" <?php selected( $brand_id, (int) $brand['id'] ); ?>>
									<?php echo esc_html( (string) $brand['name'] ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="mockup_id"><?php esc_html_e( 'Mockup', 'casecraft-ai' ); ?></label></th>
					<td>
						<select id="mockup_id" name="mockup_id">
							<option value="0"><?php esc_html_e( '— No mockup assigned —', 'casecraft-ai' ); ?></option>
							<?php foreach ( $all_mockups as $mockup ) : ?>
								<option value="<?php echo esc_attr( (string) $mockup['id'] ); ?>" <?php selected( $mockup_id, (int) $mockup['id'] ); ?>>
									<?php echo esc_html( (string) $mockup['name'] ); ?>
								</option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'The mockup renders the designer stage. Models without a mockup stay hidden from customers. Manage mockups under CaseCraft AI → Mockups.', 'casecraft-ai' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="print_width_mm"><?php esc_html_e( 'Print Width (mm)', 'casecraft-ai' ); ?></label></th>
					<td>
						<input type="number" id="print_width_mm" name="print_width_mm" value="<?php echo esc_attr( $width_mm ); ?>" class="small-text" min="0" max="500" step="0.01" required />
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="print_height_mm"><?php esc_html_e( 'Print Height (mm)', 'casecraft-ai' ); ?></label></th>
					<td>
						<input type="number" id="print_height_mm" name="print_height_mm" value="<?php echo esc_attr( $height_mm ); ?>" class="small-text" min="0" max="500" step="0.01" required />
						<p class="description"><?php esc_html_e( 'Physical printable area of the case. Drives the 300 DPI export resolution — measure accurately.', 'casecraft-ai' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="extra_price"><?php esc_html_e( 'Extra Price', 'casecraft-ai' ); ?></label></th>
					<td>
						<input type="number" id="extra_price" name="extra_price" value="<?php echo esc_attr( $price ); ?>" class="small-text" min="0" max="99999.99" step="0.01" />
						<p class="description"><?php esc_html_e( 'Optional surcharge added to the product price when this model is selected. 0 for none.', 'casecraft-ai' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="sort_order"><?php esc_html_e( 'Sort Order', 'casecraft-ai' ); ?></label></th>
					<td>
						<input type="number" id="sort_order" name="sort_order" value="<?php echo esc_attr( (string) $sort ); ?>" class="small-text" min="0" max="65535" step="1" />
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Status', 'casecraft-ai' ); ?></th>
					<td>
						<label for="is_enabled">
							<input type="checkbox" id="is_enabled" name="is_enabled" value="1" <?php checked( $enabled ); ?> />
							<?php esc_html_e( 'Enabled (selectable by customers)', 'casecraft-ai' ); ?>
						</label>
					</td>
				</tr>
			</table>

			<p class="submit">
				<button type="submit" class="button button-primary">
					<?php echo $is_edit ? esc_html__( 'Update Model', 'casecraft-ai' ) : esc_html__( 'Add Model', 'casecraft-ai' ); ?>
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
			'model_created'         => array( 'success', __( 'Model created.', 'casecraft-ai' ) ),
			'model_updated'         => array( 'success', __( 'Model updated.', 'casecraft-ai' ) ),
			'model_deleted'         => array( 'success', __( 'Model deleted.', 'casecraft-ai' ) ),
			'model_enabled'         => array( 'success', __( 'Model enabled.', 'casecraft-ai' ) ),
			'model_disabled'        => array( 'success', __( 'Model disabled.', 'casecraft-ai' ) ),
			'model_name_required'   => array( 'error', __( 'A model name is required.', 'casecraft-ai' ) ),
			'model_brand_required'  => array( 'error', __( 'Select a valid brand for the model.', 'casecraft-ai' ) ),
			'model_mockup_missing'  => array( 'error', __( 'The selected mockup does not exist.', 'casecraft-ai' ) ),
			'model_slug_exists'     => array( 'error', __( 'That slug is already used by another model of this brand.', 'casecraft-ai' ) ),
			'model_save_failed'     => array( 'error', __( 'The model could not be saved. Please try again.', 'casecraft-ai' ) ),
			'model_not_found'       => array( 'error', __( 'Model not found.', 'casecraft-ai' ) ),
			'model_delete_blocked'  => array( 'error', __( 'This model is referenced by saved customer designs and cannot be deleted.', 'casecraft-ai' ) ),
			'model_delete_failed'   => array( 'error', __( 'The model could not be deleted. Please try again.', 'casecraft-ai' ) ),
			'model_toggle_failed'   => array( 'error', __( 'The model status could not be changed.', 'casecraft-ai' ) ),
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
	 * Sanitizes a user-supplied decimal into a bounded 2-decimal string.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $value Raw input.
	 * @param float $max   Maximum allowed value (minimum is always 0).
	 * @return string e.g. "149.90".
	 */
	private function sanitize_decimal( $value, float $max ): string {
		if ( ! is_numeric( $value ) ) {
			return '0.00';
		}

		$number = max( 0.0, min( $max, (float) $value ) );

		return number_format( $number, 2, '.', '' );
	}

	/**
	 * Formats a decimal amount using the store currency when possible.
	 *
	 * @since 1.0.0
	 *
	 * @param string $amount Decimal amount.
	 */
	private function format_price( string $amount ): string {
		if ( function_exists( 'wc_price' ) ) {
			return wc_price( (float) $amount );
		}

		return esc_html( number_format( (float) $amount, 2 ) );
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
