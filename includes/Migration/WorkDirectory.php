<?php
/**
 * Work Directory.
 *
 * @package SiteConvoy
 */

namespace SiteConvoy\Migration;

// Exception messages are printed in a terminal, where HTML escaping would garble them.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

// Direct access protection.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class WorkDirectory
 *
 * A private temporary directory. Packages and table files contain password hashes, so
 * they must never be in a directory the web server publishes.
 */
class WorkDirectory {

	/**
	 * Directory path.
	 *
	 * @var string
	 */
	private $path;

	/**
	 * Constructor.
	 *
	 * @param string $path Directory path.
	 */
	private function __construct( $path ) {
		$this->path = $path;
	}

	/**
	 * Get the directory of a package file after checking that it is not public.
	 *
	 * @param string $file Absolute package path.
	 * @return string Real directory path.
	 * @throws MigrationException When the location is missing or public.
	 */
	public static function private_location( $file ) {
		$directory = path_is_absolute( $file ) ? realpath( dirname( $file ) ) : false;
		if ( false === $directory ) {
			throw new MigrationException( 'The package must be in an existing directory, given as an absolute path.' );
		}
		foreach ( array( ABSPATH, WP_CONTENT_DIR, wp_upload_dir( null, false )['basedir'] ) as $public ) {
			$public = realpath( $public );
			if ( false !== $public && str_starts_with( $directory . '/', rtrim( $public, '/' ) . '/' ) ) {
				throw new MigrationException( 'Packages contain password hashes. Keep them outside the WordPress directory.' );
			}
		}
		return $directory;
	}

	/**
	 * Create a work directory.
	 *
	 * @param string $location Existing directory.
	 * @return self Work directory.
	 * @throws MigrationException When it cannot be created.
	 */
	public static function create( $location ) {
		$path = $location . '/siteconvoy-work-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! @mkdir( $path, 0700 ) || ! chmod( $path, 0700 ) ) {
			throw new MigrationException( sprintf( 'Could not create a work directory in %s.', $location ) );
		}
		return new self( $path );
	}

	/**
	 * Get the directory path.
	 *
	 * @return string Path.
	 */
	public function path() {
		return $this->path;
	}

	/**
	 * Remove the directory and everything in it.
	 */
	public function remove() {
		self::remove_tree( $this->path );
	}

	/**
	 * Remove a directory tree without following links.
	 *
	 * @param string $path Directory.
	 * @return bool True when nothing is left.
	 */
	public static function remove_tree( $path ) {
		// phpcs:disable WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged
		if ( is_link( $path ) || ! is_dir( $path ) ) {
			return ! file_exists( $path ) || @unlink( $path );
		}
		foreach ( array_diff( (array) scandir( $path ), array( '.', '..' ) ) as $name ) {
			self::remove_tree( $path . '/' . $name );
		}
		return @rmdir( $path );
		// phpcs:enable WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged
	}
}
