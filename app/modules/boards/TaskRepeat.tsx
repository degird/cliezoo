/**
 * Making a task repeat.
 *
 * The rule is one answer to one question, so it is one dialog rather than
 * six fields on a form. What it says in the end — "every Monday at 09:00"
 * — is written back in words, because a rule you cannot read back is a rule
 * you cannot trust.
 */
import { useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Repeat } from 'lucide-react';
import { api, formatDate, type ApiError } from '@cliezoo/data';
import {
	Button,
	Checkbox,
	Dialog,
	Select,
	TextField,
	toast,
} from '@cliezoo/ui';

export interface Rule {
	frequency?: string;
	every?: number;
	weekdays?: number[];
	at?: string;
	position?: string;
	/** The list the next one lands in; empty means the one it is in. */
	list?: string;
}

const DAYS = (): Array< { id: number; label: string } > => [
	{ id: 1, label: __( 'Mon', 'cliezoo' ) },
	{ id: 2, label: __( 'Tue', 'cliezoo' ) },
	{ id: 3, label: __( 'Wed', 'cliezoo' ) },
	{ id: 4, label: __( 'Thu', 'cliezoo' ) },
	{ id: 5, label: __( 'Fri', 'cliezoo' ) },
	{ id: 6, label: __( 'Sat', 'cliezoo' ) },
	{ id: 7, label: __( 'Sun', 'cliezoo' ) },
];

/**
 * The rule in words.
 *
 * @param rule The rule.
 */
export function inWords( rule: Rule | null | undefined ): string {
	if ( ! rule?.frequency ) {
		return __( 'It does not repeat.', 'cliezoo' );
	}
	const every = Math.max( 1, Number( rule.every ?? 1 ) );
	const names: Record< string, string > = {
		daily:
			1 === every
				? __( 'Every day', 'cliezoo' )
				: sprintf(
						/* translators: %d: a number of days. */
						__( 'Every %d days', 'cliezoo' ),
						every
					),
		weekly:
			1 === every
				? __( 'Every week', 'cliezoo' )
				: sprintf(
						/* translators: %d: a number of weeks. */
						__( 'Every %d weeks', 'cliezoo' ),
						every
					),
		monthly:
			1 === every
				? __( 'Every month', 'cliezoo' )
				: sprintf(
						/* translators: %d: a number of months. */
						__( 'Every %d months', 'cliezoo' ),
						every
					),
		yearly:
			1 === every
				? __( 'Every year', 'cliezoo' )
				: sprintf(
						/* translators: %d: a number of years. */
						__( 'Every %d years', 'cliezoo' ),
						every
					),
	};
	const days = ( rule.weekdays ?? [] )
		.map( ( day ) => DAYS().find( ( one ) => one.id === day )?.label )
		.filter( Boolean )
		.join( ', ' );
	return [
		names[ String( rule.frequency ) ] ?? '',
		days
			? sprintf(
					/* translators: %s: weekday names. */
					__( 'on %s', 'cliezoo' ),
					days
				)
			: '',
		rule.at
			? sprintf(
					/* translators: %s: a time of day. */
					__( 'at %s', 'cliezoo' ),
					rule.at
				)
			: '',
	]
		.filter( Boolean )
		.join( ' ' );
}

/**
 * What the dialog opens on: the rule the task has, or a weekly one.
 *
 * The draft is made fresh every time the dialog is opened. A rule that was
 * typed and then cancelled is not the rule the task has, and leaving it in
 * the dialog means the panel behind says one thing and the dialog another.
 *
 * @param rule The rule the task has, if any.
 */
export function startingRule( rule: Rule | null ): Rule {
	return rule
		? { ...rule }
		: { frequency: 'weekly', every: 1, weekdays: [], at: '' };
}

