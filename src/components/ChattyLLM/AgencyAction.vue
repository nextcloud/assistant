<!--
  - SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="agency-action">
		<div class="action-title">
			<NcIconSvgWrapper :path="iconPath" :name="action.name" />
			<strong>
				{{ action.name }}
			</strong>
		</div>
		<!-- wrap rather than being cut: they name what the user confirms -->
		<span v-for="(value, name) in labels"
			:key="'label-' + name"
			class="label">
			<strong>{{ getLabelName(name) }}:</strong> {{ getLabelValue(value) }}
		</span>
		<!-- what the action sends or sets, in full up to a few lines -->
		<span v-for="(argValue, argName) in highlightedArguments"
			ref="highlighted"
			:key="'highlighted-' + argName"
			class="highlighted">
			<strong>{{ getHighlightName(argName) }}:</strong> {{ getParamValue(argValue) }}
		</span>
		<!-- a whole-content replacement is reviewed as a diff, not as raw text -->
		<AgencyContentDiff v-if="diffVisible"
			:rows="diff?.rows ?? []"
			:added="diff?.added ?? 0"
			:removed="diff?.removed ?? 0"
			:loading="diffLoading" />
		<span v-for="(argValue, argName) in previewArguments"
			ref="params"
			:key="argName"
			class="param"
			:title="getParamText(argName, argValue)">
			<strong>{{ getParamName(argName) }}:</strong> {{ getParamValue(argValue) }}
		</span>
		<span v-if="hiddenArgsCount > 0" class="hidden-params">
			{{ hiddenArgsText }}
		</span>
		<NcButton v-if="needsDetails"
			class="details"
			@click="detailsOpen = true">
			{{ t('assistant', 'Details') }}
			<template #icon>
				<ArrowExpandIcon />
			</template>
		</NcButton>
		<NcDialog v-model:open="detailsOpen"
			:name="action.name"
			size="normal">
			<div v-if="isGrouped" class="details-labels">
				<p v-for="(value, name) in labels"
					:key="'label-' + name"
					class="details-param">
					<strong>{{ getLabelName(name) }}:</strong> {{ getLabelValue(value) }}
				</p>
				<p v-for="(argValue, argName) in highlightedArguments"
					:key="'highlighted-' + argName"
					class="details-param">
					<strong>{{ getHighlightName(argName) }}:</strong> {{ getParamValue(argValue) }}
				</p>
			</div>
			<!-- what else the action is called with: set apart from the labels and highlights, also
				for screen readers, which do not see the visual separation -->
			<div :class="{ 'details-arguments': isGrouped }"
				:role="isGrouped ? 'group' : undefined"
				:aria-label="isGrouped ? t('assistant', 'Parameters') : undefined">
				<AgencyContentDiff v-if="diffVisible"
					:rows="diff?.rows ?? []"
					:added="diff?.added ?? 0"
					:removed="diff?.removed ?? 0"
					:loading="diffLoading" />
				<p v-for="(argValue, argName) in restArguments"
					:key="argName"
					class="details-param">
					<strong>{{ getParamName(argName) }}:</strong> {{ getParamValue(argValue) }}
				</p>
			</div>
			<template #actions>
				<NcButton variant="tertiary"
					@click="detailsOpen = false">
					{{ t('assistant', 'Close') }}
				</NcButton>
			</template>
		</NcDialog>
	</div>
</template>

<script>
import {
	mdiAccountCog,
	mdiAccountGroup,
	mdiAccountPlus,
	mdiAccountRemove,
	mdiBookmarkCheck,
	mdiBookmarkPlus,
	mdiBookmarkRemove,
	mdiCalendarCheck,
	mdiCalendarPlus,
	mdiCardPlus,
	mdiChatPlus,
	mdiCog,
	mdiCommentPlus,
	mdiContentCopy,
	mdiDelete,
	mdiEmailPlus,
	mdiFileMove,
	mdiFolderPlus,
	mdiFormTextbox,
	mdiLockOpen,
	mdiSend,
	mdiShareVariant,
	mdiTools,
	mdiUpload,
} from '@mdi/js'
import ArrowExpandIcon from 'vue-material-design-icons/ArrowExpand.vue'

