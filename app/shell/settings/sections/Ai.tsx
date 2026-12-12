/**
 * Settings → AI: the providers (their own page, above the form, as they
 * save on their own), whether AI is on at all, what it is allowed to be
 * used for, what it may see, and what it has cost.
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	api,
	formatNumber,
	formatRelative,
	getBoot,
	useModule,
	useQuery,
} from '@cliezoo/data';
import {
	Alert,
	Badge,
	Checkbox,
	Skeleton,
	Switch,
	TextField,
} from '@cliezoo/ui';
import { Fieldset, SettingsForm, useSettings } from '../useSettings';
import AiProviders from './AiProviders';

interface Provider {
	id: string;
	label: string;
	available: boolean;
	models: Array< { id: string; label: string } >;
}

interface Catalogue {
	tasks: Task[];
	off: string[];
	providers: Provider[];
}

interface Task {
	id: string;
	label: string;
	/** The kinds of data it sends, in plain words (E-0235). */
	sends?: string[];
	description: string;
	writes: boolean;
}

interface Usage {
	days: number;
	total: { runs: number; tokens: number; cost: number; failures: number };
	by: Array< {
		task: string;
		provider: string;
		runs: number;
		tokens: number;
		/** In millionths of a dollar; 0 when no price has been given. */
		cost: number;
		failures: number;
		kept: number;
		changed: number;
		dropped: number;
	} >;
}

interface Run {
	uid: string;
	label: string;
	place: string;
	who: string;
	provider: string;
	model?: string;
	status: string;
	tokens: number;
	/** In millionths of a dollar; 0 when no price has been given. */
	cost: number;
	estimated: boolean;
	outcome: '' | 'accepted' | 'edited' | 'discarded';
	at: string;
}

/**
 * What something cost, from millionths of a dollar. Nothing is shown
 * when no price has been written down for the provider: a cost of zero
 * would be a claim, and an unknown price is not a claim.
 *
 * @param cost In millionths of a dollar.
 */
function money( cost: number ): string {
	if ( cost <= 0 ) {
		return '';
	}
	const dollars = cost / 1_000_000;
	if ( dollars < 0.01 ) {
		return __( 'under $0.01', 'cliezoo' );
	}
	return sprintf(
		/* translators: %s: an amount in US dollars. */
		__( '$%s', 'cliezoo' ),
		dollars.toFixed( 2 )
	);
}

function outcomeLabel( run: Run ): string {
	if ( 'failed' === run.status ) {
		return __( 'did not work', 'cliezoo' );
	}
	const labels: Record< string, string > = {
		accepted: __( 'kept', 'cliezoo' ),
		edited: __( 'changed, then kept', 'cliezoo' ),
		discarded: __( 'dropped', 'cliezoo' ),
	};
	return labels[ run.outcome ] ?? __( 'not used yet', 'cliezoo' );
}

/**
 * The parts of the workspace with AI writing help, as they are called.
 */
const PLACES = (): Array< { id: string; label: string } > => [
	{ id: 'conversations', label: __( 'Conversations', 'cliezoo' ) },
	{ id: 'requests', label: __( 'Requests', 'cliezoo' ) },
	{ id: 'boards', label: __( 'Tasks', 'cliezoo' ) },
	{ id: 'docs', label: __( 'Docs', 'cliezoo' ) },
	{ id: 'files', label: __( 'Files', 'cliezoo' ) },
	{ id: 'clients', label: __( 'Clients', 'cliezoo' ) },
	{ id: 'contacts', label: __( 'Contacts', 'cliezoo' ) },
	{ id: 'projects', label: __( 'Projects', 'cliezoo' ) },
	{ id: 'milestones', label: __( 'Milestones', 'cliezoo' ) },
];

function Place( {
	id,
	label,
	off,
	onChange,
}: {
	id: string;
	label: string;
	off: boolean;
	onChange: ( on: boolean ) => void;
} ) {
	// Only the parts that are switched on are worth a choice.
	if ( ! useModule( id ) ) {
		return null;
	}
	return (
		<li>
			<Checkbox isSelected={ ! off } onChange={ onChange }>
				{ label }
			</Checkbox>
		</li>
	);
}

