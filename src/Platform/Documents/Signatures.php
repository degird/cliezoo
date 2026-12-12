<?php
/**
 * Signing a document, and what a signature has to be able to prove.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Documents;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Plugin;
use Cliezoo\Core\Request;
use Cliezoo\Infrastructure\Mail\Mailer;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Permissions\Policy;
use Cliezoo\Platform\Records\PublicLinks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML (decision record 0002).

/**
 * A signature is not a picture of a name; it is an argument somebody can lose.
 *
 * Which means the picture is the least important part. What matters is what
 * can be shown afterwards: that this person, at this address, was sent their
 * own link; that they opened it from this machine at this moment; and that
 * what they signed was *this* document and not a version edited later. So
 * every signature keeps the fingerprint of the frozen copy it was made
 * against, and a document whose words changed after signing could be shown to
 * have changed — which is the whole point of holding the fingerprint rather
 * than trusting the record.
 *
 * Each signer gets their own link. Not one link everybody shares: a shared
 * link cannot tell who used it, and "somebody at the client signed it" is not
 * evidence of anything. The link is the credential and the evidence rests on
 * it, which is also why signing is refused when the document has changed.
 *
 * Absent from Free and named as Pro rather than half-built: a signing order
 * that must be followed and an SMS code as a second check. The certificate is
 * a PDF made from the stored evidence (documents.certificate), and when the
 * last person signs a sealed copy is made and sent to every signer
 * (Infrastructure\Pdf\SignedCopy).
 */
final class Signatures {

	/**
	 * How a signature was made.
	 */
	public const WAYS = array( 'drawn', 'typed', 'uploaded' );

	/**
	 * What a mark may be, and what its bytes have to start with.
	 *
	 * Two raster formats and nothing else. Not SVG: an SVG is a document that
	 * can carry script and fetch things, and a signature is the last place to
	 * accept one — it is drawn back on a page somebody is about to rely on.
	 */
	private const MARKS = array(
		'image/png'  => IMAGETYPE_PNG,
		'image/jpeg' => IMAGETYPE_JPEG,
	);

	/**
	 * The most a mark may weigh, decoded. A signature drawn on a phone is a
	 * few kilobytes; a hundred and fifty thousand is room for a photograph of
	 * one on paper and no room for anything else.
	 */
	private const MARK_BYTES = 150000;

	/**
	 * The plugin.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Holds the plugin it reads its services from.
	 *
	 * @param Plugin $plugin The plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Asks the people named on a document to sign it.
	 *
	 * @param Actor  $actor Who is asking.
	 * @param string $uid   The document.
	 * @return array<string, mixed> Who was asked, and how many.
	 * @throws ActionError When there is nobody to ask, or nothing to sign.
	 */
	public function ask( Actor $actor, string $uid ): array {
		$service = $this->plugin->service( 'documents' );
		$row     = $service->load( $actor, $uid, Policy::UPDATE );

		if ( ! empty( $row['external'] ) ) {
			throw ActionError::conflict(
				__( 'This one was signed elsewhere and filed here as the record. Asking for it again would be asking for a second agreement.', 'cliezoo' )
			);
		}

		if ( empty( $row['sent_at'] ) ) {
			throw ActionError::validation(
				__( 'Send the document first. Nobody signs something they have not been shown.', 'cliezoo' )
			);
		}

		$signers = $this->signers_of( (int) $row['id'] );
		if ( ! $signers ) {
			throw ActionError::validation(
				__( 'Add the people who need to sign it first.', 'cliezoo' )
			);
		}

		$pending = array_values( array_filter( $signers, static fn( $one ): bool => 'pending' === (string) $one['status'] ) );
		/**
		 * Which of the signers still to sign are asked now: all of them, or
		 * (where an add-on keeps an order) only the one whose turn it is.
		 *
		 * @param array $pending The signers still to sign, in order.
		 * @param array $row     The document.
		 */
		$now   = (array) apply_filters( 'cliezoo_signers_to_ask', $pending, $row );
		$asked = 0;
		foreach ( $now as $signer ) {
			$this->invite( $actor, (array) $row, (array) $signer );
			++$asked;
		}

		return array(
			'asked'   => $asked,
			'signers' => $this->as_told( (int) $row['id'] ),
		);
	}

