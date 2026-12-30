<!--
  - SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<li class="agency-action">
		<span class="agency-action__icon">
			<NcIconSvgWrapper :path="iconPath" />
		</span>
		<div class="agency-action__content">
			<div class="agency-action__header">
				<h4 class="agency-action__title">
					{{ action.name }}
				</h4>
				<NcButton v-if="expanded || hasMoreArguments || hasTruncatedValues"
					class="agency-action__toggle"
					variant="tertiary"
					size="small"
					alignment="center-reverse"
					:aria-expanded="expanded ? 'true' : 'false'"
					:aria-label="toggleLabel"
					@click="expanded = !expanded">
					{{ expanded ? t('assistant', 'Less') : t('assistant', 'More') }}
					<template #icon>
						<ChevronUpIcon v-if="expanded" :size="18" />
						<ChevronDownIcon v-else :size="18" />
					</template>
				</NcButton>
			</div>
			<div v-if="showFacts && facts.length > 0" class="agency-action__facts">
				<span v-for="fact in facts"
					:key="fact.id"
					class="agency-action__fact">
					<component :is="fact.icon" :size="18" />
					{{ fact.label }}
				</span>
			</div>
			<dl class="agency-action__params">
				<!-- the items the action touches, which name what the user confirms, and what it sends or sets -->
				<div v-for="row in rows"
					:key="row.key"
					class="agency-action__param">
					<dt>{{ row.name }}</dt>
					<dd>
						<div :ref="row.isLong ? 'longValues' : undefined"
							class="agency-action__value"
							:class="{ clamped: row.isLong && !expanded }">
							{{ row.value }}
						</div>
						<div v-if="row.hint" class="agency-action__hint">
							<span aria-hidden="true">{{ row.hint.text }}</span>
							<span class="hidden-visually">{{ row.hint.spoken }}</span>
						</div>
					</dd>
				</div>
				<!-- what else could change the decision -->
				<div v-for="(argValue, argName) in splitArguments.visible"
					:key="argName"
					class="agency-action__param">
					<dt>{{ getParamName(argName) }}</dt>
					<dd ref="longValues" :class="{ clamped: !expanded }">
						{{ getParamValue(argValue, argName) }}
					</dd>
				</div>
			</dl>
			<!-- a whole-content replacement is reviewed as a diff, not as raw text -->
			<AgencyContentDiff v-if="diffVisible"
				class="agency-action__diff"
				:rows="diff?.rows ?? []"
				:added="diff?.added ?? 0"
				:removed="diff?.removed ?? 0"
				:loading="diffLoading" />
			<dl v-if="expanded && hasMoreArguments" class="agency-action__params agency-action__params--more">
				<div v-for="(argValue, argName) in splitArguments.more"
					:key="argName"
					class="agency-action__param">
					<dt>{{ getParamName(argName) }}</dt>
					<dd>{{ getParamValue(argValue, argName) }}</dd>
				</div>
			</dl>
		</div>
	</li>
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

import ChevronDownIcon from 'vue-material-design-icons/ChevronDown.vue'
import ChevronUpIcon from 'vue-material-design-icons/ChevronUp.vue'

import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcButton from '@nextcloud/vue/components/NcButton'

import { getCanonicalLocale } from '@nextcloud/l10n'

import AgencyContentDiff from './AgencyContentDiff.vue'

import { splitArguments } from '../../agencyFacts.js'
import { describeActionFacts } from './agencyFactTexts.js'
import { getContentReplacement, buildContentDiff } from '../../utils/actionDiff.js'

// bounds the whole preview read (metadata + file fetches): past it the read
// aborts, the approval hold is released and the raw-content fallback shows
const DIFF_READ_TIMEOUT_MS = 15000

