<?php
/**
 * CaseCraft AI settings.
 *
 * Owns the plugin settings built on the WordPress Settings API:
 *  - Option:   `casecraft_ai_settings` (single serialized array).
 *  - Group:    `casecraft_ai_settings_group`.
 *  - Screen:   `casecraft-ai-settings` (registered by the admin menu).
 *
 * Field set matches the defaults contract seeded by the Activator. Every
 * value passes strict sanitization: whitelists for DPI and MIME types,
 * clamped integers for limits and TTLs, hex validation for the accent
 * color, checkbox normalization to '1'/'0'. Unknown keys are dropped.
 *
 * Read access is static and cached (`get()` / `get_all()`), so hot paths
 * (cart pricing, REST responses, asset localization) never re-query the
 * options table within a request.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only valid when loaded through the main plugin bootstrap.
defined( 'CASECRAFT_AI_VERSION' ) || exit;

/**
 * Class CaseCraft_AI_Settings
 *
 * @since 1.0.0
 */
final class CaseCraft_AI_Settings {

	/**
	 * Option name (shared with the Activator contract).
	 *
	 * @since 1.0.0
	 */
	public const OPTION = CaseCraft_AI_Activator::OPTION_SETTINGS;

	/**
	 * Settings API group name — must match settings_fields() in the template.
	 *
	 * @since 1.0.0
	 */
	public const OPTION_GROUP = 'casecraft_ai_settings_group';

	/**
	 * Settings screen slug (menu page slug).
	 *
	 * @since 1.0.0
	 */
	public const PAGE_SLUG = 'casecraft-ai-settings';

	/**
	 * Per-request settings cache.
	 *
	 * @since 1.0.0
	 * @var array<string, mixed>|null
	 */
	private static ?array $cache = null;

	/**
	 * Constructor: hooks registration and the post-update handler.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		add_action( 'admin_init', array( $this, 'register' ) );
		add_action( 'update_option_' . self::OPTION, array( $this, 'on_settings_updated' ), 10, 2 );
	}

	/*
	|----------------------------------------------------------------------
	| Registration
	|----------------------------------------------------------------------
	*/

	/**
	 * Registers the option, sections and fields.
	 *
	 * Saving is capability-gated via the `capability` argument (WP 5.5+),
	 * so options.php rejects submissions from unauthorized users even if a
	 * nonce were somehow obtained.
	 *
	 * @since 1.0.0
	 */
	public function register(): void {
		register_setting(
			self::OPTION_GROUP,
			self::OPTION,
			array(
				'type'              => 'array',
				'description'       => __( 'CaseCraft AI plugin settings.', 'casecraft-ai' ),
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => CaseCraft_AI_Activator::get_default_settings(),
				'capability'        => CaseCraft_AI_Activator::CAPABILITY,
			)
		);

		add_settings_section(
			'casecraft_ai_print',
			__( 'Print Output', 'casecraft-ai' ),
			static function (): void {
				echo '<p>' . esc_html__( 'Controls the print-ready artwork generated for production.', 'casecraft-ai' ) . '</p>';
			},
			self::PAGE_SLUG
		);

		add_settings_section(
			'casecraft_ai_uploads',
			__( 'Customer Uploads', 'casecraft-ai' ),
			static function (): void {
				echo '<p>' . esc_html__( 'Limits applied to images customers upload inside the designer.', 'casecraft-ai' ) . '</p>';
			},
			self::PAGE_SLUG
		);

		add_settings_section(
			'casecraft_ai_fonts',
			__( 'Fonts', 'casecraft-ai' ),
			static function (): void {
				echo '<p>' . esc_html__( 'Google Fonts delivery for text layers.', 'casecraft-ai' ) . '</p>';
			},
			self::PAGE_SLUG
		);

		add_settings_section(
			'casecraft_ai_designer',
			__( 'Designer Behavior', 'casecraft-ai' ),
			static function (): void {
				echo '<p>' . esc_html__( 'Appearance and access rules for the product-page designer.', 'casecraft-ai' ) . '</p>';
			},
			self::PAGE_SLUG
		);

		add_settings_section(
			'casecraft_ai_performance',
			__( 'Performance', 'casecraft-ai' ),
			static function (): void {
				echo '<p>' . esc_html__( 'Caching for the brand/model catalog served to the designer.', 'casecraft-ai' ) . '</p>';
			},
			self::PAGE_SLUG
		);

		add_settings_section(
			'casecraft_ai_data',
			__( 'Data Lifecycle', 'casecraft-ai' ),
			static function (): void {
				echo '<p>' . esc_html__( 'Retention of customer designs and uninstall behavior.', 'casecraft-ai' ) . '</p>';
			},
			self::PAGE_SLUG
		);

		$this->register_fields();
	}

