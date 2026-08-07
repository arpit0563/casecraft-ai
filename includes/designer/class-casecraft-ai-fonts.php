<?php
/**
 * CaseCraft AI Google Fonts provider.
 *
 * Supplies the font catalog for the designer's text panel:
 *
 *  - A curated built-in catalog (always available, zero external calls)
 *    covering the families that perform best on phone case artwork:
 *    display, sans, serif and script styles.
 *  - Optional live catalog via the Google WebFonts Developer API when a
 *    merchant supplies an API key (Settings → Fonts). Top families by
 *    popularity are merged over the curated core so the picker never
 *    loses its essentials.
 *  - CSS2 stylesheet URL builder for arbitrary family subsets with
 *    correct weight axes and `display=swap`.
 *
 * Catalog responses are cached in a transient honoring the plugin's
 * catalog-cache settings; failures degrade silently to the curated list.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only valid when loaded through the main plugin bootstrap.
defined( 'CASECRAFT_AI_VERSION' ) || exit;

/**
 * Class CaseCraft_AI_Fonts
 *
 * @since 1.0.0
 */
final class CaseCraft_AI_Fonts {

	/**
	 * Transient key for the resolved catalog.
	 *
	 * @since 1.0.0
	 */
	private const CACHE_KEY = 'casecraft_ai_fonts_catalog';

	/**
	 * Google WebFonts Developer API endpoint.
	 *
	 * @since 1.0.0
	 */
	private const API_ENDPOINT = 'https://www.googleapis.com/webfonts/v1/webfonts';

	/**
	 * Google Fonts CSS2 endpoint.
	 *
	 * @since 1.0.0
	 */
	private const CSS2_ENDPOINT = 'https://fonts.googleapis.com/css2';

	/**
	 * Maximum families fetched from the remote API.
	 *
	 * @since 1.0.0
	 */
	private const API_LIMIT = 80;

	/**
	 * Curated built-in catalog: family => { category, weights }.
	 *
	 * Weights are the only ones requested, keeping payloads small on
	 * mobile product pages.
	 *
	 * @since 1.0.0
	 * @var array<string, array{ category: string, weights: int[] }>
	 */
	private const CURATED = array(
		'Inter'             => array( 'category' => 'sans-serif', 'weights' => array( 400, 500, 600, 700 ) ),
		'Roboto'            => array( 'category' => 'sans-serif', 'weights' => array( 400, 500, 700 ) ),
		'Open Sans'         => array( 'category' => 'sans-serif', 'weights' => array( 400, 600, 700 ) ),
		'Montserrat'        => array( 'category' => 'sans-serif', 'weights' => array( 400, 500, 700, 800 ) ),
		'Poppins'           => array( 'category' => 'sans-serif', 'weights' => array( 400, 500, 600, 700 ) ),
		'Lato'              => array( 'category' => 'sans-serif', 'weights' => array( 400, 700 ) ),
		'Raleway'           => array( 'category' => 'sans-serif', 'weights' => array( 400, 600, 700 ) ),
		'Josefin Sans'      => array( 'category' => 'sans-serif', 'weights' => array( 400, 600, 700 ) ),
		'Oswald'            => array( 'category' => 'sans-serif', 'weights' => array( 400, 500, 700 ) ),
		'Archivo Black'     => array( 'category' => 'sans-serif', 'weights' => array( 400 ) ),
		'Bebas Neue'        => array( 'category' => 'display',    'weights' => array( 400 ) ),
		'Anton'             => array( 'category' => 'display',    'weights' => array( 400 ) ),
		'Abril Fatface'     => array( 'category' => 'display',    'weights' => array( 400 ) ),
		'Righteous'         => array( 'category' => 'display',    'weights' => array( 400 ) ),
		'Bangers'           => array( 'category' => 'display',    'weights' => array( 400 ) ),
		'Playfair Display'  => array( 'category' => 'serif',      'weights' => array( 400, 600, 700 ) ),
		'Merriweather'      => array( 'category' => 'serif',      'weights' => array( 400, 700 ) ),
		'Lobster'           => array( 'category' => 'script',     'weights' => array( 400 ) ),
		'Pacifico'          => array( 'category' => 'script',     'weights' => array( 400 ) ),
		'Dancing Script'    => array( 'category' => 'script',     'weights' => array( 400, 700 ) ),
		'Caveat'            => array( 'category' => 'script',     'weights' => array( 400, 700 ) ),
		'Permanent Marker'  => array( 'category' => 'script',     'weights' => array( 400 ) ),
		'Cookie'            => array( 'category' => 'script',     'weights' => array( 400 ) ),
		'Sacramento'        => array( 'category' => 'script',     'weights' => array( 400 ) ),
	);

