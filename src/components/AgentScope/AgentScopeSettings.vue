<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div id="agent-scope" class="agent-scope">
		<h3>{{ t('assistant', 'Scope') }}</h3>
		<p id="agent-scope-description">
			{{ t('assistant', 'What the assistant can access in chat, scheduled tasks and connected MCP clients.') }}
		</p>
		<div role="radiogroup" aria-labelledby="agent-scope-description">
			<NcCheckboxRadioSwitch :model-value="access"
				type="radio"
				value="everything"
				name="agent-scope-access"
				:disabled="saving"
				@update:model-value="setUnrestricted(true)">
				{{ t('assistant', 'Keep access to everything') }}
			</NcCheckboxRadioSwitch>
			<NcCheckboxRadioSwitch :model-value="access"
				type="radio"
				value="chosen"
				name="agent-scope-access"
				:disabled="saving"
				@update:model-value="setUnrestricted(false)">
				{{ t('assistant', 'Only what I choose') }}
			</NcCheckboxRadioSwitch>
		</div>
		<p v-if="isUnrestricted === null">
			{{ t('assistant', 'You have not chosen yet. Until you do, the assistant can access everything.') }}
		</p>
		<template v-if="isUnrestricted === false">
			<p class="agent-scope__hint">
				{{ limitedAccessHint }}
			</p>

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
								<span class="agent-scope__item" :class="{ 'agent-scope__item--new': item.itemId === NEW_ITEM }">
									<PlusIcon v-if="item.itemId === NEW_ITEM" :size="20" />
									{{ getItemLabel(group.app, item) }}
								</span>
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
		</template>
	</div>
</template>

<script>
import AgentScopeDialog from './AgentScopeDialog.vue'

import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'

import ChevronDownIcon from 'vue-material-design-icons/ChevronDown.vue'
import ChevronRightIcon from 'vue-material-design-icons/ChevronRight.vue'
import LockOutlineIcon from 'vue-material-design-icons/LockOutline.vue'
import MinusBoxIcon from 'vue-material-design-icons/MinusBox.vue'
import PlusIcon from 'vue-material-design-icons/Plus.vue'

import axios from '@nextcloud/axios'
import { showError } from '@nextcloud/dialogs'
import { generateOcsUrl } from '@nextcloud/router'
import { canFetchScopeItems, fetchScopeItems, getLimitedAccessHint, getNewItemLabel, NEW_ITEM } from '../../agentScope.js'

export default {
	name: 'AgentScopeSettings',

	components: {
		AgentScopeDialog,
		NcButton,
		NcCheckboxRadioSwitch,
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
			isUnrestricted: this.initialState.isUnrestricted,
			entries: this.initialState.entries,
			assistantFolder: this.initialState.assistantFolder,
			// item names by "app/itemId", looked up from the apps
			names: {},
			// apps whose items could be looked up, so the others are not there any more
			loadedApps: [],
			expandedApps: [],
			saving: false,
			dialogOpen: false,
			limitedAccessHint: getLimitedAccessHint(),
			NEW_ITEM,
		}
	},

	computed: {
		// the selected option, none until the user has chosen
		access() {
			if (this.isUnrestricted === null) {
				return ''
			}
			return this.isUnrestricted ? 'everything' : 'chosen'
		},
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
					// creating new items is a permission rather than an item, so it comes before them
					items: [
						...entries.filter(entry => entry.itemId === NEW_ITEM),
						...entries.filter(entry => entry.itemId !== null && entry.itemId !== NEW_ITEM),
					],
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
			if (app.id === 'files' && item.itemId.startsWith('file:')) {
				return item.name ?? t('assistant', 'File not found')
			}
			if (app.itemType === 'folder') {
				return item.name === null
					? t('assistant', 'Folder not found')
					: t('assistant', '{path} (including subfolders)', { path: item.name })
			}
			if (item.itemId === NEW_ITEM) {
				return getNewItemLabel(app.id)
			}
			const name = this.names[app.id + '/' + item.itemId]
			if (name !== undefined) {
				return name
			}
			return this.loadedApps.includes(app.id) ? t('assistant', 'Item not found') : item.itemId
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
		},
		getScopeUrl() {
			return generateOcsUrl('/apps/assistant/api/v1/scope/{agentId}', { agentId: this.initialState.agentId })
		},
		getEntryUrl(app, itemId) {
			const url = generateOcsUrl('/apps/assistant/api/v1/scope/{agentId}/{app}', { agentId: this.initialState.agentId, app })
			// item ids may contain slashes, which the route accepts unencoded
			return itemId === null ? url : url + '/' + itemId.split('/').map(encodeURIComponent).join('/')
		},
		applyScope(scope) {
			this.isUnrestricted = scope.isUnrestricted
			this.entries = scope.entries
		},
		/**
		 * Show what is stored after a change failed, as it may have been stored nevertheless
		 *
		 * @return {Promise<boolean>} whether the scope could be loaded
		 */
		async reloadScope() {
			try {
				const response = await axios.get(this.getScopeUrl())
				this.applyScope(response.data.ocs.data)
				return true
			} catch (error) {
				console.error('Could not reload the scope', error)
				return false
			}
		},
		async setUnrestricted(isUnrestricted) {
			const previous = this.isUnrestricted
			// set first and taken back on failure, so that the radio buttons follow
			this.isUnrestricted = isUnrestricted
			this.saving = true
			try {
				// without entries the scope is kept, so switching back restores it
				const response = await axios.put(this.getScopeUrl(), { isUnrestricted })
				this.applyScope(response.data.ocs.data)
			} catch (error) {
				console.error('Could not change what the assistant can access', error)
				showError(error?.response?.data?.ocs?.data?.error ?? t('assistant', 'Could not change the scope'))
				if (!await this.reloadScope()) {
					this.isUnrestricted = previous
				}
			} finally {
				this.saving = false
			}
		},
		async removeEntry(app, itemId) {
			this.saving = true
			try {
				const response = await axios.delete(this.getEntryUrl(app, itemId))
				this.applyScope(response.data.ocs.data)
			} catch (error) {
				console.error('Could not remove from the scope', error)
				showError(error?.response?.data?.ocs?.data?.error ?? t('assistant', 'Could not change the scope'))
				await this.reloadScope()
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
					const response = await axios.put(this.getScopeUrl(), { entries })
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
				await this.reloadScope()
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

	&__item {
		display: flex;
		align-items: center;
		gap: 4px;

		&--new {
			color: var(--color-primary-element);
		}
	}

	&__items {
		padding-inline-start: 32px;
	}
}
</style>
