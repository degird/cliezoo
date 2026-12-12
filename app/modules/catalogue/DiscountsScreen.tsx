/**
 * The discount library.
 *
 * Named discounts, so "Launch offer" means the same thing on every
 * document rather than being re-typed as a number somebody has to
 * remember. A discount can come off one line or off the whole document,
 * and it never takes a total below nothing — money owed back is a credit
 * note, which is a different thing with its own paperwork.
 */
import { Suspense, useState } from 'react';
import { __ } from '@wordpress/i18n';
import { BadgePercent, Plus } from 'lucide-react';
import { Button, Dialog, EmptyState, Skeleton } from '@cliezoo/ui';
import EntityList from '../../packages/app/list/EntityList';
import { RecordForm } from '../../packages/app/form/RecordForm';
import { PageHeader } from '../../shell/Page';
import { CatalogueTabs } from './CatalogueTabs';

const SECTIONS = () => [
	{
		title: __( 'What comes off', 'cliezoo' ),
		fields: [ 'name', 'type', 'value', 'currency', 'scope' ],
	},
	{
		title: __( 'When it applies', 'cliezoo' ),
		fields: [ 'starts_on', 'ends_on', 'status' ],
	},
];

export default function DiscountsScreen() {
	const [ adding, setAdding ] = useState( false );

	return (
		<>
			<PageHeader
				title={ __( 'Discounts', 'cliezoo' ) }
				actions={
					<Button
						variant="primary"
						icon={ <Plus size={ 16 } aria-hidden="true" /> }
						onPress={ () => setAdding( true ) }
					>
						{ __( 'New discount', 'cliezoo' ) }
					</Button>
				}
			>
				<div className="pb-3">
					<CatalogueTabs here="discounts" />
				</div>
			</PageHeader>
			<Suspense fallback={ <Skeleton className="m-4 h-64" /> }>
				<EntityList
					entity="discounts"
					label={ __( 'Discounts', 'cliezoo' ) }
					columns={ [
						'name',
						'type',
						'value',
						'scope',
						'starts_on',
						'ends_on',
						'status',
					] }
					empty={
						<EmptyState
							icon={
								<BadgePercent size={ 22 } aria-hidden="true" />
							}
							title={ __( 'No discounts yet', 'cliezoo' ) }
							actions={
								<Button
									variant="primary"
									onPress={ () => setAdding( true ) }
								>
									{ __( 'Add a discount', 'cliezoo' ) }
								</Button>
							}
						>
							{ __(
								'A named discount means the same thing on every document, rather than a number somebody has to remember.',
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
				title={ __( 'New discount', 'cliezoo' ) }
			>
				<RecordForm
					entity="discounts"
					sections={ SECTIONS() }
					submitLabel={ __( 'Add it', 'cliezoo' ) }
					onCancel={ () => setAdding( false ) }
					onSaved={ () => setAdding( false ) }
				/>
			</Dialog>
		</>
	);
}
