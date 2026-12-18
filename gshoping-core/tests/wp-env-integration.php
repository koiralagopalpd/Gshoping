<?php
/**
 * Real WordPress + WooCommerce integration smoke tests.
 *
 * Run inside wp-env with WP-CLI:
 * wp eval-file wp-content/plugins/gshoping-core/tests/wp-env-integration.php
 *
 * @package Gshoping
 */

/**
 * Stop the integration run when an assertion fails.
 *
 * @param bool   $condition Whether the assertion passed.
 * @param string $message  Human-readable assertion description.
 */
function gshoping_integration_assert( $condition, $message ) {
	if ( ! $condition ) {
		fwrite( STDERR, 'FAIL: ' . esc_html( $message ) . "\n" );
		exit( 1 );
	}
	fwrite( STDOUT, 'PASS: ' . esc_html( $message ) . "\n" );
}

gshoping_integration_assert( class_exists( 'WooCommerce' ), 'WooCommerce is active' );
gshoping_integration_assert( class_exists( 'Gshoping_Installer' ), 'Gshoping plugin is loaded' );
gshoping_integration_assert( class_exists( 'Gshoping_Privacy' ), 'Gshoping privacy integration is loaded' );
global $wpdb;
$engine_test_table = $wpdb->prefix . 'gshoping_audit_logs';
$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ENGINE=MyISAM', $engine_test_table ) );
$engine_before_upgrade = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS WHERE Name = %s', $engine_test_table ) );
$engine_before_data = $engine_before_upgrade ? array_change_key_case( get_object_vars( $engine_before_upgrade ) ) : array();
gshoping_integration_assert(
	isset( $engine_before_data['engine'] ) && 'MyISAM' === $engine_before_data['engine'],
	'Integration fixture can reproduce a legacy non-transactional Gshoping table'
);
Gshoping_Installer::install();
$engine_after_upgrade = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS WHERE Name = %s', $engine_test_table ) );
$engine_after_data = $engine_after_upgrade ? array_change_key_case( get_object_vars( $engine_after_upgrade ) ) : array();
$branch_engine_after_upgrade = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS WHERE Name = %s', $wpdb->prefix . 'gshoping_branches' ) );
$branch_engine_data = $branch_engine_after_upgrade ? array_change_key_case( get_object_vars( $branch_engine_after_upgrade ) ) : array();
gshoping_integration_assert(
	isset( $engine_after_data['engine'], $branch_engine_data['engine'] ) &&
	'InnoDB' === $engine_after_data['engine'] &&
	'InnoDB' === $branch_engine_data['engine'],
	'Schema upgrade converts legacy Gshoping tables to InnoDB for transactions and row-level locks'
);
$privacy_test_email = 'gshoping-privacy-test@example.com';
$wpdb->insert(
	$wpdb->prefix . 'gshoping_customer_invoices',
	array(
		'invoice_number' => 'PRIVACY-TEST-01',
		'request_key'    => 'privacy-test-request-01',
		'customer_id'    => 0,
		'customer_name'  => 'Privacy Test Customer',
		'customer_email' => $privacy_test_email,
		'issue_date'     => '2026-12-17',
		'due_date'       => '2026-12-17',
		'description'    => 'Privacy integration test',
		'amount'         => '10.00',
		'paid_amount'    => '0.00',
		'credited_amount' => '0.00',
		'status'         => 'pending',
		'journal_entry_id' => 0,
		'created_by'     => 0,
		'created_at'     => current_time( 'mysql', true ),
		'updated_at'     => current_time( 'mysql', true ),
	)
);
$privacy_export = Gshoping_Privacy::export_personal_data( $privacy_test_email, 1 );
gshoping_integration_assert( ! empty( $privacy_export['data'] ) && false !== strpos( wp_json_encode( $privacy_export['data'] ), $privacy_test_email ), 'Customer privacy exporter includes Gshoping invoice identity and financial details' );
$privacy_invoice_table = $wpdb->prefix . 'gshoping_customer_invoices';
$privacy_failure_filter = static function ( $query ) use ( $privacy_invoice_table, $wpdb ) {
	if ( 0 === strpos( $query, 'UPDATE' ) && false !== strpos( $query, $privacy_invoice_table ) ) {
		return 'UPDATE `' . $wpdb->prefix . 'gshoping_missing_privacy_table` SET customer_id = 0';
	}
	return $query;
};
add_filter( 'query', $privacy_failure_filter, 999 );
$privacy_erase_failure = Gshoping_Privacy::erase_personal_data( $privacy_test_email, 1 );
remove_filter( 'query', $privacy_failure_filter, 999 );
gshoping_integration_assert(
	isset( $privacy_erase_failure['done'], $privacy_erase_failure['messages'][0] ) && false === $privacy_erase_failure['done'] && false === $privacy_erase_failure['items_removed'] && false !== strpos( $privacy_erase_failure['messages'][0], 'database update failed' ),
	'Customer privacy eraser reports database failures and requests a retry instead of claiming success'
);
$privacy_erase = Gshoping_Privacy::erase_personal_data( $privacy_test_email, 1 );
$privacy_row = $wpdb->get_row( $wpdb->prepare( 'SELECT customer_name, customer_email FROM %i WHERE invoice_number = %s', $wpdb->prefix . 'gshoping_customer_invoices', 'PRIVACY-TEST-01' ) );
gshoping_integration_assert( ! empty( $privacy_erase['items_removed'] ) && $privacy_row && '' === $privacy_row->customer_email && 'Anonymized customer' === $privacy_row->customer_name, 'Customer privacy eraser anonymizes identifiers while preserving accounting records' );

gshoping_integration_assert( class_exists( 'Gshoping_Security' ), 'Authentication security module is loaded' );
// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Fixed synthetic address isolates this authentication test.
$_SERVER['REMOTE_ADDR'] = '192.0.2.45';
$throttle_username = 'gshoping-rate-limit-integration';
Gshoping_Security::clear_login_attempts( $throttle_username );
for ( $attempt = 0; $attempt < Gshoping_Security::MAX_FAILED_ATTEMPTS; $attempt++ ) {
	Gshoping_Security::record_login_failure( $throttle_username );
}
$throttled_login = Gshoping_Security::check_login_attempts( new WP_Error( 'incorrect_password', 'Invalid credentials.' ), $throttle_username, 'never-store-this-password' );
gshoping_integration_assert( is_wp_error( $throttled_login ) && 'gshoping_login_throttled' === $throttled_login->get_error_code(), 'Repeated failed logins are rate limited even when WordPress has already rejected the password' );
Gshoping_Security::clear_login_attempts( $throttle_username );
$released_login = Gshoping_Security::check_login_attempts( null, $throttle_username, 'not-a-real-password' );
gshoping_integration_assert( null === $released_login, 'Successful-login reset clears the rate-limit counter' );
unset( $_SERVER['REMOTE_ADDR'] );


gshoping_integration_assert( class_exists( 'Gshoping_Shipping' ), 'Order fulfilment service is loaded' );
gshoping_integration_assert( class_exists( 'Gshoping_Accounting' ), 'Double-entry accounting service is loaded' );
Gshoping_Accounting::init();
Gshoping_Customer_Finance::init();
gshoping_integration_assert( has_action( 'admin_post_gshoping_export_customer_receipts_csv', array( 'Gshoping_Customer_Finance', 'handle_export_receipts_csv' ) ), 'Customer receipt CSV export handler is registered' );
gshoping_integration_assert( has_action( 'admin_post_gshoping_record_simple_transaction', array( 'Gshoping_Accounting', 'handle_simple_transaction' ) ), 'Accountant income and expense form handler is registered' );
gshoping_integration_assert( has_action( 'admin_post_gshoping_export_journal_csv', array( 'Gshoping_Accounting', 'handle_export_journal_csv' ) ), 'Accountant journal CSV export handler is registered' );
gshoping_integration_assert( has_action( 'admin_post_gshoping_export_customer_receivables_csv', array( 'Gshoping_Accounting', 'handle_export_customer_receivables_csv' ) ), 'Customer receivables CSV export handler is registered' );
gshoping_integration_assert( has_action( 'woocommerce_order_details_after_order_table', array( 'Gshoping_Shipping', 'render_customer_tracking' ) ), 'Customer shipment tracking is hooked into authorized WooCommerce order details' );

gshoping_integration_assert( class_exists( 'Gshoping_Readiness' ), 'Store readiness diagnostics class is loaded' );
$readiness_checks = Gshoping_Readiness::get_checks();
$required_readiness_checks = array( 'woocommerce', 'currency', 'country', 'timezone', 'cart_page', 'checkout_page', 'myaccount_page', 'terms_page', 'payments', 'shipping', 'tax', 'https', 'emails' );
gshoping_integration_assert( empty( array_diff( $required_readiness_checks, array_keys( $readiness_checks ) ) ), 'Store readiness includes all required commerce configuration checks' );
gshoping_integration_assert( 'warning' === $readiness_checks['payments']['status'], 'Enabled payment methods remain review-only until a real provider transaction is verified' );
gshoping_integration_assert( false !== strpos( $readiness_checks['payments']['detail'], 'test transaction' ), 'Payment readiness explains the required provider test transaction' );
gshoping_integration_assert( 'warning' === $readiness_checks['emails']['status'], 'Transactional email remains review-only until delivery to a real mailbox is verified' );
gshoping_integration_assert( false !== strpos( $readiness_checks['emails']['detail'], 'does not send test emails' ), 'Email readiness discloses that no test email is sent by the diagnostic' );
gshoping_integration_assert(
	isset( $readiness_checks['shipping']['detail'] ) && false !== strpos( $readiness_checks['shipping']['detail'], 'Zone:' ),
	'Shipping readiness lists each WooCommerce zone and its location rules'
);
gshoping_integration_assert(
	in_array( $readiness_checks['shipping']['status'], array( 'warning', 'critical' ), true ),
	'Shipping readiness never labels unverified delivery coverage as launch-ready'
);
foreach ( $readiness_checks as $readiness_key => $readiness_check ) {
	gshoping_integration_assert(
		in_array( $readiness_check['status'], array( 'good', 'warning', 'critical' ), true ) && ! empty( $readiness_check['label'] ) && ! empty( $readiness_check['detail'] ) && wp_http_validate_url( $readiness_check['url'] ),
		'Store readiness check ' . $readiness_key . ' has a valid status, explanation and settings URL'
	);
}
wp_set_current_user( 1 );
Gshoping_Admin::init();
Gshoping_Audit::init();
gshoping_integration_assert( has_action( 'added_option', array( 'Gshoping_Audit', 'record_option_added' ) ), 'Store setting additions are audited' );
gshoping_integration_assert( has_action( 'updated_option', array( 'Gshoping_Audit', 'record_option_updated' ) ), 'Store setting updates are audited' );
gshoping_integration_assert( has_action( 'deleted_option', array( 'Gshoping_Audit', 'record_option_deleted' ) ), 'Store setting deletions are audited' );
$setting_audit_option = 'gshoping_integration_audit_setting';
add_option( $setting_audit_option, 'sensitive-test-value' );
update_option( $setting_audit_option, 'updated-sensitive-test-value' );
global $wpdb;
$setting_audit_rows = $wpdb->get_results( $wpdb->prepare( 'SELECT action, details FROM %i WHERE object_type = %s AND details LIKE %s ORDER BY id ASC', $wpdb->prefix . 'gshoping_audit_logs', 'wp_option', '%' . $wpdb->esc_like( $setting_audit_option ) . '%' ) );
gshoping_integration_assert( 2 === count( $setting_audit_rows ) && 'store_setting_added' === $setting_audit_rows[0]->action && 'store_setting_updated' === $setting_audit_rows[1]->action, 'Store option additions and updates create separate audit events' );
gshoping_integration_assert( false === strpos( wp_json_encode( $setting_audit_rows ), 'sensitive-test-value' ), 'Store settings audit never records old or new option values' );
delete_option( $setting_audit_option );
gshoping_integration_assert( has_action( 'admin_menu', array( 'Gshoping_Admin', 'menu' ) ), 'Gshoping admin menu is registered' );
gshoping_integration_assert( has_action( 'admin_post_gshoping_export_inventory_csv', array( 'Gshoping_Admin', 'export_inventory_csv' ) ), 'Inventory CSV export handler is registered' );
gshoping_integration_assert( has_action( 'admin_post_gshoping_print_inventory_report', array( 'Gshoping_Admin', 'print_inventory_report' ) ), 'Inventory print and save-as-PDF handler is registered' );
gshoping_integration_assert( current_user_can( 'gshoping_manage_settings' ), 'Administrator can review shop audit logs' );
Gshoping_Audit::record( 'integration_audit_screen_test', 'test_object', 987, array( 'safe_field' => 'visible test detail' ) );
ob_start();
Gshoping_Admin::render_audit_log_page();
$audit_screen_html = ob_get_clean();
gshoping_integration_assert( false !== strpos( $audit_screen_html, 'Audit log' ), 'Read-only audit log screen renders its heading' );
gshoping_integration_assert( false !== strpos( $audit_screen_html, 'integration_audit_screen_test' ), 'Audit log screen displays recorded activity' );
gshoping_integration_assert( false !== strpos( $audit_screen_html, 'visible test detail' ), 'Audit log screen displays safe event details' );
gshoping_integration_assert( false === strpos( $audit_screen_html, 'ip_hash' ), 'Audit log screen never exposes stored network address hashes' );

global $wpdb;
$expected_tables = array(
	$wpdb->prefix . 'gshoping_branches',
	$wpdb->prefix . 'gshoping_stock_movements',
	$wpdb->prefix . 'gshoping_stock_balances',
	$wpdb->prefix . 'gshoping_audit_logs',
	$wpdb->prefix . 'gshoping_suppliers',
	$wpdb->prefix . 'gshoping_purchase_orders',
	$wpdb->prefix . 'gshoping_purchase_order_items',
	$wpdb->prefix . 'gshoping_purchase_receipts',
	$wpdb->prefix . 'gshoping_purchase_receipt_items',
	$wpdb->prefix . 'gshoping_supplier_invoices',
	$wpdb->prefix . 'gshoping_supplier_payments',
	$wpdb->prefix . 'gshoping_purchase_returns',
	$wpdb->prefix . 'gshoping_purchase_return_items',
	$wpdb->prefix . 'gshoping_supplier_credits',
	$wpdb->prefix . 'gshoping_supplier_credit_applications',
	$wpdb->prefix . 'gshoping_pos_register_sessions',
	$wpdb->prefix . 'gshoping_pos_parked_sales',
	$wpdb->prefix . 'gshoping_pos_sale_requests',
	$wpdb->prefix . 'gshoping_pos_returns',
	$wpdb->prefix . 'gshoping_pos_return_items',
	$wpdb->prefix . 'gshoping_accounts',
	$wpdb->prefix . 'gshoping_journal_entries',
	$wpdb->prefix . 'gshoping_journal_lines',
	$wpdb->prefix . 'gshoping_customer_invoices',
	$wpdb->prefix . 'gshoping_customer_receipts',
	$wpdb->prefix . 'gshoping_customer_credits',
	$wpdb->prefix . 'gshoping_customer_credit_applications',
	$wpdb->prefix . 'gshoping_bank_reconciliations',
	$wpdb->prefix . 'gshoping_bank_reconciliation_matches',
);
foreach ( $expected_tables as $table ) {
	$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	gshoping_integration_assert( $table === $found, "Database table {$table} exists" );
}
$receipt_applied_column = $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $wpdb->prefix . 'gshoping_customer_receipts', 'applied_amount' ) );
$receipt_credit_column = $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $wpdb->prefix . 'gshoping_customer_receipts', 'credit_amount' ) );
gshoping_integration_assert( 'applied_amount' === $receipt_applied_column && 'credit_amount' === $receipt_credit_column, 'Schema v19 stores applied and excess customer receipt amounts separately' );

$balance_status = $wpdb->get_row(
	$wpdb->prepare(
		'SHOW TABLE STATUS LIKE %s',
		$wpdb->esc_like( $wpdb->prefix . 'gshoping_stock_balances' )
	)
);
$balance_status_data = $balance_status ? get_object_vars( $balance_status ) : array();
gshoping_integration_assert( isset( $balance_status_data['Engine'] ) && 'InnoDB' === $balance_status_data['Engine'], 'Stock balance table uses InnoDB row-level transactions' );

$movement_status = $wpdb->get_row(
	$wpdb->prepare(
		'SHOW TABLE STATUS LIKE %s',
		$wpdb->esc_like( $wpdb->prefix . 'gshoping_stock_movements' )
	)
);
$movement_status_data = $movement_status ? get_object_vars( $movement_status ) : array();
gshoping_integration_assert( isset( $movement_status_data['Engine'] ) && 'InnoDB' === $movement_status_data['Engine'], 'Stock movement ledger table uses InnoDB transactions' );

$pos_session_status = $wpdb->get_row(
	$wpdb->prepare(
		'SHOW TABLE STATUS LIKE %s',
		$wpdb->esc_like( $wpdb->prefix . 'gshoping_pos_register_sessions' )
	)
);
$pos_session_status_data = $pos_session_status ? get_object_vars( $pos_session_status ) : array();
gshoping_integration_assert( isset( $pos_session_status_data['Engine'] ) && 'InnoDB' === $pos_session_status_data['Engine'], 'POS register sessions use InnoDB row locks to serialize checkout, refunds and closure' );



$main_store = $wpdb->get_row( "SELECT * FROM {$wpdb->prefix}gshoping_branches WHERE code = 'MAIN'" );
gshoping_integration_assert( $main_store && 'Main Store' === $main_store->name, 'Main Store was installed' );

// Simulate an existing schema-v1 installation and verify the additive v2 upgrade.
$stock_balance_table = $wpdb->prefix . 'gshoping_stock_balances';
// This test database is disposable; drop only the newly introduced v2 table before running the migration.
$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', $stock_balance_table ) );
update_option( 'gshoping_db_version', '1' );
gshoping_maybe_upgrade();
$upgraded_balance_table = $wpdb->get_var(
	$wpdb->prepare(
		'SHOW TABLES LIKE %s',
		$wpdb->esc_like( $stock_balance_table )
	)
);
gshoping_integration_assert( $stock_balance_table === $upgraded_balance_table, 'Schema-v1 upgrade creates the stock balance table without resetting existing tables' );
gshoping_integration_assert( '24' === (string) get_option( 'gshoping_db_version' ), 'Schema upgrade advances the database version to 24' );

// Simulate a v9 site and verify the v10 POS tables are added without resetting existing data.
$pos_sessions_table = $wpdb->prefix . 'gshoping_pos_register_sessions';
$pos_parked_table   = $wpdb->prefix . 'gshoping_pos_parked_sales';
$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', $pos_sessions_table ) );
$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', $pos_parked_table ) );
update_option( 'gshoping_db_version', '9' );
gshoping_maybe_upgrade();
$restored_pos_sessions = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $pos_sessions_table ) ) );
$restored_pos_parked   = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $pos_parked_table ) ) );
gshoping_integration_assert( $pos_sessions_table === $restored_pos_sessions, 'Schema-v9 upgrade creates the POS register sessions table' );
gshoping_integration_assert( $pos_parked_table === $restored_pos_parked, 'Schema-v9 upgrade creates the POS parked sales table' );
gshoping_integration_assert( '24' === (string) get_option( 'gshoping_db_version' ), 'Schema-v9 upgrade completes at version 24' );


// Simulate a v10 site and verify POS return and credit-note tables are added safely.
$pos_returns_table = $wpdb->prefix . 'gshoping_pos_returns';
$pos_return_items_table = $wpdb->prefix . 'gshoping_pos_return_items';
$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', $pos_returns_table ) );
$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', $pos_return_items_table ) );
update_option( 'gshoping_db_version', '10' );
gshoping_maybe_upgrade();
$restored_pos_returns = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $pos_returns_table ) ) );
$restored_pos_return_items = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $pos_return_items_table ) ) );
gshoping_integration_assert( $pos_returns_table === $restored_pos_returns, 'Schema-v10 upgrade creates POS return records' );
gshoping_integration_assert( $pos_return_items_table === $restored_pos_return_items, 'Schema-v10 upgrade creates POS return line records' );
gshoping_integration_assert( '24' === (string) get_option( 'gshoping_db_version' ), 'Schema-v10 upgrade completes at version 24' );

$cashier = get_role( 'gshoping_cashier' );
gshoping_integration_assert( $cashier && $cashier->has_cap( 'gshoping_use_pos' ), 'Cashier role has POS capability' );
gshoping_integration_assert( ! $cashier->has_cap( 'gshoping_manage_accounting' ), 'Cashier cannot manage accounting' );
gshoping_integration_assert( ! $cashier->has_cap( 'gshoping_manage_orders' ), 'Cashier cannot manage order fulfilment' );
$manager_role = get_role( 'gshoping_manager' );
gshoping_integration_assert( $manager_role && $manager_role->has_cap( 'gshoping_manage_orders' ), 'Shop manager can manage order fulfilment' );

// Existing schema-v11 stores receive the new fulfilment capability without destructive changes.
update_option( 'gshoping_db_version', '11' );
gshoping_maybe_upgrade();
gshoping_integration_assert( '24' === (string) get_option( 'gshoping_db_version' ), 'Schema-v11 upgrade advances safely to version 24' );
$manager_role = get_role( 'gshoping_manager' );
gshoping_integration_assert( $manager_role && $manager_role->has_cap( 'gshoping_manage_orders' ), 'Schema-v11 upgrade grants order fulfilment permission to managers' );

// Existing schema-v12 stores receive the accounting tables and default chart additively.
$accounts_table = $wpdb->prefix . 'gshoping_accounts';
$journal_entries_table = $wpdb->prefix . 'gshoping_journal_entries';
$journal_lines_table = $wpdb->prefix . 'gshoping_journal_lines';
$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', $journal_lines_table ) );
$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', $journal_entries_table ) );
$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', $accounts_table ) );
update_option( 'gshoping_db_version', '12' );
gshoping_maybe_upgrade();
foreach ( array( $accounts_table, $journal_entries_table, $journal_lines_table ) as $accounting_table ) {
	$restored_accounting_table = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $accounting_table ) ) );
	gshoping_integration_assert( $accounting_table === $restored_accounting_table, 'Schema-v12 upgrade creates accounting table ' . $accounting_table );
}
gshoping_integration_assert( '24' === (string) get_option( 'gshoping_db_version' ), 'Schema-v12 upgrade advances safely to version 24' );

$pos_returns_table = $wpdb->prefix . 'gshoping_pos_returns';
$pos_return_items_table = $wpdb->prefix . 'gshoping_pos_return_items';
foreach ( array( 'net_amount', 'tax_amount', 'journal_entry_id', 'accounting_error' ) as $return_column ) {
	$wpdb->query(
		$wpdb->prepare(
			'ALTER TABLE %i DROP COLUMN %i',
			$pos_returns_table,
			$return_column
		)
	);
}
foreach ( array( 'net_amount', 'tax_amount' ) as $return_item_column ) {
	$wpdb->query(
		$wpdb->prepare(
			'ALTER TABLE %i DROP COLUMN %i',
			$pos_return_items_table,
			$return_item_column
		)
	);
}
update_option( 'gshoping_db_version', '13' );
gshoping_maybe_upgrade();
foreach ( array( 'net_amount', 'tax_amount', 'journal_entry_id', 'accounting_error' ) as $return_column ) {
	$return_column_exists = $wpdb->get_var(
		$wpdb->prepare(
			'SHOW COLUMNS FROM %i LIKE %s',
			$pos_returns_table,
			$return_column
		)
	);
	gshoping_integration_assert( $return_column_exists, 'Schema-v13 upgrade adds POS return accounting column ' . $return_column );
}
foreach ( array( 'net_amount', 'tax_amount' ) as $return_item_column ) {
	$return_item_column_exists = $wpdb->get_var(
		$wpdb->prepare(
			'SHOW COLUMNS FROM %i LIKE %s',
			$pos_return_items_table,
			$return_item_column
		)
	);
	gshoping_integration_assert( $return_item_column_exists, 'Schema-v13 upgrade adds POS return item column ' . $return_item_column );
}
gshoping_integration_assert( '24' === (string) get_option( 'gshoping_db_version' ), 'Schema-v13 upgrade completes at version 24' );

$stock_balances_table = $wpdb->prefix . 'gshoping_stock_balances';
$stock_movements_table = $wpdb->prefix . 'gshoping_stock_movements';
$purchase_receipt_items_table = $wpdb->prefix . 'gshoping_purchase_receipt_items';
foreach ( array( 'inventory_value', 'cost_complete' ) as $cost_column ) {
	$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN %i', $stock_balances_table, $cost_column ) );
}
foreach ( array( 'unit_cost', 'total_cost', 'cost_status' ) as $cost_column ) {
	$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN %i', $stock_movements_table, $cost_column ) );
}
foreach ( array( 'unit_cost', 'total_cost' ) as $cost_column ) {
	$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN %i', $purchase_receipt_items_table, $cost_column ) );
}
foreach ( array( 'unit_cost', 'cost_amount', 'cost_status' ) as $cost_column ) {
	$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN %i', $pos_return_items_table, $cost_column ) );
}
update_option( 'gshoping_db_version', '14' );
gshoping_maybe_upgrade();
$schema_v15_columns = array(
	$stock_balances_table => array( 'inventory_value', 'cost_complete' ),
	$stock_movements_table => array( 'unit_cost', 'total_cost', 'cost_status' ),
	$purchase_receipt_items_table => array( 'unit_cost', 'total_cost' ),
	$pos_return_items_table => array( 'unit_cost', 'cost_amount', 'cost_status' ),
);
foreach ( $schema_v15_columns as $table_name => $column_names ) {
	foreach ( $column_names as $column_name ) {
		$column_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table_name, $column_name ) );
		gshoping_integration_assert( $column_exists, 'Schema-v14 upgrade adds cost-tracking column ' . $column_name );
	}
}
gshoping_integration_assert( '24' === (string) get_option( 'gshoping_db_version' ), 'Schema-v14 upgrade completes at version 24' );
$bank_reconciliations_table = $wpdb->prefix . 'gshoping_bank_reconciliations';
$bank_reconciliation_matches_table = $wpdb->prefix . 'gshoping_bank_reconciliation_matches';
$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', $bank_reconciliations_table ) );
$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', $bank_reconciliation_matches_table ) );
update_option( 'gshoping_db_version', '15' );
gshoping_maybe_upgrade();
$restored_bank_reconciliations = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $bank_reconciliations_table ) ) );
$restored_bank_matches = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $bank_reconciliation_matches_table ) ) );
gshoping_integration_assert( $bank_reconciliations_table === $restored_bank_reconciliations, 'Schema-v15 upgrade creates the bank reconciliation table' );
gshoping_integration_assert( $bank_reconciliation_matches_table === $restored_bank_matches, 'Schema-v15 upgrade creates the bank reconciliation matches table' );
$bank_statement_imports_table = $wpdb->prefix . 'gshoping_bank_statement_imports';
$bank_statement_lines_table = $wpdb->prefix . 'gshoping_bank_statement_import_lines';
gshoping_integration_assert( $bank_statement_imports_table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $bank_statement_imports_table ) ) ), 'Schema-v22 upgrade creates bank statement import records' );
gshoping_integration_assert( $bank_statement_lines_table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $bank_statement_lines_table ) ) ), 'Schema-v22 upgrade creates imported bank statement transaction rows' );
gshoping_integration_assert( '24' === (string) get_option( 'gshoping_db_version' ), 'Schema-v15 upgrade completes at version 24' );

// Re-running the complete additive installer must preserve existing business data.
$branch_count_before_reinstall = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}gshoping_branches" );
$account_count_before_reinstall = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}gshoping_accounts" );
$audit_count_before_reinstall = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}gshoping_audit_logs" );
$main_store_id_before_reinstall = (int) $main_store->id;
Gshoping_Installer::install();
$branch_count_after_reinstall = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}gshoping_branches" );
$account_count_after_reinstall = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}gshoping_accounts" );
$audit_count_after_reinstall = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}gshoping_audit_logs" );
$main_store_after_reinstall = $wpdb->get_row( $wpdb->prepare( 'SELECT id, name, code FROM %i WHERE id = %d', $wpdb->prefix . 'gshoping_branches', $main_store_id_before_reinstall ) );
gshoping_integration_assert( $branch_count_before_reinstall === $branch_count_after_reinstall && $main_store_after_reinstall && 'Main Store' === $main_store_after_reinstall->name && 'MAIN' === $main_store_after_reinstall->code, 'Repeated additive install preserves the existing Main Store record without creating duplicates' );
gshoping_integration_assert( $account_count_before_reinstall === $account_count_after_reinstall, 'Repeated additive install does not duplicate or remove chart-of-account records' );
gshoping_integration_assert( $audit_count_before_reinstall === $audit_count_after_reinstall, 'Repeated additive install preserves the existing audit history' );
gshoping_integration_assert( '24' === (string) get_option( 'gshoping_db_version' ), 'Repeated additive install retains the current schema version' );
$accountant_role = get_role( 'gshoping_accountant' );
gshoping_integration_assert( $accountant_role && $accountant_role->has_cap( 'gshoping_manage_accounting' ), 'Accountant role can manage accounting' );
$owner_role = get_role( 'gshoping_owner' );
$stock_staff_role = get_role( 'gshoping_stock_staff' );
gshoping_integration_assert( $owner_role && $owner_role->has_cap( 'gshoping_manage_settings' ), 'Owner role has full shop-management capability' );
gshoping_integration_assert( $stock_staff_role && $stock_staff_role->has_cap( 'gshoping_manage_inventory' ) && ! $stock_staff_role->has_cap( 'gshoping_use_pos' ), 'Stock Staff can manage inventory but cannot use POS' );
gshoping_integration_assert( $accountant_role && $accountant_role->has_cap( 'gshoping_view_reports' ) && ! $accountant_role->has_cap( 'gshoping_manage_inventory' ), 'Accountant can view reports but cannot manage inventory' );

// Verify every shop role against the complete Gshoping capability allow-list.
$gshoping_capabilities = array(
	'gshoping_view_dashboard',
	'gshoping_manage_settings',
	'gshoping_manage_orders',
	'gshoping_manage_inventory',
	'gshoping_manage_purchases',
	'gshoping_use_pos',
	'gshoping_manage_accounting',
	'gshoping_view_reports',
);
$role_capability_expectations = array(
	'administrator'        => $gshoping_capabilities,
	'gshoping_owner'       => $gshoping_capabilities,
	'gshoping_manager'     => array( 'gshoping_view_dashboard', 'gshoping_manage_orders', 'gshoping_manage_inventory', 'gshoping_manage_purchases', 'gshoping_use_pos', 'gshoping_view_reports' ),
	'gshoping_cashier'     => array( 'gshoping_use_pos' ),
	'gshoping_stock_staff' => array( 'gshoping_manage_inventory' ),
	'gshoping_accountant'  => array( 'gshoping_manage_accounting', 'gshoping_view_reports' ),
);
foreach ( $role_capability_expectations as $role_name => $expected_capabilities ) {
	$shop_role = get_role( $role_name );
	gshoping_integration_assert( $shop_role, 'Role ' . $role_name . ' exists after capability installation' );
	$actual_capabilities = array();
	foreach ( $gshoping_capabilities as $capability ) {
		if ( $shop_role->has_cap( $capability ) ) {
			$actual_capabilities[] = $capability;
		}
	}
	sort( $actual_capabilities );
	sort( $expected_capabilities );
	gshoping_integration_assert( $expected_capabilities === $actual_capabilities, 'Role ' . $role_name . ' has exactly its approved Gshoping capability set' );
}


gshoping_integration_assert( taxonomy_exists( 'product_brand' ), 'Product brand taxonomy is registered' );

$user_id = get_current_user_id();
gshoping_integration_assert( user_can( $user_id, 'manage_woocommerce' ), 'Integration runner has WooCommerce manager capability' );

$invalid_journal_header = Gshoping_Accounting::post_entry(
	array(
		'entry_date'      => array( '2026-12-15' ),
		'description'     => 'Invalid array header test',
		'idempotency_key' => 'integration-journal-invalid-header-001',
		'lines'           => array(),
	)
);
gshoping_integration_assert( is_wp_error( $invalid_journal_header ) && 'gshoping_journal_date_invalid' === $invalid_journal_header->get_error_code(), 'Journal header rejects array values instead of triggering a type error' );

$accounting_accounts = Gshoping_Accounting::get_accounts();
gshoping_integration_assert( count( $accounting_accounts ) >= 20, 'Default chart of accounts is seeded on schema installation' );
$cash_account_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE account_code = %s', $accounts_table, '1000' ) );
$sales_account_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE account_code = %s', $accounts_table, '4000' ) );
$inventory_account_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE account_code = %s', $accounts_table, '1200' ) );
gshoping_integration_assert( $cash_account_id > 0 && $sales_account_id > 0 && $inventory_account_id > 0, 'Default cash, sales and inventory accounts are available' );

$custom_account_id = Gshoping_Accounting::create_account(
	array(
		'account_code'   => '7000',
		'name'           => 'Advertising Expense',
		'account_type'   => 'expense',
		'normal_balance' => 'debit',
	)
);
gshoping_integration_assert( is_int( $custom_account_id ) && $custom_account_id > 0, 'Accountant can create a custom chart account' );

