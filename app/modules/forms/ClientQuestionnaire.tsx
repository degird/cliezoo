/**
 * A questionnaire, as the client it was sent to sees it in the portal.
 *
 * Not the builder: a client has nothing to build. What they need is what it
 * is, and a way to answer it — the same page the email links to, so there
 * is one place their answers are given, however they got there.
 */
import { __, sprintf } from '@wordpress/i18n';
import { ArrowRight } from 'lucide-react';
import { api, formatDate, useQuery } from '@cliezoo/data';
import { buttonClass, ErrorState, Skeleton } from '@cliezoo/ui';
import { PageHeader } from '../../shell/Page';
import {
	QuestionnaireProgress,
	progressOf,
	type Progress,
} from './QuestionnaireProgress';

/** Where it is answered, and when their company last did. */
type Linked = { url?: string; answered_at?: string | null };

/**
 * The screen.
 *
 * @param root0        Props.
 * @param root0.uid    The questionnaire.
 * @param root0.record What the portal already read about it.
 */
export function ClientQuestionnaire( {
	uid,
	record,
}: {
	uid: string;
	record: Record< string, unknown >;
} ) {
	const link = useQuery< Linked >( {
		queryKey: [ 'forms', uid, 'link' ],
		queryFn: async () =>
			( await api.get< Linked >( `/forms/${ uid }/link` ) ).data,
	} );

	return (
		<>
			<PageHeader title={ String( record.name ?? '' ) } />
			<div className="flex max-w-2xl flex-col gap-4 p-4">
				{ !! record.intro && (
					<p className="whitespace-pre-line text-sm text-fg">
						{ String( record.intro ) }
					</p>
				) }
				{ !! record.closes_on && (
					<p className="text-sm text-muted">
						{ sprintf(
							/* translators: %s: a date. */
							__( 'Open until %s', 'cliezoo' ),
							formatDate( String( record.closes_on ) )
						) }
					</p>
				) }
				{ !! progressOf( record.progress ) && (
					<div>
						<QuestionnaireProgress
							progress={
								progressOf( record.progress ) as Progress
							}
							mine
						/>
					</div>
				) }
				{ link.isPending && <Skeleton className="h-10 w-48" /> }
				{ link.error && (
					<ErrorState
						error={ link.error }
						onRetry={ () => link.refetch() }
					/>
				) }
				{ !! link.data?.answered_at && (
					<p className="text-sm text-fg">
						{ sprintf(
							/* translators: %s: a date. */
							__(
								'Your answers came in on %s. Answering again sends a second set rather than changing those.',
								'cliezoo'
							),
							formatDate( link.data.answered_at )
						) }
					</p>
				) }
				{ link.data?.url ? (
					<div>
						<a
							href={ link.data.url }
							className={ buttonClass( 'primary' ) }
						>
							<ArrowRight size={ 15 } aria-hidden="true" />
							{ link.data.answered_at
								? __( 'Answer again', 'cliezoo' )
								: __( 'Answer the questions', 'cliezoo' ) }
						</a>
					</div>
				) : (
					! link.isPending &&
					! link.error && (
						<p className="text-sm text-muted">
							{ __(
								'This is not taking answers at the moment.',
								'cliezoo'
							) }
						</p>
					)
				) }
			</div>
		</>
	);
}
