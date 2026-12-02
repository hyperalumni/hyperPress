<?php
namespace HyperPress\Media\NextGen;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the AVIF sidecars of NextGEN images in step with NextGEN's own add, recover and delete actions.
 *
 * - `ngg_added_new_image( $image )` fires after the thumbnail was generated; the original and the thumbnail get a sidecar.
 * - `ngg_recovered_image( $image )` fires after the original was restored from backup; both sidecars are encoded again.
 * - `ngg_delete_picture( $image_id, $image )` fires before the row and the files are deleted; both sidecars are removed.
 *
 * Rotate, flip, watermark and thumbnail edits have no action: the freshness rule (see AvifSidecars::is_fresh()) hides a stale sidecar until the next backfill.
 */
final class AutoConvert {

	public static function register(): void {
		add_action( 'ngg_added_new_image', array( self::class, 'on_added' ) );
		add_action( 'ngg_recovered_image', array( self::class, 'on_recovered' ) );
		add_action( 'ngg_delete_picture', array( self::class, 'on_deleted' ), 10, 2 );
	}

	/**
	 * Creates the sidecars of a newly added image.
	 *
	 * @param mixed $image The NextGEN image (object or array with `galleryid` and `filename`).
	 */
	public static function on_added( $image ): void {
		self::convert( $image, false );
	}

	/**
	 * Encodes the sidecars of a recovered image again.
	 *
	 * @param mixed $image The NextGEN image (object or array with `galleryid` and `filename`).
	 */
	public static function on_recovered( $image ): void {
		self::convert( $image, true );
	}

	/**
	 * Removes the sidecars of an image about to be deleted.
	 *
	 * @param mixed $image_id The image id (unused; the files come from $image).
	 * @param mixed $image    The NextGEN image, or null.
	 */
	public static function on_deleted( $image_id, $image = null ): void {
		unset( $image_id );
		try {
			// Both thumbnail prefixes: a changed NextGEN setting can leave a thumbnail with the other one.
			foreach ( self::files( $image, true ) as $file ) {
				AvifSidecars::remove( $file );
			}
		} catch ( \Throwable $e ) {
			self::log( $e );
		}
		SidecarLookup::reset();
	}

	/**
	 * Converts the original and the thumbnail of an image.
	 *
	 * @param mixed $image The NextGEN image.
	 * @param bool  $force Encode again even when the sidecar is fresh.
	 */
	private static function convert( $image, bool $force ): void {
		try {
			foreach ( self::files( $image ) as $file ) {
				// A missing thumbnail is skipped by convert(); the next backfill picks it up.
				AvifSidecars::convert( $file, null, $force );
			}
		} catch ( \Throwable $e ) {
			self::log( $e );
		}
		SidecarLookup::reset();
	}

	/**
	 * The original and thumbnail paths of an image, or an empty list.
	 *
	 * @param mixed $image      The NextGEN image.
	 * @param bool  $all_thumbs Include both thumbnail prefixes instead of the one in use.
	 * @return list<string>
	 */
	private static function files( $image, bool $all_thumbs = false ): array {
		$gallery_id = self::field( $image, 'galleryid' );
		$filename   = self::field( $image, 'filename' );
		if ( ! is_numeric( $gallery_id ) || ! is_string( $filename ) ) {
			return array();
		}

		if ( $all_thumbs ) {
			$files = ImageFiles::for_image( (int) $gallery_id, $filename );

			return array() === $files ? array() : array_merge( array( $files['original'] ), ImageFiles::thumb_candidates( (int) $gallery_id, $filename ) );
		}

		return array_values( ImageFiles::for_image( (int) $gallery_id, $filename ) );
	}

	/**
	 * Reads a field of an object or array image.
	 *
	 * @param mixed  $image Object or array.
	 * @param string $name  Field name.
	 * @return mixed
	 */
	private static function field( $image, string $name ) {
		if ( is_object( $image ) ) {
			return $image->{$name} ?? null;
		}
		if ( is_array( $image ) ) {
			return $image[ $name ] ?? null;
		}

		return null;
	}

	private static function log( \Throwable $e ): void {
		if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			error_log( 'hyperpress-media AVIF auto-convert: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}
}
