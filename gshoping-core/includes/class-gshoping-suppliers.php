<?php
/**
 * Supplier directory and contact management.
 *
 * @package Gshoping
 */

defined( 'ABSPATH' ) || exit;

/**
 * Manages supplier master records used by purchasing workflows.
 */
final class Gshoping_Suppliers {
	/**
	 * Register supplier administration routes.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_gshoping_save_supplier', array( __CLASS__, 'handle_save' ) );
	}

	/**
	 * Register the supplier page under Gshoping.
	 */
	public static function menu() {
		add_submenu_page(
			'gshoping',
			__( 'Suppliers', 'gshoping' ),
			__( 'Suppliers', 'gshoping' ),
			'gshoping_manage_purchases',
			'gshoping-suppliers',
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Validate and save one supplier record.
	 *
	 * @param array $input Submitted supplier fields.
	 * @param int   $supplier_id Existing supplier ID, or zero for a new record.
	 * @return int|WP_Error
	 */
	public static function save_supplier( $input, $supplier_id = 0 ) {
		if ( ! current_user_can( 'gshoping_manage_purchases' ) ) {
			return new WP_Error( 'gshoping_supplier_forbidden', __( 'You do not have permission to manage suppliers.', 'gshoping' ) );
		}

		$name = isset( $input['name'] ) ? sanitize_text_field( wp_unslash( $input['name'] ) ) : '';
		$name = trim( $name );
		if ( '' === $name || strlen( $name ) > 190 ) {
			return new WP_Error( 'gshoping_supplier_name_required', __( 'Enter a supplier name of no more than 190 characters.', 'gshoping' ) );
		}

		$raw_email = isset( $input['email'] ) ? trim( (string) wp_unslash( $input['email'] ) ) : '';
		$email = '' !== $raw_email ? sanitize_email( $raw_email ) : '';
		if ( '' !== $raw_email && ( '' === $email || ! is_email( $email ) ) ) {
			return new WP_Error( 'gshoping_supplier_email_invalid', __( 'Enter a valid supplier email address.', 'gshoping' ) );
		}

		$data = array(
			'name'           => $name,
			'contact_person' => isset( $input['contact_person'] ) ? sanitize_text_field( wp_unslash( $input['contact_person'] ) ) : '',
			'phone'          => isset( $input['phone'] ) ? sanitize_text_field( wp_unslash( $input['phone'] ) ) : '',
			'email'          => $email,
			'tax_id'         => isset( $input['tax_id'] ) ? sanitize_text_field( wp_unslash( $input['tax_id'] ) ) : '',
			'address'        => isset( $input['address'] ) ? sanitize_textarea_field( wp_unslash( $input['address'] ) ) : '',
			'notes'          => isset( $input['notes'] ) ? sanitize_textarea_field( wp_unslash( $input['notes'] ) ) : '',
			'is_active'      => empty( $input['is_active'] ) ? 0 : 1,
			'updated_at'     => current_time( 'mysql', true ),
		);

		global $wpdb;
		$table = $wpdb->prefix . 'gshoping_suppliers';
		$supplier_id = absint( $supplier_id );

		if ( $supplier_id ) {
			$existing = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %d', $table, $supplier_id ) );
			if ( ! $existing ) {
				return new WP_Error( 'gshoping_supplier_not_found', __( 'The supplier record was not found.', 'gshoping' ) );
			}
			$updated = $wpdb->update( $table, $data, array( 'id' => $supplier_id ), array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s' ), array( '%d' ) );
			if ( false === $updated ) {
				return new WP_Error( 'gshoping_supplier_update_failed', __( 'The supplier could not be updated.', 'gshoping' ) );
			}
			$action = 'supplier_updated';
		} else {
			$data['created_at'] = current_time( 'mysql', true );
			$inserted = $wpdb->insert( $table, $data, array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s' ) );
			if ( false === $inserted ) {
				return new WP_Error( 'gshoping_supplier_create_failed', __( 'The supplier could not be saved.', 'gshoping' ) );
			}
			$supplier_id = (int) $wpdb->insert_id;
			$action = 'supplier_created';
		}

		Gshoping_Audit::record( $action, 'supplier', $supplier_id, array( 'active' => (bool) $data['is_active'] ) );
		return $supplier_id;
	}

	/**
	 * Handle a supplier form submission.
	 */
	public static function handle_save() {
		if ( ! current_user_can( 'gshoping_manage_purchases' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage suppliers.', 'gshoping' ) );
		}
		check_admin_referer( 'gshoping_save_supplier' );
		$supplier_id = isset( $_POST['supplier_id'] ) ? absint( wp_unslash( $_POST['supplier_id'] ) ) : 0;
		$result = self::save_supplier( $_POST, $supplier_id );
		$status = is_wp_error( $result ) ? 'error' : 'saved';
		$url = add_query_arg(
			array(
				'page' => 'gshoping-suppliers',
				'supplier_result' => $status,
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Render supplier form and supplier directory.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'gshoping_manage_purchases' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage suppliers.', 'gshoping' ) );
		}

		global $wpdb;
		$table = $wpdb->prefix . 'gshoping_suppliers';
		$edit_id = isset( $_GET['edit_supplier'] ) ? absint( $_GET['edit_supplier'] ) : 0;
		$supplier = $edit_id ? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table, $edit_id ), ARRAY_A ) : array();
		if ( ! is_array( $supplier ) ) {
			$supplier = array();
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table identifier is derived from the trusted WordPress prefix.
		$suppliers = $wpdb->get_results(
			"SELECT id, name, contact_person, phone, email, tax_id, is_active FROM {$table} ORDER BY name ASC LIMIT 500"
		);
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Suppliers', 'gshoping' ); ?></h1>
			<p><?php echo esc_html__( 'Maintain supplier contact and tax reference details for purchase records. Supplier records are archived rather than deleted.', 'gshoping' ); ?></p>
			<?php if ( isset( $_GET['supplier_result'] ) && 'saved' === sanitize_key( wp_unslash( $_GET['supplier_result'] ) ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html__( 'Supplier record saved.', 'gshoping' ); ?></p></div>
			<?php elseif ( isset( $_GET['supplier_result'] ) && 'error' === sanitize_key( wp_unslash( $_GET['supplier_result'] ) ) ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html__( 'Supplier could not be saved. Check the required name and email address.', 'gshoping' ); ?></p></div>
			<?php endif; ?>
			<h2><?php echo $edit_id ? esc_html__( 'Edit supplier', 'gshoping' ) : esc_html__( 'Add supplier', 'gshoping' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="gshoping_save_supplier">
				<input type="hidden" name="supplier_id" value="<?php echo esc_attr( $edit_id ); ?>">
				<?php wp_nonce_field( 'gshoping_save_supplier' ); ?>
				<table class="form-table" role="presentation"><tbody>
					<tr><th scope="row"><label for="gshoping_supplier_name"><?php echo esc_html__( 'Supplier name', 'gshoping' ); ?></label></th><td><input class="regular-text" required maxlength="190" id="gshoping_supplier_name" name="name" value="<?php echo esc_attr( isset( $supplier['name'] ) ? $supplier['name'] : '' ); ?>"></td></tr>
					<tr><th scope="row"><label for="gshoping_supplier_contact"><?php echo esc_html__( 'Contact person', 'gshoping' ); ?></label></th><td><input class="regular-text" id="gshoping_supplier_contact" name="contact_person" value="<?php echo esc_attr( isset( $supplier['contact_person'] ) ? $supplier['contact_person'] : '' ); ?>"></td></tr>
					<tr><th scope="row"><label for="gshoping_supplier_phone"><?php echo esc_html__( 'Phone', 'gshoping' ); ?></label></th><td><input class="regular-text" id="gshoping_supplier_phone" name="phone" value="<?php echo esc_attr( isset( $supplier['phone'] ) ? $supplier['phone'] : '' ); ?>"></td></tr>
					<tr><th scope="row"><label for="gshoping_supplier_email"><?php echo esc_html__( 'Email', 'gshoping' ); ?></label></th><td><input type="email" class="regular-text" id="gshoping_supplier_email" name="email" value="<?php echo esc_attr( isset( $supplier['email'] ) ? $supplier['email'] : '' ); ?>"></td></tr>
					<tr><th scope="row"><label for="gshoping_supplier_tax_id"><?php echo esc_html__( 'PAN / VAT number', 'gshoping' ); ?></label></th><td><input class="regular-text" id="gshoping_supplier_tax_id" name="tax_id" value="<?php echo esc_attr( isset( $supplier['tax_id'] ) ? $supplier['tax_id'] : '' ); ?>"></td></tr>
					<tr><th scope="row"><label for="gshoping_supplier_address"><?php echo esc_html__( 'Address', 'gshoping' ); ?></label></th><td><textarea class="large-text" rows="2" id="gshoping_supplier_address" name="address"><?php echo esc_textarea( isset( $supplier['address'] ) ? $supplier['address'] : '' ); ?></textarea></td></tr>
					<tr><th scope="row"><label for="gshoping_supplier_notes"><?php echo esc_html__( 'Notes', 'gshoping' ); ?></label></th><td><textarea class="large-text" rows="2" id="gshoping_supplier_notes" name="notes"><?php echo esc_textarea( isset( $supplier['notes'] ) ? $supplier['notes'] : '' ); ?></textarea></td></tr>
					<tr><th scope="row"><?php echo esc_html__( 'Status', 'gshoping' ); ?></th><td><label><input type="checkbox" name="is_active" value="1" <?php checked( ! isset( $supplier['is_active'] ) || $supplier['is_active'] ); ?>> <?php echo esc_html__( 'Active supplier', 'gshoping' ); ?></label></td></tr>
				</tbody></table>
				<?php submit_button( __( 'Save supplier', 'gshoping' ) ); ?>
			</form>
			<h2><?php echo esc_html__( 'Supplier directory', 'gshoping' ); ?></h2>
			<table class="widefat striped"><thead><tr>
				<th><?php echo esc_html__( 'Supplier', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Contact person', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Phone', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Email', 'gshoping' ); ?></th><th><?php echo esc_html__( 'PAN / VAT', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Status', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Action', 'gshoping' ); ?></th>
			</tr></thead><tbody>
			<?php if ( empty( $suppliers ) ) : ?>
				<tr><td colspan="7"><?php echo esc_html__( 'No suppliers have been added yet.', 'gshoping' ); ?></td></tr>
			<?php else : ?>
				<?php foreach ( $suppliers as $row ) : ?>
				<tr>
					<td><?php echo esc_html( $row->name ); ?></td><td><?php echo esc_html( $row->contact_person ); ?></td><td><?php echo esc_html( $row->phone ); ?></td><td><?php echo esc_html( $row->email ); ?></td><td><?php echo esc_html( $row->tax_id ); ?></td><td><?php echo esc_html( $row->is_active ? __( 'Active', 'gshoping' ) : __( 'Archived', 'gshoping' ) ); ?></td>
					<td>
						<a href="<?php
							$edit_url = add_query_arg(
								array(
									'page'          => 'gshoping-suppliers',
									'edit_supplier' => $row->id,
								),
								admin_url( 'admin.php' )
							);
							echo esc_url( $edit_url );
						?>"><?php echo esc_html__( 'Edit', 'gshoping' ); ?></a>
					</td>
				</tr>
				<?php endforeach; ?>
			<?php endif; ?>
			</tbody></table>
		</div>
		<?php
	}
}
