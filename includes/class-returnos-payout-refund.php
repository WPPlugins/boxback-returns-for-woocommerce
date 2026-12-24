<?php
/**
 * The refund resolution: money back through WooCommerce.
 *
 * @package ReturnOS
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pays a request out as a WooCommerce refund, through the gateway when it can
 * refund by API, and as a recorded refund the merchant transfers by hand when not.
 */
class ReturnOS_Payout_Refund implements ReturnOS_Payout_Handler {

	/**
	 * Create the refund.
	 *
	 * @param object   $request Request row, already `paying`.
	 * @param WC_Order $order   Live order.
	 * @param array    $quote   ReturnOS_Refund::calculate() result.
	 * @param array    $args    Pay arguments.
	 * @return array|WP_Error
	 */
	public function pay( $request, WC_Order $order, array $quote, array $args ) {
		$api = ReturnOS_Refund::gateway_supports_refunds( $order );

		// Written before the money moves, so the sweep and "it went through" know
		// which way it was sent even if this request never finishes.
		ReturnOS_Request::update_meta(
			$request->id,
			array(
				'api_refund'    => (bool) $api,
				'refund_amount' => $quote['amount'],
			)
		);

		$reason = isset( $args['reason'] ) ? (string) $args['reason'] : '';
		$refund = ReturnOS_Refund::create( $request, $order, $quote, $api, $reason );

		if ( is_wp_error( $refund ) ) {
			return $refund;
		}

		return $this->settlement( $refund, $api );
	}

	/**
	 * Our refund on the order, if there is one.
	 *
	 * @param object   $request Request row.
	 * @param WC_Order $order   Live order.
	 * @return array|null
	 */
	public function find_existing( $request, WC_Order $order ) {
		$refund = ReturnOS_Refund::find_existing( $order, $request->id );

		if ( ! $refund ) {
			return null;
		}

		return $this->settlement( $refund, $refund->get_refunded_payment() || ! empty( $request->meta['api_refund'] ) );
	}

	/**
	 * The merchant says the refund happened, but there is none on the order.
	 *
	 * @param object   $request Request row.
	 * @param WC_Order $order   Live order.
	 * @return array
	 */
	public function settle_without_record( $request, WC_Order $order ) {
		$api    = ! empty( $request->meta['api_refund'] );
		$amount = isset( $request->meta['refund_amount'] ) ? (string) $request->meta['refund_amount'] : '';

		return array(
			'status'     => $api ? 'completed' : 'awaiting_payout',
			'payout_ref' => '',
			'meta'       => array(),
			'event'      => $api ? 'refund_issued' : 'manual_payout_pending',
			'event_data' => array(
				'amount'    => $amount,
				'no_record' => true,
			),
			'action'     => $api ? 'returnos_refund_issued' : 'returnos_manual_payout_pending',
		);
	}

	/**
	 * The settlement for a refund that exists.
	 *
	 * @param WC_Order_Refund $refund Refund.
	 * @param bool            $api    Whether the gateway moved the money.
	 * @return array
	 */
	private function settlement( WC_Order_Refund $refund, $api ) {
		$amount = wc_format_decimal( $refund->get_amount(), wc_get_price_decimals() );

		return array(
			'status'     => $api ? 'completed' : 'awaiting_payout',
			'payout_ref' => (string) $refund->get_id(),
			'meta'       => array(
				'refund_id'     => $refund->get_id(),
				'refund_amount' => $amount,
				'api_refund'    => (bool) $api,
			),
			'event'      => $api ? 'refund_issued' : 'manual_payout_pending',
			'event_data' => array(
				'amount'    => $amount,
				'refund_id' => $refund->get_id(),
			),
			'action'     => $api ? 'returnos_refund_issued' : 'returnos_manual_payout_pending',
		);
	}
}
