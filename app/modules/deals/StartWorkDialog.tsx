/**
 * Won: start the work, in one press.
 *
 * Each step is optional and each is the action that already does it, so
 * whatever cannot happen is said and the rest still happen. The deposit is
 * drafted rather than sent: an invoice is money asked for, and somebody
 * reads it first.
 */
import { useState } from 'react';
import { __ } from '@wordpress/i18n';
import { CheckCircle2, XCircle } from 'lucide-react';
import { api, useQuery, type ApiError } from '@cliezoo/data';
import { Button, Dialog, Select, Switch, TextField, toast } from '@cliezoo/ui';
import { RouterLink } from '../../packages/app';
import { recordPath } from '../../packages/app/registry';

type Step = {
	step: string;
	done: boolean;
	uid?: string;
	label?: string;
	error?: string;
};

/** What each step is called, and where what it made lives. */
const STEPS = (): Record< string, { said: string; entity: string } > => ( {
	project: { said: __( 'The project', 'cliezoo' ), entity: 'projects' },
	contract: {
		said: __( 'The contract, out for signature', 'cliezoo' ),
		entity: 'documents',
	},
	deposit: {
		said: __( 'The deposit invoice, as a draft', 'cliezoo' ),
		entity: 'invoices',
	},
	welcome: { said: __( 'A welcome', 'cliezoo' ), entity: 'conversations' },
	questionnaire: {
		said: __( 'The onboarding questionnaire', 'cliezoo' ),
		entity: 'forms',
	},
} );

const NONE = '__none';

/**
 * The dialog.
 *
 * @param root0              Props.
 * @param root0.uid          The deal.
 * @param root0.hasProject   Whether it has its project already.
 * @param root0.isOpen       Whether it is open.
 * @param root0.onOpenChange Told when it closes.
 * @param root0.onDone       Told when the steps have run.
 */
