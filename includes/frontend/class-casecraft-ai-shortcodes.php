<?php
/**
 * CaseCraft AI shortcodes.
 *
 * Gutenberg-friendly (paste into a Shortcode block) surfaces for pages
 * and posts beyond the product page:
 *
 *   [casecraft_ai_designer product_id="123"]
 *       Full designer surface (CTA + shell + config) for one product on
 *       any page. Requires an explicit, customizable product. Renders
 *       once per page — duplicates output nothing.
 *
 *   [casecraft_ai_saved_designs]
 *       The logged-in account's saved-design gallery with re-edit links.
 *       Guests see a translated prompt instead.
 *
 * Asset note: shortcodes run during content rendering, i.e. AFTER
 * wp_enqueue_scripts. The designer stack therefore loads in the footer
 * (its natural position — the shell lives there too), which requires
 * themes to call wp_footer normally. This is standard for shortcode-
 * driven widgets across the ecosystem.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only valid when loaded through the main plugin bootstrap.
defined( 'CASECRAFT_AI_VERSION' ) || exit;

/**
 * Class CaseCraft_AI_Shortcodes
 *
 * @since 1.0.0
 */
final class CaseCraft_AI_Shortcodes {

	/**
	 * Designer bootstrap (config builder).
	 *
	 * @since 1.0.0
	 */
	private CaseCraft_AI_Designer $designer;

	/**
	 * Design repository (saved gallery).
	 *
	 * @since 1.0.0
	 */
	private CaseCraft_AI_Design_Repository $repository;

	/**
	 * Whether the designer surface was already emitted this request.
	 *
	 * @since 1.0.0
	 */
	private bool $designer_emitted = false;

	/**
	 * Whether the config was already localized this request.
	 *
	 * @since 1.0.0
	 */
	private bool $config_localized = false;

	/**
	 * Constructor: registers the shortcodes.
	 *
	 * @since 1.0.0
	 *
	 * @param CaseCraft_AI_Designer|null          $designer   Injectable for tests.
	 * @param CaseCraft_AI_Design_Repository|null $repository Injectable for tests.
	 */
	public function __construct(
		?CaseCraft_AI_Designer $designer = null,
		?CaseCraft_AI_Design_Repository $repository = null
	) {
		$this->designer   = $designer ?? new CaseCraft_AI_Designer();
		$this->repository = $repository ?? new CaseCraft_AI_Design_Repository();

		add_shortcode( 'casecraft_ai_designer', array( $this, 'render_designer_shortcode' ) );
		add_shortcode( 'casecraft_ai_saved_designs', array( $this, 'render_saved_designs_shortcode' ) );
	}

	/*
	|----------------------------------------------------------------------
	| [casecraft_ai_designer]
	|----------------------------------------------------------------------
	*/

	/**
	 * Renders the full designer surface for one product.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed>|string $atts Shortcode attributes.
	 * @return string
	 */
	public function render_designer_shortcode( $atts ): string {
		if ( $this->designer_emitted ) {
			return '';
		}

		$parsed     = shortcode_atts( array( 'product_id' => 0 ), is_array( $atts ) ? $atts : array(), 'casecraft_ai_designer' );
		$product_id = absint( $parsed['product_id'] );

		$problem = $this->validate_designer_target( $product_id );

		if ( '' !== $problem ) {
			return $this->inline_hint( $problem );
		}

		$this->designer_emitted = true;

		/**
		 * Same asset-request contract as the product page (Step 41).
		 *
		 * @since 1.0.0
		 *
		 * @param int $product_id Target product ID.
		 */
		do_action( 'casecraft_ai_designer_assets_requested', $product_id );

		if ( ! $this->config_localized ) {
			wp_localize_script(
				CaseCraft_AI_Product_Page::DESIGNER_CORE_HANDLE,
				CaseCraft_AI_Product_Page::CONFIG_OBJECT,
				$this->designer->get_config( $product_id )
			);

			$this->config_localized = true;
		}

		$label = (string) apply_filters(
			'casecraft_ai_customize_button_label',
			__( 'Customize Your Case', 'casecraft-ai' ),
			$product_id
		);

		$html  = '<div class="casecraft-ai-shortcode-designer">';
		$html .= CaseCraft_AI_Helper::get_template_html(
			'product/product-customizer-button.php',
			array(
				'product_id' => $product_id,
				'label'      => $label,
			)
		);
		$html .= CaseCraft_AI_Helper::get_template_html(
			'designer/designer-app.php',
			array(
				'product_id' => $product_id,
			)
		);
		$html .= '</div>';

		return $html;
	}

