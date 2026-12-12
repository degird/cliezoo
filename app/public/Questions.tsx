/**
 * Questions on a document: what the client asked here, and the studio's
 * answers, in the order they were said. Asked through the same link the
 * page was opened with; the studio answers from its own screen.
 */
import { useState } from 'react';
import { __ } from '@wordpress/i18n';
import { formatDate } from '@cliezoo/data';

export type Said = {
	at: string;
	from: 'client' | 'studio';
	name: string;
	text: string;
};

export function Questions( {
	said,
	onAsk,
}: {
	said: Said[];
	onAsk: ( question: string ) => Promise< Said[] >;
} ) {
	const [ list, setList ] = useState< Said[] >( said );
	const [ question, setQuestion ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ problem, setProblem ] = useState( '' );

	return (
		<section
			aria-labelledby="cz-questions"
			className="cz-no-print mt-8 border-t border-line pt-4"
		>
			<h2 id="cz-questions" className="text-sm font-semibold text-fg">
				{ __( 'Questions', 'cliezoo' ) }
			</h2>
			{ !! list.length && (
				<ol className="mt-3 flex flex-col gap-3">
					{ list.map( ( one, at ) => (
						<li
							key={ at }
							className={
								'rounded-lg p-3 text-sm ' +
								( 'studio' === one.from
									? 'ms-6 bg-sunken'
									: 'me-6 border border-line' )
							}
						>
							<p className="text-xs text-muted">
								{ one.name ||
									( 'studio' === one.from
										? __( 'The studio', 'cliezoo' )
										: __( 'You', 'cliezoo' ) ) }
								{ ' · ' }
								{ formatDate( one.at ) }
							</p>
							<p className="mt-1 whitespace-pre-line text-fg">
								{ one.text }
							</p>
						</li>
					) ) }
				</ol>
			) }
			<form
				className="mt-3"
				onSubmit={ async ( event ) => {
					event.preventDefault();
					setBusy( true );
					setProblem( '' );
					try {
						setList( await onAsk( question ) );
						setQuestion( '' );
					} catch ( failure ) {
						setProblem( ( failure as Error ).message );
					} finally {
						setBusy( false );
					}
				} }
			>
				<label
					htmlFor="cz-question"
					className="text-sm font-medium text-fg"
				>
					{ __( 'Ask about anything here', 'cliezoo' ) }
				</label>
				<textarea
					id="cz-question"
					rows={ 3 }
					maxLength={ 2000 }
					value={ question }
					onChange={ ( event ) => setQuestion( event.target.value ) }
					className="mt-1 w-full rounded border border-line-strong bg-surface px-3 py-2 text-sm text-fg"
				/>
				{ !! problem && (
					<p className="mt-1 text-sm text-danger" role="alert">
						{ problem }
					</p>
				) }
				<button
					type="submit"
					disabled={ busy || question.trim().length < 2 }
					className="mt-2 rounded border border-line px-3 py-1.5 text-sm font-medium text-fg hover:bg-sunken disabled:opacity-50"
				>
					{ __( 'Send the question', 'cliezoo' ) }
				</button>
			</form>
		</section>
	);
}
