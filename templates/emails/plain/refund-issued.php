<?php
/**
 * Shopper email, plain text: refund issued.
 *
 * @package ReturnOS
 *
 * @var object   $request            Return request.
 * @var WC_Order $order              Order.
 * @var string   $amount             Refund amount.
 * @var bool     $api_refund         Whether it went back through the payment method.
 * @var string   $email_heading      Heading.
 * @var string   $additional_content Merchant's extra paragraph.
 * @var string   $status_url         Status page, or '' when there is none.
 */

defined( 'ABSPATH' ) || exit;

echo '= ' . esc_html( $email_heading ) . " =\n\n";

printf(
	/* translators: 1: customer first name, 2: refund amount, 3: RMA code */
	esc_html__( 'Hi %1$s, we have sent your refund of %2$s for return %3$s.', 'boxback-returns-for-woocommerce' ),
	esc_html( $order->get_billing_first_name() ),
	esc_html( wp_strip_all_tags( wc_price( $amount, array( 'currency' => $order->get_currency() ) ) ) ),
	esc_html( $request->rma_code )
);

echo "\n";

if ( $api_refund ) {
	echo "\n" . esc_html__( 'It goes back to the payment method you used, and can take a few business days to show on your statement.', 'boxback-returns-for-woocommerce' ) . "\n";
}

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
