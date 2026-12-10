/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { getCurrentUser } from '@nextcloud/auth'

/**
 * Error codes, the values of the `error_code` field sent by the backend (lib/Service/ErrorCode.php)
 * plus the ones only known by the frontend. The values are stable.
 */
export const ERROR_CODES = {
	NO_PROVIDER: 'no_provider',
	SERVICE_UNAVAILABLE: 'service_unavailable',
	SERVICE_AUTH: 'service_auth',
	TIMEOUT: 'timeout',
	INPUT_TOO_LONG: 'input_too_long',
	RATE_LIMITED: 'rate_limited',
	CONTENT_REFUSED: 'content_refused',
	UNSUPPORTED_FILE: 'unsupported_file',
	INVALID_INPUT: 'invalid_input',
	NOT_FOUND: 'not_found',
	FORBIDDEN: 'forbidden',
	ALREADY_RUNNING: 'already_running',
	CANCELLED: 'cancelled',
	UNKNOWN: 'unknown',
	// frontend only: the server could not be reached
	NETWORK: 'network',
	// frontend only: no worker picked up the task for a long time, not a failure (yet)
	SLOW_PICKUP: 'slow_pickup',
}

const C = ERROR_CODES

/**
 * Texts per code. retry: trying the same request again can help.
 * adminHint: what an admin can check, shown to admins only. Codes with an admin hint
 * tell other users to contact their administrator if the problem persists.
 */
const MESSAGES = {
	[C.NO_PROVIDER]: () => ({
		title: t('assistant', 'This feature is not available'),
		description: t('assistant', 'No AI service is set up for it on this server.'),
		retry: false,
		adminHint: t('assistant', 'Install and enable an AI provider app for this feature.'),
	}),
	[C.SERVICE_AUTH]: () => ({
		title: t('assistant', 'The AI service is not set up correctly'),
		description: t('assistant', 'The AI service did not accept the request of this server.'),
		retry: false,
		adminHint: t('assistant', 'The AI service rejected the credentials. Check the API key or the account of the AI provider.'),
	}),
	[C.SERVICE_UNAVAILABLE]: () => ({
		title: t('assistant', 'The AI service is not available'),
		description: t('assistant', 'The AI service could not be reached or did not answer. This is often temporary.'),
		retry: true,
		adminHint: t('assistant', 'Check that the AI service is running and can be reached from this server.'),
	}),
	[C.TIMEOUT]: () => ({
		title: t('assistant', 'The AI service took too long to answer'),
		description: t('assistant', 'Try again. A shorter request can help.'),
		retry: true,
		adminHint: t('assistant', 'Check the load and the timeout settings of the AI service.'),
	}),
	[C.INPUT_TOO_LONG]: () => ({
		title: t('assistant', 'The request is too long'),
		description: t('assistant', 'The AI model can only handle a limited amount of text at once. Shorten the request and try again.'),
		retry: false,
		adminHint: null,
	}),
	[C.RATE_LIMITED]: () => ({
		title: t('assistant', 'Too many requests right now'),
		description: t('assistant', 'A usage limit was reached. Wait a moment and try again.'),
		retry: true,
		adminHint: t('assistant', 'The AI service or this server limits the number of requests. Check the limits and the quota of the AI provider account.'),
	}),
	[C.CONTENT_REFUSED]: () => ({
		title: t('assistant', 'The AI service refused this request'),
		description: t('assistant', 'The content of the request is not allowed by the rules of the AI service. Rephrase it and try again.'),
		retry: false,
		adminHint: null,
	}),
	[C.UNSUPPORTED_FILE]: () => ({
		title: t('assistant', 'The file can\'t be used'),
		description: t('assistant', 'The file type is not supported or the file could not be read.'),
		retry: false,
		adminHint: null,
	}),
	[C.INVALID_INPUT]: () => ({
		title: t('assistant', 'The request is not valid'),
		description: t('assistant', 'Some of the input could not be used. Check it and try again.'),
		retry: false,
		adminHint: null,
	}),
	[C.NOT_FOUND]: () => ({
		title: t('assistant', 'This item no longer exists'),
		description: t('assistant', 'It may have been deleted, or you don\'t have access to it.'),
		retry: false,
		adminHint: null,
	}),
	[C.FORBIDDEN]: () => ({
		title: t('assistant', 'You don\'t have access'),
		description: t('assistant', 'You are not allowed to do this or to use one of the files of the request.'),
		retry: false,
		adminHint: null,
	}),
	[C.ALREADY_RUNNING]: () => ({
		title: t('assistant', 'An answer is already being written'),
		description: t('assistant', 'Wait for the current answer before sending the next request.'),
		retry: false,
		adminHint: null,
	}),
	[C.CANCELLED]: () => ({
		title: t('assistant', 'The request was cancelled'),
		description: t('assistant', 'Send it again to get an answer.'),
		retry: true,
		adminHint: null,
	}),
	[C.NETWORK]: () => ({
		title: t('assistant', 'The server could not be reached'),
		description: t('assistant', 'Check your internet connection and try again.'),
		retry: true,
		adminHint: null,
	}),
	[C.SLOW_PICKUP]: () => ({
		title: t('assistant', 'This is taking longer than usual'),
		description: t('assistant', 'Your request is waiting to be processed. The answer appears here as soon as it is ready.'),
		retry: false,
		adminHint: t('assistant', 'No AI worker picked up the request for several minutes. Check that background jobs run and that enough task processing workers are running.'),
	}),
	[C.UNKNOWN]: () => ({
		title: t('assistant', 'Something went wrong'),
		description: t('assistant', 'The request failed and the exact cause is not known.'),
		retry: true,
		adminHint: t('assistant', 'The server log may contain more details. Also check the AI settings.'),
	}),
}

