/**
 * The project list as a board — a column per status, a card per project,
 * dragged to change its status — and as a calendar of what is due when.
 */
import { useMemo, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Link } from '@tanstack/react-router';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import {
	api,
	can,
	formatDate,
	getBoot,
	useList,
	useQuery,
	useQueryClient,
	type ApiError,
} from '@cliezoo/data';
import { Button, IconButton, Skeleton, cx, toast } from '@cliezoo/ui';

export interface ProjectCard {
	uid: string;
	name: string;
	status: string | null;
	status_label?: string;
	status_color?: string;
	due_date: string | null;
	start_date: string | null;
	progress: number | null;
	budget_used?: number | null;
	client?: { uid: string; label: string } | null;
}

/**
 * Projects grouped by status: every status the list has, in its order —
 * so a card can be dragged to one nothing is in yet — then any status a
 * project has that the list no longer does.
 *
 * @param projects The projects.
 * @param values   The status list's values, in order.
 */
export function byStatus(
	projects: ProjectCard[],
	values: Array< { value: string; label: string } > = []
): Array< {
	status: string;
	label: string;
	color: string;
	items: ProjectCard[];
} > {
	const groups = new Map<
		string,
		{ status: string; label: string; color: string; items: ProjectCard[] }
	>();
	for ( const one of values ) {
		groups.set( one.value, {
			status: one.value,
			label: one.label,
			color: '',
			items: [],
		} );
	}
	for ( const one of projects ) {
		const status = one.status ?? '';
		if ( ! groups.has( status ) ) {
			groups.set( status, {
				status,
				label:
					one.status_label || status || __( 'No status', 'cliezoo' ),
				color: one.status_color ?? '',
				items: [],
			} );
		}
		const group = groups.get( status );
		if ( group ) {
			group.items.push( one );
			group.color = group.color || one.status_color || '';
		}
	}
	return Array.from( groups.values() );
}

function useProjects() {
	const list = useList< ProjectCard >(
		'/projects',
		{ sort: 'due_date' },
		{ limit: 200 }
	);
	return {
		list,
		rows: ( list.data?.pages ?? [] ).flatMap( ( page ) => page.data ),
	};
}

function Card( { project }: { project: ProjectCard } ) {
	return (
		<Link
			to={ `/projects/${ project.uid }` }
			className="block rounded-md border border-line bg-raised p-3 text-sm hover:border-accent"
		>
			<span className="block truncate font-medium text-fg">
				{ project.name }
			</span>
			{ !! project.client && (
				<span className="block truncate text-xs text-muted">
					{ project.client.label }
				</span>
			) }
			<span className="mt-1.5 block h-1 overflow-hidden rounded-full bg-sunken">
				<span
					className="block h-full bg-accent"
					style={ {
						width: `${ Math.max(
							0,
							Math.min( 100, project.progress ?? 0 )
						) }%`,
					} }
				/>
			</span>
			<span className="mt-1 block text-xs text-subtle">
				{ [
					project.due_date
						? sprintf(
								/* translators: %s: a date. */
								__( 'due %s', 'cliezoo' ),
								formatDate( project.due_date )
							)
						: '',
					null !== project.budget_used &&
					undefined !== project.budget_used
						? sprintf(
								/* translators: %d: percent of the budget used. */
								__( '%d%% of budget', 'cliezoo' ),
								project.budget_used
							)
						: '',
				]
					.filter( Boolean )
					.join( ' · ' ) }
			</span>
		</Link>
	);
}

