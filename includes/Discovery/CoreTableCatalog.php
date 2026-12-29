<?php
/**
 * Core Table Catalog.
 *
 * @package SiteConvoy
 */

namespace SiteConvoy\Discovery;

// Direct access protection.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CoreTableCatalog
 *
 * Lists the tables WordPress itself owns.
 *
 * Plugins may append their own tables to wpdb::$tables at runtime; WooCommerce does so on
 * every request. wpdb::tables() then returns those names for every site, including sites
 * that never had the plugin, so its result cannot be used directly as a list of required
 * core tables.
 */
class CoreTableCatalog {

	/**
	 * Get core tables for a wpdb scope.
	 *
	 * @param \wpdb  $wpdb    WordPress database object.
	 * @param string $scope   A wpdb::tables() scope, such as 'blog', 'global', 'ms_global' or 'old'.
	 * @param int    $blog_id Site ID used for the table prefix.
	 * @return array<string, string> Map of logical table name to prefixed table name.
	 */
	public static function tables( $wpdb, $scope, $blog_id ) {
		return array_intersect_key(
			$wpdb->tables( $scope, true, $blog_id ),
			array_fill_keys( self::core_names(), true )
		);
	}

	/**
	 * Logical table names declared by the wpdb class, before any runtime additions.
	 *
	 * @return array<int, string> Logical table names.
	 */
	private static function core_names() {
		$defaults = get_class_vars( 'wpdb' );
		$names    = array();
		foreach ( array( 'tables', 'global_tables', 'ms_global_tables', 'old_tables', 'old_ms_global_tables' ) as $property ) {
			$names = array_merge( $names, isset( $defaults[ $property ] ) ? $defaults[ $property ] : array() );
		}
		return $names;
	}
}
