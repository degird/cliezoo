<?php
/**
 * The AI platform.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Ai;

use Cliezoo\Core\Actions\ActionRegistry;
use Cliezoo\Core\Actions\Op;
use Cliezoo\Core\BaseModule;
use Cliezoo\Core\Data\Entity;
use Cliezoo\Core\Data\Field;
use Cliezoo\Core\Plugin;
use Cliezoo\Infrastructure\Crypto\Vault;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Settings\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Free ships the platform — the contract a provider implements, the
 * registry of named tasks, the limits, the log and the settings that switch
 * it all off (Blueprint §12) — and everyday writing help in every editor
 * and composer (Writing), which only ever drafts. The workflow-level AI —
 * the assistant, generation, planning, insights — is Cliezoo Pro.
 *
 * Nothing here contacts anybody until a workspace sets up a provider and
 * turns AI on, and both are off by default.
 */
final class AiModule extends BaseModule {

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'ai';
	}

	/**
	 * {@inheritDoc}
	 */
	public function switchable(): bool {
		return true;
	}

	/**
	 * {@inheritDoc}
	 */
	public function entities(): array {
		return array(
			( new Entity(
				'ai_runs',
				array(
					'task'           => Field::text( 60 )->required()->filterable(),
					'member_id'      => Field::int()->filterable(),
					'provider'       => Field::text( 40 )->filterable(),
					// When a fallback chain took over: whose failure it covered.
					'fell_back_from' => Field::text( 40 ),
					'model'          => Field::text( 60 ),
					// Pending: the provider is still writing it (job), and
					// the answer is collected in the background.
					'status'         => Field::enum( array( 'ok', 'failed', 'pending' ) )->default( 'ok' )->filterable(),
					'job'            => Field::text( 80 )->hidden(),
					'error_kind'     => Field::text( 40 ),
					'error_message'  => Field::text( 300 ),
					'input_tokens'   => Field::int()->default( 0 ),
					'output_tokens'  => Field::int()->default( 0 ),
					'cost'           => Field::int()->default( 0 ),
					'estimated'      => Field::bool(),
					'ms'             => Field::int()->default( 0 ),
					// Where it was asked for (the module's editor), and what the
					// person did with the draft: kept it, changed it, dropped it.
					'place'          => Field::text( 40 )->filterable(),
					'outcome'        => Field::enum( array( 'accepted', 'edited', 'discarded' ) )->filterable(),
					'prompt'         => Field::longtext()->hidden(),
					'answer'         => Field::longtext()->hidden(),
				)
			) )->with(
				array(
					'soft_delete'  => false,
					'activity'     => false,
					'permission'   => 'ai',
					'default_sort' => '-created_at',
					'indexes'      => array(
						'task_time' => array( 'task', 'created_at' ),
						'member'    => array( 'member_id', 'created_at' ),
					),
					'label'        => __( 'AI run', 'cliezoo' ),
					'plural_label' => __( 'AI runs', 'cliezoo' ),
				)
			),
		);
	}

	/**
	 * Registers everything.
	 *
	 * @param Plugin $plugin The plugin.
	 * @return void
	 */
	public function register( Plugin $plugin ): void {
		$container = $plugin->container();
		// Filled the first time something asks for them, not on every
		// request: most requests (a blog post, a REST call for somebody
		// else) never reach a provider, and filling them loads every task,
		// translates its labels and reads the saved providers. Asked before
		// `init`, they are filled when `init` runs, as they always were.
		$container->set(
			AdapterRegistry::class,
			static function () use ( $plugin ): AdapterRegistry {
				$adapters = new AdapterRegistry();
				self::when_ready(
					static function () use ( $adapters, $plugin ): void {
						$adapters->add( new Adapters\CoreClient() );
						$adapters->add( new Adapters\Revoye( $plugin ) );
						/**
						 * Registers AI providers (Pro and add-ons add theirs here).
						 *
						 * @param AdapterRegistry $adapters Registry.
						 * @param Plugin          $plugin   Plugin.
						 */
						do_action( 'cliezoo_register_ai_providers', $adapters, $plugin );
					}
				);
				return $adapters;
			}
		);
		$container->set(
			TaskRegistry::class,
			static function () use ( $plugin ): TaskRegistry {
				$tasks = new TaskRegistry();
				self::when_ready(
					static function () use ( $tasks, $plugin ): void {
						self::core_tasks( $tasks );
						/**
						 * Registers AI tasks. A task is the only way to reach a
						 * provider, so a screen can never invent its own prompt.
						 *
						 * @param TaskRegistry $tasks  Registry.
						 * @param Plugin       $plugin Plugin.
						 */
						do_action( 'cliezoo_register_ai_tasks', $tasks, $plugin );
					}
				);
				return $tasks;
			}
		);
		$container->set( Limiter::class, static fn(): Limiter => new Limiter( $plugin ) );
		$container->set( Context::class, static fn(): Context => new Context( $plugin ) );
		$container->set( Router::class, static fn(): Router => new Router( $plugin, $plugin->get( AdapterRegistry::class ) ) );
		$container->set( AiService::class, static fn(): AiService => new AiService( $plugin ) );
		$container->set( Providers::class, static fn(): Providers => new Providers( $plugin ) );

		add_action( 'cliezoo_register_settings', array( $this, 'settings' ) );

		// Answers a provider was still writing when the request ended.
		add_action(
			'cliezoo_every_minute',
			static function () use ( $plugin ): void {
				$plugin->get( AiService::class )->collect();
			}
		);
		// Keys are encrypted on the way in and never returned.
		add_filter(
			'cliezoo_settings_before_save',
			static function ( array $values, string $module ) use ( $plugin ): array {
				if ( 'ai' !== $module || empty( $values['revoye_key'] ) ) {
					return $values;
				}
				$values['revoye_key'] = $plugin->get( Vault::class )->encrypt( (string) $values['revoye_key'], 'ai_key' );
				// A new key is a fresh start for a provider that was refused.
				$plugin->get( Providers::class )->clear( 'revoye' );
				return $values;
			},
			10,
			2
		);

		add_action(
			'cliezoo_register_actions',
			static function ( ActionRegistry $registry ) use ( $plugin ): void {
				self::actions( $registry, $plugin );
			}
		);
	}

	/**
	 * Runs a registry's filling now when `init` has run, or at `init` (20)
	 * when asked earlier: task labels are translated, and translations are
	 * not loaded before `init`.
	 *
	 * @param callable $fill Fills the registry.
	 * @return void
	 */
	private static function when_ready( callable $fill ): void {
		if ( did_action( 'init' ) ) {
			$fill();
			return;
		}
		add_action( 'init', $fill, 20 );
	}

	/**
	 * The tasks Free itself offers: the writing helpers. They draft and
	 * never change a record; turning notes into tasks, reading a message's
	 * tone and the rest of the workflow-level AI are Cliezoo Pro's.
	 *
	 * @param TaskRegistry $tasks Registry.
	 * @return void
	 */
	private static function core_tasks( TaskRegistry $tasks ): void {
		Writing::register( $tasks );
	}

	/**
	 * Settings for the AI module.
	 *
	 * @param Settings $settings Settings.
	 * @return void
	 */
	public function settings( Settings $settings ): void {
		$settings->register(
			'ai',
			array(
				'enabled'                  => array(
					'type'    => 'boolean',
					'default' => false,
				),
				'provider'                 => array(
					'type'      => 'string',
					'maxLength' => 40,
					'default'   => '',
				),
				'revoye_key'               => array(
					'type'      => 'string',
					'maxLength' => 500,
					'default'   => '',
					'secret'    => true,
				),
				'revoye_base'              => array(
					'type'      => 'string',
					'maxLength' => 300,
					'default'   => '',
				),
				'revoye_model'             => array(
					'type'      => 'string',
					'maxLength' => 60,
					'default'   => '',
				),
				// What each provider charges, per million tokens in US
				// dollars, by id: { "revoye": { "in": 0.5, "out": 1.5 } }.
				// Nobody is billed here — this is what the workspace has
				// been told it pays, so the AI log can say what a run cost.
				'prices'                   => array(
					'type'                 => 'object',
					'maxProperties'        => 50,
					'additionalProperties' => array(
						'type'       => 'object',
						'properties' => array(
							'in'  => array(
								'type'    => 'number',
								'minimum' => 0,
								'maximum' => 10000,
							),
							'out' => array(
								'type'    => 'number',
								'minimum' => 0,
								'maximum' => 10000,
							),
						),
					),
					'default'              => array(),
				),
				// What each provider is called here ("Agency Revoye"), by id.
				'labels'                   => array(
					'type'                 => 'object',
					'maxProperties'        => 50,
					'additionalProperties' => array(
						'type'      => 'string',
						'maxLength' => 80,
					),
					'default'              => array(),
				),
				// Keyless providers (WordPress AI) taken off the Providers page.
				'removed'                  => array(
					'type'     => 'array',
					'maxItems' => 50,
					'items'    => array(
						'type'      => 'string',
						'maxLength' => 40,
					),
					'default'  => array(),
				),
				// Off unless chosen: a line saying "Written by AI" goes in
				// with whatever an AI draft puts into a field (§6.43.5).
				'label_ai_content'         => array(
					'type'    => 'boolean',
					'default' => false,
				),
				'tasks_off'                => array(
					'type'     => 'array',
					'maxItems' => 200,
					'items'    => array(
						'type'    => 'string',
						'pattern' => '^[a-z0-9_]{2,60}$',
					),
					'default'  => array(),
				),
				// Parts of the workspace (module ids) where AI is not offered.
				'off_in'                   => array(
					'type'     => 'array',
					'maxItems' => 100,
					'items'    => array(
						'type'    => 'string',
						'pattern' => '^[a-z0-9_-]{2,40}$',
					),
					'default'  => array(),
				),
				'mask_personal_data'       => array(
					'type'    => 'boolean',
					'default' => false,
				),
				'keep_prompts'             => array(
					'type'    => 'boolean',
					'default' => false,
				),
				'limit_per_user_hour'      => array(
					'type'    => 'integer',
					'minimum' => 0,
					'maximum' => 10000,
					'default' => 60,
				),
				'limit_per_workspace_hour' => array(
					'type'    => 'integer',
					'minimum' => 0,
					'maximum' => 100000,
					'default' => 300,
				),
			)
		);
	}

	/**
	 * REST actions.
	 *
	 * @param ActionRegistry $registry Registry.
	 * @param Plugin         $plugin   Plugin.
	 * @return void
	 */
	private static function actions( ActionRegistry $registry, Plugin $plugin ): void {
		$service = static fn(): AiService => $plugin->get( AiService::class );

		$registry->add(
			Op::make( 'ai.tasks', __( 'What AI can do here', 'cliezoo' ) )
				->describe( __( 'The AI tasks this person may run, which depends on what the workspace switched on.', 'cliezoo' ) )
				->allow( static fn( Actor $a ): bool => ! $a->is_guest() )
				->run(
					static function ( Actor $actor ) use ( $plugin, $service ): array {
						// Administrators see every task so they can decide
						// which ones to allow before turning AI on at all.
						$tasks = $actor->is_admin() ? $service()->catalogue( $actor ) : $service()->tasks( $actor );
						return array(
							'enabled'   => $service()->enabled(),
							'tasks'     => TaskRegistry::describe( $tasks ),
							'off'       => array_values( array_map( 'strval', (array) $plugin->settings()->get( 'ai', 'tasks_off', array() ) ) ),
							'off_in'    => array_values( array_map( 'strval', (array) $plugin->settings()->get( 'ai', 'off_in', array() ) ) ),
							// Whether anything can answer: without a provider the
							// buttons say how to connect one instead of failing.
							'ready'     => $service()->enabled() && (bool) $plugin->get( Providers::class )->usable(),
							// What this person can run now; the list above is every
							// task for administrators, so they can choose.
							'runnable'  => array_keys( $service()->tasks( $actor ) ),
							'tones'     => Writing::TONES,
							'admin'     => $actor->allows( 'ai_manage' ),
							// Whoever may set AI up is told what is set up.
							// Tying this to WordPress administrators alone
							// left a role with ai_manage reading an empty
							// list as "no provider is set up yet" over a
							// workspace that has one.
							'providers' => $actor->is_admin() || $actor->allows( 'ai_manage' ) ? self::described( $plugin ) : array(),
							// Whether what an AI draft puts in says so.
							'label_ai'  => (bool) $plugin->settings()->get( 'ai', 'label_ai_content', false ),
						);
					}
				)
				->rest( 'GET', '/ai/tasks' )
				->readonly()
		);

		$registry->add(
			Op::make( 'ai.run', __( 'Run an AI task', 'cliezoo' ) )
				->describe( __( 'Runs one of the registered AI tasks over text, or over a record you can see.', 'cliezoo' ) )
				->input(
					array(
						'task'        => array(
							'type'     => 'string',
							'pattern'  => '^[a-z0-9_]{2,60}$',
							'required' => true,
						),
						'text'        => array(
							'type'      => 'string',
							'maxLength' => 50000,
						),
						'object_type' => array(
							'type'    => 'string',
							'pattern' => '^[a-z_]{2,40}$',
						),
						'object'      => Op::uid( false ),
						// What a screen says the task is about (a report and its
						// dates), for tasks whose material is gathered on the
						// server (cliezoo_ai_task_context). Read by the task's
						// own code, never sent on as it is.
						'about'       => array(
							'type' => 'object',
						),
						// What the person adds: what to write, a tone, a language.
						'prompt'      => array(
							'type'      => 'string',
							'maxLength' => 2000,
						),
						'tone'        => array(
							'type' => 'string',
							'enum' => Writing::TONES,
						),
						'language'    => array(
							'type'      => 'string',
							'maxLength' => 40,
						),
						// Which part of the workspace asked (a module id).
						'place'       => array(
							'type'    => 'string',
							'pattern' => '^[a-z0-9_-]{2,40}$',
						),
						'provider'    => array(
							'type'      => 'string',
							'maxLength' => 40,
						),
						'model'       => array(
							'type'      => 'string',
							'maxLength' => 60,
						),
						// "Continue": what the answer said before it ran out
						// of room, so the next part follows on from it.
						'so_far'      => array(
							'type'      => 'string',
							'maxLength' => 50000,
						),
					)
				)
				->allow( static fn( Actor $a ): bool => ! $a->is_guest() )
				->run( static fn( Actor $a, array $in ) => $service()->run( $a, (string) $in['task'], $in ) )
				->rest( 'POST', '/ai/run' )
				->with( array( 'mcp' => null ) )
		);

		$registry->add(
			Op::make( 'ai.outcome', __( 'Say what became of an AI draft', 'cliezoo' ) )
				->describe( __( 'Records whether the person kept an AI draft as it was, changed it, or threw it away, for the AI log.', 'cliezoo' ) )
				->input(
					array(
						'uid'     => Op::uid(),
						'outcome' => array(
							'type'     => 'string',
							'enum'     => array( 'accepted', 'edited', 'discarded' ),
							'required' => true,
						),
					)
				)
				->allow( static fn( Actor $a ): bool => ! $a->is_guest() && $a->member_id > 0 )
				->run( static fn( Actor $a, array $in ) => $service()->outcome( $a, (string) $in['uid'], (string) $in['outcome'] ) )
				->rest( 'POST', '/ai/runs/(?P<uid>[0-9A-HJKMNP-TV-Z]{26})/outcome' )
				->with( array( 'mcp' => null ) )
		);

		$registry->add(
			Op::make( 'ai.answer', __( 'An AI answer that was finished later', 'cliezoo' ) )
				->describe( __( 'A run the provider was still writing when the request ended: where it stands, and its answer once there is one. Only for the person who asked.', 'cliezoo' ) )
				->input( array( 'uid' => Op::uid() ) )
				->allow( static fn( Actor $a ): bool => ! $a->is_guest() && $a->member_id > 0 )
				->run( static fn( Actor $a, array $in ) => $service()->answer( $a, (string) $in['uid'] ) )
				->rest( 'GET', '/ai/runs/(?P<uid>[0-9A-HJKMNP-TV-Z]{26})' )
				->readonly()
				->with( array( 'mcp' => null ) )
		);

		$registry->add(
			Op::make( 'ai.runs', __( 'The AI log', 'cliezoo' ) )
				->describe( __( 'The latest AI runs: who, when, which helper, where, which provider and model, tokens, and whether the draft was kept, changed or dropped.', 'cliezoo' ) )
				->input(
					array(
						'limit' => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 200,
							'default' => 50,
						),
					)
				)
				->allow( static fn( Actor $a ): bool => $a->is_admin() || $a->allows( 'ai_usage' ) )
				->run( static fn( Actor $a, array $in ) => $service()->runs( (int) ( $in['limit'] ?? 50 ) ) )
				->rest( 'GET', '/ai/runs' )
				->readonly()
		);

		$registry->add(
			Op::make( 'ai.usage', __( 'AI usage', 'cliezoo' ) )
				->input(
					array(
						'days' => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 365,
							'default' => 30,
						),
					)
				)
				->allow( static fn( Actor $a ): bool => $a->is_admin() )
				->run( static fn( Actor $a, array $in ) => $service()->usage( (int) ( $in['days'] ?? 30 ) ) )
				->rest( 'GET', '/ai/usage' )
				->readonly()
		);

		self::provider_actions( $registry, $plugin );
	}

	/**
	 * The providers for the "is anything set up" answers: as registered,
	 * with one taken off the Providers page counted as not available.
	 *
	 * @param Plugin $plugin Plugin.
	 * @return array<int, array<string, mixed>>
	 */
	private static function described( Plugin $plugin ): array {
		$usable = $plugin->get( Providers::class )->usable();
		return array_map(
			static function ( array $one ) use ( $usable ): array {
				$one['available'] = isset( $usable[ $one['id'] ] );
				return $one;
			},
			$plugin->get( AdapterRegistry::class )->describe()
		);
	}

	/**
	 * Settings → AI → Providers (Blueprint §13.7). Only the people who
	 * configure AI reach these; a key sent here is used or encrypted and
	 * never comes back, and none of them is offered to outside agents.
	 *
	 * @param ActionRegistry $registry Registry.
	 * @param Plugin         $plugin   Plugin.
	 * @return void
	 */
	private static function provider_actions( ActionRegistry $registry, Plugin $plugin ): void {
		$providers = static fn(): Providers => $plugin->get( Providers::class );
		$manages   = static fn( Actor $a ): bool => $a->is_admin() || $a->allows( 'ai_manage' );
		$private   = array(
			'mcp'     => null,
			'ability' => false,
		);
		$id        = array(
			'type'     => 'string',
			'pattern'  => '^[A-Za-z0-9_-]{2,40}$',
			'required' => true,
		);
		$key       = array(
			'type'      => 'string',
			'maxLength' => 500,
		);
		$route     = '/ai/providers/(?P<id>[A-Za-z0-9_-]{2,40})';
		// Model names run long on gateways ("vendor/family-size-date").
		$model = array(
			'type'      => 'string',
			'maxLength' => 120,
		);
		$base  = array(
			'type'      => 'string',
			'maxLength' => 300,
		);

		$uses = static fn( Actor $a ): bool => $a->is_staff() && ! $a->is_client() && $a->allows( 'ai_use' );
		$registry->add(
			Op::make( 'ai.mine', __( 'Which AI answers me', 'cliezoo' ) )
				->allow( $uses )
				->run( static fn(): array => $providers()->mine() )
				->rest( 'GET', '/ai/mine' )
				->readonly()
				->with( $private )
		);
		$registry->add(
			Op::make( 'ai.mine.save', __( 'Choose which AI answers me', 'cliezoo' ) )
				->input( array( 'provider' => Op::str( 60 ) ) )
				->allow( $uses )
				->run( static fn( Actor $a, array $in ): array => $providers()->choose( $a, (string) ( $in['provider'] ?? '' ) ) )
				->rest( 'POST', '/ai/mine' )
				->with( $private )
		);

		$registry->add(
			Op::make( 'ai.providers', __( 'AI providers', 'cliezoo' ) )
				->describe( __( 'The AI providers connected to this workspace, which one is the default, this month\'s use, and any that need attention.', 'cliezoo' ) )
				->allow( $manages )
				->run(
					static fn(): array => array(
						'providers' => $providers()->all(),
						'types'     => $providers()->types(),
					)
				)
				->rest( 'GET', '/ai/providers' )
				->readonly()
				->with( $private )
		);

		$registry->add(
			Op::make( 'ai.providers.save', __( 'Add or edit an AI provider', 'cliezoo' ) )
				->input(
					array(
						'id'        => $id,
						'label'     => array(
							'type'      => 'string',
							'maxLength' => 80,
						),
						'model'     => $model,
						'base'      => $base,
						'key'       => $key,
						// What an add-on's kind of provider keeps beside
						// these (a budget, lane settings); it checks them.
						'extra'     => array(
							'type'          => 'object',
							'maxProperties' => 20,
						),
						// What the workspace pays, per million tokens in US
						// dollars, so the AI log can say what a run cost.
						'price_in'  => array(
							'type'    => 'number',
							'minimum' => 0,
							'maximum' => 10000,
						),
						'price_out' => array(
							'type'    => 'number',
							'minimum' => 0,
							'maximum' => 10000,
						),
						'default'   => array( 'type' => 'boolean' ),
					)
				)
				->allow( $manages )
				->run( static fn( Actor $a, array $in ): array => $providers()->save( (string) $in['id'], $in ) )
				->rest( 'POST', $route )
				->with( $private )
		);

		$registry->add(
			Op::make( 'ai.providers.delete', __( 'Remove an AI provider', 'cliezoo' ) )
				->input( array( 'id' => $id ) )
				->allow( $manages )
				->run( static fn( Actor $a, array $in ): array => $providers()->remove( (string) $in['id'] ) )
				->rest( 'DELETE', $route )
				->with( $private + array( 'destructive' => true ) )
		);

		$registry->add(
			Op::make( 'ai.providers.default', __( 'Make an AI provider the default', 'cliezoo' ) )
				->input( array( 'id' => $id ) )
				->allow( $manages )
				->run( static fn( Actor $a, array $in ): array => $providers()->make_default( (string) $in['id'] ) )
				->rest( 'POST', $route . '/default' )
				->with( $private )
		);

		$registry->add(
			Op::make( 'ai.providers.test', __( 'Test an AI provider', 'cliezoo' ) )
				->describe( __( 'Sends "Reply with the single word: ok" (at most 8 tokens) and reports what came back and how long it took.', 'cliezoo' ) )
				->input(
					array(
						'id'    => $id,
						'key'   => $key,
						'model' => $model,
						// For a provider not added yet: where it is.
						'base'  => $base,
					)
				)
				->allow( $manages )
				->run(
					static function ( Actor $a, array $in ) use ( $plugin, $providers ): array {
						$id    = (string) $in['id'];
						$typed = trim( (string) ( $in['key'] ?? '' ) );
						// A model typed in the dialog and not saved is not the
						// saved provider either: its failure flagged the saved
						// one as offering a model no longer, and its success
						// cleared a real flag (G-0405).
						$asked = trim( (string) ( $in['model'] ?? '' ) );
						$saved = $providers()->is_kind( $id ) ? '' : (string) ( $providers()->one( $id )['model'] ?? '' );
						$apart = '' !== $typed || $providers()->is_kind( $id ) || ( '' !== $asked && $asked !== $saved );
						return $plugin->get( AiService::class )->test(
							$a,
							$providers()->with_key(
								$id,
								$typed,
								array(
									'model' => (string) ( $in['model'] ?? '' ),
									'base'  => (string) ( $in['base'] ?? '' ),
								)
							),
							(string) ( $in['model'] ?? '' ),
							// A failure while adding, or with a key or model
							// not saved, says nothing about anything saved.
							$apart
						);
					}
				)
				->rest( 'POST', $route . '/test' )
				->with( $private )
		);

		$registry->add(
			Op::make( 'ai.providers.models', __( 'Load an AI provider\'s models', 'cliezoo' ) )
				->describe( __( 'The models this account can use, from the provider when it lists them.', 'cliezoo' ) )
				// POST, not GET: a typed key travels in the body, never in an address.
				->input(
					array(
						'id'   => $id,
						'key'  => $key,
						'base' => $base,
					)
				)
				->allow( $manages )
				->run( static fn( Actor $a, array $in ): array => $providers()->models( (string) $in['id'], trim( (string) ( $in['key'] ?? '' ) ), array( 'base' => (string) ( $in['base'] ?? '' ) ) ) )
				->rest( 'POST', $route . '/models' )
				->with( $private )
		);
	}
}
