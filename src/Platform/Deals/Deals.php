<?php
/**
 * What a deal works out about itself, and what happens when it is over.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Deals;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Invoices\Totals;
use Cliezoo\Platform\Notifications\Notifier;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Permissions\Policy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML (decision record 0002).

/**
 * The arithmetic of a pipeline, in one place.
 *
 * Everything here is worked out at the way in to a write rather than on the
 * screens that show it, because three screens each doing their own version of
 * "what is this deal worth" is three chances to disagree — and the number a
 * studio plans its year on is the one that has to be right.
 */
final class Deals {

	/**
	 * How many deals a board draws per stage before it says there are more.
	 */
	private const PER_STAGE = 100;

	/**
	 * The plugin.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Holds the plugin it reads its services from.
	 *
	 * @param Plugin $plugin The plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Gives a new workspace a pipeline with stages it will recognise.
	 *
	 * A board with no columns is a screen that asks a question nobody wants
	 * to answer before they have written down their first deal. The stages
	 * are a studio's to rename, reorder and delete — these are a starting
	 * point, not a schema.
	 *
	 * Idempotent: it does nothing at all once a pipeline exists, so nobody's
	 * renamed stages come back after an upgrade.
	 *
	 * @return void
	 */
	public function seed_first_pipeline(): void {
		$pipelines = $this->plugin->service( 'pipelines' )->repository();
		if ( $pipelines->where( array(), 'id', 1 ) ) {
			return;
		}

		$made = $pipelines->insert(
			array(
				'name'       => __( 'Sales', 'cliezoo' ),
				'is_default' => 1,
				'position'   => 0,
			)
		);
		$this->seed_stages( (int) $made['id'] );
	}

	/**
	 * Gives a pipeline the usual stages, when it has none: a pipeline made in
	 * Settings starts with somewhere for a deal to be won and lost, rather
	 * than as an empty board nothing can be dragged to.
	 *
	 * @param int $pipeline_id The pipeline.
	 * @return void
	 */
	public function seed_stages( int $pipeline_id ): void {
		$stages = $this->plugin->service( 'pipeline_stages' )->repository();
		if ( $stages->where( array( 'pipeline_id' => $pipeline_id ), 'id', 1 ) ) {
			return;
		}
		$made = array( 'id' => $pipeline_id );
		$at   = 0;
		foreach ( self::first_stages() as $stage ) {
			$stages->insert(
				array(
					'pipeline_id' => (int) $made['id'],
					'name'        => $stage['name'],
					'probability' => $stage['probability'],
					'kind'        => $stage['kind'],
					'color'       => $stage['color'],
					'stale_after' => $stage['stale_after'],
					'position'    => $at++,
				)
			);
		}
	}

