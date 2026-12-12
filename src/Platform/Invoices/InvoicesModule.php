<?php
/**
 * Invoices: what a client owes, and the record of how that was decided.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Invoices;

use Cliezoo\Core\Actions\ActionRegistry;
use Cliezoo\Core\BaseModule;
use Cliezoo\Core\Data\Entity;
use Cliezoo\Core\Data\Field;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Dashboard\Metrics;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML (decision record 0002).

/**
 * An invoice is the one record in this app that must not change after it
 * has been sent.
 *
 * Everything else here is a living thing: a client's address is whatever
 * it is today, a tax rate is whatever the law says now. An invoice is a
 * statement about a day that has passed, and it has to keep saying the
 * same thing when the client's company is renamed, when VAT goes up, and
 * when somebody tidies the catalogue. So finalising one takes a copy of
 * everything it depended on — who it was to and from, the lines, the
 * rates, the currency — and from then on the copy is what it says.
 *
 * Three decisions follow from that, and each is a thing the two
 * competitors get wrong.
 *
 * **A number is given at finalise, not at create.** A draft that is
 * abandoned must not leave a gap in the series, because a gap in an
 * invoice series is a question from a tax inspector. Kitchen numbers on
 * create and has gaps.
 *
 * **Totals are worked out by the server, never sent by the browser.** What
 * is owed is not something a form gets to assert.
 *
 * **Recurring invoices are Pro**, so the type list Free ships does not
 * include one it cannot generate; Pro adds it through the filter.
 */
final class InvoicesModule extends BaseModule {

	/**
	 * The tables that hang off an invoice.
	 */
	private const PARTS = array( 'invoice_lines', 'invoice_taxes', 'invoice_discounts' );

	/**
	 * The columns that may still change once an invoice is finalised.
	 *
	 * Everything else about it is frozen, because it is what a client was
	 * told. These three are not: they are how the payment page behaves, the
	 * page reads them live, and none of them changes what is owed or by
	 * when.
	 */
	private const PAYMENT_WAYS = array( 'gateways', 'allow_partial', 'minimum_payment', 'project' );

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'invoices';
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
	 * What an invoice can be.
	 *
	 * Recurring is Pro (matrix §5), so it is not in the list Free ships:
	 * an option that cannot work is worse than one that is not offered.
	 *
	 * @return array<int, string>
	 */
	public static function types(): array {
		/**
		 * The kinds of invoice this site can make.
		 *
		 * @param array<int, string> $types Type keys.
		 */
		return (array) apply_filters(
			'cliezoo_invoice_types',
			array( 'standard', 'deposit', 'milestone', 'time_expenses', 'external' )
		);
	}

	/**
	 * Where an invoice can be in its life.
	 *
	 * Each of these is a fact with a time on it rather than a label
	 * somebody sets: `sent_at` is why it is "sent", and a payment arriving
	 * is what makes it "paid". `overdue` is the one exception — it is the
	 * due date passing, which nobody does, so it is worked out.
	 *
	 * @return array<int, string>
	 */
	public static function statuses(): array {
		return array(
			'draft',
			'open',
			'sent',
			'viewed',
			'partly_paid',
			'paid',
			'overdue',
			'disputed',
			'void',
			'uncollectible',
			'refunded',
		);
	}

