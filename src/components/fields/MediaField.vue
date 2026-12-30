<!--
  - SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="media-field"
		:class="{
			draggedOver: isDraggedOver,
		}"
		@dragover="onDragOver"
		@dragenter="onDragEnter"
		@dragleave="onDragLeave"
		@drop="onDrop">
		<div v-if="!isOutput" class="label-row">
			<label class="field-label"
				:title="field.description">
				{{ field.name }}
			</label>
		</div>
		<div v-if="!isOutput"
			class="select-media">
			<UploadInputFileButton
				v-model:is-uploading="isUploading"
				:accept="acceptedMimeTypes"
				:label="t('assistant', 'Upload from device')"
				:disabled="value !== null || isRecording || isUploading"
				@files-uploaded="onFileUploaded" />
			<ChooseInputFileButton
				:label="t('assistant', 'Select from storage')"
				:picker-title="t('assistant', 'Pick a file')"
				:accept="acceptedMimeTypes"
				:disabled="value !== null || isRecording || isUploading"
				@files-chosen="onFileChosen" />
			<AudioRecorderWrapper v-if="isAudio"
				v-model:is-recording="isRecording"
				:disabled="value !== null || isUploading"
				@new-recording="onNewRecording" />
			<span class="drop-hint">
				{{ t('assistant', 'or drop a file here') }}
			</span>
		</div>
		<div v-if="value !== null"
			class="media-value"
			:class="{ row: isAudio, picture: isOutput && isImage }">
			<!--div>
				FILE: {{ value }} PATH: {{ filePath }}
			</div-->
			<component :is="displayComponent"
				:file-id="value"
				:task-id="providedCurrentTaskId()"
				:show-delete="false"
				:show-name="!(isOutput && isImage)"
				:is-output="isOutput"
				:clickable="true"
				@click="onPreviewClick" />
			<div v-if="isOutput"
				class="buttons">
				<NcButton
					:href="getDownloadUrl()"
					target="_blank"
					:aria-label="t('assistant', 'Download this media')"
					:title="t('assistant', 'Download this media')">
					<template #icon>
						<TrayArrowDownIcon :size="20" />
					</template>
				</NcButton>
				<NcButton
					:aria-label="t('assistant', 'Save this media')"
					:title="t('assistant', 'Save this media')"
					@click="onSave">
					<template #icon>
						<ContentSaveOutlineIcon :size="20" />
					</template>
				</NcButton>
				<NcButton
					:aria-label="t('assistant', 'Share this media')"
					:title="t('assistant', 'Share this media')"
					@click="onShare">
					<template #icon>
						<ShareVariantIcon :size="20" />
					</template>
				</NcButton>
			</div>
			<div v-else
				class="buttons">
				<NcButton
					variant="tertiary"
					:title="t('assistant', 'Clear value')"
					@click="onClear">
					<template #icon>
						<CloseIcon />
					</template>
				</NcButton>
			</div>
		</div>
	</div>
</template>

<script>
import CloseIcon from 'vue-material-design-icons/Close.vue'
import TrayArrowDownIcon from 'vue-material-design-icons/TrayArrowDown.vue'
import ShareVariantIcon from 'vue-material-design-icons/ShareVariant.vue'
import ContentSaveOutlineIcon from 'vue-material-design-icons/ContentSaveOutline.vue'

import NcButton from '@nextcloud/vue/components/NcButton'

import AudioDisplay from './AudioDisplay.vue'
import ImageDisplay from './ImageDisplay.vue'
// import VideoDisplay from './VideoDisplay.vue'
import FileDisplay from './FileDisplay.vue'
import AudioRecorderWrapper from './AudioRecorderWrapper.vue'
import UploadInputFileButton from './UploadInputFileButton.vue'
import ChooseInputFileButton from './ChooseInputFileButton.vue'

import { SHAPE_TYPE_NAMES, TASK_TYPE_INPUT_MIME_TYPES, VALID_AUDIO_MIME_TYPES, VALID_IMAGE_MIME_TYPES, VALID_VIDEO_MIME_TYPES } from '../../constants.js'

import { generateOcsUrl, generateUrl } from '@nextcloud/router'
import axios from '@nextcloud/axios'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { getClient, getDefaultPropfind, getRootPath, resultToNode } from '@nextcloud/files/dav'
import { getViewer, registerDefaultHandlers } from '@nextcloud/viewer'
import { areInputFileTypesAccepted, uploadInputFile } from '../../utils.js'

