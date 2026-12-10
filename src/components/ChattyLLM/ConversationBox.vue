<!--
  - SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="convo-box">
		<NoSession v-if="messages === null"
			:name="t('assistant', 'Error loading messages')"
			description="Please try again later.">
			<template #icon>
				<AlertOutlineIcon />
			</template>
		</NoSession>
		<NoSession v-else-if="loading.initialMessages"
			:name="t('assistant', 'Loading messages…')"
			description="">
			<template #icon>
				<NcLoadingIcon />
			</template>
		</NoSession>
		<div v-else>
			<ChatMessage v-for="(message, idx) in messages"
				:id="'message' + idx"
				:key="'message' + idx"
				:class="{ 'convo-box__message--dim': regenerateFromId && regenerateFromId <= message.id }"
				:message="message"
				:show-regenerate="message.role === 'assistant' && idx === (messages.length - 1)"
				:delete-loading="loading.messageDelete && message.id === deleteMessageId"
				:regenerate-loading="loading.llmGeneration && message.id === regenerateFromId"
				:new-message-loading="loading.newHumanMessage && idx === (messages.length - 1)"
				:group-start="isGroupStart(message, messages[idx - 1])"
				:information-source-names="informationSourceNames"
				@regenerate="regenerate(message.id)"
				@delete="deleteMessage(message.id)" />
			<ChatMessage v-if="streamingMessage"
				id="message-streaming"
				key="message-streaming"
				:message="streamingMessage"
				:group-start="isGroupStart(streamingMessage, messages[messages.length - 1])"
				:information-source-names="informationSourceNames"
				:streaming="true" />
			<LoadingPlaceholder v-else-if="loading.llmGeneration"
				id="message-placeholder"
				key="message-placeholder"
				:slow-pickup="slowPickup" />
		</div>
	</div>
</template>

<script>
import AlertOutlineIcon from 'vue-material-design-icons/AlertOutline.vue'

import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'

import LoadingPlaceholder from './LoadingPlaceholder.vue'
import ChatMessage from './ChatMessage.vue'
import NoSession from './NoSession.vue'

import { loadState } from '@nextcloud/initial-state'

// consecutive messages of the same author are grouped (one avatar and name)
// unless they are further apart than this, e.g. runs of a scheduled task
const MESSAGE_GROUP_MAX_GAP = 30 * 60

export default {
	name: 'ConversationBox',

	components: {
		AlertOutlineIcon,

		NcLoadingIcon,

		LoadingPlaceholder,
		ChatMessage,
		NoSession,
	},

	props: {
		// [{ id: number, session_id: number, role: string, content: string, timestamp: number, sources: string, attachments: array }]
		messages: {
			type: Array,
			default: null,
		},
		loading: {
			type: Object,
			default: () => ({
				initialMessages: false,
				olderMessages: false,
				llmGeneration: false,
				titleGeneration: false,
				newHumanMessage: false,
				newSession: false,
				messageDelete: false,
				sessionDelete: false,
			}),
		},
		slowPickup: {
			type: Boolean,
			default: false,
		},
		streamingMessage: {
			type: Object,
			default: null,
		},
	},

	emits: ['delete', 'regenerate'],

	data: () => {
		return {
			regenerateFromId: null,
			deleteMessageId: null,
			informationSourceNames: loadState('assistant', 'contextAgentToolSources', {}),
		}
	},

	watch: {
		'loading.messageDelete': function() {
			if (!this.loading.messageDelete) {
				this.deleteMessageId = null
			}
		},
		'loading.llmGeneration': function() {
			if (!this.loading.llmGeneration) {
				this.regenerateFromId = null
			}
		},
	},

	methods: {
		isGroupStart(message, previousMessage) {
			return !previousMessage
				|| previousMessage.role !== message.role
				|| Math.abs((message.timestamp ?? 0) - (previousMessage.timestamp ?? 0)) > MESSAGE_GROUP_MAX_GAP
		},
		deleteMessage(messageId) {
			console.debug('Convo box deleteMessage id:', messageId)
			this.deleteMessageId = messageId
			this.$emit('delete', messageId)
		},
		regenerate(messageId) {
			this.regenerateFromId = messageId
			this.$emit('regenerate', messageId)
		},
	},
}
</script>

<style lang="scss" scoped>
.convo-box {
	display: flex;
	flex-direction: column;
	gap: 0.5em;
	height: 100%;

	// more space between groups than between the messages of a group
	.message--group-start:not(:first-child),
	.placeholder-list {
		margin-top: calc(var(--default-grid-baseline) * 3);
	}

	&__message--dim {
		opacity: 0.5;
	}
}
</style>
