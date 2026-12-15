<?php
/**
 * WooCommerce shipment tracking and order fulfilment.
 *
 * @package Gshoping
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stores shipment progress in WooCommerce order metadata.
 */
final class Gshoping_Shipping {
	/**
	 * Supported shipment states.
	 *
	 * @return array<string,string>
	 */
	public static function statuses() {
		return array(
			'pending'    => __( 'Pending', 'gshoping' ),
			'packed'     => __( 'Packed', 'gshoping' ),
			'dispatched' => __( 'Dispatched', 'gshoping' ),
			'in_transit' => __( 'In transit', 'gshoping' ),
			'delivered'  => __( 'Delivered', 'gshoping' ),
			'exception'  => __( 'Delivery issue', 'gshoping' ),
		);
	}

	/**
	 * Read shipment metadata through the WooCommerce CRUD API.
	 *
	 * @param WC_Order|int $order Order object or ID.
	 * @return array<string,mixed>
	 */
	public static function get_shipment( $order ) {
		if ( is_numeric( $order ) ) {
			$order = wc_get_order( absint( $order ) );
		}
		if ( ! $order instanceof WC_Order ) {
			return array();
		}
		$data = $order->get_meta( '_gshoping_shipment', true );
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Save validated shipment information and append a change event.
	 *
	 * @param int   $order_id WooCommerce order ID.
	 * @param array $input    Untrusted submitted values.
	 * @return array|WP_Error
	 */
	public static function save_shipment( $order_id, $input ) {
		$order = wc_get_order( absint( $order_id ) );
		if ( ! $order ) {
			return new WP_Error( 'gshoping_shipment_order_missing', __( 'The WooCommerce order could not be found.', 'gshoping' ) );
		}

		$allowed_statuses = self::statuses();
		$status = isset( $input['status'] ) ? sanitize_key( $input['status'] ) : 'pending';
		if ( ! isset( $allowed_statuses[ $status ] ) ) {
			return new WP_Error( 'gshoping_shipment_status_invalid', __( 'Choose a valid shipment status.', 'gshoping' ) );
		}

		$carrier = isset( $input['carrier'] ) ? sanitize_text_field( $input['carrier'] ) : '';
		$carrier = substr( $carrier, 0, 100 );
		$tracking_number = isset( $input['tracking_number'] ) ? sanitize_text_field( $input['tracking_number'] ) : '';
		$tracking_number = substr( $tracking_number, 0, 120 );
		$tracking_url = isset( $input['tracking_url'] ) ? esc_url_raw( trim( $input['tracking_url'] ), array( 'http', 'https' ) ) : '';
		$note = isset( $input['note'] ) ? sanitize_textarea_field( $input['note'] ) : '';
		$note = substr( $note, 0, 500 );

		if ( in_array( $status, array( 'dispatched', 'in_transit', 'delivered', 'exception' ), true ) && '' === $tracking_number ) {
			return new WP_Error( 'gshoping_shipment_tracking_required', __( 'A tracking number is required after dispatch.', 'gshoping' ) );
		}
		if ( '' !== $tracking_url ) {
			$scheme = strtolower( (string) wp_parse_url( $tracking_url, PHP_URL_SCHEME ) );
			if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
				return new WP_Error( 'gshoping_shipment_url_invalid', __( 'Tracking URL must use HTTP or HTTPS.', 'gshoping' ) );
			}
		}

		$previous = self::get_shipment( $order );
		$shipment = array(
			'status'          => $status,
			'carrier'         => $carrier,
			'tracking_number' => $tracking_number,
			'tracking_url'    => $tracking_url,
			'note'            => $note,
		);
		$changed = false;
		foreach ( $shipment as $key => $value ) {
			if ( ! isset( $previous[ $key ] ) || $previous[ $key ] !== $value ) {
				$changed = true;
				break;
			}
		}
		if ( ! $changed ) {
			return $previous;
		}

		$shipment['updated_at'] = current_time( 'mysql', true );
		$shipment['updated_by'] = get_current_user_id();
		$order->update_meta_data( '_gshoping_shipment', $shipment );

		$history = $order->get_meta( '_gshoping_shipment_history', true );
		$history = is_array( $history ) ? $history : array();
		$history[] = array(
			'status'          => $status,
			'carrier'         => $carrier,
			'tracking_number' => $tracking_number,
			'note'            => $note,
			'changed_at'      => $shipment['updated_at'],
			'changed_by'      => get_current_user_id(),
		);
		$order->update_meta_data( '_gshoping_shipment_history', array_slice( $history, -50 ) );
		$order->save();

		if ( $changed ) {
			Gshoping_Audit::record(
				'shipment_updated',
				'order',
				$order->get_id(),
				array(
					'status'          => $status,
					'carrier'         => $carrier,
					'tracking_number' => $tracking_number,
				)
			);
		}
		return self::get_shipment( $order );
	}

