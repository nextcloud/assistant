/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Context contract between Nextcloud apps and the Assistant side panel.
// Part of the main bundle so that contexts emitted before the panel is opened are kept.
// See docs/developer/web-integration.md.

import { emit, subscribe } from '@nextcloud/event-bus'

export const CONTEXT_CHANGED_EVENT = 'assistant:context:changed'
export const CONTEXT_REQUEST_EVENT = 'assistant:context:request'

export const CONTEXT_TYPES = {
	FILE: 'file',
	FOLDER: 'folder',
	TALK_ROOM: 'talk-room',
	DECK_BOARD: 'deck-board',
	DECK_CARD: 'deck-card',
	MAIL_THREAD: 'mail-thread',
	CALENDAR_EVENT: 'calendar-event',
	TEXT_SELECTION: 'text-selection',
}

const MAX_TITLE_LENGTH = 200
const MAX_SUGGESTIONS = 4
const MAX_TEXT_LENGTH = 10000

let appContext = null
const listeners = new Set()
// last folder and contents shown by the Files app, kept from page load on
// because the Files app announces them only when its list changes
let filesList = { folder: null, contents: [] }

/**
 * @param {string|number|undefined} value Any value
 * @param {number} maxLength Cut longer strings
 * @return {string}
 */
function cleanString(value, maxLength = MAX_TITLE_LENGTH) {
	if (typeof value !== 'string' && typeof value !== 'number') {
		return ''
	}
	return String(value).trim().slice(0, maxLength)
}

/**
 * Validate a context object given by an app
 *
 * @param {object|null} context The context
 * @return {object|null} A clean copy, null if the context is unusable
 */
export function normalizeContext(context) {
	if (context === null || typeof context !== 'object') {
		return null
	}
	const type = cleanString(context.type, 64)
	const title = cleanString(context.title)
	if (type === '' || title === '') {
		console.warn('[assistant] ignoring a context without type or title', context)
		return null
	}
	const url = cleanString(context.url, 2000)
	const suggestions = Array.isArray(context.suggestions)
		? context.suggestions
				.map(s => ({ label: cleanString(s?.label), prompt: cleanString(s?.prompt, 2000) }))
				.filter(s => s.label !== '' && s.prompt !== '')
				.slice(0, MAX_SUGGESTIONS)
		: []
	const normalized = {
		appId: cleanString(context.appId, 64),
		type,
		id: cleanString(context.id, 200),
		title,
		url: url.startsWith('/') || /^https?:\/\//.test(url) ? url : '',
		icon: typeof context.icon === 'string' ? context.icon : '',
		suggestions,
	}
	if (type === CONTEXT_TYPES.TEXT_SELECTION) {
		normalized.text = cleanString(context.text, MAX_TEXT_LENGTH)
		if (normalized.text === '') {
			return null
		}
	}
	// a file id is what the Assistant needs to attach the file
	if (type === CONTEXT_TYPES.FILE && /^\d+$/.test(normalized.id)) {
		normalized.fileId = parseInt(normalized.id, 10)
	}
	if (typeof context.path === 'string') {
		normalized.path = cleanString(context.path, 4000)
	}
	if (typeof context.mime === 'string') {
		normalized.mime = cleanString(context.mime, 255)
	}
	return normalized
}

/**
 * Set the context of the current page, null when the user leaves it
 *
 * @param {object|null} context The context, see the contract in the developer docs
 */
export function setAppContext(context) {
	appContext = normalizeContext(context)
	listeners.forEach(listener => listener(appContext))
}

export function getAppContext() {
	return appContext
}

/**
 * @param {(context: object|null) => void} listener Called with the new app context
 * @return {() => boolean} Unsubscribes the listener
 */
export function onAppContextChange(listener) {
	listeners.add(listener)
	return () => listeners.delete(listener)
}

/**
 * Ask the apps on the page to emit their current context again
 */
export function requestAppContext() {
	emit(CONTEXT_REQUEST_EVENT, {})
}

export function getFilesList() {
	return filesList
}

export function initContextBus() {
	subscribe(CONTEXT_CHANGED_EVENT, setAppContext)
	subscribe('files:list:updated', ({ folder, contents } = {}) => {
		filesList = { folder: folder ?? null, contents: contents ?? [] }
	})
}