	/**
	 * The schedule most studios would write if they sat down to write one.
	 *
	 * A note a week before, a note on the day, and a chaser a week after —
	 * three different wordings, because one sentence cannot be right for
	 * all three moments. A courtesy before anything is late reads as
	 * organised; the same sentence a month afterwards reads as a studio
	 * that has not noticed.
	 *
	 * Offered rather than installed. Chasing a studio's clients on its
	 * behalf is not something to start doing because nobody turned it off:
	 * a default schedule seeded at activation would email real people
	 * before anybody had chosen to, and the first a studio would know is a
	 * client asking why they were chased for an invoice they had paid by
	 * cheque.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function suggested_schedule(): array {
		return array(
			array(
				'name'     => __( 'A week before it is due', 'cliezoo' ),
				'offset'   => 7 * 24 * 60,
				'unit'     => 'days',
				'anchor'   => 'before',
				'template' => 'invoice_due_soon',
			),
			// The day before as well (F-0236): a week's notice is easily
			// forgotten by the day it matters.
			array(
				'name'     => __( 'The day before it is due', 'cliezoo' ),
				'offset'   => 24 * 60,
				'unit'     => 'days',
				'anchor'   => 'before',
				'template' => 'invoice_due_soon',
			),
			array(
				'name'     => __( 'On the day', 'cliezoo' ),
				'offset'   => 0,
				'unit'     => 'days',
				'anchor'   => 'on',
				'template' => 'invoice_due_today',
			),
			array(
				'name'     => __( 'A week late', 'cliezoo' ),
				'offset'   => 7 * 24 * 60,
				'unit'     => 'days',
				'anchor'   => 'after',
				'template' => 'invoice_overdue',
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function entities(): array {
		return array(
			( new Entity(
				'invoices',
				array(
					'name'                 => Field::text( 200 )->searchable()->sortable()->label( __( 'Name', 'cliezoo' ) ),
					// Given at finalise, so an abandoned draft leaves no
					// gap in the series. Editable afterwards, because a
					// studio migrating from elsewhere has its own numbers.
					'number'               => Field::text( 60 )->searchable()->sortable()->filterable()->label( __( 'Number', 'cliezoo' ) ),
					'type'                 => Field::enum( self::types() )->default( 'standard' )->filterable()->label( __( 'Type', 'cliezoo' ) ),
					'status'               => Field::enum( self::statuses() )->default( 'draft' )->readonly()->filterable()->sortable()->label( __( 'Status', 'cliezoo' ) ),
					'client_id'            => Field::ref( 'clients' )->required()->filterable()->label( __( 'Client', 'cliezoo' ) ),
					'contact_id'           => Field::ref( 'contacts' )->filterable()->label( __( 'Contact', 'cliezoo' ) ),
					'project_id'           => Field::ref( 'projects' )->filterable()->label( __( 'Project', 'cliezoo' ) ),
					'deal_id'              => Field::ref( 'deals' )->filterable()->label( __( 'Deal', 'cliezoo' ) ),
					// Which of the client's billing profiles it is billed to:
					// the business name, tax number and address on it.
					'billing_profile_id'   => Field::ref( 'billing_profiles' )->label( __( 'Billing profile', 'cliezoo' ) ),
					// Or who it is to and from, written out for this invoice
					// alone; frozen with the rest when it is finalised.
					'bill_to_text'         => Field::longtext()->label( __( 'Bill to, written out', 'cliezoo' ) ),
					'bill_from_text'       => Field::longtext()->label( __( 'From, written out', 'cliezoo' ) ),
					'currency'             => Field::currency()->filterable()->label( __( 'Currency', 'cliezoo' ) ),
					'language'             => Field::text( 12 )->label( __( 'Language', 'cliezoo' ) ),
					'issue_date'           => Field::date()->filterable()->sortable()->label( __( 'Issued', 'cliezoo' ) ),
					'due_date'             => Field::date()->filterable()->sortable()->label( __( 'Due', 'cliezoo' ) ),
					// A preset key ("net_30", "on_receipt") or a number of
					// days somebody typed. Kept as written so the invoice
					// can say what was agreed, not just the date it landed on.
					'terms'                => Field::listed( 'invoice_terms' )->label( __( 'Terms', 'cliezoo' ) ),
					'po_number'            => Field::text( 60 )->searchable()->label( __( 'PO number', 'cliezoo' ) ),
					'header'               => Field::longtext()->label( __( 'Header', 'cliezoo' ) ),
					'notes'                => Field::longtext()->label( __( 'Notes', 'cliezoo' ) ),
					'terms_text'           => Field::longtext()->label( __( 'Terms and conditions', 'cliezoo' ) ),
					'payment_instructions' => Field::longtext()->label( __( 'How to pay', 'cliezoo' ) ),
					// Which processors this invoice offers. Left empty —
					// which is the usual case — it offers whichever the
					// workspace has connected, so a studio that sets up
					// Stripe next month does not have to reissue anything.
					'gateways'             => Field::json()->label( __( 'Ways to pay', 'cliezoo' ) ),
					// Whether a client may pay some of it now. Off by
					// default: part payment is the studio's decision, and
					// a client who can pay a penny against a bill can keep
					// it technically unsettled forever.
					'allow_partial'        => Field::bool()->label( __( 'Allow part payment', 'cliezoo' ) ),
					'minimum_payment'      => Field::money()->in( 'currency' )->label( __( 'Least that can be paid', 'cliezoo' ) ),
					'footer'               => Field::text( 200 )->label( __( 'Footer', 'cliezoo' ) ),
					'layout'               => Field::text( 40 )->default( 'standard' )->label( __( 'Layout', 'cliezoo' ) ),
					'shipping'             => Field::money()->in( 'currency' )->label( __( 'Shipping', 'cliezoo' ) ),
					// Worked out by the server on every change, never sent
					// by a form: what is owed is not a claim a browser gets
					// to make.
					'subtotal'             => Field::money()->readonly()->in( 'currency' )->sortable()->label( __( 'Subtotal', 'cliezoo' ) ),
					'discount_total'       => Field::money()->readonly()->in( 'currency' )->label( __( 'Discount', 'cliezoo' ) ),
					'tax_total'            => Field::money()->readonly()->in( 'currency' )->label( __( 'Tax', 'cliezoo' ) ),
					'total'                => Field::money()->readonly()->in( 'currency' )->sortable()->filterable()->label( __( 'Total', 'cliezoo' ) ),
					'paid_total'           => Field::money()->readonly()->in( 'currency' )->label( __( 'Paid', 'cliezoo' ) ),
					'due_total'            => Field::money()->readonly()->in( 'currency' )->sortable()->filterable()->label( __( 'Amount due', 'cliezoo' ) ),
					// Each status that is a decision keeps the moment it
					// was made, because "when was this sent" is a question
					// somebody asks a year later.
					'finalized_at'         => Field::datetime()->readonly()->filterable()->sortable()->label( __( 'Finalised', 'cliezoo' ) ),
					'sent_at'              => Field::datetime()->readonly()->filterable()->label( __( 'Sent', 'cliezoo' ) ),
					'viewed_at'            => Field::datetime()->readonly()->label( __( 'First opened', 'cliezoo' ) ),
					'paid_at'              => Field::datetime()->readonly()->filterable()->label( __( 'Paid', 'cliezoo' ) ),
					'voided_at'            => Field::datetime()->readonly()->filterable()->label( __( 'Cancelled', 'cliezoo' ) ),
					// Why it was. A void invoice with no reason on it is a
					// number somebody has to go and ask about.
					'cancel_reason'        => Field::text( 190 )->readonly()->label( __( 'Why it was cancelled', 'cliezoo' ) ),
					// Everything the invoice depended on, as it was on the
					// day it was finalised. Nothing reads through to the
					// live records afterwards.
					'snapshot'             => Field::json()->readonly(),
				)
			) )->with(
				array(
					'permission'    => 'invoices',
					'owner_field'   => 'created_by',
					'client_field'  => 'client_id',
					'project_field' => 'project_id',
					'shareable'     => true,
					'searchable'    => true,
					'custom_fields' => true,
					'title_field'   => 'number',
					'default_sort'  => '-issue_date',
					'path'          => 'invoices/{uid}',
					'icon'          => 'receipt',
					'indexes'       => array(
						'client' => array( 'client_id', 'deleted_at' ),
						'status' => array( 'status', 'due_date' ),
						'issued' => array( 'issue_date' ),
					),
					// One invoice to a number, held by the database as well as the
					// sequence: two with one number is how an audit starts (§31.1).
					// Drafts have none, and any number of rows may have none.
					'unique'        => array( 'numbered' => array( 'number' ) ),
					'fulltext'      => array( 'search' => array( 'name', 'number', 'po_number', 'notes' ) ),
					'label'         => __( 'Invoice', 'cliezoo' ),
					'plural_label'  => __( 'Invoices', 'cliezoo' ),
					'create_toggle' => 'create_invoices',
				)
			),

			( new Entity(
				'invoice_lines',
				array(
					'invoice_id'     => Field::ref( 'invoices' )->required()->filterable(),
					// Where it came from, when it came from the catalogue.
					// Kept as a reference for reports, and never read back
					// for the price: the line holds what was charged.
					'product_id'     => Field::ref( 'products' )->filterable()->label( __( 'Catalogue item', 'cliezoo' ) ),
					'line_type'      => Field::enum( array( 'fixed', 'hourly', 'quantity' ) )->default( 'quantity' )->label( __( 'Line type', 'cliezoo' ) ),
					// A heading the line is grouped under ("Design", "Build"),
					// shown once above the lines that share it; empty for none.
					'section'        => Field::text( 120 )->label( __( 'Section', 'cliezoo' ) ),
					'title'          => Field::text( 200 )->required()->searchable()->label( __( 'Description', 'cliezoo' ) ),
					'description'    => Field::longtext()->searchable(),
					// Three places, so twenty minutes of an hour is 0.333
					// rather than 0.33 and twelve seconds lost every line.
					// Neither below nothing: a negative line was stored and then
					// quietly counted as 0 (G-0263). Money off is a discount.
					'quantity'       => Field::decimal( 3 )->default( 1 )->range( 0 )->label( __( 'Quantity', 'cliezoo' ) ),
					'unit'           => Field::listed( 'unit_of_measure' )->label( __( 'Unit', 'cliezoo' ) ),
					// The invoice's currency, copied so a line says what it
					// is worth without being read together with its parent.
					'currency'       => Field::currency(),
					'rate'           => Field::money()->in( 'currency' )->range( 0 )->label( __( 'Rate', 'cliezoo' ) ),
					'discount_type'  => Field::enum( array( 'percent', 'fixed' ) )->label( __( 'Discount type', 'cliezoo' ) ),
					'discount_value' => Field::decimal( 4 )->label( __( 'Discount', 'cliezoo' ) ),
					'tax_rate_id'    => Field::ref( 'tax_rates' )->filterable()->label( __( 'Tax', 'cliezoo' ) ),
					'amount'         => Field::money()->readonly()->in( 'currency' )->label( __( 'Amount', 'cliezoo' ) ),
					'position'       => Field::int()->sortable(),
				)
			) )->with(
				array(
					'permission'   => 'invoices',
					'parent'       => array( 'invoices', 'invoice_id' ),
					'default_sort' => 'position',
					'indexes'      => array(
						'invoice' => array( 'invoice_id', 'position' ),
						'product' => array( 'product_id' ),
					),
					'label'        => __( 'Line', 'cliezoo' ),
					'plural_label' => __( 'Lines', 'cliezoo' ),
				)
			),

			// Named taxes, in the order they are charged. An order is a
			// fact about what is owed once one of them compounds, so it is
			// stored rather than implied by the name.
			( new Entity(
				'invoice_taxes',
				array(
					'invoice_id'  => Field::ref( 'invoices' )->required()->filterable(),
					'tax_rate_id' => Field::ref( 'tax_rates' )->label( __( 'From the library', 'cliezoo' ) ),
					'name'        => Field::text( 120 )->required()->label( __( 'Name', 'cliezoo' ) ),
					'rate'        => Field::decimal( 4 )->label( __( 'Rate', 'cliezoo' ) ),
					// Either a rate or a flat amount: both shapes exist in
					// the wild and an invoice has to be able to say either.
					'currency'    => Field::currency(),
					'amount'      => Field::money()->in( 'currency' )->label( __( 'Fixed amount', 'cliezoo' ) ),
					'compound'    => Field::bool()->default( false )->label( __( 'Compound', 'cliezoo' ) ),
					'inclusive'   => Field::bool()->default( false )->label( __( 'Included in the price', 'cliezoo' ) ),
					'position'    => Field::int()->sortable(),
				)
			) )->with(
				array(
					'permission'   => 'invoices',
					'parent'       => array( 'invoices', 'invoice_id' ),
					'default_sort' => 'position',
					'indexes'      => array( 'invoice' => array( 'invoice_id', 'position' ) ),
					'label'        => __( 'Tax', 'cliezoo' ),
					'plural_label' => __( 'Taxes', 'cliezoo' ),
				)
			),

			( new Entity(
				'invoice_discounts',
				array(
					'invoice_id'  => Field::ref( 'invoices' )->required()->filterable(),
					'discount_id' => Field::ref( 'discounts' )->label( __( 'From the library', 'cliezoo' ) ),
					'name'        => Field::text( 120 )->required()->label( __( 'Name', 'cliezoo' ) ),
					'type'        => Field::enum( array( 'percent', 'fixed' ) )->default( 'percent' )->label( __( 'Type', 'cliezoo' ) ),
					'value'       => Field::decimal( 4 )->label( __( 'Value', 'cliezoo' ) ),
					'position'    => Field::int()->sortable(),
				)
			) )->with(
				array(
					'permission'   => 'invoices',
					'parent'       => array( 'invoices', 'invoice_id' ),
					'default_sort' => 'position',
					'indexes'      => array( 'invoice' => array( 'invoice_id', 'position' ) ),
					'label'        => __( 'Discount', 'cliezoo' ),
					'plural_label' => __( 'Discounts', 'cliezoo' ),
				)
			),
		);
	}

	/**
	 * The ageing bands, as the specification names them.
	 *
	 * Counted from the day an invoice was due rather than the day it was sent:
	 * "sixty days late" is a fact about the promise, not about the paperwork.
	 *
	 * @return array<string, array{label: string, where: string, args: callable}>
	 */
	private static function ageing(): array {
		$day = static fn( int $ago ): string => gmdate( 'Y-m-d', strtotime( current_time( 'Y-m-d' ) . ' -' . $ago . ' days' ) );
		return array(
			'current' => array(
				'label' => __( 'Not due yet', 'cliezoo' ),
				'where' => '( t.due_date IS NULL OR t.due_date >= %s )',
				'args'  => static fn(): array => array( current_time( 'Y-m-d' ) ),
			),
			'd30'     => array(
				'label' => __( '1 to 30 days', 'cliezoo' ),
				'where' => 't.due_date < %s AND t.due_date >= %s',
				'args'  => static fn(): array => array( current_time( 'Y-m-d' ), $day( 30 ) ),
			),
			'd60'     => array(
				'label' => __( '31 to 60 days', 'cliezoo' ),
				'where' => 't.due_date < %s AND t.due_date >= %s',
				'args'  => static fn(): array => array( $day( 30 ), $day( 60 ) ),
			),
			'd90'     => array(
				'label' => __( '61 to 90 days', 'cliezoo' ),
				'where' => 't.due_date < %s AND t.due_date >= %s',
				'args'  => static fn(): array => array( $day( 60 ), $day( 90 ) ),
			),
			'older'   => array(
				'label' => __( 'More than 90 days', 'cliezoo' ),
				'where' => 't.due_date < %s',
				'args'  => static fn(): array => array( $day( 90 ) ),
			),
		);
	}

