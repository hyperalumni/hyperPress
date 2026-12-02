<?php
namespace HyperPress\Media\NextGen;

defined( 'ABSPATH' ) || exit;

/**
 * Encodes a JPEG, PNG or WebP file as AVIF with GD.
 *
 * The EXIF Orientation of a JPEG is applied to the pixels, because the AVIF carries no EXIF and browsers would otherwise show it sideways. PNG transparency is kept.
 */
final class AvifEncoder {

	/**
	 * Default AVIF quality (0-100). Provisional until tuned on real photos.
	 */
	public const DEFAULT_QUALITY = 65;

	/**
	 * Default encoder speed; -1 is GD's own default. Provisional until tuned on real photos.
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
			$image = self::orient( $image, $source );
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
	 * Turns the pixels the way the EXIF Orientation says, so they match what browsers display.
	 *
	 * @param \GdImage $image  Decoded JPEG.
	 * @param string   $source Path of the JPEG.
	 */
	private static function orient( \GdImage $image, string $source ): \GdImage {
		if ( ! function_exists( 'exif_read_data' ) ) {
			return $image;
		}
		$exif = exif_read_data( $source );
		if ( ! is_array( $exif ) || empty( $exif['Orientation'] ) ) {
			return $image;
		}

		switch ( (int) $exif['Orientation'] ) {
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
