/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { registerFileAction, Permission, FileType } from '@nextcloud/files'
import { loadState } from '@nextcloud/initial-state'

import CreationSvgIcon from '@mdi/svg/svg/creation.svg?raw'
import SummarizeSymbol from '@material-symbols/svg-700/outlined/summarize.svg?raw'
import TTSSymbol from '@material-symbols/svg-700/outlined/text_to_speech.svg?raw'
import STTSymbol from '@material-symbols/svg-700/outlined/speech_to_text.svg?raw'
import TranslateSymbol from '@material-symbols/svg-700/outlined/translate.svg?raw'
import { TRANSLATABLE_DOCUMENT_MIME_TYPES, VALID_AUDIO_AND_VIDEO_MIME_TYPES, VALID_TEXT_MIME_TYPES } from '../constants.js'
import { isMimeTypeAccepted } from '../utils.js'

const actionIgnoreLists = [
	'trashbin',
	'files.public',
]

function registerGroupAction(mimeTypes) {
	const groupAction = {
		id: 'assistant-group',
		displayName: ({ nodes }) => {
			return t('assistant', 'AI Assistant')
		},
		enabled({ nodes, view }) {
			return !actionIgnoreLists.includes(view.id)
				&& nodes.length === 1
				&& !nodes.some(({ permissions }) => (permissions & Permission.READ) === 0)
				&& nodes.every(({ type }) => type === FileType.File)
				&& nodes.every(({ mime }) => isMimeTypeAccepted(mime, mimeTypes))
		},
		iconSvgInline: () => CreationSvgIcon,
		order: 0,
		async exec() {
			return null
		},
	}
	registerFileAction(groupAction)
}

function registerSummarizeAction() {
	const summarizeAction = {
		id: 'assistant-summarize',
		parent: 'assistant-group',
		displayName: ({ nodes }) => {
			return t('approval', 'Summarize using AI')
		},
		enabled({ nodes, view }) {
			return !actionIgnoreLists.includes(view.id)
				&& nodes.length === 1
				&& !nodes.some(({ permissions }) => (permissions & Permission.READ) === 0)
				&& nodes.every(({ type }) => type === FileType.File)
				&& nodes.every(({ mime }) => VALID_TEXT_MIME_TYPES.includes(mime))
		},
		iconSvgInline: () => SummarizeSymbol,
		order: 0,
		async exec({ nodes }) {
			const node = nodes[0]
			const { default: axios } = await import('@nextcloud/axios')
			const { generateOcsUrl } = await import('@nextcloud/router')
			const { showError, showSuccess } = await import('@nextcloud/dialogs')
			const url = generateOcsUrl('/apps/assistant/api/v1/file-action/{fileId}/core:text2text:summary', { fileId: node.fileid })
			try {
				await axios.post(url)
				showSuccess(
					t('assistant', 'Summarization AI task submitted.') + '\n'
					+ t('assistant', 'You will be notified when it is ready.') + '\n'
					+ t('assistant', 'It can also be checked in the Assistant in the "Work with text -> Summarize" menu.'),
				)
			} catch (error) {
				console.error(error)
				showError(t('assistant', 'Failed to launch the AI file action'))
			}
			return null
		},
	}
	registerFileAction(summarizeAction)
}

function registerTtsAction() {
	const ttsAction = {
		id: 'assistant-tts',
		parent: 'assistant-group',
		displayName: ({ nodes }) => {
			return t('assistant', 'Text-To-Speech using AI')
		},
		enabled({ nodes, view }) {
			return !actionIgnoreLists.includes(view.id)
				&& nodes.length === 1
				&& !nodes.some(({ permissions }) => (permissions & Permission.READ) === 0)
				&& nodes.every(({ type }) => type === FileType.File)
				&& nodes.every(({ mime }) => VALID_TEXT_MIME_TYPES.includes(mime))
		},
		iconSvgInline: () => TTSSymbol,
		order: 0,
		async exec({ nodes }) {
			const node = nodes[0]
			const { default: axios } = await import('@nextcloud/axios')
			const { generateOcsUrl } = await import('@nextcloud/router')
			const { showError, showSuccess } = await import('@nextcloud/dialogs')
			const url = generateOcsUrl('/apps/assistant/api/v1/file-action/{fileId}/core:text2speech', { fileId: node.fileid })
			try {
				await axios.post(url)
				showSuccess(
					t('assistant', 'Text-to-Speech AI task submitted.') + '\n'
					+ t('assistant', 'You will be notified when it is ready.') + '\n'
					+ t('assistant', 'It can also be checked in the Assistant in the "Work with media -> Generate speech" menu.'),
				)
			} catch (error) {
				console.error(error)
				showError(t('assistant', 'Failed to launch the AI file action'))
			}
			return null
		},
	}
	registerFileAction(ttsAction)
}