// Account edits and journal posting must serialize on the same account lock.
// A second database connection holds the lock while the application request is attempted.
$account_lock_name = 'gshoping_acct_' . substr( hash( 'sha256', $wpdb->prefix . ':' . $custom_account_id ), 0, 40 );
$lock_connection = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
$account_lock_held = '1' === (string) $lock_connection->get_var( $lock_connection->prepare( 'SELECT GET_LOCK(%s, 0)', $account_lock_name ) );
gshoping_integration_assert( $account_lock_held, 'Independent database connection can hold the account serialization lock' );
if ( $account_lock_held ) {
	$blocked_account_update = Gshoping_Accounting::update_account( $custom_account_id, array( 'name' => 'Must Not Race' ) );
	gshoping_integration_assert(
		is_wp_error( $blocked_account_update ) && 'gshoping_account_lock_failed' === $blocked_account_update->get_error_code(),
		'Account edits wait for an in-flight journal and fail safely on lock timeout'
	);
	$blocked_journal = Gshoping_Accounting::post_entry(
		array(
			'entry_date'      => '2026-12-15',
			'description'     => 'Account lock concurrency test',
			'idempotency_key' => 'integration-account-lock-001',
			'lines'           => array(
				array(
					'account_id' => $custom_account_id,
					'debit'      => '1.00',
					'credit'     => '0',
				),
				array(
					'account_id' => $cash_account_id,
					'debit'      => '0',
					'credit'     => '1.00',
				),
			),
		)
	);
	gshoping_integration_assert(
		is_wp_error( $blocked_journal ) && 'gshoping_account_lock_failed' === $blocked_journal->get_error_code(),
		'Journal posting cannot race an account edit'
	);
	$lock_connection->get_var( $lock_connection->prepare( 'SELECT RELEASE_LOCK(%s)', $account_lock_name ) );
}
$lock_connection->close();
$duplicate_account = Gshoping_Accounting::create_account(
	array(
		'account_code'   => '7000',
		'name'           => 'Duplicate Account',
		'account_type'   => 'expense',
		'normal_balance' => 'debit',
	)
);
gshoping_integration_assert( is_wp_error( $duplicate_account ) && 'gshoping_account_code_exists' === $duplicate_account->get_error_code(), 'Duplicate account codes are rejected' );
$system_account_update = Gshoping_Accounting::update_account(
	$cash_account_id,
	array( 'name' => 'Renamed System Cash Account' )
);
gshoping_integration_assert( is_wp_error( $system_account_update ) && 'gshoping_account_locked' === $system_account_update->get_error_code(), 'System chart accounts cannot be edited' );
$custom_account_update = Gshoping_Accounting::update_account(
	$custom_account_id,
	array(
		'account_code'   => '7000',
		'name'           => 'Marketing and Advertising',
		'account_type'   => 'expense',
		'normal_balance' => 'debit',
		'is_active'      => '1',
	)
);
gshoping_integration_assert( true === $custom_account_update && 'Marketing and Advertising' === Gshoping_Accounting::get_account( $custom_account_id )->name, 'Custom account details can be updated before journal activity' );



$temporary_account_id = Gshoping_Accounting::create_account(
	array(
		'account_code'   => '7990',
		'name'           => 'Temporary Clearing',
		'account_type'   => 'asset',
		'normal_balance' => 'debit',
	)
);
$deactivate_temporary = Gshoping_Accounting::update_account(
	$temporary_account_id,
	array( 'is_active' => '0' )
);
gshoping_integration_assert( true === $deactivate_temporary && 0 === (int) Gshoping_Accounting::get_account( $temporary_account_id )->is_active, 'Unused custom accounts can be deactivated' );
$reactivate_temporary = Gshoping_Accounting::update_account(
	$temporary_account_id,
	array( 'is_active' => '1' )
);
gshoping_integration_assert( true === $reactivate_temporary, 'Inactive custom accounts can be reactivated' );

$unbalanced_entry = Gshoping_Accounting::post_entry(
	array(
		'entry_date'      => '2026-12-15',
		'description'     => 'Rejected unbalanced test',
		'idempotency_key' => 'integration-journal-unbalanced-001',
		'lines'           => array(
			array(
				'account_id' => $cash_account_id,
				'debit'      => '100.00',
				'credit'     => '0',
			),
			array(
				'account_id' => $sales_account_id,
				'debit'      => '0',
				'credit'     => '90.00',
			),
		),
	)
);
gshoping_integration_assert( is_wp_error( $unbalanced_entry ) && 'gshoping_journal_unbalanced' === $unbalanced_entry->get_error_code(), 'Unbalanced journal entries are rejected before posting' );

$journal_input = array(
	'entry_date'      => '2026-12-15',
	'description'     => 'Integration test cash sale journal',
	'idempotency_key' => 'integration-journal-balanced-001',
	'lines'           => array(
		array(
			'account_id' => $cash_account_id,
			'debit'      => '100.00',
			'credit'     => '0',
			'memo'       => 'Cash received',
		),
		array(
			'account_id' => $sales_account_id,
			'debit'      => '0',
			'credit'     => '100.00',
			'memo'       => 'Sales income',
		),
	),
);
$journal_id = Gshoping_Accounting::post_entry( $journal_input );
gshoping_integration_assert( is_int( $journal_id ) && $journal_id > 0, 'A balanced manual journal entry posts successfully' );
$journal = Gshoping_Accounting::get_entry( $journal_id );
gshoping_integration_assert( $journal && 'posted' === $journal->status && 2 === count( $journal->lines ), 'Posted journal header and its two lines are persisted' );
gshoping_integration_assert( '100.00' === $journal->total_debit && '100.00' === $journal->total_credit, 'Journal header stores equal debit and credit totals' );
$journal_replay = Gshoping_Accounting::post_entry( $journal_input );
gshoping_integration_assert( $journal_id === $journal_replay, 'Repeating an identical journal request returns the original entry without duplicating it' );
$conflicting_journal_input = $journal_input;
$conflicting_journal_input['description'] = 'Conflicting journal payload';
$conflicting_journal_replay = Gshoping_Accounting::post_entry( $conflicting_journal_input );
gshoping_integration_assert(
	is_wp_error( $conflicting_journal_replay ) && 'gshoping_journal_key_conflict' === $conflicting_journal_replay->get_error_code(),
	'Reusing a journal request key with different details is rejected instead of silently returning the old journal'
);

$expense_journal_id = Gshoping_Accounting::post_entry(
	array(
		'entry_date'      => '2026-12-15',
		'description'     => 'Integration test expense journal',
		'idempotency_key' => 'integration-journal-expense-001',
		'lines'           => array(
			array(
				'account_id' => $custom_account_id,
				'debit'      => '25.00',
				'credit'     => '0',
			),
			array(
				'account_id' => $cash_account_id,
				'debit'      => '0',
				'credit'     => '25.00',
			),
		),
	)
);
gshoping_integration_assert( is_int( $expense_journal_id ) && $expense_journal_id > 0, 'Custom accounts can be used in balanced journal entries' );
$locked_account_type = Gshoping_Accounting::update_account(
	$custom_account_id,
	array(
		'account_code'   => '7001',
		'name'           => 'Marketing and Advertising',
		'account_type'   => 'asset',
		'normal_balance' => 'debit',
		'is_active'      => '1',
	)
);
gshoping_integration_assert( is_wp_error( $locked_account_type ) && 'gshoping_account_history_locked' === $locked_account_type->get_error_code(), 'Account code and type are locked after journal activity' );
$deactivate_used_account = Gshoping_Accounting::update_account(
	$custom_account_id,
	array(
		'account_code'   => '7000',
		'name'           => 'Marketing and Advertising',
		'account_type'   => 'expense',
		'normal_balance' => 'debit',
		'is_active'      => '0',
	)
);
gshoping_integration_assert( is_wp_error( $deactivate_used_account ) && 'gshoping_account_has_activity' === $deactivate_used_account->get_error_code(), 'Accounts with journal activity cannot be deactivated' );

$invalid_account_entry = Gshoping_Accounting::post_entry(
	array(
		'entry_date'      => '2026-12-15',
		'description'     => 'Invalid account test',
		'idempotency_key' => 'integration-journal-invalid-account-001',
		'lines'           => array(
			array(
				'account_id' => 999999,
				'debit'      => '10.00',
				'credit'     => '0',
			),
			array(
				'account_id' => $sales_account_id,
				'debit'      => '0',
				'credit'     => '10.00',
			),
		),
	)
);
gshoping_integration_assert( is_wp_error( $invalid_account_entry ) && 'gshoping_journal_account_invalid' === $invalid_account_entry->get_error_code(), 'Journal entries reject unknown or inactive accounts' );

$previous_entry_get = isset( $_GET['entry_id'] ) ? sanitize_text_field( wp_unslash( $_GET['entry_id'] ) ) : null;
$_GET['entry_id'] = (string) $journal_id;
ob_start();
Gshoping_Accounting::render_page();
$reversal_form_html = ob_get_clean();
if ( null === $previous_entry_get ) {
	unset( $_GET['entry_id'] );
} else {
	$_GET['entry_id'] = $previous_entry_get;
}
gshoping_integration_assert( false !== strpos( $reversal_form_html, 'Reverse this posted entry' ) && false !== strpos( $reversal_form_html, 'gshoping_reverse_journal_entry' ), 'Journal details expose a protected full-reversal form' );

$reversal_id = Gshoping_Accounting::reverse_entry( $journal_id, 'integration-journal-reversal-001', '2026-12-16' );
gshoping_integration_assert( is_int( $reversal_id ) && $reversal_id > 0, 'A posted journal entry can be reversed with a new balanced entry' );
$reversal = Gshoping_Accounting::get_entry( $reversal_id );
gshoping_integration_assert( $reversal && (int) $journal_id === (int) $reversal->reversal_of, 'Reversal entry keeps a permanent link to its original journal' );
gshoping_integration_assert(
	'0.00' === $reversal->lines[0]->debit && '100.00' === $reversal->lines[0]->credit && '100.00' === $reversal->lines[1]->debit && '0.00' === $reversal->lines[1]->credit,
	'Reversal swaps every original debit and credit line'
);
$duplicate_reversal = Gshoping_Accounting::reverse_entry( $journal_id, 'integration-journal-reversal-002', '2026-12-17' );
gshoping_integration_assert( is_wp_error( $duplicate_reversal ) && 'gshoping_journal_already_reversed' === $duplicate_reversal->get_error_code(), 'A journal entry cannot be reversed more than once' );

$cash_ledger = Gshoping_Accounting::get_general_ledger( $cash_account_id, '2026-12-15', '2026-12-16' );
gshoping_integration_assert( is_array( $cash_ledger ) && 3 === count( $cash_ledger['lines'] ), 'General ledger returns the account activity in date order' );
gshoping_integration_assert( '0.00' === $cash_ledger['opening_balance'] && '-25.00' === $cash_ledger['closing_balance'], 'General ledger calculates exact opening and running closing balances' );
$income_statement = Gshoping_Accounting::get_income_statement( '2026-12-15', '2026-12-16' );
gshoping_integration_assert(
	is_array( $income_statement ) && '0.00' === $income_statement['income_total'] && '25.00' === $income_statement['expense_total'] && '-25.00' === $income_statement['net_income'],
	'Income statement reports net income from posted income and expense accounts'
);
$cash_flow_summary = Gshoping_Accounting::get_cash_flow_summary( '2026-12-15', '2026-12-16' );
gshoping_integration_assert(
	is_array( $cash_flow_summary ) && '100.00' === $cash_flow_summary['inflows'] && '125.00' === $cash_flow_summary['outflows'] && '-25.00' === $cash_flow_summary['net_change'] && '-25.00' === $cash_flow_summary['closing_balance'],
	'Cash-flow summary totals posted cash inflows, outflows and closing balance correctly'
);
$balance_sheet = Gshoping_Accounting::get_balance_sheet( '2026-12-16' );
gshoping_integration_assert(
	is_array( $balance_sheet ) && '-25.00' === $balance_sheet['asset_total'] && '-25.00' === $balance_sheet['unclosed_earnings'] && true === $balance_sheet['is_balanced'],
	'Balance sheet includes unclosed earnings and remains balanced as of the selected date'
);

$trial_balance = Gshoping_Accounting::get_trial_balance();
$trial_debit_total = 0.0;
$trial_credit_total = 0.0;
foreach ( $trial_balance as $trial_row ) {
	$trial_debit_total += (float) $trial_row->debit_total;
	$trial_credit_total += (float) $trial_row->credit_total;
}
gshoping_integration_assert( abs( $trial_debit_total - $trial_credit_total ) < 0.001, 'Trial balance totals remain equal after posting and reversal' );
gshoping_integration_assert( false !== has_action( 'admin_post_gshoping_export_trial_balance_csv', array( 'Gshoping_Accounting', 'handle_export_trial_balance_csv' ) ) && false !== has_action( 'admin_post_gshoping_export_general_ledger_csv', array( 'Gshoping_Accounting', 'handle_export_general_ledger_csv' ) ), 'Trial balance and general ledger CSV export handlers are registered' );
ob_start();
Gshoping_Accounting::render_page();
$accounting_page_html = ob_get_clean();
gshoping_integration_assert(
	false !== strpos( $accounting_page_html, 'Chart of accounts' ) && false !== strpos( $accounting_page_html, 'Record income or expense' ) && false !== strpos( $accounting_page_html, 'Post a manual journal entry' ) && false !== strpos( $accounting_page_html, 'Trial balance' ) && false !== strpos( $accounting_page_html, 'Cash-flow summary' ) && false !== strpos( $accounting_page_html, 'Download trial balance CSV' ),
	'Accounting admin page renders the chart, journal form and trial balance'
);

$report_render_original_get = $_GET;
$_GET['report'] = 'cash_flow';
ob_start();
Gshoping_Accounting::render_page();
$cash_report_html = ob_get_clean();
gshoping_integration_assert(
	false !== strpos( $cash_report_html, 'Operating activities' )
		&& false !== strpos( $cash_report_html, 'Investing activities' )
		&& false !== strpos( $cash_report_html, 'Financing activities' )
		&& false !== strpos( $cash_report_html, 'Unclassified / mapping review' ),
	'Cash-flow report renders all classifications and reconciliation remainder'
);
$_GET['report'] = 'tax_control';
ob_start();
Gshoping_Accounting::render_page();
$tax_report_html = ob_get_clean();
gshoping_integration_assert( false !== strpos( $tax_report_html, 'Tax control account movement (2100)' ) && false !== strpos( $tax_report_html, 'not a VAT calculation' ), 'Tax control report clearly identifies its non-statutory scope' );
$_GET['report'] = 'control_reconciliation';
ob_start();
Gshoping_Accounting::render_page();
$control_reconciliation_html = ob_get_clean();
gshoping_integration_assert( false !== strpos( $control_reconciliation_html, 'Control-ledger reconciliation' ) && false !== strpos( $control_reconciliation_html, 'Accounts receivable (1100)' ), 'Control-ledger reconciliation report renders AR, AP and inventory checks' );
$_GET = $report_render_original_get;

$previous_report_get = isset( $_GET['report'] ) ? sanitize_text_field( wp_unslash( $_GET['report'] ) ) : null;
$previous_ledger_get = isset( $_GET['ledger_account'] ) ? sanitize_text_field( wp_unslash( $_GET['ledger_account'] ) ) : null;
$previous_report_from_get = isset( $_GET['report_from'] ) ? sanitize_text_field( wp_unslash( $_GET['report_from'] ) ) : null;
$previous_report_to_get = isset( $_GET['report_to'] ) ? sanitize_text_field( wp_unslash( $_GET['report_to'] ) ) : null;
$previous_balance_as_of_get = isset( $_GET['balance_as_of'] ) ? sanitize_text_field( wp_unslash( $_GET['balance_as_of'] ) ) : null;
$_GET['report'] = 'general_ledger';
$_GET['ledger_account'] = (string) $cash_account_id;
$_GET['report_from'] = '2026-12-15';
$_GET['report_to'] = '2026-12-16';
ob_start();
Gshoping_Accounting::render_page();
$general_ledger_html = ob_get_clean();
gshoping_integration_assert( false !== strpos( $general_ledger_html, 'General ledger' ) && false !== strpos( $general_ledger_html, 'Closing balance' ), 'Accounting admin page renders general ledger results' );

$_GET['report'] = 'income_statement';
ob_start();
Gshoping_Accounting::render_page();
$income_statement_html = ob_get_clean();
gshoping_integration_assert( false !== strpos( $income_statement_html, 'Income statement' ) && false !== strpos( $income_statement_html, 'Net income' ), 'Accounting admin page renders income statement results' );

$_GET['report'] = 'balance_sheet';
$_GET['balance_as_of'] = '2026-12-16';
ob_start();
Gshoping_Accounting::render_page();
$balance_sheet_html = ob_get_clean();
gshoping_integration_assert( false !== strpos( $balance_sheet_html, 'Balance sheet' ) && false !== strpos( $balance_sheet_html, 'Total liabilities and equity' ), 'Accounting admin page renders balance sheet results' );

if ( null === $previous_report_get ) {
	unset( $_GET['report'] );
} else {
	$_GET['report'] = $previous_report_get;
}
if ( null === $previous_ledger_get ) {
	unset( $_GET['ledger_account'] );
} else {
	$_GET['ledger_account'] = $previous_ledger_get;
}
if ( null === $previous_report_from_get ) {
	unset( $_GET['report_from'] );
} else {
	$_GET['report_from'] = $previous_report_from_get;
}
if ( null === $previous_report_to_get ) {
	unset( $_GET['report_to'] );
} else {
	$_GET['report_to'] = $previous_report_to_get;
}
if ( null === $previous_balance_as_of_get ) {
	unset( $_GET['balance_as_of'] );
} else {
	$_GET['balance_as_of'] = $previous_balance_as_of_get;
}

$previous_entry_get = isset( $_GET['entry_id'] ) ? sanitize_text_field( wp_unslash( $_GET['entry_id'] ) ) : null;
$_GET['entry_id'] = (string) $journal_id;
ob_start();
Gshoping_Accounting::render_page();
$reversed_entry_html = ob_get_clean();
if ( null === $previous_entry_get ) {
	unset( $_GET['entry_id'] );
} else {
	$_GET['entry_id'] = $previous_entry_get;
}
gshoping_integration_assert( false !== strpos( $reversed_entry_html, 'This entry has been reversed by journal entry' ), 'Original journal detail shows its linked reversal entry' );

$previous_account_get = isset( $_GET['account_id'] ) ? sanitize_text_field( wp_unslash( $_GET['account_id'] ) ) : null;
$_GET['account_id'] = (string) $custom_account_id;
ob_start();
Gshoping_Accounting::render_page();
$custom_account_html = ob_get_clean();
if ( null === $previous_account_get ) {
	unset( $_GET['account_id'] );
} else {
	$_GET['account_id'] = $previous_account_get;
}
gshoping_integration_assert( false !== strpos( $custom_account_html, 'Edit custom account' ) && false !== strpos( $custom_account_html, 'locked to preserve historical meaning' ), 'Custom account editing page protects posted account history' );

$other_income_account_id = Gshoping_Accounting::create_account(
	array(
		'account_code'   => '4900',
		'name'           => 'Other Operating Income',
		'account_type'   => 'income',
		'normal_balance' => 'credit',
	)
);
gshoping_integration_assert( is_int( $other_income_account_id ) && $other_income_account_id > 0, 'Other operating income category can be created' );

$quick_expense_id = Gshoping_Accounting::post_expense_or_income(
	array(
		'type'                => 'expense',
		'entry_date'          => '2026-12-15',
		'description'         => 'Shop electricity bill',
		'amount'              => '1250.50',
		'category_account_id' => $custom_account_id,
		'payment_account_id'  => $cash_account_id,
		'memo'                => 'December utility payment',
		'idempotency_key'     => 'integration-quick-expense-001',
	)
);
$quick_expense_entry = is_int( $quick_expense_id ) ? Gshoping_Accounting::get_entry( $quick_expense_id ) : null;
gshoping_integration_assert( $quick_expense_entry && 'expense' === $quick_expense_entry->source_type && '1250.50' === $quick_expense_entry->total_debit, 'Cash expense creates a balanced expense and cash journal entry' );
gshoping_integration_assert(
	2 === count( $quick_expense_entry->lines ) && (int) $quick_expense_entry->lines[0]->account_id === $custom_account_id && '1250.50' === $quick_expense_entry->lines[0]->debit && (int) $quick_expense_entry->lines[1]->account_id === $cash_account_id && '1250.50' === $quick_expense_entry->lines[1]->credit,
	'Expense journal debits the expense category and credits the selected cash account'
);
$quick_expense_replay = Gshoping_Accounting::post_expense_or_income(
	array(
		'type'                => 'expense',
		'entry_date'          => '2026-12-15',
		'description'         => 'Shop electricity bill',
		'amount'              => '1250.50',
		'category_account_id' => $custom_account_id,
		'payment_account_id'  => $cash_account_id,
		'memo'                => 'December utility payment',
		'idempotency_key'     => 'integration-quick-expense-001',
	)
);
gshoping_integration_assert( $quick_expense_id === $quick_expense_replay, 'Repeating an expense request key does not duplicate its journal' );

$quick_income_id = Gshoping_Accounting::post_expense_or_income(
	array(
		'type'                => 'income',
		'entry_date'          => '2026-12-15',
		'description'         => 'Scrap material sale',
		'amount'              => '300.00',
		'category_account_id' => $other_income_account_id,
		'payment_account_id'  => $cash_account_id,
		'idempotency_key'     => 'integration-quick-income-001',
	)
);
$quick_income_entry = is_int( $quick_income_id ) ? Gshoping_Accounting::get_entry( $quick_income_id ) : null;
gshoping_integration_assert( $quick_income_entry && 'income' === $quick_income_entry->source_type && '300.00' === $quick_income_entry->total_debit, 'Other income creates a balanced cash and income journal entry' );
gshoping_integration_assert(
	2 === count( $quick_income_entry->lines ) && (int) $quick_income_entry->lines[0]->account_id === $other_income_account_id && '300.00' === $quick_income_entry->lines[0]->credit && (int) $quick_income_entry->lines[1]->account_id === $cash_account_id && '300.00' === $quick_income_entry->lines[1]->debit,
	'Income journal debits the selected cash account and credits the income category'
);
$invalid_quick_expense = Gshoping_Accounting::post_expense_or_income(
	array(
		'type'                => 'expense',
		'entry_date'          => '2026-12-15',
		'description'         => 'Invalid category test',
		'amount'              => '10.00',
		'category_account_id' => $sales_account_id,
		'payment_account_id'  => $cash_account_id,
		'idempotency_key'     => 'integration-quick-expense-invalid-001',
	)
);
gshoping_integration_assert( is_wp_error( $invalid_quick_expense ) && 'gshoping_transaction_category_invalid' === $invalid_quick_expense->get_error_code(), 'Expense transaction rejects income-category accounts' );

$invalid_payment_account = Gshoping_Accounting::post_expense_or_income(
	array(
		'type'                => 'expense',
		'entry_date'          => '2026-12-15',
		'description'         => 'Invalid inventory payment account',
		'amount'              => '10.00',
		'category_account_id' => $custom_account_id,
		'payment_account_id'  => $inventory_account_id,
		'idempotency_key'     => 'integration-quick-expense-invalid-payment-001',
	)
);
gshoping_integration_assert( is_wp_error( $invalid_payment_account ) && 'gshoping_transaction_payment_invalid' === $invalid_payment_account->get_error_code(), 'Expense transaction rejects inventory and receivable accounts as payment accounts' );

$shipment_order = wc_create_order( array( 'status' => 'processing' ) );
gshoping_integration_assert( $shipment_order instanceof WC_Order, 'A WooCommerce order can be created for fulfilment tests' );
$invalid_dispatch = Gshoping_Shipping::save_shipment(
	$shipment_order->get_id(),
	array( 'status' => 'dispatched' )
);
gshoping_integration_assert( is_wp_error( $invalid_dispatch ) && 'gshoping_shipment_tracking_required' === $invalid_dispatch->get_error_code(), 'Dispatch cannot be recorded without a tracking number' );
$packed_shipment = Gshoping_Shipping::save_shipment(
	$shipment_order->get_id(),
	array(
		'status'          => 'packed',
		'carrier'         => 'Nepal Delivery',
		'tracking_number' => 'GSHOP-TRACK-001',
		'tracking_url'    => 'https://tracking.example.test/GSHOP-TRACK-001',
		'note'            => 'Your parcel has been packed.',
	)
);
gshoping_integration_assert( is_array( $packed_shipment ) && 'packed' === $packed_shipment['status'], 'Packed shipment information saves through WooCommerce order CRUD' );
$dispatched_shipment = Gshoping_Shipping::save_shipment(
	$shipment_order->get_id(),
	array(
		'status'          => 'dispatched',
		'carrier'         => 'Nepal Delivery',
		'tracking_number' => 'GSHOP-TRACK-001',
		'tracking_url'    => 'https://tracking.example.test/GSHOP-TRACK-001',
		'note'            => 'Your parcel has been dispatched.',
	)
);
gshoping_integration_assert( is_array( $dispatched_shipment ) && 'dispatched' === $dispatched_shipment['status'], 'Dispatch status and tracking details save successfully' );
$duplicate_shipment = Gshoping_Shipping::save_shipment(
	$shipment_order->get_id(),
	array(
		'status'          => 'dispatched',
		'carrier'         => 'Nepal Delivery',
		'tracking_number' => 'GSHOP-TRACK-001',
		'tracking_url'    => 'https://tracking.example.test/GSHOP-TRACK-001',
		'note'            => 'Your parcel has been dispatched.',
	)
);
gshoping_integration_assert( is_array( $duplicate_shipment ) && 'dispatched' === $duplicate_shipment['status'], 'Repeated identical shipment save is safely accepted' );
$shipment_order = wc_get_order( $shipment_order->get_id() );
$shipment_history = $shipment_order->get_meta( '_gshoping_shipment_history', true );
gshoping_integration_assert( is_array( $shipment_history ) && 2 === count( $shipment_history ), 'Shipment history does not create duplicate events for unchanged data' );

$invalid_shipment_status = Gshoping_Shipping::save_shipment(
	$shipment_order->get_id(),
	array( 'status' => 'unknown_status' )
);
gshoping_integration_assert( is_wp_error( $invalid_shipment_status ) && 'gshoping_shipment_status_invalid' === $invalid_shipment_status->get_error_code(), 'Unknown shipment status values are rejected' );
$shipment_audit_count = (int) $wpdb->get_var(
	$wpdb->prepare(
		"SELECT COUNT(*) FROM {$wpdb->prefix}gshoping_audit_logs WHERE action = %s AND object_type = %s AND object_id = %d",
		'shipment_updated',
		'order',
		$shipment_order->get_id()
	)
);
gshoping_integration_assert( 2 === $shipment_audit_count, 'Each real shipment update is audited once and duplicate saves do not add audit noise' );
ob_start();
Gshoping_Shipping::render_customer_tracking( $shipment_order );
$customer_shipment_html = ob_get_clean();
gshoping_integration_assert(
	false !== strpos( $customer_shipment_html, 'Delivery updates' ) && false !== strpos( $customer_shipment_html, 'GSHOP-TRACK-001' ) && false !== strpos( $customer_shipment_html, 'https://tracking.example.test/GSHOP-TRACK-001' ),
	'Customer order details display shipment status, tracking number and tracking link'
);
gshoping_integration_assert(
	false !== strpos( $customer_shipment_html, 'Delivery history' ) && false !== strpos( $customer_shipment_html, 'Your parcel has been packed.' ) && false !== strpos( $customer_shipment_html, 'Your parcel has been dispatched.' ),
	'Customer order details display the chronological shipment progress history'
);


$product = new WC_Product_Simple();
$product->set_name( 'Gshoping Integration Sample' );
$product->set_status( 'publish' );
$product->set_regular_price( '125.00' );
$product_id = $product->save();
gshoping_integration_assert( $product_id > 0, 'WooCommerce product can be created' );

$product->set_short_description( 'Short product detail test.' );
$product->set_description( 'Full product description test.' );
$product->set_manage_stock( true );
$product->set_stock_quantity( 8 );
$product->save();
$product_detail_html = Gshoping_Storefront::render_product_detail( $product_id );
gshoping_integration_assert(
	false !== strpos( $product_detail_html, 'Gshoping Integration Sample' ) && false !== strpos( $product_detail_html, 'gshoping-product-detail__gallery' ) && false !== strpos( $product_detail_html, '<img' ),
	'Product detail page renders the product name and main image gallery'
);
gshoping_integration_assert(
	false !== strpos( $product_detail_html, '125.00' ) && false !== strpos( $product_detail_html, 'In stock' ),
	'Product detail page displays selling price and live stock availability'
);
gshoping_integration_assert(
	false !== strpos( $product_detail_html, 'Short product detail test.' ) && false !== strpos( $product_detail_html, 'Full product description test.' ),
	'Product detail page displays short and full product descriptions'
);
gshoping_integration_assert(
	false !== strpos( $product_detail_html, 'single_add_to_cart_button' ),
	'Product detail page renders WooCommerce native add-to-cart controls'
);


gshoping_integration_assert( shortcode_exists( 'gshoping_storefront' ), 'Public WooCommerce storefront shortcode is registered' );
$storefront_html = do_shortcode( '[gshoping_storefront products="4"]' );
gshoping_integration_assert(
	false !== strpos( $storefront_html, 'Gshoping Integration Sample' ) && false !== strpos( $storefront_html, 'gshoping-storefront__grid' ),
	'Storefront homepage renders published WooCommerce products in a product grid'
);
gshoping_integration_assert(
	false !== strpos( $storefront_html, 'gshoping-storefront-search' ) && false !== strpos( $storefront_html, 'Product categories' ),
	'Storefront homepage includes product search and category navigation'
);

gshoping_integration_assert( shortcode_exists( 'gshoping_cart' ), 'Customer shopping cart shortcode is registered' );
$cart_page_html = do_shortcode( '[gshoping_cart]' );
gshoping_integration_assert(
	false !== strpos( $cart_page_html, 'gshoping-commerce-page--cart' ) && false !== strpos( $cart_page_html, 'woocommerce' ),
	'Customer cart page delegates cart operations and totals to WooCommerce'
);
gshoping_integration_assert( shortcode_exists( 'gshoping_checkout' ), 'Customer checkout shortcode is registered' );
$checkout_page_html = do_shortcode( '[gshoping_checkout]' );
gshoping_integration_assert(
	false !== strpos( $checkout_page_html, 'gshoping-commerce-page--checkout' ) && false !== strpos( $checkout_page_html, 'woocommerce' ),
	'Customer checkout page uses the native WooCommerce checkout flow'
);

/* Verify WooCommerce-native promotional pricing and coupon application end to end. */
$original_coupon_setting = get_option( 'woocommerce_enable_coupons', 'yes' );
update_option( 'woocommerce_enable_coupons', 'yes' );
$product->set_sale_price( '110.00' );
$product->save();
$sale_product = wc_get_product( $product_id );
gshoping_integration_assert(
	$sale_product && $sale_product->is_on_sale() && false !== strpos( $sale_product->get_price_html(), '<del' ) && false !== strpos( $sale_product->get_price_html(), '<ins' ),
	'WooCommerce sale pricing displays regular and promotional prices'
);
$product->set_sale_price( '' );
$product->save();

$integration_coupon = new WC_Coupon();
$integration_coupon->set_code( 'gshoping-integration-10' );
$integration_coupon->set_discount_type( 'percent' );
$integration_coupon->set_amount( 10 );
$integration_coupon->set_product_ids( array( $product_id ) );
$integration_coupon->set_individual_use( true );
$integration_coupon_id = $integration_coupon->save();
$integration_cart = WC()->cart;
$integration_cart->empty_cart();
$integration_cart->add_to_cart( $product_id, 1 );
$integration_coupon_applied = $integration_cart->apply_coupon( 'gshoping-integration-10' );
$integration_cart->calculate_totals();
gshoping_integration_assert(
	$integration_coupon_id > 0 && $integration_coupon_applied && $integration_cart->has_discount( 'gshoping-integration-10' ),
	'Customer can apply a valid WooCommerce product-restricted percentage coupon in the shared cart'
);
gshoping_integration_assert(
	(float) $integration_cart->get_discount_total() > 0 && (float) $integration_cart->get_discount_total() < (float) $integration_cart->get_subtotal(),
	'WooCommerce coupon recalculates a bounded cart discount'
);
$discounted_cart_html = do_shortcode( '[gshoping_cart]' );
gshoping_integration_assert(
	false !== strpos( $discounted_cart_html, 'coupon' ) && false !== strpos( $discounted_cart_html, 'gshoping-commerce-page--cart' ),
	'Gshoping cart exposes WooCommerce coupon controls and discounted native cart'
);
$integration_cart->empty_cart();
wp_delete_post( $integration_coupon_id, true );
update_option( 'woocommerce_enable_coupons', $original_coupon_setting );


gshoping_integration_assert( shortcode_exists( 'gshoping_account' ), 'Customer account and order-history shortcode is registered' );
$account_page_html = do_shortcode( '[gshoping_account]' );
gshoping_integration_assert(
	false !== strpos( $account_page_html, 'gshoping-commerce-page--account' ) && false !== strpos( $account_page_html, 'woocommerce-MyAccount' ),
	'Customer account page delegates login, account navigation and order history to WooCommerce'
);

gshoping_integration_assert( shortcode_exists( 'gshoping_order_tracking' ), 'Guest order tracking shortcode is registered' );
$tracking_page_html = do_shortcode( '[gshoping_order_tracking]' );
gshoping_integration_assert(
	false !== strpos( $tracking_page_html, 'gshoping-commerce-page--tracking' ) && false !== strpos( $tracking_page_html, 'woocommerce-form-track-order' ),
	'Guest order tracking page delegates order number and billing email verification to WooCommerce'
);

