<?php
/**
 * Double-entry accounting journal and chart of accounts.
 *
 * @package Gshoping
 */

defined( 'ABSPATH' ) || exit;

/**
 * Provides an append-only, balanced manual journal.
 *
 * POS, supported WooCommerce orders, supplier invoices/payments and cash transactions post through validated journal services.
 */
final class Gshoping_Accounting {
	/**
	 * List chart-of-account records.
	 *
	 * @param bool $include_inactive Include inactive records.
	 * @return array
	 */
	public static function get_accounts( $include_inactive = false ) {
		global $wpdb;
		$table = $wpdb->prefix . 'gshoping_accounts';
		return $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, account_code, name, account_type, normal_balance, is_system, is_active
				FROM %i WHERE ( %d = 1 OR is_active = 1 ) ORDER BY account_code ASC',
				$table,
				$include_inactive ? 1 : 0
			)
		);
	}

	/**
	 * Fetch one chart-of-account record.
	 *
	 * @param int $account_id Account ID.
	 * @return object|null
	 */
	public static function get_account( $account_id ) {
		global $wpdb;
		$table = $wpdb->prefix . 'gshoping_accounts';
		return $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %d',
				$table,
				absint( $account_id )
			)
		);
	}

	/**
	 * Create a custom chart-of-account record.
	 *
	 * @param array $input Account fields.
	 * @return int|WP_Error
	 */
	public static function create_account( $input ) {
		global $wpdb;
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			return new WP_Error( 'gshoping_account_forbidden', __( 'You do not have permission to manage accounts.', 'gshoping' ) );
		}
		if ( ! is_array( $input ) ) {
			return new WP_Error( 'gshoping_account_input_invalid', __( 'Account details are invalid.', 'gshoping' ) );
		}
		$code = strtoupper( self::text_value( isset( $input['account_code'] ) ? $input['account_code'] : '' ) );
		$name = substr( self::text_value( isset( $input['name'] ) ? $input['name'] : '' ), 0, 190 );
		$type = sanitize_key( self::text_value( isset( $input['account_type'] ) ? $input['account_type'] : '' ) );
		$normal_balance = sanitize_key( self::text_value( isset( $input['normal_balance'] ) ? $input['normal_balance'] : '' ) );
		if ( ! preg_match( '/^[A-Z0-9][A-Z0-9._-]{0,29}$/', $code ) || '' === $name ) {
			return new WP_Error( 'gshoping_account_fields_invalid', __( 'Enter a valid account code and name.', 'gshoping' ) );
		}
		if ( ! in_array( $type, array( 'asset', 'liability', 'equity', 'income', 'expense' ), true ) || ! in_array( $normal_balance, array( 'debit', 'credit' ), true ) ) {
			return new WP_Error( 'gshoping_account_type_invalid', __( 'Choose a valid account type and normal balance.', 'gshoping' ) );
		}
		$table = $wpdb->prefix . 'gshoping_accounts';
		$existing = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE account_code = %s',
				$table,
				$code
			)
		);
		if ( $existing ) {
			return new WP_Error( 'gshoping_account_code_exists', __( 'That account code is already in use.', 'gshoping' ) );
		}
		$now = current_time( 'mysql', true );
		$inserted = $wpdb->insert(
			$table,
			array(
				'account_code'   => $code,
				'name'           => $name,
				'account_type'   => $type,
				'normal_balance' => $normal_balance,
				'is_system'      => 0,
				'is_active'      => 1,
				'created_at'     => $now,
				'updated_at'     => $now,
			),
			array( '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s' )
		);
		if ( false === $inserted || ! $wpdb->insert_id ) {
			return new WP_Error( 'gshoping_account_save_failed', __( 'The account could not be saved.', 'gshoping' ) );
		}
		$account_id = (int) $wpdb->insert_id;
		Gshoping_Audit::record(
			'account_created',
			'account',
			$account_id,
			array(
				'account_code' => $code,
				'account_type' => $type,
			)
		);
		return $account_id;
	}

	/**
	 * Update a custom account without changing the meaning of posted history.
	 *
	 * @param int   $account_id Account ID.
	 * @param array $input Updated account fields.
	 * @return bool|WP_Error
	 */
	public static function update_account( $account_id, $input ) {
		global $wpdb;
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			return new WP_Error( 'gshoping_account_forbidden', __( 'You do not have permission to manage accounts.', 'gshoping' ) );
		}
		$account = self::get_account( absint( $account_id ) );
		if ( ! $account || (int) $account->is_system ) {
			return new WP_Error( 'gshoping_account_locked', __( 'System accounts cannot be edited.', 'gshoping' ) );
		}
		if ( ! is_array( $input ) ) {
			return new WP_Error( 'gshoping_account_input_invalid', __( 'Account details are invalid.', 'gshoping' ) );
		}
		$code = strtoupper( self::text_value( isset( $input['account_code'] ) ? $input['account_code'] : $account->account_code ) );
		$name = substr( self::text_value( isset( $input['name'] ) ? $input['name'] : $account->name ), 0, 190 );
		$type = sanitize_key( self::text_value( isset( $input['account_type'] ) ? $input['account_type'] : $account->account_type ) );
		$normal_balance = sanitize_key( self::text_value( isset( $input['normal_balance'] ) ? $input['normal_balance'] : $account->normal_balance ) );
		if ( ! preg_match( '/^[A-Z0-9][A-Z0-9._-]{0,29}$/', $code ) || '' === $name ) {
			return new WP_Error( 'gshoping_account_fields_invalid', __( 'Enter a valid account code and name.', 'gshoping' ) );
		}
		if ( ! in_array( $type, array( 'asset', 'liability', 'equity', 'income', 'expense' ), true ) || ! in_array( $normal_balance, array( 'debit', 'credit' ), true ) ) {
			return new WP_Error( 'gshoping_account_type_invalid', __( 'Choose a valid account type and normal balance.', 'gshoping' ) );
		}
		$table = $wpdb->prefix . 'gshoping_accounts';
		$lines_table = $wpdb->prefix . 'gshoping_journal_lines';
		$existing = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE account_code = %s AND id <> %d',
				$table,
				$code,
				absint( $account_id )
			)
		);
		if ( $existing ) {
			return new WP_Error( 'gshoping_account_code_exists', __( 'That account code is already in use.', 'gshoping' ) );
		}
		$has_entries = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE account_id = %d',
				$lines_table,
				absint( $account_id )
			)
		);
		if ( $has_entries && ( $code !== $account->account_code || $type !== $account->account_type || $normal_balance !== $account->normal_balance ) ) {
			return new WP_Error( 'gshoping_account_history_locked', __( 'Account code, type and normal balance cannot change after journal activity exists.', 'gshoping' ) );
		}
		$active_value = isset( $input['is_active'] ) ? self::text_value( $input['is_active'] ) : (string) (int) $account->is_active;
		if ( ! in_array( $active_value, array( '0', '1' ), true ) ) {
			return new WP_Error( 'gshoping_account_status_invalid', __( 'Choose a valid account status.', 'gshoping' ) );
		}
		$is_active = (int) $active_value;
		if ( $has_entries && ! $is_active ) {
			return new WP_Error( 'gshoping_account_has_activity', __( 'An account with journal activity cannot be deactivated.', 'gshoping' ) );
		}
		$updated = $wpdb->update(
			$table,
			array(
				'account_code'   => $code,
				'name'           => $name,
				'account_type'   => $type,
				'normal_balance' => $normal_balance,
				'is_active'      => $is_active,
				'updated_at'     => current_time( 'mysql', true ),
			),
			array(
				'id' => absint( $account_id ),
			),
			array( '%s', '%s', '%s', '%s', '%d', '%s' ),
			array( '%d' )
		);
		if ( false === $updated ) {
			return new WP_Error( 'gshoping_account_update_failed', __( 'The account could not be updated.', 'gshoping' ) );
		}
		Gshoping_Audit::record(
			'account_updated',
			'account',
			absint( $account_id ),
			array(
				'account_code' => $code,
				'is_active'    => $is_active,
			)
		);
		return true;
	}

	/**
	 * Convert a non-negative decimal amount into an exact two-decimal string and cents.
	 *
	 * @param mixed $value Submitted amount.
	 * @return array|WP_Error
	 */
	private static function parse_amount( $value ) {
		$value = is_scalar( $value ) ? trim( (string) $value ) : '';
		if ( '' === $value ) {
			$value = '0';
		}
		if ( ! preg_match( '/^\d{1,14}(?:\.\d{1,2})?$/', $value ) ) {
			return new WP_Error( 'gshoping_journal_amount_invalid', __( 'Enter a non-negative amount with up to two decimal places.', 'gshoping' ) );
		}
		$parts = explode( '.', $value );
		$whole = (int) $parts[0];
		$fraction = isset( $parts[1] ) ? (int) str_pad( $parts[1], 2, '0' ) : 0;
		return array(
			'amount' => (string) $whole . '.' . str_pad( (string) $fraction, 2, '0', STR_PAD_LEFT ),
			'cents'  => ( $whole * 100 ) + $fraction,
		);
	}

	/**
	 * Sanitize a scalar text value and reject arrays or objects.
	 *
	 * @param mixed $value Untrusted value.
	 * @return string
	 */
	private static function text_value( $value ) {
		return is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
	}

	/**
	 * Format integer cents without floating-point rounding.
	 *
	 * @param int $cents Amount in cents.
	 * @return string
	 */
	private static function cents_to_decimal( $cents ) {
		$sign = 0 > $cents ? '-' : '';
		$absolute_cents = abs( $cents );
		return $sign . (string) intdiv( $absolute_cents, 100 ) . '.' . str_pad( (string) ( $absolute_cents % 100 ), 2, '0', STR_PAD_LEFT );
	}

	/**
	 * Validate and atomically post one balanced journal entry.
	 *
	 * @param array $input Journal header and lines.
	 * @return int|WP_Error Entry ID, or an error.
	 */
	public static function post_entry( $input ) {
		return self::create_entry( $input, false );
	}

	/**
	 * Post a supplier invoice to inventory and accounts payable.
	 *
	 * Supplier invoice amounts are treated as inventory purchases; tax and
	 * non-inventory charges need separate verified workflows.
	 *
	 * @param int    $invoice_id Supplier invoice ID.
	 * @param string $invoice_number Supplier invoice number.
	 * @param string $entry_date Invoice date.
	 * @param string $amount Invoice total.
	 * @return int|WP_Error Journal entry ID or error.
	 */
	public static function post_supplier_invoice( $invoice_id, $invoice_number, $entry_date, $amount ) {
		global $wpdb;
		$inventory_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE account_code = %s AND is_active = 1', $wpdb->prefix . 'gshoping_accounts', '1200' ) );
		$payable_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE account_code = %s AND is_active = 1', $wpdb->prefix . 'gshoping_accounts', '2000' ) );
		if ( ! $invoice_id || ! $inventory_id || ! $payable_id ) {
			return new WP_Error( 'gshoping_supplier_invoice_accounts_missing', __( 'Inventory and accounts payable accounts are required.', 'gshoping' ) );
		}
		$amount = self::parse_amount( $amount );
		if ( is_wp_error( $amount ) || 0 >= $amount['cents'] ) {
			return new WP_Error( 'gshoping_supplier_invoice_amount_invalid', __( 'Supplier invoice amount must be positive.', 'gshoping' ) );
		}
		return self::create_entry(
			array(
				'entry_date'      => $entry_date,
				'description'     => __( 'Supplier invoice', 'gshoping' ) . ' ' . self::text_value( $invoice_number ),
				'idempotency_key' => 'supplier-invoice-' . absint( $invoice_id ),
				'source_type'     => 'supplier_invoice',
				'source_id'       => absint( $invoice_id ),
				'lines'           => array(
					array(
						'account_id' => $inventory_id,
						'debit'      => $amount['amount'],
						'credit'     => '0',
					),
					array(
						'account_id' => $payable_id,
						'debit'      => '0',
						'credit'     => $amount['amount'],
					),
				),
			),
			true
		);
	}

	/**
	 * Post a supplier payment against accounts payable and its cash/bank account.
	 *
	 * @param int    $payment_id Supplier payment ID.
	 * @param int    $invoice_id Related invoice ID.
	 * @param string $entry_date Payment date.
	 * @param string $amount Payment amount.
	 * @param string $method Payment method.
	 * @return int|WP_Error Journal entry ID or error.
	 */
	public static function post_supplier_payment( $payment_id, $invoice_id, $entry_date, $amount, $method ) {
		global $wpdb;
		$method = sanitize_key( $method );
		$payment_codes = array(
			'cash'   => '1000',
			'bank'   => '1010',
			'cheque' => '1010',
			'card'   => '1020',
			'other'  => '1030',
		);
		if ( ! $payment_id || ! $invoice_id || ! isset( $payment_codes[ $method ] ) ) {
			return new WP_Error( 'gshoping_supplier_payment_invalid', __( 'Supplier payment details are invalid.', 'gshoping' ) );
		}
		$payable_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE account_code = %s AND is_active = 1', $wpdb->prefix . 'gshoping_accounts', '2000' ) );
		$payment_id_account = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE account_code = %s AND is_active = 1', $wpdb->prefix . 'gshoping_accounts', $payment_codes[ $method ] ) );
		$amount = self::parse_amount( $amount );
		if ( ! $payable_id || ! $payment_id_account || is_wp_error( $amount ) || 0 >= $amount['cents'] ) {
			return new WP_Error( 'gshoping_supplier_payment_accounts_invalid', __( 'Accounts payable and a valid payment account are required.', 'gshoping' ) );
		}
		return self::create_entry(
			array(
				'entry_date'      => $entry_date,
				'description'     => __( 'Payment for supplier invoice', 'gshoping' ) . ' #' . absint( $invoice_id ),
				'idempotency_key' => 'supplier-payment-' . absint( $payment_id ),
				'source_type'     => 'supplier_payment',
				'source_id'       => absint( $payment_id ),
				'lines'           => array(
					array(
						'account_id' => $payable_id,
						'debit'      => $amount['amount'],
						'credit'     => '0',
					),
					array(
						'account_id' => $payment_id_account,
						'debit'      => '0',
						'credit'     => $amount['amount'],
					),
				),
			),
			true
		);
	}

	/**
	 * Post a simple cash or bank expense/income transaction.
	 *
	 * @param array $input Transaction fields.
	 * @return int|WP_Error Posted journal entry ID or error.
	 */
	public static function post_expense_or_income( $input ) {
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			return new WP_Error( 'gshoping_transaction_forbidden', __( 'You do not have permission to record income or expenses.', 'gshoping' ) );
		}
		if ( ! is_array( $input ) ) {
			return new WP_Error( 'gshoping_transaction_invalid', __( 'Transaction details are invalid.', 'gshoping' ) );
		}
		$type = isset( $input['type'] ) ? sanitize_key( self::text_value( $input['type'] ) ) : '';
		if ( ! in_array( $type, array( 'expense', 'income' ), true ) ) {
			return new WP_Error( 'gshoping_transaction_type_invalid', __( 'Choose expense or income.', 'gshoping' ) );
		}
		$category_id = isset( $input['category_account_id'] ) ? absint( $input['category_account_id'] ) : 0;
		$payment_id = isset( $input['payment_account_id'] ) ? absint( $input['payment_account_id'] ) : 0;
		$category = self::get_account( $category_id );
		$payment = self::get_account( $payment_id );
		$expected_type = 'expense' === $type ? 'expense' : 'income';
		if ( ! $category || ! (int) $category->is_active || $expected_type !== $category->account_type ) {
			return new WP_Error( 'gshoping_transaction_category_invalid', __( 'Choose an active expense or income category matching the transaction type.', 'gshoping' ) );
		}
		if ( ! $payment || ! (int) $payment->is_active || 'asset' !== $payment->account_type || ! preg_match( '/^10[0-9]{2}$/', $payment->account_code ) ) {
			return new WP_Error( 'gshoping_transaction_payment_invalid', __( 'Choose an active cash, bank or other asset account.', 'gshoping' ) );
		}
		$amount = self::parse_amount( isset( $input['amount'] ) ? $input['amount'] : '' );
		if ( is_wp_error( $amount ) || 0 >= $amount['cents'] ) {
			return new WP_Error( 'gshoping_transaction_amount_invalid', __( 'Enter an amount greater than zero with no more than two decimal places.', 'gshoping' ) );
		}
		$description = isset( $input['description'] ) ? self::text_value( $input['description'] ) : '';
		if ( '' === $description ) {
			return new WP_Error( 'gshoping_transaction_description_required', __( 'A transaction description is required.', 'gshoping' ) );
		}
		$amount_text = $amount['amount'];
		$category_line = array(
			'account_id' => $category_id,
			'debit'      => 'expense' === $type ? $amount_text : '0',
			'credit'     => 'income' === $type ? $amount_text : '0',
			'memo'       => isset( $input['memo'] ) ? self::text_value( $input['memo'] ) : '',
		);
		$payment_line = array(
			'account_id' => $payment_id,
			'debit'      => 'income' === $type ? $amount_text : '0',
			'credit'     => 'expense' === $type ? $amount_text : '0',
			'memo'       => isset( $input['memo'] ) ? self::text_value( $input['memo'] ) : '',
		);
		return self::post_entry(
			array(
				'entry_date'      => isset( $input['entry_date'] ) ? $input['entry_date'] : '',
				'description'     => $description,
				'idempotency_key' => isset( $input['idempotency_key'] ) ? $input['idempotency_key'] : '',
				'source_type'     => $type,
				'lines'           => array( $category_line, $payment_line ),
			)
		);
	}

	/**
	 * Internal journal posting with optional trusted system authorization.
	 *
	 * @param array $input Journal header and lines.
	 * @param bool  $system_post Whether this is a validated internal posting.
	 * @return int|WP_Error
	 */
	private static function create_entry( $input, $system_post = false ) {
		global $wpdb;
		if ( ! $system_post && ! current_user_can( 'gshoping_manage_accounting' ) ) {
			return new WP_Error( 'gshoping_journal_forbidden', __( 'You do not have permission to post journal entries.', 'gshoping' ) );
		}
		if ( ! is_array( $input ) ) {
			return new WP_Error( 'gshoping_journal_input_invalid', __( 'Journal entry data is invalid.', 'gshoping' ) );
		}

		$entry_date = isset( $input['entry_date'] ) ? self::text_value( $input['entry_date'] ) : '';
		$date = DateTime::createFromFormat( '!Y-m-d', $entry_date );
		if ( ! $date || $date->format( 'Y-m-d' ) !== $entry_date ) {
			return new WP_Error( 'gshoping_journal_date_invalid', __( 'Enter a valid journal date in YYYY-MM-DD format.', 'gshoping' ) );
		}
		$description = isset( $input['description'] ) ? self::text_value( $input['description'] ) : '';
		$description = substr( $description, 0, 255 );
		$idempotency_key = isset( $input['idempotency_key'] ) ? self::text_value( $input['idempotency_key'] ) : '';
		if ( '' === $description || '' === $idempotency_key || strlen( $idempotency_key ) > 191 ) {
			return new WP_Error( 'gshoping_journal_header_invalid', __( 'A description and unique request key are required.', 'gshoping' ) );
		}
		$source_type = isset( $input['source_type'] ) ? sanitize_key( self::text_value( $input['source_type'] ) ) : 'manual';
		$source_type = '' !== $source_type ? substr( $source_type, 0, 40 ) : 'manual';
		$source_id = isset( $input['source_id'] ) ? absint( $input['source_id'] ) : 0;
		$reversal_of = isset( $input['reversal_of'] ) && $input['reversal_of'] ? absint( $input['reversal_of'] ) : 0;
		$raw_lines = isset( $input['lines'] ) && is_array( $input['lines'] ) ? $input['lines'] : array();
		if ( count( $raw_lines ) < 2 || count( $raw_lines ) > 50 ) {
			return new WP_Error( 'gshoping_journal_lines_invalid', __( 'A journal entry must contain between 2 and 50 lines.', 'gshoping' ) );
		}

		$account_table = $wpdb->prefix . 'gshoping_accounts';
		$line_table = $wpdb->prefix . 'gshoping_journal_lines';
		$entry_table = $wpdb->prefix . 'gshoping_journal_entries';
		$lines = array();
		$account_ids = array();
		$total_debit = 0;
		$total_credit = 0;

		foreach ( array_values( $raw_lines ) as $index => $raw_line ) {
			if ( ! is_array( $raw_line ) ) {
				return new WP_Error( 'gshoping_journal_line_invalid', __( 'One of the journal lines is invalid.', 'gshoping' ) );
			}
			$account_id = isset( $raw_line['account_id'] ) ? absint( $raw_line['account_id'] ) : 0;
			$debit = self::parse_amount( isset( $raw_line['debit'] ) ? $raw_line['debit'] : '0' );
			$credit = self::parse_amount( isset( $raw_line['credit'] ) ? $raw_line['credit'] : '0' );
			if ( is_wp_error( $debit ) || is_wp_error( $credit ) ) {
				return new WP_Error( 'gshoping_journal_line_amount_invalid', __( 'Every journal line must have valid debit and credit amounts.', 'gshoping' ) );
			}
			if ( ! $account_id || ( 0 < $debit['cents'] && 0 < $credit['cents'] ) || ( 0 === $debit['cents'] && 0 === $credit['cents'] ) ) {
				return new WP_Error( 'gshoping_journal_line_invalid', __( 'Each line needs an account and exactly one positive debit or credit amount.', 'gshoping' ) );
			}
			$memo = isset( $raw_line['memo'] ) ? substr( self::text_value( $raw_line['memo'] ), 0, 255 ) : '';
			$lines[] = array(
				'account_id' => $account_id,
				'line_number' => $index + 1,
				'memo'        => $memo,
				'debit'       => $debit['amount'],
				'credit'      => $credit['amount'],
			);
			$account_ids[ $account_id ] = $account_id;
			$total_debit += $debit['cents'];
			$total_credit += $credit['cents'];
		}
		if ( 0 >= $total_debit || $total_debit !== $total_credit ) {
			return new WP_Error( 'gshoping_journal_unbalanced', __( 'Total debits and credits must be equal and greater than zero.', 'gshoping' ) );
		}

		foreach ( $account_ids as $account_id ) {
			$account = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT id FROM %i WHERE id = %d AND is_active = 1',
					$account_table,
					$account_id
				)
			);
			if ( ! $account ) {
				return new WP_Error( 'gshoping_journal_account_invalid', __( 'A selected account is missing or inactive.', 'gshoping' ) );
			}
		}

		$existing_id = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE idempotency_key = %s',
				$entry_table,
				$idempotency_key
			)
		);
		if ( $existing_id ) {
			return (int) $existing_id;
		}

		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return new WP_Error( 'gshoping_journal_transaction_failed', __( 'Could not start the journal transaction.', 'gshoping' ) );
		}
		$existing_id = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE idempotency_key = %s FOR UPDATE',
				$entry_table,
				$idempotency_key
			)
		);
		if ( $existing_id ) {
			$wpdb->query( 'ROLLBACK' );
			return (int) $existing_id;
		}
		if ( $reversal_of ) {
			$original = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT id, status FROM %i WHERE id = %d FOR UPDATE',
					$entry_table,
					$reversal_of
				)
			);
			if ( ! $original || 'posted' !== $original->status ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'gshoping_journal_reversal_source_invalid', __( 'The original posted journal entry could not be found.', 'gshoping' ) );
			}
			$existing_reversal = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT id FROM %i WHERE reversal_of = %d',
					$entry_table,
					$reversal_of
				)
			);
			if ( $existing_reversal ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'gshoping_journal_already_reversed', __( 'This journal entry has already been reversed.', 'gshoping' ) );
			}
		}

		$now = current_time( 'mysql', true );
		$inserted = $wpdb->insert(
			$entry_table,
			array(
				'entry_number'    => 'TEMP-' . wp_generate_password( 12, false, false ),
				'idempotency_key' => $idempotency_key,
				'entry_date'      => $entry_date,
				'description'     => $description,
				'source_type'     => $source_type,
				'source_id'       => $source_id,
				'reversal_of'     => $reversal_of ? $reversal_of : null,
				'status'          => 'posted',
				'total_debit'     => self::cents_to_decimal( $total_debit ),
				'total_credit'    => self::cents_to_decimal( $total_credit ),
				'created_by'      => get_current_user_id(),
				'created_at'      => $now,
			),
			array( '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%d', '%s' )
		);
		if ( false === $inserted || ! $wpdb->insert_id ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_journal_save_failed', __( 'The journal header could not be saved.', 'gshoping' ) );
		}
		$entry_id = (int) $wpdb->insert_id;
		$entry_number = 'JE-' . str_pad( (string) $entry_id, 8, '0', STR_PAD_LEFT );
		$updated = $wpdb->update(
			$entry_table,
			array( 'entry_number' => $entry_number ),
			array( 'id' => $entry_id ),
			array( '%s' ),
			array( '%d' )
		);
		if ( false === $updated ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_journal_number_failed', __( 'The journal number could not be assigned.', 'gshoping' ) );
		}
		foreach ( $lines as $line ) {
			$line['entry_id'] = $entry_id;
			$line['created_at'] = $now;
			$line_inserted = $wpdb->insert(
				$line_table,
				$line,
				array( '%d', '%d', '%s', '%s', '%s', '%d', '%s' )
			);
			if ( false === $line_inserted ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'gshoping_journal_line_save_failed', __( 'Every journal line must save; the incomplete entry was rolled back.', 'gshoping' ) );
			}
		}
		if ( false === $wpdb->query( 'COMMIT' ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_journal_commit_failed', __( 'The journal entry could not be committed.', 'gshoping' ) );
		}
		Gshoping_Audit::record(
			'journal_entry_posted',
			'journal_entry',
			$entry_id,
			array(
				'entry_number' => $entry_number,
				'entry_date'   => $entry_date,
				'total'        => self::cents_to_decimal( $total_debit ),
				'line_count'   => count( $lines ),
				'reversal_of'  => $reversal_of,
			)
		);
		return $entry_id;
	}

	/**
	 * Automatically post the payment and revenue side of a completed POS sale.
	 *
	 * Known cost of goods sold and inventory release are posted from immutable
	 * weighted-average stock-cost movements when the cost history is complete.
	 *
	 * @param int $order_id POS WooCommerce order ID.
	 * @return int|WP_Error Journal entry ID or error.
	 */
	public static function post_pos_sale( $order_id ) {
		$order = wc_get_order( absint( $order_id ) );
		if ( ! $order instanceof WC_Order || 'gshoping_pos' !== $order->get_created_via() || 'yes' !== $order->get_meta( '_gshoping_pos_stock_recorded', true ) ) {
			return new WP_Error( 'gshoping_pos_order_invalid', __( 'Only completed Gshoping POS orders can be posted automatically.', 'gshoping' ) );
		}
		if ( ! in_array( $order->get_status(), array( 'processing', 'completed' ), true ) ) {
			return new WP_Error( 'gshoping_pos_order_unpaid', __( 'The POS order must be finalized before accounting can be posted.', 'gshoping' ) );
		}
		$existing_journal_id = absint( $order->get_meta( '_gshoping_accounting_journal_id', true ) );
		if ( $existing_journal_id ) {
			return $existing_journal_id;
		}

		global $wpdb;
		$account_table = $wpdb->prefix . 'gshoping_accounts';
		$account_codes = array(
			'cash'          => '1000',
			'bank_transfer' => '1010',
			'card'          => '1020',
			'other'         => '1030',
		);
		$tenders = $order->get_meta( '_gshoping_pos_tenders', true );
		if ( ! is_array( $tenders ) || empty( $tenders ) || count( $tenders ) > 4 ) {
			return new WP_Error( 'gshoping_pos_tenders_invalid', __( 'The POS payment breakdown is missing or invalid.', 'gshoping' ) );
		}
		$lines = array();
		$tender_total = 0;
		foreach ( $tenders as $tender ) {
			if ( ! is_array( $tender ) ) {
				return new WP_Error( 'gshoping_pos_tender_invalid', __( 'A POS payment line is invalid.', 'gshoping' ) );
			}
			$method = isset( $tender['method'] ) ? sanitize_key( self::text_value( $tender['method'] ) ) : '';
			$amount = self::parse_amount( isset( $tender['amount'] ) ? $tender['amount'] : '0' );
			if ( ! isset( $account_codes[ $method ] ) || is_wp_error( $amount ) || 0 >= $amount['cents'] ) {
				return new WP_Error( 'gshoping_pos_tender_invalid', __( 'A POS payment method or amount is invalid.', 'gshoping' ) );
			}
			$account_id = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT id FROM %i WHERE account_code = %s AND is_active = 1',
					$account_table,
					$account_codes[ $method ]
				)
			);
			if ( ! $account_id ) {
				return new WP_Error( 'gshoping_pos_payment_account_missing', __( 'A required POS payment clearing account is missing or inactive.', 'gshoping' ) );
			}
			$tender_total += $amount['cents'];
			/* translators: %s: POS payment method. */
			$memo_template = __( 'POS tender: %s', 'gshoping' );
			$memo = sprintf( $memo_template, $method );
			$lines[] = array(
				'account_id' => (int) $account_id,
				'debit'      => $amount['amount'],
				'credit'     => '0.00',
				'memo'       => $memo,
			);
		}

		$line_revenue = 0;
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$item_total = self::parse_amount( $item->get_total() );
			if ( is_wp_error( $item_total ) ) {
				return new WP_Error( 'gshoping_pos_revenue_invalid', __( 'A POS sales line has an invalid total.', 'gshoping' ) );
			}
			$line_revenue += $item_total['cents'];
		}
		$shipping_total = self::parse_amount( $order->get_shipping_total() );
		$tax_total = self::parse_amount( $order->get_total_tax() );
		$fee_total = 0;
		foreach ( $order->get_items( 'fee' ) as $fee_item ) {
			$fee_amount = self::parse_amount( $fee_item->get_total() );
			if ( is_wp_error( $fee_amount ) ) {
				return new WP_Error( 'gshoping_pos_fee_invalid', __( 'A POS fee has an invalid total.', 'gshoping' ) );
			}
			$fee_total += $fee_amount['cents'];
		}
		if ( is_wp_error( $shipping_total ) || is_wp_error( $tax_total ) ) {
			return new WP_Error( 'gshoping_pos_totals_invalid', __( 'POS shipping or tax totals are invalid.', 'gshoping' ) );
		}
		$order_total = self::parse_amount( $order->get_total() );
		$calculated_order_total = $line_revenue + $shipping_total['cents'] + $fee_total + $tax_total['cents'];
		if ( is_wp_error( $order_total ) || $tender_total !== $order_total['cents'] || $tender_total !== $calculated_order_total ) {
			return new WP_Error( 'gshoping_pos_total_mismatch', __( 'POS tenders, sales, shipping and tax do not reconcile to the order total.', 'gshoping' ) );
		}

		$credit_lines = array(
			4000 => $line_revenue,
			4200 => $shipping_total['cents'],
			4300 => $fee_total,
			2100 => $tax_total['cents'],
		);
		foreach ( $credit_lines as $code => $cents ) {
			if ( 0 >= $cents ) {
				continue;
			}
			$account_id = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT id FROM %i WHERE account_code = %s AND is_active = 1',
					$account_table,
					(string) $code
				)
			);
			if ( ! $account_id ) {
				return new WP_Error( 'gshoping_pos_sales_account_missing', __( 'A required POS sales or tax account is missing or inactive.', 'gshoping' ) );
			}
			$lines[] = array(
				'account_id' => (int) $account_id,
				'debit'      => '0.00',
				'credit'     => self::cents_to_decimal( $cents ),
				'memo'       => 'POS sale account ' . (string) $code,
			);
		}

		$stock_movements_table = $wpdb->prefix . 'gshoping_stock_movements';
		$cost_data = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT
					COALESCE(SUM(CASE WHEN cost_status = %s THEN total_cost ELSE 0 END), 0.00) AS known_cost,
					COALESCE(SUM(CASE WHEN cost_status <> %s THEN 1 ELSE 0 END), 0) AS unknown_count,
					MIN(created_at) AS movement_date
				FROM %i
				WHERE reference_type = %s AND reference_id = %d AND movement_type = %s',
				'known',
				'known',
				$stock_movements_table,
				'pos_order',
				$order->get_id(),
				'sale'
			)
		);
		$known_cost = self::parse_amount( $cost_data ? $cost_data->known_cost : '0.00' );
		if ( is_wp_error( $known_cost ) ) {
			return new WP_Error( 'gshoping_pos_cost_invalid', __( 'POS stock cost totals are invalid.', 'gshoping' ) );
		}
		if ( $known_cost['cents'] > 0 ) {
			$cost_account_ids = array();
			foreach ( array( '5000', '1200' ) as $cost_code ) {
				$cost_account_ids[ $cost_code ] = $wpdb->get_var(
					$wpdb->prepare(
						'SELECT id FROM %i WHERE account_code = %s AND is_active = 1',
						$account_table,
						$cost_code
					)
				);
				if ( ! $cost_account_ids[ $cost_code ] ) {
					return new WP_Error( 'gshoping_pos_cost_account_missing', __( 'The inventory or cost-of-goods-sold account is missing or inactive.', 'gshoping' ) );
				}
			}
			$lines[] = array(
				'account_id' => (int) $cost_account_ids['5000'],
				'debit'      => $known_cost['amount'],
				'credit'     => '0.00',
				'memo'       => 'POS cost of goods sold',
			);
			$lines[] = array(
				'account_id' => (int) $cost_account_ids['1200'],
				'debit'      => '0.00',
				'credit'     => $known_cost['amount'],
				'memo'       => 'POS inventory cost release',
			);
		}
		if ( $cost_data && (int) $cost_data->unknown_count > 0 ) {
			$order->update_meta_data( '_gshoping_accounting_cost_warning', 'yes' );
		} else {
			$order->delete_meta_data( '_gshoping_accounting_cost_warning' );
		}
		$order->save();

		$movement_date = isset( $cost_data->movement_date ) ? $cost_data->movement_date : '';
		$entry_date = $movement_date ? get_date_from_gmt( $movement_date, 'Y-m-d' ) : current_time( 'Y-m-d' );
		if ( ! $entry_date ) {
			$entry_date = current_time( 'Y-m-d' );
		}
		/* translators: %s: WooCommerce order number. */
		$description_template = __( 'POS sale #%s', 'gshoping' );
		$description = sprintf( $description_template, $order->get_order_number() );
		$journal_id = self::create_entry(
			array(
				'entry_date'      => $entry_date,
				'description'     => $description,
				'idempotency_key' => 'gshoping-pos-sale-order-' . $order->get_id(),
				'source_type'     => 'pos_sale',
				'source_id'       => $order->get_id(),
				'lines'           => $lines,
			),
			true
		);
		if ( is_wp_error( $journal_id ) ) {
			return $journal_id;
		}
		$order->update_meta_data( '_gshoping_accounting_journal_id', $journal_id );
		$order->delete_meta_data( '_gshoping_accounting_post_error' );
		$order->save();
		return $journal_id;
	}

	/**
	 * Automatically post the accounting side of a POS return or credit note.
	 *
	 * @param int $return_id POS return record ID.
	 * @return int|WP_Error Journal entry ID or error.
	 */
	public static function post_pos_return( $return_id ) {
		global $wpdb;
		$return_table = $wpdb->prefix . 'gshoping_pos_returns';
		$return = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %d',
				$return_table,
				absint( $return_id )
			)
		);
		if ( ! $return ) {
			return new WP_Error( 'gshoping_pos_return_missing', __( 'The POS return record was not found.', 'gshoping' ) );
		}
		$order = wc_get_order( absint( $return->order_id ) );
		if ( ! $order instanceof WC_Order || 'gshoping_pos' !== $order->get_created_via() ) {
			return new WP_Error( 'gshoping_pos_return_order_invalid', __( 'The return does not belong to a Gshoping POS order.', 'gshoping' ) );
		}
		if ( absint( $return->journal_entry_id ) ) {
			return absint( $return->journal_entry_id );
		}
		$net = self::parse_amount( $return->net_amount );
		$tax = self::parse_amount( $return->tax_amount );
		$gross = self::parse_amount( $return->amount );
		if ( is_wp_error( $net ) || is_wp_error( $tax ) || is_wp_error( $gross ) || $net['cents'] + $tax['cents'] !== $gross['cents'] || 0 >= $gross['cents'] ) {
			return new WP_Error( 'gshoping_pos_return_amounts_invalid', __( 'POS return net, tax and gross amounts do not reconcile.', 'gshoping' ) );
		}
		$credit_code = 'cash' === $return->refund_method ? '1000' : ( 'store_credit' === $return->refund_method ? '2200' : '' );
		if ( '' === $credit_code ) {
			return new WP_Error( 'gshoping_pos_return_method_invalid', __( 'The POS return method is not supported for accounting.', 'gshoping' ) );
		}
		$account_table = $wpdb->prefix . 'gshoping_accounts';
		$lines = array();
		$debit_codes = array(
			'4100' => $net['cents'],
			'2100' => $tax['cents'],
		);
		foreach ( $debit_codes as $code => $cents ) {
			if ( 0 >= $cents ) {
				continue;
			}
			$account_id = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT id FROM %i WHERE account_code = %s AND is_active = 1',
					$account_table,
					$code
				)
			);
			if ( ! $account_id ) {
				return new WP_Error( 'gshoping_pos_return_account_missing', __( 'A required POS return or tax account is missing or inactive.', 'gshoping' ) );
			}
			$lines[] = array(
				'account_id' => (int) $account_id,
				'debit'      => self::cents_to_decimal( $cents ),
				'credit'     => '0.00',
				'memo'       => 'POS return debit ' . $code,
			);
		}
		$credit_account_id = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE account_code = %s AND is_active = 1',
				$account_table,
				$credit_code
			)
		);
		if ( ! $credit_account_id ) {
			return new WP_Error( 'gshoping_pos_return_account_missing', __( 'The POS refund or credit-note account is missing or inactive.', 'gshoping' ) );
		}
		$lines[] = array(
			'account_id' => (int) $credit_account_id,
			'debit'      => '0.00',
			'credit'     => $gross['amount'],
			'memo'       => 'POS return credit ' . $credit_code,
		);
		$return_items_table = $wpdb->prefix . 'gshoping_pos_return_items';
		$return_cost = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COALESCE(SUM(cost_amount), 0.00) FROM %i WHERE return_id = %d AND cost_status = %s',
				$return_items_table,
				absint( $return_id ),
				'known'
			)
		);
		$cost_amount = self::parse_amount( $return_cost ? $return_cost : '0.00' );
		if ( is_wp_error( $cost_amount ) ) {
			return new WP_Error( 'gshoping_pos_return_cost_invalid', __( 'POS return inventory cost is invalid.', 'gshoping' ) );
		}
		if ( 0 < $cost_amount['cents'] ) {
			$cost_account_ids = array();
			foreach ( array( '1200', '5000' ) as $cost_code ) {
				$cost_account_ids[ $cost_code ] = $wpdb->get_var(
					$wpdb->prepare(
						'SELECT id FROM %i WHERE account_code = %s AND is_active = 1',
						$account_table,
						$cost_code
					)
				);
				if ( ! $cost_account_ids[ $cost_code ] ) {
					return new WP_Error( 'gshoping_pos_return_cost_account_missing', __( 'The inventory or cost-of-goods-sold account is missing or inactive.', 'gshoping' ) );
				}
			}
			$lines[] = array(
				'account_id' => (int) $cost_account_ids['1200'],
				'debit'      => $cost_amount['amount'],
				'credit'     => '0.00',
				'memo'       => 'POS return inventory restoration',
			);
			$lines[] = array(
				'account_id' => (int) $cost_account_ids['5000'],
				'debit'      => '0.00',
				'credit'     => $cost_amount['amount'],
				'memo'       => 'POS return COGS reversal',
			);
		}
		$entry_date = substr( $return->created_at, 0, 10 );
		$journal_id = self::create_entry(
			array(
				'entry_date'      => $entry_date,
				'description'     => 'POS return ' . $return->credit_note_number,
				'idempotency_key' => 'gshoping-pos-return-' . absint( $return_id ),
				'source_type'     => 'pos_return',
				'source_id'       => absint( $return_id ),
				'lines'           => $lines,
			),
			true
		);
		if ( is_wp_error( $journal_id ) ) {
			$wpdb->update(
				$return_table,
				array( 'accounting_error' => $journal_id->get_error_code() ),
				array( 'id' => absint( $return_id ) ),
				array( '%s' ),
				array( '%d' )
			);
			return $journal_id;
		}
		$wpdb->update(
			$return_table,
			array(
				'journal_entry_id' => absint( $journal_id ),
				'accounting_error' => '',
			),
			array( 'id' => absint( $return_id ) ),
			array( '%d', '%s' ),
			array( '%d' )
		);
		return absint( $journal_id );
	}


	/**
	 * Post known cost of goods sold for a paid WooCommerce order.
	 *
	 * @param int $order_id WooCommerce order ID.
	 * @return int|WP_Error Journal ID, zero when no known cost is available, or error.
	 */
	public static function post_woocommerce_order_cogs( $order_id ) {
		$order = wc_get_order( absint( $order_id ) );
		if ( ! $order instanceof WC_Order || 'gshoping_pos' === $order->get_created_via() ) {
			return new WP_Error( 'gshoping_wc_cogs_order_invalid', __( 'Only online WooCommerce orders can receive this COGS posting.', 'gshoping' ) );
		}

		global $wpdb;
		$movement_table = $wpdb->prefix . 'gshoping_stock_movements';
		$cost_data = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT
					COALESCE(SUM(CASE WHEN cost_status = %s THEN total_cost ELSE 0 END), 0.00) AS known_cost,
					COALESCE(SUM(CASE WHEN cost_status <> %s THEN 1 ELSE 0 END), 0) AS unknown_count,
					MIN(created_at) AS movement_date
				FROM %i
				WHERE reference_type = %s AND reference_id = %d AND movement_type = %s',
				'known',
				'known',
				$movement_table,
				'wc_order',
				$order->get_id(),
				'sale'
			)
		);
		if ( ! $cost_data ) {
			return new WP_Error( 'gshoping_wc_cogs_data_missing', __( 'WooCommerce sale cost movements could not be read.', 'gshoping' ) );
		}

		$journal_id = self::post_stock_cost_journal(
			$order,
			$cost_data,
			'wc_order_cogs',
			$order->get_id(),
			'gshoping-wc-order-cogs-' . $order->get_id(),
			sprintf(
				/* translators: %s: WooCommerce order number. */
				__( 'WooCommerce order COGS #%s', 'gshoping' ),
				$order->get_order_number()
			),
			false
		);
		if ( ! is_wp_error( $journal_id ) && $journal_id ) {
			$order->update_meta_data( '_gshoping_accounting_cogs_journal_id', absint( $journal_id ) );
			$order->save();
		}
		return $journal_id;
	}

	/**
	 * Reverse known COGS when online-order stock is returned or cancelled.
	 *
	 * @param int    $order_id Parent WooCommerce order ID.
	 * @param string $kind Return event kind: refund or cancellation.
	 * @param int    $event_id Refund ID or order ID.
	 * @return int|WP_Error Journal ID, zero when no known cost is available, or error.
	 */
	public static function post_woocommerce_return_cogs( $order_id, $kind, $event_id ) {
		$order = wc_get_order( absint( $order_id ) );
		$kind = sanitize_key( $kind );
		if ( ! $order instanceof WC_Order || 'gshoping_pos' === $order->get_created_via() || ! in_array( $kind, array( 'refund', 'cancellation' ), true ) ) {
			return new WP_Error( 'gshoping_wc_return_cogs_invalid', __( 'WooCommerce return cost data is invalid.', 'gshoping' ) );
		}

		global $wpdb;
		$movement_table = $wpdb->prefix . 'gshoping_stock_movements';
		$source_id = absint( $event_id );
		$return_note = 'refund' === $kind ? 'Refund #' . $source_id : 'Cancel #' . $source_id;
		$cost_data = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT
					COALESCE(SUM(CASE WHEN cost_status = %s THEN total_cost ELSE 0 END), 0.00) AS known_cost,
					COALESCE(SUM(CASE WHEN cost_status <> %s THEN 1 ELSE 0 END), 0) AS unknown_count,
					MIN(created_at) AS movement_date
				FROM %i
				WHERE reference_type = %s AND reference_id = %d AND movement_type = %s AND note = %s',
				'known',
				'known',
				$movement_table,
				'wc_return',
				$order->get_id(),
				'sale_return',
				$return_note
			)
		);
		if ( ! $cost_data ) {
			return new WP_Error( 'gshoping_wc_return_cogs_data_missing', __( 'WooCommerce returned-stock cost movements could not be read.', 'gshoping' ) );
		}

		$source_type = 'refund' === $kind ? 'wc_refund_cogs' : 'wc_cancel_cogs';
		if ( 'refund' === $kind ) {
			/* translators: %s: WooCommerce refund ID. */
			$description = sprintf( __( 'WooCommerce refund COGS reversal #%s', 'gshoping' ), $source_id );
		} else {
			/* translators: %s: WooCommerce order number. */
			$description = sprintf( __( 'WooCommerce cancellation COGS reversal #%s', 'gshoping' ), $order->get_order_number() );
		}
		$idempotency_key = 'gshoping-wc-' . $kind . '-cogs-' . $source_id;
		return self::post_stock_cost_journal( $order, $cost_data, $source_type, $source_id, $idempotency_key, $description, true );
	}

	/**
	 * Create a balanced inventory/COGS journal from immutable stock cost data.
	 *
	 * @param WC_Order $order Parent WooCommerce order.
	 * @param object   $cost_data Known cost and incomplete-cost row counts.
	 * @param string   $source_type Journal source type.
	 * @param int      $source_id Journal source ID.
	 * @param string   $idempotency_key Unique journal key.
	 * @param string   $description Journal description.
	 * @param bool     $reverse Whether this is a return/cancellation reversal.
	 * @return int|WP_Error Journal ID or zero when no known cost exists.
	 */
	private static function post_stock_cost_journal( $order, $cost_data, $source_type, $source_id, $idempotency_key, $description, $reverse ) {
		$known_cost = self::parse_amount( isset( $cost_data->known_cost ) ? $cost_data->known_cost : '0.00' );
		if ( is_wp_error( $known_cost ) ) {
			return new WP_Error( 'gshoping_wc_cost_invalid', __( 'WooCommerce stock cost total is invalid.', 'gshoping' ) );
		}
		$unknown_count = isset( $cost_data->unknown_count ) ? absint( $cost_data->unknown_count ) : 0;
		if ( $unknown_count > 0 ) {
			$order->update_meta_data( '_gshoping_accounting_cost_warning', 'yes' );
			if ( 'yes' !== $order->get_meta( '_gshoping_accounting_cost_warning_noted', true ) ) {
				$order->add_order_note( __( 'Gshoping could not fully value this sale or return because some stock has incomplete historical cost. Reconcile inventory cost before relying on gross-profit reports.', 'gshoping' ) );
				$order->update_meta_data( '_gshoping_accounting_cost_warning_noted', 'yes' );
			}
			$order->save();
		}
		if ( 0 >= $known_cost['cents'] ) {
			return 0;
		}

		global $wpdb;
		$account_table = $wpdb->prefix . 'gshoping_accounts';
		$debit_code = $reverse ? '1200' : '5000';
		$credit_code = $reverse ? '5000' : '1200';
		$account_ids = array();
		foreach ( array( $debit_code, $credit_code ) as $code ) {
			$account_ids[ $code ] = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT id FROM %i WHERE account_code = %s AND is_active = 1',
					$account_table,
					$code
				)
			);
			if ( ! $account_ids[ $code ] ) {
				return new WP_Error( 'gshoping_wc_cost_account_missing', __( 'The inventory or cost-of-goods-sold account is missing or inactive.', 'gshoping' ) );
			}
		}
		$lines = array(
			array(
				'account_id' => (int) $account_ids[ $debit_code ],
				'debit'      => $known_cost['amount'],
				'credit'     => '0.00',
				'memo'       => $reverse ? 'WooCommerce return inventory restoration' : 'WooCommerce cost of goods sold',
			),
			array(
				'account_id' => (int) $account_ids[ $credit_code ],
				'debit'      => '0.00',
				'credit'     => $known_cost['amount'],
				'memo'       => $reverse ? 'WooCommerce return COGS reversal' : 'WooCommerce inventory cost release',
			),
		);
		$created = $order->get_date_created();
		$entry_date = $created ? $created->date( 'Y-m-d' ) : current_time( 'Y-m-d' );
		return self::create_entry(
			array(
				'entry_date'      => $entry_date,
				'description'     => $description,
				'idempotency_key' => $idempotency_key,
				'source_type'     => $source_type,
				'source_id'       => absint( $source_id ),
				'lines'           => $lines,
			),
			true
		);
	}



	/**
	 * Post online WooCommerce sales revenue, tax and payment/receivable clearing.
	 *
	 * @param int $order_id WooCommerce order ID.
	 * @return int|WP_Error Journal ID, zero for a zero-value order, or error.
	 */
	public static function post_woocommerce_order_revenue( $order_id ) {
		$order = wc_get_order( absint( $order_id ) );
		if ( ! $order instanceof WC_Order || 'gshoping_pos' === $order->get_created_via() ) {
			return new WP_Error( 'gshoping_wc_revenue_order_invalid', __( 'Only online WooCommerce orders can receive this revenue posting.', 'gshoping' ) );
		}
		$components = self::get_woocommerce_order_revenue_components( $order );
		if ( is_wp_error( $components ) ) {
			return $components;
		}
		if ( 0 >= $components['gross'] ) {
			return 0;
		}
		$created = $order->get_date_paid() ? $order->get_date_paid() : $order->get_date_created();
		$entry_date = $created ? $created->date( 'Y-m-d' ) : current_time( 'Y-m-d' );
		$journal_id = self::post_woocommerce_revenue_entry(
			$order,
			$components,
			'wc_order_revenue',
			$order->get_id(),
			'gshoping-wc-order-revenue-' . $order->get_id(),
			sprintf(
				/* translators: %s: WooCommerce order number. */
				__( 'WooCommerce order revenue #%s', 'gshoping' ),
				$order->get_order_number()
			),
			false,
			$entry_date
		);
		if ( ! is_wp_error( $journal_id ) && $journal_id ) {
			$order->update_meta_data( '_gshoping_accounting_revenue_journal_id', absint( $journal_id ) );
			$order->save();
		}
		return $journal_id;
	}

	/**
	 * Post revenue/tax reversal for an online refund or cancellation.
	 *
	 * @param int    $order_id Parent WooCommerce order ID.
	 * @param string $kind Return event kind: refund or cancellation.
	 * @param int    $event_id Refund ID or order ID.
	 * @return int|WP_Error Journal ID, zero for a zero-value return, or error.
	 */
	public static function post_woocommerce_return_revenue( $order_id, $kind, $event_id ) {
		$order = wc_get_order( absint( $order_id ) );
		$kind = sanitize_key( $kind );
		if ( ! $order instanceof WC_Order || 'gshoping_pos' === $order->get_created_via() || ! in_array( $kind, array( 'refund', 'cancellation' ), true ) ) {
			return new WP_Error( 'gshoping_wc_return_revenue_invalid', __( 'WooCommerce return revenue data is invalid.', 'gshoping' ) );
		}
		$source_id = absint( $event_id );
		if ( 'refund' === $kind ) {
			$refund = wc_get_order( $source_id );
			if ( ! $refund instanceof WC_Order_Refund || absint( $refund->get_parent_id() ) !== $order->get_id() ) {
				return new WP_Error( 'gshoping_wc_refund_revenue_invalid', __( 'The WooCommerce refund does not belong to this order.', 'gshoping' ) );
			}
			$components = self::get_woocommerce_refund_revenue_components( $refund );
			$source_type = 'wc_refund_revenue';
			$entry_date_object = $refund->get_date_created();
			$entry_date = $entry_date_object ? $entry_date_object->date( 'Y-m-d' ) : current_time( 'Y-m-d' );
			/* translators: %s: WooCommerce refund ID. */
			$description = sprintf( __( 'WooCommerce refund revenue reversal #%s', 'gshoping' ), $source_id );
		} else {
			$components = self::get_woocommerce_order_revenue_components( $order );
			if ( ! is_wp_error( $components ) ) {
				foreach ( $order->get_refunds() as $existing_refund ) {
					$refund_components = self::get_woocommerce_refund_revenue_components( $existing_refund );
					if ( is_wp_error( $refund_components ) ) {
						return $refund_components;
					}
					foreach ( array( 'gross', 'tax', 'shipping', 'fees' ) as $component ) {
						$components[ $component ] = max( 0, round( $components[ $component ] - $refund_components[ $component ], 2 ) );
					}
					$components['sales'] = max( 0, round( $components['gross'] - $components['tax'] - $components['shipping'] - $components['fees'], 2 ) );
				}
			}
			$source_type = 'wc_cancel_revenue';
			$entry_date = current_time( 'Y-m-d' );
			/* translators: %s: WooCommerce order number. */
			$description = sprintf( __( 'WooCommerce cancellation revenue reversal #%s', 'gshoping' ), $order->get_order_number() );
		}
		if ( is_wp_error( $components ) ) {
			return $components;
		}
		if ( 0 >= $components['gross'] ) {
			return 0;
		}
		return self::post_woocommerce_revenue_entry(
			$order,
			$components,
			$source_type,
			$source_id,
			'gshoping-wc-' . $kind . '-revenue-' . $source_id,
			$description,
			true,
			$entry_date
		);
	}

	/**
	 * Move an online order receivable into its payment clearing account.
	 *
	 * @param int $order_id WooCommerce order ID.
	 * @return int|WP_Error Journal ID, zero when no receivable is outstanding, or error.
	 */
	public static function post_woocommerce_payment_settlement( $order_id ) {
		$order = wc_get_order( absint( $order_id ) );
		if ( ! $order instanceof WC_Order || 'gshoping_pos' === $order->get_created_via() || ! $order->is_paid() ) {
			return 0;
		}
		$revenue_journal_id = absint( $order->get_meta( '_gshoping_accounting_revenue_journal_id', true ) );
		if ( ! $revenue_journal_id ) {
			return 0;
		}
		$revenue_entry = self::get_entry( $revenue_journal_id );
		if ( ! $revenue_entry || empty( $revenue_entry->lines ) ) {
			return new WP_Error( 'gshoping_wc_settlement_revenue_missing', __( 'The original WooCommerce revenue journal could not be found.', 'gshoping' ) );
		}
		$receivable_amount = 0.0;
		foreach ( $revenue_entry->lines as $line ) {
			if ( '1100' === $line->account_code ) {
				$receivable_amount += (float) $line->debit - (float) $line->credit;
			}
		}
		$receivable_amount = round( $receivable_amount, 2 );
		$payment_code = self::get_woocommerce_payment_account_code( $order );
		if ( $receivable_amount <= 0 || '1100' === $payment_code ) {
			return 0;
		}

		global $wpdb;
		$account_table = $wpdb->prefix . 'gshoping_accounts';
		$account_ids = array();
		foreach ( array( '1100', $payment_code ) as $code ) {
			$account_ids[ $code ] = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT id FROM %i WHERE account_code = %s AND is_active = 1',
					$account_table,
					$code
				)
			);
			if ( ! $account_ids[ $code ] ) {
				return new WP_Error( 'gshoping_wc_settlement_account_missing', __( 'The receivable or payment clearing account is missing or inactive.', 'gshoping' ) );
			}
		}
		$lines = array(
			array(
				'account_id' => (int) $account_ids[ $payment_code ],
				'debit'      => wc_format_decimal( $receivable_amount, 2 ),
				'credit'     => '0.00',
				'memo'       => 'WooCommerce payment received',
			),
			array(
				'account_id' => (int) $account_ids['1100'],
				'debit'      => '0.00',
				'credit'     => wc_format_decimal( $receivable_amount, 2 ),
				'memo'       => 'Clear WooCommerce accounts receivable',
			),
		);
		$paid_date = $order->get_date_paid();
		$entry_date = $paid_date ? $paid_date->date( 'Y-m-d' ) : current_time( 'Y-m-d' );
		return self::create_entry(
			array(
				'entry_date'      => $entry_date,
				'description'     => sprintf(
					/* translators: %s: WooCommerce order number. */
					__( 'WooCommerce payment settlement #%s', 'gshoping' ),
					$order->get_order_number()
				),
				'idempotency_key' => 'gshoping-wc-payment-settlement-' . $order->get_id(),
				'source_type'     => 'wc_payment_settlement',
				'source_id'       => $order->get_id(),
				'lines'           => $lines,
			),
			true
		);
	}

	/**
	 * Build the net sales, shipping, fee, tax and gross order amounts.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @return array|WP_Error Revenue components.
	 */
	private static function get_woocommerce_order_revenue_components( $order ) {
		$gross = round( (float) $order->get_total(), 2 );
		$tax = round( (float) $order->get_total_tax(), 2 );
		$shipping = round( (float) $order->get_shipping_total(), 2 );
		$fees = 0.0;
		foreach ( $order->get_items( 'fee' ) as $fee_item ) {
			$fees += (float) $fee_item->get_total();
		}
		$fees = round( $fees, 2 );
		$sales = round( $gross - $tax - $shipping - $fees, 2 );
		if ( $gross < 0 || $tax < 0 || $shipping < 0 || $fees < 0 || $sales < 0 ) {
			return new WP_Error( 'gshoping_wc_revenue_amount_invalid', __( 'WooCommerce order revenue components are invalid or negative.', 'gshoping' ) );
		}
		return array(
			'gross'    => $gross,
			'sales'    => $sales,
			'shipping' => $shipping,
			'fees'     => $fees,
			'tax'      => $tax,
		);
	}

	/**
	 * Build the revenue components of a WooCommerce refund.
	 *
	 * @param WC_Order_Refund $refund WooCommerce refund.
	 * @return array|WP_Error Refund components.
	 */
	private static function get_woocommerce_refund_revenue_components( $refund ) {
		$gross = round( abs( (float) $refund->get_amount() ), 2 );
		$tax = round( abs( (float) $refund->get_total_tax() ), 2 );
		$shipping = 0.0;
		foreach ( $refund->get_items( 'shipping' ) as $shipping_item ) {
			$shipping += abs( (float) $shipping_item->get_total() );
		}
		$fees = 0.0;
		foreach ( $refund->get_items( 'fee' ) as $fee_item ) {
			$fees += abs( (float) $fee_item->get_total() );
		}
		$shipping = round( $shipping, 2 );
		$fees = round( $fees, 2 );
		$sales = round( $gross - $tax - $shipping - $fees, 2 );
		if ( $gross < 0 || $tax > $gross || $shipping > $gross || $fees > $gross || $sales < 0 ) {
			return new WP_Error( 'gshoping_wc_refund_amount_invalid', __( 'WooCommerce refund revenue components are invalid.', 'gshoping' ) );
		}
		return array(
			'gross'    => $gross,
			'sales'    => $sales,
			'shipping' => $shipping,
			'fees'     => $fees,
			'tax'      => $tax,
		);
	}

	/**
	 * Create a balanced WooCommerce revenue or revenue-reversal journal.
	 *
	 * @param WC_Order $order Parent WooCommerce order.
	 * @param array    $components Revenue components.
	 * @param string   $source_type Journal source type.
	 * @param int      $source_id Journal source ID.
	 * @param string   $idempotency_key Unique journal key.
	 * @param string   $description Journal description.
	 * @param bool     $reverse Whether this is a refund/cancellation.
	 * @param string   $entry_date Accounting date.
	 * @return int|WP_Error Journal ID or error.
	 */
	private static function post_woocommerce_revenue_entry( $order, $components, $source_type, $source_id, $idempotency_key, $description, $reverse, $entry_date ) {
		$gross = round( (float) $components['gross'], 2 );
		$sales = round( (float) $components['sales'], 2 );
		$shipping = round( (float) $components['shipping'], 2 );
		$fees = round( (float) $components['fees'], 2 );
		$tax = round( (float) $components['tax'], 2 );
		if ( $gross <= 0 || abs( $gross - $sales - $shipping - $fees - $tax ) > 0.01 ) {
			return new WP_Error( 'gshoping_wc_revenue_unbalanced', __( 'WooCommerce revenue components do not balance to the order or refund total.', 'gshoping' ) );
		}
		$payment_code = self::get_woocommerce_payment_account_code( $order );
		$account_codes = array( $payment_code );
		if ( $reverse ) {
			$account_codes = array_merge( $account_codes, array( '4100', '4200', '4300', '2100' ) );
		} else {
			$account_codes = array_merge( $account_codes, array( '4000', '4200', '4300', '2100' ) );
		}
		global $wpdb;
		$account_table = $wpdb->prefix . 'gshoping_accounts';
		$account_ids = array();
		foreach ( array_unique( $account_codes ) as $code ) {
			$needs_account = $code === $payment_code || ( '4000' === $code && $sales > 0 ) || ( '4100' === $code && $sales > 0 ) || ( '4200' === $code && $shipping > 0 ) || ( '4300' === $code && $fees > 0 ) || ( '2100' === $code && $tax > 0 );
			if ( ! $needs_account ) {
				continue;
			}
			$account_ids[ $code ] = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT id FROM %i WHERE account_code = %s AND is_active = 1',
					$account_table,
					$code
				)
			);
			if ( ! $account_ids[ $code ] ) {
				return new WP_Error( 'gshoping_wc_revenue_account_missing', __( 'A required WooCommerce revenue, tax or payment account is missing or inactive.', 'gshoping' ) );
			}
		}
		$lines = array();
		if ( $reverse ) {
			$reverse_lines = array(
				'4100' => array( $sales, 'WooCommerce sales return' ),
				'4200' => array( $shipping, 'WooCommerce shipping income reversal' ),
				'4300' => array( $fees, 'WooCommerce fee income reversal' ),
				'2100' => array( $tax, 'WooCommerce tax payable reversal' ),
			);
			foreach ( $reverse_lines as $code => $line ) {
				if ( $line[0] > 0 ) {
					$lines[] = array(
						'account_id' => (int) $account_ids[ $code ],
						'debit'      => wc_format_decimal( $line[0], 2 ),
						'credit'     => '0.00',
						'memo'       => $line[1],
					);
				}
			}
			$lines[] = array(
				'account_id' => (int) $account_ids[ $payment_code ],
				'debit'      => '0.00',
				'credit'     => wc_format_decimal( $gross, 2 ),
				'memo'       => 'WooCommerce refund or cancellation clearing',
			);
		} else {
			$lines[] = array(
				'account_id' => (int) $account_ids[ $payment_code ],
				'debit'      => wc_format_decimal( $gross, 2 ),
				'credit'     => '0.00',
				'memo'       => 'WooCommerce payment or receivable',
			);
			$sale_lines = array(
				'4000' => array( $sales, 'WooCommerce sales revenue' ),
				'4200' => array( $shipping, 'WooCommerce shipping income' ),
				'4300' => array( $fees, 'WooCommerce other sales income' ),
				'2100' => array( $tax, 'WooCommerce tax payable - verify local treatment' ),
			);
			foreach ( $sale_lines as $code => $line ) {
				if ( $line[0] > 0 ) {
					$lines[] = array(
						'account_id' => (int) $account_ids[ $code ],
						'debit'      => '0.00',
						'credit'     => wc_format_decimal( $line[0], 2 ),
						'memo'       => $line[1],
					);
				}
			}
		}
		return self::create_entry(
			array(
				'entry_date'      => $entry_date,
				'description'     => $description,
				'idempotency_key' => $idempotency_key,
				'source_type'     => $source_type,
				'source_id'       => absint( $source_id ),
				'lines'           => $lines,
			),
			true
		);
	}

	/**
	 * Choose a default clearing account for a WooCommerce payment method.
	 *
	 * A filter allows a gateway-specific account mapping without changing
	 * WooCommerce or Gshoping core code.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @return string Account code.
	 */
	private static function get_woocommerce_payment_account_code( $order ) {
		$method = sanitize_key( $order->get_payment_method() );
		$default = '1100';
		if ( 'cod' === $method ) {
			$default = $order->get_date_paid() ? '1000' : '1100';
		} elseif ( $order->is_paid() ) {
			if ( 'bacs' === $method ) {
				$default = '1010';
			} elseif ( 'cheque' === $method ) {
				$default = '1030';
			} else {
				$default = '1020';
			}
		}
		$account_code = apply_filters( 'gshoping_woocommerce_payment_account_code', $default, $order );
		$account_code = is_string( $account_code ) ? $account_code : $default;
		return preg_match( '/^[0-9]{4}$/', $account_code ) ? $account_code : $default;
	}


	/**
	 * Reverse a posted entry once, using opposite debit/credit lines.
	 *
	 * @param int    $entry_id Original journal ID.
	 * @param string $request_key Unique reversal request key.
	 * @param string $date Reversal date.
	 * @return int|WP_Error
	 */
	public static function reverse_entry( $entry_id, $request_key, $date ) {
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			return new WP_Error( 'gshoping_journal_forbidden', __( 'You do not have permission to reverse journal entries.', 'gshoping' ) );
		}
		$entry = self::get_entry( absint( $entry_id ) );
		if ( ! $entry || 'posted' !== $entry->status ) {
			return new WP_Error( 'gshoping_journal_reversal_missing', __( 'The posted journal entry to reverse was not found.', 'gshoping' ) );
		}
		$lines = array();
		foreach ( $entry->lines as $line ) {
			$lines[] = array(
				'account_id' => (int) $line->account_id,
				'debit'      => $line->credit,
				'credit'     => $line->debit,
				'memo'       => $line->memo,
			);
		}
		return self::post_entry(
			array(
				'entry_date'      => $date,
				/* translators: %s: The original journal entry number. */
				'description'     => sprintf( __( 'Reversal of %s', 'gshoping' ), $entry->entry_number ),
				'idempotency_key' => $request_key,
				'source_type'     => 'reversal',
				'source_id'       => absint( $entry_id ),
				'reversal_of'     => absint( $entry_id ),
				'lines'           => $lines,
			)
		);
	}

	/**
	 * Fetch one journal entry and its lines.
	 *
	 * @param int $entry_id Journal ID.
	 * @return object|null
	 */
	public static function get_entry( $entry_id ) {
		global $wpdb;
		$entries = $wpdb->prefix . 'gshoping_journal_entries';
		$lines = $wpdb->prefix . 'gshoping_journal_lines';
		$accounts = $wpdb->prefix . 'gshoping_accounts';
		$entry = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %d',
				$entries,
				absint( $entry_id )
			)
		);
		if ( ! $entry ) {
			return null;
		}
		$entry->lines = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT l.*, a.account_code, a.name AS account_name
				FROM %i l INNER JOIN %i a ON a.id = l.account_id
				WHERE l.entry_id = %d ORDER BY l.line_number ASC',
				$lines,
				$accounts,
				$entry->id
			)
		);
		$entry->reversed_by_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE reversal_of = %d',
				$entries,
				$entry->id
			)
		);
		return $entry;
	}

	/**
	 * Fetch recent journal entries.
	 *
	 * @param int $limit Maximum rows.
	 * @return array
	 */
	public static function get_recent_entries( $limit = 30 ) {
		global $wpdb;
		$table = $wpdb->prefix . 'gshoping_journal_entries';
		$limit = min( 100, max( 1, absint( $limit ) ) );
		return $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i ORDER BY entry_date DESC, id DESC LIMIT %d',
				$table,
				$limit
			)
		);
	}

	/**
	 * Return account balances and trial-balance totals from posted entries only.
	 *
	 * @return array
	 */
	public static function get_trial_balance() {
		global $wpdb;
		$accounts = $wpdb->prefix . 'gshoping_accounts';
		$lines = $wpdb->prefix . 'gshoping_journal_lines';
		$entries = $wpdb->prefix . 'gshoping_journal_entries';
		return $wpdb->get_results(
			$wpdb->prepare(
				'SELECT a.id, a.account_code, a.name, a.account_type,
					COALESCE(t.debit_total, 0.00) AS debit_total,
					COALESCE(t.credit_total, 0.00) AS credit_total
				FROM %i a
				LEFT JOIN (
					SELECT l.account_id, SUM(l.debit) AS debit_total, SUM(l.credit) AS credit_total
					FROM %i l INNER JOIN %i e ON e.id = l.entry_id
					WHERE e.status = %s
					GROUP BY l.account_id
				) t ON t.account_id = a.id
				WHERE a.is_active = 1
				ORDER BY a.account_code ASC',
				$accounts,
				$lines,
				$entries,
				'posted'
			)
		);
	}

	/**
	 * Fetch account activity with an opening and running balance.
	 *
	 * @param int    $account_id Account ID.
	 * @param string $from_date Inclusive start date.
	 * @param string $to_date Inclusive end date.
	 * @return array|WP_Error
	 */
	public static function get_general_ledger( $account_id, $from_date, $to_date ) {
		global $wpdb;
		$from_date = self::text_value( $from_date );
		$to_date = self::text_value( $to_date );
		$from = DateTime::createFromFormat( '!Y-m-d', $from_date );
		$to = DateTime::createFromFormat( '!Y-m-d', $to_date );
		if ( ! $from || $from->format( 'Y-m-d' ) !== $from_date || ! $to || $to->format( 'Y-m-d' ) !== $to_date || $from_date > $to_date ) {
			return new WP_Error( 'gshoping_ledger_date_invalid', __( 'Choose a valid date range.', 'gshoping' ) );
		}
		$account = self::get_account( absint( $account_id ) );
		if ( ! $account ) {
			return new WP_Error( 'gshoping_ledger_account_missing', __( 'Choose an existing account.', 'gshoping' ) );
		}
		$entries = $wpdb->prefix . 'gshoping_journal_entries';
		$lines = $wpdb->prefix . 'gshoping_journal_lines';
		$opening = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT COALESCE(SUM(l.debit), 0.00) AS debit_total, COALESCE(SUM(l.credit), 0.00) AS credit_total
				FROM %i l INNER JOIN %i e ON e.id = l.entry_id
				WHERE l.account_id = %d AND e.status = %s AND e.entry_date < %s',
				$lines,
				$entries,
				absint( $account_id ),
				'posted',
				$from_date
			)
		);
		$opening_debit = self::parse_amount( $opening ? $opening->debit_total : '0' );
		$opening_credit = self::parse_amount( $opening ? $opening->credit_total : '0' );
		$opening_balance = 'debit' === $account->normal_balance ? $opening_debit['cents'] - $opening_credit['cents'] : $opening_credit['cents'] - $opening_debit['cents'];
		$activity = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT e.id AS entry_id, e.entry_number, e.entry_date, e.description, l.line_number, l.memo, l.debit, l.credit
				FROM %i l INNER JOIN %i e ON e.id = l.entry_id
				WHERE l.account_id = %d AND e.status = %s AND e.entry_date >= %s AND e.entry_date <= %s
				ORDER BY e.entry_date ASC, e.id ASC, l.line_number ASC',
				$lines,
				$entries,
				absint( $account_id ),
				'posted',
				$from_date,
				$to_date
			)
		);
		$running_balance = $opening_balance;
		foreach ( $activity as $line ) {
			$debit = self::parse_amount( $line->debit );
			$credit = self::parse_amount( $line->credit );
			$running_balance += 'debit' === $account->normal_balance ? $debit['cents'] - $credit['cents'] : $credit['cents'] - $debit['cents'];
			$line->running_balance = self::cents_to_decimal( $running_balance );
		}
		return array(
			'account'         => $account,
			'opening_balance' => self::cents_to_decimal( $opening_balance ),
			'lines'           => $activity,
			'closing_balance' => self::cents_to_decimal( $running_balance ),
		);
	}

	/**
	 * Fetch posted account totals for a date range.
	 *
	 * @param array  $types Account types to include.
	 * @param string $to_date Inclusive end date.
	 * @param string $from_date Optional inclusive start date.
	 * @return array
	 */
	private static function get_report_totals( $types, $to_date, $from_date = '' ) {
		global $wpdb;
		$accounts = $wpdb->prefix . 'gshoping_accounts';
		$lines = $wpdb->prefix . 'gshoping_journal_lines';
		$entries = $wpdb->prefix . 'gshoping_journal_entries';
		$types = array_pad( array_slice( array_values( $types ), 0, 5 ), 5, '__none__' );
		return $wpdb->get_results(
			$wpdb->prepare(
				'SELECT a.id, a.account_code, a.name, a.account_type, a.normal_balance,
					COALESCE(SUM(l.debit), 0.00) AS debit_total, COALESCE(SUM(l.credit), 0.00) AS credit_total
				FROM %i a
				INNER JOIN %i l ON l.account_id = a.id
				INNER JOIN %i e ON e.id = l.entry_id
				WHERE e.status = %s AND e.entry_date <= %s
					AND ( %s = \'\' OR e.entry_date >= %s )
					AND a.account_type IN (%s, %s, %s, %s, %s)
				GROUP BY a.id ORDER BY a.account_code ASC',
				array_merge(
					array( $accounts, $lines, $entries, 'posted', $to_date, $from_date, $from_date ),
					$types
				)
			)
		);
	}

	/**
	 * Build a cash-flow summary from posted cash and cash-equivalent ledger activity.
	 *
	 * Includes active 10xx asset accounts (cash, bank and clearing accounts).
	 * This is a direct-cash movement summary, not an indirect statutory cash-flow statement.
	 *
	 * @param string $from_date Inclusive start date.
	 * @param string $to_date Inclusive end date.
	 * @return array|WP_Error
	 */
	public static function get_cash_flow_summary( $from_date, $to_date ) {
		global $wpdb;
		$from_date = self::text_value( $from_date );
		$to_date = self::text_value( $to_date );
		$from = DateTime::createFromFormat( '!Y-m-d', $from_date );
		$to = DateTime::createFromFormat( '!Y-m-d', $to_date );
		if ( ! $from || $from->format( 'Y-m-d' ) !== $from_date || ! $to || $to->format( 'Y-m-d' ) !== $to_date || $from_date > $to_date ) {
			return new WP_Error( 'gshoping_cash_flow_date_invalid', __( 'Choose a valid cash-flow date range.', 'gshoping' ) );
		}
		$accounts = $wpdb->prefix . 'gshoping_accounts';
		$lines = $wpdb->prefix . 'gshoping_journal_lines';
		$entries = $wpdb->prefix . 'gshoping_journal_entries';
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				' SELECT a.id, a.account_code, a.name,
					COALESCE(SUM(CASE WHEN e.entry_date < %s THEN l.debit ELSE 0 END), 0.00) AS opening_debit,
					COALESCE(SUM(CASE WHEN e.entry_date < %s THEN l.credit ELSE 0 END), 0.00) AS opening_credit,
					COALESCE(SUM(CASE WHEN e.entry_date >= %s AND e.entry_date <= %s THEN l.debit ELSE 0 END), 0.00) AS period_in,
					COALESCE(SUM(CASE WHEN e.entry_date >= %s AND e.entry_date <= %s THEN l.credit ELSE 0 END), 0.00) AS period_out
				FROM %i a
				LEFT JOIN %i l ON l.account_id = a.id
				LEFT JOIN %i e ON e.id = l.entry_id AND e.status = %s AND e.entry_date <= %s
				WHERE a.is_active = 1 AND a.account_type = %s AND a.account_code REGEXP %s
				GROUP BY a.id ORDER BY a.account_code ASC',
				$from_date,
				$from_date,
				$from_date,
				$to_date,
				$from_date,
				$to_date,
				$accounts,
				$lines,
				$entries,
				'posted',
				$to_date,
				'asset',
				'^10[0-9]{2}$'
			)
		);
		$opening = 0;
		$inflows = 0;
		$outflows = 0;
		foreach ( $rows as $row ) {
			$opening_debit = self::parse_amount( $row->opening_debit );
			$opening_credit = self::parse_amount( $row->opening_credit );
			$in = self::parse_amount( $row->period_in );
			$out = self::parse_amount( $row->period_out );
			$row->opening_balance = self::cents_to_decimal( $opening_debit['cents'] - $opening_credit['cents'] );
			$row->inflows = self::cents_to_decimal( $in['cents'] );
			$row->outflows = self::cents_to_decimal( $out['cents'] );
			$row->closing_balance = self::cents_to_decimal( $opening_debit['cents'] - $opening_credit['cents'] + $in['cents'] - $out['cents'] );
			$opening += $opening_debit['cents'] - $opening_credit['cents'];
			$inflows += $in['cents'];
			$outflows += $out['cents'];
		}
		return array(
			'from_date' => $from_date,
			'to_date' => $to_date,
			'accounts' => $rows,
			'opening_balance' => self::cents_to_decimal( $opening ),
			'inflows' => self::cents_to_decimal( $inflows ),
			'outflows' => self::cents_to_decimal( $outflows ),
			'net_change' => self::cents_to_decimal( $inflows - $outflows ),
			'closing_balance' => self::cents_to_decimal( $opening + $inflows - $outflows ),
		);
	}

	/**
	 * Build an income statement for a date range.
	 *
	 * @param string $from_date Inclusive start date.
	 * @param string $to_date Inclusive end date.
	 * @return array|WP_Error
	 */
	public static function get_income_statement( $from_date, $to_date ) {
		$from_date = self::text_value( $from_date );
		$to_date = self::text_value( $to_date );
		$from = DateTime::createFromFormat( '!Y-m-d', $from_date );
		$to = DateTime::createFromFormat( '!Y-m-d', $to_date );
		if ( ! $from || $from->format( 'Y-m-d' ) !== $from_date || ! $to || $to->format( 'Y-m-d' ) !== $to_date || $from_date > $to_date ) {
			return new WP_Error( 'gshoping_income_date_invalid', __( 'Choose a valid income statement date range.', 'gshoping' ) );
		}
		$totals = self::get_report_totals( array( 'income', 'expense' ), $to_date, $from_date );
		$income = array();
		$expenses = array();
		$income_total = 0;
		$expense_total = 0;
		foreach ( $totals as $row ) {
			$debit = self::parse_amount( $row->debit_total );
			$credit = self::parse_amount( $row->credit_total );
			if ( 'income' === $row->account_type ) {
				$amount = $credit['cents'] - $debit['cents'];
				$income_total += $amount;
				$row->amount = self::cents_to_decimal( $amount );
				$income[] = $row;
			} else {
				$amount = $debit['cents'] - $credit['cents'];
				$expense_total += $amount;
				$row->amount = self::cents_to_decimal( $amount );
				$expenses[] = $row;
			}
		}
		return array(
			'from_date'     => $from_date,
			'to_date'       => $to_date,
			'income'        => $income,
			'expenses'      => $expenses,
			'income_total'  => self::cents_to_decimal( $income_total ),
			'expense_total' => self::cents_to_decimal( $expense_total ),
			'net_income'    => self::cents_to_decimal( $income_total - $expense_total ),
		);
	}

	/**
	 * Build a balance sheet including unclosed current earnings.
	 *
	 * @param string $as_of_date Inclusive reporting date.
	 * @return array|WP_Error
	 */
	public static function get_balance_sheet( $as_of_date ) {
		$as_of_date = self::text_value( $as_of_date );
		$date = DateTime::createFromFormat( '!Y-m-d', $as_of_date );
		if ( ! $date || $date->format( 'Y-m-d' ) !== $as_of_date ) {
			return new WP_Error( 'gshoping_balance_date_invalid', __( 'Choose a valid balance sheet date.', 'gshoping' ) );
		}
		$totals = self::get_report_totals( array( 'asset', 'liability', 'equity', 'income', 'expense' ), $as_of_date );
		$assets = array();
		$liabilities = array();
		$equity = array();
		$asset_total = 0;
		$liability_total = 0;
		$equity_total = 0;
		$income_total = 0;
		$expense_total = 0;
		foreach ( $totals as $row ) {
			$debit = self::parse_amount( $row->debit_total );
			$credit = self::parse_amount( $row->credit_total );
			if ( 'asset' === $row->account_type ) {
				$amount = $debit['cents'] - $credit['cents'];
				$asset_total += $amount;
				$row->amount = self::cents_to_decimal( $amount );
				$assets[] = $row;
			} elseif ( 'liability' === $row->account_type ) {
				$amount = $credit['cents'] - $debit['cents'];
				$liability_total += $amount;
				$row->amount = self::cents_to_decimal( $amount );
				$liabilities[] = $row;
			} elseif ( 'equity' === $row->account_type ) {
				$amount = $credit['cents'] - $debit['cents'];
				$equity_total += $amount;
				$row->amount = self::cents_to_decimal( $amount );
				$equity[] = $row;
			} elseif ( 'income' === $row->account_type ) {
				$income_total += $credit['cents'] - $debit['cents'];
			} elseif ( 'expense' === $row->account_type ) {
				$expense_total += $debit['cents'] - $credit['cents'];
			}
		}
		$unclosed_earnings = $income_total - $expense_total;
		$liabilities_and_equity = $liability_total + $equity_total + $unclosed_earnings;
		return array(
			'as_of_date'               => $as_of_date,
			'assets'                   => $assets,
			'liabilities'              => $liabilities,
			'equity'                   => $equity,
			'asset_total'              => self::cents_to_decimal( $asset_total ),
			'liability_total'          => self::cents_to_decimal( $liability_total ),
			'equity_total'             => self::cents_to_decimal( $equity_total ),
			'unclosed_earnings'        => self::cents_to_decimal( $unclosed_earnings ),
			'liabilities_and_equity'   => self::cents_to_decimal( $liabilities_and_equity ),
			'is_balanced'              => $asset_total === $liabilities_and_equity,
		);
	}

	/**
	 * Register accounting administration.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 40 );
		add_action( 'admin_post_gshoping_post_journal_entry', array( __CLASS__, 'handle_post' ) );
		add_action( 'admin_post_gshoping_record_simple_transaction', array( __CLASS__, 'handle_simple_transaction' ) );
		add_action( 'admin_post_gshoping_create_account', array( __CLASS__, 'handle_create_account' ) );
		add_action( 'admin_post_gshoping_update_account', array( __CLASS__, 'handle_update_account' ) );
		add_action( 'admin_post_gshoping_reverse_journal_entry', array( __CLASS__, 'handle_reverse' ) );
	}

	/**
	 * Add the accounting page below Gshoping.
	 */
	public static function menu() {
		add_submenu_page(
			'gshoping',
			__( 'Accounting', 'gshoping' ),
			__( 'Accounting', 'gshoping' ),
			'gshoping_manage_accounting',
			'gshoping-accounting',
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Handle a simple income or expense form submission.
	 */
	public static function handle_simple_transaction() {
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			wp_die( esc_html__( 'You do not have permission to record income or expenses.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'gshoping_record_simple_transaction' );
		$raw = isset( $_POST ) ? map_deep( wp_unslash( $_POST ), 'sanitize_text_field' ) : array();
		$result = self::post_expense_or_income(
			array(
				'type'                => isset( $raw['type'] ) ? $raw['type'] : '',
				'entry_date'          => isset( $raw['entry_date'] ) ? $raw['entry_date'] : '',
				'description'         => isset( $raw['description'] ) ? $raw['description'] : '',
				'amount'              => isset( $raw['amount'] ) ? $raw['amount'] : '',
				'category_account_id' => isset( $raw['category_account_id'] ) ? $raw['category_account_id'] : 0,
				'payment_account_id'  => isset( $raw['payment_account_id'] ) ? $raw['payment_account_id'] : 0,
				'memo'                => isset( $raw['memo'] ) ? $raw['memo'] : '',
				'idempotency_key'     => isset( $raw['idempotency_key'] ) ? $raw['idempotency_key'] : '',
			)
		);
		$redirect = add_query_arg(
			array(
				'page'        => 'gshoping-accounting',
				'simple_txn'  => is_wp_error( $result ) ? 'error' : 'saved',
				'entry_id'    => is_wp_error( $result ) ? 0 : absint( $result ),
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Handle manual journal posting.
	 */
	public static function handle_post() {
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			wp_die( esc_html__( 'You do not have permission to post journal entries.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'gshoping_post_journal_entry' );
		$raw = isset( $_POST ) ? map_deep( wp_unslash( $_POST ), 'sanitize_text_field' ) : array();
		$lines = array();
		$account_ids = isset( $raw['line_account'] ) && is_array( $raw['line_account'] ) ? $raw['line_account'] : array();
		$debits = isset( $raw['line_debit'] ) && is_array( $raw['line_debit'] ) ? $raw['line_debit'] : array();
		$credits = isset( $raw['line_credit'] ) && is_array( $raw['line_credit'] ) ? $raw['line_credit'] : array();
		$memos = isset( $raw['line_memo'] ) && is_array( $raw['line_memo'] ) ? $raw['line_memo'] : array();
		foreach ( $account_ids as $index => $account_id ) {
			$lines[] = array(
				'account_id' => absint( $account_id ),
				'debit'      => isset( $debits[ $index ] ) ? $debits[ $index ] : '0',
				'credit'     => isset( $credits[ $index ] ) ? $credits[ $index ] : '0',
				'memo'       => isset( $memos[ $index ] ) ? $memos[ $index ] : '',
			);
		}
		$result = self::post_entry(
			array(
				'entry_date'      => isset( $raw['entry_date'] ) ? $raw['entry_date'] : '',
				'description'     => isset( $raw['description'] ) ? $raw['description'] : '',
				'idempotency_key' => isset( $raw['idempotency_key'] ) ? $raw['idempotency_key'] : '',
				'source_type'     => 'manual',
				'lines'           => $lines,
			)
		);
		$redirect = add_query_arg(
			array(
				'page'     => 'gshoping-accounting',
				'journal'  => is_wp_error( $result ) ? 'error' : 'posted',
				'entry_id' => is_wp_error( $result ) ? 0 : $result,
				'error'    => is_wp_error( $result ) ? $result->get_error_code() : '',
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Handle creation of a custom account.
	 */
	public static function handle_create_account() {
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage accounts.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'gshoping_create_account' );
		$raw = map_deep( wp_unslash( $_POST ), 'sanitize_text_field' );
		$result = self::create_account(
			array(
				'account_code'   => isset( $raw['account_code'] ) ? $raw['account_code'] : '',
				'name'           => isset( $raw['name'] ) ? $raw['name'] : '',
				'account_type'   => isset( $raw['account_type'] ) ? $raw['account_type'] : '',
				'normal_balance' => isset( $raw['normal_balance'] ) ? $raw['normal_balance'] : '',
			)
		);
		$redirect = add_query_arg(
			array(
				'page'        => 'gshoping-accounting',
				'account'     => is_wp_error( $result ) ? 'error' : 'saved',
				'account_id'  => is_wp_error( $result ) ? 0 : $result,
				'account_err' => is_wp_error( $result ) ? $result->get_error_code() : '',
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Handle editing a custom account.
	 */
	public static function handle_update_account() {
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage accounts.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		$raw = map_deep( wp_unslash( $_POST ), 'sanitize_text_field' );
		$account_id = isset( $raw['account_id'] ) ? absint( $raw['account_id'] ) : 0;
		check_admin_referer( 'gshoping_update_account_' . $account_id );
		$result = self::update_account(
			$account_id,
			array(
				'account_code'   => isset( $raw['account_code'] ) ? $raw['account_code'] : '',
				'name'           => isset( $raw['name'] ) ? $raw['name'] : '',
				'account_type'   => isset( $raw['account_type'] ) ? $raw['account_type'] : '',
				'normal_balance' => isset( $raw['normal_balance'] ) ? $raw['normal_balance'] : '',
				'is_active'      => isset( $raw['is_active'] ) ? $raw['is_active'] : '0',
			)
		);
		$redirect = add_query_arg(
			array(
				'page'        => 'gshoping-accounting',
				'account'     => is_wp_error( $result ) ? 'error' : 'updated',
				'account_id'  => $account_id,
				'account_err' => is_wp_error( $result ) ? $result->get_error_code() : '',
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Handle a full reversal of a posted journal entry.
	 */
	public static function handle_reverse() {
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			wp_die( esc_html__( 'You do not have permission to reverse journal entries.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		$raw = map_deep( wp_unslash( $_POST ), 'sanitize_text_field' );
		$entry_id = isset( $raw['entry_id'] ) ? absint( $raw['entry_id'] ) : 0;
		check_admin_referer( 'gshoping_reverse_journal_entry_' . $entry_id );
		$result = self::reverse_entry(
			$entry_id,
			isset( $raw['request_key'] ) ? $raw['request_key'] : '',
			isset( $raw['reversal_date'] ) ? $raw['reversal_date'] : ''
		);
		$redirect = add_query_arg(
			array(
				'page'     => 'gshoping-accounting',
				'entry_id' => $entry_id,
				'journal'  => is_wp_error( $result ) ? 'error' : 'reversed',
				'reversal_id' => is_wp_error( $result ) ? 0 : $result,
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Render chart of accounts, manual journal form and trial balance.
	 */
	public static function render_page() {
		global $wpdb;
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			wp_die( esc_html__( 'You do not have permission to view accounting.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		$accounts = self::get_accounts( true );
		$active_accounts = self::get_accounts();
		$account_types = array( 'asset', 'liability', 'equity', 'income', 'expense' );
		$entries = self::get_recent_entries( 25 );
		$trial_balance = self::get_trial_balance();
		$selected_id = isset( $_GET['entry_id'] ) ? absint( wp_unslash( $_GET['entry_id'] ) ) : 0;
		$selected_entry = $selected_id ? self::get_entry( $selected_id ) : null;
		$selected_account_id = isset( $_GET['account_id'] ) ? absint( wp_unslash( $_GET['account_id'] ) ) : 0;
		$selected_account = $selected_account_id ? self::get_account( $selected_account_id ) : null;
		$report_type = isset( $_GET['report'] ) ? sanitize_key( wp_unslash( $_GET['report'] ) ) : '';
		$report_from = isset( $_GET['report_from'] ) ? sanitize_text_field( wp_unslash( $_GET['report_from'] ) ) : current_time( 'Y-01-01' );
		$report_to = isset( $_GET['report_to'] ) ? sanitize_text_field( wp_unslash( $_GET['report_to'] ) ) : current_time( 'Y-m-d' );
		$ledger_account_id = isset( $_GET['ledger_account'] ) ? absint( wp_unslash( $_GET['ledger_account'] ) ) : 0;
		$balance_as_of = isset( $_GET['balance_as_of'] ) ? sanitize_text_field( wp_unslash( $_GET['balance_as_of'] ) ) : current_time( 'Y-m-d' );
		$general_ledger = 'general_ledger' === $report_type ? self::get_general_ledger( $ledger_account_id, $report_from, $report_to ) : null;
		$income_statement = 'income_statement' === $report_type ? self::get_income_statement( $report_from, $report_to ) : null;
		$balance_sheet = 'balance_sheet' === $report_type ? self::get_balance_sheet( $balance_as_of ) : null;
		$cash_flow = 'cash_flow' === $report_type ? self::get_cash_flow_summary( $report_from, $report_to ) : null;
		$account_has_entries = false;
		if ( $selected_account ) {
			$account_has_entries = (bool) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(*) FROM %i WHERE account_id = %d',
					$wpdb->prefix . 'gshoping_journal_lines',
					$selected_account_id
				)
			);
		}
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Accounting', 'gshoping' ); ?></h1>
			<div class="notice notice-info inline">
				<p><?php echo esc_html__( 'POS tender and revenue, POS returns, and known inventory cost/COGS for supported POS and online WooCommerce sales and returns are posted automatically when stock-cost history is complete. Supplier stock invoices post to Inventory and Accounts Payable; supplier payments post against Accounts Payable and the selected cash/bank method. Immediate cash/bank income and expense entries are also supported. Supplier credit notes and cash/bank statement reconciliation are not yet automated. A direct cash/bank movement summary is available; it is not an indirect statutory cash-flow statement. Statutory tax treatment still requires verification. These are management reports, not approved statutory filings; have an accountant verify the chart and tax treatment before relying on them.', 'gshoping' ); ?></p>
			</div>
			<?php if ( isset( $_GET['journal'] ) && 'posted' === sanitize_key( wp_unslash( $_GET['journal'] ) ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html__( 'Balanced journal entry posted.', 'gshoping' ); ?></p></div>
			<?php elseif ( isset( $_GET['journal'] ) && 'reversed' === sanitize_key( wp_unslash( $_GET['journal'] ) ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html__( 'A full reversal journal entry was posted.', 'gshoping' ); ?></p></div>
			<?php elseif ( isset( $_GET['journal'] ) && 'error' === sanitize_key( wp_unslash( $_GET['journal'] ) ) ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html__( 'Journal action was not completed. Check the entry, date and balanced amounts.', 'gshoping' ); ?></p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['account'] ) && in_array( sanitize_key( wp_unslash( $_GET['account'] ) ), array( 'saved', 'updated' ), true ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html__( 'Account information saved.', 'gshoping' ); ?></p></div>
			<?php elseif ( isset( $_GET['account'] ) && 'error' === sanitize_key( wp_unslash( $_GET['account'] ) ) ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html__( 'Account was not saved. Check the code, name and whether the account has posted history.', 'gshoping' ); ?></p></div>
			<?php endif; ?>

			<h2><?php echo esc_html__( 'Chart of accounts', 'gshoping' ); ?></h2>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php echo esc_html__( 'Code', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Account', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Type', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Normal balance', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Status', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Action', 'gshoping' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( $accounts as $account ) : ?>
					<?php
					$account_url = add_query_arg(
						array(
							'page'       => 'gshoping-accounting',
							'account_id' => $account->id,
						),
						admin_url( 'admin.php' )
					);
					?>
					<tr>
						<td><?php echo esc_html( $account->account_code ); ?></td>
						<td><?php echo esc_html( $account->name ); ?></td>
						<td><?php echo esc_html( ucfirst( $account->account_type ) ); ?></td>
						<td><?php echo esc_html( ucfirst( $account->normal_balance ) ); ?></td>
						<td><?php echo esc_html( (int) $account->is_active ? __( 'Active', 'gshoping' ) : __( 'Inactive', 'gshoping' ) ); ?></td>
						<td>
							<?php if ( ! (int) $account->is_system ) : ?>
								<a class="button button-small" href="<?php echo esc_url( $account_url ); ?>"><?php echo esc_html__( 'Edit', 'gshoping' ); ?></a>
							<?php else : ?>
								<?php echo esc_html__( 'System account', 'gshoping' ); ?>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>

			<h3><?php echo esc_html__( 'Add a custom account', 'gshoping' ); ?></h3>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="gshoping_create_account">
				<?php wp_nonce_field( 'gshoping_create_account' ); ?>
				<table class="form-table">
					<tbody>
						<tr>
							<th><label for="gshoping-new-account-code"><?php echo esc_html__( 'Account code', 'gshoping' ); ?></label></th>
							<td><input class="regular-text" id="gshoping-new-account-code" name="account_code" maxlength="30" required></td>
						</tr>
						<tr>
							<th><label for="gshoping-new-account-name"><?php echo esc_html__( 'Account name', 'gshoping' ); ?></label></th>
							<td><input class="regular-text" id="gshoping-new-account-name" name="name" maxlength="190" required></td>
						</tr>
						<tr>
							<th><label for="gshoping-new-account-type"><?php echo esc_html__( 'Account type', 'gshoping' ); ?></label></th>
							<td>
								<select id="gshoping-new-account-type" name="account_type">
									<option value="asset"><?php echo esc_html__( 'Asset', 'gshoping' ); ?></option>
									<option value="liability"><?php echo esc_html__( 'Liability', 'gshoping' ); ?></option>
									<option value="equity"><?php echo esc_html__( 'Equity', 'gshoping' ); ?></option>
									<option value="income"><?php echo esc_html__( 'Income', 'gshoping' ); ?></option>
									<option value="expense"><?php echo esc_html__( 'Expense', 'gshoping' ); ?></option>
								</select>
							</td>
						</tr>
						<tr>
							<th><label for="gshoping-new-account-balance"><?php echo esc_html__( 'Normal balance', 'gshoping' ); ?></label></th>
							<td>
								<select id="gshoping-new-account-balance" name="normal_balance">
									<option value="debit"><?php echo esc_html__( 'Debit', 'gshoping' ); ?></option>
									<option value="credit"><?php echo esc_html__( 'Credit', 'gshoping' ); ?></option>
								</select>
							</td>
						</tr>
					</tbody>
				</table>
				<?php submit_button( __( 'Add account', 'gshoping' ) ); ?>
			</form>

			<?php if ( $selected_account && ! (int) $selected_account->is_system ) : ?>
				<h3><?php echo esc_html__( 'Edit custom account', 'gshoping' ); ?></h3>
				<?php if ( $account_has_entries ) : ?>
					<div class="notice notice-info inline"><p><?php echo esc_html__( 'This account has posted journal activity. Its code, type and normal balance are locked to preserve historical meaning; only its name can change.', 'gshoping' ); ?></p></div>
				<?php endif; ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="gshoping_update_account">
					<input type="hidden" name="account_id" value="<?php echo esc_attr( $selected_account_id ); ?>">
					<?php wp_nonce_field( 'gshoping_update_account_' . $selected_account_id ); ?>
					<table class="form-table">
						<tbody>
							<tr>
								<th><label for="gshoping-edit-account-code"><?php echo esc_html__( 'Account code', 'gshoping' ); ?></label></th>
								<td><input class="regular-text" id="gshoping-edit-account-code" name="account_code" value="<?php echo esc_attr( $selected_account->account_code ); ?>" maxlength="30" <?php disabled( $account_has_entries ); ?>></td>
							</tr>
							<tr>
								<th><label for="gshoping-edit-account-name"><?php echo esc_html__( 'Account name', 'gshoping' ); ?></label></th>
								<td><input class="regular-text" id="gshoping-edit-account-name" name="name" value="<?php echo esc_attr( $selected_account->name ); ?>" maxlength="190" required></td>
							</tr>
							<tr>
								<th><label for="gshoping-edit-account-type"><?php echo esc_html__( 'Account type', 'gshoping' ); ?></label></th>
								<td>
									<select id="gshoping-edit-account-type" name="account_type" <?php disabled( $account_has_entries ); ?>>
										<?php foreach ( $account_types as $type ) : ?>
											<option value="<?php echo esc_attr( $type ); ?>" <?php selected( $selected_account->account_type, $type ); ?>><?php echo esc_html( ucfirst( $type ) ); ?></option>
										<?php endforeach; ?>
									</select>
									<?php if ( $account_has_entries ) : ?>
										<input type="hidden" name="account_type" value="<?php echo esc_attr( $selected_account->account_type ); ?>">
									<?php endif; ?>
								</td>
							</tr>
							<tr>
								<th><label for="gshoping-edit-account-balance"><?php echo esc_html__( 'Normal balance', 'gshoping' ); ?></label></th>
								<td>
									<select id="gshoping-edit-account-balance" name="normal_balance" <?php disabled( $account_has_entries ); ?>>
										<option value="debit" <?php selected( $selected_account->normal_balance, 'debit' ); ?>><?php echo esc_html__( 'Debit', 'gshoping' ); ?></option>
										<option value="credit" <?php selected( $selected_account->normal_balance, 'credit' ); ?>><?php echo esc_html__( 'Credit', 'gshoping' ); ?></option>
									</select>
									<?php if ( $account_has_entries ) : ?>
										<input type="hidden" name="normal_balance" value="<?php echo esc_attr( $selected_account->normal_balance ); ?>">
									<?php endif; ?>
								</td>
							</tr>
							<tr>
								<th><label for="gshoping-edit-account-active"><?php echo esc_html__( 'Status', 'gshoping' ); ?></label></th>
								<td>
									<select id="gshoping-edit-account-active" name="is_active" <?php disabled( $account_has_entries ); ?>>
										<option value="1" <?php selected( (int) $selected_account->is_active, 1 ); ?>><?php echo esc_html__( 'Active', 'gshoping' ); ?></option>
										<option value="0" <?php selected( (int) $selected_account->is_active, 0 ); ?>><?php echo esc_html__( 'Inactive', 'gshoping' ); ?></option>
									</select>
									<?php if ( $account_has_entries ) : ?>
										<input type="hidden" name="is_active" value="1">
									<?php endif; ?>
								</td>
							</tr>
						</tbody>
					</table>
					<?php submit_button( __( 'Save account', 'gshoping' ) ); ?>
				</form>
			<?php endif; ?>

			<?php if ( isset( $_GET['simple_txn'] ) && 'saved' === sanitize_key( wp_unslash( $_GET['simple_txn'] ) ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html__( 'Income or expense transaction posted.', 'gshoping' ); ?></p></div>
			<?php elseif ( isset( $_GET['simple_txn'] ) && 'error' === sanitize_key( wp_unslash( $_GET['simple_txn'] ) ) ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html__( 'Transaction was not saved. Check its type, category, amount and payment account.', 'gshoping' ); ?></p></div>
			<?php endif; ?>

			<h2><?php echo esc_html__( 'Record income or expense', 'gshoping' ); ?></h2>
			<p><?php echo esc_html__( 'Use this form for cash or bank transactions only. Credit purchases, supplier invoices, payroll and tax adjustments need their dedicated workflows or accountant review.', 'gshoping' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="gshoping_record_simple_transaction">
				<input type="hidden" name="idempotency_key" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
				<?php wp_nonce_field( 'gshoping_record_simple_transaction' ); ?>
				<table class="form-table">
					<tbody>
						<tr>
							<th><label for="gshoping-simple-type"><?php echo esc_html__( 'Transaction type', 'gshoping' ); ?></label></th>
							<td><select id="gshoping-simple-type" name="type" required><option value="expense"><?php echo esc_html__( 'Expense', 'gshoping' ); ?></option><option value="income"><?php echo esc_html__( 'Other income', 'gshoping' ); ?></option></select></td>
						</tr>
						<tr>
							<th><label for="gshoping-simple-date"><?php echo esc_html__( 'Date', 'gshoping' ); ?></label></th>
							<td><input type="date" id="gshoping-simple-date" name="entry_date" value="<?php echo esc_attr( current_time( 'Y-m-d' ) ); ?>" required></td>
						</tr>
						<tr>
							<th><label for="gshoping-simple-description"><?php echo esc_html__( 'Description', 'gshoping' ); ?></label></th>
							<td><input class="regular-text" id="gshoping-simple-description" name="description" maxlength="255" required></td>
						</tr>
						<tr>
							<th><label for="gshoping-simple-amount"><?php echo esc_html__( 'Amount (NPR)', 'gshoping' ); ?></label></th>
							<td><input type="number" id="gshoping-simple-amount" name="amount" min="0.01" step="0.01" required></td>
						</tr>
						<tr>
							<th><label for="gshoping-simple-category"><?php echo esc_html__( 'Income / expense category', 'gshoping' ); ?></label></th>
							<td>
								<select id="gshoping-simple-category" name="category_account_id" required>
									<option value=""><?php echo esc_html__( 'Select a category', 'gshoping' ); ?></option>
									<?php foreach ( $active_accounts as $account ) : ?>
										<?php if ( in_array( $account->account_type, array( 'income', 'expense' ), true ) ) : ?>
											<option value="<?php echo esc_attr( $account->id ); ?>"><?php echo esc_html( $account->account_code . ' — ' . $account->name . ' (' . $account->account_type . ')' ); ?></option>
										<?php endif; ?>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>
						<tr>
							<th><label for="gshoping-simple-payment"><?php echo esc_html__( 'Cash / bank account', 'gshoping' ); ?></label></th>
							<td>
								<select id="gshoping-simple-payment" name="payment_account_id" required>
									<option value=""><?php echo esc_html__( 'Select payment account', 'gshoping' ); ?></option>
									<?php foreach ( $active_accounts as $account ) : ?>
										<?php if ( 'asset' === $account->account_type && preg_match( '/^10[0-9]{2}$/', $account->account_code ) ) : ?>
											<option value="<?php echo esc_attr( $account->id ); ?>"><?php echo esc_html( $account->account_code . ' — ' . $account->name ); ?></option>
										<?php endif; ?>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>
						<tr>
							<th><label for="gshoping-simple-memo"><?php echo esc_html__( 'Reference / note', 'gshoping' ); ?></label></th>
							<td><input class="regular-text" id="gshoping-simple-memo" name="memo" maxlength="255"></td>
						</tr>
					</tbody>
				</table>
				<?php submit_button( __( 'Record transaction', 'gshoping' ) ); ?>
			</form>

			<h2><?php echo esc_html__( 'Post a manual journal entry', 'gshoping' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="gshoping_post_journal_entry">
				<input type="hidden" name="idempotency_key" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
				<?php wp_nonce_field( 'gshoping_post_journal_entry' ); ?>
				<table class="form-table">
					<tbody>
						<tr>
							<th><label for="gshoping-journal-date"><?php echo esc_html__( 'Date', 'gshoping' ); ?></label></th>
							<td><input type="date" id="gshoping-journal-date" name="entry_date" value="<?php echo esc_attr( current_time( 'Y-m-d' ) ); ?>" required></td>
						</tr>
						<tr>
							<th><label for="gshoping-journal-description"><?php echo esc_html__( 'Description', 'gshoping' ); ?></label></th>
							<td><input class="regular-text" id="gshoping-journal-description" name="description" maxlength="255" required></td>
						</tr>
					</tbody>
				</table>
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php echo esc_html__( 'Account', 'gshoping' ); ?></th>
							<th><?php echo esc_html__( 'Debit', 'gshoping' ); ?></th>
							<th><?php echo esc_html__( 'Credit', 'gshoping' ); ?></th>
							<th><?php echo esc_html__( 'Line memo', 'gshoping' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php for ( $row = 0; $row < 6; ++$row ) : ?>
						<tr>
							<td>
								<select name="line_account[]" aria-label="<?php echo esc_attr__( 'Account', 'gshoping' ); ?>">
									<option value="0"><?php echo esc_html__( 'Select account', 'gshoping' ); ?></option>
									<?php foreach ( $active_accounts as $account ) : ?>
										<option value="<?php echo esc_attr( $account->id ); ?>"><?php echo esc_html( $account->account_code . ' — ' . $account->name ); ?></option>
									<?php endforeach; ?>
								</select>
							</td>
							<td><input type="number" min="0" step="0.01" name="line_debit[]" inputmode="decimal"></td>
							<td><input type="number" min="0" step="0.01" name="line_credit[]" inputmode="decimal"></td>
							<td><input type="text" name="line_memo[]" maxlength="255"></td>
						</tr>
					<?php endfor; ?>
					</tbody>
				</table>
				<?php submit_button( __( 'Post balanced journal', 'gshoping' ) ); ?>
			</form>

			<h2><?php echo esc_html__( 'Trial balance', 'gshoping' ); ?></h2>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php echo esc_html__( 'Account', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Type', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Debit total', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Credit total', 'gshoping' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php
				$trial_debit = 0.0;
				$trial_credit = 0.0;
				foreach ( $trial_balance as $balance ) :
					$trial_debit += (float) $balance->debit_total;
					$trial_credit += (float) $balance->credit_total;
					?>
					<tr>
						<td><?php echo esc_html( $balance->account_code . ' — ' . $balance->name ); ?></td>
						<td><?php echo esc_html( ucfirst( $balance->account_type ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( (float) $balance->debit_total, 2 ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( (float) $balance->credit_total, 2 ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
				<tfoot>
					<tr>
						<th colspan="2"><?php echo esc_html__( 'Totals', 'gshoping' ); ?></th>
						<th><?php echo esc_html( number_format_i18n( $trial_debit, 2 ) ); ?></th>
						<th><?php echo esc_html( number_format_i18n( $trial_credit, 2 ) ); ?></th>
					</tr>
				</tfoot>
			</table>

			<h2><?php echo esc_html__( 'Financial reports', 'gshoping' ); ?></h2>
			<div class="gshoping-accounting-reports">
				<h3><?php echo esc_html__( 'General ledger', 'gshoping' ); ?></h3>
				<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
					<input type="hidden" name="page" value="gshoping-accounting">
					<input type="hidden" name="report" value="general_ledger">
					<label for="gshoping-ledger-account"><?php echo esc_html__( 'Account', 'gshoping' ); ?></label>
					<select id="gshoping-ledger-account" name="ledger_account">
						<option value="0"><?php echo esc_html__( 'Select account', 'gshoping' ); ?></option>
						<?php foreach ( $accounts as $account ) : ?>
							<option value="<?php echo esc_attr( $account->id ); ?>" <?php selected( $ledger_account_id, (int) $account->id ); ?>><?php echo esc_html( $account->account_code . ' — ' . $account->name ); ?></option>
						<?php endforeach; ?>
					</select>
					<label for="gshoping-ledger-from"><?php echo esc_html__( 'From', 'gshoping' ); ?></label>
					<input type="date" id="gshoping-ledger-from" name="report_from" value="<?php echo esc_attr( $report_from ); ?>">
					<label for="gshoping-ledger-to"><?php echo esc_html__( 'To', 'gshoping' ); ?></label>
					<input type="date" id="gshoping-ledger-to" name="report_to" value="<?php echo esc_attr( $report_to ); ?>">
					<?php submit_button( __( 'View general ledger', 'gshoping' ), 'secondary', 'submit', false ); ?>
				</form>
				<?php if ( 'general_ledger' === $report_type ) : ?>
					<?php if ( is_wp_error( $general_ledger ) ) : ?>
						<p class="notice notice-error inline"><?php echo esc_html( $general_ledger->get_error_message() ); ?></p>
					<?php else : ?>
						<h4><?php echo esc_html( $general_ledger['account']->account_code . ' — ' . $general_ledger['account']->name ); ?></h4>
						<?php
						/* translators: %s: Opening account balance. */
						$opening_balance_text = sprintf( __( 'Opening balance: %s', 'gshoping' ), $general_ledger['opening_balance'] );
						?>
						<p><?php echo esc_html( $opening_balance_text ); ?></p>
						<table class="widefat striped">
							<thead>
								<tr>
									<th><?php echo esc_html__( 'Date', 'gshoping' ); ?></th>
									<th><?php echo esc_html__( 'Entry', 'gshoping' ); ?></th>
									<th><?php echo esc_html__( 'Description / memo', 'gshoping' ); ?></th>
									<th><?php echo esc_html__( 'Debit', 'gshoping' ); ?></th>
									<th><?php echo esc_html__( 'Credit', 'gshoping' ); ?></th>
									<th><?php echo esc_html__( 'Running balance', 'gshoping' ); ?></th>
								</tr>
							</thead>
							<tbody>
							<?php foreach ( $general_ledger['lines'] as $ledger_line ) : ?>
								<tr>
									<td><?php echo esc_html( $ledger_line->entry_date ); ?></td>
									<td><?php echo esc_html( $ledger_line->entry_number ); ?></td>
									<td><?php echo esc_html( $ledger_line->description . ( $ledger_line->memo ? ' — ' . $ledger_line->memo : '' ) ); ?></td>
									<td><?php echo esc_html( number_format_i18n( (float) $ledger_line->debit, 2 ) ); ?></td>
									<td><?php echo esc_html( number_format_i18n( (float) $ledger_line->credit, 2 ) ); ?></td>
									<td><?php echo esc_html( number_format_i18n( (float) $ledger_line->running_balance, 2 ) ); ?></td>
								</tr>
							<?php endforeach; ?>
							<?php if ( empty( $general_ledger['lines'] ) ) : ?>
								<tr><td colspan="6"><?php echo esc_html__( 'No activity in this date range.', 'gshoping' ); ?></td></tr>
							<?php endif; ?>
							</tbody>
						</table>
						<?php
						/* translators: %s: Closing account balance. */
						$closing_balance_text = sprintf( __( 'Closing balance: %s', 'gshoping' ), $general_ledger['closing_balance'] );
						?>
						<p><strong><?php echo esc_html( $closing_balance_text ); ?></strong></p>
					<?php endif; ?>
				<?php endif; ?>

				<h3><?php echo esc_html__( 'Income statement', 'gshoping' ); ?></h3>
				<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
					<input type="hidden" name="page" value="gshoping-accounting">
					<input type="hidden" name="report" value="income_statement">
					<label for="gshoping-income-from"><?php echo esc_html__( 'From', 'gshoping' ); ?></label>
					<input type="date" id="gshoping-income-from" name="report_from" value="<?php echo esc_attr( $report_from ); ?>">
					<label for="gshoping-income-to"><?php echo esc_html__( 'To', 'gshoping' ); ?></label>
					<input type="date" id="gshoping-income-to" name="report_to" value="<?php echo esc_attr( $report_to ); ?>">
					<?php submit_button( __( 'View income statement', 'gshoping' ), 'secondary', 'submit', false ); ?>
				</form>
				<?php if ( 'income_statement' === $report_type ) : ?>
					<?php if ( is_wp_error( $income_statement ) ) : ?>
						<p class="notice notice-error inline"><?php echo esc_html( $income_statement->get_error_message() ); ?></p>
					<?php else : ?>
						<h4><?php echo esc_html( $income_statement['from_date'] . ' — ' . $income_statement['to_date'] ); ?></h4>
						<table class="widefat striped">
							<thead><tr><th><?php echo esc_html__( 'Income account', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Amount', 'gshoping' ); ?></th></tr></thead>
							<tbody>
							<?php foreach ( $income_statement['income'] as $income_row ) : ?>
								<tr><td><?php echo esc_html( $income_row->account_code . ' — ' . $income_row->name ); ?></td><td><?php echo esc_html( number_format_i18n( (float) $income_row->amount, 2 ) ); ?></td></tr>
							<?php endforeach; ?>
							<tr><th><?php echo esc_html__( 'Total income', 'gshoping' ); ?></th><th><?php echo esc_html( number_format_i18n( (float) $income_statement['income_total'], 2 ) ); ?></th></tr>
							</tbody>
						</table>
						<table class="widefat striped">
							<thead><tr><th><?php echo esc_html__( 'Expense account', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Amount', 'gshoping' ); ?></th></tr></thead>
							<tbody>
							<?php foreach ( $income_statement['expenses'] as $expense_row ) : ?>
								<tr><td><?php echo esc_html( $expense_row->account_code . ' — ' . $expense_row->name ); ?></td><td><?php echo esc_html( number_format_i18n( (float) $expense_row->amount, 2 ) ); ?></td></tr>
							<?php endforeach; ?>
							<tr><th><?php echo esc_html__( 'Total expenses', 'gshoping' ); ?></th><th><?php echo esc_html( number_format_i18n( (float) $income_statement['expense_total'], 2 ) ); ?></th></tr>
							</tbody>
						</table>
						<?php
						/* translators: %s: Net income or loss for the selected period. */
						$net_income_text = sprintf( __( 'Net income: %s', 'gshoping' ), $income_statement['net_income'] );
						?>
						<p><strong><?php echo esc_html( $net_income_text ); ?></strong></p>
					<?php endif; ?>
				<?php endif; ?>

				<h3><?php echo esc_html__( 'Balance sheet', 'gshoping' ); ?></h3>
				<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
					<input type="hidden" name="page" value="gshoping-accounting">
					<input type="hidden" name="report" value="balance_sheet">
					<label for="gshoping-balance-date"><?php echo esc_html__( 'As of', 'gshoping' ); ?></label>
					<input type="date" id="gshoping-balance-date" name="balance_as_of" value="<?php echo esc_attr( $balance_as_of ); ?>">
					<?php submit_button( __( 'View balance sheet', 'gshoping' ), 'secondary', 'submit', false ); ?>
				</form>
				<?php if ( 'balance_sheet' === $report_type ) : ?>
					<?php if ( is_wp_error( $balance_sheet ) ) : ?>
						<p class="notice notice-error inline"><?php echo esc_html( $balance_sheet->get_error_message() ); ?></p>
					<?php else : ?>
						<h4><?php echo esc_html( $balance_sheet['as_of_date'] ); ?></h4>
						<table class="widefat striped">
							<thead><tr><th><?php echo esc_html__( 'Asset', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Balance', 'gshoping' ); ?></th></tr></thead>
							<tbody>
							<?php foreach ( $balance_sheet['assets'] as $asset_row ) : ?>
								<tr><td><?php echo esc_html( $asset_row->account_code . ' — ' . $asset_row->name ); ?></td><td><?php echo esc_html( number_format_i18n( (float) $asset_row->amount, 2 ) ); ?></td></tr>
							<?php endforeach; ?>
							<tr><th><?php echo esc_html__( 'Total assets', 'gshoping' ); ?></th><th><?php echo esc_html( number_format_i18n( (float) $balance_sheet['asset_total'], 2 ) ); ?></th></tr>
							</tbody>
						</table>
						<table class="widefat striped">
							<thead><tr><th><?php echo esc_html__( 'Liabilities and equity', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Balance', 'gshoping' ); ?></th></tr></thead>
							<tbody>
							<?php foreach ( $balance_sheet['liabilities'] as $liability_row ) : ?>
								<tr><td><?php echo esc_html( $liability_row->account_code . ' — ' . $liability_row->name ); ?></td><td><?php echo esc_html( number_format_i18n( (float) $liability_row->amount, 2 ) ); ?></td></tr>
							<?php endforeach; ?>
							<tr><th><?php echo esc_html__( 'Total liabilities', 'gshoping' ); ?></th><th><?php echo esc_html( number_format_i18n( (float) $balance_sheet['liability_total'], 2 ) ); ?></th></tr>
							<?php foreach ( $balance_sheet['equity'] as $equity_row ) : ?>
								<tr><td><?php echo esc_html( $equity_row->account_code . ' — ' . $equity_row->name ); ?></td><td><?php echo esc_html( number_format_i18n( (float) $equity_row->amount, 2 ) ); ?></td></tr>
							<?php endforeach; ?>
							<tr><td><?php echo esc_html__( 'Unclosed earnings', 'gshoping' ); ?></td><td><?php echo esc_html( number_format_i18n( (float) $balance_sheet['unclosed_earnings'], 2 ) ); ?></td></tr>
							<tr><th><?php echo esc_html__( 'Total liabilities and equity', 'gshoping' ); ?></th><th><?php echo esc_html( number_format_i18n( (float) $balance_sheet['liabilities_and_equity'], 2 ) ); ?></th></tr>
							</tbody>
						</table>
						<p><strong><?php echo esc_html( $balance_sheet['is_balanced'] ? __( 'Balanced', 'gshoping' ) : __( 'Out of balance', 'gshoping' ) ); ?></strong></p>
					<?php endif; ?>
				<?php endif; ?>
			</div>

			<h3><?php echo esc_html__( 'Cash-flow summary', 'gshoping' ); ?></h3>
			<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
				<input type="hidden" name="page" value="gshoping-accounting">
				<input type="hidden" name="report" value="cash_flow">
				<label for="gshoping-cash-flow-from"><?php echo esc_html__( 'From', 'gshoping' ); ?></label>
				<input type="date" id="gshoping-cash-flow-from" name="report_from" value="<?php echo esc_attr( $report_from ); ?>">
				<label for="gshoping-cash-flow-to"><?php echo esc_html__( 'To', 'gshoping' ); ?></label>
				<input type="date" id="gshoping-cash-flow-to" name="report_to" value="<?php echo esc_attr( $report_to ); ?>">
				<?php submit_button( __( 'View cash-flow summary', 'gshoping' ), 'secondary', 'submit', false ); ?>
			</form>
			<?php if ( 'cash_flow' === $report_type ) : ?>
				<?php if ( is_wp_error( $cash_flow ) ) : ?>
					<p class="notice notice-error inline"><?php echo esc_html( $cash_flow->get_error_message() ); ?></p>
				<?php else : ?>
					<h4><?php echo esc_html( $cash_flow['from_date'] . ' — ' . $cash_flow['to_date'] ); ?></h4>
					<table class="widefat striped">
						<thead><tr><th><?php echo esc_html__( 'Cash / bank account', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Opening', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Inflows', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Outflows', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Closing', 'gshoping' ); ?></th></tr></thead>
						<tbody>
						<?php foreach ( $cash_flow['accounts'] as $cash_row ) : ?>
							<tr><td><?php echo esc_html( $cash_row->account_code . ' — ' . $cash_row->name ); ?></td><td><?php echo esc_html( number_format_i18n( (float) $cash_row->opening_balance, 2 ) ); ?></td><td><?php echo esc_html( number_format_i18n( (float) $cash_row->inflows, 2 ) ); ?></td><td><?php echo esc_html( number_format_i18n( (float) $cash_row->outflows, 2 ) ); ?></td><td><?php echo esc_html( number_format_i18n( (float) $cash_row->closing_balance, 2 ) ); ?></td></tr>
						<?php endforeach; ?>
						</tbody>
						<tfoot><tr><th><?php echo esc_html__( 'Total cash and cash equivalents', 'gshoping' ); ?></th><th><?php echo esc_html( number_format_i18n( (float) $cash_flow['opening_balance'], 2 ) ); ?></th><th><?php echo esc_html( number_format_i18n( (float) $cash_flow['inflows'], 2 ) ); ?></th><th><?php echo esc_html( number_format_i18n( (float) $cash_flow['outflows'], 2 ) ); ?></th><th><?php echo esc_html( number_format_i18n( (float) $cash_flow['closing_balance'], 2 ) ); ?></th></tr></tfoot>
					</table>
					<p><strong><?php echo esc_html( sprintf( __( 'Net cash movement: %s', 'gshoping' ), number_format_i18n( (float) $cash_flow['net_change'], 2 ) ) ); ?></strong></p>
					<p><?php echo esc_html__( 'Includes posted ledger movements in active 10xx cash, bank and clearing accounts only. It does not reconcile bank statements or classify operating, investing and financing activities.', 'gshoping' ); ?></p>
				<?php endif; ?>
			<?php endif; ?>

			<h2><?php echo esc_html__( 'Recent journal entries', 'gshoping' ); ?></h2>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php echo esc_html__( 'Entry', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Date', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Description', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Debit total', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Credit total', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Details', 'gshoping' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( $entries as $entry ) : ?>
					<?php
					$entry_url = add_query_arg(
						array(
							'page'     => 'gshoping-accounting',
							'entry_id' => $entry->id,
						),
						admin_url( 'admin.php' )
					);
					?>
					<tr>
						<td><?php echo esc_html( $entry->entry_number ); ?></td>
						<td><?php echo esc_html( $entry->entry_date ); ?></td>
						<td><?php echo esc_html( $entry->description ); ?></td>
						<td><?php echo esc_html( number_format_i18n( (float) $entry->total_debit, 2 ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( (float) $entry->total_credit, 2 ) ); ?></td>
						<td><a href="<?php echo esc_url( $entry_url ); ?>"><?php echo esc_html__( 'View lines', 'gshoping' ); ?></a></td>
					</tr>
				<?php endforeach; ?>
				<?php if ( empty( $entries ) ) : ?>
					<tr><td colspan="6"><?php echo esc_html__( 'No journal entries posted yet.', 'gshoping' ); ?></td></tr>
				<?php endif; ?>
				</tbody>
			</table>
			<?php if ( $selected_entry ) : ?>
				<?php /* translators: %s: Journal entry number. */ ?>
				<h2><?php echo esc_html( sprintf( __( 'Journal details: %s', 'gshoping' ), $selected_entry->entry_number ) ); ?></h2>
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php echo esc_html__( 'Account', 'gshoping' ); ?></th>
							<th><?php echo esc_html__( 'Memo', 'gshoping' ); ?></th>
							<th><?php echo esc_html__( 'Debit', 'gshoping' ); ?></th>
							<th><?php echo esc_html__( 'Credit', 'gshoping' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $selected_entry->lines as $line ) : ?>
						<tr>
							<td><?php echo esc_html( $line->account_code . ' — ' . $line->account_name ); ?></td>
							<td><?php echo esc_html( $line->memo ); ?></td>
							<td><?php echo esc_html( number_format_i18n( (float) $line->debit, 2 ) ); ?></td>
							<td><?php echo esc_html( number_format_i18n( (float) $line->credit, 2 ) ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<?php if ( $selected_entry->reversal_of ) : ?>
					<?php /* translators: %d: Original journal entry ID. */ ?>
					<p><?php echo esc_html( sprintf( __( 'This is a reversal of journal entry #%d.', 'gshoping' ), (int) $selected_entry->reversal_of ) ); ?></p>
				<?php elseif ( $selected_entry->reversed_by_id ) : ?>
					<?php /* translators: %d: Reversal journal entry ID. */ ?>
					<p><?php echo esc_html( sprintf( __( 'This entry has been reversed by journal entry #%d.', 'gshoping' ), $selected_entry->reversed_by_id ) ); ?></p>
				<?php else : ?>
					<h3><?php echo esc_html__( 'Reverse this posted entry', 'gshoping' ); ?></h3>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="gshoping_reverse_journal_entry">
						<input type="hidden" name="entry_id" value="<?php echo esc_attr( $selected_entry->id ); ?>">
						<input type="hidden" name="request_key" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
						<?php wp_nonce_field( 'gshoping_reverse_journal_entry_' . $selected_entry->id ); ?>
						<label for="gshoping-reversal-date"><?php echo esc_html__( 'Reversal date', 'gshoping' ); ?></label>
						<input type="date" id="gshoping-reversal-date" name="reversal_date" value="<?php echo esc_attr( current_time( 'Y-m-d' ) ); ?>" required>
						<?php submit_button( __( 'Create full reversal', 'gshoping' ), 'secondary', 'submit', false ); ?>
					</form>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}
}

			)
		);
		$opening = 0;
		$inflows = 0;
		$outflows = 0;
		foreach ( $rows as $row ) {
			$opening_debit = self::parse_amount( $row->opening_debit );
			$opening_credit = self::parse_amount( $row->opening_credit );
			$in = self::parse_amount( $row->period_in );
			$out = self::parse_amount( $row->period_out );
			$row->opening_balance = self::cents_to_decimal( $opening_debit['cents'] - $opening_credit['cents'] );
			$row->inflows = self::cents_to_decimal( $in['cents'] );
			$row->outflows = self::cents_to_decimal( $out['cents'] );
			$row->closing_balance = self::cents_to_decimal( $opening_debit['cents'] - $opening_credit['cents'] + $in['cents'] - $out['cents'] );
			$opening += $opening_debit['cents'] - $opening_credit['cents'];
			$inflows += $in['cents'];
			$outflows += $out['cents'];
		}
		return array(
			'from_date' => $from_date,
			'to_date' => $to_date,
			'accounts' => $rows,
			'opening_balance' => self::cents_to_decimal( $opening ),
			'inflows' => self::cents_to_decimal( $inflows ),
			'outflows' => self::cents_to_decimal( $outflows ),
			'net_change' => self::cents_to_decimal( $inflows - $outflows ),
			'closing_balance' => self::cents_to_decimal( $opening + $inflows - $outflows ),
		);
	}

	/**
	 * Build an income statement from posted income and expense accounts.
	 *
	 * @param string $from_date Inclusive start date.
	 * @param string $to_date Inclusive end date.
	 * @return array|WP_Error
	 */
	public static function get_income_statement( $from_date, $to_date ) {
		$from_date = self::text_value( $from_date );
		$to_date = self::text_value( $to_date );
		$from = DateTime::createFromFormat( '!Y-m-d', $from_date );
		$to = DateTime::createFromFormat( '!Y-m-d', $to_date );
		if ( ! $from || $from->format( 'Y-m-d' ) !== $from_date || ! $to || $to->format( 'Y-m-d' ) !== $to_date || $from_date > $to_date ) {
			return new WP_Error( 'gshoping_income_date_invalid', __( 'Choose a valid income statement date range.', 'gshoping' ) );
		}
		$totals = self::get_report_totals( array( 'income', 'expense' ), $to_date, $from_date );
		$income = array();
		$expenses = array();
		$income_total = 0;
		$expense_total = 0;
		foreach ( $totals as $row ) {
			$debit = self::parse_amount( $row->debit_total );
			$credit = self::parse_amount( $row->credit_total );
			if ( 'income' === $row->account_type ) {
				$amount = $credit['cents'] - $debit['cents'];
				$income_total += $amount;
				$row->amount = self::cents_to_decimal( $amount );
				$income[] = $row;
			} else {
				$amount = $debit['cents'] - $credit['cents'];
				$expense_total += $amount;
				$row->amount = self::cents_to_decimal( $amount );
				$expenses[] = $row;
			}
		}
		return array(
			'from_date'     => $from_date,
			'to_date'       => $to_date,
			'income'        => $income,
			'expenses'      => $expenses,
			'income_total'  => self::cents_to_decimal( $income_total ),
			'expense_total' => self::cents_to_decimal( $expense_total ),
			'net_income'    => self::cents_to_decimal( $income_total - $expense_total ),
		);
	}

	/**
	 * Build a balance sheet including unclosed current earnings.
	 *
	 * @param string $as_of_date Inclusive reporting date.
	 * @return array|WP_Error
	 */
	public static function get_balance_sheet( $as_of_date ) {
		$as_of_date = self::text_value( $as_of_date );
		$date = DateTime::createFromFormat( '!Y-m-d', $as_of_date );
		if ( ! $date || $date->format( 'Y-m-d' ) !== $as_of_date ) {
			return new WP_Error( 'gshoping_balance_date_invalid', __( 'Choose a valid balance sheet date.', 'gshoping' ) );
		}
		$totals = self::get_report_totals( array( 'asset', 'liability', 'equity', 'income', 'expense' ), $as_of_date );
		$assets = array();
		$liabilities = array();
		$equity = array();
		$asset_total = 0;
		$liability_total = 0;
		$equity_total = 0;
		$income_total = 0;
		$expense_total = 0;
		foreach ( $totals as $row ) {
			$debit = self::parse_amount( $row->debit_total );
			$credit = self::parse_amount( $row->credit_total );
			if ( 'asset' === $row->account_type ) {
				$amount = $debit['cents'] - $credit['cents'];
				$asset_total += $amount;
				$row->amount = self::cents_to_decimal( $amount );
				$assets[] = $row;
			} elseif ( 'liability' === $row->account_type ) {
				$amount = $credit['cents'] - $debit['cents'];
				$liability_total += $amount;
				$row->amount = self::cents_to_decimal( $amount );
				$liabilities[] = $row;
			} elseif ( 'equity' === $row->account_type ) {
				$amount = $credit['cents'] - $debit['cents'];
				$equity_total += $amount;
				$row->amount = self::cents_to_decimal( $amount );
				$equity[] = $row;
			} elseif ( 'income' === $row->account_type ) {
				$income_total += $credit['cents'] - $debit['cents'];
			} elseif ( 'expense' === $row->account_type ) {
				$expense_total += $debit['cents'] - $credit['cents'];
			}
		}
		$unclosed_earnings = $income_total - $expense_total;
		$liabilities_and_equity = $liability_total + $equity_total + $unclosed_earnings;
		return array(
			'as_of_date'               => $as_of_date,
			'assets'                   => $assets,
			'liabilities'              => $liabilities,
			'equity'                   => $equity,
			'asset_total'              => self::cents_to_decimal( $asset_total ),
			'liability_total'          => self::cents_to_decimal( $liability_total ),
			'equity_total'             => self::cents_to_decimal( $equity_total ),
			'unclosed_earnings'        => self::cents_to_decimal( $unclosed_earnings ),
			'liabilities_and_equity'   => self::cents_to_decimal( $liabilities_and_equity ),
			'is_balanced'              => $asset_total === $liabilities_and_equity,
		);
	}

	/**
	 * Register accounting administration.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 40 );
		add_action( 'admin_post_gshoping_post_journal_entry', array( __CLASS__, 'handle_post' ) );
		add_action( 'admin_post_gshoping_record_simple_transaction', array( __CLASS__, 'handle_simple_transaction' ) );
		add_action( 'admin_post_gshoping_create_account', array( __CLASS__, 'handle_create_account' ) );
		add_action( 'admin_post_gshoping_update_account', array( __CLASS__, 'handle_update_account' ) );
		add_action( 'admin_post_gshoping_reverse_journal_entry', array( __CLASS__, 'handle_reverse' ) );
	}

	/**
	 * Add the accounting page below Gshoping.
	 */
	public static function menu() {
		add_submenu_page(
			'gshoping',
			__( 'Accounting', 'gshoping' ),
			__( 'Accounting', 'gshoping' ),
			'gshoping_manage_accounting',
			'gshoping-accounting',
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Handle a simple income or expense form submission.
	 */
	public static function handle_simple_transaction() {
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			wp_die( esc_html__( 'You do not have permission to record income or expenses.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'gshoping_record_simple_transaction' );
		$raw = isset( $_POST ) ? map_deep( wp_unslash( $_POST ), 'sanitize_text_field' ) : array();
		$result = self::post_expense_or_income(
			array(
				'type'                => isset( $raw['type'] ) ? $raw['type'] : '',
				'entry_date'          => isset( $raw['entry_date'] ) ? $raw['entry_date'] : '',
				'description'         => isset( $raw['description'] ) ? $raw['description'] : '',
				'amount'              => isset( $raw['amount'] ) ? $raw['amount'] : '',
				'category_account_id' => isset( $raw['category_account_id'] ) ? $raw['category_account_id'] : 0,
				'payment_account_id'  => isset( $raw['payment_account_id'] ) ? $raw['payment_account_id'] : 0,
				'memo'                => isset( $raw['memo'] ) ? $raw['memo'] : '',
				'idempotency_key'     => isset( $raw['idempotency_key'] ) ? $raw['idempotency_key'] : '',
			)
		);
		$redirect = add_query_arg(
			array(
				'page'        => 'gshoping-accounting',
				'simple_txn'  => is_wp_error( $result ) ? 'error' : 'saved',
				'entry_id'    => is_wp_error( $result ) ? 0 : absint( $result ),
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Handle manual journal posting.
	 */
	public static function handle_post() {
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			wp_die( esc_html__( 'You do not have permission to post journal entries.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'gshoping_post_journal_entry' );
		$raw = isset( $_POST ) ? map_deep( wp_unslash( $_POST ), 'sanitize_text_field' ) : array();
		$lines = array();
		$account_ids = isset( $raw['line_account'] ) && is_array( $raw['line_account'] ) ? $raw['line_account'] : array();
		$debits = isset( $raw['line_debit'] ) && is_array( $raw['line_debit'] ) ? $raw['line_debit'] : array();
		$credits = isset( $raw['line_credit'] ) && is_array( $raw['line_credit'] ) ? $raw['line_credit'] : array();
		$memos = isset( $raw['line_memo'] ) && is_array( $raw['line_memo'] ) ? $raw['line_memo'] : array();
		foreach ( $account_ids as $index => $account_id ) {
			$lines[] = array(
				'account_id' => absint( $account_id ),
				'debit'      => isset( $debits[ $index ] ) ? $debits[ $index ] : '0',
				'credit'     => isset( $credits[ $index ] ) ? $credits[ $index ] : '0',
				'memo'       => isset( $memos[ $index ] ) ? $memos[ $index ] : '',
			);
		}
		$result = self::post_entry(
			array(
				'entry_date'      => isset( $raw['entry_date'] ) ? $raw['entry_date'] : '',
				'description'     => isset( $raw['description'] ) ? $raw['description'] : '',
				'idempotency_key' => isset( $raw['idempotency_key'] ) ? $raw['idempotency_key'] : '',
				'source_type'     => 'manual',
				'lines'           => $lines,
			)
		);
		$redirect = add_query_arg(
			array(
				'page'     => 'gshoping-accounting',
				'journal'  => is_wp_error( $result ) ? 'error' : 'posted',
				'entry_id' => is_wp_error( $result ) ? 0 : $result,
				'error'    => is_wp_error( $result ) ? $result->get_error_code() : '',
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Handle creation of a custom account.
	 */
	public static function handle_create_account() {
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage accounts.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'gshoping_create_account' );
		$raw = map_deep( wp_unslash( $_POST ), 'sanitize_text_field' );
		$result = self::create_account(
			array(
				'account_code'   => isset( $raw['account_code'] ) ? $raw['account_code'] : '',
				'name'           => isset( $raw['name'] ) ? $raw['name'] : '',
				'account_type'   => isset( $raw['account_type'] ) ? $raw['account_type'] : '',
				'normal_balance' => isset( $raw['normal_balance'] ) ? $raw['normal_balance'] : '',
			)
		);
		$redirect = add_query_arg(
			array(
				'page'        => 'gshoping-accounting',
				'account'     => is_wp_error( $result ) ? 'error' : 'saved',
				'account_id'  => is_wp_error( $result ) ? 0 : $result,
				'account_err' => is_wp_error( $result ) ? $result->get_error_code() : '',
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Handle editing a custom account.
	 */
	public static function handle_update_account() {
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage accounts.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		$raw = map_deep( wp_unslash( $_POST ), 'sanitize_text_field' );
		$account_id = isset( $raw['account_id'] ) ? absint( $raw['account_id'] ) : 0;
		check_admin_referer( 'gshoping_update_account_' . $account_id );
		$result = self::update_account(
			$account_id,
			array(
				'account_code'   => isset( $raw['account_code'] ) ? $raw['account_code'] : '',
				'name'           => isset( $raw['name'] ) ? $raw['name'] : '',
				'account_type'   => isset( $raw['account_type'] ) ? $raw['account_type'] : '',
				'normal_balance' => isset( $raw['normal_balance'] ) ? $raw['normal_balance'] : '',
				'is_active'      => isset( $raw['is_active'] ) ? $raw['is_active'] : '0',
			)
		);
		$redirect = add_query_arg(
			array(
				'page'        => 'gshoping-accounting',
				'account'     => is_wp_error( $result ) ? 'error' : 'updated',
				'account_id'  => $account_id,
				'account_err' => is_wp_error( $result ) ? $result->get_error_code() : '',
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Handle a full reversal of a posted journal entry.
	 */
	public static function handle_reverse() {
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			wp_die( esc_html__( 'You do not have permission to reverse journal entries.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		$raw = map_deep( wp_unslash( $_POST ), 'sanitize_text_field' );
		$entry_id = isset( $raw['entry_id'] ) ? absint( $raw['entry_id'] ) : 0;
		check_admin_referer( 'gshoping_reverse_journal_entry_' . $entry_id );
		$result = self::reverse_entry(
			$entry_id,
			isset( $raw['request_key'] ) ? $raw['request_key'] : '',
			isset( $raw['reversal_date'] ) ? $raw['reversal_date'] : ''
		);
		$redirect = add_query_arg(
			array(
				'page'     => 'gshoping-accounting',
				'entry_id' => $entry_id,
				'journal'  => is_wp_error( $result ) ? 'error' : 'reversed',
				'reversal_id' => is_wp_error( $result ) ? 0 : $result,
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Render chart of accounts, manual journal form and trial balance.
	 */
	public static function render_page() {
		global $wpdb;
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			wp_die( esc_html__( 'You do not have permission to view accounting.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		$accounts = self::get_accounts( true );
		$active_accounts = self::get_accounts();
		$account_types = array( 'asset', 'liability', 'equity', 'income', 'expense' );
		$entries = self::get_recent_entries( 25 );
		$trial_balance = self::get_trial_balance();
		$selected_id = isset( $_GET['entry_id'] ) ? absint( wp_unslash( $_GET['entry_id'] ) ) : 0;
		$selected_entry = $selected_id ? self::get_entry( $selected_id ) : null;
		$selected_account_id = isset( $_GET['account_id'] ) ? absint( wp_unslash( $_GET['account_id'] ) ) : 0;
		$selected_account = $selected_account_id ? self::get_account( $selected_account_id ) : null;
		$report_type = isset( $_GET['report'] ) ? sanitize_key( wp_unslash( $_GET['report'] ) ) : '';
		$report_from = isset( $_GET['report_from'] ) ? sanitize_text_field( wp_unslash( $_GET['report_from'] ) ) : current_time( 'Y-01-01' );
		$report_to = isset( $_GET['report_to'] ) ? sanitize_text_field( wp_unslash( $_GET['report_to'] ) ) : current_time( 'Y-m-d' );
		$ledger_account_id = isset( $_GET['ledger_account'] ) ? absint( wp_unslash( $_GET['ledger_account'] ) ) : 0;
		$balance_as_of = isset( $_GET['balance_as_of'] ) ? sanitize_text_field( wp_unslash( $_GET['balance_as_of'] ) ) : current_time( 'Y-m-d' );
		$general_ledger = 'general_ledger' === $report_type ? self::get_general_ledger( $ledger_account_id, $report_from, $report_to ) : null;
		$income_statement = 'income_statement' === $report_type ? self::get_income_statement( $report_from, $report_to ) : null;
		$balance_sheet = 'balance_sheet' === $report_type ? self::get_balance_sheet( $balance_as_of ) : null;
		$account_has_entries = false;
		if ( $selected_account ) {
			$account_has_entries = (bool) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(*) FROM %i WHERE account_id = %d',
					$wpdb->prefix . 'gshoping_journal_lines',
					$selected_account_id
				)
			);
		}
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Accounting', 'gshoping' ); ?></h1>
			<div class="notice notice-info inline">
				<p><?php echo esc_html__( 'POS tender and revenue, POS returns, and known inventory cost/COGS for supported POS and online WooCommerce sales and returns are posted automatically when stock-cost history is complete. Supplier stock invoices post to Inventory and Accounts Payable; supplier payments post against Accounts Payable and the selected cash/bank method. Immediate cash/bank income and expense entries are also supported. Supplier credit notes, cash/bank statement reconciliation, dedicated cash-flow reporting and statutory tax treatment are not yet fully automated. These are management reports, not approved statutory filings; have an accountant verify the chart and tax treatment before relying on them.', 'gshoping' ); ?></p>
			</div>
			<?php if ( isset( $_GET['journal'] ) && 'posted' === sanitize_key( wp_unslash( $_GET['journal'] ) ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html__( 'Balanced journal entry posted.', 'gshoping' ); ?></p></div>
			<?php elseif ( isset( $_GET['journal'] ) && 'reversed' === sanitize_key( wp_unslash( $_GET['journal'] ) ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html__( 'A full reversal journal entry was posted.', 'gshoping' ); ?></p></div>
			<?php elseif ( isset( $_GET['journal'] ) && 'error' === sanitize_key( wp_unslash( $_GET['journal'] ) ) ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html__( 'Journal action was not completed. Check the entry, date and balanced amounts.', 'gshoping' ); ?></p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['account'] ) && in_array( sanitize_key( wp_unslash( $_GET['account'] ) ), array( 'saved', 'updated' ), true ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html__( 'Account information saved.', 'gshoping' ); ?></p></div>
			<?php elseif ( isset( $_GET['account'] ) && 'error' === sanitize_key( wp_unslash( $_GET['account'] ) ) ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html__( 'Account was not saved. Check the code, name and whether the account has posted history.', 'gshoping' ); ?></p></div>
			<?php endif; ?>

			<h2><?php echo esc_html__( 'Chart of accounts', 'gshoping' ); ?></h2>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php echo esc_html__( 'Code', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Account', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Type', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Normal balance', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Status', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Action', 'gshoping' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( $accounts as $account ) : ?>
					<?php
					$account_url = add_query_arg(
						array(
							'page'       => 'gshoping-accounting',
							'account_id' => $account->id,
						),
						admin_url( 'admin.php' )
					);
					?>
					<tr>
						<td><?php echo esc_html( $account->account_code ); ?></td>
						<td><?php echo esc_html( $account->name ); ?></td>
						<td><?php echo esc_html( ucfirst( $account->account_type ) ); ?></td>
						<td><?php echo esc_html( ucfirst( $account->normal_balance ) ); ?></td>
						<td><?php echo esc_html( (int) $account->is_active ? __( 'Active', 'gshoping' ) : __( 'Inactive', 'gshoping' ) ); ?></td>
						<td>
							<?php if ( ! (int) $account->is_system ) : ?>
								<a class="button button-small" href="<?php echo esc_url( $account_url ); ?>"><?php echo esc_html__( 'Edit', 'gshoping' ); ?></a>
							<?php else : ?>
								<?php echo esc_html__( 'System account', 'gshoping' ); ?>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>

			<h3><?php echo esc_html__( 'Add a custom account', 'gshoping' ); ?></h3>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="gshoping_create_account">
				<?php wp_nonce_field( 'gshoping_create_account' ); ?>
				<table class="form-table">
					<tbody>
						<tr>
							<th><label for="gshoping-new-account-code"><?php echo esc_html__( 'Account code', 'gshoping' ); ?></label></th>
							<td><input class="regular-text" id="gshoping-new-account-code" name="account_code" maxlength="30" required></td>
						</tr>
						<tr>
							<th><label for="gshoping-new-account-name"><?php echo esc_html__( 'Account name', 'gshoping' ); ?></label></th>
							<td><input class="regular-text" id="gshoping-new-account-name" name="name" maxlength="190" required></td>
						</tr>
						<tr>
							<th><label for="gshoping-new-account-type"><?php echo esc_html__( 'Account type', 'gshoping' ); ?></label></th>
							<td>
								<select id="gshoping-new-account-type" name="account_type">
									<option value="asset"><?php echo esc_html__( 'Asset', 'gshoping' ); ?></option>
									<option value="liability"><?php echo esc_html__( 'Liability', 'gshoping' ); ?></option>
									<option value="equity"><?php echo esc_html__( 'Equity', 'gshoping' ); ?></option>
									<option value="income"><?php echo esc_html__( 'Income', 'gshoping' ); ?></option>
									<option value="expense"><?php echo esc_html__( 'Expense', 'gshoping' ); ?></option>
								</select>
							</td>
						</tr>
						<tr>
							<th><label for="gshoping-new-account-balance"><?php echo esc_html__( 'Normal balance', 'gshoping' ); ?></label></th>
							<td>
								<select id="gshoping-new-account-balance" name="normal_balance">
									<option value="debit"><?php echo esc_html__( 'Debit', 'gshoping' ); ?></option>
									<option value="credit"><?php echo esc_html__( 'Credit', 'gshoping' ); ?></option>
								</select>
							</td>
						</tr>
					</tbody>
				</table>
				<?php submit_button( __( 'Add account', 'gshoping' ) ); ?>
			</form>

			<?php if ( $selected_account && ! (int) $selected_account->is_system ) : ?>
				<h3><?php echo esc_html__( 'Edit custom account', 'gshoping' ); ?></h3>
				<?php if ( $account_has_entries ) : ?>
					<div class="notice notice-info inline"><p><?php echo esc_html__( 'This account has posted journal activity. Its code, type and normal balance are locked to preserve historical meaning; only its name can change.', 'gshoping' ); ?></p></div>
				<?php endif; ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="gshoping_update_account">
					<input type="hidden" name="account_id" value="<?php echo esc_attr( $selected_account_id ); ?>">
					<?php wp_nonce_field( 'gshoping_update_account_' . $selected_account_id ); ?>
					<table class="form-table">
						<tbody>
							<tr>
								<th><label for="gshoping-edit-account-code"><?php echo esc_html__( 'Account code', 'gshoping' ); ?></label></th>
								<td><input class="regular-text" id="gshoping-edit-account-code" name="account_code" value="<?php echo esc_attr( $selected_account->account_code ); ?>" maxlength="30" <?php disabled( $account_has_entries ); ?>></td>
							</tr>
							<tr>
								<th><label for="gshoping-edit-account-name"><?php echo esc_html__( 'Account name', 'gshoping' ); ?></label></th>
								<td><input class="regular-text" id="gshoping-edit-account-name" name="name" value="<?php echo esc_attr( $selected_account->name ); ?>" maxlength="190" required></td>
							</tr>
							<tr>
								<th><label for="gshoping-edit-account-type"><?php echo esc_html__( 'Account type', 'gshoping' ); ?></label></th>
								<td>
									<select id="gshoping-edit-account-type" name="account_type" <?php disabled( $account_has_entries ); ?>>
										<?php foreach ( $account_types as $type ) : ?>
											<option value="<?php echo esc_attr( $type ); ?>" <?php selected( $selected_account->account_type, $type ); ?>><?php echo esc_html( ucfirst( $type ) ); ?></option>
										<?php endforeach; ?>
									</select>
									<?php if ( $account_has_entries ) : ?>
										<input type="hidden" name="account_type" value="<?php echo esc_attr( $selected_account->account_type ); ?>">
									<?php endif; ?>
								</td>
							</tr>
							<tr>
								<th><label for="gshoping-edit-account-balance"><?php echo esc_html__( 'Normal balance', 'gshoping' ); ?></label></th>
								<td>
									<select id="gshoping-edit-account-balance" name="normal_balance" <?php disabled( $account_has_entries ); ?>>
										<option value="debit" <?php selected( $selected_account->normal_balance, 'debit' ); ?>><?php echo esc_html__( 'Debit', 'gshoping' ); ?></option>
										<option value="credit" <?php selected( $selected_account->normal_balance, 'credit' ); ?>><?php echo esc_html__( 'Credit', 'gshoping' ); ?></option>
									</select>
									<?php if ( $account_has_entries ) : ?>
										<input type="hidden" name="normal_balance" value="<?php echo esc_attr( $selected_account->normal_balance ); ?>">
									<?php endif; ?>
								</td>
							</tr>
							<tr>
								<th><label for="gshoping-edit-account-active"><?php echo esc_html__( 'Status', 'gshoping' ); ?></label></th>
								<td>
									<select id="gshoping-edit-account-active" name="is_active" <?php disabled( $account_has_entries ); ?>>
										<option value="1" <?php selected( (int) $selected_account->is_active, 1 ); ?>><?php echo esc_html__( 'Active', 'gshoping' ); ?></option>
										<option value="0" <?php selected( (int) $selected_account->is_active, 0 ); ?>><?php echo esc_html__( 'Inactive', 'gshoping' ); ?></option>
									</select>
									<?php if ( $account_has_entries ) : ?>
										<input type="hidden" name="is_active" value="1">
									<?php endif; ?>
								</td>
							</tr>
						</tbody>
					</table>
					<?php submit_button( __( 'Save account', 'gshoping' ) ); ?>
				</form>
			<?php endif; ?>

			<?php if ( isset( $_GET['simple_txn'] ) && 'saved' === sanitize_key( wp_unslash( $_GET['simple_txn'] ) ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html__( 'Income or expense transaction posted.', 'gshoping' ); ?></p></div>
			<?php elseif ( isset( $_GET['simple_txn'] ) && 'error' === sanitize_key( wp_unslash( $_GET['simple_txn'] ) ) ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html__( 'Transaction was not saved. Check its type, category, amount and payment account.', 'gshoping' ); ?></p></div>
			<?php endif; ?>

			<h2><?php echo esc_html__( 'Record income or expense', 'gshoping' ); ?></h2>
			<p><?php echo esc_html__( 'Use this form for cash or bank transactions only. Credit purchases, supplier invoices, payroll and tax adjustments need their dedicated workflows or accountant review.', 'gshoping' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="gshoping_record_simple_transaction">
				<input type="hidden" name="idempotency_key" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
				<?php wp_nonce_field( 'gshoping_record_simple_transaction' ); ?>
				<table class="form-table">
					<tbody>
						<tr>
							<th><label for="gshoping-simple-type"><?php echo esc_html__( 'Transaction type', 'gshoping' ); ?></label></th>
							<td><select id="gshoping-simple-type" name="type" required><option value="expense"><?php echo esc_html__( 'Expense', 'gshoping' ); ?></option><option value="income"><?php echo esc_html__( 'Other income', 'gshoping' ); ?></option></select></td>
						</tr>
						<tr>
							<th><label for="gshoping-simple-date"><?php echo esc_html__( 'Date', 'gshoping' ); ?></label></th>
							<td><input type="date" id="gshoping-simple-date" name="entry_date" value="<?php echo esc_attr( current_time( 'Y-m-d' ) ); ?>" required></td>
						</tr>
						<tr>
							<th><label for="gshoping-simple-description"><?php echo esc_html__( 'Description', 'gshoping' ); ?></label></th>
							<td><input class="regular-text" id="gshoping-simple-description" name="description" maxlength="255" required></td>
						</tr>
						<tr>
							<th><label for="gshoping-simple-amount"><?php echo esc_html__( 'Amount (NPR)', 'gshoping' ); ?></label></th>
							<td><input type="number" id="gshoping-simple-amount" name="amount" min="0.01" step="0.01" required></td>
						</tr>
						<tr>
							<th><label for="gshoping-simple-category"><?php echo esc_html__( 'Income / expense category', 'gshoping' ); ?></label></th>
							<td>
								<select id="gshoping-simple-category" name="category_account_id" required>
									<option value=""><?php echo esc_html__( 'Select a category', 'gshoping' ); ?></option>
									<?php foreach ( $active_accounts as $account ) : ?>
										<?php if ( in_array( $account->account_type, array( 'income', 'expense' ), true ) ) : ?>
											<option value="<?php echo esc_attr( $account->id ); ?>"><?php echo esc_html( $account->account_code . ' — ' . $account->name . ' (' . $account->account_type . ')' ); ?></option>
										<?php endif; ?>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>
						<tr>
							<th><label for="gshoping-simple-payment"><?php echo esc_html__( 'Cash / bank account', 'gshoping' ); ?></label></th>
							<td>
								<select id="gshoping-simple-payment" name="payment_account_id" required>
									<option value=""><?php echo esc_html__( 'Select payment account', 'gshoping' ); ?></option>
									<?php foreach ( $active_accounts as $account ) : ?>
										<?php if ( 'asset' === $account->account_type && preg_match( '/^10[0-9]{2}$/', $account->account_code ) ) : ?>
											<option value="<?php echo esc_attr( $account->id ); ?>"><?php echo esc_html( $account->account_code . ' — ' . $account->name ); ?></option>
										<?php endif; ?>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>
						<tr>
							<th><label for="gshoping-simple-memo"><?php echo esc_html__( 'Reference / note', 'gshoping' ); ?></label></th>
							<td><input class="regular-text" id="gshoping-simple-memo" name="memo" maxlength="255"></td>
						</tr>
					</tbody>
				</table>
				<?php submit_button( __( 'Record transaction', 'gshoping' ) ); ?>
			</form>

			<h2><?php echo esc_html__( 'Post a manual journal entry', 'gshoping' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="gshoping_post_journal_entry">
				<input type="hidden" name="idempotency_key" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
				<?php wp_nonce_field( 'gshoping_post_journal_entry' ); ?>
				<table class="form-table">
					<tbody>
						<tr>
							<th><label for="gshoping-journal-date"><?php echo esc_html__( 'Date', 'gshoping' ); ?></label></th>
							<td><input type="date" id="gshoping-journal-date" name="entry_date" value="<?php echo esc_attr( current_time( 'Y-m-d' ) ); ?>" required></td>
						</tr>
						<tr>
							<th><label for="gshoping-journal-description"><?php echo esc_html__( 'Description', 'gshoping' ); ?></label></th>
							<td><input class="regular-text" id="gshoping-journal-description" name="description" maxlength="255" required></td>
						</tr>
					</tbody>
				</table>
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php echo esc_html__( 'Account', 'gshoping' ); ?></th>
							<th><?php echo esc_html__( 'Debit', 'gshoping' ); ?></th>
							<th><?php echo esc_html__( 'Credit', 'gshoping' ); ?></th>
							<th><?php echo esc_html__( 'Line memo', 'gshoping' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php for ( $row = 0; $row < 6; ++$row ) : ?>
						<tr>
							<td>
								<select name="line_account[]" aria-label="<?php echo esc_attr__( 'Account', 'gshoping' ); ?>">
									<option value="0"><?php echo esc_html__( 'Select account', 'gshoping' ); ?></option>
									<?php foreach ( $active_accounts as $account ) : ?>
										<option value="<?php echo esc_attr( $account->id ); ?>"><?php echo esc_html( $account->account_code . ' — ' . $account->name ); ?></option>
									<?php endforeach; ?>
								</select>
							</td>
							<td><input type="number" min="0" step="0.01" name="line_debit[]" inputmode="decimal"></td>
							<td><input type="number" min="0" step="0.01" name="line_credit[]" inputmode="decimal"></td>
							<td><input type="text" name="line_memo[]" maxlength="255"></td>
						</tr>
					<?php endfor; ?>
					</tbody>
				</table>
				<?php submit_button( __( 'Post balanced journal', 'gshoping' ) ); ?>
			</form>

			<h2><?php echo esc_html__( 'Trial balance', 'gshoping' ); ?></h2>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php echo esc_html__( 'Account', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Type', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Debit total', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Credit total', 'gshoping' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php
				$trial_debit = 0.0;
				$trial_credit = 0.0;
				foreach ( $trial_balance as $balance ) :
					$trial_debit += (float) $balance->debit_total;
					$trial_credit += (float) $balance->credit_total;
					?>
					<tr>
						<td><?php echo esc_html( $balance->account_code . ' — ' . $balance->name ); ?></td>
						<td><?php echo esc_html( ucfirst( $balance->account_type ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( (float) $balance->debit_total, 2 ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( (float) $balance->credit_total, 2 ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
				<tfoot>
					<tr>
						<th colspan="2"><?php echo esc_html__( 'Totals', 'gshoping' ); ?></th>
						<th><?php echo esc_html( number_format_i18n( $trial_debit, 2 ) ); ?></th>
						<th><?php echo esc_html( number_format_i18n( $trial_credit, 2 ) ); ?></th>
					</tr>
				</tfoot>
			</table>

			<h2><?php echo esc_html__( 'Financial reports', 'gshoping' ); ?></h2>
			<div class="gshoping-accounting-reports">
				<h3><?php echo esc_html__( 'General ledger', 'gshoping' ); ?></h3>
				<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
					<input type="hidden" name="page" value="gshoping-accounting">
					<input type="hidden" name="report" value="general_ledger">
					<label for="gshoping-ledger-account"><?php echo esc_html__( 'Account', 'gshoping' ); ?></label>
					<select id="gshoping-ledger-account" name="ledger_account">
						<option value="0"><?php echo esc_html__( 'Select account', 'gshoping' ); ?></option>
						<?php foreach ( $accounts as $account ) : ?>
							<option value="<?php echo esc_attr( $account->id ); ?>" <?php selected( $ledger_account_id, (int) $account->id ); ?>><?php echo esc_html( $account->account_code . ' — ' . $account->name ); ?></option>
						<?php endforeach; ?>
					</select>
					<label for="gshoping-ledger-from"><?php echo esc_html__( 'From', 'gshoping' ); ?></label>
					<input type="date" id="gshoping-ledger-from" name="report_from" value="<?php echo esc_attr( $report_from ); ?>">
					<label for="gshoping-ledger-to"><?php echo esc_html__( 'To', 'gshoping' ); ?></label>
					<input type="date" id="gshoping-ledger-to" name="report_to" value="<?php echo esc_attr( $report_to ); ?>">
					<?php submit_button( __( 'View general ledger', 'gshoping' ), 'secondary', 'submit', false ); ?>
				</form>
				<?php if ( 'general_ledger' === $report_type ) : ?>
					<?php if ( is_wp_error( $general_ledger ) ) : ?>
						<p class="notice notice-error inline"><?php echo esc_html( $general_ledger->get_error_message() ); ?></p>
					<?php else : ?>
						<h4><?php echo esc_html( $general_ledger['account']->account_code . ' — ' . $general_ledger['account']->name ); ?></h4>
						<?php
						/* translators: %s: Opening account balance. */
						$opening_balance_text = sprintf( __( 'Opening balance: %s', 'gshoping' ), $general_ledger['opening_balance'] );
						?>
						<p><?php echo esc_html( $opening_balance_text ); ?></p>
						<table class="widefat striped">
							<thead>
								<tr>
									<th><?php echo esc_html__( 'Date', 'gshoping' ); ?></th>
									<th><?php echo esc_html__( 'Entry', 'gshoping' ); ?></th>
									<th><?php echo esc_html__( 'Description / memo', 'gshoping' ); ?></th>
									<th><?php echo esc_html__( 'Debit', 'gshoping' ); ?></th>
									<th><?php echo esc_html__( 'Credit', 'gshoping' ); ?></th>
									<th><?php echo esc_html__( 'Running balance', 'gshoping' ); ?></th>
								</tr>
							</thead>
							<tbody>
							<?php foreach ( $general_ledger['lines'] as $ledger_line ) : ?>
								<tr>
									<td><?php echo esc_html( $ledger_line->entry_date ); ?></td>
									<td><?php echo esc_html( $ledger_line->entry_number ); ?></td>
									<td><?php echo esc_html( $ledger_line->description . ( $ledger_line->memo ? ' — ' . $ledger_line->memo : '' ) ); ?></td>
									<td><?php echo esc_html( number_format_i18n( (float) $ledger_line->debit, 2 ) ); ?></td>
									<td><?php echo esc_html( number_format_i18n( (float) $ledger_line->credit, 2 ) ); ?></td>
									<td><?php echo esc_html( number_format_i18n( (float) $ledger_line->running_balance, 2 ) ); ?></td>
								</tr>
							<?php endforeach; ?>
							<?php if ( empty( $general_ledger['lines'] ) ) : ?>
								<tr><td colspan="6"><?php echo esc_html__( 'No activity in this date range.', 'gshoping' ); ?></td></tr>
							<?php endif; ?>
							</tbody>
						</table>
						<?php
						/* translators: %s: Closing account balance. */
						$closing_balance_text = sprintf( __( 'Closing balance: %s', 'gshoping' ), $general_ledger['closing_balance'] );
						?>
						<p><strong><?php echo esc_html( $closing_balance_text ); ?></strong></p>
					<?php endif; ?>
				<?php endif; ?>

				<h3><?php echo esc_html__( 'Income statement', 'gshoping' ); ?></h3>
				<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
					<input type="hidden" name="page" value="gshoping-accounting">
					<input type="hidden" name="report" value="income_statement">
					<label for="gshoping-income-from"><?php echo esc_html__( 'From', 'gshoping' ); ?></label>
					<input type="date" id="gshoping-income-from" name="report_from" value="<?php echo esc_attr( $report_from ); ?>">
					<label for="gshoping-income-to"><?php echo esc_html__( 'To', 'gshoping' ); ?></label>
					<input type="date" id="gshoping-income-to" name="report_to" value="<?php echo esc_attr( $report_to ); ?>">
					<?php submit_button( __( 'View income statement', 'gshoping' ), 'secondary', 'submit', false ); ?>
				</form>
				<?php if ( 'income_statement' === $report_type ) : ?>
					<?php if ( is_wp_error( $income_statement ) ) : ?>
						<p class="notice notice-error inline"><?php echo esc_html( $income_statement->get_error_message() ); ?></p>
					<?php else : ?>
						<h4><?php echo esc_html( $income_statement['from_date'] . ' — ' . $income_statement['to_date'] ); ?></h4>
						<table class="widefat striped">
							<thead><tr><th><?php echo esc_html__( 'Income account', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Amount', 'gshoping' ); ?></th></tr></thead>
							<tbody>
							<?php foreach ( $income_statement['income'] as $income_row ) : ?>
								<tr><td><?php echo esc_html( $income_row->account_code . ' — ' . $income_row->name ); ?></td><td><?php echo esc_html( number_format_i18n( (float) $income_row->amount, 2 ) ); ?></td></tr>
							<?php endforeach; ?>
							<tr><th><?php echo esc_html__( 'Total income', 'gshoping' ); ?></th><th><?php echo esc_html( number_format_i18n( (float) $income_statement['income_total'], 2 ) ); ?></th></tr>
							</tbody>
						</table>
						<table class="widefat striped">
							<thead><tr><th><?php echo esc_html__( 'Expense account', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Amount', 'gshoping' ); ?></th></tr></thead>
							<tbody>
							<?php foreach ( $income_statement['expenses'] as $expense_row ) : ?>
								<tr><td><?php echo esc_html( $expense_row->account_code . ' — ' . $expense_row->name ); ?></td><td><?php echo esc_html( number_format_i18n( (float) $expense_row->amount, 2 ) ); ?></td></tr>
							<?php endforeach; ?>
							<tr><th><?php echo esc_html__( 'Total expenses', 'gshoping' ); ?></th><th><?php echo esc_html( number_format_i18n( (float) $income_statement['expense_total'], 2 ) ); ?></th></tr>
							</tbody>
						</table>
						<?php
						/* translators: %s: Net income or loss for the selected period. */
						$net_income_text = sprintf( __( 'Net income: %s', 'gshoping' ), $income_statement['net_income'] );
						?>
						<p><strong><?php echo esc_html( $net_income_text ); ?></strong></p>
					<?php endif; ?>
				<?php endif; ?>

				<h3><?php echo esc_html__( 'Balance sheet', 'gshoping' ); ?></h3>
				<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
					<input type="hidden" name="page" value="gshoping-accounting">
					<input type="hidden" name="report" value="balance_sheet">
					<label for="gshoping-balance-date"><?php echo esc_html__( 'As of', 'gshoping' ); ?></label>
					<input type="date" id="gshoping-balance-date" name="balance_as_of" value="<?php echo esc_attr( $balance_as_of ); ?>">
					<?php submit_button( __( 'View balance sheet', 'gshoping' ), 'secondary', 'submit', false ); ?>
				</form>
				<?php if ( 'balance_sheet' === $report_type ) : ?>
					<?php if ( is_wp_error( $balance_sheet ) ) : ?>
						<p class="notice notice-error inline"><?php echo esc_html( $balance_sheet->get_error_message() ); ?></p>
					<?php else : ?>
						<h4><?php echo esc_html( $balance_sheet['as_of_date'] ); ?></h4>
						<table class="widefat striped">
							<thead><tr><th><?php echo esc_html__( 'Asset', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Balance', 'gshoping' ); ?></th></tr></thead>
							<tbody>
							<?php foreach ( $balance_sheet['assets'] as $asset_row ) : ?>
								<tr><td><?php echo esc_html( $asset_row->account_code . ' — ' . $asset_row->name ); ?></td><td><?php echo esc_html( number_format_i18n( (float) $asset_row->amount, 2 ) ); ?></td></tr>
							<?php endforeach; ?>
							<tr><th><?php echo esc_html__( 'Total assets', 'gshoping' ); ?></th><th><?php echo esc_html( number_format_i18n( (float) $balance_sheet['asset_total'], 2 ) ); ?></th></tr>
							</tbody>
						</table>
						<table class="widefat striped">
							<thead><tr><th><?php echo esc_html__( 'Liabilities and equity', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Balance', 'gshoping' ); ?></th></tr></thead>
							<tbody>
							<?php foreach ( $balance_sheet['liabilities'] as $liability_row ) : ?>
								<tr><td><?php echo esc_html( $liability_row->account_code . ' — ' . $liability_row->name ); ?></td><td><?php echo esc_html( number_format_i18n( (float) $liability_row->amount, 2 ) ); ?></td></tr>
							<?php endforeach; ?>
							<tr><th><?php echo esc_html__( 'Total liabilities', 'gshoping' ); ?></th><th><?php echo esc_html( number_format_i18n( (float) $balance_sheet['liability_total'], 2 ) ); ?></th></tr>
							<?php foreach ( $balance_sheet['equity'] as $equity_row ) : ?>
								<tr><td><?php echo esc_html( $equity_row->account_code . ' — ' . $equity_row->name ); ?></td><td><?php echo esc_html( number_format_i18n( (float) $equity_row->amount, 2 ) ); ?></td></tr>
							<?php endforeach; ?>
							<tr><td><?php echo esc_html__( 'Unclosed earnings', 'gshoping' ); ?></td><td><?php echo esc_html( number_format_i18n( (float) $balance_sheet['unclosed_earnings'], 2 ) ); ?></td></tr>
							<tr><th><?php echo esc_html__( 'Total liabilities and equity', 'gshoping' ); ?></th><th><?php echo esc_html( number_format_i18n( (float) $balance_sheet['liabilities_and_equity'], 2 ) ); ?></th></tr>
							</tbody>
						</table>
						<p><strong><?php echo esc_html( $balance_sheet['is_balanced'] ? __( 'Balanced', 'gshoping' ) : __( 'Out of balance', 'gshoping' ) ); ?></strong></p>
					<?php endif; ?>
				<?php endif; ?>
			</div>

			<h2><?php echo esc_html__( 'Recent journal entries', 'gshoping' ); ?></h2>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php echo esc_html__( 'Entry', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Date', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Description', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Debit total', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Credit total', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Details', 'gshoping' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( $entries as $entry ) : ?>
					<?php
					$entry_url = add_query_arg(
						array(
							'page'     => 'gshoping-accounting',
							'entry_id' => $entry->id,
						),
						admin_url( 'admin.php' )
					);
					?>
					<tr>
						<td><?php echo esc_html( $entry->entry_number ); ?></td>
						<td><?php echo esc_html( $entry->entry_date ); ?></td>
						<td><?php echo esc_html( $entry->description ); ?></td>
						<td><?php echo esc_html( number_format_i18n( (float) $entry->total_debit, 2 ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( (float) $entry->total_credit, 2 ) ); ?></td>
						<td><a href="<?php echo esc_url( $entry_url ); ?>"><?php echo esc_html__( 'View lines', 'gshoping' ); ?></a></td>
					</tr>
				<?php endforeach; ?>
				<?php if ( empty( $entries ) ) : ?>
					<tr><td colspan="6"><?php echo esc_html__( 'No journal entries posted yet.', 'gshoping' ); ?></td></tr>
				<?php endif; ?>
				</tbody>
			</table>
			<?php if ( $selected_entry ) : ?>
				<?php /* translators: %s: Journal entry number. */ ?>
				<h2><?php echo esc_html( sprintf( __( 'Journal details: %s', 'gshoping' ), $selected_entry->entry_number ) ); ?></h2>
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php echo esc_html__( 'Account', 'gshoping' ); ?></th>
							<th><?php echo esc_html__( 'Memo', 'gshoping' ); ?></th>
							<th><?php echo esc_html__( 'Debit', 'gshoping' ); ?></th>
							<th><?php echo esc_html__( 'Credit', 'gshoping' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $selected_entry->lines as $line ) : ?>
						<tr>
							<td><?php echo esc_html( $line->account_code . ' — ' . $line->account_name ); ?></td>
							<td><?php echo esc_html( $line->memo ); ?></td>
							<td><?php echo esc_html( number_format_i18n( (float) $line->debit, 2 ) ); ?></td>
							<td><?php echo esc_html( number_format_i18n( (float) $line->credit, 2 ) ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<?php if ( $selected_entry->reversal_of ) : ?>
					<?php /* translators: %d: Original journal entry ID. */ ?>
					<p><?php echo esc_html( sprintf( __( 'This is a reversal of journal entry #%d.', 'gshoping' ), (int) $selected_entry->reversal_of ) ); ?></p>
				<?php elseif ( $selected_entry->reversed_by_id ) : ?>
					<?php /* translators: %d: Reversal journal entry ID. */ ?>
					<p><?php echo esc_html( sprintf( __( 'This entry has been reversed by journal entry #%d.', 'gshoping' ), $selected_entry->reversed_by_id ) ); ?></p>
				<?php else : ?>
					<h3><?php echo esc_html__( 'Reverse this posted entry', 'gshoping' ); ?></h3>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="gshoping_reverse_journal_entry">
						<input type="hidden" name="entry_id" value="<?php echo esc_attr( $selected_entry->id ); ?>">
						<input type="hidden" name="request_key" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
						<?php wp_nonce_field( 'gshoping_reverse_journal_entry_' . $selected_entry->id ); ?>
						<label for="gshoping-reversal-date"><?php echo esc_html__( 'Reversal date', 'gshoping' ); ?></label>
						<input type="date" id="gshoping-reversal-date" name="reversal_date" value="<?php echo esc_attr( current_time( 'Y-m-d' ) ); ?>" required>
						<?php submit_button( __( 'Create full reversal', 'gshoping' ), 'secondary', 'submit', false ); ?>
					</form>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}
}

			)
		);
		$opening = 0;
		$inflows = 0;
		$outflows = 0;
		foreach ( $rows as $row ) {
			$opening_debit = self::parse_amount( $row->opening_debit );
			$opening_credit = self::parse_amount( $row->opening_credit );
			$in = self::parse_amount( $row->period_in );
			$out = self::parse_amount( $row->period_out );
			$row->opening_balance = self::cents_to_decimal( $opening_debit['cents'] - $opening_credit['cents'] );
			$row->inflows = self::cents_to_decimal( $in['cents'] );
			$row->outflows = self::cents_to_decimal( $out['cents'] );
			$row->closing_balance = self::cents_to_decimal( $opening_debit['cents'] - $opening_credit['cents'] + $in['cents'] - $out['cents'] );
			$opening += $opening_debit['cents'] - $opening_credit['cents'];
			$inflows += $in['cents'];
			$outflows += $out['cents'];
		}
		return array(
			'from_date' => $from_date,
			'to_date' => $to_date,
			'accounts' => $rows,
			'opening_balance' => self::cents_to_decimal( $opening ),
			'inflows' => self::cents_to_decimal( $inflows ),
			'outflows' => self::cents_to_decimal( $outflows ),
			'net_change' => self::cents_to_decimal( $inflows - $outflows ),
			'closing_balance' => self::cents_to_decimal( $opening + $inflows - $outflows ),
		);
	}


	 *
	 * @param string $from_date Inclusive start date.
	 * @param string $to_date Inclusive end date.
	 * @return array|WP_Error
	 */
	public static function get_income_statement( $from_date, $to_date ) {
		$from_date = self::text_value( $from_date );
		$to_date = self::text_value( $to_date );
		$from = DateTime::createFromFormat( '!Y-m-d', $from_date );
		$to = DateTime::createFromFormat( '!Y-m-d', $to_date );
		if ( ! $from || $from->format( 'Y-m-d' ) !== $from_date || ! $to || $to->format( 'Y-m-d' ) !== $to_date || $from_date > $to_date ) {
			return new WP_Error( 'gshoping_income_date_invalid', __( 'Choose a valid income statement date range.', 'gshoping' ) );
		}
		$totals = self::get_report_totals( array( 'income', 'expense' ), $to_date, $from_date );
		$income = array();
		$expenses = array();
		$income_total = 0;
		$expense_total = 0;
		foreach ( $totals as $row ) {
			$debit = self::parse_amount( $row->debit_total );
			$credit = self::parse_amount( $row->credit_total );
			if ( 'income' === $row->account_type ) {
				$amount = $credit['cents'] - $debit['cents'];
				$income_total += $amount;
				$row->amount = self::cents_to_decimal( $amount );
				$income[] = $row;
			} else {
				$amount = $debit['cents'] - $credit['cents'];
				$expense_total += $amount;
				$row->amount = self::cents_to_decimal( $amount );
				$expenses[] = $row;
			}
		}
		return array(
			'from_date'     => $from_date,
			'to_date'       => $to_date,
			'income'        => $income,
			'expenses'      => $expenses,
			'income_total'  => self::cents_to_decimal( $income_total ),
			'expense_total' => self::cents_to_decimal( $expense_total ),
			'net_income'    => self::cents_to_decimal( $income_total - $expense_total ),
		);
	}

	/**
	 * Build a balance sheet including unclosed current earnings.
	 *
	 * @param string $as_of_date Inclusive reporting date.
	 * @return array|WP_Error
	 */
	public static function get_balance_sheet( $as_of_date ) {
		$as_of_date = self::text_value( $as_of_date );
		$date = DateTime::createFromFormat( '!Y-m-d', $as_of_date );
		if ( ! $date || $date->format( 'Y-m-d' ) !== $as_of_date ) {
			return new WP_Error( 'gshoping_balance_date_invalid', __( 'Choose a valid balance sheet date.', 'gshoping' ) );
		}
		$totals = self::get_report_totals( array( 'asset', 'liability', 'equity', 'income', 'expense' ), $as_of_date );
		$assets = array();
		$liabilities = array();
		$equity = array();
		$asset_total = 0;
		$liability_total = 0;
		$equity_total = 0;
		$income_total = 0;
		$expense_total = 0;
		foreach ( $totals as $row ) {
			$debit = self::parse_amount( $row->debit_total );
			$credit = self::parse_amount( $row->credit_total );
			if ( 'asset' === $row->account_type ) {
				$amount = $debit['cents'] - $credit['cents'];
				$asset_total += $amount;
				$row->amount = self::cents_to_decimal( $amount );
				$assets[] = $row;
			} elseif ( 'liability' === $row->account_type ) {
				$amount = $credit['cents'] - $debit['cents'];
				$liability_total += $amount;
				$row->amount = self::cents_to_decimal( $amount );
				$liabilities[] = $row;
			} elseif ( 'equity' === $row->account_type ) {
				$amount = $credit['cents'] - $debit['cents'];
				$equity_total += $amount;
				$row->amount = self::cents_to_decimal( $amount );
				$equity[] = $row;
			} elseif ( 'income' === $row->account_type ) {
				$income_total += $credit['cents'] - $debit['cents'];
			} elseif ( 'expense' === $row->account_type ) {
				$expense_total += $debit['cents'] - $credit['cents'];
			}
		}
		$unclosed_earnings = $income_total - $expense_total;
		$liabilities_and_equity = $liability_total + $equity_total + $unclosed_earnings;
		return array(
			'as_of_date'               => $as_of_date,
			'assets'                   => $assets,
			'liabilities'              => $liabilities,
			'equity'                   => $equity,
			'asset_total'              => self::cents_to_decimal( $asset_total ),
			'liability_total'          => self::cents_to_decimal( $liability_total ),
			'equity_total'             => self::cents_to_decimal( $equity_total ),
			'unclosed_earnings'        => self::cents_to_decimal( $unclosed_earnings ),
			'liabilities_and_equity'   => self::cents_to_decimal( $liabilities_and_equity ),
			'is_balanced'              => $asset_total === $liabilities_and_equity,
		);
	}

	/**
	 * Register accounting administration.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 40 );
		add_action( 'admin_post_gshoping_post_journal_entry', array( __CLASS__, 'handle_post' ) );
		add_action( 'admin_post_gshoping_record_simple_transaction', array( __CLASS__, 'handle_simple_transaction' ) );
		add_action( 'admin_post_gshoping_create_account', array( __CLASS__, 'handle_create_account' ) );
		add_action( 'admin_post_gshoping_update_account', array( __CLASS__, 'handle_update_account' ) );
		add_action( 'admin_post_gshoping_reverse_journal_entry', array( __CLASS__, 'handle_reverse' ) );
	}

	/**
	 * Add the accounting page below Gshoping.
	 */
	public static function menu() {
		add_submenu_page(
			'gshoping',
			__( 'Accounting', 'gshoping' ),
			__( 'Accounting', 'gshoping' ),
			'gshoping_manage_accounting',
			'gshoping-accounting',
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Handle a simple income or expense form submission.
	 */
	public static function handle_simple_transaction() {
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			wp_die( esc_html__( 'You do not have permission to record income or expenses.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'gshoping_record_simple_transaction' );
		$raw = isset( $_POST ) ? map_deep( wp_unslash( $_POST ), 'sanitize_text_field' ) : array();
		$result = self::post_expense_or_income(
			array(
				'type'                => isset( $raw['type'] ) ? $raw['type'] : '',
				'entry_date'          => isset( $raw['entry_date'] ) ? $raw['entry_date'] : '',
				'description'         => isset( $raw['description'] ) ? $raw['description'] : '',
				'amount'              => isset( $raw['amount'] ) ? $raw['amount'] : '',
				'category_account_id' => isset( $raw['category_account_id'] ) ? $raw['category_account_id'] : 0,
				'payment_account_id'  => isset( $raw['payment_account_id'] ) ? $raw['payment_account_id'] : 0,
				'memo'                => isset( $raw['memo'] ) ? $raw['memo'] : '',
				'idempotency_key'     => isset( $raw['idempotency_key'] ) ? $raw['idempotency_key'] : '',
			)
		);
		$redirect = add_query_arg(
			array(
				'page'        => 'gshoping-accounting',
				'simple_txn'  => is_wp_error( $result ) ? 'error' : 'saved',
				'entry_id'    => is_wp_error( $result ) ? 0 : absint( $result ),
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Handle manual journal posting.
	 */
	public static function handle_post() {
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			wp_die( esc_html__( 'You do not have permission to post journal entries.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'gshoping_post_journal_entry' );
		$raw = isset( $_POST ) ? map_deep( wp_unslash( $_POST ), 'sanitize_text_field' ) : array();
		$lines = array();
		$account_ids = isset( $raw['line_account'] ) && is_array( $raw['line_account'] ) ? $raw['line_account'] : array();
		$debits = isset( $raw['line_debit'] ) && is_array( $raw['line_debit'] ) ? $raw['line_debit'] : array();
		$credits = isset( $raw['line_credit'] ) && is_array( $raw['line_credit'] ) ? $raw['line_credit'] : array();
		$memos = isset( $raw['line_memo'] ) && is_array( $raw['line_memo'] ) ? $raw['line_memo'] : array();
		foreach ( $account_ids as $index => $account_id ) {
			$lines[] = array(
				'account_id' => absint( $account_id ),
				'debit'      => isset( $debits[ $index ] ) ? $debits[ $index ] : '0',
				'credit'     => isset( $credits[ $index ] ) ? $credits[ $index ] : '0',
				'memo'       => isset( $memos[ $index ] ) ? $memos[ $index ] : '',
			);
		}
		$result = self::post_entry(
			array(
				'entry_date'      => isset( $raw['entry_date'] ) ? $raw['entry_date'] : '',
				'description'     => isset( $raw['description'] ) ? $raw['description'] : '',
				'idempotency_key' => isset( $raw['idempotency_key'] ) ? $raw['idempotency_key'] : '',
				'source_type'     => 'manual',
				'lines'           => $lines,
			)
		);
		$redirect = add_query_arg(
			array(
				'page'     => 'gshoping-accounting',
				'journal'  => is_wp_error( $result ) ? 'error' : 'posted',
				'entry_id' => is_wp_error( $result ) ? 0 : $result,
				'error'    => is_wp_error( $result ) ? $result->get_error_code() : '',
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Handle creation of a custom account.
	 */
	public static function handle_create_account() {
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage accounts.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'gshoping_create_account' );
		$raw = map_deep( wp_unslash( $_POST ), 'sanitize_text_field' );
		$result = self::create_account(
			array(
				'account_code'   => isset( $raw['account_code'] ) ? $raw['account_code'] : '',
				'name'           => isset( $raw['name'] ) ? $raw['name'] : '',
				'account_type'   => isset( $raw['account_type'] ) ? $raw['account_type'] : '',
				'normal_balance' => isset( $raw['normal_balance'] ) ? $raw['normal_balance'] : '',
			)
		);
		$redirect = add_query_arg(
			array(
				'page'        => 'gshoping-accounting',
				'account'     => is_wp_error( $result ) ? 'error' : 'saved',
				'account_id'  => is_wp_error( $result ) ? 0 : $result,
				'account_err' => is_wp_error( $result ) ? $result->get_error_code() : '',
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Handle editing a custom account.
	 */
	public static function handle_update_account() {
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage accounts.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		$raw = map_deep( wp_unslash( $_POST ), 'sanitize_text_field' );
		$account_id = isset( $raw['account_id'] ) ? absint( $raw['account_id'] ) : 0;
		check_admin_referer( 'gshoping_update_account_' . $account_id );
		$result = self::update_account(
			$account_id,
			array(
				'account_code'   => isset( $raw['account_code'] ) ? $raw['account_code'] : '',
				'name'           => isset( $raw['name'] ) ? $raw['name'] : '',
				'account_type'   => isset( $raw['account_type'] ) ? $raw['account_type'] : '',
				'normal_balance' => isset( $raw['normal_balance'] ) ? $raw['normal_balance'] : '',
				'is_active'      => isset( $raw['is_active'] ) ? $raw['is_active'] : '0',
			)
		);
		$redirect = add_query_arg(
			array(
				'page'        => 'gshoping-accounting',
				'account'     => is_wp_error( $result ) ? 'error' : 'updated',
				'account_id'  => $account_id,
				'account_err' => is_wp_error( $result ) ? $result->get_error_code() : '',
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Handle a full reversal of a posted journal entry.
	 */
	public static function handle_reverse() {
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			wp_die( esc_html__( 'You do not have permission to reverse journal entries.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		$raw = map_deep( wp_unslash( $_POST ), 'sanitize_text_field' );
		$entry_id = isset( $raw['entry_id'] ) ? absint( $raw['entry_id'] ) : 0;
		check_admin_referer( 'gshoping_reverse_journal_entry_' . $entry_id );
		$result = self::reverse_entry(
			$entry_id,
			isset( $raw['request_key'] ) ? $raw['request_key'] : '',
			isset( $raw['reversal_date'] ) ? $raw['reversal_date'] : ''
		);
		$redirect = add_query_arg(
			array(
				'page'     => 'gshoping-accounting',
				'entry_id' => $entry_id,
				'journal'  => is_wp_error( $result ) ? 'error' : 'reversed',
				'reversal_id' => is_wp_error( $result ) ? 0 : $result,
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Render chart of accounts, manual journal form and trial balance.
	 */
	public static function render_page() {
		global $wpdb;
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			wp_die( esc_html__( 'You do not have permission to view accounting.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		$accounts = self::get_accounts( true );
		$active_accounts = self::get_accounts();
		$account_types = array( 'asset', 'liability', 'equity', 'income', 'expense' );
		$entries = self::get_recent_entries( 25 );
		$trial_balance = self::get_trial_balance();
		$selected_id = isset( $_GET['entry_id'] ) ? absint( wp_unslash( $_GET['entry_id'] ) ) : 0;
		$selected_entry = $selected_id ? self::get_entry( $selected_id ) : null;
		$selected_account_id = isset( $_GET['account_id'] ) ? absint( wp_unslash( $_GET['account_id'] ) ) : 0;
		$selected_account = $selected_account_id ? self::get_account( $selected_account_id ) : null;
		$report_type = isset( $_GET['report'] ) ? sanitize_key( wp_unslash( $_GET['report'] ) ) : '';
		$report_from = isset( $_GET['report_from'] ) ? sanitize_text_field( wp_unslash( $_GET['report_from'] ) ) : current_time( 'Y-01-01' );
		$report_to = isset( $_GET['report_to'] ) ? sanitize_text_field( wp_unslash( $_GET['report_to'] ) ) : current_time( 'Y-m-d' );
		$ledger_account_id = isset( $_GET['ledger_account'] ) ? absint( wp_unslash( $_GET['ledger_account'] ) ) : 0;
		$balance_as_of = isset( $_GET['balance_as_of'] ) ? sanitize_text_field( wp_unslash( $_GET['balance_as_of'] ) ) : current_time( 'Y-m-d' );
		$general_ledger = 'general_ledger' === $report_type ? self::get_general_ledger( $ledger_account_id, $report_from, $report_to ) : null;
		$income_statement = 'income_statement' === $report_type ? self::get_income_statement( $report_from, $report_to ) : null;
		$balance_sheet = 'balance_sheet' === $report_type ? self::get_balance_sheet( $balance_as_of ) : null;
		$cash_flow = 'cash_flow' === $report_type ? self::get_cash_flow_summary( $report_from, $report_to ) : null;
		$account_has_entries = false;
		if ( $selected_account ) {
			$account_has_entries = (bool) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(*) FROM %i WHERE account_id = %d',
					$wpdb->prefix . 'gshoping_journal_lines',
					$selected_account_id
				)
			);
		}
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Accounting', 'gshoping' ); ?></h1>
			<div class="notice notice-info inline">
				<p><?php echo esc_html__( 'POS tender and revenue, POS returns, and known inventory cost/COGS for supported POS and online WooCommerce sales and returns are posted automatically when stock-cost history is complete. Supplier stock invoices post to Inventory and Accounts Payable; supplier payments post against Accounts Payable and the selected cash/bank method. Immediate cash/bank income and expense entries are also supported. Supplier credit notes and cash/bank statement reconciliation are not yet automated. A direct cash/bank movement summary is available; it is not an indirect statutory cash-flow statement. Statutory tax treatment still requires verification. These are management reports, not approved statutory filings; have an accountant verify the chart and tax treatment before relying on them.', 'gshoping' ); ?></p>
			</div>
			<?php if ( isset( $_GET['journal'] ) && 'posted' === sanitize_key( wp_unslash( $_GET['journal'] ) ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html__( 'Balanced journal entry posted.', 'gshoping' ); ?></p></div>
			<?php elseif ( isset( $_GET['journal'] ) && 'reversed' === sanitize_key( wp_unslash( $_GET['journal'] ) ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html__( 'A full reversal journal entry was posted.', 'gshoping' ); ?></p></div>
			<?php elseif ( isset( $_GET['journal'] ) && 'error' === sanitize_key( wp_unslash( $_GET['journal'] ) ) ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html__( 'Journal action was not completed. Check the entry, date and balanced amounts.', 'gshoping' ); ?></p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['account'] ) && in_array( sanitize_key( wp_unslash( $_GET['account'] ) ), array( 'saved', 'updated' ), true ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html__( 'Account information saved.', 'gshoping' ); ?></p></div>
			<?php elseif ( isset( $_GET['account'] ) && 'error' === sanitize_key( wp_unslash( $_GET['account'] ) ) ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html__( 'Account was not saved. Check the code, name and whether the account has posted history.', 'gshoping' ); ?></p></div>
			<?php endif; ?>

			<h2><?php echo esc_html__( 'Chart of accounts', 'gshoping' ); ?></h2>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php echo esc_html__( 'Code', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Account', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Type', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Normal balance', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Status', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Action', 'gshoping' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( $accounts as $account ) : ?>
					<?php
					$account_url = add_query_arg(
						array(
							'page'       => 'gshoping-accounting',
							'account_id' => $account->id,
						),
						admin_url( 'admin.php' )
					);
					?>
					<tr>
						<td><?php echo esc_html( $account->account_code ); ?></td>
						<td><?php echo esc_html( $account->name ); ?></td>
						<td><?php echo esc_html( ucfirst( $account->account_type ) ); ?></td>
						<td><?php echo esc_html( ucfirst( $account->normal_balance ) ); ?></td>
						<td><?php echo esc_html( (int) $account->is_active ? __( 'Active', 'gshoping' ) : __( 'Inactive', 'gshoping' ) ); ?></td>
						<td>
							<?php if ( ! (int) $account->is_system ) : ?>
								<a class="button button-small" href="<?php echo esc_url( $account_url ); ?>"><?php echo esc_html__( 'Edit', 'gshoping' ); ?></a>
							<?php else : ?>
								<?php echo esc_html__( 'System account', 'gshoping' ); ?>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>

			<h3><?php echo esc_html__( 'Add a custom account', 'gshoping' ); ?></h3>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="gshoping_create_account">
				<?php wp_nonce_field( 'gshoping_create_account' ); ?>
				<table class="form-table">
					<tbody>
						<tr>
							<th><label for="gshoping-new-account-code"><?php echo esc_html__( 'Account code', 'gshoping' ); ?></label></th>
							<td><input class="regular-text" id="gshoping-new-account-code" name="account_code" maxlength="30" required></td>
						</tr>
						<tr>
							<th><label for="gshoping-new-account-name"><?php echo esc_html__( 'Account name', 'gshoping' ); ?></label></th>
							<td><input class="regular-text" id="gshoping-new-account-name" name="name" maxlength="190" required></td>
						</tr>
						<tr>
							<th><label for="gshoping-new-account-type"><?php echo esc_html__( 'Account type', 'gshoping' ); ?></label></th>
							<td>
								<select id="gshoping-new-account-type" name="account_type">
									<option value="asset"><?php echo esc_html__( 'Asset', 'gshoping' ); ?></option>
									<option value="liability"><?php echo esc_html__( 'Liability', 'gshoping' ); ?></option>
									<option value="equity"><?php echo esc_html__( 'Equity', 'gshoping' ); ?></option>
									<option value="income"><?php echo esc_html__( 'Income', 'gshoping' ); ?></option>
									<option value="expense"><?php echo esc_html__( 'Expense', 'gshoping' ); ?></option>
								</select>
							</td>
						</tr>
						<tr>
							<th><label for="gshoping-new-account-balance"><?php echo esc_html__( 'Normal balance', 'gshoping' ); ?></label></th>
							<td>
								<select id="gshoping-new-account-balance" name="normal_balance">
									<option value="debit"><?php echo esc_html__( 'Debit', 'gshoping' ); ?></option>
									<option value="credit"><?php echo esc_html__( 'Credit', 'gshoping' ); ?></option>
								</select>
							</td>
						</tr>
					</tbody>
				</table>
				<?php submit_button( __( 'Add account', 'gshoping' ) ); ?>
			</form>

			<?php if ( $selected_account && ! (int) $selected_account->is_system ) : ?>
				<h3><?php echo esc_html__( 'Edit custom account', 'gshoping' ); ?></h3>
				<?php if ( $account_has_entries ) : ?>
					<div class="notice notice-info inline"><p><?php echo esc_html__( 'This account has posted journal activity. Its code, type and normal balance are locked to preserve historical meaning; only its name can change.', 'gshoping' ); ?></p></div>
				<?php endif; ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="gshoping_update_account">
					<input type="hidden" name="account_id" value="<?php echo esc_attr( $selected_account_id ); ?>">
					<?php wp_nonce_field( 'gshoping_update_account_' . $selected_account_id ); ?>
					<table class="form-table">
						<tbody>
							<tr>
								<th><label for="gshoping-edit-account-code"><?php echo esc_html__( 'Account code', 'gshoping' ); ?></label></th>
								<td><input class="regular-text" id="gshoping-edit-account-code" name="account_code" value="<?php echo esc_attr( $selected_account->account_code ); ?>" maxlength="30" <?php disabled( $account_has_entries ); ?>></td>
							</tr>
							<tr>
								<th><label for="gshoping-edit-account-name"><?php echo esc_html__( 'Account name', 'gshoping' ); ?></label></th>
								<td><input class="regular-text" id="gshoping-edit-account-name" name="name" value="<?php echo esc_attr( $selected_account->name ); ?>" maxlength="190" required></td>
							</tr>
							<tr>
								<th><label for="gshoping-edit-account-type"><?php echo esc_html__( 'Account type', 'gshoping' ); ?></label></th>
								<td>
									<select id="gshoping-edit-account-type" name="account_type" <?php disabled( $account_has_entries ); ?>>
										<?php foreach ( $account_types as $type ) : ?>
											<option value="<?php echo esc_attr( $type ); ?>" <?php selected( $selected_account->account_type, $type ); ?>><?php echo esc_html( ucfirst( $type ) ); ?></option>
										<?php endforeach; ?>
									</select>
									<?php if ( $account_has_entries ) : ?>
										<input type="hidden" name="account_type" value="<?php echo esc_attr( $selected_account->account_type ); ?>">
									<?php endif; ?>
								</td>
							</tr>
							<tr>
								<th><label for="gshoping-edit-account-balance"><?php echo esc_html__( 'Normal balance', 'gshoping' ); ?></label></th>
								<td>
									<select id="gshoping-edit-account-balance" name="normal_balance" <?php disabled( $account_has_entries ); ?>>
										<option value="debit" <?php selected( $selected_account->normal_balance, 'debit' ); ?>><?php echo esc_html__( 'Debit', 'gshoping' ); ?></option>
										<option value="credit" <?php selected( $selected_account->normal_balance, 'credit' ); ?>><?php echo esc_html__( 'Credit', 'gshoping' ); ?></option>
									</select>
									<?php if ( $account_has_entries ) : ?>
										<input type="hidden" name="normal_balance" value="<?php echo esc_attr( $selected_account->normal_balance ); ?>">
									<?php endif; ?>
								</td>
							</tr>
							<tr>
								<th><label for="gshoping-edit-account-active"><?php echo esc_html__( 'Status', 'gshoping' ); ?></label></th>
								<td>
									<select id="gshoping-edit-account-active" name="is_active" <?php disabled( $account_has_entries ); ?>>
										<option value="1" <?php selected( (int) $selected_account->is_active, 1 ); ?>><?php echo esc_html__( 'Active', 'gshoping' ); ?></option>
										<option value="0" <?php selected( (int) $selected_account->is_active, 0 ); ?>><?php echo esc_html__( 'Inactive', 'gshoping' ); ?></option>
									</select>
									<?php if ( $account_has_entries ) : ?>
										<input type="hidden" name="is_active" value="1">
									<?php endif; ?>
								</td>
							</tr>
						</tbody>
					</table>
					<?php submit_button( __( 'Save account', 'gshoping' ) ); ?>
				</form>
			<?php endif; ?>

			<?php if ( isset( $_GET['simple_txn'] ) && 'saved' === sanitize_key( wp_unslash( $_GET['simple_txn'] ) ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html__( 'Income or expense transaction posted.', 'gshoping' ); ?></p></div>
			<?php elseif ( isset( $_GET['simple_txn'] ) && 'error' === sanitize_key( wp_unslash( $_GET['simple_txn'] ) ) ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html__( 'Transaction was not saved. Check its type, category, amount and payment account.', 'gshoping' ); ?></p></div>
			<?php endif; ?>

			<h2><?php echo esc_html__( 'Record income or expense', 'gshoping' ); ?></h2>
			<p><?php echo esc_html__( 'Use this form for cash or bank transactions only. Credit purchases, supplier invoices, payroll and tax adjustments need their dedicated workflows or accountant review.', 'gshoping' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="gshoping_record_simple_transaction">
				<input type="hidden" name="idempotency_key" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
				<?php wp_nonce_field( 'gshoping_record_simple_transaction' ); ?>
				<table class="form-table">
					<tbody>
						<tr>
							<th><label for="gshoping-simple-type"><?php echo esc_html__( 'Transaction type', 'gshoping' ); ?></label></th>
							<td><select id="gshoping-simple-type" name="type" required><option value="expense"><?php echo esc_html__( 'Expense', 'gshoping' ); ?></option><option value="income"><?php echo esc_html__( 'Other income', 'gshoping' ); ?></option></select></td>
						</tr>
						<tr>
							<th><label for="gshoping-simple-date"><?php echo esc_html__( 'Date', 'gshoping' ); ?></label></th>
							<td><input type="date" id="gshoping-simple-date" name="entry_date" value="<?php echo esc_attr( current_time( 'Y-m-d' ) ); ?>" required></td>
						</tr>
						<tr>
							<th><label for="gshoping-simple-description"><?php echo esc_html__( 'Description', 'gshoping' ); ?></label></th>
							<td><input class="regular-text" id="gshoping-simple-description" name="description" maxlength="255" required></td>
						</tr>
						<tr>
							<th><label for="gshoping-simple-amount"><?php echo esc_html__( 'Amount (NPR)', 'gshoping' ); ?></label></th>
							<td><input type="number" id="gshoping-simple-amount" name="amount" min="0.01" step="0.01" required></td>
						</tr>
						<tr>
							<th><label for="gshoping-simple-category"><?php echo esc_html__( 'Income / expense category', 'gshoping' ); ?></label></th>
							<td>
								<select id="gshoping-simple-category" name="category_account_id" required>
									<option value=""><?php echo esc_html__( 'Select a category', 'gshoping' ); ?></option>
									<?php foreach ( $active_accounts as $account ) : ?>
										<?php if ( in_array( $account->account_type, array( 'income', 'expense' ), true ) ) : ?>
											<option value="<?php echo esc_attr( $account->id ); ?>"><?php echo esc_html( $account->account_code . ' — ' . $account->name . ' (' . $account->account_type . ')' ); ?></option>
										<?php endif; ?>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>
						<tr>
							<th><label for="gshoping-simple-payment"><?php echo esc_html__( 'Cash / bank account', 'gshoping' ); ?></label></th>
							<td>
								<select id="gshoping-simple-payment" name="payment_account_id" required>
									<option value=""><?php echo esc_html__( 'Select payment account', 'gshoping' ); ?></option>
									<?php foreach ( $active_accounts as $account ) : ?>
										<?php if ( 'asset' === $account->account_type && preg_match( '/^10[0-9]{2}$/', $account->account_code ) ) : ?>
											<option value="<?php echo esc_attr( $account->id ); ?>"><?php echo esc_html( $account->account_code . ' — ' . $account->name ); ?></option>
										<?php endif; ?>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>
						<tr>
							<th><label for="gshoping-simple-memo"><?php echo esc_html__( 'Reference / note', 'gshoping' ); ?></label></th>
							<td><input class="regular-text" id="gshoping-simple-memo" name="memo" maxlength="255"></td>
						</tr>
					</tbody>
				</table>
				<?php submit_button( __( 'Record transaction', 'gshoping' ) ); ?>
			</form>

			<h2><?php echo esc_html__( 'Post a manual journal entry', 'gshoping' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="gshoping_post_journal_entry">
				<input type="hidden" name="idempotency_key" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
				<?php wp_nonce_field( 'gshoping_post_journal_entry' ); ?>
				<table class="form-table">
					<tbody>
						<tr>
							<th><label for="gshoping-journal-date"><?php echo esc_html__( 'Date', 'gshoping' ); ?></label></th>
							<td><input type="date" id="gshoping-journal-date" name="entry_date" value="<?php echo esc_attr( current_time( 'Y-m-d' ) ); ?>" required></td>
						</tr>
						<tr>
							<th><label for="gshoping-journal-description"><?php echo esc_html__( 'Description', 'gshoping' ); ?></label></th>
							<td><input class="regular-text" id="gshoping-journal-description" name="description" maxlength="255" required></td>
						</tr>
					</tbody>
				</table>
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php echo esc_html__( 'Account', 'gshoping' ); ?></th>
							<th><?php echo esc_html__( 'Debit', 'gshoping' ); ?></th>
							<th><?php echo esc_html__( 'Credit', 'gshoping' ); ?></th>
							<th><?php echo esc_html__( 'Line memo', 'gshoping' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php for ( $row = 0; $row < 6; ++$row ) : ?>
						<tr>
							<td>
								<select name="line_account[]" aria-label="<?php echo esc_attr__( 'Account', 'gshoping' ); ?>">
									<option value="0"><?php echo esc_html__( 'Select account', 'gshoping' ); ?></option>
									<?php foreach ( $active_accounts as $account ) : ?>
										<option value="<?php echo esc_attr( $account->id ); ?>"><?php echo esc_html( $account->account_code . ' — ' . $account->name ); ?></option>
									<?php endforeach; ?>
								</select>
							</td>
							<td><input type="number" min="0" step="0.01" name="line_debit[]" inputmode="decimal"></td>
							<td><input type="number" min="0" step="0.01" name="line_credit[]" inputmode="decimal"></td>
							<td><input type="text" name="line_memo[]" maxlength="255"></td>
						</tr>
					<?php endfor; ?>
					</tbody>
				</table>
				<?php submit_button( __( 'Post balanced journal', 'gshoping' ) ); ?>
			</form>

			<h2><?php echo esc_html__( 'Trial balance', 'gshoping' ); ?></h2>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php echo esc_html__( 'Account', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Type', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Debit total', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Credit total', 'gshoping' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php
				$trial_debit = 0.0;
				$trial_credit = 0.0;
				foreach ( $trial_balance as $balance ) :
					$trial_debit += (float) $balance->debit_total;
					$trial_credit += (float) $balance->credit_total;
					?>
					<tr>
						<td><?php echo esc_html( $balance->account_code . ' — ' . $balance->name ); ?></td>
						<td><?php echo esc_html( ucfirst( $balance->account_type ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( (float) $balance->debit_total, 2 ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( (float) $balance->credit_total, 2 ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
				<tfoot>
					<tr>
						<th colspan="2"><?php echo esc_html__( 'Totals', 'gshoping' ); ?></th>
						<th><?php echo esc_html( number_format_i18n( $trial_debit, 2 ) ); ?></th>
						<th><?php echo esc_html( number_format_i18n( $trial_credit, 2 ) ); ?></th>
					</tr>
				</tfoot>
			</table>

			<h2><?php echo esc_html__( 'Financial reports', 'gshoping' ); ?></h2>
			<div class="gshoping-accounting-reports">
				<h3><?php echo esc_html__( 'General ledger', 'gshoping' ); ?></h3>
				<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
					<input type="hidden" name="page" value="gshoping-accounting">
					<input type="hidden" name="report" value="general_ledger">
					<label for="gshoping-ledger-account"><?php echo esc_html__( 'Account', 'gshoping' ); ?></label>
					<select id="gshoping-ledger-account" name="ledger_account">
						<option value="0"><?php echo esc_html__( 'Select account', 'gshoping' ); ?></option>
						<?php foreach ( $accounts as $account ) : ?>
							<option value="<?php echo esc_attr( $account->id ); ?>" <?php selected( $ledger_account_id, (int) $account->id ); ?>><?php echo esc_html( $account->account_code . ' — ' . $account->name ); ?></option>
						<?php endforeach; ?>
					</select>
					<label for="gshoping-ledger-from"><?php echo esc_html__( 'From', 'gshoping' ); ?></label>
					<input type="date" id="gshoping-ledger-from" name="report_from" value="<?php echo esc_attr( $report_from ); ?>">
					<label for="gshoping-ledger-to"><?php echo esc_html__( 'To', 'gshoping' ); ?></label>
					<input type="date" id="gshoping-ledger-to" name="report_to" value="<?php echo esc_attr( $report_to ); ?>">
					<?php submit_button( __( 'View general ledger', 'gshoping' ), 'secondary', 'submit', false ); ?>
				</form>
				<?php if ( 'general_ledger' === $report_type ) : ?>
					<?php if ( is_wp_error( $general_ledger ) ) : ?>
						<p class="notice notice-error inline"><?php echo esc_html( $general_ledger->get_error_message() ); ?></p>
					<?php else : ?>
						<h4><?php echo esc_html( $general_ledger['account']->account_code . ' — ' . $general_ledger['account']->name ); ?></h4>
						<?php
						/* translators: %s: Opening account balance. */
						$opening_balance_text = sprintf( __( 'Opening balance: %s', 'gshoping' ), $general_ledger['opening_balance'] );
						?>
						<p><?php echo esc_html( $opening_balance_text ); ?></p>
						<table class="widefat striped">
							<thead>
								<tr>
									<th><?php echo esc_html__( 'Date', 'gshoping' ); ?></th>
									<th><?php echo esc_html__( 'Entry', 'gshoping' ); ?></th>
									<th><?php echo esc_html__( 'Description / memo', 'gshoping' ); ?></th>
									<th><?php echo esc_html__( 'Debit', 'gshoping' ); ?></th>
									<th><?php echo esc_html__( 'Credit', 'gshoping' ); ?></th>
									<th><?php echo esc_html__( 'Running balance', 'gshoping' ); ?></th>
								</tr>
							</thead>
							<tbody>
							<?php foreach ( $general_ledger['lines'] as $ledger_line ) : ?>
								<tr>
									<td><?php echo esc_html( $ledger_line->entry_date ); ?></td>
									<td><?php echo esc_html( $ledger_line->entry_number ); ?></td>
									<td><?php echo esc_html( $ledger_line->description . ( $ledger_line->memo ? ' — ' . $ledger_line->memo : '' ) ); ?></td>
									<td><?php echo esc_html( number_format_i18n( (float) $ledger_line->debit, 2 ) ); ?></td>
									<td><?php echo esc_html( number_format_i18n( (float) $ledger_line->credit, 2 ) ); ?></td>
									<td><?php echo esc_html( number_format_i18n( (float) $ledger_line->running_balance, 2 ) ); ?></td>
								</tr>
							<?php endforeach; ?>
							<?php if ( empty( $general_ledger['lines'] ) ) : ?>
								<tr><td colspan="6"><?php echo esc_html__( 'No activity in this date range.', 'gshoping' ); ?></td></tr>
							<?php endif; ?>
							</tbody>
						</table>
						<?php
						/* translators: %s: Closing account balance. */
						$closing_balance_text = sprintf( __( 'Closing balance: %s', 'gshoping' ), $general_ledger['closing_balance'] );
						?>
						<p><strong><?php echo esc_html( $closing_balance_text ); ?></strong></p>
					<?php endif; ?>
				<?php endif; ?>

				<h3><?php echo esc_html__( 'Income statement', 'gshoping' ); ?></h3>
				<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
					<input type="hidden" name="page" value="gshoping-accounting">
					<input type="hidden" name="report" value="income_statement">
					<label for="gshoping-income-from"><?php echo esc_html__( 'From', 'gshoping' ); ?></label>
					<input type="date" id="gshoping-income-from" name="report_from" value="<?php echo esc_attr( $report_from ); ?>">
					<label for="gshoping-income-to"><?php echo esc_html__( 'To', 'gshoping' ); ?></label>
					<input type="date" id="gshoping-income-to" name="report_to" value="<?php echo esc_attr( $report_to ); ?>">
					<?php submit_button( __( 'View income statement', 'gshoping' ), 'secondary', 'submit', false ); ?>
				</form>
				<?php if ( 'income_statement' === $report_type ) : ?>
					<?php if ( is_wp_error( $income_statement ) ) : ?>
						<p class="notice notice-error inline"><?php echo esc_html( $income_statement->get_error_message() ); ?></p>
					<?php else : ?>
						<h4><?php echo esc_html( $income_statement['from_date'] . ' — ' . $income_statement['to_date'] ); ?></h4>
						<table class="widefat striped">
							<thead><tr><th><?php echo esc_html__( 'Income account', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Amount', 'gshoping' ); ?></th></tr></thead>
							<tbody>
							<?php foreach ( $income_statement['income'] as $income_row ) : ?>
								<tr><td><?php echo esc_html( $income_row->account_code . ' — ' . $income_row->name ); ?></td><td><?php echo esc_html( number_format_i18n( (float) $income_row->amount, 2 ) ); ?></td></tr>
							<?php endforeach; ?>
							<tr><th><?php echo esc_html__( 'Total income', 'gshoping' ); ?></th><th><?php echo esc_html( number_format_i18n( (float) $income_statement['income_total'], 2 ) ); ?></th></tr>
							</tbody>
						</table>
						<table class="widefat striped">
							<thead><tr><th><?php echo esc_html__( 'Expense account', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Amount', 'gshoping' ); ?></th></tr></thead>
							<tbody>
							<?php foreach ( $income_statement['expenses'] as $expense_row ) : ?>
								<tr><td><?php echo esc_html( $expense_row->account_code . ' — ' . $expense_row->name ); ?></td><td><?php echo esc_html( number_format_i18n( (float) $expense_row->amount, 2 ) ); ?></td></tr>
							<?php endforeach; ?>
							<tr><th><?php echo esc_html__( 'Total expenses', 'gshoping' ); ?></th><th><?php echo esc_html( number_format_i18n( (float) $income_statement['expense_total'], 2 ) ); ?></th></tr>
							</tbody>
						</table>
						<?php
						/* translators: %s: Net income or loss for the selected period. */
						$net_income_text = sprintf( __( 'Net income: %s', 'gshoping' ), $income_statement['net_income'] );
						?>
						<p><strong><?php echo esc_html( $net_income_text ); ?></strong></p>
					<?php endif; ?>
				<?php endif; ?>

				<h3><?php echo esc_html__( 'Balance sheet', 'gshoping' ); ?></h3>
				<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
					<input type="hidden" name="page" value="gshoping-accounting">
					<input type="hidden" name="report" value="balance_sheet">
					<label for="gshoping-balance-date"><?php echo esc_html__( 'As of', 'gshoping' ); ?></label>
					<input type="date" id="gshoping-balance-date" name="balance_as_of" value="<?php echo esc_attr( $balance_as_of ); ?>">
					<?php submit_button( __( 'View balance sheet', 'gshoping' ), 'secondary', 'submit', false ); ?>
				</form>
				<?php if ( 'balance_sheet' === $report_type ) : ?>
					<?php if ( is_wp_error( $balance_sheet ) ) : ?>
						<p class="notice notice-error inline"><?php echo esc_html( $balance_sheet->get_error_message() ); ?></p>
					<?php else : ?>
						<h4><?php echo esc_html( $balance_sheet['as_of_date'] ); ?></h4>
						<table class="widefat striped">
							<thead><tr><th><?php echo esc_html__( 'Asset', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Balance', 'gshoping' ); ?></th></tr></thead>
							<tbody>
							<?php foreach ( $balance_sheet['assets'] as $asset_row ) : ?>
								<tr><td><?php echo esc_html( $asset_row->account_code . ' — ' . $asset_row->name ); ?></td><td><?php echo esc_html( number_format_i18n( (float) $asset_row->amount, 2 ) ); ?></td></tr>
							<?php endforeach; ?>
							<tr><th><?php echo esc_html__( 'Total assets', 'gshoping' ); ?></th><th><?php echo esc_html( number_format_i18n( (float) $balance_sheet['asset_total'], 2 ) ); ?></th></tr>
							</tbody>
						</table>
						<table class="widefat striped">
							<thead><tr><th><?php echo esc_html__( 'Liabilities and equity', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Balance', 'gshoping' ); ?></th></tr></thead>
							<tbody>
							<?php foreach ( $balance_sheet['liabilities'] as $liability_row ) : ?>
								<tr><td><?php echo esc_html( $liability_row->account_code . ' — ' . $liability_row->name ); ?></td><td><?php echo esc_html( number_format_i18n( (float) $liability_row->amount, 2 ) ); ?></td></tr>
							<?php endforeach; ?>
							<tr><th><?php echo esc_html__( 'Total liabilities', 'gshoping' ); ?></th><th><?php echo esc_html( number_format_i18n( (float) $balance_sheet['liability_total'], 2 ) ); ?></th></tr>
							<?php foreach ( $balance_sheet['equity'] as $equity_row ) : ?>
								<tr><td><?php echo esc_html( $equity_row->account_code . ' — ' . $equity_row->name ); ?></td><td><?php echo esc_html( number_format_i18n( (float) $equity_row->amount, 2 ) ); ?></td></tr>
							<?php endforeach; ?>
							<tr><td><?php echo esc_html__( 'Unclosed earnings', 'gshoping' ); ?></td><td><?php echo esc_html( number_format_i18n( (float) $balance_sheet['unclosed_earnings'], 2 ) ); ?></td></tr>
							<tr><th><?php echo esc_html__( 'Total liabilities and equity', 'gshoping' ); ?></th><th><?php echo esc_html( number_format_i18n( (float) $balance_sheet['liabilities_and_equity'], 2 ) ); ?></th></tr>
							</tbody>
						</table>
						<p><strong><?php echo esc_html( $balance_sheet['is_balanced'] ? __( 'Balanced', 'gshoping' ) : __( 'Out of balance', 'gshoping' ) ); ?></strong></p>
					<?php endif; ?>
				<?php endif; ?>
			</div>

			<h3><?php echo esc_html__( 'Cash-flow summary', 'gshoping' ); ?></h3>
			<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
				<input type="hidden" name="page" value="gshoping-accounting">
				<input type="hidden" name="report" value="cash_flow">
				<label for="gshoping-cash-flow-from"><?php echo esc_html__( 'From', 'gshoping' ); ?></label>
				<input type="date" id="gshoping-cash-flow-from" name="report_from" value="<?php echo esc_attr( $report_from ); ?>">
				<label for="gshoping-cash-flow-to"><?php echo esc_html__( 'To', 'gshoping' ); ?></label>
				<input type="date" id="gshoping-cash-flow-to" name="report_to" value="<?php echo esc_attr( $report_to ); ?>">
				<?php submit_button( __( 'View cash-flow summary', 'gshoping' ), 'secondary', 'submit', false ); ?>
			</form>
			<?php if ( 'cash_flow' === $report_type ) : ?>
				<?php if ( is_wp_error( $cash_flow ) ) : ?>
					<p class="notice notice-error inline"><?php echo esc_html( $cash_flow->get_error_message() ); ?></p>
				<?php else : ?>
					<h4><?php echo esc_html( $cash_flow['from_date'] . ' — ' . $cash_flow['to_date'] ); ?></h4>
					<table class="widefat striped">
						<thead><tr><th><?php echo esc_html__( 'Cash / bank account', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Opening', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Inflows', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Outflows', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Closing', 'gshoping' ); ?></th></tr></thead>
						<tbody>
						<?php foreach ( $cash_flow['accounts'] as $cash_row ) : ?>
							<tr><td><?php echo esc_html( $cash_row->account_code . ' — ' . $cash_row->name ); ?></td><td><?php echo esc_html( number_format_i18n( (float) $cash_row->opening_balance, 2 ) ); ?></td><td><?php echo esc_html( number_format_i18n( (float) $cash_row->inflows, 2 ) ); ?></td><td><?php echo esc_html( number_format_i18n( (float) $cash_row->outflows, 2 ) ); ?></td><td><?php echo esc_html( number_format_i18n( (float) $cash_row->closing_balance, 2 ) ); ?></td></tr>
						<?php endforeach; ?>
						</tbody>
						<tfoot><tr><th><?php echo esc_html__( 'Total cash and cash equivalents', 'gshoping' ); ?></th><th><?php echo esc_html( number_format_i18n( (float) $cash_flow['opening_balance'], 2 ) ); ?></th><th><?php echo esc_html( number_format_i18n( (float) $cash_flow['inflows'], 2 ) ); ?></th><th><?php echo esc_html( number_format_i18n( (float) $cash_flow['outflows'], 2 ) ); ?></th><th><?php echo esc_html( number_format_i18n( (float) $cash_flow['closing_balance'], 2 ) ); ?></th></tr></tfoot>
					</table>
					<p><strong><?php echo esc_html( sprintf( __( 'Net cash movement: %s', 'gshoping' ), number_format_i18n( (float) $cash_flow['net_change'], 2 ) ) ); ?></strong></p>
					<p><?php echo esc_html__( 'Includes posted ledger movements in active 10xx cash, bank and clearing accounts only. It does not reconcile bank statements or classify operating, investing and financing activities.', 'gshoping' ); ?></p>
				<?php endif; ?>
			<?php endif; ?>

			<h2><?php echo esc_html__( 'Recent journal entries', 'gshoping' ); ?></h2>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php echo esc_html__( 'Entry', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Date', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Description', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Debit total', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Credit total', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Details', 'gshoping' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( $entries as $entry ) : ?>
					<?php
					$entry_url = add_query_arg(
						array(
							'page'     => 'gshoping-accounting',
							'entry_id' => $entry->id,
						),
						admin_url( 'admin.php' )
					);
					?>
					<tr>
						<td><?php echo esc_html( $entry->entry_number ); ?></td>
						<td><?php echo esc_html( $entry->entry_date ); ?></td>
						<td><?php echo esc_html( $entry->description ); ?></td>
						<td><?php echo esc_html( number_format_i18n( (float) $entry->total_debit, 2 ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( (float) $entry->total_credit, 2 ) ); ?></td>
						<td><a href="<?php echo esc_url( $entry_url ); ?>"><?php echo esc_html__( 'View lines', 'gshoping' ); ?></a></td>
					</tr>
				<?php endforeach; ?>
				<?php if ( empty( $entries ) ) : ?>
					<tr><td colspan="6"><?php echo esc_html__( 'No journal entries posted yet.', 'gshoping' ); ?></td></tr>
				<?php endif; ?>
				</tbody>
			</table>
			<?php if ( $selected_entry ) : ?>
				<?php /* translators: %s: Journal entry number. */ ?>
				<h2><?php echo esc_html( sprintf( __( 'Journal details: %s', 'gshoping' ), $selected_entry->entry_number ) ); ?></h2>
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php echo esc_html__( 'Account', 'gshoping' ); ?></th>
							<th><?php echo esc_html__( 'Memo', 'gshoping' ); ?></th>
							<th><?php echo esc_html__( 'Debit', 'gshoping' ); ?></th>
							<th><?php echo esc_html__( 'Credit', 'gshoping' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $selected_entry->lines as $line ) : ?>
						<tr>
							<td><?php echo esc_html( $line->account_code . ' — ' . $line->account_name ); ?></td>
							<td><?php echo esc_html( $line->memo ); ?></td>
							<td><?php echo esc_html( number_format_i18n( (float) $line->debit, 2 ) ); ?></td>
							<td><?php echo esc_html( number_format_i18n( (float) $line->credit, 2 ) ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<?php if ( $selected_entry->reversal_of ) : ?>
					<?php /* translators: %d: Original journal entry ID. */ ?>
					<p><?php echo esc_html( sprintf( __( 'This is a reversal of journal entry #%d.', 'gshoping' ), (int) $selected_entry->reversal_of ) ); ?></p>
				<?php elseif ( $selected_entry->reversed_by_id ) : ?>
					<?php /* translators: %d: Reversal journal entry ID. */ ?>
					<p><?php echo esc_html( sprintf( __( 'This entry has been reversed by journal entry #%d.', 'gshoping' ), $selected_entry->reversed_by_id ) ); ?></p>
				<?php else : ?>
					<h3><?php echo esc_html__( 'Reverse this posted entry', 'gshoping' ); ?></h3>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="gshoping_reverse_journal_entry">
						<input type="hidden" name="entry_id" value="<?php echo esc_attr( $selected_entry->id ); ?>">
						<input type="hidden" name="request_key" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
						<?php wp_nonce_field( 'gshoping_reverse_journal_entry_' . $selected_entry->id ); ?>
						<label for="gshoping-reversal-date"><?php echo esc_html__( 'Reversal date', 'gshoping' ); ?></label>
						<input type="date" id="gshoping-reversal-date" name="reversal_date" value="<?php echo esc_attr( current_time( 'Y-m-d' ) ); ?>" required>
						<?php submit_button( __( 'Create full reversal', 'gshoping' ), 'secondary', 'submit', false ); ?>
					</form>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}
}

			)
		);
		$opening = 0;
		$inflows = 0;
		$outflows = 0;
		foreach ( $rows as $row ) {
			$opening_debit = self::parse_amount( $row->opening_debit );
			$opening_credit = self::parse_amount( $row->opening_credit );
			$in = self::parse_amount( $row->period_in );
			$out = self::parse_amount( $row->period_out );
			$row->opening_balance = self::cents_to_decimal( $opening_debit['cents'] - $opening_credit['cents'] );
			$row->inflows = self::cents_to_decimal( $in['cents'] );
			$row->outflows = self::cents_to_decimal( $out['cents'] );
			$row->closing_balance = self::cents_to_decimal( $opening_debit['cents'] - $opening_credit['cents'] + $in['cents'] - $out['cents'] );
			$opening += $opening_debit['cents'] - $opening_credit['cents'];
			$inflows += $in['cents'];
			$outflows += $out['cents'];
		}
		return array(
			'from_date' => $from_date,
			'to_date' => $to_date,
			'accounts' => $rows,
			'opening_balance' => self::cents_to_decimal( $opening ),
			'inflows' => self::cents_to_decimal( $inflows ),
			'outflows' => self::cents_to_decimal( $outflows ),
			'net_change' => self::cents_to_decimal( $inflows - $outflows ),
			'closing_balance' => self::cents_to_decimal( $opening + $inflows - $outflows ),
		);
	}

	/**
	 * Build an income statement from posted income and expense accounts.
	 *
	 * @param string $from_date Inclusive start date.
	 * @param string $to_date Inclusive end date.
	 * @return array|WP_Error
	 */
	public static function get_income_statement( $from_date, $to_date ) {
		$from_date = self::text_value( $from_date );
		$to_date = self::text_value( $to_date );
		$from = DateTime::createFromFormat( '!Y-m-d', $from_date );
		$to = DateTime::createFromFormat( '!Y-m-d', $to_date );
		if ( ! $from || $from->format( 'Y-m-d' ) !== $from_date || ! $to || $to->format( 'Y-m-d' ) !== $to_date || $from_date > $to_date ) {
			return new WP_Error( 'gshoping_income_date_invalid', __( 'Choose a valid income statement date range.', 'gshoping' ) );
		}
		$totals = self::get_report_totals( array( 'income', 'expense' ), $to_date, $from_date );
		$income = array();
		$expenses = array();
		$income_total = 0;
		$expense_total = 0;
		foreach ( $totals as $row ) {
			$debit = self::parse_amount( $row->debit_total );
			$credit = self::parse_amount( $row->credit_total );
			if ( 'income' === $row->account_type ) {
				$amount = $credit['cents'] - $debit['cents'];
				$income_total += $amount;
				$row->amount = self::cents_to_decimal( $amount );
				$income[] = $row;
			} else {
				$amount = $debit['cents'] - $credit['cents'];
				$expense_total += $amount;
				$row->amount = self::cents_to_decimal( $amount );
				$expenses[] = $row;
			}
		}
		return array(
			'from_date'     => $from_date,
			'to_date'       => $to_date,
			'income'        => $income,
			'expenses'      => $expenses,
			'income_total'  => self::cents_to_decimal( $income_total ),
			'expense_total' => self::cents_to_decimal( $expense_total ),
			'net_income'    => self::cents_to_decimal( $income_total - $expense_total ),
		);
	}

	/**
	 * Build a balance sheet including unclosed current earnings.
	 *
	 * @param string $as_of_date Inclusive reporting date.
	 * @return array|WP_Error
	 */
	public static function get_balance_sheet( $as_of_date ) {
		$as_of_date = self::text_value( $as_of_date );
		$date = DateTime::createFromFormat( '!Y-m-d', $as_of_date );
		if ( ! $date || $date->format( 'Y-m-d' ) !== $as_of_date ) {
			return new WP_Error( 'gshoping_balance_date_invalid', __( 'Choose a valid balance sheet date.', 'gshoping' ) );
		}
		$totals = self::get_report_totals( array( 'asset', 'liability', 'equity', 'income', 'expense' ), $as_of_date );
		$assets = array();
		$liabilities = array();
		$equity = array();
		$asset_total = 0;
		$liability_total = 0;
		$equity_total = 0;
		$income_total = 0;
		$expense_total = 0;
		foreach ( $totals as $row ) {
			$debit = self::parse_amount( $row->debit_total );
			$credit = self::parse_amount( $row->credit_total );
			if ( 'asset' === $row->account_type ) {
				$amount = $debit['cents'] - $credit['cents'];
				$asset_total += $amount;
				$row->amount = self::cents_to_decimal( $amount );
				$assets[] = $row;
			} elseif ( 'liability' === $row->account_type ) {
				$amount = $credit['cents'] - $debit['cents'];
				$liability_total += $amount;
				$row->amount = self::cents_to_decimal( $amount );
				$liabilities[] = $row;
			} elseif ( 'equity' === $row->account_type ) {
				$amount = $credit['cents'] - $debit['cents'];
				$equity_total += $amount;
				$row->amount = self::cents_to_decimal( $amount );
				$equity[] = $row;
			} elseif ( 'income' === $row->account_type ) {
				$income_total += $credit['cents'] - $debit['cents'];
			} elseif ( 'expense' === $row->account_type ) {
				$expense_total += $debit['cents'] - $credit['cents'];
			}
		}
		$unclosed_earnings = $income_total - $expense_total;
		$liabilities_and_equity = $liability_total + $equity_total + $unclosed_earnings;
		return array(
			'as_of_date'               => $as_of_date,
			'assets'                   => $assets,
			'liabilities'              => $liabilities,
			'equity'                   => $equity,
			'asset_total'              => self::cents_to_decimal( $asset_total ),
			'liability_total'          => self::cents_to_decimal( $liability_total ),
			'equity_total'             => self::cents_to_decimal( $equity_total ),
			'unclosed_earnings'        => self::cents_to_decimal( $unclosed_earnings ),
			'liabilities_and_equity'   => self::cents_to_decimal( $liabilities_and_equity ),
			'is_balanced'              => $asset_total === $liabilities_and_equity,
		);
	}

	/**
	 * Register accounting administration.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 40 );
		add_action( 'admin_post_gshoping_post_journal_entry', array( __CLASS__, 'handle_post' ) );
		add_action( 'admin_post_gshoping_record_simple_transaction', array( __CLASS__, 'handle_simple_transaction' ) );
		add_action( 'admin_post_gshoping_create_account', array( __CLASS__, 'handle_create_account' ) );
		add_action( 'admin_post_gshoping_update_account', array( __CLASS__, 'handle_update_account' ) );
		add_action( 'admin_post_gshoping_reverse_journal_entry', array( __CLASS__, 'handle_reverse' ) );
	}

	/**
	 * Add the accounting page below Gshoping.
	 */
	public static function menu() {
		add_submenu_page(
			'gshoping',
			__( 'Accounting', 'gshoping' ),
			__( 'Accounting', 'gshoping' ),
			'gshoping_manage_accounting',
			'gshoping-accounting',
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Handle a simple income or expense form submission.
	 */
	public static function handle_simple_transaction() {
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			wp_die( esc_html__( 'You do not have permission to record income or expenses.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'gshoping_record_simple_transaction' );
		$raw = isset( $_POST ) ? map_deep( wp_unslash( $_POST ), 'sanitize_text_field' ) : array();
		$result = self::post_expense_or_income(
			array(
				'type'                => isset( $raw['type'] ) ? $raw['type'] : '',
				'entry_date'          => isset( $raw['entry_date'] ) ? $raw['entry_date'] : '',
				'description'         => isset( $raw['description'] ) ? $raw['description'] : '',
				'amount'              => isset( $raw['amount'] ) ? $raw['amount'] : '',
				'category_account_id' => isset( $raw['category_account_id'] ) ? $raw['category_account_id'] : 0,
				'payment_account_id'  => isset( $raw['payment_account_id'] ) ? $raw['payment_account_id'] : 0,
				'memo'                => isset( $raw['memo'] ) ? $raw['memo'] : '',
				'idempotency_key'     => isset( $raw['idempotency_key'] ) ? $raw['idempotency_key'] : '',
			)
		);
		$redirect = add_query_arg(
			array(
				'page'        => 'gshoping-accounting',
				'simple_txn'  => is_wp_error( $result ) ? 'error' : 'saved',
				'entry_id'    => is_wp_error( $result ) ? 0 : absint( $result ),
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Handle manual journal posting.
	 */
	public static function handle_post() {
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			wp_die( esc_html__( 'You do not have permission to post journal entries.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'gshoping_post_journal_entry' );
		$raw = isset( $_POST ) ? map_deep( wp_unslash( $_POST ), 'sanitize_text_field' ) : array();
		$lines = array();
		$account_ids = isset( $raw['line_account'] ) && is_array( $raw['line_account'] ) ? $raw['line_account'] : array();
		$debits = isset( $raw['line_debit'] ) && is_array( $raw['line_debit'] ) ? $raw['line_debit'] : array();
		$credits = isset( $raw['line_credit'] ) && is_array( $raw['line_credit'] ) ? $raw['line_credit'] : array();
		$memos = isset( $raw['line_memo'] ) && is_array( $raw['line_memo'] ) ? $raw['line_memo'] : array();
		foreach ( $account_ids as $index => $account_id ) {
			$lines[] = array(
				'account_id' => absint( $account_id ),
				'debit'      => isset( $debits[ $index ] ) ? $debits[ $index ] : '0',
				'credit'     => isset( $credits[ $index ] ) ? $credits[ $index ] : '0',
				'memo'       => isset( $memos[ $index ] ) ? $memos[ $index ] : '',
			);
		}
		$result = self::post_entry(
			array(
				'entry_date'      => isset( $raw['entry_date'] ) ? $raw['entry_date'] : '',
				'description'     => isset( $raw['description'] ) ? $raw['description'] : '',
				'idempotency_key' => isset( $raw['idempotency_key'] ) ? $raw['idempotency_key'] : '',
				'source_type'     => 'manual',
				'lines'           => $lines,
			)
		);
		$redirect = add_query_arg(
			array(
				'page'     => 'gshoping-accounting',
				'journal'  => is_wp_error( $result ) ? 'error' : 'posted',
				'entry_id' => is_wp_error( $result ) ? 0 : $result,
				'error'    => is_wp_error( $result ) ? $result->get_error_code() : '',
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Handle creation of a custom account.
	 */
	public static function handle_create_account() {
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage accounts.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'gshoping_create_account' );
		$raw = map_deep( wp_unslash( $_POST ), 'sanitize_text_field' );
		$result = self::create_account(
			array(
				'account_code'   => isset( $raw['account_code'] ) ? $raw['account_code'] : '',
				'name'           => isset( $raw['name'] ) ? $raw['name'] : '',
				'account_type'   => isset( $raw['account_type'] ) ? $raw['account_type'] : '',
				'normal_balance' => isset( $raw['normal_balance'] ) ? $raw['normal_balance'] : '',
			)
		);
		$redirect = add_query_arg(
			array(
				'page'        => 'gshoping-accounting',
				'account'     => is_wp_error( $result ) ? 'error' : 'saved',
				'account_id'  => is_wp_error( $result ) ? 0 : $result,
				'account_err' => is_wp_error( $result ) ? $result->get_error_code() : '',
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Handle editing a custom account.
	 */
	public static function handle_update_account() {
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage accounts.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		$raw = map_deep( wp_unslash( $_POST ), 'sanitize_text_field' );
		$account_id = isset( $raw['account_id'] ) ? absint( $raw['account_id'] ) : 0;
		check_admin_referer( 'gshoping_update_account_' . $account_id );
		$result = self::update_account(
			$account_id,
			array(
				'account_code'   => isset( $raw['account_code'] ) ? $raw['account_code'] : '',
				'name'           => isset( $raw['name'] ) ? $raw['name'] : '',
				'account_type'   => isset( $raw['account_type'] ) ? $raw['account_type'] : '',
				'normal_balance' => isset( $raw['normal_balance'] ) ? $raw['normal_balance'] : '',
				'is_active'      => isset( $raw['is_active'] ) ? $raw['is_active'] : '0',
			)
		);
		$redirect = add_query_arg(
			array(
				'page'        => 'gshoping-accounting',
				'account'     => is_wp_error( $result ) ? 'error' : 'updated',
				'account_id'  => $account_id,
				'account_err' => is_wp_error( $result ) ? $result->get_error_code() : '',
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Handle a full reversal of a posted journal entry.
	 */
	public static function handle_reverse() {
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			wp_die( esc_html__( 'You do not have permission to reverse journal entries.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		$raw = map_deep( wp_unslash( $_POST ), 'sanitize_text_field' );
		$entry_id = isset( $raw['entry_id'] ) ? absint( $raw['entry_id'] ) : 0;
		check_admin_referer( 'gshoping_reverse_journal_entry_' . $entry_id );
		$result = self::reverse_entry(
			$entry_id,
			isset( $raw['request_key'] ) ? $raw['request_key'] : '',
			isset( $raw['reversal_date'] ) ? $raw['reversal_date'] : ''
		);
		$redirect = add_query_arg(
			array(
				'page'     => 'gshoping-accounting',
				'entry_id' => $entry_id,
				'journal'  => is_wp_error( $result ) ? 'error' : 'reversed',
				'reversal_id' => is_wp_error( $result ) ? 0 : $result,
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Render chart of accounts, manual journal form and trial balance.
	 */
	public static function render_page() {
		global $wpdb;
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			wp_die( esc_html__( 'You do not have permission to view accounting.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		$accounts = self::get_accounts( true );
		$active_accounts = self::get_accounts();
		$account_types = array( 'asset', 'liability', 'equity', 'income', 'expense' );
		$entries = self::get_recent_entries( 25 );
		$trial_balance = self::get_trial_balance();
		$selected_id = isset( $_GET['entry_id'] ) ? absint( wp_unslash( $_GET['entry_id'] ) ) : 0;
		$selected_entry = $selected_id ? self::get_entry( $selected_id ) : null;
		$selected_account_id = isset( $_GET['account_id'] ) ? absint( wp_unslash( $_GET['account_id'] ) ) : 0;
		$selected_account = $selected_account_id ? self::get_account( $selected_account_id ) : null;
		$report_type = isset( $_GET['report'] ) ? sanitize_key( wp_unslash( $_GET['report'] ) ) : '';
		$report_from = isset( $_GET['report_from'] ) ? sanitize_text_field( wp_unslash( $_GET['report_from'] ) ) : current_time( 'Y-01-01' );
		$report_to = isset( $_GET['report_to'] ) ? sanitize_text_field( wp_unslash( $_GET['report_to'] ) ) : current_time( 'Y-m-d' );
		$ledger_account_id = isset( $_GET['ledger_account'] ) ? absint( wp_unslash( $_GET['ledger_account'] ) ) : 0;
		$balance_as_of = isset( $_GET['balance_as_of'] ) ? sanitize_text_field( wp_unslash( $_GET['balance_as_of'] ) ) : current_time( 'Y-m-d' );
		$general_ledger = 'general_ledger' === $report_type ? self::get_general_ledger( $ledger_account_id, $report_from, $report_to ) : null;
		$income_statement = 'income_statement' === $report_type ? self::get_income_statement( $report_from, $report_to ) : null;
		$balance_sheet = 'balance_sheet' === $report_type ? self::get_balance_sheet( $balance_as_of ) : null;
		$account_has_entries = false;
		if ( $selected_account ) {
			$account_has_entries = (bool) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(*) FROM %i WHERE account_id = %d',
					$wpdb->prefix . 'gshoping_journal_lines',
					$selected_account_id
				)
			);
		}
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Accounting', 'gshoping' ); ?></h1>
			<div class="notice notice-info inline">
				<p><?php echo esc_html__( 'POS tender and revenue, POS returns, and known inventory cost/COGS for supported POS and online WooCommerce sales and returns are posted automatically when stock-cost history is complete. Supplier stock invoices post to Inventory and Accounts Payable; supplier payments post against Accounts Payable and the selected cash/bank method. Immediate cash/bank income and expense entries are also supported. Supplier credit notes, cash/bank statement reconciliation, dedicated cash-flow reporting and statutory tax treatment are not yet fully automated. These are management reports, not approved statutory filings; have an accountant verify the chart and tax treatment before relying on them.', 'gshoping' ); ?></p>
			</div>
			<?php if ( isset( $_GET['journal'] ) && 'posted' === sanitize_key( wp_unslash( $_GET['journal'] ) ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html__( 'Balanced journal entry posted.', 'gshoping' ); ?></p></div>
			<?php elseif ( isset( $_GET['journal'] ) && 'reversed' === sanitize_key( wp_unslash( $_GET['journal'] ) ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html__( 'A full reversal journal entry was posted.', 'gshoping' ); ?></p></div>
			<?php elseif ( isset( $_GET['journal'] ) && 'error' === sanitize_key( wp_unslash( $_GET['journal'] ) ) ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html__( 'Journal action was not completed. Check the entry, date and balanced amounts.', 'gshoping' ); ?></p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['account'] ) && in_array( sanitize_key( wp_unslash( $_GET['account'] ) ), array( 'saved', 'updated' ), true ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html__( 'Account information saved.', 'gshoping' ); ?></p></div>
			<?php elseif ( isset( $_GET['account'] ) && 'error' === sanitize_key( wp_unslash( $_GET['account'] ) ) ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html__( 'Account was not saved. Check the code, name and whether the account has posted history.', 'gshoping' ); ?></p></div>
			<?php endif; ?>

			<h2><?php echo esc_html__( 'Chart of accounts', 'gshoping' ); ?></h2>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php echo esc_html__( 'Code', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Account', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Type', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Normal balance', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Status', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Action', 'gshoping' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( $accounts as $account ) : ?>
					<?php
					$account_url = add_query_arg(
						array(
							'page'       => 'gshoping-accounting',
							'account_id' => $account->id,
						),
						admin_url( 'admin.php' )
					);
					?>
					<tr>
						<td><?php echo esc_html( $account->account_code ); ?></td>
						<td><?php echo esc_html( $account->name ); ?></td>
						<td><?php echo esc_html( ucfirst( $account->account_type ) ); ?></td>
						<td><?php echo esc_html( ucfirst( $account->normal_balance ) ); ?></td>
						<td><?php echo esc_html( (int) $account->is_active ? __( 'Active', 'gshoping' ) : __( 'Inactive', 'gshoping' ) ); ?></td>
						<td>
							<?php if ( ! (int) $account->is_system ) : ?>
								<a class="button button-small" href="<?php echo esc_url( $account_url ); ?>"><?php echo esc_html__( 'Edit', 'gshoping' ); ?></a>
							<?php else : ?>
								<?php echo esc_html__( 'System account', 'gshoping' ); ?>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>

			<h3><?php echo esc_html__( 'Add a custom account', 'gshoping' ); ?></h3>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="gshoping_create_account">
				<?php wp_nonce_field( 'gshoping_create_account' ); ?>
				<table class="form-table">
					<tbody>
						<tr>
							<th><label for="gshoping-new-account-code"><?php echo esc_html__( 'Account code', 'gshoping' ); ?></label></th>
							<td><input class="regular-text" id="gshoping-new-account-code" name="account_code" maxlength="30" required></td>
						</tr>
						<tr>
							<th><label for="gshoping-new-account-name"><?php echo esc_html__( 'Account name', 'gshoping' ); ?></label></th>
							<td><input class="regular-text" id="gshoping-new-account-name" name="name" maxlength="190" required></td>
						</tr>
						<tr>
							<th><label for="gshoping-new-account-type"><?php echo esc_html__( 'Account type', 'gshoping' ); ?></label></th>
							<td>
								<select id="gshoping-new-account-type" name="account_type">
									<option value="asset"><?php echo esc_html__( 'Asset', 'gshoping' ); ?></option>
									<option value="liability"><?php echo esc_html__( 'Liability', 'gshoping' ); ?></option>
									<option value="equity"><?php echo esc_html__( 'Equity', 'gshoping' ); ?></option>
									<option value="income"><?php echo esc_html__( 'Income', 'gshoping' ); ?></option>
									<option value="expense"><?php echo esc_html__( 'Expense', 'gshoping' ); ?></option>
								</select>
							</td>
						</tr>
						<tr>
							<th><label for="gshoping-new-account-balance"><?php echo esc_html__( 'Normal balance', 'gshoping' ); ?></label></th>
							<td>
								<select id="gshoping-new-account-balance" name="normal_balance">
									<option value="debit"><?php echo esc_html__( 'Debit', 'gshoping' ); ?></option>
									<option value="credit"><?php echo esc_html__( 'Credit', 'gshoping' ); ?></option>
								</select>
							</td>
						</tr>
					</tbody>
				</table>
				<?php submit_button( __( 'Add account', 'gshoping' ) ); ?>
			</form>

			<?php if ( $selected_account && ! (int) $selected_account->is_system ) : ?>
				<h3><?php echo esc_html__( 'Edit custom account', 'gshoping' ); ?></h3>
				<?php if ( $account_has_entries ) : ?>
					<div class="notice notice-info inline"><p><?php echo esc_html__( 'This account has posted journal activity. Its code, type and normal balance are locked to preserve historical meaning; only its name can change.', 'gshoping' ); ?></p></div>
				<?php endif; ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="gshoping_update_account">
					<input type="hidden" name="account_id" value="<?php echo esc_attr( $selected_account_id ); ?>">
					<?php wp_nonce_field( 'gshoping_update_account_' . $selected_account_id ); ?>
					<table class="form-table">
						<tbody>
							<tr>
								<th><label for="gshoping-edit-account-code"><?php echo esc_html__( 'Account code', 'gshoping' ); ?></label></th>
								<td><input class="regular-text" id="gshoping-edit-account-code" name="account_code" value="<?php echo esc_attr( $selected_account->account_code ); ?>" maxlength="30" <?php disabled( $account_has_entries ); ?>></td>
							</tr>
							<tr>
								<th><label for="gshoping-edit-account-name"><?php echo esc_html__( 'Account name', 'gshoping' ); ?></label></th>
								<td><input class="regular-text" id="gshoping-edit-account-name" name="name" value="<?php echo esc_attr( $selected_account->name ); ?>" maxlength="190" required></td>
							</tr>
							<tr>
								<th><label for="gshoping-edit-account-type"><?php echo esc_html__( 'Account type', 'gshoping' ); ?></label></th>
								<td>
									<select id="gshoping-edit-account-type" name="account_type" <?php disabled( $account_has_entries ); ?>>
										<?php foreach ( $account_types as $type ) : ?>
											<option value="<?php echo esc_attr( $type ); ?>" <?php selected( $selected_account->account_type, $type ); ?>><?php echo esc_html( ucfirst( $type ) ); ?></option>
										<?php endforeach; ?>
									</select>
									<?php if ( $account_has_entries ) : ?>
										<input type="hidden" name="account_type" value="<?php echo esc_attr( $selected_account->account_type ); ?>">
									<?php endif; ?>
								</td>
							</tr>
							<tr>
								<th><label for="gshoping-edit-account-balance"><?php echo esc_html__( 'Normal balance', 'gshoping' ); ?></label></th>
								<td>
									<select id="gshoping-edit-account-balance" name="normal_balance" <?php disabled( $account_has_entries ); ?>>
										<option value="debit" <?php selected( $selected_account->normal_balance, 'debit' ); ?>><?php echo esc_html__( 'Debit', 'gshoping' ); ?></option>
										<option value="credit" <?php selected( $selected_account->normal_balance, 'credit' ); ?>><?php echo esc_html__( 'Credit', 'gshoping' ); ?></option>
									</select>
									<?php if ( $account_has_entries ) : ?>
										<input type="hidden" name="normal_balance" value="<?php echo esc_attr( $selected_account->normal_balance ); ?>">
									<?php endif; ?>
								</td>
							</tr>
							<tr>
								<th><label for="gshoping-edit-account-active"><?php echo esc_html__( 'Status', 'gshoping' ); ?></label></th>
								<td>
									<select id="gshoping-edit-account-active" name="is_active" <?php disabled( $account_has_entries ); ?>>
										<option value="1" <?php selected( (int) $selected_account->is_active, 1 ); ?>><?php echo esc_html__( 'Active', 'gshoping' ); ?></option>
										<option value="0" <?php selected( (int) $selected_account->is_active, 0 ); ?>><?php echo esc_html__( 'Inactive', 'gshoping' ); ?></option>
									</select>
									<?php if ( $account_has_entries ) : ?>
										<input type="hidden" name="is_active" value="1">
									<?php endif; ?>
								</td>
							</tr>
						</tbody>
					</table>
					<?php submit_button( __( 'Save account', 'gshoping' ) ); ?>
				</form>
			<?php endif; ?>

			<?php if ( isset( $_GET['simple_txn'] ) && 'saved' === sanitize_key( wp_unslash( $_GET['simple_txn'] ) ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html__( 'Income or expense transaction posted.', 'gshoping' ); ?></p></div>
			<?php elseif ( isset( $_GET['simple_txn'] ) && 'error' === sanitize_key( wp_unslash( $_GET['simple_txn'] ) ) ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html__( 'Transaction was not saved. Check its type, category, amount and payment account.', 'gshoping' ); ?></p></div>
			<?php endif; ?>

			<h2><?php echo esc_html__( 'Record income or expense', 'gshoping' ); ?></h2>
			<p><?php echo esc_html__( 'Use this form for cash or bank transactions only. Credit purchases, supplier invoices, payroll and tax adjustments need their dedicated workflows or accountant review.', 'gshoping' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="gshoping_record_simple_transaction">
				<input type="hidden" name="idempotency_key" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
				<?php wp_nonce_field( 'gshoping_record_simple_transaction' ); ?>
				<table class="form-table">
					<tbody>
						<tr>
							<th><label for="gshoping-simple-type"><?php echo esc_html__( 'Transaction type', 'gshoping' ); ?></label></th>
							<td><select id="gshoping-simple-type" name="type" required><option value="expense"><?php echo esc_html__( 'Expense', 'gshoping' ); ?></option><option value="income"><?php echo esc_html__( 'Other income', 'gshoping' ); ?></option></select></td>
						</tr>
						<tr>
							<th><label for="gshoping-simple-date"><?php echo esc_html__( 'Date', 'gshoping' ); ?></label></th>
							<td><input type="date" id="gshoping-simple-date" name="entry_date" value="<?php echo esc_attr( current_time( 'Y-m-d' ) ); ?>" required></td>
						</tr>
						<tr>
							<th><label for="gshoping-simple-description"><?php echo esc_html__( 'Description', 'gshoping' ); ?></label></th>
							<td><input class="regular-text" id="gshoping-simple-description" name="description" maxlength="255" required></td>
						</tr>
						<tr>
							<th><label for="gshoping-simple-amount"><?php echo esc_html__( 'Amount (NPR)', 'gshoping' ); ?></label></th>
							<td><input type="number" id="gshoping-simple-amount" name="amount" min="0.01" step="0.01" required></td>
						</tr>
						<tr>
							<th><label for="gshoping-simple-category"><?php echo esc_html__( 'Income / expense category', 'gshoping' ); ?></label></th>
							<td>
								<select id="gshoping-simple-category" name="category_account_id" required>
									<option value=""><?php echo esc_html__( 'Select a category', 'gshoping' ); ?></option>
									<?php foreach ( $active_accounts as $account ) : ?>
										<?php if ( in_array( $account->account_type, array( 'income', 'expense' ), true ) ) : ?>
											<option value="<?php echo esc_attr( $account->id ); ?>"><?php echo esc_html( $account->account_code . ' — ' . $account->name . ' (' . $account->account_type . ')' ); ?></option>
										<?php endif; ?>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>
						<tr>
							<th><label for="gshoping-simple-payment"><?php echo esc_html__( 'Cash / bank account', 'gshoping' ); ?></label></th>
							<td>
								<select id="gshoping-simple-payment" name="payment_account_id" required>
									<option value=""><?php echo esc_html__( 'Select payment account', 'gshoping' ); ?></option>
									<?php foreach ( $active_accounts as $account ) : ?>
										<?php if ( 'asset' === $account->account_type && preg_match( '/^10[0-9]{2}$/', $account->account_code ) ) : ?>
											<option value="<?php echo esc_attr( $account->id ); ?>"><?php echo esc_html( $account->account_code . ' — ' . $account->name ); ?></option>
										<?php endif; ?>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>
						<tr>
							<th><label for="gshoping-simple-memo"><?php echo esc_html__( 'Reference / note', 'gshoping' ); ?></label></th>
							<td><input class="regular-text" id="gshoping-simple-memo" name="memo" maxlength="255"></td>
						</tr>
					</tbody>
				</table>
				<?php submit_button( __( 'Record transaction', 'gshoping' ) ); ?>
			</form>

			<h2><?php echo esc_html__( 'Post a manual journal entry', 'gshoping' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="gshoping_post_journal_entry">
				<input type="hidden" name="idempotency_key" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
				<?php wp_nonce_field( 'gshoping_post_journal_entry' ); ?>
				<table class="form-table">
					<tbody>
						<tr>
							<th><label for="gshoping-journal-date"><?php echo esc_html__( 'Date', 'gshoping' ); ?></label></th>
							<td><input type="date" id="gshoping-journal-date" name="entry_date" value="<?php echo esc_attr( current_time( 'Y-m-d' ) ); ?>" required></td>
						</tr>
						<tr>
							<th><label for="gshoping-journal-description"><?php echo esc_html__( 'Description', 'gshoping' ); ?></label></th>
							<td><input class="regular-text" id="gshoping-journal-description" name="description" maxlength="255" required></td>
						</tr>
					</tbody>
				</table>
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php echo esc_html__( 'Account', 'gshoping' ); ?></th>
							<th><?php echo esc_html__( 'Debit', 'gshoping' ); ?></th>
							<th><?php echo esc_html__( 'Credit', 'gshoping' ); ?></th>
							<th><?php echo esc_html__( 'Line memo', 'gshoping' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php for ( $row = 0; $row < 6; ++$row ) : ?>
						<tr>
							<td>
								<select name="line_account[]" aria-label="<?php echo esc_attr__( 'Account', 'gshoping' ); ?>">
									<option value="0"><?php echo esc_html__( 'Select account', 'gshoping' ); ?></option>
									<?php foreach ( $active_accounts as $account ) : ?>
										<option value="<?php echo esc_attr( $account->id ); ?>"><?php echo esc_html( $account->account_code . ' — ' . $account->name ); ?></option>
									<?php endforeach; ?>
								</select>
							</td>
							<td><input type="number" min="0" step="0.01" name="line_debit[]" inputmode="decimal"></td>
							<td><input type="number" min="0" step="0.01" name="line_credit[]" inputmode="decimal"></td>
							<td><input type="text" name="line_memo[]" maxlength="255"></td>
						</tr>
					<?php endfor; ?>
					</tbody>
				</table>
				<?php submit_button( __( 'Post balanced journal', 'gshoping' ) ); ?>
			</form>

			<h2><?php echo esc_html__( 'Trial balance', 'gshoping' ); ?></h2>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php echo esc_html__( 'Account', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Type', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Debit total', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Credit total', 'gshoping' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php
				$trial_debit = 0.0;
				$trial_credit = 0.0;
				foreach ( $trial_balance as $balance ) :
					$trial_debit += (float) $balance->debit_total;
					$trial_credit += (float) $balance->credit_total;
					?>
					<tr>
						<td><?php echo esc_html( $balance->account_code . ' — ' . $balance->name ); ?></td>
						<td><?php echo esc_html( ucfirst( $balance->account_type ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( (float) $balance->debit_total, 2 ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( (float) $balance->credit_total, 2 ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
				<tfoot>
					<tr>
						<th colspan="2"><?php echo esc_html__( 'Totals', 'gshoping' ); ?></th>
						<th><?php echo esc_html( number_format_i18n( $trial_debit, 2 ) ); ?></th>
						<th><?php echo esc_html( number_format_i18n( $trial_credit, 2 ) ); ?></th>
					</tr>
				</tfoot>
			</table>

			<h2><?php echo esc_html__( 'Financial reports', 'gshoping' ); ?></h2>
			<div class="gshoping-accounting-reports">
				<h3><?php echo esc_html__( 'General ledger', 'gshoping' ); ?></h3>
				<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
					<input type="hidden" name="page" value="gshoping-accounting">
					<input type="hidden" name="report" value="general_ledger">
					<label for="gshoping-ledger-account"><?php echo esc_html__( 'Account', 'gshoping' ); ?></label>
					<select id="gshoping-ledger-account" name="ledger_account">
						<option value="0"><?php echo esc_html__( 'Select account', 'gshoping' ); ?></option>
						<?php foreach ( $accounts as $account ) : ?>
							<option value="<?php echo esc_attr( $account->id ); ?>" <?php selected( $ledger_account_id, (int) $account->id ); ?>><?php echo esc_html( $account->account_code . ' — ' . $account->name ); ?></option>
						<?php endforeach; ?>
					</select>
					<label for="gshoping-ledger-from"><?php echo esc_html__( 'From', 'gshoping' ); ?></label>
					<input type="date" id="gshoping-ledger-from" name="report_from" value="<?php echo esc_attr( $report_from ); ?>">
					<label for="gshoping-ledger-to"><?php echo esc_html__( 'To', 'gshoping' ); ?></label>
					<input type="date" id="gshoping-ledger-to" name="report_to" value="<?php echo esc_attr( $report_to ); ?>">
					<?php submit_button( __( 'View general ledger', 'gshoping' ), 'secondary', 'submit', false ); ?>
				</form>
				<?php if ( 'general_ledger' === $report_type ) : ?>
					<?php if ( is_wp_error( $general_ledger ) ) : ?>
						<p class="notice notice-error inline"><?php echo esc_html( $general_ledger->get_error_message() ); ?></p>
					<?php else : ?>
						<h4><?php echo esc_html( $general_ledger['account']->account_code . ' — ' . $general_ledger['account']->name ); ?></h4>
						<?php
						/* translators: %s: Opening account balance. */
						$opening_balance_text = sprintf( __( 'Opening balance: %s', 'gshoping' ), $general_ledger['opening_balance'] );
						?>
						<p><?php echo esc_html( $opening_balance_text ); ?></p>
						<table class="widefat striped">
							<thead>
								<tr>
									<th><?php echo esc_html__( 'Date', 'gshoping' ); ?></th>
									<th><?php echo esc_html__( 'Entry', 'gshoping' ); ?></th>
									<th><?php echo esc_html__( 'Description / memo', 'gshoping' ); ?></th>
									<th><?php echo esc_html__( 'Debit', 'gshoping' ); ?></th>
									<th><?php echo esc_html__( 'Credit', 'gshoping' ); ?></th>
									<th><?php echo esc_html__( 'Running balance', 'gshoping' ); ?></th>
								</tr>
							</thead>
							<tbody>
							<?php foreach ( $general_ledger['lines'] as $ledger_line ) : ?>
								<tr>
									<td><?php echo esc_html( $ledger_line->entry_date ); ?></td>
									<td><?php echo esc_html( $ledger_line->entry_number ); ?></td>
									<td><?php echo esc_html( $ledger_line->description . ( $ledger_line->memo ? ' — ' . $ledger_line->memo : '' ) ); ?></td>
									<td><?php echo esc_html( number_format_i18n( (float) $ledger_line->debit, 2 ) ); ?></td>
									<td><?php echo esc_html( number_format_i18n( (float) $ledger_line->credit, 2 ) ); ?></td>
									<td><?php echo esc_html( number_format_i18n( (float) $ledger_line->running_balance, 2 ) ); ?></td>
								</tr>
							<?php endforeach; ?>
							<?php if ( empty( $general_ledger['lines'] ) ) : ?>
								<tr><td colspan="6"><?php echo esc_html__( 'No activity in this date range.', 'gshoping' ); ?></td></tr>
							<?php endif; ?>
							</tbody>
						</table>
						<?php
						/* translators: %s: Closing account balance. */
						$closing_balance_text = sprintf( __( 'Closing balance: %s', 'gshoping' ), $general_ledger['closing_balance'] );
						?>
						<p><strong><?php echo esc_html( $closing_balance_text ); ?></strong></p>
					<?php endif; ?>
				<?php endif; ?>

				<h3><?php echo esc_html__( 'Income statement', 'gshoping' ); ?></h3>
				<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
					<input type="hidden" name="page" value="gshoping-accounting">
					<input type="hidden" name="report" value="income_statement">
					<label for="gshoping-income-from"><?php echo esc_html__( 'From', 'gshoping' ); ?></label>
					<input type="date" id="gshoping-income-from" name="report_from" value="<?php echo esc_attr( $report_from ); ?>">
					<label for="gshoping-income-to"><?php echo esc_html__( 'To', 'gshoping' ); ?></label>
					<input type="date" id="gshoping-income-to" name="report_to" value="<?php echo esc_attr( $report_to ); ?>">
					<?php submit_button( __( 'View income statement', 'gshoping' ), 'secondary', 'submit', false ); ?>
				</form>
				<?php if ( 'income_statement' === $report_type ) : ?>
					<?php if ( is_wp_error( $income_statement ) ) : ?>
						<p class="notice notice-error inline"><?php echo esc_html( $income_statement->get_error_message() ); ?></p>
					<?php else : ?>
						<h4><?php echo esc_html( $income_statement['from_date'] . ' — ' . $income_statement['to_date'] ); ?></h4>
						<table class="widefat striped">
							<thead><tr><th><?php echo esc_html__( 'Income account', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Amount', 'gshoping' ); ?></th></tr></thead>
							<tbody>
							<?php foreach ( $income_statement['income'] as $income_row ) : ?>
								<tr><td><?php echo esc_html( $income_row->account_code . ' — ' . $income_row->name ); ?></td><td><?php echo esc_html( number_format_i18n( (float) $income_row->amount, 2 ) ); ?></td></tr>
							<?php endforeach; ?>
							<tr><th><?php echo esc_html__( 'Total income', 'gshoping' ); ?></th><th><?php echo esc_html( number_format_i18n( (float) $income_statement['income_total'], 2 ) ); ?></th></tr>
							</tbody>
						</table>
						<table class="widefat striped">
							<thead><tr><th><?php echo esc_html__( 'Expense account', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Amount', 'gshoping' ); ?></th></tr></thead>
							<tbody>
							<?php foreach ( $income_statement['expenses'] as $expense_row ) : ?>
								<tr><td><?php echo esc_html( $expense_row->account_code . ' — ' . $expense_row->name ); ?></td><td><?php echo esc_html( number_format_i18n( (float) $expense_row->amount, 2 ) ); ?></td></tr>
							<?php endforeach; ?>
							<tr><th><?php echo esc_html__( 'Total expenses', 'gshoping' ); ?></th><th><?php echo esc_html( number_format_i18n( (float) $income_statement['expense_total'], 2 ) ); ?></th></tr>
							</tbody>
						</table>
						<?php
						/* translators: %s: Net income or loss for the selected period. */
						$net_income_text = sprintf( __( 'Net income: %s', 'gshoping' ), $income_statement['net_income'] );
						?>
						<p><strong><?php echo esc_html( $net_income_text ); ?></strong></p>
					<?php endif; ?>
				<?php endif; ?>

				<h3><?php echo esc_html__( 'Balance sheet', 'gshoping' ); ?></h3>
				<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
					<input type="hidden" name="page" value="gshoping-accounting">
					<input type="hidden" name="report" value="balance_sheet">
					<label for="gshoping-balance-date"><?php echo esc_html__( 'As of', 'gshoping' ); ?></label>
					<input type="date" id="gshoping-balance-date" name="balance_as_of" value="<?php echo esc_attr( $balance_as_of ); ?>">
					<?php submit_button( __( 'View balance sheet', 'gshoping' ), 'secondary', 'submit', false ); ?>
				</form>
				<?php if ( 'balance_sheet' === $report_type ) : ?>
					<?php if ( is_wp_error( $balance_sheet ) ) : ?>
						<p class="notice notice-error inline"><?php echo esc_html( $balance_sheet->get_error_message() ); ?></p>
					<?php else : ?>
						<h4><?php echo esc_html( $balance_sheet['as_of_date'] ); ?></h4>
						<table class="widefat striped">
							<thead><tr><th><?php echo esc_html__( 'Asset', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Balance', 'gshoping' ); ?></th></tr></thead>
							<tbody>
							<?php foreach ( $balance_sheet['assets'] as $asset_row ) : ?>
								<tr><td><?php echo esc_html( $asset_row->account_code . ' — ' . $asset_row->name ); ?></td><td><?php echo esc_html( number_format_i18n( (float) $asset_row->amount, 2 ) ); ?></td></tr>
							<?php endforeach; ?>
							<tr><th><?php echo esc_html__( 'Total assets', 'gshoping' ); ?></th><th><?php echo esc_html( number_format_i18n( (float) $balance_sheet['asset_total'], 2 ) ); ?></th></tr>
							</tbody>
						</table>
						<table class="widefat striped">
							<thead><tr><th><?php echo esc_html__( 'Liabilities and equity', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Balance', 'gshoping' ); ?></th></tr></thead>
							<tbody>
							<?php foreach ( $balance_sheet['liabilities'] as $liability_row ) : ?>
								<tr><td><?php echo esc_html( $liability_row->account_code . ' — ' . $liability_row->name ); ?></td><td><?php echo esc_html( number_format_i18n( (float) $liability_row->amount, 2 ) ); ?></td></tr>
							<?php endforeach; ?>
							<tr><th><?php echo esc_html__( 'Total liabilities', 'gshoping' ); ?></th><th><?php echo esc_html( number_format_i18n( (float) $balance_sheet['liability_total'], 2 ) ); ?></th></tr>
							<?php foreach ( $balance_sheet['equity'] as $equity_row ) : ?>
								<tr><td><?php echo esc_html( $equity_row->account_code . ' — ' . $equity_row->name ); ?></td><td><?php echo esc_html( number_format_i18n( (float) $equity_row->amount, 2 ) ); ?></td></tr>
							<?php endforeach; ?>
							<tr><td><?php echo esc_html__( 'Unclosed earnings', 'gshoping' ); ?></td><td><?php echo esc_html( number_format_i18n( (float) $balance_sheet['unclosed_earnings'], 2 ) ); ?></td></tr>
							<tr><th><?php echo esc_html__( 'Total liabilities and equity', 'gshoping' ); ?></th><th><?php echo esc_html( number_format_i18n( (float) $balance_sheet['liabilities_and_equity'], 2 ) ); ?></th></tr>
							</tbody>
						</table>
						<p><strong><?php echo esc_html( $balance_sheet['is_balanced'] ? __( 'Balanced', 'gshoping' ) : __( 'Out of balance', 'gshoping' ) ); ?></strong></p>
					<?php endif; ?>
				<?php endif; ?>
			</div>

			<h2><?php echo esc_html__( 'Recent journal entries', 'gshoping' ); ?></h2>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php echo esc_html__( 'Entry', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Date', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Description', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Debit total', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Credit total', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Details', 'gshoping' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( $entries as $entry ) : ?>
					<?php
					$entry_url = add_query_arg(
						array(
							'page'     => 'gshoping-accounting',
							'entry_id' => $entry->id,
						),
						admin_url( 'admin.php' )
					);
					?>
					<tr>
						<td><?php echo esc_html( $entry->entry_number ); ?></td>
						<td><?php echo esc_html( $entry->entry_date ); ?></td>
						<td><?php echo esc_html( $entry->description ); ?></td>
						<td><?php echo esc_html( number_format_i18n( (float) $entry->total_debit, 2 ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( (float) $entry->total_credit, 2 ) ); ?></td>
						<td><a href="<?php echo esc_url( $entry_url ); ?>"><?php echo esc_html__( 'View lines', 'gshoping' ); ?></a></td>
					</tr>
				<?php endforeach; ?>
				<?php if ( empty( $entries ) ) : ?>
					<tr><td colspan="6"><?php echo esc_html__( 'No journal entries posted yet.', 'gshoping' ); ?></td></tr>
				<?php endif; ?>
				</tbody>
			</table>
			<?php if ( $selected_entry ) : ?>
				<?php /* translators: %s: Journal entry number. */ ?>
				<h2><?php echo esc_html( sprintf( __( 'Journal details: %s', 'gshoping' ), $selected_entry->entry_number ) ); ?></h2>
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php echo esc_html__( 'Account', 'gshoping' ); ?></th>
							<th><?php echo esc_html__( 'Memo', 'gshoping' ); ?></th>
							<th><?php echo esc_html__( 'Debit', 'gshoping' ); ?></th>
							<th><?php echo esc_html__( 'Credit', 'gshoping' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $selected_entry->lines as $line ) : ?>
						<tr>
							<td><?php echo esc_html( $line->account_code . ' — ' . $line->account_name ); ?></td>
							<td><?php echo esc_html( $line->memo ); ?></td>
							<td><?php echo esc_html( number_format_i18n( (float) $line->debit, 2 ) ); ?></td>
							<td><?php echo esc_html( number_format_i18n( (float) $line->credit, 2 ) ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<?php if ( $selected_entry->reversal_of ) : ?>
					<?php /* translators: %d: Original journal entry ID. */ ?>
					<p><?php echo esc_html( sprintf( __( 'This is a reversal of journal entry #%d.', 'gshoping' ), (int) $selected_entry->reversal_of ) ); ?></p>
				<?php elseif ( $selected_entry->reversed_by_id ) : ?>
					<?php /* translators: %d: Reversal journal entry ID. */ ?>
					<p><?php echo esc_html( sprintf( __( 'This entry has been reversed by journal entry #%d.', 'gshoping' ), $selected_entry->reversed_by_id ) ); ?></p>
				<?php else : ?>
					<h3><?php echo esc_html__( 'Reverse this posted entry', 'gshoping' ); ?></h3>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="gshoping_reverse_journal_entry">
						<input type="hidden" name="entry_id" value="<?php echo esc_attr( $selected_entry->id ); ?>">
						<input type="hidden" name="request_key" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
						<?php wp_nonce_field( 'gshoping_reverse_journal_entry_' . $selected_entry->id ); ?>
						<label for="gshoping-reversal-date"><?php echo esc_html__( 'Reversal date', 'gshoping' ); ?></label>
						<input type="date" id="gshoping-reversal-date" name="reversal_date" value="<?php echo esc_attr( current_time( 'Y-m-d' ) ); ?>" required>
						<?php submit_button( __( 'Create full reversal', 'gshoping' ), 'secondary', 'submit', false ); ?>
					</form>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}
}
