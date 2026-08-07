<?php
/**
 * CaseCraft AI design repository.
 *
 * Data-access layer for the `casecraft_designs` table — the most
 * security-sensitive repository in the plugin. It stores customer
 * artwork (design JSON), preview/print artifact paths, and the linkage
 * to users, guests, products, models, carts and orders.
 *
 * Security primitives implemented here:
 *  - Public access is keyed on `design_key` (UUID v4). Numeric IDs never
 *    serve as public identifiers.
 *  - Guest ownership is proven with a SHA-256-hashed session token; the
 *    raw token only ever exists client-side. Comparison is constant-time.
 *  - Stored artifact paths are re-validated against the storage safety
 *    rules on every write (defense in depth).
 *  - Design JSON must be parseable JSON before it is stored.
 *
 * Design rows are never cached: they are per-customer, mutable, and
 * read-mostly only in short-lived flows.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only valid when loaded through the main plugin bootstrap.
defined( 'CASECRAFT_AI_VERSION' ) || exit;

/**
 * Class CaseCraft_AI_Design_Repository
 *
 * @since 1.0.0
 */
final class CaseCraft_AI_Design_Repository {

	/**
	 * Allowed lifecycle statuses.
	 *
	 * draft   → in progress / attached to a cart, not yet ordered.
	 * saved   → stored in a customer account for later use.
	 * ordered → attached to a placed order; retention never touches it.
	 *
	 * @since 1.0.0
	 * @var string[]
	 */
	public const STATUSES = array( 'draft', 'saved', 'ordered' );

	/**
	 * Batch size for the retention sweep.
	 *
	 * @since 1.0.0
	 */
	private const SWEEP_BATCH = 100;

	/**
	 * Constructor: self-heals the schema once per request (memoized).
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		CaseCraft_AI_Database::ensure_ready();
	}

	/*
	|----------------------------------------------------------------------
	| Reads
	|----------------------------------------------------------------------
	*/

	/**
	 * Fetches a design by its public UUID key.
	 *
	 * @since 1.0.0
	 *
	 * @param string $design_key Public design key.
	 * @return array<string, mixed>|null
	 */
	public function get_by_key( string $design_key ): ?array {
		$design_key = strtolower( trim( $design_key ) );

		if ( ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $design_key ) ) {
			return null;
		}

		global $wpdb;

		$table = CaseCraft_AI_Database::table( 'designs' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE design_key = %s LIMIT 1", $design_key ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);

		if ( ! is_array( $row ) ) {
			return null;
		}

		return $this->normalize_row( $row );
	}

