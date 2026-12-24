<?php
/**
 * Shopper email: manual payout pending.
 *
 * Override by copying to yourtheme/woocommerce/emails/manual-payout-pending.php
 *
 * @package ReturnOS
 *
 * @var object   $request            Return request.
 * @var WC_Order $order              Order.
 * @var string   $amount             Refund amount.
 * @var int      $payout_days        Business days the store takes to pay.
 * @var string   $email_heading      Heading.
 * @var string   $additional_content Merchant's extra paragraph.
 * @var string   $status_url         Status page, or '' when there is none.
 * @var WC_Email $email              Email object.
 */

defined( 'ABSPATH' ) || exit;

do_action( 'woocommerce_email_header', $email_heading, $email ); ?>

<p>
	<?php
	printf(
		/* translators: 1: customer first name, 2: refund amount, 3: RMA code */
		esc_html__( 'Hi %1$s, your refund of %2$s for return %3$s is recorded.', 'boxback-returns-for-woocommerce' ),
		esc_html( $order->get_billing_first_name() ),
		wp_kses_post( wc_price( $amount, array( 'currency' => $order->get_currency() ) ) ),
		'<strong><bdi>' . esc_html( $request->rma_code ) . '</bdi></strong>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup around an escaped code.
	);
	?>
</p>

<p>
	<?php
	printf(
		/* translators: %d: number of business days */
		esc_html__( 'The way you paid cannot be refunded automatically, so the store will transfer the money to you by hand within %d business days.', 'boxback-returns-for-woocommerce' ),
		(int) $payout_days
	);
	?>
</p>

<?php
returnos_get_template(
	'emails/items-table.php',
	array(
		'request' => $request,
		'order'   => $order,
	)
);

returnos_get_template( 'emails/status-link.php', array( 'status_url' => $status_url ) );

if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}

do_action( 'woocommerce_email_footer', $email );
