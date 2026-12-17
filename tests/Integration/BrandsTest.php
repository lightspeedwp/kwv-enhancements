<?php
/**
 * @package KWV_Enhancements
 */

namespace KWV\Enhancements\Tests\Integration;

use KWV\Enhancements\Brands;
use KWV\Enhancements\Tests\Support\Snapshots;

/**
 * Brand page content: the kwv/brand source, the empty-field render filter and
 * the kwv/brand-awards block, which shows the awards of the product it sits in
 * (docs/brand-pages.md).
 *
 * @covers \KWV\Enhancements\Brands
 */
final class BrandsTest extends TestCase {

	use Snapshots;

	/** @var Brands */
	private $brands;

	/** @var \WP_Term */
	private $brand;

	public function set_up(): void {
		parent::set_up();
		$this->brands = new Brands();
		$this->brand  = get_term(
			self::factory()->term->create(
				array(
					'taxonomy' => Brands::TAXONOMY,
					'name'     => 'Laborie',
				)
			),
			Brands::TAXONOMY
		);
	}

	private function meta( string $key, $value ): void {
		update_term_meta( $this->brand->term_id, Brands::FIELD_PREFIX . $key, $value );
	}

	private function view_brand(): void {
		$this->go_to( get_term_link( $this->brand ) );
	}

	/**
	 * A product of the test brand with these award images stored.
	 *
	 * @param mixed $awards The stored gallery value.
	 * @return int
	 */
	private function product_with_awards( $awards ): int {
		$id = $this->brand_product( 'Awarded' );
		update_post_meta( $id, Brands::PRODUCT_AWARDS_FIELD, $awards );

		return $id;
	}

	/**
	 * Render the awards block as a product loop does: with the product's ID
	 * and post type as block context.
	 *
	 * @param int $product_id The product.
	 * @return string
	 */
	private function render_in_loop( int $product_id ): string {
		$parsed = parse_blocks( '<!-- wp:kwv/brand-awards /-->' )[0];

		return ( new \WP_Block(
			$parsed,
			array(
				'postId'   => $product_id,
				'postType' => 'product',
			)
		) )->render();
	}

	public function test_woocommerce_brands_taxonomy_exists(): void {
		$this->assertTrue( taxonomy_exists( Brands::TAXONOMY ) );
	}

