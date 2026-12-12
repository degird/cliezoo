<?php
/**
 * What somebody with no account sees at /cz/pay/{token}.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Gateways;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Plugin;
use Cliezoo\Core\RateLimiter;
use Cliezoo\Core\Request;
use Cliezoo\Core\Rest\RouteRegistry;
use Cliezoo\Infrastructure\Storage\Downloads;
use Cliezoo\Infrastructure\Storage\FileValidator;
use Cliezoo\Infrastructure\Storage\Uploads;
use Cliezoo\Platform\Invoices\PaymentsModule;
use Cliezoo\Platform\Notifications\Notifier;
use Cliezoo\Platform\Records\PublicLinks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML (decision record 0002).

/**
 * The page a client actually pays on.
 *
 * Whoever opens this has no account and did not choose to be here: they
 * were sent a link, usually from an inbox, often on a phone. So the page
 * says what is owed, who it is to, and offers the ways to pay, and asks
 * for nothing else at all.
 *
 * Everything it shows comes from the invoice's own snapshot, so a client
 * renamed or a VAT rate changed since it was sent cannot alter what they
 * are looking at. The amounts are the live ones — `due_total` moves when a
 * payment lands — because what is owed *now* is the one number the page
 * exists to answer.
 *
 * The token in the address is the credential. Nothing here reads a cookie,
 * and nothing here trusts an id sent in the body: the invoice is whichever
 * one the link points at.
 */
final class PayPage {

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
	 * The three routes the public bundle calls.
	 *
	 * @param RouteRegistry $routes Routes.
	 * @return void
	 */
	public function routes( RouteRegistry $routes ): void {
		$json = function ( callable $work ): callable {
			return function ( \WP_REST_Request $request ) use ( $work ) {
				try {
					return new \WP_REST_Response( array( 'data' => $work( $request ) ), 200 );
				} catch ( ActionError $error ) {
					return $error->to_wp_error();
				}
			};
		};

		$routes->add(
			'/public/pay',
			array(
				'methods'             => 'POST',
				// The link token is the credential; resolve() rate-limits.
				'permission_callback' => '__return_true',
				'callback'            => $json(
					fn( \WP_REST_Request $request ): array => $this->open(
						(string) $request->get_param( 'token' ),
						(string) $request->get_param( 'passcode' ),
						// Back from the processor: the payment is asked
						// after rather than waited for (Gateways::returned).
						(bool) $request->get_param( 'returned' )
					)
				),
			)
		);

		$routes->add(
			'/public/pay/pdf',
			array(
				'methods'             => 'POST',
				// The same credential as the page: the link, rate-limited.
				'permission_callback' => '__return_true',
				'callback'            => $json(
					fn( \WP_REST_Request $request ): array => $this->pdf(
						(string) $request->get_param( 'token' ),
						(string) $request->get_param( 'passcode' )
					)
				),
			)
		);

		$routes->add(
			'/public/pay/receipt',
			array(
				'methods'             => 'POST',
				// The page's link, and only a payment that paid its invoice.
				'permission_callback' => '__return_true',
				'callback'            => $json(
					fn( \WP_REST_Request $request ): array => $this->receipt(
						(string) $request->get_param( 'token' ),
						(string) $request->get_param( 'passcode' ),
						(string) $request->get_param( 'payment' )
					)
				),
			)
		);

		$routes->add(
			'/public/pay/charge',
			array(
				'methods'             => 'POST',
				// The link token is the credential, and charge() rate-limits
				// per invoice and per address before it calls a processor.
				'permission_callback' => '__return_true',
				'callback'            => $json(
					fn( \WP_REST_Request $request ): array => $this->charge(
						(string) $request->get_param( 'token' ),
						(string) $request->get_param( 'passcode' ),
						(string) $request->get_param( 'provider' ),
						(int) $request->get_param( 'amount' )
					)
				),
			)
		);

		$routes->add(
			'/public/pay/qr',
			array(
				'methods'             => 'GET',
				// The link token is the credential; the answer is an image
				// the studio itself uploaded for this way of paying.
				'permission_callback' => '__return_true',
				'callback'            => function ( \WP_REST_Request $request ) {
					return $this->qr(
						(string) $request->get_param( 'token' ),
						(string) $request->get_param( 'passcode' ),
						(string) $request->get_param( 'method' )
					);
				},
			)
		);

		$routes->add(
			'/public/pay/report-paid',
			array(
				'methods'             => 'POST',
				// The link token is the credential. This records a claim and
				// moves no money; the studio confirms it.
				'permission_callback' => '__return_true',
				'callback'            => $json(
					fn( \WP_REST_Request $request ): array => $this->report_paid(
						(string) $request->get_param( 'token' ),
						(string) $request->get_param( 'passcode' ),
						(string) $request->get_param( 'method' ),
						(string) $request->get_param( 'reference' ),
						(array) ( $request->get_file_params()['receipt'] ?? array() )
					)
				),
			)
		);
	}

