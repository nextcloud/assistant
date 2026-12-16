/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { getCurrentUser } from '@nextcloud/auth'
import { generateOcsUrl, generateRemoteUrl } from '@nextcloud/router'
import axios from '@nextcloud/axios'
import { diffLines } from 'diff'

// context lines kept around a change in the rendered diff
const CONTEXT_LINES = 3

// above this combined size, computing a line diff costs more than it is worth:
// the raw replacement content is shown instead
const MAX_DIFF_SIZE = 400 * 1000

// the diff runs on the browser's main thread: past this budget the comparison
// is aborted and the raw replacement content is shown instead
const DIFF_TIMEOUT_MS = 750

const encodeDavPath = (path) => String(path).split('/').map(encodeURIComponent).join('/')

// tool paths and Collectives' collectivePath are not guaranteed to start with /
const userFileUrl = (path) => generateRemoteUrl('dav') + '/files/' + getCurrentUser().uid + '/' + encodeDavPath(path).replace(/^\/+/, '')

async function readUserFile(path) {
	try {
		const { data } = await axios.get(userFileUrl(path), { responseType: 'text' })
		return data
	} catch (error) {
		// the target does not exist yet: everything in the content is added
		if (error.response?.status === 404) {
			return ''
		}
		throw error
	}
}

async function readCollectivePage(collectiveId, pageId) {
	const url = generateOcsUrl('apps/collectives/api/v1.0/collectives/{collectiveId}/pages/{pageId}', {
		collectiveId,
		pageId,
	})
	const { data } = await axios.get(url)
	const page = data.ocs.data.page ?? data.ocs.data
	return readUserFile([page.collectivePath, page.filePath, page.fileName].filter(Boolean).join('/'))
}

/**
 * Whether the action replaces the whole content of a file or of a Collectives
 * page, which is what the confirmation shows a diff of. Returns how to fetch
 * the content it would replace, and the content it carries, or null when the
 * action is not a whole-content replacement.
 *
 * @param {object} action a pending agency action
 * @return {null | { fetchOldContent: () => Promise<string>, newContent: string }}
 */
export function getContentReplacement(action) {
	const args = action?.args ?? {}
	if (typeof args.content !== 'string') {
		return null
	}
	if (action.tool_name === 'upload_file' && typeof args.path === 'string') {
		return {
			fetchOldContent: () => readUserFile(args.path),
			newContent: args.content,
		}
	}
	if (action.tool_name === 'update_page_content' && Number.isInteger(args.collective_id) && Number.isInteger(args.page_id)) {
		return {
			fetchOldContent: () => readCollectivePage(args.collective_id, args.page_id),
			newContent: args.content,
		}
	}
	return null
}

/**
 * The line diff of a replaced content, with long runs of unchanged lines
 * collapsed to a marker row.
 *
 * @param {string} oldContent the content being replaced
 * @param {string} newContent the content the action carries
 * @return {null | { rows: Array<{ type: string, text?: string, count?: number }>, added: number, removed: number }}
 *   null when the content is too large to diff meaningfully
 */
export function buildContentDiff(oldContent, newContent) {
	if (oldContent.length + newContent.length > MAX_DIFF_SIZE) {
		return null
	}
	const parts = diffLines(oldContent, newContent, { timeout: DIFF_TIMEOUT_MS })
	if (parts === undefined) {
		return null
	}
	const rows = []
	let added = 0
	let removed = 0
	for (const part of parts) {
		const type = part.added ? 'added' : part.removed ? 'removed' : 'context'
		if (part.added) {
			added += part.count
		} else if (part.removed) {
			removed += part.count
		}
		const lines = part.value.split('\n')
		// a value ending in a newline splits into a phantom empty last line
		if (lines[lines.length - 1] === '') {
			lines.pop()
		}
		for (const text of lines) {
			rows.push({ type, text })
		}
	}
	return { rows: collapseContext(rows), added, removed }
}

function collapseContext(rows) {
	const out = []
	let i = 0
	while (i < rows.length) {
		if (rows[i].type !== 'context') {
			out.push(rows[i])
			i++
			continue
		}
		let j = i
		while (j < rows.length && rows[j].type === 'context') {
			j++
		}
		const run = j - i
		if (i === 0 && j === rows.length) {
			// the whole content is unchanged
			out.push(...rows.slice(i, j))
		} else if (i === 0) {
			if (run <= CONTEXT_LINES) {
				out.push(...rows.slice(i, j))
			} else {
				out.push({ type: 'collapsed', count: run - CONTEXT_LINES }, ...rows.slice(j - CONTEXT_LINES, j))
			}
		} else if (j === rows.length) {
			if (run <= CONTEXT_LINES) {
				out.push(...rows.slice(i, j))
			} else {
				out.push(...rows.slice(i, i + CONTEXT_LINES), { type: 'collapsed', count: run - CONTEXT_LINES })
			}
		} else if (run <= 2 * CONTEXT_LINES) {
			out.push(...rows.slice(i, j))
		} else {
			out.push(
				...rows.slice(i, i + CONTEXT_LINES),
				{ type: 'collapsed', count: run - 2 * CONTEXT_LINES },
				...rows.slice(j - CONTEXT_LINES, j),
			)
		}
		i = j
	}
	return out
}
