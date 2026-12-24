<?php
/**
 * Refund calculation and execution.
 *
 * This is the money file. Two rules govern everything in it:
 *
 * 1. Amounts come from the order's own stored figures, never from a recalculation.
 *    WC_Order_Item::get_total() is the AFTER-discount figure; get_subtotal() is before
 *    it. Refunding subtotals over-refunds every couponed order, so get_subtotal() must
 *    never appear here.
 * 2. A refund is attempted at most once per request. The status transition is the
 *    mutex, an existing refund carrying our meta is the second guard, and an ambiguous
 *    failure is surfaced to a human rather than retried.
 *
 * @package ReturnOS
 */

defined( 'ABSPATH' ) || exit;

/**
 * Builds and executes WooCommerce refunds for return requests.
 */
class ReturnOS_Refund {

	/**
	 * Order refund meta key linking a Woo refund back to the request that caused it.
	 */
	const REQUEST_META = '_returnos_request_id';

	/**
	 * Order refund meta marking an exchange's difference refund: money back on
	 * the returned lines, no units. Part of the value the exchange's own claim
	 * already counts, so ledger() leaves it out.
	 */
	const DIFFERENCE_META = '_returnos_exchange_difference';

	/**
	 * Units of each line already used up: settled, or spoken for by a request.
	 *
	 * One count for every path (refund, store credit, exchange; the request form
	 * and the payout quote), built from both places a unit can go:
	 *
	 * - Boxback requests in $statuses, whatever their resolution. Store credit
	 *   and exchanges never touch WooCommerce's refunded quantities, so the
	 *   request is the only record of those units.
	 * - Line refunds on the order, whoever made them. A refund tagged with one of
	 *   the requests counted above is that request's units, so it is not counted
	 *   a second time; every other refund (made by hand in wp-admin, or by the
	 *   request being quoted) is. An exchange's difference refund is never
	 *   counted: it carries no units, and its money is part of the value of the
	 *   units the exchange holds (DIFFERENCE_META).
	 *
	 * @param WC_Order $order      Live order.
	 * @param int      $request_id Request being quoted: its own claim is left out
	 *                             (its own refunds still count). 0 for none.
	 * @param string[] $statuses   Request statuses that hold units. Defaults to
	 *                             ReturnOS_Request::OPEN_STATUSES.
	 * @return array<int,int> item_id => units used.
	 */
	public static function claimed( WC_Order $order, $request_id = 0, $statuses = null ) {
		return array_map(
			static function ( $row ) {
				return $row['qty'];
			},
			self::ledger( $order, $request_id, $statuses )
		);
	}

