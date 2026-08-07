<?php
/**
 * CaseCraft AI database schema owner.
 *
 * This class owns NOTHING but the schema: table definitions, installation,
 * upgrades and name resolution. All queries live in the repositories
 * (includes/models/), keeping SQL concerns cleanly separated.
 *
 * Tables created (per site, prefixed with {$wpdb->prefix}):
 *  - casecraft_brands   Phone brands.
 *  - casecraft_models   Phone models (brand, mockup, print size, surcharge).
 *  - casecraft_mockups  PNG mockup + printable mask + printable area.
 *  - casecraft_designs  Customer designs (JSON + preview/print artifacts).
 *
 * Strategy:
 *  - Installation and upgrades run through dbDelta(), so the same code
 *    creates new tables and migrates changed columns/indexes.
 *  - `maybe_upgrade()` is version-gated on the `casecraft_ai_db_version`
 *    option; the admin bootstrap hooks it to `admin_init`, and new
 *    multisite subsites are healed lazily (no wp_initialize_site hook
 *    required).
 *  - `ensure_ready()` is a cheap, single-query self-heal intended for
 *    stateless entry points (REST/AJAX): if any table is missing it
 *    reinstalls the schema on the spot.
 *  - Timestamps are always written explicitly by PHP (gmdate) so behavior
 *    is identical on every MySQL flavor; column defaults exist only as a
 *    safety net.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only valid when loaded through the main plugin bootstrap.
defined( 'CASECRAFT_AI_VERSION' ) || exit;

/**
 * Class CaseCraft_AI_Database
 *
 * Static-only schema manager. Never instantiated.
 *
 * @since 1.0.0
 */
final class CaseCraft_AI_Database {

	/**
	 * Option storing the installed schema version.
	 *
	 * @since 1.0.0
	 */
	public const OPTION_DB_VERSION = 'casecraft_ai_db_version';

	/**
	 * Logical table keys accepted by table().
	 *
	 * @since 1.0.0
	 * @var string[]
	 */
	public const TABLE_KEYS = array( 'brands', 'models', 'mockups', 'designs' );

	/**
	 * Per-request readiness cache (null = not checked yet).
	 *
	 * @since 1.0.0
	 */
	private static ?bool $ready_cache = null;

	/**
	 * Private constructor — static utility class.
	 *
	 * @since 1.0.0
	 */
	private function __construct() {
		// Intentionally empty.
	}

	/*
	|----------------------------------------------------------------------
	| Installation & upgrades
	|----------------------------------------------------------------------
	*/

	/**
	 * Creates or updates all plugin tables on the current site.
	 *
	 * Idempotent: dbDelta diffs each statement against the live schema and
	 * applies only real changes. Safe to call on every activation and on
	 * every schema-version bump. Multisite callers must switch_to_blog()
	 * first — tables are per-site by design.
	 *
	 * @since 1.0.0
	 */
	public static function install(): void {
		global $wpdb;

		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		$charset_collate = $wpdb->get_charset_collate();

		foreach ( self::get_schema_statements( $charset_collate ) as $statement ) {
			dbDelta( $statement );
		}

		update_option( self::OPTION_DB_VERSION, CASECRAFT_AI_DB_VERSION );
		self::$ready_cache = null;

		casecraft_ai()->log(
			sprintf( 'Database schema installed/upgraded to %s on site %d.', CASECRAFT_AI_DB_VERSION, get_current_blog_id() )
		);

		/**
		 * Fires after the schema has been installed or upgraded.
		 *
		 * @since 1.0.0
		 */
		do_action( 'casecraft_ai_db_installed' );
	}

	/**
	 * Version-gated upgrade entry point.
	 *
	 * Hooked to `admin_init` by the admin bootstrap; also safe to call
	 * defensively from any context. When the stored schema version matches
	 * the code version, it falls back to a cheap table-presence self-heal
	 * (covers brand-new multisite subsites that were activated after the
	 * network-wide install).
	 *
	 * @since 1.0.0
	 */
	public static function maybe_upgrade(): void {
		$installed = (string) get_option( self::OPTION_DB_VERSION, '' );

		if ( $installed !== CASECRAFT_AI_DB_VERSION ) {
			self::install();

			/**
			 * Fires after a schema version change has been applied.
			 *
			 * @since 1.0.0
			 *
			 * @param string $version The new schema version.
			 * @param string $old     The previously installed version ('' on first install).
			 */
			do_action( 'casecraft_ai_db_upgraded', CASECRAFT_AI_DB_VERSION, $installed );

			return;
		}

		self::ensure_ready();
	}