	/**
	 * Constructor: keeps the catalog cache aligned with settings saves.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		add_action( 'casecraft_ai_settings_updated', array( self::class, 'flush_cache' ) );
	}

	/*
	|----------------------------------------------------------------------
	| Catalog
	|----------------------------------------------------------------------
	*/

	/**
	 * Resolved font catalog for the designer.
	 *
	 * Shape per entry:
	 *   array( 'family' => string, 'category' => string, 'weights' => int[] )
	 *
	 * @since 1.0.0
	 *
	 * @param int $limit Maximum families returned.
	 * @return array<int, array{ family: string, category: string, weights: int[] }>
	 */
	public function get_fonts( int $limit = 60 ): array {
		if ( $this->cache_enabled() ) {
			$cached = get_transient( self::CACHE_KEY );

			if ( is_array( $cached ) ) {
				return array_slice( $cached, 0, max( 1, $limit ) );
			}
		}

		$fonts = $this->build_catalog();

		if ( $this->cache_enabled() ) {
			set_transient( self::CACHE_KEY, $fonts, $this->cache_ttl() );
		}

		return array_slice( $fonts, 0, max( 1, $limit ) );
	}

	/**
	 * Builds the catalog: curated core first, then remote additions.
	 *
	 * @since 1.0.0
	 *
	 * @return array<int, array{ family: string, category: string, weights: int[] }>
	 */
	private function build_catalog(): array {
		$catalog = array();
		$seen    = array();

		foreach ( self::CURATED as $family => $meta ) {
			$catalog[]           = array(
				'family'   => $family,
				'category' => $meta['category'],
				'weights'  => $meta['weights'],
			);
			$seen[ strtolower( $family ) ] = true;
		}

		foreach ( $this->fetch_remote_catalog() as $remote ) {
			if ( isset( $seen[ strtolower( $remote['family'] ) ] ) ) {
				continue;
			}

			$catalog[]                          = $remote;
			$seen[ strtolower( $remote['family'] ) ] = true;
		}

		return $catalog;
	}

	/**
	 * Fetches popular families from the Google WebFonts API.
	 *
	 * Requires the merchant API key; any failure returns an empty list so
	 * the curated catalog always answers.
	 *
	 * @since 1.0.0
	 *
	 * @return array<int, array{ family: string, category: string, weights: int[] }>
	 */
	private function fetch_remote_catalog(): array {
		$api_key = trim( (string) CaseCraft_AI_Settings::get( 'google_fonts_api_key', '' ) );

		if ( '' === $api_key ) {
			return array();
		}

		$url = add_query_arg(
			array(
				'key'  => rawurlencode( $api_key ),
				'sort' => 'popularity',
			),
			self::API_ENDPOINT
		);

		$response = wp_remote_get(
			$url,
			array(
				'timeout'   => 8,
				'sslverify' => true,
			)
		);

		if ( is_wp_error( $response ) ) {
			casecraft_ai()->log( 'Google Fonts catalog fetch failed: ' . $response->get_error_message(), 'warning' );

			return array();
		}

		if ( 200 !== wp_remote_retrieve_response_code( $response ) ) {
			casecraft_ai()->log( 'Google Fonts catalog fetch returned a non-200 response.', 'warning' );

			return array();
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $body ) || empty( $body['items'] ) || ! is_array( $body['items'] ) ) {
			return array();
		}

		$fonts = array();

