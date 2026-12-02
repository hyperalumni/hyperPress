<?php
namespace HyperPress\ThemeTests\Integration;

use HyperPress\ThemeTests\Integration\Concerns\NggalleryTemplateHelpers;
use WP_UnitTestCase;

require_once __DIR__ . '/Concerns/NggalleryTemplateHelpers.php';

final class NggalleryTemplatesTest extends WP_UnitTestCase {

	use NggalleryTemplateHelpers;

	private const RENDERING_HOOK = 'ngg_displayed_gallery_rendering';

	public function tear_down(): void {
		remove_all_filters( self::RENDERING_HOOK );
		remove_all_filters( 'hyperpress_nextgen_avif_url' );
		parent::tear_down();
	}

	/** Registers a stand-in for NextGEN's description filter and returns its callback. */
	private function register_nextgen_description_filter(): array {
		$controller = new class() {
			public function add_description_to_legacy_templates( $html ) {
				return $html;
			}
		};
		$callback   = array( $controller, 'add_description_to_legacy_templates' );
		add_filter( self::RENDERING_HOOK, $callback, 8, 2 );
		return $callback;
	}

	private function gallery( array $over = array() ): object {
		return (object) array_merge(
			array(
				'anchor'              => 'ngg-gallery-1-1',
				'columns'             => 4,
				'show_slideshow'      => false,
				'slideshow_link'      => 'https://example.test/?show=slide',
				'slideshow_link_text' => '[Show slideshow]',
			),
			$over
		);
	}

	private function image( array $over = array() ): object {
		return (object) array_merge(
			array(
				'pid'          => 5,
				'imageURL'     => 'https://example.test/full-5.jpg',
				'thumbnailURL' => 'https://example.test/thumb-5.jpg',
				'description'  => 'A caption',
				'alttext'      => 'Alt <b>text</b>',
				'thumbcode'    => 'class="lightbox" data-image-id="5"',
				'size'         => "width='240' height='160'",
				'style'        => 'style="width:25%;"',
				'hidden'       => false,
			),
			$over
		);
	}

	/** @return array<string,array{int,string}> */
	public static function columns(): array {
		return array(
			'four'     => array( 4, 'small-up-2 medium-up-3 large-up-4' ),
			'one'      => array( 1, 'small-up-1 medium-up-1 large-up-1' ),
			'two'      => array( 2, 'small-up-2 medium-up-2 large-up-2' ),
			'zero'     => array( 0, 'small-up-2 medium-up-3 large-up-4 xxlarge-up-5' ),
			'negative' => array( -3, 'small-up-2 medium-up-3 large-up-4 xxlarge-up-5' ),
			'too many' => array( 12, 'small-up-2 medium-up-3 large-up-8' ),
		);
	}

	/** @dataProvider columns */
	public function test_gallery_grid_follows_columns( int $columns, string $expected ): void {
		$html = $this->render(
			'gallery.php',
			array(
				'gallery'    => $this->gallery( array( 'columns' => $columns ) ),
				'images'     => array( $this->image() ),
				'pagination' => '',
			)
		);

		$this->assertStringContainsString( 'grid-x grid-margin-x ' . $expected, $html );
	}

	/** An explicit column count is the gallery's own choice: only the automatic case gains the xxlarge class. */
	public function test_gallery_grid_with_explicit_columns_has_no_xxlarge_class(): void {
		foreach ( array( 4, 12 ) as $columns ) {
			$html = $this->render(
				'gallery.php',
				array(
					'gallery'    => $this->gallery( array( 'columns' => $columns ) ),
					'images'     => array( $this->image() ),
					'pagination' => '',
				)
			);

			$this->assertStringNotContainsString( 'xxlarge-up', $html, "columns {$columns}" );
		}
	}

	public function test_gallery_renders_a_visible_image_as_a_foundation_thumbnail(): void {
		$html = $this->render(
			'gallery.php',
			array(
				'gallery'    => $this->gallery(),
				'images'     => array( $this->image() ),
				'pagination' => '',
			)
		);

		$this->assertStringContainsString( '<div class="cell" id="ngg-image-5">', $html );
		$this->assertStringContainsString( 'class="lightbox thumbnail"', $html );
		$this->assertStringContainsString( 'data-image-id="5"', $html );
		$this->assertStringContainsString( 'loading="lazy"', $html );
		$this->assertStringContainsString( "width='240' height='160'", $html );
		$this->assertStringContainsString( 'alt="Alt text"', $html );
		$this->assertStringContainsString( 'src="https://example.test/thumb-5.jpg"', $html );
	}

