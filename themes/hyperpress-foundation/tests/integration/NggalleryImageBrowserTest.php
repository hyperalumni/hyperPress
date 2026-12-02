<?php
namespace HyperPress\ThemeTests\Integration;

use HyperPress\ThemeTests\Integration\Concerns\NggalleryTemplateHelpers;
use WP_UnitTestCase;

require_once __DIR__ . '/Concerns/NggalleryTemplateHelpers.php';

final class NggalleryImageBrowserTest extends WP_UnitTestCase {

	use NggalleryTemplateHelpers;

	public function tear_down(): void {
		remove_all_filters( 'hyperpress_nextgen_avif_url' );
		remove_all_filters( 'wp_kses_allowed_html' );
		parent::tear_down();
	}

	private function image( array $over = array() ): object {
		return (object) array_merge(
			array(
				'anchor'              => 'ngg-imagebrowser-abc123-42',
				'previous_pid'        => 41,
				'previous_image_link' => 'https://example.test/gallery/image/41',
				'next_pid'            => 43,
				'next_image_link'     => 'https://example.test/gallery/image/43',
				'number'              => 3,
				'total'               => 12,
				'alttext'             => 'Goal celebration',
				'href_link'           => '<a href="https://example.test/full-42.jpg" class="ngg-simplelightbox" data-image-id="42" rel="set-1"><img src="https://example.test/photo-42.jpg" alt="Goal celebration"></a>',
				'description'         => 'Second half <em>winner</em>',
			),
			$over
		);
	}

	private function vars( array $over = array() ): array {
		return array_merge(
			array(
				'image'             => $this->image(),
				'displayed_gallery' => new class() {
					public function id(): string {
						return 'dg-77';
					}
				},
			),
			$over
		);
	}

	/** @return array<string,array{string}> */
	public static function templates(): array {
		return array(
			'imagebrowser'         => array( 'imagebrowser.php' ),
			'imagebrowser-caption' => array( 'imagebrowser-caption.php' ),
		);
	}

	/** @dataProvider templates */
	public function test_the_wrapper_keeps_the_hooks_the_ajax_script_binds_to( string $file ): void {
		$html = $this->render( $file, $this->vars() );

		$this->assertStringContainsString( '<div class="ngg-imagebrowser" id="ngg-imagebrowser-abc123-42" data-nextgen-gallery-id="dg-77">', $html );
	}

	/** @dataProvider templates */
	public function test_the_title_is_an_h3( string $file ): void {
		$this->assertStringContainsString( '<h3>Goal celebration</h3>', $this->render( $file, $this->vars() ) );
	}

	/** @dataProvider templates */
	public function test_the_title_is_decoded_like_the_stock_template( string $file ): void {
		$html = $this->render( $file, $this->vars( array( 'image' => $this->image( array( 'alttext' => 'It&#039;s a <em>test</em>' ) ) ) ) );

		$this->assertStringContainsString( '<h3>It\'s a <em>test</em></h3>', $html );
	}

	/** @dataProvider templates */
	public function test_an_entity_encoded_script_in_the_title_is_removed( string $file ): void {
		$html = $this->render( $file, $this->vars( array( 'image' => $this->image( array( 'alttext' => '&lt;script&gt;alert(1)&lt;/script&gt;Title' ) ) ) ) );

		preg_match( '/<h3>(.*?)<\/h3>/s', $html, $m );
		$this->assertStringNotContainsString( '<script', $m[1] );
		$this->assertStringContainsString( 'Title', $m[1] );
	}

	/** @dataProvider templates */
	public function test_a_raw_script_in_the_title_is_stripped( string $file ): void {
		$html = $this->render( $file, $this->vars( array( 'image' => $this->image( array( 'alttext' => '<script>alert(1)</script>Title' ) ) ) ) );

		preg_match( '/<h3>(.*?)<\/h3>/s', $html, $m );
		$this->assertStringNotContainsString( '<script', $m[1] );
		$this->assertStringContainsString( 'Title', $m[1] );
	}

