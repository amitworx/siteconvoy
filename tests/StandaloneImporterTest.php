<?php
/**
 * Standalone import tests.
 *
 * @package SiteConvoy
 */

namespace SiteConvoy\Tests;

use SiteConvoy\Contracts\MigrationMode;
use SiteConvoy\Migration\MigrationException;
use SiteConvoy\Migration\SiteBackup;
use SiteConvoy\Migration\StandaloneImporter;
use SiteConvoy\Migration\SubsiteExporter;
use SiteConvoy\Migration\TableFile;
use SiteConvoy\Migration\WorkDirectory;
use SiteConvoy\Package\PackageArchiveWriter;
use SiteConvoy\Package\PackageManifest;
use WP_UnitTestCase;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.PHP.DiscouragedPHPFunctions

/**
 * Class StandaloneImporterTest
 *
 * Imports are real, so each successful one is rolled back at the end of its test.
 */
class StandaloneImporterTest extends WP_UnitTestCase {

	/**
	 * Private directory for packages.
	 *
	 * @var string
	 */
	private $directory;

	/**
	 * Import to roll back.
	 *
	 * @var string
	 */
	private $import_id = '';

	/**
	 * Tables and checksums before the test.
	 *
	 * @var array<int, mixed>
	 */
	private $state;

	/**
	 * Remember the state of the site.
	 */
	public function set_up() {
		parent::set_up();
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Importing needs a standalone site.' );
		}
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->directory = sys_get_temp_dir() . '/siteconvoy-import-' . bin2hex( random_bytes( 8 ) );
		mkdir( $this->directory, 0700 );
		wp_set_current_user( 1 );
		wp_mkdir_p( wp_upload_dir( null, false )['basedir'] );
		file_put_contents( wp_upload_dir( null, false )['basedir'] . '/before.txt', 'before' );
		$this->state = $this->read_state();
	}

	/**
	 * Roll back and check that the site is exactly as before.
	 */
	public function tear_down() {
		if ( $this->directory ) {
			if ( $this->import_id ) {
				SiteBackup::rollback( $this->import_id );
			}
			$state = $this->read_state();
			WorkDirectory::remove_tree( $this->directory );
			unlink( wp_upload_dir( null, false )['basedir'] . '/before.txt' );
			$this->assertSame( $this->state, $state );
		}
		parent::tear_down();
	}

	/**
	 * Read table checksums and the names next to the uploads directory.
	 *
	 * @return array<int, mixed> State.
	 */
	private function read_state() {
		global $wpdb;
		$tables = $wpdb->get_col( "SHOW TABLES LIKE '" . $wpdb->esc_like( $wpdb->prefix ) . "%'" );
		return array(
			$wpdb->get_results( 'CHECKSUM TABLE `' . implode( '`, `', $tables ) . '`', ARRAY_N ),
			scandir( dirname( wp_upload_dir( null, false )['basedir'] ) ),
			file_get_contents( wp_upload_dir( null, false )['basedir'] . '/before.txt' ),
		);
	}

	/**
	 * Build a package from subsite 2 of a network with the prefix src_.
	 *
	 * @param array<string, mixed> $changes rows: rows per table; create: definitions per table; source: manifest details; site: site details; mode.
	 * @return array{0: string, 1: string} Path and SHA-256.
	 */
	private function package( array $changes = array() ) {
		global $wpdb;
		$rows    = ( isset( $changes['rows'] ) ? $changes['rows'] : array() ) + array(
			'options'  => array(
				array( '1', 'siteurl', 'https://net.test/shop', 'yes' ),
				array( '2', 'home', 'https://net.test/shop', 'yes' ),
				array( '3', 'blogname', 'Shop', 'yes' ),
				array( '4', 'src_2_user_roles', serialize( get_option( $wpdb->prefix . 'user_roles' ) ), 'yes' ),
				array( '5', '_transient_old', 'x', 'no' ),
				array( '9', 'links', serialize( array( 'https://net.test/shop/a' ) ), 'yes' ),
			),
			'users'    => array(
				array( '1', 'ada', 'hash-ada', 'admin', 'ada@net.test', '', '2020-01-01 00:00:00', '', '0', 'Ada' ),
				array( '40', 'eve', 'hash-eve', 'eve', 'eve@net.test', 'https://net.test/shop/eve', '2020-01-01 00:00:00', '', '0', 'Eve' ),
			),
			'usermeta' => array(
				array( '1', 'src_2_capabilities', serialize( array( 'administrator' => true ) ) ),
				array( '40', 'src_2_capabilities', serialize( array( 'editor' => true ) ) ),
				array( '40', 'description', 'Eve at https://net.test/shop' ),
			),
		);
		$columns = array(
			'users'    => SubsiteExporter::USER_COLUMNS,
			'usermeta' => array( 'user_id', 'meta_key', 'meta_value' ),
		);
		$create  = isset( $changes['create'] ) ? $changes['create'] : array();
		$work    = $this->directory . '/build';
		mkdir( $work, 0700 );

		$sources = array();
		foreach ( array_unique( array_merge( $wpdb->tables, array_keys( $rows ), array_keys( $create ) ) ) as $table ) {
			$definition = isset( $create[ $table ] ) ? $create[ $table ] : $wpdb->get_var( "SHOW CREATE TABLE {$wpdb->prefix}{$table}", 1 );
			preg_match_all( '/^  `(\w+)`/m', $definition, $names );
			$sources[ 'database/' . $table . '.jsonl' ] = $work . '/' . $table;
			TableFile::write( $work . '/' . $table, isset( $columns[ $table ] ) ? $columns[ $table ] : $names[1], isset( $columns[ $table ] ) ? null : $definition, isset( $rows[ $table ] ) ? $rows[ $table ] : array() );
		}
		$sources['uploads/2026/new.txt'] = $work . '/new.txt';
		file_put_contents( $work . '/new.txt', 'new' );
		$sources['assets/site.json'] = $work . '/site.json';
		$site                        = ( isset( $changes['site'] ) ? $changes['site'] : array() ) + array(
			'language'        => '',
			'stylesheet'      => get_stylesheet(),
			'template'        => get_template(),
			'themes'          => array(),
			'plugins'         => array(),
			'mu_plugins'      => array(),
			'dropins'         => array(),
			'upload_urls'     => array( 'https://net.test/shop/wp-content/uploads/sites/2' ),
			'other_site_urls' => array(),
		);
		file_put_contents( $work . '/site.json', wp_json_encode( $site ) );

		$entries = array();
		foreach ( $sources as $path => $file ) {
			$entries[] = array(
				'path'   => $path,
				'size'   => filesize( $file ),
				'sha256' => hash_file( 'sha256', $file ),
			);
		}
		$source   = ( isset( $changes['source'] ) ? $changes['source'] : array() ) + array(
			'is_multisite' => true,
			'network_id'   => 1,
			'site_id'      => 2,
			'base_prefix'  => 'src_',
			'blog_prefix'  => 'src_2_',
			'site_url'     => 'https://net.test/shop',
			'home_url'     => 'https://net.test/shop',
			'wp_version'   => wp_get_wp_version(),
			'php_version'  => PHP_VERSION,
			'charset'      => 'utf8mb4',
			'collate'      => 'utf8mb4_unicode_ci',
		);
		$manifest = new PackageManifest(
			isset( $changes['mode'] ) ? $changes['mode'] : MigrationMode::SUBSITE_TO_STANDALONE,
			$source,
			$entries,
			array(
				'generated_at'   => 1,
				'plugin_version' => SITECONVOY_VERSION,
				'tables'         => array( 'src_2_options' ),
			)
		);
		$result   = ( new PackageArchiveWriter() )->write( $manifest, $sources, $this->directory . '/site.zip', $work . '/staging' );
		$this->assertTrue( $result->is_success(), wp_json_encode( $result->get_errors() ) );
		WorkDirectory::remove_tree( $work );
		return array( $this->directory . '/site.zip', $result->get_archive_sha256() );
	}

	/**
	 * Expect an import to fail. tear_down() checks that nothing changed.
	 *
	 * @param string               $message Part of the message.
	 * @param array<string, mixed> $changes Package changes.
	 * @param array<string, mixed> $options Import options.
	 */
	private function assert_import_fails( $message, array $changes = array(), array $options = array() ) {
		list( $path, $hash ) = $this->package( $changes );
		try {
			$this->import_id = ( new StandaloneImporter() )->import( $path, $hash, $options )['id'];
			$this->fail( 'The import should have failed: ' . $message );
		} catch ( MigrationException $e ) {
			$this->assertStringContainsString( $message, $e->getMessage() );
		}
		unlink( $path );
		$this->assertSame( array( '.', '..' ), scandir( $this->directory ) );
	}

	/**
	 * Settings, users and uploads are replaced, and the current account keeps access.
	 */
	public function test_imports_a_site() {
		global $wpdb;
		$home                = get_option( 'home' );
		$operator            = wp_get_current_user();
		$old_table           = "CREATE TABLE `src_2_shop` (\n  `a` varchar(20) COLLATE utf8mb4_made_up_ci DEFAULT 'COLLATE x_y'\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_made_up_ci";
		list( $path, $hash ) = $this->package(
			array(
				'create' => array( 'shop' => $old_table ),
				'rows'   => array( 'shop' => array( array( 'x' ) ) ),
			)
		);
		$result              = ( new StandaloneImporter() )->import( $path, $hash );
		$this->import_id     = $result['id'];

		$this->assertSame( array( 2, 1 ), array( $result['users'], $result['files'] ) );
		$this->assertSame( array( 'Shop', $home, $home ), array( get_option( 'blogname' ), get_option( 'home' ), get_option( 'siteurl' ) ) );
		$this->assertSame( array( $home . '/a' ), get_option( 'links' ) );
		$this->assertFalse( get_option( '_transient_old' ) );
		$this->assertArrayHasKey( 'administrator', get_option( $wpdb->prefix . 'user_roles' ) );
		$this->assertSame( 'COLLATE x_y', $wpdb->get_row( "SHOW COLUMNS FROM {$wpdb->prefix}shop" )->Default ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

		$uploads = wp_upload_dir( null, false )['basedir'];
		$this->assertStringEqualsFile( $uploads . '/2026/new.txt', 'new' );
		$this->assertFileDoesNotExist( $uploads . '/before.txt' );
		$this->assertSame( 0444, fileperms( $uploads . '/2026/new.txt' ) & 0444 );

		$eve = get_userdata( 40 );
		$this->assertSame( array( 'hash-eve', $home . '/eve', array( 'editor' ), 'Eve at ' . $home ), array( $eve->user_pass, $eve->user_url, $eve->roles, $eve->description ) );
		$this->assertSame( 'ada', get_userdata( 1 )->user_login );
		$kept = get_user_by( 'login', $operator->user_login );
		$this->assertSame( array( 41, $operator->user_pass, array( 'administrator' ) ), array( $kept->ID, $kept->user_pass, $kept->roles ) );
		$this->assertNotSame( 'admin', $kept->user_nicename );
	}

	/**
	 * A row that does not fit stops the import after other tables were loaded.
	 */
	public function test_failed_load_leaves_the_site_unchanged() {
		$definition = "CREATE TABLE `src_2_shop` (\n  `a` varchar(2)\n) ENGINE=InnoDB";
		$this->assert_import_fails(
			'could not be filled',
			array(
				'create' => array( 'shop' => $definition ),
				'rows'   => array( 'shop' => array( array( 'too long' ) ) ),
			)
		);
	}

	/**
	 * Packages this site cannot hold are refused.
	 */
	public function test_refuses_unsuitable_packages() {
		$this->assert_import_fails( 'Update WordPress first', array( 'source' => array( 'wp_version' => '99.0' ) ) );
		$this->assert_import_fails( 'not made for a standalone site', array( 'mode' => MigrationMode::SUBSITE_TO_MULTISITE ) );
		$this->assert_import_fails(
			'plugin Missing',
			array(
				'site' => array(
					'plugins' => array(
						array(
							'file'    => 'missing/missing.php',
							'name'    => 'Missing',
							'version' => '1',
						),
					),
				),
			)
		);
		$this->assert_import_fails( 'Cancelled', array(), array( 'confirm' => '__return_false' ) );
	}

	/**
	 * Accounts are never merged, and somebody must be able to sign in.
	 */
	public function test_refuses_account_problems() {
		$operator = wp_get_current_user();
		$user     = array( '7', 'someone', 'hash', 'someone', strtoupper( $operator->user_email ), '', '2020-01-01 00:00:00', '', '0', 'Someone' );
		$this->assert_import_fails( 'same login or email', array( 'rows' => array( 'users' => array( $user ) ) ) );
		$this->assert_import_fails( 'No account in the package', array( 'rows' => array( 'usermeta' => array() ) ), array( 'drop_operator' => true ) );
		wp_set_current_user( 0 );
		$this->assert_import_fails( 'needs an administrator' );
	}

	/**
	 * Uploads go back when the database cannot switch.
	 */
	public function test_failed_switch_puts_uploads_back() {
		$uploads = wp_upload_dir( null, false )['basedir'];
		mkdir( $uploads . '-scimp00000000' );
		$suppressed = $GLOBALS['wpdb']->suppress_errors();
		try {
			SiteBackup::switch_to_import( '00000000', array( 'options' ), $uploads . '-scimp00000000', $uploads );
			$this->fail( 'The switch should have failed.' );
		} catch ( MigrationException $e ) {
			$this->assertStringContainsString( 'could not switch the tables', $e->getMessage() );
		}
		$GLOBALS['wpdb']->suppress_errors( $suppressed );
		rmdir( $uploads . '-scimp00000000' );
	}
}
