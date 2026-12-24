<?php
/**
 * Plugin Name:          Boxback Returns for WooCommerce
 * Plugin URI:           https://tryboxback.com
 * Description:          Returns, refunds and store credit, all inside WooCommerce. Shoppers file a return from their account or a guest link; you approve, send a label and pay it out from one queue in wp-admin. Free, no account, no outside service.
 * Version:              2.4.0
 * Author:               Boxback
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          boxback-returns-for-woocommerce
 * Domain Path:          /languages
 * Requires at least:    6.5
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * WC requires at least: 8.5
 * WC tested up to:      11.3
 *
 * @package ReturnOS
 */

defined( 'ABSPATH' ) || exit;

// Boxback was called Return OS, and stores that installed it from the old site
// still have it in its own folder. Both define the same classes, functions and
// constants, so they must never load in the same request. If the old plugin is
// active, it is switched off here and this request loads nothing more of
// Boxback: the old one carries this one request, Boxback every one after it.
// This file therefore declares no function of its own (PHP binds those before
// the first line runs): they live in includes/functions-returnos.php.
require_once __DIR__ . '/includes/class-returnos-rename.php';

if ( ReturnOS_Rename::stand_down( plugin_basename( __FILE__ ) ) ) {
	return;
}

define( 'RETURNOS_VERSION', '2.4.0' );
define( 'RETURNOS_DB_VERSION', 3 );
define( 'RETURNOS_FILE', __FILE__ );
define( 'RETURNOS_PATH', plugin_dir_path( __FILE__ ) );
define( 'RETURNOS_URL', plugin_dir_url( __FILE__ ) );

/** Minimum WooCommerce version. Below this the plugin stays inert rather than half-working. */
define( 'RETURNOS_MIN_WC', '8.5' );

// The hooks add-ons build on. 2: exchanges and the CSV export live in Boxback
// Pro; the policy hooks (credit, windows, final sale, payout default).
// 3: ReturnOS_Request::holds_lock() / forget_locks(), the request's
// manual_amount, and the returnos_refundable, returnos_manual_payout_parts,
// returnos_never_happened_refusal and returnos_database_has_get_lock filters.
// 4: Pro's settings live in the Returns screen: the returnos_pro_section_rules,
// _policies and _revenue actions, the returnos_pro_unlock filter, the Revenue
// kept tab and ReturnOS_Admin::render_term_chips().
define( 'RETURNOS_ADDON_API', 4 );

require_once RETURNOS_PATH . 'includes/class-returnos-install.php';

register_activation_hook( __FILE__, array( 'ReturnOS_Install', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'ReturnOS_Install', 'deactivate' ) );

/**
 * Declare HPOS (custom order tables) compatibility.
 *
 * Runs before WooCommerce boots. The plugin only ever touches orders through CRUD
 * accessors, so both storage modes work unchanged.
 */
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', RETURNOS_FILE, true );
		}
	}
);

require_once RETURNOS_PATH . 'includes/functions-returnos.php';

// The notice after taking over from Return OS, and the old plugin's row on the Plugins screen.
ReturnOS_Rename::init();

add_action( 'init', 'returnos_load_textdomain', 0 );

/**
 * Boot the plugin once WooCommerce is known to be present and recent enough.
 *
 * Silent partial function is what earns one-star reviews, so a failed check shows an
 * admin notice and loads nothing else.
 */
add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', 'returnos_notice_missing_wc' );
			return;
		}

		if ( version_compare( WC()->version, RETURNOS_MIN_WC, '<' ) ) {
			add_action( 'admin_notices', 'returnos_notice_old_wc' );
			return;
		}

		require_once RETURNOS_PATH . 'includes/class-returnos-request.php';
		require_once RETURNOS_PATH . 'includes/class-returnos-events.php';
		require_once RETURNOS_PATH . 'includes/class-returnos-refund.php';
		require_once RETURNOS_PATH . 'includes/interface-returnos-payout-handler.php';
		require_once RETURNOS_PATH . 'includes/class-returnos-payout-refund.php';
		require_once RETURNOS_PATH . 'includes/class-returnos-payout.php';
		require_once RETURNOS_PATH . 'includes/class-returnos-credit.php';
		require_once RETURNOS_PATH . 'includes/class-returnos-payout-credit.php';
		require_once RETURNOS_PATH . 'includes/class-returnos-restock.php';
		require_once RETURNOS_PATH . 'includes/class-returnos-figures.php';

		// Store credit joins the payout registry. Registered here, next to its
		// class. Exchanges are Boxback Pro's: it registers their handler.
		ReturnOS_Credit::init();
		ReturnOS_Restock::init();
		require_once RETURNOS_PATH . 'includes/class-returnos-orders.php';
		require_once RETURNOS_PATH . 'includes/class-returnos-account.php';
		require_once RETURNOS_PATH . 'includes/class-returnos-health.php';
		require_once RETURNOS_PATH . 'includes/class-returnos-privacy.php';
		require_once RETURNOS_PATH . 'includes/class-returnos-guest.php';
		require_once RETURNOS_PATH . 'includes/class-returnos-withdrawal.php';
		require_once RETURNOS_PATH . 'includes/class-returnos-status.php';
		require_once RETURNOS_PATH . 'includes/class-returnos-auto.php';

		ReturnOS_Install::maybe_upgrade();
		add_action( 'init', array( 'ReturnOS_Install', 'ensure_sweep' ), 99 );

		ReturnOS_Account::init();
		ReturnOS_Guest::init();
		ReturnOS_Status::init();
		ReturnOS_Withdrawal::init();
		ReturnOS_Privacy::init();
		ReturnOS_Auto::init();

		// Loaded always, not only in wp-admin: the sweep runs from Action Scheduler.
		ReturnOS_Payout::init();

		add_action( 'admin_notices', array( 'ReturnOS_Install', 'standalone_notice' ) );

		if ( is_admin() ) {
			require_once RETURNOS_PATH . 'includes/class-returnos-admin.php';
			require_once RETURNOS_PATH . 'includes/class-returnos-setup.php';
			ReturnOS_Admin::init();
			ReturnOS_Setup::init();
		}

		// class-returnos-emails.php is required inside this filter on purpose:
		// WC_Email does not exist until WooCommerce loads its mailer.
		add_filter(
			'woocommerce_email_classes',
			static function ( $emails ) {
				require_once RETURNOS_PATH . 'includes/class-returnos-emails.php';
				return ReturnOS_Emails::register( $emails );
			}
		);

		// Registered out here so WooCommerce hooks the plugin's events before the
		// mailer itself is ever loaded. WooCommerce turns each into a
		// `{action}_notification` call, which the email classes listen for.
		add_filter(
			'woocommerce_email_actions',
			static function ( $actions ) {
				return array_merge( $actions, returnos_email_actions() );
			}
		);

		add_action( 'woocommerce_email_after_order_table', array( 'ReturnOS_Account', 'order_email_footer_link' ), 10, 4 );
	}
);
