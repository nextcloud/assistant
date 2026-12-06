<!--
  - SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="input-area">
		<div v-if="loading.llmGeneration && notifyBannerDue && !notifyBannerDismissed"
			class="input-area__notify-banner"
			role="status">
			<span class="input-area__notify-banner__text">
				{{ notifyBannerText }}
			</span>
			<span class="input-area__notify-banner__actions">
				<NcButton class="input-area__notify-banner__notify"
					:title="notifyBtnTitle"
					variant="secondary"
					@click="$emit('background-notify')">
					<template #icon>
						<BellRingOutlineIcon v-if="isNotifyEnabled" />
						<BellOutlineIcon v-else />
					</template>
					{{ notifyBtnLabel }}
				</NcButton>
				<NcButton class="input-area__notify-banner__dismiss"
					:aria-label="dismissBtnAriaText"
					:title="dismissBtnAriaText"
					variant="tertiary"
					@click="dismissNotifyBanner">
					<template #icon>
						<CloseIcon :size="20" />
					</template>
				</NcButton>
			</span>
		</div>
		<DocumentPreviews v-if="multimodalChatAvailable && attachedFileIds.length > 0"
			:file-ids="attachedFileIds"
			@delete="onDeleteAttachedFile" />
		<div class="input-area__row">
			<input v-if="multimodalChatAvailable"
				ref="fileInput"
				type="file"
				multiple
				style="display: none;"
				@cancel.stop
				@change="onUploadFileSelected">
			<NcActions v-if="multimodalChatAvailable"
				class="input-area__attach"
				:aria-label="attachFileAriaText"
				:disabled="disabled || isUploading">
				<NcActionButton :close-after-click="true"
					:disabled="isUploading"
					@click="onUploadFromDevice">
					<template #icon>
						<UploadOutlineIcon :size="20" />
					</template>
					{{ uploadFromDeviceText }}
				</NcActionButton>
				<NcActionButton :close-after-click="true"
					:disabled="isUploading"
					@click="onChooseFromNextcloud">
					<template #icon>
						<FolderPlusOutlineIcon :size="20" />
					</template>
					{{ chooseFromNextcloudText }}
				</NcActionButton>
				<template #icon>
					<NcLoadingIcon v-if="isUploading" :size="20" />
					<PlusIcon v-else :size="20" />
				</template>
			</NcActions>
			<div class="input-area__editor" @keydown.capture="onSlashKeydown">
				<div v-if="slashMenuOpen"
					:id="slashMenuId"
					class="input-area__slash-menu"
					role="listbox"
					:aria-label="slashMenuLabel">
					<div v-for="(taskType, index) in slashMatches"
						:id="slashOptionId(index)"
						:key="taskType.id"
						class="input-area__slash-option"
						:class="{ 'input-area__slash-option--active': index === slashActiveIndex }"
						role="option"
						:aria-selected="index === slashActiveIndex ? 'true' : 'false'"
						@mousedown.prevent
						@mousemove="slashActiveIndex = index"
						@click="selectSlashCommand(taskType)">
						<NcIconSvgWrapper class="input-area__slash-option__icon" :svg="slashIcon(taskType)" />
						<span class="input-area__slash-option__text">
							<span class="input-area__slash-option__name">{{ taskType.name }}</span>
							<span v-if="taskType.description" class="input-area__slash-option__description">{{ taskType.description }}</span>
						</span>
					</div>
				</div>
				<NcRichContenteditable ref="richContenteditable"
					:class="{ 'input-area__thinking': loading.llmGeneration }"
					:model-value="chatContent"
					:auto-complete="() => {}"
					:link-autocomplete="false"
					:disabled="disabled"
					:placeholder="placeholder"
					:aria-label="ariaLabel"
					:maxlength="64_000"
					:multiline="isMobile"
					dir="auto"
					v-bind="slashMenuAria"
					@paste="onPaste"
					@update:model-value="$emit('update:chatContent', $event)"
					@submit="onSubmitText" />
			</div>
			<div class="input-area__button-box">
				<NcButton v-if="loading.llmGeneration"
					ref="stopGenerationButton"
					class="input-area__button-box__button"
					:aria-label="cancelGenerationAriaText"
					:title="cancelGenerationAriaText"
					variant="primary"
					@click="$emit('cancel-generation')">
					<template #icon>
						<StopIcon :size="20" />
					</template>
				</NcButton>
				<NcButton v-else-if="!audioChatAvailable || chatContent || disabled"
					class="input-area__button-box__button"
					:aria-label="submitBtnAriaText"
					:disabled="disabled || isUploading || !chatContent.trim() || chatContentTooLong"
					variant="primary"
					@click="onSubmitText">
					<template #icon>
						<SendIcon :size="20" />
					</template>
				</NcButton>
				<AudioRecorderWrapper v-else
					v-model:is-recording="isRecording"
					:compact="true"
					:disabled="disabled"
					@new-recording="onNewRecording" />
			</div>
		</div>
	</div>
