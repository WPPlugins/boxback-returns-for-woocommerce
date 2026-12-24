<?php
/**
 * The single door every payout goes through.
 *
 * The money rules, ported from the old hosted service:
 *
 * 1. Claim the request (CAS to `paying`) before any money moves. A crash leaves
 *    a `paying` row behind, never a payout nobody knows about.
 * 2. Reconcile before retrying. The sweep looks at `paying` rows older than ten
 *    minutes: a payout found settles the row, none found sends it to
 *    `needs_review`, which nothing retries by itself.
 * 3. Re-quote from the live order at pay time, and refuse when it no longer
 *    matches what the merchant saw.
 * 4. A refund made on the order outside Boxback after the request was filed
 *    (or after the merchant last acknowledged one) blocks every payout until
 *    the merchant acknowledges it.
 *
 * @package ReturnOS
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pays requests out through the handler registered for their resolution.
 */
class ReturnOS_Payout {

	/**
	 * Action Scheduler hook for the sweep.
	 */
	const SWEEP_HOOK = 'returnos_sweep';

	/**
	 * Seconds a request may sit in `paying` before the sweep looks at it.
	 */
	const STALE_AFTER = 600;

	/**
	 * Statuses a payout can start from.
	 *
	 * @var string[]
	 */
	const PAYABLE = array( 'approved', 'received' );

