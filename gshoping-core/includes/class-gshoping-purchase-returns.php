<?php
/**
 * Supplier purchase returns and credit records.
 *
 * @package Gshoping
 */

defined( 'ABSPATH' ) || exit;

/**
 * Returns received goods to suppliers and records supplier credits.
 */
final class Gshoping_Purchase_Returns {
	/**
	 * Register purchase-return administration.
	 */
	public static function init() {
		add_submenu_page( 'gshoping', __( 'Purchase returns', 'gshoping' ), __( 'Purchase returns', 'gshoping' ), 'gshoping_manage_purchases', 'gshoping-purchase-returns', array( __CLASS__, 'render_page' ) );
		add_action( 'admin_post_gshoping_create_purchase_return', array( __CLASS__, 'handle_return' ) );
		add_action( 'admin_post_gshoping_apply_supplier_credit', array( __CLASS__, 'handle_credit_application' ) );
	}

	/**
	 * Return received quantities to a supplier, atomically reducing stock.
	 *
	 * @param int    $receipt_id Goods receipt ID.
	 * @param array  $items Receipt item IDs mapped to quantities.
	 * @param string $request_key Unique submission key.
	 * @param string $notes Optional return reason.
	 * @return int|WP_Error Return ID or an error.
	 */
	public static function return_items( $receipt_id, $items, $request_key, $notes = '' ) {
		global $wpdb;

		if ( ! current_user_can( 'gshoping_manage_purchases' ) || ! current_user_can( 'gshoping_manage_inventory' ) ) {
			return new WP_Error( 'gshoping_purchase_return_forbidden', __( 'You need purchasing and inventory permissions to return goods.', 'gshoping' ) );
		}

		$receipt_id = absint( $receipt_id );
		$request_key = sanitize_text_field( $request_key );
		if ( ! $receipt_id || ! is_array( $items ) || empty( $items ) || '' === $request_key || strlen( $request_key ) > 191 ) {
			return new WP_Error( 'gshoping_purchase_return_invalid', __( 'A goods receipt, return quantities and unique request key are required.', 'gshoping' ) );
		}

		$normalized = array();
		foreach ( $items as $item_id => $raw_quantity ) {
			$item_id = absint( $item_id );
			$quantity = wc_format_decimal( $raw_quantity, 6 );
			if ( ! $item_id || ! is_numeric( $quantity ) || (float) $quantity < 0 ) {
				return new WP_Error( 'gshoping_purchase_return_quantity_invalid', __( 'Return quantities must be zero or positive numbers.', 'gshoping' ) );
			}
			if ( (float) $quantity > 0 ) {
				$normalized[ $item_id ] = $quantity;
			}
		}
		if ( empty( $normalized ) ) {
			return new WP_Error( 'gshoping_purchase_return_quantity_required', __( 'Enter at least one positive return quantity.', 'gshoping' ) );
		}

		$receipts = $wpdb->prefix . 'gshoping_purchase_receipts';
		$receipt_items = $wpdb->prefix . 'gshoping_purchase_receipt_items';
		$po_items = $wpdb->prefix . 'gshoping_purchase_order_items';
		$orders = $wpdb->prefix . 'gshoping_purchase_orders';
		$returns = $wpdb->prefix . 'gshoping_purchase_returns';
		$return_items = $wpdb->prefix . 'gshoping_purchase_return_items';
		$credits = $wpdb->prefix . 'gshoping_supplier_credits';
		$balances = $wpdb->prefix . 'gshoping_stock_balances';
		$movements = $wpdb->prefix . 'gshoping_stock_movements';

		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return new WP_Error( 'gshoping_purchase_return_transaction', __( 'Could not start the supplier return transaction.', 'gshoping' ) );
		}

