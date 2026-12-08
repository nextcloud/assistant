<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="mcp-presets">
		<h5>{{ t('assistant', 'Servers offered to users') }}</h5>
		<p class="mcp-presets__hint">
			{{ t('assistant', 'Users add these servers with their own key, and cannot change their name or address. Every user can see the name and address, so do not put credentials into them. A server cannot be changed once it is offered, only removed; users then can only remove their entry for it.') }}
		</p>
		<p v-if="presets.length === 0" class="mcp-presets__hint">
			{{ t('assistant', 'No servers offered yet') }}
		</p>
		<ul v-else class="mcp-presets__list">
			<li v-for="preset in presets" :key="preset.id" class="mcp-presets__preset">
				<div class="mcp-presets__preset-text">
					<span>{{ preset.name }}</span>
					<span class="mcp-presets__hint">{{ preset.url }}</span>
					<span class="mcp-presets__hint">{{ describe(preset) }}</span>
				</div>
				<NcButton variant="tertiary"
					:aria-label="t('assistant', 'Remove {name}', { name: preset.name })"
					:disabled="saving"
					@click="onDelete(preset)">
					<template #icon>
						<DeleteOutlineIcon :size="20" />
					</template>
				</NcButton>
			</li>
		</ul>

		<form v-if="adding !== null" class="mcp-presets__form" @submit.prevent="onAdd">
			<NcTextField v-model="adding.name"
				:label="t('assistant', 'Name')"
				:disabled="saving"
				:maxlength="64"
				required />
			<NcTextField v-model="adding.url"
				type="url"
				:label="t('assistant', 'URL')"
				:disabled="saving"
				placeholder="https://example.com/mcp"
				required />
			<NcTextField v-model="adding.header"
				:label="t('assistant', 'Header for the user\'s key (optional)')"
				:disabled="saving"
				placeholder="Authorization" />
			<NcTextField v-if="adding.header.trim() !== ''"
				v-model="adding.prefix"
				:label="t('assistant', 'Text in front of the key')"
				:disabled="saving" />
			<p class="mcp-presets__hint">
				{{ t('assistant', 'With a header, users only paste their key, for example "Authorization" with "Bearer " in front of it. Without one, users enter the headers themselves, which suits other ways of signing in or servers that need no key.') }}
			</p>
			<div class="mcp-presets__form-buttons">
				<NcButton variant="primary" type="submit" :disabled="saving">
					{{ t('assistant', 'Offer this server') }}
				</NcButton>
				<NcButton variant="tertiary" :disabled="saving" @click="adding = null">
					{{ t('assistant', 'Cancel') }}
				</NcButton>
			</div>
		</form>
		<NcButton v-else variant="secondary" @click="startAdd">
			<template #icon>
				<PlusIcon :size="20" />
			</template>
			{{ t('assistant', 'Offer an MCP server') }}
		</NcButton>
	</div>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcTextField from '@nextcloud/vue/components/NcTextField'

import DeleteOutlineIcon from 'vue-material-design-icons/DeleteOutline.vue'
import PlusIcon from 'vue-material-design-icons/Plus.vue'

import axios from '@nextcloud/axios'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { generateOcsUrl } from '@nextcloud/router'

const PRESETS_URL = '/apps/assistant/api/v1/mcp-presets'

export default {
	name: 'McpPresetsAdmin',

	components: {
		NcButton,
		NcTextField,
		DeleteOutlineIcon,
		PlusIcon,
	},

	props: {
		initialPresets: {
			type: Array,
			required: true,
		},
	},

	data() {
		return {
			presets: this.initialPresets,
			// the preset being added, or null
			adding: null,
			saving: false,
		}
	},

	methods: {
		/**
		 * How users sign in to a preset
		 *
		 * @param {object} preset the preset
		 * @return {string}
		 */
		describe(preset) {
			if (preset.header === null) {
				return t('assistant', 'Users enter the headers themselves')
			}
			// no escaping here, the template escapes it
			return preset.prefix === ''
				? t('assistant', 'Users enter a key, sent in the header "{header}"', { header: preset.header }, undefined, { escape: false, sanitize: false })
				: t('assistant', 'Users enter a key, sent in the header "{header}" after "{prefix}"', { header: preset.header, prefix: preset.prefix }, undefined, { escape: false, sanitize: false })
		},
		startAdd() {
			this.adding = { name: '', url: '', header: 'Authorization', prefix: 'Bearer ' }
		},
		async onAdd() {
			const header = this.adding.header.trim()
			const response = await this.request('post', PRESETS_URL, {
				name: this.adding.name,
				url: this.adding.url,
				header: header === '' ? null : header,
				prefix: header === '' ? '' : this.adding.prefix,
			})
			if (response) {
				this.presets.push(response.preset)
				this.adding = null
				showSuccess(t('assistant', 'MCP server offered to users'))
			}
		},
		async onDelete(preset) {
			if (await this.request('delete', `${PRESETS_URL}/${preset.id}`)) {
				this.presets = this.presets.filter(p => p.id !== preset.id)
				showSuccess(t('assistant', 'MCP server no longer offered'))
			}
		},
		/**
		 * @param {string} method HTTP method
		 * @param {string} path path below the OCS root
		 * @param {object|undefined} body request body
		 * @return {Promise<object|null>} the response data, or null on error
		 */
		async request(method, path, body = undefined) {
			this.saving = true
			try {
				const response = await axios({ method, url: generateOcsUrl(path), data: body })
				return response.data.ocs.data
			} catch (error) {
				showError(error.response?.data?.ocs?.data?.error ?? t('assistant', 'Failed to save the MCP server'))
				return null
			} finally {
				this.saving = false
			}
		},
	},
}
</script>

<style scoped lang="scss">
.mcp-presets {
	display: flex;
	flex-direction: column;
	gap: 8px;
	margin-top: 12px;

	&__hint {
		color: var(--color-text-maxcontrast);
	}

	&__preset,
	&__form-buttons {
		display: flex;
		align-items: center;
		gap: 8px;
	}

	&__preset-text {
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
	}
}
</style>
