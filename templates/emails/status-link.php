<?php
/**
 * The "Track your return" link, shared by every customer HTML email.
 *
 * @package ReturnOS
 *
 * @var string $status_url The request's status page, or '' when there is none.
 */

defined( 'ABSPATH' ) || exit;

if ( empty( $status_url ) ) {
	return;
}
?>
<p style="margin:24px 0">
	<a href="<?php echo esc_url( $status_url ); ?>" style="display:inline-block;padding:12px 22px;border-radius:8px;background:#1d1d1b;color:#ffffff;font-weight:500;text-decoration:none"><?php esc_html_e( 'Track your return', 'boxback-returns-for-woocommerce' ); ?></a>
</p>
