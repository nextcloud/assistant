/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// the parser that NcRichText uses to render the messages
import { fromMarkdown } from 'mdast-util-from-markdown'

const WEB_LINK_PATTERN = /^https?:\/\//i
// | ends a URL because it separates table cells
const PLAIN_URL_PATTERN = /\bhttps?:\/\/[^\s<>|]+/gi

/**
 * Remove the characters at the end of a plain URL that belong to the sentence around it
 *
 * @param {string} url The URL
 * @return {string}
 */
function trimPlainUrl(url) {
	let trimmed = url.replace(/[?!.,:;*_~'"]+$/, '')
	// keep a closing parenthesis that belongs to the URL: https://example.org/a_(b)
	while (trimmed.endsWith(')') && trimmed.split(')').length > trimmed.split('(').length) {
		trimmed = trimmed.slice(0, -1).replace(/[?!.,:;*_~'"]+$/, '')
	}
	return trimmed
}

/**
 * Get the web links in a Markdown text, in the order they appear in, without duplicates
 *
 * Like in the rendered message, URLs in code are not links.
 *
 * @param {string} text The Markdown text
 * @return {string[]}
 */
export function getLinks(text) {
	if (!/https?:\/\//i.test(text)) {
		return []
	}
	const links = []
	// targets of reference links: [text][1] with [1]: https://example.org
	const definitions = new Map()

	const collectDefinitions = (node) => {
		if (node.type === 'definition' && !definitions.has(node.identifier)) {
			definitions.set(node.identifier, node.url)
		}
		node.children?.forEach(collectDefinitions)
	}
	const collectLinks = (node) => {
		if (node.type === 'link') {
			links.push(node.url)
		} else if (node.type === 'linkReference') {
			links.push(definitions.get(node.identifier))
		} else if (node.type === 'text') {
			links.push(...(node.value.match(PLAIN_URL_PATTERN) ?? []).map(trimPlainUrl))
		} else {
			node.children?.forEach(collectLinks)
		}
	}

	const tree = fromMarkdown(text)
	collectDefinitions(tree)
	collectLinks(tree)
	return [...new Set(links.filter((link) => WEB_LINK_PATTERN.test(link ?? '')))]
}
