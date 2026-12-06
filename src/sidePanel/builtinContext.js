/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Context of the current page for apps that don't provide one themselves:
// the Files app and the Viewer through their public APIs, other apps through their URLs.
// Only loaded with the side panel.

import { subscribe, unsubscribe } from '@nextcloud/event-bus'
import { getSidebar } from '@nextcloud/files'
import { generateUrl } from '@nextcloud/router'

import { CONTEXT_TYPES, getAppContext, getFilesList, normalizeContext, onAppContextChange } from './context.js'
import { isAppPage } from './state.js'

const FILES_EVENTS = [
	'files:list:updated',
	'files:sidebar:opened',
	'files:sidebar:closed',
	'files:navigation:changed',
	'files:node:renamed',
	'files:node:deleted',
]

/**
 * The page path without the web root and without index.php
 *
 * @return {string}
 */
function getPagePath() {
	const webroot = window.OC?.webroot ?? ''
	let path = window.location.pathname
	if (webroot && path.startsWith(webroot)) {
		path = path.slice(webroot.length)
	}
	return path.replace(/^\/index\.php/, '') || '/'
}

/**
 * The first part of the page title, without the app and instance names
 * and without an unread counter like "(3) "
 *
 * @param {string} appName The app name the title should contain to be trusted
 * @return {string}
 */
function getTitleFromDocument(appName) {
	const parts = document.title.split(' - ').map(p => p.trim())
	// "<item> - <app> - <instance>": anything else is a list view or a generic title
	if (parts.length < 3 || !parts.slice(1, -1).includes(appName)) {
		return ''
	}
	return parts[0].replace(/^\(\d+\+?\)\s*/, '').trim()
}

/**
 * @param {object} node A node of @nextcloud/files
 * @return {object|null}
 */
function contextFromNode(node) {
	if (!node || node.fileid === undefined || node.fileid === null) {
		return null
	}
	const isFolder = node.type === 'folder'
	const title = node.displayname || node.basename
	if (!title) {
		return null
	}
	return {
		appId: 'files',
		type: isFolder ? CONTEXT_TYPES.FOLDER : CONTEXT_TYPES.FILE,
		id: String(node.fileid),
		title,
		url: generateUrl('/f/{fileId}', { fileId: node.fileid }),
		path: node.path,
		mime: isFolder ? 'httpd/unix-directory' : node.mime,
	}
}

/**
 * The file open in the Viewer, on any page
 *
 * @return {object|null}
 */
function getViewerContext() {
	const viewer = window.OCA?.Viewer
	const fileInfo = viewer?.file ? viewer.fileInfo : null
	if (!fileInfo || !document.querySelector('#viewer')) {
		return null
	}
	const fileId = fileInfo.fileid ?? fileInfo.id
	const title = fileInfo.basename ?? fileInfo.name ?? viewer.file.split('/').pop()
	if (!fileId || !title) {
		return null
	}
	return {
		appId: 'viewer',
		type: CONTEXT_TYPES.FILE,
		id: String(fileId),
		title,
		url: generateUrl('/f/{fileId}', { fileId }),
		path: fileInfo.filename ?? viewer.file,
		mime: fileInfo.mime,
	}
}

/**
 * Talk, Deck, Mail and Calendar items recognised by their URL
 *
 * @param {string} path The page path
 * @return {object|null}
 */