$storefront_brand = wp_insert_term( 'Storefront Test Brand', 'product_brand' );
gshoping_integration_assert( ! is_wp_error( $storefront_brand ), 'Storefront brand fixture can be created' );
wp_set_object_terms( $product_id, array( (int) $storefront_brand['term_id'] ), 'product_brand' );
$storefront_other = new WC_Product_Simple();
$storefront_other->set_name( 'Storefront Other Brand Product' );
$storefront_other->set_status( 'publish' );
$storefront_other->set_regular_price( '99.00' );
$storefront_other_id = $storefront_other->save();
$storefront_other_brand = wp_insert_term( 'Storefront Other Brand', 'product_brand' );
gshoping_integration_assert( ! is_wp_error( $storefront_other_brand ), 'Second storefront brand fixture can be created' );
wp_set_object_terms( $storefront_other_id, array( (int) $storefront_other_brand['term_id'] ), 'product_brand' );
$_GET['gshoping_brand'] = (string) $storefront_brand['term_id'];
$_GET['gshoping_sort'] = 'price_low';
$storefront_filtered_html = do_shortcode( '[gshoping_storefront products="4"]' );
gshoping_integration_assert(
	false !== strpos( $storefront_filtered_html, 'Gshoping Integration Sample' ) && false === strpos( $storefront_filtered_html, 'Storefront Other Brand Product' ),
	'Storefront brand filter returns only products assigned to the selected brand'
);
gshoping_integration_assert(
	false !== strpos( $storefront_filtered_html, 'gshoping-storefront-sort' ) && false !== strpos( $storefront_filtered_html, 'Price: low to high' ),
	'Storefront exposes safe product sorting choices'
);
unset( $_GET['gshoping_brand'], $_GET['gshoping_sort'] );
wp_delete_post( $storefront_other_id, true );
wp_delete_term( (int) $storefront_brand['term_id'], 'product_brand' );
wp_delete_term( (int) $storefront_other_brand['term_id'], 'product_brand' );

// Match WooCommerce catalog visibility rules in the custom storefront query.
$catalog_only_product = new WC_Product_Simple();
$catalog_only_product->set_name( 'Storefront Catalog Only Search Fixture' );
$catalog_only_product->set_status( 'publish' );
$catalog_only_product->set_catalog_visibility( 'catalog' );
$catalog_only_product->set_regular_price( '15.00' );
$catalog_only_product_id = $catalog_only_product->save();
$catalog_html = do_shortcode( '[gshoping_storefront products="12"]' );
gshoping_integration_assert(
	false !== strpos( $catalog_html, 'Storefront Catalog Only Search Fixture' ),
	'Catalog-only products remain visible in the storefront catalogue'
);
$_GET['gshoping_search'] = 'Storefront Catalog Only Search Fixture';
$catalog_search_html = do_shortcode( '[gshoping_storefront products="12"]' );
gshoping_integration_assert(
	false === strpos( $catalog_search_html, get_permalink( $catalog_only_product_id ) ),
	'Products excluded from search are not exposed by storefront search'
);
unset( $_GET['gshoping_search'] );
wp_delete_post( $catalog_only_product_id, true );

$hidden_catalog_product = new WC_Product_Simple();
$hidden_catalog_product->set_name( 'Storefront Hidden From Catalog Fixture' );
$hidden_catalog_product->set_status( 'publish' );
$hidden_catalog_product->set_catalog_visibility( 'search' );
$hidden_catalog_product->set_regular_price( '18.00' );
$hidden_catalog_product_id = $hidden_catalog_product->save();
$hidden_catalog_html = do_shortcode( '[gshoping_storefront products="12"]' );
gshoping_integration_assert(
	false === strpos( $hidden_catalog_html, 'Storefront Hidden From Catalog Fixture' ),
	'Products excluded from the catalog are not shown on the storefront homepage'
);
wp_delete_post( $hidden_catalog_product_id, true );

// Respect WooCommerce setting to hide out-of-stock products from the catalog.
$original_hide_out_of_stock = get_option( 'woocommerce_hide_out_of_stock_items', 'no' );
update_option( 'woocommerce_hide_out_of_stock_items', 'yes' );
$out_of_stock_product = new WC_Product_Simple();
$out_of_stock_product->set_name( 'Storefront Hidden Out Of Stock Fixture' );
$out_of_stock_product->set_status( 'publish' );
$out_of_stock_product->set_regular_price( '20.00' );
$out_of_stock_product->set_manage_stock( true );
$out_of_stock_product->set_stock_quantity( 0 );
$out_of_stock_product_id = $out_of_stock_product->save();
$out_of_stock_html = do_shortcode( '[gshoping_storefront products="12"]' );
gshoping_integration_assert(
	false === strpos( $out_of_stock_html, 'Storefront Hidden Out Of Stock Fixture' ),
	'Storefront hides out-of-stock products when WooCommerce catalog setting requires it'
);
wp_delete_post( $out_of_stock_product_id, true );
update_option( 'woocommerce_hide_out_of_stock_items', $original_hide_out_of_stock );

$_POST = array(
	'_gshoping_barcode'      => 'INT-TEST-1001',
	'_gshoping_unit'         => 'kg',
	'_gshoping_cost_price'   => '75.50',
	'woocommerce_meta_nonce' => wp_create_nonce( 'woocommerce_save_data' ),
);
$product = wc_get_product( $product_id );
Gshoping_Catalogue::save_barcode( $product );
Gshoping_Catalogue::save_unit( $product );
Gshoping_Catalogue::save_cost_price( $product );
$product->save();
$product = wc_get_product( $product_id );
gshoping_integration_assert( 'INT-TEST-1001' === $product->get_meta( '_gshoping_barcode', true ), 'Barcode persists through WooCommerce CRUD' );
gshoping_integration_assert( 'kg' === $product->get_meta( '_gshoping_unit', true ), 'Unit persists through WooCommerce CRUD' );
gshoping_integration_assert( '75.50' === $product->get_meta( '_gshoping_cost_price', true ), 'Private cost price persists through WooCommerce CRUD' );

gshoping_integration_assert( class_exists( 'Gshoping_Inventory' ), 'Inventory ledger service is loaded' );
$main_branch_id = (int) $wpdb->get_var( "SELECT id FROM {$wpdb->prefix}gshoping_branches WHERE code = 'MAIN'" );
$opening_movement_id = Gshoping_Inventory::record_movement(
	array(
		'branch_id'     => $main_branch_id,
		'product_id'    => $product_id,
		'movement_type' => 'opening',
		'quantity'      => '10',
		'note'          => 'Integration opening balance',
	)
);
gshoping_integration_assert( is_int( $opening_movement_id ) && $opening_movement_id > 0, 'Opening stock movement is recorded in the ledger' );
gshoping_integration_assert( 10.0 === Gshoping_Inventory::get_stock_balance( $main_branch_id, $product_id ), 'Opening stock creates the expected branch balance' );
$stock_report = Gshoping_Inventory::get_stock_on_hand_report( $main_branch_id, 100 );
$stock_report_ids = array_map(
	static function ( $item ) {
		return (int) $item->product_id;
	},
	$stock_report['items']
);
gshoping_integration_assert( in_array( $product_id, $stock_report_ids, true ), 'Stock-on-hand report includes the opening product balance' );
gshoping_integration_assert( 1 === $stock_report['balance_count'] && 10.0 === (float) $stock_report['total_quantity'], 'Stock-on-hand report returns branch totals and row count' );
$empty_branch_stock = Gshoping_Inventory::get_stock_on_hand_report( 999999, 100 );
gshoping_integration_assert( 0 === $empty_branch_stock['balance_count'] && empty( $empty_branch_stock['items'] ), 'Stock-on-hand report returns an empty result for a branch with no stock' );


// POS exact barcode and SKU lookup uses the shared WooCommerce catalogue and Main Store ledger.
gshoping_integration_assert( class_exists( 'Gshoping_POS' ), 'POS cashier and lookup service is loaded' );
$pos_barcode_result = Gshoping_POS::find_product( 'INT-TEST-1001' );
gshoping_integration_assert(
	is_array( $pos_barcode_result ) && (int) $product_id === $pos_barcode_result['product_id'] && 10.0 === $pos_barcode_result['stock'],
	'POS barcode lookup returns the matching product and current ledger stock'
);
$product->set_sku( 'POS-SKU-TEST-1001' );
$product->save();
$pos_sku_result = Gshoping_POS::find_product( 'POS-SKU-TEST-1001' );
gshoping_integration_assert(
	is_array( $pos_sku_result ) && (int) $product_id === $pos_sku_result['product_id'] && '125.00' === $pos_sku_result['price'],
	'POS SKU lookup returns product identity and WooCommerce selling price'
);
$pos_missing_result = Gshoping_POS::find_product( 'POS-NOT-FOUND-1001' );
gshoping_integration_assert(
	is_wp_error( $pos_missing_result ) && 'gshoping_pos_product_missing' === $pos_missing_result->get_error_code(),
	'POS lookup returns a controlled error for unknown codes'
);

// Exercise the cashier register lifecycle and parked-sale protections against real tables.
$invalid_register_open = Gshoping_POS::open_register_session( '-1.00' );
gshoping_integration_assert(
	is_wp_error( $invalid_register_open ) && 'gshoping_pos_invalid_opening_cash' === $invalid_register_open->get_error_code(),
	'POS rejects a negative opening cash float'
);
$register_session_id = Gshoping_POS::open_register_session( '100.00' );
gshoping_integration_assert( is_int( $register_session_id ) && $register_session_id > 0, 'Cashier can open a register with a valid opening float' );
$active_register = Gshoping_POS::get_active_session();
gshoping_integration_assert(
	$active_register && (int) $active_register->id === $register_session_id && 100.00 === (float) $active_register->opening_cash,
	'Opened register is linked to the current cashier and preserves its opening float'
);
$duplicate_register_open = Gshoping_POS::open_register_session( '25.00' );
gshoping_integration_assert(
	is_wp_error( $duplicate_register_open ) && 'gshoping_pos_session_already_open' === $duplicate_register_open->get_error_code(),
	'Cashier cannot open a second register while one is already open'
);
$parked_sale_id = Gshoping_POS::park_sale(
	array(
		array(
			'product_id' => $product_id,
			'quantity'   => '0.5',
		),
	),
	'none',
	'',
	'Register lifecycle fixture'
);
gshoping_integration_assert( is_int( $parked_sale_id ) && $parked_sale_id > 0, 'Cashier can park a valid cart in the active register' );
$listed_parked_sales = Gshoping_POS::get_parked_sales();
gshoping_integration_assert(
	! empty( $listed_parked_sales ) && (int) $listed_parked_sales[0]['id'] === $parked_sale_id,
	'Parked cart is listed only in its owning cashier session'
);
$blocked_register_close = Gshoping_POS::close_register_session( '100.00' );
gshoping_integration_assert(
	is_wp_error( $blocked_register_close ) && 'gshoping_pos_parked_sales_pending' === $blocked_register_close->get_error_code(),
	'Register cannot close while an unfinished parked sale remains'
);
$resumed_parked_sale = Gshoping_POS::resume_parked_sale( $parked_sale_id );
gshoping_integration_assert(
	is_array( $resumed_parked_sale ) && (int) $resumed_parked_sale['id'] === $parked_sale_id && 0.5 === (float) $resumed_parked_sale['items'][0]['quantity'],
	'Cashier can resume the parked cart with its product and quantity intact'
);
$replayed_parked_sale = Gshoping_POS::resume_parked_sale( $parked_sale_id );
gshoping_integration_assert(
	is_wp_error( $replayed_parked_sale ) && 'gshoping_pos_parked_missing' === $replayed_parked_sale->get_error_code(),
	'Resumed parked cart cannot be resumed or processed a second time'
);
$second_parked_sale_id = Gshoping_POS::park_sale(
	array(
		array(
			'product_id' => $product_id,
			'quantity'   => '1',
		),
	),
	'none',
	'',
	'Close register fixture'
);
gshoping_integration_assert( is_int( $second_parked_sale_id ) && $second_parked_sale_id > 0, 'Cashier can park a second cart before register close' );
$second_resumed_sale = Gshoping_POS::resume_parked_sale( $second_parked_sale_id );
gshoping_integration_assert( is_array( $second_resumed_sale ), 'Second parked cart can be resumed before register close' );
$register_close = Gshoping_POS::close_register_session( '100.00', 'Integration close fixture' );
gshoping_integration_assert(
	is_array( $register_close )
		&& 100.00 === (float) $register_close['expected_cash']
		&& 100.00 === (float) $register_close['counted_cash']
		&& 0.00 === (float) $register_close['cash_difference'],
	'Register close reconciles opening cash with counted cash when no cash sales or refunds exist'
);
$closed_register = $wpdb->get_row(
	$wpdb->prepare(
		'SELECT status, expected_cash, counted_cash, cash_difference FROM %i WHERE id = %d',
		$wpdb->prefix . 'gshoping_pos_register_sessions',
		$register_session_id
	)
);
gshoping_integration_assert(
	$closed_register && 'closed' === $closed_register->status
		&& 100.00 === (float) $closed_register->expected_cash
		&& 100.00 === (float) $closed_register->counted_cash
		&& 0.00 === (float) $closed_register->cash_difference,
	'Closed register persists its final cash reconciliation in the register ledger'
);
$checkout_after_close = Gshoping_POS::checkout(
	array(
		array(
			'product_id' => $product_id,
			'quantity'   => '0.10',
		),
	),
	'cash',
	'100.00'
);
gshoping_integration_assert(
	is_wp_error( $checkout_after_close ) && 'gshoping_pos_session_required' === $checkout_after_close->get_error_code(),
	'POS checkout cannot create a sale after its register has been closed'
);

$untrusted_sale = Gshoping_Inventory::record_movement(
	array(
		'branch_id'     => $main_branch_id,
		'product_id'    => $product_id,
		'movement_type' => 'sale',
		'quantity'      => '3.5',
	)
);
gshoping_integration_assert(
	is_wp_error( $untrusted_sale ) && 'gshoping_movement_requires_source_workflow' === $untrusted_sale->get_error_code(),
	'Generic stock movement API rejects sales that bypass POS and online-order workflows'
);
gshoping_integration_assert( 10.0 === Gshoping_Inventory::get_stock_balance( $main_branch_id, $product_id ), 'Rejected direct sale leaves stock unchanged' );
$sale_batch = Gshoping_Inventory::record_sale_batch(
	$main_branch_id,
	array(
		array(
			'product_id' => $product_id,
			'quantity'   => '3.5',
		),
	),
	'integration-direct-sale-001',
	'pos_sale',
	1001
);
gshoping_integration_assert( is_array( $sale_batch ) && 1 === count( $sale_batch ), 'A sale is recorded through the atomic idempotent sale workflow' );
gshoping_integration_assert( 6.5 === Gshoping_Inventory::get_stock_balance( $main_branch_id, $product_id ), 'Atomic sale workflow reduces the stock balance' );

// Atomic multi-line sale: every line commits together, and a stable key prevents replay.
$second_batch_product = new WC_Product_Simple();
$second_batch_product->set_name( 'Gshoping Atomic Rollback Sample' );
$second_batch_product->set_status( 'publish' );
$second_batch_product_id = $second_batch_product->save();
$batch_result = Gshoping_Inventory::record_sale_batch(
	$main_branch_id,
	array(
		array(
			'product_id' => $product_id,
			'quantity'  => '1.25',
		),
		array(
			'product_id' => $product_id,
			'quantity'  => '0.75',
		),
	),
	'integration-pos-batch-001',
	'pos_sale',
	1001
);
gshoping_integration_assert( is_array( $batch_result ) && 1 === count( $batch_result ), 'Atomic sale batch consolidates duplicate product lines and records one movement' );
gshoping_integration_assert( 4.5 === Gshoping_Inventory::get_stock_balance( $main_branch_id, $product_id ), 'Atomic sale batch deducts the combined quantity' );
$batch_replay = Gshoping_Inventory::record_sale_batch(
	$main_branch_id,
	array(
		array(
			'product_id' => $product_id,
			'quantity'  => '2',
		),
	),
	'integration-pos-batch-001',
	'pos_sale',
	1001
);
gshoping_integration_assert( is_wp_error( $batch_replay ) && 'gshoping_duplicate_sale_batch' === $batch_replay->get_error_code(), 'Repeated sale batch key is rejected idempotently' );
gshoping_integration_assert( 4.5 === Gshoping_Inventory::get_stock_balance( $main_branch_id, $product_id ), 'Repeated sale batch does not deduct stock twice' );
$batch_before_failure = Gshoping_Inventory::get_stock_balance( $main_branch_id, $product_id );
$batch_insufficient = Gshoping_Inventory::record_sale_batch(
	$main_branch_id,
	array(
		array(
			'product_id' => $product_id,
			'quantity'  => '1',
		),
		array(
			'product_id' => $second_batch_product_id,
			'quantity'  => '999',
		),
	),
	'integration-pos-batch-002',
	'pos_sale',
	1002
);
gshoping_integration_assert( is_wp_error( $batch_insufficient ) && 'gshoping_insufficient_stock' === $batch_insufficient->get_error_code(), 'Insufficient stock on any sale line rejects the complete batch' );
gshoping_integration_assert( Gshoping_Inventory::get_stock_balance( $main_branch_id, $product_id ) === $batch_before_failure, 'Failed multi-line sale rolls back earlier line deductions' );

$failed_batch_retry_opening = Gshoping_Inventory::record_movement(
	array(
		'branch_id'     => $main_branch_id,
		'product_id'    => $second_batch_product_id,
		'movement_type' => 'opening',
		'quantity'      => '1000',
		'note'          => 'Fund the previously rejected atomic batch retry test',
	)
);
gshoping_integration_assert( is_int( $failed_batch_retry_opening ) && $failed_batch_retry_opening > 0, 'A rejected sale batch can be prepared for a safe retry after stock is replenished' );
$failed_batch_retry = Gshoping_Inventory::record_sale_batch(
	$main_branch_id,
	array(
		array(
			'product_id' => $product_id,
			'quantity'  => '1',
		),
		array(
			'product_id' => $second_batch_product_id,
			'quantity'  => '999',
		),
	),
	'integration-pos-batch-002',
	'pos_sale',
	1002
);
gshoping_integration_assert( is_array( $failed_batch_retry ) && 2 === count( $failed_batch_retry ), 'A failed multi-line sale key remains available for a complete retry after the stock issue is fixed' );
gshoping_integration_assert( 3.5 === Gshoping_Inventory::get_stock_balance( $main_branch_id, $product_id ), 'Successful retry deducts the first line exactly once after the earlier rollback' );
gshoping_integration_assert( 1.0 === Gshoping_Inventory::get_stock_balance( $main_branch_id, $second_batch_product_id ), 'Successful retry deducts the replenished second line and preserves its remaining unit' );
$retried_batch_movements = (int) $wpdb->get_var(
	$wpdb->prepare(
		'SELECT COUNT(*) FROM %i WHERE reference_type = %s AND reference_id = %d AND movement_type = %s',
		$wpdb->prefix . 'gshoping_stock_movements',
		'pos_sale',
		1002,
		'sale'
	)
);
$retried_batch_claims = (int) $wpdb->get_var(
	$wpdb->prepare(
		'SELECT COUNT(*) FROM %i WHERE batch_key = %s',
		$wpdb->prefix . 'gshoping_stock_batches',
		'integration-pos-batch-002'
	)
);
gshoping_integration_assert( 2 === $retried_batch_movements && 1 === $retried_batch_claims, 'Successful retry creates exactly two stock movements and one idempotency claim' );
$retried_batch_duplicate = Gshoping_Inventory::record_sale_batch(
	$main_branch_id,
	array(
		array(
			'product_id' => $product_id,
			'quantity'  => '1',
		),
		array(
			'product_id' => $second_batch_product_id,
			'quantity'  => '999',
		),
	),
	'integration-pos-batch-002',
	'pos_sale',
	1002
);
gshoping_integration_assert( is_wp_error( $retried_batch_duplicate ) && 'gshoping_duplicate_sale_batch' === $retried_batch_duplicate->get_error_code(), 'A successful retry permanently claims its key and rejects subsequent replays' );
gshoping_integration_assert( 3.5 === Gshoping_Inventory::get_stock_balance( $main_branch_id, $product_id ) && 1.0 === Gshoping_Inventory::get_stock_balance( $main_branch_id, $second_batch_product_id ), 'Replaying the successfully retried batch leaves every line balance unchanged' );

$oversell = Gshoping_Inventory::record_sale_batch(
	$main_branch_id,
	array(
		array(
			'product_id' => $product_id,
			'quantity'   => '7',
		),
	),
	'integration-oversell-001',
	'pos_sale',
	1003
);
gshoping_integration_assert( is_wp_error( $oversell ) && 'gshoping_insufficient_stock' === $oversell->get_error_code(), 'Insufficient stock sale is rejected by the atomic sale workflow' );
gshoping_integration_assert( 3.5 === Gshoping_Inventory::get_stock_balance( $main_branch_id, $product_id ), 'Rejected oversell leaves the balance unchanged after the successful batch retry' );

$invalid_quantity = Gshoping_Inventory::record_movement(
	array(
		'branch_id'     => $main_branch_id,
		'product_id'    => $product_id,
		'movement_type' => 'opening',
		'quantity'      => '0',
	)
);
gshoping_integration_assert( is_wp_error( $invalid_quantity ), 'Zero-quantity stock movement is rejected' );

$missing_reason = Gshoping_Inventory::record_movement(
	array(
		'branch_id'     => $main_branch_id,
		'product_id'    => $product_id,
		'movement_type' => 'adjustment_in',
		'quantity'      => '1',
	)
);
gshoping_integration_assert( is_wp_error( $missing_reason ) && 'gshoping_movement_reason_required' === $missing_reason->get_error_code(), 'Manual stock adjustment without a reason is rejected' );

$precision_before = number_format( Gshoping_Inventory::get_stock_balance( $main_branch_id, $product_id ), 6, '.', '' );
$precision_in = Gshoping_Inventory::record_movement(
	array(
		'branch_id'     => $main_branch_id,
		'product_id'    => $product_id,
		'movement_type' => 'adjustment_in',
		'quantity'      => '0.000001',
		'note'          => 'Six decimal precision check',
	)
);
$precision_out = Gshoping_Inventory::record_sale_batch(
	$main_branch_id,
	array(
		array(
			'product_id' => $product_id,
			'quantity'   => '0.000001',
		),
	),
	'integration-precision-sale-001',
	'pos_sale',
	1004
);
gshoping_integration_assert( is_int( $precision_in ) && is_array( $precision_out ) && 1 === count( $precision_out ), 'Manual adjustments and atomic sales accept exact six-decimal quantities' );
gshoping_integration_assert( number_format( Gshoping_Inventory::get_stock_balance( $main_branch_id, $product_id ), 6, '.', '' ) === $precision_before, 'Six-decimal inbound and outbound movements preserve the exact starting balance' );

$reversal_balance_before = Gshoping_Inventory::get_stock_balance( $main_branch_id, $product_id );
$reversible_movement_id = Gshoping_Inventory::record_movement(
	array(
		'branch_id'     => $main_branch_id,
		'product_id'    => $product_id,
		'movement_type' => 'adjustment_in',
		'quantity'      => '0.5',
		'note'          => 'Inventory reversal integration fixture',
	)
);
gshoping_integration_assert( is_int( $reversible_movement_id ), 'Manual inventory adjustment fixture is recorded before reversal' );
$reversal_movement_id = Gshoping_Inventory::reverse_movement( $reversible_movement_id, 'Incorrect count entered' );
gshoping_integration_assert( is_int( $reversal_movement_id ) && $reversal_movement_id > 0, 'Manual inventory movement can be reversed with a linked opposite movement' );
gshoping_integration_assert( abs( $reversal_balance_before - Gshoping_Inventory::get_stock_balance( $main_branch_id, $product_id ) ) < 0.0000005, 'Linked inventory reversal restores the exact original quantity balance' );
$reversal_row = $wpdb->get_row(
	$wpdb->prepare( 'SELECT movement_type, reference_type, reference_id FROM %i WHERE id = %d', $wpdb->prefix . 'gshoping_stock_movements', $reversal_movement_id )
);
gshoping_integration_assert( $reversal_row && 'adjustment_out' === $reversal_row->movement_type && 'movement_reversal' === $reversal_row->reference_type && $reversible_movement_id === (int) $reversal_row->reference_id, 'Reversal ledger entry permanently identifies the original movement' );
$duplicate_movement_reversal = Gshoping_Inventory::reverse_movement( $reversible_movement_id, 'Duplicate reversal attempt' );
gshoping_integration_assert( is_wp_error( $duplicate_movement_reversal ) && 'gshoping_movement_already_reversed' === $duplicate_movement_reversal->get_error_code(), 'A manual stock movement cannot be reversed twice' );
$product->set_manage_stock( true );
$product->set_low_stock_amount( '7' );
$product->save();
$low_stock_items = Gshoping_Inventory::get_low_stock_items( 100 );
$low_stock_ids   = array_map(
	static function ( $item ) {
		return (int) $item->product_id;
	},
	$low_stock_items
);
gshoping_integration_assert( in_array( $product_id, $low_stock_ids, true ), 'Ledger low-stock report respects a product-specific WooCommerce threshold' );
$product->set_low_stock_amount( '3' );
$product->save();
$low_stock_items = Gshoping_Inventory::get_low_stock_items( 100 );
$low_stock_ids   = array_map(
	static function ( $item ) {
		return (int) $item->product_id;
	},
	$low_stock_items
);
gshoping_integration_assert( ! in_array( $product_id, $low_stock_ids, true ), 'Ledger low-stock report excludes stock above the product threshold' );
$product->set_low_stock_amount( '7' );
$product->save();

// The scheduled digest sends once for an unchanged alert set and re-arms after all alerts recover.
$mail_captures = array();
$previous_recipient = get_option( 'woocommerce_notify_low_stock_recipient', false );
update_option( 'woocommerce_notify_low_stock_recipient', get_option( 'admin_email' ) );
$mail_capture_callback = static function ( $preempt, $atts ) use ( &$mail_captures ) {
	$mail_captures[] = $atts;
	return true;
};
add_filter( 'pre_wp_mail', $mail_capture_callback, 10, 2 );
delete_option( 'gshoping_low_stock_alert_fingerprint' );
gshoping_integration_assert( true === Gshoping_Inventory::send_low_stock_digest(), 'Low-stock digest sends an email when a new low-stock set is detected' );
gshoping_integration_assert( false === Gshoping_Inventory::send_low_stock_digest() && 1 === count( $mail_captures ), 'Low-stock digest suppresses duplicate emails for an unchanged alert set' );

// Recover every currently alerted product so unrelated fixtures cannot keep the digest active.
// WooCommerce treats a product threshold of zero as "use the global threshold", so disable
// the global fallback as well while proving that the alert set has completely recovered.
$previous_global_threshold = get_option( 'woocommerce_notify_low_stock_amount', false );
update_option( 'woocommerce_notify_low_stock_amount', 0 );
$recovery_thresholds = array();
foreach ( Gshoping_Inventory::get_low_stock_items( 500 ) as $recovery_item ) {
	$recovery_product_id = $recovery_item->variation_id ? (int) $recovery_item->variation_id : (int) $recovery_item->product_id;
	if ( isset( $recovery_thresholds[ $recovery_product_id ] ) ) {
		continue;
	}
	$recovery_product = wc_get_product( $recovery_product_id );
	if ( ! $recovery_product ) {
		continue;
	}
	$recovery_thresholds[ $recovery_product_id ] = $recovery_product->get_low_stock_amount();
	$recovery_product->set_low_stock_amount( '0' );
	$recovery_product->save();
}
gshoping_integration_assert( empty( Gshoping_Inventory::get_low_stock_items( 500 ) ), 'Low-stock recovery fixture removes every alert using the product and global thresholds' );
gshoping_integration_assert( false === Gshoping_Inventory::send_low_stock_digest(), 'Low-stock digest clears its fingerprint when every low-stock condition has recovered' );
// Re-arm only the primary fixture and explicitly invalidate WooCommerce product caches.
$product->set_low_stock_amount( '7' );
$product->save();
wc_delete_product_transients( $product_id );
clean_post_cache( $product_id );
$rearmed_product = wc_get_product( $product_id );
$rearmed_product->set_low_stock_amount( '7' );
$rearmed_product->save();
$rearmed_alerts = Gshoping_Inventory::get_low_stock_items( 500 );
$rearmed_ids = array_map(
	static function ( $item ) {
		return (int) $item->product_id;
	},
	$rearmed_alerts
);
gshoping_integration_assert( in_array( $product_id, $rearmed_ids, true ), 'Low-stock recovery test re-arms the primary product after cache invalidation' );
$fresh_digest_sent = Gshoping_Inventory::send_low_stock_digest();
gshoping_integration_assert( true === $fresh_digest_sent, 'Low-stock digest sends a fresh alert after all previous low-stock conditions recover' );
gshoping_integration_assert( 2 === count( $mail_captures ), 'Low-stock recovery sends exactly one additional email' );
foreach ( $recovery_thresholds as $recovery_product_id => $recovery_threshold ) {
	$recovery_product = wc_get_product( $recovery_product_id );
	if ( $recovery_product ) {
		$recovery_product->set_low_stock_amount( $recovery_threshold );
		$recovery_product->save();
	}
}
remove_filter( 'pre_wp_mail', $mail_capture_callback, 10 );
if ( false === $previous_recipient ) {
	delete_option( 'woocommerce_notify_low_stock_recipient' );
} else {
	update_option( 'woocommerce_notify_low_stock_recipient', $previous_recipient );
}
if ( false === $previous_global_threshold ) {
	delete_option( 'woocommerce_notify_low_stock_amount' );
} else {
	update_option( 'woocommerce_notify_low_stock_amount', $previous_global_threshold );
}
delete_option( 'gshoping_low_stock_alert_fingerprint' );

$unvalued_valuation_product = new WC_Product_Simple();
$unvalued_valuation_product->set_name( 'Gshoping Unvalued Stock Sample' );
$unvalued_valuation_product->set_status( 'publish' );
$unvalued_valuation_product_id = $unvalued_valuation_product->save();
$unvalued_opening = Gshoping_Inventory::record_movement(
	array(
		'branch_id'     => $main_branch_id,
		'product_id'    => $unvalued_valuation_product_id,
		'movement_type' => 'opening',
		'quantity'      => '1',
		'note'          => 'Valuation test stock without cost history',
	)
);
gshoping_integration_assert( is_int( $unvalued_opening ), 'Stock valuation fixture records one balance with incomplete cost history' );

$ledger_quantity_for_valuation = Gshoping_Inventory::get_stock_balance( $main_branch_id, $product_id );
$valuation                    = Gshoping_Inventory::get_stock_valuation( 100 );
gshoping_integration_assert( 1 === count( $valuation['items'] ), 'Stock valuation includes products with private cost prices' );
gshoping_integration_assert( round( $ledger_quantity_for_valuation * 75.50, 2 ) === round( $valuation['total'], 2 ), 'Stock valuation multiplies the current ledger quantity by internal cost price' );
$valuation_preview = Gshoping_Inventory::get_stock_valuation( 1 );
$valuation_complete = Gshoping_Inventory::get_stock_valuation( 1000 );
gshoping_integration_assert( round( $valuation_preview['total'], 2 ) === round( $valuation_complete['total'], 2 ), 'Stock valuation total includes all balances regardless of the displayed row limit' );
gshoping_integration_assert( $valuation_preview['balance_count'] === $valuation_complete['balance_count'] && $valuation_preview['truncated'], 'Stock valuation reports the complete balance count when detail rows are limited' );
gshoping_integration_assert( 1 <= $valuation_complete['unvalued_count'] && 1.0 <= $valuation_complete['unvalued_quantity'], 'Stock valuation counts unvalued balances even when their detail rows are not displayed' );

$product->set_manage_stock( true );
$product->set_stock_quantity( 8 );
$product->save();
$reconciliation = Gshoping_Inventory::get_reconciliation_report( 100 );
$reconciliation_row = null;
foreach ( $reconciliation as $row ) {
	if ( $product_id === $row['stock_item_id'] ) {
		$reconciliation_row = $row;
		break;
	}
}
gshoping_integration_assert( is_array( $reconciliation_row ), 'Stock reconciliation includes WooCommerce-managed products' );
gshoping_integration_assert( $ledger_quantity_for_valuation === $reconciliation_row['ledger_quantity'] && 8.0 === $reconciliation_row['woocommerce_stock'], 'Stock reconciliation reads ledger and WooCommerce quantities' );
gshoping_integration_assert( ( $ledger_quantity_for_valuation - 8.0 ) === $reconciliation_row['difference'] && ! $reconciliation_row['matches'], 'Stock reconciliation reports a precise mismatch without changing stock' );

$movement_history = Gshoping_Inventory::get_movement_history( $main_branch_id, $product_id );
$history_reversal = null;
$history_original  = null;
foreach ( $movement_history as $history_movement ) {
	if ( $reversal_movement_id === (int) $history_movement->id ) {
		$history_reversal = $history_movement;
	}
	if ( $reversible_movement_id === (int) $history_movement->id ) {
		$history_original = $history_movement;
	}
}
gshoping_integration_assert(
	$history_reversal &&
	$history_original &&
	'adjustment_out' === $history_reversal->movement_type &&
	'movement_reversal' === $history_reversal->reference_type &&
	$reversible_movement_id === (int) $history_reversal->reference_id &&
	'adjustment_in' === $history_original->movement_type &&
	(int) $history_reversal->id > (int) $history_original->id,
	'Stock movement history includes the linked reversal and original movement in newest-first order'
);
$branch_movements = Gshoping_Inventory::get_recent_movements( 100, $main_branch_id );
gshoping_integration_assert( ! empty( $branch_movements ) && $main_branch_id === (int) $branch_movements[0]->branch_id, 'Recent stock movement report filters to the selected branch' );


