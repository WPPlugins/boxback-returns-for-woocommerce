<?php
/**
 * The public "Start a return" page: returns for customers without an account.
 *
 * Most WooCommerce orders are guest checkouts, and My Account is no use to a
 * shopper with no login. A guest proves they hold an order by receiving an email
 * at its billing address, never by typing two facts into a form that then shows
 * them the order: that would be an unauthenticated order lookup on the merchant's
 * own site, with no CAPTCHA behind it. An emailed link only ever reaches the
 * inbox the order already names.
 *
 * @package ReturnOS
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shortcode, emailed return links, and the guest half of the request form.
 */
class ReturnOS_Guest {

	/**
	 * How long an emailed return link works, in seconds.
	 */
	const LINK_TTL = 86400;

	/**
	 * What this request's form post came to, for the shortcode to show.
	 *
	 * The handlers run on template_redirect and the shortcode renders later in the
	 * same request, with no redirect in between. A guest has no WooCommerce
	 * session, so a notice added before a redirect would be lost, and a page cache
	 * would serve the redirect target from cache anyway.
	 *
	 * @var array{type:string,message:string}|null
	 */
	private static $outcome = null;

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_shortcode( ReturnOS_Install::SHORTCODE, array( __CLASS__, 'render' ) );
		add_action( 'template_redirect', array( __CLASS__, 'handle_link_request' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * The page's address, or '' when the merchant has removed it.
	 *
	 * @return string
	 */
	public static function page_url() {
		$page_id = (int) get_option( ReturnOS_Install::PAGE_OPTION );

		if ( ! $page_id || 'publish' !== get_post_status( $page_id ) ) {
			return '';
		}

		return (string) get_permalink( $page_id );
	}

	/**
	 * Record what the current form post came to.
	 *
	 * @param string $type    WooCommerce notice type: success, error or notice.
	 * @param string $message Text to show.
	 */
	public static function set_outcome( $type, $message ) {
		self::$outcome = array(
			'type'    => $type,
			'message' => $message,
		);
	}

	/**
	 * The signature on a return link.
	 *
	 * Covers the billing email, so changing the address on the order kills every
	 * link sent to the old one.
	 *
	 * @param int    $order_id Order ID.
	 * @param int    $expires  Unix time the link stops working.
	 * @param string $email    Billing email.
	 * @return string
	 */
	public static function signature( $order_id, $expires, $email ) {
		return hash_hmac( 'sha256', 'return:' . (int) $order_id . ':' . (int) $expires . ':' . strtolower( $email ), wp_salt( 'auth' ) );
	}

	/**
	 * A return link for one order, valid for LINK_TTL.
	 *
	 * @param WC_Order $order Order.
	 * @param int|null $now   Current time, for tests.
	 * @return string
	 */
	public static function link( WC_Order $order, $now = null ) {
		$expires = ( null === $now ? time() : (int) $now ) + self::LINK_TTL;

		return add_query_arg(
			array(
				'returnos_order'   => $order->get_id(),
				'returnos_expires' => $expires,
				'returnos_sig'     => self::signature( $order->get_id(), $expires, $order->get_billing_email() ),
			),
			self::page_url()
		);
	}

	/**
	 * The order a link's three values prove, or null.
	 *
	 * @param int      $order_id Order ID.
	 * @param int      $expires  Unix expiry from the link.
	 * @param string   $sig      Signature from the link.
	 * @param int|null $now      Current time, for tests.
	 * @return WC_Order|null
	 */
	public static function order_from_token( $order_id, $expires, $sig, $now = null ) {
		$now = null === $now ? time() : (int) $now;

		if ( ! $order_id || (int) $expires < $now || ! is_string( $sig ) || '' === $sig ) {
			return null;
		}

		$order = wc_get_order( (int) $order_id );

		if ( ! $order instanceof WC_Order ) {
			return null;
		}

		$expected = self::signature( $order->get_id(), $expires, $order->get_billing_email() );

		return hash_equals( $expected, $sig ) ? $order : null;
	}

	/**
	 * The order behind a submitted request form's hidden link fields, or null.
	 *
	 * @param int $order_id Posted order ID.
	 * @return WC_Order|null
	 */
	public static function posted_order( $order_id ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Called only from ReturnOS_Account::handle_submission() after wp_verify_nonce(); the HMAC signature checked below is the guest's credential.
		$expires = isset( $_POST['returnos_expires'] ) ? absint( wp_unslash( $_POST['returnos_expires'] ) ) : 0;
		$sig     = isset( $_POST['returnos_sig'] ) ? sanitize_text_field( wp_unslash( $_POST['returnos_sig'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		return self::order_from_token( $order_id, $expires, $sig );
	}

	/**
	 * Count one attempt against a key, and say whether it is over its limit.
	 *
	 * @param string $key   What is being limited, e.g. an IP or an order.
	 * @param int    $limit Attempts allowed per hour.
	 * @return bool True when this attempt is refused.
	 */
	public static function throttled( $key, $limit ) {
		// A transient counter whose hour restarts on every hit. Good enough
		// against a script hammering one form; use a real limiter if one ever lands.
		$name  = 'returnos_rl_' . md5( $key );
		$count = (int) get_transient( $name );

		if ( $count >= $limit ) {
			return true;
		}

		set_transient( $name, $count + 1, HOUR_IN_SECONDS );

		return false;
	}

	/**
	 * Keep the "Start a return" page out of page caches. It carries forms with
	 * a nonce (the link form, the withdrawal form, a link's return form), and
	 * a cached copy would hand every visitor a stale one.
	 */
	public static function no_cache() {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- The constant every page cache plugin checks.
		}

		if ( ! headers_sent() ) {
			nocache_headers();
		}
	}

	/**
	 * The message for a form whose nonce did not check out.
	 *
	 * @return string
	 */
	public static function expired_message() {
		return __( 'That form expired. Please send it again below.', 'boxback-returns-for-woocommerce' );
	}

	/**
	 * Handle "Email me a return link".
	 *
	 * The form's nonce is checked first; the page is never cached, so the nonce
	 * is always fresh. The rate limits below stop someone trying order numbers.
	 */
	public static function handle_link_request() {
		$page_id = (int) get_option( ReturnOS_Install::PAGE_OPTION );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only: whether this is a link's page, which is never cached.
		if ( isset( $_GET['returnos_order'] ) || ( $page_id && is_page( $page_id ) ) ) {
			self::no_cache();
		}

		if ( ! isset( $_POST['returnos_link_request'] ) ) {
			return;
		}

		$nonce = isset( $_POST['returnos_link_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['returnos_link_nonce'] ) ) : '';

		if ( ! wp_verify_nonce( $nonce, 'returnos_link_request' ) ) {
			self::set_outcome( 'error', self::expired_message() );
			return;
		}

		$number = isset( $_POST['returnos_number'] ) ? sanitize_text_field( wp_unslash( $_POST['returnos_number'] ) ) : '';
		$email  = isset( $_POST['returnos_email'] ) ? sanitize_email( wp_unslash( $_POST['returnos_email'] ) ) : '';

		if ( '' === $number || ! is_email( $email ) ) {
			self::set_outcome( 'error', __( 'Enter your order number and the email address you ordered with.', 'boxback-returns-for-woocommerce' ) );
			return;
		}

		if ( self::throttled( 'link-ip:' . WC_Geolocation::get_ip_address(), 5 ) ) {
			self::set_outcome( 'error', __( 'Too many attempts. Please try again in an hour.', 'boxback-returns-for-woocommerce' ) );
			return;
		}

		$order = ReturnOS_Orders::find( $number, $email );

		// Only a match sends anything, and the answer is the same either way, so the
		// form cannot be used to learn which orders exist.
		if ( $order && ! self::throttled( 'link-order:' . $order->get_id(), 3 ) ) {
			/**
			 * Fires when a guest has asked for a return link for their order.
			 *
			 * @param WC_Order $order Order.
			 * @param string   $link  Signed return link.
			 */
			do_action( 'returnos_return_link', $order, self::link( $order ) );
		}

		self::set_outcome( 'success', __( 'If that order is yours, we have emailed a link to the address on it. It works for 24 hours.', 'boxback-returns-for-woocommerce' ) );
	}

	/**
	 * Styles and script, on this page only.
	 */
	public static function enqueue() {
		$page_id = (int) get_option( ReturnOS_Install::PAGE_OPTION );

		if ( $page_id && is_page( $page_id ) ) {
			ReturnOS_Account::enqueue_assets();
		}
	}

	/**
	 * The shortcode.
	 *
	 * Wrapped in .returnos-ui, the class our styles are scoped to.
	 *
	 * @return string
	 */
	public static function render() {
		// The shortcode placed on some other page: load the assets late rather
		// than not at all.
		if ( ! wp_style_is( 'returnos', 'enqueued' ) ) {
			ReturnOS_Account::enqueue_assets();
		}

		// The shortcode placed on another page: that page carries nonced forms too.
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- The constant every page cache plugin checks.
		}

		if ( ! headers_sent() ) {
			nocache_headers();
		}

		ob_start();
		self::render_body();

		return '<div class="returnos-ui returnos-page">' . (string) ob_get_clean() . '</div>';
	}

	/**
	 * Pick the view: an outcome, a link's form, or the way in.
	 */
	private static function render_body() {
		// Errors the request form's own handler added during this request. No
		// session, no notices: a REST preview of the page, or a test.
		if ( WC()->session ) {
			wc_print_notices();
		}

		if ( self::$outcome ) {
			wc_print_notice( self::$outcome['message'], self::$outcome['type'] );

			if ( 'success' === self::$outcome['type'] ) {
				return;
			}
		}

		/**
		 * Lets another view take over the page, keyed by ?returnos=. The withdrawal
		 * form is one. Return true once rendered.
		 *
		 * @param bool   $rendered Whether a view has been rendered.
		 * @param string $view     The requested view.
		 */
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Chooses a view; changes nothing.
		$view = isset( $_GET['returnos'] ) ? sanitize_key( wp_unslash( $_GET['returnos'] ) ) : '';

		// A status page link carries only its token (see ReturnOS_Status).
		if ( '' === $view && isset( $_GET['returnos_status'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Chooses a view; the token is checked there.
			$view = 'status';
		}

		if ( '' !== $view && apply_filters( 'returnos_returns_page_view', false, $view ) ) {
			return;
		}

		if ( isset( $_GET['returnos_order'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The signature is the credential, checked below.
			self::render_link_view();
			return;
		} elseif ( is_user_logged_in() ) {
			printf(
				'<p>%s <a href="%s">%s</a></p>',
				esc_html__( 'Your orders and returns are on your account page.', 'boxback-returns-for-woocommerce' ),
				esc_url( wc_get_account_endpoint_url( ReturnOS_Account::ENDPOINT ) ),
				esc_html__( 'Go to your returns', 'boxback-returns-for-woocommerce' )
			);
		} else {
			self::render_request_form();
		}

		/**
		 * Fires below the page's main view. The withdrawal link is added here.
		 */
		do_action( 'returnos_returns_page_after' );
	}

	/**
	 * The form a guest's emailed link opens.
	 */
	private static function render_link_view() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The signature is the credential.
		$order_id = isset( $_GET['returnos_order'] ) ? absint( wp_unslash( $_GET['returnos_order'] ) ) : 0;
		$expires  = isset( $_GET['returnos_expires'] ) ? absint( wp_unslash( $_GET['returnos_expires'] ) ) : 0;
		$sig      = isset( $_GET['returnos_sig'] ) ? sanitize_text_field( wp_unslash( $_GET['returnos_sig'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$order = self::order_from_token( $order_id, $expires, $sig );

		if ( ! $order ) {
			wc_print_notice( __( 'This link has expired or is not valid. Ask for a new one below.', 'boxback-returns-for-woocommerce' ), 'notice' );
			self::render_request_form();
			return;
		}

		if ( ! ReturnOS_Account::is_order_eligible( $order ) ) {
			wc_print_notice( ReturnOS_Account::ineligible_reason( $order ), 'notice' );
			return;
		}

		returnos_get_template(
			'myaccount/form-request-return.php',
			array(
				'order'      => $order,
				'items'      => ReturnOS_Account::eligible_items( $order ),
				'reasons'    => (array) returnos_setting( 'reasons' ),
				'token'      => array(
					'returnos_expires' => $expires,
					'returnos_sig'     => $sig,
				),
				'cancel_url' => self::page_url(),
			)
		);
	}

	/**
	 * Order number and email, for a link by email.
	 */
	private static function render_request_form() {
		?>
		<form method="post" class="returnos-link-form">
			<?php wp_nonce_field( 'returnos_link_request', 'returnos_link_nonce' ); ?>
			<p><?php esc_html_e( 'Enter your order number and the email address you ordered with, and we will email you a link to choose what to send back.', 'boxback-returns-for-woocommerce' ); ?></p>
			<p class="form-row form-row-wide">
				<label for="returnos_number"><?php esc_html_e( 'Order number', 'boxback-returns-for-woocommerce' ); ?></label>
				<input type="text" class="input-text" name="returnos_number" id="returnos_number" required autocomplete="off" />
			</p>
			<p class="form-row form-row-wide">
				<label for="returnos_email"><?php esc_html_e( 'Email address', 'boxback-returns-for-woocommerce' ); ?></label>
				<input type="email" class="input-text" name="returnos_email" id="returnos_email" required autocomplete="email" />
			</p>
			<p>
				<button type="submit" class="button wp-element-button" name="returnos_link_request" value="1"><?php esc_html_e( 'Email me a return link', 'boxback-returns-for-woocommerce' ); ?></button>
			</p>
		</form>
		<?php
	}
}
