/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// How the chat uses the context of the page the side panel is open on

import ArticleSymbol from '@material-symbols/svg-700/outlined/article.svg?raw'
import DescriptionSymbol from '@material-symbols/svg-700/outlined/description.svg?raw'
import EventSymbol from '@material-symbols/svg-700/outlined/event.svg?raw'
import FolderSymbol from '@material-symbols/svg-700/outlined/folder.svg?raw'
import FormatQuoteSymbol from '@material-symbols/svg-700/outlined/format_quote.svg?raw'
import ForumSymbol from '@material-symbols/svg-700/outlined/forum.svg?raw'
import MailSymbol from '@material-symbols/svg-700/outlined/mail.svg?raw'
import StickyNoteSymbol from '@material-symbols/svg-700/outlined/sticky_note_2.svg?raw'
import ViewKanbanSymbol from '@material-symbols/svg-700/outlined/view_kanban.svg?raw'

import { CONTEXT_TYPES } from '../../sidePanel/context.js'

// how a context gets into the message
export const CONTEXT_USAGE = {
	// the file is attached to the message, like a file selected from Nextcloud
	ATTACH: 'attach',
	// a visible line describing the item is added to the message, the agent uses its tools with it
	NOTE: 'note',
	// the selected text is quoted in the message
	QUOTE: 'quote',
}

const TYPE_ICONS = {
	[CONTEXT_TYPES.FILE]: DescriptionSymbol,
	[CONTEXT_TYPES.FOLDER]: FolderSymbol,
	[CONTEXT_TYPES.TALK_ROOM]: ForumSymbol,
	[CONTEXT_TYPES.DECK_BOARD]: ViewKanbanSymbol,
	[CONTEXT_TYPES.DECK_CARD]: StickyNoteSymbol,
	[CONTEXT_TYPES.MAIL_THREAD]: MailSymbol,
	[CONTEXT_TYPES.CALENDAR_EVENT]: EventSymbol,
	[CONTEXT_TYPES.TEXT_SELECTION]: FormatQuoteSymbol,
}

/**
 * @param {object} context The page context
 * @return {string} The SVG of the context type, or of the app given icon if it is an SVG
 */
export function getContextIconSvg(context) {
	if (context.icon?.trim().startsWith('<svg')) {
		return context.icon
	}
	return TYPE_ICONS[context.type] ?? ArticleSymbol
}

/**
 * @param {object} context The page context
 * @return {string} A human name of the item type, used in the visible context note
 */
export function getContextTypeLabel(context) {
	switch (context.type) {
		case CONTEXT_TYPES.FILE:
			return t('assistant', 'File')
		case CONTEXT_TYPES.FOLDER:
			return t('assistant', 'Folder')
		case CONTEXT_TYPES.TALK_ROOM:
			return t('assistant', 'Talk conversation')
		case CONTEXT_TYPES.DECK_BOARD:
			return t('assistant', 'Deck board')
		case CONTEXT_TYPES.DECK_CARD:
			return t('assistant', 'Deck card')
		case CONTEXT_TYPES.MAIL_THREAD:
			return t('assistant', 'Email thread')
		case CONTEXT_TYPES.CALENDAR_EVENT:
			return t('assistant', 'Calendar event')
		case CONTEXT_TYPES.TEXT_SELECTION:
			return t('assistant', 'Selected text')
		default:
			return context.appId ? `${context.appId} ${context.type}` : context.type
	}
}

/**
 * How the chat can use a context with the configured AI
 *
 * @param {object} context The page context
 * @param {object} capabilities What the configured AI can do
 * @param {boolean} capabilities.agency The Context Agent is available
 * @param {boolean} capabilities.multimodal Files can be attached to chat messages
 * @return {string|null} One of CONTEXT_USAGE, null if the context can't be used
 */
