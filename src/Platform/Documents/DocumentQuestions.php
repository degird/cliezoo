<?php
/**
 * Questions a client asks on a document, and the studio's answers.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Documents;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Plugin;
use Cliezoo\Core\RateLimiter;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Permissions\Policy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML.

/**
 * A question is a comment on the document, never internal, with who asked
 * kept on it (the reader may have no account: a link is enough to ask).
 * The studio answers on its screen, and both show on the client's page in
 * the order they were said. Internal notes are another thing entirely and
 * never reach this list.
 */
final class DocumentQuestions {

	/** Questions one link may ask in an hour. */
	public const PER_HOUR = 10;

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
	 * The conversation on a document, as the client sees it.
	 *
	 * @param array<string, mixed> $row The document.
	 * @return array<int, array{at: string, from: string, name: string, text: string}>
	 */
	public function thread( array $row ): array {
		$rows = $this->plugin->service( 'comments' )->repository()->where(
			array(
				'object_type' => 'documents',
				'object_id'   => (int) $row['id'],
				'internal'    => 0,
			),
			'created_at',
			200
		);
		$out  = array();
		foreach ( $rows as $one ) {
			$anchor = json_decode( (string) ( $one['anchor'] ?? '' ), true );
			$asked  = is_array( $anchor ) && 'client' === ( $anchor['from'] ?? '' );
			$out[]  = array(
				'at'   => (string) $one['created_at'],
				'from' => $asked ? 'client' : 'studio',
				'name' => $asked
					? (string) ( $anchor['name'] ?? '' )
					: (string) $this->plugin->settings()->get( 'workspace', 'name', '' ),
				'text' => trim( html_entity_decode( wp_strip_all_tags( str_replace( array( '</p>', '<br>', '<br />' ), "\n", (string) $one['body'] ) ), ENT_QUOTES ) ),
			);
		}
		return $out;
	}

	/**
	 * A question from whoever holds the link.
	 *
	 * @param array<string, mixed> $row  The document.
	 * @param array<string, mixed> $who  name, email — the signer, or the document's contact.
	 * @param string               $text What they asked.
	 * @param string               $link The link it came through, for the limit.
	 * @return array<int, array<string, mixed>> The conversation, with it.
	 * @throws ActionError When it is empty, too long, or one too many.
	 */
	public function ask( array $row, array $who, string $text, string $link ): array {
		$text = trim( wp_strip_all_tags( $text ) );
		if ( mb_strlen( $text ) < 2 ) {
			throw ActionError::validation( __( 'Write your question first.', 'cliezoo' ) );
		}
		if ( mb_strlen( $text ) > 2000 ) {
			throw ActionError::validation( __( 'That is longer than a question here can be. Keep it under two thousand characters, or reply to the email instead.', 'cliezoo' ) );
		}
		if ( in_array( (string) $row['status'], array( 'draft' ), true ) ) {
			throw ActionError::validation( __( 'This document has not been sent yet.', 'cliezoo' ) );
		}
		if ( RateLimiter::hit( 'doc_question|' . $link, self::PER_HOUR, HOUR_IN_SECONDS ) ) {
			throw ActionError::rate_limited( __( 'That is a lot of questions at once. Try again in a while, or reply to the email.', 'cliezoo' ), HOUR_IN_SECONDS );
		}

		$this->plugin->service( 'comments' )->repository()->insert(
			array(
				'object_type' => 'documents',
				'object_id'   => (int) $row['id'],
				'body'        => '<p>' . nl2br( esc_html( $text ), false ) . '</p>',
				'internal'    => 0,
				'anchor'      => (string) wp_json_encode(
					array(
						'from'  => 'client',
						'name'  => mb_substr( (string) ( $who['name'] ?? '' ), 0, 190 ),
						'email' => sanitize_email( (string) ( $who['email'] ?? '' ) ),
					)
				),
			)
		);
		$this->plugin->get( DocumentTrail::class )->add(
			$row,
			'question',
			sprintf(
				/* translators: %s: who asked, or "The client". */
				__( '%s asked a question on the page', 'cliezoo' ),
				'' !== (string) ( $who['name'] ?? '' ) ? (string) $who['name'] : __( 'The client', 'cliezoo' )
			)
		);

		/**
		 * A client asked something on a document.
		 *
		 * @param array  $row  The document.
		 * @param string $text What they asked.
		 * @param array  $who  name, email.
		 */
		do_action( 'cliezoo_document_question', $row, $text, $who );

		return $this->thread( $row );
	}

	/**
	 * The studio's answer, shown on the client's page.
	 *
	 * @param Actor  $actor Who is answering.
	 * @param string $uid   The document.
	 * @param string $text  The answer.
	 * @return array<int, array<string, mixed>> The conversation, with it.
	 * @throws ActionError When it is empty or too long.
	 */
	public function answer( Actor $actor, string $uid, string $text ): array {
		$row  = $this->plugin->service( 'documents' )->load( $actor, $uid, Policy::UPDATE );
		$text = trim( wp_strip_all_tags( $text ) );
		if ( '' === $text || mb_strlen( $text ) > 5000 ) {
			throw ActionError::validation( __( 'Write the answer first, in under five thousand characters.', 'cliezoo' ) );
		}
		$this->plugin->service( 'comments' )->repository()->insert(
			array(
				'object_type' => 'documents',
				'object_id'   => (int) $row['id'],
				'body'        => '<p>' . nl2br( esc_html( $text ), false ) . '</p>',
				'internal'    => 0,
				'anchor'      => (string) wp_json_encode( array( 'from' => 'studio' ) ),
			),
			$actor->member_id > 0 ? $actor->member_id : null
		);
		return $this->thread( $row );
	}

	/**
	 * The conversation, for the studio's screen.
	 *
	 * @param Actor  $actor Who is reading.
	 * @param string $uid   The document.
	 * @return array<int, array<string, mixed>>
	 */
	public function for_studio( Actor $actor, string $uid ): array {
		return $this->thread( $this->plugin->service( 'documents' )->load( $actor, $uid, Policy::VIEW ) );
	}
}
