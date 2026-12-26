<?php
/**
 * What can be done with an invoice.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Invoices;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Actions\ActionRegistry;
use Cliezoo\Core\Actions\Op;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML (decision record 0002).

/**
 * Finalising is the one verb an invoice has beyond the ordinary record
 * ones.
 *
 * What stops being possible afterwards is held by the module, at boot,
 * rather than here — a guard registered when the routes are first asked
 * for is a guard that is only there once somebody has asked, which is both
 * a race and the reason it went missing between tests.
 */
final class InvoiceActions {

	/**
	 * The route of one invoice.
	 */
	private const ONE = '/invoices/(?P<uid>[0-9A-HJKMNP-TV-Z]{26})';

	/**
	 * Registers them.
	 *
	 * @param ActionRegistry $registry Registry.
	 * @param Plugin         $plugin   Plugin.
	 * @return void
	 */
	public static function register( ActionRegistry $registry, Plugin $plugin ): void {
		$invoices = static fn(): Invoices => $plugin->get( Invoices::class );

		$registry->add(
			Op::make( 'invoices.finalize', __( 'Finalise an invoice', 'cliezoo' ) )
				->describe(
					__(
						'Gives the invoice its number and freezes what it says: who it was to and from, the lines, the rates and the currency, as they were today. Nothing about it reads through to the live records afterwards.',
						'cliezoo'
					)
				)
				->input( array( 'uid' => Op::uid() ) )
				->allow(
					static fn( Actor $actor ): bool => $actor->is_staff() && $actor->can_write()
				)
				->run(
					static fn( Actor $actor, array $in ): array => $invoices()->finalize(
						$actor,
						(string) $in['uid']
					)
				)
				->rest( 'POST', self::ONE . '/finalize' )
				->with( array( 'touches_money' => true ) )
				// Gives an invoice its number and makes it real: a gap in a series is a question from a tax inspector.
				->with( array( 'mcp' => 'sensitive' ) )
		);

		$registry->add(
			Op::make( 'invoices.payment_ways', __( 'Ways this invoice could be paid', 'cliezoo' ) )
				->describe(
					__(
						'Every connected processor that could take this invoice, whether or not it has been chosen for it. Asked by whoever may read the invoice, because choosing which ways a client is offered is part of raising a bill rather than a settings permission.',
						'cliezoo'
					)
				)
				->input( array( 'uid' => Op::uid() ) )
				->allow(
					static fn( Actor $actor ): bool => $actor->is_staff()
						&& 'none' !== $actor->scope( 'invoices' )
				)
				->run(
					static function ( Actor $actor, array $in ) use ( $plugin ): array {
						// Read through the invoice so the actor's own scope
						// decides whether they may see it at all.
						$plugin->service( 'invoices' )->load( $actor, (string) $in['uid'] );
						return array( 'ways' => $plugin->get( \Cliezoo\Platform\Gateways\Gateways::class )->payment_ways() );
					}
				)
				->rest( 'GET', self::ONE . '/payment-ways' )
				->readonly()
		);

		$registry->add(
			Op::make( 'invoices.overview', __( 'Invoicing at a glance', 'cliezoo' ) )
				->describe(
					__(
						'Four numbers for the home screen: how many clients have been billed, how many invoices went out this month and what they came to, and what is still outstanding. Per currency, because pounds and euros do not add up.',
						'cliezoo'
					)
				)
				->input( array() )
				->allow(
					static fn( Actor $actor ): bool => $actor->is_staff()
						&& 'none' !== $actor->scope( 'invoices' )
						&& $actor->sees_finance()
				)
				->run(
					static function ( Actor $actor ) use ( $plugin ): array {
						global $wpdb;
						$table = $plugin->entities()->get( 'invoices' )->table();
						$month = substr( current_time( 'Y-m-d' ), 0, 7 ) . '-01';

						// Scoped the way every other read of invoices is,
						// so somebody who may only see their own clients'
						// invoices is not handed the workspace's totals.
						$scope = $plugin->policy()->scope( $actor, $plugin->entities()->get( 'invoices' ) );
						$where = null === $scope ? '1=1' : (string) $scope[0];
						$args  = null === $scope ? array() : (array) $scope[1];

						// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cliezoo's own tables.
						$rows = $wpdb->get_results(
							$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- What is put into the text is SQL from code with its own placeholders; every value is bound here.
								'SELECT COUNT(DISTINCT t.client_id) AS clients,'
								. ' SUM(CASE WHEN t.sent_at IS NOT NULL THEN 1 ELSE 0 END) AS sent,'
								. ' SUM(CASE WHEN t.issue_date >= %s THEN 1 ELSE 0 END) AS this_month,'
								. ' SUM(CASE WHEN t.issue_date >= %s THEN t.total ELSE 0 END) AS value,'
								. ' COALESCE(SUM(t.due_total),0) AS outstanding,'
								. ' COALESCE(SUM(CASE WHEN t.due_date IS NOT NULL AND t.due_date < %s THEN t.due_total ELSE 0 END),0) AS late,'
								. ' t.currency AS currency'
								. " FROM %i t WHERE {$where} AND t.finalized_at IS NOT NULL" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- What is put into the text is SQL from code with its own placeholders; every value is bound here.
								. " AND t.deleted_at IS NULL AND t.status NOT IN ('void','uncollectible')"
								. ' GROUP BY t.currency ORDER BY outstanding DESC LIMIT 5',
								array_merge( array( $month, $month, current_time( 'Y-m-d' ), $table ), $args )
							),
							ARRAY_A
						);

						$out = array();
						foreach ( (array) $rows as $row ) {
							$out[] = array(
								'currency'    => (string) $row['currency'],
								'clients'     => (int) $row['clients'],
								'sent'        => (int) $row['sent'],
								'this_month'  => (int) $row['this_month'],
								'value'       => (int) $row['value'],
								'outstanding' => (int) $row['outstanding'],
								'late'        => (int) $row['late'],
							);
						}
						return array( 'money' => $out );
					}
				)
				->rest( 'GET', '/invoices/overview' )
				->readonly()
				// What is outstanding, per currency. The one number somebody
				// asks an agent for before they ask anything else.
				->with( array( 'mcp' => 'read' ) )
		);

