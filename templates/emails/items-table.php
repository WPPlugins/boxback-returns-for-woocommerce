<?php
/**
 * The list of items on a return request, shared by every HTML email.
 *
 * @package ReturnOS
 *
 * @var object   $request Return request.
 * @var WC_Order $order   Order.
 */

defined( 'ABSPATH' ) || exit;

$returnos_align = is_rtl() ? 'right' : 'left';
$returnos_end   = is_rtl() ? 'left' : 'right';
$returnos_cell  = 'padding:10px 12px;border-bottom:1px solid #ecebe7;';
?>
<table cellspacing="0" cellpadding="0" border="0" style="width:100%;border:1px solid #ecebe7;border-radius:10px;border-collapse:separate;margin-bottom:20px;overflow:hidden">
	<thead>
		<tr>
			<th scope="col" style="<?php echo esc_attr( $returnos_cell ); ?>background:#f7f6f3;color:#5f5e5a;font-weight:500;font-size:13px;text-align:<?php echo esc_attr( $returnos_align ); ?>"><?php esc_html_e( 'Item', 'boxback-returns-for-woocommerce' ); ?></th>
			<th scope="col" style="<?php echo esc_attr( $returnos_cell ); ?>background:#f7f6f3;color:#5f5e5a;font-weight:500;font-size:13px;text-align:<?php echo esc_attr( $returnos_end ); ?>"><?php esc_html_e( 'Quantity', 'boxback-returns-for-woocommerce' ); ?></th>
		</tr>
	</thead>
	<tbody>
		<?php foreach ( $request->items as $returnos_item ) : ?>
			<tr>
				<td style="<?php echo esc_attr( $returnos_cell ); ?>text-align:<?php echo esc_attr( $returnos_align ); ?>"><?php echo esc_html( $returnos_item['name'] ); ?></td>
				<td style="<?php echo esc_attr( $returnos_cell ); ?>text-align:<?php echo esc_attr( $returnos_end ); ?>"><?php echo esc_html( $returnos_item['qty'] ); ?></td>
			</tr>
		<?php endforeach; ?>
	</tbody>
	<tfoot>
		<tr>
			<th scope="row" style="padding:10px 12px;color:#5f5e5a;font-weight:500;text-align:<?php echo esc_attr( $returnos_align ); ?>"><?php esc_html_e( 'Order', 'boxback-returns-for-woocommerce' ); ?></th>
			<td style="padding:10px 12px;text-align:<?php echo esc_attr( $returnos_end ); ?>"><bdi>#<?php echo esc_html( $order->get_order_number() ); ?></bdi></td>
		</tr>
	</tfoot>
</table>
