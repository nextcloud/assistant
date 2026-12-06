/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import axios from '@nextcloud/axios'
import { getCurrentUser } from '@nextcloud/auth'
import { getClient, getRootPath } from '@nextcloud/files/dav'
import { loadState } from '@nextcloud/initial-state'
import { generateRemoteUrl, generateUrl } from '@nextcloud/router'
import ICAL from 'ical.js'

const MAX_TITLE_LENGTH = 80

/**
 * Apps that can turn an answer into something, enabled for the current user
 *
 * @return {{deck: boolean, calendar: boolean}}
 */
export function getAnswerActionApps() {
	return loadState('assistant', 'answer_action_apps', { deck: false, calendar: false })
}

/**
 * Make a short plain text title from an answer: its first heading, or else its first line
 *
 * @param {string} content The answer in Markdown
 * @return {string} The title, empty if the answer has no text
 */
export function titleFromAnswer(content) {
	const lines = (content ?? '').split('\n').map(line => line.trim()).filter(line => line !== '')
	const line = lines.find(l => /^#{1,6}\s/.test(l)) ?? lines[0] ?? ''
	let title = line
		// heading, quote and list markers
		.replace(/^(#{1,6}\s+|>\s*|[-*+]\s+|\d+[.)]\s+)/, '')
		// links and images: keep the text
		.replace(/!?\[([^\]]*)\]\([^)]*\)/g, '$1')
		// emphasis and code
		.replace(/(\*\*|__|\*|_|`)/g, '')
		.replace(/\s+/g, ' ')
		.trim()
	// "Here is a summary:" style lines make poor titles but are better than nothing
	title = title.replace(/:$/, '')
	if (title.length > MAX_TITLE_LENGTH) {
		title = title.slice(0, MAX_TITLE_LENGTH - 1).trimEnd() + '…'
	}
	return title
}

/**
 * @param {string} title The document title
 * @return {string} A file name with the .md extension
 */
export function documentFileName(title) {
	const name = title
		.replace(/[\\/:*?"<>|…]+/g, ' ')
		.replace(/\s+/g, ' ')
		.trim()
	return (name || t('assistant', 'Assistant answer')) + '.md'
}

/**
 * Write a text file into a folder of the current user, without overwriting an existing file
 *
 * @param {string} folderPath Folder path relative to the user's files root
 * @param {string} fileName The wanted file name
 * @param {string} content The file content
 * @return {Promise<string>} The path of the written file, relative to the user's files root
 */
export async function writeUniqueFile(folderPath, fileName, content) {
	const client = getClient()
	const folder = folderPath.replace(/\/+$/, '')
	const dot = fileName.lastIndexOf('.')
	const base = dot > 0 ? fileName.slice(0, dot) : fileName
	const extension = dot > 0 ? fileName.slice(dot) : ''
	for (let i = 1; i < 100; i++) {
		const path = `${folder}/${i === 1 ? fileName : `${base} (${i})${extension}`}`
		// with overwrite: false the server refuses an existing file and the client returns false
		const written = await client.putFileContents(getRootPath() + path, content, {
			overwrite: false,
			contentLength: false,
			headers: { 'Content-Type': 'text/markdown' },
		})
		if (written !== false) {
			return path
		}
	}
	throw new Error('No free file name found')
}

// Deck, see https://deck.readthedocs.io/en/latest/API/
const deckUrl = (path) => generateUrl('/apps/deck/api/v1.0' + path)
const deckConfig = { headers: { 'OCS-APIRequest': 'true' } }

/**
 * @return {Promise<Array<{id: number, title: string}>>} The Deck boards the user can add cards to
 */
export async function fetchDeckBoards() {
	const response = await axios.get(deckUrl('/boards'), deckConfig)
	return response.data
		.filter(board => !board.archived && !board.deletedAt && board.permissions?.PERMISSION_EDIT)
		.map(board => ({ id: board.id, title: board.title }))
}

/**
 * @param {number} boardId The board ID
 * @return {Promise<Array<{id: number, title: string}>>} The lists (stacks) of the board, in board order
 */
export async function fetchDeckStacks(boardId) {
	const response = await axios.get(deckUrl(`/boards/${boardId}/stacks`), deckConfig)
	return response.data
		.sort((a, b) => a.order - b.order)
		.map(stack => ({ id: stack.id, title: stack.title }))
}

/**
 * @param {number} boardId The board ID
 * @param {number} stackId The stack ID
 * @param {string} title The card title
 * @param {string} description The card description in Markdown
 * @return {Promise<string>} The URL of the new card
 */
export async function createDeckCard(boardId, stackId, title, description) {
	const response = await axios.post(deckUrl(`/boards/${boardId}/stacks/${stackId}/cards`), {
		title,
		description,
		type: 'plain',
		order: 999,
	}, deckConfig)
	return generateUrl('/apps/deck/board/{boardId}/card/{cardId}', { boardId, cardId: response.data.id })
}

// Calendar (CalDAV)
const NS_DAV = 'DAV:'
const NS_CALDAV = 'urn:ietf:params:xml:ns:caldav'
const NS_APPLE = 'http://apple.com/ns/ical/'

/**
 * @return {Promise<Array<{url: string, displayName: string, color: string|null}>>} The calendars the user can add events to
 */
export async function fetchWritableCalendars() {
	const uid = getCurrentUser()?.uid
	const url = generateRemoteUrl(`dav/calendars/${encodeURIComponent(uid)}/`)
	const response = await axios.request({
		method: 'PROPFIND',
		url,
		headers: { Depth: '1', 'Content-Type': 'application/xml; charset=utf-8' },
		data: `<?xml version="1.0"?>
<d:propfind xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav" xmlns:a="http://apple.com/ns/ical/">
	<d:prop><d:displayname/><d:resourcetype/><c:supported-calendar-component-set/><d:current-user-privilege-set/><a:calendar-color/></d:prop>
</d:propfind>`,
	})
	const xml = new DOMParser().parseFromString(response.data, 'application/xml')
	const calendars = []
	for (const node of xml.getElementsByTagNameNS(NS_DAV, 'response')) {
		const isCalendar = node.getElementsByTagNameNS(NS_CALDAV, 'calendar').length > 0
		const supportsEvents = [...node.getElementsByTagNameNS(NS_CALDAV, 'comp')].some(comp => comp.getAttribute('name') === 'VEVENT')
		const privileges = [...node.getElementsByTagNameNS(NS_DAV, 'privilege')].map(p => p.firstElementChild?.localName)
		const canWrite = privileges.includes('write') || privileges.includes('write-content') || privileges.includes('bind')
		if (!isCalendar || !supportsEvents || !canWrite) {
			continue
		}
		calendars.push({
			url: new URL(node.getElementsByTagNameNS(NS_DAV, 'href')[0].textContent, window.location.href).href,
			displayName: node.getElementsByTagNameNS(NS_DAV, 'displayname')[0]?.textContent || t('assistant', 'Calendar'),
			color: node.getElementsByTagNameNS(NS_APPLE, 'calendar-color')[0]?.textContent || null,
		})
	}
	return calendars
}

/**
 * @param {string} calendarUrl The calendar collection URL
 * @param {object} event The event
 * @param {string} event.title The summary
 * @param {string} event.description The description
 * @param {Date} event.start The start
 * @param {Date} event.end The end
 * @param {boolean} event.allDay Whether start and end are whole days, end exclusive
 */
export async function createCalendarEvent(calendarUrl, { title, description, start, end, allDay }) {
	const uid = crypto.randomUUID()
	const toTime = (date) => allDay
		? new ICAL.Time({ year: date.getFullYear(), month: date.getMonth() + 1, day: date.getDate(), isDate: true })
		: ICAL.Time.fromJSDate(date, true)
	const calendar = new ICAL.Component(['vcalendar', [], []])
	calendar.updatePropertyWithValue('prodid', '-//Nextcloud Assistant//EN')
	calendar.updatePropertyWithValue('version', '2.0')
	const vevent = new ICAL.Component('vevent')
	vevent.updatePropertyWithValue('uid', uid)
	vevent.updatePropertyWithValue('dtstamp', ICAL.Time.fromJSDate(new Date(), true))
	vevent.updatePropertyWithValue('dtstart', toTime(start))
	vevent.updatePropertyWithValue('dtend', toTime(end))
	vevent.updatePropertyWithValue('summary', title)
	if (description) {
		vevent.updatePropertyWithValue('description', description)
	}
	calendar.addSubcomponent(vevent)
	await axios.put(calendarUrl.replace(/\/?$/, '/') + uid + '.ics', calendar.toString(), {
		headers: { 'Content-Type': 'text/calendar; charset=utf-8', 'If-None-Match': '*' },
	})
}