	/**
	 * Reminds whoever has been asked and has not signed yet, with the link
	 * they already have (a new one would leave the first email pointing at
	 * nothing). Not the same person twice in a day: a reminder an hour after
	 * the last is nagging, and nagging is how a client stops reading.
	 *
	 * @param Actor  $actor Who is reminding.
	 * @param string $uid   The document.
	 * @return array<string, mixed>
	 * @throws ActionError When the document is not out for signing.
	 */
	public function remind( Actor $actor, string $uid ): array {
		$row = (array) $this->plugin->service( 'documents' )->load( $actor, $uid, Policy::UPDATE );
		if ( ! empty( $row['external'] ) || empty( $row['sent_at'] ) ) {
			throw ActionError::validation( __( 'This one is not out for signing, so there is nobody to remind.', 'cliezoo' ) );
		}
		$links  = $this->plugin->get( PublicLinks::class );
		$counts = array(
			'reminded'  => 0,
			'recently'  => 0,
			'not_asked' => 0,
		);
		$day    = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
		foreach ( $this->signers_of( (int) $row['id'] ) as $signer ) {
			if ( 'pending' !== (string) $signer['status'] ) {
				continue;
			}
			if ( empty( $signer['asked_at'] ) ) {
				++$counts['not_asked'];
				continue;
			}
			if ( ! empty( $signer['reminded_at'] ) && (string) $signer['reminded_at'] > $day ) {
				++$counts['recently'];
				continue;
			}
			$token = $links->published_token( 'document_signers', (string) $signer['uid'], 'sign' );
			if ( '' === $token ) {
				// Their link was revoked: a reminder needs one that works.
				$this->invite( $actor, $row, (array) $signer );
			} else {
				$this->plugin->get( Mailer::class )->queue(
					'document_sign_reminder',
					(string) $signer['email'],
					array(
						'recipient_name' => (string) $signer['name'],
						'number'         => (string) ( $row['number'] ?? '' ),
						'name'           => (string) $row['name'],
						'url'            => PublicLinks::url( 'sign', $token ),
					),
					array(
						'object_type' => 'documents',
						'object_id'   => (int) $row['id'],
						'client_id'   => (int) ( $row['client_id'] ?? 0 ),
						'category'    => 'document',
						'locale'      => (string) ( $row['language'] ?? '' ),
					)
				);
			}
			$this->plugin->service( 'document_signers' )->repository()->update( (int) $signer['id'], array( 'reminded_at' => gmdate( 'Y-m-d H:i:s' ) ) );
			++$counts['reminded'];
		}
		$this->plugin->get( DocumentTrail::class )->add(
			$row,
			'sign_reminded',
			/* translators: %d: how many people were reminded. */
			sprintf( _n( 'Reminded %d person to sign', 'Reminded %d people to sign', $counts['reminded'], 'cliezoo' ), $counts['reminded'] ),
			$actor
		);
		return $counts + array( 'signers' => $this->as_told( (int) $row['id'] ) );
	}

	/**
	 * Sends one signer their own link.
	 *
	 * @param Actor                $actor  Who is asking.
	 * @param array<string, mixed> $row    The document.
	 * @param array<string, mixed> $signer The signer.
	 * @return void
	 */
	public function invite( Actor $actor, array $row, array $signer ): void {
		$link = $this->plugin->get( PublicLinks::class )->create(
			$actor,
			array(
				'object_type' => 'document_signers',
				'uid'         => (string) $signer['uid'],
				'purpose'     => 'sign',
			)
		);

		$this->plugin->service( 'document_signers' )->repository()->update(
			(int) $signer['id'],
			array( 'asked_at' => gmdate( 'Y-m-d H:i:s' ) )
		);

		$this->plugin->get( Mailer::class )->queue(
			'document_sign',
			(string) $signer['email'],
			array(
				'number' => (string) ( $row['number'] ?? '' ),
				'name'   => (string) $row['name'],
				'url'    => (string) ( $link['url'] ?? '' ),
			),
			array(
				'object_type' => 'documents',
				'object_id'   => (int) $row['id'],
				'client_id'   => (int) ( $row['client_id'] ?? 0 ),
				'category'    => 'document',
				'locale'      => (string) ( $row['language'] ?? '' ),
			)
		);
		$this->plugin->get( DocumentTrail::class )->add(
			$row,
			'asked',
			/* translators: 1: who was asked to sign, 2: their address. */
			sprintf( __( 'Asked %1$s (%2$s) to sign', 'cliezoo' ), (string) $signer['name'], (string) $signer['email'] ),
			$actor,
			array( 'signer' => (string) $signer['uid'] )
		);
	}

	/**
	 * The fingerprint of what is being signed.
	 *
	 * Taken from the frozen copy rather than from the record, because the
	 * frozen copy is what the signer read. A document whose words changed
	 * afterwards produces a different fingerprint, which is how anybody can
	 * tell that it changed.
	 *
	 * @param array<string, mixed> $row The document.
	 * @return string
	 */
	public function fingerprint( array $row ): string {
		$snapshot = $row['snapshot'] ?? '';
		if ( is_array( $snapshot ) ) {
			$snapshot = (string) wp_json_encode( $snapshot );
		}
		return hash( 'sha256', (string) $snapshot );
	}