function registerSttAction() {
	const sttAction = {
		id: 'assistant-stt',
		parent: 'assistant-group',
		displayName: ({ nodes }) => {
			return t('assistant', 'Transcribe media using AI')
		},
		enabled({ nodes, view }) {
			return !actionIgnoreLists.includes(view.id)
				&& nodes.length === 1
				&& !nodes.some(({ permissions }) => (permissions & Permission.READ) === 0)
				&& nodes.every(({ type }) => type === FileType.File)
				&& nodes.every(({ mime }) => isMimeTypeAccepted(mime, VALID_AUDIO_AND_VIDEO_MIME_TYPES))
		},
		iconSvgInline: () => STTSymbol,
		order: 0,
		async exec({ nodes }) {
			const node = nodes[0]
			const { default: axios } = await import('@nextcloud/axios')
			const { generateOcsUrl } = await import('@nextcloud/router')
			const { showError, showSuccess } = await import('@nextcloud/dialogs')
			const url = generateOcsUrl('/apps/assistant/api/v1/file-action/{fileId}/core:audio2text', { fileId: node.fileid })
			try {
				await axios.post(url)
				showSuccess(
					t('assistant', 'Transcription AI task submitted.') + '\n'
					+ t('assistant', 'You will be notified when it is ready.') + '\n'
					+ t('assistant', 'It can also be checked in the Assistant in the "Work with media -> Transcribe media" menu.'),
				)
			} catch (error) {
				console.error(error)
				showError(t('assistant', 'Failed to launch the AI file action'))
			}
			return null
		},
	}
	registerFileAction(sttAction)
}

function registerSttSubtitlesAction() {
	const sttSubtitlesAction = {
		id: 'assistant-stt-subtitles',
		parent: 'assistant-group',
		displayName: ({ nodes }) => {
			return t('assistant', 'Generate subtitles using AI')
		},
		enabled({ nodes, view }) {
			return !actionIgnoreLists.includes(view.id)
				&& nodes.length === 1
				&& !nodes.some(({ permissions }) => (permissions & Permission.READ) === 0)
				&& nodes.every(({ type }) => type === FileType.File)
				&& nodes.every(({ mime }) => isMimeTypeAccepted(mime, VALID_AUDIO_AND_VIDEO_MIME_TYPES))
		},
		iconSvgInline: () => STTSymbol,
		order: 0,
		async exec({ nodes }) {
			const node = nodes[0]
			const { default: axios } = await import('@nextcloud/axios')
			const { generateOcsUrl } = await import('@nextcloud/router')
			const { showError, showSuccess } = await import('@nextcloud/dialogs')
			const url = generateOcsUrl('/apps/assistant/api/v1/file-action/{fileId}/core:audio2text:subtitles', { fileId: node.fileid })
			try {
				await axios.post(url)
				showSuccess(
					t('assistant', 'AI subtitles task submitted.') + '\n'
					+ t('assistant', 'You will be notified when it is ready.') + '\n'
					+ t('assistant', 'It can also be checked in the Assistant in the "Work with media -> Generate subtitles" menu.'),
				)
			} catch (error) {
				console.error(error)
				showError(t('assistant', 'Failed to launch the AI file action'))
			}
			return null
		},
	}
	registerFileAction(sttSubtitlesAction)
}

function registerTranslateAction() {
	const translateAction = {
		id: 'assistant-translate',
		parent: 'assistant-group',
		displayName: () => t('assistant', 'Translate…'),
		enabled({ nodes, view }) {
			return !actionIgnoreLists.includes(view.id)
				&& nodes.length === 1
				&& !nodes.some(({ permissions }) => (permissions & Permission.READ) === 0)
				&& nodes.every(({ type }) => type === FileType.File)
				&& nodes.every(({ mime }) => TRANSLATABLE_DOCUMENT_MIME_TYPES.includes(mime))
		},
		iconSvgInline: () => TranslateSymbol,
		order: 0,
		async exec({ nodes }) {
			const { spawnDialog } = await import('@nextcloud/vue/functions/dialog')
			const { default: TranslateDocumentDialog } = await import('../components/Translate/TranslateDocumentDialog.vue')
			await spawnDialog(TranslateDocumentDialog, { fileId: nodes[0].fileid, fileName: nodes[0].basename })
			return null
		},
	}
	registerFileAction(translateAction)
}

const assistantEnabled = loadState('assistant', 'assistant-enabled', false)
const summarizeAvailable = loadState('assistant', 'summarize-available', false)
const sttAvailable = loadState('assistant', 'stt-available', false)
const sttSubtitlesAvailable = loadState('assistant', 'stt-subtitles-available', false)
const ttsAvailable = loadState('assistant', 'tts-available', false)
const translateAvailable = loadState('assistant', 'translate-available', false)

if (assistantEnabled) {
	if (summarizeAvailable || sttAvailable || sttSubtitlesAvailable || ttsAvailable || translateAvailable) {
		const groupMimeTypes = []
		if (summarizeAvailable || ttsAvailable) {
			groupMimeTypes.push(...VALID_TEXT_MIME_TYPES)
		}
		if (sttAvailable || sttSubtitlesAvailable) {
			groupMimeTypes.push(...VALID_AUDIO_AND_VIDEO_MIME_TYPES)
		}
		if (translateAvailable) {
			groupMimeTypes.push(...TRANSLATABLE_DOCUMENT_MIME_TYPES)
		}
		registerGroupAction(groupMimeTypes)
	}
	if (sttAvailable) {
		registerSttAction()
	}
	if (sttSubtitlesAvailable) {
		registerSttSubtitlesAction()
	}
	if (summarizeAvailable) {
		registerSummarizeAction()
	}
	if (ttsAvailable) {
		registerTtsAction()
	}
	if (translateAvailable) {
		registerTranslateAction()
	}
}
