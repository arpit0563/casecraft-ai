<?php
/**
 * CaseCraft AI admin menu.
 *
 * Responsibilities:
 *  1. Register the top-level "CaseCraft AI" menu and all submenus
 *     (Dashboard, Brands, Models, Mockups, Designs, Settings), gated by
 *     the `casecraft_ai_manage` capability seeded at activation.
 *  2. Render each screen through the overridable admin templates in
 *     templates/admin/ (missing templates degrade to a logged, translated
 *     notice — never a fatal, never a white screen).
 *  3. Expose page hook suffixes so the asset registry can scope
 *     scripts/styles to exactly the plugin's screens.
 *  4. Consume the one-time activation redirect transient set by the
 *     Activator and land merchants on the CaseCraft AI dashboard.
 *
 * Screen-specific logic (list tables, forms, AJAX) lives in the screen
 * classes; this class only owns navigation and page chrome.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only valid when loaded through the main plugin bootstrap.
defined( 'CASECRAFT_AI_VERSION' ) || exit;

/**
 * Class CaseCraft_AI_Admin_Menu
 *
 * @since 1.0.0
 */
final class CaseCraft_AI_Admin_Menu {

	/**
	 * Top-level menu slug. Doubles as the dashboard submenu slug, which is
	 * how WordPress keeps the parent item highlighted.
	 *
	 * @since 1.0.0
	 */
	public const MENU_SLUG = 'casecraft-ai';

	/**
	 * Menu position: immediately after WooCommerce (55).
	 *
	 * @since 1.0.0
	 */
	private const MENU_POSITION = '55.5';

	/**
	 * Registered submenus: slug => screen key.
	 *
	 * The dashboard entry intentionally reuses MENU_SLUG.
	 *
	 * @since 1.0.0
	 * @var array<string, string>
	 */
	private const SUBMENUS = array(
		'casecraft-ai'         => 'dashboard',
		'casecraft-ai-brands'  => 'brands',
		'casecraft-ai-models'  => 'models',
		'casecraft-ai-mockups' => 'mockups',
		'casecraft-ai-designs' => 'designs',
		'casecraft-ai-settings' => 'settings',
	);

	/**
	 * Page hook suffixes keyed by screen key, populated on admin_menu.
	 *
	 * @since 1.0.0
	 * @var array<string, string>
	 */
	private array $page_hooks = array();

	/**
	 * Human-readable screen titles keyed by screen key.
	 *
	 * @since 1.0.0
	 * @var array<string, string>
	 */
	private array $titles = array();

	/**
	 * Constructor: wires the menu hooks.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		$this->titles = array(
			'dashboard' => __( 'CaseCraft AI Dashboard', 'casecraft-ai' ),
			'brands'    => __( 'Phone Brands', 'casecraft-ai' ),
			'models'    => __( 'Phone Models', 'casecraft-ai' ),
			'mockups'   => __( 'Mockups & Masks', 'casecraft-ai' ),
			'designs'   => __( 'Customer Designs', 'casecraft-ai' ),
			'settings'  => __( 'CaseCraft AI Settings', 'casecraft-ai' ),
		);

		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_init', array( $this, 'maybe_redirect_after_activation' ) );
	}

	/*
	|----------------------------------------------------------------------
	| Registration
	|----------------------------------------------------------------------
	*/