	/**
	 * The invoice a token points at.
	 *
	 * @param string $token    The token from the address.
	 * @param string $passcode The passcode, where the link has one.
	 * @return array{0: array<string, mixed>, 1: array<string, mixed>} The link and the invoice.
	 * @throws ActionError When the link is gone, or wants a passcode.
	 */
	private function invoice_for( string $token, string $passcode ): array {
		$link = $this->plugin->get( PublicLinks::class )->resolve( $token, $passcode, 'invoice' );
		if ( ! empty( $link['needs_passcode'] ) ) {
			return array( $link, array() );
		}
		// A pay link is an invoice's: one made on another kind of record
		// must not open whichever invoice shares its number.
		$row = 'invoices' === (string) ( $link['object_type'] ?? '' ) ? $this->plugin->service( 'invoices' )->repository()->find( (int) $link['object_id'] ) : null;
		// An invoice in the bin is not one to pay or read any more.
		if ( ! $row || ! empty( $row['deleted_at'] ) ) {
			throw new ActionError(
				'cliezoo_link_unavailable',
				__( 'This link is not available. It may have expired or been turned off.', 'cliezoo' ),
				404
			);
		}
		return array( $link, (array) $row );
	}

	/**
	 * The invoice as a PDF, for whoever holds the page's link. Reading it
	 * this way does not mark the invoice viewed: opening the page does.
	 *
	 * @param string $token    The token.
	 * @param string $passcode The passcode.
	 * @return array<string, mixed>
	 */
	public function pdf( string $token, string $passcode = '' ): array {
		list( $link, $invoice ) = $this->invoice_for( $token, $passcode );
		if ( ! empty( $link['needs_passcode'] ) ) {
			return array( 'needs_passcode' => true );
		}
		$exports = $this->plugin->get( \Cliezoo\Infrastructure\Pdf\PdfExports::class );
		return \Cliezoo\Infrastructure\Pdf\Pdf::file( $exports->invoice_bytes( $invoice ), $exports->invoice_name( $invoice ) );
	}

	/**
	 * The receipt of a payment made against this page's invoice — only one
	 * that paid this invoice, so a link to one invoice is never a way to
	 * read another's payments.
	 *
	 * @param string $token    The token.
	 * @param string $passcode The passcode.
	 * @param string $payment  The payment's uid.
	 * @return array<string, mixed>
	 * @throws ActionError When the payment did not pay this invoice.
	 */
	public function receipt( string $token, string $passcode, string $payment ): array {
		list( $link, $invoice ) = $this->invoice_for( $token, $passcode );
		if ( ! empty( $link['needs_passcode'] ) ) {
			return array( 'needs_passcode' => true );
		}
		$row = $this->plugin->service( 'payments' )->repository()->first( array( 'uid' => $payment ) );
		$ok  = is_array( $row ) && $this->plugin->service( 'payment_allocations' )->repository()->first(
			array(
				'payment_id' => (int) $row['id'],
				'invoice_id' => (int) $invoice['id'],
			)
		);
		if ( ! $ok ) {
			throw ActionError::not_found();
		}
		$exports = $this->plugin->get( \Cliezoo\Infrastructure\Pdf\PdfExports::class );
		/* translators: %s: a payment number. */
		return \Cliezoo\Infrastructure\Pdf\Pdf::file( $exports->receipt_bytes( (array) $row ), sprintf( __( 'Receipt %s', 'cliezoo' ), (string) $row['number'] ) );
	}

