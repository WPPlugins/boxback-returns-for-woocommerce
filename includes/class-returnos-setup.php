<?php
/**
 * The first-run setup: a few questions, one per screen, that fill in the
 * settings a new store should look at before the first return arrives.
 *
 * Every answer lands in the same `returnos_settings` option the Settings tab
 * saves, through the same sanitiser. Nothing here is a new setting.
 *
 * @package ReturnOS
 */

defined( 'ABSPATH' ) || exit;

/**
 * ReturnOS_Setup.
 */
class ReturnOS_Setup {

	/**
	 * Hidden admin page slug.
	 *
	 * @var string
	 */
	const PAGE = 'returnos-setup';

	/**
	 * Option holding the setup's state: pending, done or skipped. Absent on
	 * stores that had settings before the setup existed, which never see it.
	 *
	 * @var string
	 */
	const STATE_OPTION = 'returnos_setup_state';

	/**
	 * Transient set on activation, read once on the next admin page.
	 *
	 * @var string
	 */
	const REDIRECT_TRANSIENT = 'returnos_setup_redirect';

	/**
	 * Save action, also the nonce action.
	 *
	 * @var string
	 */
	const SAVE_ACTION = 'returnos_setup_save';

	/**
	 * Skip action, also the nonce action.
	 *
	 * @var string
	 */
	const SKIP_ACTION = 'returnos_setup_skip';

	/**
	 * The setting keys the setup may change. Only the ones the form says it
	 * asked (`asked[]`) are touched.
	 *
	 * @var string[]
	 */
	const KEYS = array( 'window_days', 'return_address', 'store_credit', 'allow_photo', 'auto_approve', 'excluded_categories', 'withdrawal' );

	/**
	 * Window presets offered as chips, in days. Zero is "no limit".
	 *
	 * @var int[]
	 */
	const WINDOWS = array( 14, 30, 60, 90, 0 );

	/**
	 * The page hook, once registered.
	 *
	 * @var string
	 */
	private static $hook = '';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_redirect' ) );
		add_action( 'admin_post_' . self::SAVE_ACTION, array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_' . self::SKIP_ACTION, array( __CLASS__, 'handle_skip' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_filter( 'admin_body_class', array( __CLASS__, 'body_class' ) );
	}

	/**
	 * The setup's state.
	 *
	 * @return string pending, done, skipped, or '' when it was never offered.
	 */
	public static function state() {
		$state = get_option( self::STATE_OPTION, '' );

		return in_array( $state, array( 'pending', 'done', 'skipped' ), true ) ? $state : '';
	}

