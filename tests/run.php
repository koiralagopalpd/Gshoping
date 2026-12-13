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
class TestDB {
	public $prefix = 'wp_';
	public $insert_id = 41;
	public $args = array();
	public $inserts = array();
	public function get_charset_collate() { return 'DEFAULT CHARACTER SET utf8mb4'; }
	public function prepare( $query, ...$args ) { $this->args = $args; return $query; }
	public function esc_like( $value ) { return addcslashes( $value, '_%\\\\' ); }
	public function get_var( $query ) { return false !== strpos( $query, 'SHOW TABLES LIKE' ) ? str_replace( chr( 92 ), '', $this->args[0] ) : 0; }
	public function insert( $table, $data, $formats = array() ) { $this->inserts[] = array( $table, $data, $formats ); return 1; }
}
$GLOBALS['wpdb'] = new TestDB();
class TestRole {
	public $caps = array();
	public function add_cap( $cap ) { $this->caps[$cap] = true; }
}
function plugin_dir_path( $file ) { return dirname( $file ) . '/'; }
function plugin_dir_url( $file ) { return 'https://example.test/plugins/'; }
function register_activation_hook( $file, $callback ) { $GLOBALS['activation'] = $callback; }
function register_deactivation_hook( $file, $callback ) { $GLOBALS['deactivation'] = $callback; }
function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) { $GLOBALS['hooks'][$hook][] = array($callback,$priority,$accepted_args); }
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
function wc_format_decimal( $v, $dp = 2 ) { return number_format((float)$v,$dp,'.',''); }
function __( $v, $d = null ) { return $v; }
function esc_html__( $v, $d = null ) { return $v; }
function esc_html( $v ) { return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8'); }
function number_format_i18n( $v ) { return number_format($v); }
function wp_die( $v ) { throw new RuntimeException($v); }
class WooCommerce {}
function check( $ok, $message ) { if (!$ok) { fwrite(STDERR,"FAIL: ".$message."\n"); exit(1); } }
require dirname(__DIR__).'/gshoping-core/gshoping-core.php';
check(isset($GLOBALS['activation']),'activation hook registered');
check(isset($GLOBALS['deactivation']),'deactivation hook registered');
check(count($GLOBALS['hooks']['plugins_loaded']) >= 3,'initialization hooks registered');
call_user_func($GLOBALS['activation']);
check(count($GLOBALS['deltas']) === 3,'three schema tables passed to dbDelta');
check(count($GLOBALS['wpdb']->inserts) === 1,'initial store inserted');
check($GLOBALS['wpdb']->inserts[0][1]['code'] === 'MAIN','initial store code is MAIN');
check(get_option('gshoping_db_version') === GSHOPING_DB_VERSION,'schema version saved');
check(get_role('gshoping_cashier') instanceof TestRole,'cashier role created');
check(!empty(get_role('gshoping_cashier')->caps['gshoping_use_pos']),'cashier has POS capability');
check(empty(get_role('gshoping_cashier')->caps['gshoping_manage_accounting']),'cashier lacks accounting capability');
$_SERVER['REMOTE_ADDR'] = '203.0.113.10';
check(Gshoping_Audit::record('test_action','test_object',9,array('safe'=>true)) === 41,'audit insert returns ID');
$row = end($GLOBALS['wpdb']->inserts);
check(strlen($row[1]['ip_hash']) === 64 && $row[1]['ip_hash'] !== $_SERVER['REMOTE_ADDR'],'audit stores hashed IP only');
Gshoping_WooCommerce::init();
check(isset($GLOBALS['hooks']['woocommerce_order_status_changed']),'WooCommerce order hook registered');
Gshoping_Catalogue::init();
check(isset($GLOBALS['hooks']['woocommerce_product_options_inventory_product_data']),'Catalogue barcode field hook registered');
check(isset($GLOBALS['hooks']['woocommerce_admin_process_product_object']),'Catalogue barcode save hook registered');
call_user_func($GLOBALS['hooks']['init'][0][0]);
check(isset($GLOBALS['taxonomies']['product_brand']),'Product brand taxonomy registered');
check(!empty($GLOBALS['taxonomies']['product_brand']['show_in_rest']),'Product brand taxonomy supports REST');
echo "PASS: Gshoping foundation smoke tests completed.\n";
