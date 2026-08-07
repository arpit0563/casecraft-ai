<?php
/**
 * CaseCraft AI — Mockups screen template.
 *
 * Thin rendering surface: the Mockups module (CaseCraft_AI_Admin_Mockups)
 * owns all markup and state (list, add/edit form with the two media
 * pickers and the drag-to-define printable-area editor mount), delivered
 * through the screen hook.
 *
 * Override: {theme}/casecraft-ai/admin/page-mockups.php
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders the Mockups screen (list / add / edit views).
 *
 * @since 1.0.0
 */
do_action( 'casecraft_ai_render_admin_screen_mockups' );
