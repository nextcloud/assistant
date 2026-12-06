/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// the toast styles are otherwise only bundled with the assistant modal,
// this module is loaded on demand so the Files page does not load them upfront
import '@nextcloud/dialogs/style.css'

export { showError, showSuccess } from '@nextcloud/dialogs'
