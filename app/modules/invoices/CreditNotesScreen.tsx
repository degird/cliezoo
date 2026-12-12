/**
 * Credit notes: money the studio owes back.
 *
 * A client who pays too much, or an invoice cancelled after it was sent,
 * leaves the studio holding money that is not its own. Neither competitor
 * has anywhere to put it, so it ends up as a negative invoice or a note in
 * somebody's head. Here it is a document with its own number, and there
 * are exactly two things that can happen to it: it goes against a later
 * invoice, or it is paid back.
 */
import { Suspense, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { MoreHorizontal, ReceiptText } from 'lucide-react';
import {
	api,
	formatMoney,
	getBoot,
	useList,
	useQueryClient,
	type ApiError,
} from '@cliezoo/data';
import {
	Badge,
	Button,
	ConfirmDialog,
	Dialog,
	EmptyState,
	ErrorState,
	IconButton,
	Menu,
	MenuItem,
	MenuTrigger,
	Select,
	Skeleton,
	toast,
} from '@cliezoo/ui';
import EntityList, {
	type EntityListProps,
} from '../../packages/app/list/EntityList';
import { PageHeader } from '../../shell/Page';

type Row = Parameters< NonNullable< EntityListProps[ 'rowMenu' ] > >[ 0 ];

/** What a credit note's status says, and what colour it carries. */
const TONE: Record< string, 'neutral' | 'accent' | 'success' > = {
	open: 'accent',
	part_used: 'accent',
	used: 'neutral',
	refunded: 'success',
};

// A key is not a word. "part_used" is neither English nor translatable.
const SAYS = (): Record< string, string > => ( {
	open: __( 'Not used yet', 'cliezoo' ),
	part_used: __( 'Partly used', 'cliezoo' ),
	used: __( 'Used up', 'cliezoo' ),
	refunded: __( 'Refunded', 'cliezoo' ),
} );

type Invoice = {
	uid: string;
	number?: string | null;
	due_total?: { amount: number; currency: string } | null;
};

/**
 * Choosing which invoice a credit note goes against.
 *
 * Only the client's own unpaid invoices in the same currency are offered,
 * because those are the only ones the server will accept: money in one
 * currency does not settle a bill in another.
 *
 * @param root0           Props.
 * @param root0.note      The credit note, or null when the dialog is shut.
 * @param root0.onClose   Called when it should close.
 * @param root0.onApplied Called after it was put against something.
 */
function ApplyCredit( {
	note,
	onClose,
	onApplied,
}: {
	note: Row | null;
	onClose: () => void;
	onApplied: () => void;
} ) {
	const [ chosen, setChosen ] = useState( '' );
	const [ busy, setBusy ] = useState( false );

	const client = ( note?.client as { uid?: string } | null )?.uid ?? '';
	const money = note?.remaining as
		{ amount: number; currency: string } | undefined;
	const currency = money?.currency ?? '';

	const invoices = useList< Invoice >(
		'/invoices',
		{
			sort: '-issue_date',
			filter: JSON.stringify( {
				and: [
					{ field: 'client_id', op: 'eq', value: client },
					{ field: 'currency', op: 'eq', value: currency },
				],
			} ),
		},
		{ limit: 50, enabled: !! note && !! client }
	);

	const owing = ( invoices.data?.pages ?? [] )
		.flatMap( ( page ) => page.data )
		.filter( ( one ) => ( one.due_total?.amount ?? 0 ) > 0 );

	const apply = async () => {
		setBusy( true );
		try {
			const { data } = await api.post< { applied: number } >(
				`/credit_notes/${ note?.uid }/apply`,
				{ invoice: chosen }
			);
			toast.success(
				sprintf(
					/* translators: %s: an amount of money. */
					__( '%s put against it.', 'cliezoo' ),
					formatMoney( data.applied, currency )
				)
			);
			onApplied();
			onClose();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	return (
		<Dialog
			isOpen={ !! note }
			onOpenChange={ ( open: boolean ) => ! open && onClose() }
			title={ __( 'Put this against an invoice', 'cliezoo' ) }
			description={ sprintf(
				/* translators: %s: an amount of money. */
				__( '%s is left of this credit note.', 'cliezoo' ),
				formatMoney( money?.amount ?? 0, currency )
			) }
			footer={ ( close ) => (
				<>
					<Button variant="ghost" onPress={ close }>
						{ __( 'Cancel', 'cliezoo' ) }
					</Button>
					<Button
						variant="primary"
						isDisabled={ busy || ! chosen }
						onPress={ apply }
					>
						{ __( 'Put it against this', 'cliezoo' ) }
					</Button>
				</>
			) }
		>
			{ invoices.isPending && <Skeleton className="h-16" /> }
			{ invoices.isError && (
				<ErrorState
					error={ invoices.error }
					onRetry={ () => invoices.refetch() }
				/>
			) }
			{ ! invoices.isPending && ! invoices.isError && ! owing.length && (
				<p className="text-sm text-muted">
					{ __(
						'This client has nothing owing in this currency, so there is nothing to put it against. It can be refunded instead.',
						'cliezoo'
					) }
				</p>
			) }
			{ !! owing.length && (
				<Select
					label={ __( 'Which invoice', 'cliezoo' ) }
					selectedKey={ chosen }
					onSelectionChange={ ( key ) => setChosen( String( key ) ) }
					items={ owing.map( ( one ) => ( {
						id: one.uid,
						label: one.number || __( 'Invoice', 'cliezoo' ),
						description: sprintf(
							/* translators: %s: an amount of money. */
							__( '%s owing', 'cliezoo' ),
							formatMoney(
								one.due_total?.amount ?? 0,
								one.due_total?.currency || currency
							)
						),
					} ) ) }
				/>
			) }
		</Dialog>
	);
}

export default function CreditNotesScreen() {
	// A client reads this screen too, as their own record of what they are
	// owed back.
	const staff = 'client' !== getBoot().user?.kind;
	const [ applying, setApplying ] = useState< Row | null >( null );
	const [ refunding, setRefunding ] = useState< Row | null >( null );
	// Applying or refunding changes a row without going through the list,
	// so the list is told rather than redrawn: remounting it would show
	// the same cached rows again.
	const queries = useQueryClient();
	const refresh = () =>
		queries.invalidateQueries( { queryKey: [ 'credit_notes' ] } );

	const refund = async ( row: Row ) => {
		try {
			const { data } = await api.post< { refunded: number } >(
				`/credit_notes/${ row.uid }/refund`
			);
			const money = row.remaining as
				{ amount: number; currency: string } | undefined;
			toast.success(
				sprintf(
					/* translators: %s: an amount of money. */
					__( '%s refunded.', 'cliezoo' ),
					formatMoney( data.refunded, money?.currency ?? '' )
				)
			);
			refresh();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	// A credit the client does not know they have is a credit that turns
	// up in the next conversation as a disagreement about the balance.
	const tell = async ( row: Row ) => {
		try {
			await api.post( `/credit_notes/${ row.uid }/send` );
			toast.success( __( 'Sent to the client.', 'cliezoo' ) );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	const menu = ( row: Row ) => {
		const left =
			( row.remaining as { amount: number } | undefined )?.amount ?? 0;
		// A client reads their credit notes; putting one against an invoice,
		// refunding it or telling them about it is the studio's to do, and
		// offering any of them would be a button their next call refuses.
		//
		// Nothing left in it means nothing to do with it — including telling
		// the client, because an email about a credit they no longer have is
		// worse than no email. A row with nothing to do has no menu.
		if ( left <= 0 || ! staff ) {
			return null;
		}
		return (
			<MenuTrigger>
				<IconButton
					size="sm"
					label={ __( 'What to do with this', 'cliezoo' ) }
					icon={ <MoreHorizontal size={ 16 } aria-hidden="true" /> }
				/>
				<Menu
					onAction={ ( key: unknown ) => {
						if ( 'apply' === String( key ) ) {
							setApplying( row );
						}
						if ( 'refund' === String( key ) ) {
							setRefunding( row );
						}
						if ( 'tell' === String( key ) ) {
							tell( row );
						}
					} }
				>
					<MenuItem id="tell">
						{ __( 'Tell the client', 'cliezoo' ) }
					</MenuItem>
					<MenuItem id="apply">
						{ __( 'Put against an invoice', 'cliezoo' ) }
					</MenuItem>
					<MenuItem id="refund">
						{ __( 'Refund it', 'cliezoo' ) }
					</MenuItem>
				</Menu>
			</MenuTrigger>
		);
	};

	return (
		<>
			<PageHeader title={ __( 'Credit notes', 'cliezoo' ) } />
			<Suspense fallback={ <Skeleton className="m-4 h-64" /> }>
				<EntityList
					entity="credit_notes"
					label={ __( 'Credit notes', 'cliezoo' ) }
					columns={ [
						'number',
						'client',
						'amount',
						'remaining',
						'status',
						'issued_on',
						'reason',
					] }
					render={ {
						status: ( row ) => (
							<Badge
								tone={
									TONE[ String( row.status ) ] ?? 'neutral'
								}
							>
								{ SAYS()[ String( row.status ) ] ??
									String( row.status ) }
							</Badge>
						),
					} }
					rowMenu={ menu }
					empty={
						<EmptyState
							icon={
								<ReceiptText size={ 22 } aria-hidden="true" />
							}
							title={ __( 'No credit notes', 'cliezoo' ) }
						>
							{ __(
								'When a client pays more than was owed, the extra lands here as money the studio owes back — to go against a later invoice, or to be paid out.',
								'cliezoo'
							) }
						</EmptyState>
					}
				/>
			</Suspense>

			{ /* Only while it is open. Kept mounted, the invoice chosen for
			   one credit note was still chosen for the next — a different
			   client's, with the Select showing nothing and the button live
			   anyway. */ }
			{ !! applying && (
				<ApplyCredit
					note={ applying }
					onClose={ () => setApplying( null ) }
					onApplied={ refresh }
				/>
			) }

			<ConfirmDialog
				isOpen={ !! refunding }
				onOpenChange={ ( open: boolean ) =>
					! open && setRefunding( null )
				}
				tone="primary"
				title={ __( 'Refund what is left?', 'cliezoo' ) }
				description={ __(
					'This records the money leaving. Sending it is a separate act — the bank transfer or the gateway refund still has to be made.',
					'cliezoo'
				) }
				confirmLabel={ __( 'Record the refund', 'cliezoo' ) }
				onConfirm={ () => {
					if ( refunding ) {
						refund( refunding );
					}
					setRefunding( null );
				} }
			/>
		</>
	);
}
