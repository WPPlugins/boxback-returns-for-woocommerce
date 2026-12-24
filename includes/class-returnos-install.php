<?php
/**
 * Activation, schema and capability management.
 *
 * @package ReturnOS
 */

defined( 'ABSPATH' ) || exit;

/**
 * Creates the tables, grants the capability, schedules the sweep, flushes
 * rewrites, and clears out what the 1.x connection to the hosted service left behind.
 */
class ReturnOS_Install {

	/**
	 * Options the 1.x connection to the 1.x hosted service kept.
	 *
	 * @var string[]
	 */
	const LEGACY_OPTIONS = array(
		'returnos_store_id',
		'returnos_shared_secret',
		'returnos_key_id',
		'returnos_webhook_id',
		'returnos_webhook_url',
		'returnos_portal_url',
		'returnos_site_fingerprint',
	);

	/**
	 * Option holding the one-time "runs entirely on your site" notice.
	 *
	 * @var string
	 */
	const NOTICE_OPTION = 'returnos_standalone_notice';

	/**
	 * Option recording which set of upload guard files this store has.
	 *
	 * @var string
	 */
	const GUARD_OPTION = 'returnos_upload_guard';

	/**
	 * The current set of upload guard files (2: index.php and .htaccess added
	 * to index.html). Bump it when guard_files() changes.
	 *
	 * @var int
	 */
	const GUARD_VERSION = 2;

	/**
	 * Action Scheduler group for everything the plugin schedules.
	 *
	 * Kept from the plugin's old name: scheduled actions on existing stores
	 * carry it.
	 *
	 * @var string
	 */
	const GROUP = 'return-os';

	/**
	 * The name the 1.x hosted service gave the webhook it created. Data on
	 * old stores, so it keeps the plugin's old name.
	 *
	 * @var string
	 */
	const LEGACY_WEBHOOK_NAME = 'Return OS';

	/**
	 * When ensure_sweep() last checked the sweep, as a Unix time.
	 *
	 * @var string
	 */
	const SWEEP_CHECK_OPTION = 'returnos_sweep_checked';

	/**
	 * The DB version maybe_upgrade() found before it ran, for the half that
	 * waits for `init`. Null when no upgrade ran in this request.
	 *
	 * @var int|null
	 */
	private static $upgraded_from = null;

	/**
	 * Roles that get the plugin's capability.
	 *
	 * @var string[]
	 */
	const ROLES = array( 'administrator', 'shop_manager' );

	/**
	 * The plugin's capability.
	 *
	 * @var string
	 */
	const CAP = 'manage_returnos';

	/**
	 * Option holding the ID of the public "Start a return" page.
	 *
	 * @var string
	 */
	const PAGE_OPTION = 'returnos_page_id';

	/**
	 * The shortcode that page carries. Guest returns and the EU withdrawal form.
	 *
	 * @var string
	 */
	const SHORTCODE = 'returnos_returns';

	/**
	 * Run on plugin activation.
	 *
	 * Activation never passes through maybe_upgrade() (plugins_loaded has already
	 * fired), so a 1.x install switched back on as 2.0 is cleaned up here too.
	 */
	public static function activate() {
		$from = (int) get_option( 'returnos_db_version' );

		// Before anything else can write settings: a store with none is new,
		// and gets the first-run setup.
		require_once RETURNOS_PATH . 'includes/class-returnos-setup.php';
		ReturnOS_Setup::on_activate( $from );

		self::create_table();
		self::add_caps();
		self::protect_upload_dir();
		update_option( self::GUARD_OPTION, self::GUARD_VERSION );
		self::backfill();

		update_option( 'returnos_db_version', RETURNOS_DB_VERSION );

		// The My Account endpoint is a rewrite rule, so it only exists after a flush.
		// Registering it here too covers activation before `init` has run ours.
		add_rewrite_endpoint( 'returns', self::endpoint_mask() );
		flush_rewrite_rules();

		if ( class_exists( 'WooCommerce' ) ) {
			self::remove_legacy_connection( $from );
			self::schedule_sweep();

			// Activation runs after `init`, so the page title can be translated here.
			self::create_page();
		}
	}

	/**
	 * Run on plugin deactivation: nothing of ours keeps running.
	 */
	public static function deactivate() {
		self::unschedule_all();

		flush_rewrite_rules();
	}

