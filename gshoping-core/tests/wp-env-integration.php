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
wp_set_current_user( 1 );

global $wpdb;
$expected_tables = array(
	$wpdb->prefix . 'gshoping_branches',
	$wpdb->prefix . 'gshoping_stock_movements',
	$wpdb->prefix . 'gshoping_audit_logs',
);
foreach ( $expected_tables as $table ) {
	$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	gshoping_integration_assert( $table === $found, "Database table {$table} exists" );
}

$main_store = $wpdb->get_row( "SELECT * FROM {$wpdb->prefix}gshoping_branches WHERE code = 'MAIN'" );
gshoping_integration_assert( $main_store && 'Main Store' === $main_store->name, 'Main Store was installed' );

$cashier = get_role( 'gshoping_cashier' );
gshoping_integration_assert( $cashier && $cashier->has_cap( 'gshoping_use_pos' ), 'Cashier role has POS capability' );
gshoping_integration_assert( ! $cashier->has_cap( 'gshoping_manage_accounting' ), 'Cashier cannot manage accounting' );
gshoping_integration_assert( taxonomy_exists( 'product_brand' ), 'Product brand taxonomy is registered' );

$user_id = get_current_user_id();
gshoping_integration_assert( user_can( $user_id, 'manage_woocommerce' ), 'Integration runner has WooCommerce manager capability' );

$product = new WC_Product_Simple();
$product->set_name( 'Gshoping Integration Sample' );
$product->set_status( 'publish' );
$product->set_regular_price( '125.00' );
$product_id = $product->save();
gshoping_integration_assert( $product_id > 0, 'WooCommerce product can be created' );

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

$audit_id = Gshoping_Audit::record( 'integration_test', 'product', $product_id, array( 'source' => 'wp-env' ) );
gshoping_integration_assert( $audit_id > 0, 'Audit event writes to the real WordPress database' );

update_option( 'WPLANG', 'ne_NP' );
$nepali = Gshoping_Catalogue::translate_nepali_catalogue_labels( 'बारकोड', 'Barcode', 'gshoping' );
gshoping_integration_assert( 'बारकोड' === $nepali, 'Nepali catalogue translation function returns Nepali label' );

wp_delete_post( $product_id, true );
wp_delete_post( $duplicate_id, true );
wp_delete_post( $imported->get_id(), true );
wp_delete_post( $variation_id, true );
wp_delete_post( $variable_product_id, true );

echo "PASS: WordPress + WooCommerce integration smoke tests completed.\n";
