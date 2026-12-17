<?php
/**
 * Goods receiving against purchase orders.
 *
 * @package Gshoping
 */

defined( 'ABSPATH' ) || exit;

/**
 * Receives ordered goods into the Main Store stock ledger.
 */
final class Gshoping_Receiving {
	/**
	 * Register goods-receiving administration routes.
	 */
	public static function init() {
		add_submenu_page( 'gshoping', __( 'Goods receiving', 'gshoping' ), __( 'Goods receiving', 'gshoping' ), 'gshoping_manage_purchases', 'gshoping-goods-receiving', array( __CLASS__, 'render_page' ) );
		add_action( 'admin_post_gshoping_receive_purchase_goods', array( __CLASS__, 'handle_receive' ) );
	}

	/**
	 * Receive one or more lines from an ordered purchase order atomically.
	 *
	 * @param int    $order_id Purchase order ID.
	 * @param array  $items Purchase order item IDs mapped to quantities or item arrays.
	 * @param string $request_key Unique form submission key.
	 * @param string $notes Optional receiving note.
	 * @return int|WP_Error Receipt ID or validation/database error.
	 */
	public static function receive_items( $order_id, $items, $request_key, $notes = '' ) {
		global $wpdb;

		if ( ! current_user_can( 'gshoping_manage_purchases' ) || ! current_user_can( 'gshoping_manage_inventory' ) ) {
			return new WP_Error( 'gshoping_receiving_forbidden', __( 'You need purchasing and inventory permissions to receive goods.', 'gshoping' ) );
		}
		$order_id = absint( $order_id );
		$request_key = sanitize_text_field( $request_key );
		if ( ! $order_id || ! is_array( $items ) || empty( $items ) || '' === $request_key || strlen( $request_key ) > 191 ) {
			return new WP_Error( 'gshoping_receiving_invalid', __( 'A purchase order, received quantities and unique request key are required.', 'gshoping' ) );
		}

		$normalized = array();
		foreach ( $items as $item_id => $raw_quantity ) {
			$item_id = absint( $item_id );
			$quantity = is_array( $raw_quantity ) && isset( $raw_quantity['quantity'] ) ? $raw_quantity['quantity'] : $raw_quantity;
			$quantity = wc_format_decimal( $quantity, 6 );
			if ( ! $item_id || ! is_numeric( $quantity ) || (float) $quantity < 0 ) {
				return new WP_Error( 'gshoping_receiving_quantity_invalid', __( 'Each received quantity must be zero or a positive number.', 'gshoping' ) );
			}
			if ( (float) $quantity > 0 ) {
				$normalized[ $item_id ] = $quantity;
			}
		}
		if ( empty( $normalized ) ) {
			return new WP_Error( 'gshoping_receiving_quantity_required', __( 'Enter at least one positive received quantity.', 'gshoping' ) );
		}

		$order_table = $wpdb->prefix . 'gshoping_purchase_orders';
		$item_table = $wpdb->prefix . 'gshoping_purchase_order_items';
		$receipt_table = $wpdb->prefix . 'gshoping_purchase_receipts';
		$receipt_item_table = $wpdb->prefix . 'gshoping_purchase_receipt_items';
		$branch_table = $wpdb->prefix . 'gshoping_branches';
		$balance_table = $wpdb->prefix . 'gshoping_stock_balances';
		$movement_table = $wpdb->prefix . 'gshoping_stock_movements';

		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return new WP_Error( 'gshoping_receiving_transaction_failed', __( 'Could not start goods receiving.', 'gshoping' ) );
		}

