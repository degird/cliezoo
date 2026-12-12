<?php
/**
 * Sending an invoice, and chasing it.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Invoices;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Plugin;
use Cliezoo\Infrastructure\Mail\Mailer;
use Cliezoo\Platform\Emails\Outbox;
use Cliezoo\Platform\Money\Currencies;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Permissions\Policy;
use Cliezoo\Platform\Records\PublicLinks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML (decision record 0002).

/**
 * Putting an invoice in front of the person who has to pay it.
 *
 * An invoice that has not been sent is not owed yet, so sending is a
 * decision with a time on it rather than a side effect of finalising.
 * A studio often finalises a batch on Friday and sends them on Monday, and
 * more to the point: a draft that was emailed by accident cannot be
 * un-emailed, so the two are separate acts on purpose.
 *
 * What goes with it is a link, and the invoice as a PDF for the client's
 * records (invoices.attach_pdf). The PDF is out of date the moment a payment
 * arrives against it; the link shows what is owed now, and says when it was
 * paid.
 */
final class InvoiceSending {

	/**
	 * The wordings an invoice can be sent in by hand.
	 */
	public const TEMPLATES = array( 'invoice_sent', 'invoice_reminder', 'invoice_due_soon', 'invoice_due_today', 'invoice_overdue' );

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
	 * Sends an invoice, or schedules it.
	 *
	 * @param Actor                $actor Who is sending it.
	 * @param string               $uid   The invoice.
	 * @param array<string, mixed> $in    to, cc, subject, message, at, post_to_conversation.
	 * @return array<string, mixed> What happened.
	 * @throws ActionError When it is not finalised, or there is nobody to send it to.
	 */
	public function send( Actor $actor, string $uid, array $in = array() ): array {
		$invoices = $this->plugin->service( 'invoices' );
		$row      = $invoices->load( $actor, $uid, Policy::UPDATE );

		// A draft has no number and may still change, so there is nothing
		// to send yet. This is the one guard that stops an unfinished
		// invoice reaching a client, and it cannot be undone afterwards.
		if ( empty( $row['finalized_at'] ) ) {
			throw ActionError::validation(
				__(
					'Finalise the invoice first. What has not been finalised can still change, and an email cannot be taken back.',
					'cliezoo'
				)
			);
		}

		$to = (string) ( $in['to'] ?? '' );
		if ( '' === $to ) {
			$to = $this->default_recipient( $row );
		}
		if ( '' === $to || ! is_email( $to ) ) {
			throw ActionError::validation(
				__(
					'There is no email address to send this to. Add one to the contact, or type one here.',
					'cliezoo'
				)
			);
		}

		// The link the client opens. Made once and reused, so chasing an
		// invoice three times does not send three different addresses.
		$link = $this->link( $actor, $row );

		$when  = (string) ( $in['at'] ?? '' );
		$delay = 0;
		if ( '' !== $when ) {
			$delay = strtotime( $when ) - time();
			if ( $delay < 0 ) {
				throw ActionError::validation(
					__( 'That moment has passed. Pick one still to come.', 'cliezoo' )
				);
			}
		}

		$cc = array_values(
			array_filter(
				array_map( 'trim', (array) ( $in['cc'] ?? array() ) ),
				static fn( $one ): bool => false !== is_email( (string) $one )
			)
		);

		// Files that go with it are the invoice's own, and each one a file
		// the sender may download: an attachment is a download that leaves
		// the building.
		$files = array();
		foreach ( (array) ( $in['files'] ?? array() ) as $uid ) {
			$file = $this->plugin->service( 'files' )->repository()->find_by_uid( (string) $uid );
			if ( ! $file || 'invoices' !== (string) ( $file['object_type'] ?? '' ) || (int) $file['object_id'] !== (int) $row['id'] ) {
				throw ActionError::validation( __( 'Only the invoice’s own files can be sent with it.', 'cliezoo' ) );
			}
			$files[] = (string) $uid;
		}
		$files    = $files ? array_column( $this->plugin->get( Outbox::class )->attachments( $actor, $files ), 'path' ) : array();
		$template = in_array( (string) ( $in['template'] ?? '' ), self::TEMPLATES, true ) ? (string) $in['template'] : 'invoice_sent';
		$due      = (string) ( $row['due_date'] ?? '' );
		$late     = '' !== $due ? (int) floor( ( strtotime( current_time( 'Y-m-d' ) ) - strtotime( $due ) ) / DAY_IN_SECONDS ) : 0;

		$this->plugin->get( Mailer::class )->queue(
			$template,
			$to,
			array(
				'number'       => (string) ( $row['number'] ?? '' ),
				'total'        => $this->amount( (int) ( $row['total'] ?? 0 ), $row ),
				'due'          => (string) ( $row['due_date'] ?? '' ),
				'message'      => (string) ( $in['message'] ?? '' ),
				'days_overdue' => max( 0, $late ),
				'url'          => $link,
				'invoice_url'  => $link,
				// An invoice goes to the client: their subject and words, as
				// the preview "as a client" shows (F-0336).
				'is_client'    => true,
			) + $this->sender_of( $row ),
			array(
				'object_type'      => 'invoices',
				'object_id'        => (int) $row['id'],
				'client_id'        => (int) ( $row['client_id'] ?? 0 ),
				'category'         => 'invoice',
				// A recurring invoice sent by the system is still automatic.
				'by_hand'          => ! $actor->is_system(),
				'cc'               => $cc,
				'override_subject' => (string) ( $in['subject'] ?? '' ),
				'attachments'      => $files,
				// When it actually goes, the invoice is sent: scheduled, that
				// is later than this call, and it used to be never.
				'marks_sent'       => true,
				// The invoice as a PDF, made when the email goes so it says
				// what is owed then. The link stays the live answer.
				'pdf'              => $this->plugin->settings()->get( 'invoices', 'attach_pdf', true ) ? array( 'invoice', (int) $row['id'] ) : null,
			) + ( $delay > 0 && ! empty( $in['post_to_conversation'] )
				// Scheduled: said in the conversation when it goes, by whoever sent it.
				? array(
					'post_to_conversation' => $link,
					'posted_by'            => (int) $actor->member_id,
				)
				: array() ),
			max( 0, $delay )
		);

		// Scheduled is not sent. Saying otherwise would make the list show
		// money as chased when nothing has left the building.
		if ( $delay > 0 ) {
			return array(
				'scheduled_for' => gmdate( 'c', time() + $delay ),
				'to'            => $to,
				'cc'            => $cc,
				'url'           => $link,
			);
		}

		$this->mark_sent( (int) $row['id'] );

		if ( ! empty( $in['post_to_conversation'] ) ) {
			$this->post_to_conversation( (int) $actor->member_id, $row, $link );
		}

		return array(
			'sent_at' => gmdate( 'c' ),
			'to'      => $to,
			'cc'      => $cc,
			'url'     => $link,
		);
	}

