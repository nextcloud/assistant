/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

export const MAX_TEXT_INPUT_LENGTH = 64_000
export const MAX_ATTACHED_FILES = 10

export const TASK_STATUS_INT = {
	cancelled: 5,
	failed: 4,
	successful: 3,
	running: 2,
	scheduled: 1,
	unknown: 0,
}

export const TASK_STATUS_INT_TO_STRING = {
	5: 'STATUS_CANCELLED',
	4: 'STATUS_FAILED',
	3: 'STATUS_SUCCESSFUL',
	2: 'STATUS_RUNNING',
	1: 'STATUS_SCHEDULED',
	0: 'STATUS_UNKNOWN',
}

export const TASK_STATUS_STRING = {
	cancelled: 'STATUS_CANCELLED',
	failed: 'STATUS_FAILED',
	successful: 'STATUS_SUCCESSFUL',
	running: 'STATUS_RUNNING',
	scheduled: 'STATUS_SCHEDULED',
	unknown: 'STATUS_UNKNOWN',
}

export const TASK_CATEGORIES = {
	text_generation: 0,
	image_generation: 1,
	speech_to_text: 2,
}

export const SHAPE_TYPES = {
	Number: 0,
	Text: 1,
	Image: 2,
	Audio: 3,
	Video: 4,
	File: 5,
	ListOfNumbers: 10,
	ListOfTexts: 11,
	ListOfImages: 12,
	ListOfAudios: 13,
	ListOfVideos: 14,
	ListOfFiles: 15,
}

export const SHAPE_TYPE_NAMES = {
	Number: 'Number',
	Text: 'Text',
	Image: 'Image',
	Audio: 'Audio',
	Video: 'Video',
	File: 'File',
	Enum: 'Enum',
	ListOfNumbers: 'ListOfNumbers',
	ListOfTexts: 'ListOfTexts',
	ListOfImages: 'ListOfImages',
	ListOfAudios: 'ListOfAudios',
	ListOfVideos: 'ListOfVideos',
	ListOfFiles: 'ListOfFiles',
}

export const VALID_AUDIO_MIME_TYPES = [
	'audio/*',
]

export const VALID_IMAGE_MIME_TYPES = [
	'image/*',
]

export const VALID_VIDEO_MIME_TYPES = [
	'video/*',
]

export const PLAYLIST_MIME_TYPES = [
	'audio/mpegurl',
	'audio/x-mpegurl',
	'audio/x-scpls',
]

export const VALID_AUDIO_AND_VIDEO_MIME_TYPES = [
	...VALID_AUDIO_MIME_TYPES,
	...VALID_VIDEO_MIME_TYPES,
]

// Accepted input file types of task types for which the default of the input shape type does not fit
export const TASK_TYPE_INPUT_MIME_TYPES = {
	'core:audio2text': VALID_AUDIO_AND_VIDEO_MIME_TYPES,
	'core:audio2text:subtitles': VALID_AUDIO_AND_VIDEO_MIME_TYPES,
}

export const TRANSLATABLE_DOCUMENT_MIME_TYPES = [
	'application/vnd.openxmlformats-officedocument.wordprocessingml.document', // docx
	'application/vnd.oasis.opendocument.text', // odt
]

export const VALID_TEXT_MIME_TYPES = [
	'text/rtf',
	'text/plain',
	'text/markdown',
	'application/msword', // doc
	'application/vnd.openxmlformats-officedocument.wordprocessingml.document', // docx
	'application/vnd.oasis.opendocument.text', // odt
	'application/pdf', // pdf
]
