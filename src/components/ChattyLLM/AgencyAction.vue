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
			<div v-if="labels" class="details-labels">
				<p v-for="(value, name) in labels"
					:key="'label-' + name"
					class="details-param details-label">
					<strong>{{ getLabelName(name) }}:</strong> {{ getLabelValue(value) }}
				</p>
			</div>
			<!-- what the action is actually called with: set apart from the labels, which only name it,
				also for screen readers, which do not see the visual separation -->
			<div :class="{ 'details-arguments': labels }"
				:role="labels ? 'group' : undefined"
				:aria-label="labels ? t('assistant', 'Parameters') : undefined">
				<p v-for="(argValue, argName) in action.args"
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
import ArrowExpandIcon from 'vue-material-design-icons/ArrowExpand.vue'

import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'

const maxDisplayedArgs = 3

// TRANSLATORS the names of what a confirmed action touches, shown as "Card: Fix login page"
// The keys are the names Context Agent sends its labels under (LABEL_FIELDS there), and never change
const labelNames = {
	board: t('assistant', 'Board'),
	stack: t('assistant', 'Stack'),
	card: t('assistant', 'Card'),
	target_stack: t('assistant', 'Target stack'),
	card_label: t('assistant', 'Label'),
	user: t('assistant', 'User'),
	table: t('assistant', 'Table'),
	column: t('assistant', 'Column'),
	row: t('assistant', 'Row'),
	collective: t('assistant', 'Collective'),
	page: t('assistant', 'Page'),
	parent_page: t('assistant', 'Parent page'),
	target_page: t('assistant', 'Target parent page'),
	form: t('assistant', 'Form'),
	bookmark: t('assistant', 'Bookmark'),
	folder: t('assistant', 'Folder'),
	target_folders: t('assistant', 'Target folders'),
	recipe: t('assistant', 'Recipe'),
	file: t('assistant', 'File'),
	shared_with: t('assistant', 'Shared with'),
	public_link: t('assistant', 'Public link'),
	team: t('assistant', 'Team'),
	member: t('assistant', 'Member'),
	sender: t('assistant', 'Sender'),
	recipients: t('assistant', 'Recipients'),
	scheduled_task: t('assistant', 'Scheduled task'),
	project: t('assistant', 'Project'),
	assignee: t('assistant', 'Assignee'),
	conversation: t('assistant', 'Conversation'),
	author: t('assistant', 'Author'),
	message: t('assistant', 'Message'),
	poll: t('assistant', 'Poll'),
	options: t('assistant', 'Options'),
	ticket: t('assistant', 'Ticket'),
	ticket_number: t('assistant', 'Ticket number'),
}

export default {
	name: 'AgencyAction',

	components: {
		NcIconSvgWrapper,
		NcButton,
		NcDialog,
		ArrowExpandIcon,
	},

	props: {
		action: {
			type: Object,
			required: true,
		},
	},

	data: () => {
		return {
			iconPath: null,
			detailsOpen: false,
			hasTruncatedParams: false,
		}
	},

	computed: {
		// labels name the items the action touches, looked up by the backend by the ids among the
		// arguments, as a map from a fixed set of names (card, board, ...) to what the items are called,
		// or to a list of them when there are several; older backends send none
		labels() {
			const labels = this.action.labels
			if (labels === null || typeof labels !== 'object' || Array.isArray(labels)) {
				return null
			}
			const entries = Object.entries(labels).filter(([, value]) => Array.isArray(value)
				? value.length > 0 && value.every(item => typeof item === 'string')
				: typeof value === 'string' && value !== '')
			return entries.length > 0 ? Object.fromEntries(entries) : null
		},
		previewArguments() {
			// with labels the card names what the action touches and leaves every argument to the
			// details, so the two are never read as one list
			if (this.labels) {
				return {}
			}
			return Object.fromEntries(Object.entries(this.action.args).slice(0, maxDisplayedArgs))
		},
		hiddenArgsCount() {
			return Object.keys(this.action.args).length - Object.keys(this.previewArguments).length
		},
		hiddenArgsText() {
			// with nothing listed there is nothing for them to be "more" than
			return Object.keys(this.previewArguments).length === 0
				? this.n('assistant', '%n parameter', '%n parameters', this.hiddenArgsCount)
				: this.n('assistant', '+%n more parameter', '+%n more parameters', this.hiddenArgsCount)
		},
		needsDetails() {
			return this.hiddenArgsCount > 0 || this.hasTruncatedParams
		},
	},

	mounted() {
		this.getIcon()
		// the observer callback also runs once right after observe(), which covers the initial render
		this.resizeObserver = new ResizeObserver(this.updateTruncation)
		this.resizeObserver.observe(this.$el)
	},

	beforeUnmount() {
		this.resizeObserver?.disconnect()
	},

	methods: {
		getParamName(argName) {
			return argName.replace(/_/g, ' ').replace(/(^|\s)\S/g, (char) => char.toUpperCase())
		},
		getLabelName(name) {
			// a name added in Context Agent after this version is still shown, the way arguments are
			return labelNames[name] ?? this.getParamName(name)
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
				this.hasTruncatedParams = this.$refs.params?.some(el => el.scrollWidth > el.clientWidth) ?? false
			})
		},
		async getIcon() {
			const { ['mdi' + (this.action.icon ?? 'Tools')]: icon } = await import('@mdi/js')
			this.iconPath = icon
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
		font-weight: bold;
		overflow-wrap: anywhere;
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

.details-label {
	font-weight: bold;
}

.details-labels {
	margin-bottom: 24px;
}

.details-arguments {
	font-size: var(--font-size-small, 13px);
	color: var(--color-text-maxcontrast);
}
</style>
