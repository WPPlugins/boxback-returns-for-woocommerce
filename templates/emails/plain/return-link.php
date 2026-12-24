<?php
/**
 * Shopper email, plain text: a link to start a return.
 *
 * @package ReturnOS
 *
 * @var WC_Order $order              Order.
 * @var string   $link               Signed link to the return form.
 * @var string   $email_heading      Heading.
 * @var string   $additional_content Merchant's extra paragraph.
 * @var string   $status_url         Status page, or '' when there is none.
 */

defined( 'ABSPATH' ) || exit;

echo '= ' . esc_html( $email_heading ) . " =\n\n";

printf(
	/* translators: 1: customer first name, 2: order number */
	esc_html__( 'Hi %1$s, here is your link to return items from order #%2$s.', 'boxback-returns-for-woocommerce' ),
	esc_html( $order->get_billing_first_name() ),
	esc_html( $order->get_order_number() )
);

echo "\n\n" . esc_url( $link ) . "\n\n";

echo esc_html__( 'The link works for 24 hours. If you did not ask for it, you can ignore this email.', 'boxback-returns-for-woocommerce' ) . "\n";

if ( ! empty( $status_url ) ) {
	echo "\n" . esc_html__( 'Track your return:', 'boxback-returns-for-woocommerce' ) . ' ' . esc_url( $status_url ) . "\n";
}

if ( $additional_content ) {
	echo "\n----------\n\n" . esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) ) . "\n";
}

echo "\n----------\n\n" . esc_html( wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES ) ) . "\n";
