<?php
/**
 * German, French and Italian texts that come with the plugin.
 *
 * @package Swiss_Shipping_Labels
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loads the bundled translations for every regional variant (de_DE, de_CH_informal, fr_BE, ...).
 * A language pack from WordPress.org wins as soon as one is installed.
 * bin/build-zip.py makes the .mo and .json files from languages/*.po.
 */
class Swisslabels_Translations {

	const DOMAIN    = 'swiss-shipping-labels';
	const LANGUAGES = array(
		'de' => 'de_CH',
		'fr' => 'fr_CH',
		'it' => 'it_CH',
	);

	/**
	 * Script that gets the texts of all window scripts, because they share one text domain.
	 */
	const SCRIPT = 'swisslabels-dialog-ui';

	/**
	 * Folder of the .mo and .json files, with a slash at the end.
	 *
	 * @var string
	 */
	private $dir;

	/**
	 * Constructor.
	 *
	 * @param string $dir Folder of the .mo and .json files, with a slash at the end.
	 */
	public function __construct( $dir ) {
		$this->dir = $dir;
	}

	/**
	 * Registers the hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'init', array( $this, 'load' ) );
		add_filter( 'pre_load_script_translations', array( $this, 'script' ), 10, 4 );
	}

	/**
	 * Loads the texts of the PHP files.
	 *
	 * @return void
	 */
	public function load() {
		$language = $this->language();
		if ( '' !== $language ) {
			load_textdomain( self::DOMAIN, $this->file( $language, 'mo' ) );
		}
	}

	/**
	 * The texts of the scripts.
	 *
	 * @param string|false|null $translations Result of an earlier filter, null for none.
	 * @param string|false      $file         File WordPress would read.
	 * @param string            $handle       Script handle.
	 * @param string            $domain       Text domain.
	 * @return string|false|null JSON, or $translations when it is not ours.
	 */
	public function script( $translations, $file, $handle, $domain ) {
		$language = ( self::DOMAIN === $domain && self::SCRIPT === $handle ) ? $this->language() : '';
		if ( '' === $language || ! is_readable( $this->file( $language, 'json' ) ) ) {
			return $translations;
		}
		return file_get_contents( $this->file( $language, 'json' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a file of this plugin.
	}

	/**
	 * The bundled language for the current user.
	 *
	 * @return string de_CH, fr_CH or it_CH; '' for English, other languages and an installed language pack.
	 */
	private function language() {
		$locale = determine_locale();
		$prefix = substr( $locale, 0, 2 );
		// Languages with three letters (fry, ...) are other languages.
		if ( ! isset( self::LANGUAGES[ $prefix ] ) || ! preg_match( '/^[a-z]{2}(_|$)/', $locale ) ) {
			return '';
		}
		return is_readable( WP_LANG_DIR . '/plugins/' . self::DOMAIN . '-' . $locale . '.mo' ) ? '' : self::LANGUAGES[ $prefix ];
	}

	/**
	 * Path of a bundled file.
	 *
	 * @param string $language Language of the file.
	 * @param string $type     mo or json.
	 * @return string
	 */
	private function file( $language, $type ) {
		return $this->dir . self::DOMAIN . '-' . $language . '.' . $type;
	}
}