	/**
	 * Chases an invoice that has not been paid.
	 *
	 * The rule worth being careful about is the one that stops it: an
	 * invoice with nothing left owing is never chased, whatever a schedule
	 * says. Chasing somebody for money they have already paid is the
	 * single most expensive email a studio can send, and it is always a
	 * race between a reminder that was queued and a payment that landed —
	 * so what is owed is read now, not when the reminder was written.
	 *
	 * @param Actor  $actor   Who is chasing.
	 * @param string $uid     The invoice.
	 * @param string $message Anything to add.
	 * @return array<string, mixed> What happened.
	 * @throws ActionError When it was never sent, or there is nobody to chase.
	 */
	public function remind( Actor $actor, string $uid, string $message = '' ): array {
		$invoices = $this->plugin->service( 'invoices' );
		$row      = $invoices->load( $actor, $uid, Policy::UPDATE );

		if ( empty( $row['sent_at'] ) ) {
			throw ActionError::validation(
				__( 'This invoice has not been sent yet, so there is nothing to chase.', 'cliezoo' )
			);
		}

		// Read now rather than trusted from when the reminder was queued.
		$due = (int) ( $row['due_total'] ?? 0 );
		if ( $due <= 0 || in_array( (string) ( $row['status'] ?? '' ), array( 'paid', 'void', 'refunded', 'uncollectible' ), true ) ) {
			return array(
				'reminded' => false,
				'because'  => __( 'Nothing is owing on this invoice.', 'cliezoo' ),
			);
		}
		// An argument is not a debt to chase. Chasing somebody in the middle
		// of one is how an argument becomes a lost client.
		if ( 'disputed' === (string) ( $row['status'] ?? '' ) ) {
			return array(
				'reminded' => false,
				'because'  => __( 'This invoice is in dispute, so nobody was chased.', 'cliezoo' ),
			);
		}

		$to = $this->default_recipient( $row );
		if ( '' === $to || ! is_email( $to ) ) {
			throw ActionError::validation(
				__( 'There is no email address to chase this at.', 'cliezoo' )
			);
		}

		$this->plugin->get( Mailer::class )->queue(
			'invoice_reminder',
			$to,
			$this->reminder_context( $row ) + array( 'message' => $message ),
			array(
				'object_type' => 'invoices',
				'object_id'   => (int) $row['id'],
				'client_id'   => (int) ( $row['client_id'] ?? 0 ),
				'category'    => 'invoice',
			)
		);

		return array(
			'reminded' => true,
			'to'       => $to,
			'owing'    => $due,
		);
	}