	/**
	 * Registers the top-level menu and every submenu page.
	 *
	 * Fires on `admin_menu`. Every page requires the plugin capability, so
	 * unauthorized users never even see the menu.
	 *
	 * @since 1.0.0
	 */
	public function register_menu(): void {
		$capability = CaseCraft_AI_Activator::CAPABILITY;

		$this->page_hooks['dashboard'] = (string) add_menu_page(
			$this->titles['dashboard'],
			__( 'CaseCraft AI', 'casecraft-ai' ),
			$capability,
			self::MENU_SLUG,
			array( $this, 'render_dashboard_page' ),
			'dashicons-smartphone',
			self::MENU_POSITION
		);

		$this->page_hooks['brands'] = (string) add_submenu_page(
			self::MENU_SLUG,
			$this->titles['brands'],
			__( 'Brands', 'casecraft-ai' ),
			$capability,
			'casecraft-ai-brands',
			array( $this, 'render_brands_page' )
		);

		$this->page_hooks['models'] = (string) add_submenu_page(
			self::MENU_SLUG,
			$this->titles['models'],
			__( 'Models', 'casecraft-ai' ),
			$capability,
			'casecraft-ai-models',
			array( $this, 'render_models_page' )
		);

		$this->page_hooks['mockups'] = (string) add_submenu_page(
			self::MENU_SLUG,
			$this->titles['mockups'],
			__( 'Mockups', 'casecraft-ai' ),
			$capability,
			'casecraft-ai-mockups',
			array( $this, 'render_mockups_page' )
		);

		$this->page_hooks['designs'] = (string) add_submenu_page(
			self::MENU_SLUG,
			$this->titles['designs'],
			__( 'Designs', 'casecraft-ai' ),
			$capability,
			'casecraft-ai-designs',
			array( $this, 'render_designs_page' )
		);

		$this->page_hooks['settings'] = (string) add_submenu_page(
			self::MENU_SLUG,
			$this->titles['settings'],
			__( 'Settings', 'casecraft-ai' ),
			$capability,
			'casecraft-ai-settings',
			array( $this, 'render_settings_page' )
		);

		/**
		 * Fires after all CaseCraft AI admin pages are registered.
		 *
		 * Screen classes use this to attach list-table and form handlers
		 * against the now-known hook suffixes.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, string> $page_hooks Hook suffixes keyed by screen key.
		 */
		do_action( 'casecraft_ai_admin_menu_registered', $this->page_hooks );
	}

	/*
	|----------------------------------------------------------------------
	| Page rendering
	|----------------------------------------------------------------------
	*/

	/**
	 * Renders the Dashboard screen.
	 *
	 * @since 1.0.0
	 */
	public function render_dashboard_page(): void {
		$this->render_page( 'dashboard' );
	}

	/**
	 * Renders the Phone Brands screen.
	 *
	 * @since 1.0.0
	 */
	public function render_brands_page(): void {
		$this->render_page( 'brands' );
	}

	/**
	 * Renders the Phone Models screen.
	 *
	 * @since 1.0.0
	 */
	public function render_models_page(): void {
		$this->render_page( 'models' );
	}

	/**
	 * Renders the Mockups & Masks screen.
	 *
	 * @since 1.0.0
	 */
	public function render_mockups_page(): void {
		$this->render_page( 'mockups' );
	}

	/**
	 * Renders the Customer Designs screen.
	 *
	 * @since 1.0.0
	 */
	public function render_designs_page(): void {
		$this->render_page( 'designs' );
	}

	/**
	 * Renders the Settings screen.
	 *
	 * @since 1.0.0
	 */
	public function render_settings_page(): void {
		$this->render_page( 'settings' );
	}

	/**
	 * Shared page renderer: standard WordPress chrome + template include.
	 *
	 * Templates live in templates/admin/page-{screen}.php and can be
	 * overridden by themes via {theme}/casecraft-ai/admin/page-{screen}.php
	 * (resolution handled by CaseCraft_AI_Helper::locate_template()).
	 *
	 * @since 1.0.0
	 *
	 * @param string $screen Screen key (dashboard|brands|models|mockups|designs|settings).
	 */
	private function render_page( string $screen ): void {
		if ( ! current_user_can( CaseCraft_AI_Activator::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to access this screen.', 'casecraft-ai' ) );
		}

		$title = $this->titles[ $screen ] ?? __( 'CaseCraft AI', 'casecraft-ai' );

		printf(
			'<div class="wrap casecraft-ai-admin" id="casecraft-ai-admin-%1$s" data-casecraft-page="%1$s">',
			esc_attr( $screen )
		);

		printf( '<h1 class="wp-heading-inline">%s</h1>', esc_html( $title ) );

		/**
		 * Fires inside the page header (used for primary action buttons).
		 *
		 * @since 1.0.0
		 *
		 * @param string $screen Screen key.
		 */
		do_action( 'casecraft_ai_admin_page_header', $screen );
		do_action( "casecraft_ai_admin_page_header_{$screen}" );

		echo '<hr class="wp-header-end" />';
		echo '<div class="casecraft-ai-admin__body">';

		$template = $this->locate_admin_template( $screen );

		if ( '' !== $template ) {
			/**
			 * Fires immediately before the screen template is included.
			 *
			 * @since 1.0.0
			 *
			 * @param string $template Absolute template path.
			 */
			do_action( 'casecraft_ai_before_admin_template', $template );

			include $template;
		} else {
			casecraft_ai()->log(
				sprintf( 'Admin template for screen "%s" could not be located.', $screen ),
				'error'
			);

			printf(
				'<div class="notice notice-error inline"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %s: expected template file name. */
						__( 'The screen template (templates/admin/page-%s.php) is missing. Please verify the CaseCraft AI installation.', 'casecraft-ai' ),
						$screen
					)
				)
			);
		}

