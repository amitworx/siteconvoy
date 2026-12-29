<?php
/**
 * Package Manifest Value Object.
 *
 * Implements deterministic package manifest contract for SiteConvoy migration packages.
 *
 * @package SiteConvoy
 */

namespace SiteConvoy\Package;

use JsonSerializable;
use InvalidArgumentException;
use SiteConvoy\Contracts\MigrationMode;

/**
 * Class PackageManifest
 */
class PackageManifest implements JsonSerializable {

	/**
	 * Canonical package manifest format version.
	 *
	 * @var string
	 */
	const FORMAT_VERSION = '1.0';

	/**
	 * Canonical migration mode.
	 *
	 * @var string
	 */
	private $mode;

	/**
	 * Normalized source environment metadata.
	 *
	 * @var array<string, mixed>
	 */
	private $source;

	/**
	 * Canonical sorted list of payload entries.
	 *
	 * @var array<int, array{path: string, size: int, sha256: string}>
	 */
	private $entries;

	/**
	 * Package creation time as a Unix timestamp.
	 *
	 * @var int
	 */
	private $generated_at;

	/**
	 * Version of SiteConvoy that created the package.
	 *
	 * @var string
	 */
	private $plugin_version;

	/**
	 * Sorted names of the source database tables in the package.
	 *
	 * @var array<int, string>
	 */
	private $tables;

	/**
	 * Summary that ties the entry list to the manifest header.
	 *
	 * @var array{count: int, payload_bytes: int, list_size: int, list_sha256: string}
	 */
	private $entries_summary;

	/**
	 * Constructor.
	 *
	 * @param string                           $mode         Migration mode.
	 * @param array<string, mixed>             $source       Source metadata.
	 * @param array<int, array<string, mixed>> $entries      List of package entries.
	 * @param array<string, mixed>             $details      Package details: generated_at, plugin_version and tables.
	 * @param bool|null                        $has_mbstring Optional capability flag for mbstring (defaults to runtime check).
	 * @param bool|null                        $has_intl     Optional capability flag for intl (defaults to runtime check).
	 *
	 * @throws InvalidArgumentException When arguments are invalid.
	 */
	public function __construct( $mode, array $source, array $entries, array $details, $has_mbstring = null, $has_intl = null ) {
		if ( ! MigrationMode::is_valid( $mode ) ) {
			throw new InvalidArgumentException( 'Invalid migration mode specified.' );
		}

		$this->mode   = $mode;
		$this->source = self::validate_and_normalize_source( $mode, $source );
		$this->set_details( $details );

		$runtime_intl     = function_exists( 'normalizer_normalize' );
		$runtime_mbstring = function_exists( 'mb_convert_case' ) && defined( 'MB_CASE_FOLD' ) && function_exists( 'mb_check_encoding' );

		// Capability overrides can only disable/simulate missing support (false), never force/elevate support (true).
		$has_intl     = $runtime_intl && ( null === $has_intl || false !== $has_intl );
		$has_mbstring = $runtime_mbstring && ( null === $has_mbstring || false !== $has_mbstring );

		// Validate and normalize entries.
		$normalized_entries = array();
		$seen_paths         = array();
		$seen_keys          = array();

		foreach ( $entries as $entry ) {
			$validation = PackageManifestValidator::validate_entry( $entry, $has_intl, $has_mbstring );
			if ( ! $validation['valid'] ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
				throw new InvalidArgumentException( sprintf( 'Invalid manifest entry: %s', $validation['error'] ) );
			}

			$path     = $entry['path'];
			$is_ascii = ( 0 === preg_match( '/[^\x20-\x7E]/', $path ) );

			// Names that differ only by case or Unicode composition are the same file on some systems.
			// validate_entry() has already refused non-ASCII paths when intl or mbstring is missing.
			$collision_key = $is_ascii ? strtolower( $path ) : self::unicode_collision_key( $path );

			if ( isset( $seen_paths[ $path ] ) ) {
				throw new InvalidArgumentException( 'Duplicate entry path detected in manifest.' );
			}

			if ( isset( $seen_keys[ $collision_key ] ) ) {
				throw new InvalidArgumentException( 'Case-collision duplicate entry path detected.' );
			}

			$seen_paths[ $path ]         = true;
			$seen_keys[ $collision_key ] = true;

			$normalized_entry = array(
				'path'   => $path,
				'size'   => (int) $entry['size'],
				'sha256' => strtolower( (string) $entry['sha256'] ),
			);
			if ( isset( $entry['type'] ) ) {
				$normalized_entry['type'] = (string) $entry['type'];
			}

			$normalized_entries[] = $normalized_entry;
		}

		// Sort deterministically by canonical path.
		usort(
			$normalized_entries,
			function ( $a, $b ) {
				return strcmp( $a['path'], $b['path'] );
			}
		);

		$this->entries         = $normalized_entries;
		$this->entries_summary = self::summarize_entries( $normalized_entries );
	}

