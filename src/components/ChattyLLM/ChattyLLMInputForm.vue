<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -->
<template>
	<div class="container" @keydown="onKeydownCancelGeneration">
		<NcAppNavigation>
			<template #search>
				<NcAppNavigationSearch v-model="searchQuery"
					:label="t('assistant', 'Search messages…')" />
			</template>
			<NcAppNavigationList>
				<NcAppNavigationNew v-if="!isAssignment && !deletionMode"
					:text="t('assistant', 'New conversation')"
					variant="secondary"
					@click="newSession">
					<template #icon>
						<PlusIcon :size="20" />
					</template>
				</NcAppNavigationNew>
				<NcButton v-if="!isAssignment && !deletionMode && (displayedSessions?.length ?? 0) > 0"
					class="deletion-mode-button"
					variant="secondary"
					@click="enterDeletionMode()">
					<template #icon>
						<DeleteSweepOutlineIcon :size="20" />
					</template>
					{{ t('assistant', 'Delete multiple conversations') }}
				</NcButton>
				<div v-if="deletionMode" class="deletion-mode-bar">
					<div class="deletion-mode-bar__first-line">
						<NcButton :disabled="loading.sessionsDelete"
							variant="secondary"
							@click="toggleSelectAll">
							{{ selectAllLabel }}
						</NcButton>
						<NcButton :disabled="loading.sessionsDelete"
							variant="secondary"
							@click="exitDeletionMode">
							{{ t('assistant', 'Cancel') }}
						</NcButton>
					</div>
					<NcButton v-if="selectedSessionIds.length > 0"
						:disabled="loading.sessionsDelete"
						variant="error"
						class="deletion-mode-bar__delete"
						@click="openDeletionDialog([...selectedSessionIds])">
						<template #icon>
							<TrashCanOutlineIcon v-if="!loading.sessionsDelete" :size="20" />
							<NcLoadingIcon v-else :size="20" />
						</template>
						{{ deleteSelectedLabel }}
					</NcButton>
				</div>
				<p v-if="searchQueryTooShort" class="search-status">
					{{ searchQueryTooShortHint }}
				</p>
				<p v-else-if="searchLoading && searchResults !== null" class="search-status">
					<NcLoadingIcon :size="16" />
					{{ t('assistant', 'Updating results…') }}
				</p>
				<div v-if="sessions == null" class="unloaded-sessions">
					<NcLoadingIcon :size="30" />
					{{ isAssignment ? t('assistant', 'Loading scheduled tasks…') : t('assistant', 'Loading conversations…') }}
				</div>
				<div v-else-if="isSearching && searchResults === null" class="unloaded-sessions">
					<NcLoadingIcon :size="30" />
					{{ t('assistant', 'Searching messages…') }}
				</div>
				<div v-else-if="isSearching && displayedSessions.length === 0" class="unloaded-sessions">
					{{ isAssignment ? t('assistant', 'No scheduled tasks with matching messages') : t('assistant', 'No conversations with matching messages') }}
				</div>
				<div v-else-if="sessions.length === 0" class="unloaded-sessions">
					{{ isAssignment ? t('assistant', 'No scheduled tasks yet') : t('assistant', 'No conversations yet') }}
				</div>
				<NcAppNavigationItem
					v-for="session in displayedSessions"
					v-else
					:key="'conversation' + session.id"
					:active="deletionMode ? selectedSessionIds.includes(session.id) : session.id === active?.id"
					:name="getSessionTitle(session)"
					:title="getSessionTitle(session)"
					:aria-description="getSessionTitle(session)"
					:editable="false"
					:inline-actions="1"
					@click="deletionMode ? toggleSessionSelection(session.id) : onSessionSelect(session)">
					<template v-if="isSearching" #counter>
						<NcCounterBubble :count="searchMatchCounts[session.id]"
							:title="n('assistant', '%n matching message', '%n matching messages', searchMatchCounts[session.id])" />
					</template>
					<template #actions>
						<NcActionButton @click="openDeletionDialog([session.id])">
							<template #icon>
								<TrashCanOutlineIcon v-if="!loading.sessionsDelete" :size="20" />
								<NcLoadingIcon v-else :size="20" />
							</template>
							{{ t('assistant', 'Delete') }}
						</NcActionButton>
					</template>
				</NcAppNavigationItem>
			</NcAppNavigationList>
			<template v-if="agencyAvailable && !isAssignment" #footer>
				<div class="agent-folders">
					<NcButton variant="tertiary"
						alignment="start"
						wide
						@click="openAgentFolder('skills')">
						<template #icon>
							<LightbulbOutlineIcon :size="20" />
						</template>
						{{ t('assistant', 'Skills') }}
					</NcButton>
					<NcButton variant="tertiary"
						alignment="start"
						wide
						@click="openAgentFolder('memories')">
						<template #icon>
							<MemoryIcon :size="20" />
						</template>
						{{ t('assistant', 'Memories') }}
					</NcButton>
				</div>
			</template>
		</NcAppNavigation>
		<NcAppContent class="session-area">
			<div class="session-area__top-bar">
				<div class="session-area__top-bar__main">
					<div class="session-area__top-bar__title">
						<EditableTextField v-if="active != null"
							v-model:editing="editingTitle"
							:initial-text="getSessionTitle(active)"
							:placeholder="t('assistant', 'Conversation title')"
							:loading="loading.updateTitle"
							:max-length="100"
							@submit-text="onEditSessionTitle" />
					</div>
					<div v-if="isAssignmentDetailsLoaded" class="session-area__top-bar__details">
						<div class="session-area__top-bar__detail">
							{{ t('assistant', 'Prompt: {prompt}', { prompt: assignmentDetails.prompt }) }}
						</div>
						<div class="session-area__top-bar__detail">
							{{ t('assistant', 'Recurrence: {recurrence}', { recurrence: rrule }) }}
						</div>
					</div>
				</div>
				<div v-if="active != null" class="session-area__top-bar__actions">
					<NcActions v-model:open="titleActionsOpen">
						<NcActionButton v-if="!isAssignment"
							v-model="active.is_remembered"
							type="checkbox"
							@update:modelValue="updateSession">
							<template #icon>
								<MemoryIcon :size="20" />
							</template>
							{{ t('assistant', 'Remember in other conversations') }}
						</NcActionButton>
						<NcActionButton v-if="isAssignmentDetailsLoaded"
							:model-value="assignmentDetails.notify"
							type="checkbox"
							:disabled="loading.assignmentNotify"
							@update:modelValue="onAssignmentNotifyChange">
							<template #icon>
								<BellOutlineIcon :size="20" />
							</template>
							{{ t('assistant', 'Notify on success') }}
						</NcActionButton>
						<NcActionButton :disabled="loading.titleGeneration || editingTitle" @click="onEditSessionTitleClick">
							<template #icon>
								<PencilOutlineIcon :size="20" />
							</template>
							{{ t('assistant', 'Edit title') }}
						</NcActionButton>
						<NcActionButton :disabled="loading.titleGeneration || editingTitle" @click="onRegenerateSessionTitle">
							<template #icon>
								<AutoFixIcon v-if="!loading.titleGeneration" :size="20" />
								<NcLoadingIcon v-else :size="20" />
							</template>
							{{ t('assistant', 'Regenerate title') }}
						</NcActionButton>
						<NcActionButton :disabled="loading.sessionExport" @click="onExportSession">
							<template #icon>
								<FileExportOutlineIcon v-if="!loading.sessionExport" :size="20" />
								<NcLoadingIcon v-else :size="20" />
							</template>
							{{ t('assistant', 'Export chat session') }}
						</NcActionButton>
						<NcActionButton :disabled="loading.sessionDownload" @click="onDownloadSession">
							<template #icon>
								<DownloadOutlineIcon v-if="!loading.sessionDownload" :size="20" />
								<NcLoadingIcon v-else :size="20" />
							</template>
							{{ t('assistant', 'Download as Markdown') }}
						</NcActionButton>
						<NcActionButton v-if="clipboardAvailable" @click="onCopySessionMarkdown">
							<template #icon>
								<ContentCopyIcon :size="20" />
							</template>
							{{ t('assistant', 'Copy as Markdown') }}
						</NcActionButton>
						<NcActionButton v-if="talkAvailable" @click="sendToTalkSessionId = active.id">
							<template #icon>
								<ForumOutlineIcon :size="20" />
							</template>
							{{ t('assistant', 'Send to Talk…') }}
						</NcActionButton>
					</NcActions>
				</div>
			</div>
			<div ref="chatArea"
				class="session-area__chat-area"
				@wheel="onUserScroll"
				@keydown="onUserScroll"
				@touchstart="onUserScroll">
				<NoSession v-if="loading.newSession"
					:name="t('assistant', 'Creating a new conversation')"
					description="">
					<template #icon>
						<NcLoadingIcon />
					</template>
				</NoSession>
				<NoSession v-else-if="isAssignment && active != null && (!loading.initialMessages && (messages?.length ?? 0) === 0)"
					:name="t('assistant', 'No results yet')"
					:description="t('assistant', 'This task has not run yet. Results will appear here after the next scheduled run.')">
					<template #icon>
						<TimerOutlineIcon />
					</template>
				</NoSession>
				<NoSession v-else-if="isAssignment && active === null && (sessions?.length ?? 0) > 0"
					:name="t('assistant', 'Select a scheduled task')"
					:description="t('assistant', 'Pick a scheduled task from the list to see its results, or ask chat to create a new one for you.')">
					<template #icon>
						<TimerOutlineIcon />
					</template>
					<template #action>
						<NcButton @click="openChatToCreateAssignment">
							{{ t('assistant', 'Create in chat') }}
						</NcButton>
					</template>
				</NoSession>
				<NoSession v-else-if="isAssignment && active == null"
					:name="t('assistant', 'No scheduled tasks yet')"
					:description="t('assistant', 'Scheduled tasks run automatically on a recurring schedule. Ask chat to create one for you.')">
					<template #icon>
						<TimerOutlineIcon />
					</template>
					<template #action>
						<NcButton variant="primary" @click="openChatToCreateAssignment">
							{{ t('assistant', 'Create in chat') }}
						</NcButton>
					</template>
				</NoSession>
				<WelcomeScreen v-else-if="!isAssignment && (active == null || (!loading.initialMessages && (messages?.length ?? 0) === 0))"
					:agency-available="agencyAvailable"
					@select="onSuggestionSelect" />
				<div v-else
					class="session-area__chat-area__active-session"
					:style="{ height: (loading.initialMessages || loading.newSession) ? '100%' : 'auto' }">
					<div v-if="messages != null && messages.length > 0 && !allMessagesLoaded" class="session-area__chat-area__active-session__utility-button">
						<NcButton
							:aria-label="t('assistant', 'Load older messages')"
							:disabled="loading.initialMessages || loading.olderMessages"
							variant="secondary"
							@click="onLoadOlderMessages">
							<template v-if="loading.olderMessages">
								<NcLoadingIcon />
							</template>
							<template v-else>
								{{ t('assistant', 'Load older messages') }}
							</template>
						</NcButton>
					</div>
					<ConversationBox :messages="messages"
						:streaming-message="streamingMessage"
						:loading="loading"
						:slow-pickup="slowPickup"
						:generation-task-id="generationTaskId"
						:can-regenerate="!isAssignment"
						:show-chat-about="isAssignment"
						:chat-about-message-id="chatAboutMessageId"
						@chat-about="onChatAboutRun"
						@regenerate="runRegenerationTask"
						@delete="deleteMessage" />
					<div v-if="messages != null && messages.length > 0 && !loading.llmGeneration && !loading.newHumanMessage && messages[messages.length - 1]?.role === 'human' && !active?.sessionAgencyPendingActions" class="session-area__chat-area__active-session__utility-button">
						<NcButton
							:aria-label="t('assistant', 'Retry response generation')"
							:disabled="loading.initialMessages || loading.llmGeneration"
							variant="secondary"
							@click="runGenerationTask(active.id)">
							{{ t('assistant', 'Retry response generation') }}
						</NcButton>
					</div>
				</div>
			</div>
			<AgencyConfirmation v-if="active?.sessionAgencyPendingActions && active?.agencyAnswered === false"
				:actions="active?.sessionAgencyPendingActions"
				:is-assignment="isAssignment"
				class="session-area__agency-confirmation"
				@confirm="onAgencyAnswer(true)"
				@reject="onAgencyAnswer(false)" />
			<p class="session-area__disclaimer">
				{{ t('assistant', 'Output shown here is generated by AI. Make sure to always double-check.') }}
			</p>
			<p v-if="chatContent?.length > 64_000"
				class="session-area__disclaimer">
				{{ t('assistant', 'Messages should not be longer than {maxLength} characters (currently {length}).', { maxLength: 64_000, length: chatContent.length }) }}
			</p>
			<InputArea v-if="!isAssignment"
				ref="inputComponent"
				v-model:chat-content="chatContent"
				class="session-area__input-area"
				:loading="loading"
				:is-notify-enabled="isNotifyEnabled"
				@submit="handleSubmit"
				@submit-audio="handleSubmitAudio"
				@background-notify="onBackgroundNotify"
				@cancel-generation="cancelGeneration" />
		</NcAppContent>
		<NcDialog :key="deletionDialogKey"
			v-model:open="deletionDialogOpen"
			:name="t('assistant', 'Conversation deletion')"
			:message="deletionConfirmationMessage"
			:container="null"
			@closing="sessionIdsToDelete = null">
			<template #actions>
				<NcButton
					variant="secondary"
					@click="sessionIdsToDelete = null">
					{{ t('assistant', 'Cancel') }}
				</NcButton>
				<NcButton
					variant="error"
					@click="deleteSessions(sessionIdsToDelete)">
					{{ t('assistant', 'Delete') }}
				</NcButton>
			</template>
		</NcDialog>
		<SendToTalkDialog v-if="sendToTalkSessionId !== null"
			:session-id="sendToTalkSessionId"
			@close="sendToTalkSessionId = null" />
	</div>
