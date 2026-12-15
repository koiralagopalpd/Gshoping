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
		if ( empty( $items ) ) {
			return;
		}
		$result = self::record_return( $order, $items, 'refund', $refund_id );
		self::add_order_note( $order, $result, 'refund' );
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
		if ( is_wp_error( $items ) ) {
			self::add_order_note( $order, $items, 'cancellation' );
			return;
		}
		if ( empty( $items ) ) {
			return;
		}
		$result = self::record_return( $order, $items, 'cancel', $order->get_id() );
		self::add_order_note( $order, $result, 'cancellation' );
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
		$sales = $wpdb->get_results( $wpdb->prepare( 'SELECT product_id, variation_id, SUM(quantity) AS quantity FROM %i WHERE reference_type = %s AND reference_id = %d AND movement_type = %s GROUP BY product_id, variation_id', $movement_table, 'wc_order', $order_id, 'sale' ), ARRAY_A );
		$returns = $wpdb->get_results( $wpdb->prepare( 'SELECT product_id, variation_id, SUM(quantity) AS quantity FROM %i WHERE reference_type = %s AND reference_id = %d AND movement_type = %s GROUP BY product_id, variation_id', $movement_table, 'wc_return', $order_id, 'sale_return' ), ARRAY_A );
		$sold = array();
		$returned = array();
		foreach ( $sales as $line ) {
			$sold[ $line['product_id'] . ':' . $line['variation_id'] ] = (float) $line['quantity'];
		}
		foreach ( $returns as $line ) {
			$returned[ $line['product_id'] . ':' . $line['variation_id'] ] = (float) $line['quantity'];
		}
		foreach ( $normalized as $key => $line ) {
			$available = ( isset( $sold[ $key ] ) ? $sold[ $key ] : 0 ) - ( isset( $returned[ $key ] ) ? $returned[ $key ] : 0 );
			if ( $line['quantity'] > $available + 0.0000005 ) {
				$wpdb->query( 'ROLLBACK' );
				/* translators: 1: Product ID, 2: Requested return quantity, 3: Sold quantity, 4: Previously returned quantity. */
				$error_template = __( 'Return quantity exceeds the unreturned sold quantity for product %1$d (requested: %2$s; sold: %3$s; already returned: %4$s). No stock was changed.', 'gshoping' );
				$error_message = sprintf( $error_template, $line['product_id'], $line['quantity'], isset( $sold[ $key ] ) ? $sold[ $key ] : '0', isset( $returned[ $key ] ) ? $returned[ $key ] : '0' );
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
					'INSERT IGNORE INTO %i (branch_id, product_id, variation_id, quantity, updated_at) VALUES (%d, %d, %d, 0, %s)',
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
			$locked = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT quantity FROM %i WHERE branch_id = %d AND product_id = %d AND variation_id = %d FOR UPDATE',
					$balance_table,
					$branch_id,
					$line['product_id'],
					$line['variation_id']
				)
			);
			if ( null === $locked ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'gshoping_return_lock_failed', __( 'Could not lock returned stock balance.', 'gshoping' ) );
			}
			$quantity = wc_format_decimal( $line['quantity'], 6 );
			$updated = $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET quantity = quantity + %s, updated_at = %s WHERE branch_id = %d AND product_id = %d AND variation_id = %d',
					$balance_table,
					$quantity,
					$now,
					$branch_id,
					$line['product_id'],
					$line['variation_id']
				)
			);
			if ( false === $updated ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'gshoping_return_update_failed', __( 'Could not update returned stock balance.', 'gshoping' ) );
			}
			$inserted = $wpdb->insert(
				$movement_table,
				array(
					'branch_id'      => $branch_id,
					'product_id'     => $line['product_id'],
					'variation_id'   => $line['variation_id'],
					'movement_type'  => 'sale_return',
					'quantity'       => $quantity,
					'reference_type' => 'wc_return',
					'reference_id'   => $order_id,
					'note'           => ucfirst( $kind ) . ' #' . absint( $event_id ),
					'created_by'     => 0,
					'created_at'     => $now,
				),
				array( '%d', '%d', '%d', '%s', '%f', '%s', '%d', '%s', '%d', '%s' )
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
