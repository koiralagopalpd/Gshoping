<?php
/**
 * Manual customer invoices and partial receipt accounting.
 *
 * @package Gshoping
 */

defined( 'ABSPATH' ) || exit;

/**
 * Manages standalone customer invoices without duplicating WooCommerce orders.
 */
final class Gshoping_Customer_Finance {
	/**
	 * Register customer receivables administration.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 45 );
		add_action( 'admin_post_gshoping_create_customer_invoice', array( __CLASS__, 'handle_create_invoice' ) );
		add_action( 'admin_post_gshoping_record_customer_receipt', array( __CLASS__, 'handle_record_receipt' ) );
	}

	/**
	 * Find an active account by its fixed chart code.
	 *
	 * @param string $code Account code.
	 * @return int
	 */
	private static function account_id( $code ) {
		foreach ( Gshoping_Accounting::get_accounts() as $account ) {
			if ( $code === $account->account_code && (int) $account->is_active ) {
				return (int) $account->id;
			}
		}
		return 0;
	}

	/**
	 * Parse a positive decimal amount into integer cents.
	 *
	 * @param mixed $value Raw amount.
	 * @return int|WP_Error
	 */
	private static function amount_cents( $value ) {
		$value = trim( (string) $value );
		if ( ! preg_match( '/^[0-9]{1,12}(?:\.[0-9]{1,2})?$/', $value ) ) {
			return new WP_Error( 'gshoping_customer_amount_invalid', __( 'Enter a positive amount with no more than two decimal places.', 'gshoping' ) );
		}
		$parts = explode( '.', $value );
		$cents = (int) $parts[0] * 100 + (int) str_pad( isset( $parts[1] ) ? $parts[1] : '', 2, '0' );
		if ( 0 >= $cents ) {
			return new WP_Error( 'gshoping_customer_amount_invalid', __( 'The amount must be greater than zero.', 'gshoping' ) );
		}
		return $cents;
	}

	/**
	 * Validate an exact calendar date.
	 *
	 * @param string $value Date.
	 * @return bool
	 */
	private static function valid_date( $value ) {
		$date = DateTime::createFromFormat( '!Y-m-d', $value );
		return $date && $date->format( 'Y-m-d' ) === $value;
	}

