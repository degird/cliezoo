/**
 * The small questions a doc's page asks: where to move it, what to call
 * a template, which block of which doc to show, and which icon it has.
 */
import { useState } from 'react';
import { __ } from '@wordpress/i18n';
import { api, type ApiError } from '@cliezoo/data';
import { Button, Dialog, Select, Spinner, TextField, toast } from '@cliezoo/ui';
import { EmojiPanel } from '../../packages/app/composer/ComposerTools';
import { tagsFrom } from '../../packages/app/form/FieldInput';
import {
	buildTree,
	untitled,
	useDocTree,
	withPages,
	type DocRow,
	type TreeNode,
} from './bits';

interface Open {
	isOpen: boolean;
	onOpenChange: ( open: boolean ) => void;
}

/**
 * Every doc as an indented list, for choosing one.
 *
 * @param nodes  The tree.
 * @param except Docs that cannot be chosen.
 * @param depth  How deep this level is.
 */
function flatten(
	nodes: TreeNode[],
	except: Set< string >,
	depth = 0
): Array< { id: string; label: string } > {
	return nodes.flatMap( ( node ) =>
		except.has( node.uid )
			? []
			: [
					{
						id: node.uid,
						label:
							'  '.repeat( depth ) +
							( node.icon ? node.icon + ' ' : '' ) +
							( node.title || untitled() ),
					},
					...flatten( node.children, except, depth + 1 ),
				]
	);
}

export function MoveDialog( {
	uid,
	parent,
	isOpen,
	onOpenChange,
	onMoved,
}: Open & {
	uid: string;
	parent: string | null;
	/** Told the doc as it now is. */
	onMoved: ( doc: DocRow ) => void;
} ) {
	const tree = useDocTree();
	const [ to, setTo ] = useState( parent ?? 'top' );
	const [ busy, setBusy ] = useState( false );
	const rows = tree.data?.docs ?? [];
	const items = [
		{ id: 'top', label: __( 'At the top level', 'cliezoo' ) },
		...flatten( buildTree( rows ), withPages( rows, uid ) ),
	];
	return (
		<Dialog
			isOpen={ isOpen }
			onOpenChange={ onOpenChange }
			title={ __( 'Move to…', 'cliezoo' ) }
			size="sm"
			footer={ ( close ) => (
				<>
					<Button variant="ghost" onPress={ close }>
						{ __( 'Cancel', 'cliezoo' ) }
					</Button>
					<Button
						variant="primary"
						isPending={ busy }
						onPress={ async () => {
							setBusy( true );
							try {
								const moved = await api.post< DocRow >(
									`/docs/${ uid }/move`,
									{
										...( 'top' === to
											? {}
											: { parent: to } ),
										position: 0,
									}
								);
								onMoved( moved.data );
								close();
							} catch ( error ) {
								toast.error( ( error as ApiError ).message );
							} finally {
								setBusy( false );
							}
						} }
					>
						{ __( 'Move', 'cliezoo' ) }
					</Button>
				</>
			) }
		>
			{ tree.isPending ? (
				<Spinner />
			) : (
				<Select
					label={ __( 'Put it inside', 'cliezoo' ) }
					items={ items }
					selectedKey={ to }
					onSelectionChange={ ( key ) => setTo( String( key ) ) }
				/>
			) }
		</Dialog>
	);
}

export function TemplateDialog( {
	uid,
	title,
	isOpen,
	onOpenChange,
}: Open & { uid: string; title: string } ) {
	const [ name, setName ] = useState( title );
	const [ busy, setBusy ] = useState( false );
	return (
		<Dialog
			isOpen={ isOpen }
			onOpenChange={ onOpenChange }
			title={ __( 'Save as template', 'cliezoo' ) }
			description={ __(
				'New docs can start from it. Pictures and files in the doc are not part of the template.',
				'cliezoo'
			) }
			size="sm"
			footer={ ( close ) => (
				<>
					<Button variant="ghost" onPress={ close }>
						{ __( 'Cancel', 'cliezoo' ) }
					</Button>
					<Button
						variant="primary"
						isPending={ busy }
						isDisabled={ ! name.trim() }
						onPress={ async () => {
							setBusy( true );
							try {
								await api.post(
									`/docs/${ uid }/save-as-template`,
									{ name }
								);
								toast.success(
									__( 'Template saved.', 'cliezoo' )
								);
								close();
							} catch ( error ) {
								toast.error( ( error as ApiError ).message );
							} finally {
								setBusy( false );
							}
						} }
					>
						{ __( 'Save template', 'cliezoo' ) }
					</Button>
				</>
			) }
		>
			<TextField
				label={ __( 'Template name', 'cliezoo' ) }
				value={ name }
				onChange={ setName }
			/>
		</Dialog>
	);
}

