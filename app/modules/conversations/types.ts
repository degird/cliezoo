/**
 * What the conversations routes send back.
 */
import type { Message } from '../../packages/app/composer/MessageItem';

export interface Ref {
	uid: string;
	label: string;
}

export interface Conversation {
	uid: string;
	number?: string;
	title: string;
	description?: string;
	kind: 'thread' | 'direct';
	status: 'open' | 'closed';
	priority?: string;
	icon?: string | null;
	color?: string | null;
	tags?: string[] | null;
	access?: string;
	client?: Ref | null;
	project?: Ref | null;
	owner?: Ref | null;
	messages?: number;
	last_message?: string | null;
	last_activity?: string;
	last_by?: Ref | null;
	closed_at?: string | null;
	unread: number;
	/** Archived for everybody. */
	archived?: boolean;
	people: Ref[];
	me: {
		joined: boolean;
		muted: boolean;
		archived: boolean;
		snoozed_until: string | null;
	};
	last?: {
		text: string;
		internal: boolean;
		by: Ref | null;
		at: string;
	} | null;
}

export interface ThreadPage {
	data: Message[];
	meta: { next_cursor: string | null; has_more: boolean };
	seen?: Array< { person: Ref; read_at: string } >;
	scheduled?: Message[];
}
