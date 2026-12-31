<?php
/**
 * Readme and plugin header must agree (WordPress.org checks this).
 *
 * @package Swiss_Shipping_Labels
 */

/**
 * Header versus readme.txt.
 */
class ReadmeTest extends Swisslabels_WP_Test_Case {

	/**
	 * Reads "Key: value" lines from a file's top block.
	 *
	 * @param string $file    File name in the plugin folder.
	 * @param string $pattern Line pattern with %s for the key.
	 * @return array<string,string>
	 */
	private function fields( $file, $pattern ) {
		$out = array();
		foreach ( array( 'Version', 'Stable tag', 'Tested up to', 'Requires at least', 'Requires PHP' ) as $key ) {
			if ( preg_match( sprintf( $pattern, preg_quote( $key, '/' ) ), file_get_contents( dirname( __DIR__ ) . '/' . $file ), $m ) ) {
				$out[ $key ] = trim( $m[1] );
			}
		}
		return $out;
	}

	/**
	 * Stable tag equals Version, and every shared field matches.
	 *
	 * @return void
	 */
	public function test_readme_matches_header() {
		$header = $this->fields( 'swiss-shipping-labels.php', '/^\s*\*\s*%s:\s*(.+)$/m' );
		$readme = $this->fields( 'readme.txt', '/^%s:\s*(.+)$/m' );

		$this->assertNotEmpty( $header['Version'] );
		$this->assertSame( $header['Version'], $readme['Stable tag'] );
		foreach ( array( 'Tested up to', 'Requires at least', 'Requires PHP' ) as $key ) {
			if ( isset( $header[ $key ], $readme[ $key ] ) ) {
				$this->assertSame( $header[ $key ], $readme[ $key ], $key );
			}
		}
		$this->assertSame( $header['Requires PHP'], $readme['Requires PHP'] );
		$this->assertSame( $header['Requires at least'], $readme['Requires at least'] );
	}

	/**
	 * The name is the same in header and readme, starts with our own brand and
	 * names Swiss Post only after "for" (WordPress.org guideline 17: no other
	 * trademark first, no implied affiliation), so "swiss post" searches find
	 * it. Tags and the short description lead with "swiss post" too.
	 *
	 * @return void
	 */
	public function test_name_and_search_terms() {
		$dir = dirname( __DIR__ );
		preg_match( '/^\s*\*\s*Plugin Name:\s*(.+)$/m', file_get_contents( $dir . '/swiss-shipping-labels.php' ), $header );
		$readme = file_get_contents( $dir . '/readme.txt' );
		preg_match( '/^=== (.+) ===$/m', $readme, $title );
		preg_match( '/^Tags:\s*(.+)$/m', $readme, $tags );
		$this->assertSame( trim( $header[1] ), $title[1] );
		$this->assertSame( 'Labels for Swiss Post', $title[1] );
		// WordPress.org rejects these terms in a plugin name.
		foreach ( array( 'woocommerce', 'wordpress', 'plugin' ) as $restricted ) {
			$this->assertStringNotContainsStringIgnoringCase( $restricted, $title[1], $restricted );
		}
		$tag_list = array_map( 'trim', explode( ',', $tags[1] ) );
		$this->assertSame( 'swiss post', $tag_list[0] );
		$this->assertLessThanOrEqual( 5, count( $tag_list ) );
		// Search terms in natural sentences, never as a list (WordPress.org review).
		preg_match( '/^\s*\*\s*Description:\s*(.+)$/m', file_get_contents( $dir . '/swiss-shipping-labels.php' ), $description );
		foreach ( array( 'Swiss Post', 'shipping labels', 'parcel labels', 'WebStamps', 'WooCommerce', 'tracking', 'Schweizerische Post', 'La Poste Suisse', 'Posta Svizzera' ) as $term ) {
			$this->assertStringContainsString( $term, $description[1], $term );
		}
		foreach ( array( 'schweizerische post', 'la poste suisse', 'posta svizzera', 'shipping labels' ) as $tag ) {
			$this->assertContains( $tag, $tag_list, $tag );
		}
		$short = explode( "\n\n", $readme )[1];
		$this->assertStringStartsWith( 'Swiss Post labels', $short );
		$this->assertLessThanOrEqual( 150, strlen( $short ) );
	}

	/**
	 * The author is Nextenic GmbH, linked to www.nextenic.com.
	 *
	 * @return void
	 */
	public function test_author_links_to_nextenic() {
		$header = file_get_contents( dirname( __DIR__ ) . '/swiss-shipping-labels.php' );
		$this->assertMatchesRegularExpression( '/^\s*\*\s*Author:\s*Nextenic GmbH$/m', $header );
		$this->assertMatchesRegularExpression( '#^\s*\*\s*Author URI:\s*https://www\.nextenic\.com$#m', $header );
	}

	/**
	 * The asset version constant follows the plugin version.
	 *
	 * @return void
	 */
	public function test_asset_version_is_plugin_version() {
		$header = $this->fields( 'swiss-shipping-labels.php', '/^\s*\*\s*%s:\s*(.+)$/m' );
		$this->assertSame( $header['Version'], Swisslabels_Assets::VERSION );
	}

	/**
	 * Required disclosures are in the readme.
	 *
	 * @return void
	 */
	public function test_readme_disclosures() {
		$readme = file_get_contents( dirname( __DIR__ ) . '/readme.txt' );
		$this->assertStringContainsString( 'is not affiliated with or endorsed by Swiss Post (Die Schweizerische Post AG).', $readme );
		foreach ( array( '/api/woo/connect ', '/api/woo/connect/claim', '/api/woo/session', '/api/woo/shipping-options', '/api/woo/orders ', '/api/woo/orders/labels', '/api/woo/labels', '/api/woo/fulfill', '/api/woo/uninstall', '/api/woo/privacy/export', '/api/woo/privacy/erase', 'woo_code' ) as $needle ) {
			$this->assertStringContainsString( $needle, $readme, $needle );
		}
		$this->assertDoesNotMatchRegularExpression( '/unlock|upgrade/i', $readme );
	}

	/**
	 * The readme explains connecting, the app setup and both ways of working:
	 * from the order pages and in the app.
	 *
	 * @return void
	 */
	public function test_readme_explains_setup_and_both_ways_of_working() {
		$readme = file_get_contents( dirname( __DIR__ ) . '/readme.txt' );
		foreach ( array( '= Connect the store =', '= Set up the app (once) =', '= Create labels from the order pages =', '= Work in the app =', 'Open label', 'https://swiss-shipping-labels.ch/docs/woocommerce', 'X-SSL-Nonce' ) as $needle ) {
			$this->assertStringContainsString( $needle, $readme, $needle );
		}
	}

	/**
	 * The switch offer (up to 6 months free via support) is in the description and the FAQ.
	 *
	 * @return void
	 */
	public function test_readme_switch_offer() {
		$readme = file_get_contents( dirname( __DIR__ ) . '/readme.txt' );
		$this->assertSame( 2, substr_count( $readme, 'up to 6 months free' ) );
		$this->assertStringContainsString( '= I already pay for another shipping label solution. Can I switch? =', $readme );
	}
}
