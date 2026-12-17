<?php
/**
 * Concurrent stock-sale worker for the disposable wp-env test database.
 *
 * @package Gshoping
 */

defined( 'ABSPATH' ) || exit;

$branch_id       = isset( $args[0] ) ? absint( $args[0] ) : 0;
$product_id      = isset( $args[1] ) ? absint( $args[1] ) : 0;
$idempotency_key = isset( $args[2] ) ? sanitize_text_field( $args[2] ) : '';
$gate_file       = isset( $args[3] ) ? (string) $args[3] : '';
$ready_file      = isset( $args[4] ) ? (string) $args[4] : '';

if ( ! $branch_id || ! $product_id || '' === $idempotency_key || '' === $gate_file || '' === $ready_file ) {
	fwrite( STDERR, "Invalid stock race worker arguments.\n" );
	exit( 2 );
}

// Signal that WordPress is booted and this independent process is ready to race.
if ( false === file_put_contents( $ready_file, 'ready' ) ) {
	fwrite( STDERR, "Could not signal stock race worker readiness.\n" );
	exit( 3 );
}
$deadline = microtime( true ) + 30;
while ( ! is_file( $gate_file ) && microtime( true ) < $deadline ) {
	usleep( 20000 );
}
if ( ! is_file( $gate_file ) ) {
	fwrite( STDERR, "Stock race start gate timed out.\n" );
	exit( 4 );
}

wp_set_current_user( 1 );
$result = Gshoping_Inventory::record_sale_batch(
	$branch_id,
	array(
		array(
			'product_id' => $product_id,
			'quantity'   => '4',
		),
	),
	$idempotency_key,
	'race_test',
	$product_id
);

if ( is_wp_error( $result ) ) {
	echo wp_json_encode(
		array(
			'success' => false,
			'error'   => $result->get_error_code(),
		)
	) . "\n";
	exit( 0 );
}

echo wp_json_encode(
	array(
		'success'      => is_array( $result ) && 1 === count( $result ),
		'error'        => '',
		'movement_ids' => $result,
	)
) . "\n";
