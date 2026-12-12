/**
 * An AI answer that was finished in the background: the provider was still
 * writing it when the request had to end, and the notification that it is
 * ready opens it here, for the person who asked.
 */
import { __ } from '@wordpress/i18n';
import { useParams } from '@tanstack/react-router';
import { Copy, Sparkles } from 'lucide-react';
import { api, formatRelative, useQuery } from '@cliezoo/data';
import { Alert, Badge, Button, ErrorState, Skeleton } from '@cliezoo/ui';
import { copyText } from '../../packages/app/copy';
import { Page, PageHeader } from '../Page';

export interface LateAnswer {
	uid: string;
	label: string;
	status: 'ok' | 'failed' | 'pending';
	provider: string;
	text: string;
	problem: string;
	at: string;
}

export default function AiAnswer() {
	const { uid = '' } = useParams( { strict: false } ) as { uid?: string };
	const run = useQuery( {
		queryKey: [ 'ai', 'answer', uid ],
		queryFn: async () =>
			( await api.get< LateAnswer >( `/ai/runs/${ uid }` ) ).data,
		// Still being written: look again now and then until it is not.
		refetchInterval: ( query ) =>
			'pending' === query.state.data?.status ? 30_000 : false,
	} );

	return (
		<>
			<PageHeader
				title={ run.data?.label ?? __( 'AI answer', 'cliezoo' ) }
				meta={
					run.data ? (
						<span className="flex items-center gap-2">
							<Badge tone="accent">
								<Sparkles size={ 12 } aria-hidden="true" />
								{ __( 'Written by AI', 'cliezoo' ) }
							</Badge>
							<span>{ formatRelative( run.data.at ) }</span>
						</span>
					) : undefined
				}
			/>
			<Page width="form">
				{ run.isError && (
					<ErrorState
						error={ run.error }
						onRetry={ () => run.refetch() }
					/>
				) }
				{ ! run.data && ! run.isError && <Skeleton className="h-40" /> }
				{ run.data?.status === 'pending' && (
					<Alert
						tone="info"
						title={ __( 'Still being written', 'cliezoo' ) }
					>
						{ __(
							'The answer is not back yet. This page looks again by itself, and you will be told when it is ready.',
							'cliezoo'
						) }
					</Alert>
				) }
				{ run.data?.status === 'failed' && (
					<Alert
						tone="error"
						title={ __( 'It could not be finished', 'cliezoo' ) }
					>
						{ run.data.problem ||
							__(
								'The AI request could not be completed.',
								'cliezoo'
							) }
					</Alert>
				) }
				{ run.data?.status === 'ok' && (
					<div className="space-y-3">
						{ run.data.text ? (
							<div className="whitespace-pre-wrap rounded-lg border border-line bg-raised p-4 text-sm text-fg">
								{ run.data.text }
							</div>
						) : (
							<Alert tone="info">
								{ __( 'This answer was not kept.', 'cliezoo' ) }
							</Alert>
						) }
						{ !! run.data.text && (
							<Button
								icon={ <Copy size={ 15 } aria-hidden="true" /> }
								onPress={ () =>
									copyText(
										run.data?.text ?? '',
										__( 'Answer copied.', 'cliezoo' )
									)
								}
							>
								{ __( 'Copy the answer', 'cliezoo' ) }
							</Button>
						) }
						<p className="text-xs text-muted">
							{ __(
								'Read it before you use it: it was written by AI.',
								'cliezoo'
							) }
						</p>
					</div>
				) }
			</Page>
		</>
	);
}
