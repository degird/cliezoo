<?php
/**
 * Cliezoo → Welcome: the first page of Cliezoo's menu.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Core\Admin;

use Cliezoo\Core\App\AppRouter;
use Cliezoo\Core\ProState;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What Cliezoo is, what Pro adds, and the way into the app: a version
 * hero, then what Cliezoo includes and what Pro adds, as bento cards with
 * small product moments built in HTML, in the website's look
 * (assets/css/welcome.css, on this page only).
 *
 * It is the only page in Cliezoo that talks about upgrading, and it does
 * so quietly: no prices (those live on the pricing page, so a change of
 * price needs no release), nothing fetched from anywhere, no checkout.
 * With Pro installed it stops selling: the main button manages Pro's
 * licence and Pro's cards read "Included".
 */
final class WelcomePage {

	/**
	 * Lucide icon paths (24 × 24, stroke).
	 */
	private const ICONS = array(
		'crown'     => '<path d="M11.562 3.266a.5.5 0 0 1 .876 0L15.39 8.87a1 1 0 0 0 1.516.294L21.183 5.5a.5.5 0 0 1 .798.519l-2.834 10.246a1 1 0 0 1-.956.734H5.81a1 1 0 0 1-.957-.734L2.02 6.02a.5.5 0 0 1 .798-.519l4.276 3.664a1 1 0 0 0 1.516-.294z"/><path d="M5 21h14"/>',
		'key'       => '<path d="M2.586 17.414A2 2 0 0 0 2 18.828V21a1 1 0 0 0 1 1h3a1 1 0 0 0 1-1v-1a1 1 0 0 1 1-1h1a1 1 0 0 0 1-1v-1a1 1 0 0 1 1-1h.172a2 2 0 0 0 1.414-.586l.814-.814a6.5 6.5 0 1 0-4-4z"/><circle cx="16.5" cy="7.5" r=".5" fill="currentColor"/>',
		'arrow'     => '<path d="M5 12h14"/><path d="m12 5 7 7-7 7"/>',
		'dashboard' => '<rect width="7" height="9" x="3" y="3" rx="1"/><rect width="7" height="5" x="14" y="3" rx="1"/><rect width="7" height="9" x="14" y="12" rx="1"/><rect width="7" height="5" x="3" y="16" rx="1"/>',
		'chat'      => '<path d="M7.9 20A9 9 0 1 0 4 16.1L2 22Z"/>',
		'users'     => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
		'folder'    => '<path d="M20 20a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2h-7.9a2 2 0 0 1-1.69-.9L9.6 3.9A2 2 0 0 0 7.93 3H4a2 2 0 0 0-2 2v13a2 2 0 0 0 2 2Z"/>',
		'pen'       => '<path d="M12 20h9"/><path d="M16.376 3.622a1 1 0 0 1 3.002 3.002L7.368 18.635a2 2 0 0 1-.855.506l-2.872.838a.5.5 0 0 1-.62-.62l.838-2.872a2 2 0 0 1 .506-.854z"/>',
		'receipt'   => '<path d="M4 2v20l2-1 2 1 2-1 2 1 2-1 2 1 2-1 2 1V2l-2 1-2-1-2 1-2-1-2 1-2-1-2 1Z"/><path d="M16 8h-6a2 2 0 1 0 0 4h4a2 2 0 1 1 0 4H8"/><path d="M12 17.5v-11"/>',
		'cloud'     => '<path d="M17.5 19H9a7 7 0 1 1 6.71-9h1.79a4.5 4.5 0 1 1 0 9Z"/>',
		'repeat'    => '<path d="m17 2 4 4-4 4"/><path d="M3 11v-1a4 4 0 0 1 4-4h14"/><path d="m7 22-4-4 4-4"/><path d="M21 13v1a4 4 0 0 1-4 4H3"/>',
		'chart'     => '<path d="M3 3v16a2 2 0 0 0 2 2h16"/><path d="M18 17V9"/><path d="M13 17V5"/><path d="M8 17v-3"/>',
		'zap'       => '<path d="M4 14a1 1 0 0 1-.78-1.63l9.9-10.2a.5.5 0 0 1 .86.46l-1.92 6.02A1 1 0 0 0 13 10h7a1 1 0 0 1 .78 1.63l-9.9 10.2a.5.5 0 0 1-.86-.46l1.92-6.02A1 1 0 0 0 11 14z"/>',
		'sparkles'  => '<path d="M9.937 15.5A2 2 0 0 0 8.5 14.063l-6.135-1.582a.5.5 0 0 1 0-.962L8.5 9.936A2 2 0 0 0 9.937 8.5l1.582-6.135a.5.5 0 0 1 .963 0L14.063 8.5A2 2 0 0 0 15.5 9.937l6.135 1.581a.5.5 0 0 1 0 .964L15.5 14.063a2 2 0 0 0-1.437 1.437l-1.582 6.135a.5.5 0 0 1-.963 0z"/>',
		'check'     => '<path d="M20 6 9 17l-5-5"/>',
	);

