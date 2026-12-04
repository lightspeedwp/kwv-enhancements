<?php
/**
 * Showcase products: shown on their brand showcase, never sold here.
 *
 * Some brands' products are sold only on the brand's own website. KWV tags
 * those products `showcase` (an ordinary WooCommerce product tag). A tagged
 * product:
 *
 * - appears on its brand showcase slider (`/brand/{brand}/showcase/`, owned
 *   by the kwv-theme-2026 theme, inc/brand-page.php) with no price, no Add to
 *   Cart button and no stock line, and "Product Not Available Online" in their
 *   place. The brand's website link on that page is where visitors buy it.
 *   When every product on the showcase is a showcase product, the page's
 *   "Continue to Shop" button is dropped too (the theme's slider script hides
 *   it per slide when only some are);
 * - is left out of every other product listing: the Shop, category and tag
 *   archives, the brand shop grid (`/brand/{brand}/`), site search, the
 *   Advanced Woo Search dropdown, Product Collection blocks (related, new,
 *   etc.) and the Store API that the product filter blocks read;
 * - cannot be bought: it is not purchasable, so an old `?add-to-cart=` link or
 *   a Store API request cannot put it in a cart, and its price is not shown;
 * - keeps the theme's product-page redirect to its brand showcase, whatever
 *   its product type.
 *
 * Nothing here changes the product data. Removing the tag restores the
 * product everywhere.
 *
 * @package KWV_Enhancements
 */

namespace KWV\Enhancements;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Hides `showcase`-tagged products from the catalogue and takes them off sale.
 */
class ShowcaseProducts implements Module {

	/**
	 * The product tag (slug) that marks a showcase product.
	 */
	public const TAG = 'showcase';

	/**
	 * The product tag taxonomy.
	 */
	public const TAG_TAXONOMY = 'product_tag';

	/**
	 * The WooCommerce Brands taxonomy.
	 */
	public const BRAND_TAXONOMY = 'product_brand';

	/**
	 * Query var the theme sets on a brand showcase request, and its value.
	 * Mirrors Kwv\BrandPage\VIEW_QUERY_VAR and SHOWCASE_ENDPOINT in the theme.
	 */
	public const VIEW_QUERY_VAR = 'kwv_brand_view';
	public const SHOWCASE_VIEW  = 'showcase';

	/**
	 * Blocks that sell a product. Dropped for showcase products.
	 */
	public const PURCHASE_BLOCKS = array(
		'woocommerce/product-price',
		'woocommerce/product-button',
		'woocommerce/product-stock-indicator',
		'woocommerce/add-to-cart-form',
		'woocommerce/add-to-cart-with-options',
	);

	/**
	 * Class of the theme's "Price And Add To Cart" group in the Brand Product
	 * Slide (parts/brand-product-slide.html). Dropped whole for a showcase
	 * product, so its empty wrapper leaves no gap in the slide.
	 */
	public const PURCHASE_GROUP_CLASS = 'kwv-brand-slide__purchase';

	/**
	 * Class of the message shown in place of the purchase group. The theme's
	 * slider script (assets/js/brand-slider.js) looks for it to hide "Continue
	 * to Shop" while a showcase product is on screen.
	 */
	public const UNAVAILABLE_CLASS = 'kwv-brand-slide__unavailable';

	/**
	 * Class of the showcase page's "Continue to Shop" buttons
	 * (kwv-theme-2026, patterns/woo-brand-archive.php).
	 */
	public const CONTINUE_SHOPPING_CLASS = 'kwv-continue-shopping';

	/**
	 * IDs of the showcase products, cached for the request.
	 *
	 * @var int[]|null
	 */
	private $ids = null;

	/**
	 * Register the module's hooks.
	 */
	public function register(): void {
		add_action( 'pre_get_posts', array( $this, 'exclude_from_listings' ), 20 );
		add_filter( 'woocommerce_is_purchasable', array( $this, 'filter_purchasable' ), 10, 2 );
		add_filter( 'woocommerce_variation_is_purchasable', array( $this, 'filter_purchasable' ), 10, 2 );
		add_filter( 'woocommerce_get_price_html', array( $this, 'filter_price_html' ), 10, 2 );
		add_filter( 'woocommerce_related_products', array( $this, 'filter_product_ids' ) );
		add_filter( 'aws_exclude_products', array( $this, 'exclude_from_search' ) );
		add_filter( 'render_block', array( $this, 'hide_purchase_blocks' ), 10, 2 );
		add_filter( 'kwv_product_showcase_brand', array( $this, 'showcase_brand' ), 10, 2 );
		add_action( 'set_object_terms', array( $this, 'reset_cache' ) );
	}

