<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div id="agent-scope" class="agent-scope">
		<h3>{{ t('assistant', 'Scope') }}</h3>
		<p>{{ t('assistant', 'The apps and items the assistant can access in chat. It can always see which items exist, and asks you before it accesses one that is not in its scope.') }}</p>
		<NcNoteCard v-if="!isScopeSet" type="info">
			{{ t('assistant', 'The assistant can currently access all your apps. Adding an app or an item limits it to what you add.') }}
		</NcNoteCard>

		<ul class="agent-scope__list">
			<li v-if="assistantFolder" class="agent-scope__entry agent-scope__entry--locked">
				<LockOutlineIcon :size="20" />
				<div class="agent-scope__text">
					<span>{{ t('assistant', '{path} (including subfolders)', { path: assistantFolder }) }}</span>
					<span class="agent-scope__hint">{{ t('assistant', 'Always in scope: your chat attachments, the memories and the skills of the assistant are stored here.') }}</span>
				</div>
			</li>
			<li v-for="group in groups" :key="group.app.id">
				<NcCheckboxRadioSwitch v-if="group.whole"
					class="agent-scope__whole"
					:model-value="true"
					:disabled="saving"
					@update:model-value="removeEntry(group.app.id, null)">
					{{ group.app.itemType ? t('assistant', '{app} (all)', { app: group.app.name }) : group.app.name }}
				</NcCheckboxRadioSwitch>
				<!-- only some items are in scope: shown like a partly checked box, a click shows the items -->
				<button v-else
					type="button"
					class="agent-scope__group"
					:aria-expanded="isExpanded(group.app.id) ? 'true' : 'false'"
					@click="toggleExpanded(group.app.id)">
					<ChevronDownIcon v-if="isExpanded(group.app.id)" :size="20" />
					<ChevronRightIcon v-else :size="20" />
					<MinusBoxIcon :size="20" class="agent-scope__partial" />
					{{ n('assistant', '{app} ({n} selected)', '{app} ({n} selected)', group.items.length, { app: group.app.name, n: group.items.length }) }}
				</button>
				<ul v-if="!group.whole && isExpanded(group.app.id)" class="agent-scope__items">
					<li v-for="item in group.items" :key="item.itemId">
						<NcCheckboxRadioSwitch :model-value="true"
							:disabled="saving"
							@update:model-value="removeEntry(group.app.id, item.itemId)">
							{{ getItemLabel(group.app, item) }}
						</NcCheckboxRadioSwitch>
					</li>
				</ul>
			</li>
		</ul>

		<NcButton :disabled="saving" @click="dialogOpen = true">
			<template #icon>
				<PlusIcon :size="20" />
			</template>
			{{ t('assistant', 'Add to scope') }}
		</NcButton>

		<AgentScopeDialog :open="dialogOpen"
			:apps="initialState.apps"
			:whole-apps="wholeApps"
			@close="dialogOpen = false"
			@add="onAdd" />
	</div>
</template>

<script>
import AgentScopeDialog from './AgentScopeDialog.vue'

import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'

import ChevronDownIcon from 'vue-material-design-icons/ChevronDown.vue'
import ChevronRightIcon from 'vue-material-design-icons/ChevronRight.vue'
import LockOutlineIcon from 'vue-material-design-icons/LockOutline.vue'
import MinusBoxIcon from 'vue-material-design-icons/MinusBox.vue'
import PlusIcon from 'vue-material-design-icons/Plus.vue'

import axios from '@nextcloud/axios'
import { showError } from '@nextcloud/dialogs'
import { generateOcsUrl } from '@nextcloud/router'
import { canFetchScopeItems, fetchScopeItems } from '../../agentScope.js'

