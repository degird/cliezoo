/**
 * The editor's "Client view": the home page laid out as this client will
 * see it, from the settings on screen — saved or not — so a change can be
 * looked at before anybody else does.
 *
 * The numbers are left as dashes: they are this client's, counted as them,
 * and "Preview as" on one of their contacts shows those.
 */
import { __ } from '@wordpress/i18n';
import { Alert } from '@cliezoo/ui';
import { todayHere, useModule } from '@cliezoo/data';
import { useSlotHasFills } from '../../packages/app/slot';
import {
	CoverBanner,
	Counters,
	PeoplePanel,
	type HomeCounter,
} from './HomeParts';

interface PreviewSettings {
	client: { name: string };
	modules: Record< string, boolean >;
	notice_edit: { title: string; body: string; from: string; until: string };
	welcome: string;
	layout: 'cards' | 'list';
	cover: string;
	branding: { show_contacts: boolean };
	team: Array< { uid: string; name: string; title: string } >;
}

/**
 * Whether a notice shows today, between its days.
 *
 * @param notice The notice as written.
 * @param today  YYYY-MM-DD.
 */
export function noticeShows(
	notice: PreviewSettings[ 'notice_edit' ],
	today: string
): boolean {
	if ( ! ( notice.title + notice.body ).trim() ) {
		return false;
	}
	return (
		( ! notice.from || notice.from <= today ) &&
		( ! notice.until || notice.until >= today )
	);
}

const COUNTERS = (): Array< HomeCounter & { module: string } > => [
	{
		key: 'requests',
		module: 'requests',
		label: __( 'Open requests', 'cliezoo' ),
		count: null,
		path: '',
	},
	{
		key: 'tasks',
		module: 'tasks',
		label: __( 'Tasks waiting on you', 'cliezoo' ),
		count: null,
		path: '',
	},
	{
		key: 'approvals',
		module: 'files',
		label: __( 'Files to review', 'cliezoo' ),
		count: null,
		path: '',
	},
	{
		key: 'files',
		module: 'files',
		label: __( 'New files this week', 'cliezoo' ),
		count: null,
		path: '',
	},
];

export function PortalPreview( { settings }: { settings: PreviewSettings } ) {
	// The workspace's day, as the server reads the notice's dates; the
	// UTC day showed a notice the portal did not, near midnight (D-0255).
	const today = todayHere();
	const notice = settings.notice_edit;
	// As the portal home counts them (PortalHome::counters): requests only
	// where they are kept, files to review only where files are approved —
	// both Cliezoo Pro's.
	const requests = useModule( 'requests' );
	const reviews = useSlotHasFills( 'file.review' );
	const counters = COUNTERS().filter(
		( one ) =>
			( 'requests' !== one.key || requests ) &&
			( 'approvals' !== one.key || reviews ) &&
			( settings.modules[ one.module ] ?? true )
	);
	return (
		<div
			className="space-y-4 rounded-lg border border-dashed border-line p-4"
			aria-label={ __( 'The portal as this client sees it', 'cliezoo' ) }
		>
			<p className="text-xs text-subtle">
				{ __(
					'As they will see it once saved. Numbers are theirs, so they show as dashes here.',
					'cliezoo'
				) }
			</p>
			<CoverBanner url={ settings.cover } />
			{ noticeShows( notice, today ) && (
				<Alert tone="info" title={ notice.title }>
					{ notice.body }
				</Alert>
			) }
			{ ! noticeShows( notice, today ) &&
				!! ( notice.title + notice.body ).trim() && (
					<p className="text-xs text-muted">
						{ __( 'The notice is not showing today.', 'cliezoo' ) }
					</p>
				) }
			{ !! settings.welcome && (
				<section className="rounded-lg border border-line bg-raised p-5">
					<p className="whitespace-pre-line text-sm text-fg">
						{ settings.welcome }
					</p>
				</section>
			) }
			<Counters counters={ counters } preview />
			<div className="grid gap-4 md:grid-cols-2">
				<PeoplePanel
					id="preview-team"
					title={ __( 'Your team', 'cliezoo' ) }
					people={ settings.team }
				/>
				{ settings.branding.show_contacts && (
					<section className="rounded-lg border border-line bg-raised p-4 text-sm text-muted">
						{ __(
							'Their colleagues with a way in are listed here.',
							'cliezoo'
						) }
					</section>
				) }
			</div>
		</div>
	);
}
