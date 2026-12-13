<?php
/**
 * WooCommerce product catalogue extensions.
 *
 * WooCommerce remains the canonical owner of products, categories and SKUs.
 * Gshoping adds a product-brand taxonomy, unique barcode and private cost-price fields.
 *
 * @package Gshoping
 */

defined( 'ABSPATH' ) || exit;

/**
 * Adds catalogue features without duplicating WooCommerce product records.
 */
final class Gshoping_Catalogue {
	/**
	 * Register catalogue hooks.
	 */
	public static function init() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		add_action( 'init', array( __CLASS__, 'register_brand_taxonomy' ) );
		add_action( 'woocommerce_product_options_inventory_product_data', array( __CLASS__, 'render_barcode_field' ) );
		add_action( 'woocommerce_product_options_pricing', array( __CLASS__, 'render_cost_price_field' ) );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'save_barcode' ) );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'save_cost_price' ) );
	}

	/**
	 * Register the product brand taxonomy.
	 */
	public static function register_brand_taxonomy() {
		$labels = array(
			'name'          => __( 'Brands', 'gshoping' ),
			'singular_name' => __( 'Brand', 'gshoping' ),
			'search_items'  => __( 'Search brands', 'gshoping' ),
			'all_items'     => __( 'All brands', 'gshoping' ),
			'edit_item'     => __( 'Edit brand', 'gshoping' ),
			'update_item'   => __( 'Update brand', 'gshoping' ),
			'add_new_item'  => __( 'Add new brand', 'gshoping' ),
			'new_item_name' => __( 'New brand name', 'gshoping' ),
			'menu_name'     => __( 'Brands', 'gshoping' ),
		);

		register_taxonomy(
			'product_brand',
			array( 'product' ),
			array(
				'hierarchical'      => false,
				'labels'            => $labels,
				'show_ui'           => true,
				'show_admin_column' => true,
				'show_in_rest'      => true,
				'public'            => false,
				'query_var'         => false,
				'rewrite'           => false,
			)
		);
	}

	/**
	 * Render the barcode input in product inventory data.
	 */
	public static function render_barcode_field() {
		global $product_object;

		woocommerce_wp_text_input(
			array(
				'id'          => '_gshoping_barcode',
				'label'       => __( 'Barcode', 'gshoping' ),
				'description' => __( 'Enter a unique barcode for this product. Leave blank if not available.', 'gshoping' ),
				'desc_tip'    => true,
				'value'       => $product_object ? $product_object->get_meta( '_gshoping_barcode', true ) : '',
			)
		);
	}

	/**
	 * Render an internal cost-price field in the product pricing panel.
	 *
	 * The underscored meta key is private and is not registered for public REST output.
	 */
	public static function render_cost_price_field() {
		global $product_object;

		woocommerce_wp_text_input(
			array(
				'id'                => '_gshoping_cost_price',
				'label'             => __( 'Cost price (internal)', 'gshoping' ),
				'description'       => __( 'Internal purchase cost. This value is not shown to customers.', 'gshoping' ),
				'desc_tip'          => true,
				'type'              => 'text',
				'data_type'         => 'price',
				'value'             => $product_object ? $product_object->get_meta( '_gshoping_cost_price', true ) : '',
				'custom_attributes' => array(
					'inputmode'     => 'decimal',
					'autocomplete'  => 'off',
				),
			)
		);
	}

	/**
	 * Validate and save the private internal cost price.
	 *
	 * @param WC_Product $product Product being saved.
	 */
	public static function save_cost_price( $product ) {
		if ( ! is_a( $product, 'WC_Product' ) || ! isset( $_POST['_gshoping_cost_price'], $_POST['woocommerce_meta_nonce'] ) ) {
			return;
		}

		// Verify the WooCommerce product editor nonce and edit permission.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce values must be unslashed before verification, not sanitized.
		if ( ! wp_verify_nonce( wp_unslash( $_POST['woocommerce_meta_nonce'] ), 'woocommerce_save_data' ) || ! current_user_can( 'edit_post', $product->get_id() ) ) {
			return;
		}

		$raw_cost = sanitize_text_field( wp_unslash( $_POST['_gshoping_cost_price'] ) );
		$raw_cost = trim( $raw_cost );

		if ( '' === $raw_cost ) {
			$product->delete_meta_data( '_gshoping_cost_price' );
			return;
		}

		$cost = wc_format_decimal( $raw_cost );

		if ( '' === $cost || ! is_numeric( $cost ) || (float) $cost < 0 || strlen( (string) $cost ) > 30 ) {
			WC_Admin_Meta_Boxes::add_error( __( 'Cost price must be a valid non-negative amount.', 'gshoping' ) );
			return;
		}

		$product->update_meta_data( '_gshoping_cost_price', $cost );
	}

	/**
	 * Validate and save the unique product barcode.
	 *
	 * @param WC_Product $product Product being saved.
	 */
	public static function save_barcode( $product ) {
		if ( ! is_a( $product, 'WC_Product' ) || ! isset( $_POST['_gshoping_barcode'], $_POST['woocommerce_meta_nonce'] ) ) {
			return;
		}

		// Verify the WooCommerce product editor nonce and edit permission.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce values must be unslashed before verification, not sanitized.
		if ( ! wp_verify_nonce( wp_unslash( $_POST['woocommerce_meta_nonce'] ), 'woocommerce_save_data' ) || ! current_user_can( 'edit_post', $product->get_id() ) ) {
			return;
		}

		$barcode = sanitize_text_field( wp_unslash( $_POST['_gshoping_barcode'] ) );
		$barcode = trim( $barcode );

		if ( '' === $barcode ) {
			$product->delete_meta_data( '_gshoping_barcode' );
			return;
		}

		if ( strlen( $barcode ) > 100 ) {
			WC_Admin_Meta_Boxes::add_error( __( 'Barcode must not exceed 100 characters.', 'gshoping' ) );
			return;
		}

		$matches = wc_get_products(
			array(
				'limit'      => 1,
				'return'     => 'ids',
				'status'     => array( 'publish', 'private', 'draft', 'pending' ),
				'exclude'    => array( $product->get_id() ),
				'meta_query' => array(
					array(
						'key'     => '_gshoping_barcode',
						'value'   => $barcode,
						'compare' => '=',
					),
				),
			)
		);

		if ( ! empty( $matches ) ) {
			WC_Admin_Meta_Boxes::add_error( __( 'This barcode is already assigned to another product.', 'gshoping' ) );
			return;
		}

		$product->update_meta_data( '_gshoping_barcode', $barcode );
	}
}
