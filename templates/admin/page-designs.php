<?php
/**
 * CaseCraft AI — Customer Designs screen template.
 *
 * Thin rendering surface: the Designs module (CaseCraft_AI_Admin_Designs)
 * owns all markup and state (status/key filters, paginated list with
 * previews, print PNG downloads, deletion), delivered through the screen
 * hook.
 *
 * Override: {theme}/casecraft-ai/admin/page-designs.php
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders the Customer Designs screen.
 *
 * @since 1.0.0
 */
do_action( 'casecraft_ai_render_admin_screen_designs' );
