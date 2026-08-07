<?php
/**
 * CaseCraft AI REST catalog controller.
 *
 * Public, read-only endpoints feeding any surface that needs the device
 * catalog outside a product page (shortcodes, blocks, headless carts):
 *
 *   GET /casecraft/v1/catalog/brands            enabled brands
 *   GET /casecraft/v1/catalog/models?brand={id} enabled models
 *   GET /casecraft/v1/catalog/product/{id}      designer-ready catalog
 *                                               for one product (mockups,
 *                                               print areas, prices)
 *
 * Only ENABLED rows with usable mockups ever surface — the same rules
 * the storefront enforces. All reads hit the repositories' transient
 * cache, so these endpoints stay cheap under load.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only valid when loaded through the main plugin bootstrap.
defined( 'CASECRAFT_AI_VERSION' ) || exit;

/**
 * Class CaseCraft_AI_Rest_Catalog
 *
 * @since 1.0.0
 */
final class CaseCraft_AI_Rest_Catalog {

	/**
	 * Brand repository.
	 *
	 * @since 1.0.0
	 */
	private CaseCraft_AI_Brand_Repository $brands;

	/**
	 * Model repository.
	 *
	 * @since 1.0.0
	 */
	private CaseCraft_AI_Model_Repository $models;

	/**
	 * Designer bootstrap (product catalog serializer).
	 *
	 * @since 1.0.0
	 */
	private CaseCraft_AI_Designer $designer;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param CaseCraft_AI_Brand_Repository|null $brands   Injectable for tests.
	 * @param CaseCraft_AI_Model_Repository|null $models   Injectable for tests.
	 * @param CaseCraft_AI_Designer|null         $designer Injectable for tests.
	 */
	public function __construct(
		?CaseCraft_AI_Brand_Repository $brands = null,
		?CaseCraft_AI_Model_Repository $models = null,
		?CaseCraft_AI_Designer $designer = null
	) {
		$this->brands   = $brands ?? new CaseCraft_AI_Brand_Repository();
		$this->models   = $models ?? new CaseCraft_AI_Model_Repository();
		$this->designer = $designer ?? new CaseCraft_AI_Designer();
	}

	/**
	 * Registers the catalog routes.
	 *
	 * @since 1.0.0
	 */
	public function register_routes(): void {
		register_rest_route(
			CaseCraft_AI_Rest::REST_NAMESPACE,
			'/catalog/brands',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_brands' ),
				'permission_callback' => '__return_true', // Public read-only; only enabled rows are exposed.
			)
		);

		register_rest_route(
			CaseCraft_AI_Rest::REST_NAMESPACE,
			'/catalog/models',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_models' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'brand' => array(
						'type'              => 'integer',
						'required'          => false,
						'default'           => 0,
						'sanitize_callback' => 'absint',
						'minimum'           => 0,
					),
				),
			)
		);

		register_rest_route(
			CaseCraft_AI_Rest::REST_NAMESPACE,
			'/catalog/product/(?P<product_id>\d+)',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_product_catalog' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'product_id' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
						'minimum'           => 1,
					),
				),
			)
		);
	}

	/*
	|----------------------------------------------------------------------
	| Endpoints
	|----------------------------------------------------------------------
	*/

	/**
	 * GET /catalog/brands — enabled brands in storefront order.
	 *
	 * @since 1.0.0
	 *
	 * @return \WP_REST_Response
	 */
	public function get_brands(): \WP_REST_Response {
		$brands = array();

		foreach ( $this->brands->get_all() as $brand ) {
			if ( 1 !== (int) $brand['is_enabled'] ) {
				continue;
			}

			$brands[] = $this->serialize_brand( $brand );
		}

		return CaseCraft_AI_Rest::success_response( array( 'brands' => $brands ) );
	}

	/**
	 * GET /catalog/models — enabled models, optionally per brand.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function get_models( \WP_REST_Request $request ): \WP_REST_Response {
		$brand_id = absint( $request->get_param( 'brand' ) );

		$args = array(
			'enabled_only' => true,
			'with_mockup'  => true,
		);

		if ( $brand_id > 0 ) {
			$args['brand_id'] = $brand_id;
		}

		$models = array();

		foreach ( $this->models->get_all( $args ) as $model ) {
			$models[] = $this->serialize_model( $model );
		}

		return CaseCraft_AI_Rest::success_response( array( 'models' => $models ) );
	}

	/**
	 * GET /catalog/product/{id} — designer-ready catalog for a product.
	 *
	 * Identical shape to the inline catalog shipped with the designer
	 * config, so clients can re-sync without a page reload.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function get_product_catalog( \WP_REST_Request $request ): \WP_REST_Response {
		$product_id = absint( $request->get_param( 'product_id' ) );

		$product = $product_id > 0 && function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : false;

		if ( ! $product instanceof \WC_Product ) {
			return CaseCraft_AI_Rest::error_response(
				new \WP_Error( 'product_not_found', __( 'Product not found.', 'casecraft-ai' ) )
			);
		}

		return CaseCraft_AI_Rest::success_response(
			array(
				'productId'    => $product_id,
				'customizable' => CaseCraft_AI_Helper::is_product_customizable( $product_id ),
				'catalog'      => $this->designer->catalog_for_product( $product_id ),
			)
		);
	}

	/*
	|----------------------------------------------------------------------
	| Serializers
	|----------------------------------------------------------------------
	*/

	/**
	 * Public shape of a brand.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $brand Brand row.
	 * @return array<string, mixed>
	 */
	private function serialize_brand( array $brand ): array {
		$logo_id  = (int) $brand['logo_attachment_id'];
		$logo_url = $logo_id > 0 ? wp_get_attachment_image_url( $logo_id, 'thumbnail' ) : '';

		return array(
			'id'       => (int) $brand['id'],
			'name'     => (string) $brand['name'],
			'slug'     => (string) $brand['slug'],
			'logoUrl'  => $logo_url ? esc_url_raw( $logo_url ) : '',
		);
	}

	/**
	 * Public shape of a model (summary; full mockup data lives in the
	 * product catalog endpoint).
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $model Model row.
	 * @return array<string, mixed>
	 */
	private function serialize_model( array $model ): array {
		return array(
			'id'              => (int) $model['id'],
			'name'            => (string) $model['name'],
			'slug'            => (string) $model['slug'],
			'brandId'         => (int) $model['brand_id'],
			'brandName'       => (string) $model['brand_name'],
			'surcharge'       => (float) $model['extra_price'],
			'printWidthMm'    => (float) $model['print_width_mm'],
			'printHeightMm'   => (float) $model['print_height_mm'],
		);
	}
}
