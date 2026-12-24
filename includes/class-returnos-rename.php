<?php
/**
 * Boxback takes over from the plugin it was before its rename: Return OS,
 * installed from the old website, normally in the folder
 * return-os-for-woocommerce.
 *
 * Both plugins define the same classes, functions and constants, so the two
 * can never load in the same request. The data is shared as it is: same
 * options, same tables, same hooks, so nothing moves.
 *
 * Loaded by the main file before anything else, and so this file must stay
 * free of anything the old plugin also defines. The class is declared inside
 * a check so that a second copy of Boxback does not stop with a fatal error
 * here.
 *
 * @package ReturnOS
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'ReturnOS_Rename', false ) ) {

	/**
	 * Switches the old plugin off and keeps the two apart.
	 */
	class ReturnOS_Rename {

		/**
		 * The old plugin, as WordPress lists it when unzipped as published.
		 *
		 * @var string
		 */
		const OLD_PLUGIN = 'return-os-for-woocommerce/return-os-for-woocommerce.php';

		/**
		 * The old plugin's main file, whatever folder it sits in.
		 *
		 * @var string
		 */
		const OLD_MAIN = 'return-os-for-woocommerce.php';

		/**
		 * The old plugin's text domain, read from its header to be sure a file
		 * of that name really is it.
		 *
		 * @var string
		 */
		const OLD_DOMAIN = 'return-os-for-woocommerce';

		/**
		 * Set when Boxback switched the old plugin off; its one notice clears it.
		 *
		 * @var string
		 */
		const NOTICE_OPTION = 'returnos_replaced_notice';

		/**
		 * Why this request stands down without switching the old plugin off:
		 * 'network' or 'duplicate'. Empty when it did not.
		 *
		 * @var string
		 */
		private static $blocked = '';

		/**
		 * Whether this request must load nothing more of Boxback.
		 *
		 * The old plugin active on this site (or network-wide while Boxback is
		 * network-wide too): switched off, silently, so its deactivation hook
		 * does not unschedule the jobs Boxback shares with it. WordPress built
		 * the list it loads for this request before Boxback ran, and the old
		 * plugin is still on it, so Boxback stands down this once. The one
		 * exception: Boxback loading as a network plugin, before WordPress has
		 * built the site's own list. The old plugin, active on this site only,
		 * then never loads, and Boxback carries on.
		 *
		 * The old plugin network-activated while Boxback is active on one site:
		 * switching it off would take returns away from every other site, so a
		 * network admin decides; Boxback stands down meanwhile.
		 *
		 * The old plugin's code already loaded but not active (a copy elsewhere,
		 * or a second copy of Boxback): stand down, because loading twice is a
		 * fatal error.
		 *
		 * @param string    $own           Boxback's own basename.
		 * @param bool|null $loaded        Whether the old code is already loaded; null reads RETURNOS_VERSION. For tests.
		 * @param bool|null $network_phase Whether WordPress is loading network plugins; null reads muplugins_loaded. For tests.
		 * @return bool
		 */
		public static function stand_down( $own, $loaded = null, $network_phase = null ) {
			$loaded        = null === $loaded ? defined( 'RETURNOS_VERSION' ) : (bool) $loaded;
			$network_phase = null === $network_phase ? ! did_action( 'muplugins_loaded' ) : (bool) $network_phase;

			$site    = self::old_entries( (array) get_option( 'active_plugins', array() ) );
			$network = is_multisite() ? self::old_entries( array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) ) : array();

			if ( ! $loaded && ! $site && ! $network ) {
				return false;
			}

			if ( $network && ! self::network_active( $own ) ) {
				self::block( 'network' );
				return true;
			}

			if ( ! $site && ! $network ) {
				self::block( 'duplicate' );
				return true;
			}

			if ( ! function_exists( 'deactivate_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}

			// Silent: the old plugin's deactivation hook would unschedule the
			// sweep Boxback runs on. Null covers the site list and the network
			// list; false only the site list.
			deactivate_plugins( array_values( array_unique( array_merge( $site, $network ) ) ), true, $network ? null : false );
			update_option( self::NOTICE_OPTION, 'yes', false );

			return ! ( $network_phase && ! $loaded && ! $network );
		}

		/**
		 * The entries of a plugin list that are the old plugin, in any folder,
		 * with their files still there (an entry whose files are gone loads
		 * nothing; WordPress drops it itself).
		 *
		 * @param array $plugins Basenames.
		 * @return string[]
		 */
		public static function old_entries( $plugins ) {
			$found = array();

			foreach ( (array) $plugins as $plugin ) {
				if ( is_string( $plugin ) && self::is_old_plugin( $plugin ) ) {
					$found[] = $plugin;
				}
			}

			return $found;
		}

		/**
		 * Whether a plugin basename is the old plugin: its main file's name,
		 * present, with the old text domain in its header.
		 *
		 * @param string $plugin Basename.
		 * @return bool
		 */
		public static function is_old_plugin( $plugin ) {
			$plugin = (string) $plugin;
			$file   = WP_PLUGIN_DIR . '/' . $plugin;

			if ( self::OLD_MAIN !== basename( $plugin ) || '.' === dirname( $plugin ) || ! is_file( $file ) ) {
				return false;
			}

			$headers = get_file_data( $file, array( 'domain' => 'Text Domain' ) );

			return self::OLD_DOMAIN === $headers['domain'];
		}

		/**
		 * Hooks for a request where Boxback loaded: the one notice, and the old
		 * plugin's row on the Plugins screen. Boxback never writes to, or
		 * deletes from, the old plugin's folder.
		 */
		public static function init() {
			add_action( 'admin_notices', array( __CLASS__, 'replaced_notice' ) );
			add_action( 'network_admin_notices', array( __CLASS__, 'replaced_notice' ) );
			add_filter( 'plugin_action_links', array( __CLASS__, 'old_plugin_links' ), 10, 2 );
			add_filter( 'network_admin_plugin_action_links', array( __CLASS__, 'old_plugin_links' ), 10, 2 );
		}

		/**
		 * The old plugin's row while Boxback runs: only a line saying what
		 * replaced it. Activate is gone because both plugins declare the same
		 * code, so WordPress would stop with a fatal error. Delete is gone
		 * because deleting runs the old plugin's uninstall.php, which stops with
		 * the same fatal error (before it removes anything). The folder can stay,
		 * or be removed with the host's file manager or FTP, which runs no code.
		 *
		 * @param array  $links  Action links.
		 * @param string $plugin The row's plugin basename.
		 * @return array
		 */
		public static function old_plugin_links( $links, $plugin = '' ) {
			$links = (array) $links;

			if ( ! self::is_old_plugin( (string) $plugin ) ) {
				return $links;
			}

			return array( 'returnos_replaced' => esc_html__( 'Replaced by Boxback', 'boxback-returns-for-woocommerce' ) );
		}

		/**
		 * Whether a plugin is network-activated.
		 *
		 * @param string $plugin Basename.
		 * @return bool
		 */
		private static function network_active( $plugin ) {
			if ( ! is_multisite() ) {
				return false;
			}

			$network = (array) get_site_option( 'active_sitewide_plugins', array() );

			return isset( $network[ $plugin ] );
		}

		/**
		 * Stand down with a notice on the Plugins screens.
		 *
		 * @param string $why 'network' or 'duplicate'.
		 */
		private static function block( $why ) {
			self::$blocked = $why;
			add_action( 'admin_notices', array( __CLASS__, 'blocked_notice' ) );
			add_action( 'network_admin_notices', array( __CLASS__, 'blocked_notice' ) );
		}

		/**
		 * Admin notice, once, after Boxback switched the old plugin off.
		 */
		public static function replaced_notice() {
			if ( 'yes' !== get_option( self::NOTICE_OPTION ) || ! current_user_can( 'activate_plugins' ) || ! returnos_is_notice_screen() ) {
				return;
			}

			delete_option( self::NOTICE_OPTION );

			$message = __( 'Boxback replaced Return OS, its old name, and switched the old plugin off. Your returns and settings are kept in Boxback. The old Return OS folder can stay, or you can remove the folder wp-content/plugins/return-os-for-woocommerce with your host\'s file manager or FTP. Removing it that way runs no uninstall code, so no data is touched.', 'boxback-returns-for-woocommerce' );

			// Pro before 1.2.0 names the old folder under "Requires Plugins".
			if ( defined( 'RETURNOS_PRO_VERSION' ) && version_compare( RETURNOS_PRO_VERSION, '1.2.0', '<' ) ) {
				$message .= ' ' . __( 'Update Boxback Pro to 1.2.0 or later too.', 'boxback-returns-for-woocommerce' );
			}

			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $message ) . '</p></div>';
		}

		/**
		 * Admin notice on the Plugins screens while Boxback stands down.
		 */
		public static function blocked_notice() {
			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

			if ( ! $screen instanceof WP_Screen || ! in_array( $screen->id, array( 'plugins', 'plugins-network' ), true ) || ! current_user_can( 'activate_plugins' ) ) {
				return;
			}

			if ( 'network' === self::$blocked ) {
				$message = __( 'Boxback is not running: the old Return OS plugin is network-activated. A network admin can deactivate Return OS under Network Admin → Plugins; your returns and settings are kept.', 'boxback-returns-for-woocommerce' );
			} else {
				$message = __( 'Boxback is not running: another copy of it, or the old Return OS plugin, is already loaded. Deactivate the other copy; your returns and settings are kept.', 'boxback-returns-for-woocommerce' );
			}

			echo '<div class="notice notice-error"><p>' . esc_html( $message ) . '</p></div>';
		}
	}
}
