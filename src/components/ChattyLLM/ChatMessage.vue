<!--
  - SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div v-if="message.content || message.reasoning || streamedMessageContent || parsedSources.length || hasAttachments"
		class="message"
		@mouseover="showMessageActions = true"
		@mouseleave="showMessageActions = false">
		<MessageActions v-show="showMessageActions"
			class="message__actions"
			:show-chat-about="showChatAbout"
			:chat-about-loading="chatAboutLoading"
			:show-regenerate="showRegenerate"
			:delete-loading="deleteLoading"
			:regenerate-loading="regenerateLoading"
			@chat-about="$emit('chat-about')"
			@copy="copyMessage(message.content)"
			@regenerate="$emit('regenerate')"
			@delete="$emit('delete')" />
		<div class="message__header">
			<div class="message__header__role">
				<!-- we change the user prop when newMessageLoading changes to re-render the avatar without the icon template -->
				<NcAvatar
					:user="message.role === 'human' ? (newMessageLoading ? '' : userId) : 'Nextcloud Assistant'"
					:display-name="message.role === 'human' ? displayName : t('assistant', 'Nextcloud Assistant')"
					:is-no-user="message.role === 'assistant'"
					:hide-status="true">
					<template v-if="(message.role === 'human' && newMessageLoading) || message.role === 'assistant'" #icon>
						<NcLoadingIcon v-if="(message.role === 'human' && newMessageLoading) || streaming" :size="32" />
						<AssistantIcon v-else-if="message.role === 'assistant'" :size="20" />
					</template>
				</NcAvatar>
				<div class="message__header__role__name">
					{{ message.role === 'human' ? displayName : t('assistant', 'Nextcloud Assistant') }}
				</div>
				<div style="display: flex; gap: 5px">
					<NcPopover v-if="parsedSources.length && !streaming">
						<template #trigger>
							<NcButton
								:aria-label="t('assistant', 'Information sources & actions')"
								:title="t('assistant', 'Information sources & actions')">
								<template #icon>
									<ToolInformationIcon :size="20" />
								</template>
							</NcButton>
						</template>
						<template #default>
							<div class="toolinfo_popover_inner">
								<h6>{{ t('assistant', 'Information sources & actions') }}</h6>
								<ul>
									<li v-for="source in parsedSources" :key="source">
										{{ source }}
									</li>
								</ul>
							</div>
						</template>
					</NcPopover>
				</div>
			</div>
			<NcDateTime class="message__header__timestamp" :timestamp="new Date((message?.timestamp ?? 0) * 1000)" :ignore-seconds="true" />
		</div>
		<div v-if="message.reasoning" class="message__reasoning">
			<NcButton class="message__reasoning__toggle"
				variant="tertiary"
				size="small"
				:aria-expanded="reasoningExpanded ? 'true' : 'false'"
				:aria-controls="reasoningExpanded ? reasoningId : undefined"
				@click="$emit('update:reasoningExpanded', !reasoningExpanded)">
				<template #icon>
					<NcIconSvgWrapper class="message__reasoning__chevron"
						:class="{ 'message__reasoning__chevron--expanded': reasoningExpanded }"
						:svg="chevronSvg"
						:size="20" />
				</template>
				{{ reasoningToggleLabel }}
			</NcButton>
			<NcRichText v-if="reasoningExpanded"
				:id="reasoningId"
				class="message__reasoning__text"
				:text="message.reasoning"
				:use-extended-markdown="true"
				:references="reasoningReferences"
				:autolink="true" />
		</div>
		<div v-else-if="streaming && !streamedMessageContent" class="message__streamed-reasoning">
			<NcChip :text="t('assistant', 'Reasoning…')"
				no-close
				:variant="!parsedSources.length ? 'primary' : 'secondary'"
				style="display: block; margin-bottom: 0.5em;" />
		</div>
		<div v-if="streaming" class="message__streamed-sources">
			<NcChip v-for="(source, index) in parsedSources"
				:key="source"
				:text="source"
				no-close
				:variant="index === parsedSources.length - 1 ? 'primary' : 'secondary'"
				style="display: block; margin-bottom: 0.5em;" />
		</div>
		<NcRichText class="message__content"
			:text="streaming ? streamedMessageContent : message.content"
			:use-extended-markdown="true"
			:reference-limit="1"
			:references="references"
			:autolink="true" />
		<AudioDisplay v-for="a in audioAttachments"
			:key="a.type + '-' + a.file_id"
			class="message__content"
			:autoplay="message.autoPlay"
			:file-id="a.file_id"
			:task-id="message.role === 'human' ? undefined : (a.ocp_task_id ?? message.ocp_task_id)"
			:is-output="isOutput" />
		<div v-if="fileAttachments.length" class="message__content message__files">
			<FileDisplay v-for="f in fileAttachments"
				:key="f.type + '-' + f.file_id"
				:file-id="f.file_id"
				:task-id="message.role === 'human' ? undefined : (f.ocp_task_id ?? message.ocp_task_id)"
				:is-output="isOutput"
				:clickable="true"
				@click="onPreviewClick(f)" />
		</div>
	</div>
