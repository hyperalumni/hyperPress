<?php
namespace HyperPress\Media\NextGen;

defined( 'ABSPATH' ) || exit;

/**
 * Maps a NextGEN image (gallery id and file name) to its files on disk, from the NextGEN tables only.
 *
 * NextGEN stores a gallery's folder relative to the site root in `ngg_gallery.path` (for example `wp-content/gallery/build-season/`). The thumbnail of `a.jpg` is `thumbs/thumbs-a.jpg` (the default since NextGEN 3.19, setting `dynamic_image_filename_separator_use_dash`) or the legacy `thumbs/thumbs_a.jpg`.
 */
final class ImageFiles {

	/**
	 * The absolute directory of a gallery, without a trailing slash, or null when the gallery or its path is unknown.
	 *
	 * @param int $gallery_id NextGEN gallery id (`gid`).
	 */
	public static function gallery_dir( int $gallery_id ): ?string {
		global $wpdb;

		if ( $gallery_id <= 0 ) {
			return null;
		}

		$table = $wpdb->prefix . 'ngg_gallery';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name is the prefix plus a constant; the value is prepared.
		$path = $wpdb->get_var( $wpdb->prepare( "SELECT path FROM {$table} WHERE gid = %d", $gallery_id ) );
		if ( ! is_string( $path ) ) {
			return null;
		}

		$path = trim( $path, "/\\ \t\n\r" );
		if ( '' === $path ) {
			return null;
		}

		return untrailingslashit( ABSPATH ) . '/' . $path;
	}

	/**
	 * The original and the thumbnail path of an image, or an empty array when the gallery is unknown or the file name is empty or not a plain file name.
	 *
	 * @param int    $gallery_id NextGEN gallery id.
	 * @param string $filename   The image file name as stored in `ngg_pictures.filename`.
	 * @return array{original?: string, thumb?: string}
	 */
	public static function for_image( int $gallery_id, string $filename ): array {
		if ( ! self::is_plain_file_name( $filename ) ) {
			return array();
		}

		$dir = self::gallery_dir( $gallery_id );
		if ( null === $dir ) {
			return array();
		}

		return self::for_dir( $dir, $filename );
	}

	/**
	 * Like for_image(), for a gallery directory already known (see gallery_dir()), so a loop over many images needs no query per image.
	 *
	 * @param string $dir      Absolute gallery directory, without a trailing slash.
	 * @param string $filename The image file name as stored in `ngg_pictures.filename`.
	 * @return array{original?: string, thumb?: string}
	 */
	public static function for_dir( string $dir, string $filename ): array {
		if ( '' === $dir || ! self::is_plain_file_name( $filename ) ) {
			return array();
		}

		// NextGEN picks the prefix from its own setting and the files on disk (Manager.php, get_image_abspath()). The setting is not readable without NextGEN's classes, so an existing `thumbs-` file wins, then `thumbs_`; when neither exists yet, `thumbs_` (the legacy name) is returned and convert() skips the missing file.
		$dash       = $dir . '/thumbs/thumbs-' . $filename;
		$underscore = $dir . '/thumbs/thumbs_' . $filename;

		return array(
			'original' => $dir . '/' . $filename,
			'thumb'    => is_file( $dash ) ? $dash : $underscore,
		);
	}

	private static function is_plain_file_name( string $filename ): bool {
		return '' !== $filename && basename( $filename ) === $filename && ! str_contains( $filename, '\\' ) && '.' !== $filename && '..' !== $filename;
	}

	/**
	 * Both possible thumbnail paths of an image (`thumbs-` first, then `thumbs_`), whether or not the files exist, or an empty array for an unknown gallery or a bad file name.
	 *
	 * @param int    $gallery_id NextGEN gallery id.
	 * @param string $filename   The image file name as stored in `ngg_pictures.filename`.
	 * @return list<string>
	 */
	public static function thumb_candidates( int $gallery_id, string $filename ): array {
		$files = self::for_image( $gallery_id, $filename );
		if ( array() === $files ) {
			return array();
		}

		$dir = dirname( $files['original'] );

		return array(
			$dir . '/thumbs/thumbs-' . $filename,
			$dir . '/thumbs/thumbs_' . $filename,
		);
	}
}
