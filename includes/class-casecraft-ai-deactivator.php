<?php
/**
 * CaseCraft AI deactivation routines.
 *
 * Fired by `register_deactivation_hook()` from the main plugin file.
 *
 * Deactivation performs, per site:
 *  1. Clears every scheduled cron event owned by the plugin.
 *  2. Purges all plugin transients (activation redirect, catalog caches).
 *  3. Flushes rewrite rules so nothing stale lingers in the permalink cache.
 *
 * Deactivation NEVER removes data. Tables, settings, designs, uploads and
 * capabilities intentionally survive: merchants toggle plugins during
 * troubleshooting and must never lose customer designs. Permanent removal
 * is exclusively the job of uninstall.php, and only when the
 * `delete_data_on_uninstall` setting was explicitly enabled.
 *
 * Multisite: network-wide deactivation loops every site with
 * switch_to_blog(), mirroring the Activator.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only valid when loaded through the main plugin bootstrap.
defined( 'CASECRAFT_AI_VERSION' ) || exit;

/**
 * Class CaseCraft_AI_Deactivator
 *
 * Static-only utility. Never instantiated.
 *
 * @since 1.0.0
 */
final class CaseCraft_AI_Deactivator {

	/**
	 * Transient key family prefix.
	 *
	 * Every transient the plugin writes starts with this prefix, so
	 * deactivation can purge them all with a single bounded query.
	 *
	 * @since 1.0.0
	 */
	public const TRANSIENT_PREFIX = 'casecraft_ai_';

	/**
	 * Cron hooks owned by the plugin.
	 *
	 * Declared centrally so deactivation clears them even if the component
	 * that schedules them is not loaded in the current request context.
	 *
	 * @since 1.0.0
	 * @var string[]
	 */
	public const CRON_HOOKS = array(
		'casecraft_ai_cleanup_expired_designs',
	);

	/**
	 * Private constructor — static utility class.
	 *
	 * @since 1.0.0
	 */
	private function __construct() {
		// Intentionally empty.
	}

	/**
	 * Deactivation entry point.
	 *
	 * @since 1.0.0
	 *
	 * @param bool $network_wide True when network-deactivated on multisite.
	 */
	public static function deactivate( bool $network_wide = false ): void {
		if ( $network_wide && is_multisite() ) {
			self::deactivate_network();
		} else {
			self::deactivate_single_site();
		}

		flush_rewrite_rules();

		do_action( 'casecraft_ai_deactivated', $network_wide );
	}

	/**
	 * Runs the deactivation routine on every site of the network.
	 *
	 * @since 1.0.0
	 */
	private static function deactivate_network(): void {
		$site_ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0, // All sites.
			)
		);

		foreach ( $site_ids as $site_id ) {
			switch_to_blog( (int) $site_id );
			self::deactivate_single_site();
			restore_current_blog();
		}
	}

	/**
	 * Deactivation routine for the current site.
	 *
	 * @since 1.0.0
	 */
	private static function deactivate_single_site(): void {
		self::clear_scheduled_events();
		self::purge_transients();

		casecraft_ai()->log( 'Plugin deactivated on site ' . get_current_blog_id() . '. All data preserved.', 'info' );
	}

	/**
	 * Unschedules every cron event owned by the plugin.
	 *
	 * Uses wp_unschedule_hook() so all recurrences of each hook are removed
	 * regardless of the schedule they were registered with.
	 *
	 * @since 1.0.0
	 */
	private static function clear_scheduled_events(): void {
		foreach ( self::CRON_HOOKS as $hook ) {
			wp_unschedule_hook( $hook );
		}
	}

	/**
	 * Deletes all plugin transients in one bounded query.
	 *
	 * Covers both the value rows and their `_timeout` companions. The LIKE
	 * pattern is built with esc_like() and the statement is prepared, so
	 * user-influenced data can never reach the SQL.
	 *
	 * @since 1.0.0
	 */
	private static function purge_transients(): void {
		global $wpdb;

		$value_pattern   = $wpdb->esc_like( '_transient_' . self::TRANSIENT_PREFIX ) . '%';
		$timeout_pattern = $wpdb->esc_like( '_transient_timeout_' . self::TRANSIENT_PREFIX ) . '%';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Bounded cleanup required during deactivation; no cache API can delete by prefix.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is the trusted core property.
				$value_pattern,
				$timeout_pattern
			)
		);
	}
}
