<?php
/**
 * Point-of-sale cashier screen and barcode lookup.
 *
 * @package Gshoping
 */

defined( 'ABSPATH' ) || exit;

/**
 * Provides the first cashier-screen and product-lookup layer for POS.
 */
final class Gshoping_POS {
	/**
	 * Register POS administration and AJAX endpoints.
	 */
	public static function init() {
		add_menu_page( __( 'Point of Sale', 'gshoping' ), __( 'Point of Sale', 'gshoping' ), 'gshoping_use_pos', 'gshoping-pos', array( __CLASS__, 'render_page' ), 'dashicons-cart', 58 );
		add_action( 'wp_ajax_gshoping_pos_lookup', array( __CLASS__, 'ajax_lookup' ) );
		add_action( 'wp_ajax_gshoping_pos_checkout', array( __CLASS__, 'ajax_checkout' ) );
		add_action( 'wp_ajax_gshoping_pos_open_session', array( __CLASS__, 'ajax_open_session' ) );
		add_action( 'wp_ajax_gshoping_pos_close_session', array( __CLASS__, 'ajax_close_session' ) );
		add_action( 'wp_ajax_gshoping_pos_park_sale', array( __CLASS__, 'ajax_park_sale' ) );
		add_action( 'wp_ajax_gshoping_pos_list_parked', array( __CLASS__, 'ajax_list_parked' ) );
		add_action( 'wp_ajax_gshoping_pos_resume_sale', array( __CLASS__, 'ajax_resume_sale' ) );
		add_action( 'admin_post_gshoping_pos_print_receipt', array( __CLASS__, 'render_receipt' ) );
	}

	/**
	 * Enable decimal stock quantities throughout WooCommerce.
	 *
	 * WooCommerce's default intval filter also truncates order-item quantities
	 * when orders are read back, not just when they are first created.
	 */
	public static function enable_decimal_quantities() {
		remove_filter( 'woocommerce_stock_amount', 'intval', 10 );
		add_filter( 'woocommerce_stock_amount', array( __CLASS__, 'format_stock_amount' ), 10 );
	}

	/**
	 * Normalize stock and order-item quantities to six decimal places.
	 *
	 * @param mixed $amount Stock amount.
	 * @return string
	 */
	public static function format_stock_amount( $amount ) {
		return wc_format_decimal( $amount, 6 );
	}

	/**
	 * Find a product by exact barcode or SKU.
	 *
	 * @param string $code Scanned or typed code.
	 * @return array|WP_Error
	 */
	public static function find_product( $code ) {
		global $wpdb;

		$code = trim( sanitize_text_field( $code ) );
		if ( '' === $code || strlen( $code ) > 100 ) {
			return new WP_Error( 'gshoping_pos_invalid_code', __( 'Enter a valid barcode or SKU.', 'gshoping' ) );
		}

		$product_id = wc_get_product_id_by_sku( $code );
		if ( ! $product_id ) {
			$meta_table = $wpdb->postmeta;
			$product_id = (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT post_id FROM %i WHERE meta_key = %s AND meta_value = %s ORDER BY post_id ASC LIMIT 1',
					$meta_table,
					'_gshoping_barcode',
					$code
				)
			);
		}

		$product = $product_id ? wc_get_product( $product_id ) : false;
		if ( ! $product || ! $product->exists() || ! $product->is_purchasable() ) {
			return new WP_Error( 'gshoping_pos_product_missing', __( 'No purchasable product matches this barcode or SKU.', 'gshoping' ) );
		}