	/**
	 * Refuses a document that was called off.
	 *
	 * Voiding looks at the document; a signer's link looks at the signer.
	 * Without this, a link sent before a contract was voided still signed it,
	 * and the last signature marked the voided contract accepted.
	 *
	 * @param array<string, mixed> $row The document.
	 * @return void
	 * @throws ActionError When it has been voided.
	 */
	private static function must_not_be_called_off( array $row ): void {
		if ( 'void' === (string) ( $row['status'] ?? '' ) ) {
			throw ActionError::conflict(
				__( 'This was called off by the sender, so it can no longer be signed. Ask them for a new one.', 'cliezoo' )
			);
		}
	}

	/**
	 * Emails a signer a code to sign with, where their document asks for one.
	 *
	 * @param array<string, mixed> $signer The signer row.
	 * @return array{sent_to: string} Where it went, partly hidden.
	 * @throws ActionError When no code is wanted, or one was sent a moment ago.
	 */
	public function send_code( array $signer ): array {
		$row = (array) $this->plugin->service( 'documents' )->repository()->find( (int) $signer['document_id'] );
		if ( empty( $row['verify_signers'] ) ) {
			throw ActionError::validation( __( 'This one is signed without a code.', 'cliezoo' ) );
		}
		if ( 'pending' !== (string) $signer['status'] ) {
			throw ActionError::conflict( __( 'This has been answered already.', 'cliezoo' ) );
		}
		self::must_not_be_called_off( $row );
		// One a minute: a page that can mail somebody on every press is a
		// page that can fill their inbox.
		$last = empty( $signer['code_sent_at'] ) ? false : strtotime( (string) $signer['code_sent_at'] . ' UTC' );
		if ( $last && time() - $last < MINUTE_IN_SECONDS ) {
			throw ActionError::rate_limited( __( 'A code went a moment ago. Give it a minute to arrive.', 'cliezoo' ), MINUTE_IN_SECONDS );
		}
		$code = str_pad( (string) random_int( 0, 999999 ), 6, '0', STR_PAD_LEFT );
		$this->plugin->service( 'document_signers' )->repository()->update(
			(int) $signer['id'],
			array(
				'code_hash'    => self::code_hash( (int) $signer['id'], $code ),
				'code_sent_at' => gmdate( 'Y-m-d H:i:s' ),
				'code_tries'   => 0,
			)
		);
		/**
		 * Sends a signer's code some other way than by email.
		 *
		 * @param array|null $sent   Null to email it; or where it went:
		 *                           `to` for the trail, `shown` (partly
		 *                           hidden) for the signer.
		 * @param string     $code   The code.
		 * @param array      $signer The signer.
		 * @param array      $row    The document.
		 */
		$sent = apply_filters( 'cliezoo_sign_code_send', null, $code, $signer, $row );
		if ( ! is_array( $sent ) ) {
			$this->plugin->get( Mailer::class )->send_template(
				'document_sign_code',
				(string) $signer['email'],
				array(
					'recipient_name' => (string) $signer['name'],
					'name'           => (string) $row['name'],
					'code'           => $code,
				),
				array(
					'object_type' => 'documents',
					'object_id'   => (int) $row['id'],
					'category'    => 'document',
					'locale'      => (string) ( $row['language'] ?? '' ),
				)
			);
			$email = (string) $signer['email'];
			$at    = strpos( $email, '@' );
			$sent  = array(
				'to'    => $email,
				'shown' => false === $at ? '' : substr( $email, 0, 1 ) . '…' . substr( $email, $at ),
			);
		}
		$this->plugin->get( DocumentTrail::class )->add(
			$row,
			'code_sent',
			/* translators: %s: who a code was sent to. */
			sprintf( __( 'A code to sign with was sent to %s', 'cliezoo' ), (string) ( $sent['to'] ?? '' ) ),
			null,
			array( 'signer' => (string) $signer['uid'] )
		);
		return array( 'sent_to' => (string) ( $sent['shown'] ?? '' ) );
	}

	/**
	 * Holds a signature to the code its signer was sent.
	 *
	 * @param array<string, mixed> $signer The signer row.
	 * @param string               $code   What they typed.
	 * @return void
	 * @throws ActionError When there is no code, it has run out, or it is wrong.
	 */
	private function check_code( array $signer, string $code ): void {
		$sent = empty( $signer['code_sent_at'] ) ? false : strtotime( (string) $signer['code_sent_at'] . ' UTC' );
		if ( empty( $signer['code_hash'] ) || ! $sent ) {
			throw ActionError::validation( __( 'Ask for your code first.', 'cliezoo' ) );
		}
		if ( time() - $sent > 10 * MINUTE_IN_SECONDS || (int) ( $signer['code_tries'] ?? 0 ) >= 5 ) {
			throw ActionError::validation( __( 'That code has run out. Ask for a new one.', 'cliezoo' ) );
		}
		$given = preg_replace( '/\D/', '', $code ) ?? '';
		if ( ! hash_equals( (string) $signer['code_hash'], self::code_hash( (int) $signer['id'], $given ) ) ) {
			$this->plugin->service( 'document_signers' )->repository()->update(
				(int) $signer['id'],
				array( 'code_tries' => (int) ( $signer['code_tries'] ?? 0 ) + 1 )
			);
			throw ActionError::validation( __( 'That is not the code that was sent.', 'cliezoo' ) );
		}
		// Used once.
		$this->plugin->service( 'document_signers' )->repository()->update( (int) $signer['id'], array( 'code_hash' => null ) );
	}