	/**
	 * Admin URL of the setup screen.
	 *
	 * @param array $args Extra query args.
	 * @return string
	 */
	public static function url( $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * On activation: a store that never ran the plugin and has no settings is
	 * new, so offer the setup and open it once. Everyone else is left alone.
	 *
	 * @param int $from The stored database version before this activation, 0
	 *                  when the plugin never ran here.
	 */
	public static function on_activate( $from = 0 ) {
		if ( '' !== self::state() ) {
			return;
		}

		// An earlier version ran here, maybe for months on the defaults, which
		// leaves no settings option behind. Reactivating it is not a new store.
		if ( (int) $from > 0 ) {
			return;
		}

		// An explicit default, so the one register_setting() supplies for a
		// missing option does not read as saved settings.
		if ( null !== get_option( 'returnos_settings', null ) ) {
			return;
		}

		update_option( self::STATE_OPTION, 'pending', false );

		// A WP-CLI activation has nobody to send anywhere.
		if ( ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			set_transient( self::REDIRECT_TRANSIENT, 1, 5 * MINUTE_IN_SECONDS );
		}
	}

	/**
	 * Open the setup once, on the first admin page after a single activation.
	 */
	public static function maybe_redirect() {
		if ( false === get_transient( self::REDIRECT_TRANSIENT ) ) {
			return;
		}

		// Someone else's page load, or a form being posted (admin_init runs on
		// admin-post.php too): leave the one chance for the merchant's next page.
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';

		if ( 'GET' !== $method || wp_doing_ajax() || ! current_user_can( ReturnOS_Admin::CAP ) ) {
			return;
		}

		// Whatever happens next, this was the one chance.
		delete_transient( self::REDIRECT_TRANSIENT );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only: WordPress's own marker of a bulk activation.
		$bulk = isset( $_GET['activate-multi'] );

		if ( $bulk || is_network_admin() || 'pending' !== self::state() ) {
			return;
		}

		wp_safe_redirect( self::url() );
		exit;
	}

	/**
	 * Register the hidden page.
	 */
	public static function menu() {
		self::$hook = (string) add_submenu_page(
			'',
			__( 'Set up Boxback', 'boxback-returns-for-woocommerce' ),
			'',
			ReturnOS_Admin::CAP,
			self::PAGE,
			array( __CLASS__, 'render' )
		);

		if ( self::$hook ) {
			add_action( 'load-' . self::$hook, array( __CLASS__, 'set_title' ) );
		}
	}

	/**
	 * A hidden page has no menu entry, so wp-admin cannot find its title.
	 */
	public static function set_title() {
		global $title;

		$title = __( 'Set up Boxback', 'boxback-returns-for-woocommerce' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The admin header reads this global; a hidden page has no other way to name itself.
	}

	/**
	 * Whether the current screen is the setup.
	 *
	 * @return bool
	 */
	private static function on_screen() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		return $screen && false !== strpos( (string) $screen->id, self::PAGE );
	}

	/**
	 * Hide the admin menu around the setup, so it reads as one focused task.
	 *
	 * @param string $classes Body classes.
	 * @return string
	 */
	public static function body_class( $classes ) {
		return self::on_screen() ? $classes . ' returnos-setup-screen' : $classes;
	}

	/**
	 * Styles and script, on the setup screen only.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public static function enqueue( $hook ) {
		if ( false === strpos( (string) $hook, self::PAGE ) ) {
			return;
		}

		wp_enqueue_style( 'returnos-tokens', RETURNOS_URL . 'assets/tokens.css', array(), RETURNOS_VERSION );
		wp_enqueue_style( 'returnos-setup', RETURNOS_URL . 'assets/setup.css', array( 'returnos-tokens' ), RETURNOS_VERSION );
		wp_enqueue_script(
			'returnos-setup',
			RETURNOS_URL . 'assets/setup.js',
			array(),
			RETURNOS_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_localize_script(
			'returnos-setup',
			'returnosSetup',
			array(
				/* translators: 1: current step number, 2: number of steps */
				'stepOf' => __( 'Step %1$s of %2$s', 'boxback-returns-for-woocommerce' ),
			)
		);
	}

	/**
	 * The card above the queue while the setup is still pending.
	 */
	public static function render_card() {
		if ( 'pending' !== self::state() || ! current_user_can( ReturnOS_Admin::CAP ) ) {
			return;
		}

		echo '<section class="returnos-card returnos-setup-card">';
		echo '<div class="returnos-setup-card__body">';
		echo '<h2 class="returnos-card__title">' . esc_html__( 'Finish setting up returns', 'boxback-returns-for-woocommerce' ) . '</h2>';
		echo '<p>' . esc_html__( 'A few quick questions: your return window, where parcels go, and what customers can choose. About two minutes.', 'boxback-returns-for-woocommerce' ) . '</p>';
		echo '</div>';
		printf(
			'<a class="button button-primary returnos-setup-card__cta" href="%s">%s</a>',
			esc_url( self::url() ),
			esc_html__( 'Start setup', 'boxback-returns-for-woocommerce' )
		);
		echo '</section>';
	}

	/**
	 * The store's own address, as WooCommerce formats it, one line each.
	 *
	 * @return string
	 */
	public static function store_address() {
		if ( ! function_exists( 'WC' ) || ! WC()->countries ) {
			return '';
		}

		$countries = WC()->countries;
		$parts     = array(
			'company'   => get_bloginfo( 'name' ),
			'address_1' => $countries->get_base_address(),
			'address_2' => $countries->get_base_address_2(),
			'city'      => $countries->get_base_city(),
			'state'     => $countries->get_base_state(),
			'postcode'  => $countries->get_base_postcode(),
			'country'   => $countries->get_base_country(),
		);

		if ( '' === trim( $parts['address_1'] . $parts['city'] . $parts['postcode'] ) ) {
			return '';
		}

		$formatted = $countries->get_formatted_address( $parts, "\n" );
		$lines     = array_filter( array_map( 'trim', explode( "\n", wp_strip_all_tags( html_entity_decode( $formatted, ENT_QUOTES, get_bloginfo( 'charset' ) ) ) ) ) );

		return implode( "\n", $lines );
	}

	/**
	 * Whether the store's base country is in the EU.
	 *
	 * @return bool
	 */
	private static function in_eu() {
		if ( ! function_exists( 'WC' ) || ! WC()->countries ) {
			return false;
		}

		return in_array( WC()->countries->get_base_country(), WC()->countries->get_european_union_countries(), true );
	}

	/**
	 * Draw the setup, or its finish screen after a save.
	 */
	public static function render() {
		if ( ! current_user_can( ReturnOS_Admin::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to manage returns.', 'boxback-returns-for-woocommerce' ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only: which screen to show.
		$finished = isset( $_GET['done'] ) && 'done' === self::state();

		if ( $finished ) {
			$page_id = (int) get_option( ReturnOS_Install::PAGE_OPTION );
			$link    = $page_id ? get_permalink( $page_id ) : '';

			returnos_get_template(
				'admin/setup-done.php',
				array(
					'checks'       => ReturnOS_Health::checks(),
					'queue_url'    => ReturnOS_Admin::tab_url(),
					'settings_url' => ReturnOS_Admin::tab_url( 'settings' ),
					'page_url'     => $link ? $link : '',
					'has_pro'      => ReturnOS_Admin::pro_active(),
				)
			);
			return;
		}

		$address = trim( (string) returnos_setting( 'return_address', '' ) );
		$terms   = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
				// WooCommerce's catch-all "Uncategorized" is never a real choice.
				'exclude'    => array( (int) get_option( 'default_product_cat', 0 ) ),
			)
		);

		returnos_get_template(
			'admin/setup.php',
			array(
				'window'          => (int) returnos_setting( 'window_days' ),
				'windows'         => self::WINDOWS,
				'address'         => '' !== $address ? $address : self::store_address(),
				'prefilled'       => '' === $address,
				'store_credit'    => 'yes' === returnos_setting( 'store_credit' ),
				'allow_photo'     => 'yes' === returnos_setting( 'allow_photo' ),
				'auto_approve'    => 'yes' === returnos_setting( 'auto_approve' ),
				'excluded'        => array_map( 'absint', (array) returnos_setting( 'excluded_categories', array() ) ),
				'categories'      => is_wp_error( $terms ) ? array() : $terms,
				'withdrawal'      => ReturnOS_Withdrawal::enabled(),
				'in_eu'           => self::in_eu(),
				'core_withdrawal' => ReturnOS_Withdrawal::core_enabled(),
				'coupons_on'      => wc_coupons_enabled(),
				'has_pro'         => ReturnOS_Admin::pro_active(),
				// Boxback Pro draws its exchange settings in this Settings card.
				'exchange_url'    => ReturnOS_Admin::tab_url( 'settings' ) . '#returnos-exchanges',
				'queue_url'       => ReturnOS_Admin::tab_url(),
				'save_action'     => self::SAVE_ACTION,
				'skip_action'     => self::SKIP_ACTION,
				'first_time'      => 'pending' === self::state(),
			)
		);
	}

	/**
	 * The stored settings, in the shape the settings form posts them, so the
	 * sanitiser that runs on save sees every key it knows. Missing keys would
	 * be reset to empty (eligible statuses, say).
	 *
	 * @return array
	 */
	private static function stored_as_input() {
		$stored = get_option( 'returnos_settings', array() );
		$input  = array_merge( returnos_default_settings(), is_array( $stored ) ? $stored : array() );

		$input['reasons'] = implode( "\n", (array) $input['reasons'] );

		if ( ! isset( $input['withdrawal'] ) ) {
			$input['withdrawal'] = ReturnOS_Withdrawal::enabled() ? 'yes' : 'no';
		}

		return $input;
	}

	/**
	 * Lay the setup's answers over the stored settings.
	 *
	 * @param array $answers The posted `returnos_setup` array, unslashed.
	 * @return array Form-shaped input for the settings sanitiser.
	 */
	public static function build_input( array $answers ) {
		$input = self::stored_as_input();
		$asked = array_intersect( self::KEYS, array_map( 'sanitize_key', (array) ( isset( $answers['asked'] ) ? $answers['asked'] : array() ) ) );

		foreach ( $asked as $key ) {
			$value = isset( $answers[ $key ] ) ? $answers[ $key ] : null;

			switch ( $key ) {
				case 'window_days':
					if ( 'custom' === $value ) {
						$value = isset( $answers['window_days_custom'] ) ? $answers['window_days_custom'] : null;
					}

					// 0 is "no limit" (a chip of its own); anything else must be
					// a whole number of days up to ten years. Otherwise the
					// stored window stays.
					if ( is_scalar( $value ) && preg_match( '/^\d{1,4}$/', trim( (string) $value ) ) ) {
						$days = (int) $value;

						if ( $days <= 3650 ) {
							$input['window_days'] = $days;
						}
					}
					break;

				case 'return_address':
					$input['return_address'] = sanitize_textarea_field( (string) $value );
					break;

				case 'excluded_categories':
					$picked = array_values( array_filter( array_map( 'absint', (array) $value ) ) );

					// The setup leaves out WooCommerce's "Uncategorized", which
					// Settings lists. An exclusion made there is kept.
					$default = (int) get_option( 'default_product_cat', 0 );

					if ( $default && in_array( $default, array_map( 'absint', (array) $input['excluded_categories'] ), true ) ) {
						$picked[] = $default;
					}

					$input['excluded_categories'] = array_values( array_unique( $picked ) );
					break;

				default:
					// The yes/no questions. An unticked box posts nothing.
					$input[ $key ] = 'yes' === $value ? 'yes' : 'no';
					break;
			}
		}

		return $input;
	}

	/**
	 * Save the answers, then show the finish screen.
	 */
	public static function handle_save() {
		if ( ! current_user_can( ReturnOS_Admin::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to manage returns.', 'boxback-returns-for-woocommerce' ) );
		}

		check_admin_referer( self::SAVE_ACTION );

		// Cleaned on the way in (textarea rules keep the address's line breaks),
		// then checked key by key in build_input() and by the settings sanitiser.
		$answers = isset( $_POST['returnos_setup'] ) && is_array( $_POST['returnos_setup'] ) ? map_deep( wp_unslash( $_POST['returnos_setup'] ), 'sanitize_textarea_field' ) : array();
		$input   = self::build_input( $answers );

		// The sanitiser registered with the setting runs inside update_option().
		// Outside admin_init (a direct call) it may not be registered yet, so
		// make sure it is: saving form-shaped input raw would break the option.
		if ( ! has_filter( 'sanitize_option_returnos_settings' ) ) {
			ReturnOS_Admin::register_settings();
		}

		update_option( 'returnos_settings', $input );

		// Store credit is a coupon: with coupons off it hides itself, so the
		// setup offers to turn them on. Only on an explicit tick.
		// Coupons are a WooCommerce setting, so they need WooCommerce's own capability.
		if ( 'yes' === returnos_setting( 'store_credit' ) && isset( $answers['enable_coupons'] ) && 'yes' === $answers['enable_coupons'] && current_user_can( 'manage_woocommerce' ) ) {
			update_option( 'woocommerce_enable_coupons', 'yes' );
		}

		update_option( self::STATE_OPTION, 'done', false );

		wp_safe_redirect( self::url( array( 'done' => 1 ) ) );
		exit;
	}

	/**
	 * Skip: keep the defaults and go to the queue.
	 */
	public static function handle_skip() {
		if ( ! current_user_can( ReturnOS_Admin::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to manage returns.', 'boxback-returns-for-woocommerce' ) );
		}

		check_admin_referer( self::SKIP_ACTION );

		if ( 'done' !== self::state() ) {
			update_option( self::STATE_OPTION, 'skipped', false );
		}

		wp_safe_redirect( ReturnOS_Admin::tab_url() );
		exit;
	}
}
