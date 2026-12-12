<?php
/**
 * PDFs: documents, invoices, receipts, certificates, docs, sealed copies.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Infrastructure\Pdf;

use Cliezoo\Core\Actions\ActionRegistry;
use Cliezoo\Core\Actions\Op;
use Cliezoo\Core\BaseModule;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The plugin's own PDF engine (lib/pdf; decision S02) put to work. Every
 * route answers with the file as JSON (name, type, base64 data), as the
 * app's other downloads do; none is offered to agents, which have the
 * records themselves.
 */
final class PdfModule extends BaseModule {

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'pdf';
	}

	/**
	 * {@inheritDoc}
	 */
	public function switchable(): bool {
		return false;
	}

	/**
	 * Registers the services, the hooks and the routes.
	 *
	 * @param Plugin $plugin Plugin.
	 * @return void
	 */
	public function register( Plugin $plugin ): void {
		$plugin->container()->set( Pdf::class, static fn(): Pdf => new Pdf( $plugin ) );
		$plugin->container()->set( SigningKey::class, static fn(): SigningKey => new SigningKey( $plugin ) );
		$plugin->container()->set( SignedCopy::class, static fn(): SignedCopy => new SignedCopy( $plugin ) );
		$plugin->container()->set( PdfExports::class, static fn(): PdfExports => new PdfExports( $plugin ) );

		$plugin->get( SignedCopy::class )->hooks();

		// An email that asked for a PDF gets one made as it is sent, and the
		// file goes once it has.
		add_filter(
			'cliezoo_email_made_attachments',
			static fn( array $paths, array $meta ): array => $plugin->get( PdfExports::class )->attach( $paths, $meta ),
			10,
			2
		);
		add_action(
			'cliezoo_email_made_attachments_done',
			static function ( array $paths ): void {
				foreach ( $paths as $path ) {
					Pdf::forget( (string) $path );
				}
			}
		);

		// The sealing key is a secret: re-keying finds it here.
		add_filter(
			'cliezoo_secret_options',
			static function ( array $where ): array {
				$where[] = array( SigningKey::OPTION, 'key', SigningKey::CONTEXT );
				return $where;
			}
		);

		add_action(
			'cliezoo_register_actions',
			static function ( ActionRegistry $registry ) use ( $plugin ): void {
				self::actions( $registry, $plugin );
			}
		);
	}

	/**
	 * The routes.
	 *
	 * @param ActionRegistry $registry Registry.
	 * @param Plugin         $plugin   Plugin.
	 * @return void
	 */
	private static function actions( ActionRegistry $registry, Plugin $plugin ): void {
		$exports  = static fn(): PdfExports => $plugin->get( PdfExports::class );
		$signed   = static fn( Actor $actor ): bool => ! $actor->is_guest();
		$evidence = static fn( Actor $actor ): bool => $actor->is_staff() && 'none' !== $actor->scope( 'documents' );
		$uid      = '(?P<uid>[0-9A-HJKMNP-TV-Z]{26})';
		$file     = array( 'ability' => false );

		$registry->add(
			Op::make( 'documents.pdf', __( 'A document as a PDF', 'cliezoo' ) )
				->describe( __( 'The quote, proposal, contract or statement of work as the client reads it, to keep or print. A draft says so across every page.', 'cliezoo' ) )
				->input( array( 'uid' => Op::uid() ) )
				->allow( $signed )
				->run( static fn( Actor $actor, array $in ): array => $exports()->document( $actor, (string) $in['uid'] ) )
				->rest( 'GET', '/documents/' . $uid . '/pdf' )
				->readonly()
				->with( $file )
		);

		$registry->add(
			Op::make( 'documents.certificate', __( 'The signature audit certificate', 'cliezoo' ) )
				->describe( __( 'Who signed, as what, how, when, from where, and the fingerprint of the words they signed — from the evidence kept when they did. It carries addresses, so only whoever may read the evidence gets it.', 'cliezoo' ) )
				->input( array( 'uid' => Op::uid() ) )
				->allow( $evidence )
				->run( static fn( Actor $actor, array $in ): array => $exports()->certificate( $actor, (string) $in['uid'] ) )
				->rest( 'GET', '/documents/' . $uid . '/certificate' )
				->readonly()
				->with( $file )
		);

		$registry->add(
			Op::make( 'documents.signed_copy', __( 'The sealed signed copy', 'cliezoo' ) )
				->describe( __( 'The document as everybody signed it, with its audit certificate, in one PDF sealed so that any later change shows. Made once, when the last person signs.', 'cliezoo' ) )
				->input( array( 'uid' => Op::uid() ) )
				->allow( $evidence )
				->run( static fn( Actor $actor, array $in ): array => $exports()->signed_copy( $actor, (string) $in['uid'] ) )
				->rest( 'GET', '/documents/' . $uid . '/signed-copy' )
				->readonly()
				->with( $file )
		);

		$registry->add(
			Op::make( 'invoices.pdf', __( 'An invoice as a PDF', 'cliezoo' ) )
				->describe( __( 'The invoice in its own layout and the studio’s design. A finalised invoice says what was sent; what has been paid and what is owed are as of now.', 'cliezoo' ) )
				->input( array( 'uid' => Op::uid() ) )
				->allow( $signed )
				->run( static fn( Actor $actor, array $in ): array => $exports()->invoice( $actor, (string) $in['uid'] ) )
				->rest( 'GET', '/invoices/' . $uid . '/pdf' )
				->readonly()
				->with( $file )
		);

		$registry->add(
			Op::make( 'invoices.parties', __( 'Who an invoice is from and to', 'cliezoo' ) )
				->describe( __( 'The From and Bill to lines exactly as the invoice’s PDF prints them, so the preview says the same (F-0220).', 'cliezoo' ) )
				->input( array( 'uid' => Op::uid() ) )
				->allow( $signed )
				->run( static fn( Actor $actor, array $in ): array => $exports()->invoice_parties( $actor, (string) $in['uid'] ) )
				->rest( 'GET', '/invoices/' . $uid . '/parties' )
				->readonly()
		);

		$registry->add(
			Op::make( 'payments.receipt', __( 'A payment’s receipt', 'cliezoo' ) )
				->describe( __( 'Who paid whom, how much, when, how, and which invoices it settled.', 'cliezoo' ) )
				->input( array( 'uid' => Op::uid() ) )
				->allow( $signed )
				->run( static fn( Actor $actor, array $in ): array => $exports()->receipt( $actor, (string) $in['uid'] ) )
				->rest( 'GET', '/payments/' . $uid . '/receipt' )
				->readonly()
				->with( $file )
		);

		$registry->add(
			Op::make( 'docs.pdf', __( 'A doc as a PDF', 'cliezoo' ) )
				->describe( __( 'The doc with its headings, lists, tables and the pictures you may see; embeds stay links.', 'cliezoo' ) )
				->input( array( 'uid' => Op::uid() ) )
				->allow( $signed )
				->run( static fn( Actor $actor, array $in ): array => $exports()->doc( $actor, (string) $in['uid'] ) )
				->rest( 'GET', '/docs/' . $uid . '/pdf' )
				->readonly()
				->with( $file )
		);
	}
}
