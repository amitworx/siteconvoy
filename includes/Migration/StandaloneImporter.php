<?php
/**
 * Standalone Importer.
 *
 * @package SiteConvoy
 */

namespace SiteConvoy\Migration;

// Exception messages are printed in a terminal, where HTML escaping would garble them.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

use SiteConvoy\Contracts\MigrationMode;
use SiteConvoy\Package\PackageArchiveStager;

// Direct access protection.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class StandaloneImporter
 *
 * Replaces the content of a standalone site with a package from SubsiteExporter. Everything
 * is loaded under temporary names first, so the site only changes in the final switch.
 */
class StandaloneImporter {

	/**
	 * Receives progress messages.
	 *
	 * @var callable
	 */
	private $log;

	/**
	 * Options that must not come from the source site.
	 *
	 * @var string
	 */
	const SKIPPED_OPTIONS = '/^(?:_transient_|_site_transient_|rewrite_rules$|siteconvoy_)/';

	/**
	 * Constructor.
	 *
	 * @param callable|null $log Receives progress messages.
	 */
	public function __construct( $log = null ) {
		$this->log = null !== $log ? $log : function () {};
	}

	/**
	 * Import a package.
	 *
	 * @param string               $package Absolute path of the package.
	 * @param string               $sha256  Expected SHA-256 of the package.
	 * @param array<string, mixed> $options drop_operator: do not keep the current user's account.
	 *                                      allow_missing_code: import although a theme or plugin is not installed.
	 *                                      work_dir: private directory to unpack in, by default next to the package.
	 *                                      confirm: callable that receives a summary and returns whether to go on.
	 * @return array{id: string, tables: int, users: int, files: int, notices: array<int, string>} Summary.
	 * @throws MigrationException When the package cannot be imported. The site is then unchanged.
	 */
	public function import( $package, $sha256, array $options = array() ) {
		global $wpdb;
		$options += array(
			'drop_operator'      => false,
			'allow_missing_code' => false,
			'work_dir'           => '',
			'confirm'            => '__return_true',
		);

		if ( is_multisite() ) {
			throw new MigrationException( 'This is a multisite network. The package can only be imported into a standalone site.' );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			throw new MigrationException( 'Importing needs an administrator. Add --user=<login>.' );
		}
		if ( $wpdb->users !== $wpdb->prefix . 'users' || $wpdb->usermeta !== $wpdb->prefix . 'usermeta' ) {
			throw new MigrationException( 'This site shares its user tables with another site, which is not supported.' );
		}
		$sha256  = strtolower( trim( $sha256 ) );
		$uploads = wp_upload_dir( null, false );
		if ( is_link( $uploads['basedir'] ) ) {
			throw new MigrationException( 'The uploads directory of this site is a link, which is not supported.' );
		}
		$directory = WorkDirectory::private_location( $package );
		if ( '' !== $options['work_dir'] ) {
			$directory = WorkDirectory::private_location( untrailingslashit( $options['work_dir'] ) . '/work' );
		}

		$lock = 'siteconvoy_' . md5( DB_NAME . $wpdb->prefix );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( '1' !== $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 0 )', $lock ) ) ) {
			throw new MigrationException( 'Another import is running on this site.' );
		}

