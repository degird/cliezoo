/**
 * The "…" that shows on a card when the pointer or the keyboard is on it:
 * the few things done to a card without opening it.
 */
import { __, sprintf } from '@wordpress/i18n';
import { MoreHorizontal } from 'lucide-react';
import { api, type ApiError } from '@cliezoo/data';
import { IconButton, Menu, MenuItem, MenuTrigger, toast } from '@cliezoo/ui';
import type { TaskRow } from './TaskCard';
import { copyText } from '../../packages/app/copy';
import { appHref } from '../../packages/app/router';

export function TaskCardMenu( {
	task,
	onOpen,
	onChanged,
}: {
	task: TaskRow;
	onOpen: ( uid: string ) => void;
	onChanged: () => void;
} ) {
	const done = !! task.completed_at;

	const run = async ( work: Promise< unknown >, said: string ) => {
		try {
			await work;
			onChanged();
			toast.success( said );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	return (
		<MenuTrigger>
			<IconButton
				size="sm"
				variant="ghost"
				// A tablet has no hover, and a tap is not one: without
				// this the card's menu is invisible and unreachable.
				className="opacity-0 focus-visible:opacity-100 group-hover:opacity-100 [@media(hover:none)]:opacity-100"
				label={ sprintf(
					/* translators: %s: a task title. */
					__( 'More for %s', 'cliezoo' ),
					task.title
				) }
				icon={ <MoreHorizontal size={ 14 } aria-hidden="true" /> }
			/>
			<Menu
				onAction={ ( key ) => {
					if ( 'open' === key ) {
						onOpen( task.uid );
					} else if ( 'finish' === key ) {
						run(
							api.post( `/tasks/${ task.uid }/complete`, {
								done: ! done,
							} ),
							done
								? __( 'Reopened.', 'cliezoo' )
								: __( 'Finished.', 'cliezoo' )
						);
					} else if ( 'link' === key ) {
						copyText(
							appHref(
								task.board?.uid
									? `/boards/${ task.board.uid }?task=${ task.uid }`
									: `/tasks?task=${ task.uid }`
							)
						);
					} else if ( 'duplicate' === key ) {
						run(
							api.post( `/tasks/${ task.uid }/duplicate` ),
							__( 'Copied.', 'cliezoo' )
						);
					} else if ( 'archive' === key ) {
						run(
							api.post( `/tasks/${ task.uid }/archive` ),
							__( 'Archived.', 'cliezoo' )
						);
					}
				} }
			>
				<MenuItem id="open">{ __( 'Open', 'cliezoo' ) }</MenuItem>
				<MenuItem id="finish">
					{ done
						? __( 'Reopen it', 'cliezoo' )
						: __( 'Finish it', 'cliezoo' ) }
				</MenuItem>
				<MenuItem id="link">{ __( 'Copy link', 'cliezoo' ) }</MenuItem>
				<MenuItem id="duplicate">
					{ __( 'Make a copy', 'cliezoo' ) }
				</MenuItem>
				<MenuItem id="archive">{ __( 'Archive', 'cliezoo' ) }</MenuItem>
			</Menu>
		</MenuTrigger>
	);
}