	/**
	 * What claimed() counts, with the money each line has already given up.
	 *
	 * Per line: `qty` units used (see claimed()); `total` and `taxes` (rate_id =>
	 * amount) already paid against the line: every line refund on the order at
	 * its real amount, plus, for units a counted request holds without a refund
	 * on the order (store credit, exchange, not paid yet), their share at the
	 * unit price, rounded per request as its own quote rounds it.
	 *
	 * @param WC_Order $order      Live order.
	 * @param int      $request_id See claimed().
	 * @param string[] $statuses   See claimed().
	 * @return array<int,array{qty:int,total:float,taxes:array<string,float>}>
	 */
	public static function ledger( WC_Order $order, $request_id = 0, $statuses = null ) {
		$statuses = null === $statuses ? ReturnOS_Request::OPEN_STATUSES : (array) $statuses;
		$decimals = wc_get_price_decimals();
		$ledger   = array();
		$counted  = array();
		$refunded = array();

		foreach ( ReturnOS_Request::get_by_order( $order->get_id() ) as $request ) {
			if ( (int) $request->id === (int) $request_id || ! in_array( $request->status, $statuses, true ) ) {
				continue;
			}

			$counted[ (int) $request->id ] = ReturnOS_Request::quantities( $request );
		}

		foreach ( $order->get_refunds() as $refund ) {
			if ( $refund->get_meta( self::DIFFERENCE_META ) ) {
				continue;
			}

			$owner = (int) $refund->get_meta( self::REQUEST_META );
			$owner = isset( $counted[ $owner ] ) ? $owner : 0;

			foreach ( $refund->get_items() as $line ) {
				$item_id = (int) $line->get_meta( '_refunded_item_id' );

				if ( ! $item_id ) {
					continue;
				}

				$row           = isset( $ledger[ $item_id ] ) ? $ledger[ $item_id ] : self::empty_row();
				$qty           = abs( (int) $line->get_quantity() );
				$row['total'] += abs( (float) $line->get_total() );

				$taxes = $line->get_taxes();
				$taxes = isset( $taxes['total'] ) && is_array( $taxes['total'] ) ? $taxes['total'] : array();

				foreach ( $taxes as $rate_id => $tax ) {
					$row['taxes'][ $rate_id ] = ( isset( $row['taxes'][ $rate_id ] ) ? $row['taxes'][ $rate_id ] : 0.0 ) + abs( (float) $tax );
				}

				// A counted request's refund is that request's units: its claim
				// below holds them.
				if ( $owner ) {
					$refunded[ $owner ][ $item_id ] = ( isset( $refunded[ $owner ][ $item_id ] ) ? $refunded[ $owner ][ $item_id ] : 0 ) + $qty;
				} else {
					$row['qty'] += $qty;
				}

				$ledger[ $item_id ] = $row;
			}
		}

		foreach ( $counted as $owner => $quantities ) {
			foreach ( $quantities as $item_id => $qty ) {
				$qty  = max( 0, (int) $qty );
				$item = $order->get_item( $item_id );
				$row  = isset( $ledger[ $item_id ] ) ? $ledger[ $item_id ] : self::empty_row();

				$row['qty'] += $qty;

				$ordered = $item instanceof WC_Order_Item_Product ? (int) $item->get_quantity() : 0;
				$unpaid  = $qty - ( isset( $refunded[ $owner ][ $item_id ] ) ? (int) $refunded[ $owner ][ $item_id ] : 0 );

				if ( $ordered > 0 && $unpaid > 0 ) {
					$ratio         = min( 1, $unpaid / $ordered );
					$row['total'] += round( (float) $item->get_total() * $ratio, $decimals );

					$taxes = $item->get_taxes();
					$taxes = isset( $taxes['total'] ) && is_array( $taxes['total'] ) ? $taxes['total'] : array();

					foreach ( $taxes as $rate_id => $tax ) {
						$row['taxes'][ $rate_id ] = ( isset( $row['taxes'][ $rate_id ] ) ? $row['taxes'][ $rate_id ] : 0.0 ) + round( (float) $tax * $ratio, $decimals );
					}
				}

				$ledger[ $item_id ] = $row;
			}
		}

		return $ledger;
	}

	/**
	 * A ledger row with nothing used.
	 *
	 * @return array{qty:int,total:float,taxes:array}
	 */
	private static function empty_row() {
		return array(
			'qty'   => 0,
			'total' => 0.0,
			'taxes' => array(),
		);
	}

	/**
	 * One request's share of a line amount (the line total, or one tax rate).
	 *
	 * Pro rata by quantity. For the last units of a line ($used given), the
	 * remainder of the line instead, but only while it is within $slack of the
	 * pro-rata amount (rounding) or below it.
	 *
	 * @param float      $amount   The line's whole amount.
	 * @param float      $ratio    Units taken / units ordered.
	 * @param float|null $used     What earlier refunds and requests took, or null when these are not the last units.
	 * @param float      $slack    Most the remainder may exceed pro rata by.
	 * @param int        $decimals Price decimals.
	 * @return float
	 */
	private static function share( $amount, $ratio, $used, $slack, $decimals ) {
		$pro_rata = round( $amount * $ratio, $decimals );

		if ( null === $used ) {
			return $pro_rata;
		}

		$remainder = max( 0.0, round( $amount - $used, $decimals ) );

		return $remainder <= $pro_rata + $slack ? $remainder : $pro_rata;
	}