	/**
	 * An amount as the client reads it, in the invoice's currency. The
	 * {{total}} an email offered was the stored minor units: "150000" for
	 * $1,500.00 (D-0346).
	 *
	 * @param int                  $minor Minor units.
	 * @param array<string, mixed> $row   The invoice.
	 * @return string
	 */
	private function amount( int $minor, array $row ): string {
		$currency = (string) ( $row['currency'] ?? '' );
		return Currencies::format( $minor, '' !== $currency ? $currency : 'USD', (array) $this->plugin->settings()->all( 'workspace' ) );
	}

	/**
	 * What a reminder email about this invoice knows.
	 *
	 * Shared by the one a studio sends by hand and the ones the schedule
	 * sends on its own, so the two cannot drift into saying different
	 * things about the same invoice. The amount is read now rather than
	 * carried from when the reminder was planned, because a part payment
	 * may have arrived in between and chasing the whole of it would be
	 * wrong by exactly that much.
	 *
	 * @param array<string, mixed> $row The invoice row.
	 * @return array<string, mixed>
	 */
	public function reminder_context( array $row ): array {
		// The link the client opens, made once and reused, so chasing an
		// invoice three times does not send three addresses.
		$link = $this->link( Actor::system(), $row );
		$due  = (string) ( $row['due_date'] ?? '' );
		return array(
			'number'       => (string) ( $row['number'] ?? '' ),
			'total'        => $this->amount( (int) ( $row['due_total'] ?? 0 ), $row ),
			'due'          => $due,
			'url'          => $link,
			'invoice_url'  => $link,
			// Days since it was due, in the studio's own today; 0 before then.
			'days_overdue' => '' === $due
				? 0
				: max( 0, (int) floor( ( strtotime( current_time( 'Y-m-d' ) ) - strtotime( $due ) ) / DAY_IN_SECONDS ) ),
		) + $this->sender_of( $row );
	}

	/**
	 * Who an email about an invoice comes from, by name: whoever raised it,
	 * or the workspace's own sender when nobody is on it.
	 *
	 * @param array<string, mixed> $row The invoice row.
	 * @return array{sender_name: string, sender_email: string}
	 */
	private function sender_of( array $row ): array {
		$member = empty( $row['created_by'] ) ? null : $this->plugin->service( 'members' )->repository()->find( (int) $row['created_by'] );
		$user   = is_array( $member ) ? get_userdata( (int) $member['user_id'] ) : false;
		$email  = $this->plugin->settings()->all( 'email' );
		return array(
			'sender_name'  => $user ? (string) $user->display_name : (string) ( $email['sender_name'] ?? '' ),
			'sender_email' => $user ? (string) $user->user_email : (string) ( $email['from_address'] ?? '' ),
		);
	}

