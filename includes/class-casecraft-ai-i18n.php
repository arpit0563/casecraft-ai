<?php
/**
 * CaseCraft AI internationalization.
 *
 * Loads the plugin text domain so every wrapped string is translatable.
 *
 * Resolution order (first match wins):
 *  1. wp-content/languages/plugins/casecraft-ai-{locale}.mo — custom
 *     translations that survive plugin updates (WordPress also auto-loads
 *     this location since WP 6.1 for plugins with a valid header).
 *  2. {plugin}/languages/casecraft-ai-{locale}.mo — bundled translations.
 *
 * The languages directory is filterable (`casecraft_ai_language_directory`)
 * so white-label builds can relocate catalogs without touching this class.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only valid when loaded through the main plugin bootstrap.
defined( 'CASECRAFT_AI_VERSION' ) || exit;

/**
 * Class CaseCraft_AI_I18n
 *
 * @since 1.0.0
 */
final class CaseCraft_AI_I18n {

	/**
	 * Constructor: schedules the text-domain load on `init`, before any
	 * screen renders strings but after WordPress has resolved the locale.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		add_action( 'init', array( $this, 'load_textdomain' ), 1, 0 );
	}

	/**
	 * Loads the plugin text domain.
	 *
	 * Called on `init` priority 1 so translated strings are available to
	 * every later hook, including admin menus and REST responses. Calling
	 * load_plugin_textdomain() remains necessary even with WP 6.1+
	 * auto-loading, because catalogs may live in the plugin directory
	 * rather than wp-content/languages.
	 *
	 * @since 1.0.0
	 */
	public function load_textdomain(): void {
		$loaded = load_plugin_textdomain(
			CASECRAFT_AI_TEXT_DOMAIN,
			false,
			$this->get_language_directory()
		);

		if ( ! $loaded && defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			casecraft_ai()->log(
				sprintf(
					'Text domain "%s" did not load a catalog for locale "%s". Translation is optional; the plugin continues in English.',
					CASECRAFT_AI_TEXT_DOMAIN,
					get_locale()
				),
				'debug'
			);
		}
	}

	/**
	 * Resolves the languages directory relative to the plugins root.
	 *
	 * `load_plugin_textdomain()` expects a path relative to WP_PLUGIN_DIR
	 * (or an absolute path); a relative path keeps multisite and symlinked
	 * installs working without assumptions.
	 *
	 * @since 1.0.0
	 *
	 * @return string e.g. "casecraft-ai/languages".
	 */
	private function get_language_directory(): string {
		$directory = trailingslashit( dirname( CASECRAFT_AI_PLUGIN_BASENAME ) ) . 'languages';

		/**
		 * Filters the plugin languages directory.
		 *
		 * @since 1.0.0
		 *
		 * @param string $directory Path relative to WP_PLUGIN_DIR.
		 */
		return apply_filters( 'casecraft_ai_language_directory', $directory );
	}
}
