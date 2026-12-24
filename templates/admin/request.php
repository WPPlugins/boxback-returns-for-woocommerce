<?php
/**
 * Admin: one return request, with the decision forms and its timeline.
 *
 * Layout: a header card, then a two-column grid. The main column holds the
 * money, any alerts and the one action card for the current status; the side
 * column holds who asked, the facts and the timeline. Every form posts exactly
 * what it always has.
 *
 * @package ReturnOS
 *
 * @var object               $request       Request row.
 * @var WC_Order             $order         Order.
 * @var array                $calc          Refund calculation without shipping.
 * @var string               $shipping      Refundable shipping amount.
 * @var string               $ship_total    Refund total including shipping.
 * @var WC_Order_Refund|null $existing      Refund already created for this request.
 * @var bool                 $api_capable   Whether the gateway can refund automatically.
 * @var string               $gateway       Gateway title.
 * @var WC_Order_Refund[]    $outside       Refunds made outside Boxback that block payouts.
 * @var object[]             $events        Timeline events, oldest first.
 * @var string               $label_url     Signed download link for the return label, or ''.
 * @var WC_Order|null        $replacement   Replacement order of an exchange, once created.
 * @var bool                 $handler_ready Whether this resolution can be paid out here.
 * @var string               $capped        What WooCommerce can still refund, when it capped the quote; else ''.
 * @var string               $most_shipping The most that can be paid with shipping ticked.
 */

defined( 'ABSPATH' ) || exit;

/*
 * Also in scope: $default_pay and $default_ship (string|null), an add-on's
 * proposed payout without and with shipping, or null for the full amount.
 */

$returnos_currency   = array( 'currency' => $order->get_currency() );
$returnos_resolution = in_array( $request->resolution, ReturnOS_Request::RESOLUTIONS, true ) ? $request->resolution : 'refund';
$returnos_blocked    = ! empty( $outside );
$returnos_amount     = wp_strip_all_tags( wc_price( $calc['amount'], $returnos_currency ) );
$returnos_credit     = wp_strip_all_tags( wc_price( ReturnOS_Credit::amount( $calc, $request ), $returnos_currency ) );
$returnos_nothing    = (float) $calc['amount'] <= 0;
$returnos_can_pay    = $handler_ready && ! $returnos_blocked && ! $returnos_nothing;
$returnos_paid_value = ReturnOS_Figures::amount( $request );
$returnos_post_url   = admin_url( 'admin-post.php' );
$returnos_open       = in_array( $request->status, array( 'pending', 'approved', 'received' ), true );
$returnos_datetime   = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );

$returnos_resolution_labels = array(
	'refund'       => __( 'Refund', 'boxback-returns-for-woocommerce' ),
	'store_credit' => __( 'Store credit', 'boxback-returns-for-woocommerce' ),
	'exchange'     => __( 'Exchange', 'boxback-returns-for-woocommerce' ),
);

$returnos_pay_labels = array(
	/* translators: %s: refund amount */
	'refund'       => sprintf( __( 'Refund %s', 'boxback-returns-for-woocommerce' ), $returnos_amount ),
	/* translators: %s: store credit amount */
	'store_credit' => sprintf( __( 'Issue store credit %s', 'boxback-returns-for-woocommerce' ), $returnos_credit ),
	'exchange'     => __( 'Create replacement order', 'boxback-returns-for-woocommerce' ),
);

$returnos_pay_now_labels = array(
	'refund'       => __( 'Record the refund now', 'boxback-returns-for-woocommerce' ),
	'store_credit' => __( 'Issue the store credit now', 'boxback-returns-for-woocommerce' ),
	'exchange'     => __( 'Create the replacement order now', 'boxback-returns-for-woocommerce' ),
);

// Unique ids: several forms share this page, and submit_button() would name them all "submit".
$returnos_pay_attrs = array( 'id' => 'returnos-pay-submit' );

if ( ! $returnos_can_pay ) {
	$returnos_pay_attrs['disabled'] = 'disabled';
}

// Refunds and store credit can be paid for less than the quote, never more.
$returnos_lowerable = in_array( $returnos_resolution, ReturnOS_Payout::LOWERABLE, true );
$returnos_most      = ReturnOS_Payout::most( $returnos_resolution, $calc, $request );
$returnos_step      = wc_format_decimal( pow( 10, -wc_get_price_decimals() ), wc_get_price_decimals() );
$returnos_capped    = isset( $capped ) ? (string) $capped : '';

$returnos_most_shipping = isset( $most_shipping ) ? (string) $most_shipping : $returnos_most;

// What the amount box starts at: an add-on's proposal, else everything.
$returnos_prefill          = isset( $default_pay ) && null !== $default_pay ? (string) $default_pay : $returnos_most;
$returnos_prefill_shipping = isset( $default_ship ) && null !== $default_ship ? (string) $default_ship : $returnos_most_shipping;

$returnos_plain_labels = array(
	'refund'       => __( 'Refund', 'boxback-returns-for-woocommerce' ),
	'store_credit' => __( 'Issue store credit', 'boxback-returns-for-woocommerce' ),
);

// The customer, for the side card.
$returnos_name     = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
$returnos_initials = '';

foreach ( preg_split( '/[\s@._-]+/u', '' !== $returnos_name ? $returnos_name : (string) $request->customer_email, -1, PREG_SPLIT_NO_EMPTY ) as $returnos_part ) {
	$returnos_initials .= mb_substr( $returnos_part, 0, 1 );

	if ( mb_strlen( $returnos_initials ) >= 2 ) {
		break;
	}
}

$returnos_filed = strtotime( $request->created_at . ' UTC' );

// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only message code.
$returnos_notice = isset( $_GET['returnos_notice'] ) ? sanitize_key( wp_unslash( $_GET['returnos_notice'] ) ) : '';

if ( $returnos_notice ) {
	list( $returnos_class, $returnos_message ) = ReturnOS_Admin::notice_text( $returnos_notice );

	if ( $returnos_message ) {
		printf(
			'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
			esc_attr( $returnos_class ),
			esc_html( $returnos_message )
		);
	}
}
?>

<a class="returnos-back" href="<?php echo esc_url( ReturnOS_Admin::tab_url() ); ?>"><span class="returnos-chevron" aria-hidden="true"></span> <?php esc_html_e( 'Back to all returns', 'boxback-returns-for-woocommerce' ); ?></a>

<section class="returnos-card returnos-head">
	<div class="returnos-head__row">
		<h2 class="returnos-head__code"><bdi><?php echo esc_html( $request->rma_code ); ?></bdi></h2>
		<span class="returnos-badge returnos-badge--<?php echo esc_attr( $request->status ); ?>"><?php echo esc_html( returnos_status_label( $request->status ) ); ?></span>
		<span class="returnos-badge returnos-badge--resolution"><?php echo esc_html( $returnos_resolution_labels[ $returnos_resolution ] ); ?></span>
		<?php if ( ! empty( $request->meta['withdrawal'] ) ) : ?>
			<span class="returnos-badge returnos-badge--withdrawal"><?php esc_html_e( 'EU withdrawal', 'boxback-returns-for-woocommerce' ); ?></span>
		<?php endif; ?>
		<?php if ( $returnos_filed ) : ?>
			<span class="returnos-head__date">
				<?php
				printf(
					/* translators: %s: date and time the return was requested */
					esc_html__( 'Filed %s', 'boxback-returns-for-woocommerce' ),
					'<time datetime="' . esc_attr( gmdate( 'c', $returnos_filed ) ) . '">' . esc_html( wp_date( $returnos_datetime, $returnos_filed ) ) . '</time>'
				);
				?>
			</span>
		<?php endif; ?>
	</div>

	<?php if ( ! empty( $request->meta['withdrawal'] ) ) : ?>
		<p class="returnos-head__note">
			<?php
			printf(
				/* translators: 1: customer name, 2: order number, 3: date and time */
				esc_html__( '%1$s withdrew from the contract for order #%2$s on %3$s. A withdrawal inside the period cannot be declined, so it was approved on arrival; refund it once the items are back or on their way.', 'boxback-returns-for-woocommerce' ),
				'<bdi>' . esc_html( isset( $request->meta['withdrawal']['name'] ) ? $request->meta['withdrawal']['name'] : '' ) . '</bdi>',
				esc_html( $order->get_order_number() ),
				esc_html( wp_date( $returnos_datetime, strtotime( isset( $request->meta['withdrawal']['submitted_at'] ) ? $request->meta['withdrawal']['submitted_at'] : $request->created_at . ' UTC' ) ) )
			);
			?>
		</p>
	<?php endif; ?>
</section>

