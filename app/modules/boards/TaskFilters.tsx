/**
 * The filter panel, and the one function every view filters with.
 *
 * Filtering happens here rather than on the server because the board has
 * already fetched its cards: asking again for a subset of what is on
 * screen is a round trip to hide four rows. The table and calendar views
 * use the same function, so a filter means the same thing wherever it is
 * applied — which is the part people notice when it is not true.
 */
import { useState } from 'react';
import { __ } from '@wordpress/i18n';
import { Filter } from 'lucide-react';
import { api, getBoot, todayHere, useQuery } from '@cliezoo/data';
import {
	Badge,
	Button,
	Checkbox,
	Dialog,
	SearchField,
	Select,
	TextField,
} from '@cliezoo/ui';
import { inScope, useEntityMeta, valueOf } from '../../packages/app/list/meta';
import { isLate, type TaskRow } from './TaskCard';
import type { BoardList } from './BoardScreen';

export interface Filters {
	q: string;
	priority: string;
	/** A task type from the workspace's list (C-0336). */
	type: string;
	list: string;
	mine: boolean;
	unassigned: boolean;
	due: '' | 'today' | 'overdue' | 'week';
	incomplete: boolean;
	repeating: boolean;
	/** A label uid: the board's own labels, not the workspace's. */
	label: string;
	/** A member uid — somebody other than you. */
	person: string;
	/** Work that has started, or has not. */
	started: '' | 'yes' | 'no';
	/** Only what has something new on it for the reader. */
	unread: boolean;
	/** A custom field's key, to filter on its value. */
	field: string;
	/**
	 * What that field should say, in part. Left empty, it means the field
	 * has any value at all.
	 */
	fieldValue: string;
}

export function emptyFilters(): Filters {
	return {
		q: '',
		priority: '',
		type: '',
		list: '',
		mine: false,
		unassigned: false,
		due: '',
		incomplete: false,
		repeating: false,
		label: '',
		person: '',
		started: '',
		unread: false,
		field: '',
		fieldValue: '',
	};
}

export function hasFilters( filters: Filters ): boolean {
	return (
		'' !== filters.q ||
		'' !== filters.priority ||
		'' !== filters.type ||
		'' !== filters.list ||
		'' !== filters.due ||
		filters.mine ||
		filters.unassigned ||
		filters.incomplete ||
		filters.repeating ||
		'' !== filters.label ||
		'' !== filters.person ||
		'' !== filters.started ||
		filters.unread ||
		'' !== filters.field
	);
}

/**
 * How many things are switched on, for the button.
 *
 * @param filters The filters.
 */
function count( filters: Filters ): number {
	return [
		'' !== filters.q,
		'' !== filters.priority,
		'' !== filters.type,
		'' !== filters.list,
		'' !== filters.due,
		filters.mine,
		filters.unassigned,
		filters.incomplete,
		filters.repeating,
		'' !== filters.label,
		'' !== filters.person,
		'' !== filters.started,
		filters.unread,
		'' !== filters.field,
	].filter( Boolean ).length;
}

/**
 * Whether a task survives the filter.
 *
 * @param task    The task.
 * @param filters The filters.
 */
export function matches( task: TaskRow, filters: Filters ): boolean {
	const me = getBoot().user?.uid ?? '';

	if ( filters.q ) {
		const needle = filters.q.toLowerCase();
		const hay = `${ task.title } ${ task.number ?? '' }`.toLowerCase();
		if ( ! hay.includes( needle ) ) {
			return false;
		}
	}
	if ( filters.priority && task.priority !== filters.priority ) {
		return false;
	}
	if ( filters.type && ( task.type ?? '' ) !== filters.type ) {
		return false;
	}
	if ( filters.list && ( task.list?.uid ?? '' ) !== filters.list ) {
		return false;
	}
	if ( filters.incomplete && task.completed_at ) {
		return false;
	}
	if ( filters.repeating && ! task.recurrence ) {
		return false;
	}
	if ( filters.unread && ! task.unread ) {
		return false;
	}
	if ( filters.field ) {
		const held = valueOf(
			task as unknown as Record< string, unknown >,
			filters.field
		);
		const said = Array.isArray( held )
			? held.join( ' ' )
			: String( held ?? '' );
		if ( '' === said ) {
			return false;
		}
		if (
			filters.fieldValue &&
			! said.toLowerCase().includes( filters.fieldValue.toLowerCase() )
		) {
			return false;
		}
	}
	if (
		filters.mine &&
		! ( task.assignees ?? [] ).some( ( one ) => one.uid === me ) &&
		task.owner?.uid !== me
	) {
		return false;
	}
	if ( filters.unassigned && ( task.assignees ?? [] ).length ) {
		return false;
	}
	if (
		filters.person &&
		! ( task.assignees ?? [] ).some(
			( one ) => one.uid === filters.person
		) &&
		task.owner?.uid !== filters.person
	) {
		return false;
	}
	if (
		filters.label &&
		! ( task.labels ?? [] ).some( ( one ) => one.uid === filters.label )
	) {
		return false;
	}
	if ( filters.started ) {
		// A start date in the future is work that has not begun. No start
		// date at all counts as started: nobody wrote one down, and calling
		// that "not started" would hide most of a board.
		// Days are the workspace's, as the card's Late marker reads them;
		// the browser's clock could put the two on different days (C-0336).
		const starts = task.start_date ? task.start_date.slice( 0, 10 ) : '';
		const begun = ! starts || starts <= todayHere();
		if ( ( 'yes' === filters.started ) !== begun ) {
			return false;
		}
	}
	if ( filters.due ) {
		if ( ! task.due_date ) {
			return false;
		}
		const due = task.due_date.slice( 0, 10 );
		const today = todayHere();
		if ( 'today' === filters.due && due !== today ) {
			return false;
		}
		if ( 'overdue' === filters.due && ! isLate( task ) ) {
			return false;
		}
		if ( 'week' === filters.due ) {
			const week = new Date( `${ today }T12:00:00Z` );
			week.setUTCDate( week.getUTCDate() + 7 );
			if ( due > week.toISOString().slice( 0, 10 ) || due < today ) {
				return false;
			}
		}
	}
	return true;
}

