<?php
/**
 * Shopper email: store credit issued.
 *
 * Override by copying to yourtheme/woocommerce/emails/credit-issued.php
 *
 * @package ReturnOS
 *
 * @var object   $request            Return request.
 * @var WC_Order $order              Order.
 * @var string   $code               Coupon code.
 * @var string   $amount             Credit amount.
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
		/* translators: 1: customer first name, 2: credit amount, 3: RMA code */
		esc_html__( 'Hi %1$s, here is your store credit of %2$s for return %3$s.', 'boxback-returns-for-woocommerce' ),
		esc_html( $order->get_billing_first_name() ),
		wp_kses_post( wc_price( $amount, array( 'currency' => $order->get_currency() ) ) ),
		'<strong><bdi>' . esc_html( $request->rma_code ) . '</bdi></strong>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup around an escaped code.
	);
	?>
</p>

<?php if ( '' !== ReturnOS_Credit::tax_note() ) : ?>
	<p><?php echo esc_html( ReturnOS_Credit::tax_note() ); ?></p>
<?php endif; ?>

<p style="font-size:20px;letter-spacing:1px"><strong><?php echo esc_html( $code ); ?></strong></p>

<p><?php esc_html_e( 'Enter this code at checkout. It works once, with the email address this was sent to.', 'boxback-returns-for-woocommerce' ); ?></p>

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
