<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<NcDialog :name="t('assistant', 'Translate document')"
		size="small"
		@closing="$emit('close')">
		<p class="translate-document-dialog__description">
			{{ t('assistant', 'A translated copy of "{fileName}" will be created in the same folder. The original file is not changed.', { fileName }) }}
		</p>
		<NcSelect v-model="targetLanguage"
			class="translate-document-dialog__select"
			:options="languages"
			:loading="loading"
			:clearable="false"
			label="name"
			:input-label="t('assistant', 'Translate to')"
			:placeholder="t('assistant', 'Choose a language')" />
		<p class="translate-document-dialog__hint">
			{{ t('assistant', 'Paragraph styles, lists and tables are kept. Formatting of single words, like bold, is not.') }}
		</p>

		<template #actions>
			<NcButton variant="tertiary" @click="$emit('close')">
				{{ t('assistant', 'Cancel') }}
			</NcButton>
			<NcButton variant="primary"
				:disabled="targetLanguage === null || submitting"
				@click="submit">
				<template v-if="submitting" #icon>
					<NcLoadingIcon />
				</template>
				{{ t('assistant', 'Translate') }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<script>
import axios from '@nextcloud/axios'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { getLanguage, translate as t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'

import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcSelect from '@nextcloud/vue/components/NcSelect'

export default {
	name: 'TranslateDocumentDialog',

	components: {
		NcButton,
		NcDialog,
		NcLoadingIcon,
		NcSelect,
	},

	props: {
		fileId: {
			type: Number,
			required: true,
		},
		fileName: {
			type: String,
			required: true,
		},
	},

	emits: ['close'],

	setup() {
		return { t }
	},

	data() {
		return {
			languages: [],
			targetLanguage: null,
			loading: true,
			submitting: false,
		}
	},

	async mounted() {
		try {
			const response = await axios.get(generateOcsUrl('/apps/assistant/api/v1/task-types'))
			const translateTaskType = response.data.ocs.data.types.find(({ id }) => id === 'core:text2text:translate')
			this.languages = translateTaskType?.inputShapeEnumValues?.target_language ?? []
			// documents are mostly translated into the user's own language
			this.targetLanguage = this.languages.find(({ value }) => value === getLanguage()) ?? null
		} catch (error) {
			console.error(error)
			showError(t('assistant', 'Failed to load the available languages'))
		} finally {
			this.loading = false
		}
	},

	methods: {
		async submit() {
			this.submitting = true
			try {
				const url = generateOcsUrl('/apps/assistant/api/v1/file/{fileId}/translate', { fileId: this.fileId })
				await axios.post(url, { targetLanguage: this.targetLanguage.value })
				showSuccess(t('assistant', 'Document translation started.') + '\n' + t('assistant', 'You will be notified when it is ready.'))
				this.$emit('close')
			} catch (error) {
				console.error(error)
				showError(error.response?.data?.ocs?.data?.error ?? t('assistant', 'Failed to launch the AI file action'))
			} finally {
				this.submitting = false
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.translate-document-dialog__description {
	margin-bottom: calc(var(--default-grid-baseline) * 4);
}

.translate-document-dialog__select {
	width: 100%;
}

.translate-document-dialog__hint {
	margin-top: var(--default-grid-baseline);
	color: var(--color-text-maxcontrast);
	font-size: var(--font-size-small);
}
</style>
