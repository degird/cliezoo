<?php
/**
 * What somebody with no account sees at /cz/d/{token}.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Documents;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Plugin;
use Cliezoo\Core\Rest\RouteRegistry;
use Cliezoo\Platform\Records\PublicLinks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML (decision record 0002).

/**
 * The client's side of a document, reached with a link and no account.
 *
 * A client asked to make a password before they can read a quote is a client
 * who rings up instead — so these two routes take the link's token as the
 * credential. That is only safe because the token is the credential: it is
 * resolved through the link layer, which rate-limits by address, locks a link
 * after a wrong passcode and logs every open, and nothing here ever takes a
 * record's uid from the caller.
 *
 * What the client reads is the frozen copy. The record is the studio's
 * working document; the snapshot is what was sent, and those are the words
 * that were agreed.
 */
final class DocumentPage {

	/**
	 * The plugin.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * The link the current request came through, for the evidence.
	 *
	 * @var string
	 */
	private string $last_link = '';

	/**
	 * Holds the plugin it reads its services from.
	 *
	 * @param Plugin $plugin The plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * The two routes the public bundle calls.
	 *
	 * @param RouteRegistry $routes Routes.
	 * @return void
	 */
	public function routes( RouteRegistry $routes ): void {
		$json = function ( callable $work ): callable {
			return function ( \WP_REST_Request $request ) use ( $work ) {
				try {
					return new \WP_REST_Response( array( 'data' => $work( $request ) ), 200 );
				} catch ( ActionError $error ) {
					return $error->to_wp_error();
				}
			};
		};

		$routes->add(
			'/public/documents',
			array(
				'methods'             => 'POST',
				// The link token is the credential; resolve() rate-limits by
				// address and locks a link after a wrong passcode.
				'permission_callback' => '__return_true',
				'callback'            => $json(
					fn( \WP_REST_Request $request ): array => $this->open(
						(string) $request->get_param( 'token' ),
						(string) $request->get_param( 'passcode' )
					)
				),
			)
		);

		$routes->add(
			'/public/documents/pdf',
			array(
				'methods'             => 'POST',
				// The same credential as reading it: the link, rate-limited.
				'permission_callback' => '__return_true',
				'callback'            => $json(
					fn( \WP_REST_Request $request ): array => $this->pdf(
						(string) $request->get_param( 'token' ),
						(string) $request->get_param( 'passcode' ),
						(bool) $request->get_param( 'signing' )
					)
				),
			)
		);

		$routes->add(
			'/public/sign',
			array(
				'methods'             => 'POST',
				// One link per signer, and that link is the credential. A
				// shared link cannot tell who used it, and "somebody at the
				// client signed it" is not evidence of anything.
				'permission_callback' => '__return_true',
				'callback'            => $json(
					fn( \WP_REST_Request $request ): array => $this->to_sign(
						(string) $request->get_param( 'token' ),
						(string) $request->get_param( 'passcode' )
					)
				),
			)
		);

		$routes->add(
			'/public/sign/done',
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true', // Public page: the link's token is the credential, checked (and rate-limited) in the callback.
				'callback'            => $json(
					fn( \WP_REST_Request $request ): array => $this->signed(
						(string) $request->get_param( 'token' ),
						(string) $request->get_param( 'passcode' ),
						array(
							'way'     => (string) $request->get_param( 'way' ),
							'name'    => (string) $request->get_param( 'name' ),
							'data'    => (string) $request->get_param( 'data' ),
							'code'    => (string) $request->get_param( 'code' ),
							'title'   => (string) $request->get_param( 'title' ),
							'company' => (string) $request->get_param( 'company' ),
							'fields'  => is_array( $request->get_param( 'fields' ) ) ? $request->get_param( 'fields' ) : array(),
						)
					)
				),
			)
		);

		$routes->add(
			'/public/sign/code',
			array(
				'methods'             => 'POST',
				// The signer's own link is the credential, rate-limited by
				// resolve(); the code goes only to their own address.
				'permission_callback' => '__return_true',
				'callback'            => $json(
					fn( \WP_REST_Request $request ): array => $this->code(
						(string) $request->get_param( 'token' ),
						(string) $request->get_param( 'passcode' )
					)
				),
			)
		);

