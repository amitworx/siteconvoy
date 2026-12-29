<?php
/**
 * Subsite Exporter.
 *
 * @package SiteConvoy
 */

namespace SiteConvoy\Migration;

// Exception messages are printed in a terminal, where HTML escaping would garble them.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

use InvalidArgumentException;
use SiteConvoy\Contracts\MigrationMode;
use SiteConvoy\Package\PackageArchiveWriter;
use SiteConvoy\Package\PackageManifest;
use SiteConvoy\Package\PackageManifestValidator;
use SiteConvoy\Planning\MigrationScopePlanner;

// Direct access protection.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SubsiteExporter
 *
 * Writes one site of a network to a package that StandaloneImporter can import.
 * Reads the source site only; it never changes it.
 */
class SubsiteExporter {

	/**
	 * User columns that exist on a standalone site.
	 *
	 * @var array<int, string>
	 */
	const USER_COLUMNS = array( 'ID', 'user_login', 'user_pass', 'user_nicename', 'user_email', 'user_url', 'user_registered', 'user_activation_key', 'user_status', 'display_name' );

	/**
	 * User meta that belongs to a login on the source network and must not travel.
	 *
	 * @var array<int, string>
	 */
	const PRIVATE_USER_META = array( 'session_tokens', '_application_passwords', 'primary_blog', 'source_domain' );

	/**
	 * User meta WordPress stores once per site, without the table prefix.
	 *
	 * @var array<int, string>
	 */
	const SITE_USER_META = array( 'capabilities', 'user_level', 'user-settings', 'user-settings-time', 'dashboard_quick_press_last_post_id', 'media_library_mode', 'persisted_preferences' );

	/**
	 * Receives progress messages.
	 *
	 * @var callable
	 */
	private $log;

	/**
	 * Constructor.
	 *
	 * @param callable|null $log Receives progress messages.
	 */
	public function __construct( $log = null ) {
		$this->log = null !== $log ? $log : function () {};
	}

