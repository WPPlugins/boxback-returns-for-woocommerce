<?php
/**
 * Shopper email, plain text: return request received.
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

$returnos_withdrawal = empty( $request->meta['withdrawal'] ) ? null : $request->meta['withdrawal'];

echo '= ' . esc_html( $email_heading ) . " =\n\n";

if ( $returnos_withdrawal ) {
	$returnos_at = strtotime( $returnos_withdrawal['submitted_at'] );

	printf(
		/* translators: 1: customer first name, 2: order number */
		esc_html__( 'Hi %1$s, we have received your withdrawal from the contract for order #%2$s. This email is your confirmation.', 'boxback-returns-for-woocommerce' ),
		esc_html( $order->get_billing_first_name() ),
		esc_html( $order->get_order_number() )
	);

	echo "\n\n" . esc_html__( 'Your statement:', 'boxback-returns-for-woocommerce' ) . ' ';
	printf(
		/* translators: 1: customer name, 2: order number */
		esc_html__( '%1$s withdraws from the contract for order #%2$s.', 'boxback-returns-for-woocommerce' ),
		esc_html( $returnos_withdrawal['name'] ),
		esc_html( $order->get_order_number() )
	);
	echo "\n" . esc_html__( 'Received:', 'boxback-returns-for-woocommerce' ) . ' ' . esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) . ' T', $returnos_at ) . ' (' . gmdate( 'Y-m-d H:i', $returnos_at ) . ' UTC)' );
} else {
	printf(
		/* translators: 1: customer first name, 2: RMA code */
		esc_html__( 'Hi %1$s, we have your return request %2$s and the store is reviewing it now.', 'boxback-returns-for-woocommerce' ),
		esc_html( $order->get_billing_first_name() ),
		esc_html( $request->rma_code )
	);
}

echo "\n\n";

foreach ( $request->items as $returnos_item ) {
	echo esc_html( $returnos_item['name'] ) . ' x ' . esc_html( $returnos_item['qty'] ) . "\n";
}

echo "\n" . esc_html__( 'Order:', 'boxback-returns-for-woocommerce' ) . ' ' . esc_html( $order->get_order_number() ) . "\n";

if ( $returnos_withdrawal ) {
	if ( returnos_setting( 'return_address' ) ) {
		echo "\n" . esc_html__( 'Send the items to:', 'boxback-returns-for-woocommerce' ) . "\n" . esc_html( returnos_setting( 'return_address' ) ) . "\n";
	}

	echo "\n" . esc_html__( 'Please send the items back. Your refund follows within 14 days; the store may wait until the items arrive or you show they are on their way.', 'boxback-returns-for-woocommerce' ) . "\n";
} else {
	if ( $request->reason ) {
		echo esc_html__( 'Reason:', 'boxback-returns-for-woocommerce' ) . ' ' . esc_html( $request->reason ) . "\n";
	}

	echo "\n" . esc_html__( 'We will email you again as soon as the store has made a decision.', 'boxback-returns-for-woocommerce' ) . "\n";
}

if ( ! empty( $status_url ) ) {
	echo "\n" . esc_html__( 'Track your return:', 'boxback-returns-for-woocommerce' ) . ' ' . esc_url( $status_url ) . "\n";
}

if ( $additional_content ) {
	echo "\n----------\n\n" . esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) ) . "\n";
}

echo "\n----------\n\n" . esc_html( wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES ) ) . "\n";