import AgencyContentDiff from './AgencyContentDiff.vue'

import { getContentReplacement, buildContentDiff } from '../../utils/actionDiff.js'

import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'

const maxDisplayedArgs = 3

// icon names sent by the backend (ChattyLLMController)
// mapped to the closest existing icons in @mdi/js
const actionIcons = {
	AccountGroup: mdiAccountGroup,
	AccountGroupEdit: mdiAccountCog,
	AccountGroupPlus: mdiAccountPlus,
	AccountGroupRemove: mdiAccountRemove,
	AccountPlus: mdiAccountPlus,
	AccountRemove: mdiAccountRemove,
	AccountShare: mdiAccountGroup,
	BookmarkEdit: mdiBookmarkCheck,
	BookmarkPlus: mdiBookmarkPlus,
	BookmarkRemove: mdiBookmarkRemove,
	CalendarCheck: mdiCalendarCheck,
	CalendarPlus: mdiCalendarPlus,
	CardPlus: mdiCardPlus,
	ChatPlus: mdiChatPlus,
	Cog: mdiCog,
	CommentPlus: mdiCommentPlus,
	Delete: mdiDelete,
	EmailPlus: mdiEmailPlus,
	FileCopy: mdiContentCopy,
	FileMove: mdiFileMove,
	FolderPlus: mdiFolderPlus,
	FormTextbox: mdiFormTextbox,
	LockOpen: mdiLockOpen,
	Send: mdiSend,
	ShareVariant: mdiShareVariant,
	Upload: mdiUpload,
	Tools: mdiTools,
}

// The names of what a confirmed action touches, shown as "Card: Fix login page". The keys are the names
// Context Agent sends its labels under (LABEL_FIELDS there), and never change.
const labelNames = {
	// TRANSLATORS Shown before the name of a board of the Deck app (kanban)
	board: t('assistant', 'Board'),
	// TRANSLATORS Shown before the name of a list of cards on a Deck board, e.g. "To do"
	stack: t('assistant', 'Stack'),
	// TRANSLATORS Shown before the name of a card on a Deck board
	card: t('assistant', 'Card'),
	// TRANSLATORS Shown before the name of the Deck list a card is moved to
	target_stack: t('assistant', 'Target stack'),
	// TRANSLATORS Shown before the name of a colored tag on a Deck card, e.g. "Urgent"
	card_label: t('assistant', 'Label'),
	user: t('assistant', 'User'),
	// TRANSLATORS Shown before the name of a table of the Tables app (rows and columns of data)
	table: t('assistant', 'Table'),
	// TRANSLATORS Shown before the name of a column of a table in the Tables app
	column: t('assistant', 'Column'),
	// TRANSLATORS Shown before the number of a row of a table in the Tables app
	row: t('assistant', 'Row'),
	// TRANSLATORS Shown before the name of a collective (shared knowledge base) of the Collectives app
	collective: t('assistant', 'Collective'),
	page: t('assistant', 'Page'),
	// TRANSLATORS Shown before the name of the page a new page is created under
	parent_page: t('assistant', 'Parent page'),
	// TRANSLATORS Shown before the name of the page a page is moved under
	target_page: t('assistant', 'Target parent page'),
	form: t('assistant', 'Form'),
	bookmark: t('assistant', 'Bookmark'),
	folder: t('assistant', 'Folder'),
	// TRANSLATORS Shown before the name of the bookmark folders a bookmark is moved to
	target_folders: t('assistant', 'Target folders'),
	recipe: t('assistant', 'Recipe'),
	file: t('assistant', 'File'),
	// TRANSLATORS Followed by who a file is shared with
	shared_with: t('assistant', 'Shared with'),
	public_link: t('assistant', 'Public link'),
	team: t('assistant', 'Team'),
	// TRANSLATORS Shown before the name of a member of a team
	member: t('assistant', 'Member'),
	// TRANSLATORS Shown before the name of the address an email is sent from
	sender: t('assistant', 'Sender'),
	recipients: t('assistant', 'Recipients'),
	scheduled_task: t('assistant', 'Scheduled task'),
	project: t('assistant', 'Project'),
	// TRANSLATORS Shown before the name of the person a work package is assigned to
	assignee: t('assistant', 'Assignee'),
	conversation: t('assistant', 'Conversation'),
	// TRANSLATORS Shown before the name of who wrote a chat message
	author: t('assistant', 'Author'),
	message: t('assistant', 'Message'),
	// TRANSLATORS Shown before the name of a poll in a Talk conversation
	poll: t('assistant', 'Poll'),
	// TRANSLATORS The answers chosen in a poll
	options: t('assistant', 'Options'),
	// TRANSLATORS Shown before the name of a support ticket of the Zammad helpdesk
	ticket: t('assistant', 'Ticket'),
	ticket_number: t('assistant', 'Ticket number'),
}

