<?php
/**
 * Plugin Name: SiteConvoy
 * Plugin URI: https://github.com/amitworx/siteconvoy
 * Description: WordPress multisite migration plugin.
 * Version: 0.1.0-dev
 * Requires at least: 6.7
 * Requires PHP: 8.1
 * Author: Amit Sharma
 * Author URI: https://github.com/amitworx
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: siteconvoy
 * Network: true
 *
 * @package SiteConvoy
 */

// Direct access protection.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Define core constants.
if ( ! defined( 'SITECONVOY_VERSION' ) ) {
	define( 'SITECONVOY_VERSION', '0.1.0-dev' );
}

if ( ! defined( 'SITECONVOY_FILE' ) ) {
	define( 'SITECONVOY_FILE', __FILE__ );
}

if ( ! defined( 'SITECONVOY_PATH' ) ) {
	define( 'SITECONVOY_PATH', plugin_dir_path( __FILE__ ) );
}

// Load read-only contracts, source discovery, and preflight classes.
require_once SITECONVOY_PATH . 'includes/Contracts/MigrationMode.php';
require_once SITECONVOY_PATH . 'includes/Contracts/PreflightFinding.php';
require_once SITECONVOY_PATH . 'includes/Contracts/PreflightReport.php';
require_once SITECONVOY_PATH . 'includes/Contracts/MigrationPlan.php';
require_once SITECONVOY_PATH . 'includes/Discovery/CoreTableCatalog.php';
require_once SITECONVOY_PATH . 'includes/Discovery/SourceDiscoveryService.php';
require_once SITECONVOY_PATH . 'includes/Preflight/PreflightService.php';
require_once SITECONVOY_PATH . 'includes/Planning/MigrationScopePlanner.php';
require_once SITECONVOY_PATH . 'includes/Package/PackageManifestValidator.php';
require_once SITECONVOY_PATH . 'includes/Package/PackageEntryList.php';
require_once SITECONVOY_PATH . 'includes/Package/PackageManifest.php';
require_once SITECONVOY_PATH . 'includes/Package/PackageVerificationResult.php';
require_once SITECONVOY_PATH . 'includes/Package/PackagePayloadSource.php';
require_once SITECONVOY_PATH . 'includes/Package/PackageStreamVerifier.php';
require_once SITECONVOY_PATH . 'includes/Package/PackageArchiveWriterResult.php';
require_once SITECONVOY_PATH . 'includes/Package/PackageArchiveWriter.php';
require_once SITECONVOY_PATH . 'includes/Package/PackageArchiveInspectionResult.php';
require_once SITECONVOY_PATH . 'includes/Package/PackageArchiveInspector.php';
require_once SITECONVOY_PATH . 'includes/Package/PackageArchiveStagingResult.php';
require_once SITECONVOY_PATH . 'includes/Package/PackageArchiveStager.php';
require_once SITECONVOY_PATH . 'includes/Migration/MigrationException.php';
require_once SITECONVOY_PATH . 'includes/Migration/SerializedText.php';
require_once SITECONVOY_PATH . 'includes/Migration/UrlReplacer.php';
require_once SITECONVOY_PATH . 'includes/Migration/TableFile.php';
require_once SITECONVOY_PATH . 'includes/Migration/WorkDirectory.php';
require_once SITECONVOY_PATH . 'includes/Migration/SubsiteExporter.php';
require_once SITECONVOY_PATH . 'includes/Migration/SiteBackup.php';
require_once SITECONVOY_PATH . 'includes/Migration/TableLoader.php';
require_once SITECONVOY_PATH . 'includes/Migration/StandaloneImporter.php';

/**
 * Plugin initialization hook.
 *
 * Intentionally does nothing: migrations only run from WP-CLI, never during web requests.
 *
 * @return void
 */
function siteconvoy_init() {
	// Nothing to do until there is an admin screen.
}
add_action( 'plugins_loaded', 'siteconvoy_init' );

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once SITECONVOY_PATH . 'includes/Cli/Command.php';
	WP_CLI::add_command( 'siteconvoy', \SiteConvoy\Cli\Command::class );
}
