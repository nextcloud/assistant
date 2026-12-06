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
		<DocumentPreviews v-if="multimodalChatAvailable && (attachedFileIds.length > 0 || pendingUploads.length > 0)"
			:files="attachedFiles"
			:uploads="pendingUploads"
			@delete="onDeleteAttachedFile" />
		<p v-if="multimodalChatAvailable && attachedFileIds.length > maxAttachedFiles"
			class="input-area__limit"
			role="alert">
			{{ n('assistant', 'You can attach up to %n file to a message', 'You can attach up to %n files to a message', maxAttachedFiles) }}
		</p>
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
			<NcRichContenteditable ref="richContenteditable"
				:class="{ 'input-area__thinking': loading.llmGeneration }"
				:model-value="chatContent"
				:auto-complete="() => {}"
				:link-auto-complete="false"
				:disabled="disabled"
				:placeholder="placeholder"
				:aria-label="placeholder"
				:maxlength="64_000"
				:multiline="isMobile"
				dir="auto"
				@paste="onPaste"
				@update:model-value="$emit('update:chatContent', $event)"
				@submit="onSubmitText" />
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

import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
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
	},

	emits: [
		'update:chatContent',
		'submit',
		'submit-audio',
		'background-notify',
		'cancel-generation',
	],

	data() {
		return {
			placeholderText: t('assistant', 'Type a message…'),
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
			// file ID -> file name, for the files whose name is known locally
			attachedFileNames: {},
			// { key, name } of the files that are being uploaded
			pendingUploads: [],
			maxAttachedFiles: MAX_ATTACHED_FILES,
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
		attachedFiles() {
			return this.attachedFileIds.map(id => ({ id, name: this.attachedFileNames[id] ?? null }))
		},
		/**
		 * Whether files can be attached right now (by the attach menu, by drag and drop or by pasting)
		 */
		canAttachFiles() {
			return this.multimodalChatAvailable && !this.disabled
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
				: this.placeholderText
		},
		notifyBtnTitle() {
			return this.isNotifyEnabled
				? this.notifyEnabledTitle
				: this.notifyDisabledTitle
		},
	},

	watch: {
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
				this.attachedFileNames = {}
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
		/**
		 * Attach files that were dropped on the chat or pasted
		 *
		 * @param {FileList|File[]} files the files to attach
		 * @return {boolean} false if files can't be attached right now
		 */
		attachFiles(files) {
			if (!this.canAttachFiles || !files || files.length === 0) {
				return false
			}
			this.uploadFiles(files)
			this.focus()
			return true
		},
		uploadFiles(files) {
			if (!files || files.length === 0) {
				return Promise.resolve()
			}
			this.isUploading = true
			const uploads = Array.from(files).map((file, index) => ({
				key: Date.now() + '-' + index + '-' + file.name,
				name: file.name,
				file,
			}))
			this.pendingUploads = [...this.pendingUploads, ...uploads.map(({ key, name }) => ({ key, name }))]
			// a failing file does not drop the others
			return Promise.allSettled(uploads.map(upload => uploadInputFile(upload.file)))
				.then((results) => {
					const uploaded = results
						.map((result, index) => ({ result, name: uploads[index].name }))
						.filter(({ result }) => result.status === 'fulfilled')
						.map(({ result, name }) => ({ fileId: result.value.data.ocs.data.fileId, name }))
					this.attachedFileNames = {
						...this.attachedFileNames,
						...Object.fromEntries(uploaded.map(({ fileId, name }) => [fileId, name])),
					}
					// keep the order in which the files were given
					this.attachedFileIds = [...this.attachedFileIds, ...uploaded.map(({ fileId }) => fileId)]
					const failed = results.filter(result => result.status === 'rejected')
					if (failed.length > 0) {
						showError(t('assistant', 'Could not upload the file'))
						failed.forEach(result => console.error(result.reason))
					}
				})
				.finally(() => {
					const keys = uploads.map(upload => upload.key)
					this.pendingUploads = this.pendingUploads.filter(pending => !keys.includes(pending.key))
					this.isUploading = this.pendingUploads.length > 0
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
				this.attachedFileNames = {
					...this.attachedFileNames,
					...Object.fromEntries(nodes.map(node => [node.fileid, node.basename])),
				}
				this.attachedFileIds = Array.from(new Set([...this.attachedFileIds, ...fileIds]))
			}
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

	&__limit {
		margin: 0;
		color: var(--color-error-text);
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
