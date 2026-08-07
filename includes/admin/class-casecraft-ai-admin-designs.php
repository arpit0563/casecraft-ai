<?php
/**
 * CaseCraft AI Customer Designs admin module.
 *
 * Read/operate surface for every stored customer design:
 *  - Filterable, paginated list (status, design key search) with preview
 *    thumbnail, product, model, customer, status and creation date.
 *  - Secure downloads of the print-ready PNG (preview PNG as fallback)
 *    through an admin-post endpoint with per-ID nonces, capability
 *    checks and storage-path re-validation.
 *  - Deletion with artifact cleanup (handled by the repository).
 *
 * Design JSON is intentionally NOT editable in the admin: it belongs to
 * the customer's canvas session. Production teams open the print file.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only valid when loaded through the main plugin bootstrap.
defined( 'CASECRAFT_AI_VERSION' ) || exit;

/**
 * Class CaseCraft_AI_Admin_Designs
 *
 * @since 1.0.0
 */
final class CaseCraft_AI_Admin_Designs {

	/**
	 * Screen slug registered by the admin menu.
	 *
	 * @since 1.0.0
	 */
	private const SCREEN_SLUG = 'casecraft-ai-designs';

	/**
	 * Rows per page.
	 *
	 * @since 1.0.0
	 */
	private const PER_PAGE = 20;

	/**
	 * Design repository.
	 *
	 * @since 1.0.0
	 */
	private CaseCraft_AI_Design_Repository $repository;

	/**
	 * Model repository (row enrichment).
	 *
	 * @since 1.0.0
	 */
	private CaseCraft_AI_Model_Repository $models;

	/**
	 * Constructor: wires every hook owned by this module.
	 *
	 * @since 1.0.0
	 *
	 * @param CaseCraft_AI_Design_Repository|null $repository Injectable for tests.
	 * @param CaseCraft_AI_Model_Repository|null  $models     Injectable for tests.
	 */
	public function __construct(
		?CaseCraft_AI_Design_Repository $repository = null,
		?CaseCraft_AI_Model_Repository $models = null
	) {
		$this->repository = $repository ?? new CaseCraft_AI_Design_Repository();
		$this->models     = $models ?? new CaseCraft_AI_Model_Repository();

		add_action( 'casecraft_ai_render_admin_screen_designs', array( $this, 'render_screen' ) );

		add_action( 'admin_post_casecraft_ai_download_design', array( $this, 'handle_download' ) );
		add_action( 'admin_post_casecraft_ai_delete_design', array( $this, 'handle_delete' ) );
	}

	/*
	|----------------------------------------------------------------------
	| Download endpoint
	|----------------------------------------------------------------------
	*/