	/**
	 * Fetches a design by its internal ID (admin/order contexts only).
	 *
	 * @since 1.0.0
	 *
	 * @param int $id Design ID.
	 * @return array<string, mixed>|null
	 */
	public function get( int $id ): ?array {
		if ( 0 >= $id ) {
			return null;
		}

		global $wpdb;

		$table = CaseCraft_AI_Database::table( 'designs' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d LIMIT 1", $id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);

		if ( ! is_array( $row ) ) {
			return null;
		}

		return $this->normalize_row( $row );
	}

	/**
	 * Paginated listing for the admin Designs screen.
	 *
	 * Supported args: status, user_id, product_id, design_key (exact),
	 * per_page, page. Newest first. Rows carry product_name when the
	 * product post still exists.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $args Filters + pagination.
	 * @return array<int, array<string, mixed>>
	 */
	public function list( array $args = array() ): array {
		global $wpdb;

		$table = CaseCraft_AI_Database::table( 'designs' );

		$where  = array( '1=1' );
		$params = array();

		if ( ! empty( $args['status'] ) && in_array( $args['status'], self::STATUSES, true ) ) {
			$where[]  = 'd.status = %s';
			$params[] = (string) $args['status'];
		}

		if ( isset( $args['user_id'] ) && (int) $args['user_id'] >= 0 && '' !== (string) $args['user_id'] ) {
			$where[]  = 'd.user_id = %d';
			$params[] = (int) $args['user_id'];
		}

		if ( ! empty( $args['product_id'] ) ) {
			$where[]  = 'd.product_id = %d';
			$params[] = absint( $args['product_id'] );
		}

		if ( ! empty( $args['design_key'] ) ) {
			$where[]  = 'd.design_key = %s';
			$params[] = strtolower( sanitize_text_field( (string) $args['design_key'] ) );
		}

		$per_page = max( 1, min( 200, (int) ( $args['per_page'] ?? 20 ) ) );
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
		$offset   = ( $page - 1 ) * $per_page;

		$params[] = $per_page;
		$params[] = $offset;

		$sql = "SELECT d.*, p.post_title AS product_name
		        FROM {$table} d
		        LEFT JOIN {$wpdb->posts} p ON p.ID = d.product_id
		        WHERE " . implode( ' AND ', $where ) . '
		        ORDER BY d.created_at DESC
		        LIMIT %d OFFSET %d';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Custom table; statement assembled from fixed fragments + prepared placeholders.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		return array_map( array( $this, 'normalize_row' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Total row count matching the same filters as list().
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $args Filters (pagination ignored).
	 */
	public function count( array $args = array() ): int {
		global $wpdb;

		$table = CaseCraft_AI_Database::table( 'designs' );

		$where  = array( '1=1' );
		$params = array();

		if ( ! empty( $args['status'] ) && in_array( $args['status'], self::STATUSES, true ) ) {
			$where[]  = 'status = %s';
			$params[] = (string) $args['status'];
		}

		if ( isset( $args['user_id'] ) && (int) $args['user_id'] >= 0 && '' !== (string) $args['user_id'] ) {
			$where[]  = 'user_id = %d';
			$params[] = (int) $args['user_id'];
		}

		if ( ! empty( $args['product_id'] ) ) {
			$where[]  = 'product_id = %d';
			$params[] = absint( $args['product_id'] );
		}

		$sql = "SELECT COUNT( id ) FROM {$table} WHERE " . implode( ' AND ', $where );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Custom table; fixed fragments + prepared placeholders.
		$count = $wpdb->get_var( $params ? $wpdb->prepare( $sql, $params ) : $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		return (int) $count;
	}

	/**
	 * Designs saved in a customer account.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $user_id Account ID.
	 * @param string $status  Status filter (defaults to saved).
	 * @return array<int, array<string, mixed>>
	 */
	public function get_for_user( int $user_id, string $status = 'saved' ): array {
		if ( 0 >= $user_id || ! in_array( $status, self::STATUSES, true ) ) {
			return array();
		}

		global $wpdb;

		$table = CaseCraft_AI_Database::table( 'designs' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE user_id = %d AND status = %s ORDER BY updated_at DESC LIMIT 100", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$user_id,
				$status
			),
			ARRAY_A
		);

		return array_map( array( $this, 'normalize_row' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Finds the design attached to a cart item key.
	 *
	 * @since 1.0.0
	 *
	 * @param string $cart_item_key WooCommerce cart item key.
	 * @return array<string, mixed>|null
	 */
	public function find_by_cart_item( string $cart_item_key ): ?array {
		$cart_item_key = sanitize_text_field( $cart_item_key );

		if ( '' === $cart_item_key ) {
			return null;
		}

		global $wpdb;

		$table = CaseCraft_AI_Database::table( 'designs' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE cart_item_key = %s ORDER BY updated_at DESC LIMIT 1", $cart_item_key ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);

		return is_array( $row ) ? $this->normalize_row( $row ) : null;
	}

	/**
	 * Status distribution for the dashboard.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, int>
	 */
	public function status_counts(): array {
		global $wpdb;

		$table = CaseCraft_AI_Database::table( 'designs' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table; trusted constant table name.
		$rows = $wpdb->get_results( "SELECT status, COUNT( id ) AS total FROM {$table} GROUP BY status", ARRAY_A );

		$counts = array_fill_keys( self::STATUSES, 0 );

		foreach ( (array) $rows as $row ) {
			if ( isset( $counts[ $row['status'] ] ) ) {
				$counts[ $row['status'] ] = (int) $row['total'];
			}
		}

		return $counts;
	}

	/*
	|----------------------------------------------------------------------
	| Access control
	|----------------------------------------------------------------------
	*/

	/**
	 * Whether a requester owns a design.
	 *
	 * Account designs: user IDs must match. Guest designs: the raw guest
	 * token must hash to the stored token (constant-time comparison).
	 * Admin contexts bypass this via capability checks in the controller,
	 * never here.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $design        Design row.
	 * @param int                  $user_id       Requesting user (0 = logged out).
	 * @param string               $raw_guest_token Raw guest token presented by the client ('' when none).
	 */
	public function user_can_access( array $design, int $user_id, string $raw_guest_token ): bool {
		$owner_id = (int) $design['user_id'];

		if ( $owner_id > 0 ) {
			return $user_id > 0 && $user_id === $owner_id;
		}

		$stored_token = (string) $design['session_token'];

		if ( '' === $stored_token || '' === $raw_guest_token ) {
			return false;
		}

		return hash_equals( $stored_token, CaseCraft_AI_Security::hash_token( $raw_guest_token ) );
	}

	/*
	|----------------------------------------------------------------------
	| Writes
	|----------------------------------------------------------------------
	*/

	/**
	 * Creates a design row.
	 *
	 * Expected $data:
	 *  - design_json   string  Valid JSON (required).
	 *  - product_id    int     (optional).
	 *  - model_id      int     (optional, validated when > 0).
	 *  - user_id       int     Account owner, or 0 for guests.
	 *  - session_token string  HASHED guest token ('' for account designs).
	 *  - status        string  One of STATUSES (default draft).
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $data Design data.
	 * @return array{ id: int, design_key: string }|\WP_Error
	 */
	public function create( array $data ) {
		global $wpdb;

		$json = (string) ( $data['design_json'] ?? '' );

		if ( '' === $json || null === json_decode( $json ) ) {
			return new WP_Error( 'invalid_json', __( 'Design data must be valid JSON.', 'casecraft-ai' ) );
		}

		$model_id = absint( $data['model_id'] ?? 0 );

		if ( $model_id > 0 && ! $this->model_exists( $model_id ) ) {
			return new WP_Error( 'invalid_model', __( 'The selected phone model does not exist.', 'casecraft-ai' ) );
		}

		$status = (string) ( $data['status'] ?? 'draft' );

		if ( ! in_array( $status, self::STATUSES, true ) ) {
			$status = 'draft';
		}

		$now = CaseCraft_AI_Helper::gm_timestamp();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		$inserted = $wpdb->insert(
			CaseCraft_AI_Database::table( 'designs' ),
			array(
				'design_key'    => CaseCraft_AI_Security::generate_design_key(),
				'user_id'       => absint( $data['user_id'] ?? 0 ),
				'session_token' => (string) ( $data['session_token'] ?? '' ),
				'product_id'    => absint( $data['product_id'] ?? 0 ),
				'model_id'      => $model_id,
				'design_json'   => $json,
				'preview_path'  => '',
				'print_path'    => '',
				'status'        => $status,
				'cart_item_key' => sanitize_text_field( (string) ( $data['cart_item_key'] ?? '' ) ),
				'created_at'    => $now,
				'updated_at'    => $now,
			),
			array( '%s', '%d', '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		if ( false === $inserted ) {
			casecraft_ai()->log( 'Design insert failed: ' . $wpdb->last_error, 'error' );

			return new WP_Error( 'db_error', __( 'The design could not be saved.', 'casecraft-ai' ) );
		}

		$id  = (int) $wpdb->insert_id;
		$row = $this->get( $id );

		/**
		 * Fires after a design has been created.
		 *
		 * @since 1.0.0
		 *
		 * @param int                  $id     Design ID.
		 * @param array<string, mixed> $design Normalized design row.
		 */
		do_action( 'casecraft_ai_design_created', $id, $row );

		return array(
			'id'         => $id,
			'design_key' => (string) ( $row['design_key'] ?? '' ),
		);
	}

	/**
	 * Updates whitelisted fields of a design.
	 *
	 * Accepted keys: design_json, model_id, status, preview_path,
	 * print_path, cart_item_key. Artifact paths are re-validated against
	 * the storage safety rules before persisting.
	 *
	 * @since 1.0.0
	 *
	 * @param int                  $id   Design ID.
	 * @param array<string, mixed> $data Fields to change.
	 * @return bool|\WP_Error
	 */
	public function update( int $id, array $data ) {
		global $wpdb;

		if ( 0 >= $id || null === $this->get( $id ) ) {
			return new WP_Error( 'not_found', __( 'Design not found.', 'casecraft-ai' ) );
		}

		$fields  = array();
		$formats = array();

		if ( array_key_exists( 'design_json', $data ) ) {
			$json = (string) $data['design_json'];

			if ( '' === $json || null === json_decode( $json ) ) {
				return new WP_Error( 'invalid_json', __( 'Design data must be valid JSON.', 'casecraft-ai' ) );
			}

			$fields['design_json'] = $json;
			$formats[]             = '%s';
		}

		if ( array_key_exists( 'model_id', $data ) ) {
			$model_id = absint( $data['model_id'] );

			if ( $model_id > 0 && ! $this->model_exists( $model_id ) ) {
				return new WP_Error( 'invalid_model', __( 'The selected phone model does not exist.', 'casecraft-ai' ) );
			}

			$fields['model_id'] = $model_id;
			$formats[]          = '%d';
		}

		if ( array_key_exists( 'status', $data ) ) {
			$status = (string) $data['status'];

			if ( ! in_array( $status, self::STATUSES, true ) ) {
				return new WP_Error( 'invalid_status', __( 'Unknown design status.', 'casecraft-ai' ) );
			}

			$fields['status'] = $status;
			$formats[]        = '%s';
		}

		foreach ( array( 'preview_path', 'print_path' ) as $path_key ) {
			if ( array_key_exists( $path_key, $data ) ) {
				$path = (string) $data[ $path_key ];

				if ( '' !== $path && ! CaseCraft_AI_Storage::is_safe_relative_path( $path ) ) {
					return new WP_Error( 'unsafe_path', __( 'Refusing to store an unsafe artifact path.', 'casecraft-ai' ) );
				}

				$fields[ $path_key ] = $path;
				$formats[]           = '%s';
			}
		}

		if ( array_key_exists( 'cart_item_key', $data ) ) {
			$fields['cart_item_key'] = sanitize_text_field( (string) $data['cart_item_key'] );
			$formats[]               = '%s';
		}

		if ( array() === $fields ) {
			return true;
		}

		$fields['updated_at'] = CaseCraft_AI_Helper::gm_timestamp();
		$formats[]            = '%s';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		$updated = $wpdb->update(
			CaseCraft_AI_Database::table( 'designs' ),
			$fields,
			array( 'id' => $id ),
			$formats,
			array( '%d' )
		);

		if ( false === $updated ) {
			casecraft_ai()->log( sprintf( 'Design #%d update failed: %s', $id, $wpdb->last_error ), 'error' );

			return new WP_Error( 'db_error', __( 'The design could not be updated.', 'casecraft-ai' ) );
		}

		/**
		 * Fires after a design has been updated.
		 *
		 * @since 1.0.0
		 *
		 * @param int                  $id     Design ID.
		 * @param array<string, mixed> $fields Changed fields.
		 */
		do_action( 'casecraft_ai_design_updated', $id, $fields );

		return true;
	}

	/**
	 * Deletes a design and its stored artifacts.
	 *
	 * @since 1.0.0
	 *
	 * @param int $id Design ID.
	 * @return bool|\WP_Error
	 */
	public function delete( int $id ) {
		global $wpdb;

		$design = ( 0 < $id ) ? $this->get( $id ) : null;

		if ( null === $design ) {
			return new WP_Error( 'not_found', __( 'Design not found.', 'casecraft-ai' ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		$deleted = $wpdb->delete(
			CaseCraft_AI_Database::table( 'designs' ),
			array( 'id' => $id ),
			array( '%d' )
		);

		if ( false === $deleted ) {
			casecraft_ai()->log( sprintf( 'Design #%d delete failed: %s', $id, $wpdb->last_error ), 'error' );

			return new WP_Error( 'db_error', __( 'The design could not be deleted.', 'casecraft-ai' ) );
		}

		foreach ( array( 'preview_path', 'print_path' ) as $path_key ) {
			if ( '' !== (string) $design[ $path_key ] ) {
				CaseCraft_AI_Storage::delete_file( (string) $design[ $path_key ] );
			}
		}

		/**
		 * Fires after a design has been deleted.
		 *
		 * @since 1.0.0
		 *
		 * @param int $id Deleted design ID.
		 */
		do_action( 'casecraft_ai_design_deleted', $id );

		return true;
	}

	/*
	|----------------------------------------------------------------------
	| Retention
	|----------------------------------------------------------------------
	*/

	/**
	 * Deletes draft designs older than the retention window.
	 *
	 * Only `draft` status is swept: `saved` belongs to customer accounts
	 * and `ordered` is production data. Artifacts are removed alongside
	 * rows. Runs in bounded batches so cron stays light on busy stores.
	 *
	 * @since 1.0.0
	 *
	 * @param int $retention_days Age threshold in days.
	 * @return int Number of designs removed in this batch.
	 */
	public function delete_expired_drafts( int $retention_days ): int {
		if ( $retention_days <= 0 ) {
			return 0;
		}

		global $wpdb;

		$table = CaseCraft_AI_Database::table( 'designs' );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $retention_days * DAY_IN_SECONDS ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, preview_path, print_path FROM {$table} WHERE status = %s AND updated_at < %s LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'draft',
				$cutoff,
				self::SWEEP_BATCH
			),
			ARRAY_A
		);

		$removed = 0;

		foreach ( (array) $rows as $row ) {
			$result = $this->delete( (int) $row['id'] );

			if ( ! is_wp_error( $result ) && $result ) {
				++$removed;
			}
		}

		if ( $removed > 0 ) {
			casecraft_ai()->log( sprintf( 'Retention sweep removed %d expired draft design(s).', $removed ) );
		}

		return $removed;
	}

	/*
	|----------------------------------------------------------------------
	| Internals
	|----------------------------------------------------------------------
	*/

	/**
	 * Verifies a model ID exists.
	 *
	 * @since 1.0.0
	 */
	private function model_exists( int $model_id ): bool {
		global $wpdb;

		$table = CaseCraft_AI_Database::table( 'models' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		$found = $wpdb->get_var(
			$wpdb->prepare( "SELECT id FROM {$table} WHERE id = %d LIMIT 1", $model_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		return null !== $found;
	}

	/**
	 * Casts a raw database row into the canonical typed shape.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $row Raw row.
	 * @return array<string, mixed>
	 */
	private function normalize_row( array $row ): array {
		$normalized = array(
			'id'            => (int) $row['id'],
			'design_key'    => (string) $row['design_key'],
			'user_id'       => (int) $row['user_id'],
			'session_token' => (string) $row['session_token'],
			'product_id'    => (int) $row['product_id'],
			'model_id'      => (int) $row['model_id'],
			'design_json'   => (string) $row['design_json'],
			'preview_path'  => (string) $row['preview_path'],
			'print_path'    => (string) $row['print_path'],
			'status'        => (string) $row['status'],
			'cart_item_key' => (string) $row['cart_item_key'],
			'created_at'    => (string) $row['created_at'],
			'updated_at'    => (string) $row['updated_at'],
		);

		if ( array_key_exists( 'product_name', $row ) ) {
			$normalized['product_name'] = (string) $row['product_name'];
		}

		return $normalized;
	}
}
