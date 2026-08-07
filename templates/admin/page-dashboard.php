<?php
/**
 * CaseCraft AI — admin dashboard.
 *
 * Overview screen: catalog health, design activity, onboarding checklist
 * and quick actions. Reads are repository-backed (transient-cached), so
 * this page stays fast on busy stores.
 *
 * Rendered inside the menu's page chrome (CaseCraft_AI_Admin_Menu).
 *
 * Override: {theme}/casecraft-ai/admin/page-dashboard.php
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */

defined( 'ABSPATH' ) || exit;

$casecraft_brands_repo  = new CaseCraft_AI_Brand_Repository();
$casecraft_models_repo  = new CaseCraft_AI_Model_Repository();
$casecraft_mockups_repo = new CaseCraft_AI_Mockup_Repository();
$casecraft_designs_repo = new CaseCraft_AI_Design_Repository();

$casecraft_brands  = $casecraft_brands_repo->get_all();
$casecraft_models  = $casecraft_models_repo->get_all();
$casecraft_mockups = $casecraft_mockups_repo->get_all();
$casecraft_counts  = $casecraft_designs_repo->status_counts();

$casecraft_brands_enabled  = count( array_filter( $casecraft_brands, static fn ( array $b ): bool => 1 === (int) $b['is_enabled'] ) );
$casecraft_models_enabled  = count( array_filter( $casecraft_models, static fn ( array $m ): bool => 1 === (int) $m['is_enabled'] ) );
$casecraft_models_mockuped = count( array_filter( $casecraft_models, static fn ( array $m ): bool => (int) $m['mockup_id'] > 0 ) );

// True when at least one published product has the customizer enabled.
$casecraft_enabled_products = get_posts(
	array(
		'post_type'   => 'product',
		'post_status' => 'publish',
		'meta_key'    => '_casecraft_ai_enabled',
		'meta_value'  => 'yes',
		'fields'      => 'ids',
		'numberposts' => 1,
	)
);
$casecraft_has_enabled_product = count( $casecraft_enabled_products ) > 0;

$casecraft_admin_url  = self_admin_url( 'admin.php' );
$casecraft_screen_url = static function ( string $slug ) use ( $casecraft_admin_url ): string {
	return add_query_arg( 'page', $slug, $casecraft_admin_url );
};

$casecraft_checklist = array(
	array(
		'done' => count( $casecraft_brands ) > 0,
		'text' => __( 'Add at least one phone brand', 'casecraft-ai' ),
		'url'  => $casecraft_screen_url( 'casecraft-ai-brands' ),
	),
	array(
		'done' => count( $casecraft_models ) > 0,
		'text' => __( 'Add phone models for your brands', 'casecraft-ai' ),
		'url'  => $casecraft_screen_url( 'casecraft-ai-models' ),
	),
	array(
		'done' => count( $casecraft_mockups ) > 0,
		'text' => __( 'Upload a mockup with its printable area', 'casecraft-ai' ),
		'url'  => $casecraft_screen_url( 'casecraft-ai-mockups' ),
	),
	array(
		'done' => $casecraft_models_mockuped > 0,
		'text' => __( 'Assign mockups to your models', 'casecraft-ai' ),
		'url'  => $casecraft_screen_url( 'casecraft-ai-models' ),
	),
	array(
		'done' => $casecraft_has_enabled_product,
		'text' => __( 'Enable the customizer on a WooCommerce product', 'casecraft-ai' ),
		'url'  => self_admin_url( 'edit.php?post_type=product' ),
	),
);

$casecraft_all_done = count( array_filter( $casecraft_checklist, static fn ( array $step ): bool => $step['done'] ) ) === count( $casecraft_checklist );
?>

