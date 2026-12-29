<?php
/**
 * Package Entry List.
 *
 * Encodes and decodes the list of payload files stored next to the package manifest.
 *
 * @package SiteConvoy
 */

namespace SiteConvoy\Package;

/**
 * Class PackageEntryList
 *
 * The list is a JSON Lines file: one canonical JSON object per payload file, sorted by
 * path, each ending in a newline. Keeping it out of manifest.json lets the manifest stay
 * small and bounded however many files a site has, and lets readers parse the list one
 * bounded line at a time.
 */
class PackageEntryList {

	/**
	 * Archive member that holds the list.
	 *
	 * @var string
	 */
	const MEMBER_NAME = 'entries.jsonl';

	/**
	 * Maximum length of one line in bytes, including its newline.
	 *
	 * Paths are at most PackageManifestValidator::MAX_PATH_LENGTH bytes and JSON escaping
	 * can at most double them.
	 *
	 * @var int
	 */
	const MAX_LINE_LENGTH = 16384;

	/**
	 * Encode one entry as a canonical line.
	 *
	 * @param array<string, mixed> $entry Validated entry.
	 * @return string JSON object followed by a newline.
	 */
	public static function encode_line( array $entry ) {
		$canonical = array(
			'path'   => $entry['path'],
			'size'   => $entry['size'],
			'sha256' => $entry['sha256'],
		);
		if ( isset( $entry['type'] ) ) {
			$canonical['type'] = $entry['type'];
		}
		return wp_json_encode( $canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n";
	}

	/**
	 * Read a list from an untrusted stream.
	 *
	 * Only the exact canonical encoding is accepted, in strictly ascending path order. That
	 * rules out duplicate keys, duplicate paths, unknown fields and formatting differences.
	 * Entry values still need PackageManifest validation.
	 *
	 * @param resource $stream Readable stream positioned at the start of the list.
	 * @param int      $count  Number of entries the manifest declares.
	 * @return array{entries: array<int, array<string, mixed>>, size: int, sha256: string}|null Contents, or null when invalid.
	 */
	public static function read( $stream, $count ) {
		$entries  = array();
		$size     = 0;
		$hash     = hash_init( 'sha256' );
		$previous = '';

		// phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition, WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
		while ( false !== ( $line = fgets( $stream, self::MAX_LINE_LENGTH + 1 ) ) ) {
			$entry = str_ends_with( $line, "\n" ) ? json_decode( $line, true, 2 ) : null;
			if ( count( $entries ) >= $count
				|| ! is_array( $entry )
				|| ! isset( $entry['path'], $entry['size'], $entry['sha256'] )
				|| ! is_string( $entry['path'] )
				|| strcmp( $entry['path'], $previous ) <= 0
				|| self::encode_line( $entry ) !== $line
			) {
				return null;
			}

			$previous  = $entry['path'];
			$entries[] = $entry;
			$size     += strlen( $line );
			hash_update( $hash, $line );
		}

		if ( count( $entries ) !== $count ) {
			return null;
		}

		return array(
			'entries' => $entries,
			'size'    => $size,
			'sha256'  => hash_final( $hash ),
		);
	}
}