	/**
	 * Re-run the schema when the bundled DB version moves ahead of the stored one.
	 */
	public static function maybe_upgrade() {
		// Stores from before the upload folder had its deny rule get it once,
		// without a full upgrade (which would also re-create a deleted page).
		if ( self::GUARD_VERSION !== (int) get_option( self::GUARD_OPTION ) ) {
			self::protect_upload_dir();
			update_option( self::GUARD_OPTION, self::GUARD_VERSION );
		}

		$from = (int) get_option( 'returnos_db_version' );

		if ( RETURNOS_DB_VERSION === $from ) {
			return;
		}

		self::create_table();
		self::add_caps();
		self::protect_upload_dir();
		self::backfill();

		update_option( 'returnos_db_version', RETURNOS_DB_VERSION );

		self::$upgraded_from = $from;

		// This runs on plugins_loaded. Creating a page needs `init` (WordPress 6.7
		// warns about translations before it), the rewrite flush has to wait
		// until the endpoints are registered on it, or it throws them away, and
		// Action Scheduler refuses work before its data store is up on `init`.
		add_action( 'init', array( __CLASS__, 'upgrade_on_init' ), 99 );
	}

	/**
	 * The half of an upgrade that has to wait for `init`.
	 *
	 * 1.5.0 moved the returns endpoint off the site root and added the public
	 * returns page, 2.0 dropped the 1.x hosted service and added the sweep, and an
	 * update never runs the activation hook.
	 */
	public static function upgrade_on_init() {
		if ( null !== self::$upgraded_from ) {
			self::remove_legacy_connection( self::$upgraded_from );
			self::$upgraded_from = null;
		}

		self::schedule_sweep();
		self::create_page();
		flush_rewrite_rules();
	}

	/**
	 * Fill in what DB v3 added to rows written before it.
	 */
	private static function backfill() {
		require_once RETURNOS_PATH . 'includes/class-returnos-request.php';

		ReturnOS_Request::backfill_tokens();
	}

	/**
	 * Put the sweep back if something took it away, at most once every six
	 * hours. Normally activation schedules it; but when Boxback took over
	 * from Return OS (its old name) in the same request, Boxback's activation
	 * never ran, and the old plugin's own deactivation unschedules the sweep
	 * the two share. Payouts would stop without a word. On `init`.
	 */
	public static function ensure_sweep() {
		$checked = (int) get_option( self::SWEEP_CHECK_OPTION, 0 );

		if ( $checked > time() - 6 * HOUR_IN_SECONDS && $checked <= time() ) {
			return;
		}

		self::schedule_sweep();
		update_option( self::SWEEP_CHECK_OPTION, time(), true );
	}

	/**
	 * Schedule the payout sweep, every 15 minutes, unless it already is.
	 */
	public static function schedule_sweep() {
		if ( ! function_exists( 'as_schedule_recurring_action' ) || ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}

		if ( as_has_scheduled_action( 'returnos_sweep', array(), self::GROUP ) ) {
			return;
		}

		as_schedule_recurring_action( time() + MINUTE_IN_SECONDS, 15 * MINUTE_IN_SECONDS, 'returnos_sweep', array(), self::GROUP );
	}

	/**
	 * Drop everything the plugin ever scheduled, the 1.x heartbeat included.
	 */
	public static function unschedule_all() {
		if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
			return;
		}

