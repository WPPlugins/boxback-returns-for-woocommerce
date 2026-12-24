<?php
/**
 * Transactional emails.
 *
 * Subclassing WC_Email rather than calling wp_mail() means every message inherits
 * the store's own header, footer, colours and sender settings, and shows up in
 * WooCommerce → Settings → Emails where merchants expect to find it.
 *
 * Loaded from inside the `woocommerce_email_classes` filter — WC_Email does not
 * exist any earlier.
 *
 * @package ReturnOS
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shared plumbing for the plugin's emails.
 */
abstract class ReturnOS_Email extends WC_Email {

	/**
	 * The return request this email is about.
	 *
	 * @var object|null
	 */
	public $request;

	/**
	 * Extra values the firing action passed, for the newer ( $request_id, $extra )
	 * actions.
	 *
	 * @var array
	 */
	public $extra = array();

	/**
	 * Point WC_Email's template loader at this plugin.
	 */
	public function __construct() {
		$this->template_base = RETURNOS_PATH . 'templates/';

		parent::__construct();
	}

	/**
	 * Populate the email from a request and send it.
	 *
	 * @param object   $request Request row.
	 * @param WC_Order $order   Order.
	 */
	public function trigger( $request, $order ) {
		$this->setup_locale();

		$this->request = $request;
		$this->object  = $order;

		$this->placeholders['{rma_code}']     = $request->rma_code;
		$this->placeholders['{order_number}'] = $order->get_order_number();

		// Every time, not only when unset: WooCommerce builds each email object once
		// per process, so "only when unset" sent every later customer's email to
		// the first customer's address. The shop's own email sets its recipient
		// before calling this.
		if ( $this->customer_email ) {
			$this->recipient = $order->get_billing_email();
		}

		if ( $this->is_enabled() && $this->get_recipient() ) {
			$this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
		}

		$this->restore_locale();
	}

	/**
	 * Populate the email from a request ID and send it.
	 *
	 * For the actions that pass ( $request_id, $extra ) rather than the request
	 * row and order.
	 *
	 * @param int|object $request_id Request ID, or the row.
	 * @param array      $extra      Values for this email's template.
	 */
	public function trigger_by_id( $request_id, $extra = array() ) {
		$request = is_object( $request_id ) ? $request_id : ReturnOS_Request::get( (int) $request_id );
		$order   = $request ? wc_get_order( $request->order_id ) : null;

		if ( ! $request || ! $order instanceof WC_Order ) {
			return;
		}

		$this->extra = is_array( $extra ) ? $extra : array();

		$this->trigger( $request, $order );

		$this->extra = array();
	}

	/**
	 * A value from the firing action's extras, else from the request's meta.
	 *
	 * @param string $extra_key Key in $this->extra.
	 * @param string $meta_key  Key in the request's meta.
	 * @return string
	 */
	protected function extra_or_meta( $extra_key, $meta_key ) {
		if ( isset( $this->extra[ $extra_key ] ) && '' !== (string) $this->extra[ $extra_key ] ) {
			return (string) $this->extra[ $extra_key ];
		}

		if ( $this->request && isset( $this->request->meta[ $meta_key ] ) && is_scalar( $this->request->meta[ $meta_key ] ) ) {
			return (string) $this->request->meta[ $meta_key ];
		}

		return '';
	}

	/**
	 * The replacement order an exchange stored in payout_ref, if any.
	 *
	 * @return WC_Order|null
	 */
	protected function replacement_order() {
		$id    = $this->request ? absint( $this->request->payout_ref ) : 0;
		$order = $id ? wc_get_order( $id ) : null;

		return $order instanceof WC_Order ? $order : null;
	}

	/**
	 * Variables handed to both the HTML and plain-text templates.
	 *
	 * Every customer email gets `$status_url`, the request's status page or ''.
	 *
	 * @param bool $plain_text Whether this is the plain-text version.
	 * @return array
	 */
	protected function template_args( $plain_text ) {
		return array(
			'request'            => $this->request,
			'order'              => $this->object,
			'email_heading'      => $this->get_heading(),
			'additional_content' => $this->get_additional_content(),
			'sent_to_admin'      => ! $this->customer_email,
			'plain_text'         => $plain_text,
			'email'              => $this,
			'status_url'         => $this->customer_email && $this->request ? returnos_status_url( $this->request ) : '',
			'extra'              => $this->extra,
		);
	}

