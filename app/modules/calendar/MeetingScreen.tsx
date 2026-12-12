/**
 * One meeting: what to cover, and what was said.
 *
 * The only reason anybody opens a past meeting is to answer "what did we
 * agree", so the notes are the page rather than a panel on it. What was agreed
 * belongs where it can be found, not in somebody's own notebook.
 */
import { useEffect, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { useParams } from '@tanstack/react-router';
import { CalendarX, Check } from 'lucide-react';
import { api, formatDate, useRecord, type ApiError } from '@cliezoo/data';
import {
	Badge,
	Button,
	ErrorState,
	Skeleton,
	TextField,
	toast,
} from '@cliezoo/ui';
import { PageHeader } from '../../shell/Page';
import { NotesPanel } from '../../packages/app/record/NotesPanel';
import { Slot } from '../../packages/app/slot';
import { RemindersCard } from '../../packages/app/record/RemindersPanel';

type Meeting = Record< string, unknown > & { uid: string; title: string };

const TONE: Record< string, 'accent' | 'success' | 'neutral' > = {
	booked: 'accent',
	done: 'success',
	cancelled: 'neutral',
};

const SAYS = (): Record< string, string > => ( {
	booked: __( 'In the diary', 'cliezoo' ),
	done: __( 'Happened', 'cliezoo' ),
	cancelled: __( 'Called off', 'cliezoo' ),
} );

const PLACES = (): Record< string, string > => ( {
	call: __( 'A phone call', 'cliezoo' ),
	video: __( 'A video call', 'cliezoo' ),
	in_person: __( 'In person', 'cliezoo' ),
	other: __( 'Somewhere else', 'cliezoo' ),
} );

export default function MeetingScreen() {
	const { uid } = useParams( { strict: false } ) as { uid: string };
	const meeting = useRecord< Meeting >( '/meetings', uid );

	const [ agenda, setAgenda ] = useState( '' );
	const [ notes, setNotes ] = useState( '' );
	const [ dirty, setDirty ] = useState( false );
	const [ busy, setBusy ] = useState( false );

	const record = meeting.data;
	const status = String( record?.status ?? 'booked' );
	const detail = String( record?.place_detail ?? '' ).trim();

	useEffect( () => {
		if ( ! dirty && record ) {
			setAgenda( String( record.agenda ?? '' ) );
			setNotes( String( record.notes ?? '' ) );
		}
	}, [ record, dirty ] );

	const save = async () => {
		setBusy( true );
		try {
			await api.patch( `/meetings/${ uid }`, { agenda, notes } );
			toast.success( __( 'Saved.', 'cliezoo' ) );
			setDirty( false );
			meeting.refetch();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	const mark = async ( to: string ) => {
		setBusy( true );
		try {
			await api.patch( `/meetings/${ uid }`, { status: to } );
			meeting.refetch();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	if ( meeting.isPending ) {
		return <Skeleton className="m-4 h-96" />;
	}
	if ( meeting.error ) {
		return (
			<div className="p-4">
				<ErrorState
					error={ meeting.error }
					onRetry={ () => meeting.refetch() }
				/>
			</div>
		);
	}

	return (
		<>
			<PageHeader
				title={ String( record?.title ?? '' ) }
				meta={
					<span className="flex flex-wrap items-center gap-2">
						<Badge tone={ TONE[ status ] ?? 'neutral' }>
							{ SAYS()[ status ] ?? status }
						</Badge>
						{ !! record?.starts_at && (
							<span className="text-xs text-muted">
								{ formatDate( String( record.starts_at ) ) }
							</span>
						) }
						<span className="text-xs text-muted">
							{ sprintf(
								/* translators: %d: how many minutes. */
								__( '%d minutes', 'cliezoo' ),
								Number( record?.minutes ?? 30 )
							) }
						</span>
						<span className="text-xs text-muted">
							{ PLACES()[ String( record?.place ?? '' ) ] ??
								String( record?.place ?? '' ) }
						</span>
						{ /^https:\/\//.test( detail ) ? (
							<a
								href={ detail }
								target="_blank"
								rel="noopener noreferrer"
								className="text-xs"
							>
								{ __( 'Join the call', 'cliezoo' ) }{ ' ' }
								<span className="sr-only">
									{ __( '(opens in a new tab)', 'cliezoo' ) }
								</span>
							</a>
						) : (
							!! detail && (
								<span className="text-xs text-muted">
									{ detail }
								</span>
							)
						) }
					</span>
				}
				actions={
					<>
						<Slot
							name="meeting.detail"
							variant="chip"
							props={ { meeting: uid } }
						/>
						{ 'booked' === status && (
							<>
								<Button
									icon={
										<Check size={ 15 } aria-hidden="true" />
									}
									isDisabled={ busy }
									onPress={ () => mark( 'done' ) }
								>
									{ __( 'It happened', 'cliezoo' ) }
								</Button>
								<Button
									icon={
										<CalendarX
											size={ 15 }
											aria-hidden="true"
										/>
									}
									isDisabled={ busy }
									onPress={ () => mark( 'cancelled' ) }
								>
									{ __( 'Call it off', 'cliezoo' ) }
								</Button>
							</>
						) }
					</>
				}
			/>

			<div className="grid gap-4 p-4 lg:grid-cols-[2fr_1fr]">
				<section
					aria-label={ __( 'What was said', 'cliezoo' ) }
					className="flex flex-col gap-3 rounded-lg border border-line bg-surface p-4"
				>
					<TextField
						label={ __( 'What to cover', 'cliezoo' ) }
						value={ agenda }
						onChange={ ( said: string ) => {
							setAgenda( said );
							setDirty( true );
						} }
					/>
					<TextField
						label={ __( 'What was said', 'cliezoo' ) }
						value={ notes }
						onChange={ ( said: string ) => {
							setNotes( said );
							setDirty( true );
						} }
						description={ __(
							'What was agreed belongs where the next person can find it, not in your own notebook.',
							'cliezoo'
						) }
					/>
					<div>
						<Button
							variant="primary"
							isDisabled={ busy || ! dirty }
							onPress={ save }
						>
							{ dirty
								? __( 'Save', 'cliezoo' )
								: __( 'Saved', 'cliezoo' ) }
						</Button>
					</div>
				</section>

				<div className="flex flex-col gap-4">
					{ !! record?.by_name && (
						<section
							aria-label={ __( 'Who booked it', 'cliezoo' ) }
							className="rounded-lg border border-line bg-surface p-4"
						>
							<h2 className="mb-1 text-sm font-semibold text-fg">
								{ __( 'Who booked it', 'cliezoo' ) }
							</h2>
							<p className="text-sm text-fg">
								{ String( record.by_name ) }
							</p>
							{ !! record?.by_email && (
								<p className="text-xs text-muted">
									{ String( record.by_email ) }
								</p>
							) }
							{ !! record?.their_zone && (
								<p className="mt-1 text-xs text-muted">
									{ sprintf(
										/* translators: %s: a timezone name. */
										__( 'Their clock: %s', 'cliezoo' ),
										String( record.their_zone )
									) }
								</p>
							) }
						</section>
					) }

					{ !! record?.why_off && (
						<section
							aria-label={ __(
								'Why it was called off',
								'cliezoo'
							) }
							className="rounded-lg border border-line bg-surface p-4"
						>
							<h2 className="mb-1 text-sm font-semibold text-fg">
								{ __( 'Why it was called off', 'cliezoo' ) }
							</h2>
							<p className="text-sm text-fg">
								{ String( record.why_off ) }
							</p>
						</section>
					) }

					<NotesPanel type="meetings" uid={ uid } />
					<RemindersCard type="meetings" uid={ uid } />
				</div>
			</div>
		</>
	);
}
