<?php
/**
 * Embeds and links.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Embeds;

use Cliezoo\Core\Actions\ActionRegistry;
use Cliezoo\Core\Actions\Op;
use Cliezoo\Core\BaseModule;
use Cliezoo\Core\Data\Entity;
use Cliezoo\Core\Data\Field;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Portal\Portal;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pages from other sites kept with the work (cliezoo.md §6.27): a Google
 * Sheet in the project, a Figma file on the client's page, a Loom on the
 * portal home. An embed is a kind of file — Kitchen kept embeds in folders
 * beside the files they belong with, and so do we — which gives it
 * folders, sharing, the Library and the trash without a second copy of
 * each. See proposal P2 in STATUS.md.
 */
final class EmbedsModule extends BaseModule {

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'embeds';
	}

	/**
	 * {@inheritDoc}
	 */
	public function dependencies(): array {
		return array( 'files' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function switchable(): bool {
		return true;
	}

	/**
	 * Registers the service, the columns, the rules and the actions.
	 *
	 * @param Plugin $plugin The plugin.
	 * @return void
	 */
	public function register( Plugin $plugin ): void {
		$plugin->container()->set( UrlCheck::class, static fn(): UrlCheck => new UrlCheck() );
		$plugin->container()->set( Embeds::class, static fn(): Embeds => new Embeds( $plugin ) );
		$embeds = static fn(): Embeds => $plugin->get( Embeds::class );

		// What a file keeps when it is an embed, and the card a link shows.
		add_filter(
			'cliezoo_entity_fields',
			static function ( array $fields, Entity $entity ): array {
				if ( 'files' !== $entity->name || isset( $fields['embed_url'] ) ) {
					return $fields;
				}
				$fields['embed_url']       = Field::url()->readonly();
				$fields['embed_provider']  = Field::text( 40 )->readonly()->filterable();
				$fields['embed_height']    = Field::int()->label( __( 'Height', 'cliezoo' ) );
				$fields['embed_aspect']    = Field::text( 8 )->label( __( 'Proportions', 'cliezoo' ) );
				$fields['open_new_window'] = Field::bool()->label( __( 'Open in a new window', 'cliezoo' ) );
				$fields['url_check']       = Field::json()->readonly();
				$fields['preview']         = Field::json()->readonly();
				$fields['show_as_tab']     = Field::bool()->filterable()->label( __( 'Show as a tab', 'cliezoo' ) );
				$fields['portal_widget']   = Field::bool()->filterable()->label( __( 'Show on the client\'s portal home', 'cliezoo' ) );
				return $fields;
			},
			10,
			2
		);
		add_filter(
			'cliezoo_file_copy_columns',
			static fn( array $columns ): array =>
				array_merge( $columns, array( 'embed_url', 'embed_provider', 'embed_height', 'embed_aspect', 'open_new_window', 'url_check', 'preview', 'show_as_tab', 'portal_widget' ) )
		);
		add_filter(
			'cliezoo_files_before_update',
			static fn( array $data, array $row, Actor $actor ): array => $embeds()->before_update( $data, $row, $actor ),
			8,
			3
		);

		// A link's card is fetched after it is added, not while somebody waits.
		add_action(
			'cliezoo_record_created',
			static function ( Entity $entity, array $row, Actor $actor ) use ( $plugin ): void {
				// Only for the team's links: a client's link is not a way to
				// have this server fetch addresses of their choosing.
				if ( 'files' === $entity->name && 'link' === (string) ( $row['kind'] ?? '' ) && $actor->is_staff() ) {
					$plugin->get( \Cliezoo\Infrastructure\Jobs\Jobs::class )->queue( 'link_preview', array( 'id' => (int) $row['id'] ), 0, true );
				}
			},
			10,
			3
		);
		add_action(
			'cliezoo_job_link_preview',
			static function ( array $args ) use ( $embeds ): void {
				$embeds()->refresh_preview( (int) ( $args['id'] ?? 0 ) );
			}
		);
		// Links the team added before cards existed get theirs, once, in
		// the background.
		add_action(
			'cliezoo_job_link_previews_backfill',
			static function ( array $args ) use ( $embeds ): void {
				$embeds()->backfill_previews( (int) ( $args['after'] ?? 0 ) );
			}
		);
		// Once, when the tables are brought up to date (install or upgrade),
		// rather than asked about on every request of the site.
		add_action(
			'cliezoo_migrated',
			static function () use ( $plugin ): void {
				if ( '1' === get_option( 'cliezoo_link_cards_backfilled' ) ) {
					return;
				}
				update_option( 'cliezoo_link_cards_backfilled', '1', false );
				$plugin->get( \Cliezoo\Infrastructure\Jobs\Jobs::class )->queue( 'link_previews_backfill', array( 'after' => 0 ), 30, true );
			},
			30
		);

		// The Library's "Embeds".
		add_filter(
			'cliezoo_file_kinds',
			static function ( array $kinds ): array {
				$kinds[] = array(
					'id'    => 'embed',
					'label' => __( 'Embeds', 'cliezoo' ),
					'kind'  => 'embed',
				);
				return $kinds;
			}
		);

		// A client whose portal has Embeds switched off sees none, wherever
		// they are asked for; the rest of their files are the Files switch's.
		add_filter(
			'cliezoo_portal_modules',
			static fn( array $modules ): array => array_values( array_unique( array_merge( $modules, array( 'embeds' ) ) ) )
		);
		add_filter(
			'cliezoo_policy_scope_extra',
			static function ( $extra, Actor $actor, Entity $entity ) use ( $plugin ) {
				if ( 'files' !== $entity->name || ! $actor->is_client() || $plugin->get( Portal::class )->client_allows( $actor, 'embeds', false ) ) {
					return $extra;
				}
				$mine = "t.kind <> 'embed'";
				return is_array( $extra ) && '' !== (string) ( $extra[0] ?? '' )
					? array( '(' . $extra[0] . ') AND ' . $mine, (array) $extra[1] )
					: array( $mine, array() );
			},
			6,
			3
		);

		add_action(
			'cliezoo_register_actions',
			static function ( ActionRegistry $registry ) use ( $embeds ): void {
				$staff  = static fn( Actor $actor ): bool => $actor->is_staff() && $actor->can_write();
				$target = array(
					'folder'  => Op::uid( false ),
					'client'  => Op::uid( false ),
					'project' => Op::uid( false ),
				);
				$registry->add(
					Op::make( 'embeds.check', __( 'Check an address', 'cliezoo' ) )
						->describe( __( 'Whether an address can be embedded: the address a preset turns it into, whether the site allows framing, and what it is called.', 'cliezoo' ) )
						->input(
							array(
								'url' => array(
									'type'      => 'string',
									'required'  => true,
									'maxLength' => 2000,
								),
							)
						)
						->allow( $staff )
						->run( static fn( Actor $actor, array $in ): array => $embeds()->check( (string) $in['url'] ) )
						->rest( 'POST', '/embeds/check' )
						->readonly()
						// It fetches the address given: an agent is asked first.
						->with( array( 'outbound' => true ) )
				);
				$registry->add(
					Op::make( 'embeds.recheck', __( 'Check an embed again', 'cliezoo' ) )
						->describe( __( 'Asks the embedded site again whether it can be shown, and refreshes what the embed knows of it.', 'cliezoo' ) )
						->input( array( 'uid' => Op::uid() ) )
						->allow( $staff )
						->run( static fn( Actor $actor, array $in ): array => $embeds()->recheck( $actor, (string) $in['uid'] ) )
						->rest( 'POST', '/embeds/(?P<uid>[0-9A-HJKMNP-TV-Z]{26})/check' )
				);
				$registry->add(
					Op::make( 'embeds.create', __( 'Add an embed', 'cliezoo' ) )
						->describe( __( 'Adds a page from another site, shown in a frame: in a folder, on a client or a project, as a tab or on the client\'s portal home.', 'cliezoo' ) )
						->input(
							$target + array(
								'url'         => array(
									'type'      => 'string',
									'required'  => true,
									'maxLength' => 2000,
								),
								'name'        => Op::str( 200 ),
								'description' => Op::str( 2000 ),
								'height'      => array(
									'type'    => 'integer',
									'minimum' => 0,
									'maximum' => 2000,
								),
								'aspect'      => array(
									'type' => 'string',
									'enum' => array_merge( array( '' ), Embeds::ASPECTS ),
								),
								'new_window'  => array( 'type' => 'boolean' ),
								'tab'         => array( 'type' => 'boolean' ),
								'portal'      => array( 'type' => 'boolean' ),
								'access'      => Op::str( 20 ),
							)
						)
						->allow( $staff )
						->run( static fn( Actor $actor, array $in ): array => $embeds()->create( $actor, $in ) )
						->rest( 'POST', '/embeds' )
				);
			}
		);
	}
}