	/**
	 * Export a site.
	 *
	 * @param int                  $site_id Site ID.
	 * @param string               $output  Absolute path of the package to create.
	 * @param array<string, mixed> $options include_tables and skip_tables: lists of custom table names, or array( 'all' ).
	 *                                      allow_incomplete: whether to continue when files are missing or cannot be packaged.
	 * @return array{path: string, sha256: string, size: int, tables: int, users: int, files: int, notices: array<int, string>} Summary.
	 * @throws MigrationException When the site cannot be exported.
	 */
	public function export( $site_id, $output, array $options = array() ) {
		global $wpdb;

		$options += array(
			'include_tables'   => array(),
			'skip_tables'      => array(),
			'allow_incomplete' => false,
		);

		$directory = WorkDirectory::private_location( $output );
		if ( file_exists( $output ) || is_link( $output ) ) {
			throw new MigrationException( 'The output file already exists.' );
		}

		if ( ! str_starts_with( (string) $wpdb->charset, 'utf8' ) ) {
			throw new MigrationException( sprintf( 'DB_CHARSET is "%s". Only utf8 and utf8mb4 sites can be exported.', $wpdb->charset ) );
		}

		$plan    = ( new MigrationScopePlanner() )->plan( MigrationMode::SUBSITE_TO_STANDALONE, $site_id );
		$notices = $this->check_plan( $plan );
		$prefix  = $wpdb->get_blog_prefix( $site_id );
		$tables  = $this->select_tables( $plan, $prefix, $options );

		$work = WorkDirectory::create( $directory );
		switch_to_blog( $site_id );
		try {
			// One snapshot keeps posts, meta and users consistent while visitors use the site.
			$wpdb->query( 'START TRANSACTION WITH CONSISTENT SNAPSHOT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$sources = array();
			foreach ( $tables as $logical => $table ) {
				call_user_func( $this->log, sprintf( 'Exporting table %s', $table ) );
				$path = $work->path() . '/' . $logical . '.jsonl';
				$this->export_table( $table, $path );
				$sources[ 'database/' . $logical . '.jsonl' ] = $path;
			}
			call_user_func( $this->log, 'Exporting users' );
			$users                              = $this->export_users( $prefix, $work->path() );
			$sources['database/users.jsonl']    = $work->path() . '/users.jsonl';
			$sources['database/usermeta.jsonl'] = $work->path() . '/usermeta.jsonl';

			$uploads = wp_upload_dir( null, false );
			$media   = $this->find_uploads( $uploads['basedir'], $site_id );
			$missing = $this->find_missing_media( $media['files'] );
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

			$notices = array_merge( $notices, $this->describe_media_problems( $media, $missing, ! empty( $options['allow_incomplete'] ) ) );

			$details                     = $this->describe_site( $site_id, $uploads['baseurl'] );
			$details['skipped_files']    = array_merge( $media['policy'], $media['unsupported'] );
			$details['missing_media']    = $missing;
			$sources['assets/site.json'] = $work->path() . '/site.json';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			if ( false === file_put_contents( $sources['assets/site.json'], (string) wp_json_encode( $details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) ) ) {
				throw new MigrationException( 'Could not write site details to the work directory.' );
			}
			$sources += $media['files'];

			$source = array(
				'is_multisite' => true,
				'network_id'   => get_current_network_id(),
				'site_id'      => $site_id,
				'base_prefix'  => $wpdb->base_prefix,
				'blog_prefix'  => $prefix,
				'site_url'     => untrailingslashit( (string) get_option( 'siteurl' ) ),
				'home_url'     => untrailingslashit( (string) get_option( 'home' ) ),
				'wp_version'   => wp_get_wp_version(),
				'php_version'  => PHP_VERSION,
				'charset'      => (string) $wpdb->charset,
				'collate'      => (string) $wpdb->collate,
			);
		} finally {
			restore_current_blog();
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( ! isset( $source ) ) {
				$work->remove();
			}
		}

		try {
			call_user_func( $this->log, sprintf( 'Packaging %d files', count( $sources ) ) );
			$tables['users']    = $wpdb->users;
			$tables['usermeta'] = $wpdb->usermeta;
			$result             = $this->write_package( $source, $tables, $sources, $output, $work->path() );
		} finally {
			$work->remove();
		}

		return array(
			'path'    => $output,
			'sha256'  => $result->get_archive_sha256(),
			'size'    => $result->get_archive_size(),
			'tables'  => count( $tables ),
			'users'   => $users,
			'files'   => count( $media['files'] ),
			'notices' => $notices,
		);
	}

	/**
	 * Stop on blocking preflight findings and return the rest as notices.
	 *
	 * @param \SiteConvoy\Contracts\MigrationPlan $plan Plan.
	 * @return array<int, string> Notices.
	 * @throws MigrationException When the plan is blocked.
	 */
	private function check_plan( $plan ) {
		$blockers = array();
		$notices  = array();
		foreach ( $plan->get_preflight_report()->get_findings() as $finding ) {
			if ( $finding->is_blocker() ) {
				$blockers[] = $finding->get_message();
			} elseif ( ! in_array( $finding->get_id(), array( 'SC_TARGET_UNVERIFIED', 'SC_UNKNOWN_CUSTOM_TABLES_DETECTED', 'SC_MAIN_SITE_SHARED_PREFIX_ISOLATION' ), true ) ) {
				$notices[] = $finding->get_message();
			}
		}
		if ( 'unauthorized' === $plan->get_status() ) {
			throw new MigrationException( 'Exporting needs a network administrator. Add --user=<login> with a super admin account.' );
		}
		if ( $blockers || 'needs_review' !== $plan->get_status() ) {
			throw new MigrationException( implode( ' ', $blockers ? $blockers : array( 'The site cannot be exported.' ) ) );
		}
		$media = $plan->get_dependencies()['media'];
		if ( 'standard' !== $media['layout'] || ! empty( $media['ms_files_rewriting'] ) ) {
			throw new MigrationException( 'This network stores uploads in the old blogs.dir layout, which is not supported yet.' );
		}
		return $notices;
	}

	/**
	 * Choose the tables to export.
	 *
	 * Every custom table with the site's prefix needs a decision, because a prefix alone
	 * does not prove which plugin or site owns a table.
	 *
	 * @param \SiteConvoy\Contracts\MigrationPlan $plan    Plan.
	 * @param string                              $prefix  Table prefix of the site.
	 * @param array<string, mixed>                $options Export options.
	 * @return array<string, string> Map of name without prefix to table name.
	 * @throws MigrationException When a table is undecided or unsupported.
	 */
	private function select_tables( $plan, $prefix, array $options ) {
		global $wpdb;
		$groups = $plan->get_tables();
		$tables = array();
		foreach ( $groups['blog'] as $table ) {
			$tables[ $table['logical_name'] ] = $table['table_name'];
		}

		$owned = array();
		foreach ( $groups['unresolved'] as $table ) {
			$name = $table['table_name'];
			if ( str_starts_with( $name, $prefix ) && 'sitecategories' !== $table['logical_name'] && 'legacy_multisite' !== $table['scope'] ) {
				// On the main site the prefix also matches the tables of every other site.
				if ( $prefix !== $wpdb->base_prefix || ! preg_match( '/^\d+_/', substr( $name, strlen( $prefix ) ) ) ) {
					$owned[] = $name;
				}
			}
		}

		$include = (array) $options['include_tables'];
		$skip    = (array) $options['skip_tables'];
		$unknown = array_diff( array_merge( $include, $skip ), $owned, array( 'all' ) );
		if ( $unknown ) {
			throw new MigrationException( sprintf( 'Not a custom table of this site: %s.', implode( ', ', $unknown ) ) );
		}
		$undecided = array();
		foreach ( $owned as $name ) {
			if ( in_array( $name, $skip, true ) || ( array( 'all' ) === $skip && ! in_array( $name, $include, true ) ) ) {
				continue;
			}
			if ( ! in_array( $name, $include, true ) && ! in_array( 'all', $include, true ) ) {
				$undecided[] = $name;
				continue;
			}
			$tables[ substr( $name, strlen( $prefix ) ) ] = $name;
		}
		if ( $undecided ) {
			throw new MigrationException( sprintf( 'Decide what to do with these plugin tables: %s. Use --include-tables=<names> or --skip-tables=<names>, with "all" for every table.', implode( ', ', $undecided ) ) );
		}

		$seen = array();
		foreach ( $tables as $logical => $table ) {
			$logical = (string) $logical;
			if ( in_array( strtolower( $logical ), array( 'users', 'usermeta' ), true )
				|| isset( $seen[ strtolower( $logical ) ] )
				|| ! PackageManifestValidator::validate_path( 'database/' . $logical . '.jsonl' )['valid']
				|| ! preg_match( '/^[A-Za-z0-9_$-]+$/D', $logical )
			) {
				throw new MigrationException( sprintf( 'Table %s has a name that cannot be packaged.', $table ) );
			}
			$seen[ strtolower( $logical ) ] = true;
			$reason                         = TableFile::unsupported_reason( $this->create_statement( $table ) );
			if ( '' !== $reason ) {
				throw new MigrationException( sprintf( 'Table %s cannot be exported because %s.', $table, $reason ) );
			}
		}
		return $tables;
	}

	/**
	 * Get a table definition.
	 *
	 * @param string $table Table name.
	 * @return string CREATE TABLE statement.
	 */
	private function create_statement( $table ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (string) $wpdb->get_var( "SHOW CREATE TABLE `{$table}`", 1 );
	}

	/**
	 * Export one table.
	 *
	 * @param string $table Table name.
	 * @param string $path  File to create.
	 */
	private function export_table( $table, $path ) {
		global $wpdb;
		$columns     = array();
		$expressions = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( $wpdb->get_results( "SHOW COLUMNS FROM `{$table}`" ) as $column ) {
			// The database computes generated columns itself and refuses values for them.
			if ( preg_match( '/\b(?:VIRTUAL|STORED|PERSISTENT)\b/i', $column->Extra ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				continue;
			}
			$name          = $column->Field; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			$columns[]     = $name;
			$expressions[] = str_starts_with( strtolower( $column->Type ), 'bit' ) ? "CAST(`{$name}` AS UNSIGNED)" : "`{$name}`"; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		}
		TableFile::write(
			$path,
			$columns,
			$this->create_statement( $table ),
			$this->stream_rows( 'SELECT ' . implode( ', ', $expressions ) . " FROM `{$table}`" )
		);
	}

	/**
	 * Export accounts that have a role on the site or wrote something there.
	 *
	 * @param string $prefix    Table prefix of the site.
	 * @param string $directory Directory for the files.
	 * @return int Number of users.
	 */
	private function export_users( $prefix, $directory ) {
		global $wpdb;
		$members = $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			"SELECT user_id AS id FROM `{$wpdb->usermeta}` WHERE meta_key = %s UNION SELECT post_author FROM `{$prefix}posts` UNION SELECT user_id FROM `{$prefix}comments`",
			$prefix . 'capabilities'
		);
		$columns = implode( ', ', array_map( fn( $column ) => 'user_activation_key' === $column ? "''" : 'u.' . $column, self::USER_COLUMNS ) );

		$count = TableFile::write(
			$directory . '/users.jsonl',
			self::USER_COLUMNS,
			null,
			$this->stream_rows( "SELECT {$columns} FROM `{$wpdb->users}` u INNER JOIN ({$members}) m ON m.id = u.ID ORDER BY u.ID" )
		);
		TableFile::write(
			$directory . '/usermeta.jsonl',
			array( 'user_id', 'meta_key', 'meta_value' ), // phpcs:ignore WordPress.DB.SlowDBQuery
			null,
			$this->filter_user_meta(
				$this->stream_rows( "SELECT t.user_id, t.meta_key, t.meta_value FROM `{$wpdb->usermeta}` t INNER JOIN ({$members}) m ON m.id = t.user_id ORDER BY t.umeta_id" ),
				$prefix,
				$wpdb->base_prefix
			)
		);
		return $count;
	}

	/**
	 * Leave out login secrets and everything that belongs to other sites of the network.
	 *
	 * @param iterable $rows        Rows of user ID, key and value.
	 * @param string   $prefix      Table prefix of the site.
	 * @param string   $base_prefix Table prefix of the network.
	 * @return \Generator Rows.
	 */
	private function filter_user_meta( $rows, $prefix, $base_prefix ) {
		$site_keys = array();
		foreach ( self::SITE_USER_META as $key ) {
			$site_keys[ $base_prefix . $key ] = true;
		}
		$other_site = '/^' . preg_quote( $base_prefix, '/' ) . '\d+_/';
		foreach ( $rows as $row ) {
			$key = (string) $row[1];
			if ( in_array( $key, self::PRIVATE_USER_META, true ) ) {
				continue;
			}
			if ( $prefix === $base_prefix ) {
				if ( preg_match( $other_site, $key ) ) {
					continue;
				}
			} elseif ( ! str_starts_with( $key, $prefix ) && ( isset( $site_keys[ $key ] ) || preg_match( $other_site, $key ) ) ) {
				continue;
			}
			yield $row;
		}
	}

	/**
	 * Read a query result one row at a time.
	 *
	 * The wpdb class always loads the whole result into memory, which large tables do not allow.
	 *
	 * @param string $sql Query without user input.
	 * @return \Generator<int, array<int, string|null>> Rows.
	 * @throws MigrationException When the query fails.
	 */
	private function stream_rows( $sql ) {
		global $wpdb;
		// phpcs:disable WordPress.DB.RestrictedFunctions
		if ( ! $wpdb->dbh instanceof \mysqli ) {
			throw new MigrationException( 'Exporting needs a direct MySQL connection. A database drop-in on this site prevents that.' );
		}
		$sql    = $wpdb->remove_placeholder_escape( $sql );
		$result = mysqli_query( $wpdb->dbh, $sql, MYSQLI_USE_RESULT );
		if ( ! $result instanceof \mysqli_result ) {
			throw new MigrationException( 'A database table could not be read: ' . mysqli_error( $wpdb->dbh ) );
		}
		try {
			// phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition, WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			while ( $row = mysqli_fetch_row( $result ) ) {
				yield $row;
			}
			if ( mysqli_errno( $wpdb->dbh ) ) {
				throw new MigrationException( 'Reading a database table stopped early: ' . mysqli_error( $wpdb->dbh ) );
			}
		} finally {
			mysqli_free_result( $result );
		}
		// phpcs:enable WordPress.DB.RestrictedFunctions
	}

