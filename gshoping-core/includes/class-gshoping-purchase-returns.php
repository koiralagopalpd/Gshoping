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

			$balance = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT quantity FROM %i WHERE branch_id = %d AND product_id = %d AND variation_id = %d FOR UPDATE',
					$balances,
					(int) $receipt->branch_id,
					(int) $line->product_id,
					(int) $line->variation_id
				)
			);
			if ( null === $balance || (float) $balance + 0.0000001 < (float) $quantity ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'gshoping_purchase_return_insufficient_stock', __( 'There is not enough current stock to return this quantity to the supplier.', 'gshoping' ) );
			}
			$updated = $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET quantity = quantity - %s, updated_at = %s
					WHERE branch_id = %d AND product_id = %d AND variation_id = %d AND quantity >= %s',
					$balances,
					$quantity,
					$now,
					(int) $receipt->branch_id,
					(int) $line->product_id,
					(int) $line->variation_id,
					$quantity
				)
			);
			if ( false === $updated || 0 === $updated ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'gshoping_purchase_return_insufficient_stock', __( 'Stock changed before the supplier return could be saved.', 'gshoping' ) );
			}

			$movement = $wpdb->insert(
				$movements,
				array(
					'branch_id' => (int) $receipt->branch_id,
					'product_id' => (int) $line->product_id,
					'variation_id' => (int) $line->variation_id,
					'movement_type' => 'purchase_return',
					'quantity' => $quantity,
					'reference_type' => 'purchase_return',
					'reference_id' => $return_id,
					'note' => sanitize_textarea_field( $notes ),
					'created_by' => get_current_user_id(),
					'created_at' => $now,
				),
				array( '%d', '%d', '%d', '%s', '%f', '%s', '%d', '%s', '%d', '%s' )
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

		if ( false === $wpdb->query( 'COMMIT' ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_purchase_return_commit_failed', __( 'Could not commit the supplier return.', 'gshoping' ) );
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
	 * Process the protected supplier-return form.
	 */
	public static function handle_return() {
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
				'SELECT credit_number, amount, status FROM %i ORDER BY id DESC LIMIT %d',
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
			<table class="widefat striped"><thead><tr><th><?php echo esc_html__( 'Credit number', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Amount', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Status', 'gshoping' ); ?></th></tr></thead><tbody>
			<?php foreach ( $credits as $credit ) : ?>
				<tr><td><?php echo esc_html( $credit->credit_number ); ?></td><td><?php echo esc_html( wc_format_decimal( $credit->amount, 6 ) ); ?></td><td><?php echo esc_html( ucfirst( $credit->status ) ); ?></td></tr>
			<?php endforeach; ?>
			<?php if ( empty( $credits ) ) : ?>
				<tr><td colspan="3"><?php echo esc_html__( 'No supplier credits recorded.', 'gshoping' ); ?></td></tr>
			<?php endif; ?>
			</tbody></table>
		</div>
		<?php
	}
}
