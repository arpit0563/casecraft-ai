<?php
/**
 * CaseCraft AI designer bootstrap (server side).
 *
 * Prepares everything the client designer needs in ONE localized
 * payload, so the app starts with zero extra round-trips:
 *
 *  - Fabric.js resolution: pinned-version CDN default, overridable via
 *    the `casecraft_ai_fabric_url` filter or a local copy in
 *    assets/js/vendor/fabric.min.js (auto-detected).
 *  - Public settings, fonts catalog + stylesheet URL.
 *  - REST endpoint + nonce, AJAX fallback + nonce, storage URLs.
 *  - Product context: base price, currency, and the INLINE model catalog
 *    (only enabled models with mockups, resolved mockup URLs, printable
 *    areas, physical print sizes, and per-model total prices).
 *  - Schema limits mirrored from CaseCraft_AI_Design_Schema so the client
 *    can pre-validate before upload.
 *  - i18n strings for the designer UI.
 *
 * Guest identity model: the CLIENT generates its own anonymous token
 * (crypto.getRandomValues) and persists it locally; the server only ever
 * stores the SHA-256 hash. Raw tokens therefore never exist server-side,
 * and ownership proofs use constant-time comparison (Design repository).
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only valid when loaded through the main plugin bootstrap.
defined( 'CASECRAFT_AI_VERSION' ) || exit;

/**
 * Class CaseCraft_AI_Designer
 *
 * @since 1.0.0
 */
final class CaseCraft_AI_Designer {

	/**
	 * Pinned Fabric.js version (5.x line — the stable API this designer
	 * is built against; v6 introduced breaking changes).
	 *
	 * @since 1.0.0
	 */
	public const FABRIC_VERSION = '5.3.0';

	/**
	 * Fabric.js CDN base (cdnjs).
	 *
	 * @since 1.0.0
	 */
	private const FABRIC_CDN = 'https://cdnjs.cloudflare.com/ajax/libs/fabric.js/';

	/**
	 * Nonce action for the AJAX fallback endpoints.
	 *
	 * @since 1.0.0
	 */
	public const FRONTEND_NONCE_ACTION = 'casecraft_ai_frontend';

	/**
	 * Fonts provider.
	 *
	 * @since 1.0.0
	 */
	private CaseCraft_AI_Fonts $fonts;

	/**
	 * Model repository.
	 *
	 * @since 1.0.0
	 */
	private CaseCraft_AI_Model_Repository $models;

	/**
	 * Mockup repository.
	 *
	 * @since 1.0.0
	 */
	private CaseCraft_AI_Mockup_Repository $mockups;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param CaseCraft_AI_Fonts|null            $fonts    Injectable for tests.
	 * @param CaseCraft_AI_Model_Repository|null $models   Injectable for tests.
	 * @param CaseCraft_AI_Mockup_Repository|null $mockups Injectable for tests.
	 */
	public function __construct(
		?CaseCraft_AI_Fonts $fonts = null,
		?CaseCraft_AI_Model_Repository $models = null,
		?CaseCraft_AI_Mockup_Repository $mockups = null
	) {
		$this->fonts   = $fonts ?? new CaseCraft_AI_Fonts();
		$this->models  = $models ?? new CaseCraft_AI_Model_Repository();
		$this->mockups = $mockups ?? new CaseCraft_AI_Mockup_Repository();
	}

	/*
	|----------------------------------------------------------------------
	| Fabric.js resolution
	|----------------------------------------------------------------------
	*/

	/**
	 * Resolves the Fabric.js script URL.
	 *
	 * Priority: local vendor copy (when present) → pinned cdnjs build.
	 * Both paths pass through the filter so hosts with strict CSPs can
	 * self-host anywhere.
	 *
	 * @since 1.0.0
	 */
	public function fabric_url(): string {
		$local_path = CASECRAFT_AI_PLUGIN_DIR . 'assets/js/vendor/fabric.min.js';

		if ( file_exists( $local_path ) ) {
			$url = CASECRAFT_AI_ASSETS_URL . 'js/vendor/fabric.min.js';
		} else {
			$url = self::FABRIC_CDN . self::FABRIC_VERSION . '/fabric.min.js';
		}

		/**
		 * Filters the Fabric.js script URL.
		 *
		 * @since 1.0.0
		 *
		 * @param string $url Resolved URL.
		 */
		return (string) apply_filters( 'casecraft_ai_fabric_url', $url );
	}

	/*
	|----------------------------------------------------------------------
	| Localization payload
	|----------------------------------------------------------------------
	*/

