<!--
  - SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div v-if="message.content || message.reasoning || streamedMessageContent || parsedSources.length || hasAttachments"
		class="message"
		:class="{
			'message--human': isHuman,
			'message--group-start': groupStart,
		}">
		<MessageActions class="message__actions"
			:timestamp="message.timestamp ?? 0"
			:show-chat-about="showChatAbout"
			:chat-about-loading="chatAboutLoading"
			:show-regenerate="showRegenerate"
			:delete-loading="deleteLoading"
			:regenerate-loading="regenerateLoading"
			@chat-about="$emit('chat-about')"
			@copy="copyMessage(message.content)"
			@regenerate="$emit('regenerate')"
			@delete="$emit('delete')" />
		<div class="message__gutter">
			<!-- we change the user prop when newMessageLoading changes to re-render the avatar without the icon template -->
			<NcAvatar v-if="groupStart"
				:user="isHuman ? (newMessageLoading ? '' : userId) : 'Nextcloud Assistant'"
				:display-name="authorName"
				:is-no-user="message.role === 'assistant'"
				:hide-status="true">
				<template v-if="(isHuman && newMessageLoading) || message.role === 'assistant'" #icon>
					<NcLoadingIcon v-if="(isHuman && newMessageLoading) || streaming" :size="32" />
					<AssistantIcon v-else-if="message.role === 'assistant'" :size="20" />
				</template>
			</NcAvatar>
			<!-- follow-up message in a group: no avatar, only the sending/streaming indicator -->
			<NcLoadingIcon v-else-if="(isHuman && newMessageLoading) || streaming" :size="20" />
		</div>
		<div class="message__body">
			<div v-if="groupStart || (parsedSources.length && !streaming)" class="message__header">
				<div v-if="groupStart" class="message__header__name">
					{{ authorName }}
				</div>
				<div class="message__header__info">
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
			<!-- audio-only messages of the user have no text, don't show an empty bubble -->
			<NcRichText v-if="!isHuman || message.content"
				class="message__content"
				:text="streaming ? streamedMessageContent : message.content"
				:use-extended-markdown="true"
				:reference-limit="1"
				:references="references"
				:autolink="true" />
			<AudioDisplay v-for="a in audioAttachments"
				:key="a.type + '-' + a.file_id"
				class="message__attachment"
				:autoplay="message.autoPlay"
				:file-id="a.file_id"
				:task-id="message.role === 'human' ? undefined : (a.ocp_task_id ?? message.ocp_task_id)"
				:is-output="isOutput" />
			<div v-if="fileAttachments.length" class="message__attachment message__files">
				<FileDisplay v-for="f in fileAttachments"
					:key="f.type + '-' + f.file_id"
					:file-id="f.file_id"
					:task-id="message.role === 'human' ? undefined : (f.ocp_task_id ?? message.ocp_task_id)"
					:is-output="isOutput"
					:clickable="true"
					@click="onPreviewClick(f)" />
			</div>
			<SourceCards v-if="sourceReferences.length && !streaming"
				class="message__content"
				:references="sourceReferences" />
		</div>
	</div>
</template>

<script>
import AssistantIcon from '../icons/AssistantIcon.vue'

import NcAvatar from '@nextcloud/vue/components/NcAvatar'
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
import { generateOcsUrl, getBaseUrl } from '@nextcloud/router'
import axios from '@nextcloud/axios'
import { SHAPE_TYPE_NAMES } from '../../constants.js'
import FileDisplay from '../fields/FileDisplay.vue'
import SourceCards from './SourceCards.vue'
import { getLinks } from './messageLinks.js'
import { getItemLink, getItemName } from './sourceLinks.js'

// at most this many links of an answer are shown as source cards
const MAX_SOURCE_CARDS = 10

