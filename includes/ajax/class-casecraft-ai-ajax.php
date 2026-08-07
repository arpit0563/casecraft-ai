<?php
/**
 * CaseCraft AI admin-ajax fallback endpoints.
 *
 * Some hosts place aggressive WAF rules in front of /wp-json/ while
 * admin-ajax.php always works. The two checkout-path actions therefore
 * ship with admin-ajax mirrors of their REST equivalents:
 *
 *   casecraft_ai_save_design   mirror of POST /designs (+ update by key)
 *   casecraft_ai_add_to_cart   validated WooCommerce cart insertion
 *
 * Shared guarantees with the REST layer:
 *  - frontend nonce (`casecraft_ai_frontend`) on every call;
 *  - guest tokens in the strict 64-hex format;
 *  - identical rate-limit buckets (design_write / cart_add);
 *  - identical schema validation and ownership semantics;
 *  - JSON responses shaped like the REST envelopes so the client SDK can
 *    treat both transports identically.
 *
 * Transport hardening: the design payload travels BASE64-ENCODED in
 * `designData` — raw JSON bodies are routinely mangled or rejected by
 * mod_security rulesets, base64 sails through. A raw `design` field is
 * accepted as a secondary option.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only valid when loaded through the main plugin bootstrap.
defined( 'CASECRAFT_AI_VERSION' ) || exit;

/**
 * Class CaseCraft_AI_Ajax
 *
 * @since 1.0.0
 */
final class CaseCraft_AI_Ajax {

	/**
	 * Maximum decoded preview PNG size (3 MB) — mirrors the REST designs
	 * controller by deliberate duplication; keep both in sync.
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
	 * Constructor: hooks all AJAX endpoints (logged-in + guest variants).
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

		add_action( 'wp_ajax_casecraft_ai_save_design', array( $this, 'handle_save_design' ) );
		add_action( 'wp_ajax_nopriv_casecraft_ai_save_design', array( $this, 'handle_save_design' ) );

		add_action( 'wp_ajax_casecraft_ai_add_to_cart', array( $this, 'handle_add_to_cart' ) );
		add_action( 'wp_ajax_nopriv_casecraft_ai_add_to_cart', array( $this, 'handle_add_to_cart' ) );
	}

	/*
	|----------------------------------------------------------------------
	| Save design
	|----------------------------------------------------------------------
	*/

