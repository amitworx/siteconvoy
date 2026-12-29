<?php
/**
 * Site Backup.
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
 * Class SiteBackup
 *
 * Puts imported tables and uploads in place of the current ones, keeps the replaced ones
 * under backup names, and can switch back or delete them.
 */
class SiteBackup {

	/**
	 * Option that describes a backup. It is written to the replaced options table, so it
	 * always travels with the backup it describes.
	 *
	 * @var string
	 */
	const RECORD_OPTION = 'siteconvoy_backup';

	/**
	 * Create an ID for a new import.
	 *
	 * @return string ID.
	 */
	public static function create_id() {
		return bin2hex( random_bytes( 4 ) );
	}

	/**
	 * Get the name an imported table has before it goes live.
	 *
	 * @param string $id      Import ID.
	 * @param string $logical Table name without prefix.
	 * @return string Table name.
	 */
	public static function import_table( $id, $logical ) {
		global $wpdb;
		return $wpdb->prefix . 'scimp' . $id . '_' . $logical;
	}

	/**
	 * Get the name a replaced table has in the backup.
	 *
	 * @param string $id      Import ID.
	 * @param string $logical Table name without prefix.
	 * @return string Table name.
	 */
	private static function backup_table( $id, $logical ) {
		global $wpdb;
		return $wpdb->prefix . 'scbak' . $id . '_' . $logical;
	}

