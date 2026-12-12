<?php
/**
 * The signature audit certificate.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Infrastructure\Pdf;

use Cliezoo\Pdf\Document\Document;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A record of how a document was signed, held to the rules in decision S02
 * §4: titled as what it is, saying on its face that it is not the agreement
 * and carries no signature, no letterhead, no signature pictures, every
 * fact from the stored evidence, and the fingerprint of the frozen copy —
 * with any disagreement between that and the words as they are now said
 * out loud rather than smoothed over.
 */
final class CertificatePdf {

	/**
	 * Service.
	 *
	 * @var Pdf
	 */
	private Pdf $pdf;

	/**
	 * Constructor.
	 *
	 * @param Pdf $pdf Service.
	 */
	public function __construct( Pdf $pdf ) {
		$this->pdf = $pdf;
	}

	/**
	 * The certificate as its own file.
	 *
	 * @param array<string, mixed> $evidence Signatures::evidence().
	 * @return string
	 */
	public function render( array $evidence ): string {
		$doc = $this->pdf->document( __( 'Signature audit certificate', 'cliezoo' ) );
		$this->add( $doc, $evidence );
		return $doc->output();
	}

	/**
	 * Adds the certificate's pages to a document.
	 *
	 * @param Document             $doc      Document.
	 * @param array<string, mixed> $evidence Signatures::evidence().
	 * @return void
	 */
	public function add( Document $doc, array $evidence ): void {
		$flow  = $this->pdf->flow( $doc, array( 'size' => 'a4' ), '', array( 'footer_text' => __( 'Signature audit certificate', 'cliezoo' ) ) );
		$muted = array(
			'size'  => 8,
			'color' => '#475569',
		);
		$mono  = array(
			'family' => 'mono',
			'size'   => 7.5,
		);

		$flow->heading( __( 'Signature audit certificate', 'cliezoo' ), 1, array( 'before' => 0 ) );
		$flow->text(
			__( 'This is a record of how a document was signed, made from the evidence kept when each person signed. It is not the agreement, and nothing on it is a signature.', 'cliezoo' ),
			array(
				'style' => $muted,
				'after' => 12,
			)
		);

		$fresh   = (string) ( $evidence['fingerprint'] ?? '' );
		$signers = array_values( array_filter( (array) ( $evidence['signers'] ?? array() ), 'is_array' ) );
		$stored  = array();
		foreach ( $signers as $one ) {
			$print = (string) ( $one['evidence']['fingerprint'] ?? '' );
			if ( '' !== $print ) {
				$stored[ $print ] = true;
			}
		}

		$flow->heading( __( 'The document', 'cliezoo' ), 3 );
		$facts = array(
			array( __( 'Number', 'cliezoo' ), (string) ( $evidence['number'] ?? '' ) ),
			array( __( 'Name', 'cliezoo' ), (string) ( $evidence['name'] ?? '' ) ),
			array(
				__( 'Fingerprint of the signed words (SHA-256)', 'cliezoo' ),
				array(
					'text'  => $fresh,
					'style' => $mono,
				),
			),
		);
		$flow->table( array( array( 'width' => 170 ), array( 'width' => '*' ) ), $facts, array( 'padding' => 5 ) );

		// What the words say now against what each signer signed.
		$differs = '' !== $fresh && $stored && ( count( $stored ) > 1 || ! isset( $stored[ $fresh ] ) );
		$flow->text(
			$differs
				? __( 'The words do not match. At least one person signed words whose fingerprint differs from the document as it stands now. The fingerprint each person signed is given below; the document has changed since, or signers saw different words.', 'cliezoo' )
				: __( 'Every signature below was made against these exact words: the fingerprint each signer’s evidence recorded is the one above.', 'cliezoo' ),
			array(
				'style'  => $differs
					? array(
						'bold'  => true,
						'color' => '#b91c1c',
					)
					: $muted,
				'before' => 4,
				'after'  => 12,
			)
		);

		$timezone = wp_timezone_string();
		foreach ( $signers as $n => $one ) {
			$said = is_array( $one['evidence'] ?? null ) ? $one['evidence'] : array();
			/* translators: 1: a number, 2: the signer's name. */
			$flow->heading( sprintf( __( 'Signer %1$d: %2$s', 'cliezoo' ), $n + 1, (string) ( $one['name'] ?? '' ) ), 3 );
			$rows   = array();
			$rows[] = array( __( 'Signs for', 'cliezoo' ), 'us' === (string) ( $one['role'] ?? '' ) ? __( 'The studio', 'cliezoo' ) : __( 'The client', 'cliezoo' ) );
			$rows[] = array(
				__( 'State', 'cliezoo' ),
				array(
					'signed'   => __( 'Signed', 'cliezoo' ),
					'declined' => __( 'Declined', 'cliezoo' ),
				)[ (string) ( $one['status'] ?? '' ) ] ?? __( 'Not signed', 'cliezoo' ),
			);
			if ( 'signed' === (string) ( $one['status'] ?? '' ) ) {
				$at     = (string) ( $said['at'] ?? '' );
				$time   = '' !== $at ? strtotime( $at ) : false;
				$rows[] = array( __( 'Signed as', 'cliezoo' ), (string) ( $one['as'] ?? '' ) );
				$rows[] = array(
					__( 'How', 'cliezoo' ),
					array(
						'drawn'    => __( 'Drew a signature', 'cliezoo' ),
						'typed'    => __( 'Typed their name', 'cliezoo' ),
						'uploaded' => __( 'Uploaded a picture of a signature', 'cliezoo' ),
					)[ (string) ( $one['way'] ?? '' ) ] ?? (string) ( $one['way'] ?? '' ),
				);
				$rows[] = array(
					__( 'When (UTC)', 'cliezoo' ),
					array(
						'text'  => false !== $time ? gmdate( 'Y-m-d H:i:s', $time ) . ' UTC' : $at,
						'style' => $mono,
					),
				);
				if ( false !== $time ) {
					/* translators: %s: a time zone name. */
					$rows[] = array( sprintf( __( 'When (%s)', 'cliezoo' ), $timezone ), wp_date( 'Y-m-d H:i:s T', $time ) );
				}
				if ( '' !== (string) ( $said['to'] ?? '' ) ) {
					$rows[] = array( __( 'Link sent to', 'cliezoo' ), (string) $said['to'] );
				}
				$rows[] = array(
					__( 'Signed through', 'cliezoo' ),
					'app' === (string) ( $said['link'] ?? '' ) ? __( 'The studio’s own app, signed in', 'cliezoo' ) : (
						'' !== (string) ( $said['link'] ?? '' )
							/* translators: %s: an identifier. */
							? sprintf( __( 'Their own signing link (%s)', 'cliezoo' ), (string) $said['link'] )
							: ''
					),
				);
				if ( '' !== (string) ( $said['identity'] ?? '' ) ) {
					$rows[] = array( __( 'Identity check', 'cliezoo' ), 'email code' === (string) $said['identity'] ? __( 'A code sent to their email address', 'cliezoo' ) : (string) $said['identity'] );
				}
				$rows[] = array(
					__( 'IP address', 'cliezoo' ),
					array(
						'text'  => (string) ( $said['ip'] ?? '' ),
						'style' => $mono,
					),
				);
				$rows[] = array(
					__( 'Device', 'cliezoo' ),
					array(
						'text'  => (string) ( $said['agent'] ?? '' ),
						'style' => array( 'size' => 7.5 ),
					),
				);
				$print  = (string) ( $said['fingerprint'] ?? '' );
				$rows[] = array(
					__( 'Fingerprint they signed', 'cliezoo' ),
					array(
						'text'  => '' !== $print ? $print : __( 'Not recorded', 'cliezoo' ),
						'style' => '' !== $print && $print !== $fresh
							? $mono + array(
								'color' => '#b91c1c',
								'bold'  => true,
							)
							: $mono,
					),
				);
			} elseif ( '' !== (string) ( $one['signed_at'] ?? '' ) ) {
				$rows[] = array( __( 'When', 'cliezoo' ), (string) $one['signed_at'] );
			}
			$flow->table(
				array( array( 'width' => 170 ), array( 'width' => '*' ) ),
				array_values( array_filter( $rows, static fn( array $row ): bool => '' !== ( is_array( $row[1] ) ? (string) ( $row[1]['text'] ?? '' ) : $row[1] ) ) ),
				array( 'padding' => 5 )
			);
		}

		$flow->text(
			array(
				array( __( 'How to check it', 'cliezoo' ) . "\n", array( 'bold' => true ) ),
				__( 'The fingerprint is the SHA-256 of the frozen copy of the document that was sent for signing. Anyone with that copy can compute it again; the same result means the same words.', 'cliezoo' ),
			),
			array(
				'style'  => $muted,
				'before' => 10,
			)
		);
		/* translators: %s: a date and time. */
		$flow->text( sprintf( __( 'Made %s UTC from the stored evidence.', 'cliezoo' ), gmdate( 'Y-m-d H:i' ) ), array( 'style' => $muted ) );
		$flow->finish();
	}
}
