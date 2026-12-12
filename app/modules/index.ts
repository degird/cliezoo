/**
 * Every Free feature module's registrations, in one place.
 *
 * A module registers its routes, navigation, tabs and commands here rather
 * than the shell knowing about it, which is the same door Cliezoo Pro and
 * third-party add-ons come through.
 */
import { registerBoards } from './boards';
import { registerClients } from './clients';
import { registerContacts } from './contacts';
import { registerDashboard } from './dashboard';
import { registerDocs } from './docs';
import { registerEmbeds } from './embeds';
import { registerEmails } from './emails';
import { registerConversations } from './conversations';
import { registerFiles } from './files';
import { registerCatalogue } from './catalogue';
import { registerInvoices } from './invoices';
import { registerLeads } from './leads';
import { registerDeals } from './deals';
import { registerDocuments } from './documents';
import { registerForms } from './forms';
import { registerCalendar } from './calendar';
import { registerReports } from './reports';
import { registerTime } from './time';
import { registerMilestones } from './milestones';
import { registerPortal } from './portal';
import { registerProjects } from './projects';

export function registerModules(): void {
	registerLeads();
	registerDeals();
	registerDocuments();
	registerForms();
	registerCalendar();
	registerClients();
	registerContacts();
	registerPortal();
	registerProjects();
	registerFiles();
	registerBoards();
	registerCatalogue();
	registerInvoices();
	registerTime();
	registerReports();
	registerMilestones();
	registerConversations();
	registerDocs();
	registerEmbeds();
	registerEmails();
	registerDashboard();
}
