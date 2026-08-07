<?php
/**
 * CaseCraft AI admin bootstrap.
 *
 * Instantiated by the core loader only in wp-admin contexts (which also
 * covers admin-ajax.php and wp-cron requests, where WP_ADMIN is set).
 *
 * Responsibilities:
 *  1. Instantiate every admin component (menu, settings, notices, and
 *     the six screen modules). Each component hooks itself; this class
 *     never touches hooks on their behalf. Missing classes degrade to a
 *     logged warning, never a fatal.
 *  2. Hook the schema self-upgrader to admin_init so plugin updates and
 *     late-created multisite subsites converge automatically.
 *  3. Own the design-retention cron: scheduling on init, handling the
 *     daily event, and unscheduling when retention is disabled.
 *  4. Plugin row action links on the Plugins screen.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only valid when loaded through the main plugin bootstrap.
defined( 'CASECRAFT_AI_VERSION' ) || exit;

/**
 * Class CaseCraft_AI_Admin
 *
 * @since 1.0.0
 */
final class CaseCraft_AI_Admin {

	/**
	 * Cron hook for the design retention sweep (mirrors the Deactivator
	 * constant so deactivation clears exactly what this schedules).
	 *
	 * @since 1.0.0
	 */
	public const CRON_HOOK = CaseCraft_AI_Deactivator::CRON_HOOKS[0];

	/**
	 * Live components keyed by identifier.
	 *
	 * @since 1.0.0
	 * @var array<string, object>
	 */
	private array $components = array();

	/**
	 * Constructor: boots the admin layer.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		// Schema convergence on every admin load (version-gated, cheap).
		add_action( 'admin_init', array( 'CaseCraft_AI_Database', 'maybe_upgrade' ), 5, 0 );

		// Component wiring.
		$this->make( 'menu', CaseCraft_AI_Admin_Menu::class );
		$this->make( 'settings', CaseCraft_AI_Settings::class );
		$this->make( 'notices', CaseCraft_AI_Notices::class );
		$this->make( 'brands', CaseCraft_AI_Admin_Brands::class );
		$this->make( 'models', CaseCraft_AI_Admin_Models::class );
		$this->make( 'mockups', CaseCraft_AI_Admin_Mockups::class );
		$this->make( 'products', CaseCraft_AI_Admin_Products::class );
		$this->make( 'designs', CaseCraft_AI_Admin_Designs::class );
		$this->make( 'orders', CaseCraft_AI_Admin_Orders::class );

		// Retention cron: scheduling lives here; the event HANDLER is owned
		// by CaseCraft_AI_WC_Compat so it is reachable in every context
		// (admin, frontend, and REST-spawned cron alike).
		add_action( 'init', array( $this, 'maybe_schedule_retention' ) );
		add_action( 'casecraft_ai_settings_updated', array( $this, 'maybe_schedule_retention' ), 20, 0 );

		// Plugins screen links.
		add_filter( 'plugin_action_links_' . CASECRAFT_AI_PLUGIN_BASENAME, array( $this, 'plugin_action_links' ) );

		/**
		 * Fires after the CaseCraft AI admin layer is wired.
		 *
		 * @since 1.0.0
		 *
		 * @param CaseCraft_AI_Admin $admin This bootstrap instance.
		 */
		do_action( 'casecraft_ai_admin_loaded', $this );
	}

	/*
	|----------------------------------------------------------------------
	| Component registry
	|----------------------------------------------------------------------
	*/

	/**
	 * Instantiates a component when its class exists.
	 *
	 * @since 1.0.0
	 *
	 * @param string $key   Registry identifier.
	 * @param string $class Component class name.
	 */
	private function make( string $key, string $class ): void {
		if ( ! class_exists( $class ) ) {
			casecraft_ai()->log(
				sprintf( 'Admin component "%s" skipped: class %s is missing.', $key, $class ),
				'warning'
			);

			return;
		}

		$this->components[ $key ] = new $class();
	}

	/**
	 * Returns a registered admin component, when present.
	 *
	 * @since 1.0.0
	 *
	 * @param string $key menu|settings|notices|brands|models|mockups|products|designs|orders.
	 */
	public function get( string $key ): ?object {
		return $this->components[ $key ] ?? null;
	}

	/*
	|----------------------------------------------------------------------
	| Design retention cron
	|----------------------------------------------------------------------
	*/

	/**
	 * Keeps the retention cron aligned with the settings.
	 *
	 * Schedules a daily sweep when retention is enabled; removes the
	 * schedule when it is disabled (0 days). Re-runs after settings
	 * saves so changes apply immediately.
	 *
	 * @since 1.0.0
	 */
	public function maybe_schedule_retention(): void {
		$days = (int) CaseCraft_AI_Settings::get( 'design_retention_days', 365 );

		if ( $days <= 0 ) {
			$timestamp = wp_next_scheduled( self::CRON_HOOK );

			if ( false !== $timestamp ) {
				wp_unschedule_event( $timestamp, self::CRON_HOOK );
			}

			return;
		}

		if ( false === wp_next_scheduled( self::CRON_HOOK ) ) {
			// Start one hour out so activation doesn't collide with the
			// activation-request itself on low-powered hosts.
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Runs the retention sweep.
	 *
	 * Public static so context-neutral callers (e.g. the frontend
	 * bootstrap registering the same hook for REST-spawned crons) can
	 * delegate here without instantiating the admin layer.
	 *
	 * @since 1.0.0
	 */
	public static function run_design_retention(): void {
		$days = (int) CaseCraft_AI_Settings::get( 'design_retention_days', 365 );

		if ( $days <= 0 || ! class_exists( 'CaseCraft_AI_Design_Repository' ) ) {
			return;
		}

		( new CaseCraft_AI_Design_Repository() )->delete_expired_drafts( $days );
	}

	/*
	|----------------------------------------------------------------------
	| Plugins screen
	|----------------------------------------------------------------------
	*/

	/**
	 * Adds Settings and Dashboard links to the plugin row.
	 *
	 * @since 1.0.0
	 *
	 * @param string[] $links Existing action links.
	 * @return string[]
	 */
	public function plugin_action_links( array $links ): array {
		if ( ! current_user_can( CaseCraft_AI_Activator::CAPABILITY ) ) {
			return $links;
		}

		$settings_url = add_query_arg( 'page', 'casecraft-ai-settings', self_admin_url( 'admin.php' ) );
		$dashboard_url = add_query_arg( 'page', CaseCraft_AI_Admin_Menu::MENU_SLUG, self_admin_url( 'admin.php' ) );

		array_unshift(
			$links,
			sprintf( '<a href="%s">%s</a>', esc_url( $settings_url ), esc_html__( 'Settings', 'casecraft-ai' ) ),
			sprintf( '<a href="%s">%s</a>', esc_url( $dashboard_url ), esc_html__( 'Dashboard', 'casecraft-ai' ) )
		);

		return $links;
	}
}