</template>

<script>
import AssistantIcon from '../icons/AssistantIcon.vue'

import NcAvatar from '@nextcloud/vue/components/NcAvatar'
import NcDateTime from '@nextcloud/vue/components/NcDateTime'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcPopover from '@nextcloud/vue/components/NcPopover'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcChip from '@nextcloud/vue/components/NcChip'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import { NcRichText } from '@nextcloud/vue/components/NcRichText'

import MessageActions from './MessageActions.vue'
import AudioDisplay from '../fields/AudioDisplay.vue'
import { ToolInformationIcon } from '../icons/aliases.js'
import ChevronRightSymbol from '@material-symbols/svg-700/outlined/chevron_right.svg?raw'

import { getCurrentUser } from '@nextcloud/auth'
import { showSuccess } from '@nextcloud/dialogs'
import { generateOcsUrl } from '@nextcloud/router'
import axios from '@nextcloud/axios'
import { SHAPE_TYPE_NAMES } from '../../constants.js'
import FileDisplay from '../fields/FileDisplay.vue'
import { getRevealLength, STREAM_REVEAL_STEP_MS } from './streamReveal.js'

const PLAIN_URL_PATTERN = /(?:\s|^|\()((?:https?:\/\/)(?:[-A-Z0-9+_.]+(?::[0-9]+)?(?:\/[-A-Z0-9+&@#%?=~_|!:,.;()]*)*))(?:\s|$|\))/ig
const MARKDOWN_LINK_PATTERN = /\[[-A-Z0-9+&@#%?=~_|!:,.;()]+\]\(((?:https?:\/\/)(?:[-A-Z0-9+_.]+(?::[0-9]+)?(?:\/[-A-Z0-9+&@#%?=~_|!:,.;]*)*))\)/ig

export default {
	name: 'ChatMessage',

	components: {
		AudioDisplay,
		FileDisplay,
		AssistantIcon,

		NcAvatar,
		NcDateTime,
		NcLoadingIcon,
		NcRichText,
		NcPopover,
		NcButton,
		NcIconSvgWrapper,
		ToolInformationIcon,

		MessageActions,
		NcChip,
	},

	props: {
		// { id: number, session_id: number, role: string, content: string, timestamp: number, sources: string, reasoning: string }
		message: {
			type: Object,
			required: true,
		},
		showChatAbout: {
			type: Boolean,
			default: false,
		},
		chatAboutLoading: {
			type: Boolean,
			default: false,
		},
		showRegenerate: {
			type: Boolean,
			default: false,
		},
		deleteLoading: {
			type: Boolean,
			default: false,
		},
		regenerateLoading: {
			type: Boolean,
			default: false,
		},
		newMessageLoading: {
			type: Boolean,
			default: false,
		},
		streaming: {
			type: Boolean,
			default: false,
		},
		informationSourceNames: {
			type: Object,
			default: null,
		},
		// kept by the parent so that it survives the switch from the streamed to the stored message
		reasoningExpanded: {
			type: Boolean,
			default: false,
		},
	},

	emits: ['chat-about', 'delete', 'regenerate', 'update:reasoningExpanded'],

	data: () => {
		return {
			displayName: getCurrentUser()?.displayName ?? getCurrentUser()?.uid ?? t('assistant', 'You'),
			userId: getCurrentUser()?.uid ?? t('assistant', 'You'),
			showMessageActions: false,
			// we could initialize this with undefined but then NcRichText will try to find links
			// and resolve them before we had a chance to do so, resulting in unnecessary requests to references/resolve
			// with [] we inhibit the extract+resolve mechanism on NcRichText
			// TODO This can be removed (and all the custom extract+resolve logic) when fixed in NcRichText
			references: [],
			streamedMessageContent: '',
			// never filled: no reference resolution for links in the reasoning, see references
			reasoningReferences: [],
			chevronSvg: ChevronRightSymbol,
		}
	},

	computed: {
		parsedSources() {
			if (!this.message.sources || ['', '[]'].includes(this.message.sources)) {
				return []
			}
			let parsedSources = JSON.parse(this.message.sources)
			parsedSources = parsedSources.map((source) => this.getSourceString(source))
			return [...new Set(parsedSources)]
		},
		hasAttachments() {
			return this.message.attachments?.length > 0
		},
		audioAttachments() {
			return this.message.attachments?.filter(a => a.type === SHAPE_TYPE_NAMES.Audio) ?? []
		},
		fileAttachments() {
			return this.message.attachments?.filter(a => a.type === SHAPE_TYPE_NAMES.File) ?? []
		},
		isOutput() {
			return this.message.role === 'assistant'
		},
		reasoningId() {
			return 'message-reasoning-' + (this.streaming ? 'streaming' : this.message.id)
		},
		reasoningToggleLabel() {
			if (this.reasoningExpanded) {
				return t('assistant', 'Hide reasoning')
			}
			// only the reasoning has arrived so far: the model is still thinking
			if (this.streaming && !this.streamedMessageContent) {
				return t('assistant', 'Reasoning…')
			}
			return t('assistant', 'Show reasoning')
		},
	},

	watch: {
		// Pseudo streaming: reveal the received text progressively.
		// Immediate, so the text received before this component was mounted (the first chunk) is shown too.
		'message.content': {
			immediate: true,
			handler(messageContent) {
				if (!this.streaming) {
					return
				}
				this.revealStreamedContent(messageContent ?? '')
			},
		},
	},

	mounted() {
		this.fetch()
	},

	beforeUnmount() {
		clearTimeout(this.revealTimer)
	},

	methods: {
		revealStreamedContent(content) {
			clearTimeout(this.revealTimer)
			const shown = this.streamedMessageContent
			// if the new content does not continue the displayed text, show it all at once
			const fromLength = content.startsWith(shown) ? shown.length : content.length
			const receivedAt = Date.now()
			const step = () => {
				const length = getRevealLength(content, fromLength, Date.now() - receivedAt)
				this.streamedMessageContent = content.slice(0, length)
				if (length < content.length) {
					this.revealTimer = setTimeout(step, STREAM_REVEAL_STEP_MS)
				}
			}
			step()
		},
		copyMessage(message) {
			navigator.clipboard.writeText(message)
			showSuccess(t('assistant', 'Message copied to clipboard'))
		},
		fetch() {
			if (!this.message.content) {
				return
			}
			const urlMatch = (new RegExp(PLAIN_URL_PATTERN).exec(this.message.content.trim()))
			const mdMatch = (new RegExp(MARKDOWN_LINK_PATTERN).exec(this.message.content.trim()))
			const firstMatch = urlMatch
				? urlMatch[1].replaceAll(/[).,:;!?]+$/g, '')
				: mdMatch
					? mdMatch[1]
					: false
			if (firstMatch) {
				axios.get(generateOcsUrl('references/resolve') + `?reference=${encodeURIComponent(firstMatch)}`)
					.then((response) => {
						this.references = Object.values(response.data.ocs.data.references)
					})
					.catch((error) => {
						console.error('Failed to extract references', error)
					})
			}
		},
		getSourceString(source) {
			if (source.startsWith('mcp_')) {
				return t('assistant', 'MCP server: {tool_id}', { tool_id: source.substring('mcp_'.length) })
			}
			return this.informationSourceNames[source] ? this.informationSourceNames[source] : source
		},
		toViewerPath(path) {
			// `/userId/files/foo` -> `/foo` (Viewer expects a user-files-relative path)
			const match = /^\/[^/]+\/files(\/.*)$/.exec(path)
			return match ? match[1] : path
		},
		onPreviewClick(file) {
			if (file.file_id === null) {
				return
			}

			if (this.isOutput) {
				const url = generateOcsUrl('/apps/assistant/api/v1/task/{taskId}/file/{fileId}/save', {
					taskId: file.ocp_task_id ?? this.message.ocp_task_id,
					fileId: file.file_id,
				})
				return axios.post(url).then(response => {
					const savedPath = response.data.ocs.data.path
					console.debug('[assistant] view output file', savedPath)
					OCA?.Viewer?.open({ path: savedPath })
				}).catch(error => {
					console.error(error)
				})
			}

			const url = generateOcsUrl('/apps/assistant/api/v1/file/{fileId}/info', { fileId: file.file_id })
			return axios.get(url).then(response => {
				const path = this.toViewerPath(response.data.ocs.data.path)
				console.debug('[assistant] view input file', path)
				OCA?.Viewer?.open({ path })
			}).catch(error => {
				console.error(error)
			})
		},
	},
}
</script>

<style lang="scss" scoped>
.message {
	border-radius: var(--border-radius-large);
	padding: 0.5em;
	position: relative;

	&:hover {
		background-color: var(--color-background-hover);
	}

	&__header {
		display: flex;
		flex-direction: row;
		flex-wrap: wrap;
		align-items: center;
		justify-content: space-between;

		&__role {
			display: flex;
			flex-direction: row;
			align-items: center;
			gap: 0.5em;

			&__name {
				font-weight: bold;
			}

			:deep(.assistant-icon) {
				height: 100%;
			}
		}

		&__timestamp {
			color: var(--color-text-maxcontrast);
		}
	}

	&__streamed-sources,
	&__streamed-reasoning,
	&__reasoning {
		margin-left: 2.6em;
	}

	&__reasoning {
		margin-bottom: var(--default-grid-baseline);

		// nested to win over the color of NcButton's tertiary variant
		.message__reasoning__toggle {
			color: var(--color-text-maxcontrast);
			// align the chevron with the text of the answer
			margin-inline-start: calc(var(--default-grid-baseline) * -2);
		}

		&__chevron {
			transition: transform var(--animation-quick);

			&--expanded {
				transform: rotate(90deg);
			}

			@media (prefers-reduced-motion: reduce) {
				transition: none;
			}
		}

		&__text {
			margin-block: var(--default-grid-baseline) calc(var(--default-grid-baseline) * 2);
			padding-inline-start: calc(var(--default-grid-baseline) * 3);
			border-inline-start: 2px solid var(--color-border);
			color: var(--color-text-maxcontrast);

			:deep(ol), :deep(ul) {
				margin-left: 1em;
			}
		}
	}

	&__content {
		margin-left: 2.6em;
		overflow: auto;

		:deep(ol) {
			margin-left: 1em;
		}

		:deep(.widget-default), :deep(.widget-custom) {
			width: auto !important;
		}
	}

	&__files {
		display: flex;
		flex-direction: row;
		flex-wrap: wrap;
		gap: 0.5em;
	}
}
</style>

<style lang="scss">
.toolinfo_popover_inner {
	margin: 12px;
	h6 {
		margin: 2px;
	}
	ul {
		list-style-type: disc;
		padding-left: 18px;
	}
}
</style>
