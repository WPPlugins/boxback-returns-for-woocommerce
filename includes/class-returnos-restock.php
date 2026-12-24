<?php
/**
 * Putting returned items back in stock for store credit and exchanges.
 *
 * A refund restocks through wc_create_refund( restock_items ). Store credit and
 * exchanges make no refund with lines, so nothing in WooCommerce restocks for
 * them: this does, once, when their payout settles.
 *
 * Once means once per request. The request meta `restocked_at` is written before
 * any stock moves, so a retry, the sweep reconciling a `paying` row, "it went
 * through" and the replacement-paid hook all find it and stop. A crash between
 * the flag and the stock change leaves stock short, which a merchant notices and
 * fixes, rather than stock counted twice, which nobody does.
 *
 * Stock goes back only for lines WooCommerce took stock for (`_reduced_stock`),
 * and never more than it took, the same rule as wc_restock_refunded_items(). The
 * item meta is moved the same way too, so editing or cancelling the order later
 * does not restock the same units again.
 *
 * @package ReturnOS
 */

defined( 'ABSPATH' ) || exit;

/**
 * Restocks the returned lines of a settled store-credit or exchange request.
 */
class ReturnOS_Restock {

	/**
	 * Resolutions this class restocks for. Refunds restock themselves.
	 *
	 * @var string[]
	 */
	const RESOLUTIONS = array( 'store_credit', 'exchange' );

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'returnos_payout_settled', array( __CLASS__, 'on_settled' ), 10, 3 );
		// An upgrade completes when the shopper pays the replacement, outside a
		// payout; this is the hook that tells.
		add_action( 'returnos_exchange_placed', array( __CLASS__, 'on_exchange_placed' ) );
	}

	/**
	 * A payout settled: restock, unless the request still waits on the shopper
	 * or the merchant settled it with nothing on record.
	 *
	 * @param int    $request_id Request ID.
	 * @param string $status     Status it settled in.
	 * @param array  $settlement The settlement.
	 */
	public static function on_settled( $request_id, $status, $settlement ) {
		if ( 'awaiting_payment' === $status ) {
			return;
		}

		// "It went through" with nothing found: the merchant handled it by hand,
		// stock included.
		if ( is_array( $settlement ) && ! empty( $settlement['event_data']['no_record'] ) ) {
			return;
		}

		self::restock( $request_id );
	}

	/**
	 * An exchange was placed, or an upgrade's replacement was paid.
	 *
	 * @param int $request_id Request ID.
	 */
	public static function on_exchange_placed( $request_id ) {
		$request = ReturnOS_Request::get( $request_id );

		if ( $request && in_array( $request->status, array( 'completed', 'awaiting_payout' ), true ) ) {
			self::restock( $request_id );
		}
	}

	/**
	 * Put a request's returned lines back in stock, once.
	 *
	 * @param int $request_id Request ID.
	 * @return array<int,int>|null Item ID => quantity restocked, or null when the
	 *                             request was not restocked by this call.
	 */
	public static function restock( $request_id ) {
		$request = ReturnOS_Request::get( $request_id );

		if ( ! $request || ! in_array( $request->resolution, self::RESOLUTIONS, true ) || ! empty( $request->meta['restocked_at'] ) ) {
			return null;
		}

		$order = wc_get_order( $request->order_id );

		if ( ! $order instanceof WC_Order ) {
			return null;
		}

		// The flag goes first: see the file comment.
		ReturnOS_Request::update_meta( $request->id, array( 'restocked_at' => current_time( 'mysql', true ) ) );

		$restocked = array();

		foreach ( ReturnOS_Request::quantities( $request ) as $item_id => $qty ) {
			$item = $order->get_item( $item_id );

			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}

			$product = $item->get_product();
			$reduced = (int) $item->get_meta( '_reduced_stock', true );
			$qty     = min( (int) $qty, $reduced );

			if ( $qty < 1 || ! $product || ! $product->managing_stock() ) {
				continue;
			}

			$old_stock = $product->get_stock_quantity();
			$new_stock = wc_update_product_stock( $product, $qty, 'increase' );

			if ( is_wp_error( $new_stock ) || false === $new_stock || null === $new_stock ) {
				continue;
			}

			$item->update_meta_data( '_reduced_stock', $reduced - $qty );
			$item->update_meta_data( '_restock_refunded_items', $qty + (int) $item->get_meta( '_restock_refunded_items', true ) );
			$item->save();

			$order->add_order_note(
				sprintf(
					/* translators: 1: RMA code, 2: product ID, 3: old stock level, 4: new stock level */
					__( 'Return %1$s: item #%2$s stock increased from %3$s to %4$s.', 'boxback-returns-for-woocommerce' ),
					$request->rma_code,
					$product->get_id(),
					$old_stock,
					$new_stock
				)
			);

			$restocked[ (int) $item_id ] = $qty;
		}

		ReturnOS_Request::update_meta( $request->id, array( 'restocked' => $restocked ) );

		/**
		 * Fires after a store-credit or exchange request's lines went back in stock.
		 *
		 * @param int   $request_id Request ID.
		 * @param array $restocked  Item ID => quantity restocked; empty when no line
		 *                          manages stock.
		 */
		do_action( 'returnos_items_restocked', (int) $request->id, $restocked );

		return $restocked;
	}
}
