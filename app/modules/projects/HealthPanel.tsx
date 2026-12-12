/**
 * Whether a project is on track, why, and who decided.
 *
 * A status light nobody can argue with is a status light nobody believes,
 * so the reasons are always on screen, and a person who knows something the
 * numbers do not can overrule it — visibly, and reversibly.
 */
import { useState } from 'react';
import { __ } from '@wordpress/i18n';
import { api, useQueryClient, type ApiError } from '@cliezoo/data';
import { Button, Menu, MenuItem, MenuTrigger, toast } from '@cliezoo/ui';
import { RailPanel } from '../../packages/app/record/RecordScreen';
import { HealthBadge } from './badges';

export interface Health {
	health: string;
	manual: boolean;
	reasons: string[];
}

export function HealthPanel( {
	uid,
	health,
	canEdit,
}: {
	uid: string;
	health?: Health;
	canEdit: boolean;
} ) {
	const queries = useQueryClient();
	const [ busy, setBusy ] = useState( false );

	const set = async ( value: string ) => {
		if ( busy ) {
			return;
		}
		setBusy( true );
		try {
			await api.post( `/projects/${ uid }/health`, { health: value } );
			await queries.invalidateQueries( {
				queryKey: [ 'projects', uid ],
			} );
			toast.success(
				'auto' === value
					? __(
							'Health is worked out from the project again.',
							'cliezoo'
						)
					: __( 'Health saved.', 'cliezoo' )
			);
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	return (
		<RailPanel
			title={ __( 'How it is going', 'cliezoo' ) }
			action={
				canEdit ? (
					<MenuTrigger>
						<Button
							size="sm"
							variant="ghost"
							isDisabled={ busy }
							aria-label={ __(
								'Change how this project is doing',
								'cliezoo'
							) }
						>
							⋯
						</Button>
						<Menu onAction={ ( key ) => set( String( key ) ) }>
							<MenuItem id="on_track">
								{ __( 'Say it is on track', 'cliezoo' ) }
							</MenuItem>
							<MenuItem id="at_risk">
								{ __( 'Say it is at risk', 'cliezoo' ) }
							</MenuItem>
							<MenuItem id="off_track">
								{ __( 'Say it is off track', 'cliezoo' ) }
							</MenuItem>
							<MenuItem
								id="auto"
								description={ __(
									'Go back to working it out from the budget, the dates and the work.',
									'cliezoo'
								) }
							>
								{ __( 'Let the project decide', 'cliezoo' ) }
							</MenuItem>
						</Menu>
					</MenuTrigger>
				) : null
			}
		>
			{ ! health ? (
				<p className="text-muted">
					{ __( 'Working it out…', 'cliezoo' ) }
				</p>
			) : (
				<>
					<HealthBadge
						value={ health.health }
						manual={ health.manual }
					/>
					<ul className="mt-3 space-y-1 text-xs text-muted">
						{ health.reasons.map( ( reason ) => (
							<li key={ reason }>{ reason }</li>
						) ) }
					</ul>
					{ health.manual && canEdit && (
						<Button
							variant="link"
							className="mt-2"
							isDisabled={ busy }
							onPress={ () => set( 'auto' ) }
						>
							{ __( 'Let the project decide', 'cliezoo' ) }
						</Button>
					) }
				</>
			) }
		</RailPanel>
	);
}
