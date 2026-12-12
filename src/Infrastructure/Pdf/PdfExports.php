<?php
/**
 * The PDFs people ask for, each behind the permission its record has.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Infrastructure\Pdf;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Plugin;
use Cliezoo\Infrastructure\Storage\Downloads;
use Cliezoo\Infrastructure\Storage\LocalCopy;
use Cliezoo\Infrastructure\Storage\StorageDriverRegistry;
use Cliezoo\Infrastructure\Storage\Uploads;
use Cliezoo\Pdf\Image\Image;
use Cliezoo\Platform\Documents\DocumentSending;
use Cliezoo\Platform\Documents\Signatures;
use Cliezoo\Platform\Invoices\InvoiceDesign;
use Cliezoo\Platform\Invoices\Invoices;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Permissions\Policy;
use Cliezoo\Platform\Taxonomies\Taxonomies;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML (decision record 0002).

/**
 * Every file starts from loading its record as the person asking, so a
 * PDF never shows what the same person could not read on screen. The
 * public pages' copies start from the page's own link instead (DocumentPage,
 * PayPage), which is the permission a client holds.
 */
final class PdfExports {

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
	 * The service.
	 *
	 * @return Pdf
	 */
	private function pdf(): Pdf {
		return $this->plugin->get( Pdf::class );
	}

	/**
	 * A document, as the client reads it (a draft is marked so).
	 *
	 * @param Actor  $actor Who asks.
	 * @param string $uid   The document.
	 * @return array<string, mixed>
	 */
	public function document( Actor $actor, string $uid ): array {
		$row = (array) $this->plugin->service( 'documents' )->load( $actor, $uid, Policy::VIEW );
		return Pdf::file( $this->document_bytes( $row ), $this->name( $row ) );
	}

	/**
	 * A document's bytes from its row (whoever calls has been allowed).
	 *
	 * @param array<string, mixed> $row  The document.
	 * @param string|null          $link The public link being read, if any.
	 * @return string
	 * @throws ActionError When it is an agreement made elsewhere (its file is the record).
	 */
	public function document_bytes( array $row, ?string $link = null ): string {
		if ( ! empty( $row['external'] ) ) {
			throw ActionError::validation( __( 'This agreement was made elsewhere: its own file is the copy to keep.', 'cliezoo' ) );
		}
		$frozen = json_decode( (string) ( $row['snapshot'] ?? '' ), true );
		$read   = $this->plugin->get( DocumentSending::class )->as_read( $row, $link ) + array(
			'to'       => is_array( $frozen ) ? (string) ( $frozen['to'] ?? '' ) : '',
			'language' => (string) ( $row['language'] ?? '' ),
		);
		$draft  = in_array( (string) ( $row['status'] ?? 'draft' ), array( 'draft', 'awaiting_approval', 'approved' ), true );
		return ( new DocumentPdf( $this->pdf() ) )->render( $read, array(), $draft );
	}

	/**
	 * The signature audit certificate (whoever may read the evidence).
	 *
	 * @param Actor  $actor Who asks.
	 * @param string $uid   The document.
	 * @return array<string, mixed>
	 * @throws ActionError When nobody has signed.
	 */
	public function certificate( Actor $actor, string $uid ): array {
		$evidence = $this->plugin->get( Signatures::class )->evidence( $actor, $uid );
		if ( empty( $evidence['certificate'] ) ) {
			throw ActionError::validation( __( 'Nobody has signed this yet, so there is nothing to certify.', 'cliezoo' ) );
		}
		/* translators: %s: a document number. */
		$name = sprintf( __( '%s signature certificate', 'cliezoo' ), (string) ( $evidence['number'] ?? '' ) );
		return Pdf::file( ( new CertificatePdf( $this->pdf() ) )->render( $evidence ), $name );
	}

	/**
	 * Where to download the sealed signed copy (made now if the job has
	 * not run yet).
	 *
	 * @param Actor  $actor Who asks.
	 * @param string $uid   The document.
	 * @return array<string, mixed>
	 * @throws ActionError When it is not signed by everybody.
	 */
	public function signed_copy( Actor $actor, string $uid ): array {
		$file = $this->plugin->get( SignedCopy::class )->for_actor( $actor, $uid );
		if ( ! $file ) {
			throw ActionError::validation( __( 'A sealed copy is made when everybody has signed.', 'cliezoo' ) );
		}
		return array(
			'name' => (string) $file['name'],
			'url'  => Downloads::signed_url( (string) $file['uid'], 300 ),
		);
	}

