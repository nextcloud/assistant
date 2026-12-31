/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import CheckCircleOutlineIcon from 'vue-material-design-icons/CheckCircleOutline.vue'
import FileDocumentPlusOutlineIcon from 'vue-material-design-icons/FileDocumentPlusOutline.vue'
import FormatTextIcon from 'vue-material-design-icons/FormatText.vue'
import ImageOutlineIcon from 'vue-material-design-icons/ImageOutline.vue'
import ImagePlusOutlineIcon from 'vue-material-design-icons/ImagePlusOutline.vue'
import ImageSearchOutlineIcon from 'vue-material-design-icons/ImageSearchOutline.vue'
import PencilOutlineIcon from 'vue-material-design-icons/PencilOutline.vue'
import StickerEmojiIcon from 'vue-material-design-icons/StickerEmoji.vue'
import SubtitlesOutlineIcon from 'vue-material-design-icons/SubtitlesOutline.vue'
import TextLongIcon from 'vue-material-design-icons/TextLong.vue'
import TextRecognitionIcon from 'vue-material-design-icons/TextRecognition.vue'
import ToolboxOutlineIcon from 'vue-material-design-icons/ToolboxOutline.vue'
import TranslateIcon from 'vue-material-design-icons/Translate.vue'
import VolumeHighIcon from 'vue-material-design-icons/VolumeHigh.vue'

import ContentPasteSearchIcon from './components/icons/ContentPasteSearch.vue'
import WaveformIcon from './components/icons/WaveForm.vue'

// task types that have a page of their own in the navigation
const PAGE_TASK_TYPE_IDS = ['chatty-llm', 'assignments']

const TOOL_ICONS = {
	'core:text2text': PencilOutlineIcon,
	'core:text2text:changetone': FormatTextIcon,
	'core:text2text:proofread': CheckCircleOutlineIcon,
	'core:text2image': ImagePlusOutlineIcon,
	'core:analyze-images': ImageSearchOutlineIcon,
	'core:image2text:ocr': TextRecognitionIcon,
	'assistant:text2sticker': StickerEmojiIcon,
	'core:audio2text:subtitles': SubtitlesOutlineIcon,
	'core:text2speech': VolumeHighIcon,
	'core:audio2audio:translate': TranslateIcon,
}

const CATEGORY_ICONS = {
	context: ContentPasteSearchIcon,
	text: TextLongIcon,
	translate: TranslateIcon,
	image: ImageOutlineIcon,
	audio: WaveformIcon,
	generate: FileDocumentPlusOutlineIcon,
}

/**
 * The groups of the workshop in the order they are shown,
 * with the server side categories of the task types they contain
 *
 * @return {Array<{id: string, name: string, categories: string[]}>}
 */
function getGroups() {
	return [
		{ id: 'context', name: t('assistant', 'Your data'), categories: ['context'] },
		{ id: 'text', name: t('assistant', 'Text'), categories: ['text', 'translate'] },
		{ id: 'image', name: t('assistant', 'Images'), categories: ['image'] },
		{ id: 'audio', name: t('assistant', 'Audio and video'), categories: ['audio'] },
		{ id: 'generate', name: t('assistant', 'Files'), categories: ['generate'] },
	]
}

/**
 * @param {object} tool a task type
 * @return {string} the category that decides about the group and the icon of the tool
 */
function getCategoryId(tool) {
	// the server has one category for everything that translates
	return tool.id.startsWith('core:audio2audio') ? 'audio' : tool.category.id
}

/**
 * @param {object} taskType a task type
 * @return {boolean} whether it is a tool and not a page of its own like the chat
 */
export function isTool(taskType) {
	return !PAGE_TASK_TYPE_IDS.includes(taskType.id)
}

/**
 * Sort tools into the groups of the workshop. Empty groups are left out,
 * tools of an unknown category end up in "Other".
 *
 * @param {Array<object>} tools task types
 * @return {Array<{id: string, name: string, tools: object[]}>}
 */
export function groupTools(tools) {
	const groups = getGroups()
	const known = groups.flatMap(group => group.categories)
	return [
		...groups.map(({ id, name, categories }) => ({
			id,
			name,
			tools: tools.filter(tool => categories.includes(getCategoryId(tool))),
		})),
		{
			id: 'other',
			name: t('assistant', 'Other'),
			tools: tools.filter(tool => !known.includes(getCategoryId(tool))),
		},
	].filter(group => group.tools.length > 0)
}

/**
 * @param {object} tool a task type
 * @return {object} the icon component
 */
export function getToolIcon(tool) {
	return TOOL_ICONS[tool.id] ?? CATEGORY_ICONS[getCategoryId(tool)] ?? ToolboxOutlineIcon
}
