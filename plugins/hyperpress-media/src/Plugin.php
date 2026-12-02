<?php
namespace HyperPress\Media;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	public static function boot(): void {
		NextGen\SettingsPage::register();
		NextGen\MetaBoxes::register();
		NextGen\IconStyles::register();
		NextGen\SidecarLookup::register();
		ImageEditor\AvifViaGd::register();

		// NextGen Gallery is an optional third-party plugin.
		if ( class_exists( 'Imagely\NGG\DataMappers\Album' ) ) {
			NextGen\Breadcrumbs::register();
			NextGen\AutoConvert::register();
			NextGen\AvifLightbox::register();
			if ( defined( 'WP_CLI' ) && WP_CLI ) {
				// A described namespace parent; WP-CLI would otherwise list `hyperpress-media` with an empty description.
				\WP_CLI::add_command( 'hyperpress-media', NextGen\CliNamespace::class );
				\WP_CLI::add_command( 'hyperpress-media nextgen-avif', NextGen\BackfillCommand::class );
			}
		}
	}
}
