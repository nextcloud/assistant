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
		<span v-for="(argValue, argName) in previewArguments"
			ref="params"
			:key="argName"
			class="param"
			:title="getParamText(argName, argValue)">
			<strong>{{ getParamName(argName) }}:</strong> {{ getParamValue(argValue) }}
		</span>
		<span v-if="hiddenArgsCount > 0" class="hidden-params">
			{{ n('assistant', '+%n more parameter', '+%n more parameters', hiddenArgsCount) }}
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
			<p v-for="(argValue, argName) in action.args"
				:key="argName"
				class="details-param">
				<strong>{{ getParamName(argName) }}:</strong> {{ getParamValue(argValue) }}
			</p>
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
			detailsOpen: false,
			hasTruncatedParams: false,
		}
	},

	computed: {
		iconPath() {
			const name = this.action.icon ?? 'Tools'
			// hasOwn avoids inherited properties like 'constructor' or 'toString'
			// resolving to a function instead of falling back to mdiTools
			return Object.hasOwn(actionIcons, name) ? actionIcons[name] : mdiTools
		},
		hiddenArgsCount() {
			return Math.max(0, Object.keys(this.action.args).length - maxDisplayedArgs)
		},
		needsDetails() {
			return this.hiddenArgsCount > 0 || this.hasTruncatedParams
		},
		previewArguments() {
			return Object.fromEntries(Object.entries(this.action.args).slice(0, maxDisplayedArgs))
		},
	},

	mounted() {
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
</style>