	/**
	 * Work out exactly what refunding these quantities is worth.
	 *
	 * With a request ID, units used by its siblings (ReturnOS_Request::CLAIM_STATUSES,
	 * any resolution) are off the table as well as those refunded on the order.
	 * Without one, only refunds on the order count, unless $siblings says to
	 * count every request's claim (a price shown before a request is filed).
	 *
	 * @param WC_Order $order            Live order.
	 * @param array    $qty_by_item      item_id => quantity to refund.
	 * @param bool     $include_shipping Whether the merchant ticked "also refund shipping".
	 * @param int      $request_id       The request being quoted, or 0.
	 * @param bool     $siblings         Count other requests' claims; null: only
	 *                                   with a request ID.
	 * @return array {
	 *     @type array  $line_items Payload for wc_create_refund().
	 *     @type string $amount     Total refund amount, formatted to store precision.
	 *     @type array  $lines      Per-line breakdown for display.
	 *     @type string $shipping   Shipping portion, or '0'.
	 *     @type string $tax        The tax inside $amount (lines and shipping).
	 * }
	 */
	public static function calculate( WC_Order $order, array $qty_by_item, $include_shipping = false, $request_id = 0, $siblings = null ) {
		$decimals   = wc_get_price_decimals();
		$line_items = array();
		$lines      = array();
		$total      = 0.0;
		$tax_total  = 0.0;
		$siblings   = null === $siblings ? (bool) $request_id : (bool) $siblings;
		$ledger     = self::ledger( $order, (int) $request_id, $siblings ? ReturnOS_Request::CLAIM_STATUSES : array() );

		foreach ( $qty_by_item as $item_id => $qty ) {
			$item_id = (int) $item_id;
			$qty     = (int) $qty;
			$item    = $order->get_item( $item_id );

			if ( $qty < 1 || ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}

			$ordered = (int) $item->get_quantity();

			if ( $ordered < 1 ) {
				continue;
			}

			// Never pay for more than is left: refunded on the order, or used by
			// another request however it was paid.
			$row       = isset( $ledger[ $item_id ] ) ? $ledger[ $item_id ] : self::empty_row();
			$available = max( 0, $ordered - (int) $row['qty'] );
			$qty       = min( $qty, $available );

			if ( $qty < 1 ) {
				continue;
			}

			$ratio = $qty / $ordered;

			// The last units of a line take what is left of it, not unit price
			// times quantity: three single returns of a 10.00 line for three are
			// 3.33, 3.33 and 3.34, never a cent stranded or paid twice.
			// The remainder only absorbs rounding: a hand refund that took units
			// back for less than their price (restocking fee, 0.00 restock-only)
			// must not hand the difference to the last request. So the remainder
			// is used when it is at most one cent per earlier unit above the
			// pro-rata amount, and the pro-rata amount otherwise. A remainder below
			// pro-rata is always used: never pay more than is left of the line.
			$last  = $qty === $available;
			$slack = ( $ordered - $available ) * pow( 10, -$decimals ) + 1e-9;

			// get_total() is after discount. get_subtotal() is before it and would
			// over-refund every order carrying a coupon.
			$line_total = self::share(
				(float) $item->get_total(),
				$ratio,
				$last ? (float) $row['total'] : null,
				$slack,
				$decimals
			);

			$taxes      = $item->get_taxes();
			$tax_totals = isset( $taxes['total'] ) && is_array( $taxes['total'] ) ? $taxes['total'] : array();
			$line_taxes = array();
			$line_tax   = 0.0;

			foreach ( $tax_totals as $rate_id => $tax_amount ) {
				$paid_tax               = isset( $row['taxes'][ $rate_id ] ) ? (float) $row['taxes'][ $rate_id ] : 0.0;
				$refund_tax             = self::share(
					(float) $tax_amount,
					$ratio,
					$last ? $paid_tax : null,
					$slack,
					$decimals
				);
				$line_taxes[ $rate_id ] = wc_format_decimal( $refund_tax, $decimals );
				$line_tax              += $refund_tax;
			}

			$line_items[ $item_id ] = array(
				'qty'          => $qty,
				'refund_total' => wc_format_decimal( $line_total, $decimals ),
				'refund_tax'   => $line_taxes,
			);

			$lines[] = array(
				'item_id' => $item_id,
				'name'    => $item->get_name(),
				'qty'     => $qty,
				'ordered' => $ordered,
				'total'   => wc_format_decimal( $line_total, $decimals ),
				'tax'     => wc_format_decimal( $line_tax, $decimals ),
			);

			$total     += $line_total + $line_tax;
			$tax_total += $line_tax;
		}

		// Shipping is always an explicit, separately-ticked line — never folded in.
		// And paid once per order: not when a sibling already paid it (or is
		// paying it), however it paid.
		$shipping_total = 0.0;

		if ( $include_shipping && ! self::shipping_claimed( $order, (int) $request_id ) ) {
			foreach ( $order->get_items( 'shipping' ) as $shipping_id => $shipping_item ) {
				$already = (float) $order->get_total_refunded_for_item( $shipping_id, 'shipping' );

				if ( $already > 0 ) {
					continue;
				}

				$ship_total = round( (float) $shipping_item->get_total(), $decimals );
				$taxes      = $shipping_item->get_taxes();
				$tax_totals = isset( $taxes['total'] ) && is_array( $taxes['total'] ) ? $taxes['total'] : array();
				$ship_taxes = array();
				$ship_tax   = 0.0;

				foreach ( $tax_totals as $rate_id => $tax_amount ) {
					$refund_tax             = round( (float) $tax_amount, $decimals );
					$ship_taxes[ $rate_id ] = wc_format_decimal( $refund_tax, $decimals );
					$ship_tax              += $refund_tax;
				}

				$line_items[ $shipping_id ] = array(
					'qty'          => 0,
					'refund_total' => wc_format_decimal( $ship_total, $decimals ),
					'refund_tax'   => $ship_taxes,
				);

				$shipping_total += $ship_total + $ship_tax;
				$total          += $ship_total + $ship_tax;
				$tax_total      += $ship_tax;
			}
		}

		return array(
			'line_items' => $line_items,
			'amount'     => wc_format_decimal( $total, $decimals ),
			'lines'      => $lines,
			'shipping'   => wc_format_decimal( $shipping_total, $decimals ),
			'tax'        => wc_format_decimal( $tax_total, $decimals ),
		);
	}

