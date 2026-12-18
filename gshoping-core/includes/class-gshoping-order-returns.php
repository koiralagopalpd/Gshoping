<?php
/**
 * WooCommerce refund and cancellation stock ledger integration.
 *
 * @package Gshoping
 */

defined( 'ABSPATH' ) || exit;

/**
 * Restores stock only against a verified original Gshoping order sale.
 */
final class Gshoping_Order_Returns {
	/**
	 * Register lifecycle hooks after WooCommerce is loaded.
	 */
	public static function init() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'handle_refund' ), 20, 2 );
		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'handle_cancel' ), 20, 1 );
	}

	/**
	 * Restore the product quantities on a WooCommerce refund.
	 *
	 * @param int $order_id  Parent order.
	 * @param int $refund_id Refund record.
	 */
	public static function handle_refund( $order_id, $refund_id ) {
		$order  = wc_get_order( absint( $order_id ) );
		$refund = wc_get_order( absint( $refund_id ) );
		if ( ! $order instanceof WC_Order || ! $refund instanceof WC_Order_Refund || (int) $refund->get_parent_id() !== $order->get_id() ) {
			return;
		}

		$items = array();
		foreach ( $refund->get_items( 'line_item' ) as $item ) {
			$quantity = abs( (float) $item->get_quantity() );
			if ( $quantity > 0 ) {
				$items[] = array(
					'product_id'   => (int) $item->get_product_id(),
					'variation_id' => (int) $item->get_variation_id(),
					'quantity'     => wc_format_decimal( $quantity, 6 ),
				);
			}
		}

		$stock_return_succeeded = false;
		if ( ! empty( $items ) ) {
			$result = self::record_return( $order, $items, 'refund', $refund_id );
			self::add_order_note( $order, $result, 'refund' );
			$stock_return_succeeded = ! is_wp_error( $result ) || 'gshoping_duplicate_return' === $result->get_error_code();
		}

		// Financial refunds must reverse revenue even when no stock lines exist
		// or the independent stock-return ledger needs manual review.
		$revenue_journal = Gshoping_Accounting::post_woocommerce_return_revenue( $order->get_id(), 'refund', $refund_id );
		if ( is_wp_error( $revenue_journal ) ) {
			/* translators: %s: refund revenue reversal error. */
			$order->add_order_note( sprintf( __( 'Gshoping refund revenue reversal needs review: %s', 'gshoping' ), $revenue_journal->get_error_message() ) );
		}

		if ( $stock_return_succeeded && ! empty( $items ) ) {
			$cost_journal = Gshoping_Accounting::post_woocommerce_return_cogs( $order->get_id(), 'refund', $refund_id );
			if ( is_wp_error( $cost_journal ) ) {
				/* translators: %s: refund accounting posting error. */
				$order->add_order_note( sprintf( __( 'Gshoping refund COGS reversal needs review: %s', 'gshoping' ), $cost_journal->get_error_message() ) );
			}
		}
	}
	/**
	 * Restore the unreturned balance of an order when it is cancelled.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function handle_cancel( $order_id ) {
		$order = wc_get_order( absint( $order_id ) );
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$items = self::get_remaining_sold_items( $order->get_id() );
		$stock_return_succeeded = false;
		if ( is_wp_error( $items ) ) {
			self::add_order_note( $order, $items, 'cancellation' );
		} elseif ( ! empty( $items ) ) {
			$result = self::record_return( $order, $items, 'cancel', $order->get_id() );
			self::add_order_note( $order, $result, 'cancellation' );
			$stock_return_succeeded = ! is_wp_error( $result ) || 'gshoping_duplicate_return' === $result->get_error_code();
		}

		// Cancellation revenue is independent of whether any stock remains to return.
		$revenue_journal = Gshoping_Accounting::post_woocommerce_return_revenue( $order->get_id(), 'cancellation', $order->get_id() );
		if ( is_wp_error( $revenue_journal ) ) {
			/* translators: %s: cancellation revenue reversal error. */
			$order->add_order_note( sprintf( __( 'Gshoping cancellation revenue reversal needs review: %s', 'gshoping' ), $revenue_journal->get_error_message() ) );
		}

		if ( $stock_return_succeeded && ! empty( $items ) ) {
			$cost_journal = Gshoping_Accounting::post_woocommerce_return_cogs( $order->get_id(), 'cancellation', $order->get_id() );
			if ( is_wp_error( $cost_journal ) ) {
				/* translators: %s: cancellation COGS reversal error. */
				$order->add_order_note( sprintf( __( 'Gshoping cancellation COGS reversal needs review: %s', 'gshoping' ), $cost_journal->get_error_message() ) );
			}
		}
	}
	/**
	 * Compute original sold quantities minus previously returned quantities.
	 *
	 * @param int $order_id Order ID.
	 * @return array|WP_Error
	 */
	private static function get_remaining_sold_items( $order_id ) {
		global $wpdb;
		$batch_table = $wpdb->prefix . 'gshoping_stock_batches';
		$movement_table = $wpdb->prefix . 'gshoping_stock_movements';
		$original = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE batch_key = %s', $batch_table, 'wc-order-' . absint( $order_id ) ) );
		if ( ! $original ) {
			return new WP_Error( 'gshoping_original_sale_missing', __( 'Original Gshoping sale is missing; cancellation did not change stock.', 'gshoping' ) );
		}
		$sales = $wpdb->get_results( $wpdb->prepare( 'SELECT product_id, variation_id, SUM(quantity) AS quantity FROM %i WHERE reference_type = %s AND reference_id = %d AND movement_type = %s GROUP BY product_id, variation_id', $movement_table, 'wc_order', $order_id, 'sale' ), ARRAY_A );
		$returns = $wpdb->get_results( $wpdb->prepare( 'SELECT product_id, variation_id, SUM(quantity) AS quantity FROM %i WHERE reference_type = %s AND reference_id = %d AND movement_type = %s GROUP BY product_id, variation_id', $movement_table, 'wc_return', $order_id, 'sale_return' ), ARRAY_A );
		$returned = array();
		foreach ( $returns as $line ) {
			$returned[ $line['product_id'] . ':' . $line['variation_id'] ] = (float) $line['quantity'];
		}
		$items = array();
		foreach ( $sales as $line ) {
			$key = $line['product_id'] . ':' . $line['variation_id'];
			$remaining = (float) $line['quantity'] - ( isset( $returned[ $key ] ) ? $returned[ $key ] : 0 );
			if ( $remaining > 0.0000005 ) {
				$items[] = array(
					'product_id' => (int) $line['product_id'],
					'variation_id' => (int) $line['variation_id'],
					'quantity' => wc_format_decimal( $remaining, 6 ),
				);
			}
		}
		return $items;
	}

	/**
	 * Atomically record a refund/cancellation return, serialized by original sale.
	 *
	 * @param WC_Order $order Parent order.
	 * @param array    $items Product quantities.
	 * @param string   $kind Event kind.
	 * @param int      $event_id Refund ID or order ID.
	 * @return array|WP_Error
	 */
	private static function record_return( $order, $items, $kind, $event_id ) {
		global $wpdb;
		$order_id = $order->get_id();
		$batch_table = $wpdb->prefix . 'gshoping_stock_batches';
		$movement_table = $wpdb->prefix . 'gshoping_stock_movements';
		$balance_table = $wpdb->prefix . 'gshoping_stock_balances';
		$branch_table = $wpdb->prefix . 'gshoping_branches';
		$event_key = 'wc-' . $kind . '-' . absint( $event_id );
		$normalized = array();
		foreach ( $items as $item ) {
			$product_id = isset( $item['product_id'] ) ? absint( $item['product_id'] ) : 0;
			$variation_id = isset( $item['variation_id'] ) ? absint( $item['variation_id'] ) : 0;
			$quantity = isset( $item['quantity'] ) ? wc_format_decimal( $item['quantity'], 6 ) : '';
			if ( ! $product_id || ! is_numeric( $quantity ) || (float) $quantity <= 0 ) {
				return new WP_Error( 'gshoping_invalid_return_item', __( 'A returned line has an invalid product or quantity.', 'gshoping' ) );
			}
			$key = $product_id . ':' . $variation_id;
			if ( ! isset( $normalized[ $key ] ) ) {
				$normalized[ $key ] = array(
					'product_id'   => $product_id,
					'variation_id' => $variation_id,
					'quantity'     => 0.0,
				);
			}
			$normalized[ $key ]['quantity'] += (float) $quantity;
		}
		ksort( $normalized, SORT_STRING );
		if ( empty( $normalized ) ) {
			return new WP_Error( 'gshoping_empty_return', __( 'No valid quantities were supplied for this return.', 'gshoping' ) );
		}
		$branch_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE code = %s AND is_active = 1 LIMIT 1', $branch_table, 'MAIN' ) );
		if ( ! $branch_id ) {
			return new WP_Error( 'gshoping_return_branch_missing', __( 'Active Main Store is missing; stock was not changed.', 'gshoping' ) );
		}
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return new WP_Error( 'gshoping_return_transaction_failed', __( 'Could not start the stock return transaction.', 'gshoping' ) );
		}
		$original = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE batch_key = %s FOR UPDATE', $batch_table, 'wc-order-' . $order_id ) );
		if ( ! $original ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_original_sale_missing', __( 'Original Gshoping sale is missing; stock was not changed.', 'gshoping' ) );
		}
		$exists = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE batch_key = %s', $batch_table, $event_key ) );
		if ( $exists ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_duplicate_return', __( 'This refund or cancellation was already recorded.', 'gshoping' ) );
		}
		$sales = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT product_id, variation_id, SUM(quantity) AS quantity, SUM(total_cost) AS total_cost,
					SUM(CASE WHEN cost_status = %s THEN 0 ELSE 1 END) AS unknown_cost_rows
				FROM %i WHERE reference_type = %s AND reference_id = %d AND movement_type = %s
				GROUP BY product_id, variation_id',
				'known',
				$movement_table,
				'wc_order',
				$order_id,
				'sale'
			),
			ARRAY_A
		);
		$returns = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT product_id, variation_id, SUM(quantity) AS quantity, SUM(total_cost) AS total_cost,
					SUM(CASE WHEN cost_status = %s THEN 0 ELSE 1 END) AS unknown_cost_rows
				FROM %i WHERE reference_type = %s AND reference_id = %d AND movement_type = %s
				GROUP BY product_id, variation_id',
				'known',
				$movement_table,
				'wc_return',
				$order_id,
				'sale_return'
			),
			ARRAY_A
		);
		$sold = array();
		$returned = array();
		foreach ( $sales as $sale_line ) {
			$key = $sale_line['product_id'] . ':' . $sale_line['variation_id'];
			$sold[ $key ] = array(
				'quantity'    => (float) $sale_line['quantity'],
				'total_cost'  => (float) $sale_line['total_cost'],
				'cost_known'  => 0 === (int) $sale_line['unknown_cost_rows'],
			);
		}
		foreach ( $returns as $return_line ) {
			$key = $return_line['product_id'] . ':' . $return_line['variation_id'];
			$returned[ $key ] = array(
				'quantity'   => (float) $return_line['quantity'],
				'total_cost' => (float) $return_line['total_cost'],
				'cost_known' => 0 === (int) $return_line['unknown_cost_rows'],
			);
		}
		foreach ( $normalized as $key => $line ) {
			$sold_quantity = isset( $sold[ $key ] ) ? $sold[ $key ]['quantity'] : 0.0;
			$returned_quantity = isset( $returned[ $key ] ) ? $returned[ $key ]['quantity'] : 0.0;
			$available = $sold_quantity - $returned_quantity;
			if ( $line['quantity'] > $available + 0.0000005 ) {
				$wpdb->query( 'ROLLBACK' );
				/* translators: 1: Product ID, 2: Requested return quantity, 3: Sold quantity, 4: Previously returned quantity. */
				$error_template = __( 'Return quantity exceeds the unreturned sold quantity for product %1$d (requested: %2$s; sold: %3$s; already returned: %4$s). No stock was changed.', 'gshoping' );
				$error_message = sprintf( $error_template, $line['product_id'], $line['quantity'], $sold_quantity, $returned_quantity );
				return new WP_Error( 'gshoping_return_exceeds_sold', $error_message );
			}
		}
		$suppress = $wpdb->suppress_errors( true );
		$claimed = $wpdb->insert(
			$batch_table,
			array(
				'batch_key'      => $event_key,
				'reference_type' => 'wc_return',
				'reference_id'  => $order_id,
				'created_at'    => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%d', '%s' )
		);
		$wpdb->suppress_errors( $suppress );
		if ( false === $claimed ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_duplicate_return', __( 'This return event has already been claimed.', 'gshoping' ) );
		}
		$now = current_time( 'mysql', true );
		$movement_ids = array();
		foreach ( $normalized as $line ) {
			$created = $wpdb->query(
				$wpdb->prepare(
					'INSERT IGNORE INTO %i (branch_id, product_id, variation_id, quantity, inventory_value, cost_complete, updated_at) VALUES (%d, %d, %d, 0, 0.00, 1, %s)',
					$balance_table,
					$branch_id,
					$line['product_id'],
					$line['variation_id'],
					$now
				)
			);
			if ( false === $created ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'gshoping_return_balance_failed', __( 'Could not initialize returned stock balance.', 'gshoping' ) );
			}
			$locked = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT quantity, inventory_value, cost_complete FROM %i WHERE branch_id = %d AND product_id = %d AND variation_id = %d FOR UPDATE',
					$balance_table,
					$branch_id,
					$line['product_id'],
					$line['variation_id']
				)
			);
			if ( ! $locked ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'gshoping_return_lock_failed', __( 'Could not lock returned stock balance.', 'gshoping' ) );
			}
			$sale_key = $line['product_id'] . ':' . $line['variation_id'];
			$sale_line = isset( $sold[ $sale_key ] ) ? $sold[ $sale_key ] : array(
				'quantity'   => 0.0,
				'total_cost' => 0.0,
				'cost_known' => false,
			);
			$previous_return = isset( $returned[ $sale_key ] ) ? $returned[ $sale_key ] : array(
				'quantity'   => 0.0,
				'total_cost' => 0.0,
				'cost_known' => true,
			);
			$unit_cost = 0.0;
			$total_cost = 0.0;
			$cost_status = 'unknown';
			if ( $sale_line['cost_known'] && $previous_return['cost_known'] && $sale_line['quantity'] > 0 ) {
				$remaining_quantity = $sale_line['quantity'] - $previous_return['quantity'];
				$unit_cost = $sale_line['total_cost'] / $sale_line['quantity'];
				$total_cost = abs( (float) $line['quantity'] - $remaining_quantity ) <= 0.0000005
					? round( $sale_line['total_cost'] - $previous_return['total_cost'], 2 )
					: round( $sale_line['total_cost'] * ( (float) $line['quantity'] / $sale_line['quantity'] ), 2 );
				$total_cost = max( 0, $total_cost );
				$cost_status = 'known';
			}
			$current_quantity = (float) $locked->quantity;
			$current_value = (float) $locked->inventory_value;
			$cost_complete = (int) $locked->cost_complete;
			if ( $current_quantity <= 0.0000005 ) {
				$current_value = 0.0;
				$cost_complete = 1;
			}
			$quantity = wc_format_decimal( $line['quantity'], 6 );
			$new_quantity = $current_quantity + (float) $quantity;
			$new_value = round( $current_value + $total_cost, 2 );
			$new_cost_complete = $cost_complete && 'known' === $cost_status ? 1 : 0;
			$updated = $wpdb->update(
				$balance_table,
				array(
					'quantity'        => wc_format_decimal( $new_quantity, 6 ),
					'inventory_value' => wc_format_decimal( $new_value, 2 ),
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
				return new WP_Error( 'gshoping_return_update_failed', __( 'Could not update returned stock quantity and value.', 'gshoping' ) );
			}
			$inserted = $wpdb->insert(
				$movement_table,
				array(
					'branch_id'      => $branch_id,
					'product_id'     => $line['product_id'],
					'variation_id'   => $line['variation_id'],
					'movement_type'  => 'sale_return',
					'quantity'       => $quantity,
					'unit_cost'      => wc_format_decimal( $unit_cost, 6 ),
					'total_cost'     => wc_format_decimal( $total_cost, 2 ),
					'cost_status'    => $cost_status,
					'reference_type' => 'wc_return',
					'reference_id'   => $order_id,
					'note'           => ucfirst( $kind ) . ' #' . absint( $event_id ),
					'created_by'     => 0,
					'created_at'     => $now,
				),
				array( '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%s' )
			);
			if ( false === $inserted || ! $wpdb->insert_id ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'gshoping_return_movement_failed', __( 'Could not save all returned stock movements.', 'gshoping' ) );
			}
			$movement_ids[] = (int) $wpdb->insert_id;
		}
		if ( false === $wpdb->query( 'COMMIT' ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_return_commit_failed', __( 'Could not commit all returned stock.', 'gshoping' ) );
		}
		foreach ( $movement_ids as $movement_id ) {
			Gshoping_Audit::record(
				'stock_movement_recorded',
				'stock_movement',
				$movement_id,
				array(
					'movement_type'  => 'sale_return',
					'reference_type' => 'wc_return',
					'reference_id'   => $order_id,
				)
			);
		}
		return $movement_ids;
	}

	/**
	 * Add an order note for operational visibility.
	 *
	 * @param WC_Order       $order  Order.
	 * @param array|WP_Error $result Return result.
	 * @param string         $kind   Event type.
	 */
	private static function add_order_note( $order, $result, $kind ) {
		if ( is_wp_error( $result ) ) {
			if ( 'gshoping_duplicate_return' === $result->get_error_code() ) {
				return;
			}
			/* translators: 1: return event type; 2: error message. */
			$order->add_order_note( sprintf( __( 'Gshoping %1$s stock return failed; review inventory before fulfilment. Error: %2$s', 'gshoping' ), $kind, $result->get_error_message() ) );
			Gshoping_Audit::record(
				'woocommerce_stock_return_failed',
				'order',
				$order->get_id(),
				array(
					'kind'       => sanitize_key( $kind ),
					'error_code' => sanitize_key( $result->get_error_code() ),
				)
			);
			return;
		}
		/* translators: %s: return event type. */
		$order->add_order_note( sprintf( __( 'Gshoping stock ledger updated for this %s.', 'gshoping' ), $kind ) );
	}
}
