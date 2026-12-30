<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcDialog :open="open"
		:name="t('assistant', 'Add to scope')"
		size="normal"
		@update:open="$emit('close')">
		<div class="scope-dialog">
			<NcSelect v-model="selectedApp"
				:options="apps"
				label="name"
				:input-label="t('assistant', 'App')"
				:placeholder="t('assistant', 'Choose an app')"
				:clearable="false"
				@update:model-value="onAppSelected" />

			<template v-if="selectedApp && selectedApp.itemType">
				<NcCheckboxRadioSwitch v-model="wholeApp"
					type="radio"
					:value="true"
					name="scope-dialog-whole-app">
					{{ t('assistant', 'All of {app}', { app: selectedApp.name }) }}
				</NcCheckboxRadioSwitch>
				<NcCheckboxRadioSwitch v-model="wholeApp"
					type="radio"
					:value="false"
					name="scope-dialog-whole-app">
					{{ t('assistant', 'Only some {items}', { items: getItemTypeLabel(selectedApp.itemType).toLowerCase() }) }}
				</NcCheckboxRadioSwitch>

				<template v-if="!wholeApp">
					<NcNoteCard v-if="wholeApps.includes(selectedApp.id)" type="warning">
						{{ t('assistant', 'All of {app} is in scope now. Adding only some {items} replaces that, so the assistant keeps access to those only.', { app: selectedApp.name, items: getItemTypeLabel(selectedApp.itemType).toLowerCase() }) }}
					</NcNoteCard>
					<template v-if="selectedApp.itemType === 'folder'">
						<NcButton @click="pickFolders">
							{{ t('assistant', 'Choose folders') }}
						</NcButton>
						<ul v-if="selectedItems.length > 0" class="scope-dialog__folders">
							<li v-for="item in selectedItems" :key="item.itemId">
								{{ t('assistant', '{path} (including subfolders)', { path: item.name }) }}
							</li>
						</ul>
					</template>
					<template v-else>
						<NcNoteCard v-if="loadError" type="error">
							{{ t('assistant', 'Could not load the {items} of {app}', { items: getItemTypeLabel(selectedApp.itemType).toLowerCase(), app: selectedApp.name }) }}
						</NcNoteCard>
						<NcSelect v-else
							v-model="selectedItems"
							:options="availableItems"
							label="name"
							multiple
							:loading="loadingItems"
							:input-label="getItemTypeLabel(selectedApp.itemType)">
							<template #option="item">
								<span class="scope-dialog__option" :class="{ 'scope-dialog__option--new': item.itemId === NEW_ITEM }">
									<PlusIcon v-if="item.itemId === NEW_ITEM" :size="20" />
									{{ item.name }}
								</span>
							</template>
							<template #selected-option="item">
								<span class="scope-dialog__option" :class="{ 'scope-dialog__option--new': item.itemId === NEW_ITEM }">
									<PlusIcon v-if="item.itemId === NEW_ITEM" :size="20" />
									{{ item.name }}
								</span>
							</template>
						</NcSelect>
					</template>
				</template>
			</template>
		</div>
		<template #actions>
			<NcButton variant="tertiary" @click="$emit('close')">
				{{ t('assistant', 'Cancel') }}
			</NcButton>
			<NcButton variant="primary"
				:disabled="!canAdd"
				@click="onAdd">
				{{ t('assistant', 'Add') }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'

import PlusIcon from 'vue-material-design-icons/Plus.vue'

import { getFilePickerBuilder } from '@nextcloud/dialogs'
import { fetchScopeItems, getItemTypeLabel, NEW_ITEM } from '../../agentScope.js'

export default {
	name: 'AgentScopeDialog',

	components: {
		NcButton,
		NcCheckboxRadioSwitch,
		NcDialog,
		NcNoteCard,
		NcSelect,
		PlusIcon,
	},

	props: {
		open: {
			type: Boolean,
			default: false,
		},
		apps: {
			type: Array,
			required: true,
		},
		// ids of the apps that are in scope as a whole
		wholeApps: {
			type: Array,
			default: () => [],
		},
	},

	emits: ['close', 'add'],

	data() {
		return {
			selectedApp: null,
			wholeApp: true,
			availableItems: [],
			selectedItems: [],
			loadingItems: false,
			loadError: false,
			NEW_ITEM,
		}
	},

	computed: {
		canAdd() {
			if (this.selectedApp === null) {
				return false
			}
			return !this.selectedApp.itemType || this.wholeApp || this.selectedItems.length > 0
		},
	},

	watch: {
		open(open) {
			if (open) {
				this.selectedApp = null
				this.wholeApp = true
				this.availableItems = []
				this.selectedItems = []
			}
		},
	},

	methods: {
		getItemTypeLabel,
		async onAppSelected(app) {
			this.wholeApp = true
			this.availableItems = []
			this.selectedItems = []
			this.loadError = false
			if (!app?.itemType || app.itemType === 'folder') {
				return
			}
			this.loadingItems = true
			try {
				const items = await fetchScopeItems(app.id)
				// the app may have changed while loading
				if (this.selectedApp?.id === app.id) {
					this.availableItems = items
				}
			} catch (error) {
				console.error('Could not load the scope items of ' + app.id, error)
				this.loadError = true
			} finally {
				this.loadingItems = false
			}
		},
		async pickFolders() {
			const picker = getFilePickerBuilder(t('assistant', 'Choose folders'))
				.setMultiSelect(true)
				.allowDirectories(true)
				.setMimeTypeFilter(['httpd/unix-directory'])
				.addButton({
					id: 'choose-scope-folders',
					label: t('assistant', 'Choose'),
					variant: 'primary',
					callback: (nodes) => {
						const items = (nodes ?? []).map(node => ({ itemId: 'folder:' + node.fileid, name: node.path }))
						const known = new Set(this.selectedItems.map(item => item.itemId))
						this.selectedItems = [...this.selectedItems, ...items.filter(item => !known.has(item.itemId))]
					},
				})
				.build()
			try {
				await picker.pick()
			} catch (error) {
				// closing the picker without choosing rejects
				console.debug('Folder picker closed', error)
			}
		},
		onAdd() {
			this.$emit('add', {
				app: this.selectedApp,
				items: this.selectedApp.itemType && !this.wholeApp ? this.selectedItems : null,
			})
		},
	},
}
</script>

<style lang="scss" scoped>
.scope-dialog {
	display: flex;
	flex-direction: column;
	gap: 8px;
	padding-bottom: 8px;

	&__option {
		display: flex;
		align-items: center;
		gap: 4px;

		&--new {
			color: var(--color-primary-element);
		}
	}

	&__folders {
		list-style: disc;
		padding-inline-start: 24px;
	}
}
</style>
