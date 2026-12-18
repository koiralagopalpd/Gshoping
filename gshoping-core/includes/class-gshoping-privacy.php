<?php
/**
 * WordPress personal-data export and erasure integration.
 *
 * @package Gshoping
 */

defined( 'ABSPATH' ) || exit;

/**
 * Exports and anonymizes personal identifiers in Gshoping customer ledgers.
 */
final class Gshoping_Privacy {
	/**
	 * Register WordPress privacy tools.
	 */
	public static function init() {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
	}

	/**
	 * Register the customer-ledger exporter.
	 *
	 * @param array $exporters Existing exporters.
	 * @return array
	 */
	public static function register_exporter( $exporters ) {
		$exporters['gshoping-customer-ledger'] = array(
			'exporter_friendly_name' => __( 'Gshoping customer ledger', 'gshoping' ),
			'callback'               => array( __CLASS__, 'export_personal_data' ),
		);
		return $exporters;
	}

	/**
	 * Register the customer-ledger eraser.
	 *
	 * @param array $erasers Existing erasers.
	 * @return array
	 */
	public static function register_eraser( $erasers ) {
		$erasers['gshoping-customer-ledger'] = array(
			'eraser_friendly_name' => __( 'Gshoping customer ledger', 'gshoping' ),
			'callback'             => array( __CLASS__, 'erase_personal_data' ),
		);
		return $erasers;
	}

	/**
	 * Export customer invoice, receipt and credit information by email.
	 *
	 * @param string $email_address Request email.
	 * @param int    $page           Zero-based page.
	 * @return array
	 */
	public static function export_personal_data( $email_address, $page = 1 ) {
		global $wpdb;
		$email   = sanitize_email( $email_address );
		if ( '' === $email ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}
		$user    = get_user_by( 'email', $email );
		$user_id = $user ? (int) $user->ID : 0;
		$offset  = max( 0, ( absint( $page ) - 1 ) * 100 );

		$invoice_table = $wpdb->prefix . 'gshoping_customer_invoices';
		$credit_table  = $wpdb->prefix . 'gshoping_customer_credits';
		$receipt_table = $wpdb->prefix . 'gshoping_customer_receipts';
		$invoices = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, invoice_number, customer_name, customer_email, issue_date, due_date, description, amount, paid_amount, credited_amount, status FROM %i WHERE customer_email = %s OR ( %d > 0 AND customer_id = %d ) ORDER BY id ASC LIMIT 100 OFFSET %d',
				$invoice_table,
				$email,
				$user_id,
				$user_id,
				$offset
			),
			ARRAY_A
		);
		$credits = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, credit_number, customer_name, customer_email, issue_date, description, amount, status FROM %i WHERE customer_email = %s OR ( %d > 0 AND customer_id = %d ) ORDER BY id ASC LIMIT 100 OFFSET %d',
				$credit_table,
				$email,
				$user_id,
				$user_id,
				$offset
			),
			ARRAY_A
		);

		$data = array();
		foreach ( $invoices as $invoice ) {
			$data[] = self::export_item( 'invoice-' . $invoice['id'], __( 'Customer invoice', 'gshoping' ), $invoice );
			$receipts = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT receipt_number, amount, applied_amount, credit_amount, payment_method, paid_date, status FROM %i WHERE invoice_id = %d ORDER BY id ASC',
					$receipt_table,
					(int) $invoice['id']
				),
				ARRAY_A
			);
			foreach ( $receipts as $index => $receipt ) {
				$data[] = self::export_item( 'invoice-' . $invoice['id'] . '-receipt-' . $index, __( 'Customer receipt', 'gshoping' ), $receipt );
			}
		}
		foreach ( $credits as $credit ) {
			$data[] = self::export_item( 'credit-' . $credit['id'], __( 'Customer credit', 'gshoping' ), $credit );
		}

		return array(
			'data' => $data,
			'done' => count( $invoices ) < 100 && count( $credits ) < 100,
		);
	}

	/**
	 * Anonymize customer identity while retaining financial ledger evidence.
	 *
	 * @param string $email_address Request email.
	 * @param int    $page           Zero-based page.
	 * @return array
	 */
	public static function erase_personal_data( $email_address, $page = 1 ) {
		global $wpdb;
		unset( $page );
		$email   = sanitize_email( $email_address );
		if ( '' === $email ) {
			return array(
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => true,
			);
		}
		$user    = get_user_by( 'email', $email );
		$user_id = $user ? (int) $user->ID : 0;
		$invoice_table = $wpdb->prefix . 'gshoping_customer_invoices';
		$credit_table  = $wpdb->prefix . 'gshoping_customer_credits';
		$anonymized    = __( 'Anonymized customer', 'gshoping' );

		$invoice_count = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET customer_id = 0, customer_name = %s, customer_email = %s WHERE customer_email = %s OR ( %d > 0 AND customer_id = %d )',
				$invoice_table,
				$anonymized,
				'',
				$email,
				$user_id,
				$user_id
			)
		);
		$credit_count = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET customer_id = 0, customer_name = %s, customer_email = %s WHERE customer_email = %s OR ( %d > 0 AND customer_id = %d )',
				$credit_table,
				$anonymized,
				'',
				$email,
				$user_id,
				$user_id
			)
		);
		$count = max( 0, (int) $invoice_count ) + max( 0, (int) $credit_count );
		$failed = false === $invoice_count || false === $credit_count;
		$messages = $failed
			? array( __( 'Some customer identifiers could not be anonymized because a database update failed. Resolve the database error and retry the privacy erasure request.', 'gshoping' ) )
			: array( __( 'Customer identifiers were anonymized. Financial amounts and receipt links are retained for accounting integrity and applicable statutory retention.', 'gshoping' ) );

		return array(
			'items_removed'  => $count > 0,
			'items_retained' => true,
			'messages'       => $messages,
			'done'           => ! $failed,
		);
	}

	/**
	 * Format a WordPress privacy export item.
	 *
	 * @param string $item_id Item identifier.
	 * @param string $group   Group label.
	 * @param array  $values  Export values.
	 * @return array
	 */
	private static function export_item( $item_id, $group, $values ) {
		$data = array();
		foreach ( $values as $key => $value ) {
			$data[] = array(
				'name'  => ucwords( str_replace( '_', ' ', $key ) ),
				'value' => (string) $value,
			);
		}
		return array(
			'group_id'    => 'gshoping-customer-ledger',
			'group_label' => __( 'Gshoping customer ledger', 'gshoping' ) . ' — ' . $group,
			'item_id'     => sanitize_key( $item_id ),
			'data'        => $data,
		);
	}
}
