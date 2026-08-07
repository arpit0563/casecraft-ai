<?php
/**
 * CaseCraft AI core orchestrator (loader).
 *
 * Responsibilities:
 *  1. Register the SPL autoloader for every CaseCraft_AI_* class
 *     (deterministic class map + inferred-path fallback).
 *  2. Enforce the singleton contract.
 *  3. Declare WooCommerce feature compatibility (HPOS + Cart/Checkout blocks)
 *     via `before_woocommerce_init`.
 *  4. Boot all components on `plugins_loaded`, conditionally:
 *       - i18n, asset registry, REST and AJAX layers always boot;
 *       - WooCommerce-dependent components boot only when WC is present
 *         and meets the minimum version;
 *       - Admin components boot on is_admin() (which also covers
 *         admin-ajax.php), frontend components boot everywhere else.
 *  5. Provide environment probes, a component registry and a logger.
 *
 * Component contract: every component hooks itself inside its own
 * constructor. The loader never touches hooks on a component's behalf.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// This file is only valid when loaded through the main plugin bootstrap.
defined( 'CASECRAFT_AI_VERSION' ) || exit;

/**
 * Class CaseCraft_AI
 *
 * Final, non-serializable singleton that wires the entire plugin.
 *
 * @since 1.0.0
 */
final class CaseCraft_AI {

	/**
	 * Singleton instance.
	 *
	 * @since 1.0.0
	 */
	private static ?CaseCraft_AI $instance = null;

	/**
	 * Live components, keyed by identifier.
	 *
	 * @since 1.0.0
	 * @var array<string, object>
	 */
	private array $components = array();

	/**
	 * Whether boot() has already executed.
	 *
	 * @since 1.0.0
	 */
	private bool $booted = false;

	/**
	 * Explicit class-to-file map (plugin-root-relative paths).
	 *
	 * Deterministic fast path for the autoloader: no filesystem probing
	 * for any class in this map. Keep in sync with the folder structure.
	 *
	 * @since 1.0.0
	 * @var array<string, string>
	 */
	private const CLASS_MAP = array(
		// Core lifecycle.
		'CaseCraft_AI_Activator'          => 'includes/class-casecraft-ai-activator.php',
		'CaseCraft_AI_Deactivator'        => 'includes/class-casecraft-ai-deactivator.php',
		'CaseCraft_AI_I18n'               => 'includes/class-casecraft-ai-i18n.php',
		'CaseCraft_AI_Assets'             => 'includes/class-casecraft-ai-assets.php',

		// Database layer.
		'CaseCraft_AI_Database'           => 'includes/database/class-casecraft-ai-database.php',

		// Data access (repositories).
		'CaseCraft_AI_Brand_Repository'   => 'includes/models/class-casecraft-ai-brand-repository.php',
		'CaseCraft_AI_Model_Repository'   => 'includes/models/class-casecraft-ai-model-repository.php',
		'CaseCraft_AI_Mockup_Repository'  => 'includes/models/class-casecraft-ai-mockup-repository.php',
		'CaseCraft_AI_Design_Repository'  => 'includes/models/class-casecraft-ai-design-repository.php',

		// Admin.
		'CaseCraft_AI_Admin'              => 'includes/admin/class-casecraft-ai-admin.php',
		'CaseCraft_AI_Admin_Menu'         => 'includes/admin/class-casecraft-ai-admin-menu.php',
		'CaseCraft_AI_Settings'           => 'includes/admin/class-casecraft-ai-settings.php',
		'CaseCraft_AI_Admin_Brands'       => 'includes/admin/class-casecraft-ai-admin-brands.php',
		'CaseCraft_AI_Admin_Models'       => 'includes/admin/class-casecraft-ai-admin-models.php',
		'CaseCraft_AI_Admin_Mockups'      => 'includes/admin/class-casecraft-ai-admin-mockups.php',
		'CaseCraft_AI_Admin_Products'     => 'includes/admin/class-casecraft-ai-admin-products.php',
		'CaseCraft_AI_Admin_Designs'      => 'includes/admin/class-casecraft-ai-admin-designs.php',
		'CaseCraft_AI_Admin_Orders'       => 'includes/admin/class-casecraft-ai-admin-orders.php',
		'CaseCraft_AI_Notices'            => 'includes/admin/class-casecraft-ai-notices.php',

		// Frontend.
		'CaseCraft_AI_Frontend'           => 'includes/frontend/class-casecraft-ai-frontend.php',
		'CaseCraft_AI_Product_Page'       => 'includes/frontend/class-casecraft-ai-product-page.php',
		'CaseCraft_AI_Cart'               => 'includes/frontend/class-casecraft-ai-cart.php',
		'CaseCraft_AI_Checkout'           => 'includes/frontend/class-casecraft-ai-checkout.php',
		'CaseCraft_AI_Shortcodes'         => 'includes/frontend/class-casecraft-ai-shortcodes.php',

		// WooCommerce integration.
		'CaseCraft_AI_WC_Compat'          => 'includes/woocommerce/class-casecraft-ai-wc-compat.php',
		'CaseCraft_AI_Pricing'            => 'includes/woocommerce/class-casecraft-ai-pricing.php',
		'CaseCraft_AI_Order_Meta'         => 'includes/woocommerce/class-casecraft-ai-order-meta.php',

		// REST API (namespace: casecraft/v1).
		'CaseCraft_AI_Rest'               => 'includes/api/class-casecraft-ai-rest.php',
		'CaseCraft_AI_Rest_Catalog'       => 'includes/api/class-casecraft-ai-rest-catalog.php',
		'CaseCraft_AI_Rest_Upload'        => 'includes/api/class-casecraft-ai-rest-upload.php',
		'CaseCraft_AI_Rest_Designs'       => 'includes/api/class-casecraft-ai-rest-designs.php',
		'CaseCraft_AI_Rest_Export'        => 'includes/api/class-casecraft-ai-rest-export.php',

		// AJAX fallback endpoints.
		'CaseCraft_AI_Ajax'               => 'includes/ajax/class-casecraft-ai-ajax.php',

		// Designer server side.
		'CaseCraft_AI_Designer'           => 'includes/designer/class-casecraft-ai-designer.php',
		'CaseCraft_AI_Design_Schema'      => 'includes/designer/class-casecraft-ai-design-schema.php',
		'CaseCraft_AI_Fonts'              => 'includes/designer/class-casecraft-ai-fonts.php',

		// Print export pipeline.
		'CaseCraft_AI_Export'             => 'includes/export/class-casecraft-ai-export.php',
		'CaseCraft_AI_Image_Processor'    => 'includes/export/class-casecraft-ai-image-processor.php',
		'CaseCraft_AI_Mask_Compositor'    => 'includes/export/class-casecraft-ai-mask-compositor.php',

		// Helpers.
		'CaseCraft_AI_Helper'             => 'includes/helpers/class-casecraft-ai-helper.php',
		'CaseCraft_AI_Storage'            => 'includes/helpers/class-casecraft-ai-storage.php',
		'CaseCraft_AI_Security'           => 'includes/helpers/class-casecraft-ai-security.php',
	);

