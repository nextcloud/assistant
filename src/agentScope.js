/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import axios from '@nextcloud/axios'
import { getCurrentUser } from '@nextcloud/auth'
import { generateOcsUrl, generateRemoteUrl, generateUrl } from '@nextcloud/router'

/**
 * Translated plural names of the container items, by item type
 *
 * @param {string} itemType the item type of an app
 * @return {string}
 */
export function getItemTypeLabel(itemType) {
	const labels = {
		folder: t('assistant', 'Folders'),
		board: t('assistant', 'Boards'),
		conversation: t('assistant', 'Conversations'),
		calendar: t('assistant', 'Calendars'),
		account: t('assistant', 'Accounts'),
		table: t('assistant', 'Tables'),
		form: t('assistant', 'Forms'),
		collective: t('assistant', 'Collectives'),
	}
	return labels[itemType] ?? itemType
}

async function getOcsData(path) {
	const response = await axios.get(generateOcsUrl(path))
	return response.data.ocs.data
}

async function getCalendars() {
	const url = generateRemoteUrl('dav/calendars/' + encodeURIComponent(getCurrentUser().uid)) + '/'
	const response = await axios({
		method: 'PROPFIND',
		url,
		headers: { Depth: '1', 'Content-Type': 'application/xml' },
		data: '<?xml version="1.0"?><d:propfind xmlns:d="DAV:"><d:prop><d:displayname/><d:resourcetype/></d:prop></d:propfind>',
	})
	const xml = new DOMParser().parseFromString(response.data, 'application/xml')
	const items = []
	for (const node of xml.getElementsByTagNameNS('DAV:', 'response')) {
		// only calendars, not the inbox, outbox or trash bin collections
		if (node.getElementsByTagNameNS('urn:ietf:params:xml:ns:caldav', 'calendar').length === 0) {
			continue
		}
		const href = node.getElementsByTagNameNS('DAV:', 'href')[0]?.textContent ?? ''
		const uri = decodeURIComponent(href.replace(/\/$/, '').split('/').pop())
		const name = node.getElementsByTagNameNS('DAV:', 'displayname')[0]?.textContent || uri
		items.push({ itemId: 'calendar:' + uri, name })
	}
	return items
}

/**
 * List the container items of each app that has some, as {itemId, name}.
 * Files are picked with the file picker instead.
 */
const fetchers = {
	// archived boards are still the user's, only deleted ones are gone
	deck: async () => (await getOcsData('/apps/deck/api/v1.0/boards'))
		.filter(board => !board.deletedAt)
		.map(board => ({
			itemId: 'board:' + board.id,
			name: board.archived ? t('assistant', '{board} (archived)', { board: board.title }) : board.title,
		})),
	spreed: async () => (await getOcsData('/apps/spreed/api/v4/room'))
		.map(room => ({ itemId: 'conversation:' + room.token, name: room.displayName })),
	calendar: getCalendars,
	mail: async () => (await axios.get(generateUrl('/apps/mail/api/accounts'))).data
		.map(account => ({ itemId: 'account:' + (account.accountId ?? account.id), name: account.emailAddress })),
	tables: async () => (await getOcsData('/apps/tables/api/2/tables'))
		.map(table => ({ itemId: 'table:' + table.id, name: [table.emoji, table.title].filter(Boolean).join(' ') })),
	// Forms lists the user's own forms and the ones shared with them separately
	forms: async () => (await Promise.all(['owned', 'shared'].map(type => getOcsData('/apps/forms/api/v3/forms?type=' + type))))
		.flat()
		.map(form => ({ itemId: 'form:' + form.id, name: form.title || t('assistant', 'Form without title') })),
	collectives: async () => (await getOcsData('/apps/collectives/api/v1.0/collectives')).collectives
		.map(collective => ({ itemId: 'collective:' + collective.id, name: [collective.emoji, collective.name].filter(Boolean).join(' ') })),
}

/**
 * What limiting the assistant to a scope means, for the places where the user chooses it
 *
 * @return {string}
 */
export function getLimitedAccessHint() {
	return t('assistant', 'The assistant asks you before it opens anything else. It can still see names, such as those of files, boards and conversations, and search your contacts. Scheduled tasks may pause until you allow access.')
}

/** The item id that lets the assistant create items in an app, without opening those it already has */
export const NEW_ITEM = 'new'

/**
 * The name of the entry that lets the assistant create items in the app
 *
 * @param {string} app the app id
 * @return {string|undefined} undefined if the assistant does not create items in the app
 */
export function getNewItemLabel(app) {
	return {
		deck: t('assistant', 'New boards the assistant creates'),
		spreed: t('assistant', 'New conversations the assistant creates'),
		tables: t('assistant', 'New tables the assistant creates'),
		forms: t('assistant', 'New forms the assistant creates'),
		collectives: t('assistant', 'New collectives the assistant creates'),
	}[app]
}

/**
 * Whether the items of the app can be listed; an app that cannot lists none
 *
 * @param {string} app the app id
 * @return {boolean}
 */
export function canFetchScopeItems(app) {
	return app in fetchers
}

/**
 * The items of the app that can be in scope, with the entry for creating new ones first
 *
 * @param {string} app the app id
 * @return {Promise<Array<{itemId: string, name: string}>>}
 */
export async function fetchScopeItems(app) {
	const fetcher = fetchers[app]
	const items = fetcher ? await fetcher() : []
	const newItemLabel = getNewItemLabel(app)
	return newItemLabel ? [{ itemId: NEW_ITEM, name: newItemLabel }, ...items] : items
}

const cachedItems = {}

/**
 * Like fetchScopeItems, but asks each app only once per page load; for naming items, not for picking them
 *
 * @param {string} app the app id
 * @return {Promise<Array<{itemId: string, name: string}>>}
 */
export function fetchScopeItemsCached(app) {
	cachedItems[app] ??= fetchScopeItems(app).catch((error) => {
		delete cachedItems[app]
		throw error
	})
	return cachedItems[app]
}
