<?php
/**
 * A digital signature over a PDF file (CMS, detached).
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

namespace Cliezoo\Pdf\Sign;

use Cliezoo\Pdf\PdfException;

/**
 * Signs the file's bytes outside the signature's own contents with a
 * certificate and its private key (adbe.pkcs7.detached, SHA-256), so any
 * change to the file afterwards shows as a broken signature in a reader.
 * Uses PHP's openssl extension; nothing leaves the server.
 */
final class Signer {

	/**
	 * Bytes kept for the signature in the file.
	 */
	public const RESERVE = 16384;

	/**
	 * Room for the byte range, written once the file is finished.
	 */
	public const BYTE_RANGE = '[0 ********** ********** **********]';

	/**
	 * Certificate, PEM.
	 *
	 * @var string
	 */
	private string $certificate;

	/**
	 * Private key, PEM.
	 *
	 * @var string
	 */
	private string $key;

	/**
	 * The key's passphrase.
	 *
	 * @var string
	 */
	private string $passphrase;

	/**
	 * Intermediate certificates, PEM.
	 *
	 * @var array<int, string>
	 */
	private array $chain;

	/**
	 * Where temporary files go.
	 *
	 * @var string
	 */
	private string $temp;

	/**
	 * Who signs, why, where, and how to reach them (shown by readers).
	 *
	 * @var array{name: string, reason: string, location: string, contact: string}
	 */
	public array $info;

	/**
	 * A visible stamp: page index (-1 last), box [x, y, w, h] in points
	 * from the page's top left, and lines of text. Null for none.
	 *
	 * @var array{page: int, box: array<int, float>, lines: array<int, string>}|null
	 */
	public ?array $stamp = null;

	/**
	 * Constructor.
	 *
	 * @param string                $certificate Certificate, PEM.
	 * @param string                $key         Private key, PEM.
	 * @param string                $passphrase  Its passphrase.
	 * @param array<string, string> $info       name, reason, location, contact.
	 * @param array<int, string>    $chain       Intermediate certificates, PEM.
	 * @param string                $temp        Directory for temporary files (system default when '').
	 * @throws PdfException When openssl is missing or the key does not match.
	 */
	public function __construct( string $certificate, string $key, string $passphrase = '', array $info = array(), array $chain = array(), string $temp = '' ) {
		if ( ! function_exists( 'openssl_pkey_get_private' ) ) {
			throw new PdfException( 'Signing needs the PHP openssl extension.' );
		}
		$private = openssl_pkey_get_private( $key, $passphrase );
		if ( false === $private || ! openssl_x509_check_private_key( $certificate, $private ) ) {
			throw new PdfException( 'The private key does not belong to the certificate.' );
		}
		$this->certificate = $certificate;
		$this->key         = $key;
		$this->passphrase  = $passphrase;
		$this->chain       = $chain;
		$this->temp        = '' !== $temp ? $temp : sys_get_temp_dir();
		$this->info        = array(
			'name'     => (string) ( $info['name'] ?? '' ),
			'reason'   => (string) ( $info['reason'] ?? '' ),
			'location' => (string) ( $info['location'] ?? '' ),
			'contact'  => (string) ( $info['contact'] ?? '' ),
		);
	}

	/**
	 * Adds a visible stamp to the signature.
	 *
	 * @param array<int, string> $lines Text lines.
	 * @param array<int, float>  $box   [x, y, width, height], points from the top left.
	 * @param int                $page  Page index, -1 for the last.
	 * @return self
	 */
	public function with_stamp( array $lines, array $box, int $page = -1 ): self {
		$this->stamp = array(
			'page'  => $page,
			'box'   => array_map( 'floatval', array_slice( array_values( $box ), 0, 4 ) ),
			'lines' => array_map( 'strval', $lines ),
		);
		return $this;
	}

