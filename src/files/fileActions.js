/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { registerFileAction, Permission, FileType } from '@nextcloud/files'
import { loadState } from '@nextcloud/initial-state'

import CreationSvgIcon from '@mdi/svg/svg/creation.svg?raw'
import CompareSymbol from '@material-symbols/svg-700/outlined/compare.svg?raw'
import SummarizeSymbol from '@material-symbols/svg-700/outlined/summarize.svg?raw'
import TTSSymbol from '@material-symbols/svg-700/outlined/text_to_speech.svg?raw'
import STTSymbol from '@material-symbols/svg-700/outlined/speech_to_text.svg?raw'
import { VALID_AUDIO_AND_VIDEO_MIME_TYPES, VALID_TEXT_MIME_TYPES } from '../constants.js'
import { isMimeTypeAccepted } from '../utils.js'

const actionIgnoreLists = [
	'trashbin',
	'files.public',
]

// same limits and types as DocumentComparisonService
const COMPARE_MIN_FILES = 2
const COMPARE_MAX_FILES = 10
const COMPARE_MIME_TYPES = [
	'text/plain',
	'text/markdown',
	'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
	'application/vnd.oasis.opendocument.text',
	'application/pdf',
]

function canCompare(nodes) {
	return nodes.length >= COMPARE_MIN_FILES
		&& nodes.length <= COMPARE_MAX_FILES
		&& !nodes.some(({ permissions }) => (permissions & Permission.READ) === 0)
		&& nodes.every(({ type }) => type === FileType.File)
		&& nodes.every(({ mime }) => COMPARE_MIME_TYPES.includes(mime))
}

function registerGroupAction(mimeTypes, compareAvailable) {
	const groupAction = {
		id: 'assistant-group',
		displayName: ({ nodes }) => {
			return t('assistant', 'AI Assistant')
		},
		enabled({ nodes, view }) {
			if (actionIgnoreLists.includes(view.id)) {
				return false
			}
			if (compareAvailable && canCompare(nodes)) {
				return true
			}
			return nodes.length === 1
				&& !nodes.some(({ permissions }) => (permissions & Permission.READ) === 0)
				&& nodes.every(({ type }) => type === FileType.File)
				&& nodes.every(({ mime }) => isMimeTypeAccepted(mime, mimeTypes))
		},
		iconSvgInline: () => CreationSvgIcon,
		order: 0,
		async exec() {
			return null
		},
		async execBatch({ nodes }) {
			return nodes.map(() => null)
		},
	}
	registerFileAction(groupAction)
}

/**
 * Open the chat session of a started comparison in the Assistant
 *
 * @param {number|undefined} sessionId The session ID, undefined if the dialog was closed
 */
async function openComparison(sessionId) {
	if (!sessionId) {
		return
	}
	const { default: axios } = await import('@nextcloud/axios')
	const { generateUrl } = await import('@nextcloud/router')
	try {
		// the chat opens the last used session
		await axios.put(generateUrl('/apps/assistant/config'), { values: { last_chat_session_id: String(sessionId) } })
	} catch (error) {
		console.error('Failed to select the comparison session', error)
	}
	OCA.Assistant.openAssistantForm({ appId: 'assistant', taskType: 'chatty-llm' }).catch(error => {
		console.error('Failed to open the Assistant', error)
	})
}

function registerCompareAction() {
	const compareAction = {
		id: 'assistant-compare',
		parent: 'assistant-group',
		displayName: () => t('assistant', 'Compare with AI'),
		enabled({ nodes, view }) {
			return !actionIgnoreLists.includes(view.id) && canCompare(nodes)
		},
		iconSvgInline: () => CompareSymbol,
		order: 0,
		async exec() {
			return null
		},
		async execBatch({ nodes }) {
			const { spawnDialog } = await import('@nextcloud/vue/functions/dialog')
			const { default: CompareDocumentsDialog } = await import('./CompareDocumentsDialog.vue')
			// not awaited: Files shows the selected files as loading until the action returns
			spawnDialog(CompareDocumentsDialog, { nodes }).then(openComparison)
			return nodes.map(() => null)
		},
	}
	registerFileAction(compareAction)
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

const assistantEnabled = loadState('assistant', 'assistant-enabled', false)
const summarizeAvailable = loadState('assistant', 'summarize-available', false)
const sttAvailable = loadState('assistant', 'stt-available', false)
const sttSubtitlesAvailable = loadState('assistant', 'stt-subtitles-available', false)
const ttsAvailable = loadState('assistant', 'tts-available', false)
const compareAvailable = loadState('assistant', 'compare-available', false)

if (assistantEnabled) {
	if (summarizeAvailable || sttAvailable || sttSubtitlesAvailable || ttsAvailable || compareAvailable) {
		const groupMimeTypes = []
		if (summarizeAvailable || ttsAvailable) {
			groupMimeTypes.push(...VALID_TEXT_MIME_TYPES)
		}
		if (sttAvailable || sttSubtitlesAvailable) {
			groupMimeTypes.push(...VALID_AUDIO_AND_VIDEO_MIME_TYPES)
		}
		registerGroupAction(groupMimeTypes, compareAvailable)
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
	if (compareAvailable) {
		registerCompareAction()
	}
}