	/**
	 * Get the key two paths share when a filesystem could treat them as the same name.
	 *
	 * @param string $path Valid UTF-8 path.
	 * @return string Case-folded, canonically decomposed path.
	 */
	private static function unicode_collision_key( $path ) {
		$decomposed = (string) normalizer_normalize( $path, \Normalizer::FORM_D );
		return (string) normalizer_normalize( mb_convert_case( $decomposed, MB_CASE_FOLD, 'UTF-8' ), \Normalizer::FORM_D );
	}

	/**
	 * Summarize sorted entries for the manifest header.
	 *
	 * @param array<int, array<string, mixed>> $entries Sorted entries.
	 * @return array{count: int, payload_bytes: int, list_size: int, list_sha256: string} Summary.
	 * @throws InvalidArgumentException When the total size is too large to represent.
	 */
	private static function summarize_entries( array $entries ) {
		$payload_bytes = 0;
		$list_size     = 0;
		$hash          = hash_init( 'sha256' );
		foreach ( $entries as $entry ) {
			$line           = PackageEntryList::encode_line( $entry );
			$payload_bytes += $entry['size'];
			$list_size     += strlen( $line );
			hash_update( $hash, $line );
		}

		// Integer overflow turns the total into a float.
		if ( ! is_int( $payload_bytes ) ) {
			throw new InvalidArgumentException( 'Total payload size is too large.' );
		}

		return array(
			'count'         => count( $entries ),
			'payload_bytes' => $payload_bytes,
			'list_size'     => $list_size,
			'list_sha256'   => hash_final( $hash ),
		);
	}

	/**
	 * Validate and store package details.
	 *
	 * @param array<string, mixed> $details Package details.
	 * @throws InvalidArgumentException When a detail is missing or invalid.
	 */
	private function set_details( array $details ) {
		if ( array_diff( array_keys( $details ), array( 'generated_at', 'plugin_version', 'tables' ) ) ) {
			throw new InvalidArgumentException( 'Unexpected key in package details.' );
		}

		if ( ! isset( $details['generated_at'] ) || ! is_int( $details['generated_at'] ) || $details['generated_at'] <= 0 ) {
			throw new InvalidArgumentException( 'Package generated_at must be a positive Unix timestamp.' );
		}

		if ( ! isset( $details['plugin_version'] ) || ! self::is_version( $details['plugin_version'] ) ) {
			throw new InvalidArgumentException( 'Package plugin_version must be a version number.' );
		}

		if ( ! isset( $details['tables'] ) || ! is_array( $details['tables'] ) ) {
			throw new InvalidArgumentException( 'Package tables must be a list of table names.' );
		}
		$tables = array();
		foreach ( $details['tables'] as $table ) {
			if ( ! is_string( $table ) || ! preg_match( '/^[A-Za-z0-9_$-]{1,64}$/D', $table ) ) {
				throw new InvalidArgumentException( 'Package tables contains an invalid table name.' );
			}
			$tables[] = $table;
		}
		if ( count( array_unique( $tables ) ) !== count( $tables ) ) {
			throw new InvalidArgumentException( 'Package tables contains a duplicate table name.' );
		}
		sort( $tables, SORT_STRING );

		$this->generated_at   = $details['generated_at'];
		$this->plugin_version = $details['plugin_version'];
		$this->tables         = $tables;
	}