	/**
	 * The stages a new workspace starts with.
	 *
	 * The probabilities are deliberately not 10/25/50/75: a studio that has
	 * never measured its own close rate is better served by round numbers it
	 * will change than by precise ones it will believe.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function first_stages(): array {
		return array(
			array(
				'name'        => __( 'Enquiry', 'cliezoo' ),
				'probability' => 10,
				'kind'        => 'open',
				'color'       => '#38BDF8',
				'stale_after' => 14,
			),
			array(
				'name'        => __( 'Talking', 'cliezoo' ),
				'probability' => 25,
				'kind'        => 'open',
				'color'       => '#A78BFA',
				'stale_after' => 14,
			),
			array(
				'name'        => __( 'Quoted', 'cliezoo' ),
				'probability' => 50,
				'kind'        => 'open',
				'color'       => '#F59E0B',
				'stale_after' => 10,
			),
			array(
				'name'        => __( 'About to sign', 'cliezoo' ),
				'probability' => 80,
				'kind'        => 'open',
				'color'       => '#22C55E',
				'stale_after' => 7,
			),
			array(
				'name'        => __( 'Won', 'cliezoo' ),
				'probability' => 100,
				'kind'        => 'won',
				'color'       => '#16A34A',
				'stale_after' => 0,
			),
			array(
				'name'        => __( 'Lost', 'cliezoo' ),
				'probability' => 0,
				'kind'        => 'lost',
				'color'       => '#EF4444',
				'stale_after' => 0,
			),
		);
	}

	/**
	 * Everything a deal decides about itself before it is written.
	 *
	 * @param array<string, mixed>      $data     What is about to be saved.
	 * @param array<string, mixed>      $input    What was asked for.
	 * @param array<string, mixed>|null $existing The row as it stands.
	 * @return array<string, mixed>
	 * @throws ActionError When the stage does not belong to the pipeline.
	 */
	public function work_out( array $data, array $input, ?array $existing ): array {
		$row = is_array( $existing ) ? array_merge( $existing, $data ) : $data;

		// A deal has to be in a pipeline, and a new one that did not say
		// lands in the one marked for new deals rather than being refused.
		if ( empty( $row['pipeline_id'] ) ) {
			$default = $this->default_pipeline();
			if ( ! $default ) {
				throw ActionError::validation(
					__( 'There is no pipeline to put this in yet. Make one first.', 'cliezoo' )
				);
			}
			$data['pipeline_id'] = (int) $default['id'];
			$row['pipeline_id']  = (int) $default['id'];
		}

		$stage = $this->stage_for( $row );
		if ( $stage ) {
			$data['stage_id'] = (int) $stage['id'];
			$row['stage_id']  = (int) $stage['id'];
		}

		// The chance of it happening belongs to the stage unless somebody
		// deliberately said otherwise. Kept as two columns because one
		// cannot tell an override from a number that came from a stage, and
		// a deal moved forward would either lose the override or never pick
		// up the new stage's figure.
		$by_hand = array_key_exists( 'probability', $input )
			&& null !== $input['probability']
			&& '' !== $input['probability'];
		if ( $by_hand ) {
			$data['probability_set'] = 1;
			$row['probability_set']  = 1;
		}
		$overridden = ! empty( $row['probability_set'] );
		if ( ! $overridden && $stage ) {
			$data['probability'] = (int) $stage['probability'];
			$row['probability']  = (int) $stage['probability'];
		}

		// What reaching this stage means. A board and a record cannot
		// disagree about whether a deal is over, so the stage decides it.
		if ( $stage && ! array_key_exists( 'status', $input ) ) {
			$kind = (string) $stage['kind'];
			if ( 'won' === $kind && 'won' !== (string) ( $row['status'] ?? '' ) ) {
				$data['status'] = 'won';
				$row['status']  = 'won';
			}
			if ( 'lost' === $kind && ! in_array( (string) ( $row['status'] ?? '' ), array( 'lost', 'abandoned' ), true ) ) {
				$data['status'] = 'lost';
				$row['status']  = 'lost';
			}
			if ( 'open' === $kind && in_array( (string) ( $row['status'] ?? '' ), array( 'won', 'lost', 'abandoned' ), true ) ) {
				// Dragged back out of a closing stage: it is open again, and
				// the day it closed was not a day it closed.
				$data['status']    = 'open';
				$row['status']     = 'open';
				$data['closed_on'] = null;
			}
		}

		$status = (string) ( $row['status'] ?? 'open' );
		$over   = in_array( $status, array( 'won', 'lost', 'abandoned' ), true );

		// The day it closed is the day it closed, not the day somebody
		// noticed. Written once, when the status first says it is over.
		if ( $over && empty( $row['closed_on'] ) ) {
			$data['closed_on'] = current_time( 'Y-m-d' );
		}
		if ( ! $over ) {
			$data['closed_on'] = null;
		}

		// A won deal is certain and a lost one is nothing, whatever the
		// stage or an override says: a forecast that still counts a lost
		// deal at 40% is the fault this whole module exists to avoid.
		if ( 'won' === $status ) {
			$data['probability'] = 100;
			$row['probability']  = 100;
		}
		if ( in_array( $status, array( 'lost', 'abandoned' ), true ) ) {
			$data['probability'] = 0;
			$row['probability']  = 0;
		}
		// Closing settles the chance, so what was set by hand goes with it:
		// kept, a deal reopened stayed at the nought (or the hundred) its
		// closing gave it, and the forecast dropped it.
		if ( $over ) {
			$data['probability_set'] = 0;
		}

		// A deal with products is worth what they come to, less the deal's
		// own discount — the same arithmetic an invoice uses, so the invoice
		// made from it says the same number. Without products the value is
		// whatever was typed, and a discount has nothing to come off.
		if ( (int) ( $row['line_count'] ?? 0 ) > 0 ) {
			$items                  = (int) $row['items_total'];
			$off                    = Totals::taken_off( $items, (string) ( $row['discount_type'] ?? '' ), (float) ( $row['discount_value'] ?? 0 ) );
			$data['discount_total'] = $off;
			$data['value']          = $items - $off;
			$row['value']           = $items - $off;
		} else {
			$data['discount_total'] = null;
			$data['items_total']    = null;
		}

		// What it is expected to bring in: the value, allowed for the chance
		// of it happening, worked out here rather than typed anywhere.
		$value                  = (int) ( $row['value'] ?? 0 );
		$chance                 = max( 0, min( 100, (int) ( $row['probability'] ?? 0 ) ) );
		$data['expected_value'] = (int) round( $value * $chance / 100 );

		// A deal in a currency nobody said is in the client's, and failing
		// that the workspace's: money with no currency is a number that gets
		// added to the wrong total.
		if ( empty( $row['currency'] ) ) {
			$data['currency'] = $this->currency_for( $row );
		}

		// Any change to a deal is somebody touching it, which is what stops
		// it looking stale.
		if ( null !== $existing ) {
			$data['last_touch_at'] = gmdate( 'Y-m-d H:i:s' );
		}

		return $data;
	}

	/**
	 * The pipeline a new deal lands in.
	 *
	 * @return array<string, mixed>|null
	 */
	private function default_pipeline(): ?array {
		$repo  = $this->plugin->service( 'pipelines' )->repository();
		$found = $repo->first( array( 'is_default' => 1 ) );
		if ( is_array( $found ) ) {
			return $found;
		}
		$any = $repo->where( array(), 'position', 1 );
		return $any ? (array) $any[0] : null;
	}

