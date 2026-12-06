/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import moment from '@nextcloud/moment'

/**
 * Describe the state of a chat answer that is being generated, in words for the user
 *
 * @param {object} generation the generation state of the chat
 * @param {boolean} generation.llmRunning whether the task is running
 * @param {number|null} generation.taskPosition the position of the task in the queue (1 = next)
 * @param {object|null} generation.taskTiming the timestamps of the task, null as long as its status is unknown
 * @param {number|null} generation.taskTiming.scheduledAt when the task was scheduled (Unix timestamp)
 * @param {number|null} generation.taskTiming.completionExpectedAt when the task is expected to be completed (Unix timestamp)
 * @param {number} now the current Unix timestamp
 * @return {{ title: string, detail: string|null }} a short status and an optional time estimate
 */
export function getWaitingStatus(generation, now = Date.now() / 1000) {
	// the strings are rendered as text, not as HTML: the moment.js phrases need no escaping
	const timing = generation?.taskTiming ?? null
	const completionExpectedAt = timing?.completionExpectedAt ?? null

	if (generation?.llmRunning) {
		const remaining = completionExpectedAt !== null ? completionExpectedAt - now : null
		return {
			title: t('assistant', 'Writing the answer…'),
			detail: remaining === null || remaining <= 0
				? null
				: remaining < 60
					? t('assistant', 'Expected to be ready in a few seconds')
					: t('assistant', 'Expected to be ready {relativeTime}', { relativeTime: moment.unix(completionExpectedAt).from(moment.unix(now)) }, undefined, { escape: false }),
		}
	}

	// the status of the task is not known yet
	if (timing === null) {
		return {
			title: t('assistant', 'Waiting for the answer…'),
			detail: null,
		}
	}

	const position = generation.taskPosition
	const ahead = Number.isFinite(position) ? position - 1 : null
	const title = ahead === null
		? t('assistant', 'Waiting for a free slot…')
		: ahead > 0
			? n('assistant', 'Waiting for a free slot – %n request ahead of you', 'Waiting for a free slot – %n requests ahead of you', ahead)
			: t('assistant', 'Waiting for a free slot – you are next')

	// the expected runtime of the provider, it starts counting when the task starts
	const expectedRuntime = completionExpectedAt !== null && timing.scheduledAt !== null
		? completionExpectedAt - timing.scheduledAt
		: null
	return {
		title,
		detail: expectedRuntime === null || expectedRuntime <= 0
			? null
			: expectedRuntime < 60
				? t('assistant', 'Once started, the answer usually takes a few seconds')
				: t('assistant', 'Once started, the answer usually takes {duration}', { duration: moment.duration(expectedRuntime, 'seconds').humanize() }, undefined, { escape: false }),
	}
}