	/**
	 * Writes the byte range and the signature into a finished file whose
	 * signature dictionary holds the placeholders.
	 *
	 * @param string $file The file, with placeholders.
	 * @param int    $from Where to look for them: past the bytes of a file
	 *                     being added to, which may hold a placeholder-shaped
	 *                     string of its own.
	 * @return string
	 * @throws PdfException When the placeholders are not found or the signature is too large.
	 */
	public function place( string $file, int $from = 0 ): string {
		$range = strpos( $file, self::BYTE_RANGE, $from );
		$open  = false === $range ? false : strpos( $file, '/Contents <', $range );
		if ( false === $range || false === $open ) {
			throw new PdfException( 'The signature could not be placed.' );
		}
		$start = $open + strlen( '/Contents ' );
		$end   = $start + 2 * self::RESERVE + 2;
		if ( '>' !== ( $file[ $end - 1 ] ?? '' ) ) {
			throw new PdfException( 'The signature could not be placed.' );
		}
		$byte_range = sprintf( '[0 %010d %010d %010d]', $start, $end, strlen( $file ) - $end );
		$file       = substr_replace( $file, $byte_range, $range, strlen( self::BYTE_RANGE ) );
		$signature  = bin2hex( $this->sign( substr( $file, 0, $start ) . substr( $file, $end ) ) );
		if ( strlen( $signature ) > 2 * self::RESERVE ) {
			throw new PdfException( 'The signature is larger than the room kept for it.' );
		}
		return substr_replace( $file, str_pad( $signature, 2 * self::RESERVE, '0' ), $start + 1, 2 * self::RESERVE );
	}

	/**
	 * The detached CMS signature (DER) of some bytes.
	 *
	 * @param string $data Bytes signed.
	 * @return string
	 * @throws PdfException When signing fails.
	 */
	public function sign( string $data ): string {
		$in    = null;
		$out   = null;
		$chain = null;
		$der   = '';
		try {
			// Made inside the try, so a file made before a later one fails
			// is still deleted.
			$in  = $this->temp_file();
			$out = $this->temp_file();
			self::write( $in, $data );
			if ( $this->chain ) {
				$chain = $this->temp_file();
				self::write( $chain, implode( "\n", $this->chain ) );
			}
			$key = array( $this->key, $this->passphrase );
			if ( function_exists( 'openssl_cms_sign' ) ) {
				$ok  = openssl_cms_sign( $in, $out, $this->certificate, $key, array(), OPENSSL_CMS_DETACHED | OPENSSL_CMS_BINARY, OPENSSL_ENCODING_DER, $chain );
				$der = $ok ? (string) file_get_contents( $out ) : '';
			} else {
				$ok  = null === $chain
					? openssl_pkcs7_sign( $in, $out, $this->certificate, $key, array(), PKCS7_DETACHED | PKCS7_BINARY )
					: openssl_pkcs7_sign( $in, $out, $this->certificate, $key, array(), PKCS7_DETACHED | PKCS7_BINARY, $chain );
				$der = $ok ? self::from_smime( (string) file_get_contents( $out ) ) : '';
			}
		} finally {
			foreach ( array( $in, $out, $chain ) as $file ) {
				self::remove( $file );
			}
		}
		if ( '' === $der ) {
			throw new PdfException( 'The document could not be signed.' );
		}
		return $der;
	}

