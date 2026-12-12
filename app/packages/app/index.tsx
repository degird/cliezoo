/**
 * The cliezoo app package: the app shell, router and extension API.
 * Exposed as window.cliezoo.app (handle cliezoo-app):
 *
 *     const { registerRoutes, registerNavItems, registerSlotFill } = window.cliezoo.app;
 */
import { lazy } from 'react';
import { registerCore } from '../../shell/register';
import { registerModules } from '../../modules';
import { start } from './mount';

export {
	registry,
	registerRoutes,
	registerNavItems,
	registerSlotFill,
	registerCommand,
	registerFieldType,
	registerWidget,
	registerAiAction,
	registerAiStreamer,
	getAiStreamer,
	aiActionsFor,
	applies,
	registerRecordLink,
	registerRecordTabs,
	registerPortalSection,
	registerSettingsSection,
	registerViewSource,
	recordPath,
	registerContentSaver,
	contentSaver,
	registerRenamedUpload,
	getRenamedUpload,
	registerFileDrop,
	getFileDrop,
} from './registry';
export type {
	RecordTab,
	PortalSectionDef,
	RenamedUpload,
	FileDrop,
	NavItem,
	NavGroup,
	RouteDef,
	SlotFill,
	Command,
	FieldTypeDef,
	WidgetDef,
	AiActionDef,
	AiStreamer,
	Audience,
	SettingsSection,
	SettingsGroup,
	ViewSource,
	ContentSave,
	ContentSaver,
} from './registry';
export { Slot, useSlotHasFills, useRegistry } from './slot';
export { uploadTo } from './record/upload';
export { useAskedToCreate, useCreating } from './useAskedToCreate';
export { toMinor } from './form/customField';
export { CatalogueFor, included } from './pricing';
export type { CatalogueSlotProps, Picked } from './pricing';
export { CatalogueTabs } from '../../modules/catalogue/CatalogueTabs';
export { registerDocsView } from '../../modules/docs/views';
export type { DocsView } from '../../modules/docs/views';
export { useUnsavedGuard } from './form/unsaved';
export { toHtml } from './composer/markdown';
export { copyText } from './copy';
export type { Uploaded } from './record/upload';
export { getRouter } from './mount';
export { PageHeader, Page } from '../../shell/Page';
export {
	Link as RouterLink,
	Outlet,
	useNavigate,
	useParams,
	useSearch,
	useLocation,
	useRouter,
	useMatchRoute,
} from '@tanstack/react-router';

registerCore();
registerModules();
start();

/**
 * The universal list, loaded on first use (its own chunk).
 */
export const EntityList = lazy(
	() => import( /* webpackChunkName: "list" */ './list/EntityList' )
);
export type { EntityListProps } from './list/EntityList';

/**
 * A record's page and the form for a record, for an add-on's own record
 * types — the same pieces Free's screens are made of, loaded on first use.
 */
export const RecordScreen = lazy( () =>
	import( './record/RecordScreen' ).then( ( m ) => ( {
		default: m.RecordScreen,
	} ) )
);
export type { RecordScreenProps } from './record/RecordScreen';
export const RecordForm = lazy( () =>
	import( './form/RecordForm' ).then( ( m ) => ( {
		default: m.RecordForm,
	} ) )
);
export type { RecordFormProps, FormSection } from './form/RecordForm';

/**
 * The question editor forms use, for a page that asks questions of its own
 * (Cliezoo Pro's booking pages). In the forms chunk.
 */
export const QuestionEditor = lazy( () =>
	import(
		/* webpackChunkName: "forms" */ '../../modules/forms/QuestionEditor'
	).then( ( m ) => ( { default: m.QuestionEditor } ) )
);
export type { Question } from '../../modules/forms/QuestionEditor';

/**
 * A short address for a page meant for anybody (a form's, a booking page's),
 * in its own chunk as forms load it.
 */
export const ShortAddress = lazy( () =>
	import(
		/* webpackChunkName: "short-address" */ './form/ShortAddress'
	).then( ( loaded ) => ( { default: loaded.ShortAddress } ) )
);

/**
 * The list's filter builder, for an add-on that filters records the way a
 * list does (a custom report's filter). In the list's own chunk.
 */
export const FilterBuilder = lazy( () =>
	import( /* webpackChunkName: "list" */ './list/FilterBuilder' ).then(
		( m ) => ( { default: m.FilterBuilder } )
	)
);
export type {
	EntityMeta,
	FieldMeta,
	FilterGroup,
	ListConfig,
} from './list/meta';

/**
 * Activity timeline for a record, client or project (its own chunk).
 */
export const CommentsPanel = lazy( () =>
	import( './composer/CommentsPanel' ).then( ( m ) => ( {
		default: m.CommentsPanel,
	} ) )
);
export const MessageBody = lazy( () =>
	import( './composer/MessageBody' ).then( ( m ) => ( {
		default: m.MessageBody,
	} ) )
);
export const AttachmentsPanel = lazy( () =>
	import( './record/AttachmentsPanel' ).then( ( m ) => ( {
		default: m.AttachmentsPanel,
	} ) )
);
export const RemindersCard = lazy( () =>
	import( './record/RemindersPanel' ).then( ( m ) => ( {
		default: m.RemindersCard,
	} ) )
);
export const AiForText = lazy( () =>
	import( /* webpackChunkName: "ai" */ './ai/AiMenu' ).then( ( m ) => ( {
		default: m.AiForText,
	} ) )
);
export const RailPanel = lazy( () =>
	import( './record/RecordScreen' ).then( ( m ) => ( {
		default: m.RailPanel,
	} ) )
);
export const ActivityFeed = lazy(
	() => import( /* webpackChunkName: "activity" */ './activity/ActivityFeed' )
);
export type { ActivityFeedProps } from './activity/ActivityFeed';

/*
 * A doc's block tree, for an add-on that reads or writes one. It is a
 * type and nothing else, so it costs no bytes — but it belongs on this
 * surface rather than reached for down a relative path into Free, which
 * breaks the moment Cliezoo Pro is unpacked on its own.
 */
export type { DocNode } from '../../modules/docs/bits';

/**
 * "Who can open this" for any record, loaded when it is first opened
 * (its own chunk).
 */
export const ShareDialog = lazy(
	() => import( /* webpackChunkName: "access" */ './access/ShareDialog' )
);

/**
 * The AI draft dialog: a draft written about a record, or from a text, for
 * the person to read, change, copy or put in (its own chunk, shared with
 * the AI menu).
 */
export const AiDraft = lazy(
	() => import( /* webpackChunkName: "ai" */ './ai/AiDraft' )
);
export type { AiJob } from './ai/AiDraft';
// A draft's plain text as the HTML a message or a description keeps.
export { textToHtml } from './ai/text';

/*
 * What AI can do for this person in a part of the workspace, for an add-on
 * that offers AI helpers of its own. Small, and loaded with the app.
 */
export { useAi, placeOf, tell } from './ai/useAi';
export type { AiState, AiTask, AiRun } from './ai/useAi';