	/**
	 * Registers every settings field.
	 *
	 * All fields share a single renderer (`render_field`) driven by a
	 * declarative config passed through the Settings API $args slot —
	 * one code path, fully escaped, zero duplication.
	 *
	 * @since 1.0.0
	 */
	private function register_fields(): void {
		$fields = array(
			array(
				'key'         => 'output_dpi',
				'title'       => __( 'Print Resolution', 'casecraft-ai' ),
				'section'     => 'casecraft_ai_print',
				'type'        => 'select',
				'options'     => array(
					'150' => __( '150 DPI (draft)', 'casecraft-ai' ),
					'300' => __( '300 DPI (standard print)', 'casecraft-ai' ),
					'600' => __( '600 DPI (premium print)', 'casecraft-ai' ),
				),
				'description' => __( 'Resolution of the exported print-ready PNG. 300 DPI is recommended for phone case printing.', 'casecraft-ai' ),
			),
			array(
				'key'         => 'preview_quality',
				'title'       => __( 'Preview JPEG Quality', 'casecraft-ai' ),
				'section'     => 'casecraft_ai_print',
				'type'        => 'number',
				'min'         => 40,
				'max'         => 100,
				'step'        => 5,
				'suffix'      => '%',
				'description' => __( 'Compression quality of the small preview images shown in cart and orders.', 'casecraft-ai' ),
			),
			array(
				'key'         => 'max_upload_mb',
				'title'       => __( 'Max Upload Size', 'casecraft-ai' ),
				'section'     => 'casecraft_ai_uploads',
				'type'        => 'number',
				'min'         => 1,
				'max'         => 64,
				'step'        => 1,
				'suffix'      => 'MB',
				'description' => __( 'Hard cap per uploaded image. Also bounded by the server upload_max_filesize.', 'casecraft-ai' ),
			),
			array(
				'key'         => 'max_image_dimension',
				'title'       => __( 'Max Image Dimension', 'casecraft-ai' ),
				'section'     => 'casecraft_ai_uploads',
				'type'        => 'number',
				'min'         => 500,
				'max'         => 12000,
				'step'        => 100,
				'suffix'      => 'px',
				'description' => __( 'Maximum width or height accepted for uploads; larger images are rejected at upload time.', 'casecraft-ai' ),
			),
			array(
				'key'         => 'allowed_upload_types',
				'title'       => __( 'Allowed File Types', 'casecraft-ai' ),
				'section'     => 'casecraft_ai_uploads',
				'type'        => 'checkbox_group',
				'options'     => self::upload_type_options(),
				'description' => __( 'At least one type must remain enabled; JPEG is enforced as the fallback.', 'casecraft-ai' ),
			),
			array(
				'key'         => 'google_fonts_api_key',
				'title'       => __( 'Google Fonts API Key', 'casecraft-ai' ),
				'section'     => 'casecraft_ai_fonts',
				'type'        => 'text',
				'description' => __( 'Optional. Improves rate limits on high-traffic stores. Fonts work without a key.', 'casecraft-ai' ),
			),
			array(
				'key'         => 'accent_color',
				'title'       => __( 'Accent Color', 'casecraft-ai' ),
				'section'     => 'casecraft_ai_designer',
				'type'        => 'color',
				'description' => __( 'Primary accent used across the designer UI. Default: #FF6A00.', 'casecraft-ai' ),
			),
			array(
				'key'         => 'allow_guest_designs',
				'title'       => __( 'Guest Designs', 'casecraft-ai' ),
				'section'     => 'casecraft_ai_designer',
				'type'        => 'checkbox',
				'label'       => __( 'Allow logged-out customers to create and order designs.', 'casecraft-ai' ),
			),
			array(
				'key'         => 'allow_save_for_later',
				'title'       => __( 'Save for Later', 'casecraft-ai' ),
				'section'     => 'casecraft_ai_designer',
				'type'        => 'checkbox',
				'label'       => __( 'Allow logged-in customers to save designs to their account.', 'casecraft-ai' ),
			),
			array(
				'key'         => 'cache_catalog',
				'title'       => __( 'Catalog Cache', 'casecraft-ai' ),
				'section'     => 'casecraft_ai_performance',
				'type'        => 'checkbox',
				'label'       => __( 'Cache the brand/model catalog in transients.', 'casecraft-ai' ),
			),
			array(
				'key'         => 'catalog_cache_ttl',
				'title'       => __( 'Cache Lifetime', 'casecraft-ai' ),
				'section'     => 'casecraft_ai_performance',
				'type'        => 'number',
				'min'         => 60,
				'max'         => 86400,
				'step'        => 60,
				'suffix'      => 'sec',
				'description' => __( 'How long the cached catalog lives. Catalog transients are also purged automatically when brands/models change.', 'casecraft-ai' ),
			),
			array(
				'key'         => 'design_retention_days',
				'title'       => __( 'Design Retention', 'casecraft-ai' ),
				'section'     => 'casecraft_ai_data',
				'type'        => 'number',
				'min'         => 0,
				'max'         => 3650,
				'step'        => 1,
				'suffix'      => 'days',
				'description' => __( 'Unordered draft designs older than this are deleted by the daily cleanup job. Ordered designs are never deleted. 0 disables cleanup.', 'casecraft-ai' ),
			),
			array(
				'key'         => 'delete_data_on_uninstall',
				'title'       => __( 'Remove Data on Uninstall', 'casecraft-ai' ),
				'section'     => 'casecraft_ai_data',
				'type'        => 'checkbox',
				'label'       => __( 'Delete all tables, settings, and stored designs when the plugin is deleted.', 'casecraft-ai' ),
				'description' => __( 'Warning: unrecoverable. Deactivation alone never deletes data.', 'casecraft-ai' ),
			),
		);

		foreach ( $fields as $field ) {
			$field['label_for'] = 'casecraft-ai-setting-' . $field['key'];

			add_settings_field(
				'casecraft_ai_' . $field['key'],
				$field['title'],
				array( $this, 'render_field' ),
				self::PAGE_SLUG,
				$field['section'],
				$field
			);
		}
	}

