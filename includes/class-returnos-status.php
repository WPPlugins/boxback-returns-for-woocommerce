<?php
/**
 * The shopper's side after submitting: the status page, the return label and
 * cancelling.
 *
 * Every request carries a random 32-hex token, and the token is the credential:
 * it is only ever sent to the order's billing email, the same inbox a guest
 * proves ownership with. So the status page works for guests and members alike,
 * with no login, and a bad token of any shape gets one and the same answer.
 *
 * @package ReturnOS
 */

defined( 'ABSPATH' ) || exit;

/**
 * Status page by token, label download, customer cancel.
 */
class ReturnOS_Status {

	/**
	 * Query var that opens the status view.
	 */
	const QUERY_VAR = 'returnos_status';

	/**
	 * Query var that downloads the return label.
	 */
	const LABEL_VAR = 'returnos_label';

	/**
	 * Query var that shows the shopper their own return photo.
	 */
	const PHOTO_VAR = 'returnos_photo';

	/**
	 * Label types the download will ever send, by extension.
	 *
	 * @var array<string,string>
	 */
	const LABEL_MIMES = array(
		'pdf'  => 'application/pdf',
		'png'  => 'image/png',
		'jpg'  => 'image/jpeg',
		'jpeg' => 'image/jpeg',
		'webp' => 'image/webp',
	);

	/**
	 * Statuses the customer may still cancel from. Mirrors ReturnOS_Request::cancel().
	 *
	 * @var string[]
	 */
	const CANCELLABLE = array( 'pending', 'approved' );

	/**
	 * Where each status sits on the progress road: the index of its current
	 * step (0 Requested, 1 Approved, 2 Received, 3 the outcome), or 4 when
	 * every step is done. Rejected and cancelled have no road.
	 *
	 * @var array<string,int>
	 */
	const ROAD_STEP = array(
		'pending'          => 0,
		'approved'         => 1,
		'received'         => 2,
		'paying'           => 3,
		'needs_review'     => 3,
		'awaiting_payout'  => 3,
		'awaiting_payment' => 3,
		'completed'        => 4,
	);

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_filter( 'returnos_status_url', array( __CLASS__, 'filter_status_url' ), 10, 2 );
		add_filter( 'returnos_returns_page_view', array( __CLASS__, 'page_view' ), 10, 2 );
		add_action( 'template_redirect', array( __CLASS__, 'handle_request' ), 1 );
		add_filter( 'the_title', array( __CLASS__, 'page_title' ), 10, 2 );
		add_filter( 'render_block_data', array( __CLASS__, 'enter_post_title' ) );
		add_filter( 'render_block_core/post-title', array( __CLASS__, 'leave_post_title' ) );
		add_filter( 'page_menu_link_attributes', array( __CLASS__, 'skip_page_list_title' ), 10, 2 );
		add_filter( 'wp_setup_nav_menu_item', array( __CLASS__, 'keep_menu_item_title' ) );
		add_filter( 'document_title_parts', array( __CLASS__, 'document_title' ) );
		add_filter( 'pre_get_document_title', array( __CLASS__, 'pre_document_title' ), 99 );