	/**
	 * HTML body.
	 *
	 * @return string
	 */
	public function get_content_html() {
		return wc_get_template_html( $this->template_html, $this->template_args( false ), '', $this->template_base );
	}

	/**
	 * Plain-text body.
	 *
	 * @return string
	 */
	public function get_content_plain() {
		return wc_get_template_html( $this->template_plain, $this->template_args( true ), '', $this->template_base );
	}
}

/**
 * Shopper: we have your request.
 */
class ReturnOS_Email_Request_Received extends ReturnOS_Email {

	/**
	 * Set up the email and its trigger.
	 */
	public function __construct() {
		$this->id             = 'returnos_request_received';
		$this->customer_email = true;
		$this->title          = __( 'Return request received', 'boxback-returns-for-woocommerce' );
		$this->description    = __( 'Sent to the customer as soon as they submit a return request.', 'boxback-returns-for-woocommerce' );
		$this->template_html  = 'emails/request-received.php';
		$this->template_plain = 'emails/plain/request-received.php';
		$this->placeholders   = array(
			'{rma_code}'     => '',
			'{order_number}' => '',
		);

		add_action( 'returnos_request_created_notification', array( $this, 'trigger' ), 10, 2 );

		parent::__construct();
	}

	/**
	 * Whether this send is an EU withdrawal's acknowledgement.
	 *
	 * @return bool
	 */
	public function is_withdrawal() {
		return $this->request && ! empty( $this->request->meta['withdrawal'] );
	}

	/**
	 * A withdrawal's acknowledgement goes out even with this email switched off.
	 *
	 * The law requires it, on a durable medium and without delay, and a merchant
	 * who turned off "return request received" was turning off a courtesy.
	 *
	 * @return bool
	 */
	public function is_enabled() {
		return $this->is_withdrawal() || parent::is_enabled();
	}

	/**
	 * Subject, with a fixed wording for a withdrawal.
	 *
	 * @return string
	 */
	public function get_subject() {
		if ( $this->is_withdrawal() ) {
			return $this->format_string( __( 'Your withdrawal from order {order_number} is received', 'boxback-returns-for-woocommerce' ) );
		}

		return parent::get_subject();
	}

	/**
	 * Heading, with a fixed wording for a withdrawal.
	 *
	 * @return string
	 */
	public function get_heading() {
		if ( $this->is_withdrawal() ) {
			return $this->format_string( __( 'We have received your withdrawal', 'boxback-returns-for-woocommerce' ) );
		}

		return parent::get_heading();
	}

	/**
	 * Default subject line.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( 'Your return request {rma_code}', 'boxback-returns-for-woocommerce' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'We have your return request', 'boxback-returns-for-woocommerce' );
	}
}

/**
 * Shopper: your return is approved.
 */
class ReturnOS_Email_Request_Approved extends ReturnOS_Email {

	/**
	 * Set up the email and its trigger.
	 */
	public function __construct() {
		$this->id             = 'returnos_request_approved';
		$this->customer_email = true;
		$this->title          = __( 'Return approved', 'boxback-returns-for-woocommerce' );
		$this->description    = __( 'Sent to the customer when a return is approved, carrying the return instructions and refund amount.', 'boxback-returns-for-woocommerce' );
		$this->template_html  = 'emails/request-approved.php';
		$this->template_plain = 'emails/plain/request-approved.php';
		$this->placeholders   = array(
			'{rma_code}'     => '',
			'{order_number}' => '',
		);

		add_action( 'returnos_request_approved_notification', array( $this, 'trigger' ), 10, 2 );

		parent::__construct();
	}

	/**
	 * Default subject line.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( 'Your return {rma_code} is approved', 'boxback-returns-for-woocommerce' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'Your return is approved', 'boxback-returns-for-woocommerce' );
	}
}

/**
 * Shopper: your return was declined.
 */
class ReturnOS_Email_Request_Rejected extends ReturnOS_Email {

	/**
	 * Set up the email and its trigger.
	 */
	public function __construct() {
		$this->id             = 'returnos_request_rejected';
		$this->customer_email = true;
		$this->title          = __( 'Return declined', 'boxback-returns-for-woocommerce' );
		$this->description    = __( 'Sent to the customer when a return request is declined.', 'boxback-returns-for-woocommerce' );
		$this->template_html  = 'emails/request-rejected.php';
		$this->template_plain = 'emails/plain/request-rejected.php';
		$this->placeholders   = array(
			'{rma_code}'     => '',
			'{order_number}' => '',
		);

		add_action( 'returnos_request_rejected_notification', array( $this, 'trigger' ), 10, 2 );

		parent::__construct();
	}

