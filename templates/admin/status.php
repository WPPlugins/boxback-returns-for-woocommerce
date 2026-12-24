<?php
/**
 * Admin: environment diagnostics.
 *
 * @package ReturnOS
 *
 * @var array $checks Graded checks.
 * @var array $data   Raw environment data.
 */

defined( 'ABSPATH' ) || exit;

$returnos_check_icons = array(
	'ok'      => 'dashicons-yes-alt',
	'warning' => 'dashicons-warning',
	'error'   => 'dashicons-dismiss',
);
?>

<div class="returnos-stack">
	<section class="returnos-card">
		<h2 class="returnos-card__title"><?php esc_html_e( 'Environment', 'boxback-returns-for-woocommerce' ); ?></h2>

		<ul class="returnos-checks">
			<?php foreach ( $checks as $returnos_check ) : ?>
				<?php $returnos_level = isset( $returnos_check_icons[ $returnos_check['level'] ] ) ? $returnos_check['level'] : 'warning'; ?>
				<li class="returnos-check returnos-check--<?php echo esc_attr( $returnos_check['level'] ); ?>">
					<span class="returnos-check__icon dashicons <?php echo esc_attr( $returnos_check_icons[ $returnos_level ] ); ?>" aria-hidden="true"></span>
					<span class="returnos-check__body">
						<strong class="returnos-check__label"><?php echo esc_html( $returnos_check['label'] ); ?></strong>
						<span class="returnos-check__detail"><?php echo esc_html( $returnos_check['detail'] ); ?></span>
					</span>
				</li>
			<?php endforeach; ?>
		</ul>
	</section>

	<section class="returnos-card">
		<h2 class="returnos-card__title"><?php esc_html_e( 'Details', 'boxback-returns-for-woocommerce' ); ?></h2>

		<dl class="returnos-facts returnos-facts--wide">
			<div class="returnos-facts__row">
				<dt><?php esc_html_e( 'Versions', 'boxback-returns-for-woocommerce' ); ?></dt>
				<dd>
					<bdi dir="ltr">
						<?php
						printf(
							'Boxback %s (DB %s) · WordPress %s · WooCommerce %s · PHP %s',
							esc_html( $data['plugin_version'] ),
							esc_html( isset( $data['db_version'] ) ? $data['db_version'] : '' ),
							esc_html( $data['wp_version'] ),
							esc_html( $data['wc_version'] ),
							esc_html( $data['php_version'] )
						);
						?>
					</bdi>
				</dd>
			</div>
			<div class="returnos-facts__row">
				<dt><?php esc_html_e( 'Order storage', 'boxback-returns-for-woocommerce' ); ?></dt>
				<dd><?php echo $data['hpos'] ? esc_html__( 'High-Performance Order Storage', 'boxback-returns-for-woocommerce' ) : esc_html__( 'Posts table', 'boxback-returns-for-woocommerce' ); ?></dd>
			</div>
			<div class="returnos-facts__row">
				<dt><?php esc_html_e( 'Currency and tax', 'boxback-returns-for-woocommerce' ); ?></dt>
				<dd>
					<?php
					printf(
						'%s · %s · %s',
						'<bdi>' . esc_html( $data['currency'] ) . '</bdi>',
						$data['taxes_enabled'] ? esc_html__( 'taxes on', 'boxback-returns-for-woocommerce' ) : esc_html__( 'taxes off', 'boxback-returns-for-woocommerce' ),
						$data['prices_include_tax'] ? esc_html__( 'prices include tax', 'boxback-returns-for-woocommerce' ) : esc_html__( 'prices exclude tax', 'boxback-returns-for-woocommerce' )
					);
					?>
				</dd>
			</div>
			<div class="returnos-facts__row">
				<dt><?php esc_html_e( 'Coupons', 'boxback-returns-for-woocommerce' ); ?></dt>
				<dd><?php echo ! empty( $data['coupons_enabled'] ) ? esc_html__( 'Enabled', 'boxback-returns-for-woocommerce' ) : esc_html__( 'Disabled', 'boxback-returns-for-woocommerce' ); ?></dd>
			</div>
			<div class="returnos-facts__row">
				<dt><?php esc_html_e( 'Store timezone', 'boxback-returns-for-woocommerce' ); ?></dt>
				<dd><bdi><?php echo esc_html( $data['timezone'] ); ?></bdi></dd>
			</div>
			<div class="returnos-facts__row">
				<dt><?php esc_html_e( 'Open requests', 'boxback-returns-for-woocommerce' ); ?></dt>
				<dd><?php echo esc_html( $data['open_requests'] ); ?></dd>
			</div>
		</dl>
	</section>

	<section class="returnos-card">
		<h2 class="returnos-card__title"><?php esc_html_e( 'Copy for support', 'boxback-returns-for-woocommerce' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Paste this into a support thread so the first reply can be a fix rather than a question.', 'boxback-returns-for-woocommerce' ); ?></p>
		<textarea class="large-text code returnos-support" rows="10" readonly="readonly" dir="ltr" data-returnos-select="1" aria-label="<?php esc_attr_e( 'Copy for support', 'boxback-returns-for-woocommerce' ); ?>"><?php echo esc_textarea( wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ); ?></textarea>
	</section>
</div>
