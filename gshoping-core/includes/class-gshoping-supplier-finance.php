<?php
/**
 * Supplier invoices, payments and outstanding balances.
 *
 * @package Gshoping
 */

defined( 'ABSPATH' ) || exit;

/**
 * Records supplier liabilities and idempotent payments.
 */
final class Gshoping_Supplier_Finance {
	/**
	 * Register supplier finance administration.
	 */
	public static function init() {
		add_submenu_page( 'gshoping', __( 'Supplier invoices & payments', 'gshoping' ), __( 'Invoices & payments', 'gshoping' ), 'gshoping_manage_purchases', 'gshoping-supplier-finance', array( __CLASS__, 'render_page' ) );
		add_action( 'admin_post_gshoping_record_supplier_invoice', array( __CLASS__, 'handle_invoice' ) );
		add_action( 'admin_post_gshoping_record_supplier_payment', array( __CLASS__, 'handle_payment' ) );
		add_action( 'admin_post_gshoping_retry_supplier_journals', array( __CLASS__, 'handle_retry_journals' ) );
		add_action( 'admin_post_gshoping_export_supplier_balances_csv', array( __CLASS__, 'handle_export_balances_csv' ) );
	}

	/**
	 * Create an invoice for an existing supplier and optional purchase order.
	 *
	 * @param array $input Invoice fields.
	 * @return int|WP_Error
	 */
	public static function create_invoice( $input ) {
		global $wpdb;
		if ( ! current_user_can( 'gshoping_manage_purchases' ) ) {
			return new WP_Error( 'gshoping_invoice_forbidden', __( 'You cannot manage supplier invoices.', 'gshoping' ) );
		}
		$supplier_id = isset( $input['supplier_id'] ) ? absint( $input['supplier_id'] ) : 0;
		$invoice_number = isset( $input['invoice_number'] ) ? sanitize_text_field( wp_unslash( $input['invoice_number'] ) ) : '';
		$invoice_date = isset( $input['invoice_date'] ) ? sanitize_text_field( wp_unslash( $input['invoice_date'] ) ) : '';
		$amount = isset( $input['amount'] ) ? wc_format_decimal( $input['amount'], 2 ) : '';
		$po_id = isset( $input['purchase_order_id'] ) ? absint( $input['purchase_order_id'] ) : 0;
		if ( ! $supplier_id || '' === $invoice_number || strlen( $invoice_number ) > 100 || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $invoice_date ) || ! checkdate( (int) substr( $invoice_date, 5, 2 ), (int) substr( $invoice_date, 8, 2 ), (int) substr( $invoice_date, 0, 4 ) ) || ! is_numeric( $amount ) || (float) $amount <= 0 ) {
			return new WP_Error( 'gshoping_invoice_invalid', __( 'Enter a supplier, invoice number, valid date and positive amount.', 'gshoping' ) );
		}
		$supplier = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %d', $wpdb->prefix . 'gshoping_suppliers', $supplier_id ) );
		if ( ! $supplier ) {
			return new WP_Error( 'gshoping_invoice_supplier_missing', __( 'Supplier not found.', 'gshoping' ) );
		}
		if ( $po_id ) {
			$po_supplier = $wpdb->get_var( $wpdb->prepare( 'SELECT supplier_id FROM %i WHERE id = %d', $wpdb->prefix . 'gshoping_purchase_orders', $po_id ) );
			if ( (int) $po_supplier !== $supplier_id ) {
				return new WP_Error( 'gshoping_invoice_po_mismatch', __( 'The purchase order must belong to the selected supplier.', 'gshoping' ) );
			}
		}
		$table = $wpdb->prefix . 'gshoping_supplier_invoices';
		$inserted = $wpdb->insert(
			$table,
			array(
				'supplier_id' => $supplier_id,
				'purchase_order_id' => $po_id,
				'invoice_number' => $invoice_number,
				'invoice_date' => $invoice_date,
				'amount' => $amount,
				'paid_amount' => '0.00',
				'status' => 'unpaid',
				'created_by' => get_current_user_id(),
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%d', '%d', '%s', '%s', '%f', '%f', '%s', '%d', '%s' )
		);
		if ( false === $inserted ) {
			return new WP_Error( 'gshoping_invoice_duplicate', __( 'Invoice could not be saved; check for a duplicate invoice number.', 'gshoping' ) );
		}
		$id = (int) $wpdb->insert_id;
		$journal_id = Gshoping_Accounting::post_supplier_invoice( $id, $invoice_number, $invoice_date, $amount );
		if ( is_wp_error( $journal_id ) ) {
			$wpdb->delete( $table, array( 'id' => $id ), array( '%d' ) );
			return $journal_id;
		}
		Gshoping_Audit::record(
			'supplier_invoice_created',
			'supplier_invoice',
			$id,
			array(
				'supplier_id' => $supplier_id,
				'amount' => $amount,
			)
		);
		return $id;
	}

