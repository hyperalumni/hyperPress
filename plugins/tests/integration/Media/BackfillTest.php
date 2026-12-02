<?php
namespace HyperPress\Tests\Integration\Media;

use HyperPress\Media\NextGen\Backfill;
use WP_UnitTestCase;

/**
 * Covers the NextGEN AVIF backfill against a gallery in the test database and temporary folders.
 */
final class BackfillTest extends WP_UnitTestCase {

	private const ZERO = array(
		'created' => 0,
		'fresh'   => 0,
		'skipped' => 0,
		'larger'  => 0,
		'failed'  => 0,
		'pruned'  => 0,
	);

	/**
	 * Temporary gallery folders to remove.
	 *
	 * @var list<string>
	 */
	private array $dirs = array();

	/**
	 * Number of bytes the fake encoder writes.
	 */
	private int $encoded_bytes = 1;

	/**
	 * Number of calls the fake encoder received.
	 */
	private int $encoder_calls = 0;

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		$galleries = $wpdb->prefix . 'ngg_gallery';
		$pictures  = $wpdb->prefix . 'ngg_pictures';
		$wpdb->query( "DROP TABLE IF EXISTS {$galleries}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DROP TABLE IF EXISTS {$pictures}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "CREATE TABLE {$galleries} ( gid BIGINT(20) NOT NULL AUTO_INCREMENT, slug VARCHAR(255), path TEXT, PRIMARY KEY (gid) )" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "CREATE TABLE {$pictures} ( pid BIGINT(20) NOT NULL AUTO_INCREMENT, galleryid BIGINT(20), filename VARCHAR(255), PRIMARY KEY (pid) )" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$this->encoded_bytes = 1;
		$this->encoder_calls = 0;
		add_filter( 'hyperpress_media_nextgen_avif_encoder', array( $this, 'encoder' ) );
	}