	/**
	 * Where a signer's code goes: their email, or (where an add-on sends it
	 * another way) their phone.
	 *
	 * @param array<string, mixed> $signer The signer row.
	 * @param array<string, mixed> $row    The document.
	 * @return string email or phone.
	 */
	public static function code_to( array $signer, array $row ): string {
		/**
		 * Where a signer's code goes.
		 *
		 * @param string $to     email or phone.
		 * @param array  $signer The signer.
		 * @param array  $row    The document.
		 */
		return 'phone' === apply_filters( 'cliezoo_sign_code_to', 'email', $signer, $row ) ? 'phone' : 'email';
	}

	/**
	 * A code as it is kept: tied to the signer, so one signer's code is no
	 * use on another's link.
	 *
	 * @param int    $id   The signer.
	 * @param string $code The code.
	 * @return string
	 */
	private static function code_hash( int $id, string $code ): string {
		return hash_hmac( 'sha256', $id . '|' . $code, wp_salt( 'auth' ) );
	}

	/**
	 * Records a signature against the document the signer's link points at.
	 *
	 * @param array<string, mixed> $signer The signer row.
	 * @param array<string, mixed> $in     way, name, data, link.
	 * @return array<string, mixed> What was recorded.
	 * @throws ActionError When it cannot be signed.
	 */
	public function sign( array $signer, array $in ): array {
		$documents = $this->plugin->service( 'documents' );
		$row       = (array) $documents->repository()->find( (int) $signer['document_id'] );
		if ( ! $row || ! empty( $row['deleted_at'] ) ) {
			throw ActionError::not_found();
		}
		if ( 'signed' === (string) $signer['status'] ) {
			throw ActionError::conflict(
				__( 'You have already signed this. A second signature would not mean anything more.', 'cliezoo' )
			);
		}
		if ( 'declined' === (string) $signer['status'] ) {
			throw ActionError::conflict( __( 'This was declined.', 'cliezoo' ) );
		}
		self::must_not_be_called_off( $row );
		// Declined is an answer: a signature arriving after it turned the
		// document to accepted, the "no" written over.
		if ( 'declined' === (string) ( $row['status'] ?? '' ) ) {
			throw ActionError::conflict( __( 'This was declined, so it can no longer be signed. Ask the sender for a new one.', 'cliezoo' ) );
		}
		if ( Documents::has_lapsed( $row ) ) {
			throw ActionError::conflict(
				__( 'This closed on its date. Ask the sender for a new one.', 'cliezoo' )
			);
		}
		// A signature is on words that were sent; a document taken back to
		// be changed is signed once it is sent again.
		if ( empty( $row['sent_at'] ) ) {
			throw ActionError::conflict(
				__( 'This is being changed by the sender. You will be sent the new version to sign.', 'cliezoo' )
			);
		}
		/**
		 * A signer is about to sign: an add-on may refuse by throwing an
		 * ActionError (a signer whose turn has not come, say).
		 *
		 * @param array $row    The document.
		 * @param array $signer The signer.
		 */
		do_action( 'cliezoo_signing', $row, $signer );

		$way = (string) ( $in['way'] ?? 'typed' );
		if ( ! in_array( $way, self::WAYS, true ) ) {
			throw ActionError::validation( __( 'A signature is drawn, typed or uploaded.', 'cliezoo' ) );
		}
		$name = trim( (string) ( $in['name'] ?? '' ) );
		if ( '' === $name ) {
			throw ActionError::validation(
				__( 'Please give the name you are signing with.', 'cliezoo' )
			);
		}

		// The picture: checked to be one, and never rendered as markup. A
		// signature is data, and treating somebody's drawing as HTML is how a
		// signing page becomes an attack.
		$drawing = $this->mark( $way, (string) ( $in['data'] ?? '' ) );

		// Where the document asks for it: the code only their inbox was sent,
		// so the signature says who as well as which link.
		$verified = '';
		if ( ! empty( $row['verify_signers'] ) && empty( $in['by'] ) ) {
			$this->check_code( $signer, (string) ( $in['code'] ?? '' ) );
			$verified = 'phone' === self::code_to( $signer, $row ) ? 'text message code' : 'email code';
		}

		// What they write beside the signature, where a signature block on
		// their side asks for it.
		$asked = array();
		foreach ( Documents::frozen_blocks( $row, array() ) as $block ) {
			if ( is_array( $block ) && 'signature' === ( $block['type'] ?? '' ) && in_array( (string) ( $block['role'] ?? '' ), array( '', (string) $signer['role'] ), true ) ) {
				$asked = array_merge( $asked, (array) ( $block['ask'] ?? array() ) );
			}
		}
		$beside = array();
		foreach ( array_unique( $asked ) as $part ) {
			$said = mb_substr( trim( wp_strip_all_tags( (string) ( $in[ $part ] ?? '' ) ) ), 0, 190 );
			if ( '' === $said ) {
				throw ActionError::validation( 'title' === $part ? __( 'Please give your title, as it should appear beside your signature.', 'cliezoo' ) : __( 'Please give the company you are signing for.', 'cliezoo' ) );
			}
			$beside[ $part ] = $said;
		}

		// The fields on their side, filled in the same act as signing.
		$before = DocumentFields::filled_of( $row );
		$filled = DocumentFields::take(
			Documents::frozen_blocks( $row, array() ),
			$before,
			is_array( $in['fields'] ?? null ) ? $in['fields'] : array(),
			(string) $signer['role'],
			$name
		);

		$now      = gmdate( 'Y-m-d H:i:s' );
		$evidence = array(
			'at'          => gmdate( 'c' ),
			'ip'          => Request::ip(),
			'agent'       => Request::user_agent(),
			'link'        => (string) ( $in['link'] ?? '' ),
			'to'          => (string) $signer['email'],
			// Signed in the app, by a member signed in as themselves, rather
			// than from a link: who, as well as where.
			'by'          => (string) ( $in['by'] ?? '' ),
			// What was signed. The argument this is all for.
			'fingerprint' => $this->fingerprint( $row ),
			// How the signer showed they were the one it was sent to.
			'identity'    => $verified,
			// What they wrote beside it, and into the fields on their side.
			'beside'      => $beside,
			'fields'      => array_map( static fn( array $one ) => $one['value'], array_diff_key( $filled, $before ) ),
		);
		if ( $filled !== $before ) {
			$documents->repository()->update( (int) $row['id'], array( 'filled' => (string) wp_json_encode( $filled ) ) );
		}

		$this->plugin->service( 'document_signers' )->repository()->update(
			(int) $signer['id'],
			array(
				'status'         => 'signed',
				'signed_at'      => $now,
				'signed_name'    => mb_substr( $name, 0, 190 ),
				'signature_way'  => $way,
				'signature_data' => $drawing,
				'evidence'       => (string) wp_json_encode( $evidence ),
			)
		);

		// Everybody who had to sign has: the document is signed, and the day
		// it was signed is the day the last of them did.
		$left = 0;
		foreach ( $this->signers_of( (int) $row['id'] ) as $one ) {
			if ( 'signed' !== (string) $one['status'] ) {
				++$left;
			}
		}
		if ( 0 === $left ) {
			$documents->repository()->update(
				(int) $row['id'],
				array(
					'status'      => 'accepted',
					'accepted_at' => empty( $row['accepted_at'] ) ? $now : $row['accepted_at'],
					'signed_at'   => $now,
				)
			);
			/**
			 * Everybody who had to sign a document has signed it.
			 *
			 * @param array $row The document row as it was.
			 */
			do_action( 'cliezoo_document_signed', $row );
			// Signed by everybody is agreed: a deposit asked for upfront is
			// billed now, as accepting on the page bills it. Signing went
			// straight to accepted and the deposit was never raised.
			if ( 'accepted' !== (string) ( $row['status'] ?? '' ) ) {
				$this->plugin->get( DocumentTurns::class )->deposit_upfront( (array) $documents->repository()->find( (int) $row['id'] ) );
			}
		}

		$trail = $this->plugin->get( DocumentTrail::class );
		$trail->add(
			$row,
			'signed',
			/* translators: 1: who signed, 2: the address it was sent to. */
			sprintf( __( 'Signed by %1$s (%2$s)', 'cliezoo' ), $name, (string) $signer['email'] ),
			null,
			array(
				'signer'      => (string) $signer['uid'],
				'fingerprint' => (string) $evidence['fingerprint'],
			)
		);
		if ( 0 === $left ) {
			$trail->add( $row, 'completed', __( 'Signed by everybody, and so agreed', 'cliezoo' ) );
		} else {
			/**
			 * One signer signed and others have still to: the next may be
			 * asked now, where an add-on keeps an order.
			 *
			 * @param array $row    The document.
			 * @param array $signer The signer who signed.
			 */
			do_action( 'cliezoo_document_signer_signed', $row, $signer );
		}

		return array(
			'signed'    => true,
			'everybody' => 0 === $left,
			'left'      => $left,
		);
	}

