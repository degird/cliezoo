/**
 * What the client asked on the document's page, and the studio's answers —
 * the list the client sees, answered from here.
 */
import { useState } from 'react';
import { __ } from '@wordpress/i18n';
import {
	api,
	formatDate,
	useQuery,
	useQueryClient,
	type ApiError,
} from '@cliezoo/data';
import { Button, Skeleton, TextField, toast } from '@cliezoo/ui';

type Said = {
	at: string;
	from: 'client' | 'studio';
	name: string;
	text: string;
};

export function QuestionsPanel( { uid }: { uid: string } ) {
	const client = useQueryClient();
	const key = [ 'documents', uid, 'questions' ];
	const said = useQuery< Said[] >( {
		queryKey: key,
		queryFn: async () =>
			( await api.get< Said[] >( `/documents/${ uid }/questions` ) ).data,
	} );
	const [ answer, setAnswer ] = useState( '' );
	const [ busy, setBusy ] = useState( false );

	if ( said.isPending ) {
		return <Skeleton className="h-16" />;
	}
	const list = said.data ?? [];

	return (
		<section
			aria-label={ __( 'Questions from the client', 'cliezoo' ) }
			className="cz-no-print rounded-lg border border-line bg-surface p-4"
		>
			<h2 className="mb-2 text-sm font-semibold text-fg">
				{ __( 'Questions from the client', 'cliezoo' ) }
			</h2>
			{ ! list.length && (
				<p className="text-xs text-muted">
					{ __(
						'Nothing asked yet. The client can ask from the page you sent, and you answer here; both show on that page.',
						'cliezoo'
					) }
				</p>
			) }
			<ol className="flex flex-col gap-2">
				{ list.map( ( one, at ) => (
					<li
						key={ at }
						className={
							'rounded p-2 text-sm ' +
							( 'studio' === one.from
								? 'ms-4 bg-sunken'
								: 'border border-line' )
						}
					>
						<p className="text-xs text-muted">
							{ one.name ||
								( 'client' === one.from
									? __( 'The client', 'cliezoo' )
									: __( 'You', 'cliezoo' ) ) }
							{ ' · ' }
							{ formatDate( one.at ) }
						</p>
						<p className="whitespace-pre-line text-fg">
							{ one.text }
						</p>
					</li>
				) ) }
			</ol>
			{ !! list.length && (
				<div className="mt-3 flex flex-col gap-2">
					<TextField
						label={ __( 'Your answer', 'cliezoo' ) }
						value={ answer }
						onChange={ setAnswer }
						description={ __(
							'Shown to the client on the document’s page.',
							'cliezoo'
						) }
					/>
					<Button
						size="sm"
						variant="primary"
						isPending={ busy }
						isDisabled={ ! answer.trim() }
						onPress={ async () => {
							setBusy( true );
							try {
								const { data } = await api.post< Said[] >(
									`/documents/${ uid }/questions`,
									{ text: answer }
								);
								client.setQueryData( key, data );
								setAnswer( '' );
							} catch ( error ) {
								toast.error( ( error as ApiError ).message );
							} finally {
								setBusy( false );
							}
						} }
					>
						{ __( 'Send the answer', 'cliezoo' ) }
					</Button>
				</div>
			) }
		</section>
	);
}
