<?php
/**
 * Merchant email: a customer has requested a return.
 *
 * Override by copying to yourtheme/woocommerce/emails/new-request.php
 *
 * @package ReturnOS
 *
 * @var object   $request            Return request.
 * @var WC_Order $order              Order.
 * @var string   $email_heading      Heading.
 * @var string   $additional_content Merchant's extra paragraph.
 * @var WC_Email $email              Email object.
 */

defined( 'ABSPATH' ) || exit;

do_action( 'woocommerce_email_header', $email_heading, $email ); ?>

<p>
	<?php
	printf(
		/* translators: 1: customer name, 2: order number */
		esc_html__( '%1$s wants to return items from order %2$s.', 'boxback-returns-for-woocommerce' ),
		esc_html( trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ) ),
		esc_html( $order->get_order_number() )
	);
	?>
</p>

<?php
returnos_get_template(
	'emails/items-table.php',
	array(
		'request' => $request,
		'order'   => $order,
	)
);
?>

<?php if ( $request->reason ) : ?>
	<p><strong><?php esc_html_e( 'Reason:', 'boxback-returns-for-woocommerce' ); ?></strong> <?php echo esc_html( $request->reason ); ?></p>
<?php endif; ?>

<?php if ( $request->note ) : ?>
	<p><strong><?php esc_html_e( 'Customer note:', 'boxback-returns-for-woocommerce' ); ?></strong> <?php echo esc_html( $request->note ); ?></p>
<?php endif; ?>

<p>
	<a href="<?php echo esc_url( returnos_admin_request_url( $request->id ) ); ?>">
		<?php esc_html_e( 'Review this request →', 'boxback-returns-for-woocommerce' ); ?>
	</a>
</p>

<?php
if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}

do_action( 'woocommerce_email_footer', $email );
