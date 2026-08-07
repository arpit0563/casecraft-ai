<?php
/**
 * CaseCraft AI activation routines.
 *
 * Fired by `register_activation_hook()` from the main plugin file.
 *
 * Activation performs, per site:
 *  1. Environment verification (PHP / WordPress minimums). Incompatible
 *     environments abort activation cleanly — the plugin deactivates
 *     itself and the admin sees an actionable message, never a fatal.
 *  2. Database schema installation via CaseCraft_AI_Database::install().
 *  3. Capability seeding on the `administrator` and `shop_manager` roles.
 *  4. Default option seeding (never overwrites existing settings).
 *  5. Upload storage directory creation (uploads/casecraft-ai/…).
 *
 * Multisite: a network-wide activation loops every site with
 * switch_to_blog(). Sites created later receive their schema lazily via
 * CaseCraft_AI_Database::maybe_upgrade() on their first admin load, so no
 * `wp_initialize_site` hook is required.
 *
 * WooCommerce is intentionally NOT a hard activation blocker (WooCommerce
 * extension best practice): the loader shows a persistent admin notice and
 * keeps the designer dormant until WooCommerce is ready.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only valid when loaded through the main plugin bootstrap.
defined( 'CASECRAFT_AI_VERSION' ) || exit;

/**
 * Class CaseCraft_AI_Activator
 *
 * Static-only utility. Never instantiated.
 *
 * @since 1.0.0
 */
final class CaseCraft_AI_Activator {

	/**
	 * Option name holding the plugin settings array.
	 *
	 * @since 1.0.0
	 */
	public const OPTION_SETTINGS = 'casecraft_ai_settings';

	/**
	 * Option name holding the installed plugin version.
	 *
	 * @since 1.0.0
	 */
	public const OPTION_VERSION = 'casecraft_ai_version';

	/**
	 * Transient flag consumed by the admin menu to perform a one-time
	 * post-activation redirect to the CaseCraft AI dashboard.
	 *
	 * @since 1.0.0
	 */
	public const REDIRECT_TRANSIENT = 'casecraft_ai_activation_redirect';

	/**
	 * Capability governing all CaseCraft AI admin screens and downloads.
	 *
	 * @since 1.0.0
	 */
	public const CAPABILITY = 'casecraft_ai_manage';

	/**
	 * Private constructor — static utility class.
	 *
	 * @since 1.0.0
	 */
	private function __construct() {
		// Intentionally empty.
	}

	/**
	 * Activation entry point.
	 *
	 * @since 1.0.0
	 *
	 * @param bool $network_wide True when network-activated on multisite.
	 */
	public static function activate( bool $network_wide = false ): void {
		self::verify_environment();

		if ( $network_wide && is_multisite() ) {
			self::install_network();
		} else {
			self::install_single_site();
		}

		self::maybe_schedule_redirect();

		do_action( 'casecraft_ai_activated', $network_wide );
	}

	/**
	 * Verifies server and core requirements; aborts activation when unmet.
	 *
	 * WordPress already enforces the `Requires PHP` / `Requires at least`
	 * headers at activation time; these checks additionally protect against
	 * manual FTP installs and programmatic activation.
	 *
	 * @since 1.0.0
	 */
	private static function verify_environment(): void {
		if ( version_compare( PHP_VERSION, CASECRAFT_AI_MIN_PHP, '<' ) ) {
			self::abort_activation(
				sprintf(
					/* translators: 1: minimum PHP version, 2: running PHP version. */
					__( 'CaseCraft AI requires PHP %1$s or newer. This server is running %2$s.', 'casecraft-ai' ),
					CASECRAFT_AI_MIN_PHP,
					PHP_VERSION
				)
			);
		}

		if ( version_compare( get_bloginfo( 'version' ), CASECRAFT_AI_MIN_WP, '<' ) ) {
			self::abort_activation(
				sprintf(
					/* translators: 1: minimum WordPress version, 2: running WordPress version. */
					__( 'CaseCraft AI requires WordPress %1$s or newer. This site is running %2$s.', 'casecraft-ai' ),
					CASECRAFT_AI_MIN_WP,
					get_bloginfo( 'version' )
				)
			);
		}
	}