</template>

<script>
import BellOutlineIcon from 'vue-material-design-icons/BellOutline.vue'
import BellRingOutlineIcon from 'vue-material-design-icons/BellRingOutline.vue'
import CloseIcon from 'vue-material-design-icons/Close.vue'
import FolderPlusOutlineIcon from 'vue-material-design-icons/FolderPlusOutline.vue'
import PlusIcon from 'vue-material-design-icons/Plus.vue'
import SendIcon from 'vue-material-design-icons/Send.vue'
import StopIcon from 'vue-material-design-icons/Stop.vue'
import UploadOutlineIcon from 'vue-material-design-icons/UploadOutline.vue'

import ArticleSymbol from '@material-symbols/svg-700/outlined/article.svg?raw'
import ChatSymbol from '@material-symbols/svg-700/outlined/chat.svg?raw'
import ContentPasteSearchSymbol from '@material-symbols/svg-700/outlined/content_paste_search.svg?raw'
import DescriptionSymbol from '@material-symbols/svg-700/outlined/description.svg?raw'
import GraphicEqSymbol from '@material-symbols/svg-700/outlined/graphic_eq.svg?raw'
import ImageSymbol from '@material-symbols/svg-700/outlined/image.svg?raw'
import MoreHorizSymbol from '@material-symbols/svg-700/outlined/more_horiz.svg?raw'
import TranslateSymbol from '@material-symbols/svg-700/outlined/translate.svg?raw'

import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcRichContenteditable from '@nextcloud/vue/components/NcRichContenteditable'

import AudioRecorderWrapper from '../fields/AudioRecorderWrapper.vue'
import DocumentPreviews from './DocumentPreviews.vue'

import isMobile from '../../mixins/isMobile.js'
import { generateOcsUrl } from '@nextcloud/router'
import axios from '@nextcloud/axios'
import { getFilePickerBuilder, showError } from '@nextcloud/dialogs'
import { loadState } from '@nextcloud/initial-state'
import { MAX_ATTACHED_FILES, MAX_TEXT_INPUT_LENGTH } from '../../constants.js'
import { uploadInputFile } from '../../utils.js'

const SLASH_CATEGORY_ICONS = {
	chat: ChatSymbol,
	context: ContentPasteSearchSymbol,
	text: ArticleSymbol,
	image: ImageSymbol,
	translate: TranslateSymbol,
	audio: GraphicEqSymbol,
	generate: DescriptionSymbol,
}

/**
 * Lower-case a string and drop everything that is not a letter or a digit,
 * so that "/generate-image" matches "Generate image"
 *
 * @param {string} value the string to normalize
 * @return {string}
 */
const normalizeSlashText = (value) => (value ?? '').toLocaleLowerCase().replace(/[^\p{L}\p{N}]/gu, '')

let slashMenuCounter = 0

/*
maxlength calculation (just a rough estimate):
- 1600 characters
- ~400 words
- ~300 tokens
*/

