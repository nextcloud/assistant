/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'

const PERSONAL_URL = '/apps/assistant/api/v1/prompts'
const ORGANIZATION_URL = '/apps/assistant/api/v1/organization-prompts'

/**
 * Get the prompts of the current user and of the organization
 *
 * @return {Promise<{personal: object[], organization: object[], maxPrompts: number, maxTitleLength: number, maxTextLength: number}>}
 */
export async function fetchPrompts() {
	const response = await axios.get(generateOcsUrl(PERSONAL_URL))
	return response.data.ocs.data
}

/**
 * Add, change or remove a prompt
 *
 * @param {string} method post, put or delete
 * @param {boolean} organization Whether it is a prompt of the organization (administrators only)
 * @param {string|null} id ID of the prompt, null to add one
 * @param {object|undefined} body The title and the text of the prompt
 * @return {Promise<object|null>} The saved prompt, null after removing one
 */
export async function savePrompt(method, organization, id, body = undefined) {
	const base = organization ? ORGANIZATION_URL : PERSONAL_URL
	const url = generateOcsUrl(id === null ? base : `${base}/${encodeURIComponent(id)}`)
	const response = await axios({ method, url, data: body })
	return response.data.ocs.data.prompt ?? null
}

/**
 * The error message of a failed request to the prompts API
 *
 * @param {Error} error The error of the request
 * @param {string} fallback The message to use if the server did not send one
 * @return {string}
 */
export function getErrorMessage(error, fallback) {
	return error.response?.data?.ocs?.data?.error ?? fallback
}