<!-- ============ Stat cards ============ -->
<div class="casecraft-ai-dashboard__stats">
	<a class="casecraft-ai-stat-card" href="<?php echo esc_url( $casecraft_screen_url( 'casecraft-ai-brands' ) ); ?>">
		<span class="casecraft-ai-stat-card__value"><?php echo esc_html( (string) count( $casecraft_brands ) ); ?></span>
		<span class="casecraft-ai-stat-card__label"><?php esc_html_e( 'Brands', 'casecraft-ai' ); ?></span>
		<span class="casecraft-ai-stat-card__sub">
			<?php
			echo esc_html(
				sprintf(
					/* translators: %d: number of enabled brands. */
					__( '%d enabled', 'casecraft-ai' ),
					$casecraft_brands_enabled
				)
			);
			?>
		</span>
	</a>

	<a class="casecraft-ai-stat-card" href="<?php echo esc_url( $casecraft_screen_url( 'casecraft-ai-models' ) ); ?>">
		<span class="casecraft-ai-stat-card__value"><?php echo esc_html( (string) count( $casecraft_models ) ); ?></span>
		<span class="casecraft-ai-stat-card__label"><?php esc_html_e( 'Models', 'casecraft-ai' ); ?></span>
		<span class="casecraft-ai-stat-card__sub">
			<?php
			echo esc_html(
				sprintf(
					/* translators: 1: enabled models, 2: models with mockups. */
					__( '%1$d enabled · %2$d with mockups', 'casecraft-ai' ),
					$casecraft_models_enabled,
					$casecraft_models_mockuped
				)
			);
			?>
		</span>
	</a>

	<a class="casecraft-ai-stat-card" href="<?php echo esc_url( $casecraft_screen_url( 'casecraft-ai-mockups' ) ); ?>">
		<span class="casecraft-ai-stat-card__value"><?php echo esc_html( (string) count( $casecraft_mockups ) ); ?></span>
		<span class="casecraft-ai-stat-card__label"><?php esc_html_e( 'Mockups', 'casecraft-ai' ); ?></span>
	</a>

	<a class="casecraft-ai-stat-card" href="<?php echo esc_url( $casecraft_screen_url( 'casecraft-ai-designs' ) ); ?>">
		<span class="casecraft-ai-stat-card__value"><?php echo esc_html( (string) array_sum( $casecraft_counts ) ); ?></span>
		<span class="casecraft-ai-stat-card__label"><?php esc_html_e( 'Designs', 'casecraft-ai' ); ?></span>
		<span class="casecraft-ai-stat-card__sub">
			<?php
			echo esc_html(
				sprintf(
					/* translators: 1: drafts, 2: saved, 3: ordered designs. */
					__( '%1$d drafts · %2$d saved · %3$d ordered', 'casecraft-ai' ),
					(int) $casecraft_counts['draft'],
					(int) $casecraft_counts['saved'],
					(int) $casecraft_counts['ordered']
				)
			);
			?>
		</span>
	</a>
</div>

<div class="casecraft-ai-dashboard__columns">

	<!-- ============ Onboarding checklist ============ -->
	<div class="casecraft-ai-dashboard__card">
		<h2><?php esc_html_e( 'Setup Checklist', 'casecraft-ai' ); ?></h2>

		<?php if ( $casecraft_all_done ) : ?>
			<p class="casecraft-ai-dashboard__ready">
				<?php esc_html_e( 'You’re all set — customers can start designing!', 'casecraft-ai' ); ?>
			</p>
		<?php endif; ?>

		<ul class="casecraft-ai-checklist">
			<?php foreach ( $casecraft_checklist as $casecraft_step ) : ?>
				<li class="casecraft-ai-checklist__item<?php echo $casecraft_step['done'] ? ' is-done' : ''; ?>">
					<span class="casecraft-ai-checklist__mark" aria-hidden="true">
						<?php if ( $casecraft_step['done'] ) : ?>
							<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="m4.5 12.5 5 5 10-11"></path></svg>
						<?php endif; ?>
					</span>
					<a href="<?php echo esc_url( $casecraft_step['url'] ); ?>"><?php echo esc_html( $casecraft_step['text'] ); ?></a>
				</li>
			<?php endforeach; ?>
		</ul>
	</div>

	<!-- ============ Quick actions ============ -->
	<div class="casecraft-ai-dashboard__card">
		<h2><?php esc_html_e( 'Quick Actions', 'casecraft-ai' ); ?></h2>

		<p class="casecraft-ai-dashboard__actions">
			<a class="button button-primary" href="<?php echo esc_url( $casecraft_screen_url( 'casecraft-ai-brands' ) . '&action=new' ); ?>">
				<?php esc_html_e( 'Add Brand', 'casecraft-ai' ); ?>
			</a>
			<a class="button button-primary" href="<?php echo esc_url( $casecraft_screen_url( 'casecraft-ai-models' ) . '&action=new' ); ?>">
				<?php esc_html_e( 'Add Model', 'casecraft-ai' ); ?>
			</a>
			<a class="button button-primary" href="<?php echo esc_url( $casecraft_screen_url( 'casecraft-ai-mockups' ) . '&action=new' ); ?>">
				<?php esc_html_e( 'Add Mockup', 'casecraft-ai' ); ?>
			</a>
			<a class="button" href="<?php echo esc_url( $casecraft_screen_url( 'casecraft-ai-settings' ) ); ?>">
				<?php esc_html_e( 'Settings', 'casecraft-ai' ); ?>
			</a>
		</p>

		<p class="casecraft-ai-dashboard__hint">
			<?php esc_html_e( 'Print output, upload limits, fonts and data retention are configured in Settings.', 'casecraft-ai' ); ?>
		</p>
	</div>
</div>
