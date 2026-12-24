<?php
/**
 * The merchant's side: the returns queue under WooCommerce.
 *
 * Deliberately a WP_List_Table and plain forms. Every action here is behind a
 * capability check and a nonce, and every value is escaped on the way out.
 *
 * @package ReturnOS
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin screens and request actions.
 */
class ReturnOS_Admin {

	/**
	 * Menu slug.
	 */
	const PAGE = 'returnos-requests';

	/**
	 * Capability required for everything in here.
	 */
	const CAP = 'manage_returnos';

	/**
	 * Largest return label the merchant can upload.
	 */
	const LABEL_MAX_BYTES = 4194304;

	/**
	 * Where "Get Pro" leads: the pricing page.
	 */
	const PRICING_URL = 'https://tryboxback.com/pricing';

	/**
	 * What Boxback Pro adds, on the site.
	 */
	const PRO_URL = 'https://tryboxback.com/pro';

	/**
	 * The hidden field the settings form posts last, to tell a whole post from
	 * one PHP cut at max_input_vars.
	 */
	const FORM_COMPLETE = 'returnos_form_complete';

	/**
	 * Say once, on the settings screen, that a cut-short save kept everything.
	 */
	public static function report_cut_short() {
		static $done = false;

		if ( $done ) {
			return;
		}

		$done = true;
		add_settings_error(
			'returnos_settings',
			'returnos_cut_short',
			__( 'Nothing was saved: the server cut the form short (PHP max_input_vars is too low for this many fields). Ask your host to raise max_input_vars, then save again.', 'boxback-returns-for-woocommerce' )
		);
	}

	/**
	 * Whether this request is the settings form, saved through options.php,
	 * with its end cut off (PHP drops inputs past max_input_vars without a
	 * word). Then every option in the form keeps what is stored: a missing
	 * checkbox would otherwise save as off. Boxback Pro reads this too.
	 *
	 * @return bool
	 */
	public static function settings_post_cut_short() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Read-only: decides whether to keep the stored settings. On an options.php save, options.php has already checked the group's nonce and capability.
		if ( ! isset( $_POST['option_page'] ) || 'returnos_settings_group' !== sanitize_text_field( wp_unslash( $_POST['option_page'] ) ) ) {
			return false;
		}