export default {
	name: 'MediaField',

	components: {
		AudioRecorderWrapper,
		ChooseInputFileButton,
		UploadInputFileButton,
		TrayArrowDownIcon,
		ShareVariantIcon,
		CloseIcon,
		ContentSaveOutlineIcon,
		NcButton,
	},

	inject: {
		providedCurrentTaskId: 'providedCurrentTaskId',
		// the task can not be launched while recording
		setRecording: { default: () => () => {} },
	},

	props: {
		fieldKey: {
			type: String,
			required: true,
		},
		value: {
			type: [Number, null],
			default: null,
		},
		field: {
			type: Object,
			required: true,
		},
		isOutput: {
			type: Boolean,
			default: false,
		},
		taskTypeId: {
			type: [String, null],
			default: null,
		},
	},

	emits: [
		'update:value',
	],

	data() {
		return {
			filePath: null,
			isUploading: false,
			isRecording: false,
			isDraggedOver: false,
			inputMimeType: null,
		}
	},

	computed: {
		isImage() {
			return this.field.type === SHAPE_TYPE_NAMES.Image
		},
		isAudio() {
			return this.field.type === SHAPE_TYPE_NAMES.Audio
		},
		displayComponent() {
			if (this.field.type === SHAPE_TYPE_NAMES.Image) {
				return ImageDisplay
			} else if (this.field.type === SHAPE_TYPE_NAMES.Audio) {
				if (this.isOutput) {
					return AudioDisplay
				}
				if (this.inputMimeType === null) {
					return null
				}
				// some audio task types also accept video files, which an audio player cannot play
				return this.inputMimeType.startsWith('audio/') ? AudioDisplay : FileDisplay
			} else if (this.field.type === SHAPE_TYPE_NAMES.File) {
				return FileDisplay
			/*
			} else if (this.field.type === SHAPE_TYPE_NAMES.Video) {
				return VideoDisplay
			*/
			}
			return null
		},
		acceptedMimeTypes() {
			if (this.field.type === SHAPE_TYPE_NAMES.Audio || this.field.type === SHAPE_TYPE_NAMES.File) {
				const taskTypeMimeTypes = TASK_TYPE_INPUT_MIME_TYPES[this.taskTypeId]
				if (taskTypeMimeTypes) {
					return taskTypeMimeTypes
				}
			}
			if (this.field.type === SHAPE_TYPE_NAMES.Image) {
				return VALID_IMAGE_MIME_TYPES
			} else if (this.field.type === SHAPE_TYPE_NAMES.Audio) {
				return VALID_AUDIO_MIME_TYPES
			} else if (this.field.type === SHAPE_TYPE_NAMES.Video) {
				return VALID_VIDEO_MIME_TYPES
			}
			return undefined
		},
	},

	watch: {
		isRecording(newValue) {
			this.setRecording(newValue)
		},
		value: {
			handler() {
				this.updateInputMimeType()
			},
			immediate: true,
		},
	},

	beforeUnmount() {
		this.setRecording(false)
	},

	methods: {
		updateInputMimeType() {
			this.inputMimeType = null
			if (this.value === null || this.isOutput || this.field.type !== SHAPE_TYPE_NAMES.Audio) {
				return
			}
			const fileId = this.value
			const url = generateOcsUrl('apps/assistant/api/v1/file/{fileId}/info', { fileId })
			axios.get(url)
				.then((response) => {
					if (this.value === fileId) {
						this.inputMimeType = response.data.ocs.data.mimetype
					}
				})
				.catch((error) => {
					console.error(error)
					if (this.value === fileId) {
						this.inputMimeType = ''
					}
				})
		},
		onNewRecording(blob) {
			const url = generateOcsUrl('/apps/assistant/api/v1/input-file')
			const formData = new FormData()
			formData.append('data', blob)
			formData.append('filename', 'recording.wav')
			axios.post(url, formData).then(response => {
				this.$emit('update:value', response.data.ocs.data.fileId)
				this.filePath = response.data.ocs.data.filePath
			}).catch(error => {
				showError(t('assistant', 'Could not upload the recorded file'))
				console.error(error)
			})
		},
		onFileUploaded(data) {
			this.$emit('update:value', data.fileId)
			this.filePath = data.filePath
		},
		onFileChosen(file) {
			this.filePath = file.path
			this.$emit('update:value', file.fileid)
		},
		onClear() {
			this.$emit('update:value', null)
		},
		getDownloadUrl() {
			// taskprocessing/tasks/{taskId}/file/{fileId} result has no mimetype
			/*
			return generateOcsUrl('taskprocessing/tasks/{taskId}/file/{fileId}', {
				taskId: this.providedCurrentTaskId(),
				fileId: this.value,
			})
			*/
			return generateOcsUrl('apps/assistant/api/v1/task/{taskId}/output-file/{fileId}/download', {
				taskId: this.providedCurrentTaskId(),
				fileId: this.value,
			})
		},
		onShare() {
			if (this.value === null) {
				return
			}

			const url = generateOcsUrl('/apps/assistant/api/v1/task/{taskId}/file/{fileId}/share', {
				taskId: this.providedCurrentTaskId(),
				fileId: this.value,
			})
			axios.post(url).then(response => {
				const shareToken = response.data.ocs.data.shareToken
				const shareUrl = window.location.protocol + '//' + window.location.host + generateUrl('/s/{shareToken}', { shareToken })
				console.debug('[assistant] generated share link', shareUrl)
				const message = t('assistant', 'Output file share link copied to clipboard')
				this.copyString(shareUrl, message)
			}).catch(error => {
				console.error(error)
			})
		},
		onSave() {
			if (this.value === null) {
				return
			}

			const url = generateOcsUrl('/apps/assistant/api/v1/task/{taskId}/file/{fileId}/save', {
				taskId: this.providedCurrentTaskId(),
				fileId: this.value,
			})
			return axios.post(url).then(response => {
				const savedPath = response.data.ocs.data.path
				const savedFileId = response.data.ocs.data.fileId
				console.debug('[assistant] save output file', savedPath)

				const directUrl = window.location.protocol + '//' + window.location.host + generateUrl('/f/{savedFileId}', { savedFileId })
				const openMessage = `<a href="${directUrl}" target="_blank">${t('assistant', 'Click this to open the file')}</a>`
				showSuccess(openMessage, { isHTML: true })

				const afterCopyMessage = t('assistant', 'This output file has been saved in {path}', { path: savedPath })
				this.copyString(directUrl, afterCopyMessage)
			}).catch(error => {
				console.error(error)
			})
		},
		async copyString(content, message) {
			try {
				await navigator.clipboard.writeText(content)
				showSuccess(message)
			} catch (error) {
				console.error(error)
				showError(t('assistant', 'Could not copy to clipboard'))
			}
		},
		onPreviewClick() {
			if (this.value === null) {
				return
			}

			const url = generateOcsUrl('/apps/assistant/api/v1/task/{taskId}/file/{fileId}/save', {
				taskId: this.providedCurrentTaskId(),
				fileId: this.value,
			})
			return axios.post(url).then(async response => {
				const savedPath = response.data.ocs.data.path
				console.debug('[assistant] view output file', savedPath)
				const { data } = await getClient().stat(`${getRootPath()}${savedPath}`, {
					details: true,
					data: getDefaultPropfind(),
				})
				const node = resultToNode(data)
				registerDefaultHandlers()
				getViewer().open([node], node)
			}).catch(error => {
				console.error(error)
			})
		},
		onDragOver(e) {
			if (this.value !== null) {
				return
			}
			const fileItems = [...e.dataTransfer.items].filter(
				(item) => item.kind === 'file',
			)
			if (fileItems.length === 1) {
				e.preventDefault()
				e.stopPropagation()
				this.isDraggedOver = true
			}
		},
		onDragEnter(e) {
			if (this.value !== null) {
				return
			}
			const fileItems = [...e.dataTransfer.items].filter(
				(item) => item.kind === 'file',
			)
			if (fileItems.length === 1) {
				e.preventDefault()
				e.stopPropagation()
				this.isDraggedOver = true
			}
		},
		onDragLeave(e) {
			console.debug('leave', e.target)
			if (this.value !== null) {
				return
			}
			const fileItems = [...e.dataTransfer.items].filter(
				(item) => item.kind === 'file',
			)
			if (fileItems.length === 1) {
				e.preventDefault()
				e.stopPropagation()
				this.isDraggedOver = false
			}
		},
		onDrop(e) {
			if (this.value !== null) {
				return
			}
			const fileItems = [...e.dataTransfer.items].filter(
				(item) => item.kind === 'file',
			)
			if (fileItems.length === 1) {
				e.preventDefault()
				e.stopPropagation()
				this.isDraggedOver = false
				const file = fileItems[0].getAsFile()
				if (!areInputFileTypesAccepted([file.type], this.acceptedMimeTypes)) {
					showError(t('assistant', 'This file type is not supported here'))
					return
				}
				this.uploadDroppedFile(file)
			}
		},
		uploadDroppedFile(file) {
			this.isUploading = true

			return uploadInputFile(file)
				.then((response) => {
					const data = response.data.ocs.data
					this.onFileUploaded({ fileId: data.fileId, filePath: data.filePath })
				})
				.catch(error => {
					console.error('error while uploading a file after drop', error)
				})
				.then(() => {
					this.isUploading = false
				})
		},
	},
}
</script>

<style lang="scss">
.media-field {
	display: flex;
	flex-direction: column;
	align-items: start;
	gap: 12px;

	&.draggedOver {
		border: solid 2px var(--color-border-success);
		border-radius: var(--border-radius-large);
	}

	.label-row {
		width: 100%;
		display: flex;
		align-items: center;
		justify-content: start;
		gap: 4px;

		.field-label {
			font-weight: bold;
		}
	}

	.select-media {
		width: 100%;
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: 8px;
	}

	.drop-hint {
		color: var(--color-text-maxcontrast);
	}

	.media-value {
		display: flex;
		flex-direction: column;
		align-items: center;
		gap: 4px;
		padding: 12px;
		border-radius: var(--border-radius-large);

		&.row {
			flex-direction: row;
		}

		// a generated picture has its buttons on the picture
		&.picture {
			position: relative;
			width: 100%;
			max-width: 480px;
			box-sizing: border-box;
			padding: 0;

			.buttons {
				position: absolute;
				inset-block-end: 8px;
				inset-inline-end: 8px;
			}
		}

		&:hover {
			background-color: var(--color-primary-element-light-hover);
		}

		.buttons {
			display: flex;
			gap: 2px;
			justify-content: center;
		}
	}
}
</style>