export default {
	name: 'InputArea',

	components: {
		AudioRecorderWrapper,
		BellOutlineIcon,
		BellRingOutlineIcon,
		CloseIcon,
		DocumentPreviews,
		FolderPlusOutlineIcon,
		PlusIcon,
		SendIcon,
		StopIcon,
		UploadOutlineIcon,
		NcActionButton,
		NcActions,
		NcButton,
		NcIconSvgWrapper,
		NcLoadingIcon,
		NcRichContenteditable,
	},

	mixins: [
		isMobile,
	],

	props: {
		chatContent: {
			type: String,
			required: true,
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
				taskPosition: null,
			}),
		},
		isNotifyEnabled: {
			type: Boolean,
			default: false,
		},
		/**
		 * Task types that can be opened by typing "/" at the start of the message
		 */
		slashTaskTypes: {
			type: Array,
			default: () => [],
		},
	},

	emits: [
		'update:chatContent',
		'submit',
		'submit-audio',
		'background-notify',
		'cancel-generation',
		'slash-command',
	],

	data() {
		return {
			placeholderText: t('assistant', 'Type a message…'),
			slashPlaceholderText: t('assistant', 'Type a message or / for tools…'),
			slashMenuLabel: t('assistant', 'Tools'),
			slashMenuId: 'assistant-slash-menu-' + (++slashMenuCounter),
			slashMenuDismissed: false,
			slashActiveIndex: 0,
			thinkingText: t('assistant', 'Processing…'),
			scheduledText: t('assistant', 'Waiting…'),
			submitBtnAriaText: t('assistant', 'Submit'),
			notifyBannerText: t('assistant', 'You can close this page. Do you want to be notified when the reply is ready?'),
			notifyBtnLabel: t('assistant', 'Get notified'),
			notifyDisabledTitle: t('assistant', 'No notification'),
			notifyEnabledTitle: t('assistant', 'You will be notified'),
			dismissBtnAriaText: t('assistant', 'Dismiss'),
			notifyBannerDismissed: false,
			notifyBannerDue: false,
			notifyBannerTimer: null,
			cancelGenerationAriaText: t('assistant', 'Stop generating'),
			attachFileAriaText: t('assistant', 'Attach a file'),
			uploadFromDeviceText: t('assistant', 'Upload from device'),
			chooseFromNextcloudText: t('assistant', 'Select from Nextcloud'),
			isRecording: false,
			isUploading: false,
			attachedFileIds: [],
			audioChatAvailable: loadState('assistant', 'audio_chat_available', false),
			multimodalChatAvailable: loadState('assistant', 'multimodal_chat_available', false),
			picker: (callback) => getFilePickerBuilder(t('assistant', 'Choose a file'))
				.setMultiSelect(true)
				.allowDirectories(false)
				.addButton({
					id: 'choose-input-file',
					label: t('assistant', 'Choose'),
					variant: 'primary',
					callback: callback(),
				})
				.build(),
		}
	},

	computed: {
		disabled() {
			return this.loading.llmGeneration || this.loading.olderMessages || this.loading.initialMessages || this.loading.newHumanMessage || this.loading.newSession
		},
		chatContentTooLong() {
			return this.chatContent.length > MAX_TEXT_INPUT_LENGTH || this.attachedFileIds.length > MAX_ATTACHED_FILES
		},
		placeholder() {
			return this.loading.llmGeneration
				? this.loading.llmRunning
					? this.thinkingText
					: this.scheduledText
						+ ((this.loading.taskPosition !== null && this.loading.taskPosition !== undefined)
							? ' ' + t('assistant', 'Task position: {position}', { position: this.loading.taskPosition })
							: '')
				: this.idlePlaceholder
		},
		idlePlaceholder() {
			return this.slashTaskTypes.length > 0
				? this.slashPlaceholderText
				: this.placeholderText
		},
		ariaLabel() {
			// the slash hint is exposed as aria-placeholder, keep the label short
			return this.placeholder === this.idlePlaceholder
				? this.placeholderText
				: this.placeholder
		},
		slashQuery() {
			if (this.slashTaskTypes.length === 0) {
				return null
			}
			const match = /^\/(\S*)/.exec(this.chatContent)
			// "/ something" is a message that starts with a slash, not a command
			if (!match || (match[1] === '' && this.chatContent.length > 1)) {
				return null
			}
			return match[1]
		},
		slashMatches() {
			if (this.slashQuery === null) {
				return []
			}
			const query = normalizeSlashText(this.slashQuery)
			if (query === '') {
				return this.slashTaskTypes
			}
			return this.slashTaskTypes
				.map((taskType, index) => {
					const name = normalizeSlashText(taskType.name)
					const words = (taskType.name ?? '').split(/\s+/).map(normalizeSlashText)
					// last segment of the ID, e.g. "ocr" in "core:image2text:ocr"
					const idPart = normalizeSlashText(taskType.id.split(':').pop())
					const rank = name === query || idPart === query
						? 0
						: name.startsWith(query)
							? 1
							: words.some(word => word.startsWith(query))
								? 2
								: name.includes(query)
									? 3
									: idPart.startsWith(query)
										? 4
										: null
					return { taskType, index, rank }
				})
				.filter(entry => entry.rank !== null)
				.sort((a, b) => a.rank - b.rank || a.index - b.index)
				.map(entry => entry.taskType)
		},
		slashMenuOpen() {
			return !this.disabled && !this.slashMenuDismissed && this.slashMatches.length > 0
		},
		slashMenuAria() {
			if (!this.slashMenuOpen) {
				return {}
			}
			return {
				'aria-haspopup': 'listbox',
				'aria-controls': this.slashMenuId,
				'aria-expanded': 'true',
				'aria-activedescendant': this.slashOptionId(this.slashActiveIndex),
			}
		},
		notifyBtnTitle() {
			return this.isNotifyEnabled
				? this.notifyEnabledTitle
				: this.notifyDisabledTitle
		},
	},

	watch: {
		chatContent(content) {
			// a dismissed menu comes back with the next command
			if (!content.startsWith('/')) {
				this.slashMenuDismissed = false
			}
		},
		slashQuery() {
			this.slashActiveIndex = 0
		},
		'loading.llmGeneration': function(generating) {
			clearTimeout(this.notifyBannerTimer)
			this.notifyBannerDue = false
			if (generating) {
				// quick generations finish before waiting becomes a problem
				this.notifyBannerTimer = setTimeout(() => {
					this.notifyBannerDue = true
				}, 12000)
				// the editor is disabled while generating: keep a focus anchor
				// inside the form so Escape stays scoped to it
				this.$nextTick(() => {
					this.$refs.stopGenerationButton?.$el?.focus()
				})
			} else {
				// the banner only makes sense for the current generation
				this.notifyBannerDismissed = false
				this.focus()
			}
		},
	},

	beforeUnmount() {
		clearTimeout(this.notifyBannerTimer)
	},

	mounted() {
		this.focus()
	},

	methods: {
		dismissNotifyBanner() {
			this.notifyBannerDismissed = true
		},
		onPaste(e) {
			if (!this.multimodalChatAvailable || e.clipboardData.files.length === 0) {
				return
			}
			e.preventDefault()
			this.uploadFiles(e.clipboardData.files)
		},
		focus() {
			this.$nextTick(() => {
				this.$refs.richContenteditable.focus()
			})
		},
		onNewRecording(blob) {
			const url = generateOcsUrl('/apps/assistant/api/v1/input-file')
			const formData = new FormData()
			formData.append('data', blob)
			formData.append('filename', 'chat-input.wav')
			axios.post(url, formData).then(response => {
				this.$emit('submit-audio', response.data.ocs.data.fileId)
			}).catch(error => {
				showError(
					t('assistant', 'Could not upload the recorded file')
					+ '. ' + t('assistant', 'Please try again and inform the server administrators if this issue persists.'),
				)
				console.error(error)
			})
		},
		onSubmitText(e) {
			if (!this.chatContentTooLong && !this.isUploading) {
				this.$emit('submit', this.attachedFileIds)
				this.attachedFileIds = []
			}
		},
		onUploadFromDevice() {
			this.$refs.fileInput.click()
		},
		onUploadFileSelected() {
			this.uploadFiles(this.$refs.fileInput.files)
				.finally(() => {
					this.$refs.fileInput.value = ''
				})
		},
		uploadFiles(files) {
			if (!files || files.length === 0) {
				return Promise.resolve()
			}
			this.isUploading = true
			return Promise.all(Array.from(files).map(f => uploadInputFile(f)))
				.then((responses) => {
					const fileIds = responses.map(response => response.data.ocs.data.fileId)
					this.attachedFileIds = [...this.attachedFileIds, ...fileIds]
				})
				.catch((error) => {
					showError(t('assistant', 'Could not upload the file'))
					console.error(error)
				})
				.finally(() => {
					this.isUploading = false
				})
		},
		async onChooseFromNextcloud() {
			await this.picker(this.pickerSubmitted).pick()
		},
		pickerSubmitted() {
			return (nodes) => {
				if (!nodes || nodes.length === 0 || !nodes[0].path) {
					showError(t('assistant', 'No file selected'))
					return
				}
				const fileIds = nodes.map(node => node.fileid)
				this.attachedFileIds = Array.from(new Set([...this.attachedFileIds, ...fileIds]))
			}
		},
		slashOptionId(index) {
			return this.slashMenuId + '-option-' + index
		},
		slashIcon(taskType) {
			return SLASH_CATEGORY_ICONS[taskType.category?.id] ?? MoreHorizSymbol
		},
		onSlashKeydown(event) {
			if (!this.slashMenuOpen || event.isComposing || event.altKey || event.ctrlKey || event.metaKey) {
				return
			}
			const count = this.slashMatches.length
			if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
				const step = event.key === 'ArrowDown' ? 1 : -1
				this.slashActiveIndex = (this.slashActiveIndex + step + count) % count
				this.$nextTick(() => {
					document.getElementById(this.slashOptionId(this.slashActiveIndex))
						?.scrollIntoView({ block: 'nearest' })
				})
			} else if ((event.key === 'Enter' || event.key === 'Tab') && !event.shiftKey) {
				this.selectSlashCommand(this.slashMatches[this.slashActiveIndex] ?? this.slashMatches[0])
			} else if (event.key === 'Escape') {
				this.slashMenuDismissed = true
			} else {
				return
			}
			event.preventDefault()
			event.stopPropagation()
		},
		selectSlashCommand(taskType) {
			// everything after the command becomes the input of the task
			const text = this.chatContent.replace(/^\/\S*\s*/, '')
			this.$emit('update:chatContent', '')
			this.$emit('slash-command', { taskTypeId: taskType.id, text })
		},
		onDeleteAttachedFile(fileId) {
			this.attachedFileIds = this.attachedFileIds.filter(id => id !== fileId)
		},
	},
}
</script>

