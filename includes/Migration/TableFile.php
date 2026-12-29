<?php
/**
 * Table File.
 *
 * @package SiteConvoy
 */

namespace SiteConvoy\Migration;

// Exception messages are printed in a terminal, where HTML escaping would garble them.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose

/**
 * Class TableFile
 *
 * Reads and writes one database table as JSON Lines. The first line describes the table;
 * every other line is one row, as a list of values in column order. A value is a string,
 * null, or {"base64": "..."} for bytes that are not valid UTF-8. The file holds no SQL
 * apart from the CREATE TABLE statement, so importing it runs no other statements.
 */
class TableFile {

	/**
	 * Create a table file.
	 *
	 * @param string             $path    File path, which must not exist.
	 * @param array<int, string> $columns Column names.
	 * @param string|null        $create  CREATE TABLE statement, or null to use the target's own table definition.
	 * @param iterable           $rows    Rows as lists of strings and nulls.
	 * @return int Number of rows written.
	 * @throws MigrationException When the file cannot be written.
	 */
	public static function write( $path, array $columns, $create, $rows ) {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$handle = @fopen( $path, 'xb' );
		if ( false === $handle ) {
			throw new MigrationException( 'Could not create a table file in the work directory.' );
		}
		$count = 0;
		try {
			self::write_line(
				$handle,
				array(
					'columns' => $columns,
					'create'  => $create,
				)
			);
			foreach ( $rows as $row ) {
				self::write_line( $handle, array_map( array( __CLASS__, 'encode_value' ), $row ) );
				++$count;
			}
		} finally {
			$closed = fclose( $handle );
		}
		if ( ! $closed ) {
			throw new MigrationException( 'Could not finish writing a table file. The disk may be full.' );
		}
		return $count;
	}

	/**
	 * Read the table description.
	 *
	 * @param string $path File path.
	 * @return array{columns: array<int, string>, create: string|null} Description.
	 * @throws MigrationException When the file is invalid.
	 */
	public static function read_header( $path ) {
		$handle = self::open( $path );
		$header = json_decode( (string) fgets( $handle ), true );
		fclose( $handle );

		if ( ! is_array( $header )
			|| array( 'columns', 'create' ) !== array_keys( $header )
			|| ! is_array( $header['columns'] )
			|| ! $header['columns']
			|| ! ( null === $header['create'] || is_string( $header['create'] ) )
		) {
			throw self::invalid( $path );
		}
		foreach ( $header['columns'] as $column ) {
			if ( ! is_string( $column ) || '' === $column || strlen( $column ) > 256 || str_contains( $column, '`' ) || str_contains( $column, "\0" ) ) {
				throw self::invalid( $path );
			}
		}
		return $header;
	}

	/**
	 * Read rows one at a time.
	 *
	 * @param string $path File path.
	 * @return \Generator<int, array<int, array{0: string|null, 1: bool}>> Rows as lists of value and whether it is binary.
	 * @throws MigrationException When a row is invalid.
	 */
	public static function read_rows( $path ) {
		$width  = count( self::read_header( $path )['columns'] );
		$handle = self::open( $path );
		try {
			fgets( $handle );
			// phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition, WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			while ( false !== ( $line = fgets( $handle ) ) ) {
				$row = json_decode( $line, true );
				if ( ! is_array( $row ) || count( $row ) !== $width || ! array_is_list( $row ) ) {
					throw self::invalid( $path );
				}
				$values = array();
				foreach ( $row as $value ) {
					if ( null === $value || is_string( $value ) ) {
						$values[] = array( $value, false );
						continue;
					}
					// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
					$bytes = is_array( $value ) && isset( $value['base64'] ) && is_string( $value['base64'] ) ? base64_decode( $value['base64'], true ) : false;
					if ( false === $bytes ) {
						throw self::invalid( $path );
					}
					$values[] = array( $bytes, true );
				}
				yield $values;
			}
		} finally {
			fclose( $handle );
		}
	}

	/**
	 * Check that a CREATE TABLE statement is a plain table definition SiteConvoy can recreate.
	 *
	 * @param string $create Statement as printed by SHOW CREATE TABLE.
	 * @return string Empty when supported, otherwise the reason it is not.
	 */
	public static function unsupported_reason( $create ) {
		if ( ! preg_match( '/^CREATE TABLE `[A-Za-z0-9_$-]{1,64}` \(\n.+\n\) ENGINE=(\w+)([^\n]*)$/Ds', $create, $match ) ) {
			return 'it is a view, is partitioned or has an unusual definition';
		}
		if ( ! in_array( strtolower( $match[1] ), array( 'innodb', 'myisam', 'aria' ), true ) ) {
			return 'its storage engine is not InnoDB, MyISAM or Aria';
		}
		if ( preg_match( '/\n\s+CONSTRAINT `[^`]+` FOREIGN KEY /', $create ) ) {
			return 'it has foreign keys';
		}
		if ( preg_match( '/\b(?:DATA|INDEX) DIRECTORY\b/i', $match[2] ) ) {
			return 'it is stored in a custom directory';
		}
		return '';
	}

	/**
	 * Give a supported CREATE TABLE statement another table name.
	 *
	 * @param string $create Statement.
	 * @param string $table  New table name.
	 * @return string Statement.
	 */
	public static function rename_create( $create, $table ) {
		return 'CREATE TABLE `' . $table . '`' . substr( $create, strpos( $create, '` (' ) + 1 );
	}

	/**
	 * Encode a value for JSON.
	 *
	 * @param string|null $value Value.
	 * @return string|null|array<string, string> JSON-safe value.
	 */
	private static function encode_value( $value ) {
		if ( null === $value || 1 === preg_match( '//u', $value ) ) {
			return $value;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		return array( 'base64' => base64_encode( $value ) );
	}

	/**
	 * Write one JSON line.
	 *
	 * @param resource     $handle File.
	 * @param array<mixed> $data   Data.
	 * @throws MigrationException When the line cannot be written.
	 */
	private static function write_line( $handle, array $data ) {
		// wp_json_encode() may silently alter values it cannot encode, so it is not suitable here.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
		$line = json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( false === $line || fwrite( $handle, $line . "\n" ) !== strlen( $line ) + 1 ) {
			throw new MigrationException( 'Could not write a table file. The disk may be full.' );
		}
	}

	/**
	 * Open a file for reading.
	 *
	 * @param string $path File path.
	 * @return resource File.
	 * @throws MigrationException When the file cannot be opened.
	 */
	private static function open( $path ) {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$handle = @fopen( $path, 'rb' );
		if ( false === $handle ) {
			throw self::invalid( $path );
		}
		return $handle;
	}

	/**
	 * Build the error for a file that cannot be read.
	 *
	 * @param string $path File path.
	 * @return MigrationException Error.
	 */
	private static function invalid( $path ) {
		return new MigrationException( sprintf( 'The package has a missing or invalid table file: %s.', basename( $path ) ) );
	}
}
