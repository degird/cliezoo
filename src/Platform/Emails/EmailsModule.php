<?php
/**
 * Writing to one person, from inside the record.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Emails;

use Cliezoo\Core\Actions\ActionRegistry;
use Cliezoo\Core\Actions\Op;
use Cliezoo\Core\BaseModule;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The email a person writes, as opposed to the ones the plugin sends.
 *
 * It needs no table of its own: an email is an email, and the log every
 * other one goes through is where this belongs too. That is the whole
 * point — the record's history says what was sent and when, without
 * anybody pasting it into a note afterwards.
 */
final class EmailsModule extends BaseModule {

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'emails';
	}

	/**
	 * {@inheritDoc}
	 */
	public function dependencies(): array {
		return array( 'mail' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function switchable(): bool {
		return true;
	}

	/**
	 * {@inheritDoc}
	 */
	public function entities(): array {
		return array();
	}

	/**
	 * Registers the service and its actions.
	 *
	 * @param Plugin $plugin The plugin.
	 * @return void
	 */
	public function register( Plugin $plugin ): void {
		$plugin->container()->set( Outbox::class, static fn(): Outbox => new Outbox( $plugin ) );

		add_action(
			'cliezoo_job_email_personal',
			static function ( array $args ) use ( $plugin ): void {
				$plugin->get( Outbox::class )->send_scheduled( $args );
			}
		);

		add_action(
			'cliezoo_register_actions',
			static function ( ActionRegistry $registry ) use ( $plugin ): void {
				$outbox = static fn(): Outbox => $plugin->get( Outbox::class );
				$writer = static fn( Actor $actor ): bool =>
					$actor->is_staff() && $actor->allows( 'email_send' );

				$registry->add(
					Op::make( 'emails.send', __( 'Write to somebody', 'cliezoo' ) )
						->describe(
							__(
								'Sends one email to one person from inside the record it is about, so the record keeps it. It is drawn with the workspace’s own branding, like every other email it sends. This is not a mailing list: sequences and bulk sending are Pro.',
								'cliezoo'
							)
						)
						->input(
							array(
								'to'          => array(
									'type'     => 'string',
									'format'   => 'email',
									'required' => true,
								),
								'cc'          => array(
									'type'    => 'array',
									'items'   => array( 'type' => 'string' ),
									'default' => array(),
								),
								'bcc'         => array(
									'type'    => 'array',
									'items'   => array( 'type' => 'string' ),
									'default' => array(),
								),
								'subject'     => Op::str( 255 ),
								'body'        => array(
									'type'    => 'string',
									'default' => '',
								),
								// Which record it belongs to, so its
								// history keeps it.
								'about'       => array(
									'type'    => 'string',
									'pattern' => '^[a-z_]{2,40}$',
									'default' => '',
								),
								'uid'         => Op::uid( false ),
								'at'          => Op::str( 40 ),
								'attachments' => array(
									'type'    => 'array',
									'items'   => array( 'type' => 'string' ),
									'default' => array(),
								),
							)
						)
						->allow( $writer )
						->run(
							static fn( Actor $actor, array $in ): array => $outbox()->send( $actor, $in )
						)
						->rest( 'POST', '/emails/send' )
				);

				$registry->add(
					Op::make( 'emails.unsend', __( 'Call back a scheduled email', 'cliezoo' ) )
						->describe(
							__(
								'Stops one that has not gone yet. One that has gone cannot be taken back, and the answer says so rather than pretending.',
								'cliezoo'
							)
						)
						->input( array( 'uid' => Op::uid() ) )
						->allow( $writer )
						->run(
							static fn( Actor $actor, array $in ): array => $outbox()->unsend( $actor, (string) $in['uid'] )
						)
						->rest( 'POST', '/emails/(?P<uid>[0-9A-HJKMNP-TV-Z]{26})/unsend' )
				);
			}
		);
	}
}
