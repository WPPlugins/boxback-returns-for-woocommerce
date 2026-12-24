<?php
/**
 * My Account: the return request form for one order.
 *
 * Override by copying to yourtheme/boxback/myaccount/form-request-return.php
 *
 * @package ReturnOS
 *
 * @var WC_Order $order   Order being returned from.
 * @var array    $items   Eligible line items, keyed by item ID.
 * @var string[] $reasons Reason options.
 * @var array    $token   Optional. A guest's signed link fields, carried as hidden inputs.
 * @var string   $cancel_url Optional. Where Cancel leads; My Account returns by default.
 */

defined( 'ABSPATH' ) || exit;

// What the shopper may ask for. Each option's own extras (an exchange's swap
// rows, search and price check) come in through the returnos_request_form_* hooks.
$returnos_choices  = ReturnOS_Account::resolution_choices( $items );
$returnos_exchange = isset( $returnos_choices['exchange'] );
$returnos_step     = 0;

// After "Check price", or a post that was refused: the shopper's choices again.
$returnos_posted = ReturnOS_Account::posted();
$returnos_posted = isset( $returnos_posted['order_id'] ) && (int) $returnos_posted['order_id'] === (int) $order->get_id() ? $returnos_posted : array();
$returnos_qty    = isset( $returnos_posted['qty'] ) ? (array) $returnos_posted['qty'] : array();

if ( ! empty( $returnos_posted['resolution'] ) && isset( $returnos_choices[ $returnos_posted['resolution'] ] ) ) {
	$returnos_default = $returnos_posted['resolution'];
} else {
	/**
	 * The option the request form picks to begin with.
	 *
	 * @param string $resolution Resolution picked by default.
	 * @param array  $choices    Resolution => label, as offered.
	 */
	$returnos_default = (string) apply_filters( 'returnos_request_form_resolution', 'refund', $returnos_choices );
	$returnos_default = isset( $returnos_choices[ $returnos_default ] ) ? $returnos_default : 'refund';
}
?>
<div class="returnos-ui returnos-request">

<h2 class="returnos-request__title">
	<?php
	$returnos_html = ReturnOS_Account::bidi(
		/* translators: %s: order number */
		__( 'Return items from order #%s', 'boxback-returns-for-woocommerce' ),
		$order->get_order_number()
	);
	echo $returnos_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by ReturnOS_Account::bidi().
	?>
</h2>

<?php
/**
 * Above the request form, outside it: room for a form of its own (an
 * exchange's catalog search).
 *
 * @param WC_Order $order   Order.
 * @param array    $items   Eligible items.
 * @param array    $choices Resolution => label, as offered.
 */
do_action( 'returnos_request_form_before', $order, $items, $returnos_choices );
?>

