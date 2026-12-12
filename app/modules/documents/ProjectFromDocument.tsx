/**
 * An accepted document becomes the project that delivers it — from a
 * project template if the studio keeps one for this kind of job, and with
 * a word of welcome to the client if there is one to say.
 */
import { useState } from 'react';
import { __ } from '@wordpress/i18n';
import { useNavigate } from '@tanstack/react-router';
import { api, useQuery, type ApiError } from '@cliezoo/data';
import { Button, Dialog, Select, TextField, toast } from '@cliezoo/ui';

const NONE = '__none';

/**
 * The dialog.
 *
 * @param root0              Props.
 * @param root0.uid          The document.
 * @param root0.isOpen       Whether it is open.
 * @param root0.onOpenChange Told when it closes.
 * @param root0.onMade       Told when the project exists.
 */
export function ProjectFromDocument( {
	uid,
	isOpen,
	onOpenChange,
	onMade,
}: {
	uid: string;
	isOpen: boolean;
	onOpenChange: ( open: boolean ) => void;
	onMade: () => void;
} ) {
	const navigate = useNavigate();
	const [ template, setTemplate ] = useState( NONE );
	const [ welcome, setWelcome ] = useState( '' );
	const [ busy, setBusy ] = useState( false );

	const templates = useQuery( {
		queryKey: [ 'project_templates' ],
		enabled: isOpen,
		queryFn: async () =>
			(
				await api.get< Array< { uid: string; name: string } > >(
					'/project_templates',
					{ limit: 100, sort: 'name' }
				)
			).data,
	} );

	const make = async () => {
		setBusy( true );
		try {
			const { data } = await api.post< {
				project: { uid: string };
			} >( `/documents/${ uid }/project`, {
				...( NONE !== template ? { template } : {} ),
				...( welcome.trim() ? { welcome: welcome.trim() } : {} ),
			} );
			toast.success( __( 'The project is on the books.', 'cliezoo' ) );
			onMade();
			navigate( {
				to: '/projects/$uid',
				params: { uid: data.project.uid },
			} );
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
			title={ __( 'Make the project', 'cliezoo' ) }
			description={ __(
				'What was agreed — the value, the dates, the client — goes onto it either way.',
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
						onPress={ make }
					>
						{ __( 'Make the project', 'cliezoo' ) }
					</Button>
				</>
			) }
		>
			<div className="flex flex-col gap-4">
				<Select
					label={ __( 'From a template', 'cliezoo' ) }
					description={ __(
						'Its tasks, milestones, folders and team, as the template keeps them.',
						'cliezoo'
					) }
					selectedKey={ template }
					onSelectionChange={ ( key ) =>
						setTemplate( String( key ?? NONE ) )
					}
					items={ [
						{ id: NONE, label: __( 'No template', 'cliezoo' ) },
						...( templates.data ?? [] ).map( ( one ) => ( {
							id: one.uid,
							label: one.name,
						} ) ),
					] }
				/>
				<TextField
					label={ __( 'A welcome to the client', 'cliezoo' ) }
					description={ __(
						'Starts a conversation with them on the project, with this in it. Empty for none.',
						'cliezoo'
					) }
					multiline
					value={ welcome }
					onChange={ setWelcome }
				/>
			</div>
		</Dialog>
	);
}
