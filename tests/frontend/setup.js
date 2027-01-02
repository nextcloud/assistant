/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// what the imported libraries expect from the browser
globalThis.window = globalThis
globalThis.document = {
	documentElement: { lang: 'en', dataset: { locale: 'en_US' } },
	head: { dataset: {} },
	addEventListener() {},
	createElement: () => ({}),
	getElementsByTagName: () => [],
	querySelector: () => null,
}
globalThis.addEventListener = () => {}
globalThis.location = new URL('http://localhost/')
globalThis._oc_webroot = ''
globalThis.t = (app, text, vars = {}) => text.replace(/{(\w+)}/g, (match, name) => vars[name] ?? match)
