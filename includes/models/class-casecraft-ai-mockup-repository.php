<?php
/**
 * CaseCraft AI mockup repository.
 *
 * Data-access layer for the `casecraft_mockups` table. A mockup binds:
 *  - the visible case PNG (image_attachment_id),
 *  - the printable mask PNG (mask_attachment_id),
 *  - the printable area rectangle in mockup pixels (print_x/y/width/height),
 *  - the source DPI used for placement math.
 *
 * Contract (consumed by the Models module, the upcoming Mockups module,
 * the REST catalog and the designer bootstrap):
 *
 *   get_all(): array<int, array<string, mixed>>   rows incl. models_count
 *   get( int $id ): ?array<string, mixed>
 *   create( array $data ): int|\WP_Error
 *   update( int $id, array $data ): bool|\WP_Error
 *   delete( int $id ): bool|\WP_Error
 *   count_models( int $mockup_id ): int
 *   flush_cache(): void
 *
 * Attachment IDs are stored raw; URL resolution stays with consumers
 * (wp_get_attachment_image_url) so cached rows survive domain changes.
 *
 * Cross-cache integrity: mockup changes bust the MODELS cache too,
 * because the cached model list JOINs mockup_name.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only valid when loaded through the main plugin bootstrap.
defined( 'CASECRAFT_AI_VERSION' ) || exit;

/**
 * Class CaseCraft_AI_Mockup_Repository
 *
 * @since 1.0.0
 */
final class CaseCraft_AI_Mockup_Repository {

	/**
	 * Transient key for the cached mockup list.
	 *
	 * @since 1.0.0
	 */
	private const CACHE_KEY = 'casecraft_ai_mockups_all';

	/**
	 * Models cache key (mirrored: the model list carries mockup_name).
	 *
	 * @since 1.0.0
	 */
	private const MODELS_CACHE_KEY = 'casecraft_ai_models_all';

	/**
	 * Maximum accepted coordinate/dimension in mockup pixels.
	 *
	 * @since 1.0.0
	 */
	private const MAX_PIXELS = 20000;

	/**
	 * Accepted DPI range for mockup sources.
	 *
	 * @since 1.0.0
	 */
	private const MIN_DPI = 72;
	private const MAX_DPI = 1200;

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
	 * All mockups with the number of models using each one.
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

		$table_mockups = CaseCraft_AI_Database::table( 'mockups' );
		$table_models  = CaseCraft_AI_Database::table( 'models' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom tables; single cached listing query.
		$rows = $wpdb->get_results(
			"SELECT mk.*, ( SELECT COUNT( m.id ) FROM {$table_models} m WHERE m.mockup_id = mk.id ) AS models_count
			 FROM {$table_mockups} mk
			 ORDER BY mk.name ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names are trusted constants.
			ARRAY_A
		);

		$mockups = array_map( array( $this, 'normalize_row' ), is_array( $rows ) ? $rows : array() );

		if ( $this->cache_enabled() ) {
			set_transient( self::CACHE_KEY, $mockups, $this->cache_ttl() );
		}

		return $mockups;
	}