export default function Ai() {
	const s = useSettings( 'ai' );
	const v = s.values;
	const on = !! v.enabled;

	const catalogue = useQuery( {
		queryKey: [ 'ai', 'tasks' ],
		queryFn: async () => ( await api.get< Catalogue >( '/ai/tasks' ) ).data,
	} );
	const usage = useQuery( {
		queryKey: [ 'ai', 'usage' ],
		enabled: on,
		queryFn: async () => ( await api.get< Usage >( '/ai/usage' ) ).data,
	} );

	const runs = useQuery( {
		queryKey: [ 'ai', 'runs' ],
		enabled: on,
		queryFn: async () =>
			( await api.get< Run[] >( '/ai/runs', { limit: 25 } ) ).data,
	} );

	const providers = catalogue.data?.providers ?? [];
	const ready = providers.filter( ( provider ) => provider.available );
	const off = ( v.tasks_off as string[] ) ?? [];
	const offIn = ( v.off_in as string[] ) ?? [];
	const togglePlace = ( id: string, allowed: boolean ) =>
		s.set(
			'off_in',
			allowed ? offIn.filter( ( item ) => item !== id ) : [ ...offIn, id ]
		);
	const toggleTask = ( id: string, allowed: boolean ) =>
		s.set(
			'tasks_off',
			allowed ? off.filter( ( item ) => item !== id ) : [ ...off, id ]
		);

	return (
		<div className="space-y-6">
			<AiProviders />
			<SettingsForm state={ s }>
				<Fieldset
					title={ __( 'AI', 'cliezoo' ) }
					description={ __(
						'Off until you turn it on. Nothing is sent anywhere until a provider is set up above.',
						'cliezoo'
					) }
				>
					<Switch
						isSelected={ on }
						onChange={ ( value ) => s.set( 'enabled', value ) }
					>
						{ __( 'Use AI in this workspace', 'cliezoo' ) }
					</Switch>
				</Fieldset>

				{ on && ! ready.length && (
					<Alert tone="warning">
						{ __(
							'No provider is set up yet, so nothing will run. Add one under AI Providers above.',
							'cliezoo'
						) }
					</Alert>
				) }

				<Fieldset
					title={ __( 'What AI may be used for', 'cliezoo' ) }
					description={ __(
						'Each of these is a named task with its own instruction. Turning one off removes it from the app.',
						'cliezoo'
					) }
				>
					<div className="sm:col-span-2">
						{ catalogue.isPending && <Skeleton className="h-20" /> }
						<ul className="space-y-2">
							{ ( catalogue.data?.tasks ?? [] ).map( ( task ) => (
								<li key={ task.id }>
									<Checkbox
										isSelected={ ! off.includes( task.id ) }
										onChange={ ( allowed ) =>
											toggleTask( task.id, allowed )
										}
									>
										<span className="flex flex-wrap items-center gap-2">
											{ task.label }
											{ task.writes && (
												<Badge tone="warning">
													{ __(
														'Changes records',
														'cliezoo'
													) }
												</Badge>
											) }
											<span className="text-xs text-muted">
												{ task.description }
											</span>
										</span>
									</Checkbox>
								</li>
							) ) }
						</ul>
					</div>
				</Fieldset>

				<Fieldset
					title={ __( 'Where AI is offered', 'cliezoo' ) }
					description={ __(
						'Who may use AI is part of each role. Here you choose the parts of the workspace where the AI button appears at all.',
						'cliezoo'
					) }
				>
					<ul className="grid gap-2 sm:col-span-2 sm:grid-cols-2">
						{ PLACES()
							.filter(
								( place ) =>
									'requests' !== place.id ||
									( getBoot().modules ?? [] ).includes(
										'requests'
									)
							)
							.map( ( place ) => (
								<Place
									key={ place.id }
									id={ place.id }
									label={ place.label }
									off={ offIn.includes( place.id ) }
									onChange={ ( allowed ) =>
										togglePlace( place.id, allowed )
									}
								/>
							) ) }
					</ul>
				</Fieldset>

				<Fieldset
					title={ __( 'What leaves the site', 'cliezoo' ) }
					description={ __(
						'AI only ever sees what the person asking can already see.',
						'cliezoo'
					) }
				>
					<div className="space-y-3 sm:col-span-2">
						<Switch
							isSelected={ !! v.mask_personal_data }
							onChange={ ( value ) =>
								s.set( 'mask_personal_data', value )
							}
						>
							{ __(
								'Replace names, emails, phone numbers and amounts before sending',
								'cliezoo'
							) }
						</Switch>
						<Switch
							isSelected={ !! v.keep_prompts }
							onChange={ ( value ) =>
								s.set( 'keep_prompts', value )
							}
						>
							{ __(
								'Keep the text of each request and answer in the log',
								'cliezoo'
							) }
						</Switch>
						<Switch
							isSelected={ !! v.label_ai_content }
							onChange={ ( value ) =>
								s.set( 'label_ai_content', value )
							}
						>
							{ __(
								'Label what AI drafts put in with “Written by AI”',
								'cliezoo'
							) }
						</Switch>
						{ /* What each helper sends, and whether it is masked
						     (E-0235). The exact payload is Pro's preview. */ }
						<details className="rounded border border-line p-3 text-sm">
							<summary className="cursor-pointer font-medium text-fg">
								{ __(
									'What each AI feature sends',
									'cliezoo'
								) }
							</summary>
							<p className="mt-2 text-xs text-muted">
								{ v.mask_personal_data
									? __(
											'Masking is on: names, emails, phone numbers and amounts are replaced in all of it before it is sent.',
											'cliezoo'
										)
									: __(
											'Masking is off: it is sent as written.',
											'cliezoo'
										) }
							</p>
							<ul className="mt-2 space-y-2">
								{ ( catalogue.data?.tasks ?? [] ).map(
									( task ) => (
										<li key={ task.id }>
											<span className="font-medium text-fg">
												{ task.label }
											</span>
											<ul className="ms-4 list-disc text-muted">
												{ ( task.sends ?? [] ).map(
													( kind ) => (
														<li key={ kind }>
															{ kind }
														</li>
													)
												) }
											</ul>
										</li>
									)
								) }
							</ul>
						</details>
					</div>
				</Fieldset>

				<Fieldset
					title={ __( 'Limits', 'cliezoo' ) }
					description={ __(
						'Your own spending limits on an outside service. 0 means no limit.',
						'cliezoo'
					) }
				>
					<TextField
						label={ __( 'Runs per person, per hour', 'cliezoo' ) }
						type="number"
						inputMode="numeric"
						value={ String( v.limit_per_user_hour ?? '' ) }
						onChange={ ( x ) =>
							s.set( 'limit_per_user_hour', Number( x ) || 0 )
						}
						errorMessage={ s.errors.limit_per_user_hour }
					/>
					<TextField
						label={ __(
							'Runs for the workspace, per hour',
							'cliezoo'
						) }
						type="number"
						inputMode="numeric"
						value={ String( v.limit_per_workspace_hour ?? '' ) }
						onChange={ ( x ) =>
							s.set(
								'limit_per_workspace_hour',
								Number( x ) || 0
							)
						}
						errorMessage={ s.errors.limit_per_workspace_hour }
					/>
				</Fieldset>

				{ on && (
					<section className="rounded-lg border border-line bg-raised p-5">
						<h2 className="text-base font-semibold">
							{ __( 'Usage', 'cliezoo' ) }
						</h2>
						{ usage.isPending && (
							<Skeleton className="mt-3 h-16" />
						) }
						{ usage.data && (
							<>
								<p className="mt-1 text-sm text-muted">
									{ sprintf(
										/* translators: 1: runs, 2: tokens, 3: days. */
										__(
											'%1$s runs and about %2$s tokens in the last %3$d days.',
											'cliezoo'
										),
										formatNumber( usage.data.total.runs ),
										formatNumber( usage.data.total.tokens ),
										usage.data.days
									) }
									{ usage.data.total.cost > 0 && (
										<>
											{ ' ' }
											{ sprintf(
												/* translators: %s: an amount of money. */
												__(
													'That is %s at the prices you have given.',
													'cliezoo'
												),
												money( usage.data.total.cost )
											) }
										</>
									) }
									{ usage.data.total.failures > 0 && (
										<>
											{ ' ' }
											{ sprintf(
												/* translators: %d: failures. */
												_n(
													'%d of them did not work.',
													'%d of them did not work.',
													usage.data.total.failures,
													'cliezoo'
												),
												usage.data.total.failures
											) }
										</>
									) }
								</p>
								{ !! usage.data.by.length && (
									<ul className="mt-3 divide-y divide-line text-sm">
										{ usage.data.by.map( ( row ) => (
											<li
												key={ `${ row.task }:${ row.provider }` }
												className="flex flex-wrap items-center gap-3 py-1.5"
											>
												<span className="min-w-0 flex-1 truncate">
													{ row.task }
												</span>
												<span className="text-xs text-muted">
													{ row.provider }
												</span>
												<span className="text-xs text-muted">
													{ sprintf(
														/* translators: 1: runs, 2: tokens. */
														__(
															'%1$s runs · %2$s tokens',
															'cliezoo'
														),
														formatNumber(
															row.runs
														),
														formatNumber(
															row.tokens
														)
													) }
													{ !! money( row.cost ) &&
														' · ' +
															money( row.cost ) }
												</span>
												<span className="text-xs text-muted">
													{ sprintf(
														/* translators: 1: drafts kept as written, 2: drafts changed before use, 3: drafts thrown away. */
														__(
															'kept %1$s · changed %2$s · dropped %3$s',
															'cliezoo'
														),
														formatNumber(
															row.kept
														),
														formatNumber(
															row.changed
														),
														formatNumber(
															row.dropped
														)
													) }
												</span>
											</li>
										) ) }
									</ul>
								) }
								<p className="mt-2 text-xs text-subtle">
									{ __(
										'Token counts are what the provider reported, or our own estimate when it reported none.',
										'cliezoo'
									) }
								</p>
								{ !! runs.data?.length && (
									<>
										<h3 className="mt-4 text-sm font-semibold">
											{ __( 'Latest runs', 'cliezoo' ) }
										</h3>
										<ul className="mt-2 divide-y divide-line text-sm">
											{ runs.data.map( ( run ) => (
												<li
													key={ run.uid }
													className="flex flex-wrap items-center gap-x-3 gap-y-0.5 py-1.5"
												>
													<span className="min-w-0 flex-1 truncate">
														{ run.label }
														{ run.place && (
															<span className="text-muted">
																{ ' · ' }
																{ run.place }
															</span>
														) }
													</span>
													<span className="text-xs text-muted">
														{ run.who }
													</span>
													{ /* Which model, and how much it used: the
													     log has both and the list left them out
													     (E-0237). */ }
													{ !! run.model && (
														<span className="text-xs text-muted">
															{ run.model }
														</span>
													) }
													<span className="text-xs tabular-nums text-muted">
														{ sprintf(
															/* translators: %s: a number of tokens. */
															__(
																'%s tokens',
																'cliezoo'
															),
															formatNumber(
																run.tokens
															)
														) }
													</span>
													{ !! money( run.cost ) && (
														<span className="text-xs tabular-nums text-muted">
															{ money(
																run.cost
															) }
														</span>
													) }
													<span className="text-xs text-muted">
														{ outcomeLabel( run ) }
													</span>
													<span className="text-xs tabular-nums text-subtle">
														{ formatRelative(
															run.at
														) }
													</span>
												</li>
											) ) }
										</ul>
									</>
								) }
							</>
						) }
					</section>
				) }
			</SettingsForm>
		</div>
	);
}
