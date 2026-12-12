/**
 * One form: its questions, the address it is answered on, and what came back.
 *
 * Opening it is deliberate and separate from writing it, because the moment a
 * form is open its address works for anybody who has it — and a half-written
 * form on a website is worse than no form at all.
 */
import { useState, lazy, Suspense } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { useParams } from '@tanstack/react-router';
import { LayoutTemplate, Link2, Play, Square } from 'lucide-react';
import {
	api,
	formatDate,
	getBoot,
	useRecord,
	useQuery,
	type ApiError,
} from '@cliezoo/data';
import {
	Alert,
	Badge,
	Button,
	Checkbox,
	ErrorState,
	Select,
	Skeleton,
	TextField,
	toast,
} from '@cliezoo/ui';
import { PageHeader } from '../../shell/Page';
import { NotesPanel } from '../../packages/app/record/NotesPanel';
import { copyText } from '../../packages/app/copy';
import { Slot } from '../../packages/app/slot';
import { QuestionEditor, type Question } from './QuestionEditor';
import { AnswersPanel } from './AnswersPanel';
import { FormPreview } from './FormPreview';
import { PutItSomewhere } from './PutItSomewhere';
import { ClientQuestionnaire } from './ClientQuestionnaire';
import { QuestionnaireProgress, progressOf } from './QuestionnaireProgress';
import { SaveFormTemplateDialog, canKeepTemplates } from './FormTemplates';
import { MarkdownField } from '../../packages/app/form/MarkdownField';
import { FieldInput } from '../../packages/app/form/FieldInput';
import { FormLook, type FormHeader } from './FormLook';
import { TaskPlace } from './TaskPlace';

// Its own chunk: used by two screens, it would otherwise land in the shared
// one, which has a size budget.
const ShortAddress = lazy( () =>
	import(
		/* webpackChunkName: "short-address" */ '../../packages/app/form/ShortAddress'
	).then( ( loaded ) => ( { default: loaded.ShortAddress } ) )
);

type Form = Record< string, unknown > & { uid: string; name: string };

const TONE: Record< string, 'neutral' | 'success' | 'warning' > = {
	draft: 'neutral',
	open: 'success',
	closed: 'warning',
};

const SAYS = (): Record< string, string > => ( {
	draft: __( 'Draft', 'cliezoo' ),
	open: __( 'Open', 'cliezoo' ),
	closed: __( 'Closed', 'cliezoo' ),
} );

const KIND = (): Record< string, string > => ( {
	lead: __( 'Enquiries', 'cliezoo' ),
	questionnaire: __( 'Questionnaire', 'cliezoo' ),
	request: __( 'Requests', 'cliezoo' ),
} );

