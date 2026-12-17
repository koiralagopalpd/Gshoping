<?php
/**
 * Login throttling and secure authentication-cookie defaults.
 *
 * @package Gshoping
 */

defined( 'ABSPATH' ) || exit;

/**
 * Adds conservative rate limiting to WordPress authentication.
 */
final class Gshoping_Security {
	const MAX_FAILED_ATTEMPTS = 5;
	const WINDOW_SECONDS      = 900;

	/**
	 * Register authentication security hooks.
	 */
	public static function init() {
		add_filter( 'authenticate', array( __CLASS__, 'check_login_attempts' ), 30, 3 );
		add_action( 'wp_login_failed', array( __CLASS__, 'record_login_failure' ) );
		add_action( 'wp_login', array( __CLASS__, 'clear_login_attempts' ), 10, 2 );
		add_filter( 'secure_auth_cookie', array( __CLASS__, 'require_secure_cookie_on_https' ) );
		add_filter( 'secure_logged_in_cookie', array( __CLASS__, 'require_secure_cookie_on_https' ) );
	}

	/**
	 * Prevent repeated authentication attempts for the same username and IP.
	 *
	 * @param WP_User|WP_Error|null $user Authentication result.
	 * @param string                $username Submitted username.
	 * @param string                $password Submitted password.
	 * @return WP_User|WP_Error|null
	 */
	public static function check_login_attempts( $user, $username, $password ) {
		unset( $password );
		if ( ! is_string( $username ) || '' === trim( $username ) ) {
			return $user;
		}

		if ( self::MAX_FAILED_ATTEMPTS <= self::get_failed_attempts( $username ) ) {
			return new WP_Error(
				'gshoping_login_throttled',
				__( 'Too many unsuccessful sign-in attempts. Please wait 15 minutes before trying again.', 'gshoping' )
			);
		}

		return $user;
	}

	/**
	 * Count a failed sign-in without storing the submitted password or raw IP.
	 *
	 * @param string $username Submitted username.
	 */
	public static function record_login_failure( $username ) {
		if ( ! is_string( $username ) || '' === trim( $username ) ) {
			return;
		}

		$count = self::get_failed_attempts( $username ) + 1;
		set_transient( self::get_transient_key( $username ), $count, self::WINDOW_SECONDS );

		if ( self::MAX_FAILED_ATTEMPTS === $count && class_exists( 'Gshoping_Audit' ) ) {
			Gshoping_Audit::record( 'login_rate_limit_reached', 'authentication', 0, array( 'attempts' => $count ) );
		}
	}

	/**
	 * Clear the failed-attempt counter after a successful sign-in.
	 *
	 * @param string  $username Authenticated username.
	 * @param WP_User $user Authenticated user.
	 */
	public static function clear_login_attempts( $username, $user = null ) {
		unset( $user );
		if ( is_string( $username ) && '' !== trim( $username ) ) {
			delete_transient( self::get_transient_key( $username ) );
		}
	}

	/**
	 * Preserve secure cookies on HTTPS requests.
	 *
	 * @param bool $secure Existing secure-cookie decision.
	 * @return bool
	 */
	public static function require_secure_cookie_on_https( $secure ) {
		return is_ssl() || $secure;
	}

	/**
	 * Get the current failed-attempt count for a username and client address.
	 *
	 * @param string $username Submitted username.
	 * @return int
	 */
	private static function get_failed_attempts( $username ) {
		$count = get_transient( self::get_transient_key( $username ) );
		return is_numeric( $count ) ? (int) $count : 0;
	}

	/**
	 * Build a non-reversible transient key from username and client address.
	 *
	 * @param string $username Submitted username.
	 * @return string
	 */
	private static function get_transient_key( $username ) {
		$ip       = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$identity = strtolower( trim( $username ) ) . '|' . $ip;
		return 'gshoping_login_' . hash_hmac( 'sha256', $identity, wp_salt( 'auth' ) );
	}
}
