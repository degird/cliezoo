<?php
/**
 * Catalogue of notification / automation / webhook events.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Notifications;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The EventCatalog (Blueprint §19.1): every documented domain event with its
 * group, label, inbox tab, audience and default channels. Notifications,
 * Pro automations and webhooks all read from it.
 */
final class EventCatalog {

	/**
	 * Events keyed by id.
	 *
	 * @var array<string, array<string, mixed>>|null
	 */
	private ?array $events = null;

	/**
	 * All events.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function all(): array {
		if ( null === $this->events ) {
			$events = $this->defaults();
			/**
			 * Register events: id => [group, label, tab, audience (team|client|both), defaults (channels), important].
			 *
			 * @param array $events Events.
			 */
			$this->events = (array) apply_filters( 'cliezoo_events', $events );
		}
		return $this->events;
	}

	/**
	 * One event.
	 *
	 * @param string $id Event id.
	 * @return array<string, mixed>|null
	 */
	public function get( string $id ): ?array {
		return $this->all()[ $id ] ?? null;
	}

	/**
	 * Built-in events (Kitchen's 18 + Cliezoo's module events, cliezoo.md §6.32).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function defaults(): array {
		// The last argument is the email template this event sends with.
		// Left off, it goes out as the generic notification — a title, a
		// body and a link — which is right for the dozens of events where
		// there is nothing else to say. Where there is, the event names its
		// own template and a studio can edit that wording on its own,
		// rather than editing one sentence that every event shares.
		$e             = static fn( string $group, string $label, string $tab, string $audience = 'both', array $defaults = array( 'inapp', 'email' ), bool $important = false, string $template = '' ): array => array(
			'group'     => $group,
			'label'     => $label,
			'tab'       => $tab,
			'audience'  => $audience,
			'defaults'  => $defaults,
			'important' => $important,
			'template'  => $template,
		);
		$conversations = __( 'Conversations', 'cliezoo' );
		$tasks         = __( 'Tasks', 'cliezoo' );
		$files         = __( 'Files', 'cliezoo' );
		$sales         = __( 'Sales', 'cliezoo' );
		$documents     = __( 'Documents', 'cliezoo' );
		$finance       = __( 'Finance', 'cliezoo' );
		$work          = __( 'Work', 'cliezoo' );
		$calendar      = __( 'Calendar', 'cliezoo' );
		$forms         = __( 'Forms', 'cliezoo' );
		$system        = __( 'System', 'cliezoo' );
		return array(
			'message.posted'          => $e( $conversations, __( 'New message posted', 'cliezoo' ), 'chats', 'both', array( 'inapp', 'email' ), false, 'message_new' ),
			'message.mention'         => $e( $conversations, __( 'Someone mentions you', 'cliezoo' ), 'mentions', 'both', array( 'inapp', 'email' ), true, 'mention' ),
			'task.created'            => $e( $tasks, __( 'New task created', 'cliezoo' ), 'tasks', 'both', array( 'inapp' ) ),
			'task.comment'            => $e( $tasks, __( 'New comment on a task', 'cliezoo' ), 'tasks' ),
			'task.mention'            => $e( $tasks, __( 'Mentioned in a task', 'cliezoo' ), 'mentions', 'both', array( 'inapp', 'email' ), true, 'mention' ),
			'task.assigned'           => $e( $tasks, __( 'Task assigned to you', 'cliezoo' ), 'tasks', 'both', array( 'inapp', 'email' ), true, 'task_assigned' ),
			'task.completed'          => $e( $tasks, __( 'Task completed or reopened', 'cliezoo' ), 'tasks', 'both', array( 'inapp' ), false, 'task_completed' ),
			'task.due'                => $e( $tasks, __( 'Task due', 'cliezoo' ), 'tasks', 'both', array( 'inapp', 'email' ), true, 'task_due' ),
			'task.list_changed'       => $e( $tasks, __( 'Task status (list) changed', 'cliezoo' ), 'tasks', 'both', array( 'inapp' ) ),
			'file.comment'            => $e( $files, __( 'New comment on a file', 'cliezoo' ), 'files', 'both', array( 'inapp', 'email' ), false, 'file_comment' ),
			'file.comment_reply'      => $e( $files, __( 'Reply to a comment', 'cliezoo' ), 'files' ),
			'file.comment_resolved'   => $e( $files, __( 'Comment resolved', 'cliezoo' ), 'files', 'both', array( 'inapp' ) ),
			'file.comment_reopened'   => $e( $files, __( 'Comment reopened', 'cliezoo' ), 'files', 'both', array( 'inapp' ) ),
			'file.approved'           => $e( $files, __( 'File approved', 'cliezoo' ), 'approvals', 'both', array( 'inapp', 'email' ), true, 'file_approved' ),
			'file.unapproved'         => $e( $files, __( 'File unapproved', 'cliezoo' ), 'approvals', 'both', array( 'inapp' ) ),
			'file.mention'            => $e( $files, __( 'Mentioned on a file', 'cliezoo' ), 'mentions', 'both', array( 'inapp', 'email' ), true, 'mention' ),
			'folder.file_uploaded'    => $e( $files, __( 'File uploaded to a folder', 'cliezoo' ), 'files', 'both', array( 'inapp' ) ),
			'lead.created'            => $e( $sales, __( 'Lead created or assigned', 'cliezoo' ), 'updates', 'team' ),
			'deal.stage_changed'      => $e( $sales, __( 'Deal stage changed', 'cliezoo' ), 'updates', 'team', array( 'inapp' ) ),
			'deal.won'                => $e( $sales, __( 'Deal won', 'cliezoo' ), 'updates', 'team', array( 'inapp', 'email' ), true ),
			'deal.lost'               => $e( $sales, __( 'Deal lost', 'cliezoo' ), 'updates', 'team', array( 'inapp' ) ),
			'deal.follow_up_due'      => $e( $sales, __( 'Follow-up due', 'cliezoo' ), 'updates', 'team', array( 'inapp', 'email' ), true ),
			'deal.stale'              => $e( $sales, __( 'A deal has gone quiet', 'cliezoo' ), 'updates', 'team', array( 'inapp' ) ),
			'document.viewed'         => $e( $documents, __( 'Quote, proposal or contract viewed', 'cliezoo' ), 'updates', 'team', array( 'inapp' ) ),
			'document.accepted'       => $e( $documents, __( 'Quote, proposal or contract accepted', 'cliezoo' ), 'updates', 'team', array( 'inapp', 'email' ), true, 'document_accepted' ),
			'document.declined'       => $e( $documents, __( 'Quote, proposal or contract declined', 'cliezoo' ), 'updates', 'team', array( 'inapp', 'email' ), true, 'document_declined' ),
			'document.question'       => $e( $documents, __( 'A client asked a question on a document', 'cliezoo' ), 'updates', 'team', array( 'inapp', 'email' ), true ),
			'document.signed'         => $e( $documents, __( 'Document signed', 'cliezoo' ), 'updates', 'both', array( 'inapp', 'email' ), true, 'document_signed' ),
			'document.expiring'       => $e( $documents, __( 'Document expiring', 'cliezoo' ), 'updates', 'team', array( 'inapp', 'email' ), false, 'document_expiring' ),
			'contract.ending'         => $e( $documents, __( 'A contract is ending (its renewal deal is open)', 'cliezoo' ), 'updates', 'team', array( 'inapp', 'email' ), true ),
			'invoice.viewed'          => $e( $finance, __( 'Invoice viewed', 'cliezoo' ), 'updates', 'team', array( 'inapp' ) ),
			'payment.received'        => $e( $finance, __( 'Payment received', 'cliezoo' ), 'updates', 'team', array( 'inapp', 'email' ), true ),
			'payment.failed'          => $e( $finance, __( 'Payment failed', 'cliezoo' ), 'updates', 'both', array( 'inapp', 'email' ), true ),
			// A dispute nobody noticed becomes a dispute nobody
			// answered, which the processor decides in the client's
			// favour. So it is always on, and it goes to the team
			// rather than to the client who raised it.
			'payment.disputed'        => $e( $finance, __( 'Payment charged back', 'cliezoo' ), 'updates', 'team', array( 'inapp', 'email' ), true ),
			'invoice.overdue'         => $e( $finance, __( 'Invoice overdue', 'cliezoo' ), 'updates', 'team', array( 'inapp', 'email' ), true ),
			'retainer.low'            => $e( $finance, __( 'Retainer running low', 'cliezoo' ), 'updates', 'team', array( 'inapp', 'email' ) ),
			'recurring.generated'     => $e( $finance, __( 'Recurring invoice generated', 'cliezoo' ), 'updates', 'team', array( 'inapp' ) ),
			'payment.reported'        => $e( $finance, __( 'Client reported a payment', 'cliezoo' ), 'updates', 'team', array( 'inapp', 'email' ), true ),
			'request.created'         => $e( $work, __( 'Request created', 'cliezoo' ), 'requests', 'both', array( 'inapp', 'email' ), false, 'request_received' ),
			'request.updated'         => $e( $work, __( 'Request updated', 'cliezoo' ), 'requests', 'both', array( 'inapp', 'email' ), false, 'request_updated' ),
			'request.comment'         => $e( $work, __( 'New message on a request', 'cliezoo' ), 'requests', 'both', array( 'inapp', 'email' ), false, 'request_updated' ),
			'request.mention'         => $e( $work, __( 'Mentioned on a request', 'cliezoo' ), 'mentions', 'both', array( 'inapp', 'email' ), true, 'mention' ),
			'doc.comment'             => $e( $work, __( 'New comment on a doc', 'cliezoo' ), 'updates' ),
			'doc.mention'             => $e( $work, __( 'Mentioned in a doc', 'cliezoo' ), 'mentions', 'both', array( 'inapp', 'email' ), true, 'mention' ),
			'approval.requested'      => $e( $work, __( 'Approval requested', 'cliezoo' ), 'approvals', 'both', array( 'inapp', 'email' ), true, 'approval_requested' ),
			'approval.given'          => $e( $work, __( 'Approval given', 'cliezoo' ), 'approvals', 'both', array( 'inapp', 'email' ), false, 'approval_given' ),
			'review.submitted'        => $e( $work, __( 'Review round submitted', 'cliezoo' ), 'approvals', 'both', array( 'inapp', 'email' ), false, 'review_submitted' ),
			'time.approval_needed'    => $e( $work, __( 'Time approval needed', 'cliezoo' ), 'approvals', 'team', array( 'inapp' ) ),
			'project.budget_reached'  => $e( $work, __( 'Budget threshold reached', 'cliezoo' ), 'updates', 'team', array( 'inapp', 'email' ), true ),
			'milestone.completed'     => $e( $work, __( 'Milestone completed', 'cliezoo' ), 'updates' ),
			'meeting.booked'          => $e( $calendar, __( 'Meeting booked, rescheduled or cancelled', 'cliezoo' ), 'updates', 'both', array( 'inapp', 'email' ), true ),
			'reminder'                => $e( $calendar, __( 'Reminders', 'cliezoo' ), 'updates', 'both', array( 'inapp', 'email' ), true ),
			'form.submitted'          => $e( $forms, __( 'Submission received', 'cliezoo' ), 'updates', 'team', array( 'inapp', 'email' ) ),
			'automation.failed'       => $e( $system, __( 'Automation failed', 'cliezoo' ), 'updates', 'team', array( 'inapp', 'email' ) ),
			// A new agent password is a new way in: whoever runs the place
			// hears of it, always, whoever made it.
			'mcp.agent_set_up'        => $e( $system, __( 'An AI agent was given a new password', 'cliezoo' ), 'updates', 'team', array( 'inapp', 'email' ), true ),
			'import.finished'         => $e( $system, __( 'Import finished', 'cliezoo' ), 'updates', 'team', array( 'inapp' ) ),
			'ai.answer_ready'         => $e( $system, __( 'An AI answer that took a while is ready', 'cliezoo' ), 'updates', 'team', array( 'inapp' ) ),
			'export.ready'            => $e( $system, __( 'Export ready', 'cliezoo' ), 'updates', 'team', array( 'inapp', 'email' ) ),
			'access.granted'          => $e( $system, __( 'You were given access', 'cliezoo' ), 'updates', 'both', array( 'inapp' ) ),
			'portal.invite_requested' => $e( $system, __( 'Someone asks for a colleague to be invited', 'cliezoo' ), 'approvals', 'both', array( 'inapp', 'email' ), true ),
			'security.new_login'      => $e( $system, __( 'New login to your account', 'cliezoo' ), 'updates', 'both', array( 'inapp', 'email' ), true ),
			'security.account_locked' => $e( $system, __( 'An account was locked after failed sign-ins', 'cliezoo' ), 'updates', 'team', array( 'inapp', 'email' ), true ),
			'system.jobs_late'        => $e( $system, __( 'Background work ran late', 'cliezoo' ), 'updates', 'team', array( 'inapp', 'email' ) ),
		);
	}
}
