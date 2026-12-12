<?php
/**
 * Everything about a form that is not a field changing.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Forms;

use Cliezoo\Core\Actions\ActionRegistry;
use Cliezoo\Core\Actions\Op;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Records\PublicLinks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Opening a form, closing it, and reading what came back.
 *
 * Filling one in is not here. That carries no session, so it is a plain route
 * in FormPage: the action layer refuses a guest by design, and that is a design
 * worth keeping.
 */
final class FormActions {

	/**
	 * The route for one form.
	 */
	private const ONE = '/forms/(?P<uid>[0-9A-HJKMNP-TV-Z]{26})';

	/**
	 * Registers them.
	 *
	 * @param ActionRegistry $registry Registry.
	 * @param Plugin         $plugin   Plugin.
	 * @return void
	 */
	public static function register( ActionRegistry $registry, Plugin $plugin ): void {
		$forms   = static fn(): Forms => $plugin->get( Forms::class );
		$answers = static fn(): FormAnswers => $plugin->get( FormAnswers::class );
		$reader  = static fn( Actor $actor ): bool =>
			$actor->is_staff() && 'none' !== $actor->scope( 'forms' );
		$writer  = static fn( Actor $actor ): bool =>
			$actor->is_staff() && $actor->can_write() && 'none' !== $actor->scope( 'forms' );

		$registry->add(
			Op::make( 'forms.open', __( 'Open a form for answers', 'cliezoo' ) )
				->describe(
					__(
						'Opens the form and hands back the address to put it on. One address kept rather than a new one each time, so a link somebody bookmarked or a studio printed on a card keeps working.',
						'cliezoo'
					)
				)
				->input( array( 'uid' => Op::uid() ) )
				->allow( $writer )
				->run(
					static fn( Actor $actor, array $in ): array => $forms()->set_open( $actor, (string) $in['uid'], true )
				)
				->rest( 'POST', self::ONE . '/open' )
		);

		$registry->add(
			Op::make( 'forms.close', __( 'Stop taking answers', 'cliezoo' ) )
				->describe(
					__( 'Stops the form taking answers. The link stays where it is and says plainly that it has closed, rather than going dead.', 'cliezoo' )
				)
				->input( array( 'uid' => Op::uid() ) )
				->allow( $writer )
				->run(
					static fn( Actor $actor, array $in ): array => $forms()->set_open( $actor, (string) $in['uid'], false )
				)
				->rest( 'POST', self::ONE . '/close' )
		);

		$registry->add(
			Op::make( 'forms.link', __( 'The address a form is answered on', 'cliezoo' ) )
				->describe( __( 'The public address of a form, made the first time it is asked for.', 'cliezoo' ) )
				->input( array( 'uid' => Op::uid() ) )
				// A client too, for a questionnaire sent to them: the portal
				// lists it, and a list of things nobody can open is a list
				// of nothing. Which forms a client can load at all — their
				// own questionnaires, while open — is the scope's decision.
				->allow( static fn( Actor $actor ): bool => $reader( $actor ) || $actor->is_client() )
				->run(
					static function ( Actor $actor, array $in ) use ( $plugin, $forms ): array {
						$row = (array) $plugin->service( 'forms' )->load( $actor, (string) $in['uid'] );
						if ( $actor->is_client() ) {
							// Only ever the link that already exists: a
							// client reads an address, and never makes one.
							$token = 'questionnaire' === (string) $row['kind'] && 'open' === (string) $row['status']
								? $plugin->get( PublicLinks::class )->published_token( 'forms', (string) $row['uid'], 'answers' )
								: '';
							// And when their company last answered it, so the
							// page can say so rather than ask again as if it
							// never had.
							$last = $plugin->service( 'form_answers' )->repository()->where(
								array(
									'form_id'   => (int) $row['id'],
									'client_id' => (int) $actor->active_client_id,
								),
								'-submitted_at',
								1
							);
							return array(
								'url'         => '' !== $token ? PublicLinks::url( 'answers', $token ) : '',
								'answered_at' => $last ? gmdate( 'c', (int) strtotime( (string) $last[0]['submitted_at'] . ' UTC' ) ) : null,
							);
						}
						return array( 'url' => $forms()->link( $actor, $row ) );
					}
				)
				->rest( 'GET', self::ONE . '/link' )
				->readonly()
		);

		$registry->add(
			Op::make( 'forms.types', __( 'The questions a form can ask', 'cliezoo' ) )
				->describe(
					__( 'Every question type this site can draw, so the builder offers exactly what the public page can render and nothing else.', 'cliezoo' )
				)
				->allow( $reader )
				->run(
					static fn( Actor $actor, array $in ): array => array(
						'types' => array_map(
							static fn( string $id, array $about ): array => array(
								'id'      => $id,
								'label'   => (string) $about['label'],
								'options' => ! empty( $about['options'] ),
								'asks'    => false !== ( $about['asks'] ?? true ),
							),
							array_keys( FormsModule::types() ),
							array_values( FormsModule::types() )
						),
						'makes' => array_map(
							static fn( string $id, string $label ): array => array(
								'id'    => $id,
								'label' => $label,
							),
							array_keys( FormsModule::makes() ),
							array_values( FormsModule::makes() )
						),
					)
				)
				->rest( 'GET', '/forms/question-types' )
				->readonly()
		);

		$templates = static fn(): FormTemplates => $plugin->get( FormTemplates::class );
		$registry->add(
			Op::make( 'forms.templates', __( 'Form templates', 'cliezoo' ) )
				->describe( __( 'The forms a new one can start from: the ones that come with Cliezoo, then the team\'s own.', 'cliezoo' ) )
				->allow( $reader )
				->run( static fn(): array => $templates()->templates() )
				->rest( 'GET', '/forms/templates' )
				->readonly()
		);
		$registry->add(
			Op::make( 'forms.from_template', __( 'New form from a template', 'cliezoo' ) )
				->input(
					array(
						'template' => Op::str( 60, true ),
						'name'     => Op::str( 200 ),
						'client'   => Op::uid( false ),
						'contact'  => Op::uid( false ),
						'project'  => Op::uid( false ),
					)
				)
				->allow( $writer )
				->run( static fn( Actor $actor, array $in ): array => $templates()->start( $actor, (string) $in['template'], $in ) )
				->rest( 'POST', '/forms/from-template' )
		);
		$registry->add(
			Op::make( 'forms.save_as_template', __( 'Save a form as a template', 'cliezoo' ) )
				->input(
					array(
						'uid'      => Op::uid(),
						'name'     => Op::str( 190 ),
						'category' => Op::str( 80 ),
					)
				)
				->allow( static fn( Actor $actor ): bool => $actor->is_staff() && $actor->can_write() && ( $actor->is_admin() || $actor->allows( 'templates_manage' ) ) )
				->run( static fn( Actor $actor, array $in ): array => $templates()->save( $actor, (string) $in['uid'], (string) ( $in['name'] ?? '' ), (string) ( $in['category'] ?? '' ) ) )
				->rest( 'POST', self::ONE . '/save-as-template' )
		);

		$registry->add(
			Op::make( 'form_answers.reviewed', __( 'Mark answers as read', 'cliezoo' ) )
				->describe(
					__( 'Says somebody has read these answers, so a shared inbox of enquiries does not get worked twice.', 'cliezoo' )
				)
				->input( array( 'uid' => Op::uid() ) )
				->allow( $writer )
				->run(
					static fn( Actor $actor, array $in ): array => $answers()->reviewed( $actor, (string) $in['uid'] )
				)
				->rest( 'POST', '/form-answers/(?P<uid>[0-9A-HJKMNP-TV-Z]{26})/read' )
		);

		$registry->add(
			Op::make( 'forms.export_answers', __( 'A form’s answers as a spreadsheet', 'cliezoo' ) )
				->describe(
					__( 'Every answer to one form as CSV, a column per question, matched by the question rather than its wording. Only answers the reader may see.', 'cliezoo' )
				)
				->input( array( 'uid' => Op::uid() ) )
				->allow( static fn( Actor $actor ): bool => $actor->is_staff() )
				->run( static fn( Actor $actor, array $in ): array => $answers()->export( $actor, (string) $in['uid'] ) )
				->rest( 'GET', self::ONE . '/answers.csv' )
				->readonly()
		);

		$registry->add(
			Op::make( 'forms.consents', __( 'Who agreed to what on a form', 'cliezoo' ) )
				->describe(
					__( 'The consent register: every agreement given on any form — who, their address, the words they agreed to as they were asked, the form and when — newest first, with the same as CSV. Only answers the reader may see.', 'cliezoo' )
				)
				->input( array() )
				->allow( static fn( Actor $actor ): bool => $actor->is_staff() )
				->run( static fn( Actor $actor ): array => $answers()->consents( $actor ) )
				->rest( 'GET', '/forms/consents' )
				->readonly()
		);
	}
}