	/**
	 * Find the files in the site's uploads directory.
	 *
	 * @param string $directory Uploads directory.
	 * @param int    $site_id   Site ID.
	 * @return array{files: array<string, string>, policy: array<int, string>, unsupported: array<int, string>} Package path to
	 *         file path, files that are never packaged, and files that cannot be packaged.
	 */
	private function find_uploads( $directory, $site_id ) {
		$found   = array(
			'files'       => array(),
			'policy'      => array(),
			'unsupported' => array(),
		);
		$root    = realpath( $directory );
		$pending = false === $root ? array() : array( '' );
		$keys    = array();
		while ( $pending ) {
			$relative = array_pop( $pending );
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$names = @scandir( $root . '/' . $relative );
			if ( false === $names ) {
				$found['unsupported'][] = $relative . '/';
				continue;
			}
			foreach ( array_diff( $names, array( '.', '..' ) ) as $name ) {
				$path = '' === $relative ? $name : $relative . '/' . $name;
				if ( 'sites' === $path && is_main_site( $site_id ) ) {
					continue;
				}
				$file = $root . '/' . $path;
				if ( is_dir( $file ) && ! is_link( $file ) ) {
					$pending[] = $path;
				} elseif ( in_array( strtolower( $name ), PackageManifestValidator::PROHIBITED_NAMES, true ) ) {
					$found['policy'][] = $path;
				} elseif ( is_link( $file ) || ! is_file( $file ) || ! is_readable( $file ) || ! PackageManifestValidator::validate_path( 'uploads/' . $path )['valid'] ) {
					$found['unsupported'][] = $path;
				} else {
					$key = PackageManifest::collision_key( $path );
					if ( isset( $keys[ $key ] ) ) {
						$found['unsupported'][] = $path;
						continue;
					}
					$keys[ $key ]                         = true;
					$found['files'][ 'uploads/' . $path ] = $file;
				}
			}
		}
		return $found;
	}

