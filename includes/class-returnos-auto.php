<?php
/**
 * Auto-approve: new requests approved the moment they arrive.
 *
 * Approval only. Nothing here moves money: the merchant still pays out from the
 * request page once the parcel is back. Exchanges, withdrawals (already approved
 * on arrival) and orders with subscription or booking lines always wait for a
 * person.
 *
 * @package ReturnOS
 */

defined( 'ABSPATH' ) || exit;

/**
 * Approves new requests when the `auto_approve` setting is on.
 */
class ReturnOS_Auto {

	/**
	 * Product types that never auto-approve: a refund on them cancels or
	 * reshapes something the merchant has to look at.
	 *
	 * @var string[]
	 */
	const EXCLUDED_TYPES = array( 'subscription', 'variable-subscription', 'subscription_variation', 'booking', 'accommodation-booking' );

	/**
	 * Register hooks.
	 */
	public static function init() {
		// After the store's "new request" emails (priority 10) have gone out.
		add_action( 'returnos_request_created', array( __CLASS__, 'maybe_approve' ), 20, 2 );
		add_filter( 'returnos_event_order_note', array( __CLASS__, 'order_note' ), 10, 3 );
	}

	/**
	 * Approve a request that has just been filed, when allowed.
	 *
	 * @param object   $request Request row as filed.
	 * @param WC_Order $order   Its order.
	 * @return bool Whether this call approved it.
	 */
	public static function maybe_approve( $request, $order = null ) {
		if ( 'yes' !== returnos_setting( 'auto_approve' ) || ! is_object( $request ) || empty( $request->id ) ) {
			return false;
		}

		// Read fresh: a withdrawal, or another listener, may have moved it already.
		$request = ReturnOS_Request::get( $request->id );
		$order   = $order instanceof WC_Order ? $order : ( $request ? wc_get_order( $request->order_id ) : null );

		if ( ! $request || ! $order instanceof WC_Order || ! self::eligible( $request, $order ) ) {
			return false;
		}

		if ( ! ReturnOS_Request::transition( $request->id, 'pending', 'approved' ) ) {
			return false;
		}

		ReturnOS_Events::add( $request->id, 'system', 'auto_approved' );

		/** This action is documented in includes/class-returnos-admin.php */
		do_action( 'returnos_request_approved', ReturnOS_Request::get( $request->id ), $order );

		return true;
	}

	/**
	 * Whether a request may be approved without a person looking at it.
	 *
	 * @param object   $request Request row.
	 * @param WC_Order $order   Its order.
	 * @return bool
	 */
	public static function eligible( $request, WC_Order $order ) {
		$eligible = 'pending' === $request->status
			&& 'exchange' !== $request->resolution
			&& empty( $request->meta['withdrawal'] )
			&& ! self::order_is_excluded( $order );

		/**
		 * Whether a new request is approved automatically.
		 *
		 * Only asked while the auto-approve setting is on. Approval never pays.
		 *
		 * @param bool     $eligible Default answer.
		 * @param object   $request  Request row.
		 * @param WC_Order $order    Its order.
		 */
		return (bool) apply_filters( 'returnos_auto_approve', $eligible, $request, $order );
	}

	/**
	 * Whether an order holds subscription or booking lines.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function order_is_excluded( WC_Order $order ) {
		if ( function_exists( 'wcs_order_contains_subscription' ) && wcs_order_contains_subscription( $order, 'any' ) ) {
			return true;
		}

		foreach ( $order->get_items() as $item ) {
			$product = is_callable( array( $item, 'get_product' ) ) ? $item->get_product() : null;

			if ( $product instanceof WC_Product && $product->is_type( self::EXCLUDED_TYPES ) ) {
				return true;
			}
		}

		if ( class_exists( 'WC_Booking_Data_Store' ) && is_callable( array( 'WC_Booking_Data_Store', 'get_booking_ids_from_order_id' ) ) ) {
			return (bool) WC_Booking_Data_Store::get_booking_ids_from_order_id( $order->get_id() );
		}

		return false;
	}

	/**
	 * The order note for an automatic approval.
	 *
	 * @param string $text    Note text so far.
	 * @param string $type    Event type.
	 * @param object $request Request row.
	 * @return string
	 */
	public static function order_note( $text, $type, $request ) {
		if ( 'auto_approved' !== $type || ! is_object( $request ) ) {
			return $text;
		}

		return sprintf(
			/* translators: %s: RMA code */
			__( 'Return %s approved automatically.', 'boxback-returns-for-woocommerce' ),
			$request->rma_code
		);
	}
}