	/**
	 * The user meta a member's saved signature is kept in.
	 */
	private const SAVED = 'cliezoo_signature';

	/**
	 * A member's own saved signature, as they may see it.
	 *
	 * @param Actor $actor Who is asking — only ever about themselves.
	 * @return array{saved: bool, name: string, way: string, mark: string}
	 */
	public function saved( Actor $actor ): array {
		$kept = $actor->user_id > 0 ? get_user_meta( $actor->user_id, self::SAVED, true ) : null;
		$kept = is_array( $kept ) ? $kept : array();
		return array(
			'saved' => '' !== (string) ( $kept['name'] ?? '' ),
			'name'  => (string) ( $kept['name'] ?? '' ),
			'way'   => (string) ( $kept['way'] ?? 'typed' ),
			'mark'  => (string) ( $kept['mark'] ?? '' ),
		);
	}

	/**
	 * Keeps a member's signature for them, checked exactly as one given on a
	 * signing page is.
	 *
	 * @param Actor                $actor Who is saving their own.
	 * @param array<string, mixed> $in    name, way, data.
	 * @return array<string, mixed> What is now saved.
	 * @throws ActionError When the name is missing or the mark is not an image this keeps.
	 */
	public function save_mine( Actor $actor, array $in ): array {
		$way = (string) ( $in['way'] ?? 'typed' );
		if ( ! in_array( $way, self::WAYS, true ) ) {
			throw ActionError::validation( __( 'A signature is drawn, typed or uploaded.', 'cliezoo' ) );
		}
		$name = trim( wp_strip_all_tags( (string) ( $in['name'] ?? '' ) ) );
		if ( '' === $name ) {
			throw ActionError::validation( __( 'Please give the name you sign with.', 'cliezoo' ) );
		}
		update_user_meta(
			$actor->user_id,
			self::SAVED,
			array(
				'name' => mb_substr( $name, 0, 190 ),
				'way'  => $way,
				'mark' => $this->mark( $way, (string) ( $in['data'] ?? '' ) ),
			)
		);
		return $this->saved( $actor );
	}