		return ! isset( $_POST[ self::FORM_COMPLETE ] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/**
	 * Label types, by what the file's own bytes say: mime => stored extension.
	 *
	 * @var array<string,string>
	 */
	const LABEL_TYPES = array(
		'application/pdf' => 'pdf',
		'image/png'       => 'png',
		'image/jpeg'      => 'jpg',
		'image/webp'      => 'webp',
	);

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		// options.php demands manage_options unless told otherwise, which a shop
		// manager does not have: they could open Settings, and every save failed.
		add_filter( 'option_page_capability_returnos_settings_group', array( __CLASS__, 'settings_capability' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'admin_notices', array( __CLASS__, 'permalink_notice' ) );

		add_action( 'admin_post_returnos_approve', array( __CLASS__, 'handle_approve' ) );
		add_action( 'admin_post_returnos_pay', array( __CLASS__, 'handle_pay' ) );
		add_action( 'admin_post_returnos_reject', array( __CLASS__, 'handle_reject' ) );
		add_action( 'admin_post_returnos_mark_paid', array( __CLASS__, 'handle_mark_paid' ) );
		add_action( 'admin_post_returnos_mark_received', array( __CLASS__, 'handle_mark_received' ) );
		add_action( 'admin_post_returnos_resolve_review', array( __CLASS__, 'handle_resolve_review' ) );
		add_action( 'admin_post_returnos_acknowledge_outside', array( __CLASS__, 'handle_acknowledge_outside' ) );
		add_action( 'admin_post_returnos_cancel', array( __CLASS__, 'handle_cancel' ) );
		add_action( 'admin_post_returnos_upload_label', array( __CLASS__, 'handle_upload_label' ) );
		add_action( 'admin_post_returnos_download_label', array( __CLASS__, 'handle_download_label' ) );
		add_action( 'admin_post_returnos_photo', array( __CLASS__, 'handle_photo' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( RETURNOS_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Add the Returns submenu under WooCommerce.
	 *
	 * @return string|false The page hook, or false when the user lacks the capability.
	 */
	public static function menu() {
		$pending = ReturnOS_Request::count( array( 'status' => 'pending' ) );
		$title   = __( 'Returns', 'boxback-returns-for-woocommerce' );

		if ( $pending ) {
			$title .= sprintf( ' <span class="update-plugins count-%1$d"><span class="processing-count">%1$d</span></span>', (int) $pending );
		}

		return add_submenu_page(
			'woocommerce',
			__( 'Returns', 'boxback-returns-for-woocommerce' ),
			$title,
			self::CAP,
			self::PAGE,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Admin styles and script, only on our own screen.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public static function enqueue( $hook ) {
		if ( false === strpos( $hook, self::PAGE ) ) {
			return;
		}

		wp_enqueue_style( 'returnos-tokens', RETURNOS_URL . 'assets/tokens.css', array(), RETURNOS_VERSION );
		wp_enqueue_style( 'returnos-admin', RETURNOS_URL . 'assets/admin.css', array( 'returnos-tokens' ), RETURNOS_VERSION );
		wp_enqueue_script(
			'returnos-admin',
			RETURNOS_URL . 'assets/admin.js',
			array(),
			RETURNOS_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/**
	 * Warn when plain permalinks have silently broken the customer's Returns
	 * page: on the plugin's own screens, Plugins and the Dashboard only. It
	 * goes away by itself once permalinks are fixed.
	 */
	public static function permalink_notice() {
		if ( ! current_user_can( self::CAP ) || get_option( 'permalink_structure' ) || ! returnos_is_notice_screen() ) {
			return;
		}

		echo '<div class="notice notice-error"><p>';
		printf(
			/* translators: %s: link to the Permalinks settings screen */
			wp_kses_post( __( 'Boxback needs pretty permalinks — with the Plain setting, the Returns page on My Account will not load. %s', 'boxback-returns-for-woocommerce' ) ),
			'<a href="' . esc_url( admin_url( 'options-permalink.php' ) ) . '">' . esc_html__( 'Change permalinks', 'boxback-returns-for-woocommerce' ) . '</a>'
		);
		echo '</p></div>';
	}

	/**
	 * Admin URL for one request.
	 *
	 * @param int $request_id Request ID.
	 * @return string
	 */
	public static function request_url( $request_id ) {
		return returnos_admin_request_url( $request_id );
	}

	/**
	 * URL of a tab on the returns screen.
	 *
	 * @param string $tab Tab slug.
	 * @return string
	 */
	public static function tab_url( $tab = '' ) {
		$args = array( 'page' => self::PAGE );

		if ( $tab ) {
			$args['tab'] = $tab;
		}

		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Render whichever screen was asked for.
	 */
	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to manage returns.', 'boxback-returns-for-woocommerce' ) );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only navigation.
		$request_id = isset( $_GET['request'] ) ? absint( wp_unslash( $_GET['request'] ) ) : 0;
		$tab        = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'requests';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		// Pro's tabs exist only while Boxback Pro is installed and active.
		if ( in_array( $tab, array( 'pro', 'revenue' ), true ) && ! self::pro_active() ) {
			$tab = 'requests';
		}

		$on_queue = ! $request_id && ! in_array( $tab, array( 'settings', 'status', 'pro', 'revenue' ), true );

		echo '<div class="wrap returnos-wrap">';
		self::render_header( $request_id ? 'requests' : $tab, $on_queue );

		if ( $request_id ) {
			self::render_request( $request_id );
		} elseif ( 'revenue' === $tab ) {
			self::render_revenue();
		} elseif ( 'settings' === $tab ) {
			self::render_settings();
		} elseif ( 'status' === $tab ) {
			self::render_status();
		} elseif ( 'pro' === $tab ) {
			self::render_pro();
		} else {
			self::render_queue();
		}

		echo '</div>';
	}

	/**
	 * The header bar: title, pending count, tabs and, on the queue, room for
	 * an add-on's buttons.
	 *
	 * @param string $current  Active tab slug.
	 * @param bool   $on_queue Whether the queue is showing.
	 */
	private static function render_header( $current, $on_queue ) {
		$pending = ReturnOS_Request::count( array( 'status' => 'pending' ) );

		echo '<div class="returnos-header">';
		echo '<h1 class="returnos-header__title">' . esc_html__( 'Returns', 'boxback-returns-for-woocommerce' );

		if ( $pending ) {
			printf(
				' <a class="returnos-count" href="%s">%s</a>',
				esc_url( add_query_arg( 'status', 'pending', self::tab_url() ) ),
				esc_html(
					sprintf(
						/* translators: %s: number of return requests waiting for a decision */
						_n( '%s pending', '%s pending', $pending, 'boxback-returns-for-woocommerce' ),
						number_format_i18n( $pending )
					)
				)
			);
		}

		echo '</h1>';

		self::render_tabs( $current );

		if ( $on_queue ) {
			// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only filter, handed to the header buttons.
			$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
			$search = isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : '';
			// phpcs:enable WordPress.Security.NonceVerification.Recommended

			ob_start();

			/**
			 * Buttons above the queue, such as an add-on's export.
			 *
			 * @param string $status The queue's status filter, or ''.
			 * @param string $search The queue's search text, or ''.
			 */
			do_action( 'returnos_admin_header_actions', $status, $search );
			$actions = (string) ob_get_clean();

			// Boxback Pro is active but drew no export (no license yet, or an
			// older Pro): show where its export goes. Without Pro, nothing.
			if ( '' === trim( $actions ) && self::pro_active() ) {
				$unlock  = self::pro_unlock( 'export' );
				$actions = sprintf(
					'<a class="button returnos-pro-teaser" href="%1$s"%2$s><span class="dashicons dashicons-lock" aria-hidden="true"></span>%3$s %4$s<span class="screen-reader-text"> %5$s</span></a>',
					esc_url( $unlock['url'] ),
					$unlock['external'] ? ' target="_blank" rel="noopener noreferrer"' : '',
					esc_html__( 'Export CSV', 'boxback-returns-for-woocommerce' ),
					self::pro_badge(),
					esc_html(
						sprintf(
							/* translators: %s: what the button does, such as Get Pro. */
							__( '(needs Boxback Pro: %s)', 'boxback-returns-for-woocommerce' ),
							$unlock['label']
						)
					)
				);
			}

			if ( '' !== trim( $actions ) ) {
				echo '<div class="returnos-header__actions">' . $actions . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each button escapes its own markup.
			}
		}

		echo '</div>';

		// wp-admin moves notices to just after this line, below the header bar.
		echo '<hr class="wp-header-end" />';
	}

	/**
	 * The tab strip, drawn as a segmented control.
	 *
	 * @param string $current Active tab slug.
	 */
	private static function render_tabs( $current ) {
		$tabs = array(
			'requests' => __( 'Requests', 'boxback-returns-for-woocommerce' ),
			'revenue'  => __( 'Revenue kept', 'boxback-returns-for-woocommerce' ),
			'settings' => __( 'Settings', 'boxback-returns-for-woocommerce' ),
			'status'   => __( 'Status', 'boxback-returns-for-woocommerce' ),
			'pro'      => __( 'Pro', 'boxback-returns-for-woocommerce' ),
		);

		// Revenue kept and the Pro tab are Boxback Pro's: without it, they do not exist.
		if ( ! self::pro_active() ) {
			unset( $tabs['revenue'], $tabs['pro'] );
		}

		echo '<nav class="returnos-tabs" aria-label="' . esc_attr__( 'Returns', 'boxback-returns-for-woocommerce' ) . '">';

		foreach ( $tabs as $slug => $label ) {
			printf(
				'<a href="%s" class="returnos-tabs__tab%s"%s>%s%s</a>',
				esc_url( self::tab_url( 'requests' === $slug ? '' : $slug ) ),
				$current === $slug ? ' is-active' : '',
				$current === $slug ? ' aria-current="page"' : '',
				esc_html( $label ),
				'revenue' === $slug && ! has_action( 'returnos_pro_section_revenue' ) ? ' ' . self::pro_badge() : '' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup, escaped inside.
			);
		}

		echo '</nav>';
	}

	/**
	 * The request queue.
	 */
	private static function render_queue() {
		require_once RETURNOS_PATH . 'includes/class-returnos-list-table.php';

		$table = new ReturnOS_List_Table();
		$table->prepare_items();

		if ( class_exists( 'ReturnOS_Setup' ) ) {
			ReturnOS_Setup::render_card();
		}

		self::render_figures();

		echo '<form method="get" class="returnos-queue">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '" />';
		echo '<div class="returnos-queue__toolbar">';
		$table->views();
		$table->search_box( __( 'Search returns', 'boxback-returns-for-woocommerce' ), 'returnos' );
		echo '</div>';
		$table->display();
		echo '</form>';
	}

	/**
	 * The figures row above the queue.
	 */
	private static function render_figures() {
		$figures  = ReturnOS_Figures::figures();
		$currency = array( 'currency' => get_woocommerce_currency() );
		$cards    = array(
			array(
				'label' => __( 'Payouts owed', 'boxback-returns-for-woocommerce' ),
				'value' => wc_price( $figures['owed'], $currency ),
				'note'  => sprintf(
					/* translators: %d: number of requests */
					_n( '%d request to pay by hand', '%d requests to pay by hand', $figures['owed_count'], 'boxback-returns-for-woocommerce' ),
					$figures['owed_count']
				),
				'url'   => add_query_arg( 'status', 'awaiting_payout', self::tab_url() ),
				'alert' => $figures['owed_count'] > 0 ? 'warning' : '',
			),
			array(
				'label' => __( 'Needs review', 'boxback-returns-for-woocommerce' ),
				'value' => esc_html( number_format_i18n( $figures['needs_review'] ) ),
				'note'  => __( 'Payouts with an unknown outcome', 'boxback-returns-for-woocommerce' ),
				'url'   => add_query_arg( 'status', 'needs_review', self::tab_url() ),
				'alert' => $figures['needs_review'] > 0 ? 'danger' : '',
			),
			array(
				'label' => __( 'Refunded, last 30 days', 'boxback-returns-for-woocommerce' ),
				'value' => wc_price( $figures['refunded_30'], $currency ),
				'note'  => '',
				'url'   => '',
				'alert' => '',
			),
			array(
				'label' => __( 'Store credit, last 30 days', 'boxback-returns-for-woocommerce' ),
				'value' => wc_price( $figures['credited_30'], $currency ),
				'note'  => '',
				'url'   => '',
				'alert' => '',
			),
		);

		echo '<div class="returnos-figures">';

		foreach ( $cards as $card ) {
			echo '<div class="returnos-figure' . ( $card['alert'] ? ' returnos-figure--alert returnos-figure--' . esc_attr( $card['alert'] ) : '' ) . '">';
			echo '<span class="returnos-figure__label">' . esc_html( $card['label'] ) . '</span>';
			echo '<strong class="returnos-figure__value">' . wp_kses_post( $card['value'] ) . '</strong>';

			if ( $card['note'] ) {
				if ( $card['url'] ) {
					echo '<a class="returnos-figure__note" href="' . esc_url( $card['url'] ) . '">' . esc_html( $card['note'] ) . '</a>';
				} else {
					echo '<span class="returnos-figure__note">' . esc_html( $card['note'] ) . '</span>';
				}
			}

			echo '</div>';
		}

		echo '</div>';
	}

	/**
	 * One request, with the decision form.
	 *
	 * @param int $request_id Request ID.
	 */
	private static function render_request( $request_id ) {
		$request = ReturnOS_Request::get( $request_id );

		if ( ! $request ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'That request no longer exists.', 'boxback-returns-for-woocommerce' ) . '</p></div>';
			return;
		}

		// Always read the order fresh before showing money.
		$order = wc_get_order( $request->order_id );

		if ( ! $order ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'The order behind this request has been deleted.', 'boxback-returns-for-woocommerce' ) . '</p></div>';
			return;
		}

		// The same quote pay() makes, capped at what the order can still refund.
		$calc = ReturnOS_Payout::quote( $request, $order, false );
		$ship = ReturnOS_Payout::quote( $request, $order, true );

		// The guard only matters while money can still move.
		$outside = in_array( $request->status, array( 'pending', 'approved', 'received' ), true )
			? ReturnOS_Payout::outside_refund( $request, $order )
			: null;

		$replacement = null;

		if ( 'exchange' === $request->resolution && '' !== (string) $request->payout_ref ) {
			$replacement = wc_get_order( absint( $request->payout_ref ) );
		}

		returnos_get_template(
			'admin/request.php',
			array(
				'request'       => $request,
				'order'         => $order,
				'calc'          => $calc,
				// What ticking shipping adds. Under a cap that is less than the
				// shipping line, or nothing (then there is no box to tick).
				'shipping'      => isset( $ship['capped'] ) ? wc_format_decimal( max( 0, (float) $ship['amount'] - (float) $calc['amount'] ), wc_get_price_decimals() ) : $ship['shipping'],
				'ship_total'    => $ship['amount'],
				'existing'      => ReturnOS_Refund::find_existing( $order, $request->id ),
				'api_capable'   => ReturnOS_Refund::gateway_supports_refunds( $order ),
				'gateway'       => ReturnOS_Refund::gateway_title( $order ),
				'outside'       => $outside ? $outside : array(),
				'events'        => ReturnOS_Events::for_request( $request->id ),
				'label_url'     => '' !== self::label_path( $request ) ? self::label_download_url( $request->id ) : '',
				'replacement'   => $replacement instanceof WC_Order ? $replacement : null,
				'handler_ready' => null !== ReturnOS_Payout::handler( $request->resolution ),
				'capped'        => isset( $calc['capped'] ) ? $calc['capped'] : '',
				'most_shipping' => ReturnOS_Payout::most( $request->resolution, $ship, $request ),
				// An add-on's proposed amount (a restocking fee kept back), or null.
				'default_pay'   => ReturnOS_Payout::default_amount( $request, $calc ),
				'default_ship'  => ReturnOS_Payout::default_amount( $request, $ship ),
			)
		);
	}

	/**
	 * The settings form.
	 */
	private static function render_settings() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only flag set by options.php's redirect.
		if ( isset( $_GET['settings-updated'] ) ) {
			$errors = get_settings_errors( 'returnos_settings' );

			if ( $errors ) {
				foreach ( $errors as $error ) {
					echo '<div class="notice notice-error"><p>' . esc_html( $error['message'] ) . '</p></div>';
				}
			} else {
				echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved.', 'boxback-returns-for-woocommerce' ) . '</p></div>';
			}
		}

		if ( class_exists( 'ReturnOS_Setup' ) ) {
			printf(
				'<p class="returnos-settings__setup"><a href="%s">%s</a></p>',
				esc_url( ReturnOS_Setup::url() ),
				esc_html__( 'Run the guided setup again', 'boxback-returns-for-woocommerce' )
			);
		}

		echo '<div class="returnos-settings-layout">';
		self::render_settings_nav();
		echo '<form method="post" action="options.php" class="returnos-settings" data-returnos-watch>';
		settings_fields( 'returnos_settings_group' );
		self::render_settings_sections();
		// Last field before the button: if PHP's max_input_vars cut the post
		// short, this is missing and the save keeps what is stored.
		echo '<input type="hidden" name="' . esc_attr( self::FORM_COMPLETE ) . '" value="1" />';
		echo '<div class="returnos-savebar">';
		echo '<p class="returnos-savebar__status" data-returnos-dirty-text="' . esc_attr__( 'You have unsaved changes', 'boxback-returns-for-woocommerce' ) . '" aria-live="polite"></p>';
		submit_button( __( 'Save changes', 'boxback-returns-for-woocommerce' ), 'primary', 'submit', false );
		echo '</div>';
		echo '</form>';
		echo '</div>';

		if ( ! self::pro_active() ) {
			self::render_about_pro();
		}
	}

	/**
	 * The one card about Boxback Pro, under Settings, while Pro is not
	 * installed. One sentence and one link: nothing in the free plugin is
	 * locked, Pro is a separate plugin.
	 */
	private static function render_about_pro() {
		echo '<aside class="returnos-card returnos-about-pro" aria-labelledby="returnos-about-pro-title">';
		echo '<h2 class="returnos-card__title" id="returnos-about-pro-title">' . esc_html__( 'About Boxback Pro', 'boxback-returns-for-woocommerce' ) . '</h2>';
		printf(
			'<p>%s <a href="%s" target="_blank" rel="noopener noreferrer">%s<span class="screen-reader-text"> %s</span></a></p>',
			esc_html__( 'A separate add-on with exchanges, bonus store credit, auto-approve rules, return windows by category, a Revenue kept report and CSV export.', 'boxback-returns-for-woocommerce' ),
			esc_url( self::site_link( self::PRO_URL, 'settings' ) ),
			esc_html__( 'Learn more', 'boxback-returns-for-woocommerce' ),
			esc_html__( '(opens in a new tab)', 'boxback-returns-for-woocommerce' )
		);
		echo '</aside>';
	}

	/**
	 * Whether Boxback Pro, the separate add-on, is installed and active.
	 *
	 * Without it the free plugin shows nothing of Pro's: no tabs, no cards, no
	 * buttons, only one "About Boxback Pro" card under Settings and the
	 * plugin row's link.
	 *
	 * @return bool
	 */
	public static function pro_active() {
		/**
		 * Whether Boxback Pro is active. True when it has defined its version.
		 *
		 * @param bool $active Whether Boxback Pro is active.
		 */
		return (bool) apply_filters( 'returnos_pro_active', defined( 'RETURNOS_PRO_VERSION' ) );
	}

	/**
	 * The settings cards, in order. A card with a `pro` key is Boxback Pro's:
	 * Pro draws it through `returnos_pro_section_{pro}`. With Pro active but
	 * not drawing (no license yet), it shows where Pro's settings go. Without
	 * Pro the card does not exist.
	 *
	 * @return array<string,array{title:string,anchor:string,pro:string}>
	 */
	private static function settings_sections() {
		$sections = array(
			'returnos_policy'       => array(
				'title'  => __( 'Return policy', 'boxback-returns-for-woocommerce' ),
				'anchor' => 'returnos-policy',
				'pro'    => '',
			),
			'returnos_handling'     => array(
				'title'  => __( 'Handling returns', 'boxback-returns-for-woocommerce' ),
				'anchor' => 'returnos-handling',
				'pro'    => '',
			),
			'returnos_pro_rules'    => array(
				'title'  => __( 'Smart auto-approve rules', 'boxback-returns-for-woocommerce' ),
				'anchor' => 'returnos-rules',
				'pro'    => 'rules',
			),
			'returnos_choices'      => array(
				'title'  => __( 'What customers can choose', 'boxback-returns-for-woocommerce' ),
				'anchor' => 'returnos-choices',
				'pro'    => '',
			),
			'returnos_pro_policies' => array(
				'title'  => __( 'Credit bonus, fees and return windows', 'boxback-returns-for-woocommerce' ),
				'anchor' => 'returnos-policies',
				'pro'    => 'policies',
			),
			'returnos_legal'        => array(
				'title'  => __( 'Legal and data', 'boxback-returns-for-woocommerce' ),
				'anchor' => 'returnos-legal',
				'pro'    => '',
			),
		);

		if ( ! self::pro_active() ) {
			$sections = array_filter(
				$sections,
				static function ( $section ) {
					return '' === $section['pro'];
				}
			);
		}

		return $sections;
	}

	/**
	 * Jump links to each settings card.
	 */
	private static function render_settings_nav() {
		echo '<nav class="returnos-subnav" aria-label="' . esc_attr__( 'Settings sections', 'boxback-returns-for-woocommerce' ) . '"><ul>';

		foreach ( self::settings_sections() as $section ) {
			printf(
				'<li><a href="#%s">%s%s</a></li>',
				esc_attr( $section['anchor'] ),
				esc_html( $section['title'] ),
				$section['pro'] ? ' ' . self::pro_badge() : '' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup, escaped inside.
			);
		}

		echo '</ul></nav>';
	}

	/**
	 * Every settings card, each its own section with an anchor.
	 */
	private static function render_settings_sections() {
		global $wp_settings_fields;

		foreach ( self::settings_sections() as $id => $section ) {
			printf(
				'<section id="%1$s" class="returnos-card returnos-settings__section%2$s" aria-labelledby="%1$s-title">',
				esc_attr( $section['anchor'] ),
				$section['pro'] ? ' returnos-settings__section--pro' : ''
			);
			printf(
				'<h2 id="%s-title">%s%s</h2>',
				esc_attr( $section['anchor'] ),
				esc_html( $section['title'] ),
				$section['pro'] ? ' ' . self::pro_badge() : '' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup, escaped inside.
			);

			if ( $section['pro'] ) {
				if ( has_action( 'returnos_pro_section_' . $section['pro'] ) ) {
					/**
					 * A settings card drawn by Boxback Pro, inside the one settings
					 * form: `returnos_pro_section_rules` or `returnos_pro_section_policies`.
					 */
					do_action( 'returnos_pro_section_' . $section['pro'] );
				} else {
					self::render_locked( $section['pro'] );
				}
			} elseif ( ! empty( $wp_settings_fields['returnos-settings'][ $id ] ) ) {
				echo '<table class="form-table" role="presentation">';
				do_settings_fields( 'returnos-settings', $id );
				echo '</table>';
			}

			echo '</section>';
		}

		// A section another plugin added to this page still gets drawn, after ours.
		global $wp_settings_sections;

		$ours = self::settings_sections();
		$all  = isset( $wp_settings_sections['returnos-settings'] ) ? (array) $wp_settings_sections['returnos-settings'] : array();

		foreach ( $all as $id => $other ) {
			if ( isset( $ours[ $id ] ) ) {
				continue;
			}

			echo '<section id="' . esc_attr( 'returnos-section-' . sanitize_key( $id ) ) . '" class="returnos-card returnos-settings__section">';
			if ( ! empty( $other['title'] ) ) {
				echo '<h2>' . esc_html( wp_strip_all_tags( $other['title'] ) ) . '</h2>';
			}
			if ( ! empty( $other['callback'] ) && is_callable( $other['callback'] ) ) {
				call_user_func( $other['callback'], $other );
			}
			if ( ! empty( $wp_settings_fields['returnos-settings'][ $id ] ) ) {
				echo '<table class="form-table" role="presentation">';
				do_settings_fields( 'returnos-settings', $id );
				echo '</table>';
			}
			echo '</section>';
		}
	}

	/**
	 * The small "Pro" mark on tabs, cards and buttons.
	 *
	 * @return string
	 */
	public static function pro_badge() {
		return '<span class="returnos-pro-badge">' . esc_html__( 'Pro', 'boxback-returns-for-woocommerce' ) . '</span>';
	}

	/**
	 * A link to the site, tagged with where in the plugin it was clicked.
	 *
	 * @param string $url   Site URL.
	 * @param string $where Where the link sits.
	 * @return string
	 */
	public static function site_link( $url, $where ) {
		return add_query_arg(
			array(
				'utm_source'   => 'plugin',
				'utm_medium'   => 'admin',
				'utm_campaign' => sanitize_key( $where ),
			),
			$url
		);
	}

	/**
	 * The button on a locked place: where it leads and what it says.
	 *
	 * @param string $where Which place: rules, policies, exchanges, revenue, export, pro.
	 * @return array{url:string,label:string,external:bool}
	 */
	public static function pro_unlock( $where ) {
		$default = array(
			'url'      => self::site_link( self::PRICING_URL, $where ),
			'label'    => __( 'Get Pro', 'boxback-returns-for-woocommerce' ),
			'external' => true,
		);

		/**
		 * The button on a locked Pro place. Boxback Pro, installed but without
		 * an active license, points it at license activation.
		 *
		 * @param array  $unlock { url, label, external }.
		 * @param string $where  Which place.
		 */
		// An older Boxback Pro is installed: it has these settings on its own
		// screen and does not draw them here yet. Point at the update, not the shop.
		if ( self::pro_active() && ! has_filter( 'returnos_pro_unlock' ) ) {
			$default = array(
				'url'      => admin_url( 'plugins.php' ),
				'label'    => __( 'Update Boxback Pro to use this here', 'boxback-returns-for-woocommerce' ),
				'external' => false,
			);
		}

		$unlock = apply_filters( 'returnos_pro_unlock', $default, $where );

		if ( ! is_array( $unlock ) || empty( $unlock['url'] ) || ! is_string( $unlock['url'] ) || empty( $unlock['label'] ) || ! is_string( $unlock['label'] ) ) {
			return $default;
		}

		return array(
			'url'      => $unlock['url'],
			'label'    => $unlock['label'],
			'external' => ! empty( $unlock['external'] ),
		);
	}

	/**
	 * The button on a locked place, with a hidden "opens in a new tab" when it does.
	 *
	 * @param array  $unlock From pro_unlock().
	 * @param string $classes Button classes.
	 * @param bool   $icon   Whether to lead with a lock.
	 * @return string
	 */
	private static function unlock_button( $unlock, $classes, $icon = false ) {
		return sprintf(
			'<a class="%1$s" href="%2$s"%3$s>%4$s%5$s%6$s</a>',
			esc_attr( $classes ),
			esc_url( $unlock['url'] ),
			$unlock['external'] ? ' target="_blank" rel="noopener noreferrer"' : '',
			$icon ? '<span class="dashicons dashicons-lock" aria-hidden="true"></span>' : '',
			esc_html( $unlock['label'] ),
			$unlock['external'] ? '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'boxback-returns-for-woocommerce' ) . '</span>' : ''
		);
	}

	/**
	 * A Pro place Boxback Pro has not drawn yet: a still, unreachable preview
	 * of what Pro shows here, one sentence on what it does, and one button that
	 * Pro points at its license activation (`returnos_pro_unlock`). Drawn only
	 * while Boxback Pro is active; the free plugin on its own never shows it.
	 *
	 * Nothing in the preview has a name, and the preview is inert: it posts
	 * nothing and cannot be focused.
	 *
	 * @param string $key rules, policies, exchanges or revenue.
	 */
	private static function render_locked( $key ) {
		$pitches = array(
			'rules'     => __( 'Approve the easy returns on their own and hold the risky ones for you: by reason, amount, resolution, customer history, product or category.', 'boxback-returns-for-woocommerce' ),
			'policies'  => __( 'Offer bonus store credit so customers keep the money in your shop, keep a restocking fee on refunds, give each category its own return window and mark final-sale products.', 'boxback-returns-for-woocommerce' ),
			'exchanges' => __( 'Let customers swap for another size, color or any product in the shop, with price differences charged or refunded for you.', 'boxback-returns-for-woocommerce' ),
			'revenue'   => __( 'See the revenue your returns kept: store credit, exchanges and fees, by reason and by product, with your return rate.', 'boxback-returns-for-woocommerce' ),
		);

		$unlock = self::pro_unlock( $key );

		echo '<div class="returnos-locked returnos-locked--' . esc_attr( $key ) . '">';
		echo '<div class="returnos-locked__preview" aria-hidden="true" inert>';
		self::render_locked_preview( $key );
		echo '</div>';
		echo '<div class="returnos-locked__panel">';
		echo '<span class="dashicons dashicons-lock returnos-locked__icon" aria-hidden="true"></span>';
		if ( 'revenue' === $key ) {
			echo '<p class="returnos-locked__note">' . esc_html__( 'Example figures, not your store\'s.', 'boxback-returns-for-woocommerce' ) . '</p>';
		}
		echo '<p class="returnos-locked__pitch">' . esc_html( isset( $pitches[ $key ] ) ? $pitches[ $key ] : '' ) . '</p>';
		echo '<p class="returnos-locked__actions">';
		echo self::unlock_button( $unlock, 'button button-primary returnos-locked__cta' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside.
		printf(
			'<a class="returnos-locked__more" href="%s" target="_blank" rel="noopener noreferrer">%s<span class="screen-reader-text"> %s</span></a>',
			esc_url( self::site_link( self::PRO_URL, $key ) ),
			esc_html__( 'What Pro adds', 'boxback-returns-for-woocommerce' ),
			esc_html__( '(opens in a new tab)', 'boxback-returns-for-woocommerce' )
		);
		echo '</p>';
		echo '</div>';
		echo '</div>';
	}

	/**
	 * The still picture behind a locked place, drawn from spans, not fields.
	 *
	 * @param string $key Which place.
	 */
	private static function render_locked_preview( $key ) {
		$field  = static function ( $text, $wide = false ) {
			return '<span class="returnos-mock-field' . ( $wide ? ' returnos-mock-field--wide' : '' ) . '">' . esc_html( $text ) . '</span>';
		};
		$toggle = static function ( $text ) {
			return '<span class="returnos-mock-toggle"><span class="returnos-mock-toggle__switch"></span>' . esc_html( $text ) . '</span>';
		};
		$check  = static function ( $text ) {
			return '<span class="returnos-mock-check"><span class="returnos-mock-check__box"></span>' . esc_html( $text ) . '</span>';
		};
		$rows   = array();

		switch ( $key ) {
			case 'rules':
				$rows = array(
					array( __( 'Use the rules', 'boxback-returns-for-woocommerce' ), $toggle( __( 'Only auto-approve requests that pass every rule below', 'boxback-returns-for-woocommerce' ) ) ),
					array( __( 'Resolutions', 'boxback-returns-for-woocommerce' ), $check( __( 'Refund', 'boxback-returns-for-woocommerce' ) ) . $check( __( 'Store credit', 'boxback-returns-for-woocommerce' ) ) ),
					array( __( 'Highest amount', 'boxback-returns-for-woocommerce' ), $field( '150' ) ),
					array( __( 'Customer history', 'boxback-returns-for-woocommerce' ), $field( '3' ) . ' / ' . $field( '90' ) ),
				);
				break;

			case 'policies':
				$rows = array(
					array( __( 'Bonus store credit', 'boxback-returns-for-woocommerce' ), $field( __( 'Percent', 'boxback-returns-for-woocommerce' ), true ) . $field( '10' ) ),
					array( __( 'Restocking fee', 'boxback-returns-for-woocommerce' ), $field( __( 'Fixed', 'boxback-returns-for-woocommerce' ), true ) . $field( '5' ) ),
					array( __( 'Return window by category', 'boxback-returns-for-woocommerce' ), $field( '60' ) . $field( '14' ) . $field( '0' ) ),
				);
				break;

			case 'revenue':
				$figures = array(
					__( 'Revenue kept', 'boxback-returns-for-woocommerce' ) => wc_price( 1840 ),
					__( 'Store credit', 'boxback-returns-for-woocommerce' ) => wc_price( 960 ),
					__( 'Exchanges', 'boxback-returns-for-woocommerce' )    => wc_price( 720 ),
					__( 'Return rate', 'boxback-returns-for-woocommerce' )  => esc_html( number_format_i18n( 4.2, 1 ) . '%' ),
				);

				echo '<div class="returnos-figures">';
				foreach ( $figures as $label => $value ) {
					echo '<div class="returnos-figure"><span class="returnos-figure__label">' . esc_html( $label ) . '</span><strong class="returnos-figure__value">' . wp_kses_post( $value ) . '</strong></div>';
				}
				echo '</div>';

				$rows = array(
					array( __( 'Wrong size', 'boxback-returns-for-woocommerce' ), $field( '38%', true ) ),
					array( __( 'Not as described', 'boxback-returns-for-woocommerce' ), $field( '21%', true ) ),
					array( __( 'Changed my mind', 'boxback-returns-for-woocommerce' ), $field( '17%', true ) ),
				);
				break;
		}

		if ( ! $rows ) {
			return;
		}

		echo '<table class="form-table returnos-mock-table" role="presentation"><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr><th scope="row">' . esc_html( $row[0] ) . '</th><td>' . $row[1] . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built above from escaped text.
		}
		echo '</tbody></table>';
	}

	/**
	 * The Revenue kept tab, which exists only while Boxback Pro is active:
	 * Pro's report, or, before its license is active, where the report goes.
	 */
	private static function render_revenue() {
		echo '<div class="returnos-stack">';

		if ( has_action( 'returnos_pro_section_revenue' ) ) {
			/**
			 * The Revenue kept report, drawn by Boxback Pro.
			 */
			do_action( 'returnos_pro_section_revenue' );
		} else {
			echo '<section class="returnos-card">';
			echo '<h2 class="returnos-card__title">' . esc_html__( 'Revenue kept', 'boxback-returns-for-woocommerce' ) . ' ' . self::pro_badge() . '</h2>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup, escaped inside.
			self::render_locked( 'revenue' );
			echo '</section>';
		}

		echo '</div>';
	}

	/**
	 * The Pro tab, which exists only while Boxback Pro is active: its license
	 * and account, drawn by Pro. An older Pro that does not draw it gets the
	 * list of what it adds and a link to update.
	 */
	private static function render_pro() {
		echo '<div class="returnos-stack">';

		if ( has_action( 'returnos_settings_tab_pro' ) ) {
			echo '<div class="returnos-card returnos-pro-tab">';
			/**
			 * The Pro tab's body, drawn by Boxback Pro.
			 */
			do_action( 'returnos_settings_tab_pro' );
			echo '</div>';
			echo '</div>';
			return;
		}

		$unlock   = self::pro_unlock( 'pro' );
		$features = array(
			__( 'Exchanges for another size, color or any product, with the price difference handled', 'boxback-returns-for-woocommerce' ),
			__( 'Smart auto-approve rules by reason, amount, customer history, product and category', 'boxback-returns-for-woocommerce' ),
			__( 'Bonus store credit, so more customers keep the money in your shop', 'boxback-returns-for-woocommerce' ),
			__( 'Return windows per category, final-sale products and a restocking fee', 'boxback-returns-for-woocommerce' ),
			__( 'A Revenue kept report and a CSV export of your returns', 'boxback-returns-for-woocommerce' ),
			__( 'Priority email support', 'boxback-returns-for-woocommerce' ),
		);

		echo '<section class="returnos-card returnos-pro-pitch">';
		echo '<h2 class="returnos-card__title">' . esc_html__( 'Boxback Pro', 'boxback-returns-for-woocommerce' ) . ' ' . self::pro_badge() . '</h2>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup, escaped inside.
		echo '<p class="returnos-pro-pitch__lead">' . esc_html__( 'Boxback works on its own. Pro is a separate plugin for shops that want returns to keep revenue, not only refund it.', 'boxback-returns-for-woocommerce' ) . '</p>';
		echo '<ul class="returnos-pro-pitch__list">';
		foreach ( $features as $feature ) {
			echo '<li><span class="dashicons dashicons-yes" aria-hidden="true"></span>' . esc_html( $feature ) . '</li>';
		}
		echo '</ul>';
		echo '<p class="returnos-pro-pitch__price">' . esc_html__( 'One payment, a lifetime license, no subscription.', 'boxback-returns-for-woocommerce' ) . '</p>';
		echo '<p class="returnos-locked__actions">';
		echo self::unlock_button( $unlock, 'button button-primary returnos-locked__cta' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside.
		printf(
			'<a class="returnos-locked__more" href="%s" target="_blank" rel="noopener noreferrer">%s<span class="screen-reader-text"> %s</span></a>',
			esc_url( self::site_link( self::PRO_URL, 'pro' ) ),
			esc_html__( 'What Pro adds', 'boxback-returns-for-woocommerce' ),
			esc_html__( '(opens in a new tab)', 'boxback-returns-for-woocommerce' )
		);
		echo '</p>';
		echo '<p class="returnos-card__foot">' . esc_html__( 'Already bought Pro? Download it from the email with your license key, then upload it under Plugins > Add New Plugin.', 'boxback-returns-for-woocommerce' ) . '</p>';
		echo '</section>';
		echo '</div>';
	}

	/**
	 * The plugin row's links: Settings and, without Pro, one to its page.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		$links = is_array( $links ) ? $links : array();
		$ours  = array(
			'settings' => sprintf( '<a href="%s">%s</a>', esc_url( self::tab_url( 'settings' ) ), esc_html__( 'Settings', 'boxback-returns-for-woocommerce' ) ),
		);

		if ( ! self::pro_active() ) {
			$ours['go_pro'] = sprintf( '<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>', esc_url( 'https://tryboxback.com/pro' ), esc_html__( 'Go Pro', 'boxback-returns-for-woocommerce' ) );
		}

		return array_merge( $ours, $links );
	}

	/**
	 * The diagnostics panel.
	 */
	private static function render_status() {
		returnos_get_template(
			'admin/status.php',
			array(
				'checks' => ReturnOS_Health::checks(),
				'data'   => ReturnOS_Health::collect(),
			)
		);
	}

	/**
	 * Item ID to quantity map from a request row.
	 *
	 * @param object $request Request row.
	 * @return array<int,int>
	 */
	public static function quantities( $request ) {
		return ReturnOS_Request::quantities( $request );
	}

	/**
	 * Shared guard for every action: capability, nonce and a valid request.
	 *
	 * @param string $action Nonce action name.
	 * @return array{0:object,1:WC_Order}
	 */
	private static function authorize( $action ) {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to manage returns.', 'boxback-returns-for-woocommerce' ) );
		}

		check_admin_referer( $action );

		$request_id = isset( $_REQUEST['request_id'] ) ? absint( wp_unslash( $_REQUEST['request_id'] ) ) : 0;
		$request    = ReturnOS_Request::get( $request_id );

		if ( ! $request ) {
			self::redirect_back( 0, 'missing' );
		}

		$order = wc_get_order( $request->order_id );

		if ( ! $order ) {
			self::redirect_back( $request->id, 'missing_order' );
		}

		return array( $request, $order );
	}

	/**
	 * Send the merchant back to the request with a message code.
	 *
	 * @param int    $request_id Request ID, or 0 for the queue.
	 * @param string $notice     Message code.
	 */
	private static function redirect_back( $request_id, $notice ) {
		$url = $request_id ? self::request_url( $request_id ) : self::tab_url();

		wp_safe_redirect( add_query_arg( 'returnos_notice', $notice, $url ) );
		exit;
	}

	/**
	 * Approve a request, optionally paying out in the same step.
	 *
	 * A label uploaded with the approval is checked and stored first: a bad file
	 * leaves the request pending, with nothing changed.
	 */
	public static function handle_approve() {
		list( $request, $order ) = self::authorize( 'returnos_approve' );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- check_admin_referer() runs in authorize() above.
		$instructions = isset( $_POST['returnos_instructions'] ) ? sanitize_textarea_field( wp_unslash( $_POST['returnos_instructions'] ) ) : '';
		$label        = null;

		if ( isset( $_FILES['returnos_label']['name'] ) && '' !== $_FILES['returnos_label']['name'] ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated inside store_label().
			$label = self::store_label( $_FILES['returnos_label'] );

			if ( is_wp_error( $label ) ) {
				self::redirect_back( $request->id, self::label_notice( $label ) );
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		// The conditional UPDATE is the mutex: a second click finds nothing to move.
		if ( ! ReturnOS_Request::transition( $request->id, 'pending', 'approved' ) ) {
			if ( $label ) {
				wp_delete_file( trailingslashit( ReturnOS_Install::upload_dir() ) . $label['file'] );
			}

			self::redirect_back( $request->id, 'already_handled' );
		}

		ReturnOS_Request::update_meta( $request->id, array( 'instructions' => $instructions ) );
		ReturnOS_Events::add( $request->id, 'merchant', 'approved' );

		if ( $label ) {
			self::attach_label( $request, $label );
		}

		// "Approved" goes out first, so the shopper never hears that the money
		// is on its way before hearing the return was accepted.
		self::notify_approved( $request->id, $order );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_admin_referer() runs in authorize() above.
		if ( empty( $_POST['returnos_refund_now'] ) ) {
			self::redirect_back( $request->id, 'approved' );
		}

		$paid = ReturnOS_Payout::pay( $request->id, self::pay_args() );

		self::redirect_back( $request->id, is_wp_error( $paid ) ? self::error_notice( $paid ) : 'approved_paid' );
	}

	/**
	 * Pay out an approved (or received) request: refund, store credit or
	 * replacement order, whichever the request asked for.
	 *
	 * Through ReturnOS_Payout, whose claim on the request is the mutex: two tabs
	 * clicking Pay at once cannot both pay.
	 */
	public static function handle_pay() {
		list( $request ) = self::authorize( 'returnos_pay' );

		$paid = ReturnOS_Payout::pay( $request->id, self::pay_args() );

		self::redirect_back( $request->id, is_wp_error( $paid ) ? self::error_notice( $paid ) : self::paid_notice( $request->id ) );
	}

	/**
	 * What the posted pay form asks ReturnOS_Payout::pay() for.
	 *
	 * The form posts the amount the merchant was shown, with and without
	 * shipping, and pay() refuses when the order now says otherwise.
	 *
	 * The amount field is what is paid: pay() keeps it at or under the quote,
	 * and an amount equal to the quote pays the quote as it is. Ticking
	 * shipping refills the field with the full amount including shipping.
	 *
	 * @return array
	 */
	private static function pay_args() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- pay_args() runs only from handle_approve() and handle_pay(), after authorize() checked the capability and the nonce.
		$shipping = ! empty( $_POST['returnos_refund_shipping'] );
		$field    = $shipping ? 'returnos_expected_amount_shipping' : 'returnos_expected_amount';
		$expected = isset( $_POST[ $field ] ) ? wc_format_decimal( sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) ) : null;
		$amount   = isset( $_POST['returnos_amount'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['returnos_amount'] ) ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		// Not wc_format_decimal(): it strips letters, and "abc" would become ""
		// and pay the full amount. pay() refuses anything that is not a number.
		if ( '.' !== wc_get_price_decimal_separator() ) {
			$amount = str_replace( wc_get_price_decimal_separator(), '.', $amount );
		}

		$args = array(
			'include_shipping' => $shipping,
			'expected_amount'  => '' === $expected ? null : $expected,
			'amount'           => '' === $amount ? null : $amount,
			'actor'            => 'merchant',
		);

		/**
		 * What the posted pay form asks ReturnOS_Payout::pay() for. The nonce
		 * is checked. Exchanges add `amount_reason` here.
		 *
		 * @param array $args ReturnOS_Payout::pay() arguments.
		 */
		$filtered = apply_filters( 'returnos_pay_args', $args );

		return is_array( $filtered ) ? array_merge( $args, $filtered ) : $args;
	}

	/**
	 * The redirect message code for a payout that did not go through.
	 *
	 * @param WP_Error $error Error from ReturnOS_Payout::pay().
	 * @return string
	 */
	private static function error_notice( WP_Error $error ) {
		$codes = array(
			'returnos_already_handled'     => 'already_handled',
			'returnos_not_payable'         => 'already_handled',
			'returnos_outside_refund'      => 'outside_refund',
			'returnos_amount_changed'      => 'amount_changed',
			'returnos_busy'                => 'busy',
			'returnos_bad_amount'          => 'bad_amount',
			'returnos_amount_too_high'     => 'amount_too_high',
			'returnos_needs_review'        => 'needs_review',
			'returnos_no_handler'          => 'no_handler',
			'returnos_missing'             => 'missing',
			'returnos_missing_order'       => 'missing_order',
			'returnos_refund_failed'       => 'refund_failed',
			'returnos_store_credit_failed' => 'payout_failed',
			'returnos_exchange_failed'     => 'payout_failed',
		);

		return isset( $codes[ $error->get_error_code() ] ) ? $codes[ $error->get_error_code() ] : 'payout_failed';
	}

	/**
	 * The redirect message code for a payout that went through.
	 *
	 * @param int $request_id Request ID.
	 * @return string
	 */
	private static function paid_notice( $request_id ) {
		$request = ReturnOS_Request::get( $request_id );

		if ( ! $request ) {
			return 'refunded';
		}

		if ( 'store_credit' === $request->resolution ) {
			return 'credited';
		}

		if ( 'exchange' === $request->resolution ) {
			return 'awaiting_payment' === $request->status ? 'exchange_payment_due' : 'exchange_placed';
		}

		return 'awaiting_payout' === $request->status ? 'refund_recorded' : 'refunded';
	}

	/**
	 * Fire the approval email with the request in its final state.
	 *
	 * @param int      $request_id Request ID.
	 * @param WC_Order $order      Order.
	 */
	private static function notify_approved( $request_id, WC_Order $order ) {
		$request = ReturnOS_Request::get( $request_id );

		/**
		 * Fires when a return request has been approved, by the merchant or
		 * automatically.
		 *
		 * @param object   $request Request row.
		 * @param WC_Order $order   Order.
		 */
		do_action( 'returnos_request_approved', $request, $order );
	}

	/**
	 * Decline a request.
	 */
	public static function handle_reject() {
		list( $request, $order ) = self::authorize( 'returnos_reject' );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_admin_referer() runs in authorize() above.
		$note = isset( $_POST['returnos_decision_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['returnos_decision_note'] ) ) : '';

		if ( ! ReturnOS_Request::transition( $request->id, 'pending', 'rejected' ) ) {
			self::redirect_back( $request->id, 'already_handled' );
		}

		ReturnOS_Request::update_meta( $request->id, array( 'decision_note' => $note ) );
		ReturnOS_Events::add( $request->id, 'merchant', 'rejected' );

		$request = ReturnOS_Request::get( $request->id );

		/**
		 * Fires when a return request has been declined.
		 *
		 * @param object   $request Request row.
		 * @param WC_Order $order   Order.
		 */
		do_action( 'returnos_request_rejected', $request, $order );

		self::redirect_back( $request->id, 'rejected' );
	}

	/**
	 * Mark a manual payout as done.
	 */
	public static function handle_mark_paid() {
		list( $request ) = self::authorize( 'returnos_mark_paid' );

		if ( ! ReturnOS_Payout::mark_paid( $request->id ) ) {
			self::redirect_back( $request->id, 'already_handled' );
		}

		self::redirect_back( $request->id, 'paid' );
	}

	/**
	 * The parcel is back: approved to received.
	 */
	public static function handle_mark_received() {
		list( $request ) = self::authorize( 'returnos_mark_received' );

		if ( ! ReturnOS_Request::transition( $request->id, 'approved', 'received' ) ) {
			self::redirect_back( $request->id, 'already_handled' );
		}

		ReturnOS_Events::add( $request->id, 'merchant', 'received' );

		/**
		 * Fires when the merchant marks a return's parcel as received.
		 *
		 * @param int $request_id Request ID.
		 */
		do_action( 'returnos_request_received', (int) $request->id );

		self::redirect_back( $request->id, 'received' );
	}

	/**
	 * The merchant's answer for a payout in needs_review.
	 */
	public static function handle_resolve_review() {
		list( $request ) = self::authorize( 'returnos_resolve_review' );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_admin_referer() runs in authorize() above.
		$choice = isset( $_POST['returnos_choice'] ) ? sanitize_key( wp_unslash( $_POST['returnos_choice'] ) ) : '';

		if ( ! in_array( $choice, array( 'went_through', 'never_happened' ), true ) ) {
			self::redirect_back( $request->id, 'bad_choice' );
		}

		$resolved = ReturnOS_Payout::resolve_review( $request->id, $choice );

		if ( is_wp_error( $resolved ) ) {
			$codes = array(
				'returnos_missing_order'      => 'missing_order',
				'returnos_replacement_unpaid' => 'replacement_unpaid',
			);

			self::redirect_back( $request->id, isset( $codes[ $resolved->get_error_code() ] ) ? $codes[ $resolved->get_error_code() ] : 'already_handled' );
		}

		self::redirect_back( $request->id, 'review_' . $choice );
	}

	/**
	 * The merchant has checked a refund made outside Boxback.
	 */
	public static function handle_acknowledge_outside() {
		list( $request ) = self::authorize( 'returnos_acknowledge_outside' );

		ReturnOS_Payout::acknowledge_outside( $request->id );

		self::redirect_back( $request->id, 'outside_acknowledged' );
	}

	/**
	 * The merchant cancels a request before any money moved.
	 */
	public static function handle_cancel() {
		list( $request ) = self::authorize( 'returnos_cancel' );

		if ( ! ReturnOS_Request::cancel( $request->id, 'merchant' ) ) {
			self::redirect_back( $request->id, 'already_handled' );
		}

		self::redirect_back( $request->id, 'cancelled' );
	}

	/**
	 * Add or replace the return label on an approved request.
	 */
	public static function handle_upload_label() {
		list( $request ) = self::authorize( 'returnos_upload_label' );

		if ( ! in_array( $request->status, array( 'approved', 'received' ), true ) ) {
			self::redirect_back( $request->id, 'already_handled' );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- check_admin_referer() runs in authorize() above.
		if ( ! isset( $_FILES['returnos_label']['name'] ) || '' === $_FILES['returnos_label']['name'] ) {
			self::redirect_back( $request->id, 'label_missing' );
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated inside store_label().
		$label = self::store_label( $_FILES['returnos_label'] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( is_wp_error( $label ) ) {
			self::redirect_back( $request->id, self::label_notice( $label ) );
		}

		self::attach_label( $request, $label );

		self::redirect_back( $request->id, 'label_added' );
	}

	/**
	 * Save a stored label on a request, replacing (and deleting) any earlier one.
	 *
	 * @param object $request Request row.
	 * @param array  $label   Stored label, from store_label().
	 */
	private static function attach_label( $request, array $label ) {
		$old = self::label_path( $request );

		ReturnOS_Request::update_meta( $request->id, array( 'label' => $label ) );
		ReturnOS_Events::add( $request->id, 'merchant', 'label_added', array( 'mime' => $label['mime'] ) );

		if ( '' !== $old ) {
			wp_delete_file( $old );
		}
	}

	/**
	 * Stream a request's label to the merchant.
	 */
	public static function handle_download_label() {
		list( $request ) = self::authorize( 'returnos_download_label' );

		$path = self::label_path( $request );

		if ( '' === $path ) {
			wp_die( esc_html__( 'This return has no label.', 'boxback-returns-for-woocommerce' ), '', array( 'response' => 404 ) );
		}

		$label = $request->meta['label'];
		$name  = ! empty( $label['name'] ) ? sanitize_file_name( $label['name'] ) : basename( $path );

		// The stored extension follows the file's real type, so the download
		// name does too: a PDF uploaded as label.png comes back as label.png.pdf.
		$ext = pathinfo( $path, PATHINFO_EXTENSION );

		if ( strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ) !== $ext ) {
			$name .= '.' . $ext;
		}

		nocache_headers();
		header( 'Content-Type: ' . array_search( $ext, self::LABEL_TYPES, true ) );
		header( 'Content-Disposition: attachment; filename="' . str_replace( '"', '', $name ) . '"' );
		header( 'Content-Length: ' . filesize( $path ) );
		header( 'X-Content-Type-Options: nosniff' );

		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Streaming a stored file to an authorised user.
		exit;
	}

	/**
	 * Stream a request's customer photo to the merchant. The upload folder
	 * refuses direct requests, so this is the only way to see it in wp-admin.
	 */
	public static function handle_photo() {
		list( $request ) = self::authorize( 'returnos_photo' );

		$photo = ReturnOS_Account::resolve_photo( $request );

		if ( ! $photo ) {
			wp_die( esc_html__( 'This return has no photo.', 'boxback-returns-for-woocommerce' ), '', array( 'response' => 404 ) );
		}

		ReturnOS_Account::stream_photo( $photo );
	}

	/**
	 * The signed link that streams a request's customer photo to the merchant.
	 *
	 * @param int $request_id Request ID.
	 * @return string
	 */
	public static function photo_url( $request_id ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'     => 'returnos_photo',
					'request_id' => (int) $request_id,
				),
				admin_url( 'admin-post.php' )
			),
			'returnos_photo'
		);
	}

	/**
	 * The signed link that streams a request's label to the merchant.
	 *
	 * @param int $request_id Request ID.
	 * @return string
	 */
	public static function label_download_url( $request_id ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'     => 'returnos_download_label',
					'request_id' => (int) $request_id,
				),
				admin_url( 'admin-post.php' )
			),
			'returnos_download_label'
		);
	}

	/**
	 * What a file's first bytes say it is, among the label types.
	 *
	 * @param string $path File path.
	 * @return string Mime type, or '' for anything else.
	 */
	public static function sniff_label( $path ) {
		$handle = is_readable( $path ) ? fopen( $path, 'rb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Reading magic bytes from an upload.

		if ( ! $handle ) {
			return '';
		}

		$head = (string) fread( $handle, 16 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Same.
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Same.

		if ( 0 === strpos( $head, '%PDF-' ) ) {
			return 'application/pdf';
		}

		if ( 0 === strpos( $head, "\x89PNG\r\n\x1a\n" ) ) {
			return 'image/png';
		}

		if ( 0 === strpos( $head, "\xFF\xD8\xFF" ) ) {
			return 'image/jpeg';
		}

		if ( 0 === strpos( $head, 'RIFF' ) && 'WEBP' === substr( $head, 8, 4 ) ) {
			return 'image/webp';
		}

		return '';
	}

	/**
	 * Check and store a label from a file on disk.
	 *
	 * The type comes from the file's bytes, never its name, and decides the
	 * stored extension. Images must also open as images. Stored under a random
	 * name in the plugin's upload directory, beside the customer photos.
	 *
	 * @param string $tmp_path Where the file is now.
	 * @param string $name     Its original name, kept for the download.
	 * @param int    $size     Its size in bytes, as reported by the upload.
	 * @return array{file:string,mime:string,name:string}|WP_Error
	 */
	public static function store_label_file( $tmp_path, $name, $size ) {
		if ( (int) $size > self::LABEL_MAX_BYTES || ( is_readable( $tmp_path ) && filesize( $tmp_path ) > self::LABEL_MAX_BYTES ) ) {
			return new WP_Error( 'returnos_label_too_big', __( 'That label is too big. Upload a file up to 4 MB.', 'boxback-returns-for-woocommerce' ) );
		}

		$mime = self::sniff_label( $tmp_path );

		if ( '' === $mime ) {
			return new WP_Error( 'returnos_label_type', __( 'That label is not a PDF, PNG, JPEG or WebP file.', 'boxback-returns-for-woocommerce' ) );
		}

		if ( 'application/pdf' !== $mime ) {
			$image = @getimagesize( $tmp_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A broken image simply returns false.

			if ( ! $image || empty( $image['mime'] ) || $image['mime'] !== $mime ) {
				return new WP_Error( 'returnos_label_type', __( 'That label is not a PDF, PNG, JPEG or WebP file.', 'boxback-returns-for-woocommerce' ) );
			}
		}

		ReturnOS_Install::protect_upload_dir();

		$file = wp_generate_password( 32, false ) . '.' . self::LABEL_TYPES[ $mime ];
		$dest = trailingslashit( ReturnOS_Install::upload_dir() ) . $file;

		if ( ! @copy( $tmp_path, $dest ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Reported below.
			return new WP_Error( 'returnos_label_failed', __( 'The label could not be saved. Please try again.', 'boxback-returns-for-woocommerce' ) );
		}

		$clean = sanitize_file_name( (string) $name );

		return array(
			'file' => $file,
			'mime' => $mime,
			'name' => '' !== $clean ? $clean : 'label.' . self::LABEL_TYPES[ $mime ],
		);
	}

	/**
	 * Check and store a label the merchant has just uploaded.
	 *
	 * @param array $file One entry from $_FILES.
	 * @return array{file:string,mime:string,name:string}|WP_Error
	 */
	public static function store_label( $file ) {
		if ( ! is_array( $file ) || ! isset( $file['tmp_name'], $file['name'], $file['size'] ) ) {
			return new WP_Error( 'returnos_label_failed', __( 'The label could not be saved. Please try again.', 'boxback-returns-for-woocommerce' ) );
		}

		if ( isset( $file['error'] ) && UPLOAD_ERR_OK !== (int) $file['error'] ) {
			return in_array( (int) $file['error'], array( UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ), true )
				? new WP_Error( 'returnos_label_too_big', __( 'That label is too big. Upload a file up to 4 MB.', 'boxback-returns-for-woocommerce' ) )
				: new WP_Error( 'returnos_label_failed', __( 'The label could not be saved. Please try again.', 'boxback-returns-for-woocommerce' ) );
		}

		if ( ! is_uploaded_file( $file['tmp_name'] ) ) {
			return new WP_Error( 'returnos_label_failed', __( 'The label could not be saved. Please try again.', 'boxback-returns-for-woocommerce' ) );
		}

		return self::store_label_file( $file['tmp_name'], $file['name'], $file['size'] );
	}

	/**
	 * Absolute path of a request's stored label, or '' when it has none.
	 *
	 * Only a name this plugin could have generated is ever turned into a path.
	 *
	 * @param object $request Request row.
	 * @return string
	 */
	public static function label_path( $request ) {
		$label = isset( $request->meta['label'] ) ? $request->meta['label'] : null;

		if ( ! is_array( $label ) || empty( $label['file'] ) || ! is_string( $label['file'] ) ) {
			return '';
		}

		if ( ! preg_match( '/^[A-Za-z0-9]{32}\.(pdf|png|jpg|webp)$/', $label['file'] ) ) {
			return '';
		}

		$path = trailingslashit( ReturnOS_Install::upload_dir() ) . $label['file'];

		return is_file( $path ) ? $path : '';
	}

	/**
	 * The redirect message code for a refused label.
	 *
	 * @param WP_Error $error Error from store_label().
	 * @return string
	 */
	private static function label_notice( WP_Error $error ) {
		$codes = array(
			'returnos_label_too_big' => 'label_too_big',
			'returnos_label_type'    => 'label_type',
		);

		return isset( $codes[ $error->get_error_code() ] ) ? $codes[ $error->get_error_code() ] : 'label_failed';
	}

	/**
	 * Human-readable text for a redirect message code.
	 *
	 * @param string $code Message code.
	 * @return array{0:string,1:string} Notice class suffix and text.
	 */
	public static function notice_text( $code ) {
		$notices = array(
			'approved'              => array( 'success', __( 'Return approved. The customer has been emailed.', 'boxback-returns-for-woocommerce' ) ),
			'approved_paid'         => array( 'success', __( 'Return approved and paid out. The customer has been emailed.', 'boxback-returns-for-woocommerce' ) ),
			'refunded'              => array( 'success', __( 'Refund issued.', 'boxback-returns-for-woocommerce' ) ),
			'refund_recorded'       => array( 'success', __( 'Refund recorded. Transfer the money to the customer, then mark it paid.', 'boxback-returns-for-woocommerce' ) ),
			'credited'              => array( 'success', __( 'Store credit issued. The customer has been emailed the code.', 'boxback-returns-for-woocommerce' ) ),
			'exchange_placed'       => array( 'success', __( 'Replacement order created.', 'boxback-returns-for-woocommerce' ) ),
			'exchange_payment_due'  => array( 'success', __( 'Replacement order created. The customer has been emailed a link to pay the difference.', 'boxback-returns-for-woocommerce' ) ),
			'refund_failed'         => array( 'error', __( 'The refund did not go through. Nothing was retried; the reason is shown below.', 'boxback-returns-for-woocommerce' ) ),
			'payout_failed'         => array( 'error', __( 'The payout did not go through. Nothing was retried; the reason is shown below.', 'boxback-returns-for-woocommerce' ) ),
			'no_handler'            => array( 'error', __( 'This kind of return cannot be paid out here, so nothing was paid.', 'boxback-returns-for-woocommerce' ) ),
			'outside_refund'        => array( 'error', __( 'This order was refunded outside Boxback after the return was filed, so nothing was paid. Check the order first.', 'boxback-returns-for-woocommerce' ) ),
			'outside_acknowledged'  => array( 'success', __( 'Outside refund acknowledged. Payouts are unblocked until the next one.', 'boxback-returns-for-woocommerce' ) ),
			'amount_changed'        => array( 'warning', __( 'The order changed since this page was loaded, so nothing was paid. Check the new amount and try again.', 'boxback-returns-for-woocommerce' ) ),
			'bad_amount'            => array( 'error', __( 'Enter an amount above zero. Nothing was paid.', 'boxback-returns-for-woocommerce' ) ),
			'amount_too_high'       => array( 'error', __( 'The amount you entered is more than this return is worth, so nothing was paid. You can pay less, never more.', 'boxback-returns-for-woocommerce' ) ),
			'busy'                  => array( 'warning', __( 'Another payout on this order was running, so nothing was paid. Try again in a moment.', 'boxback-returns-for-woocommerce' ) ),
			'needs_review'          => array( 'error', __( 'It is not known whether the payout went through. Check the order in WooCommerce before doing anything else.', 'boxback-returns-for-woocommerce' ) ),
			'review_went_through'   => array( 'success', __( 'Recorded as paid out.', 'boxback-returns-for-woocommerce' ) ),
			'review_never_happened' => array( 'success', __( 'Recorded as not paid. You can pay this return out again.', 'boxback-returns-for-woocommerce' ) ),
			'bad_choice'            => array( 'error', __( 'Pick one of the two answers.', 'boxback-returns-for-woocommerce' ) ),
			'replacement_unpaid'    => array( 'error', __( 'The replacement order is not paid or placed yet, so this exchange did not go through. Choose "It never happened, try again" to finish it.', 'boxback-returns-for-woocommerce' ) ),
			'received'              => array( 'success', __( 'Marked as received.', 'boxback-returns-for-woocommerce' ) ),
			'cancelled'             => array( 'success', __( 'Return cancelled. The customer has been emailed.', 'boxback-returns-for-woocommerce' ) ),
			'label_added'           => array( 'success', __( 'Return label saved. The customer can download it from their return.', 'boxback-returns-for-woocommerce' ) ),
			'label_missing'         => array( 'error', __( 'Choose a label file to upload.', 'boxback-returns-for-woocommerce' ) ),
			'label_too_big'         => array( 'error', __( 'That label is too big, so nothing was changed. Upload a file up to 4 MB.', 'boxback-returns-for-woocommerce' ) ),
			'label_type'            => array( 'error', __( 'That label is not a PDF, PNG, JPEG or WebP file, so nothing was changed.', 'boxback-returns-for-woocommerce' ) ),
			'label_failed'          => array( 'error', __( 'The label could not be saved, so nothing was changed. Please try again.', 'boxback-returns-for-woocommerce' ) ),
			'rejected'              => array( 'success', __( 'Return declined. The customer has been emailed.', 'boxback-returns-for-woocommerce' ) ),
			'paid'                  => array( 'success', __( 'Marked as paid out.', 'boxback-returns-for-woocommerce' ) ),
			'already_handled'       => array( 'warning', __( 'Somebody already handled this request, so nothing was changed.', 'boxback-returns-for-woocommerce' ) ),
			'missing'               => array( 'error', __( 'That request no longer exists.', 'boxback-returns-for-woocommerce' ) ),
			'missing_order'         => array( 'error', __( 'The order behind this request has been deleted.', 'boxback-returns-for-woocommerce' ) ),
		);

		/**
		 * Redirect messages on the request page, code => { class suffix, text }.
		 *
		 * @param array $notices Messages.
		 */
		$notices = (array) apply_filters( 'returnos_admin_notices', $notices );

		return isset( $notices[ $code ] ) && is_array( $notices[ $code ] ) && 2 === count( $notices[ $code ] ) ? array_values( $notices[ $code ] ) : array( '', '' );
	}

	/**
	 * Readable text for a timeline event.
	 *
	 * @param object $event Event row, `data` decoded.
	 * @param string $currency Currency for amounts.
	 * @return string
	 */
	public static function event_label( $event, $currency = '' ) {
		$data   = is_array( $event->data ) ? $event->data : array();
		$amount = isset( $data['amount'] ) && '' !== (string) $data['amount']
			? wp_strip_all_tags( wc_price( $data['amount'], $currency ? array( 'currency' => $currency ) : array() ) )
			: '';

		switch ( $event->type ) {
			case 'created':
				return ! empty( $data['guest'] ) ? __( 'Return requested (without an account)', 'boxback-returns-for-woocommerce' ) : __( 'Return requested', 'boxback-returns-for-woocommerce' );
			case 'withdrawal':
				return __( 'EU withdrawal received and approved', 'boxback-returns-for-woocommerce' );
			case 'approved':
				return __( 'Approved', 'boxback-returns-for-woocommerce' );
			case 'auto_approved':
				return __( 'Approved automatically', 'boxback-returns-for-woocommerce' );
			case 'rejected':
				return __( 'Declined', 'boxback-returns-for-woocommerce' );
			case 'cancelled':
				return __( 'Cancelled', 'boxback-returns-for-woocommerce' );
			case 'received':
				return __( 'Parcel received', 'boxback-returns-for-woocommerce' );
			case 'label_added':
				return __( 'Return label added', 'boxback-returns-for-woocommerce' );
			case 'refund_issued':
				/* translators: %s: amount */
				return $amount ? sprintf( __( 'Refund of %s issued', 'boxback-returns-for-woocommerce' ), $amount ) : __( 'Refund issued', 'boxback-returns-for-woocommerce' );
			case 'manual_payout_pending':
				/* translators: %s: amount */
				return $amount ? sprintf( __( 'Refund of %s recorded, to be paid by hand', 'boxback-returns-for-woocommerce' ), $amount ) : __( 'Refund recorded, to be paid by hand', 'boxback-returns-for-woocommerce' );
			case 'paid_by_hand':
				return __( 'Marked as paid out by hand', 'boxback-returns-for-woocommerce' );
			case 'credit_issued':
				/* translators: %s: amount */
				return $amount ? sprintf( __( 'Store credit of %s issued', 'boxback-returns-for-woocommerce' ), $amount ) : __( 'Store credit issued', 'boxback-returns-for-woocommerce' );
			case 'exchange_placed':
				return __( 'Replacement order created', 'boxback-returns-for-woocommerce' );
			case 'exchange_payment_due':
				return __( 'Replacement order created, waiting for the customer to pay the difference', 'boxback-returns-for-woocommerce' );
			case 'exchange_paid':
				return __( 'Customer paid for the replacement', 'boxback-returns-for-woocommerce' );
			case 'exchange_cancelled':
				return __( 'Replacement order cancelled or failed', 'boxback-returns-for-woocommerce' );
			case 'exchange_late_payment':
				return __( 'An old replacement order was paid late and put on hold', 'boxback-returns-for-woocommerce' );
			case 'refund_failed':
			case 'store_credit_failed':
			case 'exchange_failed':
				return __( 'Payout failed, nothing was retried', 'boxback-returns-for-woocommerce' );
			case 'amount_changed':
				return __( 'Payout refused: the order changed since the page was loaded', 'boxback-returns-for-woocommerce' );
			case 'outside_refund':
				return __( 'Payout refused: the order was refunded outside Boxback', 'boxback-returns-for-woocommerce' );
			case 'amount_too_high':
				return __( 'Payout refused: the amount entered was more than the return is worth', 'boxback-returns-for-woocommerce' );
			case 'busy':
				return __( 'Payout refused: another payout on this order was running', 'boxback-returns-for-woocommerce' );
			case 'outside_refund_acknowledged':
				return __( 'Outside refund acknowledged', 'boxback-returns-for-woocommerce' );
			case 'needs_review':
				return __( 'Payout outcome unknown, needs a check', 'boxback-returns-for-woocommerce' );
			case 'review_resolved':
				return isset( $data['choice'] ) && 'went_through' === $data['choice']
					? __( 'Checked: the payout went through', 'boxback-returns-for-woocommerce' )
					: __( 'Checked: the payout never happened', 'boxback-returns-for-woocommerce' );
		}

		/**
		 * Timeline text for an event type core has no words for (the exchange
		 * editor's, or an extension's). Return '' to leave it to the fallback.
		 *
		 * @param string $label    ''.
		 * @param object $event    Event row, `data` decoded.
		 * @param string $currency Currency for amounts.
		 */
		$label = (string) apply_filters( 'returnos_event_label', '', $event, $currency );

		if ( '' !== $label ) {
			return $label;
		}

		// Types added later, or by an extension: readable enough as they are.
		return ucfirst( str_replace( '_', ' ', (string) $event->type ) );
	}

	/**
	 * Who did it, for the timeline.
	 *
	 * @param object $event Event row, `data` decoded.
	 * @return string
	 */
	public static function actor_label( $event ) {
		if ( 'merchant' === $event->actor ) {
			$user = ! empty( $event->data['user_id'] ) ? get_userdata( (int) $event->data['user_id'] ) : false;

			return $user ? $user->display_name : __( 'Store', 'boxback-returns-for-woocommerce' );
		}

		return 'customer' === $event->actor ? __( 'Customer', 'boxback-returns-for-woocommerce' ) : __( 'Boxback', 'boxback-returns-for-woocommerce' );
	}

	/**
	 * The capability options.php checks before saving our settings.
	 *
	 * @return string
	 */
	public static function settings_capability() {
		return self::CAP;
	}

	/**
	 * Register the settings, their sanitiser and the fields.
	 */
	public static function register_settings() {
		register_setting(
			'returnos_settings_group',
			'returnos_settings',
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize_settings' ),
				'default'           => returnos_default_settings(),
			)
		);

		// Each section is drawn as a titled card. The fields and the one option
		// they save into are the same as ever; only the grouping is visual.
		// Boxback Pro's cards (settings_sections()) hold no fields of ours.
		$sections = array(
			'returnos_policy'   => array(
				'fields' => array(
					'window_days'         => __( 'Return window (days)', 'boxback-returns-for-woocommerce' ),
					'eligible_statuses'   => __( 'Eligible order statuses', 'boxback-returns-for-woocommerce' ),
					'excluded_categories' => __( 'Excluded categories', 'boxback-returns-for-woocommerce' ),
					'reasons'             => __( 'Return reasons', 'boxback-returns-for-woocommerce' ),
				),
			),
			'returnos_handling' => array(
				'fields' => array(
					'return_address' => __( 'Return address', 'boxback-returns-for-woocommerce' ),
					'auto_approve'   => __( 'Auto-approve', 'boxback-returns-for-woocommerce' ),
					'payout_days'    => __( 'Manual payout window (business days)', 'boxback-returns-for-woocommerce' ),
				),
			),
			'returnos_choices'  => array(
				'fields' => array(
					'allow_photo'  => __( 'Allow photo uploads', 'boxback-returns-for-woocommerce' ),
					'store_credit' => __( 'Store credit', 'boxback-returns-for-woocommerce' ),
				),
			),
			'returnos_legal'    => array(
				'fields' => array(
					'withdrawal'  => __( 'EU withdrawal button', 'boxback-returns-for-woocommerce' ),
					'delete_data' => __( 'Delete data on uninstall', 'boxback-returns-for-woocommerce' ),
				),
			),
		);

		// The flat key => label list, in order, and the card each key sits in.
		$fields = array();
		$home   = array();

		foreach ( $sections as $section => $config ) {
			foreach ( $config['fields'] as $key => $label ) {
				$fields[ $key ] = $label;
				$home[ $key ]   = $section;
			}
			$sections[ $section ]['fields'] = array();
		}

		/**
		 * The settings fields, key => label, in order. Each added key is drawn
		 * by `returnos_render_settings_field` and kept by `returnos_sanitize_settings`.
		 * An added key is shown in the same card as the key before it.
		 *
		 * @param array<string,string> $fields Fields.
		 */
		$fields = (array) apply_filters( 'returnos_settings_fields', $fields );

		// Boxback Pro is active but drew no exchange settings (no license
		// yet): show where they go. Without Pro, nothing.
		if ( ! isset( $fields['exchange_mode'] ) && self::pro_active() ) {
			$at     = array_search( 'store_credit', array_keys( $fields ), true );
			$at     = false === $at ? count( $fields ) : $at + 1;
			$fields = array_slice( $fields, 0, $at, true )
				+ array( 'pro_exchanges' => esc_html__( 'Exchanges', 'boxback-returns-for-woocommerce' ) . ' ' . self::pro_badge() )
				+ array_slice( $fields, $at, null, true );
		}

		$card = 'returnos_policy';
		foreach ( $fields as $key => $label ) {
			$card                                = isset( $home[ $key ] ) ? $home[ $key ] : $card;
			$sections[ $card ]['fields'][ $key ] = $label;
		}

		$titles = self::settings_sections();

		foreach ( $sections as $section => $config ) {
			// Drawn by render_settings_sections(), which adds the card and its anchor.
			add_settings_section(
				$section,
				isset( $titles[ $section ] ) ? $titles[ $section ]['title'] : '',
				'__return_false',
				'returnos-settings'
			);

			foreach ( $config['fields'] as $key => $label ) {
				add_settings_field(
					'returnos_' . $key,
					$label,
					array( __CLASS__, 'render_field' ),
					'returnos-settings',
					$section,
					array( 'key' => $key )
				);
			}
		}
	}

	/**
	 * Render one settings field.
	 *
	 * @param array $args Field args, carrying the setting key.
	 */
	public static function render_field( $args ) {
		$key   = $args['key'];
		$value = returnos_setting( $key );
		$name  = 'returnos_settings[' . $key . ']';

		switch ( $key ) {
			case 'window_days':
			case 'payout_days':
				printf(
					'<input type="number" min="0" class="small-text" name="%s" value="%s" />',
					esc_attr( $name ),
					esc_attr( $value )
				);

				if ( 'window_days' === $key ) {
					echo '<p class="description">' . esc_html__( 'Counted from the day the order was completed, or from the order date while it is still processing. Zero means no time limit.', 'boxback-returns-for-woocommerce' ) . '</p>';
				}
				break;

			case 'eligible_statuses':
				$value = (array) $value;

				echo '<fieldset class="returnos-checklist"><legend class="screen-reader-text">' . esc_html__( 'Eligible order statuses', 'boxback-returns-for-woocommerce' ) . '</legend>';

				foreach ( wc_get_order_statuses() as $status => $label ) {
					$status = str_replace( 'wc-', '', $status );

					printf(
						'<label class="returnos-checklist__item"><input type="checkbox" name="%s[]" value="%s" %s /> %s</label>',
						esc_attr( $name ),
						esc_attr( $status ),
						checked( in_array( $status, $value, true ), true, false ),
						esc_html( $label )
					);
				}

				echo '</fieldset>';
				break;

			case 'excluded_categories':
				$value = array_map( 'absint', (array) $value );
				$terms = get_terms(
					array(
						'taxonomy'   => 'product_cat',
						'hide_empty' => false,
					)
				);

				if ( is_wp_error( $terms ) || ! $terms ) {
					echo '<p class="description">' . esc_html__( 'No product categories yet.', 'boxback-returns-for-woocommerce' ) . '</p>';
					break;
				}

				self::render_term_chips( $name . '[]', $terms, $value, __( 'Excluded categories', 'boxback-returns-for-woocommerce' ) );
				echo '<p class="description">' . esc_html__( 'Items in these categories cannot be returned.', 'boxback-returns-for-woocommerce' ) . '</p>';
				break;

			case 'pro_exchanges':
				$unlock = self::pro_unlock( 'exchanges' );

				echo '<div class="returnos-locked-row" id="returnos-exchanges">';
				echo '<p class="returnos-locked-row__text">' . esc_html__( 'Let customers swap for another size, color or any product in the shop, with price differences charged or refunded for you.', 'boxback-returns-for-woocommerce' ) . '</p>';
				echo self::unlock_button( $unlock, 'button returnos-locked__cta', true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside.
				echo '</div>';
				break;

			case 'reasons':
				printf(
					'<textarea rows="6" class="large-text code" name="%s">%s</textarea>',
					esc_attr( $name ),
					esc_textarea( implode( "\n", (array) $value ) )
				);
				echo '<p class="description">' . esc_html__( 'One reason per line. Customers pick from this list.', 'boxback-returns-for-woocommerce' ) . '</p>';
				break;

			case 'return_address':
				printf(
					'<textarea rows="4" class="large-text" name="%s">%s</textarea>',
					esc_attr( $name ),
					esc_textarea( $value )
				);
				echo '<p class="description">' . esc_html__( 'Included in the approval email so the customer knows where to send the parcel.', 'boxback-returns-for-woocommerce' ) . '</p>';
				break;

			case 'withdrawal':
				printf(
					'<label class="returnos-toggle"><input type="checkbox" role="switch" name="%s" value="yes" %s /> <span class="returnos-toggle__text">%s</span></label>',
					esc_attr( $name ),
					checked( ReturnOS_Withdrawal::enabled(), true, false ),
					esc_html__( 'Show "Withdraw from contract here" on every page, in order emails and on orders, as EU law requires since 19 June 2026.', 'boxback-returns-for-woocommerce' )
				);
				echo '<p class="description">' . esc_html__( 'Customers withdraw without a reason, a login or your approval, and get an emailed confirmation. On by default for stores based in the EU.', 'boxback-returns-for-woocommerce' ) . '</p>';
				break;

			case 'auto_approve':
				printf(
					'<label class="returnos-toggle"><input type="checkbox" role="switch" name="%s" value="yes" %s /> <span class="returnos-toggle__text">%s</span></label>',
					esc_attr( $name ),
					checked( 'yes', $value, false ),
					esc_html__( 'Approve new return requests as soon as they arrive.', 'boxback-returns-for-woocommerce' )
				);
				echo '<p class="description">' . esc_html__( 'Approval only: you still pay out from the request once the parcel is back. EU withdrawals and orders with subscriptions or bookings always wait for you.', 'boxback-returns-for-woocommerce' ) . '</p>';
				break;

			case 'store_credit':
				printf(
					'<label class="returnos-toggle"><input type="checkbox" role="switch" name="%s" value="yes" %s /> <span class="returnos-toggle__text">%s</span></label>',
					esc_attr( $name ),
					checked( 'yes', $value, false ),
					esc_html__( 'Let customers choose store credit instead of a refund.', 'boxback-returns-for-woocommerce' )
				);
				echo '<p class="description">' . esc_html__( 'Issued as a one-use coupon for the refund amount, locked to the customer\'s email address.', 'boxback-returns-for-woocommerce' ) . '</p>';

				if ( ! wc_coupons_enabled() ) {
					printf(
						'<p class="description returnos-field-warning">%s <a href="%s">%s</a></p>',
						esc_html__( 'Coupons are turned off in WooCommerce, so store credit is hidden from customers.', 'boxback-returns-for-woocommerce' ),
						esc_url( admin_url( 'admin.php?page=wc-settings&tab=general' ) ),
						esc_html__( 'Turn coupons on', 'boxback-returns-for-woocommerce' )
					);
				}
				break;

			case 'allow_photo':
			case 'delete_data':
				printf(
					'<label class="returnos-toggle"><input type="checkbox" role="switch" name="%s" value="yes" %s /> <span class="returnos-toggle__text">%s</span></label>',
					esc_attr( $name ),
					checked( 'yes', $value, false ),
					'allow_photo' === $key
						? esc_html__( 'Let customers attach a photo (JPG, PNG or WebP, up to 5 MB).', 'boxback-returns-for-woocommerce' )
						: esc_html__( 'Remove all return requests and settings when the plugin is deleted.', 'boxback-returns-for-woocommerce' )
				);
				break;

			default:
				if ( 'exchange_mode' === $key ) {
					// Where links to the exchange settings land.
					echo '<span id="returnos-exchanges" class="returnos-anchor"></span>';
				}

				/**
				 * Draw a settings field core does not know (one added by
				 * `returnos_settings_fields`).
				 *
				 * @param string $key   Setting key.
				 * @param mixed  $value Stored value.
				 * @param string $name  Input name.
				 */
				do_action( 'returnos_render_settings_field', $key, $value, $name );
				break;
		}
	}

	/**
	 * Product categories as ticked chips, with a filter box once the list is
	 * long. Boxback Pro uses it too, so its lists look the same.
	 *
	 * @param string    $name     Input name, ending in [].
	 * @param WP_Term[] $terms    Terms.
	 * @param int[]     $selected Ticked term IDs.
	 * @param string    $legend   What the list is, for screen readers.
	 */
	public static function render_term_chips( $name, array $terms, array $selected, $legend ) {
		$selected = array_map( 'absint', $selected );

		echo '<div class="returnos-picker" data-returnos-picker>';

		if ( count( $terms ) > 8 ) {
			printf(
				'<input type="search" class="returnos-picker__search" placeholder="%1$s" aria-label="%1$s" data-returnos-picker-search hidden />',
				esc_attr__( 'Filter categories', 'boxback-returns-for-woocommerce' )
			);
		}

		echo '<fieldset class="returnos-chips"><legend class="screen-reader-text">' . esc_html( $legend ) . '</legend>';

		foreach ( $terms as $term ) {
			printf(
				'<label class="returnos-chip"><input type="checkbox" name="%s" value="%d" %s /> <span>%s</span></label>',
				esc_attr( $name ),
				(int) $term->term_id,
				checked( in_array( (int) $term->term_id, $selected, true ), true, false ),
				esc_html( $term->name )
			);
		}

		echo '</fieldset></div>';
	}

	/**
	 * Sanitise the settings array.
	 *
	 * @param mixed $input Raw submitted values.
	 * @return array
	 */
	public static function sanitize_settings( $input ) {
		$stored = get_option( 'returnos_settings' );

		if ( is_array( $stored ) && self::settings_post_cut_short() ) {
			self::report_cut_short();
			return $stored;
		}

		$input    = is_array( $input ) ? $input : array();
		$statuses = array_map(
			static function ( $status ) {
				return str_replace( 'wc-', '', $status );
			},
			array_keys( wc_get_order_statuses() )
		);

		// The form posts one reason per line. A list arrives too: WordPress runs
		// this sanitiser twice on an option's first save (update_option() hands
		// the cleaned value to add_option(), which sanitises again), and casting
		// that list to a string would save the single reason "Array".
		$reasons = isset( $input['reasons'] ) ? $input['reasons'] : array();
		$reasons = is_array( $reasons ) ? $reasons : preg_split( '/\R/', (string) $reasons );
		$reasons = array_values( array_filter( array_map( 'sanitize_text_field', array_map( 'trim', (array) $reasons ) ) ) );

		$clean = array(
			'window_days'         => isset( $input['window_days'] ) ? max( 0, absint( $input['window_days'] ) ) : 30,
			'payout_days'         => isset( $input['payout_days'] ) ? max( 0, absint( $input['payout_days'] ) ) : 5,
			'eligible_statuses'   => array_values( array_intersect( $statuses, array_map( 'sanitize_key', (array) ( isset( $input['eligible_statuses'] ) ? $input['eligible_statuses'] : array() ) ) ) ),
			'excluded_categories' => array_values( array_map( 'absint', (array) ( isset( $input['excluded_categories'] ) ? $input['excluded_categories'] : array() ) ) ),
			'reasons'             => $reasons,
			'return_address'      => isset( $input['return_address'] ) ? sanitize_textarea_field( $input['return_address'] ) : '',
			'allow_photo'         => isset( $input['allow_photo'] ) && 'yes' === $input['allow_photo'] ? 'yes' : 'no',
			'auto_approve'        => isset( $input['auto_approve'] ) && 'yes' === $input['auto_approve'] ? 'yes' : 'no',
			'store_credit'        => isset( $input['store_credit'] ) && 'yes' === $input['store_credit'] ? 'yes' : 'no',
			'withdrawal'          => isset( $input['withdrawal'] ) && 'yes' === $input['withdrawal'] ? 'yes' : 'no',
			'delete_data'         => isset( $input['delete_data'] ) && 'yes' === $input['delete_data'] ? 'yes' : 'no',
		);

		// Settings an add-on saved (Boxback Pro's exchange settings, say) stay
		// as stored while the add-on is off, so turning it back on finds them.
		// Only stored values carry over, never submitted ones.
		$stored = get_option( 'returnos_settings', array() );

		foreach ( is_array( $stored ) ? $stored : array() as $key => $value ) {
			if ( ! array_key_exists( $key, $clean ) ) {
				$clean[ $key ] = $value;
			}
		}

		/**
		 * The settings as they will be saved, for fields added by
		 * `returnos_settings_fields` to keep their values.
		 *
		 * @param array $clean Sanitized settings.
		 * @param array $input Raw submitted values.
		 */
		$filtered = apply_filters( 'returnos_sanitize_settings', $clean, $input );

		return is_array( $filtered ) ? $filtered : $clean;
	}
}