	/**
	 * Verifies all four tables exist; reinstalls the schema if any is missing.
	 *
	 * Performs exactly one information_schema query per request (cached in
	 * memory afterwards). Intended for stateless entry points such as REST
	 * and AJAX handlers that must never fail because a subsite was created
	 * after activation.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True when the schema is present and ready.
	 */
	public static function ensure_ready(): bool {
		if ( null !== self::$ready_cache ) {
			return self::$ready_cache;
		}

		if ( self::all_tables_present() ) {
			self::$ready_cache = true;

			return true;
		}

		casecraft_ai()->log( 'Missing CaseCraft AI tables detected; running self-healing schema install.', 'warning' );

		self::install();

		self::$ready_cache = self::all_tables_present();

		return self::$ready_cache;
	}

	/**
	 * Counts plugin tables in the current database with a single query.
	 *
	 * @since 1.0.0
	 */
	private static function all_tables_present(): bool {
		global $wpdb;

		$names        = array_values( self::tables() );
		$placeholders = implode( ', ', array_fill( 0, count( $names ), '%s' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Single read-only information_schema probe; result is not cacheable meaningfully.
		$found = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Placeholders are generated %s tokens only.
				$names
			)
		);

		return count( $names ) === $found;
	}

	/*
	|----------------------------------------------------------------------
	| Name resolution
	|----------------------------------------------------------------------
	*/

	/**
	 * All plugin table names for the current site, keyed by logical key.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, string>
	 */
	public static function tables(): array {
		global $wpdb;

		return array(
			'brands'  => $wpdb->prefix . 'casecraft_brands',
			'models'  => $wpdb->prefix . 'casecraft_models',
			'mockups' => $wpdb->prefix . 'casecraft_mockups',
			'designs' => $wpdb->prefix . 'casecraft_designs',
		);
	}

	/**
	 * Resolves a fully-qualified table name by logical key.
	 *
	 * Usage: `CaseCraft_AI_Database::table( 'designs' )`.
	 *
	 * @since 1.0.0
	 *
	 * @param string $key One of the TABLE_KEYS values.
	 * @return string Table name including the site prefix.
	 *
	 * @throws InvalidArgumentException When the key is unknown.
	 */
	public static function table( string $key ): string {
		$tables = self::tables();

		if ( ! isset( $tables[ $key ] ) ) {
			throw new InvalidArgumentException(
				esc_html(
					sprintf(
						/* translators: %s: unknown table key. */
						__( 'Unknown CaseCraft AI table key: %s', 'casecraft-ai' ),
						$key
					)
				)
			);
		}

		return $tables[ $key ];
	}

	/*
	|----------------------------------------------------------------------
	| Schema definitions
	|----------------------------------------------------------------------
	| dbDelta conventions honored throughout:
	|  - one field per line, one KEY per line;
	|  - exactly two spaces between PRIMARY KEY and its definition;
	|  - lowercase types + `auto_increment` matching core style;
	|  - VARCHAR(190) for unique text columns (utf8mb4 index safety);
	|  - TEXT/BLOB family columns carry no DEFAULT (MySQL constraint).
	*/

	/**
	 * Builds every CREATE TABLE statement for the current site.
	 *
	 * @since 1.0.0
	 *
	 * @param string $charset_collate Result of $wpdb->get_charset_collate().
	 * @return string[] One statement per table.
	 */
	private static function get_schema_statements( string $charset_collate ): array {
		return array(
			self::schema_brands( $charset_collate ),
			self::schema_models( $charset_collate ),
			self::schema_mockups( $charset_collate ),
			self::schema_designs( $charset_collate ),
		);
	}