	/**
	 * Streams the print-ready PNG of a design (preview as fallback).
	 *
	 * Served through admin-post with a per-ID nonce so download links can
	 * be shared inside wp-admin safely but never forged cross-site.
	 *
	 * @since 1.0.0
	 */
	public function handle_download(): void {
		$id = isset( $_GET['design'] ) ? absint( $_GET['design'] ) : 0;

		check_admin_referer( 'casecraft_ai_download_design_' . $id );

		if ( ! current_user_can( CaseCraft_AI_Activator::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to download designs.', 'casecraft-ai' ) );
		}

		$design = $this->repository->get( $id );

		if ( null === $design ) {
			wp_die( esc_html__( 'Design not found.', 'casecraft-ai' ) );
		}

		// Prefer the print-ready file; fall back to the preview.
		$relative = '' !== $design['print_path'] ? $design['print_path'] : $design['preview_path'];
		$kind     = '' !== $design['print_path'] ? 'print' : 'preview';

		if ( '' === $relative || ! CaseCraft_AI_Storage::is_safe_relative_path( $relative ) || ! CaseCraft_AI_Storage::exists( $relative ) ) {
			wp_die( esc_html__( 'The artwork file for this design is missing from storage.', 'casecraft-ai' ) );
		}

		$absolute = CaseCraft_AI_Storage::relative_to_absolute( $relative );
		$filename = sprintf( 'casecraft-design-%s-%s.png', $design['design_key'], $kind );

		casecraft_ai()->log( sprintf( 'Design #%d (%s) downloaded by user #%d.', $id, $kind, get_current_user_id() ) );

		nocache_headers();
		header( 'Content-Type: image/png' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Content-Length: ' . (string) filesize( $absolute ) );
		header( 'X-Content-Type-Options: nosniff' );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Local validated path; direct stream is the deliverable.
		readfile( $absolute );
		exit;
	}

	/*
	|----------------------------------------------------------------------
	| Deletion
	|----------------------------------------------------------------------
	*/

	/**
	 * Handles admin deletion of a design (row + artifacts).
	 *
	 * @since 1.0.0
	 */
	public function handle_delete(): void {
		$id = isset( $_POST['design_id'] ) ? absint( $_POST['design_id'] ) : 0;

		check_admin_referer( 'casecraft_ai_delete_design_' . $id );

		if ( ! current_user_can( CaseCraft_AI_Activator::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to delete designs.', 'casecraft-ai' ) );
		}

		$deleted = ( 0 < $id ) ? $this->repository->delete( $id ) : new WP_Error( 'not_found', '' );

		if ( is_wp_error( $deleted ) ) {
			$notice = 'not_found' === $deleted->get_error_code() ? 'design_not_found' : 'design_delete_failed';

			$this->redirect( array( 'casecraft_notice' => $notice ) );
		}

		if ( ! $deleted ) {
			$this->redirect( array( 'casecraft_notice' => 'design_delete_failed' ) );
		}

		$this->redirect( array( 'casecraft_notice' => 'design_deleted' ) );
	}

	/*
	|----------------------------------------------------------------------
	| Rendering
	|----------------------------------------------------------------------
	*/

	/**
	 * Renders the designs screen: filters, table, pagination.
	 *
	 * @since 1.0.0
	 */
	public function render_screen(): void {
		$this->render_notices();

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only filters and pagination.
		$status_filter = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		$key_search    = isset( $_GET['design_key'] ) ? sanitize_text_field( wp_unslash( $_GET['design_key'] ) ) : '';
		$page          = isset( $_GET['design_page'] ) ? max( 1, absint( $_GET['design_page'] ) ) : 1;
		// phpcs:enable

		$args = array(
			'per_page' => self::PER_PAGE,
			'page'     => $page,
		);

		if ( in_array( $status_filter, CaseCraft_AI_Design_Repository::STATUSES, true ) ) {
			$args['status'] = $status_filter;
		}

		if ( '' !== $key_search ) {
			$args['design_key'] = $key_search;
		}

		$this->render_filters( $status_filter, $key_search );

		$total  = $this->repository->count( $args );
		$designs = $this->repository->list( $args );

		if ( array() === $designs ) {
			echo '<div class="casecraft-ai-empty-state"><p>' . esc_html__( 'No customer designs found for the selected filters.', 'casecraft-ai' ) . '</p></div>';

			return;
		}

		?>
		<table class="widefat striped casecraft-ai-table">
			<thead>
				<tr>
					<th scope="col" class="casecraft-ai-col-logo"><?php esc_html_e( 'Preview', 'casecraft-ai' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Design Key', 'casecraft-ai' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Product', 'casecraft-ai' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Model', 'casecraft-ai' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Customer', 'casecraft-ai' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'casecraft-ai' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Created', 'casecraft-ai' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Actions', 'casecraft-ai' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $designs as $design ) : ?>
					<?php $this->render_row( $design ); ?>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php

		$this->render_pagination( $page, $total );
	}

	/**
	 * Renders the filter bar.
	 *
	 * @since 1.0.0
	 *
	 * @param string $status_filter Active status filter.
	 * @param string $key_search    Active design-key search.
	 */
	private function render_filters( string $status_filter, string $key_search ): void {
		$labels = array(
			'draft'   => __( 'Draft', 'casecraft-ai' ),
			'saved'   => __( 'Saved', 'casecraft-ai' ),
			'ordered' => __( 'Ordered', 'casecraft-ai' ),
		);

		?>
		<form method="get" action="<?php echo esc_url( self_admin_url( 'admin.php' ) ); ?>" class="casecraft-ai-filter-bar">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::SCREEN_SLUG ); ?>" />

			<label for="casecraft-ai-design-status-filter" class="screen-reader-text"><?php esc_html_e( 'Filter by status', 'casecraft-ai' ); ?></label>
			<select id="casecraft-ai-design-status-filter" name="status">
				<option value=""><?php esc_html_e( 'All Statuses', 'casecraft-ai' ); ?></option>
				<?php foreach ( $labels as $value => $label ) : ?>
					<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $status_filter, $value ); ?>>
						<?php echo esc_html( $label ); ?>
					</option>
				<?php endforeach; ?>
			</select>

			<label for="casecraft-ai-design-key-search" class="screen-reader-text"><?php esc_html_e( 'Search by design key', 'casecraft-ai' ); ?></label>
			<input
				type="search"
				id="casecraft-ai-design-key-search"
				name="design_key"
				value="<?php echo esc_attr( $key_search ); ?>"
				placeholder="<?php esc_attr_e( 'Design key…', 'casecraft-ai' ); ?>"
			/>

			<button type="submit" class="button"><?php esc_html_e( 'Filter', 'casecraft-ai' ); ?></button>

			<?php if ( '' !== $status_filter || '' !== $key_search ) : ?>
				<a class="button button-link" href="<?php echo esc_url( $this->screen_url() ); ?>"><?php esc_html_e( 'Clear', 'casecraft-ai' ); ?></a>
			<?php endif; ?>
		</form>
		<?php
	}

	/**
	 * Renders one designs row.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $design Design row.
	 */
	private function render_row( array $design ): void {
		$id = (int) $design['id'];

		$preview_url = '' !== $design['preview_path']
			? CaseCraft_AI_Storage::url_for_relative( $design['preview_path'] )
			: '';

		$model_name = '';

		if ( (int) $design['model_id'] > 0 ) {
			$model       = $this->models->get( (int) $design['model_id'] );
			$model_name  = $model ? (string) $model['name'] : '';
		}

		$customer = $this->resolve_customer_label( (int) $design['user_id'] );

		$download_url = wp_nonce_url(
			add_query_arg(
				array(
					'action' => 'casecraft_ai_download_design',
					'design' => $id,
				),
				admin_url( 'admin-post.php' )
			),
			'casecraft_ai_download_design_' . $id
		);

		?>
		<tr data-design-id="<?php echo esc_attr( (string) $id ); ?>">
			<td class="casecraft-ai-col-logo">
				<?php if ( $preview_url ) : ?>
					<a href="<?php echo esc_url( $preview_url ); ?>" target="_blank" rel="noopener">
						<img src="<?php echo esc_url( $preview_url ); ?>" alt="" width="40" height="40" class="casecraft-ai-logo-thumb" />
					</a>
				<?php else : ?>
					<span class="casecraft-ai-logo-placeholder" aria-hidden="true">&mdash;</span>
				<?php endif; ?>
			</td>
			<td><code><?php echo esc_html( substr( (string) $design['design_key'], 0, 13 ) . '…' ); ?></code></td>
			<td><?php echo esc_html( '' !== $design['product_name'] ? (string) $design['product_name'] : __( '—', 'casecraft-ai' ) ); ?></td>
			<td><?php echo esc_html( '' !== $model_name ? $model_name : __( '—', 'casecraft-ai' ) ); ?></td>
			<td><?php echo esc_html( $customer ); ?></td>
			<td>
				<span class="casecraft-ai-status casecraft-ai-status--<?php echo esc_attr( (string) $design['status'] ); ?>">
					<?php echo esc_html( ucfirst( (string) $design['status'] ) ); ?>
				</span>
			</td>
			<td><?php echo esc_html( $this->format_created( (string) $design['created_at'] ) ); ?></td>
			<td class="casecraft-ai-row-actions">
				<a class="button button-small button-primary" href="<?php echo esc_url( $download_url ); ?>">
					<?php '' !== $design['print_path'] ? esc_html_e( 'Print PNG', 'casecraft-ai' ) : esc_html_e( 'Preview PNG', 'casecraft-ai' ); ?>
				</a>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="casecraft-ai-inline-form" onsubmit="return confirm('<?php echo esc_js( __( 'Delete this design and its files? This cannot be undone.', 'casecraft-ai' ) ); ?>');">
					<input type="hidden" name="action" value="casecraft_ai_delete_design" />
					<input type="hidden" name="design_id" value="<?php echo esc_attr( (string) $id ); ?>" />
					<?php wp_nonce_field( 'casecraft_ai_delete_design_' . $id ); ?>
					<button type="submit" class="button button-small button-link-delete"><?php esc_html_e( 'Delete', 'casecraft-ai' ); ?></button>
				</form>
			</td>
		</tr>
		<?php
	}

	/**
	 * Renders pagination links.
	 *
	 * @since 1.0.0
	 *
	 * @param int $page  Current page.
	 * @param int $total Total rows.
	 */
	private function render_pagination( int $page, int $total ): void {
		$pages = (int) ceil( $total / self::PER_PAGE );

		if ( $pages <= 1 ) {
			return;
		}

		$links = paginate_links(
			array(
				'base'      => $this->screen_url( array( 'design_page' => '%_%' ) ),
				'format'    => '&design_page=%#%',
				'current'   => $page,
				'total'     => $pages,
				'prev_text' => __( '← Previous', 'casecraft-ai' ),
				'next_text' => __( 'Next →', 'casecraft-ai' ),
			)
		);

		if ( $links ) {
			printf( '<div class="tablenav"><div class="tablenav-pages">%s</div></div>', wp_kses_post( $links ) );
		}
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
			'design_deleted'       => array( 'success', __( 'Design deleted.', 'casecraft-ai' ) ),
			'design_not_found'     => array( 'error', __( 'Design not found.', 'casecraft-ai' ) ),
			'design_delete_failed' => array( 'error', __( 'The design could not be deleted. Please try again.', 'casecraft-ai' ) ),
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
	 * Human label for the design owner.
	 *
	 * @since 1.0.0
	 *
	 * @param int $user_id Owner ID (0 = guest).
	 */
	private function resolve_customer_label( int $user_id ): string {
		if ( 0 === $user_id ) {
			return __( 'Guest', 'casecraft-ai' );
		}

		$user = get_userdata( $user_id );

		if ( false === $user ) {
			return sprintf(
				/* translators: %d: user ID of a deleted account. */
				__( 'User #%d (deleted)', 'casecraft-ai' ),
				$user_id
			);
		}

		return $user->display_name;
	}

	/**
	 * Formats a UTC timestamp for the site timezone/locale.
	 *
	 * @since 1.0.0
	 *
	 * @param string $utc MySQL datetime in UTC.
	 */
	private function format_created( string $utc ): string {
		if ( '' === $utc ) {
			return '—';
		}

		$local = get_date_from_gmt( $utc, 'U' );

		return (string) date_i18n( get_option( 'date_format', 'Y-m-d' ) . ' H:i', $local );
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
