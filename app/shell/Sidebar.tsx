/**
 * Grouped, collapsible sidebar with the quick-access panel.
 */
import { Suspense, lazy, useEffect, useRef, useState } from 'react';
import { Link, useRouterState } from '@tanstack/react-router';
import { __ } from '@wordpress/i18n';
import {
	ChevronDown,
	ChevronsLeft,
	ChevronsRight,
	Crown,
	Settings,
	SlidersHorizontal,
} from 'lucide-react';
import { useSavePreferences, usePreferences, useSession } from '@cliezoo/data';
import { IconButton, ProBadgeSlot, cx, proFeaturesFor } from '@cliezoo/ui';
import type { NavGroup, NavItem } from '../packages/app/registry';
import { Slot, useRegistry } from '../packages/app/slot';
import { availableItems, groupLabel, sidebarGroups } from './nav';
import { Logo } from './Logo';
import { CompanySwitcher } from './CompanySwitcher';

const CustomizeSidebar = lazy(
	() => import( /* webpackChunkName: "customize" */ './CustomizeSidebar' )
);

// Favourites, recents and my projects: loaded after the first paint.
const QuickAccess = lazy(
	() => import( /* webpackChunkName: "quick-access" */ './QuickAccess' )
);

/** Shown without a heading and never folded: the closing account link. */
const ALWAYS_OPEN: NavGroup[] = [ 'settings' ];

/** Unfolded until the person folds them: the way home (Home, Inbox …). */
const OPEN_BY_DEFAULT: NavGroup[] = [ 'personal' ];

/**
 * Whether a group is unfolded. The saved list holds only the groups the
 * person turned away from their default, so a new group needs no migration.
 *
 * @param toggled Groups turned away from their default.
 * @param group   The group.
 */
function isUnfolded( toggled: string[], group: NavGroup ): boolean {
	return OPEN_BY_DEFAULT.includes( group ) !== toggled.includes( group );
}

/**
 * The list with one group turned the other way.
 *
 * @param toggled Groups turned away from their default.
 * @param group   The group.
 */
function flip( toggled: string[], group: NavGroup ): string[] {
	return toggled.includes( group )
		? toggled.filter( ( one ) => one !== group )
		: [ ...toggled, group ];
}

/**
 * The Settings link as an icon, for the sidebar's header and the top bar.
 * It is the registered "settings" item, so who may see it is decided in one
 * place; nothing renders for somebody who may not open Settings.
 *
 * @param root0
 * @param root0.className
 * @param root0.onNavigate
 */
export function SettingsLink( {
	className,
	onNavigate,
}: {
	className?: string;
	onNavigate?: () => void;
} ) {
	useRegistry();
	const boot = useSession( ( s ) => s.boot );
	const item = availableItems( boot ).find(
		( one ) => one.id === 'settings'
	);
	if ( ! item ) {
		return null;
	}
	return (
		<Link
			to={ item.to }
			onClick={ onNavigate }
			aria-label={ item.label }
			title={ item.label }
			activeProps={ { 'aria-current': 'page' } }
			className={ cx(
				'inline-flex size-9 shrink-0 items-center justify-center rounded-md text-muted hover:bg-sunken hover:text-fg',
				'focus-visible:outline-2 focus-visible:outline-focus data-[status=active]:text-accent-fg',
				className
			) }
		>
			<Settings size={ 18 } aria-hidden="true" />
		</Link>
	);
}

/**
 * Whether a path is the given one or below it.
 *
 * @param pathname Current path.
 * @param base     Path to test against.
 */
function under( pathname: string, base: string ): boolean {
	return pathname === base || pathname.startsWith( `${ base }/` );
}

/**
 * The group the current page belongs to, so it starts unfolded.
 *
 * @param groups   Visible groups.
 * @param pathname Current path.
 */
function activeGroupOf(
	groups: Array< { group: NavGroup; items: NavItem[] } >,
	pathname: string
): NavGroup | undefined {
	return groups.find( ( { items } ) =>
		items.some(
			( item ) =>
				( item.to !== '/' && under( pathname, item.to ) ) ||
				( !! item.section && under( pathname, item.section ) )
		)
	)?.group;
}

/**
 * The sidebar. `mobile` renders it inside the navigation drawer.
 * @param root0
 * @param root0.mobile
 * @param root0.onNavigate
 */
