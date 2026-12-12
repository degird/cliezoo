<?php
/**
 * Embeds and links: pages from other sites, kept with the work.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Embeds;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Plugin;
use Cliezoo\Infrastructure\Jobs\Jobs;
use Cliezoo\Infrastructure\Storage\Uploads;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Permissions\Policy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML.

/**
 * An embed is a file whose content is somebody else's page, shown in a
 * frame; a link is one opened in a new tab, with a card that says what it
 * is. Both live in the Files area like any file — in folders, shared the
 * same way, found in the Library, trashed and restored — and use no
 * storage.
 */
final class Embeds {

	/**
	 * Heights a frame can be given, in pixels.
	 */
	public const HEIGHTS = array( 300, 500, 700, 900, 1200 );

	/**
	 * Proportions a frame can keep instead.
	 */
	public const ASPECTS = array( '16:9', '4:3', '1:1' );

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
	 * What an address will be once embedded: the frame's address, the
	 * provider a preset recognised, whether the site allows framing, and
	 * what it is called.
	 *
	 * @param string $url The address as pasted.
	 * @return array<string, mixed>
	 * @throws ActionError When it is not an address that can be embedded.
	 */
	public function check( string $url ): array {
		$url = trim( $url );
		if ( ! self::web( $url ) ) {
			throw ActionError::validation( __( 'Use a web address that starts with https://.', 'cliezoo' ), array( 'url' => __( 'Check the address.', 'cliezoo' ) ) );
		}
		$preset = Presets::convert( $url );
		if ( self::is_this_site( $preset['url'] ) ) {
			throw ActionError::validation( __( 'Pages of this site cannot be embedded in it. Add them as a link instead.', 'cliezoo' ), array( 'url' => __( 'Use a link.', 'cliezoo' ) ) );
		}
		$checker = $this->plugin->get( UrlCheck::class );
		$frame   = $checker->check( $preset['url'] );
		// A short link (forms.gle, lookerstudio.google.com/s/…) leads to a
		// page a preset knows: frame that page's own embed address.
		$landed = Presets::convert( (string) ( $frame['final_url'] ?? '' ) );
		if ( '' !== $landed['provider'] && $landed['url'] !== $preset['url'] && ! self::is_this_site( $landed['url'] ) ) {
			$preset = $landed;
			$frame  = $checker->check( $preset['url'] );
		}
		$page = $preset['url'] === $url ? $frame : $checker->check( $url );
		// Where the frame's address ends up, after its redirects, is what
		// the frame would show: never this site.
		if ( self::is_this_site( (string) ( $frame['final_url'] ?? '' ) ) ) {
			throw ActionError::validation( __( 'That address leads back to this site, which cannot be embedded in itself. Add it as a link instead.', 'cliezoo' ), array( 'url' => __( 'Use a link.', 'cliezoo' ) ) );
		}
		return array(
			'url'       => $url,
			'embed_url' => $preset['url'],
			'provider'  => $preset['provider'],
			'label'     => $preset['label'],
			'height'    => $preset['height'],
			'aspect'    => $preset['aspect'],
			'reachable' => $frame['reachable'],
			'blocked'   => $frame['blocked'],
			'reason'    => $frame['reason'],
			'preview'   => $page['preview'] ? $page['preview'] : $frame['preview'],
		);
	}

	/**
	 * Adds an embed.
	 *
	 * @param Actor                $actor Who is adding it.
	 * @param array<string, mixed> $in    url, name, description, height, aspect, new_window, tab, portal + where it goes.
	 * @return array<string, mixed>
	 * @throws ActionError When it cannot be embedded, or not by them.
	 */
	public function create( Actor $actor, array $in ): array {
		// What shows in a frame on the team's pages and the client's is
		// chosen by the team.
		if ( ! $actor->is_staff() || ! $actor->can_write() ) {
			throw ActionError::forbidden();
		}
		$check = $this->check( (string) $in['url'] );
		$name  = trim( (string) ( $in['name'] ?? '' ) );
		if ( '' === $name ) {
			$name = (string) ( $check['preview']['title'] ?? $check['label'] ?? '' );
		}
		$portal = ! empty( $in['portal'] );
		$extra  = $this->columns( $check, $in ) + array(
			'show_as_tab'   => ! empty( $in['tab'] ) ? 1 : 0,
			'portal_widget' => $portal ? 1 : 0,
		);
		if ( $portal && empty( $in['access'] ) ) {
			// On the client's home is for the client to see.
			$extra['access'] = 'clients';
		} elseif ( ! empty( $in['access'] ) && in_array( $in['access'], array( 'inherit', 'private', 'internal', 'clients', 'public' ), true ) ) {
			$extra['access'] = (string) $in['access'];
		}
		return $this->plugin->get( Uploads::class )->add_reference(
			$actor,
			array( 'name' => $name ) + $in,
			'embed',
			$extra
		);
	}

