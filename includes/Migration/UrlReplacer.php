<?php
/**
 * URL Replacer.
 *
 * @package SiteConvoy
 */

namespace SiteConvoy\Migration;

/**
 * Class UrlReplacer
 *
 * Replaces site URLs in database values. Matches whole hosts and whole path segments, so
 * https://example.test/shop does not match https://example.test/shopping. Handles plain,
 * protocol-relative, JSON-escaped and percent-encoded URLs, and PHP serialized data.
 */
class UrlReplacer {

	/**
	 * Map of lowercase source "host/path" to the target scheme and "host/path".
	 *
	 * @var array<string, array{scheme: string, location: string}|null>
	 */
	private $map = array();

	/**
	 * Source hosts, lowercase and with any port.
	 *
	 * @var array<int, string>
	 */
	private $hosts = array();

	/**
	 * Pattern for plain, protocol-relative and JSON-escaped URLs.
	 *
	 * @var string
	 */
	private $pattern;

	/**
	 * Pattern for percent-encoded URLs.
	 *
	 * @var string
	 */
	private $encoded_pattern;

	/**
	 * Constructor.
	 *
	 * The longest matching source URL wins, whatever the order of the map.
	 *
	 * @param array<string, string> $replacements Map of source URL to target URL.
	 * @param array<int, string>    $keep         URLs below a source URL that must not change, such as other sites.
	 * @throws MigrationException When a URL is not absolute.
	 */
	public function __construct( array $replacements, array $keep = array() ) {
		foreach ( $replacements as $from => $to ) {
			$source                           = $this->split( (string) $from );
			$this->map[ $source['location'] ] = $this->split( $to, false );
			$this->hosts[]                    = strtok( $source['location'], '/' );
		}
		foreach ( $keep as $url ) {
			$location = $this->split( $url )['location'];
			if ( ! isset( $this->map[ $location ] ) ) {
				$this->map[ $location ] = null;
			}
		}

		$this->hosts = array_values( array_unique( $this->hosts ) );
		usort( $this->hosts, fn( $a, $b ) => strlen( $b ) - strlen( $a ) );

		$plain   = implode( '|', array_map( fn( $host ) => preg_quote( $host, '~' ), $this->hosts ) );
		$encoded = implode( '|', array_map( fn( $host ) => preg_quote( rawurlencode( $host ), '~' ), $this->hosts ) );

		// Group 2 is the slash with any JSON escaping, which the replacement repeats.
		$this->pattern         = '~(?:(https?):|(?<![:\w]))(\\\\*/)\2(' . $plain . ')(?![\w-]|\.\w|:\d)((?:\2[\w.\~%+@$!*-]+)*)~i';
		$this->encoded_pattern = '~(https?)%3A(%2F)\2(' . $encoded . ')(?![\w-]|\.\w|%3A\d)((?:\2[\w.\~+@$!*-]+)*)~i';
	}

	/**
	 * Replace URLs in a database value, which may be serialized.
	 *
	 * @param string $value Value.
	 * @return string Value with URLs replaced.
	 */
	public function replace( $value ) {
		$has_host = false;
		foreach ( $this->hosts as $host ) {
			if ( false !== stripos( $value, $host ) || false !== stripos( $value, rawurlencode( $host ) ) ) {
				$has_host = true;
				break;
			}
		}
		if ( ! $has_host ) {
			return $value;
		}

		$mapped = SerializedText::map_strings( $value, array( $this, 'replace' ) );
		return null !== $mapped ? $mapped : $this->replace_text( $value );
	}

	/**
	 * Replace URLs in text that is not serialized.
	 *
	 * @param string $text Text.
	 * @return string Text with URLs replaced.
	 * @throws MigrationException When the text cannot be processed.
	 */
	private function replace_text( $text ) {
		$text = preg_replace_callback( $this->pattern, fn( $found ) => $this->replace_match( $found, ':', false ), $text );
		if ( null !== $text ) {
			$text = preg_replace_callback( $this->encoded_pattern, fn( $found ) => $this->replace_match( $found, '%3A', true ), $text );
		}
		if ( null === $text ) {
			throw new MigrationException( 'A database value is too complex for URL replacement.' );
		}
		return $text;
	}

	/**
	 * Build the replacement for one matched URL.
	 *
	 * @param array<int, string> $found      Scheme, slash, host and path groups.
	 * @param string             $colon      Colon in the encoding of the match.
	 * @param bool               $is_encoded Whether the match is percent-encoded.
	 * @return string Replacement, or the match itself when nothing applies.
	 */
	private function replace_match( array $found, $colon, $is_encoded ) {
		$slash    = $found[2];
		$segments = '' === $found[4] ? array() : explode( strtolower( $slash ), str_ireplace( $slash, strtolower( $slash ), substr( $found[4], strlen( $slash ) ) ) );
		$host     = strtolower( $is_encoded ? rawurldecode( $found[3] ) : $found[3] );

		for ( $length = count( $segments ); $length >= 0; $length-- ) {
			$kept     = array_slice( $segments, $length );
			$location = strtolower( implode( '/', array_merge( array( $host ), array_slice( $segments, 0, $length ) ) ) );
			$suffix   = '';
			if ( ! array_key_exists( $location, $this->map ) && $length > 0 && ! $kept ) {
				// Punctuation that ends a sentence is not part of the URL.
				$trimmed  = rtrim( $location, '.!*' );
				$suffix   = substr( $location, strlen( $trimmed ) );
				$location = $trimmed;
			}
			if ( ! array_key_exists( $location, $this->map ) ) {
				continue;
			}
			$target = $this->map[ $location ];
			if ( null === $target ) {
				return $found[0];
			}

			$parts    = explode( '/', $target['location'] );
			$parts[0] = $is_encoded ? rawurlencode( $parts[0] ) : $parts[0];
			return ( '' === $found[1] ? '' : $target['scheme'] . $colon )
				. $slash . $slash
				. implode( $slash, array_merge( $parts, $kept ) )
				. $suffix;
		}
		return $found[0];
	}

	/**
	 * Split a URL into its scheme and location.
	 *
	 * @param string $url       Absolute HTTP or HTTPS URL.
	 * @param bool   $lowercase Whether to lowercase the location for matching.
	 * @return array{scheme: string, location: string} Parts, without a trailing slash.
	 * @throws MigrationException When the URL is not absolute.
	 */
	private function split( $url, $lowercase = true ) {
		if ( ! preg_match( '~^(https?)://([^/?#]+[^?#]*)$~i', $url, $found ) ) {
			throw new MigrationException( 'Site URLs must be absolute HTTP or HTTPS URLs.' );
		}
		$location = rtrim( $found[2], '/' );
		return array(
			'scheme'   => strtolower( $found[1] ),
			'location' => $lowercase ? strtolower( $location ) : $location,
		);
	}
}
