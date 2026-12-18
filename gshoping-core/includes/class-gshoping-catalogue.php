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
	 * Barcode locks held while WooCommerce persists product objects.
	 *
	 * @var array<string,string>
	 */
	private static $barcode_save_locks = array();
	/**
	 * Translate commonly used catalogue labels for Nepali-admin sites.
	 *
	 * English remains the source language; other locales use WordPress translation packs.
	 *
	 * @param string $translation Translated text supplied by WordPress.
	 * @param string $text        Original source text.
	 * @param string $domain      Text domain.
	 * @return string
	 */
	public static function translate_nepali_catalogue_labels( $translation, $text, $domain ) {
		if ( 'gshoping' !== $domain || ! function_exists( 'get_locale' ) || 'ne_NP' !== get_locale() ) {
			return $translation;
		}

		$labels = array(
			'Barcode' => 'बारकोड',
			'Unit' => 'एकाइ',
			'All units' => 'सबै एकाइ',
			'All brands' => 'सबै ब्रान्ड',
			'Brands' => 'ब्रान्डहरू',
			'Brand' => 'ब्रान्ड',
			'Search brands' => 'ब्रान्ड खोज्नुहोस्',
			'Edit brand' => 'ब्रान्ड सम्पादन गर्नुहोस्',
			'Update brand' => 'ब्रान्ड अद्यावधिक गर्नुहोस्',
			'Add new brand' => 'नयाँ ब्रान्ड थप्नुहोस्',
			'New brand name' => 'नयाँ ब्रान्डको नाम',
			'Unit of measure' => 'मापन एकाइ',
			'Piece (pcs)' => 'थान (pcs)',
			'Kilogram (kg)' => 'किलोग्राम (kg)',
			'Gram (g)' => 'ग्राम (g)',
			'Litre (L)' => 'लिटर (L)',
			'Millilitre (ml)' => 'मिलिलिटर (ml)',
			'Metre (m)' => 'मिटर (m)',
			'Centimetre (cm)' => 'सेन्टिमिटर (cm)',
			'Pack' => 'प्याकेट',
			'Box' => 'बक्स',
			'Dozen' => 'दर्जन',
			'Cost price (internal)' => 'लागत मूल्य (आन्तरिक)',
			'Enter a unique barcode for this product. Leave blank if not available.' => 'यस सामानको छुट्टै बारकोड राख्नुहोस्। उपलब्ध नभए खाली छोड्नुहोस्।',
			'Choose the unit used when counting or selling this product.' => 'सामान गन्दा वा बिक्री गर्दा प्रयोग हुने एकाइ छान्नुहोस्।',
			'Internal purchase cost. This value is not shown to customers.' => 'आन्तरिक खरिद लागत। यो मूल्य ग्राहकलाई देखाइँदैन।',
			'Gshoping Barcode' => 'Gshoping बारकोड',
			'Gshoping Unit' => 'Gshoping एकाइ',
			'Gshoping Brand' => 'Gshoping ब्रान्ड',
			'Gshoping Internal Cost Price' => 'Gshoping आन्तरिक लागत मूल्य',
			'Please select a supported unit of measure.' => 'कृपया उपलब्ध मापन एकाइ छान्नुहोस्।',
			'Internal purchase cost for this variation. Not shown to customers.' => 'यस भेरिएसनको आन्तरिक खरिद लागत। ग्राहकलाई देखाइँदैन।',
			'Variation cost price must be a valid non-negative amount.' => 'भेरिएसनको लागत मूल्य शून्य वा सोभन्दा बढी मान्य रकम हुनुपर्छ।',
			'Cost price must be a valid non-negative amount.' => 'लागत मूल्य शून्य वा सोभन्दा बढी मान्य रकम हुनुपर्छ।',
			'Barcode must not exceed 100 characters.' => 'बारकोड १०० अक्षरभन्दा लामो हुनु हुँदैन।',
			'This barcode is already assigned to another product.' => 'यो बारकोड अर्को सामानमा पहिले नै प्रयोग भएको छ।',
		);

		return isset( $labels[ $text ] ) ? $labels[ $text ] : $translation;
	}


	/**
	 * Register catalogue hooks.
	 */
	public static function init() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		add_action( 'init', array( __CLASS__, 'register_brand_taxonomy' ) );
		add_filter( 'gettext', array( __CLASS__, 'translate_nepali_catalogue_labels' ), 10, 3 );
		add_action( 'woocommerce_product_options_inventory_product_data', array( __CLASS__, 'render_barcode_field' ) );
		add_action( 'woocommerce_product_options_inventory_product_data', array( __CLASS__, 'render_unit_field' ) );
		add_action( 'woocommerce_product_options_pricing', array( __CLASS__, 'render_cost_price_field' ) );
		add_action( 'woocommerce_variation_options_pricing', array( __CLASS__, 'render_variation_cost_price_field' ), 10, 3 );
		add_action( 'woocommerce_save_product_variation', array( __CLASS__, 'save_variation_cost_price' ), 10, 2 );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'save_barcode' ) );
		add_action( 'woocommerce_before_product_object_save', array( __CLASS__, 'lock_barcode_for_save' ), 10, 2 );
		add_action( 'woocommerce_after_product_object_save', array( __CLASS__, 'release_barcode_save_lock' ), 10, 2 );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'save_unit' ) );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'save_cost_price' ) );
		add_filter( 'manage_edit-product_columns', array( __CLASS__, 'add_catalogue_columns' ), 20 );
		add_action( 'manage_product_posts_custom_column', array( __CLASS__, 'render_catalogue_column' ), 10, 2 );
		add_action( 'restrict_manage_posts', array( __CLASS__, 'render_catalogue_filters' ) );
		add_action( 'pre_get_posts', array( __CLASS__, 'apply_catalogue_filters' ) );
		add_filter( 'posts_search', array( __CLASS__, 'search_by_barcode' ), 10, 2 );
		add_filter( 'woocommerce_product_export_column_names', array( __CLASS__, 'add_csv_columns' ) );
		add_filter( 'woocommerce_product_export_product_default_columns', array( __CLASS__, 'add_csv_columns' ) );
		add_filter( 'woocommerce_csv_product_import_mapping_options', array( __CLASS__, 'add_csv_columns' ) );
		add_filter( 'woocommerce_csv_product_import_mapping_default_columns', array( __CLASS__, 'add_csv_mapping' ) );
		add_filter( 'woocommerce_product_export_product_column_gshoping_barcode', array( __CLASS__, 'export_barcode' ), 10, 2 );
		add_filter( 'woocommerce_product_export_product_column_gshoping_unit', array( __CLASS__, 'export_unit' ), 10, 2 );
		add_filter( 'woocommerce_product_export_product_column_gshoping_cost_price', array( __CLASS__, 'export_cost_price' ), 10, 2 );
		add_filter( 'woocommerce_product_export_product_column_gshoping_brand', array( __CLASS__, 'export_brand' ), 10, 2 );
		add_filter( 'woocommerce_product_import_inserted_product_object', array( __CLASS__, 'import_csv_product' ), 10, 2 );
	}


	/**
	 * Add operational catalogue columns to the WooCommerce product list.
	 *
	 * @param array $columns Existing list-table columns.
	 * @return array
	 */
	public static function add_catalogue_columns( $columns ) {
		$columns['gshoping_barcode'] = __( 'Barcode', 'gshoping' );
		$columns['gshoping_unit']    = __( 'Unit', 'gshoping' );
		return $columns;
	}

	/**
	 * Render non-sensitive catalogue metadata in the product list.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Product ID.
	 */
	public static function render_catalogue_column( $column, $post_id ) {
		if ( ! in_array( $column, array( 'gshoping_barcode', 'gshoping_unit' ), true ) ) {
			return;
		}

		$product = wc_get_product( $post_id );
		if ( ! $product ) {
			return;
		}

		if ( 'gshoping_barcode' === $column ) {
			echo esc_html( $product->get_meta( '_gshoping_barcode', true ) );
			return;
		}

		$unit   = $product->get_meta( '_gshoping_unit', true );
		$units  = self::get_units();
		$label  = isset( $units[ $unit ] ) ? $units[ $unit ] : $units['piece'];
		echo esc_html( $label );
	}

	/**
	 * Render unit and brand filters on the WooCommerce product list screen.
	 */
	public static function render_catalogue_filters() {
		global $typenow;

		if ( 'product' !== $typenow ) {
			return;
		}

		$selected_unit = isset( $_GET['gshoping_unit'] ) ? sanitize_key( wp_unslash( $_GET['gshoping_unit'] ) ) : '';
		echo '<select name="gshoping_unit"><option value="">' . esc_html__( 'All units', 'gshoping' ) . '</option>';
		foreach ( self::get_units() as $unit => $label ) {
			echo '<option value="' . esc_attr( $unit ) . '"' . selected( $selected_unit, $unit, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';

		wp_dropdown_categories(
			array(
				'taxonomy'        => 'product_brand',
				'name'            => 'product_brand',
				'show_option_all' => __( 'All brands', 'gshoping' ),
				'hide_empty'      => false,
				'hierarchical'    => false,
				'selected'        => isset( $_GET['product_brand'] ) && is_scalar( $_GET['product_brand'] ) ? absint( $_GET['product_brand'] ) : 0,
				'value_field'     => 'term_id',
			)
		);
	}

	/**
	 * Apply the selected unit filter to the product list query.
	 *
	 * @param WP_Query $query Main query.
	 */
	public static function apply_catalogue_filters( $query ) {
		if ( ! is_admin() || ! is_a( $query, 'WP_Query' ) || ! $query->is_main_query() || 'product' !== $query->get( 'post_type' ) ) {
			return;
		}

		if ( isset( $_GET['gshoping_unit'] ) ) {
			$unit  = sanitize_key( wp_unslash( $_GET['gshoping_unit'] ) );
			$units = self::get_units();
			if ( array_key_exists( $unit, $units ) ) {
				$query->set(
					'meta_query',
					array_merge(
						(array) $query->get( 'meta_query' ),
						array(
							array(
								'key'   => '_gshoping_unit',
								'value' => $unit,
							),
						)
					)
				);
			}
		}

		if ( isset( $_GET['product_brand'] ) && absint( $_GET['product_brand'] ) > 0 ) {
			$query->set(
				'tax_query',
				array_merge(
					(array) $query->get( 'tax_query' ),
					array(
						array(
							'taxonomy' => 'product_brand',
							'field'    => 'term_id',
							'terms'    => absint( $_GET['product_brand'] ),
						),
					)
				)
			);
		}
	}

	/**
	 * Extend the native product search to include barcode matches.
	 *
	 * @param string   $search Search SQL.
	 * @param WP_Query $query  Search query.
	 * @return string
	 */
	public static function search_by_barcode( $search, $query ) {
		global $wpdb;

		if ( ! is_admin() || ! is_a( $query, 'WP_Query' ) || ! $query->is_main_query() || 'product' !== $query->get( 'post_type' ) || ! $query->is_search() ) {
			return $search;
		}

		$term = trim( sanitize_text_field( wp_unslash( $query->get( 's' ) ) ) );
		if ( '' === $term ) {
			return $search;
		}

		$like = '%' . $wpdb->esc_like( $term ) . '%';
		$barcode_clause = $wpdb->prepare(
			"EXISTS (SELECT 1 FROM {$wpdb->postmeta} AS gshoping_barcode_meta WHERE gshoping_barcode_meta.post_id = {$wpdb->posts}.ID AND gshoping_barcode_meta.meta_key = '_gshoping_barcode' AND gshoping_barcode_meta.meta_value LIKE %s)",
			$like
		);
		$search = preg_replace( '/^\\s*AND\\s*/', '', $search );
		$search = ' AND (' . $search . ' OR ' . $barcode_clause . ')';

		return $search;
	}

	/**
	 * Register Gshoping fields in WooCommerce's native CSV importer/exporter.
	 *
	 * Cost price is included only for users allowed to manage WooCommerce.
	 *
	 * @param array $columns Existing CSV columns.
	 * @return array
	 */
	public static function add_csv_columns( $columns ) {
		$columns['gshoping_barcode'] = __( 'Gshoping Barcode', 'gshoping' );
		$columns['gshoping_unit'] = __( 'Gshoping Unit', 'gshoping' );
		$columns['gshoping_brand'] = __( 'Gshoping Brand', 'gshoping' );
		if ( current_user_can( 'manage_woocommerce' ) ) {
			$columns['gshoping_cost_price'] = __( 'Gshoping Internal Cost Price', 'gshoping' );
		}
		return $columns;
	}

	/**
	 * Add human-readable default CSV headings to the importer mapping.
	 *
	 * @param array $mapping Existing mappings.
	 * @return array
	 */
	public static function add_csv_mapping( $mapping ) {
		$mapping[ __( 'Gshoping Barcode', 'gshoping' ) ] = 'gshoping_barcode';
		$mapping[ __( 'Gshoping Unit', 'gshoping' ) ] = 'gshoping_unit';
		$mapping[ __( 'Gshoping Brand', 'gshoping' ) ] = 'gshoping_brand';
		$mapping[ __( 'Gshoping Internal Cost Price', 'gshoping' ) ] = 'gshoping_cost_price';
		return $mapping;
	}

	/**
	 * Export a product barcode.
	 *
	 * @param string     $value   Existing export value.
	 * @param WC_Product $product Product being exported.
	 * @return string
	 */
	public static function export_barcode( $value, $product ) {
		return $product->get_meta( '_gshoping_barcode', true );
	}

	/**
	 * Export a product unit.
	 *
	 * @param string     $value   Existing export value.
	 * @param WC_Product $product Product being exported.
	 * @return string
	 */
	public static function export_unit( $value, $product ) {
		return $product->get_meta( '_gshoping_unit', true );
	}

	/**
	 * Export private cost price only to privileged WooCommerce managers.
	 *
	 * @param string     $value   Existing export value.
	 * @param WC_Product $product Product being exported.
	 * @return string
	 */
	public static function export_cost_price( $value, $product ) {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return '';
		}
		return $product->get_meta( '_gshoping_cost_price', true );
	}

	/**
	 * Export assigned brand names.
	 *
	 * @param string     $value   Existing export value.
	 * @param WC_Product $product Product being exported.
	 * @return string
	 */
	public static function export_brand( $value, $product ) {
		$terms = wp_get_post_terms( $product->get_id(), 'product_brand', array( 'fields' => 'names' ) );
		return is_wp_error( $terms ) ? '' : implode( ', ', $terms );
	}

	/**
	 * Import Gshoping CSV fields after WooCommerce has created/updated the product.
	 *
	 * @param WC_Product $product Imported product.
	 * @param array      $data    Parsed CSV row.
	 * @return WC_Product
	 */
	public static function import_csv_product( $product, $data ) {
		if ( ! is_a( $product, 'WC_Product' ) || ! current_user_can( 'edit_post', $product->get_id() ) ) {
			return $product;
		}

		if ( isset( $data['gshoping_barcode'] ) ) {
			$barcode = trim( sanitize_text_field( $data['gshoping_barcode'] ) );
			if ( '' === $barcode ) {
				$product->delete_meta_data( '_gshoping_barcode' );
			} elseif ( strlen( $barcode ) <= 100 ) {
				if ( ! self::barcode_exists( $barcode, $product->get_id() ) ) {
					$product->update_meta_data( '_gshoping_barcode', $barcode );
				}
			}
		}

		if ( isset( $data['gshoping_unit'] ) ) {
			$unit = sanitize_key( $data['gshoping_unit'] );
			if ( array_key_exists( $unit, self::get_units() ) ) {
				$product->update_meta_data( '_gshoping_unit', $unit );
			}
		}

		if ( isset( $data['gshoping_cost_price'] ) && current_user_can( 'manage_woocommerce' ) ) {
			$raw_cost = trim( sanitize_text_field( $data['gshoping_cost_price'] ) );
			if ( '' === $raw_cost ) {
				$product->delete_meta_data( '_gshoping_cost_price' );
			} else {
				$cost = wc_format_decimal( $raw_cost );
				if ( '' !== $cost && is_numeric( $cost ) && (float) $cost >= 0 && strlen( (string) $cost ) <= 30 ) {
					$product->update_meta_data( '_gshoping_cost_price', $cost );
				}
			}
		}

		if ( isset( $data['gshoping_brand'] ) && current_user_can( 'manage_product_terms' ) ) {
			$brands = array_filter( array_map( 'sanitize_text_field', array_map( 'trim', explode( ',', $data['gshoping_brand'] ) ) ) );
			if ( function_exists( 'wp_set_object_terms' ) ) {
				wp_set_object_terms( $product->get_id(), $brands, 'product_brand', false );
			}
		}

		$product->save();
		return $product;
	}

	/**
	 * Lock a barcode across the uniqueness check and WooCommerce product save.
	 *
	 * @param WC_Product       $product Product being persisted.
	 * @param WC_Data_Store_WP $data_store WooCommerce product data store.
	 */
	public static function lock_barcode_for_save( $product, $data_store = null ) {
		global $wpdb;
		unset( $data_store );
		if ( ! is_a( $product, 'WC_Product' ) ) {
			return;
		}
		$barcode = trim( (string) $product->get_meta( '_gshoping_barcode', true ) );
		if ( '' === $barcode ) {
			return;
		}
		$lock_value = strtolower( remove_accents( $barcode ) );
		$lock_name = 'gshoping_barcode_' . substr( hash( 'sha256', $lock_value ), 0, 40 );
		$locked = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock_name ) );
		if ( '1' !== (string) $locked ) {
			self::restore_barcode_before_save( $product );
			if ( class_exists( 'WC_Admin_Meta_Boxes' ) ) {
				WC_Admin_Meta_Boxes::add_error( __( 'The barcode is being saved by another request. Try again.', 'gshoping' ) );
			}
			return;
		}
		if ( self::barcode_exists( $barcode, $product->get_id() ) ) {
			self::restore_barcode_before_save( $product );
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
			if ( class_exists( 'WC_Admin_Meta_Boxes' ) ) {
				WC_Admin_Meta_Boxes::add_error( __( 'This barcode is already assigned to another product.', 'gshoping' ) );
			}
			return;
		}
		self::$barcode_save_locks[ spl_object_hash( $product ) ] = $lock_name;
	}

	/**
	 * Release a barcode lock after WooCommerce has persisted the product.
	 *
	 * @param WC_Product       $product Product that was persisted.
	 * @param WC_Data_Store_WP $data_store WooCommerce product data store.
	 */
	public static function release_barcode_save_lock( $product, $data_store = null ) {
		global $wpdb;
		unset( $data_store );
		if ( ! is_a( $product, 'WC_Product' ) ) {
			return;
		}
		$key = spl_object_hash( $product );
		if ( ! isset( self::$barcode_save_locks[ $key ] ) ) {
			return;
		}
		$lock_name = self::$barcode_save_locks[ $key ];
		unset( self::$barcode_save_locks[ $key ] );
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
	}

	/**
	 * Restore the persisted barcode when a concurrent duplicate is detected.
	 *
	 * @param WC_Product $product Product being saved.
	 */
	private static function restore_barcode_before_save( $product ) {
		global $wpdb;
		$product_id = absint( $product->get_id() );
		if ( ! $product_id ) {
			$product->delete_meta_data( '_gshoping_barcode' );
			return;
		}
		$previous = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT meta_value FROM %i WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC LIMIT 1',
				$wpdb->postmeta,
				$product_id,
				'_gshoping_barcode'
			)
		);
		if ( null === $previous ) {
			$product->delete_meta_data( '_gshoping_barcode' );
			return;
		}
		$product->update_meta_data( '_gshoping_barcode', (string) $previous );
	}

	/**
	 * Check barcode uniqueness directly against WordPress product metadata.
	 *
	 * WooCommerce product queries do not consistently apply custom meta_query
	 * clauses across supported data stores, so use the canonical postmeta table.
	 *
	 * @param string $barcode Barcode to find.
	 * @param int    $exclude_product_id Product being saved.
	 * @return bool
	 */
	private static function barcode_exists( $barcode, $exclude_product_id ) {
		global $wpdb;

		$match = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT pm.meta_id FROM {$wpdb->postmeta} AS pm
				INNER JOIN {$wpdb->posts} AS p ON p.ID = pm.post_id
				WHERE pm.meta_key = %s
				AND pm.meta_value = %s
				AND p.post_type IN ('product', 'product_variation')
				AND p.post_status IN ('publish', 'private', 'draft', 'pending')
				AND p.ID <> %d
				LIMIT 1",
				'_gshoping_barcode',
				$barcode,
				absint( $exclude_product_id )
			)
		);

		return ! empty( $match );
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
	 * Return supported stock/selling units.
	 *
	 * @return array<string,string>
	 */
	private static function get_units() {
		return array(
			'piece'  => __( 'Piece (pcs)', 'gshoping' ),
			'kg'     => __( 'Kilogram (kg)', 'gshoping' ),
			'g'      => __( 'Gram (g)', 'gshoping' ),
			'l'      => __( 'Litre (L)', 'gshoping' ),
			'ml'     => __( 'Millilitre (ml)', 'gshoping' ),
			'm'      => __( 'Metre (m)', 'gshoping' ),
			'cm'     => __( 'Centimetre (cm)', 'gshoping' ),
			'pack'   => __( 'Pack', 'gshoping' ),
			'box'    => __( 'Box', 'gshoping' ),
			'dozen'  => __( 'Dozen', 'gshoping' ),
		);
	}

	/**
	 * Render the product unit selector in inventory data.
	 */
	public static function render_unit_field() {
		global $product_object;

		woocommerce_wp_select(
			array(
				'id'          => '_gshoping_unit',
				'label'       => __( 'Unit of measure', 'gshoping' ),
				'description' => __( 'Choose the unit used when counting or selling this product.', 'gshoping' ),
				'desc_tip'    => true,
				'value'       => $product_object ? $product_object->get_meta( '_gshoping_unit', true ) : 'piece',
				'options'     => self::get_units(),
			)
		);
	}

	/**
	 * Validate and save the product unit.
	 *
	 * @param WC_Product $product Product being saved.
	 */
	public static function save_unit( $product ) {
		if ( ! is_a( $product, 'WC_Product' ) || ! isset( $_POST['_gshoping_unit'], $_POST['woocommerce_meta_nonce'] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce values must be unslashed before verification, not sanitized.
		if ( ! wp_verify_nonce( wp_unslash( $_POST['woocommerce_meta_nonce'] ), 'woocommerce_save_data' ) || ! current_user_can( 'edit_post', $product->get_id() ) ) {
			return;
		}

		$unit = sanitize_key( wp_unslash( $_POST['_gshoping_unit'] ) );
		$units = self::get_units();

		if ( ! array_key_exists( $unit, $units ) ) {
			WC_Admin_Meta_Boxes::add_error( __( 'Please select a supported unit of measure.', 'gshoping' ) );
			return;
		}

		$product->update_meta_data( '_gshoping_unit', $unit );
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
	 * Render the private cost-price input for a product variation.
	 *
	 * @param int        $loop           Variation row index.
	 * @param array      $variation_data Variation form data.
	 * @param WC_Product $variation      Variation product.
	 */
	public static function render_variation_cost_price_field( $loop, $variation_data, $variation ) {
		if ( ! is_a( $variation, 'WC_Product_Variation' ) ) {
			return;
		}

		woocommerce_wp_text_input(
			array(
				'id'                => '_gshoping_variation_cost_price[' . absint( $loop ) . ']',
				'label'             => __( 'Cost price (internal)', 'gshoping' ),
				'description'       => __( 'Internal purchase cost for this variation. Not shown to customers.', 'gshoping' ),
				'desc_tip'          => true,
				'type'              => 'text',
				'value'             => $variation->get_meta( '_gshoping_cost_price', true ),
				'custom_attributes' => array(
					'inputmode'    => 'decimal',
					'autocomplete' => 'off',
				),
			)
		);
	}

	/**
	 * Validate and save a variation's private cost price.
	 *
	 * WooCommerce validates the save-variations request before firing this hook;
	 * verify its nonce again here and check permission for the variation itself.
	 *
	 * @param int $variation_id Variation product ID.
	 * @param int $loop         Variation row index.
	 */
	public static function save_variation_cost_price( $variation_id, $loop ) {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validate the array shape before unslashing and sanitizing its selected scalar value.
		if ( ! isset( $_POST['_gshoping_variation_cost_price'], $_POST['security'] ) || ! is_array( $_POST['_gshoping_variation_cost_price'] ) ) {
			return;
		}

		$variation_id = absint( $variation_id );
		$loop         = absint( $loop );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Array values are individually sanitized after selecting the requested variation row.
		$posted_costs = wp_unslash( $_POST['_gshoping_variation_cost_price'] );

		if ( ! array_key_exists( $loop, $posted_costs ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce values must be unslashed before verification, not sanitized.
		if ( ! wp_verify_nonce( wp_unslash( $_POST['security'] ), 'save-variations' ) || ! current_user_can( 'edit_post', $variation_id ) ) {
			return;
		}

		$variation = wc_get_product( $variation_id );
		if ( ! is_a( $variation, 'WC_Product_Variation' ) ) {
			return;
		}

		$raw_cost = trim( sanitize_text_field( $posted_costs[ $loop ] ) );
		if ( '' === $raw_cost ) {
			$variation->delete_meta_data( '_gshoping_cost_price' );
			$variation->save();
			return;
		}

		$cost = wc_format_decimal( $raw_cost );
		if ( '' === $cost || ! is_numeric( $cost ) || (float) $cost < 0 || strlen( (string) $cost ) > 30 ) {
			WC_Admin_Meta_Boxes::add_error( __( 'Variation cost price must be a valid non-negative amount.', 'gshoping' ) );
			return;
		}

		$variation->update_meta_data( '_gshoping_cost_price', $cost );
		$variation->save();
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

		if ( self::barcode_exists( $barcode, $product->get_id() ) ) {
			WC_Admin_Meta_Boxes::add_error( __( 'This barcode is already assigned to another product.', 'gshoping' ) );
			return;
		}

		$product->update_meta_data( '_gshoping_barcode', $barcode );
	}
}
