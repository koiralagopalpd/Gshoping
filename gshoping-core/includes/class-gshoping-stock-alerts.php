<?php
/**
 * Scheduled low-stock email notifications.
 *
 * @package Gshoping
 */

defined( 'ABSPATH' ) || exit;

/**
 * Sends a bounded daily inventory alert to the site administrator.
 */
final class Gshoping_Stock_Alerts {
	/**
	 * Daily digest event hook.
	 *
	 * @var string
	 */
	const CRON_HOOK = 'gshoping_daily_low_stock_alert';

	/**
	 * Register and schedule the daily digest.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'schedule_event' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'send_daily_digest' ) );
	}

	/**
	 * Schedule one daily event without creating duplicate cron entries.
	 */
	public static function schedule_event() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Remove the scheduled digest when the plugin is deactivated.
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Send a plain-text digest when low-stock items are present.
	 *
	 * @return bool Whether an email was sent successfully.
	 */
	public static function send_daily_digest() {
		if ( ! class_exists( 'WooCommerce' ) || ! class_exists( 'Gshoping_Inventory' ) ) {
			return false;
		}

		$recipient = sanitize_email( get_option( 'admin_email' ) );
		if ( ! $recipient || ! is_email( $recipient ) ) {
			return false;
		}

		$items = Gshoping_Inventory::get_low_stock_items( 500, 0 );
		if ( empty( $items ) ) {
			return false;
		}

		global $wpdb;
		$branch_table = $wpdb->prefix . 'gshoping_branches';
		$branches     = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, name FROM %i',
				$branch_table
			)
		);
		$branch_names = array();
		foreach ( $branches as $branch ) {
			$branch_names[ (int) $branch->id ] = sanitize_text_field( $branch->name );
		}

		$lines   = array();
		$lines[] = __( 'The following products are at or below their low-stock threshold:', 'gshoping' );
		$lines[] = '';
		foreach ( $items as $item ) {
			$product_name = sanitize_text_field( wp_strip_all_tags( $item->product_name ) );
			$branch_name  = isset( $branch_names[ (int) $item->branch_id ] )
				? $branch_names[ (int) $item->branch_id ]
				: sprintf(
					/* translators: %d: store ID. */
					__( 'Store #%d', 'gshoping' ),
					(int) $item->branch_id
				);
			$unit = isset( $item->unit ) ? sanitize_text_field( $item->unit ) : '';
			$line = sprintf(
				/* translators: 1: product name, 2: store name, 3: current quantity, 4: unit, 5: low-stock threshold. */
				__( '%1$s — %2$s — Current: %3$s %4$s — Threshold: %5$s', 'gshoping' ),
				$product_name,
				$branch_name,
				(string) $item->quantity,
				$unit,
				(string) $item->threshold
			);
			$lines[] = $line;
		}

		$lines[] = '';
		$lines[] = __( 'This digest is limited to 500 matching rows. The low-stock report scans up to 5,000 stock-balance rows.', 'gshoping' );
		$subject = __( 'Gshoping daily low-stock alert', 'gshoping' );
		$headers = array( 'Content-Type: text/plain; charset=UTF-8' );

		return wp_mail( $recipient, $subject, implode( "\n", $lines ), $headers );
	}
}
