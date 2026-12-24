<?php
/**
 * The store-credit resolution: pays a request out as a one-use coupon.
 *
 * See ReturnOS_Credit for the code, the lookup and why a retry is safe.
 *
 * @package ReturnOS
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pays a request out as a one-use coupon.
 */
class ReturnOS_Payout_Credit implements ReturnOS_Payout_Handler {

	/**
	 * Make the coupon, or find the one a first attempt made.
	 *
	 * @param object   $request Request row, already `paying`.
	 * @param WC_Order $order   Live order.
	 * @param array    $quote   ReturnOS_Refund::calculate() result.
	 * @param array    $args    Pay arguments.
	 * @return array|WP_Error
	 */
	public function pay( $request, WC_Order $order, array $quote, array $args ) {
		$existing = ReturnOS_Credit::find_coupon( $request );

		if ( $existing ) {
			return $this->settlement( $existing );
		}

		$amount = ReturnOS_Credit::amount( $quote, $request );

		if ( (float) $amount <= 0 ) {
			return new WP_Error( 'returnos_zero_credit', __( 'There is nothing left on this order to give as store credit.', 'boxback-returns-for-woocommerce' ) );
		}

		if ( ! wc_coupons_enabled() ) {
			return new WP_Error( 'returnos_coupons_off', __( 'Coupons are switched off in WooCommerce, so the shopper could not use store credit. Turn coupons on, or pay this return another way.', 'boxback-returns-for-woocommerce' ) );
		}

		$code = ReturnOS_Credit::code( $request );

		if ( wc_get_coupon_id_by_code( $code ) ) {
			return new WP_Error(
				'returnos_code_taken',
				sprintf(
					/* translators: %s: coupon code */
					__( 'A coupon called %s already exists and was not made by Boxback, so no credit was issued. Rename that coupon, then try again.', 'boxback-returns-for-woocommerce' ),
					$code
				)
			);
		}

		// Written before the coupon, so "it went through" knows what was meant.
		ReturnOS_Request::update_meta( $request->id, array( 'credit_amount' => $amount ) );

		$email = sanitize_email( $request->customer_email ? $request->customer_email : $order->get_billing_email() );

		$coupon = new WC_Coupon();
		$coupon->set_code( $code );
		$coupon->set_discount_type( 'fixed_cart' );
		$coupon->set_amount( $amount );
		$coupon->set_usage_limit( 1 );
		$coupon->set_usage_limit_per_user( 1 );
		$coupon->set_individual_use( false );

		if ( $email ) {
			$coupon->set_email_restrictions( array( $email ) );
		}

		$coupon->set_description(
			sprintf(
				/* translators: %s: RMA code */
				__( 'Store credit for return %s', 'boxback-returns-for-woocommerce' ),
				$request->rma_code
			)
		);
		$coupon->update_meta_data( ReturnOS_Credit::REQUEST_META, (int) $request->id );
		$coupon->save();

		if ( ! $coupon->get_id() ) {
			// A local insert that reports nothing: look before calling it lost.
			$found = ReturnOS_Credit::find_coupon( $request );

			if ( $found ) {
				return $this->settlement( $found );
			}

			return new WP_Error( 'returnos_credit_failed', __( 'The store-credit coupon could not be saved. Nothing was issued.', 'boxback-returns-for-woocommerce' ) );
		}

		return $this->settlement( $coupon );
	}

	/**
	 * The coupon this request made, for the sweep and "it went through".
	 *
	 * @param object   $request Request row.
	 * @param WC_Order $order   Live order.
	 * @return array|null
	 */
	public function find_existing( $request, WC_Order $order ) {
		$coupon = ReturnOS_Credit::find_coupon( $request );

		return $coupon ? $this->settlement( $coupon ) : null;
	}

	/**
	 * The merchant says the credit went out, but there is no coupon of ours.
	 *
	 * No email: there is no code to send.
	 *
	 * @param object   $request Request row.
	 * @param WC_Order $order   Live order.
	 * @return array
	 */
	public function settle_without_record( $request, WC_Order $order ) {
		return array(
			'status'     => 'completed',
			'payout_ref' => '',
			'meta'       => array(),
			'event'      => 'credit_issued',
			'event_data' => array(
				'amount'    => isset( $request->meta['credit_amount'] ) ? (string) $request->meta['credit_amount'] : '',
				'no_record' => true,
			),
			'action'     => '',
		);
	}

	/**
	 * The settlement for a coupon that exists.
	 *
	 * The code is a credential the shopper spends, so it stays out of the event
	 * data (and the order note); payout_ref and meta hold it.
	 *
	 * @param WC_Coupon $coupon Coupon.
	 * @return array
	 */
	private function settlement( WC_Coupon $coupon ) {
		$amount = wc_format_decimal( $coupon->get_amount(), wc_get_price_decimals() );

		return array(
			'status'     => 'completed',
			'payout_ref' => (string) $coupon->get_code(),
			'meta'       => array(
				'credit_amount'    => $amount,
				'credit_code'      => (string) $coupon->get_code(),
				'credit_coupon_id' => (int) $coupon->get_id(),
			),
			'event'      => 'credit_issued',
			'event_data' => array(
				'amount'    => $amount,
				'coupon_id' => (int) $coupon->get_id(),
			),
			'action'     => 'returnos_credit_issued',
		);
	}
}