export function TaskFilters( {
	value,
	onChange,
	lists,
	board = '',
}: {
	value: Filters;
	onChange: ( next: Filters ) => void;
	lists: BoardList[];
	/** The board whose labels can be filtered on, when there is one. */
	board?: string;
} ) {
	const [ open, setOpen ] = useState( false );
	const on = count( value );
	// The workspace's task types, from the same answer every list field
	// reads (one query, shared).
	const types =
		useQuery( {
			queryKey: [ 'lists' ],
			staleTime: 5 * 60_000,
			queryFn: async () =>
				(
					await api.get<
						Record<
							string,
							{
								values: Array< {
									value: string;
									label: string;
								} >;
							}
						>
					>( '/lists' )
				).data,
			select: ( all ) => all.task_type?.values ?? [],
		} ).data ?? [];

	const labels = useQuery( {
		queryKey: [ 'labels', 'of', board ],
		enabled: open && !! board,
		staleTime: 60_000,
		queryFn: async () =>
			(
				await api.get< Array< { uid: string; name: string } > >(
					'/labels',
					{
						filter: JSON.stringify( {
							or: [
								{ field: 'board', op: 'eq', value: board },
								{ field: 'board', op: 'empty' },
							],
						} ),
						sort: 'position',
						limit: 100,
					}
				)
			).data,
	} );

	const members = useQuery( {
		queryKey: [ 'members', 'list', { picker: true } ],
		enabled: open,
		staleTime: 60_000,
		queryFn: async () =>
			(
				await api.get< Array< { uid: string; name: string } > >(
					'/members',
					{ limit: 200, fields: 'uid,name' }
				)
			).data,
	} );

	const meta = useEntityMeta( 'tasks' );
	const customs = ( meta.data?.custom ?? [] ).filter( ( field ) =>
		inScope( field, { board } )
	);

	const set = ( change: Partial< Filters > ) =>
		onChange( { ...value, ...change } );

	return (
		<>
			<Button
				size="sm"
				icon={ <Filter size={ 15 } aria-hidden="true" /> }
				onPress={ () => setOpen( true ) }
			>
				{ __( 'Filter', 'cliezoo' ) }
				{ on > 0 && <Badge tone="accent">{ on }</Badge> }
			</Button>

			<Dialog
				isOpen={ open }
				onOpenChange={ setOpen }
				size="sm"
				title={ __( 'Show me', 'cliezoo' ) }
				footer={ ( close ) => (
					<>
						<Button
							variant="ghost"
							onPress={ () => onChange( emptyFilters() ) }
						>
							{ __( 'Clear', 'cliezoo' ) }
						</Button>
						<Button variant="primary" onPress={ close }>
							{ __( 'Done', 'cliezoo' ) }
						</Button>
					</>
				) }
			>
				<div className="space-y-3">
					<SearchField
						label={ __( 'Find a card', 'cliezoo' ) }
						placeholder={ __( 'By name or number…', 'cliezoo' ) }
						value={ value.q }
						onChange={ ( q: string ) => set( { q } ) }
					/>
					<Select
						label={ __( 'Due', 'cliezoo' ) }
						items={ [
							{ id: '', label: __( 'Any time', 'cliezoo' ) },
							{ id: 'today', label: __( 'Today', 'cliezoo' ) },
							{
								id: 'overdue',
								label: __( 'Already late', 'cliezoo' ),
							},
							{
								id: 'week',
								label: __( 'In the next week', 'cliezoo' ),
							},
						] }
						selectedKey={ value.due }
						onSelectionChange={ ( key ) =>
							set( { due: String( key ) as Filters[ 'due' ] } )
						}
					/>
					<Select
						label={ __( 'Priority', 'cliezoo' ) }
						items={ [
							{ id: '', label: __( 'Any', 'cliezoo' ) },
							{ id: 'urgent', label: __( 'Urgent', 'cliezoo' ) },
							{ id: 'high', label: __( 'High', 'cliezoo' ) },
							{ id: 'normal', label: __( 'Normal', 'cliezoo' ) },
							{ id: 'low', label: __( 'Low', 'cliezoo' ) },
						] }
						selectedKey={ value.priority }
						onSelectionChange={ ( key ) =>
							set( { priority: String( key ) } )
						}
					/>
					{ types.length > 0 && (
						<Select
							label={ __( 'Type', 'cliezoo' ) }
							items={ [
								{ id: '', label: __( 'Any', 'cliezoo' ) },
								...types.map( ( one ) => ( {
									id: one.value,
									label: one.label,
								} ) ),
							] }
							selectedKey={ value.type }
							onSelectionChange={ ( key ) =>
								set( { type: String( key ) } )
							}
						/>
					) }
					{ lists.length > 0 && (
						<Select
							label={ __( 'List', 'cliezoo' ) }
							items={ [
								{ id: '', label: __( 'Any', 'cliezoo' ) },
								...lists.map( ( list ) => ( {
									id: list.uid,
									label: list.name,
								} ) ),
							] }
							selectedKey={ value.list }
							onSelectionChange={ ( key ) =>
								set( { list: String( key ) } )
							}
						/>
					) }
					{ !! labels.data?.length && (
						<Select
							label={ __( 'Label', 'cliezoo' ) }
							items={ [
								{ id: '', label: __( 'Any', 'cliezoo' ) },
								...labels.data.map( ( one ) => ( {
									id: one.uid,
									label: one.name,
								} ) ),
							] }
							selectedKey={ value.label }
							onSelectionChange={ ( key ) =>
								set( { label: String( key ) } )
							}
						/>
					) }
					<Select
						label={ __( 'Somebody on it', 'cliezoo' ) }
						items={ [
							{ id: '', label: __( 'Anybody', 'cliezoo' ) },
							...( members.data ?? [] ).map( ( one ) => ( {
								id: one.uid,
								label: one.name,
							} ) ),
						] }
						selectedKey={ value.person }
						onSelectionChange={ ( key ) =>
							set( { person: String( key ) } )
						}
					/>
					<Select
						label={ __( 'Started', 'cliezoo' ) }
						items={ [
							{ id: '', label: __( 'Either way', 'cliezoo' ) },
							{
								id: 'yes',
								label: __( 'Under way', 'cliezoo' ),
							},
							{
								id: 'no',
								label: __( 'Not started yet', 'cliezoo' ),
							},
						] }
						selectedKey={ value.started }
						onSelectionChange={ ( key ) =>
							set( {
								started: String( key ) as Filters[ 'started' ],
							} )
						}
					/>
					<Checkbox
						isSelected={ value.mine }
						onChange={ ( on2: boolean ) => set( { mine: on2 } ) }
					>
						{ __( 'Mine', 'cliezoo' ) }
					</Checkbox>
					<Checkbox
						isSelected={ value.unassigned }
						onChange={ ( on2: boolean ) =>
							set( { unassigned: on2 } )
						}
					>
						{ __( 'Nobody is on it', 'cliezoo' ) }
					</Checkbox>
					<Checkbox
						isSelected={ value.incomplete }
						onChange={ ( on2: boolean ) =>
							set( { incomplete: on2 } )
						}
					>
						{ __( 'Not finished', 'cliezoo' ) }
					</Checkbox>
					<Checkbox
						isSelected={ value.repeating }
						onChange={ ( on2: boolean ) =>
							set( { repeating: on2 } )
						}
					>
						{ __( 'Repeating', 'cliezoo' ) }
					</Checkbox>
					<Checkbox
						isSelected={ value.unread }
						onChange={ ( on2: boolean ) => set( { unread: on2 } ) }
					>
						{ __( 'Something new on it', 'cliezoo' ) }
					</Checkbox>
					{ customs.length > 0 && (
						<Select
							label={ __( 'One of your fields', 'cliezoo' ) }
							items={ [
								{ id: '', label: __( 'None', 'cliezoo' ) },
								...customs.map( ( field ) => ( {
									id: field.key,
									label: field.label,
								} ) ),
							] }
							selectedKey={ value.field }
							onSelectionChange={ ( key ) =>
								set( { field: String( key ), fieldValue: '' } )
							}
						/>
					) }
					{ !! value.field && (
						<TextField
							label={ __( 'Which says', 'cliezoo' ) }
							description={ __(
								'Left empty, it shows every card where the field is filled in.',
								'cliezoo'
							) }
							value={ value.fieldValue }
							onChange={ ( fieldValue: string ) =>
								set( { fieldValue } )
							}
						/>
					) }
				</div>
			</Dialog>
		</>
	);
}
