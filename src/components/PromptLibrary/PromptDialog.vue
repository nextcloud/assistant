<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcDialog :open="open"
		:name="name"
		:container="null"
		size="normal"
		is-form
		@submit="onSubmit"
		@update:open="$emit('update:open', $event)">
		<div class="prompt-dialog">
			<NcTextField v-model="title"
				:label="t('assistant', 'Title')"
				:maxlength="maxTitleLength"
				:disabled="saving"
				required />
			<NcTextArea v-model="text"
				:label="t('assistant', 'Prompt')"
				:maxlength="maxTextLength"
				:disabled="saving"
				resize="vertical"
				rows="6"
				required />
		</div>
		<template #actions>
			<NcButton variant="tertiary"
				:disabled="saving"
				@click="$emit('update:open', false)">
				{{ t('assistant', 'Cancel') }}
			</NcButton>
			<NcButton variant="primary"
				type="submit"
				:disabled="saving || !title.trim() || !text.trim()">
				<template v-if="saving" #icon>
					<NcLoadingIcon />
				</template>
				{{ t('assistant', 'Save') }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'

export default {
	name: 'PromptDialog',

	components: {
		NcButton,
		NcDialog,
		NcLoadingIcon,
		NcTextArea,
		NcTextField,
	},

	props: {
		open: {
			type: Boolean,
			default: false,
		},
		name: {
			type: String,
			required: true,
		},
		/**
		 * The prompt to edit, or the initial values of a new one
		 */
		prompt: {
			type: Object,
			default: () => ({ title: '', text: '' }),
		},
		maxTitleLength: {
			type: Number,
			default: 100,
		},
		maxTextLength: {
			type: Number,
			default: 4000,
		},
		saving: {
			type: Boolean,
			default: false,
		},
	},

	emits: [
		'update:open',
		'save',
	],

	data() {
		return {
			title: this.prompt.title,
			text: this.prompt.text,
		}
	},

	watch: {
		open(open) {
			if (open) {
				this.title = this.prompt.title
				this.text = this.prompt.text
			}
		},
	},

	methods: {
		onSubmit() {
			if (this.saving || !this.title.trim() || !this.text.trim()) {
				return
			}
			this.$emit('save', { title: this.title.trim(), text: this.text.trim() })
		},
	},
}
</script>

<style scoped lang="scss">
.prompt-dialog {
	display: flex;
	flex-direction: column;
	gap: calc(2 * var(--default-grid-baseline));
	padding-bottom: calc(2 * var(--default-grid-baseline));
}
</style>
