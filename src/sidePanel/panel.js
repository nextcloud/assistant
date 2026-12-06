/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Lazy loaded on the first opening of the side panel

import { createApp } from 'vue'

import AssistantSidePanel from '../components/SidePanel/AssistantSidePanel.vue'

/**
 * Mount the panel component into its container
 *
 * @param {HTMLElement} container The panel element next to #content
 * @param {object} props The component props
 * @return {() => void} Unmounts the panel
 */
export function mountSidePanel(container, props) {
	const mountPoint = document.createElement('div')
	mountPoint.className = 'assistant-side-panel__mount'
	container.replaceChildren(mountPoint)
	const app = createApp(AssistantSidePanel, props)
	app.mixin({ methods: { t, n } })
	app.mount(mountPoint)
	return () => {
		app.unmount()
		mountPoint.remove()
	}
}
