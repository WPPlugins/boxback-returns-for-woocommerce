<?php
/**
 * Shopper email, plain text: return approved.
 *
 * @package ReturnOS
 *
 * @var object   $request            Return request.
 * @var WC_Order $order              Order.
 * @var string   $email_heading      Heading.
 * @var string   $additional_content Merchant's extra paragraph.
 * @var string   $status_url         Status page, or '' when there is none.
 */

defined( 'ABSPATH' ) || exit;

$returnos_instructions = isset( $request->meta['instructions'] ) ? $request->meta['instructions'] : '';
$returnos_address      = returnos_setting( 'return_address' );
$returnos_amount       = isset( $request->meta['refund_amount'] ) ? $request->meta['refund_amount'] : '';
$returnos_label_url    = class_exists( 'ReturnOS_Status' ) ? ReturnOS_Status::label_url( $request ) : '';

echo '= ' . esc_html( $email_heading ) . " =\n\n";

printf(
	/* translators: 1: customer first name, 2: RMA code */
	esc_html__( 'Good news %1$s — your return %2$s has been approved.', 'boxback-returns-for-woocommerce' ),
	esc_html( $order->get_billing_first_name() ),
	esc_html( $request->rma_code )
);

echo "\n\n";

foreach ( $request->items as $returnos_item ) {
	echo esc_html( $returnos_item['name'] ) . ' x ' . esc_html( $returnos_item['qty'] ) . "\n";
}

/**
 * Under the items in a shopper email: room for what an option adds (an
 * exchange's coupon, deduction and refunded items).
 *
 * @param object   $request    Return request.
 * @param WC_Order $order      Order.
 * @param bool     $plain_text Whether the email is plain text.
 */
do_action( 'returnos_email_after_items', $request, $order, true );

echo "\n" . esc_html__( 'Order:', 'boxback-returns-for-woocommerce' ) . ' ' . esc_html( $order->get_order_number() ) . "\n";

if ( '' !== $returnos_amount ) {
	echo esc_html__( 'Refund amount:', 'boxback-returns-for-woocommerce' ) . ' ' . esc_html( wp_strip_all_tags( wc_price( $returnos_amount, array( 'currency' => $order->get_currency() ) ) ) ) . "\n";
}

if ( 'awaiting_payout' === $request->status ) {
	echo "\n";
	printf(
		/* translators: %d: number of business days */
		esc_html__( 'Because this order was not paid by card, the store will transfer your refund manually within %d business days.', 'boxback-returns-for-woocommerce' ),
		(int) returnos_setting( 'payout_days' )
	);
	echo "\n";
}

if ( $returnos_instructions || $returnos_label_url ) {
	echo "\n" . esc_html__( 'How to send it back', 'boxback-returns-for-woocommerce' ) . "\n";
}

if ( $returnos_label_url ) {
	echo esc_html__( 'Download your return label:', 'boxback-returns-for-woocommerce' ) . ' ' . esc_url( $returnos_label_url ) . "\n";
}

if ( $returnos_instructions ) {
	echo esc_html( wp_strip_all_tags( wptexturize( $returnos_instructions ) ) ) . "\n";
}

if ( $returnos_address ) {
	echo "\n" . esc_html__( 'Return address', 'boxback-returns-for-woocommerce' ) . "\n";
	echo esc_html( wp_strip_all_tags( wptexturize( $returnos_address ) ) ) . "\n";
}

if ( ! empty( $status_url ) ) {
	echo "\n" . esc_html__( 'Track your return:', 'boxback-returns-for-woocommerce' ) . ' ' . esc_url( $status_url ) . "\n";
}

if ( $additional_content ) {
	echo "\n----------\n\n" . esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) ) . "\n";
}

echo "\n----------\n\n" . esc_html( wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES ) ) . "\n";
