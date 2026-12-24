<?php
/**
 * The customer's side: the Returns endpoint on My Account.
 *
 * @package ReturnOS
 */

defined( 'ABSPATH' ) || exit;

/**
 * My Account endpoint, eligibility rules and request submission.
 */
class ReturnOS_Account {

	/**
	 * Endpoint slug. Also the rewrite endpoint name.
	 */
	const ENDPOINT = 'returns';

	/**
	 * Largest accepted photo upload.
	 */
	const MAX_PHOTO_BYTES = 5242880;

	/**
	 * What the request form posted on this page load, once its nonce checked
	 * out, so the form can show it again after "Check price" or a refusal.
	 *
	 * @var array|null
	 */
	private static $posted = null;

	/**
	 * The request form's last post on this page load: `order_id`, `qty`
	 * (item_id => units), `reason`, `note` and `resolution`, cleaned. Empty
	 * when the form was not posted, or once a request was filed from it.
	 *
	 * @return array
	 */
	public static function posted() {
		return self::$posted ? self::$posted : array();
	}

	/**
	 * Forget the last post. For tests, and for a page that renders twice.
	 */
	public static function reset_posted() {
		self::$posted = null;
	}

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'add_endpoint' ) );
		add_filter( 'woocommerce_get_query_vars', array( __CLASS__, 'query_vars' ) );
		add_filter( 'woocommerce_account_menu_items', array( __CLASS__, 'menu_item' ) );
		add_action( 'woocommerce_account_' . self::ENDPOINT . '_endpoint', array( __CLASS__, 'endpoint_content' ) );
		add_filter( 'woocommerce_endpoint_' . self::ENDPOINT . '_title', array( __CLASS__, 'endpoint_title' ) );

		add_filter( 'woocommerce_my_account_my_orders_actions', array( __CLASS__, 'order_action' ), 10, 2 );
		add_action( 'woocommerce_order_details_after_order_table', array( __CLASS__, 'order_details_button' ) );

		add_action( 'template_redirect', array( __CLASS__, 'handle_submission' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * Register the rewrite endpoint.
	 */
	public static function add_endpoint() {
		add_rewrite_endpoint( self::ENDPOINT, ReturnOS_Install::endpoint_mask() );
	}

	/**
	 * Teach WooCommerce about the query var.
	 *
	 * @param array $vars Query vars.
	 * @return array
	 */
	public static function query_vars( $vars ) {
		$vars[ self::ENDPOINT ] = self::ENDPOINT;

		return $vars;
	}

	/**
	 * Add "Returns" to the My Account navigation, just before Logout.
	 *
	 * @param array $items Menu items.
	 * @return array
	 */
	public static function menu_item( $items ) {
		$logout = isset( $items['customer-logout'] ) ? $items['customer-logout'] : null;

		if ( $logout ) {
			unset( $items['customer-logout'] );
		}

		$items[ self::ENDPOINT ] = esc_html__( 'Returns', 'boxback-returns-for-woocommerce' );

		if ( $logout ) {
			$items['customer-logout'] = $logout;
		}

		return $items;
	}

	/**
	 * Page title for the endpoint.
	 *
	 * @return string
	 */
	public static function endpoint_title() {
		return esc_html__( 'Returns', 'boxback-returns-for-woocommerce' );
	}

	/**
	 * Front-end styles and script, loaded only on My Account's Returns page.
	 */
	public static function enqueue() {
		if ( ! function_exists( 'is_account_page' ) || ! is_account_page() || ! is_wc_endpoint_url( self::ENDPOINT ) ) {
			return;
		}

		self::enqueue_assets();
	}

	/**
	 * The shopper side's assets: the shared tokens, front.css and front.js.
	 *
	 * Public so the "Start a return" page loads the same set. Safe to call more
	 * than once.
	 */
	public static function enqueue_assets() {
		wp_enqueue_style( 'returnos-tokens', RETURNOS_URL . 'assets/tokens.css', array(), RETURNOS_VERSION );
		wp_enqueue_style( 'returnos', RETURNOS_URL . 'assets/front.css', array( 'returnos-tokens' ), RETURNOS_VERSION );
		wp_enqueue_script(
			'returnos',
			RETURNOS_URL . 'assets/front.js',
			array(),
			RETURNOS_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/**
	 * A translated sentence as HTML, with each value set apart in <bdi>.
	 *
	 * Codes, order numbers, dates and amounts keep their own direction inside a
	 * sentence in the other one: "#1042" stays "#1042" in a Hebrew line. A "#"
	 * right before a placeholder goes inside with it, so it stays on the
	 * number's side. Everything is escaped here.
	 *
	 * @param string $format Translated sprintf() format, with %s or %1$s placeholders.
	 * @param mixed  ...$args Values, unescaped.
	 * @return string HTML.
	 */
	public static function bidi( $format, ...$args ) {
		$html = (string) preg_replace( '/(?<!%)#?%(?:\d+\$)?s/', '<bdi>$0</bdi>', esc_html( $format ) );

		return vsprintf( $html, array_map( 'esc_html', array_map( 'strval', $args ) ) );
	}

	/**
	 * A small inline icon for a resolution option card, or '' for one we do not
	 * know (a filter can add resolutions).
	 *
	 * @param string $resolution refund, store_credit or exchange.
	 * @return string SVG markup, fixed and safe to print.
	 */
	public static function resolution_icon( $resolution ) {
		$paths = array(
			// A banknote.
			'refund'       => '<rect x="2.5" y="6" width="19" height="12" rx="2"/><circle cx="12" cy="12" r="2.5"/><path d="M6 9.5v5M18 9.5v5"/>',
			// A price tag.
			'store_credit' => '<path d="M3.5 12.6V4.5a1 1 0 0 1 1-1h8.1a1 1 0 0 1 .7.3l7.4 7.4a1 1 0 0 1 0 1.4l-8.1 8.1a1 1 0 0 1-1.4 0l-7.4-7.4a1 1 0 0 1-.3-.7z"/><circle cx="8.5" cy="8.5" r="1.5"/>',
			// Two arrows, one each way.
			'exchange'     => '<path d="M4 8h14M14.5 4.5 18 8l-3.5 3.5M20 16H6M9.5 12.5 6 16l3.5 3.5"/>',
		);

		if ( ! isset( $paths[ $resolution ] ) ) {
			return '';
		}

		return '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $paths[ $resolution ] . '</svg>';
	}

	/**
	 * Render the endpoint: either the request form for one order, or the list.
	 *
	 * @param string $value Trailing path segment, treated as an order ID.
	 */
	public static function endpoint_content( $value = '' ) {
		$order_id = absint( $value );

		if ( $order_id ) {
			self::render_form( $order_id );
			return;
		}

		self::render_list();
	}

	/**
	 * List the customer's requests plus the orders they can still return.
	 */
	private static function render_list() {
		$returnable = array();

		$orders = wc_get_orders(
			array(
				'customer_id' => get_current_user_id(),
				'limit'       => 20,
				'orderby'     => 'date',
				'order'       => 'DESC',
			)
		);

		foreach ( $orders as $order ) {
			if ( self::is_order_eligible( $order ) ) {
				$returnable[] = $order;
			}
		}

		$requests = ReturnOS_Request::get_for_customer( get_current_user_id() );

		returnos_get_template(
			'myaccount/returns.php',
			array(
				'requests'   => $requests,
				'returnable' => $returnable,
			)
		);
	}

	/**
	 * Render the "request a return" form for one order.
	 *
	 * @param int $order_id Order ID.
	 */
	private static function render_form( $order_id ) {
		$order = self::get_customer_order( $order_id );

		if ( ! $order ) {
			wc_print_notice( __( 'That order could not be found.', 'boxback-returns-for-woocommerce' ), 'error' );
			return;
		}

		if ( ! self::is_order_eligible( $order ) ) {
			wc_print_notice( self::ineligible_reason( $order ), 'notice' );
			return;
		}

		returnos_get_template(
			'myaccount/form-request-return.php',
			array(
				'order'   => $order,
				'items'   => self::eligible_items( $order ),
				'reasons' => (array) returnos_setting( 'reasons' ),
			)
		);
	}

	/**
	 * Fetch an order, but only if it belongs to the logged-in customer.
	 *
	 * The endpoint is behind My Account, so ownership is a single comparison — guest
	 * shoppers are served by the public returns page instead (ReturnOS_Guest).
	 *
	 * @param int $order_id Order ID.
	 * @return WC_Order|null
	 */
	public static function get_customer_order( $order_id ) {
		$user_id = get_current_user_id();

		if ( ! $user_id ) {
			return null;
		}

		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order ) {
			return null;
		}

		if ( (int) $order->get_customer_id() !== (int) $user_id ) {
			return null;
		}

		return $order;
	}

	/**
	 * Whether a return can still be started against an order.
	 *
	 * @param WC_Order|mixed $order Order.
	 * @return bool
	 */
	public static function is_order_eligible( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return false;
		}

		if ( ! self::has_eligible_status( $order ) ) {
			return false;
		}

		if ( self::days_left( $order ) < 0 ) {
			return false;
		}

		return (bool) self::eligible_items( $order );
	}

	/**
	 * Whether the order's status is one this store accepts returns in.
	 *
	 * Public because the guest and withdrawal flows read it too.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function has_eligible_status( WC_Order $order ) {
		$statuses = (array) apply_filters( 'returnos_eligible_statuses', (array) returnos_setting( 'eligible_statuses' ) );

		return in_array( $order->get_status(), $statuses, true );
	}

	/**
	 * Days remaining in the return window, or PHP_INT_MAX when there is no window.
	 *
	 * Counted from the completion date in the store's own timezone, because that is
	 * what decides day-30-versus-day-31 arguments.
	 *
	 * @param WC_Order $order Order.
	 * @return int Negative when the window has closed.
	 */
	public static function days_left( WC_Order $order ) {
		return self::days_left_in( $order, self::window_days( $order ) );
	}

	/**
	 * The order's return window in days, 0 for none.
	 *
	 * @param WC_Order $order Order.
	 * @return int
	 */
	public static function window_days( WC_Order $order ) {
		/**
		 * The return window for an order, in days. 0 means no limit.
		 *
		 * @param int      $days  The store's window setting.
		 * @param WC_Order $order Order.
		 */
		return max( 0, (int) apply_filters( 'returnos_window_days', (int) returnos_setting( 'window_days' ), $order ) );
	}

	/**
	 * One line's return window in days, 0 for none.
	 *
	 * @param WC_Order_Item_Product $item  Line item.
	 * @param WC_Order              $order Order.
	 * @return int
	 */
	public static function item_window_days( WC_Order_Item_Product $item, WC_Order $order ) {
		/**
		 * The return window for one line, in days. 0 means no limit.
		 *
		 * @param int                   $days  The store's window setting.
		 * @param WC_Order_Item_Product $item  Line item.
		 * @param WC_Order              $order Order.
		 */
		return max( 0, (int) apply_filters( 'returnos_item_window_days', (int) returnos_setting( 'window_days' ), $item, $order ) );
	}

	/**
	 * Days remaining in a window of $days on this order.
	 *
	 * @param WC_Order $order Order.
	 * @param int      $days  Window in days; below 1 is no window.
	 * @return int Negative when closed; PHP_INT_MAX with no window.
	 */
	private static function days_left_in( WC_Order $order, $days ) {
		$days = (int) $days;

		if ( $days < 1 ) {
			return PHP_INT_MAX;
		}

		$date = $order->get_date_completed();

		if ( ! $date ) {
			$date = $order->get_date_created();
		}

		if ( ! $date ) {
			return -1;
		}

		$deadline = $date->getTimestamp() + ( $days * DAY_IN_SECONDS );

		return (int) floor( ( $deadline - time() ) / DAY_IN_SECONDS );
	}

	/**
	 * Explain why an order cannot be returned.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function ineligible_reason( WC_Order $order ) {
		if ( self::days_left( $order ) < 0 ) {
			return sprintf(
				/* translators: %d: length of the return window in days */
				__( 'The %d-day return window for this order has closed.', 'boxback-returns-for-woocommerce' ),
				self::window_days( $order )
			);
		}

		if ( ! self::eligible_items( $order ) ) {
			return __( 'Every item on this order has already been requested for return.', 'boxback-returns-for-woocommerce' );
		}

		return __( 'This order is not eligible for a return.', 'boxback-returns-for-woocommerce' );
	}

	/**
	 * Line items that can still be returned, with the quantity left on each.
	 *
	 * Less every unit already used: on an open request of any resolution, or
	 * refunded on the order by anyone (ReturnOS_Refund::claimed()).
	 *
	 * @param WC_Order $order Order.
	 * @return array<int,array{item:WC_Order_Item_Product,remaining:int}>
	 */
	public static function eligible_items( WC_Order $order ) {
		$requested = ReturnOS_Refund::claimed( $order );
		$eligible  = array();

		foreach ( $order->get_items() as $item_id => $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}

			if ( self::is_final_sale( $item ) ) {
				continue;
			}

			// Every line closes on its own window. The order's window (the
			// longest of them, with an add-on) only says whether anything is
			// still open; it never stretches a line's own.
			if ( self::days_left_in( $order, self::item_window_days( $item, $order ) ) < 0 ) {
				continue;
			}

			$already   = isset( $requested[ $item_id ] ) ? (int) $requested[ $item_id ] : 0;
			$remaining = (int) $item->get_quantity() - $already;

			if ( $remaining < 1 ) {
				continue;
			}

			$eligible[ $item_id ] = array(
				'item'      => $item,
				'remaining' => $remaining,
			);
		}

		return $eligible;
	}

	/**
	 * Whether a line item is final sale: its product sits in an excluded category.
	 *
	 * Public so other flows can hold these lines back as well.
	 *
	 * @param WC_Order_Item_Product $item Line item.
	 * @return bool
	 */
	public static function is_final_sale( WC_Order_Item_Product $item ) {
		/**
		 * Whether a line is final sale, after the excluded categories.
		 *
		 * @param bool                  $final Final sale by category.
		 * @param WC_Order_Item_Product $item  Line item.
		 */
		return (bool) apply_filters( 'returnos_is_final_sale', self::in_excluded_category( $item ), $item );
	}

	/**
	 * Whether a line's product sits in one of the store's excluded categories.
	 *
	 * @param WC_Order_Item_Product $item Line item.
	 * @return bool
	 */
	private static function in_excluded_category( WC_Order_Item_Product $item ) {
		$excluded = array_map( 'absint', (array) returnos_setting( 'excluded_categories' ) );

		if ( ! $excluded ) {
			return false;
		}

		$product = $item->get_product();

		if ( ! $product ) {
			return false;
		}

		// Variations carry no categories of their own; the parent holds them.
		if ( $product->is_type( 'variation' ) ) {
			$product = wc_get_product( $product->get_parent_id() );
		}

		if ( ! $product ) {
			return false;
		}

		return (bool) array_intersect( $excluded, $product->get_category_ids() );
	}

	/**
	 * Add a "Request return" action to the My Account orders list.
	 *
	 * @param array    $actions Existing actions.
	 * @param WC_Order $order   Order.
	 * @return array
	 */
	public static function order_action( $actions, $order ) {
		if ( ! self::is_order_eligible( $order ) ) {
			return $actions;
		}

		$actions['returnos'] = array(
			'url'  => self::request_url( $order->get_id() ),
			'name' => esc_html__( 'Request return', 'boxback-returns-for-woocommerce' ),
		);

		return $actions;
	}

	/**
	 * Add the same button below the order table on the view-order page.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function order_details_button( $order ) {
		if ( ! is_account_page() || ! self::is_order_eligible( $order ) ) {
			return;
		}

		printf(
			'<p class="returnos-start"><a class="button wp-element-button" href="%s">%s</a></p>',
			esc_url( self::request_url( $order->get_id() ) ),
			esc_html__( 'Request a return', 'boxback-returns-for-woocommerce' )
		);
	}

	/**
	 * Append a return link to the completed-order email.
	 *
	 * @param WC_Order $order         Order.
	 * @param bool     $sent_to_admin Whether this copy goes to the shop.
	 * @param bool     $plain_text    Whether the email is plain text.
	 * @param WC_Email $email         Email being sent.
	 */
	public static function order_email_footer_link( $order, $sent_to_admin = false, $plain_text = false, $email = null ) {
		if ( $sent_to_admin || ! $email || 'customer_completed_order' !== $email->id ) {
			return;
		}

		if ( ! self::is_order_eligible( $order ) ) {
			return;
		}

		$url = returnos_account_url();

		// A guest has no account to sign in to, so My Account is a login form they
		// can never get past. The public returns page emails them a link instead.
		// No page, no link.
		if ( ! $order->get_customer_id() ) {
			$url = ReturnOS_Guest::page_url();

			if ( '' === $url ) {
				return;
			}
		}

		if ( $plain_text ) {
			echo "\n" . esc_html__( 'Need to return something?', 'boxback-returns-for-woocommerce' ) . ' ' . esc_url( $url ) . "\n";
			return;
		}

		printf(
			'<p style="margin:16px 0"><a href="%s">%s</a></p>',
			esc_url( $url ),
			esc_html__( 'Need to return something? Start a return →', 'boxback-returns-for-woocommerce' )
		);
	}

	/**
	 * URL of the request form for one order.
	 *
	 * @param int $order_id Order ID.
	 * @return string
	 */
	public static function request_url( $order_id ) {
		return wc_get_endpoint_url( self::ENDPOINT, $order_id, wc_get_page_permalink( 'myaccount' ) );
	}

	/**
	 * What a shopper may ask for on this order: refund always, store credit when
	 * the store offers it, an exchange when the store's mode has something to
	 * offer for these items. Withdrawals never come through here: they stay
	 * refunds (ReturnOS_Withdrawal).
	 *
	 * @param array $eligible eligible_items() for the order.
	 * @return array<string,string> Resolution => label.
	 */
	public static function resolution_choices( array $eligible ) {
		$choices = array(
			'refund' => __( 'A refund to my original payment method', 'boxback-returns-for-woocommerce' ),
		);

		if ( ReturnOS_Credit::available() ) {
			// Before tax the coupon is smaller than the refund: it comes off before
			// tax and so covers the tax too. "The same amount" would not be true.
			$choices['store_credit'] = ReturnOS_Credit::before_tax()
				? __( 'Store credit: a coupon code that covers these items and their tax', 'boxback-returns-for-woocommerce' )
				: __( 'Store credit: a coupon code for the same amount', 'boxback-returns-for-woocommerce' );
		}

		/**
		 * The resolutions offered on the request form.
		 *
		 * @param array<string,string> $choices  Resolution => label.
		 * @param array                $eligible Returnable items.
		 */
		$choices = (array) apply_filters( 'returnos_resolution_choices', $choices, $eligible );

		return array_intersect_key( $choices, array_flip( ReturnOS_Request::RESOLUTIONS ) );
	}

	/**
	 * Handle the submitted request form.
	 *
	 * A post with `returnos_preview=1` ("Check price") is checked the same way
	 * up to the chosen resolution, then handed to `returnos_submission_preview`
	 * and files nothing: the page renders the form again, and whatever listens
	 * keeps the result for it (Boxback Pro's exchanges).
	 */
	public static function handle_submission() {
		$previewing = ! empty( $_POST['returnos_preview'] );

		if ( ! isset( $_POST['returnos_submit'] ) && ! $previewing ) {
			return;
		}

		$nonce = isset( $_POST['returnos_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['returnos_nonce'] ) ) : '';

		if ( ! wp_verify_nonce( $nonce, 'returnos_create_request' ) ) {
			wc_add_notice( __( 'That form expired. Please try again.', 'boxback-returns-for-woocommerce' ), 'error' );
			return;
		}

		$order_id = isset( $_POST['returnos_order_id'] ) ? absint( wp_unslash( $_POST['returnos_order_id'] ) ) : 0;
		$order    = self::get_customer_order( $order_id );
		$guest    = false;

		// Kept for the form, which shows the shopper's choices again.
		self::$posted = array(
			'order_id'   => $order_id,
			'qty'        => isset( $_POST['returnos_qty'] ) && is_array( $_POST['returnos_qty'] ) ? array_map( 'absint', wp_unslash( $_POST['returnos_qty'] ) ) : array(),
			'reason'     => isset( $_POST['returnos_reason'] ) ? sanitize_text_field( wp_unslash( $_POST['returnos_reason'] ) ) : '',
			'note'       => isset( $_POST['returnos_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['returnos_note'] ) ) : '',
			'resolution' => isset( $_POST['returnos_resolution'] ) ? sanitize_key( wp_unslash( $_POST['returnos_resolution'] ) ) : '',
		);

		// No account behind it: the form a guest's emailed link opened, whose
		// signed fields ride along with the post.
		if ( ! $order ) {
			$order = ReturnOS_Guest::posted_order( $order_id );
			$guest = (bool) $order;
		}

		if ( ! $order ) {
			wc_add_notice( __( 'That order could not be found.', 'boxback-returns-for-woocommerce' ), 'error' );
			return;
		}

		if ( ! self::is_order_eligible( $order ) ) {
			wc_add_notice( self::ineligible_reason( $order ), 'error' );
			return;
		}

		$eligible = self::eligible_items( $order );
		$posted   = self::$posted['qty'];
		$items    = array();

		foreach ( $posted as $item_id => $qty ) {
			$item_id = absint( $item_id );
			$qty     = absint( $qty );

			if ( $qty < 1 || ! isset( $eligible[ $item_id ] ) ) {
				continue;
			}

			// Never trust a posted quantity over what the order says is left.
			$qty  = min( $qty, $eligible[ $item_id ]['remaining'] );
			$line = $eligible[ $item_id ]['item'];

			$items[] = array(
				'item_id' => $item_id,
				'qty'     => $qty,
				'name'    => $line->get_name(),
				'sku'     => $line->get_product() ? $line->get_product()->get_sku() : '',
			);
		}

		if ( ! $items ) {
			wc_add_notice( __( 'Please choose at least one item to return.', 'boxback-returns-for-woocommerce' ), 'error' );
			return;
		}

		$reasons = (array) returnos_setting( 'reasons' );
		$reason  = isset( $_POST['returnos_reason'] ) ? sanitize_text_field( wp_unslash( $_POST['returnos_reason'] ) ) : '';

		if ( ! in_array( $reason, $reasons, true ) ) {
			$reason = '';
		}

		$note = isset( $_POST['returnos_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['returnos_note'] ) ) : '';
		$meta = array();

		// What the shopper wants back. Only the options this store offers on this
		// order count; anything else is refused, never quietly turned into a refund.
		$choices    = self::resolution_choices( $eligible );
		$resolution = isset( $_POST['returnos_resolution'] ) ? sanitize_key( wp_unslash( $_POST['returnos_resolution'] ) ) : 'refund';

		if ( ! isset( $choices[ $resolution ] ) ) {
			wc_add_notice( __( 'That option is not available for this order. Please choose another.', 'boxback-returns-for-woocommerce' ), 'error' );
			return;
		}

		if ( $previewing ) {
			/**
			 * Fires for "Check price" on the request form, instead of filing it.
			 * The nonce, the order, the items and the resolution are checked.
			 *
			 * @param string   $resolution What the shopper chose.
			 * @param array[]  $items      Request items, each { item_id, qty, name, sku }.
			 * @param WC_Order $order      Order.
			 * @param array    $eligible   eligible_items() for the order.
			 */
			do_action( 'returnos_submission_preview', $resolution, $items, $order, $eligible );

			return;
		}

		/**
		 * Request meta for the chosen resolution, from what the form posted
		 * (exchanges add their swapped lines and coupon here). The nonce is
		 * checked. Return a WP_Error to refuse the request with its message.
		 *
		 * @param array    $meta       Request meta so far.
		 * @param string   $resolution What the shopper chose.
		 * @param array[]  $items      Request items, each { item_id, qty, name, sku }.
		 * @param WC_Order $order      Order.
		 * @param array    $eligible   eligible_items() for the order.
		 */
		$meta = apply_filters( 'returnos_submission_meta', $meta, $resolution, $items, $order, $eligible );

		if ( is_wp_error( $meta ) ) {
			wc_add_notice( $meta->get_error_message(), 'error' );
			return;
		}

		$meta = is_array( $meta ) ? $meta : array();

		if ( 'yes' === returnos_setting( 'allow_photo' ) && ! empty( $_FILES['returnos_photo']['name'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated inside upload_photo().
			$photo = self::upload_photo( $_FILES['returnos_photo'] );

			if ( is_wp_error( $photo ) ) {
				wc_add_notice( $photo->get_error_message(), 'error' );
				return;
			}

			$meta['photo'] = $photo;
		}

		// A double-clicked submit, or a second tab, reads the same free units.
		// Under the order's lock the claims are counted again just before the
		// insert, so only one of them gets the units.
		if ( ! ReturnOS_Request::lock_order( $order->get_id() ) ) {
			wc_add_notice( __( 'Another return for this order is being saved right now. Please try again in a moment.', 'boxback-returns-for-woocommerce' ), 'error' );
			return;
		}

		try {
			$request_id = self::insert_if_unclaimed(
				$order,
				array(
					'order_id'       => $order->get_id(),
					'customer_email' => $order->get_billing_email(),
					'items'          => $items,
					'reason'         => $reason,
					'note'           => $note,
					'meta'           => $meta,
					'resolution'     => $resolution,
				)
			);
		} finally {
			ReturnOS_Request::unlock_order( $order->get_id() );
		}

		if ( is_wp_error( $request_id ) ) {
			wc_add_notice( $request_id->get_error_message(), 'error' );
			return;
		}

		ReturnOS_Events::add( $request_id, 'customer', 'created', array( 'guest' => $guest ) );

		self::$posted = null;

		$request = ReturnOS_Request::get( $request_id );

		/**
		 * Fires once a customer has successfully submitted a return request.
		 *
		 * @param object   $request Request row.
		 * @param WC_Order $order   Order the request belongs to.
		 */
		do_action( 'returnos_request_created', $request, $order );

		$sent = sprintf(
			/* translators: %s: RMA code */
			__( 'Your return request %s has been sent to the store.', 'boxback-returns-for-woocommerce' ),
			$request->rma_code
		);

		// A guest has no session for a notice to survive a redirect in, and no
		// account to be redirected to. The page shows it in this same request.
		if ( $guest ) {
			ReturnOS_Guest::set_outcome( 'success', $sent );
			return;
		}

		wc_add_notice( $sent, 'success' );

		wp_safe_redirect( returnos_account_url() );
		exit;
	}

	/**
	 * Insert a request if its units are still free. The caller holds the
	 * order's lock (ReturnOS_Request::lock_order()).
	 *
	 * @param WC_Order $order Order.
	 * @param array    $data  ReturnOS_Request::create() fields, without rma_code.
	 * @return int|WP_Error New request ID.
	 */
	private static function insert_if_unclaimed( WC_Order $order, array $data ) {
		$free = self::eligible_items( wc_get_order( $order->get_id() ) );

		foreach ( $data['items'] as $item ) {
			$item_id = (int) $item['item_id'];

			if ( ! isset( $free[ $item_id ] ) || $free[ $item_id ]['remaining'] < (int) $item['qty'] ) {
				return new WP_Error( 'returnos_already_claimed', __( 'Some of these items were just included in another return. Please check your returns and try again.', 'boxback-returns-for-woocommerce' ) );
			}
		}

		$data['rma_code'] = ReturnOS_Request::next_rma_code( $order->get_id() );

		return ReturnOS_Request::create( $data );
	}

	/**
	 * Validate and store an uploaded photo.
	 *
	 * Written outside the media library on purpose: these are customer photos of
	 * their own returns, and they have no business showing up in the shop's media
	 * grid. The folder refuses direct requests (ReturnOS_Install::guard_files());
	 * the photo is streamed by resolve_photo() and stream_photo() to the
	 * merchant or the shopper only. The name is random as well.
	 *
	 * @param array $file One entry from $_FILES.
	 * @return string|WP_Error Stored filename.
	 */
	private static function upload_photo( $file ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';

		$generic = __( 'That photo could not be uploaded. Please attach a JPG, PNG or WebP image under 5 MB.', 'boxback-returns-for-woocommerce' );

		if ( ! isset( $file['tmp_name'], $file['name'], $file['size'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			return new WP_Error( 'returnos_upload_invalid', $generic );
		}

		if ( (int) $file['size'] > self::MAX_PHOTO_BYTES ) {
			return new WP_Error( 'returnos_upload_too_big', $generic );
		}

		$allowed = array(
			'jpg|jpeg' => 'image/jpeg',
			'png'      => 'image/png',
			'webp'     => 'image/webp',
		);

		$checked = wp_check_filetype_and_ext( $file['tmp_name'], $file['name'], $allowed );

		if ( empty( $checked['ext'] ) || empty( $checked['type'] ) ) {
			return new WP_Error( 'returnos_upload_type', $generic );
		}

		// The extension check above trusts the filename; this one reads the bytes.
		if ( false === @getimagesize( $file['tmp_name'] ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A non-image simply returns false.
			return new WP_Error( 'returnos_upload_not_image', $generic );
		}

		ReturnOS_Install::protect_upload_dir();

		add_filter( 'upload_dir', array( __CLASS__, 'filter_upload_dir' ) );

		$result = wp_handle_upload(
			$file,
			array(
				'test_form'                => false,
				'mimes'                    => $allowed,
				'unique_filename_callback' => array( __CLASS__, 'photo_filename' ),
			)
		);

		remove_filter( 'upload_dir', array( __CLASS__, 'filter_upload_dir' ) );

		if ( ! empty( $result['error'] ) || empty( $result['file'] ) ) {
			return new WP_Error( 'returnos_upload_failed', $generic );
		}

		return basename( $result['file'] );
	}

	/**
	 * Point uploads at the plugin's own directory.
	 *
	 * @param array $dirs Upload directory parts.
	 * @return array
	 */
	public static function filter_upload_dir( $dirs ) {
		$dirs['subdir'] = '/returnos';
		$dirs['path']   = $dirs['basedir'] . $dirs['subdir'];
		$dirs['url']    = $dirs['baseurl'] . $dirs['subdir'];

		return $dirs;
	}

	/**
	 * Random filename for an uploaded photo.
	 *
	 * @param string $dir  Target directory.
	 * @param string $name Original filename.
	 * @param string $ext  Extension including the dot.
	 * @return string
	 */
	public static function photo_filename( $dir, $name, $ext ) {
		return wp_generate_password( 32, false ) . $ext;
	}

	/**
	 * Absolute path of a stored photo, or '' for a name this plugin could not
	 * have given one (photo_filename(): 32 letters and digits, an image type).
	 *
	 * @param string $filename Stored filename.
	 * @return string
	 */
	public static function photo_path( $filename ) {
		if ( ! is_string( $filename ) || ! preg_match( '/^[A-Za-z0-9]{32}\.(jpe?g|png|webp)$/i', $filename ) ) {
			return '';
		}

		return trailingslashit( ReturnOS_Install::upload_dir() ) . $filename;
	}

	/**
	 * A request's stored photo: its absolute path inside the upload folder and
	 * its type, read from the file's own bytes. Null when it has none.
	 *
	 * The folder refuses direct requests, so this is what both proxies stream:
	 * ReturnOS_Admin::handle_photo() for the merchant and the token route in
	 * ReturnOS_Status for the shopper.
	 *
	 * @param object $request Request row.
	 * @return array{path:string,mime:string}|null
	 */
	public static function resolve_photo( $request ) {
		$name = is_object( $request ) && isset( $request->meta['photo'] ) ? $request->meta['photo'] : '';
		$path = self::photo_path( $name );

		if ( '' === $path ) {
			return null;
		}

		// Normalised, so the containment check also holds on Windows paths.
		$dir  = realpath( ReturnOS_Install::upload_dir() );
		$real = realpath( $path );
		$dir  = $dir ? wp_normalize_path( $dir ) : '';
		$real = $real ? wp_normalize_path( $real ) : '';

		if ( '' === $dir || '' === $real || 0 !== strpos( $real, trailingslashit( $dir ) ) || ! is_file( $real ) || ! is_readable( $real ) ) {
			return null;
		}

		$image = @getimagesize( $real ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A broken image simply returns false.
		$types = array( 'image/jpeg', 'image/png', 'image/webp' );

		if ( ! $image || empty( $image['mime'] ) || ! in_array( $image['mime'], $types, true ) ) {
			return null;
		}

		return array(
			'path' => $real,
			'mime' => $image['mime'],
		);
	}

	/**
	 * Stream a resolved photo inline, then stop.
	 *
	 * @param array{path:string,mime:string} $photo From resolve_photo().
	 */
	public static function stream_photo( array $photo ) {
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- The constant every page cache plugin checks.
		}

		nocache_headers();
		header( 'Content-Type: ' . $photo['mime'] );
		header( 'Content-Disposition: inline; filename="' . basename( $photo['path'] ) . '"' );
		header( 'Content-Length: ' . (string) filesize( $photo['path'] ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Referrer-Policy: same-origin' );
		header( 'X-Robots-Tag: noindex, nofollow' );

		readfile( $photo['path'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Streaming a protected file to someone allowed to see it.
		exit;
	}
}
