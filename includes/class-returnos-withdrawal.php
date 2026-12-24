<?php
/**
 * The EU withdrawal button (Directive 2023/2673, Article 11a of the Consumer
 * Rights Directive), mandatory since 19 June 2026.
 *
 * The law's shape, and this file's: a function labelled "Withdraw from contract
 * here", available without logging in for the whole withdrawal period; a form
 * where the consumer gives or confirms their name, the order and their email; a
 * "Confirm withdrawal" button; and an acknowledgement on a durable medium, with
 * the statement and when it was made, sent without delay. No reason, no photo,
 * no fee, no approval step: the request is created approved.
 *
 * @package ReturnOS
 */

defined( 'ABSPATH' ) || exit;

/**
 * The withdrawal setting, form, handler and links.
 */
class ReturnOS_Withdrawal {

	/**
	 * The returns page view that shows the form, as ?returnos=withdraw.
	 */
	const VIEW = 'withdraw';

	/**
	 * How long the button stays up for an order, at least, counted from the
	 * order date.
	 *
	 * The statutory period is 14 days from delivery, and the order does not know
	 * when that was. 30 covers the 14 days after any delivery that takes up to 16.
	 * The store's own return window wins when it is longer.
	 */
	const DAYS = 30;

	/**
	 * Whether this page already shows the link (or the withdrawal form), so
	 * the site-wide copy is not printed a second time.
	 *
	 * @var bool
	 */
	private static $shown = false;