	/** @dataProvider templates */
	public function test_the_image_link_gets_thumbnail_merged_into_nextgens_own_class( string $file ): void {
		$html = $this->render( $file, $this->vars() );

		$this->assertMatchesRegularExpression( '/<div class="text-center">\s*<a [^>]*class="ngg-simplelightbox thumbnail"[^>]*>\s*<img /', $html );
		$this->assertSame( 1, preg_match_all( '/<a [^>]*href="https:\/\/example\.test\/full-42\.jpg"[^>]*>/', $html, $m ) );
		$this->assertSame( 1, substr_count( $m[0][0], 'class=' ) );
		$this->assertStringContainsString( 'data-image-id="42"', $html );
		$this->assertStringContainsString( 'rel="set-1"', $html );
		$this->assertStringContainsString( 'src="https://example.test/photo-42.jpg"', $html );
	}

	/** @dataProvider templates */
	public function test_an_image_without_an_anchor_is_printed_unchanged( string $file ): void {
		$html = $this->render( $file, $this->vars( array( 'image' => $this->image( array( 'href_link' => '<img src="https://example.test/bare.jpg" alt="Bare">' ) ) ) ) );

		$this->assertMatchesRegularExpression( '/<div class="text-center">\s*<img src="https:\/\/example\.test\/bare\.jpg" alt="Bare">\s*<\/div>/', $html );
		$this->assertStringNotContainsString( 'thumbnail', $html );
	}

	/** @dataProvider templates */
	public function test_previous_and_next_are_hollow_buttons_keeping_the_nextgen_hooks( string $file ): void {
		$html = $this->render( $file, $this->vars() );

		$this->assertStringContainsString( '<div class="button-group', $html );
		$this->assertStringContainsString( '<a class="button hollow ngg-browser-prev" id="ngg-prev-41" href="https://example.test/gallery/image/41">', $html );
		$this->assertStringContainsString( '<a class="button hollow ngg-browser-next" id="ngg-next-43" href="https://example.test/gallery/image/43">', $html );
		$this->assertStringContainsString( 'Previous', $html );
		$this->assertStringContainsString( 'Next', $html );
		$this->assertStringNotContainsString( 'disabled', $html );
	}

	/** @dataProvider templates */
	public function test_the_first_image_has_a_disabled_previous_placeholder( string $file ): void {
		$html = $this->render( $file, $this->vars( array( 'image' => $this->image( array( 'previous_pid' => 0, 'previous_image_link' => '' ) ) ) ) );

		$this->assertMatchesRegularExpression( '/<span class="button hollow disabled"[^>]*>[^<]*Previous/', $html );
		$this->assertStringNotContainsString( 'ngg-browser-prev', $html );
		$this->assertStringNotContainsString( 'ngg-prev-', $html );
		$this->assertStringContainsString( 'ngg-browser-next', $html );
	}

	/** @dataProvider templates */
	public function test_the_last_image_has_a_disabled_next_placeholder( string $file ): void {
		$html = $this->render( $file, $this->vars( array( 'image' => $this->image( array( 'next_pid' => 0, 'next_image_link' => '' ) ) ) ) );

		$this->assertMatchesRegularExpression( '/<span class="button hollow disabled"[^>]*>[^<]*Next/', $html );
		$this->assertStringNotContainsString( 'ngg-browser-next', $html );
		$this->assertStringNotContainsString( 'ngg-next-', $html );
		$this->assertStringContainsString( 'ngg-browser-prev', $html );
	}

	/** @dataProvider templates */
	public function test_the_counter_reads_image_n_of_m( string $file ): void {
		$html = $this->render( $file, $this->vars() );

		$this->assertStringContainsString( 'Image 3 of 12', $html );
	}

	/** @dataProvider templates */
	public function test_the_description_is_a_sanitized_callout( string $file ): void {
		$html = $this->render( $file, $this->vars( array( 'image' => $this->image( array( 'description' => 'Second half <em>winner</em><script></script>' ) ) ) ) );

		$this->assertMatchesRegularExpression( '/<div class="callout[^"]*">\s*Second half <em>winner<\/em>\s*<\/div>/', $html );
		$this->assertStringNotContainsString( '<script>', $html );
	}

