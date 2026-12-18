<?php
/**
 * Purchase order creation and supplier purchasing records.
 *
 * @package Gshoping
 */

defined( 'ABSPATH' ) || exit;

/**
 * Creates draft and ordered purchase orders with validated line items.
 */
final class Gshoping_Purchases {
	/**
	 * Register purchase order administration routes.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_gshoping_create_purchase_order', array( __CLASS__, 'handle_create' ) );
		add_action( 'admin_post_gshoping_order_purchase_order', array( __CLASS__, 'handle_order' ) );
		add_action( 'admin_post_gshoping_export_purchase_report_csv', array( __CLASS__, 'handle_export_report_csv' ) );
	}

	/**
	 * Register the purchase order page.
	 */
	public static function menu() {
		add_submenu_page( 'gshoping', __( 'Purchase orders', 'gshoping' ), __( 'Purchase orders', 'gshoping' ), 'gshoping_manage_purchases', 'gshoping-purchase-orders', array( __CLASS__, 'render_page' ) );
	}

	/**
	 * Create a purchase order and its line items in one transaction.
	 *
	 * @param array $input Submitted header and line-item values.
	 * @return int|WP_Error New purchase order ID or an error.
	 */
	public static function create_order( $input ) {
		global $wpdb;

		if ( ! current_user_can( 'gshoping_manage_purchases' ) ) {
			return new WP_Error( 'gshoping_purchase_forbidden', __( 'You do not have permission to create purchase orders.', 'gshoping' ) );
		}
		$supplier_id = isset( $input['supplier_id'] ) ? absint( $input['supplier_id'] ) : 0;
		$supplier = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE id = %d AND is_active = 1',
				$wpdb->prefix . 'gshoping_suppliers',
				$supplier_id
			)
		);
		if ( ! $supplier ) {
			return new WP_Error( 'gshoping_purchase_supplier_invalid', __( 'Select an active supplier.', 'gshoping' ) );
		}

		$raw_lines = isset( $input['items'] ) && is_array( $input['items'] ) ? $input['items'] : array();
		$lines = array();
		$subtotal = 0.0;
		foreach ( $raw_lines as $raw_line ) {
			if ( ! is_array( $raw_line ) ) {
				return new WP_Error( 'gshoping_purchase_item_invalid', __( 'A purchase order line is invalid.', 'gshoping' ) );
			}
			$product_id = isset( $raw_line['product_id'] ) ? absint( $raw_line['product_id'] ) : 0;
			$variation_id = isset( $raw_line['variation_id'] ) ? absint( $raw_line['variation_id'] ) : 0;
			$quantity = isset( $raw_line['quantity'] ) ? wc_format_decimal( $raw_line['quantity'], 6 ) : '';
			$unit_cost = isset( $raw_line['unit_cost'] ) ? wc_format_decimal( $raw_line['unit_cost'], 6 ) : '';
			if ( ! $product_id && '' === $quantity && '' === $unit_cost && ! $variation_id ) {
				continue;
			}
			$product = $product_id ? wc_get_product( $product_id ) : false;
			if ( ! $product || $product->is_type( 'variation' ) || ! is_numeric( $quantity ) || (float) $quantity <= 0 || ! is_numeric( $unit_cost ) || (float) $unit_cost < 0 ) {
				return new WP_Error( 'gshoping_purchase_item_invalid', __( 'Each item needs a valid product, positive quantity and non-negative unit cost.', 'gshoping' ) );
			}
			if ( $variation_id ) {
				$variation = wc_get_product( $variation_id );
				if ( ! $variation || ! $variation->is_type( 'variation' ) || (int) $variation->get_parent_id() !== $product_id ) {
					return new WP_Error( 'gshoping_purchase_variation_invalid', __( 'A selected variation does not belong to its product.', 'gshoping' ) );
				}
				$product_name = $variation->get_name();
			} else {
				$product_name = $product->get_name();
			}
			$line_total = round( (float) $quantity * (float) $unit_cost, wc_get_price_decimals() );
			$lines[] = array(
				'product_id' => $product_id,
				'variation_id' => $variation_id,
				'product_name' => $product_name,
				'quantity' => $quantity,
				'unit_cost' => $unit_cost,
				'line_total' => wc_format_decimal( $line_total, wc_get_price_decimals() ),
			);
			$subtotal += $line_total;
		}
		if ( empty( $lines ) || count( $lines ) > 100 ) {
			return new WP_Error( 'gshoping_purchase_items_required', __( 'Add between 1 and 100 valid purchase order items.', 'gshoping' ) );
		}

		$order_date = isset( $input['order_date'] ) ? sanitize_text_field( wp_unslash( $input['order_date'] ) ) : current_time( 'Y-m-d' );
		$expected_date = isset( $input['expected_date'] ) ? sanitize_text_field( wp_unslash( $input['expected_date'] ) ) : '';
		foreach ( array( $order_date, $expected_date ) as $date ) {
			if ( '' === $date ) {
				continue;
			}
			if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $date_parts ) || ! checkdate( (int) $date_parts[2], (int) $date_parts[3], (int) $date_parts[1] ) ) {
				return new WP_Error( 'gshoping_purchase_date_invalid', __( 'Enter valid calendar dates in YYYY-MM-DD format.', 'gshoping' ) );
			}
		}
		if ( '' === $order_date || ( '' !== $expected_date && $expected_date < $order_date ) ) {
			return new WP_Error( 'gshoping_purchase_date_invalid', __( 'The order date is required and the expected date cannot be earlier than the order date.', 'gshoping' ) );
		}
		$notes = isset( $input['notes'] ) ? sanitize_textarea_field( wp_unslash( $input['notes'] ) ) : '';
		$order_table = $wpdb->prefix . 'gshoping_purchase_orders';
		$item_table = $wpdb->prefix . 'gshoping_purchase_order_items';
		$now = current_time( 'mysql', true );
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return new WP_Error( 'gshoping_purchase_transaction_failed', __( 'Could not start the purchase order transaction.', 'gshoping' ) );
		}
		$inserted = $wpdb->insert(
			$order_table,
			array(
				'order_number' => 'TEMP-' . wp_generate_password( 12, false, false ),
				'supplier_id' => $supplier_id,
				'status' => 'draft',
				'order_date' => $order_date,
				'expected_date' => '' !== $expected_date ? $expected_date : null,
				'notes' => $notes,
				'subtotal' => wc_format_decimal( $subtotal, wc_get_price_decimals() ),
				'created_by' => get_current_user_id(),
				'created_at' => $now,
				'updated_at' => $now,
			),
			array( '%s', '%d', '%s', '%s', '%s', '%s', '%f', '%d', '%s', '%s' )
		);
		if ( false === $inserted || ! $wpdb->insert_id ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_purchase_save_failed', __( 'Could not save the purchase order.', 'gshoping' ) );
		}
		$order_id = (int) $wpdb->insert_id;
		$order_number = 'PO-' . str_pad( (string) $order_id, 8, '0', STR_PAD_LEFT );
		$updated = $wpdb->update( $order_table, array( 'order_number' => $order_number ), array( 'id' => $order_id ), array( '%s' ), array( '%d' ) );
		if ( false === $updated ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_purchase_number_failed', __( 'Could not assign a purchase order number.', 'gshoping' ) );
		}
		foreach ( $lines as $line ) {
			$line_data = array(
				'purchase_order_id' => $order_id,
				'product_id' => $line['product_id'],
				'variation_id' => $line['variation_id'],
				'product_name' => $line['product_name'],
				'quantity' => $line['quantity'],
				'unit_cost' => $line['unit_cost'],
				'line_total' => $line['line_total'],
				'created_at' => $now,
			);
			$line_inserted = $wpdb->insert(
				$item_table,
				$line_data,
				array( '%d', '%d', '%d', '%s', '%f', '%f', '%f', '%s' )
			);
			if ( false === $line_inserted ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'gshoping_purchase_item_save_failed', __( 'Could not save every purchase order item. No order was created.', 'gshoping' ) );
			}
		}
		if ( false === $wpdb->query( 'COMMIT' ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_purchase_commit_failed', __( 'Could not complete the purchase order.', 'gshoping' ) );
		}
		Gshoping_Audit::record(
			'purchase_order_created',
			'purchase_order',
			$order_id,
			array(
				'order_number' => $order_number,
				'supplier_id' => $supplier_id,
				'item_count' => count( $lines ),
				'subtotal' => wc_format_decimal( $subtotal, wc_get_price_decimals() ),
			)
		);
		return $order_id;
	}

	/**
	 * Change a draft purchase order to ordered.
	 *
	 * @param int $order_id Purchase order ID.
	 * @return bool|WP_Error
	 */
	public static function mark_ordered( $order_id ) {
		global $wpdb;
		if ( ! current_user_can( 'gshoping_manage_purchases' ) ) {
			return new WP_Error( 'gshoping_purchase_forbidden', __( 'You do not have permission to update purchase orders.', 'gshoping' ) );
		}
		$updated = $wpdb->update(
			$wpdb->prefix . 'gshoping_purchase_orders',
			array(
				'status' => 'ordered',
				'updated_at' => current_time( 'mysql', true ),
			),
			array(
				'id' => absint( $order_id ),
				'status' => 'draft',
			),
			array( '%s', '%s' ),
			array( '%d', '%s' )
		);
		if ( false === $updated || 0 === $updated ) {
			return new WP_Error( 'gshoping_purchase_status_invalid', __( 'Only an existing draft purchase order can be marked as ordered.', 'gshoping' ) );
		}
		Gshoping_Audit::record( 'purchase_order_marked_ordered', 'purchase_order', absint( $order_id ) );
		return true;
	}

	/**
	 * Handle purchase order creation form submission.
	 */
	public static function handle_create() {
		if ( ! current_user_can( 'gshoping_manage_purchases' ) ) {
			wp_die( esc_html__( 'You cannot create purchase orders.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'gshoping_create_purchase_order' );
		$result = self::create_order( $_POST );
		$status = is_wp_error( $result ) ? 'error' : 'created';
		wp_safe_redirect(
			add_query_arg(
				array(
					'page' => 'gshoping-purchase-orders',
					'purchase_result' => $status,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Handle draft-to-ordered status transition.
	 */
	public static function handle_order() {
		if ( ! current_user_can( 'gshoping_manage_purchases' ) ) {
			wp_die( esc_html__( 'You cannot order purchase orders.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'gshoping_order_purchase_order' );
		$order_id = isset( $_POST['purchase_order_id'] ) ? absint( wp_unslash( $_POST['purchase_order_id'] ) ) : 0;
		$result = self::mark_ordered( $order_id );
		$status = is_wp_error( $result ) ? 'error' : 'ordered';
		wp_safe_redirect(
			add_query_arg(
				array(
					'page' => 'gshoping-purchase-orders',
					'purchase_result' => $status,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Summarize purchase orders, received goods, supplier invoices, payments and returns.
	 *
	 * Purchase orders and receipts are operational lifecycle values; they are not added
	 * to supplier invoice totals, which would double-count the same stock purchase.
	 *
	 * @param string $from_date Inclusive start date.
	 * @param string $to_date Inclusive end date.
	 * @return array|WP_Error
	 */
	public static function get_purchase_report( $from_date, $to_date ) {
		global $wpdb;
		$from_date = sanitize_text_field( $from_date );
		$to_date = sanitize_text_field( $to_date );
		$from = DateTime::createFromFormat( '!Y-m-d', $from_date );
		$to = DateTime::createFromFormat( '!Y-m-d', $to_date );
		if ( ! $from || $from->format( 'Y-m-d' ) !== $from_date || ! $to || $to->format( 'Y-m-d' ) !== $to_date || $from_date > $to_date ) {
			return new WP_Error( 'gshoping_purchase_report_date_invalid', __( 'Choose a valid purchase report date range.', 'gshoping' ) );
		}

		$orders = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT COUNT(*) AS order_count, COALESCE(SUM(subtotal), 0) AS ordered_value
				FROM %i WHERE order_date BETWEEN %s AND %s',
				$wpdb->prefix . 'gshoping_purchase_orders',
				$from_date,
				$to_date
			)
		);
		$receipts = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT COUNT(DISTINCT r.id) AS receipt_count, COALESCE(SUM(ri.total_cost), 0) AS received_value
				FROM %i r
				INNER JOIN %i ri ON ri.receipt_id = r.id
				WHERE DATE(r.received_at) BETWEEN %s AND %s',
				$wpdb->prefix . 'gshoping_purchase_receipts',
				$wpdb->prefix . 'gshoping_purchase_receipt_items',
				$from_date,
				$to_date
			)
		);
		$invoices = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT COUNT(*) AS invoice_count, COALESCE(SUM(amount), 0) AS invoice_value,
					COALESCE(SUM(paid_amount), 0) AS invoice_paid, COALESCE(SUM(credited_amount), 0) AS invoice_credited
				FROM %i WHERE invoice_date BETWEEN %s AND %s',
				$wpdb->prefix . 'gshoping_supplier_invoices',
				$from_date,
				$to_date
			)
		);
		$payments = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT COUNT(*) AS payment_count, COALESCE(SUM(amount), 0) AS payment_value
				FROM %i WHERE DATE(paid_at) BETWEEN %s AND %s',
				$wpdb->prefix . 'gshoping_supplier_payments',
				$from_date,
				$to_date
			)
		);
		$returns = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT COUNT(*) AS return_count, COALESCE(SUM(credit_amount), 0) AS return_credit
				FROM %i WHERE DATE(returned_at) BETWEEN %s AND %s',
				$wpdb->prefix . 'gshoping_purchase_returns',
				$from_date,
				$to_date
			)
		);

		return array(
			'from_date' => $from_date,
			'to_date' => $to_date,
			'purchase_order_count' => (int) $orders->order_count,
			'ordered_value' => wc_format_decimal( $orders->ordered_value, 2 ),
			'receipt_count' => (int) $receipts->receipt_count,
			'received_value' => wc_format_decimal( $receipts->received_value, 2 ),
			'invoice_count' => (int) $invoices->invoice_count,
			'invoice_value' => wc_format_decimal( $invoices->invoice_value, 2 ),
			'invoice_paid' => wc_format_decimal( $invoices->invoice_paid, 2 ),
			'invoice_credited' => wc_format_decimal( $invoices->invoice_credited, 2 ),
			'payment_count' => (int) $payments->payment_count,
			'payment_value' => wc_format_decimal( $payments->payment_value, 2 ),
			'return_count' => (int) $returns->return_count,
			'return_credit' => wc_format_decimal( $returns->return_credit, 2 ),
			'net_invoiced_due' => wc_format_decimal( (float) $invoices->invoice_value - (float) $invoices->invoice_paid - (float) $invoices->invoice_credited, 2 ),
		);
	}

	/**
	 * Export the selected purchase activity summary as a formula-safe CSV.
	 */
	public static function handle_export_report_csv() {
		if ( ! current_user_can( 'gshoping_manage_purchases' ) ) {
			wp_die( esc_html__( 'You cannot export purchase reports.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'gshoping_export_purchase_report_csv' );
		$from_date = isset( $_POST['report_from'] ) ? sanitize_text_field( wp_unslash( $_POST['report_from'] ) ) : '';
		$to_date = isset( $_POST['report_to'] ) ? sanitize_text_field( wp_unslash( $_POST['report_to'] ) ) : '';
		$report = self::get_purchase_report( $from_date, $to_date );
		if ( is_wp_error( $report ) ) {
			wp_die( esc_html( $report->get_error_message() ) );
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="gshoping-purchases-' . $from_date . '-to-' . $to_date . '.csv"' );
		$output = fopen( 'php://output', 'w' );
		if ( false === $output ) {
			wp_die( esc_html__( 'The CSV export could not be opened.', 'gshoping' ) );
		}
		fwrite( $output, pack( 'C*', 239, 187, 191 ) );
		fputcsv( $output, array( 'From date', 'To date', 'Measure', 'Count', 'Amount' ), ',', '"', '\\' );
		$measures = array(
			array( 'Purchase orders (commitment)', 'purchase_order_count', 'ordered_value' ),
			array( 'Goods receipts (received stock cost)', 'receipt_count', 'received_value' ),
			array( 'Supplier invoices', 'invoice_count', 'invoice_value' ),
			array( 'Payments made', 'payment_count', 'payment_value' ),
			array( 'Supplier return credits', 'return_count', 'return_credit' ),
			array( 'Invoice balance for invoices dated in this period', '', 'net_invoiced_due' ),
		);
		foreach ( $measures as $measure ) {
			fputcsv( $output, array( $from_date, $to_date, self::csv_safe_value( $measure[0] ), '' === $measure[1] ? '' : $report[ $measure[1] ], $report[ $measure[2] ] ), ',', '"', '\\' );
		}
		fclose( $output );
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
	 * Render purchase order form and recent orders.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'gshoping_manage_purchases' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage purchase orders.', 'gshoping' ) );
		}
		global $wpdb;
		$suppliers = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, name FROM %i WHERE is_active = 1 ORDER BY name ASC LIMIT %d',
				$wpdb->prefix . 'gshoping_suppliers',
				500
			)
		);
		$orders = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT po.*, s.name AS supplier_name, COUNT( pi.id ) AS item_count
				FROM %i AS po
				LEFT JOIN %i AS s ON s.id = po.supplier_id
				LEFT JOIN %i AS pi ON pi.purchase_order_id = po.id
				GROUP BY po.id
				ORDER BY po.id DESC LIMIT %d',
				$wpdb->prefix . 'gshoping_purchase_orders',
				$wpdb->prefix . 'gshoping_suppliers',
				$wpdb->prefix . 'gshoping_purchase_order_items',
				100
			)
		);
		$report_from = isset( $_GET['report_from'] ) ? sanitize_text_field( wp_unslash( $_GET['report_from'] ) ) : current_time( 'Y-01-01' );
		$report_to = isset( $_GET['report_to'] ) ? sanitize_text_field( wp_unslash( $_GET['report_to'] ) ) : current_time( 'Y-m-d' );
		$purchase_report = self::get_purchase_report( $report_from, $report_to );
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Purchase orders', 'gshoping' ); ?></h1>
			<p><?php echo esc_html__( 'Create supplier orders as drafts, then mark them ordered when sent. Stock is not changed until goods are received.', 'gshoping' ); ?></p>
			<?php if ( isset( $_GET['purchase_result'] ) && 'created' === sanitize_key( wp_unslash( $_GET['purchase_result'] ) ) ) : ?>
				<div class="notice notice-success"><p><?php echo esc_html__( 'Purchase order created.', 'gshoping' ); ?></p></div>
			<?php elseif ( isset( $_GET['purchase_result'] ) && 'ordered' === sanitize_key( wp_unslash( $_GET['purchase_result'] ) ) ) : ?>
				<div class="notice notice-success"><p><?php echo esc_html__( 'Purchase order marked as ordered.', 'gshoping' ); ?></p></div>
			<?php elseif ( isset( $_GET['purchase_result'] ) && 'error' === sanitize_key( wp_unslash( $_GET['purchase_result'] ) ) ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html__( 'Purchase order could not be saved. Check supplier and item details.', 'gshoping' ); ?></p></div>
			<?php endif; ?>
			<h2><?php echo esc_html__( 'New purchase order', 'gshoping' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="gshoping_create_purchase_order">
				<?php wp_nonce_field( 'gshoping_create_purchase_order' ); ?>
				<table class="form-table" role="presentation"><tbody>
					<tr>
						<th scope="row"><label for="gshoping_po_supplier"><?php echo esc_html__( 'Supplier', 'gshoping' ); ?></label></th>
						<td>
							<select required id="gshoping_po_supplier" name="supplier_id">
								<option value=""><?php echo esc_html__( 'Select supplier', 'gshoping' ); ?></option>
								<?php foreach ( $suppliers as $supplier ) : ?>
									<option value="<?php echo esc_attr( $supplier->id ); ?>"><?php echo esc_html( $supplier->name ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<tr><th scope="row"><label for="gshoping_po_date"><?php echo esc_html__( 'Order date', 'gshoping' ); ?></label></th><td><input required type="date" id="gshoping_po_date" name="order_date" value="<?php echo esc_attr( current_time( 'Y-m-d' ) ); ?>"></td></tr>
					<tr><th scope="row"><label for="gshoping_po_expected"><?php echo esc_html__( 'Expected date', 'gshoping' ); ?></label></th><td><input type="date" id="gshoping_po_expected" name="expected_date"></td></tr>
				</tbody></table>
				<h3><?php echo esc_html__( 'Items (enter WooCommerce product IDs)', 'gshoping' ); ?></h3>
				<table class="widefat striped"><thead><tr><th><?php echo esc_html__( 'Product ID', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Variation ID (optional)', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Quantity', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Unit cost', 'gshoping' ); ?></th></tr></thead><tbody>
				<?php for ( $row = 0; $row < 5; $row++ ) : ?>
					<tr>
						<td><input type="number" min="1" name="items[<?php echo esc_attr( $row ); ?>][product_id]"></td>
						<td><input type="number" min="0" name="items[<?php echo esc_attr( $row ); ?>][variation_id]"></td>
						<td><input type="number" min="0.000001" step="0.000001" name="items[<?php echo esc_attr( $row ); ?>][quantity]"></td>
						<td><input type="number" min="0" step="0.000001" name="items[<?php echo esc_attr( $row ); ?>][unit_cost]"></td>
					</tr>
				<?php endfor; ?>
				</tbody></table>
				<p><label for="gshoping_po_notes"><?php echo esc_html__( 'Notes', 'gshoping' ); ?></label><br><textarea class="large-text" rows="2" id="gshoping_po_notes" name="notes"></textarea></p>
				<?php submit_button( __( 'Save draft purchase order', 'gshoping' ) ); ?>
			</form>
			<h2><?php echo esc_html__( 'Recent purchase orders', 'gshoping' ); ?></h2>
			<table class="widefat striped"><thead><tr><th><?php echo esc_html__( 'Order', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Supplier', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Date', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Items', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Subtotal', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Status', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Action', 'gshoping' ); ?></th></tr></thead><tbody>
			<?php if ( empty( $orders ) ) : ?>
				<tr><td colspan="7"><?php echo esc_html__( 'No purchase orders have been created.', 'gshoping' ); ?></td></tr>
			<?php else : ?>
				<?php foreach ( $orders as $order ) : ?>
					<tr>
						<td><?php echo esc_html( $order->order_number ); ?></td>
						<td><?php echo esc_html( $order->supplier_name ); ?></td>
						<td><?php echo esc_html( $order->order_date ); ?></td>
						<td><?php echo esc_html( $order->item_count ); ?></td>
						<td><?php echo wp_kses_post( wc_price( $order->subtotal ) ); ?></td>
						<td><?php echo esc_html( ucfirst( $order->status ) ); ?></td>
						<td>
							<?php if ( 'draft' === $order->status ) : ?>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
									<input type="hidden" name="action" value="gshoping_order_purchase_order">
									<input type="hidden" name="purchase_order_id" value="<?php echo esc_attr( $order->id ); ?>">
									<?php wp_nonce_field( 'gshoping_order_purchase_order' ); ?>
									<button type="submit" class="button button-secondary"><?php echo esc_html__( 'Mark ordered', 'gshoping' ); ?></button>
								</form>
							<?php else : ?>
								—
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			<?php endif; ?>
			</tbody></table>

			<h2><?php echo esc_html__( 'Purchase activity report', 'gshoping' ); ?></h2>
			<p><?php echo esc_html__( 'Purchase orders, goods receipts, supplier invoices, payments and return credits are reported as separate lifecycle totals. Do not add order or receipt values to invoice values: they may represent the same stock purchase.', 'gshoping' ); ?></p>
			<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
				<input type="hidden" name="page" value="gshoping-purchase-orders">
				<label for="gshoping-purchase-report-from"><?php echo esc_html__( 'From', 'gshoping' ); ?></label>
				<input type="date" id="gshoping-purchase-report-from" name="report_from" value="<?php echo esc_attr( $report_from ); ?>">
				<label for="gshoping-purchase-report-to"><?php echo esc_html__( 'To', 'gshoping' ); ?></label>
				<input type="date" id="gshoping-purchase-report-to" name="report_to" value="<?php echo esc_attr( $report_to ); ?>">
				<?php submit_button( __( 'View purchase report', 'gshoping' ), 'secondary', 'submit', false ); ?>
			</form>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="gshoping_export_purchase_report_csv">
					<input type="hidden" name="report_from" value="<?php echo esc_attr( $report_from ); ?>">
					<input type="hidden" name="report_to" value="<?php echo esc_attr( $report_to ); ?>">
					<?php wp_nonce_field( 'gshoping_export_purchase_report_csv' ); ?>
					<?php submit_button( __( 'Export purchase report CSV', 'gshoping' ), 'secondary', 'submit', false ); ?>
				</form>
			<?php if ( is_wp_error( $purchase_report ) ) : ?>
				<p class="notice notice-error inline"><?php echo esc_html( $purchase_report->get_error_message() ); ?></p>
			<?php else : ?>
				<table class="widefat striped"><thead><tr><th><?php echo esc_html__( 'Measure', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Count', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Amount', 'gshoping' ); ?></th></tr></thead><tbody>
					<tr><td><?php echo esc_html__( 'Purchase orders (commitment)', 'gshoping' ); ?></td><td><?php echo esc_html( $purchase_report['purchase_order_count'] ); ?></td><td><?php echo esc_html( $purchase_report['ordered_value'] ); ?></td></tr>
					<tr><td><?php echo esc_html__( 'Goods receipts (received stock cost)', 'gshoping' ); ?></td><td><?php echo esc_html( $purchase_report['receipt_count'] ); ?></td><td><?php echo esc_html( $purchase_report['received_value'] ); ?></td></tr>
					<tr><td><?php echo esc_html__( 'Supplier invoices', 'gshoping' ); ?></td><td><?php echo esc_html( $purchase_report['invoice_count'] ); ?></td><td><?php echo esc_html( $purchase_report['invoice_value'] ); ?></td></tr>
					<tr><td><?php echo esc_html__( 'Payments made', 'gshoping' ); ?></td><td><?php echo esc_html( $purchase_report['payment_count'] ); ?></td><td><?php echo esc_html( $purchase_report['payment_value'] ); ?></td></tr>
					<tr><td><?php echo esc_html__( 'Supplier return credits', 'gshoping' ); ?></td><td><?php echo esc_html( $purchase_report['return_count'] ); ?></td><td><?php echo esc_html( $purchase_report['return_credit'] ); ?></td></tr>
					<tr><th><?php echo esc_html__( 'Invoice balance for invoices dated in this period', 'gshoping' ); ?></th><th>—</th><th><?php echo esc_html( $purchase_report['net_invoiced_due'] ); ?></th></tr>
				</tbody></table>
			<?php endif; ?>
		</div>
		<?php
	}
}