export function TaskRepeat( {
	uid,
	rule,
	next,
	lists,
	onChanged,
}: {
	uid: string;
	rule: Rule | null;
	next?: string | null;
	/** The lists on this task’s board, to send the next one to. */
	lists?: Array< { uid: string; name: string } >;
	onChanged: () => void;
} ) {
	const [ open, setOpen ] = useState( false );
	const [ draft, setDraft ] = useState< Rule >( () => startingRule( rule ) );
	const [ busy, setBusy ] = useState( false );

	const save = async ( value: Rule | null ) => {
		setBusy( true );
		try {
			await api.patch( `/tasks/${ uid }`, { recurrence: value } );
			setOpen( false );
			onChanged();
			toast.success(
				value
					? __( 'It will repeat.', 'cliezoo' )
					: __( 'It will not repeat.', 'cliezoo' )
			);
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	return (
		<section aria-labelledby="task-repeat" className="space-y-1.5">
			<h3 id="task-repeat" className="text-sm font-semibold text-fg">
				{ __( 'Repeat', 'cliezoo' ) }
			</h3>
			<p className="text-sm text-muted">
				{ inWords( rule ) }
				{ !! rule && !! next && (
					<>
						{ ' · ' }
						{ sprintf(
							/* translators: %s: a date. */
							__( 'next on %s', 'cliezoo' ),
							formatDate( next )
						) }
					</>
				) }
			</p>
			<p className="text-xs text-subtle">
				{ __(
					'The next one is made when this one is finished, so being away does not leave a pile of them.',
					'cliezoo'
				) }
			</p>
			<Button
				size="sm"
				icon={ <Repeat size={ 14 } aria-hidden="true" /> }
				onPress={ () => {
					setDraft( startingRule( rule ) );
					setOpen( true );
				} }
			>
				{ rule
					? __( 'Change how it repeats', 'cliezoo' )
					: __( 'Make it repeat', 'cliezoo' ) }
			</Button>

			<Dialog
				isOpen={ open }
				onOpenChange={ setOpen }
				size="sm"
				title={ __( 'Repeat this task', 'cliezoo' ) }
				description={ inWords( draft ) }
				footer={ ( close ) => (
					<>
						{ !! rule && (
							<Button
								variant="ghost"
								isDisabled={ busy }
								onPress={ () => save( null ) }
							>
								{ __( 'Stop repeating', 'cliezoo' ) }
							</Button>
						) }
						<Button variant="ghost" onPress={ close }>
							{ __( 'Cancel', 'cliezoo' ) }
						</Button>
						<Button
							variant="primary"
							isPending={ busy }
							onPress={ () => save( draft ) }
						>
							{ __( 'Save', 'cliezoo' ) }
						</Button>
					</>
				) }
			>
				<div className="space-y-3">
					<Select
						label={ __( 'How often', 'cliezoo' ) }
						items={ [
							{ id: 'daily', label: __( 'Daily', 'cliezoo' ) },
							{ id: 'weekly', label: __( 'Weekly', 'cliezoo' ) },
							{
								id: 'monthly',
								label: __( 'Monthly', 'cliezoo' ),
							},
							{ id: 'yearly', label: __( 'Yearly', 'cliezoo' ) },
						] }
						selectedKey={ draft.frequency ?? 'weekly' }
						onSelectionChange={ ( key ) =>
							setDraft( { ...draft, frequency: String( key ) } )
						}
					/>
					<TextField
						label={ __( 'Every', 'cliezoo' ) }
						type="number"
						value={ String( draft.every ?? 1 ) }
						onChange={ ( value: string ) =>
							setDraft( {
								...draft,
								every: Math.max( 1, Number( value ) || 1 ),
							} )
						}
					/>
					{ 'weekly' === ( draft.frequency ?? 'weekly' ) && (
						<fieldset className="space-y-1.5">
							<legend className="text-sm font-medium text-fg">
								{ __( 'On these days', 'cliezoo' ) }
							</legend>
							<div className="flex flex-wrap gap-3">
								{ DAYS().map( ( day ) => (
									<Checkbox
										key={ day.id }
										isSelected={ (
											draft.weekdays ?? []
										).includes( day.id ) }
										onChange={ ( on: boolean ) =>
											setDraft( {
												...draft,
												weekdays: on
													? [
															...( draft.weekdays ??
																[] ),
															day.id,
														]
													: (
															draft.weekdays ?? []
														).filter(
															( one ) =>
																one !== day.id
														),
											} )
										}
									>
										{ day.label }
									</Checkbox>
								) ) }
							</div>
						</fieldset>
					) }
					<TextField
						label={ __( 'At', 'cliezoo' ) }
						description={ __(
							'Optional, as 24-hour time: 09:00.',
							'cliezoo'
						) }
						value={ draft.at ?? '' }
						onChange={ ( value: string ) =>
							setDraft( { ...draft, at: value } )
						}
					/>
					{ /*
					   Which list it comes back to. "Done" is where a
					   finished one ends up, and next week’s copy
					   belongs in To do rather than there.
					 */ }
					{ !! lists?.length && (
						<Select
							label={ __( 'And goes to', 'cliezoo' ) }
							items={ [
								{
									id: '',
									label: __( 'The list it is in', 'cliezoo' ),
								},
								...lists.map( ( one ) => ( {
									id: one.uid,
									label: one.name,
								} ) ),
							] }
							selectedKey={ draft.list ?? '' }
							onSelectionChange={ ( key ) =>
								setDraft( {
									...draft,
									list: null === key ? '' : String( key ),
								} )
							}
						/>
					) }
					<Select
						label={ __( 'The next one goes', 'cliezoo' ) }
						items={ [
							{
								id: 'bottom',
								label: __( 'At the bottom', 'cliezoo' ),
							},
							{ id: 'top', label: __( 'At the top', 'cliezoo' ) },
						] }
						selectedKey={ draft.position ?? 'bottom' }
						onSelectionChange={ ( key ) =>
							setDraft( { ...draft, position: String( key ) } )
						}
					/>
				</div>
			</Dialog>
		</section>
	);
}
