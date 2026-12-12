<?php
/**
 * Share links turned into the addresses that can be shown in a frame.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Embeds;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * People paste what their browser's address bar or a Share button gives
 * them: a YouTube watch page, a Google Doc being edited, a Figma file. Most
 * of those refuse to be framed as they are, and every one has an address
 * made for framing. This is the list of those conversions (cliezoo.md
 * §6.27), so pasting the link you have is enough.
 *
 * Nothing here fetches anything: it reads the address and nothing else.
 */
final class Presets {

	/**
	 * A share link as an embed address.
	 *
	 * @param string $url What was pasted.
	 * @return array{url: string, provider: string, label: string, height: int|null, aspect: string}
	 *         The address to frame (the one given when no preset knows it),
	 *         the provider's key ('' when none), its name, and the height
	 *         it looks right at (null: the default), and the proportions
	 *         it keeps ('' : a fixed height).
	 */
	public static function convert( string $url ): array {
		$url   = trim( $url );
		$parts = wp_parse_url( $url );
		$host  = strtolower( (string) ( $parts['host'] ?? '' ) );
		$host  = (string) preg_replace( '/^(www\.|m\.)/', '', $host );
		$path  = (string) ( $parts['path'] ?? '' );
		$query = array();
		wp_parse_str( (string) ( $parts['query'] ?? '' ), $query );
		$out = static fn( string $to, string $provider, string $label, ?int $height = null, string $aspect = '' ): array => array(
			'url'      => $to,
			'provider' => $provider,
			'label'    => $label,
			'height'   => $height,
			'aspect'   => $aspect,
		);

		// YouTube: watch pages, short links, Shorts, playlists; the
		// privacy-enhanced player, starting where the link said.
		if ( in_array( $host, array( 'youtube.com', 'youtube-nocookie.com', 'youtu.be' ), true ) ) {
			$video = '';
			if ( 'youtu.be' === $host ) {
				$video = trim( $path, '/' );
			} elseif ( isset( $query['v'] ) && is_string( $query['v'] ) ) {
				$video = $query['v'];
			} elseif ( preg_match( '~^/(?:shorts|embed|live)/([\w-]+)~', $path, $match ) && 'videoseries' !== $match[1] ) {
				$video = $match[1];
			}
			$list  = isset( $query['list'] ) && is_string( $query['list'] ) && preg_match( '/^[\w-]{10,64}$/', $query['list'] ) ? $query['list'] : '';
			$start = isset( $query['t'] ) && is_string( $query['t'] ) ? self::seconds( $query['t'] ) : 0;
			$extra = array_filter(
				array(
					'list'  => $list,
					'start' => $start ? (string) $start : '',
				)
			);
			if ( '' !== $video && preg_match( '/^[\w-]{6,20}$/', $video ) ) {
				return $out( add_query_arg( $extra, 'https://www.youtube-nocookie.com/embed/' . $video ), 'youtube', 'YouTube', null, '16:9' );
			}
			if ( '' !== $list ) {
				return $out( 'https://www.youtube-nocookie.com/embed/videoseries?list=' . $list, 'youtube', 'YouTube', null, '16:9' );
			}
		}

		// Vimeo: a video, one in a channel or group, or a showcase.
		if ( 'vimeo.com' === $host ) {
			if ( preg_match( '~^/showcase/(\d+)~', $path, $match ) ) {
				return $out( 'https://vimeo.com/showcase/' . $match[1] . '/embed', 'vimeo', 'Vimeo', null, '16:9' );
			}
			if ( preg_match( '~^/(?:video/|channels/[^/]+/|groups/[^/]+/videos/)?(\d+)(?:/([\da-f]+))?~', $path, $match ) ) {
				$hash = isset( $match[2] ) ? '?h=' . $match[2] : '';
				return $out( 'https://player.vimeo.com/video/' . $match[1] . $hash, 'vimeo', 'Vimeo', null, '16:9' );
			}
		}
		if ( 'player.vimeo.com' === $host ) {
			return $out( $url, 'vimeo', 'Vimeo', null, '16:9' );
		}

		// Loom.
		if ( 'loom.com' === $host && preg_match( '~^/(?:share|embed)/([\da-f]+)~', $path, $match ) ) {
			return $out( 'https://www.loom.com/embed/' . $match[1], 'loom', 'Loom', null, '16:9' );
		}

		// Google Docs, Sheets, Slides and Forms — shared (/d/ID), from a
		// second account (/u/1/d/ID), or published to the web (/d/e/ID).
		if ( 'docs.google.com' === $host && preg_match( '~^/(document|spreadsheets|presentation|forms)/(?:u/\d+/)?d/(e/)?([\w-]+)~', $path, $match ) ) {
			$type      = $match[1];
			$published = '' !== $match[2];
			$base      = 'https://docs.google.com/' . $type . '/d/' . $match[2] . $match[3];
			switch ( $type ) {
				case 'document':
					return $out( $base . ( $published ? '/pub?embedded=true' : '/preview' ), 'google-docs', 'Google Docs', 800 );
				case 'spreadsheets':
					return $out( $base . ( $published ? '/pubhtml?widget=true&headers=false' : '/preview' ), 'google-sheets', 'Google Sheets', 600 );
				case 'presentation':
					return $out( $base . '/embed', 'google-slides', 'Google Slides', 500, '16:9' );
				default:
					return $out( $base . '/viewform?embedded=true', 'google-forms', 'Google Forms', 800 );
			}
		}
		if ( 'forms.gle' === $host ) {
			// A short link: only the form's own address can be framed, and
			// finding it means following the link — which the check does.
			return $out( $url, 'google-forms', 'Google Forms', 800 );
		}

		// Google Calendar.
		if ( 'calendar.google.com' === $host ) {
			if ( str_starts_with( $path, '/calendar/embed' ) ) {
				return $out( $url, 'google-calendar', 'Google Calendar', 600 );
			}
			if ( isset( $query['cid'] ) && is_string( $query['cid'] ) ) {
				$calendar = base64_decode( strtr( $query['cid'], '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Google writes the calendar's id this way in its share links.
				if ( is_string( $calendar ) && preg_match( '/^[\w.@%+-]+$/', $calendar ) ) {
					return $out( 'https://calendar.google.com/calendar/embed?src=' . rawurlencode( $calendar ), 'google-calendar', 'Google Calendar', 600 );
				}
			}
		}

		// Looker Studio (and Data Studio before it).
		if ( in_array( $host, array( 'lookerstudio.google.com', 'datastudio.google.com' ), true ) && preg_match( '~^/(?:u/\d+/)?(?:embed/)?reporting/(.+)$~', $path, $match ) ) {
			return $out( 'https://lookerstudio.google.com/embed/reporting/' . $match[1], 'looker-studio', 'Looker Studio', 700 );
		}

		// Calendly.
		if ( 'calendly.com' === $host && '' !== trim( $path, '/' ) ) {
			return $out( 'https://calendly.com' . $path . '?embed_type=Inline&embed_domain=' . rawurlencode( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ), 'calendly', 'Calendly', 700 );
		}

		// Figma files, designs, prototypes, boards.
		if ( 'figma.com' === $host && preg_match( '~^/(file|design|proto|board|slides)/~', $path ) ) {
			return $out( 'https://www.figma.com/embed?embed_host=cliezoo&url=' . rawurlencode( $url ), 'figma', 'Figma', 600 );
		}

		// Miro boards.
		if ( 'miro.com' === $host && preg_match( '~^/app/(?:board|live-embed)/([^/]+)~', $path, $match ) ) {
			return $out( 'https://miro.com/app/live-embed/' . $match[1] . '/', 'miro', 'Miro', 600 );
		}

		// Airtable shared views and forms.
		if ( 'airtable.com' === $host && preg_match( '~^/(?:embed/)?((?:app[\w]+/)?shr[\w]+)~', $path, $match ) ) {
			return $out( 'https://airtable.com/embed/' . $match[1], 'airtable', 'Airtable', 600 );
		}

		// Notion: a page published to the web.
		if ( 'notion.site' === $host || str_ends_with( $host, '.notion.site' ) || 'notion.so' === $host ) {
			return $out( $url, 'notion', 'Notion', 800 );
		}

		// Canva designs shared as a link.
		if ( 'canva.com' === $host && preg_match( '~^/design/([\w-]+)/(?:([\w-]+)/)?(?:view|watch|edit)~', $path, $match ) ) {
			// The editor never frames; a design shared to view does, once
			// it is shared publicly.
			$key = empty( $match[2] ) ? '' : $match[2] . '/';
			return $out( 'https://www.canva.com/design/' . $match[1] . '/' . $key . 'view?embed', 'canva', 'Canva', 500 );
		}

		return $out( $url, '', '' );
	}

	/**
	 * A start time as YouTube writes it (90, 90s, 1m30s) in seconds.
	 *
	 * @param string $given What the link says.
	 * @return int
	 */
	private static function seconds( string $given ): int {
		if ( ctype_digit( $given ) ) {
			return (int) $given;
		}
		if ( preg_match( '/^(?:(\d+)h)?(?:(\d+)m)?(?:(\d+)s)?$/', $given, $match ) ) {
			return (int) ( $match[1] ?? 0 ) * 3600 + (int) ( $match[2] ?? 0 ) * 60 + (int) ( $match[3] ?? 0 );
		}
		return 0;
	}

	/**
	 * Every provider a preset knows, for the dialog to name.
	 *
	 * @return array<int, string>
	 */
	public static function providers(): array {
		return array( 'Google Docs', 'Google Sheets', 'Google Slides', 'Google Forms', 'Google Calendar', 'Calendly', 'Figma', 'YouTube', 'Vimeo', 'Loom', 'Miro', 'Airtable', 'Notion', 'Looker Studio', 'Canva' );
	}
}