	/**
	 * The payments made against an invoice, for its page's receipts.
	 *
	 * @param array<string, mixed> $invoice The invoice row.
	 * @return array<int, array<string, mixed>>
	 */
	private function receipts( array $invoice ): array {
		$out = array();
		foreach ( $this->plugin->service( 'payment_allocations' )->repository()->where( array( 'invoice_id' => (int) $invoice['id'] ), 'id', 50 ) as $one ) {
			$payment = $this->plugin->service( 'payments' )->repository()->find( (int) $one['payment_id'] );
			if ( ! is_array( $payment ) || (int) $one['amount'] <= 0 ) {
				continue;
			}
			$out[] = array(
				'uid'     => (string) $payment['uid'],
				'number'  => (string) ( $payment['number'] ?? '' ),
				'paid_on' => (string) ( $payment['paid_on'] ?? '' ),
				'amount'  => (int) $one['amount'],
				'is_test' => ! empty( $payment['is_test'] ),
				'how'     => PaymentsModule::how( $this->plugin, $payment ),
			);
		}
		return $out;
	}

	/**
	 * The newest "I have paid" still waiting for the studio, if any.
	 *
	 * @param array<string, mixed> $invoice The invoice row.
	 * @return array<string, mixed>|null
	 */
	private function reported( array $invoice ): ?array {
		$row = $this->plugin->service( 'payment_attempts' )->repository()->where(
			array(
				'invoice_id' => (int) $invoice['id'],
				'status'     => 'reported',
			),
			'-id',
			1
		);
		if ( ! $row ) {
			return null;
		}
		return array(
			'method'    => (string) ( $row[0]['message'] ?? '' ),
			'reference' => (string) ( $row[0]['reference'] ?? '' ),
			'amount'    => (int) ( $row[0]['amount'] ?? 0 ),
			'at'        => (string) ( $row[0]['created_at'] ?? '' ),
			'proof'     => ! empty( $row[0]['receipt_file_id'] ),
		);
	}

