<?php
/**
 * Integration tests for plugins that register tables on $wpdb, as WooCommerce does.
 *
 * @package SiteConvoy
 */

namespace SiteConvoy\Tests;

use WP_UnitTestCase;
use SiteConvoy\Contracts\MigrationMode;
use SiteConvoy\Discovery\SourceDiscoveryService;
use SiteConvoy\Planning\MigrationScopePlanner;

/**
 * Class PluginTablesIntegrationTest
 */
class PluginTablesIntegrationTest extends WP_UnitTestCase {

	/**
	 * Tables WooCommerce appends to wpdb::$tables on every request.
	 *
	 * @var array<int, string>
	 */
	const WOOCOMMERCE_TABLES = array(
		'woocommerce_payment_tokenmeta',
		'woocommerce_order_itemmeta',
		'wc_product_meta_lookup',
		'wc_tax_rate_classes',
		'wc_reserved_stock',
	);

	/**
	 * Original wpdb::$tables value.
	 *
	 * @var array<int, string>
	 */
	private $original_tables;

	/**
	 * Site under test.
	 *
	 * @var int
	 */
	private $site_id = 1;

	/**
	 * Set up a site and register the WooCommerce tables.
	 */
	public function set_up() {
		global $wpdb;
		parent::set_up();

		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin_id );
		}
		wp_set_current_user( $admin_id );

		// SHOW TABLES does not list temporary tables, so create real ones.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		if ( is_multisite() ) {
			$this->site_id = self::factory()->blog->create();
		}

		$this->original_tables = $wpdb->tables;
		$wpdb->tables          = array_merge( $wpdb->tables, self::WOOCOMMERCE_TABLES );
	}

	/**
	 * Restore the database and wpdb.
	 */
	public function tear_down() {
		global $wpdb;
		foreach ( self::WOOCOMMERCE_TABLES as $table ) {
			$table = $wpdb->get_blog_prefix( $this->site_id ) . $table;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
		}
		$wpdb->tables = $this->original_tables;

		if ( is_multisite() ) {
			$core_tables = $wpdb->tables( 'blog', true, $this->site_id );
			wp_delete_site( $this->site_id );
			foreach ( $core_tables as $table ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
			}
		}
		parent::tear_down();
	}

	/**
	 * Modes available on this runtime.
	 *
	 * @return array<string, int|null> Mode to site ID.
	 */
	private function modes() {
		return is_multisite()
			? array(
				MigrationMode::SUBSITE_TO_STANDALONE   => $this->site_id,
				MigrationMode::FULL_NETWORK_TO_NEW_ENV => null,
			)
			: array( MigrationMode::STANDALONE_TO_SUBSITE => 1 );
	}

	/**
	 * A site without shop tables is not blocked because WooCommerce is loaded.
	 */
	public function test_missing_plugin_tables_do_not_block_a_migration() {
		foreach ( $this->modes() as $mode => $site_id ) {
			$plan = ( new MigrationScopePlanner() )->plan( $mode, $site_id );

			$missing = array();
			foreach ( $plan->get_tables() as $group ) {
				foreach ( $group as $table ) {
					if ( 'missing' === $table['status'] ) {
						$missing[] = $table['table_name'];
					}
				}
			}
			$this->assertSame( array(), $missing, $mode );
			$this->assertNotSame( 'blocked', $plan->get_status(), $mode );
		}
	}

	/**
	 * Shop tables that do exist are reported for review, not silently treated as core.
	 */
	public function test_existing_plugin_tables_are_reported_for_review() {
		global $wpdb;
		$shop_table = $wpdb->get_blog_prefix( $this->site_id ) . 'wc_reserved_stock';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "CREATE TABLE `{$shop_table}` (order_id BIGINT PRIMARY KEY)" );

		$inventory = ( new SourceDiscoveryService() )->discover( $this->site_id );
		$this->assertContains( $shop_table, $inventory['tables']['unknown_custom']['blog_prefix_matched'] );

		foreach ( $this->modes() as $mode => $site_id ) {
			$tables = ( new MigrationScopePlanner() )->plan( $mode, $site_id )->get_tables();
			$this->assertContains( $shop_table, array_column( $tables['unresolved'], 'table_name' ), $mode );
		}
	}
}
