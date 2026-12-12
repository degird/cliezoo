/**
 * The licence notice Cliezoo Pro asks for, to whoever manages the licence:
 * trial days left, renew after expiry (features still on), expired (Pro's
 * features paused), auto-renewal off before the end date, and renews soon.
 * "Hide for 30 days" hides it for this person. Cliezoo itself decides
 * nothing here: the notice comes from Pro in the boot data.
 */
import { useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { KeyRound } from 'lucide-react';
import {
	api,
	getBoot,
	useSession,
	type ProLicence,
	type ProLicenceNotice,
} from '@cliezoo/data';
import { Button, toast } from '@cliezoo/ui';

/**
 * A date as the site shows it: YYYY-MM-DD.
 *
 * @param date ISO 8601 date.
 */
function day( date: string | null ): string {
	return ( date ?? '' ).slice( 0, 10 );
}

/**
 * What the notice says.
 *
 * @param notice The notice.
 */
export function noticeText( notice: ProLicenceNotice ): string {
	switch ( notice.kind ) {
		case 'trial':
			return sprintf(
				/* translators: %d: days left. */
				__(
					'Pro trial: %d days left. When the trial ends, Pro features pause and your data is kept.',
					'cliezoo'
				),
				notice.days ?? 0
			);
		case 'renew':
			return sprintf(
				/* translators: %s: date. */
				__(
					'Your licence expired on %s. Your plan keeps Pro features on after expiry, but updates and support stopped.',
					'cliezoo'
				),
				day( notice.date )
			);
		case 'expired':
			return sprintf(
				/* translators: %s: date. */
				__(
					'Your licence expired on %s. Pro features are paused; your data and settings are kept. Renew, then activate the licence again.',
					'cliezoo'
				),
				day( notice.date )
			);
		case 'ending':
			return sprintf(
				/* translators: %s: date. */
				__(
					'Auto-renewal is off. Your licence ends on %s. What stops then depends on your plan.',
					'cliezoo'
				),
				day( notice.date )
			);
		default:
			return sprintf(
				/* translators: %s: date. */
				__( 'Your licence renews on %s.', 'cliezoo' ),
				day( notice.date )
			);
	}
}

/**
 * Where the notice's link goes: buy after a trial, the customer portal for
 * a licence the site no longer holds, the licence page otherwise.
 *
 * @param licence The licence.
 */
export function noticeUrl( licence: ProLicence ): string | undefined {
	const kind = licence.notice?.kind;
	if ( 'trial' === kind ) {
		return licence.links.upgrade ?? licence.links.account;
	}
	if ( 'expired' === kind ) {
		return licence.links.portal ?? licence.links.account;
	}
	return licence.links.account;
}

export default function LicenceBanner() {
	const licence = useSession( ( s ) => s.boot.pro.licenceState );
	const [ busy, setBusy ] = useState( false );
	const notice = licence?.notice;
	if ( ! licence || ! notice ) {
		return null;
	}
	const warning = 'renew' === notice.kind || 'expired' === notice.kind;
	const url = noticeUrl( licence );
	const hide = async () => {
		setBusy( true );
		try {
			await api.post( '/pro/licence/notice', { kind: notice.kind } );
			const boot = getBoot();
			useSession.getState().setBoot( {
				...boot,
				pro: {
					...boot.pro,
					licenceState: { ...licence, notice: null },
				},
			} );
		} catch ( error ) {
			toast.error( ( error as Error ).message );
		} finally {
			setBusy( false );
		}
	};
	return (
		<div
			role="status"
			className={
				warning
					? 'flex flex-wrap items-center gap-3 border-b border-warning/30 bg-warning-subtle px-4 py-2.5 text-sm text-fg sm:px-6'
					: 'flex flex-wrap items-center gap-3 border-b border-line bg-raised px-4 py-2.5 text-sm text-fg sm:px-6'
			}
		>
			<KeyRound
				size={ 18 }
				className={
					warning ? 'shrink-0 text-warning' : 'shrink-0 text-muted'
				}
				aria-hidden="true"
			/>
			<p className="min-w-0 flex-1">
				<strong className="font-semibold">
					{ 'trial' === notice.kind
						? __( 'Pro trial', 'cliezoo' )
						: __( 'Licence', 'cliezoo' ) }
				</strong>{ ' ' }
				{ noticeText( notice ) }
			</p>
			{ url && (
				<a
					className="font-medium text-accent-fg underline"
					href={ url }
				>
					{ 'trial' === notice.kind
						? __( 'Buy a licence', 'cliezoo' )
						: __( 'Renew', 'cliezoo' ) }
				</a>
			) }
			<Button size="sm" isDisabled={ busy } onPress={ hide }>
				{ __( 'Hide for 30 days', 'cliezoo' ) }
			</Button>
		</div>
	);
}
