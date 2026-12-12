<?php
/**
 * The list of Free modules.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Instantiates every Free module in dependency-friendly order.
 */
final class Modules {

	/**
	 * Free modules.
	 *
	 * @return Module[]
	 */
	public static function free(): array {
		return array(
			new \Cliezoo\Platform\CoreModule(),
			new \Cliezoo\Platform\Permissions\PermissionsModule(),
			new \Cliezoo\Platform\Activity\ActivityModule(),
			new \Cliezoo\Platform\Records\RecordsModule(),
			new \Cliezoo\Platform\Taxonomies\TaxonomiesModule(),
			new \Cliezoo\Platform\CustomFields\CustomFieldsModule(),
			new \Cliezoo\Platform\Search\SearchModule(),
			new \Cliezoo\Platform\Clients\ClientsModule(),
			new \Cliezoo\Platform\Contacts\ContactsModule(),
			new \Cliezoo\Platform\Portal\PortalModule(),
			new \Cliezoo\Platform\Projects\ProjectsModule(),
			new \Cliezoo\Platform\Files\FilesModule(),
			new \Cliezoo\Platform\Boards\BoardsModule(),
			new \Cliezoo\Platform\Milestones\MilestonesModule(),
			new \Cliezoo\Platform\Conversations\ConversationsModule(),
			new \Cliezoo\Platform\Docs\DocsModule(),
			new \Cliezoo\Platform\Embeds\EmbedsModule(),
			new \Cliezoo\Platform\Library\LibraryModule(),
			new \Cliezoo\Platform\Dashboard\DashboardModule(),
			new \Cliezoo\Platform\Leads\LeadsModule(),
			new \Cliezoo\Platform\Deals\DealsModule(),
			new \Cliezoo\Platform\Documents\DocumentsModule(),
			new \Cliezoo\Platform\Forms\FormsModule(),
			new \Cliezoo\Platform\Calendar\CalendarModule(),
			new \Cliezoo\Platform\Data\DataModule(),
			new \Cliezoo\Platform\Catalogue\CatalogueModule(),
			new \Cliezoo\Platform\Invoices\InvoicesModule(),
			new \Cliezoo\Platform\Invoices\PaymentsModule(),
			new \Cliezoo\Platform\Gateways\GatewaysModule(),
			new \Cliezoo\Platform\Time\TimeModule(),
			new \Cliezoo\Platform\Reports\ReportsModule(),
			new \Cliezoo\Infrastructure\Mail\MailModule(),
			new \Cliezoo\Platform\Emails\EmailsModule(),
			new \Cliezoo\Platform\Notifications\NotificationsModule(),
			new \Cliezoo\Platform\Reminders\RemindersModule(),
			new \Cliezoo\Infrastructure\Storage\StorageModule(),
			new \Cliezoo\Infrastructure\Pdf\PdfModule(),
			new \Cliezoo\Platform\Auth\AuthModule(),
			new \Cliezoo\Platform\Privacy\PrivacyModule(),
			new \Cliezoo\Platform\Health\HealthModule(),
			new \Cliezoo\Platform\Setup\SetupModule(),
			new \Cliezoo\Platform\Ai\AiModule(),
			new \Cliezoo\Platform\Mcp\McpModule(),
			// Last: its blocks offer what the modules above them have.
			new \Cliezoo\Platform\Website\WebsiteModule(),
		);
	}
}