	/**
	 * Subdirectories probed by the fallback resolver (relative to includes/).
	 *
	 * @since 1.0.0
	 * @var string[]
	 */
	private const AUTOLOAD_DIRS = array(
		'',
		'database/',
		'models/',
		'admin/',
		'frontend/',
		'woocommerce/',
		'api/',
		'ajax/',
		'designer/',
		'export/',
		'helpers/',
	);

	/**
	 * Returns the singleton instance, creating it on first call.
	 *
	 * @since 1.0.0
	 */
	public static function instance(): CaseCraft_AI {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * SPL autoloader for CaseCraft_AI_* classes.
	 *
	 * Resolution order:
	 *  1. Explicit CLASS_MAP entry (zero probing).
	 *  2. Inferred `class-{slug}.php` filename probed across the known
	 *     includes/ subdirectories, so newly added classes following the
	 *     naming convention autoload without a map change.
	 *
	 * Missing files never fatal here; the failure surfaces as a logged
	 * error when the class is actually used, keeping partial installs
	 * diagnosable instead of white-screening.
	 *
	 * @since 1.0.0
	 *
	 * @param string $class Fully-qualified class name.
	 */
	public static function autoload( string $class ): void {
		if ( 0 !== strpos( $class, 'CaseCraft_AI_' ) ) {
			return;
		}

		$file = self::resolve_class_file( $class );

		if ( '' !== $file && file_exists( $file ) ) {
			require_once $file;
		}
	}

	/**
	 * Resolves the absolute file path for a class name.
	 *
	 * @since 1.0.0
	 *
	 * @param string $class Fully-qualified class name.
	 * @return string Absolute path, or empty string when unresolved.
	 */
	private static function resolve_class_file( string $class ): string {
		if ( isset( self::CLASS_MAP[ $class ] ) ) {
			return CASECRAFT_AI_PLUGIN_DIR . self::CLASS_MAP[ $class ];
		}

		$slug = strtolower( str_replace( '_', '-', $class ) );
		$file = 'class-' . $slug . '.php';

		foreach ( self::AUTOLOAD_DIRS as $dir ) {
			$path = CASECRAFT_AI_INCLUDES_DIR . $dir . $file;

			if ( file_exists( $path ) ) {
				return $path;
			}
		}

		return '';
	}

	/**
	 * Constructor. Private: use CaseCraft_AI::instance().
	 *
	 * Registers the autoloader immediately (before any hook fires) so the
	 * activation/deactivation callbacks registered by the main plugin file
	 * can resolve their classes, then schedules compatibility declarations
	 * and the full boot.
	 *
	 * @since 1.0.0
	 */
	private function __construct() {
		spl_autoload_register( array( self::class, 'autoload' ) );

		add_action( 'before_woocommerce_init', array( $this, 'declare_wc_compatibility' ) );
		add_action( 'plugins_loaded', array( $this, 'boot' ), 10, 0 );
	}

	/**
	 * Declares WooCommerce feature compatibility.
	 *
	 * Runs on `before_woocommerce_init`; declaring here (instead of on
	 * activation) keeps the compatibility flags correct even when
	 * WooCommerce itself is updated after CaseCraft AI is installed.
	 *
	 * @since 1.0.0
	 */
	public function declare_wc_compatibility(): void {
		if ( ! class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			return;
		}

		// High-Performance Order Storage (custom order tables).
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
			'custom_order_tables',
			CASECRAFT_AI_PLUGIN_FILE,
			true
		);

		// Cart & Checkout blocks: cart-item data + order meta flows support blocks.
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
			'cart_checkout_blocks',
			CASECRAFT_AI_PLUGIN_FILE,
			true
		);
	}

	/**
	 * Boots every component. Fires on `plugins_loaded`.
	 *
	 * Boot matrix:
	 *  - i18n / assets / REST / AJAX ......... always (each self-gates).
	 *  - WooCommerce layer ................... only when WC is ready.
	 *  - Admin components .................... is_admin() (covers admin-ajax).
	 *  - Frontend components ................. every non-admin request.
	 *
	 * @since 1.0.0
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}

		$this->booted = true;

		/*
		 * Environment-agnostic layers.
		 */
		$this->register_component( 'i18n', CaseCraft_AI_I18n::class );
		$this->register_component( 'assets', CaseCraft_AI_Assets::class );
		$this->register_component( 'rest', CaseCraft_AI_Rest::class );
		$this->register_component( 'ajax', CaseCraft_AI_Ajax::class );

		/*
		 * WooCommerce-dependent layers.
		 */
		if ( ! $this->is_woocommerce_ready() ) {
			$this->register_wc_dependency_notice();

			return;
		}

		$this->register_component( 'wc_compat', CaseCraft_AI_WC_Compat::class );

		if ( is_admin() ) {
			$this->register_component( 'admin', CaseCraft_AI_Admin::class );
		} else {
			$this->register_component( 'frontend', CaseCraft_AI_Frontend::class );
		}
	}

	/**
	 * Instantiates a component class and stores it in the registry.
	 *
	 * Missing classes degrade gracefully (logged, not fatal) so a damaged
	 * or partially uploaded install never white-screens the store.
	 *
	 * @since 1.0.0
	 *
	 * @param string $id    Registry identifier.
	 * @param string $class Component class name.
	 */
	private function register_component( string $id, string $class ): void {
		if ( isset( $this->components[ $id ] ) ) {
			return;
		}

		if ( ! class_exists( $class ) ) {
			$this->log(
				sprintf( 'Component "%s" could not be loaded: class %s is missing.', $id, $class ),
				'error'
			);

			return;
		}

		$this->components[ $id ] = new $class();
	}

	/**
	 * Registers the admin notice shown while WooCommerce is missing or outdated.
	 *
	 * @since 1.0.0
	 */
	private function register_wc_dependency_notice(): void {
		add_action( 'admin_notices', array( $this, 'render_wc_dependency_notice' ) );
	}

	/**
	 * Renders the WooCommerce dependency notice.
	 *
	 * Visible only to users who can actually fix the problem.
	 *
	 * @since 1.0.0
	 */
	public function render_wc_dependency_notice(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		if ( $this->is_woocommerce_active() && ! $this->is_wc_version_supported() ) {
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: 1: minimum WooCommerce version, 2: installed WooCommerce version. */
						__( 'CaseCraft AI requires WooCommerce %1$s or newer (installed: %2$s). The designer stays disabled until WooCommerce is updated.', 'casecraft-ai' ),
						CASECRAFT_AI_MIN_WC,
						defined( 'WC_VERSION' ) ? WC_VERSION : __( 'unknown', 'casecraft-ai' )
					)
				)
			);

			return;
		}

		$install_url = wp_nonce_url(
			self_admin_url( 'update.php?action=install-plugin&plugin=woocommerce' ),
			'install-plugin_woocommerce'
		);

		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			wp_kses(
				sprintf(
					/* translators: %s: URL to install WooCommerce. */
					__( 'CaseCraft AI requires WooCommerce to be installed and active. <a href="%s">Install WooCommerce</a> to enable the phone case designer.', 'casecraft-ai' ),
					esc_url( $install_url )
				),
				array(
					'a' => array(
						'href' => array(),
					),
				)
			)
		);
	}

	/*
	|----------------------------------------------------------------------
	| Environment probes
	|----------------------------------------------------------------------
	*/

	/**
	 * Whether WooCommerce is loaded.
	 *
	 * @since 1.0.0
	 */
	public function is_woocommerce_active(): bool {
		return class_exists( 'WooCommerce' );
	}

	/**
	 * Whether the installed WooCommerce meets the minimum version.
	 *
	 * @since 1.0.0
	 */
	public function is_wc_version_supported(): bool {
		return defined( 'WC_VERSION' ) && version_compare( (string) WC_VERSION, CASECRAFT_AI_MIN_WC, '>=' );
	}

	/**
	 * Whether WooCommerce is present, active and new enough.
	 *
	 * @since 1.0.0
	 */
	public function is_woocommerce_ready(): bool {
		return $this->is_woocommerce_active() && $this->is_wc_version_supported();
	}

	/**
	 * Whether the current request is a REST API request.
	 *
	 * @since 1.0.0
	 */
	public function is_rest_request(): bool {
		return defined( 'REST_REQUEST' ) && REST_REQUEST;
	}

	/*
	|----------------------------------------------------------------------
	| Accessors
	|----------------------------------------------------------------------
	*/

	/**
	 * Plugin semantic version.
	 *
	 * @since 1.0.0
	 */
	public function get_version(): string {
		return CASECRAFT_AI_VERSION;
	}

	/**
	 * Database schema version.
	 *
	 * @since 1.0.0
	 */
	public function get_db_version(): string {
		return CASECRAFT_AI_DB_VERSION;
	}

	/**
	 * Returns a registered component, or null when absent.
	 *
	 * Usage: `casecraft_ai()->get_component( 'admin' )`.
	 *
	 * @since 1.0.0
	 *
	 * @param string $id Registry identifier (i18n|assets|rest|ajax|wc_compat|admin|frontend).
	 */
	public function get_component( string $id ): ?object {
		return $this->components[ $id ] ?? null;
	}

	/*
	|----------------------------------------------------------------------
	| Logging
	|----------------------------------------------------------------------
	*/

	/**
	 * Writes to the WooCommerce logger when available, error_log otherwise.
	 *
	 * All entries are namespaced with the source `casecraft-ai` so they are
	 * filterable in WooCommerce → Status → Logs.
	 *
	 * @since 1.0.0
	 *
	 * @param string               $message Human-readable message.
	 * @param string               $level   Log level (emergency|alert|critical|error|warning|notice|info|debug).
	 * @param array<string,mixed>  $context Optional structured context.
	 */
	public function log( string $message, string $level = 'info', array $context = array() ): void {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->log(
				$level,
				$message,
				array_merge( array( 'source' => 'casecraft-ai' ), $context )
			);

			return;
		}

		error_log( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Fallback when WC logger is unavailable.
			sprintf(
				'[casecraft-ai][%s] %s%s',
				$level,
				$message,
				$context ? ' ' . wp_json_encode( $context ) : ''
			)
		);
	}

	/*
	|----------------------------------------------------------------------
	| Singleton hardening
	|----------------------------------------------------------------------
	*/

	/**
	 * Cloning is forbidden.
	 *
	 * @since 1.0.0
	 */
	private function __clone() {
		// Intentionally empty: singleton must never be cloned.
	}

	/**
	 * Unserializing is forbidden.
	 *
	 * @since 1.0.0
	 *
	 * @throws RuntimeException Always.
	 */
	public function __wakeup(): void {
		throw new RuntimeException( esc_html__( 'Unserializing the CaseCraft AI singleton is not allowed.', 'casecraft-ai' ) );
	}
}
