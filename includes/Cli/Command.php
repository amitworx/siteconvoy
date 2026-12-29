<?php
/**
 * WP-CLI Command.
 *
 * @package SiteConvoy
 */

namespace SiteConvoy\Cli;

use SiteConvoy\Migration\MigrationException;
use SiteConvoy\Migration\SiteBackup;
use SiteConvoy\Migration\StandaloneImporter;
use SiteConvoy\Migration\SubsiteExporter;
use WP_CLI;

// Direct access protection.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Moves a site of a multisite network to a standalone WordPress site.
 */
class Command {

	/**
	 * Exports one site of this network to a package.
	 *
	 * The source site is only read. The package contains password hashes, so keep it private.
	 *
	 * ## OPTIONS
	 *
	 * <site-id>
	 * : ID of the site, as shown by wp site list.
	 *
	 * --output=<file>
	 * : Package to create, outside the WordPress directory.
	 *
	 * [--include-tables=<tables>]
	 * : Plugin tables to export, separated by commas, or "all".
	 *
	 * [--skip-tables=<tables>]
	 * : Plugin tables to leave out, separated by commas, or "all".
	 *
	 * [--allow-incomplete]
	 * : Export even though some uploads are missing or cannot be packaged.
	 *
	 * ## EXAMPLES
	 *
	 *     wp siteconvoy export 2 --output=/home/me/shop.zip --include-tables=all --user=admin
	 *
	 * @param array<int, string>         $args       Arguments.
	 * @param array<string, string|bool> $assoc_args Options.
	 */
	public function export( $args, $assoc_args ) {
		$site_id = ctype_digit( $args[0] ) ? (int) $args[0] : 0;
		if ( ! is_multisite() || $site_id < 1 || ! get_site( $site_id ) ) {
			WP_CLI::error( 'There is no such site. Run this on the network, with an ID from wp site list.' );
		}
		$list = fn( $name ) => array_values( array_filter( array_map( 'trim', explode( ',', (string) WP_CLI\Utils\get_flag_value( $assoc_args, $name, '' ) ) ) ) );
		$path = $this->absolute_path( (string) $assoc_args['output'] );
		try {
			$result = ( new SubsiteExporter( array( WP_CLI::class, 'log' ) ) )->export(
				$site_id,
				$path,
				array(
					'include_tables'   => $list( 'include-tables' ),
					'skip_tables'      => $list( 'skip-tables' ),
					'allow_incomplete' => WP_CLI\Utils\get_flag_value( $assoc_args, 'allow-incomplete', false ),
				)
			);
		} catch ( MigrationException $e ) {
			WP_CLI::error( $e->getMessage() );
			return;
		}
		foreach ( $result['notices'] as $notice ) {
			WP_CLI::warning( $notice );
		}
		WP_CLI::success( sprintf( 'Exported %d tables, %d users and %d uploads to %s (%s).', $result['tables'], $result['users'], $result['files'], $result['path'], size_format( $result['size'] ) ) );
		WP_CLI::log( 'It contains password hashes. Copy it privately, then run this on the new site:' );
		WP_CLI::log( sprintf( 'wp siteconvoy import <path>/%s --sha256=%s --user=<administrator>', basename( $result['path'] ), $result['sha256'] ) );
	}

	/**
	 * Replaces this standalone site with a package.
	 *
	 * Content, settings, users and uploads are replaced. The current ones are kept as a backup
	 * until you run wp siteconvoy cleanup. Install the site's theme and plugins first.
	 *
	 * ## OPTIONS
	 *
	 * <package>
	 * : Package to import, outside the WordPress directory.
	 *
	 * --sha256=<hash>
	 * : SHA-256 that the export printed.
	 *
	 * [--drop-operator]
	 * : Do not keep the account given with --user. Sign in with an account from the package afterwards.
	 *
	 * [--allow-missing-code]
	 * : Import even though a theme or plugin is not installed here.
	 *
	 * [--work-dir=<directory>]
	 * : Private directory to unpack in. Defaults to the directory of the package.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     wp siteconvoy import /home/me/shop.zip --sha256=<hash> --user=admin
	 *
	 * @param array<int, string>         $args       Arguments.
	 * @param array<string, string|bool> $assoc_args Options.
	 */
	public function import( $args, $assoc_args ) {
		try {
			$result = ( new StandaloneImporter( array( WP_CLI::class, 'log' ) ) )->import(
				$this->absolute_path( $args[0] ),
				(string) $assoc_args['sha256'],
				array(
					'drop_operator'      => WP_CLI\Utils\get_flag_value( $assoc_args, 'drop-operator', false ),
					'allow_missing_code' => WP_CLI\Utils\get_flag_value( $assoc_args, 'allow-missing-code', false ),
					'work_dir'           => isset( $assoc_args['work-dir'] ) ? $this->absolute_path( (string) $assoc_args['work-dir'] ) : '',
					'confirm'            => function ( $summary, $notices ) use ( $assoc_args ) {
						foreach ( $notices as $notice ) {
							WP_CLI::warning( $notice );
						}
						if ( WP_CLI\Utils\get_flag_value( $assoc_args, 'yes', false ) ) {
							return true;
						}
						// WP_CLI::confirm() exits at once, which would leave the unpacked package behind.
						fwrite( STDOUT, sprintf( 'Replace the content, settings, users and uploads of %s with %s? [y/n] ', $summary['to'], $summary['from'] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
						return 'y' === strtolower( trim( (string) fgets( STDIN ) ) );
					},
				)
			);
		} catch ( MigrationException $e ) {
			WP_CLI::error( $e->getMessage() );
			return;
		}
		WP_CLI::success( sprintf( 'Imported %d tables, %d users and %d uploads.', $result['tables'], $result['users'], $result['files'] ) );
		WP_CLI::log( 'Run "wp rewrite flush --hard" if pages other than the front page are not found, then check the site.' );
		WP_CLI::log( sprintf( 'To go back:              wp siteconvoy rollback %s', $result['id'] ) );
		WP_CLI::log( sprintf( 'To delete the old site:  wp siteconvoy cleanup %s', $result['id'] ) );
	}

	/**
	 * Puts back the site that an import replaced.
	 *
	 * The imported site is deleted, including everything added since the import.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : ID that the import printed.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * @param array<int, string>         $args       Arguments.
	 * @param array<string, string|bool> $assoc_args Options.
	 */
	public function rollback( $args, $assoc_args ) {
		WP_CLI::confirm( 'Delete the imported site, with all changes since the import, and put the old one back?', $assoc_args );
		try {
			SiteBackup::rollback( $args[0] );
		} catch ( MigrationException $e ) {
			WP_CLI::error( $e->getMessage() );
		}
		WP_CLI::success( 'The old site is back.' );
	}

	/**
	 * Deletes the backup of the site that an import replaced.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : ID that the import printed.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * @param array<int, string>         $args       Arguments.
	 * @param array<string, string|bool> $assoc_args Options.
	 */
	public function cleanup( $args, $assoc_args ) {
		WP_CLI::confirm( 'Delete the old site for good? The import can then no longer be undone.', $assoc_args );
		try {
			SiteBackup::delete( $args[0] );
		} catch ( MigrationException $e ) {
			WP_CLI::error( $e->getMessage() );
		}
		WP_CLI::success( 'The backup is deleted.' );
	}

	/**
	 * Resolve a path against the directory the command was started in.
	 *
	 * @param string $path Path.
	 * @return string Absolute path.
	 */
	private function absolute_path( $path ) {
		return path_is_absolute( $path ) ? $path : getcwd() . '/' . $path;
	}
}
