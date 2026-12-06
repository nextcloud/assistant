/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Opens and closes the side panel. Part of the main bundle: the panel itself is lazy loaded.

import './layout.css'

import { emit } from '@nextcloud/event-bus'

import {
	MOBILE_BREAKPOINT,
	PANEL_ID,
	PANEL_OPEN_CLASS,
	applyPanelWidth,
	getContentElement,
	getStoredWidth,
	isAssistantPage,
	isPanelOpenStored,
	storePanelOpen,
} from './state.js'

let container = null
let unmount = null
let viewerObserver = null
const openStateListeners = new Set()

export function isSidePanelOpen() {
	return container !== null
}

/**
 * @param {(open: boolean) => void} listener Called with the open state when it changes
 */
export function onSidePanelOpenChange(listener) {
	openStateListeners.add(listener)
}

function notifyOpenState() {
	openStateListeners.forEach(listener => listener(container !== null))
	// some apps only lay out again on window resize, not when their container changes
	window.dispatchEvent(new Event('resize'))
}

/**
 * The Viewer is a modal covering the page: while it is open the panel goes above it,
 * the page layout leaves room for it, and the Viewer keeps the panel in its focus trap.
 */
function watchViewer() {
	const isViewerOpen = () => document.querySelector('#viewer.modal-mask') !== null && window.innerWidth >= MOBILE_BREAKPOINT
	// the Viewer resets its additional focus trap elements while opening and when its sidebar
	// toggles: add the panel again whenever the user is about to focus something in it
	const addToViewerTrap = () => {
		if (isViewerOpen()) {
			emit('viewer:trapElements:changed', container)
		}
	}
	const update = () => {
		container?.classList.toggle('assistant-side-panel--above-viewer', isViewerOpen())
		addToViewerTrap()
	}
	container.addEventListener('pointerdown', addToViewerTrap, true)
	viewerObserver = new MutationObserver(update)
	viewerObserver.observe(document.body, { childList: true })
	update()
}

/**
 * Open the side panel
 *
 * @param {object} options Options
 * @param {boolean} options.focus Move the focus into the panel (when the user opened it)
 */
export async function openSidePanel({ focus = true } = {}) {
	if (container !== null) {
		return
	}
	const content = getContentElement()
	if (!content) {
		return
	}
	applyPanelWidth(getStoredWidth())
	container = document.createElement('aside')
	container.id = PANEL_ID
	container.setAttribute('aria-label', t('assistant', 'Nextcloud Assistant'))
	content.after(container)
	document.body.classList.add(PANEL_OPEN_CLASS)
	storePanelOpen(true)
	watchViewer()
	notifyOpenState()

	const opened = container
	const { mountSidePanel } = await import('./panel.js')
	// closed while loading
	if (container !== opened) {
		return
	}
	unmount = mountSidePanel(container, {
		autoFocus: focus,
		onClose: () => closeSidePanel(),
	})
}

/**
 * Close the side panel
 *
 * @param {object} options Options
 * @param {boolean} options.restoreFocus Move the focus back to the header button
 */
export function closeSidePanel({ restoreFocus = true } = {}) {
	if (container === null) {
		return
	}
	viewerObserver?.disconnect()
	viewerObserver = null
	unmount?.()
	unmount = null
	container.remove()
	container = null
	document.body.classList.remove(PANEL_OPEN_CLASS)
	storePanelOpen(false)
	notifyOpenState()
	if (restoreFocus) {
		document.querySelector('#header #assistant button')?.focus()
	}
}

export function toggleSidePanel() {
	if (isSidePanelOpen()) {
		closeSidePanel()
	} else {
		openSidePanel({ focus: true })
	}
}

/**
 * Open the panel again if it was open on the previous page of this tab
 */
export function restoreSidePanel() {
	// on narrow screens the panel covers the page: the user navigated to see that page
	if (isPanelOpenStored() && !isAssistantPage() && window.innerWidth >= MOBILE_BREAKPOINT) {
		openSidePanel({ focus: false })
	}
}
