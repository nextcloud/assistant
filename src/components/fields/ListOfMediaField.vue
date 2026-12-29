<!--
  - SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="media-list-field"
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
				:multiple="true"
				:disabled="isRecording || isUploading"
				@files-uploaded="onFilesUploaded" />
			<ChooseInputFileButton
				:label="t('assistant', 'Select from Nextcloud')"
				:picker-title="t('assistant', 'Pick one or multiple files')"
				:accept="acceptedMimeTypes"
				:multiple="true"
				:disabled="isRecording || isUploading"
				@files-chosen="onFilesChosen" />
			<AudioRecorderWrapper v-if="isAudioList"
				v-model:is-recording="isRecording"
				:disabled="isUploading"
				@new-recording="onNewRecording" />
			<span class="drop-hint">
				{{ t('assistant', 'or drop files here') }}
			</span>
		</div>
		<div v-if="value !== null"
			class="media-list">
			<!--div v-for="fileId in value"
				:key="'f' + fileId">
				FILE: {{ fileId }}
			</div-->
			<div v-for="fileId in value"
				:key="fileId"
				class="media-list--item"
				:class="{ row: isAudioList, picture: isOutput && isImageList }">
				<component :is="displayComponent"
					:file-id="fileId"
					:task-id="providedCurrentTaskId()"
					:show-name="!(isOutput && isImageList)"
					:is-output="isOutput"
					:clickable="isOutput"
					@delete="onDelete(fileId)"
					@click="onPreviewClick(isOutput, fileId)" />
				<div class="buttons">
					<NcButton v-if="!isOutput"
						variant="tertiary"
						:aria-label="t('assistant', 'Remove this media')"
						@click="onDelete(fileId)">
						<template #icon>
							<TrashCanOutlineIcon />
						</template>
					</NcButton>
					<template v-else>
						<NcButton
							:href="getDownloadUrl(fileId)"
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
							@click="onSave(fileId)">
							<template #icon>
								<ContentSaveOutlineIcon :size="20" />
							</template>
						</NcButton>
						<NcButton
							:aria-label="t('assistant', 'Share this media')"
							:title="t('assistant', 'Share this media')"
							@click="onShare(fileId)">
							<template #icon>
								<ShareVariantIcon :size="20" />
							</template>
						</NcButton>
					</template>
				</div>
			</div>
		</div>
	</div>
</template>

<script>
import TrayArrowDownIcon from 'vue-material-design-icons/TrayArrowDown.vue'
import ShareVariantIcon from 'vue-material-design-icons/ShareVariant.vue'
import ContentSaveOutlineIcon from 'vue-material-design-icons/ContentSaveOutline.vue'
import TrashCanOutlineIcon from 'vue-material-design-icons/TrashCanOutline.vue'

import NcButton from '@nextcloud/vue/components/NcButton'

import AudioDisplay from './AudioDisplay.vue'
import ImageDisplay from './ImageDisplay.vue'
import FileDisplay from './FileDisplay.vue'
import ChooseInputFileButton from './ChooseInputFileButton.vue'
import UploadInputFileButton from './UploadInputFileButton.vue'
import AudioRecorderWrapper from './AudioRecorderWrapper.vue'

import { generateOcsUrl, generateUrl } from '@nextcloud/router'
import axios from '@nextcloud/axios'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { getClient, getDefaultPropfind, getRootPath, resultToNode } from '@nextcloud/files/dav'
import { getViewer, registerDefaultHandlers } from '@nextcloud/viewer'
import { areInputFileTypesAccepted, uploadInputFile } from '../../utils.js'

import {
	SHAPE_TYPE_NAMES,
	VALID_VIDEO_MIME_TYPES,
	VALID_IMAGE_MIME_TYPES,
	VALID_AUDIO_MIME_TYPES,
} from '../../constants.js'

