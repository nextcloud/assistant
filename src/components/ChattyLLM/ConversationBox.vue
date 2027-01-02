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
			<!-- by ID, so that a message never gets the state of another one, like its source cards -->
			<!-- a message has no ID until it is stored -->
			<ChatMessage v-for="(message, idx) in messages"
				:id="'message' + idx"
				:key="message.id ?? 'pending' + idx"
				:class="{ 'convo-box__message--dim': regenerateFromId && regenerateFromId <= message.id }"
				:message="message"
				:show-chat-about="showChatAbout && canChatAbout(message)"
				:show-regenerate="canRegenerate && message.role === 'assistant' && idx === (messages.length - 1) && hasHumanMessage"
				:chat-about-loading="message.id === chatAboutMessageId"
				:delete-loading="loading.messageDelete && message.id === deleteMessageId"
				:regenerate-loading="loading.llmGeneration && message.id === regenerateFromId"
				:new-message-loading="loading.newHumanMessage && idx === (messages.length - 1)"
				:group-start="isGroupStart(message, idx)"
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
				:group-start="isGroupStart(streamingMessage, messages.length)"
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
		// For each index, the last message before it that ChatMessage shows: it hides the ones without
		// content, e.g. the empty one after an agency confirmation
		shownMessageBefore() {
			const result = []
			let shown = null
			for (const message of this.messages ?? []) {
				result.push(shown)
				if (message.content || message.reasoning || message.attachments?.length > 0
					|| (message.sources && !['', '[]'].includes(message.sources))) {
					shown = message
				}
			}
			result.push(shown)
			return result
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
		isGroupStart(message, idx) {
			const previousMessage = this.shownMessageBefore[idx]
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