export function StartWorkDialog( {
	uid,
	hasProject,
	isOpen,
	onOpenChange,
	onDone,
}: {
	uid: string;
	hasProject: boolean;
	isOpen: boolean;
	onOpenChange: ( open: boolean ) => void;
	onDone: () => void;
} ) {
	const [ project, setProject ] = useState( ! hasProject );
	const [ template, setTemplate ] = useState( NONE );
	const [ contract, setContract ] = useState( NONE );
	const [ deposit, setDeposit ] = useState( '' );
	const [ welcome, setWelcome ] = useState( '' );
	const [ questionnaire, setQuestionnaire ] = useState( NONE );
	const [ busy, setBusy ] = useState( false );
	const [ steps, setSteps ] = useState< Step[] | null >( null );

	const templates = useQuery( {
		queryKey: [ 'project_templates' ],
		enabled: isOpen,
		queryFn: async () =>
			(
				await api.get< Array< { uid: string; name: string } > >(
					'/project_templates',
					{ limit: 100, sort: 'name' }
				)
			).data,
	} );
	const documents = useQuery( {
		queryKey: [ 'documents', 'of-deal', uid ],
		enabled: isOpen,
		queryFn: async () =>
			(
				await api.get< Array< { uid: string; name: string } > >(
					'/documents',
					{
						filter: JSON.stringify( {
							and: [
								{ field: 'deal', op: 'eq', value: uid },
								{ field: 'status', op: 'eq', value: 'draft' },
							],
						} ),
						limit: 50,
					}
				)
			).data,
	} );
	const forms = useQuery( {
		queryKey: [ 'forms', 'templates' ],
		enabled: isOpen,
		queryFn: async () =>
			(
				await api.get<
					Array< { id: string; name: string; kind: string } >
				>( '/forms/templates' )
			).data,
	} );

	// The questionnaires there are to send (Cliezoo Pro's).
	const questionnaires = ( forms.data ?? [] ).filter(
		( one ) => 'questionnaire' === one.kind
	);

	const none = ( label: string ) => ( { id: NONE, label } );
	const percent = Number( deposit || 0 );

	const start = async () => {
		setBusy( true );
		try {
			const { data } = await api.post< { steps: Step[] } >(
				`/deals/${ uid }/start`,
				{
					project,
					...( project && NONE !== template ? { template } : {} ),
					...( NONE !== contract ? { contract } : {} ),
					...( percent > 0 ? { deposit: percent } : {} ),
					...( welcome.trim() ? { welcome: welcome.trim() } : {} ),
					...( NONE !== questionnaire ? { questionnaire } : {} ),
				}
			);
			setSteps( data.steps );
			onDone();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	const chosen =
		project ||
		NONE !== contract ||
		percent > 0 ||
		!! welcome.trim() ||
		NONE !== questionnaire;

	return (
		<Dialog
			isOpen={ isOpen }
			onOpenChange={ onOpenChange }
			size="md"
			title={ __( 'Start the work', 'cliezoo' ) }
			description={ __(
				'Whichever of these you choose, in one press. Anything that cannot happen is said, and the rest still happens.',
				'cliezoo'
			) }
			footer={ ( close ) =>
				steps ? (
					<Button variant="primary" onPress={ close }>
						{ __( 'Done', 'cliezoo' ) }
					</Button>
				) : (
					<>
						<Button variant="ghost" onPress={ close }>
							{ __( 'Cancel', 'cliezoo' ) }
						</Button>
						<Button
							variant="primary"
							isDisabled={ busy || ! chosen || percent > 100 }
							onPress={ start }
						>
							{ __( 'Start', 'cliezoo' ) }
						</Button>
					</>
				)
			}
		>
			{ steps ? (
				<ul
					className="flex flex-col gap-2"
					aria-label={ __( 'What happened', 'cliezoo' ) }
				>
					{ steps.map( ( one ) => {
						const about = STEPS()[ one.step ];
						return (
							<li
								key={ one.step }
								className="flex items-start gap-2 text-sm"
							>
								{ one.done ? (
									<CheckCircle2
										size={ 16 }
										aria-hidden="true"
										className="mt-0.5 shrink-0 text-success"
									/>
								) : (
									<XCircle
										size={ 16 }
										aria-hidden="true"
										className="mt-0.5 shrink-0 text-danger"
									/>
								) }
								<span className="min-w-0">
									<span className="block text-fg">
										{ about?.said ?? one.step }
										{ one.done && !! one.uid && about && (
											<>
												{ ' — ' }
												<RouterLink
													to={ recordPath(
														about.entity,
														one.uid
													) }
													className="text-accent-fg underline"
												>
													{ one.label ||
														__(
															'open it',
															'cliezoo'
														) }
												</RouterLink>
											</>
										) }
									</span>
									{ ! one.done && (
										<span className="block text-muted">
											{ one.error }
										</span>
									) }
								</span>
							</li>
						);
					} ) }
				</ul>
			) : (
				<div className="flex flex-col gap-4">
					<Switch
						isSelected={ project }
						isDisabled={ hasProject }
						onChange={ setProject }
					>
						{ hasProject
							? __( 'It has its project already', 'cliezoo' )
							: __( 'Make the project', 'cliezoo' ) }
					</Switch>
					{ project && ( templates.data?.length ?? 0 ) > 0 && (
						<Select
							label={ __( 'From a template', 'cliezoo' ) }
							selectedKey={ template }
							onSelectionChange={ ( key ) =>
								setTemplate( String( key ?? NONE ) )
							}
							items={ [
								none( __( 'No template', 'cliezoo' ) ),
								...( templates.data ?? [] ).map( ( one ) => ( {
									id: one.uid,
									label: one.name,
								} ) ),
							] }
						/>
					) }
					<Select
						label={ __( 'Send for signature', 'cliezoo' ) }
						description={ __(
							'A draft document made for this deal. Its signers are asked to sign.',
							'cliezoo'
						) }
						selectedKey={ contract }
						onSelectionChange={ ( key ) =>
							setContract( String( key ?? NONE ) )
						}
						items={ [
							none( __( 'Nothing', 'cliezoo' ) ),
							...( documents.data ?? [] ).map( ( one ) => ( {
								id: one.uid,
								label: one.name,
							} ) ),
						] }
					/>
					<TextField
						label={ __( 'Deposit, as a percentage', 'cliezoo' ) }
						description={ __(
							'Drafted as an invoice for that share of the deal, for you to read before it goes. Empty for none.',
							'cliezoo'
						) }
						type="number"
						inputMode="numeric"
						value={ deposit }
						onChange={ setDeposit }
						isInvalid={ percent < 0 || percent > 100 }
					/>
					<TextField
						label={ __( 'A welcome to the client', 'cliezoo' ) }
						description={ __(
							'Starts a conversation with them with this in it. Empty for none.',
							'cliezoo'
						) }
						multiline
						value={ welcome }
						onChange={ setWelcome }
					/>
					{ /* Questionnaires are Cliezoo Pro's: no template, no question. */ }
					{ questionnaires.length > 0 && (
						<Select
							label={ __(
								'Onboarding questionnaire',
								'cliezoo'
							) }
							selectedKey={ questionnaire }
							onSelectionChange={ ( key ) =>
								setQuestionnaire( String( key ?? NONE ) )
							}
							items={ [
								none( __( 'None', 'cliezoo' ) ),
								...questionnaires.map( ( one ) => ( {
									id: one.id,
									label: one.name,
								} ) ),
							] }
						/>
					) }
				</div>
			) }
		</Dialog>
	);
}
