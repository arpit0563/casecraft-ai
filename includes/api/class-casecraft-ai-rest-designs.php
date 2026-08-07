<?php
/**
 * CaseCraft AI REST designs controller.
 *
 * The persistence heart of the designer:
 *
 *   POST /casecraft/v1/designs                 create (draft or saved)
 *   POST|PUT|PATCH /casecraft/v1/designs/{key} update (owner only)
 *   GET  /casecraft/v1/designs/{key}           fetch for re-edit (owner only)
 *   GET  /casecraft/v1/designs/mine            account's saved designs
 *
 * Principles:
 *  - Every payload passes CaseCraft_AI_Design_Schema; the CANONICAL
 *    re-encoded JSON is what gets stored.
 *  - The numeric ID never leaves the server; all routing uses design_key.
 *  - Ownership: account designs by user ID, guest designs by SHA-256
 *    token comparison (constant-time), enforced on every access.
 *  - Ordered designs are immutable.
 *  - Preview PNGs travel with the save request (base64), are signature-
 *    checked, size-capped and stored in previews/; stale previews are
 *    removed on replacement.
 *  - Writes are rate limited per salted IP+user bucket.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only valid when loaded through the main plugin bootstrap.
defined( 'CASECRAFT_AI_VERSION' ) || exit;

/**
 * Class CaseCraft_AI_Rest_Designs
 *
 * @since 1.0.0
 */
final class CaseCraft_AI_Rest_Designs {

	/**
	 * UUID route pattern.
	 *
	 * @since 1.0.0
	 */
	private const KEY_PATTERN = '(?P<design_key>[0-9a-fA-F-]{36})';

	/**
	 * Write rate limit: attempts per window.
	 *
	 * @since 1.0.0
	 */
	private const WRITE_LIMIT_MAX = 30;

	/**
	 * Write rate limit window (seconds).
	 *
	 * @since 1.0.0
	 */
	private const WRITE_LIMIT_WINDOW = 600;

	/**
	 * Read rate limit: generous — the key is unguessable, this only stops
	 * automated enumeration probes.
	 *
	 * @since 1.0.0
	 */
	private const READ_LIMIT_MAX = 300;

	/**
	 * Read rate limit window (seconds).
	 *
	 * @since 1.0.0
	 */
	private const READ_LIMIT_WINDOW = 300;

	/**
	 * Maximum decoded preview PNG size (3 MB).
	 *
	 * @since 1.0.0
	 */
	private const MAX_PREVIEW_BYTES = 3145728;

	/**
	 * Design repository.
	 *
	 * @since 1.0.0
	 */
	private CaseCraft_AI_Design_Repository $repository;

	/**
	 * Model repository.
	 *
	 * @since 1.0.0
	 */
	private CaseCraft_AI_Model_Repository $models;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param CaseCraft_AI_Design_Repository|null $repository Injectable for tests.
	 * @param CaseCraft_AI_Model_Repository|null  $models     Injectable for tests.
	 */
	public function __construct(
		?CaseCraft_AI_Design_Repository $repository = null,
		?CaseCraft_AI_Model_Repository $models = null
	) {
		$this->repository = $repository ?? new CaseCraft_AI_Design_Repository();
		$this->models     = $models ?? new CaseCraft_AI_Model_Repository();
	}

	/**
	 * Registers the design routes.
	 *
	 * @since 1.0.0
	 */
	public function register_routes(): void {
		register_rest_route(
			CaseCraft_AI_Rest::REST_NAMESPACE,
			'/designs',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create_design' ),
				'permission_callback' => array( $this, 'write_permission' ),
			)
		);

