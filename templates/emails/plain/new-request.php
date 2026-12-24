<?php
/**
 * Merchant email, plain text: a customer has requested a return.
 *
 * @package ReturnOS
 *
 * @var object   $request            Return request.
 * @var WC_Order $order              Order.
 * @var string   $email_heading      Heading.
 * @var string   $additional_content Merchant's extra paragraph.
 */

defined( 'ABSPATH' ) || exit;

echo '= ' . esc_html( $email_heading ) . " =\n\n";

printf(
	/* translators: 1: customer name, 2: order number */
	esc_html__( '%1$s wants to return items from order %2$s.', 'boxback-returns-for-woocommerce' ),
	esc_html( trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ) ),
	esc_html( $order->get_order_number() )
);

echo "\n\n";

foreach ( $request->items as $returnos_item ) {
	echo esc_html( $returnos_item['name'] ) . ' x ' . esc_html( $returnos_item['qty'] ) . "\n";
}

echo "\n" . esc_html__( 'RMA:', 'boxback-returns-for-woocommerce' ) . ' ' . esc_html( $request->rma_code ) . "\n";

if ( $request->reason ) {
	echo esc_html__( 'Reason:', 'boxback-returns-for-woocommerce' ) . ' ' . esc_html( $request->reason ) . "\n";
}

if ( $request->note ) {
	echo esc_html__( 'Customer note:', 'boxback-returns-for-woocommerce' ) . ' ' . esc_html( $request->note ) . "\n";
}

echo "\n" . esc_html__( 'Review this request:', 'boxback-returns-for-woocommerce' ) . ' ' . esc_url( returnos_admin_request_url( $request->id ) ) . "\n";

if ( $additional_content ) {
	echo "\n----------\n\n" . esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) ) . "\n";
}

echo "\n----------\n\n" . esc_html( wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES ) ) . "\n";
