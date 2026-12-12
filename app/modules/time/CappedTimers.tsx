/**
 * Timers that ran past the cap and were stopped there, put to whoever ran
 * them (G-0277): keep it as it is, trim it to what was worked, or throw it
 * away. The cap is a guess in the honest direction; this is the person
 * saying what really happened.
 */
import { useId, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import {
	api,
	formatDate,
	useQuery,
	useQueryClient,
	type ApiError,
} from '@cliezoo/data';
import { Alert, Button, RowHint, TextField, toast } from '@cliezoo/ui';
import { minutesOf } from '../../packages/app/form/FieldInput';

type Capped = {
	uid: string;
	title?: string;
	minutes?: number;
	spent_on?: string;
	task?: { label?: string } | null;
	project?: { label?: string } | null;
};

export function CappedTimers() {
	const queries = useQueryClient();
	const capped = useQuery( {
		queryKey: [ 'time', 'capped' ],
		queryFn: async () =>
			( await api.get< Capped[] >( '/time/capped' ) ).data,
	} );
	const [ trimming, setTrimming ] = useState( '' );
	const [ typed, setTyped ] = useState( '' );
	const typedHintId = useId();

	const decide = async (
		uid: string,
		decision: 'keep' | 'trim' | 'discard',
		minutes = 0
	) => {
		try {
			await api.post( `/time_entries/${ uid }/capped`, {
				decision,
				minutes,
			} );
			toast.success(
				{
					keep: __( 'Kept as it is.', 'cliezoo' ),
					trim: __( 'Trimmed.', 'cliezoo' ),
					discard: __( 'Thrown away.', 'cliezoo' ),
				}[ decision ]
			);
			setTrimming( '' );
			await queries.invalidateQueries( { queryKey: [ 'time' ] } );
			await queries.invalidateQueries( { queryKey: [ 'time_entries' ] } );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	const rows = capped.data ?? [];
	if ( ! rows.length ) {
		return null;
	}
	return (
		<section className="space-y-2 px-4 pt-4">
			{ rows.map( ( row ) => {
				const what =
					row.title ||
					row.task?.label ||
					row.project?.label ||
					__( 'A timer', 'cliezoo' );
				return (
					<Alert key={ row.uid } tone="warning">
						<p>
							{ sprintf(
								/* translators: 1: what the timer was for, 2: a date. */
								__(
									'%1$s ran on %2$s until the timer stopped itself. What was it really?',
									'cliezoo'
								),
								what,
								row.spent_on ? formatDate( row.spent_on ) : ''
							) }
						</p>
						<div className="mt-2 flex flex-wrap items-end gap-2">
							<Button
								size="sm"
								onPress={ () => decide( row.uid, 'keep' ) }
							>
								{ __( 'Keep it', 'cliezoo' ) }
							</Button>
							{ trimming === row.uid ? (
								<>
									<TextField
										label={ __(
											'What was worked',
											'cliezoo'
										) }
										className="w-32"
										value={ typed }
										onChange={ setTyped }
										aria-describedby={ typedHintId }
									/>
									<Button
										size="sm"
										variant="primary"
										isDisabled={
											null === minutesOf( typed )
										}
										onPress={ () =>
											decide(
												row.uid,
												'trim',
												minutesOf( typed ) ?? 0
											)
										}
									>
										{ __( 'Trim it', 'cliezoo' ) }
									</Button>
								</>
							) : (
								<Button
									size="sm"
									onPress={ () => {
										setTyped( '' );
										setTrimming( row.uid );
									} }
								>
									{ __( 'Trim it', 'cliezoo' ) }
								</Button>
							) }
							<Button
								size="sm"
								variant="ghost"
								onPress={ () => decide( row.uid, 'discard' ) }
							>
								{ __( 'Throw it away', 'cliezoo' ) }
							</Button>
						</div>
						{ trimming === row.uid && (
							<RowHint id={ typedHintId }>
								{ __( 'Like 1:30', 'cliezoo' ) }
							</RowHint>
						) }
					</Alert>
				);
			} ) }
		</section>
	);
}