</template>

<script>
import { markRaw } from 'vue'
import AutoFixIcon from 'vue-material-design-icons/AutoFix.vue'
import BellOutlineIcon from 'vue-material-design-icons/BellOutline.vue'
import PencilOutlineIcon from 'vue-material-design-icons/PencilOutline.vue'
import PlusIcon from 'vue-material-design-icons/Plus.vue'
import TrashCanOutlineIcon from 'vue-material-design-icons/TrashCanOutline.vue'
import DeleteSweepOutlineIcon from 'vue-material-design-icons/DeleteSweepOutline.vue'
import FileExportOutlineIcon from 'vue-material-design-icons/FileExportOutline.vue'
import DownloadOutlineIcon from 'vue-material-design-icons/DownloadOutline.vue'
import ContentCopyIcon from 'vue-material-design-icons/ContentCopy.vue'
import ForumOutlineIcon from 'vue-material-design-icons/ForumOutline.vue'
import MemoryIcon from 'vue-material-design-icons/Memory.vue'
import LightbulbOutlineIcon from 'vue-material-design-icons/LightbulbOutline.vue'
import TimerOutlineIcon from 'vue-material-design-icons/TimerOutline.vue'

import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcAppNavigation from '@nextcloud/vue/components/NcAppNavigation'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcAppNavigationList from '@nextcloud/vue/components/NcAppNavigationList'
import NcAppNavigationNew from '@nextcloud/vue/components/NcAppNavigationNew'
import NcAppNavigationSearch from '@nextcloud/vue/components/NcAppNavigationSearch'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCounterBubble from '@nextcloud/vue/components/NcCounterBubble'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcDialog from '@nextcloud/vue/components/NcDialog'

import ConversationBox from './ConversationBox.vue'
import EditableTextField from './EditableTextField.vue'
import InputArea from './InputArea.vue'
import NoSession from './NoSession.vue'
import WelcomeScreen from './WelcomeScreen.vue'
import AgencyConfirmation from './AgencyConfirmation.vue'
import SendToTalkDialog from './SendToTalkDialog.vue'

import axios, { isCancel } from '@nextcloud/axios'
import { getFilePickerBuilder, showError, showSuccess } from '@nextcloud/dialogs'
import { generateUrl, generateOcsUrl } from '@nextcloud/router'
import { loadState } from '@nextcloud/initial-state'
import { listen } from '@nextcloud/notify_push'
import moment from 'moment'
import { SHAPE_TYPE_NAMES, TASK_STATUS_INT } from '../../constants.js'
import ICAL from 'ical.js'
import formatRecurrenceRule from './recurrenceRule.js'
import { getLanguage } from '@nextcloud/l10n'
import {
	cancelMessagePersistence,
	cancelTask,
	cancelTaskPositionPolling,
	getNotifyReady,
	pollTaskPosition,
	setNotifyReady,
	TaskPollCancelledError,
} from '../../assistant.js'

import navAutoCollapse from '../../mixins/navAutoCollapse.js'
import { getTalkAttachmentFolder, isTemporaryRequestError, requestBrowserNotificationPermission } from '../../utils.js'

// future: type (text, image, file, etc), attachments, etc support

const getChatURL = (endpoint) => generateOcsUrl('/apps/assistant/chat' + endpoint)
// how long the generation poll goes on while its requests keep failing temporarily
const GENERATION_POLL_FAILURE_LIMIT = 5 * 60 * 1000
const GENERATION_POLL_REQUEST_TIMEOUT = 30 * 1000
// user config keys storing the last opened session, per mode
const lastSessionConfigKey = (isAssignment) => isAssignment ? 'last_assignment_session_id' : 'last_chat_session_id'
const SEARCH_DEBOUNCE_DELAY = 300
// same as ChatService::MIN_SEARCH_QUERY_LENGTH
const SEARCH_MIN_QUERY_LENGTH = 3
// see ::highlight() at the bottom of this file
const SEARCH_HIGHLIGHT_NAME = 'assistant-chat-search'
const Roles = {
	HUMAN: 'human',
	ASSISTANT: 'assistant',
}

