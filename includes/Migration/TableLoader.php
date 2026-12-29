<?php
/**
 * Table Loader.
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

// Values are escaped by mysqli on the open connection. The wpdb class would check the
// character set of every value again and rejects statements of this size.
// phpcs:disable WordPress.DB.RestrictedFunctions

/**
 * Class TableLoader
 *
 * Creates tables and fills them. Strict mode is on, so a value that does not fit stops the
 * import instead of being cut off.
 */
class TableLoader {

	/**
	 * Database connection.
	 *
	 * @var \mysqli
	 */
	private $connection;

	/**
	 * Session SQL mode to restore.
	 *
	 * @var string
	 */
	private $sql_mode;

	/**
	 * Largest INSERT statement to build, unless a single row is larger.
	 *
	 * @var int
	 */
	private $max_statement;

	/**
	 * Constructor. Changes the SQL mode of the connection until close() is called.
	 *
	 * @throws MigrationException When there is no direct MySQL connection.
	 */
	public function __construct() {
		global $wpdb;
		if ( ! $wpdb->dbh instanceof \mysqli ) {
			throw new MigrationException( 'Importing needs a direct MySQL connection. A database drop-in on this site prevents that.' );
		}
		$this->connection    = $wpdb->dbh;
		$this->sql_mode      = (string) $this->read( 'SELECT @@SESSION.sql_mode' );
		$this->max_statement = min( MB_IN_BYTES, (int) ( (int) $this->read( 'SELECT @@max_allowed_packet' ) / 2 ) );
		// WordPress stores zero dates and IDs, which NO_ZERO_DATE and automatic numbering would break.
		$this->run( "SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_AUTO_VALUE_ON_ZERO'" );
	}

	/**
	 * Restore the connection.
	 */
	public function close() {
		mysqli_query( $this->connection, "SET SESSION sql_mode = '" . mysqli_real_escape_string( $this->connection, $this->sql_mode ) . "'" );
	}

	/**
	 * Create a table from a packaged definition.
	 *
	 * @param string $table  New table name.
	 * @param string $create CREATE TABLE statement.
	 * @throws MigrationException When the definition is unsupported.
	 */
	public function create( $table, $create ) {
		global $wpdb;
		$reason = TableFile::unsupported_reason( $create );
		if ( '' !== $reason ) {
			throw new MigrationException( sprintf( 'Table %s cannot be imported because %s.', $table, $reason ) );
		}

		// MySQL and MariaDB each have collations the other does not know. Quoted text is skipped.
		$known  = array_flip( $this->read_column( 'SHOW COLLATION' ) );
		$create = preg_replace_callback(
			"/'(?:[^'\\\\]|\\\\.|'')*'(*SKIP)(*F)|\\bCOLLATE([ =])(\\w+)/i",
			function ( $collation ) use ( $known, $wpdb ) {
				if ( isset( $known[ $collation[2] ] ) ) {
					return $collation[0];
				}
				$charset = strtok( $collation[2], '_' );
				$default = str_starts_with( (string) $wpdb->collate, $charset . '_' ) ? $wpdb->collate : $charset . '_unicode_ci';
				return 'COLLATE' . $collation[1] . $default;
			},
			$create
		);
		$this->run( TableFile::rename_create( (string) $create, $table ) );
	}

	/**
	 * Create an empty table with the definition of an existing one.
	 *
	 * @param string $table New table name.
	 * @param string $like  Existing table.
	 */
	public function create_like( $table, $like ) {
		$this->run( "CREATE TABLE `{$table}` LIKE `{$like}`" );
	}

	/**
	 * Insert rows and check that all of them arrived.
	 *
	 * @param string             $table   Empty table.
	 * @param array<int, string> $columns Column names.
	 * @param iterable           $rows    Rows as lists of value and whether it is binary.
	 * @return int Number of rows.
	 * @throws MigrationException When a row cannot be stored.
	 */
	public function load( $table, array $columns, $rows ) {
		$bits = array();
		foreach ( $this->read_column( "SHOW COLUMNS FROM `{$table}` WHERE Type LIKE 'bit%'" ) as $name ) {
			$bits[ $name ] = true;
		}
		$is_bit = array_map( fn( $name ) => isset( $bits[ $name ] ), $columns );
		$head   = "INSERT INTO `{$table}` (`" . implode( '`, `', $columns ) . '`) VALUES ';
		$count  = 0;
		$batch  = '';

		$this->run( 'START TRANSACTION' );
		foreach ( $rows as $row ) {
			$values = array();
			foreach ( $row as $index => list( $value, $is_binary ) ) {
				if ( null === $value ) {
					$values[] = 'NULL';
				} elseif ( $is_bit[ $index ] ) {
					$values[] = ctype_digit( $value ) ? $value : '0';
				} elseif ( $is_binary ) {
					$values[] = "X'" . bin2hex( $value ) . "'";
				} else {
					$values[] = "'" . mysqli_real_escape_string( $this->connection, $value ) . "'";
				}
			}
			$tuple = '(' . implode( ',', $values ) . ')';
			if ( '' !== $batch && strlen( $batch ) + strlen( $tuple ) > $this->max_statement ) {
				$this->run( $head . $batch, $table );
				$batch = '';
			}
			$batch .= ( '' === $batch ? '' : ',' ) . $tuple;
			++$count;
		}
		if ( '' !== $batch ) {
			$this->run( $head . $batch, $table );
		}
		$this->run( 'COMMIT' );

		if ( (int) $this->read( "SELECT COUNT(*) FROM `{$table}`" ) !== $count ) {
			throw new MigrationException( sprintf( 'Not every row of table %s was stored.', $table ) );
		}
		return $count;
	}

	/**
	 * Run a statement.
	 *
	 * @param string $sql   Statement.
	 * @param string $table Table to name in the error.
	 * @return \mysqli_result|bool Result.
	 * @throws MigrationException When it fails.
	 */
	private function run( $sql, $table = '' ) {
		try {
			$result = mysqli_query( $this->connection, $sql );
		} catch ( \mysqli_sql_exception $e ) {
			$result = false;
		}
		if ( false === $result ) {
			$error = mysqli_error( $this->connection );
			throw new MigrationException( '' === $table ? 'Database error: ' . $error : sprintf( 'Table %s could not be filled: %s', $table, $error ) );
		}
		return $result;
	}

	/**
	 * Read the first column of a result.
	 *
	 * @param string $sql Query.
	 * @return array<int, string> Values.
	 */
	private function read_column( $sql ) {
		return array_column( mysqli_fetch_all( $this->run( $sql ) ), 0 );
	}

	/**
	 * Read one value.
	 *
	 * @param string $sql Query.
	 * @return string|null Value.
	 */
	private function read( $sql ) {
		$values = $this->read_column( $sql );
		return isset( $values[0] ) ? $values[0] : null;
	}
}
