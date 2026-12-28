<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcDialog :name="t('assistant', 'Send to Talk')"
		:open="true"
		:container="null"
		:no-close="sending"
		size="small"
		@update:open="onUpdateOpen">
		<div class="send-to-talk">
			<p class="send-to-talk__description">
				{{ t('assistant', 'The chat session is saved as a Markdown file in your Talk attachments folder and shared in the Talk conversation you choose.') }}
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

import axios from '@nextcloud/axios'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { getClient, getDefaultPropfind, getRemoteURL, getRootPath, resultToNode } from '@nextcloud/files/dav'
import { generateOcsUrl } from '@nextcloud/router'

import { getTalkAttachmentFolder } from '../../utils.js'

// see the Talk and files_sharing APIs
const TALK_ROOM_TYPE_CHANGELOG = 4
const TALK_PERMISSION_LOBBY_IGNORE = 8
const TALK_PERMISSION_CHAT = 128
const TALK_LOBBY_NONE = 0
const TALK_MODERATOR_TYPES = [1, 2, 6]
const SHARE_TYPE_ROOM = 10

/**
 * Talk only accepts a shared file in a local conversation in which the user can chat and is not held in the lobby
 *
 * @param {object} room A conversation from the Talk API
 * @return {boolean} Whether a file can be shared in the conversation
 */
function acceptsFileShare(room) {
	return room.type !== TALK_ROOM_TYPE_CHANGELOG
		&& !room.remoteServer
		&& !room.readOnly
		&& (room.permissions & TALK_PERMISSION_CHAT) !== 0
		&& (room.lobbyState === TALK_LOBBY_NONE
			|| TALK_MODERATOR_TYPES.includes(room.participantType)
			|| (room.permissions & TALK_PERMISSION_LOBBY_IGNORE) !== 0)
}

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
		sessionId: {
			type: Number,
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
			const response = await axios.get(generateOcsUrl('/apps/spreed/api/v4/room'))
			this.conversations = response.data.ocs.data
				.filter(acceptsFileShare)
				.sort((a, b) => (b.lastActivity ?? 0) - (a.lastActivity ?? 0))
				.map(room => ({ token: room.token, displayName: room.displayName }))
		} catch (error) {
			console.error('Talk conversations error:', error)
			this.loadError = true
		} finally {
			this.loadingConversations = false
		}
	},

	methods: {
		onUpdateOpen(open) {
			if (!open) {
				this.$emit('close')
			}
		},

		/**
		 * @return {Promise<number>} The file ID of the user's Talk attachments folder, which is created if needed
		 */
		async getAttachmentFolderId() {
			const client = getClient()
			const davPath = getRootPath() + getTalkAttachmentFolder()
			if (!await client.exists(davPath)) {
				await client.createDirectory(davPath, { recursive: true })
			}
			const { data } = await client.stat(davPath, { details: true, data: getDefaultPropfind() })
			return resultToNode(data).fileid
		},

		async send() {
			const conversation = this.selected
			this.sending = true
			try {
				const folderId = await this.getAttachmentFolderId()
				const exportResponse = await axios.post(
					generateOcsUrl('/apps/assistant/chat/sessions/{sessionId}/export', { sessionId: this.sessionId }),
					{ folderId },
				)
				const path = exportResponse.data.path
				try {
					await axios.post(generateOcsUrl('/apps/files_sharing/api/v1/shares'), {
						shareType: SHARE_TYPE_ROOM,
						shareWith: conversation.token,
						path,
					})
				} catch (error) {
					// The file is only useful in the conversation. Without a client error response the share might exist anyway.
					const status = error?.response?.status
					if (status >= 400 && status < 500) {
						// Not with the WebDAV client: it would turn a "__PATH_SEPARATOR_POSIX__" in the file name into a "/"
						const encodedPath = (getRootPath() + path).split('/').map(encodeURIComponent).join('/')
						await axios.delete(getRemoteURL() + encodedPath)
							.catch(deleteError => console.error('Could not delete the unshared file:', deleteError))
					}
					throw error
				}
				showSuccess(t('assistant', 'Chat session sent to "{conversation}"', { conversation: conversation.displayName }))
				this.$emit('close')
			} catch (error) {
				console.error('Send to Talk error:', error)
				showError(error?.response?.data?.ocs?.meta?.message
					|| error?.response?.data?.error
					|| t('assistant', 'Could not send the chat session to Talk'))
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
