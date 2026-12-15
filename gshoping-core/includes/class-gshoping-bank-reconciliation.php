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
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Bank statement reconciliation', 'gshoping' ); ?></h1>
			<div class="notice notice-info inline"><p><?php echo esc_html__( 'Enter the opening and closing balances from a bank statement, then mark the posted bank-ledger transactions that appear on that statement. Unmatched ledger entries remain outstanding. Bank fees, interest and other statement-only transactions must first be recorded in Accounting before they can be matched. This screen does not import bank CSV files or connect to a bank feed.', 'gshoping' ); ?></p></div>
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
