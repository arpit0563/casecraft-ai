<?php
/**
 * CaseCraft AI asset registry.
 *
 * The SINGLE place where every stylesheet and script is registered and
 * enqueued. Guarantees:
 *
 *  - every handle registered exactly once (no duplicates, ever);
 *  - versioned with CASECRAFT_AI_VERSION for clean cache busting;
 *  - designer stack loads ONLY on eligible surfaces, triggered by the
 *    `casecraft_ai_designer_assets_requested` contract;
 *  - deterministic script order through an explicit dependency chain;
 *  - admin scripts scoped per screen via the menu's hook suffixes;
 *  - RTL: one override stylesheet appended after whichever base styles
 *    actually loaded (matches the single-file rtl strategy in assets/).
 *
 * Handles (canonical names — used by every consumer):
 *
 *   casecraft-ai-fabric            pinned Fabric.js (CDN/local, filtered)
 *   casecraft-ai-designer-core     designer app bootstrap
 *   …canvas/history/images/crop/text/layers/toolbar/gestures/shortcuts/save
 *   casecraft-ai-product           product page glue
 *   casecraft-ai-cart              cart/checkout glue
 *   casecraft-ai-designer-css      designer UI styles
 *   casecraft-ai-frontend-css      storefront integration styles
 *   casecraft-ai-admin-css / -js   admin chrome + shared utilities
 *   casecraft-ai-{brands|models|mockups|settings}-js  screen scripts
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only valid when loaded through the main plugin bootstrap.
defined( 'CASECRAFT_AI_VERSION' ) || exit;

/**
 * Class CaseCraft_AI_Assets
 *
 * @since 1.0.0
 */
final class CaseCraft_AI_Assets {

	/*
	|----------------------------------------------------------------------
	| Canonical handles
	|----------------------------------------------------------------------
	*/

	public const FABRIC        = 'casecraft-ai-fabric';

	public const DS_CORE       = 'casecraft-ai-designer-core';
	public const DS_DEVICE     = 'casecraft-ai-designer-device';
	public const DS_CANVAS     = 'casecraft-ai-designer-canvas';
	public const DS_HISTORY    = 'casecraft-ai-designer-history';
	public const DS_IMAGES     = 'casecraft-ai-designer-images';
	public const DS_CROP       = 'casecraft-ai-designer-crop';
	public const DS_TEXT       = 'casecraft-ai-designer-text';
	public const DS_LAYERS     = 'casecraft-ai-designer-layers';
	public const DS_TOOLBAR    = 'casecraft-ai-designer-toolbar';
	public const DS_GESTURES   = 'casecraft-ai-designer-gestures';
	public const DS_SHORTCUTS  = 'casecraft-ai-designer-shortcuts';
	public const DS_SAVE       = 'casecraft-ai-designer-save';

	public const JS_PRODUCT    = 'casecraft-ai-product';
	public const JS_CART       = 'casecraft-ai-cart';

	public const CSS_DESIGNER  = 'casecraft-ai-designer-css';
	public const CSS_FRONTEND  = 'casecraft-ai-frontend-css';
	public const CSS_ADMIN     = 'casecraft-ai-admin-css';
	public const CSS_RTL       = 'casecraft-ai-rtl-css';

	public const JS_ADMIN      = 'casecraft-ai-admin-js';
	public const JS_BRANDS     = 'casecraft-ai-brands-js';
	public const JS_MODELS     = 'casecraft-ai-models-js';
	public const JS_MOCKUPS    = 'casecraft-ai-mockups-js';
	public const JS_SETTINGS   = 'casecraft-ai-settings-js';

	/**
	 * Base styles enqueued this request (targets for the RTL override).
	 *
	 * @since 1.0.0
	 * @var string[]
	 */
	private array $loaded_styles = array();

	/**
	 * Designer bootstrap (Fabric URL resolution).
	 *
	 * @since 1.0.0
	 */
	private ?CaseCraft_AI_Designer $designer = null;

	/**
	 * Constructor: hooks registration + conditional enqueues.
	 *
	 * @since 1.0.0
	 *
	 * @param CaseCraft_AI_Designer|null $designer Injectable for tests.
	 */
	public function __construct( ?CaseCraft_AI_Designer $designer = null ) {
		$this->designer = $designer;

		add_action( 'init', array( $this, 'register_all' ), 5, 0 );

		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_front' ), 25, 0 );
		add_action( 'casecraft_ai_designer_assets_requested', array( $this, 'enqueue_designer_stack' ), 10, 0 );

		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin' ), 20, 1 );
	}

