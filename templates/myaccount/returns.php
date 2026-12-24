<?php
/**
 * My Account: the customer's returns.
 *
 * Override by copying to yourtheme/boxback/myaccount/returns.php
 *
 * @package ReturnOS
 *
 * Each request links to its status view, and pending or approved ones carry a
 * Cancel button.
 *
 * @var object[]   $requests   The customer's return requests.
 * @var WC_Order[] $returnable Orders that can still be returned.
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="returnos-ui returnos-account">
<?php if ( $requests ) : ?>
	<h2 class="returnos-heading"><?php esc_html_e( 'Your returns', 'boxback-returns-for-woocommerce' ); ?></h2>

	<div class="returnos-returns">
	<table class="woocommerce-orders-table returnos-table shop_table shop_table_responsive">
		<thead>
			<tr>
				<th><?php esc_html_e( 'RMA', 'boxback-returns-for-woocommerce' ); ?></th>
				<th><?php esc_html_e( 'Order', 'boxback-returns-for-woocommerce' ); ?></th>
				<th><?php esc_html_e( 'Items', 'boxback-returns-for-woocommerce' ); ?></th>
				<th><?php esc_html_e( 'Resolution', 'boxback-returns-for-woocommerce' ); ?></th>
				<th><?php esc_html_e( 'Status', 'boxback-returns-for-woocommerce' ); ?></th>
				<th><?php esc_html_e( 'Requested', 'boxback-returns-for-woocommerce' ); ?></th>
				<th><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'boxback-returns-for-woocommerce' ); ?></span></th>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( $requests as $returnos_request ) : ?>
				<tr>
					<td class="returnos-table__rma" data-title="<?php esc_attr_e( 'RMA', 'boxback-returns-for-woocommerce' ); ?>">
						<?php
						$returnos_status_url = class_exists( 'ReturnOS_Status' ) ? ReturnOS_Status::url( $returnos_request ) : '';

						if ( '' !== $returnos_status_url ) {
							printf( '<a href="%s"><bdi>%s</bdi></a>', esc_url( $returnos_status_url ), esc_html( $returnos_request->rma_code ) );
						} else {
							printf( '<bdi>%s</bdi>', esc_html( $returnos_request->rma_code ) );
						}
						?>
					</td>
					<td class="returnos-table__order" data-title="<?php esc_attr_e( 'Order', 'boxback-returns-for-woocommerce' ); ?>">
						<?php
						$returnos_order = wc_get_order( $returnos_request->order_id );

						if ( $returnos_order ) {
							printf(
								'<a href="%s"><bdi>#%s</bdi></a>',
								esc_url( $returnos_order->get_view_order_url() ),
								esc_html( $returnos_order->get_order_number() )
							);
						} else {
							echo '&mdash;';
						}
						?>
					</td>
					<td class="returnos-table__items" data-title="<?php esc_attr_e( 'Items', 'boxback-returns-for-woocommerce' ); ?>">
						<?php
						$returnos_names = array();

						foreach ( $returnos_request->items as $returnos_item ) {
							$returnos_names[] = ( class_exists( 'ReturnOS_Status' ) ? ReturnOS_Status::item_name_html( $returnos_item['name'] ) : esc_html( $returnos_item['name'] ) ) . ' × ' . (int) $returnos_item['qty'];
						}

						echo implode( ', ', $returnos_names ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each name escaped above; the quantity is an integer.
						?>
					</td>
					<td class="returnos-table__resolution" data-title="<?php esc_attr_e( 'Resolution', 'boxback-returns-for-woocommerce' ); ?>">
						<?php echo esc_html( class_exists( 'ReturnOS_Status' ) ? ReturnOS_Status::resolution_label( $returnos_request->resolution ) : $returnos_request->resolution ); ?>
					</td>
					<td class="returnos-table__status" data-title="<?php esc_attr_e( 'Status', 'boxback-returns-for-woocommerce' ); ?>">
						<span class="returnos-badge returnos-badge--<?php echo esc_attr( $returnos_request->status ); ?>">
							<?php echo esc_html( returnos_status_label( $returnos_request->status ) ); ?>
						</span>
					</td>
					<td class="returnos-table__date" data-title="<?php esc_attr_e( 'Requested', 'boxback-returns-for-woocommerce' ); ?>">
						<?php echo esc_html( date_i18n( get_option( 'date_format' ), strtotime( $returnos_request->created_at . ' UTC' ) ) ); ?>
					</td>
					<td class="returnos-table__actions" data-title="<?php esc_attr_e( 'Actions', 'boxback-returns-for-woocommerce' ); ?>">
						<?php if ( '' !== $returnos_status_url ) : ?>
							<a class="woocommerce-button button wp-element-button view" href="<?php echo esc_url( $returnos_status_url ); ?>"><?php esc_html_e( 'View', 'boxback-returns-for-woocommerce' ); ?></a>
						<?php endif; ?>
						<?php
						if ( class_exists( 'ReturnOS_Status' ) ) {
							echo ReturnOS_Status::cancel_form( $returnos_request, 'account' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built and escaped by ReturnOS_Status::cancel_form().
						}
						?>
					</td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
	</div>
<?php endif; ?>

<h2 class="returnos-heading"><?php esc_html_e( 'Start a return', 'boxback-returns-for-woocommerce' ); ?></h2>

<?php if ( ! $returnable ) : ?>
	<p class="woocommerce-info">
		<?php esc_html_e( 'None of your orders can be returned at the moment.', 'boxback-returns-for-woocommerce' ); ?>
	</p>
<?php else : ?>
	<ul class="returnos-orders">
		<?php foreach ( $returnable as $returnos_order ) : ?>
			<?php $returnos_days = ReturnOS_Account::days_left( $returnos_order ); ?>
			<li class="returnos-orders__item">
				<span class="returnos-orders__order">
					<span class="returnos-orders__title">
						<?php
						$returnos_html = ReturnOS_Account::bidi(
							/* translators: 1: order number, 2: order date */
							__( 'Order #%1$s — %2$s', 'boxback-returns-for-woocommerce' ),
							$returnos_order->get_order_number(),
							wc_format_datetime( $returnos_order->get_date_created() )
						);
						echo $returnos_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by ReturnOS_Account::bidi().
						?>
					</span>
					<?php if ( PHP_INT_MAX !== $returnos_days ) : ?>
						<small class="returnos-orders__days<?php echo $returnos_days <= 3 ? ' returnos-orders__days--soon' : ''; ?>">
							<?php
							printf(
								/* translators: %d: days remaining in the return window */
								esc_html( _n( '%d day left to return', '%d days left to return', $returnos_days, 'boxback-returns-for-woocommerce' ) ),
								(int) $returnos_days
							);
							?>
						</small>
					<?php endif; ?>
				</span>
				<a class="woocommerce-button button wp-element-button returnos-orders__action" href="<?php echo esc_url( ReturnOS_Account::request_url( $returnos_order->get_id() ) ); ?>">
					<?php esc_html_e( 'Request return', 'boxback-returns-for-woocommerce' ); ?>
					<span class="returnos-chevron returnos-chevron--forward" aria-hidden="true"></span>
				</a>
			</li>
		<?php endforeach; ?>
	</ul>
<?php endif; ?>
</div>
