<?php
namespace HyperPress\Tests\Integration\Media;

use HyperPress\Media\NextGen\AvifSidecars;
use WP_UnitTestCase;

final class AvifSidecarsTest extends WP_UnitTestCase {

	private string $dir = '';

	/** @var int Calls the fake encoder received. */
	private int $calls = 0;

	public function set_up(): void {
		parent::set_up();
		$this->dir = trailingslashit( get_temp_dir() ) . 'hp-avif-' . wp_generate_password( 8, false );
		wp_mkdir_p( $this->dir );
		$this->calls = 0;
	}

	public function tear_down(): void {
		if ( is_dir( $this->dir ) ) {
			chmod( $this->dir, 0755 );
			foreach ( (array) glob( $this->dir . '/*' ) as $file ) {
				wp_delete_file( $file );
			}
			rmdir( $this->dir );
		}
		parent::tear_down();
	}

	private function source( string $name = 'photo.jpg', int $bytes = 1000 ): string {
		$path = $this->dir . '/' . $name;
		file_put_contents( $path, str_repeat( 'x', $bytes ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
		clearstatcache();
		return $path;
	}

	/** An encoder writing $bytes bytes and counting its calls. */
	private function encoder( int $bytes = 100 ): callable {
		return function ( string $source, string $dest ) use ( $bytes ): bool {
			++$this->calls;
			return false !== file_put_contents( $dest, str_repeat( 'a', $bytes ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
		};
	}

	/** @return string[] File names left in the temp directory. */
	private function names(): array {
		$names = array_map( 'basename', (array) glob( $this->dir . '/*' ) );
		sort( $names );
		return $names;
	}

	public function test_path_appends_avif_to_the_full_name_keeping_uppercase_extensions(): void {
		$this->assertSame( '/a/b/IMG_1.JPG.avif', AvifSidecars::path( '/a/b/IMG_1.JPG' ) );
		$this->assertSame( '/a/b/c.png.avif', AvifSidecars::path( '/a/b/c.png' ) );
	}

	public function test_convert_creates_a_sidecar_with_the_source_mtime(): void {
		$source = $this->source();
		touch( $source, 1700000000 );

		$status = AvifSidecars::convert( $source, $this->encoder() );

		clearstatcache();
		$this->assertSame( AvifSidecars::STATUS_CREATED, $status );
		$this->assertFileExists( $source . '.avif' );
		$this->assertSame( 1700000000, filemtime( $source . '.avif' ) );
		$this->assertTrue( AvifSidecars::is_fresh( $source ) );
		$this->assertSame( array( 'photo.jpg', 'photo.jpg.avif' ), $this->names() );
	}

	public function test_convert_reports_fresh_and_does_not_call_the_encoder_again(): void {
		$source = $this->source();
		AvifSidecars::convert( $source, $this->encoder() );

		$status = AvifSidecars::convert( $source, $this->encoder() );

		$this->assertSame( AvifSidecars::STATUS_FRESH, $status );
		$this->assertSame( 1, $this->calls );
	}

	public function test_a_source_with_a_different_mtime_makes_the_sidecar_stale_and_it_is_rewritten(): void {
		$source = $this->source();
		AvifSidecars::convert( $source, $this->encoder( 100 ) );

		touch( $source, filemtime( $source ) + 60 );
		clearstatcache();
		$this->assertFalse( AvifSidecars::is_fresh( $source ) );

		$status = AvifSidecars::convert( $source, $this->encoder( 200 ) );

		clearstatcache();
		$this->assertSame( AvifSidecars::STATUS_CREATED, $status );
		$this->assertSame( 2, $this->calls );
		$this->assertSame( 200, filesize( $source . '.avif' ) );
		$this->assertTrue( AvifSidecars::is_fresh( $source ) );
	}

	public function test_a_failing_encoder_leaves_no_partial_or_temp_file_and_returns_failed(): void {
		$source  = $this->source();
		$partial = function ( string $src, string $dest ): bool {
			file_put_contents( $dest, 'partial' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
			return false;
		};

		$status = AvifSidecars::convert( $source, $partial );

		$this->assertSame( AvifSidecars::STATUS_FAILED, $status );
		$this->assertSame( array( 'photo.jpg' ), $this->names() );
		$this->assertFalse( AvifSidecars::is_fresh( $source ) );
	}

	public function test_a_throwing_encoder_returns_failed(): void {
		$source = $this->source();
		$throws = function ( string $src, string $dest ): bool {
			file_put_contents( $dest, 'partial' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
			throw new \RuntimeException( 'boom' );
		};

		$status = AvifSidecars::convert( $source, $throws );

		$this->assertSame( AvifSidecars::STATUS_FAILED, $status );
		$this->assertSame( array( 'photo.jpg' ), $this->names() );
	}

	public function test_missing_and_zero_byte_sources_are_skipped_or_failed_without_files(): void {
		$zero = $this->source( 'empty.jpg', 0 );

		$missing = AvifSidecars::convert( $this->dir . '/nope.jpg', $this->encoder() );
		$empty   = AvifSidecars::convert( $zero, $this->encoder() );

		$this->assertContains( $missing, array( AvifSidecars::STATUS_SKIPPED, AvifSidecars::STATUS_FAILED ) );
		$this->assertContains( $empty, array( AvifSidecars::STATUS_SKIPPED, AvifSidecars::STATUS_FAILED ) );
		$this->assertSame( 0, $this->calls );
		$this->assertSame( array( 'empty.jpg' ), $this->names() );
	}

	public function test_unsupported_types_such_as_gif_are_skipped(): void {
		$source = $this->source( 'anim.gif' );

		$status = AvifSidecars::convert( $source, $this->encoder() );

		$this->assertSame( AvifSidecars::STATUS_SKIPPED, $status );
		$this->assertSame( 0, $this->calls );
		$this->assertSame( array( 'anim.gif' ), $this->names() );
	}

	public function test_an_avif_not_smaller_than_the_source_is_discarded_and_reports_larger(): void {
		$source = $this->source( 'photo.jpg', 1000 );

		$status = AvifSidecars::convert( $source, $this->encoder( 1000 ) );

		$this->assertSame( AvifSidecars::STATUS_LARGER, $status );
		$this->assertSame( array( 'photo.jpg' ), $this->names() );
	}

	public function test_force_encodes_a_fresh_sidecar_again_and_replaces_it(): void {
		$source = $this->source();
		AvifSidecars::convert( $source, $this->encoder( 100 ) );

		$status = AvifSidecars::convert( $source, $this->encoder( 300 ), true );

		clearstatcache();
		$this->assertSame( AvifSidecars::STATUS_CREATED, $status );
		$this->assertSame( 2, $this->calls );
		$this->assertSame( 300, filesize( $source . '.avif' ) );
		$this->assertTrue( AvifSidecars::is_fresh( $source ) );
		$this->assertSame( array( 'photo.jpg', 'photo.jpg.avif' ), $this->names() );
	}

	public function test_force_with_a_larger_result_removes_the_old_sidecar(): void {
		$source = $this->source( 'photo.jpg', 1000 );
		AvifSidecars::convert( $source, $this->encoder( 100 ) );
		$this->assertFileExists( $source . '.avif' );

		$status = AvifSidecars::convert( $source, $this->encoder( 2000 ), true );

		$this->assertSame( AvifSidecars::STATUS_LARGER, $status );
		$this->assertSame( array( 'photo.jpg' ), $this->names() );
	}

	public function test_remove_deletes_only_the_sidecar(): void {
		$source = $this->source();
		AvifSidecars::convert( $source, $this->encoder() );

		$this->assertTrue( AvifSidecars::remove( $source ) );
		$this->assertSame( array( 'photo.jpg' ), $this->names() );
		$this->assertTrue( AvifSidecars::remove( $source ), 'Removing a missing sidecar is still a success.' );
		$this->assertFileExists( $source );
	}

	public function test_convert_in_a_read_only_directory_returns_failed(): void {
		$source = $this->source();
		chmod( $this->dir, 0555 );
		clearstatcache();
		if ( is_writable( $this->dir ) ) {
			$this->markTestSkipped( 'Directory permissions are not enforced for this user (root).' );
		}

		$encoder = function ( string $src, string $dest ): bool {
			++$this->calls;
			return is_writable( dirname( $dest ) ) && false !== file_put_contents( $dest, 'aaa' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
		};

		$status = AvifSidecars::convert( $source, $encoder );

		$this->assertSame( AvifSidecars::STATUS_FAILED, $status );
		$this->assertSame( array( 'photo.jpg' ), $this->names() );
	}

	public function test_a_source_replaced_while_encoding_gets_no_sidecar_and_no_temp_file(): void {
		$source = $this->source( 'photo.jpg', 1000 );
		touch( $source, 1700000000 );
		$replacing = function ( string $src, string $dest ): bool {
			++$this->calls;
			file_put_contents( $dest, str_repeat( 'a', 100 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
			file_put_contents( $src, str_repeat( 'y', 1200 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
			touch( $src, 1700000500 );
			return true;
		};

		$status = AvifSidecars::convert( $source, $replacing );

		$this->assertSame( AvifSidecars::STATUS_FAILED, $status );
		$this->assertSame( 1, $this->calls );
		$this->assertSame( array( 'photo.jpg' ), $this->names() );
		$this->assertFalse( AvifSidecars::is_fresh( $source ) );
	}

	public function test_the_sidecar_is_fresh_the_moment_it_is_in_place(): void {
		$source = $this->source();
		touch( $source, 1700000000 );
		$seen = null;
		$spy  = function ( string $src, string $dest ) use ( &$seen ): bool {
			file_put_contents( $dest, str_repeat( 'a', 100 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
			$seen = $dest;
			return true;
		};

		AvifSidecars::convert( $source, $spy );

		clearstatcache();
		$this->assertNotNull( $seen );
		$this->assertFileDoesNotExist( $seen, 'The temp file was renamed away.' );
		$this->assertSame( filemtime( $source ), filemtime( $source . '.avif' ) );
		$this->assertSame( fileperms( $source ) & 0777, fileperms( $source . '.avif' ) & 0777 );
	}

	public function test_the_encoder_filter_supplies_the_encoder_when_none_is_passed(): void {
		$source = $this->source();
		add_filter(
			'hyperpress_media_nextgen_avif_encoder',
			fn() => $this->encoder( 50 )
		);

		$status = AvifSidecars::convert( $source );

		$this->assertSame( AvifSidecars::STATUS_CREATED, $status );
		$this->assertSame( 1, $this->calls );
	}

	public function test_the_default_encoder_receives_the_filtered_quality_and_speed(): void {
		$source = $this->source();
		add_filter( 'hyperpress_media_nextgen_avif_quality', fn() => 33 );
		add_filter( 'hyperpress_media_nextgen_avif_speed', fn() => 7 );
		$seen = array();
		add_filter(
			'hyperpress_media_nextgen_avif_encoder',
			function () use ( &$seen ) {
				return function ( string $src, string $dest, int $quality, int $speed ) use ( &$seen ): bool {
					$seen = array( $quality, $speed );
					return false;
				};
			}
		);

		AvifSidecars::convert( $source );

		$this->assertSame( array( 33, 7 ), $seen );
	}
}
