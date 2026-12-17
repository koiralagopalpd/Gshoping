<?php
/**
 * Verify that concurrent requests with the same sale key only deduct stock once.
 *
 * @package Gshoping
 */

defined( 'ABSPATH' ) || exit;

/**
 * Fail the integration run with a diagnostic message.
 *
 * @param string $message Failure detail.
 */
function gshoping_idempotency_race_fail( $message ) {
	fwrite( STDERR, 'FAIL: ' . $message . "\n" );
	exit( 1 );
}

/**
 * Print a successful integration assertion.
 *
 * @param string $message Assertion detail.
 */
function gshoping_idempotency_race_pass( $message ) {
	fwrite( STDOUT, 'PASS: ' . $message . "\n" );
}

global $wpdb;
if ( ! class_exists( 'Gshoping_Inventory' ) || ! class_exists( 'WooCommerce' ) || ! function_exists( 'proc_open' ) ) {
	gshoping_idempotency_race_fail( 'WordPress, WooCommerce, Gshoping inventory and proc_open are required.' );
}
wp_set_current_user( 1 );
$user = get_user_by( 'id', 1 );
if ( $user ) {
	$user->add_cap( 'gshoping_use_pos' );
	$user->add_cap( 'gshoping_manage_inventory' );
}

$branch_id = (int) $wpdb->get_var(
	$wpdb->prepare(
		'SELECT id FROM %i WHERE code = %s AND is_active = 1',
		$wpdb->prefix . 'gshoping_branches',
		'MAIN'
	)
);
if ( ! $branch_id ) {
	gshoping_idempotency_race_fail( 'The active Main Store fixture is missing.' );
}

$product = new WC_Product_Simple();
$product->set_name( 'Gshoping Concurrent Idempotency Fixture' );
$product->set_status( 'publish' );
$product_id = (int) $product->save();
if ( ! $product_id ) {
	gshoping_idempotency_race_fail( 'Could not create the disposable idempotency fixture product.' );
}

$opening_id = Gshoping_Inventory::record_movement(
	array(
		'branch_id'     => $branch_id,
		'product_id'    => $product_id,
		'movement_type' => 'opening',
		'quantity'      => '5',
		'note'          => 'Disposable concurrent idempotency test fixture',
	)
);
if ( is_wp_error( $opening_id ) || ! is_int( $opening_id ) ) {
	wp_delete_post( $product_id, true );
	gshoping_idempotency_race_fail( 'Could not create the five-unit opening balance.' );
}

$batch_key = 'gshoping-idempotency-race-' . $product_id;
$gate_file = sys_get_temp_dir() . '/gshoping-idempotency-' . $product_id . '-' . wp_generate_password( 8, false ) . '.go';
$worker_path = '/var/www/html/wp-content/plugins/gshoping-core/tests/stock-race-worker.php';
$processes = array();
$descriptors = array(
	0 => array( 'pipe', 'r' ),
	1 => array( 'pipe', 'w' ),
	2 => array( 'pipe', 'w' ),
);

$cleanup = static function () use ( $wpdb, $branch_id, $product_id, $opening_id, $batch_key, $gate_file ) {
	$wpdb->delete(
		$wpdb->prefix . 'gshoping_stock_movements',
		array(
			'reference_type' => 'race_test',
			'reference_id'   => $product_id,
		)
	);
	$wpdb->delete(
		$wpdb->prefix . 'gshoping_stock_batches',
		array( 'batch_key' => $batch_key )
	);
	$wpdb->delete(
		$wpdb->prefix . 'gshoping_stock_balances',
		array(
			'branch_id'    => $branch_id,
			'product_id'   => $product_id,
			'variation_id' => 0,
		)
	);
	$wpdb->delete(
		$wpdb->prefix . 'gshoping_stock_movements',
		array( 'id' => $opening_id )
	);
	if ( is_file( $gate_file ) ) {
		unlink( $gate_file );
	}
	wp_delete_post( $product_id, true );
};

