<?php
namespace HyperPress\Media\NextGen;

defined( 'ABSPATH' ) || exit;

/**
 * WP-CLI wrapper of Backfill: argument parsing and printing only.
 */
final class BackfillCommand {

	/**
	 * Creates AVIF sidecar files for the images of existing NextGEN galleries.
	 *
	 * Handles each gallery's images, its thumbs/ folder and its cache/ folder. Fresh sidecars are skipped, so the command can be repeated until everything is done.
	 *
	 * ## OPTIONS
	 *
	 * [--gallery=<id|slug>]
	 * : Only this gallery.
	 *
	 * [--limit=<n>]
	 * : Stop after n images that needed work. Fresh images do not count, failed images do (so an image that keeps failing uses up the limit). A run cut by the limit skips that gallery's thumbs and cache files and the prune for later galleries.
	 *
	 * [--dry-run]
	 * : Count what would be created and pruned without writing or deleting anything.
	 *
	 * [--prune]
	 * : Delete sidecars (<name>.jpg.avif and the like) whose source file no longer exists.
	 *
	 * [--force]
	 * : Encode again even when a sidecar is fresh, for example after changing the quality filter.
	 *
	 * [--allow-root]
	 * : Run as root. The sidecars are then owned by root; prefer running as the site user.
	 *
	 * @param array<int,string>    $args       Positional arguments (none).
	 * @param array<string,string> $assoc_args Named arguments.
	 */
	public function __invoke( $args, $assoc_args ): void {
		unset( $args );

		$allow_root = isset( $assoc_args['allow-root'] ) || (bool) \WP_CLI::get_config( 'allow-root' );
		if ( Backfill::refuses_root( $allow_root ) ) {
			\WP_CLI::error( 'Run this command as the site user so the AVIF files are owned by it, or pass --allow-root to run as root anyway.' );
		}

		$counts = Backfill::run(
			array(
				'gallery' => $assoc_args['gallery'] ?? null,
				'limit'   => (int) ( $assoc_args['limit'] ?? 0 ),
				'dry_run' => isset( $assoc_args['dry-run'] ),
				'prune'   => isset( $assoc_args['prune'] ),
				'force'   => isset( $assoc_args['force'] ),
			),
			static function ( string $line ): void {
				\WP_CLI::log( $line );
			}
		);

		$summary = array();
		foreach ( $counts as $key => $count ) {
			$summary[] = $key . ': ' . $count;
		}
		\WP_CLI::success( ( isset( $assoc_args['dry-run'] ) ? 'Dry run. ' : '' ) . implode( ', ', $summary ) );
	}
}
