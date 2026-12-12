/**
 * The Boards module's registrations: the boards themselves, one board, my
 * tasks, and the Tasks tab a project and a client get.
 *
 * The record is a **task**, everywhere, including in anything that happens
 * to it — trashing it, turning it into a request, adding several at once.
 * A **card** is only the thing a board draws to stand for one: a column
 * holds cards, a card is dragged, a board setting decides what a new card
 * looks like. Nothing else is a card, and nothing else is a work item.
 */
import { lazy } from 'react';
import { __ } from '@wordpress/i18n';
import { getBoot, can } from '@cliezoo/data';
import { CheckSquare, Columns3, ListChecks } from 'lucide-react';
import {
	registerCommand,
	registerNavItems,
	registerRecordLink,
	registerRecordTabs,
	registerRoutes,
} from '../../packages/app/registry';

export function registerBoards(): void {
	registerRoutes( [
		{
			path: '/boards',
			// Offered to clients in the navigation, so theirs to open.
			audience: 'all',
			title: __( 'Boards', 'cliezoo' ),
			module: 'boards',
			component: () =>
				import( /* webpackChunkName: "boards" */ './BoardsScreen' ),
		},
		{
			path: '/boards/$uid',
			// Offered to clients in the navigation, so theirs to open.
			audience: 'all',
			title: __( 'Board', 'cliezoo' ),
			module: 'boards',
			component: () =>
				import( /* webpackChunkName: "boards" */ './BoardScreen' ),
		},
		{
			path: '/tasks',
			title: __( 'All tasks', 'cliezoo' ),
			module: 'boards',
			// A client's tasks are the ones they are shown: the same list as
			// "My tasks".
			audience: 'all',
			redirectTo: ( _params, boot, search ) =>
				'client' === boot.user?.kind
					? {
							to: '/my-tasks',
							search: search.task ? { task: search.task } : {},
						}
					: null,
			component: () =>
				import( /* webpackChunkName: "boards" */ './AllTasksScreen' ),
		},
		{
			path: '/my-tasks',
			// Offered to clients in the navigation, so theirs to open.
			audience: 'all',
			title: __( 'My tasks', 'cliezoo' ),
			module: 'boards',
			component: () =>
				import( /* webpackChunkName: "boards" */ './MyTasksScreen' ),
		},
	] );

	// One task by its own address, opened over the list it belongs to: all
	// tasks for the team, a client's own for a client, who also reaches
	// their tasks at /tasks.
	registerRoutes( [
		{
			path: '/tasks/$uid',
			title: __( 'Task', 'cliezoo' ),
			module: 'boards',
			audience: 'all',
			redirectTo: ( params, boot ) => ( {
				to: 'client' === boot.user?.kind ? '/my-tasks' : '/tasks',
				search: { task: params.uid },
			} ),
		},
	] );

	registerNavItems( [
		{
			id: 'my-tasks',
			label: __( 'My tasks', 'cliezoo' ),
			to: '/my-tasks',
			icon: CheckSquare,
			group: 'work',
			order: 10,
			module: 'boards',
			audience: 'all',
			mobile: true,
		},
		{
			id: 'boards',
			label: __( 'Boards', 'cliezoo' ),
			to: '/boards',
			icon: Columns3,
			group: 'work',
			order: 20,
			module: 'boards',
			audience: 'all',
			mobile: true,
		},
		{
			id: 'tasks',
			label: __( 'All tasks', 'cliezoo' ),
			to: '/tasks',
			icon: ListChecks,
			group: 'work',
			order: 30,
			module: 'boards',
			audience: 'staff',
		},
	] );

	registerRecordLink( 'boards', ( uid ) => `/boards/${ uid }` );
	// All tasks is the team's list; a client opens a task from theirs.
	registerRecordLink( 'tasks', ( uid ) =>
		getBoot().user?.client
			? `/my-tasks?task=${ uid }`
			: `/tasks?task=${ uid }`
	);

	registerRecordTabs( [
		{
			id: 'projects.tasks',
			type: 'projects',
			label: __( 'Tasks', 'cliezoo' ),
			order: 20,
			module: 'boards',
			// A client sees what is theirs here; the server says what that is.
			audience: 'all',
			component: lazy(
				() => import( /* webpackChunkName: "boards" */ './BoardsTab' )
			),
		},
		{
			id: 'clients.tasks',
			type: 'clients',
			label: __( 'Tasks', 'cliezoo' ),
			order: 35,
			module: 'boards',
			component: lazy(
				() => import( /* webpackChunkName: "boards" */ './BoardsTab' )
			),
		},
	] );

	registerCommand( {
		id: 'boards.open',
		label: __( 'Boards', 'cliezoo' ),
		group: __( 'Go to', 'cliezoo' ),
		keywords: [ 'board', 'kanban', 'task', 'list', 'card' ],
		run: ( { navigate } ) => navigate( '/boards' ),
	} );

	registerCommand( {
		id: 'boards.all',
		label: __( 'All tasks', 'cliezoo' ),
		group: __( 'Go to', 'cliezoo' ),
		keywords: [ 'task', 'everything', 'search', 'find' ],
		run: ( { navigate } ) => navigate( '/tasks' ),
	} );

	registerCommand( {
		id: 'boards.mine',
		label: __( 'My tasks', 'cliezoo' ),
		group: __( 'Go to', 'cliezoo' ),
		keywords: [ 'my', 'task', 'todo', 'assigned', 'due' ],
		run: ( { navigate } ) => navigate( '/my-tasks' ),
	} );
	registerCommand( {
		id: 'boards.new',
		label: __( 'New board', 'cliezoo' ),
		group: 'create',
		keywords: [ 'board', 'kanban', 'tasks' ],
		visible: ( boot ) => can.toggle( boot.user, 'create_boards' ),
		run: ( { navigate } ) => navigate( '/boards?new=1' ),
	} );
}
