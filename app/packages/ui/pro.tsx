/**
 * PRO badges (Blueprint §3.4): text-only information from the static
 * manifest in the boot data. There is no Pro code here. When Cliezoo Pro is
 * active and licensed the manifest is empty and nothing renders.
 */
import { __ } from '@wordpress/i18n';
import { ExternalLink } from 'lucide-react';
import { Heading } from 'react-aria-components';
// The dialog machinery loads with the rest of the overlays, so a badge
// nobody has pressed does not carry it into the first load.
import { AriaButton, AriaDialog } from './lazy';
import { getBoot, type ProFeature } from '@cliezoo/data';
import { DialogTrigger, Popover } from './overlay';
import { cx, focusRing } from './utils';

/**
 * The small "PRO" chip (screen readers hear "Pro feature").
 *
 * `relative` keeps the hidden label inside the chip. Without it the label is
 * placed against the nearest positioned ancestor, so a chip low in a scrolled
 * list (the sidebar's) escapes that list's clipping and makes the whole page
 * taller than the screen.
 * @param root0
 * @param root0.className
 */
export function ProChip( { className }: { className?: string } ) {
	return (
		<span
			className={ cx(
				'relative inline-flex items-center rounded px-1.5 py-px text-[0.625rem] font-bold tracking-wide text-pro-fg bg-pro',
				className
			) }
		>
			<span aria-hidden="true">PRO</span>
			<span className="sr-only">{ __( 'Pro feature', 'cliezoo' ) }</span>
		</span>
	);
}

/**
 * Manifest entries for a slot (empty when badges are off).
 *
 * @param slot Slot name, e.g. "nav.automations".
 */
export function proFeaturesFor( slot: string ): ProFeature[] {
	const pro = getBoot().pro;
	return pro.badges
		? pro.manifest.filter( ( item ) => item.slot === slot )
		: [];
}

/**
 * The information panel shown when a badged item is pressed: what it does,
 * "Upgrade to Cliezoo Pro" and "Learn more". It never opens a fake feature.
 * @param root0
 * @param root0.feature
 */
export function ProInfo( { feature }: { feature: ProFeature } ) {
	return (
		<AriaDialog className="w-80 p-4 outline-none">
			<div className="flex items-center gap-2">
				<Heading slot="title" className="text-sm font-semibold text-fg">
					{ feature.label }
				</Heading>
				<ProChip />
			</div>
			<ProInfoBody feature={ feature } />
		</AriaDialog>
	);
}

/**
 * The same explanation without a dialog around it, for the places that
 * already have one. Somewhere to press matters more than the wording: a
 * panel that describes a Pro feature and then offers no way to get it is
 * an advertisement with the address torn off.
 *
 * @param root0
 * @param root0.feature
 */
export function ProInfoBody( { feature }: { feature: ProFeature } ) {
	const pro = getBoot().pro;
	const needsLicence = !! pro.installed && ! pro.licensed;
	return (
		<>
			<p className="mt-2 text-sm text-muted">{ feature.description }</p>
			{ feature.example && (
				<p className="mt-2 rounded-md bg-sunken px-2.5 py-2 text-xs text-muted">
					{ feature.example }
				</p>
			) }
			<div className="mt-4 flex flex-wrap items-center gap-3">
				{ needsLicence ? (
					<a
						className={ cx(
							'inline-flex h-8 items-center rounded-md bg-accent px-3 text-sm font-medium text-accent-contrast hover:bg-accent-hover',
							focusRing
						) }
						href={ pro.licenceUrl }
					>
						{ __( 'Activate licence', 'cliezoo' ) }
					</a>
				) : (
					pro.upgradeUrl && (
						<a
							className={ cx(
								'inline-flex h-8 items-center gap-1.5 rounded-md bg-accent px-3 text-sm font-medium text-accent-contrast hover:bg-accent-hover',
								focusRing
							) }
							href={ pro.upgradeUrl }
							target="_blank"
							rel="noopener noreferrer"
						>
							{ __( 'Upgrade to Cliezoo Pro', 'cliezoo' ) }
							<ExternalLink size={ 14 } aria-hidden="true" />
						</a>
					)
				) }
				{ feature.docs && (
					<a
						className="text-sm text-accent-fg hover:underline"
						href={ feature.docs }
						target="_blank"
						rel="noopener noreferrer"
					>
						{ __( 'Learn more', 'cliezoo' ) }
					</a>
				) }
			</div>
		</>
	);
}

/**
 * A badged placeholder for a Pro feature at its natural place. Renders
 * nothing when badges are off, Pro is active, or the slot has no entry.
 * @param root0
 * @param root0.id
 * @param root0.variant
 * @param root0.only
 */
export function ProBadgeSlot( {
	id,
	variant = 'row',
	only,
}: {
	id: string;
	variant?: 'row' | 'chip';
	/** Just this one feature of the slot. */
	only?: string;
} ) {
	const features = proFeaturesFor( id ).filter(
		( feature ) => ! only || feature.id === only
	);
	if ( ! features.length ) {
		return null;
	}
	return (
		<>
			{ features.map( ( feature ) => (
				<DialogTrigger key={ feature.id }>
					<AriaButton
						className={ cx(
							variant === 'row'
								? 'flex w-full items-center gap-2 rounded-md px-2.5 py-1.5 text-start text-sm text-muted hover:bg-sunken'
								: 'inline-flex min-h-6 items-center gap-1.5 rounded-md px-1.5 text-sm text-muted hover:text-fg',
							focusRing
						) }
					>
						<span className="min-w-0 flex-1 truncate">
							{ feature.label }
						</span>
						<ProChip />
					</AriaButton>
					<Popover placement="bottom start">
						<ProInfo feature={ feature } />
					</Popover>
				</DialogTrigger>
			) ) }
		</>
	);
}