	/**
	 * A self-signed certificate and its key, for a signer without one from
	 * an authority (readers show it as valid but not trusted until the
	 * certificate is trusted).
	 *
	 * @param array<string, string> $subject Distinguished name (commonName, organizationName, emailAddress, countryName …).
	 * @param int                   $days    How long it is valid.
	 * @return array{certificate: string, key: string}
	 * @throws PdfException When openssl cannot make one.
	 */
	public static function self_signed( array $subject, int $days = 3650 ): array {
		if ( ! function_exists( 'openssl_pkey_new' ) ) {
			throw new PdfException( 'Signing needs the PHP openssl extension.' );
		}
		$config = array(
			'digest_alg'       => 'sha256',
			'private_key_bits' => 2048,
			'private_key_type' => OPENSSL_KEYTYPE_RSA,
		);
		$key    = openssl_pkey_new( $config );
		if ( false === $key ) {
			throw new PdfException( 'A signing key could not be made.' );
		}
		$csr = openssl_csr_new( $subject, $key, $config );
		if ( ! $csr instanceof \OpenSSLCertificateSigningRequest ) {
			throw new PdfException( 'A signing certificate could not be made.' );
		}
		$cert = openssl_csr_sign( $csr, null, $key, max( 1, min( 36500, $days ) ), $config, random_int( 1, PHP_INT_MAX ) );
		if ( false === $cert || ! openssl_x509_export( $cert, $certificate ) || ! openssl_pkey_export( $key, $pem ) ) {
			throw new PdfException( 'A signing certificate could not be made.' );
		}
		return array(
			'certificate' => $certificate,
			'key'         => $pem,
		);
	}

	/**
	 * A temporary file.
	 *
	 * @return string
	 * @throws PdfException When none can be made.
	 */
	private function temp_file(): string {
		// Not tempnam(): its names are short enough to guess (a prefix and six
		// characters), and it falls back to the system's temp folder when the
		// one asked for cannot be written. The bytes being signed are a
		// private document, so the name is 128 random bits, the file is made
		// only if no file has that name yet ('x'), and nothing is ever written
		// anywhere but the folder the signer was given.
		$dir = rtrim( $this->temp, '/\\' );
		if ( '' === $dir || ! is_dir( $dir ) || ! is_writable( $dir ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- The engine runs outside WordPress too.
			throw new PdfException( 'No temporary file could be made for signing.' );
		}
		for ( $attempt = 0; $attempt < 3; $attempt++ ) {
			$file   = $dir . DIRECTORY_SEPARATOR . 'czsig-' . bin2hex( random_bytes( 16 ) ) . '.tmp';
			$handle = @fopen( $file, 'xb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- Exclusive create; a failure is handled below, never printed.
			if ( false !== $handle ) {
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See above.
				// Readable by the server's own user only, where the system allows it.
				@chmod( $file, 0600 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod, WordPress.PHP.NoSilencedErrors.Discouraged -- Best effort; some hosts refuse chmod.
				return $file;
			}
		}
		throw new PdfException( 'No temporary file could be made for signing.' );
	}

	/**
	 * Writes bytes to a temporary file made by temp_file().
	 *
	 * @param string $file  The file.
	 * @param string $bytes What goes in it.
	 * @return void
	 * @throws PdfException When not every byte could be written.
	 */
	private static function write( string $file, string $bytes ): void {
		if ( strlen( $bytes ) !== file_put_contents( $file, $bytes ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A private temporary file the engine just made.
			throw new PdfException( 'The document could not be prepared for signing.' );
		}
	}

	/**
	 * Deletes a temporary file, whether or not WordPress is loaded.
	 *
	 * @param string|null $file The file.
	 * @return void
	 */
	private static function remove( ?string $file ): void {
		if ( null === $file || ! is_file( $file ) ) {
			return;
		}
		if ( function_exists( 'wp_delete_file' ) ) {
			wp_delete_file( $file );
		} else {
			unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- The engine outside WordPress, from its own tools.
		}
	}

	/**
	 * The DER inside an S/MIME detached signature.
	 *
	 * @param string $smime S/MIME message.
	 * @return string
	 */
	private static function from_smime( string $smime ): string {
		if ( 1 !== preg_match( '/filename="?smime\.p7s"?\s*\r?\n\r?\n([A-Za-z0-9+\/=\r\n]+)/', $smime, $m ) ) {
			return '';
		}
		$der = base64_decode( (string) preg_replace( '/\s+/', '', $m[1] ), true );
		return false === $der ? '' : $der;
	}
}
