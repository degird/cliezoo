/**
 * Settings → Pipelines: the pipelines deals move through, and their stages.
 *
 * The tables were there from the start and nothing in the app could add a
 * pipeline or change a stage's chances, so every studio sold through the
 * one it was given. Each change is saved as it is made; the server refuses
 * to take away a stage a deal is still in, or a pipeline's only way to win
 * or lose, and says why.
 */
import { useEffect, useId, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { ArrowDown, ArrowUp, Plus, Star, Trash2 } from 'lucide-react';
import { api, useQuery, useQueryClient, type ApiError } from '@cliezoo/data';
import {
	Badge,
	Button,
	ErrorState,
	IconButton,
	Select,
	Skeleton,
	TextField,
	toast,
	useListFocus,
} from '@cliezoo/ui';

type Pipeline = { uid: string; name: string; is_default?: boolean };
type Stage = {
	uid: string;
	name: string;
	probability: number;
	kind: 'open' | 'won' | 'lost';
	color?: string | null;
	stale_after?: number;
	position: number;
};

const KINDS = () => [
	{ id: 'open', label: __( 'Still open', 'cliezoo' ) },
	{ id: 'won', label: __( 'Won', 'cliezoo' ) },
	{ id: 'lost', label: __( 'Lost', 'cliezoo' ) },
];

/**
 * Tells somebody what the server said, and gives the answer back.
 *
 * @param work The change.
 */
async function saying< T >( work: () => Promise< T > ): Promise< T | null > {
	try {
		return await work();
	} catch ( error ) {
		toast.error( ( error as ApiError ).message );
		return null;
	}
}

export default function PipelinesSettings() {
	const queries = useQueryClient();
	const pipelines = useQuery( {
		queryKey: [ 'pipelines', 'settings' ],
		queryFn: async () =>
			(
				await api.get< Pipeline[] >( '/pipelines', {
					sort: 'position',
					limit: 100,
				} )
			).data,
	} );
	const [ chosen, setChosen ] = useState( '' );
	const [ naming, setNaming ] = useState( '' );
	const list = pipelines.data;
	// The one chosen, and only that one: falling back to the first while a
	// new one was still on its way put its edits on another pipeline.
	const current = chosen
		? ( list ?? [] ).find( ( one ) => one.uid === chosen )
		: list?.[ 0 ];

	useEffect( () => {
		if ( ! chosen && list?.[ 0 ] ) {
			setChosen( list[ 0 ].uid );
		}
	}, [ chosen, list ] );

	const refresh = () => {
		queries.invalidateQueries( { queryKey: [ 'pipelines' ] } );
		queries.invalidateQueries( { queryKey: [ 'deals', 'board' ] } );
	};

	if ( pipelines.isError ) {
		return (
			<ErrorState
				error={ pipelines.error as Error }
				onRetry={ () => pipelines.refetch() }
			/>
		);
	}
	if ( ! pipelines.data ) {
		return <Skeleton className="h-40" />;
	}
	const all = pipelines.data;

	const add = async () => {
		const name = naming.trim();
		if ( ! name ) {
			return;
		}
		const made = await saying(
			async () =>
				(
					await api.post< Pipeline >( '/pipelines', {
						name,
						position: all.length,
					} )
				).data
		);
		if ( made ) {
			setNaming( '' );
			await pipelines.refetch();
			setChosen( made.uid );
			toast.success(
				__( 'Made, with the usual stages to change.', 'cliezoo' )
			);
			refresh();
		}
	};

	return (
		<div className="space-y-6">
			<p className="text-sm text-muted">
				{ __(
					'A pipeline is the way one kind of work is won. Each stage says how often deals in it close, so the forecast adds up what is likely rather than what is hoped.',
					'cliezoo'
				) }
			</p>

			<div className="flex flex-wrap items-end gap-3">
				<div className="min-w-56 flex-1">
					<Select
						label={ __( 'Pipeline', 'cliezoo' ) }
						items={ all.map( ( one ) => ( {
							id: one.uid,
							label: one.is_default
								? sprintf(
										/* translators: %s: a pipeline's name. */
										__(
											'%s (new deals go here)',
											'cliezoo'
										),
										one.name
									)
								: one.name,
						} ) ) }
						selectedKey={ current?.uid ?? null }
						onSelectionChange={ ( key: unknown ) =>
							setChosen( String( key ?? '' ) )
						}
					/>
				</div>
				<div className="flex items-end gap-2">
					<TextField
						label={ __( 'A new pipeline', 'cliezoo' ) }
						value={ naming }
						onChange={ setNaming }
					/>
					<Button
						icon={ <Plus size={ 15 } aria-hidden="true" /> }
						isDisabled={ ! naming.trim() }
						onPress={ add }
					>
						{ __( 'Add it', 'cliezoo' ) }
					</Button>
				</div>
			</div>

			{ !! current && (
				<PipelineEditor
					key={ current.uid }
					pipeline={ current }
					onChanged={ refresh }
					onGone={ () => {
						setChosen( '' );
						refresh();
					} }
				/>
			) }
		</div>
	);
}

/**
 * One pipeline: its name, whether new deals go to it, and its stages.
 *
 * @param root0           Props.
 * @param root0.pipeline  The pipeline.
 * @param root0.onChanged Told when something changed.
 * @param root0.onGone    Told when it was deleted.
 */
function PipelineEditor( {
	pipeline,
	onChanged,
	onGone,
}: {
	pipeline: Pipeline;
	onChanged: () => void;
	onGone: () => void;
} ) {
	const [ name, setName ] = useState( pipeline.name );
	const stages = useQuery( {
		queryKey: [ 'pipelines', pipeline.uid, 'stages' ],
		queryFn: async () =>
			(
				await api.get< Stage[] >( '/pipeline_stages', {
					sort: 'position',
					limit: 100,
					filter: JSON.stringify( {
						and: [
							{
								field: 'pipeline',
								op: 'eq',
								value: pipeline.uid,
							},
						],
					} ),
				} )
			).data,
	} );
	const rows = stages.data ?? [];
	const list = useListFocus< HTMLOListElement >();

	const patch = async ( uid: string, values: Partial< Stage > ) => {
		const done = await saying( () =>
			api.patch( `/pipeline_stages/${ uid }`, values )
		);
		stages.refetch();
		if ( done ) {
			onChanged();
		}
	};

	const move = async ( at: number, by: number ) => {
		const next = rows.slice();
		const [ one ] = next.splice( at, 1 );
		if ( ! one ) {
			return;
		}
		next.splice( at + by, 0, one );
		await Promise.all(
			next.map( ( stage, index ) =>
				stage.position === index
					? null
					: saying( () =>
							api.patch( `/pipeline_stages/${ stage.uid }`, {
								position: index,
							} )
						)
			)
		);
		// Said, and the same button found again, once the new order is in.
		await stages.refetch();
		list.moved( at + by, by < 0 ? 'up' : 'down', one.name, rows.length );
		onChanged();
	};

	return (
		<section
			aria-labelledby="pipeline-editing"
			className="space-y-4 rounded-lg border border-line p-4"
		>
			<h3 id="pipeline-editing" className="sr-only">
				{ pipeline.name }
			</h3>
			<div className="flex flex-wrap items-end gap-2">
				<div className="min-w-48 flex-1">
					<TextField
						label={ __( 'Name', 'cliezoo' ) }
						value={ name }
						onChange={ setName }
						onBlur={ () =>
							name.trim() &&
							name.trim() !== pipeline.name &&
							saying( () =>
								api.patch( `/pipelines/${ pipeline.uid }`, {
									name: name.trim(),
								} )
							).then( onChanged )
						}
					/>
				</div>
				{ pipeline.is_default ? (
					<Badge tone="accent">
						{ __( 'New deals go here', 'cliezoo' ) }
					</Badge>
				) : (
					<Button
						icon={ <Star size={ 15 } aria-hidden="true" /> }
						onPress={ () =>
							saying( () =>
								api.patch( `/pipelines/${ pipeline.uid }`, {
									is_default: true,
								} )
							).then( onChanged )
						}
					>
						{ __( 'Send new deals here', 'cliezoo' ) }
					</Button>
				) }
				<Button
					variant="ghost"
					icon={ <Trash2 size={ 15 } aria-hidden="true" /> }
					onPress={ async () => {
						const done = await saying( () =>
							api.delete( `/pipelines/${ pipeline.uid }` )
						);
						if ( null !== done ) {
							toast.success( __( 'Deleted.', 'cliezoo' ) );
							onGone();
						}
					} }
				>
					{ __( 'Delete this pipeline', 'cliezoo' ) }
				</Button>
			</div>

			{ stages.isPending && <Skeleton className="h-24" /> }
			<ol ref={ list.ref } className="space-y-3">
				{ rows.map( ( stage, at ) => (
					<StageRow
						key={ stage.uid }
						at={ at }
						stage={ stage }
						first={ 0 === at }
						last={ rows.length - 1 === at }
						onPatch={ ( values ) => patch( stage.uid, values ) }
						onMove={ ( by ) => move( at, by ) }
						onDelete={ async () => {
							const done = await saying( () =>
								api.delete( `/pipeline_stages/${ stage.uid }` )
							);
							if ( null !== done ) {
								list.removed(
									at < rows.length - 1 ? at : at - 1,
									stage.name,
									undefined,
									rows.length - 1
								);
							}
							stages.refetch();
							if ( null !== done ) {
								onChanged();
							}
						} }
					/>
				) ) }
			</ol>
			{ list.status }
			<Button
				icon={ <Plus size={ 15 } aria-hidden="true" /> }
				onPress={ async () => {
					await saying( () =>
						api.post( '/pipeline_stages', {
							pipeline: pipeline.uid,
							name: __( 'New stage', 'cliezoo' ),
							probability: 0,
							kind: 'open',
							position: rows.length,
						} )
					);
					stages.refetch();
					onChanged();
				} }
			>
				{ __( 'Add a stage', 'cliezoo' ) }
			</Button>
		</section>
	);
}

/**
 * One stage, saved field by field as it is left.
 *
 * @param root0          Props.
 * @param root0.at       Where it is in the list.
 * @param root0.stage    The stage.
 * @param root0.first    Whether it is the first.
 * @param root0.last     Whether it is the last.
 * @param root0.onPatch  Saves a change.
 * @param root0.onMove   Moves it up or down.
 * @param root0.onDelete Deletes it.
 */
function StageRow( {
	at,
	stage,
	first,
	last,
	onPatch,
	onMove,
	onDelete,
}: {
	at: number;
	stage: Stage;
	first: boolean;
	last: boolean;
	onPatch: ( values: Partial< Stage > ) => void;
	onMove: ( by: number ) => void;
	onDelete: () => void;
} ) {
	const [ name, setName ] = useState( stage.name );
	const [ chance, setChance ] = useState( String( stage.probability ) );
	const [ stale, setStale ] = useState( String( stage.stale_after ?? 0 ) );
	const colour = useId();
	return (
		<li
			data-row={ at }
			className="grid items-end gap-2 rounded-md border border-line bg-raised p-3 sm:grid-cols-[1fr_7rem_9rem_9rem_auto]"
		>
			<TextField
				label={ __( 'Stage', 'cliezoo' ) }
				value={ name }
				onChange={ setName }
				onBlur={ () =>
					name.trim() &&
					name.trim() !== stage.name &&
					onPatch( { name: name.trim() } )
				}
			/>
			<TextField
				label={ __( 'Closes (%)', 'cliezoo' ) }
				type="number"
				value={ chance }
				onChange={ setChance }
				onBlur={ () => {
					const said = Math.max(
						0,
						Math.min( 100, Math.round( Number( chance ) || 0 ) )
					);
					if ( said !== stage.probability ) {
						onPatch( { probability: said } );
					}
				} }
			/>
			<Select
				label={ __( 'What it means', 'cliezoo' ) }
				items={ KINDS() }
				selectedKey={ stage.kind }
				onSelectionChange={ ( key: unknown ) =>
					key &&
					String( key ) !== stage.kind &&
					onPatch( { kind: String( key ) as Stage[ 'kind' ] } )
				}
			/>
			<TextField
				label={ __( 'Stale after (days)', 'cliezoo' ) }
				type="number"
				value={ stale }
				onChange={ setStale }
				onBlur={ () => {
					const said = Math.max(
						0,
						Math.round( Number( stale ) || 0 )
					);
					if ( said !== ( stage.stale_after ?? 0 ) ) {
						onPatch( { stale_after: said } );
					}
				} }
			/>
			<div className="flex items-end gap-1">
				<span className="flex flex-col text-xs text-muted">
					<label htmlFor={ colour }>
						{ __( 'Colour', 'cliezoo' ) }
					</label>
					<input
						id={ colour }
						type="color"
						className="h-9 w-10 rounded border border-line-strong"
						value={ stage.color || '#64748B' }
						onChange={ ( event ) =>
							onPatch( { color: event.target.value } )
						}
					/>
				</span>
				<IconButton
					size="sm"
					variant="ghost"
					data-focus="up"
					label={ sprintf(
						/* translators: %s: a stage's name. */
						__( 'Move %s up', 'cliezoo' ),
						stage.name
					) }
					icon={ <ArrowUp size={ 14 } aria-hidden="true" /> }
					isDisabled={ first }
					onPress={ () => onMove( -1 ) }
				/>
				<IconButton
					size="sm"
					variant="ghost"
					data-focus="down"
					label={ sprintf(
						/* translators: %s: a stage's name. */
						__( 'Move %s down', 'cliezoo' ),
						stage.name
					) }
					icon={ <ArrowDown size={ 14 } aria-hidden="true" /> }
					isDisabled={ last }
					onPress={ () => onMove( 1 ) }
				/>
				<IconButton
					size="sm"
					variant="ghost"
					label={ sprintf(
						/* translators: %s: a stage's name. */
						__( 'Delete %s', 'cliezoo' ),
						stage.name
					) }
					icon={ <Trash2 size={ 14 } aria-hidden="true" /> }
					onPress={ onDelete }
				/>
			</div>
		</li>
	);
}
