/**
 * Settings → Time: the one rate to fall back on, and two habits.
 *
 * Deliberately short. The rate hierarchy — per member, per role, per
 * client — is Pro. What Free needs is a number to use when neither the
 * service nor the project has said anything, so that an hour logged
 * against nothing at all is still worth something.
 */
import { __ } from '@wordpress/i18n';
import { Switch, TextField } from '@cliezoo/ui';
import { Fieldset, SettingsForm, useSettings } from '../useSettings';

export default function Time() {
	const s = useSettings( 'time' );
	const v = s.values;

	return (
		<SettingsForm state={ s }>
			<Fieldset
				title={ __( 'What an hour is worth', 'cliezoo' ) }
				description={ __(
					'Used when the service and the project have both said nothing. It is written onto the entry when it is saved, so changing it later does not rewrite work a client has already been told about.',
					'cliezoo'
				) }
			>
				<TextField
					label={ __( 'Default rate', 'cliezoo' ) }
					type="number"
					description={ __(
						'In minor units — 9000 is £90.00 an hour.',
						'cliezoo'
					) }
					value={ String( ( v.default_rate as number ) ?? 0 ) }
					onChange={ ( x: string ) =>
						s.set( 'default_rate', Number( x ) || 0 )
					}
				/>
			</Fieldset>

			<Fieldset title={ __( 'Forgotten timers', 'cliezoo' ) }>
				<TextField
					label={ __( 'Stop a timer after (hours)', 'cliezoo' ) }
					type="number"
					description={ __(
						'A timer left running is stopped here, and whoever ran it is asked to keep, trim or throw it away. Between 1 and 24.',
						'cliezoo'
					) }
					value={ String( ( v.cap_hours as number ) ?? 12 ) }
					onChange={ ( x: string ) =>
						s.set(
							'cap_hours',
							Math.max( 1, Math.min( 24, Number( x ) || 12 ) )
						)
					}
					errorMessage={ s.errors.cap_hours }
				/>
			</Fieldset>

			<Fieldset title={ __( 'Habits', 'cliezoo' ) }>
				{ /* One cell: in a two-column card the hint stays under its switch. */ }
				<div className="space-y-2">
					<Switch
						isSelected={ !! v.billable_first }
						onChange={ ( x: boolean ) =>
							s.set( 'billable_first', x )
						}
					>
						{ __(
							'New time is billable unless said otherwise',
							'cliezoo'
						) }
					</Switch>
					<p className="text-sm text-muted">
						{ __(
							'A studio that mostly does retained work turns this off and stops ticking a box all day.',
							'cliezoo'
						) }
					</p>
				</div>
				{ /* One cell: in a two-column card the hint stays under its switch. */ }
				<div className="space-y-2">
					<Switch
						isSelected={ !! v.show_notes }
						onChange={ ( x: boolean ) => s.set( 'show_notes', x ) }
					>
						{ __(
							'Show the notes on an entry to clients',
							'cliezoo'
						) }
					</Switch>
					<p className="text-sm text-muted">
						{ __(
							'Only for clients whose portal has time turned on at all, and only for hours that have been approved or billed.',
							'cliezoo'
						) }
					</p>
				</div>
			</Fieldset>
		</SettingsForm>
	);
}