	public function test_gallery_merges_the_thumbnail_class_into_the_thumbcode_class(): void {
		$html = $this->render(
			'gallery.php',
			array(
				'gallery'    => $this->gallery(),
				'images'     => array( $this->image( array( 'thumbcode' => 'class="ngg-simplelightbox" rel="x" data-image-id="5"' ) ) ),
				'pagination' => '',
			)
		);

		$this->assertSame( 1, preg_match( '/<div class="cell" id="ngg-image-5">\s*(<a [^>]*>)/s', $html, $match ) );
		$anchor = $match[1];

		$this->assertSame( 1, substr_count( $anchor, 'class=' ), 'The anchor must carry exactly one class attribute.' );
		$this->assertSame( 1, preg_match( '/class="([^"]*)"/', $anchor, $classes ) );
		$this->assertContains( 'ngg-simplelightbox', preg_split( '/\s+/', $classes[1] ) );
		$this->assertContains( 'thumbnail', preg_split( '/\s+/', $classes[1] ) );
		$this->assertStringContainsString( 'rel="x"', $anchor );
		$this->assertStringContainsString( 'data-image-id="5"', $anchor );
	}

	public function test_gallery_adds_the_thumbnail_class_when_the_thumbcode_has_none(): void {
		$html = $this->render(
			'gallery.php',
			array(
				'gallery'    => $this->gallery(),
				'images'     => array( $this->image( array( 'thumbcode' => 'rel="x" data-image-id="5"' ) ) ),
				'pagination' => '',
			)
		);

		$this->assertSame( 1, preg_match( '/<div class="cell" id="ngg-image-5">\s*(<a [^>]*>)/s', $html, $match ) );
		$this->assertSame( 1, substr_count( $match[1], 'class=' ) );
		$this->assertStringContainsString( 'class="thumbnail"', $match[1] );
		$this->assertStringContainsString( 'rel="x"', $match[1] );
	}

	public function test_gallery_image_attributes_go_through_the_nextgen_filter(): void {
		$add = static fn( array $attributes ): array => $attributes + array( 'data-no-lazy' => '1' );
		add_filter( 'ngg_gallery_image_attributes', $add );

		$html = $this->render(
			'gallery.php',
			array(
				'gallery'    => $this->gallery(),
				'images'     => array( $this->image() ),
				'pagination' => '',
			)
		);

		remove_filter( 'ngg_gallery_image_attributes', $add );

		$this->assertMatchesRegularExpression( '/<img [^>]*class="ngg-gallery-thumbnail-img"[^>]*data-no-lazy="1"/', $html );
		$this->assertStringContainsString( 'loading="lazy"', $html );
	}

	public function test_gallery_drops_legacy_nextgen_markup(): void {
		$html = $this->render(
			'gallery.php',
			array(
				'gallery'    => $this->gallery(),
				'images'     => array( $this->image(), $this->image( array( 'pid' => 6 ) ) ),
				'pagination' => '',
			)
		);

		$this->assertStringNotContainsString( 'ngg-gallery-thumbnail-box', $html );
		$this->assertStringNotContainsString( 'class="ngg-gallery-thumbnail"', $html );
		$this->assertStringContainsString( '<div class="ngg-galleryoverview" id="ngg-gallery-1-1">', $html );
		$this->assertStringNotContainsString( 'grid-x grid-margin-x ngg-', $html );
		$this->assertStringNotContainsString( 'style=', $html );
		$this->assertStringNotContainsString( '<br', $html );
	}

	public function test_gallery_puts_hidden_images_outside_the_grid_without_an_img(): void {
		$html = $this->render(
			'gallery.php',
			array(
				'gallery'    => $this->gallery(),
				'images'     => array( $this->image(), $this->image( array( 'pid' => 9, 'hidden' => true ) ) ),
				'pagination' => '',
			)
		);

		$this->assertSame( 1, substr_count( $html, '<img' ) );
		$this->assertMatchesRegularExpression( '/<div hidden>\s*<a [^>]*id="ngg-image-9"[^>]*data-image-id="5"/s', $html );
		$this->assertLessThan( strpos( $html, '<div hidden>' ), strrpos( $html, 'id="ngg-image-5"' ) );
	}

	public function test_gallery_escapes_plain_text_values(): void {
		$html = $this->render(
			'gallery.php',
			array(
				'gallery'    => $this->gallery(
					array(
						'anchor'              => '"><script>alert(1)</script>',
						'show_slideshow'      => true,
						'slideshow_link_text' => '<img src=x onerror=alert(1)>',
					)
				),
				'images'     => array( $this->image( array( 'description' => '" onmouseover="x' ) ) ),
				'pagination' => '',
			)
		);

		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringNotContainsString( '<img src=x', $html );
		$this->assertStringNotContainsString( '" onmouseover="x', $html );
		$this->assertStringContainsString( '&lt;img src=x onerror=alert(1)&gt;', $html );
	}

	public function test_gallery_shows_the_slideshow_link_only_when_enabled(): void {
		$vars = array(
			'images'     => array( $this->image() ),
			'pagination' => '',
		);

		$off = $this->render( 'gallery.php', $vars + array( 'gallery' => $this->gallery() ) );
		$on  = $this->render( 'gallery.php', $vars + array( 'gallery' => $this->gallery( array( 'show_slideshow' => true ) ) ) );

		$this->assertStringNotContainsString( 'Show slideshow', $off );
		$this->assertStringContainsString( 'class="button small hollow" href="https://example.test/?show=slide"', $on );
		$this->assertStringContainsString( '[Show slideshow]', $on );
	}

