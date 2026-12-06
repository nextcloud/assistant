/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Part of the main bundle: keep it free of heavy imports.

// open state and conversation are kept per browser tab, they survive the page loads
// between Nextcloud apps but don't leak into a fresh tab
const OPEN_KEY = 'assistant-side-panel-open'
const SESSION_KEY = 'assistant-side-panel-session-id'
// the width is a device preference, shared between tabs
const WIDTH_KEY = 'assistant-side-panel-width'

export const PANEL_ID = 'assistant-side-panel'
export const PANEL_OPEN_CLASS = 'assistant-side-panel-open'
export const PANEL_MIN_WIDTH = 320
export const PANEL_MAX_WIDTH = 960
export const PANEL_DEFAULT_WIDTH = 420
// Nextcloud's mobile breakpoint: below it the panel covers the page
export const MOBILE_BREAKPOINT = 1024
// what the app content keeps at least next to the panel
export const MIN_CONTENT_WIDTH = 560

/**
 * @param {Storage} storage The storage to read from
 * @param {string} key The key
 * @return {string|null}
 */
function read(storage, key) {
	try {
		return storage.getItem(key)
	} catch (e) {
		// storage disabled
		return null
	}
}

/**
 * @param {Storage} storage The storage to write to
 * @param {string} key The key
 * @param {string|null} value The value, null removes the key
 */
function write(storage, key, value) {
	try {
		if (value === null) {
			storage.removeItem(key)
		} else {
			storage.setItem(key, value)
		}
	} catch (e) {
		// storage disabled or full: the panel just forgets its state
	}
}

export function isPanelOpenStored() {
	return read(window.sessionStorage, OPEN_KEY) === '1'
}

export function storePanelOpen(open) {
	write(window.sessionStorage, OPEN_KEY, open ? '1' : null)
}

export function getStoredSessionId() {
	const id = parseInt(read(window.sessionStorage, SESSION_KEY), 10)
	return Number.isFinite(id) ? id : null
}

export function storeSessionId(sessionId) {
	write(window.sessionStorage, SESSION_KEY, sessionId === null ? null : String(sessionId))
}

/**
 * The largest width the panel can have in the current window
 *
 * @return {number}
 */
export function getMaxPanelWidth() {
	return Math.max(PANEL_MIN_WIDTH, Math.min(PANEL_MAX_WIDTH, window.innerWidth - MIN_CONTENT_WIDTH))
}

export function clampPanelWidth(width) {
	return Math.round(Math.min(getMaxPanelWidth(), Math.max(PANEL_MIN_WIDTH, width)))
}

export function getStoredWidth() {
	const width = parseInt(read(window.localStorage, WIDTH_KEY), 10)
	return Number.isFinite(width) ? width : PANEL_DEFAULT_WIDTH
}

export function storeWidth(width) {
	write(window.localStorage, WIDTH_KEY, String(width))
}

/**
 * Set the panel width used by the page layout. The CSS clamps it to the window again,
 * so a window that got narrower since does not lose its content.
 *
 * @param {number} width The width in px
 */
export function applyPanelWidth(width) {
	document.body.style.setProperty('--assistant-panel-width', width + 'px')
}

/**
 * The page content element, apps written with Vue replace #content with #content-vue
 *
 * @return {HTMLElement|null}
 */
export function getContentElement() {
	return document.querySelector('body > #content') ?? document.querySelector('body > #content-vue')
}

/**
 * @param {string} appId The app id
 * @return {boolean} The page belongs to this app
 */
export function isAppPage(appId) {
	return getContentElement()?.classList.contains('app-' + appId) ?? false
}

/**
 * The Assistant page shows the full Assistant already
 *
 * @return {boolean}
 */
export function isAssistantPage() {
	return isAppPage('assistant')
}
