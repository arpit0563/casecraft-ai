<?php
/**
 * CaseCraft AI model repository.
 *
 * Data-access layer for the `casecraft_models` table. Implements the
 * contract consumed by the Models admin module and adds the catalog
 * queries the REST API and product page rely on:
 *
 *   get_all( array $args = [] ): array    rows incl. brand_name, mockup_name
 *   get( int $id ): ?array
 *   create( array $data ): int|\WP_Error
 *   update( int $id, array $data ): bool|\WP_Error
 *   delete( int $id ): bool|\WP_Error
 *   count_designs( int $model_id ): int
 *   get_enabled_for_product( int $product_id ): array
 *   flush_cache(): void
 *
 * Caching strategy: ONE cached full list (JOINed, storefront order).
 * Filtered variants (per brand, enabled-only, whitelists) are derived
 * from the cached list in PHP, so the database sees at most one listing
 * query per request regardless of how many screens consume it.
 *
 * Integrity rules:
 *  - Slugs unique within a brand; collisions → WP_Error('duplicate_slug').
 *  - brand_id / mockup_id validated against their tables on write.
 *  - Deletion refused while customer designs reference the model
 *    (defense in depth — the repository is the final gate).
 *  - Model mutations also bust the BRANDS cache because it carries
 *    models_count.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only valid when loaded through the main plugin bootstrap.
defined( 'CASECRAFT_AI_VERSION' ) || exit;

/**
 * Class CaseCraft_AI_Model_Repository
 *
 * @since 1.0.0
 */
final class CaseCraft_AI_Model_Repository {

	/**
	 * Transient key for the cached full model list.
	 *
	 * @since 1.0.0
	 */
	private const CACHE_KEY = 'casecraft_ai_models_all';

	/**
	 * Brands cache key (mirrored here so model mutations can bust it —
	 * the brand list carries per-brand models_count).
	 *
	 * @since 1.0.0
	 */
	private const BRANDS_CACHE_KEY = 'casecraft_ai_brands_all';

	/**
	 * Maximum accepted physical print dimension (mm).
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
	 * Models with JOINed brand/mockup names, optionally filtered.
	 *
	 * Supported args:
	 *  - brand_id     int   Restrict to one brand.
	 *  - enabled_only bool  Only models with is_enabled = 1.
	 *  - with_mockup  bool  Only models with a mockup assigned.
	 *  - ids          int[] Whitelist of model IDs.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $args Filters.
	 * @return array<int, array<string, mixed>>
	 */
	public function get_all( array $args = array() ): array {
		$rows = $this->get_full_list();

		$brand_id     = isset( $args['brand_id'] ) ? (int) $args['brand_id'] : 0;
		$enabled_only = ! empty( $args['enabled_only'] );
		$with_mockup  = ! empty( $args['with_mockup'] );
		$ids          = isset( $args['ids'] ) && is_array( $args['ids'] ) ? array_map( 'absint', $args['ids'] ) : array();

		foreach ( $rows as $index => $row ) {
			if ( $brand_id > 0 && (int) $row['brand_id'] !== $brand_id ) {
				unset( $rows[ $index ] );
				continue;
			}

			if ( $enabled_only && 1 !== (int) $row['is_enabled'] ) {
				unset( $rows[ $index ] );
				continue;
			}

			if ( $with_mockup && 0 >= (int) $row['mockup_id'] ) {
				unset( $rows[ $index ] );
				continue;
			}

			if ( array() !== $ids && ! in_array( (int) $row['id'], $ids, true ) ) {
				unset( $rows[ $index ] );
				continue;
			}
		}

		return array_values( $rows );
	}

