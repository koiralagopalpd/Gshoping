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
		) {$charset};";

		$tables[] = "CREATE TABLE {$prefix}stock_movements (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			branch_id bigint(20) unsigned NOT NULL,
			product_id bigint(20) unsigned NOT NULL,
			variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
			movement_type varchar(40) NOT NULL,
			quantity decimal(20,6) NOT NULL,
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

		$tables[] = "CREATE TABLE {$prefix}pos_returns (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			order_id bigint(20) unsigned NOT NULL,
			session_id bigint(20) unsigned NOT NULL,
			request_key varchar(191) NOT NULL,
			credit_note_number varchar(40) NOT NULL,
			refund_method varchar(20) NOT NULL,
			amount decimal(20,2) NOT NULL DEFAULT 0.00,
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
			line_amount decimal(20,2) NOT NULL DEFAULT 0.00,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY return_lookup (return_id),
			KEY order_item_lookup (order_item_id)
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
		) {$charset};";

		foreach ( $tables as $sql ) {
			dbDelta( $sql );
		}

		// The table names are built only from the trusted WordPress prefix.
		$required_tables = array( $prefix . 'branches', $prefix . 'stock_movements', $prefix . 'stock_balances', $prefix . 'stock_batches', $prefix . 'suppliers', $prefix . 'purchase_orders', $prefix . 'purchase_order_items', $prefix . 'purchase_receipts', $prefix . 'purchase_receipt_items', $prefix . 'supplier_invoices', $prefix . 'supplier_payments', $prefix . 'purchase_returns', $prefix . 'purchase_return_items', $prefix . 'supplier_credits', $prefix . 'supplier_credit_applications', $prefix . 'pos_register_sessions', $prefix . 'pos_parked_sales', $prefix . 'pos_returns', $prefix . 'pos_return_items', $prefix . 'audit_logs' );
		foreach ( $required_tables as $table_name ) {
			$found_table = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table_name ) ) );
			if ( $table_name !== $found_table ) {
				return;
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
			'gshoping_owner'       => 'Shop Owner',
			'gshoping_manager'     => 'Shop Manager',
			'gshoping_cashier'     => 'Cashier',
			'gshoping_stock_staff' => 'Stock Staff',
			'gshoping_accountant'  => 'Accountant',
		);

		foreach ( $roles as $role_key => $role_name ) {
			if ( ! get_role( $role_key ) ) {
				add_role( $role_key, $role_name, array( 'read' => true ) );
			}
		}

		$role_caps = array(
			'gshoping_owner'       => $caps,
			'gshoping_manager'     => array( 'gshoping_view_dashboard', 'gshoping_manage_inventory', 'gshoping_manage_purchases', 'gshoping_manage_orders', 'gshoping_use_pos', 'gshoping_view_reports' ),
			'gshoping_cashier'     => array( 'gshoping_use_pos' ),
			'gshoping_stock_staff' => array( 'gshoping_manage_inventory' ),
			'gshoping_accountant'  => array( 'gshoping_manage_accounting', 'gshoping_view_reports' ),
		);

		foreach ( $role_caps as $role_key => $role_caps_list ) {
			$role = get_role( $role_key );
			if ( $role ) {
				foreach ( $role_caps_list as $cap ) {
					$role->add_cap( $cap );
				}
			}
		}
	}
}
