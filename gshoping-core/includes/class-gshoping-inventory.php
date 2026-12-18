<?php
/**
 * Append-only inventory ledger and atomic stock balances.
 *
 * @package Gshoping
 */

defined( 'ABSPATH' ) || exit;

/**
 * Records stock movements and maintains a transactionally locked balance.
 */
final class Gshoping_Inventory {
	/**
	 * Register a daily low-stock email digest.
	 */
	public static function init() {
		add_action( 'gshoping_daily_low_stock_digest', array( __CLASS__, 'send_low_stock_digest' ) );
		if ( ! wp_next_scheduled( 'gshoping_daily_low_stock_digest' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'gshoping_daily_low_stock_digest' );
		}
	}

	/**
	 * Email newly detected low-stock items once per unchanged alert set.
	 *
	 * A recovered stock position clears the alert fingerprint so a later
	 * shortage can generate a fresh notification.
	 */
	public static function send_low_stock_digest() {
		$items = self::get_low_stock_items( 500, 0 );
		$fingerprint_option = 'gshoping_low_stock_alert_fingerprint';
		if ( empty( $items ) ) {
			delete_option( $fingerprint_option );
			return false;
		}

		$alert_rows = array();
		$lines = array();
		foreach ( $items as $item ) {
			$key = (int) $item->branch_id . ':' . (int) $item->product_id . ':' . (int) $item->variation_id;
			$alert_rows[] = $key;
			/* translators: 1: Product name, 2: store ID, 3: current quantity, 4: low-stock threshold. */
			$lines[] = sprintf(
				'%1$s — %2$s: %3$s (threshold %4$s)',
				(string) $item->product_name,
				(string) $item->branch_id,
				(string) $item->quantity,
				(string) $item->threshold
			);
		}
		sort( $alert_rows, SORT_STRING );
		$fingerprint = hash( 'sha256', implode( '|', $alert_rows ) );
		if ( get_option( $fingerprint_option, '' ) === $fingerprint ) {
			return false;
		}

		$recipient = sanitize_email( get_option( 'woocommerce_notify_low_stock_recipient', get_option( 'admin_email' ) ) );
		if ( ! $recipient || ! is_email( $recipient ) ) {
			return false;
		}
		/* translators: %s: Site name. */
		$subject_template = __( '[%s] Low-stock inventory alert', 'gshoping' );
		$subject = sprintf(
			$subject_template,
			wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES )
		);
		$message = __( "The following products are at or below their low-stock threshold:\n\n", 'gshoping' )
			. implode( "\n", $lines )
			. "\n\n"
			. __( 'Review the Gshoping Inventory page and arrange replenishment where needed.', 'gshoping' );
		if ( ! wp_mail( $recipient, $subject, $message ) ) {
			return false;
		}
		update_option( $fingerprint_option, $fingerprint, false );
		Gshoping_Audit::record(
			'low_stock_digest_sent',
			'inventory_alert',
			0,
			array(
				'item_count'           => count( $items ),
				'recipient_configured' => true,
			)
		);
		return true;
	}
	/**
	 * Movement types that increase stock.
	 *
	 * @var array
	 */
	private const INBOUND_TYPES = array( 'opening', 'purchase', 'sale_return', 'adjustment_in', 'transfer_in' );

	/**
	 * Movement types that decrease stock.
	 *
	 * @var array
	 */
	private const OUTBOUND_TYPES = array( 'sale', 'purchase_return', 'adjustment_out', 'damaged', 'expired', 'transfer_out' );

	/**
	 * Record an immutable stock movement and update its balance atomically.
	 *
	 * This entry point is restricted to manual inventory adjustments. Sales,
	 * returns, purchases and transfers must use their source workflows so their
	 * business records, permissions and idempotency checks cannot be bypassed.
	 *
	 * @param array $args Movement details.
	 * @return int|WP_Error New movement ID or a validation/database error.
	 */
	public static function record_movement( $args ) {
		$args = wp_parse_args( $args, array( 'movement_type' => '' ) );
		$manual_types = array( 'opening', 'adjustment_in', 'adjustment_out', 'damaged', 'expired' );
		if ( ! in_array( sanitize_key( $args['movement_type'] ), $manual_types, true ) ) {
			return new WP_Error(
				'gshoping_movement_requires_source_workflow',
				__( 'Sales, returns, purchases and transfers must be recorded through their dedicated business workflow.', 'gshoping' )
			);
		}
		return self::record_movement_internal( $args, false );
	}

	/**
	 * Restore stock only for an unfinalized POS order whose sale batch exists.
	 *
	 * @param int    $order_id POS order ID.
	 * @param int    $branch_id Store branch.
	 * @param int    $product_id Product ID.
	 * @param int    $variation_id Variation ID.
	 * @param string $quantity Quantity to restore.
	 * @return int|WP_Error Movement ID or error.
	 */
	public static function record_pos_recovery_movement( $order_id, $branch_id, $product_id, $variation_id, $quantity ) {
		global $wpdb;
		$order_id = absint( $order_id );
		if ( ! current_user_can( 'gshoping_use_pos' ) ) {
			return new WP_Error( 'gshoping_forbidden_movement', __( 'You are not allowed to recover POS stock.', 'gshoping' ) );
		}
		$order = $order_id ? wc_get_order( $order_id ) : false;
		if ( ! $order instanceof WC_Order || 'gshoping_pos' !== $order->get_created_via() || 'yes' !== $order->get_meta( '_gshoping_pos_stock_recorded', true ) || in_array( $order->get_status(), array( 'processing', 'completed' ), true ) ) {
			return new WP_Error( 'gshoping_pos_recovery_order_invalid', __( 'Only stock-recorded, unfinalized POS orders can use automatic stock recovery.', 'gshoping' ) );
		}
		$quantity = wc_format_decimal( $quantity, 6 );
		$branch_id = absint( $branch_id );
		$product_id = absint( $product_id );
		$variation_id = absint( $variation_id );
		if ( ! $branch_id || ! $product_id || ! is_numeric( $quantity ) || (float) $quantity <= 0 ) {
			return new WP_Error( 'gshoping_pos_recovery_invalid', __( 'POS stock recovery details are invalid.', 'gshoping' ) );
		}
		$batch_table = $wpdb->prefix . 'gshoping_stock_batches';
		$movement_table = $wpdb->prefix . 'gshoping_stock_movements';
		$batch_exists = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT batch_key FROM %i WHERE batch_key = %s',
				$batch_table,
				'pos-order-' . $order_id
			)
		);
		if ( ! $batch_exists ) {
			return new WP_Error( 'gshoping_pos_recovery_batch_missing', __( 'The original POS stock batch is missing; automatic recovery was not attempted.', 'gshoping' ) );
		}
		$lock_name = 'gshoping_posrec_' . substr( md5( (string) $order_id ), 0, 32 );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock_name ) ) ) {
			return new WP_Error( 'gshoping_pos_recovery_busy', __( 'This POS sale is already being recovered. Try again.', 'gshoping' ) );
		}
		try {
			$sold = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT COALESCE(SUM(quantity), 0) AS quantity,
						COALESCE(SUM(total_cost), 0) AS total_cost,
						SUM(CASE WHEN cost_status = %s THEN 0 ELSE 1 END) AS unknown_cost_rows
					FROM %i
					WHERE reference_type = %s AND reference_id = %d AND branch_id = %d
						AND product_id = %d AND variation_id = %d AND movement_type = %s',
					'known',
					$movement_table,
					'pos_order',
					$order_id,
					$branch_id,
					$product_id,
					$variation_id,
					'sale'
				)
			);
			$sold_quantity = $sold ? (float) $sold->quantity : 0.0;
			$recovery_unit_cost = $sold && 0 === (int) $sold->unknown_cost_rows && $sold_quantity > 0
				? wc_format_decimal( (float) $sold->total_cost / $sold_quantity, 6 )
				: '';
			$recovered_quantity = (float) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COALESCE(SUM(quantity), 0) FROM %i
					WHERE reference_type = %s AND reference_id = %d AND branch_id = %d
						AND product_id = %d AND variation_id = %d AND movement_type = %s',
					$movement_table,
					'pos_recovery',
					$order_id,
					$branch_id,
					$product_id,
					$variation_id,
					'sale_return'
				)
			);
			if ( $sold_quantity <= 0 || (float) $quantity > $sold_quantity - $recovered_quantity + 0.0000005 ) {
				return new WP_Error( 'gshoping_pos_recovery_exceeds_sale', __( 'POS recovery cannot exceed the quantity deducted by the original sale.', 'gshoping' ) );
			}
			return self::record_movement_internal(
				array(
					'branch_id' => $branch_id,
					'product_id' => $product_id,
					'variation_id' => $variation_id,
					'movement_type' => 'sale_return',
					'quantity' => $quantity,
					'unit_cost' => $recovery_unit_cost,
					'reference_type' => 'pos_recovery',
					'reference_id' => $order_id,
					'note' => __( 'Automatic stock recovery after POS order status failure.', 'gshoping' ),
				),
				true
			);
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
		}
	}

	/**
	 * Apply a movement after the public entry point validates its source.
	 *
	 * @param array $args Movement details.
	 * @param bool  $pos_recovery Whether this is a validated POS recovery.
	 * @return int|WP_Error New movement ID or a validation/database error.
	 */
	private static function record_movement_internal( $args, $pos_recovery = false ) {
		global $wpdb;
		$args = wp_parse_args(
			$args,
			array(
				'branch_id'     => 0,
				'product_id'    => 0,
				'variation_id'  => 0,
				'movement_type' => '',
				'quantity'      => '',
				'unit_cost'     => '',
				'reference_type' => '',
				'reference_id'  => 0,
				'note'          => '',
			)
		);
		$branch_id      = absint( $args['branch_id'] );
		$product_id     = absint( $args['product_id'] );
		$variation_id   = absint( $args['variation_id'] );
		$movement_type  = sanitize_key( $args['movement_type'] );
		$quantity       = wc_format_decimal( $args['quantity'], 6 );
		$reference_type = sanitize_key( $args['reference_type'] );
		$reference_id   = absint( $args['reference_id'] );
		$note            = sanitize_textarea_field( $args['note'] );
		if ( ! $branch_id || ! $product_id || ! is_numeric( $quantity ) || (float) $quantity <= 0 ) {
			return new WP_Error( 'gshoping_invalid_movement', __( 'A branch, product and positive quantity are required.', 'gshoping' ) );
		}
		$manual_types = array( 'opening', 'adjustment_in', 'adjustment_out', 'damaged', 'expired' );
		if ( ! $pos_recovery && ! in_array( $movement_type, $manual_types, true ) ) {
			return new WP_Error( 'gshoping_movement_requires_source_workflow', __( 'Sales, returns, purchases and transfers must be recorded through their dedicated business workflow.', 'gshoping' ) );
		}
		if ( $pos_recovery && ( 'sale_return' !== $movement_type || 'pos_recovery' !== $reference_type || ! $reference_id ) ) {
			return new WP_Error( 'gshoping_pos_recovery_invalid', __( 'POS recovery must reference its original POS order.', 'gshoping' ) );
		}
		$is_inbound  = in_array( $movement_type, self::INBOUND_TYPES, true );
		$is_outbound = in_array( $movement_type, self::OUTBOUND_TYPES, true );
		if ( in_array( $movement_type, array( 'opening', 'adjustment_in', 'adjustment_out', 'damaged', 'expired' ), true ) && '' === trim( $note ) ) {
			return new WP_Error( 'gshoping_movement_reason_required', __( 'A reason is required for opening stock, adjustments, damage and expiry movements.', 'gshoping' ) );
		}
		$required_capability = $pos_recovery ? 'gshoping_use_pos' : 'gshoping_manage_inventory';
		if ( ! current_user_can( $required_capability ) ) {
			return new WP_Error( 'gshoping_forbidden_movement', __( 'You are not allowed to record this stock movement.', 'gshoping' ) );
		}
		$product = wc_get_product( $product_id );
		if ( ! $product || $product->is_type( 'variation' ) ) {
			return new WP_Error( 'gshoping_invalid_product', __( 'The selected product does not exist.', 'gshoping' ) );
		}
		$cost_product = $product;
		if ( $variation_id ) {
			$variation = wc_get_product( $variation_id );
			if ( ! $variation || ! $variation->is_type( 'variation' ) || (int) $variation->get_parent_id() !== $product_id ) {
				return new WP_Error( 'gshoping_invalid_variation', __( 'The selected variation does not belong to this product.', 'gshoping' ) );
			}
			$cost_product = $variation;
		}
		$unit_cost_input = wc_format_decimal( $args['unit_cost'], 6 );
		if ( '' === $unit_cost_input && ! $pos_recovery ) {
			$unit_cost_input = $cost_product->get_meta( '_gshoping_cost_price', true );
			if ( '' === $unit_cost_input && $variation_id ) {
				$unit_cost_input = $product->get_meta( '_gshoping_cost_price', true );
			}
		}
		$inbound_cost_known = is_numeric( $unit_cost_input ) && (float) $unit_cost_input >= 0;
		$branch_table  = $wpdb->prefix . 'gshoping_branches';
		$balance_table = $wpdb->prefix . 'gshoping_stock_balances';
		$movement_table = $wpdb->prefix . 'gshoping_stock_movements';
		$active_branch = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE id = %d AND is_active = 1',
				$branch_table,
				$branch_id
			)
		);
		if ( ! $active_branch ) {
			return new WP_Error( 'gshoping_inactive_branch', __( 'The selected store is missing or inactive.', 'gshoping' ) );
		}
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return new WP_Error( 'gshoping_transaction_failed', __( 'Could not start the stock transaction.', 'gshoping' ) );
		}
		$now = current_time( 'mysql', true );
		// A no-op upsert takes the duplicate row lock before SELECT FOR UPDATE,
		// serializing concurrent stock writers without a shared-lock upgrade deadlock.
		$created_balance = $wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (branch_id, product_id, variation_id, quantity, inventory_value, cost_complete, updated_at)
				VALUES (%d, %d, %d, 0, 0.00, 1, %s) ON DUPLICATE KEY UPDATE id = id',
				$balance_table,
				$branch_id,
				$product_id,
				$variation_id,
				$now
			)
		);
		if ( false === $created_balance ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_balance_create_failed', __( 'Could not initialize the stock balance.', 'gshoping' ) );
		}
		$current = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT quantity, inventory_value, cost_complete FROM %i
				WHERE branch_id = %d AND product_id = %d AND variation_id = %d FOR UPDATE',
				$balance_table,
				$branch_id,
				$product_id,
				$variation_id
			)
		);
		if ( ! $current ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_balance_lock_failed', __( 'Could not lock the stock balance.', 'gshoping' ) );
		}
		$current_quantity = (float) $current->quantity;
		$current_value = (float) $current->inventory_value;
		$cost_complete = (int) $current->cost_complete;
		if ( $current_quantity <= 0.0000005 ) {
			$current_value = 0.0;
			$cost_complete = 1;
		}
		$unit_cost = 0.0;
		$total_cost = 0.0;
		$cost_status = 'unknown';
		if ( $is_outbound ) {
			if ( $cost_complete && $current_quantity > 0 ) {
				$unit_cost = $current_value / $current_quantity;
				$total_cost = abs( $current_quantity - (float) $quantity ) <= 0.0000005 ? round( $current_value, 2 ) : round( $unit_cost * (float) $quantity, 2 );
				$total_cost = min( $current_value, $total_cost );
				$cost_status = 'known';
			}
			$new_quantity = $current_quantity - (float) $quantity;
			if ( $new_quantity < -0.0000005 ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'gshoping_insufficient_stock', __( 'There is not enough stock for this movement.', 'gshoping' ) );
			}
			$new_value = max( 0, round( $current_value - $total_cost, 2 ) );
			$new_cost_complete = $new_quantity <= 0.0000005 ? 1 : $cost_complete;
			if ( $new_quantity <= 0.0000005 ) {
				$new_value = 0.0;
			}
			$updated = $wpdb->update(
				$balance_table,
				array(
					'quantity'        => wc_format_decimal( max( 0, $new_quantity ), 6 ),
					'inventory_value' => wc_format_decimal( $new_value, 2 ),
					'cost_complete'   => $new_cost_complete,
					'updated_at'      => $now,
				),
				array(
					'branch_id'    => $branch_id,
					'product_id'   => $product_id,
					'variation_id' => $variation_id,
				),
				array( '%s', '%s', '%d', '%s' ),
				array( '%d', '%d', '%d' )
			);
		} else {
			$unit_cost = $inbound_cost_known ? (float) $unit_cost_input : 0.0;
			$total_cost = $inbound_cost_known ? round( $unit_cost * (float) $quantity, 2 ) : 0.0;
			$new_quantity = $current_quantity + (float) $quantity;
			$new_value = round( $current_value + $total_cost, 2 );
			$new_cost_complete = $inbound_cost_known && $cost_complete ? 1 : 0;
			$cost_status = $inbound_cost_known ? 'known' : 'unknown';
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
					'product_id'   => $product_id,
					'variation_id' => $variation_id,
				),
				array( '%s', '%s', '%d', '%s' ),
				array( '%d', '%d', '%d' )
			);
		}
		if ( false === $updated ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_balance_update_failed', __( 'Could not update the stock balance.', 'gshoping' ) );
		}
		$inserted = $wpdb->insert(
			$movement_table,
			array(
				'branch_id'     => $branch_id,
				'product_id'    => $product_id,
				'variation_id'  => $variation_id,
				'movement_type' => $movement_type,
				'quantity'      => $quantity,
				'unit_cost'     => wc_format_decimal( $unit_cost, 6 ),
				'total_cost'    => wc_format_decimal( $total_cost, 2 ),
				'cost_status'   => $cost_status,
				'reference_type' => $reference_type,
				'reference_id'  => $reference_id,
				'note'          => $note,
				'created_by'    => get_current_user_id(),
				'created_at'    => $now,
			),
			array( '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%s' )
		);
		if ( false === $inserted || ! $wpdb->insert_id ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_movement_insert_failed', __( 'Could not save the stock movement.', 'gshoping' ) );
		}
		$movement_id = (int) $wpdb->insert_id;
		if ( false === $wpdb->query( 'COMMIT' ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_transaction_commit_failed', __( 'Could not commit the stock movement.', 'gshoping' ) );
		}
		Gshoping_Audit::record(
			'stock_movement_recorded',
			'stock_movement',
			$movement_id,
			array(
				'branch_id'     => $branch_id,
				'product_id'    => $product_id,
				'variation_id'  => $variation_id,
				'movement_type' => $movement_type,
				'quantity'      => $quantity,
				'unit_cost'     => wc_format_decimal( $unit_cost, 6 ),
				'total_cost'    => wc_format_decimal( $total_cost, 2 ),
				'cost_status'   => $cost_status,
			)
		);
		return $movement_id;
	}

	/**
	 * Record a complete POS/order sale in one transaction, once per idempotency key.
	 *
	 * @param int    $branch_id Store branch.
	 * @param array  $items Line items containing product_id, optional variation_id and quantity.
	 * @param string $idempotency_key Stable unique key for the sale/order.
	 * @param string $reference_type Reference category.
	 * @param int    $reference_id External POS/order ID.
	 * @return array|WP_Error Movement IDs, or an error. Replays are rejected without changing stock.
	 */
	public static function record_sale_batch( $branch_id, $items, $idempotency_key, $reference_type = 'pos_sale', $reference_id = 0 ) {
		global $wpdb;

		$branch_id       = absint( $branch_id );
		$idempotency_key = sanitize_text_field( $idempotency_key );
		$reference_type  = sanitize_key( $reference_type );
		$reference_id    = absint( $reference_id );
		if ( ! $branch_id || ! is_array( $items ) || empty( $items ) || '' === $idempotency_key || strlen( $idempotency_key ) > 191 ) {
			return new WP_Error( 'gshoping_invalid_sale_batch', __( 'A store, sale items and a valid unique sale key are required.', 'gshoping' ) );
		}
		$woocommerce_order = false;
		$trusted_order_sale = false;
		if ( 'wc_order' === $reference_type && $reference_id > 0 ) {
			$woocommerce_order = wc_get_order( $reference_id );
			$trusted_order_sale = $woocommerce_order instanceof WC_Order
				&& in_array( $woocommerce_order->get_status(), array( 'processing', 'completed' ), true );
		}
		if ( ! current_user_can( 'gshoping_use_pos' ) && ! $trusted_order_sale ) {
			return new WP_Error( 'gshoping_forbidden_movement', __( 'You are not allowed to record this sale.', 'gshoping' ) );
		}

		$normalized = array();
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				return new WP_Error( 'gshoping_invalid_sale_item', __( 'Every sale line must be a valid item.', 'gshoping' ) );
			}
			$product_id   = isset( $item['product_id'] ) ? absint( $item['product_id'] ) : 0;
			$variation_id = isset( $item['variation_id'] ) ? absint( $item['variation_id'] ) : 0;
			$quantity     = isset( $item['quantity'] ) ? wc_format_decimal( $item['quantity'], 6 ) : '';
			$product      = $product_id ? wc_get_product( $product_id ) : false;
			if ( ! $product || $product->is_type( 'variation' ) || ! is_numeric( $quantity ) || (float) $quantity <= 0 ) {
				return new WP_Error( 'gshoping_invalid_sale_item', __( 'A sale line has an invalid product or quantity.', 'gshoping' ) );
			}
			if ( $variation_id ) {
				$variation = wc_get_product( $variation_id );
				if ( ! $variation || ! $variation->is_type( 'variation' ) || (int) $variation->get_parent_id() !== $product_id ) {
					return new WP_Error( 'gshoping_invalid_variation', __( 'A sale variation does not belong to its product.', 'gshoping' ) );
				}
			}
			$key = $product_id . ':' . $variation_id;
			if ( ! isset( $normalized[ $key ] ) ) {
				$normalized[ $key ] = array(
					'product_id'   => $product_id,
					'variation_id' => $variation_id,
					'quantity'     => '0',
				);
			}
			$normalized[ $key ]['quantity'] = wc_format_decimal(
				(float) $normalized[ $key ]['quantity'] + (float) $quantity,
				6
			);
		}
		ksort( $normalized, SORT_STRING );

		if ( $trusted_order_sale ) {
			$order_lines = array();
			foreach ( $woocommerce_order->get_items( 'line_item' ) as $order_item ) {
				$order_product_id   = (int) $order_item->get_product_id();
				$order_variation_id = (int) $order_item->get_variation_id();
				$order_quantity     = wc_format_decimal( $order_item->get_quantity(), 6 );
				$order_line_key     = $order_product_id . ':' . $order_variation_id;
				if ( ! $order_product_id || ! is_numeric( $order_quantity ) || (float) $order_quantity <= 0 ) {
					return new WP_Error( 'gshoping_invalid_order_items', __( 'The WooCommerce order contains an invalid stock line.', 'gshoping' ) );
				}
				if ( ! isset( $order_lines[ $order_line_key ] ) ) {
					$order_lines[ $order_line_key ] = array(
						'product_id'   => $order_product_id,
						'variation_id' => $order_variation_id,
						'quantity'     => '0',
					);
				}
				$order_lines[ $order_line_key ]['quantity'] = wc_format_decimal(
					(float) $order_lines[ $order_line_key ]['quantity'] + (float) $order_quantity,
					6
				);
			}
			ksort( $order_lines, SORT_STRING );
			if ( empty( $order_lines ) || $normalized !== $order_lines || 'wc-order-' . $reference_id !== $idempotency_key ) {
				return new WP_Error( 'gshoping_order_sale_mismatch', __( 'The sale lines or idempotency key do not match the WooCommerce order.', 'gshoping' ) );
			}
		}

		$branch_table   = $wpdb->prefix . 'gshoping_branches';
		$balance_table  = $wpdb->prefix . 'gshoping_stock_balances';
		$movement_table = $wpdb->prefix . 'gshoping_stock_movements';
		$batch_table    = $wpdb->prefix . 'gshoping_stock_batches';
		$active_branch  = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE id = %d AND is_active = 1',
				$branch_table,
				$branch_id
			)
		);
		if ( ! $active_branch ) {
			return new WP_Error( 'gshoping_inactive_branch', __( 'The selected store is missing or inactive.', 'gshoping' ) );
		}
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return new WP_Error( 'gshoping_transaction_failed', __( 'Could not start the sale transaction.', 'gshoping' ) );
		}

		$existing_batch = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT batch_key FROM %i WHERE batch_key = %s LIMIT 1',
				$batch_table,
				$idempotency_key
			)
		);
		if ( null !== $existing_batch ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_duplicate_sale_batch', __( 'This sale has already been recorded; no stock was changed.', 'gshoping' ) );
		}

		$now = current_time( 'mysql', true );
		// INSERT IGNORE waits for a concurrent unique-key claimant and reports
		// zero affected rows for the losing request without relying on DB error text.
		$claimed = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (batch_key, reference_type, reference_id, created_at) VALUES (%s, %s, %d, %s)',
				$batch_table,
				$idempotency_key,
				$reference_type,
				$reference_id,
				$now
			)
		);
		if ( false === $claimed ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_sale_claim_failed', __( 'Could not reserve this sale transaction.', 'gshoping' ) );
		}
		if ( 1 !== (int) $claimed ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_duplicate_sale_batch', __( 'This sale has already been recorded; no stock was changed.', 'gshoping' ) );
		}

		$movement_ids = array();
		foreach ( $normalized as $line ) {
			// Keep the same exclusive-lock behavior for each line in a sale batch.
			$created = $wpdb->query(
				$wpdb->prepare(
					'INSERT INTO %i (branch_id, product_id, variation_id, quantity, inventory_value, cost_complete, updated_at) VALUES (%d, %d, %d, 0, 0.00, 1, %s) ON DUPLICATE KEY UPDATE id = id',
					$balance_table,
					$branch_id,
					$line['product_id'],
					$line['variation_id'],
					$now
				)
			);
			if ( false === $created ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'gshoping_balance_create_failed', __( 'Could not initialize a sale stock balance.', 'gshoping' ) );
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
				return new WP_Error( 'gshoping_balance_lock_failed', __( 'Could not lock a sale stock balance.', 'gshoping' ) );
			}
			$current_quantity = (float) $locked->quantity;
			$current_value = (float) $locked->inventory_value;
			$cost_complete = (int) $locked->cost_complete;
			if ( $current_quantity <= 0.0000005 ) {
				$current_value = 0.0;
				$cost_complete = 1;
			}
			$unit_cost = 0.0;
			$total_cost = 0.0;
			$cost_status = 'unknown';
			if ( $cost_complete && $current_quantity > 0 ) {
				$unit_cost = $current_value / $current_quantity;
				$total_cost = abs( $current_quantity - (float) $line['quantity'] ) <= 0.0000005 ? round( $current_value, 2 ) : round( $unit_cost * (float) $line['quantity'], 2 );
				$total_cost = min( $current_value, $total_cost );
				$cost_status = 'known';
			}
			$new_quantity = $current_quantity - (float) $line['quantity'];
			if ( $new_quantity < -0.0000005 ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'gshoping_insufficient_stock', __( 'The sale was rejected because one or more items do not have enough stock. No sale stock was deducted.', 'gshoping' ) );
			}
			$new_value = max( 0, round( $current_value - $total_cost, 2 ) );
			$new_cost_complete = $new_quantity <= 0.0000005 ? 1 : $cost_complete;
			if ( $new_quantity <= 0.0000005 ) {
				$new_value = 0.0;
			}
			$updated = $wpdb->update(
				$balance_table,
				array(
					'quantity'        => wc_format_decimal( max( 0, $new_quantity ), 6 ),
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
				return new WP_Error( 'gshoping_balance_update_failed', __( 'Could not update stock quantity and inventory value.', 'gshoping' ) );
			}
			$inserted = $wpdb->insert(
				$movement_table,
				array(
					'branch_id'     => $branch_id,
					'product_id'    => $line['product_id'],
					'variation_id'  => $line['variation_id'],
					'movement_type' => 'sale',
					'quantity'      => $line['quantity'],
					'unit_cost'     => wc_format_decimal( $unit_cost, 6 ),
					'total_cost'    => wc_format_decimal( $total_cost, 2 ),
					'cost_status'   => $cost_status,
					'reference_type' => $reference_type,
					'reference_id'   => $reference_id,
					'note'           => '',
					'created_by'     => get_current_user_id(),
					'created_at'     => $now,
				),
				array( '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%s' )
			);
			if ( false === $inserted || ! $wpdb->insert_id ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'gshoping_movement_insert_failed', __( 'Could not save all sale stock movements.', 'gshoping' ) );
			}
			$movement_ids[] = (int) $wpdb->insert_id;
		}
		if ( false === $wpdb->query( 'COMMIT' ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_transaction_commit_failed', __( 'Could not commit the complete sale.', 'gshoping' ) );
		}
		foreach ( $movement_ids as $movement_id ) {
			Gshoping_Audit::record(
				'stock_movement_recorded',
				'stock_movement',
				$movement_id,
				array(
					'branch_id'     => $branch_id,
					'movement_type' => 'sale',
					'reference_type' => $reference_type,
					'reference_id'  => $reference_id,
				)
			);
		}
		return $movement_ids;
	}

	/**
	 * Reverse one manual inventory movement exactly once.
	 *
	 * Sales, purchases, supplier returns and other externally linked movements
	 * must be corrected through their owning workflow, never by this action.
	 *
	 * @param int    $movement_id Original movement ID.
	 * @param string $reason Required correction reason.
	 * @return int|WP_Error Reversal movement ID or an error.
	 */
	public static function reverse_movement( $movement_id, $reason ) {
		global $wpdb;

		$movement_id = absint( $movement_id );
		$reason      = sanitize_textarea_field( $reason );
		if ( ! $movement_id || '' === trim( $reason ) ) {
			return new WP_Error( 'gshoping_invalid_reversal', __( 'A stock movement and a correction reason are required.', 'gshoping' ) );
		}
		if ( ! current_user_can( 'gshoping_manage_inventory' ) ) {
			return new WP_Error( 'gshoping_forbidden_movement', __( 'You are not allowed to reverse stock movements.', 'gshoping' ) );
		}

		$movement_table = $wpdb->prefix . 'gshoping_stock_movements';
		$lock_name      = 'gshoping_reversal_' . md5( $wpdb->prefix . ':' . $movement_id );
		$locked         = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 10 )', $lock_name ) );
		if ( '1' !== (string) $locked ) {
			return new WP_Error( 'gshoping_reversal_lock_failed', __( 'Could not safely lock this stock movement for reversal. Try again.', 'gshoping' ) );
		}

		try {
			$existing = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT id FROM %i WHERE reference_type = %s AND reference_id = %d LIMIT 1',
					$movement_table,
					'movement_reversal',
					$movement_id
				)
			);
			if ( $existing ) {
				return new WP_Error( 'gshoping_movement_already_reversed', __( 'This stock movement has already been reversed.', 'gshoping' ) );
			}

			$original = $wpdb->get_row(
				$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $movement_table, $movement_id )
			);
			$allowed_types = array( 'opening', 'adjustment_in', 'adjustment_out', 'damaged', 'expired' );
			if ( ! $original || ! in_array( $original->movement_type, $allowed_types, true ) || '' !== (string) $original->reference_type ) {
				return new WP_Error( 'gshoping_movement_not_reversible', __( 'Only unlinked manual stock movements can be reversed here. Use the original sale, purchase or return workflow for linked movements.', 'gshoping' ) );
			}

			$reverse_type = in_array( $original->movement_type, array( 'opening', 'adjustment_in' ), true ) ? 'adjustment_out' : 'adjustment_in';
			$result = self::record_movement(
				array(
					'branch_id'      => (int) $original->branch_id,
					'product_id'     => (int) $original->product_id,
					'variation_id'   => (int) $original->variation_id,
					'movement_type'  => $reverse_type,
					'quantity'       => $original->quantity,
					'unit_cost'      => in_array( $reverse_type, array( 'adjustment_in' ), true ) ? $original->unit_cost : '',
					'reference_type' => 'movement_reversal',
					'reference_id'   => $movement_id,
					/* translators: 1: Original stock movement ID, 2: Reason for the correction. */
					'note'           => sprintf( __( 'Reversal of movement #%1$d: %2$s', 'gshoping' ), $movement_id, $reason ),
				)
			);
			return $result;
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock_name ) );
		}
	}

	/**
	 * Get the current stock balance for a product at a branch.
	 *
	 * @param int $branch_id Branch ID.
	 * @param int $product_id Product ID.
	 * @param int $variation_id Optional variation ID.
	 * @return float
	 */
	public static function get_stock_balance( $branch_id, $product_id, $variation_id = 0 ) {
		global $wpdb;

		$table = $wpdb->prefix . 'gshoping_stock_balances';
		$value = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT quantity FROM %i
				WHERE branch_id = %d AND product_id = %d AND variation_id = %d',
				$table,
				absint( $branch_id ),
				absint( $product_id ),
				absint( $variation_id )
			)
		);

		return null === $value ? 0.0 : (float) $value;
	}

	/**
	 * Get immutable stock movement history for a product at a branch.
	 *
	 * @param int $branch_id Branch ID.
	 * @param int $product_id Product ID.
	 * @param int $variation_id Optional variation ID.
	 * @param int $limit Maximum rows, capped at 100.
	 * @param int $offset Row offset.
	 * @return array
	 */
	public static function get_movement_history( $branch_id, $product_id, $variation_id = 0, $limit = 50, $offset = 0 ) {
		global $wpdb;

		$table  = $wpdb->prefix . 'gshoping_stock_movements';
		$limit  = min( 100, max( 1, absint( $limit ) ) );
		$offset = absint( $offset );

		return $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i
				WHERE branch_id = %d AND product_id = %d AND variation_id = %d
				ORDER BY id DESC LIMIT %d OFFSET %d',
				$table,
				absint( $branch_id ),
				absint( $product_id ),
				absint( $variation_id ),
				$limit,
				$offset
			)
		);
	}

	/**
	 * Calculate inventory valuation from ledger quantities and private cost prices.
	 *
	 * @param int $limit Maximum rows to inspect, capped at 1000.
	 * @return array Items and total valuation. Rows without a cost price are excluded.
	 */
	public static function get_stock_valuation( $limit = 500 ) {
		global $wpdb;
		$table = $wpdb->prefix . 'gshoping_stock_balances';
		$limit = min( 1000, max( 1, absint( $limit ) ) );
		$summary = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT
					COALESCE(SUM(CASE WHEN cost_complete = 1 THEN inventory_value ELSE 0 END), 0.00) AS total,
					COALESCE(SUM(CASE WHEN cost_complete = 0 THEN quantity ELSE 0 END), 0.00) AS unvalued_quantity,
					COALESCE(SUM(CASE WHEN cost_complete = 0 THEN 1 ELSE 0 END), 0) AS unvalued_count,
					COUNT(*) AS balance_count
				FROM %i
				WHERE quantity > 0',
				$table
			)
		);
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT branch_id, product_id, variation_id, quantity, inventory_value, cost_complete
				FROM %i
				WHERE quantity > 0
				ORDER BY product_id ASC, variation_id ASC, branch_id ASC
				LIMIT %d',
				$table,
				$limit
			)
		);
		$items = array();
		$unvalued_items = array();
		$total = 0.0;
		$unvalued_quantity = 0.0;
		foreach ( $rows as $row ) {
			$stock_product_id = $row->variation_id ? (int) $row->variation_id : (int) $row->product_id;
			$product = wc_get_product( $stock_product_id );
			if ( ! $product ) {
				continue;
			}
			$row->product_name = $product->get_name();
			$row->unit = $product->get_meta( '_gshoping_unit', true );
			if ( ! (int) $row->cost_complete ) {
				$unvalued_items[] = $row;
				$unvalued_quantity += (float) $row->quantity;
				continue;
			}
			$row->stock_value = (float) $row->inventory_value;
			$row->unit_cost = (float) $row->quantity > 0 ? $row->stock_value / (float) $row->quantity : 0.0;
			$items[] = $row;
			$total += $row->stock_value;
		}
		return array(
			'items'              => $items,
			'total'              => $summary ? (float) $summary->total : 0.0,
			'unvalued_items'     => $unvalued_items,
			'unvalued_quantity'  => $summary ? (float) $summary->unvalued_quantity : 0.0,
			'unvalued_count'     => $summary ? (int) $summary->unvalued_count : 0,
			'balance_count'      => $summary ? (int) $summary->balance_count : 0,
			'truncated'          => $summary && (int) $summary->balance_count > $limit,
		);
	}


	/**
	 * Get a bounded stock-on-hand report, optionally limited to one branch.
	 *
	 * @param int $branch_id Optional branch ID; zero includes every branch.
	 * @param int $limit Maximum rows, capped at 1000.
	 * @return array
	 */
	public static function get_stock_on_hand_report( $branch_id = 0, $limit = 500 ) {
		global $wpdb;
		$balance_table = $wpdb->prefix . 'gshoping_stock_balances';
		$branch_table  = $wpdb->prefix . 'gshoping_branches';
		$branch_id     = absint( $branch_id );
		$limit         = min( 1000, max( 1, absint( $limit ) ) );
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i AS s WHERE ( %d = 0 OR s.branch_id = %d )',
				$balance_table,
				$branch_id,
				$branch_id
			)
		);
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT s.branch_id, s.product_id, s.variation_id, s.quantity, b.name AS branch_name
				FROM %i AS s
				LEFT JOIN %i AS b ON b.id = s.branch_id
				WHERE ( %d = 0 OR s.branch_id = %d )
				ORDER BY s.product_id ASC, s.variation_id ASC, s.branch_id ASC
				LIMIT %d',
				$balance_table,
				$branch_table,
				$branch_id,
				$branch_id,
				$limit
			)
		);
		$items = array();
		$total_quantity = 0.0;
		foreach ( $rows as $row ) {
			$stock_product_id = $row->variation_id ? (int) $row->variation_id : (int) $row->product_id;
			$product = wc_get_product( $stock_product_id );
			if ( ! $product ) {
				continue;
			}
			$row->product_name = $product->get_name();
			$row->unit = $product->get_meta( '_gshoping_unit', true );
			$items[] = $row;
			$total_quantity += (float) $row->quantity;
		}
		return array(
			'items'          => $items,
			'balance_count'  => $count,
			'displayed_count' => count( $items ),
			'total_quantity' => $total_quantity,
			'truncated'      => $count > $limit,
		);
	}


	/**
	 * Get products whose ledger balance is at or below their WooCommerce low-stock threshold.
	 *
	 * @param int $limit Maximum matching rows to return, capped at 1000.
	 * @param int $branch_id Optional branch ID; zero includes every branch.
	 * @return array
	 */
	public static function get_low_stock_items( $limit = 500, $branch_id = 0 ) {
		global $wpdb;

		$table     = $wpdb->prefix . 'gshoping_stock_balances';
		$limit     = min( 1000, max( 1, absint( $limit ) ) );
		$branch_id = absint( $branch_id );
		$rows      = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT branch_id, product_id, variation_id, quantity
				FROM %i
				WHERE ( %d = 0 OR branch_id = %d )
				ORDER BY quantity ASC, product_id ASC
				LIMIT 5000',
				$table,
				$branch_id,
				$branch_id
			)
		);

		$items = array();
		foreach ( $rows as $row ) {
			$stock_product_id = $row->variation_id ? (int) $row->variation_id : (int) $row->product_id;
			$product          = wc_get_product( $stock_product_id );
			if ( ! $product ) {
				continue;
			}

			$threshold = $product->get_low_stock_amount();
			if ( '' === $threshold || null === $threshold || false === $threshold ) {
				$threshold = get_option( 'woocommerce_notify_low_stock_amount', 2 );
			}
			$threshold = max( 0, (float) $threshold );

			if ( $threshold > 0 && (float) $row->quantity <= $threshold ) {
				$row->product_name = $product->get_name();
				$row->unit         = $product->get_meta( '_gshoping_unit', true );
				$row->threshold    = $threshold;
				$items[]           = $row;
			}
		}

		return array_slice( $items, 0, $limit );
	}

	/**
	 * Compare WooCommerce-managed stock with the combined Gshoping ledger balance.
	 *
	 * WooCommerce stock is global, so ledger quantities are summed across branches.
	 * Managed products with no ledger row are included with a zero ledger balance.
	 *
	 * @param int $limit Maximum managed products to inspect, capped at 2000.
	 * @return array Reconciliation rows.
	 */
	public static function get_reconciliation_report( $limit = 1000 ) {
		global $wpdb;

		$limit = min( 2000, max( 1, absint( $limit ) ) );
		$ids   = $wpdb->get_col(
			$wpdb->prepare(
				' SELECT p.ID FROM %i AS p
				INNER JOIN %i AS pm ON pm.post_id = p.ID
				WHERE p.post_type IN ( %s, %s )
				AND p.post_status IN ( %s, %s, %s )
				AND pm.meta_key = %s AND pm.meta_value = %s
				ORDER BY p.ID ASC LIMIT %d',
				$wpdb->posts,
				$wpdb->postmeta,
				'product',
				'product_variation',
				'publish',
				'private',
				'draft',
				'_manage_stock',
				'yes',
				$limit
			)
		);

		$balance_table = $wpdb->prefix . 'gshoping_stock_balances';
		$items         = array();
		foreach ( $ids as $stock_id ) {
			$product = wc_get_product( $stock_id );
			if ( ! $product || ! $product->managing_stock() ) {
				continue;
			}

			$variation_id = $product->is_type( 'variation' ) ? $product->get_id() : 0;
			$product_id   = $variation_id ? $product->get_parent_id() : $product->get_id();
			$ledger_stock = $wpdb->get_var(
				$wpdb->prepare(
					' SELECT COALESCE( SUM( quantity ), 0 ) FROM %i
					WHERE product_id = %d AND variation_id = %d',
					$balance_table,
					$product_id,
					$variation_id
				)
			);
			$woo_stock = $product->get_stock_quantity();
			$ledger_stock = (float) $ledger_stock;
			$woo_stock    = null === $woo_stock ? 0.0 : (float) $woo_stock;

			$items[] = array(
				'product_id'        => (int) $product_id,
				'stock_item_id'     => (int) $product->get_id(),
				'product_name'      => $product->get_name(),
				'ledger_quantity'   => $ledger_stock,
				'woocommerce_stock' => $woo_stock,
				'difference'        => $ledger_stock - $woo_stock,
				'matches'           => abs( $ledger_stock - $woo_stock ) < 0.0000005,
			);
		}

		return $items;
	}

	/**
	 * Get the latest stock movements across all branches.
	 *
	 * @param int $limit Maximum rows, capped at 100.
	 * @param int $branch_id Optional branch ID; zero includes every branch.
	 * @return array
	 */
	public static function get_recent_movements( $limit = 50, $branch_id = 0 ) {
		global $wpdb;

		$movement_table = $wpdb->prefix . 'gshoping_stock_movements';
		$branch_table   = $wpdb->prefix . 'gshoping_branches';
		$limit          = min( 100, max( 1, absint( $limit ) ) );
		$branch_id      = absint( $branch_id );

		return $wpdb->get_results(
			$wpdb->prepare(
				'SELECT m.*, b.name AS branch_name, p.post_title AS product_name,
					v.post_title AS variation_name, u.display_name AS user_name
				FROM %i AS m
				LEFT JOIN %i AS b ON b.id = m.branch_id
				LEFT JOIN %i AS p ON p.ID = m.product_id
				LEFT JOIN %i AS v ON v.ID = m.variation_id
				LEFT JOIN %i AS u ON u.ID = m.created_by
				ORDER BY m.id DESC LIMIT %d',
				$movement_table,
				$branch_table,
				$wpdb->posts,
				$wpdb->posts,
				$wpdb->users,
				$limit
			)
		);
	}
}
