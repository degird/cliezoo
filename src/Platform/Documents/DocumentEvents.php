<?php
/**
 * Every opening of a document, and every step of its signing, kept as
 * rows that are only ever added.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Documents;

use Cliezoo\Core\Plugin;
use Cliezoo\Core\Request;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Permissions\Policy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Two logs beside the trail. `document_views` answers "when, each time"
 * (the document itself only says how often and when last). Its rows hold no
 * address: which link and whose is enough to tell readings apart.
 * `signature_events` is the signing's own record — asked, reminded, a code
 * sent, signed, declined, completed, sealed, ended, renewed — each with where it came from and
 * the fingerprint of the words it was about. Neither has a route that
 * changes or removes a row (DocumentsModule takes their verbs away).
 */
final class DocumentEvents {

	/** Trail actions that are steps of a signing. */
	public const SIGNING = array( 'asked', 'sign_reminded', 'signed', 'declined', 'completed', 'sealed', 'code_sent', 'renewed', 'terminated' );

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
	 * One opening.
	 *
	 * @param array<string, mixed> $row    The document.
	 * @param string               $link   The link's uid, where it came through one.
	 * @param string               $signer The signer's name, when it was their own link.
	 * @return void
	 */
	public function viewed( array $row, string $link = '', string $signer = '' ): void {
		$this->plugin->service( 'document_views' )->repository()->insert(
			array(
				'document_id' => (int) $row['id'],
				'link'        => mb_substr( $link, 0, 26 ),
				'signer'      => mb_substr( $signer, 0, 190 ),
				'agent'       => mb_substr( sanitize_text_field( wp_unslash( (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' ) ) ), 0, 255 ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized here.
			)
		);
	}

	/**
	 * One step of a signing, from a line of the trail.
	 *
	 * @param array<string, mixed> $row     The document.
	 * @param string               $action  The trail's action.
	 * @param string               $summary What happened, in words.
	 * @param array<string, mixed> $meta    The trail line's meta (signer, fingerprint …).
	 * @return void
	 */
	public function signing( array $row, string $action, string $summary, array $meta ): void {
		if ( ! in_array( $action, self::SIGNING, true ) ) {
			return;
		}
		$signer = 0;
		if ( '' !== (string) ( $meta['signer'] ?? '' ) ) {
			$found  = $this->plugin->service( 'document_signers' )->repository()->find_by_uid( (string) $meta['signer'] );
			$signer = is_array( $found ) ? (int) $found['id'] : 0;
		}
		$this->plugin->service( 'signature_events' )->repository()->insert(
			array(
				'document_id' => (int) $row['id'],
				'signer_id'   => $signer > 0 ? $signer : null,
				'event'       => $action,
				'summary'     => mb_substr( $summary, 0, 255 ),
				'ip'          => Request::ip(),
				'agent'       => mb_substr( sanitize_text_field( wp_unslash( (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' ) ) ), 0, 255 ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized here.
				// What the step was about: the words as frozen when it was sent.
				'fingerprint' => (string) ( $meta['fingerprint'] ?? $this->plugin->get( Signatures::class )->fingerprint( $row ) ),
			)
		);
	}

	/**
	 * Both logs, for whoever may read the document.
	 *
	 * @param Actor  $actor Who is asking.
	 * @param string $uid   The document.
	 * @return array{views: array<int, array<string, mixed>>, signing: array<int, array<string, mixed>>}
	 */
	public function of( Actor $actor, string $uid ): array {
		$row   = $this->plugin->service( 'documents' )->load( $actor, $uid, Policy::VIEW );
		$where = array( 'document_id' => (int) $row['id'] );
		return array(
			'views'   => array_map(
				static fn( array $one ): array => array(
					'at'     => (string) $one['created_at'],
					'signer' => (string) $one['signer'],
					'agent'  => (string) $one['agent'],
				),
				$this->plugin->service( 'document_views' )->repository()->where( $where, 'id', 500 )
			),
			'signing' => array_map(
				static fn( array $one ): array => array(
					'at'          => (string) $one['created_at'],
					'event'       => (string) $one['event'],
					'summary'     => (string) $one['summary'],
					'ip'          => (string) $one['ip'],
					'agent'       => (string) $one['agent'],
					'fingerprint' => (string) $one['fingerprint'],
				),
				$this->plugin->service( 'signature_events' )->repository()->where( $where, 'id', 500 )
			),
		);
	}
}
