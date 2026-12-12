/**
 * Settings → External AI agents: letting something else use Cliezoo.
 *
 * The screen is arranged the way somebody's worry is: what can it see, what can
 * it change, and what can it send. The sending group is off behind its own
 * switch, and there is one button that stops everything.
 */
import { useState } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import { humanise } from '../../../packages/app/list/cells';
import { Bot, Copy, KeyRound, Power } from 'lucide-react';
import { api, useQuery, type ApiError } from '@cliezoo/data';
import {
	Alert,
	Badge,
	Button,
	Checkbox,
	Dialog,
	ErrorState,
	Skeleton,
	Switch,
	TextField,
	toast,
} from '@cliezoo/ui';
import { copyText } from '../../../packages/app/copy';

type Tool = {
	tool: string;
	label: string;
	description: string;
	group: string;
	money?: boolean;
	destructive?: boolean;
};

type State = {
	server?: {
		adapter?: boolean;
		enabled?: boolean;
		running?: boolean;
		/** Why it is on and not running, when it is not (G-0565). */
		problem?: string;
		name?: string;
		about?: string;
	};
	agent?: { user?: number; login?: string; role?: string; keys?: number };
	tools?: Tool[];
	on?: string[];
	groups?: Record< string, { label: string; about: string } >;
	sensitive?: boolean;
	/** "search": three tools that find the rest; "every": each on its own. */
	offer?: 'search' | 'every';
	/** Calls a minute and records a write, per agent; 0 is none. */
	limits?: { rate?: number; bulk?: number };
};

type Done = {
	entries?: {
		what: string;
		when: string;
		about: string;
		summary: string;
	}[];
};

type HowTo = {
	local?: { label: string; about: string; json: unknown };
	remote?: { label: string; about: string; json: unknown };
	http?: { label: string; about: string; json: unknown };
};

