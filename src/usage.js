/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import axios from '@nextcloud/axios'
import { getCanonicalLocale, translatePlural as n, translate as t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'

export class QuotaExceededError extends Error {}

/**
 * "N of M requests this month" for a usage returned by the usage API
 *
 * @param {object} usage The usage
 * @return {string}
 */
export function formatUsedRequests(usage) {
	const params = { used: usage.used }
	if (usage.period === 'day') {
		return n('assistant', '{used} of %n request today', '{used} of %n requests today', usage.limit, params)
	}
	if (usage.period === 'week') {
		return n('assistant', '{used} of %n request this week', '{used} of %n requests this week', usage.limit, params)
	}
	return n('assistant', '{used} of %n request this month', '{used} of %n requests this month', usage.limit, params)
}

/**
 * The date on which a new period starts
 *
 * @param {object} usage The usage
 * @return {string}
 */
export function formatResetDate(usage) {
	return new Date(usage.resetsAt * 1000).toLocaleDateString(getCanonicalLocale(), { dateStyle: 'long' })
}

/**
 * Refuse to start an AI request when the user has reached the limit set by the administrator
 *
 * Tasks scheduled through the task processing API of Nextcloud do not pass the assistant's
 * backend, so the assistant checks the limit before scheduling them. If the usage cannot be
 * loaded, the request is not held back.
 *
 * @throws {QuotaExceededError}
 */
export async function checkUsageLimit() {
	let usage
	try {
		const response = await axios.get(generateOcsUrl('/apps/assistant/api/v1/usage'))
		usage = response.data.ocs.data.usage
	} catch (error) {
		console.error('[assistant] Could not load the AI usage', error)
		return
	}
	if (usage !== null && usage.used >= usage.limit) {
		throw new QuotaExceededError(t('assistant', 'You\'ve reached this period\'s AI limit. It resets on {date}.', { date: formatResetDate(usage) }))
	}
}

/**
 * The message to show for an error caused by the AI request limit, null for any other error
 *
 * @param {Error} error The error of a scheduling request
 * @return {string|null}
 */
export function getQuotaErrorMessage(error) {
	if (error instanceof QuotaExceededError) {
		return error.message
	}
	const data = error?.response?.data?.ocs?.data
	return data?.code === 'quota_exceeded' ? data.error : null
}
