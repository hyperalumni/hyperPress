<?php
namespace HyperPress\Media\NextGen;

defined( 'ABSPATH' ) || exit;

/**
 * Maps a NextGEN image (gallery id and file name) to its files on disk, from the NextGEN tables only.
 *
 * NextGEN stores a gallery's folder relative to the site root in `ngg_gallery.path` (for example `wp-content/gallery/build-season/`). The thumbnail of `a.jpg` is `thumbs/thumbs_a.jpg` in that folder.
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
		if ( '' === $filename || basename( $filename ) !== $filename || str_contains( $filename, '\\' ) || '.' === $filename || '..' === $filename ) {
			return array();
		}

		$dir = self::gallery_dir( $gallery_id );
		if ( null === $dir ) {
			return array();
		}

		return array(
			'original' => $dir . '/' . $filename,
			'thumb'    => $dir . '/thumbs/thumbs_' . $filename,
		);
	}
}