	/**
	 * Default subject line.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( 'About your return request {rma_code}', 'boxback-returns-for-woocommerce' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'About your return request', 'boxback-returns-for-woocommerce' );
	}
}

/**
 * Merchant: a customer wants to return something.
 */
class ReturnOS_Email_New_Request extends ReturnOS_Email {

	/**
	 * Set up the email and its trigger.
	 */
	public function __construct() {
		$this->id             = 'returnos_new_request';
		$this->customer_email = false;
		$this->title          = __( 'New return request', 'boxback-returns-for-woocommerce' );
		$this->description    = __( 'Sent to the shop when a customer submits a return request.', 'boxback-returns-for-woocommerce' );
		$this->template_html  = 'emails/new-request.php';
		$this->template_plain = 'emails/plain/new-request.php';
		$this->placeholders   = array(
			'{rma_code}'     => '',
			'{order_number}' => '',
		);

		add_action( 'returnos_request_created_notification', array( $this, 'trigger' ), 10, 2 );

		parent::__construct();
	}

	/**
	 * Send to the shop, not the shopper.
	 *
	 * @param object   $request Request row.
	 * @param WC_Order $order   Order.
	 */
	public function trigger( $request, $order ) {
		$this->recipient = $this->get_option( 'recipient', get_option( 'admin_email' ) );

		parent::trigger( $request, $order );
	}

	/**
	 * Default subject line.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( '[{site_title}] Return request {rma_code} for order {order_number}', 'boxback-returns-for-woocommerce' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'New return request', 'boxback-returns-for-woocommerce' );
	}

	/**
	 * Add a recipient field, matching WooCommerce's own admin emails.
	 */
	public function init_form_fields() {
		parent::init_form_fields();

		$fields = array(
			'recipient' => array(
				'title'       => __( 'Recipient(s)', 'boxback-returns-for-woocommerce' ),
				'type'        => 'text',
				'description' => sprintf(
					/* translators: %s: default admin email address */
					__( 'Comma-separated. Defaults to %s.', 'boxback-returns-for-woocommerce' ),
					'<code>' . esc_html( get_option( 'admin_email' ) ) . '</code>'
				),
				'placeholder' => '',
				'default'     => '',
				'desc_tip'    => true,
			),
		);

		$this->form_fields = array_merge( $fields, $this->form_fields );
	}
}

/**
 * Shopper: a link to start a return, for a customer without an account.
 *
 * Sent from the public returns page. There is no request yet, only an order and
 * a signed link, so this has its own trigger rather than the base one.
 */
class ReturnOS_Email_Return_Link extends ReturnOS_Email {

	/**
	 * The signed link to the return form.
	 *
	 * @var string
	 */
	public $link = '';

	/**
	 * Set up the email and its trigger.
	 */
	public function __construct() {
		$this->id             = 'returnos_return_link';
		$this->customer_email = true;
		$this->title          = __( 'Return link', 'boxback-returns-for-woocommerce' );
		$this->description    = __( 'Sent when a customer without an account asks to start a return on the Start a return page. Guests cannot return anything without it.', 'boxback-returns-for-woocommerce' );
		$this->template_html  = 'emails/return-link.php';
		$this->template_plain = 'emails/plain/return-link.php';
		$this->placeholders   = array(
			'{order_number}' => '',
		);

		add_action( 'returnos_return_link_notification', array( $this, 'trigger_link' ), 10, 2 );

		parent::__construct();
	}

	/**
	 * Send the link to the order's own billing address, and nowhere else.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $link  Signed return link.
	 */
	public function trigger_link( $order, $link ) {
		$this->setup_locale();

		$this->object                         = $order;
		$this->link                           = $link;
		$this->recipient                      = $order->get_billing_email();
		$this->placeholders['{order_number}'] = $order->get_order_number();

		if ( $this->is_enabled() && $this->get_recipient() ) {
			$this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
		}

		$this->restore_locale();
	}

	/**
	 * Hand the templates the link as well.
	 *
	 * @param bool $plain_text Whether this is the plain-text version.
	 * @return array
	 */
	protected function template_args( $plain_text ) {
		return array_merge( parent::template_args( $plain_text ), array( 'link' => $this->link ) );
	}