	/**
	 * Loads the page's stylesheet, on this page only.
	 *
	 * @return void
	 */
	public static function hooks(): void {
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * The stylesheet, on Cliezoo → Welcome and nowhere else in wp-admin.
	 *
	 * @param string $hook_suffix The admin page's hook.
	 * @return void
	 */
	public static function enqueue( $hook_suffix ): void {
		if ( 'toplevel_page_' . AdminPage::SLUG !== $hook_suffix ) {
			return;
		}
		wp_enqueue_style( 'cliezoo-welcome', CLIEZOO_URL . 'assets/css/welcome.css', array(), CLIEZOO_VERSION );
	}

	/**
	 * The page.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( 'cliezoo_manage_settings' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'cliezoo' ) );
		}
		$pro = ProState::installed();
		// The markup is built from escaped parts and the fixed icon paths above.
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<div class="wrap czw">';
		echo '<h1 class="screen-reader-text">' . esc_html__( 'Welcome to Cliezoo', 'cliezoo' ) . '</h1>';
		echo '<hr class="wp-header-end">';
		echo self::hero( $pro );
		echo self::free_section();
		echo self::pro_section( $pro );
		echo self::closing( $pro );
		echo '</div>';
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * The hero: the logo, the version, the tagline and the two buttons.
	 *
	 * @param bool $pro Whether Pro is installed.
	 * @return string
	 */
	private static function hero( bool $pro ): string {
		$version = implode( '.', array_slice( explode( '.', CLIEZOO_VERSION ), 0, 2 ) );
		return '<section class="czw-hero">'
			. '<div class="czw-hero__glow" aria-hidden="true"></div>'
			. '<p class="czw-brand">' . Brand::mark( 40, 'czw-mark' ) . '<span>Cliezoo</span></p>'
			. '<p class="czw-hero__version" aria-hidden="true">' . esc_html( $version ) . '</p>'
			. '<p class="czw-hero__tagline">' . esc_html__( 'Your whole client business, inside WordPress.', 'cliezoo' ) . '</p>'
			. '<p class="czw-hero__lead">' . esc_html(
				sprintf(
					/* translators: %s: version number, for example 1.0. */
					__( 'Welcome to Cliezoo %s. Your clients, projects, client portal, documents and invoices are ready, on your own site and with your own data.', 'cliezoo' ),
					$version
				)
			) . '</p>'
			. self::actions( $pro )
			. '</section>';
	}

	/**
	 * Upgrade to Pro (or Manage licence while Pro is installed), and Open
	 * Cliezoo.
	 *
	 * @param bool $pro Whether Pro is installed.
	 * @return string
	 */
	private static function actions( bool $pro ): string {
		$open = '<a class="czw-btn czw-btn--glass" href="' . esc_url( AppRouter::app_url() ) . '">' . self::icon( 'dashboard' ) . esc_html__( 'Open Cliezoo', 'cliezoo' ) . '</a>';
		if ( ! $pro ) {
			$main = self::external( ProState::PRICING_URL, self::icon( 'crown', 'czw-crown' ) . esc_html__( 'Upgrade to Pro', 'cliezoo' ), 'czw-btn czw-btn--pro' );
		} elseif ( '' !== ProState::licence_url() ) {
			// Pro's own page in this admin: the same tab.
			$main = '<a class="czw-btn czw-btn--pro" href="' . esc_url( ProState::licence_url() ) . '">' . self::icon( 'key' ) . esc_html__( 'Manage licence', 'cliezoo' ) . '</a>';
		} else {
			$main = '';
		}
		return '<div class="czw-actions">' . $main . $open . '</div>';
	}

	/**
	 * What Cliezoo includes.
	 *
	 * @return string
	 */
	private static function free_section(): string {
		return '<section class="czw-section">'
			. self::header(
				__( 'Free forever', 'cliezoo' ),
				__( 'A complete client workspace. Free.', 'cliezoo' ),
				__( 'No caps on clients, projects, records or people. Everything stays in your WordPress database.', 'cliezoo' )
			)
			. '<div class="czw-bento">'
			. self::card( 'lg', 'plain', __( 'Every client in one place', 'cliezoo' ), __( 'Leads, clients, contacts and deals, with their projects, files, documents and invoices beside them.', 'cliezoo' ), self::mock_clients() )
			. self::card( 'lg', 'ocean', __( 'A client portal they actually use', 'cliezoo' ), __( 'Clients sign in on your domain to see their projects, approve files, sign documents and pay invoices.', 'cliezoo' ), self::mock_portal() )
			. self::card( 'sm', 'plain', __( 'Projects, tasks and files', 'cliezoo' ), __( 'Boards, milestones and a files area with real permissions.', 'cliezoo' ), '', 'folder' )
			. self::card( 'sm', 'plain', __( 'Proposals, signed online', 'cliezoo' ), __( 'Quotes, proposals and contracts with built-in e-signature.', 'cliezoo' ), '', 'pen' )
			. self::card( 'sm', 'plain', __( 'Invoices, payments and time', 'cliezoo' ), __( 'Track time, invoice it and get paid, with reminders.', 'cliezoo' ), '', 'receipt' )
			. '</div></section>';
	}

	/**
	 * What Pro adds. Text only: no Pro code runs here.
	 *
	 * @param bool $pro Whether Pro is installed.
	 * @return string
	 */
	private static function pro_section( bool $pro ): string {
		$extras = array(
			__( 'Proofing and approval chains', 'cliezoo' ),
			__( 'Team planning and timesheets', 'cliezoo' ),
			__( 'Profitability and cost rates', 'cliezoo' ),
			__( 'White-label branding', 'cliezoo' ),
		);
		$chips  = '';
		foreach ( $extras as $extra ) {
			$chips .= '<li>' . self::icon( 'check' ) . esc_html( $extra ) . '</li>';
		}
		return '<section class="czw-section czw-section--dark">'
			. self::header(
				$pro ? __( 'Cliezoo Pro · installed', 'cliezoo' ) : __( 'Cliezoo Pro', 'cliezoo' ),
				__( 'AI and automations that do the busywork.', 'cliezoo' ),
				$pro
					? __( 'Everything below comes with your Pro licence. Set it up from Cliezoo\'s settings.', 'cliezoo' )
					: __( 'Pro adds features on top of the ones you have, with your own AI provider keys. It never takes anything away.', 'cliezoo' ),
				true,
				$pro ? '' : self::compare_button()
			)
			. '<div class="czw-bento">'
			. self::card( 'lg', 'ai', __( 'An AI assistant for your workspace', 'cliezoo' ), __( 'It catches you up on a client, drafts proposals and updates, and prepares actions for you to approve.', 'cliezoo' ), self::mock_approval(), '', $pro )
			. self::card( 'lg', 'night', __( 'Automations that run themselves', 'cliezoo' ), __( 'When something happens, the routine steps follow: projects, invoices, emails and tasks.', 'cliezoo' ), self::mock_automation(), '', $pro )
			. self::card( 'sm', 'dark', __( 'Your own storage', 'cliezoo' ), __( 'Files and backups in Amazon S3, Cloudflare R2 or Google Drive.', 'cliezoo' ), '', 'cloud', $pro )
			. self::card( 'sm', 'dark', __( 'Recurring billing', 'cliezoo' ), __( 'Retainers and subscriptions, billed on a schedule.', 'cliezoo' ), '', 'repeat', $pro )
			. self::card( 'sm', 'dark', __( 'Advanced reports', 'cliezoo' ), __( 'Revenue, utilisation, profitability and forecasts.', 'cliezoo' ), '', 'chart', $pro )
			. '</div>'
			. '<ul class="czw-chips">' . $chips . '</ul>'
			. '</section>';
	}

	/**
	 * The closing band.
	 *
	 * @param bool $pro Whether Pro is installed.
	 * @return string
	 */
	private static function closing( bool $pro ): string {
		return '<section class="czw-closing">'
			. '<p class="czw-closing__big">' . esc_html__( 'Unlimited', 'cliezoo' ) . '</p>'
			. '<p class="czw-closing__text">' . esc_html__( 'clients, projects, records and people. No per-seat fees, and your data stays on your site.', 'cliezoo' ) . '</p>'
			. self::actions( $pro )
			. '<p class="czw-closing__links">'
			. self::external( PluginLinks::DOCS_URL, esc_html__( 'Documentation', 'cliezoo' ) )
			. '<span aria-hidden="true">·</span>'
			. '<a href="' . esc_url( admin_url( 'admin.php?page=' . AdminPage::STATUS_SLUG ) ) . '">' . esc_html__( 'Status', 'cliezoo' ) . '</a>'
			. '</p></section>';
	}

	/**
	 * A section header: eyebrow, title and text.
	 *
	 * @param string $eyebrow Eyebrow.
	 * @param string $title   Title.
	 * @param string $text    Text.
	 * @param bool   $pro     Whether the eyebrow carries the crown.
	 * @param string $action  Button markup under the text.
	 * @return string
	 */
	private static function header( string $eyebrow, string $title, string $text, bool $pro = false, string $action = '' ): string {
		return '<header class="czw-head">'
			. '<p class="czw-eyebrow">' . ( $pro ? self::icon( 'crown', 'czw-crown' ) : '' ) . esc_html( $eyebrow ) . '</p>'
			. '<h2>' . esc_html( $title ) . '</h2>'
			. '<div class="czw-head__side"><p class="czw-head__text">' . esc_html( $text ) . '</p>' . $action . '</div>'
			. '</header>';
	}

	/**
	 * Free vs Pro: a split pill to the comparison on the pricing page.
	 *
	 * @return string
	 */
	private static function compare_button(): string {
		$label = '<span class="czw-compare__free">' . esc_html__( 'Free', 'cliezoo' ) . '</span>'
			. '<span class="czw-compare__vs" aria-hidden="true">' . esc_html_x( 'vs', 'Free vs Pro', 'cliezoo' ) . '</span>'
			. '<span class="czw-compare__pro">' . self::icon( 'crown', 'czw-crown' ) . esc_html__( 'Pro', 'cliezoo' ) . '</span>'
			. '<span class="czw-compare__label">' . esc_html__( 'Compare Free and Pro', 'cliezoo' ) . self::icon( 'arrow' ) . '</span>';
		return self::external( ProState::PRICING_URL . '#compare', $label, 'czw-compare' );
	}

	/**
	 * A bento card.
	 *
	 * @param string    $size    lg (half) or sm (a third).
	 * @param string    $surface plain, dark, ocean, ai or night.
	 * @param string    $title   Title.
	 * @param string    $text    Text.
	 * @param string    $mock    Product moment markup (large cards).
	 * @param string    $icon    Icon name (small cards).
	 * @param bool|null $pro     Null for a card of Cliezoo's; else whether Pro is installed.
	 * @return string
	 */
	private static function card( string $size, string $surface, string $title, string $text, string $mock = '', string $icon = '', ?bool $pro = null ): string {
		$badge = '';
		if ( null !== $pro ) {
			$badge = '<span class="czw-badge">' . self::icon( $pro ? 'check' : 'crown' ) . ( $pro ? esc_html__( 'Included', 'cliezoo' ) : esc_html__( 'Pro', 'cliezoo' ) ) . '</span>';
		}
		return '<article class="czw-card czw-card--' . esc_attr( $size ) . ' czw-surface--' . esc_attr( $surface ) . '">'
			. '<div class="czw-card__body">'
			. ( '' !== $icon ? '<span class="czw-card__icon">' . self::icon( $icon ) . '</span>' : '' )
			. $badge
			. '<h3>' . esc_html( $title ) . '</h3>'
			. '<p>' . esc_html( $text ) . '</p>'
			. '</div>'
			. ( '' !== $mock ? '<div class="czw-card__mock">' . $mock . '</div>' : '' )
			. '</article>';
	}

	/**
	 * Product moment: the client list (demo data).
	 *
	 * @return string
	 */
	private static function mock_clients(): string {
		$rows = array(
			array( 'Northwind Studio', __( 'Brand refresh · 4 tasks this week', 'cliezoo' ), __( 'Active', 'cliezoo' ), true ),
			array( 'Bluedot Labs', __( 'Website proposal sent', 'cliezoo' ), __( 'Awaiting signature', 'cliezoo' ), false ),
			array( 'Harbor & Co', __( 'Retainer invoice', 'cliezoo' ), __( 'Paid', 'cliezoo' ), false ),
		);
		$html = '';
		foreach ( $rows as $row ) {
			$html .= '<div class="czw-mock__row"><span class="czw-avatar">' . esc_html( $row[0][0] ) . '</span>'
				. '<span class="czw-mock__who"><b>' . esc_html( $row[0] ) . '</b><span>' . esc_html( $row[1] ) . '</span></span>'
				. '<span class="czw-pill' . ( $row[3] ? ' czw-pill--accent' : '' ) . '">' . esc_html( $row[2] ) . '</span></div>';
		}
		return '<div class="czw-mock" role="img" aria-label="' . esc_attr__( 'The Cliezoo client list with three clients.', 'cliezoo' ) . '">'
			. '<div class="czw-mock__bar">' . self::icon( 'users' ) . esc_html__( 'Clients', 'cliezoo' ) . '<span class="czw-pill czw-pill--accent">' . esc_html__( '3 active', 'cliezoo' ) . '</span></div>'
			. $html . '</div>';
	}

	/**
	 * Product moment: a message in the client portal.
	 *
	 * @return string
	 */
	private static function mock_portal(): string {
		return '<div class="czw-mock" role="img" aria-label="' . esc_attr__( 'The client portal: a client asks for the final files and the team answers.', 'cliezoo' ) . '">'
			. '<div class="czw-mock__bar czw-mock__bar--accent">' . self::icon( 'chat' ) . esc_html__( 'Northwind Studio · Client portal', 'cliezoo' ) . '</div>'
			. '<div class="czw-chat">'
			. '<p class="czw-bubble czw-bubble--me">' . esc_html__( 'Can we see the final logo files?', 'cliezoo' ) . '</p>'
			. '<p class="czw-bubble">' . esc_html__( 'They are in your portal now. Approve them whenever you are happy.', 'cliezoo' ) . '</p>'
			. '<p class="czw-chat__meta">' . esc_html__( 'Maya · your project manager', 'cliezoo' ) . '</p>'
			. '</div></div>';
	}

	/**
	 * Product moment: a reminder the assistant prepared, waiting for approval.
	 *
	 * @return string
	 */
	private static function mock_approval(): string {
		return '<div class="czw-mock czw-mock--pad" role="img" aria-label="' . esc_attr__( 'A payment reminder prepared by the AI assistant and waiting for approval.', 'cliezoo' ) . '">'
			. '<p class="czw-mock__ai">' . self::icon( 'sparkles' ) . esc_html__( 'Prepared by the assistant', 'cliezoo' ) . '</p>'
			. '<p class="czw-mock__title">' . esc_html__( 'Send a payment reminder', 'cliezoo' ) . '</p>'
			. '<p class="czw-mock__muted">' . esc_html__( 'Invoice INV-0042 · Bluedot Labs · 14 days overdue', 'cliezoo' ) . '</p>'
			. '<p class="czw-mock__buttons"><span class="czw-mini czw-mini--accent">' . esc_html__( 'Approve', 'cliezoo' ) . '</span><span class="czw-mini">' . esc_html__( 'Edit first', 'cliezoo' ) . '</span></p>'
			. '</div>';
	}

	/**
	 * Product moment: an automation and its steps.
	 *
	 * @return string
	 */
	private static function mock_automation(): string {
		$steps = array(
			__( 'Create the project', 'cliezoo' ),
			__( 'Invoice the deposit', 'cliezoo' ),
			__( 'Invite to the portal', 'cliezoo' ),
			__( 'Book the kickoff', 'cliezoo' ),
		);
		$html  = '';
		foreach ( $steps as $step ) {
			$html .= '<span class="czw-tag"><span>' . esc_html_x( 'Then', 'An automation step', 'cliezoo' ) . '</span><b>' . esc_html( $step ) . '</b></span>';
		}
		return '<div class="czw-mock czw-mock--pad" role="img" aria-label="' . esc_attr__( 'An automation: when a proposal is signed, four steps follow on their own.', 'cliezoo' ) . '">'
			. '<p class="czw-mock__muted">' . esc_html__( 'When a proposal is signed', 'cliezoo' ) . '</p>'
			. '<div class="czw-tags">' . $html . '</div>'
			. '<p class="czw-draft">' . self::icon( 'zap' ) . esc_html__( 'Runs on its own, every time', 'cliezoo' ) . '</p>'
			. '</div>';
	}

	/**
	 * A link that opens our site in a new tab, with screen reader text.
	 *
	 * @param string $url   Address.
	 * @param string $label Escaped label markup.
	 * @param string $css   CSS class.
	 * @return string
	 */
	private static function external( string $url, string $label, string $css = '' ): string {
		return sprintf(
			'<a href="%1$s"%2$s target="_blank" rel="noopener noreferrer">%3$s<span class="screen-reader-text"> %4$s</span></a>',
			esc_url( $url ),
			'' === $css ? '' : ' class="' . esc_attr( $css ) . '"',
			$label,
			esc_html__( '(opens in a new tab)', 'cliezoo' )
		);
	}

	/**
	 * An inline icon.
	 *
	 * @param string $name  Icon name.
	 * @param string $css  Extra CSS class.
	 * @return string
	 */
	private static function icon( string $name, string $css = '' ): string {
		return '<svg class="czw-icon' . ( '' !== $css ? ' ' . esc_attr( $css ) : '' ) . '" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . ( self::ICONS[ $name ] ?? '' ) . '</svg>';
	}
}
