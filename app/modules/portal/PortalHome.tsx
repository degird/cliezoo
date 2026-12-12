/**
 * What a client sees when they sign in.
 *
 * Their notice and welcome, what is waiting for them, their projects, what
 * is new, and the people on both sides. The numbers come from GET
 * /portal/home, which counts through the same lists their screens use, so
 * a tile never promises more than the page behind it shows. Modules add
 * their own tiles on the server and their own cards through the
 * `portal.cards` slot.
 */
import { Suspense, lazy } from 'react';
import { __, _x, sprintf } from '@wordpress/i18n';
import { api, getBoot, useQuery, useUser } from '@cliezoo/data';
import { Alert, ErrorState, Skeleton } from '@cliezoo/ui';
import { Slot, useSlotHasFills } from '../../packages/app/slot';
import { Page, PageHeader } from '../../shell/Page';
import { PoweredBy } from '../../shell/PoweredBy';
import { Todos } from './Todos';
import {
	CoverBanner,
	Counters,
	PeoplePanel,
	ProjectCards,
	RecentList,
	allMeasuredAndEmpty,
	type HomeCounter,
	type HomeItem,
	type HomePerson,
	type HomeProject,
} from './HomeParts';

const Colleagues = lazy( () =>
	import( /* webpackChunkName: "portal" */ './Colleagues' ).then(
		( mod ) => ( { default: mod.Colleagues } )
	)
);

interface Home {
	client: { uid: string; name: string } | null;
	cover: string;
	counters: HomeCounter[];
	recent: HomeItem[];
	projects: HomeProject[];
	contacts: HomePerson[];
	team: HomePerson[];
}

function greeting(): string {
	const hour = new Date().getHours();
	if ( hour < 12 ) {
		return __( 'Good morning', 'cliezoo' );
	}
	return hour < 18
		? __( 'Good afternoon', 'cliezoo' )
		: __( 'Good evening', 'cliezoo' );
}

export default function PortalHome() {
	const user = useUser();
	const portal = getBoot().portal;
	const first = user?.name.split( ' ' )[ 0 ] ?? '';
	const hasCards = useSlotHasFills( 'portal.cards' );
	const home = useQuery( {
		queryKey: [ 'portal', 'home' ],
		staleTime: 60_000,
		queryFn: async () => ( await api.get< Home >( '/portal/home' ) ).data,
	} );
	const data = home.data;
	// "Nothing needs you right now" is a claim about what is there. It is
	// only honest once the page has been told what is there.
	const nothing =
		!! data &&
		! home.isError &&
		! hasCards &&
		! portal?.welcome &&
		! portal?.notice &&
		! data.projects.length &&
		! data.recent.length &&
		// A counter the server could not measure comes back as null, and
		// "nothing needs you" is not something to say over a tile that
		// admits it does not know.
		allMeasuredAndEmpty( data.counters );

	return (
		<>
			<PageHeader
				title={
					first
						? sprintf(
								/* translators: 1: greeting, 2: first name. */
								_x(
									'%1$s, %2$s',
									'a greeting and a first name',
									'cliezoo'
								),
								greeting(),
								first
							)
						: greeting()
				}
				meta={ data?.client?.name ?? getBoot().workspace.name }
			/>
			<Page>
				<div className="space-y-4">
					{ !! data?.cover && <CoverBanner url={ data.cover } /> }

					{ portal?.notice && (
						<Alert tone="info" title={ portal.notice.title }>
							{ portal.notice.body }
						</Alert>
					) }

					{ !! portal?.welcome && (
						<section className="rounded-lg border border-line bg-raised p-5">
							<p className="whitespace-pre-line text-sm text-fg">
								{ portal.welcome }
							</p>
						</section>
					) }

					{ home.isPending && <Skeleton className="h-24" /> }
					{ home.isError && (
						<ErrorState
							error={ home.error }
							title={ __(
								'Your home page could not be loaded.',
								'cliezoo'
							) }
							onRetry={ () => home.refetch() }
						/>
					) }
					{ !! data && <Counters counters={ data.counters } /> }
					<Todos />
					{ !! data && <ProjectCards projects={ data.projects } /> }

					<Suspense fallback={ <Skeleton className="h-32" /> }>
						<div
							className={
								'list' === portal?.layout
									? 'space-y-3'
									: 'grid gap-4 md:grid-cols-2 xl:grid-cols-3'
							}
						>
							<Slot name="portal.cards" badge={ false } />
						</div>
					</Suspense>

					{ !! data && (
						<div className="grid gap-4 lg:grid-cols-3">
							<div className="lg:col-span-2">
								<RecentList items={ data.recent } />
							</div>
							<div className="space-y-4">
								<PeoplePanel
									id="portal-team"
									title={ __( 'Your team', 'cliezoo' ) }
									people={ data.team }
								/>
								{ portal?.contacts && (
									<Suspense fallback={ null }>
										<Colleagues initial={ data.contacts } />
									</Suspense>
								) }
							</div>
						</div>
					) }

					{ nothing && (
						<section className="rounded-lg border border-line bg-raised p-8 text-center">
							<h2 className="text-base font-semibold text-fg">
								{ __(
									'Nothing needs you right now',
									'cliezoo'
								) }
							</h2>
							<p className="mt-1.5 text-sm text-muted">
								{ __(
									'Messages, files and anything waiting for your approval will appear here.',
									'cliezoo'
								) }
							</p>
						</section>
					) }
				</div>
				<PoweredBy className="mt-8" />
			</Page>
		</>
	);
}
