/**
 * Upgrade: everything Cliezoo Pro adds, grouped, straight from the static
 * manifest in the boot data. Text only — no Pro code, no fake features, and
 * nothing to see once Pro is active and licensed.
 */
import { useMemo, useState } from 'react';
import { __ } from '@wordpress/i18n';
import { ExternalLink, Sparkles } from 'lucide-react';
import { getBoot, useSession, type ProFeature } from '@cliezoo/data';
import { Button, EmptyState, ProChip, SearchField } from '@cliezoo/ui';
import { Page, PageHeader } from '../Page';

const GROUPS = (): Record< string, string > => ( {
	ai: __( 'AI', 'cliezoo' ),
	platform: __( 'Platform', 'cliezoo' ),
	clients: __( 'Clients', 'cliezoo' ),
	projects: __( 'Projects', 'cliezoo' ),
	tasks: __( 'Tasks', 'cliezoo' ),
	time: __( 'Time', 'cliezoo' ),
	invoices: __( 'Invoices', 'cliezoo' ),
	payments: __( 'Payments', 'cliezoo' ),
	documents: __( 'Documents', 'cliezoo' ),
	files: __( 'Files', 'cliezoo' ),
	forms: __( 'Forms', 'cliezoo' ),
	email: __( 'Email', 'cliezoo' ),
	messages: __( 'Messages', 'cliezoo' ),
	calendar: __( 'Calendar', 'cliezoo' ),
	reports: __( 'Reports', 'cliezoo' ),
	data: __( 'Data', 'cliezoo' ),
} );

function groupLabel( group: string ): string {
	return (
		GROUPS()[ group ] ??
		( group
			? group.charAt( 0 ).toUpperCase() + group.slice( 1 )
			: __( 'More', 'cliezoo' ) )
	);
}

function matches( feature: ProFeature, term: string ): boolean {
	const q = term.trim().toLowerCase();
	return (
		! q ||
		feature.label.toLowerCase().includes( q ) ||
		( feature.description ?? '' ).toLowerCase().includes( q )
	);
}

/**
 * What the page says when it has no features to list.
 *
 * @param active  Whether Pro is active and licensed.
 * @param licence What licenses it.
 */
function emptyText( active: boolean, licence?: string ): string {
	if ( ! active ) {
		return __( 'Pro information is hidden on this workspace.', 'cliezoo' );
	}
	// Never let a stand-in licence pass for a real one.
	if ( 'development' === licence ) {
		return __(
			'It is running on a development licence, which works only on a local or development site. A live site needs a real licence.',
			'cliezoo'
		);
	}
	return __( 'You already have everything on this page.', 'cliezoo' );
}

/**
 * Why an installed Pro is not licensed, from what Pro reports; the plain
 * line when it reports nothing more.
 *
 * @param code Pro's message key.
 */
export function licenceMessage( code?: string ): string {
	switch ( code ) {
		case 'pro_licence_expired':
		case 'pro_expired_blocked':
			return __(
				'Your Cliezoo Pro licence has expired, so its features are paused. Your data and settings are kept. Renew, then activate the licence again.',
				'cliezoo'
			);
		case 'pro_revoked':
			return __(
				'Your Cliezoo Pro licence was cancelled, so its features are off. Your data and settings are kept.',
				'cliezoo'
			);
		case 'pro_trial_ended':
			return __(
				'Your Cliezoo Pro trial has ended, so its features are paused. Your data is kept: buy a licence to carry on.',
				'cliezoo'
			);
		case 'pro_deactivated':
			return __(
				'The Cliezoo Pro licence was deactivated on this site. Activate it again to turn Pro back on.',
				'cliezoo'
			);
		case 'pro_sdk_unavailable':
			return __(
				'Cliezoo Pro cannot check its licence right now. Reinstall Cliezoo Pro if this stays.',
				'cliezoo'
			);
		default:
			return __(
				'Cliezoo Pro is installed but not licensed yet.',
				'cliezoo'
			);
	}
}

/**
 * The strip's button.
 *
 * @param needsLicence Pro is installed but not licensed.
 * @param renew        Its licence expired.
 * @param buy          A new licence is bought (trial ended, cancelled).
 */
function buttonLabel(
	needsLicence: boolean,
	renew: boolean,
	buy: boolean
): string {
	if ( ! needsLicence ) {
		return __( 'See plans', 'cliezoo' );
	}
	if ( buy ) {
		return __( 'Buy a licence', 'cliezoo' );
	}
	return renew
		? __( 'Renew licence', 'cliezoo' )
		: __( 'Activate licence', 'cliezoo' );
}

