<?php
/**
 * The figures row above the returns queue, and the money a request paid.
 *
 * @package ReturnOS
 */

defined( 'ABSPATH' ) || exit;

/**
 * Sums for the queue's figures row.
 */
class ReturnOS_Figures {

	/**
	 * Rows read from the database per page while summing.
	 */
	const BATCH = 200;

	/**
	 * The money a request paid or owes, as stored when it was paid out.
	 *
	 * @param object $request Request row.
	 * @return string '' before any payout.
	 */
	public static function amount( $request ) {
		$meta = (array) $request->meta;

		if ( 'store_credit' === $request->resolution && isset( $meta['credit_amount'] ) && '' !== (string) $meta['credit_amount'] ) {
			return (string) $meta['credit_amount'];
		}

		foreach ( array( 'refund_amount', 'credit_amount' ) as $key ) {
			if ( isset( $meta[ $key ] ) && '' !== (string) $meta[ $key ] ) {
				return (string) $meta[ $key ];
			}
		}

		return '';
	}

	/**
	 * What is still owed by hand on a request waiting for a manual payout:
	 * meta `manual_amount` when a payout set it (part of the money already went
	 * back through a gateway), otherwise amount().
	 *
	 * @param object $request Request row.
	 * @return string
	 */
	public static function owed( $request ) {
		$meta = (array) $request->meta;

		if ( isset( $meta['manual_amount'] ) && '' !== (string) $meta['manual_amount'] ) {
			return (string) $meta['manual_amount'];
		}

		return self::amount( $request );
	}

	/**
	 * Where a manual payout is owed: each part with its order, that order's
	 * payment method and the amount, for the merchant's "Pay the customer" card.
	 *
	 * @param object $request Request row.
	 * @return array[] Each { order_id, order_number, url, gateway, amount }.
	 */
	public static function manual_parts( $request ) {
		$order = wc_get_order( $request->order_id );
		$parts = array();

		if ( $order instanceof WC_Order ) {
			$parts[] = array(
				'order_id'     => (int) $order->get_id(),
				'order_number' => (string) $order->get_order_number(),
				'url'          => $order->get_edit_order_url(),
				'gateway'      => ReturnOS_Refund::gateway_title( $order ),
				'amount'       => self::owed( $request ),
			);
		}

		/**
		 * Where a manual payout is owed. By default one part: the request's own
		 * order and its payment method, for all of what is owed.
		 *
		 * @param array[] $parts   Each { order_id, order_number, url, gateway, amount }.
		 * @param object  $request Request row.
		 */
		$filtered = apply_filters( 'returnos_manual_payout_parts', $parts, $request );
		$clean    = array();

		foreach ( is_array( $filtered ) ? $filtered : array() as $part ) {
			if ( ! is_array( $part ) || empty( $part['order_id'] ) ) {
				continue;
			}

			$clean[] = array(
				'order_id'     => (int) $part['order_id'],
				'order_number' => isset( $part['order_number'] ) ? (string) $part['order_number'] : (string) $part['order_id'],
				'url'          => isset( $part['url'] ) ? (string) $part['url'] : '',
				'gateway'      => isset( $part['gateway'] ) ? (string) $part['gateway'] : '',
				'amount'       => isset( $part['amount'] ) ? (string) $part['amount'] : '0',
			);
		}

		return $clean ? $clean : $parts;
	}

	/**
	 * The figures row: payouts owed, requests needing a check, and what went
	 * back to customers in the last 30 days.
	 *
	 * Amounts are summed in the store currency. "Last 30 days" counts completed
	 * requests by when they last changed, which for a completed request is when
	 * it was paid.
	 *
	 * @return array{owed:string,owed_count:int,needs_review:int,refunded_30:string,credited_30:string}
	 */
	public static function figures() {
		$decimals = wc_get_price_decimals();
		$owed     = 0.0;
		$count    = 0;
		$page     = 1;

		do {
			$rows = ReturnOS_Request::query(
				array(
					'status'   => 'awaiting_payout',
					'orderby'  => 'created_at',
					'order'    => 'DESC',
					'per_page' => self::BATCH,
					'page'     => $page,
				)
			);

			foreach ( $rows as $request ) {
				$owed += (float) self::owed( $request );
				++$count;
			}

			$got = count( $rows );
			++$page;
		} while ( self::BATCH === $got );

		$since    = time() - 30 * DAY_IN_SECONDS;
		$refunded = 0.0;
		$credited = 0.0;
		$page     = 1;

		do {
			$rows = ReturnOS_Request::query(
				array(
					'status'   => 'completed',
					'orderby'  => 'updated_at',
					'order'    => 'DESC',
					'per_page' => self::BATCH,
					'page'     => $page,
				)
			);

			$older = false;

			foreach ( $rows as $request ) {
				if ( strtotime( $request->updated_at . ' UTC' ) < $since ) {
					$older = true;
					break;
				}

				if ( 'refund' === $request->resolution ) {
					$refunded += (float) self::amount( $request );
				} elseif ( 'store_credit' === $request->resolution ) {
					$credited += (float) self::amount( $request );
				}
			}

			$got = count( $rows );
			++$page;
		} while ( ! $older && self::BATCH === $got );

		return array(
			'owed'         => wc_format_decimal( $owed, $decimals ),
			'owed_count'   => $count,
			'needs_review' => ReturnOS_Request::count( array( 'status' => 'needs_review' ) ),
			'refunded_30'  => wc_format_decimal( $refunded, $decimals ),
			'credited_30'  => wc_format_decimal( $credited, $decimals ),
		);
	}
}
