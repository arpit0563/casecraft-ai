<?php
/**
 * Plugin Name:          CaseCraft AI
 * Description:          Production-grade phone case customizer for WooCommerce. Customers design covers right on the product page — phone brand/model selection, image upload, text with Google Fonts, curved text, layers, undo/redo, touch gestures — and order print-ready transparent 300 DPI PNG output. Requires WooCommerce.
 * Version:              1.0.0
 * Requires at least:    6.4
 * Requires PHP:         8.2
 * Tested up to:         7.0
 * WC requires at least: 8.5
 * WC tested up to:      10.8
 * Requires Plugins:     woocommerce
 * Author:               CaseCraft AI
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          casecraft-ai
 * Domain Path:          /languages
 *
 * CaseCraft AI bootstrap.
 *
 * Responsibilities of this file:
 *  1. Declare the plugin header (parsed by WordPress from this docblock).
 *  2. Block direct access.
 *  3. Define immutable plugin constants.
 *  4. Enforce minimum PHP / WordPress versions with a graceful admin notice.
 *  5. Load the core orchestrator class (which registers the autoloader).
 *  6. Register activation / deactivation lifecycle hooks.
 *  7. Expose the global `casecraft_ai()` accessor and boot the plugin.
 *
 * WooCommerce presence, HPOS compatibility declarations and feature gating are
 * handled inside the loader (includes/class-casecraft-ai.php) so that this
 * file stays dependency-light and load-order safe.
 *
 * @package CaseCraft_AI
 */

declare(strict_types=1);

// No direct access, ever.
defined( 'ABSPATH' ) || exit;

/*
|--------------------------------------------------------------------------
| Plugin Constants
|--------------------------------------------------------------------------
| All paths and URLs are derived from __FILE__ so the plugin works from
| wp-content/plugins, symlinked directories, and Bedrock-style layouts.
*/

/** Current plugin release version. */
define( 'CASECRAFT_AI_VERSION', '1.0.0' );

/** Database schema version. Bumped whenever includes/database/class-casecraft-ai-database.php changes. */
define( 'CASECRAFT_AI_DB_VERSION', '1.0.0' );

/** Minimum supported runtime versions. */
define( 'CASECRAFT_AI_MIN_PHP', '8.2' );
define( 'CASECRAFT_AI_MIN_WP', '6.4' );
define( 'CASECRAFT_AI_MIN_WC', '8.5' );

/** Absolute path to this bootstrap file. */
define( 'CASECRAFT_AI_PLUGIN_FILE', __FILE__ );

/** Plugin basename, e.g. casecraft-ai/casecraft-ai.php. */
define( 'CASECRAFT_AI_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

/** Trailing-slashed absolute filesystem path to the plugin root. */
define( 'CASECRAFT_AI_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );

/** Trailing-slashed URL to the plugin root. */
define( 'CASECRAFT_AI_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

/** Trailing-slashed path to the PHP application layer. */
define( 'CASECRAFT_AI_INCLUDES_DIR', CASECRAFT_AI_PLUGIN_DIR . 'includes/' );

/** Trailing-slashed path to the overridable template directory. */
define( 'CASECRAFT_AI_TEMPLATES_DIR', CASECRAFT_AI_PLUGIN_DIR . 'templates/' );

/** Trailing-slashed URL to the assets directory. */
define( 'CASECRAFT_AI_ASSETS_URL', CASECRAFT_AI_PLUGIN_URL . 'assets/' );

/** Translation text domain. */
define( 'CASECRAFT_AI_TEXT_DOMAIN', 'casecraft-ai' );

/*
|--------------------------------------------------------------------------
| Environment Guards
|--------------------------------------------------------------------------
| The plugin header already blocks activation on unsupported servers
| (Requires PHP / Requires at least), but these runtime guards protect
| against manual FTP installs and host-level downgrades. They fail
| gracefully with an actionable admin notice instead of a fatal error.
*/

if ( version_compare( PHP_VERSION, CASECRAFT_AI_MIN_PHP, '<' ) ) {
	add_action(
		'admin_notices',
		static function (): void {
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: 1: minimum required PHP version, 2: currently running PHP version. */
						__( 'CaseCraft AI requires PHP %1$s or newer; the server is running %2$s. The plugin is dormant until PHP is upgraded.', 'casecraft-ai' ),
						CASECRAFT_AI_MIN_PHP,
						PHP_VERSION
					)
				)
			);
		}
	);

	return;
}

if ( version_compare( get_bloginfo( 'version' ), CASECRAFT_AI_MIN_WP, '<' ) ) {
	add_action(
		'admin_notices',
		static function (): void {
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: 1: minimum required WordPress version, 2: currently running WordPress version. */
						__( 'CaseCraft AI requires WordPress %1$s or newer; this site is running %2$s. The plugin is dormant until WordPress is updated.', 'casecraft-ai' ),
						CASECRAFT_AI_MIN_WP,
						get_bloginfo( 'version' )
					)
				)
			);
		}
	);

	return;
}

/*
|--------------------------------------------------------------------------
| Core Loader
|--------------------------------------------------------------------------
| The orchestrator class registers the SPL autoloader at file load time,
| so every other CaseCraft_AI_* class referenced after this point resolves
| automatically. A missing core file produces a clean notice, not a fatal.
*/

if ( ! file_exists( CASECRAFT_AI_INCLUDES_DIR . 'class-casecraft-ai.php' ) ) {
	add_action(
		'admin_notices',
		static function (): void {
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: 1: plugin name, 2: relative path of the missing core file. */
						__( '%1$s could not find its core loader (%2$s). The installation appears corrupted — please delete and reinstall the plugin.', 'casecraft-ai' ),
						'CaseCraft AI',
						'includes/class-casecraft-ai.php'
					)
				)
			);
		}
	);

	return;
}

require_once CASECRAFT_AI_INCLUDES_DIR . 'class-casecraft-ai.php';

/*
|--------------------------------------------------------------------------
| Lifecycle Hooks
|--------------------------------------------------------------------------
| Callbacks are passed as class-name strings on purpose: WordPress resolves
| them lazily at hook-fire time, after the autoloader (registered by the
| core loader above) is available. Both callbacks receive $network_wide so
| the Activator/Deactivator can handle multisite installs correctly.
*/

register_activation_hook( CASECRAFT_AI_PLUGIN_FILE, array( 'CaseCraft_AI_Activator', 'activate' ) );
register_deactivation_hook( CASECRAFT_AI_PLUGIN_FILE, array( 'CaseCraft_AI_Deactivator', 'deactivate' ) );

/*
|--------------------------------------------------------------------------
| Global Accessor
|--------------------------------------------------------------------------
*/

if ( ! function_exists( 'casecraft_ai' ) ) {
	/**
	 * Returns the main CaseCraft AI singleton.
	 *
	 * Preferred entry point for themes, extensions, and internal code:
	 * `casecraft_ai()->get_component( ... )` etc. Avoids globals and
	 * guarantees the plugin is fully booted before use.
	 *
	 * @since 1.0.0
	 *
	 * @return CaseCraft_AI The single, fully-wired plugin instance.
	 */
	function casecraft_ai(): CaseCraft_AI {
		return CaseCraft_AI::instance();
	}
}

/*
|--------------------------------------------------------------------------
| Boot
|--------------------------------------------------------------------------
| Instantiating the loader wires every hook (including the WooCommerce
| `before_woocommerce_init` compatibility declarations). WooCommerce
| availability is verified inside the loader, which shows an admin notice
| and keeps the storefront inert when WooCommerce is missing — activation
| itself is never blocked, matching WooCommerce-extension best practice.
*/

casecraft_ai();