	/**
	 * Registers the service and its actions.
	 *
	 * @param Plugin $plugin The plugin.
	 * @return void
	 */
	public function register( Plugin $plugin ): void {
		$plugin->container()->set( Invoices::class, static fn(): Invoices => new Invoices( $plugin ) );
		$plugin->container()->set( InvoiceSending::class, static fn(): InvoiceSending => new InvoiceSending( $plugin ) );
		$plugin->container()->set( InvoiceCopies::class, static fn(): InvoiceCopies => new InvoiceCopies( $plugin ) );
		$plugin->container()->set( InvoiceDesign::class, static fn(): InvoiceDesign => new InvoiceDesign( $plugin ) );
		$plugin->container()->set( MoneyHealth::class, static fn(): MoneyHealth => new MoneyHealth( $plugin ) );
		$plugin->get( MoneyHealth::class )->hooks();

		// In the Library with everything else a studio keeps, so an invoice
		// can be found, archived and brought back from the one place.
		// Deleting one is still refused once it is finalised.
		add_filter(
			'cliezoo_library_kinds',
			static function ( array $kinds ): array {
				$kinds['invoices'] = array(
					'label'  => __( 'Invoices', 'cliezoo' ),
					'entity' => 'invoices',
					'filter' => array(),
				);
				return $kinds;
			}
		);

		add_action(
			'cliezoo_register_settings',
			static function ( \Cliezoo\Platform\Settings\Settings $settings ): void {
				$settings->register( 'invoices', InvoiceDesign::schema() );
			}
		);

		// An invoice sent later is sent when its email goes, not before and
		// not never: a scheduled one used to stay "open" after it went.
		add_action(
			'cliezoo_email_sent',
			static function ( string $to, array $meta ) use ( $plugin ): void {
				unset( $to );
				if ( ! empty( $meta['marks_sent'] ) && 'invoices' === (string) ( $meta['object_type'] ?? '' ) && (int) ( $meta['object_id'] ?? 0 ) > 0 ) {
					$plugin->get( InvoiceSending::class )->mark_sent( (int) $meta['object_id'] );
					$plugin->get( InvoiceSending::class )->posted_when_sent( (int) $meta['object_id'], $meta );
				}
			},
			10,
			2
		);

		// A send scheduled for an invoice since cancelled does not go: the
		// email carried the pay link and the total of a bill that is owed
		// nothing, and stamped it sent.
		add_filter(
			'cliezoo_email_allowed',
			static function ( $allowed, string $to, array $meta ) use ( $plugin ) {
				unset( $to );
				if ( ! $allowed || empty( $meta['marks_sent'] ) || 'invoices' !== (string) ( $meta['object_type'] ?? '' ) ) {
					return $allowed;
				}
				$invoice = $plugin->service( 'invoices' )->repository()->find( (int) ( $meta['object_id'] ?? 0 ) );
				return is_array( $invoice ) && empty( $invoice['deleted_at'] ) && ! in_array( (string) $invoice['status'], array( 'void', 'uncollectible' ), true );
			},
			10,
			3
		);

		// Nobody makes an invoice late; the date passing does.
		add_action(
			'cliezoo_every_day',
			static function () use ( $plugin ): void {
				$plugin->get( Invoices::class )->mark_overdue();
			}
		);

		// The other end of the invoice-to-project link: a project says what
		// has been billed against it and what has come in, which is the
		// question somebody opening a project actually has.
		//
		// Drafts are left out, because a draft is not a bill anybody owes;
		// so are void and written-off invoices, because a bill nobody will
		// ever pay is not revenue. What was paid on an invoice later voided
		// is still money that arrived, so what was collected counts it.
		add_filter(
			'cliezoo_project_finance',
			static function ( array $parts, array $project ) use ( $plugin ): array {
				global $wpdb;
				// finance() is handed whatever the caller has: a database row
				// on one screen, a presented record on another. A presented
				// one has its uid and not its row id, and a filter that read
				// the missing key measured project nought.
				$id = (int) ( $project['id'] ?? 0 );
				if ( $id <= 0 && ! empty( $project['uid'] ) ) {
					$found = $plugin->service( 'projects' )->repository()->find_by_uid( (string) $project['uid'] );
					$id    = $found ? (int) $found['id'] : 0;
				}
				if ( $id <= 0 ) {
					return $parts;
				}
				$table = $plugin->entities()->get( 'invoices' )->table();
				$row   = (array) $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter
					$wpdb->prepare(
						// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table comes from the entity definition.
						"SELECT COUNT(*) AS seen, COALESCE(SUM(CASE WHEN finalized_at IS NOT NULL AND status NOT IN ('void','uncollectible') THEN total ELSE 0 END),0) AS invoiced, COALESCE(SUM(paid_total),0) AS collected FROM {$table} WHERE project_id = %d AND deleted_at IS NULL AND currency = %s",
						$id,
						(string) ( $project['currency'] ?? '' )
					),
					ARRAY_A
				);

				// Nothing billed yet is not nought billed, and the panel
				// says "no invoices yet" rather than showing a total.
				if ( (int) $row['seen'] <= 0 ) {
					return $parts;
				}
				$parts['invoiced']  = (int) $row['invoiced'];
				$parts['collected'] = (int) $row['collected'];
				return $parts;
			},
			10,
			2
		);

