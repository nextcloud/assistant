/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { getCanonicalLocale, translatePlural as n } from '@nextcloud/l10n'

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
