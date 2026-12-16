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
	 * Observe relevant store-option changes without copying their values.
	 */
	public static function init() {
		add_action( 'added_option', array( __CLASS__, 'record_option_added' ), 10, 2 );
		add_action( 'updated_option', array( __CLASS__, 'record_option_updated' ), 10, 3 );
		add_action( 'deleted_option', array( __CLASS__, 'record_option_deleted' ) );
	}

	/**
	 * Check whether an option belongs to the Gshoping or WooCommerce settings namespace.
	 *
	 * @param string $option Option name.
	 * @return bool
	 */
	private static function is_store_option( $option ) {
		return is_string( $option ) && ( 0 === strpos( $option, 'gshoping_' ) || 0 === strpos( $option, 'woocommerce_' ) );
	}

	/**
	 * Record an option addition without its potentially sensitive value.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value Option value (intentionally not stored).
	 */
	public static function record_option_added( $option, $value = null ) {
		unset( $value );
		if ( self::is_store_option( $option ) ) {
			self::record(
				'store_setting_added',
				'wp_option',
				0,
				array(
					'option_name' => sanitize_key( $option ),
					'change_type' => 'added',
				)
			);
		}
	}

	/**
	 * Record an option update without old or new values.
	 *
	 * @param string $option Option name.
	 * @param mixed  $old_value Previous value (intentionally not stored).
	 * @param mixed  $value New value (intentionally not stored).
	 */
	public static function record_option_updated( $option, $old_value = null, $value = null ) {
		unset( $old_value, $value );
		if ( self::is_store_option( $option ) ) {
			self::record(
				'store_setting_updated',
				'wp_option',
				0,
				array(
					'option_name' => sanitize_key( $option ),
					'change_type' => 'updated',
				)
			);
		}
	}

	/**
	 * Record an option deletion without its former value.
	 *
	 * @param string $option Option name.
	 */
	public static function record_option_deleted( $option ) {
		if ( self::is_store_option( $option ) ) {
			self::record(
				'store_setting_deleted',
				'wp_option',
				0,
				array(
					'option_name' => sanitize_key( $option ),
					'change_type' => 'deleted',
				)
			);
		}
	}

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