		// What a client is shown of their own invoices: the ones that
		// exist. A draft is the studio's working state — half-typed, about
		// to be repriced, sometimes made by mistake — and a client seeing
		// one is a client asking about a number nobody has stood behind.
		//
		// Everything finalised is shown, including one that was voided or
		// written off, because they may well have been sent it and "what
		// happened to that invoice" deserves an answer rather than a gap.
		add_filter(
			'cliezoo_client_scope',
			static function ( $scope, $actor, $entity ) {
				if ( is_array( $scope ) || ! $entity instanceof Entity || 'invoices' !== $entity->name ) {
					return $scope;
				}
				if ( ! $actor->active_client_id ) {
					return array( '1=0', array() );
				}
				return array(
					't.client_id = %d AND t.finalized_at IS NOT NULL',
					array( $actor->active_client_id ),
				);
			},
			10,
			3
		);

		// A new invoice starts from what the studio set once. Read at the
		// moment it is made and then forgotten: an invoice keeps its own
		// wording, so changing the footer next spring does not rewrite
		// what a client was told last autumn.
		add_filter(
			'cliezoo_invoices_before_create',
			static function ( array $data, $actor, array $input ) use ( $plugin ): array {
				unset( $actor );
				foreach ( $plugin->get( InvoiceDesign::class )->defaults() as $key => $value ) {
					if ( '' === $value ) {
						continue;
					}
					// Decided from what was asked for, not from what the
					// column already holds: a field with a default of its
					// own — layout is "standard" — would otherwise look
					// like a choice somebody made and quietly beat the one
					// the studio actually set.
					$asked = array_key_exists( $key, $input ) && '' !== (string) $input[ $key ];
					if ( ! $asked ) {
						$data[ $key ] = $value;
					}
				}
				return $data;
			},
			10,
			3
		);