	/**
	 * Statuses in which a sibling's payout may be moving money that is not on
	 * the order yet.
	 *
	 * @var string[]
	 */
	const IN_FLIGHT_STATUSES = array( 'paying', 'needs_review' );

	/**
	 * What WooCommerce will still refund on the order, less what sibling payouts
	 * of ours are moving and have not recorded on it yet.
	 *
	 * WooCommerce refuses a refund above get_remaining_refund_amount(). After an
	 * amount-only refund made by hand, the line totals still say the full price,
	 * so a quote from them can ask for more than that, and every payout fails.
	 *
	 * A sibling in flight is one in IN_FLIGHT_STATUSES with a `refund_amount`
	 * written (refund and exchange-difference payouts write it before the money
	 * moves) and no refund of its own on the order yet.
	 *
	 * @param WC_Order $order      Live order.
	 * @param int      $request_id Request being quoted, left out. 0 for none.
	 * @return string Formatted to store precision, never below zero.
	 */
	public static function refundable( WC_Order $order, $request_id = 0 ) {
		$decimals = wc_get_price_decimals();
		$left     = (float) $order->get_remaining_refund_amount();

		foreach ( ReturnOS_Request::get_by_order( $order->get_id() ) as $sibling ) {
			if ( (int) $sibling->id === (int) $request_id || ! in_array( $sibling->status, self::IN_FLIGHT_STATUSES, true ) ) {
				continue;
			}

			if ( empty( $sibling->meta['refund_amount'] ) || self::find_existing( $order, $sibling->id ) ) {
				continue;
			}

			$left -= (float) $sibling->meta['refund_amount'];
		}

		/**
		 * What can still be refunded on an order, before it is rounded and
		 * floored at zero. An add-on lowers it by money it moved there outside
		 * WooCommerce's records.
		 *
		 * @param float    $left       What is left.
		 * @param WC_Order $order      Order.
		 * @param int      $request_id Request being quoted, left out. 0 for none.
		 */
		$left = (float) apply_filters( 'returnos_refundable', $left, $order, (int) $request_id );

		return wc_format_decimal( max( 0.0, round( $left, $decimals ) ), $decimals );
	}

