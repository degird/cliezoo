<?php
/**
 * What happens after a deal is won, in one press.
 *
 * @package Cliezoo
 */

declare(strict_types=1);

namespace Cliezoo\Platform\Deals;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Permissions\Policy;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML.

/**
 * Won: the project, the contract out for signature, the deposit, a word of
 * welcome and the onboarding questionnaire — whichever of them were chosen.
 *
 * Each step is the action that already does it, run as the person pressing,
 * so each keeps its own permission and its own rules: this is a list of
 * presses made at once, not a second way round any of them. One step that
 * cannot happen is said and the rest still happen — a contract with no
 * address to go to is no reason not to open the project.
 */
final class DealChain {

	/**
	 * The plugin.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Holds the plugin it runs actions through.
	 *
	 * @param Plugin $plugin The plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Runs the chosen steps for a won deal.
	 *
	 * @param Actor                $actor Who pressed it.
	 * @param string               $uid   The deal.
	 * @param array<string, mixed> $in    project, template, contract, deposit, welcome, questionnaire.
	 * @return array{deal: array<string, mixed>, steps: list<array<string, mixed>>}
	 * @throws ActionError When the deal is not won or has no client.
	 */
	public function start( Actor $actor, string $uid, array $in ): array {
		$deals = $this->plugin->service( 'deals' );
		$deal  = (array) $deals->load( $actor, $uid, Policy::UPDATE );
		if ( 'won' !== (string) $deal['status'] ) {
			throw ActionError::validation( __( 'Only a won deal starts the work. Mark it won first.', 'cliezoo' ) );
		}
		$client = (int) ( $deal['client_id'] ?? 0 ) > 0
			? $this->plugin->service( 'clients' )->repository()->find( (int) $deal['client_id'] )
			: null;
		if ( ! is_array( $client ) ) {
			throw ActionError::validation( __( 'The work is for a client, and this deal has none yet.', 'cliezoo' ) );
		}

		$steps   = array();
		$project = (int) ( $deal['project_id'] ?? 0 ) > 0
			? (string) ( $this->plugin->service( 'projects' )->repository()->find( (int) $deal['project_id'] )['uid'] ?? '' )
			: '';

		if ( ! empty( $in['project'] ) ) {
			$steps[] = $this->step(
				'project',
				function () use ( $actor, $deal, $client, $in, &$project ): array {
					if ( '' !== $project ) {
						throw ActionError::conflict( __( 'This deal already has a project.', 'cliezoo' ) );
					}
					$made    = $this->project( $actor, $deal, $client, (string) ( $in['template'] ?? '' ) );
					$project = (string) $made['uid'];
					return $made;
				}
			);
		}

		$contract = trim( (string) ( $in['contract'] ?? '' ) );
		if ( '' !== $contract ) {
			$steps[] = $this->step(
				'contract',
				function () use ( $actor, $deal, $contract ): array {
					$row = $this->plugin->service( 'documents' )->repository()->find_by_uid( $contract );
					if ( ! is_array( $row ) || (int) ( $row['deal_id'] ?? 0 ) !== (int) $deal['id'] ) {
						throw ActionError::validation( __( 'That document is not one of this deal’s.', 'cliezoo' ) );
					}
					$this->plugin->actions()->run( 'documents.send', $actor, array( 'uid' => $contract ) );
					// Out for signature where it has people to sign it;
					// otherwise it is sent to be accepted, as a quote is.
					if ( $this->plugin->entities()->has( 'document_signers' )
						&& $this->plugin->service( 'document_signers' )->repository()->where( array( 'document_id' => (int) $row['id'] ), 'id', 1 ) ) {
						$this->plugin->actions()->run( 'documents.ask_to_sign', $actor, array( 'uid' => $contract ) );
					}
					return array(
						'uid'   => $contract,
						'label' => (string) ( $row['name'] ?? '' ),
					);
				}
			);
		}

		$deposit = (int) ( $in['deposit'] ?? 0 );
		if ( $deposit > 0 ) {
			$steps[] = $this->step(
				'deposit',
				fn(): array => $this->deposit( $actor, $deal, $client, $project, $deposit )
			);
		}

		$welcome = trim( (string) ( $in['welcome'] ?? '' ) );
		if ( '' !== $welcome ) {
			$steps[] = $this->step(
				'welcome',
				function () use ( $actor, $deal, $client, $welcome, &$project ): array {
					$made = (array) $this->plugin->actions()->run(
						'conversations.create',
						$actor,
						array_filter(
							array(
								'title'   => sprintf(
									/* translators: %s: what was sold. */
									__( 'Welcome — %s', 'cliezoo' ),
									(string) $deal['name']
								),
								'client'  => (string) $client['uid'],
								'project' => '' !== $project ? $project : null,
							)
						)
					);
					$this->plugin->actions()->run(
						'conversations.send',
						$actor,
						array(
							'uid'  => (string) $made['uid'],
							'body' => $welcome,
						)
					);
					return array(
						'uid'   => (string) $made['uid'],
						'label' => (string) ( $made['title'] ?? '' ),
					);
				}
			);
		}

		// Sent, where questionnaires are (Cliezoo Pro).
		$questionnaire = trim( (string) ( $in['questionnaire'] ?? '' ) );
		if ( '' !== $questionnaire && null !== $this->plugin->actions()->get( 'forms.send' ) ) {
			$steps[] = $this->step(
				'questionnaire',
				function () use ( $actor, $deal, $client, $questionnaire, &$project ): array {
					$contact = (int) ( $deal['contact_id'] ?? 0 ) > 0
						? (string) ( $this->plugin->service( 'contacts' )->repository()->find( (int) $deal['contact_id'] )['uid'] ?? '' )
						: '';
					$form    = (array) $this->plugin->actions()->run(
						'forms.from_template',
						$actor,
						array_filter(
							array(
								'template' => $questionnaire,
								'client'   => (string) $client['uid'],
								'contact'  => '' !== $contact ? $contact : null,
								'project'  => '' !== $project ? $project : null,
							)
						)
					);
					$this->plugin->actions()->run( 'forms.send', $actor, array( 'uid' => (string) $form['uid'] ) );
					return array(
						'uid'   => (string) $form['uid'],
						'label' => (string) ( $form['name'] ?? '' ),
					);
				}
			);
		}

		return array(
			'deal'  => $deals->present( $actor, (array) $deals->repository()->find( (int) $deal['id'] ) ),
			'steps' => $steps,
		);
	}

