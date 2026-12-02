<?php
namespace HyperPress\Tests\Integration\Media;

use HyperPress\Media\NextGen\AvifLightbox;
use WP_UnitTestCase;

class AvifLightboxTest extends WP_UnitTestCase {

	private const HANDLE = 'hyperpress-media-nextgen-avif';

	public function tear_down(): void {
		remove_all_filters( 'hyperpress_media_nextgen_avif_lightbox' );
		remove_action( 'wp_enqueue_scripts', array( AvifLightbox::class, 'enqueue' ) );
		wp_dequeue_script( self::HANDLE );
		wp_deregister_script( self::HANDLE );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	public function test_script_is_enqueued_on_the_front_end_in_the_footer(): void {
		AvifLightbox::register();
		do_action( 'wp_enqueue_scripts' );

		$this->assertTrue( wp_script_is( self::HANDLE, 'enqueued' ) );

		$script = wp_scripts()->registered[ self::HANDLE ];
		$this->assertSame( 1, $script->extra['group'] );
		$this->assertStringEndsWith( 'assets/nextgen-avif.js', $script->src );
		$this->assertSame( 'defer', $script->extra['strategy'] );
	}

	public function test_script_is_not_enqueued_in_wp_admin(): void {
		set_current_screen( 'dashboard' );

		AvifLightbox::register();
		do_action( 'wp_enqueue_scripts' );

		$this->assertFalse( wp_script_is( self::HANDLE, 'enqueued' ) );
	}

	public function test_the_filter_disables_the_script(): void {
		add_filter( 'hyperpress_media_nextgen_avif_lightbox', '__return_false' );

		AvifLightbox::register();
		do_action( 'wp_enqueue_scripts' );

		$this->assertFalse( wp_script_is( self::HANDLE, 'enqueued' ) );
	}

	public function test_the_script_file_exists_and_declares_the_data_avif_contract(): void {
		$file = dirname( __DIR__, 3 ) . '/hyperpress-media/assets/nextgen-avif.js';

		$this->assertFileExists( $file );
		$this->assertStringContainsString( 'data-avif', (string) file_get_contents( $file ) );
	}

	public function test_the_script_restores_the_jpeg_when_an_avif_fails_to_load(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 3 ) . '/hyperpress-media/assets/nextgen-avif.js' );

		// Error events do not bubble, so the listener must be registered for the capture phase.
		$this->assertMatchesRegularExpression( "/addEventListener\\(\\s*'error',\\s*onError,\\s*true\\s*\\)/", $source );
		$this->assertStringContainsString( 'data-avif-failed', $source );
	}

	public function test_the_script_adds_avif_to_simplelightbox_file_ext_before_swapping(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 3 ) . '/hyperpress-media/assets/nextgen-avif.js' );

		// SimpleLightbox ignores links whose extension is not in `fileExt`, so the script wraps the plugin.
		$this->assertStringContainsString( 'fileExt', $source );
		$this->assertStringContainsString( 'simpleLightbox', $source );
		$this->assertStringContainsString( 'lightboxReady', $source );
		$this->assertStringContainsString( 'function installLightboxSupport', $source );
	}

	public function test_the_script_repairs_a_picture_whose_avif_source_fails(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 3 ) . '/hyperpress-media/assets/nextgen-avif.js' );

		$this->assertStringContainsString( "'PICTURE'", $source );
		$this->assertStringContainsString( 'image/avif', $source );
		$this->assertStringContainsString( 'function repairPicture', $source );
		// The startup sweep runs on its own, not only after AVIF support was detected.
		$this->assertStringContainsString( 'function sweepPictures', $source );
		$this->assertMatchesRegularExpression( '/function init\\(\\)\\s*\\{\\s*sweepPictures\\(\\);/', $source );
	}
}
