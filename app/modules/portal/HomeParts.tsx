/**
 * The pieces of a client's home page, shared by the portal itself and the
 * editor's "Client view", so what the team previews is what the client gets.
 */
import { __, sprintf } from '@wordpress/i18n';
import { Link } from '@tanstack/react-router';
import { formatDate, formatRelative } from '@cliezoo/data';
import { Avatar, cx } from '@cliezoo/ui';
import { recordPath } from '../../packages/app/registry';

export interface HomeCounter {
	key: string;
	label: string;
	count: number | null;
	path: string;
}

export interface HomeProject {
	uid: string;
	name: string;
	status: string;
	progress: number;
	due_date: string | null;
}

export interface HomeItem {
	type: string;
	uid: string;
	label: string;
	created_at: string | null;
}

export interface HomePerson {
	uid: string;
	name: string;
	title: string;
	email?: string;
}

/**
 * Whether every counter was measured and every one of them is zero.
 *
 * A counter comes back as null when the client may not list what it
 * counts, which is not the same as none of them: the first is "we cannot
 * say", the second is "there are none".
 *
 * @param counters The counters.
 */
export function allMeasuredAndEmpty( counters: HomeCounter[] ): boolean {
	return counters.every( ( one ) => null !== one.count && ! one.count );
}

/**
 * The picture across the top.
 *
 * @param root0     Props.
 * @param root0.url The signed picture link.
 */
export function CoverBanner( { url }: { url: string } ) {
	if ( ! url ) {
		return null;
	}
	return (
		<img
			src={ url }
			alt=""
			className="h-40 w-full rounded-lg object-cover"
			loading="lazy"
		/>
	);
}

/**
 * What is waiting, one tile per counter, each opening what it counts.
 *
 * @param root0          Props.
 * @param root0.counters The counters.
 * @param root0.preview  In the editor: tiles show where numbers go.
 */
export function Counters( {
	counters,
	preview = false,
}: {
	counters: HomeCounter[];
	preview?: boolean;
} ) {
	if ( ! counters.length ) {
		return null;
	}
	return (
		<ul className="grid grid-cols-2 gap-3 md:grid-cols-3 xl:grid-cols-5">
			{ counters.map( ( one ) => {
				// A tile whose number could not be measured does not lead
				// anywhere: what it counts is a list this client may not
				// open, so the dash is the whole of what there is to say.
				const unmeasured = ! preview && null === one.count;
				const body = (
					<>
						<span className="block text-2xl font-semibold tabular-nums text-fg">
							{ preview || null === one.count ? '—' : one.count }
						</span>
						<span className="block text-sm text-muted">
							{ one.label }
						</span>
						{ unmeasured && (
							<span className="mt-1 block text-xs text-subtle">
								{ __( 'Not available to you', 'cliezoo' ) }
							</span>
						) }
					</>
				);
				return (
					<li key={ one.key }>
						{ preview || unmeasured ? (
							<div className="rounded-lg border border-line bg-raised p-4">
								{ body }
							</div>
						) : (
							<Link
								to={ one.path }
								className={ cx(
									'block rounded-lg border border-line bg-raised p-4 outline-none',
									'hover:border-accent focus-visible:ring-2 focus-visible:ring-accent'
								) }
							>
								{ body }
							</Link>
						) }
					</li>
				);
			} ) }
		</ul>
	);
}

/**
 * The client's projects, with how far along each one is.
 *
 * @param root0          Props.
 * @param root0.projects The projects.
 */