	/**
	 * Writes down that it went, once.
	 *
	 * Sending again — a chaser, a second copy to a colleague — does not
	 * move the date it first went out, because "when was this sent" means
	 * the first time and is what a late payment is counted from.
	 *
	 * @param int $id Invoice row id.
	 * @return void
	 */
	public function mark_sent( int $id ): void {
		$invoices = $this->plugin->service( 'invoices' );
		$row      = (array) $invoices->repository()->find( $id );
		$changes  = array();
		if ( empty( $row['sent_at'] ) ) {
			$changes['sent_at'] = gmdate( 'Y-m-d H:i:s' );
		}
		if ( in_array( (string) ( $row['status'] ?? '' ), array( 'open', 'draft' ), true ) ) {
			$changes['status'] = 'sent';
		}
		if ( $changes ) {
			$invoices->repository()->update( $id, $changes );
			/**
			 * An invoice has just been sent for the first time: written
			 * straight to the record, so it is not a record update anybody
			 * hears.
			 *
			 * @param array $invoice The invoice, as it is now.
			 * @param array $before  The invoice as it was.
			 */
			do_action( 'cliezoo_invoice_sent', (array) $invoices->repository()->find( $id ), $row );
		}
	}

	/**
	 * The address this would go to if nobody says otherwise.
	 *
	 * @param array<string, mixed> $row The invoice.
	 * @return string
	 */
	private function default_recipient( array $row ): string {
		$contact = (int) ( $row['contact_id'] ?? 0 );
		if ( $contact > 0 ) {
			$found = $this->plugin->service( 'contacts' )->repository()->find( $contact );
			if ( is_array( $found ) && ! empty( $found['email'] ) ) {
				return (string) $found['email'];
			}
		}
		$client = (int) ( $row['client_id'] ?? 0 );
		if ( $client > 0 ) {
			$found = $this->plugin->service( 'clients' )->repository()->find( $client );
			if ( is_array( $found ) && ! empty( $found['email'] ) ) {
				return (string) $found['email'];
			}
		}
		return '';
	}

	/**
	 * Tells a client about a credit note.
	 *
	 * A credit the client does not know they have is a credit that turns up
	 * in the next conversation as a disagreement about the balance. So this
	 * is an act somebody chooses, like sending an invoice, and it says what
	 * the credit is for and what can be done with it.
	 *
	 * @param Actor                $actor Who is sending it.
	 * @param string               $uid   The credit note.
	 * @param array<string, mixed> $in    to, cc, message.
	 * @return array<string, mixed> What happened.
	 * @throws ActionError When there is nobody to send it to.
	 */
	public function send_credit_note( Actor $actor, string $uid, array $in = array() ): array {
		$notes = $this->plugin->service( 'credit_notes' );
		$row   = $notes->load( $actor, $uid, Policy::UPDATE );

		$to = (string) ( $in['to'] ?? '' );
		if ( '' === $to ) {
			$to = $this->default_recipient( $row );
		}
		if ( '' === $to || ! is_email( $to ) ) {
			throw ActionError::validation(
				__(
					'There is no email address to send this to. Add one to the client, or type one here.',
					'cliezoo'
				)
			);
		}

		$cc = array_values(
			array_filter(
				array_map( 'trim', (array) ( $in['cc'] ?? array() ) ),
				static fn( $one ): bool => false !== is_email( (string) $one )
			)
		);

		// The invoice it relates to, by its number rather than its id: the
		// client knows the number and has never seen the id.
		$invoice = '';
		if ( ! empty( $row['invoice_id'] ) ) {
			$found = $this->plugin->service( 'invoices' )->repository()->find( (int) $row['invoice_id'] );
			if ( is_array( $found ) ) {
				$invoice = (string) ( $found['number'] ?? '' );
			}
		}

		$this->plugin->get( Mailer::class )->queue(
			'credit_note',
			$to,
			array(
				'number'  => (string) ( $row['number'] ?? '' ),
				// Written the way money is written, not in minor units: a
				// client reading "for 10000" has been sent a bug.
				'amount'  => Currencies::format(
					(int) ( $row['amount'] ?? 0 ),
					(string) ( $row['currency'] ?? '' )
				),
				'reason'  => (string) ( $row['reason'] ?? '' ),
				'invoice' => $invoice,
				'message' => (string) ( $in['message'] ?? '' ),
				'url'     => $this->portal_link(),
			),
			array(
				'object_type' => 'credit_notes',
				'object_id'   => (int) $row['id'],
				'client_id'   => (int) ( $row['client_id'] ?? 0 ),
				'category'    => 'invoice',
				'cc'          => $cc,
			)
		);

		return array(
			'sent_at' => gmdate( 'c' ),
			'to'      => $to,
			'cc'      => $cc,
		);
	}