	/**
	 * One model by ID.
	 *
	 * @since 1.0.0
	 *
	 * @param int $id Model ID.
	 * @return array<string, mixed>|null
	 */
	public function get( int $id ): ?array {
		if ( 0 >= $id ) {
			return null;
		}

		global $wpdb;

		$table = CaseCraft_AI_Database::table( 'models' );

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
	 * Number of customer designs referencing a model.
	 *
	 * @since 1.0.0
	 *
	 * @param int $model_id Model ID.
	 */
	public function count_designs( int $model_id ): int {
		if ( 0 >= $model_id ) {
			return 0;
		}

		global $wpdb;

		$table = CaseCraft_AI_Database::table( 'designs' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		$count = $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT( id ) FROM {$table} WHERE model_id = %d", $model_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		return (int) $count;
	}

	/**
	 * Storefront catalog for one product.
	 *
	 * Returns enabled models that have a mockup assigned, restricted by
	 * the product's optional whitelist meta. This is the exact dataset the
	 * designer's brand/model pickers render.
	 *
	 * @since 1.0.0
	 *
	 * @param int $product_id WooCommerce product ID.
	 * @return array<int, array<string, mixed>>
	 */
	public function get_enabled_for_product( int $product_id ): array {
		$args = array(
			'enabled_only' => true,
			'with_mockup'  => true,
		);

		$allowed = CaseCraft_AI_Helper::get_allowed_model_ids( $product_id );

		if ( array() !== $allowed ) {
			$args['ids'] = $allowed;
		}

		return $this->get_all( $args );
	}

	/*
	|----------------------------------------------------------------------
	| Writes
	|----------------------------------------------------------------------
	*/

	/**
	 * Creates a model.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $data Raw model data.
	 * @return int|\WP_Error New model ID, or error
	 *                       (missing_name|invalid_brand|invalid_mockup|duplicate_slug|db_error).
	 */
	public function create( array $data ) {
		global $wpdb;

		$name = sanitize_text_field( (string) ( $data['name'] ?? '' ) );

		if ( '' === $name ) {
			return new WP_Error( 'missing_name', __( 'A model name is required.', 'casecraft-ai' ) );
		}

		$brand_id  = absint( $data['brand_id'] ?? 0 );
		$mockup_id = absint( $data['mockup_id'] ?? 0 );

		if ( 0 >= $brand_id || ! $this->brand_exists( $brand_id ) ) {
			return new WP_Error( 'invalid_brand', __( 'Select a valid brand.', 'casecraft-ai' ) );
		}

		if ( $mockup_id > 0 && ! $this->mockup_exists( $mockup_id ) ) {
			return new WP_Error( 'invalid_mockup', __( 'The selected mockup does not exist.', 'casecraft-ai' ) );
		}

		$slug = sanitize_title( (string) ( $data['slug'] ?? '' ) );

		if ( '' === $slug ) {
			$slug = sanitize_title( $name );
		}

		if ( $this->slug_exists( $slug, $brand_id, 0 ) ) {
			return new WP_Error( 'duplicate_slug', __( 'This model slug already exists for the selected brand.', 'casecraft-ai' ) );
		}

		$now = CaseCraft_AI_Helper::gm_timestamp();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		$inserted = $wpdb->insert(
			CaseCraft_AI_Database::table( 'models' ),
			array(
				'brand_id'        => $brand_id,
				'name'            => $name,
				'slug'            => $slug,
				'mockup_id'       => $mockup_id,
				'print_width_mm'  => $this->sanitize_decimal( $data['print_width_mm'] ?? 0, self::MAX_PRINT_MM ),
				'print_height_mm' => $this->sanitize_decimal( $data['print_height_mm'] ?? 0, self::MAX_PRINT_MM ),
				'extra_price'     => $this->sanitize_decimal( $data['extra_price'] ?? 0, self::MAX_PRICE ),
				'is_enabled'      => CaseCraft_AI_Helper::parse_bool( $data['is_enabled'] ?? true ) ? 1 : 0,
				'sort_order'      => max( 0, min( 65535, (int) ( $data['sort_order'] ?? 0 ) ) ),
				'created_at'      => $now,
				'updated_at'      => $now,
			),
			array( '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%d', '%d', '%s', '%s' )
		);

		if ( false === $inserted ) {
			casecraft_ai()->log( 'Model insert failed: ' . $wpdb->last_error, 'error' );

			return new WP_Error( 'db_error', __( 'The model could not be saved.', 'casecraft-ai' ) );
		}

		$id = (int) $wpdb->insert_id;

		$this->flush_cache();

		/**
		 * Fires after a model has been created.
		 *
		 * @since 1.0.0
		 *
		 * @param int $id New model ID.
		 */
		do_action( 'casecraft_ai_model_created', $id );

		return $id;
	}

	/**
	 * Updates one or more fields of a model.
	 *
	 * @since 1.0.0
	 *
	 * @param int                  $id   Model ID.
	 * @param array<string, mixed> $data Fields to change.
	 * @return bool|\WP_Error
	 */
	public function update( int $id, array $data ) {
		global $wpdb;

		$current = ( 0 < $id ) ? $this->get( $id ) : null;

		if ( null === $current ) {
			return new WP_Error( 'not_found', __( 'Model not found.', 'casecraft-ai' ) );
		}

		$fields  = array();
		$formats = array();

		if ( array_key_exists( 'name', $data ) ) {
			$name = sanitize_text_field( (string) $data['name'] );

			if ( '' === $name ) {
				return new WP_Error( 'missing_name', __( 'A model name is required.', 'casecraft-ai' ) );
			}

			$fields['name'] = $name;
			$formats[]      = '%s';
		}

		if ( array_key_exists( 'brand_id', $data ) ) {
			$brand_id = absint( $data['brand_id'] );

			if ( 0 >= $brand_id || ! $this->brand_exists( $brand_id ) ) {
				return new WP_Error( 'invalid_brand', __( 'Select a valid brand.', 'casecraft-ai' ) );
			}

			$fields['brand_id'] = $brand_id;
			$formats[]          = '%d';
		}

		if ( array_key_exists( 'slug', $data ) ) {
			$slug = sanitize_title( (string) $data['slug'] );

			if ( '' === $slug ) {
				$slug = sanitize_title( (string) $current['name'] );
			}

			$effective_brand = isset( $data['brand_id'] ) ? absint( $data['brand_id'] ) : (int) $current['brand_id'];

			if ( $this->slug_exists( $slug, $effective_brand, $id ) ) {
				return new WP_Error( 'duplicate_slug', __( 'This model slug already exists for the selected brand.', 'casecraft-ai' ) );
			}

			$fields['slug'] = $slug;
			$formats[]      = '%s';
		}

		if ( array_key_exists( 'mockup_id', $data ) ) {
			$mockup_id = absint( $data['mockup_id'] );

			if ( $mockup_id > 0 && ! $this->mockup_exists( $mockup_id ) ) {
				return new WP_Error( 'invalid_mockup', __( 'The selected mockup does not exist.', 'casecraft-ai' ) );
			}

			$fields['mockup_id'] = $mockup_id;
			$formats[]           = '%d';
		}

		foreach ( array( 'print_width_mm', 'print_height_mm' ) as $mm_key ) {
			if ( array_key_exists( $mm_key, $data ) ) {
				$fields[ $mm_key ] = $this->sanitize_decimal( $data[ $mm_key ], self::MAX_PRINT_MM );
				$formats[]         = '%s';
			}
		}

		if ( array_key_exists( 'extra_price', $data ) ) {
			$fields['extra_price'] = $this->sanitize_decimal( $data['extra_price'], self::MAX_PRICE );
			$formats[]             = '%s';
		}

		if ( array_key_exists( 'is_enabled', $data ) ) {
			$fields['is_enabled'] = CaseCraft_AI_Helper::parse_bool( $data['is_enabled'] ) ? 1 : 0;
			$formats[]            = '%d';
		}

		if ( array_key_exists( 'sort_order', $data ) ) {
			$fields['sort_order'] = max( 0, min( 65535, (int) $data['sort_order'] ) );
			$formats[]            = '%d';
		}

		if ( array() === $fields ) {
			return true;
		}

		$fields['updated_at'] = CaseCraft_AI_Helper::gm_timestamp();
		$formats[]            = '%s';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		$updated = $wpdb->update(
			CaseCraft_AI_Database::table( 'models' ),
			$fields,
			array( 'id' => $id ),
			$formats,
			array( '%d' )
		);

		if ( false === $updated ) {
			casecraft_ai()->log( sprintf( 'Model #%d update failed: %s', $id, $wpdb->last_error ), 'error' );

			return new WP_Error( 'db_error', __( 'The model could not be updated.', 'casecraft-ai' ) );
		}

		$this->flush_cache();

		/**
		 * Fires after a model has been updated.
		 *
		 * @since 1.0.0
		 *
		 * @param int                  $id     Model ID.
		 * @param array<string, mixed> $fields Changed fields.
		 */
		do_action( 'casecraft_ai_model_updated', $id, $fields );

		return true;
	}

	/**
	 * Deletes a model.
	 *
	 * Refused while customer designs reference the model.
	 *
	 * @since 1.0.0
	 *
	 * @param int $id Model ID.
	 * @return bool|\WP_Error
	 */
	public function delete( int $id ) {
		global $wpdb;

		if ( 0 >= $id || null === $this->get( $id ) ) {
			return new WP_Error( 'not_found', __( 'Model not found.', 'casecraft-ai' ) );
		}

		if ( $this->count_designs( $id ) > 0 ) {
			return new WP_Error( 'has_designs', __( 'Models referenced by customer designs cannot be deleted.', 'casecraft-ai' ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		$deleted = $wpdb->delete(
			CaseCraft_AI_Database::table( 'models' ),
			array( 'id' => $id ),
			array( '%d' )
		);

		if ( false === $deleted ) {
			casecraft_ai()->log( sprintf( 'Model #%d delete failed: %s', $id, $wpdb->last_error ), 'error' );

			return new WP_Error( 'db_error', __( 'The model could not be deleted.', 'casecraft-ai' ) );
		}

		$this->flush_cache();

		/**
		 * Fires after a model has been deleted.
		 *
		 * @since 1.0.0
		 *
		 * @param int $id Deleted model ID.
		 */
		do_action( 'casecraft_ai_model_deleted', $id );

		return true;
	}

	/*
	|----------------------------------------------------------------------
	| Cache
	|----------------------------------------------------------------------
	*/

	/**
	 * Drops the cached model list and the brands list (models_count).
	 *
	 * @since 1.0.0
	 */
	public function flush_cache(): void {
		delete_transient( self::CACHE_KEY );
		delete_transient( self::BRANDS_CACHE_KEY );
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

	/**
	 * Loads (and caches) the full JOINed model list.
	 *
	 * @since 1.0.0
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function get_full_list(): array {
		if ( $this->cache_enabled() ) {
			$cached = get_transient( self::CACHE_KEY );

			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		global $wpdb;

		$table_models  = CaseCraft_AI_Database::table( 'models' );
		$table_brands  = CaseCraft_AI_Database::table( 'brands' );
		$table_mockups = CaseCraft_AI_Database::table( 'mockups' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom tables; single cached listing query per request.
		$rows = $wpdb->get_results(
			"SELECT m.*, b.name AS brand_name, mo.name AS mockup_name
			 FROM {$table_models} m
			 LEFT JOIN {$table_brands} b ON b.id = m.brand_id
			 LEFT JOIN {$table_mockups} mo ON mo.id = m.mockup_id
			 ORDER BY m.sort_order ASC, m.name ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names are trusted constants.
			ARRAY_A
		);

		$models = array_map( array( $this, 'normalize_row' ), is_array( $rows ) ? $rows : array() );

		if ( $this->cache_enabled() ) {
			set_transient( self::CACHE_KEY, $models, $this->cache_ttl() );
		}

		return $models;
	}

	/*
	|----------------------------------------------------------------------
	| Internals
	|----------------------------------------------------------------------
	*/

	/**
	 * Verifies a brand ID exists.
	 *
	 * @since 1.0.0
	 */
	private function brand_exists( int $brand_id ): bool {
		global $wpdb;

		$table = CaseCraft_AI_Database::table( 'brands' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		$found = $wpdb->get_var(
			$wpdb->prepare( "SELECT id FROM {$table} WHERE id = %d LIMIT 1", $brand_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		return null !== $found;
	}

	/**
	 * Verifies a mockup ID exists.
	 *
	 * @since 1.0.0
	 */
	private function mockup_exists( int $mockup_id ): bool {
		global $wpdb;

		$table = CaseCraft_AI_Database::table( 'mockups' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		$found = $wpdb->get_var(
			$wpdb->prepare( "SELECT id FROM {$table} WHERE id = %d LIMIT 1", $mockup_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		return null !== $found;
	}

	/**
	 * Checks slug uniqueness within a brand.
	 *
	 * @since 1.0.0
	 *
	 * @param string $slug       Candidate slug.
	 * @param int    $brand_id   Brand scope.
	 * @param int    $exclude_id Row to ignore (itself on update).
	 */
	private function slug_exists( string $slug, int $brand_id, int $exclude_id ): bool {
		global $wpdb;

		$table = CaseCraft_AI_Database::table( 'models' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		$found = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE slug = %s AND brand_id = %d AND id != %d LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$slug,
				$brand_id,
				$exclude_id
			)
		);

		return null !== $found;
	}

	/**
	 * Bounded 2-decimal sanitizer for mm and price columns.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $value Raw value.
	 * @param float $max   Maximum allowed value.
	 */
	private function sanitize_decimal( $value, float $max ): string {
		if ( ! is_numeric( $value ) ) {
			return '0.00';
		}

		return number_format( max( 0.0, min( $max, (float) $value ) ), 2, '.', '' );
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
		return array(
			'id'              => (int) $row['id'],
			'brand_id'        => (int) $row['brand_id'],
			'name'            => (string) $row['name'],
			'slug'            => (string) $row['slug'],
			'mockup_id'       => (int) $row['mockup_id'],
			'print_width_mm'  => (string) $row['print_width_mm'],
			'print_height_mm' => (string) $row['print_height_mm'],
			'extra_price'     => (string) $row['extra_price'],
			'is_enabled'      => (int) $row['is_enabled'],
			'sort_order'      => (int) $row['sort_order'],
			'created_at'      => (string) $row['created_at'],
			'updated_at'      => (string) $row['updated_at'],
			'brand_name'      => (string) ( $row['brand_name'] ?? '' ),
			'mockup_name'     => (string) ( $row['mockup_name'] ?? '' ),
		);
	}
}
