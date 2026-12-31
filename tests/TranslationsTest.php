<?php
/**
 * Tests for Swisslabels_Translations.
 *
 * @package Swiss_Shipping_Labels
 */

use Brain\Monkey\Functions;

require_once dirname( __DIR__ ) . '/includes/class-translations.php';

/**
 * Which bundled language is loaded.
 */
class TranslationsTest extends Swisslabels_WP_Test_Case {

	/**
	 * Class under test.
	 *
	 * @var Swisslabels_Translations
	 */
	private $translations;

	/**
	 * Folder with bundled files: only French has script texts.
	 *
	 * @var string
	 */
	private $dir;

	/**
	 * Files loaded with load_textdomain().
	 *
	 * @var string[]
	 */
	private $loaded;

	/**
	 * Creates the folders and the object.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->dir    = WP_LANG_DIR . '/bundled/';
		$this->loaded = array();
		mkdir( $this->dir, 0700, true );
		mkdir( WP_LANG_DIR . '/plugins' );
		file_put_contents( $this->dir . 'swiss-shipping-labels-fr_CH.json', '{"fr":1}' );
		$this->translations = new Swisslabels_Translations( $this->dir );
		Functions\when( 'determine_locale' )->alias( fn() => $this->locale );
		Functions\when( 'load_textdomain' )->alias(
			function ( $domain, $file ) {
				$this->assertSame( 'swiss-shipping-labels', $domain );
				$this->loaded[] = basename( $file );
			}
		);
	}

	/**
	 * Removes the folders.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		array_map( 'unlink', array_merge( glob( $this->dir . '*' ), glob( WP_LANG_DIR . '/plugins/*' ) ) );
		array_map( 'rmdir', array( $this->dir, WP_LANG_DIR . '/plugins', WP_LANG_DIR ) );
		parent::tearDown();
	}

	/**
	 * Loads the texts for a locale.
	 *
	 * @param string $locale Locale of the user.
	 * @return string[] Files loaded.
	 */
	private function load( $locale ) {
		$this->locale = $locale;
		$this->loaded = array();
		$this->translations->load();
		return $this->loaded;
	}

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public function test_register() {
		$this->translations->register();
		$this->assertNotFalse( has_action( 'init', array( $this->translations, 'load' ) ) );
		$this->assertNotFalse( has_filter( 'pre_load_script_translations', array( $this->translations, 'script' ) ) );
	}

	/**
	 * Every regional variant gets the bundled language, other languages stay English.
	 *
	 * @return void
	 */
	public function test_every_variant_gets_its_language() {
		foreach ( array( 'de_CH', 'de_DE', 'de_CH_informal', 'de_AT', 'de' ) as $locale ) {
			$this->assertSame( array( 'swiss-shipping-labels-de_CH.mo' ), $this->load( $locale ), $locale );
		}
		$this->assertSame( array( 'swiss-shipping-labels-fr_CH.mo' ), $this->load( 'fr_BE' ) );
		$this->assertSame( array( 'swiss-shipping-labels-it_CH.mo' ), $this->load( 'it_IT' ) );
		foreach ( array( 'en_US', 'es_ES', 'fry', '' ) as $locale ) {
			$this->assertSame( array(), $this->load( $locale ), $locale );
		}
	}

	/**
	 * The scripts get the texts once, through the script with the shared parts.
	 *
	 * @return void
	 */
	public function test_script_texts() {
		$script       = fn( $handle, $domain = 'swiss-shipping-labels' ) => $this->translations->script( null, false, $handle, $domain );
		$this->locale = 'fr_FR';
		$this->assertSame( '{"fr":1}', $script( 'swisslabels-dialog-ui' ) );
		$this->assertNull( $script( 'swisslabels-dialog' ) );
		$this->assertNull( $script( 'swisslabels-dialog-ui', 'woocommerce' ) );
		$this->locale = 'de_CH';
		$this->assertNull( $script( 'swisslabels-dialog-ui' ), 'the file is missing' );
		$this->locale = 'en_US';
		$this->assertNull( $script( 'swisslabels-dialog-ui' ) );
	}

	/**
	 * An installed language pack of WordPress.org wins.
	 *
	 * @return void
	 */
	public function test_language_pack_wins() {
		touch( WP_LANG_DIR . '/plugins/swiss-shipping-labels-fr_FR.mo' );
		$this->assertSame( array(), $this->load( 'fr_FR' ) );
		$this->assertNull( $this->translations->script( null, false, 'swisslabels-dialog-ui', 'swiss-shipping-labels' ) );
		$this->assertSame( array( 'swiss-shipping-labels-fr_CH.mo' ), $this->load( 'fr_CH' ), 'only for its own locale' );
	}
}
