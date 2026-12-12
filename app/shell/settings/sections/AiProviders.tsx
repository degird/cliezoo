/**
 * Settings → AI → Providers (Blueprint §13.7): which AI answers, with which
 * model and key, whether it works, and which one is used when nothing else
 * is chosen.
 *
 * Free connects Revoye (its own key, encrypted on the site) and WordPress
 * AI (Connectors, whose key stays in WordPress). An add-on's kinds of
 * provider can be added more than once, each with an id of its own, and
 * draw their own fields in the form through the `ai.provider.form` slot.
 * A key typed here goes to the server once and never comes back: the page
 * only ever knows whether one is saved.
 */
import { useState } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Eye, EyeOff, Plus, RefreshCw } from 'lucide-react';
import {
	api,
	formatNumber,
	useQuery,
	useQueryClient,
	type ApiError,
} from '@cliezoo/data';
import {
	Alert,
	Badge,
	Button,
	Checkbox,
	ConfirmDialog,
	Dialog,
	IconButton,
	Select,
	Skeleton,
	TextField,
	toast,
} from '@cliezoo/ui';
import { Slot } from '../../../packages/app/slot';

interface Model {
	id: string;
	label: string;
}

interface ProviderType {
	id: string;
	label: string;
	note: string;
	keyless: boolean;
	editable: boolean;
	fields: string[];
	lists_models: boolean;
	models: Model[];
	ready: boolean;
	listed: boolean;
	/** A kind that can be added more than once (an add-on's). */
	many?: boolean;
}

interface Provider {
	id: string;
	/** The kind it is: its own id for Free's, e.g. "openai" for "openai-2". */
	kind: string;
	type: string;
	label: string;
	model: string;
	key_set: boolean;
	base: string;
	/** What the workspace says it pays, per million tokens in US dollars. */
	price_in: number;
	price_out: number;
	default: boolean;
	available: boolean;
	keyless: boolean;
	editable: boolean;
	lists_models: boolean;
	attention: { reason: string; message: string } | null;
	/** What its kind keeps beside the rest (a budget, lane settings). */
	extra: Record< string, unknown >;
	usage: {
		requests: number;
		tokens: number;
		/** In millionths of a dollar; 0 when no price has been given. */
		cost: number;
		estimated: boolean;
	};
}

interface ProvidersData {
	providers: Provider[];
	types: ProviderType[];
}

interface TestResult {
	ok: boolean;
	text?: string;
	code?: string;
	message?: string;
	ms: number;
}

const QUERY = [ 'ai', 'providers' ];

/**
 * What a test said, in a sentence.
 *
 * @param result The test.
 */
function tested( result: TestResult ): string {
	if ( result.ok ) {
		return sprintf(
			/* translators: 1: what the AI answered (normally "ok"), 2: milliseconds. */
			__( 'Connected. It answered “%1$s” in %2$s ms.', 'cliezoo' ),
			result.text ?? '',
			formatNumber( result.ms )
		);
	}
	return result.message ?? __( 'The test did not work.', 'cliezoo' );
}

/**
 * The inline answer to Test connection: a live region, so it is read out.
 *
 * @param root0        Props.
 * @param root0.result The test, or null before one ran.
 */
function TestLine( { result }: { result: TestResult | null } ) {
	return (
		<p
			role="status"
			className={
				result && ! result.ok
					? 'text-sm text-danger'
					: 'text-sm text-muted'
			}
		>
			{ result ? tested( result ) : '' }
		</p>
	);
}

/**
 * What an add-on's fields in the form are given.
 */
export interface ProviderFormFill extends Record< string, unknown > {
	/** The kind being added or edited. */
	kind: string;
	/** The provider being edited, or null while adding. */
	provider: Provider | null;
	extra: Record< string, unknown >;
	onExtra: ( extra: Record< string, unknown > ) => void;
	errors: Record< string, string >;
}