// The names of the arguments Context Agent highlights, what an action sends or sets, shown as
// "Subject: Q1 budget review". They are the tools' parameter names (see highlight= there); a
// name not listed here is shown the way the other arguments are.
const highlightNames = {
	// TRANSLATORS The subject line of an email
	subject: t('assistant', 'Subject'),
	// TRANSLATORS The text of an email
	body: t('assistant', 'Body'),
	// TRANSLATORS Shown before a title that an item gets, e.g. the new title of a card or page
	title: t('assistant', 'Title'),
	description: t('assistant', 'Description'),
	// TRANSLATORS The date by which a task or card is due
	due_date: t('assistant', 'Due date'),
	start_date: t('assistant', 'Start date'),
	// TRANSLATORS A chat message or comment that is sent
	message: t('assistant', 'Message'),
	// TRANSLATORS An emoji reaction added to a chat message
	reaction: t('assistant', 'Reaction'),
	// TRANSLATORS The instructions a Scheduled Task runs with
	prompt: t('assistant', 'Prompt'),
	// TRANSLATORS The new name of a team
	name: t('assistant', 'Name'),
}

// bounds the whole preview read (metadata + file fetches): past it the read
// aborts, the approval hold is released and the raw-content fallback shows
const DIFF_READ_TIMEOUT_MS = 15000

// an unchanged action keeps its card mounted across session polls, so the
// baseline it was diffed against is re-read on this cadence (the polls'):
// a file edited elsewhere while approval is pending stays visible in the diff
const DIFF_BASELINE_REFRESH_MS = 5000