	public function test_gallery_prints_foundation_pagination_inside_the_wrapper(): void {
		$html = $this->render(
			'gallery.php',
			array(
				'gallery'    => $this->gallery(),
				'images'     => array( $this->image() ),
				'pagination' => "<div class='ngg-navigation'><span class='current'>1</span><a class='page-numbers' data-pageid='2' href='?nggpage=2'>2</a></div>",
			)
		);

		$this->assertStringContainsString( '<ul class="pagination text-center">', $html );
		$this->assertMatchesRegularExpression( '/class=["\']page-numbers["\'] data-pageid=["\']2["\']/', $html );
		$this->assertLessThan( strrpos( $html, '</div>' ), strpos( $html, 'class="pagination' ) );
	}

	public function test_gallery_keeps_the_arrow_labels_and_quoted_page_ids_for_real_nextgen_pagination(): void {
		$pagination = "<div class='ngg-navigation'>"
			. "<a class='next' href='/photos/2025/nggpage--2' data-pageid=2>&#9668;</a>\n"
			. "<a class='page-numbers' data-pageid='2' href='/photos/2025/nggpage--2'>2</a>\n"
			. "<span class='current'>3</span>\n"
			. "<a class='page-numbers' data-pageid='4' href='/photos/2025/nggpage--4'>4</a>\n"
			. "<a class='prev' href='/photos/2025/nggpage--4' data-pageid=4>&#9658;</a>"
			. '</div>';

		$html = $this->render(
			'gallery.php',
			array(
				'gallery'    => $this->gallery(),
				'images'     => array( $this->image() ),
				'pagination' => $pagination,
			)
		);

		$this->assertMatchesRegularExpression( '/<a [^>]*class=["\']next["\'][^>]*data-pageid=["\']2["\'][^>]*aria-label="Previous page"/', $html );
		$this->assertMatchesRegularExpression( '/<a [^>]*class=["\']prev["\'][^>]*data-pageid=["\']4["\'][^>]*aria-label="Next page"/', $html );
		$this->assertStringContainsString( 'data-pageid="2"', $html );
		$this->assertStringContainsString( 'data-pageid="4"', $html );
		$this->assertMatchesRegularExpression( '/class=["\']next["\'] href=["\']\/photos\/2025\/nggpage--2["\']/', $html );
		$this->assertMatchesRegularExpression( '/class=["\']prev["\'] href=["\']\/photos\/2025\/nggpage--4["\']/', $html );
	}

	public function test_gallery_shows_a_callout_when_it_has_no_images(): void {
		$html = $this->render( 'gallery.php', array( 'gallery' => $this->gallery(), 'images' => array(), 'pagination' => '' ) );

		$this->assertStringContainsString( 'callout secondary', $html );
		$this->assertStringNotContainsString( 'grid-x', $html );
	}

	public function test_gallery_with_only_hidden_images_has_no_grid_and_no_callout_but_keeps_the_lightbox_anchors(): void {
		$html = $this->render(
			'gallery.php',
			array(
				'gallery'    => $this->gallery(),
				'images'     => array( $this->image( array( 'pid' => 8, 'hidden' => true ) ), $this->image( array( 'pid' => 9, 'hidden' => true ) ) ),
				'pagination' => '',
			)
		);

		$this->assertStringNotContainsString( 'grid-x', $html );
		$this->assertStringNotContainsString( 'callout secondary', $html );
		$this->assertStringNotContainsString( '<img', $html );
		$this->assertMatchesRegularExpression( '/<div hidden>\s*<a [^>]*id="ngg-image-8".*id="ngg-image-9"/s', $html );
	}

	public function test_gallery_prints_the_description_callout_before_the_slideshow_link(): void {
		$html = $this->render(
			'gallery.php',
			array(
				'gallery'    => $this->gallery(
					array(
						'show_slideshow' => true,
						'description'    => 'Some notes',
					)
				),
				'images'     => array( $this->image() ),
				'pagination' => '',
			)
		);

		$this->assertNotFalse( strpos( $html, 'gallery-info' ) );
		$this->assertNotFalse( strpos( $html, 'Show slideshow' ) );
		$this->assertLessThan( strpos( $html, 'Show slideshow' ), strpos( $html, 'gallery-info' ) );
	}

	public function test_gallery_shows_its_title_and_description_in_a_callout_above_the_grid(): void {
		$html = $this->render(
			'gallery.php',
			array(
				'gallery'    => $this->gallery(
					array(
						'title'       => 'Spring <i>2026</i>',
						'description' => '<strong>Notes</strong><script>x()</script>',
					)
				),
				'images'     => array( $this->image() ),
				'pagination' => '',
			)
		);

		$this->assertStringContainsString( 'gallery-info callout primary', $html );
		$this->assertStringContainsString( '<h5>Spring &lt;i&gt;2026&lt;/i&gt;</h5>', $html );
		$this->assertStringContainsString( '<strong>Notes</strong>', $html );
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertLessThan( strpos( $html, 'grid-x' ), strpos( $html, 'gallery-info' ) );
	}

