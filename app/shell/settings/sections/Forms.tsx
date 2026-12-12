/**
 * Settings → Forms: what happens to an answer, and how long a robot has to
 * fill one in.
 *
 * All four of these were in the settings schema and reachable over REST, and
 * no screen offered any of them — including the anti-robot floor, which is the
 * one setting on this page a studio may genuinely need to change: a form with
 * two questions can be finished honestly in under a second, and turning that
 * person away is worse than letting a robot past the one check the hidden
 * field also covers.
 */
import { __ } from '@wordpress/i18n';
import { Switch, TextField } from '@cliezoo/ui';
import { Fieldset, SettingsForm, useSettings } from '../useSettings';

export default function Forms() {
	const s = useSettings( 'forms' );
	const v = s.values;

	return (
		<SettingsForm state={ s }>
			<Fieldset
				title={ __( 'When somebody answers a form', 'cliezoo' ) }
				description={ __(
					'What every form falls back to. A form can say something different for itself.',
					'cliezoo'
				) }
			>
				<TextField
					label={ __( 'Tell this address', 'cliezoo' ) }
					type="email"
					description={ __(
						'Left empty, the notice goes to whoever owns the form.',
						'cliezoo'
					) }
					value={ String( v.notify ?? '' ) }
					onChange={ ( x: string ) => s.set( 'notify', x ) }
				/>
				<TextField
					label={ __( 'What to say afterwards', 'cliezoo' ) }
					description={ __(
						'Shown on the page once it has been sent. Left empty, it says thank you.',
						'cliezoo'
					) }
					value={ String( v.thanks ?? '' ) }
					onChange={ ( x: string ) => s.set( 'thanks', x ) }
				/>
				{ /* One cell: in a two-column card the hint stays under its switch. */ }
				<div className="space-y-2">
					<Switch
						isSelected={ !! v.acknowledge }
						onChange={ ( x: boolean ) => s.set( 'acknowledge', x ) }
					>
						{ __(
							'Email whoever answered to say you have it',
							'cliezoo'
						) }
					</Switch>
					<p className="text-sm text-muted">
						{ __(
							'Worth leaving on. Somebody who hears nothing assumes it did not work and fills the form in again, which is how one enquiry becomes three.',
							'cliezoo'
						) }
					</p>
				</div>
			</Fieldset>

			<Fieldset
				title={ __( 'Keeping robots out', 'cliezoo' ) }
				description={ __(
					'Built in, and none of it a puzzle for the person filling the form in: a field nobody can see, how long the page was open, and how many answers an hour are taken. Whoever answered is emailed at most three times an hour, whatever is sent. A robot is never told which check it failed, because a robot told why is a robot that comes back working.',
					'cliezoo'
				) }
			>
				<TextField
					label={ __( 'Least time on the page', 'cliezoo' ) }
					type="number"
					description={ __(
						'Seconds before an answer is accepted. One second is the default and it is deliberately low: somebody with autofill can finish a short form quickly, and turning that person away is worse than letting a robot past the check the hidden field also covers. Raise it if you are being flooded.',
						'cliezoo'
					) }
					value={ String( ( v.least_seconds as number ) ?? 1 ) }
					onChange={ ( x: string ) =>
						s.set( 'least_seconds', Number( x ) || 0 )
					}
				/>
				<TextField
					label={ __(
						'Answers one visitor may send a form, per hour',
						'cliezoo'
					) }
					type="number"
					description={ __(
						'Counted by address, form by form. 0 turns the limit off.',
						'cliezoo'
					) }
					value={ String( ( v.per_visitor_hour as number ) ?? 10 ) }
					onChange={ ( x: string ) =>
						s.set(
							'per_visitor_hour',
							Math.max( 0, Number( x ) || 0 )
						)
					}
				/>
				<TextField
					label={ __(
						'Answers the whole site takes, per hour',
						'cliezoo'
					) }
					type="number"
					description={ __(
						'Every form together, from everybody. Over it, people are asked to try again later. 0 turns the limit off.',
						'cliezoo'
					) }
					value={ String( ( v.per_site_hour as number ) ?? 200 ) }
					onChange={ ( x: string ) =>
						s.set(
							'per_site_hour',
							Math.max( 0, Number( x ) || 0 )
						)
					}
				/>
			</Fieldset>
		</SettingsForm>
	);
}