		// And from what was agreed with the client: its billing profile's
		// currency, terms and language, else the client's own. Kept on the
		// client and shown there, and a new invoice took the workspace's.
		// A default tax is not added here: an invoice made from a quote
		// brings the quote's taxes, and would be taxed twice.
		add_filter(
			'cliezoo_invoices_before_create',
			static function ( array $data, $actor, array $input ) use ( $plugin ): array {
				unset( $actor );
				$client = (int) ( $data['client_id'] ?? 0 );
				if ( $client <= 0 ) {
					return $data;
				}
				$profiles = $plugin->service( 'billing_profiles' )->repository();
				$profile  = ! empty( $data['billing_profile_id'] ) ? $profiles->find( (int) $data['billing_profile_id'] ) : null;
				if ( ! is_array( $profile ) ) {
					$listed  = $profiles->where( array( 'client_id' => $client ), '-is_default', 1 );
					$profile = $listed ? (array) $listed[0] : array();
				}
				$from  = array( $profile, (array) $plugin->service( 'clients' )->repository()->find( $client ) );
				$says  = static function ( string $key ) use ( $from ): string {
					foreach ( $from as $one ) {
						if ( '' !== (string) ( $one[ $key ] ?? '' ) && '0' !== (string) ( $one[ $key ] ?? '' ) ) {
							return (string) $one[ $key ];
						}
					}
					return '';
				};
				$asked = static fn( string $key ): bool => array_key_exists( $key, $input ) && '' !== (string) $input[ $key ];

				foreach ( array( 'currency', 'language' ) as $key ) {
					if ( ! $asked( $key ) && '' !== $says( $key ) ) {
						$data[ $key ] = $says( $key );
					}
				}
				$days = (int) $says( 'payment_terms' );
				if ( ! $asked( 'terms' ) && $days > 0 ) {
					$preset        = 'net_' . $days;
					$known         = array_column( $plugin->get( \Cliezoo\Platform\Taxonomies\Taxonomies::class )->values( 'invoice_terms' ), 'value' );
					$data['terms'] = in_array( $preset, $known, true ) ? $preset : (string) $days;
				}
				return $data;
			},
			11,
			3
		);

		// A layout nobody offers is not a layout. Refused rather than
		// stored, so a preview can never be asked to draw one that is not
		// there.
		add_filter(
			'cliezoo_record_before_save',
			static function ( array $data, Entity $entity ): array {
				if ( 'invoices' !== $entity->name || ! array_key_exists( 'layout', $data ) ) {
					return $data;
				}
				$layout = (string) $data['layout'];
				if ( '' !== $layout && ! InvoiceDesign::has_layout( $layout ) ) {
					throw \Cliezoo\Core\Actions\ActionError::validation(
						__( 'That is not one of the layouts this site offers.', 'cliezoo' )
					);
				}
				return $data;
			},
			10,
			2
		);

		// A line and a tax are in their invoice's currency, whatever was
		// sent: one made through the API, an agent or a copy said "" (or
		// another currency) beside an amount in the invoice's money.
		add_filter(
			'cliezoo_record_before_save',
			static function ( array $data, Entity $entity, array $input, ?array $existing ) use ( $plugin ): array {
				unset( $input );
				if ( null !== $existing || ! in_array( $entity->name, array( 'invoice_lines', 'invoice_taxes' ), true ) ) {
					return $data;
				}
				$invoice = $plugin->service( 'invoices' )->repository()->find( (int) ( $data['invoice_id'] ?? 0 ) );
				if ( is_array( $invoice ) && '' !== (string) ( $invoice['currency'] ?? '' ) ) {
					$data['currency'] = (string) $invoice['currency'];
				}
				return $data;
			},
			10,
			4
		);