	public function test_gallery_has_no_callout_without_a_description(): void {
		$vars = array(
			'images'     => array( $this->image() ),
			'pagination' => '',
		);

		$without = $this->render( 'gallery.php', $vars + array( 'gallery' => $this->gallery() ) );
		$title   = $this->render(
			'gallery.php',
			$vars + array(
				'gallery' => $this->gallery(
					array(
						'title'       => 'Only a title',
						'description' => '',
					)
				),
			)
		);

		$this->assertStringNotContainsString( 'gallery-info', $without );
		$this->assertStringNotContainsString( 'gallery-info', $title );
	}

	public function test_gallery_with_a_description_takes_over_nextgens_description_filter(): void {
		$callback = $this->register_nextgen_description_filter();

		$this->render( 'gallery.php', array( 'gallery' => $this->gallery( array( 'description' => 'Some notes' ) ), 'images' => array( $this->image() ), 'pagination' => '' ) );

		$this->assertFalse( has_filter( self::RENDERING_HOOK, $callback ) );
	}

	public function test_gallery_without_a_description_leaves_nextgens_description_filter(): void {
		$callback = $this->register_nextgen_description_filter();

		$this->render( 'gallery.php', array( 'gallery' => $this->gallery( array( 'description' => '' ) ), 'images' => array( $this->image() ), 'pagination' => '' ) );

		$this->assertSame( 8, has_filter( self::RENDERING_HOOK, $callback ) );
	}

	public function test_gallery_renders_nothing_without_a_gallery(): void {
		$this->assertSame(
			'',
			trim( $this->render( 'gallery.php', array( 'gallery' => null, 'images' => array(), 'pagination' => '' ) ) )
		);
	}

	/**
	 * Answers the AVIF filter with a sidecar URL for every URL listed in $map (URL => sidecar URL).
	 *
	 * @param array<string,mixed> $map
	 */
	private function answer_avif( array $map ): void {
		add_filter(
			'hyperpress_nextgen_avif_url',
			static fn( $avif, $url ) => array_key_exists( $url, $map ) ? $map[ $url ] : $avif,
			10,
			2
		);
	}

	/** @return array<string,mixed> */
	private function grid_vars( array $images ): array {
		return array(
			'gallery'    => $this->gallery(),
			'images'     => $images,
			'pagination' => '',
		);
	}

	public function test_avif_helper_is_total(): void {
		$this->answer_avif( array( 'https://example.test/a.jpg' => 'https://example.test/a.jpg.avif' ) );

		$this->assertSame( 'https://example.test/a.jpg.avif', hyperpress_nextgen_avif_url( 'https://example.test/a.jpg' ) );
		$this->assertSame( '', hyperpress_nextgen_avif_url( 'https://example.test/other.jpg' ) );
		foreach ( array( null, '', false, 5, array( 'x' ), new \stdClass() ) as $value ) {
			$this->assertSame( '', hyperpress_nextgen_avif_url( $value ) );
		}
	}

	public function test_avif_helper_ignores_a_non_string_filter_result(): void {
		add_filter( 'hyperpress_nextgen_avif_url', static fn() => array( 'oops' ) );

		$this->assertSame( '', hyperpress_nextgen_avif_url( 'https://example.test/a.jpg' ) );

		$html = $this->render( 'gallery.php', $this->grid_vars( array( $this->image() ) ) );
		$this->assertStringNotContainsString( 'picture', $html );
		$this->assertStringNotContainsString( 'data-avif', $html );
	}

	public function test_an_avif_url_that_esc_url_rejects_adds_no_markup_to_the_grid_and_the_album(): void {
		add_filter( 'hyperpress_nextgen_avif_url', static fn() => 'javascript:alert(1)' );

		$grid = $this->render( 'gallery.php', $this->grid_vars( array( $this->image() ) ) );
		$this->assertStringNotContainsString( 'picture', $grid );
		$this->assertStringNotContainsString( 'data-avif', $grid );

		$album = $this->render( 'album-compact.php', $this->album_vars( array( 'open_gallery_in_lightbox' => 1 ) ) );
		$this->assertStringNotContainsString( 'picture', $album );
		$this->assertStringNotContainsString( 'data-avif', $album );
	}

	public function test_a_version_query_on_the_avif_url_survives_in_the_markup(): void {
		$this->answer_avif(
			array(
				'https://example.test/thumb-5.jpg' => 'https://example.test/thumb-5.jpg.avif?ver=1700000000',
				'https://example.test/full-5.jpg'  => 'https://example.test/full-5.jpg.avif?ver=1700000000',
			)
		);

		$html = $this->render( 'gallery.php', $this->grid_vars( array( $this->image() ) ) );

		$this->assertStringContainsString( 'srcset="https://example.test/thumb-5.jpg.avif?ver=1700000000"', $html );
		$this->assertStringContainsString( 'data-avif="https://example.test/full-5.jpg.avif?ver=1700000000"', $html );
	}

