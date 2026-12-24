<?php
/**
 * Shopper email: return request received.
 *
 * Override by copying to yourtheme/woocommerce/emails/request-received.php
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

$returnos_withdrawal = empty( $request->meta['withdrawal'] ) ? null : $request->meta['withdrawal'];

do_action( 'woocommerce_email_header', $email_heading, $email ); ?>

<?php if ( $returnos_withdrawal ) : ?>
	<?php
	// The EU withdrawal acknowledgement: the statement and when it was made, as
	// the law asks, then where the goods go.
	$returnos_at = strtotime( $returnos_withdrawal['submitted_at'] );
	?>
	<p>
		<?php
		printf(
			/* translators: 1: customer first name, 2: order number */
			esc_html__( 'Hi %1$s, we have received your withdrawal from the contract for order #%2$s. This email is your confirmation.', 'boxback-returns-for-woocommerce' ),
			esc_html( $order->get_billing_first_name() ),
			esc_html( $order->get_order_number() )
		);
		?>
	</p>
	<p>
		<strong><?php esc_html_e( 'Your statement:', 'boxback-returns-for-woocommerce' ); ?></strong>
		<?php
		printf(
			/* translators: 1: customer name, 2: order number */
			esc_html__( '%1$s withdraws from the contract for order #%2$s.', 'boxback-returns-for-woocommerce' ),
			esc_html( $returnos_withdrawal['name'] ),
			esc_html( $order->get_order_number() )
		);
		?>
	</p>
	<p>
		<strong><?php esc_html_e( 'Received:', 'boxback-returns-for-woocommerce' ); ?></strong>
		<?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) . ' T', $returnos_at ) . ' (' . gmdate( 'Y-m-d H:i', $returnos_at ) . ' UTC)' ); ?>
	</p>
<?php else : ?>
	<p>
		<?php
		printf(
			/* translators: 1: customer first name, 2: RMA code */
			esc_html__( 'Hi %1$s, we have your return request %2$s and the store is reviewing it now.', 'boxback-returns-for-woocommerce' ),
			esc_html( $order->get_billing_first_name() ),
			'<strong><bdi>' . esc_html( $request->rma_code ) . '</bdi></strong>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup around an escaped code.
		);
		?>
	</p>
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

<?php if ( $returnos_withdrawal ) : ?>
	<?php if ( returnos_setting( 'return_address' ) ) : ?>
		<p>
			<strong><?php esc_html_e( 'Send the items to:', 'boxback-returns-for-woocommerce' ); ?></strong><br />
			<?php echo nl2br( esc_html( returnos_setting( 'return_address' ) ) ); ?>
		</p>
	<?php endif; ?>
	<p><?php esc_html_e( 'Please send the items back. Your refund follows within 14 days; the store may wait until the items arrive or you show they are on their way.', 'boxback-returns-for-woocommerce' ); ?></p>
<?php else : ?>
	<?php if ( $request->reason ) : ?>
		<p>
			<strong><?php esc_html_e( 'Reason:', 'boxback-returns-for-woocommerce' ); ?></strong>
			<?php echo esc_html( $request->reason ); ?>
		</p>
	<?php endif; ?>

	<p><?php esc_html_e( 'We will email you again as soon as the store has made a decision.', 'boxback-returns-for-woocommerce' ); ?></p>
<?php endif; ?>

<?php
returnos_get_template( 'emails/status-link.php', array( 'status_url' => isset( $status_url ) ? $status_url : '' ) );

if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}

do_action( 'woocommerce_email_footer', $email );
