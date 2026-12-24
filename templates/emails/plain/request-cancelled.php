<?php
/**
 * Shopper email, plain text: return cancelled.
 *
 * @package ReturnOS
 *
 * @var object   $request            Return request.
 * @var WC_Order $order              Order.
 * @var string   $by                 Who cancelled: customer, merchant or ''.
 * @var string   $email_heading      Heading.
 * @var string   $additional_content Merchant's extra paragraph.
 * @var string   $status_url         Status page, or '' when there is none.
 */

defined( 'ABSPATH' ) || exit;

echo '= ' . esc_html( $email_heading ) . " =\n\n";

if ( 'customer' === $by ) {
	printf(
		/* translators: 1: customer first name, 2: RMA code */
		esc_html__( 'Hi %1$s, as you asked, your return %2$s is cancelled.', 'boxback-returns-for-woocommerce' ),
		esc_html( $order->get_billing_first_name() ),
		esc_html( $request->rma_code )
	);
} else {
	printf(
		/* translators: 1: customer first name, 2: RMA code */
		esc_html__( 'Hi %1$s, your return %2$s has been cancelled.', 'boxback-returns-for-woocommerce' ),
		esc_html( $order->get_billing_first_name() ),
		esc_html( $request->rma_code )
	);
}

echo "\n\n" . esc_html__( 'Nothing needs to be sent back. If this is not what you expected, reply to this email.', 'boxback-returns-for-woocommerce' ) . "\n";

echo "\n";

foreach ( $request->items as $returnos_item ) {
	echo esc_html( $returnos_item['name'] ) . ' x ' . esc_html( $returnos_item['qty'] ) . "\n";
}

echo "\n" . esc_html__( 'Order:', 'boxback-returns-for-woocommerce' ) . ' ' . esc_html( $order->get_order_number() ) . "\n";

if ( ! empty( $status_url ) ) {
	echo "\n" . esc_html__( 'Track your return:', 'boxback-returns-for-woocommerce' ) . ' ' . esc_url( $status_url ) . "\n";
}

if ( $additional_content ) {
	echo "\n----------\n\n" . esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) ) . "\n";
}

echo "\n----------\n\n" . esc_html( wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES ) ) . "\n";