	public function test_grid_wraps_the_thumbnail_in_picture_when_a_sidecar_exists(): void {
		$this->answer_avif( array( 'https://example.test/thumb-5.jpg' => 'https://example.test/thumb-5.jpg.avif' ) );

		$html = $this->render( 'gallery.php', $this->grid_vars( array( $this->image() ) ) );

		$this->assertMatchesRegularExpression(
			'#<a [^>]*>\s*<picture><source type="image/avif" srcset="https://example\.test/thumb-5\.jpg\.avif">\s*<img [^>]*loading="lazy"[^>]*src="https://example\.test/thumb-5\.jpg"[^>]*alt="Alt text"[^>]*width=\'240\' height=\'160\'>\s*</picture>\s*</a>#s',
			$html
		);
	}

	public function test_grid_adds_data_avif_to_the_anchor_for_the_original(): void {
		$this->answer_avif( array( 'https://example.test/full-5.jpg' => 'https://example.test/full-5.jpg.avif' ) );

		$html = $this->render( 'gallery.php', $this->grid_vars( array( $this->image() ) ) );

		$this->assertSame( 1, preg_match( '/<div class="cell" id="ngg-image-5">\s*(<a [^>]*>)/s', $html, $match ) );
		$this->assertStringContainsString( 'data-avif="https://example.test/full-5.jpg.avif"', $match[1] );
		$this->assertStringContainsString( 'class="lightbox thumbnail"', $match[1] );
		$this->assertStringContainsString( 'data-image-id="5"', $match[1] );
	}

	public function test_grid_thumb_sidecar_without_original_sidecar_has_picture_but_no_data_avif(): void {
		$this->answer_avif( array( 'https://example.test/thumb-5.jpg' => 'https://example.test/thumb-5.jpg.avif' ) );

		$html = $this->render( 'gallery.php', $this->grid_vars( array( $this->image() ) ) );

		$this->assertStringContainsString( '<picture>', $html );
		$this->assertStringNotContainsString( 'data-avif', $html );
	}

	public function test_grid_original_sidecar_without_thumb_sidecar_has_data_avif_but_no_picture(): void {
		$this->answer_avif( array( 'https://example.test/full-5.jpg' => 'https://example.test/full-5.jpg.avif' ) );

		$html = $this->render( 'gallery.php', $this->grid_vars( array( $this->image() ) ) );

		$this->assertStringContainsString( 'data-avif="https://example.test/full-5.jpg.avif"', $html );
		$this->assertStringNotContainsString( 'picture', $html );
		$this->assertStringNotContainsString( 'image/avif', $html );
	}

	public function test_grid_output_is_unchanged_without_the_filter(): void {
		$html = $this->render(
			'gallery.php',
			$this->grid_vars( array( $this->image(), $this->image( array( 'pid' => 9, 'hidden' => true ) ) ) )
		);

		// The fixture is the markup this template produced before the AVIF support was added.
		$this->assertSame( file_get_contents( __DIR__ . '/fixtures/nggallery-grid-before-avif.txt' ), $html );
		$this->assertStringNotContainsString( 'picture', $html );
		$this->assertStringNotContainsString( 'data-avif', $html );
	}

	public function test_hidden_lightbox_anchors_get_data_avif(): void {
		$this->answer_avif( array( 'https://example.test/full-9.jpg' => 'https://example.test/full-9.jpg.avif' ) );

		$html = $this->render(
			'gallery.php',
			$this->grid_vars(
				array(
					$this->image(),
					$this->image(
						array(
							'pid'      => 9,
							'imageURL' => 'https://example.test/full-9.jpg',
							'hidden'   => true,
						)
					),
				)
			)
		);

		$this->assertMatchesRegularExpression( '/<div hidden>\s*<a [^>]*id="ngg-image-9"[^>]*data-avif="https:\/\/example\.test\/full-9\.jpg\.avif"[^>]*data-image-id="5"/s', $html );
		$this->assertSame( 1, substr_count( $html, 'data-avif' ) );
	}

	public function test_grid_does_not_fatal_on_non_string_image_urls(): void {
		$this->answer_avif( array() );

		$html = $this->render( 'gallery.php', $this->grid_vars( array( $this->image( array( 'imageURL' => null, 'thumbnailURL' => null ) ) ) ) );

		$this->assertStringNotContainsString( 'data-avif', $html );
	}

	private function album( array $over = array() ): object {
		return (object) array_merge(
			array(
				'name'      => 'Spring <i>2026</i>',
				'albumdesc' => '<strong>Photos</strong><script>x()</script>',
			),
			$over
		);
	}