	/**
	 * Find attachments whose original file is not in the uploads directory.
	 *
	 * @param array<string, string> $files Package path to file path.
	 * @return array<int, string> Missing paths.
	 */
	private function find_missing_media( array $files ) {
		global $wpdb;
		$missing = array();
		$rows    = $this->stream_rows( "SELECT m.meta_value FROM `{$wpdb->postmeta}` m INNER JOIN `{$wpdb->posts}` p ON p.ID = m.post_id WHERE p.post_type = 'attachment' AND m.meta_key = '_wp_attached_file'" );
		foreach ( $rows as $row ) {
			if ( '' !== (string) $row[0] && ! isset( $files[ 'uploads/' . $row[0] ] ) ) {
				$missing[] = (string) $row[0];
			}
		}
		return $missing;
	}

	/**
	 * Turn media problems into notices, or stop when the package would be incomplete.
	 *
	 * @param array<string, array<mixed>> $media            Result of find_uploads().
	 * @param array<int, string>          $missing          Attachments without a file.
	 * @param bool                        $allow_incomplete Whether to continue.
	 * @return array<int, string> Notices.
	 * @throws MigrationException When files are missing and that was not allowed.
	 */
	private function describe_media_problems( array $media, array $missing, $allow_incomplete ) {
		$list    = fn( $paths ) => implode( ', ', array_slice( $paths, 0, 5 ) ) . ( count( $paths ) > 5 ? sprintf( ' and %d more', count( $paths ) - 5 ) : '' );
		$notices = array();
		if ( $media['policy'] ) {
			$notices[] = sprintf( 'Server configuration files are never packaged: %s.', $list( $media['policy'] ) );
		}
		$problems = array();
		if ( $media['unsupported'] ) {
			$problems[] = sprintf( 'These uploads are links, unreadable, or have names that do not work on every server: %s.', $list( $media['unsupported'] ) );
		}
		$missing = array_values( array_diff( $missing, $media['unsupported'] ) );
		if ( $missing ) {
			$problems[] = sprintf( 'These media library files are not on this server: %s.', $list( $missing ) );
		}
		if ( $problems && ! $allow_incomplete ) {
			throw new MigrationException( implode( ' ', $problems ) . ' Fix this, or use --allow-incomplete to leave them out.' );
		}
		return array_merge( $notices, $problems );
	}

