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
				:class="{ 'convo-box__message--dim': regeneratingMessageId && regeneratingMessageId <= message.id }"
				:message="message"
				:show-chat-about="showChatAbout && canChatAbout(message)"
				:show-regenerate="canRegenerate && message.role === 'assistant' && idx === (messages.length - 1) && hasHumanMessage"
				:chat-about-loading="message.id === chatAboutMessageId"
				:delete-loading="loading.messageDelete && message.id === deleteMessageId"
				:regenerate-loading="loading.llmGeneration && message.id === regeneratingMessageId"
				:new-message-loading="loading.newHumanMessage && idx === (messages.length - 1)"
				:information-source-names="informationSourceNames"
				:reasoning-expanded="!!expandedReasoning[message.id]"
				@chat-about="$emit('chat-about', message)"
				@update:reasoning-expanded="setReasoningExpanded(message.id, $event)"
				@regenerate="regenerate(message.id)"
				@delete="deleteMessage(message.id)" />
			<ChatMessage v-if="streamingMessage"
				id="message-streaming"
				key="message-streaming"
				:message="streamingMessage"
				:information-source-names="informationSourceNames"
				:reasoning-expanded="!!expandedReasoning[STREAMING_KEY]"
				:streaming="true"
				@update:reasoning-expanded="setReasoningExpanded(STREAMING_KEY, $event)" />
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

const STREAMING_KEY = 'streaming'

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
		showChatAbout: {
			type: Boolean,
			default: false,
		},
		chatAboutMessageId: {
			type: Number,
			default: null,
		},
		canRegenerate: {
			type: Boolean,
			default: true,
		},
		generationTaskId: {
			type: Number,
			default: null,
		},
	},

	emits: ['chat-about', 'delete', 'regenerate'],

	data: () => {
		return {
			regenerateFromId: null,
			deleteMessageId: null,
			informationSourceNames: loadState('assistant', 'contextAgentToolSources', {}),
			STREAMING_KEY,
			// expanded reasoning blocks, by message ID or STREAMING_KEY, collapsed by default
			expandedReasoning: {},
			// messages shown before the stream, to find the stored message that replaces it
			messageIdsBeforeStream: new Set(),
		}
	},

	computed: {
		hasHumanMessage() {
			return this.messages?.some(message => message.role === 'human') ?? false
		},
		// the message whose regeneration is in flight, locally on click and via
		// the replacement marker after a reload
		regeneratingMessageId() {
			if (this.regenerateFromId !== null) {
				return this.regenerateFromId
			}
			if (this.generationTaskId === null) {
				return null
			}
			return this.messages?.find(message => message.replacement_task_id === this.generationTaskId)?.id ?? null
		},
	},

	watch: {
		streamingMessage(newMessage, oldMessage) {
			if (newMessage && !oldMessage) {
				this.messageIdsBeforeStream = new Set(this.messages?.map(message => message.id))
				return
			}
			if (newMessage || !oldMessage) {
				return
			}
			// the stored message replaces the streamed one: keep the reasoning as the user left it
			const storedMessage = this.messages?.at(-1)
			if (this.expandedReasoning[STREAMING_KEY]
				&& storedMessage?.role === 'assistant'
				&& storedMessage.session_id === oldMessage.session_id
				&& !this.messageIdsBeforeStream.has(storedMessage.id)) {
				this.setReasoningExpanded(storedMessage.id, true)
			}
			this.setReasoningExpanded(STREAMING_KEY, false)
			this.messageIdsBeforeStream = new Set()
		},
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
		/**
		 * @param {object} message A chat message
		 * @return {boolean} Whether the message is a task output with text a new chat can start from
		 */
		canChatAbout(message) {
			return message.role === 'assistant'
				&& !!message.ocp_task_id
				&& !!message.content?.trim()
		},
		setReasoningExpanded(key, expanded) {
			if (expanded) {
				this.expandedReasoning[key] = true
			} else {
				delete this.expandedReasoning[key]
			}
		},
		deleteMessage(messageId) {
			console.debug('Convo box deleteMessage id:', messageId)
			this.deleteMessageId = messageId
			this.$emit('delete', messageId)
		},
		regenerate(messageId) {
			// a click on another reply while a generation is running is rejected
			// by the parent: keep the local marker on the running task's reply
			if (this.loading.llmGeneration) {
				return
			}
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

	&__message--dim {
		opacity: 0.5;
	}
}
</style>