	public function tear_down(): void {
		remove_filter( 'hyperpress_media_nextgen_avif_encoder', array( $this, 'encoder' ) );
		foreach ( $this->dirs as $dir ) {
			$this->remove_tree( $dir );
		}
		$this->dirs = array();
		global $wpdb;
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}ngg_gallery" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}ngg_pictures" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		parent::tear_down();
	}

	/**
	 * The filter callback: returns the fake encoder.
	 */
	public function encoder(): callable {
		return function ( string $source, string $dest ): bool {
			unset( $source );
			++$this->encoder_calls;

			return false !== file_put_contents( $dest, str_repeat( 'a', $this->encoded_bytes ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		};
	}

	private function remove_tree( string $path ): void {
		if ( is_dir( $path ) ) {
			foreach ( scandir( $path ) ?: array() as $entry ) {
				if ( '.' !== $entry && '..' !== $entry ) {
					$this->remove_tree( $path . '/' . $entry );
				}
			}
			rmdir( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rmdir_rmdir
		} elseif ( file_exists( $path ) ) {
			unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		}
	}

	private function put( string $path, int $bytes = 200 ): void {
		if ( ! is_dir( dirname( $path ) ) ) {
			mkdir( dirname( $path ), 0777, true );
		}
		file_put_contents( $path, str_repeat( 'x', $bytes ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	/**
	 * Creates a gallery with its folder, fixture files and picture rows.
	 *
	 * @param string            $slug     Gallery slug.
	 * @param list<string>      $files    Files written in the gallery folder.
	 * @param list<string>|null $pictures Picture rows; null means the same as $files.
	 * @param list<string>      $thumbs   Files written in thumbs/.
	 * @param list<string>      $cache    Files written in cache/.
	 * @return array{int,string} Gallery id and absolute folder.
	 */
	private function gallery( string $slug, array $files, ?array $pictures = null, array $thumbs = array(), array $cache = array() ): array {
		global $wpdb;
		$dir = WP_CONTENT_DIR . '/hp-backfill-test-' . bin2hex( random_bytes( 4 ) );
		mkdir( $dir, 0777, true );
		$this->dirs[] = $dir;
		foreach ( $files as $file ) {
			$this->put( $dir . '/' . $file );
		}
		foreach ( $thumbs as $file ) {
			$this->put( $dir . '/thumbs/' . $file );
		}
		foreach ( $cache as $file ) {
			$this->put( $dir . '/cache/' . $file );
		}

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'ngg_gallery',
			array(
				'slug' => $slug,
				'path' => trim( substr( $dir, strlen( ABSPATH ) ), '/' ) . '/',
			)
		);
		$gid = (int) $wpdb->insert_id;
		foreach ( $pictures ?? $files as $file ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prefix . 'ngg_pictures',
				array(
					'galleryid' => $gid,
					'filename'  => $file,
				)
			);
		}

		return array( $gid, $dir );
	}

	/**
	 * @param array<string,int> $changes Counts that differ from all zero.
	 * @return array<string,int>
	 */
	private function counts( array $changes ): array {
		return array_merge( self::ZERO, $changes );
	}

	public function test_run_converts_originals_and_thumbs_and_counts_them(): void {
		list( , $dir ) = $this->gallery( 'g-one', array( 'a.jpg', 'b.png' ), null, array( 'thumbs_a.jpg', 'thumbs_b.png' ) );

		$this->assertSame( $this->counts( array( 'created' => 4 ) ), Backfill::run( array() ) );
		foreach ( array( 'a.jpg', 'b.png', 'thumbs/thumbs_a.jpg', 'thumbs/thumbs_b.png' ) as $file ) {
			$this->assertFileExists( $dir . '/' . $file . '.avif' );
		}
	}

	public function test_originals_with_an_uppercase_extension_are_converted(): void {
		list( , $dir ) = $this->gallery( 'g-one', array( 'C.JPG' ) );

		$this->assertSame( $this->counts( array( 'created' => 1 ) ), Backfill::run( array() ) );
		$this->assertFileExists( $dir . '/C.JPG.avif' );
	}

	public function test_a_second_run_reports_everything_fresh(): void {
		$this->gallery( 'g-one', array( 'a.jpg', 'b.png' ), null, array( 'thumbs_a.jpg' ) );
		Backfill::run( array() );
		$calls = $this->encoder_calls;

		$this->assertSame( $this->counts( array( 'fresh' => 3 ) ), Backfill::run( array() ) );
		$this->assertSame( $calls, $this->encoder_calls, 'Fresh sidecars are not encoded again.' );
	}

	public function test_force_reencodes_everything_and_counts_it_as_created(): void {
		$this->gallery( 'g-one', array( 'a.jpg' ), null, array( 'thumbs_a.jpg' ) );
		Backfill::run( array() );
		$calls = $this->encoder_calls;

		$this->assertSame( $this->counts( array( 'created' => 2 ) ), Backfill::run( array( 'force' => true ) ) );
		$this->assertSame( $calls + 2, $this->encoder_calls );
	}

	public function test_larger_results_are_counted_and_leave_no_sidecar(): void {
		list( , $dir )       = $this->gallery( 'g-one', array( 'a.jpg' ), null, array( 'thumbs_a.jpg' ) );
		$this->encoded_bytes = 500;

		$this->assertSame( $this->counts( array( 'larger' => 2 ) ), Backfill::run( array() ) );
		$this->assertFileDoesNotExist( $dir . '/a.jpg.avif' );
		$this->assertFileDoesNotExist( $dir . '/thumbs/thumbs_a.jpg.avif' );
	}

	public function test_the_gallery_path_is_read_once_per_gallery_not_once_per_image(): void {
		global $wpdb;
		$this->gallery( 'g-one', array( 'a.jpg', 'b.jpg', 'c.jpg', 'd.jpg' ) );
		$path_queries = 0;
		$table        = $wpdb->prefix . 'ngg_gallery';
		$counter      = static function ( $query ) use ( &$path_queries, $table ) {
			if ( is_string( $query ) && str_contains( $query, 'SELECT path FROM ' . $table ) ) {
				++$path_queries;
			}
			return $query;
		};
		add_filter( 'query', $counter );

		$counts = Backfill::run();

		remove_filter( 'query', $counter );
		$this->assertSame( $this->counts( array( 'created' => 4 ) ), $counts );
		$this->assertSame( 1, $path_queries );
	}

	/**
	 * @return array<string,array{array<string,mixed>,array<string,mixed>}>
	 */
	public static function valid_cli_options(): array {
		$none = array(
			'gallery' => null,
			'limit'   => 0,
			'dry_run' => false,
			'prune'   => false,
			'force'   => false,
		);

		return array(
			'nothing'            => array( array(), $none ),
			'limit as a string'  => array( array( 'limit' => '25' ), array_merge( $none, array( 'limit' => 25 ) ) ),
			'limit as an int'    => array( array( 'limit' => 3 ), array_merge( $none, array( 'limit' => 3 ) ) ),
			'gallery id'         => array( array( 'gallery' => '7' ), array_merge( $none, array( 'gallery' => '7' ) ) ),
			'gallery slug'       => array( array( 'gallery' => 'build-season' ), array_merge( $none, array( 'gallery' => 'build-season' ) ) ),
			'gallery as an int'  => array( array( 'gallery' => 7 ), array_merge( $none, array( 'gallery' => 7 ) ) ),
			'every flag'         => array(
				array(
					'dry-run' => true,
					'prune'   => true,
					'force'   => true,
				),
				array_merge(
					$none,
					array(
						'dry_run' => true,
						'prune'   => true,
						'force'   => true,
					)
				),
			),
			'a negated flag'     => array( array( 'dry-run' => false ), $none ),
			'other args ignored' => array( array( 'allow-root' => true ), $none ),
		);
	}

	/**
	 * @dataProvider valid_cli_options
	 * @param array<string,mixed> $args     Parsed WP-CLI arguments.
	 * @param array<string,mixed> $expected Options for run().
	 */
	public function test_parse_cli_options_accepts_valid_input( array $args, array $expected ): void {
		$this->assertSame( $expected, Backfill::parse_cli_options( $args ) );
	}

	/**
	 * @return array<string,array{array<string,mixed>,string}>
	 */
	public static function invalid_cli_options(): array {
		return array(
			'limit zero'          => array( array( 'limit' => '0' ), '--limit' ),
			'limit negative'      => array( array( 'limit' => '-5' ), '--limit' ),
			'limit text'          => array( array( 'limit' => 'ten' ), '--limit' ),
			'limit decimal'       => array( array( 'limit' => '2.5' ), '--limit' ),
			'limit with a suffix' => array( array( 'limit' => '10x' ), '--limit' ),
			'limit bare'          => array( array( 'limit' => true ), '--limit' ),
			'limit empty'         => array( array( 'limit' => '' ), '--limit' ),
			'gallery bare'        => array( array( 'gallery' => true ), '--gallery' ),
			'gallery empty'       => array( array( 'gallery' => '' ), '--gallery' ),
			'gallery blank'       => array( array( 'gallery' => '  ' ), '--gallery' ),
			'dry-run with value'  => array( array( 'dry-run' => 'yes' ), '--dry-run' ),
			'prune with value'    => array( array( 'prune' => '1' ), '--prune' ),
			'force with value'    => array( array( 'force' => 'now' ), '--force' ),
		);
	}

	/**
	 * @dataProvider invalid_cli_options
	 * @param array<string,mixed> $args    Parsed WP-CLI arguments.
	 * @param string              $mention What the message must name.
	 */
	public function test_parse_cli_options_rejects_invalid_input( array $args, string $mention ): void {
		$this->expectException( \InvalidArgumentException::class );
		$this->expectExceptionMessageMatches( '/' . preg_quote( $mention, '/' ) . '/' );

		Backfill::parse_cli_options( $args );
	}

	public function test_limit_stops_after_n_images_and_the_run_resumes(): void {
		list( , $dir ) = $this->gallery( 'g-one', array( 'a.jpg', 'b.jpg', 'c.jpg' ), null, array( 'thumbs_a.jpg' ) );

		$this->assertSame( $this->counts( array( 'created' => 2 ) ), Backfill::run( array( 'limit' => 2 ) ) );
		$this->assertFileExists( $dir . '/a.jpg.avif' );
		$this->assertFileExists( $dir . '/b.jpg.avif' );
		$this->assertFileDoesNotExist( $dir . '/c.jpg.avif' );
		$this->assertFileDoesNotExist( $dir . '/thumbs/thumbs_a.jpg.avif', 'A gallery cut short by the limit skips its thumbs.' );

		$this->assertSame(
			$this->counts(
				array(
					'created' => 2,
					'fresh'   => 2,
				)
			),
			Backfill::run( array( 'limit' => 2 ) ),
			'Fresh images do not use up the limit.'
		);
		$this->assertFileExists( $dir . '/c.jpg.avif' );
		$this->assertFileExists( $dir . '/thumbs/thumbs_a.jpg.avif' );
	}

	public function test_thumbs_and_cache_folder_files_are_converted_too(): void {
		list( , $dir ) = $this->gallery(
			'g-one',
			array( 'a.jpg' ),
			null,
			array( 'thumbs_a.jpg', 'old.avif', 'readme.txt' ),
			array( 'a_300x200.JPG', 'p.webp', 'x.txt', 'q.png.avif' )
		);

		$this->assertSame( $this->counts( array( 'created' => 4 ) ), Backfill::run( array() ) );
		$this->assertFileExists( $dir . '/thumbs/thumbs_a.jpg.avif' );
		$this->assertFileExists( $dir . '/cache/a_300x200.JPG.avif' );
		$this->assertFileExists( $dir . '/cache/p.webp.avif' );
		$this->assertFileDoesNotExist( $dir . '/thumbs/old.avif.avif' );
		$this->assertFileDoesNotExist( $dir . '/thumbs/readme.txt.avif' );
		$this->assertFileDoesNotExist( $dir . '/cache/x.txt.avif' );
		$this->assertFileDoesNotExist( $dir . '/cache/q.png.avif.avif' );
	}

	public function test_a_missing_original_is_skipped_and_missing_folders_are_ignored(): void {
		$this->gallery( 'g-one', array(), array( 'gone.jpg' ) );

		$this->assertSame( $this->counts( array( 'skipped' => 1 ) ), Backfill::run( array() ) );
	}

	public function test_gallery_option_restricts_to_one_gallery(): void {
		list( $one, $dir_one ) = $this->gallery( 'g-one', array( 'a.jpg' ) );
		list( $two, $dir_two ) = $this->gallery( 'g-two', array( 'b.jpg' ) );

		$this->assertSame( $this->counts( array( 'created' => 1 ) ), Backfill::run( array( 'gallery' => $two ) ) );
		$this->assertFileExists( $dir_two . '/b.jpg.avif' );
		$this->assertFileDoesNotExist( $dir_one . '/a.jpg.avif' );

		$this->assertSame( $this->counts( array( 'created' => 1 ) ), Backfill::run( array( 'gallery' => 'g-one' ) ) );
		$this->assertFileExists( $dir_one . '/a.jpg.avif' );

		$this->assertSame( $this->counts( array( 'created' => 1 ) ), Backfill::run( array( 'gallery' => (string) $one, 'force' => true ) ) );
	}

	public function test_an_unknown_gallery_changes_nothing(): void {
		list( , $dir ) = $this->gallery( 'g-one', array( 'a.jpg' ) );

		$this->assertSame( self::ZERO, Backfill::run( array( 'gallery' => 999999 ) ) );
		$this->assertSame( self::ZERO, Backfill::run( array( 'gallery' => 'nope' ) ) );
		$this->assertFileDoesNotExist( $dir . '/a.jpg.avif' );
	}

	public function test_dry_run_writes_nothing(): void {
		list( , $dir ) = $this->gallery( 'g-one', array( 'a.jpg', 'b.jpg' ), null, array( 'thumbs_a.jpg' ), array( 'p.png' ) );
		Backfill::run( array( 'limit' => 1 ) );
		$calls  = $this->encoder_calls;
		$before = scandir( $dir );

		$this->assertSame(
			$this->counts(
				array(
					'created' => 3,
					'fresh'   => 1,
				)
			),
			Backfill::run( array( 'dry_run' => true ) )
		);
		$this->assertSame( $calls, $this->encoder_calls, 'A dry run never encodes.' );
		$this->assertSame( $before, scandir( $dir ) );
		$this->assertFileDoesNotExist( $dir . '/b.jpg.avif' );
		$this->assertFileDoesNotExist( $dir . '/thumbs/thumbs_a.jpg.avif' );
		$this->assertFileDoesNotExist( $dir . '/cache/p.png.avif' );
	}

	public function test_prune_removes_sidecars_whose_source_is_gone_and_keeps_stale_ones(): void {
		list( , $dir ) = $this->gallery( 'g-one', array( 'a.jpg' ), array() );
		$this->put( $dir . '/gone.jpg.avif', 1 );
		$this->put( $dir . '/GONE.PNG.avif', 1 );
		$this->put( $dir . '/thumbs/thumbs_gone.jpg.avif', 1 );
		$this->put( $dir . '/cache/gone_100x100.webp.avif', 1 );
		$this->put( $dir . '/a.jpg.avif', 1 );
		touch( $dir . '/a.jpg.avif', 1000 ); // A stale sidecar: its source exists.

		$this->assertSame( $this->counts( array( 'pruned' => 4 ) ), Backfill::run( array( 'prune' => true ) ) );
		$this->assertFileDoesNotExist( $dir . '/gone.jpg.avif' );
		$this->assertFileDoesNotExist( $dir . '/GONE.PNG.avif' );
		$this->assertFileDoesNotExist( $dir . '/thumbs/thumbs_gone.jpg.avif' );
		$this->assertFileDoesNotExist( $dir . '/cache/gone_100x100.webp.avif' );
		$this->assertFileExists( $dir . '/a.jpg.avif' );
		$this->assertFileExists( $dir . '/a.jpg' );
	}

	public function test_prune_never_touches_other_avif_files(): void {
		list( , $dir ) = $this->gallery( 'g-one', array(), array() );
		$this->put( $dir . '/photo.avif', 1 );
		$this->put( $dir . '/notes.txt.avif', 1 );
		$this->put( $dir . '/thumbs/hero.avif', 1 );
		$this->put( $dir . '/cache/.avif', 1 );
		$this->put( $dir . '/other.gif.avif', 1 );

		$this->assertSame( self::ZERO, Backfill::run( array( 'prune' => true ) ) );
		foreach ( array( 'photo.avif', 'notes.txt.avif', 'thumbs/hero.avif', 'cache/.avif', 'other.gif.avif' ) as $file ) {
			$this->assertFileExists( $dir . '/' . $file );
		}
	}

	public function test_prune_in_a_dry_run_counts_without_deleting(): void {
		list( , $dir ) = $this->gallery( 'g-one', array(), array() );
		$this->put( $dir . '/gone.jpg.avif', 1 );

		$this->assertSame( $this->counts( array( 'pruned' => 1 ) ), Backfill::run( array( 'prune' => true, 'dry_run' => true ) ) );
		$this->assertFileExists( $dir . '/gone.jpg.avif' );
	}

	public function test_progress_callback_receives_one_line_per_gallery(): void {
		$this->gallery( 'g-one', array( 'a.jpg' ) );
		$this->gallery( 'g-two', array( 'b.jpg' ) );
		$lines = array();

		Backfill::run(
			array(),
			static function ( string $line ) use ( &$lines ): void {
				$lines[] = $line;
			}
		);

		$this->assertCount( 2, $lines );
		$this->assertStringContainsString( 'g-one', $lines[0] );
		$this->assertStringContainsString( 'g-two', $lines[1] );
	}

	public function test_refuses_root_logic(): void {
		$this->assertTrue( Backfill::refuses_root( false, 0 ) );
		$this->assertFalse( Backfill::refuses_root( true, 0 ) );
		$this->assertFalse( Backfill::refuses_root( false, 33 ) );
		$this->assertFalse( Backfill::refuses_root( true, 33 ) );
	}
}
