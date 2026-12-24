/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Paths (without webroot and index.php) that the reference provider of an app resolves.
// Keep this strict: for a link that no provider knows, the server requests the page itself
// to get its OpenGraph data. This is slow and counts towards the rate limit for link previews.
const ITEM_PATH_PATTERNS = [
	// user profiles
	/^\/u\/\w+$/,
	// Talk conversations and messages
	/^\/call\/\w+(?:[?#].*)?$/,
	// Deck boards, cards and comments
	/^\/apps\/deck(?:\/#!?)?\/board\/\d+(?:\/card\/\d+)?$/,
	/^\/apps\/deck\/card\/\d+$/,
	/^\/apps\/deck\/#\/board\/\d+\/card\/\d+\/comments\/\d+$/,
	// Collectives pages
	/^\/apps\/collectives\/[^/?#]+/,
]

/**
 * Get the file ID from the path of a link to a file
 *
 * @param {string} path The path, without webroot and index.php
 * @return {string|null}
 */
function getFileId(path) {
	const shortLink = /^\/f\/(\d+)(?:[/?#]|$)/.exec(path)
	if (shortLink) {
		return shortLink[1]
	}
	// /apps/files/?fileid=12, /apps/files/files/12?dir=/&openfile=true
	const filesLink = /^\/apps\/files(?:\/[^/?#]+(?:\/(\d+))?)?\/?(?:\?([^#]*))?(?:#.*)?$/.exec(path)
	if (!filesLink) {
		return null
	}
	const query = new URLSearchParams(filesLink[2] ?? '')
	// openfile is either a file ID or a boolean
	return [query.get('openfile'), filesLink[1], query.get('fileid')]
		.find((id) => /^\d+$/.test(id ?? '')) ?? null
}

/**
 * Get the link to resolve for a link to an item in this Nextcloud
 *
 * The result always contains index.php, so that links with and without it are not seen as different items.
 * All links to the same file give the same result.
 *
 * @param {string} link The link
 * @param {string} baseUrl The base URL of this Nextcloud, without trailing slash
 * @return {string|null} null if this is not a link to an item that an app can resolve
 */
export function getItemLink(link, baseUrl) {
	if (!link.startsWith(baseUrl + '/')) {
		return null
	}
	const path = link.substring(baseUrl.length).replace(/^\/index\.php(?=\/)/, '')
	const fileId = getFileId(path)
	if (fileId !== null) {
		return `${baseUrl}/index.php/f/${fileId}`
	}
	return ITEM_PATH_PATTERNS.some((pattern) => pattern.test(path)) ? `${baseUrl}/index.php${path}` : null
}
