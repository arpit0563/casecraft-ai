<?php
/**
 * CaseCraft AI brand repository.
 *
 * Data-access layer for the `casecraft_brands` table. Implements the
 * contract consumed by the Brands admin module, the REST catalog, and
 * the product tab:
 *
 *   get_all(): array<int, array<string, mixed>>  rows incl. models_count
 *   get( int $id ): ?array<string, mixed>
 *   create( array $data ): int|\WP_Error
 *   update( int $id, array $data ): bool|\WP_Error
 *   delete( int $id ): bool|\WP_Error
 *   count_models( int $brand_id ): int
 *   flush_cache(): void
 *
 * Rules:
 *  - Every statement is prepared; every input sanitized at this boundary
 *    so callers cannot smuggle SQL through any path.
 *  - Slugs are unique; collisions surface as WP_Error('duplicate_slug').
 *  - Deletion re-verifies referential integrity even though the admin UI
 *    already checks it (defense in depth).
 *  - The list is cached in a transient when the catalog-cache setting is
 *    on; every mutation busts the cache immediately.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only valid when loaded through the main plugin bootstrap.
defined( 'CASECRAFT_AI_VERSION' ) || exit;

/**
 * Class CaseCraft_AI_Brand_Repository
 *
 * @since 1.0.0
 */
final class CaseCraft_AI_Brand_Repository {

	/**
	 * Transient key for the cached brand list.
	 *
	 * @since 1.0.0
	 */
	private const CACHE_KEY = 'casecraft_ai_brands_all';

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
	 * All brands with their model counts, in storefront order.
	 *
	 * The count uses a correlated subquery so the statement is safe under
	 * ONLY_FULL_GROUP_BY on any MySQL flavor.
	 *
	 * @since 1.0.0
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function get_all(): array {
		if ( $this->cache_enabled() ) {
			$cached = get_transient( self::CACHE_KEY );

			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		global $wpdb;

		$table_brands = CaseCraft_AI_Database::table( 'brands' );
		$table_models = CaseCraft_AI_Database::table( 'models' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table; object cache unsuitable for relational listings.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT b.*, ( SELECT COUNT( m.id ) FROM {$table_models} m WHERE m.brand_id = b.id ) AS models_count
				 FROM {$table_brands} b
				 ORDER BY b.sort_order ASC, b.name ASC" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names are trusted constants.
			),
			ARRAY_A
		);

		$brands = array_map( array( $this, 'normalize_row' ), is_array( $rows ) ? $rows : array() );

		if ( $this->cache_enabled() ) {
			set_transient( self::CACHE_KEY, $brands, $this->cache_ttl() );
		}

		return $brands;
	}

