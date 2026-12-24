/*!
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { generateOcsUrl } from '@nextcloud/router'
import axios from '@nextcloud/axios'
import { loadState } from '@nextcloud/initial-state'

import { PLAYLIST_MIME_TYPES } from './constants.js'

const uploadEndpointUrl = generateOcsUrl('/apps/assistant/api/v1/input-file')

/**
 * Whether a failed request may succeed when it is sent again:
 * a request that got no response (network error) or a server error
 *
 * @param {object} error The error of an axios request, anything else is not temporary
 * @return {boolean}
 */
export function isTemporaryRequestError(error) {
	if (error?.response) {
		return error.response.status >= 500
	}
	return error?.request !== undefined
}

let mytimer = 0
export function delay(callback, ms = 0) {
	clearTimeout(mytimer)
	mytimer = setTimeout(callback, ms)
}

/**
 * Parse special symbols in text like &amp; &lt; &gt; &sect;
 * FIXME upstream: https://github.com/nextcloud-libraries/nextcloud-vue/issues/4492
 *
 * @param {string} text The text to parse
 */
export function parseSpecialSymbols(text) {
	const temp = document.createElement('textarea')
	temp.innerHTML = text.replace(/&/gmi, '&amp;')
	text = temp.value.replace(/&amp;/gmi, '&').replace(/&lt;/gmi, '<')
		.replace(/&gt;/gmi, '>').replace(/&sect;/gmi, '§')
		.replace(/^\s+|\s+$/g, '') // remove trailing and leading whitespaces
		.replace(/\r\n|\n|\r/gm, '\n') // remove line breaks
	return text
}

/**
 * Turn the HTML of an NcRichContenteditable into the text it shows.
 * NcRichContenteditable's own parseContent decodes &nbsp; and &amp; only, so a typed < or >
 * would reach the task as &lt; or &gt;. Here the tags are removed first and every entity is
 * decoded once afterwards, so a typed "<" and a typed "&lt;" stay distinct.
 * FIXME upstream: https://github.com/nextcloud-libraries/nextcloud-vue/issues/4492
 * Remove together with PlainTextEditor once fixed.
 *
 * @param {string} html The innerHTML of the contenteditable element
 * @return {string}
 */
export function richEditorHtmlToText(html) {
	const withoutTags = html
		.replace(/<br>/gmi, '\n')
		.replace(/<\/div>/gmi, '\n')
		// Stops at the first ">", which is enough here: the editor only takes plain text (plaintext-only,
		// or pasting (not dropping) as text where that is unsupported) and gets no user data for mention
		// bubbles, so no markup with attributes reaches it
		.replace(/<[^>]*>/gm, '')
	const textarea = document.createElement('textarea')
	textarea.innerHTML = withoutTags
	return textarea.value
		.replace(/\u00a0/gm, ' ')
		.replace(/^\n$/, '')
}

/**
 * Playlists are text files, so a wildcard like 'audio/*' does not cover them.
 *
 * @param {string} mime The MIME type to check
 * @param {string[]} acceptedTypes Accepted MIME types, which may use a wildcard subtype like 'video/*'
 */
export function isMimeTypeAccepted(mime, acceptedTypes) {
	return acceptedTypes.some((accepted) => accepted === mime
		|| (accepted.endsWith('/*') && mime.startsWith(accepted.slice(0, -1)) && !PLAYLIST_MIME_TYPES.includes(mime)))
}

/**
 * Files without a known type are accepted. Some browsers report the generic
 * 'application/octet-stream' for files they do not recognize, so it counts as unknown.
 *
 * @param {string[]} mimeTypes The MIME types of the files the user picked
 * @param {string[]|undefined} acceptedTypes Accepted MIME types, everything is accepted if empty
 */
export function areInputFileTypesAccepted(mimeTypes, acceptedTypes) {
	return !acceptedTypes?.length
		|| mimeTypes.every((mime) => !mime || mime === 'application/octet-stream' || isMimeTypeAccepted(mime, acceptedTypes))
}

export function uploadInputFile(file) {
	const formData = new FormData()
	formData.append('data', file)
	formData.append('filename', file.name)
	return axios.post(uploadEndpointUrl, formData)
}

/**
 * Ask for browser notification permission, meant to be called from a user
 * gesture handler. Denial is not surfaced: the in-app notification still
 * works without browser notifications.
 *
 * @return {Promise<boolean>} true if the permission was freshly granted
 * (the notifications app only registers its web push subscription on page
 * load, so the caller should reload once to activate browser delivery)
 */
export async function requestBrowserNotificationPermission() {
	if (!('Notification' in window) || Notification.permission !== 'default') {
		return false
	}
	let permission
	try {
		permission = await Notification.requestPermission()
	} catch (error) {
		console.debug('Browser notification permission request failed', error)
		return false
	}
	return permission === 'granted'
}

/**
 * @return {string|null} The current user's Talk attachments folder, null when Talk is not available or does not allow attachments
 */
export function getTalkAttachmentFolder() {
	const attachments = loadState('core', 'capabilities', {})?.spreed?.config?.attachments
	if (!attachments?.allowed) {
		return null
	}
	return attachments.folder || '/Talk'
}