		// Terms that say a number of days say the due date too, so picking
		// "Net 30" fills it in rather than leaving somebody to count.
		//
		// It follows the terms when the terms are what changed, and at no
		// other time. A date typed in the same act wins, because a date
		// somebody typed is a date somebody meant; and saving the footer on
		// an invoice that has had a date agreed for a fortnight does not
		// move that date, which is the same rule read the other way.
		add_filter(
			'cliezoo_record_before_save',
			static function ( array $data, Entity $entity, array $input, ?array $existing ): array {
				if ( 'invoices' !== $entity->name ) {
					return $data;
				}
				if ( array_key_exists( 'due_date', $input ) && '' !== (string) $input['due_date'] ) {
					return $data;
				}
				$row    = is_array( $existing ) ? array_merge( $existing, $data ) : $data;
				$terms  = (string) ( $row['terms'] ?? '' );
				$issued = (string) ( $row['issue_date'] ?? '' );
				if ( '' === $terms || '' === $issued ) {
					return $data;
				}
				$asked = null === $existing
					? empty( $row['due_date'] )
					: array_key_exists( 'terms', $input )
						&& (string) ( $existing['terms'] ?? '' ) !== $terms;
				if ( ! $asked ) {
					return $data;
				}
				$due = Lists::due_on( $terms, $issued );
				if ( '' !== $due ) {
					$data['due_date'] = $due;
				}
				return $data;
			},
			10,
			4
		);

		// An invoice is the thing in this product most likely to be late,
		// and the reminder engine has been able to do a schedule of any
		// shape since M0 — any number of steps, any offset before or after
		// a date, per client, per project or per record, stopping on a
		// status. Nothing had registered invoices as something that can be
		// late, so all of that was sitting behind a form with nothing to
		// point at, and the only chasing a studio could do was pressing
		// "Send a reminder" by hand.
		add_action(
			'cliezoo_register_reminder_targets',
			static function ( \Cliezoo\Platform\Reminders\ReminderTargets $targets ) use ( $plugin ): void {
				$targets->add(
					'invoices',
					array(
						'label'      => __( 'Invoice', 'cliezoo' ),
						'dates'      => array(
							'due_date'   => __( 'Due date', 'cliezoo' ),
							'issue_date' => __( 'Issue date', 'cliezoo' ),
						),
						// The answers a reminder was asking for. Paid is the
						// obvious one; the other three are endings, and
						// chasing an invoice somebody wrote off or is
						// arguing about is the most expensive email a studio
						// can send.
						'stop'       => array( 'paid', 'void', 'uncollectible', 'disputed', 'refunded' ),
						'status'     => 'status',
						'roles'      => array(
							'client_contact' => __( 'Whoever the invoice was sent to', 'cliezoo' ),
							'owner'          => __( 'Whoever raised it', 'cliezoo' ),
						),
						// The wording a studio edits, rather than the
						// generic reminder: an invoice reminder says a
						// number and an amount, and a generic one cannot.
						'email'      => 'invoice_reminder',
						'context'    => static function ( array $row ) use ( $plugin ): array {
							return $plugin->get( InvoiceSending::class )->reminder_context( $row );
						},
						// Whoever raised it only when the rule asks for them: a
						// rule for the client contact alone told them too (E-0400).
						'recipients' => static function ( array $row, array $wanted = array() ): array {
							$members = array();
							if ( ( ! $wanted || in_array( 'owner', $wanted, true ) ) && ! empty( $row['created_by'] ) ) {
								$members[] = (int) $row['created_by'];
							}
							return array( 'members' => array_values( array_unique( $members ) ) );
						},
					)
				);
			}
		);

		add_filter( 'cliezoo_lists', array( Lists::class, 'declare_lists' ) );

		// An invoice kept as a template is in the one list of templates: it
		// was saved and appeared nowhere (D-0376).
		add_filter(
			'cliezoo_template_kinds',
			static function ( $kinds ): array {
				$kinds            = (array) $kinds;
				$kinds['invoice'] = array(
					'label' => __( 'Invoices', 'cliezoo' ),
					'where' => 'invoices',
				);
				return $kinds;
			}
		);

