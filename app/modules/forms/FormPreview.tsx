/**
 * What the form looks like to whoever fills it in, and what they read once
 * it is sent — drawn by the public page's own pieces, so the preview is the
 * page and not an impression of it.
 *
 * The answers typed here go nowhere: it is a place to try the questions.
 */
import { useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Tab, TabList, TabPanel, Tabs } from '@cliezoo/ui';
import {
	Ask,
	FormHeading,
	Thanks,
	type Answer,
	type Field,
} from '../../public/form';

/**
 * The preview.
 *
 * @param root0           Props.
 * @param root0.name      The form's heading.
 * @param root0.intro     The words before the questions.
 * @param root0.questions The questions, as saved.
 * @param root0.thanks    The words afterwards, as saved.
 * @param root0.goTo      Where they are sent instead, if anywhere.
 * @param root0.header    How the heading is drawn: on a band, or plain.
 * @param root0.accent    This form's own accent; empty takes the workspace's.
 * @param root0.logo      This form's own logo; empty takes the workspace's.
 */
export function FormPreview( {
	name,
	intro,
	questions,
	thanks,
	goTo,
	header = 'plain',
	accent = '',
	logo = '',
}: {
	name: string;
	intro: string;
	questions: Field[];
	thanks: string;
	goTo: string;
	header?: string;
	accent?: string;
	logo?: string;
} ) {
	const [ answers, setAnswers ] = useState< Record< string, Answer > >( {} );

	return (
		<section
			aria-label={ __( 'How it looks', 'cliezoo' ) }
			className="rounded-lg border border-line bg-surface p-4"
		>
			<h2 className="mb-2 text-sm font-semibold text-fg">
				{ __( 'How it looks', 'cliezoo' ) }
			</h2>
			<Tabs>
				<TabList aria-label={ __( 'Which page', 'cliezoo' ) }>
					<Tab id="form">{ __( 'Form page', 'cliezoo' ) }</Tab>
					<Tab id="thanks">{ __( 'Thank-you page', 'cliezoo' ) }</Tab>
				</TabList>
				<TabPanel id="form" className="pt-3">
					<div className="overflow-hidden rounded-xl border border-line bg-raised">
						<FormHeading
							name={ name }
							intro={ intro }
							logo={ logo }
							banner={ 'banner' === header }
							accent={ accent }
						/>
						<div className="px-6 pb-6 pt-6 sm:px-8">
							<div className="flex flex-col gap-4">
								{ questions.map( ( field ) => (
									<Ask
										key={ field.id }
										field={ field }
										value={ answers[ field.id ] }
										onChange={ ( answer ) =>
											setAnswers( ( was ) => ( {
												...was,
												[ field.id ]: answer,
											} ) )
										}
									/>
								) ) }
							</div>
							<p className="mt-4 text-xs text-muted">
								{ __(
									'Answers typed here are not sent anywhere.',
									'cliezoo'
								) }
							</p>
						</div>
					</div>
				</TabPanel>
				<TabPanel id="thanks" className="pt-3">
					{ goTo ? (
						<p className="text-sm text-muted">
							{ sprintf(
								/* translators: %s: a web address. */
								__(
									'They are sent to %s instead of reading a thank you.',
									'cliezoo'
								),
								goTo
							) }
						</p>
					) : (
						<Thanks
							thanks={
								thanks ||
								__(
									'Thank you — that has been sent.',
									'cliezoo'
								)
							}
						/>
					) }
				</TabPanel>
			</Tabs>
		</section>
	);
}
