<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcDialog :name="t('assistant', 'Send to Talk')"
		:open="true"
		:container="null"
		size="small"
		@update:open="onUpdateOpen">
		<div class="send-to-talk">
			<p class="send-to-talk__description">
				{{ t('assistant', 'The conversation is saved as "{fileName}" in your Talk attachments folder and shared in the Talk conversation you choose.', { fileName }) }}
			</p>
			<NcSelect v-model="selected"
				:input-label="t('assistant', 'Talk conversation')"
				:options="conversations"
				label="displayName"
				:loading="loadingConversations"
				:disabled="sending"
				:placeholder="t('assistant', 'Choose a conversation')"
				:clearable="false" />
			<NcNoteCard v-if="loadError" type="error">
				{{ t('assistant', 'Could not load your Talk conversations') }}
			</NcNoteCard>
		</div>
		<template #actions>
			<NcButton variant="tertiary"
				:disabled="sending"
				@click="$emit('close')">
				{{ t('assistant', 'Cancel') }}
			</NcButton>
			<NcButton variant="primary"
				:disabled="selected === null || sending"
				@click="send">
				<template v-if="sending" #icon>
					<NcLoadingIcon :size="20" />
				</template>
				{{ t('assistant', 'Send') }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'

import { showError, showSuccess } from '@nextcloud/dialogs'

import {
	ensureFolder,
	fetchTalkConversations,
	getTalkAttachmentFolder,
	shareFileWithTalkConversation,
	writeUniqueFile,
} from './conversationExport.js'

export default {
	name: 'SendToTalkDialog',

	components: {
		NcButton,
		NcDialog,
		NcLoadingIcon,
		NcNoteCard,
		NcSelect,
	},

	props: {
		fileName: {
			type: String,
			required: true,
		},
		// returns a promise of the Markdown document
		getContent: {
			type: Function,
			required: true,
		},
	},

	emits: ['close'],

	data() {
		return {
			conversations: [],
			selected: null,
			loadingConversations: true,
			loadError: false,
			sending: false,
		}
	},

	async mounted() {
		try {
			this.conversations = await fetchTalkConversations()
		} catch (error) {
			console.error('fetchTalkConversations error:', error)
			this.loadError = true
		} finally {
			this.loadingConversations = false
		}
	},

	methods: {
		onUpdateOpen(open) {
			if (!open && !this.sending) {
				this.$emit('close')
			}
		},
		async send() {
			const conversation = this.selected
			this.sending = true
			try {
				const folder = getTalkAttachmentFolder() ?? '/Talk'
				await ensureFolder(folder)
				const path = await writeUniqueFile(folder, this.fileName, await this.getContent())
				await shareFileWithTalkConversation(path, conversation.token)
				showSuccess(t('assistant', 'Conversation sent to "{conversation}"', { conversation: conversation.displayName }))
				this.$emit('close')
			} catch (error) {
				console.error('Send to Talk error:', error)
				showError(t('assistant', 'Could not send the conversation to Talk'))
			} finally {
				this.sending = false
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.send-to-talk {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 3);

	&__description {
		color: var(--color-text-maxcontrast);
	}
}
</style>
