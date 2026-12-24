<?php
/**
 * The plugin's functions: settings, templates, notices and links.
 *
 * Apart from the main file so that file defines no function of its own:
 * PHP binds a file's top-level functions when it compiles the file, before
 * its first line runs, so the main file could not stand down for the old
 * Return OS plugin (same functions) if it declared any.
 *
 * @package ReturnOS
 */

defined( 'ABSPATH' ) || exit;

/**
 * Load the translations shipped in languages/.
 *
 * On `init`, not earlier: translating before then triggers WordPress 6.7's
 * just-in-time textdomain notice. Priority 0 so every other `init` callback
 * already sees them. Language packs from wordpress.org, when present, still win.
 */
function returnos_load_textdomain() {
	load_plugin_textdomain( 'boxback-returns-for-woocommerce', false, dirname( plugin_basename( RETURNOS_FILE ) ) . '/languages' );
}

/**
 * Whether the current admin screen may carry the plugin's notices: its own
 * screens, the Plugins screen and the Dashboard. Nowhere else.
 *
 * @return bool
 */
function returnos_is_notice_screen() {
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

	if ( ! $screen instanceof WP_Screen ) {
		return false;
	}

	if ( in_array( $screen->id, array( 'dashboard', 'plugins', 'options-permalink' ), true ) ) {
		return true;
	}

	return false !== strpos( (string) $screen->id, 'returnos' );
}

/**
 * Admin notice: WooCommerce is not active.
 */
function returnos_notice_missing_wc() {
	if ( ! returnos_is_notice_screen() ) {
		return;
	}

	echo '<div class="notice notice-error"><p>';
	echo esc_html__( 'Boxback needs WooCommerce to be installed and active.', 'boxback-returns-for-woocommerce' );
	echo '</p></div>';
}

/**
 * Admin notice: WooCommerce is below the supported floor.
 */
function returnos_notice_old_wc() {
	if ( ! returnos_is_notice_screen() ) {
		return;
	}

	echo '<div class="notice notice-error"><p>';
	printf(
		/* translators: 1: minimum WooCommerce version, 2: installed WooCommerce version */
		esc_html__( 'Boxback needs WooCommerce %1$s or newer. You are running %2$s.', 'boxback-returns-for-woocommerce' ),
		esc_html( RETURNOS_MIN_WC ),
		esc_html( WC()->version )
	);
	echo '</p></div>';
}

/**
 * Default settings.
 *
 * Deliberately untranslated: this runs before `init`, and translating that early
 * triggers WordPress 6.7's just-in-time textdomain notice. Merchants edit these anyway.
 *
 * @return array
 */
function returnos_default_settings() {
	return array(
		'window_days'         => 30,
		// Processing too: on many stores nothing ever moves an order to completed.
		'eligible_statuses'   => array( 'completed', 'processing' ),
		'excluded_categories' => array(),
		'reasons'             => array(
			'Wrong size or fit',
			'Damaged or faulty',
			'Not as described',
			'Changed my mind',
			'Wrong item received',
		),
		'return_address'      => '',
		'payout_days'         => 5,
		'allow_photo'         => 'yes',
		'delete_data'         => 'no',
		// Approve new requests on arrival. Never applies to exchanges,
		// subscriptions or bookings.
		'auto_approve'        => 'no',
		// Offer store credit (a one-use coupon). Hidden while coupons are off.
		'store_credit'        => 'yes',
	);
}

/**
 * Read one plugin setting.
 *
 * @param string $key      Setting key.
 * @param mixed  $fallback Value when the key is absent. Defaults to the shipped default.
 * @return mixed
 */
function returnos_setting( $key, $fallback = null ) {
	$defaults = returnos_default_settings();
	$settings = get_option( 'returnos_settings', array() );

	if ( isset( $settings[ $key ] ) && '' !== $settings[ $key ] ) {
		return $settings[ $key ];
	}

	if ( null !== $fallback ) {
		return $fallback;
	}

	return isset( $defaults[ $key ] ) ? $defaults[ $key ] : null;
}

