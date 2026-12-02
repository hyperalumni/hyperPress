<?php
namespace HyperPress\Media\NextGen;

defined( 'ABSPATH' ) || exit;

/**
 * Creates (and prunes) the AVIF sidecars of every NextGEN gallery that already exists.
 *
 * For each gallery, in ascending id order, it handles: the file of every `ngg_pictures` row (ascending `pid`), then, once all the gallery's images were handled, every JPEG/PNG/WebP file in `thumbs/` and `cache/` (generated sizes such as album previews have no creation hook). Folders are read without recursion and a missing folder is skipped quietly.
 *
 * The run is resumable because fresh sidecars are skipped. The `limit` option counts the images that needed work (created, larger or failed): fresh images do not use it up, so repeating the same command keeps moving forward. Failed images count toward the limit too, so an image that keeps failing uses up part of every limited run. A run cut by the limit skips that gallery's `thumbs/` and `cache/` files and stops, so later galleries get no conversion and no prune (the gallery that was cut still gets its prune).
 *
 * Options: `gallery` (id or slug), `limit` (int), `dry_run` (writes and deletes nothing, never encodes: a source with no fresh sidecar counts as created), `prune`, `force` (encode again even when fresh).
 *
 * Prune deletes `<name>.{jpg|jpeg|png|webp}.avif` files (extension in any case) in a gallery's folder, `thumbs/` and `cache/` whose source file no longer exists. Other `.avif` files are never touched, and a stale sidecar whose source still exists is kept.
 */
final class Backfill {

	private const KEYS            = array( 'created', 'fresh', 'skipped', 'larger', 'failed', 'pruned' );
	private const SOURCE_PATTERN  = '/\.(jpe?g|png|webp)$/i';
	private const SIDECAR_PATTERN = '/\.(jpe?g|png|webp)\.avif$/i';

	/**
	 * True when running as root without permission, which would leave root-owned sidecars the web server cannot replace.
	 *
	 * @param bool     $allow_root Whether the caller passed --allow-root.
	 * @param int|null $euid       Effective user id; null reads it from the system.
	 */
	public static function refuses_root( bool $allow_root, ?int $euid = null ): bool {
		if ( null === $euid && function_exists( 'posix_geteuid' ) ) {
			$euid = posix_geteuid();
		}

		return 0 === $euid && ! $allow_root;
	}

	/**
	 * Runs the backfill.
	 *
	 * @param array<string,mixed> $options  See the class description.
	 * @param callable|null       $progress Called with one short line per gallery.
	 * @return array<string,int> Counts keyed created, fresh, skipped, larger, failed and pruned.
	 */
	public static function run( array $options = array(), ?callable $progress = null ): array {
		$counts = array_fill_keys( self::KEYS, 0 );
		$limit  = max( 0, (int) ( $options['limit'] ?? 0 ) );
		$dry    = ! empty( $options['dry_run'] );
		$prune  = ! empty( $options['prune'] );
		$force  = ! empty( $options['force'] );
		$worked = 0;

		foreach ( self::galleries( $options['gallery'] ?? null ) as $gallery ) {
			$gid = (int) $gallery->gid;
			$dir = ImageFiles::gallery_dir( $gid );
			if ( null === $dir ) {
				continue;
			}
			if ( null !== $progress ) {
				$progress( sprintf( 'Gallery %d (%s)', $gid, (string) $gallery->slug ) );
			}

			$complete = true;
			foreach ( self::filenames( $gid ) as $filename ) {
				$files = ImageFiles::for_image( $gid, $filename );
				if ( ! isset( $files['original'] ) ) {
					++$counts['skipped'];
					continue;
				}
				$original   = $files['original'];
				$needs_work = is_file( $original ) && ( $force || ! AvifSidecars::is_fresh( $original ) );
				if ( $needs_work && $limit > 0 && $worked >= $limit ) {
					$complete = false;
					break;
				}
				$status = self::handle( $original, $dry, $force );
				++$counts[ $status ];
				if ( in_array( $status, array( AvifSidecars::STATUS_CREATED, AvifSidecars::STATUS_LARGER, AvifSidecars::STATUS_FAILED ), true ) ) {
					++$worked;
				}
			}

			if ( $complete ) {
				foreach ( array( 'thumbs', 'cache' ) as $sub ) {
					foreach ( self::source_files( $dir . '/' . $sub ) as $path ) {
						++$counts[ self::handle( $path, $dry, $force ) ];
					}
				}
			}

			if ( $prune ) {
				foreach ( array( $dir, $dir . '/thumbs', $dir . '/cache' ) as $folder ) {
					$counts['pruned'] += self::prune_folder( $folder, $dry );
				}
			}

			if ( ! $complete ) {
				break;
			}
		}

		SidecarLookup::reset();

		return $counts;
	}