export default {
	name: 'ChatMessage',

	components: {
		AudioDisplay,
		FileDisplay,
		AssistantIcon,

		NcAvatar,
		NcLoadingIcon,
		NcRichText,
		NcPopover,
		NcButton,
		NcIconSvgWrapper,
		ToolInformationIcon,

		MessageActions,
		NcChip,
		SourceCards,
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
		// first message of a group of consecutive messages of the same author: shows the avatar and name
		groupStart: {
			type: Boolean,
			default: true,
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
			// we could initialize this with undefined but then NcRichText will try to find links
			// and resolve them before we had a chance to do so, resulting in unnecessary requests to references/resolve
			// with [] we inhibit the extract+resolve mechanism on NcRichText
			// TODO This can be removed (and all the custom extract+resolve logic) when fixed in NcRichText
			references: [],
			// the link shown as a reference widget
			widgetLink: null,
			// references of the Nextcloud items the answer links to, shown as cards
			sourceReferences: [],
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
		isHuman() {
			return this.message.role === 'human'
		},
		authorName() {
			return this.isHuman ? this.displayName : t('assistant', 'Nextcloud Assistant')
		},
	},

	watch: {
		// Pseudo streaming
		'message.content': async function(messageContent, oldMessageContent) {
			if (!this.streaming) {
				return
			}
			if (oldMessageContent) {
				this.streamedMessageContent = oldMessageContent
				messageContent = messageContent.replace(oldMessageContent, '')
			}
			let cachedStreamedMessageContent
			for (const char of messageContent.split('')) {
				this.streamedMessageContent += char
				cachedStreamedMessageContent = this.streamedMessageContent
				await new Promise(resolve => setTimeout(resolve, 5))
				if (cachedStreamedMessageContent !== this.streamedMessageContent) {
					break
				}
			}
		},
	},

	mounted() {
		this.fetch()
	},

	methods: {
		copyMessage(message) {
			navigator.clipboard.writeText(message)
			showSuccess(t('assistant', 'Message copied to clipboard'))
		},
		async fetch() {
			if (!this.message.content) {
				return
			}
			const links = getLinks(this.message.content)
			if (links.length === 0) {
				return
			}
			// answers of the assistant get a card for each Nextcloud item they link to
			const itemLinks = this.message.role === 'assistant' ? this.getItemLinks(links) : []
			if (itemLinks.length === 0) {
				this.loadReferenceWidget(links[0])
				return
			}
			// load the widget of an external link right away, resolving the cards can take a while
			const externalLink = links.find((link) => !this.isInternalLink(link))
			if (externalLink) {
				this.loadReferenceWidget(externalLink)
			}
			const itemReferences = await this.resolveItemLinks(itemLinks)
			this.sourceReferences = itemLinks
				.map((link) => itemReferences[link])
				.filter((reference) => this.canShowAsCard(reference))
			// next to source cards, the widget shows the first link that is external, a file the user cannot access
			// or an item without a name for a card
			// without any card, it shows the first link
			const baseUrl = getBaseUrl()
			const widgetLink = this.sourceReferences.length === 0
				? links[0]
				: links.find((link) => !this.isInternalLink(link)
					|| this.needsWidget(itemReferences[getItemLink(link, baseUrl)]))
			if (widgetLink && widgetLink !== externalLink) {
				this.loadReferenceWidget(getItemLink(widgetLink, baseUrl) ?? widgetLink)
			}
		},
		/**
		 * Show a link as a reference widget, replaces the current one
		 *
		 * @param {string} link The link
		 */
		async loadReferenceWidget(link) {
			this.widgetLink = link
			try {
				const response = await axios.get(generateOcsUrl('references/resolve'), { params: { reference: link } })
				// ignore the response if another link has been chosen in the meantime
				if (this.widgetLink === link) {
					this.references = Object.values(response.data.ocs.data.references)
				}
			} catch (error) {
				console.error('Failed to extract references', error)
			}
		},
		isInternalLink(link) {
			return link.startsWith(getBaseUrl() + '/')
		},
		/**
		 * Get the links to items in this Nextcloud that an app knows (files, Deck cards, Talk conversations…)
		 *
		 * @param {string[]} links The links of the answer
		 * @return {string[]} At most MAX_SOURCE_CARDS links, without duplicates
		 */
		getItemLinks(links) {
			const baseUrl = getBaseUrl()
			return [...new Set(links.map((link) => getItemLink(link, baseUrl)).filter(Boolean))]
				.slice(0, MAX_SOURCE_CARDS)
		},
		/**
		 * Resolve the links to Nextcloud items
		 *
		 * @param {string[]} itemLinks The links, see getItemLinks
		 * @return {Promise<object>} The references by link, empty if the request failed
		 */
		async resolveItemLinks(itemLinks) {
			try {
				const response = await axios.post(generateOcsUrl('references/resolve'), {
					references: itemLinks,
					limit: itemLinks.length,
				})
				return response.data.ocs.data.references
			} catch (error) {
				console.error('Failed to resolve the sources of the message', error)
				return {}
			}
		},
		isAccessibleItem(reference) {
			// only links that an app resolved, not generic link previews, and only items the user can access
			return !!reference
				&& reference.richObjectType !== 'open-graph'
				&& reference.accessible !== false
		},
		canShowAsCard(reference) {
			return this.isAccessibleItem(reference) && getItemName(reference) !== null
		},
		needsWidget(reference) {
			const isInaccessibleFile = reference?.richObjectType === 'file' && reference.accessible === false
			return isInaccessibleFile || (this.isAccessibleItem(reference) && !this.canShowAsCard(reference))
		},
		getSourceString(source) {
			if (source.startsWith('mcp_')) {
				return t('assistant', 'MCP server: {tool_id}', { tool_id: source.substring('mcp_'.length) })
			}
			// a tool this version does not know yet: show its technical name in a readable way
			return this.informationSourceNames[source] || this.toWords(source)
		},
		toWords(toolName) {
			const words = toolName.replace(/[_\s]+/g, ' ').trim()
			return words.charAt(0).toUpperCase() + words.slice(1)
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
	--message-avatar-size: 32px;
	display: flex;
	gap: calc(var(--default-grid-baseline) * 3);
	border-radius: var(--border-radius-large);
	padding: var(--default-grid-baseline) calc(var(--default-grid-baseline) * 2);
	position: relative;

	&--group-start {
		padding-top: calc(var(--default-grid-baseline) * 2);
	}

	// only keyboard focus, a button clicked with the mouse keeps its focus
	&:hover,
	&:has(:focus-visible) {
		background-color: var(--color-background-hover);
	}

	// time and actions only show up on hover or keyboard focus,
	// they stay in the accessibility tree and reachable with the keyboard
	&__actions {
		opacity: 0;
		pointer-events: none;
		transition: opacity var(--animation-quick);

		@media (prefers-reduced-motion: reduce) {
			transition: none;
		}
	}

	&:hover &__actions,
	&:has(:focus-visible) &__actions {
		opacity: 1;
		pointer-events: auto;
	}

	&__gutter {
		flex: 0 0 var(--message-avatar-size);
		display: flex;
		justify-content: center;

		:deep(.assistant-icon) {
			height: 100%;
		}
	}

	&__body {
		flex: 1 1 auto;
		min-width: 0;
		display: flex;
		flex-direction: column;
		align-items: flex-start;
		gap: var(--default-grid-baseline);

		> * {
			max-width: 100%;
		}
	}

	&__header {
		display: flex;
		align-items: center;
		gap: calc(var(--default-grid-baseline) * 2);
		min-height: var(--message-avatar-size);

		&__name {
			font-weight: bold;
		}

		&__info {
			display: flex;
			gap: var(--default-grid-baseline);
		}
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
		align-self: stretch;
		overflow: auto;

		:deep(ol) {
			margin-left: 1em;
		}

		:deep(.widget-default), :deep(.widget-custom) {
			width: auto !important;
		}
	}

	// the user's own messages get a subtle bubble, the answers stay full width
	&--human &__content {
		align-self: flex-start;
		box-sizing: border-box;
		padding: calc(var(--default-grid-baseline) * 2) calc(var(--default-grid-baseline) * 3);
		border-radius: var(--border-radius-container);
		background-color: var(--color-primary-element-light);
		color: var(--color-primary-element-light-text);
		overflow-wrap: anywhere;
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