export default {
	name: 'AgencyAction',

	components: {
		NcIconSvgWrapper,
		NcButton,
		NcDialog,
		ArrowExpandIcon,
		AgencyContentDiff,
	},

	props: {
		action: {
			type: Object,
			required: true,
		},
	},

	emits: [
		// whether a content the confirmation shows is still being fetched:
		// a supported replacement under load must hold the approval back
		'review-loading',
	],

	data: () => {
		return {
			detailsOpen: false,
			hasTruncatedParams: false,
			diff: null,
			diffLoading: false,
			diffBackgroundLoading: false,
			diffFailed: false,
		}
	},

	computed: {
		iconPath() {
			const name = this.action.icon ?? 'Tools'
			// hasOwn avoids inherited properties like 'constructor' or 'toString'
			// resolving to a function instead of falling back to mdiTools
			return Object.hasOwn(actionIcons, name) ? actionIcons[name] : mdiTools
		},
		// labels name the items the action touches, looked up by the backend by the ids among the
		// arguments, as a map from a fixed set of names (card, board, ...) to what the items are called,
		// or to a list of them when there are several; older backends send none
		labels() {
			const labels = this.action.labels
			if (labels === null || typeof labels !== 'object' || Array.isArray(labels)) {
				return null
			}
			// a blank name names nothing, and would hide the plain preview for it
			const isText = (text) => typeof text === 'string' && text.trim() !== ''
			const entries = Object.entries(labels).filter(([, value]) => Array.isArray(value)
				? value.length > 0 && value.every(isText)
				: isText(value))
			return entries.length > 0 ? Object.fromEntries(entries) : null
		},
		// the arguments the tool marks as what the action sends or sets, like the subject and body of
		// an email; shown as the action has them, so they need no lookup (older backends send none)
		highlightedArguments() {
			const names = Array.isArray(this.action.highlighted) ? this.action.highlighted : []
			return Object.fromEntries(names
				.filter(name => typeof name === 'string' && Object.hasOwn(this.action.args, name))
				.map(name => [name, this.action.args[name]]))
		},
		// labels and highlights replace the plain preview; without either the card looks as it always did
		isGrouped() {
			return this.labels !== null || Object.keys(this.highlightedArguments).length > 0
		},
		// a whole-content replacement (upload_file, update_page_content) is
		// reviewed as a diff instead of the raw replacement text
		contentReplacement() {
			return getContentReplacement(this.action)
		},
		diffVisible() {
			return this.contentReplacement !== null && (this.diffLoading || (this.diff !== null && !this.diffFailed))
		},
		previewArguments() {
			if (this.isGrouped) {
				return {}
			}
			return Object.fromEntries(Object.entries(this.action.args)
				.filter(([argName]) => !(this.diffVisible && argName === 'content'))
				.slice(0, maxDisplayedArgs))
		},
		restArguments() {
			return Object.fromEntries(Object.entries(this.action.args)
				.filter(([argName]) => !Object.hasOwn(this.highlightedArguments, argName))
				.filter(([argName]) => !(this.diffVisible && argName === 'content')))
		},
		shownArgsCount() {
			return Object.keys(this.previewArguments).length + Object.keys(this.highlightedArguments).length
				+ (this.diffVisible ? 1 : 0)
		},
		hiddenArgsCount() {
			return Object.keys(this.action.args).length - this.shownArgsCount
		},
		hiddenArgsText() {
			// with nothing listed there is nothing for them to be "more" than
			return this.shownArgsCount === 0
				? this.n('assistant', '%n parameter', '%n parameters', this.hiddenArgsCount)
				: this.n('assistant', '+%n more parameter', '+%n more parameters', this.hiddenArgsCount)
		},
		needsDetails() {
			return this.hiddenArgsCount > 0 || this.hasTruncatedParams
		},
	},

	watch: {
		// another action on the same card needs its own read
		contentReplacement(replacement, previous) {
			if (replacement === previous) {
				return
			}
			this.diffAbortController?.abort()
			this.diffAbortController = undefined
			this.diff = null
			this.diffFailed = false
			this.loadDiff()
		},
	},

	mounted() {
		// the observer callback also runs once right after observe(), which covers the initial render
		this.resizeObserver = new ResizeObserver(this.updateTruncation)
		this.resizeObserver.observe(this.$el)
		this.loadDiff()
		this.baselineRefreshTimer = window.setInterval(this.refreshBaseline, DIFF_BASELINE_REFRESH_MS)
	},

	beforeUnmount() {
		this.resizeObserver?.disconnect()
		window.clearInterval(this.baselineRefreshTimer)
		this.diffAbortController?.abort()
		if (this.diffLoading) {
			// the load's rejection resolves after the unmount, so its
			// review-loading event would never be delivered: release the
			// approval hold synchronously
			this.$emit('review-loading', false)
		}
	},

	methods: {
		getParamName(argName) {
			return argName.replace(/_/g, ' ').replace(/(^|\s)\S/g, (char) => char.toUpperCase())
		},
		getLabelName(name) {
			// a name added in Context Agent after this version is still shown, the way arguments are
			return Object.hasOwn(labelNames, name) ? labelNames[name] : this.getParamName(name)
		},
		getHighlightName(argName) {
			return Object.hasOwn(highlightNames, argName) ? highlightNames[argName] : this.getParamName(argName)
		},
		getLabelValue(value) {
			// quoted, so a comma inside a name is not read as two of them
			return Array.isArray(value) ? value.map(item => `"${item}"`).join(', ') : value
		},
		getParamValue(argValue) {
			return Array.isArray(argValue) ? argValue.map(this.formatValue).join(', ') : this.formatValue(argValue)
		},
		formatValue(value) {
			return typeof value === 'object' && value !== null ? JSON.stringify(value) : String(value)
		},
		getParamText(argName, argValue) {
			return this.getParamName(argName) + ': ' + this.getParamValue(argValue)
		},
		updateTruncation() {
			// defer to the next frame to avoid "ResizeObserver loop" warnings
			window.requestAnimationFrame(() => {
				this.hasTruncatedParams = (this.$refs.params?.some(el => el.scrollWidth > el.clientWidth) ?? false)
					|| (this.$refs.highlighted?.some(el => el.scrollHeight > el.clientHeight) ?? false)
			})
		},
		// a background re-read of what the action would replace: it never
		// re-holds approval, and a failed one keeps the diff it would update.
		// Only one may be in flight: a tick that fires during a slow read
		// would otherwise supersede it and discard its late response
		refreshBaseline() {
			if (this.contentReplacement === null || this.diffLoading || this.diffBackgroundLoading) {
				return
			}
			this.loadDiff(true)
		},
		async loadDiff(background = false) {
			const replacement = this.contentReplacement
			if (replacement === null) {
				if (this.diffLoading) {
					this.diffLoading = false
					this.$emit('review-loading', false)
				}
				return
			}
			// a later load supersedes a pending one: its late settle must not
			// release the fresh hold, flag a failure or overwrite the new diff
			const controller = new AbortController()
			this.diffAbortController = controller
			let timedOut = false
			// a read that never settles must still release the approval hold:
			// the timeout bounds the whole fetch, not each axios call in it
			const timeoutId = window.setTimeout(() => {
				timedOut = true
				controller.abort()
			}, DIFF_READ_TIMEOUT_MS)
			if (!background) {
				this.diffLoading = true
				this.$emit('review-loading', true)
			} else {
				this.diffBackgroundLoading = true
			}
			try {
				const oldContent = await replacement.fetchOldContent(controller.signal)
				if (controller !== this.diffAbortController) {
					return
				}
				this.diff = buildContentDiff(oldContent, replacement.newContent)
				// a baseline that reads again after a failed fetch shows its diff
				this.diffFailed = false
			} catch {
				// an aborted read is the card unmounting, not a failed one; a
				// background read that fails keeps the previous baseline
				if (!background && controller === this.diffAbortController && (timedOut || !controller.signal.aborted)) {
					this.diffFailed = true
				}
			} finally {
				window.clearTimeout(timeoutId)
				if (background) {
					// the flag belongs to the read that just settled: clear it
					// even when a foreground load superseded it, or the next
					// refresh ticks would stay blocked forever
					this.diffBackgroundLoading = false
				} else if (controller === this.diffAbortController) {
					this.diffLoading = false
					this.$emit('review-loading', false)
				}
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.agency-action {
	display: flex;
	flex-direction: column;
	align-items: start;
	gap: 4px;

	border-radius: var(--border-radius-large);
	background-color: var(--color-primary-element-light-hover);
	padding: 8px;

	.action-title {
		display: flex;
		align-items: center;
		gap: 4px;
	}

	.param {
		white-space: nowrap;
		text-overflow: ellipsis;
		width: 100%;
		overflow: hidden;
	}

	.label {
		overflow-wrap: anywhere;
	}

	.highlighted {
		width: 100%;
		overflow-wrap: anywhere;
		// a long text, like the body of an email, stays short on the card, with its line breaks
		// collapsed so the three lines hold text rather than blank ones; the details have it all
		display: -webkit-box;
		-webkit-line-clamp: 3;
		-webkit-box-orient: vertical;
		overflow: hidden;
	}

	.hidden-params {
		color: var(--color-text-maxcontrast);
	}

	.details {
		align-self: center;
	}
}

.details-param {
	margin-bottom: 8px;
	white-space: pre-wrap;
	overflow-wrap: anywhere;
}

.details-labels {
	margin-bottom: 24px;
}

.details-arguments {
	font-size: var(--font-size-small, 13px);
	color: var(--color-text-maxcontrast);
}
</style>
