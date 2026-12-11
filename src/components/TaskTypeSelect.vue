<!--
  - SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div ref="taskTypeSelect"
		class="task-type-select">
		<template v-for="variants in buttonTypesByInlineStatus.inline">
			<NcActions v-if="hasSubMenu(variants)"
				:key="variants.id"
				:force-menu="true"
				menu-name=" "
				:container="$refs.taskTypeSelect"
				:primary="isCategorySelected(variants)"
				:class="{ categoryWithSubSelected: useModernStyle && isCategorySelected(variants) }"
				@click="onMenuCategorySelected(variants)"
				@open="onMenuOpenChange(variants.id, true)"
				@close="onMenuOpenChange(variants.id, false)">
				<NcActionButton v-for="t in variants.tasks"
					:key="t.id"
					:disabled="selectedTask(t)"
					:title="taskTypeTitle(t)"
					:close-after-click="true"
					@click="onTaskSelected(t)">
					<template #icon>
						<div style="width: 16px" />
					</template>
					{{ taskTypeLabel(t) }}
				</NcActionButton>
				<template #icon>
					<component :is="variants.icon" class="menu-trigger-icon" />
					<span class="menu-trigger-label">{{ variants.text }}</span>
					<ChevronUpIcon v-if="isMenuOpen(variants.id)" class="menu-trigger-icon" />
					<ChevronDownIcon v-else class="menu-trigger-icon" />
				</template>
			</NcActions>
			<NcButton v-else
				:key="variants.id + '-button'"
				:variant="isCategorySelected(variants) ? 'primary' : 'secondary'"
				:class="{ categorySelected: useModernStyle && isCategorySelected(variants) }"
				:title="variants.text"
				:data-category="variants.id"
				@click="onMenuCategorySelected(variants)">
				<template #icon>
					<component :is="variants.icon" />
				</template>
				{{ variants.text }}
			</NcButton>
		</template>
		<NcActions
			:force-menu="true"
			:container="$refs.taskTypeSelect"
			@close="categorySubmenu = null">
			<template v-if="!categorySubMenuTaskType">
				<NcActionButton v-for="variant in buttonTypesByInlineStatus.overflow"
					:key="variant.id"
					:is-menu="variant.tasks.length > 1 || variant.id === 'other'"
					:title="variant.text"
					@click="onMenuCategorySelected(variant)">
					<template #icon>
						<component :is="variant.icon" />
					</template>
					{{ variant.text }}
				</NcActionButton>
			</template>
			<template v-else>
				<NcActionButton v-for="t in categorySubMenuTaskType.tasks"
					:key="t.id"
					:disabled="selectedTask(t)"
					:title="taskTypeTitle(t)"
					:close-after-click="true"
					@click="onTaskSelected(t)">
					<template #icon>
						<div style="width: 16px" />
					</template>
					{{ taskTypeLabel(t) }}
				</NcActionButton>
			</template>
		</NcActions>
	</div>
</template>

<script>
import MessageOutlineIcon from 'vue-material-design-icons/MessageOutline.vue'
import DotsHorizontalIcon from 'vue-material-design-icons/DotsHorizontal.vue'
import TextLongIcon from 'vue-material-design-icons/TextLong.vue'
import ImageOutlineIcon from 'vue-material-design-icons/ImageOutline.vue'
import WebIcon from 'vue-material-design-icons/Web.vue'
import FileIcon from 'vue-material-design-icons/File.vue'
import TimerOutlineIcon from 'vue-material-design-icons/TimerOutline.vue'
import ChevronUpIcon from 'vue-material-design-icons/ChevronUp.vue'
import ChevronDownIcon from 'vue-material-design-icons/ChevronDown.vue'

import ContentPasteSearchIcon from './icons/ContentPasteSearch.vue'
import WaveformIcon from './icons/WaveForm.vue'

import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcAssistantButton from '@nextcloud/vue/components/NcAssistantButton'

import { loadState } from '@nextcloud/initial-state'

