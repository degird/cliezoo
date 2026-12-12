<?php
/**
 * How an invoice looks, and the layouts it can be drawn in.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Invoices;

use Cliezoo\Core\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The look a studio sets once, and the layouts it can choose between.
 *
 * Two things are worth separating, because the competitors conflate them
 * and it costs their users money.
 *
 * **A default is not a copy.** What is set here fills in a new invoice and
 * then stops mattering: an invoice already sent keeps its own wording in
 * its snapshot, so changing the footer next spring does not rewrite what a
 * client was told last autumn.
 *
 * **A layout is a choice per invoice, not per workspace.** A studio
 * sending a one-line retainer and a forty-line build wants them to look
 * different, and Kitchen charges for the second layout. There is no limit
 * on how many are offered here, and none of them is behind a price.
 */
final class InvoiceDesign {

	/**
	 * The plugin.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Holds the plugin it reads its settings from.
	 *
	 * @param Plugin $plugin The plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * The layouts an invoice can be drawn in.
	 *
	 * Each is a way of arranging the same facts, not a different set of
	 * them — so any invoice can be shown in any of them, and switching
	 * never loses anything.
	 *
	 * @return array<int, array<string, string>>
	 */
	public static function layouts(): array {
		/**
		 * The invoice layouts on offer. An add-on may register more.
		 *
		 * @param array<int, array<string, string>> $layouts Layouts.
		 */
		return (array) apply_filters(
			'cliezoo_invoice_layouts',
			array(
				array(
					'id'          => 'standard',
					'label'       => __( 'Standard', 'cliezoo' ),
					'description' => __(
						'What most people expect: who it is from and to, the lines, the total.',
						'cliezoo'
					),
				),
				array(
					'id'          => 'compact',
					'label'       => __( 'Compact', 'cliezoo' ),
					'description' => __(
						'For a short bill — a retainer, one line, one number — on one short page.',
						'cliezoo'
					),
				),
				array(
					'id'          => 'detailed',
					'label'       => __( 'Detailed', 'cliezoo' ),
					'description' => __(
						'Room for a description under every line, for work that needs explaining.',
						'cliezoo'
					),
				),
				array(
					'id'          => 'letter',
					'label'       => __( 'Letter', 'cliezoo' ),
					'description' => __(
						'A note first and the figures below it, for a client who reads before they pay.',
						'cliezoo'
					),
				),
			)
		);
	}

	/**
	 * Whether a layout is one this site offers.
	 *
	 * @param string $id The layout.
	 * @return bool
	 */
	public static function has_layout( string $id ): bool {
		foreach ( self::layouts() as $one ) {
			if ( ( $one['id'] ?? '' ) === $id ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * What a new invoice starts with.
	 *
	 * Read when one is made and then forgotten: an invoice keeps its own
	 * wording, so changing these never reaches an invoice already written.
	 *
	 * @return array<string, mixed>
	 */
	public function defaults(): array {
		$all = (array) $this->plugin->settings()->all( 'invoices' );
		return array(
			'layout'               => (string) ( $all['layout'] ?? 'standard' ),
			'terms'                => (string) ( $all['terms'] ?? 'net_30' ),
			'notes'                => (string) ( $all['notes'] ?? '' ),
			'terms_text'           => (string) ( $all['terms_text'] ?? '' ),
			'payment_instructions' => (string) ( $all['payment_instructions'] ?? '' ),
			'footer'               => (string) ( $all['footer'] ?? '' ),
			// The language a new invoice is written in when its client has
			// none of its own (D-0066).
			'language'             => (string) ( $all['language'] ?? '' ),
		);
	}

	/**
	 * The look: what a client sees at the top of the page.
	 *
	 * @return array<string, mixed>
	 */
	public function look(): array {
		$all = (array) $this->plugin->settings()->all( 'invoices' );
		return array(
			'title'        => (string) ( $all['title'] ?? '' ),
			'accent'       => (string) ( $all['accent'] ?? '' ),
			'header_bg'    => (string) ( $all['header_bg'] ?? '' ),
			'header_fg'    => (string) ( $all['header_fg'] ?? '' ),
			'logo'         => (string) ( $all['logo'] ?? '' ),
			'header_image' => (string) ( $all['header_image'] ?? '' ),
			'bill_from'    => (string) ( $all['bill_from'] ?? '' ),
		);
	}

	/**
	 * The settings a studio can change.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function schema(): array {
		return array(
			// The look.
			'title'                => array(
				'type'    => 'string',
				'default' => '',
			),
			'accent'               => array(
				'type'    => 'string',
				'default' => '',
			),
			// The band behind the header and the words on it, separately.
			// One accent was doing all three jobs, so a studio with a dark
			// brand got dark words on a dark band and no way to say so.
			'header_bg'            => array(
				'type'    => 'string',
				'default' => '',
			),
			'header_fg'            => array(
				'type'    => 'string',
				'default' => '',
			),
			'logo'                 => array(
				'type'    => 'string',
				'default' => '',
			),
			'header_image'         => array(
				'type'    => 'string',
				'default' => '',
			),
			// Who it is from, where that is not simply the workspace's own
			// address — a studio billing through a holding company.
			'bill_from'            => array(
				'type'    => 'string',
				'default' => '',
			),
			// Whether an invoice email carries the invoice as a PDF as well
			// as its link. The link stays the live answer to "what do I owe".
			'attach_pdf'           => array(
				'type'    => 'boolean',
				'default' => true,
			),
			// What a new one starts with.
			'layout'               => array(
				'type'    => 'string',
				'default' => 'standard',
			),
			'terms'                => array(
				'type'    => 'string',
				'default' => 'net_30',
			),
			'notes'                => array(
				'type'    => 'string',
				'default' => '',
			),
			'terms_text'           => array(
				'type'    => 'string',
				'default' => '',
			),
			'payment_instructions' => array(
				'type'    => 'string',
				'default' => '',
			),
			'footer'               => array(
				'type'    => 'string',
				'default' => '',
			),
			'language'             => array(
				'type'      => 'string',
				'maxLength' => 12,
				'pattern'   => '^([a-z]{2,3}(_[A-Z]{2})?)?$',
				'default'   => '',
			),
		);
	}
}
