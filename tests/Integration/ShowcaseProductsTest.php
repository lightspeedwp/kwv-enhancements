<?php
/**
 * @package KWV_Enhancements
 */

namespace KWV\Enhancements\Tests\Integration;

use KWV\Enhancements\ShowcaseProducts;

/**
 * `showcase`-tagged products: listed only on the brand showcase, never sold.
 *
 * @covers \KWV\Enhancements\ShowcaseProducts
 */
final class ShowcaseProductsTest extends TestCase {

	/** @var ShowcaseProducts */
	private $showcase;

	/** @var int */
	private $tagged;

	/** @var int */
	private $untagged;

	public function set_up(): void {
		parent::set_up();
		$this->showcase = new ShowcaseProducts();
		$this->tagged   = $this->product( 'Showcase bottle', true );
		$this->untagged = $this->product( 'Shop bottle' );
	}

	public function tear_down(): void {
		set_query_var( ShowcaseProducts::VIEW_QUERY_VAR, '' );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	private function product( string $name, bool $showcase = false, string $type = 'simple' ): int {
		$product = 'variable' === $type ? new \WC_Product_Variable() : new \WC_Product_Simple();
		$product->set_name( $name );
		$product->set_status( 'publish' );

		if ( 'simple' === $type ) {
			$product->set_regular_price( '100' );
		}

		$id = $product->save();

		if ( $showcase ) {
			wp_set_object_terms( $id, ShowcaseProducts::TAG, ShowcaseProducts::TAG_TAXONOMY );
		}

		return $id;
	}

	/**
	 * IDs a product query returns, with the module under test filtering it.
	 *
	 * @param array $args WP_Query args.
	 * @return int[]
	 */
	private function query( array $args = array() ): array {
		add_action( 'pre_get_posts', array( $this->showcase, 'exclude_from_listings' ), 20 );

		$query = new \WP_Query(
			$args + array(
				'post_type'      => 'product',
				'fields'         => 'ids',
				'posts_per_page' => -1,
				'orderby'        => 'ID',
				'order'          => 'ASC',
			)
		);

		remove_action( 'pre_get_posts', array( $this->showcase, 'exclude_from_listings' ), 20 );

		return array_map( 'intval', $query->posts );
	}

	private function in_loop( int $post_id ): void {
		$GLOBALS['post'] = get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the loop's global post.
		setup_postdata( $GLOBALS['post'] );
	}

	public function test_ids_are_the_tagged_products(): void {
		$this->assertSame( array( $this->tagged ), $this->showcase->ids() );
		$this->assertTrue( $this->showcase->is_showcase( $this->tagged ) );
		$this->assertTrue( $this->showcase->is_showcase( wc_get_product( $this->tagged ) ) );
		$this->assertFalse( $this->showcase->is_showcase( $this->untagged ) );
		$this->assertFalse( $this->showcase->is_showcase( 0 ) );
	}

	public function test_ids_are_empty_without_the_tag(): void {
		wp_delete_term( (int) get_term_by( 'slug', ShowcaseProducts::TAG, ShowcaseProducts::TAG_TAXONOMY )->term_id, ShowcaseProducts::TAG_TAXONOMY );

		$this->assertSame( array(), $this->showcase->ids() );
		$this->assertSame( array( $this->tagged, $this->untagged ), $this->query(), 'With no showcase tag, no product is left out of listings.' );
	}

	public function test_reset_cache_picks_up_new_tags(): void {
		$this->assertSame( array( $this->tagged ), $this->showcase->ids() );

		wp_set_object_terms( $this->untagged, ShowcaseProducts::TAG, ShowcaseProducts::TAG_TAXONOMY );
		$this->assertSame( array( $this->tagged ), $this->showcase->ids(), 'Cached for the request.' );

		$this->showcase->reset_cache();
		$this->assertSame( array( $this->tagged, $this->untagged ), $this->showcase->ids() );
	}

	public function test_variation_follows_its_parent(): void {
		$parent    = $this->product( 'Showcase range', true, 'variable' );
		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $parent );
		$variation->set_regular_price( '50' );
		$variation->save();

		$this->assertTrue( $this->showcase->is_showcase( $variation ) );
		$this->assertFalse( $this->showcase->filter_purchasable( true, $variation ) );
	}

