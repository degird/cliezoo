/**
 * The "+" at the end of the task table: which of your own fields show as
 * columns, and a new one kept for this board.
 *
 * Which columns show is a person's choice about their own screen, so it is
 * remembered in their browser and not written to the board.
 */
import { useEffect, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Check, Plus } from 'lucide-react';
import {
	api,
	can,
	getBoot,
	useQueryClient,
	type ApiError,
} from '@cliezoo/data';
import {
	Button,
	Dialog,
	IconButton,
	Menu,
	MenuItem,
	MenuTrigger,
	TextField,
	toast,
} from '@cliezoo/ui';
import {
	inScope,
	useEntityMeta,
	type FieldMeta,
} from '../../packages/app/list/meta';

const KEY = ( board: string ) => `cliezoo:task-columns:${ board }`;

/**
 * What was chosen for this board before, when the browser kept it.
 *
 * @param board Board uid.
 */
function remembered( board: string ): string[] {
	try {
		const kept = JSON.parse(
			window.localStorage.getItem( KEY( board ) ) ?? '[]'
		);
		return Array.isArray( kept ) ? kept.map( String ) : [];
	} catch {
		return [];
	}
}

/**
 * The custom-field columns shown for a board, and the control that picks
 * them.
 *
 * @param board Board uid.
 */
export function useTaskColumns( board: string ): {
	columns: FieldMeta[];
	picker: React.ReactNode;
} {
	const meta = useEntityMeta( 'tasks' );
	const [ shown, setShown ] = useState< string[] >( () =>
		remembered( board )
	);
	const [ making, setMaking ] = useState( false );
	useEffect( () => setShown( remembered( board ) ), [ board ] );
	const fields = ( meta.data?.custom ?? [] ).filter( ( field ) =>
		inScope( field, { board } )
	);
	const user = getBoot().user;
	const mayMake =
		can.toggle( user, 'settings_custom_fields' ) ||
		can.toggle( user, 'settings_general' );

	const toggle = ( key: string ) => {
		const next = shown.includes( key )
			? shown.filter( ( one ) => one !== key )
			: [ ...shown, key ];
		setShown( next );
		try {
			window.localStorage.setItem( KEY( board ), JSON.stringify( next ) );
		} catch {
			// Not kept: it still applies until the page is left.
		}
	};

	const picker = (
		<>
			<MenuTrigger>
				<IconButton
					size="sm"
					variant="ghost"
					label={ __( 'Columns', 'cliezoo' ) }
					icon={ <Plus size={ 15 } aria-hidden="true" /> }
				/>
				<Menu
					onAction={ ( key ) =>
						'new' === key
							? setMaking( true )
							: toggle( String( key ) )
					}
				>
					{ [
						...fields.map( ( field ) => (
							<MenuItem
								key={ field.key }
								id={ field.key }
								icon={
									shown.includes( field.key ) ? (
										<Check size={ 16 } />
									) : (
										<span className="inline-block w-4" />
									)
								}
							>
								{ field.label }
							</MenuItem>
						) ),
						...( mayMake
							? [
									<MenuItem
										key="new"
										id="new"
										icon={ <Plus size={ 16 } /> }
									>
										{ __(
											'A new field for this board',
											'cliezoo'
										) }
									</MenuItem>,
								]
							: [] ),
					] }
				</Menu>
			</MenuTrigger>
			{ making && (
				<NewField
					board={ board }
					onClose={ () => setMaking( false ) }
					onMade={ ( key ) => toggle( key ) }
				/>
			) }
		</>
	);

	return {
		columns: fields.filter( ( field ) => shown.includes( field.key ) ),
		picker: fields.length || mayMake ? picker : null,
	};
}

/**
 * A text field kept for one board. Anything more elaborate — choices,
 * numbers, a default — is made in Settings, where fields are managed.
 *
 * @param root0         Props.
 * @param root0.board   Board uid.
 * @param root0.onClose Closes it.
 * @param root0.onMade  Called with the new field's key.
 */
function NewField( {
	board,
	onClose,
	onMade,
}: {
	board: string;
	onClose: () => void;
	onMade: ( key: string ) => void;
} ) {
	const queries = useQueryClient();
	const [ label, setLabel ] = useState( '' );
	const [ busy, setBusy ] = useState( false );

	const save = async () => {
		setBusy( true );
		try {
			const made = (
				await api.post< { field_key: string } >( '/custom_fields', {
					entity: 'tasks',
					label: label.trim(),
					type: 'text',
					scope_type: 'board',
					scope_of: board,
				} )
			).data;
			await queries.invalidateQueries( { queryKey: [ 'meta' ] } );
			onMade( 'custom.' + made.field_key );
			toast.success(
				sprintf(
					/* translators: %s: a field name. */
					__( '%s added to this board.', 'cliezoo' ),
					label.trim()
				)
			);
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
			onOpenChange={ ( open ) => ! open && onClose() }
			size="sm"
			title={ __( 'A new field for this board', 'cliezoo' ) }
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
			<TextField
				label={ __( 'What is it called?', 'cliezoo' ) }
				description={ __(
					'It shows on this board only. Choices, numbers and dates are set up in Settings.',
					'cliezoo'
				) }
				value={ label }
				isRequired
				onChange={ setLabel }
			/>
		</Dialog>
	);
}