export default function FormScreen() {
	const { uid } = useParams( { strict: false } ) as { uid: string };
	const form = useRecord< Form >( '/forms', uid );
	const [ busy, setBusy ] = useState( false );
	const [ keeping, setKeeping ] = useState( false );
	// A client opens a questionnaire sent to them to answer it, not to
	// build it; the builder and everything it asks the server for is the
	// team's.
	const staff = ! getBoot().user?.client;

	const record = form.data;
	const status = String( record?.status ?? 'draft' );
	const open = 'open' === status;
	const questions = ( record?.fields ?? [] ) as Question[];
	const settings = ( record?.settings ?? {} ) as Record< string, unknown >;
	const heading: FormHeader =
		'banner' === settings.header ? 'banner' : 'plain';

	const kinds = useQuery< {
		makes?: Array< { id: string; label: string } >;
	} >( {
		queryKey: [ 'forms', 'question-types' ],
		enabled: staff,
		staleTime: 5 * 60_000,
		queryFn: async () =>
			(
				await api.get< {
					makes?: Array< { id: string; label: string } >;
				} >( '/forms/question-types' )
			).data,
	} );

	const setOpen = async ( yes: boolean ) => {
		setBusy( true );
		try {
			const { data } = await api.post< { url?: string } >(
				`/forms/${ uid }/${ yes ? 'open' : 'close' }`
			);
			form.refetch();
			if ( yes && data.url ) {
				copyText(
					data.url,
					__( 'Open, and the address is copied.', 'cliezoo' )
				);
			} else {
				toast.success(
					__( 'Closed. The link says so plainly.', 'cliezoo' )
				);
			}
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	// "A task" picked, waiting for the board it goes on.
	const [ choosingBoard, setChoosingBoard ] = useState( false );

	const put = async ( patch: Record< string, unknown > ) => {
		try {
			await api.patch( `/forms/${ uid }`, {
				settings: { ...settings, ...patch },
			} );
			form.refetch();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	const copyLink = async () => {
		try {
			const { data } = await api.get< { url?: string } >(
				`/forms/${ uid }/link`
			);
			copyText( data.url ?? '', __( 'Address copied.', 'cliezoo' ) );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	if ( form.isPending ) {
		return <Skeleton className="m-4 h-96" />;
	}
	if ( form.error ) {
		return (
			<div className="p-4">
				<ErrorState
					error={ form.error }
					onRetry={ () => form.refetch() }
				/>
			</div>
		);
	}

	if ( ! staff && record ) {
		return <ClientQuestionnaire uid={ uid } record={ record } />;
	}

	const progress = progressOf( record?.progress );

	return (
		<>
			{ keeping && (
				<SaveFormTemplateDialog
					uid={ uid }
					title={ String( record?.name ?? '' ) }
					isOpen
					onOpenChange={ setKeeping }
				/>
			) }
			<PageHeader
				title={ String( record?.name ?? '' ) }
				meta={
					<span className="flex flex-wrap items-center gap-2">
						<Badge tone="neutral">
							{ KIND()[ String( record?.kind ?? '' ) ] ??
								String( record?.kind ?? '' ) }
						</Badge>
						<Badge tone={ TONE[ status ] ?? 'neutral' }>
							{ SAYS()[ status ] ?? status }
						</Badge>
						{ progress && 'open' === status && (
							<QuestionnaireProgress progress={ progress } />
						) }
						<span className="text-xs text-muted">
							{ sprintf(
								/* translators: %d: how many answers. */
								__( '%d answered', 'cliezoo' ),
								Number( record?.answers_count ?? 0 )
							) }
						</span>
						{ !! record?.closes_on && (
							<span className="text-xs text-muted">
								{ sprintf(
									/* translators: %s: a date. */
									__( 'closes %s', 'cliezoo' ),
									formatDate( String( record.closes_on ) )
								) }
							</span>
						) }
					</span>
				}
				actions={
					<>
						<Slot
							name="form.toolbar"
							variant="chip"
							props={ { form: uid } }
						/>
						{ staff && canKeepTemplates() && (
							<Button
								variant="ghost"
								icon={
									<LayoutTemplate
										size={ 15 }
										aria-hidden="true"
									/>
								}
								onPress={ () => setKeeping( true ) }
							>
								{ __( 'Save as template', 'cliezoo' ) }
							</Button>
						) }
						{ /* Sending a questionnaire to its client (Cliezoo Pro). */ }
						<Slot
							name="form.send"
							badge={ false }
							props={ {
								form: uid,
								record,
								onSent: () => form.refetch(),
							} }
						/>
						{ open ? (
							<>
								<Button
									icon={
										<Link2 size={ 15 } aria-hidden="true" />
									}
									onPress={ copyLink }
								>
									{ __( 'Copy the address', 'cliezoo' ) }
								</Button>
								<Button
									icon={
										<Square
											size={ 15 }
											aria-hidden="true"
										/>
									}
									isDisabled={ busy }
									onPress={ () => setOpen( false ) }
								>
									{ __( 'Stop taking answers', 'cliezoo' ) }
								</Button>
							</>
						) : (
							<Button
								variant="primary"
								icon={ <Play size={ 15 } aria-hidden="true" /> }
								isDisabled={ busy }
								onPress={ () => setOpen( true ) }
							>
								{ __( 'Open it for answers', 'cliezoo' ) }
							</Button>
						) }
					</>
				}
			/>

			<div className="grid gap-4 p-4 lg:grid-cols-[2fr_1fr]">
				<div className="flex flex-col gap-4">
					{ ! open && ! questions.length && (
						<Alert tone="info">
							{ __(
								'Write the questions, then open it. Opening makes its address work for anybody who has it.',
								'cliezoo'
							) }
						</Alert>
					) }
					<QuestionEditor
						uid={ uid }
						questions={ questions }
						kind={ String( record?.kind ?? '' ) }
					/>
					<FormPreview
						name={ String( record?.name ?? '' ) }
						intro={ String( record?.intro ?? '' ) }
						questions={ questions as never }
						thanks={ String( settings.thanks ?? '' ) }
						goTo={ String( settings.go_to ?? '' ) }
						header={ heading }
						accent={ String( settings.accent ?? '' ) }
						logo={ String( settings.logo ?? '' ) }
					/>
					<AnswersPanel uid={ uid } />
				</div>

				<div className="flex flex-col gap-4">
					{ open && (
						<PutItSomewhere
							uid={ uid }
							kind={ String( record?.kind ?? '' ) }
						/>
					) }
					<section
						aria-label={ __(
							'What happens to an answer',
							'cliezoo'
						) }
						className="rounded-lg border border-line bg-surface p-4"
					>
						<h2 className="mb-2 text-sm font-semibold text-fg">
							{ __( 'What happens to an answer', 'cliezoo' ) }
						</h2>
						<div className="flex flex-col gap-3">
							<Select
								label={ __( 'It becomes', 'cliezoo' ) }
								selectedKey={
									choosingBoard
										? 'task'
										: String( settings.makes ?? 'nothing' )
								}
								onSelectionChange={ ( key ) => {
									// A task needs its board first; the
									// choice is kept until one is picked.
									if ( 'task' === String( key ) ) {
										setChoosingBoard( true );
										return;
									}
									setChoosingBoard( false );
									put( { makes: String( key ) } );
								} }
								items={ kinds.data?.makes ?? [] }
							/>
							{ ( choosingBoard ||
								'task' === String( settings.makes ?? '' ) ) && (
								<TaskPlace
									board={ String( settings.board ?? '' ) }
									list={ String( settings.list ?? '' ) }
									onChange={ ( board, list ) => {
										setChoosingBoard( false );
										put( { makes: 'task', board, list } );
									} }
								/>
							) }
							<Checkbox
								isSelected={ !! settings.contact_locked }
								onChange={ ( yes: boolean ) =>
									put( { contact_locked: yes } )
								}
							>
								{ __(
									'Always ask for a name and an email, first',
									'cliezoo'
								) }
							</Checkbox>
							<TextField
								label={ __( 'Tell this address', 'cliezoo' ) }
								type="email"
								value={ String( settings.notify ?? '' ) }
								onChange={ ( said: string ) =>
									put( { notify: said } )
								}
								description={ __(
									'Left empty, the notice goes to whoever owns the form.',
									'cliezoo'
								) }
							/>
							{ 'nothing' !==
								String( settings.makes ?? 'nothing' ) && (
								<FieldInput
									field={ {
										key: 'assign',
										label: __(
											'Give what it makes to',
											'cliezoo'
										),
										type: 'ref',
										ref: 'members',
										help: __(
											'Left empty, it goes to whoever owns the form.',
											'cliezoo'
										),
									} }
									value={ settings.assign || null }
									refQuery={ {
										filter: JSON.stringify( {
											and: [
												{
													field: 'kind',
													op: 'eq',
													value: 'staff',
												},
											],
										} ),
									} }
									onChange={ ( picked: unknown ) =>
										put( {
											assign:
												picked &&
												'object' === typeof picked
													? String(
															(
																picked as {
																	uid?: string;
																}
															 ).uid ?? ''
														)
													: String( picked ?? '' ),
										} )
									}
								/>
							) }
							<MarkdownField
								label={ __(
									'What the page says afterwards',
									'cliezoo'
								) }
								description={ __(
									'Bold, lists and links show as they look here.',
									'cliezoo'
								) }
								value={ String( settings.thanks ?? '' ) }
								onChange={ ( said: string ) =>
									put( { thanks: said } )
								}
							/>
							<TextField
								label={ __(
									'Or send them here instead',
									'cliezoo'
								) }
								value={ String( settings.go_to ?? '' ) }
								onChange={ ( said: string ) =>
									put( { go_to: said } )
								}
								description={ __(
									'A page on your own site, if you would rather they land somewhere than read a thank you.',
									'cliezoo'
								) }
							/>
							<Slot
								name="form.settings"
								props={ {
									form: uid,
									kind: String( record?.kind ?? '' ),
								} }
							/>
						</div>
					</section>

					{ 'questionnaire' !== String( record?.kind ?? '' ) && (
						<Suspense fallback={ null }>
							<ShortAddress
								key={ String( record?.slug ?? '' ) }
								saveTo={ `/forms/${ uid }` }
								prefix="f"
								value={ String( record?.slug ?? '' ) }
								onSaved={ () => form.refetch() }
							/>
						</Suspense>
					) }

					<FormLook
						key={ `${ heading }|${ settings.accent ?? '' }|${ settings.logo ?? '' }` }
						header={ heading }
						accent={ String( settings.accent ?? '' ) }
						logo={ String( settings.logo ?? '' ) }
						onSave={ put }
					/>

					<section
						aria-label={ __( 'Keeping robots out', 'cliezoo' ) }
						className="rounded-lg border border-line bg-surface p-4"
					>
						<h2 className="mb-2 text-sm font-semibold text-fg">
							{ __( 'Keeping robots out', 'cliezoo' ) }
						</h2>
						<p className="text-sm text-muted">
							{ __(
								'Two checks, both already on and neither of them a puzzle for the person filling the form in: a field nobody can see, and how long the page was open before it was sent.',
								'cliezoo'
							) }
						</p>
					</section>

					<Slot name="form.sidebar" props={ { form: uid } } />

					<NotesPanel type="forms" uid={ uid } />
				</div>
			</div>
		</>
	);
}
