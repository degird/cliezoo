<?php
/**
 * Writing to one person, from inside the record they are about.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Emails;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\CustomFields\CustomFields;
use Cliezoo\Infrastructure\Jobs\Jobs;
use Cliezoo\Infrastructure\Mail\EmailLayout;
use Cliezoo\Infrastructure\Mail\Mailer;
use Cliezoo\Infrastructure\Mail\MarketingConsent;
use Cliezoo\Infrastructure\Mail\TemplateEngine;
use Cliezoo\Infrastructure\Storage\StorageDriverRegistry;
use Cliezoo\Platform\Activity\ActivityLog;
use Cliezoo\Platform\Members\Members;
use Cliezoo\Platform\Money\Currencies;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Permissions\Policy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML (decision record 0002).

/**
 * One email to one person, written where the work is.
 *
 * Both competitors make you leave for your mail client and come back, and
 * the record never learns that the email happened. So the studio's own
 * history of a client is whatever somebody remembered to paste into a
 * note.
 *
 * Here the email is written against a record — a client, a project, an
 * invoice — and lands in that record's own history because it was sent
 * through the same log every other email goes through. It looks like the
 * workspace's other mail, because it is drawn with the same layout and
 * the same branding: a client should not be able to tell which of a
 * studio's emails were automatic.
 *
 * What it is not is a mailing list. One email, one person, written by a
 * person. Sequences and bulk sending are Pro, and the permission that
 * lets somebody send this one does not let them send a thousand.
 */
final class Outbox {

	/**
	 * How far ahead one can be scheduled. A year is already absurd; the
	 * point is that a typo in a date cannot queue something for 2226.
	 */
	private const FURTHEST = 365 * DAY_IN_SECONDS;

	/**
	 * What a letter written here may carry: the formatting the composer
	 * writes, and links. No images, styles, forms or scripts.
	 */
	private const TAGS = array(
		'p'          => array(),
		'br'         => array(),
		'strong'     => array(),
		'b'          => array(),
		'em'         => array(),
		'i'          => array(),
		's'          => array(),
		'del'        => array(),
		'u'          => array(),
		'a'          => array(
			'href'  => true,
			'title' => true,
		),
		'ul'         => array(),
		'ol'         => array(),
		'li'         => array(),
		'blockquote' => array(),
		'code'       => array(),
		'pre'        => array(),
		'hr'         => array(),
	);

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
	 * The record an email is about, checked against the sender.
	 *
	 * @param Actor                $actor Who is writing.
	 * @param array<string, mixed> $in    about, uid.
	 * @return array<string, mixed> type, row, client_id — or an empty array.
	 * @throws ActionError When the record is not theirs to see.
	 */
	private function about( Actor $actor, array $in ): array {
		$type = (string) ( $in['about'] ?? '' );
		$uid  = (string) ( $in['uid'] ?? '' );
		if ( '' === $type || '' === $uid ) {
			return array();
		}
		if ( ! $this->plugin->entities()->has( $type ) ) {
			throw ActionError::not_found();
		}
		$entity = $this->plugin->entities()->get( $type );
		$row    = $this->plugin->service( $type )->load( $actor, $uid, Policy::VIEW );
		$client = '' !== $entity->client_field
			? (int) ( $row[ $entity->client_field ] ?? 0 )
			: ( 'clients' === $type ? (int) $row['id'] : 0 );
		return array(
			'type'   => $type,
			'row'    => $row,
			'client' => $client,
		);
	}