		echo '</div>';
		echo '</div>';
	}

	/**
	 * Locates a screen template, honoring child-theme overrides.
	 *
	 * @since 1.0.0
	 *
	 * @param string $screen Screen key.
	 * @return string Absolute path, or empty string when not found.
	 */
	private function locate_admin_template( string $screen ): string {
		$file     = 'admin/page-' . $screen . '.php';
		$candidate_overrides = array(
			trailingslashit( get_stylesheet_directory() ) . 'casecraft-ai/' . $file,
			trailingslashit( get_template_directory() ) . 'casecraft-ai/' . $file,
		);

		foreach ( $candidate_overrides as $candidate ) {
			if ( file_exists( $candidate ) ) {
				return $candidate;
			}
		}

		$plugin_template = CASECRAFT_AI_TEMPLATES_DIR . $file;

		return file_exists( $plugin_template ) ? $plugin_template : '';
	}

	/*
	|----------------------------------------------------------------------
	| Activation redirect
	|----------------------------------------------------------------------
	*/

	/**
	 * Performs the one-time redirect to the plugin dashboard after activation.
	 *
	 * The transient is deleted before any redirect attempt so a failed
	 * redirect can never loop. Only users with the plugin capability and
	 * single-site activations redirect (network admins manage the network
	 * screen, not a site dashboard).
	 *
	 * @since 1.0.0
	 */
	public function maybe_redirect_after_activation(): void {
		if ( ! get_transient( CaseCraft_AI_Activator::REDIRECT_TRANSIENT ) ) {
			return;
		}

		delete_transient( CaseCraft_AI_Activator::REDIRECT_TRANSIENT );

		if ( is_network_admin() || wp_doing_ajax() || ! current_user_can( CaseCraft_AI_Activator::CAPABILITY ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation check.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

		if ( 0 === strpos( $page, 'casecraft-ai' ) ) {
			return; // Already landing somewhere inside the plugin.
		}

		wp_safe_redirect( $this->get_dashboard_url() );
		exit;
	}

	/*
	|----------------------------------------------------------------------
	| Accessors
	|----------------------------------------------------------------------
	*/

	/**
	 * All registered page hook suffixes, keyed by screen key.
	 *
	 * Available after `admin_menu` has fired.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, string>
	 */
	public function get_page_hooks(): array {
		return $this->page_hooks;
	}

	/**
	 * Hook suffix for one screen, when registered.
	 *
	 * @since 1.0.0
	 *
	 * @param string $screen Screen key.
	 */
	public function get_page_hook( string $screen ): ?string {
		return $this->page_hooks[ $screen ] ?? null;
	}

	/**
	 * Absolute URL of the plugin dashboard.
	 *
	 * @since 1.0.0
	 */
	public function get_dashboard_url(): string {
		return add_query_arg( 'page', self::MENU_SLUG, self_admin_url( 'admin.php' ) );
	}

	/**
	 * Absolute URL of any plugin screen.
	 *
	 * @since 1.0.0
	 *
	 * @param string               $slug   Full page slug (see SUBMENUS keys).
	 * @param array<string,string> $params Extra query args (add_query_arg encodes them).
	 */
	public function get_screen_url( string $slug, array $params = array() ): string {
		$params['page'] = $slug;

		return add_query_arg( $params, self_admin_url( 'admin.php' ) );
	}

	/**
	 * Whether the current admin screen belongs to this plugin.
	 *
	 * @since 1.0.0
	 */
	public function is_plugin_screen(): bool {
		$screen = get_current_screen();

		if ( null === $screen || array() === $this->page_hooks ) {
			return false;
		}

		return in_array( $screen->id, $this->page_hooks, true );
	}
}
