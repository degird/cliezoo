<?php
/**
 * Minimum-requirements check (WordPress, PHP, extensions).
 *
 * Kept free of modern syntax so it parses on old PHP and can show a notice.
 *
 * @package Cliezoo
 */

namespace Cliezoo\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Checks that the site can run Cliezoo.
 */
final class Requirements {

	/**
	 * PHP extensions Cliezoo cannot work without.
	 *
	 * Sodium is not among them: see SODIUM_FUNCTIONS.
	 *
	 * @var string[]
	 */
	const EXTENSIONS = array( 'json', 'mbstring', 'fileinfo' );

	/**
	 * The libsodium functions the vault uses (XChaCha20-Poly1305 and BLAKE2b).
	 *
	 * They come from PHP's sodium extension where it is installed, which is
	 * nearly everywhere, or else from the copy of sodium_compat that ships
	 * with WordPress and is loaded before any plugin (wp-includes/compat.php).
	 * Both run the same algorithms on the same keys, so what one encrypts the
	 * other opens. Some PHP builds leave the extension out, WordPress
	 * Playground's among them, and Cliezoo runs there too.
	 *
	 * @var string[]
	 */
	const SODIUM_FUNCTIONS = array(
		'sodium_crypto_aead_xchacha20poly1305_ietf_encrypt',
		'sodium_crypto_aead_xchacha20poly1305_ietf_decrypt',
		'sodium_crypto_generichash',
	);

	/**
	 * Whether every requirement is met.
	 *
	 * @return bool
	 */
	public static function met() {
		return array() === self::problems();
	}

	/**
	 * Human-readable list of unmet requirements.
	 *
	 * @return string[]
	 */
	public static function problems() {
		global $wp_version;
		$problems = array();

		if ( version_compare( PHP_VERSION, CLIEZOO_MIN_PHP, '<' ) ) {
			/* translators: 1: required PHP version, 2: current PHP version. */
			$problems[] = sprintf( __( 'PHP %1$s or newer is required (this site runs %2$s).', 'cliezoo' ), CLIEZOO_MIN_PHP, PHP_VERSION );
		}
		if ( version_compare( (string) $wp_version, CLIEZOO_MIN_WP, '<' ) ) {
			/* translators: 1: required WordPress version, 2: current WordPress version. */
			$problems[] = sprintf( __( 'WordPress %1$s or newer is required (this site runs %2$s).', 'cliezoo' ), CLIEZOO_MIN_WP, $wp_version );
		}
		foreach ( self::EXTENSIONS as $extension ) {
			if ( ! extension_loaded( $extension ) ) {
				/* translators: %s: PHP extension name. */
				$problems[] = sprintf( __( 'The PHP extension "%s" is required.', 'cliezoo' ), $extension );
			}
		}
		if ( ! self::sodium_available() ) {
			/* translators: %s: PHP extension name. */
			$problems[] = sprintf( __( 'The PHP extension "%s" is required.', 'cliezoo' ), 'sodium' );
		}
		if ( ! file_exists( CLIEZOO_PATH . 'vendor/autoload.php' ) ) {
			$problems[] = __( 'The plugin package is incomplete (missing vendor files). Please reinstall Cliezoo.', 'cliezoo' );
		}
		return $problems;
	}

	/**
	 * Whether the vault's encryption can run: the sodium extension, or
	 * WordPress's sodium_compat in its place.
	 *
	 * @return bool
	 */
	public static function sodium_available() {
		foreach ( self::SODIUM_FUNCTIONS as $function ) {
			if ( ! function_exists( $function ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Admin notice listing the unmet requirements.
	 *
	 * @return void
	 */
	public static function render_notice() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Cliezoo cannot start:', 'cliezoo' ) . '</strong></p><ul>';
		foreach ( self::problems() as $problem ) {
			echo '<li>' . esc_html( $problem ) . '</li>';
		}
		echo '</ul></div>';
	}
}