	/**
	 * What the variables in a message stand for.
	 *
	 * Deliberately small: the person writing is looking at the record, so
	 * the only things worth having are the ones they would otherwise have
	 * to copy — who it is to, who it is from, and what it is about.
	 *
	 * @param Actor                $actor Who is writing.
	 * @param array<string, mixed> $about What it is about.
	 * @param string               $to    Who it is to.
	 * @return array<string, mixed>
	 */
	public function variables( Actor $actor, array $about, string $to ): array {
		$member = $actor->member_id > 0
			? $this->plugin->service( 'members' )->repository()->find( $actor->member_id )
			: null;
		$client = ! empty( $about['client'] )
			? $this->plugin->service( 'clients' )->repository()->find( (int) $about['client'] )
			: null;
		$row    = (array) ( $about['row'] ?? array() );
		// The person it is going to, when they are a contact here: what they
		// like to be called, or their whole name — never a guessed first half.
		$person = $this->plugin->entities()->has( 'contacts' )
			? $this->plugin->service( 'contacts' )->repository()->first( array( 'email' => $to ) )
			: null;
		$named  = is_array( $person ) ? (string) ( $person['name'] ?? '' ) : '';

		return array(
			'to'        => $to,
			'sender'    => array(
				'name'  => (string) ( $member['name'] ?? '' ),
				'email' => (string) ( $member['email'] ?? '' ),
			),
			'client'    => array(
				'name'   => (string) ( $client['name'] ?? '' ),
				// The studio's own fields, by key: {{client.custom.po_number}}.
				'custom' => $this->custom( 'clients', (int) ( $client['id'] ?? 0 ) ),
			),
			'contact'   => array(
				'name'       => $named,
				'first_name' => is_array( $person ) && '' !== trim( (string) ( $person['preferred_name'] ?? '' ) )
					? trim( (string) $person['preferred_name'] )
					: $named,
			),
			'workspace' => array(
				'name' => (string) $this->plugin->settings()->get( 'workspace', 'name', '' ),
			),
			'record'    => array(
				'title'  => (string) ( $row['title'] ?? $row['name'] ?? $row['number'] ?? '' ),
				'number' => (string) ( $row['number'] ?? '' ),
				'custom' => $this->custom( (string) ( $about['type'] ?? '' ), (int) ( $row['id'] ?? 0 ) ),
			),
		) + $this->of_its_kind( (string) ( $about['type'] ?? '' ), $row );
	}

	/**
	 * A record's custom fields as words, where the workspace has any.
	 *
	 * @param string $entity Entity name.
	 * @param int    $id     Row id.
	 * @return array<string, string>
	 */
	private function custom( string $entity, int $id ): array {
		if ( '' === $entity || $id <= 0 || ! $this->plugin->container()->has( CustomFields::class ) ) {
			return array();
		}
		return $this->plugin->get( CustomFields::class )->words( $entity, $id );
	}

	/**
	 * What an email about one kind of record can say about it, by name:
	 * {{invoice.amount}}, {{invoice.days_overdue}}, {{deal.value}}.
	 *
	 * Money as a client reads it, in the record's own currency, and dates as
	 * the workspace writes them. Nothing for a kind with nothing of its own.
	 *
	 * @param string               $type The kind of record.
	 * @param array<string, mixed> $row  The record.
	 * @return array<string, array<string, string>>
	 */
	private function of_its_kind( string $type, array $row ): array {
		if ( ! $row ) {
			return array();
		}
		$currency = (string) ( $row['currency'] ?? '' );
		$money    = static fn( $minor ): string => null === $minor || '' === $minor ? '' : Currencies::format( (int) $minor, $currency );
		$day      = static fn( $date ): string => empty( $date ) ? '' : (string) wp_date( (string) get_option( 'date_format' ), (int) strtotime( (string) $date . ' 12:00:00 UTC' ) );
		switch ( $type ) {
			case 'invoices':
				$due  = (string) ( $row['due_date'] ?? '' );
				$late = '' !== $due && (int) ( $row['due_total'] ?? 0 ) > 0
					? max( 0, (int) floor( ( strtotime( current_time( 'Y-m-d' ) ) - strtotime( $due ) ) / DAY_IN_SECONDS ) )
					: 0;
				return array(
					'invoice' => array(
						'number'       => (string) ( $row['number'] ?? '' ),
						'amount'       => $money( $row['total'] ?? null ),
						'due'          => $money( $row['due_total'] ?? null ),
						'due_date'     => $day( $due ),
						'days_overdue' => (string) $late,
					),
				);
			case 'documents':
				return array(
					'document' => array(
						'name'    => (string) ( $row['name'] ?? '' ),
						'number'  => (string) ( $row['number'] ?? '' ),
						'value'   => $money( $row['value'] ?? null ),
						'expires' => $day( $row['expires_on'] ?? '' ),
					),
				);
			case 'deals':
				return array(
					'deal' => array(
						'name'  => (string) ( $row['name'] ?? '' ),
						'value' => $money( $row['value'] ?? null ),
					),
				);
			case 'projects':
				return array(
					'project' => array(
						'name'     => (string) ( $row['name'] ?? '' ),
						'due_date' => $day( $row['due_date'] ?? '' ),
					),
				);
		}
		return array();
	}

