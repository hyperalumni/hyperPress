<?php
namespace HyperPress\Media\NextGen;

defined( 'ABSPATH' ) || exit;

/**
 * Enqueues the script that points NextGEN's lightbox anchors (`a[data-avif]`) at their AVIF sidecar
 * in browsers that can decode AVIF. The theme emits `data-avif` only for fresh sidecars.
 */
final class AvifLightbox {

	public const HANDLE = 'hyperpress-media-nextgen-avif';

	public static function register(): void {
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	public static function enqueue(): void {
		if ( is_admin() ) {
			return;
		}

		/**
		 * Filters whether the lightbox AVIF swap script is loaded.
		 *
		 * @param bool $enabled Default true.
		 */
		if ( ! apply_filters( 'hyperpress_media_nextgen_avif_lightbox', true ) ) {
			return;
		}

		$plugin_file = dirname( __DIR__, 2 ) . '/hyperpress-media.php';
		$script_file = dirname( __DIR__, 2 ) . '/assets/nextgen-avif.js';
		$version     = file_exists( $script_file ) ? (string) filemtime( $script_file ) : false;

		wp_register_script(
			self::HANDLE,
			plugins_url( 'assets/nextgen-avif.js', $plugin_file ),
			array(),
			$version,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_enqueue_script( self::HANDLE );
	}
}