	/**
	 * The stage a deal belongs in, checked against its pipeline.
	 *
	 * A stage from another pipeline is the one piece of nonsense a board can
	 * produce by accident — a drag between two boards, a stage deleted while
	 * somebody had the deal open — and it makes every total wrong in a way
	 * nobody can see. So it is refused here rather than tidied up later.
	 *
	 * @param array<string, mixed> $row The deal as it will be.
	 * @return array<string, mixed>|null
	 * @throws ActionError When the stage is not this pipeline's.
	 */
	private function stage_for( array $row ): ?array {
		$pipeline = (int) ( $row['pipeline_id'] ?? 0 );
		if ( $pipeline <= 0 ) {
			return null;
		}
		$stages = $this->plugin->service( 'pipeline_stages' )->repository();
		$wanted = (int) ( $row['stage_id'] ?? 0 );

		if ( $wanted > 0 ) {
			$stage = $stages->find( $wanted );
			if ( ! is_array( $stage ) ) {
				throw ActionError::validation( __( 'That stage does not exist.', 'cliezoo' ) );
			}
			if ( (int) $stage['pipeline_id'] !== $pipeline ) {
				throw ActionError::validation(
					__( 'That stage belongs to another pipeline. A deal cannot be in one pipeline and a stage of another.', 'cliezoo' )
				);
			}
			return (array) $stage;
		}

		// Nothing said: the first stage of the pipeline, because a deal with
		// no stage cannot be drawn on a board at all.
		$first = $stages->where( array( 'pipeline_id' => $pipeline ), 'position', 1 );
		if ( ! $first ) {
			throw ActionError::validation(
				__( 'That pipeline has no stages yet. Add one before putting a deal in it.', 'cliezoo' )
			);
		}
		return (array) $first[0];
	}

	/**
	 * Which currency a deal is in.
	 *
	 * @param array<string, mixed> $row The deal.
	 * @return string
	 */
	private function currency_for( array $row ): string {
		$client = (int) ( $row['client_id'] ?? 0 );
		if ( $client > 0 ) {
			$found = $this->plugin->service( 'clients' )->repository()->find( $client );
			if ( is_array( $found ) && ! empty( $found['currency'] ) ) {
				return (string) $found['currency'];
			}
		}
		return (string) $this->plugin->settings()->get( 'workspace', 'currency', 'USD' );
	}

	/**
	 * Moves a deal to a stage, and says what that made of it.
	 *
	 * @param Actor  $actor Who moved it.
	 * @param string $uid   The deal.
	 * @param string $stage The stage's uid.
	 * @return array<string, mixed> The deal.
	 * @throws ActionError When the stage is unknown.
	 */
	public function move( Actor $actor, string $uid, string $stage ): array {
		$deals = $this->plugin->service( 'deals' );
		$deals->load( $actor, $uid, Policy::UPDATE );

		$found = $this->plugin->service( 'pipeline_stages' )->repository()->find_by_uid( $stage );
		if ( ! is_array( $found ) ) {
			throw ActionError::not_found();
		}

		// Moving between pipelines by moving to a stage of another one is a
		// thing somebody means to do, so the pipeline follows the stage
		// rather than the move being refused.
		return $deals->update(
			$actor,
			$uid,
			array(
				'pipeline' => (string) $this->pipeline_uid( (int) $found['pipeline_id'] ),
				'stage'    => $stage,
			)
		);
	}

	/**
	 * A pipeline's uid, for an update that takes uids.
	 *
	 * @param int $id Row id.
	 * @return string
	 */
	private function pipeline_uid( int $id ): string {
		$found = $this->plugin->service( 'pipelines' )->repository()->find( $id );
		return is_array( $found ) ? (string) $found['uid'] : '';
	}

	/**
	 * Marks a deal won or lost, with the reason where there is one.
	 *
	 * The stage follows: a deal that is won and sitting in "quoted" is a
	 * board that disagrees with its own totals, and somebody will believe
	 * whichever of them they happen to be looking at.
	 *
	 * @param Actor                $actor  Who closed it.
	 * @param string               $uid    The deal.
	 * @param string               $status won, lost or abandoned.
	 * @param array<string, mixed> $in     reason, competitor.
	 * @return array<string, mixed> The deal.
	 * @throws ActionError When the status is not one a person can set.
	 */
	public function close( Actor $actor, string $uid, string $status, array $in = array() ): array {
		if ( ! in_array( $status, array( 'won', 'lost', 'abandoned' ), true ) ) {
			throw ActionError::validation( __( 'A deal is won, lost or abandoned.', 'cliezoo' ) );
		}
		$deals = $this->plugin->service( 'deals' );
		$row   = $deals->load( $actor, $uid, Policy::UPDATE );

		// Lost is said with why (C-0199): a pipeline full of losses nobody
		// explained teaches the studio nothing.
		if ( 'lost' === $status && '' === trim( (string) ( $in['reason'] ?? '' ) ) ) {
			throw ActionError::validation(
				__( 'Say why it was lost.', 'cliezoo' ),
				array( 'reason' => __( 'What happened is needed for a lost deal.', 'cliezoo' ) )
			);
		}
		$values = array( 'status' => $status );
		if ( 'won' !== $status ) {
			$values['lost_reason'] = (string) ( $in['reason'] ?? '' );
			$values['competitor']  = (string) ( $in['competitor'] ?? '' );
		}

		// The stage that means this, in this deal's own pipeline, when it has
		// one. A studio that deleted its "Lost" stage still gets the status.
		$kind  = 'won' === $status ? 'won' : 'lost';
		$stage = $this->plugin->service( 'pipeline_stages' )->repository()->first(
			array(
				'pipeline_id' => (int) $row['pipeline_id'],
				'kind'        => $kind,
			)
		);
		if ( is_array( $stage ) ) {
			$values['stage'] = (string) $stage['uid'];
		}

		return $deals->update( $actor, $uid, $values );
	}

