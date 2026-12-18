<?php
/**
 * POS customer returns, cash refund records and store credit notes.
 *
 * @package Gshoping
 */

defined( 'ABSPATH' ) || exit;

/**
 * Records verified returns against completed POS orders.
 */
final class Gshoping_POS_Returns {
	/**
	 * Register POS return administration and AJAX.
	 */
	public static function init() {
		add_submenu_page( 'gshoping-pos', __( 'POS Returns & Credit Notes', 'gshoping' ), __( 'Returns & Credit Notes', 'gshoping' ), 'gshoping_use_pos', 'gshoping-pos-returns', array( __CLASS__, 'render_page' ) );
		add_action( 'wp_ajax_gshoping_pos_record_return', array( __CLASS__, 'ajax_record_return' ) );
	}

	/**
	 * Record a partial or full return and update the shared stock ledger atomically.
	 *
	 * @param int    $order_id Original POS order.
	 * @param array  $items Order item IDs and quantities.
	 * @param string $refund_method cash or store_credit.
	 * @param string $request_key Unique request key.
	 * @return array|WP_Error
	 */
	public static function record_return( $order_id, $items, $refund_method, $request_key ) {
		global $wpdb;
		$order_id = absint( $order_id );
		if ( ! $order_id ) {
			return new WP_Error( 'gshoping_pos_return_order_invalid', __( 'Enter a valid completed Gshoping POS sale number.', 'gshoping' ) );
		}
		// WooCommerce HPOS stores orders outside wp_posts. A per-order advisory
		// lock serializes returns consistently with both HPOS and legacy storage.
		$lock_name = 'gshoping_posret_' . substr( md5( (string) $order_id ), 0, 32 );
		$lock = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock_name ) );
		if ( '1' !== (string) $lock ) {
			return new WP_Error( 'gshoping_pos_return_busy', __( 'This sale is being returned by another request. Try again.', 'gshoping' ) );
		}
		try {
			return self::record_return_unlocked( $order_id, $items, $refund_method, $request_key );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
		}
	}

	/**
	 * Record a POS return while holding the original-sale advisory lock.
	 *
	 * @param int    $order_id Original POS order.
	 * @param array  $items Returned order lines.
	 * @param string $refund_method Cash or store credit.
	 * @param string $request_key Unique request key.
	 * @return int|WP_Error Return ID or error.
	 */
	private static function record_return_unlocked( $order_id, $items, $refund_method, $request_key ) {
		global $wpdb;

		if ( ! current_user_can( 'gshoping_use_pos' ) ) {
			return new WP_Error( 'gshoping_pos_return_forbidden', __( 'You are not allowed to record POS returns.', 'gshoping' ) );
		}
		$order = wc_get_order( absint( $order_id ) );
		if ( ! $order instanceof WC_Order || 'gshoping_pos' !== $order->get_created_via() || 'yes' !== $order->get_meta( '_gshoping_pos_stock_recorded', true ) || ! in_array( $order->get_status(), array( 'processing', 'completed' ), true ) ) {
			return new WP_Error( 'gshoping_pos_return_order_invalid', __( 'Enter a valid completed Gshoping POS sale number.', 'gshoping' ) );
		}
		$original_session_id = absint( $order->get_meta( '_gshoping_pos_register_session_id', true ) );
		if ( ! $original_session_id ) {
			return new WP_Error( 'gshoping_pos_return_session_missing', __( 'The original sale has no register session; return was not recorded.', 'gshoping' ) );
		}
		$refund_method = sanitize_key( $refund_method );
		$request_key = sanitize_text_field( $request_key );
		if ( ! in_array( $refund_method, array( 'cash', 'store_credit' ), true ) || '' === $request_key || strlen( $request_key ) > 160 ) {
			return new WP_Error( 'gshoping_pos_return_invalid_request', __( 'Choose cash refund or store credit and provide a valid request key.', 'gshoping' ) );
		}
		if ( ! is_array( $items ) || empty( $items ) || count( $items ) > 100 ) {
			return new WP_Error( 'gshoping_pos_return_invalid_items', __( 'Select between 1 and 100 sale lines to return.', 'gshoping' ) );
		}

		$normalized = array();
		foreach ( $items as $line ) {
			$item_id = isset( $line['order_item_id'] ) ? absint( $line['order_item_id'] ) : 0;
			$quantity = isset( $line['quantity'] ) ? wc_format_decimal( $line['quantity'], 6 ) : '';
			$order_item = $order->get_item( $item_id );
			if ( ! $item_id || ! $order_item instanceof WC_Order_Item_Product || ! is_numeric( $quantity ) || (float) $quantity <= 0 ) {
				return new WP_Error( 'gshoping_pos_return_invalid_line', __( 'A returned sale line or quantity is invalid.', 'gshoping' ) );
			}
			if ( ! isset( $normalized[ $item_id ] ) ) {
				$normalized[ $item_id ] = array(
					'order_item_id' => $item_id,
					'product_id' => (int) $order_item->get_product_id(),
					'variation_id' => (int) $order_item->get_variation_id(),
					'quantity' => 0.0,
					'unit_net' => (float) $order_item->get_total() / max( 0.000001, (float) $order_item->get_quantity() ),
					'unit_tax' => (float) $order_item->get_total_tax() / max( 0.000001, (float) $order_item->get_quantity() ),
				);
			}
			$normalized[ $item_id ]['quantity'] += (float) $quantity;
		}
		ksort( $normalized, SORT_NUMERIC );

		$session_id = $original_session_id;
		$returns_table = $wpdb->prefix . 'gshoping_pos_returns';
		$items_table = $wpdb->prefix . 'gshoping_pos_return_items';
		$batch_table = $wpdb->prefix . 'gshoping_stock_batches';
		$balance_table = $wpdb->prefix . 'gshoping_stock_balances';
		$movement_table = $wpdb->prefix . 'gshoping_stock_movements';

		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return new WP_Error( 'gshoping_pos_return_transaction', __( 'Could not start the return transaction.', 'gshoping' ) );
		}
		// A retry must return the original credit note without restoring stock twice.
		$existing_return = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE request_key = %s FOR UPDATE',
				$returns_table,
				$request_key
			)
		);
		if ( $existing_return ) {
			if ( (int) $existing_return->order_id !== (int) $order->get_id() || $existing_return->refund_method !== $refund_method ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'gshoping_pos_return_key_conflict', __( 'This return request key was already used with different details.', 'gshoping' ) );
			}
			$existing_items = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT order_item_id, quantity FROM %i WHERE return_id = %d ORDER BY order_item_id ASC',
					$items_table,
					(int) $existing_return->id
				)
			);
			$matches = count( $existing_items ) === count( $normalized );
			if ( $matches ) {
				$index = 0;
				foreach ( $normalized as $normalized_line ) {
					$existing_line = $existing_items[ $index ];
					if ( (int) $existing_line->order_item_id !== (int) $normalized_line['order_item_id'] || abs( (float) $existing_line->quantity - (float) $normalized_line['quantity'] ) > 0.0000005 ) {
						$matches = false;
						break;
					}
					++$index;
				}
			}
			if ( ! $matches ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'gshoping_pos_return_key_conflict', __( 'This return request key was already used with different returned items.', 'gshoping' ) );
			}
			$return_id = (int) $existing_return->id;
			$wpdb->query( 'ROLLBACK' );
			$journal_id = absint( $existing_return->journal_entry_id );
			if ( ! $journal_id ) {
				$journal_id = Gshoping_Accounting::post_pos_return( $return_id );
			}
			$accounting_warning = is_wp_error( $journal_id );
			$unknown_cost_count = (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(*) FROM %i WHERE return_id = %d AND cost_status <> %s',
					$items_table,
					$return_id,
					'known'
				)
			);
			return array(
				'return_id' => $return_id,
				'credit_note_number' => $existing_return->credit_note_number,
				'amount' => $existing_return->amount,
				'refund_method' => $existing_return->refund_method,
				'journal_entry_id' => $accounting_warning ? 0 : absint( $journal_id ),
				'accounting_warning' => $accounting_warning,
				'cost_warning' => $unknown_cost_count > 0,
			);
		}
		// Attribute a new refund to the register that actually pays it, not the original sale.
		$active_session = Gshoping_POS::get_active_session();
		if ( ! $active_session ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_pos_return_session_required', __( 'Open your register before recording a new refund.', 'gshoping' ) );
		}
		// Serialize refunds with register closure so cash reconciliation cannot miss an in-flight payout.
		$locked_session = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, branch_id FROM %i WHERE id = %d AND user_id = %d AND status = %s FOR UPDATE',
				$wpdb->prefix . 'gshoping_pos_register_sessions',
				(int) $active_session->id,
				get_current_user_id(),
				'open'
			)
		);
		if ( ! $locked_session ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_pos_return_session_required', __( 'Open your register before recording a new refund.', 'gshoping' ) );
		}
		$active_session = $locked_session;
		$session_id = (int) $active_session->id;
		$branch_id = (int) $active_session->branch_id;
		if ( ! $branch_id ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_pos_return_branch_missing', __( 'The active register branch could not be found.', 'gshoping' ) );
		}

		$batch_key = 'pos-return-' . hash( 'sha256', $request_key );
		$claimed = $wpdb->insert(
			$batch_table,
			array(
				'batch_key' => $batch_key,
				'reference_type' => 'pos_return',
				'reference_id' => $order->get_id(),
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%d', '%s' )
		);
		if ( false === $claimed ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_pos_return_duplicate', __( 'This return request was already recorded.', 'gshoping' ) );
		}

		$total = 0.0;
		$total_net = 0.0;
		$total_tax = 0.0;
		$total_cost = 0.0;
		foreach ( $normalized as &$line ) {
			$sold_item = $order->get_item( $line['order_item_id'] );
			$returned = (float) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COALESCE(SUM(quantity), 0) FROM %i WHERE order_item_id = %d',
					$items_table,
					$line['order_item_id']
				)
			);
			$available = (float) $sold_item->get_quantity() - $returned;
			if ( $line['quantity'] > $available + 0.0000005 ) {
				$wpdb->query( 'ROLLBACK' );
				/* translators: 1: order item ID, 2: original sold quantity, 3: quantity already returned, 4: requested return quantity. */
				$message = sprintf( __( 'Return quantity exceeds the remaining sold quantity (item %1$d, sold %2$s, previously returned %3$s, requested %4$s).', 'gshoping' ), (int) $line['order_item_id'], (string) $sold_item->get_quantity(), (string) $returned, (string) $line['quantity'] );
				return new WP_Error( 'gshoping_pos_return_exceeds_sold', $message );
			}
			$legacy_items = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT id, quantity, line_amount FROM %i
					WHERE order_item_id = %d AND net_amount = 0 AND tax_amount = 0 AND line_amount > 0',
					$items_table,
					$line['order_item_id']
				)
			);
			$sold_quantity = max( 0.000001, (float) $sold_item->get_quantity() );
			foreach ( $legacy_items as $legacy_item ) {
				$legacy_net = round( (float) $sold_item->get_total() * ( (float) $legacy_item->quantity / $sold_quantity ), 2 );
				$legacy_tax = round( (float) $legacy_item->line_amount - $legacy_net, 2 );
				$legacy_updated = $wpdb->update(
					$items_table,
					array(
						'net_amount' => wc_format_decimal( $legacy_net, 2 ),
						'tax_amount' => wc_format_decimal( $legacy_tax, 2 ),
					),
					array( 'id' => (int) $legacy_item->id ),
					array( '%s', '%s' ),
					array( '%d' )
				);
				if ( false === $legacy_updated ) {
					$wpdb->query( 'ROLLBACK' );
					return new WP_Error( 'gshoping_pos_return_legacy_amount_failed', __( 'Could not reconcile an earlier return amount.', 'gshoping' ) );
				}
			}
			$previous_amounts = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT COALESCE(SUM(net_amount), 0.00) AS net_total, COALESCE(SUM(tax_amount), 0.00) AS tax_total
					FROM %i WHERE order_item_id = %d',
					$items_table,
					$line['order_item_id']
				)
			);
			$previous_net = $previous_amounts ? (float) $previous_amounts->net_total : 0.0;
			$previous_tax = $previous_amounts ? (float) $previous_amounts->tax_total : 0.0;
			$is_final_return = abs( (float) $line['quantity'] - $available ) <= 0.0000005;
			if ( $is_final_return ) {
				$line_net = round( (float) $sold_item->get_total() - $previous_net, 2 );
				$line_tax = round( (float) $sold_item->get_total_tax() - $previous_tax, 2 );
			} else {
				$line_net = round( (float) $line['quantity'] * $line['unit_net'], 2 );
				$line_tax = round( (float) $line['quantity'] * $line['unit_tax'], 2 );
			}
			$line['net_amount'] = wc_format_decimal( $line_net, 2 );
			$line['tax_amount'] = wc_format_decimal( $line_tax, 2 );
			$line['line_amount'] = wc_format_decimal( $line_net + $line_tax, 2 );
			$sale_movement = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT quantity, unit_cost, total_cost, cost_status FROM %i
					WHERE reference_type = %s AND reference_id = %d AND product_id = %d AND variation_id = %d AND movement_type = %s
					ORDER BY id ASC LIMIT 1',
					$movement_table,
					'pos_order',
					$order->get_id(),
					$line['product_id'],
					$line['variation_id'],
					'sale'
				)
			);
			$line['unit_cost'] = $sale_movement && 'known' === $sale_movement->cost_status ? wc_format_decimal( $sale_movement->unit_cost, 6 ) : '0.000000';
			$line['cost_status'] = $sale_movement && 'known' === $sale_movement->cost_status ? 'known' : 'unknown';
			$line['cost_amount'] = '0.00';
			if ( 'known' === $line['cost_status'] && (float) $sale_movement->quantity > 0 ) {
				$previous_cost = (float) $wpdb->get_var(
					$wpdb->prepare(
						'SELECT COALESCE(SUM(cost_amount), 0.00) FROM %i WHERE order_item_id = %d',
						$items_table,
						$line['order_item_id']
					)
				);
				$remaining_cost_quantity = (float) $sale_movement->quantity - $returned;
				$line_cost = abs( (float) $line['quantity'] - $remaining_cost_quantity ) <= 0.0000005
					? round( (float) $sale_movement->total_cost - $previous_cost, 2 )
					: round( (float) $sale_movement->total_cost * ( (float) $line['quantity'] / (float) $sale_movement->quantity ), 2 );
				$line['cost_amount'] = wc_format_decimal( max( 0, $line_cost ), 2 );
				$total_cost += (float) $line['cost_amount'];
			}
			$total_net += (float) $line['net_amount'];
			$total_tax += (float) $line['tax_amount'];
			$total += (float) $line['line_amount'];
		}
		unset( $line );
		$now = current_time( 'mysql', true );
		$inserted = $wpdb->insert(
			$returns_table,
			array(
				'order_id' => $order->get_id(),
				'session_id' => $session_id,
				'request_key' => $request_key,
				'credit_note_number' => 'PENDING-' . wp_generate_password( 12, false, false ),
				'refund_method' => $refund_method,
				'amount' => wc_format_decimal( $total, 2 ),
				'net_amount' => wc_format_decimal( $total_net, 2 ),
				'tax_amount' => wc_format_decimal( $total_tax, 2 ),
				'journal_entry_id' => 0,
				'accounting_error' => '',
				'created_by' => get_current_user_id(),
				'created_at' => $now,
			),
			array( '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%s' )
		);
		if ( false === $inserted ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_pos_return_save_failed', __( 'Could not save the return record.', 'gshoping' ) );
		}
		$return_id = (int) $wpdb->insert_id;
		$credit_note = 'PCN-' . str_pad( (string) $return_id, 8, '0', STR_PAD_LEFT );
		$credit_note_updated = $wpdb->update(
			$returns_table,
			array( 'credit_note_number' => $credit_note ),
			array( 'id' => $return_id ),
			array( '%s' ),
			array( '%d' )
		);
		if ( false === $credit_note_updated ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_pos_return_number_failed', __( 'Could not assign the POS credit-note number. No stock was restored and no return was committed.', 'gshoping' ) );
		}
		$movement_ids = array();
		foreach ( $normalized as $line ) {
			$quantity = wc_format_decimal( $line['quantity'], 6 );
			$balance = $wpdb->query(
				$wpdb->prepare(
					'INSERT IGNORE INTO %i (branch_id, product_id, variation_id, quantity, inventory_value, cost_complete, updated_at) VALUES (%d, %d, %d, 0, 0.00, 1, %s)',
					$balance_table,
					$branch_id,
					$line['product_id'],
					$line['variation_id'],
					$now
				)
			);
			if ( false === $balance ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'gshoping_pos_return_balance_failed', __( 'Could not initialize returned stock.', 'gshoping' ) );
			}
			$locked_balance = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT quantity, inventory_value, cost_complete FROM %i WHERE branch_id = %d AND product_id = %d AND variation_id = %d FOR UPDATE',
					$balance_table,
					$branch_id,
					$line['product_id'],
					$line['variation_id']
				)
			);
			if ( ! $locked_balance ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'gshoping_pos_return_balance_lock_failed', __( 'Could not lock the returned stock balance.', 'gshoping' ) );
			}
			$current_quantity = (float) $locked_balance->quantity;
			$current_value = (float) $locked_balance->inventory_value;
			$cost_complete = (int) $locked_balance->cost_complete;
			if ( $current_quantity <= 0.0000005 ) {
				$current_value = 0.0;
				$cost_complete = 1;
			}
			$new_inventory_value = round( $current_value + (float) $line['cost_amount'], 2 );
			$new_cost_complete = $cost_complete && 'known' === $line['cost_status'] ? 1 : 0;
			$updated = $wpdb->update(
				$balance_table,
				array(
					'quantity'        => wc_format_decimal( $current_quantity + (float) $quantity, 6 ),
					'inventory_value' => wc_format_decimal( $new_inventory_value, 2 ),
					'cost_complete'   => $new_cost_complete,
					'updated_at'      => $now,
				),
				array(
					'branch_id'    => $branch_id,
					'product_id'   => $line['product_id'],
					'variation_id' => $line['variation_id'],
				),
				array( '%s', '%s', '%d', '%s' ),
				array( '%d', '%d', '%d' )
			);
			if ( false === $updated ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'gshoping_pos_return_stock_failed', __( 'Could not add returned quantity and value to stock.', 'gshoping' ) );
			}
			$item_inserted = $wpdb->insert(
				$items_table,
				array(
					'return_id' => $return_id,
					'order_item_id' => $line['order_item_id'],
					'product_id' => $line['product_id'],
					'variation_id' => $line['variation_id'],
					'quantity' => $quantity,
					'net_amount' => $line['net_amount'],
					'tax_amount' => $line['tax_amount'],
					'unit_cost' => $line['unit_cost'],
					'cost_amount' => $line['cost_amount'],
					'cost_status' => $line['cost_status'],
					'line_amount' => $line['line_amount'],
					'created_at' => $now,
				),
				array( '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
			);
			if ( false === $item_inserted || ! $wpdb->insert_id ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'gshoping_pos_return_item_failed', __( 'Could not save returned sale lines.', 'gshoping' ) );
			}
			$movement_inserted = $wpdb->insert(
				$movement_table,
				array(
					'branch_id' => $branch_id,
					'product_id' => $line['product_id'],
					'variation_id' => $line['variation_id'],
					'movement_type' => 'sale_return',
					'quantity' => $quantity,
					'unit_cost' => $line['unit_cost'],
					'total_cost' => $line['cost_amount'],
					'cost_status' => $line['cost_status'],
					'reference_type' => 'pos_return',
					'reference_id' => $order->get_id(),
					'note' => 'POS return ' . $credit_note,
					'created_by' => get_current_user_id(),
					'created_at' => $now,
				),
				array( '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%s' )
			);
			if ( false === $movement_inserted || ! $wpdb->insert_id ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'gshoping_pos_return_movement_failed', __( 'Could not save the stock return movement.', 'gshoping' ) );
			}
			$movement_ids[] = (int) $wpdb->insert_id;
		}
		if ( false === $wpdb->query( 'COMMIT' ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_pos_return_commit_failed', __( 'Could not commit the return.', 'gshoping' ) );
		}
		$journal_id = Gshoping_Accounting::post_pos_return( $return_id );
		$accounting_warning = is_wp_error( $journal_id );
		if ( $accounting_warning ) {
			$accounting_error_code = $journal_id->get_error_code();
			$wpdb->update(
				$returns_table,
				array( 'accounting_error' => $accounting_error_code ),
				array( 'id' => $return_id ),
				array( '%s' ),
				array( '%d' )
			);
			/* translators: 1: Credit note number, 2: Accounting posting error code. */
			$order->add_order_note( sprintf( __( 'POS return %1$s was recorded, but its accounting journal needs review. Error code: %2$s', 'gshoping' ), $credit_note, $accounting_error_code ) );
		} else {
			$journal_id = absint( $journal_id );
		}
		$refund_instruction = 'cash' === $refund_method
			? __( 'Cash payout is a manual step; confirm that cash was physically paid.', 'gshoping' )
			: __( 'The credit note is recorded as a liability; wallet redemption is not yet available.', 'gshoping' );
		$unknown_cost_count = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE return_id = %d AND cost_status <> %s',
				$items_table,
				$return_id,
				'known'
			)
		);
		$cost_warning = $unknown_cost_count > 0;
		if ( $cost_warning ) {
			$refund_instruction .= ' ' . __( 'The original stock cost was incomplete, so the COGS reversal could not be fully posted.', 'gshoping' );
		}
		/* translators: 1: Credit note number, 2: Original order number, 3: Refund method, 4: Refund amount, 5: Manual refund instruction. */
		$return_note_template = __( 'Gshoping POS return %1$s recorded for order %2$s. Method: %3$s. Amount: %4$s. %5$s', 'gshoping' );
		$return_note = sprintf(
			$return_note_template,
			$credit_note,
			$order->get_order_number(),
			$refund_method,
			wc_format_decimal( $total, 2 ),
			$refund_instruction
		);
		$order->add_order_note( $return_note );
		Gshoping_Audit::record(
			'pos_return_recorded',
			'pos_return',
			$return_id,
			array(
				'order_id' => $order->get_id(),
				'amount' => wc_format_decimal( $total, 2 ),
				'method' => $refund_method,
				'journal_entry_id' => $accounting_warning ? 0 : $journal_id,
				'accounting_warning' => $accounting_warning,
				'cost_warning' => $cost_warning,
				'movement_ids' => $movement_ids,
			)
		);
		return array(
			'return_id' => $return_id,
			'credit_note_number' => $credit_note,
			'amount' => wc_format_decimal( $total, 2 ),
			'refund_method' => $refund_method,
			'journal_entry_id' => $accounting_warning ? 0 : $journal_id,
			'accounting_warning' => $accounting_warning,
			'cost_warning' => $cost_warning,
		);
	}

	/**
	 * Handle authenticated POS return requests.
	 */
	public static function ajax_record_return() {
		check_ajax_referer( 'gshoping_pos_lookup', 'nonce' );
		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$items_raw = isset( $_POST['items'] ) ? sanitize_text_field( wp_unslash( $_POST['items'] ) ) : '';
		$items = json_decode( $items_raw, true );
		$method = isset( $_POST['refund_method'] ) ? sanitize_key( wp_unslash( $_POST['refund_method'] ) ) : '';
		$key = isset( $_POST['request_key'] ) ? sanitize_text_field( wp_unslash( $_POST['request_key'] ) ) : '';
		$result = self::record_return( $order_id, $items, $method, $key );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error(
				array(
					'message' => $result->get_error_message(),
					'code' => $result->get_error_code(),
				),
				400
			);
		}
		wp_send_json_success( $result );
	}

	/**
	 * Render the cashier return entry page.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'gshoping_use_pos' ) ) {
			wp_die( esc_html__( 'You do not have permission to record POS returns.', 'gshoping' ) );
		}
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'POS Returns & Credit Notes', 'gshoping' ); ?></h1>
			<p><?php echo esc_html__( 'Use the original POS order number and order line item ID. A return restores stock and creates a numbered credit note. Cash must be physically paid by the cashier; store credit is recorded only and is not a cash refund.', 'gshoping' ); ?></p>
			<table class="form-table"><tbody>
				<tr><th><label for="gshoping-return-order"><?php echo esc_html__( 'POS order ID', 'gshoping' ); ?></label></th><td><input id="gshoping-return-order" type="number" min="1"></td></tr>
				<tr><th><label for="gshoping-return-item"><?php echo esc_html__( 'Order line item ID', 'gshoping' ); ?></label></th><td><input id="gshoping-return-item" type="number" min="1"></td></tr>
				<tr><th><label for="gshoping-return-quantity"><?php echo esc_html__( 'Return quantity', 'gshoping' ); ?></label></th><td><input id="gshoping-return-quantity" type="number" min="0.000001" step="0.001"></td></tr>
				<tr><th><label for="gshoping-return-method"><?php echo esc_html__( 'Refund method', 'gshoping' ); ?></label></th><td><select id="gshoping-return-method"><option value="cash"><?php echo esc_html__( 'Cash (manual payout)', 'gshoping' ); ?></option><option value="store_credit"><?php echo esc_html__( 'Store credit note', 'gshoping' ); ?></option></select></td></tr>
			</tbody></table>
			<p><button type="button" class="button button-primary" id="gshoping-record-return"><?php echo esc_html__( 'Record return', 'gshoping' ); ?></button></p>
			<div id="gshoping-return-result" role="status" aria-live="polite"></div>
		</div>
		<script>
		(function(){
			const button=document.getElementById('gshoping-record-return');
			const result=document.getElementById('gshoping-return-result');
			button.addEventListener('click',async()=>{
				button.disabled=true;result.textContent='';
				const body=new URLSearchParams({
					action:'gshoping_pos_record_return',
					nonce:<?php echo wp_json_encode( wp_create_nonce( 'gshoping_pos_lookup' ) ); ?>,
					order_id:document.getElementById('gshoping-return-order').value,
					items:JSON.stringify([{order_item_id:document.getElementById('gshoping-return-item').value,quantity:document.getElementById('gshoping-return-quantity').value}]),
					refund_method:document.getElementById('gshoping-return-method').value,
					request_key:window.crypto&&crypto.randomUUID?crypto.randomUUID():String(Date.now())+'-'+Math.random().toString(16).slice(2)
				});
				try{
					const response=await fetch(<?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/x-www-form-urlencoded'},body});
					const payload=await response.json();
					if(!response.ok||!payload.success)throw new Error(payload.data&&payload.data.message?payload.data.message:'Return failed.');
					result.textContent='Credit note '+payload.data.credit_note_number+' · Amount '+payload.data.amount+' · '+payload.data.refund_method;
				}catch(error){result.textContent=error.message}
				finally{button.disabled=false}
			});
		})();
		</script>
		<?php
	}
}