		as_unschedule_all_actions( 'returnos_sweep', array(), self::GROUP );
		as_unschedule_all_actions( 'returnos_heartbeat' );
	}

	/**
	 * Remove what pairing with the 1.x hosted service left on the store: its
	 * options, the pairing transient, the heartbeat, the webhook it named "Return OS" and
	 * the WooCommerce API key it created. Only that key: matched by the stored id.
	 *
	 * Safe to run any number of times. Leaves a one-time notice when upgrading
	 * from 1.x or when anything was found.
	 *
	 * @param int $from DB version stored before this run; 0 for a fresh install.
	 * @return bool Whether anything from the connection was found.
	 */
	public static function remove_legacy_connection( $from = 0 ) {
		global $wpdb;

		// Read the ids before the options holding them go.
		$key_id      = (int) get_option( 'returnos_key_id' );
		$webhook_id  = (int) get_option( 'returnos_webhook_id' );
		$webhook_url = (string) get_option( 'returnos_webhook_url', '' );
		$found       = false;

		foreach ( self::LEGACY_OPTIONS as $option ) {
			if ( false !== get_option( $option ) ) {
				$found = true;
				delete_option( $option );
			}
		}

		if ( false !== get_transient( 'returnos_pairing' ) ) {
			$found = true;
			delete_transient( 'returnos_pairing' );
		}

		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'returnos_heartbeat' );
		}

		if ( function_exists( 'wc_get_webhook' ) ) {
			$webhook = $webhook_id ? wc_get_webhook( $webhook_id ) : null;

			if ( $webhook && $webhook->get_id() ) {
				$webhook->delete( true );
				$found = true;
			}

			// The stored id went missing but the webhook did not: find it by name,
			// and only when it delivers to the service, so a merchant's own
			// webhook that happens to be called "Return OS" is never touched.
			if ( class_exists( 'WC_Data_Store' ) ) {
				$ids = WC_Data_Store::load( 'webhook' )->search_webhooks( array( 'search' => self::LEGACY_WEBHOOK_NAME ) );

				foreach ( (array) $ids as $id ) {
					$candidate = wc_get_webhook( $id );

					if ( $candidate && self::LEGACY_WEBHOOK_NAME === $candidate->get_name() && self::is_service_url( $candidate->get_delivery_url(), $webhook_url ) ) {
						$candidate->delete( true );
						$found = true;
					}
				}
			}
		}

		if ( $key_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WooCommerce has no API for removing a key; its own settings screen deletes the row the same way.
			$deleted = $wpdb->delete( $wpdb->prefix . 'woocommerce_api_keys', array( 'key_id' => $key_id ), array( '%d' ) );
			$found   = $found || $deleted;
		}

		if ( $found || ( $from > 0 && $from < 3 ) ) {
			update_option( self::NOTICE_OPTION, 'yes', false );
		}

		return $found;
	}

	/**
	 * Whether a webhook delivery URL points at the 1.x hosted service: its hosted
	 * address, the address a self-hosted install was given (RETURNOS_APP_URL),
	 * or the URL the pairing stored.
	 *
	 * @param string $url    Delivery URL.
	 * @param string $stored The returnos_webhook_url the pairing saved, or ''.
	 * @return bool
	 */
	private static function is_service_url( $url, $stored = '' ) {
		$url = (string) $url;

		if ( '' === $url ) {
			return false;
		}

		if ( '' !== $stored && $url === $stored ) {
			return true;
		}

		$hosts = array( 'return.alze.agency' );

		if ( defined( 'RETURNOS_APP_URL' ) && wp_parse_url( (string) RETURNOS_APP_URL, PHP_URL_HOST ) ) {
			$hosts[] = (string) wp_parse_url( (string) RETURNOS_APP_URL, PHP_URL_HOST );
		}

		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );

		foreach ( $hosts as $service ) {
			$service = strtolower( $service );

			if ( $host === $service || substr( $host, -strlen( '.' . $service ) ) === '.' . $service ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Show the one-time "runs entirely on your site" notice, then forget it.
	 * It waits for the plugin's own screens, Plugins or the Dashboard.
	 */
	public static function standalone_notice() {
		if ( 'yes' !== get_option( self::NOTICE_OPTION ) || ! current_user_can( self::CAP ) || ! returnos_is_notice_screen() ) {
			return;
		}

		delete_option( self::NOTICE_OPTION );

		echo '<div class="notice notice-info is-dismissible"><p>';
		echo esc_html__( 'Boxback now runs entirely on your site. The connection to the old hosted service was removed.', 'boxback-returns-for-woocommerce' );
		echo '</p></div>';
	}

	/**
	 * The mask WooCommerce gives its own My Account endpoints: pages only, unless
	 * My Account is the front page.
	 *
	 * Up to 1.4.1 this was EP_ROOT | EP_PAGES. The root half added a site-wide
	 * /returns/ rule that beat every page with that slug, and a returns policy
	 * page is usually exactly that, so the merchant's policy showed the home page.
	 *
	 * @return int
	 */
	public static function endpoint_mask() {
		return function_exists( 'WC' ) && isset( WC()->query ) ? WC()->query->get_endpoints_mask() : EP_PAGES;
	}

	/**
	 * Create the public "Start a return" page, unless one is already in place.
	 *
	 * The guest return form and the EU withdrawal form live there, because a guest
	 * has no My Account to reach. wc_create_page() is what WooCommerce uses for
	 * its own pages: it reuses the page in the option, or any page already holding
	 * the shortcode, before it makes a new one.
	 */
	public static function create_page() {
		if ( ! function_exists( 'wc_create_page' ) ) {
			if ( ! defined( 'WC_ABSPATH' ) ) {
				return;
			}

			include_once WC_ABSPATH . 'includes/admin/wc-admin-functions.php';
		}

		wc_create_page(
			'start-a-return',
			self::PAGE_OPTION,
			_x( 'Start a return', 'Page title', 'boxback-returns-for-woocommerce' ),
			'<!-- wp:shortcode -->[' . self::SHORTCODE . ']<!-- /wp:shortcode -->'
		);
	}

	/**
	 * Create or update the requests and events tables.
	 *
	 * Returns are transactional, order-adjacent records — a custom table rather than a
	 * CPT, for the same reason WooCommerce moved orders out of wp_posts. `dbDelta` is
	 * formatting-sensitive: one field per line, two spaces after PRIMARY KEY, KEY not
	 * INDEX.
	 *
	 * The token is NULL until set rather than '' so the unique key holds for rows
	 * written before DB v3; backfill() gives them one.
	 */
	public static function create_table() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = $wpdb->prefix . 'returnos_requests';
		$events  = $wpdb->prefix . 'returnos_events';
		$collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  order_id bigint(20) unsigned NOT NULL,
  customer_email varchar(200) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'pending',
  rma_code varchar(32) NOT NULL,
  items longtext NOT NULL,
  reason varchar(100) NOT NULL DEFAULT '',
  note text NOT NULL,
  meta longtext NOT NULL,
  resolution varchar(20) NOT NULL DEFAULT 'refund',
  token char(32) DEFAULT NULL,
  payout_ref varchar(64) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY rma_code (rma_code),
  UNIQUE KEY token (token),
  KEY order_id (order_id),
  KEY status (status),
  KEY customer_email (customer_email(100))
) {$collate};
CREATE TABLE {$events} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  request_id bigint(20) unsigned NOT NULL,
  actor varchar(20) NOT NULL DEFAULT 'system',
  type varchar(60) NOT NULL,
  data longtext NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY request_id (request_id)
) {$collate};";

		dbDelta( $sql );
	}

	/**
	 * Grant `manage_returnos` to the roles that run a shop.
	 */
	public static function add_caps() {
		foreach ( self::ROLES as $role_name ) {
			$role = get_role( $role_name );

			if ( $role && ! $role->has_cap( 'manage_returnos' ) ) {
				$role->add_cap( 'manage_returnos' );
			}
		}
	}

	/**
	 * Remove the capability from every role. Used by uninstall.
	 */
	public static function remove_caps() {
		foreach ( self::ROLES as $role_name ) {
			$role = get_role( $role_name );

			if ( $role ) {
				$role->remove_cap( 'manage_returnos' );
			}
		}
	}

	/**
	 * Absolute path to the directory holding customer-uploaded return photos.
	 *
	 * @return string
	 */
	public static function upload_dir() {
		$uploads = wp_upload_dir();

		return trailingslashit( $uploads['basedir'] ) . 'returnos';
	}

	/**
	 * The files that keep the upload directory private, name => contents.
	 *
	 * The folder holds customer photos and return labels. Nothing in it is
	 * ever linked directly: the plugin streams each file to whoever may see it
	 * (ReturnOS_Admin::handle_photo(), handle_download_label(), and the token
	 * routes in ReturnOS_Status). The index files stop listings everywhere;
	 * the .htaccess refuses every direct request on Apache 2.2 and 2.4. On
	 * nginx the random 32-character names still keep the files out of reach.
	 *
	 * @return array<string,string>
	 */
	public static function guard_files() {
		return array(
			'index.html' => '',
			'index.php'  => "<?php\n// Silence is golden.\n",
			'.htaccess'  => "# Boxback: customer photos and return labels. The plugin serves them to\n# whoever may see them; nobody reads this folder directly.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n",
		);
	}

	/**
	 * Create the upload directory with its guard files. A guard file that is
	 * already there (the merchant's own .htaccess, say) is left as it is.
	 */
	public static function protect_upload_dir() {
		$dir = self::upload_dir();

		if ( ! wp_mkdir_p( $dir ) ) {
			return;
		}

		// The direct filesystem class, on purpose: WP_Filesystem() may want FTP
		// credentials, which nobody can type during an upload or an update, and
		// these are new files in the plugin's own folder under uploads, which
		// WordPress itself writes to directly.
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';

		$filesystem = new WP_Filesystem_Direct( null );
		// What WP_Filesystem() would set, when it has not run in this request.
		$mode = defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : ( ( fileperms( ABSPATH . 'index.php' ) & 0777 ) | 0644 );

		foreach ( self::guard_files() as $name => $contents ) {
			$path = trailingslashit( $dir ) . $name;

			// A missing guard file is not fatal: the next upload tries again.
			if ( ! $filesystem->exists( $path ) ) {
				$filesystem->put_contents( $path, $contents, $mode );
			}
		}
	}
}