	/**
	 * Resolutions whose quote is capped at what the order can still refund, and
	 * which the merchant may pay out for less than the quote. Not exchanges: the
	 * credit buys the replacement.
	 *
	 * @var string[]
	 */
	const LOWERABLE = array( 'refund', 'store_credit' );

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( self::SWEEP_HOOK, array( __CLASS__, 'sweep' ) );
	}

	/**
	 * The handler registry: resolution => handler object or class name.
	 *
	 * @return array<string,ReturnOS_Payout_Handler|string>
	 */
	public static function handlers() {
		/**
		 * Payout handlers, keyed by resolution.
		 *
		 * Each value is an object implementing ReturnOS_Payout_Handler, or the
		 * name of a class that does and takes no constructor arguments.
		 *
		 * @param array $handlers Resolution => handler.
		 */
		$handlers = apply_filters( 'returnos_payout_handlers', array( 'refund' => 'ReturnOS_Payout_Refund' ) );

		return is_array( $handlers ) ? $handlers : array();
	}

	/**
	 * The handler for one resolution, or null when there is none.
	 *
	 * @param string $resolution Resolution.
	 * @return ReturnOS_Payout_Handler|null
	 */
	public static function handler( $resolution ) {
		$handlers = self::handlers();

		if ( ! isset( $handlers[ $resolution ] ) ) {
			return null;
		}

		$handler = $handlers[ $resolution ];

		if ( is_string( $handler ) && class_exists( $handler ) ) {
			$handler = new $handler();
		}

		return $handler instanceof ReturnOS_Payout_Handler ? $handler : null;
	}

	/**
	 * Pay a request out.
	 *
	 * Arguments: `expected_amount` (string|null) what the merchant saw, refused
	 * when the live quote differs; `include_shipping` (bool) refund shipping too;
	 * `actor` (merchant, customer or system; default merchant); `reason` (string)
	 * the refund reason recorded on the order; `amount` (string|null) pay less
	 * than the quote: for refund and store credit checked here, above zero and
	 * at most the quote (for store credit, at most the credit the quote buys),
	 * after `expected_amount`; any other resolution's handler gets it as it
	 * was posted, in $args (an exchange reads it as the credit toward the
	 * replacement). Other keys pass through to the handler untouched.
	 *
	 * @param int   $request_id Request ID.
	 * @param array $args       Arguments, as above.
	 * @return array|WP_Error The settlement on success.
	 */
	public static function pay( $request_id, $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'expected_amount'  => null,
				'include_shipping' => false,
				'actor'            => 'merchant',
				'reason'           => '',
				'amount'           => null,
			)
		);

		$request = ReturnOS_Request::get( $request_id );

		if ( ! $request ) {
			return new WP_Error( 'returnos_missing', __( 'That request no longer exists.', 'boxback-returns-for-woocommerce' ) );
		}

		$amount = null;

		if ( null !== $args['amount'] && '' !== (string) $args['amount'] && in_array( $request->resolution, self::LOWERABLE, true ) ) {
			// Plain digits only: is_numeric() takes "1e3", which
			// wc_format_decimal() would turn into 13.
			$amount = preg_match( '/^\d+(\.\d+)?$/', trim( (string) $args['amount'] ) ) ? wc_format_decimal( trim( (string) $args['amount'] ), wc_get_price_decimals() ) : '';

			// Refused before the claim: nothing to put back.
			if ( '' === $amount || (float) $amount <= 0 ) {
				return new WP_Error( 'returnos_bad_amount', __( 'Enter an amount above zero. Nothing was paid.', 'boxback-returns-for-woocommerce' ) );
			}
		}

		$from = $request->status;

		if ( ! in_array( $from, self::PAYABLE, true ) ) {
			return new WP_Error( 'returnos_not_payable', __( 'This request is not waiting for a payout, so nothing was paid.', 'boxback-returns-for-woocommerce' ) );
		}

		$handler = self::handler( $request->resolution );

		if ( ! $handler ) {
			return new WP_Error( 'returnos_no_handler', self::no_handler_message( $request ) );
		}

		if ( ! wc_get_order( $request->order_id ) instanceof WC_Order ) {
			return new WP_Error( 'returnos_missing_order', __( 'The order behind this request has been deleted.', 'boxback-returns-for-woocommerce' ) );
		}

		// The claim. A second click, a second tab or the sweep finds nothing to move.
		if ( ! ReturnOS_Request::transition( $request->id, $from, 'paying' ) ) {
			return new WP_Error( 'returnos_already_handled', __( 'Somebody already handled this request, so nothing was changed.', 'boxback-returns-for-woocommerce' ) );
		}

		ReturnOS_Request::update_meta(
			$request->id,
			array(
				'paying_from'      => $from,
				'include_shipping' => (bool) $args['include_shipping'],
			)
		);

		// One payout per order at a time, from the quote to the money. Two siblings
		// paid at the same instant would otherwise each count the other at pro
		// rata and each take the last units' remainder (3.34 + 3.34 where 3.34 +
		// 3.33 was left). Under the lock the second quotes after the first one's
		// refund is on the order. Taken after the claim, so a second click still
		// fails fast on the claim instead of waiting here.
		$order_id = (int) $request->order_id;

		if ( ! ReturnOS_Request::lock_order( $order_id ) ) {
			return self::refuse(
				$request,
				$from,
				'busy',
				__( 'Another payout on this order is running right now, so nothing was paid. Try again in a moment.', 'boxback-returns-for-woocommerce' ),
				array(),
				$args['actor']
			);
		}

		try {
			// Both read fresh, after the claim and under the lock: the order may
			// have changed since the merchant loaded the page.
			$request = ReturnOS_Request::get( $request->id );
			$order   = wc_get_order( $request->order_id );

			$outside = self::outside_refund( $request, $order );

			if ( $outside ) {
				return self::refuse(
					$request,
					$from,
					'outside_refund',
					sprintf(
						/* translators: %s: refund ID */
						__( 'Refund #%s was made on this order outside Boxback after this return was filed, so nothing was paid. Check the order, then acknowledge it before paying.', 'boxback-returns-for-woocommerce' ),
						$outside[0]->get_id()
					),
					array( 'refund_ids' => self::ids( $outside ) ),
					$args['actor']
				);
			}

			$quote = self::quote( $request, $order, (bool) $args['include_shipping'] );

			if ( null !== $args['expected_amount'] && '' !== $args['expected_amount'] ) {
				$decimals = wc_get_price_decimals();
				$expected = wc_format_decimal( $args['expected_amount'], $decimals );
				$live     = wc_format_decimal( $quote['amount'], $decimals );

				if ( $expected !== $live ) {
					return self::refuse(
						$request,
						$from,
						'amount_changed',
						sprintf(
							/* translators: 1: amount the merchant saw, 2: amount now */
							__( 'The amount changed from %1$s to %2$s since the page was loaded, so nothing was paid. Check the order and try again.', 'boxback-returns-for-woocommerce' ),
							wp_strip_all_tags( wc_price( $expected, array( 'currency' => $order->get_currency() ) ) ),
							wp_strip_all_tags( wc_price( $live, array( 'currency' => $order->get_currency() ) ) )
						),
						array(
							'expected' => $expected,
							'amount'   => $live,
						),
						$args['actor']
					);
				}
			}

			// The quote as it stands before any lower amount, kept for the
			// record: an add-on reads it to see what a lower payout held back
			// (a restocking fee), on every path that settles this payout.
			if ( in_array( $request->resolution, self::LOWERABLE, true ) ) {
				ReturnOS_Request::update_meta(
					$request->id,
					array(
						'quote_amount'   => wc_format_decimal( $quote['amount'], wc_get_price_decimals() ),
						'quote_shipping' => wc_format_decimal( isset( $quote['shipping'] ) ? $quote['shipping'] : 0, wc_get_price_decimals() ),
					)
				);
			}

			// No amount typed: an add-on may propose one (a restocking fee),
			// checked below exactly like a typed amount.
			if ( null === $amount ) {
				$amount = self::default_amount( $request, $quote );
			}

			// The merchant's lower amount comes after the check above: that one
			// protects the quote they saw, this one only ever pays less of it.
			if ( null !== $amount ) {
				$lowered = self::lower( $request->resolution, $quote, $amount, $request );

				if ( is_wp_error( $lowered ) ) {
					return self::refuse(
						$request,
						$from,
						'amount_too_high',
						$lowered->get_error_message(),
						$lowered->get_error_data(),
						$args['actor']
					);
				}

				$quote = $lowered;
			}

			try {
				$result = $handler->pay( $request, $order, $quote, $args );
			} catch ( Throwable $e ) {
				$result = new WP_Error( 'returnos_payout_exception', $e->getMessage(), array( 'ambiguous' => true ) );
			}
		} finally {
			// Nothing inside takes this order's lock, so this is the one release
			// that matches the GET_LOCK above.
			ReturnOS_Request::unlock_order( $order_id );
		}

		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();

			if ( is_array( $data ) && ! empty( $data['ambiguous'] ) ) {
				self::to_review( $request, $result->get_error_message(), $args['actor'] );

				return new WP_Error( 'returnos_needs_review', $result->get_error_message() );
			}

			return self::refuse(
				$request,
				$from,
				'refund' === $request->resolution ? 'refund_failed' : $request->resolution . '_failed',
				$result->get_error_message(),
				array( 'code' => $result->get_error_code() ),
				$args['actor']
			);
		}

		if ( ! is_array( $result ) || empty( $result['status'] ) ) {
			self::to_review( $request, __( 'The payout gave no clear answer.', 'boxback-returns-for-woocommerce' ), $args['actor'] );

			return new WP_Error( 'returnos_needs_review', __( 'The payout gave no clear answer. Check the order before doing anything else.', 'boxback-returns-for-woocommerce' ) );
		}

		$settled = self::settle( $request, 'paying', $result, $args['actor'] );

		return is_wp_error( $settled ) ? $settled : $result;
	}

	/**
	 * What paying a request out is worth now: ReturnOS_Refund::calculate(), and
	 * for a refund or store credit capped at what WooCommerce can still refund on
	 * the order (ReturnOS_Refund::refundable()). An amount-only refund made by
	 * hand leaves the line totals as they were, so without the cap the quote asks
	 * for more than WooCommerce will refund and the payout can never go through.
	 *
	 * The merchant's page and pay() both quote through here, so the amount the
	 * page posts back is the one pay() compares.
	 *
	 * @param object   $request          Request row.
	 * @param WC_Order $order            Live order.
	 * @param bool     $include_shipping Whether shipping is refunded too.
	 * @return array calculate() result, scaled down when capped; `capped` holds
	 *               the cap when it applied.
	 */
	public static function quote( $request, WC_Order $order, $include_shipping = false ) {
		$quote = ReturnOS_Refund::calculate( $order, ReturnOS_Request::quantities( $request ), (bool) $include_shipping, $request->id );

		if ( ! in_array( $request->resolution, self::LOWERABLE, true ) ) {
			return $quote;
		}

		$cap = ReturnOS_Refund::refundable( $order, $request->id );

		/**
		 * The most a refund or store credit may pay out for this request. By
		 * default what WooCommerce can still refund on the order.
		 *
		 * @param string   $cap     Formatted cap.
		 * @param object   $request Request row.
		 * @param WC_Order $order   Order.
		 * @param array    $quote   ReturnOS_Refund::calculate() result, before the cap.
		 */
		$cap = wc_format_decimal( (string) apply_filters( 'returnos_payout_cap', $cap, $request, $order, $quote ), wc_get_price_decimals() );

		if ( (float) $quote['amount'] > (float) $cap ) {
			$quote           = ReturnOS_Refund::scale( $quote, $cap );
			$quote['capped'] = $cap;
		}

		return $quote;
	}

	/**
	 * The most the merchant can pay out for a quote: the refund, or the credit
	 * the quote buys (ReturnOS_Credit::amount(), pre-tax where prices exclude it).
	 *
	 * @param string      $resolution Resolution.
	 * @param array       $quote      quote() result.
	 * @param object|null $request    Request row, for an add-on's credit bonus.
	 * @return string
	 */
	public static function most( $resolution, array $quote, $request = null ) {
		return 'store_credit' === $resolution
			? ReturnOS_Credit::amount( $quote, $request )
			: wc_format_decimal( $quote['amount'], wc_get_price_decimals() );
	}

	/**
	 * What a payout pays when the merchant types no amount: null for the full
	 * quote, or an add-on's proposal (a restocking fee kept back from a
	 * refund). The admin payout box shows it pre-filled.
	 *
	 * @param object $request Request row.
	 * @param array  $quote   quote() result.
	 * @return string|null Formatted, above zero and at most the quote; null for all of it.
	 */
	public static function default_amount( $request, array $quote ) {
		if ( ! is_object( $request ) || ! in_array( $request->resolution, self::LOWERABLE, true ) ) {
			return null;
		}

		/**
		 * What to pay when the merchant types no amount. Null pays the full quote.
		 *
		 * Checked like an amount the merchant typed: above zero, at most the most.
		 *
		 * @param string|null $amount  Null.
		 * @param object      $request Request row.
		 * @param array       $quote   quote() result.
		 */
		$amount = apply_filters( 'returnos_payout_default_amount', null, $request, $quote );

		if ( null === $amount || '' === $amount || ! is_scalar( $amount ) || ! preg_match( '/^\d+(\.\d+)?$/', trim( (string) $amount ) ) ) {
			return null;
		}

		$decimals = wc_get_price_decimals();
		$amount   = wc_format_decimal( trim( (string) $amount ), $decimals );
		$most     = self::most( $request->resolution, $quote, $request );

		if ( (float) $amount <= 0 || round( (float) $amount - (float) $most, $decimals ) >= 0 ) {
			return null;
		}

		return $amount;
	}

	/**
	 * The quote brought down to what the merchant chose to pay.
	 *
	 * For store credit on a store whose prices exclude tax, $amount is the
	 * coupon, which is the pre-tax part: that part is brought to $amount and the
	 * tax with it, so ReturnOS_Credit::amount() gives exactly $amount.
	 *
	 * With an add-on's credit bonus the most is more than the quote buys: the
	 * quote is brought down in the same proportion as $amount to the most, and
	 * carries $amount as its exact credit (`credit_amount`).
	 *
	 * @param string      $resolution Resolution, one of LOWERABLE.
	 * @param array       $quote      quote() result.
	 * @param string      $amount     Formatted, above zero.
	 * @param object|null $request    Request row, for an add-on's credit bonus.
	 * @return array|WP_Error The quote, or an error when $amount is above the most.
	 */
	private static function lower( $resolution, array $quote, $amount, $request = null ) {
		$decimals = wc_get_price_decimals();
		$most     = self::most( $resolution, $quote, $request );

		if ( round( (float) $amount - (float) $most, $decimals ) > 0 ) {
			return new WP_Error(
				'returnos_amount_too_high',
				sprintf(
					/* translators: 1: amount entered, 2: the most this return can pay */
					__( 'The amount to pay, %1$s, is more than the %2$s this return is worth, so nothing was paid.', 'boxback-returns-for-woocommerce' ),
					wp_strip_all_tags( wc_price( $amount ) ),
					wp_strip_all_tags( wc_price( $most ) )
				),
				array(
					'amount' => $amount,
					'most'   => $most,
				)
			);
		}

		if ( $amount === $most ) {
			return $quote;
		}

		// A lower refund comes off the goods: the shipping it includes is
		// refunded in full.
		if ( 'store_credit' !== $resolution ) {
			return ReturnOS_Refund::scale_goods( $quote, $amount );
		}

		// The share of the quote the credit stands for: all of $amount without
		// a bonus, $amount / most of the base with one.
		$base   = ReturnOS_Credit::base_amount( $quote );
		$target = (float) $most > 0 ? round( (float) $base * (float) $amount / (float) $most, $decimals ) : 0.0;

		if ( wc_tax_enabled() && ! wc_prices_include_tax() && (float) $most > 0 ) {
			$tax    = round( (float) $quote['tax'] * (float) $amount / (float) $most, $decimals );
			$scaled = ReturnOS_Refund::scale_parts( $quote, $target, $tax );
		} else {
			$scaled = ReturnOS_Refund::scale( $quote, wc_format_decimal( $target, $decimals ) );
		}

		$scaled['credit_amount'] = $amount;

		return $scaled;
	}

	/**
	 * Move a request to where its settlement says, and record what it produced.
	 *
	 * @param object $request    Request row.
	 * @param string $from       Status it is in now.
	 * @param array  $settlement Settlement (see ReturnOS_Payout_Handler).
	 * @param string $actor      Who settled it.
	 * @return true|WP_Error
	 */
	private static function settle( $request, $from, array $settlement, $actor ) {
		$status = (string) $settlement['status'];

		if ( ! ReturnOS_Request::transition( $request->id, $from, $status ) ) {
			return new WP_Error( 'returnos_already_handled', __( 'Somebody already handled this request, so nothing was changed.', 'boxback-returns-for-woocommerce' ) );
		}

		if ( isset( $settlement['payout_ref'] ) && '' !== (string) $settlement['payout_ref'] ) {
			ReturnOS_Request::set_payout_ref( $request->id, (string) $settlement['payout_ref'] );
		}

		ReturnOS_Request::update_meta(
			$request->id,
			array_merge(
				array( 'refund_error' => '' ),
				isset( $settlement['meta'] ) && is_array( $settlement['meta'] ) ? $settlement['meta'] : array()
			)
		);

		if ( ! empty( $settlement['event'] ) ) {
			ReturnOS_Events::add(
				$request->id,
				$actor,
				$settlement['event'],
				isset( $settlement['event_data'] ) && is_array( $settlement['event_data'] ) ? $settlement['event_data'] : array()
			);
		}

		// Only our own hooks: a handler names one of the documented actions.
		if ( ! empty( $settlement['action'] ) && 0 === strpos( (string) $settlement['action'], 'returnos_' ) ) {
			do_action( (string) $settlement['action'], (int) $request->id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Prefix checked above.
		}

		/**
		 * Fires once a payout has settled a request.
		 *
		 * @param int    $request_id Request ID.
		 * @param string $status     The status it settled in.
		 * @param array  $settlement The settlement.
		 */
		do_action( 'returnos_payout_settled', (int) $request->id, $status, $settlement );

		return true;
	}

	/**
	 * Put a claimed request back where it was, keeping the reason.
	 *
	 * @param object $request Request row, `paying`.
	 * @param string $back_to Status to return to.
	 * @param string $type    Event type and error code suffix.
	 * @param string $message What to tell the merchant.
	 * @param array  $data    Event data.
	 * @param string $actor   Who was paying.
	 * @return WP_Error
	 */
	private static function refuse( $request, $back_to, $type, $message, $data, $actor ) {
		ReturnOS_Request::update_meta( $request->id, array( 'refund_error' => $message ) );
		ReturnOS_Request::transition( $request->id, 'paying', $back_to );
		ReturnOS_Events::add( $request->id, $actor, $type, $data );

		return new WP_Error( 'returnos_' . $type, $message );
	}

	/**
	 * Send a claimed request to needs_review.
	 *
	 * @param object $request Request row, `paying`.
	 * @param string $reason  Why.
	 * @param string $actor   Who was paying.
	 */
	private static function to_review( $request, $reason, $actor ) {
		ReturnOS_Request::update_meta( $request->id, array( 'review_reason' => $reason ) );

		if ( ReturnOS_Request::transition( $request->id, 'paying', 'needs_review' ) ) {
			ReturnOS_Events::add( $request->id, $actor, 'needs_review', array( 'reason' => $reason ) );
		}
	}

	/**
	 * The merchant has paid a manual payout by hand.
	 *
	 * @param int $request_id Request ID.
	 * @return bool Whether this call moved it.
	 */
	public static function mark_paid( $request_id ) {
		if ( ! ReturnOS_Request::transition( $request_id, 'awaiting_payout', 'completed' ) ) {
			return false;
		}

		$request = ReturnOS_Request::get( $request_id );

		ReturnOS_Request::update_meta( $request_id, array( 'paid_at' => current_time( 'mysql', true ) ) );
		ReturnOS_Events::add(
			$request_id,
			'merchant',
			'paid_by_hand',
			array( 'amount' => $request ? ReturnOS_Figures::owed( $request ) : '' )
		);

		/** This action is documented in includes/class-returnos-payout.php */
		do_action( 'returnos_refund_issued', (int) $request_id );

		return true;
	}

	/**
	 * Settle or flag every request stuck in `paying`. The Action Scheduler job.
	 *
	 * @return int Requests looked at.
	 */
	public static function sweep() {
		$stale = ReturnOS_Request::stale_paying( self::STALE_AFTER );

		foreach ( $stale as $request ) {
			self::reconcile( $request );
		}

		return count( $stale );
	}

	/**
	 * Settle one `paying` request from what is on the order, or flag it.
	 *
	 * @param object $request Request row, `paying`.
	 * @return string The status it ended in.
	 */
	public static function reconcile( $request ) {
		$order   = wc_get_order( $request->order_id );
		$handler = self::handler( $request->resolution );
		$found   = null;

		if ( $order instanceof WC_Order && $handler ) {
			try {
				$found = $handler->find_existing( $request, $order );
			} catch ( Throwable $e ) {
				$found = null;
			}
		}

		if ( is_array( $found ) && ! empty( $found['status'] ) ) {
			$found['event_data'] = array_merge(
				isset( $found['event_data'] ) && is_array( $found['event_data'] ) ? $found['event_data'] : array(),
				array( 'reconciled' => true )
			);

			self::settle( $request, 'paying', $found, 'system' );
		} elseif ( ! $handler ) {
			self::to_review( $request, self::no_handler_message( $request ), 'system' );
		} else {
			self::to_review( $request, __( 'The payout was interrupted and no record of it was found on the order.', 'boxback-returns-for-woocommerce' ), 'system' );
		}

		$fresh = ReturnOS_Request::get( $request->id );

		return $fresh ? $fresh->status : '';
	}

	/**
	 * Why a request cannot be paid or checked here: nothing handles its kind of
	 * return (an exchange, without Boxback Pro).
	 *
	 * @param object $request Request row.
	 * @return string
	 */
	private static function no_handler_message( $request ) {
		return 'exchange' === $request->resolution
			? __( 'This exchange needs Boxback Pro to pay out or to be checked. Nothing was changed. Install and activate Boxback Pro, or settle it with the customer yourself.', 'boxback-returns-for-woocommerce' )
			: __( 'This kind of return cannot be paid out here.', 'boxback-returns-for-woocommerce' );
	}

	/**
	 * The merchant's answer to a request in needs_review.
	 *
	 * @param int    $request_id Request ID.
	 * @param string $choice     went_through or never_happened.
	 * @return true|WP_Error
	 */
	public static function resolve_review( $request_id, $choice ) {
		$request = ReturnOS_Request::get( $request_id );

		if ( ! $request || 'needs_review' !== $request->status ) {
			return new WP_Error( 'returnos_not_in_review', __( 'This request is not waiting for a check, so nothing was changed.', 'boxback-returns-for-woocommerce' ) );
		}

		if ( 'went_through' === $choice ) {
			$order   = wc_get_order( $request->order_id );
			$handler = self::handler( $request->resolution );

			if ( ! $handler ) {
				return new WP_Error( 'returnos_no_handler', self::no_handler_message( $request ) );
			}

			if ( ! $order instanceof WC_Order ) {
				return new WP_Error( 'returnos_missing_order', __( 'The order behind this request has been deleted.', 'boxback-returns-for-woocommerce' ) );
			}

			$settlement = $handler->find_existing( $request, $order );

			if ( ! is_array( $settlement ) || empty( $settlement['status'] ) ) {
				$settlement = $handler->settle_without_record( $request, $order );
			}

			// A handler can refuse: what is on the order says it did not happen.
			if ( is_wp_error( $settlement ) ) {
				return $settlement;
			}

			$settled = self::settle( $request, 'needs_review', $settlement, 'merchant' );

			if ( is_wp_error( $settled ) ) {
				return $settled;
			}
		} elseif ( 'never_happened' === $choice ) {
			/**
			 * Refuse "It never happened, try again": return a WP_Error when what
			 * is known says money already moved, so paying again would pay twice.
			 *
			 * @param WP_Error|null $refusal Null to allow it.
			 * @param object        $request Request row.
			 */
			$refusal = apply_filters( 'returnos_never_happened_refusal', null, $request );

			if ( is_wp_error( $refusal ) ) {
				return $refusal;
			}

			$back = isset( $request->meta['paying_from'] ) && in_array( $request->meta['paying_from'], self::PAYABLE, true ) ? $request->meta['paying_from'] : 'approved';

			if ( ! ReturnOS_Request::transition( $request->id, 'needs_review', $back ) ) {
				return new WP_Error( 'returnos_already_handled', __( 'Somebody already handled this request, so nothing was changed.', 'boxback-returns-for-woocommerce' ) );
			}
		} else {
			return new WP_Error( 'returnos_bad_choice', __( 'Unknown choice.', 'boxback-returns-for-woocommerce' ) );
		}

		ReturnOS_Request::update_meta( $request->id, array( 'review_reason' => '' ) );
		ReturnOS_Events::add( $request->id, 'merchant', 'review_resolved', array( 'choice' => $choice ) );

		return true;
	}

	/**
	 * Refunds made on the order outside Boxback since the request was filed,
	 * or since the merchant last acknowledged one, that could cover its items.
	 *
	 * Any refund carrying our request meta is ours or a sibling return's. One that
	 * names no product lines could be for anything, so it counts. Port of
	 * outsideSince() from the old hosted service.
	 *
	 * @param object        $request Request row.
	 * @param WC_Order|null $order   Live order; loaded when omitted.
	 * @return WC_Order_Refund[]|null
	 */
	public static function outside_refund( $request, $order = null ) {
		$order = $order instanceof WC_Order ? $order : wc_get_order( $request->order_id );

		if ( ! $order instanceof WC_Order ) {
			return null;
		}

		$since = strtotime( $request->created_at . ' UTC' );

		if ( ! empty( $request->meta['outside_ack_at'] ) ) {
			$since = max( $since, (int) strtotime( $request->meta['outside_ack_at'] . ' UTC' ) );
		}

		$item_ids = array_keys( ReturnOS_Request::quantities( $request ) );
		$found    = array();

		foreach ( $order->get_refunds() as $refund ) {
			if ( '' !== (string) $refund->get_meta( ReturnOS_Refund::REQUEST_META ) ) {
				continue;
			}

			$created = $refund->get_date_created();

			if ( ! $created || $created->getTimestamp() <= $since ) {
				continue;
			}

			$lines = array();

			foreach ( $refund->get_items() as $line ) {
				$lines[] = (int) $line->get_meta( '_refunded_item_id' );
			}

			$lines = array_filter( $lines );

			if ( $lines && ! array_intersect( $lines, $item_ids ) ) {
				continue;
			}

			$found[] = $refund;
		}

		return $found ? $found : null;
	}

	/**
	 * The merchant has checked the outside refund(s): lift the guard until the
	 * next one.
	 *
	 * @param int $request_id Request ID.
	 * @return bool
	 */
	public static function acknowledge_outside( $request_id ) {
		$request = ReturnOS_Request::get( $request_id );

		if ( ! $request ) {
			return false;
		}

		$outside = self::outside_refund( $request );

		ReturnOS_Request::update_meta( $request_id, array( 'outside_ack_at' => current_time( 'mysql', true ) ) );
		ReturnOS_Events::add( $request_id, 'merchant', 'outside_refund_acknowledged', array( 'refund_ids' => $outside ? self::ids( $outside ) : array() ) );

		return true;
	}

	/**
	 * IDs of a list of refunds.
	 *
	 * @param WC_Order_Refund[] $refunds Refunds.
	 * @return int[]
	 */
	private static function ids( $refunds ) {
		return array_map(
			static function ( $refund ) {
				return (int) $refund->get_id();
			},
			$refunds
		);
	}
}
