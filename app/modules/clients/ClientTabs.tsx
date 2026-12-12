/**
 * Three tabs on a client's page: what the company can open, how its people
 * hear about things, and everything kept for it.
 */
import { Suspense, lazy } from 'react';
import { __ } from '@wordpress/i18n';
import { api, useList, useQueryClient, type ApiError } from '@cliezoo/data';
import { EmptyState, ErrorState, Select, Skeleton, toast } from '@cliezoo/ui';
import { AccessList } from '../../packages/app/access/AccessList';

const Library = lazy( () =>
	import( /* webpackChunkName: "files" */ '../files/Library' ).then(
		( mod ) => ( { default: mod.Library } )
	)
);

interface Props {
	record: Record< string, unknown >;
}

/**
 * Access: everything shared with this client company in particular.
 *
 * @param root0        Props.
 * @param root0.record The client.
 */
export function AccessTab( { record }: Props ) {
	return (
		<div className="space-y-3">
			<p className="text-sm text-muted">
				{ __(
					'What was shared with this company as a whole. Each of its people may see more through the projects and folders shared with them.',
					'cliezoo'
				) }
			</p>
			<AccessList kind="client" principal={ String( record.uid ) } />
		</div>
	);
}

interface ContactRow {
	uid: string;
	name: string;
	email: string;
	portal_status: string;
	notification_preset: string | null;
}

const PRESETS = (): Array< { id: string; label: string } > => [
	{ id: 'default', label: __( 'The usual', 'cliezoo' ) },
	{ id: 'everything', label: __( 'Everything by email', 'cliezoo' ) },
	{ id: 'important', label: __( 'Only what matters', 'cliezoo' ) },
	{
		id: 'messages_mentions',
		label: __( 'Messages and mentions', 'cliezoo' ),
	},
	{ id: 'nothing', label: __( 'No emails', 'cliezoo' ) },
];

/**
 * Notifications: what each of the client's people is emailed about.
 *
 * @param root0        Props.
 * @param root0.record The client.
 */
export function NotificationsTab( { record }: Props ) {
	const queries = useQueryClient();
	const contacts = useList< ContactRow >(
		'/contacts',
		{
			filter: JSON.stringify( {
				and: [
					{ field: 'client', op: 'eq', value: String( record.uid ) },
					{
						field: 'portal_status',
						op: 'in',
						value: [ 'active', 'invited' ],
					},
				],
			} ),
			sort: 'name',
		},
		{ limit: 100 }
	);
	const rows = ( contacts.data?.pages ?? [] ).flatMap(
		( page ) => page.data
	);

	const choose = async ( uid: string, preset: string ) => {
		try {
			await api.patch( `/contacts/${ uid }`, {
				notification_preset: preset,
			} );
			await queries.invalidateQueries( { queryKey: [ 'contacts' ] } );
			toast.success( __( 'Saved.', 'cliezoo' ) );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	if ( contacts.isPending ) {
		return <Skeleton className="h-32" />;
	}
	// "Nobody here signs in yet" over a client with a dozen portal users
	// is the list's failure wearing the empty state's clothes.
	if ( contacts.isError ) {
		return (
			<ErrorState
				error={ contacts.error }
				title={ __( 'Their people could not be loaded.', 'cliezoo' ) }
				onRetry={ () => contacts.refetch() }
			/>
		);
	}
	if ( ! rows.length ) {
		return (
			<EmptyState title={ __( 'Nobody here signs in yet', 'cliezoo' ) }>
				{ __(
					'Invite their people to the portal, and choose here what they are emailed about.',
					'cliezoo'
				) }
			</EmptyState>
		);
	}
	return (
		<div className="space-y-3">
			<p className="text-sm text-muted">
				{ __(
					'What each of their people is emailed about. They see everything in the portal either way, and can change this themselves.',
					'cliezoo'
				) }
			</p>
			<ul className="divide-y divide-line overflow-hidden rounded-lg border border-line bg-raised">
				{ rows.map( ( row ) => (
					<li
						key={ row.uid }
						className="flex flex-wrap items-center gap-3 px-4 py-2.5"
					>
						<span className="min-w-0 flex-1">
							<span className="block truncate text-sm font-medium text-fg">
								{ row.name }
							</span>
							<span className="block truncate text-xs text-muted">
								{ row.email }
							</span>
						</span>
						<Select
							aria-label={ __( 'Emails', 'cliezoo' ) }
							className="w-56"
							items={ PRESETS() }
							selectedKey={ row.notification_preset || 'default' }
							onSelectionChange={ ( key: unknown ) =>
								choose( row.uid, String( key ) )
							}
						/>
					</li>
				) ) }
			</ul>
		</div>
	);
}

/**
 * Resources: everything kept for this client, of every kind, with its own
 * archive and trash.
 *
 * @param root0        Props.
 * @param root0.record The client.
 */
export function ResourcesTab( { record }: Props ) {
	return (
		<Suspense fallback={ <Skeleton className="h-64" /> }>
			<Library client={ String( record.uid ) } />
		</Suspense>
	);
}

export default AccessTab;
