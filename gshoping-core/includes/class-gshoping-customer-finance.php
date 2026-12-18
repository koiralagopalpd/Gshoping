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
		add_action( 'admin_post_gshoping_issue_customer_credit', array( __CLASS__, 'handle_issue_credit' ) );
		add_action( 'admin_post_gshoping_apply_customer_credit', array( __CLASS__, 'handle_apply_credit' ) );
		add_action( 'admin_post_gshoping_export_customer_receipts_csv', array( __CLASS__, 'handle_export_receipts_csv' ) );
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
	 * Assign a deterministic document number and fail safely if the database update fails.
	 *
	 * @param string $table Database table.
	 * @param string $column Number column from the internal allow-list.
	 * @param string $prefix Number prefix.
	 * @param int    $id Record ID.
	 * @return string|WP_Error
	 */
	private static function assign_document_number( $table, $column, $prefix, $id ) {
		global $wpdb;
		if ( ! in_array( $column, array( 'invoice_number', 'receipt_number', 'credit_number' ), true ) || ! absint( $id ) ) {
			return new WP_Error( 'gshoping_customer_document_number_invalid', __( 'The customer document number could not be generated.', 'gshoping' ) );
		}
		$number = $prefix . '-' . str_pad( (string) absint( $id ), 8, '0', STR_PAD_LEFT );
		$updated = $wpdb->update(
			$table,
			array( $column => $number ),
			array( 'id' => absint( $id ) ),
			array( '%s' ),
			array( '%d' )
		);
		if ( false === $updated ) {
			return new WP_Error( 'gshoping_customer_document_number_failed', __( 'The customer record was saved, but its official number could not be assigned. Retry the same request; no accounting entry was posted.', 'gshoping' ) );
		}
		return $number;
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
		}
		$invoice_number = self::assign_document_number( $table, 'invoice_number', 'CI', $invoice_id );
		if ( is_wp_error( $invoice_number ) ) {
			return $invoice_number;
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
				$paid_total = self::refresh_invoice_paid_total( $invoice_id );
				if ( is_wp_error( $paid_total ) ) {
					return $paid_total;
				}
				return (int) $existing->id;
			}
			$reserved = (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(CASE WHEN applied_amount > 0 OR credit_amount > 0 THEN applied_amount ELSE amount END), 0) FROM %i WHERE invoice_id = %d AND status = 'pending' AND request_key <> %s", $receipt_table, $invoice_id, $request_key ) );
			$remaining = max( 0, round( (float) $invoice->amount - (float) $invoice->paid_amount - (float) $invoice->credited_amount - $reserved, 2 ) );
			$receipt_id = $existing ? (int) $existing->id : 0;
			if ( ! $receipt_id ) {
				$inserted = $wpdb->insert(
					$receipt_table,
					array(
						'receipt_number' => 'TEMP-' . wp_generate_password( 12, false, false ),
						'invoice_id' => $invoice_id,
						'request_key' => $request_key,
						'amount' => number_format( $cents / 100, 2, '.', '' ),
						'applied_amount' => number_format( min( $cents, (int) round( $remaining * 100 ) ) / 100, 2, '.', '' ),
						'credit_amount' => number_format( max( 0, $cents - (int) round( $remaining * 100 ) ) / 100, 2, '.', '' ),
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
			}
			$receipt_number = self::assign_document_number( $receipt_table, 'receipt_number', 'CR', $receipt_id );
			if ( is_wp_error( $receipt_number ) ) {
				return $receipt_number;
			}
			$receipt = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $receipt_table, $receipt_id ) );
			if ( ! $receipt ) {
				return new WP_Error( 'gshoping_customer_receipt_missing', __( 'The customer receipt could not be found.', 'gshoping' ) );
			}
			$applied_amount = (float) $receipt->applied_amount;
			$credit_amount = (float) $receipt->credit_amount;
			if ( 0.001 > $applied_amount + $credit_amount ) {
				$applied_amount = (float) $receipt->amount;
			}
			$cash_id = self::account_id( $codes[ $method ] );
			$ar_id = self::account_id( '1100' );
			$liability_id = self::account_id( '2200' );
			if ( ! $cash_id || ! $ar_id || ( $credit_amount > 0.001 && ! $liability_id ) ) {
				return new WP_Error( 'gshoping_customer_receipt_accounts_missing', __( 'Active payment, Accounts Receivable and customer-credit liability accounts are required.', 'gshoping' ) );
			}
			$credit_id = 0;
			if ( $credit_amount > 0.001 ) {
				$credit_table = $wpdb->prefix . 'gshoping_customer_credits';
				$credit_key = 'customer-receipt-overpayment-' . $receipt_id;
				$credit = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE request_key = %s', $credit_table, $credit_key ) );
				if ( ! $credit ) {
					$inserted_credit = $wpdb->insert(
						$credit_table,
						array(
							'credit_number' => 'CC-PENDING-' . strtoupper( wp_generate_password( 8, false, false ) ),
							'request_key' => $credit_key,
							'customer_id' => (int) $invoice->customer_id,
							'customer_name' => $invoice->customer_name,
							'customer_email' => $invoice->customer_email,
							'issue_date' => $receipt->paid_date,
							'description' => substr( 'Overpayment on receipt ' . $receipt->receipt_number, 0, 255 ),
							'amount' => number_format( $credit_amount, 2, '.', '' ),
							'status' => 'pending',
							'created_by' => get_current_user_id(),
							'created_at' => current_time( 'mysql', true ),
						)
					);
					if ( false === $inserted_credit || ! $wpdb->insert_id ) {
						return new WP_Error( 'gshoping_customer_receipt_credit_save_failed', __( 'The overpayment credit could not be saved.', 'gshoping' ) );
					}
					$credit_id = (int) $wpdb->insert_id;
				} else {
					$credit_id = (int) $credit->id;
					if ( (int) $credit->customer_id !== (int) $invoice->customer_id || strtolower( $credit->customer_email ) !== strtolower( $invoice->customer_email ) || abs( (float) $credit->amount - $credit_amount ) > 0.001 ) {
						return new WP_Error( 'gshoping_customer_receipt_credit_conflict', __( 'The receipt overpayment credit does not match the invoice customer or amount.', 'gshoping' ) );
					}
				}
				$credit_number = self::assign_document_number( $credit_table, 'credit_number', 'CC', $credit_id );
				if ( is_wp_error( $credit_number ) ) {
					return $credit_number;
				}
			}
			$lines = array(
				array(
					'account_id' => $cash_id,
					'debit' => $receipt->amount,
					'credit' => '0.00',
					'memo' => $receipt->receipt_number,
				),
			);
			if ( $applied_amount > 0.001 ) {
				$lines[] = array(
					'account_id' => $ar_id,
					'debit' => '0.00',
					'credit' => number_format( $applied_amount, 2, '.', '' ),
					'memo' => 'Invoice ' . $invoice->invoice_number,
				);
			}
			if ( $credit_amount > 0.001 ) {
				$lines[] = array(
					'account_id' => $liability_id,
					'debit' => '0.00',
					'credit' => number_format( $credit_amount, 2, '.', '' ),
					'memo' => 'Customer overpayment credit',
				);
			}
			$journal_id = Gshoping_Accounting::post_entry(
				array(
					'entry_date' => $receipt->paid_date,
					'description' => 'Customer receipt ' . $receipt->receipt_number,
					'idempotency_key' => 'customer-receipt-' . $receipt_id,
					'source_type' => 'customer_receipt',
					'source_id' => $receipt_id,
					'lines' => $lines,
				)
			);
			if ( is_wp_error( $journal_id ) ) {
				return $journal_id;
			}
			if ( $credit_id ) {
				$credit_updated = $wpdb->update(
					$wpdb->prefix . 'gshoping_customer_credits',
					array(
						'status' => 'posted',
						'journal_entry_id' => absint( $journal_id ),
					),
					array( 'id' => $credit_id ),
					array( '%s', '%d' ),
					array( '%d' )
				);
				if ( false === $credit_updated ) {
					return new WP_Error( 'gshoping_customer_receipt_credit_post_update_failed', __( 'The receipt journal posted, but the overpayment credit status needs retry.', 'gshoping' ) );
				}
			}
			$receipt_updated = $wpdb->update(
				$receipt_table,
				array(
					'status' => 'posted',
					'journal_entry_id' => absint( $journal_id ),
				),
				array( 'id' => $receipt_id ),
				array( '%s', '%d' ),
				array( '%d' )
			);
			if ( false === $receipt_updated ) {
				return new WP_Error( 'gshoping_customer_receipt_post_update_failed', __( 'The receipt journal posted, but its status could not be updated. Retry the same request safely.', 'gshoping' ) );
			}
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
		$paid = (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(CASE WHEN applied_amount > 0 OR credit_amount > 0 THEN applied_amount ELSE amount END), 0) FROM %i WHERE invoice_id = %d AND status = 'posted'", $receipt_table, absint( $invoice_id ) ) );
		$invoice = $wpdb->get_row( $wpdb->prepare( 'SELECT amount, credited_amount FROM %i WHERE id = %d', $invoice_table, absint( $invoice_id ) ) );
		if ( ! $invoice || $paid + (float) $invoice->credited_amount - (float) $invoice->amount > 0.001 ) {
			return new WP_Error( 'gshoping_customer_invoice_balance_invalid', __( 'Receipt totals exceed the invoice amount or invoice is missing. Manual review is required.', 'gshoping' ) );
		}
		$combined = $paid + (float) $invoice->credited_amount;
		$status = $combined >= (float) $invoice->amount - 0.001 ? 'paid' : ( $combined > 0 ? 'partial' : 'posted' );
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
	 * List posted customer receipts with invoice and customer details.
	 *
	 * @param int    $limit Maximum rows.
	 * @param string $from_date Optional inclusive start date.
	 * @param string $to_date Optional inclusive end date.
	 * @return array|WP_Error
	 */
	public static function get_receipts( $limit = 200, $from_date = '', $to_date = '' ) {
		global $wpdb;
		$limit = min( 5000, max( 1, absint( $limit ) ) );
		if ( ( '' !== $from_date && ! self::valid_date( $from_date ) ) || ( '' !== $to_date && ! self::valid_date( $to_date ) ) || ( '' !== $from_date && '' !== $to_date && $from_date > $to_date ) ) {
			return new WP_Error( 'gshoping_customer_receipt_date_invalid', __( 'Choose a valid receipt date range.', 'gshoping' ) );
		}
		$sql = "SELECT r.id, r.receipt_number, r.invoice_id, i.invoice_number, i.customer_name, i.customer_email, r.amount AS received_amount, CASE WHEN r.applied_amount > 0 OR r.credit_amount > 0 THEN r.applied_amount ELSE r.amount END AS applied_amount, r.credit_amount, r.payment_method, r.paid_date, r.status, r.journal_entry_id FROM %i r INNER JOIN %i i ON i.id = r.invoice_id WHERE r.status = 'posted'";
		$args = array( $wpdb->prefix . 'gshoping_customer_receipts', $wpdb->prefix . 'gshoping_customer_invoices' );
		if ( '' !== $from_date ) {
			$sql .= ' AND r.paid_date >= %s';
			$args[] = $from_date;
		}
		if ( '' !== $to_date ) {
			$sql .= ' AND r.paid_date <= %s';
			$args[] = $to_date;
		}
		$sql .= ' ORDER BY r.paid_date DESC, r.id DESC LIMIT %d';
		$args[] = $limit;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL fragments are fixed; all identifiers and values are supplied through prepare placeholders.
		return $wpdb->get_results( $wpdb->prepare( $sql, $args ) );
	}

	/**
	 * Prefix spreadsheet formula-like values before writing a CSV cell.
	 *
	 * @param mixed $value Cell value.
	 * @return string
	 */
	private static function safe_csv_cell( $value ) {
		$value = (string) $value;
		return preg_match( '/^[=+\-@\t\r]/', $value ) ? "'" . $value : $value;
	}

	/**
	 * Export posted customer receipts as a bounded UTF-8 CSV.
	 */
	public static function handle_export_receipts_csv() {
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			wp_die( esc_html__( 'You cannot export customer receipts.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'gshoping_export_customer_receipts_csv' );
		$from_date = isset( $_POST['from_date'] ) ? sanitize_text_field( wp_unslash( $_POST['from_date'] ) ) : '';
		$to_date = isset( $_POST['to_date'] ) ? sanitize_text_field( wp_unslash( $_POST['to_date'] ) ) : '';
		$receipts = self::get_receipts( 5000, $from_date, $to_date );
		if ( is_wp_error( $receipts ) ) {
			wp_die( esc_html( $receipts->get_error_message() ), '', array( 'response' => 400 ) );
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=gshoping-customer-receipts-' . current_time( 'Ymd-His' ) . '.csv' );
		$output = fopen( 'php://output', 'w' );
		if ( false === $output ) {
			wp_die( esc_html__( 'The receipt export could not be opened.', 'gshoping' ) );
		}
		fwrite( $output, "\xEF\xBB\xBF" );
		fputcsv( $output, array( 'Receipt', 'Invoice', 'Customer', 'Email', 'Date', 'Method', 'Received', 'Applied to invoice', 'Customer credit', 'Journal ID' ) );
		foreach ( $receipts as $receipt ) {
			fputcsv(
				$output,
				array_map(
					array( __CLASS__, 'safe_csv_cell' ),
					array( $receipt->receipt_number, $receipt->invoice_number, $receipt->customer_name, $receipt->customer_email, $receipt->paid_date, $receipt->payment_method, $receipt->received_amount, $receipt->applied_amount, $receipt->credit_amount, $receipt->journal_entry_id )
				)
			);
		}
		fclose( $output );
		exit;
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
		$credits = self::get_credits();
		$receipts = self::get_receipts( 200 );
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

			<?php if ( isset( $_GET['credit_result'] ) && 'saved' === sanitize_key( wp_unslash( $_GET['credit_result'] ) ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html__( 'Customer credit operation completed.', 'gshoping' ); ?></p></div>
			<?php elseif ( isset( $_GET['credit_result'] ) && 'error' === sanitize_key( wp_unslash( $_GET['credit_result'] ) ) ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html__( 'Customer credit operation failed. Verify customer identity, remaining balances and account setup.', 'gshoping' ); ?></p></div>
			<?php endif; ?>
			<h2><?php echo esc_html__( 'Issue customer credit note', 'gshoping' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="gshoping_issue_customer_credit">
				<input type="hidden" name="request_key" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
				<?php wp_nonce_field( 'gshoping_issue_customer_credit' ); ?>
				<table class="form-table"><tbody>
					<tr><th><label for="gshoping-credit-customer"><?php echo esc_html__( 'Customer name', 'gshoping' ); ?></label></th><td><input class="regular-text" id="gshoping-credit-customer" name="customer_name" maxlength="190" required></td></tr>
					<tr><th><label for="gshoping-credit-email"><?php echo esc_html__( 'Customer email (required for guest customers)', 'gshoping' ); ?></label></th><td><input class="regular-text" type="email" id="gshoping-credit-email" name="customer_email"></td></tr>
					<tr><th><label for="gshoping-credit-customer-id"><?php echo esc_html__( 'Registered customer ID (optional)', 'gshoping' ); ?></label></th><td><input type="number" min="0" step="1" id="gshoping-credit-customer-id" name="customer_id"></td></tr>
					<tr><th><label for="gshoping-credit-description"><?php echo esc_html__( 'Reason', 'gshoping' ); ?></label></th><td><input class="regular-text" id="gshoping-credit-description" name="description" maxlength="255" required></td></tr>
					<tr><th><label for="gshoping-credit-date"><?php echo esc_html__( 'Issue date', 'gshoping' ); ?></label></th><td><input type="date" id="gshoping-credit-date" name="issue_date" value="<?php echo esc_attr( current_time( 'Y-m-d' ) ); ?>" required></td></tr>
					<tr><th><label for="gshoping-credit-amount"><?php echo esc_html__( 'Credit amount', 'gshoping' ); ?></label></th><td><input type="number" id="gshoping-credit-amount" name="amount" min="0.01" step="0.01" required></td></tr>
				</tbody></table>
				<?php submit_button( __( 'Issue credit note', 'gshoping' ) ); ?>
			</form>
			<h2><?php echo esc_html__( 'Available customer credits', 'gshoping' ); ?></h2>
			<table class="widefat striped"><thead><tr><th><?php echo esc_html__( 'Credit note', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Customer', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Issued', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Original', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Available', 'gshoping' ); ?></th></tr></thead><tbody>
			<?php if ( empty( $credits ) ) : ?>
				<tr><td colspan="5"><?php echo esc_html__( 'No customer credits available.', 'gshoping' ); ?></td></tr>
			<?php else : ?>
				<?php foreach ( $credits as $credit ) : ?>
				<tr><td><?php echo esc_html( $credit->credit_number ); ?></td><td><?php echo esc_html( $credit->customer_name . ( $credit->customer_email ? ' (' . $credit->customer_email . ')' : '' ) ); ?></td><td><?php echo esc_html( $credit->issue_date ); ?></td><td><?php echo esc_html( $credit->amount ); ?></td><td><?php echo esc_html( number_format( (float) $credit->available_amount, 2, '.', '' ) ); ?></td></tr>
			<?php endforeach; ?>
			<?php endif; ?>
			</tbody></table>

			<h2><?php echo esc_html__( 'Customer receipt history', 'gshoping' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="gshoping_export_customer_receipts_csv">
				<?php wp_nonce_field( 'gshoping_export_customer_receipts_csv' ); ?>
				<label><?php echo esc_html__( 'From', 'gshoping' ); ?> <input type="date" name="from_date"></label>
				<label><?php echo esc_html__( 'To', 'gshoping' ); ?> <input type="date" name="to_date"></label>
				<button type="submit" class="button"><?php echo esc_html__( 'Export receipts CSV', 'gshoping' ); ?></button>
			</form>
			<table class="widefat striped">
				<thead><tr><th><?php echo esc_html__( 'Receipt', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Invoice', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Customer', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Date', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Method', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Received', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Applied', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Credit', 'gshoping' ); ?></th></tr></thead>
				<tbody>
				<?php if ( is_wp_error( $receipts ) || empty( $receipts ) ) : ?>
					<tr><td colspan="8"><?php echo esc_html__( 'No posted customer receipts found.', 'gshoping' ); ?></td></tr>
				<?php else : ?>
					<?php foreach ( $receipts as $receipt ) : ?>
						<tr>
							<td><?php echo esc_html( $receipt->receipt_number ); ?></td>
							<td><?php echo esc_html( $receipt->invoice_number ); ?></td>
							<td><?php echo esc_html( $receipt->customer_name . ( $receipt->customer_email ? ' (' . $receipt->customer_email . ')' : '' ) ); ?></td>
							<td><?php echo esc_html( $receipt->paid_date ); ?></td>
							<td><?php echo esc_html( ucfirst( $receipt->payment_method ) ); ?></td>
							<td><?php echo esc_html( $receipt->received_amount ); ?></td>
							<td><?php echo esc_html( $receipt->applied_amount ); ?></td>
							<td><?php echo esc_html( $receipt->credit_amount ); ?></td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
				</tbody>
			</table>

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
							<td><?php echo esc_html( number_format( (float) $invoice->amount - (float) $invoice->paid_amount - (float) $invoice->credited_amount, 2, '.', '' ) ); ?></td>
							<td><?php echo esc_html( ucfirst( $invoice->status ) ); ?></td>
							<td>
								<?php if ( (float) $invoice->amount - (float) $invoice->paid_amount - (float) $invoice->credited_amount > 0.001 && ! empty( $credits ) ) : ?>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
										<input type="hidden" name="action" value="gshoping_apply_customer_credit">
										<input type="hidden" name="invoice_id" value="<?php echo esc_attr( $invoice->id ); ?>">
										<input type="hidden" name="request_key" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
										<?php wp_nonce_field( 'gshoping_apply_customer_credit_' . (int) $invoice->id ); ?>
										<select name="credit_id" required><option value=""><?php echo esc_html__( 'Select credit', 'gshoping' ); ?></option>
										<?php foreach ( $credits as $credit ) : ?>
											<?php if ( (float) $credit->available_amount > 0 ) : ?>
											<option value="<?php echo esc_attr( $credit->id ); ?>"><?php echo esc_html( $credit->credit_number . ' — ' . $credit->customer_name . ' — ' . number_format( (float) $credit->available_amount, 2, '.', '' ) ); ?></option>
										<?php endif; ?>
										<?php endforeach; ?>
										</select>
										<input type="number" name="amount" min="0.01" step="0.01" placeholder="<?php echo esc_attr__( 'Amount', 'gshoping' ); ?>" required>
										<input type="date" name="applied_date" value="<?php echo esc_attr( current_time( 'Y-m-d' ) ); ?>" required>
										<button type="submit" class="button"><?php echo esc_html__( 'Apply credit', 'gshoping' ); ?></button>
									</form>
								<?php endif; ?>
								<?php if ( (float) $invoice->amount - (float) $invoice->paid_amount - (float) $invoice->credited_amount > 0.001 ) : ?>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
										<input type="hidden" name="action" value="gshoping_record_customer_receipt">
										<input type="hidden" name="invoice_id" value="<?php echo esc_attr( $invoice->id ); ?>">
										<input type="hidden" name="request_key" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
										<?php wp_nonce_field( 'gshoping_record_customer_receipt_' . $invoice->id ); ?>
										<input type="number" name="amount" min="0.01" step="0.01" placeholder="<?php echo esc_attr__( 'Amount received', 'gshoping' ); ?>" required>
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
	 * Check strict customer identity equality.
	 *
	 * @param object $left First identity.
	 * @param object $right Second identity.
	 * @return bool
	 */
	private static function same_customer( $left, $right ) {
		$left_id  = absint( $left->customer_id );
		$right_id = absint( $right->customer_id );
		if ( $left_id || $right_id ) {
			return $left_id > 0 && $left_id === $right_id;
		}
		$left_email  = strtolower( sanitize_email( $left->customer_email ) );
		$right_email = strtolower( sanitize_email( $right->customer_email ) );
		return '' !== $left_email && $left_email === $right_email;
	}

	/**
	 * Issue an immutable credit note and post the liability.
	 *
	 * @param array $input Credit details.
	 * @return int|WP_Error
	 */
	public static function issue_credit( $input ) {
		global $wpdb;
		if ( ! current_user_can( 'gshoping_manage_accounting' ) || ! is_array( $input ) ) {
			return new WP_Error( 'gshoping_customer_credit_forbidden', __( 'Customer credit issue is not permitted.', 'gshoping' ) );
		}

		$name        = sanitize_text_field( $input['customer_name'] ?? '' );
		$email       = strtolower( sanitize_email( $input['customer_email'] ?? '' ) );
		$customer_id = absint( $input['customer_id'] ?? 0 );
		$date        = sanitize_text_field( $input['issue_date'] ?? '' );
		$description = sanitize_text_field( $input['description'] ?? '' );
		$key         = sanitize_text_field( $input['request_key'] ?? '' );
		$cents       = self::amount_cents( $input['amount'] ?? '' );

		if ( '' === $name || ( $email && ! is_email( $email ) ) || ( ! $customer_id && ! $email ) || '' === $description || strlen( $key ) < 8 || strlen( $key ) > 191 || ! self::valid_date( $date ) || is_wp_error( $cents ) ) {
			return new WP_Error( 'gshoping_customer_credit_fields_invalid', __( 'Customer credit details are invalid.', 'gshoping' ) );
		}

		$table = $wpdb->prefix . 'gshoping_customer_credits';
		$lock  = 'gshoping-credit-issue-' . md5( $key );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) {
			return new WP_Error( 'gshoping_customer_credit_busy', __( 'This credit is being processed. Retry shortly.', 'gshoping' ) );
		}

		try {
			$existing = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE request_key = %s',
					$table,
					$key
				)
			);
			if ( $existing ) {
				$same = $customer_id === (int) $existing->customer_id && substr( $name, 0, 190 ) === $existing->customer_name && strtolower( $existing->customer_email ) === $email && $date === $existing->issue_date && substr( $description, 0, 255 ) === $existing->description && 0.001 > abs( (float) $existing->amount - $cents / 100 );
				if ( ! $same ) {
					return new WP_Error( 'gshoping_customer_credit_key_conflict', __( 'This request key belongs to different credit details.', 'gshoping' ) );
				}
				if ( 'posted' === $existing->status ) {
					// Posted credit notes are immutable; replay returns the original record.
					return (int) $existing->id;
				}
				if ( 'pending' !== $existing->status ) {
					return new WP_Error( 'gshoping_customer_credit_unavailable', __( 'This credit is not in a retryable state.', 'gshoping' ) );
				}
				$credit_id = (int) $existing->id;
				$number    = $existing->credit_number;
			} else {
				$inserted = $wpdb->insert(
					$table,
					array(
						'credit_number' => 'CC-PENDING-' . strtoupper( wp_generate_password( 8, false, false ) ),
						'request_key'   => $key,
						'customer_id'   => $customer_id,
						'customer_name' => substr( $name, 0, 190 ),
						'customer_email' => $email,
						'issue_date'    => $date,
						'description'   => substr( $description, 0, 255 ),
						'amount'        => number_format( $cents / 100, 2, '.', '' ),
						'status'        => 'pending',
						'created_by'    => get_current_user_id(),
						'created_at'    => current_time( 'mysql', true ),
					)
				);
				if ( false === $inserted || ! $wpdb->insert_id ) {
					return new WP_Error( 'gshoping_customer_credit_save_failed', __( 'Customer credit could not be saved.', 'gshoping' ) );
				}
				$credit_id = (int) $wpdb->insert_id;
			}
			$number = self::assign_document_number( $table, 'credit_number', 'CC', $credit_id );
			if ( is_wp_error( $number ) ) {
				return $number;
			}

			$return_id    = self::account_id( '4100' );
			$liability_id = self::account_id( '2200' );
			if ( ! $return_id || ! $liability_id ) {
				return new WP_Error( 'gshoping_customer_credit_accounts_missing', __( 'Active accounts 4100 and 2200 are required.', 'gshoping' ) );
			}

			$amount     = number_format( $cents / 100, 2, '.', '' );
			$journal_id = Gshoping_Accounting::post_entry(
				array(
					'entry_date'      => $date,
					'description'     => 'Customer credit note ' . $number,
					'idempotency_key' => 'customer-credit-' . $credit_id,
					'source_type'     => 'customer_credit',
					'source_id'       => $credit_id,
					'lines'           => array(
						array(
							'account_id' => $return_id,
							'debit'      => $amount,
							'credit'     => '0.00',
							'memo'       => $number,
						),
						array(
							'account_id' => $liability_id,
							'debit'      => '0.00',
							'credit'     => $amount,
							'memo'       => $name,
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
					'status'           => 'posted',
					'journal_entry_id' => absint( $journal_id ),
				),
				array( 'id' => $credit_id ),
				array( '%s', '%d' ),
				array( '%d' )
			);
			if ( false === $updated ) {
				return new WP_Error( 'gshoping_customer_credit_post_update_failed', __( 'Credit journal posted; record status needs retry.', 'gshoping' ) );
			}

			Gshoping_Audit::record(
				'customer_credit_issued',
				'customer_credit',
				$credit_id,
				array(
					'credit_number' => $number,
					'amount'        => $amount,
				)
			);
			return $credit_id;
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/**
	 * Apply a posted credit to an invoice belonging to the same customer.
	 *
	 * @param array $input Application details.
	 * @return int|WP_Error
	 */
	public static function apply_credit( $input ) {
		global $wpdb;
		if ( ! current_user_can( 'gshoping_manage_accounting' ) || ! is_array( $input ) ) {
			return new WP_Error( 'gshoping_customer_credit_forbidden', __( 'Customer credit application is not permitted.', 'gshoping' ) );
		}

		$credit_id  = absint( $input['credit_id'] ?? 0 );
		$invoice_id = absint( $input['invoice_id'] ?? 0 );
		$key        = sanitize_text_field( $input['request_key'] ?? '' );
		$date       = sanitize_text_field( $input['applied_date'] ?? current_time( 'Y-m-d' ) );
		$cents      = self::amount_cents( $input['amount'] ?? '' );
		if ( ! $credit_id || ! $invoice_id || strlen( $key ) < 8 || strlen( $key ) > 191 || ! self::valid_date( $date ) || is_wp_error( $cents ) ) {
			return new WP_Error( 'gshoping_customer_credit_application_invalid', __( 'Credit application details are invalid.', 'gshoping' ) );
		}

		$lock         = 'gshoping-customer-credit-application';
		$invoice_lock = 'gshoping-cust-inv-' . $invoice_id;
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) {
			return new WP_Error( 'gshoping_customer_credit_busy', __( 'Customer credits are being updated. Retry shortly.', 'gshoping' ) );
		}
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $invoice_lock ) ) ) {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			return new WP_Error( 'gshoping_customer_credit_busy', __( 'This invoice is being updated. Retry shortly.', 'gshoping' ) );
		}

		try {
			$credits      = $wpdb->prefix . 'gshoping_customer_credits';
			$applications = $wpdb->prefix . 'gshoping_customer_credit_applications';
			$invoices     = $wpdb->prefix . 'gshoping_customer_invoices';
			$credit       = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE id = %d',
					$credits,
					$credit_id
				)
			);
			$invoice      = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE id = %d',
					$invoices,
					$invoice_id
				)
			);
			if ( ! $credit || 'posted' !== $credit->status || ! $invoice || ! in_array( $invoice->status, array( 'posted', 'partial', 'paid' ), true ) ) {
				return new WP_Error( 'gshoping_customer_credit_unavailable', __( 'A posted credit and posted invoice are required.', 'gshoping' ) );
			}
			if ( ! self::same_customer( $credit, $invoice ) ) {
				return new WP_Error( 'gshoping_customer_credit_customer_mismatch', __( 'Credit can only be applied to the same customer.', 'gshoping' ) );
			}

			$existing = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE request_key = %s',
					$applications,
					$key
				)
			);
			if ( $existing ) {
				$same = (int) $existing->credit_id === $credit_id && (int) $existing->invoice_id === $invoice_id && abs( (float) $existing->amount - $cents / 100 ) < 0.001;
				if ( ! $same ) {
					return new WP_Error( 'gshoping_customer_credit_application_key_conflict', __( 'This request key was used for different application details.', 'gshoping' ) );
				}
				if ( 'posted' === $existing->status ) {
					$credited_total = (float) $wpdb->get_var(
						$wpdb->prepare(
							"SELECT COALESCE(SUM(amount),0) FROM %i WHERE invoice_id = %d AND status = 'posted'",
							$applications,
							$invoice_id
						)
					);
					$paid_total = (float) $invoice->paid_amount;
					if ( $paid_total + $credited_total > (float) $invoice->amount + 0.001 ) {
						return new WP_Error( 'gshoping_customer_invoice_balance_invalid', __( 'Posted payments and credits exceed the invoice amount.', 'gshoping' ) );
					}
					$invoice_status = $paid_total + $credited_total >= (float) $invoice->amount - 0.001 ? 'paid' : ( $paid_total + $credited_total > 0 ? 'partial' : 'posted' );
					$invoice_updated = $wpdb->update(
						$invoices,
						array(
							'credited_amount' => number_format( $credited_total, 2, '.', '' ),
							'status' => $invoice_status,
							'updated_at' => current_time( 'mysql', true ),
						),
						array( 'id' => $invoice_id ),
						array( '%s', '%s', '%s' ),
						array( '%d' )
					);
					if ( false === $invoice_updated ) {
						return new WP_Error( 'gshoping_customer_credit_application_invoice_update_failed', __( 'The credit application is posted, but the invoice balance could not be refreshed. Retry the same request.', 'gshoping' ) );
					}
					return (int) $existing->id;
				}
				if ( 'pending' !== $existing->status ) {
					return new WP_Error( 'gshoping_customer_credit_application_unavailable', __( 'This application is not in a retryable state.', 'gshoping' ) );
				}
				$application_id = (int) $existing->id;
			} else {
				$application_id = 0;
			}

			$used = (float) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COALESCE(SUM(amount),0) FROM %i WHERE credit_id = %d AND status = 'posted'",
					$applications,
					$credit_id
				)
			);
			$invoice_used = (float) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COALESCE(SUM(amount),0) FROM %i WHERE invoice_id = %d AND status = 'posted'",
					$applications,
					$invoice_id
				)
			);
			$available = round( (float) $credit->amount - $used, 2 );
			$balance   = round( (float) $invoice->amount - (float) $invoice->paid_amount - $invoice_used, 2 );
			if ( $cents / 100 > $available + 0.001 || $cents / 100 > $balance + 0.001 ) {
				return new WP_Error( 'gshoping_customer_credit_exceeds_balance', __( 'Application exceeds available credit or invoice balance.', 'gshoping' ) );
			}

			if ( ! $application_id ) {
				$inserted = $wpdb->insert(
					$applications,
					array(
						'credit_id'   => $credit_id,
						'invoice_id'  => $invoice_id,
						'request_key' => $key,
						'amount'      => number_format( $cents / 100, 2, '.', '' ),
						'status'      => 'pending',
						'created_by'  => get_current_user_id(),
						'created_at'  => current_time( 'mysql', true ),
					)
				);
				if ( false === $inserted || ! $wpdb->insert_id ) {
					return new WP_Error( 'gshoping_customer_credit_application_save_failed', __( 'Credit application could not be saved.', 'gshoping' ) );
				}
				$application_id = (int) $wpdb->insert_id;
			}

			$liability_id = self::account_id( '2200' );
			$ar_id        = self::account_id( '1100' );
			if ( ! $liability_id || ! $ar_id ) {
				return new WP_Error( 'gshoping_customer_credit_accounts_missing', __( 'Accounts 2200 and 1100 are required.', 'gshoping' ) );
			}

			$amount     = number_format( $cents / 100, 2, '.', '' );
			$journal_id = Gshoping_Accounting::post_entry(
				array(
					'entry_date'      => $date,
					'description'     => 'Apply ' . $credit->credit_number . ' to ' . $invoice->invoice_number,
					'idempotency_key' => 'customer-credit-application-' . $application_id,
					'source_type'     => 'customer_credit_application',
					'source_id'       => $application_id,
					'lines'           => array(
						array(
							'account_id' => $liability_id,
							'debit'      => $amount,
							'credit'     => '0.00',
							'memo'       => $credit->credit_number,
						),
						array(
							'account_id' => $ar_id,
							'debit'      => '0.00',
							'credit'     => $amount,
							'memo'       => $invoice->invoice_number,
						),
					),
				)
			);
			if ( is_wp_error( $journal_id ) ) {
				return $journal_id;
			}

			$updated = $wpdb->update(
				$applications,
				array(
					'status'           => 'posted',
					'journal_entry_id' => absint( $journal_id ),
				),
				array( 'id' => $application_id ),
				array( '%s', '%d' ),
				array( '%d' )
			);
			if ( false === $updated ) {
				return new WP_Error( 'gshoping_customer_credit_application_post_update_failed', __( 'Credit journal posted; application status needs retry.', 'gshoping' ) );
			}

			$credited = (float) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COALESCE(SUM(amount),0) FROM %i WHERE invoice_id = %d AND status = 'posted'",
					$applications,
					$invoice_id
				)
			);
			$paid   = (float) $invoice->paid_amount;
			$status = $paid + $credited >= (float) $invoice->amount - 0.001 ? 'paid' : ( $paid + $credited > 0 ? 'partial' : 'posted' );
			$invoice_updated = $wpdb->update(
				$invoices,
				array(
					'credited_amount' => number_format( $credited, 2, '.', '' ),
					'status'          => $status,
					'updated_at'      => current_time( 'mysql', true ),
				),
				array( 'id' => $invoice_id ),
				array( '%s', '%s', '%s' ),
				array( '%d' )
			);
			if ( false === $invoice_updated ) {
				return new WP_Error( 'gshoping_customer_credit_invoice_update_failed', __( 'Credit journal posted; invoice balance needs retry.', 'gshoping' ) );
			}

			Gshoping_Audit::record(
				'customer_credit_applied',
				'customer_credit_application',
				$application_id,
				array(
					'credit_id'  => $credit_id,
					'invoice_id' => $invoice_id,
					'amount'     => $amount,
				)
			);
			return $application_id;
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $invoice_lock ) );
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/**
	 * Return posted credits and their remaining balances.
	 *
	 * @return array
	 */
	public static function get_credits() {
		global $wpdb;
		$credits      = $wpdb->prefix . 'gshoping_customer_credits';
		$applications = $wpdb->prefix . 'gshoping_customer_credit_applications';

		return $wpdb->get_results(
			$wpdb->prepare(
				'SELECT c.*, GREATEST(c.amount - COALESCE(SUM(a.amount),0),0) AS available_amount
				FROM %i c LEFT JOIN %i a ON a.credit_id = c.id AND a.status = %s
				WHERE c.status = %s GROUP BY c.id ORDER BY c.id DESC LIMIT 200',
				$credits,
				$applications,
				'posted',
				'posted'
			)
		);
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
	/**
	 * Process credit note issue form.
	 */
	public static function handle_issue_credit() {
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			wp_die( esc_html__( 'You cannot issue customer credits.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'gshoping_issue_customer_credit' );
		$result = self::issue_credit( map_deep( wp_unslash( $_POST ), 'sanitize_text_field' ) );
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'          => 'gshoping-customer-invoices',
					'credit_result' => is_wp_error( $result ) ? 'error' : 'saved',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Process credit application form.
	 */
	public static function handle_apply_credit() {
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			wp_die( esc_html__( 'You cannot apply customer credits.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		$raw = map_deep( wp_unslash( $_POST ), 'sanitize_text_field' );
		$invoice_id = absint( $raw['invoice_id'] ?? 0 );
		check_admin_referer( 'gshoping_apply_customer_credit_' . $invoice_id );
		$result = self::apply_credit( $raw );
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'          => 'gshoping-customer-invoices',
					'credit_result' => is_wp_error( $result ) ? 'error' : 'saved',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}
}
