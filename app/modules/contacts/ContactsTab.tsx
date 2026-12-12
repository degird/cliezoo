/**
 * The people at one client, on the client's own page.
 */
import { lazy, Suspense, useState } from 'react';
import { __ } from '@wordpress/i18n';
import { Plus, Upload } from 'lucide-react';
import { api, useQuery, useQueryClient } from '@cliezoo/data';
import {
	Avatar,
	Badge,
	Button,
	Dialog,
	EmptyState,
	ErrorState,
	Skeleton,
	toast,
} from '@cliezoo/ui';
import { RouterLink } from '../../packages/app';
import { RecordForm } from '../../packages/app/form/RecordForm';
const ImportDialog = lazy( () =>
	import(
		/* webpackChunkName: "import-dialog" */ '../../packages/app/import/ImportDialog'
	).then( ( m ) => ( {
		default: m.ImportDialog,
	} ) )
);

type Contact = Record< string, unknown > & {
	uid: string;
	name: string;
	email?: string;
};

const PORTAL = (): Record< string, string > => ( {
	invited: __( 'Invited', 'cliezoo' ),
	active: __( 'Signed up', 'cliezoo' ),
	deactivated: __( 'Switched off', 'cliezoo' ),
	client_off: __( 'Off with the client', 'cliezoo' ),
} );

export function ContactsTab( {
	record,
}: {
	record: Record< string, unknown >;
} ) {
	const client = String( record.uid );
	const queries = useQueryClient();
	const [ adding, setAdding ] = useState( false );
	const [ importing, setImporting ] = useState( false );

	const contacts = useQuery( {
		queryKey: [ 'contacts', 'of', client ],
		queryFn: async () =>
			(
				await api.get< Contact[] >( '/contacts', {
					filter: JSON.stringify( {
						and: [ { field: 'client', op: 'eq', value: client } ],
					} ),
					sort: 'name',
					limit: 100,
				} )
			).data,
	} );

	const refresh = () =>
		queries.invalidateQueries( { queryKey: [ 'contacts' ] } );

	const rows = contacts.data ?? [];
	const portal = PORTAL();

	return (
		<div className="space-y-4">
			<div className="flex items-center justify-between gap-3">
				<p className="text-sm text-muted">
					{ __(
						'Anyone here can be given a way into the portal.',
						'cliezoo'
					) }
				</p>
				<div className="flex gap-2">
					<Button
						icon={ <Upload size={ 15 } aria-hidden="true" /> }
						onPress={ () => setImporting( true ) }
					>
						{ __( 'Import', 'cliezoo' ) }
					</Button>
					<Button
						icon={ <Plus size={ 15 } aria-hidden="true" /> }
						onPress={ () => setAdding( true ) }
					>
						{ __( 'Add someone', 'cliezoo' ) }
					</Button>
				</div>
			</div>

			{ contacts.isPending && <Skeleton className="h-32" /> }
			{ contacts.isError && (
				<ErrorState
					error={ contacts.error }
					onRetry={ () => contacts.refetch() }
				/>
			) }
			{ ! contacts.isPending && ! contacts.isError && ! rows.length && (
				<EmptyState title={ __( 'Nobody here yet', 'cliezoo' ) }>
					{ __(
						'Add the people you actually talk to. You can invite them to the portal now or later.',
						'cliezoo'
					) }
				</EmptyState>
			) }

			{ rows.length > 0 && (
				<ul className="divide-y divide-line overflow-hidden rounded-lg border border-line bg-raised">
					{ rows.map( ( contact ) => (
						<li
							key={ contact.uid }
							className="flex flex-wrap items-center gap-3 px-4 py-3"
						>
							<Avatar name={ contact.name } size="sm" />
							<div className="min-w-0 flex-1">
								<p className="flex flex-wrap items-center gap-2">
									<RouterLink
										to={ `/contacts/${ contact.uid }` }
										className="font-medium text-fg hover:underline"
									>
										{ contact.name }
									</RouterLink>
									{ !! contact.is_primary && (
										<Badge tone="accent">
											{ __( 'Primary', 'cliezoo' ) }
										</Badge>
									) }
									{ !! contact.is_billing && (
										<Badge tone="neutral">
											{ __( 'Billing', 'cliezoo' ) }
										</Badge>
									) }
								</p>
								<p className="text-sm text-muted">
									{ [
										String( contact.title ?? '' ),
										String( contact.email ?? '' ),
									]
										.filter( Boolean )
										.join( ' · ' ) }
								</p>
							</div>
							{ !! portal[ String( contact.portal_status ) ] && (
								<Badge
									tone={
										'active' === contact.portal_status
											? 'success'
											: 'neutral'
									}
								>
									{
										portal[
											String( contact.portal_status )
										]
									}
								</Badge>
							) }
						</li>
					) ) }
				</ul>
			) }

			<Dialog
				isOpen={ adding }
				onOpenChange={ setAdding }
				size="lg"
				title={ __( 'Add someone at this client', 'cliezoo' ) }
			>
				<RecordForm
					entity="contacts"
					fixed={ { client } }
					sections={ [
						{
							fields: [
								'name',
								'email',
								'phone',
								'title',
								'role',
							],
						},
						{
							title: __( 'What they are here', 'cliezoo' ),
							fields: [
								'is_primary',
								'is_billing',
								'is_technical',
								'is_decision_maker',
							],
						},
					] }
					submitLabel={ __( 'Add contact', 'cliezoo' ) }
					onCancel={ () => setAdding( false ) }
					onSaved={ async () => {
						setAdding( false );
						await refresh();
						toast.success( __( 'Contact added.', 'cliezoo' ) );
					} }
				/>
			</Dialog>

			<Suspense fallback={ null }>
				{ importing && (
					<ImportDialog
						entity="contacts"
						label={ __( 'Contacts', 'cliezoo' ) }
						onClose={ () => setImporting( false ) }
						onDone={ () => refresh() }
					/>
				) }
			</Suspense>
		</div>
	);
}

export default ContactsTab;