export default {
	name: 'AgentScopeSettings',

	components: {
		AgentScopeDialog,
		NcButton,
		NcCheckboxRadioSwitch,
		NcNoteCard,
		ChevronDownIcon,
		ChevronRightIcon,
		LockOutlineIcon,
		MinusBoxIcon,
		PlusIcon,
	},

	props: {
		initialState: {
			type: Object,
			required: true,
		},
	},

	data() {
		return {
			isScopeSet: this.initialState.isScopeSet,
			entries: this.initialState.entries,
			assistantFolder: this.initialState.assistantFolder,
			// item names by "app/itemId", looked up from the apps
			names: {},
			// apps whose items could be looked up, so missing items are deleted ones
			loadedApps: [],
			expandedApps: [],
			saving: false,
			dialogOpen: false,
		}
	},

	computed: {
		wholeApps() {
			return this.entries.filter(entry => entry.itemId === null).map(entry => entry.app)
		},
		groups() {
			const groups = []
			// apps the agent was given access to that cannot be picked here, e.g. apps whose API it calls
			const knownApps = new Set(this.initialState.apps.map(app => app.id))
			const otherApps = [...new Set(this.entries.map(entry => entry.app))]
				.filter(app => !knownApps.has(app))
				.map(app => ({ id: app, name: app, itemType: null }))
			for (const app of [...this.initialState.apps, ...otherApps]) {
				const entries = this.entries.filter(entry => entry.app === app.id)
				if (entries.length === 0) {
					continue
				}
				groups.push({
					app,
					whole: entries.some(entry => entry.itemId === null),
					items: entries.filter(entry => entry.itemId !== null),
				})
			}
			return groups
		},
	},

	mounted() {
		this.loadNames()
	},

	methods: {
		isExpanded(app) {
			return this.expandedApps.includes(app)
		},
		toggleExpanded(app) {
			this.expandedApps = this.isExpanded(app)
				? this.expandedApps.filter(expandedApp => expandedApp !== app)
				: [...this.expandedApps, app]
		},
		getItemLabel(app, item) {
			if (app.itemType === 'folder') {
				return item.name === null
					? t('assistant', 'Deleted folder')
					: t('assistant', '{path} (including subfolders)', { path: item.name })
			}
			const name = this.names[app.id + '/' + item.itemId]
			if (name !== undefined) {
				return name
			}
			return this.loadedApps.includes(app.id) ? t('assistant', 'Deleted item') : item.itemId
		},
		async loadNames() {
			const apps = new Set(this.entries
				.filter(entry => entry.itemId !== null && canFetchScopeItems(entry.app))
				.map(entry => entry.app))
			await Promise.all([...apps].map(async (app) => {
				try {
					const items = await fetchScopeItems(app)
					for (const item of items) {
						this.names[app + '/' + item.itemId] = item.name
					}
					this.loadedApps.push(app)
				} catch (error) {
					console.error('Could not load the scope items of ' + app, error)
				}
			}))
			await this.removeDeletedItems()
		},
		// items their app no longer lists, and folders the server no longer finds, were deleted;
		// only apps whose list loaded are judged, so a failed request removes nothing
		async removeDeletedItems() {
			const deleted = this.entries.filter(entry => entry.itemId !== null && (entry.app === 'files'
				? entry.missing === true
				: this.loadedApps.includes(entry.app) && this.names[entry.app + '/' + entry.itemId] === undefined))
			for (const entry of deleted) {
				try {
					const response = await axios.delete(this.getEntryUrl(entry.app, entry.itemId))
					this.applyScope(response.data.ocs.data)
				} catch (error) {
					// it stays listed as deleted, the user can remove it
					console.error('Could not remove the deleted item ' + entry.itemId, error)
				}
			}
		},
		getEntryUrl(app, itemId) {
			const url = generateOcsUrl('/apps/assistant/api/v1/scope/{agentId}/{app}', { agentId: this.initialState.agentId, app })
			// item ids may contain slashes, which the route accepts unencoded
			return itemId === null ? url : url + '/' + itemId.split('/').map(encodeURIComponent).join('/')
		},
		applyScope(scope) {
			this.isScopeSet = scope.isScopeSet
			this.entries = scope.entries
		},
		async removeEntry(app, itemId) {
			this.saving = true
			try {
				const response = await axios.delete(this.getEntryUrl(app, itemId))
				this.applyScope(response.data.ocs.data)
			} catch (error) {
				console.error('Could not remove from the scope', error)
				showError(error?.response?.data?.ocs?.data?.error ?? t('assistant', 'Could not change the scope'))
			} finally {
				this.saving = false
			}
		},
		async onAdd({ app, items }) {
			this.dialogOpen = false
			this.saving = true
			try {
				if (items === null) {
					const response = await axios.post(this.getEntryUrl(app.id, null))
					this.applyScope(response.data.ocs.data)
					return
				}
				// picking only some items of an app that is in scope as a whole narrows it to them,
				// in one request so a failure leaves the app as it was
				if (this.wholeApps.includes(app.id)) {
					const entries = this.entries
						.filter(entry => entry.app !== app.id)
						.map(entry => ({ app: entry.app, itemId: entry.itemId }))
						.concat(items.map(item => ({ app: app.id, itemId: item.itemId })))
					const url = generateOcsUrl('/apps/assistant/api/v1/scope/{agentId}', { agentId: this.initialState.agentId })
					const response = await axios.put(url, { entries })
					for (const item of items) {
						this.names[app.id + '/' + item.itemId] = item.name
					}
					this.applyScope(response.data.ocs.data)
				} else {
					for (const item of items) {
						const response = await axios.post(this.getEntryUrl(app.id, item.itemId))
						this.names[app.id + '/' + item.itemId] = item.name
						this.applyScope(response.data.ocs.data)
					}
				}
				this.loadedApps.push(app.id)
				if (!this.isExpanded(app.id)) {
					this.expandedApps.push(app.id)
				}
			} catch (error) {
				console.error('Could not add to the scope', error)
				showError(error?.response?.data?.ocs?.data?.error ?? t('assistant', 'Could not change the scope'))
			} finally {
				this.saving = false
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.agent-scope {
	&__list {
		display: flex;
		flex-direction: column;
		gap: 4px;
		margin: 8px 0;
	}

	&__entry--locked {
		display: flex;
		align-items: center;
		gap: 8px;
		padding: 4px 8px;
	}

	&__text {
		display: flex;
		flex-direction: column;
	}

	&__hint {
		color: var(--color-text-maxcontrast);
	}

	&__group {
		display: flex;
		align-items: center;
		gap: 4px;
		min-height: var(--default-clickable-area);
		padding: 0 8px;
		border: none;
		background: none;
		// the server styles buttons in the primary colour; this row reads like the checkbox rows
		color: var(--color-main-text);
		font-weight: normal;
		cursor: pointer;

		&:hover,
		&:focus-visible {
			background-color: var(--color-background-hover);
			border-radius: var(--border-radius-element);
		}
	}

	// a whole app has no items to show, so its checkbox lines up with the partly checked box after the arrow
	&__whole {
		margin-inline-start: 24px;
	}

	&__partial {
		color: var(--color-primary-element);
	}

	&__items {
		padding-inline-start: 32px;
	}
}
</style>
