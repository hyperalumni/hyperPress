<?php
namespace HyperPress\Tests\Integration\Media;

use HyperPress\Media\NextGen\ImageFiles;
use WP_UnitTestCase;

/**
 * Covers the NextGEN gallery path rules read from the ngg_gallery table.
 */
final class ImageFilesTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		$table = $wpdb->prefix . 'ngg_gallery';
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "CREATE TABLE {$table} ( gid BIGINT(20) NOT NULL AUTO_INCREMENT, path TEXT, PRIMARY KEY (gid) )" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	private function gallery( string $path ): int {
		global $wpdb;
		$wpdb->insert( $wpdb->prefix . 'ngg_gallery', array( 'path' => $path ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		return (int) $wpdb->insert_id;
	}

	public function test_gallery_dir_joins_the_stored_path_to_the_site_root_without_a_trailing_slash(): void {
		$id = $this->gallery( 'wp-content/gallery/2026-build-season/' );

		$this->assertSame( untrailingslashit( ABSPATH ) . '/wp-content/gallery/2026-build-season', ImageFiles::gallery_dir( $id ) );
	}

	public function test_gallery_dir_trims_leading_slashes(): void {
		$id = $this->gallery( '/wp-content/gallery/a' );

		$this->assertSame( untrailingslashit( ABSPATH ) . '/wp-content/gallery/a', ImageFiles::gallery_dir( $id ) );
	}

	public function test_gallery_dir_is_null_for_an_unknown_gallery_or_an_empty_path(): void {
		$this->assertNull( ImageFiles::gallery_dir( 999999 ) );
		$this->assertNull( ImageFiles::gallery_dir( $this->gallery( '' ) ) );
		$this->assertNull( ImageFiles::gallery_dir( $this->gallery( '/' ) ) );
		$this->assertNull( ImageFiles::gallery_dir( 0 ) );
	}

	public function test_for_image_returns_the_original_and_the_thumbnail(): void {
		$id   = $this->gallery( 'wp-content/gallery/g/' );
		$root = untrailingslashit( ABSPATH ) . '/wp-content/gallery/g';

		$this->assertSame(
			array(
				'original' => $root . '/a b.jpg',
				'thumb'    => $root . '/thumbs/thumbs_a b.jpg',
			),
			ImageFiles::for_image( $id, 'a b.jpg' )
		);
	}

	public function test_for_image_is_empty_for_an_unknown_gallery(): void {
		$this->assertSame( array(), ImageFiles::for_image( 999999, 'a.jpg' ) );
	}

	/**
	 * @dataProvider bad_file_names
	 */
	public function test_for_image_rejects_empty_names_separators_and_traversal( string $filename ): void {
		$id = $this->gallery( 'wp-content/gallery/g/' );

		$this->assertSame( array(), ImageFiles::for_image( $id, $filename ) );
	}

	/**
	 * @return array<string,array{string}>
	 */
	public static function bad_file_names(): array {
		return array(
			'empty'           => array( '' ),
			'dot dot'         => array( '..' ),
			'dot'             => array( '.' ),
			'parent'          => array( '../a.jpg' ),
			'subfolder'       => array( 'sub/a.jpg' ),
			'absolute'        => array( '/etc/passwd' ),
			'backslash'       => array( '..\\a.jpg' ),
			'nested traverse' => array( 'a/../../b.jpg' ),
		);
	}
}
