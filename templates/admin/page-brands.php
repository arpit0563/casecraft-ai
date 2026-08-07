<?php
/**
 * CaseCraft AI — Brands screen template.
 *
 * Thin rendering surface: the Brands module (CaseCraft_AI_Admin_Brands)
 * owns all markup and state, delivered through the screen hook. Keeping
 * this file hook-based means the module works even when themes override
 * the wrapper chrome, and overrides here can restructure the screen
 * without touching any logic.
 *
 * Override: {theme}/casecraft-ai/admin/page-brands.php
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders the Brands screen (list / add / edit views).
 *
 * @since 1.0.0
 */
do_action( 'casecraft_ai_render_admin_screen_brands' );
