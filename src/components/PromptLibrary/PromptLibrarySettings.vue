<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div id="assistant-prompt-library" class="prompt-library">
		<component :is="organization ? 'h4' : 'h3'">
			{{ organization ? t('assistant', 'Prompts for all users') : t('assistant', 'Saved prompts') }}
		</component>
		<NcNoteCard v-if="organization" type="info">
			{{ t('assistant', 'Users can insert these prompts into their messages from the "Prompts" menu in "Chat with AI". They are shown as provided by the organization, next to the prompts users save for themselves.') }}
		</NcNoteCard>
		<p v-else>
			{{ t('assistant', 'Prompts you use often. Insert them into a message from the "Prompts" menu in "Chat with AI", where you can also save the message you are writing as a prompt.') }}
		</p>
		<NcLoadingIcon v-if="prompts === null && !loadingFailed" :size="32" />
		<NcNoteCard v-else-if="prompts === null" type="error">
			{{ t('assistant', 'Failed to load the prompts') }}
		</NcNoteCard>
		<template v-else>
			<h4 v-if="!organization && prompts.organization.length > 0">
				{{ t('assistant', 'Your prompts') }}
			</h4>
			<p v-if="editablePrompts.length === 0" class="prompt-library__empty">
				{{ t('assistant', 'No saved prompts yet') }}
			</p>
			<ul v-else class="prompt-library__list">
				<li v-for="prompt in editablePrompts" :key="prompt.id" class="prompt-library__prompt">
					<NcIconSvgWrapper :svg="organization ? CorporateFareSymbol : BookmarkSymbol" :size="20" />
					<div class="prompt-library__prompt-text">
						<span class="prompt-library__title">{{ prompt.title }}</span>
						<span class="prompt-library__hint">{{ prompt.text }}</span>
					</div>
					<NcButton variant="tertiary"
						:aria-label="t('assistant', 'Edit {name}', { name: prompt.title })"
						:title="t('assistant', 'Edit')"
						:disabled="saving"
						@click="startEdit(prompt)">
						<template #icon>
							<NcIconSvgWrapper :svg="EditSymbol" :size="20" />
						</template>
					</NcButton>
					<NcButton variant="tertiary"
						:aria-label="t('assistant', 'Remove {name}', { name: prompt.title })"
						:title="t('assistant', 'Remove')"
						:disabled="saving"
						@click="onDelete(prompt)">
						<template #icon>
							<NcIconSvgWrapper :svg="DeleteSymbol" :size="20" />
						</template>
					</NcButton>
				</li>
			</ul>
			<NcButton v-if="editablePrompts.length < prompts.maxPrompts"
				variant="secondary"
				:disabled="saving"
				@click="startEdit(null)">
				<template #icon>
					<NcIconSvgWrapper :svg="AddSymbol" :size="20" />
				</template>
				{{ t('assistant', 'Add prompt') }}
			</NcButton>
			<p v-else class="prompt-library__hint">
				{{ t('assistant', 'You reached the maximum of {count} prompts.', { count: prompts.maxPrompts }) }}
			</p>
			<template v-if="!organization && prompts.organization.length > 0">
				<h4>{{ t('assistant', 'Provided by your administrator') }}</h4>
				<ul class="prompt-library__list">
					<li v-for="prompt in prompts.organization" :key="prompt.id" class="prompt-library__prompt">
						<NcIconSvgWrapper :svg="CorporateFareSymbol" :size="20" />
						<div class="prompt-library__prompt-text">
							<span class="prompt-library__title">{{ prompt.title }}</span>
							<span class="prompt-library__hint">{{ prompt.text }}</span>
						</div>
					</li>
				</ul>
			</template>
		</template>
		<PromptDialog v-model:open="dialogOpen"
			:name="editing?.id ? t('assistant', 'Edit prompt') : t('assistant', 'Add prompt')"
			:prompt="editing ?? undefined"
			:max-title-length="prompts?.maxTitleLength"
			:max-text-length="prompts?.maxTextLength"
			:saving="saving"
			@save="onSave" />
	</div>
</template>