	/*
	|----------------------------------------------------------------------
	| Registration (once, early)
	|----------------------------------------------------------------------
	*/

	/**
	 * Registers every handle. Registration never outputs anything, so it
	 * is safe on all requests and enables late enqueues (shortcodes).
	 *
	 * @since 1.0.0
	 */
	public function register_all(): void {
		$version  = CASECRAFT_AI_VERSION;
		$js_url   = CASECRAFT_AI_ASSETS_URL . 'js/';
		$css_url  = CASECRAFT_AI_ASSETS_URL . 'css/';

		// Fabric.js (pinned; local vendor copy auto-detected by the Designer).
		wp_register_script(
			self::FABRIC,
			$this->designer()->fabric_url(),
			array(),
			CaseCraft_AI_Designer::FABRIC_VERSION,
			true
		);

		// Designer stack — explicit dependency chain = deterministic order.
		$designer_scripts = array(
			self::DS_CORE      => array( self::FABRIC ),
			self::DS_DEVICE    => array( self::DS_CORE ),
			self::DS_CANVAS    => array( self::DS_DEVICE ),
			self::DS_HISTORY   => array( self::DS_CANVAS ),
			self::DS_IMAGES    => array( self::DS_HISTORY ),
			self::DS_CROP      => array( self::DS_IMAGES ),
			self::DS_TEXT      => array( self::DS_CROP ),
			self::DS_LAYERS    => array( self::DS_TEXT ),
			self::DS_TOOLBAR   => array( self::DS_LAYERS ),
			self::DS_GESTURES  => array( self::DS_TOOLBAR ),
			self::DS_SHORTCUTS => array( self::DS_GESTURES ),
			self::DS_SAVE      => array( self::DS_SHORTCUTS ),
		);

		foreach ( $designer_scripts as $handle => $deps ) {
			// Handle "casecraft-ai-designer-core" maps to file "casecraft-ai-core.js".
			wp_register_script(
				$handle,
				$js_url . 'designer/' . str_replace( 'casecraft-ai-designer-', 'casecraft-ai-', $handle ) . '.js',
				$deps,
				$version,
				true
			);
		}

		wp_register_script( self::JS_PRODUCT, $js_url . 'frontend/casecraft-ai-product.js', array( self::DS_SAVE ), $version, true );
		wp_register_script( self::JS_CART, $js_url . 'frontend/casecraft-ai-cart.js', array(), $version, true );

		wp_register_style( self::CSS_DESIGNER, $css_url . 'casecraft-ai-designer.css', array(), $version );
		wp_register_style( self::CSS_FRONTEND, $css_url . 'casecraft-ai-frontend.css', array(), $version );
		wp_register_style( self::CSS_ADMIN, $css_url . 'casecraft-ai-admin.css', array(), $version );
		wp_register_style( self::CSS_RTL, $css_url . 'casecraft-ai-rtl.css', array(), $version );

		wp_register_script( self::JS_ADMIN, $js_url . 'admin/casecraft-ai-admin.js', array(), $version, true );
		wp_register_script( self::JS_BRANDS, $js_url . 'admin/casecraft-ai-brands.js', array( self::JS_ADMIN ), $version, true );
		wp_register_script( self::JS_MODELS, $js_url . 'admin/casecraft-ai-models.js', array( self::JS_ADMIN ), $version, true );
		wp_register_script( self::JS_MOCKUPS, $js_url . 'admin/casecraft-ai-mockups.js', array( self::JS_ADMIN ), $version, true );
		wp_register_script( self::JS_SETTINGS, $js_url . 'admin/casecraft-ai-settings.js', array( self::JS_ADMIN ), $version, true );
	}

	/*
	|----------------------------------------------------------------------
	| Frontend enqueues
	|----------------------------------------------------------------------
	*/

	/**
	 * Loads the light storefront assets where integration renders.
	 *
	 * @since 1.0.0
	 */
	public function enqueue_front(): void {
		if ( CaseCraft_AI_Frontend::is_customizable_product_page() ) {
			$this->enqueue_style( self::CSS_FRONTEND );

			// The designer stack itself arrives through the
			// assets-requested action fired by the product page component.
		}

		if ( $this->is_cart_or_checkout() ) {
			$this->enqueue_style( self::CSS_FRONTEND );
			wp_enqueue_script( self::JS_CART );
		}
	}

