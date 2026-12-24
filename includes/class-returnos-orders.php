<?php
/**
 * Order lookup by the number a customer quotes.
 *
 * @package ReturnOS
 */

defined( 'ABSPATH' ) || exit;

/**
 * Resolves orders for the guest return link and the EU withdrawal form.
 */
class ReturnOS_Orders {

	/**
	 * Resolve an order from the number a customer quotes.
	 *
	 * @param string $number Order number as the customer sees it.
	 * @param string $email  Billing email, matched case-insensitively.
	 * @return WC_Order|null
	 */
	public static function find( $number, $email ) {
		$order = null;

		// Order emails print the number as "#1234", and that is what gets pasted.
		$number = ltrim( trim( (string) $number ), '#' );

		// Most stores: the number is the ID.
		//
		// The order number is confirmed rather than assumed. On a store with a
		// sequential-order-number plugin the printed number is not the ID, but an
		// order usually *does* exist at that ID — a different one. Accepting it
		// silently returned the wrong order to anyone whose email happened to match
		// both, which on a store cloned from production is most customers: they
		// were shown an unrelated old order and told nothing of theirs could be
		// returned. Disagreement here means "not this one", so the scan below still
		// gets its turn.
		if ( ctype_digit( $number ) ) {
			$candidate = wc_get_order( (int) $number );

			if ( $candidate instanceof WC_Order && (string) $candidate->get_order_number() === $number ) {
				$order = $candidate;
			}
		}

		// Everything else: ask the store what it calls each of this customer's
		// orders and take the one that matches.
		//
		// Not a meta_query on `_order_number`. Numbering plugins disagree about
		// which key they write — some write none — and since WooCommerce 9.2
		// `wc_get_orders()` reports meta_query as unsupported on the CPT datastore,
		// so that lookup both warns and cannot be relied on to filter. Every one of
		// those plugins does hook `woocommerce_order_number`, which is what
		// `get_order_number()` returns, so reading it is the one answer that is
		// right on all of them.
		//
		// Scoped to the email we were given, so it can answer no question the
		// caller could not already ask, and the check below still has to pass.
		//
		// 30 orders back, which covers any order still inside a return
		// window. Widen it only if a real store reports a miss.
		if ( ! $order && '' !== $email ) {
			$recent = wc_get_orders(
				array(
					'billing_email' => $email,
					'limit'         => 30,
					'orderby'       => 'date',
					'order'         => 'DESC',
				)
			);

			foreach ( $recent as $candidate ) {
				if ( $candidate instanceof WC_Order && (string) $candidate->get_order_number() === $number ) {
					$order = $candidate;
					break;
				}
			}
		}

		if ( ! $order ) {
			return null;
		}

		if ( ! hash_equals( strtolower( $order->get_billing_email() ), strtolower( $email ) ) ) {
			return null;
		}

		return $order;
	}
}
