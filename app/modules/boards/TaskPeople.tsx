/**
 * Who is on a task.
 *
 * Separate from the rest of the fields because it is a different question
 * — "who is doing this" is asked far more often than "what type is it" —
 * and because assignees are their own rows rather than a column, so they
 * save the moment you pick somebody rather than waiting for a form.
 */
import { useId, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { UserPlus, X } from 'lucide-react';
import { api, useQuery, type ApiError } from '@cliezoo/data';
import {
	Avatar,
	Button,
	RowHint,
	SearchField,
	Select,
	toast,
} from '@cliezoo/ui';

/** The most the picker asks for; past that it is searched. */
const PICKER_LIMIT = 100;

interface Person {
	uid: string;
	label: string;
}

export function TaskPeople( {
	uid,
	people,
	kind = 'assignee',
	onChanged,
}: {
	uid: string;
	people: Person[];
	/** Doing it, or only being told about it. */
	kind?: 'assignee' | 'watcher';
	onChanged: () => void;
} ) {
	const watchers = 'watcher' === kind;
	const [ busy, setBusy ] = useState( false );
	const [ who, setWho ] = useState( '' );
	// A workspace with more people than the picker shows at once is
	// searched rather than scrolled: the two hundredth name was as good
	// as missing before, with nothing on the screen to say so.
	const [ q, setQ ] = useState( '' );

	const members = useQuery( {
		queryKey: [ 'members', 'list', { picker: true, q: q.trim() } ],
		staleTime: 60_000,
		queryFn: async () =>
			(
				await api.get< Array< { uid: string; name: string } > >(
					'/members',
					{
						limit: PICKER_LIMIT,
						fields: 'uid,name',
						...( '' === q.trim() ? {} : { q: q.trim() } ),
					}
				)
			).data,
	} );

	const set = async ( next: string[], said: string ) => {
		setBusy( true );
		try {
			await api.post( `/tasks/${ uid }/people`, {
				people: next,
				role: kind,
			} );
			toast.success( said );
			onChanged();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	const uids = people.map( ( one ) => one.uid );

	const addHintId = useId();
	const addHint =
		( members.data ?? [] ).length >= PICKER_LIMIT
			? sprintf(
					/* translators: %d: how many are listed. */
					__( 'Showing the first %d.', 'cliezoo' ),
					PICKER_LIMIT
				)
			: undefined;

	return (
		<section
			aria-labelledby={ `task-people-${ kind }` }
			className="space-y-2"
		>
			<h3
				id={ `task-people-${ kind }` }
				className="text-sm font-semibold text-fg"
			>
				{ watchers
					? __( 'Who is keeping an eye on it', 'cliezoo' )
					: __( 'Who is on it', 'cliezoo' ) }
			</h3>

			{ ! people.length && (
				<p className="text-sm text-muted">
					{ watchers
						? __(
								'Nobody. Watching means hearing about a task without being the person expected to do it.',
								'cliezoo'
							)
						: __(
								'Nobody yet. A task with no name on it is a task nobody thinks is theirs.',
								'cliezoo'
							) }
				</p>
			) }

			<ul className="flex flex-wrap gap-2">
				{ people.map( ( person ) => (
					<li
						key={ person.uid }
						className="flex items-center gap-1.5 rounded-full border border-line py-1 pe-1 ps-2 text-sm"
					>
						<Avatar name={ person.label } size="xs" />
						<span className="text-fg">{ person.label }</span>
						<Button
							size="sm"
							variant="ghost"
							isDisabled={ busy }
							// Six of these in a row all said "Take them off",
							// which is six identical controls and no way to
							// tell which is whose.
							aria-label={ sprintf(
								/* translators: %s: a person's name. */
								__( 'Take %s off this task', 'cliezoo' ),
								person.label
							) }
							onPress={ () =>
								set(
									uids.filter(
										( one ) => one !== person.uid
									),
									__( 'Taken off.', 'cliezoo' )
								)
							}
						>
							<X size={ 13 } aria-hidden="true" />
						</Button>
					</li>
				) ) }
			</ul>

			<div className="flex flex-wrap items-end gap-2">
				{ ( ( members.data ?? [] ).length >= PICKER_LIMIT ||
					'' !== q ) && (
					<SearchField
						label={ __( 'Find somebody', 'cliezoo' ) }
						className="min-w-48"
						value={ q }
						onChange={ setQ }
					/>
				) }
				<Select
					label={ __( 'Add somebody', 'cliezoo' ) }
					className="min-w-48"
					aria-describedby={ addHint ? addHintId : undefined }
					items={ ( members.data ?? [] )
						.filter( ( one ) => ! uids.includes( one.uid ) )
						.map( ( one ) => ( {
							id: one.uid,
							label: one.name,
						} ) ) }
					selectedKey={ who }
					onSelectionChange={ ( key ) => setWho( String( key ) ) }
				/>
				<Button
					size="sm"
					isDisabled={ ! who || busy }
					icon={ <UserPlus size={ 14 } aria-hidden="true" /> }
					onPress={ () => {
						set( [ ...uids, who ], __( 'Added.', 'cliezoo' ) );
						setWho( '' );
					} }
				>
					{ __( 'Add', 'cliezoo' ) }
				</Button>
			</div>
			<RowHint id={ addHintId }>{ addHint }</RowHint>
		</section>
	);
}