		$registry->add(
			Op::make( 'invoices.design', __( 'How an invoice looks', 'cliezoo' ) )
				->describe(
					__(
						'The title, the colours, the logo and who the invoice is from. Readable by whoever may read an invoice rather than only by whoever may change settings, because the preview has to draw it and the person looking at the preview is not necessarily the person who set it.',
						'cliezoo'
					)
				)
				->input( array() )
				->allow(
					static fn( Actor $actor ): bool => ! $actor->is_guest()
				)
				->run(
					static fn(): array => $plugin->get( InvoiceDesign::class )->look()
				)
				->rest( 'GET', '/invoices/design' )
				->readonly()
		);

		$registry->add(
			Op::make( 'invoices.cancel', __( 'Cancel an invoice', 'cliezoo' ) )
				->describe(
					__(
						'Voids an invoice that should never have existed, writes off one whose money is not coming, or marks one the client is arguing about. A void invoice keeps its number, and one with money against it cannot be voided at all — that is what a credit note is for.',
						'cliezoo'
					)
				)
				->input(
					array(
						'uid' => Op::uid(),
						'how' => array(
							'type'    => 'string',
							'enum'    => array( 'void', 'uncollectible', 'disputed' ),
							'default' => 'void',
						),
						'why' => array(
							'type'      => 'string',
							'maxLength' => 190,
							'default'   => '',
						),
					)
				)
				->allow(
					static fn( Actor $actor ): bool => $actor->is_staff() && $actor->can_write()
				)
				->run(
					static fn( Actor $actor, array $in ): array => $invoices()->cancel(
						$actor,
						(string) $in['uid'],
						(string) ( $in['how'] ?? 'void' ),
						(string) ( $in['why'] ?? '' )
					)
				)
				->rest( 'POST', self::ONE . '/cancel' )
				->with( array( 'touches_money' => true ) )
		);

		$registry->add(
			Op::make( 'invoices.undispute', __( 'The argument is over', 'cliezoo' ) )
				->describe(
					__(
						'Takes a dispute off an invoice and works out what it is again from the money against it. Only a dispute: voiding and writing off are endings, and an ending that can be quietly undone is not one.',
						'cliezoo'
					)
				)
				->input( array( 'uid' => Op::uid() ) )
				->allow(
					static fn( Actor $actor ): bool => $actor->is_staff() && $actor->can_write()
				)
				->run(
					static fn( Actor $actor, array $in ): array => $invoices()->undispute(
						$actor,
						(string) $in['uid']
					)
				)
				->rest( 'POST', self::ONE . '/undispute' )
		);

