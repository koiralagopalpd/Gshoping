<?php
/**
 * Verify POS register and parked-sale isolation between cashiers.
 *
 * Run with WP-CLI after the main integration suite.
 *
 * @package Gshoping
 */

/**
 * Report a POS cashier isolation assertion.
 *
 * @param bool   $condition Whether the assertion passed.
 * @param string $message   Assertion description.
 */
function gshoping_pos_isolation_assert( $condition, $message ) {
	if ( ! $condition ) {
		WP_CLI::error( 'FAIL: ' . $message );
	}
	WP_CLI::log( 'PASS: ' . $message );
}

if ( ! class_exists( 'Gshoping_POS' ) || ! class_exists( 'WooCommerce' ) ) {
	WP_CLI::error( 'POS and WooCommerce must be loaded.' );
}

$product = new WC_Product_Simple();
$product->set_name( 'POS Cashier Isolation Fixture' );
$product->set_status( 'publish' );
$product->set_regular_price( '1.00' );
$product_id = $product->save();
if ( ! $product_id ) {
	WP_CLI::error( 'Could not create the POS isolation product.' );
}

$cashier_a_id = wp_insert_user(
	array(
		'user_login' => 'gshoping-pos-isolation-a',
		'user_pass'  => wp_generate_password( 32 ),
		'user_email' => 'pos-isolation-a@example.com',
		'role'       => 'gshoping_cashier',
	)
);
$cashier_b_id = wp_insert_user(
	array(
		'user_login' => 'gshoping-pos-isolation-b',
		'user_pass'  => wp_generate_password( 32 ),
		'user_email' => 'pos-isolation-b@example.com',
		'role'       => 'gshoping_cashier',
	)
);
if ( is_wp_error( $cashier_a_id ) || is_wp_error( $cashier_b_id ) ) {
	WP_CLI::error( 'Could not create the two cashier fixtures.' );
}

wp_set_current_user( $cashier_a_id );
$session_a_id = Gshoping_POS::open_register_session( '20.00' );
gshoping_pos_isolation_assert( is_int( $session_a_id ) && $session_a_id > 0, 'Cashier A opens an independent register session' );
$parked_a_id = Gshoping_POS::park_sale(
	array(
		array(
			'product_id' => $product_id,
			'quantity'   => '2',
		),
	),
	'none',
	'',
	'Cashier A private cart'
);
gshoping_pos_isolation_assert( is_int( $parked_a_id ) && $parked_a_id > 0, 'Cashier A parks a cart in their own session' );

wp_set_current_user( $cashier_b_id );
gshoping_pos_isolation_assert( null === Gshoping_POS::get_active_session(), 'Cashier B cannot inherit Cashier A register session' );
gshoping_pos_isolation_assert( empty( Gshoping_POS::get_parked_sales() ), 'Cashier B cannot list Cashier A parked carts' );
$cross_resume_a = Gshoping_POS::resume_parked_sale( $parked_a_id );
gshoping_pos_isolation_assert(
	is_wp_error( $cross_resume_a ) && 'gshoping_pos_parked_missing' === $cross_resume_a->get_error_code(),
	'Cashier B cannot resume Cashier A parked cart by guessing its ID'
);
$session_b_id = Gshoping_POS::open_register_session( '30.00' );
gshoping_pos_isolation_assert( is_int( $session_b_id ) && $session_b_id > 0, 'Cashier B opens a separate register session' );
$parked_b_id = Gshoping_POS::park_sale(
	array(
		array(
			'product_id' => $product_id,
			'quantity'   => '3',
		),
	),
	'none',
	'',
	'Cashier B private cart'
);
gshoping_pos_isolation_assert( is_int( $parked_b_id ) && $parked_b_id > 0, 'Cashier B parks a cart in their own session' );
$cashier_b_list = Gshoping_POS::get_parked_sales();
gshoping_pos_isolation_assert(
	1 === count( $cashier_b_list ) && (int) $cashier_b_list[0]['id'] === $parked_b_id,
	'Cashier B sees only their own parked cart'
);
$cross_resume_b = Gshoping_POS::resume_parked_sale( $parked_a_id );
gshoping_pos_isolation_assert(
	is_wp_error( $cross_resume_b ) && 'gshoping_pos_parked_missing' === $cross_resume_b->get_error_code(),
	'Cashier B still cannot access Cashier A cart after opening their own register'
);

wp_set_current_user( $cashier_a_id );
$cashier_a_list = Gshoping_POS::get_parked_sales();
gshoping_pos_isolation_assert(
	1 === count( $cashier_a_list ) && (int) $cashier_a_list[0]['id'] === $parked_a_id,
	'Cashier A sees only their own parked cart while another cashier is active'
);
$cross_resume_b_from_a = Gshoping_POS::resume_parked_sale( $parked_b_id );
gshoping_pos_isolation_assert(
	is_wp_error( $cross_resume_b_from_a ) && 'gshoping_pos_parked_missing' === $cross_resume_b_from_a->get_error_code(),
	'Cashier A cannot access Cashier B parked cart'
);
$resumed_a = Gshoping_POS::resume_parked_sale( $parked_a_id );
gshoping_pos_isolation_assert( is_array( $resumed_a ) && (int) $resumed_a['id'] === $parked_a_id, 'Cashier A can resume their own cart' );
$closed_a = Gshoping_POS::close_register_session( '20.00', 'Cashier isolation test' );
gshoping_pos_isolation_assert( is_array( $closed_a ) && '0.00' === $closed_a['cash_difference'], 'Cashier A can close only their own reconciled register' );

wp_set_current_user( $cashier_b_id );
$resumed_b = Gshoping_POS::resume_parked_sale( $parked_b_id );
gshoping_pos_isolation_assert( is_array( $resumed_b ) && (int) $resumed_b['id'] === $parked_b_id, 'Cashier B can resume their own cart' );
$closed_b = Gshoping_POS::close_register_session( '30.00', 'Cashier isolation test' );
gshoping_pos_isolation_assert( is_array( $closed_b ) && '0.00' === $closed_b['cash_difference'], 'Cashier B can close only their own reconciled register' );

wp_set_current_user( 1 );
wp_delete_user( $cashier_a_id );
wp_delete_user( $cashier_b_id );
wp_delete_post( $product_id, true );
WP_CLI::success( 'POS cashier isolation integration tests completed.' );