	/**
	 * An invoice, in its own layout.
	 *
	 * @param Actor  $actor Who asks.
	 * @param string $uid   The invoice.
	 * @return array<string, mixed>
	 */
	public function invoice( Actor $actor, string $uid ): array {
		$row = (array) $this->plugin->service( 'invoices' )->load( $actor, $uid, Policy::VIEW );
		return Pdf::file( $this->invoice_bytes( $row ), $this->invoice_name( $row ) );
	}

	/**
	 * Who an invoice is from and to, line by line, exactly as its PDF
	 * prints them, for the in-app preview (F-0220).
	 *
	 * @param Actor  $actor Who asks.
	 * @param string $uid   The invoice.
	 * @return array{from: array<int, string>, to: array<int, string>}
	 */
	public function invoice_parties( Actor $actor, string $uid ): array {
		$row      = (array) $this->plugin->service( 'invoices' )->load( $actor, $uid, Policy::VIEW );
		$branding = (array) $this->plugin->settings()->all( 'branding' );
		// And the studio's name and tagline, which the PDF prints at the
		// top and the preview did not (F-0220).
		return ( new InvoicePdf( $this->pdf() ) )->party_lines(
			$this->plugin->get( Invoices::class )->printable( $row ),
			$this->plugin->get( InvoiceDesign::class )->look()
		) + array(
			'name'    => $this->pdf()->workspace_name(),
			'tagline' => trim( (string) ( $branding['tagline'] ?? '' ) ),
		);
	}

	/**
	 * An invoice's bytes from its row.
	 *
	 * @param array<string, mixed> $row The invoice.
	 * @return string
	 */
	public function invoice_bytes( array $row ): string {
		$terms = array();
		foreach ( $this->plugin->get( Taxonomies::class )->values( 'invoice_terms' ) as $term ) {
			$terms[ (string) $term['value'] ] = (string) $term['label'];
		}
		return ( new InvoicePdf( $this->pdf() ) )->render(
			$this->plugin->get( Invoices::class )->printable( $row ),
			$this->plugin->get( InvoiceDesign::class )->look(),
			$terms
		);
	}

	/**
	 * An invoice's file name.
	 *
	 * @param array<string, mixed> $row The invoice.
	 * @return string
	 */
	public function invoice_name( array $row ): string {
		$number = (string) ( $row['number'] ?? '' );
		return '' !== $number ? $number : __( 'invoice-draft', 'cliezoo' );
	}

	/**
	 * A payment's receipt.
	 *
	 * @param Actor  $actor Who asks.
	 * @param string $uid   The payment.
	 * @return array<string, mixed>
	 */
	public function receipt( Actor $actor, string $uid ): array {
		$row = (array) $this->plugin->service( 'payments' )->load( $actor, $uid, Policy::VIEW );
		/* translators: %s: a payment number. */
		return Pdf::file( $this->receipt_bytes( $row ), sprintf( __( 'Receipt %s', 'cliezoo' ), (string) ( $row['number'] ?? '' ) ) );
	}

	/**
	 * A receipt's bytes from the payment row.
	 *
	 * @param array<string, mixed> $row The payment.
	 * @return string
	 */
	public function receipt_bytes( array $row ): string {
		$client      = (int) ( $row['client_id'] ?? 0 ) > 0 ? $this->plugin->service( 'clients' )->repository()->find( (int) $row['client_id'] ) : null;
		$allocations = array();
		$language    = '';
		foreach ( $this->plugin->service( 'payment_allocations' )->repository()->where( array( 'payment_id' => (int) $row['id'] ), 'id', 200 ) as $one ) {
			$invoice       = $this->plugin->service( 'invoices' )->repository()->find( (int) $one['invoice_id'] );
			$language      = '' !== $language ? $language : (string) ( $invoice['language'] ?? '' );
			$allocations[] = array(
				'invoice' => is_array( $invoice ) ? (string) ( $invoice['number'] ?? '' ) : '',
				'amount'  => (int) $one['amount'],
			);
		}
		return ( new ReceiptPdf( $this->pdf() ) )->render(
			array(
				'number'    => (string) ( $row['number'] ?? '' ),
				'paid_on'   => (string) ( $row['paid_on'] ?? '' ),
				'currency'  => (string) ( $row['currency'] ?? '' ),
				'amount'    => (int) ( $row['amount'] ?? 0 ),
				'method'    => (string) ( $row['method'] ?? '' ),
				'reference' => (string) ( $row['reference'] ?? '' ),
				'refunded'  => (int) ( $row['refunded'] ?? 0 ),
				'client'    => is_array( $client ) ? (string) $client['name'] : '',
				'language'  => $language,
			),
			$allocations
		);
	}