/**
 * Add or edit one provider.
 *
 * @param root0         Props.
 * @param root0.types   Every provider type there is.
 * @param root0.editing The provider being edited, or null to add one.
 * @param root0.start   The type to start with when adding.
 * @param root0.onClose Closes it.
 * @param root0.onSaved Called after a save.
 */
function ProviderDialog( {
	types,
	editing,
	start,
	onClose,
	onSaved,
}: {
	types: ProviderType[];
	editing: Provider | null;
	start: string;
	onClose: () => void;
	onSaved: () => void;
} ) {
	// Adding offers only what is not on the list yet.
	const offered = editing
		? types.filter( ( one ) => one.id === ( editing.kind ?? editing.id ) )
		: types.filter( ( one ) => ! one.listed && one.editable );
	const [ id, setId ] = useState( editing?.kind ?? editing?.id ?? start );
	const type = types.find( ( one ) => one.id === id ) ?? offered[ 0 ];
	const [ label, setLabel ] = useState(
		editing && editing.label !== editing.type ? editing.label : ''
	);
	const [ model, setModel ] = useState( editing?.model ?? '' );
	const [ key, setKey ] = useState( '' );
	const [ shown, setShown ] = useState( false );
	const [ base, setBase ] = useState( editing?.base ?? '' );
	const [ priceIn, setPriceIn ] = useState(
		editing?.price_in ? String( editing.price_in ) : ''
	);
	const [ priceOut, setPriceOut ] = useState(
		editing?.price_out ? String( editing.price_out ) : ''
	);
	const [ isDefault, setDefault ] = useState( !! editing?.default );
	const [ extra, setExtra ] = useState< Record< string, unknown > >(
		editing?.extra ?? {}
	);
	const [ models, setModels ] = useState< Model[] | null >( null );
	const [ loading, setLoading ] = useState( false );
	const [ testing, setTesting ] = useState( false );
	const [ result, setResult ] = useState< TestResult | null >( null );
	const [ saving, setSaving ] = useState( false );
	const [ errors, setErrors ] = useState< Record< string, string > >( {} );

	if ( ! type ) {
		return null;
	}
	const needsKey = ! type.keyless;
	const choices = ( models ?? type.models ).filter( ( one ) => one.id );
	// A model saved earlier stays choosable even when a list leaves it out.
	if ( model && ! choices.some( ( one ) => one.id === model ) ) {
		choices.unshift( { id: model, label: model } );
	}
	const typed = key.trim() ? { key: key.trim() } : {};
	// Editing talks to the provider; adding, to its kind, with what has
	// been typed so far, since nothing is saved yet.
	const target = editing ? editing.id : type.id;
	const unsaved = editing
		? {}
		: {
				...( base.trim() ? { base: base.trim() } : {} ),
			};
	const showBase =
		type.fields.includes( 'base' ) && ( !! type.many || !! editing?.base );

	const loadModels = async () => {
		setLoading( true );
		try {
			const found = (
				await api.post< { models: Model[]; live: boolean } >(
					`/ai/providers/${ target }/models`,
					{ ...typed, ...unsaved }
				)
			).data;
			setModels( found.models );
			toast.info(
				found.live
					? sprintf(
							/* translators: %d: number of models the provider listed. */
							_n(
								'%d model loaded from the provider.',
								'%d models loaded from the provider.',
								found.models.length,
								'cliezoo'
							),
							found.models.length
						)
					: __(
							'This provider does not list its models; the usual ones are shown.',
							'cliezoo'
						)
			);
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setLoading( false );
		}
	};

	const test = async () => {
		setTesting( true );
		setResult( null );
		try {
			setResult(
				(
					await api.post< TestResult >(
						`/ai/providers/${ target }/test`,
						{ ...typed, ...unsaved, ...( model ? { model } : {} ) }
					)
				).data
			);
		} catch ( error ) {
			setResult( {
				ok: false,
				message: ( error as ApiError ).message,
				ms: 0,
			} );
		} finally {
			setTesting( false );
		}
	};

	const save = async () => {
		setSaving( true );
		setErrors( {} );
		try {
			await api.post( `/ai/providers/${ target }`, {
				label: label.trim(),
				...( type.fields.includes( 'model' ) ? { model } : {} ),
				...( type.fields.includes( 'base' )
					? { base: base.trim() }
					: {} ),
				...typed,
				price_in: Number( priceIn ) || 0,
				price_out: Number( priceOut ) || 0,
				default: isDefault,
				...( Object.keys( extra ).length ? { extra } : {} ),
			} );
			toast.success(
				editing
					? __( 'Provider saved.', 'cliezoo' )
					: __( 'Provider added.', 'cliezoo' )
			);
			onSaved();
			onClose();
		} catch ( error ) {
			const failure = error as ApiError;
			setErrors( failure.fields ?? {} );
			if ( ! Object.keys( failure.fields ?? {} ).length ) {
				toast.error( failure.message );
			}
		} finally {
			setSaving( false );
		}
	};

	return (
		<Dialog
			isOpen
			size="md"
			onOpenChange={ ( open ) => ! open && onClose() }
			title={
				editing
					? __( 'Edit provider', 'cliezoo' )
					: __( 'Add provider', 'cliezoo' )
			}
			footer={ ( close ) => (
				<div className="flex w-full flex-wrap items-center gap-2">
					<Button
						variant="ghost"
						isPending={ testing }
						isDisabled={
							needsKey && ! key.trim() && ! editing?.key_set
						}
						onPress={ test }
					>
						{ __( 'Test connection', 'cliezoo' ) }
					</Button>
					<span className="ms-auto" />
					<Button variant="ghost" onPress={ close }>
						{ __( 'Cancel', 'cliezoo' ) }
					</Button>
					<Button
						variant="primary"
						isPending={ saving }
						onPress={ save }
					>
						{ editing
							? __( 'Save', 'cliezoo' )
							: __( 'Add provider', 'cliezoo' ) }
					</Button>
				</div>
			) }
		>
			<div className="space-y-4">
				<Select
					label={ __( 'Provider', 'cliezoo' ) }
					items={ offered.map( ( one ) => ( {
						id: one.id,
						label: one.label,
					} ) ) }
					selectedKey={ type.id }
					isDisabled={ !! editing || offered.length < 2 }
					onSelectionChange={ ( chosen ) => {
						setId( String( chosen ) );
						setModel( '' );
						setModels( null );
						setResult( null );
					} }
					description={ type.note }
				/>
				<TextField
					label={ __( 'Label', 'cliezoo' ) }
					description={ __(
						'What it is called here, for example “Agency Revoye”.',
						'cliezoo'
					) }
					value={ label }
					onChange={ setLabel }
					maxLength={ 80 }
					placeholder={ type.label }
					errorMessage={ errors.label }
				/>
				{ type.fields.includes( 'model' ) ? (
					<div className="flex items-end gap-2">
						{ /* Nothing to pick from: no list from the provider and
						   no starters. The server takes any name, so it is
						   typed (G-0399). */ }
						{ ! type.lists_models && ! type.models.length ? (
							<TextField
								className="min-w-0 flex-1"
								label={ __( 'Model', 'cliezoo' ) }
								description={ __(
									'The model’s name as the provider writes it. Leave it empty for the provider’s usual one.',
									'cliezoo'
								) }
								value={ model }
								onChange={ setModel }
								maxLength={ 120 }
								errorMessage={ errors.model }
							/>
						) : (
							<Select
								className="min-w-0 flex-1"
								label={ __( 'Model', 'cliezoo' ) }
								items={ [
									{
										id: '',
										label: __(
											'The provider’s usual one',
											'cliezoo'
										),
									},
									...choices,
								] }
								selectedKey={ model }
								onSelectionChange={ ( chosen ) =>
									setModel( String( chosen ?? '' ) )
								}
								errorMessage={ errors.model }
							/>
						) }
						{ type.lists_models && (
							<Button
								icon={
									<RefreshCw size={ 14 } aria-hidden="true" />
								}
								isPending={ loading }
								isDisabled={
									needsKey &&
									! key.trim() &&
									! editing?.key_set
								}
								onPress={ loadModels }
							>
								{ __( 'Load models', 'cliezoo' ) }
							</Button>
						) }
					</div>
				) : (
					<p className="text-sm text-muted">
						{ __(
							'The model is whatever this provider is set up to use.',
							'cliezoo'
						) }
					</p>
				) }
				{ needsKey && (
					<div className="flex items-start gap-2">
						<TextField
							className="min-w-0 flex-1"
							label={ __( 'API key', 'cliezoo' ) }
							type={ shown ? 'text' : 'password' }
							autoComplete="off"
							spellCheck="false"
							value={ key }
							onChange={ setKey }
							maxLength={ 500 }
							placeholder={
								editing?.key_set
									? __(
											'Saved — leave blank to keep it',
											'cliezoo'
										)
									: ''
							}
							description={ __(
								'Encrypted before it is stored. Never shown again in full.',
								'cliezoo'
							) }
							errorMessage={ errors.key }
						/>
						<IconButton
							className="mt-6"
							label={
								shown
									? __( 'Hide the key', 'cliezoo' )
									: __( 'Show the key', 'cliezoo' )
							}
							icon={
								shown ? (
									<EyeOff size={ 15 } aria-hidden="true" />
								) : (
									<Eye size={ 15 } aria-hidden="true" />
								)
							}
							onPress={ () => setShown( ! shown ) }
						/>
					</div>
				) }
				{ showBase && (
					// Revoye's only where one was set before: its address is
					// normally fixed, and this is the way to put it back. A
					// kind added more than once may be anywhere (a gateway, a
					// local model), so it always asks.
					<TextField
						label={ __( 'Address', 'cliezoo' ) }
						description={
							type.keyless
								? __(
										'Where the model answers, for example http://localhost:11434/v1. Plain http:// works for this computer only.',
										'cliezoo'
									)
								: __(
										'Leave empty for the provider’s own address. Only https:// addresses are accepted.',
										'cliezoo'
									)
						}
						value={ base }
						onChange={ setBase }
						maxLength={ 300 }
						errorMessage={ errors.base }
					/>
				) }
				{ /* Nobody is billed here: these are what the provider's
				     own bill says, so the AI log can put a price on what
				     was run. Leave them empty and it says nothing. */ }
				<div className="grid gap-3 sm:grid-cols-2">
					<TextField
						label={ __(
							'Price in, per million tokens',
							'cliezoo'
						) }
						description={ __(
							'US dollars, from your provider’s price list. Optional.',
							'cliezoo'
						) }
						value={ priceIn }
						onChange={ setPriceIn }
						inputMode="decimal"
						maxLength={ 12 }
						errorMessage={ errors.price_in }
					/>
					<TextField
						label={ __(
							'Price out, per million tokens',
							'cliezoo'
						) }
						value={ priceOut }
						onChange={ setPriceOut }
						inputMode="decimal"
						maxLength={ 12 }
						errorMessage={ errors.price_out }
					/>
				</div>
				<Slot< ProviderFormFill >
					name="ai.provider.form"
					badge={ false }
					props={ {
						kind: type.id,
						provider: editing,
						extra,
						onExtra: setExtra,
						errors,
					} }
				/>
				<Checkbox isSelected={ isDefault } onChange={ setDefault }>
					{ __(
						'Use this provider when nothing else is selected',
						'cliezoo'
					) }
				</Checkbox>
				<TestLine result={ result } />
			</div>
		</Dialog>
	);
}

