/**
 * Core Settings sections, registered when Settings first opens (keeps the
 * start-up bundle small). Pro and add-ons register theirs at start-up.
 */
import { __ } from '@wordpress/i18n';
import {
	BellRing,
	Blocks,
	Bot,
	Boxes,
	Code2,
	DatabaseBackup,
	FileCode2,
	FileSignature,
	FileText,
	FolderTree,
	Hash,
	Mail,
	MailOpen,
	MailCheck,
	Plug,
	Workflow,
	ListOrdered,
	Building2,
	Globe,
	KeyRound,
	Palette,
	ScrollText,
	Server,
	ShieldCheck,
	Sparkles,
	Stethoscope,
	Receipt,
	CreditCard,
	Timer,
	Stamp,
	Target,
	Users,
} from 'lucide-react';
import type { Boot } from '@cliezoo/data';
import { registerSettingsSection, registry } from '../../packages/app/registry';

let done = false;

export function registerCoreSettings(): void {
	if ( done ) {
		return;
	}
	done = true;
	const admin = ( boot: Boot ) => !! boot.user?.admin;
	// Pro's badge for the slot (Pro not active), or an add-on's own screen
	// filling it (it is).
	const proHas = ( boot: Boot, slot: string ) =>
		( !! boot.pro?.badges &&
			boot.pro.manifest.some( ( item ) => item.slot === slot ) ) ||
		!! registry.slots.get( slot )?.length;
	const toggle = ( name: string ) => ( boot: Boot ) =>
		!! boot.user &&
		( boot.user.admin || !! boot.user.permissions.toggles[ name ] );
	registerSettingsSection( [
		{
			id: 'general',
			label: __( 'General', 'cliezoo' ),
			description: __( 'Workspace name and contact details', 'cliezoo' ),
			group: 'workspace',
			icon: Building2,
			order: 1,
			visible: toggle( 'settings_general' ),
			component: () =>
				import(
					/* webpackChunkName: "settings" */ './sections/General'
				),
		},
		{
			id: 'localization',
			label: __( 'Localization', 'cliezoo' ),
			description: __(
				'Time zone, currency, number and date formats',
				'cliezoo'
			),
			group: 'workspace',
			icon: Globe,
			order: 2,
			visible: toggle( 'settings_general' ),
			component: () =>
				import(
					/* webpackChunkName: "settings" */ './sections/Localization'
				),
		},
		{
			id: 'branding',
			label: __( 'Branding', 'cliezoo' ),
			description: __( 'Logo, colours and the sign-in page', 'cliezoo' ),
			group: 'workspace',
			icon: Palette,
			order: 3,
			visible: toggle( 'settings_general' ),
			component: () =>
				import(
					/* webpackChunkName: "settings" */ './sections/Branding'
				),
		},
		{
			id: 'modules',
			label: __( 'Modules', 'cliezoo' ),
			description: __( 'Turn parts of the app on or off', 'cliezoo' ),
			group: 'workspace',
			icon: Blocks,
			order: 4,
			visible: toggle( 'settings_general' ),
			component: () =>
				import(
					/* webpackChunkName: "settings" */ './sections/Modules'
				),
		},
		{
			id: 'email',
			label: __( 'Email', 'cliezoo' ),
			description: __( 'Sender name and from-address', 'cliezoo' ),
			group: 'workspace',
			icon: Mail,
			order: 5,
			visible: toggle( 'email_templates' ),
			component: () =>
				import( /* webpackChunkName: "settings" */ './sections/Email' ),
		},
		{
			id: 'numbering',
			label: __( 'Numbering', 'cliezoo' ),
			description: __(
				'How client, project and other record numbers look',
				'cliezoo'
			),
			group: 'workspace',
			icon: Hash,
			order: 6,
			visible: toggle( 'settings_general' ),
			component: () =>
				import(
					/* webpackChunkName: "settings" */ './sections/Numbering'
				),
		},
		{
			id: 'work',
			label: __( 'Work', 'cliezoo' ),
			description: __(
				'The folders new clients and projects start with',
				'cliezoo'
			),
			group: 'work',
			icon: FolderTree,
			order: 0,
			visible: ( boot ) =>
				admin( boot ) && boot.modules.includes( 'files' ),
			component: () =>
				import( /* webpackChunkName: "settings" */ './sections/Work' ),
		},
		{
			id: 'sales',
			label: __( 'Sales', 'cliezoo' ),
			description: __(
				'How a lead is judged, and when a deal has gone quiet',
				'cliezoo'
			),
			group: 'work',
			icon: Target,
			order: 1,
			// Both halves are about selling, so the screen is offered when
			// either part of it is switched on and says so about the other.
			visible: ( boot ) =>
				boot.modules.includes( 'leads' ) ||
				boot.modules.includes( 'deals' ),
			component: () =>
				import( /* webpackChunkName: "settings" */ './sections/Sales' ),
		},
		{
			id: 'forms',
			label: __( 'Forms', 'cliezoo' ),
			description: __(
				'What happens to an answer, and keeping robots out',
				'cliezoo'
			),
			group: 'work',
			icon: FileText,
			order: 3,
			visible: ( boot ) => boot.modules.includes( 'forms' ),
			component: () =>
				import( /* webpackChunkName: "settings" */ './sections/Forms' ),
		},
		{
			id: 'documents',
			label: __( 'Documents', 'cliezoo' ),
			description: __(
				'What a new quote, proposal or contract starts as',
				'cliezoo'
			),
			group: 'work',
			icon: FileSignature,
			order: 2,
			visible: ( boot ) =>
				toggle( 'create_quotes' )( boot ) &&
				boot.modules.includes( 'documents' ),
			component: () =>
				import(
					/* webpackChunkName: "settings" */ './sections/Documents'
				),
		},
		{
			id: 'invoicing',
			label: __( 'Invoicing', 'cliezoo' ),
			description: __(
				'How an invoice looks, and what a new one starts with',
				'cliezoo'
			),
			group: 'work',
			icon: Receipt,
			order: 2,
			visible: toggle( 'create_invoices' ),
			component: () =>
				import(
					/* webpackChunkName: "settings" */ './sections/Invoicing'
				),
		},
		{
			id: 'email-templates',
			label: __( 'Email templates', 'cliezoo' ),
			description: __(
				'Every email the workspace sends, beside what it will look like',
				'cliezoo'
			),
			group: 'work',
			icon: MailOpen,
			order: 5,
			visible: toggle( 'email_templates' ),
			component: () =>
				import(
					/* webpackChunkName: "settings" */ './sections/EmailTemplates'
				),
		},
		{
			id: 'email-log',
			label: __( 'Email log', 'cliezoo' ),
			description: __(
				'What left the building, and what went wrong where it did not',
				'cliezoo'
			),
			group: 'work',
			icon: MailCheck,
			order: 6,
			visible: ( boot ) => admin( boot ),
			component: () =>
				import(
					/* webpackChunkName: "settings" */ './sections/EmailLog'
				),
		},
		{
			id: 'time',
			label: __( 'Time', 'cliezoo' ),
			description: __(
				'What an hour is worth when nothing nearer has said',
				'cliezoo'
			),
			group: 'work',
			icon: Timer,
			order: 4,
			visible: ( boot ) =>
				admin( boot ) && boot.modules.includes( 'time' ),
			component: () =>
				import( /* webpackChunkName: "settings" */ './sections/Time' ),
		},
		{
			id: 'payments',
			label: __( 'Payments', 'cliezoo' ),
			description: __(
				'How you get paid: processors, and the ways that need none',
				'cliezoo'
			),
			group: 'work',
			icon: CreditCard,
			order: 3,
			visible: toggle( 'settings_payments' ),
			component: () =>
				import(
					/* webpackChunkName: "settings" */ './sections/Payments'
				),
		},
		{
			id: 'templates',
			label: __( 'Templates', 'cliezoo' ),
			description: __(
				'Every template in the workspace, and where each one lives',
				'cliezoo'
			),
			group: 'work',
			icon: Stamp,
			order: 1,
			visible: toggle( 'templates_manage' ),
			component: () =>
				import(
					/* webpackChunkName: "settings" */ './sections/Templates'
				),
		},
		{
			id: 'your-data',
			label: __( 'Your data', 'cliezoo' ),
			description: __(
				'Take all of it with you, or empty the workspace',
				'cliezoo'
			),
			group: 'workspace',
			icon: DatabaseBackup,
			order: 8,
			visible: ( boot ) =>
				admin( boot ) || toggle( 'data_export' )( boot ),
			component: () =>
				import(
					/* webpackChunkName: "settings" */ './sections/DataTools'
				),
		},
		{
			id: 'data-model',
			label: __( 'Data model', 'cliezoo' ),
			description: __( 'Custom fields on your records', 'cliezoo' ),
			group: 'work',
			icon: Boxes,
			order: 1,
			visible: toggle( 'settings_custom_fields' ),
			component: () =>
				import(
					/* webpackChunkName: "settings" */ './sections/CustomFields'
				),
		},
		{
			id: 'lists',
			label: __( 'Editable lists', 'cliezoo' ),
			description: __(
				'Statuses, stages, priorities and other choices',
				'cliezoo'
			),
			group: 'work',
			icon: ListOrdered,
			order: 2,
			visible: toggle( 'settings_custom_fields' ),
			component: () =>
				import( /* webpackChunkName: "settings" */ './sections/Lists' ),
		},
		{
			id: 'reminders',
			label: __( 'Reminders', 'cliezoo' ),
			description: __(
				'Schedules that chase dates on your records',
				'cliezoo'
			),
			group: 'work',
			icon: BellRing,
			order: 3,
			visible: toggle( 'settings_general' ),
			component: () =>
				import(
					/* webpackChunkName: "settings" */ './sections/RemindersRules'
				),
		},
		{
			id: 'agents',
			label: __( 'External AI agents', 'cliezoo' ),
			description: __(
				'What something else may see, change and send on your behalf',
				'cliezoo'
			),
			group: 'connect',
			icon: Bot,
			order: 2,
			visible: ( boot ) =>
				admin( boot ) && boot.modules.includes( 'mcp' ),
			component: () =>
				import(
					/* webpackChunkName: "settings" */ './sections/Agents'
				),
		},
		{
			id: 'ai',
			label: __( 'AI', 'cliezoo' ),
			description: __(
				'Providers, what AI may be used for, and what it has cost',
				'cliezoo'
			),
			group: 'connect',
			icon: Sparkles,
			order: 1,
			visible: ( boot ) =>
				!! boot.user &&
				( boot.user.admin ||
					!! boot.user.permissions.toggles.ai_manage ) &&
				boot.modules.includes( 'ai' ),
			component: () =>
				import( /* webpackChunkName: "settings" */ './sections/Ai' ),
		},
		{
			id: 'team',
			label: __( 'Team', 'cliezoo' ),
			description: __( 'Members, invitations and roles', 'cliezoo' ),
			group: 'people',
			icon: Users,
			order: 1,
			visible: toggle( 'settings_members' ),
			component: () =>
				import( /* webpackChunkName: "settings" */ './sections/Team' ),
		},
		{
			id: 'security',
			label: __( 'Security', 'cliezoo' ),
			description: __(
				'Passwords, two-step verification and sign-in',
				'cliezoo'
			),
			group: 'people',
			icon: ShieldCheck,
			order: 2,
			visible: admin,
			component: () =>
				import(
					/* webpackChunkName: "settings" */ './sections/Security'
				),
		},
		{
			id: 'access',
			label: __( 'Access', 'cliezoo' ),
			description: __(
				'What each person can open, and taking it back',
				'cliezoo'
			),
			group: 'people',
			icon: KeyRound,
			order: 4,
			visible: toggle( 'settings_members' ),
			component: () =>
				import(
					/* webpackChunkName: "settings" */ './sections/AccessInventory'
				),
		},
		{
			id: 'audit-log',
			label: __( 'Audit log', 'cliezoo' ),
			description: __(
				'Sign-ins, permission changes and other security events',
				'cliezoo'
			),
			group: 'people',
			icon: ScrollText,
			order: 3,
			visible: toggle( 'audit_view' ),
			component: () =>
				import(
					/* webpackChunkName: "settings" */ './sections/AuditLog'
				),
		},
		{
			id: 'health',
			label: __( 'Setup health', 'cliezoo' ),
			description: __(
				'Whether jobs, email and the app address are working',
				'cliezoo'
			),
			group: 'advanced',
			icon: Stethoscope,
			order: 2,
			visible: admin,
			component: () =>
				import(
					/* webpackChunkName: "settings" */ './sections/HealthSection'
				),
		},
		{
			id: 'advanced',
			label: __( 'Site and data', 'cliezoo' ),
			description: __( 'App addresses, Safe mode and data', 'cliezoo' ),
			group: 'advanced',
			icon: Server,
			order: 1,
			visible: admin,
			component: () =>
				import(
					/* webpackChunkName: "settings" */ './sections/Advanced'
				),
		},
		{
			id: 'integrations',
			label: __( 'Integrations', 'cliezoo' ),
			description: __(
				'Other services Cliezoo can work with',
				'cliezoo'
			),
			group: 'connect',
			icon: Plug,
			order: 1,
			// Nothing to set in Free: shown only to show what Pro adds.
			visible: ( boot ) =>
				admin( boot ) && proHas( boot, 'settings.integrations' ),
			component: () =>
				import(
					/* webpackChunkName: "settings" */ './sections/ProOnly'
				),
		},
		{
			id: 'developers',
			label: __( 'Developers', 'cliezoo' ),
			description: __(
				'API keys, webhooks and the MCP server',
				'cliezoo'
			),
			group: 'connect',
			icon: Code2,
			order: 2,
			// Nothing to set in Free: shown only to show what Pro adds.
			visible: ( boot ) =>
				admin( boot ) && proHas( boot, 'settings.developers' ),
			component: () =>
				import(
					/* webpackChunkName: "settings" */ './sections/ProOnly'
				),
		},
		{
			id: 'api',
			label: __( 'API', 'cliezoo' ),
			description: __(
				'REST API documentation, limits and changelog',
				'cliezoo'
			),
			group: 'connect',
			icon: FileCode2,
			order: 3,
			// The public API is Free; its docs are for whoever builds on it.
			visible: admin,
			component: () =>
				import(
					/* webpackChunkName: "settings" */ './sections/ApiDocs'
				),
		},
		{
			id: 'automation',
			label: __( 'Automation', 'cliezoo' ),
			description: __( 'Rules that do the routine work', 'cliezoo' ),
			group: 'work',
			icon: Workflow,
			order: 20,
			// Nothing to set in Free: shown only to show what Pro adds.
			visible: ( boot ) =>
				admin( boot ) && proHas( boot, 'settings.automation' ),
			component: () =>
				import(
					/* webpackChunkName: "settings" */ './sections/ProOnly'
				),
		},
		// Notifications and Data had a section each that said Free has
		// nothing to set there. Free has both: the channel-by-event
		// matrix, digests and quiet hours are on the account screen, and
		// import, export and the privacy tools are in Advanced → Data.
		// What Pro adds is said where the thing itself is, not in a
		// settings entry that misdescribes the plugin somebody installed.
	] );
}