// Online order sales must sync to the same ledger without a logged-in cashier.
$order_product = new WC_Product_Simple();
$order_product->set_name( 'Gshoping Online Order Sample' );
$order_product->update_meta_data( '_gshoping_cost_price', '3.25' );
$order_product->set_status( 'publish' );
$order_product_id = $order_product->save();
$order_opening = Gshoping_Inventory::record_movement(
	array(
		'branch_id'     => $main_branch_id,
		'product_id'    => $order_product_id,
		'movement_type' => 'opening',
		'quantity'      => '5',
		'note'          => 'Online order integration opening stock',
	)
);
gshoping_integration_assert( is_int( $order_opening ), 'Online order test product receives opening ledger stock' );
$online_order = wc_create_order();
$online_order->set_payment_method( 'cod' );
$order_line   = new WC_Order_Item_Product();
$order_line->set_product( wc_get_product( $order_product_id ) );
$order_line->set_quantity( 2 );
$order_line->set_subtotal( '20' );
$order_line->set_total( '20' );
$online_order->add_item( $order_line );
$online_order->calculate_totals();
$online_order->set_total( '20' );
$online_order->set_status( 'processing' );
$online_order->save();
wp_set_current_user( 0 );
Gshoping_WooCommerce::order_status_changed( $online_order->get_id(), 'pending', 'processing', $online_order );
gshoping_integration_assert( 3.0 === Gshoping_Inventory::get_stock_balance( $main_branch_id, $order_product_id ), 'Paid WooCommerce order deducts stock from the shared ledger' );
$online_order = wc_get_order( $online_order->get_id() );
gshoping_integration_assert( 20.0 === (float) $online_order->get_total(), 'COD order fixture persists its full order total for accounting' );
$order_cogs_id = absint( $online_order->get_meta( '_gshoping_accounting_cogs_journal_id', true ) );
$order_cogs_entry = $order_cogs_id ? Gshoping_Accounting::get_entry( $order_cogs_id ) : false;
gshoping_integration_assert( $order_cogs_entry && 'wc_order_cogs' === $order_cogs_entry->source_type && 2 === count( $order_cogs_entry->lines ), 'Online WooCommerce sale posts a balanced COGS and inventory journal' );
$order_cogs_codes = array_map(
	static function ( $journal_line ) {
		return $journal_line->account_code;
	},
	$order_cogs_entry ? $order_cogs_entry->lines : array()
);
gshoping_integration_assert( in_array( '5000', $order_cogs_codes, true ) && in_array( '1200', $order_cogs_codes, true ), 'Online order COGS journal debits COGS and credits inventory' );
$revenue_journal_id = absint( $online_order->get_meta( '_gshoping_accounting_revenue_journal_id', true ) );
$revenue_entry = $revenue_journal_id ? Gshoping_Accounting::get_entry( $revenue_journal_id ) : false;
$revenue_codes = array_map(
	static function ( $journal_line ) {
		return $journal_line->account_code;
	},
	$revenue_entry ? $revenue_entry->lines : array()
);
gshoping_integration_assert( $revenue_entry && 'wc_order_revenue' === $revenue_entry->source_type && in_array( '1100', $revenue_codes, true ) && in_array( '4000', $revenue_codes, true ), 'Unpaid COD online order posts sales revenue against accounts receivable' );

$receivables_before_payment = Gshoping_Accounting::get_customer_receivables_reconciliation();
$online_order_receivable = null;
foreach ( $receivables_before_payment['orders'] as $receivable_row ) {
	if ( (int) $online_order->get_id() === $receivable_row['order_id'] ) {
		$online_order_receivable = $receivable_row;
		break;
	}
}
gshoping_integration_assert( $online_order_receivable && '20.00' === $online_order_receivable['receivable_balance'], 'Customer receivables report identifies the unpaid COD order balance' );
gshoping_integration_assert( '0.00' === $receivables_before_payment['unallocated_difference'], 'Supported WooCommerce receivables reconcile to the account 1100 ledger' );

Gshoping_WooCommerce::order_status_changed( $online_order->get_id(), 'processing', 'completed', $online_order );
gshoping_integration_assert( 3.0 === Gshoping_Inventory::get_stock_balance( $main_branch_id, $order_product_id ), 'Processing-to-completed transition does not deduct online order stock twice' );
$online_order = wc_get_order( $online_order->get_id() );
gshoping_integration_assert( absint( $online_order->get_meta( '_gshoping_accounting_cogs_journal_id', true ) ) === $order_cogs_id, 'Processing-to-completed transition does not duplicate the online COGS journal' );
gshoping_integration_assert( absint( $online_order->get_meta( '_gshoping_accounting_revenue_journal_id', true ) ) === $revenue_journal_id, 'Processing-to-completed transition does not duplicate the online revenue journal' );
$online_order->update_status( 'on-hold' );
$online_order = wc_get_order( $online_order->get_id() );
$online_order->payment_complete();
$online_order = wc_get_order( $online_order->get_id() );
$settlement_journal_id = (int) $wpdb->get_var(
	$wpdb->prepare(
		'SELECT id FROM %i WHERE source_type = %s AND source_id = %d',
		$wpdb->prefix . 'gshoping_journal_entries',
		'wc_payment_settlement',
		$online_order->get_id()
	)
);
$settlement_entry = $settlement_journal_id ? Gshoping_Accounting::get_entry( $settlement_journal_id ) : false;
$settlement_codes = array_map(
	static function ( $journal_line ) {
		return $journal_line->account_code;
	},
	$settlement_entry ? $settlement_entry->lines : array()
);
gshoping_integration_assert( $settlement_entry && in_array( '1000', $settlement_codes, true ) && in_array( '1100', $settlement_codes, true ), 'COD payment completion clears receivable into cash on hand' );
$receivables_after_payment = Gshoping_Accounting::get_customer_receivables_reconciliation();
$settled_order_receivable = null;
foreach ( $receivables_after_payment['orders'] as $receivable_row ) {
	if ( (int) $online_order->get_id() === $receivable_row['order_id'] ) {
		$settled_order_receivable = $receivable_row;
		break;
	}
}
gshoping_integration_assert( null === $settled_order_receivable, 'Paid COD order no longer appears as an outstanding customer receivable' );
gshoping_integration_assert( '0.00' === $receivables_after_payment['unallocated_difference'], 'Customer receivables ledger remains reconciled after payment settlement' );

$refunded_cod_order = wc_create_order();
$refunded_cod_order->set_payment_method( 'cod' );
$refunded_cod_line = new WC_Order_Item_Product();
$refunded_cod_line->set_product( wc_get_product( $order_product_id ) );
$refunded_cod_line->set_quantity( 1 );
$refunded_cod_line->set_subtotal( '10' );
$refunded_cod_line->set_total( '10' );
$refunded_cod_order->add_item( $refunded_cod_line );
$refunded_cod_order->calculate_totals();
$refunded_cod_order->set_total( '10' );
$refunded_cod_order->save();
$refunded_cod_order->update_status( 'processing' );
Gshoping_WooCommerce::order_status_changed( $refunded_cod_order->get_id(), 'pending', 'processing', $refunded_cod_order );
$pre_settlement_refund = wc_create_refund(
	array(
		'order_id'       => $refunded_cod_order->get_id(),
		'amount'         => 3,
		'reason'         => 'Partial COD refund before collection',
		'refund_payment' => false,
		'restock_items'  => false,
	)
);
gshoping_integration_assert( $pre_settlement_refund instanceof WC_Order_Refund, 'Partial COD refund before collection is created' );
Gshoping_Order_Returns::handle_refund( $refunded_cod_order->get_id(), $pre_settlement_refund->get_id() );
$refunded_cod_order->update_status( 'on-hold' );
$refunded_cod_order = wc_get_order( $refunded_cod_order->get_id() );
$refunded_cod_order->payment_complete();
$refunded_cod_order = wc_get_order( $refunded_cod_order->get_id() );
$refunded_cod_settlement_id = (int) $wpdb->get_var(
	$wpdb->prepare(
		'SELECT id FROM %i WHERE source_type = %s AND source_id = %d',
		$wpdb->prefix . 'gshoping_journal_entries',
		'wc_payment_settlement',
		$refunded_cod_order->get_id()
	)
);
$refunded_cod_settlement = $refunded_cod_settlement_id ? Gshoping_Accounting::get_entry( $refunded_cod_settlement_id ) : false;
gshoping_integration_assert(
	$refunded_cod_settlement && '7.00' === $refunded_cod_settlement->total_debit && '7.00' === $refunded_cod_settlement->total_credit,
	'COD settlement clears only the net receivable after a refund issued before payment collection'
);
$receivables_after_refunded_cod = Gshoping_Accounting::get_customer_receivables_reconciliation();
gshoping_integration_assert(
	'0.00' === $receivables_after_refunded_cod['unallocated_difference'],
	'COD refund-before-payment settlement keeps the receivables control ledger reconciled'
);

wp_set_current_user( 1 );
$number_recovery_invoice_input = array(
	'customer_name' => 'Document Number Recovery Customer',
	'customer_email' => 'document-number-recovery@example.com',
	'issue_date' => current_time( 'Y-m-d' ),
	'due_date' => current_time( 'Y-m-d' ),
	'description' => 'Invoice number recovery integration test',
	'amount' => '25.00',
	'request_key' => 'integration-number-recovery-invoice-001',
);
$fail_customer_invoice_number = function ( $query ) use ( $wpdb ) {
	$target = 'UPDATE `' . $wpdb->prefix . 'gshoping_customer_invoices` SET `invoice_number`';
	return false !== strpos( $query, $target ) ? false : $query;
};
add_filter( 'query', $fail_customer_invoice_number, 10, 1 );
$failed_customer_invoice_number = Gshoping_Customer_Finance::create_invoice( $number_recovery_invoice_input );
remove_filter( 'query', $fail_customer_invoice_number, 10 );
gshoping_integration_assert(
	is_wp_error( $failed_customer_invoice_number ) && 'gshoping_customer_document_number_failed' === $failed_customer_invoice_number->get_error_code(),
	'Customer invoice is not posted when its official number cannot be assigned'
);
$number_recovery_invoice_id = Gshoping_Customer_Finance::create_invoice( $number_recovery_invoice_input );
$number_recovery_invoice_row = is_int( $number_recovery_invoice_id )
	? $wpdb->get_row( $wpdb->prepare( 'SELECT invoice_number, status FROM %i WHERE id = %d', $wpdb->prefix . 'gshoping_customer_invoices', $number_recovery_invoice_id ) )
	: false;
gshoping_integration_assert(
	is_int( $number_recovery_invoice_id ) && $number_recovery_invoice_row &&
	'CI-' . str_pad( (string) $number_recovery_invoice_id, 8, '0', STR_PAD_LEFT ) === $number_recovery_invoice_row->invoice_number &&
	'posted' === $number_recovery_invoice_row->status,
	'Retry assigns the deterministic customer invoice number before posting its journal'
);

$number_recovery_receipt_input = array(
	'invoice_id' => $number_recovery_invoice_id,
	'request_key' => 'integration-number-recovery-receipt-001',
	'amount' => '5.00',
	'payment_method' => 'cash',
	'paid_date' => current_time( 'Y-m-d' ),
);
$fail_customer_receipt_number = function ( $query ) use ( $wpdb ) {
	$target = 'UPDATE `' . $wpdb->prefix . 'gshoping_customer_receipts` SET `receipt_number`';
	return false !== strpos( $query, $target ) ? false : $query;
};
add_filter( 'query', $fail_customer_receipt_number, 10, 1 );
$failed_customer_receipt_number = Gshoping_Customer_Finance::record_receipt( $number_recovery_receipt_input );
remove_filter( 'query', $fail_customer_receipt_number, 10 );
gshoping_integration_assert(
	is_wp_error( $failed_customer_receipt_number ) && 'gshoping_customer_document_number_failed' === $failed_customer_receipt_number->get_error_code(),
	'Customer receipt is not journaled when its official number cannot be assigned'
);
$number_recovery_receipt_id = Gshoping_Customer_Finance::record_receipt( $number_recovery_receipt_input );
$number_recovery_receipt_row = is_int( $number_recovery_receipt_id )
	? $wpdb->get_row( $wpdb->prepare( 'SELECT receipt_number, status FROM %i WHERE id = %d', $wpdb->prefix . 'gshoping_customer_receipts', $number_recovery_receipt_id ) )
	: false;
gshoping_integration_assert(
	is_int( $number_recovery_receipt_id ) && $number_recovery_receipt_row &&
	'CR-' . str_pad( (string) $number_recovery_receipt_id, 8, '0', STR_PAD_LEFT ) === $number_recovery_receipt_row->receipt_number &&
	'posted' === $number_recovery_receipt_row->status,
	'Retry assigns the deterministic customer receipt number before posting its journal'
);

$number_recovery_credit_input = array(
	'customer_name' => 'Document Number Recovery Customer',
	'customer_email' => 'document-number-recovery@example.com',
	'issue_date' => current_time( 'Y-m-d' ),
	'description' => 'Credit number recovery integration test',
	'amount' => '3.00',
	'request_key' => 'integration-number-recovery-credit-001',
);
$fail_customer_credit_number = function ( $query ) use ( $wpdb ) {
	$target = 'UPDATE `' . $wpdb->prefix . 'gshoping_customer_credits` SET `credit_number`';
	return false !== strpos( $query, $target ) ? false : $query;
};
add_filter( 'query', $fail_customer_credit_number, 10, 1 );
$failed_customer_credit_number = Gshoping_Customer_Finance::issue_credit( $number_recovery_credit_input );
remove_filter( 'query', $fail_customer_credit_number, 10 );
gshoping_integration_assert(
	is_wp_error( $failed_customer_credit_number ) && 'gshoping_customer_document_number_failed' === $failed_customer_credit_number->get_error_code(),
	'Customer credit note is not posted when its official number cannot be assigned'
);
$number_recovery_credit_id = Gshoping_Customer_Finance::issue_credit( $number_recovery_credit_input );
$number_recovery_credit_row = is_int( $number_recovery_credit_id )
	? $wpdb->get_row( $wpdb->prepare( 'SELECT credit_number, status FROM %i WHERE id = %d', $wpdb->prefix . 'gshoping_customer_credits', $number_recovery_credit_id ) )
	: false;
gshoping_integration_assert(
	is_int( $number_recovery_credit_id ) && $number_recovery_credit_row &&
	'CC-' . str_pad( (string) $number_recovery_credit_id, 8, '0', STR_PAD_LEFT ) === $number_recovery_credit_row->credit_number &&
	'posted' === $number_recovery_credit_row->status,
	'Retry assigns the deterministic customer credit number before posting its journal'
);

$manual_invoice_id = Gshoping_Customer_Finance::create_invoice(
	array(
		'customer_name' => 'Manual Receivable Test Customer',
		'customer_email' => 'manual-receivable@example.com',
		'issue_date' => current_time( 'Y-m-d' ),
		'due_date' => current_time( 'Y-m-d' ),
		'description' => 'Manual customer invoice integration test',
		'amount' => '100.00',
		'request_key' => 'integration-customer-invoice-001',
	)
);
gshoping_integration_assert( is_int( $manual_invoice_id ) && $manual_invoice_id > 0, 'Manual customer invoice posts successfully' . ( is_wp_error( $manual_invoice_id ) ? ': ' . $manual_invoice_id->get_error_code() . ' - ' . $manual_invoice_id->get_error_message() : '' ) );
$manual_invoice_replay = Gshoping_Customer_Finance::create_invoice(
	array(
		'customer_name' => 'Manual Receivable Test Customer',
		'customer_email' => 'manual-receivable@example.com',
		'issue_date' => current_time( 'Y-m-d' ),
		'due_date' => current_time( 'Y-m-d' ),
		'description' => 'Manual customer invoice integration test',
		'amount' => '100.00',
		'request_key' => 'integration-customer-invoice-001',
	)
);
gshoping_integration_assert( $manual_invoice_id === $manual_invoice_replay, 'Manual invoice request replay does not duplicate the invoice or journal' );
$manual_invoice_report = Gshoping_Accounting::get_customer_receivables_reconciliation();
$manual_invoice_row = null;
foreach ( $manual_invoice_report['manual_invoices'] as $manual_row ) {
	if ( $manual_invoice_id === $manual_row['invoice_id'] ) {
		$manual_invoice_row = $manual_row;
		break;
	}
}
gshoping_integration_assert( $manual_invoice_row && '100.00' === $manual_invoice_row['receivable_balance'], 'Manual customer invoice appears as a separate receivable balance' );
gshoping_integration_assert( '0.00' === $manual_invoice_report['unallocated_difference'], 'Manual invoice posting reconciles to the Accounts Receivable ledger' );
$manual_receipt_1 = Gshoping_Customer_Finance::record_receipt(
	array(
		'invoice_id' => $manual_invoice_id,
		'request_key' => 'integration-customer-receipt-001',
		'amount' => '40.00',
		'payment_method' => 'cash',
		'paid_date' => current_time( 'Y-m-d' ),
	)
);
gshoping_integration_assert( is_int( $manual_receipt_1 ) && $manual_receipt_1 > 0, 'Customer invoice accepts a partial cash receipt' );
$manual_receipt_replay = Gshoping_Customer_Finance::record_receipt(
	array(
		'invoice_id' => $manual_invoice_id,
		'request_key' => 'integration-customer-receipt-001',
		'amount' => '40.00',
		'payment_method' => 'cash',
		'paid_date' => current_time( 'Y-m-d' ),
	)
);
gshoping_integration_assert( $manual_receipt_1 === $manual_receipt_replay, 'Receipt request replay does not duplicate cash or receivable journals' );
$wpdb->update( $wpdb->prefix . 'gshoping_customer_invoices', array( 'credited_amount' => '60.01' ), array( 'id' => $manual_invoice_id ), array( '%s' ), array( '%d' ) );
$invalid_receipt_replay = Gshoping_Customer_Finance::record_receipt(
	array(
		'invoice_id' => $manual_invoice_id,
		'request_key' => 'integration-customer-receipt-001',
		'amount' => '40.00',
		'payment_method' => 'cash',
		'paid_date' => current_time( 'Y-m-d' ),
	)
);
gshoping_integration_assert( is_wp_error( $invalid_receipt_replay ) && 'gshoping_customer_invoice_balance_invalid' === $invalid_receipt_replay->get_error_code(), 'Receipt replay reports an invalid invoice balance instead of returning success' );
$wpdb->update( $wpdb->prefix . 'gshoping_customer_invoices', array( 'credited_amount' => '0.00' ), array( 'id' => $manual_invoice_id ), array( '%s' ), array( '%d' ) );
$manual_invoice_after_partial = Gshoping_Customer_Finance::get_invoices();
$manual_invoice_current = null;
foreach ( $manual_invoice_after_partial as $manual_row ) {
	if ( $manual_invoice_id === (int) $manual_row->id ) {
		$manual_invoice_current = $manual_row;
		break;
	}
}
gshoping_integration_assert( $manual_invoice_current && '40.00' === $manual_invoice_current->paid_amount && 'partial' === $manual_invoice_current->status, 'Partial receipt updates the invoice paid amount and status' );
$manual_receipt_2 = Gshoping_Customer_Finance::record_receipt(
	array(
		'invoice_id' => $manual_invoice_id,
		'request_key' => 'integration-customer-receipt-002',
		'amount' => '60.00',
		'payment_method' => 'bank',
		'paid_date' => current_time( 'Y-m-d' ),
	)
);
gshoping_integration_assert( is_int( $manual_receipt_2 ) && $manual_receipt_2 > 0, 'Customer invoice accepts a final bank receipt' );
$manual_invoice_after_full = Gshoping_Customer_Finance::get_invoices();
$manual_invoice_current = null;
foreach ( $manual_invoice_after_full as $manual_row ) {
	if ( $manual_invoice_id === (int) $manual_row->id ) {
		$manual_invoice_current = $manual_row;
		break;
	}
}
gshoping_integration_assert( $manual_invoice_current && '100.00' === $manual_invoice_current->paid_amount && 'paid' === $manual_invoice_current->status, 'Full receipt closes the manual customer invoice' );
$overpayment_invoice_id = Gshoping_Customer_Finance::create_invoice(
	array(
		'customer_name' => 'Manual Receivable Test Customer',
		'customer_email' => 'manual-receivable@example.com',
		'issue_date' => current_time( 'Y-m-d' ),
		'due_date' => current_time( 'Y-m-d' ),
		'description' => 'Overpayment credit integration invoice',
		'amount' => '30.00',
		'request_key' => 'integration-overpayment-invoice-001',
	)
);
gshoping_integration_assert( is_int( $overpayment_invoice_id ) && $overpayment_invoice_id > 0, 'Overpayment test invoice posts successfully' );
$manual_overpayment = Gshoping_Customer_Finance::record_receipt(
	array(
		'invoice_id' => $overpayment_invoice_id,
		'request_key' => 'integration-customer-receipt-over',
		'amount' => '45.00',
		'payment_method' => 'cash',
		'paid_date' => current_time( 'Y-m-d' ),
	)
);
gshoping_integration_assert( is_int( $manual_overpayment ) && $manual_overpayment > 0, 'Customer receipt accepts an amount greater than the invoice balance' );
$overpayment_receipt_row = $wpdb->get_row( $wpdb->prepare( 'SELECT amount, applied_amount, credit_amount, status, journal_entry_id FROM %i WHERE id = %d', $wpdb->prefix . 'gshoping_customer_receipts', $manual_overpayment ) );
gshoping_integration_assert( $overpayment_receipt_row && '45.00' === $overpayment_receipt_row->amount && '30.00' === $overpayment_receipt_row->applied_amount && '15.00' === $overpayment_receipt_row->credit_amount && 'posted' === $overpayment_receipt_row->status, 'Overpayment receipt stores received, applied and credited amounts separately' );
$overpayment_credit = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE request_key = %s', $wpdb->prefix . 'gshoping_customer_credits', 'customer-receipt-overpayment-' . $manual_overpayment ) );
gshoping_integration_assert( $overpayment_credit && 'posted' === $overpayment_credit->status && '15.00' === $overpayment_credit->amount, 'Receipt excess becomes a posted customer credit' );
$overpayment_journal = Gshoping_Accounting::get_entry( (int) $overpayment_receipt_row->journal_entry_id );
$overpayment_codes = array_map(
	static function ( $line ) {
		return $line->account_code;
	},
	$overpayment_journal ? $overpayment_journal->lines : array()
);
gshoping_integration_assert( $overpayment_journal && '45.00' === $overpayment_journal->total_debit && '45.00' === $overpayment_journal->total_credit && in_array( '1000', $overpayment_codes, true ) && in_array( '1100', $overpayment_codes, true ) && in_array( '2200', $overpayment_codes, true ), 'Overpayment journal debits full cash and credits receivable plus customer-credit liability' );
$overpayment_invoice_rows = Gshoping_Customer_Finance::get_invoices();
$overpayment_invoice = null;
foreach ( $overpayment_invoice_rows as $row ) {
	if ( $overpayment_invoice_id === (int) $row->id ) {
		$overpayment_invoice = $row;
		break;
	}
}
gshoping_integration_assert( $overpayment_invoice && '30.00' === $overpayment_invoice->paid_amount && 'paid' === $overpayment_invoice->status, 'Only the invoice-applied portion updates paid amount' );
$overpayment_replay = Gshoping_Customer_Finance::record_receipt(
	array(
		'invoice_id' => $overpayment_invoice_id,
		'request_key' => 'integration-customer-receipt-over',
		'amount' => '45.00',
		'payment_method' => 'cash',
		'paid_date' => current_time( 'Y-m-d' ),
	)
);
gshoping_integration_assert( $overpayment_replay === $manual_overpayment, 'Overpayment receipt replay returns the same receipt without duplicate postings' );
$overpayment_credit_invoice = Gshoping_Customer_Finance::create_invoice(
	array(
		'customer_name' => 'Manual Receivable Test Customer',
		'customer_email' => 'manual-receivable@example.com',
		'issue_date' => current_time( 'Y-m-d' ),
		'due_date' => current_time( 'Y-m-d' ),
		'description' => 'Apply overpayment credit integration invoice',
		'amount' => '20.00',
		'request_key' => 'integration-overpayment-credit-invoice-001',
	)
);
$overpayment_application = Gshoping_Customer_Finance::apply_credit(
	array(
		'credit_id' => (int) $overpayment_credit->id,
		'invoice_id' => $overpayment_credit_invoice,
		'request_key' => 'integration-overpayment-credit-apply-001',
		'amount' => '10.00',
		'applied_date' => current_time( 'Y-m-d' ),
	)
);
gshoping_integration_assert( is_int( $overpayment_application ) && $overpayment_application > 0, 'Overpayment credit can be applied to another invoice for the same customer' );
$overpayment_credit_list = Gshoping_Customer_Finance::get_credits();
$available_overpayment_credit = null;
foreach ( $overpayment_credit_list as $credit_item ) {
	if ( (int) $overpayment_credit->id === (int) $credit_item->id ) {
		$available_overpayment_credit = $credit_item;
		break;
	}
}
gshoping_integration_assert( $available_overpayment_credit && '5.00' === number_format( (float) $available_overpayment_credit->available_amount, 2, '.', '' ), 'Remaining overpayment credit is available after partial application' );
$receipt_history = Gshoping_Customer_Finance::get_receipts( 200 );
$history_overpayment = null;
foreach ( $receipt_history as $history_receipt ) {
	if ( (int) $manual_overpayment === (int) $history_receipt->id ) {
		$history_overpayment = $history_receipt;
		break;
	}
}
gshoping_integration_assert( $history_overpayment && '45.00' === $history_overpayment->received_amount && '30.00' === $history_overpayment->applied_amount && '15.00' === $history_overpayment->credit_amount && $overpayment_invoice->invoice_number === $history_overpayment->invoice_number, 'Receipt history exposes received, applied and credited amounts with invoice/customer details' );
gshoping_integration_assert( is_wp_error( Gshoping_Customer_Finance::get_receipts( 200, '2026-02-31', '' ) ), 'Receipt history rejects an invalid date filter' );

$credit_invoice_id = Gshoping_Customer_Finance::create_invoice(
	array(
		'customer_name' => 'Manual Receivable Test Customer',
		'customer_email' => 'manual-receivable@example.com',
		'issue_date' => current_time( 'Y-m-d' ),
		'due_date' => current_time( 'Y-m-d' ),
		'description' => 'Credit application integration invoice',
		'amount' => '80.00',
		'request_key' => 'integration-credit-invoice-001',
	)
);
gshoping_integration_assert( is_int( $credit_invoice_id ) && $credit_invoice_id > 0, 'Credit application test invoice posts successfully' );
$customer_credit_id = Gshoping_Customer_Finance::issue_credit(
	array(
		'customer_name' => 'Manual Receivable Test Customer',
		'customer_email' => 'manual-receivable@example.com',
		'issue_date' => current_time( 'Y-m-d' ),
		'description' => 'Approved customer return',
		'amount' => '40.00',
		'request_key' => 'integration-customer-credit-001',
	)
);
gshoping_integration_assert( is_int( $customer_credit_id ) && $customer_credit_id > 0, 'Customer credit note posts to returns and customer-credit liability' );
$customer_credit_replay = Gshoping_Customer_Finance::issue_credit(
	array(
		'customer_name' => 'Manual Receivable Test Customer',
		'customer_email' => 'manual-receivable@example.com',
		'issue_date' => current_time( 'Y-m-d' ),
		'description' => 'Approved customer return',
		'amount' => '40.00',
		'request_key' => 'integration-customer-credit-001',
	)
);
gshoping_integration_assert( $customer_credit_id === $customer_credit_replay, 'Customer credit issue replay does not duplicate its journal' );
$customer_credit_conflict = Gshoping_Customer_Finance::issue_credit(
	array(
		'customer_name' => 'Different Customer Name',
		'customer_email' => 'manual-receivable@example.com',
		'issue_date' => current_time( 'Y-m-d' ),
		'description' => 'Approved customer return',
		'amount' => '40.00',
		'request_key' => 'integration-customer-credit-001',
	)
);
gshoping_integration_assert(
	is_wp_error( $customer_credit_conflict ) && 'gshoping_customer_credit_key_conflict' === $customer_credit_conflict->get_error_code(),
	'Customer credit request key rejects a replay with a different customer name'
);
$customer_credit_journal_count = (int) $wpdb->get_var(
	$wpdb->prepare(
		'SELECT COUNT(*) FROM %i WHERE idempotency_key = %s',
		$wpdb->prefix . 'gshoping_journal_entries',
		'customer-credit-' . $customer_credit_id
	)
);
$customer_credit_row_count = (int) $wpdb->get_var(
	$wpdb->prepare(
		'SELECT COUNT(*) FROM %i WHERE request_key = %s',
		$wpdb->prefix . 'gshoping_customer_credits',
		'integration-customer-credit-001'
	)
);
gshoping_integration_assert(
	1 === $customer_credit_journal_count && 1 === $customer_credit_row_count,
	'Customer credit replay preserves exactly one credit record and one journal entry'
);
$credit_application = Gshoping_Customer_Finance::apply_credit(
	array(
		'credit_id' => $customer_credit_id,
		'invoice_id' => $credit_invoice_id,
		'request_key' => 'integration-credit-application-001',
		'amount' => '25.00',
		'applied_date' => current_time( 'Y-m-d' ),
	)
);
gshoping_integration_assert( is_int( $credit_application ) && $credit_application > 0, 'Customer credit applies partially to a matching invoice' );
$credit_application_replay = Gshoping_Customer_Finance::apply_credit(
	array(
		'credit_id' => $customer_credit_id,
		'invoice_id' => $credit_invoice_id,
		'request_key' => 'integration-credit-application-001',
		'amount' => '25.00',
		'applied_date' => current_time( 'Y-m-d' ),
	)
);
gshoping_integration_assert( $credit_application === $credit_application_replay, 'Customer credit application replay is idempotent' );
$wpdb->update( $wpdb->prefix . 'gshoping_customer_invoices', array( 'credited_amount' => '0.00' ), array( 'id' => $credit_invoice_id ), array( '%s' ), array( '%d' ) );
$credit_application_reconciled = Gshoping_Customer_Finance::apply_credit(
	array(
		'credit_id' => $customer_credit_id,
		'invoice_id' => $credit_invoice_id,
		'request_key' => 'integration-credit-application-001',
		'amount' => '25.00',
		'applied_date' => current_time( 'Y-m-d' ),
	)
);
$credit_invoice_after_replay = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $wpdb->prefix . 'gshoping_customer_invoices', $credit_invoice_id ) );
gshoping_integration_assert( $credit_application === $credit_application_reconciled && $credit_invoice_after_replay && '25.00' === $credit_invoice_after_replay->credited_amount && 'partial' === $credit_invoice_after_replay->status, 'Customer credit replay repairs the invoice credited balance without duplicating the journal' );
$wrong_customer_invoice = Gshoping_Customer_Finance::create_invoice(
	array(
		'customer_name' => 'Different Customer',
		'customer_email' => 'different-customer@example.com',
		'issue_date' => current_time( 'Y-m-d' ),
		'due_date' => current_time( 'Y-m-d' ),
		'description' => 'Wrong customer credit test',
		'amount' => '50.00',
		'request_key' => 'integration-credit-wrong-customer-invoice',
	)
);
$wrong_customer_application = Gshoping_Customer_Finance::apply_credit(
	array(
		'credit_id' => $customer_credit_id,
		'invoice_id' => $wrong_customer_invoice,
		'request_key' => 'integration-credit-wrong-customer',
		'amount' => '10.00',
		'applied_date' => current_time( 'Y-m-d' ),
	)
);
gshoping_integration_assert( is_wp_error( $wrong_customer_application ) && 'gshoping_customer_credit_customer_mismatch' === $wrong_customer_application->get_error_code(), 'Customer credit cannot be applied to another customer invoice' );
$excess_credit_application = Gshoping_Customer_Finance::apply_credit(
	array(
		'credit_id' => $customer_credit_id,
		'invoice_id' => $credit_invoice_id,
		'request_key' => 'integration-credit-excess',
		'amount' => '20.00',
		'applied_date' => current_time( 'Y-m-d' ),
	)
);
gshoping_integration_assert( is_wp_error( $excess_credit_application ) && 'gshoping_customer_credit_exceeds_balance' === $excess_credit_application->get_error_code(), 'Credit application cannot spend more than the remaining credit' );
$credit_invoice_rows = Gshoping_Customer_Finance::get_invoices();
$credit_invoice_current = null;
foreach ( $credit_invoice_rows as $credit_row ) {
	if ( $credit_invoice_id === (int) $credit_row->id ) {
		$credit_invoice_current = $credit_row;
		break;
	}
}
gshoping_integration_assert( $credit_invoice_current && '25.00' === $credit_invoice_current->credited_amount && '55.00' === number_format( (float) $credit_invoice_current->amount - (float) $credit_invoice_current->paid_amount - (float) $credit_invoice_current->credited_amount, 2, '.', '' ), 'Applied credit updates invoice credited total and remaining receivable' );
$manual_receivables_final = Gshoping_Accounting::get_customer_receivables_reconciliation();
gshoping_integration_assert( '0.00' === $manual_receivables_final['unallocated_difference'], 'Manual invoice and partial/final receipts reconcile exactly to the Accounts Receivable ledger' );