	/**
	 * Loads the full designer stack (contract action from product page
	 * and shortcodes).
	 *
	 * @since 1.0.0
	 */
	public function enqueue_designer_stack(): void {
		wp_enqueue_script( self::DS_SAVE ); // Chain pulls the whole stack.
		wp_enqueue_script( self::JS_PRODUCT );
		$this->enqueue_style( self::CSS_DESIGNER );
		$this->enqueue_style( self::CSS_FRONTEND );
	}

	/*
	|----------------------------------------------------------------------
	| Admin enqueues
	|----------------------------------------------------------------------
	*/

	/**
	 * Loads admin assets scoped to the exact screen.
	 *
	 * @since 1.0.0
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public function enqueue_admin( string $hook ): void {
		$screen = $this->plugin_screen_for_hook( $hook );

		if ( '' === $screen ) {
			// Product edit screens carry the CaseCraft tab + media pickers.
			if ( $this->is_product_edit_screen() ) {
				$this->enqueue_style( self::CSS_ADMIN );
				wp_enqueue_script( self::JS_ADMIN );
				$this->localize_admin();
				wp_enqueue_media();
			}

			return;
		}

		$this->enqueue_style( self::CSS_ADMIN );
		wp_enqueue_script( self::JS_ADMIN );
		$this->localize_admin();

		$screen_scripts = array(
			'brands'  => self::JS_BRANDS,
			'models'  => self::JS_MODELS,
			'mockups' => self::JS_MOCKUPS,
			'settings' => self::JS_SETTINGS,
		);

		if ( isset( $screen_scripts[ $screen ] ) ) {
			wp_enqueue_script( $screen_scripts[ $screen ] );
		}

		// Screens with media-library pickers.
		if ( in_array( $screen, array( 'brands', 'mockups' ), true ) ) {
			wp_enqueue_media();
		}
	}

	/**
	 * Shared admin localization (notices, toggles, confirms).
	 *
	 * @since 1.0.0
	 */
	private function localize_admin(): void {
		wp_localize_script(
			self::JS_ADMIN,
			'CaseCraftAIAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => CaseCraft_AI_Security::create_nonce( 'casecraft_ai_admin' ),
				'i18n'    => array(
					'genericError' => __( 'Something went wrong. Please try again.', 'casecraft-ai' ),
					'saved'        => __( 'Saved.', 'casecraft-ai' ),
				),
			)
		);
	}

	/*
	|----------------------------------------------------------------------
	| Helpers
	|----------------------------------------------------------------------
	*/

	/**
	 * Enqueues a style and records it for the RTL override.
	 *
	 * @since 1.0.0
	 *
	 * @param string $handle Style handle.
	 */
	private function enqueue_style( string $handle ): void {
		wp_enqueue_style( $handle );

		if ( ! in_array( $handle, $this->loaded_styles, true ) ) {
			$this->loaded_styles[] = $handle;
		}

		if ( is_rtl() && ! wp_style_is( self::CSS_RTL, 'enqueued' ) ) {
			wp_enqueue_style( self::CSS_RTL );
		}
	}

	/**
	 * Whether the request is cart or checkout (classic or block pages).
	 *
	 * @since 1.0.0
	 */
	private function is_cart_or_checkout(): bool {
		if ( ! function_exists( 'is_cart' ) ) {
			return false;
		}

		return is_cart() || is_checkout();
	}

	/**
	 * Whether the current admin screen is a product editor.
	 *
	 * @since 1.0.0
	 */
	private function is_product_edit_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( null === $screen || 'product' !== $screen->post_type ) {
			return false;
		}

		return in_array( $screen->id, array( 'product' ), true );
	}

	/**
	 * Maps an admin hook suffix back to a plugin screen key.
	 *
	 * @since 1.0.0
	 *
	 * @param string $hook Hook suffix.
	 * @return string Screen key or empty string.
	 */
	private function plugin_screen_for_hook( string $hook ): string {
		$admin = casecraft_ai()->get_component( 'admin' );

		if ( ! $admin instanceof CaseCraft_AI_Admin ) {
			return '';
		}

		$menu = $admin->get( 'menu' );

		if ( ! $menu instanceof CaseCraft_AI_Admin_Menu ) {
			return '';
		}

		foreach ( $menu->get_page_hooks() as $screen => $suffix ) {
			if ( $suffix === $hook ) {
				return (string) $screen;
			}
		}

		return '';
	}

	/**
	 * Lazy designer accessor.
	 *
	 * @since 1.0.0
	 */
	private function designer(): CaseCraft_AI_Designer {
		if ( null === $this->designer ) {
			$this->designer = new CaseCraft_AI_Designer();
		}

		return $this->designer;
	}
}