		$registry->add(
			Op::make( 'invoices.suggest_reminders', __( 'Set up a reminder schedule', 'cliezoo' ) )
				->describe(
					__(
						'Writes the three reminder steps most studios would write by hand — a note a week before, one on the day, and a chaser a week late — as ordinary rules that can then be changed, turned off or added to. It refuses if a schedule already exists, because nobody wants two.',
						'cliezoo'
					)
				)
				->input( array() )
				->allow(
					static fn( Actor $actor ): bool => $actor->is_admin() || $actor->allows( 'settings_general' )
				)
				->run(
					static function ( Actor $actor ) use ( $plugin ): array {
						$rules = $plugin->service( 'reminder_rules' );
						$mine  = $rules->repository()->where(
							array(
								'target_type' => 'invoices',
								'scope_type'  => 'workspace',
							),
							'id',
							50
						);
						if ( $mine ) {
							throw ActionError::conflict(
								__( 'There is already a schedule for invoices. Change that one rather than adding a second.', 'cliezoo' )
							);
						}

						$made = 0;
						foreach ( InvoicesModule::suggested_schedule() as $at => $step ) {
							$rules->create_row(
								$actor,
								array(
									'target_type'    => 'invoices',
									'date_field'     => 'due_date',
									'scope_type'     => 'workspace',
									'schedule_name'  => (string) $step['name'],
									'offset_minutes' => (int) $step['offset'],
									'offset_unit'    => (string) $step['unit'],
									'anchor'         => (string) $step['anchor'],
									'email_template' => (string) $step['template'],
									// Whoever the invoice was sent to. The
									// studio hears about it through the
									// email log rather than a notification
									// per client per step.
									'recipients'     => array( 'client_contact' ),
									'channels'       => array( 'email' ),
									'active'         => true,
									'position'       => $at,
								)
							);
							++$made;
						}
						return array( 'steps' => $made );
					}
				)
				->rest( 'POST', '/invoices/reminder-schedule' )
		);

		$sending = static fn(): InvoiceSending => $plugin->get( InvoiceSending::class );

		$registry->add(
			Op::make( 'invoices.send', __( 'Send an invoice', 'cliezoo' ) )
				->describe(
					__(
						'Emails the invoice to whoever is paying it, with a link to the live invoice and, unless the studio turned it off, the invoice as a PDF for their records. Can be scheduled, copied to other people, and posted into the client’s conversation.',
						'cliezoo'
					)
				)
				->input(
					array(
						'uid'                  => Op::uid(),
						'to'                   => array(
							'type'    => 'string',
							'default' => '',
						),
						'cc'                   => array(
							'type'    => 'array',
							'items'   => array( 'type' => 'string' ),
							'default' => array(),
						),
						'subject'              => array(
							'type'    => 'string',
							'default' => '',
						),
						'message'              => array(
							'type'    => 'string',
							'default' => '',
						),
						'at'                   => array(
							'type'    => 'string',
							'default' => '',
						),
						'post_to_conversation' => array(
							'type'    => 'boolean',
							'default' => false,
						),
						// Which wording it goes out in (D-0058): the sending
						// one, or a reminder's when it is a nudge.
						'template'             => array(
							'type'    => 'string',
							'enum'    => InvoiceSending::TEMPLATES,
							'default' => 'invoice_sent',
						),
						// The invoice's own files, sent with it (D-0053).
						'files'                => array(
							'type'     => 'array',
							'items'    => array( 'type' => 'string' ),
							'maxItems' => 10,
							'default'  => array(),
						),
					)
				)
				->allow(
					static fn( Actor $actor ): bool => $actor->is_staff() && $actor->can_write()
				)
				->run(
					static fn( Actor $actor, array $in ): array => $sending()->send(
						$actor,
						(string) $in['uid'],
						$in
					)
				)
				->rest( 'POST', self::ONE . '/send' )
				->with( array( 'touches_money' => true ) )
				// Reaches a client, asking them for money.
				->with( array( 'mcp' => 'sensitive' ) )
		);

		$registry->add(
			Op::make( 'invoices.remind', __( 'Chase an invoice', 'cliezoo' ) )
				->describe(
					__(
						'Sends a reminder about an invoice that has not been paid. An invoice that is settled is never chased, whatever the schedule says.',
						'cliezoo'
					)
				)
				->input(
					array(
						'uid'     => Op::uid(),
						'message' => array(
							'type'    => 'string',
							'default' => '',
						),
					)
				)
				->allow(
					static fn( Actor $actor ): bool => $actor->is_staff() && $actor->can_write()
				)
				->run(
					static fn( Actor $actor, array $in ): array => $sending()->remind(
						$actor,
						(string) $in['uid'],
						(string) ( $in['message'] ?? '' )
					)
				)
				->rest( 'POST', self::ONE . '/remind' )
		);