	/**
	 * A doc, with only the pictures the person asking may download.
	 *
	 * @param Actor  $actor Who asks.
	 * @param string $uid   The doc.
	 * @return array<string, mixed>
	 */
	public function doc( Actor $actor, string $uid ): array {
		$row     = (array) $this->plugin->service( 'docs' )->load( $actor, $uid, Policy::VIEW );
		$content = $row['content'] ?? array();
		$content = is_string( $content ) ? json_decode( $content, true ) : $content;
		$title   = (string) ( $row['title'] ?? ( $row['name'] ?? '' ) );
		$files   = $this->plugin->service( 'files' )->repository();
		$uploads = $this->plugin->get( Uploads::class );
		$drivers = $this->plugin->get( StorageDriverRegistry::class );
		$budget  = 30;
		$doc_id  = (int) ( $row['id'] ?? 0 );
		$media   = static function ( string $file ) use ( $actor, $files, $uploads, $drivers, &$budget, $doc_id ): ?string {
			if ( $budget-- <= 0 || 1 !== preg_match( '/^[0-9A-HJKMNP-TV-Z]{26}$/', $file ) ) {
				return null;
			}
			$found = $files->first( array( 'uid' => $file ) );
			if ( ! is_array( $found ) || 'ready' !== (string) ( $found['status'] ?? '' ) || ! in_array( (string) ( $found['mime'] ?? '' ), array( 'image/jpeg', 'image/png' ), true ) ) {
				return null;
			}
			// A picture uploaded into this doc is part of it: the page shows
			// it to whoever may read the doc (Docs::media), so the PDF does
			// too. A client's export left it out, because pictures in docs
			// are kept internal (D-0176). Any other file needs its own right.
			$part = 'docs' === (string) ( $found['object_type'] ?? '' ) && (int) ( $found['object_id'] ?? 0 ) === $doc_id;
			if ( ! $part && ! $uploads->can_download( $actor, $found ) ) {
				return null;
			}
			$copy = LocalCopy::of( $drivers->get( (string) $found['storage_driver'] ), (string) $found['object_key'], Image::MOST_BYTES );
			if ( null === $copy ) {
				return null;
			}
			try {
				$bytes = file_get_contents( $copy->path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local copy of a stored picture, size-limited.
			} finally {
				$copy->release();
			}
			return false === $bytes ? null : $bytes;
		};
		$pdf     = ( new DocPdf( $this->pdf(), $media ) )->render( $title, is_array( $content ) ? $content : array() );
		return Pdf::file( $pdf, $title );
	}

	/**
	 * A document's file name.
	 *
	 * @param array<string, mixed> $row The document.
	 * @return string
	 */
	public function name( array $row ): string {
		return trim( (string) ( $row['number'] ?? '' ) . ' ' . (string) ( $row['name'] ?? '' ) );
	}

	/**
	 * Makes the PDF an email asked for (its meta's `pdf`: [kind, row id])
	 * into the private temp folder.
	 *
	 * @param array<int, string>   $paths Paths so far.
	 * @param array<string, mixed> $meta  The email's meta.
	 * @return array<int, string>
	 */
	public function attach( array $paths, array $meta ): array {
		$want = $meta['pdf'] ?? null;
		if ( ! is_array( $want ) || 2 !== count( $want ) ) {
			return $paths;
		}
		list( $kind, $id ) = array_values( $want );
		try {
			if ( 'invoice' === $kind ) {
				$row = $this->plugin->service( 'invoices' )->repository()->find( (int) $id );
				if ( is_array( $row ) ) {
					$paths[] = Pdf::temp( $this->invoice_bytes( $row ), $this->invoice_name( $row ) );
				}
			} elseif ( 'receipt' === $kind ) {
				$row = $this->plugin->service( 'payments' )->repository()->find( (int) $id );
				if ( is_array( $row ) ) {
					/* translators: %s: a payment number. */
					$paths[] = Pdf::temp( $this->receipt_bytes( $row ), sprintf( __( 'Receipt %s', 'cliezoo' ), (string) ( $row['number'] ?? '' ) ) );
				}
			}
		} catch ( \Throwable $e ) {
			// The email still goes, with its link: a missing attachment is
			// better than a missing invoice email.
			\Cliezoo\Core\Logger::warning(
				'PDF for an email could not be made',
				array(
					'kind'  => (string) $kind,
					'error' => $e->getMessage(),
				)
			);
		}
		return $paths;
	}
}
