<?php
namespace HyperPress\Media\NextGen;

defined( 'ABSPATH' ) || exit;

/**
 * Encodes a JPEG, PNG or WebP file as AVIF with GD.
 *
 * The EXIF Orientation of a JPEG is applied to the pixels, because the AVIF carries no EXIF and browsers would otherwise show it sideways. A JPEG is not encoded at all when `exif_read_data()` is missing. PNG transparency is kept.
 */
final class AvifEncoder {

	/**
	 * Default AVIF quality (0-100). Chosen by the site owner after comparing real gallery photos; 65 gives AVIF files about 59% the size of the JPEGs.
	 */
	public const DEFAULT_QUALITY = 65;

	/**
	 * Default encoder speed; -1 is GD's own default. Speed 4 is about five times slower for roughly 0.2% smaller files, so it is not used.
	 */
	public const DEFAULT_SPEED = -1;

	public static function available(): bool {
		return function_exists( 'imageavif' );
	}

	/**
	 * Writes $dest as AVIF. Returns false, leaving no file at $dest, for any other source type or on any failure.
	 *
	 * @param string $source  Path of a JPEG, PNG or WebP file.
	 * @param string $dest    Path to write.
	 * @param int    $quality 0-100.
	 * @param int    $speed   Encoder speed; -1 for GD's default.
	 */
	public static function encode( string $source, string $dest, int $quality, int $speed ): bool {
		if ( ! self::available() || ! is_file( $source ) || ! is_readable( $source ) ) {
			return false;
		}

		// GD warns on truncated or corrupt data; the false return is the signal.
		set_error_handler( static fn(): bool => true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_set_error_handler, WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- warnings from GD are expected.
		try {
			return self::run( $source, $dest, $quality, $speed );
		} catch ( \Throwable $e ) {
			self::discard( $dest );
			return false;
		} finally {
			restore_error_handler();
		}
	}

	private static function run( string $source, string $dest, int $quality, int $speed ): bool {
		$info = getimagesize( $source );
		if ( ! is_array( $info ) ) {
			return false;
		}

		if ( ! in_array( $info[2], array( IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP ), true ) ) {
			return false;
		}

		// Without exif support the orientation cannot be read, and a sideways AVIF next to a JPEG that displays upright is worse than none.
		if ( IMAGETYPE_JPEG === $info[2] && ! self::can_read_orientation() ) {
			return false;
		}

		// Read before decoding: a rotation or flip needs a second copy of the bitmap.
		$orientation = IMAGETYPE_JPEG === $info[2] ? self::orientation( $source ) : 1;
		if ( ! self::fits_in_memory( (int) $info[0], (int) $info[1], $orientation > 1, self::memory_limit(), memory_get_usage() ) ) {
			return false;
		}

		switch ( $info[2] ) {
			case IMAGETYPE_JPEG:
				$image = imagecreatefromjpeg( $source );
				break;
			case IMAGETYPE_PNG:
				$image = imagecreatefrompng( $source );
				break;
			case IMAGETYPE_WEBP:
				$image = imagecreatefromwebp( $source );
				break;
			default:
				return false;
		}
		if ( false === $image ) {
			return false;
		}

		if ( ! imageistruecolor( $image ) ) {
			imagepalettetotruecolor( $image );
		}
		if ( IMAGETYPE_JPEG === $info[2] ) {
			$image = self::orient( $image, $orientation );
		}
		imagealphablending( $image, false );
		imagesavealpha( $image, true );

		$written = imageavif( $image, $dest, max( 0, min( 100, $quality ) ), $speed );
		if ( ! $written || ! is_file( $dest ) || 0 === filesize( $dest ) ) {
			self::discard( $dest );
			return false;
		}

		return true;
	}

	/**
	 * Whether a JPEG's EXIF Orientation can be read.
	 *
	 * The filter `hyperpress_media_nextgen_avif_has_exif` (default: whether `exif_read_data()` exists) exists so a test can force false; a site should not need it.
	 */
	private static function can_read_orientation(): bool {
		return (bool) apply_filters( 'hyperpress_media_nextgen_avif_has_exif', function_exists( 'exif_read_data' ) ) && function_exists( 'exif_read_data' );
	}

	/**
	 * The EXIF Orientation (1-8) of a JPEG; 1 when there is none or it cannot be read.
	 *
	 * @param string $source Path of the JPEG.
	 */
	private static function orientation( string $source ): int {
		if ( ! function_exists( 'exif_read_data' ) ) {
			return 1;
		}
		$exif = exif_read_data( $source );
		if ( ! is_array( $exif ) || empty( $exif['Orientation'] ) ) {
			return 1;
		}
		$orientation = (int) $exif['Orientation'];

		return $orientation >= 1 && $orientation <= 8 ? $orientation : 1;
	}

	/**
	 * Turns the pixels the way the EXIF Orientation says, so they match what browsers display.
	 *
	 * @param \GdImage $image       Decoded JPEG.
	 * @param int      $orientation EXIF Orientation, 1-8.
	 */
	private static function orient( \GdImage $image, int $orientation ): \GdImage {
		switch ( $orientation ) {
			case 2:
				imageflip( $image, IMG_FLIP_HORIZONTAL );
				return $image;
			case 3:
				return self::rotate( $image, 180 );
			case 4:
				imageflip( $image, IMG_FLIP_VERTICAL );
				return $image;
			case 5:
				return self::flip( self::rotate( $image, -90 ) );
			case 6:
				return self::rotate( $image, -90 );
			case 7:
				return self::flip( self::rotate( $image, 90 ) );
			case 8:
				return self::rotate( $image, 90 );
			default:
				return $image;
		}
	}

	/**
	 * Parses a memory_limit value into bytes; null means no limit (-1 or 0).
	 *
	 * @param string $value A php.ini size such as "256M", "1G", "512K" or "-1".
	 */
	public static function parse_memory_limit( string $value ): ?int {
		$value = strtolower( trim( $value ) );
		if ( '' === $value ) {
			return null;
		}
		$number = (int) $value;
		switch ( substr( $value, -1 ) ) {
			case 'g':
				$number *= 1024;
				// Fall through.
			case 'm':
				$number *= 1024;
				// Fall through.
			case 'k':
				$number *= 1024;
		}

		return $number > 0 ? $number : null;
	}

	/**
	 * Whether decoding a bitmap of this size is expected to fit in the memory that is left.
	 *
	 * GD holds a true-color bitmap at about 5 bytes per pixel; a rotation or flip makes a second copy.
	 *
	 * @param int      $width   Pixels.
	 * @param int      $height  Pixels.
	 * @param bool     $copies  Whether a rotation or flip will be applied.
	 * @param int|null $limit   Memory limit in bytes, null for none.
	 * @param int      $used    Bytes already in use.
	 */
	public static function fits_in_memory( int $width, int $height, bool $copies, ?int $limit, int $used ): bool {
		if ( null === $limit ) {
			return true;
		}
		$needed = $width * $height * 5 * ( $copies ? 2 : 1 );

		return $used + $needed <= $limit;
	}

	private static function memory_limit(): ?int {
		return self::parse_memory_limit( (string) ini_get( 'memory_limit' ) );
	}

	private static function rotate( \GdImage $image, int $degrees ): \GdImage {
		$rotated = imagerotate( $image, $degrees, 0 );
		return false === $rotated ? $image : $rotated;
	}

	private static function flip( \GdImage $image ): \GdImage {
		imageflip( $image, IMG_FLIP_HORIZONTAL );
		return $image;
	}

	private static function discard( string $path ): void {
		if ( file_exists( $path ) ) {
			wp_delete_file( $path );
		}
	}
}
