/**
 * Who agreed to what, on any form.
 *
 * The register a data-protection question is answered from: each agreement
 * in the words it was asked in at the time — which the answer keeps, so a
 * question reworded since does not change what somebody agreed to.
 */
import { __ } from '@wordpress/i18n';
import { Download } from 'lucide-react';
import { api, formatDate, useQuery } from '@cliezoo/data';
import { Button, Dialog, ErrorState, Skeleton } from '@cliezoo/ui';
import { Link } from '@tanstack/react-router';
import { recordPath } from '../../packages/app/registry';

type Consent = {
	uid: string;
	agreed_at: string;
	who: string;
	email: string;
	agreed_to: string;
	form: string;
	form_name: string;
};

type Register = { rows: Consent[]; name: string; csv: string };

/**
 * The dialog.
 *
 * @param root0              Props.
 * @param root0.isOpen       Whether it is open.
 * @param root0.onOpenChange Told when it closes.
 */
export function ConsentRegister( {
	isOpen,
	onOpenChange,
}: {
	isOpen: boolean;
	onOpenChange: ( open: boolean ) => void;
} ) {
	const register = useQuery< Register >( {
		queryKey: [ 'forms', 'consents' ],
		enabled: isOpen,
		queryFn: async () =>
			( await api.get< Register >( '/forms/consents' ) ).data,
	} );
	const rows = register.data?.rows ?? [];

	const download = () => {
		if ( ! register.data ) {
			return;
		}
		const blob = new Blob( [ '﻿' + register.data.csv ], {
			type: 'text/csv;charset=utf-8',
		} );
		const url = URL.createObjectURL( blob );
		const link = document.createElement( 'a' );
		link.href = url;
		link.download = register.data.name;
		link.click();
		URL.revokeObjectURL( url );
	};

	return (
		<Dialog
			isOpen={ isOpen }
			onOpenChange={ onOpenChange }
			size="lg"
			title={ __( 'Who agreed to what', 'cliezoo' ) }
		>
			<p className="mb-3 text-sm text-muted">
				{ __(
					'Every agreement given on a form, in the words it was asked in at the time, newest first.',
					'cliezoo'
				) }
			</p>
			{ register.isPending && <Skeleton className="h-32" /> }
			{ register.error && (
				<ErrorState
					error={ register.error }
					onRetry={ () => register.refetch() }
				/>
			) }
			{ ! register.isPending && ! register.error && ! rows.length && (
				<p className="text-sm text-muted">
					{ __(
						'Nobody has agreed to anything yet. A form asks with a “Something to agree to” question.',
						'cliezoo'
					) }
				</p>
			) }
			{ rows.length > 0 && (
				<>
					<div className="mb-2 flex justify-end">
						<Button
							size="sm"
							variant="ghost"
							icon={ <Download size={ 14 } aria-hidden="true" /> }
							onPress={ download }
						>
							{ __( 'As a spreadsheet', 'cliezoo' ) }
						</Button>
					</div>
					<div className="max-h-96 overflow-auto">
						<table className="w-full text-sm">
							<thead>
								<tr className="text-start text-xs text-muted">
									<th className="p-2 text-start font-medium">
										{ __( 'Who', 'cliezoo' ) }
									</th>
									<th className="p-2 text-start font-medium">
										{ __(
											'What they agreed to',
											'cliezoo'
										) }
									</th>
									<th className="p-2 text-start font-medium">
										{ __( 'On the form', 'cliezoo' ) }
									</th>
									<th className="p-2 text-start font-medium">
										{ __( 'When', 'cliezoo' ) }
									</th>
								</tr>
							</thead>
							<tbody>
								{ rows.map( ( one, at ) => (
									<tr
										key={ `${ one.uid }-${ at }` }
										className="border-t border-line align-top"
									>
										<td className="p-2 text-fg">
											{ one.who ||
												__( 'Somebody', 'cliezoo' ) }
											<span className="block text-xs text-muted">
												{ one.email }
											</span>
										</td>
										<td className="p-2 text-fg">
											{ one.agreed_to }
										</td>
										<td className="p-2">
											{ one.form ? (
												<Link
													to={ recordPath(
														'forms',
														one.form
													) }
													className="text-accent-fg underline"
												>
													{ one.form_name }
												</Link>
											) : (
												one.form_name
											) }
										</td>
										<td className="whitespace-nowrap p-2 text-muted">
											{ one.agreed_at
												? formatDate( one.agreed_at )
												: '' }
										</td>
									</tr>
								) ) }
							</tbody>
						</table>
					</div>
				</>
			) }
		</Dialog>
	);
}
