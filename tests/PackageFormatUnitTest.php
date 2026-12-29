<?php
/**
 * Package format tests for real-world hosts and sites.
 *
 * Covers moving packages between server timezones, large file counts, international
 * filenames, and the site details an importer needs.
 *
 * @package SiteConvoy
 */

namespace SiteConvoy\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SiteConvoy\Contracts\MigrationMode;
use SiteConvoy\Package\PackageArchiveInspector;
use SiteConvoy\Package\PackageArchiveStager;
use SiteConvoy\Package\PackageArchiveWriter;
use SiteConvoy\Package\PackageEntryList;
use SiteConvoy\Package\PackageManifest;
use SiteConvoy\Package\PackageManifestValidator;
use SiteConvoy\Package\PackageStreamVerifier;
use ZipArchive;

/**
 * Class PackageFormatUnitTest
 */
class PackageFormatUnitTest extends TestCase {

	/**
	 * Private temporary directory.
	 *
	 * @var string
	 */
	private $temp_dir;

	/**
	 * TZ environment value before the test.
	 *
	 * @var string|false
	 */
	private $original_tz;

	/**
	 * Set up.
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->original_tz = getenv( 'TZ' );
		$this->temp_dir    = (string) realpath( sys_get_temp_dir() ) . DIRECTORY_SEPARATOR . 'sc_format_test_' . uniqid();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
		mkdir( $this->temp_dir, 0700, true );
	}

	/**
	 * Tear down.
	 */
	protected function tearDown(): void {
		$this->set_timezone( $this->original_tz );
		$this->remove_tree( $this->temp_dir );
		parent::tearDown();
	}

	/**
	 * Set the C library timezone, which libzip uses to convert member timestamps.
	 *
	 * @param string|false $timezone Timezone, or false to unset.
	 */
	private function set_timezone( $timezone ) {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv
		putenv( false === $timezone ? 'TZ' : 'TZ=' . $timezone );
	}