<form method="post" enctype="multipart/form-data" class="returnos-request-form">
	<?php wp_nonce_field( 'returnos_create_request', 'returnos_nonce' ); ?>
	<input type="hidden" name="returnos_order_id" value="<?php echo esc_attr( $order->get_id() ); ?>" />
	<?php foreach ( ( isset( $token ) ? (array) $token : array() ) as $returnos_field => $returnos_value ) : ?>
		<input type="hidden" name="<?php echo esc_attr( $returnos_field ); ?>" value="<?php echo esc_attr( $returnos_value ); ?>" />
	<?php endforeach; ?>

	<section class="returnos-step returnos-step--items">
		<h3 class="returnos-step__title">
			<span class="returnos-step__num" aria-hidden="true"><?php echo esc_html( (string) ++$returnos_step ); ?></span>
			<?php esc_html_e( 'Pick items', 'boxback-returns-for-woocommerce' ); ?>
		</h3>

		<ul class="returnos-items">
			<?php foreach ( $items as $returnos_item_id => $returnos_row ) : ?>
				<?php
				$returnos_line    = $returnos_row['item'];
				$returnos_product = $returnos_line->get_product();
				$returnos_meta    = array();

				foreach ( $returnos_line->get_formatted_meta_data() as $returnos_meta_row ) {
					$returnos_meta[] = wp_specialchars_decode( wp_strip_all_tags( $returnos_meta_row->display_key ) . ': ' . trim( wp_strip_all_tags( $returnos_meta_row->display_value ) ), ENT_QUOTES );
				}
				?>
				<li class="returnos-item<?php echo $returnos_exchange ? ' returnos-item--swap' : ''; ?>">
					<span class="returnos-item__media">
						<?php
						// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WooCommerce builds and escapes the image markup.
						echo $returnos_product ? $returnos_product->get_image( 'woocommerce_gallery_thumbnail', array( 'alt' => '' ) ) : wc_placeholder_img( 'woocommerce_gallery_thumbnail', array( 'alt' => '' ) );
						?>
					</span>

					<span class="returnos-item__body">
						<span class="returnos-item__name"><?php echo ReturnOS_Status::item_name_html( $returnos_line->get_name() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by ReturnOS_Status::item_name_html(). ?></span>
						<?php if ( $returnos_meta ) : ?>
							<span class="returnos-item__meta"><?php echo esc_html( implode( ', ', $returnos_meta ) ); ?></span>
						<?php endif; ?>
						<span class="returnos-item__price"><?php echo wp_kses_post( wc_price( $order->get_item_total( $returnos_line, true ), array( 'currency' => $order->get_currency() ) ) ); ?></span>
					</span>

					<span class="returnos-item__qty">
						<span class="returnos-item__qty-label" aria-hidden="true"><?php esc_html_e( 'Quantity to return', 'boxback-returns-for-woocommerce' ); ?></span>
						<label class="screen-reader-text" for="returnos_qty_<?php echo esc_attr( $returnos_item_id ); ?>">
							<?php
							printf(
								/* translators: %s: product name */
								esc_html__( 'Quantity of %s to return', 'boxback-returns-for-woocommerce' ),
								ReturnOS_Status::item_name_html( $returnos_line->get_name() ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by ReturnOS_Status::item_name_html().
							);
							?>
						</label>
						<span class="returnos-stepper" data-returnos-less="<?php esc_attr_e( 'Decrease quantity', 'boxback-returns-for-woocommerce' ); ?>" data-returnos-more="<?php esc_attr_e( 'Increase quantity', 'boxback-returns-for-woocommerce' ); ?>">
							<select id="returnos_qty_<?php echo esc_attr( $returnos_item_id ); ?>" name="returnos_qty[<?php echo esc_attr( $returnos_item_id ); ?>]">
								<?php $returnos_picked = isset( $returnos_qty[ $returnos_item_id ] ) ? (int) $returnos_qty[ $returnos_item_id ] : 0; ?>
								<?php for ( $returnos_n = 0; $returnos_n <= $returnos_row['remaining']; $returnos_n++ ) : ?>
									<option value="<?php echo esc_attr( $returnos_n ); ?>"<?php selected( $returnos_picked, $returnos_n ); ?>><?php echo esc_html( $returnos_n ); ?></option>
								<?php endfor; ?>
							</select>
						</span>
						<small class="returnos-item__of">
							<?php
							printf(
								/* translators: %d: quantity available to return */
								esc_html__( 'of %d', 'boxback-returns-for-woocommerce' ),
								(int) $returnos_row['remaining']
							);
							?>
						</small>
					</span>

					<?php
					/**
					 * Inside one item card, after its quantity: room for an option's
					 * own row (an exchange's "swap for").
					 *
					 * @param int      $item_id Line item ID.
					 * @param array    $row     Eligible item: item, remaining.
					 * @param WC_Order $order   Order.
					 * @param array    $choices Resolution => label, as offered.
					 */
					do_action( 'returnos_request_form_item_after', $returnos_item_id, $returnos_row, $order, $returnos_choices );
					?>
				</li>
			<?php endforeach; ?>
		</ul>
	</section>

	<section class="returnos-step returnos-step--why">
		<h3 class="returnos-step__title" id="returnos_why">
			<span class="returnos-step__num" aria-hidden="true"><?php echo esc_html( (string) ++$returnos_step ); ?></span>
			<?php esc_html_e( 'Why are you returning these?', 'boxback-returns-for-woocommerce' ); ?>
		</h3>

		<?php if ( $reasons ) : ?>
			<p class="form-row">
				<select id="returnos_reason" name="returnos_reason" class="woocommerce-Input" aria-labelledby="returnos_why">
					<option value=""><?php esc_html_e( 'Choose a reason', 'boxback-returns-for-woocommerce' ); ?></option>
					<?php foreach ( $reasons as $returnos_reason ) : ?>
						<option value="<?php echo esc_attr( $returnos_reason ); ?>"<?php selected( isset( $returnos_posted['reason'] ) ? $returnos_posted['reason'] : '', $returnos_reason ); ?>><?php echo esc_html( $returnos_reason ); ?></option>
					<?php endforeach; ?>
				</select>
			</p>
		<?php endif; ?>

		<p class="form-row">
			<label for="returnos_note"><?php esc_html_e( 'Anything the store should know? (optional)', 'boxback-returns-for-woocommerce' ); ?></label>
			<textarea id="returnos_note" name="returnos_note" rows="4" class="woocommerce-Input input-text"><?php echo esc_textarea( isset( $returnos_posted['note'] ) ? $returnos_posted['note'] : '' ); ?></textarea>
		</p>

		<?php if ( 'yes' === returnos_setting( 'allow_photo' ) ) : ?>
			<p class="form-row returnos-drop">
				<label for="returnos_photo"><?php esc_html_e( 'Add a photo (optional)', 'boxback-returns-for-woocommerce' ); ?></label>
				<span class="returnos-drop__zone">
					<span class="returnos-drop__icon" aria-hidden="true">
						<svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" focusable="false"><rect x="3" y="4.5" width="18" height="15" rx="2"/><circle cx="9" cy="10" r="1.75"/><path d="m21 16-5-5-8.5 8.5"/></svg>
					</span>
					<span class="returnos-drop__prompt" aria-hidden="true"><?php esc_html_e( 'Drop a photo here, or click to choose one', 'boxback-returns-for-woocommerce' ); ?></span>
					<input type="file" id="returnos_photo" name="returnos_photo" accept="image/jpeg,image/png,image/webp" />
					<span class="returnos-drop__name" aria-live="polite"></span>
				</span>
				<span class="description"><?php esc_html_e( 'JPG, PNG or WebP, up to 5 MB. Helpful if something arrived damaged.', 'boxback-returns-for-woocommerce' ); ?></span>
			</p>
		<?php endif; ?>
	</section>

	<?php if ( count( $returnos_choices ) > 1 ) : ?>
		<fieldset class="returnos-step returnos-resolution">
			<legend class="returnos-step__title">
				<span class="returnos-step__num" aria-hidden="true"><?php echo esc_html( (string) ++$returnos_step ); ?></span>
				<?php esc_html_e( 'What would you like?', 'boxback-returns-for-woocommerce' ); ?>
			</legend>
			<div class="returnos-options">
				<?php foreach ( $returnos_choices as $returnos_key => $returnos_label ) : ?>
					<p class="returnos-resolution__choice">
						<label class="returnos-option__card">
							<input type="radio" class="returnos-option__input" name="returnos_resolution" value="<?php echo esc_attr( $returnos_key ); ?>" <?php checked( $returnos_key, $returnos_default ); ?> />
							<?php $returnos_icon = ReturnOS_Account::resolution_icon( $returnos_key ); ?>
							<?php if ( '' !== $returnos_icon ) : ?>
								<span class="returnos-option__icon"><?php echo $returnos_icon; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed SVG markup from ReturnOS_Account::resolution_icon(). ?></span>
							<?php endif; ?>
							<span class="returnos-option__label"><?php echo esc_html( $returnos_label ); ?></span>
						</label>
					</p>
				<?php endforeach; ?>
			</div>
		</fieldset>
	<?php else : ?>
		<input type="hidden" name="returnos_resolution" value="<?php echo esc_attr( (string) key( $returnos_choices ) ); ?>" />
	<?php endif; ?>

	<?php
	/**
	 * Short notes under the choices, such as an add-on's restocking fee, so
	 * the shopper knows before sending. Plain text.
	 *
	 * @param string[] $notes Notes.
	 * @param WC_Order $order Order.
	 * @param array    $items Eligible items.
	 */
	$returnos_notes = array_filter( array_map( 'strval', (array) apply_filters( 'returnos_request_form_notes', array(), $order, $items ) ) );
	?>
	<?php if ( $returnos_notes ) : ?>
		<ul class="returnos-notes">
			<?php foreach ( $returnos_notes as $returnos_note ) : ?>
				<li><?php echo esc_html( $returnos_note ); ?></li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>

	<?php
	/**
	 * After "What would you like?", before Send: room for an option's own
	 * fields (an exchange's coupon, "Check price" and its summary).
	 *
	 * @param WC_Order $order   Order.
	 * @param array    $items   Eligible items.
	 * @param array    $choices Resolution => label, as offered.
	 */
	do_action( 'returnos_request_form_resolution_after', $order, $items, $returnos_choices );
	?>

	<p class="form-row returnos-actions">
		<button type="submit" name="returnos_submit" value="1" class="woocommerce-Button button wp-element-button returnos-actions__submit">
			<?php esc_html_e( 'Send return request', 'boxback-returns-for-woocommerce' ); ?>
		</button>
		<a class="returnos-cancel" href="<?php echo esc_url( isset( $cancel_url ) ? $cancel_url : returnos_account_url() ); ?>">
			<?php esc_html_e( 'Cancel', 'boxback-returns-for-woocommerce' ); ?>
		</a>
	</p>
</form>

</div>