	/**
	 * The columns an embed keeps about its address.
	 *
	 * @param array<string, mixed> $check What the check found.
	 * @param array<string, mixed> $in    What was chosen.
	 * @return array<string, mixed>
	 */
	private function columns( array $check, array $in ): array {
		$height = isset( $in['height'] ) && (int) $in['height'] > 0 ? (int) $in['height'] : (int) ( $check['height'] ?? 0 );
		// Proportions chosen, or — when nobody chose — the ones the provider's
		// player keeps (a video is 16:9).
		$aspect = array_key_exists( 'aspect', $in ) ? (string) $in['aspect'] : (string) ( $check['aspect'] ?? '' );
		$aspect = in_array( $aspect, self::ASPECTS, true ) ? $aspect : '';
		return array(
			'embed_url'       => esc_url_raw( (string) $check['embed_url'], array( 'https' ) ),
			'embed_provider'  => (string) $check['provider'],
			'embed_height'    => $height > 0 ? max( 120, min( 2000, $height ) ) : null,
			'embed_aspect'    => $aspect,
			// A site that refuses frames can only ever be opened.
			'open_new_window' => ! empty( $in['new_window'] ) || ! empty( $check['blocked'] ) ? 1 : 0,
			'url_check'       => (string) wp_json_encode(
				array(
					'reachable'  => (bool) $check['reachable'],
					'blocked'    => (bool) $check['blocked'],
					'reason'     => (string) $check['reason'],
					'checked_at' => gmdate( 'c' ),
				)
			),
			'preview'         => (string) wp_json_encode( (object) $check['preview'] ),
		);
	}

	/**
	 * Keeps an edited embed's frame in step with its address, and
	 * refuses what may not be framed.
	 *
	 * @param array<string, mixed> $data  Column values.
	 * @param array<string, mixed> $row   The file as it was.
	 * @param Actor                $actor Who is changing it.
	 * @return array<string, mixed>
	 * @throws ActionError When the new address cannot be embedded.
	 */
	public function before_update( array $data, array $row, Actor $actor ): array {
		$kind = (string) ( $row['kind'] ?? '' );
		// What the checks wrote is theirs to write.
		unset( $data['embed_url'], $data['embed_provider'], $data['url_check'], $data['preview'] );
		// What an embed shows, and where, is the team's to choose.
		if ( 'embed' === $kind && ! $actor->is_staff() ) {
			unset( $data['url'], $data['embed_height'], $data['embed_aspect'], $data['open_new_window'], $data['show_as_tab'], $data['portal_widget'] );
		}
		if ( 'embed' !== $kind ) {
			unset( $data['show_as_tab'], $data['portal_widget'], $data['embed_height'], $data['embed_aspect'] );
		}
		if ( 'embed' === $kind && isset( $data['url'] ) && $data['url'] !== $row['url'] ) {
			$check = $this->check( (string) $data['url'] );
			$data  = $this->columns(
				$check,
				array(
					'height'     => $data['embed_height'] ?? $row['embed_height'] ?? 0,
					'aspect'     => $data['embed_aspect'] ?? $row['embed_aspect'] ?? '',
					'new_window' => $data['open_new_window'] ?? $row['open_new_window'] ?? 0,
				)
			) + $data;
		}
		if ( 'link' === $kind && isset( $data['url'] ) && $data['url'] !== $row['url'] ) {
			$this->plugin->get( Jobs::class )->queue( 'link_preview', array( 'id' => (int) $row['id'] ), 5, true );
		}
		// Put on the client's portal home is for the client to see, unless
		// the same edit says otherwise.
		if ( 'embed' === $kind && ! empty( $data['portal_widget'] ) && empty( $row['portal_widget'] ) && ! isset( $data['access'] ) && ! in_array( (string) ( $row['access'] ?? '' ), array( 'clients', 'public' ), true ) ) {
			$data['access'] = 'clients';
		}
		if ( isset( $data['embed_aspect'] ) && ! in_array( $data['embed_aspect'], self::ASPECTS, true ) ) {
			$data['embed_aspect'] = '';
		}
		if ( isset( $data['embed_height'] ) ) {
			$data['embed_height'] = (int) $data['embed_height'] > 0 ? max( 120, min( 2000, (int) $data['embed_height'] ) ) : null;
		}
		return $data;
	}

