<?php
/**
 * What every PDF the plugin writes shares: fonts, language, brand, money.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Infrastructure\Pdf;

use Cliezoo\Core\Plugin;
use Cliezoo\Pdf\Document\Color;
use Cliezoo\Pdf\Document\Document;
use Cliezoo\Pdf\Document\Page;
use Cliezoo\Pdf\Font\FontSet;
use Cliezoo\Pdf\Image\Image;
use Cliezoo\Pdf\Layout\Flow;
use Cliezoo\Pdf\PdfException;
use Cliezoo\Platform\Money\Currencies;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once CLIEZOO_PATH . 'lib/pdf/autoload.php';

/**
 * The bridge between the plugin and its PDF engine (lib/pdf). The engine
 * knows nothing of WordPress; this reads the workspace's settings, finds
 * pictures on this site's own disk (never another server), and wraps a
 * finished file for sending.
 */
final class Pdf {

	/**
	 * Languages written right to left.
	 */
	private const RTL = array( 'ar', 'fa', 'he', 'ur', 'ps', 'sd', 'ug', 'yi', 'ckb', 'dv' );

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
	 * A new document with the plugin's fonts and the workspace as author.
	 *
	 * @param string $title    Title.
	 * @param string $language WordPress locale of what it says ('' for the site's).
	 * @return Document
	 */
	public function document( string $title, string $language = '' ): Document {
		$fonts = FontSet::standard();
		/**
		 * The fonts PDFs are written in. Add a family, or more files to
		 * "sans" for scripts the bundled fonts do not cover (CJK, Thai …):
		 * any TrueType font.
		 *
		 * @param FontSet $fonts Fonts.
		 */
		$fonts = apply_filters( 'cliezoo_pdf_fonts', $fonts );
		return new Document(
			array(
				'title'    => $title,
				'author'   => $this->workspace_name(),
				// The vendor is named only where the studio lets it be: with
				// the powered-by credit off, every PDF still said "Cliezoo"
				// in what a client's reader shows (E-0105, F-0043).
				'creator'  => $this->powered_by() ? 'Cliezoo' : $this->workspace_name(),
				'producer' => $this->powered_by() ? 'Cliezoo PDF' : $this->workspace_name(),
				'language' => str_replace( '_', '-', '' !== $language ? $language : determine_locale() ),
				'fonts'    => $fonts instanceof FontSet ? $fonts : FontSet::standard(),
			)
		);
	}

	/**
	 * A flow over pages of a size, in the direction of a language, with
	 * page numbers in the footer.
	 *
	 * @param Document             $doc      Document.
	 * @param mixed                $page     {size: a4|letter|legal|custom, width, height (mm), landscape} or null.
	 * @param string               $language Locale of what it says.
	 * @param array<string, mixed> $options  More Flow options (header, footer_text, watermark …).
	 * @return Flow
	 */
	public function flow( Document $doc, $page, string $language = '', array $options = array() ): Flow {
		// Kept as JSON on the record and in the snapshot; read either way, or
		// every chosen page silently came out on the default.
		if ( is_string( $page ) ) {
			$page = json_decode( $page, true );
		}
		$page = is_array( $page ) ? $page : array();
		$size = array(
			'a4'     => 'A4',
			'letter' => 'Letter',
			'legal'  => 'Legal',
		)[ strtolower( (string) ( $page['size'] ?? '' ) ) ] ?? $this->default_size();
		// A size of the studio's own, kept in millimetres; the engine counts
		// in points.
		if ( 'custom' === ( $page['size'] ?? '' ) && (int) ( $page['width'] ?? 0 ) >= 50 && (int) ( $page['height'] ?? 0 ) >= 50 ) {
			$size = array( min( 1200, (int) $page['width'] ) * 72 / 25.4, min( 1200, (int) $page['height'] ) * 72 / 25.4 );
		}
		$footer = (string) ( $options['footer_text'] ?? '' );
		unset( $options['footer_text'] );
		$muted = Color::rgb( '#64748b' );
		return new Flow(
			$doc,
			$options + array(
				'size'          => $size,
				'landscape'     => ! empty( $page['landscape'] ),
				'direction'     => $this->direction( $language ),
				'margins'       => array( 48, 48, 40, 48 ),
				'footer_height' => 22,
				'style'         => array(
					'size'  => 9.5,
					'color' => '#0f172a',
				),
				'footer'        => static function ( Page $p, int $n, int $total, Flow $flow ) use ( $footer, $muted ): void {
					$y = $p->height - 34;
					$p->line( 48, $y - 6, $p->width - 48, $y - 6, Color::rgb( '#e2e8f0' ), 0.5 );
					$style = array(
						'size'  => 7.5,
						'color' => $muted,
					);
					if ( '' !== $footer ) {
						$flow->place( $p, $footer, 48, $y, $p->width - 160, array( 'style' => $style ) );
					}
					$flow->place(
						$p,
						/* translators: 1: this page's number, 2: how many pages there are. */
						sprintf( __( 'Page %1$d of %2$d', 'cliezoo' ), $n, $total ),
						$p->width - 160,
						$y,
						112,
						array(
							'style' => $style,
							'align' => 'end',
						)
					);
				},
			)
		);
	}

	/**
	 * The page size new documents use.
	 *
	 * @return string
	 */
	private function default_size(): string {
		$size = strtolower( (string) $this->plugin->settings()->get( 'documents', 'page_size', 'a4' ) );
		return 'letter' === $size ? 'Letter' : ( 'legal' === $size ? 'Legal' : 'A4' );
	}

	/**
	 * The direction: rtl for a right-to-left language, else auto (each paragraph by its
	 * own first letter).
	 *
	 * @param string $language Locale ('' for the site's).
	 * @return string
	 */
	public function direction( string $language = '' ): string {
		$language = strtolower( '' !== $language ? $language : determine_locale() );
		$base     = (string) preg_replace( '/[_-].*$/', '', $language );
		return in_array( $base, self::RTL, true ) ? 'rtl' : 'auto';
	}

	/**
	 * Runs $make with WordPress speaking $language, so labels on a client's
	 * copy are in the language the document is written in.
	 *
	 * @param string   $language Locale.
	 * @param callable $make     What to run.
	 * @return mixed
	 */
	public function in_language( string $language, callable $make ) {
		$switched = '' !== $language && determine_locale() !== $language && in_array( $language, get_available_languages(), true ) && switch_to_locale( $language );
		try {
			return $make();
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	}

	/**
	 * The workspace's name.
	 *
	 * @return string
	 */
	public function workspace_name(): string {
		return (string) $this->plugin->settings()->get( 'workspace', 'name', get_bloginfo( 'name' ) );
	}

	/**
	 * Whether the studio lets the vendor be named on what it sends (the
	 * workspace's "powered by" credit, as emails read it).
	 *
	 * @return bool
	 */
	private function powered_by(): bool {
		return (bool) $this->plugin->settings()->get( 'workspace', 'powered_by', false );
	}

	/**
	 * The workspace's own details, as lines: name first.
	 *
	 * @return array<int, string>
	 */
	public function workspace_lines(): array {
		$settings = (array) $this->plugin->settings()->all( 'workspace' );
		$lines    = array( $this->workspace_name() );
		foreach ( self::address_lines( $settings['address'] ?? '' ) as $line ) {
			$lines[] = $line;
		}
		foreach ( array( 'email', 'phone', 'website' ) as $key ) {
			if ( '' !== trim( (string) ( $settings[ $key ] ?? '' ) ) ) {
				$lines[] = trim( (string) $settings[ $key ] );
			}
		}
		if ( '' !== trim( (string) ( $settings['tax_id'] ?? '' ) ) ) {
			/* translators: %s: a tax registration number. */
			$lines[] = sprintf( __( 'Tax ID %s', 'cliezoo' ), trim( (string) $settings['tax_id'] ) );
		}
		return $lines;
	}

	/**
	 * An address in whatever shape it was kept, as lines.
	 *
	 * @param mixed $address A string, or {street, city, region, postcode, country …}.
	 * @return array<int, string>
	 */
	public static function address_lines( $address ): array {
		if ( is_string( $address ) ) {
			return array_values( array_filter( array_map( 'trim', preg_split( '/\R/', $address ) ? (array) preg_split( '/\R/', $address ) : array() ) ) );
		}
		if ( ! is_array( $address ) ) {
			return array();
		}
		$street = trim( (string) ( $address['street'] ?? $address['line1'] ?? '' ) );
		$line2  = trim( (string) ( $address['line2'] ?? '' ) );
		$city   = trim( implode( ' ', array_filter( array( (string) ( $address['city'] ?? '' ), (string) ( $address['region'] ?? $address['state'] ?? '' ), (string) ( $address['postcode'] ?? $address['postal_code'] ?? $address['zip'] ?? '' ) ) ) ) );
		$out    = array();
		foreach ( array( $street, $line2, $city, trim( (string) ( $address['country'] ?? '' ) ) ) as $line ) {
			if ( '' !== $line ) {
				$out[] = $line;
			}
		}
		return $out;
	}

	/**
	 * The brand: accent colour and the logo, when it is on this site.
	 *
	 * @param Document $doc Document (pictures are read once per document).
	 * @return array{accent: string, logo: Image|null, name: string, tagline: string}
	 */
	public function brand( Document $doc ): array {
		$branding = (array) $this->plugin->settings()->all( 'branding' );
		$accent   = sanitize_hex_color( (string) ( $branding['accent'] ?? '' ) );
		$logo     = (string) ( $branding['logo_light'] ?? '' );
		$logo     = '' !== $logo ? $logo : (string) ( $branding['logo'] ?? '' );
		return array(
			'accent'  => $accent ? $accent : '#0458FB',
			'logo'    => '' !== $logo ? $this->image( $doc, $logo ) : null,
			'name'    => $this->workspace_name(),
			// The line under the name the studio wrote in Branding (D-0042).
			'tagline' => trim( (string) ( $branding['tagline'] ?? '' ) ),
		);
	}

	/**
	 * A picture from this site's own media: an attachment id, or an address
	 * under the uploads folder. Anything else — another server, a path
	 * outside uploads, a file that is not a JPEG or PNG — is not read, and
	 * the PDF goes without it.
	 *
	 * @param Document   $doc   Document.
	 * @param string|int $where Address or attachment id.
	 * @return Image|null
	 */
	public function image( Document $doc, $where ): ?Image {
		$path = self::local_path( $where );
		if ( null === $path ) {
			return null;
		}
		try {
			$bytes = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local media file, size checked.
			return false === $bytes ? null : $doc->image( $bytes );
		} catch ( PdfException $e ) {
			return null;
		}
	}

	/**
	 * Where on this disk a media address or attachment is, if it is one.
	 *
	 * @param string|int $where Address or attachment id.
	 * @return string|null
	 */
	public static function local_path( $where ): ?string {
		$path = null;
		if ( is_int( $where ) || ctype_digit( (string) $where ) ) {
			$found = get_attached_file( (int) $where );
			$path  = is_string( $found ) ? $found : null;
		} else {
			$uploads = wp_get_upload_dir();
			$url     = (string) strtok( trim( (string) $where ), '?#' );
			foreach ( array( (string) $uploads['baseurl'], (string) set_url_scheme( (string) $uploads['baseurl'], 'https' ), (string) set_url_scheme( (string) $uploads['baseurl'], 'http' ) ) as $base ) {
				$base = trailingslashit( $base );
				if ( '' !== $url && str_starts_with( $url, $base ) ) {
					$path = trailingslashit( (string) $uploads['basedir'] ) . rawurldecode( substr( $url, strlen( $base ) ) );
					break;
				}
			}
		}
		if ( null === $path ) {
			return null;
		}
		$real = realpath( $path );
		$root = realpath( (string) wp_get_upload_dir()['basedir'] );
		if ( false === $real || false === $root || ! str_starts_with( $real, trailingslashit( $root ) ) || ! is_file( $real ) ) {
			return null;
		}
		// The plugin's private files live under uploads by default; they are
		// served only through their own permission checks, never by an
		// address somebody typed into a document.
		$private = realpath( \Cliezoo\Infrastructure\Storage\LocalDriver::base() );
		if ( false !== $private && str_starts_with( $real, trailingslashit( $private ) ) ) {
			return null;
		}
		if ( ! in_array( strtolower( (string) pathinfo( $real, PATHINFO_EXTENSION ) ), array( 'jpg', 'jpeg', 'png' ), true ) || filesize( $real ) > Image::MOST_BYTES ) {
			return null;
		}
		return $real;
	}

	/**
	 * Money as the workspace writes it.
	 *
	 * @param int    $minor    Minor units.
	 * @param string $currency Currency.
	 * @return string
	 */
	public function money( int $minor, string $currency ): string {
		return Currencies::format( $minor, '' !== $currency ? $currency : 'USD', (array) $this->plugin->settings()->all( 'workspace' ) );
	}

	/**
	 * A day as the site writes days.
	 *
	 * @param string $when A date or date-time ('' gives '').
	 * @return string
	 */
	public function day( string $when ): string {
		if ( '' === trim( $when ) ) {
			return '';
		}
		// A day with no time is that day wherever the studio is: shown on
		// the site's clock, noon UTC was the next day in Auckland, so an
		// invoice due 1 December printed 2 December (G-0376).
		$plain = 10 === strlen( $when );
		$time  = strtotime( $plain ? $when . ' 12:00:00 UTC' : $when );
		return false === $time ? $when : (string) wp_date( (string) get_option( 'date_format', 'Y-m-d' ), $time, $plain ? new \DateTimeZone( 'UTC' ) : null );
	}

	/**
	 * A finished file as the app takes it: name, type and base64 bytes.
	 *
	 * @param string $pdf  The file.
	 * @param string $name File name, without .pdf.
	 * @return array{name: string, type: string, data: string, size: int}
	 */
	public static function file( string $pdf, string $name ): array {
		$name = sanitize_file_name( '' !== trim( $name ) ? $name : 'document' );
		return array(
			'name' => $name . '.pdf',
			'type' => 'application/pdf',
			'data' => base64_encode( $pdf ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- A file sent as JSON.
			'size' => strlen( $pdf ),
		);
	}

	/**
	 * Writes a file into the private temp folder (for attaching to mail),
	 * returning its path. The caller removes it.
	 *
	 * @param string $pdf  The file.
	 * @param string $name A name for it (kept in the path for the mailer).
	 * @return string
	 */
	public static function temp( string $pdf, string $name ): string {
		// 128 random bits: the file inside keeps a readable name for the
		// mail it is attached to, so the folder's name is what cannot be guessed.
		$dir = trailingslashit( \Cliezoo\Infrastructure\Storage\LocalDriver::base() ) . 'tmp/pdf-' . bin2hex( random_bytes( 16 ) );
		wp_mkdir_p( $dir );
		$path = $dir . '/' . sanitize_file_name( $name ) . '.pdf';
		file_put_contents( $path, $pdf ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- The private temp folder.
		return $path;
	}

	/**
	 * Removes a file made by temp() and its folder.
	 *
	 * @param string $path Path.
	 * @return void
	 */
	public static function forget( string $path ): void {
		$base = trailingslashit( \Cliezoo\Infrastructure\Storage\LocalDriver::base() ) . 'tmp/pdf-';
		if ( str_starts_with( $path, $base ) && is_file( $path ) ) {
			wp_delete_file( $path );
			@rmdir( dirname( $path ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Empty by now; harmless when not.
		}
	}
}