for ( $index = 0; $index < 2; $index++ ) {
	$ready_file = $gate_file . '.' . $index . '.ready';
	$command = '/usr/local/bin/wp --path=/var/www/html --user=1 eval-file '
		. escapeshellarg( $worker_path ) . ' '
		. escapeshellarg( (string) $branch_id ) . ' '
		. escapeshellarg( (string) $product_id ) . ' '
		. escapeshellarg( $batch_key ) . ' '
		. escapeshellarg( $gate_file ) . ' '
		. escapeshellarg( $ready_file ) . ' '
		. escapeshellarg( '2' );
	$pipes = array();
	$process = proc_open( $command, $descriptors, $pipes );
	if ( ! is_resource( $process ) ) {
		touch( $gate_file );
		foreach ( $processes as $started ) {
			if ( is_resource( $started['pipes'][0] ) ) {
				fclose( $started['pipes'][0] );
			}
			stream_get_contents( $started['pipes'][1] );
			stream_get_contents( $started['pipes'][2] );
			fclose( $started['pipes'][1] );
			fclose( $started['pipes'][2] );
			proc_close( $started['process'] );
			if ( is_file( $started['ready_file'] ) ) {
				unlink( $started['ready_file'] );
			}
		}
		$cleanup();
		gshoping_idempotency_race_fail( 'Could not start both concurrent idempotency workers.' );
	}
	fclose( $pipes[0] );
	$processes[] = array(
		'process'    => $process,
		'pipes'      => $pipes,
		'ready_file' => $ready_file,
	);
}

$ready_deadline = microtime( true ) + 30;
do {
	$all_ready = true;
	foreach ( $processes as $started ) {
		if ( ! is_file( $started['ready_file'] ) ) {
			$all_ready = false;
			break;
		}
	}
	if ( ! $all_ready ) {
		usleep( 20000 );
	}
} while ( ! $all_ready && microtime( true ) < $ready_deadline );

if ( ! $all_ready ) {
	touch( $gate_file );
	$worker_diagnostics = array();
	foreach ( $processes as $started ) {
		$worker_output = stream_get_contents( $started['pipes'][1] );
		$worker_error  = stream_get_contents( $started['pipes'][2] );
		fclose( $started['pipes'][1] );
		fclose( $started['pipes'][2] );
		proc_close( $started['process'] );
		$worker_diagnostics[] = trim( $worker_error . ' ' . $worker_output );
		if ( is_file( $started['ready_file'] ) ) {
			unlink( $started['ready_file'] );
		}
	}
	$cleanup();
	gshoping_idempotency_race_fail( 'Both workers did not reach the simultaneous-start barrier. Worker output: ' . implode( '; ', $worker_diagnostics ) );
}

touch( $gate_file );
$outcomes = array();
foreach ( $processes as $started ) {
	$stdout = stream_get_contents( $started['pipes'][1] );
	$stderr = stream_get_contents( $started['pipes'][2] );
	fclose( $started['pipes'][1] );
	fclose( $started['pipes'][2] );
	$exit_code = proc_close( $started['process'] );
	if ( is_file( $started['ready_file'] ) ) {
		unlink( $started['ready_file'] );
	}
	$lines = array_values( array_filter( preg_split( '/\r?\n/', trim( $stdout ) ) ) );
	$payload = empty( $lines ) ? null : json_decode( end( $lines ), true );
	if ( 0 !== $exit_code || ! is_array( $payload ) ) {
		$cleanup();
		gshoping_idempotency_race_fail( 'A concurrent worker failed: ' . trim( $stderr . ' ' . $stdout ) );
	}
	$outcomes[] = $payload;
}

$successes = count(
	array_filter(
		$outcomes,
		static function ( $outcome ) {
			return ! empty( $outcome['success'] );
		}
	)
);
$duplicates = count(
	array_filter(
		$outcomes,
		static function ( $outcome ) {
			return empty( $outcome['success'] )
				&& isset( $outcome['error'] )
				&& 'gshoping_duplicate_sale_batch' === $outcome['error'];
		}
	)
);
$final_quantity = Gshoping_Inventory::get_stock_balance( $branch_id, $product_id );
$movement_count = (int) $wpdb->get_var(
	$wpdb->prepare(
		'SELECT COUNT(*) FROM %i WHERE branch_id = %d AND product_id = %d AND movement_type = %s AND reference_type = %s AND reference_id = %d',
		$wpdb->prefix . 'gshoping_stock_movements',
		$branch_id,
		$product_id,
		'sale',
		'race_test',
		$product_id
	)
);

if ( 1 !== $successes || 1 !== $duplicates || 3.0 !== (float) $final_quantity || 1 !== $movement_count ) {
	$diagnostics = wp_json_encode(
		array(
			'outcomes'  => $outcomes,
			'quantity'  => $final_quantity,
			'movements' => $movement_count,
		)
	);
	$cleanup();
	gshoping_idempotency_race_fail( 'Expected one committed request and one duplicate rejection with three units remaining; got ' . $diagnostics );
}

gshoping_idempotency_race_pass( 'Two independent simultaneous requests using the same sale key produce exactly one committed sale.' );
gshoping_idempotency_race_pass( 'The competing retry is rejected as a duplicate and stock remains three units with one sale movement.' );
$cleanup();
gshoping_idempotency_race_pass( 'Temporary product, balance, movements and sale claim are cleaned up.' );
