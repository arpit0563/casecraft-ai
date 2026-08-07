<?php
/**
 * CaseCraft AI — Models screen template.
 *
 * Thin rendering surface: the Models module (CaseCraft_AI_Admin_Models)
 * owns all markup and state (brand filter bar, list, add/edit form with
 * mockup assignment and print dimensions), delivered through the screen
 * hook.
 *
 * Override: {theme}/casecraft-ai/admin/page-models.php
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders the Models screen (list / add / edit views).
 *
 * @since 1.0.0
 */
do_action( 'casecraft_ai_render_admin_screen_models' );
