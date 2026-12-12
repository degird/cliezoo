/**
 * What came back.
 *
 * Read as answers rather than as a table of columns: a form's questions are its
 * own, so a column per question would be a table that changes shape with every
 * form. Each answer is shown as the questions were asked, in order, with what
 * it turned into named beside it.
 */
import { useDeferredValue, useState } from 'react';
import { __ } from '@wordpress/i18n';
import { Check, Download, Inbox } from 'lucide-react';
import {
	api,
	formatDate,
	useInfiniteQuery,
	type ApiError,
} from '@cliezoo/data';
import {
	Badge,
	Button,
	SearchField,
	Select,
	Skeleton,
	toast,
} from '@cliezoo/ui';
import { Link } from '@tanstack/react-router';
import { recordPath } from '../../packages/app/registry';
import { AiMenu } from '../../packages/app/ai/AiMenu';

type Answer = {
	uid: string;
	who?: string;
	who_email?: string;
	state?: string;
	submitted_at?: string | null;
	made_type?: string;
	made_uid?: string;
	answers?: Array< {
		id?: string;
		question?: string;
		type?: string;
		answer?: unknown;
		/** A file's name, where the answer is a file. */
		name?: string;
	} >;
};

/** What each kind of made record is called on screen. */
const MADE = (): Record< string, string > => ( {
	leads: __( 'This became a lead', 'cliezoo' ),
	requests: __( 'This became a request', 'cliezoo' ),
} );

/**
 * Opens a file sent with an answer, by a link the server signs for it.
 *
 * @param uid The file.
 */
async function openFile( uid: string ): Promise< void > {
	try {
		const link = await api.get< { url: string } >( `/files/${ uid }/link` );
		window.location.assign( link.data.url );
	} catch ( error ) {
		toast.error( ( error as ApiError ).message );
	}
}

/**
 * One answer, as words.
 *
 * @param said What was answered.
 */
function asWords( said: unknown ): string {
	if ( Array.isArray( said ) ) {
		return said.map( ( one ) => String( one ) ).join( ', ' );
	}
	if ( 'boolean' === typeof said ) {
		return said ? __( 'yes', 'cliezoo' ) : __( 'no', 'cliezoo' );
	}
	if ( said && 'object' === typeof said ) {
		return Object.values( said as Record< string, string > )
			.filter( ( one ) => '' !== String( one ) )
			.join( ', ' );
	}
	return String( said ?? '' );
}

/**
 * The panel.
 *
 * @param root0     Props.
 * @param root0.uid The form.
 */
