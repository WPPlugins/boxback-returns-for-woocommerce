<?php
/**
 * The returns queue list table.
 *
 * Loaded only on the queue screen — WP_List_Table lives in wp-admin.
 *
 * @package ReturnOS
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Lists return requests with status filters and search.
 */
class ReturnOS_List_Table extends WP_List_Table {

	/**
	 * Rows per page.
	 */
	const PER_PAGE = 20;

	/**
	 * Set up the table.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'return',
				'plural'   => 'returns',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Orders already loaded for this page, by ID.
	 *
	 * @var array<int,WC_Order|false>
	 */
	private $orders = array();

	/**
	 * Columns.
	 *
	 * @return array
	 */
	public function get_columns() {
		return array(
			'rma_code'       => __( 'RMA', 'boxback-returns-for-woocommerce' ),
			'customer_email' => __( 'Customer', 'boxback-returns-for-woocommerce' ),
			'items'          => __( 'Items', 'boxback-returns-for-woocommerce' ),
			'resolution'     => __( 'Wants', 'boxback-returns-for-woocommerce' ),
			'reason'         => __( 'Reason', 'boxback-returns-for-woocommerce' ),
			'status'         => __( 'Status', 'boxback-returns-for-woocommerce' ),
			'amount'         => __( 'Amount', 'boxback-returns-for-woocommerce' ),
		);
	}

	/**
	 * Sortable columns. The RMA column sorts by date: codes are handed out in
	 * the order requests arrive.
	 *
	 * @return array
	 */
	public function get_sortable_columns() {
		return array(
			'rma_code' => array( 'created_at', true ),
			'status'   => array( 'status', false ),
		);
	}

	/**
	 * Status filter links: every status, so a filter that is empty today is
	 * still where the merchant expects it.
	 *
	 * @return array
	 */
	public function get_views() {
		$counts  = ReturnOS_Request::count_by_status();
		$total   = array_sum( $counts );
		$current = $this->current_status();
		$views   = array();

		$views['all'] = $this->view_link( ReturnOS_Admin::tab_url(), __( 'All', 'boxback-returns-for-woocommerce' ), (int) $total, '' === $current );

		foreach ( ReturnOS_Request::STATUSES as $status ) {
			$views[ $status ] = $this->view_link(
				add_query_arg( 'status', $status, ReturnOS_Admin::tab_url() ),
				returnos_status_label( $status ),
				isset( $counts[ $status ] ) ? (int) $counts[ $status ] : 0,
				$current === $status
			);
		}

		return $views;
	}

	/**
	 * One status filter chip.
	 *
	 * @param string $url     Filter URL.
	 * @param string $label   Status label.
	 * @param int    $count   Requests in that status.
	 * @param bool   $current Whether it is the active filter.
	 * @return string
	 */
	private function view_link( $url, $label, $count, $current ) {
		$classes = array();

		if ( $current ) {
			$classes[] = 'current';
		}

		if ( ! $count ) {
			$classes[] = 'returnos-view--empty';
		}

		return sprintf(
			'<a href="%s" class="%s"%s>%s <span class="count">%s</span></a>',
			esc_url( $url ),
			esc_attr( implode( ' ', $classes ) ),
			$current ? ' aria-current="page"' : '',
			esc_html( $label ),
			esc_html( number_format_i18n( $count ) )
		);
	}

	/**
	 * The filter chips, without the pipes wp-admin puts between them.
	 */
	public function views() {
		$views = $this->get_views();

		/** This filter is documented in wp-admin/includes/class-wp-list-table.php */
		$views = apply_filters( "views_{$this->screen->id}", $views ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- wp-admin's own filter, kept for parity.

		if ( empty( $views ) ) {
			return;
		}

		$this->screen->render_screen_reader_content( 'heading_views' );

		echo '<ul class="subsubsub returnos-views">';

		foreach ( $views as $class => $view ) {
			echo '<li class="' . esc_attr( $class ) . '">' . wp_kses_post( $view ) . '</li>';
		}

		echo '</ul>';
	}

	/**
	 * Status currently being filtered on.
	 *
	 * @return string
	 */
	private function current_status() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter.
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';

		return in_array( $status, ReturnOS_Request::STATUSES, true ) ? $status : '';
	}

