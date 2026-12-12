/**
 * The embeds of a client or a project, each on a tab of its own — the
 * sheet the team keeps numbers in, the Figma file, the booking calendar.
 */
import { lazy, Suspense, useState } from 'react';
import { __ } from '@wordpress/i18n';
import { Plus, Settings2 } from 'lucide-react';
import { api, can, getBoot, useQuery } from '@cliezoo/data';
import {
	Button,
	EmptyState,
	ErrorState,
	Skeleton,
	Tab,
	TabList,
	TabPanel,
	Tabs,
} from '@cliezoo/ui';
import type { EmbedFile } from './bits';
// Adding an embed is a deliberate, occasional act, so the dialog
// arrives when it is asked for rather than with every screen.
const EmbedDialog = lazy( () =>
	import( /* webpackChunkName: "embed-dialog" */ './EmbedDialog' ).then(
		( m ) => ( {
			default: m.EmbedDialog,
		} )
	)
);
import { EmbedFrame } from './EmbedFrame';

/**
 * The embeds a list asks for.
 *
 * @param clauses Filter clauses beside "is an embed".
 * @param key     Query key.
 */
export function useEmbeds( clauses: unknown[], key: unknown[] ) {
	return useQuery( {
		queryKey: [ 'embeds', ...key ],
		queryFn: async () =>
			(
				await api.get< EmbedFile[] >( '/files', {
					limit: 100,
					sort: 'name',
					filter: JSON.stringify( {
						and: [
							{ field: 'kind', op: 'eq', value: 'embed' },
							...clauses,
						],
					} ),
				} )
			).data,
	} );
}

export default function EmbedsTab( {
	type,
	record,
}: {
	type: string;
	record: Record< string, unknown >;
} ) {
	const uid = String( record.uid );
	const key = 'projects' === type ? 'project' : 'client';
	const user = getBoot().user;
	const writer = 'staff' === user?.kind && can.write( user );
	const [ adding, setAdding ] = useState( false );
	const [ editing, setEditing ] = useState< EmbedFile | null >( null );
	const embeds = useEmbeds(
		[
			{ field: key, op: 'eq', value: uid },
			{ field: 'show_as_tab', op: 'eq', value: true },
		],
		[ 'tabs', type, uid ]
	);

	return (
		<div className="space-y-3">
			{ writer && (
				<div className="flex justify-end">
					<Button
						size="sm"
						variant="primary"
						icon={ <Plus size={ 14 } aria-hidden="true" /> }
						onPress={ () => setAdding( true ) }
					>
						{ __( 'Add an embed', 'cliezoo' ) }
					</Button>
				</div>
			) }
			{ embeds.isPending && <Skeleton className="h-64" /> }
			{ embeds.isError && (
				<ErrorState
					error={ embeds.error }
					onRetry={ () => embeds.refetch() }
				/>
			) }
			{ embeds.isSuccess && ! embeds.data.length && (
				<EmptyState title={ __( 'No embeds here yet', 'cliezoo' ) }>
					{ writer
						? __(
								'Keep a Google Sheet, a Figma file or a booking page here, where the work is.',
								'cliezoo'
							)
						: null }
				</EmptyState>
			) }
			{ !! embeds.data?.length && (
				<Tabs>
					<TabList
						aria-label={ __( 'Embeds', 'cliezoo' ) }
						className="flex flex-wrap gap-1 border-b border-line"
					>
						{ embeds.data.map( ( one ) => (
							<Tab
								key={ one.uid }
								id={ one.uid }
								className="cursor-pointer rounded-t-md px-3 py-1.5 text-sm text-muted outline-none data-[selected]:border-b-2 data-[selected]:border-accent data-[selected]:text-fg data-[focus-visible]:ring-2 data-[focus-visible]:ring-accent"
							>
								{ one.name }
							</Tab>
						) ) }
					</TabList>
					{ embeds.data.map( ( one ) => (
						<TabPanel
							key={ one.uid }
							id={ one.uid }
							className="space-y-2 pt-3"
						>
							{ writer && (
								<div className="flex justify-end">
									<Button
										size="sm"
										variant="ghost"
										icon={
											<Settings2
												size={ 14 }
												aria-hidden="true"
											/>
										}
										onPress={ () => setEditing( one ) }
									>
										{ __( 'Settings', 'cliezoo' ) }
									</Button>
								</div>
							) }
							{ !! one.description && (
								<p className="text-sm text-muted">
									{ one.description }
								</p>
							) }
							<EmbedFrame file={ one } />
						</TabPanel>
					) ) }
				</Tabs>
			) }
			{ writer && (
				<Suspense fallback={ null }>
					<EmbedDialog
						key={ adding ? 'open' : 'shut' }
						isOpen={ adding }
						onOpenChange={ setAdding }
						place={ { [ key ]: uid } }
						startAsTab
					/>
				</Suspense>
			) }
			{ writer && editing && (
				<Suspense fallback={ null }>
					<EmbedDialog
						key={ editing.uid }
						isOpen
						onOpenChange={ () => setEditing( null ) }
						editing={ editing }
					/>
				</Suspense>
			) }
		</div>
	);
}