<script>
import AddSymbol from '@material-symbols/svg-700/outlined/add.svg?raw'
import BookmarkSymbol from '@material-symbols/svg-700/outlined/bookmark.svg?raw'
import CorporateFareSymbol from '@material-symbols/svg-700/outlined/corporate_fare.svg?raw'
import DeleteSymbol from '@material-symbols/svg-700/outlined/delete.svg?raw'
import EditSymbol from '@material-symbols/svg-700/outlined/edit.svg?raw'

import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'

import PromptDialog from './PromptDialog.vue'

import { showError, showSuccess } from '@nextcloud/dialogs'
import { fetchPrompts, getErrorMessage, savePrompt } from './promptLibrary.js'

export default {
	name: 'PromptLibrarySettings',

	components: {
		NcButton,
		NcIconSvgWrapper,
		NcLoadingIcon,
		NcNoteCard,
		PromptDialog,
	},

	props: {
		/**
		 * Manage the prompts of the organization (admin settings) instead of the user's own ones
		 */
		organization: {
			type: Boolean,
			default: false,
		},
	},

	setup() {
		return {
			AddSymbol,
			BookmarkSymbol,
			CorporateFareSymbol,
			DeleteSymbol,
			EditSymbol,
		}
	},

	data() {
		return {
			prompts: null,
			loadingFailed: false,
			// the prompt being added (id null) or edited
			editing: null,
			dialogOpen: false,
			saving: false,
		}
	},

	computed: {
		editablePrompts() {
			return this.organization ? this.prompts.organization : this.prompts.personal
		},
	},

	mounted() {
		this.loadPrompts()
	},

	methods: {
		async loadPrompts() {
			try {
				this.prompts = await fetchPrompts()
			} catch (error) {
				console.error('[Assistant] failed to load the prompts', error)
				this.loadingFailed = true
			}
		},
		startEdit(prompt) {
			this.editing = prompt === null
				? { id: null, title: '', text: '' }
				: { ...prompt }
			this.dialogOpen = true
		},
		async onSave({ title, text }) {
			this.saving = true
			try {
				const saved = this.editing.id === null
					? await savePrompt('post', this.organization, null, { title, text })
					: await savePrompt('put', this.organization, this.editing.id, { title, text })
				const index = this.editablePrompts.findIndex(p => p.id === saved.id)
				if (index === -1) {
					this.editablePrompts.push(saved)
				} else {
					this.editablePrompts.splice(index, 1, saved)
				}
				this.dialogOpen = false
				showSuccess(t('assistant', 'Prompt saved'))
			} catch (error) {
				showError(getErrorMessage(error, t('assistant', 'Failed to save the prompt')))
			} finally {
				this.saving = false
			}
		},
		async onDelete(prompt) {
			this.saving = true
			try {
				await savePrompt('delete', this.organization, prompt.id)
				const index = this.editablePrompts.findIndex(p => p.id === prompt.id)
				if (index !== -1) {
					this.editablePrompts.splice(index, 1)
				}
				showSuccess(t('assistant', 'Prompt removed'))
			} catch (error) {
				showError(getErrorMessage(error, t('assistant', 'Failed to remove the prompt')))
			} finally {
				this.saving = false
			}
		},
	},
}
</script>

<style scoped lang="scss">
.prompt-library {
	max-width: 800px;
	margin-top: calc(3 * var(--default-grid-baseline));

	&__empty,
	&__hint {
		color: var(--color-text-maxcontrast);
	}

	&__list {
		display: flex;
		flex-direction: column;
		gap: var(--default-grid-baseline);
		margin-bottom: calc(2 * var(--default-grid-baseline));
	}

	&__prompt {
		display: flex;
		align-items: center;
		gap: calc(2 * var(--default-grid-baseline));
		padding: var(--default-grid-baseline) calc(2 * var(--default-grid-baseline));
		border-radius: var(--border-radius-element);
		background-color: var(--color-background-hover);
	}

	&__prompt-text {
		display: flex;
		flex-direction: column;
		flex: 1;
		min-width: 0;
	}

	&__title {
		font-weight: bold;
		overflow-wrap: anywhere;
	}

	&__hint {
		// a preview of the prompt: two lines at most
		display: -webkit-box;
		-webkit-box-orient: vertical;
		-webkit-line-clamp: 2;
		line-clamp: 2;
		overflow: hidden;
		overflow-wrap: anywhere;
	}
}
</style>
