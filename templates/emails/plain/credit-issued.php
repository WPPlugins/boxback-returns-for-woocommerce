<?php
/**
 * Shopper email, plain text: store credit issued.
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
 */

defined( 'ABSPATH' ) || exit;

echo '= ' . esc_html( $email_heading ) . " =\n\n";

printf(
	/* translators: 1: customer first name, 2: credit amount, 3: RMA code */
	esc_html__( 'Hi %1$s, here is your store credit of %2$s for return %3$s.', 'boxback-returns-for-woocommerce' ),
	esc_html( $order->get_billing_first_name() ),
	esc_html( wp_strip_all_tags( wc_price( $amount, array( 'currency' => $order->get_currency() ) ) ) ),
	esc_html( $request->rma_code )
);

if ( '' !== ReturnOS_Credit::tax_note() ) {
	echo "\n" . esc_html( ReturnOS_Credit::tax_note() );
}

echo "\n\n" . esc_html( $code ) . "\n\n";
echo esc_html__( 'Enter this code at checkout. It works once, with the email address this was sent to.', 'boxback-returns-for-woocommerce' ) . "\n";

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