	/**
	 * Creates or updates a design.
	 *
	 * Presence of `designKey` switches to update mode; ownership and
	 * ordered-lock rules match the REST controller exactly.
	 *
	 * @since 1.0.0
	 */
	public function handle_save_design(): void {
		$this->verify_nonce();

		$guest_token = $this->extract_guest_token();

		if ( ! is_user_logged_in() ) {
			if ( '1' !== (string) CaseCraft_AI_Settings::get( 'allow_guest_designs', '1' ) || '' === $guest_token ) {
				wp_send_json_error( $this->error_payload( 'permission', __( 'You do not have permission to save designs.', 'casecraft-ai' ) ), 403 );
			}
		}

		if ( CaseCraft_AI_Security::is_rate_limited( 'design_write', 30, 600 ) ) {
			wp_send_json_error( $this->error_payload( 'casecraft_rate_limited', __( 'Too many requests. Please slow down and try again shortly.', 'casecraft-ai' ) ), 429 );
		}

		$json = $this->extract_design_json();

		if ( '' === $json ) {
			wp_send_json_error( $this->error_payload( 'casecraft_design_json', __( 'The design payload is missing.', 'casecraft-ai' ) ), 400 );
		}

		$validated = CaseCraft_AI_Design_Schema::validate( $json );

		if ( is_wp_error( $validated ) ) {
			wp_send_json_error( $this->error_payload( $validated->get_error_code(), $validated->get_error_message() ), 400 );
		}

		$model = $this->models->get( $validated['model_id'] );

		if ( null === $model || 1 !== (int) $model['is_enabled'] ) {
			wp_send_json_error( $this->error_payload( 'casecraft_design_model', __( 'The selected phone model is not available.', 'casecraft-ai' ) ), 400 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_nonce().
		$design_key = isset( $_POST['designKey'] ) ? sanitize_text_field( wp_unslash( $_POST['designKey'] ) ) : '';

		if ( '' !== $design_key ) {
			$this->update_existing_design( strtolower( $design_key ), $validated, $guest_token );

			return;
		}

		$this->create_new_design( $validated, $guest_token );
	}

	/**
	 * Creates a fresh design row (+ optional preview).
	 *
	 * @since 1.0.0
	 *
	 * @param array{ model_id: int, canvas: array<string, mixed>, json: string } $validated    Schema output.
	 * @param string                                                                $guest_token Raw guest token.
	 */
	private function create_new_design( array $validated, string $guest_token ): void {
		$product_id = isset( $_POST['productId'] ) ? absint( $_POST['productId'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified upstream.

		$status = 'draft';

		if (
			is_user_logged_in()
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified upstream.
			&& ! empty( $_POST['saveForLater'] )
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
			wp_send_json_error( $this->error_payload( $created->get_error_code(), $created->get_error_message() ), 400 );
		}

		$preview_url = $this->maybe_store_preview( $created['id'] );

		wp_send_json_success(
			array(
				'designKey'  => $created['design_key'],
				'status'     => $status,
				'previewUrl' => $preview_url,
			),
			201
		);
	}

	/**
	 * Updates an owned design row.
	 *
	 * @since 1.0.0
	 *
	 * @param string                                                                $design_key  Public key.
	 * @param array{ model_id: int, canvas: array<string, mixed>, json: string } $validated   Schema output.
	 * @param string                                                                $guest_token Raw guest token.
	 */
	private function update_existing_design( string $design_key, array $validated, string $guest_token ): void {
		$design = $this->repository->get_by_key( $design_key );

		if ( null === $design || ! $this->repository->user_can_access( $design, get_current_user_id(), $guest_token ) ) {
			// Same shape as missing: no key-existence leaks.
			wp_send_json_error( $this->error_payload( 'casecraft_design_not_found', __( 'Design not found.', 'casecraft-ai' ) ), 404 );
		}

		if ( 'ordered' === $design['status'] ) {
			wp_send_json_error( $this->error_payload( 'casecraft_design_locked', __( 'This design is attached to an order and can no longer be edited.', 'casecraft-ai' ) ), 409 );
		}

		$fields = array(
			'design_json' => $validated['json'],
			'model_id'    => $validated['model_id'],
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified upstream.
		$preview_b64 = isset( $_POST['previewPng'] ) ? (string) wp_unslash( $_POST['previewPng'] ) : '';

		if ( '' !== $preview_b64 ) {
			$preview_path = $this->store_preview( $preview_b64 );

			if ( ! is_wp_error( $preview_path ) ) {
				if ( '' !== $design['preview_path'] ) {
					CaseCraft_AI_Storage::delete_file( $design['preview_path'] );
				}

				$fields['preview_path'] = $preview_path;
			}
		}

		$updated = $this->repository->update( (int) $design['id'], $fields );

		if ( is_wp_error( $updated ) ) {
			wp_send_json_error( $this->error_payload( $updated->get_error_code(), $updated->get_error_message() ), 400 );
		}

		wp_send_json_success(
			array(
				'designKey'  => (string) $design['design_key'],
				'status'     => (string) $design['status'],
				'previewUrl' => '' !== $design['preview_path'] ? CaseCraft_AI_Storage::url_for_relative( $design['preview_path'] ) : '',
			)
		);
	}

	/*
	|----------------------------------------------------------------------
	| Add to cart
	|----------------------------------------------------------------------
	*/

	/**
	 * Validates the design/product pairing and inserts the cart item.
	 *
	 * The cart item carries the design ID, public key, and (for guests)
	 * the raw session token — exactly the fields the pricing engine uses
	 * to re-verify ownership and compute the surcharge on every totals
	 * pass.
	 *
	 * @since 1.0.0
	 */
	public function handle_add_to_cart(): void {
		$this->verify_nonce();

		// WooCommerce's own add-to-cart nonce rides along as well.
		$wc_nonce = isset( $_POST['wc_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['wc_nonce'] ) ) : '';

		if ( ! wp_verify_nonce( $wc_nonce, 'woocommerce-add-to-cart' ) ) {
			wp_send_json_error( $this->error_payload( 'permission', __( 'Security check failed. Please refresh the page and try again.', 'casecraft-ai' ) ), 403 );
		}

		$guest_token = $this->extract_guest_token();

		if ( ! is_user_logged_in() ) {
			if ( '1' !== (string) CaseCraft_AI_Settings::get( 'allow_guest_designs', '1' ) || '' === $guest_token ) {
				wp_send_json_error( $this->error_payload( 'permission', __( 'You do not have permission to order designs.', 'casecraft-ai' ) ), 403 );
			}
		}

		if ( CaseCraft_AI_Security::is_rate_limited( 'cart_add', 30, 600 ) ) {
			wp_send_json_error( $this->error_payload( 'casecraft_rate_limited', __( 'Too many requests. Please slow down and try again shortly.', 'casecraft-ai' ) ), 429 );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce verified above.
		$design_key = isset( $_POST['designKey'] ) ? sanitize_text_field( wp_unslash( $_POST['designKey'] ) ) : '';
		$product_id = isset( $_POST['product_id'] ) ? absint( $_POST['product_id'] ) : 0;
		$quantity   = isset( $_POST['quantity'] ) ? max( 1, min( 99, absint( $_POST['quantity'] ) ) ) : 1;
		// phpcs:enable

		$design = '' !== $design_key ? $this->repository->get_by_key( strtolower( $design_key ) ) : null;

		if ( null === $design || ! $this->repository->user_can_access( $design, get_current_user_id(), $guest_token ) ) {
			wp_send_json_error( $this->error_payload( 'casecraft_design_not_found', __( 'Design not found.', 'casecraft-ai' ) ), 404 );
		}

		if ( 0 >= $product_id && (int) $design['product_id'] > 0 ) {
			$product_id = (int) $design['product_id'];
		}

		$product = $product_id > 0 && function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : false;

		if ( ! $product instanceof \WC_Product || ! $product->is_purchasable() ) {
			wp_send_json_error( $this->error_payload( 'product_not_found', __( 'This product cannot be purchased right now.', 'casecraft-ai' ) ), 400 );
		}

		if ( ! CaseCraft_AI_Helper::is_product_customizable( $product_id ) ) {
			wp_send_json_error( $this->error_payload( 'casecraft_design_product', __( 'This product does not accept custom designs.', 'casecraft-ai' ) ), 400 );
		}

		// Design ↔ product consistency.
		if ( (int) $design['product_id'] > 0 && (int) $design['product_id'] !== $product_id ) {
			wp_send_json_error( $this->error_payload( 'casecraft_design_product', __( 'The design was created for a different product.', 'casecraft-ai' ) ), 400 );
		}

		$allowed = CaseCraft_AI_Helper::get_allowed_model_ids( $product_id );

		if ( (int) $design['model_id'] <= 0 || ( array() !== $allowed && ! in_array( (int) $design['model_id'], $allowed, true ) ) ) {
			wp_send_json_error( $this->error_payload( 'casecraft_design_model', __( 'The selected phone model is not offered for this product.', 'casecraft-ai' ) ), 400 );
		}

		if ( null === $this->models->get( (int) $design['model_id'] ) ) {
			wp_send_json_error( $this->error_payload( 'casecraft_design_model', __( 'The selected phone model is not available.', 'casecraft-ai' ) ), 400 );
		}

		if ( ! function_exists( 'wc_load_cart' ) ) {
			wp_send_json_error( $this->error_payload( 'wc_unavailable', __( 'The cart is unavailable. Please refresh and try again.', 'casecraft-ai' ) ), 500 );
		}

		wc_load_cart();

		$cart = WC()->cart;

		if ( ! $cart instanceof \WC_Cart ) {
			wp_send_json_error( $this->error_payload( 'wc_unavailable', __( 'The cart is unavailable. Please refresh and try again.', 'casecraft-ai' ) ), 500 );
		}

		$cart_item_data = array(
			CaseCraft_AI_Pricing::CART_KEY_DESIGN_ID  => (int) $design['id'],
			CaseCraft_AI_Pricing::CART_KEY_DESIGN_KEY => (string) $design['design_key'],
		);

		if ( ! is_user_logged_in() ) {
			// Raw token: consumed by the pricing engine's ownership check.
			$cart_item_data['casecraft_ai_guest_token'] = $guest_token;
		}

		$item_key = $cart->add_to_cart( $product_id, $quantity, 0, array(), $cart_item_data );

		if ( false === $item_key || '' === (string) $item_key ) {
			casecraft_ai()->log( sprintf( 'Add-to-cart failed for design %s on product #%d.', $design['design_key'], $product_id ), 'error' );

			wp_send_json_error( $this->error_payload( 'cart_add_failed', __( 'The design could not be added to your cart. Please try again.', 'casecraft-ai' ) ), 400 );
		}

		$this->repository->update( (int) $design['id'], array( 'cart_item_key' => (string) $item_key ) );

		wp_send_json_success(
			array(
				'designKey'    => (string) $design['design_key'],
				'cartItemKey'  => (string) $item_key,
				'cartCount'    => (int) $cart->get_cart_contents_count(),
				'checkoutUrl'  => function_exists( 'wc_get_checkout_page_url' ) ? esc_url_raw( wc_get_checkout_page_url() ) : '',
				'cartUrl'      => function_exists( 'wc_get_cart_url' ) ? esc_url_raw( wc_get_cart_url() ) : '',
			)
		);
	}

	/*
	|----------------------------------------------------------------------
	| Shared helpers
	|----------------------------------------------------------------------
	*/

	/**
	 * Verifies the frontend nonce; halts with 403 JSON on failure.
	 *
	 * @since 1.0.0
	 */
	private function verify_nonce(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- This IS the verification.
		$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';

		if ( '' === $nonce || ! wp_verify_nonce( $nonce, CaseCraft_AI_Designer::FRONTEND_NONCE_ACTION ) ) {
			wp_send_json_error( $this->error_payload( 'permission', __( 'Security check failed. Please refresh the page and try again.', 'casecraft-ai' ) ), 403 );
		}
	}

	/**
	 * Extracts the guest token in strict 64-hex format.
	 *
	 * @since 1.0.0
	 */
	private function extract_guest_token(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Token is data, verified downstream.
		$token = isset( $_POST['guestToken'] ) ? strtolower( trim( sanitize_text_field( wp_unslash( $_POST['guestToken'] ) ) ) ) : '';

		if ( 1 === preg_match( '/^[a-f0-9]{64}$/', $token ) ) {
			return $token;
		}

		return '';
	}

	/**
	 * Extracts the design JSON (base64 `designData` preferred, raw `design` fallback).
	 *
	 * @since 1.0.0
	 */
	private function extract_design_json(): string {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce verified upstream.
		if ( isset( $_POST['designData'] ) && '' !== $_POST['designData'] ) {
			$decoded = base64_decode( str_replace( array( '-', '_', '.' ), array( '+', '/', '=' ), sanitize_text_field( wp_unslash( $_POST['designData'] ) ) ), true );

			if ( false !== $decoded ) {
				return $decoded;
			}
		}

		if ( isset( $_POST['design'] ) && is_string( $_POST['design'] ) ) {
			return (string) wp_unslash( $_POST['design'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Schema validation is the sanitizer.
		}
		// phpcs:enable

		return '';
	}

	/**
	 * Stores an optional preview PNG for a freshly created design.
	 *
	 * @since 1.0.0
	 *
	 * @param int $design_id Design ID.
	 * @return string Preview URL ('' when none/failed).
	 */
	private function maybe_store_preview( int $design_id ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified upstream.
		$preview_b64 = isset( $_POST['previewPng'] ) ? (string) wp_unslash( $_POST['previewPng'] ) : '';

		if ( '' === $preview_b64 ) {
			return '';
		}

		$preview_path = $this->store_preview( $preview_b64 );

		if ( is_wp_error( $preview_path ) ) {
			return '';
		}

		$this->repository->update( $design_id, array( 'preview_path' => $preview_path ) );

		return CaseCraft_AI_Storage::url_for_relative( $preview_path );
	}

	/**
	 * Validates and stores a base64 preview PNG.
	 *
	 * Mirrors CaseCraft_AI_Rest_Designs::store_preview(); keep both in sync.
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

	/**
	 * Uniform error payload matching the REST envelope.
	 *
	 * @since 1.0.0
	 *
	 * @param string $code    Machine code.
	 * @param string $message Translated user message.
	 * @return array<string, mixed>
	 */
	private function error_payload( string $code, string $message ): array {
		return array(
			'success' => false,
			'code'    => $code,
			'message' => $message,
		);
	}
}