export function getContextUsage(context, { agency, multimodal }) {
	if (context.type === CONTEXT_TYPES.TEXT_SELECTION) {
		return CONTEXT_USAGE.QUOTE
	}
	if (context.type === CONTEXT_TYPES.FILE && context.fileId && multimodal) {
		return CONTEXT_USAGE.ATTACH
	}
	if (agency) {
		return CONTEXT_USAGE.NOTE
	}
	return null
}

/**
 * Why a context can't be used
 *
 * @param {object} context The page context
 * @return {string}
 */
export function getUnusableReason(context) {
	if (context.type === CONTEXT_TYPES.FILE) {
		return t('assistant', 'The configured AI can\'t read files')
	}
	return t('assistant', 'The configured AI can\'t look into this')
}

/**
 * The visible line added to a message so the agent knows which item the user means
 *
 * @param {object} context The page context
 * @return {string}
 */
export function getContextNote(context) {
	const location = context.type === CONTEXT_TYPES.FILE || context.type === CONTEXT_TYPES.FOLDER
		? (context.path || context.url)
		: context.url
	const item = `${getContextTypeLabel(context)} "${context.title}"`
	return location
		? t('assistant', 'Context: {item} ({location})', { item, location }, undefined, { escape: false })
		: t('assistant', 'Context: {item}', { item }, undefined, { escape: false })
}

/**
 * The quoted selection added to a message
 *
 * @param {object} context A text-selection context
 * @return {string}
 */
export function getContextQuote(context) {
	const quote = context.text.split('\n').map(line => '> ' + line).join('\n')
	return t('assistant', 'Selected text from "{title}":', { title: context.title }, undefined, { escape: false }) + '\n' + quote
}

/**
 * The quick actions offered for a context in an empty conversation
 *
 * @param {object} context The page context
 * @return {Array<{label: string, prompt: string, ask?: boolean}>} ask: only focus the composer
 */
export function getContextQuickActions(context) {
	const actions = []
	switch (context.type) {
		case CONTEXT_TYPES.FILE:
			if (context.mime?.startsWith('image/')) {
				actions.push(
					{ label: t('assistant', 'Describe this image'), prompt: t('assistant', 'Describe this image.') },
					{ label: t('assistant', 'Ask about this image'), prompt: '', ask: true },
				)
				break
			}
			actions.push(
				{ label: t('assistant', 'Summarize this file'), prompt: t('assistant', 'Summarize this file.') },
				{ label: t('assistant', 'Ask about this file'), prompt: '', ask: true },
				{ label: t('assistant', 'List the action items'), prompt: t('assistant', 'List the action items in this file.') },
			)
			break
		case CONTEXT_TYPES.FOLDER:
			actions.push({ label: t('assistant', 'What is in this folder?'), prompt: t('assistant', 'What is in this folder?') })
			break
		case CONTEXT_TYPES.TALK_ROOM:
			actions.push({ label: t('assistant', 'Summarize the recent messages'), prompt: t('assistant', 'Summarize the recent messages of this conversation.') })
			break
		case CONTEXT_TYPES.DECK_BOARD:
			actions.push({ label: t('assistant', 'Summarize the status of this board'), prompt: t('assistant', 'Summarize the status of this board.') })
			break
		case CONTEXT_TYPES.DECK_CARD:
			actions.push({ label: t('assistant', 'Summarize this card'), prompt: t('assistant', 'Summarize this card.') })
			break
		case CONTEXT_TYPES.MAIL_THREAD:
			actions.push({ label: t('assistant', 'Summarize this email thread'), prompt: t('assistant', 'Summarize this email thread.') })
			break
		case CONTEXT_TYPES.CALENDAR_EVENT:
			actions.push({ label: t('assistant', 'Help me prepare for this event'), prompt: t('assistant', 'Help me prepare for this event.') })
			break
		case CONTEXT_TYPES.TEXT_SELECTION:
			actions.push({ label: t('assistant', 'Summarize the selected text'), prompt: t('assistant', 'Summarize the selected text.') })
			break
	}
	return actions.concat(context.suggestions ?? [])
}
