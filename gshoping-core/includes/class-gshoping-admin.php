<?php
/**
 * Administration pages for Gshoping.
 *
 * @package Gshoping
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers and renders Gshoping administration pages.
 */
final class Gshoping_Admin {
	/**
	 * Register administration hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_gshoping_record_stock_movement', array( __CLASS__, 'record_stock_movement' ) );
		add_action( 'admin_post_gshoping_reverse_stock_movement', array( __CLASS__, 'reverse_stock_movement' ) );
		add_action( 'admin_post_gshoping_export_inventory_csv', array( __CLASS__, 'export_inventory_csv' ) );
		add_action( 'admin_post_gshoping_print_inventory_report', array( __CLASS__, 'print_inventory_report' ) );
	}

	/**
	 * Add the Gshoping dashboard and inventory pages.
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

		add_submenu_page(
			'gshoping',
			__( 'Audit log', 'gshoping' ),
			__( 'Audit log', 'gshoping' ),
			'gshoping_manage_settings',
			'gshoping-audit-log',
			array( __CLASS__, 'render_audit_log_page' )
		);

		add_menu_page(
			__( 'Inventory', 'gshoping' ),
			__( 'Inventory', 'gshoping' ),
			'gshoping_manage_inventory',
			'gshoping-inventory',
			array( __CLASS__, 'render_inventory_page' ),
			'dashicons-archive',
			57
		);
	}


	/**
	 * Export bounded stock-on-hand or low-stock ledger rows as a safe CSV.
	 */
	public static function export_inventory_csv() {
		if ( ! current_user_can( 'gshoping_manage_inventory' ) ) {
			wp_die( esc_html__( 'You cannot export inventory reports.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'gshoping_export_inventory_csv' );
		$branch_id = isset( $_POST['branch_id'] ) ? absint( wp_unslash( $_POST['branch_id'] ) ) : 0;
		$report_type = isset( $_POST['report_type'] ) ? sanitize_key( wp_unslash( $_POST['report_type'] ) ) : '';
		if ( ! in_array( $report_type, array( 'stock_on_hand', 'low_stock' ), true ) ) {
			wp_die( esc_html__( 'Choose a valid inventory report to export.', 'gshoping' ) );
		}
		if ( $branch_id ) {
			global $wpdb;
			$branch_exists = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %d AND is_active = 1', $wpdb->prefix . 'gshoping_branches', $branch_id ) );
			if ( ! $branch_exists ) {
				wp_die( esc_html__( 'The selected store is not available.', 'gshoping' ) );
			}
		}
		$filename_type = 'stock_on_hand' === $report_type ? 'stock-on-hand' : 'low-stock';
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="gshoping-' . $filename_type . '-' . current_time( 'Y-m-d' ) . '.csv"' );
		$output = fopen( 'php://output', 'w' );
		if ( false === $output ) {
			wp_die( esc_html__( 'The CSV export could not be opened.', 'gshoping' ) );
		}
		fwrite( $output, pack( 'C*', 239, 187, 191 ) );
		if ( 'stock_on_hand' === $report_type ) {
			$report = Gshoping_Inventory::get_stock_on_hand_report( $branch_id, 1000 );
			fputcsv( $output, array( 'Branch ID', 'Store', 'Product ID', 'Variation ID', 'Product', 'Quantity on hand', 'Unit' ), ',', '"', '\\' );
			foreach ( $report['items'] as $item ) {
				fputcsv( $output, array( $item->branch_id, self::csv_safe_value( $item->branch_name ? $item->branch_name : $item->branch_id ), $item->product_id, $item->variation_id, self::csv_safe_value( $item->product_name ), $item->quantity, self::csv_safe_value( $item->unit ) ), ',', '"', '\\' );
			}
		} else {
			$items = Gshoping_Inventory::get_low_stock_items( 500, $branch_id );
			fputcsv( $output, array( 'Branch ID', 'Product ID', 'Variation ID', 'Product', 'Current quantity', 'Low-stock threshold', 'Unit' ), ',', '"', '\\' );
			foreach ( $items as $item ) {
				fputcsv( $output, array( $item->branch_id, $item->product_id, $item->variation_id, self::csv_safe_value( $item->product_name ), $item->quantity, $item->threshold, self::csv_safe_value( $item->unit ) ), ',', '"', '\\' );
			}
		}
		fclose( $output );
		exit;
	}

	/**
	 * Render a print-friendly inventory report that can be saved as PDF by the browser.
	 */
	public static function print_inventory_report() {
		if ( ! current_user_can( 'gshoping_manage_inventory' ) ) {
			wp_die( esc_html__( 'You cannot print inventory reports.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'gshoping_print_inventory_report' );
		$branch_id  = isset( $_GET['branch_id'] ) ? absint( wp_unslash( $_GET['branch_id'] ) ) : 0;
		$report_type = isset( $_GET['report_type'] ) ? sanitize_key( wp_unslash( $_GET['report_type'] ) ) : '';
		if ( ! in_array( $report_type, array( 'stock_on_hand', 'low_stock' ), true ) ) {
			wp_die( esc_html__( 'Choose a valid inventory report to print.', 'gshoping' ) );
		}
		if ( $branch_id ) {
			global $wpdb;
			$branch_exists = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %d AND is_active = 1', $wpdb->prefix . 'gshoping_branches', $branch_id ) );
			if ( ! $branch_exists ) {
				wp_die( esc_html__( 'The selected store is not available.', 'gshoping' ) );
			}
		}
		$is_stock_report = 'stock_on_hand' === $report_type;
		$title           = $is_stock_report ? __( 'Stock on hand', 'gshoping' ) : __( 'Low stock report', 'gshoping' );
		$rows            = $is_stock_report ? Gshoping_Inventory::get_stock_on_hand_report( $branch_id, 1000 ) : Gshoping_Inventory::get_low_stock_items( 500, $branch_id );
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		?>
		<!doctype html>
		<html <?php language_attributes(); ?>>
		<head>
			<meta charset="<?php bloginfo( 'charset' ); ?>">
			<meta name="viewport" content="width=device-width, initial-scale=1">
			<title><?php echo esc_html( $title . ' — ' . get_bloginfo( 'name' ) ); ?></title>
			<style>
				body{font:14px/1.5 Arial,sans-serif;color:#111;margin:24px}
				header{display:flex;justify-content:space-between;align-items:flex-start;gap:16px}
				h1{font-size:22px;margin:0 0 6px}p{margin:4px 0 14px}
				table{width:100%;border-collapse:collapse;margin-top:16px}
				th,td{border:1px solid #bbb;padding:7px;text-align:left;overflow-wrap:anywhere}
				th{background:#eee} .actions{margin:0 0 18px}
				@media print{body{margin:10mm}.actions{display:none}thead{display:table-header-group}tr{break-inside:avoid}}
				@media screen and (max-width:600px){body{margin:12px}header{display:block}}
			</style>
		</head>
		<body>
			<div class="actions"><button type="button" onclick="window.print()"><?php echo esc_html__( 'Print / Save as PDF', 'gshoping' ); ?></button></div>
			<header><div><h1><?php echo esc_html( get_bloginfo( 'name' ) ); ?></h1><p><?php echo esc_html( $title ); ?></p></div><div><?php echo esc_html( current_time( 'Y-m-d H:i' ) ); ?></div></header>
			<?php if ( $branch_id ) : ?>
				<?php /* translators: %d: selected store ID. */ ?>
				<p><?php echo esc_html( sprintf( __( 'Store ID: %d', 'gshoping' ), $branch_id ) ); ?></p>
			<?php else : ?>
				<p><?php echo esc_html__( 'All active stores', 'gshoping' ); ?></p>
			<?php endif; ?>
			<?php if ( $is_stock_report ) : ?>
				<?php /* translators: %1$d: number of balance rows; %2$s: total stock quantity. */ ?>
				<p><?php echo esc_html( sprintf( __( 'Balance rows: %1$d | Total quantity: %2$s', 'gshoping' ), $rows['balance_count'], number_format_i18n( $rows['total_quantity'], 6 ) ) ); ?></p>
				<?php if ( $rows['truncated'] ) : ?>
					<p><?php echo esc_html__( 'This report is limited to the first 1,000 balances. Use a store filter to narrow the report.', 'gshoping' ); ?></p>
				<?php endif; ?>
				<table><thead><tr><th><?php echo esc_html__( 'Store', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Product / variation', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Quantity', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Unit', 'gshoping' ); ?></th></tr></thead><tbody>
				<?php foreach ( $rows['items'] as $item ) : ?>
					<tr>
						<td><?php echo esc_html( $item->branch_name ? $item->branch_name : $item->branch_id ); ?></td>
						<td><?php echo esc_html( $item->product_name ); ?></td>
						<td><?php echo esc_html( number_format_i18n( $item->quantity, 6 ) ); ?></td>
						<td><?php echo esc_html( $item->unit ? $item->unit : '—' ); ?></td>
					</tr>
				<?php endforeach; ?>
				<?php if ( empty( $rows['items'] ) ) : ?>
					<tr><td colspan="4"><?php echo esc_html__( 'No stock balance rows found.', 'gshoping' ); ?></td></tr>
				<?php endif; ?>
				</tbody></table>
			<?php else : ?>
				<?php /* translators: %d: number of low-stock products. */ ?>
				<p><?php echo esc_html( sprintf( __( 'Low-stock items found: %d', 'gshoping' ), count( $rows ) ) ); ?></p>
				<table><thead><tr><th><?php echo esc_html__( 'Store ID', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Product', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Current quantity', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Threshold', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Unit', 'gshoping' ); ?></th></tr></thead><tbody>
				<?php foreach ( $rows as $item ) : ?>
					<tr>
						<td><?php echo esc_html( $item->branch_id ); ?></td>
						<td><?php echo esc_html( $item->product_name ); ?></td>
						<td><?php echo esc_html( $item->quantity ); ?></td>
						<td><?php echo esc_html( $item->threshold ); ?></td>
						<td><?php echo esc_html( $item->unit ? $item->unit : '—' ); ?></td>
					</tr>
				<?php endforeach; ?>
				<?php if ( empty( $rows ) ) : ?>
					<tr><td colspan="5"><?php echo esc_html__( 'No low-stock items were found.', 'gshoping' ); ?></td></tr>
				<?php endif; ?>
				</tbody></table>
			<?php endif; ?>
		</body>
		</html>
		<?php
		exit;
	}

	/**
	 * Protect CSV text cells from spreadsheet formula execution.
	 *
	 * @param mixed $value Cell value.
	 * @return string
	 */
	private static function csv_safe_value( $value ) {
		$value = (string) $value;
		return preg_match( '/^[\\s]*[=+@-]/', $value ) ? "'" . $value : $value;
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
			<p><?php echo esc_html__( 'Core operational modules are implemented. Complete the documented shop setup, release acceptance and external provider checks before go-live.', 'gshoping' ); ?></p>
			<div class="notice notice-info inline"><p><?php echo esc_html__( 'Pre-launch checks remain: verify shop settings, payment and delivery providers, backups, owner acceptance and local tax requirements. Gshoping receipts and management invoices are not IRD/CBMS tax invoices.', 'gshoping' ); ?></p></div>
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

	/**
	 * Render the inventory movement form and recent ledger entries.
	 */
	public static function render_inventory_page() {
		if ( ! current_user_can( 'gshoping_manage_inventory' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage inventory.', 'gshoping' ) );
		}

		if ( ! class_exists( 'WooCommerce' ) ) {
			wp_die( esc_html__( 'Install and activate WooCommerce before managing stock.', 'gshoping' ) );
		}

		global $wpdb;
		$branch_table = $wpdb->prefix . 'gshoping_branches';
		$branches     = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, name, code FROM %i WHERE is_active = 1 ORDER BY name ASC',
				$branch_table
			)
		);
		$products = wc_get_products(
			array(
				'limit'   => 100,
				'status'  => array( 'publish', 'private', 'draft' ),
				'orderby' => 'name',
				'order'   => 'ASC',
				'return'  => 'objects',
			)
		);
		// Keep the manual form aligned with record_movement(); purchases, returns
		// and transfers are recorded only by their dedicated source workflows.
		$movement_types = array(
			'opening'        => __( 'Opening stock', 'gshoping' ),
			'adjustment_in'  => __( 'Adjustment in', 'gshoping' ),
			'adjustment_out' => __( 'Adjustment out', 'gshoping' ),
			'damaged'        => __( 'Damaged stock', 'gshoping' ),
			'expired'        => __( 'Expired stock', 'gshoping' ),
		);
		$selected_branch  = isset( $_GET['branch_id'] ) ? absint( $_GET['branch_id'] ) : 0;
		$selected_product = isset( $_GET['product_id'] ) ? absint( $_GET['product_id'] ) : 0;
		$stock_on_hand = Gshoping_Inventory::get_stock_on_hand_report( $selected_branch, 500 );
		$recent_movements = Gshoping_Inventory::get_recent_movements( 50, $selected_branch );
		$low_stock_items  = Gshoping_Inventory::get_low_stock_items( 500, $selected_branch );
		$can_view_valuation = current_user_can( 'gshoping_manage_accounting' ) || current_user_can( 'manage_woocommerce' );
		$stock_valuation   = $can_view_valuation ? Gshoping_Inventory::get_stock_valuation( 500 ) : array(
			'items' => array(),
			'total' => 0,
		);
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Inventory', 'gshoping' ); ?></h1>
			<p><?php echo esc_html__( 'Record opening stock, receipts, returns and controlled adjustments. Every change is recorded in the stock ledger.', 'gshoping' ); ?></p>
			<?php if ( isset( $_GET['gshoping_result'] ) && 'success' === sanitize_key( wp_unslash( $_GET['gshoping_result'] ) ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html__( 'Stock movement recorded successfully.', 'gshoping' ); ?></p></div>
			<?php elseif ( isset( $_GET['gshoping_result'] ) && 'error' === sanitize_key( wp_unslash( $_GET['gshoping_result'] ) ) ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html__( 'Stock movement could not be recorded. Check the quantity, reason, branch and permissions.', 'gshoping' ); ?></p></div>
			<?php endif; ?>

			<h2><?php echo esc_html__( 'Record stock movement', 'gshoping' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="gshoping_record_stock_movement">
				<?php wp_nonce_field( 'gshoping_record_stock_movement' ); ?>
				<table class="form-table" role="presentation">
					<tbody>
						<tr>
							<th scope="row"><label for="gshoping_branch_id"><?php echo esc_html__( 'Store', 'gshoping' ); ?></label></th>
							<td>
								<select name="branch_id" id="gshoping_branch_id" required>
									<option value=""><?php echo esc_html__( 'Select store', 'gshoping' ); ?></option>
									<?php foreach ( $branches as $branch ) : ?>
										<option value="<?php echo esc_attr( $branch->id ); ?>"><?php echo esc_html( $branch->name . ' (' . $branch->code . ')' ); ?></option>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="gshoping_product_id"><?php echo esc_html__( 'Product', 'gshoping' ); ?></label></th>
							<td>
								<select name="product_id" id="gshoping_product_id" required>
									<option value=""><?php echo esc_html__( 'Select product', 'gshoping' ); ?></option>
									<?php foreach ( $products as $product ) : ?>
										<?php if ( ! $product->is_type( 'variation' ) ) : ?>
											<option value="<?php echo esc_attr( $product->get_id() ); ?>"><?php echo esc_html( $product->get_name() ); ?></option>
										<?php endif; ?>
									<?php endforeach; ?>
								</select>
								<p class="description"><?php echo esc_html__( 'For a specific variation, enter its variation ID below.', 'gshoping' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="gshoping_variation_id"><?php echo esc_html__( 'Variation ID', 'gshoping' ); ?></label></th>
							<td><input type="number" min="0" step="1" name="variation_id" id="gshoping_variation_id" value="0"></td>
						</tr>
						<tr>
							<th scope="row"><label for="gshoping_movement_type"><?php echo esc_html__( 'Movement type', 'gshoping' ); ?></label></th>
							<td>
								<select name="movement_type" id="gshoping_movement_type" required>
									<?php foreach ( $movement_types as $type => $label ) : ?>
										<option value="<?php echo esc_attr( $type ); ?>"><?php echo esc_html( $label ); ?></option>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="gshoping_quantity"><?php echo esc_html__( 'Quantity', 'gshoping' ); ?></label></th>
							<td><input type="number" min="0.000001" step="0.000001" name="quantity" id="gshoping_quantity" required></td>
						</tr>
						<tr>
							<th scope="row"><label for="gshoping_note"><?php echo esc_html__( 'Reason / note', 'gshoping' ); ?></label></th>
							<td><textarea name="note" id="gshoping_note" rows="3" class="large-text" required></textarea></td>
						</tr>
					</tbody>
				</table>
				<?php submit_button( __( 'Record stock movement', 'gshoping' ) ); ?>
			</form>

			<h2><?php echo esc_html__( 'Current stock balance', 'gshoping' ); ?></h2>
			<form method="get">
				<input type="hidden" name="page" value="gshoping-inventory">
				<select name="branch_id" required>
					<option value=""><?php echo esc_html__( 'Select store', 'gshoping' ); ?></option>
					<?php foreach ( $branches as $branch ) : ?>
						<option value="<?php echo esc_attr( $branch->id ); ?>" <?php selected( $selected_branch, $branch->id ); ?>><?php echo esc_html( $branch->name ); ?></option>
					<?php endforeach; ?>
				</select>
				<select name="product_id" required>
					<option value=""><?php echo esc_html__( 'Select product', 'gshoping' ); ?></option>
					<?php foreach ( $products as $product ) : ?>
						<?php if ( ! $product->is_type( 'variation' ) ) : ?>
							<option value="<?php echo esc_attr( $product->get_id() ); ?>" <?php selected( $selected_product, $product->get_id() ); ?>><?php echo esc_html( $product->get_name() ); ?></option>
						<?php endif; ?>
					<?php endforeach; ?>
				</select>
				<?php submit_button( __( 'View balance', 'gshoping' ), 'secondary', 'submit', false ); ?>
			</form>
			<?php if ( $selected_branch && $selected_product ) : ?>
				<p><strong><?php echo esc_html( Gshoping_Inventory::get_stock_balance( $selected_branch, $selected_product ) ); ?></strong> <?php echo esc_html__( 'units available in the selected store.', 'gshoping' ); ?></p>
			<?php endif; ?>


			<h2><?php echo esc_html__( 'Stock on hand', 'gshoping' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="gshoping-inventory-export">
				<input type="hidden" name="action" value="gshoping_export_inventory_csv">
				<input type="hidden" name="report_type" value="stock_on_hand">
				<input type="hidden" name="branch_id" value="<?php echo esc_attr( $selected_branch ); ?>">
				<?php wp_nonce_field( 'gshoping_export_inventory_csv' ); ?>
				<?php submit_button( __( 'Export stock-on-hand CSV', 'gshoping' ), 'secondary', 'submit', false ); ?>
			</form>
			<?php
			$stock_print_url = wp_nonce_url(
				add_query_arg(
					array(
						'action'      => 'gshoping_print_inventory_report',
						'report_type' => 'stock_on_hand',
						'branch_id'   => $selected_branch,
					),
					admin_url( 'admin-post.php' )
				),
				'gshoping_print_inventory_report'
			);
			?>
			<a class="button" href="<?php echo esc_url( $stock_print_url ); ?>" target="_blank" rel="noopener"><?php echo esc_html__( 'Print / Save stock-on-hand PDF', 'gshoping' ); ?></a>

			<p><?php echo esc_html__( 'Shows ledger quantities for every product and variation. Choose a store in the filter above to narrow the report; no stock is changed by viewing this report.', 'gshoping' ); ?></p>
			<p><strong><?php echo esc_html__( 'Displayed balance quantity total:', 'gshoping' ); ?></strong> <?php echo esc_html( number_format_i18n( $stock_on_hand['total_quantity'], 6 ) ); ?> |
				<strong><?php echo esc_html__( 'Balance rows:', 'gshoping' ); ?></strong> <?php echo esc_html( $stock_on_hand['balance_count'] ); ?></p>
			<?php if ( $stock_on_hand['truncated'] ) : ?>
				<p class="description"><?php echo esc_html__( 'The table is limited to the first 500 balance rows. Filter by store to narrow the results.', 'gshoping' ); ?></p>
			<?php endif; ?>
			<table class="widefat striped">
				<thead><tr><th><?php echo esc_html__( 'Store', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Product / variation', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Quantity on hand', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Unit', 'gshoping' ); ?></th></tr></thead>
				<tbody>
					<?php if ( empty( $stock_on_hand['items'] ) ) : ?>
						<tr><td colspan="4"><?php echo esc_html__( 'No stock balance rows found for this store.', 'gshoping' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $stock_on_hand['items'] as $stock_item ) : ?>
							<tr><td><?php echo esc_html( $stock_item->branch_name ? $stock_item->branch_name : $stock_item->branch_id ); ?></td><td><?php echo esc_html( $stock_item->product_name ); ?></td><td><?php echo esc_html( number_format_i18n( $stock_item->quantity, 6 ) ); ?></td><td><?php echo esc_html( $stock_item->unit ? $stock_item->unit : '—' ); ?></td></tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>

			<h2><?php echo esc_html__( 'Low stock alerts', 'gshoping' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="gshoping-inventory-export">
				<input type="hidden" name="action" value="gshoping_export_inventory_csv">
				<input type="hidden" name="report_type" value="low_stock">
				<input type="hidden" name="branch_id" value="<?php echo esc_attr( $selected_branch ); ?>">
				<?php wp_nonce_field( 'gshoping_export_inventory_csv' ); ?>
				<?php submit_button( __( 'Export low-stock CSV', 'gshoping' ), 'secondary', 'submit', false ); ?>
			</form>
			<?php
			$low_stock_print_url = wp_nonce_url(
				add_query_arg(
					array(
						'action'      => 'gshoping_print_inventory_report',
						'report_type' => 'low_stock',
						'branch_id'   => $selected_branch,
					),
					admin_url( 'admin-post.php' )
				),
				'gshoping_print_inventory_report'
			);
			?>
			<a class="button" href="<?php echo esc_url( $low_stock_print_url ); ?>" target="_blank" rel="noopener"><?php echo esc_html__( 'Print / Save low-stock PDF', 'gshoping' ); ?></a>

			<p><?php echo esc_html__( 'Items at or below their WooCommerce low-stock threshold are listed here. The selected store filter above also applies to this report. Set a product-specific low-stock amount in WooCommerce, or use the store-wide threshold.', 'gshoping' ); ?></p>
			<table class="widefat striped">
				<thead><tr>
					<th><?php echo esc_html__( 'Store ID', 'gshoping' ); ?></th>
					<th><?php echo esc_html__( 'Product', 'gshoping' ); ?></th>
					<th><?php echo esc_html__( 'Current stock', 'gshoping' ); ?></th>
					<th><?php echo esc_html__( 'Low-stock threshold', 'gshoping' ); ?></th>
					<th><?php echo esc_html__( 'Unit', 'gshoping' ); ?></th>
				</tr></thead>
				<tbody>
					<?php if ( empty( $low_stock_items ) ) : ?>
						<tr><td colspan="5"><?php echo esc_html__( 'No low-stock items were found in the inspected ledger balances.', 'gshoping' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $low_stock_items as $low_stock_item ) : ?>
							<tr>
								<td><?php echo esc_html( $low_stock_item->branch_id ); ?></td>
								<td><?php echo esc_html( $low_stock_item->product_name ); ?></td>
								<td><?php echo esc_html( $low_stock_item->quantity ); ?></td>
								<td><?php echo esc_html( $low_stock_item->threshold ); ?></td>
								<td><?php echo esc_html( $low_stock_item->unit ? $low_stock_item->unit : '—' ); ?></td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>

			<?php if ( $can_view_valuation ) : ?>
				<h2><?php echo esc_html__( 'Stock valuation (weighted-average cost)', 'gshoping' ); ?></h2>
				<p><?php echo esc_html__( 'Valuation uses the moving weighted-average cost stored with stock movements. Balances with incomplete historical cost are excluded and shown separately until reconciled.', 'gshoping' ); ?></p>
				<p><strong><?php echo esc_html__( 'Total valued stock:', 'gshoping' ); ?></strong> <?php echo wp_kses_post( wc_price( $stock_valuation['total'] ) ); ?></p>
				<?php if ( ! empty( $stock_valuation['unvalued_count'] ) ) : ?>
					<?php
					/* translators: 1: Number of stock balances, 2: Total quantity in those balances. */
					$unvalued_notice_template = __( '%1$d stock balances (%2$s total quantity) have incomplete cost history and are excluded from this valuation.', 'gshoping' );
					$unvalued_notice = sprintf( $unvalued_notice_template, $stock_valuation['unvalued_count'], $stock_valuation['unvalued_quantity'] );
					?>
					<div class="notice notice-warning inline"><p><?php echo esc_html( $unvalued_notice ); ?></p></div>
				<?php endif; ?>
				<?php if ( ! empty( $stock_valuation['truncated'] ) ) : ?>
					<?php
					/* translators: 1: Number of displayed balances, 2: Total number of balances. */
					$valuation_limit_notice = sprintf( __( 'Showing details for the first %1$d of %2$d stock balances; the total value above includes every balance.', 'gshoping' ), count( $stock_valuation['items'] ) + count( $stock_valuation['unvalued_items'] ), $stock_valuation['balance_count'] );
					?>
					<p class="description"><?php echo esc_html( $valuation_limit_notice ); ?></p>
				<?php endif; ?>
				<table class="widefat striped">
					<thead><tr>
						<th><?php echo esc_html__( 'Store ID', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Product', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Quantity', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Unit cost', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Stock value', 'gshoping' ); ?></th>
					</tr></thead>
					<tbody>
						<?php if ( empty( $stock_valuation['items'] ) ) : ?>
							<tr><td colspan="5"><?php echo esc_html__( 'No stock balances with complete cost history were found.', 'gshoping' ); ?></td></tr>
						<?php else : ?>
							<?php foreach ( $stock_valuation['items'] as $valuation_item ) : ?>
								<tr>
									<td><?php echo esc_html( $valuation_item->branch_id ); ?></td>
									<td><?php echo esc_html( $valuation_item->product_name ); ?></td>
									<td><?php echo esc_html( $valuation_item->quantity ); ?></td>
									<td><?php echo wp_kses_post( wc_price( $valuation_item->unit_cost ) ); ?></td>
									<td><?php echo wp_kses_post( wc_price( $valuation_item->stock_value ) ); ?></td>
								</tr>
							<?php endforeach; ?>
						<?php endif; ?>
					</tbody>
				</table>
			<?php endif; ?>

			<h2><?php echo esc_html__( 'Stock reconciliation', 'gshoping' ); ?></h2>
			<p><?php echo esc_html__( 'Compares WooCommerce-managed stock with the combined Gshoping ledger quantity across all stores. Differences need review; this report does not change stock.', 'gshoping' ); ?></p>
			<?php $reconciliation_items = Gshoping_Inventory::get_reconciliation_report( 1000 ); ?>
			<table class="widefat striped">
				<thead><tr>
					<th><?php echo esc_html__( 'Product', 'gshoping' ); ?></th>
					<th><?php echo esc_html__( 'WooCommerce stock', 'gshoping' ); ?></th>
					<th><?php echo esc_html__( 'Ledger stock (all stores)', 'gshoping' ); ?></th>
					<th><?php echo esc_html__( 'Difference', 'gshoping' ); ?></th>
					<th><?php echo esc_html__( 'Result', 'gshoping' ); ?></th>
				</tr></thead>
				<tbody>
					<?php if ( empty( $reconciliation_items ) ) : ?>
						<tr><td colspan="5"><?php echo esc_html__( 'No WooCommerce-managed stock items were found in the inspected products.', 'gshoping' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $reconciliation_items as $reconciliation_item ) : ?>
							<tr>
								<td><?php echo esc_html( $reconciliation_item['product_name'] ); ?></td>
								<td><?php echo esc_html( number_format_i18n( $reconciliation_item['woocommerce_stock'], 6 ) ); ?></td>
								<td><?php echo esc_html( number_format_i18n( $reconciliation_item['ledger_quantity'], 6 ) ); ?></td>
								<td><?php echo esc_html( number_format_i18n( $reconciliation_item['difference'], 6 ) ); ?></td>
								<td><?php echo esc_html( $reconciliation_item['matches'] ? __( 'Match', 'gshoping' ) : __( 'Review difference', 'gshoping' ) ); ?></td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>

			<p><?php echo esc_html__( 'Movement history below follows the selected store filter above; select all stores to view the combined ledger.', 'gshoping' ); ?></p>
			<h2><?php echo esc_html__( 'Recent stock movements', 'gshoping' ); ?></h2>
			<table class="widefat striped">
				<thead><tr>
					<th><?php echo esc_html__( 'Date', 'gshoping' ); ?></th>
					<th><?php echo esc_html__( 'Store', 'gshoping' ); ?></th>
					<th><?php echo esc_html__( 'Product', 'gshoping' ); ?></th>
					<th><?php echo esc_html__( 'Movement', 'gshoping' ); ?></th>
					<th><?php echo esc_html__( 'Quantity', 'gshoping' ); ?></th>
					<th><?php echo esc_html__( 'Reason / note', 'gshoping' ); ?></th>
					<th><?php echo esc_html__( 'Recorded by', 'gshoping' ); ?></th>
					<th><?php echo esc_html__( 'Correction', 'gshoping' ); ?></th>
				</tr></thead>
				<tbody>
					<?php if ( empty( $recent_movements ) ) : ?>
						<tr><td colspan="8"><?php echo esc_html__( 'No stock movements have been recorded yet.', 'gshoping' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $recent_movements as $movement ) : ?>
							<tr>
								<td><?php echo esc_html( $movement->created_at ); ?></td>
								<td><?php echo esc_html( $movement->branch_name ); ?></td>
								<td><?php echo esc_html( $movement->product_name . ( $movement->variation_name ? ' — ' . $movement->variation_name : '' ) ); ?></td>
								<td><?php echo esc_html( ucwords( str_replace( '_', ' ', $movement->movement_type ) ) ); ?></td>
								<td><?php echo esc_html( $movement->quantity ); ?></td>
								<td><?php echo esc_html( $movement->note ); ?></td>
								<td><?php echo esc_html( $movement->user_name ); ?></td>
								<td>
									<?php if ( current_user_can( 'gshoping_manage_inventory' ) && in_array( $movement->movement_type, array( 'opening', 'adjustment_in', 'adjustment_out', 'damaged', 'expired' ), true ) && '' === (string) $movement->reference_type ) : ?>
										<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
											<input type="hidden" name="action" value="gshoping_reverse_stock_movement">
											<input type="hidden" name="movement_id" value="<?php echo esc_attr( $movement->id ); ?>">
											<?php wp_nonce_field( 'gshoping_reverse_stock_movement_' . $movement->id ); ?>
											<input type="text" name="reason" required maxlength="500" placeholder="<?php echo esc_attr__( 'Correction reason', 'gshoping' ); ?>">
											<button type="submit" class="button button-small"><?php echo esc_html__( 'Reverse', 'gshoping' ); ?></button>
										</form>
									<?php elseif ( 'movement_reversal' === $movement->reference_type ) : ?>
										<?php /* translators: %d: Original stock movement ID. */ echo esc_html( sprintf( __( 'Reverses #%d', 'gshoping' ), (int) $movement->reference_id ) ); ?>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Render a read-only, paginated audit log for shop owners and administrators.
	 */
	public static function render_audit_log_page() {
		if ( ! current_user_can( 'gshoping_manage_settings' ) ) {
			wp_die( esc_html__( 'You do not have permission to review audit logs.', 'gshoping' ) );
		}

		global $wpdb;
		$table        = $wpdb->prefix . 'gshoping_audit_logs';
		$per_page     = 25;
		$current_page = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
		$offset       = ( $current_page - 1 ) * $per_page;
		$total        = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name uses the trusted WordPress prefix.
		$rows         = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT logs.id, logs.user_id, logs.action, logs.object_type, logs.object_id, logs.details, logs.created_at, users.display_name
				FROM %i AS logs
				LEFT JOIN %i AS users ON users.ID = logs.user_id
				ORDER BY logs.id DESC
				LIMIT %d OFFSET %d',
				$table,
				$wpdb->users,
				$per_page,
				$offset
			)
		);
		$total_pages = (int) ceil( $total / $per_page );
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Audit log', 'gshoping' ); ?></h1>
			<p><?php echo esc_html__( 'Read-only history of important shop, stock, accounting, product and staff activity. Network address hashes and secret values are not displayed.', 'gshoping' ); ?></p>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php echo esc_html__( 'Date (UTC)', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Staff member', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Action', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Record', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Details', 'gshoping' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $rows ) ) : ?>
						<tr><td colspan="5"><?php echo esc_html__( 'No audit events have been recorded yet.', 'gshoping' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $rows as $row ) : ?>
							<?php
							$details = json_decode( $row->details, true );
							$details = is_array( $details ) ? $details : array();
							?>
							<tr>
								<td><?php echo esc_html( $row->created_at ); ?></td>
								<td><?php echo esc_html( $row->display_name ? $row->display_name : __( 'System', 'gshoping' ) ); ?></td>
								<td><code><?php echo esc_html( $row->action ); ?></code></td>
								<td><?php echo esc_html( $row->object_type . ' #' . absint( $row->object_id ) ); ?></td>
								<td><code><?php echo esc_html( wp_json_encode( $details, JSON_UNESCAPED_UNICODE ) ); ?></code></td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
			<?php if ( $total_pages > 1 ) : ?>
				<div class="tablenav"><div class="tablenav-pages">
					<?php
					echo wp_kses_post(
						paginate_links(
							array(
								'base'      => add_query_arg( 'paged', '%#%' ),
								'format'    => '',
								'current'   => $current_page,
								'total'     => $total_pages,
								'prev_text' => __( 'Previous', 'gshoping' ),
								'next_text' => __( 'Next', 'gshoping' ),
							)
						)
					);
					?>
				</div></div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Reverse an eligible manual stock movement from the inventory page.
	 */
	public static function reverse_stock_movement() {
		if ( ! current_user_can( 'gshoping_manage_inventory' ) ) {
			wp_die( esc_html__( 'You do not have permission to reverse stock movements.', 'gshoping' ) );
		}
		$movement_id = isset( $_POST['movement_id'] ) ? absint( wp_unslash( $_POST['movement_id'] ) ) : 0;
		check_admin_referer( 'gshoping_reverse_stock_movement_' . $movement_id );
		$reason = isset( $_POST['reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['reason'] ) ) : '';
		$result = Gshoping_Inventory::reverse_movement( $movement_id, $reason );
		$redirect_url = add_query_arg(
			array(
				'page'            => 'gshoping-inventory',
				'gshoping_result' => is_wp_error( $result ) ? 'error' : 'success',
				'gshoping_error'  => is_wp_error( $result ) ? $result->get_error_code() : '',
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $redirect_url );
		exit;
	}

	/**
	 * Process a stock movement submitted from the inventory administration page.
	 */
	public static function record_stock_movement() {
		if ( ! current_user_can( 'gshoping_manage_inventory' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage inventory.', 'gshoping' ) );
		}

		check_admin_referer( 'gshoping_record_stock_movement' );

		$result = Gshoping_Inventory::record_movement(
			array(
				'branch_id'     => isset( $_POST['branch_id'] ) ? absint( wp_unslash( $_POST['branch_id'] ) ) : 0,
				'product_id'    => isset( $_POST['product_id'] ) ? absint( wp_unslash( $_POST['product_id'] ) ) : 0,
				'variation_id'  => isset( $_POST['variation_id'] ) ? absint( wp_unslash( $_POST['variation_id'] ) ) : 0,
				'movement_type' => isset( $_POST['movement_type'] ) ? sanitize_key( wp_unslash( $_POST['movement_type'] ) ) : '',
				'quantity'      => isset( $_POST['quantity'] ) ? sanitize_text_field( wp_unslash( $_POST['quantity'] ) ) : '',
				'note'          => isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '',
			)
		);

		if ( is_wp_error( $result ) ) {
			$redirect_url = add_query_arg(
				array(
					'page'             => 'gshoping-inventory',
					'gshoping_result'  => 'error',
					'gshoping_error'   => $result->get_error_code(),
				),
				admin_url( 'admin.php' )
			);
		} else {
			$redirect_url = add_query_arg(
				array(
					'page'             => 'gshoping-inventory',
					'gshoping_result'  => 'success',
					'gshoping_movement' => absint( $result ),
				),
				admin_url( 'admin.php' )
			);
		}

		wp_safe_redirect( $redirect_url );
		exit;
	}
}
