/**
 * Forms: enquiry forms, onboarding questionnaires and request forms.
 *
 * One list rather than three, because they are one thing: a list of questions
 * and something that happens to the answers. What a form is *for* is a column,
 * not a separate screen.
 */
import { Suspense, useState } from 'react';
import { __ } from '@wordpress/i18n';
import { ClipboardList, Plus, ShieldCheck } from 'lucide-react';
import {
	Button,
	Dialog,
	EmptyState,
	Menu,
	MenuItem,
	MenuTrigger,
	Skeleton,
} from '@cliezoo/ui';
import EntityList from '../../packages/app/list/EntityList';
import { RecordForm } from '../../packages/app/form/RecordForm';
import { PageHeader } from '../../shell/Page';
import { Slot } from '../../packages/app/slot';
import { useCreating } from '../../packages/app/useAskedToCreate';
import { useEntityMeta } from '../../packages/app/list/meta';
import { FromTemplateDialog } from './FormTemplates';
import { QuestionnaireProgress, progressOf } from './QuestionnaireProgress';
import { ConsentRegister } from './ConsentRegister';

const STATUS = (): Record< string, string > => ( {
	draft: __( 'Draft', 'cliezoo' ),
	open: __( 'Open', 'cliezoo' ),
	closed: __( 'Closed', 'cliezoo' ),
} );

const KINDS = () => [
	{
		id: 'lead',
		label: __( 'An enquiry form', 'cliezoo' ),
	},
	{
		id: 'questionnaire',
		label: __( 'A questionnaire for a client', 'cliezoo' ),
	},
	{
		id: 'request',
		label: __( 'A form for asking us for something', 'cliezoo' ),
	},
];

/**
 * What is asked when a form is made. The questions come next, on its own page.
 *
 * @param kind What the form is for.
 */
const NEW_FORM = ( kind: string ) => [
	{
		title: __( 'What it is called', 'cliezoo' ),
		fields:
			'questionnaire' === kind
				? [ 'name', 'client', 'contact', 'project' ]
				: [ 'name', 'project' ],
		description:
			'questionnaire' === kind
				? __(
						'A questionnaire is sent to one client, so it says whose it is. An enquiry form is for whoever finds it.',
						'cliezoo'
					)
				: __(
						'The name is yours, not the client’s: what they see is the heading and the words above the questions.',
						'cliezoo'
					),
	},
	{
		title: __( 'Before the questions', 'cliezoo' ),
		fields: [ 'intro', 'closes_on', 'max_answers' ],
		description: __(
			'A closing date and a limit are both optional, and both are honoured by arithmetic — a form that has had its fill says so rather than quietly taking one more.',
			'cliezoo'
		),
	},
];

export default function FormsScreen() {
	const [ adding, setAdding ] = useCreating( true, false );
	const [ kind, setKind ] = useState( 'lead' );
	const [ picking, setPicking ] = useState( false );
	const [ consents, setConsents ] = useState( false );

	// The kinds the server offers: an enquiry form always, and the kinds
	// an add-on brings (Cliezoo Pro's request forms and questionnaires).
	const meta = useEntityMeta( 'forms' );
	const kinds = ( meta.data?.fields.find( ( one ) => 'kind' === one.key )
		?.options ?? [ 'lead' ] ) as string[];
	const offered = KINDS().filter( ( one ) => kinds.includes( one.id ) );

	return (
		<>
			<PageHeader
				title={ __( 'Forms', 'cliezoo' ) }
				actions={
					<>
						<Slot name="forms.toolbar" variant="chip" />
						<Slot name="form.create-options" variant="chip" />
						<Button
							variant="ghost"
							icon={
								<ShieldCheck size={ 16 } aria-hidden="true" />
							}
							onPress={ () => setConsents( true ) }
						>
							{ __( 'Who agreed to what', 'cliezoo' ) }
						</Button>
						<MenuTrigger>
							<Button
								variant="primary"
								icon={ <Plus size={ 16 } aria-hidden="true" /> }
							>
								{ __( 'New', 'cliezoo' ) }
							</Button>
							<Menu
								onAction={ ( key: unknown ) => {
									if ( 'template' === key ) {
										setPicking( true );
										return;
									}
									setKind( String( key ) );
									setAdding( true );
								} }
							>
								{ offered.map( ( one ) => (
									<MenuItem key={ one.id } id={ one.id }>
										{ one.label }
									</MenuItem>
								) ) }
								<MenuItem id="template">
									{ __( 'From a template…', 'cliezoo' ) }
								</MenuItem>
							</Menu>
						</MenuTrigger>
					</>
				}
			/>

			{ consents && (
				<ConsentRegister isOpen onOpenChange={ setConsents } />
			) }

			<Suspense fallback={ <Skeleton className="m-4 h-64" /> }>
				<EntityList
					entity="forms"
					label={ __( 'Forms', 'cliezoo' ) }
					columns={ [
						'name',
						'kind',
						'status',
						'client',
						'answers_count',
						'closes_on',
						'owner',
					] }
					rowHref={ ( row: { uid: string } ) =>
						`/forms/${ row.uid }`
					}
					render={ {
						// A questionnaire sent to a client says how far they
						// have got; any other form says whether it is open.
						status: ( row: Record< string, unknown > ) => {
							const progress = progressOf( row.progress );
							if ( progress && 'open' === row.status ) {
								return (
									<QuestionnaireProgress
										progress={ progress }
									/>
								);
							}
							return (
								STATUS()[ String( row.status ?? '' ) ] ??
								String( row.status ?? '' )
							);
						},
					} }
					empty={
						<EmptyState
							icon={
								<ClipboardList size={ 22 } aria-hidden="true" />
							}
							title={ __( 'No forms yet', 'cliezoo' ) }
							actions={
								<Button
									variant="primary"
									onPress={ () => {
										setKind( 'lead' );
										setAdding( true );
									} }
								>
									{ __( 'Make an enquiry form', 'cliezoo' ) }
								</Button>
							}
						>
							{ __(
								'An enquiry form on your website, a questionnaire you send a new client, and the form somebody uses to ask you for something are one thing here: the same questions, the same answers, the same link.',
								'cliezoo'
							) }
						</EmptyState>
					}
				/>
			</Suspense>

			<Dialog
				isOpen={ adding }
				onOpenChange={ ( open: boolean ) =>
					! open && setAdding( false )
				}
				size="lg"
				title={
					KINDS().find( ( one ) => one.id === kind )?.label ??
					__( 'New form', 'cliezoo' )
				}
			>
				<RecordForm
					entity="forms"
					sections={ NEW_FORM( kind ) }
					fixed={ { kind } }
					submitLabel={ __( 'Write the questions', 'cliezoo' ) }
					onCancel={ () => setAdding( false ) }
					onSaved={ () => setAdding( false ) }
				/>
			</Dialog>

			<FromTemplateDialog
				isOpen={ picking }
				onOpenChange={ setPicking }
			/>
		</>
	);
}