	/**
	 * Sends one email, or schedules it.
	 *
	 * @param Actor                $actor Who is writing.
	 * @param array<string, mixed> $in    to, cc, subject, body, about, uid, at, attachments.
	 * @return array<string, mixed> What happened.
	 * @throws ActionError When there is nobody to write to, or the moment has passed.
	 */
	public function send( Actor $actor, array $in ): array {
		$to = sanitize_email( (string) ( $in['to'] ?? '' ) );
		if ( '' === $to || ! is_email( $to ) ) {
			throw ActionError::validation( __( 'That is not an address this can be sent to.', 'cliezoo' ) );
		}
		$subject = trim( (string) ( $in['subject'] ?? '' ) );
		$body    = trim( (string) ( $in['body'] ?? '' ) );
		if ( '' === $subject || '' === $body ) {
			throw ActionError::validation( __( 'An email needs a subject and something to say.', 'cliezoo' ) );
		}
		// Somebody who unsubscribed gets no email nobody wrote by hand: an
		// automation's follow-up, or an agent's (§31). A person writing to
		// them still can.
		if ( in_array( $actor->channel, array( 'automation', 'ability' ), true ) && null !== $this->plugin->get( MarketingConsent::class )->unsubscribed( $to ) ) {
			throw ActionError::conflict( __( 'This address unsubscribed, so nothing automated is sent to it.', 'cliezoo' ) );
		}

		$about     = $this->about( $actor, $in );
		$variables = $this->variables( $actor, $about, $to );

		$cc  = $this->addresses( (array) ( $in['cc'] ?? array() ) );
		$bcc = $this->addresses( (array) ( $in['bcc'] ?? array() ) );

		$delay = 0;
		$at    = (string) ( $in['at'] ?? '' );
		if ( '' !== $at ) {
			$when = strtotime( $at );
			if ( ! $when ) {
				throw ActionError::validation( __( 'That is not a moment this can be sent at.', 'cliezoo' ) );
			}
			$delay = $when - time();
			if ( $delay <= 0 ) {
				throw ActionError::validation( __( 'That moment has already passed.', 'cliezoo' ) );
			}
			if ( $delay > self::FURTHEST ) {
				throw ActionError::validation( __( 'That is further ahead than an email can be scheduled.', 'cliezoo' ) );
			}
		}

		$files = $this->attachments( $actor, (array) ( $in['attachments'] ?? array() ) );
		$made  = $this->compose( $subject, $body, $variables );

		$meta = array(
			'category'    => 'personal',
			'cc'          => $cc,
			'bcc'         => $bcc,
			'attachments' => array_column( $files, 'path' ),
			'object_type' => (string) ( $about['type'] ?? '' ),
			'object_id'   => isset( $about['row']['id'] ) ? (int) $about['row']['id'] : null,
			'client_id'   => (int) ( $about['client'] ?? 0 ),
			'member_id'   => $actor->member_id,
		);

		if ( $delay > 0 ) {
			// Scheduled is not sent. It goes in the log as scheduled so the
			// record's history says one is coming, and the job does the
			// sending when the moment arrives.
			$row = $this->plugin->service( 'email_log' )->repository()->insert(
				array(
					'to_email'    => $to,
					'subject'     => mb_substr( $made['subject'], 0, 255 ),
					'category'    => 'personal',
					'status'      => 'scheduled',
					'object_type' => $meta['object_type'] ? $meta['object_type'] : null,
					'object_id'   => $meta['object_id'],
					'client_id'   => $meta['client_id'] ? $meta['client_id'] : null,
					'member_id'   => $actor->member_id ? $actor->member_id : null,
					'body_text'   => $made['text'],
					// The body as it will go, formatting and all. Kept here
					// rather than in the job, whose arguments have a size limit.
					'body_html'   => $made['body'],
					'sent_at'     => gmdate( 'Y-m-d H:i:s', time() + $delay ),
				)
			);
			$this->plugin->get( Jobs::class )->queue(
				'email_personal',
				array(
					'log'   => (int) $row['id'],
					'to'    => $to,
					'cc'    => $cc,
					'bcc'   => $bcc,
					'files' => array_column( $files, 'path' ),
					// Nobody wrote it by hand: checked against unsubscribes
					// again when it goes.
					'auto'  => in_array( $actor->channel, array( 'automation', 'ability' ), true ),
				),
				$delay
			);
			return array(
				'scheduled_for' => gmdate( 'c', time() + $delay ),
				'to'            => $to,
				'cc'            => $cc,
			);
		}

		$sent = $this->plugin->get( Mailer::class )->send(
			$to,
			$made['subject'],
			$made['html'],
			$made['text'],
			$meta
		);
		if ( $sent ) {
			$this->on_the_timeline( (string) $meta['object_type'], (int) $meta['object_id'], $to, $made['subject'], $actor );
		}

		return array(
			'sent_at' => $sent ? gmdate( 'c' ) : null,
			'sent'    => $sent,
			'to'      => $to,
			'cc'      => $cc,
		);
	}