// Refunds restore only quantities sold and are idempotent per refund.
wp_set_current_user( 1 );
$return_product = new WC_Product_Simple();
$return_product->set_name( 'Gshoping Refund Return Sample' );
$return_product->set_regular_price( '10' );
$return_product->update_meta_data( '_gshoping_cost_price', '2.50' );
$return_product->set_status( 'publish' );
$return_product_id = $return_product->save();
$return_opening = Gshoping_Inventory::record_movement(
	array(
		'branch_id'     => $main_branch_id,
		'product_id'    => $return_product_id,
		'movement_type' => 'opening',
		'quantity'      => '8',
		'note'          => 'Refund test opening stock',
	)
);
gshoping_integration_assert( is_int( $return_opening ), 'Refund test product receives opening ledger stock' );
$return_order = wc_create_order();
$return_line = new WC_Order_Item_Product();
$return_line->set_product( wc_get_product( $return_product_id ) );
$return_line->set_quantity( 3 );
$return_line->set_subtotal( '30' );
$return_line->set_total( '30' );
$return_order->add_item( $return_line );
$return_order->calculate_totals();
$return_order->save();
wp_set_current_user( 0 );
$return_order->update_status( 'processing' );
gshoping_integration_assert( 5.0 === Gshoping_Inventory::get_stock_balance( $main_branch_id, $return_product_id ), 'Refund test order deducts its original sold quantity' );
$return_sale_cost = (float) $wpdb->get_var(
	$wpdb->prepare(
		'SELECT total_cost FROM %i WHERE reference_type = %s AND reference_id = %d AND product_id = %d AND movement_type = %s',
		$wpdb->prefix . 'gshoping_stock_movements',
		'wc_order',
		$return_order->get_id(),
		$return_product_id,
		'sale'
	)
);
gshoping_integration_assert( 7.5 === $return_sale_cost, 'WooCommerce sale movement snapshots the original weighted-average cost' );
$refund_sale_reference = $wpdb->get_var(
	$wpdb->prepare(
		'SELECT reference_type FROM %i WHERE reference_id = %d AND movement_type = %s AND product_id = %d ORDER BY id DESC LIMIT 1',
		$wpdb->prefix . 'gshoping_stock_movements',
		$return_order->get_id(),
		'sale',
		$return_product_id
	)
);
gshoping_integration_assert( 'wc_order' === $refund_sale_reference, 'WooCommerce sale movement stores its reference type for refund matching' );
$return_refund = wc_create_refund(
	array(
		'order_id'       => $return_order->get_id(),
		'amount'         => 10,
		'reason'         => 'Partial quantity return',
		'line_items'     => array(
			$return_line->get_id() => array(
				'qty'          => 1,
				'refund_total' => 10,
				'refund_tax'   => array(),
			),
		),
		'refund_payment' => false,
		'restock_items'  => false,
	)
);
gshoping_integration_assert( $return_refund instanceof WC_Order_Refund, 'WooCommerce partial refund record is created' );
Gshoping_Order_Returns::handle_refund( $return_order->get_id(), $return_refund->get_id() );
$partial_refund_balance = Gshoping_Inventory::get_stock_balance( $main_branch_id, $return_product_id );
$return_notes = wc_get_order_notes(
	array(
		'order_id' => $return_order->get_id(),
		'limit'    => 10,
	)
);
$return_note_text = implode( ' | ', array_map( 'wp_strip_all_tags', wp_list_pluck( $return_notes, 'content' ) ) );
gshoping_integration_assert( 6.0 === $partial_refund_balance, sprintf( 'Partial refund restores exactly one item to the ledger (actual balance: %s; notes: %s)', $partial_refund_balance, $return_note_text ) );
$return_balance_value = (float) $wpdb->get_var(
	$wpdb->prepare(
		'SELECT inventory_value FROM %i WHERE branch_id = %d AND product_id = %d AND variation_id = 0',
		$wpdb->prefix . 'gshoping_stock_balances',
		$main_branch_id,
		$return_product_id
	)
);
gshoping_integration_assert( 15.0 === $return_balance_value, 'Partial refund restores stock at its original cost to inventory value' );
$refund_cogs_entry_id = (int) $wpdb->get_var(
	$wpdb->prepare(
		'SELECT id FROM %i WHERE source_type = %s AND source_id = %d',
		$wpdb->prefix . 'gshoping_journal_entries',
		'wc_refund_cogs',
		$return_refund->get_id()
	)
);
$refund_cogs_entry = $refund_cogs_entry_id ? Gshoping_Accounting::get_entry( $refund_cogs_entry_id ) : false;
gshoping_integration_assert( $refund_cogs_entry && 2 === count( $refund_cogs_entry->lines ), 'Partial online refund posts a balanced COGS reversal and inventory restoration' );
$refund_revenue_entry_id = (int) $wpdb->get_var(
	$wpdb->prepare(
		'SELECT id FROM %i WHERE source_type = %s AND source_id = %d',
		$wpdb->prefix . 'gshoping_journal_entries',
		'wc_refund_revenue',
		$return_refund->get_id()
	)
);
$refund_revenue_entry = $refund_revenue_entry_id ? Gshoping_Accounting::get_entry( $refund_revenue_entry_id ) : false;
gshoping_integration_assert( $refund_revenue_entry && 2 === count( $refund_revenue_entry->lines ), 'Online refund reverses sales revenue against the original receivable' );
$wpdb->delete(
	$wpdb->prefix . 'gshoping_journal_lines',
	array( 'entry_id' => $refund_cogs_entry_id ),
	array( '%d' )
);
$wpdb->delete(
	$wpdb->prefix . 'gshoping_journal_entries',
	array( 'id' => $refund_cogs_entry_id ),
	array( '%d' )
);
Gshoping_Order_Returns::handle_refund( $return_order->get_id(), $return_refund->get_id() );
$refund_cogs_retry_id = (int) $wpdb->get_var(
	$wpdb->prepare(
		'SELECT id FROM %i WHERE source_type = %s AND source_id = %d',
		$wpdb->prefix . 'gshoping_journal_entries',
		'wc_refund_cogs',
		$return_refund->get_id()
	)
);
gshoping_integration_assert( $refund_cogs_retry_id > 0, 'Duplicate refund callback retries a missing COGS journal' );
gshoping_integration_assert( 6.0 === Gshoping_Inventory::get_stock_balance( $main_branch_id, $return_product_id ), 'Replayed refund does not restore stock twice' );

$amount_only_refund = wc_create_refund(
	array(
		'order_id'       => $return_order->get_id(),
		'amount'         => 2,
		'reason'         => 'Financial-only adjustment',
		'refund_payment' => false,
		'restock_items'  => false,
	)
);
gshoping_integration_assert( $amount_only_refund instanceof WC_Order_Refund, 'WooCommerce amount-only refund record is created' );
Gshoping_Order_Returns::handle_refund( $return_order->get_id(), $amount_only_refund->get_id() );
$amount_only_revenue_id = (int) $wpdb->get_var(
	$wpdb->prepare(
		'SELECT id FROM %i WHERE source_type = %s AND source_id = %d',
		$wpdb->prefix . 'gshoping_journal_entries',
		'wc_refund_revenue',
		$amount_only_refund->get_id()
	)
);
$amount_only_cogs_id = (int) $wpdb->get_var(
	$wpdb->prepare(
		'SELECT id FROM %i WHERE source_type = %s AND source_id = %d',
		$wpdb->prefix . 'gshoping_journal_entries',
		'wc_refund_cogs',
		$amount_only_refund->get_id()
	)
);
gshoping_integration_assert( $amount_only_revenue_id > 0 && ! $amount_only_cogs_id, 'Amount-only refunds reverse revenue without inventing a stock or COGS return' );
gshoping_integration_assert( 6.0 === Gshoping_Inventory::get_stock_balance( $main_branch_id, $return_product_id ), 'Amount-only refund does not change stock quantities' );
Gshoping_Order_Returns::handle_refund( $return_order->get_id(), $amount_only_refund->get_id() );
$amount_only_revenue_count = (int) $wpdb->get_var(
	$wpdb->prepare(
		'SELECT COUNT(*) FROM %i WHERE source_type = %s AND source_id = %d',
		$wpdb->prefix . 'gshoping_journal_entries',
		'wc_refund_revenue',
		$amount_only_refund->get_id()
	)
);
gshoping_integration_assert( 1 === $amount_only_revenue_count, 'Replayed amount-only refund does not duplicate its revenue reversal' );

$pending_cancel_order = wc_create_order();
$pending_cancel_line = new WC_Order_Item_Product();
$pending_cancel_line->set_product( wc_get_product( $return_product_id ) );
$pending_cancel_line->set_quantity( 1 );
$pending_cancel_line->set_subtotal( '10' );
$pending_cancel_line->set_total( '10' );
$pending_cancel_order->add_item( $pending_cancel_line );
$pending_cancel_order->calculate_totals();
$pending_cancel_order->save();
Gshoping_Order_Returns::handle_cancel( $pending_cancel_order->get_id() );
$pending_cancel_revenue_id = (int) $wpdb->get_var(
	$wpdb->prepare(
		'SELECT id FROM %i WHERE source_type = %s AND source_id = %d',
		$wpdb->prefix . 'gshoping_journal_entries',
		'wc_cancel_revenue',
		$pending_cancel_order->get_id()
	)
);
gshoping_integration_assert( ! $pending_cancel_revenue_id, 'Cancelling an order with no original revenue journal does not create a negative revenue reversal' );
$cancel_order = wc_create_order();
$cancel_line = new WC_Order_Item_Product();
$cancel_line->set_product( wc_get_product( $return_product_id ) );
$cancel_line->set_quantity( 2 );
$cancel_line->set_subtotal( '20' );
$cancel_line->set_total( '20' );
$cancel_order->add_item( $cancel_line );
$cancel_order->calculate_totals();
$cancel_order->save();
$cancel_order->update_status( 'processing' );
gshoping_integration_assert( 4.0 === Gshoping_Inventory::get_stock_balance( $main_branch_id, $return_product_id ), 'Second order deducts two items before cancellation' );
Gshoping_Order_Returns::handle_cancel( $cancel_order->get_id() );
gshoping_integration_assert( 6.0 === Gshoping_Inventory::get_stock_balance( $main_branch_id, $return_product_id ), 'Cancelled order restores its outstanding sold quantity' );
$return_cancelled_value = (float) $wpdb->get_var(
	$wpdb->prepare(
		'SELECT inventory_value FROM %i WHERE branch_id = %d AND product_id = %d AND variation_id = 0',
		$wpdb->prefix . 'gshoping_stock_balances',
		$main_branch_id,
		$return_product_id
	)
);
gshoping_integration_assert( 15.0 === $return_cancelled_value, 'Cancellation restores inventory value at the original sale cost' );
$cancel_cogs_entry_id = (int) $wpdb->get_var(
	$wpdb->prepare(
		'SELECT id FROM %i WHERE source_type = %s AND source_id = %d',
		$wpdb->prefix . 'gshoping_journal_entries',
		'wc_cancel_cogs',
		$cancel_order->get_id()
	)
);
$cancel_cogs_entry = $cancel_cogs_entry_id ? Gshoping_Accounting::get_entry( $cancel_cogs_entry_id ) : false;
gshoping_integration_assert( $cancel_cogs_entry && 2 === count( $cancel_cogs_entry->lines ), 'Online cancellation posts a balanced COGS reversal and inventory restoration' );
$cancel_revenue_entry_id = (int) $wpdb->get_var(
	$wpdb->prepare(
		'SELECT id FROM %i WHERE source_type = %s AND source_id = %d',
		$wpdb->prefix . 'gshoping_journal_entries',
		'wc_cancel_revenue',
		$cancel_order->get_id()
	)
);
$cancel_revenue_entry = $cancel_revenue_entry_id ? Gshoping_Accounting::get_entry( $cancel_revenue_entry_id ) : false;
gshoping_integration_assert( $cancel_revenue_entry && 2 === count( $cancel_revenue_entry->lines ), 'Online cancellation reverses remaining revenue against the receivable' );
Gshoping_Order_Returns::handle_cancel( $cancel_order->get_id() );
gshoping_integration_assert( 6.0 === Gshoping_Inventory::get_stock_balance( $main_branch_id, $return_product_id ), 'Repeated cancellation callback does not restore stock twice' );

$no_stock_cancel_order = wc_create_order();
$no_stock_cancel_line = new WC_Order_Item_Product();
$no_stock_cancel_line->set_product( wc_get_product( $return_product_id ) );
$no_stock_cancel_line->set_quantity( 1 );
$no_stock_cancel_line->set_subtotal( '10' );
$no_stock_cancel_line->set_total( '10' );
$no_stock_cancel_order->add_item( $no_stock_cancel_line );
$no_stock_cancel_order->calculate_totals();
$no_stock_cancel_order->save();
$no_stock_cancel_order->update_status( 'processing' );
$no_stock_cancel_refund = wc_create_refund(
	array(
		'order_id'       => $no_stock_cancel_order->get_id(),
		'amount'         => 4,
		'reason'         => 'Return item before order cancellation',
		'line_items'     => array(
			$no_stock_cancel_line->get_id() => array(
				'qty'          => 1,
				'refund_total' => 4,
				'refund_tax'   => array(),
			),
		),
		'refund_payment' => false,
		'restock_items'  => false,
	)
);
gshoping_integration_assert( $no_stock_cancel_refund instanceof WC_Order_Refund, 'Pre-cancellation refund record is created' );
Gshoping_Order_Returns::handle_refund( $no_stock_cancel_order->get_id(), $no_stock_cancel_refund->get_id() );
$balance_after_pre_cancel_refund = Gshoping_Inventory::get_stock_balance( $main_branch_id, $return_product_id );
Gshoping_Order_Returns::handle_cancel( $no_stock_cancel_order->get_id() );
$no_stock_cancel_revenue_id = (int) $wpdb->get_var(
	$wpdb->prepare(
		'SELECT id FROM %i WHERE source_type = %s AND source_id = %d',
		$wpdb->prefix . 'gshoping_journal_entries',
		'wc_cancel_revenue',
		$no_stock_cancel_order->get_id()
	)
);
$no_stock_cancel_revenue = $no_stock_cancel_revenue_id ? Gshoping_Accounting::get_entry( $no_stock_cancel_revenue_id ) : false;
gshoping_integration_assert(
	$no_stock_cancel_revenue && '6.00' === $no_stock_cancel_revenue->total_debit,
	'Cancellation reverses remaining revenue even when a prior refund has already returned every stock item'
);
gshoping_integration_assert(
	abs( $balance_after_pre_cancel_refund - Gshoping_Inventory::get_stock_balance( $main_branch_id, $return_product_id ) ) < 0.00001,
	'Cancellation with no remaining stock does not restore stock twice'
);
wp_set_current_user( 1 );



// POS finalization recovery must restore only stock deducted by its own pending POS order.
$recovery_product = new WC_Product_Simple();
$recovery_product->set_name( 'Gshoping POS Recovery Sample' );
$recovery_product->update_meta_data( '_gshoping_cost_price', '2.00' );
$recovery_product->set_status( 'publish' );
$recovery_product_id = $recovery_product->save();
$recovery_opening = Gshoping_Inventory::record_movement(
	array(
		'branch_id'     => $main_branch_id,
		'product_id'    => $recovery_product_id,
		'movement_type' => 'opening',
		'quantity'      => '5',
		'note'          => 'POS recovery test opening stock',
	)
);
gshoping_integration_assert( is_int( $recovery_opening ), 'POS recovery fixture receives opening stock' );
$recovery_order = wc_create_order(
	array(
		'status'      => 'pending',
		'created_via' => 'gshoping_pos',
	)
);
$recovery_order->add_product( wc_get_product( $recovery_product_id ), 2 );
$recovery_order->update_meta_data( '_gshoping_pos_stock_recorded', 'yes' );
$recovery_order->save();
$recovery_batch = Gshoping_Inventory::record_sale_batch(
	$main_branch_id,
	array(
		array(
			'product_id' => $recovery_product_id,
			'quantity'   => '2',
		),
	),
	'pos-order-' . $recovery_order->get_id(),
	'pos_order',
	$recovery_order->get_id()
);
gshoping_integration_assert( is_array( $recovery_batch ) && 1 === count( $recovery_batch ), 'POS recovery fixture commits its original stock batch' );
gshoping_integration_assert( 3.0 === Gshoping_Inventory::get_stock_balance( $main_branch_id, $recovery_product_id ), 'POS recovery fixture deducts the original sale quantity' );
$recovery_product = wc_get_product( $recovery_product_id );
$recovery_product->update_meta_data( '_gshoping_cost_price', '9.00' );
$recovery_product->save();
$recovery_movement = Gshoping_Inventory::record_pos_recovery_movement(
	$recovery_order->get_id(),
	$main_branch_id,
	$recovery_product_id,
	0,
	'2'
);
gshoping_integration_assert( is_int( $recovery_movement ) && 5.0 === Gshoping_Inventory::get_stock_balance( $main_branch_id, $recovery_product_id ), 'Validated POS finalization recovery restores the original deducted quantity' );
$duplicate_recovery = Gshoping_Inventory::record_pos_recovery_movement(
	$recovery_order->get_id(),
	$main_branch_id,
	$recovery_product_id,
	0,
	'2'
);
gshoping_integration_assert(
	is_wp_error( $duplicate_recovery ) && 'gshoping_pos_recovery_exceeds_sale' === $duplicate_recovery->get_error_code()
		&& 5.0 === Gshoping_Inventory::get_stock_balance( $main_branch_id, $recovery_product_id ),
	'POS recovery cannot restore the same sale quantity twice'
);

$cashier_user_id = wp_insert_user(
	array(
		'user_login' => 'gshoping-integration-cashier',
		'user_pass'  => wp_generate_password(),
		'user_email' => 'gshoping-integration-cashier@example.test',
		'role'       => 'gshoping_cashier',
	)
);
gshoping_integration_assert( ! is_wp_error( $cashier_user_id ), 'Integration cashier account can be created' );
wp_set_current_user( $cashier_user_id );
$cashier_sale = Gshoping_Inventory::record_movement(
	array(
		'branch_id'     => $main_branch_id,
		'product_id'    => $product_id,
		'movement_type' => 'sale',
		'quantity'      => '0.5',
	)
);
gshoping_integration_assert(
	is_wp_error( $cashier_sale ) && 'gshoping_movement_requires_source_workflow' === $cashier_sale->get_error_code(),
	'Cashier cannot bypass register checkout through the generic stock movement API'
);
$cashier_adjustment = Gshoping_Inventory::record_movement(
	array(
		'branch_id'     => $main_branch_id,
		'product_id'    => $product_id,
		'movement_type' => 'adjustment_in',
		'quantity'      => '1',
		'note'          => 'Unauthorized test adjustment',
	)
);
gshoping_integration_assert( is_wp_error( $cashier_adjustment ) && 'gshoping_forbidden_movement' === $cashier_adjustment->get_error_code(), 'Cashier cannot record manual stock adjustments' );
$cashier_supplier_return = Gshoping_Purchase_Returns::return_items( 1, array(), 'cashier-return-forbidden' );
gshoping_integration_assert( is_wp_error( $cashier_supplier_return ) && 'gshoping_purchase_return_forbidden' === $cashier_supplier_return->get_error_code(), 'Cashier cannot create supplier purchase returns' );
// Supplier directory access is restricted to purchase managers.
wp_set_current_user( 1 );
$supplier_id = Gshoping_Suppliers::save_supplier(
	array(
		'name'           => '  Gshoping Test Supplier  ',
		'contact_person' => 'Test Contact',
		'phone'          => '+977-9800000000',
		'email'          => 'supplier@example.test',
		'tax_id'         => 'PAN-TEST-01',
		'address'        => 'Kathmandu',
		'notes'          => 'Integration supplier record',
		'is_active'      => '1',
	)
);
gshoping_integration_assert( is_int( $supplier_id ) && $supplier_id > 0, 'Purchase manager can create a supplier record' );
$supplier_row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $wpdb->prefix . 'gshoping_suppliers', $supplier_id ) );
gshoping_integration_assert( $supplier_row && 'Gshoping Test Supplier' === $supplier_row->name && 'supplier@example.test' === $supplier_row->email, 'Supplier details are sanitized and persisted' );
$invalid_supplier = Gshoping_Suppliers::save_supplier(
	array(
		'name'  => 'Invalid Email Supplier',
		'email' => 'not-an-email',
	)
);
gshoping_integration_assert( is_wp_error( $invalid_supplier ) && 'gshoping_supplier_email_invalid' === $invalid_supplier->get_error_code(), 'Invalid supplier email is rejected' );
$updated_supplier = Gshoping_Suppliers::save_supplier(
	array(
		'name'      => 'Gshoping Test Supplier Updated',
		'email'     => 'accounts@example.test',
		'is_active' => '',
	),
	$supplier_id
);
$supplier_row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $wpdb->prefix . 'gshoping_suppliers', $supplier_id ) );
gshoping_integration_assert( $updated_supplier === $supplier_id && 'Gshoping Test Supplier Updated' === $supplier_row->name && 0 === (int) $supplier_row->is_active, 'Supplier can be updated and archived without deletion' );
// Purchase orders must save the header and every validated item as one transaction.
wp_set_current_user( 1 );
$purchase_supplier_id = Gshoping_Suppliers::save_supplier(
	array(
		'name' => 'Gshoping Purchase Supplier',
		'is_active' => '1',
	)
);
gshoping_integration_assert( is_int( $purchase_supplier_id ) && $purchase_supplier_id > 0, 'Active supplier is available for purchase order tests' );
gshoping_integration_assert( class_exists( 'Gshoping_Supplier_Finance' ), 'Supplier finance service is loaded' );
$invoice_id = Gshoping_Supplier_Finance::create_invoice(
	array(
		'supplier_id' => $purchase_supplier_id,
		'invoice_number' => 'INV-TEST-001',
		'invoice_date' => '2026-12-14',
		'amount' => '1000.00',
	)
);
gshoping_integration_assert( is_int( $invoice_id ) && $invoice_id > 0, 'Supplier invoice is created and persisted' );
$invoice_journal_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE source_type = %s AND source_id = %d', $wpdb->prefix . 'gshoping_journal_entries', 'supplier_invoice', $invoice_id ) );
$invoice_journal = Gshoping_Accounting::get_entry( $invoice_journal_id );
gshoping_integration_assert( $invoice_journal && '1000.00' === $invoice_journal->total_debit && '1000.00' === $invoice_journal->total_credit, 'Supplier invoice posts a balanced inventory and payable journal' );
gshoping_integration_assert( 2 === count( $invoice_journal->lines ) && '1200' === $invoice_journal->lines[0]->account_code && '2000' === $invoice_journal->lines[1]->account_code, 'Supplier invoice journal debits inventory and credits accounts payable' );
$invoice_duplicate = Gshoping_Supplier_Finance::create_invoice(
	array(
		'supplier_id' => $purchase_supplier_id,
		'invoice_number' => 'INV-TEST-001',
		'invoice_date' => '2026-12-14',
		'amount' => '1000.00',
	)
);
gshoping_integration_assert( is_wp_error( $invoice_duplicate ), 'Duplicate supplier invoice number is rejected' );
$partial_payment = Gshoping_Supplier_Finance::record_payment( $invoice_id, '400.00', 'bank', 'integration-payment-001' );
gshoping_integration_assert( is_int( $partial_payment ) && $partial_payment > 0, 'Partial supplier payment is recorded' );
$payment_journal_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE source_type = %s AND source_id = %d', $wpdb->prefix . 'gshoping_journal_entries', 'supplier_payment', $partial_payment ) );
$payment_journal = Gshoping_Accounting::get_entry( $payment_journal_id );
gshoping_integration_assert( $payment_journal && '400.00' === $payment_journal->total_debit && '400.00' === $payment_journal->total_credit, 'Supplier partial payment posts a balanced journal' );
gshoping_integration_assert( 2 === count( $payment_journal->lines ) && '2000' === $payment_journal->lines[0]->account_code && '1010' === $payment_journal->lines[1]->account_code, 'Bank supplier payment debits payables and credits bank' );
$invoice_balance = $wpdb->get_row( $wpdb->prepare( 'SELECT amount, paid_amount, status FROM %i WHERE id = %d', $wpdb->prefix . 'gshoping_supplier_invoices', $invoice_id ) );
gshoping_integration_assert( '400.00' === $invoice_balance->paid_amount && 'partial' === $invoice_balance->status, 'Partial payment updates paid amount and outstanding status' );
$payment_replay = Gshoping_Supplier_Finance::record_payment( $invoice_id, '400.00', 'bank', 'integration-payment-001' );
gshoping_integration_assert( $partial_payment === $payment_replay, 'Supplier payment request replay returns the original payment without duplicating it' );
$wpdb->delete( $wpdb->prefix . 'gshoping_journal_lines', array( 'entry_id' => $payment_journal_id ), array( '%d' ) );
$wpdb->delete( $wpdb->prefix . 'gshoping_journal_entries', array( 'id' => $payment_journal_id ), array( '%d' ) );
$payment_recovery = Gshoping_Supplier_Finance::record_payment( $invoice_id, '400.00', 'bank', 'integration-payment-001' );
$recovered_payment_journal_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE source_type = %s AND source_id = %d', $wpdb->prefix . 'gshoping_journal_entries', 'supplier_payment', $partial_payment ) );
$recovered_payment_journal = Gshoping_Accounting::get_entry( $recovered_payment_journal_id );
gshoping_integration_assert( $partial_payment === $payment_recovery, 'Supplier payment retry preserves the original payment ID while repairing a missing journal' );
gshoping_integration_assert( $recovered_payment_journal && '400.00' === $recovered_payment_journal->total_debit && '400.00' === $recovered_payment_journal->total_credit, 'Supplier payment replay restores its balanced accounting journal exactly once' );
$payment_key_conflict = Gshoping_Supplier_Finance::record_payment( $invoice_id, '400.00', 'cash', 'integration-payment-001' );
gshoping_integration_assert( is_wp_error( $payment_key_conflict ) && 'gshoping_payment_key_conflict' === $payment_key_conflict->get_error_code(), 'Supplier payment request key cannot be reused with a different method' );
$overpayment = Gshoping_Supplier_Finance::record_payment( $invoice_id, '700.00', 'cash', 'integration-payment-002' );
gshoping_integration_assert( is_wp_error( $overpayment ) && 'gshoping_payment_overpay' === $overpayment->get_error_code(), 'Supplier invoice overpayment is rejected' );
$final_payment = Gshoping_Supplier_Finance::record_payment( $invoice_id, '600.00', 'cash', 'integration-payment-003' );
gshoping_integration_assert( is_int( $final_payment ) && $final_payment > 0, 'Remaining supplier invoice balance can be paid' );
$invoice_balance = $wpdb->get_row( $wpdb->prepare( 'SELECT amount, paid_amount, status FROM %i WHERE id = %d', $wpdb->prefix . 'gshoping_supplier_invoices', $invoice_id ) );
gshoping_integration_assert( '1000.00' === $invoice_balance->paid_amount && 'paid' === $invoice_balance->status, 'Full payment closes invoice outstanding balance' );

$stock_before_purchase = Gshoping_Inventory::get_stock_balance( $main_branch_id, $product_id );
$purchase_order_id = Gshoping_Purchases::create_order(
	array(
		'supplier_id' => $purchase_supplier_id,
		'order_date' => '2026-12-14',
		'expected_date' => '2026-12-20',
		'notes' => 'Integration purchase order',
		'items' => array(
			array(
				'product_id' => $product_id,
				'quantity' => '2.5',
				'unit_cost' => '40.00',
			),
			array(
				'product_id' => $product_id,
				'quantity' => '1',
				'unit_cost' => '15.00',
			),
		),
	)
);
gshoping_integration_assert( is_int( $purchase_order_id ) && $purchase_order_id > 0, 'Purchase manager can create a purchase order with multiple items' );
$purchase_order = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $wpdb->prefix . 'gshoping_purchase_orders', $purchase_order_id ) );
$purchase_items = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE purchase_order_id = %d ORDER BY id ASC', $wpdb->prefix . 'gshoping_purchase_order_items', $purchase_order_id ) );
gshoping_integration_assert( $purchase_order && 'PO-' . str_pad( (string) $purchase_order_id, 8, '0', STR_PAD_LEFT ) === $purchase_order->order_number && 'draft' === $purchase_order->status, 'Purchase order number and draft status are stored' );
gshoping_integration_assert( 2 === count( $purchase_items ) && '115.00' === wc_format_decimal( $purchase_order->subtotal, 2 ), 'Purchase order items and calculated subtotal persist correctly' );
gshoping_integration_assert( 0.0 === abs( $stock_before_purchase - Gshoping_Inventory::get_stock_balance( $main_branch_id, $product_id ) ), 'Purchase order creation does not change stock before goods receipt' );
$invalid_purchase = Gshoping_Purchases::create_order(
	array(
		'supplier_id' => $purchase_supplier_id,
		'items' => array(
			array(
				'product_id' => $product_id,
				'quantity' => '-1',
				'unit_cost' => '20',
			),
		),
	)
);
gshoping_integration_assert( is_wp_error( $invalid_purchase ) && 'gshoping_purchase_item_invalid' === $invalid_purchase->get_error_code(), 'Invalid purchase quantity is rejected' );
$invalid_purchase_date = Gshoping_Purchases::create_order(
	array(
		'supplier_id' => $purchase_supplier_id,
		'order_date' => '2026-02-30',
		'items' => array(
			array(
				'product_id' => $product_id,
				'quantity' => '1',
				'unit_cost' => '20',
			),
		),
	)
);
gshoping_integration_assert( is_wp_error( $invalid_purchase_date ) && 'gshoping_purchase_date_invalid' === $invalid_purchase_date->get_error_code(), 'Purchase orders reject impossible calendar dates' );
$reversed_purchase_dates = Gshoping_Purchases::create_order(
	array(
		'supplier_id' => $purchase_supplier_id,
		'order_date' => '2026-12-14',
		'expected_date' => '2026-12-13',
		'items' => array(
			array(
				'product_id' => $product_id,
				'quantity' => '1',
				'unit_cost' => '20',
			),
		),
	)
);
gshoping_integration_assert( is_wp_error( $reversed_purchase_dates ) && 'gshoping_purchase_date_invalid' === $reversed_purchase_dates->get_error_code(), 'Purchase orders reject expected delivery dates before the order date' );
$inactive_purchase = Gshoping_Purchases::create_order(
	array(
		'supplier_id' => $updated_supplier,
		'items' => array(
			array(
				'product_id' => $product_id,
				'quantity' => '1',
				'unit_cost' => '20',
			),
		),
	)
);
gshoping_integration_assert( is_wp_error( $inactive_purchase ) && 'gshoping_purchase_supplier_invalid' === $inactive_purchase->get_error_code(), 'Archived suppliers cannot receive new purchase orders' );
gshoping_integration_assert( true === Gshoping_Purchases::mark_ordered( $purchase_order_id ), 'Draft purchase order can be marked ordered' );
$purchase_order = $wpdb->get_row( $wpdb->prepare( 'SELECT status FROM %i WHERE id = %d', $wpdb->prefix . 'gshoping_purchase_orders', $purchase_order_id ) );
gshoping_integration_assert( $purchase_order && 'ordered' === $purchase_order->status, 'Purchase order status transition persists' );
$repeat_ordered = Gshoping_Purchases::mark_ordered( $purchase_order_id );
gshoping_integration_assert( is_wp_error( $repeat_ordered ), 'Already ordered purchase order cannot be transitioned twice' );

// Goods receiving is partial-capable, transactional, idempotent and updates the stock ledger.
$purchase_items = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE purchase_order_id = %d ORDER BY id ASC', $wpdb->prefix . 'gshoping_purchase_order_items', $purchase_order_id ) );
$stock_before_receipt = Gshoping_Inventory::get_stock_balance( $main_branch_id, $product_id );
$over_receipt = Gshoping_Receiving::receive_items(
	$purchase_order_id,
	array(
		$purchase_items[0]->id => '2.6',
		$purchase_items[1]->id => '0.5',
	),
	'integration-receipt-over-001'
);
gshoping_integration_assert( is_wp_error( $over_receipt ) && 'gshoping_receiving_over_quantity' === $over_receipt->get_error_code(), 'Goods receiving rejects over-receipt' );
gshoping_integration_assert( 0.0 === abs( $stock_before_receipt - Gshoping_Inventory::get_stock_balance( $main_branch_id, $product_id ) ), 'Rejected over-receipt rolls back every stock change' );

$partial_receipt = Gshoping_Receiving::receive_items(
	$purchase_order_id,
	array(
		$purchase_items[0]->id => '2.0',
	),
	'integration-receipt-partial-001',
	'First partial delivery'
);
gshoping_integration_assert( is_int( $partial_receipt ) && $partial_receipt > 0, 'Goods receipt records a partial delivery' );
gshoping_integration_assert( 0.0 === abs( $stock_before_receipt + 2.0 - Gshoping_Inventory::get_stock_balance( $main_branch_id, $product_id ) ), 'Partial receiving increases the shared stock ledger by the received quantity' );
$purchase_order = $wpdb->get_row( $wpdb->prepare( 'SELECT status FROM %i WHERE id = %d', $wpdb->prefix . 'gshoping_purchase_orders', $purchase_order_id ) );
gshoping_integration_assert( $purchase_order && 'partially_received' === $purchase_order->status, 'Purchase order is marked partially received while quantities remain outstanding' );
$receipt_replay = Gshoping_Receiving::receive_items(
	$purchase_order_id,
	array( $purchase_items[0]->id => '2.0' ),
	'integration-receipt-partial-001'
);
gshoping_integration_assert( is_wp_error( $receipt_replay ) && 'gshoping_receiving_duplicate' === $receipt_replay->get_error_code(), 'Repeated receiving request key is rejected idempotently' );
gshoping_integration_assert( 0.0 === abs( $stock_before_receipt + 2.0 - Gshoping_Inventory::get_stock_balance( $main_branch_id, $product_id ) ), 'Repeated receiving request does not add stock twice' );

ob_start();
Gshoping_Receiving::render_page();
$receiving_page_html = ob_get_clean();
gshoping_integration_assert( false !== strpos( $receiving_page_html, 'Goods receiving' ) && false !== strpos( $receiving_page_html, 'Receive now' ), 'Goods receiving admin page renders outstanding quantities and protected forms' );

$final_receipt = Gshoping_Receiving::receive_items(
	$purchase_order_id,
	array(
		$purchase_items[0]->id => '0.5',
		$purchase_items[1]->id => '1.0',
	),
	'integration-receipt-final-001',
	'Final delivery'
);
gshoping_integration_assert( is_int( $final_receipt ) && $final_receipt > 0, 'Goods receiving accepts remaining quantities in a later receipt' );
$purchase_order = $wpdb->get_row( $wpdb->prepare( 'SELECT status FROM %i WHERE id = %d', $wpdb->prefix . 'gshoping_purchase_orders', $purchase_order_id ) );
gshoping_integration_assert( $purchase_order && 'received' === $purchase_order->status, 'Purchase order becomes fully received when every line is complete' );
gshoping_integration_assert( 0.0 === abs( $stock_before_receipt + 3.5 - Gshoping_Inventory::get_stock_balance( $main_branch_id, $product_id ) ), 'All partial receipts add the exact ordered quantity to stock' );
$receipt_count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE purchase_order_id = %d', $wpdb->prefix . 'gshoping_purchase_receipts', $purchase_order_id ) );
gshoping_integration_assert( 2 === $receipt_count, 'Each successful partial delivery has its own receipt record' );

