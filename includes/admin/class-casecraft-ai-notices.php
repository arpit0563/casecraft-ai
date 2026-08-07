<?php
/**
 * CaseCraft AI admin notices.
 *
 * Two complementary mechanisms:
 *
 *  1. FLASH notices — queued with add(), stored in a short-lived
 *     per-user transient, rendered exactly once and purged. Used after
 *     redirects when a query-arg notice is undesirable (e.g. background
 *     jobs, imports, cross-screen feedback).
 *
 *  2. PERSISTENT notices — registered with add_persistent(), stored in
 *     an option, shown on every admin screen until each capable user
 *     dismisses them. Dismissals are per-user (user meta) and persisted
 *     through a nonced AJAX endpoint, so one admin dismissing never
 *     hides guidance from the rest of the team.
 *
 * Output is always escaped; notice types are whitelisted to the four
 * core variants.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only valid when loaded through the main plugin bootstrap.
defined( 'CASECRAFT_AI_VERSION' ) || exit;

/**
 * Class CaseCraft_AI_Notices
 *
 * @since 1.0.0
 */
final class CaseCraft_AI_Notices {

	/**
	 * AJAX action for persistent-notice dismissal.
	 *
	 * @since 1.0.0
	 */
	public const AJAX_ACTION = 'casecraft_ai_dismiss_notice';

	/**
	 * Nonce action guarding the dismiss endpoint.
	 *
	 * @since 1.0.0
	 */
	public const NONCE_ACTION = 'casecraft_ai_admin';

	/**
	 * Option holding persistent notices keyed by notice ID.
	 *
	 * @since 1.0.0
	 */
	private const OPTION_PERSISTENT = 'casecraft_ai_notices';

	/**
	 * User meta key storing dismissed persistent-notice IDs.
	 *
	 * @since 1.0.0
	 */
	private const META_DISMISSED = 'casecraft_ai_dismissed_notices';

	/**
	 * Transient prefix for per-user flash queues.
	 *
	 * @since 1.0.0
	 */
	private const FLASH_PREFIX = 'casecraft_ai_flash_';

	/**
	 * Flash notice lifetime (seconds).
	 *
	 * @since 1.0.0
	 */
	private const FLASH_TTL = 300;

	/**
	 * Allowed notice types (core admin notice variants).
	 *
	 * @since 1.0.0
	 * @var string[]
	 */
	private const TYPES = array( 'error', 'warning', 'success', 'info' );

	/**
	 * Constructor: hooks rendering and the dismiss endpoint.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( $this, 'handle_dismiss_ajax' ) );
	}

	/*
	|----------------------------------------------------------------------
	| Flash notices
	|----------------------------------------------------------------------
	*/

	/**
	 * Queues a one-time notice for the current user.
	 *
	 * @since 1.0.0
	 *
	 * @param string $message Translated message (rendered as text).
	 * @param string $type    One of error|warning|success|info.
	 */
	public function add( string $message, string $type = 'info' ): void {
		$user_id = get_current_user_id();

		if ( 0 === $user_id || '' === trim( $message ) ) {
			return;
		}

		$key     = self::FLASH_PREFIX . $user_id;
		$queued  = get_transient( $key );
		$notices = is_array( $queued ) ? $queued : array();

		// Hard cap prevents runaway queues from buggy producers.
		if ( count( $notices ) >= 10 ) {
			return;
		}

		$notices[] = array(
			'type'    => $this->sanitize_type( $type ),
			'message' => sanitize_text_field( $message ),
		);

		set_transient( $key, $notices, self::FLASH_TTL );
	}

	/*
	|----------------------------------------------------------------------
	| Persistent notices
	|----------------------------------------------------------------------
	*/

	/**
	 * Registers a persistent, dismissible notice site-wide.
	 *
	 * Re-registering an existing ID updates its message/type, so calling
	 * code can stay declarative on every load.
	 *
	 * @since 1.0.0
	 *
	 * @param string $id      Stable identifier, e.g. 'no_mockups'.
	 * @param string $message Translated message.
	 * @param string $type    One of error|warning|success|info.
	 */
	public function add_persistent( string $id, string $message, string $type = 'info' ): void {
		$id = sanitize_key( $id );

		if ( '' === $id || '' === trim( $message ) ) {
			return;
		}

		$notices          = $this->get_persistent();
		$notices[ $id ]   = array(
			'message' => sanitize_text_field( $message ),
			'type'    => $this->sanitize_type( $type ),
		);

		update_option( self::OPTION_PERSISTENT, $notices, false );
	}

	/**
	 * Removes a persistent notice for everyone (source resolved).
	 *
	 * @since 1.0.0
	 *
	 * @param string $id Notice identifier.
	 */
	public function remove_persistent( string $id ): void {
		$notices = $this->get_persistent();

		if ( ! isset( $notices[ $id ] ) ) {
			return;
		}

		unset( $notices[ $id ] );

		update_option( self::OPTION_PERSISTENT, $notices, false );
	}