	/**
	 * Phone brands.
	 *
	 * @since 1.0.0
	 */
	private static function schema_brands( string $charset_collate ): string {
		global $wpdb;

		$table = $wpdb->prefix . 'casecraft_brands';

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL auto_increment,
			name varchar(190) NOT NULL,
			slug varchar(190) NOT NULL,
			logo_attachment_id bigint(20) unsigned NOT NULL default 0,
			sort_order int(11) NOT NULL default 0,
			is_enabled tinyint(1) NOT NULL default 1,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY slug (slug),
			KEY enabled_sort (is_enabled, sort_order)
		) {$charset_collate};";
	}

	/**
	 * Phone models, belonging to a brand and rendered through a mockup.
	 *
	 * print_width_mm / print_height_mm carry the physical printable size
	 * and drive the 300 DPI export resolution math on both client and
	 * server. extra_price is added to the product price when this model
	 * is selected.
	 *
	 * @since 1.0.0
	 */
	private static function schema_models( string $charset_collate ): string {
		global $wpdb;

		$table = $wpdb->prefix . 'casecraft_models';

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL auto_increment,
			brand_id bigint(20) unsigned NOT NULL default 0,
			name varchar(190) NOT NULL,
			slug varchar(190) NOT NULL,
			mockup_id bigint(20) unsigned NOT NULL default 0,
			print_width_mm decimal(8,2) NOT NULL default 0,
			print_height_mm decimal(8,2) NOT NULL default 0,
			extra_price decimal(12,2) NOT NULL default 0,
			is_enabled tinyint(1) NOT NULL default 1,
			sort_order int(11) NOT NULL default 0,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY brand_slug (brand_id, slug),
			KEY brand_enabled_sort (brand_id, is_enabled, sort_order),
			KEY mockup_id (mockup_id)
		) {$charset_collate};";
	}

	/**
	 * Mockups: the visible case PNG, the printable mask PNG, and the
	 * printable area rectangle expressed in mockup pixels.
	 *
	 * dpi records the assumed resolution of the mockup source so the
	 * designer can compute on-screen print placement accurately.
	 *
	 * @since 1.0.0
	 */
	private static function schema_mockups( string $charset_collate ): string {
		global $wpdb;

		$table = $wpdb->prefix . 'casecraft_mockups';

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL auto_increment,
			name varchar(190) NOT NULL,
			image_attachment_id bigint(20) unsigned NOT NULL default 0,
			mask_attachment_id bigint(20) unsigned NOT NULL default 0,
			print_x int(11) unsigned NOT NULL default 0,
			print_y int(11) unsigned NOT NULL default 0,
			print_width int(11) unsigned NOT NULL default 0,
			print_height int(11) unsigned NOT NULL default 0,
			dpi smallint(5) unsigned NOT NULL default 300,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id)
		) {$charset_collate};";
	}

	/**
	 * Customer designs.
	 *
	 * design_key is a public, unguessable UUID v4 used in REST URLs and
	 * cart linkage — the numeric id never leaves the server. session_token
	 * stores a SHA-256 hash (never the raw guest token). preview_path and
	 * print_path are relative to the uploads base dir so site moves and
	 * URL changes never break stored designs.
	 *
	 * @since 1.0.0
	 */
	private static function schema_designs( string $charset_collate ): string {
		global $wpdb;

		$table = $wpdb->prefix . 'casecraft_designs';

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL auto_increment,
			design_key char(36) NOT NULL,
			user_id bigint(20) unsigned NOT NULL default 0,
			session_token char(64) NOT NULL default '',
			product_id bigint(20) unsigned NOT NULL default 0,
			model_id bigint(20) unsigned NOT NULL default 0,
			design_json longtext NOT NULL,
			preview_path varchar(255) NOT NULL default '',
			print_path varchar(255) NOT NULL default '',
			status varchar(20) NOT NULL default 'draft',
			cart_item_key varchar(64) NOT NULL default '',
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY design_key (design_key),
			KEY user_status (user_id, status),
			KEY product_id (product_id),
			KEY model_id (model_id),
			KEY status_created (status, created_at),
			KEY cart_item_key (cart_item_key)
		) {$charset_collate};";
	}
}
