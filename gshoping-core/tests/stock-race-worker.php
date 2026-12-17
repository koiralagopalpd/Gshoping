<?php
/**
 * Execute one isolated stock sale for the concurrency integration tests.
 *
 * @package Gshoping
 */

defined( 'ABSPATH' ) || exit;

global $args;

$branch_id  = isset( $args[0] ) ? absint( $args[0] ) : 0;
$product_id = isset( $args[1] ) ? absint( $args[1] ) : 0;
$batch_key  = isset( $args[2] ) ? sanitize_text_field( $args[2] ) : '';
$gate_file  = isset( $args[3] ) ? (string) $args[3] : '';
$ready_file = isset( $args[4] ) ? (string) $args[4] : '';
$quantity   = isset( $args[5] ) ? wc_format_decimal( $args[5], 6 ) : '4';

if ( ! $branch_id || ! $product_id || '' === $batch_key || '' === $gate_file || '' === $ready_file || ! is_numeric( $quantity ) || (float) $quantity <= 0 ) {
	fwrite( STDERR, "Invalid stock race worker arguments.\n" );
	exit( 2 );
}

wp_set_current_user( 1 );
if ( ! current_user_can( 'gshoping_use_pos' ) ) {
	$user = get_user_by( 'id', 1 );
	if ( $user ) {
		$user->add_cap( 'gshoping_use_pos' );
	}
}

if ( ! class_exists( 'Gshoping_Inventory' ) || ! function_exists( 'wc_get_product' ) || ! wc_get_product( $product_id ) ) {
	fwrite( STDERR, "Stock race worker could not load inventory or fixture product.\n" );
	exit( 2 );
}

// Signal readiness, then wait until the parent releases both workers together.
if ( false === touch( $ready_file ) ) {
	fwrite( STDERR, "Stock race worker could not create its readiness file.\n" );
	exit( 2 );
}

$deadline = microtime( true ) + 35;
while ( ! is_file( $gate_file ) && microtime( true ) < $deadline ) {
	usleep( 10000 );
}
if ( ! is_file( $gate_file ) ) {
	fwrite( STDERR, "Stock race worker timed out waiting for the start barrier.\n" );
	exit( 2 );
}

$result = Gshoping_Inventory::record_sale_batch(
	$branch_id,
	array(
		array(
			'product_id' => $product_id,
			'quantity'  => $quantity,
		),
	),
	$batch_key,
	'race_test',
	$product_id
);

if ( is_wp_error( $result ) ) {
	$payload = array(
		'success' => false,
		'error'   => $result->get_error_code(),
		'message' => $result->get_error_message(),
	);
} else {
	$payload = array(
		'success'      => true,
		'movement_ids' => $result,
	);
}

fwrite( STDOUT, wp_json_encode( $payload ) . "\n" );