	/**
	 * Forgets a member's saved signature.
	 *
	 * @param Actor $actor Who is forgetting their own.
	 * @return array<string, mixed>
	 */
	public function forget_mine( Actor $actor ): array {
		delete_user_meta( $actor->user_id, self::SAVED );
		return $this->saved( $actor );
	}

	/**
	 * Signs, as the studio, with the signature the member saved.
	 *
	 * Only their own place on a document — a signer on the studio's side
	 * at the member's own address — and only once the document has been
	 * sent, because what is signed is fingerprinted, and before it is sent
	 * the words can still change under the signature. The evidence says it
	 * was signed in the app and by whom, in place of the link a client's
	 * signature records.
	 *
	 * @param Actor                $actor Who is signing.
	 * @param string               $uid   The signer row.
	 * @param array<string, mixed> $in    title, company and fields, where the document asks for them.
	 * @return array<string, mixed> What was recorded.
	 * @throws ActionError When this is not theirs to sign, or nothing is saved.
	 */
	public function sign_as_me( Actor $actor, string $uid, array $in = array() ): array {
		$signers = $this->plugin->service( 'document_signers' );
		$signer  = (array) $signers->load( $actor, $uid );
		$user    = get_userdata( $actor->user_id );
		$mine    = $user && 'us' === (string) $signer['role']
			&& 0 === strcasecmp( (string) $signer['email'], (string) $user->user_email );
		if ( ! $mine ) {
			throw new ActionError( 'cliezoo_forbidden', __( 'This is somebody else’s signature to give.', 'cliezoo' ), 403 );
		}
		$row = (array) $this->plugin->service( 'documents' )->repository()->find( (int) $signer['document_id'] );
		if ( empty( $row['sent_at'] ) ) {
			throw ActionError::validation(
				__( 'Send it first. A signature is on the words that were sent, and until then they can still change.', 'cliezoo' )
			);
		}
		$saved = $this->saved( $actor );
		if ( ! $saved['saved'] ) {
			throw ActionError::validation(
				__( 'There is no signature saved for you yet. Save one on your account page.', 'cliezoo' )
			);
		}
		$member = $actor->member_id > 0 ? $this->plugin->service( 'members' )->repository()->find( $actor->member_id ) : null;
		return $this->sign(
			$signer,
			array(
				'way'  => $saved['way'],
				'name' => $saved['name'],
				'data' => $saved['mark'],
				'link' => 'app',
				'by'   => is_array( $member ) ? (string) $member['uid'] : '',
			) + array_intersect_key( $in, array_flip( array( 'title', 'company', 'fields' ) ) )
		);
	}