	private function album_gallery( array $over = array() ): object {
		return (object) array_merge(
			array(
				'title'                                => 'Match day',
				'pagelink'                             => 'https://example.test/gallery/match-day',
				'previewurl'                           => 'https://example.test/preview.jpg',
				'previewpic'                           => 77,
				'previewpic_fullsized_url'             => 'https://example.test/full-77.jpg',
				'previewpic_fullsized_display_url'     => 'https://example.test/full-77.jpg?v=2',
				'previewpic_image'                     => (object) array(
					'alttext'     => 'Cover alt',
					'description' => 'Cover caption',
				),
				'entity_type'                          => 'gallery',
				'displayed_gallery'                    => (object) array( 'effect_code' => 'class="lightbox" rel="x"' ),
				'counter'                              => 12,
				'author'                               => 0,
				'galdesc'                              => 'Gallery <em>notes</em>',
			),
			$over
		);
	}

	private function album_vars( array $over = array() ): array {
		return array_merge(
			array(
				'album'               => $this->album(),
				'galleries'           => array( $this->album_gallery() ),
				'pagination'          => '',
				'enable_descriptions' => 1,
				'image_gen_params'    => array(
					'width'  => 300,
					'height' => 200,
				),
			),
			$over
		);
	}

	public function test_album_uses_the_foundation_card_structure(): void {
		$html = $this->render( 'album-compact.php', $this->album_vars() );

		$this->assertStringContainsString( 'grid-x grid-margin-x small-up-1 medium-up-2 large-up-3 xlarge-up-4', $html );
		$this->assertStringContainsString( '<div class="cell grid-y">', $html );
		$this->assertStringContainsString( '<div class="card flex-child-auto">', $html );
		$this->assertStringContainsString( '<div class="card-section flex-child-auto">', $html );
		foreach ( array( 'card-image', 'align-stretch', 'align-bottom', 'small-12', 'ngg-album', 'class="Thumb"' ) as $legacy ) {
			$this->assertStringNotContainsString( $legacy, $html );
		}
	}

	public function test_album_image_links_to_the_gallery_with_alt_and_lazy_loading(): void {
		$html = $this->render( 'album-compact.php', $this->album_vars() );

		$this->assertMatchesRegularExpression( '/<a href="https:\/\/example\.test\/gallery\/match-day">\s*<img [^>]*src="https:\/\/example\.test\/preview\.jpg"[^>]*alt="Match day"[^>]*loading="lazy"/', $html );
	}

	public function test_album_opens_the_preview_in_the_lightbox_when_the_option_is_on(): void {
		$html = $this->render( 'album-compact.php', $this->album_vars( array( 'open_gallery_in_lightbox' => 1 ) ) );

		$this->assertMatchesRegularExpression( '/<a class="lightbox" rel="x"\s+href="https:\/\/example\.test\/full-77\.jpg"/', $html );
		$this->assertStringContainsString( 'data-src="https://example.test/full-77.jpg?v=2"', $html );
		$this->assertStringContainsString( 'data-title="Cover alt"', $html );
		$this->assertStringContainsString( 'data-description="Cover caption"', $html );
		$this->assertStringContainsString( 'data-image-id="77"', $html );
		$this->assertStringContainsString( '<a href="https://example.test/gallery/match-day">Match day</a>', $html );
	}

	public function test_album_compact_preview_gets_picture_and_data_avif_in_lightbox_mode(): void {
		$this->answer_avif(
			array(
				'https://example.test/preview.jpg' => 'https://example.test/preview.jpg.avif',
				'https://example.test/full-77.jpg' => 'https://example.test/full-77.jpg.avif',
			)
		);

		$html = $this->render( 'album-compact.php', $this->album_vars( array( 'open_gallery_in_lightbox' => 1 ) ) );

		$this->assertMatchesRegularExpression( '#<a class="lightbox" rel="x"\s+href="https://example\.test/full-77\.jpg"[^>]*data-image-id="77" data-avif="https://example\.test/full-77\.jpg\.avif">\s*<picture><source type="image/avif" srcset="https://example\.test/preview\.jpg\.avif"><img [^>]*loading="lazy"></picture>\s*</a>#s', $html );
	}

	public function test_album_compact_wraps_the_preview_in_picture_without_data_avif_when_linking_to_the_page(): void {
		$this->answer_avif(
			array(
				'https://example.test/preview.jpg' => 'https://example.test/preview.jpg.avif',
				'https://example.test/full-77.jpg' => 'https://example.test/full-77.jpg.avif',
			)
		);

		$html = $this->render( 'album-compact.php', $this->album_vars() );

		$this->assertMatchesRegularExpression( '#<a href="https://example\.test/gallery/match-day">\s*<picture><source type="image/avif" srcset="https://example\.test/preview\.jpg\.avif"><img [^>]*></picture>\s*</a>#', $html );
		$this->assertStringNotContainsString( 'data-avif', $html );
	}

	public function test_album_compact_unchanged_without_the_filter(): void {
		$html = $this->render( 'album-compact.php', $this->album_vars( array( 'open_gallery_in_lightbox' => 1 ) ) );

		// The fixture is the markup this template produced before the AVIF support was added.
		$this->assertSame( file_get_contents( __DIR__ . '/fixtures/nggallery-album-lightbox-before-avif.txt' ), $html );
	}

