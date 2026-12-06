/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import axios from '@nextcloud/axios'
import { getClient, getRootPath } from '@nextcloud/files/dav'
import { loadState } from '@nextcloud/initial-state'
import moment from '@nextcloud/moment'
import { generateOcsUrl } from '@nextcloud/router'

const PAGE_SIZE = 100
// see the Talk and the files_sharing APIs
const TALK_TYPE_CHANGELOG = 4
const TALK_PERMISSION_CHAT = 128
const SHARE_TYPE_ROOM = 10

/**
 * Fetch all the messages of a chat session, oldest first, without the system message
 *
 * @param {number} sessionId The session ID
 * @return {Promise<Array>} The messages
 */
export async function fetchAllMessages(sessionId) {
	let messages = []
	let cursor = 0
	while (true) {
		const response = await axios.get(generateOcsUrl('/apps/assistant/chat/messages'), {
			params: { sessionId, cursor, limit: PAGE_SIZE },
		})
		const page = response.data
		// pages are returned oldest first, starting from the newest page
		messages = [...page, ...messages]
		if (page.length < PAGE_SIZE) {
			return messages.filter(m => m.role !== 'system')
		}
		cursor += PAGE_SIZE
	}
}

/**
 * Render a chat conversation as a Markdown document
 *
 * @param {string} title The conversation title
 * @param {number} timestamp The conversation creation time in seconds
 * @param {Array} messages The messages, oldest first
 * @return {string} The Markdown document
 */
export function conversationToMarkdown(title, timestamp, messages) {
	const parts = [
		'# ' + title.replace(/\s+/g, ' ').trim(),
		'*' + t('assistant', 'Conversation with Nextcloud Assistant, {date}', { date: moment(timestamp * 1000).format('LLL') }) + '*',
	]
	for (const message of messages) {
		const content = (message.content ?? '').trim()
		const attachmentCount = message.attachments?.length ?? 0
		if (content === '' && attachmentCount === 0) {
			continue
		}
		parts.push('---')
		parts.push(message.role === 'human'
			? '**' + t('assistant', 'You:') + '**'
			: '**' + t('assistant', 'Assistant:') + '**')
		if (content !== '') {
			parts.push(content)
		}
		if (attachmentCount > 0) {
			parts.push('*' + n('assistant', '%n attachment not included', '%n attachments not included', attachmentCount) + '*')
		}
	}
	return parts.join('\n\n') + '\n'
}

/**
 * Get a file name for a conversation export
 *
 * @param {string} title The conversation title
 * @return {string} The file name with the .md extension
 */
export function exportFileName(title) {
	const name = title
		// characters that are not allowed or confusing in file names, line breaks are white space
		.replace(/[\\/:*?"<>|]+/g, ' ')
		.replace(/\s+/g, ' ')
		.trim()
		.slice(0, 100)
		.trim()
	return (name || t('assistant', 'Conversation')) + '.md'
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

/**
 * Create a folder of the current user if it does not exist yet
 *
 * @param {string} folderPath Folder path relative to the user's files root
 */
export async function ensureFolder(folderPath) {
	const client = getClient()
	if (!await client.exists(getRootPath() + folderPath)) {
		await client.createDirectory(getRootPath() + folderPath, { recursive: true })
	}
}

/**
 * Offer a text document as a download
 *
 * @param {string} fileName The file name
 * @param {string} content The file content
 */
export function downloadTextFile(fileName, content) {
	const url = URL.createObjectURL(new Blob([content], { type: 'text/markdown;charset=utf-8' }))
	const link = document.createElement('a')
	link.href = url
	link.download = fileName
	document.body.appendChild(link)
	link.click()
	link.remove()
	URL.revokeObjectURL(url)
}

/**
 * Get the Talk attachment folder of the current user, null when Talk is not available
 * or does not allow attachments
 *
 * @return {string|null} The folder path relative to the user's files root
 */
export function getTalkAttachmentFolder() {
	const attachments = loadState('core', 'capabilities', {})?.spreed?.config?.attachments
	if (!attachments?.allowed) {
		return null
	}
	return attachments.folder || '/Talk'
}

/**
 * Get the Talk conversations of the current user in which files can be shared
 *
 * @return {Promise<Array<{token: string, displayName: string}>>} The conversations, most recent activity first
 */
export async function fetchTalkConversations() {
	const response = await axios.get(generateOcsUrl('/apps/spreed/api/v4/room'))
	return response.data.ocs.data
		// changelog conversations and read-only conversations do not accept files
		.filter(room => room.type !== TALK_TYPE_CHANGELOG
			&& !room.readOnly
			&& (room.permissions & TALK_PERMISSION_CHAT) !== 0)
		.sort((a, b) => (b.lastActivity ?? 0) - (a.lastActivity ?? 0))
		.map(room => ({ token: room.token, displayName: room.displayName }))
}

/**
 * Share a file of the current user into a Talk conversation, it shows up there as a message
 *
 * @param {string} path File path relative to the user's files root
 * @param {string} token The Talk conversation token
 */
export async function shareFileWithTalkConversation(path, token) {
	await axios.post(generateOcsUrl('/apps/files_sharing/api/v1/shares'), {
		shareType: SHARE_TYPE_ROOM,
		shareWith: token,
		path,
	})
}
