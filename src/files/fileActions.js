/*!
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { registerFileAction, Permission, FileType } from '@nextcloud/files'
import { loadState } from '@nextcloud/initial-state'
import axios from '@nextcloud/axios'
import { generateOcsUrl, generateUrl } from '@nextcloud/router'

import CreationSvgIcon from '@mdi/svg/svg/creation.svg?raw'
import SummarizeSymbol from '@material-symbols/svg-700/outlined/summarize.svg?raw'
import TTSSymbol from '@material-symbols/svg-700/outlined/text_to_speech.svg?raw'
import STTSymbol from '@material-symbols/svg-700/outlined/speech_to_text.svg?raw'
import AskSymbol from '@material-symbols/svg-700/outlined/contact_support.svg?raw'
import { VALID_AUDIO_AND_VIDEO_MIME_TYPES, VALID_TEXT_MIME_TYPES } from '../constants.js'
import { isMimeTypeAccepted } from '../utils.js'

const actionIgnoreLists = [
	'trashbin',
	'files.public',
]

/**
 * Load the toast functions of @nextcloud/dialogs with their styles
 *
 * @return {Promise<object>} The toast functions
 */
function loadDialogs() {
	return import('@nextcloud/dialogs')
}

/**
 * Show a success toast for a submitted file action task, with a link to the task result page
 *
 * @param {string} message The toast message
 * @param {number|undefined} taskId The ID of the scheduled task
 */
async function showTaskSubmittedToast(message, taskId) {
	const { showSuccess } = await loadDialogs()
	if (!taskId) {
		showSuccess(message)
		return
	}
	const content = document.createElement('span')
	content.append(message + ' ')
	const link = document.createElement('a')
	link.href = generateUrl('/apps/assistant/task/view/{taskId}', { taskId })
	link.textContent = t('assistant', 'Open result')
	link.style.textDecoration = 'underline'
	content.append(link)
	showSuccess(content)
}

/**
 * Schedule a file action task and tell the user how to find the result
 *
 * @param {object} node The file node
 * @param {string} taskTypeId The task type to run on the file
 * @param {string} message The toast message shown when the task was submitted
 */
async function runFileAction(node, taskTypeId, message) {
	const url = generateOcsUrl('/apps/assistant/api/v1/file-action/{fileId}/' + taskTypeId, { fileId: node.fileid })
	try {
		const response = await axios.post(url)
		await showTaskSubmittedToast(message, response.data?.ocs?.data?.taskId)
	} catch (error) {
		console.error(error)
		const { showError } = await loadDialogs()
		showError(t('assistant', 'Failed to launch the AI file action'))
	}
}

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
			await runFileAction(
				nodes[0],
				'core:text2text:summary',
				t('assistant', 'Summarization AI task submitted.') + ' '
				+ t('assistant', 'You will be notified when it is ready.'),
			)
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
			await runFileAction(
				nodes[0],
				'core:text2speech',
				t('assistant', 'Text-to-Speech AI task submitted.') + ' '
				+ t('assistant', 'You will be notified when it is ready.'),
			)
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
			await runFileAction(
				nodes[0],
				'core:audio2text',
				t('assistant', 'Transcription AI task submitted.') + ' '
				+ t('assistant', 'You will be notified when it is ready.'),
			)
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
			await runFileAction(
				nodes[0],
				'core:audio2text:subtitles',
				t('assistant', 'AI subtitles task submitted.') + ' '
				+ t('assistant', 'You will be notified when it is ready.'),
			)
			return null
		},
	}
	registerFileAction(sttSubtitlesAction)
}

function registerAskAction() {
	const askAction = {
		id: 'assistant-ask',
		parent: 'assistant-group',
		displayName: ({ nodes }) => {
			return t('assistant', 'Ask Assistant about this file')
		},
		enabled({ nodes, view }) {
			return !actionIgnoreLists.includes(view.id)
				&& nodes.length === 1
				&& !nodes.some(({ permissions }) => (permissions & Permission.READ) === 0)
				&& nodes.every(({ type }) => type === FileType.File)
				&& nodes.every(({ mime }) => VALID_TEXT_MIME_TYPES.includes(mime))
				&& !!window.OCA?.Assistant?.openAssistantForm
		},
		iconSvgInline: () => AskSymbol,
		order: -1,
		async exec({ nodes }) {
			// a new conversation with the file attached to the message being written
			// not awaited: the promise only settles when the assistant is closed
			window.OCA.Assistant.openAssistantForm({
				appId: 'assistant',
				taskType: 'chatty-llm',
				chatAttachmentFileIds: [nodes[0].fileid],
			}).catch((error) => {
				console.debug('[assistant] ask about file', error)
			})
			return null
		},
	}
	registerFileAction(askAction)
}

const assistantEnabled = loadState('assistant', 'assistant-enabled', false)
const summarizeAvailable = loadState('assistant', 'summarize-available', false)
const sttAvailable = loadState('assistant', 'stt-available', false)
const sttSubtitlesAvailable = loadState('assistant', 'stt-subtitles-available', false)
const ttsAvailable = loadState('assistant', 'tts-available', false)
// the chat can only take the file as an attachment with a multimodal provider
const askAvailable = loadState('assistant', 'multimodal_chat_available', false)

if (assistantEnabled) {
	if (summarizeAvailable || sttAvailable || sttSubtitlesAvailable || ttsAvailable || askAvailable) {
		const groupMimeTypes = []
		if (summarizeAvailable || ttsAvailable || askAvailable) {
			groupMimeTypes.push(...VALID_TEXT_MIME_TYPES)
		}
		if (sttAvailable || sttSubtitlesAvailable) {
			groupMimeTypes.push(...VALID_AUDIO_AND_VIDEO_MIME_TYPES)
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
	if (askAvailable) {
		registerAskAction()
	}
}