export function AnswersPanel( { uid }: { uid: string } ) {
	const [ busy, setBusy ] = useState( '' );
	// What the answers come to, when somebody asks the AI to say.
	const [ summary, setSummary ] = useState( '' );

	// Found by who or their address, and narrowed to what is still to read.
	const [ q, setQ ] = useState( '' );
	const [ showing, setShowing ] = useState( 'all' );
	const looking = useDeferredValue( q.trim() );
	const narrowed = '' !== looking || 'all' !== showing;

	// A page at a time, newest first, with the older ones a press away:
	// one fetch of 50 left a form's older answers out of reach (D-0223).
	const answers = useInfiniteQuery( {
		queryKey: [ 'form_answers', 'of', uid, looking, showing ],
		initialPageParam: null as string | null,
		queryFn: ( { pageParam } ) =>
			api.get< Answer[] >( '/form_answers', {
				filter: JSON.stringify( {
					and: [
						{ field: 'form', op: 'eq', value: uid },
						...( 'all' === showing
							? []
							: [
									{
										field: 'state',
										op: 'eq',
										value: showing,
									},
								] ),
					],
				} ),
				...( looking ? { q: looking } : {} ),
				sort: '-submitted_at',
				limit: 50,
				cursor: pageParam ?? undefined,
			} ),
		getNextPageParam: ( last ) =>
			last.meta?.has_more ? ( last.meta.next_cursor ?? null ) : null,
	} );

	const rows = ( answers.data?.pages ?? [] ).flatMap( ( page ) => page.data );

	const read = async ( one: Answer ) => {
		setBusy( one.uid );
		try {
			await api.post( `/form-answers/${ one.uid }/read` );
			answers.refetch();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( '' );
		}
	};

	// Every answer, a column per question, for the spreadsheet somebody
	// keeps their enquiries in.
	const spreadsheet = async () => {
		try {
			const { data } = await api.get< { name: string; csv: string } >(
				`/forms/${ uid }/answers.csv`
			);
			const blob = new Blob( [ '﻿' + data.csv ], {
				type: 'text/csv;charset=utf-8',
			} );
			const url = URL.createObjectURL( blob );
			const link = document.createElement( 'a' );
			link.href = url;
			link.download = data.name;
			link.click();
			URL.revokeObjectURL( url );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	return (
		<section
			aria-label={ __( 'What came back', 'cliezoo' ) }
			className="rounded-lg border border-line bg-surface p-4"
		>
			<div className="mb-2 flex items-center gap-2">
				<h2 className="flex items-center gap-2 text-sm font-semibold text-fg">
					<Inbox size={ 14 } aria-hidden="true" />
					{ __( 'What came back', 'cliezoo' ) }
				</h2>
				{ rows.length > 0 && (
					<Button
						size="sm"
						variant="ghost"
						className="ms-auto"
						icon={ <Download size={ 14 } aria-hidden="true" /> }
						onPress={ spreadsheet }
					>
						{ __( 'As a spreadsheet', 'cliezoo' ) }
					</Button>
				) }
				{ rows.length > 1 && (
					<AiMenu
						place="forms"
						record={ { type: 'forms', uid } }
						extras={ [ 'summarise' ] }
						selectionOnly
						source={ () => ( { text: '', selected: false } ) }
						apply={ ( text ) => {
							setSummary( text );
							return () => setSummary( '' );
						} }
					/>
				) }
			</div>

			{ ( rows.length > 0 || narrowed ) && (
				<div className="mb-3 flex flex-wrap items-end gap-2">
					<SearchField
						label={ __( 'Find an answer', 'cliezoo' ) }
						placeholder={ __( 'By name or address…', 'cliezoo' ) }
						value={ q }
						onChange={ setQ }
					/>
					<Select
						label={ __( 'Showing', 'cliezoo' ) }
						selectedKey={ showing }
						onSelectionChange={ ( key ) =>
							setShowing( String( key ?? 'all' ) )
						}
						items={ [
							{
								id: 'all',
								label: __( 'Every answer', 'cliezoo' ),
							},
							{
								id: 'submitted',
								label: __( 'Not read yet', 'cliezoo' ),
							},
							{ id: 'reviewed', label: __( 'Read', 'cliezoo' ) },
						] }
					/>
				</div>
			) }

			{ !! summary && (
				<div
					role="status"
					className="mb-3 whitespace-pre-line rounded border border-line bg-raised p-3 text-sm text-fg"
				>
					{ summary }
				</div>
			) }

			{ answers.isPending && <Skeleton className="h-24" /> }

			{ ! answers.isPending && ! rows.length && narrowed && (
				<p className="text-sm text-muted">
					{ __( 'No answer matches that.', 'cliezoo' ) }
				</p>
			) }

			{ ! answers.isPending && ! rows.length && ! narrowed && (
				<p className="text-sm text-muted">
					{ __(
						'Nothing answered yet. Every answer is kept here whatever else it becomes, so nothing is ever only a lead that failed to save.',
						'cliezoo'
					) }
				</p>
			) }

			<ul className="flex flex-col gap-3">
				{ rows.map( ( one ) => (
					<li
						key={ one.uid }
						className="rounded border border-line p-3"
					>
						<div className="mb-2 flex flex-wrap items-baseline gap-2">
							<span className="flex-1 text-sm font-medium text-fg">
								{ one.who || __( 'Somebody', 'cliezoo' ) }
								{ !! one.who_email && (
									<span className="ms-2 text-xs text-muted">
										{ one.who_email }
									</span>
								) }
							</span>
							{ !! one.submitted_at && (
								<span className="text-xs text-muted">
									{ formatDate( String( one.submitted_at ) ) }
								</span>
							) }
							{ 'reviewed' === one.state ? (
								<Badge tone="neutral">
									{ __( 'Read', 'cliezoo' ) }
								</Badge>
							) : (
								<Button
									size="sm"
									variant="ghost"
									isDisabled={ busy === one.uid }
									icon={
										<Check size={ 14 } aria-hidden="true" />
									}
									onPress={ () => read( one ) }
								>
									{ __( 'Mark as read', 'cliezoo' ) }
								</Button>
							) }
						</div>

						<dl className="flex flex-col gap-1 text-sm">
							{ ( one.answers ?? [] ).map( ( said, at ) => (
								<div key={ at }>
									<dt className="text-xs text-muted">
										{ String( said.question ?? '' ) }
									</dt>
									<dd className="whitespace-pre-line text-fg">
										{ 'file' === said.type &&
										'string' === typeof said.answer &&
										/^[0-9A-Z]{26}$/.test( said.answer ) ? (
											<Button
												size="sm"
												variant="ghost"
												icon={
													<Download
														size={ 14 }
														aria-hidden="true"
													/>
												}
												onPress={ () =>
													openFile(
														said.answer as string
													)
												}
											>
												{ said.name ||
													__(
														'The file',
														'cliezoo'
													) }
											</Button>
										) : (
											asWords( said.answer )
										) }
									</dd>
								</div>
							) ) }
						</dl>

						{ !! one.made_type && !! one.made_uid && (
							<p className="mt-2 text-xs text-muted">
								<Link
									to={ recordPath(
										String( one.made_type ),
										String( one.made_uid )
									) }
									className="text-accent-fg underline"
								>
									{ MADE()[ String( one.made_type ) ] ??
										__( 'What it became', 'cliezoo' ) }
								</Link>
							</p>
						) }
					</li>
				) ) }
			</ul>
			{ answers.hasNextPage && (
				<Button
					size="sm"
					variant="secondary"
					isDisabled={ answers.isFetchingNextPage }
					onPress={ () => answers.fetchNextPage() }
				>
					{ __( 'Show older answers', 'cliezoo' ) }
				</Button>
			) }
		</section>
	);
}