		// Ahead of ReturnOS_Account::endpoint_content(), which it replaces when a
		// token is in the address.
		add_action( 'woocommerce_account_' . ReturnOS_Account::ENDPOINT . '_endpoint', array( __CLASS__, 'account_endpoint' ), 5 );
	}

	/**
	 * The status page for a request.
	 *
	 * The "Start a return" page with the token. Without that page, My Account,
	 * but only for an order that has an account behind it: a guest would land on
	 * a login form they can never get past, so a guest gets no link at all.
	 *
	 * @param object $request Request row.
	 * @return string '' when there is nowhere to send the shopper.
	 */
	public static function url( $request ) {
		if ( ! is_object( $request ) || empty( $request->token ) ) {
			return '';
		}

		$page = ReturnOS_Guest::page_url();

		if ( '' !== $page ) {
			return add_query_arg( self::QUERY_VAR, $request->token, $page );
		}

		$order = wc_get_order( $request->order_id );

		if ( $order instanceof WC_Order && $order->get_customer_id() ) {
			return add_query_arg( self::QUERY_VAR, $request->token, returnos_account_url() );
		}

		return '';
	}

	/**
	 * Fill in `returnos_status_url`, unless something earlier already did.
	 *
	 * @param string $url     URL so far.
	 * @param object $request Request row.
	 * @return string
	 */
	public static function filter_status_url( $url, $request ) {
		return '' !== (string) $url ? (string) $url : self::url( $request );
	}

	/**
	 * Download address of a request's return label, or '' when it has none.
	 *
	 * @param object $request Request row.
	 * @return string
	 */
	public static function label_url( $request ) {
		if ( ! is_object( $request ) || empty( $request->token ) || empty( $request->meta['label']['file'] ) ) {
			return '';
		}

		return add_query_arg( self::LABEL_VAR, $request->token, home_url( '/' ) );
	}

	/**
	 * The shopper's own address for a request's photo, or '' when it has none.
	 *
	 * The token is the credential, as for the status page and the label.
	 *
	 * @param object $request Request row.
	 * @return string
	 */
	public static function photo_url( $request ) {
		if ( ! is_object( $request ) || empty( $request->token ) || '' === ReturnOS_Account::photo_path( isset( $request->meta['photo'] ) ? $request->meta['photo'] : '' ) ) {
			return '';
		}

		return add_query_arg( self::PHOTO_VAR, $request->token, home_url( '/' ) );
	}

	/**
	 * The stored photo a token opens, or null.
	 *
	 * @param string $token Request token.
	 * @return array{path:string,mime:string}|null
	 */
	public static function resolve_photo( $token ) {
		$request = self::find( $token );

		return $request ? ReturnOS_Account::resolve_photo( $request ) : null;
	}

	/**
	 * Show the photo, or answer 404.
	 *
	 * @param string $token Request token.
	 */
	private static function serve_photo( $token ) {
		$photo = self::resolve_photo( $token );

		if ( ! $photo ) {
			nocache_headers();
			wp_die(
				esc_html__( 'This photo is not available.', 'boxback-returns-for-woocommerce' ),
				esc_html__( 'Not found', 'boxback-returns-for-woocommerce' ),
				array( 'response' => 404 )
			);
		}

		ReturnOS_Account::stream_photo( $photo );
	}

	/**
	 * The request a token opens, or null.
	 *
	 * The lookup is by an indexed column; the constant-time compare afterwards
	 * makes sure the row really carries this exact token.
	 *
	 * @param mixed $token Token from the address or a form.
	 * @return object|null
	 */
	public static function find( $token ) {
		if ( ! is_string( $token ) || ! preg_match( '/^[a-f0-9]{32}$/', $token ) ) {
			return null;
		}

		$request = ReturnOS_Request::get_by_token( $token );

		if ( ! $request || ! is_string( $request->token ) || ! hash_equals( $request->token, $token ) ) {
			return null;
		}

		return $request;
	}

	/**
	 * The cancel form's nonce for one token.
	 *
	 * Not a WordPress nonce: those are tied to a user and a session, and a guest
	 * has neither. An HMAC of the token with the site's nonce salt proves the post
	 * came from a page that showed this token, which only the token holder sees.
	 *
	 * @param string $token Request token.
	 * @return string
	 */
	public static function cancel_nonce( $token ) {
		return hash_hmac( 'sha256', 'returnos-cancel:' . (string) $token, wp_salt( 'nonce' ) );
	}

	/**
	 * Cancel the request behind a token, if the nonce matches and it is still
	 * pending or approved.
	 *
	 * @param string $token Request token.
	 * @param string $nonce The form's nonce.
	 * @return bool True when this call cancelled it.
	 */
	public static function cancel_by_token( $token, $nonce ) {
		$request = self::find( $token );

		if ( ! $request || ! is_string( $nonce ) || ! hash_equals( self::cancel_nonce( $request->token ), $nonce ) ) {
			return false;
		}

		if ( ! in_array( $request->status, self::CANCELLABLE, true ) ) {
			return false;
		}

		return ReturnOS_Request::cancel( (int) $request->id, 'customer' );
	}

	/**
	 * Every front-end request: label downloads, cancel posts, and no caching of
	 * a page that carries a token.
	 */
	public static function handle_request() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- Label and photo downloads are read-only and the token is the credential (find()); the cancel post carries its own HMAC nonce, checked in cancel_by_token() before anything changes.
		if ( isset( $_GET[ self::LABEL_VAR ] ) ) {
			self::serve_label( sanitize_text_field( wp_unslash( $_GET[ self::LABEL_VAR ] ) ) );
			return;
		}

		if ( isset( $_GET[ self::PHOTO_VAR ] ) ) {
			self::serve_photo( sanitize_text_field( wp_unslash( $_GET[ self::PHOTO_VAR ] ) ) );
			return;
		}

		if ( isset( $_POST['returnos_cancel'] ) ) {
			self::handle_cancel(
				sanitize_text_field( wp_unslash( $_POST['returnos_cancel'] ) ),
				isset( $_POST['returnos_cancel_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['returnos_cancel_nonce'] ) ) : '',
				isset( $_POST['returnos_context'] ) ? sanitize_key( wp_unslash( $_POST['returnos_context'] ) ) : 'page'
			);
			return;
		}

		if ( isset( $_GET[ self::QUERY_VAR ] ) ) {
			self::private_page_headers();
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing
	}

	/**
	 * A page carrying a token is the shopper's own: never cached, never indexed,
	 * and the token does not leak through the Referer header.
	 */
	private static function private_page_headers() {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- The constant every page cache plugin checks.
		}

		if ( headers_sent() ) {
			return;
		}

		nocache_headers();
		header( 'Referrer-Policy: same-origin' );
		header( 'X-Robots-Tag: noindex, nofollow' );
	}

	/**
	 * Cancel from a posted form, then send the shopper back where they were.
	 *
	 * @param string $token   Request token.
	 * @param string $nonce   Form nonce.
	 * @param string $context 'account' or 'page'.
	 */
	private static function handle_cancel( $token, $nonce, $context ) {
		$cancelled = self::cancel_by_token( $token, $nonce );

		$message = $cancelled
			? __( 'Your return has been cancelled.', 'boxback-returns-for-woocommerce' )
			: __( 'This return can no longer be cancelled.', 'boxback-returns-for-woocommerce' );

		if ( 'account' === $context && is_user_logged_in() ) {
			if ( WC()->session ) {
				wc_add_notice( $message, $cancelled ? 'success' : 'error' );
			}

			wp_safe_redirect( returnos_account_url() );
			exit;
		}

		// A guest has no session to carry a notice, so the outcome rides in the
		// address; the status page reads it back. The address is built from the
		// posted token, never from whether it matched, so the redirect says
		// nothing about which tokens exist.
		wp_safe_redirect( add_query_arg( 'returnos_cancelled', $cancelled ? '1' : '0', self::back_url( $token ) ) );
		exit;
	}

	/**
	 * Where a cancel post from the status page returns to: the status page for
	 * the posted token, built without looking it up.
	 *
	 * @param string $token Posted token.
	 * @return string
	 */
	public static function back_url( $token ) {
		$page = ReturnOS_Guest::page_url();

		if ( '' === $page ) {
			$page = is_user_logged_in() ? returnos_account_url() : home_url( '/' );
		}

		if ( is_string( $token ) && preg_match( '/^[a-f0-9]{32}$/', $token ) ) {
			$page = add_query_arg( self::QUERY_VAR, $token, $page );
		}

		return $page;
	}

	/**
	 * Show the status view on the "Start a return" page.
	 *
	 * @param bool   $rendered Whether a view has been rendered.
	 * @param string $view     Requested view.
	 * @return bool
	 */
	public static function page_view( $rendered, $view ) {
		if ( $rendered || 'status' !== $view ) {
			return $rendered;
		}

		echo self::render_view( self::requested_token(), 'page', self::requested_notice() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in the template.

		return true;
	}

	/**
	 * Whether the post-title block is rendering. In a block template the whole
	 * page, header and footer included, renders inside the main loop, so that
	 * block is the only place the page heading can be told apart.
	 *
	 * @var bool
	 */
	private static $in_post_title = false;

	/**
	 * A page whose next title is read by a page list, not printed as a heading.
	 *
	 * @var int
	 */
	private static $page_list_id = 0;

	/**
	 * The page's own heading while it shows a status view: "Your return".
	 *
	 * The status view lives on the "Start a return" page, whose title would sit
	 * above a return the shopper has already started. Only the heading changes:
	 * in a block template, the post-title block; in a classic template, the
	 * title printed in the main loop. Menus and page lists keep the page title.
	 *
	 * @param string $title   Title.
	 * @param int    $post_id Post ID.
	 * @return string
	 */
	public static function page_title( $title, $post_id = 0 ) {
		if ( 0 === (int) $post_id || ! self::is_status_page() || get_queried_object_id() !== (int) $post_id ) {
			return $title;
		}

		if ( self::$page_list_id === (int) $post_id ) {
			self::$page_list_id = 0;
			return $title;
		}

		if ( ! empty( $GLOBALS['_wp_current_template_id'] ) ) {
			return self::$in_post_title ? esc_html( self::status_title() ) : $title;
		}

		return in_the_loop() && is_main_query() ? esc_html( self::status_title() ) : $title;
	}

	/**
	 * Note that the post-title block is about to render.
	 *
	 * @param array $parsed_block Block.
	 * @return array
	 */
	public static function enter_post_title( $parsed_block ) {
		if ( isset( $parsed_block['blockName'] ) && 'core/post-title' === $parsed_block['blockName'] ) {
			self::$in_post_title = true;
		}

		return $parsed_block;
	}

	/**
	 * Note that the post-title block has rendered.
	 *
	 * @param string $content Block HTML.
	 * @return string
	 */
	public static function leave_post_title( $content ) {
		self::$in_post_title = false;

		return $content;
	}

	/**
	 * A page list (wp_list_pages) is about to read this page's title.
	 *
	 * @param array   $atts Link attributes.
	 * @param WP_Post $page Page.
	 * @return array
	 */
	public static function skip_page_list_title( $atts, $page ) {
		if ( $page instanceof WP_Post ) {
			self::$page_list_id = (int) $page->ID;
		}

		return $atts;
	}

	/**
	 * A menu item labelled by the page's own title keeps that title.
	 *
	 * @param object $item Menu item.
	 * @return object
	 */
	public static function keep_menu_item_title( $item ) {
		if ( is_object( $item ) && isset( $item->type, $item->object_id, $item->post_title ) && 'post_type' === $item->type && '' === (string) $item->post_title && self::is_status_page() && get_queried_object_id() === (int) $item->object_id ) {
			$item->title = wp_kses_post( (string) get_post_field( 'post_title', (int) $item->object_id ) );
		}

		return $item;
	}

	/**
	 * The browser tab's title while the page shows a status view.
	 *
	 * @param array $parts Document title parts.
	 * @return array
	 */
	public static function document_title( $parts ) {
		if ( self::is_status_page() ) {
			$parts['title'] = esc_html( self::status_title() );
		}

		return $parts;
	}

	/**
	 * An SEO plugin's own title (pre_get_document_title) gives way on a status
	 * view, so the tab is built from the parts above. The page is noindex.
	 *
	 * @param string $title Title.
	 * @return string
	 */
	public static function pre_document_title( $title ) {
		return self::is_status_page() ? '' : $title;
	}

	/**
	 * "Your return".
	 *
	 * @return string
	 */
	private static function status_title() {
		return __( 'Your return', 'boxback-returns-for-woocommerce' );
	}

	/**
	 * Whether this request is the "Start a return" page showing a status view,
	 * by the same rule the page uses to choose its view
	 * (ReturnOS_Guest::render): a status token and no other view asked for.
	 *
	 * @return bool
	 */
	private static function is_status_page() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Chooses a title; changes nothing.
		if ( is_admin() || ! isset( $_GET[ self::QUERY_VAR ] ) ) {
			return false;
		}

		$view = isset( $_GET['returnos'] ) ? sanitize_key( wp_unslash( $_GET['returnos'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( '' !== $view ) {
			return false;
		}

		$page_id = (int) get_option( ReturnOS_Install::PAGE_OPTION );

		return $page_id > 0 && is_page( $page_id );
	}

	/**
	 * Show the status view in My Account, in place of the list.
	 *
	 * @param string $value Endpoint value; an order ID when the form is open.
	 */
	public static function account_endpoint( $value = '' ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Chooses a view; the token is checked in render_view().
		if ( '' !== (string) $value || ! isset( $_GET[ self::QUERY_VAR ] ) ) {
			return;
		}

		echo self::render_view( self::requested_token(), 'account', self::requested_notice() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in the template.

		remove_action( 'woocommerce_account_' . ReturnOS_Account::ENDPOINT . '_endpoint', array( 'ReturnOS_Account', 'endpoint_content' ) );
	}

	/**
	 * The token in the address.
	 *
	 * @return string
	 */
	private static function requested_token() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only: the token is the credential, checked by find() in render_view().
		return isset( $_GET[ self::QUERY_VAR ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::QUERY_VAR ] ) ) : '';
	}

	/**
	 * What a cancel post came to, read back from the address.
	 *
	 * @return array{type:string,message:string}|null
	 */
	private static function requested_notice() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
		if ( ! isset( $_GET['returnos_cancelled'] ) ) {
			return null;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
		$ok = '1' === sanitize_key( wp_unslash( $_GET['returnos_cancelled'] ) );

		return array(
			'type'    => $ok ? 'success' : 'error',
			'message' => $ok
				? __( 'Your return has been cancelled.', 'boxback-returns-for-woocommerce' )
				: __( 'This return can no longer be cancelled.', 'boxback-returns-for-woocommerce' ),
		);
	}

	/**
	 * The status view for a token, as HTML.
	 *
	 * Any token that does not open a request, whatever its shape, gets exactly
	 * the same output. Inside My Account the request must also be on one of the
	 * signed-in customer's own orders.
	 *
	 * @param string     $token   Token.
	 * @param string     $context 'page' or 'account'.
	 * @param array|null $notice  Outcome of a cancel post, to show on top.
	 * @return string
	 */
	public static function render_view( $token, $context = 'page', $notice = null ) {
		$context = 'account' === $context ? 'account' : 'page';
		$request = self::find( $token );
		$order   = $request ? wc_get_order( $request->order_id ) : null;

		if ( $request && 'account' === $context ) {
			$user = get_current_user_id();

			if ( ! $user || ! $order instanceof WC_Order || (int) $order->get_customer_id() !== (int) $user ) {
				$request = null;
			}
		}

		ob_start();

		if ( ! $request ) {
			wc_print_notice( __( 'This link is not valid. Use the link in your latest email about the return, or contact the store.', 'boxback-returns-for-woocommerce' ), 'notice' );
			return (string) ob_get_clean();
		}

		if ( $notice ) {
			wc_print_notice( $notice['message'], $notice['type'] );
		}

		returnos_get_template( 'myaccount/status.php', self::view_args( $request, $order instanceof WC_Order ? $order : null, $context ) );

		return (string) ob_get_clean();
	}

	/**
	 * Everything the status template shows, worked out here so the template
	 * stays markup.
	 *
	 * @param object        $request Request row.
	 * @param WC_Order|null $order   Order, when it still exists.
	 * @param string        $context 'page' or 'account'.
	 * @return array
	 */
	public static function view_args( $request, $order, $context ) {
		$meta       = is_array( $request->meta ) ? $request->meta : array();
		$currency   = $order ? $order->get_currency() : get_woocommerce_currency();
		$resolution = in_array( $request->resolution, ReturnOS_Request::RESOLUTIONS, true ) ? $request->resolution : 'refund';
		$status     = $request->status;
		$sent_back  = in_array( $status, array( 'approved', 'received' ), true );

		$replacement = null;

		if ( 'exchange' === $resolution && absint( $request->payout_ref ) ) {
			$found       = wc_get_order( absint( $request->payout_ref ) );
			$replacement = $found instanceof WC_Order ? $found : null;
		}

		$pay_url = '';

		if ( 'awaiting_payment' === $status ) {
			$pay_url = isset( $meta['pay_url'] ) && is_string( $meta['pay_url'] ) ? $meta['pay_url'] : '';

			if ( '' === $pay_url && $replacement && $replacement->needs_payment() ) {
				$pay_url = $replacement->get_checkout_payment_url();
			}
		}

		$credit_code   = '';
		$credit_amount = '';

		if ( 'store_credit' === $resolution && 'completed' === $status ) {
			$credit_code   = (string) $request->payout_ref;
			$credit_amount = self::meta_scalar( $meta, 'credit_amount' );

			if ( '' === $credit_amount ) {
				$credit_amount = self::meta_scalar( $meta, 'refund_amount' );
			}
		}

		$exchange = array();

		if ( isset( $meta['exchange'] ) && is_array( $meta['exchange'] ) ) {
			foreach ( $meta['exchange'] as $line ) {
				if ( is_array( $line ) && isset( $line['name'] ) ) {
					$exchange[] = array(
						'name' => (string) $line['name'],
						'qty'  => isset( $line['qty'] ) ? max( 1, (int) $line['qty'] ) : 1,
					);
				}
			}
		}

		return array(
			'request'            => $request,
			'order'              => $order,
			'order_number'       => $order ? $order->get_order_number() : (string) $request->order_id,
			'currency'           => $currency,
			'context'            => $context,
			'road'               => self::road( $request ),
			'status_label'       => returnos_status_label( $status ),
			'status_note'        => self::status_note( $request, $replacement ),
			'resolution_label'   => self::resolution_label( $resolution ),
			'items'              => is_array( $request->items ) ? $request->items : array(),
			'exchange'           => $exchange,
			'instructions'       => $sent_back ? self::meta_scalar( $meta, 'instructions' ) : '',
			'return_address'     => $sent_back ? (string) returnos_setting( 'return_address' ) : '',
			'label_url'          => $sent_back ? self::label_url( $request ) : '',
			'refund_amount'      => 'refund' === $resolution ? self::meta_scalar( $meta, 'refund_amount' ) : '',
			'credit_code'        => $credit_code,
			'credit_amount'      => $credit_amount,
			'credit_note'        => '' !== $credit_code ? ReturnOS_Credit::tax_note() : '',
			'pay_url'            => $pay_url,
			'replacement_number' => $replacement ? $replacement->get_order_number() : '',
			'decision_note'      => 'rejected' === $status ? self::meta_scalar( $meta, 'decision_note' ) : '',
			'cancel_form'        => self::cancel_form( $request, $context ),
			'back_url'           => 'account' === $context ? returnos_account_url() : '',
		);
	}

	/**
	 * A scalar meta value as a string, or ''.
	 *
	 * @param array  $meta Request meta.
	 * @param string $key  Key.
	 * @return string
	 */
	private static function meta_scalar( $meta, $key ) {
		return isset( $meta[ $key ] ) && is_scalar( $meta[ $key ] ) ? (string) $meta[ $key ] : '';
	}

	/**
	 * The progress road: Requested, Approved, Received, then the outcome named
	 * after the resolution. Empty for a request that ended without one.
	 *
	 * The current step is the stage the request is at now, not the next one:
	 * a pending request is at Requested (the store is reviewing it), an
	 * approved one at Approved with Received still ahead (the parcel is on its
	 * way), a received one at Received, and one being paid out, waiting on a
	 * transfer or a payment, or under review at the outcome. A completed
	 * request has every step done.
	 *
	 * @param object $request Request row.
	 * @return array<int,array{key:string,label:string,state:string}> state is done, current or todo.
	 */
	public static function road( $request ) {
		$current = self::ROAD_STEP;

		if ( ! isset( $current[ $request->status ] ) ) {
			return array();
		}

		$finals = array(
			'refund'       => __( 'Refunded', 'boxback-returns-for-woocommerce' ),
			'store_credit' => __( 'Credit issued', 'boxback-returns-for-woocommerce' ),
			'exchange'     => __( 'Exchange placed', 'boxback-returns-for-woocommerce' ),
		);

		$steps = array(
			'requested' => __( 'Requested', 'boxback-returns-for-woocommerce' ),
			'approved'  => __( 'Approved', 'boxback-returns-for-woocommerce' ),
			'received'  => __( 'Received', 'boxback-returns-for-woocommerce' ),
			'resolved'  => isset( $finals[ $request->resolution ] ) ? $finals[ $request->resolution ] : $finals['refund'],
		);

		$done = $current[ $request->status ];
		$road = array();
		$i    = 0;

		foreach ( $steps as $key => $label ) {
			if ( $i < $done ) {
				$state = 'done';
			} elseif ( $i === $done ) {
				$state = 'current';
			} else {
				$state = 'todo';
			}

			$road[] = array(
				'key'   => $key,
				'label' => $label,
				'state' => $state,
			);

			++$i;
		}

		return $road;
	}

	/**
	 * One plain sentence on where the request stands.
	 *
	 * @param object        $request     Request row.
	 * @param WC_Order|null $replacement Exchange replacement order, if any.
	 * @return string
	 */
	public static function status_note( $request, $replacement = null ) {
		switch ( $request->status ) {
			case 'pending':
				return __( 'The store is reviewing your request.', 'boxback-returns-for-woocommerce' );
			case 'approved':
				return __( 'Your return is approved. Send the items back as described below.', 'boxback-returns-for-woocommerce' );
			case 'received':
				return __( 'The store has your items and is settling your return.', 'boxback-returns-for-woocommerce' );
			case 'paying':
				return __( 'Your return is being settled right now.', 'boxback-returns-for-woocommerce' );
			case 'needs_review':
				return __( 'The store is checking how your return was settled and will be in touch.', 'boxback-returns-for-woocommerce' );
			case 'awaiting_payout':
				return sprintf(
					/* translators: %d: number of business days */
					__( 'Your refund is recorded. The store will transfer it to you within %d business days.', 'boxback-returns-for-woocommerce' ),
					(int) returnos_setting( 'payout_days' )
				);
			case 'awaiting_payment':
				return __( 'Your replacement costs more than what you are sending back. Pay the difference to complete the exchange.', 'boxback-returns-for-woocommerce' );
			case 'completed':
				if ( 'store_credit' === $request->resolution ) {
					return __( 'Your store credit is ready to use.', 'boxback-returns-for-woocommerce' );
				}

				if ( 'exchange' === $request->resolution ) {
					return $replacement
						/* translators: %s: replacement order number */
						? sprintf( __( 'Your exchange is placed as order #%s.', 'boxback-returns-for-woocommerce' ), $replacement->get_order_number() )
						: __( 'Your exchange is placed.', 'boxback-returns-for-woocommerce' );
				}

				return __( 'Your refund has been issued.', 'boxback-returns-for-woocommerce' );
			case 'rejected':
				return __( 'The store was not able to accept this return.', 'boxback-returns-for-woocommerce' );
			case 'cancelled':
				return __( 'This return was cancelled.', 'boxback-returns-for-woocommerce' );
		}

		return '';
	}

	/**
	 * A line's name as WooCommerce stored it, escaped for HTML.
	 *
	 * The name is the product's or order item's own get_name(), so a variation
	 * reads "Linen Shirt - S", as in the admin. A block theme runs its whole
	 * page through wptexturize(), which would turn that " - " into an en dash
	 * on the shopper's side only. Each hyphen goes out as an entity, which
	 * wptexturize leaves alone and the browser shows as "-".
	 *
	 * @param string $name Product or order item name.
	 * @return string Escaped HTML.
	 */
	public static function item_name_html( $name ) {
		return str_replace( '-', '&#45;', esc_html( (string) $name ) );
	}

	/**
	 * What the shopper asked for, in words.
	 *
	 * @param string $resolution refund, store_credit or exchange.
	 * @return string
	 */
	public static function resolution_label( $resolution ) {
		$labels = array(
			'refund'       => __( 'Refund', 'boxback-returns-for-woocommerce' ),
			'store_credit' => __( 'Store credit', 'boxback-returns-for-woocommerce' ),
			'exchange'     => __( 'Exchange', 'boxback-returns-for-woocommerce' ),
		);

		return isset( $labels[ $resolution ] ) ? $labels[ $resolution ] : $labels['refund'];
	}

	/**
	 * The Cancel button, while the request can still be cancelled.
	 *
	 * @param object $request Request row.
	 * @param string $context 'page' or 'account': where to come back to.
	 * @return string HTML, or '' when it cannot be cancelled.
	 */
	public static function cancel_form( $request, $context = 'page' ) {
		if ( ! in_array( $request->status, self::CANCELLABLE, true ) || empty( $request->token ) ) {
			return '';
		}

		$context = 'account' === $context ? 'account' : 'page';
		$action  = 'account' === $context ? returnos_account_url() : self::url( $request );
		$confirm = __( 'Cancel this return? You can start a new one while the return window is open.', 'boxback-returns-for-woocommerce' );

		return sprintf(
			'<form method="post" class="returnos-cancel-form" action="%1$s" onsubmit="return window.confirm(%2$s);">'
			. '<input type="hidden" name="returnos_cancel" value="%3$s" />'
			. '<input type="hidden" name="returnos_cancel_nonce" value="%4$s" />'
			. '<input type="hidden" name="returnos_context" value="%5$s" />'
			. '<button type="submit" class="button wp-element-button returnos-cancel-form__button">%6$s</button>'
			. '</form>',
			esc_url( $action ),
			esc_attr( wp_json_encode( $confirm ) ),
			esc_attr( $request->token ),
			esc_attr( self::cancel_nonce( $request->token ) ),
			esc_attr( $context ),
			esc_html__( 'Cancel this return', 'boxback-returns-for-woocommerce' )
		);
	}

	/**
	 * The stored label a token opens: its absolute path inside the protected
	 * directory, a MIME type from the allowlist, and a safe download name.
	 *
	 * Only the stored basename is used, and the resolved path must sit inside
	 * the directory, so a tampered meta value cannot reach any other file.
	 *
	 * @param string $token Request token.
	 * @return array{path:string,mime:string,name:string}|null
	 */
	public static function resolve_label( $token ) {
		$request = self::find( $token );

		if ( ! $request || empty( $request->meta['label'] ) || ! is_array( $request->meta['label'] ) ) {
			return null;
		}

		$label = $request->meta['label'];
		$file  = isset( $label['file'] ) && is_string( $label['file'] ) ? $label['file'] : '';

		// A bare filename: no directory parts, no hidden files, nothing exotic.
		if ( '' === $file || basename( $file ) !== $file || ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $file ) ) {
			return null;
		}

		$ext = strtolower( pathinfo( $file, PATHINFO_EXTENSION ) );

		if ( ! isset( self::LABEL_MIMES[ $ext ] ) ) {
			return null;
		}

		$dir  = realpath( ReturnOS_Install::upload_dir() );
		$path = realpath( trailingslashit( ReturnOS_Install::upload_dir() ) . $file );

		if ( ! $dir || ! $path || 0 !== strpos( $path, trailingslashit( $dir ) ) || ! is_file( $path ) || ! is_readable( $path ) ) {
			return null;
		}

		// The stored type only when it agrees with the file's extension.
		$mime = isset( $label['mime'] ) && self::LABEL_MIMES[ $ext ] === $label['mime'] ? $label['mime'] : self::LABEL_MIMES[ $ext ];

		$name = isset( $label['name'] ) && is_string( $label['name'] ) ? sanitize_file_name( $label['name'] ) : '';

		if ( '' === $name || strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ) !== $ext ) {
			$name = 'return-label-' . sanitize_file_name( $request->rma_code ) . '.' . $ext;
		}

		return array(
			'path' => $path,
			'mime' => $mime,
			'name' => $name,
		);
	}

	/**
	 * Stream the label, or answer 404.
	 *
	 * @param string $token Request token.
	 */
	private static function serve_label( $token ) {
		$label = self::resolve_label( $token );

		nocache_headers();

		if ( ! $label ) {
			wp_die(
				esc_html__( 'This label is not available.', 'boxback-returns-for-woocommerce' ),
				esc_html__( 'Not found', 'boxback-returns-for-woocommerce' ),
				array( 'response' => 404 )
			);
		}

		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		header( 'Content-Type: ' . $label['mime'] );
		// An ASCII name for old clients, the real one (Hebrew included) for the rest.
		$ascii = preg_replace( '/[^A-Za-z0-9._-]/', '_', $label['name'] );

		header( 'Content-Disposition: attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode( $label['name'] ) );
		header( 'Content-Length: ' . (string) filesize( $label['path'] ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Referrer-Policy: same-origin' );
		header( 'X-Robots-Tag: noindex, nofollow' );

		readfile( $label['path'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Streaming a protected file to its owner.
		exit;
	}
}