	/**
	 * What the page shows.
	 *
	 * @param string $token    The token.
	 * @param string $passcode The passcode.
	 * @param bool   $returned Whether the client has just come back from a processor.
	 * @return array<string, mixed>
	 */
	public function open( string $token, string $passcode = '', bool $returned = false ): array {
		list( $link, $invoice ) = $this->invoice_for( $token, $passcode );
		if ( ! empty( $link['needs_passcode'] ) ) {
			return array( 'needs_passcode' => true );
		}
		if ( $returned && $this->plugin->get( Gateways::class )->returned( $invoice ) ) {
			// Settled just now: what is owed has changed.
			$invoice = (array) $this->plugin->service( 'invoices' )->repository()->find( (int) $invoice['id'] );
		}

		$this->mark_viewed( $invoice );
		$snapshot = json_decode( (string) ( $invoice['snapshot'] ?? '' ), true );
		$snapshot = is_array( $snapshot ) ? $snapshot : array();
		$currency = (string) ( $invoice['currency'] ?? '' );
		$due      = (int) ( $invoice['due_total'] ?? 0 );

		return array(
			'number'    => (string) ( $invoice['number'] ?? '' ),
			'status'    => (string) ( $invoice['status'] ?? '' ),
			'currency'  => $currency,
			'issued_on' => (string) ( $invoice['issue_date'] ?? '' ),
			'due_on'    => (string) ( $invoice['due_date'] ?? '' ),
			'paid_on'   => (string) ( $invoice['paid_at'] ?? '' ),
			'to'        => (array) ( $snapshot['bill_to'] ?? array() ),
			'from'      => (array) ( $snapshot['bill_from'] ?? array() ),
			'lines'     => (array) ( $snapshot['lines'] ?? array() ),
			'taxes'     => (array) ( $snapshot['taxes'] ?? array() ),
			'totals'    => array(
				'subtotal'       => (int) ( $snapshot['totals']['subtotal'] ?? 0 ),
				'discount_total' => (int) ( $snapshot['totals']['discount_total'] ?? 0 ),
				'tax_total'      => (int) ( $snapshot['totals']['tax_total'] ?? 0 ),
				'shipping'       => (int) ( $snapshot['totals']['shipping'] ?? 0 ),
				'total'          => (int) ( $invoice['total'] ?? 0 ),
				// The live ones: what is owed now is the whole question.
				'paid'           => (int) ( $invoice['paid_total'] ?? 0 ),
				'due'            => $due,
			),
			'notes'     => (string) ( $invoice['payment_instructions'] ?? '' ),
			'footer'    => (string) ( $invoice['footer'] ?? '' ),
			'can_pay'   => $due > 0 && ! in_array( (string) $invoice['status'], array( 'void', 'uncollectible' ), true ),
			'part_pay'  => (bool) ( $invoice['allow_partial'] ?? false ),
			'minimum'   => (int) ( $invoice['minimum_payment'] ?? 0 ),
			'ways'      => $this->ways( $invoice ),
			'manual'    => $this->manual( $token, (string) ( $invoice['currency'] ?? '' ), $invoice ),
			// What has been paid against it, each with its receipt.
			'receipts'  => $this->receipts( $invoice ),
			// What the client said they paid by hand, while the studio has
			// not yet looked: so the page says so, and they do not pay twice.
			'reported'  => $this->reported( $invoice ),
			// The studio's look, as its invoices are drawn (D-0062, B-0037).
			'look'      => $this->look(),
		);
	}

	/**
	 * The processors a client may use for this invoice.
	 *
	 * An invoice can name its own; where it names none, every connected
	 * processor is offered. What is never offered is one that is not
	 * connected — a button that cannot work is worse than no button.
	 *
	 * @param array<string, mixed> $invoice The invoice row.
	 * @return array<int, array<string, mixed>>
	 */
	private function ways( array $invoice ): array {
		$only = json_decode( (string) ( $invoice['gateways'] ?? '' ), true );
		$only = is_array( $only ) ? array_map( 'strval', $only ) : array();
		$out  = array();
		foreach (
			$this->plugin->service( 'gateway_accounts' )->repository()->where(
				array( 'is_active' => 1 ),
				'provider',
				50
			) as $account
		) {
			$driver = $this->plugin->get( GatewayRegistry::class )->get( (string) $account['provider'] );
			if ( ! $driver || ! $driver->charges() || 'connected' !== (string) $account['status'] ) {
				continue;
			}
			if ( $only && ! in_array( (string) $account['provider'], $only, true ) ) {
				continue;
			}
			$out[] = array(
				'provider'    => (string) $account['provider'],
				'label'       => '' !== (string) $account['label'] ? (string) $account['label'] : $driver->label(),
				'description' => $driver->description(),
				// Said plainly rather than hidden: a client should know
				// when they are looking at a rehearsal.
				'is_test'     => 'live' !== (string) $account['mode'],
			);
		}
		return $out;
	}