export default {
	name: 'TaskTypeSelect',

	components: {
		NcActions,
		NcActionButton,
		MessageOutlineIcon,
		NcButton,
		NcAssistantButton,
		ChevronUpIcon,
		ChevronDownIcon,
	},

	props: {
		modelValue: {
			type: [String, null],
			default: null,
		},
		options: {
			type: Array,
			required: true,
		},
		/**
		 * Number of inline elements
		 * All elements are inline if this prop is null
		 */
		inline: {
			type: [Number, null],
			default: null,
		},
	},

	emits: [
		'update:model-value',
	],

	data() {
		return {
			categorySubmenu: null,
			openMenuId: null,
			useModernStyle: loadState('assistant', 'use-modern-style', false),
		}
	},

	computed: {
		onlyInline() {
			return this.inline === null
		},
		buttonTypes() {
			const taskTypes = {}
			for (const task of this.options) {
				const type = task.category.id
				if (!taskTypes[type]) {
					taskTypes[type] = []
				}
				taskTypes[type].push(task)
			}
			const result = []
			for (const entry of Object.entries(taskTypes)) {
				if (entry[0] === 'other') {
					continue
				}
				result.push({
					id: entry[0],
					text: entry[1][0].category.name,
					icon: this.getCategoryIcon(entry[0]),
					tasks: entry[1],
				})
			}
			// Ensure the "other" category is always last
			if (taskTypes.other) {
				result.push({
					id: 'other',
					text: taskTypes.other[0].category.name,
					icon: this.getCategoryIcon('other'),
					tasks: taskTypes.other,
				})
			}
			return result
		},
		buttonTypesByInlineStatus() {
			if (this.onlyInline) {
				return { inline: this.buttonTypes, overflow: [] }
			}
			const inlineButtonTypes = this.buttonTypes.slice(0, this.inline)
			let overflowButtonTypes = this.buttonTypes.slice(this.inline)

			// Ensure that the selection is never inline otherwise swap with the last uninlined category
			const selection = overflowButtonTypes.find(t => this.isCategorySelected(t))
			if (selection) {
				const removal = inlineButtonTypes.pop()
				inlineButtonTypes.push(selection)
				overflowButtonTypes = overflowButtonTypes.filter(t => t.id !== selection.id)
				if (removal) {
					overflowButtonTypes.unshift(removal)
				}
			}
			return { overflow: overflowButtonTypes, inline: inlineButtonTypes }
		},
		categorySubMenuTaskType() {
			return this.buttonTypesByInlineStatus.overflow.find(t => t.id === this.categorySubmenu)
		},
	},

	mounted() {
	},

	methods: {
		taskTypeLabel(taskType) {
			return taskType.name
		},
		taskTypeTitle(taskType) {
			return taskType.description || ''
		},
		selectedTask(taskType) {
			return taskType.id === this.modelValue
		},
		isCategorySelected(category) {
			if (!this.modelValue) {
				return false
			}
			const selectedTask = this.options.find(task => task.id === this.modelValue)
			return selectedTask && category.id === selectedTask.category.id
		},
		onTaskSelected(taskType) {
			this.$emit('update:model-value', taskType.id)
		},
		hasSubMenu(taskType) {
			return taskType.tasks.length > 1 || taskType.id === 'other'
		},
		onMenuCategorySelected(taskType) {
			if (this.hasSubMenu(taskType)) {
				this.categorySubmenu = taskType.id
			} else {
				this.onTaskSelected(taskType.tasks[0])
				this.categorySubmenu = null
			}
		},
		isMenuOpen(id) {
			return this.openMenuId === id
		},
		/**
		 * Only one menu is open at a time, but the closing one may emit its
		 * close event after the opening one emitted its open event, so the
		 * state is cleared only when it still refers to that menu.
		 */
		onMenuOpenChange(id, open) {
			if (open) {
				this.openMenuId = id
			} else if (this.openMenuId === id) {
				this.openMenuId = null
			}
		},
		getCategoryIcon(category) {
			switch (category) {
				case 'chat':
					return MessageOutlineIcon
				case 'assignments':
					return TimerOutlineIcon
				case 'context':
					return ContentPasteSearchIcon
				case 'text':
					return TextLongIcon
				case 'image':
					return ImageOutlineIcon
				case 'translate':
					return WebIcon
				case 'audio':
					return WaveformIcon
				case 'generate':
					return FileIcon
				default:
					return DotsHorizontalIcon
			}
		},
	},
}
</script>

<style lang="scss">
.task-type-select {
	.categorySelected,
	.categoryWithSubSelected button {
		background: var(--color-element-assistant) !important;
		color: white !important;
		border-color: #40519A !important;
	}
}
</style>

<style scoped lang="scss">
.task-type-select {
	display: flex;
	align-items: center;
	flex-wrap: wrap;
	row-gap: 8px;
	column-gap: 6px;
}

.task-type-select :deep(.action-item__menutoggle .button-vue__icon) {
	width: auto;
	min-width: 0;
	gap: var(--default-grid-baseline);
	justify-content: flex-start;
}

.task-type-select :deep(.action-item__menutoggle.button-vue) {
	// NcButton uses grid-baseline on the inline start and grid-baseline + radius
	// on the inline end; keep both sides symmetrical around the slot content.
	--button-padding: var(--default-grid-baseline);
}

// Mirrors the truncation NcButton applies to its own .button-vue__text, since the
// label is rendered in the icon slot instead of the menu-name.
.menu-trigger-label {
	min-width: 0;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.menu-trigger-icon {
	flex: none;
}

.task-type-select :deep(.action-item__menutoggle .button-vue__text) {
	// menu-name is a single space to keep that span non-`empty`, so hide it to
	// reclaim its width; the label is rendered inside the icon slot.
	display: none;
}
</style>