	/**
	 * Put imported tables and uploads in place and keep the current ones.
	 *
	 * All tables change in one atomic statement. Uploads are switched back if that fails.
	 *
	 * @param string             $id          Import ID.
	 * @param array<int, string> $tables      Imported tables, without prefix.
	 * @param string             $new_uploads Directory with the imported uploads, next to the uploads directory.
	 * @param string             $uploads     Uploads directory.
	 * @throws MigrationException When nothing was changed because of an error.
	 */
	public static function switch_to_import( $id, array $tables, $new_uploads, $uploads ) {
		global $wpdb;
		$record  = array(
			'replaced'    => array(),
			'added'       => array(),
			'uploads'     => $uploads,
			'had_uploads' => is_dir( $uploads ),
		);
		$renames = array();
		foreach ( $tables as $logical ) {
			if ( self::table_exists( $wpdb->prefix . $logical ) ) {
				$record['replaced'][]                = $logical;
				$renames[ $wpdb->prefix . $logical ] = self::backup_table( $id, $logical );
			} else {
				$record['added'][] = $logical;
			}
			$renames[ self::import_table( $id, $logical ) ] = $wpdb->prefix . $logical;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$saved = $wpdb->replace(
			$wpdb->options,
			array(
				'option_name'  => self::RECORD_OPTION,
				'option_value' => wp_json_encode( $record ),
				'autoload'     => 'off',
			)
		);
		if ( ! $saved ) {
			throw new MigrationException( 'Could not record the backup in the database.' );
		}

		try {
			self::switch_directories( $new_uploads, $uploads, self::uploads_backup( $uploads, $id ) );
			try {
				self::rename_tables( $renames );
			} catch ( MigrationException $e ) {
				self::switch_directories( self::uploads_backup( $uploads, $id ), $uploads, $new_uploads );
				throw $e;
			}
		} catch ( MigrationException $e ) {
			$wpdb->delete( $wpdb->options, array( 'option_name' => self::RECORD_OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			throw $e;
		}
		wp_cache_flush();
	}

	/**
	 * Put the replaced site back and delete the imported one.
	 *
	 * @param string $id Import ID.
	 * @throws MigrationException When the site was not changed because of an error.
	 */
	public static function rollback( $id ) {
		global $wpdb;
		$record  = self::read( $id );
		$renames = array();
		$discard = array();
		foreach ( array_merge( $record['replaced'], $record['added'] ) as $logical ) {
			$live = $wpdb->prefix . $logical;
			if ( self::table_exists( $live ) ) {
				$renames[ $live ] = self::import_table( $id, $logical );
				$discard[]        = $renames[ $live ];
			}
			if ( in_array( $logical, $record['replaced'], true ) ) {
				$renames[ self::backup_table( $id, $logical ) ] = $live;
			}
		}

		$uploads  = $record['uploads'];
		$backup   = self::uploads_backup( $uploads, $id );
		$imported = $uploads . '-scimp' . $id;
		if ( $record['had_uploads'] && ! is_dir( $backup ) ) {
			throw new MigrationException( sprintf( 'The uploads backup %s is missing, so the site was not changed.', $backup ) );
		}
		self::switch_directories( $backup, $uploads, $imported );
		try {
			self::rename_tables( $renames );
		} catch ( MigrationException $e ) {
			self::switch_directories( $imported, $uploads, $backup );
			throw $e;
		}
		$wpdb->delete( $wpdb->options, array( 'option_name' => self::RECORD_OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		wp_cache_flush();
		self::drop_tables( $discard );
		WorkDirectory::remove_tree( $imported );
	}

	/**
	 * Delete a backup. The import can no longer be undone.
	 *
	 * @param string $id Import ID.
	 * @throws MigrationException When there is no such backup or part of it is left.
	 */
	public static function delete( $id ) {
		$record = self::read( $id );
		$backup = self::uploads_backup( $record['uploads'], $id );
		if ( ! WorkDirectory::remove_tree( $backup ) ) {
			throw new MigrationException( sprintf( 'Could not delete all of %s. The database backup was kept.', $backup ) );
		}
		// The options table holds the record, so it goes last.
		$tables = array_diff( $record['replaced'], array( 'options' ) );
		$tables = array_merge( $tables, array( 'options' ) );
		self::drop_tables( array_map( fn( $logical ) => self::backup_table( $id, $logical ), $tables ) );
	}

	/**
	 * Drop tables.
	 *
	 * @param array<int, string> $tables Table names.
	 */
	public static function drop_tables( array $tables ) {
		global $wpdb;
		foreach ( $tables as $table ) {
			$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
	}

	/**
	 * Read the description of a backup.
	 *
	 * @param string $id Import ID.
	 * @return array{replaced: array<int, string>, added: array<int, string>, uploads: string, had_uploads: bool} Description.
	 * @throws MigrationException When there is no such backup.
	 */
	private static function read( $id ) {
		global $wpdb;
		$options = self::backup_table( $id, 'options' );
		$record  = null;
		if ( preg_match( '/^[0-9a-f]{8}$/D', $id ) && self::table_exists( $options ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$record = json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM `{$options}` WHERE option_name = %s", self::RECORD_OPTION ) ), true );
		}
		if ( ! is_array( $record ) ) {
			$known = array();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			foreach ( $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'scbak' ) . '%' . $wpdb->esc_like( '_options' ) ) ) as $table ) {
				$known[] = substr( $table, strlen( $wpdb->prefix . 'scbak' ), 8 );
			}
			throw new MigrationException( $known ? sprintf( 'There is no such backup. Available: %s.', implode( ', ', $known ) ) : 'There is no backup of an earlier import.' );
		}
		return $record;
	}

	/**
	 * Get the directory that holds the replaced uploads.
	 *
	 * @param string $uploads Uploads directory.
	 * @param string $id      Import ID.
	 * @return string Directory.
	 */
	private static function uploads_backup( $uploads, $id ) {
		return $uploads . '-scbak' . $id;
	}

	/**
	 * Move the current directory aside and another one into its place.
	 *
	 * @param string $incoming Directory to put in place. It may be missing.
	 * @param string $current  Directory in use. It may be missing.
	 * @param string $aside    New name for the current directory.
	 * @throws MigrationException When nothing was changed because of an error.
	 */
	private static function switch_directories( $incoming, $current, $aside ) {
		// phpcs:disable WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged
		$moved = is_dir( $current );
		if ( $moved && ! @rename( $current, $aside ) ) {
			throw new MigrationException( sprintf( 'Could not rename the uploads directory %s. Check its permissions.', $current ) );
		}
		if ( is_dir( $incoming ) && ! @rename( $incoming, $current ) ) {
			if ( $moved && ! @rename( $aside, $current ) ) {
				throw new MigrationException( sprintf( 'Could not switch the uploads directory. Rename %s back to %s by hand.', $aside, $current ) );
			}
			throw new MigrationException( sprintf( 'Could not put %s in place. Check its permissions.', $incoming ) );
		}
		// phpcs:enable WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged
	}

	/**
	 * Rename tables in one atomic statement.
	 *
	 * @param array<string, string> $renames Map of current name to new name.
	 * @throws MigrationException When no table was renamed because of an error.
	 */
	private static function rename_tables( array $renames ) {
		global $wpdb;
		$parts = array();
		foreach ( $renames as $from => $to ) {
			$parts[] = "`{$from}` TO `{$to}`";
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		if ( false === $wpdb->query( 'RENAME TABLE ' . implode( ', ', $parts ) ) ) {
			throw new MigrationException( 'The database could not switch the tables: ' . $wpdb->last_error );
		}
	}

	/**
	 * Check whether a table exists.
	 *
	 * @param string $table Table name.
	 * @return bool True when it exists.
	 */
	private static function table_exists( $table ) {
		global $wpdb;
		return null !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