	/**
	 * One brand by ID.
	 *
	 * @since 1.0.0
	 *
	 * @param int $id Brand ID.
	 * @return array<string, mixed>|null
	 */
	public function get( int $id ): ?array {
		if ( 0 >= $id ) {
			return null;
		}

		global $wpdb;

		$table = CaseCraft_AI_Database::table( 'brands' );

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
	 * Number of models belonging to a brand.
	 *
	 * @since 1.0.0
	 *
	 * @param int $brand_id Brand ID.
	 */
	public function count_models( int $brand_id ): int {
		if ( 0 >= $brand_id ) {
			return 0;
		}

		global $wpdb;

		$table = CaseCraft_AI_Database::table( 'models' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		$count = $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT( id ) FROM {$table} WHERE brand_id = %d", $brand_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		return (int) $count;
	}

	/*
	|----------------------------------------------------------------------
	| Writes
	|----------------------------------------------------------------------
	*/

	/**
	 * Creates a brand.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $data Raw brand data.
	 * @return int|\WP_Error New brand ID, or error (missing_name|duplicate_slug|db_error).
	 */
	public function create( array $data ) {
		global $wpdb;

		$name = sanitize_text_field( (string) ( $data['name'] ?? '' ) );

		if ( '' === $name ) {
			return new WP_Error( 'missing_name', __( 'A brand name is required.', 'casecraft-ai' ) );
		}

		$slug = sanitize_title( (string) ( $data['slug'] ?? '' ) );

		if ( '' === $slug ) {
			$slug = sanitize_title( $name );
		}

		if ( $this->slug_exists( $slug, 0 ) ) {
			return new WP_Error( 'duplicate_slug', __( 'This brand slug is already in use.', 'casecraft-ai' ) );
		}

		$now = CaseCraft_AI_Helper::gm_timestamp();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		$inserted = $wpdb->insert(
			CaseCraft_AI_Database::table( 'brands' ),
			array(
				'name'               => $name,
				'slug'               => $slug,
				'logo_attachment_id' => absint( $data['logo_attachment_id'] ?? 0 ),
				'sort_order'         => max( 0, min( 65535, (int) ( $data['sort_order'] ?? 0 ) ) ),
				'is_enabled'         => CaseCraft_AI_Helper::parse_bool( $data['is_enabled'] ?? true ) ? 1 : 0,
				'created_at'         => $now,
				'updated_at'         => $now,
			),
			array( '%s', '%s', '%d', '%d', '%d', '%s', '%s' )
		);

		if ( false === $inserted ) {
			casecraft_ai()->log( 'Brand insert failed: ' . $wpdb->last_error, 'error' );

			return new WP_Error( 'db_error', __( 'The brand could not be saved.', 'casecraft-ai' ) );
		}

		$id = (int) $wpdb->insert_id;

		$this->flush_cache();

		/**
		 * Fires after a brand has been created.
		 *
		 * @since 1.0.0
		 *
		 * @param int                  $id   New brand ID.
		 * @param array<string, mixed> $data Normalized brand data.
		 */
		do_action( 'casecraft_ai_brand_created', $id, $this->get( $id ) );

		return $id;
	}

	/**
	 * Updates one or more fields of a brand.
	 *
	 * Only keys present in $data are written, so partial updates (e.g.
	 * status toggles) never disturb unrelated columns.
	 *
	 * @since 1.0.0
	 *
	 * @param int                  $id   Brand ID.
	 * @param array<string, mixed> $data Fields to change.
	 * @return bool|\WP_Error
	 */
	public function update( int $id, array $data ) {
		global $wpdb;

		if ( 0 >= $id || null === $this->get( $id ) ) {
			return new WP_Error( 'not_found', __( 'Brand not found.', 'casecraft-ai' ) );
		}

		$fields  = array();
		$formats = array();

		if ( array_key_exists( 'name', $data ) ) {
			$name = sanitize_text_field( (string) $data['name'] );

			if ( '' === $name ) {
				return new WP_Error( 'missing_name', __( 'A brand name is required.', 'casecraft-ai' ) );
			}

			$fields['name'] = $name;
			$formats[]      = '%s';
		}

		if ( array_key_exists( 'slug', $data ) ) {
			$slug = sanitize_title( (string) $data['slug'] );

			if ( '' === $slug ) {
				$current      = $this->get( $id );
				$slug         = sanitize_title( (string) ( $current['name'] ?? '' ) );
			}

			if ( $this->slug_exists( $slug, $id ) ) {
				return new WP_Error( 'duplicate_slug', __( 'This brand slug is already in use.', 'casecraft-ai' ) );
			}

			$fields['slug'] = $slug;
			$formats[]      = '%s';
		}

		if ( array_key_exists( 'logo_attachment_id', $data ) ) {
			$fields['logo_attachment_id'] = absint( $data['logo_attachment_id'] );
			$formats[]                    = '%d';
		}

		if ( array_key_exists( 'sort_order', $data ) ) {
			$fields['sort_order'] = max( 0, min( 65535, (int) $data['sort_order'] ) );
			$formats[]            = '%d';
		}

		if ( array_key_exists( 'is_enabled', $data ) ) {
			$fields['is_enabled'] = CaseCraft_AI_Helper::parse_bool( $data['is_enabled'] ) ? 1 : 0;
			$formats[]            = '%d';
		}

		if ( array() === $fields ) {
			return true;
		}

		$fields['updated_at'] = CaseCraft_AI_Helper::gm_timestamp();
		$formats[]            = '%s';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		$updated = $wpdb->update(
			CaseCraft_AI_Database::table( 'brands' ),
			$fields,
			array( 'id' => $id ),
			$formats,
			array( '%d' )
		);

		if ( false === $updated ) {
			casecraft_ai()->log( sprintf( 'Brand #%d update failed: %s', $id, $wpdb->last_error ), 'error' );

			return new WP_Error( 'db_error', __( 'The brand could not be updated.', 'casecraft-ai' ) );
		}

		$this->flush_cache();

		/**
		 * Fires after a brand has been updated.
		 *
		 * @since 1.0.0
		 *
		 * @param int                  $id     Brand ID.
		 * @param array<string, mixed> $fields Changed fields.
		 */
		do_action( 'casecraft_ai_brand_updated', $id, $fields );

		return true;
	}

	/**
	 * Deletes a brand.
	 *
	 * Refuses while the brand still owns models, even if the caller
	 * already checked — the repository is the final integrity gate.
	 *
	 * @since 1.0.0
	 *
	 * @param int $id Brand ID.
	 * @return bool|\WP_Error
	 */
	public function delete( int $id ) {
		global $wpdb;

		if ( 0 >= $id || null === $this->get( $id ) ) {
			return new WP_Error( 'not_found', __( 'Brand not found.', 'casecraft-ai' ) );
		}

		if ( $this->count_models( $id ) > 0 ) {
			return new WP_Error( 'has_models', __( 'Brands with models cannot be deleted.', 'casecraft-ai' ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		$deleted = $wpdb->delete(
			CaseCraft_AI_Database::table( 'brands' ),
			array( 'id' => $id ),
			array( '%d' )
		);

		if ( false === $deleted ) {
			casecraft_ai()->log( sprintf( 'Brand #%d delete failed: %s', $id, $wpdb->last_error ), 'error' );

			return new WP_Error( 'db_error', __( 'The brand could not be deleted.', 'casecraft-ai' ) );
		}

		$this->flush_cache();

		/**
		 * Fires after a brand has been deleted.
		 *
		 * @since 1.0.0
		 *
		 * @param int $id Deleted brand ID.
		 */
		do_action( 'casecraft_ai_brand_deleted', $id );

		return true;
	}

	/*
	|----------------------------------------------------------------------
	| Cache
	|----------------------------------------------------------------------
	*/

	/**
	 * Drops the cached brand list.
	 *
	 * Called automatically on every mutation; public so external events
	 * (e.g. settings resets, imports) can force a refresh.
	 *
	 * @since 1.0.0
	 */
	public function flush_cache(): void {
		delete_transient( self::CACHE_KEY );
	}

	/**
	 * Whether catalog caching is enabled.
	 *
	 * @since 1.0.0
	 */
	private function cache_enabled(): bool {
		return '1' === (string) CaseCraft_AI_Settings::get( 'cache_catalog', '1' );
	}

	/**
	 * Configured cache lifetime, bounded to a sane floor.
	 *
	 * @since 1.0.0
	 */
	private function cache_ttl(): int {
		return max( 60, (int) CaseCraft_AI_Settings::get( 'catalog_cache_ttl', 3600 ) );
	}

	/*
	|----------------------------------------------------------------------
	| Internals
	|----------------------------------------------------------------------
	*/

	/**
	 * Checks slug uniqueness, optionally excluding one row.
	 *
	 * @since 1.0.0
	 *
	 * @param string $slug       Candidate slug.
	 * @param int    $exclude_id Row to ignore (itself on update).
	 */
	private function slug_exists( string $slug, int $exclude_id ): bool {
		global $wpdb;

		$table = CaseCraft_AI_Database::table( 'brands' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		$found = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE slug = %s AND id != %d LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$slug,
				$exclude_id
			)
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
			'id'                 => (int) $row['id'],
			'name'               => (string) $row['name'],
			'slug'               => (string) $row['slug'],
			'logo_attachment_id' => (int) $row['logo_attachment_id'],
			'sort_order'         => (int) $row['sort_order'],
			'is_enabled'         => (int) $row['is_enabled'],
			'created_at'         => (string) $row['created_at'],
			'updated_at'         => (string) $row['updated_at'],
		);

		if ( array_key_exists( 'models_count', $row ) ) {
			$normalized['models_count'] = (int) $row['models_count'];
		}

		return $normalized;
	}
}
