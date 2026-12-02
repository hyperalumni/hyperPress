<?php
namespace HyperPress\Tests\Integration\Media;

use HyperPress\Media\NextGen\AvifEncoder;
use WP_UnitTestCase;

final class AvifEncoderTest extends WP_UnitTestCase {

	/** @var string[] */
	private array $temp_files = array();

	public function set_up(): void {
		parent::set_up();
		if ( ! AvifEncoder::available() ) {
			$this->markTestSkipped( 'GD has no imageavif() here.' );
		}
	}

	public function tear_down(): void {
		foreach ( $this->temp_files as $file ) {
			if ( file_exists( $file ) ) {
				wp_delete_file( $file );
			}
		}
		$this->temp_files = array();
		parent::tear_down();
	}

	private function temp( string $suffix ): string {
		$path               = wp_tempnam( 'avif-encoder' ) . $suffix;
		$this->temp_files[] = $path;
		return $path;
	}

	public function test_encode_writes_a_decodable_avif(): void {
		$source = $this->temp( '.png' );
		$image  = imagecreatetruecolor( 16, 8 );
		imagefill( $image, 0, 0, (int) imagecolorallocate( $image, 200, 30, 30 ) );
		imagepng( $image, $source );
		$dest = $this->temp( '.avif' );

		$result = AvifEncoder::encode( $source, $dest, AvifEncoder::DEFAULT_QUALITY, AvifEncoder::DEFAULT_SPEED );

		$this->assertTrue( $result );
		$info = getimagesize( $dest );
		$this->assertIsArray( $info );
		$this->assertSame( 'image/avif', $info['mime'] );
		$this->assertSame( 16, $info[0] );
		$this->assertSame( 8, $info[1] );
		$decoded = imagecreatefromavif( $dest );
		$this->assertNotFalse( $decoded );
	}

	public function test_exif_orientation_6_swaps_width_and_height(): void {
		if ( ! function_exists( 'exif_read_data' ) ) {
			$this->markTestSkipped( 'The exif extension is not loaded.' );
		}
		$source = dirname( __DIR__, 2 ) . '/fixtures/media/orientation-6.jpg';
		$dest   = $this->temp( '.avif' );
		$this->assertSame( array( 4, 2 ), array_slice( (array) getimagesize( $source ), 0, 2 ) );

		$result = AvifEncoder::encode( $source, $dest, AvifEncoder::DEFAULT_QUALITY, AvifEncoder::DEFAULT_SPEED );

		$this->assertTrue( $result );
		$info = getimagesize( $dest );
		$this->assertIsArray( $info );
		$this->assertSame( 2, $info[0] );
		$this->assertSame( 4, $info[1] );
	}

	public function test_png_alpha_is_kept(): void {
		$source = $this->temp( '.png' );
		$image  = imagecreatetruecolor( 8, 8 );
		imagealphablending( $image, false );
		imagesavealpha( $image, true );
		imagefill( $image, 0, 0, (int) imagecolorallocatealpha( $image, 0, 0, 0, 127 ) );
		imagepng( $image, $source );
		$dest = $this->temp( '.avif' );

		$result = AvifEncoder::encode( $source, $dest, 80, AvifEncoder::DEFAULT_SPEED );

		$this->assertTrue( $result );
		$decoded = imagecreatefromavif( $dest );
		$this->assertNotFalse( $decoded );
		$alpha = ( imagecolorat( $decoded, 4, 4 ) >> 24 ) & 0x7F;
		$this->assertGreaterThan( 0, $alpha, 'A transparent pixel must not decode as opaque.' );
	}

	public function test_a_corrupt_file_returns_false_and_writes_nothing(): void {
		$source = $this->temp( '.jpg' );
		file_put_contents( $source, 'this is not an image' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
		$dest = $this->temp( '.avif' );
		wp_delete_file( $dest );

		$result = AvifEncoder::encode( $source, $dest, AvifEncoder::DEFAULT_QUALITY, AvifEncoder::DEFAULT_SPEED );

		$this->assertFalse( $result );
		$this->assertFileDoesNotExist( $dest );
	}
}
