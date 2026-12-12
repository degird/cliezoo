<?php
/**
 * System email templates (defaults + saved edits).
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Infrastructure\Mail;

use Cliezoo\Core\Data\Html;
use Cliezoo\Core\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML (decision record 0002).

/**
 * Every system email is a structured template (ClientManager's six parts +
 * Kitchen's separate team/client subjects): subject, subject_client,
 * greeting, body, closing, button_label, button_url, card, hero_image.
 * Modules register defaults with `cliezoo_email_templates`; edits are stored
 * in the templates table (type "email") and can be restored to default.
 */
final class EmailTemplates {

	public const PARTS = array( 'subject', 'subject_client', 'greeting', 'body', 'closing', 'button_label', 'button_url', 'hero_image', 'card' );

	/**
	 * Plugin.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Defaults cache.
	 *
	 * @var array<string, array<string, mixed>>|null
	 */
	private ?array $defaults = null;

	/**
	 * The locale the cached defaults were written in: an email rendered in
	 * a document's language needs its wording in that language, not in the
	 * one the first email of the request happened to use.
	 *
	 * @var string
	 */
	private string $defaults_for = '';

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Registered templates with defaults.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function defaults(): array {
		$locale = determine_locale();
		if ( null === $this->defaults || $this->defaults_for !== $locale ) {
			$this->defaults_for = $locale;
			$base               = array(
				'notification'           => array(
					'group'        => __( 'Messaging', 'cliezoo' ),
					'label'        => __( 'Notification', 'cliezoo' ),
					'subject'      => '{{title}}',
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'greeting'     => __( 'Hi {{recipient_name}},', 'cliezoo' ),
					'body'         => '<p>{{title}}</p>{{#if body}}<p>{{body}}</p>{{/if}}',
					'button_label' => __( 'Open', 'cliezoo' ),
					'button_url'   => '{{url}}',
					'variables'    => array( 'recipient_name', 'title', 'body', 'url' ),
				),
				'message_new'            => array(
					'group'        => __( 'Messaging', 'cliezoo' ),
					'label'        => __( 'New message', 'cliezoo' ),
					'subject'      => '{{title}}',
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'greeting'     => __( 'Hi {{recipient_name}},', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'body'         => '<p>' . __( 'There is a new message for you.', 'cliezoo' ) . '</p>{{#if body}}<blockquote>{{body}}</blockquote>{{/if}}',
					'button_label' => __( 'Read it and reply', 'cliezoo' ),
					'button_url'   => '{{url}}',
					'variables'    => array( 'recipient_name', 'title', 'body', 'url' ),
				),
				'mention'                => array(
					'group'        => __( 'Messaging', 'cliezoo' ),
					'label'        => __( 'Somebody mentioned you', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'subject'      => __( 'You were mentioned: {{title}}', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'greeting'     => __( 'Hi {{recipient_name}},', 'cliezoo' ),
					// Somebody who was named is being asked something, which is
					// not the same as being copied in.
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'body'         => '<p>' . __( 'Somebody mentioned you by name, so this one is probably waiting on you.', 'cliezoo' ) . '</p>{{#if body}}<blockquote>{{body}}</blockquote>{{/if}}',
					'button_label' => __( 'Have a look', 'cliezoo' ),
					'button_url'   => '{{url}}',
					'variables'    => array( 'recipient_name', 'title', 'body', 'url' ),
				),
				'approval_requested'     => array(
					'group'        => __( 'Tasks and files', 'cliezoo' ),
					'label'        => __( 'Approval requested', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'subject'      => __( 'Waiting for your approval: {{title}}', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'greeting'     => __( 'Hi {{recipient_name}},', 'cliezoo' ),
					// The one email where saying what happens next matters most:
					// work stops until somebody answers it.
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'body'         => '<p>' . __( 'Something is waiting for you to approve it. Nothing moves on until it does.', 'cliezoo' ) . '</p>{{#if body}}<p>{{body}}</p>{{/if}}',
					'button_label' => __( 'Take a look', 'cliezoo' ),
					'button_url'   => '{{url}}',
					'variables'    => array( 'recipient_name', 'title', 'body', 'url' ),
				),
				'approval_given'         => array(
					'group'        => __( 'Tasks and files', 'cliezoo' ),
					'label'        => __( 'Approved', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'subject'      => __( 'Approved: {{title}}', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'greeting'     => __( 'Hi {{recipient_name}},', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'body'         => '<p>' . __( 'That has been approved, so it can go ahead.', 'cliezoo' ) . '</p>{{#if body}}<p>{{body}}</p>{{/if}}',
					'button_label' => __( 'Open it', 'cliezoo' ),
					'button_url'   => '{{url}}',
					'variables'    => array( 'recipient_name', 'title', 'body', 'url' ),
				),
				'review_submitted'       => array(
					'group'        => __( 'Tasks and files', 'cliezoo' ),
					'label'        => __( 'Review round submitted', 'cliezoo' ),
					// Sent to the reviewers a round is put to — often the
					// client — so it asks for their review.
					'subject'      => '{{title}}',
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'greeting'     => __( 'Hi {{recipient_name}},', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'body'         => '<p>' . __( 'There is something ready for you to look at and comment on.', 'cliezoo' ) . '</p>{{#if body}}<p>{{body}}</p>{{/if}}',
					'button_label' => __( 'Review it', 'cliezoo' ),
					'button_url'   => '{{url}}',
					'variables'    => array( 'recipient_name', 'title', 'body', 'url' ),
				),
				'document_accepted'      => array(
					'group'        => __( 'Sales', 'cliezoo' ),
					'label'        => __( 'Quote or proposal accepted', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'subject'      => __( 'Accepted: {{title}}', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'greeting'     => __( 'Hi {{recipient_name}},', 'cliezoo' ),
					// The best news this plugin sends. It should not read like a
					// notice that a comment was resolved.
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'body'         => '<p>' . __( 'Good news — that has been accepted.', 'cliezoo' ) . '</p>{{#if body}}<p>{{body}}</p>{{/if}}',
					'button_label' => __( 'Open it', 'cliezoo' ),
					'button_url'   => '{{url}}',
					'variables'    => array( 'recipient_name', 'title', 'body', 'url' ),
				),
				'document_declined'      => array(
					'group'        => __( 'Sales', 'cliezoo' ),
					'label'        => __( 'Quote or proposal declined', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'subject'      => __( 'Declined: {{title}}', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'greeting'     => __( 'Hi {{recipient_name}},', 'cliezoo' ),
					// Whatever they said about why is the whole value of this
					// email, so it is not buried.
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'body'         => '<p>' . __( 'That one was declined.', 'cliezoo' ) . '</p>{{#if body}}<p>{{body}}</p>{{/if}}',
					'button_label' => __( 'Open it', 'cliezoo' ),
					'button_url'   => '{{url}}',
					'variables'    => array( 'recipient_name', 'title', 'body', 'url' ),
				),
				'document_expiring'      => array(
					'group'        => __( 'Sales', 'cliezoo' ),
					'label'        => __( 'Quote or proposal expiring', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'subject'      => __( 'About to lapse: {{title}}', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'greeting'     => __( 'Hi {{recipient_name}},', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'body'         => '<p>' . __( 'This one lapses soon. A nudge now is usually worth more than a new quote later.', 'cliezoo' ) . '</p>{{#if body}}<p>{{body}}</p>{{/if}}',
					'button_label' => __( 'Open it', 'cliezoo' ),
					'button_url'   => '{{url}}',
					'variables'    => array( 'recipient_name', 'title', 'body', 'url' ),
				),
				'document_signed'        => array(
					'group'        => __( 'Sales', 'cliezoo' ),
					'label'        => __( 'Signed by everybody', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'subject'      => __( 'Signed: {{title}}', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'greeting'     => __( 'Hi {{recipient_name}},', 'cliezoo' ),
					// To the studio. Each signer gets the sealed copy itself
					// (document_signed_copy); the studio finds it, and the
					// certificate, on the document.
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'body'         => '<p>' . __( 'Everybody who had to sign has signed. The sealed copy — the document and its audit certificate in one PDF — is on the document, and each signer has been sent theirs.', 'cliezoo' ) . '</p>{{#if body}}<p>{{body}}</p>{{/if}}',
					'button_label' => __( 'Open the document', 'cliezoo' ),
					'button_url'   => '{{url}}',
					'variables'    => array( 'recipient_name', 'title', 'body', 'url' ),
				),
				'document_signed_copy'   => array(
					'group'     => __( 'Sales', 'cliezoo' ),
					'label'     => __( 'Your signed copy', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'subject'   => __( 'Signed by everybody: {{title}}', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'greeting'  => __( 'Hi {{recipient_name}},', 'cliezoo' ),
					// The file is attached: the copy a party keeps should not
					// depend on a link that may one day stop working.
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'body'      => '<p>' . __( 'Everybody has signed. Your copy is attached: the document as it was signed, with its audit certificate at the end. The file is sealed, so a PDF reader shows if anything in it is changed.', 'cliezoo' ) . '</p>{{#if fingerprint}}<p>' . __( 'The seal’s certificate fingerprint (SHA-256) is {{fingerprint}}.', 'cliezoo' ) . '</p>{{/if}}',
					'variables' => array( 'recipient_name', 'title', 'fingerprint' ),
				),
				'invoice_sent'           => array(
					'group'        => __( 'Money', 'cliezoo' ),
					'label'        => __( 'Invoice sent', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'subject'      => __( 'Invoice {{number}}', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'greeting'     => __( 'Hi {{recipient_name}},', 'cliezoo' ),
					// The link is the live answer — a PDF in an inbox is out
					// of date the moment a payment lands against it — and the
					// PDF goes with it as the record (invoices.attach_pdf).
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'body'         => '{{#if message}}<p>{{message}}</p>{{/if}}<p>' . __( 'Invoice {{number}} is ready.', 'cliezoo' ) . '{{#if due}} ' . __( 'It is due on {{due}}.', 'cliezoo' ) . '{{/if}}</p>',
					'button_label' => __( 'View the invoice', 'cliezoo' ),
					'button_url'   => '{{url}}',
					'variables'    => array( 'recipient_name', 'number', 'total', 'due', 'message', 'url', 'invoice_url', 'sender_name', 'sender_email' ),
				),
				'invoice_reminder'       => array(
					'group'        => __( 'Money', 'cliezoo' ),
					'label'        => __( 'Invoice reminder', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'subject'      => __( 'A reminder about invoice {{number}}', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'greeting'     => __( 'Hi {{recipient_name}},', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'body'         => '<p>' . __( 'This is a reminder that invoice {{number}} is still outstanding.', 'cliezoo' ) . '{{#if due}} ' . __( 'It was due on {{due}}.', 'cliezoo' ) . '{{/if}}</p>{{#if message}}<p>{{message}}</p>{{/if}}',
					'button_label' => __( 'View the invoice', 'cliezoo' ),
					'button_url'   => '{{url}}',
					'variables'    => array( 'recipient_name', 'number', 'total', 'due', 'message', 'url', 'invoice_url', 'days_overdue', 'sender_name', 'sender_email' ),
				),
				// Three wordings for three different moments, because one
				// reminder cannot be right for all of them. A note a week
				// before is a courtesy; the same sentence a month late
				// reads as a studio that has not noticed.
				'invoice_due_soon'       => array(
					'group'        => __( 'Money', 'cliezoo' ),
					'label'        => __( 'Invoice due soon', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'subject'      => __( 'Invoice {{number}} is due soon', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'greeting'     => __( 'Hi {{recipient_name}},', 'cliezoo' ),
					// No apology and no chasing: nothing is late yet, and
					// the only reason to write is so nothing becomes late.
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'body'         => '<p>' . __( 'A note that invoice {{number}} is due on {{due}}. Nothing to do if it is already in hand.', 'cliezoo' ) . '</p>{{#if message}}<p>{{message}}</p>{{/if}}',
					'button_label' => __( 'View the invoice', 'cliezoo' ),
					'button_url'   => '{{url}}',
					'variables'    => array( 'recipient_name', 'number', 'total', 'due', 'message', 'url', 'invoice_url', 'days_overdue', 'sender_name', 'sender_email' ),
				),
				'invoice_due_today'      => array(
					'group'        => __( 'Money', 'cliezoo' ),
					'label'        => __( 'Invoice due today', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'subject'      => __( 'Invoice {{number}} is due today', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'greeting'     => __( 'Hi {{recipient_name}},', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'body'         => '<p>' . __( 'Invoice {{number}} is due today.', 'cliezoo' ) . '</p>{{#if message}}<p>{{message}}</p>{{/if}}',
					'button_label' => __( 'Pay the invoice', 'cliezoo' ),
					'button_url'   => '{{url}}',
					'variables'    => array( 'recipient_name', 'number', 'total', 'due', 'message', 'url', 'invoice_url', 'days_overdue', 'sender_name', 'sender_email' ),
				),
				'invoice_overdue'        => array(
					'group'        => __( 'Money', 'cliezoo' ),
					'label'        => __( 'Invoice overdue', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'subject'      => __( 'Invoice {{number}} is overdue', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'greeting'     => __( 'Hi {{recipient_name}},', 'cliezoo' ),
					// Says the fact and offers the way to fix it. A studio
					// that wants a firmer sentence writes one; putting the
					// firm version in the shipped wording would send it on
					// behalf of every studio that never looked.
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'body'         => '<p>' . __( 'Invoice {{number}} was due on {{due}} and is still outstanding.', 'cliezoo' ) . '</p>{{#if message}}<p>{{message}}</p>{{/if}}<p>' . __( 'If it has been paid, please ignore this — and do tell us, so we can go and look.', 'cliezoo' ) . '</p>',
					'button_label' => __( 'Pay the invoice', 'cliezoo' ),
					'button_url'   => '{{url}}',
					'variables'    => array( 'recipient_name', 'number', 'total', 'due', 'message', 'url', 'invoice_url', 'days_overdue', 'sender_name', 'sender_email' ),
				),
				// Tasks and files. Every one of these used to go out as the
				// generic notification — a title, a body and a link — which
				// is honest but says nothing a studio could put its own
				// voice into. These are the moments somebody acts on, so
				// they are the ones worth their own wording.
				// What a client is sent when a quote, a proposal or a contract
				// goes out. One wording for all four kinds, because the
				// sentence is the same and the noun is a variable: a studio
				// editing this once should not have to edit it four times.
				'document_sent'          => array(
					'group'        => __( 'Sales', 'cliezoo' ),
					'label'        => __( 'Document sent', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'subject'      => __( '{{name}} ({{number}})', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'greeting'     => __( 'Hi {{recipient_name}},', 'cliezoo' ),
					// A link rather than a file: a document in an inbox
					// cannot be answered with a button, and cannot say when
					// it was read.
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'body'         => '{{#if message}}<p>{{message}}</p>{{/if}}<p>' . __( 'Your {{kind}} {{number}} is ready to read.', 'cliezoo' ) . '{{#if value}} ' . __( 'It comes to {{value}}.', 'cliezoo' ) . '{{/if}}{{#if until}} ' . __( 'It is open until {{until}}.', 'cliezoo' ) . '{{/if}}</p>',
					'button_label' => __( 'Read it', 'cliezoo' ),
					'button_url'   => '{{url}}',
					// What it is at a glance; a line with nothing in it is
					// left off. Written {{card}} in the message, it goes there.
					'card'         => array(
						array(
							'label' => __( 'Document', 'cliezoo' ),
							'value' => '{{name}}',
						),
						array(
							'label' => __( 'Number', 'cliezoo' ),
							'value' => '{{number}}',
						),
						array(
							'label' => __( 'Comes to', 'cliezoo' ),
							'value' => '{{value}}',
						),
						array(
							'label' => __( 'Open until', 'cliezoo' ),
							'value' => '{{until}}',
						),
					),
					'variables'    => array( 'recipient_name', 'kind', 'number', 'name', 'value', 'until', 'message', 'url' ),
				),
				// A proposal and a contract each have wording of their own, for a
				// studio that writes to them differently; until one is edited,
				// an edit to Document sent still covers it (DocumentSending).
				'proposal_sent'          => array(
					'group'        => __( 'Sales', 'cliezoo' ),
					'label'        => __( 'Proposal sent', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'subject'      => __( 'Our proposal: {{name}}', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'greeting'     => __( 'Hi {{recipient_name}},', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'body'         => '{{#if message}}<p>{{message}}</p>{{/if}}<p>' . __( 'Here is our proposal, {{name}} ({{number}}).', 'cliezoo' ) . '{{#if value}} ' . __( 'It comes to {{value}}.', 'cliezoo' ) . '{{/if}}{{#if until}} ' . __( 'It is open until {{until}}.', 'cliezoo' ) . '{{/if}}</p>',
					'button_label' => __( 'Read the proposal', 'cliezoo' ),
					'button_url'   => '{{url}}',
					'variables'    => array( 'recipient_name', 'kind', 'number', 'name', 'value', 'until', 'message', 'url' ),
				),
				'contract_sent'          => array(
					'group'        => __( 'Sales', 'cliezoo' ),
					'label'        => __( 'Contract sent', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'subject'      => __( 'Contract to review: {{name}}', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'greeting'     => __( 'Hi {{recipient_name}},', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'body'         => '{{#if message}}<p>{{message}}</p>{{/if}}<p>' . __( 'Here is the contract, {{name}} ({{number}}), for you to read.', 'cliezoo' ) . '{{#if value}} ' . __( 'It comes to {{value}}.', 'cliezoo' ) . '{{/if}}{{#if until}} ' . __( 'It is open until {{until}}.', 'cliezoo' ) . '{{/if}}</p>',
					'button_label' => __( 'Read the contract', 'cliezoo' ),
					'button_url'   => '{{url}}',
					'variables'    => array( 'recipient_name', 'kind', 'number', 'name', 'value', 'until', 'message', 'url' ),
				),
				// Somebody's own link to sign with. Their own, because the
				// link is what the evidence rests on.
				'document_sign'          => array(
					'group'        => __( 'Sales', 'cliezoo' ),
					'label'        => __( 'Please sign', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'subject'      => __( 'Your signature on {{name}}', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'greeting'     => __( 'Hi {{recipient_name}},', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'body'         => '<p>' . __( '{{name}} ({{number}}) is ready for your signature.', 'cliezoo' ) . '</p><p>' . __( 'This link is yours — please do not pass it on, because it is what records that it was you who signed.', 'cliezoo' ) . '</p>',
					'button_label' => __( 'Read it and sign', 'cliezoo' ),
					'button_url'   => '{{url}}',
					'variables'    => array( 'recipient_name', 'number', 'name', 'url' ),
				),
				// A nudge, with the link they already have.
				'document_sign_reminder' => array(
					'group'        => __( 'Sales', 'cliezoo' ),
					'label'        => __( 'Signature reminder', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'subject'      => __( 'A reminder: your signature on {{name}}', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'greeting'     => __( 'Hi {{recipient_name}},', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'body'         => '<p>' . __( '{{name}} ({{number}}) is still waiting for your signature. The link is the same one we sent before.', 'cliezoo' ) . '</p>',
					'button_label' => __( 'Read it and sign', 'cliezoo' ),
					'button_url'   => '{{url}}',
					'variables'    => array( 'recipient_name', 'number', 'name', 'url' ),
				),
				// The code that shows the person signing is the one the link
				// was sent to: only their inbox has it.
				'document_sign_code'     => array(
					'group'     => __( 'Sales', 'cliezoo' ),
					'label'     => __( 'Signing code', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'subject'   => __( 'Your code to sign {{name}}', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'greeting'  => __( 'Hi {{recipient_name}},', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'body'      => '<p>' . __( 'Your code to sign {{name}} is <strong>{{code}}</strong>. It works for ten minutes.', 'cliezoo' ) . '</p><p>' . __( 'If you did not ask for it, you can ignore this email.', 'cliezoo' ) . '</p>',
					'variables' => array( 'recipient_name', 'name', 'code' ),
				),
				// A credit note nobody is told about is a credit the client
				// does not know they have, and the next conversation about it
				// starts with a disagreement about the balance.
				'credit_note'            => array(
					'group'        => __( 'Money', 'cliezoo' ),
					'label'        => __( 'Credit note', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'subject'      => __( 'Credit note {{number}}', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'greeting'     => __( 'Hi {{recipient_name}},', 'cliezoo' ),
					// What it is for is the point: a credit with no reason on
					// it is the one a client queries.
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'body'         => '<p>' . __( 'Credit note {{number}} for {{amount}}.', 'cliezoo' ) . '{{#if reason}} ' . __( 'It is for {{reason}}.', 'cliezoo' ) . '{{/if}}{{#if invoice}} ' . __( 'It relates to invoice {{invoice}}.', 'cliezoo' ) . '{{/if}}</p>{{#if message}}<p>{{message}}</p>{{/if}}<p>' . __( 'It can go against a later invoice, or be paid back — whichever suits you.', 'cliezoo' ) . '</p>',
					'button_label' => __( 'View your account', 'cliezoo' ),
					'button_url'   => '{{url}}',
					'variables'    => array( 'recipient_name', 'number', 'amount', 'reason', 'invoice', 'message', 'url' ),
				),
				'task_assigned'          => array(
					'group'        => __( 'Tasks and files', 'cliezoo' ),
					'label'        => __( 'Task assigned', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'subject'      => __( '{{title}}', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'greeting'     => __( 'Hi {{recipient_name}},', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'body'         => '<p>' . __( 'This is now yours:', 'cliezoo' ) . '</p><p><strong>{{title}}</strong></p>{{#if body}}<p>{{body}}</p>{{/if}}',
					'button_label' => __( 'Open the task', 'cliezoo' ),
					'button_url'   => '{{url}}',
					'variables'    => array( 'recipient_name', 'title', 'body', 'url' ),
				),
				'task_due'               => array(
					'group'        => __( 'Tasks and files', 'cliezoo' ),
					'label'        => __( 'Task due', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'subject'      => __( 'Due: {{title}}', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'greeting'     => __( 'Hi {{recipient_name}},', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'body'         => '<p>' . __( 'This is due:', 'cliezoo' ) . '</p><p><strong>{{title}}</strong></p>{{#if body}}<p>{{body}}</p>{{/if}}',
					'button_label' => __( 'Open the task', 'cliezoo' ),
					'button_url'   => '{{url}}',
					'variables'    => array( 'recipient_name', 'title', 'body', 'url' ),
				),
				'task_completed'         => array(
					'group'        => __( 'Tasks and files', 'cliezoo' ),
					'label'        => __( 'Task finished', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'subject'      => __( 'Done: {{title}}', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'greeting'     => __( 'Hi {{recipient_name}},', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'body'         => '<p>{{title}}</p>{{#if body}}<p>{{body}}</p>{{/if}}',
					'button_label' => __( 'Open the task', 'cliezoo' ),
					'button_url'   => '{{url}}',
					'variables'    => array( 'recipient_name', 'title', 'body', 'url' ),
				),
				'file_comment'           => array(
					'group'        => __( 'Tasks and files', 'cliezoo' ),
					'label'        => __( 'Comment on a file', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'subject'      => __( 'A comment on {{title}}', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'greeting'     => __( 'Hi {{recipient_name}},', 'cliezoo' ),
					// The comment itself is in the body, because a
					// notification that makes somebody open a browser to
					// find out what was said is a notification that gets
					// turned off.
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'body'         => '{{#if body}}<p>{{body}}</p>{{/if}}<p>' . __( 'On: {{title}}', 'cliezoo' ) . '</p>',
					'button_label' => __( 'Open the file', 'cliezoo' ),
					'button_url'   => '{{url}}',
					'variables'    => array( 'recipient_name', 'title', 'body', 'url' ),
				),
				'file_approved'          => array(
					'group'        => __( 'Tasks and files', 'cliezoo' ),
					'label'        => __( 'File approved', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'subject'      => __( 'Approved: {{title}}', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'greeting'     => __( 'Hi {{recipient_name}},', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'body'         => '<p>' . __( '{{title}} has been approved.', 'cliezoo' ) . '</p>{{#if body}}<p>{{body}}</p>{{/if}}',
					'button_label' => __( 'Open the file', 'cliezoo' ),
					'button_url'   => '{{url}}',
					'variables'    => array( 'recipient_name', 'title', 'body', 'url' ),
				),
				// Requests. A client asking for something is the one email
				// in this group a client receives, so its wording is the
				// one most worth a studio's own voice.
				'request_received'       => array(
					'group'        => __( 'Requests', 'cliezoo' ),
					'label'        => __( 'Request received', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'subject'      => __( 'We have your request: {{title}}', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'greeting'     => __( 'Hi {{recipient_name}},', 'cliezoo' ),
					// Says it arrived and that a person will look, without
					// promising when — a promised time nobody keeps is
					// worse than no promise.
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'body'         => '<p>' . __( 'Thank you — this has arrived and somebody will look at it.', 'cliezoo' ) . '</p><p><strong>{{title}}</strong></p>{{#if body}}<p>{{body}}</p>{{/if}}',
					'button_label' => __( 'Open the request', 'cliezoo' ),
					'button_url'   => '{{url}}',
					'variables'    => array( 'recipient_name', 'title', 'body', 'url' ),
				),
				'request_updated'        => array(
					'group'        => __( 'Requests', 'cliezoo' ),
					'label'        => __( 'Request updated', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'subject'      => __( 'An update on {{title}}', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'greeting'     => __( 'Hi {{recipient_name}},', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'body'         => '{{#if body}}<p>{{body}}</p>{{/if}}<p>' . __( 'On: {{title}}', 'cliezoo' ) . '</p>',
					'button_label' => __( 'Open the request', 'cliezoo' ),
					'button_url'   => '{{url}}',
					'variables'    => array( 'recipient_name', 'title', 'body', 'url' ),
				),
				'notification_digest'    => array(
					'group'        => __( 'Messaging', 'cliezoo' ),
					'label'        => __( 'Notification digest', 'cliezoo' ),
					/* translators: %s: count placeholder. */
					'subject'      => sprintf( __( 'Your update: %s new notifications', 'cliezoo' ), '{{count}}' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'greeting'     => __( 'Hi {{recipient_name}},', 'cliezoo' ),
					'body'         => '{{#if summary}}<p>{{summary}}</p>{{/if}}<p>' . __( 'Here is what happened while you were away:', 'cliezoo' ) . '</p><ul>{{#each items}}<li><a href="{{url}}">{{title}}</a>{{#if body}} — {{body}}{{/if}}</li>{{/each}}</ul>',
					'button_label' => __( 'Open inbox', 'cliezoo' ),
					'button_url'   => '{{workspace.url}}inbox',
					'variables'    => array( 'recipient_name', 'count', 'items' ),
				),

				// Form emails. Each of these keys was already being sent by live
				// code with no template behind it, so the person got an empty
				// email from the studio. An unknown key returns an empty merge and
				// the mailer sends it anyway, which is why nothing complained. A
				// booking's emails are Cliezoo Pro's, with its booking pages.
				'form_received'          => array(
					'group'     => __( 'Forms', 'cliezoo' ),
					'label'     => __( 'Form answered (to them)', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'subject'   => __( 'Thank you — we have your answers', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'greeting'  => __( 'Hi {{person.name}},', 'cliezoo' ),
					// Somebody who hears nothing assumes it did not work and
					// fills the form in again, which is how one enquiry becomes
					// three.
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'body'      => '<p>' . __( 'Thank you for filling in {{form.name}}. We have it, and somebody will be in touch.', 'cliezoo' ) . '</p>',
					'variables' => array( 'person.name', 'form.name' ),
				),
				'form_answered'          => array(
					'group'        => __( 'Forms', 'cliezoo' ),
					'label'        => __( 'Form answered (to you)', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'subject'      => __( 'New answers: {{form.name}}', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'greeting'     => __( 'Hi {{recipient_name}},', 'cliezoo' ),
					/* translators: the {{…}} are placeholders the email fills in; leave them exactly as they are, and move them if the sentence needs it. */
					'body'         => '<p>' . __( '{{person.name}} has answered {{form.name}}.', 'cliezoo' ) . '{{#if person.email}} ' . __( 'Their address: {{person.email}}.', 'cliezoo' ) . '{{/if}}</p>{{#if note}}<p>' . __( 'Note: {{note}}', 'cliezoo' ) . '</p>{{/if}}',
					'button_label' => __( 'Read the answers', 'cliezoo' ),
					'button_url'   => '{{workspace.url}}forms',
					'variables'    => array( 'recipient_name', 'person.name', 'person.email', 'form.name', 'note' ),
				),
			);
			/**
			 * Register system email templates: key => [group, label, subject, subject_client?, greeting, body, closing?, button_label?, button_url?, card?, variables[]].
			 *
			 * @param array $templates Templates.
			 */
			$this->defaults = (array) apply_filters( 'cliezoo_email_templates', $base );
		}
		return $this->defaults;
	}

	/**
	 * The effective template for a key and language (saved edits over defaults).
	 *
	 * @param string $key    Template key.
	 * @param string $locale Language ('' = default version).
	 * @return array<string, mixed>
	 */
	public function get( string $key, string $locale = '' ): array {
		$default = $this->defaults()[ $key ] ?? array();
		$saved   = $this->saved( $key, $locale );
		if ( ! $saved && '' !== $locale ) {
			$saved = $this->saved( $key, '' );
		}
		return array_merge( $default, $saved );
	}

	/**
	 * Whether the studio has written its own wording for a template, in any
	 * language.
	 *
	 * @param string $key Template key.
	 * @return bool
	 */
	public function is_edited( string $key ): bool {
		foreach ( $this->plugin->service( 'templates' )->repository()->where(
			array(
				'type'        => 'email',
				'builtin_key' => $key,
			),
			'id',
			20
		) as $row ) {
			if ( empty( $row['deleted_at'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Saved parts for a key.
	 *
	 * @param string $key    Key.
	 * @param string $locale Locale.
	 * @return array<string, mixed>
	 */
	private function saved( string $key, string $locale ): array {
		$row = $this->plugin->service( 'templates' )->repository()->first(
			array(
				'type'        => 'email',
				'builtin_key' => $key,
				'locale'      => '' !== $locale ? $locale : null,
			)
		);
		if ( ! $row || ! empty( $row['deleted_at'] ) ) {
			return array();
		}
		$content = json_decode( (string) $row['content'], true );
		return is_array( $content ) ? array_intersect_key( $content, array_flip( self::PARTS ) ) : array();
	}

	/**
	 * Saves edited parts (sanitised; limits from ClientManager: subject 200, body 5,000, button 100).
	 *
	 * @param string               $key    Template key.
	 * @param array<string, mixed> $parts  Parts.
	 * @param string               $locale Locale ('' = default).
	 * @return array<string, mixed> Effective template.
	 * @throws \Cliezoo\Core\Actions\ActionError When a part is longer than it may be.
	 */
	public function save( string $key, array $parts, string $locale = '' ): array {
		// Too long is said, not cut: a 250-character subject was saved as
		// "Saved." and stored cut to 200, a body cut in the middle of its
		// HTML (D-0343).
		$most = array(
			'subject'        => 200,
			'subject_client' => 200,
			'button_label'   => 100,
			'body'           => 5000,
		);
		foreach ( $most as $part => $limit ) {
			if ( isset( $parts[ $part ] ) && is_string( $parts[ $part ] ) && mb_strlen( $parts[ $part ] ) > $limit ) {
				throw \Cliezoo\Core\Actions\ActionError::validation(
					/* translators: %d: how many characters. */
					sprintf( __( 'That is longer than this part can be (%d characters at most).', 'cliezoo' ), $limit )
				);
			}
		}
		$clean = array();
		foreach ( self::PARTS as $part ) {
			if ( ! array_key_exists( $part, $parts ) ) {
				continue;
			}
			switch ( $part ) {
				case 'subject':
				case 'subject_client':
					$clean[ $part ] = mb_substr( sanitize_text_field( (string) $parts[ $part ] ), 0, 200 );
					break;
				case 'button_label':
					$clean[ $part ] = mb_substr( sanitize_text_field( (string) $parts[ $part ] ), 0, 100 );
					break;
				case 'body':
					$clean[ $part ] = mb_substr( Html::clean( (string) $parts[ $part ] ), 0, 5000 );
					break;
				case 'card':
					$clean[ $part ] = array_values(
						array_map(
							static fn( $row ): array => array(
								'label' => mb_substr( sanitize_text_field( (string) ( $row['label'] ?? '' ) ), 0, 100 ),
								'value' => mb_substr( sanitize_text_field( (string) ( $row['value'] ?? '' ) ), 0, 200 ),
							),
							(array) $parts[ $part ]
						)
					);
					break;
				case 'hero_image':
				case 'button_url':
					$clean[ $part ] = mb_substr( sanitize_text_field( (string) $parts[ $part ] ), 0, 500 );
					break;
				default:
					$clean[ $part ] = mb_substr( Html::clean( (string) $parts[ $part ] ), 0, 1000 );
			}
		}
		$repo  = $this->plugin->service( 'templates' )->repository();
		$where = array(
			'type'        => 'email',
			'builtin_key' => $key,
			'locale'      => '' !== $locale ? $locale : null,
		);
		$row   = $repo->first( $where );
		$data  = array(
			'name'    => (string) ( $this->defaults()[ $key ]['label'] ?? $key ),
			'content' => wp_json_encode( array_merge( $row ? (array) json_decode( (string) $row['content'], true ) : array(), $clean ) ),
		);
		if ( $row ) {
			$repo->update( (int) $row['id'], $data );
		} else {
			$repo->insert( $data + $where + array( 'is_builtin' => 0 ) );
		}
		return $this->get( $key, $locale );
	}

	/**
	 * Restores the default (removes saved edits).
	 *
	 * @param string $key    Template key.
	 * @param string $locale Locale.
	 * @return array<string, mixed>
	 */
	public function restore( string $key, string $locale = '' ): array {
		$repo = $this->plugin->service( 'templates' )->repository();
		$row  = $repo->first(
			array(
				'type'        => 'email',
				'builtin_key' => $key,
				'locale'      => '' !== $locale ? $locale : null,
			)
		);
		if ( $row ) {
			$repo->delete( (int) $row['id'] );
		}
		return $this->get( $key, $locale );
	}
}
