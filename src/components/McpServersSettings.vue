<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="mcp-servers">
		<h3>{{ t('assistant', 'MCP servers') }}</h3>
		<p>{{ t('assistant', 'Connect services that offer an MCP server, so the assistant can use their tools in chat. The assistant asks you before every use of one of these tools. Only connect services you trust: they see what the assistant sends them and their answers can try to steer the assistant.') }}</p>
		<NcNoteCard v-if="!enabled" type="warning">
			{{ t('assistant', 'Your administrator no longer allows MCP servers. The assistant does not use the servers below; you can still remove them.') }}
		</NcNoteCard>
		<NcNoteCard v-else-if="!agentAvailable" type="warning">
			{{ t('assistant', 'The Context Agent is not available at the moment, so the assistant cannot use the servers below. You can still remove them.') }}
		</NcNoteCard>
		<p v-if="servers.length === 0 && editing === null" class="mcp-servers__empty">
			{{ t('assistant', 'No MCP servers yet') }}
		</p>
		<ul v-if="servers.length > 0" class="mcp-servers__list">
			<li v-for="server in servers" :key="server.id" class="mcp-servers__server">
				<div class="mcp-servers__server-text">
					<span>{{ server.name }}</span>
					<span class="mcp-servers__hint">{{ server.url }}</span>
					<span v-if="server.blocked === 'preset_deleted'" class="mcp-servers__blocked">
						{{ t('assistant', 'Your administrator no longer offers this server. The assistant does not use it; you can only remove it.') }}
					</span>
					<span v-else-if="server.blocked === 'only_presets'" class="mcp-servers__blocked">
						{{ t('assistant', 'Your administrator only allows the servers they offer. The assistant does not use this one; you can only remove it.') }}
					</span>
				</div>
				<NcCheckboxRadioSwitch type="switch"
					:model-value="server.enabled && !server.blocked"
					:disabled="!canEdit || saving || server.blocked !== null"
					:aria-label="t('assistant', 'Use {name}', { name: server.name })"
					@update:model-value="onToggle(server, $event)" />
				<NcButton v-if="canEdit && server.blocked === null"
					variant="tertiary"
					:aria-label="t('assistant', 'Edit {name}', { name: server.name })"
					:disabled="saving || editing !== null"
					@click="startEdit(server)">
					<template #icon>
						<PencilOutlineIcon :size="20" />
					</template>
				</NcButton>
				<NcButton variant="tertiary"
					:aria-label="t('assistant', 'Remove {name}', { name: server.name })"
					:disabled="saving || editing !== null"
					@click="onDelete(server)">
					<template #icon>
						<DeleteOutlineIcon :size="20" />
					</template>
				</NcButton>
			</li>
		</ul>

		<form v-if="editing !== null" class="mcp-servers__form" @submit.prevent="onSave">
			<h4>{{ editing.id === null ? t('assistant', 'Add MCP server') : t('assistant', 'Edit MCP server') }}</h4>
			<NcTextField v-model="editing.name"
				:label="t('assistant', 'Name')"
				:disabled="saving"
				:readonly="editing.preset !== null"
				:maxlength="64"
				required />
			<NcTextField v-model="editing.url"
				type="url"
				:label="t('assistant', 'URL')"
				:disabled="saving"
				:readonly="editing.preset !== null"
				placeholder="https://example.com/mcp"
				required />
			<p v-if="editing.preset === null" class="mcp-servers__hint">
				{{ t('assistant', 'The address of the server\'s streamable HTTP endpoint. It must use https.') }}
			</p>
			<p v-else class="mcp-servers__hint">
				{{ t('assistant', 'Your administrator offers this server, so its name and address cannot be changed.') }}
			</p>
			<template v-if="editing.preset !== null && editing.preset.header !== null">
				<NcPasswordField v-model="editing.key"
					:label="t('assistant', 'Your key')"
					:placeholder="editing.id !== null ? t('assistant', 'Stored, leave empty to keep') : ''"
					:required="editing.id === null"
					:disabled="saving"
					autocomplete="off" />
				<p class="mcp-servers__hint">
					{{ t('assistant', 'Sent to the server in the header "{header}". It is stored encrypted and cannot be viewed again.', { header: editing.preset.header }, undefined, { escape: false, sanitize: false }) }}
				</p>
			</template>
			<template v-else>
				<h5>{{ t('assistant', 'Headers') }}</h5>
				<p class="mcp-servers__hint">
					{{ t('assistant', 'For example "Authorization" with "Bearer" followed by your token. Header values are stored encrypted and cannot be viewed again; leave a stored value empty to keep it, unless you move the server to another host.') }}
				</p>
				<div v-for="(header, index) in editing.headers" :key="index" class="mcp-servers__header">
					<NcTextField v-model="header.name"
						:label="t('assistant', 'Header name')"
						:readonly="header.stored"
						:disabled="saving" />
					<NcPasswordField v-model="header.value"
						:label="t('assistant', 'Value')"
						:placeholder="header.stored ? t('assistant', 'Stored, leave empty to keep') : ''"
						:disabled="saving"
						autocomplete="off" />
					<NcButton variant="tertiary"
						:aria-label="t('assistant', 'Remove header')"
						:disabled="saving"
						@click="editing.headers.splice(index, 1)">
						<template #icon>
							<CloseIcon :size="20" />
						</template>
					</NcButton>
				</div>
				<NcButton variant="tertiary" :disabled="saving" @click="editing.headers.push({ name: '', value: '', stored: false })">
					<template #icon>
						<PlusIcon :size="20" />
					</template>
					{{ t('assistant', 'Add header') }}
				</NcButton>
			</template>
			<div class="mcp-servers__form-buttons">
				<NcButton variant="primary" type="submit" :disabled="saving">
					{{ t('assistant', 'Save') }}
				</NcButton>
				<NcButton variant="tertiary" :disabled="saving" @click="editing = null">
					{{ t('assistant', 'Cancel') }}
				</NcButton>
			</div>
		</form>
		<div v-else-if="canEdit && servers.length < maxServers" class="mcp-servers__add">
			<template v-if="availablePresets.length > 0">
				<NcSelect v-model="selectedPreset"
					:options="availablePresets"
					label="name"
					:input-label="t('assistant', 'Servers offered by your administrator')"
					:placeholder="t('assistant', 'Choose a server')" />
				<NcButton variant="secondary"
					:disabled="selectedPreset === null"
					@click="startEdit(null, selectedPreset)">
					<template #icon>
						<PlusIcon :size="20" />
					</template>
					{{ t('assistant', 'Add this server') }}
				</NcButton>
			</template>
			<NcButton v-if="!onlyPresets"
				variant="secondary"
				@click="startEdit(null)">
				<template #icon>
					<PlusIcon :size="20" />
				</template>
				{{ presets.length > 0 ? t('assistant', 'Add another MCP server') : t('assistant', 'Add MCP server') }}
			</NcButton>
			<p v-else-if="presets.length === 0" class="mcp-servers__hint">
				{{ t('assistant', 'Your administrator only allows the servers they offer, and none are offered yet.') }}
			</p>
			<p v-else-if="availablePresets.length === 0" class="mcp-servers__hint">
				{{ t('assistant', 'Your administrator only allows the servers they offer, and you have added all of them.') }}
			</p>
		</div>
		<p v-else-if="canEdit" class="mcp-servers__hint">
			{{ limitHint }}
		</p>
	</div>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcPasswordField from '@nextcloud/vue/components/NcPasswordField'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'

