<?php
/**
 * An agreement that was signed somewhere else, kept here as the record.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Documents;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Plugin;
use Cliezoo\Core\RateLimiter;
use Cliezoo\Core\Request;
use Cliezoo\Infrastructure\Storage\Downloads;
use Cliezoo\Infrastructure\Storage\Uploads;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Permissions\Policy;
use Cliezoo\Platform\Records\PublicLinks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML (decision record 0002).

/**
 * A contract signed on paper, or in another tool, made into a record.
 *
 * Most of what a studio has signed was signed before Cliezoo existed, and a
 * system that can only hold the agreements it produced itself is a system with
 * half the agreements in it. So the uploaded file becomes the document: it
 * takes the same number series, the same client, the same renewal dates and
 * the same reminders as one written here, and it says on its face that the
 * signature happened elsewhere, so nobody waits for one that already exists.
 *
 * What it is not is an attachment. A PDF clipped to an empty record renders as
 * a blank page on the client's own screen, which is the one screen that
 * matters.
 */
final class DocumentFile {

	/**
	 * What an agreement may arrive as.
	 *
	 * A closed list, and a short one: the point is a document somebody signed,
	 * so a photograph or a spreadsheet is almost certainly the wrong file —
	 * and a mistake caught here is better than a contract record holding a
	 * picture of a cat.
	 */
	private const ALLOWED = array(
		'application/pdf',
		'application/msword',
		'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
		'application/rtf',
		'text/rtf',
	);

	/**
	 * The plugin.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Holds the plugin.
	 *
	 * @param Plugin $plugin The plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Makes a document out of a file that has already been uploaded.
	 *
	 * @param Actor                $actor Who is filing it.
	 * @param array<string, mixed> $in    file, kind?, name?, client?, contact?,
	 *                                    lead?, deal?, project?, signed_on?,
	 *                                    value?, currency?, starts_on?, ends_on?.
	 * @return array<string, mixed>
	 * @throws ActionError When the file is not an agreement, or is not there.
	 */
	public function upload( Actor $actor, array $in ): array {
		$file = $this->file( $actor, (string) ( $in['file'] ?? '' ) );

		$kind = (string) ( $in['kind'] ?? 'contract' );
		if ( ! array_key_exists( $kind, DocumentsModule::kinds() ) ) {
			throw ActionError::validation( __( 'That is not a kind of document this engine keeps.', 'cliezoo' ) );
		}

		$name = trim( wp_strip_all_tags( (string) ( $in['name'] ?? '' ) ) );
		if ( '' === $name ) {
			// The file's own name, without the extension: "Retainer 2026.pdf"
			// is what the studio already called it, and asking them to type it
			// again is asking them to type it again.
			$name = (string) preg_replace( '/\.[A-Za-z0-9]{1,8}$/', '', (string) $file['name'] );
		}
		if ( '' === $name ) {
			$name = __( 'Signed agreement', 'cliezoo' );
		}

		$signed = $this->signed_on( (string) ( $in['signed_on'] ?? '' ) );

		$values = array(
			'kind'     => $kind,
			'name'     => $name,
			'file'     => (string) $file['uid'],
			'external' => true,
			'content'  => array(),
		);
		foreach ( array( 'client', 'contact', 'lead', 'deal', 'project', 'currency', 'value', 'starts_on', 'ends_on' ) as $carried ) {
			if ( isset( $in[ $carried ] ) && '' !== $in[ $carried ] ) {
				$values[ $carried ] = $in[ $carried ];
			}
		}
		// The client the file was already filed under, when nobody said.
		if ( ! isset( $values['client'] ) && ! empty( $file['client_id'] ) ) {
			$carried = $this->plugin->service( 'clients' )->repository()->find( (int) $file['client_id'] );
			if ( is_array( $carried ) ) {
				$values['client'] = (string) $carried['uid'];
			}
		}

		$made = (array) $this->plugin->service( 'documents' )->create( $actor, $values );
		$row  = (array) $this->plugin->service( 'documents' )->repository()->find_by_uid( (string) $made['uid'] );

		// Signed, and dated when it was signed rather than when it was typed
		// in. These are readonly fields — the engine sets them when a
		// signature lands — so they are written here rather than asked for.
		$this->plugin->service( 'documents' )->repository()->update(
			(int) $row['id'],
			array(
				'status'      => 'accepted',
				'accepted_at' => $signed,
				'signed_at'   => $signed,
			)
		);

		// And the file now belongs to the document, so it is listed with it
		// and travels with it in an export.
		$this->plugin->service( 'files' )->repository()->update(
			(int) $file['id'],
			array(
				'object_type' => 'documents',
				'object_id'   => (int) $row['id'],
			)
		);

		do_action(
			'cliezoo_audit',
			'document_filed',
			array(
				'object_type' => 'documents',
				'object_id'   => (int) $row['id'],
				'file'        => (string) $file['uid'],
			)
		);

		return (array) $this->plugin->service( 'documents' )->get( $actor, (string) $made['uid'] );
	}