	/**
	 * Describe the code the site needs and the URLs it uses.
	 *
	 * @param int    $site_id     Site ID, which must be the current site.
	 * @param string $uploads_url Uploads URL as WordPress reports it.
	 * @return array<string, mixed> Details.
	 */
	private function describe_site( $site_id, $uploads_url ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$installed = get_plugins();
		$plugins   = array();
		$network   = array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) );
		foreach ( array_unique( array_merge( (array) get_option( 'active_plugins', array() ), $network ) ) as $file ) {
			if ( plugin_basename( SITECONVOY_FILE ) === $file ) {
				continue;
			}
			$plugins[] = array(
				'file'    => $file,
				'name'    => isset( $installed[ $file ] ) ? $installed[ $file ]['Name'] : $file,
				'version' => isset( $installed[ $file ] ) ? $installed[ $file ]['Version'] : '',
			);
		}

		$themes = array();
		foreach ( array_unique( array( get_option( 'stylesheet' ), get_option( 'template' ) ) ) as $slug ) {
			$themes[] = array(
				'slug'    => $slug,
				'version' => (string) wp_get_theme( $slug )->get( 'Version' ),
			);
		}

		// Uploads can be linked below the site's own address or below the network's.
		$upload_urls = array( $uploads_url );
		$other_sites = array();
		if ( is_main_site( $site_id ) ) {
			$other_sites[] = $uploads_url . '/sites';
			foreach ( get_sites(
				array(
					'number'       => 0,
					'site__not_in' => array( $site_id ),
				)
			) as $site ) {
				$other_sites[] = 'https://' . untrailingslashit( $site->domain . $site->path );
			}
		} else {
			foreach ( array( get_option( 'siteurl' ), network_site_url() ) as $url ) {
				$upload_urls[] = untrailingslashit( $url ) . '/wp-content/uploads/sites/' . $site_id;
			}
		}

		return array(
			// A site without its own language uses the network's.
			'language'        => (string) get_option( 'WPLANG', get_site_option( 'WPLANG', '' ) ),
			'stylesheet'      => get_option( 'stylesheet' ),
			'template'        => get_option( 'template' ),
			'themes'          => $themes,
			'plugins'         => $plugins,
			'mu_plugins'      => array_keys( get_mu_plugins() ),
			'dropins'         => array_keys( get_dropins() ),
			'upload_urls'     => array_values( array_unique( $upload_urls ) ),
			'other_site_urls' => $other_sites,
		);
	}

	/**
	 * Write the package.
	 *
	 * @param array<string, mixed>  $source    Manifest source details.
	 * @param array<string, string> $tables    Exported tables.
	 * @param array<string, string> $sources   Package path to file path.
	 * @param string                $output    Package to create.
	 * @param string                $directory Work directory.
	 * @return \SiteConvoy\Package\PackageArchiveWriterResult Result.
	 * @throws MigrationException When the package cannot be written.
	 */
	private function write_package( array $source, array $tables, array $sources, $output, $directory ) {
		$entries = array();
		$total   = 0;
		foreach ( $sources as $path => $file ) {
			$size = filesize( $file );
			$hash = hash_file( 'sha256', $file );
			if ( false === $size || false === $hash ) {
				throw new MigrationException( sprintf( 'Could not read %s.', $path ) );
			}
			$entries[] = array(
				'path'   => $path,
				'size'   => $size,
				'sha256' => $hash,
			);
			$total    += $size;
		}

		// The writer copies every file before it builds the archive.
		$free = disk_free_space( $directory );
		if ( false !== $free && $free < 2 * $total ) {
			throw new MigrationException( sprintf( 'Not enough disk space next to the output file: %s needed, %s free.', size_format( 2 * $total ), size_format( $free ) ) );
		}

		try {
			$manifest = new PackageManifest(
				MigrationMode::SUBSITE_TO_STANDALONE,
				$source,
				$entries,
				array(
					'generated_at'   => time(),
					'plugin_version' => SITECONVOY_VERSION,
					'tables'         => array_values( $tables ),
				)
			);
		} catch ( InvalidArgumentException $e ) {
			throw new MigrationException( 'The site cannot be described in a package: ' . $e->getMessage() );
		}

		$result = ( new PackageArchiveWriter() )->write( $manifest, $sources, $output, $directory . '/staging' );
		if ( ! $result->is_success() ) {
			$error = $result->get_errors()[0];
			throw new MigrationException( sprintf( '%s (%s) Files may have changed during the export; try again.', $error['message'], $error['code'] ) );
		}
		return $result;
	}
}