	/**
	 * One step, and what became of it.
	 *
	 * @param string   $name What the step is.
	 * @param callable $run  Does it, handing back uid and label.
	 * @return array<string, mixed>
	 */
	private function step( string $name, callable $run ): array {
		try {
			$made = (array) $run();
			return array(
				'step'  => $name,
				'done'  => true,
				'uid'   => (string) ( $made['uid'] ?? '' ),
				'label' => (string) ( $made['label'] ?? $made['name'] ?? '' ),
			);
		} catch ( ActionError $error ) {
			return array(
				'step'  => $name,
				'done'  => false,
				'error' => $error->getMessage(),
			);
		}
	}

	/**
	 * The project, from a template when one was chosen.
	 *
	 * @param Actor                $actor    Who pressed it.
	 * @param array<string, mixed> $deal     The deal.
	 * @param array<string, mixed> $client   Its client.
	 * @param string               $template A project template, or ''.
	 * @return array<string, mixed> uid, label.
	 */
	private function project( Actor $actor, array $deal, array $client, string $template ): array {
		if ( '' === $template ) {
			$made = $this->plugin->get( Deals::class )->to_project( $actor, (string) $deal['uid'] );
			return array(
				'uid'   => (string) ( $made['project']['uid'] ?? '' ),
				'label' => (string) ( $made['project']['name'] ?? '' ),
			);
		}

		// Whoever won the work runs it, as without a template.
		$owner    = ! empty( $deal['owner_id'] ) ? $this->plugin->service( 'members' )->repository()->find( (int) $deal['owner_id'] ) : null;
		$made     = (array) $this->plugin->actions()->run(
			'projects.from_template',
			$actor,
			array_filter(
				array(
					'uid'    => $template,
					'name'   => (string) $deal['name'],
					'client' => (string) $client['uid'],
					'owner'  => (string) ( $owner['uid'] ?? '' ),
				)
			)
		);
		$projects = $this->plugin->service( 'projects' )->repository();
		$row      = (array) $projects->find_by_uid( (string) $made['uid'] );
		// What was sold, as the template cannot know it.
		$projects->update(
			(int) $row['id'],
			array_filter(
				array(
					'contract_value' => (int) ( $deal['value'] ?? 0 ),
					'currency'       => (string) ( $deal['currency'] ?? '' ),
				)
			)
		);
		$this->plugin->service( 'deals' )->repository()->update( (int) $deal['id'], array( 'project_id' => (int) $row['id'] ) );

		/** This action is documented in src/Platform/Deals/Deals.php */
		do_action( 'cliezoo_deal_to_project', $deal, $row, $actor );

		return array(
			'uid'   => (string) $row['uid'],
			'label' => (string) $row['name'],
		);
	}

