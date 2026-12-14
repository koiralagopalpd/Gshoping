<?php
/**
 * Point-of-sale cashier screen and barcode lookup.
 *
 * @package Gshoping
 */

defined( 'ABSPATH' ) || exit;

/**
 * Provides the first cashier-screen and product-lookup layer for POS.
 */
final class Gshoping_POS {
	/**
	 * Register POS administration and AJAX endpoints.
	 */
	public static function init() {
		add_menu_page( __( 'Point of Sale', 'gshoping' ), __( 'Point of Sale', 'gshoping' ), 'gshoping_use_pos', 'gshoping-pos', array( __CLASS__, 'render_page' ), 'dashicons-cart', 58 );
		add_action( 'wp_ajax_gshoping_pos_lookup', array( __CLASS__, 'ajax_lookup' ) );
	}

	/**
	 * Find a product by exact barcode or SKU.
	 *
	 * @param string $code Scanned or typed code.
	 * @return array|WP_Error
	 */
	public static function find_product( $code ) {
		global $wpdb;

		$code = trim( sanitize_text_field( $code ) );
		if ( '' === $code || strlen( $code ) > 100 ) {
			return new WP_Error( 'gshoping_pos_invalid_code', __( 'Enter a valid barcode or SKU.', 'gshoping' ) );
		}

		$product_id = wc_get_product_id_by_sku( $code );
		if ( ! $product_id ) {
			$meta_table = $wpdb->postmeta;
			$product_id = (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT post_id FROM %i WHERE meta_key = %s AND meta_value = %s ORDER BY post_id ASC LIMIT 1',
					$meta_table,
					'_gshoping_barcode',
					$code
				)
			);
		}

		$product = $product_id ? wc_get_product( $product_id ) : false;
		if ( ! $product || ! $product->exists() || ! $product->is_purchasable() ) {
			return new WP_Error( 'gshoping_pos_product_missing', __( 'No purchasable product matches this barcode or SKU.', 'gshoping' ) );
		}

