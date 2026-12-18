<?php
/**
 * Public WooCommerce storefront landing page and navigation.
 *
 * @package Gshoping
 */

defined( 'ABSPATH' ) || exit;

/**
 * Adds a responsive, shortcode-based shop homepage using WooCommerce products.
 */
final class Gshoping_Storefront {
	/**
	 * Register the public storefront shortcode.
	 */
	public static function init() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		add_shortcode( 'gshoping_storefront', array( __CLASS__, 'render' ) );
		add_shortcode( 'gshoping_cart', array( __CLASS__, 'render_cart' ) );
		add_shortcode( 'gshoping_checkout', array( __CLASS__, 'render_checkout' ) );
		add_shortcode( 'gshoping_account', array( __CLASS__, 'render_account' ) );
		add_shortcode( 'gshoping_order_tracking', array( __CLASS__, 'render_order_tracking' ) );
		add_filter( 'the_content', array( __CLASS__, 'filter_product_content' ), 20 );
	}

	/**
	 * Enqueue the storefront's small responsive stylesheet.
	 */
	private static function enqueue_styles() {
		wp_register_style( 'gshoping-storefront', false, array(), GSHOPING_VERSION );
		wp_enqueue_style( 'gshoping-storefront' );
		wp_add_inline_style(
			'gshoping-storefront',
			'.gshoping-storefront{max-width:1200px;margin:0 auto;padding:24px 16px;color:#202124}' .
			'.gshoping-storefront__header{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:16px;margin-bottom:24px}' .
			'.gshoping-storefront__title{margin:0;font-size:clamp(1.6rem,4vw,2.4rem)}' .
			'.gshoping-storefront__search{display:flex;gap:8px;max-width:100%;width:420px}' .
			'.gshoping-storefront__search input{min-width:0;flex:1;padding:11px;border:1px solid #c9cdd2;border-radius:8px}' .
			'.gshoping-storefront__search button,.gshoping-storefront__button{padding:10px 14px;border:0;border-radius:8px;background:#1769aa;color:#fff;text-decoration:none;cursor:pointer}' .
			'.gshoping-storefront__filters{display:flex;flex-wrap:wrap;gap:10px;margin:12px 0 22px}' .
			'.gshoping-storefront__filters select{min-width:150px;max-width:100%;padding:10px;border:1px solid #c9cdd2;border-radius:8px;background:#fff}' .
			'.gshoping-storefront__pagination{display:flex;justify-content:center;gap:8px;margin:24px 0}' .
			'.gshoping-storefront__pagination a,.gshoping-storefront__pagination span{padding:8px 12px;border:1px solid #d8dce1;border-radius:7px;text-decoration:none}' .
			'.gshoping-storefront__pagination .current{background:#1769aa;color:#fff;border-color:#1769aa}' .
			'.gshoping-storefront__categories{display:flex;gap:10px;overflow-x:auto;padding:4px 0 18px;margin:0 0 18px;list-style:none}' .
			'.gshoping-storefront__categories a{display:block;white-space:nowrap;padding:9px 14px;border:1px solid #d8dce1;border-radius:20px;text-decoration:none}' .
			'.gshoping-storefront__grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:18px}' .
			'.gshoping-storefront__card{min-width:0;border:1px solid #e1e4e8;border-radius:12px;padding:12px;background:#fff}' .
			'.gshoping-storefront__image{display:block;aspect-ratio:1/1;overflow:hidden;background:#f5f6f7;border-radius:8px}' .
			'.gshoping-storefront__image img{width:100%;height:100%;object-fit:contain}' .
			'.gshoping-storefront__name{font-size:1rem;line-height:1.4;margin:12px 0 6px}' .
			'.gshoping-storefront__name a{text-decoration:none;color:inherit}' .
			'.gshoping-storefront__price{display:block;margin-bottom:12px;font-weight:600}' .
			'.gshoping-storefront__empty{padding:24px;border:1px dashed #c9cdd2;border-radius:10px}' .
			'.gshoping-commerce-page{max-width:1100px;margin:0 auto;padding:20px 14px;overflow-x:auto}' .
			'.gshoping-commerce-page .woocommerce{width:100%}' .
			'.gshoping-commerce-page .button,.gshoping-commerce-page button{min-height:42px;padding:10px 18px;border-radius:7px}' .
			'.gshoping-commerce-page input,.gshoping-commerce-page select,.gshoping-commerce-page textarea{max-width:100%;min-height:40px}' .
			'.gshoping-product-detail{max-width:1100px;margin:0 auto;padding:24px 16px;display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:32px;color:#202124}' .
			'.gshoping-product-detail__gallery img{max-width:100%;height:auto;border-radius:10px}' .
			'.gshoping-product-detail__thumbs{display:flex;flex-wrap:wrap;gap:8px;margin-top:12px}' .
			'.gshoping-product-detail__thumbs img{width:72px;height:72px;object-fit:cover;border:1px solid #ddd}' .
			'.gshoping-product-detail__title{font-size:clamp(1.5rem,4vw,2.2rem);margin:0 0 12px}' .
			'.gshoping-product-detail__price{font-size:1.4rem;font-weight:700;margin:14px 0}' .
			'.gshoping-product-detail__stock{font-weight:600;margin:12px 0}' .
			'.gshoping-product-detail__description{line-height:1.7;margin:20px 0}' .
			'@media(max-width:650px){.gshoping-product-detail{grid-template-columns:1fr;gap:18px;padding:16px 10px}}' .
			'@media(max-width:900px){.gshoping-storefront__grid{grid-template-columns:repeat(3,minmax(0,1fr))}}' .
			'@media(max-width:600px){.gshoping-storefront{padding:16px 10px}.gshoping-storefront__grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}.gshoping-storefront__card{padding:8px}.gshoping-storefront__search{width:100%}}'
		);
	}



	/**
	 * Render the WooCommerce customer shopping cart.
	 *
	 * @return string
	 */
	public static function render_cart() {
		if ( ! function_exists( 'WC' ) || ! shortcode_exists( 'woocommerce_cart' ) ) {
			return '';
		}

		self::enqueue_styles();
		return '<section class="gshoping-commerce-page gshoping-commerce-page--cart">' . do_shortcode( '[woocommerce_cart]' ) . '</section>';
	}

	/**
	 * Render the WooCommerce native customer checkout.
	 *
	 * @return string
	 */
	public static function render_checkout() {
		if ( ! function_exists( 'WC' ) || ! shortcode_exists( 'woocommerce_checkout' ) ) {
			return '';
		}

		self::enqueue_styles();
		return '<section class="gshoping-commerce-page gshoping-commerce-page--checkout">' . do_shortcode( '[woocommerce_checkout]' ) . '</section>';
	}

	/**
	 * Render the WooCommerce customer account, login and order-history area.
	 *
	 * @return string
	 */
	public static function render_account() {
		if ( ! function_exists( 'WC' ) || ! shortcode_exists( 'woocommerce_my_account' ) ) {
			return '';
		}

		self::enqueue_styles();
		return '<section class="gshoping-commerce-page gshoping-commerce-page--account">' . do_shortcode( '[woocommerce_my_account]' ) . '</section>';
	}

	/**
	 * Render WooCommerce guest order tracking by order number and billing email.
	 *
	 * @return string
	 */
	public static function render_order_tracking() {
		if ( ! function_exists( 'WC' ) || ! shortcode_exists( 'woocommerce_order_tracking' ) ) {
			return '';
		}

		self::enqueue_styles();
		return '<section class="gshoping-commerce-page gshoping-commerce-page--tracking">' . do_shortcode( '[woocommerce_order_tracking]' ) . '</section>';
	}

	/**
	 * Replace the standard single-product content with the Gshoping detail layout.
	 *
	 * @param string $content Original post content.
	 * @return string
	 */
	public static function filter_product_content( $content ) {
		if ( ! is_singular( 'product' ) || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}

		$product_id = get_the_ID();
		$detail     = self::render_product_detail( $product_id );
		return '' !== $detail ? $detail : $content;
	}

	/**
	 * Render a WooCommerce product detail page.
	 *
	 * @param int $product_id Product ID.
	 * @return string
	 */
	public static function render_product_detail( $product_id ) {
		$detail_product = wc_get_product( absint( $product_id ) );
		if ( ! $detail_product || 'publish' !== get_post_status( $detail_product->get_id() ) || ! $detail_product->is_visible() ) {
			return '';
		}

		self::enqueue_styles();
		$image_ids = array_filter( array_merge( array( $detail_product->get_image_id() ), $detail_product->get_gallery_image_ids() ) );
		ob_start();
		?>
		<article class="gshoping-product-detail">
			<div class="gshoping-product-detail__gallery">
				<?php echo wp_kses_post( $detail_product->get_image( 'woocommerce_single', array( 'loading' => 'eager' ) ) ); ?>
				<?php if ( count( $image_ids ) > 1 ) : ?>
					<div class="gshoping-product-detail__thumbs" aria-label="<?php echo esc_attr__( 'Product gallery', 'gshoping' ); ?>">
						<?php foreach ( array_slice( $image_ids, 1 ) as $image_id ) : ?>
							<?php echo wp_kses_post( wp_get_attachment_image( $image_id, 'woocommerce_thumbnail', false, array( 'loading' => 'lazy' ) ) ); ?>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>
			</div>
			<div class="gshoping-product-detail__info">
				<h1 class="gshoping-product-detail__title"><?php echo esc_html( $detail_product->get_name() ); ?></h1>
				<div class="gshoping-product-detail__price"><?php echo wp_kses_post( $detail_product->get_price_html() ); ?></div>
				<p class="gshoping-product-detail__stock"><?php echo esc_html( $detail_product->is_in_stock() ? __( 'In stock', 'gshoping' ) : __( 'Out of stock', 'gshoping' ) ); ?></p>
				<?php if ( $detail_product->get_short_description() ) : ?>
					<div class="gshoping-product-detail__description"><?php echo wp_kses_post( wpautop( $detail_product->get_short_description() ) ); ?></div>
				<?php endif; ?>
				<?php
				global $product;
				$previous_product = $product;
				$product          = $detail_product;
				ob_start();
				woocommerce_template_single_add_to_cart();
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WooCommerce generates trusted form markup.
				echo ob_get_clean();
				$product = $previous_product;
				?>
			</div>
			<?php if ( $detail_product->get_description() ) : ?>
				<section class="gshoping-product-detail__full-description">
					<h2><?php echo esc_html__( 'Product description', 'gshoping' ); ?></h2>
					<?php echo wp_kses_post( wpautop( $detail_product->get_description() ) ); ?>
				</section>
			<?php endif; ?>
		</article>
		<?php
		return ob_get_clean();
	}

	/**
	 * Render the storefront homepage.
	 *
	 * @param array $attributes Shortcode attributes.
	 * @return string
	 */
	public static function render( $attributes = array() ) {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return '';
		}

		$attributes = shortcode_atts( array( 'products' => 12 ), $attributes, 'gshoping_storefront' );
		$limit       = max( 1, min( 48, absint( $attributes['products'] ) ) );
		$search      = isset( $_GET['gshoping_search'] ) ? sanitize_text_field( wp_unslash( $_GET['gshoping_search'] ) ) : '';
		$category_id = isset( $_GET['gshoping_category'] ) ? absint( $_GET['gshoping_category'] ) : 0;
		$brand_id    = isset( $_GET['gshoping_brand'] ) ? absint( $_GET['gshoping_brand'] ) : 0;
		$sort        = isset( $_GET['gshoping_sort'] ) ? sanitize_key( wp_unslash( $_GET['gshoping_sort'] ) ) : 'newest';
		$page        = isset( $_GET['gshoping_page'] ) ? max( 1, absint( $_GET['gshoping_page'] ) ) : 1;
		$category    = $category_id ? get_term( $category_id, 'product_cat' ) : false;
		$brand       = $brand_id ? get_term( $brand_id, 'product_brand' ) : false;
		if ( is_wp_error( $category ) ) {
			$category = false;
		}
		if ( is_wp_error( $brand ) ) {
			$brand = false;
		}

		$excluded_visibility = array( 'exclude-from-catalog' );
		if ( '' !== $search ) {
			$excluded_visibility[] = 'exclude-from-search';
		}
		if ( 'yes' === get_option( 'woocommerce_hide_out_of_stock_items' ) ) {
			$excluded_visibility[] = 'outofstock';
		}

		$tax_query = array( 'relation' => 'AND' );
		$tax_query[] = array(
			'taxonomy' => 'product_visibility',
			'field'    => 'slug',
			'terms'    => $excluded_visibility,
			'operator' => 'NOT IN',
		);
		if ( $category instanceof WP_Term ) {
			$tax_query[] = array(
				'taxonomy' => 'product_cat',
				'field'    => 'term_id',
				'terms'    => array( $category->term_id ),
			);
		}
		if ( $brand instanceof WP_Term ) {
			$tax_query[] = array(
				'taxonomy' => 'product_brand',
				'field'    => 'term_id',
				'terms'    => array( $brand->term_id ),
			);
		}

		$order_args = array(
			'newest'     => array(
				'orderby' => 'date',
				'order'   => 'DESC',
			),
			'price_low'  => array(
				'meta_key' => '_price',
				'orderby'  => 'meta_value_num',
				'order'    => 'ASC',
			),
			'price_high' => array(
				'meta_key' => '_price',
				'orderby'  => 'meta_value_num',
				'order'    => 'DESC',
			),
			'name'       => array(
				'orderby' => 'title',
				'order'   => 'ASC',
			),
		);
		if ( ! isset( $order_args[ $sort ] ) ) {
			$sort = 'newest';
		}

		$query_args = array_merge(
			array(
				'post_type'           => 'product',
				'post_status'         => 'publish',
				'posts_per_page'      => $limit,
				'paged'               => $page,
				'ignore_sticky_posts' => true,
				'tax_query'           => $tax_query,
			),
			$order_args[ $sort ]
		);
		if ( '' !== $search ) {
			$query_args['s'] = $search;
		}

		$product_query = new WP_Query( $query_args );
		$products      = array_filter( array_map( 'wc_get_product', $product_query->posts ) );
		$categories    = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => true,
				'number'     => 30,
				'orderby'    => 'name',
				'order'      => 'ASC',
			)
		);
		$brands        = get_terms(
			array(
				'taxonomy'   => 'product_brand',
				'hide_empty' => true,
				'number'     => 50,
				'orderby'    => 'name',
				'order'      => 'ASC',
			)
		);
		if ( is_wp_error( $categories ) ) {
			$categories = array();
		}
		if ( is_wp_error( $brands ) ) {
			$brands = array();
		}

		self::enqueue_styles();
		$page_url = get_permalink();
		if ( ! $page_url ) {
			$page_url = home_url( '/' );
		}

		ob_start();
		?>
		<section class="gshoping-storefront" aria-label="<?php echo esc_attr__( 'Online shop', 'gshoping' ); ?>">
			<header class="gshoping-storefront__header">
				<h1 class="gshoping-storefront__title"><?php echo esc_html( get_bloginfo( 'name' ) ); ?></h1>
				<form class="gshoping-storefront__search" method="get" action="<?php echo esc_url( $page_url ); ?>">
					<label class="screen-reader-text" for="gshoping-storefront-search"><?php echo esc_html__( 'Search products', 'gshoping' ); ?></label>
					<input id="gshoping-storefront-search" type="search" name="gshoping_search" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php echo esc_attr__( 'Search products…', 'gshoping' ); ?>">
					<button type="submit"><?php echo esc_html__( 'Search', 'gshoping' ); ?></button>
				</form>
			</header>
			<?php if ( ! empty( $categories ) ) : ?>
				<nav aria-label="<?php echo esc_attr__( 'Product categories', 'gshoping' ); ?>">
					<ul class="gshoping-storefront__categories">
						<li><a href="<?php echo esc_url( remove_query_arg( array( 'gshoping_category', 'gshoping_search' ), $page_url ) ); ?>"><?php echo esc_html__( 'All products', 'gshoping' ); ?></a></li>
						<?php foreach ( $categories as $term ) : ?>
							<li><a href="<?php echo esc_url( add_query_arg( 'gshoping_category', $term->term_id, $page_url ) ); ?>"><?php echo esc_html( $term->name ); ?></a></li>
						<?php endforeach; ?>
					</ul>
				</nav>
			<?php endif; ?>
			<form class="gshoping-storefront__filters" method="get" action="<?php echo esc_url( $page_url ); ?>">
				<?php if ( '' !== $search ) : ?>
					<input type="hidden" name="gshoping_search" value="<?php echo esc_attr( $search ); ?>">
				<?php endif; ?>
				<label class="screen-reader-text" for="gshoping-storefront-brand"><?php echo esc_html__( 'Filter by brand', 'gshoping' ); ?></label>
				<select id="gshoping-storefront-brand" name="gshoping_brand" onchange="this.form.submit()">
					<option value=""><?php echo esc_html__( 'All brands', 'gshoping' ); ?></option>
					<?php foreach ( $brands as $brand_term ) : ?>
						<option value="<?php echo esc_attr( $brand_term->term_id ); ?>" <?php selected( $brand_id, $brand_term->term_id ); ?>><?php echo esc_html( $brand_term->name ); ?></option>
					<?php endforeach; ?>
				</select>
				<label class="screen-reader-text" for="gshoping-storefront-sort"><?php echo esc_html__( 'Sort products', 'gshoping' ); ?></label>
				<select id="gshoping-storefront-sort" name="gshoping_sort" onchange="this.form.submit()">
					<option value="newest" <?php selected( $sort, 'newest' ); ?>><?php echo esc_html__( 'Newest first', 'gshoping' ); ?></option>
					<option value="price_low" <?php selected( $sort, 'price_low' ); ?>><?php echo esc_html__( 'Price: low to high', 'gshoping' ); ?></option>
					<option value="price_high" <?php selected( $sort, 'price_high' ); ?>><?php echo esc_html__( 'Price: high to low', 'gshoping' ); ?></option>
					<option value="name" <?php selected( $sort, 'name' ); ?>><?php echo esc_html__( 'Name: A to Z', 'gshoping' ); ?></option>
				</select>
				<?php if ( $category_id ) : ?>
					<input type="hidden" name="gshoping_category" value="<?php echo esc_attr( $category_id ); ?>">
				<?php endif; ?>
			</form>
			<h2><?php echo esc_html( $category instanceof WP_Term ? $category->name : ( $brand instanceof WP_Term ? $brand->name : ( '' !== $search ? __( 'Search results', 'gshoping' ) : __( 'Latest products', 'gshoping' ) ) ) ); ?></h2>
			<?php if ( empty( $products ) ) : ?>
				<p class="gshoping-storefront__empty"><?php echo esc_html__( 'No products are available for this selection yet.', 'gshoping' ); ?></p>
			<?php else : ?>
				<div class="gshoping-storefront__grid">
					<?php foreach ( $products as $product ) : ?>
						<article class="gshoping-storefront__card">
							<a class="gshoping-storefront__image" href="<?php echo esc_url( $product->get_permalink() ); ?>"><?php echo wp_kses_post( $product->get_image( 'woocommerce_thumbnail', array( 'loading' => 'lazy' ) ) ); ?></a>
							<h3 class="gshoping-storefront__name"><a href="<?php echo esc_url( $product->get_permalink() ); ?>"><?php echo esc_html( $product->get_name() ); ?></a></h3>
							<span class="gshoping-storefront__price"><?php echo wp_kses_post( $product->get_price_html() ); ?></span>
							<a class="gshoping-storefront__button" href="<?php echo esc_url( $product->add_to_cart_url() ); ?>"><?php echo esc_html( $product->add_to_cart_text() ); ?></a>
						</article>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>
			<?php if ( $product_query->max_num_pages > 1 ) : ?>
				<nav class="gshoping-storefront__pagination" aria-label="<?php echo esc_attr__( 'Product pages', 'gshoping' ); ?>">
					<?php
					$pagination = paginate_links(
						array(
							'base'      => add_query_arg( 'gshoping_page', '%#%', $page_url ),
							'format'    => '',
							'current'   => $page,
							'total'     => (int) $product_query->max_num_pages,
							'type'      => 'list',
							'prev_text' => __( 'Previous', 'gshoping' ),
							'next_text' => __( 'Next', 'gshoping' ),
							'add_args'  => array_filter(
								array(
									'gshoping_search'   => $search,
									'gshoping_category' => $category_id,
									'gshoping_brand'    => $brand_id,
									'gshoping_sort'     => $sort,
								)
							),
						)
					);
					echo wp_kses_post( $pagination );
					?>
				</nav>
			<?php endif; ?>
		</section>
		<?php
		return ob_get_clean();
	}
}
