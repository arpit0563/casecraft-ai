<?php
/**
 * CaseCraft AI — Settings screen template.
 *
 * The one admin screen whose markup lives in the template: a standard
 * WordPress Settings API form wrapper. Sections and fields were
 * registered on admin_init by CaseCraft_AI_Settings (Step 8); this file
 * simply renders them inside a form that posts to options.php, where the
 * API's own nonce, capability and sanitization pipeline apply.
 *
 * Override: {theme}/casecraft-ai/admin/page-settings.php
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'CaseCraft_AI_Settings' ) ) {
	return;
}
?>
<div class="casecraft-ai-settings-wrap">
	<form action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>" method="post" class="casecraft-ai-settings-form">
		<?php
		// Nonce, option page and action fields for the Settings API.
		settings_fields( CaseCraft_AI_Settings::OPTION_GROUP );

		// All registered sections + fields (Print Output, Customer Uploads,
		// Fonts, Designer Behavior, Performance, Data Lifecycle).
		do_settings_sections( CaseCraft_AI_Settings::PAGE_SLUG );

		submit_button( __( 'Save Settings', 'casecraft-ai' ) );
		?>
	</form>

	<p class="description casecraft-ai-settings-note">
		<?php esc_html_e( 'Changes apply immediately to the designer, cart pricing and print exports. Catalog caches refresh automatically.', 'casecraft-ai' ); ?>
	</p>
</div>