	/**
	 * Puts a closed deal back in play.
	 *
	 * @param Actor  $actor Who reopened it.
	 * @param string $uid   The deal.
	 * @return array<string, mixed> The deal.
	 */
	public function reopen( Actor $actor, string $uid ): array {
		$deals = $this->plugin->service( 'deals' );
		$row   = $deals->load( $actor, $uid, Policy::UPDATE );

		$values = array(
			'status'      => 'open',
			'lost_reason' => '',
			'competitor'  => '',
		);

		// Back to the last open stage of its pipeline, because "open" and
		// sitting in the Lost column is the same disagreement the other way
		// round.
		$open = $this->plugin->service( 'pipeline_stages' )->repository()->where(
			array(
				'pipeline_id' => (int) $row['pipeline_id'],
				'kind'        => 'open',
			),
			'position',
			50
		);
		if ( $open ) {
			$values['stage'] = (string) $open[ count( $open ) - 1 ]['uid'];
		}

		return $deals->update( $actor, $uid, $values );
	}

	/**
	 * The board: every stage of a pipeline with its deals and its totals.
	 *
	 * The totals are the point. A column showing eight deals says less than
	 * a column showing eight deals worth £40,000 of which £20,000 is likely,
	 * and a studio reading a board without them is reading a to-do list.
	 *
	 * @param Actor  $actor    Who is asking.
	 * @param string $pipeline The pipeline's uid, or '' for the default one.
	 * @return array<string, mixed>
	 * @throws ActionError When the pipeline is unknown.
	 */
	public function board( Actor $actor, string $pipeline = '' ): array {
		$repo = $this->plugin->service( 'pipelines' )->repository();
		$row  = '' !== $pipeline ? $repo->find_by_uid( $pipeline ) : $this->default_pipeline();
		if ( ! is_array( $row ) ) {
			throw ActionError::not_found();
		}

		$deals   = $this->plugin->service( 'deals' );
		$stages  = $this->plugin->service( 'pipeline_stages' )->repository()->where(
			array( 'pipeline_id' => (int) $row['id'] ),
			'position',
			100
		);
		$columns = array();
		$money   = array();
		// What the team has said it will close: open deals marked committed.
		// A forecast of what is promised, beside the one of what is likely.
		$promised = 0;

		foreach ( $stages as $stage ) {
			$mine   = array();
			$count  = 0;
			$worth  = 0;
			$likely = 0;
			// Every deal in the stage is added up; only the busiest are
			// drawn as cards. Added up from the cards alone, a committed deal
			// past the hundredth was left out of the forecast.
			$offset = 0;
			do {
				$rows = $deals->repository()->where(
					array(
						'stage_id' => (int) $stage['id'],
					),
					'-updated_at',
					500,
					false,
					$offset
				);
				foreach ( $rows as $deal ) {
					if ( ! $this->plugin->policy()->can( $actor, Policy::VIEW, $deals->entity(), (array) $deal ) ) {
						continue;
					}
					++$count;
					$worth  += (int) $deal['value'];
					$likely += (int) $deal['expected_value'];
					// Promised is still open: a deal lost in a pipeline with no
					// Lost stage stays in its stage, and was still counted (F-0014).
					if ( 'open' === (string) $stage['kind'] && 'open' === (string) $deal['status'] && ! empty( $deal['is_committed'] ) ) {
						$promised += (int) $deal['value'];
					}
					if ( count( $mine ) < self::PER_STAGE ) {
						$mine[] = $deals->present( $actor, (array) $deal );
					}
					$money[ (string) $deal['currency'] ] = true;
				}
				$offset += 500;
				$full    = 500 === count( $rows );
			} while ( $full );

			$columns[] = array(
				'uid'         => (string) $stage['uid'],
				'name'        => (string) $stage['name'],
				'kind'        => (string) $stage['kind'],
				'color'       => $stage['color'],
				'probability' => (int) $stage['probability'],
				'deals'       => $mine,
				'count'       => $count,
				// Money is only a total when it is all in one currency. A
				// board that adds pounds to euros is a board that invents an
				// exchange rate nobody agreed.
				'value'       => $worth,
				'expected'    => $likely,
			);
		}

		$seen = array_keys( array_filter( $money, static fn( $on ): bool => (bool) $on ) );
		$seen = array_values( array_filter( $seen, static fn( $one ): bool => '' !== $one ) );

		return array(
			'pipeline'  => $this->plugin->service( 'pipelines' )->present( $actor, $row ),
			'stages'    => $columns,
			'currency'  => 1 === count( $seen ) ? (string) $seen[0] : '',
			'committed' => $promised,
			'mixed'     => count( $seen ) > 1,
		);
	}

