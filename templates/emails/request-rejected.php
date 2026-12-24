<?php
/**
 * Shopper email: return declined.
 *
 * Override by copying to yourtheme/woocommerce/emails/request-rejected.php
 *
 * @package ReturnOS
 *
 * @var object   $request            Return request.
 * @var WC_Order $order              Order.
 * @var string   $email_heading      Heading.
 * @var string   $additional_content Merchant's extra paragraph.
 * @var string   $status_url         Status page, or '' when there is none.
 * @var WC_Email $email              Email object.
 */

defined( 'ABSPATH' ) || exit;

$returnos_explanation = isset( $request->meta['decision_note'] ) ? $request->meta['decision_note'] : '';

do_action( 'woocommerce_email_header', $email_heading, $email ); ?>

<p>
	<?php
	printf(
		/* translators: 1: customer first name, 2: RMA code */
		esc_html__( 'Hi %1$s, the store was not able to accept your return request %2$s.', 'boxback-returns-for-woocommerce' ),
		esc_html( $order->get_billing_first_name() ),
		'<strong><bdi>' . esc_html( $request->rma_code ) . '</bdi></strong>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup around an escaped code.
	);
	?>
</p>

<?php if ( $returnos_explanation ) : ?>
	<?php echo wp_kses_post( wpautop( wptexturize( $returnos_explanation ) ) ); ?>
<?php endif; ?>

<?php
returnos_get_template(
	'emails/items-table.php',
	array(
		'request' => $request,
		'order'   => $order,
	)
);
?>

<p><?php esc_html_e( 'If you think this is a mistake, reply to this email and the store will take another look.', 'boxback-returns-for-woocommerce' ); ?></p>

<?php
returnos_get_template( 'emails/status-link.php', array( 'status_url' => isset( $status_url ) ? $status_url : '' ) );

if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}

do_action( 'woocommerce_email_footer', $email );