		$variation_id = $product->is_type( 'variation' ) ? $product->get_id() : 0;
		$parent_id = $variation_id ? $product->get_parent_id() : $product->get_id();
		$branch_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE code = %s AND is_active = 1 LIMIT 1',
				$wpdb->prefix . 'gshoping_branches',
				'MAIN'
			)
		);
		$stock = 0.0;
		if ( $branch_id ) {
			$stock = (float) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT quantity FROM %i WHERE branch_id = %d AND product_id = %d AND variation_id = %d',
					$wpdb->prefix . 'gshoping_stock_balances',
					$branch_id,
					$parent_id,
					$variation_id
				)
			);
		}

		return array(
			'product_id'   => (int) $parent_id,
			'variation_id' => (int) $variation_id,
			'name'         => $product->get_name(),
			'sku'          => (string) $product->get_sku(),
			'barcode'      => (string) $product->get_meta( '_gshoping_barcode', true ),
			'price'        => (string) $product->get_price(),
			'price_html'   => wp_strip_all_tags( wc_price( (float) $product->get_price() ) ),
			'stock'        => $stock,
			'unit'         => (string) $product->get_meta( '_gshoping_unit', true ),
		);
	}

	/**
	 * Handle authenticated barcode/SKU lookup.
	 */
	public static function ajax_lookup() {
		check_ajax_referer( 'gshoping_pos_lookup', 'nonce' );
		if ( ! current_user_can( 'gshoping_use_pos' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to use the POS.', 'gshoping' ) ), 403 );
		}

		$code = isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : '';
		$result = self::find_product( $code );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 404 );
		}
		wp_send_json_success( $result );
	}

	/**
	 * Render the responsive cashier screen.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'gshoping_use_pos' ) ) {
			wp_die( esc_html__( 'You do not have permission to use the POS.', 'gshoping' ) );
		}
		?>
		<div class="wrap gshoping-pos">
			<h1><?php echo esc_html__( 'Point of Sale', 'gshoping' ); ?></h1>
			<p><?php echo esc_html__( 'Scan a barcode or enter a product SKU to add an item to the current on-screen cart.', 'gshoping' ); ?></p>
			<div class="gshoping-pos-layout">
				<section class="gshoping-pos-products">
					<label for="gshoping-pos-code"><?php echo esc_html__( 'Barcode / SKU', 'gshoping' ); ?></label>
					<div class="gshoping-pos-search">
						<input id="gshoping-pos-code" type="text" autocomplete="off" placeholder="<?php echo esc_attr__( 'Scan barcode or type SKU…', 'gshoping' ); ?>">
						<button type="button" class="button button-primary" id="gshoping-pos-find"><?php echo esc_html__( 'Find product', 'gshoping' ); ?></button>
					</div>
					<p class="description"><?php echo esc_html__( 'Most USB/Bluetooth scanners work as a keyboard and send Enter after scanning.', 'gshoping' ); ?></p>
					<div id="gshoping-pos-message" role="status" aria-live="polite"></div>
					<div id="gshoping-pos-result" class="gshoping-pos-result" hidden></div>
				</section>
				<section class="gshoping-pos-cart">
					<h2><?php echo esc_html__( 'Current cart', 'gshoping' ); ?></h2>
					<div class="gshoping-pos-cart-scroll">
						<table class="widefat striped">
							<thead><tr><th><?php echo esc_html__( 'Item', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Qty', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Price', 'gshoping' ); ?></th><th><?php echo esc_html__( 'Total', 'gshoping' ); ?></th><th></th></tr></thead>
							<tbody id="gshoping-pos-cart-lines"><tr><td colspan="5"><?php echo esc_html__( 'Cart is empty.', 'gshoping' ); ?></td></tr></tbody>
						</table>
					</div>
					<p class="gshoping-pos-total"><strong><?php echo esc_html__( 'Subtotal', 'gshoping' ); ?>:</strong> <span id="gshoping-pos-subtotal">0.00</span></p>
					<p class="description"><?php echo esc_html__( 'Cart is a temporary browser preview. Checkout, tax/discount rules and payment recording are not enabled yet.', 'gshoping' ); ?></p>
				</section>
			</div>
		</div>
		<style>
			.gshoping-pos-layout{display:grid;grid-template-columns:minmax(280px,0.9fr) minmax(420px,1.4fr);gap:18px;margin-top:18px}
			.gshoping-pos-products,.gshoping-pos-cart{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:18px;min-width:0}
			.gshoping-pos-products label{display:block;font-weight:600;margin-bottom:8px}
			.gshoping-pos-search{display:flex;gap:8px}
			.gshoping-pos-search input{flex:1;min-width:0;min-height:42px;font-size:18px}
			.gshoping-pos-search button{min-height:42px}
			.gshoping-pos-result{margin-top:16px;padding:14px;border:1px solid #dcdcde;border-radius:6px}
			.gshoping-pos-result h3{margin:0 0 8px}
			.gshoping-pos-result button{margin-top:10px}
			.gshoping-pos-cart-scroll{overflow-x:auto}
			.gshoping-pos-cart table{min-width:480px}
			.gshoping-pos-cart input{width:72px}
			.gshoping-pos-total{text-align:right;font-size:20px;margin-top:18px}
			#gshoping-pos-message{margin-top:10px}
			#gshoping-pos-message.is-error{color:#b32d2e}
			@media(max-width:900px){.gshoping-pos-layout{grid-template-columns:1fr}.gshoping-pos-cart{order:2}.gshoping-pos-search{flex-wrap:wrap}.gshoping-pos-search input{flex-basis:100%}}
		</style>
		<script>
		(function(){
			const input=document.getElementById('gshoping-pos-code');
			const findButton=document.getElementById('gshoping-pos-find');
			const resultBox=document.getElementById('gshoping-pos-result');
			const message=document.getElementById('gshoping-pos-message');
			const lines=document.getElementById('gshoping-pos-cart-lines');
			const subtotal=document.getElementById('gshoping-pos-subtotal');
			const cart=new Map();
			const ajaxUrl=<?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>;
			const nonce=<?php echo wp_json_encode( wp_create_nonce( 'gshoping_pos_lookup' ) ); ?>;
			let lastProduct=null;
			function money(value){return Number(value).toFixed(2)}
			function showMessage(text,error){message.textContent=text;message.className=error?'is-error':''}
			function renderCart(){
				lines.replaceChildren();
				let sum=0;
				if(!cart.size){const row=document.createElement('tr');const cell=document.createElement('td');cell.colSpan=5;cell.textContent=<?php echo wp_json_encode( __( 'Cart is empty.', 'gshoping' ) ); ?>;row.append(cell);lines.append(row)}
				cart.forEach((item,key)=>{
					const row=document.createElement('tr');
					const name=document.createElement('td');name.textContent=item.name;
					const qtyCell=document.createElement('td');const qty=document.createElement('input');qty.type='number';qty.min='0.001';qty.step='0.001';qty.value=item.qty;qty.addEventListener('change',()=>{item.qty=Math.max(0.001,Number(qty.value)||0.001);renderCart()});qtyCell.append(qty);
					const price=document.createElement('td');price.textContent=money(item.price);
					const total=document.createElement('td');total.textContent=money(item.price*item.qty);sum+=item.price*item.qty;
					const removeCell=document.createElement('td');const remove=document.createElement('button');remove.type='button';remove.className='button-link-delete';remove.textContent=<?php echo wp_json_encode( __( 'Remove', 'gshoping' ) ); ?>;remove.addEventListener('click',()=>{cart.delete(key);renderCart()});removeCell.append(remove);
					row.append(name,qtyCell,price,total,removeCell);lines.append(row);
				});
				subtotal.textContent=money(sum);
			}
			function addProduct(product){
				const key=product.product_id+':'+product.variation_id;
				if(cart.has(key)){cart.get(key).qty+=1}else{cart.set(key,{...product,price:Number(product.price),qty:1})}
				renderCart();showMessage(<?php echo wp_json_encode( __( 'Added to cart preview.', 'gshoping' ) ); ?>,false);input.value='';input.focus();
			}
			async function lookup(){
				const code=input.value.trim();if(!code){showMessage(<?php echo wp_json_encode( __( 'Scan or enter a barcode/SKU first.', 'gshoping' ) ); ?>,true);input.focus();return}
				findButton.disabled=true;showMessage(<?php echo wp_json_encode( __( 'Searching…', 'gshoping' ) ); ?>,false);
				try{
					const body=new URLSearchParams({action:'gshoping_pos_lookup',nonce:nonce,code:code});
					const response=await fetch(ajaxUrl,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/x-www-form-urlencoded'},body});
					const payload=await response.json();
					if(!response.ok||!payload.success)throw new Error(payload.data&&payload.data.message?payload.data.message:'Product lookup failed.');
					lastProduct=payload.data;resultBox.replaceChildren();
					const title=document.createElement('h3');title.textContent=lastProduct.name;
					const detail=document.createElement('p');detail.textContent='SKU: '+(lastProduct.sku||'—')+' · Barcode: '+(lastProduct.barcode||'—')+' · Stock: '+lastProduct.stock+' '+(lastProduct.unit||'');
					const price=document.createElement('p');price.textContent='Price: '+lastProduct.price_html;
					const add=document.createElement('button');add.type='button';add.className='button button-primary';add.textContent=<?php echo wp_json_encode( __( 'Add to cart', 'gshoping' ) ); ?>;add.addEventListener('click',()=>addProduct(lastProduct));
					resultBox.append(title,detail,price,add);resultBox.hidden=false;showMessage('',false);
					if(input.value.trim()===code)input.select();
				}catch(error){resultBox.hidden=true;showMessage(error.message,true)}
				finally{findButton.disabled=false}
			}
			findButton.addEventListener('click',lookup);
			input.addEventListener('keydown',event=>{if(event.key==='Enter'){event.preventDefault();lookup()}});
			input.focus();
		})();
		</script>
		<?php
	}
}