export default {
	name: 'ChattyLLMInputForm',

	components: {
		BellOutlineIcon,
		AgencyConfirmation,
		AutoFixIcon,
		TrashCanOutlineIcon,
		DeleteSweepOutlineIcon,
		FileExportOutlineIcon,
		DownloadOutlineIcon,
		ContentCopyIcon,
		ForumOutlineIcon,
		PencilOutlineIcon,
		PlusIcon,
		MemoryIcon,
		LightbulbOutlineIcon,
		TimerOutlineIcon,

		NcActionButton,
		NcActions,
		NcAppContent,
		NcAppNavigation,
		NcAppNavigationItem,
		NcAppNavigationList,
		NcAppNavigationNew,
		NcAppNavigationSearch,
		NcButton,
		NcCounterBubble,
		NcLoadingIcon,
		NcDialog,

		ConversationBox,
		EditableTextField,
		InputArea,
		NoSession,
		SendToTalkDialog,
		WelcomeScreen,
	},

	mixins: [navAutoCollapse],

	props: {
		isAssignment: {
			type: Boolean,
			required: true,
		},
	},

	emits: [
		'open-chat',
	],

	data: () => {
		return {
			// { id: number, title: string, user_id: string, timestamp: number }
			active: null,
			// ID of the last opened session as stored in the user config
			lastSessionId: null,
			// config key -> latest session ID to store, while a write for that key is running
			lastSessionIdWrites: new Map(),
			// bumped on each sessions fetch, to discard responses of superseded fetches
			fetchSessionsRequestId: 0,
			sessionIdsToDelete: null,
			deletionDialogKey: 0,
			deletionMode: false,
			selectedSessionIds: [],
			chatContent: '',
			// session to open once the chat replaces the scheduled tasks view
			pendingChatSessionId: null,
			chatAboutMessageId: null,
			sessions: null,
			searchQuery: '',
			// [{ session_id: number, count: number }] for the sessions with messages matching searchedQuery, null before the first results
			searchResults: null,
			// the previous results stay displayed while a refined search is loading
			searchLoading: false,
			// the query of the last search request, the input can change while it is loading
			searchedQuery: '',
			searchDebounceTimeout: null,
			searchAxiosController: null,
			assignmentDetails: null,
			pollCheckSessionTimeout: null,
			pollPositionTaskId: null,
			pollPositionSessionId: null,
			generationTaskId: null,
			pendingCancelGeneration: false,
			pendingCancelSeq: null,
			generationRequestSeq: 0,
			sessionActivationSeq: 0,
			// human messages pushed locally whose PUT is still in flight: a
			// reconciliation keeps them and the PUT result targets them
			pendingOptimisticMessages: new Set(),
			// notify-when-ready toggle state of the tracked generation task
			isNotifyEnabled: false,
			// one toggle request at a time: overlapping requests could complete out
			// of order server side and desync the toggle state
			notifyTogglePending: false,
			// bumped when the notify state is synced or toggled, to discard stale sync responses
			notifyStateSyncId: 0,
			// [{ id: number, session_id: number, role: string, content: string, timestamp: number, sources:string }]
			messages: [], // null when failed to fetch
			// ids of messages deleted locally, so a stale fetched snapshot cannot restore them
			deletedMessageIds: markRaw(new Set()),
			streamingMessage: null,
			// only used while streaming to prevent auto scrolling after some user scrolling happened
			userScrolled: false,
			isUnmounted: false,
			isListeningTo: {},
			messagesAxiosController: null, // for request cancellation
			allMessagesLoaded: false,
			loading: {
				initialMessages: false,
				olderMessages: false,
				llmGeneration: false,
				llmRunning: false,
				titleGeneration: false,
				updateTitle: false,
				newHumanMessage: false,
				newSession: false,
				messageDelete: false,
				sessionsDelete: false,
				assignmentNotify: false,
				sessionExport: false,
				sessionDownload: false,
				taskPosition: null,
			},
			msgCursor: 0,
			msgLimit: 20,
			titleActionsOpen: false,
			editingTitle: false,
			talkAvailable: getTalkAttachmentFolder() !== null,
			// The clipboard API is only available in a secure context
			clipboardAvailable: !!navigator.clipboard,
			sendToTalkSessionId: null,
			pollMessageGenerationTimerId: null,
			pollMessageGenerationCancel: null,
			// title generation polls by task ID, shared between their trackers
			titlePolls: markRaw(new Map()),
			// number of title generations in flight by session ID
			titleGenerationCounts: markRaw(new Map()),
			// sessions whose title generation waits for the response generation to be scheduled
			// kept when the scheduling fails, so that retrying the response generation also generates the title
			pendingTitleSessionIds: markRaw(new Set()),
			autoplayAudioChat: loadState('assistant', 'autoplay_audio_chat', true),
			autoTitleEnabled: loadState('assistant', 'chat_auto_title_enabled', true),
			slowPickup: false,
			agencyAvailable: loadState('assistant', 'agency_available', false),
		}
	},

	computed: {
		deletionDialogOpen: {
			get() {
				return this.sessionIdsToDelete !== null
			},
			set(value) {
				if (!value) {
					this.sessionIdsToDelete = null
				}
			},
		},
		deletionConfirmationMessage() {
			if (this.sessions === null || this.sessionIdsToDelete === null || this.sessionIdsToDelete.length === 0) {
				return ''
			}
			if (this.sessionIdsToDelete.length === 1) {
				const session = this.sessions.find(s => s.id === this.sessionIdsToDelete[0])
				if (session) {
					const sessionTitle = this.getSessionTitle(session)?.trim()
					if (this.isAssignment) {
						return t('assistant', 'Are you sure you want to delete the scheduled task "{sessionTitle}"? It will stop running and the results of its runs will be deleted.', { sessionTitle })
					}
					return t('assistant', 'Are you sure you want to delete "{sessionTitle}"?', { sessionTitle })
				}
			}
			return n('assistant', 'Are you sure you want to delete %n conversation?', 'Are you sure you want to delete %n conversations?', this.sessionIdsToDelete.length)
		},
		trimmedSearchQuery() {
			return this.searchQuery.trim()
		},
		isSearching() {
			// counted in code points like mb_strlen() on the server
			return [...this.trimmedSearchQuery].length >= SEARCH_MIN_QUERY_LENGTH
		},
		searchQueryTooShort() {
			return this.trimmedSearchQuery !== '' && !this.isSearching
		},
		searchQueryTooShortHint() {
			return n('assistant', 'Type at least %n character to search', 'Type at least %n characters to search', SEARCH_MIN_QUERY_LENGTH)
		},
		// session id => number of matching messages
		searchMatchCounts() {
			const counts = {}
			for (const match of this.searchResults ?? []) {
				counts[match.session_id] = match.count
			}
			return counts
		},
		// session id => id of the newest matching message
		searchLastMatchIds() {
			const ids = {}
			for (const match of this.searchResults ?? []) {
				ids[match.session_id] = match.last_match_id
			}
			return ids
		},
		displayedSessions() {
			if (this.sessions === null || !this.isSearching) {
				return this.sessions
			}
			return this.sessions.filter(session => this.searchMatchCounts[session.id] !== undefined)
		},
		highlightText() {
			return this.isSearching && this.searchResults !== null ? this.searchedQuery : ''
		},
		deleteSelectedLabel() {
			return n('assistant', 'Delete %n conversation', 'Delete %n conversations', this.selectedSessionIds.length)
		},
		selectAllLabel() {
			return this.allSessionsSelected ? t('assistant', 'Deselect all') : t('assistant', 'Select all')
		},
		allSessionsSelected() {
			return this.displayedSessions !== null
				&& this.displayedSessions.length > 0
				&& this.displayedSessions.every(session => this.selectedSessionIds.includes(session.id))
		},
		isAssignmentDetailsLoaded() {
			return this.isAssignment && !!this.assignmentDetails?.id && this.active?.assignment_id === this.assignmentDetails.id
		},

		rrule() {
			const raw = this.assignmentDetails?.recurrence ?? ''
			if (raw === '') {
				return ''
			}
			try {
				const iCalRecur = ICAL.Recur.fromString(raw)
				const obj = {
					frequency: iCalRecur.freq,
					interval: iCalRecur.interval || 1,
					count: iCalRecur.count ?? null,
					until: iCalRecur.until ? new Date(iCalRecur.until) : null,
					byDay: iCalRecur.parts.BYDAY ?? [],
					byMonth: iCalRecur.parts.BYMONTH ?? [],
					byMonthDay: iCalRecur.parts.BYMONTHDAY ?? [],
					bySetPosition: iCalRecur.parts.BYSETPOS?.[0] ?? null,
				}
				console.debug('rrule:', obj)
				const locale = getLanguage()
				return formatRecurrenceRule(obj, locale)
			} catch (error) {
				return raw
			}
		},
	},

	watch: {
		async active() {
			// an in-flight refresh started before this activation must not write
			// when the same session becomes active again (A -> B -> A)
			++this.sessionActivationSeq
			this.pollMessageGenerationCancel?.()
			cancelTaskPositionPolling()
			this.pollPositionTaskId = null
			this.pollPositionSessionId = null
			this.generationTaskId = null
			this.pendingCancelGeneration = false
			this.pendingCancelSeq = null
			this.isNotifyEnabled = false
			this.allMessagesLoaded = false
			this.loading.llmGeneration = false
			this.loading.llmRunning = false
			this.loading.taskPosition = null
			this.syncTitleGenerationLoading()
			this.streamingMessage = null
			this.chatContent = ''
			this.msgCursor = 0
			this.messages = []
			this.editingTitle = false
			if (this.$refs.inputComponent) {
				this.$refs.inputComponent.focus()
			}

			if (this.active !== null) {
				this.saveLastSessionId(this.active.id)
			}

			if (this.active === null || this.loading.newSession) {
				this.allMessagesLoaded = true
				this.loading.newSession = false
				return
			}

			const session = this.active
			await this.fetchMessages()
			// another session was opened, or this one was closed, while the messages were loading
			if (this.active !== session) {
				return
			}
			const lastMatchId = this.isSearching ? this.searchLastMatchIds[this.active.id] : undefined
			if (lastMatchId === undefined) {
				this.scrollToLastMessage()
			} else {
				await this.scrollToMessage(lastMatchId)
			}

			// start polling in case a message is currently being generated
			this.checkSession(this.active.id, this.isAssignment)
		},
		searchQuery() {
			this.scheduleSearch()
		},
		highlightText() {
			this.updateSearchHighlight()
		},
		async isAssignment() {
			this.searchQuery = ''
			this.active = null
			clearTimeout(this.pollCheckSessionTimeout)
			const sessionId = this.isAssignment ? null : this.pendingChatSessionId
			this.pendingChatSessionId = null
			await this.fetchSessionsAndRestoreLast(sessionId)
		},
		deletionMode(enabled) {
			if (enabled) {
				window.addEventListener('keydown', this.onKeydownEscape, true)
			} else {
				window.removeEventListener('keydown', this.onKeydownEscape, true)
			}
		},
	},

	created() {
		// not reactive, see updateSearchHighlight
		this.highlightObserver = null
	},

	beforeUnmount() {
		// @nextcloud/notify_push provides no way to unregister a listener: the
		// push handlers below become no-ops instead of touching a dead component
		this.isUnmounted = true
		++this.sessionActivationSeq
		this.streamingMessage = null
		this.pollMessageGenerationCancel?.()
		cancelTaskPositionPolling()
		window.removeEventListener('keydown', this.onKeydownEscape, true)
		if (this.pollMessageGenerationTimerId) {
			clearInterval(this.pollMessageGenerationTimerId)
		}
		this.cancelTitlePolls()
		if (this.pollCheckSessionTimeout) {
			clearTimeout(this.pollCheckSessionTimeout)
		}
		clearTimeout(this.searchDebounceTimeout)
		this.searchAxiosController?.abort()
		this.highlightObserver?.disconnect()
		if (typeof CSS !== 'undefined' && CSS.highlights) {
			CSS.highlights.delete(SEARCH_HIGHLIGHT_NAME)
		}
	},

	async mounted() {
		const urlSessionId = parseInt(new URLSearchParams(window.location.search).get('sessionId'), 10)
		await this.fetchSessionsAndRestoreLast(Number.isFinite(urlSessionId) ? urlSessionId : null)
	},

	methods: {
		onSuggestionSelect(message) {
			this.chatContent = message
			this.$nextTick(() => {
				this.$refs.inputComponent?.focus()
			})
		},

		async openAgentFolder(folder) {
			// open the window synchronously so popup blockers don't interfere
			const win = window.open('', '_blank')
			try {
				const response = await axios.get(getChatURL('/agent_folders'))
				const url = generateUrl('/f/{fileId}', { fileId: response.data[folder] })
				if (win) {
					win.location.href = url
				} else {
					window.location.href = url
				}
			} catch (error) {
				win?.close()
				console.error('openAgentFolder error:', error)
				showError(error?.response?.data?.error ?? t('assistant', 'Error opening the folder'))
			}
		},
		onUserScroll() {
			this.userScrolled = true
		},
		async checkSession(sessionId, isAssignment) {
			// a session activation in between (A -> B -> A) makes this run stale:
			// it must not touch the state of the newer activation
			const activationSeq = this.sessionActivationSeq
			// a generation scheduled while this check is in flight owns the
			// loading flags: the sequence tells it apart from an idle session
			const generationSeq = this.generationRequestSeq
			let checkTaskId = null
			try {
				if (this.active?.id === null || this.active?.id !== sessionId) {
					return
				}
				if (this.pollCheckSessionTimeout) {
					clearTimeout(this.pollCheckSessionTimeout)
				}
				const session = this.active
				const agencyAnswerSeq = session.agencyAnswerSeq
				const checkSessionResponse = await axios.get(getChatURL('/check_session'), { params: { sessionId } })
				const checkSessionResponseData = checkSessionResponse.data
				if (this.active?.id !== sessionId || this.sessionActivationSeq !== activationSeq) {
					return
				}
				if (checkSessionResponseData?.sessionTitle && checkSessionResponseData?.sessionTitle !== this.active.title) {
					this.active.title = checkSessionResponseData?.sessionTitle
					console.debug('update session title with check result')
				}
				console.debug('check session response:', checkSessionResponseData)
				this.active.is_remembered = checkSessionResponseData?.is_remembered
				// update the pending actions when switching conversations
				// until an answer to a card is handled, the stored actions are the ones it answered,
				// also in a response to a check that started before the answer
				if (!session.agencyAnswerInFlight && session.agencyAnswerSeq === agencyAnswerSeq) {
					session.sessionAgencyPendingActions = checkSessionResponseData?.sessionAgencyPendingActions
					// while an answer is generated, the card waits for it
					session.agencyAnswered = checkSessionResponseData.messageTaskId !== null
				}
				if (checkSessionResponseData.messageTaskId !== null) {
					try {
						this.loading.llmGeneration = true
						this.loading.llmRunning = false
						checkTaskId = checkSessionResponseData.messageTaskId
						if (!this.trackGenerationTask(checkTaskId, sessionId, this.generationRequestSeq)) {
							// the session changed since the check started: the
							// active session's generation owns the polling state
							return
						}
						this.startTaskPositionPolling(checkSessionResponseData.messageTaskId, sessionId)
						// resume case: sync the toggle with a notification that was enabled before reloading, don't block the polling
						const notifyStateSyncId = ++this.notifyStateSyncId
						getNotifyReady(checkSessionResponseData.messageTaskId).then(response => {
							if (this.generationTaskId === checkSessionResponseData.messageTaskId
								&& this.notifyStateSyncId === notifyStateSyncId) {
								this.isNotifyEnabled = !!response.data?.ocs?.data?.id
							}
						}).catch(error => {
							console.error('Failed to get the notification state of the generation task', error)
						})
						this.userScrolled = false
						const message = await this.pollGenerationTask(checkSessionResponseData.messageTaskId, sessionId)
						console.debug('checkTaskPolling result:', message)
						await this.refreshLatestMessages(sessionId, message)
						// the refresh awaited: the streaming state may now belong to another activation
						if (this.active?.id !== sessionId || this.sessionActivationSeq !== activationSeq) {
							return
						}
						if (this.streamingMessage === null) {
							this.scrollToLastMessage()
						} else {
							this.focusOnInputField()
						}
					} catch (error) {
						// a run that did not answer still waits for its actions to be confirmed
						this.offerAgencyActionsAgain(sessionId)
						if (error instanceof TaskPollCancelledError) {
							// the task may have succeeded just before the stop: reconcile the list
							await this.refreshLatestMessages(sessionId)
							return
						}
						console.error('checkGenerationTask error:', error)
						showError(error?.response?.data?.userFacingErrorMessage ?? t('assistant', 'Error generating a response'))
					}
					if (this.sessionActivationSeq === activationSeq) {
						this.streamingMessage = null
						this.userScrolled = false
					}
				}
				if (checkSessionResponseData.messageTaskId === null
					&& this.messages?.some((message) => !!message.replacement_task_id)) {
					// the regeneration of a marked message can have finished between
					// the page load and this check: refresh to merge the stored
					// reply and drop the stale original
					await this.refreshLatestMessages(sessionId)
				}
				if (checkSessionResponseData.titleTaskId !== null) {
					// not awaited: the title task must not delay the next session check
					// silent: the title generation is automatic, its failure is not fatal
					this.trackTitleTask(checkSessionResponseData.titleTaskId, sessionId, { silent: true })
				}
			} catch (error) {
				console.error('check session error:', error)
				showError(t('assistant', 'Error checking if the session is thinking'))
			} finally {
				// only this run's own position poll is cancelled, not the one a
				// newer activation may have started for the same session
				if (this.sessionActivationSeq === activationSeq
					&& this.pollPositionSessionId === sessionId
					&& this.pollPositionTaskId === checkTaskId) {
					cancelTaskPositionPolling()
					this.pollPositionTaskId = null
					this.pollPositionSessionId = null
				}
				// reset only what this run owns: a generation scheduled while the
				// check was running keeps its tracking and its loading flags
				if (this.sessionActivationSeq === activationSeq) {
					const ownsGeneration = this.generationTaskId === checkTaskId
					if (ownsGeneration || (this.generationTaskId === null && this.generationRequestSeq === generationSeq)) {
						if (ownsGeneration) {
							this.generationTaskId = null
						}
						this.isNotifyEnabled = false
						this.loading.llmGeneration = false
						this.loading.llmRunning = false
						this.loading.taskPosition = null
						this.streamingMessage = null
						this.userScrolled = false
					}
				}
				// a stale check must not replace the timer of the active session
				if (isAssignment && this.active?.id === sessionId && this.sessionActivationSeq === activationSeq) {
					this.pollCheckSessionTimeout = setTimeout(() => { this.checkSession(sessionId, isAssignment) }, 5000)
				}
			}
		},
		focusOnInputField() {
			this.$nextTick(() => {
				this.$refs.inputComponent.focus()
				if (!this.isAssignment) {
					this.$refs.inputComponent.focus()
				}
			})
		},
		scrollToLastMessage() {
			console.debug('scrollToBottom: active:', this.active)
			if (this.active === null) {
				return
			}
			if (this.messages === null) {
				return
			}

			this.$nextTick(() => {
				const lastIdx = this.messages.length - 1
				document.querySelector('#message' + lastIdx)?.scrollIntoView()
				document.querySelector('#message-streaming')?.scrollIntoView()
				document.querySelector('#message-placeholder')?.scrollIntoView()
			})
			this.focusOnInputField()
		},
		/**
		 * Load older messages until the given one is loaded, then scroll to it.
		 * Scrolls to the last message if it cannot be loaded.
		 *
		 * @param {number} messageId The message to show
		 */
		async scrollToMessage(messageId) {
			const sessionId = this.active.id
			const isLoaded = () => this.messages?.some(message => message.id === messageId)
			while (!isLoaded() && !this.allMessagesLoaded && this.active?.id === sessionId) {
				this.msgCursor += this.msgLimit
				if (!await this.fetchMessages(true)) {
					break
				}
			}
			if (this.active?.id !== sessionId) {
				return
			}
			if (!isLoaded()) {
				this.scrollToLastMessage()
				return
			}
			this.$nextTick(() => {
				const index = this.messages.findIndex(message => message.id === messageId)
				document.querySelector('#message' + index)?.scrollIntoView({ block: 'center' })
			})
			this.focusOnInputField()
		},
		scrollToBottomWhileStreaming() {
			if (this.active === null) {
				return
			}
			if (this.messages === null) {
				return
			}
			if (this.userScrolled) {
				return
			}

			this.$nextTick(() => {
				const chatAreaElem = this.$refs.chatArea
				if (chatAreaElem) {
					chatAreaElem.scrollTop = chatAreaElem.scrollHeight
				}
			})
		},

		onSessionSelect(session) {
			this.assignmentDetails = null
			this.active = session
			if (this.isAssignment) {
				this.fetchAssignmentDetails(session.assignment_id)
			}
		},

		fetchAssignmentDetails(sessionId) {
			const url = generateOcsUrl(`/apps/assistant/assignments/${sessionId}`)
			axios.get(url).then(response => {
				const assignmentDetails = response.data
				console.debug('Assignment details:', assignmentDetails)
				this.assignmentDetails = assignmentDetails.ocs.data.assignment
			}).catch(error => {
				console.error('Error fetching assignment details:', error)
			})
		},

		onEditSessionTitleClick() {
			this.editingTitle = true
			this.titleActionsOpen = false
		},

		async onEditSessionTitle(newTitle) {
			this.loading.updateTitle = true
			const sessionId = this.active.id
			const session = this.sessions.find((session) => session.id === sessionId)

			try {
				await axios.patch(getChatURL('/update_session'), {
					sessionId,
					title: newTitle,
				})
				// the backend cancelled the title generation tasks of the session, a late result must not replace the new title
				this.cancelTitlePolls(sessionId)
				this.pendingTitleSessionIds.delete(sessionId)
				this.editingTitle = false
				session.title = newTitle
			} catch (error) {
				console.error('updateTitle error:', error)
				showError(error?.response?.data?.error ?? t('assistant', 'Error updating title of conversation'))
			} finally {
				this.loading.updateTitle = false
			}
		},

		/**
		 * @param {{ id: number, title: string, user_id: string, timestamp: number }} session Chat session
		 */
		getSessionTitle(session) {
			if (session === null || session === undefined) {
				return ''
			}

			if (session.title?.trim()) {
				return session.title.length > 100 ? session.title.trim().slice(0, 100) + '...' : session.title.trim()
			}

			return session.timestamp ? (' ' + moment(session.timestamp * 1000).format('LLL')) : t('assistant', 'Untitled conversation')
		},

		async handleSubmit(attachedFileIds) {
			if (this.chatContent.trim() === '') {
				console.debug('empty message')
				return
			}
			const attachments = attachedFileIds.map(fileId => ({ type: SHAPE_TYPE_NAMES.File, file_id: fileId }))

			const role = Roles.HUMAN
			const content = this.chatContent.trim()
			const timestamp = +new Date() / 1000 | 0
			console.debug('[Assistant] submit text', content)
			if (attachedFileIds.length > 0) {
				console.debug('[Assistant] submit attachments', attachments)
			}

			if (this.active === null) {
				await this.newSession()
			}

			// sending a message if there are pending actions means the user rejected the actions
			// so we can consider the agency confirmation answered
			if (this.active.sessionAgencyPendingActions) {
				this.markAgencyAnswered()
			}

			const optimisticMessage = { role, content, timestamp, session_id: this.active.id, attachments }
			this.messages.push(optimisticMessage)
			this.pendingOptimisticMessages.add(optimisticMessage)
			this.chatContent = ''
			this.scrollToLastMessage()
			await this.newMessage(role, content, timestamp, this.active.id, attachments, true, null, optimisticMessage)
		},

		async handleSubmitAudio(fileId) {
			console.debug('[Assistant] submit audio', fileId)
			const role = Roles.HUMAN
			const content = ''
			const timestamp = +new Date() / 1000 | 0
			const attachments = [{ type: SHAPE_TYPE_NAMES.Audio, file_id: fileId }]

			if (this.active === null) {
				await this.newSession()
			}

			// sending a message if there are pending actions means the user rejected the actions
			// so we can consider the agency confirmation answered
			if (this.active.sessionAgencyPendingActions) {
				this.markAgencyAnswered()
			}

			const optimisticMessage = { role, content, timestamp, session_id: this.active.id, attachments }
			this.messages.push(optimisticMessage)
			this.pendingOptimisticMessages.add(optimisticMessage)
			this.chatContent = ''
			this.scrollToLastMessage()
			await this.newMessage(role, content, timestamp, this.active.id, attachments, true, null, optimisticMessage)
		},

		async onExportSession() {
			const session = this.active
			const picker = getFilePickerBuilder(t('assistant', 'Choose a folder to export the chat session to'))
				.setMultiSelect(false)
				.allowDirectories(true)
				.setMimeTypeFilter(['httpd/unix-directory'])
				.addButton({
					id: 'export-chat-session',
					label: t('assistant', 'Export'),
					variant: 'primary',
					callback: (nodes) => {
						if (!nodes || nodes.length === 0 || !nodes[0].id) {
							showError(t('assistant', 'No folder selected'))
							return
						}
						this.exportSessionToFolder(session, nodes[0].id)
					},
				})
				.build()
			try {
				await picker.pick()
			} catch (error) {
				console.debug('export folder picker closed:', error)
			}
		},

		async exportSessionToFolder(session, folderId) {
			this.loading.sessionExport = true
			try {
				const exportResponse = await axios.post(getChatURL(`/sessions/${session.id}/export`), { folderId })
				showSuccess(t('assistant', 'Chat session exported to {path}', { path: exportResponse.data.path }))
			} catch (error) {
				console.error('exportSessionToFolder error:', error)
				showError(error?.response?.data?.error ?? t('assistant', 'Error exporting chat session'))
			} finally {
				this.loading.sessionExport = false
			}
		},

		/**
		 * @param {number} sessionId The session ID
		 * @return {Promise<{fileName: string, content: string}>} The Markdown document of the session and a file name for it
		 */
		async fetchSessionExport(sessionId) {
			const response = await axios.get(getChatURL(`/sessions/${sessionId}/export`))
			return response.data
		},

		async onDownloadSession() {
			this.loading.sessionDownload = true
			try {
				const { fileName, content } = await this.fetchSessionExport(this.active.id)
				const url = URL.createObjectURL(new Blob([content], { type: 'text/markdown;charset=utf-8' }))
				const link = document.createElement('a')
				link.href = url
				link.download = fileName
				// Some browsers only download from a link in the document, and read the blob after the click handler
				document.body.appendChild(link)
				link.click()
				link.remove()
				setTimeout(() => URL.revokeObjectURL(url), 1000)
			} catch (error) {
				console.error('onDownloadSession error:', error)
				showError(error?.response?.data?.error ?? t('assistant', 'Error exporting chat session'))
			} finally {
				this.loading.sessionDownload = false
			}
		},

		async onCopySessionMarkdown() {
			const content = this.fetchSessionExport(this.active.id).then(data => data.content)
			try {
				if (typeof ClipboardItem === 'undefined') {
					await navigator.clipboard.writeText(await content)
				} else {
					// The clipboard write has to start in the click handler, so the content is passed as a promise
					await navigator.clipboard.write([new ClipboardItem({
						'text/plain': content.then(text => new Blob([text], { type: 'text/plain' })),
					})])
				}
				showSuccess(t('assistant', 'Chat session copied to clipboard'))
			} catch (error) {
				console.error('onCopySessionMarkdown error:', error)
				showError(t('assistant', 'Could not copy to clipboard'))
			}
		},

		onLoadOlderMessages() {
			if (this.loading.initialMessages || this.loading.olderMessages || this.allMessagesLoaded) {
				return
			}
			this.msgCursor += this.msgLimit
			this.fetchMessages(true)
		},

		onRegenerateSessionTitle() {
			this.generateSessionTitle(this.active.id, { silent: false })
		},

		/**
		 * Generate a title for the session in the background.
		 * The backend task listener persists the title, this only updates the frontend data.
		 *
		 * @param {number} sessionId The session ID
		 * @param {object} options Options
		 * @param {boolean} options.silent Do not show an error to the user if the generation fails
		 */
		async generateSessionTitle(sessionId, { silent = true } = {}) {
			// count the request too, so the title cannot be edited before the task is scheduled
			this.updateTitleGenerationCount(sessionId, 1)
			try {
				const titleGenerationResponse = await axios.get(getChatURL('/generate_title'), { params: { sessionId } })
				// automatic generation is not fatal: the session keeps the title derived from the first message
				await this.trackTitleTask(titleGenerationResponse.data.taskId, sessionId, { silent })
			} catch (error) {
				console.error('generateSessionTitle error:', error)
				if (!silent) {
					showError(error?.response?.data?.error ?? t('assistant', 'Error generating a title for the conversation'))
				}
			} finally {
				this.updateTitleGenerationCount(sessionId, -1)
			}
		},

		/**
		 * Follow a title generation task and update the session title in the frontend data
		 * when it finishes, even if the session is not active anymore.
		 * The backend task listener persists the title.
		 *
		 * @param {number} taskId The title generation task ID
		 * @param {number} sessionId The session ID
		 * @param {object} options Options
		 * @param {boolean} options.silent Do not show an error to the user if the generation fails
		 */
		async trackTitleTask(taskId, sessionId, { silent = false } = {}) {
			this.updateTitleGenerationCount(sessionId, 1)
			try {
				const title = await this.pollTitleGenerationTask(taskId, sessionId)
				const session = this.sessions.find(s => s.id === sessionId)
				if (session) {
					session.title = title
				}
			} catch (error) {
				if (error instanceof TaskPollCancelledError) {
					return
				}
				console.error('Title generation error:', error)
				if (!silent) {
					showError(error?.response?.data?.error ?? t('assistant', 'Error getting the generated title for the conversation'))
				}
			} finally {
				this.updateTitleGenerationCount(sessionId, -1)
			}
		},

		updateTitleGenerationCount(sessionId, delta) {
			const count = (this.titleGenerationCounts.get(sessionId) ?? 0) + delta
			if (count > 0) {
				this.titleGenerationCounts.set(sessionId, count)
			} else {
				this.titleGenerationCounts.delete(sessionId)
			}
			this.syncTitleGenerationLoading()
		},

		syncTitleGenerationLoading() {
			this.loading.titleGeneration = this.active !== null && this.titleGenerationCounts.has(this.active.id)
		},

		enterDeletionMode() {
			this.selectedSessionIds = []
			this.deletionMode = true
		},

		exitDeletionMode() {
			this.deletionMode = false
			this.selectedSessionIds = []
		},

		openDeletionDialog(sessionIds) {
			this.deletionDialogKey++
			this.sessionIdsToDelete = sessionIds
		},

		onKeydownEscape(event) {
			if (event.key !== 'Escape' || this.sessionIdsToDelete !== null) {
				return
			}
			this.exitDeletionMode()
		},

		onKeydownCancelGeneration(event) {
			// listener on the component root: only key presses from inside the
			// form reach it, focus elsewhere belongs to the host page.
			// assignment view has no stop control: keep its scheduled tasks away
			// from the chat Escape cancel and let the key reach the host page
			if (event.key !== 'Escape' || this.isAssignment || this.deletionMode || this.sessionIdsToDelete !== null) {
				return
			}
			// idle form: the key belongs to the host page, nothing to consume
			if (!this.loading.llmGeneration) {
				return
			}
			// consumed here: swallow the key so it does not leak into the host
			// page's own Escape handlers (e.g. Talk deselecting the conversation)
			event.stopPropagation()
			this.cancelGeneration()
		},

		/**
		 * Track the running generation task of a session. A stop request made
		 * before the task id was known is executed once the id is available.
		 * A fresh generation also resets the notify-when-ready toggle.
		 *
		 * @param {number} taskId Id of the scheduled generation task
		 * @param {number} sessionId Id of the session the task belongs to
		 * @param {number} requestSeq Sequence of the scheduling request
		 */
		trackGenerationTask(taskId, sessionId, requestSeq) {
			// the request may resolve after a session switch: never track a task
			// of a session that is not the active one, the stop control would
			// cancel the wrong task
			if (this.active?.id !== sessionId) {
				return false
			}
			this.generationTaskId = taskId
			this.isNotifyEnabled = false
			if (this.pendingCancelGeneration && this.pendingCancelSeq === requestSeq) {
				this.pendingCancelGeneration = false
				this.pendingCancelSeq = null
				// stop requested while this task was being scheduled: cancel it
				// now and finalize as soon as the request succeeds, the poll
				// handle is installed right after this by the scheduling request
				cancelTask(taskId).then(() => {
					// the task is cancelled server side: finalize now instead of
					// waiting for the next check_generation poll tick
					if (this.generationTaskId === taskId) {
						this.pollMessageGenerationCancel?.()
					}
				}).catch(error => {
					console.error('cancelGeneration error:', error)
					if (this.loading.llmGeneration && this.generationTaskId === taskId) {
						showError(t('assistant', 'Failed to cancel the generation. It might have already finished.'))
					}
				})
			}
			return true
		},

		async cancelGeneration() {
			if (!this.loading.llmGeneration) {
				return
			}
			const taskId = this.generationTaskId
			if (taskId === null) {
				// stop requested before the task id is known: run it once known,
				// owned by the scheduling request currently in flight
				this.pendingCancelGeneration = true
				this.pendingCancelSeq = this.generationRequestSeq
				return
			}
			// capture the handle and the session now: a session switch during
			// the cancel request must not pair the task with another chat
			const pollCancel = this.pollMessageGenerationCancel
			const sessionId = this.active?.id
			try {
				await cancelTask(taskId)
				// core cancellation ignores a task that already succeeded:
				// flag its message persistence so the storing transaction
				// aborts and a regeneration keeps the original answer
				try {
					await cancelMessagePersistence(taskId, sessionId)
				} catch (error) {
					console.debug('cancelMessagePersistence skipped:', error)
				}
				// the task is cancelled server side: finalize now instead of
				// waiting for the next check_generation poll tick, but only
				// this task's own poll: a session switch during the request
				// may have installed another generation's
				if (this.generationTaskId === taskId) {
					pollCancel?.()
				}
			} catch (error) {
				console.error('cancelGeneration error:', error)
				if (this.loading.llmGeneration) {
					showError(t('assistant', 'Failed to cancel the generation. It might have already finished.'))
				}
			}
		},

		toggleSessionSelection(sessionId) {
			if (this.selectedSessionIds.includes(sessionId)) {
				this.selectedSessionIds = this.selectedSessionIds.filter(id => id !== sessionId)
			} else {
				this.selectedSessionIds.push(sessionId)
			}
		},

		toggleSelectAll() {
			if (this.allSessionsSelected) {
				this.selectedSessionIds = []
			} else {
				// only the displayed sessions: the ones hidden by the search should not be deleted unnoticed
				this.selectedSessionIds = this.displayedSessions.map(session => session.id)
			}
		},

		async deleteSessions(sessionIds) {
			if (!Array.isArray(sessionIds) || sessionIds.length === 0) {
				this.sessionIdsToDelete = null
				return
			}
			try {
				this.loading.sessionsDelete = true
				await axios.delete(getChatURL('/delete_sessions'), {
					params: { sessionIds },
				})
				this.sessions = this.sessions.filter((session) => !sessionIds.includes(session.id))
				sessionIds.forEach(sessionId => {
					this.cancelTitlePolls(sessionId)
					this.pendingTitleSessionIds.delete(sessionId)
				})
				if (this.active !== null && sessionIds.includes(this.active.id)) {
					this.active = null
				}
				if (sessionIds.includes(this.lastSessionId)) {
					this.saveLastSessionId(null)
				}
				if (this.deletionMode) {
					this.exitDeletionMode()
				}
			} catch (error) {
				console.error('deleteSessions error:', error)
				showError(error?.response?.data?.error ?? t('assistant', 'Error deleting conversations'))
			} finally {
				this.loading.sessionsDelete = false
				this.sessionIdsToDelete = null
			}
		},

		scheduleSearch() {
			clearTimeout(this.searchDebounceTimeout)
			this.searchAxiosController?.abort()
			this.searchAxiosController = null
			// sessions hidden by the new search must not stay selected for deletion
			this.selectedSessionIds = []
			if (!this.isSearching) {
				this.searchResults = null
				this.searchedQuery = ''
				this.searchLoading = false
				return
			}
			this.searchLoading = true
			this.searchDebounceTimeout = setTimeout(this.searchMessages, SEARCH_DEBOUNCE_DELAY)
		},

		// The matches are highlighted with the CSS Custom Highlight API: the messages are rendered as markdown
		// by NcRichText, so wrapping the matches in <mark> elements would mean modifying DOM nodes owned by Vue.
		// Browsers without the API display the messages without highlighting.
		updateSearchHighlight() {
			if (typeof CSS === 'undefined' || !CSS.highlights) {
				return
			}
			this.highlightObserver?.disconnect()
			this.highlightObserver = null
			CSS.highlights.delete(SEARCH_HIGHLIGHT_NAME)
			const chatArea = this.$refs.chatArea
			const query = this.highlightText.toLowerCase()
			if (query === '' || !chatArea) {
				return
			}

			const highlight = () => {
				const ranges = []
				for (const content of chatArea.querySelectorAll('.message__content')) {
					// a match spanning several text nodes (like "foo bar" in "foo **bar**") is not found
					const walker = document.createTreeWalker(content, NodeFilter.SHOW_TEXT)
					for (let node = walker.nextNode(); node !== null; node = walker.nextNode()) {
						const text = node.data.toLowerCase()
						// lowercasing some characters changes the text length, the offsets would be wrong
						if (text.length !== node.data.length) {
							continue
						}
						for (let index = text.indexOf(query); index !== -1; index = text.indexOf(query, index + query.length)) {
							const range = new Range()
							range.setStart(node, index)
							range.setEnd(node, index + query.length)
							ranges.push(range)
						}
					}
				}
				CSS.highlights.set(SEARCH_HIGHLIGHT_NAME, new Highlight(...ranges))
			}
			highlight()
			// re-highlight when the displayed messages change: other session, older messages loaded, streaming,
			// NcRichText rendering asynchronously...
			this.highlightObserver = new MutationObserver(highlight)
			this.highlightObserver.observe(chatArea, { childList: true, subtree: true, characterData: true })
		},

		async searchMessages() {
			const query = this.trimmedSearchQuery
			const controller = new AbortController()
			this.searchAxiosController = controller
			try {
				const response = await axios.get(getChatURL('/search'), {
					params: { query, isAssignment: this.isAssignment },
					signal: controller.signal,
				})
				this.searchedQuery = query
				this.searchResults = response.data
			} catch (error) {
				if (isCancel(error)) {
					return
				}
				console.error('searchMessages error:', error)
				this.searchedQuery = query
				this.searchResults = []
				showError(error?.response?.data?.error ?? t('assistant', 'Error searching messages'))
			} finally {
				if (this.searchAxiosController === controller) {
					this.searchAxiosController = null
					this.searchLoading = false
				}
			}
		},

		/**
		 * Fetch the sessions and open the given one, or the last opened one of the current mode
		 *
		 * @param {number|null} preferredSessionId Session to open instead of the last opened one
		 */
		async fetchSessionsAndRestoreLast(preferredSessionId = null) {
			const isAssignment = this.isAssignment
			const chatContent = this.chatContent
			const [lastSessionId, sessions] = await Promise.all([
				this.fetchLastSessionId(isAssignment),
				this.fetchSessions(),
			])
			// the fetch failed or got superseded
			if (sessions === null) {
				return
			}
			// a session got opened or created in the meantime, it is the last session now
			if (this.active !== null || this.loading.newSession) {
				return
			}
			this.lastSessionId = lastSessionId
			// forget the last session if it does not exist anymore
			if (lastSessionId !== null && !sessions.some(s => s.id === lastSessionId)) {
				this.saveLastSessionId(null)
			}
			// the user started typing in the meantime, opening a session would clear the draft
			if (this.chatContent !== chatContent) {
				return
			}
			// only fall back to the last session if no specific session was requested
			const session = preferredSessionId !== null
				? sessions.find(s => s.id === preferredSessionId)
				: sessions.find(s => s.id === lastSessionId)
			if (session) {
				this.onSessionSelect(session)
			}
		},

		async fetchLastSessionId(isAssignment) {
			try {
				const response = await axios.get(generateUrl('/apps/assistant/config'), {
					params: { key: lastSessionConfigKey(isAssignment) },
				})
				const sessionId = parseInt(response.data, 10)
				return Number.isFinite(sessionId) ? sessionId : null
			} catch (error) {
				console.error('fetchLastSessionId error:', error)
				return null
			}
		},

		async saveLastSessionId(sessionId) {
			if (this.lastSessionId === sessionId) {
				return
			}
			this.lastSessionId = sessionId
			const key = lastSessionConfigKey(this.isAssignment)
			const writeRunning = this.lastSessionIdWrites.has(key)
			this.lastSessionIdWrites.set(key, sessionId)
			// one write per key at a time so they cannot be applied out of order,
			// the running one writes the latest value once its request is done
			if (writeRunning) {
				return
			}
			let writtenSessionId
			do {
				writtenSessionId = this.lastSessionIdWrites.get(key)
				try {
					await axios.put(generateUrl('/apps/assistant/config'), {
						values: { [key]: writtenSessionId === null ? '' : String(writtenSessionId) },
					})
				} catch (error) {
					console.error('saveLastSessionId error:', error)
				}
			} while (this.lastSessionIdWrites.get(key) !== writtenSessionId)
			this.lastSessionIdWrites.delete(key)
		},

		/**
		 * @return {Promise<Array|null>} The fetched sessions, null if the fetch failed or got superseded
		 */
		async fetchSessions() {
			const requestId = ++this.fetchSessionsRequestId
			try {
				this.sessions = null
				const response = await axios.get(getChatURL('/sessions'), { params: { isAssignment: this.isAssignment } })
				console.debug('fetchSessions response:', response)
				if (requestId !== this.fetchSessionsRequestId) {
					return null
				}
				this.sessions = response.data
				return response.data
			} catch (error) {
				if (requestId !== this.fetchSessionsRequestId) {
					return null
				}
				this.sessions = []
				console.error('fetchSessions error:', error)
				const fallbackError = this.isAssignment ? t('assistant', 'Error fetching assignments') : t('assistant', 'Error fetching conversations')
				showError(error?.response?.data?.error ?? fallbackError)
				return null
			}
		},

		async deleteMessage(messageId) {
			try {
				this.loading.messageDelete = true
				await axios.delete(getChatURL('/delete_message'), {
					params: { messageId, sessionId: this.active.id },
				})
				// remembered so a stale messages response cannot bring it back
				this.deletedMessageIds.add(messageId)
				this.messages = this.messages.filter((message) => message.id !== messageId)
			} catch (error) {
				console.error('deleteMessage error:', error)
				showError(error?.response?.data?.error ?? t('assistant', 'Error deleting message'))
			} finally {
				this.loading.messageDelete = false
			}
		},

		/**
		 * Refresh the newest page of messages from the server and merge it with older loaded pages.
		 * Used after resuming a generation task because the frontend cannot know which
		 * message a regeneration replaced before the page was reloaded.
		 *
		 * @param {number} sessionId The session ID
		 * @param {object|null} completedMessage The message returned by the completed task, if any
		 */
		async refreshLatestMessages(sessionId, completedMessage = null) {
			// a session activation in between (A -> B -> A) invalidates this refresh:
			// the reactivated session gets its own state, this result is stale
			const activationSeq = this.sessionActivationSeq
			for (let attempt = 0; attempt < 2; attempt++) {
				try {
					const messagesResponse = await axios.get(getChatURL('/messages'), {
						params: {
							sessionId,
							cursor: 0,
							limit: this.msgLimit,
							filterByRole: this.isAssignment ? 'assistant' : undefined,
						},
					})
					if (this.active?.id !== sessionId || this.sessionActivationSeq !== activationSeq) {
						return
					}

					// a snapshot taken before a local deletion must not restore the message
					const latestMessages = messagesResponse.data
						.filter((message) => !this.deletedMessageIds.has(message.id))
					if (completedMessage !== null) {
						const completedMessageIndex = latestMessages.findIndex((message) => message.id === completedMessage.id)
						if (completedMessageIndex !== -1) {
							latestMessages[completedMessageIndex] = completedMessage
						}
					}
					// an optimistic prompt whose PUT is still in flight is not in
					// the page and has no id: it survives the merge as itself,
					// unless the page already carries its stored copy
					const pendingOptimistic = (this.messages ?? [])
						.filter((message) => this.pendingOptimisticMessages.has(message))
						.filter((pending) => !latestMessages.some((message) => message.role === pending.role
							&& message.content === pending.content && message.timestamp === pending.timestamp))

					if (latestMessages.length === 0) {
						this.messages = pendingOptimistic
						return
					}

					const oldestLatestMessageId = latestMessages[0].id
					// an older loaded page can still show a message a task replaced
					// server side: drop the ones marked for a task whose reply is
					// in the refreshed page (or is the completed message itself),
					// and never resurrect messages deleted locally
					const replacedTaskIds = new Set(latestMessages.map((message) => message.ocp_task_id))
					if (completedMessage?.ocp_task_id) {
						replacedTaskIds.add(completedMessage.ocp_task_id)
					}
					const olderMessages = (this.messages ?? []).filter((message) => message.id < oldestLatestMessageId
						&& (message.replacement_task_id === null || !replacedTaskIds.has(message.replacement_task_id))
						&& !this.deletedMessageIds.has(message.id))
					// the merged-out messages were fetched rows the server deleted,
					// and rows the page brings that the list did not have shift the
					// window too: the older-page offset moves with both
					const mergedIds = new Set([...olderMessages, ...latestMessages].map((message) => message.id))
					const fetchedIds = new Set((this.messages ?? [])
						.filter((message) => !this.pendingOptimisticMessages.has(message))
						.map((message) => message.id))
					const droppedFetchedCount = (this.messages ?? [])
						.filter((message) => !this.pendingOptimisticMessages.has(message) && !mergedIds.has(message.id))
						.length
					const addedFetchedCount = latestMessages.filter((message) => !fetchedIds.has(message.id)).length
					this.msgCursor = Math.max(0, this.msgCursor + addedFetchedCount - droppedFetchedCount)
					this.messages = [...olderMessages, ...latestMessages, ...pendingOptimistic]
					return
				} catch (error) {
					// retry once: a single failed request must not discard the
					// message that completed while we were polling
					if (attempt === 0 && this.active?.id === sessionId && this.sessionActivationSeq === activationSeq) {
						await new Promise((resolve) => setTimeout(resolve, 1000))
						continue
					}
					if (this.active?.id !== sessionId || this.sessionActivationSeq !== activationSeq) {
						return
					}
					console.error('refreshLatestMessages error:', error)
					// keep the completed result visible until the next successful refresh,
					// unless it was deleted locally while the refresh retried
					if (completedMessage !== null && !this.deletedMessageIds.has(completedMessage.id)) {
						// the message the completed task replaced is dropped like in the success path
						const replacedTaskId = completedMessage.ocp_task_id ?? null
						const messages = (this.messages ?? []).filter((message) => replacedTaskId === null
							|| message.replacement_task_id !== replacedTaskId)
						const completedMessageIndex = messages.findIndex((message) => message.id === completedMessage.id)
						if (completedMessageIndex === -1) {
							messages.push(completedMessage)
						} else {
							messages[completedMessageIndex] = completedMessage
						}
						this.messages = messages
					}
					showError(error?.response?.data?.error ?? t('assistant', 'Error fetching messages'))
					return
				}
			}
		},

		/**
		 * @param {boolean} older Whether to load the next page of older messages instead of the first page
		 * @return {Promise<boolean>} Whether the messages were loaded, false if the request failed or got cancelled
		 */
		async fetchMessages(older = false) {
			if (this.active === null) {
				console.debug('no active session')
				return false
			}

			try {
				console.debug('fetching messages for:', this.active)
				if (older) {
					this.loading.olderMessages = true
				} else {
					this.loading.initialMessages = true
				}

				if (this.messagesAxiosController !== null) {
					this.messagesAxiosController.abort()
				}
				this.messagesAxiosController = new AbortController()

				const messagesResponse = await axios.get(getChatURL('/messages'), {
					params: {
						sessionId: this.active.id,
						cursor: this.msgCursor,
						limit: this.msgLimit,
						filterByRole: this.isAssignment ? 'assistant' : undefined,
					},
					signal: this.messagesAxiosController.signal,
				})
				const messagesResponseData = messagesResponse.data
				console.debug('fetchMessages response:', messagesResponseData)
				if (this.messages === null) {
					this.messages = []
				}
				this.messages.unshift(...messagesResponseData)

				if (messagesResponseData.length < this.msgLimit) {
					this.allMessagesLoaded = true
				}

				// not in the finally block to prevent overwrite of the loading state
				// by the finally block of the (async-ly) cancelled request
				// same for the messagesAxiosController
				this.loading.olderMessages = false
				this.loading.initialMessages = false
				this.messagesAxiosController = null
				return true
			} catch (error) {
				if (isCancel(error)) {
					console.debug('fetchMessages cancelled')
					return false
				}

				this.loading.initialMessages = false
				this.loading.olderMessages = false
				this.messages = null
				this.messagesAxiosController = null
				console.error('fetchMessages error:', error)
				showError(error?.response?.data?.error ?? t('assistant', 'Error fetching messages'))
				return false
			}
		},

		async newMessage(role, content, timestamp, sessionId, attachments = null, replaceLastMessage = true, agencyConfirm = null, optimisticMessage = null) {
			try {
				this.loading.newHumanMessage = true
				const firstHumanMessage = this.messages.length === 1 && this.messages[0].role === Roles.HUMAN

				const newMessageResponse = await axios.put(getChatURL('/new_message'), {
					sessionId,
					role,
					content,
					attachments,
					timestamp,
					firstHumanMessage,
				})
				const newMessageResponseData = newMessageResponse.data
				console.debug('newMessage response:', newMessageResponseData)
				this.loading.newHumanMessage = false

				// we need the ID of the messages, even right after they have been added.
				// The result applies to the optimistic message itself: a reconciliation
				// that ran while the PUT was pending may have moved it off the last row.
				if (optimisticMessage !== null) {
					this.pendingOptimisticMessages.delete(optimisticMessage)
					const optimisticIndex = this.messages.indexOf(optimisticMessage)
					if (optimisticIndex === -1) {
						// a reconciliation dropped the optimistic copy: the stored
						// message is pushed back where the refresh left the list
						if (!this.messages.some((message) => message.id === newMessageResponseData.id)) {
							this.messages.push(newMessageResponseData)
						}
					} else if (replaceLastMessage) {
						this.messages[optimisticIndex] = newMessageResponseData
					} else {
						this.messages[optimisticIndex].id = newMessageResponseData.id
					}
				} else {
					this.messages[this.messages.length - 1].id = newMessageResponseData.id
					if (replaceLastMessage) {
						// replace the last message with the response that contains the id
						this.messages[this.messages.length - 1] = newMessageResponseData
					}
				}

				if (firstHumanMessage) {
					const session = this.sessions.find((session) => session.id === sessionId)
					session.title = content
				}

				// only generate a title from a text message, for audio messages the backend
				// schedules the title generation once it has the transcript
				const generateTitle = this.autoTitleEnabled && firstHumanMessage && content.trim() !== ''
				await this.runGenerationTask(sessionId, agencyConfirm, generateTitle)
			} catch (error) {
				this.loading.newHumanMessage = false
				// the message, and so an answer to a confirmation card, was not sent
				this.offerAgencyActionsAgain(sessionId)
				console.error('newMessage error:', error)
				showError(error?.response?.data?.error ?? t('assistant', 'Error creating a new message'))
			}
		},

		async newSession(title = null) {
			try {
				this.loading.newSession = true
				const newSessionResponse = await axios.put(getChatURL('/new_session'), {
					timestamp: +new Date() / 1000 | 0,
					title,
				})
				const newSessionResponseData = newSessionResponse.data
				console.debug('newSession response:', newSessionResponseData)

				const session = newSessionResponseData?.session ?? null
				if (session === null) {
					throw new Error(t('assistant', 'Invalid response received for a new conversation request'))
				}

				this.sessions.unshift(session)
				this.active = session
				// a new conversation has no messages, so an active search would hide it from the list
				this.searchQuery = ''
				// newSession loading is reset in the active watcher
			} catch (error) {
				this.loading.newSession = false
				console.error('newSession error:', error)
				showError(error?.response?.data?.error ?? t('assistant', 'Error creating a new conversation'))
			}
		},

		async runGenerationTask(sessionId, agencyConfirm = null, generateTitle = false) {
			const requestSeq = ++this.generationRequestSeq
			let taskId = null
			if (generateTitle) {
				this.pendingTitleSessionIds.add(sessionId)
			}
			try {
				this.scrollToLastMessage()
				this.slowPickup = false
				this.loading.llmGeneration = true
				this.loading.llmRunning = false
				this.loading.taskPosition = null
				this.userScrolled = false
				const params = {
					sessionId,
				}
				if (agencyConfirm !== null) {
					params.agencyConfirm = agencyConfirm ? 1 : 0
				}
				this.saveLastSelectedTaskType('chatty-llm')
				const generationResponse = await axios.get(getChatURL('/generate'), { params })
				const generationResponseData = generationResponse.data
				console.debug('scheduleGenerationTask response:', generationResponseData)
				taskId = generationResponseData.taskId
				if (this.pendingTitleSessionIds.delete(sessionId)) {
					// scheduled after the answer so the title task does not delay it, not awaited
					this.generateSessionTitle(sessionId)
				}
				if (!this.trackGenerationTask(taskId, sessionId, requestSeq)) {
					// the session changed while scheduling: another generation
					// owns the polling state now, never install ours
					return
				}
				this.startTaskPositionPolling(taskId, sessionId)
				const message = await this.pollGenerationTask(taskId, sessionId)
				console.debug('checkTaskPolling result:', message)
				this.messages.push(message)
				if (this.streamingMessage === null) {
					this.scrollToLastMessage()
				} else {
					this.focusOnInputField()
				}
			} catch (error) {
				const code = error?.response?.data?.error
				if (code === 'no_pending_actions') {
					// confirmed or cancelled elsewhere in the meantime
					this.dropAgencyActions(sessionId)
					return
				}
				if (code === 'session_already_thinking') {
					// e.g. a card answered in another tab: the answer to it is being generated there,
					// a later session check shows the card again if that fails
					showError(t('assistant', 'The Assistant is still working on this conversation.'))
					return
				}
				// a run that did not answer still waits for its actions to be confirmed
				this.offerAgencyActionsAgain(sessionId)
				if (error instanceof TaskPollCancelledError) {
					// the task may have succeeded just before the stop: reconcile the list
					await this.refreshLatestMessages(sessionId)
					return
				}
				console.error('scheduleGenerationTask error:', error)
				showError(error?.response?.data?.userFacingErrorMessage ?? t('assistant', 'Error generating a response'))
			} finally {
				if (this.pollPositionSessionId === sessionId && this.pollPositionTaskId === taskId) {
					cancelTaskPositionPolling()
					this.pollPositionTaskId = null
					this.pollPositionSessionId = null
				}
				// reset only what this run owns: a generation that replaced
				// this one (or started after its scheduling failed) keeps its
				// tracking and its loading flags
				const ownsGeneration = (taskId !== null && this.generationTaskId === taskId)
					|| (taskId === null && this.generationTaskId === null && this.generationRequestSeq === requestSeq)
				if (ownsGeneration) {
					if (taskId !== null) {
						this.generationTaskId = null
					}
					this.isNotifyEnabled = false
					this.loading.llmGeneration = false
					this.loading.llmRunning = false
					this.loading.taskPosition = null
					this.streamingMessage = null
					this.userScrolled = false
				}
				if (this.pendingCancelSeq === requestSeq) {
					this.pendingCancelGeneration = false
					this.pendingCancelSeq = null
				}
			}
		},

		async runRegenerationTask(messageId) {
			const sessionId = this.active.id
			if (this.loading.llmGeneration) {
				// a generation is already running: another one would overwrite
				// the replacement marker of the message it is regenerating
				return
			}
			const requestSeq = ++this.generationRequestSeq
			let taskId = null
			try {
				this.loading.llmGeneration = true
				this.loading.llmRunning = false
				this.loading.taskPosition = null
				this.userScrolled = false
				const regenerationResponse = await axios.get(getChatURL('/regenerate'), { params: { messageId, sessionId } })
				const regenerationResponseData = regenerationResponse.data
				console.debug('scheduleRegenerationTask response:', regenerationResponse)
				taskId = regenerationResponseData.taskId
				if (!this.trackGenerationTask(taskId, sessionId, requestSeq)) {
					// the session changed while scheduling: another generation
					// owns the polling state now, never install ours
					return
				}
				this.startTaskPositionPolling(taskId, sessionId)
				const message = await this.pollGenerationTask(taskId, sessionId)
				console.debug('checkTaskPolling result:', message)
				const regeneratedMessageIndex = this.messages.findIndex((chatMessage) => chatMessage.id === messageId)
				if (regeneratedMessageIndex === -1) {
					this.messages.push(message)
				} else {
					this.messages[regeneratedMessageIndex] = message
				}
				if (this.streamingMessage === null) {
					this.scrollToLastMessage()
				} else {
					this.focusOnInputField()
				}
			} catch (error) {
				if (error instanceof TaskPollCancelledError) {
					// a stop that lands after the task succeeded leaves a stale
					// original: reconcile the list
					await this.refreshLatestMessages(sessionId)
					return
				}
				console.error('scheduleRegenerationTask error:', error)
				showError(error?.response?.data?.userFacingErrorMessage ?? t('assistant', 'Error regenerating a response'))
			} finally {
				if (this.pollPositionSessionId === sessionId && this.pollPositionTaskId === taskId) {
					cancelTaskPositionPolling()
					this.pollPositionTaskId = null
					this.pollPositionSessionId = null
				}
				// reset only what this run owns: a generation that replaced
				// this one (or started after its scheduling failed) keeps its
				// tracking and its loading flags
				const ownsGeneration = (taskId !== null && this.generationTaskId === taskId)
					|| (taskId === null && this.generationTaskId === null && this.generationRequestSeq === requestSeq)
				if (ownsGeneration) {
					if (taskId !== null) {
						this.generationTaskId = null
					}
					this.isNotifyEnabled = false
					this.loading.llmGeneration = false
					this.loading.llmRunning = false
					this.loading.taskPosition = null
					this.streamingMessage = null
					this.userScrolled = false
				}
				if (this.pendingCancelSeq === requestSeq) {
					this.pendingCancelGeneration = false
					this.pendingCancelSeq = null
				}
			}
		},

		listenToTaskNotifications(pushTaskId, pushSessionId) {
			// attempt to listen to push notifications to get the intermediate output
			if (this.isListeningTo[pushTaskId]) {
				return true
			}
			const pushChannel = 'taskprocessing:task_id_' + pushTaskId
			const hasPush = listen(pushChannel, (type, body) => {
				if (this.isUnmounted) {
					return
				}
				const activeSessionId = this.active?.id
				if (pushSessionId === activeSessionId) {
					console.debug('[assistant] received push notification', type, body)
					this.updateStreamingMessage(body ?? {}, pushSessionId)
				} else {
					console.debug(
						'[assistant] ignoring push notification for task',
						pushTaskId,
						'in session',
						pushSessionId,
						'the selected session is',
						this.active?.id,
					)
				}
			})
			if (hasPush) {
				this.isListeningTo[pushTaskId] = true
			}
			return hasPush
		},

		/**
		 * Enable or disable the notification for the currently running generation task.
		 */
		async onBackgroundNotify() {
			if (this.generationTaskId === null || !this.loading.llmGeneration || this.notifyTogglePending) {
				return
			}
			// capture before the optional permission prompt: it can stay open long
			// enough for the generation to end or the session to switch
			const taskId = this.generationTaskId
			// one id per toggle request: in-flight sync responses, stale request
			// responses and the reload timer must not apply after a newer toggle
			const notifyStateSyncId = ++this.notifyStateSyncId
			const enable = !this.isNotifyEnabled
			let reloadForPushSubscription = false
			// serialize: overlapping requests could complete out of order server
			// side and desync the toggle state
			this.notifyTogglePending = true
			try {
				if (enable) {
					// user gesture context: ask for browser notifications so the reply can also
					// reach the user when the tab is closed
					reloadForPushSubscription = await requestBrowserNotificationPermission()
					// the prompt can outlive the generation: if the tracked task ended or
					// was replaced while it was open, applying the toggle would target
					// the wrong task and desync the banner state
					if (this.generationTaskId !== taskId) {
						return
					}
				}
				await setNotifyReady(taskId, enable)
				// a slow request can outlive its generation or be superseded by a
				// newer state sync: applying it then would flip the state of
				// whatever is tracked now
				if (this.generationTaskId !== taskId || this.notifyStateSyncId !== notifyStateSyncId) {
					return
				}
				this.isNotifyEnabled = enable
				// the notifications app registers web push on page load only:
				// reload once after a fresh grant so browser delivery actually starts.
				// The generation survives the reload (check_session resumes it).
				if (reloadForPushSubscription && enable) {
					setTimeout(() => {
						// a toggle back to disabled may still be in flight: don't
						// reload over it
						if (this.isNotifyEnabled && this.notifyStateSyncId === notifyStateSyncId) {
							window.location.reload()
						}
					}, 1000)
				}
			} catch (error) {
				console.error('Failed to toggle the notification of the generation task', error)
				if (enable) {
					showError(t('assistant', 'Failed to enable the notification'))
				}
			} finally {
				this.notifyTogglePending = false
			}
		},

		startTaskPositionPolling(taskId, sessionId) {
			if (this.pollPositionTaskId === taskId && this.pollPositionSessionId === sessionId) {
				return
			}

			cancelTaskPositionPolling()
			this.pollPositionTaskId = taskId
			this.pollPositionSessionId = sessionId
			pollTaskPosition(taskId, this, (position) => {
				if (this.pollPositionTaskId !== taskId
					|| this.pollPositionSessionId !== sessionId
					|| this.active?.id !== sessionId) {
					return
				}
				this.loading.taskPosition = Number.isFinite(Number(position)) ? Number(position) : null
			}).catch(error => {
				if (!(error instanceof TaskPollCancelledError)) {
					console.error('Failed to poll task position', error)
				}
			})
		},

		async pollGenerationTask(taskId, sessionId) {
			const hasPush = this.listenToTaskNotifications(taskId, sessionId)
			console.debug('[assistant] HAS PUSH', hasPush)

			return new Promise((resolve, reject) => {
				// when the requests started to fail temporarily, they are retried up to a limit
				let failingSince = null
				// a slow server must not get a new request every interval while the last one is still open
				let requestPending = false
				const timerId = setInterval(() => {
					if (this.active === null || sessionId !== this.active.id) {
						console.debug('Stop polling messages for session ' + sessionId + ' because it is not selected anymore')
						clearInterval(timerId)
						if (this.pollMessageGenerationTimerId === timerId) {
							this.pollMessageGenerationTimerId = null
							this.pollMessageGenerationCancel = null
						}
						reject(new TaskPollCancelledError('generation polling cancelled'))
						return
					}
					if (requestPending) {
						return
					}
					requestPending = true
					axios.get(
						getChatURL('/check_generation'),
						// a request that never settles would keep requestPending set and stop the polling
						{ params: { taskId, sessionId }, timeout: GENERATION_POLL_REQUEST_TIMEOUT },
					).then(response => {
						if (this.pollMessageGenerationTimerId !== timerId) {
							return
						}
						const responseData = response.data
						clearInterval(timerId)
						this.pollMessageGenerationTimerId = null
						this.pollMessageGenerationCancel = null
						if (sessionId === this.active.id) {
							this.active.sessionAgencyPendingActions = responseData.sessionAgencyPendingActions
							this.active.agencyAnswered = false
							// update content of previous message if we receive an audio message from the assistant
							// or if the last human message had an audio attachment
							if (this.doesLastHumanMessageHaveAudio()
								|| (responseData.role === Roles.ASSISTANT && responseData.attachments.find(a => a.type === SHAPE_TYPE_NAMES.Audio))) {
								this.updateLastHumanMessageContent()
							}
							if (this.autoplayAudioChat) {
								// auto play fresh messages
								responseData.autoPlay = true
							}
							resolve(responseData)
						} else {
							console.debug('Ignoring received message for session ' + sessionId + ' that is not selected anymore')
							// should we reject here?
						}
					}).catch(error => {
						if (this.pollMessageGenerationTimerId !== timerId) {
							return
						}
						// a cancelled task is expected after cancelling the generation, stop polling without an error
						if (error.response?.status === 400 && error.response?.data?.task_status === TASK_STATUS_INT.cancelled) {
							clearInterval(timerId)
							this.pollMessageGenerationTimerId = null
							this.pollMessageGenerationCancel = null
							reject(new TaskPollCancelledError('generation task was cancelled'))
							return
						}
						// the task goes on while Nextcloud or the network fails for a moment, so keep polling
						if (isTemporaryRequestError(error)) {
							failingSince ??= Date.now()
							if (Date.now() - failingSince < GENERATION_POLL_FAILURE_LIMIT) {
								console.warn('[assistant] generation poll temporary failure, will retry', error)
								return
							}
						} else {
							failingSince = null
						}
						// do not reject if response code is Http::STATUS_EXPECTATION_FAILED (417)
						if (error.response?.status !== 417) {
							console.error('checkTaskPolling error', error)
							clearInterval(timerId)
							this.pollMessageGenerationTimerId = null
							this.pollMessageGenerationCancel = null
							reject(error)
						} else {
							console.debug('checkTaskPolling, task is still scheduled or running')
							this.slowPickup = error.response.data.slow_pickup
							if (error.response.data.task_status === TASK_STATUS_INT.running) {
								this.loading.llmRunning = true
							} else if (error.response.data.task_status === TASK_STATUS_INT.scheduled) {
								this.startTaskPositionPolling(taskId, sessionId)
							}
							if (!hasPush && typeof error.response.data.task_output !== 'undefined' && error.response.data.task_output !== null) {
								this.updateStreamingMessage(error.response.data.task_output || {}, sessionId)
							}
						}
					}).finally(() => {
						requestPending = false
					})
				}, 2000)
				this.pollMessageGenerationTimerId = timerId
				this.pollMessageGenerationCancel = () => {
					clearInterval(timerId)
					if (this.pollMessageGenerationTimerId === timerId) {
						this.pollMessageGenerationTimerId = null
					}
					reject(new TaskPollCancelledError('generation polling cancelled'))
					this.pollMessageGenerationCancel = null
				}
			})
		},

		updateStreamingMessage({ output, sources, reasoning }, sessionId) {
			if (this.streamingMessage) {
				this.streamingMessage.content = output
				this.streamingMessage.sources = sources
				this.streamingMessage.reasoning = reasoning
			} else {
				this.streamingMessage = {
					role: Roles.ASSISTANT,
					content: output,
					attachments: [],
					sources,
					reasoning,
					session_id: sessionId,
					id: 0,
					timestamp: moment().unix(),
				}
			}
			this.scrollToBottomWhileStreaming()
		},

		getLastHumanMessage() {
			return this.messages
				.filter(m => m.role === Roles.HUMAN)
				.pop()
		},

		doesLastHumanMessageHaveAudio() {
			const lastHumanMessage = this.getLastHumanMessage()
			if (lastHumanMessage) {
				return lastHumanMessage.attachments.find(a => a.type === SHAPE_TYPE_NAMES.Audio)
			}
			return false
		},

		async onAssignmentNotifyChange(notify) {
			const assignment = this.assignmentDetails
			this.loading.assignmentNotify = true
			try {
				const response = await axios.patch(generateOcsUrl(`/apps/assistant/assignments/${assignment.id}`), { notify })
				assignment.notify = response.data.ocs.data.assignment.notify
			} catch (error) {
				console.error('Error updating the assignment notification setting:', error)
				showError(t('assistant', 'Error updating the notification setting'))
			} finally {
				this.loading.assignmentNotify = false
			}
		},

		async updateSession() {
			// only send is_remembered: sending the title would cancel a pending automatic title generation
			// and could overwrite a freshly generated title with a stale one
			await axios.put(getChatURL(`/sessions/${this.active.id}`), {
				is_remembered: this.active.is_remembered,
			})
		},

		async updateLastHumanMessageContent() {
			const lastHumanMessage = this.getLastHumanMessage()
			if (lastHumanMessage) {
				const updatedMessage = await axios.get(
					getChatURL(`/sessions/${lastHumanMessage.session_id}/messages/${lastHumanMessage.id}`),
				)
				lastHumanMessage.content = updatedMessage.data.content
				// update session title (just in the frontend data, the db session is updated in the backend listener)
				const isFirstHumanMessage = this.messages.filter(m => m.role === Roles.HUMAN).length === 1
				const session = this.sessions.find((session) => session.id === lastHumanMessage.session_id)
				// the title of an audio-first session stays empty until we have the transcript,
				// a non-empty title was set by the user in the meantime and the backend kept it
				if (isFirstHumanMessage && session && !session.title?.trim()) {
					session.title = updatedMessage.data.content
					if (this.autoTitleEnabled && updatedMessage.data.content?.trim() && !this.isUnmounted) {
						this.trackScheduledTitleTask(lastHumanMessage.session_id)
					}
				}
			}
		},

		/**
		 * Follow the title generation task the backend scheduled for a session, if any
		 *
		 * @param {number} sessionId The session ID
		 */
		async trackScheduledTitleTask(sessionId) {
			try {
				const checkSessionResponse = await axios.get(getChatURL('/check_session'), { params: { sessionId } })
				const titleTaskId = checkSessionResponse.data?.titleTaskId ?? null
				if (titleTaskId !== null) {
					// not fatal: the session keeps the title derived from the transcript
					await this.trackTitleTask(titleTaskId, sessionId, { silent: true })
				} else if (checkSessionResponse.data?.sessionTitle) {
					// the title task may already have finished, the listener persisted its title
					const session = this.sessions.find(s => s.id === sessionId)
					if (session) {
						session.title = checkSessionResponse.data.sessionTitle
					}
				}
			} catch (error) {
				console.error('trackScheduledTitleTask error:', error)
			}
		},

		/**
		 * Poll a title generation task until it finishes, independently of the active session.
		 * Concurrent calls for the same task share one poll.
		 *
		 * @param {number} taskId The title generation task ID
		 * @param {number} sessionId The session ID
		 * @return {Promise<string>} The generated title, rejects with TaskPollCancelledError when cancelled
		 */
		pollTitleGenerationTask(taskId, sessionId) {
			// a request that was pending during unmount must not start a poll that nothing can cancel anymore
			if (this.isUnmounted) {
				return Promise.reject(new TaskPollCancelledError('Title generation poll cancelled'))
			}
			const existingPoll = this.titlePolls.get(taskId)
			if (existingPoll) {
				return existingPoll.promise
			}
			const pollInterval = 2000
			const maxRetryDelay = 60000
			const poll = { sessionId, timerId: null, abortController: new AbortController(), promise: null, cancel: null }
			poll.promise = new Promise((resolve, reject) => {
				let settled = false
				let retryDelay = 5000
				const settle = (fn, value) => {
					if (settled) {
						return
					}
					settled = true
					clearTimeout(poll.timerId)
					if (this.titlePolls.get(taskId) === poll) {
						this.titlePolls.delete(taskId)
					}
					fn(value)
				}
				poll.cancel = () => {
					poll.abortController.abort()
					settle(reject, new TaskPollCancelledError('Title generation poll cancelled'))
				}
				// chain the requests with setTimeout so that they never overlap
				let scheduleNext = null
				const pollOnce = () => {
					axios.get(
						getChatURL('/check_title_generation'),
						{ params: { taskId, sessionId }, signal: poll.abortController.signal },
					).then(response => {
						const title = response.data?.result
						if (title) {
							settle(resolve, title)
						} else {
							settle(reject, new Error('No title generated', { cause: response.data }))
						}
						// second argument of then(): only request failures are retried,
						// not the rejection of a completed task without a title
					}, error => {
						if (isCancel(error)) {
							settle(reject, new TaskPollCancelledError('Title generation poll cancelled'))
							return
						}
						// Http::STATUS_EXPECTATION_FAILED (417): the task is still scheduled or running
						if (error.response?.status === 417) {
							console.debug('checkTitleGeneration, task is still scheduled or running')
							retryDelay = 5000
							scheduleNext(pollInterval)
							return
						}
						// network errors and server errors are retried with a backoff
						if (isTemporaryRequestError(error)) {
							console.warn('[assistant] title generation poll temporary failure, will retry in ' + retryDelay + 'ms', error)
							scheduleNext(retryDelay)
							retryDelay = Math.min(retryDelay * 2, maxRetryDelay)
							return
						}
						settle(reject, error)
					})
				}
				scheduleNext = (delay) => {
					if (!settled) {
						poll.timerId = setTimeout(pollOnce, delay)
					}
				}
				scheduleNext(pollInterval)
			})
			this.titlePolls.set(taskId, poll)
			return poll.promise
		},

		/**
		 * @param {number|null} sessionId Only cancel the polls of this session, all polls if null
		 */
		cancelTitlePolls(sessionId = null) {
			for (const poll of [...this.titlePolls.values()]) {
				if (sessionId === null || poll.sessionId === sessionId) {
					poll.cancel()
				}
			}
		},

		async onAgencyAnswer(confirm) {
			const session = this.active
			this.markAgencyAnswered()
			session.agencyAnswerInFlight = true
			try {
				if (!confirm && this.isAssignment) {
					await this.cancelAssignmentRun(this.active.id)
					return
				}
				// send accept/reject message
				const role = Roles.HUMAN
				const content = ''
				const timestamp = +new Date() / 1000 | 0

				if (this.active === null) {
					await this.newSession()
				}

				// this.messages.push({ role, content, timestamp })
				this.chatContent = ''
				this.scrollToLastMessage()
				await this.newMessage(role, content, timestamp, this.active.id, null, false, confirm)
			} finally {
				session.agencyAnswerInFlight = false
				// a check started while the answer was handled read the actions it answered
				session.agencyAnswerSeq = (session.agencyAnswerSeq ?? 0) + 1
			}
		},

		markAgencyAnswered() {
			this.active.agencyAnswered = true
			// counts the answers to cards of this session: a check started before one reads the actions it answered
			this.active.agencyAnswerSeq = (this.active.agencyAnswerSeq ?? 0) + 1
		},

		// the session object, also when another session is shown meanwhile;
		// the shown one first, as reloading the session list replaces the objects in it
		sessionById(sessionId) {
			if (this.active?.id === sessionId) {
				return this.active
			}
			return this.sessions?.find((session) => session.id === sessionId) ?? null
		},

		offerAgencyActionsAgain(sessionId) {
			const session = this.sessionById(sessionId)
			if (session) {
				session.agencyAnswered = false
			}
		},

		dropAgencyActions(sessionId) {
			const session = this.sessionById(sessionId)
			if (session) {
				session.sessionAgencyPendingActions = null
			}
			// a session that is not shown has no card that could have been meant
			if (this.active?.id === sessionId) {
				showError(t('assistant', 'There is nothing to confirm any more.'))
			}
		},

		async cancelAssignmentRun(sessionId) {
			try {
				const response = await axios.post(getChatURL(`/sessions/${sessionId}/cancel_run`))
				if (this.active?.id !== sessionId) {
					return
				}
				this.active.sessionAgencyPendingActions = null
				this.messages.push(response.data)
				this.scrollToLastMessage()
			} catch (error) {
				console.error('cancelAssignmentRun error:', error)
				const code = error?.response?.data?.error
				if (code === 'no_pending_actions') {
					// confirmed or cancelled elsewhere in the meantime
					this.dropAgencyActions(sessionId)
				} else if (code === 'session_already_thinking') {
					// the run goes on, answered elsewhere: a later session check shows the card again if that fails
					showError(t('assistant', 'This run cannot be cancelled while the Assistant is working on it.'))
				} else {
					showError(t('assistant', 'Error cancelling this run'))
					this.offerAgencyActionsAgain(sessionId)
				}
			}
		},

		async saveLastSelectedTaskType(taskType) {
			const req = {
				values: {
					last_task_type: taskType,
				},
			}
			const url = generateUrl('/apps/assistant/config')
			return axios.put(url, req)
		},

		openChatToCreateAssignment() {
			this.$emit('open-chat')
		},

		/**
		 * Open a new chat that starts with the output of a scheduled task run
		 *
		 * @param {object} message The assistant message of the scheduled task run
		 */
		async onChatAboutRun(message) {
			if (this.chatAboutMessageId !== null) {
				return
			}
			this.chatAboutMessageId = message.id
			try {
				const response = await axios.post(getChatURL(`/sessions/${message.session_id}/messages/${message.id}/new_session`))
				const sessionId = response.data.session.id
				if (this.isAssignment) {
					this.pendingChatSessionId = sessionId
					this.$emit('open-chat')
				} else {
					this.active = null
					await this.fetchSessionsAndRestoreLast(sessionId)
				}
			} catch (error) {
				console.error('onChatAboutRun error:', error)
				showError(error?.response?.data?.error ?? t('assistant', 'Error creating a new conversation'))
			} finally {
				this.chatAboutMessageId = null
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.container {
	display: flex;
	align-items: stretch;
	flex: 1 1 auto;
	width: 100%;
	height: 100%;
	min-height: 0;
	overflow: hidden;

	:deep(.app-navigation-new) {
		padding: 0;
	}

	.search-status {
		display: flex;
		align-items: center;
		gap: 8px;
		padding: 4px 8px;
		color: var(--color-text-maxcontrast);
	}

	.unloaded-sessions {
		display: flex;
		justify-content: center;
		align-items: center;
		gap: 1em;
		font-weight: bold;
		padding: 1em;
		height: 100%;
	}

	.deletion-mode-button {
		width: 100%;
	}

	.agent-folders {
		display: flex;
		flex-direction: column;
		gap: var(--default-grid-baseline);
		padding: var(--app-navigation-padding);
	}

	.deletion-mode-bar {
		display: flex;
		flex-direction: column;
		gap: var(--default-grid-baseline);
		padding: 0;

		&__first-line {
			display: flex;
			align-items: center;
			gap: var(--default-grid-baseline);

			:deep(button) {
				flex: 1 1 0;
			}
		}

		&__delete {
			width: 100%;
		}
	}

	:deep(.app-navigation) {
		--app-navigation-max-width: calc(100vw - (var(--app-navigation-padding) + 24px + var(--default-grid-baseline)));
		background-color: var(--color-primary-element-light);
		color: var(--color-primary-element-light-text);
		border-radius: var(--border-radius-large);
		flex: 0 0 auto;
		height: 100%;
		min-height: 0;
		overflow: visible;

		@media only screen and (max-width: 1024px) {
			position: relative !important;
		}

		.app-navigation-toggle-wrapper {
			margin-right: -49px !important;
			top: var(--default-grid-baseline);
		}
	}

	:deep(.app-navigation--closed) {
		.app-navigation-toggle-wrapper {
			margin-right: -33px !important;
		}
	}

	:deep(.app-navigation--closed ~ .session-area) {
		.session-area__chat-area, .session-area__input-area {
			padding-left: 0 !important;
		}
		.session-area__top-bar {
			padding-left: 36px !important;
		}
	}

	:deep(.app-navigation-list) {
		padding: var(--default-grid-baseline) !important;
		box-sizing: border-box;
		height: 100%;
		min-height: 0;
		overflow-y: auto;
		overflow-x: hidden;

		.app-navigation-input-confirm > form {
			align-items: center;
			height: var(--default-clickable-area);

			> button {
				scale: calc(36/44);
			}
		}

		.app-navigation-entry-wrapper .app-navigation-entry-link {
			.app-navigation-entry-icon {
				display: none;
			}
			.app-navigation-entry__name {
				margin-left: 16px;
			}
		}

		.app-navigation-entry {
			&-link {
				padding-right: 0.3em;
			}

			&.active {
				font-weight: bold;

				&:hover {
					background-color: var(--color-primary-element) !important;
				}
			}

			&:hover {
				background-color: var(--color-primary-element-light-hover);
			}

			.app-navigation-entry-button {
				border: none !important;
				padding-right: 0 !important;

				> span {
					font-size: 100% !important;
					padding-left: 0;
				}
			}

			.editingContainer {
				margin: 0 !important;
				width: 100% !important;
				padding-left: 24px;
			}
		}
	}

	:deep(.app-content-vue) {
		flex: 1 1 auto;
		height: 100%;
		min-height: 0;
		overflow-y: auto;
	}

	.session-area {
		display: flex;
		flex-direction: column;
		justify-content: space-between;
		min-width: 0;
		min-height: 0;

		&__top-bar {
			display: flex;
			justify-content: space-between;
			align-items: flex-start;
			gap: 4px;
			position: sticky;
			top: 0;
			min-height: calc(var(--default-clickable-area) + var(--default-grid-baseline) * 2);
			box-sizing: border-box;
			border-bottom: 1px solid var(--color-border);
			padding-left: 52px;
			padding-right: 0.5em;
			padding-top: var(--default-grid-baseline);
			padding-bottom: var(--default-grid-baseline);
			font-weight: bold;
			background-color: var(--color-main-background);

			&__main {
				margin-top: calc(var(--default-grid-baseline) * -1);
				display: flex;
				flex: 1;
				flex-direction: column;
				gap: 4px;
				min-width: 0;
			}

			&__title {
				width: 100%;
				overflow-x: auto;
				white-space: nowrap;
			}

			&__details {
				display: flex;
				flex-wrap: wrap;
				gap: 6px;
				font-size: 0.9em;
				font-weight: normal;
			}

			&__detail {
				border: 1px solid var(--color-border);
				border-radius: 999px;
				padding: 2px 10px;
				background-color: var(--color-background-hover);
				color: var(--color-text-maxcontrast);
				white-space: nowrap;
				max-width: 100%;
				overflow: hidden;
				text-overflow: ellipsis;
			}
		}

		&__chat-area {
			flex: 1;
			display: flex;
			flex-direction: column;
			min-height: 0;
			overflow-y: auto;
			padding: 1em;

			&__active-session__utility-button {
				display: flex;
				justify-content: center;
				padding: 1em;
			}
		}

		&__chat-area, &__input-area {
			padding-left: 1em;
		}

		&__disclaimer {
			align-self: center;
			color: var(--color-text-lighter);
			margin: 0.5em 0;
		}

		&__agency-confirmation {
			margin-left: 1em;
		}

		&__input-area {
			position: sticky;
			bottom: 0;
			flex-shrink: 0;
		}

	}
}
</style>

<style lang="scss">
// not scoped: Vue would add an attribute selector to the pseudo-element
::highlight(assistant-chat-search) {
	background-color: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);
}
</style>