	/**
	 * One mockup by ID.
	 *
	 * @since 1.0.0
	 *
	 * @param int $id Mockup ID.
	 * @return array<string, mixed>|null
	 */
	public function get( int $id ): ?array {
		if ( 0 >= $id ) {
			return null;
		}

		global $wpdb;

		$table = CaseCraft_AI_Database::table( 'mockups' );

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
	 * Number of models rendered through a mockup.
	 *
	 * @since 1.0.0
	 *
	 * @param int $mockup_id Mockup ID.
	 */
	public function count_models( int $mockup_id ): int {
		if ( 0 >= $mockup_id ) {
			return 0;
		}

		global $wpdb;

		$table = CaseCraft_AI_Database::table( 'models' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		$count = $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT( id ) FROM {$table} WHERE mockup_id = %d", $mockup_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		return (int) $count;
	}

	/*
	|----------------------------------------------------------------------
	| Writes
	|----------------------------------------------------------------------
	*/

	/**
	 * Creates a mockup.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $data Raw mockup data.
	 * @return int|\WP_Error New mockup ID, or error
	 *                       (missing_name|invalid_image|invalid_mask|db_error).
	 */
	public function create( array $data ) {
		global $wpdb;

		$name = sanitize_text_field( (string) ( $data['name'] ?? '' ) );

		if ( '' === $name ) {
			return new WP_Error( 'missing_name', __( 'A mockup name is required.', 'casecraft-ai' ) );
		}

		$image_id = absint( $data['image_attachment_id'] ?? 0 );
		$mask_id  = absint( $data['mask_attachment_id'] ?? 0 );

		if ( $image_id > 0 && ! $this->is_image_attachment( $image_id ) ) {
			return new WP_Error( 'invalid_image', __( 'The mockup image must be an existing image attachment.', 'casecraft-ai' ) );
		}

		if ( $mask_id > 0 && ! $this->is_image_attachment( $mask_id ) ) {
			return new WP_Error( 'invalid_mask', __( 'The printable mask must be an existing image attachment.', 'casecraft-ai' ) );
		}

		$now = CaseCraft_AI_Helper::gm_timestamp();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		$inserted = $wpdb->insert(
			CaseCraft_AI_Database::table( 'mockups' ),
			array(
				'name'               => $name,
				'image_attachment_id' => $image_id,
				'mask_attachment_id' => $mask_id,
				'print_x'            => $this->clamp_pixels( $data['print_x'] ?? 0 ),
				'print_y'            => $this->clamp_pixels( $data['print_y'] ?? 0 ),
				'print_width'        => $this->clamp_pixels( $data['print_width'] ?? 0 ),
				'print_height'       => $this->clamp_pixels( $data['print_height'] ?? 0 ),
				'dpi'                => $this->clamp_dpi( $data['dpi'] ?? 300 ),
				'created_at'         => $now,
				'updated_at'         => $now,
			),
			array( '%s', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%s', '%s' )
		);

		if ( false === $inserted ) {
			casecraft_ai()->log( 'Mockup insert failed: ' . $wpdb->last_error, 'error' );

			return new WP_Error( 'db_error', __( 'The mockup could not be saved.', 'casecraft-ai' ) );
		}

		$id = (int) $wpdb->insert_id;

		$this->flush_cache();

		/**
		 * Fires after a mockup has been created.
		 *
		 * @since 1.0.0
		 *
		 * @param int $id New mockup ID.
		 */
		do_action( 'casecraft_ai_mockup_created', $id );

		return $id;
	}

	/**
	 * Updates one or more fields of a mockup.
	 *
	 * @since 1.0.0
	 *
	 * @param int                  $id   Mockup ID.
	 * @param array<string, mixed> $data Fields to change.
	 * @return bool|\WP_Error
	 */
	public function update( int $id, array $data ) {
		global $wpdb;

		if ( 0 >= $id || null === $this->get( $id ) ) {
			return new WP_Error( 'not_found', __( 'Mockup not found.', 'casecraft-ai' ) );
		}

		$fields  = array();
		$formats = array();

		if ( array_key_exists( 'name', $data ) ) {
			$name = sanitize_text_field( (string) $data['name'] );

			if ( '' === $name ) {
				return new WP_Error( 'missing_name', __( 'A mockup name is required.', 'casecraft-ai' ) );
			}

			$fields['name'] = $name;
			$formats[]      = '%s';
		}

		if ( array_key_exists( 'image_attachment_id', $data ) ) {
			$image_id = absint( $data['image_attachment_id'] );

			if ( $image_id > 0 && ! $this->is_image_attachment( $image_id ) ) {
				return new WP_Error( 'invalid_image', __( 'The mockup image must be an existing image attachment.', 'casecraft-ai' ) );
			}

			$fields['image_attachment_id'] = $image_id;
			$formats[]                     = '%d';
		}

		if ( array_key_exists( 'mask_attachment_id', $data ) ) {
			$mask_id = absint( $data['mask_attachment_id'] );

			if ( $mask_id > 0 && ! $this->is_image_attachment( $mask_id ) ) {
				return new WP_Error( 'invalid_mask', __( 'The printable mask must be an existing image attachment.', 'casecraft-ai' ) );
			}

			$fields['mask_attachment_id'] = $mask_id;
			$formats[]                    = '%d';
		}

		foreach ( array( 'print_x', 'print_y', 'print_width', 'print_height' ) as $pixel_key ) {
			if ( array_key_exists( $pixel_key, $data ) ) {
				$fields[ $pixel_key ] = $this->clamp_pixels( $data[ $pixel_key ] );
				$formats[]            = '%d';
			}
		}

		if ( array_key_exists( 'dpi', $data ) ) {
			$fields['dpi'] = $this->clamp_dpi( $data['dpi'] );
			$formats[]     = '%d';
		}

		if ( array() === $fields ) {
			return true;
		}

		$fields['updated_at'] = CaseCraft_AI_Helper::gm_timestamp();
		$formats[]            = '%s';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		$updated = $wpdb->update(
			CaseCraft_AI_Database::table( 'mockups' ),
			$fields,
			array( 'id' => $id ),
			$formats,
			array( '%d' )
		);

		if ( false === $updated ) {
			casecraft_ai()->log( sprintf( 'Mockup #%d update failed: %s', $id, $wpdb->last_error ), 'error' );

			return new WP_Error( 'db_error', __( 'The mockup could not be updated.', 'casecraft-ai' ) );
		}

		$this->flush_cache();

		/**
		 * Fires after a mockup has been updated.
		 *
		 * @since 1.0.0
		 *
		 * @param int                  $id     Mockup ID.
		 * @param array<string, mixed> $fields Changed fields.
		 */
		do_action( 'casecraft_ai_mockup_updated', $id, $fields );

		return true;
	}

	/**
	 * Deletes a mockup.
	 *
	 * Refused while models render through it — their designer stage would
	 * silently vanish from the storefront.
	 *
	 * @since 1.0.0
	 *
	 * @param int $id Mockup ID.
	 * @return bool|\WP_Error
	 */
	public function delete( int $id ) {
		global $wpdb;

		if ( 0 >= $id || null === $this->get( $id ) ) {
			return new WP_Error( 'not_found', __( 'Mockup not found.', 'casecraft-ai' ) );
		}

		if ( $this->count_models( $id ) > 0 ) {
			return new WP_Error( 'has_models', __( 'Mockups assigned to models cannot be deleted.', 'casecraft-ai' ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		$deleted = $wpdb->delete(
			CaseCraft_AI_Database::table( 'mockups' ),
			array( 'id' => $id ),
			array( '%d' )
		);

		if ( false === $deleted ) {
			casecraft_ai()->log( sprintf( 'Mockup #%d delete failed: %s', $id, $wpdb->last_error ), 'error' );

			return new WP_Error( 'db_error', __( 'The mockup could not be deleted.', 'casecraft-ai' ) );
		}

		$this->flush_cache();

		/**
		 * Fires after a mockup has been deleted.
		 *
		 * @since 1.0.0
		 *
		 * @param int $id Deleted mockup ID.
		 */
		do_action( 'casecraft_ai_mockup_deleted', $id );

		return true;
	}

	/*
	|----------------------------------------------------------------------
	| Cache
	|----------------------------------------------------------------------
	*/

	/**
	 * Drops the cached mockup list and the models list (mockup_name).
	 *
	 * @since 1.0.0
	 */
	public function flush_cache(): void {
		delete_transient( self::CACHE_KEY );
		delete_transient( self::MODELS_CACHE_KEY );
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
	 * Verifies an attachment ID points at a real image.
	 *
	 * @since 1.0.0
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	private function is_image_attachment( int $attachment_id ): bool {
		if ( 'attachment' !== get_post_type( $attachment_id ) ) {
			return false;
		}

		return 0 === strpos( (string) get_post_mime_type( $attachment_id ), 'image/' );
	}

	/**
	 * Clamps a pixel coordinate/dimension into the accepted range.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $value Raw value.
	 */
	private function clamp_pixels( $value ): int {
		if ( ! is_numeric( $value ) ) {
			return 0;
		}

		return max( 0, min( self::MAX_PIXELS, (int) $value ) );
	}

	/**
	 * Clamps DPI into the accepted range.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $value Raw value.
	 */
	private function clamp_dpi( $value ): int {
		if ( ! is_numeric( $value ) ) {
			return 300;
		}

		return max( self::MIN_DPI, min( self::MAX_DPI, (int) $value ) );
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
			'image_attachment_id' => (int) $row['image_attachment_id'],
			'mask_attachment_id' => (int) $row['mask_attachment_id'],
			'print_x'            => (int) $row['print_x'],
			'print_y'            => (int) $row['print_y'],
			'print_width'        => (int) $row['print_width'],
			'print_height'       => (int) $row['print_height'],
			'dpi'                => (int) $row['dpi'],
			'created_at'         => (string) $row['created_at'],
			'updated_at'         => (string) $row['updated_at'],
		);

		if ( array_key_exists( 'models_count', $row ) ) {
			$normalized['models_count'] = (int) $row['models_count'];
		}

		return $normalized;
	}
}
