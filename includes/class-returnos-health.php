<?php
/**
 * Environment diagnostics.
 *
 * Refusing clearly beats half-working: an environment problem named on a settings
 * page is a support thread, the same problem discovered at the first refund is a
 * one-star review. Nothing here ever leaves the site.
 *
 * @package ReturnOS
 */

defined( 'ABSPATH' ) || exit;

/**
 * Collects and grades the things that break returns.
 */
class ReturnOS_Health {

	/**
	 * Plugins known to change what an order means.
	 *
	 * Multi-currency switchers make refund amounts ambiguous; subscriptions and
	 * bundles restructure line items.
	 *
	 * @var array<string,string>
	 */
	const CONFLICTS = array(
		'woocommerce-subscriptions/woocommerce-subscriptions.php' => 'WooCommerce Subscriptions',
		'woocommerce-product-bundles/woocommerce-product-bundles.php' => 'WooCommerce Product Bundles',
		'woocommerce-currency-switcher/index.php' => 'WooCommerce Currency Switcher (WOOCS)',
		'woocommerce-aelia-currencyswitcher/woocommerce-aelia-currencyswitcher.php' => 'Aelia Currency Switcher',
	);

	/**
	 * Gather everything worth knowing about this environment.
	 *
	 * Returns plain data so the same array can be rendered or copied into a
	 * support thread without touching this method.
	 *
	 * @return array
	 */
	public static function collect() {
		return array(
			'plugin_version'     => RETURNOS_VERSION,
			'db_version'         => (int) get_option( 'returnos_db_version' ),
			'php_version'        => PHP_VERSION,
			'wp_version'         => get_bloginfo( 'version' ),
			'wc_version'         => defined( 'WC_VERSION' ) ? WC_VERSION : '',
			'hpos'               => self::hpos_enabled(),
			'permalinks'         => get_option( 'permalink_structure' ),
			'currency'           => get_woocommerce_currency(),
			'prices_include_tax' => wc_prices_include_tax(),
			'taxes_enabled'      => wc_tax_enabled(),
			// Store credit is issued as a WooCommerce coupon. With coupons switched
			// off, the shopper is handed a code that checkout will not accept.
			'coupons_enabled'    => wc_coupons_enabled(),
			// The merchant's EU withdrawal setting.
			'withdrawal'         => ReturnOS_Withdrawal::enabled(),
			'cron_disabled'      => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
			'timezone'           => wp_timezone_string(),
			'gateways'           => self::gateways(),
			'conflicts'          => self::conflicts(),
			'open_requests'      => self::open_requests(),
			'home_url'           => home_url(),
		);
	}

