<?php
/**
 * CaseCraft AI product page integration.
 *
 * What a customer sees on a customizable product page:
 *  1. A "Customize Your Case" CTA directly above the add-to-cart button
 *     (templates/product/product-customizer-button.php, overridable).
 *  2. The full-screen designer shell mounted in wp_footer
 *     (templates/designer/designer-app.php, overridable).
 *  3. The complete designer config localized as `CaseCraftAIConfig`
 *     (see CaseCraft_AI_Designer::get_config) on the core script handle.
 *
 * Gating: everything renders only when the product has the customizer
 * enabled AND the visitor may design (accounts always; guests when the
 * setting allows) — identical rules on server and client.
 *
 * Asset flow: this component FIRES `casecraft_ai_designer_assets_requested`
 * on eligible pages; the asset registry listens and enqueues the designer
 * stack. Localization targets the registry's core handle. Nothing loads
 * on non-eligible pages — page caches stay clean.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only valid when loaded through the main plugin bootstrap.
defined( 'CASECRAFT_AI_VERSION' ) || exit;

/**
 * Class CaseCraft_AI_Product_Page
 *
 * @since 1.0.0
 */
final class CaseCraft_AI_Product_Page {

	/**
	 * Script handle receiving the localized config. Registered by the
	 * asset registry; the literal is shared intentionally (single point
	 * of truth for the designer entry handle).
	 *
	 * @since 1.0.0
	 */
	public const DESIGNER_CORE_HANDLE = 'casecraft-ai-designer-core';

	/**
	 * Global JS config object name.
	 *
	 * @since 1.0.0
	 */
	public const CONFIG_OBJECT = 'CaseCraftAIConfig';

	/**
	 * Designer bootstrap (config builder).
	 *
	 * @since 1.0.0
	 */
	private ?CaseCraft_AI_Designer $designer = null;

	/**
	 * Whether the designer shell was already rendered this request.
	 *
	 * @since 1.0.0
	 */
	private bool $modal_rendered = false;

	/**
	 * Constructor: wires product-page hooks.
	 *
	 * @since 1.0.0
	 *
	 * @param CaseCraft_AI_Designer|null $designer Injectable for tests.
	 */
	public function __construct( ?CaseCraft_AI_Designer $designer = null ) {
		$this->designer = $designer ?? new CaseCraft_AI_Designer();

		add_action( 'wp_enqueue_scripts', array( $this, 'register_designer_assets' ), 20, 0 );
		add_action( 'woocommerce_before_add_to_cart_button', array( $this, 'render_customize_button' ), 10, 0 );
		// Priority 9: render the shell BEFORE footer scripts print (they
		// hook wp_footer at priority 20), so the DOM node always exists
		// when the designer JS executes.
		add_action( 'wp_footer', array( $this, 'render_designer_shell' ), 9, 0 );
		add_filter( 'body_class', array( $this, 'add_body_class' ), 10, 1 );
	}

	/*
	|----------------------------------------------------------------------
	| Assets + config
	|----------------------------------------------------------------------
	*/

	/**
	 * Requests designer assets and localizes the config on eligible pages.
	 *
	 * @since 1.0.0
	 */
	public function register_designer_assets(): void {
		if ( ! $this->is_designer_page() ) {
			return;
		}

		/**
		 * Signals the asset registry to enqueue the designer stack.
		 *
		 * Fired only on eligible product pages, so scripts/CSS never load
		 * anywhere else.
		 *
		 * @since 1.0.0
		 *
		 * @param int $product_id Current product ID.
		 */
		do_action( 'casecraft_ai_designer_assets_requested', (int) get_the_ID() );

		wp_localize_script(
			self::DESIGNER_CORE_HANDLE,
			self::CONFIG_OBJECT,
			$this->designer->get_config( (int) get_the_ID() )
		);
	}

	/*
	|----------------------------------------------------------------------
	| Rendering
	|----------------------------------------------------------------------
	*/

	/**
	 * Renders the customize CTA above the add-to-cart button.
	 *
	 * @since 1.0.0
	 */
	public function render_customize_button(): void {
		if ( ! $this->is_designer_page() ) {
			return;
		}

		$product_id = (int) get_the_ID();

		/**
		 * Filters the CTA label.
		 *
		 * @since 1.0.0
		 *
		 * @param string $label      Button label.
		 * @param int    $product_id Product ID.
		 */
		$label = (string) apply_filters(
			'casecraft_ai_customize_button_label',
			__( 'Customize Your Case', 'casecraft-ai' ),
			$product_id
		);

		CaseCraft_AI_Helper::get_template(
			'product/product-customizer-button.php',
			array(
				'product_id' => $product_id,
				'label'      => $label,
			)
		);
	}

	/**
	 * Mounts the designer shell once, in the footer.
	 *
	 * The shell is a hidden full-screen overlay; the CTA toggles it.
	 * Rendering once per request keeps the DOM light and avoids
	 * duplicate-canvas bugs if themes fire wp_footer hooks oddly.
	 *
	 * @since 1.0.0
	 */
	public function render_designer_shell(): void {
		if ( $this->modal_rendered || ! $this->is_designer_page() ) {
			return;
		}

		$this->modal_rendered = true;

		CaseCraft_AI_Helper::get_template(
			'designer/designer-app.php',
			array(
				'product_id' => (int) get_the_ID(),
			)
		);
	}

	/**
	 * Adds a styling hook class to the body on eligible pages.
	 *
	 * @since 1.0.0
	 *
	 * @param string[] $classes Body classes.
	 * @return string[]
	 */
	public function add_body_class( array $classes ): array {
		if ( $this->is_designer_page() ) {
			$classes[] = 'casecraft-ai-designer-page';
		}

		return $classes;
	}

	/*
	|----------------------------------------------------------------------
	| Gates
	|----------------------------------------------------------------------
	*/

	/**
	 * Full eligibility check for the current request.
	 *
	 * @since 1.0.0
	 */
	private function is_designer_page(): bool {
		return CaseCraft_AI_Frontend::is_customizable_product_page()
			&& CaseCraft_AI_Frontend::visitor_may_design();
	}
}