		$variation_id = $product->is_type( 'variation' ) ? $product->get_id() : 0;
		$parent_id = $variation_id ? $product->get_parent_id() : $product->get_id();
		$branch_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE code = %s AND is_active = 1 LIMIT 1',
				$wpdb->prefix . 'gshoping_branches',
				'MAIN'
			)
		);
		$stock = 0.0;
		if ( $branch_id ) {
			$stock = (float) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT quantity FROM %i WHERE branch_id = %d AND product_id = %d AND variation_id = %d',
					$wpdb->prefix . 'gshoping_stock_balances',
					$branch_id,
					$parent_id,
					$variation_id
				)
			);
		}

		return array(
			'product_id'   => (int) $parent_id,
			'variation_id' => (int) $variation_id,
			'name'         => $product->get_name(),
			'sku'          => (string) $product->get_sku(),
			'barcode'      => (string) $product->get_meta( '_gshoping_barcode', true ),
			'price'        => (string) $product->get_price(),
			'price_html'   => wp_strip_all_tags( wc_price( (float) $product->get_price() ) ),
			'stock'        => $stock,
			'unit'         => (string) $product->get_meta( '_gshoping_unit', true ),
		);
	}

	/**
	 * Get the current user's open register session.
	 *
	 * @param int $user_id User ID; defaults to the current user.
	 * @return object|null
	 */
	public static function get_active_session( $user_id = 0 ) {
		global $wpdb;
		$user_id = $user_id ? absint( $user_id ) : get_current_user_id();
		if ( ! $user_id ) {
			return null;
		}
		return $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE user_id = %d AND status = %s ORDER BY id DESC LIMIT 1',
				$wpdb->prefix . 'gshoping_pos_register_sessions',
				$user_id,
				'open'
			)
		);
	}

	/**
	 * Open a cash register session for the current cashier.
	 *
	 * @param string $opening_cash Opening cash float.
	 * @return int|WP_Error
	 */
	public static function open_register_session( $opening_cash ) {
		global $wpdb;
		if ( ! current_user_can( 'gshoping_use_pos' ) ) {
			return new WP_Error( 'gshoping_pos_forbidden', __( 'You are not allowed to open a register.', 'gshoping' ) );
		}
		$opening_cash = wc_format_decimal( $opening_cash, 2 );
		if ( ! is_numeric( $opening_cash ) || (float) $opening_cash < 0 ) {
			return new WP_Error( 'gshoping_pos_invalid_opening_cash', __( 'Enter a valid opening cash amount.', 'gshoping' ) );
		}
		$branch_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE code = %s AND is_active = 1 LIMIT 1',
				$wpdb->prefix . 'gshoping_branches',
				'MAIN'
			)
		);
		if ( ! $branch_id ) {
			return new WP_Error( 'gshoping_pos_no_store', __( 'No active Main Store is configured.', 'gshoping' ) );
		}
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return new WP_Error( 'gshoping_pos_transaction_failed', __( 'Could not start the register transaction. Try again.', 'gshoping' ) );
		}
		$wpdb->get_var(
			$wpdb->prepare(
				'SELECT ID FROM %i WHERE ID = %d FOR UPDATE',
				$wpdb->users,
				get_current_user_id()
			)
		);
		if ( self::get_active_session() ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_pos_session_already_open', __( 'You already have an open register session.', 'gshoping' ) );
		}
		$inserted = $wpdb->insert(
			$wpdb->prefix . 'gshoping_pos_register_sessions',
			array(
				'branch_id'    => $branch_id,
				'user_id'      => get_current_user_id(),
				'opening_cash' => $opening_cash,
				'status'       => 'open',
				'opened_at'    => current_time( 'mysql', true ),
			),
			array( '%d', '%d', '%s', '%s', '%s' )
		);
		if ( ! $inserted ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_pos_session_open_failed', __( 'Could not open the register session.', 'gshoping' ) );
		}
		$session_id = (int) $wpdb->insert_id;
		if ( false === $wpdb->query( 'COMMIT' ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_pos_transaction_commit_failed', __( 'The register transaction could not be committed. Check the register before retrying.', 'gshoping' ) );
		}
		Gshoping_Audit::record( 'pos_register_opened', 'pos_register_session', $session_id, array( 'opening_cash' => $opening_cash ) );
		return $session_id;
	}

	/**
	 * Park the current cart in the active register session.
	 *
	 * @param array  $items Cart lines.
	 * @param string $discount_type Discount type.
	 * @param string $discount_value Discount value.
	 * @param string $label Optional cashier label.
	 * @return int|WP_Error
	 */
	public static function park_sale( $items, $discount_type = 'none', $discount_value = '', $label = '' ) {
		global $wpdb;
		$session = self::get_active_session();
		if ( ! current_user_can( 'gshoping_use_pos' ) || ! $session ) {
			return new WP_Error( 'gshoping_pos_session_required', __( 'Open your register before parking a sale.', 'gshoping' ) );
		}
		if ( ! is_array( $items ) || empty( $items ) || count( $items ) > 100 ) {
			return new WP_Error( 'gshoping_pos_invalid_cart', __( 'The parked cart must contain between 1 and 100 items.', 'gshoping' ) );
		}
		$clean_items = array();
		foreach ( $items as $line ) {
			$product_id   = isset( $line['product_id'] ) ? absint( $line['product_id'] ) : 0;
			$variation_id = isset( $line['variation_id'] ) ? absint( $line['variation_id'] ) : 0;
			$quantity     = isset( $line['quantity'] ) ? wc_format_decimal( $line['quantity'], 6 ) : '';
			$product      = $variation_id ? wc_get_product( $variation_id ) : wc_get_product( $product_id );
			if ( ! $product || ! $product->exists() || ! $product->is_purchasable() || ! is_numeric( $quantity ) || (float) $quantity <= 0 || (float) $quantity > 100000 ) {
				return new WP_Error( 'gshoping_pos_invalid_parked_line', __( 'A parked sale contains an invalid product or quantity.', 'gshoping' ) );
			}
			if ( $variation_id && ( ! $product->is_type( 'variation' ) || $product->get_parent_id() !== $product_id ) ) {
				return new WP_Error( 'gshoping_pos_invalid_parked_variation', __( 'A parked sale contains an invalid product variation.', 'gshoping' ) );
			}
			$clean_items[] = array(
				'product_id'   => $product_id,
				'variation_id' => $variation_id,
				'quantity'     => $quantity,
			);
		}
		$discount_type  = sanitize_key( $discount_type );
		$discount_value = '' === $discount_value ? '0.00' : wc_format_decimal( $discount_value, 2 );
		if ( ! in_array( $discount_type, array( 'none', 'fixed', 'percent' ), true ) || ! is_numeric( $discount_value ) || (float) $discount_value < 0 || ( 'percent' === $discount_type && (float) $discount_value > 100 ) ) {
			return new WP_Error( 'gshoping_pos_invalid_parked_discount', __( 'The parked sale discount is invalid.', 'gshoping' ) );
		}
		if ( 'none' !== $discount_type && (float) $discount_value > 0 && ! current_user_can( 'gshoping_manage_purchases' ) ) {
			return new WP_Error( 'gshoping_pos_discount_forbidden', __( 'Only a shop manager can park a sale with a manual discount.', 'gshoping' ) );
		}
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return new WP_Error( 'gshoping_pos_transaction_failed', __( 'Could not start the register transaction. Try again.', 'gshoping' ) );
		}
		$locked_session = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE id = %d AND user_id = %d AND status = %s FOR UPDATE',
				$wpdb->prefix . 'gshoping_pos_register_sessions',
				(int) $session->id,
				get_current_user_id(),
				'open'
			)
		);
		if ( ! $locked_session ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_pos_session_required', __( 'Open your register before parking a sale.', 'gshoping' ) );
		}
		$inserted = $wpdb->insert(
			$wpdb->prefix . 'gshoping_pos_parked_sales',
			array(
				'session_id'     => (int) $session->id,
				'user_id'        => get_current_user_id(),
				'label'          => sanitize_text_field( $label ),
				'cart_data'      => wp_json_encode( $clean_items ),
				'discount_type'  => $discount_type,
				'discount_value' => $discount_value,
				'status'         => 'parked',
				'created_at'     => current_time( 'mysql', true ),
				'updated_at'     => current_time( 'mysql', true ),
			),
			array( '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
		if ( ! $inserted ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_pos_park_failed', __( 'Could not park this sale.', 'gshoping' ) );
		}
		$parked_id = (int) $wpdb->insert_id;
		if ( false === $wpdb->query( 'COMMIT' ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_pos_transaction_commit_failed', __( 'The register transaction could not be committed. Check the register before retrying.', 'gshoping' ) );
		}
		Gshoping_Audit::record( 'pos_sale_parked', 'pos_parked_sale', $parked_id, array( 'session_id' => (int) $session->id ) );
		return $parked_id;
	}

	/**
	 * List parked sales belonging to the current user's open session.
	 *
	 * @return array
	 */
	public static function get_parked_sales() {
		global $wpdb;
		$session = self::get_active_session();
		if ( ! current_user_can( 'gshoping_use_pos' ) || ! $session ) {
			return array();
		}
		return $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, label, created_at FROM %i WHERE session_id = %d AND user_id = %d AND status = %s ORDER BY id DESC LIMIT 50',
				$wpdb->prefix . 'gshoping_pos_parked_sales',
				(int) $session->id,
				get_current_user_id(),
				'parked'
			),
			ARRAY_A
		);
	}

	/**
	 * Resume a parked sale once, for its owning cashier and active session.
	 *
	 * @param int $parked_id Parked sale ID.
	 * @return array|WP_Error
	 */
	public static function resume_parked_sale( $parked_id ) {
		global $wpdb;
		$session = self::get_active_session();
		if ( ! current_user_can( 'gshoping_use_pos' ) || ! $session ) {
			return new WP_Error( 'gshoping_pos_session_required', __( 'Open your register before resuming a sale.', 'gshoping' ) );
		}
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return new WP_Error( 'gshoping_pos_transaction_failed', __( 'Could not start the register transaction. Try again.', 'gshoping' ) );
		}
		$locked_session = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE id = %d AND user_id = %d AND status = %s FOR UPDATE',
				$wpdb->prefix . 'gshoping_pos_register_sessions',
				(int) $session->id,
				get_current_user_id(),
				'open'
			)
		);
		if ( ! $locked_session ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_pos_session_required', __( 'Open your register before resuming a sale.', 'gshoping' ) );
		}
		$table = $wpdb->prefix . 'gshoping_pos_parked_sales';
		$parked = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %d AND session_id = %d AND user_id = %d AND status = %s',
				$table,
				absint( $parked_id ),
				(int) $session->id,
				get_current_user_id(),
				'parked'
			) . ' FOR UPDATE'
		);
		if ( ! $parked ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_pos_parked_missing', __( 'This parked sale is no longer available.', 'gshoping' ) );
		}
		$items = json_decode( $parked->cart_data, true );
		if ( ! is_array( $items ) || empty( $items ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_pos_parked_corrupt', __( 'This parked sale could not be restored.', 'gshoping' ) );
		}
		foreach ( $items as $line ) {
			$product_id   = isset( $line['product_id'] ) ? absint( $line['product_id'] ) : 0;
			$variation_id = isset( $line['variation_id'] ) ? absint( $line['variation_id'] ) : 0;
			$product      = wc_get_product( $variation_id ? $variation_id : $product_id );
			if ( ! $product || ! $product->exists() || ! $product->is_purchasable() ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'gshoping_pos_parked_product_missing', __( 'A product in this parked sale is no longer available.', 'gshoping' ) );
			}
		}
		$updated = $wpdb->update(
			$table,
			array(
				'status'     => 'resumed',
				'resumed_at' => current_time( 'mysql', true ),
				'updated_at' => current_time( 'mysql', true ),
			),
			array(
				'id'         => (int) $parked->id,
				'status'     => 'parked',
				'user_id'    => get_current_user_id(),
				'session_id' => (int) $session->id,
			),
			array( '%s', '%s', '%s' ),
			array( '%d', '%s', '%d', '%d' )
		);
		if ( 1 !== $updated ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_pos_parked_replay', __( 'This parked sale has already been resumed.', 'gshoping' ) );
		}
		if ( false === $wpdb->query( 'COMMIT' ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_pos_transaction_commit_failed', __( 'The register transaction could not be committed. Check the register before retrying.', 'gshoping' ) );
		}
		Gshoping_Audit::record( 'pos_sale_resumed', 'pos_parked_sale', (int) $parked->id, array( 'session_id' => (int) $session->id ) );
		return array(
			'id'             => (int) $parked->id,
			'label'          => $parked->label,
			'items'          => $items,
			'discount_type'  => $parked->discount_type,
			'discount_value' => $parked->discount_value,
		);
	}

	/**
	 * Close the current user's register and reconcile expected cash.
	 *
	 * @param string $counted_cash Physical cash counted at closing.
	 * @param string $note Optional closing note.
	 * @return array|WP_Error
	 */
	private static function close_register_session_unlocked( $counted_cash, $note = '' ) {
		global $wpdb;
		$session = self::get_active_session();
		if ( ! current_user_can( 'gshoping_use_pos' ) || ! $session ) {
			return new WP_Error( 'gshoping_pos_session_required', __( 'There is no open register session to close.', 'gshoping' ) );
		}
		$counted_cash = wc_format_decimal( $counted_cash, 2 );
		if ( ! is_numeric( $counted_cash ) || (float) $counted_cash < 0 ) {
			return new WP_Error( 'gshoping_pos_invalid_counted_cash', __( 'Enter a valid counted cash amount.', 'gshoping' ) );
		}
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return new WP_Error( 'gshoping_pos_transaction_failed', __( 'Could not start the register transaction. Try again.', 'gshoping' ) );
		}
		$locked_session = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %d AND user_id = %d AND status = %s FOR UPDATE',
				$wpdb->prefix . 'gshoping_pos_register_sessions',
				(int) $session->id,
				get_current_user_id(),
				'open'
			)
		);
		if ( ! $locked_session ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_pos_session_required', __( 'There is no open register session to close.', 'gshoping' ) );
		}
		$session = $locked_session;
		$pending_parked = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE session_id = %d AND status = %s',
				$wpdb->prefix . 'gshoping_pos_parked_sales',
				(int) $session->id,
				'parked'
			)
		);
		if ( $pending_parked > 0 ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_pos_parked_sales_pending', __( 'Resume all parked sales before closing this register.', 'gshoping' ) );
		}
		$order_ids = wc_get_orders(
			array(
				'limit'      => -1,
				'return'     => 'ids',
				'status'     => array( 'processing', 'completed' ),
				'meta_key'   => '_gshoping_pos_register_session_id',
				'meta_value' => (string) $session->id,
			)
		);
		$cash_sales = 0.0;
		foreach ( $order_ids as $order_id ) {
			$order   = wc_get_order( $order_id );
			$tenders = $order ? $order->get_meta( '_gshoping_pos_tenders', true ) : array();
			if ( is_array( $tenders ) ) {
				foreach ( $tenders as $tender ) {
					if ( isset( $tender['method'], $tender['amount'] ) && 'cash' === $tender['method'] ) {
						$cash_sales += (float) $tender['amount'];
					}
				}
			}
		}
		$cash_refunds = (float) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COALESCE(SUM(amount), 0.00) FROM %i WHERE session_id = %d AND refund_method = %s',
				$wpdb->prefix . 'gshoping_pos_returns',
				(int) $session->id,
				'cash'
			)
		);
		$expected_cash = (float) $session->opening_cash + $cash_sales - $cash_refunds;
		$difference    = (float) $counted_cash - $expected_cash;
		$updated = $wpdb->update(
			$wpdb->prefix . 'gshoping_pos_register_sessions',
			array(
				'expected_cash'   => wc_format_decimal( $expected_cash, 2 ),
				'counted_cash'    => wc_format_decimal( $counted_cash, 2 ),
				'cash_difference' => wc_format_decimal( $difference, 2 ),
				'status'          => 'closed',
				'closed_at'       => current_time( 'mysql', true ),
				'close_note'      => sanitize_textarea_field( $note ),
			),
			array(
				'id'      => (int) $session->id,
				'user_id' => get_current_user_id(),
				'status'  => 'open',
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s' ),
			array( '%d', '%d', '%s' )
		);
		if ( 1 !== $updated ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_pos_session_close_failed', __( 'Could not close the register session.', 'gshoping' ) );
		}
		if ( false === $wpdb->query( 'COMMIT' ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'gshoping_pos_transaction_commit_failed', __( 'The register transaction could not be committed. Check the register before retrying.', 'gshoping' ) );
		}
		Gshoping_Audit::record(
			'pos_register_closed',
			'pos_register_session',
			(int) $session->id,
			array(
				'expected_cash'   => wc_format_decimal( $expected_cash, 2 ),
				'counted_cash'    => wc_format_decimal( $counted_cash, 2 ),
				'cash_difference' => wc_format_decimal( $difference, 2 ),
			)
		);
		return array(
			'session_id'      => (int) $session->id,
			'cash_sales'      => wc_format_decimal( $cash_sales, 2 ),
			'cash_refunds'    => wc_format_decimal( $cash_refunds, 2 ),
			'expected_cash'   => wc_format_decimal( $expected_cash, 2 ),
			'counted_cash'    => wc_format_decimal( $counted_cash, 2 ),
			'cash_difference' => wc_format_decimal( $difference, 2 ),
		);
	}

	/**
	 * Close a register only after any in-flight POS checkout has finished.
	 *
	 * @param string $counted_cash Physical cash counted at closing.
	 * @param string $note Optional closing note.
	 * @return array|WP_Error
	 */
	public static function close_register_session( $counted_cash, $note = '' ) {
		global $wpdb;
		$session = self::get_active_session();
		if ( ! $session ) {
			return self::close_register_session_unlocked( $counted_cash, $note );
		}
		$lock_name = self::register_lock_name( $session->id );
		$locked = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock_name ) );
		if ( 1 !== $locked ) {
			return new WP_Error( 'gshoping_pos_register_busy', __( 'A sale is still being processed. Wait a moment and close the register again.', 'gshoping' ) );
		}
		try {
			return self::close_register_session_unlocked( $counted_cash, $note );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
		}
	}

	/**
	 * Complete a POS sale through WooCommerce and the shared stock ledger.
	 *
	 * @param array  $items Cart lines.
	 * @param string $payment_method Payment type.
	 * @param string $cash_received Cash physically received for cash tender.
	 * @param string $discount_type none, fixed or percent.
	 * @param string $discount_value Discount amount or percentage.
	 * @param array  $split_payments Optional tender rows with method and amount.
	 * @return array|WP_Error
	 */
	/**
	 * Serialize checkout with register close so cash reconciliation cannot miss a sale.
	 *
	 * @param array  $items Cart lines.
	 * @param string $payment_method Payment type.
	 * @param string $cash_received Cash physically received.
	 * @param string $discount_type Discount type.
	 * @param string $discount_value Discount value.
	 * @param array  $split_payments Split tender rows.
	 * @param string $request_key Browser-generated checkout request key.
	 * @return array|WP_Error
	 */
	public static function checkout( $items, $payment_method, $cash_received = '', $discount_type = 'none', $discount_value = '', $split_payments = array(), $request_key = '' ) {
		global $wpdb;
		$session = self::get_active_session();
		if ( ! $session ) {
			return self::checkout_unlocked( $items, $payment_method, $cash_received, $discount_type, $discount_value, $split_payments, $request_key );
		}
		$lock_name = self::register_lock_name( $session->id );
		$locked = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock_name ) );
		if ( 1 !== $locked ) {
			return new WP_Error( 'gshoping_pos_register_busy', __( 'The register is processing another operation. Wait a moment and try again.', 'gshoping' ) );
		}
		try {
			return self::checkout_unlocked( $items, $payment_method, $cash_received, $discount_type, $discount_value, $split_payments, $request_key );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
		}
	}

	/**
	 * Build a short, connection-scoped MySQL advisory lock name per register.
	 *
	 * @param int $session_id Register session ID.
	 * @return string
	 */
	private static function register_lock_name( $session_id ) {
		return 'gshoping_pos_' . substr( hash( 'sha256', (string) absint( $session_id ) ), 0, 40 );
	}

	/**
	 * Make POS checkout requests idempotent across browser/network retries.
	 *
	 * @param array  $items Cart lines.
	 * @param string $payment_method Payment type.
	 * @param string $cash_received Cash physically received.
	 * @param string $discount_type Discount type.
	 * @param string $discount_value Discount value.
	 * @param array  $split_payments Split tender rows.
	 * @param string $request_key Browser-generated checkout request key.
	 * @return array|WP_Error
	 */
	private static function checkout_unlocked( $items, $payment_method, $cash_received = '', $discount_type = 'none', $discount_value = '', $split_payments = array(), $request_key = '' ) {
		global $wpdb;

		$request_key = sanitize_text_field( $request_key );
		if ( '' === $request_key ) {
			return self::checkout_without_request_key( $items, $payment_method, $cash_received, $discount_type, $discount_value, $split_payments );
		}
		if ( strlen( $request_key ) > 160 || ! preg_match( '/^[A-Za-z0-9._:-]+$/', $request_key ) ) {
			return new WP_Error( 'gshoping_pos_invalid_request_key', __( 'The checkout request key is invalid. Refresh the POS screen and try again.', 'gshoping' ) );
		}

		$table = $wpdb->prefix . 'gshoping_pos_sale_requests';
		$user_id = get_current_user_id();
		$payload = array(
			'items' => $items,
			'payment_method' => sanitize_key( $payment_method ),
			'cash_received' => wc_format_decimal( $cash_received, 2 ),
			'discount_type' => sanitize_key( $discount_type ),
			'discount_value' => wc_format_decimal( $discount_value, 2 ),
			'split_payments' => $split_payments,
		);
		$payload_hash = hash( 'sha256', wp_json_encode( $payload ) );
		$inserted = $wpdb->insert(
			$table,
			array(
				'request_key' => $request_key,
				'user_id' => $user_id,
				'payload_hash' => $payload_hash,
				'status' => 'processing',
				'order_id' => 0,
				'result_json' => '',
				'created_at' => current_time( 'mysql', true ),
				'updated_at' => current_time( 'mysql', true ),
			),
			array( '%s', '%d', '%s', '%s', '%d', '%s', '%s', '%s' )
		);
		if ( false === $inserted ) {
			$existing = $wpdb->get_row(
				$wpdb->prepare( 'SELECT * FROM %i WHERE request_key = %s', $table, $request_key )
			);
			if ( ! $existing || (int) $existing->user_id !== $user_id || ! hash_equals( (string) $existing->payload_hash, $payload_hash ) ) {
				return new WP_Error( 'gshoping_pos_checkout_key_conflict', __( 'This checkout key was already used with different sale details. Start a new checkout.', 'gshoping' ) );
			}
			if ( 'recovery_review' === $existing->status ) {
				return new WP_Error( 'gshoping_pos_checkout_stock_recovery_review', __( 'A previous attempt already restored some or all of this sale stock. Do not retry this request; review the pending order and stock movements, then start a new checkout only after reconciliation.', 'gshoping' ) );
			}
			if ( 'completed' !== $existing->status || '' === $existing->result_json ) {
				$recovered_orders = wc_get_orders(
					array(
						'limit' => 2,
						'created_via' => 'gshoping_pos',
						'meta_query' => array(
							'relation' => 'AND',
							array(
								'key'   => '_gshoping_pos_checkout_request_key',
								'value' => $request_key,
							),
							array(
								'key'   => '_gshoping_pos_checkout_payload_hash',
								'value' => $payload_hash,
							),
						),
					)
				);
				$recovered_order = ! empty( $recovered_orders ) ? $recovered_orders[0] : false;
				$stock_batch_exists = $recovered_order instanceof WC_Order
					? (bool) $wpdb->get_var(
						$wpdb->prepare(
							'SELECT batch_key FROM %i WHERE batch_key = %s LIMIT 1',
							$wpdb->prefix . 'gshoping_stock_batches',
							'pos-order-' . $recovered_order->get_id()
						)
					)
					: false;
				if ( $recovered_order instanceof WC_Order && $stock_batch_exists && in_array( $recovered_order->get_status(), array( 'pending', 'processing' ), true ) ) {
					$recovery_movement_exists = (bool) $wpdb->get_var(
						$wpdb->prepare(
							'SELECT id FROM %i WHERE reference_type = %s AND reference_id = %d AND movement_type = %s LIMIT 1',
							$wpdb->prefix . 'gshoping_stock_movements',
							'pos_recovery',
							$recovered_order->get_id(),
							'sale_return'
						)
					);
					if ( $recovery_movement_exists ) {
						$wpdb->update(
							$table,
							array(
								'status'     => 'recovery_review',
								'order_id'   => $recovered_order->get_id(),
								'updated_at' => current_time( 'mysql', true ),
							),
							array(
								'request_key' => $request_key,
								'user_id'     => $user_id,
							),
							array( '%s', '%d', '%s' ),
							array( '%s', '%d' )
						);
						$recovered_order->add_order_note( __( 'A retry was stopped because stock recovery movements already exist. Review recovered quantities before creating a new sale.', 'gshoping' ) );
						Gshoping_Audit::record(
							'pos_checkout_recovery_review',
							'order',
							$recovered_order->get_id(),
							array( 'request_key_hash' => hash( 'sha256', $request_key ) )
						);
						return new WP_Error( 'gshoping_pos_checkout_stock_recovery_review', __( 'This sale already has stock recovery movements. It was not finalized again; review the pending order and stock ledger before starting a new checkout.', 'gshoping' ) );
					}
					if ( 'pending' === $recovered_order->get_status() ) {
						$recovered_order->update_status( 'processing', __( 'POS sale recovered after confirming its committed stock batch.', 'gshoping' ), true );
						$recovered_order = wc_get_order( $recovered_order->get_id() );
					}
					if ( ! $recovered_order || 'processing' !== $recovered_order->get_status() ) {
						return new WP_Error( 'gshoping_pos_checkout_recovery_status_failed', __( 'The sale stock is recorded, but the order status needs review.', 'gshoping' ) );
					}
					$recovered_order->update_meta_data( '_gshoping_pos_stock_recorded', 'yes' );
					$recovered_order->save();
					$journal_id = Gshoping_Accounting::post_pos_sale( $recovered_order->get_id() );
					$accounting_warning = is_wp_error( $journal_id );
					if ( $accounting_warning ) {
						$recovered_order->update_meta_data( '_gshoping_accounting_post_error', $journal_id->get_error_code() );
					} else {
						$recovered_order->delete_meta_data( '_gshoping_accounting_post_error' );
					}
					$recovered_order->save();
					$recovered_result = self::build_checkout_result( $recovered_order, $accounting_warning ? 0 : (int) $journal_id, $accounting_warning );
					$recovered_update = $wpdb->update(
						$table,
						array(
							'status'      => 'completed',
							'order_id'    => $recovered_order->get_id(),
							'result_json' => wp_json_encode( $recovered_result ),
							'updated_at'  => current_time( 'mysql', true ),
						),
						array(
							'request_key' => $request_key,
							'user_id'     => $user_id,
						),
						array( '%s', '%d', '%s', '%s' ),
						array( '%s', '%d' )
					);
					if ( false === $recovered_update ) {
						return new WP_Error( 'gshoping_pos_checkout_recovery_save_failed', __( 'The sale exists, but its retry receipt could not be saved. Check the order list.', 'gshoping' ) );
					}
					return $recovered_result;
				}
				return new WP_Error( 'gshoping_pos_checkout_in_progress', __( 'This sale request is still being processed. Wait a moment and check the order before trying again.', 'gshoping' ) );
			}
			$result = json_decode( $existing->result_json, true );
			if ( ! is_array( $result ) || empty( $result['order_id'] ) ) {
				return new WP_Error( 'gshoping_pos_checkout_result_unavailable', __( 'The previous sale was recorded but its receipt data needs review. Check the order list.', 'gshoping' ) );
			}
			return $result;
		}

		$result = self::checkout_without_request_key( $items, $payment_method, $cash_received, $discount_type, $discount_value, $split_payments, $request_key, $payload_hash );
		if ( is_wp_error( $result ) ) {
			if ( 'gshoping_pos_finalize_failed' !== $result->get_error_code() ) {
				$wpdb->delete(
					$table,
					array(
						'request_key' => $request_key,
						'user_id'     => $user_id,
					),
					array( '%s', '%d' )
				);
			}
			return $result;
		}
		$updated = $wpdb->update(
			$table,
			array(
				'status' => 'completed',
				'order_id' => (int) $result['order_id'],
				'result_json' => wp_json_encode( $result ),
				'updated_at' => current_time( 'mysql', true ),
			),
			array(
				'request_key' => $request_key,
				'user_id' => $user_id,
			),
			array( '%s', '%d', '%s', '%s' ),
			array( '%s', '%d' )
		);
		if ( false === $updated ) {
			return new WP_Error( 'gshoping_pos_checkout_receipt_save_failed', __( 'The sale may be complete, but its retry receipt could not be saved. Check the order list before retrying.', 'gshoping' ) );
		}
		return $result;
	}

	/**
	 * Execute a POS sale after the request key has been claimed.
	 *
	 * @param array  $items Cart lines.
	 * @param string $payment_method Payment type.
	 * @param string $cash_received Cash physically received.
	 * @param string $discount_type Discount type.
	 * @param string $discount_value Discount value.
	 * @param array  $split_payments Split tender rows.
	 * @param string $request_key Claimed checkout request key.
	 * @param string $payload_hash Hash of the normalized checkout payload.
	 * @return array|WP_Error
	 */
	private static function checkout_without_request_key( $items, $payment_method, $cash_received = '', $discount_type = 'none', $discount_value = '', $split_payments = array(), $request_key = '', $payload_hash = '' ) {
		global $wpdb;

		if ( ! current_user_can( 'gshoping_use_pos' ) ) {
			return new WP_Error( 'gshoping_pos_forbidden', __( 'You are not allowed to complete POS sales.', 'gshoping' ) );
		}
		$active_session = self::get_active_session();
		if ( ! $active_session ) {
			return new WP_Error( 'gshoping_pos_session_required', __( 'Open your register before completing a sale.', 'gshoping' ) );
		}
		$payment_method = sanitize_key( $payment_method );
		if ( ! in_array( $payment_method, array( 'cash', 'card', 'bank_transfer', 'other', 'split' ), true ) ) {
			return new WP_Error( 'gshoping_pos_invalid_payment', __( 'Select a valid payment method.', 'gshoping' ) );
		}
		if ( ! is_array( $items ) || empty( $items ) || count( $items ) > 100 ) {
			return new WP_Error( 'gshoping_pos_invalid_cart', __( 'The cart must contain between 1 and 100 items.', 'gshoping' ) );
		}

		$branch_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE code = %s AND is_active = 1 LIMIT 1',
				$wpdb->prefix . 'gshoping_branches',
				'MAIN'
			)
		);
		if ( ! $branch_id ) {
			return new WP_Error( 'gshoping_pos_no_store', __( 'No active Main Store is configured.', 'gshoping' ) );
		}

		$order = wc_create_order(
			array(
				'status'     => 'pending',
				'created_via' => 'gshoping_pos',
			)
		);
		if ( is_wp_error( $order ) || ! $order instanceof WC_Order ) {
			return new WP_Error( 'gshoping_pos_order_failed', __( 'Could not create the sale order.', 'gshoping' ) );
		}

		if ( '' !== $request_key ) {
			$order->update_meta_data( '_gshoping_pos_checkout_request_key', $request_key );
			$order->update_meta_data( '_gshoping_pos_checkout_payload_hash', $payload_hash );
			$order->save();
		}

		$sale_items = array();
		foreach ( $items as $line ) {
			$product_id   = isset( $line['product_id'] ) ? absint( $line['product_id'] ) : 0;
			$variation_id = isset( $line['variation_id'] ) ? absint( $line['variation_id'] ) : 0;
			$quantity     = isset( $line['quantity'] ) ? wc_format_decimal( $line['quantity'], 6 ) : '';
			$product      = $variation_id ? wc_get_product( $variation_id ) : wc_get_product( $product_id );

			if ( ! $product || ! $product->exists() || ! $product->is_purchasable() || ! is_numeric( $quantity ) || (float) $quantity <= 0 || (float) $quantity > 100000 ) {
				$order->delete( true );
				return new WP_Error( 'gshoping_pos_invalid_line', __( 'A cart item is invalid or no longer available.', 'gshoping' ) );
			}
			if ( $variation_id && ( $product->get_parent_id() !== $product_id || ! $product->is_type( 'variation' ) ) ) {
				$order->delete( true );
				return new WP_Error( 'gshoping_pos_invalid_variation', __( 'A selected product variation is invalid.', 'gshoping' ) );
			}
			if ( ! $variation_id && $product->is_type( 'variation' ) ) {
				$order->delete( true );
				return new WP_Error( 'gshoping_pos_invalid_product', __( 'Select a valid product.', 'gshoping' ) );
			}
			$added_product = $order->add_product( $product, (float) $quantity );
			if ( ! $added_product ) {
				$order->delete( true );
				return new WP_Error( 'gshoping_pos_add_item_failed', __( 'Could not add a cart item to the sale.', 'gshoping' ) );
			}
			$sale_items[] = array(
				'product_id'   => $variation_id ? $product->get_parent_id() : $product->get_id(),
				'variation_id' => $variation_id,
				'quantity'     => $quantity,
			);
		}

		$order->calculate_taxes();
		$order->calculate_totals( false );

		$discount_type  = sanitize_key( $discount_type );
		$discount_value = '' === $discount_value ? 0 : wc_format_decimal( $discount_value, 2 );
		if ( ! in_array( $discount_type, array( 'none', 'fixed', 'percent' ), true ) || ! is_numeric( $discount_value ) || (float) $discount_value < 0 || ( 'percent' === $discount_type && (float) $discount_value > 100 ) ) {
			$order->delete( true );
			return new WP_Error( 'gshoping_pos_invalid_discount', __( 'Enter a valid discount type and value.', 'gshoping' ) );
		}
		$discount_amount = 0.0;
		if ( 'none' !== $discount_type && (float) $discount_value > 0 ) {
			if ( ! current_user_can( 'gshoping_manage_purchases' ) ) {
				$order->delete( true );
				return new WP_Error( 'gshoping_pos_discount_forbidden', __( 'Only a shop manager can apply a manual discount.', 'gshoping' ) );
			}
			$discount_base   = (float) $order->get_subtotal();
			$discount_amount = 'percent' === $discount_type ? $discount_base * (float) $discount_value / 100 : (float) $discount_value;
			if ( $discount_amount <= 0 || $discount_amount > $discount_base ) {
				$order->delete( true );
				return new WP_Error( 'gshoping_pos_discount_too_large', __( 'Discount cannot exceed the items subtotal.', 'gshoping' ) );
			}
			$discounted_subtotal = 0.0;
			foreach ( $order->get_items( 'line_item' ) as $order_item ) {
				$line_subtotal = (float) $order_item->get_subtotal();
				$line_discount = $discount_amount * $line_subtotal / $discount_base;
				$new_line_total = max( 0, $line_subtotal - $line_discount );
				$order_item->set_total( wc_format_decimal( $new_line_total, wc_get_price_decimals() ) );
				$order_item->save();
				$discounted_subtotal += $line_subtotal - $new_line_total;
			}
			$discount_amount = $discounted_subtotal;
			$order->calculate_taxes();
			$order->calculate_totals( false );
		}
		$total         = (float) $order->get_total();
		$cash_received = '' === $cash_received ? 0 : wc_format_decimal( $cash_received, 2 );
		if ( ! is_numeric( $cash_received ) || (float) $cash_received < 0 ) {
			$order->delete( true );
			return new WP_Error( 'gshoping_pos_invalid_cash', __( 'Enter a valid cash received amount.', 'gshoping' ) );
		}
		$cash_received = (float) $cash_received;
		$change        = 0.0;
		$method_titles = array(
			'cash'          => __( 'Cash', 'gshoping' ),
			'card'          => __( 'Card', 'gshoping' ),
			'bank_transfer' => __( 'Bank transfer', 'gshoping' ),
			'other'         => __( 'Other', 'gshoping' ),
			'split'         => __( 'Split payment', 'gshoping' ),
		);
		if ( 'split' === $payment_method ) {
			if ( ! is_array( $split_payments ) || count( $split_payments ) < 2 || count( $split_payments ) > 4 ) {
				$order->delete( true );
				return new WP_Error( 'gshoping_pos_invalid_split', __( 'Split payment needs between two and four tender lines.', 'gshoping' ) );
			}
			$normalized_tenders = array();
			$tender_total       = 0.0;
			$cash_due           = 0.0;
			foreach ( $split_payments as $tender ) {
				$method = isset( $tender['method'] ) ? sanitize_key( $tender['method'] ) : '';
				$amount = isset( $tender['amount'] ) ? wc_format_decimal( $tender['amount'], 2 ) : '';
				if ( ! isset( $method_titles[ $method ] ) || ! is_numeric( $amount ) || (float) $amount <= 0 ) {
					$order->delete( true );
					return new WP_Error( 'gshoping_pos_invalid_split_line', __( 'Each split payment needs a valid method and positive amount.', 'gshoping' ) );
				}
				$tender_total += (float) $amount;
				if ( 'cash' === $method ) {
					$cash_due += (float) $amount;
				}
				$normalized_tenders[] = array(
					'method' => $method,
					'amount' => wc_format_decimal( $amount, 2 ),
				);
			}
			if ( abs( $tender_total - $total ) > 0.009 ) {
				$order->delete( true );
				return new WP_Error( 'gshoping_pos_split_mismatch', __( 'Split payment amounts must equal the final sale total.', 'gshoping' ) );
			}
			if ( $cash_received + 0.00001 < $cash_due || ( $cash_due <= 0 && $cash_received > 0 ) ) {
				$order->delete( true );
				return new WP_Error( 'gshoping_pos_split_cash', __( 'Cash received must cover the cash portion only.', 'gshoping' ) );
			}
			$change = $cash_received - $cash_due;
		} else {
			$normalized_tenders = array(
				array(
					'method' => $payment_method,
					'amount' => wc_format_decimal( $total, 2 ),
				),
			);
			if ( 'cash' === $payment_method ) {
				if ( $cash_received + 0.00001 < $total ) {
					$order->delete( true );
					return new WP_Error( 'gshoping_pos_cash_short', __( 'Cash received is less than the sale total.', 'gshoping' ) );
				}
				$change = $cash_received - $total;
			} elseif ( $cash_received > 0 ) {
				$order->delete( true );
				return new WP_Error( 'gshoping_pos_cash_not_allowed', __( 'Cash received is only used for cash payments.', 'gshoping' ) );
			}
		}
		$order->set_payment_method( 'gshoping_pos' );
		$order->set_payment_method_title( 'POS - ' . ( 'split' === $payment_method ? __( 'Split payment', 'gshoping' ) : $method_titles[ $payment_method ] ) );
		$order->update_meta_data( '_gshoping_pos_register_session_id', (int) $active_session->id );
		$order->update_meta_data( '_gshoping_pos_payment_method', $payment_method );
		$order->update_meta_data( '_gshoping_pos_tenders', $normalized_tenders );
		$order->update_meta_data( '_gshoping_pos_discount_type', $discount_type );
		$order->update_meta_data( '_gshoping_pos_discount_amount', wc_format_decimal( $discount_amount, 2 ) );
		$order->update_meta_data( '_gshoping_pos_cash_received', wc_format_decimal( $cash_received, 2 ) );
		$order->update_meta_data( '_gshoping_pos_change', wc_format_decimal( $change, 2 ) );
		$order->save();

		$stock_result = Gshoping_Inventory::record_sale_batch( $branch_id, $sale_items, 'pos-order-' . $order->get_id(), 'pos_order', $order->get_id() );
		if ( is_wp_error( $stock_result ) ) {
			$order->delete( true );
			return $stock_result;
		}

		// The stock batch and its movements commit atomically; only then mark stock as recorded.
		$order->update_meta_data( '_gshoping_pos_stock_recorded', 'yes' );
		$order->save();

		$pos_order_id = $order->get_id();
		/* translators: %s: cashier payment method. */
		$order->update_status( 'processing', sprintf( __( 'POS sale completed. Payment: %s. Stock ledger updated.', 'gshoping' ), $method_titles[ $payment_method ] ), true );
		$order = wc_get_order( $pos_order_id );
		if ( ! $order || ! in_array( $order->get_status(), array( 'processing', 'completed' ), true ) ) {
			$recovery_failed = false;
			foreach ( $sale_items as $sale_item ) {
				$recovery = Gshoping_Inventory::record_pos_recovery_movement(
					$pos_order_id,
					$branch_id,
					$sale_item['product_id'],
					$sale_item['variation_id'],
					$sale_item['quantity']
				);
				if ( is_wp_error( $recovery ) ) {
					$recovery_failed = true;
					Gshoping_Audit::record(
						'pos_stock_recovery_failed',
						'order',
						$pos_order_id,
						array( 'error_code' => $recovery->get_error_code() )
					);
				}
			}
			if ( $recovery_failed && $order ) {
				$order->add_order_note( __( 'Automatic stock recovery was incomplete. Review this order and its stock movements before further action.', 'gshoping' ) );
			}
			return new WP_Error( 'gshoping_pos_finalize_failed', __( 'The sale could not be finalized. Review the order and stock movements.', 'gshoping' ) );
		}

		$accounting_journal_id = Gshoping_Accounting::post_pos_sale( $order->get_id() );
		$accounting_warning = is_wp_error( $accounting_journal_id );
		if ( $accounting_warning ) {
			$accounting_error_code = $accounting_journal_id->get_error_code();
			$order->update_meta_data( '_gshoping_accounting_post_error', $accounting_error_code );
			/* translators: %s: Accounting posting error code. */
			$order->add_order_note( sprintf( __( 'POS sale completed, but its accounting journal needs review. Error code: %s', 'gshoping' ), $accounting_error_code ) );
			$order->save();
			Gshoping_Audit::record(
				'pos_accounting_post_failed',
				'order',
				$order->get_id(),
				array( 'error_code' => $accounting_error_code )
			);
		} else {
			$accounting_journal_id = (int) $accounting_journal_id;
			if ( 'yes' === $order->get_meta( '_gshoping_accounting_cost_warning', true ) ) {
				$order->add_order_note( __( 'Some sold stock had incomplete cost history. Revenue was posted, but COGS was not fully posted; reconcile stock costs before relying on profit reports.', 'gshoping' ) );
				$order->save();
			}
		}

		Gshoping_Audit::record(
			'pos_sale_completed',
			'order',
			$order->get_id(),
			array(
				'branch_id'      => $branch_id,
				'payment_method' => $payment_method,
				'discount'       => wc_format_decimal( $discount_amount, 2 ),
				'tenders'        => $normalized_tenders,
				'total'          => wc_format_decimal( $total, 2 ),
			)
		);
		return self::build_checkout_result( $order, $accounting_warning ? 0 : $accounting_journal_id, $accounting_warning );
	}

	/**
	 * Rebuild the stable response for a completed POS order.
	 *
	 * @param WC_Order $order Completed POS order.
	 * @param int      $journal_id Posted accounting journal ID.
	 * @param bool     $accounting_warning Whether accounting needs review.
	 * @return array
	 */
	private static function build_checkout_result( $order, $journal_id, $accounting_warning ) {
		return array(
			'order_id'              => $order->get_id(),
			'order_number'          => $order->get_order_number(),
			'subtotal'              => wc_format_decimal( $order->get_subtotal(), 2 ),
			'tax'                   => wc_format_decimal( $order->get_total_tax(), 2 ),
			'total'                 => wc_format_decimal( $order->get_total(), 2 ),
			'change'                => wc_format_decimal( (float) $order->get_meta( '_gshoping_pos_change', true ), 2 ),
			'currency'              => get_woocommerce_currency(),
			'payment_method'        => (string) $order->get_meta( '_gshoping_pos_payment_method', true ),
			'accounting_journal_id' => $accounting_warning ? 0 : absint( $journal_id ),
			'accounting_warning'    => (bool) $accounting_warning,
			'accounting_cost_warning' => ! $accounting_warning && 'yes' === $order->get_meta( '_gshoping_accounting_cost_warning', true ),
			'discount'              => wc_format_decimal( (float) $order->get_meta( '_gshoping_pos_discount_amount', true ), 2 ),
			'tenders'               => is_array( $order->get_meta( '_gshoping_pos_tenders', true ) ) ? $order->get_meta( '_gshoping_pos_tenders', true ) : array(),
			'receipt_url'           => wp_nonce_url(
				add_query_arg(
					array(
						'action'   => 'gshoping_pos_print_receipt',
						'order_id' => $order->get_id(),
					),
					admin_url( 'admin-post.php' )
				),
				'gshoping_pos_receipt_' . $order->get_id()
			),
		);
	}

	/**
	 * Build a printable, non-tax-invoice receipt
			'order_number'   => $order->get_order_number(),
			'subtotal'       => wc_format_decimal( $order->get_subtotal(), 2 ),
			'tax'            => wc_format_decimal( $order->get_total_tax(), 2 ),
			'total'          => wc_format_decimal( $order->get_total(), 2 ),
			'change'         => wc_format_decimal( $change, 2 ),
			'currency'       => get_woocommerce_currency(),
			'payment_method'        => $payment_method,
			'accounting_journal_id' => $accounting_warning ? 0 : $accounting_journal_id,
			'accounting_warning'      => $accounting_warning,
			'accounting_cost_warning' => ! $accounting_warning && 'yes' === $order->get_meta( '_gshoping_accounting_cost_warning', true ),
			'discount'              => wc_format_decimal( $discount_amount, 2 ),
			'tenders'        => $normalized_tenders,
			'receipt_url'    => wp_nonce_url(
				add_query_arg(
					array(
						'action'   => 'gshoping_pos_print_receipt',
						'order_id' => $order->get_id(),
					),
					admin_url( 'admin-post.php' )
				),
				'gshoping_pos_receipt_' . $order->get_id()
			),
		);
	}

	/**
	 * Build a printable, non-tax-invoice receipt for a POS order.
	 *
	 * @param WC_Order $order Completed POS order.
	 * @return string
	 */
	public static function get_receipt_html( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return '';
		}

		$store_name = get_bloginfo( 'name' );
		$address_parts = array_filter(
			array(
				get_option( 'woocommerce_store_address', '' ),
				get_option( 'woocommerce_store_address_2', '' ),
				get_option( 'woocommerce_store_city', '' ),
				get_option( 'woocommerce_store_postcode', '' ),
			)
		);
		$store_address = implode( ', ', $address_parts );
		$currency      = $order->get_currency();
		$tenders       = $order->get_meta( '_gshoping_pos_tenders', true );
		$method_labels = array(
			'cash'          => __( 'Cash', 'gshoping' ),
			'card'          => __( 'Card', 'gshoping' ),
			'bank_transfer' => __( 'Bank transfer', 'gshoping' ),
			'other'         => __( 'Other', 'gshoping' ),
		);
		/* translators: %s: WooCommerce order number. */
		$receipt_title = sprintf( __( 'Receipt %s', 'gshoping' ), $order->get_order_number() );

		ob_start();
		?>
		<!doctype html>
		<html lang="<?php echo esc_attr( determine_locale() ); ?>">
		<head>
			<meta charset="<?php echo esc_attr( get_bloginfo( 'charset' ) ); ?>">
			<meta name="viewport" content="width=device-width, initial-scale=1">
			<title><?php echo esc_html( $receipt_title ); ?></title>
			<style>
				*{box-sizing:border-box}body{font-family:Arial,sans-serif;color:#111;margin:0;padding:16px;font-size:13px}.receipt{width:100%;max-width:320px;margin:0 auto}.center{text-align:center}.muted{color:#555}.rule{border:0;border-top:1px dashed #777;margin:10px 0}table{width:100%;border-collapse:collapse}th,td{padding:4px 0;text-align:left;vertical-align:top}th:last-child,td:last-child{text-align:right}.totals td{padding:3px 0}.grand{font-size:17px;font-weight:bold}.actions{text-align:center;margin:18px auto}.actions button{padding:9px 18px;font-size:15px}@media print{body{padding:0}.receipt{max-width:none;width:80mm}.actions{display:none}}@page{margin:4mm}
			</style>
		</head>
		<body>
			<main class="receipt">
				<header class="center">
					<h2><?php echo esc_html( $store_name ); ?></h2>
					<?php if ( $store_address ) : ?>
						<p><?php echo esc_html( $store_address ); ?></p>
					<?php endif; ?>
					<p><strong><?php echo esc_html__( 'SALES RECEIPT', 'gshoping' ); ?></strong></p>
					<p class="muted"><?php echo esc_html__( 'Not an IRD/CBMS tax invoice', 'gshoping' ); ?></p>
				</header>
				<hr class="rule">
				<p><?php echo esc_html__( 'Receipt', 'gshoping' ); ?>: #<?php echo esc_html( $order->get_order_number() ); ?><br>
				<?php echo esc_html__( 'Date', 'gshoping' ); ?>: <?php echo esc_html( $order->get_date_created() ? wc_format_datetime( $order->get_date_created() ) : '' ); ?></p>
				<hr class="rule">
				<table>
					<thead><tr><th><?php echo esc_html__( 'Item', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Qty', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Total', 'gshoping' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( $order->get_items( 'line_item' ) as $item ) : ?>
						<tr>
							<td><?php echo esc_html( $item->get_name() ); ?></td>
							<td><?php echo esc_html( wc_format_decimal( $item->get_quantity(), 6 ) ); ?></td>
							<td><?php echo wp_kses_post( wc_price( (float) $item->get_total() + (float) $item->get_total_tax(), array( 'currency' => $currency ) ) ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<hr class="rule">
				<table class="totals">
					<tr><td><?php echo esc_html__( 'Subtotal', 'gshoping' ); ?></td><td><?php echo wp_kses_post( wc_price( $order->get_subtotal(), array( 'currency' => $currency ) ) ); ?></td></tr>
					<?php if ( (float) $order->get_discount_total() > 0 ) : ?>
						<tr><td><?php echo esc_html__( 'Discount', 'gshoping' ); ?></td><td>-<?php echo wp_kses_post( wc_price( $order->get_discount_total(), array( 'currency' => $currency ) ) ); ?></td></tr>
					<?php endif; ?>
					<tr><td><?php echo esc_html__( 'Tax', 'gshoping' ); ?></td><td><?php echo wp_kses_post( wc_price( $order->get_total_tax(), array( 'currency' => $currency ) ) ); ?></td></tr>
					<tr class="grand"><td><?php echo esc_html__( 'TOTAL', 'gshoping' ); ?></td><td><?php echo wp_kses_post( wc_price( $order->get_total(), array( 'currency' => $currency ) ) ); ?></td></tr>
				</table>
				<hr class="rule">
				<p><strong><?php echo esc_html__( 'Payment', 'gshoping' ); ?></strong></p>
				<?php if ( is_array( $tenders ) && ! empty( $tenders ) ) : ?>
					<table>
					<?php foreach ( $tenders as $tender ) : ?>
						<?php $tender_method = isset( $tender['method'] ) ? $tender['method'] : 'other'; ?>
						<tr><td><?php echo esc_html( isset( $method_labels[ $tender_method ] ) ? $method_labels[ $tender_method ] : $method_labels['other'] ); ?></td><td><?php echo wp_kses_post( wc_price( isset( $tender['amount'] ) ? (float) $tender['amount'] : 0, array( 'currency' => $currency ) ) ); ?></td></tr>
					<?php endforeach; ?>
					</table>
				<?php endif; ?>
				<?php if ( (float) $order->get_meta( '_gshoping_pos_cash_received', true ) > 0 ) : ?>
					<p><?php echo esc_html__( 'Cash received', 'gshoping' ); ?>: <?php echo wp_kses_post( wc_price( (float) $order->get_meta( '_gshoping_pos_cash_received', true ), array( 'currency' => $currency ) ) ); ?><br>
					<?php echo esc_html__( 'Change', 'gshoping' ); ?>: <?php echo wp_kses_post( wc_price( (float) $order->get_meta( '_gshoping_pos_change', true ), array( 'currency' => $currency ) ) ); ?></p>
				<?php endif; ?>
				<hr class="rule">
				<p class="center"><?php echo esc_html__( 'Thank you for shopping with us!', 'gshoping' ); ?></p>
			</main>
			<div class="actions"><button type="button" onclick="window.print()"><?php echo esc_html__( 'Print receipt', 'gshoping' ); ?></button></div>
		</body>
		</html>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Render a protected receipt page for a POS sale.
	 */
	public static function render_receipt() {
		$order_id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0;
		check_admin_referer( 'gshoping_pos_receipt_' . $order_id );

		if ( ! current_user_can( 'gshoping_use_pos' ) ) {
			wp_die( esc_html__( 'You are not allowed to view POS receipts.', 'gshoping' ) );
		}

		$order = wc_get_order( $order_id );
		if ( ! $order || 'gshoping_pos' !== $order->get_created_via() || 'yes' !== $order->get_meta( '_gshoping_pos_stock_recorded', true ) ) {
			wp_die( esc_html__( 'The requested POS receipt could not be found.', 'gshoping' ) );
		}

		nocache_headers();
		header( 'Content-Type: text/html; charset=' . get_bloginfo( 'charset' ) );
		echo self::get_receipt_html( $order ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Receipt HTML is escaped field by field.
		exit;
	}

	/**
	 * Open the current cashier's register through AJAX.
	 */
	public static function ajax_open_session() {
		check_ajax_referer( 'gshoping_pos_lookup', 'nonce' );
		$opening_cash = isset( $_POST['opening_cash'] ) ? wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['opening_cash'] ) ), 2 ) : '';
		$result       = self::open_register_session( $opening_cash );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}
		wp_send_json_success( array( 'session_id' => $result ) );
	}

	/**
	 * Close the current cashier's register through AJAX.
	 */
	public static function ajax_close_session() {
		check_ajax_referer( 'gshoping_pos_lookup', 'nonce' );
		$counted_cash = isset( $_POST['counted_cash'] ) ? wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['counted_cash'] ) ), 2 ) : '';
		$note         = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';
		$result       = self::close_register_session( $counted_cash, $note );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}
		wp_send_json_success( $result );
	}

	/**
	 * Save the current POS cart as a parked sale.
	 */
	public static function ajax_park_sale() {
		check_ajax_referer( 'gshoping_pos_lookup', 'nonce' );
		$items          = isset( $_POST['items'] ) ? json_decode( sanitize_text_field( wp_unslash( $_POST['items'] ) ), true ) : array();
		$discount_type  = isset( $_POST['discount_type'] ) ? sanitize_key( wp_unslash( $_POST['discount_type'] ) ) : 'none';
		$discount_value = isset( $_POST['discount_value'] ) ? wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['discount_value'] ) ), 2 ) : '';
		$label          = isset( $_POST['label'] ) ? sanitize_text_field( wp_unslash( $_POST['label'] ) ) : '';
		$result         = self::park_sale( $items, $discount_type, $discount_value, $label );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}
		wp_send_json_success( array( 'parked_id' => $result ) );
	}

	/**
	 * Return the current cashier's parked sales.
	 */
	public static function ajax_list_parked() {
		check_ajax_referer( 'gshoping_pos_lookup', 'nonce' );
		if ( ! current_user_can( 'gshoping_use_pos' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to use the POS.', 'gshoping' ) ), 403 );
		}
		wp_send_json_success( self::get_parked_sales() );
	}

	/**
	 * Resume a parked sale and hydrate its current product details.
	 */
	public static function ajax_resume_sale() {
		check_ajax_referer( 'gshoping_pos_lookup', 'nonce' );
		$parked_id = isset( $_POST['parked_id'] ) ? absint( $_POST['parked_id'] ) : 0;
		$result    = self::resume_parked_sale( $parked_id );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}
		$hydrated_items = array();
		foreach ( $result['items'] as $line ) {
			$product_id   = isset( $line['product_id'] ) ? absint( $line['product_id'] ) : 0;
			$variation_id = isset( $line['variation_id'] ) ? absint( $line['variation_id'] ) : 0;
			$product = wc_get_product( $variation_id ? $variation_id : $product_id );
			if ( ! $product || ! $product->exists() || ! $product->is_purchasable() ) {
				wp_send_json_error( array( 'message' => __( 'A product in this parked sale is no longer available.', 'gshoping' ) ), 409 );
			}
			$hydrated_items[] = array(
				'product_id'   => $product_id,
				'variation_id' => $variation_id,
				'name'         => $product->get_name(),
				'sku'          => (string) $product->get_sku(),
				'barcode'      => (string) $product->get_meta( '_gshoping_barcode', true ),
				'price'        => (string) $product->get_price(),
				'price_html'   => wp_strip_all_tags( wc_price( (float) $product->get_price() ) ),
				'stock'        => 0,
				'unit'         => (string) $product->get_meta( '_gshoping_unit', true ),
				'quantity'     => (float) $line['quantity'],
			);
		}
		$result['items'] = $hydrated_items;
		wp_send_json_success( $result );
	}

	/**
	 * Handle a protected POS checkout request.
	 */
	public static function ajax_checkout() {
		check_ajax_referer( 'gshoping_pos_lookup', 'nonce' );
		if ( ! current_user_can( 'gshoping_use_pos' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to complete POS sales.', 'gshoping' ) ), 403 );
		}
		$raw_items      = isset( $_POST['items'] ) ? sanitize_text_field( wp_unslash( $_POST['items'] ) ) : '';
		$items          = json_decode( $raw_items, true );
		$payment_method = isset( $_POST['payment_method'] ) ? sanitize_key( wp_unslash( $_POST['payment_method'] ) ) : '';
		$cash_received  = isset( $_POST['cash_received'] ) ? wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['cash_received'] ) ), 2 ) : '';
		$discount_type  = isset( $_POST['discount_type'] ) ? sanitize_key( wp_unslash( $_POST['discount_type'] ) ) : 'none';
		$discount_value = isset( $_POST['discount_value'] ) ? wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['discount_value'] ) ), 2 ) : '';
		$split_raw      = isset( $_POST['split_payments'] ) ? sanitize_text_field( wp_unslash( $_POST['split_payments'] ) ) : '[]';
		$split_payments = json_decode( $split_raw, true );
		$request_key    = isset( $_POST['request_key'] ) ? sanitize_text_field( wp_unslash( $_POST['request_key'] ) ) : '';
		if ( '' === $request_key ) {
			wp_send_json_error( array( 'message' => __( 'The checkout request key is missing. Refresh the POS screen and try again.', 'gshoping' ) ), 400 );
		}
		$result         = self::checkout( $items, $payment_method, $cash_received, $discount_type, $discount_value, $split_payments, $request_key );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}
		wp_send_json_success( $result );
	}

	/**
	 * Handle authenticated barcode/SKU lookup.
	 */
	public static function ajax_lookup() {
		check_ajax_referer( 'gshoping_pos_lookup', 'nonce' );
		if ( ! current_user_can( 'gshoping_use_pos' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to use the POS.', 'gshoping' ) ), 403 );
		}

		$code = isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : '';
		$result = self::find_product( $code );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 404 );
		}
		wp_send_json_success( $result );
	}

	/**
	 * Render the responsive cashier screen.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'gshoping_use_pos' ) ) {
			wp_die( esc_html__( 'You do not have permission to use the POS.', 'gshoping' ) );
		}
		$active_session = self::get_active_session();
		?>
		<div class="wrap gshoping-pos">
			<h1><?php echo esc_html__( 'Point of Sale', 'gshoping' ); ?></h1>
			<section class="gshoping-pos-register" aria-label="<?php echo esc_attr__( 'Cash register session', 'gshoping' ); ?>">
				<?php if ( $active_session ) : ?>
					<?php /* translators: %d: register session ID. */ ?>
					<strong><?php echo esc_html( sprintf( __( 'Register session #%d is open', 'gshoping' ), (int) $active_session->id ) ); ?></strong>
					<span><?php echo esc_html__( 'Opening cash', 'gshoping' ); ?>: <?php echo wp_kses_post( wc_price( (float) $active_session->opening_cash ) ); ?></span>
					<label for="gshoping-pos-counted-cash"><?php echo esc_html__( 'Cash counted at closing', 'gshoping' ); ?></label>
					<input id="gshoping-pos-counted-cash" type="number" min="0" step="0.01" inputmode="decimal" placeholder="0.00">
					<button type="button" class="button" id="gshoping-pos-close-session"><?php echo esc_html__( 'Close register', 'gshoping' ); ?></button>
				<?php else : ?>
					<strong><?php echo esc_html__( 'Register is closed', 'gshoping' ); ?></strong>
					<label for="gshoping-pos-opening-cash"><?php echo esc_html__( 'Opening cash float', 'gshoping' ); ?></label>
					<input id="gshoping-pos-opening-cash" type="number" min="0" step="0.01" inputmode="decimal" value="0.00">
					<button type="button" class="button button-primary" id="gshoping-pos-open-session"><?php echo esc_html__( 'Open register', 'gshoping' ); ?></button>
				<?php endif; ?>
				<span id="gshoping-pos-register-message" role="status" aria-live="polite"></span>
			</section>
			<p><?php echo esc_html__( 'Parked sales are saved to this register session and can be resumed by the same cashier.', 'gshoping' ); ?></p>
			<div class="gshoping-pos-layout">
				<section class="gshoping-pos-products">
					<label for="gshoping-pos-code"><?php echo esc_html__( 'Barcode / SKU', 'gshoping' ); ?></label>
					<div class="gshoping-pos-search">
						<input id="gshoping-pos-code" type="text" autocomplete="off" placeholder="<?php echo esc_attr__( 'Scan barcode or type SKU…', 'gshoping' ); ?>">
						<button type="button" class="button button-primary" id="gshoping-pos-find"><?php echo esc_html__( 'Find product', 'gshoping' ); ?></button>
					</div>
					<p class="description"><?php echo esc_html__( 'Most USB/Bluetooth scanners work as a keyboard and send Enter after scanning.', 'gshoping' ); ?></p>
					<div id="gshoping-pos-message" role="status" aria-live="polite"></div>
					<div id="gshoping-pos-result" class="gshoping-pos-result" hidden></div>
				</section>
				<section class="gshoping-pos-cart">
					<h2><?php echo esc_html__( 'Current cart', 'gshoping' ); ?></h2>
					<div class="gshoping-pos-park-controls">
						<input id="gshoping-pos-park-label" type="text" maxlength="190" placeholder="<?php echo esc_attr__( 'Customer name / short note (optional)', 'gshoping' ); ?>">
						<button type="button" class="button" id="gshoping-pos-park-sale" <?php disabled( ! $active_session ); ?>><?php echo esc_html__( 'Park sale', 'gshoping' ); ?></button>
						<button type="button" class="button" id="gshoping-pos-refresh-parked"><?php echo esc_html__( 'Show parked sales', 'gshoping' ); ?></button>
					</div>
					<div id="gshoping-pos-parked-sales" aria-live="polite"></div>
					<div class="gshoping-pos-cart-scroll">
						<table class="widefat striped">
							<thead><tr><th><?php echo esc_html__( 'Item', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Qty', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Price', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Total', 'gshoping' ); ?></th><th></th></tr></thead>
							<tbody id="gshoping-pos-cart-lines"><tr><td colspan="5"><?php echo esc_html__( 'Cart is empty.', 'gshoping' ); ?></td></tr></tbody>
						</table>
					</div>
					<p class="gshoping-pos-total"><strong><?php echo esc_html__( 'Subtotal', 'gshoping' ); ?>:</strong> <span id="gshoping-pos-subtotal">0.00</span></p>
					<div class="gshoping-pos-payment">
						<label for="gshoping-pos-payment-method"><?php echo esc_html__( 'Payment method', 'gshoping' ); ?></label>
						<select id="gshoping-pos-payment-method"><option value="cash"><?php echo esc_html__( 'Cash', 'gshoping' ); ?></option><option value="card"><?php echo esc_html__( 'Card', 'gshoping' ); ?></option><option value="bank_transfer"><?php echo esc_html__( 'Bank transfer', 'gshoping' ); ?></option><option value="other"><?php echo esc_html__( 'Other', 'gshoping' ); ?></option><option value="split"><?php echo esc_html__( 'Split payment', 'gshoping' ); ?></option></select>
						<label for="gshoping-pos-discount-type"><?php echo esc_html__( 'Discount', 'gshoping' ); ?></label>
						<div><select id="gshoping-pos-discount-type"><option value="none"><?php echo esc_html__( 'No discount', 'gshoping' ); ?></option><option value="fixed"><?php echo esc_html__( 'Fixed amount', 'gshoping' ); ?></option><option value="percent"><?php echo esc_html__( 'Percentage', 'gshoping' ); ?></option></select><input id="gshoping-pos-discount-value" type="number" min="0" step="0.01" inputmode="decimal" placeholder="0.00"></div>
						<label for="gshoping-pos-split-one"><?php echo esc_html__( 'Split tender 1', 'gshoping' ); ?></label>
						<div><select id="gshoping-pos-split-method-one"><option value="cash">Cash</option><option value="card">Card</option><option value="bank_transfer">Bank transfer</option><option value="other">Other</option></select><input id="gshoping-pos-split-one" type="number" min="0" step="0.01" placeholder="Amount"></div>
						<label for="gshoping-pos-split-two"><?php echo esc_html__( 'Split tender 2', 'gshoping' ); ?></label>
						<div><select id="gshoping-pos-split-method-two"><option value="card">Card</option><option value="cash">Cash</option><option value="bank_transfer">Bank transfer</option><option value="other">Other</option></select><input id="gshoping-pos-split-two" type="number" min="0" step="0.01" placeholder="Amount"></div>
						<label for="gshoping-pos-cash-received"><?php echo esc_html__( 'Cash received (cash only)', 'gshoping' ); ?></label>
						<input id="gshoping-pos-cash-received" type="number" min="0" step="0.01" inputmode="decimal">
						<button type="button" class="button button-primary button-hero" id="gshoping-pos-checkout" <?php disabled( ! $active_session ); ?>><?php echo esc_html__( 'Complete sale', 'gshoping' ); ?></button>
						<div id="gshoping-pos-receipt" role="status" aria-live="polite"></div>
					</div>
				</section>
			</div>
		</div>
		<style>
			.gshoping-pos-register{display:flex;flex-wrap:wrap;gap:12px;align-items:center;background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:12px;margin:14px 0}.gshoping-pos-register input{max-width:150px;min-height:36px}.gshoping-pos-park-controls{display:flex;gap:8px;flex-wrap:wrap;margin:10px 0}.gshoping-pos-park-controls input{min-width:180px;min-height:36px}#gshoping-pos-parked-sales{display:flex;gap:8px;flex-wrap:wrap;margin:8px 0}#gshoping-pos-parked-sales button{margin:2px}.gshoping-pos-layout{display:grid;grid-template-columns:minmax(280px,0.9fr) minmax(420px,1.4fr);gap:18px;margin-top:18px}
			.gshoping-pos-products,.gshoping-pos-cart{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:18px;min-width:0}
			.gshoping-pos-products label{display:block;font-weight:600;margin-bottom:8px}
			.gshoping-pos-search{display:flex;gap:8px}
			.gshoping-pos-search input{flex:1;min-width:0;min-height:42px;font-size:18px}
			.gshoping-pos-search button{min-height:42px}
			.gshoping-pos-result{margin-top:16px;padding:14px;border:1px solid #dcdcde;border-radius:6px}
			.gshoping-pos-result h3{margin:0 0 8px}
			.gshoping-pos-result button{margin-top:10px}
			.gshoping-pos-cart-scroll{overflow-x:auto}
			.gshoping-pos-cart table{min-width:480px}
			.gshoping-pos-cart input{width:72px}
			.gshoping-pos-total{text-align:right;font-size:20px;margin-top:18px}
			.gshoping-pos-payment{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-top:18px;align-items:end}
			.gshoping-pos-payment select,.gshoping-pos-payment input{min-height:40px;width:100%}.gshoping-pos-payment>div{display:grid;grid-template-columns:1fr 1fr;gap:6px}
			.gshoping-pos-payment button,#gshoping-pos-receipt{grid-column:1/-1}
			#gshoping-pos-receipt{font-weight:600;margin-top:10px}
			#gshoping-pos-message{margin-top:10px}
			#gshoping-pos-message.is-error{color:#b32d2e}
			@media(max-width:900px){.gshoping-pos-layout{grid-template-columns:1fr}.gshoping-pos-cart{order:2}.gshoping-pos-search{flex-wrap:wrap}.gshoping-pos-search input{flex-basis:100%}}
		</style>
		<script>
		(function(){
			const input=document.getElementById('gshoping-pos-code');
			const findButton=document.getElementById('gshoping-pos-find');
			const checkoutButton=document.getElementById('gshoping-pos-checkout');
			const registerMessage=document.getElementById('gshoping-pos-register-message');
			const openSessionButton=document.getElementById('gshoping-pos-open-session');
			const closeSessionButton=document.getElementById('gshoping-pos-close-session');
			const parkButton=document.getElementById('gshoping-pos-park-sale');
			const parkedSalesBox=document.getElementById('gshoping-pos-parked-sales');
			const parkLabel=document.getElementById('gshoping-pos-park-label');
			const refreshParkedButton=document.getElementById('gshoping-pos-refresh-parked');
			const paymentMethod=document.getElementById('gshoping-pos-payment-method');
			const cashReceived=document.getElementById('gshoping-pos-cash-received');
			const discountType=document.getElementById('gshoping-pos-discount-type');
			const discountValue=document.getElementById('gshoping-pos-discount-value');
			const splitOne=document.getElementById('gshoping-pos-split-one');
			const splitTwo=document.getElementById('gshoping-pos-split-two');
			const splitMethodOne=document.getElementById('gshoping-pos-split-method-one');
			const splitMethodTwo=document.getElementById('gshoping-pos-split-method-two');
			splitOne.disabled=true;splitTwo.disabled=true;
			const receipt=document.getElementById('gshoping-pos-receipt');
			const resultBox=document.getElementById('gshoping-pos-result');
			const message=document.getElementById('gshoping-pos-message');
			const lines=document.getElementById('gshoping-pos-cart-lines');
			const subtotal=document.getElementById('gshoping-pos-subtotal');
			const cart=new Map();
			const ajaxUrl=<?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>;
			const nonce=<?php echo wp_json_encode( wp_create_nonce( 'gshoping_pos_lookup' ) ); ?>;
			let lastProduct=null;
			function money(value){return Number(value).toFixed(2)}
			function showMessage(text,error){message.textContent=text;message.className=error?'is-error':''}
			function renderCart(){
				lines.replaceChildren();
				let sum=0;
				if(!cart.size){const row=document.createElement('tr');const cell=document.createElement('td');cell.colSpan=5;cell.textContent=<?php echo wp_json_encode( __( 'Cart is empty.', 'gshoping' ) ); ?>;row.append(cell);lines.append(row)}
				cart.forEach((item,key)=>{
					const row=document.createElement('tr');
					const name=document.createElement('td');name.textContent=item.name;
					const qtyCell=document.createElement('td');const qty=document.createElement('input');qty.type='number';qty.min='0.001';qty.step='0.001';qty.value=item.qty;qty.addEventListener('change',()=>{item.qty=Math.max(0.001,Number(qty.value)||0.001);renderCart()});qtyCell.append(qty);
					const price=document.createElement('td');price.textContent=money(item.price);
					const total=document.createElement('td');total.textContent=money(item.price*item.qty);sum+=item.price*item.qty;
					const removeCell=document.createElement('td');const remove=document.createElement('button');remove.type='button';remove.className='button-link-delete';remove.textContent=<?php echo wp_json_encode( __( 'Remove', 'gshoping' ) ); ?>;remove.addEventListener('click',()=>{cart.delete(key);renderCart()});removeCell.append(remove);
					row.append(name,qtyCell,price,total,removeCell);lines.append(row);
				});
				subtotal.textContent=money(sum);
			}
			function addProduct(product){
				const key=product.product_id+':'+product.variation_id;
				if(cart.has(key)){cart.get(key).qty+=1}else{cart.set(key,{...product,price:Number(product.price),qty:1})}
				renderCart();showMessage(<?php echo wp_json_encode( __( 'Added to cart preview.', 'gshoping' ) ); ?>,false);input.value='';input.focus();
			}
			async function lookup(){
				const code=input.value.trim();if(!code){showMessage(<?php echo wp_json_encode( __( 'Scan or enter a barcode/SKU first.', 'gshoping' ) ); ?>,true);input.focus();return}
				findButton.disabled=true;showMessage(<?php echo wp_json_encode( __( 'Searching…', 'gshoping' ) ); ?>,false);
				try{
					const body=new URLSearchParams({action:'gshoping_pos_lookup',nonce:nonce,code:code});
					const response=await fetch(ajaxUrl,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/x-www-form-urlencoded'},body});
					const payload=await response.json();
					if(!response.ok||!payload.success)throw new Error(payload.data&&payload.data.message?payload.data.message:'Product lookup failed.');
					lastProduct=payload.data;resultBox.replaceChildren();
					const title=document.createElement('h3');title.textContent=lastProduct.name;
					const detail=document.createElement('p');detail.textContent='SKU: '+(lastProduct.sku||'—')+' · Barcode: '+(lastProduct.barcode||'—')+' · Stock: '+lastProduct.stock+' '+(lastProduct.unit||'');
					const price=document.createElement('p');price.textContent='Price: '+lastProduct.price_html;
					const add=document.createElement('button');add.type='button';add.className='button button-primary';add.textContent=<?php echo wp_json_encode( __( 'Add to cart', 'gshoping' ) ); ?>;add.addEventListener('click',()=>addProduct(lastProduct));
					resultBox.append(title,detail,price,add);resultBox.hidden=false;showMessage('',false);
					if(input.value.trim()===code)input.select();
				}catch(error){resultBox.hidden=true;showMessage(error.message,true)}
				finally{findButton.disabled=false}
			}
			async function registerRequest(action,values){
				const body=new URLSearchParams({action:action,nonce:nonce,...values});
				const response=await fetch(ajaxUrl,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/x-www-form-urlencoded'},body});
				const payload=await response.json();
				if(!response.ok||!payload.success)throw new Error(payload.data&&payload.data.message?payload.data.message:'Register request failed.');
				return payload.data;
			}
			if(openSessionButton){openSessionButton.addEventListener('click',async()=>{openSessionButton.disabled=true;try{await registerRequest('gshoping_pos_open_session',{opening_cash:document.getElementById('gshoping-pos-opening-cash').value});window.location.reload()}catch(error){registerMessage.textContent=error.message;openSessionButton.disabled=false}})}
			if(closeSessionButton){closeSessionButton.addEventListener('click',async()=>{if(cart.size){showMessage('Park or complete the current cart before closing the register.',true);return}closeSessionButton.disabled=true;try{const result=await registerRequest('gshoping_pos_close_session',{counted_cash:document.getElementById('gshoping-pos-counted-cash').value});registerMessage.textContent='Expected: '+result.expected_cash+' · Counted: '+result.counted_cash+' · Difference: '+result.cash_difference;setTimeout(()=>window.location.reload(),3500)}catch(error){registerMessage.textContent=error.message;closeSessionButton.disabled=false}})}
			async function loadParkedSales(){
				try{
					const parked=await registerRequest('gshoping_pos_list_parked',{});
					parkedSalesBox.replaceChildren();
					if(!parked.length){parkedSalesBox.textContent='No parked sales in this session.';return}
					parked.forEach(sale=>{const button=document.createElement('button');button.type='button';button.className='button';button.textContent=(sale.label||('Parked sale #'+sale.id))+' · '+sale.created_at;button.addEventListener('click',async()=>{button.disabled=true;try{const restored=await registerRequest('gshoping_pos_resume_sale',{parked_id:String(sale.id)});cart.clear();restored.items.forEach(item=>{const key=item.product_id+':'+item.variation_id;cart.set(key,{...item,price:Number(item.price),qty:Number(item.quantity)})});discountType.value=restored.discount_type;discountValue.value=restored.discount_value;renderCart();loadParkedSales();showMessage('Parked sale restored.',false)}catch(error){showMessage(error.message,true);button.disabled=false}});parkedSalesBox.append(button)})
				}catch(error){parkedSalesBox.textContent=error.message}
			}
			if(parkButton){parkButton.addEventListener('click',async()=>{if(!cart.size){showMessage('Add at least one product before parking.',true);return}parkButton.disabled=true;try{const items=Array.from(cart.values()).map(item=>({product_id:item.product_id,variation_id:item.variation_id,quantity:item.qty}));await registerRequest('gshoping_pos_park_sale',{items:JSON.stringify(items),discount_type:discountType.value,discount_value:discountValue.value,label:parkLabel.value});cart.clear();renderCart();parkLabel.value='';discountType.value='none';discountValue.value='';showMessage('Sale parked successfully.',false);loadParkedSales()}catch(error){showMessage(error.message,true)}finally{parkButton.disabled=false}})}
			if(refreshParkedButton){refreshParkedButton.addEventListener('click',loadParkedSales)}
			if(parkedSalesBox){loadParkedSales()}
			findButton.addEventListener('click',lookup);
			input.addEventListener('keydown',event=>{if(event.key==='Enter'){event.preventDefault();lookup()}});
			paymentMethod.addEventListener('change',()=>{cashReceived.disabled=paymentMethod.value!=='cash'&&paymentMethod.value!=='split';if(paymentMethod.value!=='cash'&&paymentMethod.value!=='split')cashReceived.value='';splitOne.disabled=paymentMethod.value!=='split';splitTwo.disabled=paymentMethod.value!=='split'});
			let pendingCheckoutRequest=null;
			checkoutButton.addEventListener('click',async()=>{
				if(!cart.size){showMessage('Add at least one product before checkout.',true);return}
				checkoutButton.disabled=true;showMessage('Completing sale…',false);receipt.textContent='';
				const items=Array.from(cart.values()).map(item=>({product_id:item.product_id,variation_id:item.variation_id,quantity:item.qty}));
				const splitPayments=paymentMethod.value==='split'?[{method:splitMethodOne.value,amount:splitOne.value},{method:splitMethodTwo.value,amount:splitTwo.value}]:[];
				const checkoutPayload={items:JSON.stringify(items),payment_method:paymentMethod.value,cash_received:cashReceived.value,discount_type:discountType.value,discount_value:discountValue.value,split_payments:JSON.stringify(splitPayments)};
				const checkoutFingerprint=JSON.stringify(checkoutPayload);
				let checkoutRequest=pendingCheckoutRequest||{};
				if(!checkoutRequest.key){
					try{checkoutRequest=JSON.parse(sessionStorage.getItem('gshoping-pos-checkout-request')||'{}')}catch(error){checkoutRequest={}}
				}
				if(checkoutRequest.fingerprint!==checkoutFingerprint||!checkoutRequest.key){
					checkoutRequest={fingerprint:checkoutFingerprint,key:(window.crypto&&crypto.randomUUID?crypto.randomUUID():'pos-'+Date.now()+'-'+Math.random().toString(36).slice(2))};
				}
				pendingCheckoutRequest=checkoutRequest;
				try{sessionStorage.setItem('gshoping-pos-checkout-request',JSON.stringify(checkoutRequest))}catch(error){}
				const body=new URLSearchParams({action:'gshoping_pos_checkout',nonce:nonce,...checkoutPayload,request_key:checkoutRequest.key});
				try{const response=await fetch(ajaxUrl,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/x-www-form-urlencoded'},body});const payload=await response.json();if(!response.ok||!payload.success)throw new Error(payload.data&&payload.data.message?payload.data.message:'Checkout failed.');const sale=payload.data;pendingCheckoutRequest=null;try{sessionStorage.removeItem('gshoping-pos-checkout-request')}catch(error){}cart.clear();renderCart();resultBox.hidden=true;cashReceived.value='';discountType.value='none';discountValue.value='';splitOne.value='';splitTwo.value='';receipt.textContent='Sale #'+sale.order_number+' · Total: '+sale.total+' '+sale.currency+' · Tax: '+sale.tax+' · Change: '+sale.change+' · Discount: '+sale.discount+' · Payment: '+sale.payment_method+' ';
					const printLink=document.createElement('a');printLink.href=sale.receipt_url;printLink.target='_blank';printLink.rel='noopener';printLink.className='button button-secondary';printLink.textContent='Print receipt';receipt.append(printLink);showMessage('Sale completed successfully. Stock ledger updated.',false);input.focus()}catch(error){showMessage(error.message,true)}finally{checkoutButton.disabled=false}
			});
			input.focus();
		})();
		</script>
		<?php
	}
}
