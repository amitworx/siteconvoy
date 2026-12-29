<?php
/**
 * Subsite export tests.
 *
 * @package SiteConvoy
 */

namespace SiteConvoy\Tests;

use SiteConvoy\Migration\MigrationException;
use SiteConvoy\Migration\SubsiteExporter;
use SiteConvoy\Migration\WorkDirectory;
use WP_UnitTestCase;
use ZipArchive;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * Class SubsiteExporterTest
 *
 * The export commits the transaction that normally undoes a test, so everything is removed by hand.
 */
class SubsiteExporterTest extends WP_UnitTestCase {

	/**
	 * Exported site.
	 *
	 * @var int
	 */
	private $site_id;

	/**
	 * Users created by the test.
	 *
	 * @var array<string, int>
	 */
	private $users = array();

	/**
	 * Private directory for packages.
	 *
	 * @var string
	 */
	private $directory;

	/**
	 * Create a site with a member, a former author and an account of another site.
	 */
	public function set_up() {
		parent::set_up();
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Exporting a subsite needs multisite.' );
		}
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );

		$this->directory = sys_get_temp_dir() . '/siteconvoy-export-' . bin2hex( random_bytes( 8 ) );
		mkdir( $this->directory, 0700 );
		foreach ( array( 'boss', 'member', 'writer', 'stranger' ) as $name ) {
			$this->users[ $name ] = self::factory()->user->create( array( 'user_login' => 'sc_' . $name ) );
			remove_user_from_blog( $this->users[ $name ], 1 );
		}
		grant_super_admin( $this->users['boss'] );
		wp_set_current_user( $this->users['boss'] );
		$this->site_id = self::factory()->blog->create( array( 'user_id' => $this->users['member'] ) );
	}

	/**
	 * Remove everything the test committed.
	 */
	public function tear_down() {
		if ( $this->site_id ) {
			wp_delete_site( $this->site_id );
			revoke_super_admin( $this->users['boss'] );
			array_map( 'wpmu_delete_user', $this->users );
			WorkDirectory::remove_tree( $this->directory );
			self::commit_transaction();
		}
		parent::tear_down();
	}

	/**
	 * Export a site.
	 *
	 * @param array<string, mixed> $options Options.
	 * @param int                  $site_id Site, by default the subsite.
	 * @return array<string, mixed> Export summary, with the opened archive as "zip".
	 */
	private function export( array $options = array(), $site_id = 0 ) {
		$result = ( new SubsiteExporter() )->export( $site_id ? $site_id : $this->site_id, $this->directory . '/site.zip', $options );
		$zip    = new ZipArchive();
		$this->assertTrue( $zip->open( $result['path'], ZipArchive::RDONLY ) );
		return $result + array( 'zip' => $zip );
	}

	/**
	 * Read the rows of a packaged table.
	 *
	 * @param ZipArchive $zip   Archive.
	 * @param string     $table Table name without prefix.
	 * @return array<int, array<string, mixed>> Rows by column name.
	 */
	private function rows( $zip, $table ) {
		$lines  = array_map( fn( $line ) => json_decode( $line, true ), explode( "\n", trim( $zip->getFromName( 'database/' . $table . '.jsonl' ) ) ) );
		$header = array_shift( $lines );
		return array_map( fn( $row ) => array_combine( $header['columns'], $row ), $lines );
	}

	/**
	 * Expect the export to fail and leave nothing behind.
	 *
	 * @param string               $message Part of the message.
	 * @param array<string, mixed> $options Options.
	 */
	private function assert_export_fails( $message, array $options = array() ) {
		try {
			$this->export( $options );
			$this->fail( 'The export should have failed: ' . $message );
		} catch ( MigrationException $e ) {
			$this->assertStringContainsString( $message, $e->getMessage() );
		}
		$this->assertSame( array( '.', '..' ), scandir( $this->directory ) );
		$this->assertFalse( ms_is_switched() );
	}

	/**
	 * Only accounts of the site travel, without login secrets or data of other sites.
	 */
	public function test_exports_only_the_accounts_of_the_site() {
		global $wpdb;
		$own   = $wpdb->get_blog_prefix( $this->site_id );
		$other = $wpdb->base_prefix . ( $this->site_id + 1 ) . '_';
		$meta  = array(
			$own . 'plugin'                      => 1,
			$other . 'capabilities'              => 0,
			$other . 'plugin'                    => 0,
			$wpdb->base_prefix . 'capabilities'  => 0,
			$wpdb->base_prefix . 'shared_plugin' => 1,
			'session_tokens'                     => 0,
			'_application_passwords'             => 0,
			'description'                        => 1,
		);
		foreach ( array_keys( $meta ) as $key ) {
			update_user_meta( $this->users['member'], $key, 'value' );
		}
		$wpdb->update( $wpdb->users, array( 'user_activation_key' => 'secret' ), array( 'ID' => $this->users['member'] ) );
		switch_to_blog( $this->site_id );
		self::factory()->post->create( array( 'post_author' => $this->users['writer'] ) );
		restore_current_blog();

		$zip   = $this->export()['zip'];
		$users = $this->rows( $zip, 'users' );
		$this->assertSame( array( (string) $this->users['member'], (string) $this->users['writer'] ), array_column( $users, 'ID' ) );
		$this->assertSame( array( '', '' ), array_column( $users, 'user_activation_key' ) );
		$this->assertSame( get_userdata( $this->users['member'] )->user_pass, $users[0]['user_pass'] );

		$keys = array_column( $this->rows( $zip, 'usermeta' ), 'meta_key' );
		$this->assertContains( $own . 'capabilities', $keys );
		foreach ( $meta as $key => $is_expected ) {
			$this->assertSame( (bool) $is_expected, in_array( $key, $keys, true ), $key );
		}
	}

	/**
	 * Every plugin table needs a decision.
	 */
	public function test_plugin_tables_need_a_decision() {
		global $wpdb;
		$table = $wpdb->get_blog_prefix( $this->site_id ) . 'orders';
		$wpdb->query( "CREATE TABLE {$table} (id int NOT NULL, flags bit(3), doubled int AS (id * 2)) ENGINE=InnoDB" );
		$wpdb->query( "INSERT INTO {$table} (id, flags) VALUES (7, b'101')" );
		try {
			$this->assert_export_fails( $table );
			$this->assert_export_fails( 'Not a custom table', array( 'include_tables' => array( $wpdb->users ) ) );
			$result = $this->export( array( 'include_tables' => array( $table ) ) );
			$this->assertSame(
				array(
					array(
						'id'    => '7',
						'flags' => '5',
					),
				),
				$this->rows( $result['zip'], 'orders' )
			);
			unlink( $result['path'] );
			$this->assertFalse( $this->export( array( 'skip_tables' => array( 'all' ) ) )['zip']->locateName( 'database/orders.jsonl' ) );
		} finally {
			$wpdb->query( "DROP TABLE {$table}" );
		}
	}

	/**
	 * Missing and unsafe uploads stop the export unless that is allowed.
	 */
	public function test_problem_uploads_need_permission() {
		switch_to_blog( $this->site_id );
		$uploads = wp_upload_dir()['basedir'];
		$post    = self::factory()->attachment->create();
		update_post_meta( $post, '_wp_attached_file', '2026/12/gone.jpg' );
		restore_current_blog();
		wp_mkdir_p( $uploads . '/deep' );
		file_put_contents( $uploads . '/deep/ok.txt', 'ok' );
		file_put_contents( $uploads . '/.htaccess', 'deny' );
		$this->assert_export_fails( '2026/12/gone.jpg' );

		symlink( ABSPATH . 'wp-config.php', $uploads . '/link.txt' );
		$this->assert_export_fails( 'link.txt' );

		$result = $this->export( array( 'allow_incomplete' => true ) );
		$this->assertSame( 1, $result['files'] );
		$this->assertSame( 'ok', $result['zip']->getFromName( 'uploads/deep/ok.txt' ) );
		$this->assertStringContainsString( '.htaccess', implode( ' ', $result['notices'] ) );
		$this->assertStringContainsString( 'link.txt', implode( ' ', $result['notices'] ) );
	}

	/**
	 * The main site travels without the tables, uploads and user data of other sites.
	 */
	public function test_exports_the_main_site_on_its_own() {
		global $wpdb;
		add_user_to_blog( 1, $this->users['member'], 'editor' );
		$uploads = wp_upload_dir()['basedir'];
		wp_mkdir_p( $uploads . '/sites/' . $this->site_id );
		file_put_contents( $uploads . '/sites/' . $this->site_id . '/other.txt', 'other' );

		$result  = $this->export(
			array(
				'skip_tables'      => array( 'all' ),
				'allow_incomplete' => true,
			),
			1
		);
		$details = json_decode( $result['zip']->getFromName( 'assets/site.json' ), true );
		$this->assertSame( count( $wpdb->tables ) + 2, $result['tables'] );
		$this->assertFalse( $result['zip']->locateName( 'uploads/sites/' . $this->site_id . '/other.txt' ) );
		$this->assertContains( 'https://' . untrailingslashit( get_site( $this->site_id )->domain . get_site( $this->site_id )->path ), $details['other_site_urls'] );
		$keys = array_column( $this->rows( $result['zip'], 'usermeta' ), 'meta_key' );
		$this->assertContains( $wpdb->base_prefix . 'capabilities', $keys );
		$this->assertNotContains( $wpdb->get_blog_prefix( $this->site_id ) . 'capabilities', $keys );
	}

	/**
	 * Packages never land in a public directory, and only network administrators export.
	 */
	public function test_refuses_public_output_and_other_users() {
		foreach ( array( ABSPATH . 'site.zip', WP_CONTENT_DIR . '/site.zip', 'site.zip', '/missing/site.zip' ) as $path ) {
			try {
				( new SubsiteExporter() )->export( $this->site_id, $path );
				$this->fail( 'Accepted ' . $path );
			} catch ( MigrationException $e ) {
				$this->assertFileDoesNotExist( $path );
			}
		}
		wp_set_current_user( $this->users['member'] );
		$this->assert_export_fails( 'network administrator' );
	}
}
