<?php
/**
 * URL replacement tests.
 *
 * @package SiteConvoy
 */

namespace SiteConvoy\Tests;

use PHPUnit\Framework\TestCase;
use SiteConvoy\Migration\UrlReplacer;

/**
 * Class UrlReplacerUnitTest
 */
class UrlReplacerUnitTest extends TestCase {

	/**
	 * Replacer for the subsite https://net.test/shop.
	 *
	 * @return UrlReplacer Replacer.
	 */
	private function replacer() {
		return new UrlReplacer(
			array(
				'https://net.test/shop' => 'http://new.example:8080/my',
				'https://net.test/shop/wp-content/uploads/sites/2' => 'http://new.example:8080/my/media',
			)
		);
	}

	/**
	 * Values and expected results.
	 *
	 * @return array<string, array<int, string>>
	 */
	public function values() {
		return array(
			'link'                => array( '<a href="https://net.test/shop/cart/?a=1#b">', '<a href="http://new.example:8080/my/cart/?a=1#b">' ),
			'exact'               => array( 'https://net.test/shop', 'http://new.example:8080/my' ),
			'trailing slash'      => array( 'https://net.test/shop/', 'http://new.example:8080/my/' ),
			'other scheme'        => array( 'http://net.test/shop/a', 'http://new.example:8080/my/a' ),
			'protocol relative'   => array( 'src="//net.test/shop/a"', 'src="//new.example:8080/my/a"' ),
			'upload path'         => array( 'https://net.test/shop/wp-content/uploads/sites/2/2026/a.jpg 300w', 'http://new.example:8080/my/media/2026/a.jpg 300w' ),
			'JSON'                => array( '{"u":"https:\/\/net.test\/shop\/a"}', '{"u":"http:\/\/new.example:8080\/my\/a"}' ),
			'JSON in JSON'        => array( 'https:\\\\\/\\\\\/net.test\\\\\/shop', 'http:\\\\\/\\\\\/new.example:8080\\\\\/my' ),
			'percent encoded'     => array( '?r=https%3A%2F%2Fnet.test%2Fshop%2Fa&b', '?r=http%3A%2F%2Fnew.example%3A8080%2Fmy%2Fa&b' ),
			'lower percent'       => array( '?r=https%3a%2f%2fnet.test%2fshop%2fa', '?r=http%3A%2f%2fnew.example%3A8080%2fmy%2fa' ),
			'case'                => array( 'https://NET.test/Shop/ABC', 'http://new.example:8080/my/ABC' ),
			'end of sentence'     => array( 'See https://net.test/shop. Or https://net.test/shop, ok', 'See http://new.example:8080/my. Or http://new.example:8080/my, ok' ),
			'curly quote'         => array( '“https://net.test/shop”', '“http://new.example:8080/my”' ),
			'similar path'        => array( 'https://net.test/shopping', 'https://net.test/shopping' ),
			'similar file'        => array( 'https://net.test/shop.html', 'https://net.test/shop.html' ),
			'main site'           => array( 'https://net.test/about', 'https://net.test/about' ),
			'longer host'         => array( 'https://net.test.evil.example/shop', 'https://net.test.evil.example/shop' ),
			'subdomain'           => array( 'https://a.net.test/shop', 'https://a.net.test/shop' ),
			'other port'          => array( 'https://net.test:99/shop', 'https://net.test:99/shop' ),
			'email and bare host' => array( 'me@net.test net.test/shop', 'me@net.test net.test/shop' ),
			'several'             => array( 'https://net.test/shop/a https://net.test/shop/b', 'http://new.example:8080/my/a http://new.example:8080/my/b' ),
		);
	}

	/**
	 * URLs are replaced in every encoding, and near misses are left alone.
	 *
	 * @dataProvider values
	 *
	 * @param string $value    Value.
	 * @param string $expected Expected result.
	 */
	public function test_replaces_urls( $value, $expected ) {
		$this->assertSame( $expected, $this->replacer()->replace( $value ) );
	}

	/**
	 * A target that contains the source is not replaced twice.
	 */
	public function test_does_not_replace_its_own_output() {
		$replacer = new UrlReplacer( array( 'https://net.test' => 'https://net.test/old' ) );
		$this->assertSame( 'https://net.test/old/a', $replacer->replace( 'https://net.test/a' ) );
	}

	/**
	 * Other sites below the main site keep their URLs.
	 */
	public function test_keeps_other_sites() {
		$replacer = new UrlReplacer( array( 'https://net.test' => 'https://new.test' ), array( 'https://net.test/shop', 'https://net.test/wp-content/uploads/sites' ) );
		$this->assertSame(
			'https://new.test/a https://net.test/shop/b https://new.test/shopping https://net.test/wp-content/uploads/sites/2/c.jpg',
			$replacer->replace( 'https://net.test/a https://net.test/shop/b https://net.test/shopping https://net.test/wp-content/uploads/sites/2/c.jpg' )
		);
	}

	/**
	 * Serialized data stays readable, including nested data and multibyte text.
	 */
	public function test_updates_serialized_data() {
		$build = function ( $url ) {
			// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
			$object        = new \stdClass();
			$object->link  = $url . '/हिन्दी';
			$object->inner = serialize( array( 'deep' => $url ) );
			$object->self  = $object;
			return serialize(
				array(
					'n' => null,
					'b' => true,
					'i' => -5,
					'f' => 1.5e30,
					'x' => INF,
					'o' => $object,
					'q' => 'a";s:3:"' . $url,
					7   => array( $url, '' ),
				)
			);
			// phpcs:enable
		};
		$this->assertSame( $build( 'http://new.example:8080/my' ), $this->replacer()->replace( $build( 'https://net.test/shop' ) ) );
	}

	/**
	 * Objects of unknown classes survive, and custom formats are copied.
	 */
	public function test_updates_serialized_unknown_classes() {
		$this->assertSame(
			'O:7:"Missing":2:{s:4:"' . "\0*\0a" . '";s:26:"http://new.example:8080/my";s:1:"c";C:3:"Old":21:{https://net.test/shop}}',
			$this->replacer()->replace( 'O:7:"Missing":2:{s:4:"' . "\0*\0a" . '";s:21:"https://net.test/shop";s:1:"c";C:3:"Old":21:{https://net.test/shop}}' )
		);
	}

	/**
	 * Damaged serialized data is treated as text.
	 */
	public function test_treats_damaged_serialized_data_as_text() {
		$this->assertSame( 'a:1:{i:0;s:99:"http://new.example:8080/my";}', $this->replacer()->replace( 'a:1:{i:0;s:99:"https://net.test/shop";}' ) );
	}
}