export default function Upgrade() {
	const pro = useSession( ( s ) => s.boot.pro );
	const [ term, setTerm ] = useState( '' );
	const groups = useMemo( () => {
		const out = new Map< string, ProFeature[] >();
		for ( const feature of pro.manifest ) {
			if ( ! matches( feature, term ) ) {
				continue;
			}
			const list = out.get( feature.group ) ?? [];
			list.push( feature );
			out.set( feature.group, list );
		}
		return [ ...out.entries() ].sort( ( a, b ) =>
			groupLabel( a[ 0 ] ).localeCompare( groupLabel( b[ 0 ] ) )
		);
	}, [ pro.manifest, term ] );

	const total = pro.manifest.length;
	const needsLicence = !! pro.installed && ! pro.licensed;
	const code = pro.licenceState?.message_code;
	// An expired licence the site no longer holds is renewed in the
	// customer portal; a cancelled one or an ended trial is bought again.
	let licenceTarget = pro.licenceUrl;
	if (
		( 'pro_licence_expired' === code || 'pro_expired_blocked' === code ) &&
		pro.licenceState?.links.portal
	) {
		licenceTarget = pro.licenceState.links.portal;
	} else if ( 'pro_trial_ended' === code || 'pro_revoked' === code ) {
		licenceTarget = pro.upgradeUrl;
	}
	const renew =
		'pro_licence_expired' === code || 'pro_expired_blocked' === code;

	return (
		<>
			<PageHeader
				title={ __( 'Cliezoo Pro', 'cliezoo' ) }
				meta={ __(
					'Everything Pro adds to what you already have',
					'cliezoo'
				) }
			/>
			<Page>
				{ ! total ? (
					<EmptyState
						icon={ <Sparkles size={ 22 } aria-hidden="true" /> }
						title={
							pro.active
								? __( 'Cliezoo Pro is active', 'cliezoo' )
								: __( 'Nothing to show', 'cliezoo' )
						}
					>
						{ emptyText( pro.active, pro.licence ) }
					</EmptyState>
				) : (
					<div className="space-y-6">
						<div className="flex flex-wrap items-center gap-3 rounded-lg border border-line bg-raised p-4">
							<p className="min-w-0 flex-1 text-sm text-muted">
								{ needsLicence
									? licenceMessage( code )
									: __(
											'Cliezoo Pro is an add-on. Everything you have now keeps working exactly as it does today.',
											'cliezoo'
										) }
							</p>
							<Button
								variant="primary"
								icon={
									<ExternalLink
										size={ 14 }
										aria-hidden="true"
									/>
								}
								onPress={ () =>
									window.open(
										needsLicence
											? licenceTarget ||
													getBoot().pro.upgradeUrl
											: pro.upgradeUrl,
										'_blank',
										'noopener'
									)
								}
							>
								{ buttonLabel(
									needsLicence,
									renew,
									licenceTarget === pro.upgradeUrl
								) }
							</Button>
						</div>

						<SearchField
							label={ __( 'Search Pro features', 'cliezoo' ) }
							className="max-w-md"
							value={ term }
							onChange={ setTerm }
							placeholder={ __(
								'Search what Pro adds…',
								'cliezoo'
							) }
						/>

						{ ! groups.length && (
							<p className="text-sm text-muted">
								{ __(
									'Nothing matches those words.',
									'cliezoo'
								) }
							</p>
						) }

						{ groups.map( ( [ group, features ] ) => (
							<section
								key={ group }
								aria-labelledby={ `pro-${ group }` }
							>
								<h2
									id={ `pro-${ group }` }
									className="mb-2 flex items-center gap-2 text-sm font-semibold text-fg"
								>
									{ groupLabel( group ) }
									<ProChip />
								</h2>
								<ul className="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
									{ features.map( ( feature ) => (
										<li
											key={ feature.id }
											className="rounded-lg border border-line bg-raised p-4"
										>
											<p className="text-sm font-medium text-fg">
												{ feature.label }
											</p>
											{ feature.description && (
												<p className="mt-1 text-sm text-muted">
													{ feature.description }
												</p>
											) }
											{ feature.example && (
												<p className="mt-1 text-xs text-subtle">
													{ feature.example }
												</p>
											) }
											{ feature.docs && (
												<a
													href={ feature.docs }
													target="_blank"
													rel="noreferrer noopener"
													className="mt-2 inline-flex items-center gap-1 text-xs font-medium text-accent-fg hover:underline"
												>
													{ __(
														'Learn more',
														'cliezoo'
													) }
													<ExternalLink
														size={ 12 }
														aria-hidden="true"
													/>
												</a>
											) }
										</li>
									) ) }
								</ul>
							</section>
						) ) }
					</div>
				) }
			</Page>
		</>
	);
}