	/**
	 * A quote brought down to $amount: every line total and every tax scaled by
	 * the same factor, so the refund still says which lines and rates it is for.
	 *
	 * The tax comes down in proportion to the whole (rounded once), the rest is
	 * the pre-tax part; each is shared out across its lines by largest
	 * remainder, so the lines add up to $amount exactly and none goes above
	 * what it was. Units (`qty`) are untouched: the goods still come back.
	 * Never scales up: an $amount at or above the quote returns it as it was.
	 *
	 * @param array      $quote  calculate() result.
	 * @param string|int $amount Target, tax included.
	 * @return array The quote, scaled.
	 */
	public static function scale( array $quote, $amount ) {
		$decimals = wc_get_price_decimals();
		$whole    = round( (float) $quote['amount'], $decimals );
		$amount   = max( 0.0, round( (float) $amount, $decimals ) );

		if ( $whole <= 0 || $amount >= $whole ) {
			return $quote;
		}

		$tax = round( (float) $quote['tax'] * $amount / $whole, $decimals );

		return self::scale_parts( $quote, $amount - $tax, $tax );
	}

	/**
	 * A refund quote brought down to $amount from its goods only: shipping
	 * lines stay as they were, so a lower refund (a restocking fee, damage)
	 * never takes from the shipping it includes. The goods are scaled as
	 * scale() does, lines and taxes adding up exactly.
	 *
	 * Falls back to scale() when $amount is below the shipping itself or the
	 * quote has no shipping lines. Never scales up.
	 *
	 * @param array      $quote  calculate() result.
	 * @param string|int $amount Target, tax included.
	 * @return array The quote, scaled.
	 */
	public static function scale_goods( array $quote, $amount ) {
		$decimals = wc_get_price_decimals();
		$whole    = round( (float) $quote['amount'], $decimals );
		$amount   = max( 0.0, round( (float) $amount, $decimals ) );

		if ( $whole <= 0 || $amount >= $whole ) {
			return $quote;
		}

		$products = array_map( 'intval', wp_list_pluck( isset( $quote['lines'] ) ? $quote['lines'] : array(), 'item_id' ) );
		$goods    = $quote;
		$kept     = array();
		$ship     = 0.0;
		$ship_tax = 0.0;

		foreach ( $quote['line_items'] as $id => $line ) {
			if ( in_array( (int) $id, $products, true ) ) {
				continue;
			}

			$kept[ $id ] = $line;
			$line_tax    = array_sum( array_map( 'floatval', (array) $line['refund_tax'] ) );
			$ship       += (float) $line['refund_total'] + $line_tax;
			$ship_tax   += $line_tax;
			unset( $goods['line_items'][ $id ] );
		}

		$ship = round( $ship, $decimals );

		if ( ! $kept || ! $goods['line_items'] || $amount < $ship ) {
			return self::scale( $quote, $amount );
		}

		$goods['amount'] = wc_format_decimal( $whole - $ship, $decimals );
		$goods['tax']    = wc_format_decimal( (float) $quote['tax'] - $ship_tax, $decimals );
		$scaled          = self::scale( $goods, $amount - $ship );

		// Back in the quote's own order, shipping lines untouched.
		$lines = array();

		foreach ( array_keys( $quote['line_items'] ) as $id ) {
			$lines[ $id ] = isset( $kept[ $id ] ) ? $kept[ $id ] : $scaled['line_items'][ $id ];
		}

		$scaled['line_items'] = $lines;
		$scaled['amount']     = wc_format_decimal( (float) $scaled['amount'] + $ship, $decimals );
		$scaled['tax']        = wc_format_decimal( (float) $scaled['tax'] + $ship_tax, $decimals );
		$scaled['shipping']   = wc_format_decimal( $ship, $decimals );

		return $scaled;
	}

