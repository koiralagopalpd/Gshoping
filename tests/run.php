<?php
/**
 * Foundation smoke tests using WordPress API stubs.
 * Real WordPress/WooCommerce runtime acceptance testing remains required.
 */
define( 'ABSPATH', __DIR__ . '/fake-wp/' );
$GLOBALS['hooks'] = array();
$GLOBALS['roles'] = array();
$GLOBALS['deltas'] = array();
$GLOBALS['options'] = array();
$GLOBALS['products'] = array();
$GLOBALS['wc_errors'] = array();
$GLOBALS['nonce_valid'] = true;
$GLOBALS['can_edit_product'] = true;
class TestDB {
	public $prefix = 'wp_';
	public $postmeta = 'wp_postmeta';
	public $posts = 'wp_posts';
	public $insert_id = 41;
	public $args = array();
	public $inserts = array();
	public function get_charset_collate() { return 'DEFAULT CHARACTER SET utf8mb4'; }
	public function prepare( $query, ...$args ) { $this->args = $args; return $query; }
	public function esc_like( $value ) { return addcslashes( $value, '_%\\\\' ); }
	public function get_var( $query ) {
		if ( false !== strpos( $query, 'SHOW TABLES LIKE' ) ) {
			return str_replace( chr( 92 ), '', $this->args[0] );
		}
		if ( false !== strpos( $query, 'SELECT id FROM %i WHERE account_code' ) ) {
			return null;
		}
		if ( false !== strpos( $query, 'SELECT pm.meta_id' ) ) {
			foreach ( $GLOBALS['products'] as $candidate ) {
				if ( $candidate->get_id() !== (int) $this->args[2] && $candidate->get_meta( $this->args[0], true ) === $this->args[1] ) {
					return 1;
				}
			}
		}
		return 0;
	}
	public function get_row( $query ) {
		if ( false !== strpos( $query, 'SHOW TABLE STATUS WHERE Name = %s' ) ) {
			return (object) array( 'Engine' => 'InnoDB' );
		}
		return null;
	}
	public function get_col( $query, $column_offset = 0 ) {
		unset( $column_offset );
		if ( false === strpos( $query, 'SHOW COLUMNS FROM' ) || empty( $this->args[0] ) ) {
			return array();
		}
		$table = $this->args[0];
		foreach ( $GLOBALS['deltas'] as $schema ) {
			$pattern = '/CREATE TABLE\\s+' . preg_quote( $table, '/' ) . '\\s*\\((.*)\\)\\s*(?:ENGINE|DEFAULT|$)/is';
			if ( ! preg_match( $pattern, $schema, $schema_match ) ) {
				continue;
			}
			preg_match_all(
				'/^\\s*([a-zA-Z0-9_]+)\\s+(?:bigint|int|tinyint|varchar|char|text|longtext|mediumtext|decimal|date|datetime|timestamp|float|double|mediumint|smallint|blob|longblob|enum)\\b/im',
				$schema_match[1],
				$column_matches
			);
			return isset( $column_matches[1] ) ? $column_matches[1] : array();
		}
		return array();
	}
	public function insert( $table, $data, $formats = array() ) { $this->inserts[] = array( $table, $data, $formats ); return 1; }
}
$GLOBALS['wpdb'] = new TestDB();
// Existing roles may contain stale capabilities from an earlier plugin version.
$GLOBALS['roles']['administrator'] = new TestRole();
$GLOBALS['roles']['gshoping_cashier'] = new TestRole();
$GLOBALS['roles']['gshoping_cashier']->caps = array( 'read' => true, 'gshoping_use_pos' => true, 'gshoping_manage_accounting' => true, 'gshoping_manage_settings' => true );
class TestRole {
	public $caps = array();
	public function add_cap( $cap ) { $this->caps[$cap] = true; }
	public function remove_cap( $cap ) { unset( $this->caps[$cap] ); }
}
function plugin_dir_path( $file ) { return dirname( $file ) . '/'; }
function plugin_dir_url( $file ) { return 'https://example.test/plugins/'; }
function register_activation_hook( $file, $callback ) { $GLOBALS['activation'] = $callback; }
function register_deactivation_hook( $file, $callback ) { $GLOBALS['deactivation'] = $callback; }
function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) { $GLOBALS['hooks'][$hook][] = array($callback,$priority,$accepted_args); }
function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) { $GLOBALS['filters'][$hook][] = array($callback,$priority,$accepted_args); }
function is_admin() { return true; }
function get_option( $key, $default = false ) { return $GLOBALS['options'][$key] ?? $default; }
function update_option( $key, $value, $autoload = null ) { $GLOBALS['options'][$key] = $value; }
function get_role( $key ) { return $GLOBALS['roles'][$key] ?? null; }
function add_role( $key, $name, $caps ) { $role = new TestRole(); $role->caps = $caps; $GLOBALS['roles'][$key] = $role; return $role; }
function dbDelta( $sql ) { $GLOBALS['deltas'][] = $sql; }
function register_taxonomy( $name, $objects, $args ) { $GLOBALS['taxonomies'][$name] = $args; }
function current_time( $type, $gmt = false ) { return '2026-01-01 00:00:00'; }
function get_current_user_id() { return 7; }
function sanitize_text_field( $v ) { return trim(strip_tags($v)); }
function wp_unslash( $v ) { return $v; }
function sanitize_key( $v ) { return strtolower(preg_replace('/[^a-zA-Z0-9_-]/','',$v)); }
function absint( $v ) { return abs((int)$v); }
function wp_json_encode( $v ) { return json_encode($v); }
function wp_salt( $scheme = 'auth' ) { return 'test-secret'; }
function wc_format_decimal( $v, $dp = 2 ) { $v = trim( (string) $v ); return is_numeric( $v ) ? number_format( (float) $v, $dp, '.', '' ) : ''; }
function __( $v, $d = null ) { return $v; }
function get_locale() { return $GLOBALS['test_locale'] ?? 'en_US'; }
function esc_html__( $v, $d = null ) { return $v; }
function esc_html( $v ) { return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8'); }
function number_format_i18n( $v ) { return number_format($v); }
function wp_die( $v ) { throw new RuntimeException($v); }
class WooCommerce {}
class WC_Product {
	private $id;
	private $meta = array();
	public function __construct( $id, $meta = array() ) { $this->id = $id; $this->meta = $meta; }
	public function get_id() { return $this->id; }
	public function get_meta( $key, $single = true ) { return $this->meta[$key] ?? ''; }
	public function update_meta_data( $key, $value ) { $this->meta[$key] = $value; }
	public function delete_meta_data( $key ) { unset( $this->meta[$key] ); }
	public function meta_value( $key ) { return $this->meta[$key] ?? null; }
	public function save() { $GLOBALS['saved_products'][] = $this->id; return $this->id; }
}
class WC_Product_Variation extends WC_Product {}
class WC_Admin_Meta_Boxes {
	public static function add_error( $message ) { $GLOBALS['wc_errors'][] = $message; }
}
function wp_verify_nonce( $nonce, $action ) { return $GLOBALS['nonce_valid']; }
function current_user_can( $capability, $object_id = 0 ) { return $GLOBALS['can_edit_product']; }
function wc_get_product( $id ) { return $GLOBALS['products_by_id'][$id] ?? false; }
function wc_get_products( $args ) {
	$found = array();
	foreach ( $GLOBALS['products'] as $candidate ) {
		if ( $candidate->get_id() !== (int) $args['exclude'][0] && $candidate->meta_value( '_gshoping_barcode' ) === $args['meta_query'][0]['value'] ) {
			$found[] = $candidate->get_id();
		}
	}
	return array_slice( $found, 0, $args['limit'] );
}
function check( $ok, $message ) { if (!$ok) { fwrite(STDERR,"FAIL: ".$message."\n"); exit(1); } }
require dirname(__DIR__).'/gshoping-core/gshoping-core.php';
check(isset($GLOBALS['activation']),'activation hook registered');
check(isset($GLOBALS['deactivation']),'deactivation hook registered');
check(count($GLOBALS['hooks']['plugins_loaded']) >= 3,'initialization hooks registered');
call_user_func($GLOBALS['activation']);
check(count($GLOBALS['deltas']) === 33,'thirty-three schema tables passed to dbDelta');
$branch_inserts = array_filter( $GLOBALS['wpdb']->inserts, function( $insert ) { return 'wp_gshoping_branches' === $insert[0]; } );
$account_inserts = array_filter( $GLOBALS['wpdb']->inserts, function( $insert ) { return 'wp_gshoping_accounts' === $insert[0]; } );
check(count($branch_inserts) === 1,'initial store inserted');
check(count($account_inserts) === 20,'default chart of accounts seeded');
$initial_branch = reset( $branch_inserts );
check($initial_branch[1]['code'] === 'MAIN','initial store code is MAIN');
check(get_option('gshoping_db_version') === GSHOPING_DB_VERSION,'schema version saved');
check(get_role('gshoping_cashier') instanceof TestRole,'cashier role created');
check(!empty(get_role('gshoping_cashier')->caps['gshoping_use_pos']),'cashier has POS capability');
check(empty(get_role('gshoping_cashier')->caps['gshoping_manage_accounting']),'cashier lacks accounting capability');
check(empty(get_role('gshoping_cashier')->caps['gshoping_manage_settings']),'cashier loses stale settings capability on upgrade');
check(!empty(get_role('gshoping_owner')->caps['gshoping_manage_settings']),'owner receives settings capability');
check(!empty(get_role('gshoping_manager')->caps['gshoping_manage_orders']),'manager receives order capability');
check(empty(get_role('gshoping_manager')->caps['gshoping_manage_accounting']),'manager cannot manage accounting');
check(!empty(get_role('gshoping_stock_staff')->caps['gshoping_manage_inventory']),'stock staff receives inventory capability');
check(empty(get_role('gshoping_stock_staff')->caps['gshoping_use_pos']),'stock staff cannot use POS by default');
check(!empty(get_role('gshoping_accountant')->caps['gshoping_manage_accounting']),'accountant receives accounting capability');
check(empty(get_role('gshoping_accountant')->caps['gshoping_manage_inventory']),'accountant cannot manage inventory by default');
check(!empty(get_role('administrator')->caps['gshoping_manage_settings']),'administrator retains all Gshoping capabilities');
$_SERVER['REMOTE_ADDR'] = '203.0.113.10';
check(Gshoping_Audit::record('test_action','test_object',9,array('safe'=>true)) === 41,'audit insert returns ID');
$row = end($GLOBALS['wpdb']->inserts);
check(strlen($row[1]['ip_hash']) === 64 && $row[1]['ip_hash'] !== $_SERVER['REMOTE_ADDR'],'audit stores hashed IP only');
Gshoping_WooCommerce::init();
check(isset($GLOBALS['hooks']['woocommerce_order_status_changed']),'WooCommerce order hook registered');
Gshoping_Catalogue::init();
check(isset($GLOBALS['hooks']['woocommerce_product_options_inventory_product_data']),'Catalogue barcode field hook registered');
check(isset($GLOBALS['hooks']['woocommerce_product_options_pricing']),'Catalogue internal cost-price field hook registered');
check(isset($GLOBALS['hooks']['woocommerce_variation_options_pricing']),'Variation cost-price field hook registered');
check(isset($GLOBALS['hooks']['woocommerce_save_product_variation']),'Variation cost-price save hook registered');
check(isset($GLOBALS['hooks']['woocommerce_admin_process_product_object']),'Catalogue barcode save hook registered');
check(isset($GLOBALS['filters']['manage_edit-product_columns']),'Catalogue list columns filter registered');
check(isset($GLOBALS['hooks']['manage_product_posts_custom_column']),'Catalogue list column renderer registered');
check(isset($GLOBALS['hooks']['restrict_manage_posts']),'Catalogue filter controls registered');
check(isset($GLOBALS['hooks']['pre_get_posts']),'Catalogue query filters registered');
check(isset($GLOBALS['filters']['posts_search']),'Barcode search extension registered');
check(isset($GLOBALS['filters']['woocommerce_product_export_product_default_columns']),'Gshoping CSV export columns registered');
check(isset($GLOBALS['filters']['woocommerce_csv_product_import_mapping_default_columns']),'Gshoping CSV import mappings registered');
check(isset($GLOBALS['filters']['woocommerce_product_import_inserted_product_object']),'Gshoping CSV import handler registered');

// Nepali locale covers every catalogue label, CSV heading and validation message.
$GLOBALS['test_locale'] = 'ne_NP';
$nepali_catalogue_labels = array(
	'Barcode', 'Unit', 'All units', 'All brands', 'Gshoping Barcode', 'Gshoping Unit',
	'Gshoping Brand', 'Gshoping Internal Cost Price', 'Brands', 'Brand', 'Search brands',
	'Edit brand', 'Update brand', 'Add new brand', 'New brand name', 'Enter a unique barcode for this product. Leave blank if not available.',
	'Piece (pcs)', 'Kilogram (kg)', 'Gram (g)', 'Litre (L)', 'Millilitre (ml)', 'Metre (m)',
	'Centimetre (cm)', 'Pack', 'Box', 'Dozen', 'Unit of measure',
	'Choose the unit used when counting or selling this product.', 'Please select a supported unit of measure.',
	'Cost price (internal)', 'Internal purchase cost. This value is not shown to customers.',
	'Internal purchase cost for this variation. Not shown to customers.',
	'Variation cost price must be a valid non-negative amount.',
	'Cost price must be a valid non-negative amount.', 'Barcode must not exceed 100 characters.',
	'This barcode is already assigned to another product.',
);
foreach ( $nepali_catalogue_labels as $catalogue_label ) {
	$translated_label = Gshoping_Catalogue::translate_nepali_catalogue_labels( $catalogue_label, $catalogue_label, 'gshoping' );
	check(
		$translated_label !== $catalogue_label && '' !== $translated_label,
		'Nepali locale translates catalogue string: ' . $catalogue_label
	);
}
check(
	'Barcode' === Gshoping_Catalogue::translate_nepali_catalogue_labels( 'Barcode', 'Barcode', 'other-domain' ),
	'translation does not affect other text domains'
);
check(
	'Unmapped catalogue text' === Gshoping_Catalogue::translate_nepali_catalogue_labels( 'Unmapped catalogue text', 'Unmapped catalogue text', 'gshoping' ),
	'unmapped text preserves the WordPress translation'
);
$GLOBALS['test_locale'] = 'en_US';
check(
	'Barcode' === Gshoping_Catalogue::translate_nepali_catalogue_labels( 'Barcode', 'Barcode', 'gshoping' ),
	'English locale keeps source labels'
);
check(
	'नेपाली सामान' === sanitize_text_field( 'नेपाली सामान' ),
	'WordPress text sanitization preserves Nepali product text'
);

call_user_func($GLOBALS['hooks']['init'][0][0]);
check(isset($GLOBALS['taxonomies']['product_brand']),'Product brand taxonomy registered');
check(!empty($GLOBALS['taxonomies']['product_brand']['show_in_rest']),'Product brand taxonomy supports REST');
// Barcode save: valid unique value is stored through the WooCommerce product object.
$barcode_product = new WC_Product( 101 );
$_POST = array( '_gshoping_barcode' => '  123456789  ', 'woocommerce_meta_nonce' => 'valid' );
Gshoping_Catalogue::save_barcode( $barcode_product );
check( '123456789' === $barcode_product->meta_value( '_gshoping_barcode' ), 'valid barcode is trimmed and saved' );

// Duplicate barcode is rejected without changing the product.
$GLOBALS['products'] = array( new WC_Product( 102, array( '_gshoping_barcode' => 'DUPLICATE' ) ) );
$duplicate_product = new WC_Product( 103 );
$_POST['_gshoping_barcode'] = 'DUPLICATE';
Gshoping_Catalogue::save_barcode( $duplicate_product );
check( null === $duplicate_product->meta_value( '_gshoping_barcode' ), 'duplicate barcode is not saved' );
check( false !== strpos( end( $GLOBALS['wc_errors'] ), 'already assigned' ), 'duplicate barcode error is reported' );

// Invalid nonce and insufficient permissions both prevent saving.
$GLOBALS['nonce_valid'] = false;
$_POST['_gshoping_barcode'] = 'NONCE-FAIL';
Gshoping_Catalogue::save_barcode( $duplicate_product );
check( null === $duplicate_product->meta_value( '_gshoping_barcode' ), 'invalid nonce prevents barcode save' );
$GLOBALS['nonce_valid'] = true;
$GLOBALS['can_edit_product'] = false;
Gshoping_Catalogue::save_barcode( $duplicate_product );
check( null === $duplicate_product->meta_value( '_gshoping_barcode' ), 'missing edit permission prevents barcode save' );

// Overlong values are rejected; blank values remove existing barcode metadata.
$GLOBALS['can_edit_product'] = true;
$_POST['_gshoping_barcode'] = str_repeat( 'X', 101 );
Gshoping_Catalogue::save_barcode( $duplicate_product );
check( null === $duplicate_product->meta_value( '_gshoping_barcode' ), 'overlong barcode is not saved' );
$_POST['_gshoping_barcode'] = '';
$duplicate_product->update_meta_data( '_gshoping_barcode', 'OLD-CODE' );
Gshoping_Catalogue::save_barcode( $duplicate_product );
check( null === $duplicate_product->meta_value( '_gshoping_barcode' ), 'blank barcode removes existing metadata' );

// Internal cost price: valid values are normalized and stored in private product meta.
$cost_product = new WC_Product( 201 );
$_POST = array( '_gshoping_cost_price' => '125.5', 'woocommerce_meta_nonce' => 'valid' );
Gshoping_Catalogue::save_cost_price( $cost_product );
check( '125.50' === $cost_product->meta_value( '_gshoping_cost_price' ), 'valid cost price is normalized and saved' );

// Negative or non-numeric costs are rejected without overwriting the last valid value.
$_POST['_gshoping_cost_price'] = '-10';
Gshoping_Catalogue::save_cost_price( $cost_product );
check( '125.50' === $cost_product->meta_value( '_gshoping_cost_price' ), 'negative cost price is rejected' );
$_POST['_gshoping_cost_price'] = 'not-a-price';
Gshoping_Catalogue::save_cost_price( $cost_product );
check( '125.50' === $cost_product->meta_value( '_gshoping_cost_price' ), 'non-numeric cost price is rejected' );

// Nonce and capability checks also protect cost-price edits.
$GLOBALS['nonce_valid'] = false;
$_POST['_gshoping_cost_price'] = '200';
Gshoping_Catalogue::save_cost_price( $cost_product );
check( '125.50' === $cost_product->meta_value( '_gshoping_cost_price' ), 'invalid nonce prevents cost-price save' );
$GLOBALS['nonce_valid'] = true;
$GLOBALS['can_edit_product'] = false;
Gshoping_Catalogue::save_cost_price( $cost_product );
check( '125.50' === $cost_product->meta_value( '_gshoping_cost_price' ), 'missing permission prevents cost-price save' );

// Blank cost price clears the private value.
$GLOBALS['can_edit_product'] = true;
$_POST['_gshoping_cost_price'] = '';
Gshoping_Catalogue::save_cost_price( $cost_product );
check( null === $cost_product->meta_value( '_gshoping_cost_price' ), 'blank cost price clears existing value' );

// Variation-specific internal cost price is saved against the WooCommerce variation.
$variation = new WC_Product_Variation( 301 );
$GLOBALS['products_by_id'] = array( 301 => $variation );
$GLOBALS['saved_products'] = array();
$_POST = array(
	'_gshoping_variation_cost_price' => array( 0 => '48.75' ),
	'security' => 'valid',
);
Gshoping_Catalogue::save_variation_cost_price( 301, 0 );
check( '48.75' === $variation->meta_value( '_gshoping_cost_price' ), 'valid variation cost price is saved' );
check( in_array( 301, $GLOBALS['saved_products'], true ), 'variation cost price persists through WooCommerce save' );

// Invalid variation nonce, permission, and values must not overwrite the saved cost.
$GLOBALS['nonce_valid'] = false;
$_POST['_gshoping_variation_cost_price'][0] = '55';
Gshoping_Catalogue::save_variation_cost_price( 301, 0 );
check( '48.75' === $variation->meta_value( '_gshoping_cost_price' ), 'invalid variation nonce prevents save' );
$GLOBALS['nonce_valid'] = true;
$GLOBALS['can_edit_product'] = false;
Gshoping_Catalogue::save_variation_cost_price( 301, 0 );
check( '48.75' === $variation->meta_value( '_gshoping_cost_price' ), 'missing variation edit permission prevents save' );
$GLOBALS['can_edit_product'] = true;
$_POST['_gshoping_variation_cost_price'][0] = '-1';
Gshoping_Catalogue::save_variation_cost_price( 301, 0 );
check( '48.75' === $variation->meta_value( '_gshoping_cost_price' ), 'negative variation cost is rejected' );

// Blank variation cost clears only that variation's internal cost.
$_POST['_gshoping_variation_cost_price'][0] = '';
Gshoping_Catalogue::save_variation_cost_price( 301, 0 );
check( null === $variation->meta_value( '_gshoping_cost_price' ), 'blank variation cost clears metadata' );

// Product units are restricted to the configured unit list.
$unit_product = new WC_Product( 401 );
$_POST = array( '_gshoping_unit' => 'kg', 'woocommerce_meta_nonce' => 'valid' );
Gshoping_Catalogue::save_unit( $unit_product );
check( 'kg' === $unit_product->meta_value( '_gshoping_unit' ), 'supported product unit is saved' );
$_POST['_gshoping_unit'] = 'made-up-unit';
Gshoping_Catalogue::save_unit( $unit_product );
check( 'kg' === $unit_product->meta_value( '_gshoping_unit' ), 'unsupported product unit is rejected' );
$GLOBALS['nonce_valid'] = false;
$_POST['_gshoping_unit'] = 'piece';
Gshoping_Catalogue::save_unit( $unit_product );
check( 'kg' === $unit_product->meta_value( '_gshoping_unit' ), 'invalid nonce prevents unit change' );
$GLOBALS['nonce_valid'] = true;
$GLOBALS['can_edit_product'] = false;
Gshoping_Catalogue::save_unit( $unit_product );
check( 'kg' === $unit_product->meta_value( '_gshoping_unit' ), 'missing permission prevents unit change' );
$GLOBALS['can_edit_product'] = true;

// CSV import stores validated catalogue metadata through WooCommerce CRUD.
$csv_product = new WC_Product( 501 );
$GLOBALS['products'] = array();
$imported = Gshoping_Catalogue::import_csv_product(
	$csv_product,
	array(
		'gshoping_barcode' => 'CSV-501',
		'gshoping_unit' => 'kg',
		'gshoping_cost_price' => '42.75',
	)
);
check( 'CSV-501' === $imported->meta_value( '_gshoping_barcode' ), 'CSV import stores barcode' );
check( 'kg' === $imported->meta_value( '_gshoping_unit' ), 'CSV import stores supported unit' );
check( '42.75' === $imported->meta_value( '_gshoping_cost_price' ), 'privileged CSV import stores normalized internal cost' );
check( in_array( 501, $GLOBALS['saved_products'], true ), 'CSV import persists product metadata' );

$csv_invalid_product = new WC_Product( 502 );
Gshoping_Catalogue::import_csv_product(
	$csv_invalid_product,
	array( 'gshoping_unit' => 'unknown', 'gshoping_cost_price' => '-3' )
);
check( null === $csv_invalid_product->meta_value( '_gshoping_unit' ), 'CSV import rejects unsupported unit' );
check( null === $csv_invalid_product->meta_value( '_gshoping_cost_price' ), 'CSV import rejects negative internal cost' );

echo "PASS: Gshoping foundation, barcode and cost-price validation smoke tests completed.\n";
