<?php
/**
 * The timeline: every thing that happened to a request, in order.
 *
 * Events hold no personal data on purpose: who the customer is lives on the
 * request row, which the privacy eraser anonymises. An event says what happened,
 * who did it (merchant, customer or system), and the figures involved.
 *
 * @package ReturnOS
 */

defined( 'ABSPATH' ) || exit;

/**
 * CRUD over {$wpdb->prefix}returnos_events, plus the order notes for key events.
 */
class ReturnOS_Events {

	/**
	 * Who can act on a request.
	 *
	 * @var string[]
	 */
	const ACTORS = array( 'merchant', 'customer', 'system' );

	/**
	 * Fully-qualified table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;

		return $wpdb->prefix . 'returnos_events';
	}

	/**
	 * Record an event, and a private order note when the type is a key one.
	 *
	 * @param int    $request_id Request ID.
	 * @param string $actor      merchant, customer or system.
	 * @param string $type       Event type, e.g. `approved` or `refund_issued`.
	 * @param array  $data       Figures worth keeping. No personal data.
	 * @return int Event ID, or 0 when it could not be saved.
	 */
	public static function add( $request_id, $actor, $type, $data = array() ) {
		global $wpdb;

		$actor = in_array( $actor, self::ACTORS, true ) ? $actor : 'system';
		$type  = substr( sanitize_key( $type ), 0, 60 );
		$data  = is_array( $data ) ? $data : array();

		if ( 'merchant' === $actor && ! isset( $data['user_id'] ) && get_current_user_id() ) {
			$data['user_id'] = get_current_user_id();
		}

		$inserted = $wpdb->insert(
			self::table(),
			array(
				'request_id' => (int) $request_id,
				'actor'      => $actor,
				'type'       => $type,
				'data'       => wp_json_encode( $data ),
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%s', '%s', '%s' )
		);

		if ( ! $inserted ) {
			return 0;
		}

		$event_id = (int) $wpdb->insert_id;

		self::order_note( $request_id, $actor, $type, $data );

		/**
		 * Fires after an event is added to a request's timeline.
		 *
		 * @param int    $event_id   Event ID.
		 * @param int    $request_id Request ID.
		 * @param string $actor      merchant, customer or system.
		 * @param string $type       Event type.
		 * @param array  $data       Event data.
		 */
		do_action( 'returnos_event_added', $event_id, (int) $request_id, $actor, $type, $data );

		return $event_id;
	}

	/**
	 * A request's events, oldest first.
	 *
	 * @param int $request_id Request ID.
	 * @return object[] Rows with `data` decoded to an array.
	 */
	public static function for_request( $request_id ) {
		global $wpdb;

		$table = self::table();
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE request_id = %d ORDER BY id ASC', $table, $request_id ) );

		foreach ( (array) $rows as $row ) {
			$data      = json_decode( (string) $row->data, true );
			$row->data = is_array( $data ) ? $data : array();
		}

		return (array) $rows;
	}

	/**
	 * The most recent event of a type on a request, or null.
	 *
	 * @param int    $request_id Request ID.
	 * @param string $type       Event type.
	 * @return object|null
	 */
	public static function last_of_type( $request_id, $type ) {
		$found = null;

		foreach ( self::for_request( $request_id ) as $event ) {
			if ( $event->type === $type ) {
				$found = $event;
			}
		}

		return $found;
	}

	/**
	 * Remove a request's events, when the request itself is deleted.
	 *
	 * @param int $request_id Request ID.
	 */
	public static function delete_for_request( $request_id ) {
		global $wpdb;

		$wpdb->delete( self::table(), array( 'request_id' => (int) $request_id ), array( '%d' ) );
	}

	/**
	 * The order-note text for the event types worth a note on the order.
	 *
	 * Kept short: the timeline holds the detail, the note tells whoever opens the
	 * order in WooCommerce that a return touched it.
	 *
	 * @param string $type Event type.
	 * @param object $request Request row.
	 * @param array  $data Event data.
	 * @param string $currency Order currency, for amounts.
	 * @return string '' for types that get no note.
	 */
	public static function note_text( $type, $request, $data, $currency = '' ) {
		$rma    = $request->rma_code;
		$amount = isset( $data['amount'] ) ? wp_strip_all_tags( wc_price( $data['amount'], $currency ? array( 'currency' => $currency ) : array() ) ) : '';
		$notes  = array(
			'created'               => sprintf(
				/* translators: %s: RMA code */
				__( 'Return %s requested.', 'boxback-returns-for-woocommerce' ),
				$rma
			),
			'withdrawal'            => sprintf(
				/* translators: %s: RMA code */
				__( 'EU withdrawal %s received and approved.', 'boxback-returns-for-woocommerce' ),
				$rma
			),
			'approved'              => sprintf(
				/* translators: %s: RMA code */
				__( 'Return %s approved.', 'boxback-returns-for-woocommerce' ),
				$rma
			),
			'rejected'              => sprintf(
				/* translators: %s: RMA code */
				__( 'Return %s declined.', 'boxback-returns-for-woocommerce' ),
				$rma
			),
			'cancelled'             => sprintf(
				/* translators: %s: RMA code */
				__( 'Return %s cancelled.', 'boxback-returns-for-woocommerce' ),
				$rma
			),
			'refund_issued'         => sprintf(
				/* translators: 1: amount, 2: RMA code */
				__( 'Refund of %1$s for return %2$s issued.', 'boxback-returns-for-woocommerce' ),
				$amount,
				$rma
			),
			'manual_payout_pending' => sprintf(
				/* translators: 1: amount, 2: RMA code */
				__( 'Refund of %1$s for return %2$s recorded. It has to be paid out by hand.', 'boxback-returns-for-woocommerce' ),
				$amount,
				$rma
			),
			'refund_failed'         => sprintf(
				/* translators: %s: RMA code */
				__( 'Refund for return %s failed. Nothing was retried.', 'boxback-returns-for-woocommerce' ),
				$rma
			),
			'paid_by_hand'          => sprintf(
				/* translators: %s: RMA code */
				__( 'Return %s marked as paid out by hand.', 'boxback-returns-for-woocommerce' ),
				$rma
			),
			'needs_review'          => sprintf(
				/* translators: %s: RMA code */
				__( 'The payout for return %s needs checking: it is not known whether it went through.', 'boxback-returns-for-woocommerce' ),
				$rma
			),
		);

		$text = isset( $notes[ $type ] ) ? $notes[ $type ] : '';

		/**
		 * The private order note written for an event. Return '' for none.
		 *
		 * @param string $text    Note text.
		 * @param string $type    Event type.
		 * @param object $request Request row.
		 * @param array  $data    Event data.
		 */
		return (string) apply_filters( 'returnos_event_order_note', $text, $type, $request, $data );
	}

	/**
	 * Write the private order note for a key event.
	 *
	 * @param int    $request_id Request ID.
	 * @param string $actor      Actor.
	 * @param string $type       Event type.
	 * @param array  $data       Event data.
	 */
	private static function order_note( $request_id, $actor, $type, $data ) {
		$request = ReturnOS_Request::get( $request_id );
		$order   = $request ? wc_get_order( $request->order_id ) : null;

		if ( ! $order ) {
			return;
		}

		$text = self::note_text( $type, $request, $data, $order->get_currency() );

		if ( '' !== $text ) {
			// Not added by a user: the merchant's name on a note the customer
			// triggered would mislead.
			$order->add_order_note( $text, 0, 'merchant' === $actor );
		}
	}
}