export function ProjectCards( { projects }: { projects: HomeProject[] } ) {
	if ( ! projects.length ) {
		return null;
	}
	return (
		<section aria-labelledby="portal-projects">
			<h2
				id="portal-projects"
				className="mb-2 text-sm font-semibold text-fg"
			>
				{ __( 'Your projects', 'cliezoo' ) }
			</h2>
			<ul className="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
				{ projects.map( ( project ) => (
					<li key={ project.uid }>
						<Link
							to={ `/projects/${ project.uid }` }
							className="block rounded-lg border border-line bg-raised p-4 hover:border-accent"
						>
							<span className="block truncate font-medium text-fg">
								{ project.name }
							</span>
							<span
								className="mt-2 block h-1.5 overflow-hidden rounded-full bg-sunken"
								role="progressbar"
								aria-valuemin={ 0 }
								aria-valuemax={ 100 }
								aria-valuenow={ project.progress }
								aria-label={ sprintf(
									/* translators: %s: a project name. */
									__( 'Progress on %s', 'cliezoo' ),
									project.name
								) }
							>
								<span
									className="block h-full bg-accent"
									style={ {
										width: `${ Math.max(
											0,
											Math.min( 100, project.progress )
										) }%`,
									} }
								/>
							</span>
							<span className="mt-1.5 block text-xs text-muted">
								{ [
									sprintf(
										/* translators: %d: how far along it is, as a percentage. */
										__( '%d%% done', 'cliezoo' ),
										project.progress
									),
									project.due_date
										? sprintf(
												/* translators: %s: a date. */
												__( 'due %s', 'cliezoo' ),
												formatDate( project.due_date )
											)
										: '',
								]
									.filter( Boolean )
									.join( ' · ' ) }
							</span>
						</Link>
					</li>
				) ) }
			</ul>
		</section>
	);
}

/**
 * The newest things shared with them.
 *
 * @param root0       Props.
 * @param root0.items The items.
 */
export function RecentList( { items }: { items: HomeItem[] } ) {
	if ( ! items.length ) {
		return null;
	}
	return (
		<section
			aria-labelledby="portal-recent"
			className="rounded-lg border border-line bg-raised p-4"
		>
			<h2
				id="portal-recent"
				className="mb-2 text-sm font-semibold text-fg"
			>
				{ __( 'New for you', 'cliezoo' ) }
			</h2>
			<ul className="divide-y divide-line">
				{ items.map( ( item ) => {
					const path =
						'files' === item.type
							? `/files?file=${ item.uid }`
							: recordPath( item.type, item.uid );
					return (
						<li
							key={ `${ item.type }:${ item.uid }` }
							className="flex items-center gap-3 py-2 text-sm"
						>
							{ path ? (
								<Link
									to={ path.split( '?' )[ 0 ] }
									search={
										Object.fromEntries(
											new URLSearchParams(
												path.split( '?' )[ 1 ] ?? ''
											)
										) as never
									}
									className="min-w-0 flex-1 truncate text-fg hover:underline"
								>
									{ item.label }
								</Link>
							) : (
								<span className="min-w-0 flex-1 truncate text-fg">
									{ item.label }
								</span>
							) }
							{ !! item.created_at && (
								<span className="shrink-0 text-xs text-subtle">
									{ formatRelative( item.created_at ) }
								</span>
							) }
						</li>
					);
				} ) }
			</ul>
		</section>
	);
}

/**
 * A panel of people: your team, or their own colleagues.
 *
 * @param root0        Props.
 * @param root0.title  Heading.
 * @param root0.people The people.
 * @param root0.id     Heading id.
 */
export function PeoplePanel( {
	title,
	people,
	id,
}: {
	title: string;
	people: HomePerson[];
	id: string;
} ) {
	if ( ! people.length ) {
		return null;
	}
	return (
		<section
			aria-labelledby={ id }
			className="rounded-lg border border-line bg-raised p-4"
		>
			<h2 id={ id } className="mb-3 text-sm font-semibold text-fg">
				{ title }
			</h2>
			<ul className="space-y-3">
				{ people.map( ( person ) => (
					<li key={ person.uid } className="flex items-center gap-3">
						<Avatar name={ person.name } size="sm" />
						<span className="min-w-0">
							<span className="block truncate text-sm font-medium text-fg">
								{ person.name }
							</span>
							<span className="block truncate text-xs text-muted">
								{ [ person.title, person.email ]
									.filter( Boolean )
									.join( ' · ' ) }
							</span>
						</span>
					</li>
				) ) }
			</ul>
		</section>
	);
}
