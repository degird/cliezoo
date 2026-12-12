/**
 * What is waiting on the client, each with the one thing to do.
 *
 * The home's counters said how many things were waiting and not which, nor
 * where to deal with them: a document to sign was in an email somewhere. This
 * is one list — sign, answer, pay, review — each item a link to the page where
 * it is done. Nothing here is new; it is what the studio already sent, found.
 */
import { __ } from '@wordpress/i18n';
import {
	CreditCard,
	FileCheck2,
	FileSignature,
	ListChecks,
	ListTodo,
	MessageSquareText,
	type LucideIcon,
} from 'lucide-react';
import { api, formatDate, safeHref, useQuery } from '@cliezoo/data';
import { Badge, ErrorState, Skeleton } from '@cliezoo/ui';
import { RouterLink } from '../../packages/app';

type Todo = {
	kind: string;
	title: string;
	action: string;
	url?: string;
	path?: string;
	due?: string;
	late?: boolean;
};

const ICONS: Record< string, LucideIcon > = {
	sign: FileSignature,
	answer: FileCheck2,
	pay: CreditCard,
	answer_form: MessageSquareText,
	review: ListChecks,
	tasks: ListTodo,
};

export function Todos() {
	const todos = useQuery( {
		queryKey: [ 'portal', 'todos' ],
		queryFn: async () =>
			( await api.get< Todo[] >( '/portal/todos' ) ).data,
	} );

	if ( todos.isPending ) {
		return <Skeleton className="h-24" />;
	}
	if ( todos.isError ) {
		return (
			<ErrorState
				error={ todos.error }
				onRetry={ () => todos.refetch() }
			/>
		);
	}
	// Nothing waiting is said once, further down the page; an empty box
	// here would say it twice.
	if ( ! todos.data?.length ) {
		return null;
	}

	return (
		<section
			aria-labelledby="portal-todos"
			className="rounded-lg border border-line bg-raised"
		>
			<h2
				id="portal-todos"
				className="border-b border-line px-4 py-2.5 text-sm font-semibold text-fg"
			>
				{ __( 'Waiting on you', 'cliezoo' ) }
			</h2>
			<ul className="divide-y divide-line">
				{ todos.data.map( ( todo, index ) => {
					const Icon = ICONS[ todo.kind ] ?? ListTodo;
					const cls =
						'inline-flex min-h-10 shrink-0 items-center rounded-md bg-accent px-3 text-sm font-medium text-accent-contrast hover:bg-accent-hover shadow-sm focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent';
					return (
						<li
							key={ `${ todo.kind }-${ index }` }
							className="flex flex-wrap items-center gap-3 px-4 py-3"
						>
							<Icon
								size={ 18 }
								aria-hidden="true"
								className="shrink-0 text-muted"
							/>
							<div className="min-w-0 flex-1">
								<p className="truncate font-medium text-fg">
									{ todo.title }
								</p>
								{ !! todo.due && (
									<p className="text-xs text-muted">
										{ __( 'Due', 'cliezoo' ) }{ ' ' }
										{ formatDate( todo.due ) }
										{ todo.late && (
											<Badge
												tone="danger"
												className="ms-2"
											>
												{ __( 'Late', 'cliezoo' ) }
											</Badge>
										) }
									</p>
								) }
							</div>
							{ todo.url ? (
								<a
									href={ safeHref( todo.url ) }
									className={ cls }
									aria-label={ `${ todo.action }: ${ todo.title }` }
								>
									{ todo.action }
								</a>
							) : (
								<RouterLink
									to={ todo.path ?? '/' }
									className={ cls }
									aria-label={ `${ todo.action }: ${ todo.title }` }
								>
									{ todo.action }
								</RouterLink>
							) }
						</li>
					);
				} ) }
			</ul>
		</section>
	);
}

export default Todos;