	public function test_source_block_and_filters_are_registered(): void {
		unregister_block_bindings_source( Brands::SOURCE );
		unregister_block_type( 'kwv/brand-awards' );
		$this->brands->register_source();
		$this->brands->register_block();
		$this->brands->register();

		$this->assertNotNull( \WP_Block_Bindings_Registry::get_instance()->get_registered( Brands::SOURCE ) );
		$this->assertTrue( \WP_Block_Type_Registry::get_instance()->is_registered( 'kwv/brand-awards' ) );
		$this->assertContains( 'url', apply_filters( 'block_bindings_supported_attributes_core/social-link', array() ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- core's hook name.
		$this->assertSame( 10, has_filter( 'render_block', array( $this->brands, 'hide_blocks_bound_to_empty_fields' ) ) );
	}

	public function test_allow_social_link_url_does_not_duplicate(): void {
		$this->assertSame( array( 'url' ), $this->brands->allow_social_link_url( array( 'url' ) ) );
		$this->assertSame( array( 'rel', 'url' ), $this->brands->allow_social_link_url( array( 'rel' ) ) );
	}

	public function test_current_brand_is_the_queried_brand_only(): void {
		$this->view_brand();
		$this->assertSame( $this->brand->term_id, $this->brands->current_brand()->term_id );

		$this->go_to( get_term_link( self::factory()->category->create() ) );
		$this->assertNull( $this->brands->current_brand() );

		$this->go_to( get_permalink( self::factory()->post->create() ) );
		$this->assertNull( $this->brands->current_brand() );
	}

	public function test_value_name_and_trimmed_intro(): void {
		$this->meta( 'intro', "  Line one\nLine two  " );

		$this->assertSame( 'Laborie', $this->brands->value( $this->brand, 'name' ) );
		$this->assertSame( "Line one\nLine two", $this->brands->value( $this->brand, 'intro' ) );
	}

	/**
	 * @dataProvider links
	 *
	 * @param string $stored   Stored value.
	 * @param string $expected Normalised value.
	 */
	public function test_value_links_are_http_or_https_only( string $stored, string $expected ): void {
		foreach ( array( 'website', 'facebook', 'instagram', 'x', 'youtube', 'tiktok', 'linkedin' ) as $key ) {
			$this->meta( $key, $stored );
			$this->assertSame( $expected, $this->brands->value( $this->brand, $key ), $key );
		}
	}

	public static function links(): array {
		return array(
			'https'      => array( ' https://laborie.co.za ', 'https://laborie.co.za' ),
			'http'       => array( 'http://laborie.co.za', 'http://laborie.co.za' ),
			'javascript' => array( 'javascript:alert(1)', '' ),
			'mailto'     => array( 'mailto:a@b.co', '' ),
			'blank'      => array( '', '' ),
		);
	}

	public function test_value_logo_must_be_an_image_attachment(): void {
		$image = $this->image( 'logo.jpg' );

		$this->meta( 'logo', $image );
		$this->assertSame( (string) $image, $this->brands->value( $this->brand, 'logo' ) );

		$this->meta( 'logo', $this->pdf() );
		$this->assertSame( '', $this->brands->value( $this->brand, 'logo' ) );

		$this->meta( 'logo', 999999 );
		$this->assertSame( '', $this->brands->value( $this->brand, 'logo' ) );
	}

	public function test_value_unknown_key_is_empty(): void {
		$this->meta( 'secret', 'x' );

		$this->assertSame( '', $this->brands->value( $this->brand, 'secret' ) );
	}

	public function test_awards_keep_order_skip_non_images_and_cap_at_the_maximum(): void {
		$this->assertSame( 100, Brands::MAX_AWARDS, 'Matches the gallery field\'s max in acf-json.' );

		$images = array();
		for ( $i = 0; $i < Brands::MAX_AWARDS + 2; $i++ ) {
			$images[] = $this->image( "award-$i.jpg" );
		}
		$stored = $images;
		array_splice( $stored, 1, 0, array( $this->pdf(), 0, 'junk' ) );
		$product = $this->product_with_awards( $stored );

		$this->assertSame( array_slice( $images, 0, Brands::MAX_AWARDS ), $this->brands->awards( $product ) );
	}

	public function test_awards_empty_when_unset_or_no_product(): void {
		$this->assertSame( array(), $this->brands->awards( $this->brand_product( 'Plain' ) ) );
		$this->assertSame( array(), $this->brands->awards( 0 ) );
	}

	public function test_awards_are_no_longer_read_from_the_brand(): void {
		$this->meta( 'awards', array( $this->image() ) );
		$product = $this->brand_product( 'Plain' );

		$this->assertSame( array(), $this->brands->awards( $product ) );
		$this->assertSame( '', trim( $this->render_in_loop( $product ) ) );
	}

	public function test_context_product_id_prefers_block_context_then_the_current_product(): void {
		$product = $this->brand_product( 'Ctx' );
		$parsed  = parse_blocks( '<!-- wp:kwv/brand-awards /-->' )[0];

		$this->assertSame( $product, $this->brands->context_product_id( new \WP_Block( $parsed, array( 'postId' => $product ) ) ) );

		$this->go_to( get_permalink( $product ) );
		$this->assertSame( $product, $this->brands->context_product_id() );

		$post = self::factory()->post->create();
		$this->assertSame( 0, $this->brands->context_product_id( new \WP_Block( $parsed, array( 'postId' => $post ) ) ), 'Not a product.' );

		$this->go_to( home_url( '/' ) );
		$GLOBALS['post'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no current post.
		$this->assertSame( 0, $this->brands->context_product_id() );
	}

	public function test_binding_is_null_off_brand_pages_and_without_a_key(): void {
		$this->go_to( home_url( '/' ) );
		$this->assertNull( $this->brands->get_binding_value( array( 'key' => 'name' ), null, 'content' ) );

		$this->view_brand();
		$this->assertNull( $this->brands->get_binding_value( array(), null, 'content' ) );
	}

	public function test_binding_content_is_escaped_with_line_breaks(): void {
		$this->meta( 'intro', "Fine <wine>\nSince 1691" );
		$this->view_brand();

		$this->assertSame( "Fine &lt;wine&gt;<br />\nSince 1691", $this->brands->get_binding_value( array( 'key' => 'intro' ), null, 'content' ) );
	}

	public function test_binding_url_returns_the_link_and_other_attributes_null(): void {
		$this->meta( 'website', 'https://laborie.co.za' );
		$this->view_brand();

		$this->assertSame( 'https://laborie.co.za', $this->brands->get_binding_value( array( 'key' => 'website' ), null, 'url' ) );
		$this->assertNull( $this->brands->get_binding_value( array( 'key' => 'website' ), null, 'rel' ) );
	}

	public function test_binding_logo_attributes(): void {
		$logo = $this->image( 'logo.jpg', ' Laborie crest ' );
		$this->meta( 'logo', $logo );
		$this->view_brand();

		$this->assertSame( wp_get_attachment_image_url( $logo, 'medium' ), $this->brands->get_binding_value( array( 'key' => 'logo' ), null, 'url' ) );
		$this->assertSame( $logo, $this->brands->get_binding_value( array( 'key' => 'logo' ), null, 'id' ) );
		$this->assertSame( 'Laborie crest', $this->brands->get_binding_value( array( 'key' => 'logo' ), null, 'alt' ) );
		$this->assertNull( $this->brands->get_binding_value( array( 'key' => 'logo' ), null, 'title' ) );
	}

	public function test_binding_logo_alt_falls_back_to_the_brand_name(): void {
		$this->meta( 'logo', $this->image() );
		$this->view_brand();

		$this->assertSame( 'Laborie logo', $this->brands->get_binding_value( array( 'key' => 'logo' ), null, 'alt' ) );
	}

	public function test_binding_without_a_logo_blanks_the_url_only(): void {
		$this->view_brand();

		$this->assertSame( '', $this->brands->get_binding_value( array( 'key' => 'logo' ), null, 'url' ) );
		$this->assertNull( $this->brands->get_binding_value( array( 'key' => 'logo' ), null, 'alt' ) );
	}

	private function bound_paragraph( string $key, string $source = Brands::SOURCE ): string {
		return sprintf(
			'<!-- wp:paragraph {"metadata":{"bindings":{"content":{"source":"%s","args":{"key":"%s"}}}}} --><p>Placeholder</p><!-- /wp:paragraph -->',
			$source,
			$key
		);
	}

	public function test_blocks_bound_to_blank_fields_are_removed_on_brand_pages(): void {
		$this->meta( 'intro', 'Hello' );
		$this->view_brand();

		$this->assertStringContainsString( '>Hello</p>', do_blocks( $this->bound_paragraph( 'intro' ) ) );
		$this->assertSame( '', trim( do_blocks( $this->bound_paragraph( 'facebook' ) ) ) );
	}

	public function test_blocks_keep_their_placeholder_off_brand_pages(): void {
		$this->go_to( home_url( '/' ) );

		$this->assertStringContainsString( '>Placeholder</p>', do_blocks( $this->bound_paragraph( 'facebook' ) ) );
	}

	public function test_blocks_bound_to_other_sources_are_left_alone(): void {
		$this->view_brand();
		$block = array(
			'attrs' => array(
				'metadata' => array(
					'bindings' => array(
						'content' => array(
							'source' => 'core/post-meta',
							'args'   => array( 'key' => 'x' ),
						),
						'bad',
					),
				),
			),
		);

		$this->assertSame( '<p>x</p>', $this->brands->hide_blocks_bound_to_empty_fields( '<p>x</p>', $block ) );
		$this->assertSame( '<p>x</p>', $this->brands->hide_blocks_bound_to_empty_fields( '<p>x</p>', array( 'attrs' => array() ) ) );
		$this->assertSame( '', $this->brands->hide_blocks_bound_to_empty_fields( '', $block ) );
	}

	public function test_awards_block_renders_each_image_in_a_labelled_group(): void {
		$first   = $this->image( 'a.jpg', 'Gold medal' );
		$second  = $this->image( 'b.jpg' );
		$product = $this->product_with_awards( array( $first, $second ) );
		$this->view_brand();

		$html = $this->render_in_loop( $product );

		$this->assertMatchesRegularExpression( '/^<div class="kwv-brand-awards wp-block-kwv-brand-awards"/', $html );
		$this->assertStringContainsString( 'role="group"', $html );
		$this->assertStringContainsString( 'aria-label="Awards and accolades"', $html );
		$this->assertSame( 2, substr_count( $html, '<figure class="wp-block-image size-medium kwv-brand-awards__item' ) );
		$this->assertStringContainsString( 'wp-image-' . $first, $html );
		$this->assertStringContainsString( 'wp-image-' . $second, $html );
		$this->assertStringContainsString( 'alt="Gold medal"', $html );
		$this->assertLessThan( strpos( $html, 'wp-image-' . $second ), strpos( $html, 'wp-image-' . $first ) );
	}

	public function test_awards_block_renders_nothing_without_awards_on_the_front_end(): void {
		$this->view_brand();

		$this->assertSame( '', trim( $this->render_in_loop( $this->brand_product( 'Plain' ) ) ) );
		$GLOBALS['post'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- outside any product.
		$this->assertSame( '', trim( do_blocks( '<!-- wp:kwv/brand-awards /-->' ) ) );
	}

	public function test_awards_block_markup_matches_snapshot(): void {
		$first   = $this->image( 'a.jpg', 'Gold medal' );
		$second  = $this->image( 'b.jpg' );
		$product = $this->product_with_awards( array( $first, $second ) );
		$this->view_brand();

		$this->assertMatchesSnapshot(
			$this->withStableIds(
				$this->render_in_loop( $product ),
				array(
					'AWARD_1' => $first,
					'AWARD_2' => $second,
				)
			),
			'brand-awards.html'
		);
	}

	public function test_allow_social_link_url_returns_a_list(): void {
		$this->assertSame( array( 'rel', 'url' ), $this->brands->allow_social_link_url( array( 'rel', 'rel', 'url' ) ) );
	}

	public function test_every_kwv_brand_binding_on_a_block_is_checked(): void {
		$this->meta( 'website', 'https://laborie.co.za' );
		$this->view_brand();
		$block = array(
			'attrs' => array(
				'metadata' => array(
					'bindings' => array(
						'text' => array( 'source' => 'core/post-meta' ),
						'url'  => array(
							'source' => Brands::SOURCE,
							'args'   => array( 'key' => 'website' ),
						),
						'rel'  => array(
							'source' => Brands::SOURCE,
							'args'   => array( 'key' => 'facebook' ),
						),
					),
				),
			),
		);

		$this->assertSame( '', $this->brands->hide_blocks_bound_to_empty_fields( '<a>x</a>', $block ), 'A blank field later in the list still hides the block.' );
	}

	public function test_awards_block_registers_from_the_plugin_folder_with_its_renderer(): void {
		$product = $this->product_with_awards( array( $this->image() ) );
		unregister_block_type( 'kwv/brand-awards' );
		$cwd = getcwd();
		chdir( sys_get_temp_dir() );

		try {
			$this->brands->register_block();
		} finally {
			chdir( $cwd );
		}

		$this->go_to( get_permalink( $product ) );
		$this->assertStringContainsString( 'kwv-brand-awards__item', do_blocks( '<!-- wp:kwv/brand-awards /-->' ) );
	}

	/**
	 * A product of the test brand.
	 *
	 * @param string $name Product name.
	 * @return int
	 */
	private function brand_product( string $name ): int {
		$id = self::factory()->post->create(
			array(
				'post_type'  => 'product',
				'post_title' => $name,
			)
		);
		wp_set_object_terms( $id, $this->brand->term_id, Brands::TAXONOMY );

		return $id;
	}

	/**
	 * A brand query, optionally the showcase view, made the main query.
	 *
	 * @param bool $showcase Whether it carries the showcase view.
	 * @return \WP_Query
	 */
	private function brand_query( bool $showcase = true ): \WP_Query {
		$args = array(
			'post_type'      => 'product',
			Brands::TAXONOMY => $this->brand->slug,
		);

		if ( $showcase ) {
			$args[ Brands::VIEW_QUERY_VAR ] = Brands::SHOWCASE_VIEW;
		}

		$query = new \WP_Query();
		$query->query( $args );
		$GLOBALS['wp_the_query'] = $query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- make it the main query.

		return $query;
	}

	public function test_product_order_is_the_chosen_ids_once_each(): void {
		$this->meta( 'product_order', array( '12', 0, 'junk', 7, 12 ) );

		$this->assertSame(
			array( 12, 7 ),
			$this->brands->product_order( $this->brand ),
			'IDs become integers, zero and non-numeric values are dropped, and a repeated ID keeps its first place.'
		);
	}

	public function test_product_order_is_empty_when_unset(): void {
		$this->assertSame( array(), $this->brands->product_order( $this->brand ) );
	}

	public function test_showcase_puts_the_chosen_products_first_in_their_order(): void {
		$a = $this->brand_product( 'A' );
		$b = $this->brand_product( 'B' );
		$c = $this->brand_product( 'C' );
		$d = $this->brand_product( 'D' );

		// D and B chosen; 999 is not on the page and is ignored.
		$this->meta( 'product_order', array( $d, 999, $b ) );
		$query = $this->brand_query();
		$posts = array_map( 'get_post', array( $a, $b, $c, $d ) );

		$ordered = $this->brands->order_showcase_products( $posts, $query );

		$this->assertSame( array( $d, $b, $a, $c ), wp_list_pluck( $ordered, 'ID' ) );
	}

	public function test_showcase_order_works_with_id_lists(): void {
		$a = $this->brand_product( 'A' );
		$b = $this->brand_product( 'B' );
		$this->meta( 'product_order', array( $b ) );

		$this->assertSame( array( $b, $a ), $this->brands->order_showcase_products( array( $a, $b ), $this->brand_query() ) );
	}

	public function test_showcase_order_is_registered_on_the_posts(): void {
		$this->brands->register();

		$this->assertSame( 10, has_filter( 'the_posts', array( $this->brands, 'order_showcase_products' ) ) );
		$this->assertSame( 10, has_filter( 'acf/fields/relationship/query/name=' . Brands::PRODUCT_ORDER_FIELD, array( $this->brands, 'limit_product_choices' ) ) );
	}

	public function test_posts_are_untouched_without_a_chosen_order(): void {
		$a     = $this->brand_product( 'A' );
		$b     = $this->brand_product( 'B' );
		$posts = array_map( 'get_post', array( $a, $b ) );

		$this->assertSame( $posts, $this->brands->order_showcase_products( $posts, $this->brand_query() ) );
	}

	public function test_posts_are_untouched_off_the_showcase(): void {
		$a = $this->brand_product( 'A' );
		$b = $this->brand_product( 'B' );
		$this->meta( 'product_order', array( $b ) );
		$posts = array_map( 'get_post', array( $a, $b ) );

		$this->assertSame( $posts, $this->brands->order_showcase_products( $posts, $this->brand_query( false ) ), 'The brand shop (no showcase view) keeps its own order.' );

		$showcase                = $this->brand_query();
		$GLOBALS['wp_the_query'] = new \WP_Query(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$this->assertSame( $posts, $this->brands->order_showcase_products( $posts, $showcase ), 'A secondary query on the showcase is not reordered.' );

		$this->assertSame( 'x', $this->brands->order_showcase_products( 'x', $showcase ), 'A value that is not a list is passed through.' );
		$this->assertSame( array( $posts[0] ), $this->brands->order_showcase_products( array( $posts[0] ), $this->brand_query() ), 'A single post has nothing to reorder.' );
		$this->assertSame( $posts, $this->brands->order_showcase_products( $posts, null ), 'Without a query there is nothing to check, so nothing changes.' );
	}

	public function test_posts_are_untouched_when_the_showcase_is_not_a_brand(): void {
		$a     = $this->brand_product( 'A' );
		$b     = $this->brand_product( 'B' );
		$posts = array_map( 'get_post', array( $a, $b ) );
		$query = new \WP_Query();
		$query->query(
			array(
				'post_type'            => 'product',
				Brands::VIEW_QUERY_VAR => Brands::SHOWCASE_VIEW,
			)
		);
		$GLOBALS['wp_the_query'] = $query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$this->assertSame( $posts, $this->brands->order_showcase_products( $posts, $query ) );
	}

	public function test_product_picker_offers_only_the_brands_products(): void {
		$args = $this->brands->limit_product_choices( array( 'post_type' => array( 'product' ) ), array(), 'term_' . $this->brand->term_id );

		$this->assertSame( array( 'product' ), $args['post_type'] );
		$this->assertSame( Brands::SHOWCASE_VIEW, $args[ Brands::VIEW_QUERY_VAR ] );
		$this->assertSame(
			array(
				array(
					'taxonomy' => Brands::TAXONOMY,
					'field'    => 'term_id',
					'terms'    => array( $this->brand->term_id ),
				),
			),
			$args['tax_query']
		);
	}

	/**
	 * @dataProvider unscoped_picker_ids
	 *
	 * @param mixed $post_id SCF's object ID.
	 */
	public function test_product_picker_is_not_limited_to_a_brand_without_a_saved_brand( $post_id ): void {
		$this->assertSame(
			array(
				'a'                    => 1,
				Brands::VIEW_QUERY_VAR => Brands::SHOWCASE_VIEW,
			),
			$this->brands->limit_product_choices( array( 'a' => 1 ), array(), $post_id )
		);
	}

	public function test_product_picker_offers_showcase_only_products(): void {
		$sold     = $this->brand_product( 'Sold here' );
		$showcase = $this->brand_product( 'Brand site only' );
		wp_set_object_terms( $showcase, \KWV\Enhancements\ShowcaseProducts::TAG, \KWV\Enhancements\ShowcaseProducts::TAG_TAXONOMY );

		// The picker's request: admin-ajax, where the showcase module filters.
		set_current_screen( 'edit-product_brand' );
		add_filter( 'wp_doing_ajax', '__return_true' );
		$module = new \KWV\Enhancements\ShowcaseProducts();
		add_action( 'pre_get_posts', array( $module, 'exclude_from_listings' ), 20 );

		try {
			$args = $this->brands->limit_product_choices(
				array(
					'post_type' => 'product',
					'fields'    => 'ids',
					'orderby'   => 'ID',
					'order'     => 'ASC',
				),
				array(),
				'term_' . $this->brand->term_id
			);
			$ids  = array_map( 'intval', ( new \WP_Query( $args ) )->posts );
		} finally {
			remove_action( 'pre_get_posts', array( $module, 'exclude_from_listings' ), 20 );
			remove_filter( 'wp_doing_ajax', '__return_true' );
			set_current_screen( 'front' );
		}

		$this->assertSame( array( $sold, $showcase ), $ids );
	}

	public function unscoped_picker_ids(): array {
		return array(
			'new brand' => array( 'term_0' ),
			'a post'    => array( 42 ),
			'other'     => array( 'user_3' ),
		);
	}
}
