<?php
/**
 * The shopper's status page for one return.
 *
 * Shown on the "Start a return" page (?returnos_status={token}) and inside
 * My Account. Override by copying to yourtheme/boxback/myaccount/status.php
 *
 * @package ReturnOS
 *
 * @var object        $request            Request row.
 * @var WC_Order|null $order              Order, when it still exists.
 * @var string        $order_number       Order number to show.
 * @var string        $currency           Order currency.
 * @var string        $context            'page' or 'account'.
 * @var array         $road               Steps: key, label, state (done|current|todo). Empty when the request ended without an outcome.
 * @var string        $status_label       Current status, in words.
 * @var string        $status_note        One sentence on where it stands.
 * @var string        $resolution_label   What the shopper asked for.
 * @var array         $items              Lines being returned: name, qty.
 * @var array         $exchange           Replacement lines: name, qty.
 * @var string        $instructions       Merchant's instructions, while approved or received.
 * @var string        $return_address     Return address, while approved or received.
 * @var string        $label_url          Label download, or ''.
 * @var string        $refund_amount      Refund amount, or ''.
 * @var string        $credit_code        Store credit code once issued, or ''.
 * @var string        $credit_amount      Store credit amount, or ''.
 * @var string        $credit_note        ReturnOS_Credit::tax_note() for issued credit, or ''.
 * @var string        $pay_url            Payment link for an exchange upgrade, or ''.
 * @var string        $replacement_number Replacement order number, or ''.
 * @var string        $decision_note      Why it was rejected, or ''.
 * @var string        $cancel_form        Cancel form HTML (already escaped), or ''.
 * @var string        $back_url           Link back to the list, or ''.
 */

