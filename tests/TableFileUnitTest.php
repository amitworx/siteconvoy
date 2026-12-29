<?php
/**
 * Table file tests.
 *
 * @package SiteConvoy
 */

namespace SiteConvoy\Tests;

use PHPUnit\Framework\TestCase;
use SiteConvoy\Migration\MigrationException;
use SiteConvoy\Migration\TableFile;

/**
 * Class TableFileUnitTest
 */
class TableFileUnitTest extends TestCase {

	/**
	 * File used by a test.
	 *
	 * @var string
	 */
	private $path;

	/**
	 * Choose a new file.
	 */
	protected function setUp(): void {
		$this->path = sys_get_temp_dir() . '/siteconvoy-table-' . bin2hex( random_bytes( 8 ) );
	}

	/**
	 * Remove the file.
	 */
	protected function tearDown(): void {
		if ( is_file( $this->path ) ) {
			unlink( $this->path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		}
	}

	/**
	 * Every value comes back byte for byte.
	 */
	public function test_round_trip_keeps_values() {
		$rows = array(
			array( '1', null, '', "line\nbreak \"quoted\" \\ / \u{2028}" ),
			array( '0', "\0binary\xFF\x80", 'हिन्दी 😀', "O:1:\"A\":1:{s:4:\"\0A\0b\";N;}" ),
		);
		$this->assertSame( 2, TableFile::write( $this->path, array( 'a', 'b', 'c', 'd' ), 'CREATE', $rows ) );
		$this->assertSame(
			array(
				'columns' => array( 'a', 'b', 'c', 'd' ),
				'create'  => 'CREATE',
			),
			TableFile::read_header( $this->path )
		);
		$read = iterator_to_array( TableFile::read_rows( $this->path ), false );
		$this->assertSame( $rows, array_map( fn( $row ) => array_column( $row, 0 ), $read ) );
		$this->assertSame( array( false, true, false, false ), array_column( $read[1], 1 ) );
	}

	/**
	 * Damaged files.
	 *
	 * @return array<string, array<int, string>>
	 */
	public function damaged_files() {
		$header = '{"columns":["a","b"],"create":null}' . "\n";
		return array(
			'empty'            => array( '' ),
			'no columns'       => array( '{"columns":[],"create":null}' ),
			'unsafe column'    => array( '{"columns":["a`b"],"create":null}' ),
			'missing value'    => array( $header . '["1"]' ),
			'named values'     => array( $header . '{"a":"1","b":"2"}' ),
			'number'           => array( $header . '[1,"2"]' ),
			'cut off'          => array( $header . '["1","2' ),
			'broken encoding'  => array( $header . '["1",{"base64":"*"}]' ),
			'unknown encoding' => array( $header . '["1",{"hex":"00"}]' ),
		);
	}

	/**
	 * Damaged files are refused.
	 *
	 * @dataProvider damaged_files
	 *
	 * @param string $content File content.
	 */
	public function test_refuses_damaged_files( $content ) {
		file_put_contents( $this->path, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->expectException( MigrationException::class );
		iterator_to_array( TableFile::read_rows( $this->path ), false );
	}

	/**
	 * Only plain table definitions are supported.
	 */
	public function test_checks_table_definitions() {
		$columns = "CREATE TABLE `wp_a` (\n  `id` int NOT NULL COMMENT 'FOREIGN KEY ) ENGINE=x'";
		$this->assertSame( '', TableFile::unsupported_reason( $columns . "\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4" ) );
		$this->assertStringContainsString( 'engine', TableFile::unsupported_reason( $columns . "\n) ENGINE=FEDERATED CONNECTION='x'" ) );
		$this->assertStringContainsString( 'foreign keys', TableFile::unsupported_reason( $columns . ",\n  CONSTRAINT `c` FOREIGN KEY (`id`) REFERENCES `b` (`id`)\n) ENGINE=InnoDB" ) );
		$this->assertStringContainsString( 'directory', TableFile::unsupported_reason( $columns . "\n) ENGINE=InnoDB DATA DIRECTORY='/x/'" ) );
		$this->assertStringContainsString( 'partitioned', TableFile::unsupported_reason( $columns . "\n) ENGINE=InnoDB\n PARTITION BY HASH (`id`)" ) );
		$this->assertStringContainsString( 'view', TableFile::unsupported_reason( 'CREATE VIEW `wp_a` AS select 1' ) );
		$this->assertSame( "CREATE TABLE `new` (\n  `id` int\n) ENGINE=InnoDB", TableFile::rename_create( "CREATE TABLE `wp_a` (\n  `id` int\n) ENGINE=InnoDB", 'new' ) );
	}
}