	/**
	 * Register admin and customer-facing hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 30 );
		add_action( 'admin_post_gshoping_save_shipment', array( __CLASS__, 'handle_save' ) );
		add_action( 'woocommerce_order_details_after_order_table', array( __CLASS__, 'render_customer_tracking' ), 20 );
	}

	/**
	 * Add the fulfilment page below Gshoping.
	 */
	public static function menu() {
		add_submenu_page(
			'gshoping',
			__( 'Order fulfilment', 'gshoping' ),
			__( 'Order fulfilment', 'gshoping' ),
			'gshoping_manage_orders',
			'gshoping-fulfilment',
			array( __CLASS__, 'render_admin_page' )
		);
	}

	/**
	 * Handle a protected shipment update.
	 */
	public static function handle_save() {
		if ( ! current_user_can( 'gshoping_manage_orders' ) ) {
			wp_die( esc_html__( 'You do not have permission to update shipments.', 'gshoping' ), '', array( 'response' => 403 ) );
		}
		if ( ! class_exists( 'WooCommerce' ) ) {
			wp_die( esc_html__( 'WooCommerce must be active to manage shipments.', 'gshoping' ) );
		}
		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;
		check_admin_referer( 'gshoping_save_shipment_' . $order_id );
		$input = array(
			'status'          => isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : '',
			'carrier'         => isset( $_POST['carrier'] ) ? sanitize_text_field( wp_unslash( $_POST['carrier'] ) ) : '',
			'tracking_number' => isset( $_POST['tracking_number'] ) ? sanitize_text_field( wp_unslash( $_POST['tracking_number'] ) ) : '',
			'tracking_url'    => isset( $_POST['tracking_url'] ) ? esc_url_raw( wp_unslash( $_POST['tracking_url'] ), array( 'http', 'https' ) ) : '',
			'note'            => isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '',
		);
		$result = self::save_shipment( $order_id, $input );
		$redirect = add_query_arg(
			array(
				'page'       => 'gshoping-fulfilment',
				'order_id'   => $order_id,
				'shipment'   => is_wp_error( $result ) ? 'error' : 'saved',
				'error_code' => is_wp_error( $result ) ? $result->get_error_code() : '',
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Render order selection, shipment editor and recent orders.
	 */
	public static function render_admin_page() {
		if ( ! current_user_can( 'gshoping_manage_orders' ) ) {
			wp_die( esc_html__( 'You do not have permission to view order fulfilment.', 'gshoping' ) );
		}
		if ( ! class_exists( 'WooCommerce' ) ) {
			wp_die( esc_html__( 'WooCommerce must be active to manage shipments.', 'gshoping' ) );
		}
		$selected_id = isset( $_GET['order_id'] ) ? absint( wp_unslash( $_GET['order_id'] ) ) : 0;
		$selected = $selected_id ? wc_get_order( $selected_id ) : false;
		$orders = wc_get_orders(
			array(
				'limit'   => 30,
				'orderby' => 'date',
				'order'   => 'DESC',
				'status'  => array_keys( wc_get_order_statuses() ),
				'return'  => 'objects',
			)
		);
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Order fulfilment', 'gshoping' ); ?></h1>
			<p><?php echo esc_html__( 'Record packing, dispatch and delivery progress. Shipment data is stored on the WooCommerce order and shown to the customer in their order details.', 'gshoping' ); ?></p>
			<?php if ( isset( $_GET['shipment'] ) && 'saved' === sanitize_key( wp_unslash( $_GET['shipment'] ) ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html__( 'Shipment information saved.', 'gshoping' ); ?></p></div>
			<?php elseif ( isset( $_GET['shipment'] ) && 'error' === sanitize_key( wp_unslash( $_GET['shipment'] ) ) ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html__( 'Shipment could not be saved. Check the order, status and tracking number.', 'gshoping' ); ?></p></div>
			<?php endif; ?>
			<?php if ( $selected ) : ?>
				<?php $shipment = self::get_shipment( $selected ); ?>
				<?php /* translators: %s: WooCommerce order number. */ ?>
				<h2><?php echo esc_html( sprintf( __( 'Update order #%s', 'gshoping' ), $selected->get_order_number() ) ); ?></h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="gshoping_save_shipment">
					<input type="hidden" name="order_id" value="<?php echo esc_attr( $selected_id ); ?>">
					<?php wp_nonce_field( 'gshoping_save_shipment_' . $selected_id ); ?>
					<table class="form-table">
						<tbody>
							<tr>
								<th><label for="gshoping-shipment-status"><?php echo esc_html__( 'Shipment status', 'gshoping' ); ?></label></th>
								<td>
									<select id="gshoping-shipment-status" name="status">
										<?php foreach ( self::statuses() as $key => $label ) : ?>
											<option value="<?php echo esc_attr( $key ); ?>" <?php selected( isset( $shipment['status'] ) ? $shipment['status'] : 'pending', $key ); ?>><?php echo esc_html( $label ); ?></option>
										<?php endforeach; ?>
									</select>
								</td>
							</tr>
							<tr>
								<th><label for="gshoping-shipment-carrier"><?php echo esc_html__( 'Delivery company', 'gshoping' ); ?></label></th>
								<td><input class="regular-text" id="gshoping-shipment-carrier" name="carrier" value="<?php echo esc_attr( isset( $shipment['carrier'] ) ? $shipment['carrier'] : '' ); ?>" maxlength="100"></td>
							</tr>
							<tr>
								<th><label for="gshoping-shipment-number"><?php echo esc_html__( 'Tracking number', 'gshoping' ); ?></label></th>
								<td><input class="regular-text" id="gshoping-shipment-number" name="tracking_number" value="<?php echo esc_attr( isset( $shipment['tracking_number'] ) ? $shipment['tracking_number'] : '' ); ?>" maxlength="120"></td>
							</tr>
							<tr>
								<th><label for="gshoping-shipment-url"><?php echo esc_html__( 'Tracking website URL', 'gshoping' ); ?></label></th>
								<td><input class="regular-text" type="url" id="gshoping-shipment-url" name="tracking_url" value="<?php echo esc_attr( isset( $shipment['tracking_url'] ) ? $shipment['tracking_url'] : '' ); ?>" placeholder="https://"></td>
							</tr>
							<tr>
								<th><label for="gshoping-shipment-note"><?php echo esc_html__( 'Customer-visible update', 'gshoping' ); ?></label></th>
								<td><textarea class="large-text" rows="3" id="gshoping-shipment-note" name="note" maxlength="500"><?php echo esc_textarea( isset( $shipment['note'] ) ? $shipment['note'] : '' ); ?></textarea></td>
							</tr>
						</tbody>
					</table>
					<?php submit_button( __( 'Save shipment update', 'gshoping' ) ); ?>
				</form>
				<?php $history = $selected->get_meta( '_gshoping_shipment_history', true ); ?>
				<?php if ( is_array( $history ) && ! empty( $history ) ) : ?>
					<h3><?php echo esc_html__( 'Shipment history', 'gshoping' ); ?></h3>
					<table class="widefat striped">
						<thead>
							<tr>
								<th><?php echo esc_html__( 'Date (UTC)', 'gshoping' ); ?></th>
								<th><?php echo esc_html__( 'Status', 'gshoping' ); ?></th>
								<th><?php echo esc_html__( 'Update', 'gshoping' ); ?></th>
							</tr>
						</thead>
						<tbody>
						<?php foreach ( array_reverse( $history ) as $event ) : ?>
							<?php $history_statuses = self::statuses(); ?>
							<tr>
								<td><?php echo esc_html( isset( $event['changed_at'] ) ? $event['changed_at'] : '' ); ?></td>
								<td><?php echo esc_html( isset( $history_statuses[ $event['status'] ] ) ? $history_statuses[ $event['status'] ] : '' ); ?></td>
								<td><?php echo esc_html( isset( $event['note'] ) ? $event['note'] : '' ); ?></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			<?php elseif ( $selected_id ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html__( 'Order not found.', 'gshoping' ); ?></p></div>
			<?php endif; ?>
			<h2><?php echo esc_html__( 'Recent orders', 'gshoping' ); ?></h2>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php echo esc_html__( 'Order', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Date', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Order status', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Shipment status', 'gshoping' ); ?></th>
						<th><?php echo esc_html__( 'Action', 'gshoping' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( $orders as $order ) : ?>
					<?php
					$current_shipment  = self::get_shipment( $order );
					$shipment_statuses = self::statuses();
					$current_status    = isset( $current_shipment['status'] ) ? $current_shipment['status'] : '';
					$manage_url        = add_query_arg(
						array(
							'page'     => 'gshoping-fulfilment',
							'order_id' => $order->get_id(),
						),
						admin_url( 'admin.php' )
					);
					?>
					<tr>
						<td><?php echo esc_html( '#' . $order->get_order_number() ); ?></td>
						<td><?php echo esc_html( $order->get_date_created() ? wc_format_datetime( $order->get_date_created() ) : '' ); ?></td>
						<td><?php echo esc_html( wc_get_order_status_name( $order->get_status() ) ); ?></td>
						<td><?php echo esc_html( isset( $shipment_statuses[ $current_status ] ) ? $shipment_statuses[ $current_status ] : __( 'Not updated', 'gshoping' ) ); ?></td>
						<td><a class="button button-small" href="<?php echo esc_url( $manage_url ); ?>"><?php echo esc_html__( 'Manage shipment', 'gshoping' ); ?></a></td>
					</tr>
				<?php endforeach; ?>
				<?php if ( empty( $orders ) ) : ?>
					<tr><td colspan="5"><?php echo esc_html__( 'No orders found.', 'gshoping' ); ?></td></tr>
				<?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Show tracking details only inside WooCommerce's authorized order view.
	 *
	 * @param WC_Order $order Current authorized order.
	 */
	public static function render_customer_tracking( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$shipment = self::get_shipment( $order );
		if ( empty( $shipment['status'] ) || ! isset( self::statuses()[ $shipment['status'] ] ) ) {
			return;
		}
		?>
		<section class="gshoping-shipment-tracking">
			<h2><?php echo esc_html__( 'Delivery updates', 'gshoping' ); ?></h2>
			<p><strong><?php echo esc_html__( 'Status:', 'gshoping' ); ?></strong> <?php echo esc_html( self::statuses()[ $shipment['status'] ] ); ?></p>
			<?php if ( ! empty( $shipment['carrier'] ) ) : ?>
				<p><strong><?php echo esc_html__( 'Delivery company:', 'gshoping' ); ?></strong> <?php echo esc_html( $shipment['carrier'] ); ?></p>
			<?php endif; ?>
			<?php if ( ! empty( $shipment['tracking_number'] ) ) : ?>
				<p><strong><?php echo esc_html__( 'Tracking number:', 'gshoping' ); ?></strong> <?php echo esc_html( $shipment['tracking_number'] ); ?></p>
			<?php endif; ?>
			<?php if ( ! empty( $shipment['tracking_url'] ) ) : ?>
				<p><a href="<?php echo esc_url( $shipment['tracking_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'Track this delivery', 'gshoping' ); ?></a></p>
			<?php endif; ?>
			<?php if ( ! empty( $shipment['note'] ) ) : ?>
				<p><?php echo esc_html( $shipment['note'] ); ?></p>
			<?php endif; ?>
			<?php
			$history = $order->get_meta( '_gshoping_shipment_history', true );
			if ( is_array( $history ) && ! empty( $history ) ) :
				$history_statuses = self::statuses();
				?>
				<h3><?php echo esc_html__( 'Delivery history', 'gshoping' ); ?></h3>
				<ol class="gshoping-shipment-tracking__history">
					<?php foreach ( $history as $event ) : ?>
						<?php
						$event_status = isset( $event['status'] ) ? $event['status'] : '';
						if ( ! isset( $history_statuses[ $event_status ] ) ) {
							continue;
						}
						$event_date = isset( $event['changed_at'] ) ? $event['changed_at'] : '';
						?>
						<li>
							<strong><?php echo esc_html( $history_statuses[ $event_status ] ); ?></strong>
							<?php if ( $event_date ) : ?>
								<time datetime="<?php echo esc_attr( $event_date ); ?>"><?php echo esc_html( $event_date ); ?></time>
							<?php endif; ?>
							<?php if ( ! empty( $event['note'] ) ) : ?>
								<p><?php echo esc_html( $event['note'] ); ?></p>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ol>
			<?php endif; ?>
		</section>
		<?php
	}
}