		foreach ( array_slice( $body['items'], 0, self::API_LIMIT ) as $item ) {
			if ( empty( $item['family'] ) || ! is_string( $item['family'] ) ) {
				continue;
			}

			$weights = array();

			foreach ( (array) ( $item['variants'] ?? array() ) as $variant ) {
				// Skip italics and variable-axis descriptors; keep static weights.
				if ( is_numeric( $variant ) ) {
					$weight = (int) $variant;

					if ( $weight >= 100 && $weight <= 900 ) {
						$weights[] = $weight;
					}
				}
			}

			if ( array() === $weights ) {
				$weights = array( 400 );
			}

			$fonts[] = array(
				'family'   => sanitize_text_field( $item['family'] ),
				'category' => sanitize_text_field( (string) ( $item['category'] ?? 'sans-serif' ) ),
				'weights'  => array_values( array_unique( $weights ) ),
			);
		}

		return $fonts;
	}

	/*
	|----------------------------------------------------------------------
	| Stylesheet URLs
	|----------------------------------------------------------------------
	*/

	/**
	 * Builds a Google Fonts CSS2 stylesheet URL for a family subset.
	 *
	 * Unknown families fall back to a safe 400/700 weight pair. The URL
	 * is deterministic per family set, so page caches stay effective.
	 *
	 * @since 1.0.0
	 *
	 * @param string[] $families Font family names.
	 * @return string Stylesheet URL ('' when no families given).
	 */
	public function get_stylesheet_url( array $families ): string {
		$families = array_values(
			array_unique(
				array_filter(
					array_map( static fn ( $family ): string => trim( (string) $family ), $families ),
					static fn ( string $family ): bool => '' !== $family
				)
			)
		);

		if ( array() === $families ) {
			return '';
		}

		$parts = array();

		foreach ( $families as $family ) {
			$weights = $this->weights_for( $family );
			$axis    = 1 === count( $weights ) && array( 400 ) === $weights
				? '' // css2 serves plain 400 without an axis.
				: ':wght@' . implode( ';', $weights );

			$parts[] = 'family=' . rawurlencode( $family ) . $axis;
		}

		$url = self::CSS2_ENDPOINT . '?' . implode( '&', $parts ) . '&display=swap';

		$api_key = trim( (string) CaseCraft_AI_Settings::get( 'google_fonts_api_key', '' ) );

		if ( '' !== $api_key ) {
			$url .= '&key=' . rawurlencode( $api_key );
		}

		return $url;
	}

	/**
	 * Known weights for a family, with a safe fallback.
	 *
	 * @since 1.0.0
	 *
	 * @param string $family Font family name.
	 * @return int[]
	 */
	public function weights_for( string $family ): array {
		if ( isset( self::CURATED[ $family ] ) ) {
			return self::CURATED[ $family ]['weights'];
		}

		foreach ( $this->get_fonts( 200 ) as $font ) {
			if ( strcasecmp( $font['family'], $family ) === 0 ) {
				return $font['weights'];
			}
		}

		return array( 400, 700 );
	}

	/*
	|----------------------------------------------------------------------
	| Localization payload
	|----------------------------------------------------------------------
	*/

	/**
	 * Client-side payload for the designer bootstrap.
	 *
	 * Secrets stay server-side: only the catalog and a boolean flag about
	 * API-key presence are exposed.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed>
	 */
	public function get_localized_data(): array {
		return array(
			'fonts'         => $this->get_fonts(),
			'stylesheetUrl' => $this->get_stylesheet_url( array_column( $this->get_fonts(), 'family' ) ),
			'apiKeyPresent' => '' !== trim( (string) CaseCraft_AI_Settings::get( 'google_fonts_api_key', '' ) ),
		);
	}

	/*
	|----------------------------------------------------------------------
	| Cache
	|----------------------------------------------------------------------
	*/

	/**
	 * Drops the cached catalog (settings saves trigger this automatically).
	 *
	 * @since 1.0.0
	 */
	public static function flush_cache(): void {
		delete_transient( self::CACHE_KEY );
	}

	/**
	 * Whether catalog caching is enabled.
	 *
	 * @since 1.0.0
	 */
	private function cache_enabled(): bool {
		return '1' === (string) CaseCraft_AI_Settings::get( 'cache_catalog', '1' );
	}

	/**
	 * Configured cache lifetime, bounded to a sane floor.
	 *
	 * @since 1.0.0
	 */
	private function cache_ttl(): int {
		return max( 300, (int) CaseCraft_AI_Settings::get( 'catalog_cache_ttl', 3600 ) );
	}
}