	/**
	 * The deposit, as a draft invoice for part of what was sold.
	 *
	 * A draft, not sent: an invoice is money asked for, and somebody reads
	 * it before it goes.
	 *
	 * @param Actor                $actor   Who pressed it.
	 * @param array<string, mixed> $deal    The deal.
	 * @param array<string, mixed> $client  Its client.
	 * @param string               $project The project's uid, or ''.
	 * @param int                  $percent How much of the deal, in per cent.
	 * @return array<string, mixed> uid, label.
	 * @throws ActionError When the percentage or the deal's value will not make one.
	 * @throws \Throwable When the invoice's line cannot be added; the draft is removed first.
	 */
	private function deposit( Actor $actor, array $deal, array $client, string $project, int $percent ): array {
		if ( $percent > 100 ) {
			throw ActionError::validation( __( 'A deposit is part of what was sold, so at most all of it.', 'cliezoo' ) );
		}
		$amount = (int) round( (int) ( $deal['value'] ?? 0 ) * $percent / 100 );
		if ( $amount <= 0 ) {
			throw ActionError::validation( __( 'The deal has no value, so there is nothing to ask a deposit of.', 'cliezoo' ) );
		}
		$currency = (string) ( $deal['currency'] ?? '' );

		$invoice = (array) $this->plugin->actions()->run(
			'invoices.create',
			$actor,
			array_filter(
				array(
					'client'   => (string) $client['uid'],
					'currency' => $currency,
					'deal'     => (string) $deal['uid'],
					'project'  => '' !== $project ? $project : null,
				)
			)
		);
		try {
			$this->plugin->actions()->run(
				'invoice_lines.create',
				$actor,
				array_filter(
					array(
						'invoice'  => (string) $invoice['uid'],
						'title'    => sprintf(
							/* translators: 1: a percentage, 2: what was sold. */
							__( 'Deposit: %1$d%% of %2$s', 'cliezoo' ),
							$percent,
							(string) $deal['name']
						),
						'quantity' => 1,
						'rate'     => $amount,
						'currency' => $currency,
					)
				)
			);
		} catch ( \Throwable $error ) {
			// A draft for nothing would be left to be found, numbered and
			// sent: the step is said to have failed, and leaves nothing.
			$invoices = $this->plugin->service( 'invoices' );
			$row      = $invoices->repository()->find_by_uid( (string) $invoice['uid'] );
			if ( is_array( $row ) ) {
				$invoices->purge_row( Actor::system(), $row );
			}
			throw $error;
		}
		return array(
			'uid'   => (string) $invoice['uid'],
			'label' => (string) ( $invoice['number'] ?? '' ),
		);
	}
}