// Supplier returns are restricted to quantities actually received and update stock atomically.
gshoping_integration_assert( class_exists( 'Gshoping_Purchase_Returns' ), 'Supplier purchase return service is loaded' );
$return_receipt_item = $wpdb->get_row(
	$wpdb->prepare(
		'SELECT id, quantity FROM %i WHERE receipt_id = %d AND purchase_order_item_id = %d',
		$wpdb->prefix . 'gshoping_purchase_receipt_items',
		$final_receipt,
		$purchase_items[0]->id
	)
);
gshoping_integration_assert( $return_receipt_item && 0.5 === (float) $return_receipt_item->quantity, 'Purchase return test references the actual received receipt line' );
$stock_before_supplier_return = Gshoping_Inventory::get_stock_balance( $main_branch_id, $product_id );
$partial_supplier_return = Gshoping_Purchase_Returns::return_items(
	$final_receipt,
	array( $return_receipt_item->id => '0.25' ),
	'integration-supplier-return-001',
	'Damaged packaging'
);
gshoping_integration_assert( is_int( $partial_supplier_return ) && $partial_supplier_return > 0, 'Supplier accepts a partial return against a real goods receipt line' );
gshoping_integration_assert( 0.000001 > abs( ( $stock_before_supplier_return - 0.25 ) - Gshoping_Inventory::get_stock_balance( $main_branch_id, $product_id ) ), 'Supplier return reduces shared stock by the exact returned quantity' );
$return_replay = Gshoping_Purchase_Returns::return_items(
	$final_receipt,
	array( $return_receipt_item->id => '0.25' ),
	'integration-supplier-return-001'
);
gshoping_integration_assert( is_wp_error( $return_replay ) && 'gshoping_purchase_return_duplicate' === $return_replay->get_error_code(), 'Duplicate supplier return request key is rejected' );
gshoping_integration_assert( 0.000001 > abs( ( $stock_before_supplier_return - 0.25 ) - Gshoping_Inventory::get_stock_balance( $main_branch_id, $product_id ) ), 'Duplicate supplier return does not deduct stock twice' );
$over_supplier_return = Gshoping_Purchase_Returns::return_items(
	$final_receipt,
	array( $return_receipt_item->id => '0.30' ),
	'integration-supplier-return-over-001'
);
gshoping_integration_assert( is_wp_error( $over_supplier_return ) && 'gshoping_purchase_return_over_quantity' === $over_supplier_return->get_error_code(), 'Supplier return cannot exceed the remaining received quantity' );
gshoping_integration_assert( 0.000001 > abs( ( $stock_before_supplier_return - 0.25 ) - Gshoping_Inventory::get_stock_balance( $main_branch_id, $product_id ) ), 'Rejected over-return leaves stock unchanged' );
$return_balance_table = $wpdb->prefix . 'gshoping_stock_balances';
$wpdb->update(
	$return_balance_table,
	array(
		'quantity' => '0.000000',
	),
	array(
		'branch_id' => $main_branch_id,
		'product_id' => $product_id,
		'variation_id' => 0,
	),
	array( '%f' ),
	array( '%d', '%d', '%d' )
);
$insufficient_supplier_return = Gshoping_Purchase_Returns::return_items(
	$final_receipt,
	array( $return_receipt_item->id => '0.10' ),
	'integration-supplier-return-insufficient-001'
);
gshoping_integration_assert( is_wp_error( $insufficient_supplier_return ) && 'gshoping_purchase_return_insufficient_stock' === $insufficient_supplier_return->get_error_code(), 'Supplier return is blocked when returned goods are no longer in stock' );
$wpdb->update(
	$return_balance_table,
	array(
		'quantity' => number_format( $stock_before_supplier_return - 0.25, 6, '.', '' ),
	),
	array(
		'branch_id' => $main_branch_id,
		'product_id' => $product_id,
		'variation_id' => 0,
	),
	array( '%f' ),
	array( '%d', '%d', '%d' )
);
$return_row = $wpdb->get_row( $wpdb->prepare( 'SELECT credit_amount FROM %i WHERE id = %d', $wpdb->prefix . 'gshoping_purchase_returns', $partial_supplier_return ) );
$credit_row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE return_id = %d', $wpdb->prefix . 'gshoping_supplier_credits', $partial_supplier_return ) );
gshoping_integration_assert( $return_row && abs( 0.25 * (float) $purchase_items[0]->unit_cost - (float) $return_row->credit_amount ) < 0.00001, 'Supplier return calculates credit using the original purchase unit cost' );
gshoping_integration_assert( $credit_row && 'pending' === $credit_row->status && (int) $credit_row->supplier_id === $purchase_supplier_id, 'Supplier credit record is linked to the correct supplier and return' );
$supplier_credit_journal = $wpdb->get_row(
	$wpdb->prepare(
		'SELECT id, total_debit, total_credit, source_type, source_id FROM %i WHERE idempotency_key = %s',
		$wpdb->prefix . 'gshoping_journal_entries',
		'supplier-credit-' . (int) $credit_row->id
	)
);
gshoping_integration_assert(
	$supplier_credit_journal && 'supplier_credit' === $supplier_credit_journal->source_type && (int) $supplier_credit_journal->source_id === (int) $credit_row->id && (float) $supplier_credit_journal->total_debit === (float) $supplier_credit_journal->total_credit,
	'Supplier return automatically posts an idempotent balanced supplier-credit journal'
);
gshoping_integration_assert(
	$supplier_credit_journal && abs( (float) $supplier_credit_journal->total_debit - (float) wc_format_decimal( $return_row->credit_amount, 2 ) ) < 0.001,
	'Supplier return journal rounds the original-cost credit to the accounting currency precision'
);
$supplier_credit_lines = $wpdb->get_results(
	$wpdb->prepare(
		'SELECT a.account_code, l.debit, l.credit FROM %i l INNER JOIN %i a ON a.id = l.account_id WHERE l.entry_id = %d',
		$wpdb->prefix . 'gshoping_journal_lines',
		$wpdb->prefix . 'gshoping_accounts',
		(int) $supplier_credit_journal->id
	)
);
$supplier_credit_accounts = array();
foreach ( $supplier_credit_lines as $supplier_credit_line ) {
	$supplier_credit_accounts[ $supplier_credit_line->account_code ] = $supplier_credit_line;
}
gshoping_integration_assert(
	isset( $supplier_credit_accounts['2000'], $supplier_credit_accounts['1200'] ) && (float) $supplier_credit_accounts['2000']->debit > 0 && (float) $supplier_credit_accounts['1200']->credit > 0,
	'Supplier return journal debits Accounts Payable and credits Inventory at original purchase cost'
);
$credit_invoice_id = Gshoping_Supplier_Finance::create_invoice(
	array(
		'supplier_id' => $purchase_supplier_id,
		'invoice_number' => 'INV-CREDIT-APPLY-001',
		'invoice_date' => '2026-12-14',
		'amount' => '100.00',
	)
);
gshoping_integration_assert( is_int( $credit_invoice_id ) && $credit_invoice_id > 0, 'Supplier credit settlement invoice is created' );
$unposted_credit_inserted = $wpdb->insert(
	$wpdb->prefix . 'gshoping_supplier_credits',
	array(
		'return_id' => (int) $partial_supplier_return + 1000000,
		'supplier_id' => $purchase_supplier_id,
		'credit_number' => 'SC-UNPOSTED-TEST',
		'amount' => '5.000000',
		'status' => 'pending',
		'created_by' => get_current_user_id(),
		'created_at' => current_time( 'mysql', true ),
	),
	array( '%d', '%d', '%s', '%f', '%s', '%d', '%s' )
);
$unposted_credit_id = (int) $wpdb->insert_id;
$unposted_credit_application = Gshoping_Purchase_Returns::settle_credit( $unposted_credit_id, $credit_invoice_id, '1.00', 'integration-unposted-credit-001' );
$unposted_credit_invoice = $wpdb->get_row( $wpdb->prepare( 'SELECT credited_amount FROM %i WHERE id = %d', $wpdb->prefix . 'gshoping_supplier_invoices', $credit_invoice_id ) );
$unposted_credit_applications = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE credit_id = %d', $wpdb->prefix . 'gshoping_supplier_credit_applications', $unposted_credit_id ) );
gshoping_integration_assert(
	1 === $unposted_credit_inserted && is_wp_error( $unposted_credit_application ) && 'gshoping_credit_journal_pending' === $unposted_credit_application->get_error_code() && $unposted_credit_invoice && '0.00' === $unposted_credit_invoice->credited_amount && 0 === $unposted_credit_applications,
	'Supplier credit cannot be applied before its accounting journal is posted'
);
$wpdb->delete( $wpdb->prefix . 'gshoping_supplier_credits', array( 'id' => $unposted_credit_id ), array( '%d' ) );
$credit_application = Gshoping_Purchase_Returns::settle_credit( (int) $credit_row->id, $credit_invoice_id, '4.00', 'integration-credit-apply-001' );
gshoping_integration_assert( is_int( $credit_application ) && $credit_application > 0, 'Supplier credit can be partially applied to an invoice' );
$credit_replay = Gshoping_Purchase_Returns::settle_credit( (int) $credit_row->id, $credit_invoice_id, '4.00', 'integration-credit-apply-001' );
gshoping_integration_assert( $credit_application === $credit_replay, 'Supplier credit application replay returns the original application without duplicating it' );
$credit_key_conflict = Gshoping_Purchase_Returns::settle_credit( (int) $credit_row->id, $credit_invoice_id, '5.00', 'integration-credit-apply-001' );
gshoping_integration_assert( is_wp_error( $credit_key_conflict ) && 'gshoping_credit_key_conflict' === $credit_key_conflict->get_error_code(), 'Supplier credit request key cannot be reused with a different amount' );
$credit_overapply = Gshoping_Purchase_Returns::settle_credit( (int) $credit_row->id, $credit_invoice_id, '7.00', 'integration-credit-overapply-001' );
gshoping_integration_assert( is_wp_error( $credit_overapply ) && 'gshoping_credit_overapply' === $credit_overapply->get_error_code(), 'Supplier credit cannot be applied beyond its remaining amount' );
$credit_final_application = Gshoping_Purchase_Returns::settle_credit( (int) $credit_row->id, $credit_invoice_id, '6.00', 'integration-credit-apply-002' );
gshoping_integration_assert( is_int( $credit_final_application ) && $credit_final_application > 0, 'Remaining supplier credit can be applied in a later transaction' );
$settled_credit = $wpdb->get_row( $wpdb->prepare( 'SELECT status FROM %i WHERE id = %d', $wpdb->prefix . 'gshoping_supplier_credits', (int) $credit_row->id ) );
$settled_invoice = $wpdb->get_row( $wpdb->prepare( 'SELECT amount, paid_amount, credited_amount, status FROM %i WHERE id = %d', $wpdb->prefix . 'gshoping_supplier_invoices', $credit_invoice_id ) );
gshoping_integration_assert( $settled_credit && 'applied' === $settled_credit->status, 'Supplier credit status changes to applied when fully used' );
gshoping_integration_assert( $settled_invoice && '10.00' === $settled_invoice->credited_amount && 'partial' === $settled_invoice->status, 'Invoice separately tracks credit applied and recalculates its outstanding status' );
$supplier_invoice_overpay_after_credit = Gshoping_Supplier_Finance::record_payment( $credit_invoice_id, '91.00', 'bank', 'integration-payment-after-credit-overpay' );
gshoping_integration_assert( is_wp_error( $supplier_invoice_overpay_after_credit ) && 'gshoping_payment_overpay' === $supplier_invoice_overpay_after_credit->get_error_code(), 'Supplier payment cannot exceed invoice balance after applied supplier credits' );
$supplier_invoice_final_payment = Gshoping_Supplier_Finance::record_payment( $credit_invoice_id, '90.00', 'bank', 'integration-payment-after-credit-final' );
gshoping_integration_assert( is_int( $supplier_invoice_final_payment ) && $supplier_invoice_final_payment > 0, 'Supplier invoice remaining balance can be paid after supplier credit application' );
$credit_invoice_after_payment = $wpdb->get_row( $wpdb->prepare( 'SELECT amount, paid_amount, credited_amount, status FROM %i WHERE id = %d', $wpdb->prefix . 'gshoping_supplier_invoices', $credit_invoice_id ) );
gshoping_integration_assert( $credit_invoice_after_payment && '90.00' === $credit_invoice_after_payment->paid_amount && '10.00' === $credit_invoice_after_payment->credited_amount && 'paid' === $credit_invoice_after_payment->status, 'Supplier invoice status includes both cash payments and applied supplier credits' );

$supplier_retry_invoice_inserted = $wpdb->insert(
	$wpdb->prefix . 'gshoping_supplier_invoices',
	array(
		'supplier_id' => $purchase_supplier_id,
		'purchase_order_id' => 0,
		'invoice_number' => 'RETRY-ACCOUNTING-001',
		'invoice_date' => '2026-12-16',
		'amount' => '12.34',
		'paid_amount' => '0.00',
		'credited_amount' => '0.00',
		'status' => 'unpaid',
		'created_by' => 1,
		'created_at' => current_time( 'mysql', true ),
	),
	array( '%d', '%d', '%s', '%s', '%f', '%f', '%f', '%s', '%d', '%s' )
);
$supplier_retry_invoice_id = (int) $wpdb->insert_id;
gshoping_integration_assert( 1 === $supplier_retry_invoice_inserted && $supplier_retry_invoice_id > 0, 'Supplier journal recovery fixture is saved without a journal' );
$supplier_retry_result = Gshoping_Supplier_Finance::retry_pending_journals();
$supplier_retry_journal = $wpdb->get_var(
	$wpdb->prepare(
		'SELECT id FROM %i WHERE source_type = %s AND source_id = %d AND status = %s',
		$wpdb->prefix . 'gshoping_journal_entries',
		'supplier_invoice',
		$supplier_retry_invoice_id,
		'posted'
	)
);
gshoping_integration_assert(
	! is_wp_error( $supplier_retry_result ) && $supplier_retry_result['posted'] >= 1 && $supplier_retry_journal,
	'Supplier journal repair posts a missing invoice journal from its saved source record'
);
$supplier_retry_again = Gshoping_Supplier_Finance::retry_pending_journals();
gshoping_integration_assert(
	! is_wp_error( $supplier_retry_again ) && 0 === $supplier_retry_again['attempted'],
	'Repeated supplier journal repair is idempotent and does not create duplicate journals'
);
$supplier_reconciliation = Gshoping_Accounting::get_supplier_reconciliation();
$purchase_supplier_reconciliation = array_values(
	array_filter(
		$supplier_reconciliation,
		static function ( $row ) use ( $purchase_supplier_id ) {
			return (int) $row['supplier_id'] === (int) $purchase_supplier_id;
		}
	)
);
gshoping_integration_assert(
	1 === count( $purchase_supplier_reconciliation ) && '10.00' === $purchase_supplier_reconciliation[0]['credits_issued'] && '0.00' === $purchase_supplier_reconciliation[0]['unused_credits'],
	'Supplier reconciliation totals issued and fully applied supplier credits without double-counting them'
);
gshoping_integration_assert(
	$purchase_supplier_reconciliation && abs( (float) $purchase_supplier_reconciliation[0]['difference'] ) < 0.01,
	'Supplier reconciliation balances supplier credits against the automatically posted Accounts Payable journal'
);
ob_start();
Gshoping_Supplier_Finance::render_page();
$supplier_finance_html = ob_get_clean();
gshoping_integration_assert(
	false !== strpos( $supplier_finance_html, 'Supplier balance reconciliation (all time)' ) &&
	false !== strpos( $supplier_finance_html, 'Unused credits' ) &&
	false !== strpos( $supplier_finance_html, 'Accounts payable' ),
	'Supplier finance page renders all-time supplier balances, credit allocation and accounts-payable reconciliation'
);
$return_movement = $wpdb->get_row( $wpdb->prepare( 'SELECT movement_type, quantity FROM %i WHERE reference_type = %s AND reference_id = %d', $wpdb->prefix . 'gshoping_stock_movements', 'purchase_return', $partial_supplier_return ) );
gshoping_integration_assert( $return_movement && 'purchase_return' === $return_movement->movement_type && 0.25 === (float) $return_movement->quantity, 'Supplier return writes an immutable purchase_return stock movement' );
ob_start();
Gshoping_Purchase_Returns::render_page();
$purchase_returns_html = ob_get_clean();
gshoping_integration_assert( false !== strpos( $purchase_returns_html, 'Purchase returns and supplier credits' ) && false !== strpos( $purchase_returns_html, 'Save supplier return' ), 'Supplier return admin page renders return forms and credit records' );
gshoping_integration_assert( false !== strpos( $purchase_returns_html, 'Apply to invoice' ), 'Supplier return admin page renders supplier credit application column' );

wp_set_current_user( $cashier_user_id );
$forbidden_supplier = Gshoping_Suppliers::save_supplier( array( 'name' => 'Cashier Supplier Attempt' ) );
gshoping_integration_assert( is_wp_error( $forbidden_supplier ) && 'gshoping_supplier_forbidden' === $forbidden_supplier->get_error_code(), 'Cashier cannot create supplier records' );
wp_set_current_user( 1 );
wp_delete_user( $cashier_user_id );

// Verify manual bank statement matching and period locking.
$bank_test_account = Gshoping_Accounting::create_account(
	array(
		'account_code' => '1099',
		'name' => 'Integration Test Bank',
		'account_type' => 'asset',
		'normal_balance' => 'debit',
	)
);
gshoping_integration_assert( is_int( $bank_test_account ) && $bank_test_account > 0, 'Bank reconciliation test account can be created' );
$bank_test_income = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE account_code = %s', $wpdb->prefix . 'gshoping_accounts', '4000' ) );
$bank_test_entry = Gshoping_Accounting::post_entry(
	array(
		'entry_date' => '2026-12-15',
		'description' => 'Integration bank deposit',
		'idempotency_key' => 'integration-bank-reconciliation-deposit-001',
		'source_type' => 'integration_test',
		'source_id' => 1099,
		'lines' => array(
			array(
				'account_id' => $bank_test_account,
				'debit' => '25.00',
				'credit' => '0',
			),
			array(
				'account_id' => $bank_test_income,
				'debit' => '0',
				'credit' => '25.00',
			),
		),
	)
);
gshoping_integration_assert( is_int( $bank_test_entry ) && $bank_test_entry > 0, 'Bank reconciliation fixture posts a balanced bank deposit' );
$journal_export_rows = Gshoping_Accounting::get_journal_export_rows( '2026-12-01', '2026-12-31' );
$bank_export_rows = array_values(
	array_filter(
		$journal_export_rows,
		static function ( $row ) {
			return 'Integration bank deposit' === $row->description;
		}
	)
);
gshoping_integration_assert(
	is_array( $journal_export_rows ) && 2 === count( $bank_export_rows ) && '1099' === $bank_export_rows[0]->account_code,
	'Journal CSV export data includes both balanced posted lines with account references'
);
$invalid_journal_export = Gshoping_Accounting::get_journal_export_rows( '2026-13-40', '2026-12-01' );
gshoping_integration_assert( is_wp_error( $invalid_journal_export ) && 'gshoping_journal_export_date_invalid' === $invalid_journal_export->get_error_code(), 'Journal CSV export rejects invalid date ranges' );
$bank_test_line = (int) $wpdb->get_var(
	$wpdb->prepare(
		'SELECT id FROM %i WHERE entry_id = %d AND account_id = %d',
		$wpdb->prefix . 'gshoping_journal_lines',
		$bank_test_entry,
		$bank_test_account
	)
);
$bank_reconciliation_id = Gshoping_Bank_Reconciliation::create_reconciliation(
	array(
		'account_id' => $bank_test_account,
		'start_date' => '2026-12-01',
		'end_date' => '2026-12-31',
		'opening_balance' => '100.00',
		'statement_closing_balance' => '125.00',
	)
);
gshoping_integration_assert( is_int( $bank_reconciliation_id ) && $bank_reconciliation_id > 0, 'Bank statement period is created for an active bank account' );
$bank_csv_path = wp_tempnam( 'gshoping-bank-statement.csv' );
file_put_contents( $bank_csv_path, "date,description,amount,reference\n2026-12-15,Integration bank deposit,25.00,TXN-25\n" );
$bank_csv_import = Gshoping_Bank_Reconciliation::import_statement_csv( $bank_reconciliation_id, $bank_csv_path, 'bank-statement.csv' );
gshoping_integration_assert( is_array( $bank_csv_import ) && 1 === $bank_csv_import['imported_rows'] && 0 === $bank_csv_import['duplicate_rows'], 'Bank CSV importer stores a valid statement transaction row' );
$bank_csv_duplicate = Gshoping_Bank_Reconciliation::import_statement_csv( $bank_reconciliation_id, $bank_csv_path, 'bank-statement.csv' );
gshoping_integration_assert( is_wp_error( $bank_csv_duplicate ) && 'gshoping_bank_import_duplicate_file' === $bank_csv_duplicate->get_error_code(), 'Exact bank CSV file cannot be imported twice into the same statement' );
unlink( $bank_csv_path );
$bank_duplicate_rows_path = wp_tempnam( 'gshoping-bank-statement-duplicate-rows.csv' );
file_put_contents( $bank_duplicate_rows_path, "date,description,amount,reference\n2026-12-15,Integration bank deposit,25.00,TXN-25\n2026-12-15,Integration bank deposit,25.00,TXN-25\n" );
$bank_duplicate_rows = Gshoping_Bank_Reconciliation::import_statement_csv( $bank_reconciliation_id, $bank_duplicate_rows_path, 'duplicate-rows.csv' );
gshoping_integration_assert( is_array( $bank_duplicate_rows ) && 0 === $bank_duplicate_rows['imported_rows'] && 2 === $bank_duplicate_rows['duplicate_rows'], 'Bank CSV importer counts and skips repeated rows both within a file and across imports' );
unlink( $bank_duplicate_rows_path );
$bank_csv_lines = Gshoping_Bank_Reconciliation::get_imported_statement_lines( $bank_reconciliation_id );
gshoping_integration_assert( 1 === count( $bank_csv_lines ) && (int) $bank_csv_lines[0]->matched_journal_line_id > 0, 'Unique date-and-amount bank statement row auto-matches the posted ledger deposit' );
$bank_invalid_csv_path = wp_tempnam( 'gshoping-bank-statement-invalid.csv' );
file_put_contents( $bank_invalid_csv_path, "date,description,amount\n2026-02-30,Invalid date,20.00\n" );
$bank_invalid_csv = Gshoping_Bank_Reconciliation::import_statement_csv( $bank_reconciliation_id, $bank_invalid_csv_path, 'invalid.csv' );
gshoping_integration_assert( is_wp_error( $bank_invalid_csv ) && 'gshoping_bank_import_row_invalid' === $bank_invalid_csv->get_error_code(), 'Bank CSV importer rejects impossible dates and rolls back invalid files' );
unlink( $bank_invalid_csv_path );
$bank_match = Gshoping_Bank_Reconciliation::set_match( $bank_reconciliation_id, $bank_test_line, true );
gshoping_integration_assert( true === $bank_match, 'Bank ledger deposit can be matched to the statement' );
$bank_summary = Gshoping_Bank_Reconciliation::get_summary( $bank_reconciliation_id );
gshoping_integration_assert(
	$bank_summary && '125.00' === $bank_summary['book_closing_balance'] && '0.00' === $bank_summary['difference'] && 1 === $bank_summary['matched_count'],
	'Bank reconciliation calculates the matched closing balance and zero difference'
);
$bank_overlap = Gshoping_Bank_Reconciliation::create_reconciliation(
	array(
		'account_id' => $bank_test_account,
		'start_date' => '2026-12-15',
		'end_date' => '2027-01-15',
		'opening_balance' => '125.00',
		'statement_closing_balance' => '125.00',
	)
);
gshoping_integration_assert( is_wp_error( $bank_overlap ) && 'gshoping_bank_reconciliation_overlap' === $bank_overlap->get_error_code(), 'Overlapping bank statement periods are rejected' );
$bank_finalized = Gshoping_Bank_Reconciliation::finalize( $bank_reconciliation_id );
gshoping_integration_assert( true === $bank_finalized, 'Bank statement reconciliation can be finalized when balances agree' );
$bank_locked_match = Gshoping_Bank_Reconciliation::set_match( $bank_reconciliation_id, $bank_test_line, false );
gshoping_integration_assert( is_wp_error( $bank_locked_match ) && 'gshoping_bank_reconciliation_locked' === $bank_locked_match->get_error_code(), 'Finalized bank statement periods cannot be changed' );
$bank_render_original_get = $_GET;
$_GET['reconciliation_id'] = $bank_reconciliation_id;
ob_start();
Gshoping_Bank_Reconciliation::render_page();
$bank_reconciliation_html = ob_get_clean();
$_GET = $bank_render_original_get;
gshoping_integration_assert( false !== strpos( $bank_reconciliation_html, 'Bank statement reconciliation' ) && false !== strpos( $bank_reconciliation_html, 'Create statement period' ), 'Bank reconciliation admin page renders the statement form' );
gshoping_integration_assert( false !== strpos( $bank_reconciliation_html, 'Imported statement transactions' ) && false !== strpos( $bank_reconciliation_html, 'Integration bank deposit' ), 'Bank reconciliation page displays imported statement lines and their match state' );

// Render the dashboard and inventory pages with live WooCommerce products and ledger entries.
include_once ABSPATH . 'wp-admin/includes/template.php';
ob_start();
Gshoping_Admin::render_dashboard();
$dashboard_page_html = ob_get_clean();
gshoping_integration_assert(
	false !== strpos( $dashboard_page_html, 'Core operational modules are implemented' ) &&
	false !== strpos( $dashboard_page_html, 'Pre-launch checks remain' ) &&
	false === strpos( $dashboard_page_html, 'Operational modules are being developed' ),
	'Dashboard accurately separates implemented modules from outstanding pre-launch checks'
);
ob_start();
Gshoping_Admin::render_inventory_page();
$inventory_page_html = ob_get_clean();
gshoping_integration_assert( false !== strpos( $inventory_page_html, 'gshoping_record_stock_movement' ), 'Inventory admin page renders the protected stock movement form' );
gshoping_integration_assert(
	false === strpos( $inventory_page_html, '<option value="purchase">' ) &&
	false === strpos( $inventory_page_html, '<option value="purchase_return">' ) &&
	false === strpos( $inventory_page_html, '<option value="transfer_in">' ) &&
	false === strpos( $inventory_page_html, '<option value="transfer_out">' ),
	'Manual inventory form does not offer purchase, supplier-return or transfer types that require dedicated workflows'
);
gshoping_integration_assert( false !== strpos( $inventory_page_html, 'Recent stock movements' ) && false !== strpos( $inventory_page_html, 'Gshoping Integration Sample' ), 'Inventory admin page renders recent product movement history' );
gshoping_integration_assert( false !== strpos( $inventory_page_html, 'Low stock alerts' ), 'Inventory admin page renders the low-stock report' );
gshoping_integration_assert( false !== strpos( $inventory_page_html, 'Stock valuation (weighted-average cost)' ) && false !== strpos( $inventory_page_html, 'Export stock-on-hand CSV' ) && false !== strpos( $inventory_page_html, 'Export low-stock CSV' ), 'Inventory admin page renders stock valuation for authorized managers' );
gshoping_integration_assert( false !== strpos( $inventory_page_html, 'Print / Save stock-on-hand PDF' ) && false !== strpos( $inventory_page_html, 'Print / Save low-stock PDF' ), 'Inventory page provides print-friendly PDF actions for both reports' );
ob_start();
Gshoping_Suppliers::render_page();
$supplier_page_html = ob_get_clean();
gshoping_integration_assert( false !== strpos( $supplier_page_html, 'Supplier directory' ) && false !== strpos( $supplier_page_html, 'gshoping_supplier_name' ), 'Supplier admin page renders the supplier form and directory' );
ob_start();
Gshoping_Purchases::render_page();
$purchase_page_html = ob_get_clean();
gshoping_integration_assert( false !== strpos( $purchase_page_html, 'New purchase order' ) && false !== strpos( $purchase_page_html, 'gshoping_create_purchase_order' ), 'Purchase order admin page renders the protected form' );
gshoping_integration_assert( false !== strpos( $purchase_page_html, 'Recent purchase orders' ) && false !== strpos( $purchase_page_html, 'PO-' ), 'Purchase order admin page lists saved orders' );
gshoping_integration_assert( false !== strpos( $purchase_page_html, 'Export purchase report CSV' ), 'Purchase activity report provides a protected CSV export form' );

$duplicate = new WC_Product_Simple();
$duplicate->set_name( 'Gshoping Duplicate Barcode Sample' );
$duplicate->set_status( 'publish' );
$duplicate_id = $duplicate->save();
$_POST['_gshoping_barcode'] = 'INT-TEST-1001';
Gshoping_Catalogue::save_barcode( $duplicate );
gshoping_integration_assert( '' === $duplicate->get_meta( '_gshoping_barcode', true ), 'Duplicate barcode is rejected by WooCommerce product lookup' );

$imported = new WC_Product_Simple();
$imported->set_name( 'Gshoping CSV Import Sample' );
$imported->set_status( 'draft' );
$imported_id = $imported->save();
// Match the real CSV-import context: the importing user owns the new draft product.
wp_update_post(
	array(
		'ID'          => $imported_id,
		'post_author' => get_current_user_id(),
	)
);
$imported = wc_get_product( $imported_id );
gshoping_integration_assert( current_user_can( 'edit_post', $imported_id ), 'Importer can edit the newly created draft product' );
$import_data = array(
	'gshoping_barcode'    => 'INT-CSV-2001',
	'gshoping_unit'       => 'piece',
	'gshoping_cost_price' => '20.25',
);
$imported = Gshoping_Catalogue::import_csv_product( $imported, $import_data );
$imported_id = $imported->get_id();
gshoping_integration_assert( 'INT-CSV-2001' === $imported->get_meta( '_gshoping_barcode', true ), 'CSV import sets barcode on the returned product object' );
$stored_import_barcode = get_post_meta( $imported_id, '_gshoping_barcode', true );
gshoping_integration_assert( 'INT-CSV-2001' === $stored_import_barcode, 'CSV import persists barcode in WordPress post meta' );
$imported = wc_get_product( $imported_id );
gshoping_integration_assert( '20.25' === $imported->get_meta( '_gshoping_cost_price', true ), 'Privileged CSV import stores private cost price' );

// Render the actual WooCommerce catalogue input controls and verify their field names.
include_once WC_ABSPATH . 'includes/admin/wc-meta-box-functions.php';
$GLOBALS['product_object'] = $product;
ob_start();
Gshoping_Catalogue::render_barcode_field();
$barcode_field_html = ob_get_clean();
gshoping_integration_assert( false !== strpos( $barcode_field_html, 'id="_gshoping_barcode"' ), 'WooCommerce product editor renders the Gshoping barcode input' );

ob_start();
Gshoping_Catalogue::render_unit_field();
$unit_field_html = ob_get_clean();
gshoping_integration_assert( false !== strpos( $unit_field_html, 'id="_gshoping_unit"' ) && false !== strpos( $unit_field_html, 'value="kg"' ), 'WooCommerce product editor renders the saved unit selector value' );

ob_start();
Gshoping_Catalogue::render_cost_price_field();
$cost_field_html = ob_get_clean();
gshoping_integration_assert( false !== strpos( $cost_field_html, 'id="_gshoping_cost_price"' ) && false !== strpos( $cost_field_html, '75.50' ), 'WooCommerce product editor renders the private cost-price input' );

// Verify catalogue columns, barcode search SQL and product-list filters in real WordPress.
$catalogue_columns = Gshoping_Catalogue::add_catalogue_columns( array( 'name' => 'Name' ) );
gshoping_integration_assert( isset( $catalogue_columns['gshoping_barcode'], $catalogue_columns['gshoping_unit'] ), 'Product list registers barcode and unit columns' );

ob_start();
Gshoping_Catalogue::render_catalogue_column( 'gshoping_barcode', $product_id );
$barcode_column_output = ob_get_clean();
gshoping_integration_assert( false !== strpos( $barcode_column_output, 'INT-TEST-1001' ), 'Product list barcode column renders saved barcode' );

ob_start();
Gshoping_Catalogue::render_catalogue_column( 'gshoping_unit', $product_id );
$unit_column_output = ob_get_clean();
gshoping_integration_assert( false !== strpos( $unit_column_output, 'Kilogram (kg)' ), 'Product list unit column renders saved unit label' );

$brand_term = wp_insert_term( 'Gshoping Integration Brand', 'product_brand' );
gshoping_integration_assert( ! is_wp_error( $brand_term ), 'Product brand term can be created for filtering' );
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulate an admin screen for this isolated integration query.
$GLOBALS['current_screen'] = new class() {
	/**
	 * Report that the simulated screen belongs to wp-admin.
	 *
	 * @return bool
	 */
	public function in_admin() {
		return true;
	}
};
$filter_query = new WP_Query();
$filter_query->set( 'post_type', 'product' );
$filter_query->set( 'meta_query', array() );
$filter_query->set( 'tax_query', array() );
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Make the isolated query the main query for this integration assertion.
$GLOBALS['wp_the_query'] = $filter_query;
$_GET = array(
	'gshoping_unit' => 'kg',
	'product_brand' => (string) $brand_term['term_id'],
);
Gshoping_Catalogue::apply_catalogue_filters( $filter_query );
$filtered_meta = $filter_query->get( 'meta_query' );
$filtered_tax = $filter_query->get( 'tax_query' );
gshoping_integration_assert( isset( $filtered_meta[0]['key'] ) && '_gshoping_unit' === $filtered_meta[0]['key'] && 'kg' === $filtered_meta[0]['value'], 'Product list applies selected unit filter to the main query' );
gshoping_integration_assert( isset( $filtered_tax[0]['taxonomy'] ) && 'product_brand' === $filtered_tax[0]['taxonomy'] && (int) $brand_term['term_id'] === (int) $filtered_tax[0]['terms'], 'Product list applies selected brand filter to the main query' );