	/**
	 * Deactivates the plugin and halts activation with a clean message.
	 *
	 * @since 1.0.0
	 *
	 * @param string $message Translated, user-facing reason.
	 */
	private static function abort_activation( string $message ): void {
		if ( ! function_exists( 'deactivate_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		deactivate_plugins( CASECRAFT_AI_PLUGIN_BASENAME );

		// Suppress the generic "Plugin activated." notice.
		unset( $_GET['activate'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Activation flag only.

		casecraft_ai()->log( 'Activation aborted: ' . $message, 'error' );

		wp_die(
			esc_html( $message ),
			esc_html__( 'CaseCraft AI activation halted', 'casecraft-ai' ),
			array(
				'response'  => 200,
				'back_link' => true,
			)
		);
	}

	/**
	 * Installs the schema and seeds data on every site of the network.
	 *
	 * Runs synchronously; on very large networks the loop stays fast
	 * (per-site dbDelta is light) and any site somehow skipped is healed
	 * lazily by CaseCraft_AI_Database::maybe_upgrade() on first load.
	 *
	 * @since 1.0.0
	 */
	private static function install_network(): void {
		$site_ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0, // All sites.
			)
		);

		foreach ( $site_ids as $site_id ) {
			switch_to_blog( (int) $site_id );
			self::install_single_site();
			restore_current_blog();
		}
	}

	/**
	 * Installs everything needed on the current site.
	 *
	 * Each sub-step is idempotent: re-activation must never duplicate or
	 * destroy existing data.
	 *
	 * @since 1.0.0
	 */
	private static function install_single_site(): void {
		self::install_database();
		self::add_capabilities();
		self::seed_default_options();
		self::ensure_storage_directories();
	}

	/**
	 * Creates/updates the custom tables for the current site.
	 *
	 * @since 1.0.0
	 */
	private static function install_database(): void {
		if ( ! class_exists( 'CaseCraft_AI_Database' ) ) {
			casecraft_ai()->log( 'Activation: CaseCraft_AI_Database class is missing; schema was not installed.', 'error' );

			return;
		}

		CaseCraft_AI_Database::install();
	}

	/**
	 * Grants the CaseCraft AI admin capability to shop roles.
	 *
	 * Both `administrator` and WooCommerce's `shop_manager` receive the
	 * capability so store staff can run the designer admin without being
	 * full administrators.
	 *
	 * @since 1.0.0
	 */
	private static function add_capabilities(): void {
		$role_slugs = apply_filters( 'casecraft_ai_capability_roles', array( 'administrator', 'shop_manager' ) );

		foreach ( (array) $role_slugs as $role_slug ) {
			$role = get_role( (string) $role_slug );

			if ( null === $role ) {
				continue;
			}

			$role->add_cap( self::CAPABILITY );
		}
	}

	/**
	 * Seeds plugin options with safe defaults.
	 *
	 * `add_option()` is used deliberately: re-activation never overwrites
	 * merchant-tuned settings.
	 *
	 * @since 1.0.0
	 */
	private static function seed_default_options(): void {
		add_option( self::OPTION_SETTINGS, self::get_default_settings() );
		add_option( self::OPTION_VERSION, CASECRAFT_AI_VERSION );
	}

	/**
	 * Canonical default settings, shared with the Settings screen.
	 *
	 * All values are stored as strings/arrays of scalars so the Settings
	 * API sanitizers (Step 8) can round-trip them without type juggling.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed>
	 */
	public static function get_default_settings(): array {
		$defaults = array(
			// Print output.
			'output_dpi'               => '300',
			'preview_quality'          => '85',

			// Uploads.
			'max_upload_mb'            => '10',
			'max_image_dimension'      => '6000',
			'allowed_upload_types'     => array( 'image/jpeg', 'image/png', 'image/webp' ),

			// Fonts.
			'google_fonts_api_key'     => '',

			// Designer behavior.
			'accent_color'             => '#FF6A00',
			'allow_guest_designs'      => '1',
			'allow_save_for_later'     => '1',

			// Performance.
			'cache_catalog'            => '1',
			'catalog_cache_ttl'        => '3600',

			// Data lifecycle.
			'delete_data_on_uninstall' => '0',
			'design_retention_days'    => '365',
		);

		/**
		 * Filters the default plugin settings seeded at activation.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, mixed> $defaults Default settings.
		 */
		return apply_filters( 'casecraft_ai_default_settings', $defaults );
	}

	/**
	 * Creates the protected upload storage tree.
	 *
	 * Directories are also self-healed on demand by CaseCraft_AI_Storage
	 * whenever a file is written; creating them here lets host filesystem
	 * problems surface early, in the admin, instead of mid-checkout.
	 *
	 * @since 1.0.0
	 */
	private static function ensure_storage_directories(): void {
		if ( ! class_exists( 'CaseCraft_AI_Storage' ) ) {
			return;
		}

		CaseCraft_AI_Storage::ensure_directories();
	}

	/**
	 * Flags a one-time redirect to the plugin dashboard after activation.
	 *
	 * Skipped for network admin, bulk activations, AJAX/CLI contexts and
	 * multisite per-site installs (the flag lives on the current site).
	 *
	 * @since 1.0.0
	 */
	private static function maybe_schedule_redirect(): void {
		if ( is_network_admin() || wp_doing_ajax() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Activation context flag only.
		if ( isset( $_GET['activate-multi'] ) ) {
			return;
		}

		set_transient( self::REDIRECT_TRANSIENT, '1', MINUTE_IN_SECONDS );
	}
}