	/**
	 * The studio's look for the page: title, logo address and colours.
	 *
	 * @return array<string, string>
	 */
	private function look(): array {
		$look     = $this->plugin->get( \Cliezoo\Platform\Invoices\InvoiceDesign::class )->look();
		$branding = (array) $this->plugin->settings()->all( 'branding' );
		$logo     = '' !== (string) $look['logo'] ? (string) $look['logo'] : (string) ( $branding['logo'] ?? '' );
		$colour   = static fn( string $value ): string => (string) sanitize_hex_color( $value );
		return array(
			'title'     => (string) $look['title'],
			// Only an address: the page draws it, and nothing else is a
			// picture a browser can show.
			'logo'      => wp_http_validate_url( $logo ) ? esc_url_raw( $logo ) : '',
			'accent'    => $colour( (string) $look['accent'] ),
			'header_bg' => $colour( (string) $look['header_bg'] ),
			'header_fg' => $colour( (string) $look['header_fg'] ),
		);
	}

	/**
	 * The manual methods, with their instructions and QR.
	 *
	 * @param string               $token    The page's own token, which the QR address carries.
	 * @param string               $currency The invoice's currency, so a method that cannot take it is not offered.
	 * @param array<string, mixed> $invoice  The invoice, whose own choice of manual methods it keeps to.
	 * @return array<int, array<string, mixed>>
	 */
	private function manual( string $token, string $currency = '', array $invoice = array() ): array {
		$currency = strtoupper( $currency );
		$out      = array();
		// An invoice that names manual methods offers only those (D-0106).
		// One that names none of them, as every invoice did before they
		// could be named, offers them all.
		$only  = json_decode( (string) ( $invoice['gateways'] ?? '' ), true );
		$named = array_values(
			array_filter(
				array_map( 'strval', is_array( $only ) ? $only : array() ),
				static fn( string $one ): bool => str_starts_with( $one, 'manual:' )
			)
		);
		foreach (
			$this->plugin->service( 'manual_payment_methods' )->repository()->where(
				array( 'is_active' => 1 ),
				'position',
				// As many as the studio keeps (twenty, once, was all a client saw).
				500
			) as $row
		) {
			// Only the ways that can take this invoice's money. A sterling
			// bank account offered against a taka invoice is a client
			// sending money that cannot arrive, and finding that out is a
			// week of somebody's time. Empty means any, which is what a
			// studio with one account means by not saying.
			if ( $named && ! in_array( 'manual:' . (string) $row['uid'], $named, true ) ) {
				continue;
			}
			$takes = json_decode( (string) ( $row['currencies'] ?? '' ), true );
			$takes = is_array( $takes ) ? array_map( 'strtoupper', array_map( 'strval', $takes ) ) : array();
			if ( $takes && '' !== $currency && ! in_array( $currency, $takes, true ) ) {
				continue;
			}
			$out[] = array(
				'uid'          => (string) $row['uid'],
				'name'         => (string) $row['name'],
				'instructions' => (string) $row['instructions'],
				// An address rather than the picture: the page is JSON,
				// and a QR inlined into it would be carried on every read
				// of a page most clients never scan.
				'qr'           => (int) ( $row['qr_file_id'] ?? 0 ) > 0
					? add_query_arg(
						array(
							'token'  => $token,
							'method' => (string) $row['uid'],
						),
						rest_url( 'cliezoo/v1/public/pay/qr' )
					)
					: null,
			);
		}
		return $out;
	}

	/**
	 * The first time it is opened, the invoice says so.
	 *
	 * Only the first: a client who opens it six times has not viewed it six
	 * times in any sense the studio cares about, and a list that says
	 * otherwise is noise.
	 *
	 * @param array<string, mixed> $invoice The invoice row.
	 * @return void
	 */
	private function mark_viewed( array $invoice ): void {
		if ( ! empty( $invoice['viewed_at'] ) ) {
			return;
		}
		$fields = array( 'viewed_at' => gmdate( 'Y-m-d H:i:s' ) );
		// Viewed is a step along, not a step back: an invoice already part
		// paid does not become unpaid because somebody opened it.
		if ( 'sent' === (string) ( $invoice['status'] ?? '' ) ) {
			$fields['status'] = 'viewed';
		}
		$this->plugin->service( 'invoices' )->repository()->update( (int) $invoice['id'], $fields );
		$this->tell( 'invoice.viewed', $invoice, __( 'The invoice was opened.', 'cliezoo' ) );
	}

