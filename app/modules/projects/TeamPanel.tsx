/**
 * Who is on a project, and what they are on it.
 *
 * The whole team is saved in one go, which is how people actually change
 * it: they look at the list, decide who should be on it, and press save
 * once.
 */
import { useEffect, useRef, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Pencil, Star, Trash2 } from 'lucide-react';
import {
	api,
	can,
	currencyDecimals,
	formatMoney,
	getBoot,
	useQuery,
	useQueryClient,
	type ApiError,
} from '@cliezoo/data';
import {
	Avatar,
	Button,
	Checkbox,
	Dialog,
	ErrorState,
	IconButton,
	Select,
	Skeleton,
	TextField,
	toast,
} from '@cliezoo/ui';
import { RailEmpty, RailPanel } from '../../packages/app/record/RecordScreen';

export interface TeamMember {
	uid: string;
	member: string;
	name: string;
	title: string;
	role: string;
	is_lead: boolean;
	bill_rate?: { amount: number; currency: string };
}

interface Staff {
	uid: string;
	name: string;
}

/** How many people one picker loads before it says it is showing a subset. */
const PICKER_LIMIT = 200;

/**
 * A rate in the units people type, from the minor units we keep.
 * @param rate
 * @param currency
 */
function majorOf(
	rate: { amount: number } | undefined,
	currency: string
): string {
	return rate && rate.amount
		? String( rate.amount / 10 ** currencyDecimals( currency ) )
		: '';
}

/**
 * And back again.
 * @param value
 * @param currency
 */
function toMinor( value: string, currency: string ): number {
	return '' === value
		? 0
		: Math.max(
				0,
				Math.round(
					Number( value ) * 10 ** currencyDecimals( currency )
				)
			);
}

export function TeamPanel( {
	uid,
	team,
	currency,
	canEdit,
}: {
	uid: string;
	team: TeamMember[];
	/** What this project is counted in, so a rate is never mis-labelled. */
	currency: string;
	canEdit: boolean;
} ) {
	const [ editing, setEditing ] = useState( false );

	return (
		<>
			<RailPanel
				title={ __( 'Team', 'cliezoo' ) }
				count={ team.length }
				action={
					canEdit ? (
						<IconButton
							size="sm"
							label={ __( 'Change the team', 'cliezoo' ) }
							icon={ <Pencil size={ 14 } aria-hidden="true" /> }
							onPress={ () => setEditing( true ) }
						/>
					) : null
				}
			>
				{ 0 === team.length ? (
					<RailEmpty
						onAdd={ canEdit ? () => setEditing( true ) : undefined }
						addLabel={ __( 'Put somebody on it', 'cliezoo' ) }
					>
						{ __( 'Nobody is on this project.', 'cliezoo' ) }
					</RailEmpty>
				) : (
					<ul className="space-y-2.5">
						{ team.map( ( person ) => (
							<li
								key={ person.uid }
								className="flex items-center gap-2"
							>
								<Avatar name={ person.name } size="sm" />
								<span className="min-w-0 flex-1">
									<span className="block truncate text-sm text-fg">
										{ person.name }
									</span>
									<span className="block truncate text-xs text-subtle">
										{ person.role ||
											person.title ||
											__( 'On the team', 'cliezoo' ) }
									</span>
								</span>
								{ person.is_lead && (
									<Star
										size={ 14 }
										role="img"
										className="text-warning"
										aria-label={ __(
											'Leads this project',
											'cliezoo'
										) }
									/>
								) }
								{ !! person.bill_rate?.amount && (
									<span className="text-xs tabular-nums text-muted">
										{ sprintf(
											/* translators: %s: an amount of money. */
											__( '%s an hour', 'cliezoo' ),
											formatMoney(
												person.bill_rate.amount,
												person.bill_rate.currency
											)
										) }
									</span>
								) }
							</li>
						) ) }
					</ul>
				) }
			</RailPanel>

			{ canEdit && (
				<TeamDialog
					uid={ uid }
					team={ team }
					currency={ currency }
					isOpen={ editing }
					onOpenChange={ setEditing }
				/>
			) }
		</>
	);
}

/**
 * Choosing the whole team at once.
 *
 * @param root0
 * @param root0.uid
 * @param root0.team
 * @param root0.isOpen
 * @param root0.onOpenChange
 * @param root0.currency
 */
