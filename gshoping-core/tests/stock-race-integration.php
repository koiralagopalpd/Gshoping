<?php
/**
 * Prove that simultaneous sales cannot oversell a shared stock balance.
 *
 * Run with: wp --user=1 eval-file tests/stock-race-integration.php
 *
 * @package Gshoping
 */

defined( 'ABSPATH' ) || exit;

/**
 * Fail the integration run with a diagnostic message.
 *
 * @param string $message Failure detail.
 */
function gshoping_stock_race_fail( $message ) {
	fwrite( STDERR, 'FAIL: ' . $message . "\n" );
	exit( 1 );
}

/**
 * Print a successful integration assertion.
 *
 * @param string $message Assertion detail.
 */
function gshoping_stock_race_pass( $message ) {
	fwrite( STDOUT, 'PASS: ' . $message . "\n" );
}

if ( ! class_exists( 'Gshoping_Inventory' ) || ! class_exists( 'WooCommerce' ) ) {
	gshoping_stock_race_fail( 'WordPress, WooCommerce and Gshoping inventory must be loaded.' );
}
if ( ! function_exists( 'proc_open' ) ) {
	gshoping_stock_race_fail( 'PHP proc_open is required to launch independent concurrent WordPress workers.' );
}

global $wpdb;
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
	gshoping_stock_race_fail( 'The active Main Store fixture is missing.' );
}

$product = new WC_Product_Simple();
$product->set_name( 'Gshoping Concurrent Stock Race Fixture' );
$product->set_status( 'publish' );
$product_id = (int) $product->save();
if ( ! $product_id ) {
	gshoping_stock_race_fail( 'Could not create the disposable concurrency-test product.' );
}

$opening_id = Gshoping_Inventory::record_movement(
	array(
		'branch_id'     => $branch_id,
		'product_id'    => $product_id,
		'movement_type' => 'opening',
		'quantity'      => '5',
		'note'          => 'Disposable concurrent stock race test fixture',
	)
);
if ( is_wp_error( $opening_id ) || ! is_int( $opening_id ) ) {
	wp_delete_post( $product_id, true );
	gshoping_stock_race_fail( 'Could not create the five-unit opening stock fixture.' );
}

$worker_path = '/var/www/html/wp-content/plugins/gshoping-core/tests/stock-race-worker.php';
$gate_file   = sys_get_temp_dir() . '/gshoping-stock-race-' . $product_id . '-' . wp_generate_password( 8, false ) . '.go';
$keys        = array(
	'gshoping-race-' . $product_id . '-a',
	'gshoping-race-' . $product_id . '-b',
);
$processes = array();
$descriptors = array(
	0 => array( 'pipe', 'r' ),
	1 => array( 'pipe', 'w' ),
	2 => array( 'pipe', 'w' ),
);

foreach ( $keys as $index => $key ) {
	$ready_file = $gate_file . '.' . $index . '.ready';
	$command = '/usr/local/bin/wp --path=/var/www/html --user=1 eval-file '
		. escapeshellarg( $worker_path ) . ' '
		. escapeshellarg( (string) $branch_id ) . ' '
		. escapeshellarg( (string) $product_id ) . ' '
		. escapeshellarg( $key ) . ' '
		. escapeshellarg( $gate_file ) . ' '
		. escapeshellarg( $ready_file );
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
		}
		unlink( $gate_file );
		wp_delete_post( $product_id, true );
		gshoping_stock_race_fail( 'Could not start both independent WordPress worker processes.' );
	}
	fclose( $pipes[0] );
	$processes[] = array(
		'process'   => $process,
		'pipes'     => $pipes,
		'ready_file' => $ready_file,
	);
}

// Do not release either sale until both independent WordPress/database sessions are ready.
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
		unlink( $started['ready_file'] );
	}
	unlink( $gate_file );
	wp_delete_post( $product_id, true );
	gshoping_stock_race_fail( 'Both independent workers did not reach the simultaneous-start barrier. Worker output: ' . implode( '; ', $worker_diagnostics ) );
}

touch( $gate_file );
$outcomes = array();
foreach ( $processes as $started ) {
	$stdout = stream_get_contents( $started['pipes'][1] );
	$stderr = stream_get_contents( $started['pipes'][2] );
	fclose( $started['pipes'][1] );
	fclose( $started['pipes'][2] );
	$exit_code = proc_close( $started['process'] );
	unlink( $started['ready_file'] );
	$lines = array_values( array_filter( preg_split( '/\r?\n/', trim( $stdout ) ) ) );
	$payload = empty( $lines ) ? null : json_decode( end( $lines ), true );
	if ( 0 !== $exit_code || ! is_array( $payload ) ) {
		unlink( $gate_file );
		wp_delete_post( $product_id, true );
		gshoping_stock_race_fail( 'A concurrent worker failed: ' . trim( $stderr . ' ' . $stdout ) );
	}
	$outcomes[] = $payload;
}
unlink( $gate_file );

$successes = count(
	array_filter(
		$outcomes,
		static function ( $outcome ) {
			return ! empty( $outcome['success'] );
		}
	)
);
$insufficient = count(
	array_filter(
		$outcomes,
		static function ( $outcome ) {
			return empty( $outcome['success'] ) && isset( $outcome['error'] ) && 'gshoping_insufficient_stock' === $outcome['error'];
		}
	)
);
$final_quantity = Gshoping_Inventory::get_stock_balance( $branch_id, $product_id );
$sale_movements = (int) $wpdb->get_var(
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

if ( 1 !== $successes || 1 !== $insufficient || 1.0 !== (float) $final_quantity || 1 !== $sale_movements ) {
	$wpdb->delete(
		$wpdb->prefix . 'gshoping_stock_movements',
		array(
			'reference_type' => 'race_test',
			'reference_id'   => $product_id,
		)
	);
	$wpdb->delete(
		$wpdb->prefix . 'gshoping_stock_batches',
		array( 'batch_key' => $keys[0] )
	);
	$wpdb->delete(
		$wpdb->prefix . 'gshoping_stock_batches',
		array( 'batch_key' => $keys[1] )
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
	wp_delete_post( $product_id, true );
	$diagnostics = wp_json_encode(
		array(
			'outcomes'  => $outcomes,
			'quantity'  => $final_quantity,
			'movements' => $sale_movements,
		)
	);
	gshoping_stock_race_fail(
		'Expected one sale, one insufficient-stock rejection, one remaining unit and one movement; got ' . $diagnostics
	);
}

gshoping_stock_race_pass( 'Two independent simultaneous sales compete for five units without overselling.' );
gshoping_stock_race_pass( 'Exactly one four-unit sale commits and the competing sale is rejected for insufficient stock.' );
gshoping_stock_race_pass( 'Final stock is one unit and exactly one sale movement is recorded.' );

$wpdb->delete(
	$wpdb->prefix . 'gshoping_stock_movements',
	array(
		'reference_type' => 'race_test',
		'reference_id'   => $product_id,
	)
);
$wpdb->delete(
	$wpdb->prefix . 'gshoping_stock_batches',
	array( 'batch_key' => $keys[0] )
);
$wpdb->delete(
	$wpdb->prefix . 'gshoping_stock_batches',
	array( 'batch_key' => $keys[1] )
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
wp_delete_post( $product_id, true );
gshoping_stock_race_pass( 'Temporary race-test products, stock balances, movements and sale claims are cleaned up.' );