		// The money answers. Six of the eleven dashboard widgets the
		// specification asks for did not exist, and these were the ones a studio
		// opens the product for: did we make money, and who owes us. The
		// dashboard's own docblock always said invoices would bring revenue and
		// ageing through this filter; nothing ever did.
		//
		// Every one is summed through Metrics::sum, so it is of the invoices the
		// person asking may see, in one currency, and refuses rather than
		// guessing when their role does not include the money.
		add_filter(
			'cliezoo_dashboard_metrics',
			static function ( array $metrics ) use ( $plugin ): array {
				if ( ! $plugin->entities()->has( 'invoices' ) ) {
					return $metrics;
				}
				$numbers = static fn(): Metrics => $plugin->get( Metrics::class );

				// A finalised invoice that is not void or written off: the only
				// rows any of these numbers is made of. A draft is not money and
				// a void one never was.
				$real = "t.finalized_at IS NOT NULL AND t.status NOT IN ('void','uncollectible')";

				$money = strtoupper( (string) $plugin->settings()->get( 'workspace', 'currency', 'USD' ) );
				$of    = static fn( string $label ): string => sprintf(
					/* translators: 1: a label such as "Outstanding". 2: a currency code, such as USD. */
					__( '%1$s (%2$s)', 'cliezoo' ),
					$label,
					$money
				);

				$metrics['revenue.invoiced'] = array(
					'label'  => $of( __( 'Invoiced', 'cliezoo' ) ),
					'group'  => __( 'Money', 'cliezoo' ),
					'format' => 'money',
					'ranged' => true,
					'count'  => static fn( Actor $actor, string $from, string $to ): ?int => $numbers()->sum(
						$actor,
						'invoices',
						'total',
						$real . ' AND t.issue_date >= %s AND t.issue_date < %s',
						array( \Cliezoo\Platform\Dashboard\Metrics::day( $from ), \Cliezoo\Platform\Dashboard\Metrics::day( $to ) )
					),
					'drill'  => array( 'path' => '/invoices' ),
				);

				$metrics['revenue.collected'] = array(
					'label'  => $of( __( 'Collected', 'cliezoo' ) ),
					'group'  => __( 'Money', 'cliezoo' ),
					'format' => 'money',
					'ranged' => true,
					// The money that arrived in the period, less what went back:
					// counted by the invoices issued in it, an invoice from last month
					// paid today was collected never.
					'count'  => static function ( Actor $actor, string $from, string $to ) use ( $numbers ): ?int {
						$when = array( \Cliezoo\Platform\Dashboard\Metrics::day( $from ), \Cliezoo\Platform\Dashboard\Metrics::day( $to ) );
						$in   = $numbers()->sum( $actor, 'payments', 'amount', 't.credit_note_id IS NULL AND t.paid_on >= %s AND t.paid_on < %s', $when );
						$back = $numbers()->sum( $actor, 'payments', 'refunded', 't.credit_note_id IS NULL AND t.paid_on >= %s AND t.paid_on < %s', $when );
						return null === $in ? null : $in - (int) $back;
					},
					'drill'  => array( 'path' => '/payments' ),
				);

				// Not ranged: what is owed is owed now. Asking what was
				// outstanding last March is a question about a moment that has
				// passed, and this number cannot answer it honestly.
				$metrics['revenue.outstanding'] = array(
					'label'  => $of( __( 'Outstanding', 'cliezoo' ) ),
					'group'  => __( 'Money', 'cliezoo' ),
					'format' => 'money',
					'tone'   => 'bad-when-up',
					'count'  => static fn( Actor $actor ): ?int => $numbers()->sum(
						$actor,
						'invoices',
						'due_total',
						$real . ' AND t.due_total > 0'
					),
					'drill'  => array( 'path' => '/invoices' ),
				);

				$metrics['revenue.overdue'] = array(
					'label'  => $of( __( 'Overdue', 'cliezoo' ) ),
					'group'  => __( 'Money', 'cliezoo' ),
					'format' => 'money',
					'tone'   => 'bad-when-up',
					'count'  => static fn( Actor $actor ): ?int => $numbers()->sum(
						$actor,
						'invoices',
						'due_total',
						$real . ' AND t.due_total > 0 AND t.due_date IS NOT NULL AND t.due_date < %s',
						array( current_time( 'Y-m-d' ) )
					),
					'drill'  => array( 'path' => '/invoices' ),
				);

				// How old the debt is. The bands the specification names, and the
				// report library answers the same question in full — this is the
				// number on the way past.
				foreach ( self::ageing() as $key => $band ) {
					$metrics[ 'ar.' . $key ] = array(
						'label'  => $of( $band['label'] ),
						'group'  => __( 'How old the debt is', 'cliezoo' ),
						'format' => 'money',
						'tone'   => 'bad-when-up',
						'count'  => static fn( Actor $actor ): ?int => $numbers()->sum(
							$actor,
							'invoices',
							'due_total',
							$real . ' AND t.due_total > 0 AND ' . $band['where'],
							$band['args']()
						),
						'drill'  => array( 'path' => '/invoices' ),
					);
				}

				return $metrics;
			}
		);

		// What an agent may do with invoices: read them and nothing else.
		// "Catch me up on this client" is unanswerable without the money, and
		// making one, finalising one or sending one are all decisions with a
		// consequence somebody has to own — those are already sensitive or not
		// offered at all.
		add_filter(
			'cliezoo_entity_action_meta',
			static function ( array $extra, Entity $entity, string $verb ): array {
				if ( 'invoices' !== $entity->name ) {
					return $extra;
				}
				if ( in_array( $verb, array( 'list', 'get' ), true ) ) {
					$extra['mcp'] = 'read';
				}
				return $extra;
			},
			10,
			3
		);

		add_action(
			'cliezoo_register_actions',
			static function ( ActionRegistry $registry ) use ( $plugin ): void {
				InvoiceActions::register( $registry, $plugin );
			}
		);

