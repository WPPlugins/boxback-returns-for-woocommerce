<?php
/**
 * Return request storage.
 *
 * The only file in the plugin that touches $wpdb — keeping the SQL surface in one
 * place is what makes it cheap to audit.
 *
 * @package ReturnOS
 */

defined( 'ABSPATH' ) || exit;

/**
 * CRUD over {$wpdb->prefix}returnos_requests.
 */
class ReturnOS_Request {

	/**
	 * Every status a request can hold. See TRANSITIONS for the permitted moves.
	 *
	 * - paying: claimed for a payout, before any money moves. A crash leaves the
	 *   row here, and the sweep reconciles it (ReturnOS_Payout::sweep()).
	 * - awaiting_payout: a refund recorded on the order that the merchant still
	 *   has to transfer by hand (the gateway cannot refund through its API).
	 * - awaiting_payment: an exchange whose replacement costs more, waiting for
	 *   the shopper to pay the difference.
	 * - needs_review: a payout whose outcome is unknown. Never retried by itself.
	 *
	 * @var string[]
	 */
	const STATUSES = array( 'pending', 'approved', 'received', 'paying', 'awaiting_payout', 'awaiting_payment', 'needs_review', 'completed', 'rejected', 'cancelled' );

	/**
	 * The permitted moves, from => to[].
	 *
	 * A payout that fails definitely goes back to where it started, which is
	 * received as well as approved; so does one the merchant says never happened.
	 *
	 * @var array<string,string[]>
	 */
	const TRANSITIONS = array(
		'pending'          => array( 'approved', 'rejected', 'cancelled' ),
		'approved'         => array( 'received', 'paying', 'cancelled' ),
		'received'         => array( 'paying' ),
		'paying'           => array( 'completed', 'awaiting_payout', 'awaiting_payment', 'approved', 'received', 'needs_review' ),
		'needs_review'     => array( 'completed', 'awaiting_payout', 'awaiting_payment', 'approved', 'received' ),
		'awaiting_payout'  => array( 'completed' ),
		'awaiting_payment' => array( 'completed', 'approved', 'received' ),
	);

	/**
	 * Statuses that still hold a claim on the ordered quantity: all but the two
	 * that end a request without a payout.
	 *
	 * A rejected or cancelled request frees its items up to be requested again.
	 *
	 * @var string[]
	 */
	const OPEN_STATUSES = array( 'pending', 'approved', 'received', 'paying', 'awaiting_payout', 'awaiting_payment', 'needs_review', 'completed' );

	/**
	 * Statuses whose units a payout quote treats as taken by a sibling request:
	 * accepted, being paid, or paid, whatever the resolution. A pending sibling
	 * is left out, so two pending requests never zero each other's quote.
	 *
	 * @var string[]
	 */
	const CLAIM_STATUSES = array( 'approved', 'received', 'paying', 'awaiting_payout', 'awaiting_payment', 'needs_review', 'completed' );

	/**
	 * Every resolution a request can ask for. Only refund pays out in this
	 * version; the others are handled by ReturnOS_Payout's handler registry.
	 *
	 * @var string[]
	 */
	const RESOLUTIONS = array( 'refund', 'store_credit', 'exchange' );

	/**
	 * Fully-qualified table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;

		return $wpdb->prefix . 'returnos_requests';
	}

	/**
	 * Decode the JSON columns on a raw row.
	 *
	 * @param object|null $row Raw database row.
	 * @return object|null
	 */
	private static function hydrate( $row ) {
		if ( ! $row ) {
			return null;
		}

		$items = json_decode( $row->items, true );
		$meta  = json_decode( $row->meta, true );

		$row->items = is_array( $items ) ? $items : array();
		$row->meta  = is_array( $meta ) ? $meta : array();

		return $row;
	}

