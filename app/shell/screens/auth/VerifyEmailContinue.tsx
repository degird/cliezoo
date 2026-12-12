/**
 * "Confirm your new email address" page: the link only confirms after this
 * POST, so email scanners that open links cannot use it up (G-0283).
 */
import { useState } from 'react';
import { useParams } from '@tanstack/react-router';
import { __ } from '@wordpress/i18n';
import { api, type ApiError } from '@cliezoo/data';
import { Alert, Button, Link } from '@cliezoo/ui';
import { AuthLayout } from './AuthLayout';

export default function VerifyEmailContinue() {
	const { token } = useParams( { strict: false } ) as { token: string };
	const [ busy, setBusy ] = useState( false );
	const [ said, setSaid ] = useState< 'yes' | 'no' | '' >( '' );
	const [ error, setError ] = useState( '' );
	const go = async () => {
		setBusy( true );
		setError( '' );
		try {
			const result = (
				await api.post< { verified: boolean } >(
					'/auth/verify-email/confirm',
					{ token }
				)
			).data;
			setSaid( result.verified ? 'yes' : 'no' );
		} catch ( failure ) {
			setError( ( failure as ApiError ).message );
		}
		setBusy( false );
	};

	return (
		<AuthLayout
			title={ __( 'Confirm your email address', 'cliezoo' ) }
			subtitle={ __(
				'Press the button to confirm this is your new address.',
				'cliezoo'
			) }
			footer={
				<Link href="/">{ __( 'Go to the app', 'cliezoo' ) }</Link>
			}
		>
			{ error && (
				<div className="mb-4">
					<Alert tone="error">{ error }</Alert>
				</div>
			) }
			{ 'yes' === said && (
				<Alert tone="success">
					{ __( 'Your email address is confirmed.', 'cliezoo' ) }
				</Alert>
			) }
			{ 'no' === said && (
				<Alert tone="error">
					{ __(
						'This link has expired or was already used. Change the address again to get a new one.',
						'cliezoo'
					) }
				</Alert>
			) }
			{ '' === said && (
				<Button
					variant="primary"
					className="w-full"
					isPending={ busy }
					onPress={ go }
				>
					{ __( 'Confirm', 'cliezoo' ) }
				</Button>
			) }
		</AuthLayout>
	);
}