/**
 * One provider on the list.
 *
 * @param root0          Props.
 * @param root0.provider The provider.
 * @param root0.onEdit   Opens it for editing.
 * @param root0.onChange Called after it changed.
 */
function Row( {
	provider,
	onEdit,
	onChange,
}: {
	provider: Provider;
	onEdit: () => void;
	onChange: () => void;
} ) {
	const [ result, setResult ] = useState< TestResult | null >( null );
	const [ testing, setTesting ] = useState( false );
	const [ removing, setRemoving ] = useState( false );

	const test = async () => {
		setTesting( true );
		setResult( null );
		try {
			setResult(
				(
					await api.post< TestResult >(
						`/ai/providers/${ provider.id }/test`
					)
				).data
			);
		} catch ( error ) {
			setResult( {
				ok: false,
				message: ( error as ApiError ).message,
				ms: 0,
			} );
		} finally {
			setTesting( false );
			// A test can mark it, or clear it, as needing attention.
			onChange();
		}
	};
	const makeDefault = async () => {
		try {
			await api.post( `/ai/providers/${ provider.id }/default` );
			onChange();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};
	const remove = async () => {
		try {
			await api.delete( `/ai/providers/${ provider.id }` );
			toast.success( __( 'Provider removed.', 'cliezoo' ) );
			onChange();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	const usage = provider.usage;
	return (
		<li className="space-y-2 py-3">
			<div className="flex flex-wrap items-center gap-x-3 gap-y-1">
				<div className="min-w-0 flex-1">
					<p className="flex flex-wrap items-center gap-2 font-medium">
						{ provider.label }
						{ provider.default && (
							<Badge tone="accent">
								{ __( 'Default', 'cliezoo' ) }
							</Badge>
						) }
						{ provider.attention && (
							<Badge tone="warning">
								{ __( 'Needs attention', 'cliezoo' ) }
							</Badge>
						) }
					</p>
					<p className="text-xs text-muted">
						{ [
							provider.type,
							provider.model ||
								__( 'the provider’s usual model', 'cliezoo' ),
							sprintf(
								/* translators: 1: requests this month, 2: tokens this month, "≈" in front when estimated. */
								__(
									'%1$s requests · %2$s tokens this month',
									'cliezoo'
								),
								formatNumber( usage.requests ),
								( usage.estimated ? '≈' : '' ) +
									formatNumber( usage.tokens )
							),
						].join( ' · ' ) }
					</p>
					<Slot
						name="ai.provider.row"
						badge={ false }
						props={ { provider } }
					/>
				</div>
				<div className="flex flex-wrap gap-1">
					{ provider.editable && (
						<Button size="sm" variant="ghost" onPress={ onEdit }>
							{ __( 'Edit', 'cliezoo' ) }
						</Button>
					) }
					<Button
						size="sm"
						variant="ghost"
						isPending={ testing }
						isDisabled={ ! provider.available }
						onPress={ test }
					>
						{ __( 'Test', 'cliezoo' ) }
					</Button>
					{ ! provider.default && (
						<Button
							size="sm"
							variant="ghost"
							onPress={ makeDefault }
						>
							{ __( 'Set default', 'cliezoo' ) }
						</Button>
					) }
					<Button
						size="sm"
						variant="ghost"
						onPress={ () => setRemoving( true ) }
					>
						{ __( 'Delete', 'cliezoo' ) }
					</Button>
				</div>
			</div>
			{ provider.attention && (
				<Alert tone="warning">
					<p>{ provider.attention.message }</p>
					{ provider.editable && (
						<Button size="sm" className="mt-2" onPress={ onEdit }>
							{ __( 'Edit the provider', 'cliezoo' ) }
						</Button>
					) }
				</Alert>
			) }
			<TestLine result={ result } />
			<ConfirmDialog
				isOpen={ removing }
				onOpenChange={ setRemoving }
				title={ sprintf(
					/* translators: %s: the name of what is being removed. */
					__( 'Remove %s?', 'cliezoo' ),
					provider.label
				) }
				description={
					provider.keyless
						? __(
								'Cliezoo stops using it. It stays set up in WordPress.',
								'cliezoo'
							)
						: __(
								'Its saved key is deleted from this site. You can add it again later.',
								'cliezoo'
							)
				}
				confirmLabel={ __( 'Remove', 'cliezoo' ) }
				onConfirm={ remove }
			/>
		</li>
	);
}

export default function AiProviders() {
	const client = useQueryClient();
	const query = useQuery( {
		queryKey: QUERY,
		queryFn: async () =>
			( await api.get< ProvidersData >( '/ai/providers' ) ).data,
	} );
	const [ dialog, setDialog ] = useState< {
		editing: Provider | null;
		start: string;
	} | null >( null );

	const refresh = () => client.invalidateQueries( { queryKey: [ 'ai' ] } );
	const providers = query.data?.providers ?? [];
	const types = query.data?.types ?? [];
	const addable = types.filter( ( one ) => ! one.listed && one.editable );
	const add = ( start = addable[ 0 ]?.id ?? '' ) =>
		setDialog( { editing: null, start } );

	return (
		<section
			id="ai-providers"
			aria-labelledby="ai-providers-title"
			className="rounded-lg border border-line bg-raised p-5"
		>
			<div className="flex flex-wrap items-start gap-3">
				<div className="min-w-0 flex-1">
					<h2
						id="ai-providers-title"
						className="text-base font-semibold"
					>
						{ __( 'AI Providers', 'cliezoo' ) }
					</h2>
					<p className="mt-1 text-sm text-muted">
						{ __(
							'Connect the AI models that power Cliezoo. You choose which runs, always.',
							'cliezoo'
						) }
					</p>
				</div>
				<Button
					icon={ <Plus size={ 14 } aria-hidden="true" /> }
					isDisabled={ ! addable.some( ( one ) => one.ready ) }
					onPress={ () =>
						add( addable.find( ( one ) => one.ready )?.id )
					}
				>
					{ __( 'Add provider', 'cliezoo' ) }
				</Button>
			</div>

			{ query.isPending && <Skeleton className="mt-4 h-16" /> }
			{ query.error && (
				<Alert tone="error">
					{ ( query.error as ApiError ).message }
				</Alert>
			) }

			{ query.data && ! providers.length && (
				<div className="mt-4 rounded-md border border-dashed border-line p-4 text-sm">
					<p className="font-medium">
						{ __( 'No AI providers yet.', 'cliezoo' ) }
					</p>
					<p className="mt-1 text-muted">
						{ __(
							'Add a provider to turn on AI. Until then, everything works by hand and nothing is sent anywhere.',
							'cliezoo'
						) }
					</p>
					<ul className="mt-3 space-y-2">
						{ addable.map( ( one ) => (
							<li
								key={ one.id }
								className="flex flex-wrap items-center gap-3"
							>
								<Button
									size="sm"
									isDisabled={ ! one.ready }
									onPress={ () => add( one.id ) }
								>
									{ sprintf(
										/* translators: %s: provider name. */
										__( 'Add %s', 'cliezoo' ),
										one.label
									) }
								</Button>
								<span className="min-w-0 flex-1 basis-48 text-xs text-muted">
									{ one.ready
										? one.note
										: __(
												'Set up an AI provider in WordPress at Settings → Connectors first; it then appears here.',
												'cliezoo'
											) }
								</span>
							</li>
						) ) }
					</ul>
				</div>
			) }

			{ !! providers.length && (
				<ul className="mt-2 divide-y divide-line">
					{ providers.map( ( provider ) => (
						<Row
							key={ provider.id }
							provider={ provider }
							onEdit={ () =>
								setDialog( {
									editing: provider,
									start: provider.kind ?? provider.id,
								} )
							}
							onChange={ refresh }
						/>
					) ) }
				</ul>
			) }

			{ dialog && (
				<ProviderDialog
					types={ types }
					editing={ dialog.editing }
					start={ dialog.start }
					onClose={ () => setDialog( null ) }
					onSaved={ refresh }
				/>
			) }
		</section>
	);
}