	/** @dataProvider templates */
	public function test_the_description_is_decoded_like_the_stock_template( string $file ): void {
		$html = $this->render( $file, $this->vars( array( 'image' => $this->image( array( 'description' => 'It&#039;s <em>x</em>' ) ) ) ) );

		$this->assertMatchesRegularExpression( '/<div class="callout[^"]*">\s*It\'s <em>x<\/em>\s*<\/div>/', $html );
	}

	/** @dataProvider templates */
	public function test_an_entity_encoded_script_in_the_description_is_removed( string $file ): void {
		$html = $this->render( $file, $this->vars( array( 'image' => $this->image( array( 'description' => '&lt;script&gt;alert(1)&lt;/script&gt;Done' ) ) ) ) );

		preg_match( '/<div class="callout[^"]*">(.*?)<\/div>/s', $html, $m );
		$this->assertStringNotContainsString( '<script', $m[1] );
		$this->assertStringContainsString( 'Done', $m[1] );
	}

	/** @dataProvider templates */
	public function test_an_empty_description_renders_no_callout( string $file ): void {
		$html = $this->render( $file, $this->vars( array( 'image' => $this->image( array( 'description' => '' ) ) ) ) );

		$this->assertStringNotContainsString( 'callout', $html );
	}

	/** @dataProvider templates */
	public function test_no_ngg_classes_beyond_the_ajax_hooks( string $file ): void {
		$html = $this->render( $file, $this->vars() );

		preg_match_all( '/ngg-[a-z-]+/', preg_replace( '/id="[^"]*"/', '', $html ), $m );
		$this->assertEqualsCanonicalizing( array( 'ngg-imagebrowser', 'ngg-browser-prev', 'ngg-browser-next', 'ngg-simplelightbox' ), array_unique( $m[0] ) );
	}

	/** @dataProvider templates */
	public function test_nothing_renders_without_an_image( string $file ): void {
		$this->assertSame( '', trim( $this->render( $file, $this->vars( array( 'image' => null ) ) ) ) );
	}

	/** @dataProvider templates */
	public function test_image_browser_keeps_picture_and_data_avif_through_kses( string $file ): void {
		add_filter(
			'hyperpress_nextgen_avif_url',
			static fn( $avif, $url ) => array(
				'https://example.test/full-42.jpg'  => 'https://example.test/full-42.jpg.avif',
				'https://example.test/photo-42.jpg' => 'https://example.test/photo-42.jpg.avif',
			)[ $url ] ?? $avif,
			10,
			2
		);

		$html = $this->render( $file, $this->vars() );

		$this->assertMatchesRegularExpression(
			'#<div class="text-center">\s*<a [^>]*data-avif="https://example\.test/full-42\.jpg\.avif"[^>]*>\s*<picture><source type="image/avif" srcset="https://example\.test/photo-42\.jpg\.avif"><img src="https://example\.test/photo-42\.jpg" alt="Goal celebration"></picture>\s*</a>#',
			$html
		);
		$this->assertStringContainsString( 'class="ngg-simplelightbox thumbnail"', $html );
		$this->assertStringContainsString( 'data-image-id="42"', $html );
		$this->assertStringContainsString( 'rel="set-1"', $html );
	}

	public function test_image_browser_original_sidecar_alone_sets_data_avif_without_picture(): void {
		add_filter( 'hyperpress_nextgen_avif_url', static fn( $avif, $url ) => 'https://example.test/full-42.jpg' === $url ? 'https://example.test/full-42.jpg.avif' : $avif, 10, 2 );

		$html = $this->render( 'imagebrowser.php', $this->vars() );

		$this->assertStringContainsString( 'data-avif="https://example.test/full-42.jpg.avif"', $html );
		$this->assertStringNotContainsString( 'picture', $html );
	}

	public function test_image_browser_is_unchanged_without_the_filter(): void {
		$html = $this->render( 'imagebrowser.php', $this->vars() );

		$this->assertStringNotContainsString( 'picture', $html );
		$this->assertStringNotContainsString( 'data-avif', $html );
	}

	public function test_image_browser_still_strips_unsafe_markup_next_to_the_avif_markup(): void {
		add_filter( 'hyperpress_nextgen_avif_url', static fn( $avif, $url ) => $url . '.avif', 10, 2 );

		$html = $this->render( 'imagebrowser.php', $this->vars( array( 'image' => $this->image( array( 'href_link' => '<a href="https://example.test/full-42.jpg" onclick="x()"><img src="https://example.test/photo-42.jpg" alt="A"><script>y()</script></a>' ) ) ) ) );

		$this->assertStringContainsString( '<picture>', $html );
		$this->assertStringNotContainsString( 'onclick', $html );
		$this->assertStringNotContainsString( '<script', $html );
	}