<div class="returnos-detail">
<div class="returnos-request">
<div class="returnos-request__main">

	<section class="returnos-card">
		<h3 class="returnos-card__title"><?php esc_html_e( 'Items and amounts', 'boxback-returns-for-woocommerce' ); ?></h3>

		<table class="returnos-lines">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Item', 'boxback-returns-for-woocommerce' ); ?></th>
					<th scope="col" class="returnos-num"><?php esc_html_e( 'Quantity', 'boxback-returns-for-woocommerce' ); ?></th>
					<th scope="col" class="returnos-num"><?php esc_html_e( 'Goods', 'boxback-returns-for-woocommerce' ); ?></th>
					<th scope="col" class="returnos-num"><?php esc_html_e( 'Tax', 'boxback-returns-for-woocommerce' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $request->items as $returnos_item ) : ?>
					<?php
					// Once a refund exists, calculate() correctly reports nothing left to
					// refund, so the money columns stay empty for those lines.
					$returnos_line = null;

					foreach ( $calc['lines'] as $returnos_candidate ) {
						if ( (int) $returnos_candidate['item_id'] === (int) $returnos_item['item_id'] ) {
							$returnos_line = $returnos_candidate;
							break;
						}
					}
					?>
					<tr>
						<td><?php echo esc_html( $returnos_item['name'] ); ?></td>
						<td class="returnos-num"><?php echo esc_html( $returnos_item['qty'] ); ?></td>
						<td class="returnos-num"><?php echo $returnos_line ? wp_kses_post( wc_price( $returnos_line['total'], $returnos_currency ) ) : '&mdash;'; ?></td>
						<td class="returnos-num"><?php echo $returnos_line ? wp_kses_post( wc_price( $returnos_line['tax'], $returnos_currency ) ) : '&mdash;'; ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
			<tfoot>
				<tr>
					<th scope="row" colspan="3">
						<?php
						if ( $existing ) {
							esc_html_e( 'Refunded', 'boxback-returns-for-woocommerce' );
						} elseif ( 'store_credit' === $returnos_resolution && '' !== (string) $request->payout_ref ) {
							esc_html_e( 'Credit issued', 'boxback-returns-for-woocommerce' );
						} elseif ( 'store_credit' === $returnos_resolution ) {
							esc_html_e( 'Credit value', 'boxback-returns-for-woocommerce' );
						} elseif ( 'exchange' === $returnos_resolution ) {
							esc_html_e( 'Value of the returned items', 'boxback-returns-for-woocommerce' );
						} else {
							esc_html_e( 'Refund total', 'boxback-returns-for-woocommerce' );
						}
						?>
					</th>
					<td class="returnos-num">
						<strong>
							<?php
							if ( $existing ) {
								$returnos_total = $existing->get_amount();
							} elseif ( 'store_credit' === $returnos_resolution && '' !== (string) $request->payout_ref && '' !== $returnos_paid_value ) {
								$returnos_total = $returnos_paid_value;
							} elseif ( 'store_credit' === $returnos_resolution ) {
								// A coupon comes off before tax when prices are entered without it.
								$returnos_total = ReturnOS_Credit::amount( $calc, $request );
							} else {
								$returnos_total = $calc['amount'];
							}

							echo wp_kses_post( wc_price( $returnos_total, $returnos_currency ) );
							?>
						</strong>
					</td>
				</tr>
			</tfoot>
		</table>
	</section>

	<?php
	/**
	 * Under the items card: room for what an option adds (an exchange's
	 * replacement card).
	 *
	 * @param object   $request Request row.
	 * @param WC_Order $order   Order.
	 */
	do_action( 'returnos_admin_request_main_after_items', $request, $order );
	?>

	<?php if ( ! empty( $request->meta['refund_error'] ) ) : ?>
		<div class="returnos-callout returnos-callout--danger">
			<span class="returnos-callout__icon dashicons dashicons-warning" aria-hidden="true"></span>
			<div class="returnos-callout__body">
				<p>
					<strong><?php esc_html_e( 'The last payout attempt failed:', 'boxback-returns-for-woocommerce' ); ?></strong>
					<?php echo esc_html( $request->meta['refund_error'] ); ?>
				</p>
				<p><?php esc_html_e( 'Nothing was retried automatically. Check the order before trying again.', 'boxback-returns-for-woocommerce' ); ?></p>
			</div>
		</div>
	<?php endif; ?>

	<?php if ( ! $existing && empty( $calc['lines'] ) && $returnos_open ) : ?>
		<div class="returnos-callout returnos-callout--warning">
			<span class="returnos-callout__icon dashicons dashicons-info-outline" aria-hidden="true"></span>
			<div class="returnos-callout__body">
				<p><?php esc_html_e( 'Nothing on this request is still refundable: these items were already refunded on the order directly.', 'boxback-returns-for-woocommerce' ); ?></p>
			</div>
		</div>
	<?php endif; ?>

	<?php
	// An exchange filed while Boxback Pro was active: what the customer asked
	// for stays readable here, read-only, whatever its status.
	$returnos_swaps = array();

	if ( ! $handler_ready && 'exchange' === $returnos_resolution && isset( $request->meta['exchange'] ) && is_array( $request->meta['exchange'] ) ) {
		foreach ( $request->meta['exchange'] as $returnos_swap ) {
			if ( is_array( $returnos_swap ) && isset( $returnos_swap['name'] ) ) {
				$returnos_swaps[] = array(
					'name' => (string) $returnos_swap['name'],
					'qty'  => isset( $returnos_swap['qty'] ) ? max( 1, (int) $returnos_swap['qty'] ) : 1,
				);
			}
		}
	}
	?>
	<?php if ( ! $handler_ready && ( $returnos_open || 'exchange' === $returnos_resolution ) ) : ?>
		<div class="returnos-callout returnos-callout--warning returnos-no-handler">
			<span class="returnos-callout__icon dashicons dashicons-info-outline" aria-hidden="true"></span>
			<div class="returnos-callout__body">
				<p>
					<?php
					if ( 'exchange' === $returnos_resolution ) {
						esc_html_e( 'This exchange needs Boxback Pro to pay out. Its details stay here to read. Install and activate Boxback Pro to send the replacement, or settle it with the customer yourself.', 'boxback-returns-for-woocommerce' );
					} else {
						esc_html_e( 'This kind of return cannot be paid out on this site. Approve it, then settle it with the customer yourself.', 'boxback-returns-for-woocommerce' );
					}
					?>
				</p>
				<?php if ( $returnos_swaps ) : ?>
					<p><strong><?php esc_html_e( 'The customer asked for', 'boxback-returns-for-woocommerce' ); ?></strong></p>
					<ul class="returnos-swaps">
						<?php foreach ( $returnos_swaps as $returnos_swap ) : ?>
							<li>
								<?php echo ReturnOS_Status::item_name_html( $returnos_swap['name'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by ReturnOS_Status::item_name_html(). ?>
								<bdi><?php echo esc_html( '× ' . $returnos_swap['qty'] ); ?></bdi>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
				<?php if ( 'exchange' === $returnos_resolution && $replacement instanceof WC_Order ) : ?>
					<p>
						<?php
						printf(
							/* translators: %s: replacement order number, linked */
							esc_html__( 'Replacement order: %s', 'boxback-returns-for-woocommerce' ),
							'<a href="' . esc_url( $replacement->get_edit_order_url() ) . '">#' . esc_html( $replacement->get_order_number() ) . '</a>'
						);
						?>
					</p>
				<?php endif; ?>
			</div>
		</div>
	<?php endif; ?>

	<?php if ( $returnos_blocked ) : ?>
		<div class="returnos-callout returnos-callout--danger returnos-outside">
			<span class="returnos-callout__icon dashicons dashicons-warning" aria-hidden="true"></span>
			<div class="returnos-callout__body">
				<p><strong><?php esc_html_e( 'This order was refunded outside Boxback after the return was filed.', 'boxback-returns-for-woocommerce' ); ?></strong></p>
				<ul>
					<?php foreach ( $outside as $returnos_refund ) : ?>
						<li>
							<?php
							$returnos_refund_date = $returnos_refund->get_date_created();

							printf(
								/* translators: 1: refund ID, 2: amount, 3: date */
								esc_html__( 'Refund #%1$s of %2$s on %3$s', 'boxback-returns-for-woocommerce' ),
								esc_html( $returnos_refund->get_id() ),
								wp_kses_post( wc_price( $returnos_refund->get_amount(), $returnos_currency ) ),
								esc_html( $returnos_refund_date ? wp_date( $returnos_datetime, $returnos_refund_date->getTimestamp() ) : '' )
							);

							if ( $returnos_refund->get_reason() ) {
								echo ' — ' . esc_html( $returnos_refund->get_reason() );
							}
							?>
						</li>
					<?php endforeach; ?>
				</ul>
				<p><?php esc_html_e( 'It may already cover these items. Every payout button is off until you have checked the order and acknowledged it.', 'boxback-returns-for-woocommerce' ); ?></p>
				<form method="post" action="<?php echo esc_url( $returnos_post_url ); ?>">
					<?php wp_nonce_field( 'returnos_acknowledge_outside' ); ?>
					<input type="hidden" name="action" value="returnos_acknowledge_outside" />
					<input type="hidden" name="request_id" value="<?php echo esc_attr( $request->id ); ?>" />
					<?php submit_button( __( 'I have checked the order, acknowledge', 'boxback-returns-for-woocommerce' ), 'secondary', 'submit', false, array( 'id' => 'returnos-acknowledge-submit' ) ); ?>
				</form>
			</div>
		</div>
	<?php endif; ?>

	<?php
	/**
	 * In the main column, above the card for the current step: room for what
	 * an option adds (the exchange editor).
	 *
	 * @param object   $request Request row.
	 * @param WC_Order $order   Order.
	 */
	do_action( 'returnos_admin_request_main_before_action', $request, $order );
	?>

	<?php if ( 'pending' === $request->status ) : ?>

		<section class="returnos-card returnos-action">
			<h3 class="returnos-card__title"><?php esc_html_e( 'Approve this return', 'boxback-returns-for-woocommerce' ); ?></h3>

			<form method="post" action="<?php echo esc_url( $returnos_post_url ); ?>" class="returnos-form" enctype="multipart/form-data">
				<?php wp_nonce_field( 'returnos_approve' ); ?>
				<input type="hidden" name="action" value="returnos_approve" />
				<input type="hidden" name="request_id" value="<?php echo esc_attr( $request->id ); ?>" />
				<input type="hidden" name="returnos_expected_amount" value="<?php echo esc_attr( $calc['amount'] ); ?>" />
				<input type="hidden" name="returnos_expected_amount_shipping" value="<?php echo esc_attr( $ship_total ); ?>" />

				<div class="returnos-field">
					<label for="returnos_instructions"><?php esc_html_e( 'Instructions for the customer', 'boxback-returns-for-woocommerce' ); ?></label>
					<textarea id="returnos_instructions" name="returnos_instructions" rows="4" class="large-text" placeholder="<?php esc_attr_e( 'How should they pack and send the items back?', 'boxback-returns-for-woocommerce' ); ?>"></textarea>
				</div>

				<div class="returnos-field">
					<label for="returnos_label"><?php esc_html_e( 'Return label (optional)', 'boxback-returns-for-woocommerce' ); ?></label>
					<input type="file" id="returnos_label" name="returnos_label" accept="application/pdf,image/png,image/jpeg,image/webp" />
					<span class="description"><?php esc_html_e( 'PDF, PNG, JPEG or WebP, up to 4 MB. The customer downloads it from their return.', 'boxback-returns-for-woocommerce' ); ?></span>
				</div>

				<div class="returnos-field returnos-field--check">
					<label>
						<input type="checkbox" name="returnos_refund_now" value="1" <?php checked( $returnos_can_pay && 'exchange' !== $returnos_resolution ); ?> <?php disabled( ! $returnos_can_pay ); ?> />
						<?php echo esc_html( $returnos_pay_now_labels[ $returnos_resolution ] ); ?>
					</label>
					<span class="description">
						<?php
						if ( 'store_credit' === $returnos_resolution ) {
							esc_html_e( 'A one-use coupon is created and emailed to the customer. Leave this unticked to approve now and issue the credit once the parcel arrives.', 'boxback-returns-for-woocommerce' );
						} elseif ( 'exchange' === $returnos_resolution ) {
							esc_html_e( 'The replacement order is created straight away. Usually you wait until the parcel arrives.', 'boxback-returns-for-woocommerce' );
						} elseif ( $api_capable ) {
							printf(
								/* translators: %s: payment gateway title */
								esc_html__( 'The money goes back to the customer\'s original payment method (%s) straight away. Leave this unticked to approve now and refund once the parcel arrives.', 'boxback-returns-for-woocommerce' ),
								esc_html( $gateway )
							);
						} else {
							esc_html_e( 'The refund is recorded against the order and you transfer the money yourself. Leave this unticked to approve now and refund once the parcel arrives.', 'boxback-returns-for-woocommerce' );
						}
						?>
					</span>
				</div>

				<?php if ( (float) $shipping > 0 && 'exchange' !== $returnos_resolution ) : ?>
					<div class="returnos-field returnos-field--check">
						<label>
							<input type="checkbox" name="returnos_refund_shipping" value="1" />
							<?php
							printf(
								/* translators: 1: shipping amount, 2: new total */
								esc_html__( 'Include shipping (%1$s), bringing the total to %2$s', 'boxback-returns-for-woocommerce' ),
								wp_kses_post( wc_price( $shipping, $returnos_currency ) ),
								wp_kses_post( wc_price( $ship_total, $returnos_currency ) )
							);
							?>
						</label>
					</div>
				<?php endif; ?>

				<div class="returnos-actions">
					<?php submit_button( __( 'Approve return', 'boxback-returns-for-woocommerce' ), 'primary', 'submit', false, array( 'id' => 'returnos-approve-submit' ) ); ?>
				</div>
			</form>
		</section>

		<details class="returnos-card returnos-disclosure">
			<summary><span class="returnos-chevron returnos-chevron--forward" aria-hidden="true"></span> <?php esc_html_e( 'Decline instead', 'boxback-returns-for-woocommerce' ); ?></summary>

			<form method="post" action="<?php echo esc_url( $returnos_post_url ); ?>" class="returnos-form">
				<?php wp_nonce_field( 'returnos_reject' ); ?>
				<input type="hidden" name="action" value="returnos_reject" />
				<input type="hidden" name="request_id" value="<?php echo esc_attr( $request->id ); ?>" />

				<div class="returnos-field">
					<label for="returnos_decision_note"><?php esc_html_e( 'Reason for the customer', 'boxback-returns-for-woocommerce' ); ?></label>
					<textarea id="returnos_decision_note" name="returnos_decision_note" rows="3" class="large-text"></textarea>
				</div>

				<div class="returnos-actions">
					<?php submit_button( __( 'Decline return', 'boxback-returns-for-woocommerce' ), 'secondary', 'submit', false, array( 'id' => 'returnos-decline-submit' ) ); ?>
				</div>
			</form>
		</details>

	<?php elseif ( in_array( $request->status, ReturnOS_Payout::PAYABLE, true ) ) : ?>

		<section class="returnos-card returnos-action">
			<h3 class="returnos-card__title">
				<?php
				if ( 'store_credit' === $returnos_resolution ) {
					esc_html_e( 'Issue store credit', 'boxback-returns-for-woocommerce' );
				} elseif ( 'exchange' === $returnos_resolution ) {
					esc_html_e( 'Send the replacement', 'boxback-returns-for-woocommerce' );
				} else {
					esc_html_e( 'Refund', 'boxback-returns-for-woocommerce' );
				}
				?>
			</h3>

			<form method="post" action="<?php echo esc_url( $returnos_post_url ); ?>" class="returnos-form">
				<?php wp_nonce_field( 'returnos_pay' ); ?>
				<input type="hidden" name="action" value="returnos_pay" />
				<input type="hidden" name="request_id" value="<?php echo esc_attr( $request->id ); ?>" />
				<input type="hidden" name="returnos_expected_amount" value="<?php echo esc_attr( $calc['amount'] ); ?>" />
				<input type="hidden" name="returnos_expected_amount_shipping" value="<?php echo esc_attr( $ship_total ); ?>" />

				<?php if ( 'exchange' === $returnos_resolution ) : ?>
					<p class="description">
						<?php
						printf(
							/* translators: %s: value of the returned items */
							esc_html__( 'Creates the replacement order with the returned items (%s) as credit. A cheaper replacement refunds the difference; a pricier one emails the customer a link to pay it.', 'boxback-returns-for-woocommerce' ),
							esc_html( $returnos_amount )
						);
						?>
					</p>
				<?php elseif ( (float) $shipping > 0 ) : ?>
					<div class="returnos-field returnos-field--check">
						<label>
							<input type="checkbox" name="returnos_refund_shipping" value="1" />
							<?php
							printf(
								/* translators: %s: shipping amount */
								esc_html__( 'Include shipping (%s)', 'boxback-returns-for-woocommerce' ),
								wp_kses_post( wc_price( $shipping, $returnos_currency ) )
							);
							?>
						</label>
					</div>
				<?php endif; ?>

				<?php if ( $returnos_lowerable ) : ?>
					<?php if ( '' !== $returnos_capped ) : ?>
						<p class="description">
							<?php
							printf(
								/* translators: %s: amount WooCommerce can still refund on the order */
								esc_html__( 'WooCommerce can refund only %s more on this order, so the amount is capped at that.', 'boxback-returns-for-woocommerce' ),
								wp_kses_post( wc_price( $returnos_capped, $returnos_currency ) )
							);
							?>
						</p>
					<?php endif; ?>
					<div class="returnos-field">
						<label for="returnos_amount"><?php esc_html_e( 'Amount to pay', 'boxback-returns-for-woocommerce' ); ?></label>
						<input type="number" id="returnos_amount" name="returnos_amount" value="<?php echo esc_attr( $returnos_prefill ); ?>" data-base="<?php echo esc_attr( $returnos_prefill ); ?>" data-full="<?php echo esc_attr( $returnos_prefill_shipping ); ?>" min="<?php echo esc_attr( $returnos_step ); ?>" max="<?php echo esc_attr( $returnos_most_shipping ); ?>" step="<?php echo esc_attr( $returnos_step ); ?>" required="required" class="small-text returnos-amount" />
						<span class="description"><?php esc_html_e( 'This is the amount that is paid. You can lower it, never raise it.', 'boxback-returns-for-woocommerce' ); ?></span>
					</div>
				<?php endif; ?>

				<?php
				/**
				 * Inside the pay form, before its button: room for an option's own
				 * fields (an exchange's credit and the reason for lowering it).
				 *
				 * @param object   $request Request row.
				 * @param WC_Order $order   Order.
				 * @param array    $calc    The payout's quote.
				 */
				do_action( 'returnos_admin_payout_fields', $request, $order, $calc );
				?>

				<div class="returnos-actions">
					<?php submit_button( $returnos_lowerable ? $returnos_plain_labels[ $returnos_resolution ] : $returnos_pay_labels[ $returnos_resolution ], 'primary', 'submit', false, $returnos_pay_attrs ); ?>
				</div>
			</form>

			<?php if ( 'approved' === $request->status ) : ?>
				<form method="post" action="<?php echo esc_url( $returnos_post_url ); ?>" class="returnos-inline-form">
					<?php wp_nonce_field( 'returnos_mark_received' ); ?>
					<input type="hidden" name="action" value="returnos_mark_received" />
					<input type="hidden" name="request_id" value="<?php echo esc_attr( $request->id ); ?>" />
					<?php submit_button( __( 'Mark received', 'boxback-returns-for-woocommerce' ), 'secondary', 'submit', false, array( 'id' => 'returnos-received-submit' ) ); ?>
					<span class="description"><?php esc_html_e( 'The parcel is back. Optional: you can pay out without it.', 'boxback-returns-for-woocommerce' ); ?></span>
				</form>
			<?php endif; ?>
		</section>

		<section class="returnos-card">
			<h3 class="returnos-card__title"><?php echo $label_url ? esc_html__( 'Replace the return label', 'boxback-returns-for-woocommerce' ) : esc_html__( 'Add a return label', 'boxback-returns-for-woocommerce' ); ?></h3>

			<form method="post" action="<?php echo esc_url( $returnos_post_url ); ?>" class="returnos-form returnos-form--row" enctype="multipart/form-data">
				<?php wp_nonce_field( 'returnos_upload_label' ); ?>
				<input type="hidden" name="action" value="returnos_upload_label" />
				<input type="hidden" name="request_id" value="<?php echo esc_attr( $request->id ); ?>" />
				<div class="returnos-field">
					<input type="file" name="returnos_label" accept="application/pdf,image/png,image/jpeg,image/webp" required="required" aria-label="<?php esc_attr_e( 'Return label', 'boxback-returns-for-woocommerce' ); ?>" />
					<span class="description"><?php esc_html_e( 'PDF, PNG, JPEG or WebP, up to 4 MB. The customer downloads it from their return.', 'boxback-returns-for-woocommerce' ); ?></span>
				</div>
				<div class="returnos-actions">
					<?php submit_button( __( 'Upload label', 'boxback-returns-for-woocommerce' ), 'secondary', 'submit', false, array( 'id' => 'returnos-label-submit' ) ); ?>
				</div>
			</form>
		</section>

	<?php elseif ( 'awaiting_payout' === $request->status ) : ?>

		<section class="returnos-card returnos-action">
			<h3 class="returnos-card__title"><?php esc_html_e( 'Pay the customer', 'boxback-returns-for-woocommerce' ); ?></h3>

			<?php
			$returnos_manual = ReturnOS_Figures::manual_parts( $request );
			$returnos_single = count( $returnos_manual ) < 2 && ( ! $returnos_manual || (int) $returnos_manual[0]['order_id'] === (int) $order->get_id() );
			?>
			<?php if ( $returnos_single ) : ?>
				<p>
					<?php
					printf(
						/* translators: 1: refund amount, 2: payment gateway title */
						esc_html__( '%1$s is owed to the customer. %2$s cannot refund automatically, so transfer the money yourself and then mark this done.', 'boxback-returns-for-woocommerce' ),
						wp_kses_post( wc_price( $returnos_manual ? $returnos_manual[0]['amount'] : ReturnOS_Figures::owed( $request ), $returnos_currency ) ),
						esc_html( $returnos_manual && '' !== $returnos_manual[0]['gateway'] ? $returnos_manual[0]['gateway'] : $gateway )
					);
					?>
				</p>
			<?php else : ?>
				<p>
					<?php
					printf(
						/* translators: %s: amount owed in all */
						esc_html__( '%s is owed to the customer, on the orders below. Their payment methods did not refund it automatically, so transfer the money yourself and then mark this done.', 'boxback-returns-for-woocommerce' ),
						wp_kses_post( wc_price( array_sum( array_map( 'floatval', wp_list_pluck( $returnos_manual, 'amount' ) ) ), $returnos_currency ) )
					);
					?>
				</p>
				<ul class="returnos-manual-parts">
					<?php foreach ( $returnos_manual as $returnos_part ) : ?>
						<li>
							<?php
							$returnos_part_order = '' !== $returnos_part['url']
								? '<a href="' . esc_url( $returnos_part['url'] ) . '">#' . esc_html( $returnos_part['order_number'] ) . '</a>'
								: '#' . esc_html( $returnos_part['order_number'] );

							printf(
								/* translators: 1: amount, 2: order number (linked), 3: payment method */
								esc_html__( '%1$s for order %2$s, paid with %3$s', 'boxback-returns-for-woocommerce' ),
								wp_kses_post( wc_price( $returnos_part['amount'], $returnos_currency ) ),
								wp_kses_post( $returnos_part_order ),
								esc_html( $returnos_part['gateway'] )
							);
							?>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( $returnos_post_url ); ?>" class="returnos-form">
				<?php wp_nonce_field( 'returnos_mark_paid' ); ?>
				<input type="hidden" name="action" value="returnos_mark_paid" />
				<input type="hidden" name="request_id" value="<?php echo esc_attr( $request->id ); ?>" />
				<div class="returnos-actions">
					<?php submit_button( __( 'Mark as paid', 'boxback-returns-for-woocommerce' ), 'primary', 'submit', false, array( 'id' => 'returnos-paid-submit' ) ); ?>
				</div>
			</form>
		</section>

	<?php elseif ( 'awaiting_payment' === $request->status ) : ?>

		<div class="returnos-callout returnos-callout--info">
			<span class="returnos-callout__icon dashicons dashicons-clock" aria-hidden="true"></span>
			<div class="returnos-callout__body">
				<p>
					<?php
					if ( $handler_ready ) {
						esc_html_e( 'Waiting for the customer to pay for the replacement. This return completes by itself once that order is paid, and goes back to Approved if it is cancelled or fails.', 'boxback-returns-for-woocommerce' );
					} else {
						esc_html_e( 'Waiting for the customer to pay for the replacement. Boxback Pro moves this return on once that order is paid or cancelled, including a payment made while it was off. Without it, check the replacement order yourself.', 'boxback-returns-for-woocommerce' );
					}
					?>
				</p>
			</div>
		</div>

	<?php elseif ( 'paying' === $request->status ) : ?>

		<div class="returnos-callout returnos-callout--info">
			<span class="returnos-callout__icon dashicons dashicons-update" aria-hidden="true"></span>
			<div class="returnos-callout__body">
				<p><?php esc_html_e( 'A payout for this return is in progress. If it was interrupted, this page shows what happened within 15 minutes.', 'boxback-returns-for-woocommerce' ); ?></p>
			</div>
		</div>

	<?php elseif ( 'needs_review' === $request->status ) : ?>

		<div class="returnos-callout returnos-callout--danger">
			<span class="returnos-callout__icon dashicons dashicons-warning" aria-hidden="true"></span>
			<div class="returnos-callout__body">
				<p><?php esc_html_e( 'It is not known whether the payout for this return went through. Check the order in WooCommerce before doing anything else. Nothing is retried automatically.', 'boxback-returns-for-woocommerce' ); ?></p>
				<?php if ( ! empty( $request->meta['review_reason'] ) ) : ?>
					<p><?php echo esc_html( $request->meta['review_reason'] ); ?></p>
				<?php endif; ?>
			</div>
		</div>

		<section class="returnos-card returnos-action">
			<h3 class="returnos-card__title"><?php esc_html_e( 'What does the order show?', 'boxback-returns-for-woocommerce' ); ?></h3>

			<form method="post" action="<?php echo esc_url( $returnos_post_url ); ?>" class="returnos-form returnos-review">
				<?php wp_nonce_field( 'returnos_resolve_review' ); ?>
				<input type="hidden" name="action" value="returnos_resolve_review" />
				<input type="hidden" name="request_id" value="<?php echo esc_attr( $request->id ); ?>" />
				<div class="returnos-choice">
					<button type="submit" name="returnos_choice" value="went_through" class="button button-primary"><?php esc_html_e( 'It went through', 'boxback-returns-for-woocommerce' ); ?></button>
					<span class="description"><?php esc_html_e( 'The customer has the money, credit or replacement. Records it as paid; nothing is paid again.', 'boxback-returns-for-woocommerce' ); ?></span>
				</div>
				<div class="returnos-choice">
					<button type="submit" name="returnos_choice" value="never_happened" class="button"><?php esc_html_e( 'It never happened, try again', 'boxback-returns-for-woocommerce' ); ?></button>
					<span class="description"><?php esc_html_e( 'Nothing reached the customer. Puts the return back so you can pay it out again.', 'boxback-returns-for-woocommerce' ); ?></span>
				</div>
			</form>
		</section>

	<?php endif; ?>

	<?php if ( in_array( $request->status, array( 'pending', 'approved' ), true ) ) : ?>
		<form method="post" action="<?php echo esc_url( $returnos_post_url ); ?>" class="returnos-cancel-form" data-confirm="<?php esc_attr_e( 'Cancel this return? The customer is emailed and the items can be requested again.', 'boxback-returns-for-woocommerce' ); ?>">
			<?php wp_nonce_field( 'returnos_cancel' ); ?>
			<input type="hidden" name="action" value="returnos_cancel" />
			<input type="hidden" name="request_id" value="<?php echo esc_attr( $request->id ); ?>" />
			<button type="submit" class="button-link button-link-delete"><?php esc_html_e( 'Cancel request', 'boxback-returns-for-woocommerce' ); ?></button>
		</form>
	<?php endif; ?>

	<?php
	ob_start();

	/**
	 * After the action cards: an add-on's notes on this request (the terms
	 * it promised when the request was filed).
	 *
	 * @param object   $request Request row.
	 * @param WC_Order $order   Order.
	 */
	do_action( 'returnos_admin_request_panel_after', $request, $order );
	$returnos_panel = (string) ob_get_clean();
	?>
	<?php if ( '' !== trim( $returnos_panel ) ) : ?>
		<section class="returnos-card returnos-addon-panel">
			<?php echo $returnos_panel; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each add-on escapes its own markup. ?>
		</section>
	<?php endif; ?>

</div><!-- .returnos-request__main -->

<aside class="returnos-request__side">

	<section class="returnos-card returnos-customer">
		<span class="returnos-avatar" aria-hidden="true"><?php echo esc_html( $returnos_initials ); ?></span>
		<div class="returnos-customer__who">
			<?php if ( '' !== $returnos_name ) : ?>
				<span class="returnos-customer__name"><bdi><?php echo esc_html( $returnos_name ); ?></bdi></span>
			<?php endif; ?>
			<a class="returnos-customer__email" href="<?php echo esc_url( 'mailto:' . $request->customer_email ); ?>"><bdi><?php echo esc_html( $request->customer_email ); ?></bdi></a>
		</div>
	</section>

	<section class="returnos-card">
		<dl class="returnos-facts">
			<div class="returnos-facts__row">
				<dt><?php esc_html_e( 'Order', 'boxback-returns-for-woocommerce' ); ?></dt>
				<dd><a href="<?php echo esc_url( $order->get_edit_order_url() ); ?>"><bdi>#<?php echo esc_html( $order->get_order_number() ); ?></bdi></a></dd>
			</div>
			<div class="returnos-facts__row">
				<dt><?php esc_html_e( 'Customer wants', 'boxback-returns-for-woocommerce' ); ?></dt>
				<dd><?php echo esc_html( $returnos_resolution_labels[ $returnos_resolution ] ); ?></dd>
			</div>
			<?php if ( 'refund' === $returnos_resolution ) : ?>
				<div class="returnos-facts__row">
					<dt><?php esc_html_e( 'Paid with', 'boxback-returns-for-woocommerce' ); ?></dt>
					<dd>
						<?php echo esc_html( $gateway ); ?>
						<?php if ( ! $api_capable ) : ?>
							<span class="returnos-facts__note"><?php esc_html_e( 'no automatic refunds, this becomes a manual payout', 'boxback-returns-for-woocommerce' ); ?></span>
						<?php endif; ?>
					</dd>
				</div>
			<?php endif; ?>
			<?php if ( 'store_credit' === $returnos_resolution && '' !== (string) $request->payout_ref ) : ?>
				<div class="returnos-facts__row">
					<dt><?php esc_html_e( 'Coupon code', 'boxback-returns-for-woocommerce' ); ?></dt>
					<dd>
						<code class="returnos-code"><bdi><?php echo esc_html( $request->payout_ref ); ?></bdi></code>
						<?php if ( '' !== $returnos_paid_value ) : ?>
							<span class="returnos-facts__note"><?php echo wp_kses_post( wc_price( $returnos_paid_value, $returnos_currency ) ); ?></span>
						<?php endif; ?>
					</dd>
				</div>
			<?php endif; ?>
			<?php if ( $request->reason ) : ?>
				<div class="returnos-facts__row">
					<dt><?php esc_html_e( 'Reason', 'boxback-returns-for-woocommerce' ); ?></dt>
					<dd><?php echo esc_html( $request->reason ); ?></dd>
				</div>
			<?php endif; ?>
			<?php if ( $request->note ) : ?>
				<div class="returnos-facts__row">
					<dt><?php esc_html_e( 'Customer note', 'boxback-returns-for-woocommerce' ); ?></dt>
					<dd><?php echo esc_html( $request->note ); ?></dd>
				</div>
			<?php endif; ?>
			<?php if ( ! empty( $request->meta['photo'] ) ) : ?>
				<div class="returnos-facts__row">
					<dt><?php esc_html_e( 'Photo', 'boxback-returns-for-woocommerce' ); ?></dt>
					<dd>
						<a href="<?php echo esc_url( ReturnOS_Admin::photo_url( $request->id ) ); ?>" target="_blank" rel="noopener noreferrer">
							<img src="<?php echo esc_url( ReturnOS_Admin::photo_url( $request->id ) ); ?>" alt="" class="returnos-photo" />
						</a>
					</dd>
				</div>
			<?php endif; ?>
			<?php if ( $label_url ) : ?>
				<div class="returnos-facts__row">
					<dt><?php esc_html_e( 'Return label', 'boxback-returns-for-woocommerce' ); ?></dt>
					<dd>
						<a href="<?php echo esc_url( $label_url ); ?>"><span class="dashicons dashicons-media-document" aria-hidden="true"></span><bdi><?php echo esc_html( ! empty( $request->meta['label']['name'] ) ? $request->meta['label']['name'] : __( 'Download label', 'boxback-returns-for-woocommerce' ) ); ?></bdi></a>
					</dd>
				</div>
			<?php endif; ?>
			<?php if ( ! empty( $request->meta['instructions'] ) ) : ?>
				<div class="returnos-facts__row">
					<dt><?php esc_html_e( 'Instructions sent', 'boxback-returns-for-woocommerce' ); ?></dt>
					<dd><?php echo nl2br( esc_html( $request->meta['instructions'] ) ); ?></dd>
				</div>
			<?php endif; ?>
			<?php if ( 'rejected' === $request->status && ! empty( $request->meta['decision_note'] ) ) : ?>
				<div class="returnos-facts__row">
					<dt><?php esc_html_e( 'Reason given', 'boxback-returns-for-woocommerce' ); ?></dt>
					<dd><?php echo nl2br( esc_html( $request->meta['decision_note'] ) ); ?></dd>
				</div>
			<?php endif; ?>
		</dl>
	</section>

	<?php if ( $events ) : ?>
		<section class="returnos-card">
			<h3 class="returnos-card__title"><?php esc_html_e( 'Timeline', 'boxback-returns-for-woocommerce' ); ?></h3>

			<ol class="returnos-timeline">
				<?php foreach ( $events as $returnos_event ) : ?>
					<?php $returnos_when = strtotime( $returnos_event->created_at . ' UTC' ); ?>
					<li class="returnos-timeline__event returnos-timeline__event--<?php echo esc_attr( $returnos_event->actor ); ?>">
						<span class="returnos-timeline__text"><?php echo esc_html( ReturnOS_Admin::event_label( $returnos_event, $order->get_currency() ) ); ?></span>
						<span class="returnos-timeline__meta">
							<span class="returnos-timeline__actor"><?php echo esc_html( ReturnOS_Admin::actor_label( $returnos_event ) ); ?></span>
							<span aria-hidden="true">&middot;</span>
							<time datetime="<?php echo esc_attr( gmdate( 'c', $returnos_when ) ); ?>"><?php echo esc_html( wp_date( $returnos_datetime, $returnos_when ) ); ?></time>
						</span>
						<?php if ( ! empty( $returnos_event->data['reason'] ) && is_string( $returnos_event->data['reason'] ) ) : ?>
							<span class="returnos-timeline__detail"><?php echo esc_html( $returnos_event->data['reason'] ); ?></span>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ol>
		</section>
	<?php endif; ?>

</aside>
</div><!-- .returnos-request -->
</div><!-- .returnos-detail -->