<style lang="scss">
[id$='-tribute'][id*='nc-rich-contenteditable-'][role='listbox'] {
	z-index: 9999;
}
</style>

<style lang="scss" scoped>
:deep(.rich-contenteditable) {
	width: 100% !important;

	.rich-contenteditable__input {
		// TODO or fix in nc/vue
		padding-top: 4px !important;
		padding-bottom: 4px !important;

		min-height: var(--default-clickable-area) !important;
		line-height: 22px !important;
	}
}

:deep(.rich-contenteditable__input--disabled) {
	border-radius: var(--border-radius-large) !important;
	cursor: default !important;
}

.input-area {
	display: flex;
	flex-direction: column;
	gap: 4px;

	&__row {
		display: flex;
		flex-direction: row;
		align-items: end;
		gap: 4px;
	}

	:deep(&__thinking > div) {
		font-style: italic;
		animation: breathing 2s linear infinite normal;
	}
	@media (prefers-reduced-motion: reduce) {
		:deep(&__thinking > div) {
			animation: none;
		}
	}

	&__editor {
		position: relative;
		flex: 1 1 auto;
		min-width: 0;
	}

	&__slash-menu {
		position: absolute;
		inset-inline-start: 0;
		bottom: calc(100% + var(--default-grid-baseline));
		width: min(100%, 560px);
		z-index: 10;
		max-height: min(360px, 50vh);
		overflow-y: auto;
		padding: var(--default-grid-baseline);
		box-sizing: border-box;
		border: 1px solid var(--color-border);
		border-radius: var(--border-radius-container);
		background-color: var(--color-main-background);
		box-shadow: 0 1px 10px var(--color-box-shadow);
	}

	&__slash-option {
		display: flex;
		align-items: center;
		gap: calc(2 * var(--default-grid-baseline));
		min-height: var(--default-clickable-area);
		padding: var(--default-grid-baseline) calc(2 * var(--default-grid-baseline));
		box-sizing: border-box;
		border-radius: var(--border-radius-element);
		cursor: pointer;

		&--active {
			background-color: var(--color-background-hover);
		}

		&__icon {
			flex-shrink: 0;
		}

		&__text {
			display: flex;
			flex-direction: column;
			min-width: 0;
		}

		&__name {
			font-weight: bold;
		}

		&__name,
		&__description {
			overflow: hidden;
			text-overflow: ellipsis;
			white-space: nowrap;
		}

		&__description {
			color: var(--color-text-maxcontrast);
			font-size: var(--font-size-small);
		}
	}

	&__button-box {
		display: flex;
		flex-direction: column;
		justify-content: end;

		&__button {
			height: fit-content;
		}
	}

	&__notify-banner {
		display: flex;
		flex-direction: row;
		align-items: center;
		justify-content: space-between;
		gap: var(--default-grid-baseline);
		padding: 4px 4px 4px calc(2 * var(--default-grid-baseline));
		border-radius: var(--border-radius-large);
		background-color: var(--color-primary-element-light);
		color: var(--color-primary-element-light-text);

		&__text {
			flex: 1 1 auto;
			min-width: 0;
		}

		&__actions {
			display: flex;
			flex-direction: row;
			align-items: center;
			gap: var(--default-grid-baseline);
			flex-shrink: 0;
		}

		// the custom classes land on the NcButton root elements
		&__notify {
			background-color: transparent;
			color: var(--color-primary-element-light-text);
		}

		&__dismiss {
			background-color: transparent;
			color: var(--color-primary-element-light-text);
		}
	}
}

@keyframes breathing {
	0% {
		border-color: var(--color-main-text);
	}
	50% {
		border-color: var(--color-border-maxcontrast);
	}
	100% {
		border-color: var(--color-main-text);
	}
}
</style>