	public function test_album_links_albums_to_their_page_even_with_the_lightbox_option(): void {
		$html = $this->render(
			'album-compact.php',
			$this->album_vars(
				array(
					'open_gallery_in_lightbox' => 1,
					'galleries'                => array( $this->album_gallery( array( 'entity_type' => 'album' ) ) ),
				)
			)
		);

		$this->assertStringNotContainsString( 'data-image-id', $html );
		$this->assertMatchesRegularExpression( '/<a href="https:\/\/example\.test\/gallery\/match-day">\s*<img /', $html );
	}

	public function test_album_links_to_the_page_when_the_lightbox_option_is_off(): void {
		$html = $this->render( 'album-compact.php', $this->album_vars( array( 'open_gallery_in_lightbox' => 0 ) ) );

		$this->assertStringNotContainsString( 'data-image-id', $html );
		$this->assertMatchesRegularExpression( '/<a href="https:\/\/example\.test\/gallery\/match-day">\s*<img /', $html );
	}

	/** @return array<string,array{string}> */
	public static function missing_lightbox_data(): array {
		return array(
			'fullsized url missing'     => array( 'previewpic_fullsized_url' ),
			'displayed gallery missing' => array( 'displayed_gallery' ),
		);
	}

	/** @dataProvider missing_lightbox_data */
	public function test_album_falls_back_to_the_page_link_when_the_lightbox_data_is_missing( string $missing ): void {
		$gallery = $this->album_gallery();
		unset( $gallery->$missing );

		$html = $this->render(
			'album-compact.php',
			$this->album_vars(
				array(
					'open_gallery_in_lightbox' => 1,
					'galleries'                => array( $gallery ),
				)
			)
		);

		$this->assertStringNotContainsString( 'data-image-id', $html );
		$this->assertMatchesRegularExpression( '/<a href="https:\/\/example\.test\/gallery\/match-day">\s*<img /', $html );
	}

	public function test_album_renders_without_notices_when_the_gallery_has_no_previewpic(): void {
		$gallery = $this->album_gallery();
		unset( $gallery->previewpic );

		$html = $this->render(
			'album-compact.php',
			$this->album_vars(
				array(
					'open_gallery_in_lightbox' => 1,
					'galleries'                => array( $gallery ),
				)
			)
		);

		$this->assertStringContainsString( 'Match day', $html );
		$this->assertStringContainsString( 'data-image-id=""', $html );
		$this->assertStringContainsString( 'src="https://example.test/preview.jpg"', $html );
	}

	public function test_album_renders_without_notices_when_the_gallery_has_no_pagelink(): void {
		$gallery = $this->album_gallery();
		unset( $gallery->pagelink );

		$html = $this->render( 'album-compact.php', $this->album_vars( array( 'galleries' => array( $gallery ) ) ) );

		$this->assertStringContainsString( 'Match day', $html );
		$this->assertStringContainsString( 'href=""', $html );
	}

	public function test_album_renders_without_notices_when_pagination_is_not_set(): void {
		$vars = $this->album_vars();
		unset( $vars['pagination'] );

		$html = $this->render( 'album-compact.php', $vars );

		$this->assertStringContainsString( 'gallery-grid', $html );
		$this->assertStringNotContainsString( 'class="pagination', $html );
	}

	public function test_album_prints_the_gallery_description_in_a_div_not_a_paragraph(): void {
		$html = $this->render( 'album-compact.php', $this->album_vars() );

		$this->assertStringContainsString( '<div>Gallery <em>notes</em></div>', $html );
		$this->assertStringNotContainsString( '<p>Gallery', $html );
	}

	public function test_album_placeholder_uses_the_generated_thumbnail_ratio(): void {
		$html = $this->render( 'album-compact.php', $this->album_vars( array( 'galleries' => array( $this->album_gallery( array( 'previewurl' => '' ) ) ) ) ) );

		$this->assertStringNotContainsString( '<img', $html );
		$this->assertStringContainsString( 'style="aspect-ratio:1.5"', $html );
	}

	public function test_album_placeholder_survives_missing_image_gen_params(): void {
		$vars = $this->album_vars( array( 'galleries' => array( $this->album_gallery( array( 'previewurl' => '' ) ) ) ) );
		unset( $vars['image_gen_params'] );

		$this->assertStringContainsString( 'style="aspect-ratio:1"', $this->render( 'album-compact.php', $vars ) );
	}

	public function test_album_escapes_and_sanitizes_text(): void {
		$html = $this->render( 'album-compact.php', $this->album_vars( array( 'galleries' => array( $this->album_gallery( array( 'title' => '<script>x()</script>' ) ) ) ) ) );

		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( 'Spring &lt;i&gt;2026&lt;/i&gt;', $html );
		$this->assertStringContainsString( '<strong>Photos</strong>', $html );
	}