	/**
	 * Starts a payment and says where to send the client.
	 *
	 * @param string $token    The token.
	 * @param string $passcode The passcode.
	 * @param string $provider Which processor.
	 * @param int    $amount   How much, or 0 for everything owed.
	 * @return array<string, mixed>
	 * @throws ActionError When it cannot be paid that way.
	 */
	public function charge( string $token, string $passcode, string $provider, int $amount = 0 ): array {
		list( $link, $invoice ) = $this->invoice_for( $token, $passcode );
		if ( ! empty( $link['needs_passcode'] ) ) {
			return array( 'needs_passcode' => true );
		}
		// A copy of the site in safe mode takes no real money with the keys
		// it was copied with: a client could start a live charge on a
		// staging clone (G-0293).
		if ( $this->plugin->get( \Cliezoo\Infrastructure\Jobs\SafeMode::class )->active() ) {
			throw ActionError::conflict( __( 'Payments are paused on this copy of the site.', 'cliezoo' ) );
		}
		// Starting a payment costs the studio a call to a provider, so it
		// is not something a link can be made to do over and over.
		if ( RateLimiter::hit( 'pay-start:' . (int) $invoice['id'] . ':' . Request::ip(), 20, 600 ) ) {
			throw ActionError::rate_limited( __( 'Too many attempts. Please wait a few minutes.', 'cliezoo' ), 600 );
		}

		$account = $this->plugin->get( Gateways::class )->account_for( $provider );
		if ( ! $account || 'connected' !== (string) $account['status'] || empty( $account['is_active'] ) ) {
			throw ActionError::validation( __( 'That way of paying is not available.', 'cliezoo' ) );
		}
		$ways = array_column( $this->ways( $invoice ), 'provider' );
		if ( ! in_array( $provider, $ways, true ) ) {
			throw ActionError::validation( __( 'That way of paying is not available.', 'cliezoo' ) );
		}

		// A draft is not a bill yet. The same reason sending one is refused:
		// what it says can still change, so money against it is money
		// against a number nobody has been told is final.
		if ( empty( $invoice['finalized_at'] ) ) {
			throw ActionError::validation( __( 'This invoice is not finished, so it cannot be paid yet.', 'cliezoo' ) );
		}
		// Nor is a cancelled one: the page says it cannot be paid, and
		// the link agrees.
		if ( in_array( (string) $invoice['status'], array( 'void', 'uncollectible' ), true ) ) {
			throw ActionError::validation( __( 'This invoice was cancelled, so there is nothing to pay.', 'cliezoo' ) );
		}

		// Part payment is the studio's decision, not the client's.
		$due  = (int) ( $invoice['due_total'] ?? 0 );
		$part = (bool) ( $invoice['allow_partial'] ?? false );
		if ( $amount > 0 && ! $part ) {
			$amount = $due;
		}
		// And never more than is owed. Overpaying by hand is one thing —
		// the studio can see it happen and turn it into a credit note.
		// Overpaying through a link, because a box wanted pence and was
		// given pounds, is money taken from a stranger that somebody then
		// has to notice and give back.
		if ( $amount > $due ) {
			$amount = $due;
		}
		if ( $amount > 0 && $part ) {
			$least = (int) ( $invoice['minimum_payment'] ?? 0 );
			// The least a part payment may be, but not more than is left:
			// 30 owing under a minimum of 50 is paid off with 30.
			if ( $least > 0 && $amount < $least && $amount < $due ) {
				throw ActionError::validation(
					__( 'That is less than this invoice can be part paid with.', 'cliezoo' )
				);
			}
		}

		return $this->plugin->get( Gateways::class )->start(
			$invoice,
			(array) $account,
			// Back from paying, the page knows to ask again until the
			// payment has landed rather than say it is still owed (G-0264).
			add_query_arg( 'returned', '1', PublicLinks::url( 'invoice', $token ) ),
			PublicLinks::url( 'invoice', $token ),
			$amount
		);
	}