		$receipt = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT r.id, r.branch_id, r.purchase_order_id, po.supplier_id
				FROM %i AS r
				INNER JOIN %i AS po ON po.id = r.purchase_order_id
				WHERE r.id = %d FOR UPDATE',
				$receipts,
				$orders,
				$receipt_id
			)
		);
		if ( ! $receipt ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_purchase_return_receipt_missing', __( 'The selected goods receipt was not found.', 'gshoping' ) );
		}

		$duplicate = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE request_key = %s LIMIT 1', $returns, $request_key ) );
		if ( null !== $duplicate ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_purchase_return_duplicate', __( 'This supplier return submission was already processed.', 'gshoping' ) );
		}

		$now = current_time( 'mysql', true );
		$inserted = $wpdb->insert(
			$returns,
			array(
				'return_number' => 'TEMP-' . wp_generate_password( 12, false, false ),
				'request_key' => $request_key,
				'receipt_id' => $receipt_id,
				'branch_id' => (int) $receipt->branch_id,
				'credit_amount' => '0.000000',
				'credit_status' => 'pending',
				'returned_at' => $now,
				'returned_by' => get_current_user_id(),
				'notes' => sanitize_textarea_field( $notes ),
			),
			array( '%s', '%s', '%d', '%d', '%f', '%s', '%s', '%d', '%s' )
		);
		if ( false === $inserted || ! $wpdb->insert_id ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_purchase_return_save_failed', __( 'Could not create the supplier return record.', 'gshoping' ) );
		}
		$return_id = (int) $wpdb->insert_id;
		$return_number = 'PR-' . str_pad( (string) $return_id, 8, '0', STR_PAD_LEFT );
		if ( false === $wpdb->update( $returns, array( 'return_number' => $return_number ), array( 'id' => $return_id ), array( '%s' ), array( '%d' ) ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_purchase_return_number_failed', __( 'Could not assign a supplier return number.', 'gshoping' ) );
		}

		$total_credit = 0.0;
		foreach ( $normalized as $receipt_item_id => $quantity ) {
			$line = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT ri.id, ri.purchase_order_item_id, ri.product_id, ri.variation_id, ri.quantity,
						poi.unit_cost,
						( SELECT COALESCE(SUM(pri.quantity), 0) FROM %i AS pri
							INNER JOIN %i AS pr ON pr.id = pri.return_id
							WHERE pri.receipt_item_id = ri.id ) AS returned_quantity
					FROM %i AS ri
					INNER JOIN %i AS poi ON poi.id = ri.purchase_order_item_id
					WHERE ri.id = %d AND ri.receipt_id = %d FOR UPDATE',
					$return_items,
					$returns,
					$receipt_items,
					$po_items,
					$receipt_item_id,
					$receipt_id
				)
			);
			if ( ! $line ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'gshoping_purchase_return_item_invalid', __( 'A selected item does not belong to this goods receipt.', 'gshoping' ) );
			}
			$available = (float) $line->quantity - (float) $line->returned_quantity;
			if ( (float) $quantity > $available + 0.0000001 ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'gshoping_purchase_return_over_quantity', __( 'Return quantity cannot exceed the quantity actually received and not previously returned.', 'gshoping' ) );
			}

			$balance = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT quantity, inventory_value, cost_complete FROM %i WHERE branch_id = %d AND product_id = %d AND variation_id = %d FOR UPDATE',
					$balances,
					(int) $receipt->branch_id,
					(int) $line->product_id,
					(int) $line->variation_id
				)
			);
			if ( ! $balance || (float) $balance->quantity + 0.0000001 < (float) $quantity ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'gshoping_purchase_return_insufficient_stock', __( 'There is not enough current stock to return this quantity to the supplier.', 'gshoping' ) );
			}
			$current_quantity = (float) $balance->quantity;
			$current_value = (float) $balance->inventory_value;
			$cost_complete = (int) $balance->cost_complete;
			$unit_cost = $cost_complete && $current_quantity > 0 ? $current_value / $current_quantity : 0.0;
			$total_cost = 0.0;
			$cost_status = 'unknown';
			if ( $cost_complete && $current_quantity > 0 ) {
				$total_cost = abs( $current_quantity - (float) $quantity ) <= 0.0000005
					? round( $current_value, 2 )
					: round( $unit_cost * (float) $quantity, 2 );
				$total_cost = min( $current_value, max( 0, $total_cost ) );
				$cost_status = 'known';
			}
			$new_quantity = max( 0, $current_quantity - (float) $quantity );
			$new_value = max( 0, round( $current_value - $total_cost, 2 ) );
			if ( $new_quantity <= 0.0000005 ) {
				$new_quantity = 0.0;
				$new_value = 0.0;
				$cost_complete = 1;
			}
			$updated = $wpdb->update(
				$balances,
				array(
					'quantity'        => wc_format_decimal( $new_quantity, 6 ),
					'inventory_value' => wc_format_decimal( $new_value, 2 ),
					'cost_complete'   => $cost_complete,
					'updated_at'      => $now,
				),
				array(
					'branch_id'    => (int) $receipt->branch_id,
					'product_id'   => (int) $line->product_id,
					'variation_id' => (int) $line->variation_id,
				),
				array( '%s', '%s', '%d', '%s' ),
				array( '%d', '%d', '%d' )
			);
			if ( false === $updated ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'gshoping_purchase_return_insufficient_stock', __( 'Could not update stock quantity and inventory value for the supplier return.', 'gshoping' ) );
			}

			$movement = $wpdb->insert(
				$movements,
				array(
					'branch_id'     => (int) $receipt->branch_id,
					'product_id'    => (int) $line->product_id,
					'variation_id'  => (int) $line->variation_id,
					'movement_type' => 'purchase_return',
					'quantity'      => $quantity,
					'unit_cost'     => wc_format_decimal( $unit_cost, 6 ),
					'total_cost'    => wc_format_decimal( $total_cost, 2 ),
					'cost_status'   => $cost_status,
					'reference_type' => 'purchase_return',
					'reference_id'  => $return_id,
					'note'          => sanitize_textarea_field( $notes ),
					'created_by'    => get_current_user_id(),
					'created_at'    => $now,
				),
				array( '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%s' )
			);
			if ( false === $movement ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'gshoping_purchase_return_movement_failed', __( 'Could not record the supplier return stock movement.', 'gshoping' ) );
			}

			$saved_line = $wpdb->insert(
				$return_items,
				array(
					'return_id' => $return_id,
					'receipt_item_id' => (int) $receipt_item_id,
					'purchase_order_item_id' => (int) $line->purchase_order_item_id,
					'product_id' => (int) $line->product_id,
					'variation_id' => (int) $line->variation_id,
					'quantity' => $quantity,
					'unit_cost' => $line->unit_cost,
					'created_at' => $now,
				),
				array( '%d', '%d', '%d', '%d', '%d', '%f', '%f', '%s' )
			);
			if ( false === $saved_line ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'gshoping_purchase_return_line_failed', __( 'Could not save the supplier return item.', 'gshoping' ) );
			}
			$total_credit += (float) $quantity * (float) $line->unit_cost;
		}

		$total_credit = wc_format_decimal( $total_credit, 6 );
		$credit_updated = $wpdb->update(
			$returns,
			array( 'credit_amount' => $total_credit ),
			array( 'id' => $return_id ),
			array( '%f' ),
			array( '%d' )
		);
		if ( false === $credit_updated ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_purchase_return_credit_failed', __( 'Could not calculate the supplier credit amount.', 'gshoping' ) );
		}
		$credit_inserted = $wpdb->insert(
			$credits,
			array(
				'return_id' => $return_id,
				'supplier_id' => (int) $receipt->supplier_id,
				'credit_number' => 'SC-' . str_pad( (string) $return_id, 8, '0', STR_PAD_LEFT ),
				'amount' => $total_credit,
				'status' => 'pending',
				'created_by' => get_current_user_id(),
				'created_at' => $now,
			),
			array( '%d', '%d', '%s', '%f', '%s', '%d', '%s' )
		);
		if ( false === $credit_inserted ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_purchase_return_credit_record_failed', __( 'Could not create the supplier credit record.', 'gshoping' ) );
		}
		$credit_id = (int) $wpdb->insert_id;
		$credit_number = 'SC-' . str_pad( (string) $return_id, 8, '0', STR_PAD_LEFT );

		if ( false === $wpdb->query( 'COMMIT' ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_purchase_return_commit_failed', __( 'Could not commit the supplier return.', 'gshoping' ) );
		}
		$journal_id = Gshoping_Accounting::post_supplier_credit( $credit_id, $credit_number, substr( $now, 0, 10 ), $total_credit );
		if ( is_wp_error( $journal_id ) ) {
			Gshoping_Audit::record(
				'supplier_credit_journal_failed',
				'supplier_credit',
				$credit_id,
				array(
					'return_id' => $return_id,
					'error_code' => $journal_id->get_error_code(),
				)
			);
		}
		Gshoping_Audit::record(
			'supplier_purchase_returned',
			'purchase_return',
			$return_id,
			array(
				'receipt_id' => $receipt_id,
				'supplier_id' => (int) $receipt->supplier_id,
				'credit_amount' => $total_credit,
			)
		);
		return $return_id;
	}

	/**
	 * Apply a supplier credit against an outstanding invoice for the same supplier.
	 *
	 * @param int    $credit_id Supplier credit ID.
	 * @param int    $invoice_id Supplier invoice ID.
	 * @param string $amount Amount to apply.
	 * @param string $request_key Unique submission key.
	 * @return int|WP_Error Application ID or an error.
	 */
	public static function settle_credit( $credit_id, $invoice_id, $amount, $request_key ) {
		global $wpdb;
		$invoice_id = absint( $invoice_id );
		if ( ! $invoice_id ) {
			return new WP_Error( 'gshoping_credit_invalid', __( 'Choose a valid supplier invoice.', 'gshoping' ) );
		}
		// Share the supplier-payment lock so credit applications cannot race with
		// payment journal posting or its compensating rollback.
		$lock_name = 'gshoping_suppay_' . substr( md5( (string) $invoice_id ), 0, 32 );
		$lock = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock_name ) );
		if ( '1' !== (string) $lock ) {
			return new WP_Error( 'gshoping_credit_invoice_lock_failed', __( 'This supplier invoice is being updated. Try again.', 'gshoping' ) );
		}
		try {
			return self::settle_credit_unlocked( $credit_id, $invoice_id, $amount, $request_key );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
		}
	}

	/**
	 * Apply a supplier credit while holding the invoice-level advisory lock.
	 *
	 * @param int    $credit_id Credit record.
	 * @param int    $invoice_id Supplier invoice.
	 * @param string $amount Amount to apply.
	 * @param string $request_key Unique request key.
	 * @return int|WP_Error Application ID or error.
	 */
	private static function settle_credit_unlocked( $credit_id, $invoice_id, $amount, $request_key ) {
		global $wpdb;

		if ( ! current_user_can( 'gshoping_manage_purchases' ) || ! current_user_can( 'gshoping_manage_accounting' ) ) {
			return new WP_Error( 'gshoping_credit_forbidden', __( 'You need purchasing and accounting permissions to apply supplier credits.', 'gshoping' ) );
		}

		$credit_id = absint( $credit_id );
		$invoice_id = absint( $invoice_id );
		$amount = wc_format_decimal( $amount, 2 );
		$request_key = sanitize_text_field( $request_key );
		if ( ! $credit_id || ! $invoice_id || ! is_numeric( $amount ) || (float) $amount <= 0 || '' === $request_key || strlen( $request_key ) > 191 ) {
			return new WP_Error( 'gshoping_credit_invalid', __( 'Enter a valid credit, invoice, amount and unique request key.', 'gshoping' ) );
		}

		$credits = $wpdb->prefix . 'gshoping_supplier_credits';
		$invoices = $wpdb->prefix . 'gshoping_supplier_invoices';
		$entries = $wpdb->prefix . 'gshoping_journal_entries';
		$applications = $wpdb->prefix . 'gshoping_supplier_credit_applications';
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return new WP_Error( 'gshoping_credit_transaction', __( 'Could not start supplier credit application.', 'gshoping' ) );
		}

		$credit = $wpdb->get_row( $wpdb->prepare( 'SELECT id, supplier_id, amount FROM %i WHERE id = %d FOR UPDATE', $credits, $credit_id ) );
		$invoice = $wpdb->get_row( $wpdb->prepare( 'SELECT id, supplier_id, amount, paid_amount, credited_amount FROM %i WHERE id = %d FOR UPDATE', $invoices, $invoice_id ) );
		if ( ! $credit || ! $invoice ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_credit_record_missing', __( 'Supplier credit or invoice was not found.', 'gshoping' ) );
		}
		if ( (int) $credit->supplier_id !== (int) $invoice->supplier_id ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_credit_supplier_mismatch', __( 'A supplier credit can only be applied to an invoice from the same supplier.', 'gshoping' ) );
		}
		$credit_journal = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, status FROM %i WHERE source_type = %s AND source_id = %d LIMIT 1',
				$entries,
				'supplier_credit',
				$credit_id
			)
		);
		if ( ! $credit_journal || 'posted' !== $credit_journal->status ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_credit_journal_pending', __( 'This supplier credit cannot be applied until its accounting journal is posted. Retry supplier journals, then try again.', 'gshoping' ) );
		}
		$duplicate = $wpdb->get_row( $wpdb->prepare( 'SELECT id, credit_id, invoice_id, amount FROM %i WHERE request_key = %s LIMIT 1', $applications, $request_key ) );
		if ( $duplicate ) {
			$same_request = (int) $duplicate->credit_id === $credit_id && (int) $duplicate->invoice_id === $invoice_id && abs( (float) $duplicate->amount - (float) $amount ) < 0.00001;
			$wpdb->query( 'ROLLBACK' );
			if ( ! $same_request ) {
				return new WP_Error( 'gshoping_credit_key_conflict', __( 'This supplier credit request key belongs to different application details.', 'gshoping' ) );
			}
			return (int) $duplicate->id;
		}

		$applied = (float) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(amount), 0) FROM %i WHERE credit_id = %d', $applications, $credit_id ) );
		$credit_remaining = round( (float) $credit->amount - $applied, 2 );
		$invoice_due = round( (float) $invoice->amount - (float) $invoice->paid_amount - (float) $invoice->credited_amount, 2 );
		if ( (float) $amount > $credit_remaining + 0.00001 ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_credit_overapply', __( 'Applied amount cannot exceed the remaining supplier credit.', 'gshoping' ) );
		}
		if ( (float) $amount > $invoice_due + 0.00001 ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_credit_invoice_overapply', __( 'Applied credit cannot exceed the invoice outstanding balance.', 'gshoping' ) );
		}

		$now = current_time( 'mysql', true );
		$inserted = $wpdb->insert(
			$applications,
			array(
				'credit_id' => $credit_id,
				'invoice_id' => $invoice_id,
				'request_key' => $request_key,
				'amount' => $amount,
				'applied_at' => $now,
				'created_by' => get_current_user_id(),
			),
			array( '%d', '%d', '%s', '%f', '%s', '%d' )
		);
		if ( false === $inserted ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_credit_application_save_failed', __( 'Supplier credit application could not be saved.', 'gshoping' ) );
		}

		$new_credit_applied = round( $applied + (float) $amount, 2 );
		$credit_status = $new_credit_applied >= (float) $credit->amount - 0.00001 ? 'applied' : 'partial';
		$credit_updated = $wpdb->update(
			$credits,
			array( 'status' => $credit_status ),
			array( 'id' => $credit_id ),
			array( '%s' ),
			array( '%d' )
		);
		$new_invoice_credited = round( (float) $invoice->credited_amount + (float) $amount, 2 );
		$new_invoice_total_settled = (float) $invoice->paid_amount + $new_invoice_credited;
		$invoice_status = $new_invoice_total_settled >= (float) $invoice->amount - 0.00001 ? 'paid' : ( $new_invoice_total_settled > 0 ? 'partial' : 'unpaid' );
		$invoice_updated = $wpdb->update(
			$invoices,
			array(
				'credited_amount' => wc_format_decimal( $new_invoice_credited, 2 ),
				'status' => $invoice_status,
			),
			array( 'id' => $invoice_id ),
			array( '%f', '%s' ),
			array( '%d' )
		);
		if ( false === $credit_updated || false === $invoice_updated ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_credit_application_update_failed', __( 'Supplier credit or invoice balance could not be updated.', 'gshoping' ) );
		}
		if ( false === $wpdb->query( 'COMMIT' ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_credit_application_commit_failed', __( 'Supplier credit application could not be committed.', 'gshoping' ) );
		}

		$application_id = (int) $wpdb->insert_id;
		Gshoping_Audit::record(
			'supplier_credit_applied',
			'supplier_credit_application',
			$application_id,
			array(
				'credit_id' => $credit_id,
				'invoice_id' => $invoice_id,
				'amount' => $amount,
			)
		);
		return $application_id;
	}

	/**
	 * Process the protected supplier-credit application form.
	 */
	public static function handle_credit_application() {
		if ( ! current_user_can( 'gshoping_manage_purchases' ) || ! current_user_can( 'gshoping_manage_accounting' ) ) {
			wp_die( esc_html__( 'You cannot apply supplier credits.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'gshoping_apply_supplier_credit' );
		$credit_id = isset( $_POST['credit_id'] ) ? absint( wp_unslash( $_POST['credit_id'] ) ) : 0;
		$invoice_id = isset( $_POST['invoice_id'] ) ? absint( wp_unslash( $_POST['invoice_id'] ) ) : 0;
		$amount = isset( $_POST['amount'] ) ? sanitize_text_field( wp_unslash( $_POST['amount'] ) ) : '';
		$request_key = isset( $_POST['request_key'] ) ? sanitize_text_field( wp_unslash( $_POST['request_key'] ) ) : '';
		$result = self::settle_credit( $credit_id, $invoice_id, $amount, $request_key );
		wp_safe_redirect(
			add_query_arg(
				array(
					'page' => 'gshoping-purchase-returns',
					'credit_result' => is_wp_error( $result ) ? 'error' : 'saved',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Process the protected supplier-return form.
	 */
	public static function handle_return() {
		if ( ! current_user_can( 'gshoping_manage_purchases' ) || ! current_user_can( 'gshoping_manage_inventory' ) ) {
			wp_die( esc_html__( 'You cannot return supplier goods.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'gshoping_create_purchase_return' );
		$receipt_id = isset( $_POST['receipt_id'] ) ? absint( wp_unslash( $_POST['receipt_id'] ) ) : 0;
		$request_key = isset( $_POST['request_key'] ) ? sanitize_text_field( wp_unslash( $_POST['request_key'] ) ) : '';
		$notes = isset( $_POST['notes'] ) ? sanitize_textarea_field( wp_unslash( $_POST['notes'] ) ) : '';
		$items = array();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validate array shape, then sanitize each scalar value below.
		if ( isset( $_POST['returned'] ) && is_array( $_POST['returned'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each scalar value is sanitized in the loop below.
			$raw_items = wp_unslash( $_POST['returned'] );
			foreach ( $raw_items as $item_id => $quantity ) {
				if ( is_scalar( $quantity ) ) {
					$items[ absint( $item_id ) ] = sanitize_text_field( (string) $quantity );
				}
			}
		}
		$result = self::return_items( $receipt_id, $items, $request_key, $notes );
		$status = is_wp_error( $result ) ? 'error' : 'saved';
		wp_safe_redirect(
			add_query_arg(
				array(
					'page' => 'gshoping-purchase-returns',
					'return_result' => $status,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Render returnable receipt lines and supplier credit records.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'gshoping_manage_purchases' ) || ! current_user_can( 'gshoping_manage_inventory' ) ) {
			wp_die( esc_html__( 'You do not have permission to return supplier goods.', 'gshoping' ) );
		}
		global $wpdb;
		$receipts = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT r.id, r.receipt_number, r.received_at, s.name AS supplier_name
				FROM %i AS r
				INNER JOIN %i AS po ON po.id = r.purchase_order_id
				INNER JOIN %i AS s ON s.id = po.supplier_id
				ORDER BY r.id DESC LIMIT %d',
				$wpdb->prefix . 'gshoping_purchase_receipts',
				$wpdb->prefix . 'gshoping_purchase_orders',
				$wpdb->prefix . 'gshoping_suppliers',
				100
			)
		);
		$credits = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT c.id, c.supplier_id, c.credit_number, c.amount, c.status,
					COALESCE(( SELECT SUM(a.amount) FROM %i AS a WHERE a.credit_id = c.id ), 0) AS applied_amount
				FROM %i AS c ORDER BY c.id DESC LIMIT %d',
				$wpdb->prefix . 'gshoping_supplier_credit_applications',
				$wpdb->prefix . 'gshoping_supplier_credits',
				100
			)
		);
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Purchase returns and supplier credits', 'gshoping' ); ?></h1>
			<?php if ( isset( $_GET['return_result'] ) && 'saved' === sanitize_key( wp_unslash( $_GET['return_result'] ) ) ) : ?>
				<div class="notice notice-success"><p><?php echo esc_html__( 'Supplier return and pending credit record saved; stock reduced.', 'gshoping' ); ?></p></div>
			<?php elseif ( isset( $_GET['return_result'] ) && 'error' === sanitize_key( wp_unslash( $_GET['return_result'] ) ) ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html__( 'Supplier return failed. Check received quantities and available stock.', 'gshoping' ); ?></p></div>
			<?php endif; ?>
			<p><?php echo esc_html__( 'Returns are limited to quantities actually received and not previously returned. A supplier credit record is created for each return.', 'gshoping' ); ?></p>
			<?php foreach ( $receipts as $receipt ) : ?>
				<?php
				$lines = $wpdb->get_results(
					$wpdb->prepare(
						'SELECT ri.id, ri.product_id, ri.variation_id, ri.quantity, poi.product_name, poi.unit_cost,
							( SELECT COALESCE(SUM(pri.quantity), 0) FROM %i AS pri
								INNER JOIN %i AS pr ON pr.id = pri.return_id
								WHERE pri.receipt_item_id = ri.id ) AS returned_quantity
						FROM %i AS ri
						INNER JOIN %i AS poi ON poi.id = ri.purchase_order_item_id
						WHERE ri.receipt_id = %d ORDER BY ri.id ASC',
						$wpdb->prefix . 'gshoping_purchase_return_items',
						$wpdb->prefix . 'gshoping_purchase_returns',
						$wpdb->prefix . 'gshoping_purchase_receipt_items',
						$wpdb->prefix . 'gshoping_purchase_order_items',
						$receipt->id
					)
				);
				?>
				<h2><?php echo esc_html( $receipt->receipt_number . ' — ' . $receipt->supplier_name ); ?></h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="gshoping_create_purchase_return">
					<input type="hidden" name="receipt_id" value="<?php echo esc_attr( $receipt->id ); ?>">
					<input type="hidden" name="request_key" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
					<?php wp_nonce_field( 'gshoping_create_purchase_return' ); ?>
					<table class="widefat striped"><thead><tr><th><?php echo esc_html__( 'Product', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Received', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Returned', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Returnable', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Return now', 'gshoping' ); ?></th></tr></thead><tbody>
					<?php foreach ( $lines as $line ) : ?>
						<?php $available = max( 0, (float) $line->quantity - (float) $line->returned_quantity ); ?>
						<tr>
							<td><?php echo esc_html( $line->product_name ); ?></td>
							<td><?php echo esc_html( wc_format_decimal( $line->quantity, 6 ) ); ?></td>
							<td><?php echo esc_html( wc_format_decimal( $line->returned_quantity, 6 ) ); ?></td>
							<td><?php echo esc_html( wc_format_decimal( $available, 6 ) ); ?></td>
							<td><input type="number" min="0" max="<?php echo esc_attr( $available ); ?>" step="0.000001" name="returned[<?php echo esc_attr( $line->id ); ?>]" value="0"></td>
						</tr>
					<?php endforeach; ?>
					</tbody></table>
					<p><label><?php echo esc_html__( 'Return reason / notes', 'gshoping' ); ?><br><textarea name="notes" rows="2" class="large-text"></textarea></label></p>
					<?php submit_button( __( 'Save supplier return', 'gshoping' ) ); ?>
				</form>
			<?php endforeach; ?>
			<h2><?php echo esc_html__( 'Supplier credit records', 'gshoping' ); ?></h2>
			<?php if ( isset( $_GET['credit_result'] ) && 'saved' === sanitize_key( wp_unslash( $_GET['credit_result'] ) ) ) : ?>
				<div class="notice notice-success"><p><?php echo esc_html__( 'Supplier credit applied to the invoice.', 'gshoping' ); ?></p></div>
			<?php elseif ( isset( $_GET['credit_result'] ) && 'error' === sanitize_key( wp_unslash( $_GET['credit_result'] ) ) ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html__( 'Supplier credit application failed. Check supplier, invoice and remaining balances.', 'gshoping' ); ?></p></div>
			<?php endif; ?>
			<table class="widefat striped"><thead><tr><th><?php echo esc_html__( 'Credit number', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Amount', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Applied', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Remaining', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Status', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Apply to invoice', 'gshoping' ); ?></th></tr></thead><tbody>
			<?php foreach ( $credits as $credit ) : ?>
				<?php $credit_remaining = max( 0, (float) $credit->amount - (float) $credit->applied_amount ); ?>
				<tr>
					<td><?php echo esc_html( $credit->credit_number ); ?></td>
					<td><?php echo esc_html( wc_format_decimal( $credit->amount, 2 ) ); ?></td>
					<td><?php echo esc_html( wc_format_decimal( $credit->applied_amount, 2 ) ); ?></td>
					<td><?php echo esc_html( wc_format_decimal( $credit_remaining, 2 ) ); ?></td>
					<td><?php echo esc_html( ucfirst( $credit->status ) ); ?></td>
					<td>
						<?php if ( $credit_remaining > 0 && current_user_can( 'gshoping_manage_accounting' ) ) : ?>
							<?php
							$credit_invoices = $wpdb->get_results(
								$wpdb->prepare(
									'SELECT id, invoice_number, amount, paid_amount, credited_amount FROM %i
									WHERE supplier_id = %d AND amount > paid_amount + credited_amount ORDER BY id DESC LIMIT %d',
									$wpdb->prefix . 'gshoping_supplier_invoices',
									(int) $credit->supplier_id,
									100
								)
							);
							?>
							<?php if ( ! empty( $credit_invoices ) ) : ?>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
									<input type="hidden" name="action" value="gshoping_apply_supplier_credit">
									<input type="hidden" name="credit_id" value="<?php echo esc_attr( $credit->id ); ?>">
									<?php wp_nonce_field( 'gshoping_apply_supplier_credit' ); ?>
									<select required name="invoice_id">
										<?php foreach ( $credit_invoices as $credit_invoice ) : ?>
											<option value="<?php echo esc_attr( $credit_invoice->id ); ?>"><?php echo esc_html( $credit_invoice->invoice_number . ' — ' . wc_format_decimal( (float) $credit_invoice->amount - (float) $credit_invoice->paid_amount - (float) $credit_invoice->credited_amount, 2 ) ); ?></option>
										<?php endforeach; ?>
									</select>
									<input required type="number" min="0.01" max="<?php echo esc_attr( $credit_remaining ); ?>" step="0.01" name="amount">
									<input type="hidden" name="request_key" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
									<button class="button"><?php echo esc_html__( 'Apply credit', 'gshoping' ); ?></button>
								</form>
							<?php else : ?>
								—
							<?php endif; ?>
						<?php else : ?>
							—
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			<?php if ( empty( $credits ) ) : ?>
				<tr><td colspan="3"><?php echo esc_html__( 'No supplier credits recorded.', 'gshoping' ); ?></td></tr>
			<?php endif; ?>
			</tbody></table>
		</div>
		<?php
	}
}