$filter_query->is_search = true;
$filter_query->set( 's', 'INT-TEST-1001' );
$barcode_search_sql = Gshoping_Catalogue::search_by_barcode( ' AND (' . $GLOBALS['wpdb']->posts . '.post_title LIKE \'%INT-TEST-1001%\')', $filter_query );
gshoping_integration_assert( false !== strpos( $barcode_search_sql, '_gshoping_barcode' ) && false !== strpos( $barcode_search_sql, '%INT-TEST-1001%' ), 'Product admin search SQL includes barcode metadata matches' );
unset( $GLOBALS['current_screen'], $GLOBALS['wp_the_query'], $GLOBALS['product_object'] );
$_GET = array();

// Exercise the real WooCommerce variable-product and variation cost-price workflow.
$variable_product = new WC_Product_Variable();
$variable_product->set_name( 'Gshoping Variation Integration Sample' );
$variable_product->set_status( 'publish' );
$variable_product_id = $variable_product->save();
gshoping_integration_assert( $variable_product_id > 0, 'WooCommerce variable parent product can be created' );

$variation = new WC_Product_Variation();
$variation->set_parent_id( $variable_product_id );
$variation->set_regular_price( '150.00' );
$variation_id = $variation->save();
gshoping_integration_assert( $variation_id > 0, 'WooCommerce variation can be created and attached to its parent' );

$_POST = array(
	'_gshoping_variation_cost_price' => array( 0 => '33.40' ),
	'security'                       => wp_create_nonce( 'save-variations' ),
);
Gshoping_Catalogue::save_variation_cost_price( $variation_id, 0 );
$variation = wc_get_product( $variation_id );
gshoping_integration_assert( '33.40' === $variation->get_meta( '_gshoping_cost_price', true ), 'Variation cost price saves through WooCommerce CRUD' );

$_POST['_gshoping_variation_cost_price'][0] = '-5';
Gshoping_Catalogue::save_variation_cost_price( $variation_id, 0 );
$variation = wc_get_product( $variation_id );
gshoping_integration_assert( '33.40' === $variation->get_meta( '_gshoping_cost_price', true ), 'Negative variation cost price is rejected without overwriting saved value' );

$_POST['_gshoping_variation_cost_price'][0] = '';
Gshoping_Catalogue::save_variation_cost_price( $variation_id, 0 );
$variation = wc_get_product( $variation_id );
gshoping_integration_assert( '' === $variation->get_meta( '_gshoping_cost_price', true ), 'Blank variation cost price clears saved metadata' );

$_POST = array(
	'_gshoping_variation_cost_price' => array( 0 => '44.00' ),
	'security'                       => 'invalid-nonce',
);
Gshoping_Catalogue::save_variation_cost_price( $variation_id, 0 );
$variation = wc_get_product( $variation_id );
gshoping_integration_assert( '' === $variation->get_meta( '_gshoping_cost_price', true ), 'Invalid variation nonce prevents cost-price changes' );

$exported_cost = Gshoping_Catalogue::export_cost_price( '', $product );
gshoping_integration_assert( '75.50' === $exported_cost, 'WooCommerce manager can export private cost price' );

// Exercise WooCommerce's native CSV exporter and importer as a full round trip.
$product->set_sku( 'GSHOP-ROUNDTRIP-1001' );
$product->save();
include_once WC_ABSPATH . 'includes/export/class-wc-product-csv-exporter.php';
$exporter = new WC_Product_CSV_Exporter();
$exporter->set_product_ids_to_export( array( $product_id ) );
$exporter->set_columns_to_export(
	array(
		'id',
		'type',
		'sku',
		'name',
		'regular_price',
		'gshoping_barcode',
		'gshoping_unit',
		'gshoping_cost_price',
	)
);
gshoping_integration_assert( $exporter->generate_file(), 'WooCommerce native CSV exporter generates a product file' );
$roundtrip_csv = $exporter->get_headers_row_file() . $exporter->get_file();
gshoping_integration_assert( false !== strpos( $roundtrip_csv, 'INT-TEST-1001' ) && false !== strpos( $roundtrip_csv, '75.50' ), 'Native CSV export includes barcode and manager-only cost price' );

$roundtrip_temp = wp_tempnam( 'gshoping-roundtrip' );
$roundtrip_path = $roundtrip_temp . '.csv';
rename( $roundtrip_temp, $roundtrip_path );
file_put_contents( $roundtrip_path, $roundtrip_csv );
include_once WC_ABSPATH . 'includes/import/class-wc-product-csv-importer.php';
$roundtrip_mapping = array(
	'ID'                           => 'id',
	'Type'                         => 'type',
	'SKU'                          => 'sku',
	'Name'                         => 'name',
	'Regular price'                => 'regular_price',
	'Gshoping Barcode'             => 'gshoping_barcode',
	'Gshoping Unit'                => 'gshoping_unit',
	'Gshoping Internal Cost Price' => 'gshoping_cost_price',
);
$roundtrip_importer = new WC_Product_CSV_Importer(
	$roundtrip_path,
	array(
		'mapping'         => $roundtrip_mapping,
		'parse'           => true,
		'update_existing' => true,
		'lines'           => -1,
	)
);
$roundtrip_results = $roundtrip_importer->import();
gshoping_integration_assert( 1 === count( $roundtrip_results['updated'] ) && empty( $roundtrip_results['failed'] ), 'WooCommerce native CSV importer updates the exported product without row errors' );
$product = wc_get_product( $product_id );
gshoping_integration_assert( 'INT-TEST-1001' === $product->get_meta( '_gshoping_barcode', true ), 'Native CSV round trip preserves product barcode' );
gshoping_integration_assert( 'kg' === $product->get_meta( '_gshoping_unit', true ), 'Native CSV round trip preserves product unit' );
gshoping_integration_assert( '75.50' === $product->get_meta( '_gshoping_cost_price', true ), 'Native CSV round trip preserves privileged internal cost price' );
wp_delete_file( $roundtrip_path );


gshoping_integration_assert(
	has_action( 'woocommerce_product_object_updated_props', array( 'Gshoping_WooCommerce', 'product_price_updated' ) ),
	'WooCommerce price changes are connected to the Gshoping audit trail'
);
do_action( 'woocommerce_product_object_updated_props', wc_get_product( $product_id ), array( 'regular_price', 'sale_price', 'description' ) );
$price_audit = $wpdb->get_row(
	$wpdb->prepare(
		"SELECT * FROM {$wpdb->prefix}gshoping_audit_logs WHERE action = %s AND object_type = %s AND object_id = %d ORDER BY id DESC LIMIT 1",
		'woocommerce_product_price_changed',
		'product',
		$product_id
	)
);
$price_audit_details = $price_audit ? json_decode( $price_audit->details, true ) : array();
gshoping_integration_assert(
	$price_audit && array( 'regular_price', 'sale_price' ) === $price_audit_details['changed_fields'],
	'Product price audit records only changed price-field names, not price values'
);
$price_audit_count_before_non_price_edit = (int) $wpdb->get_var(
	$wpdb->prepare(
		"SELECT COUNT(*) FROM {$wpdb->prefix}gshoping_audit_logs WHERE action = %s AND object_type = %s AND object_id = %d",
		'woocommerce_product_price_changed',
		'product',
		$product_id
	)
);
do_action( 'woocommerce_product_object_updated_props', wc_get_product( $product_id ), array( 'description', 'short_description' ) );
$price_audit_count = (int) $wpdb->get_var(
	$wpdb->prepare(
		"SELECT COUNT(*) FROM {$wpdb->prefix}gshoping_audit_logs WHERE action = %s AND object_type = %s AND object_id = %d",
		'woocommerce_product_price_changed',
		'product',
		$product_id
	)
);
gshoping_integration_assert( $price_audit_count_before_non_price_edit === $price_audit_count, 'Non-price product edits do not create price-change audit events' );

$role_test_user_id = wp_insert_user(
	array(
		'user_login' => 'gshoping-role-audit-' . wp_generate_password( 8, false ),
		'user_pass'  => wp_generate_password( 24 ),
		'user_email' => 'gshoping-role-audit-' . wp_generate_password( 8, false ) . '@example.test',
		'role'       => 'subscriber',
	)
);
gshoping_integration_assert( ! is_wp_error( $role_test_user_id ), 'Integration fixture creates a temporary user for role-audit testing' );
if ( ! is_wp_error( $role_test_user_id ) ) {
	$role_test_user = new WP_User( $role_test_user_id );
	$role_test_user->set_role( 'author' );
	$role_audit = $wpdb->get_row(
		$wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}gshoping_audit_logs WHERE action = %s AND object_type = %s AND object_id = %d ORDER BY id DESC LIMIT 1",
			'wordpress_user_role_changed',
			'user',
			$role_test_user_id
		)
	);
	$role_audit_details = $role_audit ? json_decode( $role_audit->details, true ) : array();
	gshoping_integration_assert(
		$role_audit && 'author' === $role_audit_details['new_role'] && in_array( 'subscriber', $role_audit_details['old_roles'], true ),
		'WordPress role changes record previous and new roles without storing user contact details'
	);
	require_once ABSPATH . 'wp-admin/includes/user.php';
	wp_delete_user( $role_test_user_id );
}


$audit_id = Gshoping_Audit::record( 'integration_test', 'product', $product_id, array( 'source' => 'wp-env' ) );
gshoping_integration_assert( $audit_id > 0, 'Audit event writes to the real WordPress database' );

update_option( 'WPLANG', 'ne_NP' );
$nepali = Gshoping_Catalogue::translate_nepali_catalogue_labels( 'बारकोड', 'Barcode', 'gshoping' );
gshoping_integration_assert( 'बारकोड' === $nepali, 'Nepali catalogue translation function returns Nepali label' );

// POS checkout is blocked until a cashier opens a register.
$pos_without_session = Gshoping_POS::checkout(
	array(
		array(
			'product_id' => $product_id,
			'quantity'   => '0.10',
		),
	),
	'cash',
	'100.00'
);
gshoping_integration_assert( is_wp_error( $pos_without_session ) && 'gshoping_pos_session_required' === $pos_without_session->get_error_code(), 'POS checkout requires an open register session' );

// Open a cashier register before POS sales and verify duplicate sessions are blocked.
$pos_session_id = Gshoping_POS::open_register_session( '100.00' );
gshoping_integration_assert( is_int( $pos_session_id ) && $pos_session_id > 0, 'Cashier can open a register session with an opening float' );
$pos_session = Gshoping_POS::get_active_session();
gshoping_integration_assert( $pos_session && (int) $pos_session->id === $pos_session_id && 'open' === $pos_session->status, 'New register session is active for its cashier' );
$duplicate_pos_session = Gshoping_POS::open_register_session( '50.00' );
gshoping_integration_assert( is_wp_error( $duplicate_pos_session ) && 'gshoping_pos_session_already_open' === $duplicate_pos_session->get_error_code(), 'Cashier cannot open a second register while one is already open' );

// Park and resume a cart within the current register session.
$parked_sale_id = Gshoping_POS::park_sale(
	array(
		array(
			'product_id'   => $product_id,
			'variation_id' => 0,
			'quantity'     => '0.25',
		),
	),
	'percent',
	'5.00',
	'Integration parked cart'
);
gshoping_integration_assert( is_int( $parked_sale_id ) && $parked_sale_id > 0, 'Cashier can park a valid cart in the open session' );
$close_with_parked = Gshoping_POS::close_register_session( '100.00' );
gshoping_integration_assert( is_wp_error( $close_with_parked ) && 'gshoping_pos_parked_sales_pending' === $close_with_parked->get_error_code(), 'Register cannot close while parked sales remain unresolved' );
$parked_sales = Gshoping_POS::get_parked_sales();
gshoping_integration_assert( 1 === count( $parked_sales ) && (int) $parked_sales[0]['id'] === $parked_sale_id, 'Parked sale appears only in the owning cashier session list' );
$resumed_sale = Gshoping_POS::resume_parked_sale( $parked_sale_id );
gshoping_integration_assert( is_array( $resumed_sale ) && 'Integration parked cart' === $resumed_sale['label'] && '5.00' === $resumed_sale['discount_value'], 'Cashier can resume the saved cart and discount settings' );
$parked_replay = Gshoping_POS::resume_parked_sale( $parked_sale_id );
gshoping_integration_assert( is_wp_error( $parked_replay ) && 'gshoping_pos_parked_missing' === $parked_replay->get_error_code(), 'A parked sale cannot be resumed twice' );

// Capture the sales report before a POS order to prove that POS is counted once.
$sales_report_before_pos = Gshoping_Accounting::get_sales_report( current_time( 'Y-m-d' ), current_time( 'Y-m-d' ), 'day' );
$income_statement_before_pos = Gshoping_Accounting::get_income_statement( current_time( 'Y-m-d' ), current_time( 'Y-m-d' ) );
// Verify POS checkout creates a WooCommerce order, records payment and deducts stock once.
$pos_stock_before_checkout = Gshoping_Inventory::get_stock_balance( $main_branch_id, $product_id );
$pos_checkout = Gshoping_POS::checkout(
	array(
		array(
			'product_id' => $product_id,
			'quantity'   => '0.50',
		),
	),
	'cash',
	'1000.00'
);
gshoping_integration_assert( is_array( $pos_checkout ) && ! empty( $pos_checkout['order_id'] ), 'POS checkout creates a WooCommerce order' );
$pos_order = wc_get_order( (int) $pos_checkout['order_id'] );
$pos_stock_after_checkout = Gshoping_Inventory::get_stock_balance( $main_branch_id, $product_id );
$pos_sale_movement_count = (int) $wpdb->get_var(
	$wpdb->prepare(
		'SELECT COUNT(*) FROM %i WHERE reference_type = %s AND reference_id = %d AND movement_type = %s',
		$wpdb->prefix . 'gshoping_stock_movements',
		'pos_order',
		(int) $pos_checkout['order_id'],
		'sale'
	)
);
$income_statement_after_pos = Gshoping_Accounting::get_income_statement( current_time( 'Y-m-d' ), current_time( 'Y-m-d' ) );
gshoping_integration_assert( $pos_order instanceof WC_Order && 'processing' === $pos_order->get_status(), 'POS checkout finalizes the order as processing' );
gshoping_integration_assert( $pos_order && 'cash' === $pos_order->get_meta( '_gshoping_pos_payment_method', true ), 'POS checkout records the payment method' );
gshoping_integration_assert( $pos_order && 'yes' === $pos_order->get_meta( '_gshoping_pos_stock_recorded', true ), 'POS order prevents duplicate stock-ledger deduction' );
$sales_report_after_pos = Gshoping_Accounting::get_sales_report( current_time( 'Y-m-d' ), current_time( 'Y-m-d' ), 'day' );
$sales_report_invalid = Gshoping_Accounting::get_sales_report( '2026-02-30', '2026-03-01', 'day' );
gshoping_integration_assert( is_wp_error( $sales_report_invalid ) && 'gshoping_sales_report_date_invalid' === $sales_report_invalid->get_error_code(), 'Sales report rejects impossible calendar dates' );
gshoping_integration_assert(
	is_array( $sales_report_before_pos ) && is_array( $sales_report_after_pos ) &&
	$sales_report_after_pos['totals']['order_count'] === $sales_report_before_pos['totals']['order_count'] + 1 &&
	isset( $sales_report_after_pos['payments']['cash'] ),
	'Sales report includes a POS WooCommerce order once and breaks out its cash tender'
);
$sales_report_monthly = Gshoping_Accounting::get_sales_report( current_time( 'Y-01-01' ), current_time( 'Y-m-d' ), 'month' );
gshoping_integration_assert( is_array( $sales_report_monthly ) && 'month' === $sales_report_monthly['group_by'], 'Sales report supports monthly aggregation' );
$performance_invalid = Gshoping_Accounting::get_product_performance_report( '2026-02-30', '2026-03-01' );
gshoping_integration_assert( is_wp_error( $performance_invalid ) && 'gshoping_performance_report_date_invalid' === $performance_invalid->get_error_code(), 'Performance report rejects impossible calendar dates' );
$performance_report = Gshoping_Accounting::get_product_performance_report( current_time( 'Y-m-d' ), current_time( 'Y-m-d' ) );
$performance_product_ids = is_array( $performance_report ) ? array_column( $performance_report['products'], 'product_id' ) : array();
$performance_staff_ids = is_array( $performance_report ) ? array_column( $performance_report['staff'], 'staff_id' ) : array();
gshoping_integration_assert( is_array( $performance_report ) && in_array( $product_id, $performance_product_ids, true ), 'Performance report includes POS product line items' );
gshoping_integration_assert( is_array( $performance_report ) && in_array( get_current_user_id(), $performance_staff_ids, true ), 'Performance report attributes POS sales to the register cashier' );

$performance_before_refund = Gshoping_Accounting::get_product_performance_report( current_time( 'Y-m-d' ), current_time( 'Y-m-d' ) );
$performance_refund_order = wc_create_order();
$performance_refund_order->add_product( wc_get_product( $product_id ), 1 );
$performance_refund_order->calculate_totals( false );
$performance_refund_order->set_status( 'processing' );
$performance_refund_order->save();
$performance_refund_line_items = $performance_refund_order->get_items( 'line_item' );
$performance_refund_line_id = (int) key( $performance_refund_line_items );
$performance_refund_line = reset( $performance_refund_line_items );
$performance_refund_net = round( (float) $performance_refund_line->get_total() * 0.25, 2 );
$performance_refund = wc_create_refund(
	array(
		'amount'         => $performance_refund_net,
		'reason'         => 'Performance report integration test',
		'order_id'       => $performance_refund_order->get_id(),
		'line_items'     => array(
			$performance_refund_line_id => array(
				'qty'          => 0.25,
				'refund_total' => $performance_refund_net,
				'refund_tax'   => array(),
			),
		),
		'restock_items'  => false,
		'refund_payment' => false,
	)
);
$performance_after_refund = Gshoping_Accounting::get_product_performance_report( current_time( 'Y-m-d' ), current_time( 'Y-m-d' ) );
$performance_find_product = static function ( $report, $id ) {
	foreach ( $report['products'] as $row ) {
		if ( (int) $row['product_id'] === (int) $id ) {
			return $row;
		}
	}
	return null;
};
$performance_before_product = is_array( $performance_before_refund ) ? $performance_find_product( $performance_before_refund, $product_id ) : null;
$performance_after_product = is_array( $performance_after_refund ) ? $performance_find_product( $performance_after_refund, $product_id ) : null;
$performance_find_staff = static function ( $report, $staff_id ) {
	foreach ( $report['staff'] as $row ) {
		if ( (int) $row['staff_id'] === (int) $staff_id ) {
			return $row;
		}
	}
	return null;
};
$performance_before_unassigned = is_array( $performance_before_refund ) ? $performance_find_staff( $performance_before_refund, 0 ) : null;
$performance_after_unassigned = is_array( $performance_after_refund ) ? $performance_find_staff( $performance_after_refund, 0 ) : null;
$performance_before_category_total = is_array( $performance_before_refund ) ? array_sum( array_column( $performance_before_refund['categories'], 'net_sales' ) ) : 0;
$performance_after_category_total = is_array( $performance_after_refund ) ? array_sum( array_column( $performance_after_refund['categories'], 'net_sales' ) ) : 0;
gshoping_integration_assert( ! is_wp_error( $performance_refund ), 'WooCommerce creates the partial refund fixture' );
gshoping_integration_assert(
	! is_wp_error( $performance_refund ) && 1 === count( $performance_refund->get_items( 'line_item' ) ),
	'Partial refund fixture contains its refunded product line'
);
$performance_refund_items = ! is_wp_error( $performance_refund ) ? $performance_refund->get_items( 'line_item' ) : array();
$performance_actual_refund_item = ! empty( $performance_refund_items ) ? reset( $performance_refund_items ) : false;
$performance_expected_quantity = (float) $performance_before_product['quantity'] + 0.75;
$performance_actual_refund_net = $performance_actual_refund_item ? abs( (float) $performance_actual_refund_item->get_total() ) : 0;
$performance_expected_net = (float) $performance_before_product['net_sales'] + (float) $performance_refund_line->get_total() - $performance_actual_refund_net;
gshoping_integration_assert(
	$performance_before_product && $performance_after_product &&
	abs( (float) $performance_after_product['quantity'] - $performance_expected_quantity ) < 0.00001,
	'Performance report deducts partial refund quantity from product results'
);
gshoping_integration_assert(
	$performance_before_product && $performance_after_product &&
	abs( (float) $performance_after_product['net_sales'] - $performance_expected_net ) < 0.011,
	'Performance report deducts partial refund net sales from product results'
);
$performance_expected_staff_net = $performance_before_unassigned
	? (float) $performance_before_unassigned['net_sales'] + (float) $performance_refund_line->get_total() - $performance_actual_refund_net
	: (float) $performance_refund_line->get_total() - $performance_actual_refund_net;
$performance_expected_staff_quantity = $performance_before_unassigned
	? (float) $performance_before_unassigned['quantity'] + 0.75
	: 0.75;
gshoping_integration_assert(
	$performance_after_unassigned &&
	abs( (float) $performance_after_unassigned['quantity'] - $performance_expected_staff_quantity ) < 0.00001 &&
	abs( (float) $performance_after_unassigned['net_sales'] - $performance_expected_staff_net ) < 0.011,
	'Performance report deducts partial refund quantity and net sales from unassigned staff results'
);
$performance_expected_category_total = $performance_before_category_total + (float) $performance_refund_line->get_total() - $performance_actual_refund_net;
gshoping_integration_assert(
	is_array( $performance_after_refund ) &&
	abs( $performance_after_category_total - $performance_expected_category_total ) < 0.011,
	'Performance report deducts partial refund net sales from category results without double-counting categories'
);
$performance_refund_order->delete( true );



$pos_journal_id = absint( $pos_order ? $pos_order->get_meta( '_gshoping_accounting_journal_id', true ) : 0 );
gshoping_integration_assert( $pos_journal_id > 0 && $pos_checkout['accounting_journal_id'] === $pos_journal_id && empty( $pos_checkout['accounting_warning'] ), 'Successful POS checkout automatically posts its accounting journal' );
$pos_journal = Gshoping_Accounting::get_entry( $pos_journal_id );
$pos_income_cents = 0;
$pos_cogs_cents = 0;
foreach ( $pos_journal ? $pos_journal->lines : array() as $pos_journal_line ) {
	$pos_account = Gshoping_Accounting::get_account( (int) $pos_journal_line->account_id );
	if ( $pos_account && 'income' === $pos_account->account_type ) {
		$pos_income_cents += (int) round( ( (float) $pos_journal_line->credit - (float) $pos_journal_line->debit ) * 100 );
	}
	if ( $pos_account && '5000' === $pos_account->account_code ) {
		$pos_cogs_cents += (int) round( ( (float) $pos_journal_line->debit - (float) $pos_journal_line->credit ) * 100 );
	}
}
gshoping_integration_assert(
	is_array( $income_statement_before_pos ) && is_array( $income_statement_after_pos ) &&
	abs( (int) round( ( (float) $income_statement_after_pos['income_total'] - (float) $income_statement_before_pos['income_total'] ) * 100 ) - $pos_income_cents ) < 1 &&
	abs( (int) round( ( (float) $income_statement_after_pos['cogs_total'] - (float) $income_statement_before_pos['cogs_total'] ) * 100 ) - $pos_cogs_cents ) < 1,
	'Profit and loss includes posted POS revenue and weighted-average COGS exactly once'
);
gshoping_integration_assert(
	$income_statement_after_pos && abs( (float) $income_statement_after_pos['gross_profit'] - ( (float) $income_statement_after_pos['income_total'] - (float) $income_statement_after_pos['cogs_total'] ) ) < 0.001 &&
	abs( (float) $income_statement_after_pos['net_income'] - ( (float) $income_statement_after_pos['gross_profit'] - (float) $income_statement_after_pos['operating_expense_total'] ) ) < 0.001,
	'Profit and loss separates gross profit, operating expenses and net income'
);

$pos_sale_cost = $wpdb->get_row(
	$wpdb->prepare(
		'SELECT unit_cost, total_cost, cost_status FROM %i WHERE reference_type = %s AND reference_id = %d AND movement_type = %s',
		$wpdb->prefix . 'gshoping_stock_movements',
		'pos_order',
		$pos_order->get_id(),
		'sale'
	)
);
gshoping_integration_assert( $pos_sale_cost && 'known' === $pos_sale_cost->cost_status && (float) $pos_sale_cost->total_cost > 0, 'POS sale movement snapshots known moving-average inventory cost' );
$pos_journal_codes = array_map(
	static function ( $journal_line ) {
		return $journal_line->account_code;
	},
	$pos_journal ? $pos_journal->lines : array()
);
gshoping_integration_assert( in_array( '5000', $pos_journal_codes, true ) && in_array( '1200', $pos_journal_codes, true ), 'POS accounting journal posts cost of goods sold and inventory release' );
gshoping_integration_assert(
	$pos_journal && 'pos_sale' === $pos_journal->source_type && (int) $pos_order->get_id() === (int) $pos_journal->source_id,
	'POS accounting journal is linked to its source order'
);
gshoping_integration_assert(
	$pos_journal && 'posted' === $pos_journal->status && $pos_journal->total_debit === $pos_journal->total_credit && 4 === count( $pos_journal->lines ),
	'Cash POS journal balances cash, sales revenue, COGS and inventory'
);
$pos_journal_replay = Gshoping_Accounting::post_pos_sale( $pos_order->get_id() );
gshoping_integration_assert( $pos_journal_id === $pos_journal_replay, 'Repeating POS accounting posting returns the same journal without duplicates' );
gshoping_integration_assert( $pos_order && (int) $pos_session_id === (int) $pos_order->get_meta( '_gshoping_pos_register_session_id', true ), 'POS sale is linked to the active cashier register session' );
gshoping_integration_assert(
	abs( ( $pos_stock_before_checkout - 0.50 ) - $pos_stock_after_checkout ) < 0.00001 &&
	1 === $pos_sale_movement_count,
	'POS checkout deducts shared stock exactly once before unrelated stock fixtures run'
);
gshoping_integration_assert( abs( (float) $pos_checkout['change'] - ( 1000.00 - (float) $pos_checkout['total'] ) ) < 0.00001, 'POS cash checkout calculates change from the final total' );
gshoping_integration_assert( false !== strpos( $pos_checkout['receipt_url'], 'gshoping_pos_print_receipt' ), 'POS checkout returns a nonce-protected printable receipt URL' );
$pos_idempotent_payload = array(
	array(
		'product_id' => $product_id,
		'quantity' => '0.10',
	),
);
$pos_idempotent_before = Gshoping_Inventory::get_stock_balance( $main_branch_id, $product_id );
$pos_idempotent_sale = Gshoping_POS::checkout( $pos_idempotent_payload, 'cash', '1000.00', 'none', '', array(), 'integration-pos-checkout-idempotent-001' );
$pos_idempotent_replay = Gshoping_POS::checkout( $pos_idempotent_payload, 'cash', '1000.00', 'none', '', array(), 'integration-pos-checkout-idempotent-001' );
$pos_idempotent_after = Gshoping_Inventory::get_stock_balance( $main_branch_id, $product_id );
gshoping_integration_assert(
	is_array( $pos_idempotent_sale ) && is_array( $pos_idempotent_replay ) && (int) $pos_idempotent_sale['order_id'] === (int) $pos_idempotent_replay['order_id'],
	'POS checkout retry returns the original WooCommerce order'
);
gshoping_integration_assert(
	abs( ( $pos_idempotent_before - 0.10 ) - $pos_idempotent_after ) < 0.00001,
	'POS checkout retry does not deduct shared stock twice'
);
$pos_idempotent_order = is_array( $pos_idempotent_sale ) ? wc_get_order( (int) $pos_idempotent_sale['order_id'] ) : false;
$pos_idempotent_conflict = Gshoping_POS::checkout(
	array(
		array(
			'product_id' => $product_id,
			'quantity' => '0.20',
		),
	),
	'cash',
	'1000.00',
	'none',
	'',
	array(),
	'integration-pos-checkout-idempotent-001'
);
gshoping_integration_assert(
	is_wp_error( $pos_idempotent_conflict ) && 'gshoping_pos_checkout_key_conflict' === $pos_idempotent_conflict->get_error_code(),
	'POS checkout rejects a reused request key with different sale details'
);
$wpdb->update(
	$wpdb->prefix . 'gshoping_pos_sale_requests',
	array(
		'status'      => 'processing',
		'result_json' => '',
	),
	array( 'request_key' => 'integration-pos-checkout-idempotent-001' ),
	array( '%s', '%s' ),
	array( '%s' )
);
$pos_idempotent_recovery = Gshoping_POS::checkout(
	array(
		array(
			'product_id' => $product_id,
			'quantity'   => '0.10',
		),
	),
	'cash',
	'1000.00',
	'none',
	'',
	array(),
	'integration-pos-checkout-idempotent-001'
);
$pos_idempotent_stock_movements = (int) $wpdb->get_var(
	$wpdb->prepare(
		'SELECT COUNT(*) FROM %i WHERE reference_type = %s AND reference_id = %d AND movement_type = %s',
		$wpdb->prefix . 'gshoping_stock_movements',
		'pos_order',
		(int) $pos_idempotent_sale['order_id'],
		'sale'
	)
);
$pos_idempotent_batch_count = (int) $wpdb->get_var(
	$wpdb->prepare(
		'SELECT COUNT(*) FROM %i WHERE batch_key = %s',
		$wpdb->prefix . 'gshoping_stock_batches',
		'pos-order-' . (int) $pos_idempotent_sale['order_id']
	)
);
gshoping_integration_assert(
	is_array( $pos_idempotent_recovery ) && (int) $pos_idempotent_recovery['order_id'] === (int) $pos_idempotent_sale['order_id'],
	'POS checkout recovers a completed WooCommerce sale when request completion data was not saved'
);
gshoping_integration_assert(
	1 === $pos_idempotent_stock_movements && 1 === $pos_idempotent_batch_count,
	'POS recovery confirms one committed stock batch and does not duplicate stock movements'
);
gshoping_integration_assert(
	(int) $pos_idempotent_recovery['accounting_journal_id'] === (int) $pos_idempotent_order->get_meta( '_gshoping_accounting_journal_id', true ),
	'POS recovery returns the existing idempotent accounting journal'
);

$recovered_request_key = 'integration-pos-recovered-replay-001';
$recovered_request_items = array(
	array(
		'product_id' => $recovery_product_id,
		'quantity'   => '2',
	),
);
$recovered_request_payload = array(
	'items'          => $recovered_request_items,
	'payment_method' => 'cash',
	'cash_received'  => wc_format_decimal( '1000.00', 2 ),
	'discount_type'  => 'none',
	'discount_value'  => wc_format_decimal( '', 2 ),
	'split_payments' => array(),
);
$recovered_request_hash = hash( 'sha256', wp_json_encode( $recovered_request_payload ) );
$recovery_order->update_meta_data( '_gshoping_pos_checkout_request_key', $recovered_request_key );
$recovery_order->update_meta_data( '_gshoping_pos_checkout_payload_hash', $recovered_request_hash );
$recovery_order->save();
$wpdb->insert(
	$wpdb->prefix . 'gshoping_pos_sale_requests',
	array(
		'request_key'  => $recovered_request_key,
		'user_id'      => get_current_user_id(),
		'payload_hash' => $recovered_request_hash,
		'status'       => 'processing',
		'order_id'     => 0,
		'result_json'  => '',
		'created_at'   => current_time( 'mysql', true ),
		'updated_at'   => current_time( 'mysql', true ),
	),
	array( '%s', '%d', '%s', '%s', '%d', '%s', '%s', '%s' )
);
$recovered_stock_before_retry = Gshoping_Inventory::get_stock_balance( $main_branch_id, $recovery_product_id );
$recovered_retry_result = Gshoping_POS::checkout( $recovered_request_items, 'cash', '1000.00', 'none', '', array(), $recovered_request_key );
$recovered_request_status = $wpdb->get_var(
	$wpdb->prepare(
		'SELECT status FROM %i WHERE request_key = %s',
		$wpdb->prefix . 'gshoping_pos_sale_requests',
		$recovered_request_key
	)
);
$recovery_order_after_retry = wc_get_order( $recovery_order->get_id() );
gshoping_integration_assert(
	is_wp_error( $recovered_retry_result ) &&
	'gshoping_pos_checkout_stock_recovery_review' === $recovered_retry_result->get_error_code() &&
	'recovery_review' === $recovered_request_status &&
	$recovery_order_after_retry && 'pending' === $recovery_order_after_retry->get_status(),
	'POS retry never finalizes an order whose stock was already restored'
);
gshoping_integration_assert(
	abs( $recovered_stock_before_retry - Gshoping_Inventory::get_stock_balance( $main_branch_id, $recovery_product_id ) ) < 0.00001,
	'POS recovery-review retry does not deduct or restore stock a second time'
);

