/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import {
	handleNotification, addAssistantMenuEntry,
	openAssistantForm,
	openAssistantTask,
} from './assistant.js'
import { subscribe } from '@nextcloud/event-bus'
import { loadState } from '@nextcloud/initial-state'
import { initContextBus, setAppContext } from './sidePanel/context.js'
import { isAssistantPage } from './sidePanel/state.js'
import { restoreSidePanel } from './sidePanel/controller.js'

/**
 * - Expose OCA.Assistant.openAssistantForm to let apps use the assistant
 * - Expose OCA.Assistant.setContext and listen to assistant:context:changed for the side panel
 * - Add a header right menu entry, it opens the side panel or the assistant modal
 * - Listen to notification event
 */
function init() {
	if (!OCA.Assistant) {
		/**
		 * @namespace
		 */
		OCA.Assistant = {
			openAssistantForm,
			openAssistantTask,
			// tell the Assistant side panel what the user is looking at, see docs/developer/web-integration.md
			setContext: setAppContext,
		}
		// to keep backward compatibility (with apps that already integrate the assistant, like Text)
		OCA.TPAssistant = OCA.Assistant

		subscribe('notifications:action:execute', handleNotification)
		initContextBus()
		if (loadState('assistant', 'assistant-enabled')) {
			// the Assistant page shows the full Assistant: its header button keeps opening the modal
			const sidePanel = loadState('assistant', 'side_panel_enabled', false) && !isAssistantPage()
			addAssistantMenuEntry({ sidePanel })
			OCA.Assistant.last_target_language = loadState('assistant', 'last-target-language')
			if (sidePanel) {
				restoreSidePanel()
			}
		}
	}
}

init()