	public function test_an_image_link_without_an_img_or_href_is_left_alone_with_a_sidecar_filter(): void {
		add_filter( 'hyperpress_nextgen_avif_url', static fn( $avif, $url ) => $url . '.avif', 10, 2 );

		$html = $this->render( 'imagebrowser.php', $this->vars( array( 'image' => $this->image( array( 'href_link' => '<a>text</a>' ) ) ) ) );

		$this->assertStringContainsString( '<a class="thumbnail">text</a>', $html );
		$this->assertStringNotContainsString( 'data-avif', $html );
		$this->assertStringNotContainsString( 'picture', $html );
	}

	public function test_an_img_with_a_raw_greater_than_sign_in_an_attribute_is_not_wrapped(): void {
		add_filter( 'hyperpress_nextgen_avif_url', static fn( $avif, $url ) => 'https://example.test/photo-42.jpg' === $url ? 'https://example.test/photo-42.jpg.avif' : $avif, 10, 2 );
		$link = '<a href="https://example.test/full-42.jpg" title="a > b"><img alt="Goal > celebration" src="https://example.test/photo-42.jpg"></a>';

		$this->assertSame( $link, hyperpress_nextgen_avif_link( $link ) );

		$html = $this->render( 'imagebrowser.php', $this->vars( array( 'image' => $this->image( array( 'href_link' => $link ) ) ) ) );

		$this->assertStringNotContainsString( 'picture', $html );
		$this->assertStringNotContainsString( 'avif', $html );
		$this->assertStringContainsString( 'src="https://example.test/photo-42.jpg"', $html );
	}

	public function test_an_img_like_text_in_an_anchor_attribute_does_not_get_the_wrapper(): void {
		add_filter( 'hyperpress_nextgen_avif_url', static fn( $avif, $url ) => 'https://example.test/photo-42.jpg' === $url ? 'https://example.test/photo-42.jpg.avif' : $avif, 10, 2 );
		$link = '<a href="https://example.test/full-42.jpg" title="<img src=\'x.jpg\'>"><img src="https://example.test/photo-42.jpg" alt="A"></a>';

		$this->assertSame( $link, hyperpress_nextgen_avif_link( $link ) );
	}

	public function test_an_avif_url_that_esc_url_rejects_adds_no_markup(): void {
		add_filter( 'hyperpress_nextgen_avif_url', static fn() => 'javascript:alert(1)' );

		$this->assertSame( '', hyperpress_nextgen_avif_url( 'https://example.test/a.jpg' ) );

		$html = $this->render( 'imagebrowser.php', $this->vars() );

		$this->assertStringNotContainsString( 'picture', $html );
		$this->assertStringNotContainsString( 'data-avif', $html );
		$this->assertStringNotContainsString( 'javascript', $html );
	}

	public function test_the_kses_source_entry_keeps_the_core_allowances(): void {
		add_filter(
			'wp_kses_allowed_html',
			static function ( $tags, $context ) {
				if ( 'post' === $context ) {
					$tags['source']['data-core-kept'] = true;
				}
				return $tags;
			},
			10,
			2
		);
		$link = '<a href="https://example.test/full-42.jpg"><picture><source data-core-kept="1" type="image/webp" srcset="https://example.test/a.webp"><img src="https://example.test/photo-42.jpg" alt="A"></picture></a>';

		$html = $this->render( 'imagebrowser.php', $this->vars( array( 'image' => $this->image( array( 'href_link' => $link ) ) ) ) );

		$this->assertStringContainsString( 'data-core-kept="1"', $html );
		$this->assertStringContainsString( 'srcset="https://example.test/a.webp"', $html );
	}

	public function test_both_templates_render_identical_markup(): void {
		$this->assertSame(
			$this->render( 'imagebrowser.php', $this->vars() ),
			$this->render( 'imagebrowser-caption.php', $this->vars() )
		);
	}
}