	/**
	 * Where a client reads their own account.
	 *
	 * The portal rather than a link of its own: a credit note is not a page
	 * a stranger should be able to open, and the client already has a way in.
	 *
	 * @return string
	 */
	private function portal_link(): string {
		return home_url( '/portal/billing' );
	}

	/**
	 * The address the client opens, made once and kept.
	 *
	 * @param Actor                $actor Who is sending.
	 * @param array<string, mixed> $row   The invoice.
	 * @return string
	 */
	private function link( Actor $actor, array $row ): string {
		$links = $this->plugin->get( PublicLinks::class );
		$found = $links->for_record( $actor, 'invoices', (string) $row['uid'] );
		foreach ( (array) ( $found['links'] ?? $found ) as $one ) {
			if ( is_array( $one ) && ! empty( $one['url'] ) && 'invoice' === ( $one['purpose'] ?? '' ) ) {
				return (string) $one['url'];
			}
		}
		$made = $links->create(
			$actor,
			array(
				'object_type' => 'invoices',
				'uid'         => (string) $row['uid'],
				'purpose'     => 'invoice',
			)
		);
		return (string) ( $made['url'] ?? '' );
	}

	/**
	 * Puts the invoice in the client's conversation, where they are
	 * already talking to the studio.
	 *
	 * @param int                  $member Who is sending (their member id, or 0).
	 * @param array<string, mixed> $row    The invoice.
	 * @param string               $link   The address the client opens.
	 * @return void
	 */
	private function post_to_conversation( int $member, array $row, string $link ): void {
		if ( ! $this->plugin->entities()->has( 'conversations' ) ) {
			return;
		}
		$client = (int) ( $row['client_id'] ?? 0 );
		if ( $client <= 0 ) {
			return;
		}
		$found = $this->plugin->service( 'conversations' )->repository()->first(
			array( 'client_id' => $client )
		);
		if ( ! is_array( $found ) ) {
			return;
		}
		$this->plugin->service( 'comments' )->repository()->insert(
			array(
				'object_type' => 'conversations',
				'object_id'   => (int) $found['id'],
				'body'        => sprintf(
					/* translators: 1: the invoice number, 2: a web address. */
					__( 'Invoice %1$s is ready: %2$s', 'cliezoo' ),
					(string) ( $row['number'] ?? '' ),
					$link
				),
			),
			$member > 0 ? $member : null
		);
	}

	/**
	 * A scheduled send that asked to be said in the client's conversation,
	 * said now that its email has gone.
	 *
	 * @param int                  $id   The invoice.
	 * @param array<string, mixed> $meta The sent email's meta.
	 * @return void
	 */
	public function posted_when_sent( int $id, array $meta ): void {
		$row = $this->plugin->service( 'invoices' )->repository()->find( $id );
		if ( is_array( $row ) && '' !== (string) ( $meta['post_to_conversation'] ?? '' ) ) {
			$this->post_to_conversation( (int) ( $meta['posted_by'] ?? 0 ), $row, (string) $meta['post_to_conversation'] );
		}
	}
}