	/**
	 * Check for a version number, including distribution suffixes such as 8.3.6-0ubuntu0.24.04.1.
	 *
	 * @param mixed $value Value to check.
	 * @return bool True for a version number.
	 */
	private static function is_version( $value ) {
		return is_string( $value ) && 1 === preg_match( '/^[0-9][0-9A-Za-z.+~_-]{0,63}$/D', $value );
	}

	/**
	 * Check for an absolute HTTP or HTTPS site URL without credentials, query or fragment.
	 *
	 * @param mixed $value Value to check.
	 * @return bool True for a usable site URL.
	 */
	private static function is_site_url( $value ) {
		return is_string( $value )
			&& strlen( $value ) <= 2048
			&& 1 === preg_match( '#^https?://[^\s\x00-\x1F\x7F/?\#@\\\\]+(/[^\s\x00-\x1F\x7F?\#\\\\]*)?$#Diu', $value );
	}

	/**
	 * Validate and normalize source topology metadata.
	 *
	 * @param string               $mode   Migration mode.
	 * @param array<string, mixed> $source Raw source metadata.
	 * @return array<string, mixed> Normalized source metadata.
	 * @throws InvalidArgumentException When source metadata is invalid.
	 */
	public static function validate_and_normalize_source( $mode, array $source ) {
		$allowed_keys = array( 'is_multisite', 'network_id', 'site_id', 'site_count', 'base_prefix', 'blog_prefix', 'site_url', 'home_url', 'wp_version', 'php_version', 'charset', 'collate' );
		foreach ( array_keys( $source ) as $key ) {
			if ( ! in_array( $key, $allowed_keys, true ) ) {
				throw new InvalidArgumentException( 'Unexpected key in source topology metadata.' );
			}
		}

		if ( ! isset( $source['is_multisite'] ) || ! is_bool( $source['is_multisite'] ) ) {
			throw new InvalidArgumentException( 'Source metadata must define boolean "is_multisite".' );
		}

		$is_multisite = $source['is_multisite'];
		$network_id   = array_key_exists( 'network_id', $source ) ? $source['network_id'] : null;
		$site_id      = array_key_exists( 'site_id', $source ) ? $source['site_id'] : null;
		$site_count   = array_key_exists( 'site_count', $source ) ? $source['site_count'] : null;
		$base_prefix  = array_key_exists( 'base_prefix', $source ) ? $source['base_prefix'] : null;

		if ( null !== $network_id && ( ! is_int( $network_id ) || $network_id <= 0 ) ) {
			throw new InvalidArgumentException( 'Source network_id must be a positive integer or null.' );
		}

		if ( null !== $site_id && ( ! is_int( $site_id ) || $site_id <= 0 ) ) {
			throw new InvalidArgumentException( 'Source site_id must be a positive integer or null.' );
		}

		if ( null !== $site_count && ( ! is_int( $site_count ) || $site_count <= 0 ) ) {
			throw new InvalidArgumentException( 'Source site_count must be a positive integer or null.' );
		}

		if ( ! is_string( $base_prefix ) || '' === $base_prefix ) {
			throw new InvalidArgumentException( 'Source base_prefix must be a non-empty string.' );
		}
		// Enforce WordPress table prefix syntax: conservative alphanumeric and underscore grammar.
		if ( ! preg_match( '/^[a-zA-Z0-9_]+$/D', $base_prefix ) ) {
			throw new InvalidArgumentException( 'Source base_prefix contains invalid characters; only alphanumeric characters and underscores are permitted.' );
		}

		// Enforce mode-specific topology invariants.
		switch ( $mode ) {
			case MigrationMode::SUBSITE_TO_STANDALONE:
			case MigrationMode::SUBSITE_TO_MULTISITE:
				if ( ! $is_multisite ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
					throw new InvalidArgumentException( sprintf( 'Mode "%s" requires source is_multisite=true.', $mode ) );
				}
				if ( ! is_int( $network_id ) || $network_id <= 0 ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
					throw new InvalidArgumentException( sprintf( 'Mode "%s" requires positive integer source network_id.', $mode ) );
				}
				if ( ! is_int( $site_id ) || $site_id <= 0 ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
					throw new InvalidArgumentException( sprintf( 'Mode "%s" requires positive integer source site_id.', $mode ) );
				}
				break;

			case MigrationMode::FULL_NETWORK_TO_NEW_ENV:
				if ( ! $is_multisite ) {
					throw new InvalidArgumentException( 'Mode full_network_to_new_env requires source is_multisite=true.' );
				}
				if ( ! is_int( $network_id ) || $network_id <= 0 ) {
					throw new InvalidArgumentException( 'Mode full_network_to_new_env requires positive integer source network_id.' );
				}
				if ( null !== $site_id ) {
					throw new InvalidArgumentException( 'Mode full_network_to_new_env must not specify a single source site_id.' );
				}
				break;

			case MigrationMode::STANDALONE_TO_SUBSITE:
				if ( $is_multisite ) {
					throw new InvalidArgumentException( 'Mode standalone_to_subsite requires source is_multisite=false.' );
				}
				if ( null !== $network_id ) {
					throw new InvalidArgumentException( 'Mode standalone_to_subsite must not specify network_id.' );
				}
				if ( ! is_int( $site_id ) || $site_id <= 0 ) {
					throw new InvalidArgumentException( 'Mode standalone_to_subsite requires positive integer source site_id (typically 1).' );
				}
				break;
		}

		// A subsite uses the network prefix (the main site) or the network prefix plus its ID.
		$valid_blog_prefixes = array( $base_prefix );
		if ( $is_multisite && null !== $site_id ) {
			$valid_blog_prefixes[] = $base_prefix . $site_id . '_';
		}
		if ( ! isset( $source['blog_prefix'] ) || ! in_array( $source['blog_prefix'], $valid_blog_prefixes, true ) ) {
			throw new InvalidArgumentException( 'Source blog_prefix does not match base_prefix and site_id.' );
		}

		foreach ( array( 'site_url', 'home_url' ) as $key ) {
			if ( ! isset( $source[ $key ] ) || ! self::is_site_url( $source[ $key ] ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
				throw new InvalidArgumentException( sprintf( 'Source %s must be an absolute HTTP or HTTPS URL.', $key ) );
			}
		}

		foreach ( array( 'wp_version', 'php_version' ) as $key ) {
			if ( ! isset( $source[ $key ] ) || ! self::is_version( $source[ $key ] ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
				throw new InvalidArgumentException( sprintf( 'Source %s must be a version number.', $key ) );
			}
		}

		if ( ! isset( $source['charset'] ) || ! is_string( $source['charset'] ) || ! preg_match( '/^[A-Za-z0-9_]{1,64}$/D', $source['charset'] ) ) {
			throw new InvalidArgumentException( 'Source charset must be a database character set name.' );
		}
		// WordPress leaves the collation empty when the server default is used.
		if ( ! isset( $source['collate'] ) || ! is_string( $source['collate'] ) || ! preg_match( '/^[A-Za-z0-9_]{0,64}$/D', $source['collate'] ) ) {
			throw new InvalidArgumentException( 'Source collate must be a database collation name or an empty string.' );
		}

		$normalized = array(
			'is_multisite' => $is_multisite,
		);
		if ( array_key_exists( 'network_id', $source ) ) {
			$normalized['network_id'] = $network_id;
		}
		if ( array_key_exists( 'site_id', $source ) ) {
			$normalized['site_id'] = $site_id;
		}
		if ( array_key_exists( 'site_count', $source ) ) {
			$normalized['site_count'] = $site_count;
		}
		foreach ( array( 'base_prefix', 'blog_prefix', 'site_url', 'home_url', 'wp_version', 'php_version', 'charset', 'collate' ) as $key ) {
			$normalized[ $key ] = $source[ $key ];
		}

		return $normalized;
	}

	/**
	 * Validate the shape of an untrusted manifest header.
	 *
	 * This makes the declared entry count safe to use before the entry list is read.
	 * from_array() validates the values.
	 *
	 * @param array<string, mixed> $data Raw untrusted manifest header.
	 * @throws InvalidArgumentException When the header is malformed or format_version is unsupported.
	 */
	public static function validate_header( array $data ) {
		$required_keys = array( 'format_version', 'generated_at', 'plugin_version', 'mode', 'source', 'tables', 'entries' );
		foreach ( array_keys( $data ) as $key ) {
			if ( ! in_array( $key, $required_keys, true ) ) {
				throw new InvalidArgumentException( 'Unexpected top-level property in manifest.' );
			}
		}

		foreach ( $required_keys as $required_key ) {
			if ( ! array_key_exists( $required_key, $data ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
				throw new InvalidArgumentException( sprintf( 'Missing required top-level property "%s" in manifest.', $required_key ) );
			}
		}

		if ( ! is_string( $data['format_version'] ) || self::FORMAT_VERSION !== $data['format_version'] ) {
			throw new InvalidArgumentException( 'Unsupported format_version in manifest. Only version 1.0 is supported.' );
		}

		if ( ! is_string( $data['mode'] ) ) {
			throw new InvalidArgumentException( 'Manifest property "mode" must be a string.' );
		}

		if ( ! is_array( $data['source'] ) ) {
			throw new InvalidArgumentException( 'Manifest property "source" must be an associative array.' );
		}

		if ( ! is_array( $data['entries'] )
			|| array( 'count', 'payload_bytes', 'list_size', 'list_sha256' ) !== array_keys( $data['entries'] )
			|| ! is_int( $data['entries']['count'] )
			|| $data['entries']['count'] < 0
		) {
			throw new InvalidArgumentException( 'Manifest property "entries" must summarize the entry list.' );
		}
	}

	/**
	 * Instantiate and strictly validate PackageManifest from untrusted data.
	 *
	 * @param array<string, mixed>             $data    Raw untrusted manifest header.
	 * @param array<int, array<string, mixed>> $entries Raw untrusted entries from the entry list.
	 * @return self Validated PackageManifest instance.
	 * @throws InvalidArgumentException When data is invalid or the entries do not match the header.
	 */
	public static function from_array( array $data, array $entries ) {
		self::validate_header( $data );

		$manifest = new self(
			$data['mode'],
			$data['source'],
			$entries,
			array(
				'generated_at'   => $data['generated_at'],
				'plugin_version' => $data['plugin_version'],
				'tables'         => $data['tables'],
			)
		);

		if ( $manifest->entries_summary !== $data['entries'] ) {
			throw new InvalidArgumentException( 'Manifest entry summary does not match the entry list.' );
		}

		return $manifest;
	}

	/**
	 * Get format version.
	 *
	 * @return string
	 */
	public function get_format_version() {
		return self::FORMAT_VERSION;
	}

	/**
	 * Get migration mode.
	 *
	 * @return string
	 */
	public function get_mode() {
		return $this->mode;
	}

	/**
	 * Get source topology metadata.
	 *
	 * @return array<string, mixed>
	 */
	public function get_source() {
		return $this->source;
	}

	/**
	 * Get entries.
	 *
	 * @return array<int, array{path: string, size: int, sha256: string}>
	 */
	public function get_entries() {
		return $this->entries;
	}

	/**
	 * Get package creation time.
	 *
	 * @return int Unix timestamp.
	 */
	public function get_generated_at() {
		return $this->generated_at;
	}

	/**
	 * Get the SiteConvoy version that created the package.
	 *
	 * @return string
	 */
	public function get_plugin_version() {
		return $this->plugin_version;
	}

	/**
	 * Get source database table names.
	 *
	 * @return array<int, string>
	 */
	public function get_tables() {
		return $this->tables;
	}

	/**
	 * Get the summary of the entry list.
	 *
	 * @return array{count: int, payload_bytes: int, list_size: int, list_sha256: string}
	 */
	public function get_entries_summary() {
		return $this->entries_summary;
	}

	/**
	 * Convert the manifest header to an associative array. Entries are stored separately in the entry list.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array() {
		return array(
			'format_version' => self::FORMAT_VERSION,
			'generated_at'   => $this->generated_at,
			'plugin_version' => $this->plugin_version,
			'mode'           => $this->mode,
			'source'         => $this->source,
			'tables'         => $this->tables,
			'entries'        => $this->entries_summary,
		);
	}

	/**
	 * Get the exact bytes of manifest.json.
	 *
	 * @return string|false JSON, or false when encoding fails.
	 */
	public function to_canonical_json() {
		return wp_json_encode( $this, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	/**
	 * JSON serialization handler.
	 *
	 * @return array<string, mixed>
	 */
	#[\ReturnTypeWillChange]
	public function jsonSerialize() {
		return $this->to_array();
	}
}