function getUrlContext(path) {
	const url = window.location.pathname + window.location.search + window.location.hash
	const query = new URLSearchParams(window.location.search)

	// Talk: /call/<token> or /apps/spreed?token=<token>
	const talkToken = path.match(/^\/call\/([a-z0-9]+)/i)?.[1]
		?? (path.startsWith('/apps/spreed') ? query.get('token') : null)
	if (talkToken) {
		return {
			appId: 'spreed',
			type: CONTEXT_TYPES.TALK_ROOM,
			id: talkToken,
			title: getTitleFromDocument('Talk') || t('assistant', 'Talk conversation'),
			url: generateUrl('/call/{token}', { token: talkToken }),
		}
	}

	// Deck: /apps/deck/board/<id>[/card/<id>], also the old hash routes /apps/deck/#/board/…
	if (path.startsWith('/apps/deck')) {
		const deckPath = path + window.location.hash.replace(/^#/, '')
		const match = deckPath.match(/\/board\/(\d+)(?:\/card\/(\d+))?/)
		if (match) {
			const [, boardId, cardId] = match
			if (cardId) {
				const cardTitle = document.querySelector('.app-sidebar-header__mainname')?.textContent?.trim()
				return {
					appId: 'deck',
					type: CONTEXT_TYPES.DECK_CARD,
					id: cardId,
					title: cardTitle || t('assistant', 'Deck card'),
					titlePending: !cardTitle,
					url: generateUrl('/apps/deck/board/{boardId}/card/{cardId}', { boardId, cardId }),
				}
			}
			const boardTitle = getTitleFromDocument('Deck')
			return {
				appId: 'deck',
				type: CONTEXT_TYPES.DECK_BOARD,
				id: boardId,
				title: boardTitle || t('assistant', 'Deck board'),
				titlePending: !boardTitle,
				url: generateUrl('/apps/deck/board/{boardId}', { boardId }),
			}
		}
	}

	// Mail: /apps/mail/box/<mailbox>/thread/<id>
	const mailMatch = path.match(/^\/apps\/mail\/box\/([^/]+)\/thread\/(\d+)/)
	if (mailMatch) {
		return {
			appId: 'mail',
			type: CONTEXT_TYPES.MAIL_THREAD,
			id: mailMatch[2],
			title: getTitleFromDocument('Mail') || t('assistant', 'Email thread'),
			url,
		}
	}

	// Calendar: /apps/calendar/<view>/<date>/edit/<popover|sidebar|full>/<objectId>/<recurrenceId>
	const calendarMatch = path.match(/^\/apps\/calendar\/.*\/edit\/[a-z]+\/([^/]+)/)
	if (calendarMatch) {
		return {
			appId: 'calendar',
			type: CONTEXT_TYPES.CALENDAR_EVENT,
			id: calendarMatch[1],
			title: t('assistant', 'Calendar event'),
			url,
		}
	}

	return null
}

/**
 * Follow the context of the current page
 *
 * @param {(context: object|null) => void} onChange Called with the new context (or null) when it changes
 * @return {{ stop: () => void, refresh: () => void }}
 */
export function watchPageContext(onChange) {
	let lastKey = null
	let timer = null

	const getFilesContext = () => {
		if (!isAppPage('files') || !window.OCP?.Files?.Router) {
			return null
		}
		try {
			const sidebar = getSidebar()
			if (sidebar.available && sidebar.isOpen && sidebar.node) {
				return contextFromNode(sidebar.node)
			}
		} catch (error) {
			console.debug('[assistant] files sidebar not available', error)
		}
		const { folder: lastFolder, contents: lastContents } = getFilesList()
		// the active file (opened, focused with the keyboard or with its menu open) is in the route
		const fileId = parseInt(window.OCP.Files.Router.params?.fileid, 10)
		if (Number.isFinite(fileId) && lastFolder && fileId !== lastFolder.fileid) {
			const node = lastContents.find(n => n.fileid === fileId)
			if (node) {
				return contextFromNode(node)
			}
		}
		// the current folder, except the root of a view: "All files" is not much of a context
		if (lastFolder && lastFolder.path && lastFolder.path !== '/') {
			return contextFromNode(lastFolder)
		}
		return null
	}

	let retries = 0

	const evaluate = () => {
		timer = null
		const appContext = getAppContext()
		const rawContext = appContext ?? getViewerContext() ?? getFilesContext() ?? getUrlContext(getPagePath())
		const context = appContext ?? normalizeContext(rawContext)
		const key = context ? JSON.stringify(context) : null
		if (key !== lastKey) {
			lastKey = key
			retries = 0
			onChange(context)
		}
		// the app renders the title of the item a moment later: look again a few times
		if (rawContext?.titlePending && retries < 5) {
			retries++
			timer = setTimeout(evaluate, 400)
		}
	}

	// route changes and titles often settle a moment after the event
	const schedule = () => {
		if (timer === null) {
			timer = setTimeout(evaluate, 150)
		}
	}

	const filesHandlers = FILES_EVENTS.map(name => [name, schedule])
	filesHandlers.forEach(([name, handler]) => subscribe(name, handler))
	const stopAppContext = onAppContextChange(schedule)

	window.addEventListener('popstate', schedule)
	window.addEventListener('hashchange', schedule)
	// the Navigation API also reports history.pushState/replaceState of the apps' routers
	const navigation = window.navigation
	navigation?.addEventListener?.('currententrychange', schedule)

	// titles are set by the apps after their data loaded
	const titleObserver = new MutationObserver(schedule)
	const titleElement = document.querySelector('head > title')
	if (titleElement) {
		titleObserver.observe(titleElement, { childList: true, characterData: true, subtree: true })
	}
	// the Viewer modal is added to and removed from the body
	const bodyObserver = new MutationObserver(schedule)
	bodyObserver.observe(document.body, { childList: true })

	evaluate()

	return {
		refresh: schedule,
		stop() {
			clearTimeout(timer)
			filesHandlers.forEach(([name, handler]) => unsubscribe(name, handler))
			stopAppContext()
			window.removeEventListener('popstate', schedule)
			window.removeEventListener('hashchange', schedule)
			navigation?.removeEventListener?.('currententrychange', schedule)
			titleObserver.disconnect()
			bodyObserver.disconnect()
		},
	}
}
