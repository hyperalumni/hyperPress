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
 * NextGEN fires `ngg_added_new_image` once per file inside the loops that import many files in one request (ZIP and folder imports, `copy_images()`, the legacy `nggAdmin::add_Images()`), so the work done in a request is bounded: at most ten images (filter `hyperpress_media_nextgen_avif_request_limit`) and no more once 40% of `max_execution_time` has passed (filter `hyperpress_media_nextgen_avif_time_budget`, seconds, 0 or less for no time guard). Images beyond that are skipped quietly and the backfill converts them. Deleting is never budgeted.
 *
 * The legacy `add_Images()` passes an array (`id`, `filename`, `galleryID`) instead of an object, and creates thumbnails later, so only the original is converted then.
 *
 * Rotate, flip, watermark and thumbnail edits have no action: the freshness rule (see AvifSidecars::is_fresh()) hides a stale sidecar until the next backfill.
 */
final class AutoConvert {

	private const DEFAULT_REQUEST_LIMIT = 10;

	/**
	 * Share of `max_execution_time` the conversion may use.
	 */
	private const TIME_SHARE = 0.4;

	/**
	 * Images this request handled so far.
	 *
	 * @var int
	 */
	private static int $handled = 0;

	/**
	 * Time of the first call, the fallback when the server gives no request start.
	 *
	 * @var float|null
	 */
	private static ?float $first_call = null;

	private static bool $cut_logged = false;

	/**
	 * Starts a new request budget (for tests).
	 */
	public static function reset_budget(): void {
		self::$handled    = 0;
		self::$first_call = null;
		self::$cut_logged = false;
	}

	public static function register(): void {
		add_action( 'ngg_added_new_image', array( self::class, 'on_added' ) );
		add_action( 'ngg_recovered_image', array( self::class, 'on_recovered' ) );
		add_action( 'ngg_delete_picture', array( self::class, 'on_deleted' ), 10, 2 );
	}

	/**
	 * Creates the sidecars of a newly added image.
	 *
	 * @param mixed $image The NextGEN image (object with `galleryid` and `filename`, or the legacy array with `galleryID` and `filename`).
	 */
	public static function on_added( $image ): void {
		self::convert( $image, false );
	}

	/**
	 * Encodes the sidecars of a recovered image again.
	 *
	 * @param mixed $image The NextGEN image (object with `galleryid` and `filename`, or the legacy array with `galleryID` and `filename`).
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
			$files = self::files( $image );
			if ( array() === $files || ! self::within_budget() ) {
				return;
			}
			++self::$handled;
			foreach ( $files as $file ) {
				// A missing thumbnail is skipped by convert(); the next backfill picks it up.
				AvifSidecars::convert( $file, null, $force );
			}
		} catch ( \Throwable $e ) {
			self::log( $e );
		}
		SidecarLookup::reset();
	}

	/**
	 * Whether this request may still convert an image: under the image cap and inside the time budget.
	 */
	private static function within_budget(): bool {
		$now = microtime( true );
		if ( null === self::$first_call ) {
			self::$first_call = $now;
		}

		/**
		 * Filters how many images one request converts on upload, import or recovery; 0 or less means no cap.
		 *
		 * @param int $limit Default 10.
		 */
		$limit = (int) apply_filters( 'hyperpress_media_nextgen_avif_request_limit', self::DEFAULT_REQUEST_LIMIT );
		if ( $limit > 0 && self::$handled >= $limit ) {
			self::cut_short();
			return false;
		}

		$max = (float) ini_get( 'max_execution_time' );

		/**
		 * Filters the seconds since the request started after which no more images are converted; 0 or less means no time guard.
		 *
		 * @param float $seconds Default 40% of max_execution_time, or 0 when that is unlimited.
		 */
		$budget = (float) apply_filters( 'hyperpress_media_nextgen_avif_time_budget', $max > 0 ? $max * self::TIME_SHARE : 0.0 );
		if ( $budget > 0 ) {
			$start = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : self::$first_call; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- a number from the server, only compared.
			if ( $now - $start > $budget ) {
				self::cut_short();
				return false;
			}
		}

		return true;
	}

	/**
	 * Logs once per request that conversion stopped early.
	 */
	private static function cut_short(): void {
		if ( self::$cut_logged ) {
			return;
		}
		self::$cut_logged = true;
		if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			error_log( 'hyperpress-media AVIF auto-convert: stopped for this request (image or time budget used up); run `wp hyperpress-media nextgen-avif` to convert the rest.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}

	/**
	 * The original and thumbnail paths of an image, or an empty list.
	 *
	 * @param mixed $image      The NextGEN image.
	 * @param bool  $all_thumbs Include both thumbnail prefixes instead of the one in use.
	 * @return list<string>
	 */
	private static function files( $image, bool $all_thumbs = false ): array {
		// Objects carry `galleryid`; the legacy add_Images() array carries `galleryID`.
		$gallery_id = self::field( $image, 'galleryid' ) ?? self::field( $image, 'galleryID' );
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
