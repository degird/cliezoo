/**
 * The fields panel of a task: what the workspace keeps about this task
 * beyond the built-in facts.
 *
 * Somebody who may manage custom fields can put the fields in the order
 * their team reads them — by dragging, or from the keyboard — and add
 * another without leaving the task.
 */
import { useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Plus } from 'lucide-react';
import {
	api,
	can,
	getBoot,
	useQuery,
	useQueryClient,
	type ApiError,
} from '@cliezoo/data';
import {
	Button,
	Dialog,
	DragList,
	Select,
	TextField,
	toast,
} from '@cliezoo/ui';
import { renderCell } from '../../packages/app/list/cells';
import { valueOf, type FieldMeta } from '../../packages/app/list/meta';

interface CustomField {
	uid: string;
	field_key: string;
	label: string;
	position: number;
}

/**
 * The kinds a field added from here can be. Anything more elaborate —
 * choices, a default, who may see it — is set in Settings.
 */
const TYPES = () => [
	{ id: 'text', label: __( 'Text', 'cliezoo' ) },
	{ id: 'longtext', label: __( 'Long text', 'cliezoo' ) },
	{ id: 'number', label: __( 'Number', 'cliezoo' ) },
	{ id: 'date', label: __( 'Date', 'cliezoo' ) },
	{ id: 'checkbox', label: __( 'Yes or no', 'cliezoo' ) },
];

/**
 * One field and its value.
 *
 * @param root0        Props.
 * @param root0.field  The field.
 * @param root0.record The task.
 */
function FieldFact( {
	field,
	record,
}: {
	field: FieldMeta;
	record: Record< string, unknown >;
} ) {
	return (
		<div className="rounded-lg bg-sunken p-3">
			<p className="text-xs uppercase tracking-wider text-subtle">
				{ field.label }
			</p>
			<p className="mt-0.5 text-sm text-fg">
				{ renderCell( field, valueOf( record, field.key ), record ) ??
					'—' }
			</p>
		</div>
	);
}

/**
 * The panel.
 *
 * @param root0           Props.
 * @param root0.fields    The fields that apply to this task, in order.
 * @param root0.record    The task.
 * @param root0.board     The board it is on, for a field kept for it.
 * @param root0.onChanged Called when a field is added or moved.
 */
export function TaskFields( {
	fields,
	record,
	board,
	onChanged,
}: {
	fields: FieldMeta[];
	record: Record< string, unknown >;
	board: string;
	onChanged: () => void;
} ) {
	const queries = useQueryClient();
	const mayManage = can.toggle( getBoot().user, 'settings_custom_fields' );
	const [ adding, setAdding ] = useState( false );

	// Only somebody who may arrange the fields needs the rows behind them:
	// their uids, and the positions a move rewrites.
	const rows = useQuery( {
		queryKey: [ 'custom_fields', 'tasks' ],
		enabled: mayManage,
		queryFn: async () =>
			(
				await api.get< CustomField[] >( '/custom_fields', {
					filter: JSON.stringify( {
						field: 'entity',
						op: 'eq',
						value: 'tasks',
					} ),
					sort: 'position',
					limit: 200,
				} )
			).data,
	} );

	if ( ! fields.length && ! mayManage ) {
		return null;
	}

	const rowFor = ( field: FieldMeta ) =>
		( rows.data ?? [] ).find(
			( one ) => 'custom.' + one.field_key === field.key
		);

	/**
	 * Puts the fields in the order they were dragged into. The whole order
	 * goes in one request the server checks before moving anything, so a
	 * field that cannot be moved leaves the order as it was instead of
	 * half-saved, as one save per field did (C-0334).
	 *
	 * @param uid   The field being moved.
	 * @param index Where it landed.
	 */
	const move = async ( uid: string, index: number ) => {
		const shown = fields
			.map( ( field ) => rowFor( field ) )
			.filter( Boolean ) as CustomField[];
		const from = shown.findIndex( ( one ) => one.uid === uid );
		if ( from < 0 ) {
			return;
		}
		const next = [ ...shown ];
		const [ moved ] = next.splice( from, 1 );
		next.splice( from < index ? index - 1 : index, 0, moved );
		try {
			await api.post( '/custom-fields/order', {
				uids: next.map( ( one ) => one.uid ),
			} );
			await queries.invalidateQueries( {
				queryKey: [ 'custom_fields' ],
			} );
			await queries.invalidateQueries( { queryKey: [ 'meta' ] } );
			onChanged();
		} catch ( error ) {
			toast.error(
				sprintf(
					/* translators: %s: why the server refused. */
					__(
						'The fields were not moved, so they are in the order they were. %s',
						'cliezoo'
					),
					( error as ApiError ).message
				)
			);
		}
	};

	return (
		<section aria-labelledby="task-fields" className="space-y-2">
			<div className="flex items-center gap-2">
				<h3 id="task-fields" className="text-sm font-semibold text-fg">
					{ __( 'Fields', 'cliezoo' ) }
				</h3>
				{ mayManage && (
					<Button
						size="sm"
						variant="ghost"
						className="ms-auto"
						icon={ <Plus size={ 14 } aria-hidden="true" /> }
						onPress={ () => setAdding( true ) }
					>
						{ __( 'Add a field', 'cliezoo' ) }
					</Button>
				) }
			</div>

			{ ! fields.length && (
				<p className="text-sm text-muted">
					{ __( 'No fields of your own on tasks yet.', 'cliezoo' ) }
				</p>
			) }

			{ !! fields.length && ! mayManage && (
				<div className="grid gap-3 sm:grid-cols-3">
					{ fields.map( ( field ) => (
						<FieldFact
							key={ field.key }
							field={ field }
							record={ record }
						/>
					) ) }
				</div>
			) }

			{ !! fields.length && mayManage && (
				<DragList
					listId="task-fields"
					label={ __(
						'Fields, in the order they are shown',
						'cliezoo'
					) }
					items={ fields.map( ( field ) => ( {
						id: rowFor( field )?.uid ?? field.key,
						label: field.label,
						children: (
							<FieldFact field={ field } record={ record } />
						),
					} ) ) }
					onDrop={ ( ids, _from, index ) => move( ids[ 0 ], index ) }
				/>
			) }

			{ adding && (
				<NewTaskField
					board={ board }
					onClose={ () => setAdding( false ) }
					onMade={ onChanged }
				/>
			) }
		</section>
	);
}