	/**
	 * Builds the complete designer config for one product page.
	 *
	 * @since 1.0.0
	 *
	 * @param int $product_id Current product ID.
	 * @return array<string, mixed>
	 */
	public function get_config( int $product_id ): array {
		$settings        = CaseCraft_AI_Settings::get_public_settings();
		$allow_guests    = (bool) $settings['allowGuestDesigns'];
		$logged_in       = is_user_logged_in();
		$designer_active = $logged_in || $allow_guests;

		$product = $product_id > 0 && function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : false;

		return array(
			'version'       => CASECRAFT_AI_VERSION,
			'schemaVersion' => CaseCraft_AI_Design_Schema::VERSION,
			'enabled'       => $designer_active && CaseCraft_AI_Helper::is_product_customizable( $product_id ),

			// Transport.
			'restUrl'       => esc_url_raw( rest_url( 'casecraft/v1' ) ),
			'restNonce'     => wp_create_nonce( 'wp_rest' ),
			'ajaxUrl'       => admin_url( 'admin-ajax.php' ),
			'ajaxNonce'     => CaseCraft_AI_Security::create_nonce( self::FRONTEND_NONCE_ACTION ),

			// Storage resolution for relative asset paths.
			'storageUrl'      => CaseCraft_AI_Storage::root_url(),
			'originalsPrefix' => CaseCraft_AI_Storage::DIR_ORIGINALS . '/',

			// Canvas engine.
			'fabricVersion' => self::FABRIC_VERSION,
			'fabricUrl'     => $this->fabric_url(),

			// Settings + fonts.
			'settings' => $settings,
			'fonts'    => $this->fonts->get_localized_data(),

			// Product context.
			'product' => array(
				'id'             => $product_id,
				'basePrice'      => ( $product instanceof \WC_Product ) ? (float) $product->get_price() : 0.0,
				'currencySymbol' => function_exists( 'get_woocommerce_currency_symbol' ) ? get_woocommerce_currency_symbol() : '',
				'priceFormat'    => function_exists( 'get_woocommerce_price_format' ) ? get_woocommerce_price_format() : '%1$s%2$s',
				'currencyDecimals' => function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() : 2,
				'thousandSeparator' => function_exists( 'wc_get_price_thousand_separator' ) ? wc_get_price_thousand_separator() : ',',
				'decimalSeparator'  => function_exists( 'wc_get_price_decimal_separator' ) ? wc_get_price_decimal_separator() : '.',
				'wcAddToCartNonce'  => wp_create_nonce( 'woocommerce-add-to-cart' ),
			),

			// Identity.
			'user' => array(
				'loggedIn' => $logged_in,
				'isGuest'  => ! $logged_in,
			),

			// Inline model catalog (skips the first REST round-trip).
			'catalog' => $this->catalog_for_product( $product_id ),

			// Client-side pre-validation limits (mirror of the schema).
			'limits' => array(
				'maxObjects'    => CaseCraft_AI_Design_Schema::MAX_OBJECTS,
				'maxTextLength' => CaseCraft_AI_Design_Schema::MAX_TEXT_LENGTH,
				'maxJsonBytes'  => CaseCraft_AI_Design_Schema::MAX_JSON_BYTES,
				'maxDepth'      => CaseCraft_AI_Design_Schema::MAX_DEPTH,
			),

			'i18n' => $this->get_i18n_strings(),
		);
	}

	/**
	 * Inline catalog: enabled, mockup-assigned models for the product,
	 * fully resolved for rendering (mockup URLs, print areas, prices).
	 *
	 * @since 1.0.0
	 *
	 * @param int $product_id Product ID.
	 * @return array<int, array<string, mixed>>
	 */
	public function catalog_for_product( int $product_id ): array {
		$rows    = $this->models->get_enabled_for_product( $product_id );
		$catalog = array();

		foreach ( $rows as $model ) {
			$mockup = (int) $model['mockup_id'] > 0 ? $this->mockups->get( (int) $model['mockup_id'] ) : null;

			if ( null === $mockup || 0 >= (int) $mockup['image_attachment_id'] ) {
				continue; // Unrenderable mockups never reach customers.
			}

			$image_url = wp_get_attachment_image_url( (int) $mockup['image_attachment_id'], 'large' );
			$mask_url  = (int) $mockup['mask_attachment_id'] > 0
				? wp_get_attachment_image_url( (int) $mockup['mask_attachment_id'], 'large' )
				: '';

			$surcharge = (float) $model['extra_price'];

			$catalog[] = array(
				'id'         => (int) $model['id'],
				'name'       => (string) $model['name'],
				'brandId'    => (int) $model['brand_id'],
				'brandName'  => (string) $model['brand_name'],
				'surcharge'  => $surcharge,
				'printWidthMm'  => (float) $model['print_width_mm'],
				'printHeightMm' => (float) $model['print_height_mm'],
				'mockup'     => array(
					'id'          => (int) $mockup['id'],
					'name'        => (string) $mockup['name'],
					'imageUrl'    => $image_url ? esc_url_raw( $image_url ) : '',
					'maskUrl'     => $mask_url ? esc_url_raw( $mask_url ) : '',
					'printX'      => (int) $mockup['print_x'],
					'printY'      => (int) $mockup['print_y'],
					'printWidth'  => (int) $mockup['print_width'],
					'printHeight' => (int) $mockup['print_height'],
					'dpi'         => (int) $mockup['dpi'],
				),
			);
		}

		return $catalog;
	}