	/**
	 * Whether the current user dismissed a persistent notice.
	 *
	 * @since 1.0.0
	 *
	 * @param string $id Notice identifier.
	 */
	public function is_dismissed( string $id ): bool {
		$dismissed = get_user_meta( get_current_user_id(), self::META_DISMISSED, true );

		return is_array( $dismissed ) && in_array( $id, $dismissed, true );
	}

	/**
	 * Records a dismissal for the current user.
	 *
	 * @since 1.0.0
	 *
	 * @param string $id Notice identifier.
	 */
	public function dismiss( string $id ): void {
		$user_id = get_current_user_id();

		if ( 0 === $user_id ) {
			return;
		}

		$dismissed = get_user_meta( $user_id, self::META_DISMISSED, true );
		$dismissed = is_array( $dismissed ) ? $dismissed : array();

		if ( in_array( $id, $dismissed, true ) ) {
			return;
		}

		$dismissed[] = $id;

		update_user_meta( $user_id, self::META_DISMISSED, array_slice( $dismissed, -100 ) );
	}

	/*
	|----------------------------------------------------------------------
	| Rendering
	|----------------------------------------------------------------------
	*/

	/**
	 * Renders flash and persistent notices on admin_notices.
	 *
	 * Flash notices are purged before rendering so a refresh never
	 * repeats them, even if output buffering later fails.
	 *
	 * @since 1.0.0
	 */
	public function render(): void {
		$this->render_flash();
		$this->render_persistent();
	}

	/**
	 * Renders and purges the current user's flash queue.
	 *
	 * @since 1.0.0
	 */
	private function render_flash(): void {
		$user_id = get_current_user_id();

		if ( 0 === $user_id ) {
			return;
		}

		$key     = self::FLASH_PREFIX . $user_id;
		$queued  = get_transient( $key );

		if ( ! is_array( $queued ) || array() === $queued ) {
			return;
		}

		delete_transient( $key );

		foreach ( $queued as $notice ) {
			$this->render_notice( (string) $notice['type'], (string) $notice['message'], '' );
		}
	}

	/**
	 * Renders persistent notices not yet dismissed by the current user.
	 *
	 * Only users holding the plugin capability see them — they carry
	 * operational guidance, not customer-facing content.
	 *
	 * @since 1.0.0
	 */
	private function render_persistent(): void {
		if ( ! current_user_can( CaseCraft_AI_Activator::CAPABILITY ) ) {
			return;
		}

		foreach ( $this->get_persistent() as $id => $notice ) {
			if ( $this->is_dismissed( (string) $id ) ) {
				continue;
			}

			$this->render_notice( (string) $notice['type'], (string) $notice['message'], (string) $id );
		}
	}

	/**
	 * Outputs one escaped notice.
	 *
	 * @since 1.0.0
	 *
	 * @param string $type Notice type.
	 * @param string $message Message text.
	 * @param string $id Persistent notice ID ('' for flash).
	 */
	private function render_notice( string $type, string $message, string $id ): void {
		$type = $this->sanitize_type( $type );

		printf(
			'<div class="notice notice-%1$s is-dismissible casecraft-ai-notice"%2$s><p>%3$s</p></div>',
			esc_attr( $type ),
			( '' !== $id )
				? sprintf(
					' data-casecraft-notice-id="%1$s" data-casecraft-nonce="%2$s"',
					esc_attr( $id ),
					esc_attr( wp_create_nonce( self::NONCE_ACTION ) )
				)
				: '',
			esc_html( $message )
		);
	}

	/*
	|----------------------------------------------------------------------
	| AJAX dismissal
	|----------------------------------------------------------------------
	*/

	/**
	 * Handles persistent-notice dismissal requests.
	 *
	 * @since 1.0.0
	 */
	public function handle_dismiss_ajax(): void {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );

		if ( ! current_user_can( CaseCraft_AI_Activator::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'casecraft-ai' ) ), 403 );
		}

		$id = isset( $_POST['notice_id'] ) ? sanitize_key( wp_unslash( $_POST['notice_id'] ) ) : '';

		if ( '' === $id ) {
			wp_send_json_error( array( 'message' => __( 'Unknown notice.', 'casecraft-ai' ) ), 400 );
		}

		$this->dismiss( $id );

		wp_send_json_success( array( 'dismissed' => $id ) );
	}

	/*
	|----------------------------------------------------------------------
	| Internals
	|----------------------------------------------------------------------
	*/

	/**
	 * All persistent notices keyed by ID.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, array{ message: string, type: string }>
	 */
	private function get_persistent(): array {
		$notices = get_option( self::OPTION_PERSISTENT, array() );

		return is_array( $notices ) ? $notices : array();
	}

	/**
	 * Whitelists a notice type.
	 *
	 * @since 1.0.0
	 *
	 * @param string $type Candidate type.
	 */
	private function sanitize_type( string $type ): string {
		return in_array( $type, self::TYPES, true ) ? $type : 'info';
	}
}
