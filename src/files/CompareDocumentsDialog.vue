<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<NcDialog :name="t('assistant', 'Compare documents')"
		size="small"
		:close-on-click-outside="false"
		@closing="$emit('close')">
		<form id="assistant-compare-form" class="compare-dialog" @submit.prevent="compare">
			<p class="compare-dialog__documents">
				{{ documentNames }}
			</p>
			<NcTextArea v-model="aspects"
				:label="t('assistant', 'Compare by')"
				:placeholder="t('assistant', 'For example: price, delivery time, warranty')"
				:helper-text="helperText"
				rows="2"
				resize="none"
				@update:model-value="onEdit" />
			<p v-if="error" class="compare-dialog__error" role="alert">
				{{ error }}
			</p>
		</form>
		<template #actions>
			<NcButton type="submit"
				form="assistant-compare-form"
				variant="primary"
				:disabled="aspectList.length === 0 || isRefused || isSubmitting">
				<template v-if="isSubmitting" #icon>
					<NcLoadingIcon :size="20" />
				</template>
				{{ t('assistant', 'Compare') }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<script>
import axios from '@nextcloud/axios'
import { translate as t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'

import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'

const SUGGESTION_POLL_INTERVAL = 2000

export default {
	name: 'CompareDocumentsDialog',

	components: {
		NcButton,
		NcDialog,
		NcLoadingIcon,
		NcTextArea,
	},

	props: {
		nodes: {
			type: Array,
			required: true,
		},
	},

	emits: ['close'],

	setup() {
		return { t }
	},

	data() {
		return {
			aspects: '',
			// the user's own aspects are never replaced by the suggestion
			isEdited: false,
			isSuggesting: true,
			isSubmitting: false,
			// the documents cannot be compared, like a scanned PDF without text
			isRefused: false,
			error: '',
			pollTimeout: null,
		}
	},

	computed: {
		fileIds() {
			return this.nodes.map(node => node.fileid)
		},
		documentNames() {
			return this.nodes.map(node => node.basename).join(', ')
		},
		aspectList() {
			return this.aspects.split(/[,\n]/).map(aspect => aspect.trim()).filter(aspect => aspect !== '')
		},
		helperText() {
			return this.isSuggesting && !this.isEdited
				? t('assistant', 'Suggesting aspects…')
				: t('assistant', 'Separate the aspects with commas')
		},
	},

	mounted() {
		this.suggestAspects()
	},

	beforeUnmount() {
		this.isSuggesting = false
		clearTimeout(this.pollTimeout)
	},

	methods: {
		onEdit() {
			this.isEdited = true
			if (!this.isRefused) {
				this.error = ''
			}
		},
		async suggestAspects() {
			try {
				const response = await axios.post(generateOcsUrl('/apps/assistant/api/v1/compare/aspects'), { fileIds: this.fileIds })
				this.pollSuggestion(response.data.ocs.data.taskId)
			} catch (error) {
				console.error('Failed to suggest aspects', error)
				this.isSuggesting = false
				if (error.response?.status === 400) {
					this.isRefused = true
					this.error = error.response.data.ocs.data.error
				}
			}
		},
		async pollSuggestion(taskId) {
			// the dialog was closed
			if (!this.isSuggesting) {
				return
			}
			try {
				const response = await axios.get(generateOcsUrl('/taskprocessing/task/{taskId}', { taskId }))
				const task = response.data.ocs.data.task
				if (task.status === 'STATUS_SCHEDULED' || task.status === 'STATUS_RUNNING') {
					this.pollTimeout = setTimeout(() => this.pollSuggestion(taskId), SUGGESTION_POLL_INTERVAL)
					return
				}
				if (task.status === 'STATUS_SUCCESSFUL' && !this.isEdited) {
					// models sometimes add list markers or a final period
					this.aspects = task.output.output.split(/[,\n]/)
						.map(aspect => aspect.replace(/^\s*(?:[-*•]|\d+[.)])?\s*|[\s.]+$/g, ''))
						.filter(aspect => aspect !== '')
						.join(', ')
				}
			} catch (error) {
				console.error('Failed to get the suggested aspects', error)
			}
			this.isSuggesting = false
		},
		async compare() {
			if (this.aspectList.length === 0 || this.isSubmitting) {
				return
			}
			this.isSubmitting = true
			try {
				const response = await axios.post(generateOcsUrl('/apps/assistant/api/v1/compare'), {
					fileIds: this.fileIds,
					aspects: this.aspectList,
				})
				this.$emit('close', response.data.ocs.data.sessionId)
			} catch (error) {
				console.error('Failed to start the comparison', error)
				this.error = error.response?.data?.ocs?.data?.error ?? t('assistant', 'Failed to start the comparison')
				this.isSubmitting = false
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.compare-dialog {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 2);
	padding-bottom: calc(var(--default-grid-baseline) * 2);

	&__documents {
		color: var(--color-text-maxcontrast);
	}

	&__error {
		color: var(--color-error-text);
	}
}
</style>