function TeamDialog( {
	uid,
	team,
	currency,
	isOpen,
	onOpenChange,
}: {
	uid: string;
	team: TeamMember[];
	currency: string;
	isOpen: boolean;
	onOpenChange: ( open: boolean ) => void;
} ) {
	const queries = useQueryClient();
	const money = can.toggle( getBoot().user, 'finance_see_rates' );
	const [ rows, setRows ] = useState< TeamMember[] >( team );
	const [ adding, setAdding ] = useState( '' );
	const [ busy, setBusy ] = useState( false );

	// The serialisation of the team this dialog last took its rows from.
	const taken = useRef( '' );
	const saved = JSON.stringify( team );

	// Reopening the dialog starts from what is actually saved, not from
	// whatever was abandoned last time. It is keyed on what the team is
	// rather than on the array holding it — a refetch on window focus
	// brings a fresh array every time — and it never lands on rows
	// somebody has since edited.
	useEffect( () => {
		if ( ! isOpen ) {
			taken.current = '';
			return;
		}
		if (
			'' !== taken.current &&
			JSON.stringify( rows ) !== taken.current
		) {
			return;
		}
		taken.current = saved;
		setRows( team );
		setAdding( '' );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ isOpen, saved ] );

	// Only the people who work here: a client's own contacts are members
	// too, and the server will not put one on a project team, so offering
	// them here would be offering something that cannot happen.
	const staff = useQuery( {
		queryKey: [ 'members', 'picker', 'staff' ],
		enabled: isOpen,
		queryFn: async () =>
			(
				await api.get< Staff[] >( '/members', {
					limit: PICKER_LIMIT,
					fields: 'uid,name',
					filter: JSON.stringify( {
						and: [ { field: 'kind', op: 'eq', value: 'staff' } ],
					} ),
				} )
			).data,
	} );

	const onTeam = new Set( rows.map( ( row ) => row.member ) );
	const choices = ( staff.data ?? [] ).filter(
		( person ) => ! onTeam.has( person.uid )
	);

	const change = ( member: string, values: Partial< TeamMember > ) =>
		setRows( ( current ) =>
			current.map( ( row ) =>
				row.member === member ? { ...row, ...values } : row
			)
		);

	const save = async () => {
		if ( busy ) {
			return;
		}
		setBusy( true );
		try {
			await api.post( `/projects/${ uid }/team`, {
				members: rows.map( ( row ) => ( {
					member: row.member,
					role: row.role,
					is_lead: row.is_lead,
					...( money && row.bill_rate
						? { bill_rate: row.bill_rate.amount }
						: {} ),
				} ) ),
			} );
			await queries.invalidateQueries( {
				queryKey: [ 'projects', uid ],
			} );
			toast.success( __( 'The team is saved.', 'cliezoo' ) );
			onOpenChange( false );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	return (
		<Dialog
			isOpen={ isOpen }
			onOpenChange={ onOpenChange }
			size="lg"
			title={ __( 'Who is on this project', 'cliezoo' ) }
			description={ __(
				'Anybody you take off keeps the work they have already done; they simply stop being on the team.',
				'cliezoo'
			) }
			footer={ ( close ) => (
				<>
					<Button variant="ghost" onPress={ close }>
						{ __( 'Cancel', 'cliezoo' ) }
					</Button>
					<Button
						variant="primary"
						isPending={ busy }
						onPress={ save }
					>
						{ __( 'Save the team', 'cliezoo' ) }
					</Button>
				</>
			) }
		>
			<div className="space-y-4">
				{ staff.isError && (
					<ErrorState
						error={ staff.error }
						onRetry={ () => staff.refetch() }
					/>
				) }

				{ rows.length > 0 && (
					<ul className="divide-y divide-line rounded-lg border border-line">
						{ rows.map( ( person ) => (
							<li
								key={ person.member }
								className="flex flex-wrap items-end gap-3 p-3"
							>
								<Avatar name={ person.name } size="sm" />
								<span className="min-w-32 flex-1 text-sm text-fg">
									{ person.name }
								</span>
								<TextField
									label={ __( 'Role here', 'cliezoo' ) }
									aria-label={ sprintf(
										/* translators: %s: a person's name. */
										__( 'Role for %s', 'cliezoo' ),
										person.name
									) }
									value={ person.role }
									className="w-40"
									onChange={ ( value: string ) =>
										change( person.member, {
											role: value,
										} )
									}
								/>
								{ money && (
									<TextField
										label={ sprintf(
											/* translators: %s: currency code. */
											__( 'Rate (%s)', 'cliezoo' ),
											currency
										) }
										aria-label={ sprintf(
											/* translators: 1: a person's name, 2: currency code. */
											__(
												'Hourly rate for %1$s, in %2$s',
												'cliezoo'
											),
											person.name,
											currency
										) }
										type="number"
										inputMode="decimal"
										className="w-28"
										value={ majorOf(
											person.bill_rate,
											currency
										) }
										onChange={ ( value: string ) =>
											change( person.member, {
												bill_rate: {
													amount: toMinor(
														value,
														currency
													),
													currency,
												},
											} )
										}
									/>
								) }
								<Checkbox
									isSelected={ person.is_lead }
									aria-label={ sprintf(
										/* translators: %s: a person's name. */
										__(
											'%s leads this project',
											'cliezoo'
										),
										person.name
									) }
									onChange={ ( selected: boolean ) =>
										change( person.member, {
											is_lead: selected,
										} )
									}
								>
									{ __( 'Leads it', 'cliezoo' ) }
								</Checkbox>
								<IconButton
									label={ sprintf(
										/* translators: %s: a person's name. */
										__(
											'Take %s off the project',
											'cliezoo'
										),
										person.name
									) }
									icon={
										<Trash2
											size={ 15 }
											aria-hidden="true"
										/>
									}
									onPress={ () =>
										setRows( ( current ) =>
											current.filter(
												( row ) =>
													row.member !== person.member
											)
										)
									}
								/>
							</li>
						) ) }
					</ul>
				) }

				{ staff.isPending ? (
					<Skeleton className="h-10" />
				) : (
					<Select
						label={ __( 'Put somebody on it', 'cliezoo' ) }
						placeholder={ __( 'Choose a person', 'cliezoo' ) }
						description={
							PICKER_LIMIT === ( staff.data ?? [] ).length
								? sprintf(
										/* translators: %d: how many are listed. */
										__(
											'Showing the first %d, by name.',
											'cliezoo'
										),
										PICKER_LIMIT
									)
								: undefined
						}
						items={ choices.map( ( person ) => ( {
							id: person.uid,
							label: person.name,
						} ) ) }
						selectedKey={ adding || null }
						onSelectionChange={ ( key ) => {
							const person = ( staff.data ?? [] ).find(
								( row ) => row.uid === String( key )
							);
							if ( ! person ) {
								return;
							}
							setRows( ( current ) => [
								...current,
								{
									uid: `new:${ person.uid }`,
									member: person.uid,
									name: person.name,
									title: '',
									role: '',
									is_lead: false,
								},
							] );
							setAdding( '' );
						} }
					/>
				) }
			</div>
		</Dialog>
	);
}