	/**
	 * A client saying they have paid by hand.
	 *
	 * This records a claim, not a payment. The studio is told, looks at its
	 * bank, and records the money itself — because only the studio can see
	 * whether it arrived, and an invoice that marked itself paid on the
	 * client's word would be a hole anybody with the link could walk
	 * through.
	 *
	 * @param string               $token     The token.
	 * @param string               $passcode  The passcode.
	 * @param string               $method    What they say they used.
	 * @param string               $reference What they say it says.
	 * @param array<string, mixed> $receipt   A picture or PDF of the payment, where one came.
	 * @return array<string, mixed>
	 * @throws ActionError When the link is gone or asked too often.
	 */
	public function report_paid( string $token, string $passcode, string $method, string $reference, array $receipt = array() ): array {
		list( $link, $invoice ) = $this->invoice_for( $token, $passcode );
		if ( ! empty( $link['needs_passcode'] ) ) {
			return array( 'needs_passcode' => true );
		}
		if ( RateLimiter::hit( 'pay-report:' . (int) $invoice['id'] . ':' . Request::ip(), 5, 3600 ) ) {
			throw ActionError::rate_limited( __( 'That has already been reported. The studio has been told.', 'cliezoo' ), 3600 );
		}

		$this->plugin->service( 'payment_attempts' )->repository()->insert(
			array(
				'invoice_id' => (int) $invoice['id'],
				'provider'   => 'manual',
				'reference'  => mb_substr( $reference, 0, 190 ),
				'currency'   => (string) ( $invoice['currency'] ?? '' ),
				'amount'     => (int) ( $invoice['due_total'] ?? 0 ),
				'status'     => 'reported',
				'message'    => mb_substr( $method, 0, 255 ),
			) + ( $receipt && UPLOAD_ERR_NO_FILE !== (int) ( $receipt['error'] ?? UPLOAD_ERR_NO_FILE )
				? array( 'receipt_file_id' => $this->keep_receipt( $invoice, $receipt ) )
				: array() )
		);
		$this->tell(
			'payment.reported',
			$invoice,
			__( 'A client says they have paid an invoice.', 'cliezoo' )
		);

		return array( 'reported' => true );
	}

