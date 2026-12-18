<?php
/**
 * Database schema and role capabilities.
 *
 * @package Gshoping
 */

defined( 'ABSPATH' ) || exit;

/**
 * Installs and upgrades Gshoping database structures.
 */
final class Gshoping_Installer {
	/**
	 * Create or upgrade Gshoping tables. dbDelta performs additive schema updates.
	 */
	public static function install() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$prefix  = $wpdb->prefix . 'gshoping_';

		$tables   = array();
		$tables[] = "CREATE TABLE {$prefix}branches (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			name varchar(190) NOT NULL,
			code varchar(50) NOT NULL,
			address text NULL,
			is_active tinyint(1) NOT NULL DEFAULT 1,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY code (code),
			KEY is_active (is_active)
		) ENGINE=InnoDB {$charset};";

		$tables[] = "CREATE TABLE {$prefix}stock_movements (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			branch_id bigint(20) unsigned NOT NULL,
			product_id bigint(20) unsigned NOT NULL,
			variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
			movement_type varchar(40) NOT NULL,
			quantity decimal(20,6) NOT NULL,
			unit_cost decimal(20,6) NOT NULL DEFAULT 0.000000,
			total_cost decimal(20,2) NOT NULL DEFAULT 0.00,
			cost_status varchar(20) NOT NULL DEFAULT 'unknown',
			reference_type varchar(40) NOT NULL DEFAULT '',
			reference_id bigint(20) unsigned NOT NULL DEFAULT 0,
			note text NULL,
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY product_branch (product_id, branch_id),
			KEY reference_lookup (reference_type, reference_id),
			KEY created_at (created_at)
		) ENGINE=InnoDB {$charset};";

		$tables[] = "CREATE TABLE {$prefix}stock_balances (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			branch_id bigint(20) unsigned NOT NULL,
			product_id bigint(20) unsigned NOT NULL,
			variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
			quantity decimal(20,6) NOT NULL DEFAULT 0.000000,
			inventory_value decimal(20,2) NOT NULL DEFAULT 0.00,
			cost_complete tinyint(1) NOT NULL DEFAULT 0,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY branch_product_variation (branch_id, product_id, variation_id),
			KEY product_lookup (product_id, variation_id)
		) ENGINE=InnoDB {$charset};";

		$tables[] = "CREATE TABLE {$prefix}stock_batches (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			batch_key varchar(191) NOT NULL,
			reference_type varchar(40) NOT NULL DEFAULT '',
			reference_id bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY batch_key (batch_key),
			KEY reference_lookup (reference_type, reference_id)
		) ENGINE=InnoDB {$charset};";

		$tables[] = "CREATE TABLE {$prefix}suppliers (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			name varchar(190) NOT NULL,
			contact_person varchar(190) NOT NULL DEFAULT '',
			phone varchar(80) NOT NULL DEFAULT '',
			email varchar(190) NOT NULL DEFAULT '',
			tax_id varchar(100) NOT NULL DEFAULT '',
			address text NULL,
			notes text NULL,
			is_active tinyint(1) NOT NULL DEFAULT 1,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY name (name),
			KEY is_active (is_active)
		) ENGINE=InnoDB {$charset};";

		$tables[] = "CREATE TABLE {$prefix}purchase_orders (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			order_number varchar(40) NOT NULL,
			supplier_id bigint(20) unsigned NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'draft',
			order_date date NOT NULL,
			expected_date date NULL,
			notes text NULL,
			subtotal decimal(20,6) NOT NULL DEFAULT 0.000000,
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY order_number (order_number),
			KEY supplier_status (supplier_id, status),
			KEY order_date (order_date)
		) ENGINE=InnoDB {$charset};";

		$tables[] = "CREATE TABLE {$prefix}purchase_order_items (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			purchase_order_id bigint(20) unsigned NOT NULL,
			product_id bigint(20) unsigned NOT NULL,
			variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
			product_name varchar(255) NOT NULL,
			quantity decimal(20,6) NOT NULL,
			received_quantity decimal(20,6) NOT NULL DEFAULT 0.000000,
			unit_cost decimal(20,6) NOT NULL,
			line_total decimal(20,6) NOT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY purchase_order (purchase_order_id),
			KEY product_lookup (product_id, variation_id)
		) ENGINE=InnoDB {$charset};";

		$tables[] = "CREATE TABLE {$prefix}purchase_receipts (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			receipt_number varchar(40) NOT NULL,
			request_key varchar(191) NOT NULL,
			purchase_order_id bigint(20) unsigned NOT NULL,
			branch_id bigint(20) unsigned NOT NULL,
			received_at datetime NOT NULL,
			received_by bigint(20) unsigned NOT NULL DEFAULT 0,
			notes text NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY receipt_number (receipt_number),
			UNIQUE KEY request_key (request_key),
			KEY purchase_order (purchase_order_id)
		) ENGINE=InnoDB {$charset};";

		$tables[] = "CREATE TABLE {$prefix}purchase_receipt_items (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			receipt_id bigint(20) unsigned NOT NULL,
			purchase_order_item_id bigint(20) unsigned NOT NULL,
			product_id bigint(20) unsigned NOT NULL,
			variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
			quantity decimal(20,6) NOT NULL,
			unit_cost decimal(20,6) NOT NULL DEFAULT 0.000000,
			total_cost decimal(20,2) NOT NULL DEFAULT 0.00,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY receipt_lookup (receipt_id),
			KEY purchase_order_item (purchase_order_item_id)
		) ENGINE=InnoDB {$charset};";

		$tables[] = "CREATE TABLE {$prefix}supplier_invoices (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			supplier_id bigint(20) unsigned NOT NULL,
			purchase_order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			invoice_number varchar(100) NOT NULL,
			invoice_date date NOT NULL,
			amount decimal(20,2) NOT NULL,
			paid_amount decimal(20,2) NOT NULL DEFAULT 0.00,
			credited_amount decimal(20,2) NOT NULL DEFAULT 0.00,
			status varchar(20) NOT NULL DEFAULT 'unpaid',
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY supplier_invoice (supplier_id, invoice_number),
			KEY supplier_status (supplier_id, status)
		) ENGINE=InnoDB {$charset};";

		$tables[] = "CREATE TABLE {$prefix}supplier_payments (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			invoice_id bigint(20) unsigned NOT NULL,
			request_key varchar(191) NOT NULL,
			amount decimal(20,2) NOT NULL,
			method varchar(20) NOT NULL,
			paid_at datetime NOT NULL,
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY request_key (request_key),
			KEY invoice_lookup (invoice_id)
		) ENGINE=InnoDB {$charset};";

		$tables[] = "CREATE TABLE {$prefix}purchase_returns (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			return_number varchar(40) NOT NULL,
			request_key varchar(191) NOT NULL,
			receipt_id bigint(20) unsigned NOT NULL,
			branch_id bigint(20) unsigned NOT NULL,
			credit_amount decimal(20,6) NOT NULL DEFAULT 0.000000,
			credit_status varchar(20) NOT NULL DEFAULT 'pending',
			returned_at datetime NOT NULL,
			returned_by bigint(20) unsigned NOT NULL DEFAULT 0,
			notes text NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY return_number (return_number),
			UNIQUE KEY request_key (request_key),
			KEY receipt_lookup (receipt_id)
		) ENGINE=InnoDB {$charset};";

		$tables[] = "CREATE TABLE {$prefix}purchase_return_items (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			return_id bigint(20) unsigned NOT NULL,
			receipt_item_id bigint(20) unsigned NOT NULL,
			purchase_order_item_id bigint(20) unsigned NOT NULL,
			product_id bigint(20) unsigned NOT NULL,
			variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
			quantity decimal(20,6) NOT NULL,
			unit_cost decimal(20,6) NOT NULL DEFAULT 0.000000,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY return_lookup (return_id),
			KEY receipt_item_lookup (receipt_item_id)
		) ENGINE=InnoDB {$charset};";

		$tables[] = "CREATE TABLE {$prefix}supplier_credits (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			return_id bigint(20) unsigned NOT NULL,
			supplier_id bigint(20) unsigned NOT NULL,
			credit_number varchar(100) NOT NULL,
			amount decimal(20,6) NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'pending',
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY return_credit (return_id),
			KEY supplier_status (supplier_id, status)
		) ENGINE=InnoDB {$charset};";

		$tables[] = "CREATE TABLE {$prefix}supplier_credit_applications (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			credit_id bigint(20) unsigned NOT NULL,
			invoice_id bigint(20) unsigned NOT NULL,
			request_key varchar(191) NOT NULL,
			amount decimal(20,2) NOT NULL,
			applied_at datetime NOT NULL,
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY request_key (request_key),
			KEY credit_lookup (credit_id),
			KEY invoice_lookup (invoice_id)
		) ENGINE=InnoDB {$charset};";

		$tables[] = "CREATE TABLE {$prefix}pos_register_sessions (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			branch_id bigint(20) unsigned NOT NULL,
			user_id bigint(20) unsigned NOT NULL,
			opening_cash decimal(20,2) NOT NULL DEFAULT 0.00,
			expected_cash decimal(20,2) NOT NULL DEFAULT 0.00,
			counted_cash decimal(20,2) NULL,
			cash_difference decimal(20,2) NULL,
			status varchar(20) NOT NULL DEFAULT 'open',
			opened_at datetime NOT NULL,
			closed_at datetime NULL,
			close_note text NULL,
			PRIMARY KEY  (id),
			KEY user_status (user_id, status),
			KEY branch_status (branch_id, status),
			KEY opened_at (opened_at)
		) ENGINE=InnoDB {$charset};";

		$tables[] = "CREATE TABLE {$prefix}pos_parked_sales (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			session_id bigint(20) unsigned NOT NULL,
			user_id bigint(20) unsigned NOT NULL,
			label varchar(190) NOT NULL DEFAULT '',
			cart_data longtext NOT NULL,
			discount_type varchar(20) NOT NULL DEFAULT 'none',
			discount_value decimal(20,2) NOT NULL DEFAULT 0.00,
			status varchar(20) NOT NULL DEFAULT 'parked',
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			resumed_at datetime NULL,
			PRIMARY KEY  (id),
			KEY session_status (session_id, status),
			KEY user_session (user_id, session_id)
		) ENGINE=InnoDB {$charset};";

		$tables[] = "CREATE TABLE {$prefix}pos_sale_requests (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			request_key varchar(160) NOT NULL,
			user_id bigint(20) unsigned NOT NULL,
			payload_hash char(64) NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'processing',
			order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			result_json longtext NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY request_key (request_key),
			KEY user_status (user_id, status),
			KEY order_lookup (order_id)
		) ENGINE=InnoDB {$charset};";

		$tables[] = "CREATE TABLE {$prefix}pos_returns (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			order_id bigint(20) unsigned NOT NULL,
			session_id bigint(20) unsigned NOT NULL,
			request_key varchar(191) NOT NULL,
			credit_note_number varchar(40) NOT NULL,
			refund_method varchar(20) NOT NULL,
			amount decimal(20,2) NOT NULL DEFAULT 0.00,
			net_amount decimal(20,2) NOT NULL DEFAULT 0.00,
			tax_amount decimal(20,2) NOT NULL DEFAULT 0.00,
			journal_entry_id bigint(20) unsigned NOT NULL DEFAULT 0,
			accounting_error varchar(80) NOT NULL DEFAULT '',
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY request_key (request_key),
			UNIQUE KEY credit_note_number (credit_note_number),
			KEY order_lookup (order_id),
			KEY session_lookup (session_id)
		) ENGINE=InnoDB {$charset};";

		$tables[] = "CREATE TABLE {$prefix}pos_return_items (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			return_id bigint(20) unsigned NOT NULL,
			order_item_id bigint(20) unsigned NOT NULL,
			product_id bigint(20) unsigned NOT NULL,
			variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
			quantity decimal(20,6) NOT NULL,
			net_amount decimal(20,2) NOT NULL DEFAULT 0.00,
			tax_amount decimal(20,2) NOT NULL DEFAULT 0.00,
			unit_cost decimal(20,6) NOT NULL DEFAULT 0.000000,
			cost_amount decimal(20,2) NOT NULL DEFAULT 0.00,
			cost_status varchar(20) NOT NULL DEFAULT 'unknown',
			line_amount decimal(20,2) NOT NULL DEFAULT 0.00,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY return_lookup (return_id),
			KEY order_item_lookup (order_item_id)
		) ENGINE=InnoDB {$charset};";

		$tables[] = "CREATE TABLE {$prefix}accounts (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			account_code varchar(30) NOT NULL,
			name varchar(190) NOT NULL,
			account_type varchar(20) NOT NULL,
			normal_balance varchar(10) NOT NULL,
			is_system tinyint(1) NOT NULL DEFAULT 0,
			is_active tinyint(1) NOT NULL DEFAULT 1,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY account_code (account_code),
			KEY type_active (account_type, is_active)
		) ENGINE=InnoDB {$charset};";

		$tables[] = "CREATE TABLE {$prefix}journal_entries (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			entry_number varchar(40) NOT NULL,
			idempotency_key varchar(191) NOT NULL,
			entry_date date NOT NULL,
			description varchar(255) NOT NULL,
			source_type varchar(40) NOT NULL DEFAULT 'manual',
			source_id bigint(20) unsigned NOT NULL DEFAULT 0,
			reversal_of bigint(20) unsigned NULL,
			status varchar(20) NOT NULL DEFAULT 'posted',
			total_debit decimal(20,2) NOT NULL DEFAULT 0.00,
			total_credit decimal(20,2) NOT NULL DEFAULT 0.00,
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY entry_number (entry_number),
			UNIQUE KEY idempotency_key (idempotency_key),
			UNIQUE KEY reversal_of (reversal_of),
			KEY entry_date (entry_date),
			KEY source_lookup (source_type, source_id)
		) ENGINE=InnoDB {$charset};";

		$tables[] = "CREATE TABLE {$prefix}accounting_periods (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			start_date date NOT NULL,
			end_date date NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'closed',
			closed_by bigint(20) unsigned NOT NULL DEFAULT 0,
			closed_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY period_dates (start_date, end_date),
			KEY period_status (status, start_date, end_date)
		) ENGINE=InnoDB {$charset};";

		$tables[] = "CREATE TABLE {$prefix}journal_lines (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			entry_id bigint(20) unsigned NOT NULL,
			account_id bigint(20) unsigned NOT NULL,
			line_number int(10) unsigned NOT NULL,
			memo varchar(255) NOT NULL DEFAULT '',
			debit decimal(20,2) NOT NULL DEFAULT 0.00,
			credit decimal(20,2) NOT NULL DEFAULT 0.00,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY entry_lookup (entry_id, line_number),
			KEY account_entry (account_id, entry_id)
		) ENGINE=InnoDB {$charset};";

		$tables[] = "CREATE TABLE {$prefix}customer_invoices (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			invoice_number varchar(40) NOT NULL,
			request_key varchar(191) NOT NULL,
			customer_id bigint(20) unsigned NOT NULL DEFAULT 0,
			customer_name varchar(190) NOT NULL,
			customer_email varchar(190) NOT NULL DEFAULT '',
			issue_date date NOT NULL,
			due_date date NOT NULL,
			description varchar(255) NOT NULL,
			amount decimal(20,2) NOT NULL,
			paid_amount decimal(20,2) NOT NULL DEFAULT 0.00,
			credited_amount decimal(20,2) NOT NULL DEFAULT 0.00,
			status varchar(20) NOT NULL DEFAULT 'pending',
			journal_entry_id bigint(20) unsigned NOT NULL DEFAULT 0,
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY invoice_number (invoice_number),
			UNIQUE KEY request_key (request_key),
			KEY customer_status (customer_id, status),
			KEY customer_email (customer_email),
			KEY due_date (due_date)
		) ENGINE=InnoDB {$charset};";

		$tables[] = "CREATE TABLE {$prefix}customer_receipts (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			receipt_number varchar(40) NOT NULL,
			invoice_id bigint(20) unsigned NOT NULL,
			request_key varchar(191) NOT NULL,
			amount decimal(20,2) NOT NULL,
			applied_amount decimal(20,2) NOT NULL DEFAULT 0.00,
			credit_amount decimal(20,2) NOT NULL DEFAULT 0.00,
			payment_method varchar(20) NOT NULL,
			paid_date date NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'pending',
			journal_entry_id bigint(20) unsigned NOT NULL DEFAULT 0,
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY receipt_number (receipt_number),
			UNIQUE KEY request_key (request_key),
			KEY invoice_lookup (invoice_id),
			KEY paid_date (paid_date)
		) ENGINE=InnoDB {$charset};";

		$tables[] = "CREATE TABLE {$prefix}customer_credits (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			credit_number varchar(40) NOT NULL,
			request_key varchar(191) NOT NULL,
			customer_id bigint(20) unsigned NOT NULL DEFAULT 0,
			customer_name varchar(190) NOT NULL,
			customer_email varchar(190) NOT NULL DEFAULT '',
			issue_date date NOT NULL,
			description varchar(255) NOT NULL,
			amount decimal(20,2) NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'pending',
			journal_entry_id bigint(20) unsigned NOT NULL DEFAULT 0,
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY credit_number (credit_number),
			UNIQUE KEY request_key (request_key),
			KEY customer_lookup (customer_id, customer_email),
			KEY issue_date (issue_date)
		) ENGINE=InnoDB {$charset};";

		$tables[] = "CREATE TABLE {$prefix}customer_credit_applications (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			credit_id bigint(20) unsigned NOT NULL,
			invoice_id bigint(20) unsigned NOT NULL,
			request_key varchar(191) NOT NULL,
			amount decimal(20,2) NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'pending',
			journal_entry_id bigint(20) unsigned NOT NULL DEFAULT 0,
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY request_key (request_key),
			KEY credit_lookup (credit_id, status),
			KEY invoice_lookup (invoice_id, status)
		) ENGINE=InnoDB {$charset};";

		$tables[] = "CREATE TABLE {$prefix}bank_reconciliations (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			account_id bigint(20) unsigned NOT NULL,
			start_date date NOT NULL,
			end_date date NOT NULL,
			opening_balance decimal(20,2) NOT NULL DEFAULT 0.00,
			statement_closing_balance decimal(20,2) NOT NULL DEFAULT 0.00,
			status varchar(20) NOT NULL DEFAULT 'open',
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			reconciled_at datetime NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY account_period (account_id, start_date, end_date),
			KEY account_status (account_id, status),
			KEY statement_period (start_date, end_date)
		) ENGINE=InnoDB {$charset};";

		$tables[] = "CREATE TABLE {$prefix}bank_reconciliation_matches (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			reconciliation_id bigint(20) unsigned NOT NULL,
			journal_line_id bigint(20) unsigned NOT NULL,
			matched_by bigint(20) unsigned NOT NULL DEFAULT 0,
			matched_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY journal_line (journal_line_id),
			UNIQUE KEY reconciliation_line (reconciliation_id, journal_line_id),
			KEY reconciliation_lookup (reconciliation_id)
		) ENGINE=InnoDB {$charset};";

		$tables[] = "CREATE TABLE {$prefix}bank_statement_imports (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			reconciliation_id bigint(20) unsigned NOT NULL,
			file_hash char(64) NOT NULL,
			original_name varchar(255) NOT NULL DEFAULT '',
			total_rows int(10) unsigned NOT NULL DEFAULT 0,
			imported_rows int(10) unsigned NOT NULL DEFAULT 0,
			duplicate_rows int(10) unsigned NOT NULL DEFAULT 0,
			imported_by bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY reconciliation_file (reconciliation_id, file_hash),
			KEY reconciliation_lookup (reconciliation_id)
		) ENGINE=InnoDB {$charset};";

		$tables[] = "CREATE TABLE {$prefix}bank_statement_import_lines (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			reconciliation_id bigint(20) unsigned NOT NULL,
			import_id bigint(20) unsigned NOT NULL,
			transaction_date date NOT NULL,
			description text NOT NULL,
			reference varchar(190) NOT NULL DEFAULT '',
			amount decimal(20,2) NOT NULL,
			row_hash char(64) NOT NULL,
			matched_journal_line_id bigint(20) unsigned NOT NULL DEFAULT 0,
			imported_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY statement_row (reconciliation_id, row_hash),
			KEY import_lookup (import_id),
			KEY date_amount (transaction_date, amount)
		) ENGINE=InnoDB {$charset};";

		$tables[] = "CREATE TABLE {$prefix}audit_logs (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			action varchar(100) NOT NULL,
			object_type varchar(80) NOT NULL DEFAULT '',
			object_id bigint(20) unsigned NOT NULL DEFAULT 0,
			details longtext NULL,
			ip_hash char(64) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY user_action (user_id, action),
			KEY object_lookup (object_type, object_id),
			KEY created_at (created_at)
		) ENGINE=InnoDB {$charset};";

		foreach ( $tables as $sql ) {
			dbDelta( $sql );
		}

		// Every ledger table must support transactions and row-level locks. Older
		// WordPress installations may default new tables to MyISAM, so convert
		// any pre-existing non-InnoDB Gshoping table before accepting the schema.
		foreach ( $tables as $sql ) {
			if ( ! preg_match( '/CREATE TABLE\\s+([a-zA-Z0-9_]+)/i', $sql, $table_match ) ) {
				return;
			}
			$table_name = $table_match[1];
			$table_status = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS WHERE Name = %s', $table_name ) );
			if ( ! $table_status ) {
				return;
			}
			$table_status_data = array_change_key_case( get_object_vars( $table_status ) );
			if ( 'innodb' !== strtolower( (string) ( isset( $table_status_data['engine'] ) ? $table_status_data['engine'] : '' ) ) ) {
				if ( false === $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ENGINE=InnoDB', $table_name ) ) ) {
					return;
				}
				$table_status = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS WHERE Name = %s', $table_name ) );
				if ( ! $table_status ) {
					return;
				}
				$table_status_data = array_change_key_case( get_object_vars( $table_status ) );
				if ( 'innodb' !== strtolower( (string) ( isset( $table_status_data['engine'] ) ? $table_status_data['engine'] : '' ) ) ) {
					return;
				}
			}
		}

		// Do not mark an upgrade complete unless every declared table column exists.
		// dbDelta can leave a partially upgraded table without making the table itself disappear.
		foreach ( $tables as $sql ) {
			if ( ! preg_match( '/CREATE TABLE\\s+([a-zA-Z0-9_]+)\\s*\\((.*)\\)\\s*(?:ENGINE|DEFAULT|$)/is', $sql, $schema_match ) ) {
				return;
			}

			preg_match_all(
				'/^\\s*([a-zA-Z0-9_]+)\\s+(?:bigint|int|tinyint|varchar|char|text|longtext|mediumtext|decimal|date|datetime|timestamp|float|double|mediumint|smallint|blob|longblob|enum)\\b/im',
				$schema_match[2],
				$column_matches
			);
			$required_columns = isset( $column_matches[1] ) ? $column_matches[1] : array();
			$actual_columns   = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $schema_match[1] ) );
			if ( empty( $required_columns ) || ! is_array( $actual_columns ) || array_diff( $required_columns, $actual_columns ) ) {
				return;
			}
		}

		// The table names are built only from the trusted WordPress prefix.
		$required_tables = array( $prefix . 'branches', $prefix . 'stock_movements', $prefix . 'stock_balances', $prefix . 'stock_batches', $prefix . 'suppliers', $prefix . 'purchase_orders', $prefix . 'purchase_order_items', $prefix . 'purchase_receipts', $prefix . 'purchase_receipt_items', $prefix . 'supplier_invoices', $prefix . 'supplier_payments', $prefix . 'purchase_returns', $prefix . 'purchase_return_items', $prefix . 'supplier_credits', $prefix . 'supplier_credit_applications', $prefix . 'pos_register_sessions', $prefix . 'pos_parked_sales', $prefix . 'pos_sale_requests', $prefix . 'pos_returns', $prefix . 'pos_return_items', $prefix . 'accounts', $prefix . 'journal_entries', $prefix . 'journal_lines', $prefix . 'accounting_periods', $prefix . 'customer_invoices', $prefix . 'customer_receipts', $prefix . 'customer_credits', $prefix . 'customer_credit_applications', $prefix . 'bank_reconciliations', $prefix . 'bank_reconciliation_matches', $prefix . 'bank_statement_imports', $prefix . 'bank_statement_import_lines', $prefix . 'audit_logs' );
		foreach ( $required_tables as $table_name ) {
			$found_table = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table_name ) ) );
			if ( $table_name !== $found_table ) {
				return;
			}
		}

		$default_accounts = array(
			array( '1000', 'Cash on Hand', 'asset', 'debit' ),
			array( '1010', 'Bank Account', 'asset', 'debit' ),
			array( '1020', 'Card Clearing', 'asset', 'debit' ),
			array( '1030', 'Other Payment Clearing', 'asset', 'debit' ),
			array( '1100', 'Accounts Receivable', 'asset', 'debit' ),
			array( '1200', 'Inventory', 'asset', 'debit' ),
			array( '2000', 'Accounts Payable', 'liability', 'credit' ),
			array( '2100', 'Tax Payable - verify local treatment', 'liability', 'credit' ),
			array( '2200', 'Customer Credit Notes Payable', 'liability', 'credit' ),
			array( '3000', 'Owner Capital', 'equity', 'credit' ),
			array( '3100', 'Retained Earnings', 'equity', 'credit' ),
			array( '4000', 'Sales Revenue', 'income', 'credit' ),
			array( '4100', 'Sales Returns and Allowances', 'income', 'debit' ),
			array( '4200', 'Shipping Income', 'income', 'credit' ),
			array( '4300', 'Other Sales Income', 'income', 'credit' ),
			array( '5000', 'Cost of Goods Sold', 'expense', 'debit' ),
			array( '6000', 'Operating Expenses', 'expense', 'debit' ),
			array( '6100', 'Rent Expense', 'expense', 'debit' ),
			array( '6200', 'Salaries and Wages', 'expense', 'debit' ),
			array( '6300', 'Utilities Expense', 'expense', 'debit' ),
		);
		$account_table = $prefix . 'accounts';
		foreach ( $default_accounts as $account ) {
			$existing_account = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT id FROM %i WHERE account_code = %s',
					$account_table,
					$account[0]
				)
			);
			if ( null === $existing_account ) {
				$wpdb->insert(
					$account_table,
					array(
						'account_code'   => $account[0],
						'name'           => $account[1],
						'account_type'   => $account[2],
						'normal_balance' => $account[3],
						'is_system'      => 1,
						'is_active'      => 1,
						'created_at'     => current_time( 'mysql', true ),
						'updated_at'     => current_time( 'mysql', true ),
					),
					array( '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s' )
				);
			}
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table identifier is derived from the trusted WordPress prefix.
		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$prefix}branches" );
		if ( 0 === $count ) {
			$wpdb->insert(
				$prefix . 'branches',
				array(
					'name'       => 'Main Store',
					'code'       => 'MAIN',
					'address'    => '',
					'is_active'  => 1,
					'created_at' => current_time( 'mysql', true ),
					'updated_at' => current_time( 'mysql', true ),
				),
				array( '%s', '%s', '%s', '%d', '%s', '%s' )
			);
		}

		update_option( 'gshoping_db_version', GSHOPING_DB_VERSION, false );
	}

	/**
	 * Add granular capabilities to administrator and shop roles.
	 */
	public static function add_capabilities() {
		$caps = array(
			'gshoping_view_dashboard',
			'gshoping_manage_settings',
			'gshoping_manage_orders',
			'gshoping_manage_inventory',
			'gshoping_manage_purchases',
			'gshoping_use_pos',
			'gshoping_manage_accounting',
			'gshoping_view_reports',
		);

		$administrator = get_role( 'administrator' );
		if ( $administrator ) {
			foreach ( $caps as $cap ) {
				$administrator->add_cap( $cap );
			}
		}

		$roles = array(
			'gshoping_owner'       => array(
				'name' => 'Shop Owner',
				'caps' => $caps,
			),
			'gshoping_manager'     => array(
				'name' => 'Shop Manager',
				'caps' => array( 'gshoping_view_dashboard', 'gshoping_manage_inventory', 'gshoping_manage_purchases', 'gshoping_manage_orders', 'gshoping_use_pos', 'gshoping_view_reports' ),
			),
			'gshoping_cashier'     => array(
				'name' => 'Cashier',
				'caps' => array( 'gshoping_use_pos' ),
			),
			'gshoping_stock_staff' => array(
				'name' => 'Stock Staff',
				'caps' => array( 'gshoping_manage_inventory' ),
			),
			'gshoping_accountant'  => array(
				'name' => 'Accountant',
				'caps' => array( 'gshoping_manage_accounting', 'gshoping_view_reports' ),
			),
		);

		foreach ( $roles as $role_key => $definition ) {
			$role = get_role( $role_key );
			if ( ! $role ) {
				$role = add_role( $role_key, $definition['name'], array( 'read' => true ) );
			}
			if ( ! $role ) {
				continue;
			}

			// Enforce the plugin's allow-list and remove permissions left by older versions.
			foreach ( $caps as $cap ) {
				if ( in_array( $cap, $definition['caps'], true ) ) {
					$role->add_cap( $cap );
				} else {
					$role->remove_cap( $cap );
				}
			}
		}
	}
}
