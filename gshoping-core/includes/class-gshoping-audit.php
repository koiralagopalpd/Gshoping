<?php
/**
 * Append-only audit log helper.
 *
 * @package Gshoping
 */

defined( 'ABSPATH' ) || exit;

/**
 * Writes non-sensitive business activity to the audit table.
 */
final class Gshoping_Audit {
	/**
	 * Record a business action. Never pass passwords, tokens or payment secrets.
	 *
	 * @param string $action Action key.
	 * @param string $object_type Object type.
	 * @param int    $object_id Object ID.
	 * @param array  $details Non-sensitive details.
	 * @return int|false Insert ID or false.
	 */
	public static function record( $action, $object_type = '', $object_id = 0, $details = array() ) {
		global $wpdb;

		if ( ! is_string( $action ) || '' === trim( $action ) ) {
			return false;
		}

		$table = $wpdb->prefix . 'gshoping_audit_logs';
		$ip    = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';

		$inserted = $wpdb->insert(
			$table,
			array(
				'user_id'     => get_current_user_id(),
				'action'      => sanitize_key( $action ),
				'object_type' => sanitize_key( $object_type ),
				'object_id'   => absint( $object_id ),
				'details'     => wp_json_encode( $details ),
				'ip_hash'     => $ip ? hash_hmac( 'sha256', $ip, wp_salt( 'auth' ) ) : '',
				'created_at'  => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%s', '%d', '%s', '%s', '%s' )
		);

		return $inserted ? (int) $wpdb->insert_id : false;
	}
}
