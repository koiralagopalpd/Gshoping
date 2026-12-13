<?php
/**
 * Minimal administration landing page.
 *
 * @package Gshoping
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers and renders the Gshoping administration page.
 */
final class Gshoping_Admin {
	/**
	 * Register administration hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
	}

	/**
	 * Add the Gshoping dashboard menu.
	 */
	public static function menu() {
		add_menu_page(
			__( 'Gshoping', 'gshoping' ),
			__( 'Gshoping', 'gshoping' ),
			'gshoping_view_dashboard',
			'gshoping',
			array( __CLASS__, 'render_dashboard' ),
			'dashicons-store',
			56
		);
	}

	/**
	 * Render the Gshoping status dashboard.
	 */
	public static function render_dashboard() {
		if ( ! current_user_can( 'gshoping_view_dashboard' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'gshoping' ) );
		}

		global $wpdb;
		$branch_table = $wpdb->prefix . 'gshoping_branches';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table identifier is derived from the trusted WordPress prefix.
		$branch_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$branch_table} WHERE is_active = 1" );
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Gshoping Retail Management', 'gshoping' ); ?></h1>
			<p><?php echo esc_html__( 'Core foundation is installed. Operational modules are being developed in the documented roadmap order.', 'gshoping' ); ?></p>
			<div class="notice notice-info inline"><p><?php echo esc_html__( 'Development mode: do not use for live sales, stock valuation or tax invoices yet.', 'gshoping' ); ?></p></div>
			<table class="widefat striped" style="max-width:640px">
				<tbody>
					<tr><th><?php echo esc_html__( 'Active stores', 'gshoping' ); ?></th><td><?php echo esc_html( number_format_i18n( $branch_count ) ); ?></td></tr>
					<tr><th><?php echo esc_html__( 'Plugin version', 'gshoping' ); ?></th><td><?php echo esc_html( GSHOPING_VERSION ); ?></td></tr>
					<tr><th><?php echo esc_html__( 'WooCommerce', 'gshoping' ); ?></th><td><?php echo esc_html( class_exists( 'WooCommerce' ) ? __( 'Detected', 'gshoping' ) : __( 'Not detected — install WooCommerce before storefront integration.', 'gshoping' ) ); ?></td></tr>
				</tbody>
			</table>
		</div>
		<?php
	}
}
