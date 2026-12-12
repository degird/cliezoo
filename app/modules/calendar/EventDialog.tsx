/**
 * Putting something on the calendar.
 *
 * Three things can be added by hand — an event, a meeting, a day off — and the
 * rest of the calendar is other records' dates, which are changed where those
 * records live. Its own component, mounted only while open, so its fields start
 * empty every time.
 */
import { useState } from 'react';
import { __ } from '@wordpress/i18n';
import { api, type ApiError } from '@cliezoo/data';
import {
	Button,
	Checkbox,
	Dialog,
	Select,
	TextField,
	toast,
} from '@cliezoo/ui';

const KINDS = () => [
	{ id: 'events', label: __( 'Something in the diary', 'cliezoo' ) },
	{ id: 'meetings', label: __( 'A meeting', 'cliezoo' ) },
	{ id: 'time_off', label: __( 'A day off', 'cliezoo' ) },
];

const PLACES = () => [
	{ id: 'video', label: __( 'A video call', 'cliezoo' ) },
	{ id: 'call', label: __( 'A phone call', 'cliezoo' ) },
	{ id: 'in_person', label: __( 'In person', 'cliezoo' ) },
	{ id: 'other', label: __( 'Somewhere else', 'cliezoo' ) },
];

/**
 * The dialog.
 *
 * @param root0         Props.
 * @param root0.onClose Called when it should go away.
 * @param root0.onSaved Called once something has been added.
 */
export function EventDialog( {
	onClose,
	onSaved,
}: {
	onClose: () => void;
	onSaved: () => void;
} ) {
	const [ kind, setKind ] = useState( 'events' );
	const [ title, setTitle ] = useState( '' );
	const [ when, setWhen ] = useState( '' );
	const [ until, setUntil ] = useState( '' );
	// Half of one day off: which half, or the whole day.
	const [ half, setHalf ] = useState( '' );
	const [ allDay, setAllDay ] = useState( false );
	const [ minutes, setMinutes ] = useState( '30' );
	const [ place, setPlace ] = useState( 'video' );
	const [ busy, setBusy ] = useState( false );

	const ready =
		'time_off' === kind ? '' !== when : '' !== title.trim() && '' !== when;

	const save = async () => {
		if ( busy ) {
			return;
		}
		setBusy( true );
		try {
			if ( 'time_off' === kind ) {
				const single =
					! until || until.slice( 0, 10 ) === when.slice( 0, 10 );
				await api.post( '/time_off', {
					starts_on: when.slice( 0, 10 ),
					ends_on: ( until || when ).slice( 0, 10 ),
					...( single && half ? { half_day: true, half } : {} ),
				} );
			} else if ( 'meetings' === kind ) {
				await api.post( '/meetings', {
					title,
					starts_at: when,
					minutes: Number( minutes ) || 30,
					place,
				} );
			} else {
				await api.post( '/events', {
					title,
					starts_at: when,
					ends_at: until || null,
					all_day: allDay,
				} );
			}
			onSaved();
			onClose();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	return (
		<Dialog
			isOpen
			onOpenChange={ ( open: boolean ) => ! open && onClose() }
			title={ __( 'Add something', 'cliezoo' ) }
			footer={ ( close ) => (
				<>
					<Button variant="ghost" onPress={ close }>
						{ __( 'Cancel', 'cliezoo' ) }
					</Button>
					<Button
						variant="primary"
						isDisabled={ busy || ! ready }
						onPress={ save }
					>
						{ __( 'Put it in', 'cliezoo' ) }
					</Button>
				</>
			) }
		>
			<div className="flex flex-col gap-3">
				<Select
					label={ __( 'What kind', 'cliezoo' ) }
					selectedKey={ kind }
					onSelectionChange={ ( key ) => setKind( String( key ) ) }
					items={ KINDS() }
				/>

				{ 'time_off' !== kind && (
					<TextField
						label={ __( 'What it is', 'cliezoo' ) }
						value={ title }
						onChange={ setTitle }
					/>
				) }

				<TextField
					label={
						'time_off' === kind
							? __( 'First day off', 'cliezoo' )
							: __( 'When it starts', 'cliezoo' )
					}
					type={
						'time_off' === kind || allDay
							? 'date'
							: 'datetime-local'
					}
					value={ when }
					onChange={ setWhen }
				/>

				{ 'meetings' === kind && (
					<>
						<TextField
							label={ __( 'How many minutes', 'cliezoo' ) }
							type="number"
							value={ minutes }
							onChange={ setMinutes }
						/>
						<Select
							label={ __( 'Where', 'cliezoo' ) }
							selectedKey={ place }
							onSelectionChange={ ( key ) =>
								setPlace( String( key ) )
							}
							items={ PLACES() }
						/>
					</>
				) }

				{ 'events' === kind && (
					<>
						<Checkbox
							isSelected={ allDay }
							onChange={ ( yes: boolean ) => setAllDay( yes ) }
						>
							{ __( 'All day', 'cliezoo' ) }
						</Checkbox>
						<TextField
							label={ __( 'When it ends', 'cliezoo' ) }
							type={ allDay ? 'date' : 'datetime-local' }
							value={ until }
							onChange={ setUntil }
							description={ __(
								'Left empty, it is an hour — or the one day.',
								'cliezoo'
							) }
						/>
					</>
				) }

				{ 'time_off' === kind && (
					<TextField
						label={ __( 'Last day off', 'cliezoo' ) }
						type="date"
						value={ until }
						onChange={ setUntil }
						description={ __(
							'Left empty, it is the one day.',
							'cliezoo'
						) }
					/>
				) }
				{ 'time_off' === kind &&
					( ! until ||
						until.slice( 0, 10 ) === when.slice( 0, 10 ) ) && (
						<Select
							label={ __( 'How much of it', 'cliezoo' ) }
							selectedKey={ half || 'whole' }
							onSelectionChange={ ( key ) =>
								setHalf( 'whole' === key ? '' : String( key ) )
							}
							items={ [
								{
									id: 'whole',
									label: __( 'The whole day', 'cliezoo' ),
								},
								{
									id: 'morning',
									label: __( 'Only the morning', 'cliezoo' ),
								},
								{
									id: 'afternoon',
									label: __(
										'Only the afternoon',
										'cliezoo'
									),
								},
							] }
							description={ __(
								'Booking pages keep the other half open.',
								'cliezoo'
							) }
						/>
					) }
			</div>
		</Dialog>
	);
}