	/**
	 * Sends one that was scheduled earlier.
	 *
	 * @param array<string, mixed> $args log, to, cc, files.
	 * @return void
	 */
	public function send_scheduled( array $args ): void {
		$log = $this->plugin->service( 'email_log' )->repository();
		$row = $log->find( (int) ( $args['log'] ?? 0 ) );
		// Anything but "scheduled" means somebody called it back, or it has
		// already gone: either way it does not go now.
		if ( ! $row || 'scheduled' !== (string) $row['status'] ) {
			return;
		}
		// An automated one to somebody who unsubscribed since it was
		// scheduled does not go.
		if ( ! empty( $args['auto'] ) && null !== $this->plugin->get( MarketingConsent::class )->unsubscribed( (string) $args['to'] ) ) {
			$log->update(
				(int) $row['id'],
				array(
					'status'    => 'suppressed',
					'error'     => 'Unsubscribed before it was sent.',
					'body_html' => null,
				)
			);
			return;
		}
		// What it was to carry is still here, or it does not go: a file
		// removed since it was scheduled was dropped without a word and the
		// email went without it (E-0415). Sending now already refuses.
		foreach ( (array) ( $args['files'] ?? array() ) as $path ) {
			if ( ! is_readable( (string) $path ) ) {
				$log->update(
					(int) $row['id'],
					array(
						'status'    => 'failed',
						'error'     => 'A file it was to carry is no longer there.',
						'body_html' => null,
					)
				);
				return;
			}
		}
		$kept   = (string) ( $row['body_html'] ?? '' );
		$html   = '' !== $kept
			? $this->layout( (string) $row['subject'], self::clean( $kept ) )
			: $this->compose( (string) $row['subject'], (string) $row['body_text'], array() )['html'];
		$mailer = $this->plugin->get( Mailer::class );
		$sent   = $mailer->send(
			(string) $args['to'],
			(string) $row['subject'],
			$html,
			(string) $row['body_text'],
			array(
				'category'    => 'personal',
				'cc'          => (array) ( $args['cc'] ?? array() ),
				'bcc'         => (array) ( $args['bcc'] ?? array() ),
				'attachments' => (array) ( $args['files'] ?? array() ),
				'object_type' => $row['object_type'],
				'object_id'   => $row['object_id'],
				'client_id'   => $row['client_id'],
				'member_id'   => $row['member_id'],
				'log_row'     => (int) $row['id'],
			)
		);
		// Gone (or held, or refused, as the log says): the words stay in
		// the log, the formatted copy is not needed.
		$log->update(
			(int) $row['id'],
			array(
				'status'    => $mailer->last_status(),
				'body_html' => null,
			)
		);
		if ( ! $sent ) {
			return;
		}

		// Written down as the person who scheduled it, not as the job that
		// happened to send it.
		$member = (int) ( $row['member_id'] ?? 0 );
		$person = $member > 0 ? $this->plugin->service( 'members' )->repository()->find( $member ) : null;
		$this->on_the_timeline(
			(string) ( $row['object_type'] ?? '' ),
			(int) ( $row['object_id'] ?? 0 ),
			(string) $args['to'],
			(string) $row['subject'],
			! empty( $person['user_id'] )
				? $this->plugin->get( Members::class )->actor_for( (int) $person['user_id'] )->via( 'system' )
				: Actor::system()
		);
	}