	/**
	 * Default subject line.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( 'Your return link for order {order_number}', 'boxback-returns-for-woocommerce' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'Start your return', 'boxback-returns-for-woocommerce' );
	}
}

/**
 * Shopper: the refund has been sent.
 *
 * Fired on `returnos_refund_issued` ( $request_id ): when the gateway refunded,
 * and when the merchant marks a manual payout as paid.
 */
class ReturnOS_Email_Refund_Issued extends ReturnOS_Email {

	/**
	 * Set up the email and its trigger.
	 */
	public function __construct() {
		$this->id             = 'returnos_refund_issued';
		$this->customer_email = true;
		$this->title          = __( 'Refund issued', 'boxback-returns-for-woocommerce' );
		$this->description    = __( 'Sent to the customer when the refund for their return has been sent.', 'boxback-returns-for-woocommerce' );
		$this->template_html  = 'emails/refund-issued.php';
		$this->template_plain = 'emails/plain/refund-issued.php';
		$this->placeholders   = array(
			'{rma_code}'     => '',
			'{order_number}' => '',
		);

		add_action( 'returnos_refund_issued_notification', array( $this, 'trigger_by_id' ), 10, 2 );

		parent::__construct();
	}

	/**
	 * Add the amount and whether it went back to the card.
	 *
	 * @param bool $plain_text Whether this is the plain-text version.
	 * @return array
	 */
	protected function template_args( $plain_text ) {
		return array_merge(
			parent::template_args( $plain_text ),
			array(
				'amount'     => $this->extra_or_meta( 'amount', 'refund_amount' ),
				'api_refund' => $this->request && ! empty( $this->request->meta['api_refund'] ),
			)
		);
	}

	/**
	 * Default subject line.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( 'Your refund for return {rma_code} is on its way', 'boxback-returns-for-woocommerce' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'Your refund is on its way', 'boxback-returns-for-woocommerce' );
	}
}

/**
 * Shopper: the refund is recorded and the store will transfer it by hand.
 *
 * Fired on `returnos_manual_payout_pending` ( $request_id ).
 */
class ReturnOS_Email_Manual_Payout_Pending extends ReturnOS_Email {

	/**
	 * Set up the email and its trigger.
	 */
	public function __construct() {
		$this->id             = 'returnos_manual_payout_pending';
		$this->customer_email = true;
		$this->title          = __( 'Manual payout pending', 'boxback-returns-for-woocommerce' );
		$this->description    = __( 'Sent to the customer when their refund is recorded but has to be transferred by hand, because the payment method cannot refund automatically.', 'boxback-returns-for-woocommerce' );
		$this->template_html  = 'emails/manual-payout-pending.php';
		$this->template_plain = 'emails/plain/manual-payout-pending.php';
		$this->placeholders   = array(
			'{rma_code}'     => '',
			'{order_number}' => '',
		);

		add_action( 'returnos_manual_payout_pending_notification', array( $this, 'trigger_by_id' ), 10, 2 );

		parent::__construct();
	}

	/**
	 * Add the amount and the payout window.
	 *
	 * @param bool $plain_text Whether this is the plain-text version.
	 * @return array
	 */
	protected function template_args( $plain_text ) {
		return array_merge(
			parent::template_args( $plain_text ),
			array(
				'amount'      => $this->extra_or_meta( 'amount', 'refund_amount' ),
				'payout_days' => (int) returnos_setting( 'payout_days' ),
			)
		);
	}

	/**
	 * Default subject line.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( 'Your refund for return {rma_code}', 'boxback-returns-for-woocommerce' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'Your refund is being arranged', 'boxback-returns-for-woocommerce' );
	}
}

/**
 * Shopper: here is your store credit.
 *
 * Fired on `returnos_credit_issued` ( $request_id, array( 'code' => ..., 'amount' => ... ) ).
 * Both are optional: the code defaults to the request's payout_ref, the amount
 * to meta `credit_amount`, then `refund_amount`.
 */
class ReturnOS_Email_Credit_Issued extends ReturnOS_Email {

