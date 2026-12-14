<?php
/**
 * Store configuration and launch-readiness checks.
 *
 * @package Gshoping
 */

defined( 'ABSPATH' ) || exit;

/**
 * Read-only diagnostics for the WooCommerce store configuration.
 *
 * WooCommerce remains the source of truth for currency, tax, shipping,
 * payment gateways, customer pages and transactional email settings.
 */
final class Gshoping_Readiness {
	/**
	 * Build the current configuration checklist.
	 *
	 * @return array<string,array<string,string>>
	 */
	public static function get_checks() {
		$woocommerce_active = class_exists( 'WooCommerce' );
		$currency           = $woocommerce_active ? get_woocommerce_currency() : '';
		$base_location      = $woocommerce_active && function_exists( 'wc_get_base_location' ) ? wc_get_base_location() : array();
		$country            = isset( $base_location['country'] ) ? $base_location['country'] : '';
		$timezone           = wp_timezone_string();
		$checks             = array();

		$checks['woocommerce'] = self::check(
			$woocommerce_active ? 'good' : 'critical',
			__( 'WooCommerce', 'gshoping' ),
			$woocommerce_active ? __( 'WooCommerce is active and owns the online commerce records.', 'gshoping' ) : __( 'Install and activate WooCommerce before using the storefront.', 'gshoping' ),
			admin_url( 'plugins.php' )
		);

		$checks['currency'] = self::check(
			'NPR' === $currency ? 'good' : 'warning',
			__( 'Store currency', 'gshoping' ),
			/* translators: %s: ISO currency code currently configured in WooCommerce. */
			$currency ? sprintf( __( 'Current currency: %s. Nepal shops commonly use NPR; verify this with the store owner.', 'gshoping' ), $currency ) : __( 'Currency cannot be read until WooCommerce is active.', 'gshoping' ),
			admin_url( 'admin.php?page=wc-settings#general' )
		);

		$checks['country'] = self::check(
			'NP' === $country ? 'good' : 'warning',
			__( 'Store base country', 'gshoping' ),
			/* translators: %s: ISO country code configured as the store base. */
			$country ? sprintf( __( 'Current base country: %s. Confirm the legal business address and tax jurisdiction.', 'gshoping' ), $country ) : __( 'Set the store address in WooCommerce settings.', 'gshoping' ),
			admin_url( 'admin.php?page=wc-settings#general' )
		);

		$checks['timezone'] = self::check(
			'Asia/Kathmandu' === $timezone ? 'good' : 'warning',
			__( 'WordPress timezone', 'gshoping' ),
			/* translators: %s: Current WordPress timezone identifier. */
			sprintf( __( 'Current timezone: %s. Nepal operations should normally use Asia/Kathmandu.', 'gshoping' ), $timezone ? $timezone : 'UTC' ),
			admin_url( 'options-general.php' )
		);

		$page_checks = array(
			'cart'     => array( 'cart', __( 'Cart page', 'gshoping' ) ),
			'checkout' => array( 'checkout', __( 'Checkout page', 'gshoping' ) ),
			'myaccount' => array( 'myaccount', __( 'Customer account page', 'gshoping' ) ),
		);
		foreach ( $page_checks as $key => $page_data ) {
			$page_id = $woocommerce_active ? wc_get_page_id( $page_data[0] ) : 0;
			$page    = $page_id > 0 ? get_post( $page_id ) : null;
			$valid   = $page && 'publish' === $page->post_status;
			$checks[ $key . '_page' ] = self::check(
				$valid ? 'good' : 'critical',
				$page_data[1],
				/* translators: %s: Title of the assigned WooCommerce page. */
				$valid ? sprintf( __( 'Assigned page: %s.', 'gshoping' ), $page->post_title ) : __( 'Assign a published WooCommerce page before accepting customer orders.', 'gshoping' ),
				admin_url( 'admin.php?page=wc-settings&tab=advanced' )
			);
		}

		$terms_page_id = $woocommerce_active ? absint( get_option( 'woocommerce_terms_page_id' ) ) : 0;
		$terms_page    = $terms_page_id ? get_post( $terms_page_id ) : null;
		$terms_valid   = $terms_page && 'publish' === $terms_page->post_status;
		$checks['terms_page'] = self::check(
			$terms_valid ? 'good' : 'warning',
			__( 'Terms and conditions page', 'gshoping' ),
			/* translators: %s: Title of the assigned terms and conditions page. */
			$terms_valid ? sprintf( __( 'Assigned page: %s.', 'gshoping' ), $terms_page->post_title ) : __( 'Assign and review a terms page before launch; legal text must be approved for the business.', 'gshoping' ),
			admin_url( 'admin.php?page=wc-settings&tab=advanced' )
		);

		$enabled_gateways = array();
		if ( $woocommerce_active && function_exists( 'WC' ) && WC() && WC()->payment_gateways() ) {
			foreach ( WC()->payment_gateways()->payment_gateways() as $gateway ) {
				if ( 'yes' === $gateway->enabled ) {
					$enabled_gateways[] = $gateway->get_title();
				}
			}
		}
		$checks['payments'] = self::check(
			! empty( $enabled_gateways ) ? 'good' : 'warning',
			__( 'Online payment methods', 'gshoping' ),
			/* translators: %s: Comma-separated names of enabled payment gateways. */
			! empty( $enabled_gateways ) ? sprintf( __( 'Enabled methods: %s. Verify live credentials and complete a provider-approved test transaction.', 'gshoping' ), implode( ', ', $enabled_gateways ) ) : __( 'No online payment gateway is enabled. Configure a provider only after verifying availability and fees in Nepal.', 'gshoping' ),
			admin_url( 'admin.php?page=wc-settings&tab=checkout' )
		);

		$shipping_methods = array();
		if ( $woocommerce_active && class_exists( 'WC_Shipping_Zones' ) ) {
			$zones = WC_Shipping_Zones::get_zones();
			$zones[] = array( 'zone_id' => 0 );
			foreach ( $zones as $zone_data ) {
				$zone = new WC_Shipping_Zone( isset( $zone_data['zone_id'] ) ? absint( $zone_data['zone_id'] ) : 0 );
				foreach ( $zone->get_shipping_methods( true ) as $method ) {
					if ( 'yes' === $method->enabled ) {
						$shipping_methods[] = $method->get_method_title();
					}
				}
			}
		}
		$shipping_methods = array_unique( $shipping_methods );
		$checks['shipping'] = self::check(
			! empty( $shipping_methods ) ? 'good' : 'warning',
			__( 'Shipping zones and methods', 'gshoping' ),
			/* translators: %s: Comma-separated names of enabled shipping methods. */
			! empty( $shipping_methods ) ? sprintf( __( 'Enabled methods found: %s. Test destination coverage and actual delivery charges.', 'gshoping' ), implode( ', ', $shipping_methods ) ) : __( 'No enabled shipping method was found. Configure zones and rates for the areas the shop can serve.', 'gshoping' ),
			admin_url( 'admin.php?page=wc-settings&tab=shipping' )
		);

		$tax_enabled = $woocommerce_active && 'yes' === get_option( 'woocommerce_calc_taxes' );
		$tax_rates   = $tax_enabled && class_exists( 'WC_Tax' ) ? WC_Tax::get_rates( '' ) : array();
		$checks['tax'] = self::check(
			$tax_enabled ? ( ! empty( $tax_rates ) ? 'good' : 'warning' ) : 'warning',
			__( 'Tax configuration', 'gshoping' ),
			$tax_enabled ? ( ! empty( $tax_rates ) ? __( 'Tax calculation is enabled and standard rates exist. A tax professional must verify the applicable Nepal rules.', 'gshoping' ) : __( 'Tax calculation is enabled but no standard tax rates were found. Verify whether rates are required.', 'gshoping' ) ) : __( 'WooCommerce tax calculation is disabled. Confirm the correct tax treatment with a Nepal tax professional before changing this setting.', 'gshoping' ),
			admin_url( 'admin.php?page=wc-settings&tab=tax' )
		);

		$checks['https'] = self::check(
			is_ssl() ? 'good' : 'critical',
			__( 'Secure HTTPS connection', 'gshoping' ),
			is_ssl() ? __( 'WordPress reports a secure HTTPS request.', 'gshoping' ) : __( 'The current request is not HTTPS. Production checkout must use valid HTTPS.', 'gshoping' ),
			admin_url( 'options-general.php' )
		);

		$checks['emails'] = self::check(
			'good',
			__( 'Transactional email settings', 'gshoping' ),
			__( 'Review WooCommerce email recipients, sender identity and delivery with a real mailbox; this diagnostic does not send test emails.', 'gshoping' ),
			admin_url( 'admin.php?page=wc-settings&tab=email' )
		);

		return $checks;
	}

