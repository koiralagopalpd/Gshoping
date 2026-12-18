<?php
/**
 * Accounting period controls and immutable close locks.
 *
 * @package Gshoping
 */

defined( 'ABSPATH' ) || exit;

/**
 * Prevents new journal entries from being backdated into closed periods.
 */
final class Gshoping_Accounting_Periods {
	/**
	 * Register period controls.
	 */
	public static function init() {
		add_submenu_page( 'gshoping', __( 'Accounting periods', 'gshoping' ), __( 'Accounting periods', 'gshoping' ), 'gshoping_manage_accounting', 'gshoping-accounting-periods', array( __CLASS__, 'render_page' ) );
		add_action( 'admin_post_gshoping_close_accounting_period', array( __CLASS__, 'handle_close' ) );
	}

	/**
	 * Check whether a posting date is inside a closed accounting period.
	 *
	 * @param string $entry_date Journal date in YYYY-MM-DD format.
	 * @return bool
	 */
	public static function is_date_closed( $entry_date ) {
		global $wpdb;
		$closed = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE status = %s AND start_date <= %s AND end_date >= %s LIMIT 1',
				$wpdb->prefix . 'gshoping_accounting_periods',
				'closed',
				$entry_date,
				$entry_date
			)
		);
		return (bool) $closed;
	}

	/**
	 * Close a date range after verifying journal integrity and overlap.
	 *
	 * @param string $start_date First date, inclusive.
	 * @param string $end_date Last date, inclusive.
	 * @return int|WP_Error Closed period ID or error.
	 */
	public static function close_period( $start_date, $end_date ) {
		global $wpdb;
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			return new WP_Error( 'gshoping_period_forbidden', __( 'You cannot close accounting periods.', 'gshoping' ) );
		}
		$start = DateTime::createFromFormat( '!Y-m-d', (string) $start_date );
		$end = DateTime::createFromFormat( '!Y-m-d', (string) $end_date );
		if ( ! $start || $start->format( 'Y-m-d' ) !== $start_date || ! $end || $end->format( 'Y-m-d' ) !== $end_date || $start_date > $end_date ) {
			return new WP_Error( 'gshoping_period_dates_invalid', __( 'Enter a valid start and end date for the accounting period.', 'gshoping' ) );
		}

		$lock_name = self::lock_name();
		$lock = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock_name ) );
		if ( '1' !== (string) $lock ) {
			return new WP_Error( 'gshoping_period_lock_failed', __( 'Another accounting period operation is in progress. Try again.', 'gshoping' ) );
		}

		$periods = $wpdb->prefix . 'gshoping_accounting_periods';
		$overlap = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE status = %s AND start_date <= %s AND end_date >= %s LIMIT 1',
				$periods,
				'closed',
				$end_date,
				$start_date
			)
		);
		if ( $overlap ) {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
			return new WP_Error( 'gshoping_period_overlap', __( 'This date range overlaps an already closed accounting period.', 'gshoping' ) );
		}

		$unbalanced = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT e.id
				FROM %i e INNER JOIN %i l ON l.entry_id = e.id
				WHERE e.status = %s AND e.entry_date >= %s AND e.entry_date <= %s
				GROUP BY e.id
				HAVING ABS(SUM(l.debit) - SUM(l.credit)) > 0.009
				LIMIT 1',
				$wpdb->prefix . 'gshoping_journal_entries',
				$wpdb->prefix . 'gshoping_journal_lines',
				'posted',
				$start_date,
				$end_date
			)
		);
		if ( $unbalanced ) {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
			return new WP_Error( 'gshoping_period_unbalanced', __( 'The period cannot close because at least one posted journal is unbalanced.', 'gshoping' ) );
		}

		$inserted = $wpdb->insert(
			$periods,
			array(
				'start_date' => $start_date,
				'end_date' => $end_date,
				'status' => 'closed',
				'closed_by' => get_current_user_id(),
				'closed_at' => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%s', '%d', '%s' )
		);
		$period_id = false === $inserted ? 0 : (int) $wpdb->insert_id;
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
		if ( ! $period_id ) {
			return new WP_Error( 'gshoping_period_save_failed', __( 'The accounting period could not be closed.', 'gshoping' ) );
		}
		Gshoping_Audit::record(
			'accounting_period_closed',
			'accounting_period',
			$period_id,
			array(
				'start_date' => $start_date,
				'end_date' => $end_date,
			)
		);
		return $period_id;
	}

	/**
	 * Return recently closed periods.
	 *
	 * @return array
	 */
	public static function get_periods() {
		global $wpdb;
		return $wpdb->get_results(
			$wpdb->prepare(
				'SELECT p.*, u.display_name AS closed_by_name
				FROM %i p LEFT JOIN %i u ON u.ID = p.closed_by
				ORDER BY p.start_date DESC, p.id DESC LIMIT %d',
				$wpdb->prefix . 'gshoping_accounting_periods',
				$wpdb->users,
				100
			)
		);
	}

	/**
	 * Handle a protected period close request.
	 */
	public static function handle_close() {
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			wp_die( esc_html__( 'You cannot close accounting periods.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'gshoping_close_accounting_period' );
		$start = isset( $_POST['start_date'] ) ? sanitize_text_field( wp_unslash( $_POST['start_date'] ) ) : '';
		$end = isset( $_POST['end_date'] ) ? sanitize_text_field( wp_unslash( $_POST['end_date'] ) ) : '';
		$result = self::close_period( $start, $end );
		$url = add_query_arg(
			array(
				'page' => 'gshoping-accounting-periods',
				'period_result' => is_wp_error( $result ) ? 'error' : 'closed',
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Render the period close form and immutable history.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'gshoping_manage_accounting' ) ) {
			wp_die( esc_html__( 'You cannot manage accounting periods.', 'gshoping' ) );
		}
		$periods = self::get_periods();
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Accounting periods', 'gshoping' ); ?></h1>
			<p><?php echo esc_html__( 'Closing a period prevents new journal entries from being posted with dates inside that period. Existing posted journals remain unchanged; corrections must be recorded in an open period.', 'gshoping' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="gshoping_close_accounting_period">
				<?php wp_nonce_field( 'gshoping_close_accounting_period' ); ?>
				<table class="form-table"><tbody>
					<tr><th scope="row"><label for="gshoping-period-start"><?php echo esc_html__( 'Start date', 'gshoping' ); ?></label></th><td><input id="gshoping-period-start" type="date" name="start_date" required></td></tr>
					<tr><th scope="row"><label for="gshoping-period-end"><?php echo esc_html__( 'End date', 'gshoping' ); ?></label></th><td><input id="gshoping-period-end" type="date" name="end_date" required></td></tr>
				</tbody></table>
				<?php submit_button( __( 'Close accounting period', 'gshoping' ), 'primary' ); ?>
			</form>
			<h2><?php echo esc_html__( 'Closed periods', 'gshoping' ); ?></h2>
			<table class="widefat striped"><thead><tr><th><?php echo esc_html__( 'From', 'gshoping' ); ?></th><th><?php echo esc_html__( 'To', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Closed by', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Closed at (UTC)', 'gshoping' ); ?></th></tr></thead><tbody>
			<?php if ( empty( $periods ) ) : ?>
				<tr><td colspan="4"><?php echo esc_html__( 'No accounting periods have been closed.', 'gshoping' ); ?></td></tr>
			<?php else : ?>
				<?php foreach ( $periods as $period ) : ?>
					<tr><td><?php echo esc_html( $period->start_date ); ?></td><td><?php echo esc_html( $period->end_date ); ?></td><td><?php echo esc_html( $period->closed_by_name ? $period->closed_by_name : __( 'Unknown user', 'gshoping' ) ); ?></td><td><?php echo esc_html( $period->closed_at ); ?></td></tr>
				<?php endforeach; ?>
			<?php endif; ?>
			</tbody></table>
		</div>
		<?php
	}

	/**
	 * Shared lock used by journal posting and accounting-period closure.
	 *
	 * @return string
	 */
	public static function lock_name() {
		global $wpdb;
		return 'gshoping_period_' . md5( $wpdb->prefix );
	}

}
