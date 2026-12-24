<?php
/**
 * Shopper email: a link to start a return, for a customer without an account.
 *
 * Override by copying to yourtheme/woocommerce/emails/return-link.php
 *
 * @package ReturnOS
 *
 * @var WC_Order $order              Order.
 * @var string   $link               Signed link to the return form.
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
		/* translators: 1: customer first name, 2: order number */
		esc_html__( 'Hi %1$s, here is your link to return items from order #%2$s.', 'boxback-returns-for-woocommerce' ),
		esc_html( $order->get_billing_first_name() ),
		esc_html( $order->get_order_number() )
	);
	?>
</p>

<p><a class="button" href="<?php echo esc_url( $link ); ?>"><?php esc_html_e( 'Choose what to return', 'boxback-returns-for-woocommerce' ); ?></a></p>

<p><?php esc_html_e( 'The link works for 24 hours. If you did not ask for it, you can ignore this email.', 'boxback-returns-for-woocommerce' ); ?></p>

<?php
returnos_get_template( 'emails/status-link.php', array( 'status_url' => isset( $status_url ) ? $status_url : '' ) );

if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}

do_action( 'woocommerce_email_footer', $email );