	/**
	 * Create one escaped-ready diagnostic record.
	 *
	 * @param string $status Status key.
	 * @param string $label Display label.
	 * @param string $detail Explanation.
	 * @param string $url Admin destination.
	 * @return array<string,string>
	 */
	private static function check( $status, $label, $detail, $url ) {
		return array(
			'status' => $status,
			'label'  => $label,
			'detail' => $detail,
			'url'    => $url,
		);
	}

	/**
	 * Register the read-only diagnostics page.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
	}

	/**
	 * Add a submenu under Gshoping.
	 */
	public static function menu() {
		add_submenu_page(
			'gshoping',
			__( 'Store readiness', 'gshoping' ),
			__( 'Store readiness', 'gshoping' ),
			'manage_woocommerce',
			'gshoping-readiness',
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Render the configuration checklist.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to view store readiness.', 'gshoping' ) );
		}
		$checks = self::get_checks();
		$counts = array(
			'good'     => 0,
			'warning'  => 0,
			'critical' => 0,
		);
		foreach ( $checks as $check ) {
			++$counts[ $check['status'] ];
		}
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Store readiness', 'gshoping' ); ?></h1>
			<p><?php echo esc_html__( 'A read-only review of the WooCommerce settings that should be checked before online sales. This page never changes settings or activates payment providers.', 'gshoping' ); ?></p>
			<div class="notice notice-info inline"><p><?php echo esc_html__( 'A green result means a setting was detected, not that legal compliance, payment settlement or delivery coverage has been approved.', 'gshoping' ); ?></p></div>
			<?php /* translators: 1: Ready checks, 2: Checks to review, 3: Critical checks. */ ?>
			<p><strong><?php echo esc_html( sprintf( __( '%1$d ready · %2$d review · %3$d critical', 'gshoping' ), $counts['good'], $counts['warning'], $counts['critical'] ) ); ?></strong></p>
			<table class="widefat striped">
				<thead><tr><th><?php echo esc_html__( 'Check', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Status', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Details', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Settings', 'gshoping' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( $checks as $check ) : ?>
					<tr>
						<th scope="row"><?php echo esc_html( $check['label'] ); ?></th>
						<td><strong><?php echo esc_html( 'good' === $check['status'] ? __( 'Ready', 'gshoping' ) : ( 'critical' === $check['status'] ? __( 'Critical', 'gshoping' ) : __( 'Review', 'gshoping' ) ) ); ?></strong></td>
						<td><?php echo esc_html( $check['detail'] ); ?></td>
						<td><a href="<?php echo esc_url( $check['url'] ); ?>"><?php echo esc_html__( 'Open settings', 'gshoping' ); ?></a></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}
}