	/**
	 * Validates the shortcode's target product.
	 *
	 * @since 1.0.0
	 *
	 * @param int $product_id Candidate product ID.
	 * @return string Translated problem message ('' when valid).
	 */
	private function validate_designer_target( int $product_id ): string {
		if ( 0 >= $product_id ) {
			return __( 'Add a product_id attribute to the CaseCraft AI designer shortcode.', 'casecraft-ai' );
		}

		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : false;

		if ( ! $product instanceof \WC_Product ) {
			return __( 'The product referenced by this designer shortcode does not exist.', 'casecraft-ai' );
		}

		if ( ! CaseCraft_AI_Helper::is_product_customizable( $product_id ) ) {
			return __( 'The referenced product does not have the CaseCraft AI customizer enabled.', 'casecraft-ai' );
		}

		if ( ! CaseCraft_AI_Frontend::visitor_may_design() ) {
			return __( 'The designer is currently unavailable. Please sign in and try again.', 'casecraft-ai' );
		}

		return '';
	}

	/*
	|----------------------------------------------------------------------
	| [casecraft_ai_saved_designs]
	|----------------------------------------------------------------------
	*/

	/**
	 * Renders the account's saved-design gallery.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function render_saved_designs_shortcode(): string {
		if ( ! is_user_logged_in() ) {
			return $this->render_message(
				__( 'Sign in to view your saved designs.', 'casecraft-ai' )
			);
		}

		$designs = $this->repository->get_for_user( get_current_user_id(), 'saved' );

		if ( array() === $designs ) {
			return $this->render_message(
				__( 'You have no saved designs yet. Customize a product and choose "Save Design" to keep it here.', 'casecraft-ai' )
			);
		}

		$models = new CaseCraft_AI_Model_Repository();

		ob_start();

		echo '<div class="casecraft-ai-saved-designs">';

		foreach ( $designs as $design ) {
			$model      = (int) $design['model_id'] > 0 ? $models->get( (int) $design['model_id'] ) : null;
			$preview    = '' !== $design['preview_path'] ? CaseCraft_AI_Storage::url_for_relative( $design['preview_path'] ) : '';
			$edit_url   = $this->re_edit_url( $design );
			$updated_on = (string) date_i18n(
				get_option( 'date_format', 'Y-m-d' ),
				(int) get_date_from_gmt( (string) $design['updated_at'], 'U' )
			);

			echo '<div class="casecraft-ai-saved-design">';

			if ( '' !== $preview ) {
				printf(
					'<a class="casecraft-ai-saved-design__thumb" href="%1$s" target="_blank" rel="noopener"><img src="%1$s" alt="%2$s" loading="lazy" /></a>',
					esc_url( $preview ),
					esc_attr__( 'Saved design preview', 'casecraft-ai' )
				);
			}

			echo '<div class="casecraft-ai-saved-design__meta">';

			printf(
				'<strong>%s</strong><br />',
				esc_html( $model ? trim( $model['brand_name'] . ' ' . $model['name'] ) : __( 'Design', 'casecraft-ai' ) )
			);

			printf(
				'<span class="casecraft-ai-saved-design__date">%s</span><br />',
				esc_html( $updated_on )
			);

			if ( '' !== $edit_url ) {
				printf(
					'<a class="casecraft-ai-saved-design__edit" href="%s">%s</a>',
					esc_url( $edit_url ),
					esc_html__( 'Edit & Order', 'casecraft-ai' )
				);
			}

			echo '</div>';
			echo '</div>';
		}

		echo '</div>';

		return (string) ob_get_clean();
	}

	/**
	 * Builds the re-edit URL for a saved design.
	 *
	 * Points at the design's product page with the design hint attached
	 * (the designer script reopens the saved canvas). Designs whose
	 * product vanished get no link rather than a broken one.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $design Design row.
	 */
	private function re_edit_url( array $design ): string {
		$product_id = (int) $design['product_id'];

		if ( 0 >= $product_id ) {
			return '';
		}

		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : false;

		if ( ! $product instanceof \WC_Product ) {
			return '';
		}

		$permalink = (string) $product->get_permalink();

		if ( '' === $permalink ) {
			return '';
		}

		return add_query_arg(
			array(
				'casecraft_design' => rawurlencode( (string) $design['design_key'] ),
			),
			$permalink
		);
	}

	/*
	|----------------------------------------------------------------------
	| Output helpers
	|----------------------------------------------------------------------
	*/

	/**
	 * Inline hint for configuration problems.
	 *
	 * Always visible to users who can fix them; other visitors get an
	 * unobtrusive placeholder instead of leaking setup details.
	 *
	 * @since 1.0.0
	 *
	 * @param string $message Translated message.
	 */
	private function inline_hint( string $message ): string {
		if ( ! CaseCraft_AI_Security::user_can_manage() ) {
			return '';
		}

		return sprintf(
			'<div class="casecraft-ai-shortcode-hint" style="border:1px dashed #dcdcde;padding:12px;border-radius:4px;color:#50575e;">%s</div>',
			esc_html( $message )
		);
	}

	/**
	 * Neutral message block for visitors.
	 *
	 * @since 1.0.0
	 *
	 * @param string $message Translated message.
	 */
	private function render_message( string $message ): string {
		return sprintf(
			'<div class="casecraft-ai-shortcode-message">%s</div>',
			esc_html( $message )
		);
	}
}
