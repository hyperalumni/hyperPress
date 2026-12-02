<?php
namespace HyperPress\Tests\Integration\Media;

use HyperPress\Media\NextGen\AutoConvert;
use HyperPress\Media\NextGen\SidecarLookup;
use WP_UnitTestCase;

/**
 * Fires NextGEN's real action names against a temporary gallery folder, with a fake AVIF encoder.
 */
final class AutoConvertTest extends WP_UnitTestCase {

	private string $dir = '';

	private int $gallery_id = 0;

	/** Bytes the fake encoder writes. */
	private int $encoded_bytes = 10;

	public function set_up(): void {
		parent::set_up();
		global $wpdb;

		$gallery = $wpdb->prefix . 'ngg_gallery';
		$pics    = $wpdb->prefix . 'ngg_pictures';
		$wpdb->query( "DROP TABLE IF EXISTS {$gallery}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DROP TABLE IF EXISTS {$pics}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "CREATE TABLE {$gallery} ( gid BIGINT(20) NOT NULL AUTO_INCREMENT, path TEXT, PRIMARY KEY (gid) )" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "CREATE TABLE {$pics} ( pid BIGINT(20) NOT NULL AUTO_INCREMENT, galleryid BIGINT(20), filename VARCHAR(255), PRIMARY KEY (pid) )" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$this->assertTrue( str_starts_with( WP_CONTENT_DIR, ABSPATH ), 'WP_CONTENT_DIR must sit under ABSPATH.' );
		$name      = 'hp-avif-test-' . bin2hex( random_bytes( 4 ) );
		$this->dir = WP_CONTENT_DIR . '/' . $name;
		mkdir( $this->dir . '/thumbs', 0777, true );
		$relative = trim( substr( $this->dir, strlen( ABSPATH ) ), '/' );

		$wpdb->insert( $gallery, array( 'path' => $relative . '/' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->gallery_id = (int) $wpdb->insert_id;

		add_filter( 'hyperpress_media_nextgen_avif_encoder', array( $this, 'fake_encoder_filter' ) );
		AutoConvert::register();
		AutoConvert::reset_budget();
		SidecarLookup::reset();
	}

	public function tear_down(): void {
		remove_action( 'ngg_added_new_image', array( AutoConvert::class, 'on_added' ) );
		remove_action( 'ngg_recovered_image', array( AutoConvert::class, 'on_recovered' ) );
		remove_action( 'ngg_delete_picture', array( AutoConvert::class, 'on_deleted' ), 10 );
		remove_filter( 'hyperpress_media_nextgen_avif_encoder', array( $this, 'fake_encoder_filter' ) );
		remove_all_filters( 'hyperpress_media_nextgen_avif_request_limit' );
		remove_all_filters( 'hyperpress_media_nextgen_avif_time_budget' );
		AutoConvert::reset_budget();
		$this->remove_dir( $this->dir );
		SidecarLookup::reset();
		parent::tear_down();
	}

	/**
	 * @param mixed $encoder Previous value.
	 */
	public function fake_encoder_filter( $encoder ): callable {
		unset( $encoder );

		return function ( string $source, string $dest ): bool {
			unset( $source );

			return false !== file_put_contents( $dest, str_repeat( 'a', $this->encoded_bytes ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		};
	}

	private function remove_dir( string $dir ): void {
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return;
		}
		foreach ( scandir( $dir ) ?: array() as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$path = $dir . '/' . $entry;
			is_dir( $path ) ? $this->remove_dir( $path ) : unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		}
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rmdir_rmdir
	}

	private function source( string $relative ): string {
		$path = $this->dir . '/' . $relative;
		file_put_contents( $path, str_repeat( 'x', 500 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		return $path;
	}

	private function image( string $filename, ?int $gallery_id = null ): object {
		return (object) array(
			'pid'       => 1,
			'galleryid' => $gallery_id ?? $this->gallery_id,
			'filename'  => $filename,
		);
	}

	public function test_a_new_image_gets_original_and_thumbnail_sidecars(): void {
		$original = $this->source( 'a.jpg' );
		$thumb    = $this->source( 'thumbs/thumbs_a.jpg' );

		do_action( 'ngg_added_new_image', $this->image( 'a.jpg' ) );

		$this->assertFileExists( $original . '.avif' );
		$this->assertFileExists( $thumb . '.avif' );
	}

	public function test_a_new_image_with_a_dash_thumbnail_gets_its_sidecar(): void {
		$original = $this->source( 'a.jpg' );
		$thumb    = $this->source( 'thumbs/thumbs-a.jpg' );

		do_action( 'ngg_added_new_image', $this->image( 'a.jpg' ) );

		$this->assertFileExists( $original . '.avif' );
		$this->assertFileExists( $thumb . '.avif' );
	}

	public function test_deleting_an_image_removes_the_sidecars_of_both_thumbnail_prefixes(): void {
		$original = $this->source( 'a.jpg' );
		$dash     = $this->source( 'thumbs/thumbs-a.jpg' );
		$under    = $this->source( 'thumbs/thumbs_a.jpg' );
		$other    = $this->source( 'thumbs/thumbs-b.jpg' );
		foreach ( array( $original, $dash, $under, $other ) as $file ) {
			touch( $file . '.avif' );
		}

		do_action( 'ngg_delete_picture', 1, $this->image( 'a.jpg' ) );

		$this->assertFileDoesNotExist( $original . '.avif' );
		$this->assertFileDoesNotExist( $dash . '.avif' );
		$this->assertFileDoesNotExist( $under . '.avif' );
		$this->assertFileExists( $other . '.avif', 'Another image keeps its sidecar.' );
	}

	public function test_a_missing_thumbnail_is_skipped_quietly(): void {
		$original = $this->source( 'a.jpg' );

		do_action( 'ngg_added_new_image', $this->image( 'a.jpg' ) );

		$this->assertFileExists( $original . '.avif' );
		$this->assertFileDoesNotExist( $this->dir . '/thumbs/thumbs_a.jpg.avif' );
	}

	public function test_an_unknown_gallery_does_nothing(): void {
		$original = $this->source( 'a.jpg' );

		do_action( 'ngg_added_new_image', $this->image( 'a.jpg', 999999 ) );

		$this->assertFileDoesNotExist( $original . '.avif' );
	}

	public function test_a_file_name_with_a_path_does_nothing(): void {
		$this->source( 'a.jpg' );
		mkdir( $this->dir . '/sub' );
		$inner = $this->source( 'sub/b.jpg' );

		do_action( 'ngg_added_new_image', $this->image( 'sub/b.jpg' ) );

		$this->assertFileDoesNotExist( $inner . '.avif' );
	}

	public function test_the_legacy_array_payload_is_accepted(): void {
		$original = $this->source( 'a.jpg' );

		// The shape of nggAdmin::add_Images(): the thumbnail does not exist yet, so only the original is converted.
		do_action(
			'ngg_added_new_image',
			array(
				'id'        => 5,
				'filename'  => 'a.jpg',
				'galleryID' => $this->gallery_id,
			)
		);

		$this->assertFileExists( $original . '.avif' );
	}

	public function test_an_object_image_with_galleryid_and_filename_is_accepted(): void {
		$original = $this->source( 'a.jpg' );
		$thumb    = $this->source( 'thumbs/thumbs_a.jpg' );

		do_action(
			'ngg_added_new_image',
			(object) array(
				'galleryid' => (string) $this->gallery_id,
				'filename'  => 'a.jpg',
			)
		);

		$this->assertFileExists( $original . '.avif' );
		$this->assertFileExists( $thumb . '.avif' );
	}

	public function test_only_the_first_ten_images_of_a_request_are_converted(): void {
		$originals = array();
		for ( $i = 1; $i <= 11; $i++ ) {
			$originals[ $i ] = $this->source( "p{$i}.jpg" );
			do_action( 'ngg_added_new_image', $this->image( "p{$i}.jpg" ) );
		}

		for ( $i = 1; $i <= 10; $i++ ) {
			$this->assertFileExists( $originals[ $i ] . '.avif', "Image {$i} is inside the budget." );
		}
		$this->assertFileDoesNotExist( $originals[11] . '.avif', 'The 11th image is left to the backfill.' );

		AutoConvert::reset_budget();
		do_action( 'ngg_added_new_image', $this->image( 'p11.jpg' ) );
		$this->assertFileExists( $originals[11] . '.avif', 'A new request starts a new budget.' );
	}

	public function test_the_request_limit_filter_changes_the_cap(): void {
		add_filter( 'hyperpress_media_nextgen_avif_request_limit', static fn(): int => 2 );
		$files = array();
		foreach ( array( 'a', 'b', 'c' ) as $name ) {
			$files[ $name ] = $this->source( "{$name}.jpg" );
			do_action( 'ngg_added_new_image', $this->image( "{$name}.jpg" ) );
		}

		$this->assertFileExists( $files['a'] . '.avif' );
		$this->assertFileExists( $files['b'] . '.avif' );
		$this->assertFileDoesNotExist( $files['c'] . '.avif' );
	}

	public function test_recovered_images_use_the_same_budget(): void {
		add_filter( 'hyperpress_media_nextgen_avif_request_limit', static fn(): int => 1 );
		$a = $this->source( 'a.jpg' );
		$b = $this->source( 'b.jpg' );

		do_action( 'ngg_added_new_image', $this->image( 'a.jpg' ) );
		do_action( 'ngg_recovered_image', $this->image( 'b.jpg' ) );

		$this->assertFileExists( $a . '.avif' );
		$this->assertFileDoesNotExist( $b . '.avif' );
	}

	public function test_a_spent_time_budget_skips_conversion(): void {
		add_filter( 'hyperpress_media_nextgen_avif_time_budget', static fn(): float => 0.000001 );
		$original = $this->source( 'a.jpg' );

		do_action( 'ngg_added_new_image', $this->image( 'a.jpg' ) );

		$this->assertFileDoesNotExist( $original . '.avif' );
	}

	public function test_a_time_budget_of_zero_means_no_time_guard(): void {
		add_filter( 'hyperpress_media_nextgen_avif_time_budget', static fn(): float => 0.0 );
		$original = $this->source( 'a.jpg' );

		do_action( 'ngg_added_new_image', $this->image( 'a.jpg' ) );

		$this->assertFileExists( $original . '.avif' );
	}

	public function test_deleting_is_never_budgeted(): void {
		add_filter( 'hyperpress_media_nextgen_avif_request_limit', static fn(): int => 1 );
		add_filter( 'hyperpress_media_nextgen_avif_time_budget', static fn(): float => 0.000001 );
		$a = $this->source( 'a.jpg' );
		$b = $this->source( 'b.jpg' );
		touch( $a . '.avif' );
		touch( $b . '.avif' );

		do_action( 'ngg_delete_picture', 1, $this->image( 'a.jpg' ) );
		do_action( 'ngg_delete_picture', 2, $this->image( 'b.jpg' ) );

		$this->assertFileDoesNotExist( $a . '.avif' );
		$this->assertFileDoesNotExist( $b . '.avif' );
	}

	public function test_a_throwing_converter_does_not_break_the_hook(): void {
		$original = $this->source( 'a.jpg' );
		add_filter(
			'hyperpress_media_nextgen_avif_encoder',
			static function () {
				return static function (): bool {
					throw new \RuntimeException( 'encoder blew up' );
				};
			},
			20
		);

		do_action( 'ngg_added_new_image', $this->image( 'a.jpg' ) );
		do_action( 'ngg_recovered_image', $this->image( 'a.jpg' ) );
		AutoConvert::on_added( null );
		AutoConvert::on_deleted( 1, 'not an image' );

		$this->assertFileDoesNotExist( $original . '.avif' );
		$this->assertFileExists( $original );
	}

	public function test_a_recovered_image_is_encoded_again_even_when_the_sidecar_is_fresh(): void {
		$original = $this->source( 'a.jpg' );
		do_action( 'ngg_added_new_image', $this->image( 'a.jpg' ) );
		$this->assertSame( 10, filesize( $original . '.avif' ) );

		$this->encoded_bytes = 20;
		do_action( 'ngg_added_new_image', $this->image( 'a.jpg' ) );
		$this->assertSame( 10, filesize( $original . '.avif' ), 'A fresh sidecar is kept when an image is added.' );

		do_action( 'ngg_recovered_image', $this->image( 'a.jpg' ) );
		$this->assertSame( 20, filesize( $original . '.avif' ) );
	}

	public function test_deleting_an_image_removes_its_sidecars_only(): void {
		$original = $this->source( 'a.jpg' );
		$thumb    = $this->source( 'thumbs/thumbs_a.jpg' );
		$other    = $this->source( 'b.jpg' );
		do_action( 'ngg_added_new_image', $this->image( 'a.jpg' ) );
		do_action( 'ngg_added_new_image', $this->image( 'b.jpg' ) );
		$this->assertFileExists( $original . '.avif' );
		$this->assertFileExists( $other . '.avif' );

		do_action( 'ngg_delete_picture', 1, $this->image( 'a.jpg' ) );

		$this->assertFileDoesNotExist( $original . '.avif' );
		$this->assertFileDoesNotExist( $thumb . '.avif' );
		$this->assertFileExists( $original, 'The image itself is NextGEN\'s to delete.' );
		$this->assertFileExists( $thumb );
		$this->assertFileExists( $other . '.avif' );
	}

	public function test_deleting_without_an_image_object_does_nothing(): void {
		$original = $this->source( 'a.jpg' );
		do_action( 'ngg_added_new_image', $this->image( 'a.jpg' ) );

		do_action( 'ngg_delete_picture', 1 );

		$this->assertFileExists( $original . '.avif' );
	}

	public function test_the_sidecar_memo_is_reset_after_a_conversion(): void {
		$original = $this->source( 'a.jpg' );
		$url      = content_url( '/' . basename( $this->dir ) . '/a.jpg' );

		$this->assertSame( '', SidecarLookup::filter( '', $url ), 'No sidecar yet, and the miss is memoized.' );

		do_action( 'ngg_added_new_image', $this->image( 'a.jpg' ) );
		$this->assertFileExists( $original . '.avif' );
		$this->assertSame( $url . '.avif?ver=' . filemtime( $original ), SidecarLookup::filter( '', $url ) );

		do_action( 'ngg_delete_picture', 1, $this->image( 'a.jpg' ) );
		$this->assertSame( '', SidecarLookup::filter( '', $url ), 'The hit must not outlive the removal.' );
	}
}