	public function test_album_shows_the_photo_count_and_author_label(): void {
		$user = self::factory()->user->create( array( 'display_name' => 'Ann Author' ) );
		$html = $this->render( 'album-compact.php', $this->album_vars( array( 'galleries' => array( $this->album_gallery( array( 'author' => $user ) ) ) ) ) );

		$this->assertStringContainsString( '<strong>12</strong>', $html );
		$this->assertStringContainsString( 'Ann Author', $html );
	}

	public function test_album_omits_the_author_label_for_an_unknown_user(): void {
		$html = $this->render( 'album-compact.php', $this->album_vars( array( 'galleries' => array( $this->album_gallery( array( 'author' => 999999 ) ) ) ) ) );

		$this->assertStringNotContainsString( 'label warning', $html );
	}

	public function test_album_prints_the_pagination_after_the_grid(): void {
		$html = $this->render( 'album-compact.php', $this->album_vars( array( 'pagination' => "<div class='ngg-navigation'><span class='current'>1</span><a class='page-numbers' data-pageid='2' href='?nggpage=2'>2</a></div>" ) ) );

		$this->assertStringContainsString( '<ul class="pagination text-center">', $html );
		$this->assertGreaterThan( strrpos( $html, 'card-section' ), strpos( $html, 'class="pagination' ) );
	}

	public function test_album_renders_the_grid_without_an_album_header(): void {
		$html = $this->render( 'album-compact.php', $this->album_vars( array( 'album' => null ) ) );

		$this->assertStringNotContainsString( 'album-info', $html );
		$this->assertStringContainsString( 'gallery-grid', $html );
	}

	public function test_album_shows_a_callout_when_it_has_no_galleries(): void {
		$html = $this->render( 'album-compact.php', $this->album_vars( array( 'galleries' => array() ) ) );

		$this->assertStringContainsString( 'callout secondary', $html );
		$this->assertStringNotContainsString( 'gallery-grid', $html );
	}

	public function test_album_hides_the_header_when_descriptions_are_disabled(): void {
		$html = $this->render( 'album-compact.php', $this->album_vars( array( 'enable_descriptions' => 0 ) ) );

		$this->assertStringNotContainsString( 'album-info', $html );
		$this->assertStringNotContainsString( 'Spring &lt;i&gt;2026&lt;/i&gt;', $html );
	}

	public function test_album_hides_the_header_when_the_descriptions_setting_is_absent(): void {
		$vars = $this->album_vars();
		unset( $vars['enable_descriptions'] );

		$this->assertStringNotContainsString( 'album-info', $this->render( 'album-compact.php', $vars ) );
	}

	public function test_album_shows_the_header_when_only_the_original_settings_enable_descriptions(): void {
		$vars = $this->album_vars( array( 'original_settings' => array( 'enable_descriptions' => 1 ) ) );
		unset( $vars['enable_descriptions'] );
		$this->assertStringContainsString( 'album-info', $this->render( 'album-compact.php', $vars ) );

		$vars['enable_descriptions'] = 0;
		$this->assertStringContainsString( 'album-info', $this->render( 'album-compact.php', $vars ) );
	}

	public function test_album_hides_the_header_when_the_original_settings_disable_descriptions(): void {
		$html = $this->render( 'album-compact.php', $this->album_vars( array( 'enable_descriptions' => 0, 'original_settings' => array( 'enable_descriptions' => 0 ) ) ) );

		$this->assertStringNotContainsString( 'album-info', $html );
	}

	public function test_album_grid_and_gallery_descriptions_ignore_the_descriptions_setting(): void {
		$html = $this->render( 'album-compact.php', $this->album_vars( array( 'enable_descriptions' => 0 ) ) );

		$this->assertStringContainsString( 'gallery-grid', $html );
		$this->assertStringContainsString( '<div>Gallery <em>notes</em></div>', $html );
	}

	public function test_album_empty_callout_ignores_the_descriptions_setting(): void {
		$html = $this->render( 'album-compact.php', $this->album_vars( array( 'enable_descriptions' => 0, 'galleries' => array() ) ) );

		$this->assertStringContainsString( 'callout secondary', $html );
		$this->assertStringNotContainsString( 'album-info', $html );
	}

	public function test_album_header_takes_over_nextgens_description_filter(): void {
		$callback = $this->register_nextgen_description_filter();

		$this->render( 'album-compact.php', $this->album_vars() );

		$this->assertFalse( has_filter( self::RENDERING_HOOK, $callback ) );
	}

	public function test_album_leaves_nextgens_description_filter_when_the_header_is_hidden(): void {
		$callback = $this->register_nextgen_description_filter();

		$this->render( 'album-compact.php', $this->album_vars( array( 'enable_descriptions' => 0 ) ) );
		$this->render( 'album-compact.php', $this->album_vars( array( 'album' => null ) ) );

		$this->assertSame( 8, has_filter( self::RENDERING_HOOK, $callback ) );
	}

	public function test_album_renders_nothing_without_an_album_or_galleries(): void {
		$this->assertSame( '', trim( $this->render( 'album-compact.php', $this->album_vars( array( 'album' => null, 'galleries' => array() ) ) ) ) );
	}
}
