/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Reads a little of the user's own data from their Nextcloud (recently changed
// documents, the next calendar event) to offer suggestions that fit them.
// Nothing is sent to an AI provider here: the data only ends up in a prompt
// if the user picks the suggestion and sends the message.

import axios from '@nextcloud/axios'
import { getClient, getRecentSearch, getRootPath } from '@nextcloud/files/dav'
import { generateOcsUrl } from '@nextcloud/router'

const CACHE_TTL = 5 * 60 * 1000
const RECENT_FILES_MAX_AGE = 7 * 24 * 60 * 60
const UPCOMING_EVENT_MAX_AHEAD = 2 * 24 * 60 * 60 * 1000

// documents that the Context Agent can read as text
const DOCUMENT_MIMES = [
	/^text\/(plain|markdown)$/,
	/^application\/pdf$/,
	/^application\/msword$/,
	/^application\/vnd\.openxmlformats-officedocument\./,
	/^application\/vnd\.oasis\.opendocument\.(text|spreadsheet|presentation)$/,
]

let cache = null

/**
 * The most recently changed document of the user
 *
 * @return {Promise<{name: string, path: string}|null>}
 */
async function getRecentDocument() {
	const since = Math.round(Date.now() / 1000) - RECENT_FILES_MAX_AGE
	const response = await getClient().getDirectoryContents('/', {
		details: true,
		data: getRecentSearch(since, 20),
		headers: {
			method: 'SEARCH',
			'Content-Type': 'application/xml; charset=utf-8',
		},
		deep: true,
	})
	const rootPath = getRootPath()
	const file = response.data.find(stat => stat.type === 'file'
		&& stat.filename.startsWith(rootPath + '/')
		&& DOCUMENT_MIMES.some(mime => mime.test(stat.mime ?? '')))
	if (!file) {
		return null
	}
	return {
		name: file.basename,
		path: file.filename.slice(rootPath.length + 1),
	}
}

/**
 * The next event of the user in the coming two days, from the dashboard
 * widget of the Calendar app, which already does the CalDAV work
 *
 * @return {Promise<{title: string, when: string}|null>}
 */
async function getUpcomingEvent() {
	const response = await axios.get(generateOcsUrl('apps/dashboard/api/v2/widget-items'), {
		params: { widgets: ['calendar'], limit: 3 },
	})
	const items = response.data?.ocs?.data?.calendar?.items ?? []
	const now = Date.now()
	const event = items.find(item => {
		// the calendar widget uses the start of the event as sinceId
		const start = Number(item.sinceId) * 1000
		return item.title && start >= now && start - now <= UPCOMING_EVENT_MAX_AHEAD
	})
	if (!event) {
		return null
	}
	return {
		title: event.title,
		when: event.subtitle ?? '',
	}
}

/**
 * Get the user data for personal suggestions; failures are ignored so the
 * welcome screen can always fall back to the generic suggestions
 *
 * @param {object} options What to look for
 * @param {boolean} options.recentDocument Look for a recently changed document
 * @param {boolean} options.upcomingEvent Look for an upcoming calendar event
 * @return {Promise<{recentDocument: object|null, upcomingEvent: object|null}>}
 */
export function getPersonalContext({ recentDocument, upcomingEvent }) {
	const key = `${recentDocument}-${upcomingEvent}`
	if (cache && cache.key === key && Date.now() - cache.time < CACHE_TTL) {
		return cache.promise
	}
	const ignoreError = (error) => {
		console.debug('[assistant] could not load data for personal suggestions', error)
		return null
	}
	const promise = Promise.all([
		recentDocument ? getRecentDocument().catch(ignoreError) : null,
		upcomingEvent ? getUpcomingEvent().catch(ignoreError) : null,
	]).then(([recentDocument, upcomingEvent]) => ({ recentDocument, upcomingEvent }))
	cache = { key, time: Date.now(), promise }
	return promise
}
