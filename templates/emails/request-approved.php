<?php
/**
 * Shopper email: return approved.
 *
 * Override by copying to yourtheme/woocommerce/emails/request-approved.php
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

$returnos_instructions = isset( $request->meta['instructions'] ) ? $request->meta['instructions'] : '';
$returnos_address      = returnos_setting( 'return_address' );
$returnos_amount       = isset( $request->meta['refund_amount'] ) ? $request->meta['refund_amount'] : '';
$returnos_manual       = 'awaiting_payout' === $request->status;
$returnos_label_url    = class_exists( 'ReturnOS_Status' ) ? ReturnOS_Status::label_url( $request ) : '';

do_action( 'woocommerce_email_header', $email_heading, $email ); ?>

<p>
	<?php
	printf(
		/* translators: 1: customer first name, 2: RMA code */
		esc_html__( 'Good news %1$s — your return %2$s has been approved.', 'boxback-returns-for-woocommerce' ),
		esc_html( $order->get_billing_first_name() ),
		'<strong><bdi>' . esc_html( $request->rma_code ) . '</bdi></strong>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup around an escaped code.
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

/**
 * Under the items in a shopper email: room for what an option adds (an
 * exchange's coupon, deduction and refunded items).
 *
 * @param object   $request    Return request.
 * @param WC_Order $order      Order.
 * @param bool     $plain_text Whether the email is plain text.
 */
do_action( 'returnos_email_after_items', $request, $order, false );
?>

<?php if ( '' !== $returnos_amount ) : ?>
	<p>
		<strong><?php esc_html_e( 'Refund amount:', 'boxback-returns-for-woocommerce' ); ?></strong>
		<?php echo wp_kses_post( wc_price( $returnos_amount, array( 'currency' => $order->get_currency() ) ) ); ?>
	</p>
<?php endif; ?>

<?php if ( $returnos_manual ) : ?>
	<p>
		<?php
		printf(
			/* translators: %d: number of business days */
			esc_html__( 'Because this order was not paid by card, the store will transfer your refund manually within %d business days.', 'boxback-returns-for-woocommerce' ),
			(int) returnos_setting( 'payout_days' )
		);
		?>
	</p>
<?php endif; ?>

<?php if ( $returnos_instructions || $returnos_label_url ) : ?>
	<h2><?php esc_html_e( 'How to send it back', 'boxback-returns-for-woocommerce' ); ?></h2>
<?php endif; ?>

<?php if ( $returnos_label_url ) : ?>
	<p><a href="<?php echo esc_url( $returnos_label_url ); ?>"><?php esc_html_e( 'Download your return label', 'boxback-returns-for-woocommerce' ); ?></a></p>
<?php endif; ?>

<?php if ( $returnos_instructions ) : ?>
	<?php echo wp_kses_post( wpautop( wptexturize( $returnos_instructions ) ) ); ?>
<?php endif; ?>

<?php if ( $returnos_address ) : ?>
	<h2><?php esc_html_e( 'Return address', 'boxback-returns-for-woocommerce' ); ?></h2>
	<?php echo wp_kses_post( wpautop( wptexturize( $returnos_address ) ) ); ?>
<?php endif; ?>

<?php
returnos_get_template( 'emails/status-link.php', array( 'status_url' => isset( $status_url ) ? $status_url : '' ) );

if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}

do_action( 'woocommerce_email_footer', $email );