		$routes->add(
			'/public/sign/refuse',
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true', // Public page: the link's token is the credential, checked (and rate-limited) in the callback.
				'callback'            => $json(
					fn( \WP_REST_Request $request ): array => $this->refused(
						(string) $request->get_param( 'token' ),
						(string) $request->get_param( 'passcode' ),
						(string) $request->get_param( 'reason' )
					)
				),
			)
		);

		$routes->add(
			'/public/documents/questions',
			array(
				'methods'             => 'POST',
				// The same credential as reading it: the link, rate-limited,
				// and a limit of its own per link on top.
				'permission_callback' => '__return_true',
				'callback'            => $json(
					fn( \WP_REST_Request $request ): array => $this->ask(
						(string) $request->get_param( 'token' ),
						(string) $request->get_param( 'passcode' ),
						(bool) $request->get_param( 'signing' ),
						(string) $request->get_param( 'question' )
					)
				),
			)
		);

		$routes->add(
			'/public/documents/answer',
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true', // Public page: the link's token is the credential, checked (and rate-limited) in the callback.
				'callback'            => $json(
					fn( \WP_REST_Request $request ): array => $this->answer(
						(string) $request->get_param( 'token' ),
						(string) $request->get_param( 'passcode' ),
						(string) $request->get_param( 'said' ),
						array(
							'name'       => (string) $request->get_param( 'name' ),
							'email'      => (string) $request->get_param( 'email' ),
							'reason'     => (string) $request->get_param( 'reason' ),
							// Which options and extras they took.
							'choices'    => is_array( $request->get_param( 'choices' ) ) ? $request->get_param( 'choices' ) : array(),
							// Quantities they changed, where an add-on lets them.
							'quantities' => is_array( $request->get_param( 'quantities' ) ) ? $request->get_param( 'quantities' ) : array(),
							// What they wrote into the fields.
							'fields'     => is_array( $request->get_param( 'fields' ) ) ? $request->get_param( 'fields' ) : array(),
						)
					)
				),
			)
		);
	}

	/**
	 * The document as a PDF, for whoever holds its link — the same words
	 * the page shows, and nothing the page does not.
	 *
	 * @param string $token    The link's token.
	 * @param string $passcode Its passcode, where it has one.
	 * @param bool   $signing  Whether the token is a signer's own link.
	 * @return array<string, mixed>
	 * @throws ActionError When the link points nowhere.
	 */
	public function pdf( string $token, string $passcode = '', bool $signing = false ): array {
		if ( $signing ) {
			$signer = $this->signer_by_token( $token, $passcode );
			$row    = $signer ? $this->plugin->service( 'documents' )->repository()->find( (int) $signer['document_id'] ) : null;
			if ( $signer && ! is_array( $row ) ) {
				throw ActionError::not_found();
			}
		} else {
			$row = $this->by_token( $token, $passcode );
		}
		if ( ! $row ) {
			return array( 'needs_passcode' => true );
		}
		$exports = $this->plugin->get( \Cliezoo\Infrastructure\Pdf\PdfExports::class );
		return \Cliezoo\Infrastructure\Pdf\Pdf::file( $exports->document_bytes( $row, $this->last_link ), $exports->name( $row ) );
	}

	/**
	 * The document as it was sent, and the fact that somebody read it.
	 *
	 * @param string $token    The link's token.
	 * @param string $passcode Its passcode, where it has one.
	 * @return array<string, mixed>
	 */
	public function open( string $token, string $passcode = '' ): array {
		$row = $this->by_token( $token, $passcode );
		if ( ! $row ) {
			return array( 'needs_passcode' => true );
		}
		$this->plugin->get( Documents::class )->was_read( $row, '', (string) $this->last_link );
		$fresh = (array) $this->plugin->service( 'documents' )->repository()->find( (int) $row['id'] );
		return self::page(
			$this->plugin->get( DocumentSending::class )->as_read( $fresh, $this->last_link )
			+ array( 'questions' => $this->plugin->get( DocumentQuestions::class )->thread( $fresh ) ),
			$fresh,
			null
		);
	}

	/**
	 * What a document's public page is sent, as an add-on adds to it.
	 *
	 * @param array<string, mixed>      $page   What the page is sent.
	 * @param array<string, mixed>      $row    The document.
	 * @param array<string, mixed>|null $signer The signer whose link it is, if it is one.
	 * @return array<string, mixed>
	 */
	private static function page( array $page, array $row, ?array $signer ): array {
		/**
		 * What a document's public page is sent.
		 *
		 * @param array      $page   What the page is sent.
		 * @param array      $row    The document.
		 * @param array|null $signer The signer whose link it is, if it is one.
		 */
		return (array) apply_filters( 'cliezoo_document_page', $page, $row, $signer );
	}

	/**
	 * A question from whoever holds the link: a signer by their own link, or
	 * the client the document was sent to.
	 *
	 * @param string $token    The link's token.
	 * @param string $passcode Its passcode, where it has one.
	 * @param bool   $signing  Whether the token is a signer's own link.
	 * @param string $question What they asked.
	 * @return array<string, mixed> The conversation, with it.
	 * @throws ActionError When the link needs its passcode or points nowhere.
	 */
	public function ask( string $token, string $passcode, bool $signing, string $question ): array {
		$who = array();
		if ( $signing ) {
			$signer = $this->signer_by_token( $token, $passcode );
			$row    = $signer ? $this->plugin->service( 'documents' )->repository()->find( (int) $signer['document_id'] ) : null;
			$who    = $signer ? array(
				'name'  => (string) $signer['name'],
				'email' => (string) $signer['email'],
			) : array();
		} else {
			$row     = $this->by_token( $token, $passcode );
			$contact = $row && (int) ( $row['contact_id'] ?? 0 ) > 0
				? $this->plugin->service( 'contacts' )->repository()->find( (int) $row['contact_id'] )
				: null;
			$who     = is_array( $contact ) ? array(
				'name'  => (string) $contact['name'],
				'email' => (string) $contact['email'],
			) : array();
		}
		if ( ! is_array( $row ) ) {
			throw ActionError::validation( __( 'That link needs its passcode.', 'cliezoo' ) );
		}
		return array( 'questions' => $this->plugin->get( DocumentQuestions::class )->ask( $row, $who, $question, (string) $this->last_link ) );
	}

	/**
	 * Records the client's answer.
	 *
	 * @param string               $token    The link's token.
	 * @param string               $passcode Its passcode, where it has one.
	 * @param string               $said     accepted or declined.
	 * @param array<string, mixed> $by       name, email, reason.
	 * @return array<string, mixed>
	 * @throws ActionError When the link needs its passcode.
	 */
	public function answer( string $token, string $passcode, string $said, array $by ): array {
		$row = $this->by_token( $token, $passcode );
		if ( ! $row ) {
			throw ActionError::validation( __( 'That link needs its passcode.', 'cliezoo' ) );
		}
		$fresh = $this->plugin->get( Documents::class )->was_answered( $row, $said, $by );
		$out   = $this->plugin->get( DocumentSending::class )->as_read( $fresh, $this->last_link );
		// Accepted with the deposit asked for upfront: where to pay it, now.
		$pay = 'accepted' === $said ? $this->plugin->get( DocumentTurns::class )->deposit_upfront( $fresh ) : '';
		if ( '' !== $pay ) {
			$out['pay_url'] = $pay;
		}
		return $out;
	}

	/**
	 * What a signer sees: the document they are being asked to sign.
	 *
	 * @param string $token    The signer's own token.
	 * @param string $passcode Its passcode, where it has one.
	 * @return array<string, mixed>
	 * @throws ActionError When the link is not a signer's, or points at nothing.
	 */
	public function to_sign( string $token, string $passcode = '' ): array {
		$signer = $this->signer_by_token( $token, $passcode );
		if ( ! $signer ) {
			return array( 'needs_passcode' => true );
		}
		$row = (array) $this->plugin->service( 'documents' )->repository()->find(
			(int) $signer['document_id']
		);
		if ( ! $row ) {
			throw ActionError::not_found();
		}

		$this->plugin->get( Documents::class )->was_read( $row, (string) $signer['name'], (string) $this->last_link );
		$fresh = (array) $this->plugin->service( 'documents' )->repository()->find( (int) $row['id'] );

		return self::page(
			$this->plugin->get( DocumentSending::class )->as_read( $fresh, $this->last_link ) + array(
				'questions' => $this->plugin->get( DocumentQuestions::class )->thread( $fresh ),
				'signing'   => array(
					'name'        => (string) $signer['name'],
					'role'        => (string) $signer['role'],
					'status'      => (string) $signer['status'],
					'others'      => $this->plugin->get( Signatures::class )->as_told( (int) $row['id'] ),
					// Whether they confirm who they are with an emailed code.
					'verify'      => ! empty( $row['verify_signers'] ),
					// Where the code goes: their email, or their phone.
						'code_to' => Signatures::code_to( $signer, $row ),
				),
			),
			$fresh,
			$signer
		);
	}

	/**
	 * Emails a signer their code.
	 *
	 * @param string $token    The signer's own token.
	 * @param string $passcode Its passcode, where it has one.
	 * @return array<string, mixed>
	 * @throws ActionError When the link needs its passcode.
	 */
	public function code( string $token, string $passcode ): array {
		$signer = $this->signer_by_token( $token, $passcode );
		if ( ! $signer ) {
			throw ActionError::validation( __( 'That link needs its passcode.', 'cliezoo' ) );
		}
		return $this->plugin->get( Signatures::class )->send_code( $signer );
	}

	/**
	 * Records a signature.
	 *
	 * @param string               $token    The signer's own token.
	 * @param string               $passcode Its passcode.
	 * @param array<string, mixed> $in       way, name, data.
	 * @return array<string, mixed>
	 * @throws ActionError When the link needs its passcode.
	 */
	public function signed( string $token, string $passcode, array $in ): array {
		$signer = $this->signer_by_token( $token, $passcode );
		if ( ! $signer ) {
			throw ActionError::validation( __( 'That link needs its passcode.', 'cliezoo' ) );
		}
		return $this->plugin->get( Signatures::class )->sign(
			$signer,
			$in + array( 'link' => $this->last_link )
		);
	}

	/**
	 * Records that a signer will not sign.
	 *
	 * @param string $token    The signer's own token.
	 * @param string $passcode Its passcode.
	 * @param string $reason   What they said.
	 * @return array<string, mixed>
	 * @throws ActionError When the link needs its passcode.
	 */
	public function refused( string $token, string $passcode, string $reason ): array {
		$signer = $this->signer_by_token( $token, $passcode );
		if ( ! $signer ) {
			throw ActionError::validation( __( 'That link needs its passcode.', 'cliezoo' ) );
		}
		return $this->plugin->get( Signatures::class )->refuse( $signer, $reason );
	}

	/**
	 * The language a public page opens in: the document's own, when it has
	 * one this site can speak.
	 *
	 * A document was given a language and its emails went out in it, and then
	 * the page the email led to said "Accept" and "Sign" in the site's.
	 *
	 * @param string $path The path under the public base.
	 * @return string A locale, or '' for the site's.
	 */
	public function language_for( string $path ): string {
		if ( ! preg_match( '#^(d|sign)/([A-Za-z0-9_\-]{20,100})$#', $path, $m ) ) {
			return '';
		}
		$links = $this->plugin->get( PublicLinks::class );
		if ( 'd' === $m[1] ) {
			$link = $links->peek( $m[2], 'document' );
			$id   = $link && 'documents' === $link['object_type'] ? $link['object_id'] : 0;
		} else {
			$link   = $links->peek( $m[2], 'sign' );
			$signer = $link && 'document_signers' === $link['object_type']
				? $this->plugin->service( 'document_signers' )->repository()->find( $link['object_id'] )
				: null;
			$id     = is_array( $signer ) ? (int) $signer['document_id'] : 0;
		}
		$row = $id ? $this->plugin->service( 'documents' )->repository()->find( $id ) : null;
		if ( ! is_array( $row ) || ! empty( $row['deleted_at'] ) ) {
			return '';
		}
		$language = (string) ( $row['language'] ?? '' );
		return in_array( $language, array_merge( array( 'en_US' ), get_available_languages() ), true ) ? $language : '';
	}

	/**
	 * The signer a token points at, or null when the link wants a passcode.
	 *
	 * @param string $token    The token.
	 * @param string $passcode The passcode.
	 * @return array<string, mixed>|null
	 * @throws ActionError When the link is not a signer's.
	 */
	private function signer_by_token( string $token, string $passcode ): ?array {
		$said = $this->plugin->get( PublicLinks::class )->resolve( $token, $passcode, 'sign' );
		if ( ! empty( $said['needs_passcode'] ) ) {
			return null;
		}
		if ( 'document_signers' !== (string) ( $said['object_type'] ?? '' ) ) {
			throw ActionError::not_found();
		}
		$row = $this->plugin->service( 'document_signers' )->repository()->find(
			(int) $said['object_id']
		);
		if ( ! is_array( $row ) ) {
			throw ActionError::not_found();
		}
		// A document in the bin is not one to read or sign any more.
		$document = $this->plugin->service( 'documents' )->repository()->find( (int) ( $row['document_id'] ?? 0 ) );
		if ( ! is_array( $document ) || ! empty( $document['deleted_at'] ) ) {
			throw ActionError::not_found();
		}
		// Kept for the evidence: which link was used is part of what a
		// signature has to be able to prove.
		$this->last_link = (string) ( $said['link'] ?? '' );
		return (array) $row;
	}

	/**
	 * The document a token points at, or null when the link wants a passcode.
	 *
	 * @param string $token    The token.
	 * @param string $passcode The passcode.
	 * @return array<string, mixed>|null
	 * @throws ActionError When the link is not a document's, or points at nothing.
	 */
	private function by_token( string $token, string $passcode ): ?array {
		$said = $this->plugin->get( PublicLinks::class )->resolve( $token, $passcode, 'document' );
		if ( ! empty( $said['needs_passcode'] ) ) {
			return null;
		}
		if ( 'documents' !== (string) ( $said['object_type'] ?? '' ) ) {
			throw ActionError::not_found();
		}
		$row = $this->plugin->service( 'documents' )->repository()->find( (int) $said['object_id'] );
		if ( ! is_array( $row ) || ! empty( $row['deleted_at'] ) ) {
			throw ActionError::not_found();
		}
		// Which link this is being read from: the file behind an agreement
		// signed elsewhere is served against it, so revoking the link stops
		// the file too.
		$this->last_link = (string) ( $said['link'] ?? '' );
		return (array) $row;
	}
}
