<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="answer-actions">
		<NcActions v-model:open="menuOpen"
			variant="tertiary"
			:aria-label="t('assistant', 'Create from this answer')"
			:title="t('assistant', 'Create from this answer')">
			<NcActionCaption :name="t('assistant', 'Create from this answer')" />
			<NcActionButton close-after-click @click="saveAsDocument">
				<template #icon>
					<NcIconSvgWrapper :svg="icons.document" :size="20" />
				</template>
				{{ t('assistant', 'Save as document…') }}
			</NcActionButton>
			<NcActionButton v-if="apps.deck" close-after-click @click="openDialog = 'deck'">
				<template #icon>
					<NcIconSvgWrapper :svg="icons.deck" :size="20" />
				</template>
				{{ t('assistant', 'Create Deck card…') }}
			</NcActionButton>
			<NcActionButton v-if="apps.calendar" close-after-click @click="openDialog = 'calendar'">
				<template #icon>
					<NcIconSvgWrapper :svg="icons.event" :size="20" />
				</template>
				{{ t('assistant', 'Create event…') }}
			</NcActionButton>
		</NcActions>
		<CreateDeckCardDialog v-if="openDialog === 'deck'"
			:initial-title="title"
			:description="content"
			@close="openDialog = null" />
		<CreateEventDialog v-if="openDialog === 'calendar'"
			:initial-title="title"
			:description="content"
			@close="openDialog = null" />
	</div>
</template>

<script>
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActionCaption from '@nextcloud/vue/components/NcActionCaption'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NoteAddSvg from '@material-symbols/svg-700/outlined/note_add.svg?raw'
import ViewKanbanSvg from '@material-symbols/svg-700/outlined/view_kanban.svg?raw'
import CalendarAddOnSvg from '@material-symbols/svg-700/outlined/calendar_add_on.svg?raw'

import { getFilePickerBuilder, showError, showSuccess } from '@nextcloud/dialogs'
import { getClient, getDefaultPropfind, getRootPath, resultToNode } from '@nextcloud/files/dav'
import { generateUrl } from '@nextcloud/router'

import CreateDeckCardDialog from './CreateDeckCardDialog.vue'
import CreateEventDialog from './CreateEventDialog.vue'
import { documentFileName, getAnswerActionApps, titleFromAnswer, writeUniqueFile } from './answerActions.js'

export default {
	name: 'AnswerActionsMenu',

	components: {
		CreateDeckCardDialog,
		CreateEventDialog,
		NcActionButton,
		NcActionCaption,
		NcActions,
		NcIconSvgWrapper,
	},

	props: {
		// the answer in Markdown
		content: {
			type: String,
			required: true,
		},
	},

	emits: ['update:busy'],

	data() {
		return {
			menuOpen: false,
			// 'deck', 'calendar' or null
			openDialog: null,
			savingDocument: false,
			apps: getAnswerActionApps(),
			icons: {
				document: NoteAddSvg,
				deck: ViewKanbanSvg,
				event: CalendarAddOnSvg,
			},
		}
	},

	computed: {
		title() {
			return titleFromAnswer(this.content)
		},
		busy() {
			return this.menuOpen || this.openDialog !== null || this.savingDocument
		},
	},

	watch: {
		busy(busy) {
			this.$emit('update:busy', busy)
		},
	},

	methods: {
		async saveAsDocument() {
			this.savingDocument = true
			try {
				const folder = await this.pickFolder()
				if (folder === null) {
					return
				}
				const path = await writeUniqueFile(folder, documentFileName(this.title), this.content.trim() + '\n')
				// open it right away when the Text editor is available in the viewer
				if (window.OCA?.Viewer?.mimetypes?.includes('text/markdown')) {
					window.OCA.Viewer.open({ path })
					return
				}
				const { data } = await getClient().stat(getRootPath() + path, { details: true, data: getDefaultPropfind() })
				const url = generateUrl('/f/{fileId}', { fileId: resultToNode(data).fileid })
				showSuccess(t('assistant', 'Saved as "{path}". Click to open it.', { path }), {
					onClick: () => window.open(url, '_blank', 'noopener'),
				})
			} catch (error) {
				console.error('Save answer as document error:', error)
				showError(t('assistant', 'Could not save the answer'))
			} finally {
				this.savingDocument = false
			}
		},

		/**
		 * @return {Promise<string|null>} The chosen folder, null when the picker was closed
		 */
		async pickFolder() {
			let folder = null
			const picker = getFilePickerBuilder(t('assistant', 'Choose a folder for the document'))
				.setMultiSelect(false)
				.allowDirectories(true)
				.setMimeTypeFilter(['httpd/unix-directory'])
				.setButtonFactory((selectedNodes, currentPath) => {
					const target = selectedNodes[0]
					// without a selection the picker passes the current folder
					const isCurrentFolder = !target || target.path.replace(/\/+$/, '') === currentPath.replace(/\/+$/, '')
					return [{
						label: isCurrentFolder
							? t('assistant', 'Save here')
							: t('assistant', 'Save in {folder}', { folder: target.basename }),
						variant: 'primary',
						callback: () => {
							folder = target?.path ?? currentPath
						},
					}]
				})
				.build()
			try {
				await picker.pick()
			} catch (error) {
				// the picker was closed
				return null
			}
			return folder
		},
	},
}
</script>

<style lang="scss" scoped>
.answer-actions {
	display: flex;
}
</style>
