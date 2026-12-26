<?php
/**
 * The workspace's own key for sealing PDFs.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Infrastructure\Pdf;

use Cliezoo\Core\Plugin;
use Cliezoo\Infrastructure\Crypto\Vault;
use Cliezoo\Pdf\PdfException;
use Cliezoo\Pdf\Sign\Signer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The engine's own loader, as Pdf.php does: a seal can be asked for before
// anything else from the PDF engine has been used in the request.
require_once dirname( __DIR__, 3 ) . '/lib/pdf/autoload.php';

/**
 * A self-signed certificate made for this workspace the first time a copy
 * is sealed, kept with its private key encrypted by the Vault (and listed
 * where re-keying finds it). It seals a file so that any later change
 * shows; it does not claim an authority vouches for the studio — a reader
 * shows the seal as intact but its signer as not yet trusted, which is
 * the truth.
 */
final class SigningKey {

	/**
	 * Where it is kept.
	 */
	public const OPTION = 'cliezoo_pdf_signing';

	/**
	 * Vault context of the private key.
	 */
	public const CONTEXT = 'pdf_signing_key';

	/**
	 * Plugin.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Whether this server can seal files at all.
	 *
	 * @return bool
	 */
	public static function available(): bool {
		return function_exists( 'openssl_pkey_new' ) && function_exists( 'openssl_pkcs7_sign' );
	}

	/**
	 * A signer for a sealed copy, or null when this server cannot seal.
	 *
	 * @param string $reason Why it is sealed (shown by readers).
	 * @return Signer|null
	 */
	public function signer( string $reason ): ?Signer {
		if ( ! self::available() ) {
			return null;
		}
		// The signer's working files go in the private folder, made first so
		// they never fall back to the system's temp folder.
		$temp = trailingslashit( \Cliezoo\Infrastructure\Storage\LocalDriver::base() ) . 'tmp';
		if ( ! is_dir( $temp ) ) {
			wp_mkdir_p( $temp );
		}
		\Cliezoo\Infrastructure\Storage\LocalDriver::protect( $temp );
		try {
			$pair = $this->pair();
			return new Signer(
				$pair['certificate'],
				$pair['key'],
				'',
				array(
					'name'   => $this->name(),
					'reason' => $reason,
				),
				array(),
				$temp
			);
		} catch ( PdfException $e ) {
			\Cliezoo\Core\Logger::warning( 'PDF signing key unavailable', array( 'error' => $e->getMessage() ) );
			return null;
		}
	}

	/**
	 * The certificate (PEM), for anybody checking a seal; '' when none.
	 *
	 * @return string
	 */
	public function certificate(): string {
		$kept = get_option( self::OPTION );
		return is_array( $kept ) ? (string) ( $kept['certificate'] ?? '' ) : '';
	}

	/**
	 * The SHA-256 fingerprint of the certificate, as readers show it.
	 *
	 * @return string
	 */
	public function fingerprint(): string {
		$pem = $this->certificate();
		if ( '' === $pem || ! function_exists( 'openssl_x509_fingerprint' ) ) {
			return '';
		}
		$print = openssl_x509_fingerprint( $pem, 'sha256' );
		return false === $print ? '' : strtoupper( implode( ':', str_split( $print, 2 ) ) );
	}

	/**
	 * The certificate and its key, made the first time.
	 *
	 * @return array{certificate: string, key: string}
	 * @throws PdfException When none can be made or read.
	 */
	private function pair(): array {
		$vault = $this->plugin->get( Vault::class );
		$kept  = get_option( self::OPTION );
		if ( is_array( $kept ) && '' !== (string) ( $kept['certificate'] ?? '' ) ) {
			$key = $vault->decrypt( (string) ( $kept['key'] ?? '' ), self::CONTEXT );
			if ( is_string( $key ) && '' !== $key ) {
				return array(
					'certificate' => (string) $kept['certificate'],
					'key'         => $key,
				);
			}
			// A key that no longer decrypts (the site's keys changed without
			// re-keying) cannot seal; a new pair is made rather than failing
			// every copy from now on. Copies sealed before keep their seal.
		}
		$name = $this->name();
		$pair = Signer::self_signed(
			array(
				'commonName'       => mb_substr( $name, 0, 60 ),
				'organizationName' => mb_substr( $name, 0, 60 ),
			),
			3650
		);
		update_option(
			self::OPTION,
			array(
				'certificate' => $pair['certificate'],
				'key'         => $vault->encrypt( $pair['key'], self::CONTEXT ),
				'made'        => gmdate( 'Y-m-d H:i:s' ),
			),
			false
		);
		return $pair;
	}

	/**
	 * Whose seal it is.
	 *
	 * @return string
	 */
	private function name(): string {
		$name = trim( (string) $this->plugin->settings()->get( 'workspace', 'name', get_bloginfo( 'name' ) ) );
		return '' !== $name ? $name : 'Cliezoo';
	}
}