	/**
	 * The file behind a document, as a page needs it.
	 *
	 * On a public page the address is signed against the link the client is
	 * reading and lasts minutes: it is a receipt for having opened that link —
	 * passcode and all — rather than a second credential somebody can keep.
	 *
	 * @param array<string, mixed> $row  The document row.
	 * @param string|null          $link Null on the studio's own screens; the
	 *                                   link's uid on a public page, or '' when
	 *                                   a public page has no link to bind to.
	 * @return array<string, mixed>|null
	 */
	public function shown( array $row, ?string $link = null ): ?array {
		if ( empty( $row['file_id'] ) ) {
			return null;
		}
		$file = $this->plugin->service( 'files' )->repository()->find( (int) $row['file_id'] );
		if ( ! is_array( $file ) || ! empty( $file['deleted_at'] ) ) {
			return null;
		}
		return array(
			'name' => (string) $file['name'],
			'size' => (int) $file['size'],
			'url'  => $this->address( (string) $file['uid'], $link ),
		);
	}

	/**
	 * Where a page asks for the file.
	 *
	 * On the studio's own screens, the ordinary signed address every file has.
	 * On a public page, one bound to the link being read — so taking the link
	 * back takes the file back with it, which a general signed address would
	 * not. A public page with no link gets nothing rather than a general one.
	 *
	 * @param string      $uid  The file's uid.
	 * @param string|null $link Null for the studio, the link's uid publicly.
	 * @return string
	 */
	private function address( string $uid, ?string $link ): string {
		if ( null === $link ) {
			return Downloads::signed_url( $uid, 900 );
		}
		return '' === $link ? '' : Downloads::shared_url( $uid, $link, 300, 'df' );
	}

