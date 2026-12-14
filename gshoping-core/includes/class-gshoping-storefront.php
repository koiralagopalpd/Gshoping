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
			'@media(max-width:900px){.gshoping-storefront__grid{grid-template-columns:repeat(3,minmax(0,1fr))}}' .
			'@media(max-width:600px){.gshoping-storefront{padding:16px 10px}.gshoping-storefront__grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}.gshoping-storefront__card{padding:8px}.gshoping-storefront__search{width:100%}}'
		);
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

		$attributes = shortcode_atts( array( 'products' => 8 ), $attributes, 'gshoping_storefront' );
		$limit      = max( 1, min( 24, absint( $attributes['products'] ) ) );
		$search     = isset( $_GET['gshoping_search'] ) ? sanitize_text_field( wp_unslash( $_GET['gshoping_search'] ) ) : '';
		$category_id = isset( $_GET['gshoping_category'] ) ? absint( $_GET['gshoping_category'] ) : 0;
		$category   = $category_id ? get_term( $category_id, 'product_cat' ) : false;
		if ( is_wp_error( $category ) ) {
			$category = false;
		}

		$query = array(
			'status'   => 'publish',
			'limit'    => $limit,
			'orderby'  => 'date',
			'order'    => 'DESC',
			'visibility' => 'visible',
		);
		if ( '' !== $search ) {
			$query['search'] = $search;
		}
		if ( $category instanceof WP_Term ) {
			$query['category'] = array( $category->slug );
		}

		$products   = wc_get_products( $query );
		$categories = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => true,
				'number'     => 12,
				'orderby'    => 'name',
				'order'      => 'ASC',
			)
		);
		if ( is_wp_error( $categories ) ) {
			$categories = array();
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
			<h2><?php echo esc_html( $category instanceof WP_Term ? $category->name : ( '' !== $search ? __( 'Search results', 'gshoping' ) : __( 'Latest products', 'gshoping' ) ) ); ?></h2>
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
		</section>
		<?php
		return ob_get_clean();
	}
}