// an unchanged action keeps its card mounted across session polls, so the
// baseline it was diffed against is re-read on this cadence (the polls'):
// a file edited elsewhere while approval is pending stays visible in the diff
const DIFF_BASELINE_REFRESH_MS = 5000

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
	// TRANSLATORS Shown before the text of a comment on a Deck card
	comment: t('assistant', 'Comment'),
	// TRANSLATORS Shown before the title of a task (to-do) in a calendar
	task: t('assistant', 'Task'),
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
	// TRANSLATORS The time of day by which a task is due
	due_time: t('assistant', 'Due time'),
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

// arguments that hold a date; a text that only looks like one is shown as it is sent
const DATE_ARGUMENT = /(^|_)(date|at|expires)$/

// "2027-01-15", with or without a time behind it
const ISO_DATE = /^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::\d{2})?)?$/

export default {
	name: 'AgencyAction',

	components: {
		ChevronDownIcon,
		ChevronUpIcon,
		NcIconSvgWrapper,
		NcButton,
		AgencyContentDiff,
	},

	props: {
		action: {
			type: Object,
			required: true,
		},
		showFacts: {
			type: Boolean,
			default: false,
		},
	},

	emits: [
		// whether a content the confirmation shows is still being fetched:
		// a supported replacement under load must hold the approval back
		'review-loading',
	],

	data: () => {
		return {
			expanded: false,
			hasTruncatedValues: false,
			diff: null,
			diffLoading: false,
			diffBackgroundLoading: false,
			diffFailed: false,
			// no diff can be rendered for this content (too big, too many
			// rows): the raw fallback shown instead does not depend on the
			// baseline, so the re-reads have nothing left to update
			diffStatic: false,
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
				.filter(name => typeof name === 'string' && Object.hasOwn(this.action.args, name)
					// not set: listed among the rest instead
					&& this.action.args[name] !== null)
				// a replacement under diff review does not also show its raw content
				.filter(name => !(this.diffVisible && name === 'content'))
				.map(name => [name, this.action.args[name]]))
		},
		// a whole-content replacement (upload_file, update_page_content) is
		// reviewed as a diff instead of the raw replacement text
		contentReplacement() {
			return getContentReplacement(this.action)
		},
		diffVisible() {
			return this.contentReplacement !== null && (this.diffLoading || (this.diff !== null && !this.diffFailed))
		},
		// the labels and the highlighted arguments in the order they are read, each with a line below it
		// for what only describes it: the board and stack of a card, or who wrote a message
		rows() {
			const labels = { ...this.labels }
			const hints = {}
			if (labels.card && labels.board && labels.stack) {
				hints.card = {
					text: this.getLabelValue(labels.board) + ' › ' + this.getLabelValue(labels.stack),
					spoken: this.getSpokenLabels({ board: labels.board, stack: labels.stack }),
				}
				delete labels.board
				delete labels.stack
			}
			const written = ['comment', 'message'].find(name => labels[name])
			if (written && labels.author) {
				hints[written] = {
					text: this.getLabelValue(labels.author),
					spoken: this.getSpokenLabels({ author: labels.author }),
				}
				delete labels.author
			}
			const labelRows = Object.entries(labels).map(([name, value]) => ({
				key: 'label-' + name,
				name: this.getLabelName(name),
				value: this.getLabelValue(value),
				hint: hints[name],
				isLong: false,
			}))
			const highlightedRows = Object.entries(this.highlightedArguments).map(([name, value]) => ({
				key: 'highlighted-' + name,
				name: this.getHighlightName(name),
				value: this.getParamValue(value, name),
				isLong: true,
			}))
			// the new text goes right below the comment it replaces or answers
			const index = labels.comment ? Object.keys(labels).indexOf('comment') + 1 : labelRows.length
			return [...labelRows.slice(0, index), ...highlightedRows, ...labelRows.slice(index)]
		},
		// what could change the user's decision is always shown, the rest on request
		splitArguments() {
			const args = this.diffVisible
				? Object.fromEntries(Object.entries(this.action.args).filter(([name]) => name !== 'content'))
				: this.action.args
			return splitArguments(args, Object.keys(this.highlightedArguments), this.labels)
		},
		hasMoreArguments() {
			return Object.keys(this.splitArguments.more).length > 0
		},
		facts() {
			return describeActionFacts(this.action)
		},
		toggleLabel() {
			return this.expanded
				// TRANSLATORS Screen reader label of the button "Less", {action} is e.g. "Send an email"
				? t('assistant', 'Less about: {action}', { action: this.action.name }, undefined, { escape: false })
				// TRANSLATORS Screen reader label of the button "More", {action} is e.g. "Send an email"
				: t('assistant', 'More about: {action}', { action: this.action.name }, undefined, { escape: false })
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
			this.diffStatic = false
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
		getSpokenLabels(labels) {
			return Object.entries(labels)
				.map(([name, value]) => this.getLabelName(name) + ': ' + this.getLabelValue(value))
				.join(', ')
		},
		getHighlightName(argName) {
			if (argName === 'message' && this.labels?.comment) {
				// the author is only named for a comment that is answered
				return this.labels.author
					// TRANSLATORS Shown before the text of an answer to a comment
					? t('assistant', 'Reply')
					// TRANSLATORS Shown before the text a comment is changed to, below the text it has now
					: t('assistant', 'New text')
			}
			return Object.hasOwn(highlightNames, argName) ? highlightNames[argName] : this.getParamName(argName)
		},
		getLabelValue(value) {
			// quoted, so a comma inside a name is not read as two of them
			return Array.isArray(value) && value.length > 1 ? value.map(item => `"${item}"`).join(', ') : [value].flat()[0]
		},
		getParamValue(argValue, argName) {
			if (argValue === null) {
				// TRANSLATORS Shown instead of a value that the AI agent left out
				return t('assistant', 'Not set')
			}
			if (argValue === '' || (Array.isArray(argValue) && argValue.length === 0)) {
				// TRANSLATORS Shown instead of a value that is empty, e.g. a description without text
				return t('assistant', '(empty)')
			}
			return Array.isArray(argValue) ? argValue.map(this.formatValue).join(', ') : this.formatValue(DATE_ARGUMENT.test(argName) ? this.formatDate(argValue) : argValue)
		},
		formatValue(value) {
			return typeof value === 'object' && value !== null ? JSON.stringify(value) : String(value)
		},
		// a date in the user's language; anything else, also a day that does not exist, stays as it is
		formatDate(value) {
			const [, year, month, day, hour, minute] = (String(value).match(ISO_DATE) ?? []).map(Number)
			const date = new Date(year, month - 1, day, hour || 0, minute || 0)
			if (date.getMonth() !== month - 1 || date.getDate() !== day) {
				return value
			}
			const hasTime = !Number.isNaN(hour ?? NaN)
			return new Intl.DateTimeFormat(getCanonicalLocale(), { dateStyle: 'long', timeStyle: hasTime ? 'short' : undefined }).format(date)
		},
		// a background re-read of what the action would replace: it never
		// re-holds approval, and a failed one keeps the diff it would update.
		// Only one may be in flight: a tick that fires during a slow read
		// would otherwise supersede it and discard its late response
		refreshBaseline() {
			if (this.contentReplacement === null || this.diffLoading || this.diffBackgroundLoading || this.diffStatic) {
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
				if (oldContent === null) {
					this.diff = null
					this.diffStatic = true
					this.diffFailed = false
					return
				}
				this.diff = buildContentDiff(oldContent, replacement.newContent)
				if (this.diff === null) {
					// nothing renderable will ever come out of this content:
					// the raw fallback is static and the re-reads can stop
					this.diffStatic = true
				}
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
		updateTruncation() {
			// defer to the next frame to avoid "ResizeObserver loop" warnings
			window.requestAnimationFrame(() => {
				// while expanded nothing is cut, which says nothing about the collapsed state
				if (!this.expanded) {
					this.hasTruncatedValues = this.$refs.longValues?.some(el => el.scrollHeight > el.clientHeight) ?? false
				}
			})
		},
	},
}
</script>

<style lang="scss" scoped>
.agency-action {
	display: flex;
	gap: calc(var(--default-grid-baseline) * 3);
	padding: calc(var(--default-grid-baseline) * 4);
	border-top: 1px solid var(--color-border);

	&__icon {
		display: flex;
		align-items: center;
		justify-content: center;
		flex: none;
		width: var(--default-clickable-area);
		height: var(--default-clickable-area);
		border-radius: var(--border-radius-element);
		background-color: var(--color-primary-element-light);
		color: var(--color-primary-element-light-text);
	}

	&__content {
		flex: 1;
		min-width: 0;
		display: flex;
		flex-direction: column;
	}

	&__header {
		display: flex;
		align-items: flex-start;
		justify-content: space-between;
		gap: calc(var(--default-grid-baseline) * 2);
	}

	&__title {
		margin: 0;
		line-height: 24px;
		font-size: inherit;
		font-weight: bold;
		overflow-wrap: anywhere;
	}

	&__facts {
		display: flex;
		flex-wrap: wrap;
		gap: 0 calc(var(--default-grid-baseline) * 4);
		line-height: 20px;
		color: var(--color-text-maxcontrast);
		font-size: var(--font-size-small, 13px);
	}

	&__fact {
		display: inline-flex;
		align-items: center;
		gap: var(--default-grid-baseline);
	}

	// lists of terms have a look of their own in Nextcloud, which is reset here and below
	&__params {
		margin: calc(var(--default-grid-baseline) * 3) 0 0;
		padding: 0;
		display: flex;
		flex-direction: column;
		gap: calc(var(--default-grid-baseline) * 1.5);
		line-height: 20px;

		&:empty {
			display: none;
		}

		&--more {
			padding: calc(var(--default-grid-baseline) * 2);
			border-radius: var(--border-radius-element);
			background-color: var(--color-background-dark);
			font-size: var(--font-size-small, 13px);
			animation: agency-action-unfold var(--animation-quick, 100ms) ease-out;
		}
	}

	&__param {
		display: flex;
		flex-wrap: wrap;
		gap: 0 calc(var(--default-grid-baseline) * 2);

		dt {
			flex: 0 0 110px;
			width: auto;
			padding: 0;
			white-space: normal;
			text-align: start;
			font-weight: normal;
			color: var(--color-text-maxcontrast);
			overflow-wrap: anywhere;
		}

		dd {
			flex: 1 1 160px;
			min-width: 0;
			margin: 0;
			padding: 0;
			white-space: pre-wrap;
			overflow-wrap: anywhere;
		}

		.clamped {
			// a long text, like the body of an email, stays short on the card, with its line breaks
			// collapsed so the three lines hold text rather than blank ones; "More" shows it all
			white-space: normal;
			display: -webkit-box;
			-webkit-line-clamp: 3;
			-webkit-box-orient: vertical;
			overflow: hidden;
		}
	}

	&__hint {
		font-size: var(--font-size-small, 13px);
		line-height: 18px;
		color: var(--color-text-maxcontrast);
	}

	&__diff {
		margin-block-start: calc(var(--default-grid-baseline) * 3);
	}

	&__toggle {
		flex: none;
		// line the text and icon up with the title and with the buttons below
		margin-block-start: -2px;
		margin-inline-end: calc(var(--default-grid-baseline) * -2);
		// not covered by the sticky footer of the card when it gets the focus
		scroll-margin-block-end: 120px;
	}
}

@keyframes agency-action-unfold {
	from {
		opacity: 0;
		transform: translateY(-4px);
	}
}

@media (prefers-reduced-motion: reduce) {
	.agency-action__params--more {
		animation: none;
	}
}
</style>
