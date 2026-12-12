<?php
/**
 * A sale being worked on: what it is worth, where it has got to, and when.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Deals;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Actions\ActionRegistry;
use Cliezoo\Core\BaseModule;
use Cliezoo\Core\Data\Entity;
use Cliezoo\Core\Data\Field;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Dashboard\Metrics;
use Cliezoo\Platform\Invoices\MoneyHealth;
use Cliezoo\Platform\Money\Currencies;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML (decision record 0002).

/**
 * A deal is a number with a date on it, and both have to be somebody's.
 *
 * The reason to keep deals at all is one question: what is likely to arrive,
 * and when. Both competitors answer it with a list of amounts somebody typed
 * and a stage somebody dragged, which is why neither total can be believed —
 * a deal at 90% in a stage called "proposal sent" is 90% because a person
 * felt optimistic on a Tuesday.
 *
 * So here the likelihood belongs to the stage rather than to the mood: every
 * stage of every pipeline carries its own probability, a deal takes the
 * stage's unless somebody deliberately overrides it, and what a deal is
 * expected to bring in is arithmetic done on the way in to every write rather
 * than a third number that can disagree with the first two. A deal that was
 * lost is expected to bring in nothing, which sounds obvious and is exactly
 * what a forecast built from typed numbers gets wrong.
 *
 * Pipelines are unlimited and their stages are a studio's own, because a
 * studio selling three-month rebrands and a studio selling logos do not have
 * the same conversation. Nothing here is capped: Free has no count limits.
 *
 * What is deliberately absent: a forecast view with categories, cross-pipeline
 * analytics, AI win probability, and the automatic chain that fires when a
 * deal is won. Those are Cliezoo Pro's, and they are named as Pro on the
 * screens through badge slots rather than shown and refused.
 */
