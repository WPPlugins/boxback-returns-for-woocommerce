<?php
/**
 * The store-credit resolution: a one-use WooCommerce coupon worth the return.
 *
 * Idempotency is stronger here than on the refund path. The coupon code is
 * derived from the request, never random, so a retry looks for the same code and
 * either finds the coupon the first attempt made or makes it now. The "we do not
 * know" case that needs_review exists for cannot arise from a coupon alone.
 *
 * Store credit never moves WooCommerce's refunded quantities. What keeps a unit
 * from being credited twice is the request itself: a completed request keeps its
 * claim on the quantity (ReturnOS_Request::OPEN_STATUSES), so the form never
 * offers those units again and no sibling's quote pays for them
 * (ReturnOS_Refund::claimed()).
 *
 * @package ReturnOS
 */

defined( 'ABSPATH' ) || exit;

/**
 * Store-credit helpers and registration.
 */
class ReturnOS_Credit {

	/**
	 * Coupon meta linking a coupon back to the request that made it.
	 */
	const REQUEST_META = '_returnos_request_id';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_filter( 'returnos_payout_handlers', array( __CLASS__, 'register' ) );
		add_filter( 'returnos_event_order_note', array( __CLASS__, 'order_note' ), 10, 4 );
	}

	/**
	 * Add the store-credit handler to the registry.
	 *
	 * @param array $handlers Resolution => handler.
	 * @return array
	 */
	public static function register( $handlers ) {
		$handlers                 = is_array( $handlers ) ? $handlers : array();
		$handlers['store_credit'] = 'ReturnOS_Payout_Credit';

		return $handlers;
	}

	/**
	 * Whether shoppers may ask for store credit: the setting is on and the store
	 * takes coupons at all.
	 *
	 * @return bool
	 */
	public static function available() {
		return 'yes' === returnos_setting( 'store_credit' ) && function_exists( 'wc_coupons_enabled' ) && wc_coupons_enabled();
	}

	/**
	 * What the store credit for a quote is worth: what the shopper paid, as a
	 * coupon spends it.
	 *
	 * A fixed-cart coupon comes off prices as the store enters them. With
	 * prices including tax that is the price the shopper pays, so the credit is
	 * the quote, tax and all. With prices before tax it comes off before tax is
	 * added, so a credit of the full quote would buy its own tax again: 50.00
	 * paid (40.00 + 10.00 VAT) as a 50.00 coupon covers 62.50 of goods. There
	 * the credit is the quote less its tax, and the 40.00 coupon covers the same
	 * 40.00 + 10.00 basket exactly. With taxes switched off, nothing is added on
	 * top of a basket, so the credit is again everything that was paid.
	 *
	 * An add-on may add a bonus for choosing credit (`returnos_credit_amount`),
	 * kept between the base and twice it. A quote the merchant lowered carries
	 * the exact credit they chose (`credit_amount`, ReturnOS_Payout::lower()),
	 * which is used as it is.
	 *
	 * @param array       $quote   ReturnOS_Refund::calculate() result.
	 * @param object|null $request Request row, for an add-on's bonus.
	 * @return string Formatted to the store's decimals.
	 */
	public static function amount( array $quote, $request = null ) {
		$decimals = wc_get_price_decimals();

		if ( isset( $quote['credit_amount'] ) && '' !== (string) $quote['credit_amount'] ) {
			return wc_format_decimal( max( 0, (float) $quote['credit_amount'] ), $decimals );
		}

		$base = self::base_amount( $quote );

		/**
		 * The store credit a quote buys, before the coupon is made.
		 *
		 * Kept between the base and twice the base.
		 *
		 * @param string      $amount  Base credit, formatted.
		 * @param array       $quote   ReturnOS_Refund::calculate() result.
		 * @param object|null $request Request row, when known.
		 */
		$filtered = apply_filters( 'returnos_credit_amount', $base, $quote, $request );
		$filtered = is_numeric( $filtered ) ? (float) $filtered : (float) $base;

		return wc_format_decimal( max( (float) $base, min( $filtered, 2 * (float) $base ) ), $decimals );
	}

	/**
	 * The credit a quote buys before any add-on bonus.
	 *
	 * @param array $quote ReturnOS_Refund::calculate() result.
	 * @return string Formatted to the store's decimals.
	 */
	public static function base_amount( array $quote ) {
		$decimals = wc_get_price_decimals();
		$amount   = (float) $quote['amount'];

		if ( wc_tax_enabled() && ! wc_prices_include_tax() && isset( $quote['tax'] ) ) {
			$amount -= (float) $quote['tax'];
		}

		return wc_format_decimal( max( 0, round( $amount, $decimals ) ), $decimals );
	}

	/**
	 * Whether store credit is issued before tax: taxes on, prices entered
	 * without tax. amount() then leaves the tax out, because the coupon comes
	 * off before tax and so covers it.
	 *
	 * @return bool
	 */
	public static function before_tax() {
		return wc_tax_enabled() && ! wc_prices_include_tax();
	}

	/**
	 * One line for the shopper, shown next to a credit amount only when the
	 * credit is issued before tax, so a coupon smaller than the refund total
	 * does not look short. '' in every other tax setup.
	 *
	 * @return string
	 */
	public static function tax_note() {
		return self::before_tax()
			? __( 'Applied before tax, so it also covers the tax on these items.', 'boxback-returns-for-woocommerce' )
			: '';
	}

	/**
	 * Hex characters of the request token in a coupon code.
	 */
	const TOKEN_CHARS = 8;

	/**
	 * Hex characters in codes made by earlier versions, still looked up.
	 */
	const LEGACY_TOKEN_CHARS = 4;

	/**
	 * The coupon code for a request, e.g. `rma-1042-2-a3f9c07e`.
	 *
	 * The request's own RMA code, so a merchant reading their coupon list sees
	 * what it paid for, plus eight hex characters of its token, so the code
	 * cannot be guessed from the order number (four were 65,536 tries) and does
	 * not collide with a coupon the merchant already calls RMA-1042. Lowercase,
	 * as WooCommerce matches codes.
	 *
	 * @param object $request Request row.
	 * @param int    $chars   Token characters; LEGACY_TOKEN_CHARS for old codes.
	 * @return string
	 */
	public static function code( $request, $chars = self::TOKEN_CHARS ) {
		$rma   = strtolower( (string) $request->rma_code );
		$token = strtolower( substr( (string) $request->token, 0, max( 1, (int) $chars ) ) );

		return sanitize_title( $rma . '-' . $token );
	}

	/**
	 * The coupon this request made, if it exists: under today's code, or the
	 * shorter one an earlier version gave it.
	 *
	 * A coupon with the code but without our meta is the merchant's own, not
	 * ours: it is never taken as the payout.
	 *
	 * @param object $request Request row.
	 * @return WC_Coupon|null
	 */
	public static function find_coupon( $request ) {
		foreach ( array( self::TOKEN_CHARS, self::LEGACY_TOKEN_CHARS ) as $chars ) {
			$id = wc_get_coupon_id_by_code( self::code( $request, $chars ) );

			if ( ! $id ) {
				continue;
			}

			$coupon = new WC_Coupon( $id );

			if ( (int) $coupon->get_meta( self::REQUEST_META ) === (int) $request->id ) {
				return $coupon;
			}
		}

		return null;
	}

	/**
	 * Order-note text for the credit event.
	 *
	 * @param string $text    Note text so far.
	 * @param string $type    Event type.
	 * @param object $request Request row.
	 * @param array  $data    Event data.
	 * @return string
	 */
	public static function order_note( $text, $type, $request, $data ) {
		if ( 'credit_issued' !== $type || ! is_object( $request ) ) {
			return $text;
		}

		$amount = isset( $data['amount'] ) ? wp_strip_all_tags( wc_price( $data['amount'] ) ) : '';

		return sprintf(
			/* translators: 1: amount, 2: RMA code */
			__( 'Store credit of %1$s issued for return %2$s.', 'boxback-returns-for-woocommerce' ),
			$amount,
			$request->rma_code
		);
	}
}
