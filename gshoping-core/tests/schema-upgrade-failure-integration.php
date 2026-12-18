<?php
/**
 * Verify that a failed dbDelta column migration never advances the schema version.
 *
 * @package Gshoping
 */

defined( 'ABSPATH' ) || exit;

global $wpdb;

if ( ! class_exists( 'Gshoping_Installer' ) ) {
	WP_CLI::error( 'Gshoping installer is not loaded.' );
}

$table = $wpdb->prefix . 'gshoping_branches';
$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN address', $table ) );
if ( $wpdb->last_error ) {
	WP_CLI::error( 'Could not prepare the schema-upgrade regression test: ' . $wpdb->last_error );
}

update_option( 'gshoping_db_version', '22', false );

$block_address_column = static function ( $query ) {
	if (
		is_string( $query )
		&& preg_match( '/^\\s*ALTER\\s+TABLE\\b/i', $query )
		&& preg_match( '/\\bADD\\s+(?:COLUMN\\s+)?`?address`?\\b/i', $query )
	) {
		return false;
	}
	return $query;
};

add_filter( 'query', $block_address_column, PHP_INT_MAX );
Gshoping_Installer::install();
remove_filter( 'query', $block_address_column, PHP_INT_MAX );

if ( '22' !== get_option( 'gshoping_db_version' ) ) {
	WP_CLI::error( 'The installer advanced the schema version despite a failed column migration.' );
}

Gshoping_Installer::install();
if ( GSHOPING_DB_VERSION !== get_option( 'gshoping_db_version' ) ) {
	WP_CLI::error( 'The installer did not complete the schema version after the column was repaired.' );
}

$column = $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, 'address' ) );
if ( ! $column ) {
	WP_CLI::error( 'The missing branch address column was not restored.' );
}

WP_CLI::success( 'A failed column migration keeps the old version; a successful retry restores the column and advances the version.' );
