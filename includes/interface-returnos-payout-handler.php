<?php
/**
 * The contract every resolution's payout handler meets.
 *
 * @package ReturnOS
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pays out one resolution (refund, store credit, exchange).
 *
 * Handlers are registered on the `returnos_payout_handlers` filter, keyed by
 * resolution, and only ever called by ReturnOS_Payout, which has already moved
 * the request to `paying`, run the outside-refund guard and re-quoted the order.
 *
 * A settlement is the array pay() returns on success and find_existing() returns
 * when it finds the payout already made:
 *
 *     array(
 *         'status'     => 'completed' | 'awaiting_payout' | 'awaiting_payment',
 *         'payout_ref' => string, // refund id, coupon code or replacement order id.
 *         'meta'       => array(), // merged into the request's meta.
 *         'event'      => string, // timeline event type, e.g. 'refund_issued'.
 *         'event_data' => array(), // no personal data.
 *         'action'     => string, // hook fired with the request id once settled, e.g. 'returnos_refund_issued'.
 *     )
 */
interface ReturnOS_Payout_Handler {

	/**
	 * Make the payout.
	 *
	 * Return a WP_Error for a definite failure (nothing moved: the request goes
	 * back to where it was, the message kept in meta `refund_error`). Give the
	 * error data `array( 'ambiguous' => true )`, or throw, when it is not known
	 * whether anything moved: the request goes to needs_review.
	 *
	 * @param object   $request Request row, already `paying`.
	 * @param WC_Order $order   Live order.
	 * @param array    $quote   ReturnOS_Refund::calculate() for the request's items.
	 * @param array    $args    What ReturnOS_Payout::pay() was given.
	 * @return array|WP_Error Settlement.
	 */
	public function pay( $request, WC_Order $order, array $quote, array $args );

	/**
	 * Find a payout this request already made, for the sweep and for "it went
	 * through". Must not create anything.
	 *
	 * @param object   $request Request row.
	 * @param WC_Order $order   Live order.
	 * @return array|null Settlement, or null when nothing is found.
	 */
	public function find_existing( $request, WC_Order $order );

	/**
	 * The settlement when the merchant says the payout went through but
	 * find_existing() sees nothing (it was made by hand, say). A WP_Error
	 * refuses: what is on the order shows it did not go through.
	 *
	 * @param object   $request Request row.
	 * @param WC_Order $order   Live order.
	 * @return array|WP_Error Settlement.
	 */
	public function settle_without_record( $request, WC_Order $order );
}
