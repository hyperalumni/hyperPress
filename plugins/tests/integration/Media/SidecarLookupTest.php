<?php
namespace HyperPress\Tests\Integration\Media;

use HyperPress\Media\NextGen\SidecarLookup;
use WP_UnitTestCase;

final class SidecarLookupTest extends WP_UnitTestCase {

	/** The version query of a sidecar URL: the source mtime set by image(). */
	private const VER = '?ver=1700000000';

	private string $dir = '';

	/** @var string[] Files and directories created outside the gallery directory, removed in tear_down(). */
	private array $extra_files = array();

	/** @var string[] */
	private array $extra_dirs = array();

	public function set_up(): void {
		parent::set_up();
		SidecarLookup::reset();
		$this->dir = WP_CONTENT_DIR . '/gallery-test';
		wp_mkdir_p( $this->dir );
	}

	public function tear_down(): void {
		foreach ( (array) glob( $this->dir . '/*' ) as $file ) {
			if ( is_dir( $file ) && ! is_link( $file ) ) {
				rmdir( $file );
			} else {
				wp_delete_file( $file );
			}
		}
		if ( is_dir( $this->dir ) ) {
			rmdir( $this->dir );
		}
		foreach ( $this->extra_files as $file ) {
			wp_delete_file( $file );
		}
		foreach ( $this->extra_dirs as $dir ) {
			if ( is_dir( $dir ) ) {
				rmdir( $dir );
			}
		}
		SidecarLookup::reset();
		parent::tear_down();
	}

