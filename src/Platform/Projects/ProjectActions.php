<?php
/**
 * Project actions: the money, the health, copies and templates.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Projects;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Actions\ActionRegistry;
use Cliezoo\Core\Actions\Op;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Permissions\Policy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML.

/**
 * Everything about a project that is not a field: what it has cost and
 * earned, whether it is on track and why, who is on it, copying one, and
 * turning one into a template (cliezoo.md §6.14).
 */
final class ProjectActions {

	/**
	 * The route for one project.
	 */
	private const ONE = '/projects/(?P<uid>[0-9A-HJKMNP-TV-Z]{26})';

	/**
	 * Registers the actions.
	 *
	 * @param ActionRegistry $registry Registry.
	 * @param Plugin         $plugin   Plugin.
	 * @return void
	 */
	public static function register( ActionRegistry $registry, Plugin $plugin ): void {
		$projects = static fn(): Projects => $plugin->get( Projects::class );
		$may_edit = static fn( Actor $actor ): bool => $actor->is_staff() && ( $actor->is_admin() || $actor->allows( 'projects_edit' ) );

		$registry->add(
			Op::make( 'projects.summary', __( 'Where a project stands', 'cliezoo' ) )
				->describe( __( 'The money, the dates, the team and whether it is on track — with what is being measured and what is not.', 'cliezoo' ) )
				->input( array( 'uid' => Op::uid() ) )
				->allow( static fn( Actor $actor ): bool => ! $actor->is_guest() )
				->run(
					static function ( Actor $actor, array $in ) use ( $plugin, $projects ): array {
						$row = $plugin->service( 'projects' )->load( $actor, (string) $in['uid'] );
						// The project page is this project, opened: it belongs in
						// "recently opened" like any other record somebody opens.
						do_action( 'cliezoo_record_read', $plugin->service( 'projects' )->entity(), $row, $actor );
						// How the team judges the project is the team's; who is on
						// it, a client sees as far as their portal shows them.
						$staff   = $actor->is_staff();
						$health  = $staff ? $projects()->health( $row, $actor ) : null;
						$finance = $actor->sees_finance() ? $projects()->finance( $row ) : null;
						$summary = array(
							'project' => $plugin->service( 'projects' )->present( $actor, $row ),
							'health'  => $health,
							'finance' => $finance,
							'team'    => $projects()->team( $actor, (int) $row['id'] ),
						);
						/**
						 * What other modules know about a project.
						 *
						 * The same idea as `cliezoo_project_finance`, one
						 * level up: the project page is assembled from what
						 * each module can actually answer, so a tab is
						 * missing rather than empty when its module is off.
						 *
						 * @param array $summary What is known so far.
						 * @param array $row     The project row.
						 * @param Actor $actor   Who is asking.
						 */
						return (array) apply_filters( 'cliezoo_project_summary', $summary, $row, $actor );
					}
				)
				->rest( 'GET', self::ONE . '/summary' )
				->readonly()
				->with( array( 'mcp' => 'read' ) )
		);

		$registry->add(
			Op::make( 'projects.burn', __( 'How a project has used its budget', 'cliezoo' ) )
				->describe( __( 'Week by week, what the project has cost and the hours logged on it, against what was agreed for each.', 'cliezoo' ) )
				->input( array( 'uid' => Op::uid() ) )
				// The same line as the money on the project's summary.
				->allow( static fn( Actor $actor ): bool => $actor->is_staff() && $actor->sees_finance() )
				->run(
					static function ( Actor $actor, array $in ) use ( $plugin, $projects ): array {
						$row = $plugin->service( 'projects' )->load( $actor, (string) $in['uid'] );
						return $projects()->burn( $row );
					}
				)
				->rest( 'GET', self::ONE . '/burn' )
				->readonly()
				->with( array( 'mcp' => 'read' ) )
		);

		$registry->add(
			Op::make( 'projects.health', __( 'Why a project is at risk', 'cliezoo' ) )
				->input( array( 'uid' => Op::uid() ) )
				->allow( static fn( Actor $actor ): bool => ! $actor->is_guest() )
				->run(
					static function ( Actor $actor, array $in ) use ( $plugin, $projects ): array {
						$row = $plugin->service( 'projects' )->load( $actor, (string) $in['uid'] );
						return $projects()->health( $row, $actor );
					}
				)
				->rest( 'GET', self::ONE . '/health' )
				->readonly()
				->with( array( 'mcp' => 'read' ) )
		);

		$registry->add(
			Op::make( 'projects.set_health', __( 'Say how a project is doing', 'cliezoo' ) )
				->describe( __( 'Overrides what the numbers say, because somebody may know something they do not. Clearing it hands the decision back.', 'cliezoo' ) )
				->input(
					array(
						'uid'    => Op::uid(),
						'health' => array(
							'type' => 'string',
							'enum' => array( 'on_track', 'at_risk', 'off_track', 'auto' ),
						),
					)
				)
				->allow( $may_edit )
				->run(
					static function ( Actor $actor, array $in ) use ( $plugin, $projects ): array {
						$row   = $projects()->editable( $actor, (string) $in['uid'] );
						$value = (string) ( $in['health'] ?? 'auto' );
						$audit = static function ( array $row, string $said ): void {
							do_action(
								'cliezoo_audit',
								'project_health_set',
								array(
									'object_type' => 'projects',
									'object_id'   => (int) $row['id'],
									'health'      => $said,
									'was'         => (string) $row['health'],
								)
							);
						};
						if ( 'auto' === $value ) {
							$health = $projects()->health( array( 'health_manual' => 0 ) + $row, $actor );
							$plugin->service( 'projects' )->repository()->update(
								(int) $row['id'],
								array(
									'health_manual' => 0,
									'health'        => $health['health'],
								)
							);
							$audit( $row, 'auto' );
							return $health;
						}
						// Written down even when it agrees with the numbers:
						// "I have looked and it is fine" is a decision, and
						// the nightly pass must not quietly undo it.
						$plugin->service( 'projects' )->repository()->update(
							(int) $row['id'],
							array(
								'health'        => $value,
								'health_manual' => 1,
							)
						);
						$audit( $row, $value );
						return array(
							'health'  => $value,
							'manual'  => true,
							'reasons' => array( __( 'Set by hand.', 'cliezoo' ) ),
						);
					}
				)
				->rest( 'POST', self::ONE . '/health' )
		);

		$registry->add(
			Op::make( 'projects.duplicate', __( 'Copy a project', 'cliezoo' ) )
				->describe( __( 'Makes a new project from this one. You choose what comes with it.', 'cliezoo' ) )
				->input(
					array(
						'uid'        => Op::uid(),
						'name'       => Op::str( 200 ),
						'client'     => Op::uid( false ),
						'start_date' => array( 'type' => 'string' ),
						'due_date'   => array( 'type' => 'string' ),
						'include'    => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
					)
				)
				->allow( static fn( Actor $actor ): bool => $actor->is_staff() && ( $actor->is_admin() || $actor->allows( 'projects_create' ) ) )
				->run(
					static function ( Actor $actor, array $in ) use ( $plugin, $projects ): array {
						// Copying a project is how its contents leave it, so
						// it takes the right to change it rather than only
						// the right to read it — the line boards, tasks and
						// milestones already hold.
						$source = $plugin->service( 'projects' )->load( $actor, (string) $in['uid'], Policy::UPDATE );
						return $projects()->duplicate(
							$actor,
							$source,
							$in,
							array_map( 'strval', (array) ( $in['include'] ?? array( 'team', 'budget' ) ) )
						);
					}
				)
				->rest( 'POST', self::ONE . '/duplicate' )
		);

		$registry->add(
			Op::make( 'projects.parts', __( 'What a copy can bring', 'cliezoo' ) )
				->describe( __( 'The parts a copy or a template can carry over. Grows as modules are added.', 'cliezoo' ) )
				->allow( static fn( Actor $actor ): bool => $actor->is_staff() )
				->run( static fn(): array => array( 'parts' => $plugin->get( Projects::class )->parts() ) )
				->rest( 'GET', '/projects/parts' )
				->readonly()
		);

		$registry->add(
			Op::make( 'projects.save_template', __( 'Save a project as a template', 'cliezoo' ) )
				->input(
					array(
						'uid'     => Op::uid(),
						'name'    => Op::str( 190, true ),
						'include' => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
					)
				)
				->allow( static fn( Actor $actor ): bool => $actor->is_staff() && ( $actor->is_admin() || $actor->allows( 'templates_manage' ) ) )
				->run(
					static function ( Actor $actor, array $in ) use ( $plugin ): array {
						// A template is read by every member of staff, so
						// making one is copying the project out of whatever
						// was shared with whom.
						$source   = $plugin->service( 'projects' )->load( $actor, (string) $in['uid'], Policy::UPDATE );
						$template = $plugin->service( 'project_templates' )->repository()->insert(
							array(
								'name'        => (string) $in['name'],
								'description' => (string) ( $source['description'] ?? '' ),
								'category'    => (string) ( $source['category'] ?? '' ),
								'includes'    => wp_json_encode( array_map( 'strval', (array) ( $in['include'] ?? array( 'team' ) ) ) ),
								'source_id'   => (int) $source['id'],
								'uses'        => 0,
							),
							$actor->member_id ? $actor->member_id : null
						);
						return array(
							'uid'  => (string) $template['uid'],
							'name' => (string) $template['name'],
						);
					}
				)
				->rest( 'POST', self::ONE . '/template' )
		);

		$registry->add(
			Op::make( 'projects.from_template', __( 'Start a project from a template', 'cliezoo' ) )
				->input(
					array(
						'uid'        => Op::uid(),
						'name'       => Op::str( 200, true ),
						'client'     => Op::uid( false ),
						// Who runs it: whoever won the work, when it was won.
						'owner'      => Op::uid( false ),
						'start_date' => array( 'type' => 'string' ),
						'due_date'   => array( 'type' => 'string' ),
						// What an add-on asks for when a template is used.
						'extras'     => array( 'type' => 'object' ),
						// What to copy, chosen when it is used (D-0361);
						// left out, what the template was saved with.
						'include'    => array(
							'type'     => 'array',
							'maxItems' => 30,
							'items'    => array(
								'type'      => 'string',
								'maxLength' => 40,
							),
						),
					)
				)
				->allow( static fn( Actor $actor ): bool => $actor->is_staff() && ( $actor->is_admin() || $actor->allows( 'projects_create' ) ) )
				->run(
					static function ( Actor $actor, array $in ) use ( $plugin, $projects ): array {
						$template = $plugin->service( 'project_templates' )->repository()->find_by_uid( (string) $in['uid'] );
						if ( ! $template ) {
							throw ActionError::not_found();
						}
						$source = $plugin->service( 'projects' )->repository()->find( (int) $template['source_id'] );
						if ( ! $source || ! empty( $source['deleted_at'] ) ) {
							// Trashed counts as gone: the friendly message is
							// the whole point of keeping the link.
							throw ActionError::conflict( __( 'The project this template came from has gone, so there is nothing to copy.', 'cliezoo' ) );
						}
						// Read through the policy: a template must not become
						// a way to copy a project somebody cannot see.
						$source  = $plugin->service( 'projects' )->load( $actor, (string) $source['uid'] );
						$include = (array) json_decode( (string) ( $template['includes'] ?? '[]' ), true );
						if ( isset( $in['include'] ) ) {
							// Only parts there are: a name nobody offers is not
							// a way to reach something else.
							$include = array_values( array_intersect( array_column( $projects()->parts(), 'id' ), array_map( 'strval', (array) $in['include'] ) ) );
						}
						unset( $in['include'] );
						/**
						 * A project is about to be made from a template, with
						 * what an add-on's part of the form asked for. The add-on
						 * finishes its work when the copy is made
						 * (`cliezoo_project_duplicated`).
						 *
						 * @param array $template The template.
						 * @param array $extras   What its add-ons were told.
						 * @param Actor $actor    Who is making it.
						 */
						do_action( 'cliezoo_project_template_using', $template, (array) ( $in['extras'] ?? array() ), $actor );
						$project = $projects()->duplicate( $actor, $source, array( 'from_template' => true ) + $in, array_map( 'strval', $include ) );
						$plugin->service( 'project_templates' )->repository()->update(
							(int) $template['id'],
							array( 'uses' => (int) ( $template['uses'] ?? 0 ) + 1 )
						);
						return $project;
					}
				)
				->rest( 'POST', '/project_templates/(?P<uid>[0-9A-HJKMNP-TV-Z]{26})/use' )
		);

		$registry->add(
			Op::make( 'projects.set_team', __( 'Change who is on a project', 'cliezoo' ) )
				->describe( __( 'Adds and removes people in one go, with their role on this project and what they are paid for it.', 'cliezoo' ) )
				->input(
					array(
						'uid'     => Op::uid(),
						'members' => array(
							'type'     => 'array',
							'required' => true,
							'maxItems' => 200,
							'items'    => array( 'type' => 'object' ),
						),
					)
				)
				->allow( $may_edit )
				->run(
					static function ( Actor $actor, array $in ) use ( $plugin, $projects ): array {
						$project    = $projects()->editable( $actor, (string) $in['uid'] );
						$repository = $plugin->service( 'project_members' )->repository();
						$existing   = array();
						foreach ( $repository->where( array( 'project_id' => (int) $project['id'] ) ) as $row ) {
							$existing[ (int) $row['member_id'] ] = $row;
						}
						$keep = array();
						foreach ( (array) $in['members'] as $entry ) {
							$entry  = (array) $entry;
							$member = $plugin->service( 'members' )->repository()->find_by_uid( (string) ( $entry['member'] ?? '' ) );
							if ( ! $member ) {
								// Somebody deleted while this was open: the
								// rest of the change still stands.
								continue;
							}
							if ( 'staff' !== (string) $member['kind'] ) {
								// A client's own contact is a member too, and
								// saying nothing would look like it worked.
								throw ActionError::conflict(
									sprintf(
										/* translators: %s: the person's name. */
										__( '%s is a client contact, not one of your team, so they cannot be put on a project.', 'cliezoo' ),
										(string) $member['name']
									)
								);
							}
							if ( 'deactivated' === (string) $member['status'] && ! isset( $existing[ (int) $member['id'] ] ) ) {
								throw ActionError::conflict(
									sprintf(
										/* translators: %s: the person's name. */
										__( '%s has been switched off, so they cannot be put on a project.', 'cliezoo' ),
										(string) $member['name']
									)
								);
							}
							$id     = (int) $member['id'];
							$keep[] = $id;
							$values = array(
								'role'    => mb_substr( sanitize_text_field( (string) ( $entry['role'] ?? '' ) ), 0, 80 ),
								'is_lead' => empty( $entry['is_lead'] ) ? 0 : 1,
							);
							// Rates on a project are money, so only somebody
							// who may see money may set them, and they are
							// counted in the project's own currency.
							if ( $actor->sees_finance() ) {
								$values['currency'] = (string) ( $project['currency'] ?? '' );
								foreach ( array( 'bill_rate', 'cost_rate' ) as $rate ) {
									if ( array_key_exists( $rate, $entry ) ) {
										$values[ $rate ] = max( 0, (int) ( is_array( $entry[ $rate ] ) ? ( $entry[ $rate ]['amount'] ?? 0 ) : $entry[ $rate ] ) );
									}
								}
							}
							if ( isset( $existing[ $id ] ) ) {
								$repository->update( (int) $existing[ $id ]['id'], $values );
							} else {
								// Kept, so the same person listed twice is one
								// row rather than a collision.
								$existing[ $id ] = $repository->insert(
									$values + array(
										'project_id' => (int) $project['id'],
										'member_id'  => $id,
									)
								);
							}
						}
						foreach ( $existing as $id => $row ) {
							if ( ! in_array( $id, $keep, true ) ) {
								$repository->delete( (int) $row['id'] );
							}
						}
						do_action(
							'cliezoo_audit',
							'project_team_changed',
							array(
								'object_type' => 'projects',
								'object_id'   => (int) $project['id'],
							)
						);
						return array( 'team' => $projects()->team( $actor, (int) $project['id'] ) );
					}
				)
				->rest( 'POST', self::ONE . '/team' )
		);

		$registry->add(
			Op::make( 'projects.portal', __( 'What the client sees of this project', 'cliezoo' ) )
				->describe( __( 'Hidden, theirs to read, or theirs to take part in.', 'cliezoo' ) )
				->input(
					array(
						'uid'    => Op::uid(),
						'access' => array(
							'type'     => 'string',
							'required' => true,
							'enum'     => array( 'hidden', 'view', 'edit' ),
						),
					)
				)
				->allow( $may_edit )
				->run(
					static function ( Actor $actor, array $in ) use ( $plugin, $projects ): array {
						$project = $projects()->editable( $actor, (string) $in['uid'] );
						$plugin->service( 'projects' )->repository()->update(
							(int) $project['id'],
							array( 'portal_access' => (string) $in['access'] )
						);
						do_action(
							'cliezoo_audit',
							'project_portal_changed',
							array(
								'object_type' => 'projects',
								'object_id'   => (int) $project['id'],
								'access'      => (string) $in['access'],
							)
						);
						return array( 'portal_access' => (string) $in['access'] );
					}
				)
				->rest( 'POST', self::ONE . '/portal' )
				->with( array( 'ability' => false ) )
		);
	}
}
