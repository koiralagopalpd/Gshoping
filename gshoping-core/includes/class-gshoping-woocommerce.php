<?php
/**
 * WooCommerce integration using WooCommerce CRUD objects and public hooks.
 *
 * WooCommerce remains the source of truth for products, customers, orders
 * and refunds. Gshoping stores audit references only; it does not duplicate
 * WooCommerce records or customer personal data.
 *
 * @package Gshoping
 */

defined( 'ABSPATH' ) || exit;

/**
 * Connects WooCommerce events to the Gshoping audit log.
 */
final class Gshoping_WooCommerce {
	/**
	 * Register integration hooks only after WooCommerce has loaded.
	 */
	public static function init() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		add_action( 'woocommerce_after_product_object_save', array( __CLASS__, 'product_saved' ), 10, 2 );
		add_action( 'woocommerce_created_customer', array( __CLASS__, 'customer_created' ), 10, 3 );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'order_status_changed' ), 10, 4 );
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'order_refunded' ), 10, 2 );
		add_action( 'woocommerce_payment_complete', array( __CLASS__, 'payment_complete' ), 10, 1 );
		add_action( 'woocommerce_product_object_updated_props', array( __CLASS__, 'product_price_updated' ), 10, 2 );
		add_action( 'set_user_role', array( __CLASS__, 'user_role_changed' ), 10, 3 );
	}



	/**
	 * Audit product price-field changes without storing the actual prices.
	 *
	 * @param WC_Product $product Product object.
	 * @param array      $updated_props Updated property names.
	 */
	public static function product_price_updated( $product, $updated_props ) {
		if ( ! $product instanceof WC_Product || ! is_array( $updated_props ) ) {
			return;
		}

		$price_fields = array_intersect(
			array_map( 'sanitize_key', $updated_props ),
			array( 'regular_price', 'sale_price', 'date_on_sale_from', 'date_on_sale_to' )
		);
		if ( empty( $price_fields ) ) {
			return;
		}

		Gshoping_Audit::record(
			'woocommerce_product_price_changed',
			'product',
			$product->get_id(),
			array( 'changed_fields' => array_values( $price_fields ) )
		);
	}

	/**
	 * Audit staff/customer role changes without recording personal data.
	 *
	 * @param int    $user_id User whose role changed.
	 * @param string $role New primary role.
	 * @param array  $old_roles Previous roles.
	 */
	public static function user_role_changed( $user_id, $role, $old_roles ) {
		Gshoping_Audit::record(
			'wordpress_user_role_changed',
			'user',
			absint( $user_id ),
			array(
				'new_role'  => sanitize_key( $role ),
				'old_roles' => array_values( array_filter( array_map( 'sanitize_key', (array) $old_roles ) ) ),
			)
		);
	}


	/**
	 * Post or settle the revenue journal when WooCommerce confirms payment.
	 *
	 * @param int $order_id WooCommerce order ID.
	 */
	public static function payment_complete( $order_id ) {
		$order = wc_get_order( absint( $order_id ) );
		if ( ! $order instanceof WC_Order || 'gshoping_pos' === $order->get_created_via() ) {
			return;
		}
		$revenue_journal = Gshoping_Accounting::post_woocommerce_order_revenue( $order_id );
		if ( is_wp_error( $revenue_journal ) ) {
			/* translators: %s: revenue journal posting error. */
			$order->add_order_note( sprintf( __( 'Gshoping online revenue posting needs review: %s', 'gshoping' ), $revenue_journal->get_error_message() ) );
		}
		$settlement_journal = Gshoping_Accounting::post_woocommerce_payment_settlement( $order_id );
		if ( is_wp_error( $settlement_journal ) ) {
			/* translators: %s: payment settlement posting error. */
			$order->add_order_note( sprintf( __( 'Gshoping online payment settlement needs review: %s', 'gshoping' ), $settlement_journal->get_error_message() ) );
		}
	}


	/**
	 * Log product changes without copying product data into Gshoping tables.
	 *
	 * @param WC_Product       $product Product object.
	 * @param WC_Data_Store_WP $data_store Product data store.
	 */
	public static function product_saved( $product, $data_store ) {
		unset( $data_store );
		if ( ! is_object( $product ) || ! is_a( $product, 'WC_Product' ) ) {
			return;
		}

		Gshoping_Audit::record(
			'woocommerce_product_saved',
			'product',
			$product->get_id(),
			array(
				'product_type' => sanitize_key( $product->get_type() ),
				'sku_present'  => '' !== $product->get_sku(),
			)
		);
	}

	/**
	 * Log customer creation using only the WordPress user ID.
	 *
	 * @param int   $customer_id New customer ID.
	 * @param array $new_customer_data Submitted customer data (not stored).
	 * @param bool  $password_generated Whether a password was generated.
	 */
	public static function customer_created( $customer_id, $new_customer_data, $password_generated ) {
		unset( $new_customer_data, $password_generated );
		Gshoping_Audit::record(
			'woocommerce_customer_created',
			'customer',
			absint( $customer_id ),
			array( 'source' => 'woocommerce' )
		);
	}

	/**
	 * Log order status transitions without copying addresses or payment data.
	 *
	 * @param int      $order_id Order ID.
	 * @param string   $old_status Previous status.
	 * @param string   $new_status New status.
	 * @param WC_Order $order Order object.
	 */
	public static function order_status_changed( $order_id, $old_status, $new_status, $order ) {
		unset( $order );
		$order_id = absint( $order_id );
		Gshoping_Audit::record(
			'woocommerce_order_status_changed',
			'order',
			$order_id,
			array(
				'from' => sanitize_key( $old_status ),
				'to'   => sanitize_key( $new_status ),
			)
		);

		$pos_order = wc_get_order( $order_id );
		if ( $pos_order instanceof WC_Order && 'yes' === $pos_order->get_meta( '_gshoping_pos_stock_recorded', true ) ) {
			return;
		}

		if ( ! in_array( sanitize_key( $new_status ), array( 'processing', 'completed' ), true ) ) {
			return;
		}

		$wc_order = wc_get_order( $order_id );
		if ( ! $wc_order instanceof WC_Order ) {
			return;
		}

		global $wpdb;
		$branch_table = $wpdb->prefix . 'gshoping_branches';
		$branch_id    = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE code = %s AND is_active = 1 LIMIT 1',
				$branch_table,
				'MAIN'
			)
		);
		if ( ! $branch_id ) {
			$wc_order->add_order_note( __( 'Gshoping stock sync was not completed: no active Main Store is configured.', 'gshoping' ) );
			return;
		}

		$items = array();
		foreach ( $wc_order->get_items( 'line_item' ) as $order_item ) {
			$items[] = array(
				'product_id'   => (int) $order_item->get_product_id(),
				'variation_id' => (int) $order_item->get_variation_id(),
				'quantity'     => $order_item->get_quantity(),
			);
		}
		if ( empty( $items ) ) {
			return;
		}

		$result = Gshoping_Inventory::record_sale_batch(
			$branch_id,
			$items,
			'wc-order-' . $order_id,
			'wc_order',
			$order_id
		);
		if ( is_wp_error( $result ) ) {
			if ( 'gshoping_duplicate_sale_batch' === $result->get_error_code() ) {
				$revenue_journal = Gshoping_Accounting::post_woocommerce_order_revenue( $order_id );
				if ( is_wp_error( $revenue_journal ) ) {
					/* translators: %s: revenue journal posting error. */
					$wc_order->add_order_note( sprintf( __( 'Gshoping online revenue posting needs review: %s', 'gshoping' ), $revenue_journal->get_error_message() ) );
				}
				$settlement_journal = Gshoping_Accounting::post_woocommerce_payment_settlement( $order_id );
				if ( is_wp_error( $settlement_journal ) ) {
					/* translators: %s: payment settlement posting error. */
					$wc_order->add_order_note( sprintf( __( 'Gshoping online payment settlement needs review: %s', 'gshoping' ), $settlement_journal->get_error_message() ) );
				}
				$cost_journal = Gshoping_Accounting::post_woocommerce_order_cogs( $order_id );
				if ( is_wp_error( $cost_journal ) ) {
					/* translators: %s: accounting posting error. */
					$wc_order->add_order_note( sprintf( __( 'Gshoping COGS posting needs review: %s', 'gshoping' ), $cost_journal->get_error_message() ) );
				}
				return;
			}
			$wc_order->add_order_note(
				sprintf(
					/* translators: %s: stock synchronization error. */
					__( 'Gshoping stock sync failed. Do not fulfil this order until the stock difference is reviewed. Error: %s', 'gshoping' ),
					$result->get_error_message()
				)
			);
			Gshoping_Audit::record(
				'woocommerce_order_stock_sync_failed',
				'order',
				$order_id,
				array( 'error_code' => sanitize_key( $result->get_error_code() ) )
			);
			return;
		}

		$wc_order->add_order_note( __( 'Gshoping stock ledger updated for this WooCommerce order.', 'gshoping' ) );
		$revenue_journal = Gshoping_Accounting::post_woocommerce_order_revenue( $order_id );
		if ( is_wp_error( $revenue_journal ) ) {
			/* translators: %s: revenue journal posting error. */
			$wc_order->add_order_note( sprintf( __( 'Gshoping online revenue posting needs review: %s', 'gshoping' ), $revenue_journal->get_error_message() ) );
		}
		$settlement_journal = Gshoping_Accounting::post_woocommerce_payment_settlement( $order_id );
		if ( is_wp_error( $settlement_journal ) ) {
			/* translators: %s: payment settlement posting error. */
			$wc_order->add_order_note( sprintf( __( 'Gshoping online payment settlement needs review: %s', 'gshoping' ), $settlement_journal->get_error_message() ) );
		}
		$cost_journal = Gshoping_Accounting::post_woocommerce_order_cogs( $order_id );
		if ( is_wp_error( $cost_journal ) ) {
			/* translators: %s: accounting posting error. */
			$wc_order->add_order_note( sprintf( __( 'Gshoping COGS posting needs review: %s', 'gshoping' ), $cost_journal->get_error_message() ) );
		}
	}

	/**
	 * Log refund references only; WooCommerce remains the refund record owner.
	 *
	 * @param int $order_id  Order ID.
	 * @param int $refund_id Refund ID.
	 */
	public static function order_refunded( $order_id, $refund_id ) {
		$refund = wc_get_order( absint( $refund_id ) );
		$amount = $refund instanceof WC_Order_Refund ? $refund->get_amount() : 0;
		Gshoping_Audit::record(
			'woocommerce_order_refunded',
			'refund',
			absint( $refund_id ),
			array(
				'order_id' => absint( $order_id ),
				'amount'   => wc_format_decimal( $amount, 2 ),
			)
		);
	}
}