		$existing = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE request_key = %s LIMIT 1',
				$receipt_table,
				$request_key
			)
		);
		if ( null !== $existing ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_receiving_duplicate', __( 'This receiving submission was already processed.', 'gshoping' ) );
		}

		$order = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, status FROM %i WHERE id = %d FOR UPDATE',
				$order_table,
				$order_id
			)
		);
		if ( ! $order || ! in_array( $order->status, array( 'ordered', 'partially_received' ), true ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_receiving_order_status', __( 'Only ordered or partially received purchase orders can receive goods.', 'gshoping' ) );
		}

		$branch_id = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE code = %s AND is_active = 1 LIMIT 1',
				$branch_table,
				'MAIN'
			)
		);
		if ( ! $branch_id ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_receiving_branch_missing', __( 'The active Main Store branch was not found.', 'gshoping' ) );
		}

		$now = current_time( 'mysql', true );
		$inserted = $wpdb->insert(
			$receipt_table,
			array(
				'receipt_number' => 'TEMP-' . wp_generate_password( 12, false, false ),
				'request_key' => $request_key,
				'purchase_order_id' => $order_id,
				'branch_id' => (int) $branch_id,
				'received_at' => $now,
				'received_by' => get_current_user_id(),
				'notes' => sanitize_textarea_field( $notes ),
			),
			array( '%s', '%s', '%d', '%d', '%s', '%d', '%s' )
		);
		if ( false === $inserted || ! $wpdb->insert_id ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_receiving_save_failed', __( 'Could not create the goods receipt.', 'gshoping' ) );
		}
		$receipt_id = (int) $wpdb->insert_id;
		$receipt_number = 'GR-' . str_pad( (string) $receipt_id, 8, '0', STR_PAD_LEFT );
		if ( false === $wpdb->update( $receipt_table, array( 'receipt_number' => $receipt_number ), array( 'id' => $receipt_id ), array( '%s' ), array( '%d' ) ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_receiving_number_failed', __( 'Could not assign a goods receipt number.', 'gshoping' ) );
		}

		foreach ( $normalized as $item_id => $quantity ) {
			$po_item = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT id, product_id, variation_id, quantity, received_quantity, unit_cost
					FROM %i WHERE id = %d AND purchase_order_id = %d FOR UPDATE',
					$item_table,
					$item_id,
					$order_id
				)
			);
			if ( ! $po_item ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'gshoping_receiving_item_invalid', __( 'A selected item does not belong to this purchase order.', 'gshoping' ) );
			}
			$remaining = (float) $po_item->quantity - (float) $po_item->received_quantity;
			if ( (float) $quantity <= 0 || (float) $quantity > $remaining ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'gshoping_receiving_over_quantity', __( 'Received quantity cannot exceed the outstanding purchase order quantity.', 'gshoping' ) );
			}

			$product = wc_get_product( (int) $po_item->product_id );
			if ( ! $product || $product->is_type( 'variation' ) ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'gshoping_receiving_product_missing', __( 'A purchase order product is no longer available in WooCommerce.', 'gshoping' ) );
			}
			if ( $po_item->variation_id ) {
				$variation = wc_get_product( (int) $po_item->variation_id );
				if ( ! $variation || ! $variation->is_type( 'variation' ) || (int) $variation->get_parent_id() !== (int) $po_item->product_id ) {
					$wpdb->query( 'ROLLBACK' );
					return new WP_Error( 'gshoping_receiving_variation_invalid', __( 'A purchase order variation is no longer valid.', 'gshoping' ) );
				}
			}

			$balance_created = $wpdb->query(
				$wpdb->prepare(
					'INSERT IGNORE INTO %i (branch_id, product_id, variation_id, quantity, inventory_value, cost_complete, updated_at) VALUES (%d, %d, %d, 0, 0.00, 1, %s)',
					$balance_table,
					(int) $branch_id,
					(int) $po_item->product_id,
					(int) $po_item->variation_id,
					$now
				)
			);
			if ( false === $balance_created ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'gshoping_receiving_balance_failed', __( 'Could not initialize the stock balance.', 'gshoping' ) );
			}
			$locked_balance = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT quantity, inventory_value, cost_complete FROM %i WHERE branch_id = %d AND product_id = %d AND variation_id = %d FOR UPDATE',
					$balance_table,
					(int) $branch_id,
					(int) $po_item->product_id,
					(int) $po_item->variation_id
				)
			);
			if ( ! $locked_balance ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'gshoping_receiving_balance_lock_failed', __( 'Could not lock the stock balance.', 'gshoping' ) );
			}
			$current_quantity = (float) $locked_balance->quantity;
			$current_value = (float) $locked_balance->inventory_value;
			$cost_complete = (int) $locked_balance->cost_complete;
			if ( $current_quantity <= 0.0000005 ) {
				$current_value = 0.0;
				$cost_complete = 1;
			}
			$unit_cost = (float) $po_item->unit_cost;
			$total_cost = round( $unit_cost * (float) $quantity, 2 );
			$new_inventory_value = round( $current_value + $total_cost, 2 );
			$balance_updated = $wpdb->update(
				$balance_table,
				array(
					'quantity'        => wc_format_decimal( $current_quantity + (float) $quantity, 6 ),
					'inventory_value' => wc_format_decimal( $new_inventory_value, 2 ),
					'cost_complete'   => $cost_complete,
					'updated_at'      => $now,
				),
				array(
					'branch_id'    => (int) $branch_id,
					'product_id'   => (int) $po_item->product_id,
					'variation_id' => (int) $po_item->variation_id,
				),
				array( '%s', '%s', '%d', '%s' ),
				array( '%d', '%d', '%d' )
			);
			if ( false === $balance_updated ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'gshoping_receiving_balance_update_failed', __( 'Could not update stock quantity and inventory value.', 'gshoping' ) );
			}

			$movement_inserted = $wpdb->insert(
				$movement_table,
				array(
					'branch_id'     => (int) $branch_id,
					'product_id'    => (int) $po_item->product_id,
					'variation_id'  => (int) $po_item->variation_id,
					'movement_type' => 'purchase',
					'quantity'      => $quantity,
					'unit_cost'     => wc_format_decimal( $unit_cost, 6 ),
					'total_cost'    => wc_format_decimal( $total_cost, 2 ),
					'cost_status'   => 'known',
					'reference_type' => 'purchase_receipt',
					'reference_id'  => $receipt_id,
					'note'          => '',
					'created_by'    => get_current_user_id(),
					'created_at'    => $now,
				),
				array( '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%s' )
			);
			if ( false === $movement_inserted ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'gshoping_receiving_movement_failed', __( 'Could not record the received stock movement.', 'gshoping' ) );
			}

			$receipt_line_inserted = $wpdb->insert(
				$receipt_item_table,
				array(
					'receipt_id' => $receipt_id,
					'purchase_order_item_id' => (int) $item_id,
					'product_id' => (int) $po_item->product_id,
					'variation_id' => (int) $po_item->variation_id,
					'quantity' => $quantity,
					'unit_cost' => wc_format_decimal( $unit_cost, 6 ),
					'total_cost' => wc_format_decimal( $total_cost, 2 ),
					'created_at' => $now,
				),
				array( '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s' )
			);
			if ( false === $receipt_line_inserted ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'gshoping_receiving_line_failed', __( 'Could not save the receipt item.', 'gshoping' ) );
			}

			$new_received = wc_format_decimal( (float) $po_item->received_quantity + (float) $quantity, 6 );
			$item_updated = $wpdb->update(
				$item_table,
				array( 'received_quantity' => $new_received ),
				array( 'id' => (int) $item_id ),
				array( '%f' ),
				array( '%d' )
			);
			if ( false === $item_updated ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'gshoping_receiving_item_update_failed', __( 'Could not update the purchase order received quantity.', 'gshoping' ) );
			}
		}

		$remaining_items = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE purchase_order_id = %d AND received_quantity < quantity',
				$item_table,
				$order_id
			)
		);
		$new_status = $remaining_items > 0 ? 'partially_received' : 'received';
		$status_updated = $wpdb->update(
			$order_table,
			array(
				'status' => $new_status,
				'updated_at' => $now,
			),
			array( 'id' => $order_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
		if ( false === $status_updated ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_receiving_status_failed', __( 'Could not update the purchase order receiving status.', 'gshoping' ) );
		}

		if ( false === $wpdb->query( 'COMMIT' ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_receiving_commit_failed', __( 'Could not commit goods receiving.', 'gshoping' ) );
		}

		Gshoping_Audit::record(
			'purchase_goods_received',
			'purchase_receipt',
			$receipt_id,
			array(
				'purchase_order_id' => $order_id,
				'receipt_number' => $receipt_number,
				'branch_id' => (int) $branch_id,
				'status' => $new_status,
			)
		);
		return $receipt_id;
	}

	/**
	 * Process the protected receiving form.
	 */
	public static function handle_receive() {
		if ( ! current_user_can( 'gshoping_manage_purchases' ) || ! current_user_can( 'gshoping_manage_inventory' ) ) {
			wp_die( esc_html__( 'You cannot receive purchase goods.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'gshoping_receive_purchase_goods' );
		$order_id = isset( $_POST['purchase_order_id'] ) ? absint( wp_unslash( $_POST['purchase_order_id'] ) ) : 0;
		$request_key = isset( $_POST['request_key'] ) ? sanitize_text_field( wp_unslash( $_POST['request_key'] ) ) : '';
		$items = array();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validate array shape, then sanitize each scalar value below.
		if ( isset( $_POST['received'] ) && is_array( $_POST['received'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each scalar value is sanitized in the loop below.
			$raw_items = wp_unslash( $_POST['received'] );
			foreach ( $raw_items as $item_id => $quantity ) {
				if ( is_scalar( $quantity ) ) {
					$items[ absint( $item_id ) ] = sanitize_text_field( (string) $quantity );
				}
			}
		}
		$notes = isset( $_POST['notes'] ) ? sanitize_textarea_field( wp_unslash( $_POST['notes'] ) ) : '';
		$result = self::receive_items( $order_id, $items, $request_key, $notes );
		$status = is_wp_error( $result ) ? 'error' : 'received';
		wp_safe_redirect(
			add_query_arg(
				array(
					'page' => 'gshoping-goods-receiving',
					'receiving_result' => $status,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Render outstanding purchase orders and their receiving forms.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'gshoping_manage_purchases' ) || ! current_user_can( 'gshoping_manage_inventory' ) ) {
			wp_die( esc_html__( 'You do not have permission to receive goods.', 'gshoping' ) );
		}
		global $wpdb;
		$orders = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT po.id, po.order_number, po.order_date, po.status, s.name AS supplier_name
				FROM %i AS po
				LEFT JOIN %i AS s ON s.id = po.supplier_id
				WHERE po.status IN (%s, %s)
				ORDER BY po.id DESC LIMIT %d',
				$wpdb->prefix . 'gshoping_purchase_orders',
				$wpdb->prefix . 'gshoping_suppliers',
				'ordered',
				'partially_received',
				100
			)
		);
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Goods receiving', 'gshoping' ); ?></h1>
			<p><?php echo esc_html__( 'Receive all or part of an ordered purchase order. Received quantities are added to the Main Store stock ledger.', 'gshoping' ); ?></p>
			<?php if ( isset( $_GET['receiving_result'] ) && 'received' === sanitize_key( wp_unslash( $_GET['receiving_result'] ) ) ) : ?>
				<div class="notice notice-success"><p><?php echo esc_html__( 'Goods receipt saved and stock updated.', 'gshoping' ); ?></p></div>
			<?php elseif ( isset( $_GET['receiving_result'] ) && 'error' === sanitize_key( wp_unslash( $_GET['receiving_result'] ) ) ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html__( 'Goods receipt failed. Check order status and received quantities.', 'gshoping' ); ?></p></div>
			<?php endif; ?>
			<?php if ( empty( $orders ) ) : ?>
				<p><?php echo esc_html__( 'No ordered purchase orders are waiting for goods.', 'gshoping' ); ?></p>
			<?php else : ?>
				<?php foreach ( $orders as $order ) : ?>
					<?php
					$items = $wpdb->get_results(
						$wpdb->prepare(
							'SELECT id, product_id, variation_id, product_name, quantity, received_quantity
							FROM %i WHERE purchase_order_id = %d ORDER BY id ASC',
							$wpdb->prefix . 'gshoping_purchase_order_items',
							$order->id
						)
					);
					?>
					<h2><?php echo esc_html( $order->order_number . ' — ' . $order->supplier_name ); ?></h2>
					<p><?php echo esc_html( ucfirst( $order->status ) . ' · ' . $order->order_date ); ?></p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="gshoping_receive_purchase_goods">
						<input type="hidden" name="purchase_order_id" value="<?php echo esc_attr( $order->id ); ?>">
						<input type="hidden" name="request_key" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
						<?php wp_nonce_field( 'gshoping_receive_purchase_goods' ); ?>
						<table class="widefat striped">
							<thead><tr><th><?php echo esc_html__( 'Product', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Ordered', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Received before', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Outstanding', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Receive now', 'gshoping' ); ?></th></tr></thead>
							<tbody>
							<?php foreach ( $items as $item ) : ?>
								<?php $outstanding = max( 0, (float) $item->quantity - (float) $item->received_quantity ); ?>
								<tr>
									<td><?php echo esc_html( $item->product_name ); ?></td>
									<td><?php echo esc_html( wc_format_decimal( $item->quantity, 6 ) ); ?></td>
									<td><?php echo esc_html( wc_format_decimal( $item->received_quantity, 6 ) ); ?></td>
									<td><?php echo esc_html( wc_format_decimal( $outstanding, 6 ) ); ?></td>
									<td><input type="number" min="0" max="<?php echo esc_attr( $outstanding ); ?>" step="0.000001" name="received[<?php echo esc_attr( $item->id ); ?>]" value="0"></td>
								</tr>
							<?php endforeach; ?>
							</tbody>
						</table>
						<p><label><?php echo esc_html__( 'Receiving notes', 'gshoping' ); ?><br><textarea name="notes" rows="2" class="large-text"></textarea></label></p>
						<?php submit_button( __( 'Save goods receipt', 'gshoping' ) ); ?>
					</form>
				<?php endforeach; ?>
			<?php endif; ?>
		</div>
		<?php
	}
}
