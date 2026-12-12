/**
 * "Suggest a checklist" (E-0298): AI drafts the steps of a task, one per
 * line, and the person ticks the ones to keep before any of them is added.
 * Like every Free helper it only drafts; the checklist is made by the
 * person, through the same calls as making one by hand.
 */
import { useState } from 'react';
import { __ } from '@wordpress/i18n';
import { Sparkles } from 'lucide-react';
import { api, type ApiError } from '@cliezoo/data';
import { Button, Checkbox, Dialog, toast } from '@cliezoo/ui';
import { tell, useAi, type AiRun } from '../../packages/app/ai/useAi';

/**
 * The lines of a drafted list, without their bullets or numbers.
 *
 * @param text What came back.
 */
export function steps( text: string ): string[] {
	return text
		.split( /\r?\n/ )
		.map( ( line ) =>
			line.replace( /^\s*(?:[-*•]|\d+[.)])\s*/, '' ).trim()
		)
		.filter( ( line ) => '' !== line )
		.slice( 0, 30 );
}

export function SuggestChecklist( {
	task,
	onMade,
}: {
	task: string;
	onMade: () => void;
} ) {
	const ai = useAi( 'boards' );
	const [ asking, setAsking ] = useState( false );
	const [ run, setRun ] = useState( '' );
	const [ lines, setLines ] = useState< string[] >( [] );
	const [ kept, setKept ] = useState< string[] >( [] );
	const [ busy, setBusy ] = useState( false );
	if ( ! ai.shown || ! ai.task( 'task_checklist' ) ) {
		return null;
	}

	const ask = async () => {
		setAsking( true );
		try {
			const answer = (
				await api.post< AiRun >( '/ai/run', {
					task: 'task_checklist',
					place: 'boards',
					object_type: 'tasks',
					object: task,
				} )
			).data;
			const found = steps( answer.text );
			if ( ! found.length ) {
				tell( answer.run, 'discarded' );
				toast.info( __( 'No steps came back. Try again.', 'cliezoo' ) );
				return;
			}
			setRun( answer.run );
			setLines( found );
			setKept( found );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setAsking( false );
		}
	};

	const close = () => {
		tell( run, 'discarded' );
		setLines( [] );
	};

	const add = async () => {
		setBusy( true );
		try {
			const made = (
				await api.post< { uid: string } >( '/task_checklists', {
					task,
					name: ai.label
						? __( 'Steps, suggested by AI', 'cliezoo' )
						: __( 'Steps', 'cliezoo' ),
				} )
			).data;
			for ( const title of lines.filter( ( one ) =>
				kept.includes( one )
			) ) {
				await api.post( '/task_items', {
					task,
					checklist: made.uid,
					title,
				} );
			}
			tell( run, kept.length === lines.length ? 'accepted' : 'edited' );
			setLines( [] );
			onMade();
			toast.success( __( 'Checklist added.', 'cliezoo' ) );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	return (
		<>
			<Button
				size="sm"
				variant="ghost"
				icon={ <Sparkles size={ 14 } aria-hidden="true" /> }
				isPending={ asking }
				onPress={ ask }
			>
				{ __( 'Suggest a checklist', 'cliezoo' ) }
			</Button>
			<Dialog
				isOpen={ lines.length > 0 }
				onOpenChange={ ( open ) => ! open && close() }
				title={ __( 'Suggested steps', 'cliezoo' ) }
				description={ __(
					'Written by AI. Keep the ones that fit; nothing is added until you say so.',
					'cliezoo'
				) }
				footer={ ( shut ) => (
					<>
						<Button variant="ghost" onPress={ shut }>
							{ __( 'Cancel', 'cliezoo' ) }
						</Button>
						<Button
							variant="primary"
							isPending={ busy }
							isDisabled={ ! kept.length }
							onPress={ add }
						>
							{ __( 'Add as a checklist', 'cliezoo' ) }
						</Button>
					</>
				) }
			>
				<div className="space-y-1.5">
					{ lines.map( ( line ) => (
						<Checkbox
							key={ line }
							isSelected={ kept.includes( line ) }
							onChange={ ( on: boolean ) =>
								setKept( ( now ) =>
									on
										? [ ...now, line ]
										: now.filter( ( one ) => one !== line )
								)
							}
						>
							{ line }
						</Checkbox>
					) ) }
				</div>
			</Dialog>
		</>
	);
}