	/**
	 * The good addresses in a list somebody typed, and none of the rest.
	 *
	 * @param array<int, mixed> $given What was typed.
	 * @return string[]
	 */
	private function addresses( array $given ): array {
		$out = array();
		foreach ( $given as $one ) {
			$address = sanitize_email( (string) $one );
			if ( '' !== $address && is_email( $address ) ) {
				$out[] = $address;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Writes an email that went on the timeline of the record it was about.
	 *
	 * The email log is Settings' — a list of every message the site sent,
	 * read by whoever looks after delivery. The person who opens a deal or a
	 * client wants to see that somebody wrote to them, and when, on the
	 * record itself; and because an entry carries its client, it is on the
	 * client's timeline too. Never shown to the client: it is the studio's
	 * note that it wrote, not a copy of the message.
	 *
	 * @param string $type    The record's kind, or empty when about nothing.
	 * @param int    $id      The record.
	 * @param string $to      Who it went to.
	 * @param string $subject What it was called.
	 * @param Actor  $actor   Who sent it.
	 * @return void
	 */
	private function on_the_timeline( string $type, int $id, string $to, string $subject, Actor $actor ): void {
		// Written about no record (from the Inbox, say), it is still part of
		// the history of whoever it went to, when that is one known person.
		// It went on nobody's timeline (E-0422).
		if ( ( '' === $type || $id <= 0 ) && $this->plugin->entities()->has( 'contacts' ) ) {
			$people = $this->plugin->service( 'contacts' )->repository()->where( array( 'email' => $to ), 'id', 2 );
			if ( 1 === count( $people ) ) {
				$type = 'contacts';
				$id   = (int) $people[0]['id'];
			}
		}
		if ( '' === $type || $id <= 0 || ! $this->plugin->entities()->has( $type ) ) {
			return;
		}
		$row = $this->plugin->service( $type )->repository()->find( $id );
		if ( ! $row ) {
			return;
		}
		$said = sprintf(
			/* translators: 1: an email address, 2: the email's subject. */
			__( 'Emailed %1$s: %2$s', 'cliezoo' ),
			$to,
			$subject
		);
		$meta = array(
			'to'      => $to,
			'subject' => $subject,
		);
		$log  = $this->plugin->get( ActivityLog::class );
		$log->record( $this->plugin->entities()->get( $type ), (array) $row, 'emailed', $actor, $meta, false, $said );

		// Whoever it went to keeps it too, when they are a contact of the
		// same client: an email written on a deal is part of that person's
		// history as much as the deal's.
		if ( 'contacts' === $type || ! $this->plugin->entities()->has( 'contacts' ) ) {
			return;
		}
		$entity = $this->plugin->entities()->get( $type );
		$client = 'clients' === $type ? (int) $row['id'] : ( '' !== $entity->client_field ? (int) ( $row[ $entity->client_field ] ?? 0 ) : 0 );
		if ( $client <= 0 ) {
			return;
		}
		$person = $this->plugin->service( 'contacts' )->repository()->first(
			array(
				'client_id' => $client,
				'email'     => $to,
			)
		);
		if ( $person ) {
			$log->record( $this->plugin->entities()->get( 'contacts' ), (array) $person, 'emailed', $actor, $meta, false, $said );
		}
	}

	/**
	 * Calls back one that has not gone yet.
	 *
	 * @param Actor  $actor Who is calling it back.
	 * @param string $uid   The log entry.
	 * @return array<string, mixed>
	 * @throws ActionError When it has already gone.
	 */
	public function unsend( Actor $actor, string $uid ): array {
		$log = $this->plugin->service( 'email_log' );
		$row = $log->repository()->find_by_uid( $uid );
		if ( ! $row ) {
			throw ActionError::not_found();
		}
		if ( (int) $row['member_id'] !== $actor->member_id && ! $actor->is_admin() ) {
			throw ActionError::forbidden();
		}
		// Called back already, or never gone at all: "it has already gone"
		// sent somebody to apologise for an email nobody received.
		if ( 'discarded' === (string) $row['status'] ) {
			return array( 'discarded' => true );
		}
		if ( 'failed' === (string) $row['status'] ) {
			throw ActionError::conflict(
				__( 'That email could not be sent, so there is nothing to call back.', 'cliezoo' )
			);
		}
		if ( 'scheduled' !== (string) $row['status'] ) {
			throw ActionError::conflict(
				__( 'That email has already gone, and an email cannot be taken back.', 'cliezoo' )
			);
		}
		$log->repository()->update( (int) $row['id'], array( 'status' => 'discarded' ) );
		return array( 'discarded' => true );
	}

	/**
	 * Fills in the variables and draws it like the rest of the mail.
	 *
	 * @param string               $subject   The subject, as written.
	 * @param string               $body      The body, as written.
	 * @param array<string, mixed> $variables What the variables stand for.
	 * @return array{subject: string, body: string, html: string, text: string}
	 */
	private function compose( string $subject, string $body, array $variables ): array {
		$subject = wp_strip_all_tags( TemplateEngine::render( $subject, $variables, false ) );
		$html    = TemplateEngine::render( $body, $variables, true );
		// Written with formatting or as plain lines, it goes out with only
		// the tags a letter needs. What was typed went into the HTML exactly
		// as typed before, markup and all.
		$formatted = self::formatted( $html );
		$html      = self::clean( $formatted ? $html : wpautop( $html ) );
		$text      = $formatted ? self::as_text( $html ) : TemplateEngine::render( $body, $variables, false );

		return array(
			'subject' => $subject,
			'body'    => $html,
			'html'    => $this->layout( $subject, $html ),
			'text'    => $text,
		);
	}

	/**
	 * The body drawn like the rest of the mail.
	 *
	 * @param string $subject The subject.
	 * @param string $body    The body, as HTML already cleaned.
	 * @return string
	 */
	private function layout( string $subject, string $body ): string {
		return EmailLayout::render(
			array(
				'greeting' => '',
				'body'     => $body,
				'closing'  => '',
			),
			$this->plugin->settings()->all( 'branding' ),
			$subject
		);
	}

	/**
	 * A body with only the tags a letter from here may carry. A script or a
	 * style goes whole, words and all, rather than leaving its code behind
	 * as text.
	 *
	 * @param string $html The body.
	 * @return string
	 */
	private static function clean( string $html ): string {
		$html = preg_replace( '@<(script|style)\b[^>]*>.*?</\1\s*>@is', '', $html ) ?? '';
		return wp_kses( $html, self::TAGS );
	}

	/**
	 * Whether a body was written with formatting rather than as plain lines.
	 *
	 * @param string $body The body.
	 * @return bool
	 */
	private static function formatted( string $body ): bool {
		return 1 === preg_match( '#</?(p|br|strong|b|em|i|s|del|u|a|ul|ol|li|blockquote|code|pre|hr)\b[^>]*>#i', $body );
	}

	/**
	 * The words of a formatted body, for the plain-text part.
	 *
	 * @param string $html The body.
	 * @return string
	 */
	private static function as_text( string $html ): string {
		$text = preg_replace( '#<a\s[^>]*href="([^"]+)"[^>]*>(.*?)</a>#is', '$2 ($1)', $html ) ?? $html;
		$text = preg_replace( '#<li[^>]*>#i', '- ', $text ) ?? $text;
		$text = preg_replace( '#<br\s*/?>|</(p|li|blockquote|pre)>#i', "\n", $text ) ?? $text;
		$text = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( (string) preg_replace( "/\n{3,}/", "\n\n", $text ) );
	}

	/**
	 * The files being attached, checked against the sender.
	 *
	 * A file somebody may not download is a file they may not attach, and
	 * an attachment is a download that leaves the building.
	 *
	 * What the mailer needs is a path on this machine, which is not what a
	 * file record holds: it holds a storage key. Sending the key meant the
	 * mailer quietly dropped every attachment — it keeps only the paths it
	 * can read — so the email went without the contract and said it had
	 * gone. Anything that cannot be read is refused out loud instead.
	 *
	 * @param Actor         $actor Who is writing.
	 * @param array<string> $uids  The files.
	 * @return array<int, array<string, mixed>>
	 * @throws ActionError When one of them is not theirs, or cannot be sent.
	 */
	public function attachments( Actor $actor, array $uids ): array {
		$drivers = $this->plugin->get( StorageDriverRegistry::class );
		$out     = array();
		foreach ( array_unique( array_filter( array_map( 'strval', $uids ) ) ) as $uid ) {
			$row  = $this->plugin->service( 'files' )->load( $actor, $uid, Policy::VIEW );
			$name = (string) $row['name'];
			// A link is an address, not a file. It belongs in the words.
			if ( 'upload' !== (string) ( $row['kind'] ?? 'upload' ) ) {
				throw ActionError::validation(
					sprintf(
						/* translators: %s: a file's name. */
						__( '%s is a link rather than a file, so it cannot be attached. Put it in the message instead.', 'cliezoo' ),
						$name
					)
				);
			}
			$driver = (string) ( $row['storage_driver'] ?? 'local' );
			$local  = $drivers->has( $driver )
				? $drivers->get( $driver )->local_path( (string) ( $row['object_key'] ?? '' ) )
				: null;
			if ( null === $local || ! is_readable( $local ) ) {
				throw ActionError::validation(
					sprintf(
						/* translators: %s: a file's name. */
						__( '%s could not be read, so nothing was sent. An email that goes without the file it promised is worse than one that does not go.', 'cliezoo' ),
						$name
					)
				);
			}
			$out[] = array(
				'uid'  => $uid,
				'name' => $name,
				'path' => $local,
			);
		}
		return $out;
	}
}
