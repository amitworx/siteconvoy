<?php
/**
 * Shared package manifest fixtures.
 *
 * @package SiteConvoy
 */

namespace SiteConvoy\Tests;

use SiteConvoy\Package\PackageArchiveInspector;
use SiteConvoy\Package\PackageEntryList;
use SiteConvoy\Package\PackageManifest;
use ZipArchive;

/**
 * Class PackageFixtures
 *
 * Fills in the required manifest fields a test does not care about. Values a test
 * supplies are never changed, so invalid values still reach the code under test.
 */
class PackageFixtures {

	/**
	 * Complete a partial source array with plausible environment values.
	 *
	 * @param array<string, mixed> $source Partial source metadata.
	 * @return array<string, mixed> Source metadata.
	 */
	public static function source( array $source ) {
		$source += array( 'base_prefix' => 'wp_' );

		return $source + array(
			'blog_prefix' => $source['base_prefix'],
			'site_url'    => 'https://example.test',
			'home_url'    => 'https://example.test',
			'wp_version'  => '6.7',
			'php_version' => '8.1.0',
			'charset'     => 'utf8mb4',
			'collate'     => 'utf8mb4_unicode_520_ci',
		);
	}

	/**
	 * Package details with fixed values.
	 *
	 * @return array<string, mixed> Package details.
	 */
	public static function details() {
		return array(
			'generated_at'   => 1767225600,
			'plugin_version' => '0.1.0-dev',
			'tables'         => array( 'wp_options', 'wp_posts' ),
		);
	}

	/**
	 * Build a manifest from a partial source array.
	 *
	 * @param string                           $mode         Migration mode.
	 * @param array<string, mixed>             $source       Partial source metadata.
	 * @param array<int, array<string, mixed>> $entries      Entries.
	 * @param bool|null                        $has_mbstring Capability override.
	 * @param bool|null                        $has_intl     Capability override.
	 * @return PackageManifest Manifest.
	 */
	public static function manifest( $mode, array $source, array $entries, $has_mbstring = null, $has_intl = null ) {
		return new PackageManifest( $mode, self::source( $source ), $entries, self::details(), $has_mbstring, $has_intl );
	}

	/**
	 * Full contents of the entry list member for a manifest.
	 *
	 * @param PackageManifest $manifest Manifest.
	 * @return string JSON Lines.
	 */
	public static function entry_list( PackageManifest $manifest ) {
		return implode( '', array_map( array( PackageEntryList::class, 'encode_line' ), $manifest->get_entries() ) );
	}

	/**
	 * Add one member with canonical package metadata.
	 *
	 * @param ZipArchive $zip     Open archive.
	 * @param string     $name    Member name.
	 * @param string     $content Member content.
	 */
	public static function add_member( ZipArchive $zip, $name, $content ) {
		$zip->addFromString( $name, $content );
		$zip->setMtimeName( $name, PackageArchiveInspector::DETERMINISTIC_MTIME );
		$zip->setCompressionName( $name, ZipArchive::CM_STORE );
		$zip->setExternalAttributesName( $name, ZipArchive::OPSYS_UNIX, PackageArchiveInspector::DETERMINISTIC_REGULAR_FILE_ATTR );
	}

	/**
	 * Add the entry list and the manifest header, in canonical order.
	 *
	 * @param ZipArchive      $zip      Open archive.
	 * @param PackageManifest $manifest Manifest.
	 */
	public static function add_metadata_members( ZipArchive $zip, PackageManifest $manifest ) {
		self::add_member( $zip, PackageEntryList::MEMBER_NAME, self::entry_list( $manifest ) );
		self::add_member( $zip, 'manifest.json', $manifest->to_canonical_json() );
	}
}
