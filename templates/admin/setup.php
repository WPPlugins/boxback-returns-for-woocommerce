<?php
/**
 * Admin: the first-run setup, one question per screen.
 *
 * Without JavaScript every step shows, one under another, as a single form.
 *
 * @package ReturnOS
 *
 * @var int       $window       Return window in days, 0 for no limit.
 * @var int[]     $windows      Preset windows.
 * @var string    $address      Return address, prefilled.
 * @var bool      $prefilled    Whether the address came from the store's own.
 * @var bool      $store_credit Store credit offered.
 * @var bool      $allow_photo  Photo uploads allowed.
 * @var bool      $auto_approve Requests approved on arrival.
 * @var int[]     $excluded     Excluded category IDs.
 * @var WP_Term[] $categories   Product categories.
 * @var bool      $withdrawal   EU withdrawal button on.
 * @var bool      $in_eu        Store based in the EU.
 * @var bool      $core_withdrawal WooCommerce's own withdrawal form is on.
 * @var bool      $coupons_on   WooCommerce coupons enabled.
 * @var bool      $has_pro      Boxback Pro active.
 * @var string    $exchange_url Where Boxback Pro's exchange settings are.
 * @var string    $queue_url    The returns queue.
 * @var string    $save_action  Save action.
 * @var string    $skip_action  Skip action.
 * @var bool      $first_time   Setup still pending.
 */

defined( 'ABSPATH' ) || exit;

$returnos_custom = ! in_array( (int) $window, array_map( 'intval', $windows ), true );
$returnos_steps  = $categories ? 6 : 5;
$returnos_n      = 0;

/**
 * The step header: counter, title and lead.
 *
 * @param string $id    Heading ID.
 * @param string $title Question.
 * @param string $lead  One line under it.
 */
$returnos_heading = static function ( $id, $title, $lead ) {
	printf(
		'<h2 class="returnos-setup__title" id="%1$s" tabindex="-1">%2$s</h2><p class="returnos-setup__lead">%3$s</p>',
		esc_attr( $id ),
		esc_html( $title ),
		esc_html( $lead )
	);
};

/**
 * The Back / Continue row.
 *
 * @param bool $last Whether this is the last question.
 */