	/**
	 * Create and post a standalone customer invoice.
	 *
	 * @param array $input Invoice details.
	 * @return int|WP_Error Invoice ID.
	 */
	public static function create_invoice( $input ) {
		global $wpdb;
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			return new WP_Error( 'gshoping_customer_invoice_forbidden', __( 'You cannot create customer invoices.', 'gshoping' ) );
		}
		if ( ! is_array( $input ) ) {
			return new WP_Error( 'gshoping_customer_invoice_invalid', __( 'Invoice details are invalid.', 'gshoping' ) );
		}
		$name = sanitize_text_field( isset( $input['customer_name'] ) ? $input['customer_name'] : '' );
		$email = sanitize_email( isset( $input['customer_email'] ) ? $input['customer_email'] : '' );
		$customer_id = absint( isset( $input['customer_id'] ) ? $input['customer_id'] : 0 );
		$issue_date = sanitize_text_field( isset( $input['issue_date'] ) ? $input['issue_date'] : '' );
		$due_date = sanitize_text_field( isset( $input['due_date'] ) ? $input['due_date'] : '' );
		$description = sanitize_text_field( isset( $input['description'] ) ? $input['description'] : '' );
		$request_key = sanitize_text_field( isset( $input['request_key'] ) ? $input['request_key'] : '' );
		$cents = self::amount_cents( isset( $input['amount'] ) ? $input['amount'] : '' );
		if ( '' === $name || ( '' !== $email && ! is_email( $email ) ) || '' === $description || strlen( $request_key ) < 8 || strlen( $request_key ) > 191 || ! self::valid_date( $issue_date ) || ! self::valid_date( $due_date ) || $due_date < $issue_date || is_wp_error( $cents ) ) {
			return new WP_Error( 'gshoping_customer_invoice_fields_invalid', __( 'Enter a customer name, valid dates, description and positive amount. Due date cannot precede issue date.', 'gshoping' ) );
		}
		$table = $wpdb->prefix . 'gshoping_customer_invoices';
		$existing = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE request_key = %s', $table, $request_key ) );
		if ( $existing && ( substr( $name, 0, 190 ) !== $existing->customer_name || $existing->customer_email !== $email || (int) $existing->customer_id !== $customer_id || $existing->issue_date !== $issue_date || $existing->due_date !== $due_date || substr( $description, 0, 255 ) !== $existing->description || 0.001 < abs( (float) $existing->amount - ( $cents / 100 ) ) ) ) {
			return new WP_Error( 'gshoping_customer_invoice_key_conflict', __( 'This request key has already been used for different invoice details.', 'gshoping' ) );
		}
		if ( $existing && 'posted' === $existing->status ) {
			return (int) $existing->id;
		}
		if ( $existing ) {
			$invoice_id = (int) $existing->id;
		} else {
			$inserted = $wpdb->insert(
				$table,
				array(
					'invoice_number' => 'TEMP-' . wp_generate_password( 12, false, false ),
					'request_key' => $request_key,
					'customer_id' => $customer_id,
					'customer_name' => substr( $name, 0, 190 ),
					'customer_email' => $email,
					'issue_date' => $issue_date,
					'due_date' => $due_date,
					'description' => substr( $description, 0, 255 ),
					'amount' => number_format( $cents / 100, 2, '.', '' ),
					'paid_amount' => '0.00',
					'status' => 'pending',
					'created_by' => get_current_user_id(),
					'created_at' => current_time( 'mysql', true ),
					'updated_at' => current_time( 'mysql', true ),
				)
			);
			if ( false === $inserted || ! $wpdb->insert_id ) {
				return new WP_Error( 'gshoping_customer_invoice_save_failed', __( 'The customer invoice could not be saved.', 'gshoping' ) );
			}
			$invoice_id = (int) $wpdb->insert_id;
			$wpdb->update( $table, array( 'invoice_number' => 'CI-' . str_pad( (string) $invoice_id, 8, '0', STR_PAD_LEFT ) ), array( 'id' => $invoice_id ), array( '%s' ), array( '%d' ) );
		}
		$invoice = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table, $invoice_id ) );
		if ( ! $invoice ) {
			return new WP_Error( 'gshoping_customer_invoice_missing', __( 'The customer invoice could not be found.', 'gshoping' ) );
		}
		$ar_id = self::account_id( '1100' );
		$sales_id = self::account_id( '4000' );
		if ( ! $ar_id || ! $sales_id ) {
			return new WP_Error( 'gshoping_customer_invoice_accounts_missing', __( 'Active Accounts Receivable (1100) and Sales Revenue (4000) accounts are required.', 'gshoping' ) );
		}
		$journal_id = Gshoping_Accounting::post_entry(
			array(
				'entry_date' => $invoice->issue_date,
				'description' => 'Customer invoice ' . $invoice->invoice_number,
				'idempotency_key' => 'customer-invoice-' . $invoice_id,
				'source_type' => 'customer_invoice',
				'source_id' => $invoice_id,
				'lines' => array(
					array(
						'account_id' => $ar_id,
						'debit' => $invoice->amount,
						'credit' => '0.00',
						'memo' => $invoice->invoice_number,
					),
					array(
						'account_id' => $sales_id,
						'debit' => '0.00',
						'credit' => $invoice->amount,
						'memo' => $invoice->description,
					),
				),
			)
		);
		if ( is_wp_error( $journal_id ) ) {
			return $journal_id;
		}
		$updated = $wpdb->update(
			$table,
			array(
				'status' => 'posted',
				'journal_entry_id' => absint( $journal_id ),
				'updated_at' => current_time( 'mysql', true ),
			),
			array( 'id' => $invoice_id ),
			array( '%s', '%d', '%s' ),
			array( '%d' )
		);
		if ( false === $updated ) {
			return new WP_Error( 'gshoping_customer_invoice_post_update_failed', __( 'The journal posted, but invoice status could not be updated. Retry the same request safely.', 'gshoping' ) );
		}
		Gshoping_Audit::record(
			'customer_invoice_posted',
			'customer_invoice',
			$invoice_id,
			array(
				'invoice_number' => $invoice->invoice_number,
				'amount' => $invoice->amount,
			)
		);
		return $invoice_id;
	}

	/**
	 * Record a partial or final payment against a manual invoice.
	 *
	 * @param array $input Receipt details.
	 * @return int|WP_Error Receipt ID.
	 */
	public static function record_receipt( $input ) {
		global $wpdb;
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			return new WP_Error( 'gshoping_customer_receipt_forbidden', __( 'You cannot record customer receipts.', 'gshoping' ) );
		}
		$invoice_id = absint( isset( $input['invoice_id'] ) ? $input['invoice_id'] : 0 );
		$request_key = sanitize_text_field( isset( $input['request_key'] ) ? $input['request_key'] : '' );
		$paid_date = sanitize_text_field( isset( $input['paid_date'] ) ? $input['paid_date'] : '' );
		$method = sanitize_key( isset( $input['payment_method'] ) ? $input['payment_method'] : '' );
		$cents = self::amount_cents( isset( $input['amount'] ) ? $input['amount'] : '' );
		$codes = array(
			'cash' => '1000',
			'bank' => '1010',
			'cheque' => '1010',
			'card' => '1020',
			'other' => '1030',
		);
		if ( ! $invoice_id || strlen( $request_key ) < 8 || strlen( $request_key ) > 191 || ! self::valid_date( $paid_date ) || ! isset( $codes[ $method ] ) || is_wp_error( $cents ) ) {
			return new WP_Error( 'gshoping_customer_receipt_fields_invalid', __( 'Receipt details are invalid.', 'gshoping' ) );
		}
		$lock_name = 'gshoping-cust-inv-' . $invoice_id;
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock_name ) ) ) {
			return new WP_Error( 'gshoping_customer_receipt_busy', __( 'This invoice is being updated. Please retry shortly.', 'gshoping' ) );
		}
		try {
			$invoice_table = $wpdb->prefix . 'gshoping_customer_invoices';
			$receipt_table = $wpdb->prefix . 'gshoping_customer_receipts';
			$invoice = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $invoice_table, $invoice_id ) );
			if ( ! $invoice || ! in_array( $invoice->status, array( 'posted', 'partial', 'paid' ), true ) ) {
				return new WP_Error( 'gshoping_customer_invoice_unavailable', __( 'Only posted customer invoices can receive payments.', 'gshoping' ) );
			}
			$existing = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE request_key = %s', $receipt_table, $request_key ) );
			if ( $existing && ( (int) $existing->invoice_id !== $invoice_id || abs( (float) $existing->amount - ( $cents / 100 ) ) > 0.001 || $existing->payment_method !== $method || $existing->paid_date !== $paid_date ) ) {
				return new WP_Error( 'gshoping_customer_receipt_key_conflict', __( 'This request key has already been used for different receipt details.', 'gshoping' ) );
			}
			if ( $existing && 'posted' === $existing->status ) {
				self::refresh_invoice_paid_total( $invoice_id );
				return (int) $existing->id;
			}
			$reserved = (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(amount), 0) FROM %i WHERE invoice_id = %d AND status IN ('pending','posted') AND request_key <> %s", $receipt_table, $invoice_id, $request_key ) );
			$remaining = round( (float) $invoice->amount - $reserved, 2 );
			if ( $cents / 100 > $remaining ) {
				return new WP_Error( 'gshoping_customer_receipt_exceeds_balance', __( 'Receipt exceeds the invoice balance. Overpayments are not accepted; customer credit allocation is a separate workflow.', 'gshoping' ) );
			}
			$receipt_id = $existing ? (int) $existing->id : 0;
			if ( ! $receipt_id ) {
				$inserted = $wpdb->insert(
					$receipt_table,
					array(
						'receipt_number' => 'TEMP-' . wp_generate_password( 12, false, false ),
						'invoice_id' => $invoice_id,
						'request_key' => $request_key,
						'amount' => number_format( $cents / 100, 2, '.', '' ),
						'payment_method' => $method,
						'paid_date' => $paid_date,
						'status' => 'pending',
						'created_by' => get_current_user_id(),
						'created_at' => current_time( 'mysql', true ),
					)
				);
				if ( false === $inserted || ! $wpdb->insert_id ) {
					return new WP_Error( 'gshoping_customer_receipt_save_failed', __( 'The customer receipt could not be saved.', 'gshoping' ) );
				}
				$receipt_id = (int) $wpdb->insert_id;
				$wpdb->update( $receipt_table, array( 'receipt_number' => 'CR-' . str_pad( (string) $receipt_id, 8, '0', STR_PAD_LEFT ) ), array( 'id' => $receipt_id ), array( '%s' ), array( '%d' ) );
			}
			$receipt = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $receipt_table, $receipt_id ) );
			$cash_id = self::account_id( $codes[ $method ] );
			$ar_id = self::account_id( '1100' );
			if ( ! $cash_id || ! $ar_id ) {
				return new WP_Error( 'gshoping_customer_receipt_accounts_missing', __( 'Active payment and Accounts Receivable accounts are required.', 'gshoping' ) );
			}
			$journal_id = Gshoping_Accounting::post_entry(
				array(
					'entry_date' => $receipt->paid_date,
					'description' => 'Customer receipt ' . $receipt->receipt_number,
					'idempotency_key' => 'customer-receipt-' . $receipt_id,
					'source_type' => 'customer_receipt',
					'source_id' => $receipt_id,
					'lines' => array(
						array(
							'account_id' => $cash_id,
							'debit' => $receipt->amount,
							'credit' => '0.00',
							'memo' => $receipt->receipt_number,
						),
						array(
							'account_id' => $ar_id,
							'debit' => '0.00',
							'credit' => $receipt->amount,
							'memo' => 'Invoice ' . $invoice->invoice_number,
						),
					),
				)
			);
			if ( is_wp_error( $journal_id ) ) {
				return $journal_id;
			}
			$wpdb->update(
				$receipt_table,
				array(
					'status' => 'posted',
					'journal_entry_id' => absint( $journal_id ),
				),
				array( 'id' => $receipt_id ),
				array( '%s', '%d' ),
				array( '%d' )
			);
			$paid_total = self::refresh_invoice_paid_total( $invoice_id );
			if ( is_wp_error( $paid_total ) ) {
				return $paid_total;
			}
			Gshoping_Audit::record(
				'customer_receipt_posted',
				'customer_receipt',
				$receipt_id,
				array(
					'receipt_number' => $receipt->receipt_number,
					'invoice_id' => $invoice_id,
					'amount' => $receipt->amount,
				)
			);
			return $receipt_id;
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
		}
	}

	/**
	 * Recalculate the paid amount from posted receipts only.
	 *
	 * @param int $invoice_id Invoice ID.
	 * @return string|WP_Error Paid total.
	 */
	private static function refresh_invoice_paid_total( $invoice_id ) {
		global $wpdb;
		$invoice_table = $wpdb->prefix . 'gshoping_customer_invoices';
		$receipt_table = $wpdb->prefix . 'gshoping_customer_receipts';
		$paid = (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(amount), 0) FROM %i WHERE invoice_id = %d AND status = 'posted'", $receipt_table, absint( $invoice_id ) ) );
		$invoice = $wpdb->get_row( $wpdb->prepare( 'SELECT amount FROM %i WHERE id = %d', $invoice_table, absint( $invoice_id ) ) );
		if ( ! $invoice || $paid - (float) $invoice->amount > 0.001 ) {
			return new WP_Error( 'gshoping_customer_invoice_balance_invalid', __( 'Receipt totals exceed the invoice amount or invoice is missing. Manual review is required.', 'gshoping' ) );
		}
		$status = $paid >= (float) $invoice->amount - 0.001 ? 'paid' : ( $paid > 0 ? 'partial' : 'posted' );
		$updated = $wpdb->update(
			$invoice_table,
			array(
				'paid_amount' => number_format( $paid, 2, '.', '' ),
				'status' => $status,
				'updated_at' => current_time( 'mysql', true ),
			),
			array( 'id' => absint( $invoice_id ) ),
			array( '%s', '%s', '%s' ),
			array( '%d' )
		);
		return false === $updated ? new WP_Error( 'gshoping_customer_invoice_balance_save_failed', __( 'The invoice balance could not be updated.', 'gshoping' ) ) : number_format( $paid, 2, '.', '' );
	}

	/**
	 * List recent customer invoices.
	 *
	 * @param int $limit Maximum rows.
	 * @return array
	 */
	public static function get_invoices( $limit = 100 ) {
		global $wpdb;
		$limit = min( 500, max( 1, absint( $limit ) ) );
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE status <> %s ORDER BY id DESC LIMIT %d', $wpdb->prefix . 'gshoping_customer_invoices', 'pending', $limit ) );
	}

	/**
	 * Add the customer invoice page.
	 */
	public static function menu() {
		add_submenu_page( 'gshoping', __( 'Customer Invoices', 'gshoping' ), __( 'Customer Invoices', 'gshoping' ), 'gshoping_manage_accounting', 'gshoping-customer-invoices', array( __CLASS__, 'render_page' ) );
	}

	/**
	 * Render invoice creation, balances and partial receipt forms.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			wp_die( esc_html__( 'You cannot view customer invoices.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		$invoices = self::get_invoices();
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Customer invoices and receipts', 'gshoping' ); ?></h1>
			<?php if ( isset( $_GET['invoice_result'] ) && 'saved' === sanitize_key( wp_unslash( $_GET['invoice_result'] ) ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html__( 'Customer invoice posted.', 'gshoping' ); ?></p></div>
			<?php elseif ( isset( $_GET['invoice_result'] ) && 'error' === sanitize_key( wp_unslash( $_GET['invoice_result'] ) ) ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html__( 'Customer invoice could not be posted. Check the details and accounting accounts.', 'gshoping' ); ?></p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['receipt_result'] ) && 'saved' === sanitize_key( wp_unslash( $_GET['receipt_result'] ) ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html__( 'Customer receipt recorded.', 'gshoping' ); ?></p></div>
			<?php elseif ( isset( $_GET['receipt_result'] ) && 'error' === sanitize_key( wp_unslash( $_GET['receipt_result'] ) ) ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html__( 'Customer receipt could not be recorded. Check the remaining balance and payment details.', 'gshoping' ); ?></p></div>
			<?php endif; ?>
			<p><?php echo esc_html__( 'These are standalone manual receivables, separate from WooCommerce and POS orders. This simple invoice form does not calculate tax and is not an IRD/CBMS tax invoice.', 'gshoping' ); ?></p>
			<h2><?php echo esc_html__( 'Create customer invoice', 'gshoping' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="gshoping_create_customer_invoice">
				<input type="hidden" name="request_key" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
				<?php wp_nonce_field( 'gshoping_create_customer_invoice' ); ?>
				<table class="form-table"><tbody>
					<tr><th><label for="gshoping-customer-name"><?php echo esc_html__( 'Customer name', 'gshoping' ); ?></label></th><td><input class="regular-text" id="gshoping-customer-name" name="customer_name" maxlength="190" required></td></tr>
					<tr><th><label for="gshoping-customer-email"><?php echo esc_html__( 'Customer email', 'gshoping' ); ?></label></th><td><input class="regular-text" type="email" id="gshoping-customer-email" name="customer_email"></td></tr>
					<tr><th><label for="gshoping-invoice-description"><?php echo esc_html__( 'Description', 'gshoping' ); ?></label></th><td><input class="regular-text" id="gshoping-invoice-description" name="description" maxlength="255" required></td></tr>
					<tr><th><label for="gshoping-invoice-date"><?php echo esc_html__( 'Issue date', 'gshoping' ); ?></label></th><td><input type="date" id="gshoping-invoice-date" name="issue_date" value="<?php echo esc_attr( current_time( 'Y-m-d' ) ); ?>" required></td></tr>
					<tr><th><label for="gshoping-invoice-due"><?php echo esc_html__( 'Due date', 'gshoping' ); ?></label></th><td><input type="date" id="gshoping-invoice-due" name="due_date" value="<?php echo esc_attr( current_time( 'Y-m-d' ) ); ?>" required></td></tr>
					<tr><th><label for="gshoping-invoice-amount"><?php echo esc_html__( 'Amount (tax not calculated)', 'gshoping' ); ?></label></th><td><input type="number" id="gshoping-invoice-amount" name="amount" min="0.01" step="0.01" required></td></tr>
				</tbody></table>
				<?php submit_button( __( 'Create and post invoice', 'gshoping' ) ); ?>
			</form>
			<h2><?php echo esc_html__( 'Customer invoices', 'gshoping' ); ?></h2>
			<table class="widefat striped">
				<thead><tr><th><?php echo esc_html__( 'Invoice', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Customer', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Issue / due', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Amount', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Paid', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Balance', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Status', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Record receipt', 'gshoping' ); ?></th></tr></thead>
				<tbody>
				<?php if ( empty( $invoices ) ) : ?>
					<tr><td colspan="8"><?php echo esc_html__( 'No manual customer invoices yet.', 'gshoping' ); ?></td></tr>
				<?php else : ?>
					<?php foreach ( $invoices as $invoice ) : ?>
						<tr>
							<td><?php echo esc_html( $invoice->invoice_number ); ?></td>
							<td><?php echo esc_html( $invoice->customer_name . ( $invoice->customer_email ? ' (' . $invoice->customer_email . ')' : '' ) ); ?></td>
							<td><?php echo esc_html( $invoice->issue_date . ' / ' . $invoice->due_date ); ?></td>
							<td><?php echo esc_html( $invoice->amount ); ?></td>
							<td><?php echo esc_html( $invoice->paid_amount ); ?></td>
							<td><?php echo esc_html( number_format( (float) $invoice->amount - (float) $invoice->paid_amount, 2, '.', '' ) ); ?></td>
							<td><?php echo esc_html( ucfirst( $invoice->status ) ); ?></td>
							<td>
								<?php if ( (float) $invoice->amount - (float) $invoice->paid_amount > 0.001 ) : ?>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
										<input type="hidden" name="action" value="gshoping_record_customer_receipt">
										<input type="hidden" name="invoice_id" value="<?php echo esc_attr( $invoice->id ); ?>">
										<input type="hidden" name="request_key" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
										<?php wp_nonce_field( 'gshoping_record_customer_receipt_' . $invoice->id ); ?>
										<input type="number" name="amount" min="0.01" max="<?php echo esc_attr( number_format( (float) $invoice->amount - (float) $invoice->paid_amount, 2, '.', '' ) ); ?>" step="0.01" placeholder="<?php echo esc_attr__( 'Amount', 'gshoping' ); ?>" required>
										<input type="date" name="paid_date" value="<?php echo esc_attr( current_time( 'Y-m-d' ) ); ?>" required>
										<select name="payment_method">
											<option value="cash"><?php echo esc_html__( 'Cash', 'gshoping' ); ?></option>
											<option value="bank"><?php echo esc_html__( 'Bank', 'gshoping' ); ?></option>
											<option value="cheque"><?php echo esc_html__( 'Cheque', 'gshoping' ); ?></option>
											<option value="card"><?php echo esc_html__( 'Card', 'gshoping' ); ?></option>
											<option value="other"><?php echo esc_html__( 'Other', 'gshoping' ); ?></option>
										</select>
										<button type="submit" class="button"><?php echo esc_html__( 'Save receipt', 'gshoping' ); ?></button>
									</form>
								<?php else : ?>
									<?php echo esc_html__( 'Paid in full', 'gshoping' ); ?>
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
	 * Process invoice form.
	 */
	public static function handle_create_invoice() {
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			wp_die( esc_html__( 'You cannot create customer invoices.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'gshoping_create_customer_invoice' );
		$raw = map_deep( wp_unslash( $_POST ), 'sanitize_text_field' );
		$result = self::create_invoice( $raw );
		wp_safe_redirect(
			add_query_arg(
				array(
					'page' => 'gshoping-customer-invoices',
					'invoice_result' => is_wp_error( $result ) ? 'error' : 'saved',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Process receipt form.
	 */
	public static function handle_record_receipt() {
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			wp_die( esc_html__( 'You cannot record customer receipts.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		$raw = map_deep( wp_unslash( $_POST ), 'sanitize_text_field' );
		$invoice_id = isset( $raw['invoice_id'] ) ? absint( $raw['invoice_id'] ) : 0;
		check_admin_referer( 'gshoping_record_customer_receipt_' . $invoice_id );
		$result = self::record_receipt( $raw );
		wp_safe_redirect(
			add_query_arg(
				array(
					'page' => 'gshoping-customer-invoices',
					'receipt_result' => is_wp_error( $result ) ? 'error' : 'saved',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}
}