	/**
	 * IDs of every product tagged `showcase`.
	 *
	 * Read straight from the term relationships, not through WP_Query, so it
	 * never re-enters {@see exclude_from_listings()}.
	 *
	 * @return int[]
	 */
	public function ids(): array {

		// Before WooCommerce registers the tag taxonomy (a plugin querying
		// while it loads), there is nothing to read yet: don't cache that.
		if ( ! taxonomy_exists( self::TAG_TAXONOMY ) ) {
			return array();
		}

		if ( null === $this->ids ) {
			$term = get_term_by( 'slug', self::TAG, self::TAG_TAXONOMY );
			$ids  = $term ? get_objects_in_term( (int) $term->term_id, self::TAG_TAXONOMY ) : array();

			$this->ids = is_array( $ids ) ? array_values( array_map( 'intval', $ids ) ) : array();
		}

		return $this->ids;
	}

	/**
	 * Forget the cached IDs (a product's tags changed).
	 */
	public function reset_cache(): void {
		$this->ids = null;
	}

	/**
	 * Whether a product is a showcase product.
	 *
	 * @param \WC_Product|int $product A product or product ID.
	 * @return bool
	 */
	public function is_showcase( $product ): bool {

		$id = $product instanceof \WC_Product ? $product->get_id() : (int) $product;

		if ( $id <= 0 ) {
			return false;
		}

		// A variation carries its parent's tags.
		if ( $product instanceof \WC_Product && $product->get_parent_id() ) {
			$id = $product->get_parent_id();
		}

		return in_array( $id, $this->ids(), true );
	}

	/**
	 * Whether this request is a brand showcase page.
	 *
	 * False before WordPress has set up the main query: other plugins run
	 * product queries while they load (dev's Role Based Pricing plugin does),
	 * and get_query_var() fatals without a global WP_Query.
	 *
	 * @return bool
	 */
	public function is_showcase_request(): bool {
		global $wp_query;

		if ( ! $wp_query instanceof \WP_Query ) {
			return false;
		}

		return self::SHOWCASE_VIEW === get_query_var( self::VIEW_QUERY_VAR );
	}

	/**
	 * Leave showcase products out of a front-end product listing.
	 *
	 * Applies to front-end listings that can return products: the main shop,
	 * taxonomy and search queries, Product Collection blocks and the Store API.
	 * Skipped on the brand showcase (where these products belong), on single
	 * views (so the product page still loads and redirects to its showcase),
	 * in wp-admin and in other REST requests (the editor and the WooCommerce
	 * admin API keep seeing every product).
	 *
	 * @param mixed $query The query about to run (a WP_Query).
	 */
	public function exclude_from_listings( $query ): void {

		if ( ! $query instanceof \WP_Query || ! $this->should_filter( $query ) ) {
			return;
		}

		$term = get_term_by( 'slug', self::TAG, self::TAG_TAXONOMY );

		if ( ! $term || ! $this->ids() ) {
			return;
		}

		$exclude = array(
			'taxonomy' => self::TAG_TAXONOMY,
			'field'    => 'term_id',
			'terms'    => array( (int) $term->term_id ),
			'operator' => 'NOT IN',
		);

		$existing = $query->get( 'tax_query' );

		// Nest any existing clauses, so an OR relation among them can't let
		// a showcase product through.
		$query->set(
			'tax_query',
			empty( $existing ) ? array( $exclude ) : array(
				'relation' => 'AND',
				$existing,
				$exclude,
			)
		);
	}

	/**
	 * Whether a query is a front-end product listing this module filters.
	 *
	 * @param \WP_Query $query The query.
	 * @return bool
	 */
	public function should_filter( \WP_Query $query ): bool {

		if ( is_admin() && ! wp_doing_ajax() ) {
			return false;
		}

		if ( defined( 'REST_REQUEST' ) && REST_REQUEST && ! $this->is_store_api_request() ) {
			return false;
		}

		if ( $query->is_singular() || $this->is_showcase_request() || self::SHOWCASE_VIEW === $query->get( self::VIEW_QUERY_VAR ) ) {
			return false;
		}

		$post_type = $query->get( 'post_type' );

		if ( empty( $post_type ) ) {
			// Search and taxonomy archives default to every matching type.
			return $query->is_search() || $query->is_tax();
		}

		$post_types = (array) $post_type;

		return in_array( 'product', $post_types, true ) || in_array( 'any', $post_types, true );
	}

	/**
	 * Whether this is a WooCommerce Store API request (the product filter
	 * blocks and the cart read products through it).
	 *
	 * @return bool
	 */
	private function is_store_api_request(): bool {
		return function_exists( 'WC' ) && WC()->is_store_api_request();
	}

	/**
	 * A showcase product cannot be bought here.
	 *
	 * @param bool        $purchasable Whether WooCommerce considers it purchasable.
	 * @param \WC_Product $product     The product.
	 * @return bool
	 */
	public function filter_purchasable( $purchasable, $product ) {
		return $this->is_showcase( $product ) ? false : $purchasable;
	}