	/**
	 * Converts one file, or only reports what would happen in a dry run.
	 *
	 * @param string $path  Source file.
	 * @param bool   $dry   Report only.
	 * @param bool   $force Encode again even when fresh.
	 * @return string One of the AvifSidecars::STATUS_* constants.
	 */
	private static function handle( string $path, bool $dry, bool $force ): string {
		if ( ! $dry ) {
			return AvifSidecars::convert( $path, null, $force );
		}
		if ( 1 !== preg_match( self::SOURCE_PATTERN, $path ) || ! is_file( $path ) ) {
			return AvifSidecars::STATUS_SKIPPED;
		}

		return ! $force && AvifSidecars::is_fresh( $path ) ? AvifSidecars::STATUS_FRESH : AvifSidecars::STATUS_CREATED;
	}

	/**
	 * Reads the galleries to process, in ascending id order.
	 *
	 * @param mixed $selector Gallery id or slug, or null for every gallery.
	 * @return list<object{gid:string,slug:string}>
	 */
	private static function galleries( $selector ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'ngg_gallery';
		if ( null === $selector || '' === $selector ) {
			$rows = $wpdb->get_results( "SELECT gid, slug FROM {$table} ORDER BY gid ASC" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		} elseif ( is_numeric( $selector ) ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT gid, slug FROM {$table} WHERE gid = %d", (int) $selector ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT gid, slug FROM {$table} WHERE slug = %s ORDER BY gid ASC", (string) $selector ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		return is_array( $rows ) ? array_values( $rows ) : array();
	}

	/**
	 * Reads the file names of a gallery's images.
	 *
	 * @param int $gid Gallery id.
	 * @return list<string> File names in ascending pid order.
	 */
	private static function filenames( int $gid ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'ngg_pictures';
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT filename FROM {$table} WHERE galleryid = %d ORDER BY pid ASC", $gid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return is_array( $names ) ? array_map( 'strval', $names ) : array();
	}

	/**
	 * Lists the regular files directly inside a folder.
	 *
	 * @param string $dir Folder path.
	 * @return list<string> File names (none when the folder is missing).
	 */
	private static function file_names( string $dir ): array {
		if ( ! is_dir( $dir ) ) {
			return array();
		}
		$entries = scandir( $dir );
		if ( false === $entries ) {
			return array();
		}

		return array_values(
			array_filter(
				$entries,
				static fn( string $name ): bool => is_file( $dir . '/' . $name )
			)
		);
	}

	/**
	 * Lists the JPEG, PNG and WebP files directly inside a folder.
	 *
	 * @param string $dir Folder path.
	 * @return list<string> Full paths.
	 */
	private static function source_files( string $dir ): array {
		$paths = array();
		foreach ( self::file_names( $dir ) as $name ) {
			if ( 1 === preg_match( self::SOURCE_PATTERN, $name ) ) {
				$paths[] = $dir . '/' . $name;
			}
		}

		return $paths;
	}

	/**
	 * Deletes the sidecars in a folder whose source is gone. Returns how many were (or, in a dry run, would be) deleted.
	 *
	 * @param string $dir Folder path.
	 * @param bool   $dry Count only.
	 */
	private static function prune_folder( string $dir, bool $dry ): int {
		$pruned = 0;
		foreach ( self::file_names( $dir ) as $name ) {
			if ( 1 !== preg_match( self::SIDECAR_PATTERN, $name ) || file_exists( $dir . '/' . substr( $name, 0, -5 ) ) ) {
				continue;
			}
			if ( ! $dry ) {
				wp_delete_file( $dir . '/' . $name );
				clearstatcache();
				if ( file_exists( $dir . '/' . $name ) ) {
					continue;
				}
			}
			++$pruned;
		}

		return $pruned;
	}
}