		register_rest_route(
			CaseCraft_AI_Rest::REST_NAMESPACE,
			'/designs/' . self::KEY_PATTERN,
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_design' ),
					'permission_callback' => array( $this, 'write_permission' ),
				),
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_design' ),
					'permission_callback' => '__return_true', // Ownership enforced in the callback.
				),
			)
		);

		register_rest_route(
			CaseCraft_AI_Rest::REST_NAMESPACE,
			'/designs/mine',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_my_designs' ),
				'permission_callback' => 'is_user_logged_in',
			)
		);
	}

	/*
	|----------------------------------------------------------------------
	| Permissions
	|----------------------------------------------------------------------
	*/

	/**
	 * Write gate: accounts always; guests when the feature is enabled.
	 *
	 * Token presence for guests is enforced inside each handler so the
	 * failure is a 403 with context rather than an opaque route denial.
	 *
	 * @since 1.0.0
	 */
	public function write_permission(): bool {
		if ( is_user_logged_in() ) {
			return true;
		}

		return '1' === (string) CaseCraft_AI_Settings::get( 'allow_guest_designs', '1' );
	}

	/*
	|----------------------------------------------------------------------
	| POST /designs — create
	|----------------------------------------------------------------------
	*/

	/**
	 * Creates a design from a schema-validated payload.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function create_design( \WP_REST_Request $request ): \WP_REST_Response {
		$guest_token = CaseCraft_AI_Rest::guest_token( $request );

		if ( ! is_user_logged_in() && '' === $guest_token ) {
			return CaseCraft_AI_Rest::forbidden_response();
		}

		if ( CaseCraft_AI_Security::is_rate_limited( 'design_write', self::WRITE_LIMIT_MAX, self::WRITE_LIMIT_WINDOW ) ) {
			return CaseCraft_AI_Rest::rate_limited_response( self::WRITE_LIMIT_WINDOW );
		}

		$json = $this->extract_design_json( $request );

		if ( '' === $json ) {
			return CaseCraft_AI_Rest::error_response(
				new \WP_Error( 'casecraft_design_json', __( 'The design payload is missing.', 'casecraft-ai' ) )
			);
		}

		$validated = CaseCraft_AI_Design_Schema::validate( $json );

		if ( is_wp_error( $validated ) ) {
			return CaseCraft_AI_Rest::error_response( $validated );
		}

		$model = $this->models->get( $validated['model_id'] );

		if ( null === $model || 1 !== (int) $model['is_enabled'] ) {
			return CaseCraft_AI_Rest::error_response(
				new \WP_Error( 'casecraft_design_model', __( 'The selected phone model is not available.', 'casecraft-ai' ) )
			);
		}

		// Optional product context: verify the model is allowed there.
		$product_id = absint( $request->get_param( 'productId' ) );

		if ( $product_id > 0 ) {
			if ( ! CaseCraft_AI_Helper::is_product_customizable( $product_id ) ) {
				return CaseCraft_AI_Rest::error_response(
					new \WP_Error( 'casecraft_design_product', __( 'This product does not accept custom designs.', 'casecraft-ai' ) )
				);
			}

			$allowed = CaseCraft_AI_Helper::get_allowed_model_ids( $product_id );

			if ( array() !== $allowed && ! in_array( $validated['model_id'], $allowed, true ) ) {
				return CaseCraft_AI_Rest::error_response(
					new \WP_Error( 'casecraft_design_product', __( 'The selected model is not offered for this product.', 'casecraft-ai' ) )
				);
			}
		}

		$status = 'draft';

		if (
			is_user_logged_in()
			&& true === (bool) $request->get_param( 'saveForLater' )
			&& '1' === (string) CaseCraft_AI_Settings::get( 'allow_save_for_later', '1' )
		) {
			$status = 'saved';
		}

		$created = $this->repository->create(
			array(
				'design_json'   => $validated['json'],
				'product_id'    => $product_id,
				'model_id'      => $validated['model_id'],
				'user_id'       => get_current_user_id(),
				'session_token' => is_user_logged_in() ? '' : CaseCraft_AI_Security::hash_token( $guest_token ),
				'status'        => $status,
			)
		);

		if ( is_wp_error( $created ) ) {
			return CaseCraft_AI_Rest::error_response( $created );
		}

		$preview_url = '';
		$preview_b64 = (string) $request->get_param( 'previewPng' );

		if ( '' !== $preview_b64 ) {
			$preview_path = $this->store_preview( $preview_b64 );

			if ( ! is_wp_error( $preview_path ) ) {
				$this->repository->update( $created['id'], array( 'preview_path' => $preview_path ) );
				$preview_url = CaseCraft_AI_Storage::url_for_relative( $preview_path );
			}
		}

		return CaseCraft_AI_Rest::success_response(
			array(
				'designKey' => $created['design_key'],
				'status'    => $status,
				'previewUrl' => $preview_url,
			),
			201
		);
	}

	/*
	|----------------------------------------------------------------------
	| EDITABLE /designs/{key} — update
	|----------------------------------------------------------------------
	*/

	/**
	 * Updates an owned design. Ordered designs are immutable.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function update_design( \WP_REST_Request $request ): \WP_REST_Response {
		$design = $this->resolve_owned_design( $request );

		if ( $design instanceof \WP_REST_Response ) {
			return $design;
		}

		if ( 'ordered' === $design['status'] ) {
			return new \WP_REST_Response(
				array(
					'success' => false,
					'code'    => 'casecraft_design_locked',
					'message' => __( 'This design is attached to an order and can no longer be edited.', 'casecraft-ai' ),
				),
				409
			);
		}

		if ( CaseCraft_AI_Security::is_rate_limited( 'design_write', self::WRITE_LIMIT_MAX, self::WRITE_LIMIT_WINDOW ) ) {
			return CaseCraft_AI_Rest::rate_limited_response( self::WRITE_LIMIT_WINDOW );
		}

		$json = $this->extract_design_json( $request );

		if ( '' === $json ) {
			return CaseCraft_AI_Rest::error_response(
				new \WP_Error( 'casecraft_design_json', __( 'The design payload is missing.', 'casecraft-ai' ) )
			);
		}

		$validated = CaseCraft_AI_Design_Schema::validate( $json );

		if ( is_wp_error( $validated ) ) {
			return CaseCraft_AI_Rest::error_response( $validated );
		}

		$model = $this->models->get( $validated['model_id'] );

		if ( null === $model || 1 !== (int) $model['is_enabled'] ) {
			return CaseCraft_AI_Rest::error_response(
				new \WP_Error( 'casecraft_design_model', __( 'The selected phone model is not available.', 'casecraft-ai' ) )
			);
		}

		$fields = array(
			'design_json' => $validated['json'],
			'model_id'    => $validated['model_id'],
		);

		$preview_url = '';
		$preview_b64 = (string) $request->get_param( 'previewPng' );

		if ( '' !== $preview_b64 ) {
			$preview_path = $this->store_preview( $preview_b64 );

			if ( ! is_wp_error( $preview_path ) ) {
				// Replace stale preview so storage never accumulates orphans.
				if ( '' !== $design['preview_path'] ) {
					CaseCraft_AI_Storage::delete_file( $design['preview_path'] );
				}

				$fields['preview_path'] = $preview_path;
				$preview_url            = CaseCraft_AI_Storage::url_for_relative( $preview_path );
			}
		} else {
			$preview_url = '' !== $design['preview_path']
				? CaseCraft_AI_Storage::url_for_relative( $design['preview_path'] )
				: '';
		}

		$updated = $this->repository->update( (int) $design['id'], $fields );

		if ( is_wp_error( $updated ) ) {
			return CaseCraft_AI_Rest::error_response( $updated );
		}

		return CaseCraft_AI_Rest::success_response(
			array(
				'designKey'  => (string) $design['design_key'],
				'status'     => (string) $design['status'],
				'previewUrl' => $preview_url,
			)
		);
	}

	/*
	|----------------------------------------------------------------------
	| GET /designs/{key} — fetch for re-edit
	|----------------------------------------------------------------------
	*/

	/**
	 * Returns an owned design's envelope and context.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function get_design( \WP_REST_Request $request ): \WP_REST_Response {
		if ( CaseCraft_AI_Security::is_rate_limited( 'design_read', self::READ_LIMIT_MAX, self::READ_LIMIT_WINDOW ) ) {
			return CaseCraft_AI_Rest::rate_limited_response( self::READ_LIMIT_WINDOW );
		}

		$design = $this->resolve_owned_design( $request );

		if ( $design instanceof \WP_REST_Response ) {
			return $design;
		}

		$envelope = json_decode( (string) $design['design_json'], true );

		if ( ! is_array( $envelope ) ) {
			return CaseCraft_AI_Rest::error_response(
				new \WP_Error( 'casecraft_design_json', __( 'The stored design is corrupted.', 'casecraft-ai' ) )
			);
		}

		$model = (int) $design['model_id'] > 0 ? $this->models->get( (int) $design['model_id'] ) : null;

		return CaseCraft_AI_Rest::success_response(
			array(
				'designKey'  => (string) $design['design_key'],
				'status'     => (string) $design['status'],
				'design'     => $envelope,
				'previewUrl' => '' !== $design['preview_path']
					? CaseCraft_AI_Storage::url_for_relative( $design['preview_path'] )
					: '',
				'model'      => $model
					? array(
						'id'        => (int) $model['id'],
						'name'      => (string) $model['name'],
						'brandName' => (string) $model['brand_name'],
					)
					: null,
				'updatedAt'  => (string) $design['updated_at'],
			)
		);
	}

	/*
	|----------------------------------------------------------------------
	| GET /designs/mine — account list
	|----------------------------------------------------------------------
	*/

	/**
	 * Lists the logged-in account's saved designs.
	 *
	 * @since 1.0.0
	 *
	 * @return \WP_REST_Response
	 */
	public function list_my_designs(): \WP_REST_Response {
		$rows = $this->repository->get_for_user( get_current_user_id(), 'saved' );
		$list = array();

		foreach ( $rows as $row ) {
			$model = (int) $row['model_id'] > 0 ? $this->models->get( (int) $row['model_id'] ) : null;

			$list[] = array(
				'designKey'  => (string) $row['design_key'],
				'previewUrl' => '' !== $row['preview_path']
					? CaseCraft_AI_Storage::url_for_relative( $row['preview_path'] )
					: '',
				'modelName'  => $model ? (string) $model['name'] : '',
				'brandName'  => $model ? (string) $model['brand_name'] : '',
				'updatedAt'  => (string) $row['updated_at'],
			);
		}

		return CaseCraft_AI_Rest::success_response( array( 'designs' => $list ) );
	}

	/*
	|----------------------------------------------------------------------
	| Internals
	|----------------------------------------------------------------------
	*/

	/**
	 * Resolves the route's design key to an OWNED design row.
	 *
	 * Returns a ready-made error response for: rate-limited-free lookups
	 * that miss (404) or fail ownership (403 — deliberately
	 * indistinguishable from missing to avoid leaking key existence).
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, mixed>|\WP_REST_Response Design row or error response.
	 */
	private function resolve_owned_design( \WP_REST_Request $request ) {
		$key    = strtolower( (string) $request->get_param( 'design_key' ) );
		$design = $this->repository->get_by_key( $key );

		if ( null === $design ) {
			return CaseCraft_AI_Rest::error_response(
				new \WP_Error( 'casecraft_design_not_found', __( 'Design not found.', 'casecraft-ai' ) )
			);
		}

		$guest_token = CaseCraft_AI_Rest::guest_token( $request );

		if ( ! $this->repository->user_can_access( $design, get_current_user_id(), $guest_token ) ) {
			// Same shape as not-found: ownership probes must not reveal
			// whether a key exists.
			return CaseCraft_AI_Rest::error_response(
				new \WP_Error( 'casecraft_design_not_found', __( 'Design not found.', 'casecraft-ai' ) )
			);
		}

		return $design;
	}

	/**
	 * Extracts the design JSON from a request body.
	 *
	 * Accepts the `design` param as a JSON string or an object (which is
	 * re-encoded so the schema always parses a string).
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	private function extract_design_json( \WP_REST_Request $request ): string {
		$design = $request->get_param( 'design' );

		if ( is_string( $design ) ) {
			return $design;
		}

		if ( is_array( $design ) ) {
			return (string) wp_json_encode( $design, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		}

		return '';
	}

	/**
	 * Validates and stores a base64 preview PNG.
	 *
	 * @since 1.0.0
	 *
	 * @param string $base64 Data URL or raw base64.
	 * @return string|\WP_Error Relative storage path on success.
	 */
	private function store_preview( string $base64 ) {
		$data = trim( $base64 );

		if ( 0 === strpos( $data, 'data:' ) ) {
			$comma = strpos( $data, ',' );

			if ( false === $comma ) {
				return new \WP_Error( 'casecraft_preview_invalid', __( 'The preview image is malformed.', 'casecraft-ai' ) );
			}

			$data = substr( $data, $comma + 1 );
		}

		$binary = base64_decode( $data, true );

		if ( false === $binary || '' === $binary ) {
			return new \WP_Error( 'casecraft_preview_invalid', __( 'The preview image is malformed.', 'casecraft-ai' ) );
		}

		if ( strlen( $binary ) > self::MAX_PREVIEW_BYTES ) {
			return new \WP_Error( 'casecraft_preview_too_large', __( 'The preview image is too large.', 'casecraft-ai' ) );
		}

		// PNG signature check.
		if ( substr( $binary, 0, 8 ) !== "\x89PNG\x0D\x0A\x1A\x0A" ) {
			return new \WP_Error( 'casecraft_preview_invalid', __( 'The preview must be a PNG image.', 'casecraft-ai' ) );
		}

		$relative = CaseCraft_AI_Storage::path_for_new_file( CaseCraft_AI_Storage::DIR_PREVIEWS, 'png' );

		if ( '' === $relative ) {
			return new \WP_Error( 'casecraft_storage_unavailable', __( 'Upload storage is not configured.', 'casecraft-ai' ) );
		}

		$written = CaseCraft_AI_Storage::write_file( $relative, $binary );

		if ( is_wp_error( $written ) ) {
			return $written;
		}

		return $relative;
	}
}