	/**
	 * A showcase product shows no price.
	 *
	 * @param string      $html    The price HTML.
	 * @param \WC_Product $product The product.
	 * @return string
	 */
	public function filter_price_html( $html, $product ) {
		return $this->is_showcase( $product ) ? '' : $html;
	}

	/**
	 * Remove showcase products from a list of product IDs (related products).
	 *
	 * @param mixed $ids Product IDs (an int[] from WooCommerce).
	 * @return mixed
	 */
	public function filter_product_ids( $ids ) {

		if ( ! is_array( $ids ) || ! $this->ids() ) {
			return $ids;
		}

		return array_values( array_diff( array_map( 'intval', $ids ), $this->ids() ) );
	}

	/**
	 * Keep showcase products out of Advanced Woo Search results.
	 *
	 * @param int[] $ids Product IDs AWS already excludes.
	 * @return int[]
	 */
	public function exclude_from_search( $ids ) {
		return array_values( array_unique( array_merge( array_map( 'intval', (array) $ids ), $this->ids() ) ) );
	}

	/**
	 * Drop the price, Add to Cart and stock blocks for a showcase product.
	 *
	 * The product comes from the loop (each Product Collection slide sets the
	 * global post), so this works however KWV arranges the slide in the Site
	 * Editor. The theme's "Price And Add To Cart" group is replaced whole by
	 * the "not available online" message. On a showcase page where no product
	 * is sold here, "Continue to Shop" is dropped.
	 *
	 * @param string $block_content The rendered block.
	 * @param array  $block         The parsed block.
	 * @return string
	 */
	public function hide_purchase_blocks( $block_content, $block ) {

		$name = isset( $block['blockName'] ) ? (string) $block['blockName'] : '';

		if ( in_array( $name, self::PURCHASE_BLOCKS, true ) ) {
			return $this->is_showcase( (int) get_the_ID() ) ? '' : $block_content;
		}

		if ( 'core/group' === $name && $this->has_class( $block, self::PURCHASE_GROUP_CLASS ) ) {
			return $this->is_showcase( (int) get_the_ID() ) ? $this->unavailable_message() : $block_content;
		}

		if ( 'core/buttons' === $name && $this->has_class( $block, self::CONTINUE_SHOPPING_CLASS ) && $this->nothing_for_sale() ) {
			return '';
		}

		return $block_content;
	}

	/**
	 * The note shown on a showcase product's slide instead of its price and
	 * Add to Cart button.
	 *
	 * @return string Paragraph markup, or '' when the filter blanks the text.
	 */
	public function unavailable_message(): string {

		/**
		 * Filters the note shown on a showcase product's slide. Return an empty
		 * string to show nothing.
		 *
		 * @param string $message The note's text.
		 */
		$message = (string) apply_filters( 'kwv_showcase_unavailable_message', __( 'Product Not Available Online', 'kwv-enhancements' ) );

		if ( '' === trim( $message ) ) {
			return '';
		}

		return sprintf( '<p class="%1$s">%2$s</p>', esc_attr( self::UNAVAILABLE_CLASS ), esc_html( $message ) );
	}

	/**
	 * Whether this is a showcase page on which no product is sold here: every
	 * product in the main query is a showcase product.
	 *
	 * @return bool
	 */
	public function nothing_for_sale(): bool {
		global $wp_query;

		if ( ! $this->is_showcase_request() || empty( $wp_query->posts ) ) {
			return false;
		}

		foreach ( $wp_query->posts as $post ) {
			if ( ! $this->is_showcase( $post instanceof \WP_Post ? $post->ID : (int) $post ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether a parsed block carries a class in its Additional CSS classes.
	 *
	 * @param array  $block      The parsed block.
	 * @param string $class_name The class to look for.
	 * @return bool
	 */
	private function has_class( array $block, string $class_name ): bool {
		$classes = isset( $block['attrs']['className'] ) ? (string) $block['attrs']['className'] : '';

		return in_array( $class_name, preg_split( '/\s+/', $classes ), true );
	}

	/**
	 * Send every showcase product's page to its brand showcase.
	 *
	 * The theme redirects only visible simple products (others need their own
	 * page to choose options). A showcase product is never bought here, so it
	 * goes to its showcase whatever its type. A product in several brands
	 * goes to the first by name, as in the theme.
	 *
	 * @param \WP_Term|null $brand   The theme's choice, or null.
	 * @param mixed         $product The product (a WC_Product).
	 * @return \WP_Term|null
	 */
	public function showcase_brand( $brand, $product ) {

		if ( $brand instanceof \WP_Term || ! $product instanceof \WC_Product || ! $this->is_showcase( $product ) ) {
			return $brand;
		}

		$brands = get_the_terms( $product->get_id(), self::BRAND_TAXONOMY );

		if ( ! is_array( $brands ) || ! $brands ) {
			return $brand;
		}

		usort(
			$brands,
			static function ( $a, $b ) {
				return strcasecmp( $a->name, $b->name );
			}
		);

		return $brands[0];
	}
}