	public function test_product_listings_leave_showcase_products_out(): void {
		$this->assertSame( array( $this->untagged ), $this->query() );
		$this->assertSame( array( $this->untagged ), $this->query( array( 'post_type' => array( 'product', 'post' ) ) ) );
		$this->assertSame( array( $this->untagged ), $this->query( array( 'post_type' => 'any' ) ) );
	}

	public function test_existing_tax_query_is_kept_and_nested(): void {
		$cat = self::factory()->term->create( array( 'taxonomy' => 'product_cat' ) );
		wp_set_object_terms( $this->tagged, $cat, 'product_cat' );
		wp_set_object_terms( $this->untagged, $cat, 'product_cat' );
		$other = $this->product( 'Elsewhere' );

		$ids = $this->query(
			array(
				'tax_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
					'relation' => 'OR',
					array(
						'taxonomy' => 'product_cat',
						'terms'    => array( $cat ),
					),
					array(
						'taxonomy' => ShowcaseProducts::TAG_TAXONOMY,
						'field'    => 'slug',
						'terms'    => array( ShowcaseProducts::TAG ),
					),
				),
			)
		);

		$this->assertSame( array( $this->untagged ), $ids );
		$this->assertNotContains( $other, $ids );
	}

	public function test_showcase_request_keeps_every_product(): void {
		set_query_var( ShowcaseProducts::VIEW_QUERY_VAR, ShowcaseProducts::SHOWCASE_VIEW );

		$this->assertTrue( $this->showcase->is_showcase_request() );
		$this->assertSame( array( $this->tagged, $this->untagged ), $this->query() );
	}

	public function test_queries_run_before_the_main_query_exists_do_not_fatal(): void {
		global $wp_query;

		$main     = $wp_query;
		$wp_query = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- plugins load before WordPress creates it.

		try {
			$this->assertFalse( $this->showcase->is_showcase_request() );
			$this->assertSame( array( $this->untagged ), $this->query() );
		} finally {
			$wp_query = $main; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}
	}

	public function test_query_carrying_the_showcase_view_keeps_every_product(): void {
		$this->assertSame( array( $this->tagged, $this->untagged ), $this->query( array( ShowcaseProducts::VIEW_QUERY_VAR => ShowcaseProducts::SHOWCASE_VIEW ) ) );
	}

	public function test_single_product_query_is_untouched(): void {
		$this->assertSame( array( $this->tagged ), $this->query( array( 'p' => $this->tagged ) ) );
	}

	public function test_admin_and_non_product_queries_are_untouched(): void {
		$this->assertFalse( $this->showcase->should_filter( new \WP_Query( array( 'post_type' => 'post' ) ) ) );
		$this->assertFalse( $this->showcase->should_filter( new \WP_Query() ) );

		set_current_screen( 'edit-product' );
		$this->assertSame( array( $this->tagged, $this->untagged ), $this->query() );
	}

	public function test_search_and_taxonomy_archives_are_filtered(): void {
		$search = new \WP_Query();
		$search->parse_query( array( 's' => 'bottle' ) );
		$this->assertTrue( $this->showcase->should_filter( $search ) );

		$archive = new \WP_Query();
		$archive->parse_query( array( 'product_cat' => 'wine' ) );
		$this->assertTrue( $this->showcase->should_filter( $archive ) );
	}

	public function test_non_query_argument_is_ignored(): void {
		// pre_get_posts can be fired with something other than a WP_Query; it must not error.
		$this->expectNotToPerformAssertions();
		$this->showcase->exclude_from_listings( null );
	}

	public function test_showcase_products_are_not_purchasable_and_show_no_price(): void {
		$tagged   = wc_get_product( $this->tagged );
		$untagged = wc_get_product( $this->untagged );

		$this->assertFalse( $this->showcase->filter_purchasable( true, $tagged ) );
		$this->assertTrue( $this->showcase->filter_purchasable( true, $untagged ) );
		$this->assertSame( '', $this->showcase->filter_price_html( '<span>R100</span>', $tagged ) );
		$this->assertSame( '<span>R100</span>', $this->showcase->filter_price_html( '<span>R100</span>', $untagged ) );

		// And through WooCommerce, with the plugin's own registration.
		$this->assertFalse( $tagged->is_purchasable() );
		$this->assertSame( '', $tagged->get_price_html() );
		$this->assertTrue( $untagged->is_purchasable() );
	}

	public function test_related_products_drop_showcase_products(): void {
		$this->assertSame( array( $this->untagged ), $this->showcase->filter_product_ids( array( $this->tagged, $this->untagged ) ) );
		$this->assertSame( 'not-an-array', $this->showcase->filter_product_ids( 'not-an-array' ) );
	}

	public function test_advanced_woo_search_excludes_showcase_products(): void {
		$excluded_elsewhere = 7; // An ID another plugin or setting already excludes.

		$this->assertSame(
			array( $excluded_elsewhere, $this->tagged ),
			$this->showcase->exclude_from_search( array( $excluded_elsewhere ) ),
			'Showcase products are added to the existing exclusions, which are kept.'
		);
		$this->assertSame(
			array( $this->tagged ),
			$this->showcase->exclude_from_search( array( $this->tagged ) ),
			'A showcase product already excluded is not added twice.'
		);
	}

	/**
	 * @dataProvider purchase_blocks
	 */
	public function test_purchase_blocks_are_dropped_for_showcase_products( array $block ): void {
		$this->in_loop( $this->tagged );
		$this->assertSame( '', $this->showcase->hide_purchase_blocks( '<div>buy</div>', $block ) );

		$this->in_loop( $this->untagged );
		$this->assertSame( '<div>buy</div>', $this->showcase->hide_purchase_blocks( '<div>buy</div>', $block ) );
	}

	public function purchase_blocks(): array {
		$blocks = array();

		foreach ( ShowcaseProducts::PURCHASE_BLOCKS as $name ) {
			$blocks[ $name ] = array( array( 'blockName' => $name ) );
		}

		return $blocks;
	}

	public function test_purchase_group_becomes_the_unavailable_note_for_showcase_products(): void {
		$group = array(
			'blockName' => 'core/group',
			'attrs'     => array( 'className' => 'is-style-x ' . ShowcaseProducts::PURCHASE_GROUP_CLASS ),
		);

		$this->in_loop( $this->tagged );
		$this->assertSame(
			'<p class="kwv-brand-slide__unavailable">Product Not Available Online</p>',
			$this->showcase->hide_purchase_blocks( '<div>buy</div>', $group )
		);

		$this->in_loop( $this->untagged );
		$this->assertSame( '<div>buy</div>', $this->showcase->hide_purchase_blocks( '<div>buy</div>', $group ) );
	}

	public function test_unavailable_note_text_is_filterable_and_escaped(): void {
		$filter = static function () {
			return 'Buy <b>elsewhere</b>';
		};
		add_filter( 'kwv_showcase_unavailable_message', $filter );
		$this->assertSame( '<p class="kwv-brand-slide__unavailable">Buy &lt;b&gt;elsewhere&lt;/b&gt;</p>', $this->showcase->unavailable_message() );
		remove_filter( 'kwv_showcase_unavailable_message', $filter );

		add_filter( 'kwv_showcase_unavailable_message', '__return_empty_string' );
		$this->assertSame( '', $this->showcase->unavailable_message() );
		remove_filter( 'kwv_showcase_unavailable_message', '__return_empty_string' );
	}

	/**
	 * Point the main query at a showcase listing these products.
	 *
	 * @param int[] $ids Product IDs on the page.
	 */
	private function showcase_of( array $ids ): void {
		set_query_var( ShowcaseProducts::VIEW_QUERY_VAR, ShowcaseProducts::SHOWCASE_VIEW );
		$GLOBALS['wp_query']->posts = array_map( 'get_post', $ids );
	}

	public function test_continue_to_shop_is_dropped_when_nothing_on_the_showcase_is_sold_here(): void {
		$buttons = array(
			'blockName' => 'core/buttons',
			'attrs'     => array( 'className' => ShowcaseProducts::CONTINUE_SHOPPING_CLASS ),
		);

		$this->showcase_of( array( $this->tagged ) );
		$this->assertTrue( $this->showcase->nothing_for_sale() );
		$this->assertSame( '', $this->showcase->hide_purchase_blocks( '<div>shop</div>', $buttons ) );

		// Plain IDs (a `fields => ids` main query) work too.
		$GLOBALS['wp_query']->posts = array( $this->tagged );
		$this->assertTrue( $this->showcase->nothing_for_sale() );

		$this->showcase_of( array( $this->tagged, $this->untagged ) );
		$this->assertFalse( $this->showcase->nothing_for_sale() );
		$this->assertSame( '<div>shop</div>', $this->showcase->hide_purchase_blocks( '<div>shop</div>', $buttons ) );

		// Other buttons are left alone.
		$this->showcase_of( array( $this->tagged ) );
		$this->assertSame( '<div>b</div>', $this->showcase->hide_purchase_blocks( '<div>b</div>', array( 'blockName' => 'core/buttons' ) ) );
	}

	public function test_continue_to_shop_stays_on_other_pages_and_on_an_empty_showcase(): void {
		$GLOBALS['wp_query']->posts = array( get_post( $this->tagged ) );
		$this->assertFalse( $this->showcase->nothing_for_sale(), 'Not a showcase page.' );

		$this->showcase_of( array() );
		$this->assertFalse( $this->showcase->nothing_for_sale(), 'No products at all.' );
	}

	public function test_other_blocks_are_kept_for_showcase_products(): void {
		$this->in_loop( $this->tagged );

		$this->assertSame( '<p>t</p>', $this->showcase->hide_purchase_blocks( '<p>t</p>', array( 'blockName' => 'core/post-title' ) ) );
		$this->assertSame( '<p>g</p>', $this->showcase->hide_purchase_blocks( '<p>g</p>', array( 'blockName' => 'core/group' ) ) );
		$this->assertSame(
			'<p>g</p>',
			$this->showcase->hide_purchase_blocks(
				'<p>g</p>',
				array(
					'blockName' => 'core/group',
					'attrs'     => array( 'className' => 'kwv-brand-slide__purchase-x' ),
				)
			)
		);
		$this->assertSame( '<p>f</p>', $this->showcase->hide_purchase_blocks( '<p>f</p>', array() ) );
	}

	public function test_showcase_brand_sends_any_showcase_product_to_its_first_brand(): void {
		$variable = $this->product( 'Showcase range', true, 'variable' );
		$brand_b  = self::factory()->term->create(
			array(
				'taxonomy' => ShowcaseProducts::BRAND_TAXONOMY,
				'name'     => 'Bravo',
			)
		);
		$brand_a  = self::factory()->term->create(
			array(
				'taxonomy' => ShowcaseProducts::BRAND_TAXONOMY,
				'name'     => 'alpha',
			)
		);
		wp_set_object_terms( $variable, array( $brand_b, $brand_a ), ShowcaseProducts::BRAND_TAXONOMY );

		$brand = $this->showcase->showcase_brand( null, wc_get_product( $variable ) );
		$this->assertSame( $brand_a, $brand->term_id );

		// Through the theme's filter, with the plugin's own registration.
		$this->assertSame( $brand_a, apply_filters( 'kwv_product_showcase_brand', null, wc_get_product( $variable ) )->term_id );
	}

	public function test_showcase_brand_leaves_other_cases_alone(): void {
		$chosen = get_term( self::factory()->term->create( array( 'taxonomy' => ShowcaseProducts::BRAND_TAXONOMY ) ) );

		$this->assertSame( $chosen, $this->showcase->showcase_brand( $chosen, wc_get_product( $this->tagged ) ) );
		$this->assertNull( $this->showcase->showcase_brand( null, wc_get_product( $this->untagged ) ) );
		$this->assertNull( $this->showcase->showcase_brand( null, 'not-a-product' ) );
		$this->assertNull( $this->showcase->showcase_brand( null, wc_get_product( $this->tagged ) ), 'No brand assigned.' );
	}
}