export default {
	name: 'ListOfMediaField',

	components: {
		AudioRecorderWrapper,
		ChooseInputFileButton,
		UploadInputFileButton,
		TrashCanOutlineIcon,
		TrayArrowDownIcon,
		ShareVariantIcon,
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
			type: [Array, null],
			default: () => [],
		},
		field: {
			type: Object,
			required: true,
		},
		isOutput: {
			type: Boolean,
			default: false,
		},
	},

	emits: [
		'update:value',
	],

	data() {
		return {
			isUploading: false,
			isRecording: false,
			isDraggedOver: false,
		}
	},

	computed: {
		isImageList() {
			return this.field.type === SHAPE_TYPE_NAMES.ListOfImages
		},
		isAudioList() {
			return this.field.type === SHAPE_TYPE_NAMES.ListOfAudios
		},
		displayComponent() {
			if (this.field.type === SHAPE_TYPE_NAMES.ListOfImages) {
				return ImageDisplay
			} else if (this.field.type === SHAPE_TYPE_NAMES.ListOfAudios) {
				return AudioDisplay
			/*
			} else if (this.field.type === SHAPE_TYPE_NAMES.ListOfVideo) {
				return VideoDisplay
			*/
			} else if (this.field.type === SHAPE_TYPE_NAMES.ListOfFiles) {
				return FileDisplay
			}
			return null
		},
		acceptedMimeTypes() {
			if (this.field.type === SHAPE_TYPE_NAMES.ListOfImages) {
				return VALID_IMAGE_MIME_TYPES
			} else if (this.field.type === SHAPE_TYPE_NAMES.ListOfAudios) {
				return VALID_AUDIO_MIME_TYPES
			} else if (this.field.type === SHAPE_TYPE_NAMES.ListOfVideos) {
				return VALID_VIDEO_MIME_TYPES
			}
			return undefined
		},
	},

	watch: {
		isRecording(newValue) {
			this.setRecording(newValue)
		},
	},

	mounted() {
	},

	beforeUnmount() {
		this.setRecording(false)
	},

	methods: {
		onFilesChosen(files) {
			const fileIds = files.map(f => f.fileid)

			if (this.value === null) {
				this.$emit('update:value', fileIds)
			} else {
				this.$emit('update:value', [...this.value, ...fileIds])
			}
		},
		onFilesUploaded(files) {
			const fileIds = files.map(f => f.fileId)
			if (this.value === null) {
				this.$emit('update:value', fileIds)
			} else {
				this.$emit('update:value', [...this.value, ...fileIds])
			}
		},
		onNewRecording(blob) {
			const url = generateOcsUrl('/apps/assistant/api/v1/input-file')
			const formData = new FormData()
			formData.append('data', blob)
			formData.append('filename', 'recording.wav')
			axios.post(url, formData).then(response => {
				const fileId = response.data.ocs.data.fileId
				if (this.value === null) {
					this.$emit('update:value', [fileId])
				} else {
					this.$emit('update:value', [...this.value, fileId])
				}
			}).catch(error => {
				showError(t('assistant', 'Could not upload the recorded file'))
				console.error(error)
			})
		},
		onDelete(fileId) {
			if (this.value !== null) {
				this.$emit('update:value', this.value.filter(fid => fid !== fileId))
			}
		},
		getDownloadUrl(fileId) {
			// taskprocessing/tasks/{taskId}/file/{fileId} result has no mimetype
			/*
			return generateOcsUrl('taskprocessing/tasks/{taskId}/file/{fileId}', {
				taskId: this.providedCurrentTaskId(),
				fileId,
			})
			*/
			return generateOcsUrl('apps/assistant/api/v1/task/{taskId}/output-file/{fileId}/download', {
				taskId: this.providedCurrentTaskId(),
				fileId,
			})
		},
		onShare(fileId) {
			if (this.value === null) {
				return
			}

			const url = generateOcsUrl('/apps/assistant/api/v1/task/{taskId}/file/{fileId}/share', {
				taskId: this.providedCurrentTaskId(),
				fileId,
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
		onSave(fileId) {
			if (this.value === null) {
				return
			}

			const url = generateOcsUrl('/apps/assistant/api/v1/task/{taskId}/file/{fileId}/save', {
				taskId: this.providedCurrentTaskId(),
				fileId,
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
		onPreviewClick(isOutput, fileId) {
			// do not open input media files in the viewer
			if (this.value === null || !isOutput) {
				return
			}

			const url = generateOcsUrl('/apps/assistant/api/v1/task/{taskId}/file/{fileId}/save', {
				taskId: this.providedCurrentTaskId(),
				fileId,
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
			const fileItems = [...e.dataTransfer.items].filter(
				(item) => item.kind === 'file',
			)
			if (fileItems.length > 0) {
				e.preventDefault()
				e.stopPropagation()
				this.isDraggedOver = true
			}
		},
		onDragEnter(e) {
			const fileItems = [...e.dataTransfer.items].filter(
				(item) => item.kind === 'file',
			)
			if (fileItems.length > 0) {
				e.preventDefault()
				e.stopPropagation()
				this.isDraggedOver = true
			}
		},
		onDragLeave(e) {
			const fileItems = [...e.dataTransfer.items].filter(
				(item) => item.kind === 'file',
			)
			if (fileItems.length > 0) {
				e.preventDefault()
				e.stopPropagation()
				this.isDraggedOver = false
			}
		},
		onDrop(e) {
			const fileItems = [...e.dataTransfer.items].filter(
				(item) => item.kind === 'file',
			)
			if (fileItems.length > 0) {
				e.preventDefault()
				e.stopPropagation()
				this.isDraggedOver = false
				const files = fileItems.map(item => item.getAsFile())
				if (!areInputFileTypesAccepted(files.map(f => f.type), this.acceptedMimeTypes)) {
					showError(t('assistant', 'This file type is not supported here'))
					return
				}
				this.uploadDroppedFiles(files)
			}
		},
		uploadDroppedFiles(files) {
			this.isUploading = true

			Promise.all(Array.from(files).map(f => uploadInputFile(f)))
				.then(responses => {
					if (responses.some(response => response.code === 'ERR_CANCELED')) {
						console.debug('At least one request has been canceled, do nothing')
						return
					}
					this.onFilesUploaded(responses.map(response => response.data.ocs.data))
				})
				.catch(error => {
					showError(t('assistant', 'Could not upload the files'))
					console.error(error)
				})
				.then(() => {
					this.isUploading = false
				})
		},
	},
}
</script>

<style lang="scss">
.media-list-field {
	display: flex;
	flex-direction: column;
	align-items: flex-start;
	gap: 8px;

	&.draggedOver {
		border: solid 2px var(--color-border-success);
		border-radius: var(--border-radius-large);
	}

	.label-row {
		width: 100%;
		display: flex;
		flex-direction: row;
		justify-content: start;
		align-items: center;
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

	.media-list {
		width: 100%;
		display: flex;
		flex-wrap: wrap;
		gap: 8px;

		&--item {
			display: flex;
			flex-direction: column;
			align-items: center;
			gap: 8px;
			padding: 12px;
			border-radius: var(--border-radius-large);

			&.row {
				flex-direction: row;
			}

			// generated pictures use the whole width, with their buttons on the picture
			&.picture {
				position: relative;
				flex: 1 1 240px;
				padding: 0;

				.buttons {
					position: absolute;
					inset-block-end: 8px;
					inset-inline-end: 8px;
					width: auto;
				}
			}

			&:hover {
				background-color: var(--color-primary-element-light-hover);
			}

			.buttons {
				width: 100%;
				display: flex;
				gap: 2px;
				justify-content: start;
			}
		}
	}
}
</style>
