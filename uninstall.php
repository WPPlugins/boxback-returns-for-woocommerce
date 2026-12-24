<?php
/**
 * Uninstall.
 *
 * Return requests are part of a store's financial history, so they are removed
 * only when the merchant explicitly asked for it on the settings screen. What
 * runs in the background, and what the 1.x connection left, always goes.
 *
 * @package ReturnOS
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Boxback shares every option, table and job with the plugin it was before
// its rename, Return OS (folder return-os-for-woocommerce). While that one is
// still active, deleting Boxback leaves all of it to the old plugin.
// Found by its main file, in whatever folder it was unzipped to; an entry
// whose files are gone runs nothing, so it does not count.
$returnos_listed = array_merge(
	(array) get_option( 'active_plugins', array() ),
	is_multisite() ? array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) : array()
);

foreach ( $returnos_listed as $returnos_listed_plugin ) {
	if ( is_string( $returnos_listed_plugin ) && 'return-os-for-woocommerce.php' === basename( $returnos_listed_plugin ) && file_exists( WP_PLUGIN_DIR . '/' . $returnos_listed_plugin ) ) {
		return;
	}
}

// The main plugin file is not loaded during uninstall.
if ( ! defined( 'RETURNOS_PATH' ) ) {
	define( 'RETURNOS_PATH', __DIR__ . '/' );
}

require_once __DIR__ . '/includes/class-returnos-install.php';

global $wpdb;

ReturnOS_Install::unschedule_all();

// A 1.x store deleted without ever loading 2.0 still has its connection.
ReturnOS_Install::remove_legacy_connection();
delete_option( ReturnOS_Install::NOTICE_OPTION );
delete_option( ReturnOS_Install::SWEEP_CHECK_OPTION );
delete_option( 'returnos_replaced_notice' );

// Rate-limit counters from the guest link and withdrawal forms.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transients have no delete-by-prefix API.
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( '_transient_returnos_rl_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_returnos_rl_' ) . '%'
	)
);

$returnos_settings = get_option( 'returnos_settings', array() );

if ( empty( $returnos_settings['delete_data'] ) || 'yes' !== $returnos_settings['delete_data'] ) {
	return;
}

// Customer-uploaded photos.
$returnos_uploads = wp_upload_dir();
$returnos_dir     = trailingslashit( $returnos_uploads['basedir'] ) . 'returnos';

if ( is_dir( $returnos_dir ) ) {
	$returnos_files = glob( trailingslashit( $returnos_dir ) . '*' );

	foreach ( (array) $returnos_files as $returnos_file ) {
		if ( is_file( $returnos_file ) ) {
			wp_delete_file( $returnos_file );
		}
	}

	// The glob above skips dotfiles: the deny rule goes by name.
	if ( is_file( trailingslashit( $returnos_dir ) . '.htaccess' ) ) {
		wp_delete_file( trailingslashit( $returnos_dir ) . '.htaccess' );
	}

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- Removing our own directory; a non-empty one is simply left alone.
	@rmdir( $returnos_dir );
}

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Removing the plugin's own tables.
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}returnos_requests, {$wpdb->prefix}returnos_events" );

delete_option( 'returnos_settings' );
delete_option( 'returnos_db_version' );
delete_option( 'returnos_upload_guard' );
delete_option( 'returnos_setup_state' );

// The "Start a return" page stays, like WooCommerce's own pages: it is content
// the merchant may have edited or linked to. Only the pointer goes.
delete_option( 'returnos_page_id' );

// WooCommerce keeps each email's settings under its own option.
$returnos_emails = array(
	'request_received',
	'request_approved',
	'request_rejected',
	'new_request',
	'return_link',
	'refund_issued',
	'manual_payout_pending',
	'credit_issued',
	'exchange_payment_due',
	'exchange_placed',
	'request_cancelled',
);

foreach ( $returnos_emails as $returnos_email ) {
	delete_option( "woocommerce_returnos_{$returnos_email}_settings" );
}

foreach ( ReturnOS_Install::ROLES as $returnos_role_name ) {
	$returnos_role = get_role( $returnos_role_name );

	if ( $returnos_role ) {
		$returnos_role->remove_cap( 'manage_returnos' );
	}
}
