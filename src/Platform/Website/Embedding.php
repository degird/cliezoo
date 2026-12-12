<?php
/**
 * Putting a form or a booking page on an ordinary WordPress page.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Website;

use Cliezoo\Core\App\AppRouter;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Records\PublicLinks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What a block and a shortcode share.
 *
 * Cliezoo's own pages live at their own addresses, and a studio's website is
 * WordPress — so the most ordinary thing anybody would expect of a WordPress
 * plugin is to put the enquiry form on the Contact page. There was no way to.
 *
 * Two decisions shape this, and both are about the link.
 *
 * **What goes in the page is the record's uid, never the token.** A block's
 * attributes are saved in the post's content and served from every cache in
 * front of it. A token printed there is a credential nobody can take back:
 * revoking the link would leave the token sitting in cached HTML, in revisions,
 * in exports and in whatever copied the page. The uid is not a credential — it
 * is in the page precisely because it is safe to be — and the token stays on
 * the server, where {@see PublicLinks::published_token()} hands it straight back
 * to `resolve()`. Everything that makes the link a credential is untouched: the
 * rate limiting, the expiry, the revocation, the view count, the access log.
 *
 * **What renders is the page Cliezoo already serves, in a frame.** The public
 * pages carry a full CSS reset, because they are the whole page; dropping that
 * into somebody's theme would take their site apart, and Tailwind's utility
 * class names would collide with whatever the theme calls its own. A frame is
 * the only honest isolation, it costs no second renderer, and a form that
 * cannot be styled by the surrounding theme is a form that looks the same to
 * every client. The page already answers with `frame-ancestors 'self'`, so this
 * works on the site Cliezoo is installed on and refuses to be framed anywhere
 * else — which is what a block on that site needs and no more.
 */
final class Embedding {

	/**
	 * What can be embedded: the entity, the link purpose it is published
	 * under, and the path its frame is served from.
	 */
	private const KINDS = array(
		'form'    => array(
			'entity'  => 'forms',
			'purpose' => 'form',
			'path'    => 'embed/f',
		),
		'booking' => array(
			'entity'  => 'meeting_types',
			'purpose' => 'booking',
			'path'    => 'embed/book',
		),
	);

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
	 * Whether a kind can be embedded here at all — its module may be off.
	 *
	 * @param string $kind form|booking.
	 * @return bool
	 */
	public function offered( string $kind ): bool {
		$known = self::KINDS[ $kind ] ?? null;
		return null !== $known && $this->plugin->entities()->has( (string) $known['entity'] );
	}

	/**
	 * Whether one record is published for embedding.
	 *
	 * @param string $kind form|booking.
	 * @param string $uid  Record uid.
	 * @return bool
	 */
	public function published( string $kind, string $uid ): bool {
		if ( ! $this->offered( $kind ) || ! self::is_uid( $uid ) ) {
			return false;
		}
		$known = self::KINDS[ $kind ];
		return '' !== $this->plugin->get( PublicLinks::class )->published_token(
			(string) $known['entity'],
			$uid,
			(string) $known['purpose']
		);
	}

	/**
	 * The token behind a published record, for the server's own use.
	 *
	 * @param string $kind form|booking.
	 * @param string $uid  Record uid.
	 * @return string '' when there is nothing published to embed.
	 */
	public function token( string $kind, string $uid ): string {
		if ( ! $this->offered( $kind ) || ! self::is_uid( $uid ) ) {
			return '';
		}
		$known = self::KINDS[ $kind ];
		return $this->plugin->get( PublicLinks::class )->published_token(
			(string) $known['entity'],
			$uid,
			(string) $known['purpose']
		);
	}

	/**
	 * The address of the frame for one record.
	 *
	 * @param string $kind form|booking.
	 * @param string $uid  Record uid.
	 * @return string
	 */
	public function frame_url( string $kind, string $uid ): string {
		$known = self::KINDS[ $kind ] ?? null;
		if ( null === $known || ! self::is_uid( $uid ) ) {
			return '';
		}
		return AppRouter::public_url( $known['path'] . '/' . $uid );
	}

	/**
	 * The frame, or '' when there is nothing to show.
	 *
	 * Nothing is the right answer on a live page: a visitor reading the
	 * Contact page is not the person who can fix an unpublished form, and a
	 * red box telling them so is a fault they cannot act on. The editor says
	 * it instead, to the person who can.
	 *
	 * @param string $kind   form|booking.
	 * @param string $uid    Record uid.
	 * @param string $title  Accessible name for the frame.
	 * @param int    $height Starting height in pixels, before the page says its own.
	 * @return string
	 */
	public function frame( string $kind, string $uid, string $title = '', int $height = 520 ): string {
		if ( ! $this->published( $kind, $uid ) ) {
			return '';
		}
		$title = '' !== $title
			? $title
			: ( 'booking' === $kind
				? __( 'Book a time', 'cliezoo' )
				: __( 'Form', 'cliezoo' ) );

		// Height: the framed page measures itself and says so, and the small
		// script that listens sets it. Until then this is the opening height,
		// because a frame that starts at nothing makes the page jump.
		return sprintf(
			'<div class="cliezoo-embed" data-cliezoo-embed="%1$s"><iframe src="%2$s" title="%3$s" loading="lazy" style="width:100%%;height:%4$dpx;border:0;display:block" referrerpolicy="same-origin"></iframe></div>',
			esc_attr( $kind ),
			esc_url( $this->frame_url( $kind, $uid ) ),
			esc_attr( $title ),
			max( 120, min( 2000, $height ) )
		);
	}

	/**
	 * A uid, or not. Nothing is looked up until this is true.
	 *
	 * @param string $uid Candidate.
	 * @return bool
	 */
	public static function is_uid( string $uid ): bool {
		return 1 === preg_match( '/^[0-9A-HJKMNP-TV-Z]{26}$/', $uid );
	}

	/**
	 * The kinds this knows about.
	 *
	 * @return string[]
	 */
	public static function kinds(): array {
		return array_keys( self::KINDS );
	}
}
