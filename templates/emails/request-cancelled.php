<?php
/**
 * Shopper email: return cancelled.
 *
 * Override by copying to yourtheme/woocommerce/emails/request-cancelled.php
 *
 * @package ReturnOS
 *
 * @var object   $request            Return request.
 * @var WC_Order $order              Order.
 * @var string   $by                 Who cancelled: customer, merchant or ''.
 * @var string   $email_heading      Heading.
 * @var string   $additional_content Merchant's extra paragraph.
 * @var string   $status_url         Status page, or '' when there is none.
 * @var WC_Email $email              Email object.
 */

defined( 'ABSPATH' ) || exit;

do_action( 'woocommerce_email_header', $email_heading, $email ); ?>

<p>
	<?php
	if ( 'customer' === $by ) {
		printf(
			/* translators: 1: customer first name, 2: RMA code */
			esc_html__( 'Hi %1$s, as you asked, your return %2$s is cancelled.', 'boxback-returns-for-woocommerce' ),
			esc_html( $order->get_billing_first_name() ),
			'<strong><bdi>' . esc_html( $request->rma_code ) . '</bdi></strong>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup around an escaped code.
		);
	} else {
		printf(
			/* translators: 1: customer first name, 2: RMA code */
			esc_html__( 'Hi %1$s, your return %2$s has been cancelled.', 'boxback-returns-for-woocommerce' ),
			esc_html( $order->get_billing_first_name() ),
			'<strong><bdi>' . esc_html( $request->rma_code ) . '</bdi></strong>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup around an escaped code.
		);
	}
	?>
</p>

<p><?php esc_html_e( 'Nothing needs to be sent back. If this is not what you expected, reply to this email.', 'boxback-returns-for-woocommerce' ); ?></p>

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