	/**
	 * Serves the file of a document at `/cz/df/{uid}`.
	 *
	 * Everything is checked again here rather than trusted from the page:
	 * between reading and clicking, the link may have been taken back, the
	 * document may have gone in the bin, or the file may have been swapped for
	 * another one.
	 *
	 * @param string $uid The file's uid.
	 * @return void
	 */
	public function serve( string $uid ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- A signed URL is the credential.
		$expires = isset( $_GET['e'] ) ? (int) $_GET['e'] : 0;
		$sig     = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$link    = isset( $_GET['l'] ) ? sanitize_text_field( wp_unslash( $_GET['l'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( '' === $link || ! Downloads::verify_shared( $uid, $link, $expires, $sig ) ) {
			status_header( 403 );
			exit;
		}
		if ( RateLimiter::hit( 'document-file:' . Request::ip(), 300, 300 ) ) {
			status_header( 429 );
			exit;
		}

		$now = $this->live_link( $link );
		$row = $this->plugin->service( 'files' )->repository()->find_by_uid( $uid );
		if ( ! $now || ! is_array( $row ) || ! empty( $row['deleted_at'] ) ) {
			status_header( 404 );
			exit;
		}

		$document = $this->plugin->service( 'documents' )->repository()->find( (int) $now['object_id'] );
		if ( ! is_array( $document )
			|| ! empty( $document['deleted_at'] )
			|| (int) ( $document['file_id'] ?? 0 ) !== (int) $row['id'] ) {
			status_header( 404 );
			exit;
		}

		// And whoever shared it must still be allowed to: a link outlives the
		// person's permissions, and it should not outlive them quietly.
		$sharer = $this->plugin->get( PublicLinks::class )->sharer( $link );
		if ( $sharer->is_guest() || ! $this->plugin->get( Uploads::class )->can_download( $sharer, $row ) ) {
			status_header( 404 );
			exit;
		}

		do_action(
			'cliezoo_audit',
			'public_link_downloaded',
			array(
				'object_type' => 'files',
				'object_id'   => (int) $row['id'],
				'link'        => $link,
				'ip'          => Request::ip(),
			)
		);
		Downloads::output(
			array(
				'driver' => (string) $row['storage_driver'],
				'key'    => (string) $row['object_key'],
				'mime'   => (string) $row['mime'],
				'name'   => (string) $row['name'],
				'inline' => true,
				'cache'  => 'private, no-store',
			)
		);
		exit;
	}

	/**
	 * A document link still worth honouring, or null.
	 *
	 * @param string $uid The link's uid.
	 * @return array<string, mixed>|null
	 */
	private function live_link( string $uid ): ?array {
		$row = $this->plugin->service( 'public_links' )->repository()->find_by_uid( $uid );
		if ( ! is_array( $row )
			|| null !== $row['revoked_at']
			|| 'documents' !== (string) $row['object_type']
			// A signer's own link is not accepted here, and does not need to
			// be: an agreement signed elsewhere is never sent out for
			// signing, so it never has signer links.
			|| 'document' !== (string) $row['purpose']
			|| ( ! empty( $row['expires_at'] ) && strtotime( (string) $row['expires_at'] . ' UTC' ) < time() )
		) {
			return null;
		}
		return $row;
	}

	/**
	 * The file, if this person may read it and it is an agreement.
	 *
	 * @param Actor  $actor Who is asking.
	 * @param string $uid   The file's uid.
	 * @return array<string, mixed>
	 * @throws ActionError When there is no such file, or it is not one of these.
	 */
	private function file( Actor $actor, string $uid ): array {
		if ( '' === $uid ) {
			throw ActionError::validation( __( 'Upload the signed file first, then file it as a contract.', 'cliezoo' ) );
		}
		$row = (array) $this->plugin->service( 'files' )->load( $actor, $uid, Policy::VIEW );
		if ( 'ready' !== (string) $row['status'] ) {
			throw ActionError::conflict( __( 'That file has not finished uploading yet.', 'cliezoo' ) );
		}
		if ( ! in_array( (string) $row['mime'], self::ALLOWED, true ) ) {
			throw ActionError::validation(
				__( 'An agreement is kept as a PDF or a Word document. Anything else is almost certainly the wrong file.', 'cliezoo' )
			);
		}
		// One file, one agreement. Filing the same PDF twice would give one
		// signed contract two numbers, and an accountant asking about either of
		// them would be told about a different piece of paper.
		$already = $this->plugin->service( 'documents' )->repository()->where(
			array( 'file_id' => (int) $row['id'] ),
			'id',
			1
		);
		if ( $already ) {
			$one = (array) $already[0];
			throw ActionError::conflict(
				sprintf(
					/* translators: %s: the number of the document it is already filed as. */
					__( 'That file is already filed as %s. Open that one rather than making a second record of the same agreement.', 'cliezoo' ),
					(string) ( $one['number'] ?? '' )
				)
			);
		}
		return $row;
	}

	/**
	 * The day it was signed, as a moment.
	 *
	 * Midday rather than midnight: a date with no time on it becomes the day
	 * before for anybody far enough east, and "signed the day before we sent
	 * it" is a question nobody wants to have to answer.
	 *
	 * @param string $said What was typed, as Y-m-d.
	 * @return string
	 * @throws ActionError When it is not a date, or has not happened yet.
	 */
	private function signed_on( string $said ): string {
		if ( '' === $said ) {
			return gmdate( 'Y-m-d H:i:s' );
		}
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $said ) ) {
			throw ActionError::validation( __( 'The day it was signed is a date, like 2026-04-09.', 'cliezoo' ) );
		}
		$when = strtotime( $said . ' 12:00:00 UTC' );
		if ( false === $when ) {
			throw ActionError::validation( __( 'That is not a day in the calendar.', 'cliezoo' ) );
		}
		if ( $when > time() + DAY_IN_SECONDS ) {
			throw ActionError::validation(
				__( 'That day has not happened yet. A signature cannot be dated in the future.', 'cliezoo' )
			);
		}
		return gmdate( 'Y-m-d H:i:s', $when );
	}
}