final class DealsModule extends BaseModule {

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'deals';
	}

	/**
	 * {@inheritDoc}
	 */
	public function dependencies(): array {
		return array( 'clients', 'catalogue' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function switchable(): bool {
		return true;
	}

	/**
	 * What a deal can be: open, or one of three kinds of over.
	 *
	 * Lost and abandoned are kept apart because they are different facts. A
	 * lost deal was answered — somebody else got it, or the budget went. An
	 * abandoned one went quiet, which is a fact about this studio's following
	 * up rather than about the client's decision, and a win rate that counts
	 * them as losses hides that.
	 *
	 * @return array<int, string>
	 */
	public static function statuses(): array {
		return array( 'open', 'won', 'lost', 'abandoned' );
	}

	/**
	 * What a stage means when a deal reaches it.
	 *
	 * @return array<int, string>
	 */
	public static function kinds(): array {
		return array( 'open', 'won', 'lost' );
	}

	/**
	 * How urgent it is.
	 *
	 * @return array<int, string>
	 */
	public static function priorities(): array {
		return array( 'low', 'normal', 'high' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function entities(): array {
		return array(
			( new Entity(
				'pipelines',
				array(
					'name'        => Field::text( 120 )->required()->searchable()->sortable()->label( __( 'Name', 'cliezoo' ) ),
					'description' => Field::longtext()->label( __( 'What it is for', 'cliezoo' ) ),
					// The one a new deal lands in when nobody said. Kept as
					// a flag rather than a setting so switching it is one
					// press on the pipeline itself.
					'is_default'  => Field::bool()->filterable()->label( __( 'Where new deals go', 'cliezoo' ) ),
					'position'    => Field::int()->default( 0 )->sortable(),
				)
			) )->with(
				array(
					'permission'    => 'deals',
					'searchable'    => true,
					'title_field'   => 'name',
					'default_sort'  => 'position',
					'label'         => __( 'Pipeline', 'cliezoo' ),
					'plural_label'  => __( 'Pipelines', 'cliezoo' ),
					'create_toggle' => 'pipelines_manage',
				)
			),
			( new Entity(
				'pipeline_stages',
				array(
					'pipeline_id' => Field::ref( 'pipelines' )->required()->filterable()->label( __( 'Pipeline', 'cliezoo' ) ),
					'name'        => Field::text( 120 )->required()->searchable()->label( __( 'Name', 'cliezoo' ) ),
					// The whole point of the stage. A studio that knows two
					// in five proposals close puts 40 here once, rather than
					// every deal in that stage being guessed at separately.
					'probability' => Field::int()->default( 0 )->range( 0, 100 )->label( __( 'How often these close', 'cliezoo' ) ),
					// Which end of the pipeline this is. Reaching a won or
					// lost stage is what closes a deal, so the board and the
					// record cannot disagree about whether it is over.
					'kind'        => Field::enum( self::kinds() )->default( 'open' )->filterable()->label( __( 'What it means', 'cliezoo' ) ),
					'color'       => Field::color()->label( __( 'Colour', 'cliezoo' ) ),
					'position'    => Field::int()->default( 0 )->sortable(),
					// After how long in this stage a deal has gone stale.
					// Per stage, because a week in "waiting to hear" is
					// normal and a week in "about to sign" is not.
					'stale_after' => Field::int()->default( 0 )->label( __( 'Stale after (days)', 'cliezoo' ) ),
				)
			) )->with(
				array(
					'permission'    => 'deals',
					'parent'        => array( 'pipelines', 'pipeline_id' ),
					'title_field'   => 'name',
					'default_sort'  => 'position',
					'soft_delete'   => false,
					'indexes'       => array(
						'pipeline' => array( 'pipeline_id', 'position' ),
					),
					'label'         => __( 'Stage', 'cliezoo' ),
					'plural_label'  => __( 'Stages', 'cliezoo' ),
					'create_toggle' => 'pipelines_manage',
				)
			),
			( new Entity(
				'deals',
				array(
					'name'            => Field::text( 190 )->required()->searchable()->sortable()->label( __( 'Name', 'cliezoo' ) ),
					'description'     => Field::longtext()->searchable()->label( __( 'What it is', 'cliezoo' ) ),
					'type'            => Field::listed( 'deal_type' )->filterable()->label( __( 'Kind of work', 'cliezoo' ) ),

					// Who it is with. A deal can be against a lead that is
					// not a client yet, which is the whole point of keeping
					// leads apart from clients.
					'client_id'       => Field::ref( 'clients' )->filterable()->label( __( 'Client', 'cliezoo' ) ),
					'contact_id'      => Field::ref( 'contacts' )->filterable()->label( __( 'Contact', 'cliezoo' ) ),
					'lead_id'         => Field::ref( 'leads' )->filterable()->label( __( 'Came from', 'cliezoo' ) ),
					'project_id'      => Field::ref( 'projects' )->readonly()->filterable()->label( __( 'Became', 'cliezoo' ) ),

					// Where it has got to.
					// Not required of whoever is writing the deal down, and
					// required of the deal: a pipeline and a stage are filled
					// in from the workspace's default when nobody said, and
					// the record is refused if there is no pipeline at all.
					// Asking for them up front would mean a studio could not
					// jot a deal down from a phone call.
					'pipeline_id'     => Field::ref( 'pipelines' )->filterable()->label( __( 'Pipeline', 'cliezoo' ) ),
					'stage_id'        => Field::ref( 'pipeline_stages' )->filterable()->label( __( 'Stage', 'cliezoo' ) ),
					'status'          => Field::enum( self::statuses() )->default( 'open' )->filterable()->sortable()->label( __( 'Status', 'cliezoo' ) ),

					// What it is worth, and what that is worth allowing for
					// the chance of it happening.
					'currency'        => Field::currency()->filterable(),
					'value'           => Field::money()->in( 'currency' )->sortable()->label( __( 'Value', 'cliezoo' ) ),
					'probability'     => Field::int()->range( 0, 100 )->filterable()->sortable()->label( __( 'Chance (%)', 'cliezoo' ) ),
					// Whether the chance above was set by hand. Without this
					// a deal moved to another stage could never pick the
					// stage's number back up, or would forget an override
					// somebody made on purpose.
					'probability_set' => Field::bool()->label( __( 'Chance set by hand', 'cliezoo' ) ),
					'expected_value'  => Field::money()->readonly()->in( 'currency' )->sortable()->label( __( 'Expected', 'cliezoo' ) ),
					// What is being sold, when the deal says: its products
					// add up to this, and less the deal's discount they are
					// its value. Empty on a deal with no products, whose value
					// is the number somebody typed.
					'line_count'      => Field::int()->readonly()->default( 0 )->label( __( 'Products', 'cliezoo' ) ),
					'items_total'     => Field::money()->readonly()->in( 'currency' )->label( __( 'Total items', 'cliezoo' ) ),
					'discount_type'   => Field::enum( array( 'percent', 'fixed' ) )->label( __( 'Discount type', 'cliezoo' ) ),
					'discount_value'  => Field::decimal( 4 )->label( __( 'Discount', 'cliezoo' ) ),
					'discount_total'  => Field::money()->readonly()->in( 'currency' )->label( __( 'Total discount', 'cliezoo' ) ),
					// A deal somebody is prepared to stand behind this
					// month. Kept apart from the probability because they
					// answer different questions: one is arithmetic, the
					// other is a person putting their name to it.
					'is_committed'    => Field::bool()->filterable()->label( __( 'Committed', 'cliezoo' ) ),

					'priority'        => Field::enum( self::priorities() )->default( 'normal' )->filterable()->label( __( 'Priority', 'cliezoo' ) ),
					// The same editable list leads use, so "where does our
					// work come from" can be asked across both.
					'source'          => Field::listed( 'lead_source' )->filterable()->label( __( 'Source', 'cliezoo' ) ),

					'expected_close'  => Field::date()->filterable()->sortable()->label( __( 'Expected close', 'cliezoo' ) ),
					'closed_on'       => Field::date()->readonly()->filterable()->sortable()->label( __( 'Closed', 'cliezoo' ) ),
					'next_step'       => Field::text( 190 )->label( __( 'Next step', 'cliezoo' ) ),
					'next_step_on'    => Field::date()->filterable()->sortable()->label( __( 'Next step due', 'cliezoo' ) ),

					'owner_id'        => Field::ref( 'members' )->filterable()->label( __( 'Owner', 'cliezoo' ) ),
					'lost_reason'     => Field::text( 190 )->label( __( 'Why it was lost', 'cliezoo' ) ),
					'competitor'      => Field::text( 120 )->searchable()->label( __( 'Lost to', 'cliezoo' ) ),

					'tags'            => Field::json()->label( __( 'Tags', 'cliezoo' ) ),
					'last_touch_at'   => Field::datetime()->filterable()->sortable()->label( __( 'Last moved', 'cliezoo' ) ),
				)
			) )->with(
				array(
					'permission'    => 'deals',
					'owner_field'   => 'owner_id',
					'client_field'  => 'client_id',
					'series'        => 'DEAL',
					'searchable'    => true,
					'custom_fields' => true,
					'title_field'   => 'name',
					'default_sort'  => '-created_at',
					'path'          => 'deals/{uid}',
					'icon'          => 'trending-up',
					'indexes'       => array(
						'board'   => array( 'pipeline_id', 'stage_id', 'status' ),
						'owner'   => array( 'owner_id', 'status' ),
						'client'  => array( 'client_id', 'status' ),
						'closing' => array( 'status', 'expected_close' ),
						'stale'   => array( 'status', 'last_touch_at' ),
					),
					'fulltext'      => array(
						'search' => array( 'name', 'description', 'competitor' ),
					),
					'label'         => __( 'Deal', 'cliezoo' ),
					'plural_label'  => __( 'Deals', 'cliezoo' ),
					// Made by whoever works the deals area, as clients and
					// leads are: "deals_create" was a toggle no role had or
					// could be given, so only an owner could make a deal.
				)
			),
			// What a deal sells, line by line, the way an invoice lists it —
			// so the invoice made from a won deal is these lines rather than
			// the same lines typed again.
			( new Entity(
				'deal_lines',
				array(
					'deal_id'        => Field::ref( 'deals' )->required()->filterable(),
					// Where it came from, when it came from the catalogue.
					// A reference for reports; the price is the line's own.
					'product_id'     => Field::ref( 'products' )->filterable()->label( __( 'Catalogue item', 'cliezoo' ) ),
					'title'          => Field::text( 200 )->required()->searchable()->label( __( 'Item', 'cliezoo' ) ),
					'description'    => Field::longtext()->searchable(),
					// Neither below nothing, as on an invoice's line (G-0263): a negative
					// line was kept and quietly counted as 0. Money off is a discount.
					'quantity'       => Field::decimal( 3 )->default( 1 )->range( 0 )->label( __( 'Quantity', 'cliezoo' ) ),
					'unit'           => Field::listed( 'unit_of_measure' )->label( __( 'Unit', 'cliezoo' ) ),
					// The deal's currency, copied so a line says what it is
					// worth without being read with its deal.
					'currency'       => Field::currency(),
					'rate'           => Field::money()->in( 'currency' )->range( 0 )->label( __( 'Rate', 'cliezoo' ) ),
					'discount_type'  => Field::enum( array( 'percent', 'fixed' ) )->label( __( 'Discount type', 'cliezoo' ) ),
					'discount_value' => Field::decimal( 4 )->label( __( 'Discount', 'cliezoo' ) ),
					'amount'         => Field::money()->readonly()->in( 'currency' )->label( __( 'Amount', 'cliezoo' ) ),
					'position'       => Field::int()->sortable(),
				)
			) )->with(
				array(
					'permission'   => 'deals',
					'parent'       => array( 'deals', 'deal_id' ),
					'title_field'  => 'title',
					'default_sort' => 'position',
					'soft_delete'  => false,
					'indexes'      => array(
						'deal'    => array( 'deal_id', 'position' ),
						'product' => array( 'product_id' ),
					),
					'label'        => __( 'Product', 'cliezoo' ),
					'plural_label' => __( 'Products', 'cliezoo' ),
				)
			),
		);
	}

	/**
	 * What a workspace can set about its deals.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function settings(): array {
		return array(
			// After how many days without a move a deal is stale, where the
			// stage does not say. Nought turns it off.
			'stale_after_days' => array(
				'type'    => 'integer',
				'default' => 21,
			),
			// Whether a deal moved into a won stage may be turned into a
			// project with one press. On by default: the alternative is
			// typing the job out again from the deal that sold it.
			'offer_project'    => array(
				'type'    => 'boolean',
				'default' => true,
			),
		);
	}

	/**
	 * Registers the service, its lists, settings, rules and actions.
	 *
	 * @param Plugin $plugin The plugin.
	 * @return void
	 */
	public function register( Plugin $plugin ): void {
		$plugin->container()->set( Deals::class, static fn(): Deals => new Deals( $plugin ) );

		// A deal that has gone quiet is told to whoever owns it, each morning
		// it is still quiet, once for each quiet spell.
		add_action(
			'cliezoo_every_day',
			static function () use ( $plugin ): void {
				if ( $plugin->container()->has( \Cliezoo\Platform\Notifications\Notifier::class ) ) {
					$plugin->get( Deals::class )->alert_stale();
					$plugin->get( Deals::class )->alert_follow_ups();
				}
			}
		);

		add_filter( 'cliezoo_lists', array( Lists::class, 'declare_lists' ) );
		// Deal lines are sold in units, as invoice lines are.
		add_filter( 'cliezoo_lists', array( \Cliezoo\Platform\Invoices\Lists::class, 'units' ) );

		add_action(
			'cliezoo_register_settings',
			static function ( \Cliezoo\Platform\Settings\Settings $settings ): void {
				$settings->register( 'deals', self::settings() );
			}
		);

		// A workspace with no pipeline cannot have a deal, so the first one
		// is seeded — with stages a studio will recognise and can rename,
		// rather than an empty board and a question.
		add_action(
			'cliezoo_migrated',
			static function () use ( $plugin ): void {
				$plugin->get( Deals::class )->seed_first_pipeline();
			},
			30
		);

		// Everything a deal works out about itself, in one place and at the
		// way in to every write: which pipeline its stage belongs to, what
		// the stage says its chances are, what that makes it worth, and
		// whether reaching this stage means it is over.
		add_filter(
			'cliezoo_record_before_save',
			static function ( array $data, Entity $entity, array $input, ?array $existing ) use ( $plugin ): array {
				if ( 'deals' !== $entity->name ) {
					return $data;
				}
				return $plugin->get( Deals::class )->work_out( $data, $input, $existing );
			},
			10,
			4
		);

		// A line copies its deal's currency, and a deal adds its lines up
		// whenever one changes — the value on the board is what the products
		// come to, never a figure typed beside them.
		add_filter(
			'cliezoo_record_before_save',
			static function ( array $data, Entity $entity, array $input, ?array $existing ) use ( $plugin ): array {
				unset( $input );
				if ( 'deal_lines' !== $entity->name || null !== $existing ) {
					return $data;
				}
				$deal = $plugin->service( 'deals' )->repository()->find( (int) ( $data['deal_id'] ?? 0 ) );
				if ( is_array( $deal ) ) {
					$data['currency'] = (string) ( $deal['currency'] ?? '' );
				}
				return $data;
			},
			10,
			4
		);
		foreach ( array( 'created', 'updated', 'restored', 'purged' ) as $event ) {
			add_action(
				'cliezoo_record_' . $event,
				static function ( Entity $entity, array $row ) use ( $plugin ): void {
					if ( 'deal_lines' === $entity->name ) {
						$plugin->get( Deals::class )->recount( (int) ( $row['deal_id'] ?? 0 ) );
					}
				},
				20,
				2
			);
		}

		// A deal that has not moved is the one that quietly dies, so the
		// reminder engine can chase it like anything else with a date.
		add_action(
			'cliezoo_register_reminder_targets',
			static function ( $targets ) use ( $plugin ): void {
				$targets->add(
					'deals',
					array(
						'label'      => __( 'Deals', 'cliezoo' ),
						'dates'      => array(
							'expected_close' => __( 'Expected close', 'cliezoo' ),
							'next_step_on'   => __( 'Next step due', 'cliezoo' ),
						),
						// A deal that is over is not chased, whatever its
						// dates say.
						'stop'       => array( 'won', 'lost', 'abandoned' ),
						'status'     => 'status',
						'roles'      => array(
							'owner' => __( 'Whoever owns the deal', 'cliezoo' ),
						),
						// The owner when the rule asks for the owner (E-0400).
						'recipients' => static function ( array $row, array $wanted = array() ): array {
							$members = array();
							if ( ( ! $wanted || in_array( 'owner', $wanted, true ) ) && ! empty( $row['owner_id'] ) ) {
								$members[] = (int) $row['owner_id'];
							}
							return array( 'members' => array_values( array_unique( $members ) ) );
						},
					)
				);
				unset( $plugin );
			}
		);

		// Won or lost is said by an agent only through the switch that lets
		// it close deals: create and update are on by default and took the
		// same status, so the sensitive switch was never asked (G-0552).
		add_filter(
			'cliezoo_record_before_save',
			static function ( array $data, Entity $entity, array $input, ?array $existing ): array {
				unset( $input );
				if ( 'deals' !== $entity->name || ! isset( $data['status'] ) || ! in_array( (string) $data['status'], array( 'won', 'lost' ), true ) ) {
					return $data;
				}
				if ( null !== $existing && (string) $existing['status'] === (string) $data['status'] ) {
					return $data;
				}
				$actor = cliezoo()->actor();
				if ( 'ability' !== cliezoo()->actions()->channel() || 'ai_agent' !== $actor->role ) {
					return $data;
				}
				$on = cliezoo()->container()->has( \Cliezoo\Platform\Mcp\Catalogue::class )
					? array_column( cliezoo()->get( \Cliezoo\Platform\Mcp\Catalogue::class )->enabled(), 'action' )
					: array();
				if ( ! in_array( 'deals.close', $on, true ) ) {
					throw \Cliezoo\Core\Actions\ActionError::forbidden();
				}
				return $data;
			},
			10,
			4
		);

		// What an agent may do with a deal: read the board, and write one down or nudge it along. Marking one won or lost sets off conversions and automations, so it is sensitive and stays off by default (MCP plan §4).
		add_filter(
			'cliezoo_entity_action_meta',
			static function ( array $extra, Entity $entity, string $verb ): array {
				if ( ! in_array( $entity->name, array( 'deals', 'pipelines', 'pipeline_stages' ), true ) ) {
					return $extra;
				}
				if ( in_array( $verb, array( 'list', 'get' ), true ) ) {
					$extra['mcp'] = 'read';
				} elseif ( in_array( $verb, array( 'create', 'update' ), true ) ) {
					$extra['mcp'] = 'safe';
				}
				return $extra;
			},
			10,
			3
		);

		// A client's page: how many deals are open with them, and what they
		// are likely to be worth.
		add_filter(
			'cliezoo_client_summary',
			static function ( array $out, array $client, Actor $actor ) use ( $plugin ): array {
				$numbers = $plugin->get( Metrics::class );
				$open    = $numbers->count( $actor, 'deals', "t.status = 'open' AND t.client_id = %d", array( (int) $client['id'] ) );
				if ( null === $open ) {
					return $out;
				}
				$out['counts']['open_deals'] = $open;
				$out['metrics']              = (array) ( $out['metrics'] ?? array() );
				$metric                      = array(
					'label' => __( 'Open deals', 'cliezoo' ),
					'count' => $open,
				);
				$currency                    = strtoupper( (string) ( $client['currency'] ?? '' ) );
				$worth                       = $actor->sees_finance()
					? $numbers->sum( $actor, 'deals', 'value', "t.status = 'open' AND t.client_id = %d", array( (int) $client['id'] ), $currency )
					: null;
				if ( null !== $worth && $open > 0 ) {
					$metric['money'] = array(
						'amount'   => $worth,
						'currency' => '' !== $currency ? $currency : strtoupper( (string) $plugin->settings()->get( 'workspace', 'currency', 'USD' ) ),
					);
				}
				$out['metrics']['open_deals'] = $metric;
				return $out;
			},
			10,
			3
		);

		// What is still to play for. The dashboard asked for a pipeline widget
		// and had no number to put in it.
		add_filter(
			'cliezoo_dashboard_metrics',
			static function ( array $metrics ) use ( $plugin ): array {
				if ( ! $plugin->entities()->has( 'deals' ) ) {
					return $metrics;
				}
				$numbers = static fn(): Metrics => $plugin->get( Metrics::class );

				// One number is one currency; the label says which, so a studio
				// selling in two of them is not told a total that is neither.
				$money = strtoupper( (string) $plugin->settings()->get( 'workspace', 'currency', 'USD' ) );
				$of    = static fn( string $label ): string => sprintf(
					/* translators: 1: a label such as "In the pipeline". 2: a currency code, such as USD. */
					__( '%1$s (%2$s)', 'cliezoo' ),
					$label,
					$money
				);

				$metrics['pipeline.value'] = array(
					'label'  => $of( __( 'In the pipeline', 'cliezoo' ) ),
					'group'  => __( 'Sales', 'cliezoo' ),
					'format' => 'money',
					'count'  => static fn( Actor $actor ): ?int => $numbers()->sum(
						$actor,
						'deals',
						'value',
						"t.status = 'open'"
					),
					'drill'  => array( 'path' => '/deals' ),
				);

				// What it is likely to be worth: the value already weighted by
				// each stage's own probability, worked out on the way in so the
				// forecast cannot be stale. A won deal is certain and a lost one
				// is nothing, which is why the open ones are all that count here.
				$metrics['pipeline.expected'] = array(
					'label'  => $of( __( 'Likely to close', 'cliezoo' ) ),
					'group'  => __( 'Sales', 'cliezoo' ),
					'format' => 'money',
					'count'  => static fn( Actor $actor ): ?int => $numbers()->sum(
						$actor,
						'deals',
						'expected_value',
						"t.status = 'open'"
					),
					'drill'  => array( 'path' => '/deals' ),
				);

				$metrics['pipeline.open'] = array(
					'label' => __( 'Open deals', 'cliezoo' ),
					'group' => __( 'Sales', 'cliezoo' ),
					'count' => static fn( Actor $actor ): ?int => $numbers()->count(
						$actor,
						'deals',
						"t.status = 'open'"
					),
					'drill' => array( 'path' => '/deals' ),
				);

				return $metrics;
			}
		);

		add_action(
			'cliezoo_register_actions',
			static function ( ActionRegistry $registry ) use ( $plugin ): void {
				DealActions::register( $registry, $plugin );
			}
		);

		// Whoever writes a deal down owns it, the same way a lead does: an
		// unowned deal is one nobody chases.
		add_filter(
			'cliezoo_deals_before_create',
			static function ( array $data ) use ( $plugin ): array {
				if ( empty( $data['owner_id'] ) ) {
					$actor = $plugin->actor();
					if ( $actor->member_id ) {
						$data['owner_id'] = $actor->member_id;
					}
				}
				if ( empty( $data['last_touch_at'] ) ) {
					$data['last_touch_at'] = gmdate( 'Y-m-d H:i:s' );
				}
				return $data;
			}
		);

		// A pipeline made in Settings starts with the usual stages.
		add_action(
			'cliezoo_pipelines_created',
			static function ( array $row ) use ( $plugin ): void {
				$plugin->get( Deals::class )->seed_stages( (int) $row['id'] );
			}
		);

		// One pipeline is where new deals go: choosing another moves that,
		// rather than leaving two that both say so.
		foreach ( array( 'created', 'updated' ) as $when ) {
			add_action(
				'cliezoo_pipelines_' . $when,
				static function ( array $row ) use ( $plugin ): void {
					if ( empty( $row['is_default'] ) ) {
						return;
					}
					global $wpdb;
					$table = $plugin->entities()->get( 'pipelines' )->table();
					$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET is_default = 0 WHERE id <> %d AND is_default = 1", (int) $row['id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table from the entity; values are placeholders.
				}
			);
		}

		// A stage or a pipeline with deals in it is not deleted out from under
		// them: they would be left pointing at nothing, off every board.
		add_filter(
			'cliezoo_pipeline_stages_before_delete',
			static function ( $allowed, array $row ) use ( $plugin ) {
				if ( true !== $allowed ) {
					return $allowed;
				}
				if ( $plugin->service( 'deals' )->repository()->where( array( 'stage_id' => (int) $row['id'] ), 'id', 1, true ) ) {
					return __( 'Deals are in this stage. Move them to another stage first.', 'cliezoo' );
				}
				// Somewhere for a deal to be won and somewhere to be lost:
				// reaching one of them is what closes a deal.
				$kind = (string) ( $row['kind'] ?? 'open' );
				if ( 'open' !== $kind ) {
					$others = array_filter(
						$plugin->service( 'pipeline_stages' )->repository()->where(
							array(
								'pipeline_id' => (int) $row['pipeline_id'],
								'kind'        => $kind,
							)
						),
						static fn( array $one ): bool => (int) $one['id'] !== (int) $row['id']
					);
					if ( ! $others ) {
						return 'won' === $kind
							? __( 'A pipeline keeps one stage where deals are won. Make another stage "won" first.', 'cliezoo' )
							: __( 'A pipeline keeps one stage where deals are lost. Make another stage "lost" first.', 'cliezoo' );
					}
				}
				return true;
			},
			10,
			2
		);
		// What a stage means is not changed under the deals in it: every one
		// of them would be won, or lost, by an edit to a setting.
		add_filter(
			'cliezoo_pipeline_stages_before_update',
			static function ( array $data, array $row ) use ( $plugin ): array {
				$was = (string) ( $row['kind'] ?? 'open' );
				if ( isset( $data['kind'] ) && $was !== (string) $data['kind']
					&& $plugin->service( 'deals' )->repository()->where( array( 'stage_id' => (int) $row['id'] ), 'id', 1, true )
				) {
					throw ActionError::conflict( __( 'Deals are in this stage. Move them to another stage before changing what it means.', 'cliezoo' ) );
				}
				return $data;
			},
			10,
			2
		);

		// A stage's chances are its deals' chances, unless somebody set a
		// deal's by hand: the forecast is not left at the old figure. Not
		// a change anybody made to the deals, so they are not touched.
		add_action(
			'cliezoo_pipeline_stages_updated',
			static function ( array $updated, array $row, array $changes ) use ( $plugin ): void {
				unset( $row );
				if ( ! isset( $changes['probability'] ) ) {
					return;
				}
				global $wpdb;
				$table  = $plugin->service( 'deals' )->entity()->table();
				$chance = max( 0, min( 100, (int) $updated['probability'] ) );
				$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter
					$wpdb->prepare(
						// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table comes from the entity definition.
						"UPDATE {$table} SET probability = %d, expected_value = ROUND(COALESCE(value, 0) * %d / 100) WHERE stage_id = %d AND status = 'open' AND probability_set = 0",
						$chance,
						$chance,
						(int) $updated['id']
					)
				);
			},
			10,
			3
		);

		add_filter(
			'cliezoo_pipelines_before_delete',
			static function ( $allowed, array $row ) use ( $plugin ) {
				if ( true !== $allowed ) {
					return $allowed;
				}
				if ( $plugin->service( 'deals' )->repository()->where( array( 'pipeline_id' => (int) $row['id'] ), 'id', 1, true ) ) {
					return __( 'Deals are in this pipeline. Move them to another pipeline first.', 'cliezoo' );
				}
				if ( ! empty( $row['is_default'] ) ) {
					return __( 'New deals go to this pipeline. Choose another one for them first.', 'cliezoo' );
				}
				return true;
			},
			10,
			2
		);
	}
}
