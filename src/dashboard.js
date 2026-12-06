/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { createApp } from 'vue'

import './dashboard.scss'

/**
 * Register the Assistant dashboard widget
 */
function register() {
	OCA.Dashboard.register('assistant', async (el) => {
		const { default: AssistantDashboardWidget } = await import('./views/AssistantDashboardWidget.vue')
		const app = createApp(AssistantDashboardWidget)
		app.mixin({ methods: { t, n } })
		app.mount(el)
	})
}

// the dashboard registers OCA.Dashboard in its own script
if (document.readyState === 'loading') {
	document.addEventListener('DOMContentLoaded', register)
} else {
	register()
}
