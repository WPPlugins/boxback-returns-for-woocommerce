<?php
/**
 * Admin: the setup's finish screen.
 *
 * @package ReturnOS
 *
 * @var array  $checks       Graded environment checks.
 * @var string $queue_url    The returns queue.
 * @var string $settings_url The Settings tab.
 * @var string $page_url     The customer's "Start a return" page, or ''.
 * @var bool   $has_pro      Boxback Pro active.
 */

defined( 'ABSPATH' ) || exit;

$returnos_window  = (int) returnos_setting( 'window_days' );
$returnos_address = trim( (string) returnos_setting( 'return_address', '' ) );
$returnos_choices = array( __( 'Refund', 'boxback-returns-for-woocommerce' ) );

if ( 'yes' === returnos_setting( 'store_credit' ) ) {
	$returnos_choices[] = wc_coupons_enabled() ? __( 'Store credit', 'boxback-returns-for-woocommerce' ) : __( 'Store credit (needs coupons on)', 'boxback-returns-for-woocommerce' );
}

if ( $has_pro ) {
	$returnos_choices[] = __( 'Exchange (set up in Settings)', 'boxback-returns-for-woocommerce' );
}

$returnos_summary = array(
	__( 'Return window', 'boxback-returns-for-woocommerce' ) => $returnos_window
		/* translators: %s: number of days */
		? sprintf( _n( '%s day', '%s days', $returnos_window, 'boxback-returns-for-woocommerce' ), number_format_i18n( $returnos_window ) )
		: __( 'No limit', 'boxback-returns-for-woocommerce' ),
	__( 'Returns go to', 'boxback-returns-for-woocommerce' ) => '' !== $returnos_address
		? implode( ', ', array_filter( array_map( 'trim', preg_split( '/\R/', $returnos_address ) ) ) )
		: __( 'No address yet: add one in Settings', 'boxback-returns-for-woocommerce' ),
	__( 'Customers can ask for', 'boxback-returns-for-woocommerce' ) => implode( ', ', $returnos_choices ),
	__( 'New requests', 'boxback-returns-for-woocommerce' )  => 'yes' === returnos_setting( 'auto_approve' )
		? __( 'Approved automatically', 'boxback-returns-for-woocommerce' )
		: __( 'You review each one', 'boxback-returns-for-woocommerce' ),
	__( 'EU withdrawal button', 'boxback-returns-for-woocommerce' ) => ReturnOS_Withdrawal::enabled()
		? __( 'On', 'boxback-returns-for-woocommerce' )
		: __( 'Off', 'boxback-returns-for-woocommerce' ),
);

$returnos_check_icons = array(
	'ok'      => 'dashicons-yes-alt',
	'warning' => 'dashicons-warning',
	'error'   => 'dashicons-dismiss',
);

// The finish leads with anything that needs attention.
$returnos_attention = array_values(
	array_filter(
		$checks,
		static function ( $check ) {
			return 'ok' !== $check['level'];
		}
	)
);
?>
<div class="wrap returnos-wrap returnos-setup">
	<h1 class="screen-reader-text"><?php esc_html_e( 'Set up Boxback', 'boxback-returns-for-woocommerce' ); ?></h1>
	<hr class="wp-header-end" />

	<div class="returnos-setup__shell">
		<header class="returnos-setup__top">
			<a class="returnos-setup__brand" href="<?php echo esc_url( $queue_url ); ?>">
				<span class="returnos-setup__mark" aria-hidden="true">
					<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 14 4 9l5-5"/><path d="M4 9h10.5a5.5 5.5 0 0 1 0 11H11"/></svg>
				</span>
				<span><?php esc_html_e( 'Boxback', 'boxback-returns-for-woocommerce' ); ?></span>
			</a>
			<div class="returnos-setup__progress is-full" aria-hidden="true"><span class="returnos-setup__bar"></span></div>
		</header>

		<div class="returnos-setup__form">
			<section class="returnos-setup__step returnos-setup__finish is-current" aria-labelledby="returnos-setup-done">
				<span class="returnos-setup__hero returnos-setup__hero--done" aria-hidden="true">
					<svg viewBox="0 0 48 48" width="48" height="48" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><circle cx="24" cy="24" r="18"/><path class="returnos-setup__tick" d="m16 24.5 5.5 5.5L32.5 19"/></svg>
				</span>
				<h2 class="returnos-setup__title returnos-setup__title--hero" id="returnos-setup-done" tabindex="-1"><?php esc_html_e( 'You’re ready for returns', 'boxback-returns-for-woocommerce' ); ?></h2>
				<p class="returnos-setup__lead"><?php esc_html_e( 'Customers can start a return from My Account, or from the returns page without logging in. New requests show up under WooCommerce → Returns.', 'boxback-returns-for-woocommerce' ); ?></p>

				<dl class="returnos-setup__summary">
					<?php foreach ( $returnos_summary as $returnos_label => $returnos_value ) : ?>
						<div class="returnos-setup__summary-row">
							<dt><?php echo esc_html( $returnos_label ); ?></dt>
							<dd><?php echo esc_html( $returnos_value ); ?></dd>
						</div>
					<?php endforeach; ?>
				</dl>

				<?php if ( $returnos_attention ) : ?>
					<ul class="returnos-setup__checks">
						<?php foreach ( $returnos_attention as $returnos_check ) : ?>
							<?php $returnos_level = isset( $returnos_check_icons[ $returnos_check['level'] ] ) ? $returnos_check['level'] : 'warning'; ?>
							<li class="returnos-setup__check returnos-setup__check--<?php echo esc_attr( $returnos_level ); ?>">
								<span class="dashicons <?php echo esc_attr( $returnos_check_icons[ $returnos_level ] ); ?>" aria-hidden="true"></span>
								<span><strong><?php echo esc_html( $returnos_check['label'] ); ?>.</strong> <?php echo esc_html( $returnos_check['detail'] ); ?></span>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>

				<div class="returnos-setup__nav returnos-setup__nav--finish">
					<a class="returnos-setup__primary" href="<?php echo esc_url( $queue_url ); ?>"><?php esc_html_e( 'Go to Returns', 'boxback-returns-for-woocommerce' ); ?></a>
					<?php if ( $page_url ) : ?>
						<a class="returnos-setup__secondary" href="<?php echo esc_url( $page_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'See what customers see', 'boxback-returns-for-woocommerce' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'boxback-returns-for-woocommerce' ); ?></span></a>
					<?php endif; ?>
					<a class="returnos-setup__quiet" href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( 'All settings', 'boxback-returns-for-woocommerce' ); ?></a>
				</div>

				<?php if ( ! $has_pro ) : ?>
					<p class="returnos-setup__pro">
						<?php esc_html_e( 'Exchanges and bonus store credit come with Boxback Pro, a separate add-on.', 'boxback-returns-for-woocommerce' ); ?>
						<a href="<?php echo esc_url( 'https://tryboxback.com/pro' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Learn more', 'boxback-returns-for-woocommerce' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'boxback-returns-for-woocommerce' ); ?></span></a>
					</p>
				<?php endif; ?>
			</section>
		</div>
	</div>
</div>