	/**
	 * A quote with its pre-tax part brought to $net and its tax to $tax, each
	 * shared out across the lines in proportion to what they were.
	 *
	 * For a target that is not a plain total, such as store credit on a store
	 * whose prices exclude tax (the coupon is the pre-tax part). The caller
	 * keeps both at or below the quote's own parts.
	 *
	 * @param array $quote calculate() result.
	 * @param float $net   Pre-tax target.
	 * @param float $tax   Tax target.
	 * @return array
	 */
	public static function scale_parts( array $quote, $net, $tax ) {
		$decimals = wc_get_price_decimals();
		$unit     = pow( 10, $decimals );
		$nets     = array();
		$taxes    = array();

		foreach ( $quote['line_items'] as $id => $line ) {
			$nets[ $id ] = (int) round( (float) $line['refund_total'] * $unit );

			foreach ( (array) $line['refund_tax'] as $rate_id => $line_tax ) {
				$taxes[ $id . ':' . $rate_id ] = (int) round( (float) $line_tax * $unit );
			}
		}

		$net_units = (int) round( (float) $net * $unit );
		$tax_units = (int) round( (float) $tax * $unit );

		// Nothing taxed: there is no rate to put tax on.
		if ( ! array_sum( $taxes ) ) {
			$net_units += $tax_units;
			$tax_units  = 0;
		}

		$nets  = self::spread( $nets, $net_units );
		$taxes = self::spread( $taxes, $tax_units );

		$products = array_map( 'intval', wp_list_pluck( isset( $quote['lines'] ) ? $quote['lines'] : array(), 'item_id' ) );
		$scaled   = $quote;
		$per_line = array();
		$shipping = 0;

		foreach ( $quote['line_items'] as $id => $line ) {
			$line_tax = 0;

			foreach ( array_keys( (array) $line['refund_tax'] ) as $rate_id ) {
				$share = $taxes[ $id . ':' . $rate_id ];

				$scaled['line_items'][ $id ]['refund_tax'][ $rate_id ] = wc_format_decimal( $share / $unit, $decimals );
				$line_tax += $share;
			}

			$scaled['line_items'][ $id ]['refund_total'] = wc_format_decimal( $nets[ $id ] / $unit, $decimals );
			$per_line[ $id ]                             = $line_tax;

			if ( ! in_array( (int) $id, $products, true ) ) {
				$shipping += $nets[ $id ] + $line_tax;
			}
		}

		if ( isset( $scaled['lines'] ) ) {
			foreach ( $scaled['lines'] as $index => $display ) {
				$id = (int) $display['item_id'];

				if ( isset( $nets[ $id ] ) ) {
					$scaled['lines'][ $index ]['total'] = wc_format_decimal( $nets[ $id ] / $unit, $decimals );
					$scaled['lines'][ $index ]['tax']   = wc_format_decimal( $per_line[ $id ] / $unit, $decimals );
				}
			}
		}

		$scaled['amount']   = wc_format_decimal( ( $net_units + $tax_units ) / $unit, $decimals );
		$scaled['tax']      = wc_format_decimal( $tax_units / $unit, $decimals );
		$scaled['shipping'] = wc_format_decimal( $shipping / $unit, $decimals );

		return $scaled;
	}