	/*
	|----------------------------------------------------------------------
	| Rendering
	|----------------------------------------------------------------------
	*/

	/**
	 * Renders a single settings field from its declarative config.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $args Field config passed by add_settings_field.
	 */
	public function render_field( array $args ): void {
		$key   = (string) $args['key'];
		$value = self::get( $key );
		$id    = (string) $args['label_for'];
		$name  = self::OPTION . '[' . $key . ']';

		switch ( $args['type'] ) {
			case 'select':
				printf( '<select id="%1$s" name="%2$s" class="casecraft-ai-setting">', esc_attr( $id ), esc_attr( $name ) );

				foreach ( (array) $args['options'] as $option_value => $option_label ) {
					printf(
						'<option value="%1$s"%2$s>%3$s</option>',
						esc_attr( (string) $option_value ),
						selected( (string) $value, (string) $option_value, false ),
						esc_html( (string) $option_label )
					);
				}

				echo '</select>';
				break;

			case 'number':
				printf(
					'<input type="number" id="%1$s" name="%2$s" value="%3$s" min="%4$s" max="%5$s" step="%6$s" class="small-text casecraft-ai-setting" />',
					esc_attr( $id ),
					esc_attr( $name ),
					esc_attr( (string) $value ),
					esc_attr( (string) $args['min'] ),
					esc_attr( (string) $args['max'] ),
					esc_attr( (string) $args['step'] )
				);

				if ( ! empty( $args['suffix'] ) ) {
					printf( ' <span class="description">%s</span>', esc_html( (string) $args['suffix'] ) );
				}
				break;

			case 'text':
				printf(
					'<input type="text" id="%1$s" name="%2$s" value="%3$s" class="regular-text casecraft-ai-setting" autocomplete="off" spellcheck="false" />',
					esc_attr( $id ),
					esc_attr( $name ),
					esc_attr( (string) $value )
				);
				break;

			case 'color':
				printf(
					'<input type="color" id="%1$s" name="%2$s" value="%3$s" class="casecraft-ai-setting casecraft-ai-setting--color" /> <code>%3$s</code>',
					esc_attr( $id ),
					esc_attr( $name ),
					esc_attr( (string) $value )
				);
				break;

			case 'checkbox':
				printf(
					'<label for="%1$s"><input type="checkbox" id="%1$s" name="%2$s" value="1"%3$s /> %4$s</label>',
					esc_attr( $id ),
					esc_attr( $name ),
					checked( (string) $value, '1', false ),
					esc_html( (string) ( $args['label'] ?? '' ) )
				);
				break;

			case 'checkbox_group':
				$current  = is_array( $value ) ? $value : array();
				$index    = 0;

				foreach ( (array) $args['options'] as $option_value => $option_label ) {
					$item_id = $id . '-' . $index;

					printf(
						'<label for="%1$s" class="casecraft-ai-setting-group-item"><input type="checkbox" id="%1$s" name="%2$s[]" value="%3$s"%4$s /> %5$s</label><br />',
						esc_attr( $item_id ),
						esc_attr( $name ),
						esc_attr( (string) $option_value ),
						checked( in_array( (string) $option_value, $current, true ), true, false ),
						esc_html( (string) $option_label )
					);

					++$index;
				}
				break;
		}

		if ( ! empty( $args['description'] ) ) {
			printf( '<p class="description">%s</p>', esc_html( (string) $args['description'] ) );
		}
	}

