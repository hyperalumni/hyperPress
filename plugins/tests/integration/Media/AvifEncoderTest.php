<?php
namespace HyperPress\Tests\Integration\Media;

use HyperPress\Media\NextGen\AvifEncoder;
use WP_UnitTestCase;

final class AvifEncoderTest extends WP_UnitTestCase {

	/** @var string[] */
	private array $temp_files = array();

	private string $memory_limit = '';

	public function set_up(): void {
		parent::set_up();
		$this->memory_limit = (string) ini_get( 'memory_limit' );
		if ( ! AvifEncoder::available() ) {
			$this->markTestSkipped( 'GD has no imageavif() here.' );
		}
	}

	public function tear_down(): void {
		remove_all_filters( 'hyperpress_media_nextgen_avif_has_exif' );
		foreach ( $this->temp_files as $file ) {
			if ( file_exists( $file ) ) {
				wp_delete_file( $file );
			}
		}
		$this->temp_files = array();
		ini_set( 'memory_limit', $this->memory_limit ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Blacklisted -- restores the limit a test lowered.
		parent::tear_down();
	}

	private function temp( string $suffix ): string {
		$base               = wp_tempnam( 'avif-encoder' );
		$path               = $base . $suffix;
		$this->temp_files[] = $base;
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

	public function test_a_jpeg_is_not_encoded_without_exif_support_but_a_png_and_a_webp_are(): void {
		add_filter( 'hyperpress_media_nextgen_avif_has_exif', '__return_false' );
		$image = imagecreatetruecolor( 16, 8 );
		imagefill( $image, 0, 0, (int) imagecolorallocate( $image, 200, 30, 30 ) );

		$jpeg = $this->temp( '.jpg' );
		imagejpeg( $image, $jpeg );
		$jpeg_dest = $this->temp( '.avif' );
		$this->assertFalse( AvifEncoder::encode( $jpeg, $jpeg_dest, AvifEncoder::DEFAULT_QUALITY, AvifEncoder::DEFAULT_SPEED ) );
		$this->assertFileDoesNotExist( $jpeg_dest );

		$png = $this->temp( '.png' );
		imagepng( $image, $png );
		$png_dest = $this->temp( '.avif' );
		$this->assertTrue( AvifEncoder::encode( $png, $png_dest, AvifEncoder::DEFAULT_QUALITY, AvifEncoder::DEFAULT_SPEED ) );

		$webp = $this->temp( '.webp' );
		imagewebp( $image, $webp );
		$webp_dest = $this->temp( '.avif' );
		$this->assertTrue( AvifEncoder::encode( $webp, $webp_dest, AvifEncoder::DEFAULT_QUALITY, AvifEncoder::DEFAULT_SPEED ) );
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

	/**
	 * Splices an EXIF APP1 segment carrying the Orientation into a JPEG.
	 */
	private function with_orientation( string $jpeg, int $orientation ): string {
		$tiff    = "MM\0*\0\0\0\x08" . "\x00\x01" . "\x01\x12\x00\x03\x00\x00\x00\x01" . pack( 'n', $orientation ) . "\x00\x00" . "\x00\x00\x00\x00";
		$payload = "Exif\0\0" . $tiff;
		return substr( $jpeg, 0, 2 ) . "\xFF\xE1" . pack( 'n', strlen( $payload ) + 2 ) . $payload . substr( $jpeg, 2 );
	}

	/** A 16x8 JPEG with solid quadrants: a (top left), b (top right), c (bottom left), d (bottom right). */
	private function quadrant_jpeg(): string {
		$image = imagecreatetruecolor( 16, 8 );
		imagefilledrectangle( $image, 0, 0, 7, 3, (int) imagecolorallocate( $image, 220, 30, 30 ) );
		imagefilledrectangle( $image, 8, 0, 15, 3, (int) imagecolorallocate( $image, 30, 200, 30 ) );
		imagefilledrectangle( $image, 0, 4, 7, 7, (int) imagecolorallocate( $image, 30, 30, 220 ) );
		imagefilledrectangle( $image, 8, 4, 15, 7, (int) imagecolorallocate( $image, 230, 230, 30 ) );
		ob_start();
		imagejpeg( $image, null, 95 );
		return (string) ob_get_clean();
	}

	/** The quadrant letter (a-d) nearest in color to the pixel. */
	private function nearest( int $rgb ): string {
		$palette = array(
			'a' => array( 220, 30, 30 ),
			'b' => array( 30, 200, 30 ),
			'c' => array( 30, 30, 220 ),
			'd' => array( 230, 230, 30 ),
		);
		$pixel   = array( ( $rgb >> 16 ) & 0xFF, ( $rgb >> 8 ) & 0xFF, $rgb & 0xFF );
		$best    = 'a';
		$closest = PHP_INT_MAX;
		foreach ( $palette as $letter => $color ) {
			$distance = ( $pixel[0] - $color[0] ) ** 2 + ( $pixel[1] - $color[1] ) ** 2 + ( $pixel[2] - $color[2] ) ** 2;
			if ( $distance < $closest ) {
				$closest = $distance;
				$best    = $letter;
			}
		}
		return $best;
	}

	/**
	 * Quadrants shown top left, top right, bottom left, bottom right, and the output size, per EXIF Orientation.
	 *
	 * @return array<string, array{0: int, 1: string, 2: int, 3: int}>
	 */
	public static function orientations(): array {
		return array(
			'1 normal'                 => array( 1, 'abcd', 16, 8 ),
			'2 mirrored horizontally'  => array( 2, 'badc', 16, 8 ),
			'3 rotated 180'            => array( 3, 'dcba', 16, 8 ),
			'4 mirrored vertically'    => array( 4, 'cdab', 16, 8 ),
			'5 transposed'             => array( 5, 'acbd', 8, 16 ),
			'6 rotated 90 clockwise'   => array( 6, 'cadb', 8, 16 ),
			'7 transversed'            => array( 7, 'dbca', 8, 16 ),
			'8 rotated 90 counter-cw'  => array( 8, 'bdac', 8, 16 ),
		);
	}

	/**
	 * @dataProvider orientations
	 */
	public function test_every_exif_orientation_puts_the_quadrants_where_browsers_show_them( int $orientation, string $expected, int $width, int $height ): void {
		if ( ! function_exists( 'exif_read_data' ) ) {
			$this->markTestSkipped( 'The exif extension is not loaded.' );
		}
		$source = $this->temp( '.jpg' );
		file_put_contents( $source, $this->with_orientation( $this->quadrant_jpeg(), $orientation ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
		$dest = $this->temp( '.avif' );

		$result = AvifEncoder::encode( $source, $dest, 90, AvifEncoder::DEFAULT_SPEED );

		$this->assertTrue( $result );
		$decoded = imagecreatefromavif( $dest );
		$this->assertNotFalse( $decoded );
		$this->assertSame( $width, imagesx( $decoded ) );
		$this->assertSame( $height, imagesy( $decoded ) );
		$actual = '';
		foreach ( array( array( 1, 1 ), array( 3, 1 ), array( 1, 3 ), array( 3, 3 ) ) as $quarter ) {
			$actual .= $this->nearest( imagecolorat( $decoded, (int) ( $quarter[0] * $width / 4 ), (int) ( $quarter[1] * $height / 4 ) ) );
		}
		$this->assertSame( $expected, $actual );
	}

	public function test_a_source_too_big_for_the_memory_limit_returns_false_before_decoding(): void {
		$source = $this->temp( '.jpg' );
		// A 4x2 JPEG whose SOF0 header says 20000x20000: tiny file, enormous bitmap.
		$jpeg = $this->quadrant_jpeg();
		$sof  = strpos( $jpeg, "\xFF\xC0" );
		$this->assertNotFalse( $sof );
		$jpeg = substr( $jpeg, 0, $sof + 5 ) . pack( 'nn', 20000, 20000 ) . substr( $jpeg, $sof + 9 );
		file_put_contents( $source, $jpeg ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
		$dest = $this->temp( '.avif' );
		$this->assertSame( array( 20000, 20000 ), array_slice( (array) getimagesize( $source ), 0, 2 ) );
		ini_set( 'memory_limit', '256M' ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Blacklisted -- the test needs a limit the bitmap cannot fit in.

		$result = AvifEncoder::encode( $source, $dest, AvifEncoder::DEFAULT_QUALITY, AvifEncoder::DEFAULT_SPEED );

		$this->assertFalse( $result );
		$this->assertFileDoesNotExist( $dest );
	}

	public function test_parse_memory_limit_reads_php_ini_sizes(): void {
		$this->assertSame( 134217728, AvifEncoder::parse_memory_limit( '128M' ) );
		$this->assertSame( 134217728, AvifEncoder::parse_memory_limit( ' 128m ' ) );
		$this->assertSame( 1073741824, AvifEncoder::parse_memory_limit( '1G' ) );
		$this->assertSame( 524288, AvifEncoder::parse_memory_limit( '512K' ) );
		$this->assertSame( 1048576, AvifEncoder::parse_memory_limit( '1048576' ) );
		$this->assertNull( AvifEncoder::parse_memory_limit( '-1' ) );
		$this->assertNull( AvifEncoder::parse_memory_limit( '0' ) );
		$this->assertNull( AvifEncoder::parse_memory_limit( '' ) );
	}

	public function test_fits_in_memory_counts_five_bytes_a_pixel_twice_when_copying_plus_current_use(): void {
		// 1,000,000 pixels: 5,000,000 bytes, 10,000,000 with a second copy.
		$this->assertTrue( AvifEncoder::fits_in_memory( 1000, 1000, false, 6000000, 0 ) );
		$this->assertFalse( AvifEncoder::fits_in_memory( 1000, 1000, true, 6000000, 0 ) );
		$this->assertTrue( AvifEncoder::fits_in_memory( 1000, 1000, true, 10000000, 0 ) );
		$this->assertFalse( AvifEncoder::fits_in_memory( 1000, 1000, false, 6000000, 2000000 ) );
		$this->assertTrue( AvifEncoder::fits_in_memory( 20000, 20000, true, null, PHP_INT_MAX >> 1 ) );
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