	/**
	 * Load the rows.
	 */
	public function prepare_items() {
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns() );

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only list controls.
		$args = array(
			'status'   => $this->current_status(),
			'search'   => isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : '',
			'orderby'  => isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'created_at',
			'order'    => isset( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : 'desc',
			'per_page' => self::PER_PAGE,
			'page'     => $this->get_pagenum(),
		);
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$this->items = ReturnOS_Request::query( $args );

		$this->set_pagination_args(
			array(
				'total_items' => ReturnOS_Request::count( $args ),
				'per_page'    => self::PER_PAGE,
			)
		);
	}

	/**
	 * Message shown when there is nothing to list.
	 */
	public function no_items() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only search.
		$searching = '' !== $this->current_status() || ! empty( $_REQUEST['s'] );

		echo '<div class="returnos-empty">';

		if ( $searching ) {
			echo '<p class="returnos-empty__title">' . esc_html__( 'No returns match this view.', 'boxback-returns-for-woocommerce' ) . '</p>';
		} else {
			echo '<p class="returnos-empty__title">' . esc_html__( 'No return requests yet.', 'boxback-returns-for-woocommerce' ) . '</p>';
			echo '<p class="returnos-empty__text">' . esc_html__( 'When a customer asks to return something, it shows up here.', 'boxback-returns-for-woocommerce' ) . '</p>';
		}