	/**
	 * Share $target minor units across $parts in proportion to them, by largest
	 * remainder: the shares add up to $target exactly, and none exceeds its part
	 * while $target is at most their sum.
	 *
	 * @param array<string|int,int> $parts  Key => minor units.
	 * @param int                   $target Minor units to share out.
	 * @return array<string|int,int>
	 */
	private static function spread( array $parts, $target ) {
		$whole = array_sum( $parts );

		if ( ! $parts ) {
			return array();
		}

		if ( $whole <= 0 ) {
			// Nothing to weigh by: the first part takes it all.
			$shares = array_fill_keys( array_keys( $parts ), 0 );

			$shares[ array_key_first( $parts ) ] = $target;

			return $shares;
		}

		$shares = array();
		$rests  = array();

		foreach ( $parts as $key => $part ) {
			$shares[ $key ] = intdiv( $part * $target, $whole );
			$rests[ $key ]  = ( $part * $target ) % $whole;
		}

		$left = $target - array_sum( $shares );

		arsort( $rests );

		foreach ( array_keys( $rests ) as $key ) {
			if ( $left <= 0 ) {
				break;
			}

			++$shares[ $key ];
			--$left;
		}

		return $shares;
	}

	/**
	 * Statuses in which a request's ticked shipping has been paid, or is being.
	 * A payout that was refused goes back to approved or received, and holds none.
	 *
	 * @var string[]
	 */
	const SHIPPING_PAID_STATUSES = array( 'paying', 'awaiting_payout', 'awaiting_payment', 'needs_review', 'completed' );