	/**
	 * Template part areas already looked up, keyed by theme//slug.
	 *
	 * @var array<string,string>
	 */
	private static $areas = array();

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_filter( 'returnos_returns_page_view', array( __CLASS__, 'render_view' ), 10, 2 );
		add_action( 'returnos_returns_page_after', array( __CLASS__, 'page_link' ) );
		add_action( 'template_redirect', array( __CLASS__, 'handle' ) );
		add_action( 'woocommerce_email_after_order_table', array( __CLASS__, 'email_link' ), 20, 4 );
		add_action( 'woocommerce_order_details_after_order_table', array( __CLASS__, 'order_link' ), 20 );
		add_filter( 'render_block_core/template-part', array( __CLASS__, 'block_footer_link' ), 10, 2 );
		add_action( 'wp_footer', array( __CLASS__, 'footer_link' ) );
	}

	/**
	 * Whether the button is on.
	 *
	 * Until the merchant saves a choice, it is on for a store whose base country
	 * is in the EU, where the law applies, and off elsewhere. Worked out here
	 * rather than in the defaults: WooCommerce's country list does not exist yet
	 * when those are first read.
	 *
	 * Also off by default once the merchant has switched on WooCommerce's own
	 * withdrawal form: two buttons for one right only confuse the customer.
	 *
	 * @return bool
	 */
	public static function enabled() {
		$settings = get_option( 'returnos_settings', array() );

		if ( is_array( $settings ) && isset( $settings['withdrawal'] ) && in_array( $settings['withdrawal'], array( 'yes', 'no' ), true ) ) {
			return 'yes' === $settings['withdrawal'];
		}

		if ( self::core_enabled() ) {
			return false;
		}

		$countries = WC()->countries;

		return $countries && in_array( $countries->get_base_country(), $countries->get_european_union_countries(), true );
	}

	/**
	 * Whether WooCommerce's own withdrawal form is on (WooCommerce 11.1 and later).
	 *
	 * That form only emails the merchant: it records no request and refunds
	 * nothing. An older WooCommerce does not know the feature and answers false.
	 *
	 * @return bool
	 */
	public static function core_enabled() {
		return class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' )
			&& \Automattic\WooCommerce\Utilities\FeaturesUtil::feature_is_enabled( 'order_withdrawal' );
	}

	/**
	 * Where "Withdraw from contract here" leads, or '' when there is nowhere.
	 *
	 * @return string
	 */
	public static function url() {
		if ( ! self::enabled() ) {
			return '';
		}

		$page = ReturnOS_Guest::page_url();

		return '' === $page ? '' : add_query_arg( 'returnos', self::VIEW, $page );
	}

	/**
	 * Whether an order can still be withdrawn from.
	 *
	 * Before it ships as well as after: a consumer may withdraw before the goods
	 * arrive.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function is_open( WC_Order $order ) {
		if ( ! in_array( $order->get_status(), array( 'processing', 'completed' ), true ) ) {
			return false;
		}

		$window = (int) returnos_setting( 'window_days' );

		// An add-on may give this order a longer window, never a shorter one.
		if ( $window >= 1 ) {
			$order_window = ReturnOS_Account::window_days( $order );
			$window       = $order_window < 1 ? 0 : max( $window, $order_window );
		}

		// The store gives returns without a time limit, so withdrawals get one too.
		if ( $window < 1 ) {
			return true;
		}

		$placed = $order->get_date_created();

		return $placed && time() <= $placed->getTimestamp() + max( $window, self::DAYS ) * DAY_IN_SECONDS;
	}

	/**
	 * Every unit still withdrawable: product lines, less anything refunded or
	 * already on a request.
	 *
	 * The merchant's excluded categories do not apply. They are a return policy,
	 * and the statutory right does not follow a shop's final-sale list.
	 *
	 * @param WC_Order $order Order.
	 * @return array<int,array{item_id:int,qty:int,name:string,sku:string}>
	 */
	public static function items( WC_Order $order ) {
		$used  = ReturnOS_Refund::claimed( $order );
		$items = array();

		foreach ( $order->get_items() as $item_id => $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}

			$left = (int) $item->get_quantity() - ( isset( $used[ $item_id ] ) ? (int) $used[ $item_id ] : 0 );

			if ( $left < 1 ) {
				continue;
			}

			$items[] = array(
				'item_id' => (int) $item_id,
				'qty'     => $left,
				'name'    => $item->get_name(),
				'sku'     => $item->get_product() ? $item->get_product()->get_sku() : '',
			);
		}

		return $items;
	}

	/**
	 * Take a withdrawal statement.
	 *
	 * The form's nonce is checked first (the returns page is never cached, see
	 * ReturnOS_Guest::no_cache()). Rate limits stop abuse, including one per
	 * email address, since the IP a proxy reports can be forged and a known
	 * email is what someone guessing order numbers would hold still.
	 */
	public static function handle() {
		if ( ! isset( $_POST['returnos_withdraw'] ) ) {
			return;
		}

		if ( ! self::enabled() ) {
			return;
		}

		$nonce = isset( $_POST['returnos_withdraw_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['returnos_withdraw_nonce'] ) ) : '';

		if ( ! wp_verify_nonce( $nonce, 'returnos_withdraw' ) ) {
			ReturnOS_Guest::set_outcome( 'error', ReturnOS_Guest::expired_message() );
			return;
		}

		$name   = isset( $_POST['returnos_name'] ) ? sanitize_text_field( wp_unslash( $_POST['returnos_name'] ) ) : '';
		$number = isset( $_POST['returnos_number'] ) ? sanitize_text_field( wp_unslash( $_POST['returnos_number'] ) ) : '';
		$email  = isset( $_POST['returnos_email'] ) ? sanitize_email( wp_unslash( $_POST['returnos_email'] ) ) : '';

		if ( '' === $name || '' === $number || ! is_email( $email ) ) {
			ReturnOS_Guest::set_outcome( 'error', __( 'Enter your name, your order number and the email address you ordered with.', 'boxback-returns-for-woocommerce' ) );
			return;
		}

		if (
			ReturnOS_Guest::throttled( 'withdraw-ip:' . WC_Geolocation::get_ip_address(), 10 )
			|| ReturnOS_Guest::throttled( 'withdraw-email:' . strtolower( $email ), 5 )
		) {
			ReturnOS_Guest::set_outcome( 'error', __( 'Too many attempts. Please try again in an hour.', 'boxback-returns-for-woocommerce' ) );
			return;
		}

		$order = ReturnOS_Orders::find( $number, $email );

		// Said plainly, unlike the link form: the shopper has to know that their
		// withdrawal did not go through.
		if ( ! $order ) {
			ReturnOS_Guest::set_outcome( 'error', __( 'We could not find an order with that number and email address. Check both: the email is the one your order confirmation went to.', 'boxback-returns-for-woocommerce' ) );
			return;
		}

		if ( ! self::is_open( $order ) ) {
			ReturnOS_Guest::set_outcome( 'error', __( 'The withdrawal period for this order has ended. If you think that is wrong, contact the store directly.', 'boxback-returns-for-woocommerce' ) );
			return;
		}

		// Counted and filed under the order's lock, so a double submit cannot
		// withdraw the same units twice.
		if ( ! ReturnOS_Request::lock_order( $order->get_id() ) ) {
			ReturnOS_Guest::set_outcome( 'error', __( 'Another return for this order is being saved right now. Please try again in a moment.', 'boxback-returns-for-woocommerce' ) );
			return;
		}

		try {
			$items = self::items( $order );

			if ( ! $items ) {
				ReturnOS_Guest::set_outcome( 'error', __( 'Everything on this order has already been returned or refunded. If you think that is wrong, contact the store directly.', 'boxback-returns-for-woocommerce' ) );
				return;
			}

			$submitted  = time();
			$request_id = ReturnOS_Request::create(
				array(
					'order_id'       => $order->get_id(),
					'customer_email' => $order->get_billing_email(),
					'rma_code'       => ReturnOS_Request::next_rma_code( $order->get_id() ),
					'items'          => $items,
					'reason'         => __( 'Withdrawal', 'boxback-returns-for-woocommerce' ),
					'meta'           => array(
						'withdrawal' => array(
							'name'         => $name,
							'email'        => $email,
							'submitted_at' => gmdate( 'c', $submitted ),
						),
					),
				)
			);
		} finally {
			ReturnOS_Request::unlock_order( $order->get_id() );
		}

		if ( is_wp_error( $request_id ) ) {
			ReturnOS_Guest::set_outcome( 'error', $request_id->get_error_message() );
			return;
		}

		// A store cannot refuse a withdrawal inside the period, so there is nothing
		// to decide: straight to approved, where the refund is recorded.
		ReturnOS_Request::transition( $request_id, 'pending', 'approved' );
		ReturnOS_Events::add( $request_id, 'customer', 'withdrawal' );

		$request = ReturnOS_Request::get( $request_id );

		/** This action is documented in includes/class-returnos-account.php */
		do_action( 'returnos_request_created', $request, $order );

		ReturnOS_Guest::set_outcome(
			'success',
			sprintf(
				/* translators: 1: order number, 2: date and time */
				__( 'Your withdrawal from order #%1$s was received on %2$s. We have emailed a confirmation to the address on the order.', 'boxback-returns-for-woocommerce' ),
				$order->get_order_number(),
				wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $submitted )
			)
		);
	}

	/**
	 * The returns page's withdrawal view.
	 *
	 * @param bool   $rendered Whether another view already rendered.
	 * @param string $view     The requested view.
	 * @return bool
	 */
	public static function render_view( $rendered, $view ) {
		if ( $rendered || self::VIEW !== $view || ! self::enabled() ) {
			return $rendered;
		}

		// The form is on screen: a link to it at the foot would lead here.
		self::$shown = true;

		// After a failed attempt, what they typed; before one, what we know.
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Read-only: what was typed, echoed back escaped after a refused post; handle() checked the nonce before anything was saved.
		$customer = is_user_logged_in() && WC()->customer ? WC()->customer : null;
		$name     = isset( $_POST['returnos_name'] ) ? sanitize_text_field( wp_unslash( $_POST['returnos_name'] ) ) : ( $customer ? trim( $customer->get_billing_first_name() . ' ' . $customer->get_billing_last_name() ) : '' );
		$number   = isset( $_POST['returnos_number'] ) ? sanitize_text_field( wp_unslash( $_POST['returnos_number'] ) ) : '';
		$email    = isset( $_POST['returnos_email'] ) ? sanitize_email( wp_unslash( $_POST['returnos_email'] ) ) : ( $customer ? $customer->get_billing_email() : '' );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		?>
		<form method="post" class="returnos-withdraw-form">
			<?php wp_nonce_field( 'returnos_withdraw', 'returnos_withdraw_nonce' ); ?>
			<p><?php esc_html_e( 'You can withdraw from an online purchase within 14 days of receiving it, without giving a reason. Tell us who you are and which order, and we will email you a confirmation.', 'boxback-returns-for-woocommerce' ); ?></p>
			<p class="form-row form-row-wide">
				<label for="returnos_name"><?php esc_html_e( 'Your name', 'boxback-returns-for-woocommerce' ); ?></label>
				<input type="text" class="input-text" name="returnos_name" id="returnos_name" value="<?php echo esc_attr( $name ); ?>" required autocomplete="name" />
			</p>
			<p class="form-row form-row-wide">
				<label for="returnos_withdraw_number"><?php esc_html_e( 'Order number', 'boxback-returns-for-woocommerce' ); ?></label>
				<input type="text" class="input-text" name="returnos_number" id="returnos_withdraw_number" value="<?php echo esc_attr( $number ); ?>" required autocomplete="off" />
			</p>
			<p class="form-row form-row-wide">
				<label for="returnos_withdraw_email"><?php esc_html_e( 'Email address', 'boxback-returns-for-woocommerce' ); ?></label>
				<input type="email" class="input-text" name="returnos_email" id="returnos_withdraw_email" value="<?php echo esc_attr( $email ); ?>" required autocomplete="email" />
			</p>
			<p>
				<button type="submit" class="button wp-element-button" name="returnos_withdraw" value="1"><?php esc_html_e( 'Confirm withdrawal', 'boxback-returns-for-woocommerce' ); ?></button>
			</p>
		</form>
		<?php

		return true;
	}

	/**
	 * The link, printed as a paragraph.
	 *
	 * @param string $placement Extra class for placement-specific styling.
	 */
	private static function print_link( $placement ) {
		printf(
			'<p class="returnos-withdraw-link %s"><a href="%s">%s</a></p>',
			esc_attr( $placement ),
			esc_url( self::url() ),
			esc_html__( 'Withdraw from contract here', 'boxback-returns-for-woocommerce' )
		);
	}

	/**
	 * Under the returns page's main view.
	 */
	public static function page_link() {
		if ( '' !== self::url() ) {
			self::print_link( 'returnos-withdraw-link--page' );
			self::$shown = true;
		}
	}

	/**
	 * In the processing and completed order emails, while the order is open.
	 *
	 * @param WC_Order $order         Order.
	 * @param bool     $sent_to_admin Whether this copy goes to the shop.
	 * @param bool     $plain_text    Whether the email is plain text.
	 * @param WC_Email $email         Email being sent.
	 */
	public static function email_link( $order, $sent_to_admin = false, $plain_text = false, $email = null ) {
		if ( $sent_to_admin || ! $email || ! in_array( $email->id, array( 'customer_processing_order', 'customer_completed_order' ), true ) ) {
			return;
		}

		if ( ! $order instanceof WC_Order || '' === self::url() || ! self::is_open( $order ) ) {
			return;
		}

		if ( $plain_text ) {
			echo "\n" . esc_html__( 'Withdraw from contract here:', 'boxback-returns-for-woocommerce' ) . ' ' . esc_url( self::url() ) . "\n";
			return;
		}

		printf(
			'<p style="margin:16px 0"><a href="%s">%s</a></p>',
			esc_url( self::url() ),
			esc_html__( 'Withdraw from contract here', 'boxback-returns-for-woocommerce' )
		);
	}

	/**
	 * Below the order on the order-received page and My Account's view-order.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function order_link( $order ) {
		if ( $order instanceof WC_Order && '' !== self::url() && self::is_open( $order ) ) {
			self::print_link( 'returnos-withdraw-link--order' );
			self::$shown = true;
		}
	}

	/**
	 * Whether the site-wide link should be printed on this page.
	 *
	 * Not when the page already shows it (the returns page) or the form itself,
	 * nor when the button is off or the filter says the site's own footer menu
	 * carries it.
	 *
	 * @return bool
	 */
	private static function wants_footer_link() {
		/**
		 * Whether to print the withdrawal link at the foot of every page. Turn it
		 * off once the link is in the site's own footer menu.
		 *
		 * @param bool $show Default true.
		 */
		return ! self::$shown && '' !== self::url() && apply_filters( 'returnos_withdrawal_footer_link', true );
	}

	/**
	 * The site-wide link's markup.
	 *
	 * Styled inline: the stylesheet loads only on our own pages. Inside a block
	 * footer it takes the theme's small type and closes the footer; at the end of
	 * a classic page it gets room on both sides.
	 *
	 * @param bool $in_block_footer Whether it goes inside a block theme's footer.
	 * @return string
	 */
	private static function footer_link_html( $in_block_footer = false ) {
		return sprintf(
			'<p class="returnos-withdraw-link returnos-withdraw-link--footer" style="%s"><a href="%s">%s</a></p>',
			$in_block_footer
				? 'text-align:center;margin:0;padding-block:0 1.5em;font-size:var(--wp--preset--font-size--small,0.875em)'
				: 'text-align:center;margin:0;padding-block:1em;font-size:0.875em',
			esc_url( self::url() ),
			esc_html__( 'Withdraw from contract here', 'boxback-returns-for-woocommerce' )
		);
	}

	/**
	 * In a block theme, inside the footer template part, so the link sits in
	 * the site's footer rather than below it.
	 *
	 * Only a part whose registered area is the footer counts: a theme may wrap
	 * other parts (post meta in a query loop, say) in a footer tag too. When
	 * the area cannot be told, the part is left alone and wp_footer prints the
	 * link at the end of the page instead.
	 *
	 * @param string $content Rendered template part.
	 * @param array  $block   Parsed block.
	 * @return string
	 */
	public static function block_footer_link( $content, $block ) {
		$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();

		// The wrapper's closing tag, whatever the theme named it.
		if ( ! self::is_footer_part( $attrs ) || ! preg_match( '#</[a-z][a-z0-9-]*>\s*$#i', (string) $content, $close, PREG_OFFSET_CAPTURE ) || ! self::wants_footer_link() ) {
			return $content;
		}

		self::$shown = true;

		$at = $close[0][1];

		return substr( $content, 0, $at ) . self::footer_link_html( true ) . substr( $content, $at );
	}

	/**
	 * Whether a template part block is the site footer, by its registered area.
	 *
	 * The area is read from the stored or theme template part, once per slug.
	 * A part with no slug (one made in place) carries its area as an attribute.
	 *
	 * @param array $attrs Template part block attributes.
	 * @return bool
	 */
	private static function is_footer_part( $attrs ) {
		$slug = isset( $attrs['slug'] ) && is_string( $attrs['slug'] ) ? $attrs['slug'] : '';

		if ( '' === $slug ) {
			return isset( $attrs['area'] ) && WP_TEMPLATE_PART_AREA_FOOTER === $attrs['area'];
		}

		$theme = isset( $attrs['theme'] ) && is_string( $attrs['theme'] ) && '' !== $attrs['theme'] ? $attrs['theme'] : get_stylesheet();
		$id    = $theme . '//' . $slug;

		if ( ! array_key_exists( $id, self::$areas ) ) {
			$part               = function_exists( 'get_block_template' ) ? get_block_template( $id, 'wp_template_part' ) : null;
			self::$areas[ $id ] = $part && isset( $part->area ) ? (string) $part->area : '';
		}

		return WP_TEMPLATE_PART_AREA_FOOTER === self::$areas[ $id ];
	}

	/**
	 * On every page, which is what "prominently displayed and easily accessible
	 * throughout the withdrawal period" asks for.
	 *
	 * A classic theme has no footer block to join, so the link goes at the very
	 * end of the page. A block theme already has it in its footer part.
	 */
	public static function footer_link() {
		if ( ! self::wants_footer_link() ) {
			return;
		}

		self::$shown = true;

		echo self::footer_link_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in footer_link_html().
	}
}
