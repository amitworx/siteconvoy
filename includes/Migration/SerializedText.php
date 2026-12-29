<?php
/**
 * Serialized Text.
 *
 * @package SiteConvoy
 */

namespace SiteConvoy\Migration;

/**
 * Class SerializedText
 *
 * Changes strings inside PHP serialized data without calling unserialize(). The data is
 * walked as text and string lengths are rewritten, so no object is ever created and
 * values of classes that are not loaded survive unchanged.
 */
class SerializedText {

	/**
	 * Nesting deeper than this is treated as not serialized.
	 *
	 * @var int
	 */
	const MAX_DEPTH = 500;

	/**
	 * Serialized data.
	 *
	 * @var string
	 */
	private $data;

	/**
	 * Read position.
	 *
	 * @var int
	 */
	private $pos = 0;

	/**
	 * Callback that receives and returns a string value.
	 *
	 * @var callable
	 */
	private $callback;

	/**
	 * Constructor.
	 *
	 * @param string   $data     Serialized data.
	 * @param callable $callback Callback that receives and returns a string value.
	 */
	private function __construct( $data, callable $callback ) {
		$this->data     = $data;
		$this->callback = $callback;
	}

	/**
	 * Apply a callback to every string value. Array keys, property names and class names are left alone.
	 *
	 * @param string   $data     Possible serialized data.
	 * @param callable $callback Callback that receives and returns a string value.
	 * @return string|null Changed data, or null when the input is not serialized data.
	 */
	public static function map_strings( $data, callable $callback ) {
		if ( ! preg_match( '/^(?:[aOCs]:\d|E:\d)/', $data ) ) {
			return null;
		}
		$parser = new self( $data, $callback );
		$result = $parser->value( 0 );
		return strlen( $data ) === $parser->pos ? $result : null;
	}

	/**
	 * Read one value.
	 *
	 * @param int $depth Nesting depth.
	 * @return string|null Rewritten value, or null when invalid.
	 */
	private function value( $depth ) {
		if ( $depth > self::MAX_DEPTH ) {
			return null;
		}

		// Numbers, booleans, null and references hold no text.
		$scalar = $this->take( '/\G(?:N;|b:[01];|i:[+-]?\d+;|d:[0-9.eE+-]+;|d:-?(?:INF|NAN);|[rR]:\d+;)/' );
		if ( null !== $scalar ) {
			return $scalar;
		}

		$head = $this->take( '/\G[sE]:\d+:"/' );
		if ( null !== $head ) {
			$text = $this->take_bytes( (int) substr( $head, 2 ), '";' );
			if ( null === $text ) {
				return null;
			}
			if ( 'E' === $head[0] ) {
				return $head . $text . '";';
			}
			$text = call_user_func( $this->callback, $text );
			return 's:' . strlen( $text ) . ':"' . $text . '";';
		}

		// Classes with their own serialized format are copied as they are.
		$head = $this->take( '/\GC:\d+:"[^"]+":\d+:\{/' );
		if ( null !== $head ) {
			$body = $this->take_bytes( (int) substr( $head, strrpos( $head, '":' ) + 2 ), '}' );
			return null === $body ? null : $head . $body . '}';
		}

		$head = $this->take( '/\G(?:a|O:\d+:"[^"]+"):\d+:\{/' );
		if ( null === $head ) {
			return null;
		}
		$count = (int) substr( $head, strrpos( $head, ':', -3 ) + 1 );
		$items = array( $head );
		for ( $i = 0; $i < $count; $i++ ) {
			$key = $this->key();
			if ( null === $key ) {
				return null;
			}
			$value = $this->value( $depth + 1 );
			if ( null === $value ) {
				return null;
			}
			$items[] = $key . $value;
		}
		if ( null === $this->take( '/\G\}/' ) ) {
			return null;
		}
		return implode( '', $items ) . '}';
	}

	/**
	 * Read one array key or property name.
	 *
	 * @return string|null Unchanged key, or null when invalid.
	 */
	private function key() {
		$key = $this->take( '/\Gi:-?\d+;/' );
		if ( null !== $key ) {
			return $key;
		}
		$head = $this->take( '/\Gs:\d+:"/' );
		if ( null === $head ) {
			return null;
		}
		$text = $this->take_bytes( (int) substr( $head, 2 ), '";' );
		return null === $text ? null : $head . $text . '";';
	}

	/**
	 * Consume text matching an anchored pattern.
	 *
	 * @param string $pattern Pattern starting with \G.
	 * @return string|null Matched text.
	 */
	private function take( $pattern ) {
		if ( 1 !== preg_match( $pattern, $this->data, $match, 0, $this->pos ) ) {
			return null;
		}
		$this->pos += strlen( $match[0] );
		return $match[0];
	}

	/**
	 * Consume a number of bytes and the terminator that must follow them.
	 *
	 * @param int    $length     Number of bytes.
	 * @param string $terminator Required terminator.
	 * @return string|null Bytes without the terminator.
	 */
	private function take_bytes( $length, $terminator ) {
		$end = $this->pos + $length;
		if ( $end > strlen( $this->data ) || substr( $this->data, $end, strlen( $terminator ) ) !== $terminator ) {
			return null;
		}
		$bytes     = substr( $this->data, $this->pos, $length );
		$this->pos = $end + strlen( $terminator );
		return $bytes;
	}
}
