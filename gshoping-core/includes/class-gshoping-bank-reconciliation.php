<?php
/**
 * Manual bank statement reconciliation against posted ledger transactions.
 *
 * @package Gshoping
 */

defined( 'ABSPATH' ) || exit;

/**
 * Matches bank statement periods to posted cash/bank ledger lines.
 */
final class Gshoping_Bank_Reconciliation {
	/**
	 * Register the bank reconciliation screen and actions.
	 */
	public static function init() {
		add_submenu_page( 'gshoping', __( 'Bank reconciliation', 'gshoping' ), __( 'Bank reconciliation', 'gshoping' ), 'gshoping_manage_accounting', 'gshoping-bank-reconciliation', array( __CLASS__, 'render_page' ) );
		add_action( 'admin_post_gshoping_create_bank_reconciliation', array( __CLASS__, 'handle_create' ) );
		add_action( 'admin_post_gshoping_toggle_bank_match', array( __CLASS__, 'handle_match' ) );
		add_action( 'admin_post_gshoping_finalize_bank_reconciliation', array( __CLASS__, 'handle_finalize' ) );
		add_action( 'admin_post_gshoping_import_bank_statement_csv', array( __CLASS__, 'handle_import_csv' ) );
	}

	/**
	 * Return active bank and clearing asset accounts, excluding cash on hand.
	 *
	 * @return array
	 */
	private static function get_bank_accounts() {
		global $wpdb;
		return $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, account_code, name FROM %i
				WHERE account_type = %s AND is_active = 1 AND account_code REGEXP %s
				ORDER BY account_code ASC',
				$wpdb->prefix . 'gshoping_accounts',
				'asset',
				'^10[1-9][0-9]$'
			)
		);
	}

	/**
	 * Normalize a signed statement balance to two decimal places.
	 *
	 * @param mixed $value Submitted balance.
	 * @return string|WP_Error
	 */
	private static function normalize_balance( $value ) {
		$value = is_scalar( $value ) ? trim( (string) $value ) : '';
		if ( ! preg_match( '/^-?\d{1,14}(?:\.\d{1,2})?$/', $value ) ) {
			return new WP_Error( 'gshoping_bank_balance_invalid', __( 'Enter a valid statement balance with up to two decimal places.', 'gshoping' ) );
		}
		$negative = 0 === strpos( $value, '-' );
		$value = ltrim( $value, '-' );
		$parts = explode( '.', $value );
		$whole = ltrim( $parts[0], '0' );
		$whole = '' === $whole ? '0' : $whole;
		$fraction = isset( $parts[1] ) ? str_pad( $parts[1], 2, '0' ) : '00';
		$normalized = $whole . '.' . $fraction;
		return $negative && '0.00' !== $normalized ? '-' . $normalized : $normalized;
	}

	/**
	 * Convert a normalized signed decimal balance to integer cents.
	 *
	 * @param string $value Normalized balance.
	 * @return int
	 */
	private static function to_cents( $value ) {
		$negative = 0 === strpos( $value, '-' );
		$value = ltrim( $value, '-' );
		$parts = explode( '.', $value );
		$cents = ( (int) $parts[0] * 100 ) + (int) $parts[1];
		return $negative ? -$cents : $cents;
	}

	/**
	 * Create a statement period for one active bank or clearing account.
	 *
	 * @param array $input Statement fields.
	 * @return int|WP_Error Reconciliation ID or error.
	 */
	public static function create_reconciliation( $input ) {
		global $wpdb;
		$account_id = is_array( $input ) && isset( $input['account_id'] ) ? absint( $input['account_id'] ) : 0;
		$lock_name = 'gshoping_bankacct_' . substr( md5( (string) $account_id ), 0, 32 );
		$lock = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock_name ) );
		if ( '1' !== (string) $lock ) {
			return new WP_Error( 'gshoping_bank_account_lock_failed', __( 'Another reconciliation for this bank account is in progress. Try again.', 'gshoping' ) );
		}
		try {
			return self::create_reconciliation_unlocked( $input );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
		}
	}

	/**
	 * Create a reconciliation while the account lock is held.
	 *
	 * @param array $input Statement fields.
	 * @return int|array|bool|WP_Error
	 */
	private static function create_reconciliation_unlocked( $input ) {
		global $wpdb;
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			return new WP_Error( 'gshoping_bank_reconciliation_forbidden', __( 'You cannot manage bank reconciliations.', 'gshoping' ) );
		}
		if ( ! is_array( $input ) ) {
			return new WP_Error( 'gshoping_bank_reconciliation_invalid', __( 'Statement details are invalid.', 'gshoping' ) );
		}
		$account_id = isset( $input['account_id'] ) ? absint( $input['account_id'] ) : 0;
		$start_date = isset( $input['start_date'] ) ? sanitize_text_field( wp_unslash( $input['start_date'] ) ) : '';
		$end_date = isset( $input['end_date'] ) ? sanitize_text_field( wp_unslash( $input['end_date'] ) ) : '';
		$opening = self::normalize_balance( isset( $input['opening_balance'] ) ? $input['opening_balance'] : '' );
		$closing = self::normalize_balance( isset( $input['statement_closing_balance'] ) ? $input['statement_closing_balance'] : '' );
		$start = DateTime::createFromFormat( '!Y-m-d', $start_date );
		$end = DateTime::createFromFormat( '!Y-m-d', $end_date );
		if ( ! $account_id || ! $start || $start->format( 'Y-m-d' ) !== $start_date || ! $end || $end->format( 'Y-m-d' ) !== $end_date || $start_date > $end_date || is_wp_error( $opening ) || is_wp_error( $closing ) ) {
			return new WP_Error( 'gshoping_bank_reconciliation_invalid', __( 'Choose a bank account, valid statement dates and opening/closing balances.', 'gshoping' ) );
		}
		$account = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE id = %d AND account_type = %s AND is_active = 1 AND account_code REGEXP %s',
				$wpdb->prefix . 'gshoping_accounts',
				$account_id,
				'asset',
				'^10[1-9][0-9]$'
			)
		);
		if ( ! $account ) {
			return new WP_Error( 'gshoping_bank_account_invalid', __( 'Select an active bank or clearing asset account, not cash on hand.', 'gshoping' ) );
		}
		$reconciliations = $wpdb->prefix . 'gshoping_bank_reconciliations';
		$overlap = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE account_id = %d AND start_date <= %s AND end_date >= %s LIMIT 1',
				$reconciliations,
				$account_id,
				$end_date,
				$start_date
			)
		);
		if ( $overlap ) {
			return new WP_Error( 'gshoping_bank_reconciliation_overlap', __( 'This statement period overlaps an existing reconciliation for the selected account.', 'gshoping' ) );
		}
		$inserted = $wpdb->insert(
			$reconciliations,
			array(
				'account_id' => $account_id,
				'start_date' => $start_date,
				'end_date' => $end_date,
				'opening_balance' => $opening,
				'statement_closing_balance' => $closing,
				'status' => 'open',
				'created_by' => get_current_user_id(),
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%s', '%f', '%f', '%s', '%d', '%s' )
		);
		if ( false === $inserted || ! $wpdb->insert_id ) {
			return new WP_Error( 'gshoping_bank_reconciliation_save_failed', __( 'The statement period could not be saved.', 'gshoping' ) );
		}
		$id = (int) $wpdb->insert_id;
		Gshoping_Audit::record(
			'bank_reconciliation_created',
			'bank_reconciliation',
			$id,
			array(
				'account_id' => $account_id,
				'start_date' => $start_date,
				'end_date' => $end_date,
			)
		);
		return $id;
	}

	/**
	 * Fetch a statement period and its account.
	 *
	 * @param int $reconciliation_id Reconciliation ID.
	 * @return object|null
	 */
	public static function get_reconciliation( $reconciliation_id ) {
		global $wpdb;
		return $wpdb->get_row(
			$wpdb->prepare(
				'SELECT r.*, a.account_code, a.name AS account_name
				FROM %i r INNER JOIN %i a ON a.id = r.account_id
				WHERE r.id = %d',
				$wpdb->prefix . 'gshoping_bank_reconciliations',
				$wpdb->prefix . 'gshoping_accounts',
				absint( $reconciliation_id )
			)
		);
	}

	/**
	 * Fetch ledger transactions in the statement period.
	 *
	 * @param int $reconciliation_id Reconciliation ID.
	 * @return array
	 */
	public static function get_transactions( $reconciliation_id ) {
		global $wpdb;
		$statement = self::get_reconciliation( $reconciliation_id );
		if ( ! $statement ) {
			return array();
		}
		return $wpdb->get_results(
			$wpdb->prepare(
				'SELECT l.id AS journal_line_id, e.entry_date, e.entry_number, e.description,
					l.memo, l.debit, l.credit, m.reconciliation_id AS matched_reconciliation_id
				FROM %i l
				INNER JOIN %i e ON e.id = l.entry_id
				LEFT JOIN %i m ON m.journal_line_id = l.id
				WHERE l.account_id = %d AND e.status = %s
					AND e.entry_date >= %s AND e.entry_date <= %s
				ORDER BY e.entry_date ASC, e.id ASC, l.line_number ASC',
				$wpdb->prefix . 'gshoping_journal_lines',
				$wpdb->prefix . 'gshoping_journal_entries',
				$wpdb->prefix . 'gshoping_bank_reconciliation_matches',
				(int) $statement->account_id,
				'posted',
				$statement->start_date,
				$statement->end_date
			)
		);
	}

	/**
	 * Import a bank statement CSV without creating or changing ledger journals.
	 *
	 * Required columns: date (YYYY-MM-DD), description, amount (positive deposit,
	 * negative withdrawal). The optional reference column helps distinguish repeats.
	 *
	 * @param int    $reconciliation_id Open statement period.
	 * @param string $file_path Uploaded or temporary CSV path.
	 * @param string $original_name Original upload filename.
	 * @return array|WP_Error Import counts or validation error.
	 */
	public static function import_statement_csv( $reconciliation_id, $file_path, $original_name = '' ) {
		global $wpdb;
		$lock_name = 'gshoping_bankrec_' . substr( md5( (string) absint( $reconciliation_id ) ), 0, 32 );
		$lock = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock_name ) );
		if ( '1' !== (string) $lock ) {
			return new WP_Error( 'gshoping_bank_reconciliation_lock_failed', __( 'This bank statement is being updated. Try again.', 'gshoping' ) );
		}
		try {
			return self::import_statement_csv_unlocked( $reconciliation_id, $file_path, $original_name );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
		}
	}

	/**
	 * Import statement rows while the reconciliation lock is held.
	 *
	 * @param int    $reconciliation_id Reconciliation ID.
	 * @param string $file_path Uploaded CSV path.
	 * @param string $original_name Original uploaded filename.
	 * @return int|array|bool|WP_Error
	 */
	private static function import_statement_csv_unlocked( $reconciliation_id, $file_path, $original_name = '' ) {
		global $wpdb;
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			return new WP_Error( 'gshoping_bank_import_forbidden', __( 'You cannot import bank statements.', 'gshoping' ) );
		}
		$statement = self::get_reconciliation( $reconciliation_id );
		if ( ! $statement || 'open' !== $statement->status ) {
			return new WP_Error( 'gshoping_bank_import_locked', __( 'Import is allowed only for an open statement period.', 'gshoping' ) );
		}
		if ( ! is_string( $file_path ) || ! is_readable( $file_path ) ) {
			return new WP_Error( 'gshoping_bank_import_file_missing', __( 'Choose a readable CSV statement file.', 'gshoping' ) );
		}
		$file_size = filesize( $file_path );
		if ( false === $file_size || 0 >= $file_size || 5242880 < $file_size ) {
			return new WP_Error( 'gshoping_bank_import_file_size', __( 'The CSV file must be between 1 byte and 5 MB.', 'gshoping' ) );
		}
		$file_hash = hash_file( 'sha256', $file_path );
		$imports_table = $wpdb->prefix . 'gshoping_bank_statement_imports';
		$lines_table = $wpdb->prefix . 'gshoping_bank_statement_import_lines';
		$existing_import = $wpdb->get_var(
			$wpdb->prepare( 'SELECT id FROM %i WHERE reconciliation_id = %d AND file_hash = %s', $imports_table, absint( $reconciliation_id ), $file_hash )
		);
		if ( $existing_import ) {
			return new WP_Error( 'gshoping_bank_import_duplicate_file', __( 'This exact CSV file has already been imported into this statement period.', 'gshoping' ) );
		}
		$handle = fopen( $file_path, 'r' );
		if ( false === $handle ) {
			return new WP_Error( 'gshoping_bank_import_open_failed', __( 'The CSV file could not be opened.', 'gshoping' ) );
		}
		$header = fgetcsv( $handle, 0, ',', '"', '\\' );
		if ( ! is_array( $header ) ) {
			fclose( $handle );
			return new WP_Error( 'gshoping_bank_import_header_invalid', __( 'The CSV header is missing.', 'gshoping' ) );
		}
		$columns = array();
		foreach ( $header as $index => $column ) {
			$column = strtolower( trim( preg_replace( '/^\xEF\xBB\xBF/', '', (string) $column ) ) );
			$columns[ $column ] = $index;
		}
		if ( ! isset( $columns['date'], $columns['description'], $columns['amount'] ) ) {
			fclose( $handle );
			return new WP_Error( 'gshoping_bank_import_columns_missing', __( 'CSV must contain date, description and amount columns. Reference is optional.', 'gshoping' ) );
		}
		$parsed_rows = array();
		$seen_hashes = array();
		$duplicate_input_count = 0;
		$total_row_count = 0;
		$row_number = 1;
		while ( false !== ( $data = fgetcsv( $handle, 0, ',', '"', '\\' ) ) ) {
			++$row_number;
			if ( array( null ) === $data || ( 1 === count( $data ) && '' === trim( (string) $data[0] ) ) ) {
				continue;
			}
			++$total_row_count;
			if ( 5000 < $total_row_count ) {
				fclose( $handle );
				return new WP_Error( 'gshoping_bank_import_too_many_rows', __( 'A CSV import is limited to 5,000 transaction rows.', 'gshoping' ) );
			}
			$date_value = isset( $data[ $columns['date'] ] ) ? trim( (string) $data[ $columns['date'] ] ) : '';
			$description = isset( $data[ $columns['description'] ] ) ? sanitize_textarea_field( $data[ $columns['description'] ] ) : '';
			$amount_value = isset( $data[ $columns['amount'] ] ) ? trim( (string) $data[ $columns['amount'] ] ) : '';
			$reference = isset( $columns['reference'], $data[ $columns['reference'] ] ) ? sanitize_text_field( $data[ $columns['reference'] ] ) : '';
			$date = DateTime::createFromFormat( '!Y-m-d', $date_value );
			$amount = self::normalize_balance( $amount_value );
			if ( ! $date || $date->format( 'Y-m-d' ) !== $date_value || $date_value < $statement->start_date || $date_value > $statement->end_date || '' === $description || is_wp_error( $amount ) || '0.00' === $amount ) {
				fclose( $handle );
				/* translators: %d: CSV row number. */
				return new WP_Error( 'gshoping_bank_import_row_invalid', sprintf( __( 'CSV row %d has an invalid date, description or signed amount, or falls outside the statement period.', 'gshoping' ), $row_number ) );
			}
			$row_hash = hash( 'sha256', implode( '|', array( $date_value, $description, $reference, $amount ) ) );
			if ( isset( $seen_hashes[ $row_hash ] ) ) {
				++$duplicate_input_count;
				continue;
			}
			$seen_hashes[ $row_hash ] = true;
			$parsed_rows[] = array(
				'transaction_date' => $date_value,
				'description' => $description,
				'reference' => $reference,
				'amount' => $amount,
				'row_hash' => $row_hash,
			);
		}
		fclose( $handle );
		if ( empty( $parsed_rows ) ) {
			return new WP_Error( 'gshoping_bank_import_empty', __( 'The CSV contains no valid transaction rows.', 'gshoping' ) );
		}
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return new WP_Error( 'gshoping_bank_import_transaction_failed', __( 'Could not start the bank statement import transaction.', 'gshoping' ) );
		}
		$inserted = $wpdb->insert(
			$imports_table,
			array(
				'reconciliation_id' => absint( $reconciliation_id ),
				'file_hash' => $file_hash,
				'original_name' => sanitize_file_name( $original_name ),
				'total_rows' => $total_row_count,
				'imported_rows' => 0,
				'duplicate_rows' => 0,
				'imported_by' => get_current_user_id(),
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%s', '%d', '%d', '%d', '%d', '%s' )
		);
		if ( false === $inserted ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_bank_import_save_failed', __( 'The CSV import record could not be saved.', 'gshoping' ) );
		}
		$import_id = (int) $wpdb->insert_id;
		$imported_count = 0;
		$duplicate_count = $duplicate_input_count;
		foreach ( $parsed_rows as $row ) {
			$existing_row = $wpdb->get_var(
				$wpdb->prepare( 'SELECT id FROM %i WHERE reconciliation_id = %d AND row_hash = %s', $lines_table, absint( $reconciliation_id ), $row['row_hash'] )
			);
			if ( $existing_row ) {
				++$duplicate_count;
				continue;
			}
			$result = $wpdb->insert(
				$lines_table,
				array(
					'reconciliation_id' => absint( $reconciliation_id ),
					'import_id' => $import_id,
					'transaction_date' => $row['transaction_date'],
					'description' => $row['description'],
					'reference' => $row['reference'],
					'amount' => $row['amount'],
					'row_hash' => $row['row_hash'],
					'imported_at' => current_time( 'mysql', true ),
				),
				array( '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s' )
			);
			if ( false === $result ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'gshoping_bank_import_line_failed', __( 'A CSV transaction row could not be saved; the whole import was rolled back.', 'gshoping' ) );
			}
			++$imported_count;
		}
		$updated_import = $wpdb->update(
			$imports_table,
			array(
				'imported_rows' => $imported_count,
				'duplicate_rows' => $duplicate_count,
			),
			array( 'id' => $import_id ),
			array( '%d', '%d' ),
			array( '%d' )
		);
		if ( false === $updated_import ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_bank_import_summary_failed', __( 'The bank statement import summary could not be saved.', 'gshoping' ) );
		}
		if ( false === $wpdb->query( 'COMMIT' ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_bank_import_commit_failed', __( 'The bank statement import could not be committed.', 'gshoping' ) );
		}

		// Auto-match only when date and signed amount identify exactly one ledger line.
		$transactions = self::get_transactions( $reconciliation_id );
		$candidates = array();
		foreach ( $transactions as $transaction ) {
			if ( $transaction->matched_reconciliation_id && (int) $transaction->matched_reconciliation_id !== (int) $reconciliation_id ) {
				continue;
			}
			$signed_amount = number_format( (float) $transaction->debit - (float) $transaction->credit, 2, '.', '' );
			$key = $transaction->entry_date . '|' . self::to_cents( $signed_amount );
			$candidates[ $key ][] = (int) $transaction->journal_line_id;
		}
		$imported_lines = $wpdb->get_results(
			$wpdb->prepare( 'SELECT id, transaction_date, amount FROM %i WHERE import_id = %d', $lines_table, $import_id )
		);
		foreach ( $imported_lines as $imported_line ) {
			$key = $imported_line->transaction_date . '|' . self::to_cents( wc_format_decimal( $imported_line->amount, 2 ) );
			if ( isset( $candidates[ $key ] ) && 1 === count( $candidates[ $key ] ) ) {
				$journal_line_id = (int) $candidates[ $key ][0];
				if ( true === self::set_match( $reconciliation_id, $journal_line_id, true ) ) {
					$wpdb->update(
						$lines_table,
						array( 'matched_journal_line_id' => $journal_line_id ),
						array( 'id' => (int) $imported_line->id ),
						array( '%d' ),
						array( '%d' )
					);
					unset( $candidates[ $key ] );
				}
			}
		}
		Gshoping_Audit::record(
			'bank_statement_csv_imported',
			'bank_reconciliation',
			absint( $reconciliation_id ),
			array(
				'import_id' => $import_id,
				'imported_rows' => $imported_count,
				'duplicate_rows' => $duplicate_count,
			)
		);
		return array(
			'import_id' => $import_id,
			'imported_rows' => $imported_count,
			'duplicate_rows' => $duplicate_count,
			'total_rows' => $total_row_count,
		);
	}

	/**
	 * Fetch imported statement rows for display.
	 *
	 * @param int $reconciliation_id Statement period ID.
	 * @return array
	 */
	public static function get_imported_statement_lines( $reconciliation_id ) {
		global $wpdb;
		return $wpdb->get_results(
			$wpdb->prepare(
				'SELECT l.*, i.original_name FROM %i l INNER JOIN %i i ON i.id = l.import_id
				WHERE l.reconciliation_id = %d ORDER BY l.transaction_date ASC, l.id ASC LIMIT 5000',
				$wpdb->prefix . 'gshoping_bank_statement_import_lines',
				$wpdb->prefix . 'gshoping_bank_statement_imports',
				absint( $reconciliation_id )
			)
		);
	}

	/**
	 * Handle a CSV statement upload from the bank reconciliation screen.
	 */
	public static function handle_import_csv() {
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			wp_die( esc_html__( 'You cannot import bank statements.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		$reconciliation_id = isset( $_POST['reconciliation_id'] ) ? absint( wp_unslash( $_POST['reconciliation_id'] ) ) : 0;
		check_admin_referer( 'gshoping_import_bank_statement_csv_' . $reconciliation_id );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- PHP upload metadata is validated with the upload error code and is_uploaded_file() below.
		$file = isset( $_FILES['statement_csv'] ) ? $_FILES['statement_csv'] : null;
		$result = is_array( $file ) && isset( $file['tmp_name'], $file['name'], $file['error'] ) && UPLOAD_ERR_OK === (int) $file['error'] && is_uploaded_file( $file['tmp_name'] )
			? self::import_statement_csv( $reconciliation_id, $file['tmp_name'], $file['name'] )
			: new WP_Error( 'gshoping_bank_import_upload_invalid', __( 'Upload a valid CSV file.', 'gshoping' ) );
		wp_safe_redirect(
			add_query_arg(
				array(
					'page' => 'gshoping-bank-reconciliation',
					'reconciliation_id' => $reconciliation_id,
					'bank_import' => is_wp_error( $result ) ? 'error' : 'success',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Calculate matched book balance and outstanding ledger transaction count.
	 *
	 * @param int $reconciliation_id Reconciliation ID.
	 * @return array|WP_Error
	 */
	public static function get_summary( $reconciliation_id ) {
		$statement = self::get_reconciliation( $reconciliation_id );
		if ( ! $statement ) {
			return new WP_Error( 'gshoping_bank_reconciliation_missing', __( 'Statement period not found.', 'gshoping' ) );
		}
		$transactions = self::get_transactions( $reconciliation_id );
		$matched_cents = 0;
		$matched_count = 0;
		foreach ( $transactions as $transaction ) {
			if ( (int) $transaction->matched_reconciliation_id === (int) $reconciliation_id ) {
				$matched_cents += self::to_cents( wc_format_decimal( $transaction->debit, 2 ) );
				$matched_cents -= self::to_cents( wc_format_decimal( $transaction->credit, 2 ) );
				++$matched_count;
			}
		}
		$opening_cents = self::to_cents( $statement->opening_balance );
		$closing_cents = self::to_cents( $statement->statement_closing_balance );
		$book_closing_cents = $opening_cents + $matched_cents;
		return array(
			'transactions' => $transactions,
			'matched_count' => $matched_count,
			'unmatched_count' => count( $transactions ) - $matched_count,
			'matched_movement' => number_format( $matched_cents / 100, 2, '.', '' ),
			'book_closing_balance' => number_format( $book_closing_cents / 100, 2, '.', '' ),
			'statement_closing_balance' => $statement->statement_closing_balance,
			'difference' => number_format( ( $closing_cents - $book_closing_cents ) / 100, 2, '.', '' ),
		);
	}

	/**
	 * Match or unmatch a posted ledger line to this statement.
	 *
	 * @param int  $reconciliation_id Reconciliation ID.
	 * @param int  $journal_line_id Journal line ID.
	 * @param bool $matched Whether the line appears on the bank statement.
	 * @return bool|WP_Error
	 */
	public static function set_match( $reconciliation_id, $journal_line_id, $matched ) {
		global $wpdb;
		$lock_name = 'gshoping_bankrec_' . substr( md5( (string) absint( $reconciliation_id ) ), 0, 32 );
		$lock = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock_name ) );
		if ( '1' !== (string) $lock ) {
			return new WP_Error( 'gshoping_bank_reconciliation_lock_failed', __( 'This bank statement is being updated. Try again.', 'gshoping' ) );
		}
		try {
			return self::set_match_unlocked( $reconciliation_id, $journal_line_id, $matched );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
		}
	}

	/**
	 * Change a bank match while the reconciliation lock is held.
	 *
	 * @param int  $reconciliation_id Reconciliation ID.
	 * @param int  $journal_line_id Ledger journal line ID.
	 * @param bool $matched Whether the line should be matched.
	 * @return int|array|bool|WP_Error
	 */
	private static function set_match_unlocked( $reconciliation_id, $journal_line_id, $matched ) {
		global $wpdb;
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			return new WP_Error( 'gshoping_bank_reconciliation_forbidden', __( 'You cannot change bank reconciliation matches.', 'gshoping' ) );
		}
		$statement = self::get_reconciliation( $reconciliation_id );
		if ( ! $statement || 'open' !== $statement->status ) {
			return new WP_Error( 'gshoping_bank_reconciliation_locked', __( 'Only an open statement period can be changed.', 'gshoping' ) );
		}
		$line = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT l.id FROM %i l INNER JOIN %i e ON e.id = l.entry_id
				WHERE l.id = %d AND l.account_id = %d AND e.status = %s
					AND e.entry_date >= %s AND e.entry_date <= %s',
				$wpdb->prefix . 'gshoping_journal_lines',
				$wpdb->prefix . 'gshoping_journal_entries',
				absint( $journal_line_id ),
				(int) $statement->account_id,
				'posted',
				$statement->start_date,
				$statement->end_date
			)
		);
		if ( ! $line ) {
			return new WP_Error( 'gshoping_bank_reconciliation_line_invalid', __( 'The selected transaction is not part of this bank statement period.', 'gshoping' ) );
		}
		$matches = $wpdb->prefix . 'gshoping_bank_reconciliation_matches';
		$existing = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, reconciliation_id FROM %i WHERE journal_line_id = %d',
				$matches,
				absint( $journal_line_id )
			)
		);
		if ( $matched ) {
			if ( $existing ) {
				return (int) $existing->reconciliation_id === (int) $reconciliation_id
					? true
					: new WP_Error( 'gshoping_bank_line_already_matched', __( 'This ledger transaction is already matched to another statement period.', 'gshoping' ) );
			}
			$inserted = $wpdb->insert(
				$matches,
				array(
					'reconciliation_id' => absint( $reconciliation_id ),
					'journal_line_id' => absint( $journal_line_id ),
					'matched_by' => get_current_user_id(),
					'matched_at' => current_time( 'mysql', true ),
				),
				array( '%d', '%d', '%d', '%s' )
			);
			if ( false === $inserted ) {
				return new WP_Error( 'gshoping_bank_match_save_failed', __( 'The bank transaction could not be matched.', 'gshoping' ) );
			}
		} elseif ( $existing && (int) $existing->reconciliation_id === (int) $reconciliation_id ) {
			$wpdb->delete( $matches, array( 'id' => (int) $existing->id ), array( '%d' ) );
		} elseif ( $existing ) {
			return new WP_Error( 'gshoping_bank_line_already_matched', __( 'This ledger transaction is already matched to another statement period.', 'gshoping' ) );
		}
		Gshoping_Audit::record( $matched ? 'bank_transaction_matched' : 'bank_transaction_unmatched', 'journal_line', absint( $journal_line_id ), array( 'reconciliation_id' => absint( $reconciliation_id ) ) );
		return true;
	}

	/**
	 * Finalize a statement only when its matched book balance equals the bank balance.
	 *
	 * @param int $reconciliation_id Reconciliation ID.
	 * @return bool|WP_Error
	 */
	public static function finalize( $reconciliation_id ) {
		global $wpdb;
		$lock_name = 'gshoping_bankrec_' . substr( md5( (string) absint( $reconciliation_id ) ), 0, 32 );
		$lock = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock_name ) );
		if ( '1' !== (string) $lock ) {
			return new WP_Error( 'gshoping_bank_reconciliation_lock_failed', __( 'This bank statement is being updated. Try again.', 'gshoping' ) );
		}
		try {
			return self::finalize_unlocked( $reconciliation_id );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
		}
	}

	/**
	 * Finalize a bank reconciliation while its lock is held.
	 *
	 * @param int $reconciliation_id Reconciliation ID.
	 * @return int|array|bool|WP_Error
	 */
	private static function finalize_unlocked( $reconciliation_id ) {
		global $wpdb;
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			return new WP_Error( 'gshoping_bank_reconciliation_forbidden', __( 'You cannot finalize bank reconciliations.', 'gshoping' ) );
		}
		$summary = self::get_summary( $reconciliation_id );
		if ( is_wp_error( $summary ) ) {
			return $summary;
		}
		$statement = self::get_reconciliation( $reconciliation_id );
		if ( 'open' !== $statement->status ) {
			return new WP_Error( 'gshoping_bank_reconciliation_locked', __( 'This statement period is already finalized.', 'gshoping' ) );
		}
		if ( '0.00' !== $summary['difference'] ) {
			return new WP_Error( 'gshoping_bank_reconciliation_difference', __( 'The matched ledger balance does not equal the statement closing balance.', 'gshoping' ) );
		}
		$updated = $wpdb->update(
			$wpdb->prefix . 'gshoping_bank_reconciliations',
			array(
				'status' => 'reconciled',
				'reconciled_at' => current_time( 'mysql', true ),
			),
			array(
				'id' => absint( $reconciliation_id ),
				'status' => 'open',
			),
			array( '%s', '%s' ),
			array( '%d', '%s' )
		);
		if ( false === $updated || 1 !== $updated ) {
			return new WP_Error( 'gshoping_bank_reconciliation_finalize_failed', __( 'The statement period could not be finalized.', 'gshoping' ) );
		}
		Gshoping_Audit::record( 'bank_reconciliation_finalized', 'bank_reconciliation', absint( $reconciliation_id ), array( 'difference' => $summary['difference'] ) );
		return true;
	}

	/**
	 * Handle statement creation.
	 */
	public static function handle_create() {
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			wp_die( esc_html__( 'You cannot create bank reconciliations.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'gshoping_create_bank_reconciliation' );
		$id = self::create_reconciliation( $_POST );
		$url = add_query_arg(
			array(
				'page' => 'gshoping-bank-reconciliation',
				'reconciliation' => is_wp_error( $id ) ? 'error' : 'created',
				'reconciliation_id' => is_wp_error( $id ) ? 0 : $id,
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Handle match and unmatch actions.
	 */
	public static function handle_match() {
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			wp_die( esc_html__( 'You cannot change bank reconciliation matches.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		$reconciliation_id = isset( $_POST['reconciliation_id'] ) ? absint( wp_unslash( $_POST['reconciliation_id'] ) ) : 0;
		$line_id = isset( $_POST['journal_line_id'] ) ? absint( wp_unslash( $_POST['journal_line_id'] ) ) : 0;
		check_admin_referer( 'gshoping_bank_match_' . $reconciliation_id . '_' . $line_id );
		$matched = isset( $_POST['matched'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['matched'] ) );
		$result = self::set_match( $reconciliation_id, $line_id, $matched );
		wp_safe_redirect(
			add_query_arg(
				array(
					'page' => 'gshoping-bank-reconciliation',
					'reconciliation_id' => $reconciliation_id,
					'reconciliation' => is_wp_error( $result ) ? 'error' : ( $matched ? 'matched' : 'unmatched' ),
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Handle finalizing a statement.
	 */
	public static function handle_finalize() {
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			wp_die( esc_html__( 'You cannot finalize bank reconciliations.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		$id = isset( $_POST['reconciliation_id'] ) ? absint( wp_unslash( $_POST['reconciliation_id'] ) ) : 0;
		check_admin_referer( 'gshoping_finalize_bank_reconciliation_' . $id );
		$result = self::finalize( $id );
		wp_safe_redirect(
			add_query_arg(
				array(
					'page' => 'gshoping-bank-reconciliation',
					'reconciliation_id' => $id,
					'reconciliation' => is_wp_error( $result ) ? 'error' : 'finalized',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Render statement periods and ledger matching controls.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			wp_die( esc_html__( 'You cannot view bank reconciliations.', 'gshoping' ) );
		}
		global $wpdb;
		$accounts = self::get_bank_accounts();
		$reconciliations = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT r.id, r.start_date, r.end_date, r.status, a.account_code, a.name AS account_name
				FROM %i r INNER JOIN %i a ON a.id = r.account_id
				ORDER BY r.start_date DESC, r.id DESC LIMIT %d',
				$wpdb->prefix . 'gshoping_bank_reconciliations',
				$wpdb->prefix . 'gshoping_accounts',
				50
			)
		);
		$selected_id = isset( $_GET['reconciliation_id'] ) ? absint( wp_unslash( $_GET['reconciliation_id'] ) ) : 0;
		$statement = $selected_id ? self::get_reconciliation( $selected_id ) : null;
		$summary = $statement ? self::get_summary( $selected_id ) : null;
		$imported_statement_lines = $statement ? self::get_imported_statement_lines( $selected_id ) : array();
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Bank statement reconciliation', 'gshoping' ); ?></h1>
			<div class="notice notice-info inline"><p><?php echo esc_html__( 'Enter the opening and closing balances from a bank statement, then mark the posted bank-ledger transactions that appear on that statement. Unmatched ledger entries remain outstanding. Bank fees, interest and other statement-only transactions must first be recorded in Accounting before they can be matched. This screen does not import bank CSV files or connect to a bank feed.', 'gshoping' ); ?></p></div>
			<?php if ( isset( $_GET['bank_import'] ) && 'success' === sanitize_key( wp_unslash( $_GET['bank_import'] ) ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html__( 'Bank statement CSV imported. Unique date-and-amount matches were linked; unmatched statement rows were not posted to the ledger.', 'gshoping' ); ?></p></div>
			<?php elseif ( isset( $_GET['bank_import'] ) && 'error' === sanitize_key( wp_unslash( $_GET['bank_import'] ) ) ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html__( 'Bank statement CSV import failed. Check the file format, dates, duplicate status and row values.', 'gshoping' ); ?></p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['reconciliation'] ) && 'created' === sanitize_key( wp_unslash( $_GET['reconciliation'] ) ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html__( 'Statement period created.', 'gshoping' ); ?></p></div>
			<?php elseif ( isset( $_GET['reconciliation'] ) && 'finalized' === sanitize_key( wp_unslash( $_GET['reconciliation'] ) ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html__( 'Bank statement period reconciled and locked.', 'gshoping' ); ?></p></div>
			<?php elseif ( isset( $_GET['reconciliation'] ) && 'error' === sanitize_key( wp_unslash( $_GET['reconciliation'] ) ) ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html__( 'The bank reconciliation action was not completed. Check the statement dates, account, matches and closing difference.', 'gshoping' ); ?></p></div>
			<?php endif; ?>

			<h2><?php echo esc_html__( 'Create statement period', 'gshoping' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="gshoping_create_bank_reconciliation">
				<?php wp_nonce_field( 'gshoping_create_bank_reconciliation' ); ?>
				<table class="form-table"><tbody>
					<tr>
						<th><label for="gshoping-bank-account"><?php echo esc_html__( 'Bank or clearing account', 'gshoping' ); ?></label></th>
						<td>
							<select id="gshoping-bank-account" name="account_id" required>
								<option value=""><?php echo esc_html__( 'Select account', 'gshoping' ); ?></option>
								<?php foreach ( $accounts as $account ) : ?>
									<option value="<?php echo esc_attr( $account->id ); ?>"><?php echo esc_html( $account->account_code . ' — ' . $account->name ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<tr><th><label for="gshoping-bank-start"><?php echo esc_html__( 'Statement start date', 'gshoping' ); ?></label></th><td><input id="gshoping-bank-start" type="date" name="start_date" required></td></tr>
					<tr><th><label for="gshoping-bank-end"><?php echo esc_html__( 'Statement end date', 'gshoping' ); ?></label></th><td><input id="gshoping-bank-end" type="date" name="end_date" required></td></tr>
					<tr><th><label for="gshoping-bank-opening"><?php echo esc_html__( 'Opening balance', 'gshoping' ); ?></label></th><td><input id="gshoping-bank-opening" type="number" step="0.01" name="opening_balance" required></td></tr>
					<tr><th><label for="gshoping-bank-closing"><?php echo esc_html__( 'Statement closing balance', 'gshoping' ); ?></label></th><td><input id="gshoping-bank-closing" type="number" step="0.01" name="statement_closing_balance" required></td></tr>
				</tbody></table>
				<?php submit_button( __( 'Create statement period', 'gshoping' ) ); ?>
			</form>

			<h2><?php echo esc_html__( 'Statement periods', 'gshoping' ); ?></h2>
			<table class="widefat striped"><thead><tr><th><?php echo esc_html__( 'Account', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Period', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Status', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Action', 'gshoping' ); ?></th></tr></thead><tbody>
			<?php if ( empty( $reconciliations ) ) : ?>
				<tr><td colspan="4"><?php echo esc_html__( 'No bank statement periods have been created.', 'gshoping' ); ?></td></tr>
			<?php else : ?>
				<?php foreach ( $reconciliations as $row ) : ?>
					<?php
					$statement_url = add_query_arg(
						array(
							'page' => 'gshoping-bank-reconciliation',
							'reconciliation_id' => $row->id,
						),
						admin_url( 'admin.php' )
					);
					?>
					<tr>
						<td><?php echo esc_html( $row->account_code . ' — ' . $row->account_name ); ?></td>
						<td><?php echo esc_html( $row->start_date . ' to ' . $row->end_date ); ?></td>
						<td><?php echo esc_html( ucfirst( $row->status ) ); ?></td>
						<td><a class="button button-small" href="<?php echo esc_url( $statement_url ); ?>"><?php echo esc_html__( 'Open', 'gshoping' ); ?></a></td>
					</tr>
				<?php endforeach; ?>
			<?php endif; ?>
			</tbody></table>

			<?php if ( $statement && $summary && ! is_wp_error( $summary ) ) : ?>
				<h2><?php echo esc_html__( 'Match bank transactions', 'gshoping' ); ?> — <?php echo esc_html( $statement->account_name . ' (' . $statement->account_code . ')' ); ?></h2>
				<?php if ( 'open' === $statement->status ) : ?>
					<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="gshoping_import_bank_statement_csv">
						<input type="hidden" name="reconciliation_id" value="<?php echo esc_attr( $selected_id ); ?>">
						<?php wp_nonce_field( 'gshoping_import_bank_statement_csv_' . $selected_id ); ?>
						<label for="gshoping-bank-csv"><?php echo esc_html__( 'Import statement CSV (max 5 MB, 5,000 rows)', 'gshoping' ); ?></label>
						<input id="gshoping-bank-csv" type="file" name="statement_csv" accept=".csv,text/csv" required>
						<?php submit_button( __( 'Import bank CSV', 'gshoping' ), 'secondary', 'submit', false ); ?>
					</form>
					<p><?php echo esc_html__( 'CSV columns: date (YYYY-MM-DD), description, amount (positive deposit / negative withdrawal), and optional reference. Exact duplicate files and duplicate rows are rejected. Only unique date-and-amount matches are linked; unmatched statement rows never create ledger journals automatically.', 'gshoping' ); ?></p>
				<?php endif; ?>
				<?php if ( ! empty( $imported_statement_lines ) ) : ?>
					<h3><?php echo esc_html__( 'Imported statement transactions', 'gshoping' ); ?></h3>
					<table class="widefat striped"><thead><tr><th><?php echo esc_html__( 'Date', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Description', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Reference', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Amount', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Match status', 'gshoping' ); ?></th></tr></thead><tbody>
						<?php foreach ( $imported_statement_lines as $imported_line ) : ?>
							<tr><td><?php echo esc_html( $imported_line->transaction_date ); ?></td><td><?php echo esc_html( $imported_line->description ); ?></td><td><?php echo esc_html( $imported_line->reference ); ?></td><td><?php echo esc_html( number_format_i18n( (float) $imported_line->amount, 2 ) ); ?></td><td><?php echo $imported_line->matched_journal_line_id ? esc_html__( 'Matched', 'gshoping' ) : esc_html__( 'Unmatched — review ledger rows', 'gshoping' ); ?></td></tr>
						<?php endforeach; ?>
					</tbody></table>
				<?php endif; ?>
				<p><?php echo esc_html__( 'Opening balance:', 'gshoping' ); ?> <?php echo esc_html( $statement->opening_balance ); ?> |
				<?php echo esc_html__( 'Statement closing:', 'gshoping' ); ?> <?php echo esc_html( $summary['statement_closing_balance'] ); ?> |
				<?php echo esc_html__( 'Matched book closing:', 'gshoping' ); ?> <?php echo esc_html( $summary['book_closing_balance'] ); ?> |
				<?php echo esc_html__( 'Difference:', 'gshoping' ); ?> <strong><?php echo esc_html( $summary['difference'] ); ?></strong></p>
				<p><?php echo esc_html__( 'Matched transactions:', 'gshoping' ); ?> <?php echo esc_html( $summary['matched_count'] ); ?> |
				<?php echo esc_html__( 'Outstanding ledger transactions:', 'gshoping' ); ?> <?php echo esc_html( $summary['unmatched_count'] ); ?></p>
				<table class="widefat striped"><thead><tr><th><?php echo esc_html__( 'Date', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Journal', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Description', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Debit', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Credit', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Match status', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Action', 'gshoping' ); ?></th></tr></thead><tbody>
				<?php if ( empty( $summary['transactions'] ) ) : ?>
					<tr><td colspan="7"><?php echo esc_html__( 'No posted ledger transactions exist in this statement period.', 'gshoping' ); ?></td></tr>
				<?php else : ?>
					<?php foreach ( $summary['transactions'] as $transaction ) : ?>
						<?php
						$matched_here = (int) $transaction->matched_reconciliation_id === $selected_id;
						$matched_elsewhere = ! empty( $transaction->matched_reconciliation_id ) && ! $matched_here;
						?>
						<tr><td><?php echo esc_html( $transaction->entry_date ); ?></td><td><?php echo esc_html( $transaction->entry_number ); ?></td><td><?php echo esc_html( $transaction->description . ( '' !== $transaction->memo ? ' — ' . $transaction->memo : '' ) ); ?></td><td><?php echo esc_html( $transaction->debit ); ?></td><td><?php echo esc_html( $transaction->credit ); ?></td><td><?php echo esc_html( $matched_here ? __( 'Matched', 'gshoping' ) : ( $matched_elsewhere ? __( 'Matched to another period', 'gshoping' ) : __( 'Outstanding', 'gshoping' ) ) ); ?></td><td>
						<?php if ( 'open' === $statement->status && ! $matched_elsewhere ) : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<input type="hidden" name="action" value="gshoping_toggle_bank_match">
								<input type="hidden" name="reconciliation_id" value="<?php echo esc_attr( $selected_id ); ?>">
								<input type="hidden" name="journal_line_id" value="<?php echo esc_attr( $transaction->journal_line_id ); ?>">
								<input type="hidden" name="matched" value="<?php echo esc_attr( $matched_here ? '0' : '1' ); ?>">
								<?php wp_nonce_field( 'gshoping_bank_match_' . $selected_id . '_' . $transaction->journal_line_id ); ?>
								<button class="button button-small"><?php echo esc_html( $matched_here ? __( 'Unmatch', 'gshoping' ) : __( 'Match', 'gshoping' ) ); ?></button>
							</form>
						<?php else : ?>
							—
						<?php endif; ?>
						</td></tr>
					<?php endforeach; ?>
				<?php endif; ?>
				</tbody></table>
				<?php if ( 'open' === $statement->status ) : ?>
					<?php if ( '0.00' === $summary['difference'] ) : ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="gshoping_finalize_bank_reconciliation">
							<input type="hidden" name="reconciliation_id" value="<?php echo esc_attr( $selected_id ); ?>">
							<?php wp_nonce_field( 'gshoping_finalize_bank_reconciliation_' . $selected_id ); ?>
							<?php submit_button( __( 'Finalize reconciliation', 'gshoping' ), 'primary', 'submit', false ); ?>
						</form>
					<?php else : ?>
						<p><?php echo esc_html__( 'Match the ledger transactions shown on the statement or record missing bank fees/interest in Accounting until the difference is zero.', 'gshoping' ); ?></p>
					<?php endif; ?>
				<?php else : ?>
					<p><strong><?php echo esc_html__( 'This reconciliation is finalized and locked.', 'gshoping' ); ?></strong></p>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}
}