	/**
	 * A mark as it may be kept, or a refusal saying why.
	 *
	 * A typed signature has no picture at all, and one sent with it is thrown
	 * away rather than stored: otherwise "typed" would be a way of attaching
	 * any image to a signature while the record said somebody had typed their
	 * name. The other two are images and are checked as images — the declared
	 * type, the base64, the bytes, and what `getimagesizefromstring()` makes of
	 * them, which is the only one of those a caller cannot simply assert. What
	 * is stored is built again from the decoded bytes, so whatever surrounded
	 * the base64 does not survive.
	 *
	 * @param string $way   drawn|typed|uploaded.
	 * @param string $given The data URL the signer's page sent.
	 * @return string '' for a typed signature, or a canonical data URL.
	 * @throws ActionError When it is not an image this will keep.
	 */
	private function mark( string $way, string $given ): string {
		if ( 'typed' === $way ) {
			return '';
		}
		$not = static fn(): ActionError => ActionError::validation(
			__( 'That signature could not be read. Draw it again, or upload a PNG or JPEG image of it.', 'cliezoo' )
		);
		if ( ! preg_match( '#^data:(image/png|image/jpeg);base64,([A-Za-z0-9+/=\s]+)$#', $given, $found ) ) {
			throw $not();
		}
		$bytes = base64_decode( preg_replace( '/\s+/', '', $found[2] ) ?? '', true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decoding a data URL to check it is an image.
		if ( ! is_string( $bytes ) || '' === $bytes ) {
			throw $not();
		}
		if ( strlen( $bytes ) > self::MARK_BYTES ) {
			throw ActionError::validation( __( 'That signature is too large. A drawing or a photograph of one under 150 KB is plenty.', 'cliezoo' ) );
		}
		$size = getimagesizefromstring( $bytes );
		if ( ! is_array( $size ) || self::MARKS[ $found[1] ] !== $size[2] ) {
			throw $not();
		}
		// A mark nobody can see is not a mark, and one the size of a wall is
		// somebody trying something else.
		if ( $size[0] < 8 || $size[1] < 8 || $size[0] > 4000 || $size[1] > 4000 ) {
			throw $not();
		}
		return 'data:' . $found[1] . ';base64,' . base64_encode( $bytes ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Rebuilding the data URL from the bytes that were checked.
	}

	/**
	 * The mark one signer made, for whoever may read the document.
	 *
	 * Its own read rather than part of the evidence, for two reasons. A data
	 * URL is tens of kilobytes and the evidence is read to be shown in a
	 * dialog. And the audit certificate is built from the evidence (decision
	 * S02), which must not reproduce a signature image as a signature — so the
	 * picture is somewhere the certificate does not look.
	 *
	 * @param Actor  $actor    Who is asking.
	 * @param string $uid      The document.
	 * @param string $signer   The signer.
	 * @return array<string, mixed>
	 * @throws ActionError When there is no such signer on that document.
	 */
	public function mark_of( Actor $actor, string $uid, string $signer ): array {
		$row = $this->plugin->service( 'documents' )->load( $actor, $uid, Policy::VIEW );
		$one = $this->plugin->service( 'document_signers' )->repository()->first( array( 'uid' => $signer ) );
		if ( ! is_array( $one ) || (int) $one['document_id'] !== (int) $row['id'] ) {
			throw ActionError::not_found();
		}
		// Somebody's signature being read is worth a line in the log, the same
		// way opening their link is.
		do_action(
			'cliezoo_audit',
			'signature_mark_read',
			array(
				'object_type' => 'documents',
				'object_id'   => (int) $row['id'],
				'signer'      => (string) $one['uid'],
			)
		);
		return array(
			'way'  => (string) ( $one['signature_way'] ?? '' ),
			'mark' => (string) ( $one['signature_data'] ?? '' ),
		);
	}

	/**
	 * Records that a signer will not sign.
	 *
	 * @param array<string, mixed> $signer The signer row.
	 * @param string               $why    What they said.
	 * @return array<string, mixed>
	 * @throws ActionError When they have already answered, or it was called off.
	 */
	public function refuse( array $signer, string $why ): array {
		// Somebody who has signed has answered: "will not sign" afterwards,
		// from the same link, unsaid the signature and declined the lot.
		if ( 'pending' !== (string) ( $signer['status'] ?? 'pending' ) ) {
			throw ActionError::conflict( __( 'You have already answered this.', 'cliezoo' ) );
		}
		self::must_not_be_called_off(
			(array) $this->plugin->service( 'documents' )->repository()->find( (int) $signer['document_id'] )
		);
		$this->plugin->service( 'document_signers' )->repository()->update(
			(int) $signer['id'],
			array(
				'status'      => 'declined',
				'declined_at' => gmdate( 'Y-m-d H:i:s' ),
				'said'        => mb_substr( trim( $why ), 0, 400 ),
			)
		);

		$documents = $this->plugin->service( 'documents' );
		$row       = (array) $documents->repository()->find( (int) $signer['document_id'] );
		if ( $row && ! in_array( (string) $row['status'], array( 'accepted', 'void' ), true ) ) {
			$documents->repository()->update(
				(int) $row['id'],
				array(
					'status'         => 'declined',
					'declined_at'    => gmdate( 'Y-m-d H:i:s' ),
					'decline_reason' => mb_substr( trim( $why ), 0, 400 ),
				)
			);
		}
		if ( $row ) {
			$this->plugin->get( DocumentTrail::class )->add(
				$row,
				'declined',
				/* translators: %s: who would not sign. */
				sprintf( __( '%s will not sign', 'cliezoo' ), (string) $signer['name'] ),
				null,
				array( 'signer' => (string) $signer['uid'] )
			);
		}

		return array( 'declined' => true );
	}

	/**
	 * The signers of a document, in the order they were added.
	 *
	 * @param int $document Document row id.
	 * @return array<int, array<string, mixed>>
	 */
	public function signers_of( int $document ): array {
		return $this->plugin->service( 'document_signers' )->repository()->where(
			array( 'document_id' => $document ),
			'position',
			50
		);
	}

	/**
	 * The signers as a screen shows them: never the drawing, never the address.
	 *
	 * A signature image is only for the document it belongs to, and an
	 * evidence record holds somebody's address — neither belongs in a list.
	 *
	 * @param int $document Document row id.
	 * @return array<int, array<string, mixed>>
	 */
	public function as_told( int $document ): array {
		$out = array();
		foreach ( $this->signers_of( $document ) as $one ) {
			$out[] = array(
				'uid'         => (string) $one['uid'],
				'name'        => (string) $one['name'],
				'role'        => (string) $one['role'],
				'status'      => (string) $one['status'],
				'asked_at'    => $one['asked_at'],
				'signed_at'   => $one['signed_at'],
				'signed_name' => (string) ( $one['signed_name'] ?? '' ),
				'said'        => (string) ( $one['said'] ?? '' ),
			);
		}
		return $out;
	}

	/**
	 * What a signature can be shown to prove, for the studio's own record.
	 *
	 * Everything the certificate prints is here, which is the part that
	 * matters: a certificate is only a way of reading the evidence.
	 *
	 * @param Actor  $actor Who is asking.
	 * @param string $uid   The document.
	 * @return array<string, mixed>
	 */
	public function evidence( Actor $actor, string $uid ): array {
		$row = $this->plugin->service( 'documents' )->load( $actor, $uid, Policy::VIEW );
		return $this->evidence_of( (array) $row );
	}

	/**
	 * The evidence of a document already in hand (whoever holds the row has
	 * been allowed to read it: evidence() for a person, the sealing job for
	 * the site itself).
	 *
	 * @param array<string, mixed> $row The document.
	 * @return array<string, mixed>
	 */
	public function evidence_of( array $row ): array {
		$out = array();
		foreach ( $this->signers_of( (int) $row['id'] ) as $one ) {
			$said = $one['evidence'] ?? null;
			if ( is_string( $said ) ) {
				$said = json_decode( $said, true );
			}
			$out[] = array(
				// So a screen can ask for this one's mark, which is a read of
				// its own — the certificate is built from this and must not
				// reproduce a signature image as a signature (decision S02).
				'uid'       => (string) $one['uid'],
				'name'      => (string) $one['name'],
				'role'      => (string) $one['role'],
				'status'    => (string) $one['status'],
				'signed_at' => $one['signed_at'],
				'as'        => (string) ( $one['signed_name'] ?? '' ),
				'way'       => (string) ( $one['signature_way'] ?? '' ),
				'evidence'  => is_array( $said ) ? $said : null,
			);
		}

		return array(
			'number'      => (string) ( $row['number'] ?? '' ),
			'name'        => (string) $row['name'],
			// What the document said when it was signed. Anybody can check
			// this against the frozen copy; a different answer means the words
			// changed afterwards.
			'fingerprint' => $this->fingerprint( (array) $row ),
			'signers'     => $out,
			// The certificate is made from exactly this, on request
			// (documents.certificate), once anybody has signed.
			'certificate' => (bool) array_filter( $out, static fn( array $one ): bool => 'signed' === $one['status'] ),
			// The sealed copy made when the last signer signed: the agreement
			// and this certificate in one file that shows any change.
			'signed_copy' => $this->signed_copy_uid( $row ),
			'about'       => __(
				'Everything on the certificate comes from here. When everybody has signed, a sealed copy is made: the document and its certificate in one PDF that shows any later change.',
				'cliezoo'
			),
		);
	}

	/**
	 * The stored sealed copy's file uid, or null.
	 *
	 * @param array<string, mixed> $row The document.
	 * @return string|null
	 */
	private function signed_copy_uid( array $row ): ?string {
		$id = (int) ( $row['signed_file_id'] ?? 0 );
		if ( $id <= 0 ) {
			return null;
		}
		$file = $this->plugin->service( 'files' )->repository()->find( $id );
		return is_array( $file ) ? (string) $file['uid'] : null;
	}
}