	/**
	 * Set up the email and its trigger.
	 */
	public function __construct() {
		$this->id             = 'returnos_credit_issued';
		$this->customer_email = true;
		$this->title          = __( 'Store credit issued', 'boxback-returns-for-woocommerce' );
		$this->description    = __( 'Sent to the customer with their store credit code when a return is paid out as store credit.', 'boxback-returns-for-woocommerce' );
		$this->template_html  = 'emails/credit-issued.php';
		$this->template_plain = 'emails/plain/credit-issued.php';
		$this->placeholders   = array(
			'{rma_code}'     => '',
			'{order_number}' => '',
		);

		add_action( 'returnos_credit_issued_notification', array( $this, 'trigger_by_id' ), 10, 2 );

		parent::__construct();
	}

	/**
	 * Add the code and amount.
	 *
	 * @param bool $plain_text Whether this is the plain-text version.
	 * @return array
	 */
	protected function template_args( $plain_text ) {
		$code = isset( $this->extra['code'] ) ? (string) $this->extra['code'] : ( $this->request ? (string) $this->request->payout_ref : '' );
		$amt  = $this->extra_or_meta( 'amount', 'credit_amount' );

		return array_merge(
			parent::template_args( $plain_text ),
			array(
				'code'   => $code,
				'amount' => '' !== $amt ? $amt : $this->extra_or_meta( 'amount', 'refund_amount' ),
			)
		);
	}

	/**
	 * Default subject line.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( 'Your store credit for return {rma_code}', 'boxback-returns-for-woocommerce' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'Here is your store credit', 'boxback-returns-for-woocommerce' );
	}
}

/**
 * Shopper: the return request was cancelled.
 *
 * Fired on `returnos_request_cancelled` ( $request_id, array( 'by' => 'customer'|'merchant' ) ).
 */
class ReturnOS_Email_Request_Cancelled extends ReturnOS_Email {

	/**
	 * Set up the email and its trigger.
	 */
	public function __construct() {
		$this->id             = 'returnos_request_cancelled';
		$this->customer_email = true;
		$this->title          = __( 'Return cancelled', 'boxback-returns-for-woocommerce' );
		$this->description    = __( 'Sent to the customer when a return request is cancelled, by them or by the store.', 'boxback-returns-for-woocommerce' );
		$this->template_html  = 'emails/request-cancelled.php';
		$this->template_plain = 'emails/plain/request-cancelled.php';
		$this->placeholders   = array(
			'{rma_code}'     => '',
			'{order_number}' => '',
		);

		add_action( 'returnos_request_cancelled_notification', array( $this, 'trigger_by_id' ), 10, 2 );

		parent::__construct();
	}

	/**
	 * Add who cancelled it.
	 *
	 * @param bool $plain_text Whether this is the plain-text version.
	 * @return array
	 */
	protected function template_args( $plain_text ) {
		return array_merge(
			parent::template_args( $plain_text ),
			array( 'by' => isset( $this->extra['by'] ) ? (string) $this->extra['by'] : '' )
		);
	}

	/**
	 * Default subject line.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( 'Your return {rma_code} is cancelled', 'boxback-returns-for-woocommerce' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'Your return is cancelled', 'boxback-returns-for-woocommerce' );
	}
}

/**
 * Registers the email classes with WooCommerce.
 */
class ReturnOS_Emails {

	/**
	 * Add the plugin's emails to WooCommerce's list.
	 *
	 * @param array $emails Registered WC_Email instances.
	 * @return array
	 */
	public static function register( $emails ) {
		$emails['ReturnOS_Email_Request_Received'] = new ReturnOS_Email_Request_Received();
		$emails['ReturnOS_Email_Request_Approved'] = new ReturnOS_Email_Request_Approved();
		$emails['ReturnOS_Email_Request_Rejected'] = new ReturnOS_Email_Request_Rejected();
		$emails['ReturnOS_Email_New_Request']      = new ReturnOS_Email_New_Request();
		$emails['ReturnOS_Email_Return_Link']      = new ReturnOS_Email_Return_Link();

		$emails['ReturnOS_Email_Refund_Issued']         = new ReturnOS_Email_Refund_Issued();
		$emails['ReturnOS_Email_Manual_Payout_Pending'] = new ReturnOS_Email_Manual_Payout_Pending();
		$emails['ReturnOS_Email_Credit_Issued']         = new ReturnOS_Email_Credit_Issued();
		$emails['ReturnOS_Email_Request_Cancelled']     = new ReturnOS_Email_Request_Cancelled();

		return $emails;
	}
}