	/**
	 * Remove a directory tree.
	 *
	 * @param string $dir Directory.
	 */
	private function remove_tree( $dir ) {
		foreach ( array_diff( (array) scandir( $dir ), array( '.', '..' ) ) as $item ) {
			$path = $dir . DIRECTORY_SEPARATOR . $item;
			if ( is_dir( $path ) && ! is_link( $path ) ) {
				$this->remove_tree( $path );
			} else {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				unlink( $path );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		rmdir( $dir );
	}

	/**
	 * Create a local file.
	 *
	 * @param string $name    File name.
	 * @param string $content Content.
	 * @return string Absolute path.
	 */
	private function create_file( $name, $content ) {
		$path = $this->temp_dir . DIRECTORY_SEPARATOR . $name;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $path, $content );
		return $path;
	}

	/**
	 * Build an entry declaration.
	 *
	 * @param string $path    Package path.
	 * @param string $content Content.
	 * @return array<string, mixed> Entry.
	 */
	private function entry( $path, $content ) {
		return array(
			'path'   => $path,
			'size'   => strlen( $content ),
			'sha256' => hash( 'sha256', $content ),
		);
	}

	/**
	 * Build a standalone-site manifest.
	 *
	 * @param array<int, array<string, mixed>> $entries Entries.
	 * @return PackageManifest Manifest.
	 */
	private function manifest( array $entries ) {
		return PackageFixtures::manifest(
			MigrationMode::STANDALONE_TO_SUBSITE,
			array(
				'is_multisite' => false,
				'site_id'      => 1,
			),
			$entries
		);
	}

	/**
	 * Skip on platforms where the writer refuses to run.
	 */
	private function require_posix_writer() {
		if ( 'WIN' === strtoupper( substr( PHP_OS, 0, 3 ) ) ) {
			$this->markTestSkipped( 'PackageArchiveWriter is intentionally disabled on Windows.' );
		}
	}

	/**
	 * Write a package.
	 *
	 * @param PackageManifest      $manifest Manifest.
	 * @param array<string, mixed> $sources  Payload sources.
	 * @return \SiteConvoy\Package\PackageArchiveWriterResult Result.
	 */
	private function write( PackageManifest $manifest, array $sources ) {
		return ( new PackageArchiveWriter() )->write(
			$manifest,
			$sources,
			$this->temp_dir . DIRECTORY_SEPARATOR . 'package.zip',
			$this->temp_dir . DIRECTORY_SEPARATOR . 'staging'
		);
	}

	/**
	 * Server timezone pairs.
	 *
	 * @return array<string, array<int, string>>
	 */
	public function timezone_pairs() {
		return array(
			'UTC to India'        => array( 'UTC', 'Asia/Kolkata' ),
			'India to New York'   => array( 'Asia/Kolkata', 'America/New_York' ),
			'New York to Pacific' => array( 'America/New_York', 'Pacific/Auckland' ),
		);
	}

	/**
	 * A package written on one server must be accepted by a server in another timezone.
	 *
	 * @dataProvider timezone_pairs
	 *
	 * @param string $source_tz      Timezone of the writing server.
	 * @param string $destination_tz Timezone of the reading server.
	 */
	public function test_package_moves_between_server_timezones( $source_tz, $destination_tz ) {
		$this->require_posix_writer();

		$this->set_timezone( $source_tz );
		$written = $this->write(
			$this->manifest( array( $this->entry( 'uploads/a.txt', 'hello' ) ) ),
			array( 'uploads/a.txt' => $this->create_file( 'a.txt', 'hello' ) )
		);
		$this->assertTrue( $written->is_success(), (string) wp_json_encode( $written->get_errors() ) );

		$this->set_timezone( $destination_tz );
		$zip_path  = $this->temp_dir . DIRECTORY_SEPARATOR . 'package.zip';
		$inspected = ( new PackageArchiveInspector() )->inspect( $zip_path );
		$this->assertSame( '', $inspected->get_error_code() );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
		mkdir( $this->temp_dir . DIRECTORY_SEPARATOR . 'incoming', 0700 );
		$staged = ( new PackageArchiveStager() )->stage(
			$zip_path,
			$this->temp_dir . DIRECTORY_SEPARATOR . 'incoming',
			$inspected->get_archive_sha256()
		);
		$this->assertSame( '', $staged->get_error_code() );
	}

	/**
	 * A 20,000 file site must package and inspect without holding every file open.
	 */
	public function test_twenty_thousand_files_with_few_open_files() {
		$this->require_posix_writer();

		$limits = function_exists( 'posix_getrlimit' ) ? posix_getrlimit() : false;
		if ( ! function_exists( 'posix_setrlimit' ) || ! is_array( $limits ) ) {
			$this->markTestSkipped( 'The posix extension is required to lower the open file limit.' );
		}

		$count    = 20000;
		$source   = $this->create_file( 'payload.txt', 'payload' );
		$entries  = array();
		$sources  = array();
		$template = $this->entry( '', 'payload' );
		for ( $i = 0; $i < $count; $i++ ) {
			$path             = sprintf( 'uploads/2026/01/some-realistic-image-name-%05d-1024x768.jpg', $i );
			$template['path'] = $path;
			$entries[]        = $template;
			$sources[ $path ] = $source;
		}
		$manifest = $this->manifest( $entries );

		$hard = 'unlimited' === $limits['hard openfiles'] ? POSIX_RLIMIT_INFINITY : (int) $limits['hard openfiles'];
		$soft = 'unlimited' === $limits['soft openfiles'] ? POSIX_RLIMIT_INFINITY : (int) $limits['soft openfiles'];
		$this->assertTrue( posix_setrlimit( POSIX_RLIMIT_NOFILE, 128, $hard ) );
		try {
			$verified  = ( new PackageStreamVerifier() )->verify( $manifest, $sources );
			$written   = $this->write( $manifest, $sources );
			$inspected = ( new PackageArchiveInspector() )->inspect( $this->temp_dir . DIRECTORY_SEPARATOR . 'package.zip' );
		} finally {
			posix_setrlimit( POSIX_RLIMIT_NOFILE, $soft, $hard );
		}

		$this->assertTrue( $verified->is_success() );
		$this->assertTrue( $written->is_success(), (string) wp_json_encode( $written->get_errors() ) );
		$this->assertSame( '', $inspected->get_error_code() );
		$this->assertSame( $count, $inspected->get_member_count() );
	}

	/**
	 * Payload sources that must be refused.
	 *
	 * @return array<string, array<int, string>>
	 */
	public function unsafe_sources() {
		return array(
			'relative path' => array( 'relative.txt', 'INVALID_STREAM_RESOURCE' ),
			'stream URL'    => array( 'php://memory', 'INVALID_STREAM_RESOURCE' ),
			'null byte'     => array( "/tmp/a\0b", 'INVALID_STREAM_RESOURCE' ),
			'missing file'  => array( '{dir}/missing.txt', 'SOURCE_FILE_INVALID' ),
			'directory'     => array( '{dir}', 'SOURCE_FILE_INVALID' ),
			'symbolic link' => array( '{dir}/link.txt', 'SOURCE_FILE_INVALID' ),
		);
	}

	/**
	 * Unsafe local paths fail closed in both the writer and the verifier.
	 *
	 * @dataProvider unsafe_sources
	 *
	 * @param string $source Source, where {dir} is the temporary directory.
	 * @param string $code   Expected error code.
	 */
	public function test_unsafe_path_sources_are_refused( $source, $code ) {
		$this->require_posix_writer();
		symlink( $this->create_file( 'real.txt', 'hello' ), $this->temp_dir . DIRECTORY_SEPARATOR . 'link.txt' );

		$manifest = $this->manifest( array( $this->entry( 'uploads/a.txt', 'hello' ) ) );
		$sources  = array( 'uploads/a.txt' => str_replace( '{dir}', $this->temp_dir, $source ) );

		$this->assertSame( $code, $this->write( $manifest, $sources )->get_errors()[0]['code'] );
		$this->assertSame( $code, ( new PackageStreamVerifier() )->verify( $manifest, $sources )->get_errors()[0]['code'] );
	}

	/**
	 * Assert that JSON matches one of the published schemas.
	 *
	 * @param string $schema File name in the schemas directory.
	 * @param string $json   JSON document.
	 */
	private function assert_matches_schema( $schema, $json ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$definition = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/schemas/' . $schema ), true );
		$this->assertSame( array(), JsonSchemaValidator::validate( json_decode( $json ), $definition ) );
	}

	/**
	 * The archive carries a small header and a separate entry list that agree with the schema.
	 */
	public function test_entry_list_is_stored_outside_the_manifest_header() {
		$this->require_posix_writer();
		$written = $this->write(
			$this->manifest( array( $this->entry( 'uploads/b.txt', 'bb' ), $this->entry( 'uploads/a.txt', 'a' ) ) ),
			array(
				'uploads/a.txt' => $this->create_file( 'a.txt', 'a' ),
				'uploads/b.txt' => $this->create_file( 'b.txt', 'bb' ),
			)
		);
		$this->assertTrue( $written->is_success(), (string) wp_json_encode( $written->get_errors() ) );

		$zip = new ZipArchive();
		$zip->open( $this->temp_dir . DIRECTORY_SEPARATOR . 'package.zip' );
		$list   = (string) $zip->getFromName( 'entries.jsonl' );
		$header = json_decode( (string) $zip->getFromName( 'manifest.json' ), true );
		$zip->close();

		$this->assert_matches_schema( 'package-manifest.json', (string) wp_json_encode( $header ) );
		$lines = explode( "\n", rtrim( $list, "\n" ) );
		foreach ( $lines as $line ) {
			$this->assert_matches_schema( 'package-entry.json', $line );
		}
		$this->assertSame( array( 'uploads/a.txt', 'uploads/b.txt' ), array_column( array_map( fn( $line ) => json_decode( $line, true ), $lines ), 'path' ) );
		$this->assertSame(
			array(
				'count'         => 2,
				'payload_bytes' => 3,
				'list_size'     => strlen( $list ),
				'list_sha256'   => hash( 'sha256', $list ),
			),
			$header['entries']
		);
	}

	/**
	 * Damaged entry lists and the error each must produce.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public function damaged_entry_lists() {
		$swap  = function ( $text ) {
			$lines = explode( "\n", rtrim( $text, "\n" ) );
			return $lines[1] . "\n" . $lines[0] . "\n";
		};
		$twice = function ( $text ) {
			$lines = explode( "\n", rtrim( $text, "\n" ) );
			return $lines[0] . "\n" . $lines[0] . "\n";
		};
		return array(
			'missing'          => array( null, 'ENTRY_LIST_NOT_FOUND' ),
			'reordered'        => array( $swap, 'ENTRY_LIST_INVALID' ),
			'repeated line'    => array( $twice, 'ENTRY_LIST_INVALID' ),
			'extra whitespace' => array( fn( $entries ) => str_replace( '"size":', '"size": ', $entries ), 'ENTRY_LIST_INVALID' ),
			'duplicate key'    => array( fn( $entries ) => str_replace( '"size":1', '"size":1,"size":1', $entries ), 'ENTRY_LIST_INVALID' ),
			'not JSON'         => array( fn( $entries ) => "nonsense\n" . $entries, 'ENTRY_LIST_INVALID' ),
			'no final newline' => array( fn( $entries ) => rtrim( $entries, "\n" ), 'ENTRY_LIST_INVALID' ),
			'endless line'     => array( fn() => str_repeat( 'A', 100000 ), 'ENTRY_LIST_INVALID' ),
			'extra line'       => array( fn( $entries ) => $entries . str_replace( 'uploads/', 'uploads/z', $entries ), 'ENTRY_LIST_INVALID' ),
			'missing line'     => array( fn( $entries ) => strstr( $entries, "\n", true ) . "\n", 'ENTRY_LIST_INVALID' ),
			'changed hash'     => array( fn( $entries ) => str_replace( hash( 'sha256', 'a' ), hash( 'sha256', 'x' ), $entries ), 'ENTRY_LIST_CHECKSUM_MISMATCH' ),
		);
	}

	/**
	 * The inspector refuses an entry list that is not exactly what the header declares.
	 *
	 * @dataProvider damaged_entry_lists
	 *
	 * @param callable|null $damage Changes the list, or null to leave it out.
	 * @param string        $code   Expected error code.
	 */
	public function test_inspector_refuses_damaged_entry_lists( $damage, $code ) {
		$manifest = $this->manifest( array( $this->entry( 'uploads/a.txt', 'a' ), $this->entry( 'uploads/b.txt', 'b' ) ) );
		$zip_path = $this->temp_dir . DIRECTORY_SEPARATOR . 'damaged.zip';

		$zip = new ZipArchive();
		$zip->open( $zip_path, ZipArchive::CREATE );
		if ( null !== $damage ) {
			PackageFixtures::add_member( $zip, PackageEntryList::MEMBER_NAME, $damage( PackageFixtures::entry_list( $manifest ) ) );
		}
		PackageFixtures::add_member( $zip, 'manifest.json', $manifest->to_canonical_json() );
		PackageFixtures::add_member( $zip, 'uploads/a.txt', 'a' );
		PackageFixtures::add_member( $zip, 'uploads/b.txt', 'b' );
		$zip->close();

		$this->assertSame( $code, ( new PackageArchiveInspector() )->inspect( $zip_path )->get_error_code() );
	}

	/**
	 * A manifest header that cannot fit is reported before any payload is copied.
	 */
	public function test_oversized_header_is_refused_before_staging() {
		$this->require_posix_writer();
		$details           = PackageFixtures::details();
		$details['tables'] = array_map( fn( $i ) => sprintf( 'wp_%05d_a_rather_long_custom_table_name', $i ), range( 1, 60000 ) );
		$manifest          = new PackageManifest(
			MigrationMode::STANDALONE_TO_SUBSITE,
			PackageFixtures::source(
				array(
					'is_multisite' => false,
					'site_id'      => 1,
				)
			),
			array( $this->entry( 'uploads/a.txt', 'a' ) ),
			$details
		);

		// The source does not exist, so reaching the copy step would give a different error.
		$written = $this->write( $manifest, array( 'uploads/a.txt' => $this->temp_dir . '/missing.txt' ) );
		$this->assertSame( 'MANIFEST_EXCEEDS_SIZE_LIMIT', $written->get_errors()[0]['code'] );
	}

	/**
	 * Real-world international filenames.
	 *
	 * @return array<string, array<int, string>>
	 */
	public function international_names() {
		return array(
			'Hindi with vowel signs'   => array( 'uploads/हिन्दी-फ़ोटो.jpg' ),
			'Hindi precomposed letter' => array( "uploads/\u{095C}.jpg" ),
			'Tamil'                    => array( 'uploads/தமிழ்.jpg' ),
			'Thai'                     => array( 'uploads/ภาษาไทยที่นี่.jpg' ),
			'Arabic with marks'        => array( 'uploads/مُحَمَّد.jpg' ),
			'Japanese'                 => array( 'uploads/写真.jpg' ),
			'French from Linux'        => array( "uploads/caf\u{00E9}.jpg" ),
			'French from macOS'        => array( "uploads/cafe\u{0301}.jpg" ),
		);
	}

	/**
	 * International filenames are packaged, inspected and staged with their exact bytes.
	 *
	 * @dataProvider international_names
	 *
	 * @param string $path Package path.
	 */
	public function test_international_filenames_survive_the_round_trip( $path ) {
		$this->require_posix_writer();
		if ( ! extension_loaded( 'intl' ) || ! extension_loaded( 'mbstring' ) ) {
			$this->markTestSkipped( 'International filenames require intl and mbstring.' );
		}

		$written = $this->write(
			$this->manifest( array( $this->entry( $path, 'hello' ) ) ),
			array( $path => $this->create_file( 'a.txt', 'hello' ) )
		);
		$this->assertTrue( $written->is_success(), (string) wp_json_encode( $written->get_errors() ) );

		$inspected = ( new PackageArchiveInspector() )->inspect( $this->temp_dir . DIRECTORY_SEPARATOR . 'package.zip' );
		$this->assertSame( '', $inspected->get_error_code() );
		$this->assertSame( bin2hex( $path ), bin2hex( $inspected->get_manifest()->get_entries()[0]['path'] ) );
	}

	/**
	 * Names that some filesystems treat as the same file.
	 *
	 * @return array<string, array<int, string>>
	 */
	public function colliding_names() {
		return array(
			'composed and decomposed'      => array( "uploads/caf\u{00E9}.jpg", "uploads/cafe\u{0301}.jpg" ),
			'Hindi letter and nukta pair'  => array( "uploads/\u{095C}.jpg", "uploads/\u{0921}\u{093C}.jpg" ),
			'decomposed with another case' => array( "uploads/CAF\u{00C9}.jpg", "uploads/cafe\u{0301}.jpg" ),
		);
	}

	/**
	 * Two spellings of one name cannot both be in a package.
	 *
	 * @dataProvider colliding_names
	 *
	 * @param string $first  First path.
	 * @param string $second Second path.
	 */
	public function test_equivalent_unicode_names_collide( $first, $second ) {
		if ( ! extension_loaded( 'intl' ) || ! extension_loaded( 'mbstring' ) ) {
			$this->markTestSkipped( 'International filenames require intl and mbstring.' );
		}
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( 'collision' );
		$this->manifest( array( $this->entry( $first, 'a' ), $this->entry( $second, 'b' ) ) );
	}

	/**
	 * Paths longer than a filesystem can hold are refused.
	 */
	public function test_overlong_path_is_refused() {
		$this->assertTrue( PackageManifestValidator::validate_path( 'uploads/' . str_repeat( 'a/', 2043 ) . 'a' )['valid'] );
		$this->assertFalse( PackageManifestValidator::validate_path( 'uploads/' . str_repeat( 'a/', 2044 ) . 'a' )['valid'] );
	}

	/**
	 * The header records what an importer needs to rewrite URLs, prefixes and charsets.
	 */
	public function test_header_records_source_site_details() {
		$source   = array(
			'is_multisite' => true,
			'network_id'   => 1,
			'site_id'      => 2,
			'base_prefix'  => 'wp_',
			'blog_prefix'  => 'wp_2_',
			'site_url'     => 'https://network.test/shop',
			'home_url'     => 'https://network.test/shop',
			'wp_version'   => '6.7.1',
			'php_version'  => '8.3.6-0ubuntu0.24.04.1+deb~1',
			'charset'      => 'utf8mb4',
			'collate'      => '',
		);
		$manifest = new PackageManifest(
			MigrationMode::SUBSITE_TO_STANDALONE,
			$source,
			array(),
			array(
				'generated_at'   => 1767225601,
				'plugin_version' => '0.1.0-dev',
				'tables'         => array( 'wp_2_posts', 'wp_2_options' ),
			)
		);

		$header = json_decode( $manifest->to_canonical_json(), true );
		$this->assertSame( $source, $header['source'] );
		$this->assertSame( 1767225601, $header['generated_at'] );
		$this->assertSame( '0.1.0-dev', $header['plugin_version'] );
		$this->assertSame( array( 'wp_2_options', 'wp_2_posts' ), $header['tables'] );
		$this->assertEquals( $manifest, PackageManifest::from_array( $header, array() ) );
	}

	/**
	 * Invalid header values.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public function invalid_header_values() {
		return array(
			'no site URL'             => array( 'source', 'site_url', null ),
			'URL without scheme'      => array( 'source', 'site_url', 'example.test' ),
			'script URL'              => array( 'source', 'home_url', 'javascript:alert(1)' ),
			'URL with password'       => array( 'source', 'home_url', 'https://user:secret@example.test' ),
			'URL with newline'        => array( 'source', 'home_url', "https://example.test\n" ),
			'bad WordPress version'   => array( 'source', 'wp_version', 'latest' ),
			'bad PHP version'         => array( 'source', 'php_version', "8.1\n" ),
			'empty charset'           => array( 'source', 'charset', '' ),
			'bad collation'           => array( 'source', 'collate', 'utf8; DROP' ),
			'unrelated blog prefix'   => array( 'source', 'blog_prefix', 'other_' ),
			'prefix with newline'     => array( 'source', 'base_prefix', "wp_\n" ),
			'zero timestamp'          => array( 'details', 'generated_at', 0 ),
			'text timestamp'          => array( 'details', 'generated_at', '1767225600' ),
			'bad plugin version'      => array( 'details', 'plugin_version', 'dev build' ),
			'tables not a list'       => array( 'details', 'tables', 'wp_posts' ),
			'repeated table'          => array( 'details', 'tables', array( 'wp_posts', 'wp_posts' ) ),
			'table with a backtick'   => array( 'details', 'tables', array( 'wp_`posts' ) ),
			'table name not a string' => array( 'details', 'tables', array( 5 ) ),
		);
	}

	/**
	 * Invalid or missing header values are refused.
	 *
	 * @dataProvider invalid_header_values
	 *
	 * @param string $group Which argument the value belongs to.
	 * @param string $key   Field name.
	 * @param mixed  $value Invalid value, or null to leave the field out.
	 */
	public function test_invalid_header_values_are_refused( $group, $key, $value ) {
		$source  = PackageFixtures::source(
			array(
				'is_multisite' => false,
				'site_id'      => 1,
			)
		);
		$details = PackageFixtures::details();
		if ( 'source' === $group ) {
			$source[ $key ] = $value;
			$source         = array_filter( $source, fn( $item ) => null !== $item );
		} else {
			$details[ $key ] = $value;
		}

		$this->expectException( InvalidArgumentException::class );
		new PackageManifest( MigrationMode::STANDALONE_TO_SUBSITE, $source, array(), $details );
	}
}
