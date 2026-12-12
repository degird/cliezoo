<?php
/**
 * What happened to a document, one line at a time.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Documents;

use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Activity\ActivityLog;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The trail a studio reads when somebody asks "did they see it, and when?".
 *
 * The document carries the stamps — sent, first opened, how many times, last
 * opened, answered, signed — and those answer "where is it now". The trail
 * answers "what happened": sent, opened, signed by each signer in turn, and
 * the moment everybody had. It is kept in the activity log every record
 * already has, so it is shown, searched and exported like the rest of it.
 *
 * Opens are written down at most once every half hour for a document: a
 * client who reloads a page ten times has read it once, and a trail of ten
 * identical lines hides the one that matters.
 */
final class DocumentTrail {

	/**
	 * How long a second open is the same reading.
	 */
	private const SAME_READING = 30 * MINUTE_IN_SECONDS;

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
	 * Writes one line.
	 *
	 * @param array<string, mixed> $row     The document.
	 * @param string               $action  sent, viewed, signed, completed, declined, accepted, voided.
	 * @param string               $summary What happened, in words.
	 * @param Actor|null           $actor   Who did it; nobody signed in, when a client did.
	 * @param array<string, mixed> $meta    Anything the line should carry.
	 * @return void
	 */
	public function add( array $row, string $action, string $summary, ?Actor $actor = null, array $meta = array() ): void {
		if ( empty( $row['id'] ) || ! $this->plugin->entities()->has( 'documents' ) ) {
			return;
		}
		$this->plugin->get( ActivityLog::class )->record(
			$this->plugin->entities()->get( 'documents' ),
			$row,
			$action,
			$actor ?? Actor::system( 'public' ),
			$meta,
			false,
			$summary
		);
		$this->plugin->get( DocumentEvents::class )->signing( $row, $action, $summary, $meta );
	}

	/**
	 * Writes down an open, unless it is the same reading as the last one.
	 *
	 * @param array<string, mixed> $row  The document, as it was before this open.
	 * @param string               $who  Whose link it was, where that is known.
	 * @return void
	 */
	public function opened( array $row, string $who = '' ): void {
		$last = empty( $row['last_viewed_at'] ) ? 0 : (int) strtotime( (string) $row['last_viewed_at'] . ' UTC' );
		if ( $last && time() - $last < self::SAME_READING ) {
			return;
		}
		$this->add(
			$row,
			'viewed',
			'' !== $who
				/* translators: %s: a person's name. */
				? sprintf( __( 'Opened by %s', 'cliezoo' ), $who )
				: __( 'Opened from its link', 'cliezoo' )
		);
	}
}