	/*
	|----------------------------------------------------------------------
	| Sanitization
	|----------------------------------------------------------------------
	*/

	/**
	 * Strict sanitizer invoked by the Settings API on save.
	 *
	 * Rebuilds the option from scratch: only known keys survive, every
	 * value is validated or replaced with a safe default. Returning a
	 * clean array (instead of mutating $input) also drops any smuggled
	 * keys.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $input Raw submitted values.
	 * @return array<string, mixed> Sanitized settings.
	 */
	public function sanitize( $input ): array {
		$input    = is_array( $input ) ? $input : array();
		$defaults = CaseCraft_AI_Activator::get_default_settings();
		$clean    = array();

		// Print output.
		$clean['output_dpi'] = in_array( (string) ( $input['output_dpi'] ?? '' ), array( '150', '300', '600' ), true )
			? (string) $input['output_dpi']
			: '300';

		$clean['preview_quality'] = (string) self::clamp_int( $input['preview_quality'] ?? null, 40, 100, (int) $defaults['preview_quality'] );

		// Uploads.
		$clean['max_upload_mb']       = (string) self::clamp_int( $input['max_upload_mb'] ?? null, 1, 64, (int) $defaults['max_upload_mb'] );
		$clean['max_image_dimension'] = (string) self::clamp_int( $input['max_image_dimension'] ?? null, 500, 12000, (int) $defaults['max_image_dimension'] );

		$submitted_types = isset( $input['allowed_upload_types'] ) && is_array( $input['allowed_upload_types'] )
			? array_map( 'sanitize_text_field', wp_unslash( $input['allowed_upload_types'] ) )
			: array();

		$valid_types = array_values( array_intersect( $submitted_types, array_keys( self::upload_type_options() ) ) );

		// At least one type is mandatory; JPEG is the enforced fallback.
		$clean['allowed_upload_types'] = array() !== $valid_types ? $valid_types : array( 'image/jpeg' );

		// Fonts.
		$clean['google_fonts_api_key'] = isset( $input['google_fonts_api_key'] )
			? sanitize_text_field( wp_unslash( $input['google_fonts_api_key'] ) )
			: '';

		// Designer behavior.
		$color = isset( $input['accent_color'] ) ? sanitize_hex_color( wp_unslash( $input['accent_color'] ) ) : null;

		$clean['accent_color']         = ( null !== $color && '' !== $color ) ? $color : (string) $defaults['accent_color'];
		$clean['allow_guest_designs']  = self::checkbox_value( $input, 'allow_guest_designs' );
		$clean['allow_save_for_later'] = self::checkbox_value( $input, 'allow_save_for_later' );

		// Performance.
		$clean['cache_catalog']     = self::checkbox_value( $input, 'cache_catalog' );
		$clean['catalog_cache_ttl'] = (string) self::clamp_int( $input['catalog_cache_ttl'] ?? null, 60, 86400, (int) $defaults['catalog_cache_ttl'] );

		// Data lifecycle.
		$clean['design_retention_days']    = (string) self::clamp_int( $input['design_retention_days'] ?? null, 0, 3650, (int) $defaults['design_retention_days'] );
		$clean['delete_data_on_uninstall'] = self::checkbox_value( $input, 'delete_data_on_uninstall' );

		return $clean;
	}