		$copies = static fn(): InvoiceCopies => $plugin->get( InvoiceCopies::class );
		$writer = static fn( Actor $actor ): bool => $actor->is_staff() && $actor->can_write();

		$registry->add(
			Op::make( 'invoices.duplicate', __( 'Copy an invoice', 'cliezoo' ) )
				->describe(
					__(
						'Copies an invoice into a new draft, with its lines, taxes and discounts. The copy takes no number and none of the dates that say what happened to the one it came from — a duplicate that arrives already sent is one somebody will chase a client for.',
						'cliezoo'
					)
				)
				->input( array( 'uid' => Op::uid() ) )
				->allow( $writer )
				->run(
					static fn( Actor $actor, array $in ): array => $copies()->duplicate(
						$actor,
						(string) $in['uid']
					)
				)
				->rest( 'POST', self::ONE . '/duplicate' )
		);

		$registry->add(
			Op::make( 'invoices.save_as_template', __( 'Keep this as a template', 'cliezoo' ) )
				->describe(
					__(
						'Keeps an invoice’s lines, taxes, discounts and wording as a template to start others from. The client is not part of it: a template that remembers one is a template that bills the wrong one.',
						'cliezoo'
					)
				)
				->input(
					array(
						'uid'  => Op::uid(),
						'name' => array( 'type' => 'string' ),
					)
				)
				->allow( $writer )
				->run(
					static fn( Actor $actor, array $in ): array => $copies()->save_as_template(
						$actor,
						(string) $in['uid'],
						(string) ( $in['name'] ?? '' )
					)
				)
				->rest( 'POST', self::ONE . '/save-as-template' )
		);

		$registry->add(
			Op::make( 'invoices.from_template', __( 'Start one from a template', 'cliezoo' ) )
				->describe(
					__( 'Makes a new draft invoice from a saved template, for a client.', 'cliezoo' )
				)
				->input(
					array(
						'template' => Op::uid(),
						'client'   => Op::uid(),
					)
				)
				->allow( $writer )
				->run(
					static fn( Actor $actor, array $in ): array => $copies()->from_template(
						$actor,
						(string) $in['template'],
						(string) $in['client']
					)
				)
				->rest( 'POST', '/invoices/from-template' )
		);

		$registry->add(
			Op::make( 'invoices.from_milestone', __( 'Invoice a milestone', 'cliezoo' ) )
				->describe(
					__( 'Starts a draft invoice for a milestone reached: its project and client filled in and a line named for it, for the studio to price.', 'cliezoo' )
				)
				->input( array( 'uid' => Op::uid() ) )
				->allow( $writer )
				->run(
					static fn( Actor $actor, array $in ): array => $plugin->get( Invoices::class )->from_milestone( $actor, (string) $in['uid'] )
				)
				->rest( 'POST', '/milestones/(?P<uid>[0-9A-HJKMNP-TV-Z]{26})/invoice' )
		);

		$registry->add(
			Op::make( 'invoices.record_external', __( 'Record an invoice made elsewhere', 'cliezoo' ) )
				->describe(
					__(
						'Records an invoice a studio raised somewhere else, keeping its own number. It arrives finalised, because it already exists in the world and nothing here may change what a client was told.',
						'cliezoo'
					)
				)
				->input(
					array(
						'client'     => Op::uid(),
						'number'     => array( 'type' => 'string' ),
						'currency'   => array(
							'type'    => 'string',
							'default' => '',
						),
						'total'      => array(
							'type'    => 'integer',
							'default' => 0,
						),
						'issue_date' => array(
							'type'    => 'string',
							'default' => '',
						),
						'due_date'   => array(
							'type'    => 'string',
							'default' => '',
						),
					)
				)
				->allow( $writer )
				->run(
					static fn( Actor $actor, array $in ): array => $copies()->record_external( $actor, $in )
				)
				->rest( 'POST', '/invoices/external' )
		);

		$registry->add(
			Op::make( 'invoices.layouts', __( 'The layouts on offer', 'cliezoo' ) )
				->describe(
					__(
						'Every layout an invoice can be drawn in. Each arranges the same facts rather than a different set of them, so any invoice can be shown in any of them and switching loses nothing. There is no limit on how many, and none of them costs extra.',
						'cliezoo'
					)
				)
				->allow( static fn( Actor $actor ): bool => ! $actor->is_guest() )
				->run( static fn(): array => InvoiceDesign::layouts() )
				->rest( 'GET', '/invoices/layouts' )
				->readonly()
				->with( array( 'mcp' => 'read' ) )
		);
	}
}