	/**
	 * Record a partial or full payment exactly once.
	 *
	 * @param int    $invoice_id Invoice ID.
	 * @param string $amount Payment amount.
	 * @param string $method Payment method.
	 * @param string $request_key Unique request key.
	 * @return int|WP_Error
	 */
	public static function record_payment( $invoice_id, $amount, $method, $request_key ) {
		global $wpdb;
		$invoice_id = absint( $invoice_id );
		if ( ! $invoice_id ) {
			return new WP_Error( 'gshoping_payment_invalid', __( 'Choose a valid supplier invoice.', 'gshoping' ) );
		}
		$lock_name = 'gshoping_suppay_' . substr( md5( (string) $invoice_id ), 0, 32 );
		$lock = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock_name ) );
		if ( '1' !== (string) $lock ) {
			return new WP_Error( 'gshoping_payment_lock_failed', __( 'Another payment for this supplier invoice is in progress. Try again.', 'gshoping' ) );
		}
		try {
			return self::record_payment_unlocked( $invoice_id, $amount, $method, $request_key );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
		}
	}

	/**
	 * Record a supplier payment while the invoice lock is held.
	 *
	 * @param int    $invoice_id Supplier invoice ID.
	 * @param string $amount Payment amount.
	 * @param string $method Payment method.
	 * @param string $request_key Idempotency key.
	 * @return int|WP_Error
	 */
	private static function record_payment_unlocked( $invoice_id, $amount, $method, $request_key ) {
		global $wpdb;
		if ( ! current_user_can( 'gshoping_manage_purchases' ) || ! current_user_can( 'gshoping_manage_accounting' ) ) {
			return new WP_Error( 'gshoping_payment_forbidden', __( 'You need purchasing and accounting permissions to record payments.', 'gshoping' ) );
		}
		$invoice_id = absint( $invoice_id );
		$amount = wc_format_decimal( $amount, 2 );
		$method = sanitize_key( $method );
		$request_key = sanitize_text_field( $request_key );
		$methods = array( 'cash', 'bank', 'card', 'cheque', 'other' );
		if ( ! $invoice_id || ! is_numeric( $amount ) || (float) $amount <= 0 || ! in_array( $method, $methods, true ) || '' === $request_key || strlen( $request_key ) > 191 ) {
			return new WP_Error( 'gshoping_payment_invalid', __( 'Enter a valid payment amount, method and unique request key.', 'gshoping' ) );
		}
		$invoices = $wpdb->prefix . 'gshoping_supplier_invoices';
		$payments = $wpdb->prefix . 'gshoping_supplier_payments';
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return new WP_Error( 'gshoping_payment_transaction', __( 'Could not start payment transaction.', 'gshoping' ) );
		}
		$invoice = $wpdb->get_row( $wpdb->prepare( 'SELECT id, amount, paid_amount, credited_amount FROM %i WHERE id = %d FOR UPDATE', $invoices, $invoice_id ) );
		if ( ! $invoice ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_payment_invoice_missing', __( 'Supplier invoice not found.', 'gshoping' ) );
		}
		$duplicate = $wpdb->get_row( $wpdb->prepare( 'SELECT id, invoice_id, amount, method, paid_at FROM %i WHERE request_key = %s', $payments, $request_key ) );
		if ( $duplicate ) {
			$same_request = (int) $duplicate->invoice_id === $invoice_id && abs( (float) $duplicate->amount - (float) $amount ) < 0.00001 && $duplicate->method === $method;
			$wpdb->query( 'ROLLBACK' );
			if ( ! $same_request ) {
				return new WP_Error( 'gshoping_payment_key_conflict', __( 'This payment request key belongs to different payment details.', 'gshoping' ) );
			}
			$journal_id = Gshoping_Accounting::post_supplier_payment(
				(int) $duplicate->id,
				$invoice_id,
				substr( $duplicate->paid_at, 0, 10 ),
				$duplicate->amount,
				$duplicate->method
			);
			if ( is_wp_error( $journal_id ) ) {
				return $journal_id;
			}
			return (int) $duplicate->id;
		}
		$remaining = round( (float) $invoice->amount - (float) $invoice->paid_amount - (float) $invoice->credited_amount, 2 );
		if ( (float) $amount > $remaining + 0.00001 ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_payment_overpay', __( 'Payment cannot exceed the outstanding invoice balance.', 'gshoping' ) );
		}
		$now = current_time( 'mysql', true );
		$inserted = $wpdb->insert(
			$payments,
			array(
				'invoice_id' => $invoice_id,
				'request_key' => $request_key,
				'amount' => $amount,
				'method' => $method,
				'paid_at' => $now,
				'created_by' => get_current_user_id(),
			),
			array( '%d', '%s', '%f', '%s', '%s', '%d' )
		);
		if ( false === $inserted ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_payment_save_failed', __( 'Payment could not be saved.', 'gshoping' ) );
		}
		$new_paid = round( (float) $invoice->paid_amount + (float) $amount, 2 );
		$settled_total = $new_paid + (float) $invoice->credited_amount;
		$status = $settled_total >= (float) $invoice->amount - 0.00001 ? 'paid' : 'partial';
		$updated = $wpdb->update(
			$invoices,
			array(
				'paid_amount' => wc_format_decimal( $new_paid, 2 ),
				'status' => $status,
			),
			array( 'id' => $invoice_id ),
			array( '%f', '%s' ),
			array( '%d' )
		);
		if ( false === $updated ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_payment_update_failed', __( 'Invoice balance could not be updated.', 'gshoping' ) );
		}
		if ( false === $wpdb->query( 'COMMIT' ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_payment_commit_failed', __( 'Payment could not be committed.', 'gshoping' ) );
		}
		$payment_id = (int) $wpdb->insert_id;
		$journal_id = Gshoping_Accounting::post_supplier_payment( $payment_id, $invoice_id, substr( $now, 0, 10 ), $amount, $method );
		if ( is_wp_error( $journal_id ) ) {
			$journal_table = $wpdb->prefix . 'gshoping_journal_entries';
			$committed_journal_id = (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT id FROM %i WHERE source_type = %s AND source_id = %d LIMIT 1',
					$journal_table,
					'supplier_payment',
					$payment_id
				)
			);
			if ( $committed_journal_id ) {
				Gshoping_Audit::record(
					'supplier_payment_journal_commit_recovered',
					'supplier_payment',
					$payment_id,
					array( 'journal_id' => $committed_journal_id )
				);
				return $payment_id;
			}
			if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
				Gshoping_Audit::record(
					'supplier_payment_compensation_failed',
					'supplier_payment',
					$payment_id,
					array(
						'error_code' => $journal_id->get_error_code(),
						'reason'     => 'transaction_start_failed',
					)
				);
				return new WP_Error( 'gshoping_payment_compensation_failed', __( 'The payment was saved but its accounting journal failed and automatic rollback could not start. Run the supplier journal repair and review this payment.', 'gshoping' ) );
			}
			$deleted_payment = $wpdb->delete( $payments, array( 'id' => $payment_id ), array( '%d' ) );
			$rollback_paid = max( 0, round( $new_paid - (float) $amount, 2 ) );
			$rollback_settled = $rollback_paid + (float) $invoice->credited_amount;
			$rollback_status = $rollback_settled >= (float) $invoice->amount - 0.00001 ? 'paid' : ( $rollback_settled > 0 ? 'partial' : 'unpaid' );
			$updated_invoice = $wpdb->update(
				$invoices,
				array(
					'paid_amount' => wc_format_decimal( $rollback_paid, 2 ),
					'status'      => $rollback_status,
				),
				array( 'id' => $invoice_id ),
				array( '%f', '%s' ),
				array( '%d' )
			);
			if ( 1 !== $deleted_payment || false === $updated_invoice ) {
				$wpdb->query( 'ROLLBACK' );
				Gshoping_Audit::record(
					'supplier_payment_compensation_failed',
					'supplier_payment',
					$payment_id,
					array(
						'error_code' => $journal_id->get_error_code(),
						'reason'     => 'source_rollback_failed',
					)
				);
				return new WP_Error( 'gshoping_payment_compensation_failed', __( 'The payment journal failed and automatic source rollback was incomplete. Run the supplier journal repair and reconcile this payment.', 'gshoping' ) );
			}
			if ( false === $wpdb->query( 'COMMIT' ) ) {
				$wpdb->query( 'ROLLBACK' );
				Gshoping_Audit::record(
					'supplier_payment_compensation_failed',
					'supplier_payment',
					$payment_id,
					array(
						'error_code' => $journal_id->get_error_code(),
						'reason'     => 'transaction_commit_failed',
					)
				);
				return new WP_Error( 'gshoping_payment_compensation_failed', __( 'The payment journal failed and its source rollback could not be committed. Run the supplier journal repair and reconcile this payment.', 'gshoping' ) );
			}
			return $journal_id;
		}
		Gshoping_Audit::record(
			'supplier_payment_recorded',
			'supplier_payment',
			$payment_id,
			array(
				'invoice_id' => $invoice_id,
				'amount' => $amount,
				'method' => $method,
			)
		);
		return $payment_id;
	}


	/**
	 * Repair missing supplier invoice, payment and return-credit journals.
	 *
	 * The source records remain authoritative. Journal posting uses deterministic
	 * source keys, so a retry is safe after an interrupted request.
	 *
	 * @return array|WP_Error Repair summary.
	 */
	public static function retry_pending_journals() {
		global $wpdb;
		if ( ! current_user_can( 'gshoping_manage_purchases' ) || ! current_user_can( 'gshoping_manage_accounting' ) ) {
			return new WP_Error( 'gshoping_supplier_retry_forbidden', __( 'You need purchasing and accounting permissions to repair supplier journals.', 'gshoping' ) );
		}

		$entries = $wpdb->prefix . 'gshoping_journal_entries';
		$invoices = $wpdb->prefix . 'gshoping_supplier_invoices';
		$payments = $wpdb->prefix . 'gshoping_supplier_payments';
		$credits = $wpdb->prefix . 'gshoping_supplier_credits';
		$pending = array(
			'invoices' => $wpdb->get_results(
				$wpdb->prepare(
					'SELECT i.id, i.invoice_number, i.invoice_date, i.amount
					FROM %i i
					LEFT JOIN %i e ON e.source_type = %s AND e.source_id = i.id
					WHERE e.id IS NULL ORDER BY i.id ASC LIMIT %d',
					$invoices,
					$entries,
					'supplier_invoice',
					100
				)
			),
			'payments' => $wpdb->get_results(
				$wpdb->prepare(
					'SELECT p.id, p.invoice_id, p.amount, p.method, p.paid_at
					FROM %i p
					LEFT JOIN %i e ON e.source_type = %s AND e.source_id = p.id
					WHERE e.id IS NULL ORDER BY p.id ASC LIMIT %d',
					$payments,
					$entries,
					'supplier_payment',
					100
				)
			),
			'credits' => $wpdb->get_results(
				$wpdb->prepare(
					'SELECT c.id, c.credit_number, c.amount, c.created_at
					FROM %i c
					LEFT JOIN %i e ON e.source_type = %s AND e.source_id = c.id
					WHERE e.id IS NULL ORDER BY c.id ASC LIMIT %d',
					$credits,
					$entries,
					'supplier_credit',
					100
				)
			),
		);

		$summary = array(
			'attempted' => 0,
			'posted' => 0,
			'failed' => 0,
			'errors' => array(),
		);
		foreach ( $pending['invoices'] as $invoice ) {
			++$summary['attempted'];
			$result = Gshoping_Accounting::post_supplier_invoice( (int) $invoice->id, $invoice->invoice_number, $invoice->invoice_date, $invoice->amount );
			self::record_retry_result( $summary, $result, 'supplier_invoice', (int) $invoice->id );
		}
		foreach ( $pending['payments'] as $payment ) {
			++$summary['attempted'];
			$result = Gshoping_Accounting::post_supplier_payment( (int) $payment->id, (int) $payment->invoice_id, substr( $payment->paid_at, 0, 10 ), $payment->amount, $payment->method );
			self::record_retry_result( $summary, $result, 'supplier_payment', (int) $payment->id );
		}
		foreach ( $pending['credits'] as $credit ) {
			++$summary['attempted'];
			$result = Gshoping_Accounting::post_supplier_credit( (int) $credit->id, $credit->credit_number, substr( $credit->created_at, 0, 10 ), $credit->amount );
			self::record_retry_result( $summary, $result, 'supplier_credit', (int) $credit->id );
		}
		return $summary;
	}

	/**
	 * Record the result of one idempotent supplier journal repair.
	 *
	 * @param array  $summary Repair summary, passed by reference.
	 * @param mixed  $result Journal ID or WP_Error.
	 * @param string $source_type Source record type.
	 * @param int    $source_id Source record ID.
	 */
	private static function record_retry_result( &$summary, $result, $source_type, $source_id ) {
		if ( is_wp_error( $result ) ) {
			++$summary['failed'];
			$summary['errors'][] = array(
				'source_type' => $source_type,
				'source_id' => $source_id,
				'error_code' => $result->get_error_code(),
			);
			Gshoping_Audit::record( 'supplier_journal_retry_failed', $source_type, $source_id, array( 'error_code' => $result->get_error_code() ) );
			return;
		}
		++$summary['posted'];
		Gshoping_Audit::record( 'supplier_journal_retry_posted', $source_type, $source_id, array( 'journal_id' => (int) $result ) );
	}

	/**
	 * Handle the protected supplier journal repair action.
	 */
	public static function handle_retry_journals() {
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			wp_die( esc_html__( 'You cannot repair supplier journals.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'gshoping_retry_supplier_journals' );
		$result = self::retry_pending_journals();
		$args = array(
			'page' => 'gshoping-supplier-finance',
			'supplier_retry' => is_wp_error( $result ) ? 'error' : 'complete',
			'supplier_retry_posted' => is_wp_error( $result ) ? 0 : (int) $result['posted'],
			'supplier_retry_failed' => is_wp_error( $result ) ? 0 : (int) $result['failed'],
		);
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Handle invoice form.
	 */
	public static function handle_invoice() {
		if ( ! current_user_can( 'gshoping_manage_purchases' ) ) {
			wp_die( esc_html__( 'You cannot record supplier invoices.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'gshoping_record_supplier_invoice' );
		self::create_invoice( $_POST );
		wp_safe_redirect( add_query_arg( array( 'page' => 'gshoping-supplier-finance' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Handle payment form.
	 */
	public static function handle_payment() {
		if ( ! current_user_can( 'gshoping_manage_purchases' ) ) {
			wp_die( esc_html__( 'You cannot record supplier payments.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'gshoping_record_supplier_payment' );
		$invoice_id = isset( $_POST['invoice_id'] ) ? absint( wp_unslash( $_POST['invoice_id'] ) ) : 0;
		$amount = isset( $_POST['amount'] ) ? sanitize_text_field( wp_unslash( $_POST['amount'] ) ) : '';
		$method = isset( $_POST['method'] ) ? sanitize_key( wp_unslash( $_POST['method'] ) ) : '';
		$key = isset( $_POST['request_key'] ) ? sanitize_text_field( wp_unslash( $_POST['request_key'] ) ) : '';
		self::record_payment( $invoice_id, $amount, $method, $key );
		wp_safe_redirect( add_query_arg( array( 'page' => 'gshoping-supplier-finance' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Export all-time supplier subledger and Accounts Payable reconciliation.
	 */
	public static function handle_export_balances_csv() {
		if ( ! current_user_can( 'gshoping_manage_purchases' ) || ! current_user_can( 'gshoping_manage_accounting' ) ) {
			wp_die( esc_html__( 'You cannot export supplier balance reports.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'gshoping_export_supplier_balances_csv' );
		$rows = Gshoping_Accounting::get_supplier_reconciliation();
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="gshoping-supplier-balances-' . current_time( 'Y-m-d' ) . '.csv"' );
		$output = fopen( 'php://output', 'w' );
		if ( false === $output ) {
			wp_die( esc_html__( 'The CSV export could not be opened.', 'gshoping' ) );
		}
		fwrite( $output, pack( 'C*', 239, 187, 191 ) );
		fputcsv( $output, array( 'Supplier ID', 'Supplier', 'Invoices', 'Payments', 'Credits issued', 'Credits applied', 'Unused credits', 'Closing due', 'Accounts payable', 'Difference' ), ',', '"', '\\' );
		foreach ( $rows as $row ) {
			fputcsv( $output, array( $row['supplier_id'], self::csv_safe_value( $row['supplier_name'] ), $row['invoice_total'], $row['paid_total'], $row['credits_issued'], $row['credits_applied'], $row['unused_credits'], $row['net_subledger_due'], $row['accounting_ap_balance'], $row['difference'] ), ',', '"', '\\' );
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
	 * Display invoice, payment and outstanding balances.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'gshoping_manage_purchases' ) ) {
			wp_die( esc_html__( 'You cannot view supplier finance.', 'gshoping' ) );
		}
		global $wpdb;
		$suppliers = $wpdb->get_results( $wpdb->prepare( 'SELECT id, name FROM %i ORDER BY name LIMIT %d', $wpdb->prefix . 'gshoping_suppliers', 500 ) );
		$invoices = $wpdb->get_results( $wpdb->prepare( 'SELECT i.*, s.name AS supplier_name FROM %i AS i LEFT JOIN %i AS s ON s.id = i.supplier_id ORDER BY i.id DESC LIMIT %d', $wpdb->prefix . 'gshoping_supplier_invoices', $wpdb->prefix . 'gshoping_suppliers', 200 ) );
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Supplier invoices & payments', 'gshoping' ); ?></h1>
			<div class="notice notice-info inline"><p><?php echo esc_html__( 'Supplier invoices are posted as Inventory debit and Accounts Payable credit. This entry assumes the full invoice amount is for stock purchases; record services, tax and other charges separately only after their accounting treatment is configured.', 'gshoping' ); ?></p></div>
		<?php if ( current_user_can( 'gshoping_manage_accounting' ) ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="gshoping_retry_supplier_journals">
					<?php wp_nonce_field( 'gshoping_retry_supplier_journals' ); ?>
					<?php submit_button( __( 'Repair missing supplier journals', 'gshoping' ), 'secondary', 'submit', false ); ?>
				</form>
				<?php if ( isset( $_GET['supplier_retry'] ) ) : ?>
					<p class="notice notice-info inline">
						<?php
						// translators: %1$d is the number of journals repaired; %2$d is the number that failed.
						echo esc_html( sprintf( __( 'Supplier journal repair: %1$d posted, %2$d failed.', 'gshoping' ), isset( $_GET['supplier_retry_posted'] ) ? absint( $_GET['supplier_retry_posted'] ) : 0, isset( $_GET['supplier_retry_failed'] ) ? absint( $_GET['supplier_retry_failed'] ) : 0 ) );
						?>
					</p>
				<?php endif; ?>

				<?php $supplier_reconciliation = Gshoping_Accounting::get_supplier_reconciliation(); ?>
				<h2><?php echo esc_html__( 'Supplier balance reconciliation (all time)', 'gshoping' ); ?></h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="gshoping_export_supplier_balances_csv">
					<?php wp_nonce_field( 'gshoping_export_supplier_balances_csv' ); ?>
					<?php submit_button( __( 'Export supplier balances CSV', 'gshoping' ), 'secondary', 'submit', false ); ?>
				</form>

				<p><?php echo esc_html__( 'Closing due is calculated from supplier invoices less recorded payments and all supplier credits issued. Credit applications allocate an existing credit to invoices and are not deducted a second time. The accounting balance is compared with posted Accounts Payable entries; investigate any difference before relying on the balance.', 'gshoping' ); ?></p>
				<table class="widefat striped">
					<thead><tr>
						<th><?php echo esc_html__( 'Supplier', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Invoices', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Payments', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Credits issued', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Credits applied', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Unused credits', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Closing due', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Accounts payable', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Difference', 'gshoping' ); ?></th>
					</tr></thead>
					<tbody>
					<?php if ( empty( $supplier_reconciliation ) ) : ?>
						<tr><td colspan="9"><?php echo esc_html__( 'No supplier balances to reconcile.', 'gshoping' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $supplier_reconciliation as $balance ) : ?>
							<tr>
								<th scope="row"><?php echo esc_html( $balance['supplier_name'] ); ?></th>
								<td><?php echo esc_html( $balance['invoice_total'] ); ?></td>
								<td><?php echo esc_html( $balance['paid_total'] ); ?></td>
								<td><?php echo esc_html( $balance['credits_issued'] ); ?></td>
								<td><?php echo esc_html( $balance['credits_applied'] ); ?></td>
								<td><?php echo esc_html( $balance['unused_credits'] ); ?></td>
								<td><?php echo esc_html( $balance['net_subledger_due'] ); ?></td>
								<td><?php echo esc_html( $balance['accounting_ap_balance'] ); ?></td>
								<td><?php echo esc_html( $balance['difference'] ); ?></td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
					</tbody>
				</table>
			<?php endif; ?>
			<h2><?php echo esc_html__( 'Record supplier invoice', 'gshoping' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="gshoping_record_supplier_invoice">
				<?php wp_nonce_field( 'gshoping_record_supplier_invoice' ); ?>
				<select required name="supplier_id"><option value=""><?php echo esc_html__( 'Select supplier', 'gshoping' ); ?></option>
					<?php foreach ( $suppliers as $supplier ) : ?>
					<option value="<?php echo esc_attr( $supplier->id ); ?>"><?php echo esc_html( $supplier->name ); ?></option>
				<?php endforeach; ?>
				</select>
				<input required name="invoice_number" maxlength="100" placeholder="<?php echo esc_attr__( 'Supplier invoice number', 'gshoping' ); ?>">
				<input required type="date" name="invoice_date">
				<input required type="number" min="0.01" step="0.01" name="amount" placeholder="<?php echo esc_attr__( 'Invoice amount', 'gshoping' ); ?>">
				<?php submit_button( __( 'Save invoice', 'gshoping' ), 'primary', 'submit', false ); ?>
			</form>
			<h2><?php echo esc_html__( 'Invoices and outstanding balances', 'gshoping' ); ?></h2>
			<table class="widefat striped"><thead><tr><th><?php echo esc_html__( 'Supplier', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Invoice', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Date', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Amount', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Paid', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Outstanding', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Status', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Record payment', 'gshoping' ); ?></th></tr></thead><tbody>
			<?php if ( empty( $invoices ) ) : ?>
				<tr><td colspan="8"><?php echo esc_html__( 'No supplier invoices recorded.', 'gshoping' ); ?></td></tr>
			<?php else : ?>
				<?php foreach ( $invoices as $invoice ) : ?>
					<?php $due = max( 0, (float) $invoice->amount - (float) $invoice->paid_amount - (float) $invoice->credited_amount ); ?>
					<tr>
						<td><?php echo esc_html( $invoice->supplier_name ); ?></td>
						<td><?php echo esc_html( $invoice->invoice_number ); ?></td>
						<td><?php echo esc_html( $invoice->invoice_date ); ?></td>
						<td><?php echo esc_html( wc_format_decimal( $invoice->amount, 2 ) ); ?></td>
						<td><?php echo esc_html( wc_format_decimal( $invoice->paid_amount, 2 ) ); ?></td>
						<td><?php echo esc_html( wc_format_decimal( $due, 2 ) ); ?></td>
						<td><?php echo esc_html( ucfirst( $invoice->status ) ); ?></td>
						<td>
							<?php if ( $due > 0 && current_user_can( 'gshoping_manage_accounting' ) ) : ?>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
									<input type="hidden" name="action" value="gshoping_record_supplier_payment">
									<input type="hidden" name="invoice_id" value="<?php echo esc_attr( $invoice->id ); ?>">
									<?php wp_nonce_field( 'gshoping_record_supplier_payment' ); ?>
									<input required type="number" min="0.01" max="<?php echo esc_attr( $due ); ?>" step="0.01" name="amount" placeholder="<?php echo esc_attr__( 'Amount', 'gshoping' ); ?>">
									<select name="method">
										<option value="cash">Cash</option>
										<option value="bank">Bank</option>
										<option value="cheque">Cheque</option>
										<option value="card">Card</option>
										<option value="other">Other</option>
									</select>
									<input type="hidden" name="request_key" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
									<button class="button"><?php echo esc_html__( 'Pay', 'gshoping' ); ?></button>
								</form>
							<?php else : ?>
								—
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			<?php endif; ?>
			</tbody></table>
		</div>
		<?php
	}
}