		echo '</div>';
	}

	/**
	 * One row, which opens the request when clicked anywhere (admin.js).
	 *
	 * @param object $item Request row.
	 */
	public function single_row( $item ) {
		printf( '<tr class="returnos-row" data-href="%s">', esc_url( ReturnOS_Admin::request_url( $item->id ) ) );
		$this->single_row_columns( $item );
		echo '</tr>';
	}

	/**
	 * The order behind a request, loaded once per page.
	 *
	 * @param object $item Request row.
	 * @return WC_Order|false
	 */
	private function order( $item ) {
		$id = (int) $item->order_id;

		if ( ! array_key_exists( $id, $this->orders ) ) {
			$order               = wc_get_order( $id );
			$this->orders[ $id ] = $order instanceof WC_Order ? $order : false;
		}

		return $this->orders[ $id ];
	}

	/**
	 * The RMA column, which doubles as the link into the request.
	 *
	 * @param object $item Request row.
	 * @return string
	 */
	public function column_rma_code( $item ) {
		return sprintf(
			'<a class="returnos-rma" href="%s"><bdi>%s</bdi></a>',
			esc_url( ReturnOS_Admin::request_url( $item->id ) ),
			esc_html( $item->rma_code )
		);
	}

	/**
	 * Who asked, with the order and the request's age underneath.
	 *
	 * @param object $item Request row.
	 * @return string
	 */
	public function column_customer_email( $item ) {
		$order = $this->order( $item );
		$name  = $order ? trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ) : '';
		$age   = sprintf(
			/* translators: %s: human-readable time difference, e.g. "2 days" */
			__( '%s ago', 'boxback-returns-for-woocommerce' ),
			human_time_diff( strtotime( $item->created_at . ' UTC' ), time() )
		);

		$order_link = $order
			? sprintf( '<a href="%s"><bdi>#%s</bdi></a>', esc_url( $order->get_edit_order_url() ), esc_html( $order->get_order_number() ) )
			: esc_html__( 'Deleted', 'boxback-returns-for-woocommerce' );

		return sprintf(
			'<span class="returnos-cell__main" title="%s"><bdi>%s</bdi></span><span class="returnos-cell__sub">%s <span aria-hidden="true">&middot;</span> <time datetime="%s" title="%s">%s</time></span>',
			esc_attr( $item->customer_email ),
			esc_html( '' !== $name ? $name : $item->customer_email ),
			$order_link,
			esc_attr( gmdate( 'c', strtotime( $item->created_at . ' UTC' ) ) ),
			esc_attr( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $item->created_at . ' UTC' ) ) ),
			esc_html( $age )
		);
	}

	/**
	 * Item names and quantities.
	 *
	 * @param object $item Request row.
	 * @return string
	 */
	public function column_items( $item ) {
		$lines = array();

		foreach ( $item->items as $line ) {
			$lines[] = '<span class="returnos-cell__line">' . esc_html( $line['name'] . ' × ' . (int) $line['qty'] ) . '</span>';
		}

		return implode( '', $lines );
	}

	/**
	 * What the customer asked for.
	 *
	 * @param object $item Request row.
	 * @return string
	 */
	public function column_resolution( $item ) {
		$labels = array(
			'refund'       => __( 'Refund', 'boxback-returns-for-woocommerce' ),
			'store_credit' => __( 'Store credit', 'boxback-returns-for-woocommerce' ),
			'exchange'     => __( 'Exchange', 'boxback-returns-for-woocommerce' ),
		);

		return '<span class="returnos-cell__muted">' . esc_html( isset( $labels[ $item->resolution ] ) ? $labels[ $item->resolution ] : $item->resolution ) . '</span>';
	}

	/**
	 * The customer's reason, quietly.
	 *
	 * @param object $item Request row.
	 * @return string
	 */
	public function column_reason( $item ) {
		return '<span class="returnos-cell__muted">' . esc_html( (string) $item->reason ) . '</span>';
	}

	/**
	 * Status badge, with the payout flag where it matters.
	 *
	 * @param object $item Request row.
	 * @return string
	 */
	public function column_status( $item ) {
		$badge = sprintf(
			'<span class="returnos-badge returnos-badge--%s">%s</span>',
			esc_attr( $item->status ),
			esc_html( returnos_status_label( $item->status ) )
		);

		if ( ! empty( $item->meta['refund_error'] ) ) {
			$badge .= ' <span class="returnos-badge returnos-badge--error">' . esc_html__( 'Payout failed', 'boxback-returns-for-woocommerce' ) . '</span>';
		}

		return '<span class="returnos-cell__badges">' . $badge . '</span>';
	}

	/**
	 * The money: what was paid once it was, before that the returned items'
	 * value on the order, shown quieter.
	 *
	 * @param object $item Request row.
	 * @return string
	 */
	public function column_amount( $item ) {
		$order    = $this->order( $item );
		$currency = $order ? array( 'currency' => $order->get_currency() ) : array();
		$paid     = ReturnOS_Figures::amount( $item );

		if ( '' !== $paid ) {
			return '<span class="returnos-cell__money">' . wp_kses_post( wc_price( $paid, $currency ) ) . '</span>';
		}

		if ( ! $order ) {
			return '<span class="returnos-cell__muted">&mdash;</span>';
		}

		$value = 0.0;

		foreach ( (array) $item->items as $line ) {
			$order_item = isset( $line['item_id'] ) ? $order->get_item( (int) $line['item_id'] ) : false;

			if ( ! $order_item instanceof WC_Order_Item_Product || ! $order_item->get_quantity() ) {
				continue;
			}

			$value += ( (float) $order_item->get_total() + (float) $order_item->get_total_tax() ) / $order_item->get_quantity() * (int) $line['qty'];
		}

		return '<span class="returnos-cell__money returnos-cell__muted" title="' . esc_attr__( 'Value of the returned items', 'boxback-returns-for-woocommerce' ) . '">' . wp_kses_post( wc_price( $value, $currency ) ) . '</span>';
	}

	/**
	 * Anything without its own method.
	 *
	 * @param object $item        Request row.
	 * @param string $column_name Column key.
	 * @return string
	 */
	public function column_default( $item, $column_name ) {
		return isset( $item->$column_name ) ? esc_html( $item->$column_name ) : '';
	}
}
