<?php
namespace HyperPress\Tests\Integration\Media;

use HyperPress\Media\NextGen\ImageFiles;
use WP_UnitTestCase;

/**
 * Covers the NextGEN gallery path rules read from the ngg_gallery table.
 */
final class ImageFilesTest extends WP_UnitTestCase {

	/**
	 * Temporary gallery folders to remove.
	 *
	 * @var list<string>
	 */
	private array $dirs = array();

	public function tear_down(): void {
		foreach ( $this->dirs as $dir ) {
			foreach ( glob( $dir . '/thumbs/*' ) ?: array() as $file ) {
				unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
			rmdir( $dir . '/thumbs' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rmdir_rmdir
			rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rmdir_rmdir
		}
		$this->dirs = array();
		parent::tear_down();
	}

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
			ImageFiles::for_image( $id, 'a b.jpg' ),
			'Neither thumbnail exists: the legacy name.'
		);
	}

	/**
	 * Makes a gallery folder under WP_CONTENT_DIR with the given thumbnail files, and returns its id and absolute path.
	 *
	 * @param list<string> $thumbs File names inside thumbs/.
	 * @return array{int,string}
	 */
	private function gallery_with_thumbs( array $thumbs ): array {
		$dir = WP_CONTENT_DIR . '/hp-imagefiles-test-' . bin2hex( random_bytes( 4 ) );
		mkdir( $dir . '/thumbs', 0777, true );
		foreach ( $thumbs as $thumb ) {
			file_put_contents( $dir . '/thumbs/' . $thumb, 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		$this->dirs[] = $dir;

		return array( $this->gallery( trim( substr( $dir, strlen( ABSPATH ) ), '/' ) . '/' ), $dir );
	}

	public function test_for_image_returns_the_dash_thumbnail_when_only_it_exists(): void {
		list( $id, $dir ) = $this->gallery_with_thumbs( array( 'thumbs-a.jpg' ) );

		$this->assertSame( $dir . '/thumbs/thumbs-a.jpg', ImageFiles::for_image( $id, 'a.jpg' )['thumb'] );
	}

	public function test_for_image_returns_the_underscore_thumbnail_when_only_it_exists(): void {
		list( $id, $dir ) = $this->gallery_with_thumbs( array( 'thumbs_a.jpg' ) );

		$this->assertSame( $dir . '/thumbs/thumbs_a.jpg', ImageFiles::for_image( $id, 'a.jpg' )['thumb'] );
	}

	public function test_for_image_prefers_the_dash_thumbnail_when_both_exist(): void {
		list( $id, $dir ) = $this->gallery_with_thumbs( array( 'thumbs-a.jpg', 'thumbs_a.jpg' ) );

		$this->assertSame( $dir . '/thumbs/thumbs-a.jpg', ImageFiles::for_image( $id, 'a.jpg' )['thumb'] );
	}

	public function test_for_image_returns_the_underscore_thumbnail_when_neither_exists(): void {
		list( $id, $dir ) = $this->gallery_with_thumbs( array() );

		$this->assertSame( $dir . '/thumbs/thumbs_a.jpg', ImageFiles::for_image( $id, 'a.jpg' )['thumb'] );
	}

	public function test_thumb_candidates_lists_both_prefixes_and_rejects_bad_input(): void {
		list( $id, $dir ) = $this->gallery_with_thumbs( array() );

		$this->assertSame( array( $dir . '/thumbs/thumbs-a.jpg', $dir . '/thumbs/thumbs_a.jpg' ), ImageFiles::thumb_candidates( $id, 'a.jpg' ) );
		$this->assertSame( array(), ImageFiles::thumb_candidates( $id, '../a.jpg' ) );
		$this->assertSame( array(), ImageFiles::thumb_candidates( 999999, 'a.jpg' ) );
	}

	public function test_for_dir_answers_like_for_image_without_a_query(): void {
		list( $gid, $dir ) = $this->gallery_with_thumbs( array( 'thumbs_a.jpg' ) );
		$queries           = 0;
		$counter           = static function ( $query ) use ( &$queries ) {
			++$queries;
			return $query;
		};
		add_filter( 'query', $counter );

		$result = ImageFiles::for_dir( $dir, 'a.jpg' );

		remove_filter( 'query', $counter );
		$this->assertSame( 0, $queries );
		$this->assertSame( ImageFiles::for_image( $gid, 'a.jpg' ), $result );
		$this->assertSame( array(), ImageFiles::for_dir( $dir, '../a.jpg' ) );
		$this->assertSame( array(), ImageFiles::for_dir( $dir, '' ) );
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