/**
 * Adding a field to the tasks of this board.
 *
 * @param root0         Props.
 * @param root0.board   Board uid.
 * @param root0.onClose Closes it.
 * @param root0.onMade  Called once it is there.
 */
function NewTaskField( {
	board,
	onClose,
	onMade,
}: {
	board: string;
	onClose: () => void;
	onMade: () => void;
} ) {
	const queries = useQueryClient();
	const [ label, setLabel ] = useState( '' );
	const [ type, setType ] = useState( 'text' );
	const [ busy, setBusy ] = useState( false );

	const save = async () => {
		setBusy( true );
		try {
			await api.post( '/custom_fields', {
				entity: 'tasks',
				label: label.trim(),
				type,
				...( board
					? { scope_type: 'board', scope_of: board }
					: { scope_type: 'global' } ),
			} );
			await queries.invalidateQueries( { queryKey: [ 'meta' ] } );
			await queries.invalidateQueries( {
				queryKey: [ 'custom_fields' ],
			} );
			toast.success(
				sprintf(
					/* translators: %s: a field name. */
					__( '%s added.', 'cliezoo' ),
					label.trim()
				)
			);
			onMade();
			onClose();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	return (
		<Dialog
			isOpen
			size="sm"
			onOpenChange={ ( open ) => ! open && onClose() }
			title={ __( 'A new field on tasks', 'cliezoo' ) }
			description={
				board
					? __(
							'It is kept for the tasks of this board. Settings → Data model has the rest of what a field can be.',
							'cliezoo'
						)
					: __(
							'Settings → Data model has the rest of what a field can be.',
							'cliezoo'
						)
			}
			footer={ ( close ) => (
				<>
					<Button variant="ghost" onPress={ close }>
						{ __( 'Cancel', 'cliezoo' ) }
					</Button>
					<Button
						variant="primary"
						isPending={ busy }
						isDisabled={ '' === label.trim() }
						onPress={ save }
					>
						{ __( 'Add it', 'cliezoo' ) }
					</Button>
				</>
			) }
		>
			<div className="space-y-3">
				<TextField
					label={ __( 'Name', 'cliezoo' ) }
					value={ label }
					onChange={ setLabel }
					maxLength={ 120 }
					// The person asked for a field; typing goes in its name.
					// eslint-disable-next-line jsx-a11y/no-autofocus
					autoFocus
				/>
				<Select
					label={ __( 'Kind', 'cliezoo' ) }
					items={ TYPES() }
					selectedKey={ type }
					onSelectionChange={ ( key: unknown ) =>
						setType( String( key ) )
					}
				/>
			</div>
		</Dialog>
	);
}
