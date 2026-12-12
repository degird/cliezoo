<?php
/**
 * What the invoices say about how a business, and each client, is doing.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Invoices;

use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Dashboard\Metrics;
use Cliezoo\Platform\Money\Currencies;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The money half of three things that were built to be filled in by the
 * invoicing module and never were: the business health score's "overdue
 * invoices" and "margin" parts, a client health score's payment behaviour,
 * and a client page's key metrics. Each read "measured once invoicing is on"
 * long after invoicing was.
 *
 * Every figure is of finalised invoices that are not void or written off —
 * a draft is not money and a void one never was — and in one currency: the
 * workspace's for the business, the client's own for a client. Nothing is
 * converted, because a converted total is a rate somebody chose.
 */
final class MoneyHealth {

	/**
	 * The invoices every figure here is made of.
	 */
	public const REAL = "t.finalized_at IS NOT NULL AND t.status NOT IN ('void','uncollectible')";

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
	 * Hooks the three places this fills in.
	 *
	 * @return void
	 */
	public function hooks(): void {
		add_filter( 'cliezoo_client_summary', array( $this, 'client_summary' ), 10, 3 );
	}

	/**
	 * A client's key money figures, for the page's summary.
	 *
	 * Only to somebody whose role includes the money: an invoice can be
	 * opened by somebody who is still not shown what a client is worth.
	 *
	 * @param array<string, mixed> $out    The summary so far.
	 * @param array<string, mixed> $client The client row.
	 * @param Actor                $actor  Who asked.
	 * @return array<string, mixed>
	 */
	public function client_summary( array $out, array $client, Actor $actor ): array {
		if ( ! $this->plugin->entities()->has( 'invoices' ) || ! $actor->sees_finance() ) {
			return $out;
		}
		if ( ! $this->plugin->policy()->can( $actor, 'view', $this->plugin->entities()->get( 'invoices' ) ) ) {
			return $out;
		}
		$numbers  = $this->plugin->get( Metrics::class );
		$currency = strtoupper( (string) ( $client['currency'] ?? '' ) );
		if ( '' === $currency ) {
			$currency = strtoupper( (string) $this->plugin->settings()->get( 'workspace', 'currency', 'USD' ) );
		}
		$mine = self::REAL . ' AND t.client_id = %d';
		$id   = (int) $client['id'];

		$paid = (int) $numbers->sum( $actor, 'invoices', 'paid_total', $mine, array( $id ), $currency );
		$owed = (int) $numbers->sum( $actor, 'invoices', 'due_total', $mine, array( $id ), $currency );
		$sold = (int) $numbers->sum( $actor, 'invoices', 'total', $mine, array( $id ), $currency );

		$out['metrics']                = (array) ( $out['metrics'] ?? array() );
		$out['metrics']['lifetime']    = array(
			'label' => __( 'Paid to date', 'cliezoo' ),
			'money' => array(
				'amount'   => $paid,
				'currency' => $currency,
			),
		);
		$out['metrics']['outstanding'] = array(
			'label' => __( 'Outstanding', 'cliezoo' ),
			'money' => array(
				'amount'   => $owed,
				'currency' => $currency,
			),
		);
		// A margin needs costs to be kept (Cliezoo Pro's expenses); without
		// them it would be every penny invoiced, which says nothing.
		if ( $sold > 0 && $this->plugin->entities()->has( 'expenses' ) ) {
			$costs                    = (int) $numbers->sum( $actor, 'expenses', 'amount', "t.status <> 'rejected' AND t.client_id = %d", array( $id ), $currency );
			$out['metrics']['margin'] = array(
				'label'   => __( 'Margin', 'cliezoo' ),
				'percent' => (int) round( 100 * ( $sold - $costs ) / $sold ),
				'explain' => __( 'What they were invoiced, less the costs recorded against them. Time is not costed here.', 'cliezoo' ),
			);
		}
		if ( $owed > 0 ) {
			$out['lines'][] = sprintf(
				/* translators: %s: an amount owed. */
				__( '%s is outstanding.', 'cliezoo' ),
				Currencies::format( $owed, $currency )
			);
		}
		return $out;
	}
}