import CloseIcon from 'vue-material-design-icons/Close.vue'
import DeleteOutlineIcon from 'vue-material-design-icons/DeleteOutline.vue'
import PencilOutlineIcon from 'vue-material-design-icons/PencilOutline.vue'
import PlusIcon from 'vue-material-design-icons/Plus.vue'

import axios from '@nextcloud/axios'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { generateOcsUrl } from '@nextcloud/router'

const SERVERS_URL = '/apps/assistant/api/v1/mcp-servers'

export default {
	name: 'McpServersSettings',

	components: {
		NcButton,
		NcCheckboxRadioSwitch,
		NcNoteCard,
		NcPasswordField,
		NcSelect,
		NcTextField,
		CloseIcon,
		DeleteOutlineIcon,
		PencilOutlineIcon,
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
			enabled: this.initialState.enabled,
			agentAvailable: this.initialState.agentAvailable,
			onlyPresets: this.initialState.onlyPresets,
			presets: this.initialState.presets,
			servers: this.initialState.servers,
			maxServers: this.initialState.maxServers,
			// the server being added (id null) or edited, or null; preset is the preset it is added from, or null
			editing: null,
			selectedPreset: null,
			saving: false,
		}
	},

	computed: {
		/**
		 * Whether servers can be added, changed and used right now; removing them is always possible
		 *
		 * @return {boolean}
		 */
		canEdit() {
			return this.enabled && this.agentAvailable
		},
		/**
		 * The presets the user has not added yet
		 *
		 * @return {Array<object>}
		 */
		availablePresets() {
			const added = new Set(this.servers.map(server => server.preset))
			return this.presets.filter(preset => !added.has(preset.id))
		},
		/**
		 * Why nothing can be added once the limit is reached; blocked servers count toward it too
		 *
		 * @return {string}
		 */
		limitHint() {
			const max = this.maxServers
			if (this.servers.some(server => server.blocked !== null)) {
				return n('assistant',
					'You can add at most {n} MCP server. Servers the assistant no longer uses count too, remove them to add another one.',
					'You can add at most {n} MCP servers. Servers the assistant no longer uses count too, remove them to add another one.',
					max, { n: max })
			}
			return n('assistant',
				'You can add at most {n} MCP server. Remove one to add another.',
				'You can add at most {n} MCP servers. Remove one to add another.',
				max, { n: max })
		},
	},

	methods: {
		startEdit(server, preset = null) {
			if (server === null) {
				this.editing = {
					id: null,
					preset,
					name: preset?.name ?? '',
					url: preset?.url ?? '',
					key: '',
					headers: [],
				}
				return
			}
			this.editing = {
				id: server.id,
				preset: this.presets.find(p => p.id === server.preset) ?? null,
				name: server.name,
				url: server.url,
				key: '',
				headers: server.headers.map(name => ({ name, value: '', stored: true })),
			}
		},
		async onSave() {
			// no prototype, so that a header named __proto__ is a plain key
			const headers = Object.create(null)
			for (const header of this.editing.headers) {
				const name = header.name.trim()
				if (name === '') {
					continue
				}
				// null keeps the stored value, which the browser never gets to see
				headers[name] = header.stored && header.value === '' ? null : header.value
			}
			const server = await this.save(this.editing, headers)
			if (server) {
				this.selectedPreset = null
				this.replaceServer(server)
				this.editing = null
				showSuccess(t('assistant', 'MCP server saved. It can take a minute until the assistant uses the change.'))
			}
		},
		/**
		 * Send the form: an own server, a new entry for a preset, or a change of either
		 *
		 * @param {object} editing the form
		 * @param {object} headers the headers from the form
		 * @return {Promise<object|null|undefined>} see request()
		 */
		async save(editing, headers) {
			const usesKey = editing.preset !== null && editing.preset.header !== null
			if (editing.id === null && editing.preset !== null) {
				return this.request('post', `${SERVERS_URL}/from-preset`, usesKey
					? { presetId: editing.preset.id, key: editing.key }
					: { presetId: editing.preset.id, headers })
			}
			if (editing.id === null) {
				return this.request('post', SERVERS_URL, { name: editing.name, url: editing.url, headers })
			}
			if (usesKey) {
				// an empty key keeps the stored one
				return this.request('put', `${SERVERS_URL}/${editing.id}`, editing.key === '' ? {} : { key: editing.key })
			}
			return this.request('put', `${SERVERS_URL}/${editing.id}`, editing.preset !== null
				? { headers }
				: { name: editing.name, url: editing.url, headers })
		},
		async onToggle(server, enabled) {
			const updated = await this.request('put', `${SERVERS_URL}/${server.id}`, { enabled })
			if (updated) {
				this.replaceServer(updated)
			}
		},
		async onDelete(server) {
			if (await this.request('delete', `${SERVERS_URL}/${server.id}`) !== undefined) {
				this.servers = this.servers.filter(s => s.id !== server.id)
				showSuccess(t('assistant', 'MCP server removed'))
			}
		},
		replaceServer(server) {
			const index = this.servers.findIndex(s => s.id === server.id)
			if (index === -1) {
				this.servers.push(server)
			} else {
				this.servers.splice(index, 1, server)
			}
		},
		/**
		 * Send a request to the MCP servers API
		 *
		 * @param {string} method HTTP method
		 * @param {string} path path below the OCS root
		 * @param {object|undefined} body request body
		 * @return {Promise<object|null|undefined>} the server in the response, null if there is none, undefined on error
		 */
		async request(method, path, body = undefined) {
			this.saving = true
			try {
				const response = await axios({ method, url: generateOcsUrl(path), data: body })
				return response.data.ocs.data.server ?? null
			} catch (error) {
				showError(error.response?.data?.ocs?.data?.error ?? t('assistant', 'Failed to save the MCP server'))
				return undefined
			} finally {
				this.saving = false
			}
		},
	},
}
</script>

<style scoped lang="scss">
.mcp-servers {
	max-width: 800px;

	&__empty,
	&__hint {
		color: var(--color-text-maxcontrast);
	}

	&__server,
	&__header,
	&__form-buttons {
		display: flex;
		align-items: center;
		gap: 8px;
	}

	&__list {
		margin-bottom: 8px;
	}

	&__blocked {
		color: var(--color-warning-text);
	}

	&__add {
		display: flex;
		flex-wrap: wrap;
		align-items: flex-end;
		gap: 8px;
	}

	&__server-text {
		display: flex;
		flex-direction: column;
		flex: 1;
		min-width: 0;
		overflow-wrap: anywhere;
	}

	&__form {
		display: flex;
		flex-direction: column;
		gap: 8px;
		margin-top: 12px;
	}
}
</style>