// error code of a response without error_code, by HTTP status
const STATUS_CODES = {
	400: C.INVALID_INPUT,
	401: C.FORBIDDEN,
	403: C.FORBIDDEN,
	404: C.NOT_FOUND,
	412: C.NO_PROVIDER,
	413: C.INPUT_TOO_LONG,
	429: C.RATE_LIMITED,
}

/**
 * Turn an error into a plain-language message
 *
 * @param {object|string} error An error code, an axios error, or an object with the fields of an error response
 *                              ({ error_code, error, error_details, userFacingErrorMessage })
 * @param {object} options Extra information
 * @param {number} options.taskId The ID of the failed task, added to the details
 * @return {{ code: string, title: string, description: string, retry: boolean, adminHint: string|null, contactAdmin: boolean, details: string }}
 *         adminHint is only set for admins, contactAdmin tells other users to contact their administrator
 */
export function getFriendlyError(error, { taskId = null } = {}) {
	let code
	let data = {}
	let status
	if (typeof error === 'string') {
		code = error
	} else if (error?.isAxiosError) {
		status = error.response?.status
		// OCS responses wrap the data
		data = error.response?.data?.ocs?.data ?? error.response?.data ?? {}
		// no status: the request did not get a response
		code = data.error_code ?? (status === undefined ? C.NETWORK : (STATUS_CODES[status] ?? C.UNKNOWN))
	} else {
		data = error ?? {}
		code = data.error_code ?? C.UNKNOWN
	}
	const message = (MESSAGES[code] ?? MESSAGES[C.UNKNOWN])()
	const isAdmin = !!getCurrentUser()?.isAdmin

	const details = [t('assistant', 'Error code: {code}', { code })]
	// the status of a response that has an error code is no news
	if (status !== undefined && data.error_code === undefined) {
		details.push(t('assistant', 'HTTP status: {status}', { status }))
	}
	if (taskId !== null) {
		details.push(t('assistant', 'Task ID: {taskId}', { taskId }))
	}
	const technicalMessage = data.error_details ?? (typeof data.error === 'string' ? data.error : data.message)
	if (typeof technicalMessage === 'string' && technicalMessage !== '') {
		details.push(technicalMessage)
	}

	return {
		code,
		title: message.title,
		// a message written for users by the provider is more precise than the generic one
		description: data.userFacingErrorMessage || message.description,
		retry: message.retry,
		adminHint: isAdmin ? message.adminHint : null,
		contactAdmin: !isAdmin && message.adminHint !== null,
		details: details.join('\n'),
	}
}

/**
 * Text for a toast about a failed action: what failed, what happened and what to do
 *
 * @param {string} action What failed, like "Error deleting message"
 * @param {object|string} error See getFriendlyError()
 * @return {string}
 */
export function getFriendlyErrorText(action, error) {
	const { title, description } = getFriendlyError(error)
	// shown as plain text, nothing to escape
	return t('assistant', '{action}. {title}. {description}', { action, title, description }, undefined, { escape: false })
}