export default function Agents() {
	const [ busy, setBusy ] = useState( false );
	const [ made, setMade ] = useState< {
		login?: string;
		password?: string;
		about?: string;
	} | null >( null );

	const state = useQuery< State >( {
		queryKey: [ 'mcp', 'state' ],
		queryFn: async () => ( await api.get< State >( '/mcp/state' ) ).data,
	} );

	const done = useQuery< Done >( {
		queryKey: [ 'mcp', 'activity' ],
		queryFn: async () => ( await api.get< Done >( '/mcp/activity' ) ).data,
	} );

	// Always as the agent's own user, whose password reaches only the
	// Cliezoo API (G-0503).
	const howTo = useQuery< HowTo >( {
		queryKey: [ 'mcp', 'how-to-connect' ],
		queryFn: async () =>
			( await api.get< HowTo >( '/mcp/how-to-connect' ) ).data,
	} );

	const put = async ( patch: Record< string, unknown > ) => {
		setBusy( true );
		try {
			// The settings route takes the changes as `values`, as every
			// other settings screen sends them; sent bare, every switch here
			// was refused with "values is a required property".
			await api.patch( '/settings/mcp', { values: patch } );
			state.refetch();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	const setUpAgent = async () => {
		setBusy( true );
		try {
			const { data } = await api.post< {
				login?: string;
				password?: string;
				about?: string;
			} >( '/mcp/agent' );
			setMade( data );
			state.refetch();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	const disconnect = async () => {
		setBusy( true );
		try {
			const { data } = await api.post< { revoked?: number } >(
				'/mcp/disconnect'
			);
			toast.success(
				sprintf(
					/* translators: %d: how many passwords stopped working. */
					__( 'Off, and %d password stopped working.', 'cliezoo' ),
					Number( data.revoked ?? 0 )
				)
			);
			state.refetch();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	if ( state.isPending ) {
		return <Skeleton className="h-96" />;
	}
	if ( state.isError ) {
		return (
			<ErrorState
				error={ state.error }
				onRetry={ () => state.refetch() }
			/>
		);
	}

	const said = state.data ?? {};
	const on = said.on ?? [];
	const tools = said.tools ?? [];

	/**
	 * Turns one tool on or off by name.
	 *
	 * @param tool Which tool.
	 * @param yes  On or off.
	 */
	const setTool = ( tool: string, yes: boolean ) => {
		const next = yes
			? [ ...on, tool ]
			: on.filter( ( one ) => one !== tool );
		// Nothing ticked is said as "none": an empty list is read as the
		// default, which turned every read and safe-write tool back on the
		// moment the last one was switched off (G-0504).
		put( { tools: next.length ? next.join( ',' ) : 'none' } );
	};

	return (
		<div className="space-y-6">
			<section
				aria-label={ __( 'The connection', 'cliezoo' ) }
				className="rounded-lg border border-line bg-surface p-4"
			>
				<h2 className="flex items-center gap-2 text-sm font-semibold text-fg">
					<Bot size={ 15 } aria-hidden="true" />
					{ __( 'The connection', 'cliezoo' ) }
				</h2>
				<p className="mt-1 text-sm text-muted">
					{ String( said.server?.about ?? '' ) }
				</p>

				{ ! said.server?.adapter && (
					<Alert tone="info">
						{ __(
							'Install the MCP Adapter plugin from WordPress.org to carry the connection. Cliezoo provides the tools; the adapter provides the door.',
							'cliezoo'
						) }
					</Alert>
				) }

				<div className="mt-3">
					<Switch
						isSelected={ !! said.server?.enabled }
						isDisabled={ busy || ! said.server?.adapter }
						onChange={ ( yes: boolean ) => put( { enabled: yes } ) }
					>
						{ __( 'Let agents connect to this site', 'cliezoo' ) }
					</Switch>
				</div>
				{ !! said.server?.problem && (
					<div className="mt-3">
						<Alert tone="warning">{ said.server.problem }</Alert>
					</div>
				) }
			</section>

			<section
				aria-label={ __( 'Safety limits', 'cliezoo' ) }
				className="rounded-lg border border-line bg-surface p-4"
			>
				<h2 className="text-sm font-semibold text-fg">
					{ __( 'Safety limits', 'cliezoo' ) }
				</h2>
				<p className="mt-1 text-sm text-muted">
					{ __(
						'For an agent caught in a loop, not a cap on what it may do: over either, it is told to wait or to do it in parts. People using the app are never counted. 0 is no limit.',
						'cliezoo'
					) }
				</p>
				<div className="mt-3 flex flex-wrap gap-3">
					<TextField
						key={ `rate-${ said.limits?.rate ?? '' }` }
						label={ __( 'Calls a minute', 'cliezoo' ) }
						type="number"
						inputMode="numeric"
						defaultValue={ String( said.limits?.rate ?? '' ) }
						isDisabled={ busy }
						onBlur={ ( event ) => {
							const typed = (
								event.target as HTMLInputElement
							 ).value.trim();
							const value = Number( typed );
							// Left empty is not 0, which means no limit at
							// all (G-0563): the saved figure stays.
							if (
								'' !== typed &&
								value >= 0 &&
								value !== said.limits?.rate
							) {
								put( { rate_limit: value } );
							}
						} }
					/>
					<TextField
						key={ `bulk-${ said.limits?.bulk ?? '' }` }
						label={ __( 'Records changed in one call', 'cliezoo' ) }
						type="number"
						inputMode="numeric"
						defaultValue={ String( said.limits?.bulk ?? '' ) }
						isDisabled={ busy }
						onBlur={ ( event ) => {
							const typed = (
								event.target as HTMLInputElement
							 ).value.trim();
							const value = Number( typed );
							if (
								'' !== typed &&
								value >= 0 &&
								value !== said.limits?.bulk
							) {
								put( { bulk_cap: value } );
							}
						} }
					/>
				</div>
			</section>

			<section
				aria-label={ __( 'Who the agent is', 'cliezoo' ) }
				className="rounded-lg border border-line bg-surface p-4"
			>
				<h2 className="text-sm font-semibold text-fg">
					{ __( 'Who the agent is', 'cliezoo' ) }
				</h2>
				<p className="mt-1 text-sm text-muted">
					{ __(
						'An agent acts as a user, so it can never do more than that user could. Give it one of its own: an agent on your own account can do everything you can, for as long as nobody notices.',
						'cliezoo'
					) }
				</p>

				{ !! said.agent?.login && (
					<p className="mt-2 flex flex-wrap items-center gap-2 text-sm text-fg">
						<code>{ said.agent.login }</code>
						<Badge tone="neutral">
							{ /* The role by name, as on the Team page. */ }
							{ 'ai_agent' === said.agent.role
								? __( 'AI Agent', 'cliezoo' )
								: humanise( String( said.agent.role ?? '' ) ) }
						</Badge>
						<span className="text-xs text-muted">
							{ sprintf(
								/* translators: %d: how many application passwords. */
								_n(
									'%d password',
									'%d passwords',
									Number( said.agent.keys ?? 0 ),
									'cliezoo'
								),
								Number( said.agent.keys ?? 0 )
							) }
						</span>
					</p>
				) }

				<Button
					className="mt-3"
					icon={ <KeyRound size={ 15 } aria-hidden="true" /> }
					isDisabled={ busy }
					onPress={ setUpAgent }
				>
					{ said.agent?.login
						? __( 'Give it a new password', 'cliezoo' )
						: __( 'Make it its own user', 'cliezoo' ) }
				</Button>
			</section>

			<section
				aria-label={ __( 'What it may do', 'cliezoo' ) }
				className="rounded-lg border border-line bg-surface p-4"
			>
				<h2 className="text-sm font-semibold text-fg">
					{ __( 'What it may do', 'cliezoo' ) }
				</h2>
				<p className="mt-1 text-sm text-muted">
					{ 'every' === said.offer
						? __(
								'An agent is given every tool below that is on, each on its own. With many on, it is slower and some AI apps take only so many.',
								'cliezoo'
							)
						: __(
								'An agent is given three tools that find, read and use the ones below that are on, so it stays fast however many there are. What it may do is exactly what is ticked.',
								'cliezoo'
							) }
				</p>
				<div className="mt-2">
					<Switch
						isSelected={ 'every' === said.offer }
						isDisabled={ busy }
						onChange={ ( yes: boolean ) =>
							put( { offer: yes ? 'every' : 'search' } )
						}
					>
						{ __( 'Give agents every tool on its own', 'cliezoo' ) }
					</Switch>
				</div>

				{ Object.entries( said.groups ?? {} ).map(
					( [ group, about ] ) => {
						const mine = tools.filter(
							( one ) => one.group === group
						);
						if ( ! mine.length ) {
							return null;
						}
						return (
							<section
								key={ group }
								aria-label={ about.label }
								className="mt-4"
							>
								<h3 className="text-sm font-medium text-fg">
									{ about.label }
								</h3>
								<p className="mb-2 text-xs text-muted">
									{ about.about }
								</p>

								{ 'sensitive' === group && (
									<div className="mb-2">
										<Switch
											isSelected={ !! said.sensitive }
											isDisabled={ busy }
											onChange={ ( yes: boolean ) =>
												put( { sensitive: yes } )
											}
										>
											{ __(
												'Allow these at all',
												'cliezoo'
											) }
										</Switch>
									</div>
								) }

								<ul className="flex flex-col gap-1">
									{ mine.map( ( one ) => (
										<li key={ one.tool }>
											<Checkbox
												isSelected={ on.includes(
													one.tool
												) }
												isDisabled={
													busy ||
													( 'sensitive' === group &&
														! said.sensitive )
												}
												onChange={ ( yes: boolean ) =>
													setTool( one.tool, yes )
												}
											>
												<span className="flex flex-wrap items-baseline gap-2">
													<span className="text-sm text-fg">
														{ one.label }
													</span>
													{ !! one.money && (
														<Badge tone="warning">
															{ __(
																'money',
																'cliezoo'
															) }
														</Badge>
													) }
												</span>
											</Checkbox>
										</li>
									) ) }
								</ul>
							</section>
						);
					}
				) }
			</section>

			<section
				aria-label={ __( 'How to connect', 'cliezoo' ) }
				className="rounded-lg border border-line bg-surface p-4"
			>
				<h2 className="text-sm font-semibold text-fg">
					{ __( 'How to connect', 'cliezoo' ) }
				</h2>

				{ howTo.isPending && <Skeleton className="h-24" /> }

				{ !! howTo.data &&
					( [ 'local', 'remote', 'http' ] as const ).map(
						( which ) => {
							const one = howTo.data?.[ which ];
							if ( ! one ) {
								return null;
							}
							return (
								<div key={ which } className="mt-3">
									<h3 className="text-sm font-medium text-fg">
										{ one.label }
									</h3>
									<p className="text-xs text-muted">
										{ one.about }
									</p>
									<pre className="mt-1 max-h-48 overflow-auto rounded border border-line bg-sunken p-2 text-xs text-fg">
										{ JSON.stringify(
											one.json,
											null,
											'\t'
										) }
									</pre>
									<Button
										size="sm"
										variant="ghost"
										icon={
											<Copy
												size={ 14 }
												aria-hidden="true"
											/>
										}
										onPress={ () =>
											copyText(
												JSON.stringify(
													one.json,
													null,
													'\t'
												),
												__( 'Copied.', 'cliezoo' )
											)
										}
									>
										{ __( 'Copy', 'cliezoo' ) }
									</Button>
								</div>
							);
						}
					) }
			</section>

			<section
				aria-label={ __( 'What it has done', 'cliezoo' ) }
				className="rounded-lg border border-line bg-surface p-4"
			>
				<h2 className="text-sm font-semibold text-fg">
					{ __( 'What it has done', 'cliezoo' ) }
				</h2>
				<p className="mt-1 text-sm text-muted">
					{ __(
						'Every record an agent has changed, newest first. Reading is not listed — looking at a client is not something to answer for, and a list of every glance would bury the changes.',
						'cliezoo'
					) }
				</p>
				{ done.isLoading && <Skeleton className="mt-3 h-16" /> }
				{ ! done.isLoading && ! done.data?.entries?.length && (
					<p className="mt-3 text-sm text-muted">
						{ __(
							'Nothing yet. No agent has changed anything.',
							'cliezoo'
						) }
					</p>
				) }
				{ !! done.data?.entries?.length && (
					<ul className="mt-3 flex flex-col divide-y divide-line">
						{ done.data.entries.map( ( one, at ) => (
							<li
								key={ `${ one.when }-${ at }` }
								className="flex flex-wrap items-baseline gap-x-2 py-2 text-sm"
							>
								<span className="font-medium text-fg">
									{ one.what }
								</span>
								<span className="text-muted">
									{ one.about }
								</span>
								{ '' !== one.summary && (
									<span className="text-fg">
										{ one.summary }
									</span>
								) }
								<span className="ms-auto text-xs text-muted">
									{ one.when }
								</span>
							</li>
						) ) }
					</ul>
				) }
			</section>

			<section
				aria-label={ __( 'Stop everything', 'cliezoo' ) }
				className="rounded-lg border border-danger bg-surface p-4"
			>
				<h2 className="text-sm font-semibold text-fg">
					{ __( 'Stop everything', 'cliezoo' ) }
				</h2>
				<p className="mt-1 text-sm text-muted">
					{ __(
						'Turns the server off and stops the agent’s passwords working. The one button to press when something is behaving oddly — you can set it up again afterwards.',
						'cliezoo'
					) }
				</p>
				<Button
					className="mt-3"
					variant="danger"
					icon={ <Power size={ 15 } aria-hidden="true" /> }
					isDisabled={ busy }
					onPress={ disconnect }
				>
					{ __( 'Disconnect every agent', 'cliezoo' ) }
				</Button>
			</section>

			{ !! made && (
				<Dialog
					isOpen
					onOpenChange={ ( open: boolean ) =>
						! open && setMade( null )
					}
					title={ __( 'The agent’s password', 'cliezoo' ) }
					footer={ ( close ) => (
						<Button variant="primary" onPress={ close }>
							{ __( 'I have copied it', 'cliezoo' ) }
						</Button>
					) }
				>
					<div className="flex flex-col gap-3">
						<Alert tone="warning">
							{ String( made.about ?? '' ) }
						</Alert>
						<p className="text-sm text-fg">
							<code>{ String( made.login ?? '' ) }</code>
						</p>
						<p className="break-all rounded border border-line bg-sunken p-2 font-mono text-sm text-fg">
							{ String( made.password ?? '' ) }
						</p>
						<Button
							icon={ <Copy size={ 15 } aria-hidden="true" /> }
							onPress={ () =>
								copyText(
									String( made.password ?? '' ),
									__( 'Copied.', 'cliezoo' )
								)
							}
						>
							{ __( 'Copy the password', 'cliezoo' ) }
						</Button>
					</div>
				</Dialog>
			) }
		</div>
	);
}