	/**
	 * Fetch one request.
	 *
	 * @param int $id Request ID.
	 * @return object|null
	 */
	public static function get( $id ) {
		global $wpdb;

		$table = self::table();
		$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table, $id ) );

		return self::hydrate( $row );
	}

	/**
	 * Fetch one request by its status-page token.
	 *
	 * @param string $token 32 hex characters.
	 * @return object|null
	 */
	public static function get_by_token( $token ) {
		global $wpdb;

		if ( ! is_string( $token ) || ! preg_match( '/^[a-f0-9]{32}$/', $token ) ) {
			return null;
		}

		$table = self::table();
		$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE token = %s', $table, $token ) );

		return self::hydrate( $row );
	}

	/**
	 * A fresh status-page token.
	 *
	 * @return string 32 hex characters.
	 */
	public static function new_token() {
		return bin2hex( random_bytes( 16 ) );
	}

	/**
	 * Give every row without a token one. Run by the DB v3 upgrade.
	 *
	 * @return int Rows updated.
	 */
	public static function backfill_tokens() {
		global $wpdb;

		$table   = self::table();
		$ids     = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE token IS NULL OR token = ''", $table ) );
		$updated = 0;

		foreach ( (array) $ids as $id ) {
			$updated += (int) $wpdb->update(
				$table,
				array( 'token' => self::new_token() ),
				array( 'id' => (int) $id ),
				array( '%s' ),
				array( '%d' )
			);
		}

		return $updated;
	}

	/**
	 * Requests stuck in `paying` for longer than $seconds, oldest first.
	 *
	 * @param int $seconds Age of the last update, in seconds.
	 * @param int $limit   Most rows to return.
	 * @return object[]
	 */
	public static function stale_paying( $seconds, $limit = 50 ) {
		global $wpdb;

		$table  = self::table();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - (int) $seconds );
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE status = 'paying' AND updated_at < %s ORDER BY updated_at ASC LIMIT %d", $table, $cutoff, (int) $limit ) );

		return array_map( array( __CLASS__, 'hydrate' ), (array) $rows );
	}

	/**
	 * Fetch one request by RMA code.
	 *
	 * @param string $rma_code RMA code.
	 * @return object|null
	 */
	public static function get_by_rma( $rma_code ) {
		global $wpdb;

		$table = self::table();
		$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE rma_code = %s', $table, $rma_code ) );

		return self::hydrate( $row );
	}

	/**
	 * All requests against one order, newest first.
	 *
	 * @param int $order_id Order ID.
	 * @return object[]
	 */
	public static function get_by_order( $order_id ) {
		global $wpdb;

		$table = self::table();
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE order_id = %d ORDER BY id DESC', $table, $order_id ) );

		return array_map( array( __CLASS__, 'hydrate' ), (array) $rows );
	}

	/**
	 * Every request on a signed-in customer's own orders, newest first.
	 *
	 * By order ownership, never by email. A request stores the order's billing
	 * email, and an account's login email is a different field: matching the two
	 * hid returns from customers whose addresses differ, and showed an account the
	 * returns of anyone who had typed its address as a billing email. Guest orders
	 * placed before the account existed still count, because WooCommerce links them
	 * to the new customer on registration.
	 *
	 * @param int $user_id Customer (user) ID.
	 * @return object[]
	 */
	public static function get_for_customer( $user_id ) {
		global $wpdb;

		$order_ids = $user_id ? wc_get_orders(
			array(
				'customer_id' => (int) $user_id,
				'limit'       => -1,
				'return'      => 'ids',
			)
		) : array();

		if ( ! $order_ids ) {
			return array();
		}

		$table = self::table();
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE order_id IN (' . implode( ',', array_fill( 0, count( $order_ids ), '%d' ) ) . ') ORDER BY id DESC',
				array_merge( array( $table ), array_map( 'absint', $order_ids ) )
			)
		);

		return array_map( array( __CLASS__, 'hydrate' ), (array) $rows );
	}

	/**
	 * Every request made under one billing email, newest first.
	 *
	 * For the privacy exporter and eraser, which are handed exactly that address.
	 * Not for showing a customer their own returns: see get_for_customer().
	 *
	 * @param string $email Billing email.
	 * @return object[]
	 */
	public static function get_by_email( $email ) {
		global $wpdb;

		$table = self::table();
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE customer_email = %s ORDER BY id DESC', $table, strtolower( $email ) ) );

		return array_map( array( __CLASS__, 'hydrate' ), (array) $rows );
	}

	/**
	 * Query requests for the admin queue.
	 *
	 * Accepts status, search, orderby, order, per_page and page.
	 *
	 * @param array $args Query arguments.
	 * @return object[]
	 */
	public static function query( $args = array() ) {
		global $wpdb;

		$args = wp_parse_args(
			$args,
			array(
				'status'   => '',
				'search'   => '',
				'orderby'  => 'created_at',
				'order'    => 'DESC',
				'per_page' => 20,
				'page'     => 1,
			)
		);

		$table = self::table();

		list( $where, $params ) = self::build_where( $args );

		// Allowlisted, never interpolated from raw input.
		$allowed_orderby = array( 'id', 'order_id', 'status', 'created_at', 'updated_at' );
		$orderby         = in_array( $args['orderby'], $allowed_orderby, true ) ? $args['orderby'] : 'created_at';
		$order           = 'ASC' === strtoupper( $args['order'] ) ? 'ASC' : 'DESC';

		$per_page = max( 1, (int) $args['per_page'] );
		$offset   = max( 0, ( (int) $args['page'] - 1 ) * $per_page );

		$sql    = "SELECT * FROM %i {$where} ORDER BY %i {$order} LIMIT %d OFFSET %d";
		$params = array_merge( array( $table ), $params, array( $orderby, $per_page, $offset ) );

		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared: $where holds only placeholders from build_where(), the table and column go through %i, and $order is ASC or DESC from the line above.

		return array_map( array( __CLASS__, 'hydrate' ), (array) $rows );
	}

	/**
	 * Count rows matching the same filters as query().
	 *
	 * @param array $args See query().
	 * @return int
	 */
	public static function count( $args = array() ) {
		global $wpdb;

		$args  = wp_parse_args(
			$args,
			array(
				'status' => '',
				'search' => '',
			)
		);
		$table = self::table();

		list( $where, $params ) = self::build_where( $args );

		$sql = "SELECT COUNT(*) FROM %i {$where}";

		return (int) $wpdb->get_var( $wpdb->prepare( $sql, array_merge( array( $table ), $params ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared: $where holds only placeholders from build_where() and the table goes through %i.
	}

	/**
	 * Row counts keyed by status, for the queue's status links.
	 *
	 * @return array<string,int>
	 */
	public static function count_by_status() {
		global $wpdb;

		$table  = self::table();
		$counts = array_fill_keys( self::STATUSES, 0 );
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS total FROM %i GROUP BY status', $table ) );

		foreach ( (array) $rows as $row ) {
			$counts[ $row->status ] = (int) $row->total;
		}

		return $counts;
	}

	/**
	 * Build the WHERE clause and its bound parameters.
	 *
	 * @param array $args Query args.
	 * @return array{0:string,1:array}
	 */
	private static function build_where( $args ) {
		$clauses = array();
		$params  = array();

		if ( ! empty( $args['status'] ) && in_array( $args['status'], self::STATUSES, true ) ) {
			$clauses[] = 'status = %s';
			$params[]  = $args['status'];
		}

		if ( ! empty( $args['search'] ) ) {
			global $wpdb;

			$like      = '%' . $wpdb->esc_like( $args['search'] ) . '%';
			$clauses[] = '( rma_code LIKE %s OR customer_email LIKE %s OR order_id = %d )';
			$params[]  = $like;
			$params[]  = $like;
			$params[]  = (int) $args['search'];
		}

		$where = $clauses ? 'WHERE ' . implode( ' AND ', $clauses ) : '';

		return array( $where, $params );
	}

	/**
	 * Insert a request.
	 *
	 * Accepts order_id, customer_email, rma_code, items, reason, note, meta and
	 * resolution (refund by default). Every new row gets a status-page token.
	 *
	 * @param array $data Request fields.
	 * @return int|WP_Error New request ID.
	 */
	public static function create( $data ) {
		global $wpdb;

		$now        = current_time( 'mysql', true );
		$resolution = isset( $data['resolution'] ) && in_array( $data['resolution'], self::RESOLUTIONS, true ) ? $data['resolution'] : 'refund';

		$inserted = $wpdb->insert(
			self::table(),
			array(
				'order_id'       => (int) $data['order_id'],
				'customer_email' => strtolower( $data['customer_email'] ),
				'status'         => 'pending',
				'rma_code'       => $data['rma_code'],
				'items'          => wp_json_encode( $data['items'] ),
				'reason'         => isset( $data['reason'] ) ? $data['reason'] : '',
				'note'           => isset( $data['note'] ) ? $data['note'] : '',
				'meta'           => wp_json_encode( isset( $data['meta'] ) ? $data['meta'] : array() ),
				'resolution'     => $resolution,
				'token'          => self::new_token(),
				'payout_ref'     => '',
				'created_at'     => $now,
				'updated_at'     => $now,
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		if ( ! $inserted ) {
			return new WP_Error( 'returnos_insert_failed', __( 'The return request could not be saved. Please try again.', 'boxback-returns-for-woocommerce' ) );
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Whether the state machine allows a move.
	 *
	 * @param string $from Current status.
	 * @param string $to   New status.
	 * @return bool
	 */
	public static function can_transition( $from, $to ) {
		return isset( self::TRANSITIONS[ $from ] ) && in_array( $to, self::TRANSITIONS[ $from ], true );
	}

	/**
	 * Move a request from one status to another.
	 *
	 * Refuses any move TRANSITIONS does not list. The WHERE clause carries the
	 * expected current status, so two concurrent requests (a double-clicked
	 * Approve button) cannot both succeed — the database is the mutex, not
	 * application code.
	 *
	 * @param int    $id   Request ID.
	 * @param string $from Expected current status.
	 * @param string $to   New status.
	 * @return bool True when this caller performed the transition.
	 */
	public static function transition( $id, $from, $to ) {
		global $wpdb;

		if ( ! self::can_transition( $from, $to ) ) {
			return false;
		}

		$table = self::table();

		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET status = %s, updated_at = %s WHERE id = %d AND status = %s',
				$table,
				$to,
				current_time( 'mysql', true ),
				$id,
				$from
			)
		);

		return (bool) $wpdb->rows_affected;
	}

	/**
	 * Cancel a request before any money moved.
	 *
	 * Only `pending` and `approved` can be cancelled: from `received` on, the
	 * goods are back and the merchant settles it. One compare-and-set per
	 * starting status, so a cancel racing a payout loses cleanly.
	 *
	 * @param int    $id Request ID.
	 * @param string $by Who cancelled: 'customer' or 'merchant'.
	 * @return bool True when this call cancelled the request.
	 */
	public static function cancel( $id, $by ) {
		$by = 'merchant' === $by ? 'merchant' : 'customer';

		foreach ( array( 'pending', 'approved' ) as $from ) {
			if ( self::transition( $id, $from, 'cancelled' ) ) {
				ReturnOS_Events::add( $id, $by, 'cancelled', array( 'from' => $from ) );
				do_action( 'returnos_request_cancelled', (int) $id, array( 'by' => $by ) );
				return true;
			}
		}

		return false;
	}

	/**
	 * Record what a payout produced: refund id, coupon code or replacement order.
	 *
	 * @param int    $id  Request ID.
	 * @param string $ref Reference, at most 64 characters.
	 * @return bool
	 */
	public static function set_payout_ref( $id, $ref ) {
		global $wpdb;

		return false !== $wpdb->update(
			self::table(),
			array(
				'payout_ref' => substr( (string) $ref, 0, 64 ),
				'updated_at' => current_time( 'mysql', true ),
			),
			array( 'id' => (int) $id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Item ID to quantity map from a request row.
	 *
	 * @param object $request Request row.
	 * @return array<int,int>
	 */
	public static function quantities( $request ) {
		$quantities = array();

		foreach ( $request->items as $item ) {
			$quantities[ (int) $item['item_id'] ] = (int) $item['qty'];
		}

		return $quantities;
	}

	/**
	 * Merge values into a request's meta JSON.
	 *
	 * A compare-and-set on the meta it read: the write only lands if the column
	 * still holds exactly that, so a second writer between the read and the
	 * write (the sweep, a webhook, another tab) is merged with, not overwritten.
	 * A lost race reads again and retries; plain SQL, so no JSON functions are
	 * needed from the database.
	 *
	 * @param int   $id    Request ID.
	 * @param array $patch Values to merge.
	 * @return bool Whether the row now holds the merged values.
	 */
	public static function update_meta( $id, $patch ) {
		global $wpdb;

		$table = self::table();

		for ( $attempt = 0; $attempt < 5; $attempt++ ) {
			$raw = $wpdb->get_var( $wpdb->prepare( 'SELECT meta FROM %i WHERE id = %d', $table, $id ) );

			if ( null === $raw ) {
				return false;
			}

			$meta = json_decode( (string) $raw, true );
			$json = wp_json_encode( array_merge( is_array( $meta ) ? $meta : array(), (array) $patch ) );

			$wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET meta = %s, updated_at = %s WHERE id = %d AND BINARY meta = %s',
					$table,
					$json,
					current_time( 'mysql', true ),
					$id,
					$raw
				)
			);

			if ( $wpdb->rows_affected ) {
				return true;
			}

			// Nothing changed: the row already held these values, or another
			// writer got in first and this attempt reads it again.
			if ( $json === $wpdb->get_var( $wpdb->prepare( 'SELECT meta FROM %i WHERE id = %d', $table, $id ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Overwrite the identifying columns with placeholders, keeping the row for
	 * financial history. Used by the GDPR eraser.
	 *
	 * @param int $id Request ID.
	 * @return bool
	 */
	public static function anonymize( $id ) {
		global $wpdb;

		$request = self::get( $id );

		if ( ! $request ) {
			return false;
		}

		$meta = $request->meta;
		unset( $meta['photo'], $meta['label'] );

		// A withdrawal statement names the person who made it.
		if ( isset( $meta['withdrawal'] ) && is_array( $meta['withdrawal'] ) ) {
			unset( $meta['withdrawal']['name'], $meta['withdrawal']['email'] );
		}

		return (bool) $wpdb->update(
			self::table(),
			array(
				'customer_email' => '',
				'note'           => '',
				'meta'           => wp_json_encode( $meta ),
				'updated_at'     => current_time( 'mysql', true ),
			),
			array( 'id' => (int) $id ),
			array( '%s', '%s', '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Delete a request row.
	 *
	 * @param int $id Request ID.
	 * @return bool
	 */
	public static function delete( $id ) {
		global $wpdb;

		if ( class_exists( 'ReturnOS_Events' ) ) {
			ReturnOS_Events::delete_for_request( $id );
		}

		return (bool) $wpdb->delete( self::table(), array( 'id' => (int) $id ), array( '%d' ) );
	}

	/**
	 * Quantities already spoken for by open requests on an order.
	 *
	 * Requests only. What can still be claimed also depends on refunds made in
	 * WooCommerce: see ReturnOS_Refund::claimed().
	 *
	 * @param int $order_id Order ID.
	 * @return array<int,int> item_id => quantity.
	 */
	public static function requested_quantities( $order_id ) {
		$totals = array();

		foreach ( self::get_by_order( $order_id ) as $request ) {
			if ( ! in_array( $request->status, self::OPEN_STATUSES, true ) ) {
				continue;
			}

			foreach ( $request->items as $item ) {
				$item_id = (int) $item['item_id'];

				$totals[ $item_id ] = isset( $totals[ $item_id ] ) ? $totals[ $item_id ] + (int) $item['qty'] : (int) $item['qty'];
			}
		}

		return $totals;
	}

	/**
	 * The name of an order's MySQL lock: one per order, per site.
	 *
	 * @param int $order_id Order ID.
	 * @return string At most 64 characters, as MySQL requires.
	 */
	public static function lock_name( $order_id ) {
		global $wpdb;

		return substr( 'returnos_order_' . (int) $order_id . '_' . $wpdb->prefix, 0, 64 );
	}

	/**
	 * Whether the database has GET_LOCK, once known in this request.
	 *
	 * @var bool|null
	 */
	private static $locks_supported = null;

	/**
	 * Take an order's lock, so two submissions for it file one after the other:
	 * the second then sees the first one's claim. Waits up to $timeout seconds.
	 *
	 * A timeout (GET_LOCK answering 0) refuses. So does an error (GET_LOCK
	 * answering NULL: a lost connection, a KILL, a deadlock) on a database that
	 * has GET_LOCK. Only a database that has no GET_LOCK at all (the SQLite
	 * integration; locks_supported()) goes ahead unlocked: returns still have
	 * to be possible there.
	 *
	 * @param int $order_id Order ID.
	 * @param int $timeout  Seconds to wait.
	 * @return bool False when the lock was not taken.
	 */
	public static function lock_order( $order_id, $timeout = 10 ) {
		global $wpdb;

		$suppress = $wpdb->suppress_errors( true );
		$got      = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::lock_name( $order_id ), max( 0, (int) $timeout ) ) );
		$wpdb->suppress_errors( $suppress );

		if ( '1' === (string) $got || '0' === (string) $got ) {
			return '1' === (string) $got;
		}

		return ! self::locks_supported();
	}

	/**
	 * Whether the database has GET_LOCK. Decided from the database driver, never
	 * from a query's answer: a NULL from a dropped connection looks just like a
	 * database without the function. MySQL and MariaDB always have it. Only a
	 * driver that is positively not MySQL (the SQLite Database Integration:
	 * DB_ENGINE "sqlite", or a $wpdb class named for SQLite) goes without.
	 * Kept for this request only.
	 *
	 * @return bool
	 */
	public static function locks_supported() {
		global $wpdb;

		if ( null !== self::$locks_supported ) {
			return self::$locks_supported;
		}

		$sqlite = ( defined( 'DB_ENGINE' ) && 'sqlite' === strtolower( (string) DB_ENGINE ) )
			|| ( is_object( $wpdb ) && false !== stripos( get_class( $wpdb ), 'sqlite' ) );

		/**
		 * Whether the database has GET_LOCK. Boxback assumes it does unless
		 * the SQLite Database Integration runs the site. A drop-in for another
		 * database without GET_LOCK can say so here; returns are then filed and
		 * paid without order locks.
		 *
		 * @param bool $supported Whether the database has GET_LOCK.
		 */
		self::$locks_supported = (bool) apply_filters( 'returnos_database_has_get_lock', ! $sqlite );

		return self::$locks_supported;
	}

	/**
	 * Forget whether the database has GET_LOCK, so the next lock decides again.
	 */
	public static function forget_locks() {
		self::$locks_supported = null;
	}

	/**
	 * Whether this connection holds an order's lock. MySQL before 5.7 and
	 * MariaDB before 10.0.2 hold one lock per connection: taking a second one
	 * silently lets the first go. True on a database without GET_LOCK, where
	 * nothing is locked anyway.
	 *
	 * @param int $order_id Order ID.
	 * @return bool
	 */
	public static function holds_lock( $order_id ) {
		global $wpdb;

		if ( ! self::locks_supported() ) {
			return true;
		}

		$suppress = $wpdb->suppress_errors( true );
		$held     = $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s) = CONNECTION_ID()', self::lock_name( $order_id ) ) );
		$wpdb->suppress_errors( $suppress );

		return '1' === (string) $held;
	}

	/**
	 * Release an order's lock.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function unlock_order( $order_id ) {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name( $order_id ) ) );
	}

	/**
	 * Next RMA code for an order, in the form RMA-{order}-{seq}.
	 *
	 * The unique index on rma_code is the real collision guard; this just picks the
	 * next free sequence number.
	 *
	 * @param int $order_id Order ID.
	 * @return string
	 */
	public static function next_rma_code( $order_id ) {
		global $wpdb;

		$table = self::table();
		$taken = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE order_id = %d', $table, $order_id ) );

		do {
			++$taken;
			$code   = sprintf( 'RMA-%d-%d', $order_id, $taken );
			$exists = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE rma_code = %s', $table, $code ) );
		} while ( $exists && $taken < 1000 );

		return $code;
	}
}
