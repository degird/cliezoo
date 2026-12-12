<?php
/**
 * The sealed copy of a signed document.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Infrastructure\Pdf;

use Cliezoo\Core\Logger;
use Cliezoo\Core\Plugin;
use Cliezoo\Infrastructure\Jobs\Jobs;
use Cliezoo\Infrastructure\Mail\Mailer;
use Cliezoo\Infrastructure\Storage\Uploads;
use Cliezoo\Platform\Documents\DocumentSending;
use Cliezoo\Platform\Documents\DocumentTrail;
use Cliezoo\Platform\Documents\Signatures;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * When the last person signs, a job makes one PDF of the agreement as it
 * was signed with its audit certificate after it, seals it with the
 * workspace's key so any later change shows, stores it once (it is never
 * remade), and emails it to everybody who signed. Only the signers get
 * it, and only by email: the file carries their evidence, so it is not
 * on any public link or in the client portal (decision S02 §4.6).
 */
final class SignedCopy {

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
	 * Listens for the last signature and runs the job.
	 *
	 * @return void
	 */
	public function hooks(): void {
		add_action(
			'cliezoo_document_signed',
			function ( array $row ): void {
				$this->plugin->get( Jobs::class )->queue( 'pdf_signed_copy', array( 'id' => (int) $row['id'] ), 0, true );
			}
		);
		add_action(
			'cliezoo_job_pdf_signed_copy',
			function ( array $args ): void {
				$this->make( (int) ( $args['id'] ?? 0 ) );
			}
		);
	}

	/**
	 * Makes, stores and sends the sealed copy (once).
	 *
	 * @param int  $id   The document's row id.
	 * @param bool $send Email it to the signers.
	 * @return array<string, mixed>|null The stored file, or null when there is nothing to seal.
	 */
	public function make( int $id, bool $send = true ): ?array {
		$documents = $this->plugin->service( 'documents' )->repository();
		$row       = $documents->find( $id );
		if ( ! is_array( $row ) || empty( $row['signed_at'] ) || ! empty( $row['external'] ) ) {
			return null;
		}
		if ( (int) ( $row['signed_file_id'] ?? 0 ) > 0 ) {
			$file = $this->plugin->service( 'files' )->repository()->find( (int) $row['signed_file_id'] );
			return is_array( $file ) ? $file : null;
		}

		$pdf  = $this->render( $row );
		$name = trim( (string) ( $row['number'] ?? '' ) . ' ' . (string) $row['name'] ) . ' — ' . __( 'signed', 'cliezoo' );
		$path = Pdf::temp( $pdf, $name );
		try {
			$file = $this->plugin->get( Uploads::class )->store_generated(
				$path,
				$name . '.pdf',
				array(
					'purpose'     => 'signed_copy',
					'object_type' => 'documents',
					'object_id'   => $id,
					'client_id'   => (int) ( $row['client_id'] ?? 0 ) > 0 ? (int) $row['client_id'] : null,
					'access'      => 'internal',
				)
			);
			$documents->update( $id, array( 'signed_file_id' => (int) $file['id'] ) );
			$this->plugin->get( DocumentTrail::class )->add( $row, 'sealed', __( 'A sealed copy was made: the signed document and its audit certificate, in one PDF that shows any later change', 'cliezoo' ) );
			if ( $send ) {
				$this->send( $row, $path );
			}
		} finally {
			Pdf::forget( $path );
		}
		return $file;
	}

	/**
	 * The sealed file's bytes.
	 *
	 * @param array<string, mixed> $row The document.
	 * @return string
	 */
	public function render( array $row ): string {
		$sending = $this->plugin->get( DocumentSending::class );
		$signing = $this->plugin->get( Signatures::class );
		$frozen  = json_decode( (string) ( $row['snapshot'] ?? '' ), true );
		$read    = $sending->as_read( $row ) + array(
			'to'       => is_array( $frozen ) ? (string) ( $frozen['to'] ?? '' ) : '',
			'language' => (string) ( $row['language'] ?? '' ),
		);
		$signers = array();
		foreach ( $signing->signers_of( (int) $row['id'] ) as $one ) {
			$signers[] = array(
				'name'      => (string) $one['name'],
				'role'      => (string) $one['role'],
				'status'    => (string) $one['status'],
				'signed_at' => (string) ( $one['signed_at'] ?? '' ),
				'as'        => (string) ( $one['signed_name'] ?? '' ),
				'way'       => (string) ( $one['signature_way'] ?? '' ),
				'mark'      => (string) ( $one['signature_data'] ?? '' ),
				// What they wrote beside it: their title, their company.
				'beside'    => (array) ( json_decode( (string) ( $one['evidence'] ?? '' ), true )['beside'] ?? array() ),
			);
		}
		/**
		 * The sealed copy of a document written on a file of its own, made
		 * by whatever placed fields on that file. Null to draw the
		 * document from its blocks.
		 *
		 * @param string|null $bytes   The finished, sealed PDF.
		 * @param array       $row     The document.
		 * @param array       $signers Who signed, and how.
		 */
		$made = apply_filters( 'cliezoo_signed_copy_of_file', null, $row, $signers );
		if ( is_string( $made ) && '' !== $made ) {
			return $made;
		}
		$pdf = $this->plugin->get( Pdf::class );
		$doc = ( new DocumentPdf( $pdf ) )->draw( $read, $signers );
		( new CertificatePdf( $pdf ) )->add( $doc, $signing->evidence_of( $row ) );
		/* translators: %s: a document number. */
		$seal = $this->plugin->get( SigningKey::class )->signer( sprintf( __( 'Sealed copy of %s, signed by everybody', 'cliezoo' ), (string) ( $row['number'] ?? '' ) ) );
		if ( ! $seal ) {
			Logger::warning( 'Signed copy made without a seal: openssl is not available', array( 'document' => (int) $row['id'] ) );
		}
		return $doc->output( $seal );
	}

	/**
	 * Emails the sealed copy to every signer.
	 *
	 * @param array<string, mixed> $row  The document.
	 * @param string               $path The file.
	 * @return void
	 */
	private function send( array $row, string $path ): void {
		$mailer = $this->plugin->get( Mailer::class );
		$title  = trim( (string) ( $row['number'] ?? '' ) . ' ' . (string) $row['name'] );
		foreach ( $this->plugin->get( Signatures::class )->signers_of( (int) $row['id'] ) as $one ) {
			if ( ! is_email( (string) $one['email'] ) ) {
				continue;
			}
			$mailer->send_template(
				'document_signed_copy',
				(string) $one['email'],
				array(
					'recipient_name' => (string) $one['name'],
					'title'          => $title,
					'fingerprint'    => $this->plugin->get( SigningKey::class )->fingerprint(),
				),
				array(
					'category'    => 'document',
					'object_type' => 'documents',
					'object_id'   => (int) $row['id'],
					'client_id'   => (int) ( $row['client_id'] ?? 0 ),
					'attachments' => array( $path ),
				)
			);
		}
	}

	/**
	 * The sealed copy for somebody allowed to read the evidence.
	 *
	 * @param Actor  $actor Who asks.
	 * @param string $uid   The document.
	 * @return array<string, mixed>|null The stored file, or null when not signed.
	 */
	public function for_actor( Actor $actor, string $uid ): ?array {
		$row = $this->plugin->service( 'documents' )->load( $actor, $uid, \Cliezoo\Platform\Permissions\Policy::VIEW );
		return $this->make( (int) $row['id'], false );
	}
}
