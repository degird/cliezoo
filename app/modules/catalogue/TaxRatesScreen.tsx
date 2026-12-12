/**
 * The tax library.
 *
 * ClientManager taxes a quote with a percentage and the invoice that comes
 * from it with a fixed amount, so the same job is taxed two ways depending
 * on which document it lands on. There is one library here and every
 * document reads it.
 *
 * A rate is never edited when the law changes. It is given an end and
 * another is started, because the invoices sent under the old one were not
 * wrong — and a document already finalised keeps its own snapshot besides.
 */
import { Suspense, useState } from 'react';
import { __ } from '@wordpress/i18n';
import { Percent, Plus } from 'lucide-react';
import { Button, Dialog, EmptyState, Skeleton } from '@cliezoo/ui';
import EntityList from '../../packages/app/list/EntityList';
import { RecordForm } from '../../packages/app/form/RecordForm';
import { PageHeader } from '../../shell/Page';
import { CatalogueTabs } from './CatalogueTabs';

const SECTIONS = () => [
	{
		title: __( 'The rate', 'cliezoo' ),
		fields: [ 'name', 'rate', 'region' ],
	},
	{
		title: __( 'How it is worked out', 'cliezoo' ),
		fields: [ 'inclusive', 'compound', 'is_default' ],
	},
	{
		title: __( 'When it applies', 'cliezoo' ),
		fields: [ 'starts_on', 'ends_on' ],
	},
];

export default function TaxRatesScreen() {
	const [ adding, setAdding ] = useState( false );

	return (
		<>
			<PageHeader
				title={ __( 'Tax rates', 'cliezoo' ) }
				actions={
					<Button
						variant="primary"
						icon={ <Plus size={ 16 } aria-hidden="true" /> }
						onPress={ () => setAdding( true ) }
					>
						{ __( 'New rate', 'cliezoo' ) }
					</Button>
				}
			>
				<div className="pb-3">
					<CatalogueTabs here="tax-rates" />
				</div>
			</PageHeader>
			<Suspense fallback={ <Skeleton className="m-4 h-64" /> }>
				<EntityList
					entity="tax_rates"
					label={ __( 'Tax rates', 'cliezoo' ) }
					columns={ [
						'name',
						'rate',
						'region',
						'inclusive',
						'compound',
						'starts_on',
						'ends_on',
					] }
					empty={
						<EmptyState
							icon={ <Percent size={ 22 } aria-hidden="true" /> }
							title={ __( 'No tax rates yet', 'cliezoo' ) }
							actions={
								<Button
									variant="primary"
									onPress={ () => setAdding( true ) }
								>
									{ __( 'Add a rate', 'cliezoo' ) }
								</Button>
							}
						>
							{ __(
								'One library every quote and invoice reads, so the same job is taxed the same way whichever document it lands on.',
								'cliezoo'
							) }
						</EmptyState>
					}
				/>
			</Suspense>

			<Dialog
				isOpen={ adding }
				onOpenChange={ ( open: boolean ) =>
					! open && setAdding( false )
				}
				title={ __( 'New tax rate', 'cliezoo' ) }
			>
				<RecordForm
					entity="tax_rates"
					sections={ SECTIONS() }
					submitLabel={ __( 'Add it', 'cliezoo' ) }
					onCancel={ () => setAdding( false ) }
					onSaved={ () => setAdding( false ) }
				/>
			</Dialog>
		</>
	);
}