	/**
	 * Keeps the receipt a client sent with "I've paid": a picture or a PDF,
	 * small, checked as every upload is, and limited across the site. It is
	 * the client's own word, so it is filed with the claim and never moves
	 * the balance — only the studio confirming does.
	 *
	 * @param array<string, mixed> $invoice The invoice.
	 * @param array<string, mixed> $file    The upload.
	 * @return int The file's row id.
	 * @throws ActionError When it is not a receipt this takes.
	 */
	private function keep_receipt( array $invoice, array $file ): int {
		if ( RateLimiter::hit( 'pay_receipt|site', 200, HOUR_IN_SECONDS ) ) {
			throw ActionError::rate_limited( __( 'Too many files have been sent just now. Report the payment without one, or try again later.', 'cliezoo' ), HOUR_IN_SECONDS );
		}
		$tmp  = (string) ( $file['tmp_name'] ?? '' );
		$name = (string) ( $file['name'] ?? '' );
		/** This filter is documented in src/Platform/Forms/FormUploads.php */
		$received = (bool) apply_filters( 'cliezoo_upload_received', '' !== $tmp && is_uploaded_file( $tmp ), $tmp );
		if ( UPLOAD_ERR_OK !== (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) || ! $received ) {
			throw ActionError::validation( __( 'That file did not arrive. Please choose it again.', 'cliezoo' ) );
		}
		if ( ! in_array( strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) ), array( 'jpg', 'jpeg', 'png', 'webp', 'heic', 'pdf' ), true ) ) {
			throw ActionError::validation( __( 'A receipt here is a picture or a PDF.', 'cliezoo' ) );
		}
		$size = (int) filesize( $tmp );
		if ( $size <= 0 || $size > 5 * MB_IN_BYTES ) {
			throw ActionError::validation( __( 'A receipt here can be up to 5 MB.', 'cliezoo' ) );
		}
		$uploads = $this->plugin->get( Uploads::class );
		$uploads->assert_room( $size );
		// Checked whole, in memory, before any copy of it is written.
		FileValidator::check_whole( (string) file_get_contents( $tmp ), $name ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- PHP's own upload, at most 5 MB.
		$copy = Uploads::temp_file( 'receipt' );
		try {
			if ( ! copy( $tmp, $copy ) ) {
				throw ActionError::validation( __( 'That file did not arrive. Please choose it again.', 'cliezoo' ) );
			}
			FileValidator::validate( $copy, $name );
			$row = $uploads->store_generated(
				$copy,
				$name,
				array(
					'purpose'     => 'payment_receipt',
					'object_type' => 'invoices',
					'object_id'   => (int) $invoice['id'],
					'client_id'   => (int) ( $invoice['client_id'] ?? 0 ) > 0 ? (int) $invoice['client_id'] : null,
					'created_by'  => (int) ( $invoice['owner_id'] ?? 0 ) > 0 ? (int) $invoice['owner_id'] : null,
				)
			);
		} finally {
			wp_delete_file( $copy );
		}
		return (int) $row['id'];
	}

	/**
	 * The QR for one manual method, to whoever holds the link.
	 *
	 * Whoever can see the invoice can see how to pay it, so the page's own
	 * token is the whole check. The picture is streamed rather than given
	 * an address of its own, because an address of its own would outlive
	 * the link it came from.
	 *
	 * @param string $token    The token.
	 * @param string $passcode The passcode.
	 * @param string $method   The manual method.
	 * @return \WP_REST_Response
	 */
	public function qr( string $token, string $passcode, string $method ): \WP_REST_Response {
		try {
			list( $link, $invoice ) = $this->invoice_for( $token, $passcode );
		} catch ( ActionError $error ) {
			return new \WP_REST_Response( null, $error->status );
		}
		if ( ! empty( $link['needs_passcode'] ) ) {
			return new \WP_REST_Response( null, 403 );
		}
		// Only a way this page offers: one switched off, or one that cannot
		// take this invoice's money, is not a way to pay it.
		if ( ! in_array( $method, array_column( $this->manual( $token, (string) ( $invoice['currency'] ?? '' ), $invoice ), 'uid' ), true ) ) {
			return new \WP_REST_Response( null, 404 );
		}
		$row  = $this->plugin->service( 'manual_payment_methods' )->repository()->find_by_uid( $method );
		$file = $row ? $this->plugin->service( 'files' )->repository()->find( (int) ( $row['qr_file_id'] ?? 0 ) ) : null;
		if ( ! $file || ! Downloads::is_image( (string) $file['mime'] ) ) {
			return new \WP_REST_Response( null, 404 );
		}
		return Downloads::stream_response(
			(array) $file,
			(string) $file['object_key'],
			(string) $file['mime'],
			true,
			'private, max-age=300'
		);
	}

	/**
	 * Tells whoever is watching the invoice.
	 *
	 * @param string               $event   The catalogue event.
	 * @param array<string, mixed> $invoice The invoice row.
	 * @param string               $title   What to say.
	 * @return void
	 */
	private function tell( string $event, array $invoice, string $title ): void {
		$who = array_filter(
			array(
				(int) ( $invoice['owner_id'] ?? 0 ),
				(int) ( $invoice['created_by'] ?? 0 ),
			)
		);
		if ( ! $who ) {
			return;
		}
		$this->plugin->get( Notifier::class )->notify(
			$event,
			$who,
			array(
				'title'       => $title,
				'body'        => (string) ( $invoice['number'] ?? '' ),
				'object_type' => 'invoices',
				'object_id'   => (int) $invoice['id'],
				'path'        => 'invoices/' . (string) $invoice['uid'],
			)
		);
	}
}
