<?php
namespace HyperPress\Media\NextGen;

defined( 'ABSPATH' ) || exit;

/**
 * Creates and removes the `<file>.avif` sidecar next to a NextGEN image file.
 *
 * A sidecar is fresh when it exists and has the same modification time as its source, so replacing or editing the source makes it stale without any bookkeeping.
 *
 * Filters:
 * - `hyperpress_media_nextgen_avif_quality` (int, default AvifEncoder::DEFAULT_QUALITY).
 * - `hyperpress_media_nextgen_avif_speed` (int, default AvifEncoder::DEFAULT_SPEED).
 * - `hyperpress_media_nextgen_avif_encoder` (callable|null, default null): an encoder taking the parameters of AvifEncoder::encode(). Null means AvifEncoder::encode().
 */
final class AvifSidecars {

	public const STATUS_CREATED = 'created';
	public const STATUS_FRESH   = 'fresh';
	public const STATUS_SKIPPED = 'skipped';
	/** The AVIF was not smaller than the source and was discarded. */
	public const STATUS_LARGER = 'larger';
	public const STATUS_FAILED = 'failed';

	private const EXTENSIONS = array( 'jpg', 'jpeg', 'png', 'webp' );

	public static function path( string $source ): string {
		return $source . '.avif';
	}

	public static function is_fresh( string $source ): bool {
		$sidecar = self::path( $source );
		clearstatcache();
		if ( ! is_file( $source ) || ! is_file( $sidecar ) ) {
			return false;
		}

		$source_time  = filemtime( $source );
		$sidecar_time = filemtime( $sidecar );

		return false !== $source_time && $source_time === $sidecar_time;
	}

	/**
	 * Creates (or, with $force, replaces) the sidecar of $source.
	 *
	 * @param string        $source  Path of a JPEG, PNG or WebP file.
	 * @param callable|null $encoder Takes ( $source, $dest, $quality, $speed ) and returns bool; null uses the filter, then AvifEncoder::encode().
	 * @param bool          $force   Encode again even when the sidecar is fresh.
	 * @return string One of the STATUS_* constants.
	 */
	public static function convert( string $source, ?callable $encoder = null, bool $force = false ): string {
		clearstatcache();
		if ( ! self::is_supported( $source ) || ! is_file( $source ) || ! is_readable( $source ) ) {
			return self::STATUS_SKIPPED;
		}
		$size  = filesize( $source );
		$mtime = filemtime( $source );
		if ( ! $size || false === $mtime ) {
			return self::STATUS_SKIPPED;
		}
		if ( ! $force && self::is_fresh( $source ) ) {
			return self::STATUS_FRESH;
		}

		$sidecar = self::path( $source );
		$temp    = $sidecar . '.tmp-' . bin2hex( random_bytes( 4 ) );

		try {
			if ( null === $encoder ) {
				/**
				 * Filters the encoder used for NextGEN AVIF sidecars.
				 *
				 * @param callable|null $encoder Default null, meaning AvifEncoder::encode().
				 */
				$filtered = apply_filters( 'hyperpress_media_nextgen_avif_encoder', null );
				$encoder  = is_callable( $filtered ) ? $filtered : array( AvifEncoder::class, 'encode' );
			}

			/**
			 * Filters the AVIF quality (0-100) of NextGEN sidecars.
			 *
			 * @param int $quality Default AvifEncoder::DEFAULT_QUALITY.
			 */
			$quality = (int) apply_filters( 'hyperpress_media_nextgen_avif_quality', AvifEncoder::DEFAULT_QUALITY );
			/**
			 * Filters the AVIF encoder speed of NextGEN sidecars.
			 *
			 * @param int $speed Default AvifEncoder::DEFAULT_SPEED.
			 */
			$speed = (int) apply_filters( 'hyperpress_media_nextgen_avif_speed', AvifEncoder::DEFAULT_SPEED );

			$encoded = (bool) $encoder( $source, $temp, $quality, $speed );
			clearstatcache();
			if ( ! $encoded || ! is_file( $temp ) || 0 === filesize( $temp ) ) {
				self::discard( $temp );
				return self::STATUS_FAILED;
			}

			// A source replaced while it was encoded would get a falsely fresh sidecar of the old pixels.
			if ( ! is_file( $source ) || filemtime( $source ) !== $mtime || filesize( $source ) !== $size ) {
				self::discard( $temp );
				return self::STATUS_FAILED;
			}

			if ( filesize( $temp ) >= $size ) {
				self::discard( $temp );
				if ( $force ) {
					// The old sidecar was built with other settings; a larger result must not be served.
					self::remove( $source );
				}
				return self::STATUS_LARGER;
			}

			// Mtime, mode and owner go on the temp file, so the sidecar is fresh the moment it appears.
			$mode = fileperms( $source );
			if ( false !== $mode ) {
				chmod( $temp, $mode & 0777 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- the sidecar takes the mode of its source.
			}
			$owner = fileowner( $source );
			if ( false !== $owner ) {
				@chown( $temp, $owner ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chown -- failure is expected when not root.
			}
			if ( ! touch( $temp, $mtime ) || ! rename( $temp, $sidecar ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch, WordPress.WP.AlternativeFunctions.rename_rename -- the mtime is the freshness marker; the rename replaces atomically.
				self::discard( $temp );
				return self::STATUS_FAILED;
			}

			return self::STATUS_CREATED;
		} catch ( \Throwable $e ) {
			self::discard( $temp );
			return self::STATUS_FAILED;
		}
	}

	/**
	 * Deletes the sidecar of $source if present. True when none remains.
	 *
	 * @param string $source Path of the source image.
	 */
	public static function remove( string $source ): bool {
		$sidecar = self::path( $source );
		if ( file_exists( $sidecar ) ) {
			wp_delete_file( $sidecar );
		}
		clearstatcache();

		return ! file_exists( $sidecar );
	}

	private static function is_supported( string $source ): bool {
		return in_array( strtolower( pathinfo( $source, PATHINFO_EXTENSION ) ), self::EXTENSIONS, true );
	}

	private static function discard( string $path ): void {
		if ( file_exists( $path ) ) {
			wp_delete_file( $path );
		}
	}
}
