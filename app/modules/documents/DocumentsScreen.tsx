/**
 * Quotes, proposals and contracts in one list, because they are one thing.
 *
 * The kind is a column rather than three screens: a studio looking for "the
 * thing we sent Bluedot in March" does not remember which of the three it
 * was, and three lists means looking three times.
 */
import { Suspense, useState } from 'react';
import { __ } from '@wordpress/i18n';
import { FileText, LayoutTemplate, Plus } from 'lucide-react';
import {
	Button,
	Dialog,
	EmptyState,
	Menu,
	MenuItem,
	MenuTrigger,
	Skeleton,
} from '@cliezoo/ui';
import EntityList from '../../packages/app/list/EntityList';
import { RecordForm } from '../../packages/app/form/RecordForm';
import { PageHeader } from '../../shell/Page';
import { Slot } from '../../packages/app/slot';
import { useCreating } from '../../packages/app/useAskedToCreate';
import { TemplatePicker } from './TemplatePicker';
import { FileSignedButton } from './FileSigned';

/**
 * What a document promises about time and money up front: a date it is
 * delivered by, or a turnaround in working days that becomes one when it is
 * accepted, and a deposit. None of the three had anywhere to be set, so a
 * deposit invoice could only be asked of a document made through the API.
 * A contract's timing is its term, so it is asked only the deposit.
 *
 * @param kind The document's kind.
 */
export const PROMISES = ( kind: string ) => [
	// What sort it is, from the workspace's own list, for a proposal and a
	// contract (Settings → Lists).
	...( 'proposal' === kind || 'contract' === kind
		? [
				{
					fields: [
						'proposal' === kind ? 'proposal_type' : 'contract_type',
					],
				},
			]
		: [] ),
	{
		title: __( 'What it promises', 'cliezoo' ),
		fields:
			'contract' === kind
				? [ 'deposit_percent', 'deposit_amount', 'deposit_upfront' ]
				: [
						'delivery_on',
						'turnaround_days',
						'deposit_percent',
						'deposit_amount',
						'deposit_upfront',
					],
		description: __(
			'A turnaround is counted in working days from the day it is accepted, skipping the weekend and the holidays set in Localization.',
			'cliezoo'
		),
	},
];

/**
 * What starting one asks for.
 * @param kind
 */
const NEW_DOCUMENT = ( kind: string ) => [
	{
		fields: [ 'name', 'client', 'contact', 'deal' ],
	},
	{
		title: __( 'In what', 'cliezoo' ),
		fields: [ 'currency', 'language', 'expires_on' ],
		description:
			'quote' === kind
				? __(
						'A quote with no end is a price you no longer charge, still being agreed to.',
						'cliezoo'
					)
				: undefined,
	},
	...PROMISES( kind ),
	{
		title: __( 'Anything else', 'cliezoo' ),
		fields: [ 'owner', 'approval_needed', 'show_accept' ],
	},
];

const KINDS = () => [
	{ id: 'quote', label: __( 'Quote', 'cliezoo' ) },
	{ id: 'proposal', label: __( 'Proposal', 'cliezoo' ) },
	{ id: 'contract', label: __( 'Contract', 'cliezoo' ) },
	{ id: 'sow', label: __( 'Statement of work', 'cliezoo' ) },
];

export default function DocumentsScreen() {
	const [ adding, setAdding ] = useCreating( true, false );
	// Which kind to start, when the address says ("New proposal" from the
	// palette opens the form as a proposal, not as a quote to be changed).
	const [ kind, setKind ] = useState( () => {
		const asked =
			new URLSearchParams( window.location.search ).get( 'kind' ) ?? '';
		return [ 'quote', 'proposal', 'contract' ].includes( asked )
			? asked
			: 'quote';
	} );
	const [ picking, setPicking ] = useState( false );

	return (
		<>
			<PageHeader
				title={ __( 'Documents', 'cliezoo' ) }
				actions={
					<>
						<Slot name="documents.toolbar" variant="chip" />
						<Slot name="document.create-options" variant="chip" />
						<Slot name="contract.create-options" variant="chip" />
						<FileSignedButton />
						<Button
							icon={
								<LayoutTemplate
									size={ 16 }
									aria-hidden="true"
								/>
							}
							onPress={ () => setPicking( true ) }
						>
							{ __( 'Start from a template', 'cliezoo' ) }
						</Button>
						<MenuTrigger>
							<Button
								variant="primary"
								icon={ <Plus size={ 16 } aria-hidden="true" /> }
							>
								{ __( 'New', 'cliezoo' ) }
							</Button>
							<Menu
								onAction={ ( key: unknown ) => {
									setKind( String( key ) );
									setAdding( true );
								} }
							>
								{ KINDS().map( ( one ) => (
									<MenuItem key={ one.id } id={ one.id }>
										{ one.label }
									</MenuItem>
								) ) }
							</Menu>
						</MenuTrigger>
					</>
				}
			/>

			<Suspense fallback={ <Skeleton className="m-4 h-64" /> }>
				<EntityList
					entity="documents"
					label={ __( 'Documents', 'cliezoo' ) }
					columns={ [
						'number',
						'kind',
						'name',
						'client',
						'status',
						'value',
						'expires_on',
						'sent_at',
						'owner',
					] }
					rowHref={ ( row: { uid: string } ) =>
						`/documents/${ row.uid }`
					}
					empty={
						<EmptyState
							icon={ <FileText size={ 22 } aria-hidden="true" /> }
							title={ __( 'Nothing sent yet', 'cliezoo' ) }
							actions={
								<>
									<Button
										variant="primary"
										onPress={ () => {
											setKind( 'quote' );
											setAdding( true );
										} }
									>
										{ __( 'Write a quote', 'cliezoo' ) }
									</Button>
									<Button
										onPress={ () => setPicking( true ) }
									>
										{ __(
											'Start from a template',
											'cliezoo'
										) }
									</Button>
								</>
							}
						>
							{ __(
								'Quotes, proposals, contracts and statements of work are one engine here: the same blocks, the same variables, the same link for the client to read and answer.',
								'cliezoo'
							) }
						</EmptyState>
					}
				/>
			</Suspense>

			<TemplatePicker isOpen={ picking } onOpenChange={ setPicking } />

			<Dialog
				isOpen={ adding }
				onOpenChange={ ( open: boolean ) =>
					! open && setAdding( false )
				}
				size="lg"
				title={
					KINDS().find( ( one ) => one.id === kind )?.label ??
					__( 'New document', 'cliezoo' )
				}
			>
				<RecordForm
					entity="documents"
					sections={ NEW_DOCUMENT( kind ) }
					fixed={ { kind } }
					submitLabel={ __( 'Start writing it', 'cliezoo' ) }
					onCancel={ () => setAdding( false ) }
					onSaved={ () => setAdding( false ) }
				/>
			</Dialog>
		</>
	);
}
