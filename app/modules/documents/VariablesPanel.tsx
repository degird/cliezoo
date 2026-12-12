/**
 * What this document can mention, and what each name would say on it.
 *
 * Copied rather than inserted. A picker that types into whichever field it
 * guesses you meant puts {{client.name}} in the middle of a sentence you were
 * not looking at; a name you copy goes where you put it.
 */
import { __ } from '@wordpress/i18n';
import { api, useQuery } from '@cliezoo/data';
import { Button, Skeleton } from '@cliezoo/ui';
import { Copy } from 'lucide-react';
import { copyText } from '../../packages/app/copy';

type Offered = {
	variables?: Array< { path: string; label: string; says: string } >;
	about?: string;
};

/**
 * The panel.
 *
 * @param root0     Props.
 * @param root0.uid The document, so the values are this one's.
 */
export function VariablesPanel( { uid }: { uid: string } ) {
	const said = useQuery< Offered >( {
		queryKey: [ 'documents', 'variables', uid ],
		queryFn: async () =>
			( await api.get< Offered >( '/documents/variables', { uid } ) )
				.data,
	} );

	return (
		<section
			aria-label={ __( 'What it can mention', 'cliezoo' ) }
			className="cz-no-print rounded-lg border border-line bg-surface p-4"
		>
			<h2 className="mb-2 text-sm font-semibold text-fg">
				{ __( 'What it can mention', 'cliezoo' ) }
			</h2>

			{ said.isPending && <Skeleton className="h-24" /> }

			{ !! said.data && (
				<>
					<ul className="flex flex-col gap-1">
						{ ( said.data.variables ?? [] ).map( ( one ) => (
							<li
								key={ one.path }
								className="flex items-baseline justify-between gap-2 text-sm"
							>
								<span className="min-w-0">
									<code className="text-xs text-fg">
										{ `{{${ one.path }}}` }
									</code>
									<span className="ms-2 text-xs text-muted">
										{ '' === one.says
											? one.label
											: one.says }
									</span>
								</span>
								<Button
									size="sm"
									variant="ghost"
									icon={
										<Copy size={ 12 } aria-hidden="true" />
									}
									onPress={ () =>
										copyText(
											`{{${ one.path }}}`,
											__( 'Copied.', 'cliezoo' )
										)
									}
								>
									{ __( 'Copy', 'cliezoo' ) }
								</Button>
							</li>
						) ) }
					</ul>
					{ !! said.data.about && (
						<p className="mt-2 text-xs text-muted">
							{ said.data.about }
						</p>
					) }
				</>
			) }
		</section>
	);
}