$pos_receipt_html = Gshoping_POS::get_receipt_html( $pos_order );
gshoping_integration_assert( false !== strpos( $pos_receipt_html, 'SALES RECEIPT' ), 'POS receipt contains a clear sales receipt heading' );
gshoping_integration_assert( false !== strpos( $pos_receipt_html, esc_html( $product->get_name() ) ), 'POS receipt lists the purchased product' );
gshoping_integration_assert( false !== strpos( $pos_receipt_html, 'Not an IRD/CBMS tax invoice' ), 'POS receipt does not falsely claim IRD tax-invoice status' );
gshoping_integration_assert( false !== strpos( $pos_receipt_html, 'window.print()' ) && false !== strpos( $pos_receipt_html, '80mm' ), 'POS receipt supports browser printing on 80mm thermal paper' );
gshoping_integration_assert( false !== strpos( $pos_receipt_html, 'Cash received' ) && false !== strpos( $pos_receipt_html, 'Change' ), 'POS cash receipt includes received cash and change' );
// Verify manager-authorized fixed discounts are stored as a non-taxable order fee.
$pos_discount_sale = Gshoping_POS::checkout(
	array(
		array(
			'product_id' => $product_id,
			'quantity'   => '0.10',
		),
	),
	'cash',
	'1000.00',
	'fixed',
	'5.00'
);
gshoping_integration_assert( is_array( $pos_discount_sale ) && '5.00' === $pos_discount_sale['discount'], 'POS applies and reports a fixed manager discount' );
$pos_discount_order = wc_get_order( (int) $pos_discount_sale['order_id'] );
gshoping_integration_assert( $pos_discount_order && '5.00' === $pos_discount_order->get_meta( '_gshoping_pos_discount_amount', true ), 'POS persists discount amount on the WooCommerce order' );
$pos_discount_receipt = Gshoping_POS::get_receipt_html( $pos_discount_order );
gshoping_integration_assert( false !== strpos( $pos_discount_receipt, 'Discount' ), 'POS receipt displays the applied discount' );
$pos_discount_order->delete( true );

$pos_discount_too_large = Gshoping_POS::checkout(
	array(
		array(
			'product_id' => $product_id,
			'quantity'   => '0.10',
		),
	),
	'cash',
	'1000.00',
	'fixed',
	'999999.00'
);
gshoping_integration_assert( is_wp_error( $pos_discount_too_large ) && 'gshoping_pos_discount_too_large' === $pos_discount_too_large->get_error_code(), 'POS rejects discounts above the items subtotal' );

// Calculate the expected total with WooCommerce itself, then verify split tenders reconcile exactly.
$pos_preview_order = wc_create_order();
$pos_preview_order->add_product( wc_get_product( $product_id ), 0.50 );
$pos_preview_order->calculate_taxes();
$pos_preview_order->calculate_totals( false );
$pos_split_total = (float) $pos_preview_order->get_total();
$pos_preview_order->delete( true );
$pos_split_sale = Gshoping_POS::checkout(
	array(
		array(
			'product_id' => $product_id,
			'quantity'   => '0.50',
		),
	),
	'split',
	'1000.00',
	'none',
	'',
	array(
		array(
			'method' => 'cash',
			'amount' => wc_format_decimal( $pos_split_total / 2, 2 ),
		),
		array(
			'method' => 'card',
			'amount' => wc_format_decimal( $pos_split_total - round( $pos_split_total / 2, 2 ), 2 ),
		),
	)
);
gshoping_integration_assert( is_array( $pos_split_sale ) && 'split' === $pos_split_sale['payment_method'], 'POS accepts a valid split payment' );
$pos_split_order = wc_get_order( (int) $pos_split_sale['order_id'] );
$pos_saved_tenders = $pos_split_order ? $pos_split_order->get_meta( '_gshoping_pos_tenders', true ) : array();
gshoping_integration_assert( is_array( $pos_saved_tenders ) && 2 === count( $pos_saved_tenders ), 'POS persists both split tender records on the WooCommerce order' );

$pos_split_journal_id = absint( $pos_split_order ? $pos_split_order->get_meta( '_gshoping_accounting_journal_id', true ) : 0 );
$pos_split_journal = $pos_split_journal_id ? Gshoping_Accounting::get_entry( $pos_split_journal_id ) : null;
gshoping_integration_assert(
	$pos_split_journal && 5 === count( $pos_split_journal->lines ) && $pos_split_journal->total_debit === $pos_split_journal->total_credit,
	'POS split cash and card tenders post two debit lines against one sales credit'
);
$split_payment_accounts = array_map(
	function ( $journal_line ) {
		return $journal_line->account_code;
	},
	$pos_split_journal ? $pos_split_journal->lines : array()
);
gshoping_integration_assert( in_array( '1000', $split_payment_accounts, true ) && in_array( '1020', $split_payment_accounts, true ), 'POS split payment journals use cash and card-clearing accounts' );
$pos_split_receipt = Gshoping_POS::get_receipt_html( $pos_split_order );
gshoping_integration_assert( false !== strpos( $pos_split_receipt, 'Cash' ) && false !== strpos( $pos_split_receipt, 'Card' ), 'POS receipt displays each split payment method' );
gshoping_integration_assert( abs( (float) $pos_split_sale['change'] - ( 1000.00 - (float) $pos_saved_tenders[0]['amount'] ) ) < 0.00001, 'POS calculates change only from the cash split portion' );
// Keep the POS order because its immutable journal references the source order.

$pos_split_mismatch = Gshoping_POS::checkout(
	array(
		array(
			'product_id' => $product_id,
			'quantity'   => '0.10',
		),
	),
	'split',
	'',
	'none',
	'',
	array(
		array(
			'method' => 'cash',
			'amount' => '1.00',
		),
		array(
			'method' => 'card',
			'amount' => '1.00',
		),
	)
);
gshoping_integration_assert( is_wp_error( $pos_split_mismatch ) && 'gshoping_pos_split_mismatch' === $pos_split_mismatch->get_error_code(), 'POS rejects split tenders that do not equal the sale total' );

$pos_cash_short = Gshoping_POS::checkout(
	array(
		array(
			'product_id' => $product_id,
			'quantity'   => '0.50',
		),
	),
	'cash',
	'1.00'
);
gshoping_integration_assert( is_wp_error( $pos_cash_short ) && 'gshoping_pos_cash_short' === $pos_cash_short->get_error_code(), 'POS checkout rejects insufficient cash' );
$pos_oversell = Gshoping_POS::checkout(
	array(
		array(
			'product_id' => $product_id,
			'quantity'   => '99999',
		),
	),
	'card',
	''
);
gshoping_integration_assert( is_wp_error( $pos_oversell ) && 'gshoping_insufficient_stock' === $pos_oversell->get_error_code(), 'POS checkout rejects overselling' );


$pos_return_item_ids = array_keys( $pos_order->get_items( 'line_item' ) );
$pos_return_item_id = (int) reset( $pos_return_item_ids );
$pos_return_order_item = $pos_order->get_item( $pos_return_item_id );
gshoping_integration_assert( $pos_return_order_item && abs( 0.50 - (float) $pos_return_order_item->get_quantity() ) < 0.000001, 'POS WooCommerce order preserves fractional sold quantity for returns (actual: ' . ( $pos_return_order_item ? $pos_return_order_item->get_quantity() : 'missing item' ) . ')' );
$pos_stock_before_return = Gshoping_Inventory::get_stock_balance( $main_branch_id, $product_id );
$pos_return = Gshoping_POS_Returns::record_return(
	(int) $pos_order->get_id(),
	array(
		array(
			'order_item_id' => $pos_return_item_id,
			'quantity' => '0.20',
		),
	),
	'store_credit',
	'integration-pos-return-001'
);
gshoping_integration_assert( is_array( $pos_return ) && preg_match( '/^PCN-[0-9]{8}$/', $pos_return['credit_note_number'] ), 'POS partial return creates a numbered credit note: ' . ( is_wp_error( $pos_return ) ? $pos_return->get_error_code() . ' - ' . $pos_return->get_error_message() : wp_json_encode( $pos_return ) ) );
gshoping_integration_assert( abs( ( $pos_stock_before_return + 0.20 ) - Gshoping_Inventory::get_stock_balance( $main_branch_id, $product_id ) ) < 0.00001, 'POS return restores the exact returned quantity to the shared stock ledger' );
$pos_return_row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $wpdb->prefix . 'gshoping_pos_returns', $pos_return['return_id'] ) );
gshoping_integration_assert( $pos_return_row && 'store_credit' === $pos_return_row->refund_method && (float) $pos_return_row->amount > 0, 'POS return persists store-credit amount and method' );

gshoping_integration_assert(
	$pos_return_row && (int) $pos_return_row->journal_entry_id === (int) $pos_return['journal_entry_id'] && empty( $pos_return['accounting_warning'] ),
	'POS store-credit return automatically posts its accounting journal'
);
$pos_return_journal = Gshoping_Accounting::get_entry( (int) $pos_return['journal_entry_id'] );
gshoping_integration_assert(
	$pos_return_journal && 'pos_return' === $pos_return_journal->source_type && (int) $pos_return['return_id'] === (int) $pos_return_journal->source_id && $pos_return_journal->total_debit === $pos_return_journal->total_credit,
	'POS return journal is balanced and linked to its credit-note record'
);
$pos_return_credit_codes = array_map(
	function ( $journal_line ) {
		return $journal_line->account_code;
	},
	$pos_return_journal ? $pos_return_journal->lines : array()
);
gshoping_integration_assert( in_array( '4100', $pos_return_credit_codes, true ) && in_array( '2200', $pos_return_credit_codes, true ), 'Store-credit return debits sales returns and credits customer credit notes payable' );
$pos_return_journal_replay = Gshoping_Accounting::post_pos_return( (int) $pos_return['return_id'] );
gshoping_integration_assert( (int) $pos_return['journal_entry_id'] === $pos_return_journal_replay, 'Repeating POS return posting does not duplicate its journal' );
$pos_return_movement = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE reference_type = %s AND reference_id = %d AND movement_type = %s', $wpdb->prefix . 'gshoping_stock_movements', 'pos_return', $pos_order->get_id(), 'sale_return' ) );
gshoping_integration_assert( 1 === $pos_return_movement, 'POS return writes one immutable sale-return stock movement' );
$pos_cash_return = Gshoping_POS_Returns::record_return(
	(int) $pos_order->get_id(),
	array(
		array(
			'order_item_id' => $pos_return_item_id,
			'quantity' => '0.10',
		),
	),
	'cash',
	'integration-pos-return-cash-001'
);
gshoping_integration_assert(
	is_array( $pos_cash_return ) && ! empty( $pos_cash_return['journal_entry_id'] ) && empty( $pos_cash_return['accounting_warning'] ),
	'POS cash return automatically posts the manual cash-payout journal'
);
$pos_cash_return_journal = Gshoping_Accounting::get_entry( (int) $pos_cash_return['journal_entry_id'] );
$cash_return_codes = array_map(
	function ( $journal_line ) {
		return $journal_line->account_code;
	},
	$pos_cash_return_journal ? $pos_cash_return_journal->lines : array()
);
gshoping_integration_assert( in_array( '1000', $cash_return_codes, true ) && in_array( '4100', $cash_return_codes, true ), 'Cash return credits cash on hand and debits sales returns' );

$pos_stock_before_credit_note_failure = Gshoping_Inventory::get_stock_balance( $main_branch_id, $product_id );
$pos_credit_note_failure_key = 'integration-pos-return-number-failure-001';
$fail_pos_credit_note_update = function ( $query ) use ( $wpdb ) {
	$target = 'UPDATE `' . $wpdb->prefix . 'gshoping_pos_returns` SET `credit_note_number`';
	return false !== strpos( $query, $target ) ? false : $query;
};
add_filter( 'query', $fail_pos_credit_note_update, 10, 1 );
$pos_credit_note_failure = Gshoping_POS_Returns::record_return(
	(int) $pos_order->get_id(),
	array(
		array(
			'order_item_id' => $pos_return_item_id,
			'quantity' => '0.05',
		),
	),
	'store_credit',
	$pos_credit_note_failure_key
);
remove_filter( 'query', $fail_pos_credit_note_update, 10 );
$failed_pos_credit_note_rows = (int) $wpdb->get_var(
	$wpdb->prepare(
		'SELECT COUNT(*) FROM %i WHERE request_key = %s',
		$wpdb->prefix . 'gshoping_pos_returns',
		$pos_credit_note_failure_key
	)
);
gshoping_integration_assert(
	is_wp_error( $pos_credit_note_failure ) &&
	'gshoping_pos_return_number_failed' === $pos_credit_note_failure->get_error_code() &&
	0 === $failed_pos_credit_note_rows,
	'POS return rolls back when the numbered credit-note update fails'
);
gshoping_integration_assert(
	abs( $pos_stock_before_credit_note_failure - Gshoping_Inventory::get_stock_balance( $main_branch_id, $product_id ) ) < 0.00001,
	'Failed POS credit-note numbering does not change stock'
);

$pos_return_movement_before_replay = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE reference_type = %s AND reference_id = %d AND movement_type = %s', $wpdb->prefix . 'gshoping_stock_movements', 'pos_return', $pos_order->get_id(), 'sale_return' ) );
$pos_return_duplicate = Gshoping_POS_Returns::record_return(
	(int) $pos_order->get_id(),
	array(
		array(
			'order_item_id' => $pos_return_item_id,
			'quantity' => '0.20',
		),
	),
	'store_credit',
	'integration-pos-return-001'
);
gshoping_integration_assert(
	is_array( $pos_return_duplicate ) && (int) $pos_return['return_id'] === (int) $pos_return_duplicate['return_id'] && $pos_return['credit_note_number'] === $pos_return_duplicate['credit_note_number'],
	'POS return exact retry returns the original credit note'
);
$pos_return_movement_after_replay = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE reference_type = %s AND reference_id = %d AND movement_type = %s', $wpdb->prefix . 'gshoping_stock_movements', 'pos_return', $pos_order->get_id(), 'sale_return' ) );
gshoping_integration_assert( $pos_return_movement_before_replay === $pos_return_movement_after_replay, 'POS return exact retry does not restore stock a second time' );
$wpdb->update( $wpdb->prefix . 'gshoping_pos_returns', array( 'journal_entry_id' => 0 ), array( 'id' => (int) $pos_return['return_id'] ), array( '%d' ), array( '%d' ) );
$pos_return_journal_replay_after_repair = Gshoping_POS_Returns::record_return(
	(int) $pos_order->get_id(),
	array(
		array(
			'order_item_id' => $pos_return_item_id,
			'quantity' => '0.20',
		),
	),
	'store_credit',
	'integration-pos-return-001'
);
gshoping_integration_assert(
	is_array( $pos_return_journal_replay_after_repair ) && (int) $pos_return['journal_entry_id'] === (int) $pos_return_journal_replay_after_repair['journal_entry_id'],
	'POS return retry repairs a missing journal pointer without duplicating the journal'
);
$pos_return_conflict = Gshoping_POS_Returns::record_return(
	(int) $pos_order->get_id(),
	array(
		array(
			'order_item_id' => $pos_return_item_id,
			'quantity' => '0.10',
		),
	),
	'store_credit',
	'integration-pos-return-001'
);
gshoping_integration_assert(
	is_wp_error( $pos_return_conflict ) && 'gshoping_pos_return_key_conflict' === $pos_return_conflict->get_error_code(),
	'POS return rejects reuse of a request key with different return details'
);
$pos_return_over = Gshoping_POS_Returns::record_return(
	(int) $pos_order->get_id(),
	array(
		array(
			'order_item_id' => $pos_return_item_id,
			'quantity' => '0.40',
		),
	),
	'cash',
	'integration-pos-return-002'
);
gshoping_integration_assert( is_wp_error( $pos_return_over ) && 'gshoping_pos_return_exceeds_sold' === $pos_return_over->get_error_code(), 'POS return rejects quantities above the remaining sold amount' );

// Close the register and reconcile the opening float plus net cash tender amounts.
$pos_cash_tenders = $pos_order->get_meta( '_gshoping_pos_tenders', true );
$pos_cash_tender_total = 0.0;
foreach ( $pos_cash_tenders as $pos_tender ) {
	if ( 'cash' === $pos_tender['method'] ) {
		$pos_cash_tender_total += (float) $pos_tender['amount'];
	}
}
$pos_split_cash_tenders = $pos_split_order->get_meta( '_gshoping_pos_tenders', true );
foreach ( $pos_split_cash_tenders as $pos_split_tender ) {
	if ( 'cash' === $pos_split_tender['method'] ) {
		$pos_cash_tender_total += (float) $pos_split_tender['amount'];
	}
}
$pos_idempotent_tenders = $pos_idempotent_order ? $pos_idempotent_order->get_meta( '_gshoping_pos_tenders', true ) : array();
foreach ( $pos_idempotent_tenders as $pos_idempotent_tender ) {
	if ( 'cash' === $pos_idempotent_tender['method'] ) {
		$pos_cash_tender_total += (float) $pos_idempotent_tender['amount'];
	}
}
$pos_expected_cash = 100.00 + $pos_cash_tender_total - (float) $pos_cash_return['amount'];
$closed_pos_session = Gshoping_POS::close_register_session( wc_format_decimal( $pos_expected_cash, 2 ), 'Integration close' );
gshoping_integration_assert(
	is_array( $closed_pos_session ) && '0.00' === $closed_pos_session['cash_difference'] &&
	abs( (float) $closed_pos_session['cash_refunds'] - (float) $pos_cash_return['amount'] ) < 0.001 &&
	abs( (float) $closed_pos_session['expected_cash'] - $pos_expected_cash ) < 0.001,
	sprintf(
		'POS register cash reconciliation (difference=%s, refunds=%s/%s, expected=%s/%s)',
		is_array( $closed_pos_session ) ? $closed_pos_session['cash_difference'] : 'error',
		is_array( $closed_pos_session ) ? $closed_pos_session['cash_refunds'] : 'error',
		wc_format_decimal( $pos_cash_return['amount'], 2 ),
		is_array( $closed_pos_session ) ? $closed_pos_session['expected_cash'] : 'error',
		wc_format_decimal( $pos_expected_cash, 2 )
	)
);
gshoping_integration_assert( ! Gshoping_POS::get_active_session(), 'Closed register is no longer active for the cashier' );
$park_after_close = Gshoping_POS::park_sale( array() );
$resume_after_close = Gshoping_POS::resume_parked_sale( 1 );
gshoping_integration_assert(
	is_wp_error( $park_after_close ) && 'gshoping_pos_session_required' === $park_after_close->get_error_code() &&
	is_wp_error( $resume_after_close ) && 'gshoping_pos_session_required' === $resume_after_close->get_error_code(),
	'Closed register rejects new parked carts and parked-sale resumes'
);

// A refund paid after the original sale's register closes belongs to the new cashier session.
$pos_followup_session = Gshoping_POS::open_register_session( '50.00' );
$pos_followup_return = Gshoping_POS_Returns::record_return(
	(int) $pos_order->get_id(),
	array(
		array(
			'order_item_id' => $pos_return_item_id,
			'quantity' => '0.20',
		),
	),
	'cash',
	'integration-pos-return-followup-session-001'
);
$pos_followup_return_row = is_array( $pos_followup_return )
	? $wpdb->get_row( $wpdb->prepare( 'SELECT session_id, amount FROM %i WHERE id = %d', $wpdb->prefix . 'gshoping_pos_returns', (int) $pos_followup_return['return_id'] ) )
	: null;
gshoping_integration_assert(
	is_array( $pos_followup_return ) && $pos_followup_return_row && (int) $pos_followup_return_row->session_id === (int) $pos_followup_session,
	'POS refund after the original register closes is assigned to the active refund session'
);
$pos_followup_close = Gshoping_POS::close_register_session(
	wc_format_decimal( 50.00 - (float) $pos_followup_return['amount'], 2 ),
	'Follow-up refund close'
);
gshoping_integration_assert(
	is_array( $pos_followup_close ) && '0.00' === $pos_followup_close['cash_difference'] &&
	abs( (float) $pos_followup_close['cash_refunds'] - (float) $pos_followup_return['amount'] ) < 0.001,
	'POS follow-up register reconciliation deducts only refunds paid in that session'
);
$followup_return_movement_count = (int) $wpdb->get_var(
	$wpdb->prepare(
		'SELECT COUNT(*) FROM %i WHERE reference_type = %s AND reference_id = %d AND movement_type = %s',
		$wpdb->prefix . 'gshoping_stock_movements',
		'pos_return',
		$pos_order->get_id(),
		'sale_return'
	)
);
$pos_followup_retry = Gshoping_POS_Returns::record_return(
	(int) $pos_order->get_id(),
	array(
		array(
			'order_item_id' => $pos_return_item_id,
			'quantity' => '0.20',
		),
	),
	'cash',
	'integration-pos-return-followup-session-001'
);
$followup_return_movement_after_retry = (int) $wpdb->get_var(
	$wpdb->prepare(
		'SELECT COUNT(*) FROM %i WHERE reference_type = %s AND reference_id = %d AND movement_type = %s',
		$wpdb->prefix . 'gshoping_stock_movements',
		'pos_return',
		$pos_order->get_id(),
		'sale_return'
	)
);
gshoping_integration_assert(
	is_array( $pos_followup_retry ) && (int) $pos_followup_retry['return_id'] === (int) $pos_followup_return['return_id'] &&
	$followup_return_movement_count === $followup_return_movement_after_retry,
	'Exact POS refund retry remains idempotent after its paying register has closed'
);
$stock_before_closed_register_refund = Gshoping_Inventory::get_stock_balance( $main_branch_id, $product_id );
$blocked_closed_register_refund = Gshoping_POS_Returns::record_return(
	(int) $pos_order->get_id(),
	array(
		array(
			'order_item_id' => $pos_return_item_id,
			'quantity' => '0.01',
		),
	),
	'cash',
	'integration-pos-return-closed-register-001'
);
gshoping_integration_assert(
	is_wp_error( $blocked_closed_register_refund ) && 'gshoping_pos_return_session_required' === $blocked_closed_register_refund->get_error_code() &&
	abs( $stock_before_closed_register_refund - Gshoping_Inventory::get_stock_balance( $main_branch_id, $product_id ) ) < 0.00001,
	'New POS refunds are blocked without an open register and do not alter stock'
);

// Keep the POS order because its immutable sale and return journals reference it.

$purchase_report = Gshoping_Purchases::get_purchase_report( '2026-12-14', current_time( 'Y-m-d' ) );
gshoping_integration_assert( ! is_wp_error( $purchase_report ), 'Purchase report accepts a valid inclusive date range' );
gshoping_integration_assert( $purchase_report && $purchase_report['purchase_order_count'] >= 1 && (float) $purchase_report['ordered_value'] >= 115.00, 'Purchase report totals purchase orders independently from supplier invoices' );
gshoping_integration_assert( $purchase_report && $purchase_report['receipt_count'] >= 1 && (float) $purchase_report['received_value'] >= 115.00, 'Purchase report totals actual received goods at recorded receipt cost' );
gshoping_integration_assert( $purchase_report && (float) $purchase_report['invoice_value'] >= 1100.00 && (float) $purchase_report['payment_value'] >= 1000.00 && (float) $purchase_report['return_credit'] >= 10.00, 'Purchase report separately totals supplier invoices, payments and return credits' );
$invalid_purchase_report = Gshoping_Purchases::get_purchase_report( '2026-02-30', current_time( 'Y-m-d' ) );
gshoping_integration_assert( is_wp_error( $invalid_purchase_report ) && 'gshoping_purchase_report_date_invalid' === $invalid_purchase_report->get_error_code(), 'Purchase report rejects impossible calendar dates' );

wp_delete_post( $second_batch_product_id, true );
wp_delete_post( $product_id, true );
wp_delete_post( $duplicate_id, true );
wp_delete_post( $imported->get_id(), true );
wp_delete_post( $variation_id, true );
wp_delete_post( $variable_product_id, true );


$period_fixture_entry = Gshoping_Accounting::post_entry(
	array(
		'entry_date' => '2025-01-15',
		'description' => 'Accounting period close fixture',
		'idempotency_key' => 'integration-period-close-fixture-001',
		'source_type' => 'integration_test',
		'source_id' => 202501,
		'lines' => array(
			array(
				'account_id' => $bank_test_account,
				'debit' => '15.00',
				'credit' => '0',
			),
			array(
				'account_id' => $bank_test_income,
				'debit' => '0',
				'credit' => '15.00',
			),
		),
	)
);
gshoping_integration_assert( is_int( $period_fixture_entry ) && $period_fixture_entry > 0, 'Accounting period fixture journal is balanced and posted before close' );
$closed_period_id = Gshoping_Accounting_Periods::close_period( '2025-01-01', '2025-01-31' );
gshoping_integration_assert( is_int( $closed_period_id ) && $closed_period_id > 0, 'Accounting period closes after journal integrity validation' );
$period_replay_after_close = Gshoping_Accounting::post_entry(
	array(
		'entry_date' => '2025-01-15',
		'description' => 'Accounting period close fixture',
		'idempotency_key' => 'integration-period-close-fixture-001',
		'source_type' => 'integration_test',
		'source_id' => 202501,
		'lines' => array(
			array(
				'account_id' => $bank_test_account,
				'debit' => '15.00',
				'credit' => '0',
			),
			array(
				'account_id' => $bank_test_income,
				'debit' => '0',
				'credit' => '15.00',
			),
		),
	)
);
gshoping_integration_assert( $period_fixture_entry === $period_replay_after_close, 'Identical journal retries still return the original entry after its accounting period is closed' );
$blocked_period_entry = Gshoping_Accounting::post_entry(
	array(
		'entry_date' => '2025-01-20',
		'description' => 'Must not post into closed period',
		'idempotency_key' => 'integration-period-close-blocked-001',
		'source_type' => 'integration_test',
		'source_id' => 202502,
		'lines' => array(
			array(
				'account_id' => $bank_test_account,
				'debit' => '5.00',
				'credit' => '0',
			),
			array(
				'account_id' => $bank_test_income,
				'debit' => '0',
				'credit' => '5.00',
			),
		),
	)
);
gshoping_integration_assert( is_wp_error( $blocked_period_entry ) && 'gshoping_accounting_period_closed' === $blocked_period_entry->get_error_code(), 'Journal posting is blocked from a closed accounting period' );
$overlapping_closed_period = Gshoping_Accounting_Periods::close_period( '2025-01-15', '2025-02-15' );
gshoping_integration_assert( is_wp_error( $overlapping_closed_period ) && 'gshoping_period_overlap' === $overlapping_closed_period->get_error_code(), 'Overlapping closed accounting periods are rejected' );
ob_start();
Gshoping_Accounting_Periods::render_page();
$accounting_periods_html = ob_get_clean();
gshoping_integration_assert( false !== strpos( $accounting_periods_html, 'Closed periods' ) && false !== strpos( $accounting_periods_html, 'Close accounting period' ), 'Accounting periods page renders close controls and immutable period history' );

$accounting_periods_table = $wpdb->prefix . 'gshoping_accounting_periods';
gshoping_integration_assert(
	$accounting_periods_table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $accounting_periods_table ) ) ),
	'Accounting period close table is installed by schema v22'
);
$stock_batches_table = $wpdb->prefix . 'gshoping_stock_batches';
gshoping_integration_assert(
	$stock_batches_table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $stock_batches_table ) ) ),
	'Schema v3 installs the idempotent stock-batch table'
);
gshoping_integration_assert( '24' === (string) get_option( 'gshoping_db_version' ), 'Schema version advances to v24 after additive install' );

// Add known classification fixtures after the baseline cash summary assertions.
$fixed_asset_account_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE account_code = %s', $accounts_table, '1501' ) );
if ( ! $fixed_asset_account_id ) {
	$fixed_asset_account_id = Gshoping_Accounting::create_account(
		array(
			'account_code' => '1501',
			'name' => 'Integration Fixed Asset',
			'account_type' => 'asset',
			'normal_balance' => 'debit',
		)
	);
}
$long_term_loan_account_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE account_code = %s', $accounts_table, '2501' ) );
if ( ! $long_term_loan_account_id ) {
	$long_term_loan_account_id = Gshoping_Accounting::create_account(
		array(
			'account_code' => '2501',
			'name' => 'Integration Long-term Loan',
			'account_type' => 'liability',
			'normal_balance' => 'credit',
		)
	);
}
gshoping_integration_assert( is_int( $fixed_asset_account_id ) && $fixed_asset_account_id > 0 && is_int( $long_term_loan_account_id ) && $long_term_loan_account_id > 0, 'Cash-flow classification fixture accounts are available' );
$cash_flow_fixtures = array(
	array(
		'integration-cashflow-operating-001',
		'Operating cash receipt',
		array(
			array(
				'account_id' => $cash_account_id,
				'debit' => '20.00',
			),
			array(
				'account_id' => $sales_account_id,
				'credit' => '20.00',
			),
		),
	),
	array(
		'integration-cashflow-investing-001',
		'Fixed asset purchase',
		array(
			array(
				'account_id' => $fixed_asset_account_id,
				'debit' => '10.00',
			),
			array(
				'account_id' => $cash_account_id,
				'credit' => '10.00',
			),
		),
	),
	array(
		'integration-cashflow-financing-001',
		'Loan proceeds',
		array(
			array(
				'account_id' => $cash_account_id,
				'debit' => '30.00',
			),
			array(
				'account_id' => $long_term_loan_account_id,
				'credit' => '30.00',
			),
		),
	),
);
$cash_flow_before_classification_fixtures = Gshoping_Accounting::get_cash_flow_summary( '2026-12-15', '2026-12-16' );
foreach ( $cash_flow_fixtures as $cash_flow_fixture ) {
	$fixture_entry = Gshoping_Accounting::post_entry(
		array(
			'entry_date' => '2026-12-16',
			'description' => $cash_flow_fixture[1],
			'idempotency_key' => $cash_flow_fixture[0],
			'lines' => $cash_flow_fixture[2],
		)
	);
	gshoping_integration_assert( is_int( $fixture_entry ) && $fixture_entry > 0, 'Cash-flow classification fixture posts: ' . $cash_flow_fixture[1] );
}
$classified_cash_flow = Gshoping_Accounting::get_cash_flow_summary( '2026-12-15', '2026-12-16' );
gshoping_integration_assert(
	is_array( $classified_cash_flow )
		&& abs( (float) $classified_cash_flow['operating_net'] - ( (float) $cash_flow_before_classification_fixtures['operating_net'] + 20.00 ) ) < 0.001
		&& abs( (float) $classified_cash_flow['investing_net'] - ( (float) $cash_flow_before_classification_fixtures['investing_net'] - 10.00 ) ) < 0.001
		&& abs( (float) $classified_cash_flow['financing_net'] - ( (float) $cash_flow_before_classification_fixtures['financing_net'] + 30.00 ) ) < 0.001
		&& abs( (float) $classified_cash_flow['unclassified_net'] - (float) $cash_flow_before_classification_fixtures['unclassified_net'] ) < 0.001
		&& abs( (float) $classified_cash_flow['net_change'] - ( (float) $cash_flow_before_classification_fixtures['net_change'] + 40.00 ) ) < 0.001
		&& abs( (float) $classified_cash_flow['operating_net'] + (float) $classified_cash_flow['investing_net'] + (float) $classified_cash_flow['financing_net'] + (float) $classified_cash_flow['unclassified_net'] - (float) $classified_cash_flow['net_change'] ) < 0.001,
	'Operating, investing and financing classifications reconcile to the total cash movement'
);
$tax_control = Gshoping_Accounting::get_tax_control_summary( '2026-12-15', '2026-12-16' );
gshoping_integration_assert(
	is_array( $tax_control )
		&& abs( (float) $tax_control['closing_balance'] - ( (float) $tax_control['opening_balance'] + (float) $tax_control['net_movement'] ) ) < 0.001,
	'Tax control report reconciles opening balance plus period movement to closing balance'
);



$control_reconciliation = Gshoping_Accounting::get_control_ledger_reconciliation();
gshoping_integration_assert(
	is_array( $control_reconciliation )
		&& abs( (float) $control_reconciliation['trial_balance_difference'] ) < 0.001
		&& 3 === count( $control_reconciliation['checks'] )
		&& isset( $control_reconciliation['checks'][0]['difference'], $control_reconciliation['checks'][1]['difference'], $control_reconciliation['checks'][2]['difference'] )
		&& is_numeric( $control_reconciliation['cash_bank_balance'] ),
	'Control-ledger reconciliation returns balanced trial balance, AR/AP/inventory differences and cash-bank control total'
);

foreach ( $control_reconciliation['checks'] as $control_check ) {
	gshoping_integration_assert(
		is_numeric( $control_check['ledger_balance'] )
			&& is_numeric( $control_check['subledger_balance'] )
			&& is_numeric( $control_check['difference'] )
			&& abs( ( (float) $control_check['ledger_balance'] - (float) $control_check['subledger_balance'] ) - (float) $control_check['difference'] ) < 0.011
			&& in_array( $control_check['status'], array( 'reconciled', 'review' ), true ),
		'Each AR/AP/inventory control row reports a mathematically consistent difference and explicit review status'
	);
}
if ( $control_reconciliation['inventory_unvalued_count'] > 0 ) {
	gshoping_integration_assert(
		'review' === $control_reconciliation['checks'][2]['status'],
		'Inventory control cannot report reconciled while stock has incomplete cost history'
	);
}
// Fetch the trial balance again after all late integration fixtures have posted.
$control_trial_balance = Gshoping_Accounting::get_trial_balance();
$expected_cash_bank_balance = 0.0;
foreach ( $control_trial_balance as $trial_row ) {
	if ( 'asset' === $trial_row->account_type && preg_match( '/^10[0-9]{2}$/', $trial_row->account_code ) ) {
		$expected_cash_bank_balance += (float) $trial_row->debit_total - (float) $trial_row->credit_total;
	}
}
gshoping_integration_assert(
	abs( $expected_cash_bank_balance - (float) $control_reconciliation['cash_bank_balance'] ) < 0.011,
	'Cash and bank control total equals the aggregate posted 10xx asset balances in the trial balance'
);
gshoping_integration_assert(
	array_key_exists( 'inventory_truncated', $control_reconciliation )
		&& is_bool( $control_reconciliation['inventory_truncated'] )
		&& isset( $control_reconciliation['inventory_unvalued_count'] )
		&& is_numeric( $control_reconciliation['inventory_unvalued_count'] ),
	'Inventory reconciliation explicitly exposes valuation truncation and incomplete-cost row metadata'
);

echo "PASS: WordPress + WooCommerce integration smoke tests completed.\n";
