<?php
/**
 * WordPress personal-data exporter and eraser.
 *
 * Return requests hold a shopper's email, their note and sometimes a photo, so they
 * belong in the core privacy tools. The row itself survives erasure — it is part of
 * the store's financial record — but everything identifying is removed.
 *
 * @package ReturnOS
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers the privacy hooks.
 */
class ReturnOS_Privacy {

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
	}

	/**
	 * Register the exporter.
	 *
	 * @param array $exporters Registered exporters.
	 * @return array
	 */
	public static function register_exporter( $exporters ) {
		$exporters['boxback-returns-for-woocommerce'] = array(
			'exporter_friendly_name' => __( 'Return requests', 'boxback-returns-for-woocommerce' ),
			'callback'               => array( __CLASS__, 'export' ),
		);

		return $exporters;
	}

	/**
	 * Register the eraser.
	 *
	 * @param array $erasers Registered erasers.
	 * @return array
	 */
	public static function register_eraser( $erasers ) {
		$erasers['boxback-returns-for-woocommerce'] = array(
			'eraser_friendly_name' => __( 'Return requests', 'boxback-returns-for-woocommerce' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);

		return $erasers;
	}

	/**
	 * Every request tied to an email address.
	 *
	 * Requests are filed under the order's billing email, and a data-subject
	 * request comes in under the account's login email, which is often another
	 * address. So both: the email itself, and every order owned by the account
	 * that email signs in to.
	 *
	 * @param string $email Email address.
	 * @return object[]
	 */
	private static function requests_for( $email ) {
		$found = array();
		$user  = get_user_by( 'email', $email );
		$rows  = ReturnOS_Request::get_by_email( $email );

		if ( $user ) {
			$rows = array_merge( $rows, ReturnOS_Request::get_for_customer( $user->ID ) );
		}

		foreach ( $rows as $request ) {
			$found[ (int) $request->id ] = $request;
		}

		return array_values( $found );
	}

	/**
	 * Export every request tied to an email address.
	 *
	 * @param string $email Email address being exported.
	 * @param int    $page  1-indexed page. Everything is returned in one page.
	 * @return array
	 */
	public static function export( $email, $page = 1 ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Signature fixed by WordPress.
		$export = array();

		foreach ( self::requests_for( $email ) as $request ) {
			$items = array();

			foreach ( $request->items as $item ) {
				$items[] = sprintf( '%s x %d', $item['name'], (int) $item['qty'] );
			}

			$data = array(
				array(
					'name'  => __( 'RMA number', 'boxback-returns-for-woocommerce' ),
					'value' => $request->rma_code,
				),
				array(
					'name'  => __( 'Order', 'boxback-returns-for-woocommerce' ),
					'value' => $request->order_id,
				),
				array(
					'name'  => __( 'Status', 'boxback-returns-for-woocommerce' ),
					'value' => returnos_status_label( $request->status ),
				),
				array(
					'name'  => __( 'Items', 'boxback-returns-for-woocommerce' ),
					'value' => implode( ', ', $items ),
				),
				array(
					'name'  => __( 'Reason', 'boxback-returns-for-woocommerce' ),
					'value' => $request->reason,
				),
				array(
					'name'  => __( 'Note', 'boxback-returns-for-woocommerce' ),
					'value' => $request->note,
				),
				array(
					'name'  => __( 'Requested on', 'boxback-returns-for-woocommerce' ),
					'value' => $request->created_at,
				),
			);

			// The photo's own address for the shopper: the request token opens it,
			// as it opens the status page. The folder itself refuses direct requests.
			$photo = ReturnOS_Status::photo_url( $request );

			if ( '' !== $photo ) {
				$data[] = array(
					'name'  => __( 'Photo', 'boxback-returns-for-woocommerce' ),
					'value' => $photo,
				);
			}

			$export[] = array(
				'group_id'    => 'returnos-requests',
				'group_label' => __( 'Return requests', 'boxback-returns-for-woocommerce' ),
				'item_id'     => 'returnos-request-' . (int) $request->id,
				'data'        => $data,
			);
		}

		return array(
			'data' => $export,
			'done' => true,
		);
	}

	/**
	 * Strip identifying data from every request tied to an email address.
	 *
	 * @param string $email Email address being erased.
	 * @param int    $page  1-indexed page. Everything is handled in one page.
	 * @return array
	 */
	public static function erase( $email, $page = 1 ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Signature fixed by WordPress.
		$removed  = false;
		$messages = array();

		foreach ( self::requests_for( $email ) as $request ) {
			if ( ! empty( $request->meta['photo'] ) ) {
				$path = ReturnOS_Account::photo_path( $request->meta['photo'] );

				if ( is_file( $path ) ) {
					wp_delete_file( $path );
				}
			}

			// A return label usually prints the customer's name and address.
			$label = isset( $request->meta['label']['file'] ) ? (string) $request->meta['label']['file'] : '';

			if ( preg_match( '/^[A-Za-z0-9]{32}\.(pdf|png|jpg|webp)$/', $label ) ) {
				$path = trailingslashit( ReturnOS_Install::upload_dir() ) . $label;

				if ( is_file( $path ) ) {
					wp_delete_file( $path );
				}
			}

			if ( ReturnOS_Request::anonymize( $request->id ) ) {
				$removed = true;
			}
		}

		if ( $removed ) {
			$messages[] = __( 'Return requests were anonymised. The records themselves are kept as part of the store\'s financial history.', 'boxback-returns-for-woocommerce' );
		}

		return array(
			'items_removed'  => false,
			'items_retained' => $removed,
			'messages'       => $messages,
			'done'           => true,
		);
	}
}
