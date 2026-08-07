<?php
/**
 * CaseCraft AI — uninstall handler.
 *
 * Runs when the plugin is DELETED from wp-admin (never on deactivation).
 *
 * Data removal is strictly opt-in: cleanup happens only when the
 * "Remove Data on Uninstall" setting was enabled. Otherwise every
 * table, option, and stored artwork survives — matching WooCommerce
 * extension convention and protecting merchants during troubleshooting.
 *
 * When enabled, per site:
 *   - the four custom tables are dropped;
 *   - plugin options + prefixed transients are deleted;
 *   - per-user meta (notice dismissals) is deleted;
 *   - the casecraft_ai_manage capability is removed from roles;
 *   - the retention cron event is unscheduled;
 *   - the uploads/casecraft-ai/ tree (originals/previews/print) is
 *     removed recursively, path-guarded against traversal.
 *
 * Multisite: every site is processed through switch_to_blog().
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Removes all plugin data for the current site when opted in.
 *
 * @since 1.0.0
 */
function casecraft_ai_uninstall_site(): void {
	global $wpdb;

	$settings = get_option( 'casecraft_ai_settings', array() );
	$delete   = is_array( $settings ) && ! empty( $settings['delete_data_on_uninstall'] );

	if ( ! $delete ) {
		return; // Data preservation is the default.
	}

	/* ---- 1. Custom tables ---- */
	$tables = array(
		'casecraft_brands',
		'casecraft_models',
		'casecraft_mockups',
		'casecraft_designs',
	);

	foreach ( $tables as $table ) {
		$name = $wpdb->prefix . $table;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Uninstall cleanup; table name built from fixed suffix + site prefix.
		$wpdb->query( "DROP TABLE IF EXISTS {$name}" );
	}

	/* ---- 2. Options ---- */
	delete_option( 'casecraft_ai_settings' );
	delete_option( 'casecraft_ai_version' );
	delete_option( 'casecraft_ai_db_version' );
	delete_option( 'casecraft_ai_notices' );

	/* ---- 3. Prefixed transients ---- */
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Bounded cleanup during uninstall.
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->esc_like( '_transient_casecraft_ai_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_casecraft_ai_' ) . '%'
		)
	);

	/* ---- 4. User meta ---- */
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Bounded cleanup during uninstall.
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->usermeta} WHERE meta_key = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			'casecraft_ai_dismissed_notices'
		)
	);

	/* ---- 5. Capabilities ---- */
	foreach ( array( 'administrator', 'shop_manager' ) as $role_slug ) {
		$role = get_role( $role_slug );

		if ( $role instanceof WP_Role ) {
			$role->remove_cap( 'casecraft_ai_manage' );
		}
	}

	/* ---- 6. Cron ---- */
	$timestamp = wp_next_scheduled( 'casecraft_ai_cleanup_expired_designs' );

	if ( false !== $timestamp ) {
		wp_unschedule_event( $timestamp, 'casecraft_ai_cleanup_expired_designs' );
	}

	/* ---- 7. Upload storage tree ---- */
	casecraft_ai_uninstall_storage();
}

/**
 * Recursively removes the plugin's upload tree.
 *
 * Every path is validated to stay inside the target root before any
 * unlink/rmdir executes.
 *
 * @since 1.0.0
 */
function casecraft_ai_uninstall_storage(): void {
	$uploads = wp_upload_dir( null, false );

	if ( empty( $uploads['basedir'] ) ) {
		return;
	}

	$root = trailingslashit( wp_normalize_path( $uploads['basedir'] ) ) . 'casecraft-ai';

	if ( ! is_dir( $root ) ) {
		return;
	}

	casecraft_ai_uninstall_rmdir( $root, $root );
}

/**
 * Guarded recursive directory removal.
 *
 * @since 1.0.0
 *
 * @param string $dir  Current directory.
 * @param string $root Uninstall root (escape guard).
 */
function casecraft_ai_uninstall_rmdir( string $dir, string $root ): void {
	$dir = wp_normalize_path( $dir );

	// Traversal guard: never escape the uninstall root.
	if ( 0 !== strpos( $dir, $root ) ) {
		return;
	}

	if ( ! is_dir( $dir ) ) {
		return;
	}

	$items = scandir( $dir );

	if ( false === $items ) {
		return;
	}

	foreach ( $items as $item ) {
		if ( '.' === $item || '..' === $item ) {
			continue;
		}

		$path = $dir . '/' . $item;

		if ( is_dir( $path ) ) {
			casecraft_ai_uninstall_rmdir( $path, $root );
		} elseif ( is_file( $path ) ) {
			@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Guarded uninstall cleanup.
		}
	}

	@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Guarded uninstall cleanup.
}

/* ================= Entry point ================= */

if ( is_multisite() ) {
	$casecraft_ai_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	foreach ( $casecraft_ai_site_ids as $casecraft_ai_site_id ) {
		switch_to_blog( (int) $casecraft_ai_site_id );
		casecraft_ai_uninstall_site();
		restore_current_blog();
	}
} else {
	casecraft_ai_uninstall_site();
}