export function ProjectBoard() {
	const { list, rows } = useProjects();
	const queries = useQueryClient();
	const canEdit = can.toggle( getBoot().user, 'projects_edit' );
	const [ over, setOver ] = useState( '' );
	const lists = useQuery( {
		queryKey: [ 'lists' ],
		staleTime: 5 * 60_000,
		queryFn: async () =>
			(
				await api.get<
					Record<
						string,
						{ values: Array< { value: string; label: string } > }
					>
				>( '/lists' )
			).data,
	} );
	const columns = byStatus( rows, lists.data?.project_status?.values ?? [] );

	const move = async ( uid: string, status: string ) => {
		try {
			await api.patch( `/projects/${ uid }`, { status } );
			await queries.invalidateQueries( { queryKey: [ 'projects' ] } );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	if ( list.isPending ) {
		return <Skeleton className="m-4 h-64" />;
	}
	return (
		<div className="flex gap-3 overflow-x-auto p-4">
			{ columns.map( ( column ) => (
				<section
					key={ column.status || 'none' }
					aria-label={ column.label }
					className={ cx(
						'w-72 shrink-0 space-y-2 rounded-lg bg-sunken p-2',
						over === column.status && 'ring-2 ring-accent'
					) }
					onDragOver={ ( event ) => {
						if ( canEdit && column.status ) {
							event.preventDefault();
							setOver( column.status );
						}
					} }
					onDragLeave={ () => setOver( '' ) }
					onDrop={ ( event ) => {
						event.preventDefault();
						setOver( '' );
						const uid = event.dataTransfer.getData(
							'application/x-cliezoo-project'
						);
						if ( uid && column.status ) {
							move( uid, column.status );
						}
					} }
				>
					<h2 className="flex items-center gap-2 px-1 text-sm font-semibold text-fg">
						{ !! column.color && (
							<span
								className="size-2 rounded-full"
								style={ { backgroundColor: column.color } }
								aria-hidden="true"
							/>
						) }
						{ column.label }
						<span className="ms-auto text-xs font-normal text-muted">
							{ column.items.length }
						</span>
					</h2>
					<ul className="space-y-2">
						{ column.items.map( ( project ) => (
							<li
								key={ project.uid }
								draggable={ canEdit }
								onDragStart={ ( event ) =>
									event.dataTransfer.setData(
										'application/x-cliezoo-project',
										project.uid
									)
								}
							>
								<Card project={ project } />
							</li>
						) ) }
					</ul>
				</section>
			) ) }
		</div>
	);
}

/**
 * The days a month grid shows: whole weeks from the first to the last.
 *
 * @param month A day in the month.
 * @param start The first day of the week, 0 (Sunday) to 6.
 */
export function monthDays( month: Date, start: number ): Date[] {
	const first = new Date( month.getFullYear(), month.getMonth(), 1 );
	first.setDate( 1 - ( ( first.getDay() - start + 7 ) % 7 ) );
	return Array.from( { length: 42 }, ( _, index ) => {
		const day = new Date( first );
		day.setDate( first.getDate() + index );
		return day;
	} );
}

function key( day: Date ): string {
	return `${ day.getFullYear() }-${ String( day.getMonth() + 1 ).padStart(
		2,
		'0'
	) }-${ String( day.getDate() ).padStart( 2, '0' ) }`;
}

export function ProjectCalendar() {
	const { list, rows } = useProjects();
	const [ month, setMonth ] = useState( () => new Date() );
	// Days somebody asked to see the whole of. Three projects show and
	// the rest were only counted, with nowhere to press: a day that
	// says "2 more" and means it has to be able to show them.
	const [ opened, setOpened ] = useState< string[] >( [] );
	const boot = getBoot();
	const start = boot.user?.weekStart ?? boot.workspace.week_start ?? 1;
	const days = useMemo( () => monthDays( month, start ), [ month, start ] );
	const due = useMemo( () => {
		const out = new Map< string, ProjectCard[] >();
		for ( const one of rows ) {
			if ( one.due_date ) {
				const day = one.due_date.slice( 0, 10 );
				out.set( day, [ ...( out.get( day ) ?? [] ), one ] );
			}
		}
		return out;
	}, [ rows ] );
	const title = new Intl.DateTimeFormat( undefined, {
		month: 'long',
		year: 'numeric',
	} ).format( month );
	const shift = ( by: number ) =>
		setMonth(
			( now ) => new Date( now.getFullYear(), now.getMonth() + by, 1 )
		);

	if ( list.isPending ) {
		return <Skeleton className="m-4 h-64" />;
	}
	return (
		<div className="space-y-3 p-4">
			<div className="flex items-center gap-2">
				<IconButton
					size="sm"
					variant="ghost"
					label={ __( 'The month before', 'cliezoo' ) }
					icon={ <ChevronLeft size={ 16 } aria-hidden="true" /> }
					onPress={ () => shift( -1 ) }
				/>
				<h2 className="min-w-40 text-center text-sm font-semibold text-fg">
					{ title }
				</h2>
				<IconButton
					size="sm"
					variant="ghost"
					label={ __( 'The month after', 'cliezoo' ) }
					icon={ <ChevronRight size={ 16 } aria-hidden="true" /> }
					onPress={ () => shift( 1 ) }
				/>
				<Button
					size="sm"
					variant="ghost"
					onPress={ () => setMonth( new Date() ) }
				>
					{ __( 'This month', 'cliezoo' ) }
				</Button>
			</div>
			<ol className="grid grid-cols-7 gap-px overflow-hidden rounded-lg border border-line bg-line">
				{ days.map( ( day ) => {
					const items = due.get( key( day ) ) ?? [];
					const inside = day.getMonth() === month.getMonth();
					return (
						<li
							key={ key( day ) }
							className={ cx(
								'min-h-24 bg-raised p-1.5',
								! inside && 'bg-sunken text-subtle'
							) }
						>
							<span className="block text-xs text-muted">
								{ day.getDate() }
							</span>
							<ul className="mt-1 space-y-1">
								{ items
									.slice(
										0,
										opened.includes( key( day ) )
											? items.length
											: 3
									)
									.map( ( project ) => (
										<li key={ project.uid }>
											<Link
												to={ `/projects/${ project.uid }` }
												className="block truncate rounded bg-accent/10 px-1.5 py-0.5 text-xs text-fg hover:bg-accent/20"
											>
												{ project.name }
											</Link>
										</li>
									) ) }
								{ items.length > 3 &&
									! opened.includes( key( day ) ) && (
										<li>
											<Button
												variant="ghost"
												size="sm"
												// The visible words are
												// in the spoken name
												// (WCAG 2.2, 2.5.3).
												aria-label={ sprintf(
													/* translators: %d: how many more projects. */
													__(
														'%d more, show them',
														'cliezoo'
													),
													items.length - 3
												) }
												className="w-full justify-start px-1 text-xs"
												onPress={ () =>
													setOpened( ( was ) => [
														...was,
														key( day ),
													] )
												}
											>
												{ sprintf(
													/* translators: %d: how many more projects. */
													__( '%d more', 'cliezoo' ),
													items.length - 3
												) }
											</Button>
										</li>
									) }
							</ul>
						</li>
					);
				} ) }
			</ol>
		</div>
	);
}