		$id          = SiteBackup::create_id();
		$new_uploads = $uploads['basedir'] . '-scimp' . $id;
		$work        = null;
		$loader      = null;
		$tables      = array();
		try {
			$work = WorkDirectory::create( $directory );
			call_user_func( $this->log, 'Checking and unpacking the package' );
			$staged = ( new PackageArchiveStager() )->stage( $package, $work->path(), $sha256 );
			if ( ! $staged->is_success() ) {
				throw new MigrationException( sprintf( '%s (%s)', $staged->get_error_message(), $staged->get_error_code() ) );
			}
			$manifest = $staged->get_manifest();
			$source   = $manifest->get_source();
			$root     = $staged->get_staging_root();
			$details  = $this->read_details( $root );
			$found    = $this->find_tables( $manifest, $id );
			$files    = count( $manifest->get_entries() ) - count( $found ) - 1;
			$this->check_versions( $manifest );
			$notices = $this->check_code( $details, (bool) $options['allow_missing_code'] );

			$summary = array(
				'from'  => $source['home_url'],
				'to'    => untrailingslashit( get_option( 'home' ) ),
				'files' => $files,
			);
			if ( ! call_user_func( $options['confirm'], $summary, $notices ) ) {
				throw new MigrationException( 'Cancelled. Nothing was changed.' );
			}

			$replacer  = $this->create_replacer( $source, $details, $uploads['baseurl'] );
			$overrides = $this->option_overrides( $details );
			$loader    = new TableLoader();
			foreach ( $found as $logical ) {
				$logical  = (string) $logical;
				$tables[] = $logical;
				if ( in_array( $logical, array( 'users', 'usermeta' ), true ) ) {
					continue;
				}
				call_user_func( $this->log, sprintf( 'Loading table %s', $wpdb->prefix . $logical ) );
				$path   = $root . '/database/' . $logical . '.jsonl';
				$header = TableFile::read_header( $path );
				$rows   = $this->replace_urls( TableFile::read_rows( $path ), $header['columns'], $replacer, 'posts' === $logical ? array( 'guid' ) : array() );
				$table  = SiteBackup::import_table( $id, $logical );
				$loader->create( $table, (string) $header['create'] );
				if ( 'options' === $logical ) {
					// Added options get new IDs, so they are loaded without their old ones.
					$header['columns'] = $this->require_columns( $header['columns'], array( 'option_id', 'option_name', 'option_value', 'autoload' ) );
					$rows              = $this->prepare_options( $rows, $source['blog_prefix'], $overrides );
				}
				$loader->load( $table, $header['columns'], $rows );
			}
			call_user_func( $this->log, 'Loading users' );
			$users = $this->load_users( $loader, $root, $id, $source['blog_prefix'], $replacer, (bool) $options['drop_operator'] );

			call_user_func( $this->log, sprintf( 'Copying %d uploads', $files ) );
			$this->place_uploads( $root . '/uploads', $new_uploads, $uploads['basedir'] );

			SiteBackup::switch_to_import( $id, $tables, $new_uploads, $uploads['basedir'] );
			$switched = true;
		} finally {
			if ( $loader ) {
				$loader->close();
			}
			if ( ! isset( $switched ) ) {
				$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				SiteBackup::drop_tables( array_map( fn( $logical ) => SiteBackup::import_table( $id, $logical ), $tables ) );
				WorkDirectory::remove_tree( $new_uploads );
			}
			if ( $work ) {
				$work->remove();
			}
			$wpdb->query( $wpdb->prepare( 'DO RELEASE_LOCK( %s )', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}

		return array(
			'id'      => $id,
			'tables'  => count( $tables ),
			'users'   => $users,
			'files'   => $files,
			'notices' => $notices,
		);
	}

	/**
	 * Read assets/site.json.
	 *
	 * @param string $root Unpacked package.
	 * @return array<string, mixed> Details.
	 * @throws MigrationException When it is missing or invalid.
	 */
	private function read_details( $root ) {
		$path    = $root . '/assets/site.json';
		$details = is_file( $path ) ? json_decode( (string) file_get_contents( $path ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		foreach ( array( 'themes', 'plugins', 'mu_plugins', 'dropins', 'upload_urls', 'other_site_urls' ) as $key ) {
			if ( ! is_array( $details ) || ! isset( $details[ $key ] ) || ! is_array( $details[ $key ] ) ) {
				throw new MigrationException( 'The package has no valid site details.' );
			}
		}
		return $details;
	}

	/**
	 * Find the tables in a package.
	 *
	 * @param \SiteConvoy\Package\PackageManifest $manifest Manifest.
	 * @param string                              $id       Import ID.
	 * @return array<int, string> Table names without prefix.
	 * @throws MigrationException When a table is missing or has an unusable name.
	 */
	private function find_tables( $manifest, $id ) {
		global $wpdb;
		if ( MigrationMode::SUBSITE_TO_STANDALONE !== $manifest->get_mode() ) {
			throw new MigrationException( 'This package was not made for a standalone site.' );
		}
		$tables = array();
		foreach ( $manifest->get_entries() as $entry ) {
			if ( ! str_starts_with( $entry['path'], 'database/' ) ) {
				continue;
			}
			if ( ! preg_match( '~^database/([A-Za-z0-9_$-]+)\.jsonl$~D', $entry['path'], $match ) ) {
				throw new MigrationException( 'The package has an unknown database file.' );
			}
			if ( strlen( SiteBackup::import_table( $id, $match[1] ) ) > 64 ) {
				throw new MigrationException( sprintf( 'The name of table %s is too long to import with the prefix of this site.', $match[1] ) );
			}
			$tables[] = $match[1];
		}
		$missing = array_diff( array_merge( $wpdb->tables, array( 'users', 'usermeta' ) ), $tables );
		if ( $missing ) {
			throw new MigrationException( sprintf( 'The package has no data for: %s.', implode( ', ', $missing ) ) );
		}
		return $tables;
	}

	/**
	 * Check that this site can hold the data.
	 *
	 * @param \SiteConvoy\Package\PackageManifest $manifest Manifest.
	 * @throws MigrationException When it cannot.
	 */
	private function check_versions( $manifest ) {
		global $wpdb;
		$source = $manifest->get_source();
		if ( version_compare( wp_get_wp_version(), $source['wp_version'], '<' ) ) {
			throw new MigrationException( sprintf( 'The package is from WordPress %s and this site runs %s. Update WordPress first.', $source['wp_version'], wp_get_wp_version() ) );
		}
		if ( 'utf8mb4' !== $wpdb->charset && $source['charset'] !== $wpdb->charset ) {
			throw new MigrationException( sprintf( 'The package uses %s and this site uses %s, which cannot store all of its text.', $source['charset'], $wpdb->charset ) );
		}
	}

	/**
	 * Check that the themes and plugins of the package are installed here.
	 *
	 * @param array<string, mixed> $details       Site details.
	 * @param bool                 $allow_missing Whether to go on when something is missing.
	 * @return array<int, string> Notices.
	 * @throws MigrationException When something is missing.
	 */
	private function check_code( array $details, $allow_missing ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$installed = get_plugins();
		$missing   = array();
		$notices   = array();
		foreach ( $details['themes'] as $theme ) {
			$local = wp_get_theme( $theme['slug'] );
			if ( ! $local->exists() ) {
				$missing[] = 'theme ' . $theme['slug'];
			} elseif ( version_compare( (string) $local->get( 'Version' ), $theme['version'], '<' ) ) {
				$notices[] = sprintf( 'Theme %s is older here (%s) than on the source site (%s).', $theme['slug'], $local->get( 'Version' ), $theme['version'] );
			}
		}
		foreach ( $details['plugins'] as $plugin ) {
			if ( ! isset( $installed[ $plugin['file'] ] ) ) {
				$missing[] = sprintf( 'plugin %s (%s)', $plugin['name'], $plugin['file'] );
			} elseif ( version_compare( $installed[ $plugin['file'] ]['Version'], $plugin['version'], '<' ) ) {
				$notices[] = sprintf( 'Plugin %s is older here (%s) than on the source site (%s).', $plugin['name'], $installed[ $plugin['file'] ]['Version'], $plugin['version'] );
			}
		}
		if ( $missing ) {
			$text = sprintf( 'Not installed on this site: %s.', implode( ', ', $missing ) );
			if ( ! $allow_missing ) {
				throw new MigrationException( $text . ' Install them first, or use --allow-missing-code to import without them.' );
			}
			$notices[] = $text;
		}
		$extra = array_merge( array_diff( $details['mu_plugins'], array_keys( get_mu_plugins() ) ), array_diff( $details['dropins'], array_keys( get_dropins() ) ) );
		if ( $extra ) {
			$notices[] = sprintf( 'The source network also runs these must-use plugins or drop-ins, which are not here: %s.', implode( ', ', $extra ) );
		}
		return $notices;
	}

	/**
	 * Create the URL replacer.
	 *
	 * @param array<string, mixed> $source      Manifest source details.
	 * @param array<string, mixed> $details     Site details.
	 * @param string               $uploads_url Uploads URL of this site.
	 * @return UrlReplacer Replacer.
	 */
	private function create_replacer( array $source, array $details, $uploads_url ) {
		$site_url = untrailingslashit( $source['site_url'] );
		$map      = array(
			$site_url                  => get_option( 'siteurl' ),
			$source['home_url']        => get_option( 'home' ),
			$site_url . '/wp-admin'    => untrailingslashit( get_option( 'siteurl' ) ) . '/wp-admin',
			$site_url . '/wp-includes' => untrailingslashit( get_option( 'siteurl' ) ) . '/wp-includes',
			$site_url . '/wp-content'  => content_url(),
		);
		foreach ( $details['upload_urls'] as $url ) {
			$map[ $url ] = $uploads_url;
		}
		return new UrlReplacer( $map, $details['other_site_urls'] );
	}

	/**
	 * Get the options that keep a value of this site or need a new one.
	 *
	 * @param array<string, mixed> $details Site details.
	 * @return array<string, string> Raw option values.
	 */
	private function option_overrides( array $details ) {
		$installed = get_plugins();
		$own       = plugin_basename( SITECONVOY_FILE );
		$plugins   = array_values( array_filter( array_column( $details['plugins'], 'file' ), fn( $file ) => isset( $installed[ $file ] ) ) );
		if ( in_array( $own, (array) get_option( 'active_plugins' ), true ) ) {
			$plugins[] = $own;
		}
		sort( $plugins );

		$has_theme = true;
		foreach ( $details['themes'] as $theme ) {
			$has_theme = $has_theme && wp_get_theme( $theme['slug'] )->exists();
		}
		return array(
			'siteurl'         => (string) get_option( 'siteurl' ),
			'home'            => (string) get_option( 'home' ),
			'upload_path'     => (string) get_option( 'upload_path' ),
			'upload_url_path' => (string) get_option( 'upload_url_path' ),
			'WPLANG'          => (string) $details['language'],
			'stylesheet'      => (string) ( $has_theme ? $details['stylesheet'] : get_option( 'stylesheet' ) ),
			'template'        => (string) ( $has_theme ? $details['template'] : get_option( 'template' ) ),
			'active_plugins'  => serialize( $plugins ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		);
	}

	/**
	 * Replace URLs in rows.
	 *
	 * @param iterable           $rows     Rows as lists of value and whether it is binary.
	 * @param array<int, string> $columns  Column names.
	 * @param UrlReplacer        $replacer Replacer.
	 * @param array<int, string> $skip     Columns to leave alone.
	 * @return \Generator Rows.
	 */
	private function replace_urls( $rows, array $columns, UrlReplacer $replacer, array $skip ) {
		$skip = array_keys( array_intersect( $columns, $skip ) );
		foreach ( $rows as $row ) {
			foreach ( $row as $index => list( $value, $is_binary ) ) {
				if ( null !== $value && ! $is_binary && ! in_array( $index, $skip, true ) ) {
					$row[ $index ][0] = $replacer->replace( $value );
				}
			}
			yield $row;
		}
	}

	/**
	 * Check that a file has exactly the expected columns, in order.
	 *
	 * @param array<int, string> $columns  Columns in the file.
	 * @param array<int, string> $expected Expected columns.
	 * @return array<int, string> The columns.
	 * @throws MigrationException When they differ.
	 */
	private function require_columns( array $columns, array $expected ) {
		if ( $columns !== $expected ) {
			throw new MigrationException( sprintf( 'A table in the package has other columns than expected: %s.', implode( ', ', $columns ) ) );
		}
		return $columns;
	}

	/**
	 * Adapt option rows to this site.
	 *
	 * @param iterable              $rows      Rows.
	 * @param string                $prefix    Table prefix on the source site.
	 * @param array<string, string> $overrides Options with values for this site.
	 * @return \Generator Rows.
	 */
	private function prepare_options( $rows, $prefix, array $overrides ) {
		global $wpdb;
		$last_id = 0;
		foreach ( $rows as $row ) {
			$name    = (string) $row[1][0];
			$last_id = max( $last_id, (int) $row[0][0] );
			if ( preg_match( self::SKIPPED_OPTIONS, $name ) || isset( $overrides[ $name ] ) ) {
				continue;
			}
			if ( $prefix . 'user_roles' === $name ) {
				$row[1][0] = $wpdb->prefix . 'user_roles';
			}
			yield $row;
		}
		foreach ( $overrides as $name => $value ) {
			yield array( array( (string) ++$last_id, false ), array( $name, false ), array( $value, false ), array( 'yes', false ) );
		}
	}

	/**
	 * Load users and their meta, and keep the account that runs the import.
	 *
	 * @param TableLoader $loader        Loader.
	 * @param string      $root          Unpacked package.
	 * @param string      $id            Import ID.
	 * @param string      $prefix        Table prefix on the source site.
	 * @param UrlReplacer $replacer      Replacer.
	 * @param bool        $drop_operator Whether to leave out the current account.
	 * @return int Number of imported users.
	 * @throws MigrationException When accounts clash or nobody could administer the site.
	 */
	private function load_users( TableLoader $loader, $root, $id, $prefix, UrlReplacer $replacer, $drop_operator ) {
		global $wpdb;
		$users_path = $root . '/database/users.jsonl';
		$meta_path  = $root . '/database/usermeta.jsonl';
		$columns    = $this->require_columns( TableFile::read_header( $users_path )['columns'], SubsiteExporter::USER_COLUMNS );
		$meta       = $this->require_columns( TableFile::read_header( $meta_path )['columns'], array( 'user_id', 'meta_key', 'meta_value' ) );
		$operator   = wp_get_current_user();

		$last_id   = 0;
		$count     = 0;
		$nicenames = array();
		$clash     = '';
		foreach ( TableFile::read_rows( $users_path ) as $row ) {
			++$count;
			$last_id                                        = max( $last_id, (int) $row[0][0] );
			$nicenames[ strtolower( (string) $row[3][0] ) ] = true;
			if ( strtolower( (string) $row[1][0] ) === strtolower( $operator->user_login ) || ( '' !== $operator->user_email && strtolower( (string) $row[4][0] ) === strtolower( $operator->user_email ) ) ) {
				$clash = (string) $row[1][0];
			}
		}
		if ( $drop_operator ) {
			if ( ! $this->has_administrator( $meta_path, $prefix ) ) {
				throw new MigrationException( 'No account in the package is an administrator of the site, so your account must be kept. Run the import without --drop-operator.' );
			}
		} elseif ( '' !== $clash ) {
			throw new MigrationException( sprintf( 'Your account "%s" has the same login or email as the account "%s" in the package. Use --drop-operator to sign in with the account from the package afterwards, or --user=<login> to keep another administrator.', $operator->user_login, $clash ) );
		}

		$rows     = $this->replace_urls( TableFile::read_rows( $users_path ), $columns, $replacer, array_diff( $columns, array( 'user_url' ) ) );
		$new_meta = array();
		if ( ! $drop_operator ) {
			$account                  = array_map( fn( $column ) => (string) $operator->$column, array_combine( $columns, $columns ) );
			$account['ID']            = (string) ( $last_id + 1 );
			$account['user_nicename'] = isset( $nicenames[ strtolower( $account['user_nicename'] ) ] ) ? substr( $account['user_nicename'], 0, 38 ) . '-' . $id : $account['user_nicename'];
			$rows                     = $this->append( $rows, array( $account ) );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->usermeta} WHERE user_id = %d", $operator->ID ) ) as $item ) {
				if ( $wpdb->prefix . 'capabilities' !== $item->meta_key ) {
					$new_meta[] = array( $account['ID'], $item->meta_key, $item->meta_value );
				}
			}
			$new_meta[] = array( $account['ID'], $wpdb->prefix . 'capabilities', 'a:1:{s:13:"administrator";b:1;}' );
		}

		$loader->create_like( SiteBackup::import_table( $id, 'users' ), $wpdb->users );
		$loader->load( SiteBackup::import_table( $id, 'users' ), $columns, $rows );
		$loader->create_like( SiteBackup::import_table( $id, 'usermeta' ), $wpdb->usermeta );
		$rows = $this->rename_meta_keys( $this->replace_urls( TableFile::read_rows( $meta_path ), $meta, $replacer, array( 'user_id', 'meta_key' ) ), $prefix );
		$loader->load( SiteBackup::import_table( $id, 'usermeta' ), $meta, $this->append( $rows, $new_meta ) );
		return $count;
	}

	/**
	 * Check whether an account in the package is an administrator of the site.
	 *
	 * @param string $path   User meta file.
	 * @param string $prefix Table prefix on the source site.
	 * @return bool True when there is one.
	 */
	private function has_administrator( $path, $prefix ) {
		foreach ( TableFile::read_rows( $path ) as $row ) {
			if ( $prefix . 'capabilities' === $row[1][0] && str_contains( (string) $row[2][0], 's:13:"administrator";b:1;' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Give per-site user meta the prefix of this site.
	 *
	 * @param iterable $rows   Rows.
	 * @param string   $prefix Table prefix on the source site.
	 * @return \Generator Rows.
	 */
	private function rename_meta_keys( $rows, $prefix ) {
		global $wpdb;
		foreach ( $rows as $row ) {
			if ( str_starts_with( (string) $row[1][0], $prefix ) ) {
				$row[1][0] = $wpdb->prefix . substr( $row[1][0], strlen( $prefix ) );
			}
			yield $row;
		}
	}

	/**
	 * Add rows to the end of a row stream.
	 *
	 * @param iterable                       $rows  Rows as lists of value and whether it is binary.
	 * @param array<int, array<string|null>> $extra Rows as lists of values.
	 * @return \Generator Rows.
	 */
	private function append( $rows, array $extra ) {
		yield from $rows;
		foreach ( $extra as $row ) {
			yield array_map( fn( $value ) => array( $value, false ), array_values( $row ) );
		}
	}

	/**
	 * Move unpacked uploads next to the uploads directory and make them readable for the web server.
	 *
	 * @param string $from    Unpacked uploads. May be missing when the site has none.
	 * @param string $to      New directory.
	 * @param string $current Uploads directory of this site.
	 * @throws MigrationException When the files cannot be placed.
	 */
	private function place_uploads( $from, $to, $current ) {
		$model = is_dir( $current ) ? $current : WP_CONTENT_DIR;
		$mode  = fileperms( $model ) & 0777;
		// Files created by root would be read-only for the web server.
		$owner = function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ? array( fileowner( $model ), filegroup( $model ) ) : null;
		$this->copy_tree( $from, $to, $mode, $owner );
	}

	/**
	 * Move a directory tree, which may cross file systems.
	 *
	 * @param string                     $from  Source directory.
	 * @param string                     $to    New directory.
	 * @param int                        $mode  Permissions for directories. Files get the same without execution.
	 * @param array{0: int, 1: int}|null $owner Owner and group to set.
	 * @throws MigrationException When a file cannot be placed.
	 */
	private function copy_tree( $from, $to, $mode, $owner ) {
		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! @mkdir( $to, 0755 ) ) {
			throw new MigrationException( sprintf( 'Could not create %s. Check the permissions of its parent directory.', $to ) );
		}
		foreach ( is_dir( $from ) ? array_diff( scandir( $from ), array( '.', '..' ) ) : array() as $name ) {
			$source = $from . '/' . $name;
			$target = $to . '/' . $name;
			if ( is_dir( $source ) ) {
				$this->copy_tree( $source, $target, $mode, $owner );
				continue;
			}
			// PHP copies the file itself when the target is on another file system.
			if ( ! @rename( $source, $target ) || ! @chmod( $target, $mode & 0666 ) ) {
				throw new MigrationException( sprintf( 'Could not write %s. The disk may be full.', $target ) );
			}
			if ( $owner ) {
				@chown( $target, $owner[0] );
				@chgrp( $target, $owner[1] );
			}
		}
		if ( ! @chmod( $to, $mode ) ) {
			throw new MigrationException( sprintf( 'Could not set the permissions of %s.', $to ) );
		}
		if ( $owner ) {
			@chown( $to, $owner[0] );
			@chgrp( $to, $owner[1] );
		}
		// phpcs:enable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged
	}
}
