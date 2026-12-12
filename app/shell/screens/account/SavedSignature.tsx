/**
 * Account → your signature: saved once, used to countersign.
 *
 * The same three ways a client signs — typed, drawn or uploaded — and the
 * same checks on the way in. Kept against the member's own account and read
 * by nobody else; signing with it is still a press on the document, in the
 * member's own place, recorded with the same evidence as any signature.
 */
import { useState } from 'react';
import { __ } from '@wordpress/i18n';
import { api, useQuery, type ApiError } from '@cliezoo/data';
import { Button, ErrorState, Skeleton, toast } from '@cliezoo/ui';
import { SignHere, readyToSign, type Way } from '../../../public/SignHere';

type Saved = { saved: boolean; name: string; way: Way; mark: string };

export default function SavedSignature() {
	const [ changing, setChanging ] = useState( false );
	const [ name, setName ] = useState( '' );
	const [ way, setWay ] = useState< Way >( 'typed' );
	const [ mark, setMark ] = useState( '' );
	const [ busy, setBusy ] = useState( false );

	const saved = useQuery< Saved >( {
		queryKey: [ 'account', 'signature' ],
		queryFn: async () =>
			( await api.get< Saved >( '/account/signature' ) ).data,
	} );

	const keep = async () => {
		setBusy( true );
		try {
			await api.put( '/account/signature', { name, way, data: mark } );
			toast.success( __( 'Your signature is saved.', 'cliezoo' ) );
			setChanging( false );
			setMark( '' );
			saved.refetch();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	const forget = async () => {
		setBusy( true );
		try {
			await api.delete( '/account/signature' );
			toast.success( __( 'Forgotten.', 'cliezoo' ) );
			saved.refetch();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	return (
		<section
			aria-labelledby="cliezoo-saved-signature"
			className="rounded-lg border border-line bg-raised p-5"
		>
			<h2
				id="cliezoo-saved-signature"
				className="text-base font-semibold text-fg"
			>
				{ __( 'Your signature', 'cliezoo' ) }
			</h2>
			<p className="mt-1 text-sm text-muted">
				{ __(
					'Saved here, you can countersign a sent document in one press, in your own place on it. Nobody else can read it or sign with it.',
					'cliezoo'
				) }
			</p>

			{ saved.isPending && <Skeleton className="mt-3 h-16" /> }
			{ saved.error && (
				<div className="mt-3">
					<ErrorState
						error={ saved.error }
						onRetry={ () => saved.refetch() }
					/>
				</div>
			) }

			{ saved.data && ! changing && (
				<div className="mt-3 flex flex-wrap items-center gap-3">
					{ saved.data.saved ? (
						<>
							{ saved.data.mark ? (
								<img
									src={ saved.data.mark }
									alt={ __(
										'Your saved signature',
										'cliezoo'
									) }
									className="h-16 max-w-xs rounded border border-line bg-white object-contain p-1"
								/>
							) : (
								<p className="text-sm text-fg">
									{ saved.data.name }
								</p>
							) }
							<Button
								size="sm"
								onPress={ () => {
									setName( saved.data?.name ?? '' );
									setWay( 'typed' );
									setChanging( true );
								} }
							>
								{ __( 'Change it', 'cliezoo' ) }
							</Button>
							<Button
								size="sm"
								variant="ghost"
								isDisabled={ busy }
								onPress={ forget }
							>
								{ __( 'Forget it', 'cliezoo' ) }
							</Button>
						</>
					) : (
						<Button size="sm" onPress={ () => setChanging( true ) }>
							{ __( 'Save a signature', 'cliezoo' ) }
						</Button>
					) }
				</div>
			) }

			{ changing && (
				<div className="mt-3 max-w-xl">
					<SignHere
						name={ name }
						onName={ setName }
						way={ way }
						onWay={ setWay }
						mark={ mark }
						onMark={ setMark }
					/>
					<div className="mt-3 flex gap-2">
						<Button
							variant="primary"
							isPending={ busy }
							isDisabled={ ! readyToSign( name, way, mark ) }
							onPress={ keep }
						>
							{ __( 'Save it', 'cliezoo' ) }
						</Button>
						<Button
							variant="ghost"
							onPress={ () => setChanging( false ) }
						>
							{ __( 'Cancel', 'cliezoo' ) }
						</Button>
					</div>
				</div>
			) }
		</section>
	);
}
