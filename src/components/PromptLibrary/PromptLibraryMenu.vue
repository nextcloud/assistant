<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="prompt-library-menu">
		<NcActions :aria-label="t('assistant', 'Prompts')"
			:title="t('assistant', 'Prompts')"
			:disabled="disabled"
			@open="loadPrompts">
			<template #icon>
				<NcIconSvgWrapper :svg="BookmarksSymbol" :size="20" />
			</template>
			<NcActionText v-if="loading && prompts === null">
				<template #icon>
					<NcLoadingIcon :size="20" />
				</template>
				{{ t('assistant', 'Loading prompts…') }}
			</NcActionText>
			<NcActionText v-else-if="loadingFailed && prompts === null">
				{{ t('assistant', 'Failed to load the prompts') }}
			</NcActionText>
			<template v-else-if="prompts !== null">
				<template v-if="prompts.organization.length > 0">
					<NcActionCaption :name="t('assistant', 'From your organization')" />
					<NcActionButton v-for="prompt in prompts.organization"
						:key="'organization-' + prompt.id"
						:description="getPreview(prompt.text)"
						:close-after-click="true"
						@click="$emit('insert', prompt.text)">
						<template #icon>
							<NcIconSvgWrapper :svg="CorporateFareSymbol" :size="20" />
						</template>
						{{ prompt.title }}
					</NcActionButton>
				</template>
				<NcActionCaption v-if="prompts.organization.length > 0 && prompts.personal.length > 0"
					:name="t('assistant', 'Your prompts')" />
				<NcActionButton v-for="prompt in prompts.personal"
					:key="'personal-' + prompt.id"
					:description="getPreview(prompt.text)"
					:close-after-click="true"
					@click="$emit('insert', prompt.text)">
					<template #icon>
						<NcIconSvgWrapper :svg="BookmarkSymbol" :size="20" />
					</template>
					{{ prompt.title }}
				</NcActionButton>
				<NcActionText v-if="prompts.organization.length === 0 && prompts.personal.length === 0">
					{{ t('assistant', 'No saved prompts yet') }}
				</NcActionText>
			</template>
			<NcActionSeparator />
			<NcActionButton :disabled="!currentText.trim() || (prompts !== null && prompts.personal.length >= prompts.maxPrompts)"
				:close-after-click="true"
				@click="openSaveDialog">
				<template #icon>
					<NcIconSvgWrapper :svg="BookmarkAddSymbol" :size="20" />
				</template>
				{{ t('assistant', 'Save current message as prompt') }}
			</NcActionButton>
			<NcActionLink :href="settingsUrl">
				<template #icon>
					<NcIconSvgWrapper :svg="EditSymbol" :size="20" />
				</template>
				{{ t('assistant', 'Manage prompts') }}
			</NcActionLink>
		</NcActions>
		<PromptDialog v-model:open="saveDialogOpen"
			:name="t('assistant', 'Save prompt')"
			:prompt="newPrompt"
			:max-title-length="prompts?.maxTitleLength"
			:max-text-length="prompts?.maxTextLength"
			:saving="saving"
			@save="onSave" />
	</div>
</template>

<script>
import BookmarkSymbol from '@material-symbols/svg-700/outlined/bookmark.svg?raw'
import BookmarkAddSymbol from '@material-symbols/svg-700/outlined/bookmark_add.svg?raw'
import BookmarksSymbol from '@material-symbols/svg-700/outlined/bookmarks.svg?raw'
import CorporateFareSymbol from '@material-symbols/svg-700/outlined/corporate_fare.svg?raw'
import EditSymbol from '@material-symbols/svg-700/outlined/edit.svg?raw'

import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActionCaption from '@nextcloud/vue/components/NcActionCaption'
import NcActionLink from '@nextcloud/vue/components/NcActionLink'
import NcActionSeparator from '@nextcloud/vue/components/NcActionSeparator'
import NcActionText from '@nextcloud/vue/components/NcActionText'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'

import PromptDialog from './PromptDialog.vue'

import { showError, showSuccess } from '@nextcloud/dialogs'
import { generateUrl } from '@nextcloud/router'
import { fetchPrompts, getErrorMessage, savePrompt } from './promptLibrary.js'

const PREVIEW_LENGTH = 80
const TITLE_WORDS = 6

export default {
	name: 'PromptLibraryMenu',

	components: {
		NcActionButton,
		NcActionCaption,
		NcActionLink,
		NcActionSeparator,
		NcActionText,
		NcActions,
		NcIconSvgWrapper,
		NcLoadingIcon,
		PromptDialog,
	},

	props: {
		/**
		 * The text in the chat input, offered to be saved as a prompt
		 */
		currentText: {
			type: String,
			default: '',
		},
		disabled: {
			type: Boolean,
			default: false,
		},
	},

	emits: [
		'insert',
	],

	setup() {
		return {
			BookmarkSymbol,
			BookmarkAddSymbol,
			BookmarksSymbol,
			CorporateFareSymbol,
			EditSymbol,
		}
	},

	data() {
		return {
			prompts: null,
			loading: false,
			loadingFailed: false,
			saveDialogOpen: false,
			newPrompt: { title: '', text: '' },
			saving: false,
			settingsUrl: generateUrl('/settings/user/ai') + '#assistant-prompt-library',
		}
	},

	methods: {
		async loadPrompts() {
			// the list is shown right away when it was loaded before and refreshed in the background
			this.loading = true
			this.loadingFailed = false
			try {
				this.prompts = await fetchPrompts()
			} catch (error) {
				console.error('[Assistant] failed to load the prompts', error)
				this.loadingFailed = true
			} finally {
				this.loading = false
			}
		},
		getPreview(text) {
			const line = text.replace(/\s+/g, ' ')
			return line.length > PREVIEW_LENGTH ? line.slice(0, PREVIEW_LENGTH) + '…' : line
		},
		openSaveDialog() {
			const text = this.currentText.trim()
			const words = text.split(/\s+/)
			const title = words.slice(0, TITLE_WORDS).join(' ') + (words.length > TITLE_WORDS ? '…' : '')
			this.newPrompt = {
				title: title.slice(0, this.prompts?.maxTitleLength ?? title.length),
				text,
			}
			this.saveDialogOpen = true
		},
		async onSave(prompt) {
			this.saving = true
			try {
				const saved = await savePrompt('post', false, null, prompt)
				this.prompts?.personal.push(saved)
				this.saveDialogOpen = false
				showSuccess(t('assistant', 'Prompt saved'))
			} catch (error) {
				showError(getErrorMessage(error, t('assistant', 'Failed to save the prompt')))
			} finally {
				this.saving = false
			}
		},
	},
}
</script>