$returnos_nav = static function ( $last = false ) {
	echo '<div class="returnos-setup__nav">';
	echo '<button type="button" class="returnos-setup__back" data-returnos-back><span class="returnos-chevron" aria-hidden="true"></span> ' . esc_html__( 'Back', 'boxback-returns-for-woocommerce' ) . '</button>';

	if ( $last ) {
		echo '<button type="submit" class="returnos-setup__primary">' . esc_html__( 'Finish setup', 'boxback-returns-for-woocommerce' ) . '</button>';
	} else {
		echo '<button type="button" class="returnos-setup__primary" data-returnos-next>' . esc_html__( 'Continue', 'boxback-returns-for-woocommerce' ) . ' <span class="returnos-chevron returnos-chevron--forward" aria-hidden="true"></span></button>';
	}

	echo '</div>';
};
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
			<div class="returnos-setup__progress" aria-hidden="true"><span class="returnos-setup__bar"></span></div>
			<p class="returnos-setup__count" aria-live="polite" data-returnos-count></p>
		</header>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="returnos-setup__form" data-returnos-steps="<?php echo (int) $returnos_steps; ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( $save_action ); ?>" />
			<?php wp_nonce_field( $save_action ); ?>

			<?php // Welcome. ?>
			<section class="returnos-setup__step returnos-setup__step--welcome is-current" data-returnos-step="0" aria-labelledby="returnos-setup-welcome">
				<span class="returnos-setup__hero" aria-hidden="true">
					<svg viewBox="0 0 48 48" width="48" height="48" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M8 16 24 8l16 8v16l-16 8-16-8z"/><path d="m8 16 16 8 16-8"/><path d="M24 24v16"/><path d="m16 12 16 8"/></svg>
				</span>
				<h2 class="returnos-setup__title returnos-setup__title--hero" id="returnos-setup-welcome" tabindex="-1">
					<?php echo $first_time ? esc_html__( 'Let’s set up returns', 'boxback-returns-for-woocommerce' ) : esc_html__( 'Run the setup again', 'boxback-returns-for-woocommerce' ); ?>
				</h2>
				<p class="returnos-setup__lead">
					<?php echo esc_html( sprintf( /* translators: %d: number of questions */ _n( '%d quick question so customers get a clear return policy and the right emails. About two minutes, and you can change any answer later in Settings.', '%d quick questions so customers get a clear return policy and the right emails. About two minutes, and you can change any answer later in Settings.', $returnos_steps, 'boxback-returns-for-woocommerce' ), $returnos_steps ) ); ?>
				</p>
				<div class="returnos-setup__nav returnos-setup__nav--welcome">
					<button type="button" class="returnos-setup__primary" data-returnos-next><?php esc_html_e( 'Get started', 'boxback-returns-for-woocommerce' ); ?> <span class="returnos-chevron returnos-chevron--forward" aria-hidden="true"></span></button>
					<button type="submit" form="returnos-setup-skip" class="returnos-setup__quiet"><?php esc_html_e( 'Skip and keep the defaults', 'boxback-returns-for-woocommerce' ); ?></button>
				</div>
			</section>

			<?php // 1. Return window. ?>
			<section class="returnos-setup__step" data-returnos-step="<?php echo (int) ++$returnos_n; ?>" aria-labelledby="returnos-setup-window">
				<input type="hidden" name="returnos_setup[asked][]" value="window_days" />
				<fieldset class="returnos-setup__fieldset">
					<legend class="screen-reader-text"><?php esc_html_e( 'Return window', 'boxback-returns-for-woocommerce' ); ?></legend>
					<?php $returnos_heading( 'returnos-setup-window', __( 'How long do customers have to return an item?', 'boxback-returns-for-woocommerce' ), __( 'Counted from the day the order is completed, or from the order date while it is still processing.', 'boxback-returns-for-woocommerce' ) ); ?>

					<div class="returnos-setup__chips">
						<?php foreach ( $windows as $returnos_days ) : ?>
							<label class="returnos-setup__chip">
								<input type="radio" name="returnos_setup[window_days]" value="<?php echo (int) $returnos_days; ?>" <?php checked( ! $returnos_custom && (int) $window === (int) $returnos_days ); ?> />
								<span class="returnos-setup__chip-face">
									<?php if ( 0 === (int) $returnos_days ) : ?>
										<?php esc_html_e( 'No limit', 'boxback-returns-for-woocommerce' ); ?>
									<?php else : ?>
										<?php echo esc_html( sprintf( /* translators: %s: number of days */ _n( '%s day', '%s days', $returnos_days, 'boxback-returns-for-woocommerce' ), number_format_i18n( $returnos_days ) ) ); ?>
									<?php endif; ?>
									<?php if ( 30 === (int) $returnos_days ) : ?>
										<span class="returnos-setup__tag"><?php esc_html_e( 'Most common', 'boxback-returns-for-woocommerce' ); ?></span>
									<?php endif; ?>
								</span>
							</label>
						<?php endforeach; ?>
						<label class="returnos-setup__chip">
							<input type="radio" name="returnos_setup[window_days]" value="custom" data-returnos-reveals="returnos-setup-custom" <?php checked( $returnos_custom ); ?> />
							<span class="returnos-setup__chip-face"><?php esc_html_e( 'Other', 'boxback-returns-for-woocommerce' ); ?></span>
						</label>
					</div>

					<p class="returnos-setup__inline" id="returnos-setup-custom" data-returnos-revealed>
						<label for="returnos-setup-custom-days"><?php esc_html_e( 'Number of days', 'boxback-returns-for-woocommerce' ); ?></label>
						<input type="number" min="1" max="3650" inputmode="numeric" id="returnos-setup-custom-days" name="returnos_setup[window_days_custom]" value="<?php echo $returnos_custom ? (int) $window : ''; ?>" />
					</p>

					<?php if ( $in_eu ) : ?>
						<p class="returnos-setup__hint">
							<?php esc_html_e( 'Your store is in the EU, where customers can withdraw from an online purchase within 14 days by law.', 'boxback-returns-for-woocommerce' ); ?>
						</p>
					<?php endif; ?>
				</fieldset>
				<?php $returnos_nav(); ?>
			</section>

			<?php // 2. Return address. ?>
			<section class="returnos-setup__step" data-returnos-step="<?php echo (int) ++$returnos_n; ?>" aria-labelledby="returnos-setup-address">
				<input type="hidden" name="returnos_setup[asked][]" value="return_address" />
				<?php $returnos_heading( 'returnos-setup-address', __( 'Where should customers send returns?', 'boxback-returns-for-woocommerce' ), __( 'This goes in the email a customer gets once their return is approved.', 'boxback-returns-for-woocommerce' ) ); ?>
				<label class="screen-reader-text" for="returnos-setup-address-field"><?php esc_html_e( 'Return address', 'boxback-returns-for-woocommerce' ); ?></label>
				<textarea id="returnos-setup-address-field" class="returnos-setup__textarea" name="returnos_setup[return_address]" rows="5" placeholder="<?php esc_attr_e( "Your business name\nStreet and number\nCity, postcode\nCountry", 'boxback-returns-for-woocommerce' ); ?>"><?php echo esc_textarea( $address ); ?></textarea>
				<?php if ( $prefilled && '' !== $address ) : ?>
					<p class="returnos-setup__hint"><?php esc_html_e( 'Filled in from your store address. Change it if returns go to a warehouse or another location.', 'boxback-returns-for-woocommerce' ); ?></p>
				<?php endif; ?>
				<?php $returnos_nav(); ?>
			</section>

			<?php // 3. What customers can choose. ?>
			<section class="returnos-setup__step" data-returnos-step="<?php echo (int) ++$returnos_n; ?>" aria-labelledby="returnos-setup-choices">
				<input type="hidden" name="returnos_setup[asked][]" value="store_credit" />
				<input type="hidden" name="returnos_setup[asked][]" value="allow_photo" />
				<?php $returnos_heading( 'returnos-setup-choices', __( 'What can customers ask for?', 'boxback-returns-for-woocommerce' ), __( 'They pick one of these when they start a return.', 'boxback-returns-for-woocommerce' ) ); ?>

				<div class="returnos-setup__options">
					<div class="returnos-setup__option is-fixed">
						<span class="returnos-setup__option-icon" aria-hidden="true">
							<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="6" width="18" height="12" rx="2"/><circle cx="12" cy="12" r="2.5"/></svg>
						</span>
						<span class="returnos-setup__option-text">
							<strong><?php esc_html_e( 'A refund', 'boxback-returns-for-woocommerce' ); ?></strong>
							<span><?php esc_html_e( 'Back to the card or account they paid with, automatically where the payment method supports it.', 'boxback-returns-for-woocommerce' ); ?></span>
						</span>
						<span class="returnos-setup__tag returnos-setup__tag--quiet"><?php esc_html_e( 'Always on', 'boxback-returns-for-woocommerce' ); ?></span>
					</div>

					<label class="returnos-setup__option">
						<span class="returnos-setup__option-icon" aria-hidden="true">
							<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M20 12v8H4v-8"/><path d="M2 7h20v5H2z"/><path d="M12 20V7"/><path d="M12 7H7.5a2.5 2.5 0 1 1 0-5C11 2 12 7 12 7z"/><path d="M12 7h4.5a2.5 2.5 0 1 0 0-5C13 2 12 7 12 7z"/></svg>
						</span>
						<span class="returnos-setup__option-text">
							<strong><?php esc_html_e( 'Store credit', 'boxback-returns-for-woocommerce' ); ?></strong>
							<span><?php esc_html_e( 'A one-use coupon for the full amount. The money stays in your store.', 'boxback-returns-for-woocommerce' ); ?></span>
						</span>
						<input type="checkbox" role="switch" class="returnos-setup__switch" name="returnos_setup[store_credit]" value="yes" data-returnos-reveals="returnos-setup-coupons" <?php checked( $store_credit ); ?> />
					</label>

					<?php if ( ! $coupons_on ) : ?>
						<p class="returnos-setup__inline returnos-setup__inline--note" id="returnos-setup-coupons" data-returnos-revealed>
							<label>
								<input type="checkbox" name="returnos_setup[enable_coupons]" value="yes" checked />
								<?php esc_html_e( 'Coupons are off in WooCommerce. Turn them on so store credit works.', 'boxback-returns-for-woocommerce' ); ?>
							</label>
						</p>
					<?php endif; ?>

					<?php if ( $has_pro ) : ?>
						<?php // Boxback Pro is active: its exchanges are set up in Settings. ?>
						<div class="returnos-setup__option">
							<span class="returnos-setup__option-icon" aria-hidden="true">
								<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m17 2 4 4-4 4"/><path d="M3 11v-1a4 4 0 0 1 4-4h14"/><path d="m7 22-4-4 4-4"/><path d="M21 13v1a4 4 0 0 1-4 4H3"/></svg>
							</span>
							<span class="returnos-setup__option-text">
								<strong><?php esc_html_e( 'An exchange', 'boxback-returns-for-woocommerce' ); ?></strong>
								<span>
									<?php esc_html_e( 'Another size, color or product. Set it up in Settings when you are done here.', 'boxback-returns-for-woocommerce' ); ?>
									<a href="<?php echo esc_url( $exchange_url ); ?>"><?php esc_html_e( 'Exchange settings', 'boxback-returns-for-woocommerce' ); ?></a>
								</span>
							</span>
						</div>
					<?php endif; ?>
				</div>

				<label class="returnos-setup__row">
					<input type="checkbox" role="switch" class="returnos-setup__switch" name="returnos_setup[allow_photo]" value="yes" <?php checked( $allow_photo ); ?> />
					<span><?php esc_html_e( 'Let customers add a photo, for damaged or wrong items', 'boxback-returns-for-woocommerce' ); ?></span>
				</label>
				<?php $returnos_nav(); ?>
			</section>

			<?php // 4. Handling. ?>
			<section class="returnos-setup__step" data-returnos-step="<?php echo (int) ++$returnos_n; ?>" aria-labelledby="returnos-setup-handling">
				<input type="hidden" name="returnos_setup[asked][]" value="auto_approve" />
				<fieldset class="returnos-setup__fieldset">
					<legend class="screen-reader-text"><?php esc_html_e( 'New requests', 'boxback-returns-for-woocommerce' ); ?></legend>
					<?php $returnos_heading( 'returnos-setup-handling', __( 'What happens when a request comes in?', 'boxback-returns-for-woocommerce' ), __( 'Either way, no money moves until you say so.', 'boxback-returns-for-woocommerce' ) ); ?>

					<div class="returnos-setup__cards">
						<label class="returnos-setup__card">
							<input type="radio" name="returnos_setup[auto_approve]" value="no" <?php checked( ! $auto_approve ); ?> />
							<span class="returnos-setup__card-face">
								<strong><?php esc_html_e( 'I review each one', 'boxback-returns-for-woocommerce' ); ?></strong>
								<span><?php esc_html_e( 'You approve or decline every request. Good while you get to know your returns.', 'boxback-returns-for-woocommerce' ); ?></span>
							</span>
						</label>
						<label class="returnos-setup__card">
							<input type="radio" name="returnos_setup[auto_approve]" value="yes" <?php checked( $auto_approve ); ?> />
							<span class="returnos-setup__card-face">
								<strong><?php esc_html_e( 'Approve automatically', 'boxback-returns-for-woocommerce' ); ?></strong>
								<span><?php esc_html_e( 'Customers get the return instructions right away. You still pay out once the parcel is back.', 'boxback-returns-for-woocommerce' ); ?></span>
							</span>
						</label>
					</div>
				</fieldset>
				<?php $returnos_nav(); ?>
			</section>

			<?php if ( $categories ) : ?>
				<?php // 5. Excluded categories. ?>
				<section class="returnos-setup__step" data-returnos-step="<?php echo (int) ++$returnos_n; ?>" aria-labelledby="returnos-setup-categories">
					<input type="hidden" name="returnos_setup[asked][]" value="excluded_categories" />
					<fieldset class="returnos-setup__fieldset">
						<legend class="screen-reader-text"><?php esc_html_e( 'Excluded categories', 'boxback-returns-for-woocommerce' ); ?></legend>
						<?php $returnos_heading( 'returnos-setup-categories', __( 'Is anything not returnable?', 'boxback-returns-for-woocommerce' ), __( 'Pick the categories customers cannot return, such as underwear, gift cards or made-to-order items. Leave all clear if everything can come back.', 'boxback-returns-for-woocommerce' ) ); ?>

						<?php if ( count( $categories ) > 12 ) : ?>
							<p class="returnos-setup__filter">
								<label class="screen-reader-text" for="returnos-setup-filter"><?php esc_html_e( 'Filter categories', 'boxback-returns-for-woocommerce' ); ?></label>
								<input type="search" id="returnos-setup-filter" placeholder="<?php esc_attr_e( 'Filter categories', 'boxback-returns-for-woocommerce' ); ?>" data-returnos-filter />
							</p>
						<?php endif; ?>

						<div class="returnos-setup__chips returnos-setup__chips--wrap" data-returnos-filtered>
							<?php foreach ( $categories as $returnos_term ) : ?>
								<label class="returnos-setup__chip returnos-setup__chip--check">
									<input type="checkbox" name="returnos_setup[excluded_categories][]" value="<?php echo (int) $returnos_term->term_id; ?>" <?php checked( in_array( (int) $returnos_term->term_id, $excluded, true ) ); ?> />
									<span class="returnos-setup__chip-face"><?php echo esc_html( $returnos_term->name ); ?></span>
								</label>
							<?php endforeach; ?>
						</div>
					</fieldset>
					<?php $returnos_nav(); ?>
				</section>
			<?php endif; ?>

			<?php // Last. EU withdrawal. ?>
			<section class="returnos-setup__step" data-returnos-step="<?php echo (int) ++$returnos_n; ?>" aria-labelledby="returnos-setup-eu">
				<input type="hidden" name="returnos_setup[asked][]" value="withdrawal" />
				<fieldset class="returnos-setup__fieldset">
					<legend class="screen-reader-text"><?php esc_html_e( 'EU customers', 'boxback-returns-for-woocommerce' ); ?></legend>
					<?php $returnos_heading( 'returnos-setup-eu', __( 'Do you sell to customers in the EU?', 'boxback-returns-for-woocommerce' ), __( 'Since 19 June 2026, EU law requires a “Withdraw from contract” button on every online store that sells there.', 'boxback-returns-for-woocommerce' ) ); ?>

					<div class="returnos-setup__cards">
						<label class="returnos-setup__card">
							<input type="radio" name="returnos_setup[withdrawal]" value="yes" <?php checked( $withdrawal ); ?> />
							<span class="returnos-setup__card-face">
								<strong><?php esc_html_e( 'Yes, add the button', 'boxback-returns-for-woocommerce' ); ?></strong>
								<span><?php esc_html_e( 'Shown on every page, in order emails and on orders. Customers get an emailed confirmation.', 'boxback-returns-for-woocommerce' ); ?></span>
							</span>
						</label>
						<label class="returnos-setup__card">
							<input type="radio" name="returnos_setup[withdrawal]" value="no" <?php checked( ! $withdrawal ); ?> />
							<span class="returnos-setup__card-face">
								<strong><?php esc_html_e( 'No, not in the EU', 'boxback-returns-for-woocommerce' ); ?></strong>
								<span><?php esc_html_e( 'You can turn it on later in Settings.', 'boxback-returns-for-woocommerce' ); ?></span>
							</span>
						</label>
					</div>
					<?php if ( $core_withdrawal ) : ?>
						<p class="returnos-setup__hint"><?php esc_html_e( 'WooCommerce’s own withdrawal form is on, so it handles withdrawals and Boxback leaves its button off. Turn that form off in WooCommerce to use this one.', 'boxback-returns-for-woocommerce' ); ?></p>
					<?php endif; ?>
				</fieldset>
				<?php $returnos_nav( true ); ?>
			</section>
		</form>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="returnos-setup-skip" class="returnos-setup__skip">
			<input type="hidden" name="action" value="<?php echo esc_attr( $skip_action ); ?>" />
			<?php // Not wp_nonce_field(): its id would repeat the main form's. ?>
			<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( $skip_action ) ); ?>" />
		</form>
	</div>
</div>