/** "<doc uid>#<block id>", as "Copy to use in another doc" copies it. */
const SYNCED = /^\s*([0-9A-HJKMNP-TV-Z]{26})#([A-Za-z0-9_-]{1,40})\s*$/;

export function SyncedDialog( {
	isOpen,
	onOpenChange,
	onPick,
}: Open & { onPick: ( doc: string, block: string ) => void } ) {
	const [ value, setValue ] = useState( '' );
	const found = SYNCED.exec( value );
	return (
		<Dialog
			isOpen={ isOpen }
			onOpenChange={ onOpenChange }
			title={ __( 'Block from another doc', 'cliezoo' ) }
			description={ __(
				'In the other doc, open the block menu and choose "Copy to use in another doc", then paste it here. The block stays the same as the original wherever it is shown.',
				'cliezoo'
			) }
			size="sm"
			footer={ ( close ) => (
				<>
					<Button variant="ghost" onPress={ close }>
						{ __( 'Cancel', 'cliezoo' ) }
					</Button>
					<Button
						variant="primary"
						isDisabled={ ! found }
						onPress={ () => {
							if ( found ) {
								onPick( found[ 1 ], found[ 2 ] );
								close();
							}
						} }
					>
						{ __( 'Add', 'cliezoo' ) }
					</Button>
				</>
			) }
		>
			<TextField
				label={ __( 'Block', 'cliezoo' ) }
				value={ value }
				onChange={ setValue }
				errorMessage={
					value && ! found
						? __( 'That is not a copied block.', 'cliezoo' )
						: undefined
				}
			/>
		</Dialog>
	);
}

export function IconDialog( {
	isOpen,
	onOpenChange,
	onPick,
	hasIcon,
}: Open & { onPick: ( icon: string | null ) => void; hasIcon: boolean } ) {
	return (
		<Dialog
			isOpen={ isOpen }
			onOpenChange={ onOpenChange }
			title={ __( 'Icon', 'cliezoo' ) }
			size="sm"
			footer={
				hasIcon
					? ( close ) => (
							<Button
								variant="ghost"
								onPress={ () => {
									onPick( null );
									close();
								} }
							>
								{ __( 'Remove icon', 'cliezoo' ) }
							</Button>
						)
					: undefined
			}
		>
			{ ( close ) => (
				<EmojiPanel
					onPick={ ( char ) => {
						onPick( char );
						close();
					} }
					onClose={ close }
				/>
			) }
		</Dialog>
	);
}

export function TagsDialog( {
	tags,
	isOpen,
	onOpenChange,
	onSave,
}: Open & { tags: string[]; onSave: ( tags: string[] ) => void } ) {
	const [ typed, setTyped ] = useState( tags.join( ', ' ) );
	return (
		<Dialog
			isOpen={ isOpen }
			onOpenChange={ onOpenChange }
			title={ __( 'Tags', 'cliezoo' ) }
			size="sm"
			footer={ ( close ) => (
				<>
					<Button variant="ghost" onPress={ close }>
						{ __( 'Cancel', 'cliezoo' ) }
					</Button>
					<Button
						variant="primary"
						onPress={ () => {
							onSave( tagsFrom( typed ) );
							close();
						} }
					>
						{ __( 'Save', 'cliezoo' ) }
					</Button>
				</>
			) }
		>
			<TextField
				label={ __( 'Tags', 'cliezoo' ) }
				description={ __( 'Separate them with commas.', 'cliezoo' ) }
				value={ typed }
				onChange={ setTyped }
			/>
		</Dialog>
	);
}
