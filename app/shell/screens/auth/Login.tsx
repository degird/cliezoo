/**
 * Sign in: password (+ 2FA step), passkey, or a way an add-on offers (Pro's
 * single sign-on, in the "auth.login" slot).
 *
 * There is no passwordless sign-in by email link. Somebody who just
 * accepted an invitation arrives here with `?login=` (their address) and
 * `?invited=1`, and signs in with the password they chose.
 */
import { useState, type FormEvent } from 'react';
import { __ } from '@wordpress/i18n';
import { KeyRound } from 'lucide-react';
import { api, getBoot, type ApiError } from '@cliezoo/data';
import { Alert, Button, Checkbox, Form, Link, TextField } from '@cliezoo/ui';
import { AuthLayout } from './AuthLayout';
import { Slot } from '../../../packages/app/slot';
import {
	TwoFactorStep,
	dropChallenge,
	finish,
	holdChallenge,
	type LoginResult,
} from './TwoFactor';

async function passkeyLogin( login: string ): Promise< LoginResult > {
	const { startAuthentication } = await import(
		/* webpackChunkName: "webauthn" */ '@simplewebauthn/browser'
	);
	const { options, challenge } = (
		await api.post< {
			options: { publicKey: Record< string, unknown > };
			challenge: string;
		} >( '/auth/passkey/login-options', { login } )
	).data;
	const credential = await startAuthentication( {
		optionsJSON: options.publicKey as never,
	} );
	return (
		await api.post< LoginResult >( '/auth/passkey/login', {
			challenge,
			id: credential.id,
			clientDataJSON: credential.response.clientDataJSON,
			authenticatorData: credential.response.authenticatorData,
			signature: credential.response.signature,
			userHandle: credential.response.userHandle ?? '',
			remember: true,
		} )
	).data;
}

/**
 * A second-step challenge handed over by a sign-in that left the page (a
 * single sign-on provider's), in the address's fragment: never sent to a
 * server, and taken out of the address at once.
 */
function handedChallenge(): string {
	if ( typeof window === 'undefined' ) {
		return '';
	}
	const found = /(?:^#|&)challenge=([A-Za-z0-9_-]{16,128})/.exec(
		window.location.hash
	);
	if ( ! found ) {
		return '';
	}
	window.history.replaceState(
		null,
		'',
		window.location.pathname + window.location.search
	);
	holdChallenge( found[ 1 ] );
	return found[ 1 ];
}

/**
 * The page's query string, with plain permalinks too (where it sits after
 * the hash route).
 */
function query(): URLSearchParams {
	const { pretty } = getBoot().routes;
	return new URLSearchParams(
		pretty
			? window.location.search
			: window.location.hash.replace( /^[^?]*/, '' )
	);
}

export default function Login() {
	const [ handed ] = useState( handedChallenge );
	const params = query();
	const invited = params.get( 'invited' ) === '1';
	const [ step, setStep ] = useState< 'password' | '2fa' >(
		handed ? '2fa' : 'password'
	);
	const [ login, setLogin ] = useState(
		( params.get( 'login' ) ?? '' ).slice( 0, 200 )
	);
	const [ password, setPassword ] = useState( '' );
	const [ remember, setRemember ] = useState( true );
	const [ challenge, setChallenge ] = useState( handed );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );

	const run = async ( fn: () => Promise< void > ) => {
		setBusy( true );
		setError( '' );
		try {
			await fn();
		} catch ( failure ) {
			const apiError = failure as ApiError & { name?: string };
			if (
				apiError.name === 'NotAllowedError' ||
				apiError.name === 'AbortError'
			) {
				setError(
					__( 'The passkey request was cancelled.', 'cliezoo' )
				);
			} else {
				setError(
					apiError.message ||
						__(
							'Something went wrong. Please try again.',
							'cliezoo'
						)
				);
			}
		} finally {
			setBusy( false );
		}
	};

	const submitPassword = ( event: FormEvent ) => {
		event.preventDefault();
		run( async () => {
			const result = (
				await api.post< LoginResult >( '/auth/login', {
					login,
					password,
					remember,
				} )
			).data;
			if ( result.two_factor_required ) {
				// The step has an address of its own; the challenge is
				// handed to it in memory rather than in the address.
				holdChallenge( result.challenge ?? '' );
				setChallenge( result.challenge ?? '' );
				setStep( '2fa' );
				return;
			}
			finish( result );
		} );
	};

	if ( step === '2fa' ) {
		return (
			<TwoFactorStep
				challenge={ challenge }
				onExpired={ () => {
					dropChallenge();
					setStep( 'password' );
				} }
			/>
		);
	}

	return (
		<AuthLayout
			title={ __( 'Sign in', 'cliezoo' ) }
			subtitle={
				invited
					? __(
							'Your invitation is accepted. Sign in to continue.',
							'cliezoo'
						)
					: undefined
			}
		>
			<Form onSubmit={ submitPassword } className="space-y-4">
				{ error && <Alert tone="error">{ error }</Alert> }
				<TextField
					label={ __( 'Email or username', 'cliezoo' ) }
					value={ login }
					onChange={ setLogin }
					isRequired
					autoComplete="username webauthn"
				/>
				<TextField
					label={ __( 'Password', 'cliezoo' ) }
					type="password"
					value={ password }
					onChange={ setPassword }
					isRequired
					// eslint-disable-next-line jsx-a11y/no-autofocus -- The address is filled in; the password is what is left.
					autoFocus={ invited && login !== '' }
					autoComplete="current-password"
				/>
				<div className="flex items-center justify-between">
					<Checkbox isSelected={ remember } onChange={ setRemember }>
						{ __( 'Keep me signed in', 'cliezoo' ) }
					</Checkbox>
					<Link href="/auth/reset" className="text-sm">
						{ __( 'Forgot password?', 'cliezoo' ) }
					</Link>
				</div>
				<Button
					type="submit"
					variant="primary"
					className="w-full"
					isPending={ busy }
				>
					{ __( 'Sign in', 'cliezoo' ) }
				</Button>
			</Form>
			<div className="my-5 flex items-center gap-3 text-xs text-subtle">
				<span className="h-px flex-1 bg-line" />
				{ __( 'or', 'cliezoo' ) }
				<span className="h-px flex-1 bg-line" />
			</div>
			<div className="space-y-2">
				<Slot name="auth.login" badge={ false } />
				{ typeof window !== 'undefined' &&
					'PublicKeyCredential' in window && (
						<Button
							className="w-full"
							icon={ <KeyRound size={ 16 } aria-hidden="true" /> }
							isDisabled={ busy }
							onPress={ () =>
								run( async () =>
									finish( await passkeyLogin( login ) )
								)
							}
						>
							{ __( 'Sign in with a passkey', 'cliezoo' ) }
						</Button>
					) }
			</div>
		</AuthLayout>
	);
}