		// A finalised invoice is not edited, and that is held here — at
		// boot, on the way in to every write — rather than by each screen
		// choosing not to offer it. A rule a screen keeps is a rule the
		// next screen forgets, and a rule registered when the routes are
		// first asked for is a rule that is not there until somebody asks.
		add_filter(
			'cliezoo_record_before_save',
			static function ( array $data, Entity $entity, array $input, ?array $existing ) use ( $plugin ): array {
				if ( 'invoices' === $entity->name ) {
					// A new invoice is always open; an existing one is asked.
					// Except for how it can be paid: the snapshot freezes
					// what the invoice *says* — the amounts, the lines, the
					// dates, who it is to and from — because that is what a
					// client was told. Which processors they may use, and
					// whether they may pay in parts, is the studio's own
					// plumbing and is read live by the payment page rather
					// than from the snapshot. A studio that connects Stripe
					// the week after sending an invoice should be able to
					// let that client use it.
					//
					// Judged on what was *sent*, not on what survived being
					// mapped to columns: a readonly field is dropped on the
					// way in, so keying on the columns would quietly let
					// "change the total of this finalised invoice" through
					// as a request that changed nothing. Somebody who asked
					// for that has made a mistake and should be told.
					/**
					 * What may still change on a finalised invoice: how it is
					 * paid, never what it says. An add-on's own payment
					 * settings (charging a saved card) join the list here.
					 *
					 * @param array<int, string> $ways Field keys.
					 */
					$ways = (array) apply_filters( 'cliezoo_invoice_payment_ways', self::PAYMENT_WAYS );
					if ( null !== $existing && array_diff_key( $input, array_flip( $ways ) ) ) {
						Invoices::must_be_open( $existing );
					}
					// Its person, billing profile and project are its client's.
					// Judged on the invoice as it will stand, not only on what
					// this request names: moved to another client, a draft kept
					// the first one's person (whom it is emailed to), profile
					// (whose name and tax id it carries) and project. What the
					// move did not replace goes with the old client; what was
					// asked for and is another client's is refused.
					$client = (int) ( $data['client_id'] ?? $existing['client_id'] ?? 0 );
					$was    = (int) ( $existing['client_id'] ?? 0 );
					$moved  = null !== $existing && array_key_exists( 'client_id', $data ) && $was !== $client;
					$checks = array(
						'contact_id'         => array( 'contacts', __( 'That person is not one of this client’s contacts.', 'cliezoo' ), true ),
						'billing_profile_id' => array( 'billing_profiles', __( 'That billing profile belongs to another client.', 'cliezoo' ), true ),
						'project_id'         => array( 'projects', __( 'That project belongs to another client.', 'cliezoo' ), false ),
						// And its deal: one of another client's was taken,
						// and the invoice counted towards their deal (D-0041).
						'deal_id'            => array( 'deals', __( 'That deal belongs to another client.', 'cliezoo' ), false ),
					);
					foreach ( $checks as $column => list( $kind, $refusal, $strict ) ) {
						if ( ! $plugin->entities()->has( $kind ) ) {
							continue;
						}
						$asked = array_key_exists( $column, $data );
						$id    = (int) ( $asked ? $data[ $column ] : ( $existing[ $column ] ?? 0 ) );
						if ( $id <= 0 || ( ! $asked && ! $moved ) ) {
							continue;
						}
						$found = $plugin->service( $kind )->repository()->find( $id );
						$owner = is_array( $found ) ? (int) ( $found['client_id'] ?? 0 ) : 0;
						// A project of nobody's may be billed to anybody; a
						// person or a profile is always somebody's.
						if ( $owner === $client || ( ! $strict && 0 === $owner && is_array( $found ) ) ) {
							continue;
						}
						if ( ! $asked ) {
							$data[ $column ] = null;
							continue;
						}
						throw \Cliezoo\Core\Actions\ActionError::validation( $refusal );
					}
					return $data;
				}
				if ( ! in_array( $entity->name, self::PARTS, true ) ) {
					return $data;
				}
				// A line, tax or discount stays on its invoice. Moved, it
				// landed on a finalised invoice unchecked and left the one it
				// came from with a total still counting it (G-0258).
				if ( null !== $existing && isset( $data['invoice_id'] ) && (int) $data['invoice_id'] !== (int) $existing['invoice_id'] ) {
					throw \Cliezoo\Core\Actions\ActionError::validation( __( 'A line stays on the invoice it was added to. Add it to the other invoice instead.', 'cliezoo' ) );
				}
				self::parent_must_be_open(
					$plugin,
					// $data is the input mapped to columns; the raw input
					// calls it "invoice", after the thing it points at.
					(int) ( $existing['invoice_id'] ?? $data['invoice_id'] ?? 0 )
				);
				return $data;
			},
			10,
			4
		);

		// And a finalised invoice is not deleted either. A sent invoice
		// that disappears is a hole in the series and in the books; the
		// way to undo one is to void it, which leaves the record saying
		// what happened.
		add_filter(
			'cliezoo_invoices_before_delete',
			static function ( $allowed, array $row ) {
				if ( empty( $row['finalized_at'] ) ) {
					return $allowed;
				}
				throw \Cliezoo\Core\Actions\ActionError::conflict(
					__(
						'This invoice has been finalised, so it cannot be deleted. Void it instead, which leaves a record of what happened.',
						'cliezoo'
					)
				);
			},
			10,
			2
		);

		// Taking a line off is a change too, and is refused with the same
		// sentence rather than a bare no.
		foreach ( self::PARTS as $part ) {
			add_filter(
				'cliezoo_' . $part . '_before_delete',
				static function ( $allowed, array $row ) use ( $plugin ) {
					self::parent_must_be_open( $plugin, (int) ( $row['invoice_id'] ?? 0 ) );
					return $allowed;
				},
				10,
				2
			);
		}

		// Every change to a line, a tax or a discount is a change to what
		// is owed, so the invoice is added up again. Done here rather than
		// in each route so that nothing can change a line by another way in
		// and leave a total that disagrees with it.
		foreach ( array( 'created', 'updated', 'trashed', 'restored', 'purged' ) as $what ) {
			add_action(
				'cliezoo_record_' . $what,
				static function ( $entity, $row ) use ( $plugin ): void {
					if ( ! $entity instanceof Entity ) {
						return;
					}
					if ( ! in_array( $entity->name, array( 'invoice_lines', 'invoice_taxes', 'invoice_discounts' ), true ) ) {
						return;
					}
					$invoice = (int) ( is_array( $row ) ? ( $row['invoice_id'] ?? 0 ) : 0 );
					if ( $invoice > 0 ) {
						$plugin->get( Invoices::class )->recount( $invoice );
					}
				},
				20,
				2
			);
		}
		// So is shipping, said on the invoice itself.
		add_action(
			'cliezoo_invoices_updated',
			static function ( array $updated, array $row, array $changes ) use ( $plugin ): void {
				unset( $row );
				if ( isset( $changes['shipping'] ) ) {
					$plugin->get( Invoices::class )->recount( (int) $updated['id'] );
				}
			},
			20,
			3
		);
	}

	/**
	 * Refuses the change when the invoice it belongs to is finalised.
	 *
	 * @param Plugin $plugin The plugin.
	 * @param int    $id     Invoice row id.
	 * @return void
	 */
	private static function parent_must_be_open( Plugin $plugin, int $id ): void {
		if ( $id <= 0 ) {
			return;
		}
		$parent = $plugin->service( 'invoices' )->repository()->find( $id );
		if ( is_array( $parent ) ) {
			Invoices::must_be_open( $parent );
		}
	}
}