	/**
	 * Whether another request on the order already paid its shipping, or is
	 * paying it: store credit and exchanges leave no shipping refund on the order
	 * to find, so the request's own `include_shipping` is the record.
	 *
	 * @param WC_Order $order      Order.
	 * @param int      $request_id Request being quoted, left out. 0 for none.
	 * @return bool
	 */
	public static function shipping_claimed( WC_Order $order, $request_id = 0 ) {
		foreach ( ReturnOS_Request::get_by_order( $order->get_id() ) as $request ) {
			if ( (int) $request->id === (int) $request_id || ! in_array( $request->status, self::SHIPPING_PAID_STATUSES, true ) ) {
				continue;
			}

			if ( ! empty( $request->meta['include_shipping'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether this order's gateway can push a refund through its API.
	 *
	 * A false here is not an error — it routes the request into the manual payout
	 * flow, which is how a large share of WooCommerce stores (COD, bank transfer,
	 * cheque) take money in the first place.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function gateway_supports_refunds( WC_Order $order ) {
		$method = $order->get_payment_method();

		if ( ! $method || ! $order->get_transaction_id() ) {
			return false;
		}

		$gateways = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();

		if ( ! isset( $gateways[ $method ] ) ) {
			return false;
		}

		return (bool) $gateways[ $method ]->supports( 'refunds' );
	}

	/**
	 * Display title of the order's gateway.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function gateway_title( WC_Order $order ) {
		$title = $order->get_payment_method_title();

		return $title ? $title : $order->get_payment_method();
	}

	/**
	 * Find a refund already created for this request, if any.
	 *
	 * @param WC_Order $order      Order.
	 * @param int      $request_id Request ID.
	 * @return WC_Order_Refund|null
	 */
	public static function find_existing( WC_Order $order, $request_id ) {
		foreach ( $order->get_refunds() as $refund ) {
			if ( (int) $refund->get_meta( self::REQUEST_META ) === (int) $request_id ) {
				return $refund;
			}
		}

		return null;
	}

	/**
	 * Create the WooCommerce refund for a request.
	 *
	 * Callers must go through ReturnOS_Payout::pay(), whose move to `paying` makes
	 * this run at most once per request. It still re-checks for an existing
	 * refund: a timeout mid-call can leave the refund created and the response lost.
	 *
	 * Options: `restock` (bool, default true) whether WooCommerce restocks the
	 * refunded units; `meta` (array) more meta for the refund, written with the
	 * request tag before its first save.
	 *
	 * @param object   $request     Request row.
	 * @param WC_Order $order       Live order.
	 * @param array    $calc        Result of calculate().
	 * @param bool     $api_refund  Whether to ask the gateway to move money.
	 * @param string   $reason      Refund reason recorded on the order.
	 * @param array    $options     Options, as above.
	 * @return WC_Order_Refund|WP_Error
	 */
	public static function create( $request, WC_Order $order, array $calc, $api_refund, $reason = '', $options = array() ) {
		$options = wp_parse_args(
			$options,
			array(
				'restock' => true,
				'meta'    => array(),
			)
		);

		$existing = self::find_existing( $order, $request->id );

		if ( $existing ) {
			return $existing;
		}

		if ( (float) $calc['amount'] <= 0 ) {
			/**
			 * Why a refund has nothing to pay.
			 *
			 * @param string   $message Message.
			 * @param object   $request Request row.
			 * @param WC_Order $order   Order.
			 */
			return new WP_Error( 'returnos_zero_refund', (string) apply_filters( 'returnos_zero_refund_message', __( 'There is nothing left to refund on this order.', 'boxback-returns-for-woocommerce' ), $request, $order ) );
		}

		// Tag the refund before its first save, not after: wc_create_refund() saves
		// it, then asks the gateway to move the money, then saves again. Tagged only
		// at the end, a crash after the gateway call would leave money moved and a
		// refund find_existing() cannot see, and the sweep would call it lost.
		//
		// It also keeps hold of the refund object. WooCommerce marks it as paid
		// (set_refunded_payment) the moment the gateway says yes; if anything
		// after that fails (a hook, the restock, a save), WooCommerce deletes its
		// record and returns an error although the money has gone.
		$made = null;
		$meta = (array) $options['meta'];
		$tag  = static function ( $refund ) use ( $request, $meta, &$made ) {
			$refund->update_meta_data( self::REQUEST_META, (int) $request->id );

			foreach ( $meta as $key => $value ) {
				$refund->update_meta_data( $key, $value );
			}

			$made = $refund;
		};

		add_action( 'woocommerce_create_refund', $tag );

		try {
			$refund = wc_create_refund(
				array(
					'order_id'       => $order->get_id(),
					'amount'         => $calc['amount'],
					'reason'         => $reason ? $reason : sprintf( 'Return %s', $request->rma_code ),
					'line_items'     => $calc['line_items'],
					'refund_payment' => (bool) $api_refund,
					'restock_items'  => (bool) $options['restock'],
				)
			);
		} finally {
			remove_action( 'woocommerce_create_refund', $tag );
		}

		if ( is_wp_error( $refund ) ) {
			// The gateway refunded and something after it failed: not a definite
			// failure, or "try again" would refund twice.
			if ( $made instanceof WC_Order_Refund && $made->get_refunded_payment() ) {
				return new WP_Error(
					'returnos_refund_after_gateway',
					sprintf(
						/* translators: %s: the error */
						__( 'The payment gateway refunded the money, but WooCommerce then failed to record the refund: %s. Check the payment in your gateway before doing anything else.', 'boxback-returns-for-woocommerce' ),
						$refund->get_error_message()
					),
					array( 'ambiguous' => true )
				);
			}

			return $refund;
		}

		$refund->update_meta_data( self::REQUEST_META, (int) $request->id );
		$refund->save();

		return $refund;
	}
}
