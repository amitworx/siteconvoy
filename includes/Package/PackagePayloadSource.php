<?php
/**
 * Package Payload Source.
 *
 * @package SiteConvoy
 */

namespace SiteConvoy\Package;

/**
 * Class PackagePayloadSource
 *
 * Turns a caller-supplied payload source into a readable local stream.
 *
 * A source is either an already open stream or the absolute path of a regular local file.
 * Paths are opened one at a time, when needed, so a package can hold more files than the
 * process is allowed to have open.
 */
class PackagePayloadSource {

	/**
	 * Open a payload source.
	 *
	 * @param mixed $source Open stream resource or absolute local file path.
	 * @return array{stream: resource|null, owned: bool, code: string, message: string} The stream, and whether
	 *         the caller of this method must close it. On failure stream is null and code is set.
	 */
	public static function open( $source ) {
		if ( is_string( $source ) ) {
			return self::open_path( $source );
		}

		if ( ! is_resource( $source ) || 'stream' !== get_resource_type( $source ) ) {
			return self::failure( 'INVALID_STREAM_RESOURCE', 'Supplied source is not a valid stream resource or absolute file path.' );
		}

		$meta = stream_get_meta_data( $source );
		$mode = isset( $meta['mode'] ) ? (string) $meta['mode'] : '';
		if ( ! str_contains( $mode, 'r' ) && ! str_contains( $mode, '+' ) ) {
			return self::failure( 'UNREADABLE_STREAM', 'Supplied stream resource is not opened in readable mode.' );
		}

		// Allow only plain local files and PHP memory or temp streams.
		$wrapper_type = isset( $meta['wrapper_type'] ) ? strtolower( (string) $meta['wrapper_type'] ) : '';
		$stream_type  = isset( $meta['stream_type'] ) ? strtoupper( (string) $meta['stream_type'] ) : '';
		$uri          = isset( $meta['uri'] ) ? (string) $meta['uri'] : '';

		$is_local_file = 'plainfile' === $wrapper_type && 'STDIO' === $stream_type;
		$is_php_buffer = 'php' === $wrapper_type
			&& in_array( $stream_type, array( 'TEMP', 'MEMORY' ), true )
			&& ! str_starts_with( $uri, 'php://filter' );
		if ( ! $is_local_file && ! $is_php_buffer ) {
			return self::failure( 'DISALLOWED_STREAM_WRAPPER', 'Supplied stream uses an unsupported or non-local stream wrapper.' );
		}

		return self::success( $source, false );
	}

	/**
	 * Open a local file path.
	 *
	 * The final path component must be a regular file and not a symbolic link. Links in
	 * parent directories are allowed because hosts commonly symlink the uploads directory;
	 * deciding which directories may be packaged is up to the caller.
	 *
	 * @param string $path File path.
	 * @return array{stream: resource|null, owned: bool, code: string, message: string} Outcome.
	 */
	private static function open_path( $path ) {
		// A leading slash or drive letter also rules out stream wrapper URLs.
		if ( str_contains( $path, "\0" ) || ! preg_match( '#^(/|[a-zA-Z]:[/\\\\])#', $path ) ) {
			return self::failure( 'INVALID_STREAM_RESOURCE', 'Supplied source is not a valid stream resource or absolute file path.' );
		}

		clearstatcache( true, $path );
		if ( is_link( $path ) || ! is_file( $path ) ) {
			return self::failure( 'SOURCE_FILE_INVALID', 'Source path is missing or is not a regular file.' );
		}
		$expected = stat( $path );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged
		$stream = @fopen( $path, 'rb' );
		if ( false === $stream ) {
			return self::failure( 'SOURCE_FILE_UNREADABLE', 'Source file could not be opened for reading.' );
		}

		// Confirm the opened file is the one that was checked.
		$actual = fstat( $stream );
		if ( false === $expected || false === $actual || $expected['dev'] !== $actual['dev'] || $expected['ino'] !== $actual['ino'] ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $stream );
			return self::failure( 'SOURCE_FILE_INVALID', 'Source file changed while it was being opened.' );
		}

		return self::success( $stream, true );
	}

	/**
	 * Build a success outcome.
	 *
	 * @param resource $stream Readable stream.
	 * @param bool     $owned  Whether the caller of open() must close the stream.
	 * @return array{stream: resource|null, owned: bool, code: string, message: string} Outcome.
	 */
	private static function success( $stream, $owned ) {
		return array(
			'stream'  => $stream,
			'owned'   => $owned,
			'code'    => '',
			'message' => '',
		);
	}

	/**
	 * Build a failure outcome.
	 *
	 * @param string $code    Error code.
	 * @param string $message Message without any caller-supplied path.
	 * @return array{stream: resource|null, owned: bool, code: string, message: string} Outcome.
	 */
	private static function failure( $code, $message ) {
		return array(
			'stream'  => null,
			'owned'   => false,
			'code'    => $code,
			'message' => $message,
		);
	}
}