defined( 'ABSPATH' ) || exit;
?>
<section class="returnos-ui returnos-status returnos-status--<?php echo esc_attr( $request->status ); ?>">
	<header class="returnos-status__hero">
		<p class="returnos-status__eyebrow">
			<?php
			$returnos_html = ReturnOS_Account::bidi(
				/* translators: %s: RMA code */
				__( 'Return %s', 'boxback-returns-for-woocommerce' ),
				$request->rma_code
			);
			echo $returnos_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by ReturnOS_Account::bidi().
			?>
		</p>
		<h2 class="returnos-status__title"><?php echo esc_html( $status_label ); ?></h2>
		<?php if ( '' !== $status_note ) : ?>
			<p class="returnos-status__note"><?php echo esc_html( $status_note ); ?></p>
		<?php endif; ?>
		<p class="returnos-status__meta">
			<?php
			$returnos_html = ReturnOS_Account::bidi(
				/* translators: 1: order number, 2: what the shopper asked for (Refund, Store credit, Exchange) */
				__( 'Order #%1$s · %2$s', 'boxback-returns-for-woocommerce' ),
				$order_number,
				$resolution_label
			);
			echo $returnos_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by ReturnOS_Account::bidi().
			?>
		</p>
	</header>

	<?php if ( $road ) : ?>
		<?php
		// aria-current marks the stage the request is at; once complete, the last step.
		$returnos_reached = array_search( 'current', wp_list_pluck( $road, 'state' ), true );
		$returnos_reached = false === $returnos_reached ? count( $road ) - 1 : $returnos_reached;
		?>
		<ol class="returnos-road" aria-label="<?php esc_attr_e( 'Return progress', 'boxback-returns-for-woocommerce' ); ?>">
			<?php foreach ( $road as $returnos_index => $returnos_step ) : ?>
				<li class="returnos-road__step returnos-road__step--<?php echo esc_attr( $returnos_step['state'] ); ?>"<?php echo $returnos_index === $returnos_reached ? ' aria-current="step"' : ''; ?>>
					<span class="returnos-road__dot" aria-hidden="true"></span>
					<span class="returnos-road__label"><?php echo esc_html( $returnos_step['label'] ); ?></span>
				</li>
			<?php endforeach; ?>
		</ol>
	<?php endif; ?>

	<?php if ( '' !== $decision_note ) : ?>
		<div class="returnos-status__card returnos-status__why">
			<h3><?php esc_html_e( 'Why', 'boxback-returns-for-woocommerce' ); ?></h3>
			<?php echo wp_kses_post( wpautop( wptexturize( $decision_note ) ) ); ?>
		</div>
	<?php endif; ?>

	<?php if ( '' !== $pay_url ) : ?>
		<p class="returnos-status__action">
			<a class="button alt wp-element-button" href="<?php echo esc_url( $pay_url ); ?>"><?php esc_html_e( 'Pay and complete your exchange', 'boxback-returns-for-woocommerce' ); ?></a>
		</p>
	<?php endif; ?>

	<?php if ( '' !== $credit_code ) : ?>
		<div class="returnos-status__card returnos-status__credit">
			<h3><?php esc_html_e( 'Your store credit', 'boxback-returns-for-woocommerce' ); ?></h3>
			<?php if ( '' !== $credit_amount ) : ?>
				<p class="returnos-status__amount"><?php echo wp_kses_post( wc_price( $credit_amount, array( 'currency' => $currency ) ) ); ?></p>
				<?php if ( ! empty( $credit_note ) ) : ?>
					<p class="returnos-status__credit-note"><?php echo esc_html( $credit_note ); ?></p>
				<?php endif; ?>
			<?php endif; ?>
			<div class="returnos-coupon">
				<code class="returnos-coupon__code returnos-status__code returnos-ltr"><?php echo esc_html( $credit_code ); ?></code>
				<button type="button" class="returnos-copy" data-returnos-copy="<?php echo esc_attr( $credit_code ); ?>" data-returnos-copied="<?php esc_attr_e( 'Copied', 'boxback-returns-for-woocommerce' ); ?>" hidden><?php esc_html_e( 'Copy', 'boxback-returns-for-woocommerce' ); ?></button>
			</div>
			<p class="returnos-status__hint"><?php esc_html_e( 'Enter this code at checkout. It works once, with the email address on your order.', 'boxback-returns-for-woocommerce' ); ?></p>
		</div>
	<?php endif; ?>

	<?php if ( '' !== $label_url || '' !== $instructions || '' !== $return_address ) : ?>
		<div class="returnos-status__card returnos-status__send">
			<h3><?php esc_html_e( 'How to send it back', 'boxback-returns-for-woocommerce' ); ?></h3>

			<?php if ( '' !== $label_url ) : ?>
				<a class="returnos-download" href="<?php echo esc_url( $label_url ); ?>">
					<span class="returnos-download__icon" aria-hidden="true">
						<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" focusable="false"><path d="M14 3.5H7a1.5 1.5 0 0 0-1.5 1.5v14A1.5 1.5 0 0 0 7 20.5h10a1.5 1.5 0 0 0 1.5-1.5V8z"/><path d="M14 3.5V8h4.5M12 11v6M9.5 14.5 12 17l2.5-2.5"/></svg>
					</span>
					<span class="returnos-download__text"><?php esc_html_e( 'Download your return label', 'boxback-returns-for-woocommerce' ); ?></span>
					<span class="returnos-chevron returnos-chevron--forward" aria-hidden="true"></span>
				</a>
			<?php endif; ?>

			<?php if ( '' !== $instructions ) : ?>
				<div class="returnos-status__instructions"><?php echo wp_kses_post( wpautop( wptexturize( $instructions ) ) ); ?></div>
			<?php endif; ?>

			<?php if ( '' !== $return_address ) : ?>
				<h4><?php esc_html_e( 'Return address', 'boxback-returns-for-woocommerce' ); ?></h4>
				<address><?php echo wp_kses_post( nl2br( esc_html( $return_address ) ) ); ?></address>
			<?php endif; ?>
		</div>
	<?php endif; ?>

	<div class="returnos-status__card returnos-status__lines">
		<h3><?php esc_html_e( 'Items', 'boxback-returns-for-woocommerce' ); ?></h3>
		<ul class="returnos-status__items">
			<?php foreach ( $items as $returnos_item ) : ?>
				<li>
					<span class="returnos-status__name"><?php echo ReturnOS_Status::item_name_html( isset( $returnos_item['name'] ) ? $returnos_item['name'] : '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by ReturnOS_Status::item_name_html(). ?></span>
					<bdi class="returnos-status__qty"><?php echo esc_html( '× ' . ( isset( $returnos_item['qty'] ) ? (int) $returnos_item['qty'] : 1 ) ); ?></bdi>
				</li>
			<?php endforeach; ?>
		</ul>

		<?php if ( $exchange ) : ?>
			<h4><?php esc_html_e( 'In exchange for', 'boxback-returns-for-woocommerce' ); ?></h4>
			<ul class="returnos-status__items">
				<?php foreach ( $exchange as $returnos_line ) : ?>
					<li>
						<span class="returnos-status__name"><?php echo ReturnOS_Status::item_name_html( $returnos_line['name'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by ReturnOS_Status::item_name_html(). ?></span>
						<bdi class="returnos-status__qty"><?php echo esc_html( '× ' . (int) $returnos_line['qty'] ); ?></bdi>
					</li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>

		<?php
		/**
		 * Under the items on the status page: room for what an option adds
		 * (an exchange's coupon, deduction and refunded items).
		 *
		 * @param object $request  Request row.
		 * @param string $currency Order currency.
		 */
		do_action( 'returnos_status_page_after_items', $request, $currency );
		?>

		<?php if ( '' !== $refund_amount ) : ?>
			<p class="returnos-status__row">
				<span class="returnos-status__row-label"><?php esc_html_e( 'Refund amount:', 'boxback-returns-for-woocommerce' ); ?></span>
				<span class="returnos-status__row-value"><?php echo wp_kses_post( wc_price( $refund_amount, array( 'currency' => $currency ) ) ); ?></span>
			</p>
		<?php endif; ?>

		<?php if ( '' !== $replacement_number ) : ?>
			<p class="returnos-status__row">
				<span class="returnos-status__row-label"><?php esc_html_e( 'Replacement order:', 'boxback-returns-for-woocommerce' ); ?></span>
				<bdi class="returnos-status__row-value"><?php echo esc_html( '#' . $replacement_number ); ?></bdi>
			</p>
		<?php endif; ?>
	</div>

	<?php if ( '' !== $cancel_form || '' !== $back_url ) : ?>
		<div class="returnos-status__footer">
			<?php if ( '' !== $back_url ) : ?>
				<a class="returnos-status__back" href="<?php echo esc_url( $back_url ); ?>">
					<span class="returnos-chevron" aria-hidden="true"></span>
					<?php esc_html_e( 'All your returns', 'boxback-returns-for-woocommerce' ); ?>
				</a>
			<?php endif; ?>
			<?php echo $cancel_form; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built and escaped by ReturnOS_Status::cancel_form(). ?>
		</div>
	<?php endif; ?>
</section>