export function Sidebar( {
	mobile = false,
	onNavigate,
}: {
	mobile?: boolean;
	onNavigate?: () => void;
} ) {
	useRegistry();
	const boot = useSession( ( s ) => s.boot );
	const prefs = usePreferences();
	const save = useSavePreferences();
	const pathname = useRouterState( { select: ( s ) => s.location.pathname } );
	const [ customizing, setCustomizing ] = useState( false );
	const collapsed = ! mobile && prefs.sidebar_collapsed;
	// Settings lives in the header and Cliezoo Pro above the footer, both
	// out of the scrolling list.
	const all = sidebarGroups( boot, prefs );
	const upgrade = all
		.flatMap( ( entry ) => entry.items )
		.find( ( item ) => item.id === 'upgrade' );
	const groups = all.map( ( entry ) => ( {
		...entry,
		items: entry.items.filter(
			( item ) => item.id !== 'settings' && item.id !== 'upgrade'
		),
	} ) );
	const activeGroup = activeGroupOf( groups, pathname );
	const [ toggled, setToggled ] = useState< string[] >(
		() => prefs.nav_groups_toggled
	);

	// Arriving at a page unfolds its group, so where you are is never hidden.
	useEffect( () => {
		if ( activeGroup && ! ALWAYS_OPEN.includes( activeGroup ) ) {
			setToggled( ( now ) =>
				isUnfolded( now, activeGroup ) ? now : flip( now, activeGroup )
			);
		}
	}, [ activeGroup ] );

	// Saved after the change lands, from the state as it is then, so quick
	// presses on several groups each count. Unfolding for the page you are
	// on is not saved: only what the person chose.
	const chosen = useRef( false );
	useEffect( () => {
		if ( chosen.current ) {
			chosen.current = false;
			save.mutate( { nav_groups_toggled: toggled } );
		}
	}, [ toggled ] ); // eslint-disable-line react-hooks/exhaustive-deps

	// The page you are on is in view in the list, not under its footer.
	// Only the list scrolls, and only as far as it has to.
	const navRef = useRef< HTMLElement >( null );
	const hereOpen =
		!! activeGroup &&
		( ALWAYS_OPEN.includes( activeGroup ) ||
			isUnfolded( toggled, activeGroup ) );
	useEffect( () => {
		const nav = navRef.current;
		const current = nav?.querySelector< HTMLElement >(
			'[aria-current="page"]'
		);
		if ( ! nav || ! current ) {
			return;
		}
		const box = nav.getBoundingClientRect();
		const item = current.getBoundingClientRect();
		if ( item.bottom > box.bottom ) {
			nav.scrollTop += item.bottom - box.bottom + 8;
		} else if ( item.top < box.top ) {
			nav.scrollTop -= box.top - item.top + 8;
		}
	}, [ pathname, hereOpen ] );

	const toggle = ( group: NavGroup ) => {
		chosen.current = true;
		setToggled( ( now ) => flip( now, group ) );
	};

	return (
		<div
			className={ cx(
				'flex h-full flex-col bg-surface',
				! mobile && 'border-e border-line'
			) }
		>
			{ /* Same height, colour and rule as the top bar, so the two read
			     as one row; it stays put while the list below scrolls. */ }
			<div
				className={ cx(
					'flex h-14 shrink-0 items-center gap-2 border-b border-line bg-bg',
					collapsed ? 'justify-center px-2' : 'px-3'
				) }
			>
				<Link
					to="/"
					onClick={ onNavigate }
					className="flex min-w-0 flex-1 items-center gap-2 rounded-md focus-visible:outline-2 focus-visible:outline-focus"
				>
					<Logo />
					{ /* The mark is decoration — it is aria-hidden, and a
					     workspace that has not uploaded a logo has nothing
					     else in here. Folded, that left the link to the
					     overview with no name at all, so the name is said
					     quietly rather than dropped. */ }
					<span
						className={
							collapsed
								? 'sr-only'
								: 'truncate text-sm font-semibold text-fg'
						}
					>
						{ boot.workspace.name || boot.branding.logoAlt }
					</span>
				</Link>
				{ /* Beside the studio's own: an add-on's mark, such as a client's
				     logo in their portal. Never a badge: a client sees this. */ }
				{ ! collapsed && <Slot name="shell.brand" badge={ false } /> }
				{ /* Folded, there is no room: the top bar carries it then. */ }
				{ ! collapsed && <SettingsLink onNavigate={ onNavigate } /> }
			</div>
			{ ! collapsed && <CompanySwitcher /> }
			<nav
				data-tour="nav"
				aria-label={ __( 'Main', 'cliezoo' ) }
				id="cliezoo-nav"
				ref={ navRef }
				tabIndex={ -1 }
				// `relative` makes the list the box its hidden labels are placed
				// in, so they scroll and clip with it instead of stretching the
				// page.
				className={ cx(
					'relative min-h-0 flex-1 overflow-y-auto outline-none',
					collapsed ? 'px-2' : 'px-2.5'
				) }
			>
				{ groups.map( ( { group, items } ) => {
					const hasBadges =
						! collapsed &&
						proFeaturesFor( `nav.${ group }` ).length;
					if ( ! items.length && ! hasBadges ) {
						return null;
					}
					const label = groupLabel( group );
					const foldable =
						! collapsed &&
						!! label &&
						! ALWAYS_OPEN.includes( group );
					const isOpen = ! foldable || isUnfolded( toggled, group );
					const listId = `cliezoo-nav-${ group }`;
					return (
						<div
							key={ group }
							// A rule under every group, the last one included.
							className="border-b border-line py-2"
						>
							{ foldable && (
								<button
									type="button"
									aria-expanded={ isOpen }
									aria-controls={ listId }
									onClick={ () => toggle( group ) }
									className={ cx(
										'flex w-full items-center gap-2 rounded-md px-2.5 py-1.5 text-start text-[0.7rem] font-semibold uppercase tracking-wider text-subtle hover:bg-sunken hover:text-fg',
										'focus-visible:outline-2 focus-visible:outline-focus'
									) }
								>
									<span className="flex-1 truncate">
										{ label }
									</span>
									<ChevronDown
										size={ 14 }
										aria-hidden="true"
										className={ cx(
											'shrink-0 transition-transform motion-reduce:transition-none',
											! isOpen &&
												'-rotate-90 rtl:rotate-90'
										) }
									/>
								</button>
							) }
							<div id={ listId } hidden={ ! isOpen }>
								<ul className="space-y-px">
									{ items.map( ( item ) => {
										const Icon = item.icon;
										// Current anywhere in its area, not only
										// on the screen the link opens.
										const inSection =
											!! item.section &&
											under( pathname, item.section );
										return (
											<li key={ item.id }>
												<Link
													to={ item.to }
													onClick={ onNavigate }
													aria-current={
														inSection
															? 'page'
															: undefined
													}
													activeOptions={ {
														exact: item.to === '/',
													} }
													// Which one you are on is
													// said, not only coloured.
													activeProps={ {
														'aria-current': 'page',
													} }
													title={
														collapsed
															? item.label
															: undefined
													}
													className={ cx(
														'flex items-center gap-2.5 rounded-md py-1.5 text-sm font-medium text-muted hover:bg-sunken hover:text-fg',
														'focus-visible:outline-2 focus-visible:outline-focus',
														'data-[status=active]:bg-accent-subtle data-[status=active]:text-accent-fg',
														inSection &&
															'bg-accent-subtle text-accent-fg',
														collapsed
															? 'justify-center px-0'
															: 'px-2.5'
													) }
												>
													{ Icon && (
														<Icon
															size={ 18 }
															aria-hidden={ true }
															className="shrink-0"
														/>
													) }
													<span
														className={ cx(
															'truncate',
															collapsed &&
																'sr-only'
														) }
													>
														{ item.label }
													</span>
												</Link>
											</li>
										);
									} ) }
								</ul>
								{ ! collapsed && (
									<ProBadgeSlot id={ `nav.${ group }` } />
								) }
							</div>
						</div>
					);
				} ) }
				{ ! collapsed && (
					<Suspense fallback={ null }>
						<QuickAccess onNavigate={ onNavigate } />
					</Suspense>
				) }
			</nav>
			{ /* Fixed above the footer, and gone once Pro is active (the
			     item is only registered as visible while it is not). */ }
			{ upgrade && (
				<div className="shrink-0 border-t border-line p-2">
					<Link
						to={ upgrade.to }
						onClick={ onNavigate }
						activeProps={ { 'aria-current': 'page' } }
						title={ collapsed ? upgrade.label : undefined }
						className={ cx(
							'flex items-center gap-2.5 rounded-md py-1.5 text-sm font-medium text-muted hover:bg-sunken hover:text-fg',
							'focus-visible:outline-2 focus-visible:outline-focus',
							'data-[status=active]:bg-accent-subtle data-[status=active]:text-accent-fg',
							collapsed ? 'justify-center px-0' : 'px-2.5'
						) }
					>
						<Crown
							size={ 18 }
							aria-hidden="true"
							className="shrink-0"
						/>
						<span
							className={ cx(
								'truncate',
								collapsed && 'sr-only'
							) }
						>
							{ upgrade.label }
						</span>
					</Link>
				</div>
			) }
			<div
				className={ cx(
					'flex shrink-0 items-center gap-1 border-t border-line p-2',
					collapsed ? 'flex-col' : 'justify-between'
				) }
			>
				<IconButton
					label={ __( 'Customize sidebar', 'cliezoo' ) }
					icon={
						<SlidersHorizontal size={ 16 } aria-hidden="true" />
					}
					size="sm"
					onPress={ () => setCustomizing( true ) }
				/>
				{ ! mobile && (
					<IconButton
						label={
							collapsed
								? __( 'Expand sidebar', 'cliezoo' )
								: __( 'Collapse sidebar', 'cliezoo' )
						}
						icon={
							collapsed ? (
								<ChevronsRight
									size={ 16 }
									aria-hidden="true"
									className="rtl:rotate-180"
								/>
							) : (
								<ChevronsLeft
									size={ 16 }
									aria-hidden="true"
									className="rtl:rotate-180"
								/>
							)
						}
						size="sm"
						shortcut="["
						onPress={ () =>
							save.mutate( { sidebar_collapsed: ! collapsed } )
						}
					/>
				) }
			</div>
			{ customizing && (
				<Suspense fallback={ null }>
					<CustomizeSidebar
						isOpen={ customizing }
						onOpenChange={ setCustomizing }
					/>
				</Suspense>
			) }
		</div>
	);
}