	/**
	 * Normalizes a checkbox to '1'/'0'.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input Submitted values.
	 * @param string               $key   Checkbox key.
	 */
	private static function checkbox_value( array $input, string $key ): string {
		return ! empty( $input[ $key ] ) ? '1' : '0';
	}

	/**
	 * Clamps a value to an integer range with a fallback.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $value   Raw value.
	 * @param int   $min     Minimum (inclusive).
	 * @param int   $max     Maximum (inclusive).
	 * @param int   $default Fallback for non-numeric input.
	 */
	private static function clamp_int( $value, int $min, int $max, int $default ): int {
		if ( ! is_numeric( $value ) ) {
			return $default;
		}

		return max( $min, min( $max, (int) $value ) );
	}

	/**
	 * Human labels for every upload MIME type the plugin can support.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, string> MIME type => label.
	 */
	public static function upload_type_options(): array {
		return array(
			'image/jpeg' => __( 'JPEG', 'casecraft-ai' ),
			'image/png'  => __( 'PNG', 'casecraft-ai' ),
			'image/webp' => __( 'WebP', 'casecraft-ai' ),
		);
	}

	/*
	|----------------------------------------------------------------------
	| Read access
	|----------------------------------------------------------------------
	*/

	/**
	 * All settings merged over defaults, cached per request.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed>
	 */
	public static function get_all(): array {
		if ( null === self::$cache ) {
			$raw = get_option( self::OPTION, array() );

			if ( ! is_array( $raw ) ) {
				$raw = array();
			}

			self::$cache = array_merge( CaseCraft_AI_Activator::get_default_settings(), $raw );
		}

		return self::$cache;
	}

	/**
	 * Reads one setting.
	 *
	 * @since 1.0.0
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default Fallback when the key is unknown.
	 * @return mixed
	 */
	public static function get( string $key, $default = null ) {
		$settings = self::get_all();

		return $settings[ $key ] ?? $default;
	}

	/**
	 * Drops the per-request cache (used after saves).
	 *
	 * @since 1.0.0
	 */
	public static function flush_cache(): void {
		self::$cache = null;
	}

	/**
	 * Safe subset of settings exposed to client-side scripts.
	 *
	 * Consumed by the designer bootstrap for wp_localize_script. Secrets
	 * (API keys) and admin-only toggles must never be added here.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed>
	 */
	public static function get_public_settings(): array {
		$settings = self::get_all();

		return array(
			'accentColor'         => (string) $settings['accent_color'],
			'outputDpi'           => (int) $settings['output_dpi'],
			'previewQuality'      => (int) $settings['preview_quality'],
			'maxUploadBytes'      => (int) $settings['max_upload_mb'] * 1024 * 1024,
			'maxImageDimension'   => (int) $settings['max_image_dimension'],
			'allowedUploadTypes'  => array_values( (array) $settings['allowed_upload_types'] ),
			'allowGuestDesigns'   => '1' === $settings['allow_guest_designs'],
			'allowSaveForLater'   => '1' === $settings['allow_save_for_later'],
		);
	}

	/*
	|----------------------------------------------------------------------
	| Update handling
	|----------------------------------------------------------------------
	*/

	/**
	 * Runs after the option has been saved.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $old_value Previous settings.
	 * @param mixed $value     New settings.
	 */
	public function on_settings_updated( $old_value, $value ): void {
		self::flush_cache();

		casecraft_ai()->log(
			sprintf( 'Plugin settings updated by user #%d.', get_current_user_id() )
		);

		/**
		 * Fires after CaseCraft AI settings have been saved.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, mixed> $value     Sanitized new settings.
		 * @param array<string, mixed> $old_value Previous settings.
		 */
		do_action( 'casecraft_ai_settings_updated', (array) $value, (array) $old_value );
	}
}
