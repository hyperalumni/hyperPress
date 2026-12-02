<?php
namespace HyperPress\Media\NextGen;

defined( 'ABSPATH' ) || exit;

/**
 * Answers the filter `hyperpress_nextgen_avif_url` (`$avif_url`, `$url`; both may be any type, the answer is a string): given a gallery image URL, return the URL of its AVIF sidecar, or an empty string.
 *
 * A theme applies `apply_filters( 'hyperpress_nextgen_avif_url', '', $url )` and offers an AVIF source only when the answer is not empty. A sidecar counts only when it is fresh (see AvifSidecars::is_fresh()), so a stale or missing file is never offered.
 *
 * The URL is mapped to a file through `content_url()` and `WP_CONTENT_DIR` ignoring the scheme. Anything that does not resolve to a regular jpg, jpeg, png or webp file whose real path is inside `WP_CONTENT_DIR` (traversal, symlinks out) answers an empty string. The answer ends in `?ver=<source mtime>` (the original's query string is dropped), so a re-encoded sidecar has a new URL and no cache keeps serving the old one. Results are memoized per request.
 */
final class SidecarLookup {

	private const EXTENSIONS = array( 'jpg', 'jpeg', 'png', 'webp' );

	/**
	 * Per-request answers by input URL.
	 *
	 * @var array<string,string> Sidecar URL, or an empty string.
	 */
	private static array $memo = array();

	public static function register(): void {
		add_filter( 'hyperpress_nextgen_avif_url', array( self::class, 'filter' ), 10, 2 );
	}

	/**
	 * Clears the per-request memo (for tests).
	 */
	public static function reset(): void {
		self::$memo = array();
	}

	/**
	 * The filter callback. Total: other callbacks in the chain may hand over null or an array.
	 *
	 * @param mixed $avif_url The answer so far; a non-empty string is kept.
	 * @param mixed $url      The image URL; anything but a string answers an empty string.
	 */
	public static function filter( $avif_url, $url ): string {
		if ( is_string( $avif_url ) && '' !== $avif_url ) {
			return $avif_url;
		}
		if ( ! is_string( $url ) ) {
			return '';
		}
		return self::url_for( $url );
	}

	/**
	 * The URL of the fresh AVIF sidecar of the image at $url, or an empty string.
	 *
	 * @param string $url Image URL.
	 */
	public static function url_for( string $url ): string {
		if ( ! isset( self::$memo[ $url ] ) ) {
			self::$memo[ $url ] = self::lookup( $url );
		}
		return self::$memo[ $url ];
	}

	private static function lookup( string $url ): string {
		$parts = wp_parse_url( $url );
		$base  = wp_parse_url( content_url() );
		if ( ! is_array( $parts ) || ! is_array( $base ) || empty( $parts['host'] ) || empty( $parts['path'] ) || empty( $base['host'] ) || empty( $base['path'] ) ) {
			return '';
		}
		if ( strtolower( $parts['host'] ) !== strtolower( $base['host'] ) ) {
			return '';
		}
		if ( isset( $parts['port'], $base['port'] ) && $parts['port'] !== $base['port'] ) {
			return '';
		}

		$prefix = rtrim( $base['path'], '/' ) . '/';
		if ( ! str_starts_with( $parts['path'], $prefix ) ) {
			return '';
		}
		$relative = rawurldecode( substr( $parts['path'], strlen( $prefix ) ) );
		if ( '' === $relative || str_contains( $relative, "\0" ) ) {
			return '';
		}
		if ( ! in_array( strtolower( pathinfo( $relative, PATHINFO_EXTENSION ) ), self::EXTENSIONS, true ) ) {
			return '';
		}

		$file = WP_CONTENT_DIR . '/' . $relative;
		if ( ! is_file( $file ) ) {
			return '';
		}
		$real = realpath( $file );
		$root = realpath( WP_CONTENT_DIR );
		if ( false === $real || false === $root || ! str_starts_with( $real, $root . DIRECTORY_SEPARATOR ) ) {
			return '';
		}
		// The served URL belongs to the unresolved path, so the sidecar must be fresh beside it as well as beside the real file (a source that is itself a symlink).
		if ( ! AvifSidecars::is_fresh( $real ) || ! AvifSidecars::is_fresh( $file ) ) {
			return '';
		}

		// The sidecar is a different file: keep scheme, host and path of the original, drop its query string and
		// add the source mtime (equal to the fresh sidecar's) as the version, so a re-encoded sidecar gets a new URL.
		$mtime = filemtime( $file );
		if ( false === $mtime ) {
			return '';
		}
		$scheme = isset( $parts['scheme'] ) ? $parts['scheme'] . '://' : '//';
		$port   = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
		return $scheme . $parts['host'] . $port . $parts['path'] . '.avif?ver=' . $mtime;
	}
}
