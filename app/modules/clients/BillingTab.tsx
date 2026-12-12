/**
 * A client's billing profiles: who the invoice is addressed to, and on what
 * terms. There can be more than one, because one company often pays through
 * two entities.
 */
import { useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Pencil, Plus, Trash2 } from 'lucide-react';
import { api, useQuery, useQueryClient, type ApiError } from '@cliezoo/data';
import {
	Badge,
	Button,
	ConfirmDialog,
	Dialog,
	EmptyState,
	ErrorState,
	IconButton,
	Skeleton,
	toast,
} from '@cliezoo/ui';
import { RecordForm } from '../../packages/app/form/RecordForm';
import { oneLine } from './LocationsPanel';

type Profile = Record< string, unknown > & {
	uid: string;
	name: string;
	is_default?: boolean;
};

const SECTIONS = () => [
	{
		title: __( 'Who the invoice is for', 'cliezoo' ),
		fields: [ 'name', 'bill_to', 'business_name', 'tax_number' ],
	},
	{
		title: __( 'Where it goes', 'cliezoo' ),
		fields: [
			'email',
			'phone',
			'street',
			'street2',
			'city',
			'region',
			'postal_code',
			'country',
		],
	},
	{
		title: __( 'Terms', 'cliezoo' ),
		fields: [
			'currency',
			'payment_terms',
			'tax_rate',
			'language',
			'is_default',
		],
	},
];

export function BillingTab( {
	record,
}: {
	record: Record< string, unknown >;
} ) {
	const client = String( record.uid );
	const queries = useQueryClient();
	const [ editing, setEditing ] = useState< Profile | null | 'new' >( null );

	const profiles = useQuery( {
		queryKey: [ 'billing_profiles', client ],
		queryFn: async () =>
			(
				await api.get< Profile[] >( '/billing_profiles', {
					filter: JSON.stringify( {
						and: [ { field: 'client', op: 'eq', value: client } ],
					} ),
					limit: 50,
				} )
			).data,
	} );

	const refresh = () =>
		queries.invalidateQueries( {
			queryKey: [ 'billing_profiles', client ],
		} );

	const [ removing, setRemoving ] = useState< Profile | null >( null );

	const remove = async ( profile: Profile ) => {
		try {
			await api.delete( `/billing_profiles/${ profile.uid }` );
			await refresh();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	const rows = profiles.data ?? [];

	return (
		<div className="space-y-4">
			<div className="flex items-center justify-between gap-3">
				<p className="text-sm text-muted">
					{ __(
						'New quotes and invoices for this client start from the default profile.',
						'cliezoo'
					) }
				</p>
				<Button
					icon={ <Plus size={ 15 } aria-hidden="true" /> }
					onPress={ () => setEditing( 'new' ) }
				>
					{ __( 'Add profile', 'cliezoo' ) }
				</Button>
			</div>

			{ profiles.isPending && <Skeleton className="h-32" /> }
			{ profiles.isError && (
				<ErrorState
					error={ profiles.error }
					onRetry={ () => profiles.refetch() }
				/>
			) }
			{ ! profiles.isPending && ! profiles.isError && ! rows.length && (
				<EmptyState title={ __( 'No billing profile yet', 'cliezoo' ) }>
					{ __(
						'Add one and invoices will know who to address and on what terms.',
						'cliezoo'
					) }
				</EmptyState>
			) }

			<ul className="grid gap-3 sm:grid-cols-2">
				{ rows.map( ( profile ) => (
					<li
						key={ profile.uid }
						className="group rounded-lg border border-line bg-raised p-4"
					>
						<div className="flex items-start gap-2">
							<div className="min-w-0 flex-1">
								<p className="flex flex-wrap items-center gap-2">
									<span className="font-medium text-fg">
										{ profile.name }
									</span>
									{ profile.is_default && (
										<Badge tone="accent">
											{ __( 'Default', 'cliezoo' ) }
										</Badge>
									) }
								</p>
								<p className="mt-1 text-sm text-muted">
									{ String(
										profile.bill_to ??
											profile.business_name ??
											''
									) }
								</p>
								<p className="text-sm text-muted">
									{ oneLine( profile ) }
								</p>
								<p className="mt-1 text-xs text-subtle">
									{ [
										String( profile.currency ?? '' ),
										profile.payment_terms
											? `${ String( profile.payment_terms ) } ${ __( 'days', 'cliezoo' ) }`
											: '',
										String( profile.tax_number ?? '' ),
									]
										.filter( Boolean )
										.join( ' · ' ) }
								</p>
							</div>
							<span className="flex shrink-0 gap-0.5 opacity-0 focus-within:opacity-100 group-hover:opacity-100 [@media(hover:none)]:opacity-100">
								<IconButton
									size="sm"
									label={ __(
										'Edit this profile',
										'cliezoo'
									) }
									icon={
										<Pencil
											size={ 14 }
											aria-hidden="true"
										/>
									}
									onPress={ () => setEditing( profile ) }
								/>
								<IconButton
									size="sm"
									label={ __(
										'Delete this profile',
										'cliezoo'
									) }
									icon={
										<Trash2
											size={ 14 }
											aria-hidden="true"
										/>
									}
									onPress={ () => setRemoving( profile ) }
								/>
							</span>
						</div>
					</li>
				) ) }
			</ul>

			{ /* A billing profile carries the bill-to name, the tax number
			     and the terms, and deleting it is permanent. */ }
			<ConfirmDialog
				isOpen={ null !== removing }
				onOpenChange={ ( open ) => ! open && setRemoving( null ) }
				title={ __( 'Delete this billing profile?', 'cliezoo' ) }
				description={
					removing
						? sprintf(
								/* translators: %s: the profile's name. */
								__(
									'%s, with its address, tax number and terms, is deleted for good.',
									'cliezoo'
								),
								String( removing.name )
							)
						: undefined
				}
				onConfirm={ () => {
					if ( removing ) {
						remove( removing );
					}
					setRemoving( null );
				} }
			/>

			<Dialog
				isOpen={ null !== editing }
				onOpenChange={ ( open ) => ! open && setEditing( null ) }
				size="lg"
				title={
					'new' === editing
						? __( 'Add a billing profile', 'cliezoo' )
						: __( 'Edit billing profile', 'cliezoo' )
				}
			>
				<RecordForm
					entity="billing_profiles"
					record={ 'new' === editing ? null : editing }
					fixed={ { client } }
					sections={ SECTIONS() }
					onCancel={ () => setEditing( null ) }
					onSaved={ async () => {
						setEditing( null );
						await refresh();
					} }
				/>
			</Dialog>
		</div>
	);
}

export default BillingTab;