	/** Creates an image and, when $sidecar is true, a fresh sidecar next to it. */
	private function image( string $name, bool $sidecar = true, string $dir = '' ): string {
		$dir    = '' === $dir ? $this->dir : $dir;
		$source = $dir . '/' . $name;
		file_put_contents( $source, str_repeat( 'x', 100 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
		touch( $source, 1700000000 );
		if ( $sidecar ) {
			file_put_contents( $source . '.avif', str_repeat( 'a', 10 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
			touch( $source . '.avif', 1700000000 );
		}
		clearstatcache();
		return $source;
	}

	private function url( string $path ): string {
		return content_url( '/gallery-test/' . $path );
	}

	public function test_a_fresh_sidecar_returns_its_url(): void {
		$this->image( 'photo.jpg' );

		$this->assertSame( $this->url( 'photo.jpg.avif' ) . self::VER, SidecarLookup::url_for( $this->url( 'photo.jpg' ) ) );
	}

	public function test_a_missing_sidecar_returns_empty(): void {
		$this->image( 'photo.jpg', false );

		$this->assertSame( '', SidecarLookup::url_for( $this->url( 'photo.jpg' ) ) );
	}

	public function test_a_stale_sidecar_returns_empty(): void {
		$source = $this->image( 'photo.jpg' );
		touch( $source, 1700000100 );
		clearstatcache();

		$this->assertSame( '', SidecarLookup::url_for( $this->url( 'photo.jpg' ) ) );
	}

	public function test_http_url_matches_an_https_content_url(): void {
		$this->image( 'photo.jpg' );
		$original = $this->url( 'photo.jpg' );
		$http     = preg_replace( '#^https?://#', 'http://', $original );
		$https    = preg_replace( '#^https?://#', 'https://', $original );

		$this->assertSame( preg_replace( '#^https?://#', 'http://', $this->url( 'photo.jpg.avif' ) ) . self::VER, SidecarLookup::url_for( $http ) );
		$this->assertSame( preg_replace( '#^https?://#', 'https://', $this->url( 'photo.jpg.avif' ) ) . self::VER, SidecarLookup::url_for( $https ) );
	}

	public function test_query_string_is_ignored(): void {
		$this->image( 'photo.jpg' );

		$this->assertSame( $this->url( 'photo.jpg.avif' ) . self::VER, SidecarLookup::url_for( $this->url( 'photo.jpg' ) . '?v=123#top' ) );
	}

	public function test_a_url_with_its_own_query_string_yields_exactly_one_ver_query(): void {
		$this->image( 'photo.jpg' );

		$result = SidecarLookup::url_for( $this->url( 'photo.jpg' ) . '?v=123&ver=9&x=1#top' );

		$this->assertSame( $this->url( 'photo.jpg.avif' ) . self::VER, $result );
		$this->assertSame( 1, substr_count( $result, '?' ) );
		$this->assertSame( 1, substr_count( $result, 'ver=' ) );
		$this->assertStringNotContainsString( '&', $result );
	}

	public function test_a_re_encoded_sidecar_gets_a_different_url(): void {
		$source = $this->image( 'photo.jpg' );
		$before = SidecarLookup::url_for( $this->url( 'photo.jpg' ) );

		// The source changed and the sidecar was encoded again, with the new mtime.
		touch( $source, 1700000500 );
		touch( $source . '.avif', 1700000500 );
		clearstatcache();
		SidecarLookup::reset();
		$after = SidecarLookup::url_for( $this->url( 'photo.jpg' ) );

		$this->assertNotSame( '', $after );
		$this->assertNotSame( $before, $after );
		$this->assertSame( $this->url( 'photo.jpg.avif' ) . '?ver=1700000500', $after );
	}

	public function test_percent_encoded_and_unicode_names_are_decoded(): void {
		$this->image( 'my photo.jpg' );
		$this->image( 'été.JPG' );

		$this->assertSame( $this->url( 'my%20photo.jpg.avif' ) . self::VER, SidecarLookup::url_for( $this->url( 'my%20photo.jpg' ) ) );
		$this->assertSame( $this->url( 'été.JPG.avif' ) . self::VER, SidecarLookup::url_for( $this->url( 'été.JPG' ) ) );
		$this->assertSame( $this->url( '%C3%A9t%C3%A9.JPG.avif' ) . self::VER, SidecarLookup::url_for( $this->url( '%C3%A9t%C3%A9.JPG' ) ) );
	}

	public function test_dot_dot_traversal_returns_empty(): void {
		$outside = dirname( WP_CONTENT_DIR );
		if ( ! is_writable( $outside ) ) {
			// Fall back to a path that cannot be inside the content directory by construction.
			$this->assertSame( '', SidecarLookup::url_for( $this->url( '../../../../../../etc/hostname.jpg' ) ) );
			return;
		}
		$name               = 'hp-outside-' . wp_generate_password( 6, false ) . '.jpg';
		$this->extra_files[] = $this->image( $name, true, $outside );
		$this->extra_files[] = $outside . '/' . $name . '.avif';

		$this->assertSame( '', SidecarLookup::url_for( $this->url( '../../' . $name ) ) );
	}

	public function test_a_symlink_leading_out_of_the_content_dir_returns_empty(): void {
		$outside = trailingslashit( get_temp_dir() ) . 'hp-outside-' . wp_generate_password( 8, false );
		wp_mkdir_p( $outside );
		$this->extra_dirs[]  = $outside;
		$this->extra_files[] = $this->image( 'photo.jpg', true, $outside );
		$this->extra_files[] = $outside . '/photo.jpg.avif';
		symlink( $outside, $this->dir . '/link-out' );

		$this->assertSame( '', SidecarLookup::url_for( $this->url( 'link-out/photo.jpg' ) ) );
	}

	public function test_a_url_outside_the_content_dir_returns_empty(): void {
		$this->image( 'photo.jpg' );

		$this->assertSame( '', SidecarLookup::url_for( 'http://example.org/elsewhere/gallery-test/photo.jpg' ) );
		$this->assertSame( '', SidecarLookup::url_for( 'http://other.example.net/wp-content/gallery-test/photo.jpg' ) );
		$this->assertSame( '', SidecarLookup::url_for( '' ) );
	}

	public function test_non_image_extensions_return_empty(): void {
		$this->image( 'doc.pdf' );
		$this->image( 'anim.gif' );
		$this->image( 'noext' );

		$this->assertSame( '', SidecarLookup::url_for( $this->url( 'doc.pdf' ) ) );
		$this->assertSame( '', SidecarLookup::url_for( $this->url( 'anim.gif' ) ) );
		$this->assertSame( '', SidecarLookup::url_for( $this->url( 'noext' ) ) );
		$this->assertSame( '', SidecarLookup::url_for( $this->url( 'photo.jpg.avif' ) ) );
	}

	public function test_a_directory_with_an_image_extension_returns_empty(): void {
		wp_mkdir_p( $this->dir . '/folder.jpg' );

		$this->assertSame( '', SidecarLookup::url_for( $this->url( 'folder.jpg' ) ) );
	}

	public function test_the_filter_is_registered_and_used_through_apply_filters(): void {
		$this->image( 'photo.jpg' );
		$url = $this->url( 'photo.jpg' );

		$this->assertSame( 10, has_filter( 'hyperpress_nextgen_avif_url', array( SidecarLookup::class, 'filter' ) ) );
		$this->assertSame( $this->url( 'photo.jpg.avif' ) . self::VER, apply_filters( 'hyperpress_nextgen_avif_url', '', $url ) );
		$this->assertSame( 'https://cdn.example/x.avif', apply_filters( 'hyperpress_nextgen_avif_url', 'https://cdn.example/x.avif', $url ) );
		$this->assertSame( '', apply_filters( 'hyperpress_nextgen_avif_url', '', $this->url( 'missing.jpg' ) ) );
	}

	public function test_the_filter_is_total_for_odd_input(): void {
		$this->assertSame( '', SidecarLookup::filter( null, 'x' ) );
		$this->assertSame( '', SidecarLookup::filter( array(), 5 ) );
		$this->assertSame( '', SidecarLookup::filter( '', null ) );
		$this->assertSame( 'https://cdn.example/x.avif', SidecarLookup::filter( 'https://cdn.example/x.avif', 5 ) );

		$this->image( 'photo.jpg' );
		$this->assertSame( $this->url( 'photo.jpg.avif' ) . self::VER, SidecarLookup::filter( null, $this->url( 'photo.jpg' ) ) );
	}

	public function test_a_symlinked_source_whose_sidecar_is_only_beside_the_target_returns_empty(): void {
		$this->image( 'target.jpg' );
		if ( ! @symlink( $this->dir . '/target.jpg', $this->dir . '/link.jpg' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- symlink() may be disallowed here; the test skips then.
			$this->markTestSkipped( 'symlink() is not allowed here.' );
		}

		$this->assertSame( $this->url( 'target.jpg.avif' ) . self::VER, SidecarLookup::url_for( $this->url( 'target.jpg' ) ) );
		$this->assertSame( '', SidecarLookup::url_for( $this->url( 'link.jpg' ) ) );
	}

	public function test_results_are_memoized_until_reset(): void {
		$source = $this->image( 'photo.jpg' );
		$url    = $this->url( 'photo.jpg' );
		$this->assertSame( $this->url( 'photo.jpg.avif' ) . self::VER, SidecarLookup::url_for( $url ) );

		wp_delete_file( $source . '.avif' );
		clearstatcache();
		$this->assertSame( $this->url( 'photo.jpg.avif' ) . self::VER, SidecarLookup::url_for( $url ), 'Memoized.' );

		SidecarLookup::reset();
		$this->assertSame( '', SidecarLookup::url_for( $url ) );
	}
}
