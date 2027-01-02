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
// the raw replacement content is shown instead. A file bigger than this on its
// own can never produce a diff, so it is not even downloaded
const MAX_DIFF_SIZE = 400 * 1000

// above this row count the rendered rows would freeze the page: each row is
// its own element, so the raw replacement content is shown instead
const MAX_DIFF_ROWS = 2000

// the diff runs on the browser's main thread: past this budget the comparison
// is aborted and the raw replacement content is shown instead
const DIFF_TIMEOUT_MS = 750

// the note context_agent's update_page_content strips then re-appends on
// save: the diff must compare against the stamped body, or the note shows as
// removed while the saved page keeps it
const PAGE_EDIT_NOTE = '> ℹ️ **This page was edited with the help of Nextcloud AI Assistant.**'

// context_agent's _DISCLAIMER_RE: the note on a line of its own, tolerant of
// a dropped emoji or variation selector and of backslash-escaped emphasis.
// Newline runs are not part of the match: capturing them in the regex makes
// stripping quadratic on long newline runs, they are scanned linearly below
const PAGE_EDIT_NOTE_RE = /^[ \t]*>[ \t]*(?:ℹ️?[ \t]*)?\\?\*\\?\*This page was edited with the help of Nextcloud AI Assistant\.?\\?\*\\?\*[ \t]*\r?$/gm

// context_agent's _close_gap: one blank line when the note sat between two
// blocks, nothing when it sat at the very start or end
const stripPageEditNote = (markdown) => {
	let result = ''
	let last = 0
	PAGE_EDIT_NOTE_RE.lastIndex = 0
	let match = PAGE_EDIT_NOTE_RE.exec(markdown)
	while (match !== null) {
		// the newline run right before and after the note forms the gap it
		// leaves, bounded so consecutive notes never consume the same newline
		let before = 0
		while (markdown[match.index - before - 1] === '\n') {
			before++
		}
		before = Math.min(before, match.index - last)
		let after = 0
		while (markdown[match.index + match[0].length + after] === '\n') {
			after++
		}
		result += markdown.slice(last, match.index - before) + (before > 0 && after > 0 ? '\n\n' : '')
		last = match.index + match[0].length + after
		match = PAGE_EDIT_NOTE_RE.exec(markdown)
	}
	return result + markdown.slice(last)
}

// mirrors the tool's stamped = body + note (body rstripped, note-only when empty)
const stampPageEditNote = (content) => {
	const body = stripPageEditNote(content).trimEnd()
	return body ? `${body}\n\n${PAGE_EDIT_NOTE}\n` : `${PAGE_EDIT_NOTE}\n`
}

// per-segment encoding leaves dot segments in place, where URL
// normalization would resolve them outside the user's Files subtree:
// resolve them first, clamped at that subtree's root
const encodeDavPath = (path) => {
	const segments = []
	for (const segment of String(path).split('/')) {
		if (segment === '..') {
			segments.pop()
		} else if (segment !== '' && segment !== '.') {
			segments.push(encodeURIComponent(segment))
		}
	}
	return segments.join('/')
}

// tool paths and Collectives' collectivePath are not guaranteed to start with /
const userFileUrl = (path) => generateRemoteUrl('dav') + '/files/' + getCurrentUser().uid + '/' + encodeDavPath(path).replace(/^\/+/, '')

// the size of a file without downloading it, null when it does not exist
async function readUserFileSize(path, signal) {
	const { data } = await axios({
		method: 'PROPFIND',
		url: userFileUrl(path),
		data: '<?xml version="1.0"?>\n<d:propfind xmlns:d="DAV:"><d:prop><d:getcontentlength/></d:prop></d:propfind>',
		headers: { Depth: '0', 'Content-Type': 'application/xml' },
		responseType: 'text',
		signal,
	})
	const document_ = new DOMParser().parseFromString(data, 'text/xml')
	const lengthNode = document_.getElementsByTagNameNS('DAV:', 'getcontentlength')[0]
		?? document_.getElementsByTagName('getcontentlength')[0]
	return lengthNode ? Number(lengthNode.textContent) : null
}

// the content of a user file, null when it is too big to ever diff: anything
// above MAX_DIFF_SIZE on its own already blows the combined budget, so the
// download is skipped — a 500 MB overwrite would otherwise load in the browser
async function readUserFile(path, signal) {
	try {
		const size = await readUserFileSize(path, signal)
		if (size !== null && size > MAX_DIFF_SIZE) {
			return null
		}
	} catch (error) {
		// the target does not exist yet: everything in the content is added
		if (error.response?.status === 404) {
			return ''
		}
		throw error
	}
	try {
		const { data } = await axios.get(userFileUrl(path), { responseType: 'text', signal })
		return data
	} catch (error) {
		if (error.response?.status === 404) {
			return ''
		}
		throw error
	}
}

async function readCollectivePage(collectiveId, pageId, signal) {
	const url = generateOcsUrl('apps/collectives/api/v1.0/collectives/{collectiveId}/pages/{pageId}', {
		collectiveId,
		pageId,
	})
	const { data } = await axios.get(url, { signal })
	const page = data.ocs.data.page ?? data.ocs.data
	return readUserFile([page.collectivePath, page.filePath, page.fileName].filter(Boolean).join('/'), signal)
}

/**
 * Whether the action replaces the whole content of a file or of a Collectives
 * page, which is what the confirmation shows a diff of. Returns how to fetch
 * the content it would replace, and the content it carries, or null when the
 * action is not a whole-content replacement.
 *
 * @param {object} action a pending agency action
 * @return {null | { fetchOldContent: (signal?: AbortSignal) => Promise<string>, newContent: string }}
 */
export function getContentReplacement(action) {
	const args = action?.args ?? {}
	if (typeof args.content !== 'string') {
		return null
	}
	if (action.tool_name === 'upload_file' && typeof args.path === 'string') {
		return {
			fetchOldContent: (signal) => readUserFile(args.path, signal),
			newContent: args.content,
		}
	}
	if (action.tool_name === 'update_page_content' && Number.isInteger(args.collective_id) && Number.isInteger(args.page_id)) {
		return {
			fetchOldContent: (signal) => readCollectivePage(args.collective_id, args.page_id, signal),
			// the saved body is the tool's stamped content, not raw args.content
			newContent: stampPageEditNote(args.content),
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
 *   null when the content is too large or too long to diff meaningfully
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
	if (added === 0 && removed === 0) {
		// identical contents: no row is worth rendering, the card says so instead
		return { rows: [], added, removed }
	}
	const collapsed = collapseContext(rows)
	if (collapsed.length > MAX_DIFF_ROWS) {
		return null
	}
	return { rows: collapsed, added, removed }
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