/**
 * Locate a template, letting themes override it.
 *
 * Mirrors `wc_locate_template`'s convention: a theme may drop the file in
 * `yourtheme/boxback/<name>` to replace the bundled one. The folder the
 * plugin used before its rename, `yourtheme/return-os/<name>`, still works.
 *
 * @param string $name Path relative to the plugin's templates/ directory.
 * @return string Absolute path.
 */
function returnos_locate_template( $name ) {
	$override = locate_template( array( 'boxback/' . $name, 'return-os/' . $name ) );

	return $override ? $override : RETURNOS_PATH . 'templates/' . $name;
}

/**
 * Render a template with the given variables in scope.
 *
 * @param string $name Path relative to the plugin's templates/ directory.
 * @param array  $args Variables extracted into the template's scope.
 */
function returnos_get_template( $name, $args = array() ) {
	$file = returnos_locate_template( $name );

	if ( ! is_readable( $file ) ) {
		return;
	}

	if ( $args ) {
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Template scope, WooCommerce does the same.
		extract( $args, EXTR_SKIP );
	}

	include $file;
}

/**
 * The plugin's own events that wake WooCommerce's mailer.
 *
 * The first four pass ( $request, $order ); the rest pass ( $request_id ).
 *
 * @return string[]
 */
function returnos_email_actions() {
	return array(
		'returnos_request_created',
		'returnos_request_approved',
		'returnos_request_rejected',
		'returnos_return_link',
		'returnos_refund_issued',
		'returnos_manual_payout_pending',
		'returnos_credit_issued',
		'returnos_request_cancelled',
	);
}

/**
 * Human-readable label for a request status.
 *
 * @param string $status Status key.
 * @return string
 */
function returnos_status_label( $status ) {
	$labels = array(
		'pending'          => __( 'Pending', 'boxback-returns-for-woocommerce' ),
		'approved'         => __( 'Approved', 'boxback-returns-for-woocommerce' ),
		'received'         => __( 'Received', 'boxback-returns-for-woocommerce' ),
		'paying'           => __( 'Paying out', 'boxback-returns-for-woocommerce' ),
		'awaiting_payout'  => __( 'Awaiting payout', 'boxback-returns-for-woocommerce' ),
		'awaiting_payment' => __( 'Awaiting payment', 'boxback-returns-for-woocommerce' ),
		'needs_review'     => __( 'Needs review', 'boxback-returns-for-woocommerce' ),
		'completed'        => __( 'Completed', 'boxback-returns-for-woocommerce' ),
		'rejected'         => __( 'Rejected', 'boxback-returns-for-woocommerce' ),
		'cancelled'        => __( 'Cancelled', 'boxback-returns-for-woocommerce' ),
	);

	return isset( $labels[ $status ] ) ? $labels[ $status ] : $status;
}

/**
 * Where a signed-in customer goes to start or follow a return: the Returns
 * endpoint on My Account.
 *
 * @return string
 */
function returnos_account_url() {
	return wc_get_account_endpoint_url( 'returns' );
}

/**
 * The shopper's status page for a request, linked from every customer email.
 *
 * Empty until a status page exists to fill it in.
 *
 * @param object $request Request row.
 * @return string
 */
function returnos_status_url( $request ) {
	/**
	 * The status page address for a request.
	 *
	 * @param string $url     Default ''.
	 * @param object $request Request row.
	 */
	return (string) apply_filters( 'returnos_status_url', '', $request );
}

/**
 * Admin URL for one request.
 *
 * Lives here rather than on ReturnOS_Admin because emails link to it from the
 * front end, where the admin class is never loaded.
 *
 * @param int $request_id Request ID.
 * @return string
 */
function returnos_admin_request_url( $request_id ) {
	return add_query_arg(
		array(
			'page'    => 'returnos-requests',
			'request' => (int) $request_id,
		),
		admin_url( 'admin.php' )
	);
}