	/*
	|----------------------------------------------------------------------
	| i18n
	|----------------------------------------------------------------------
	*/

	/**
	 * UI strings consumed by the designer JavaScript.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, string>
	 */
	private function get_i18n_strings(): array {
		return array(
			'designerTitle'     => __( 'Design Your Case', 'casecraft-ai' ),
			'selectBrand'       => __( 'Select Brand', 'casecraft-ai' ),
			'selectModel'       => __( 'Select Model', 'casecraft-ai' ),
			'uploadImage'       => __( 'Upload Image', 'casecraft-ai' ),
			'addText'           => __( 'Add Text', 'casecraft-ai' ),
			'layers'            => __( 'Layers', 'casecraft-ai' ),
			'bringForward'      => __( 'Bring Forward', 'casecraft-ai' ),
			'sendBackward'      => __( 'Send Backward', 'casecraft-ai' ),
			'duplicate'         => __( 'Duplicate', 'casecraft-ai' ),
			'delete'            => __( 'Delete', 'casecraft-ai' ),
			'undo'              => __( 'Undo', 'casecraft-ai' ),
			'redo'              => __( 'Redo', 'casecraft-ai' ),
			'flipHorizontal'    => __( 'Flip Horizontal', 'casecraft-ai' ),
			'flipVertical'      => __( 'Flip Vertical', 'casecraft-ai' ),
			'crop'              => __( 'Crop', 'casecraft-ai' ),
			'applyCrop'         => __( 'Apply Crop', 'casecraft-ai' ),
			'cancelCrop'        => __( 'Cancel Crop', 'casecraft-ai' ),
			'snapToCenter'      => __( 'Snap to Center', 'casecraft-ai' ),
			'fontSize'          => __( 'Font Size', 'casecraft-ai' ),
			'fontColor'         => __( 'Font Color', 'casecraft-ai' ),
			'alignment'         => __( 'Alignment', 'casecraft-ai' ),
			'curvedText'        => __( 'Curved Text', 'casecraft-ai' ),
			'curveRadius'       => __( 'Curve Radius', 'casecraft-ai' ),
			'saveDesign'        => __( 'Save Design', 'casecraft-ai' ),
			'saving'            => __( 'Saving…', 'casecraft-ai' ),
			'addToCart'         => __( 'Add to Cart', 'casecraft-ai' ),
			'uploading'         => __( 'Uploading…', 'casecraft-ai' ),
			'uploadFailed'      => __( 'Upload failed. Please try a different image.', 'casecraft-ai' ),
			'uploadType'        => __( 'Only JPG, PNG and WebP images are allowed.', 'casecraft-ai' ),
			'uploadTooLarge'    => __( 'That image is too large.', 'casecraft-ai' ),
			'saveFailed'        => __( 'The design could not be saved. Please try again.', 'casecraft-ai' ),
			'cartFailed'        => __( 'Could not add the design to your cart. Please try again.', 'casecraft-ai' ),
			'printAreaNote'     => __( 'Artwork outside the print area may be trimmed.', 'casecraft-ai' ),
			'guestNote'         => __( 'Designing as guest — your design lives in this browser until ordered.', 'casecraft-ai' ),
			'close'             => __( 'Close', 'casecraft-ai' ),
			'zoomIn'            => __( 'Zoom In', 'casecraft-ai' ),
			'zoomOut'           => __( 'Zoom Out', 'casecraft-ai' ),
			'resetView'         => __( 'Reset View', 'casecraft-ai' ),
		);
	}
}