	/**
	 * Deals nobody has moved for longer than their stage allows.
	 *
	 * @param Actor $actor Who is asking.
	 * @return array<int, array<string, mixed>>
	 */
	public function stale( Actor $actor ): array {
		$fallback = max( 0, (int) $this->plugin->settings()->get( 'deals', 'stale_after_days', 21 ) );
		$deals    = $this->plugin->service( 'deals' );
		$stages   = array();
		foreach ( $this->plugin->service( 'pipeline_stages' )->repository()->where( array(), 'id', 500 ) as $stage ) {
			$stages[ (int) $stage['id'] ] = (array) $stage;
		}

		// Quietest first, a page at a time, until enough are found: the 500
		// most recently changed were read, which left out exactly the
		// stalest, and the permission check after that cut could leave a
		// narrow scope with nothing (G-0517).
		global $wpdb;
		$table = $deals->entity()->table();
		$rows  = array();
		for ( $page = 0; $page < 20; $page++ ) {
			$batch = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from the entity registry.
					"SELECT * FROM {$table} WHERE status = 'open' AND deleted_at IS NULL ORDER BY COALESCE(last_touch_at, created_at) ASC, id ASC LIMIT 500 OFFSET %d",
					$page * 500
				),
				ARRAY_A
			);
			foreach ( $batch as $one ) {
				if ( $this->plugin->policy()->can( $actor, Policy::VIEW, $deals->entity(), (array) $one ) ) {
					$rows[] = $one;
				}
			}
			if ( count( $rows ) >= 200 || count( $batch ) < 500 ) {
				break;
			}
		}

		$out = array();
		$now = time();
		foreach ( $rows as $row ) {
			$stage = $stages[ (int) $row['stage_id'] ] ?? null;
			$after = $stage && (int) $stage['stale_after'] > 0
				? (int) $stage['stale_after']
				: $fallback;
			if ( $after <= 0 ) {
				continue;
			}
			$last = (string) ( $row['last_touch_at'] ?? '' );
			$last = '' !== $last ? $last : (string) $row['created_at'];
			$days = (int) floor( max( 0, $now - (int) strtotime( $last ) ) / DAY_IN_SECONDS );
			if ( $days < $after ) {
				continue;
			}
			$out[] = array(
				'uid'   => (string) $row['uid'],
				'name'  => (string) $row['name'],
				'stage' => $stage ? (string) $stage['name'] : '',
				'days'  => $days,
				'after' => $after,
			);
		}

		usort( $out, static fn( array $a, array $b ): int => $b['days'] <=> $a['days'] );
		return array_slice( $out, 0, 25 );
	}

	/**
	 * Tells each stale deal's owner, once for each time it goes quiet.
	 *
	 * `stale()` answered the question for whoever asked; nobody was told
	 * unprompted, so a deal went cold on a board nobody opened. Run daily.
	 * The notice is keyed on the deal and its last touch, so it is said once
	 * a spell: touched again and left again, it is said again.
	 *
	 * @return int How many deals were told about.
	 */
	public function alert_stale(): int {
		$deals = $this->plugin->service( 'deals' );
		$told  = 0;
		foreach ( $this->stale( Actor::system() ) as $one ) {
			$row = $deals->repository()->find_by_uid( (string) $one['uid'] );
			if ( ! $row ) {
				continue;
			}
			$owner = (int) ( $row['owner_id'] ?? 0 );
			$who   = $owner > 0 ? array( $owner ) : $this->plugin->get( Notifier::class )->admins();
			$last  = (string) ( $row['last_touch_at'] ?? '' );
			do_action(
				'cliezoo_notify',
				'deal.stale',
				$who,
				array(
					'title'  => sprintf(
						/* translators: 1: a deal, 2: how many days. */
						__( '%1$s has not moved for %2$d days', 'cliezoo' ),
						(string) $row['name'],
						(int) $one['days']
					),
					'entity' => $deals->entity(),
					'row'    => (array) $row,
					'dedupe' => 'deal.stale:' . (string) $row['uid'] . ':' . ( '' !== $last ? $last : (string) $row['created_at'] ),
				)
			);
			++$told;
		}
		return $told;
	}

	/**
	 * Tells each owner the deals whose next step is due today or overdue,
	 * once for each date that was set.
	 *
	 * The date was kept and sorted by, and nobody was told: a follow-up
	 * written down on Monday for Thursday was only remembered by whoever
	 * happened to open the list. Run daily.
	 *
	 * @param string $today The day, as Y-m-d; today when empty.
	 * @return int How many deals were told about.
	 */
	public function alert_follow_ups( string $today = '' ): int {
		$today = '' !== $today ? $today : current_time( 'Y-m-d' );
		$deals = $this->plugin->service( 'deals' );
		$told  = 0;
		global $wpdb;
		$table = $deals->entity()->table();
		$after = 0;
		// Every deal due, 500 at a time, picking up after the last one read.
		// One batch of the oldest 500 was read each time, so once 500 old
		// follow-ups were overdue a newly due one was never told (D-0314).
		// Already told is skipped by the dedupe key.
		for ( $round = 0; $round < 20; $round++ ) {
			$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table comes from the entity definition.
					"SELECT * FROM {$table} WHERE deleted_at IS NULL AND archived_at IS NULL AND status = 'open' AND next_step_on IS NOT NULL AND next_step_on <= %s AND id > %d ORDER BY id LIMIT 500",
					$today,
					$after
				),
				ARRAY_A
			);
			foreach ( $rows as $row ) {
				$owner = (int) ( $row['owner_id'] ?? 0 );
				$who   = $owner > 0 ? array( $owner ) : $this->plugin->get( Notifier::class )->admins();
				$step  = trim( (string) ( $row['next_step'] ?? '' ) );
				do_action(
					'cliezoo_notify',
					'deal.follow_up_due',
					$who,
					array(
						'title'  => '' !== $step
							? sprintf(
								/* translators: 1: a deal, 2: what was meant to happen next. */
								__( '%1$s: %2$s', 'cliezoo' ),
								(string) $row['name'],
								$step
							)
							: sprintf(
								/* translators: %s: a deal. */
								__( '%s is due a follow-up', 'cliezoo' ),
								(string) $row['name']
							),
						'entity' => $deals->entity(),
						'row'    => $row,
						'dedupe' => 'deal.follow_up:' . (string) $row['uid'] . ':' . (string) $row['next_step_on'],
					)
				);
				++$told;
			}
			if ( count( $rows ) < 500 ) {
				break;
			}
			$after = (int) $rows[ count( $rows ) - 1 ]['id'];
		}
		return $told;
	}

	/**
	 * Adds a deal's products up, and works its value out again from them.
	 *
	 * Called whenever one of its lines changes. Each line's amount is
	 * written back, so the figure on the line is the figure the total was
	 * built from; a deal whose last line has gone goes back to the value
	 * somebody types.
	 *
	 * @param int $deal_id The deal.
	 * @return void
	 */
	public function recount( int $deal_id ): void {
		$deals = $this->plugin->service( 'deals' );
		$row   = $deals->repository()->find( $deal_id );
		if ( ! is_array( $row ) ) {
			return;
		}
		$lines = $this->plugin->service( 'deal_lines' );
		$total = 0;
		$count = 0;
		foreach ( $lines->repository()->where( array( 'deal_id' => $deal_id ), 'position', 500 ) as $line ) {
			$amount = Totals::line(
				(int) round( (float) ( $line['quantity'] ?? 0 ) * 1000 ),
				(int) ( $line['rate'] ?? 0 ),
				(string) ( $line['discount_type'] ?? '' ),
				(float) ( $line['discount_value'] ?? 0 )
			);
			if ( (int) ( $line['amount'] ?? 0 ) !== $amount ) {
				$lines->repository()->update( (int) $line['id'], array( 'amount' => $amount ) );
			}
			$total += $amount;
			++$count;
		}
		$deals->repository()->update(
			$deal_id,
			$this->work_out(
				array(
					'line_count'  => $count,
					'items_total' => $count ? $total : null,
				),
				array(),
				$row
			)
		);
	}

	/**
	 * An invoice for what a deal sold: its products, line for line, and its
	 * discount.
	 *
	 * @param Actor  $actor Who is asking.
	 * @param string $uid   The deal.
	 * @param int    $deposit Only this share of it, as one deposit line (0 for all of it).
	 * @return array<string, mixed> The invoice, as a draft.
	 * @throws ActionError When the deal has no client, or nothing on it to bill.
	 */
	public function to_invoice( Actor $actor, string $uid, int $deposit = 0 ): array {
		if ( ! $this->plugin->entities()->has( 'invoices' ) ) {
			throw ActionError::validation( __( 'Invoicing is switched off in this workspace.', 'cliezoo' ) );
		}
		$row = $this->plugin->service( 'deals' )->load( $actor, $uid );
		if ( empty( $row['client_id'] ) ) {
			throw ActionError::validation(
				__( 'An invoice is to a client, and this deal has none yet.', 'cliezoo' )
			);
		}
		$lines = $this->plugin->service( 'deal_lines' )->repository()->where( array( 'deal_id' => (int) $row['id'] ), 'position', 500 );
		if ( ! $lines ) {
			throw ActionError::validation(
				__( 'There is nothing on this deal to invoice yet. Add what it sells on its Products tab.', 'cliezoo' )
			);
		}

		$invoices = $this->plugin->service( 'invoices' );
		$invoice  = $invoices->create_row(
			$actor,
			array_filter(
				array(
					'client'   => $this->uid_of( 'clients', (int) $row['client_id'] ),
					'contact'  => $this->uid_of( 'contacts', (int) ( $row['contact_id'] ?? 0 ) ),
					// So the deal's Finances tab finds it.
					'deal'     => (string) $row['uid'],
					'currency' => (string) ( $row['currency'] ?? '' ),
					'notes'    => sprintf(
						/* translators: %s: a deal's number. */
						__( 'From deal %s.', 'cliezoo' ),
						(string) ( $row['number'] ?? '' )
					),
				),
				static fn( $value ): bool => '' !== $value
			)
		);

		// A deposit is one line: a share of what the deal is worth, the rest
		// invoiced later (E-0024), as a quote's deposit is.
		if ( $deposit > 0 ) {
			// What the deal is worth, its discount taken off.
			$whole = (int) ( $row['value'] ?? 0 );
			if ( $whole <= 0 ) {
				foreach ( $lines as $line ) {
					$whole += (int) round( (float) $line['quantity'] * (int) $line['rate'] );
				}
			}
			$this->plugin->service( 'invoice_lines' )->create_row(
				$actor,
				array_filter(
					array(
						'invoice'  => (string) $invoice['uid'],
						'title'    => sprintf(
							/* translators: 1: a percentage, 2: a deal's name. */
							__( 'Deposit (%1$d%%) for %2$s', 'cliezoo' ),
							min( 100, $deposit ),
							(string) ( $row['name'] ?? '' )
						),
						'quantity' => 1,
						'currency' => (string) ( $row['currency'] ?? '' ),
						'rate'     => (int) round( $whole * min( 100, $deposit ) / 100 ),
						'position' => 1,
					),
					static fn( $value ): bool => '' !== $value
				)
			);
			return array(
				'invoice' => $invoices->present( $actor, (array) $invoices->repository()->find( (int) $invoice['id'] ) ),
			);
		}

		foreach ( $lines as $at => $line ) {
			$this->plugin->service( 'invoice_lines' )->create_row(
				$actor,
				array_filter(
					array(
						'invoice'        => (string) $invoice['uid'],
						'product'        => $this->uid_of( 'products', (int) ( $line['product_id'] ?? 0 ) ),
						'title'          => (string) $line['title'],
						'description'    => (string) ( $line['description'] ?? '' ),
						'quantity'       => (float) $line['quantity'],
						'unit'           => (string) ( $line['unit'] ?? '' ),
						'currency'       => (string) ( $row['currency'] ?? '' ),
						'rate'           => (int) $line['rate'],
						'discount_type'  => (string) ( $line['discount_type'] ?? '' ),
						'discount_value' => (float) ( $line['discount_value'] ?? 0 ),
						'position'       => $at + 1,
					),
					static fn( $value ): bool => '' !== $value
				)
			);
		}
		if ( '' !== (string) ( $row['discount_type'] ?? '' ) && (float) ( $row['discount_value'] ?? 0 ) > 0 ) {
			$this->plugin->service( 'invoice_discounts' )->create_row(
				$actor,
				array(
					'invoice'  => (string) $invoice['uid'],
					'name'     => __( 'Discount', 'cliezoo' ),
					'type'     => (string) $row['discount_type'],
					'value'    => (float) $row['discount_value'],
					'position' => 1,
				)
			);
		}

		return array(
			'invoice' => $invoices->present( $actor, (array) $invoices->repository()->find( (int) $invoice['id'] ) ),
		);
	}

	/**
	 * A row's uid, or nothing.
	 *
	 * @param string $entity The entity.
	 * @param int    $id     The row id.
	 * @return string
	 */
	private function uid_of( string $entity, int $id ): string {
		if ( $id <= 0 || ! $this->plugin->entities()->has( $entity ) ) {
			return '';
		}
		$found = $this->plugin->service( $entity )->repository()->find( $id );
		return is_array( $found ) ? (string) $found['uid'] : '';
	}

	/**
	 * A copy of a deal to sell the same again: the same client, terms and
	 * lines, open at the start of the same pipeline.
	 *
	 * What happened to the first — won, lost, when, which project — is its
	 * own and is not copied: a copy that starts life "won" is a number on a
	 * report that nobody sold.
	 *
	 * @param Actor  $actor Who is copying.
	 * @param string $uid   The deal.
	 * @return array<string, mixed> The new deal.
	 */
	public function duplicate( Actor $actor, string $uid ): array {
		$deals = $this->plugin->service( 'deals' );
		$row   = (array) $deals->load( $actor, $uid );
		$made  = (array) $deals->create(
			$actor,
			array_filter(
				array(
					'name'           => sprintf(
						/* translators: %s: a deal's name. */
						__( '%s (copy)', 'cliezoo' ),
						(string) $row['name']
					),
					'description'    => (string) ( $row['description'] ?? '' ),
					'type'           => (string) ( $row['type'] ?? '' ),
					'client'         => $this->uid_of( 'clients', (int) ( $row['client_id'] ?? 0 ) ),
					'contact'        => $this->uid_of( 'contacts', (int) ( $row['contact_id'] ?? 0 ) ),
					'lead'           => $this->uid_of( 'leads', (int) ( $row['lead_id'] ?? 0 ) ),
					'pipeline'       => $this->uid_of( 'pipelines', (int) ( $row['pipeline_id'] ?? 0 ) ),
					'currency'       => (string) ( $row['currency'] ?? '' ),
					'value'          => (int) ( $row['line_count'] ?? 0 ) > 0 ? null : (int) ( $row['value'] ?? 0 ),
					'discount_type'  => (string) ( $row['discount_type'] ?? '' ),
					'discount_value' => $row['discount_value'] ?? null,
					'priority'       => (string) ( $row['priority'] ?? '' ),
					'source'         => (string) ( $row['source'] ?? '' ),
					'owner'          => $this->uid_of( 'members', (int) ( $row['owner_id'] ?? 0 ) ),
				),
				static fn( $value ): bool => null !== $value && '' !== $value
			)
		);

		$lines = $this->plugin->service( 'deal_lines' );
		foreach ( $lines->repository()->where( array( 'deal_id' => (int) $row['id'] ), 'position', 500 ) as $line ) {
			$lines->create(
				$actor,
				array_filter(
					array(
						'deal'           => (string) $made['uid'],
						'product'        => $this->uid_of( 'products', (int) ( $line['product_id'] ?? 0 ) ),
						'title'          => (string) ( $line['title'] ?? '' ),
						'description'    => (string) ( $line['description'] ?? '' ),
						'quantity'       => $line['quantity'] ?? null,
						'unit'           => (string) ( $line['unit'] ?? '' ),
						'currency'       => (string) ( $line['currency'] ?? '' ),
						'rate'           => isset( $line['rate'] ) ? (int) $line['rate'] : null,
						'discount_type'  => (string) ( $line['discount_type'] ?? '' ),
						'discount_value' => $line['discount_value'] ?? null,
					),
					static fn( $value ): bool => null !== $value && '' !== $value
				)
			);
		}

		return $deals->present( $actor, (array) $deals->repository()->find_by_uid( (string) $made['uid'] ) );
	}

	/**
	 * Turns a won deal into the project that delivers it.
	 *
	 * The one press both competitors leave out: the deal that sold the work
	 * knows the client, the money and what was agreed, and typing it again
	 * into a project is how the budget on the project stops matching the
	 * number that was sold.
	 *
	 * @param Actor  $actor Who is doing it.
	 * @param string $uid   The deal.
	 * @return array<string, mixed> The deal and the project.
	 * @throws ActionError When the deal is not won, or has no client.
	 */
	public function to_project( Actor $actor, string $uid ): array {
		$deals = $this->plugin->service( 'deals' );
		$row   = $deals->load( $actor, $uid, Policy::UPDATE );

		if ( 'won' !== (string) $row['status'] ) {
			throw ActionError::validation(
				__( 'Only a won deal becomes a project. Mark it won first.', 'cliezoo' )
			);
		}
		if ( ! empty( $row['project_id'] ) ) {
			throw ActionError::conflict(
				__( 'This deal already has a project. Open that instead.', 'cliezoo' )
			);
		}
		if ( empty( $row['client_id'] ) ) {
			throw ActionError::validation(
				__( 'A project belongs to a client, and this deal has none yet.', 'cliezoo' )
			);
		}

		$client = $this->plugin->service( 'clients' )->repository()->find( (int) $row['client_id'] );
		if ( ! is_array( $client ) ) {
			throw ActionError::not_found();
		}

		$project = $this->plugin->service( 'projects' )->create_row(
			$actor,
			array_filter(
				array(
					'name'           => (string) $row['name'],
					'client'         => (string) $client['uid'],
					'description'    => (string) ( $row['description'] ?? '' ),
					'currency'       => (string) ( $row['currency'] ?? '' ),
					// What was sold, as what the job is worth. Not the
					// budget: a budget is what may be spent, and this is
					// what the client agreed to pay.
					'contract_value' => (int) ( $row['value'] ?? 0 ),
					'owner'          => ! empty( $row['owner_id'] )
						? (string) $this->member_uid( (int) $row['owner_id'] )
						: null,
				),
				static fn( $value ): bool => null !== $value && '' !== $value
			)
		);

		$deals->repository()->update(
			(int) $row['id'],
			array( 'project_id' => (int) $project['id'] )
		);

		/**
		 * A won deal became a project.
		 *
		 * @param array $deal    The deal row.
		 * @param array $project The project row.
		 * @param Actor $actor   Who did it.
		 */
		do_action( 'cliezoo_deal_to_project', (array) $row, (array) $project, $actor );

		return array(
			'deal'    => $deals->present( $actor, (array) $deals->repository()->find( (int) $row['id'] ) ),
			'project' => $this->plugin->service( 'projects' )->present( $actor, (array) $project ),
		);
	}

	/**
	 * A member's uid, for a create that takes uids.
	 *
	 * @param int $id Row id.
	 * @return string
	 */
	private function member_uid( int $id ): string {
		$found = $this->plugin->service( 'members' )->repository()->find( $id );
		return is_array( $found ) ? (string) $found['uid'] : '';
	}
}