	/**
	 * Checks an embed's address again — the site may have changed its
	 * mind about frames, or been shared publicly since — keeping what was
	 * chosen about its size.
	 *
	 * @param Actor  $actor Who is asking.
	 * @param string $uid   The embed.
	 * @return array<string, mixed>
	 * @throws ActionError When it is not an embed.
	 */
	public function recheck( Actor $actor, string $uid ): array {
		$service = $this->plugin->service( 'files' );
		$row     = $service->load( $actor, $uid, Policy::UPDATE );
		if ( 'embed' !== (string) $row['kind'] ) {
			throw ActionError::not_found();
		}
		$checker = $this->plugin->get( UrlCheck::class );
		$preset  = Presets::convert( (string) $row['url'] );
		$checker->check( $preset['url'], true );
		if ( $preset['url'] !== (string) $row['url'] ) {
			$checker->check( (string) $row['url'], true );
		}
		// Opened in a new window because the team said so, rather than
		// because the site refused frames, stays so: checking again framed a
		// site the team had chosen to open (D-0191). One that was only
		// refused is framed once the site allows it, which is why it is
		// checked again.
		$was     = json_decode( (string) ( $row['url_check'] ?? '' ), true );
		$chosen  = ! empty( $row['open_new_window'] ) && empty( $was['blocked'] );
		$columns = $this->columns(
			$this->check( (string) $row['url'] ),
			array(
				'height'     => $row['embed_height'] ?? 0,
				'aspect'     => $row['embed_aspect'] ?? '',
				'new_window' => $chosen ? 1 : 0,
			)
		);
		$service->repository()->update( (int) $row['id'], $columns );
		return $service->get( $actor, $uid );
	}

	/**
	 * Gives cards to links the team added before cards existed, fifty at a
	 * time, each batch queueing the next.
	 *
	 * @param int $after The last file done.
	 * @return void
	 */
	public function backfill_previews( int $after ): void {
		global $wpdb;
		$files   = $this->plugin->entities()->get( 'files' )->table();
		$members = $this->plugin->entities()->get( 'members' )->table();
		// Only the team's links: a client's is not a way to have this server
		// fetch addresses of their choosing.
		$ids = array_map(
			'intval',
			(array) $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- A batch job's own query.
				$wpdb->prepare(
					"SELECT f.id FROM {$files} f JOIN {$members} m ON m.id = f.created_by AND m.kind = 'staff' WHERE f.kind = 'link' AND ( f.preview IS NULL OR f.preview = '' ) AND f.deleted_at IS NULL AND f.id > %d ORDER BY f.id LIMIT 50", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tables from code.
					$after
				)
			)
		);
		foreach ( $ids as $id ) {
			$this->refresh_preview( $id );
		}
		if ( 50 === count( $ids ) ) {
			$this->plugin->get( Jobs::class )->queue( 'link_previews_backfill', array( 'after' => (int) end( $ids ) ), 60 );
		}
	}

	/**
	 * Fetches the card a link shows: its title, summary, picture and icon.
	 *
	 * @param int $id The file.
	 * @return void
	 */
	public function refresh_preview( int $id ): void {
		$repo = $this->plugin->service( 'files' )->repository();
		$row  = $repo->find( $id );
		if ( ! $row || ! in_array( (string) $row['kind'], array( 'link', 'embed' ), true ) || ! self::web( (string) $row['url'], true ) ) {
			return;
		}
		$found = $this->plugin->get( UrlCheck::class )->check( (string) $row['url'] );
		global $wpdb;
		// Not an edit: whoever is editing the file is not told it changed.
		$wpdb->update( $this->plugin->entities()->get( 'files' )->table(), array( 'preview' => (string) wp_json_encode( (object) $found['preview'] ) ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One column on one row, by id.
	}

	/**
	 * Whether an address is on the web — over https, or http too for a
	 * link.
	 *
	 * @param string $url   The address.
	 * @param bool   $plain Whether http is enough.
	 * @return bool
	 */
	public static function web( string $url, bool $plain = false ): bool {
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		$host   = (string) wp_parse_url( $url, PHP_URL_HOST );
		return '' !== $host && ( 'https' === $scheme || ( $plain && 'http' === $scheme ) );
	}

	/**
	 * Whether an address is on this site, which is never framed inside
	 * itself.
	 *
	 * @param string $url The address.
	 * @return bool
	 */
	public static function is_this_site( string $url ): bool {
		return strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) === strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	}
}