	/**
	 * Grade the environment and describe anything that needs attention.
	 *
	 * @return array<int,array{level:string,label:string,detail:string}>
	 */
	public static function checks() {
		$data   = self::collect();
		$checks = array();

		$checks[] = array(
			'level'  => $data['permalinks'] ? 'ok' : 'error',
			'label'  => __( 'Permalinks', 'boxback-returns-for-woocommerce' ),
			'detail' => $data['permalinks']
				? __( 'Pretty permalinks are on, so the Returns page works.', 'boxback-returns-for-woocommerce' )
				: __( 'Permalinks are set to Plain, which stops the Returns page on My Account from loading. Set Settings → Permalinks to any other option.', 'boxback-returns-for-woocommerce' ),
		);

		$refundable = array_filter(
			$data['gateways'],
			static function ( $gateway ) {
				return $gateway['supports_refunds'];
			}
		);

		$checks[] = array(
			'level'  => $refundable ? 'ok' : 'warning',
			'label'  => __( 'Payment gateways', 'boxback-returns-for-woocommerce' ),
			'detail' => $refundable
				? sprintf(
					/* translators: %s: comma-separated gateway names */
					__( 'These gateways can refund automatically: %s. Others fall back to a manual payout task.', 'boxback-returns-for-woocommerce' ),
					implode( ', ', wp_list_pluck( $refundable, 'title' ) )
				)
				: __( 'No active gateway can refund through its API, so every refund becomes a manual payout task. That is a supported flow, not an error.', 'boxback-returns-for-woocommerce' ),
		);

		$checks[] = array(
			'level'  => $data['conflicts'] ? 'warning' : 'ok',
			'label'  => __( 'Other plugins', 'boxback-returns-for-woocommerce' ),
			'detail' => $data['conflicts']
				? sprintf(
					/* translators: %s: comma-separated plugin names */
					__( 'These plugins change how orders and prices work, so refund amounts on affected orders need checking by hand: %s.', 'boxback-returns-for-woocommerce' ),
					implode( ', ', $data['conflicts'] )
				)
				: __( 'No plugins known to interfere with refund amounts are active.', 'boxback-returns-for-woocommerce' ),
		);

		$checks[] = array(
			'level'  => 'ok',
			'label'  => __( 'Order storage', 'boxback-returns-for-woocommerce' ),
			'detail' => $data['hpos']
				? __( 'High-Performance Order Storage is on. Fully supported.', 'boxback-returns-for-woocommerce' )
				: __( 'Orders are stored in posts. Fully supported.', 'boxback-returns-for-woocommerce' ),
		);

		$page = ReturnOS_Guest::page_url();

		$checks[] = array(
			'level'  => '' !== $page ? 'ok' : 'warning',
			'label'  => __( 'Returns page', 'boxback-returns-for-woocommerce' ),
			'detail' => '' !== $page
				? sprintf(
					/* translators: %s: page address */
					__( 'Customers without an account start returns at %s.', 'boxback-returns-for-woocommerce' ),
					$page
				)
				: __( 'The Start a return page is missing, so customers without an account cannot start a return. Deactivate and reactivate the plugin to create it again.', 'boxback-returns-for-woocommerce' ),
		);

		if ( 'yes' === returnos_setting( 'store_credit' ) ) {
			$checks[] = array(
				'level'  => $data['coupons_enabled'] ? 'ok' : 'warning',
				'label'  => __( 'Store credit', 'boxback-returns-for-woocommerce' ),
				'detail' => $data['coupons_enabled']
					? __( 'Store credit is on and WooCommerce coupons are enabled, so customers can choose it.', 'boxback-returns-for-woocommerce' )
					: __( 'Store credit is on, but coupons are turned off in WooCommerce → Settings → General, so customers are not offered it. Turn coupons on, or turn store credit off in the Settings tab.', 'boxback-returns-for-woocommerce' ),
			);
		}

		if ( ReturnOS_Withdrawal::core_enabled() && ReturnOS_Withdrawal::enabled() ) {
			$checks[] = array(
				'level'  => 'warning',
				'label'  => __( 'Withdrawal button', 'boxback-returns-for-woocommerce' ),
				'detail' => __( "WooCommerce's own withdrawal form is on as well as this plugin's, so customers see two. Turn one off. This plugin's opens the request for you; WooCommerce's only sends an email.", 'boxback-returns-for-woocommerce' ),
			);
		}

		return $checks;
	}

	/**
	 * Whether WooCommerce is using custom order tables.
	 *
	 * @return bool
	 */
	public static function hpos_enabled() {
		if ( ! class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class ) ) {
			return false;
		}

		return \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}

	/**
	 * Active gateways and whether each can refund through its API.
	 *
	 * @return array<int,array{id:string,title:string,supports_refunds:bool}>
	 */
	public static function gateways() {
		$out = array();

		if ( ! function_exists( 'WC' ) || ! WC()->payment_gateways() ) {
			return $out;
		}

		foreach ( WC()->payment_gateways()->get_available_payment_gateways() as $gateway ) {
			$out[] = array(
				'id'               => $gateway->id,
				'title'            => $gateway->get_title(),
				'supports_refunds' => (bool) $gateway->supports( 'refunds' ),
			);
		}

		return $out;
	}

	/**
	 * Names of active plugins from the known-conflict list.
	 *
	 * @return string[]
	 */
	public static function conflicts() {
		$found = array();

		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		foreach ( self::CONFLICTS as $file => $name ) {
			if ( is_plugin_active( $file ) ) {
				$found[] = $name;
			}
		}

		// WooCommerce Multilingual is the translation add-on every WPML shop runs,
		// and most of them sell in one currency. Only its multi-currency mode changes
		// what an order's totals mean, so only that is reported, as a warning.
		if ( function_exists( 'wcml_is_multi_currency_on' ) && wcml_is_multi_currency_on() ) {
			$found[] = 'WooCommerce Multilingual multi-currency';
		}

		return $found;
	}

	/**
	 * Number of requests not yet in a final state.
	 *
	 * A status is final when the state machine allows no move out of it
	 * (completed, rejected, cancelled). Every other one, from pending through
	 * paying, awaiting payout or payment and needs review, is still open.
	 *
	 * @return int
	 */
	public static function open_requests() {
		$counts = ReturnOS_Request::count_by_status();

		return (int) array_sum( array_intersect_key( $counts, ReturnOS_Request::TRANSITIONS ) );
	}
}
