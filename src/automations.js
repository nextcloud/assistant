/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import axios from '@nextcloud/axios'
import { getCanonicalLocale, getLanguage } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import ICAL from 'ical.js'
import { reactive } from 'vue'
import formatRecurrenceRule, { getTranslatedOrdinalNumber } from './components/ChattyLLM/recurrenceRule.js'

const WEEKDAYS = ['MO', 'TU', 'WE', 'TH', 'FR']
const ALL_DAYS = [...WEEKDAYS, 'SA', 'SU']
const MESSAGES_PER_REQUEST = 20
// enough for a daily rule that started decades ago
const MAX_OCCURRENCES = 20000

export const RUN_STATUS = {
	approval: 'approval',
	running: 'running',
	failed: 'failed',
	done: 'done',
}

/**
 * Shared by the page and the badge in the navigation.
 * "sessions" are the chat sessions of the scheduled tasks: they have the title, the results
 * and the actions that wait for an approval. null before they are loaded.
 * "answers" has the IDs of the sessions whose approval was answered, with whether the answer is still
 * being sent: the server keeps the actions until it has handled the answer.
 */
export const automationsState = reactive({
	sessions: null,
	answers: {},
})

// a list that was requested before a deletion still has them
const deletedSessionIds = new Set()

/**
 * @param {object} session chat session of a scheduled task
 * @return {boolean} whether the server has actions that wait for an answer or for the answer to be handled
 */
function hasPendingActions(session) {
	try {
		const actions = JSON.parse(session.agency_pending_actions ?? 'null')
		return actions !== null && Object.keys(actions).length > 0
	} catch (error) {
		return false
	}
}

/**
 * @param {object} session chat session of a scheduled task
 * @return {boolean} whether its last run waits for the user
 */
export function needsApproval(session) {
	return hasPendingActions(session) && !(session.id in automationsState.answers)
}

/**
 * @param {object} message chat message
 * @return {boolean} whether the server wrote it, for example about an error: only answers of the model have a task
 */
function isNotice(message) {
	return message.role === 'assistant' && !message.ocp_task_id
}

/**
 * @return {Promise<Array>} the chat sessions of the scheduled tasks
 */
export async function fetchAutomationSessions() {
	// checked first, so that the list has the actions from after the answers were handled
	const handledIds = await fetchHandledAnswers()
	const response = await axios.get(generateOcsUrl('/apps/assistant/chat/sessions'), { params: { isAssignment: true } })
	// another approval may have been answered in the meantime
	handledIds.filter(id => automationsState.answers[id] === false).forEach(id => delete automationsState.answers[id])
	automationsState.sessions = response.data.filter(session => !deletedSessionIds.has(session.id))
	return automationsState.sessions
}

/**
 * @return {Promise<string[]>} the IDs of the sessions that no longer work on the answer to an approval
 */
async function fetchHandledAnswers() {
	const sentIds = Object.keys(automationsState.answers).filter(id => !automationsState.answers[id])
	const isHandled = await Promise.all(sentIds.map(async sessionId => {
		try {
			const response = await axios.get(generateOcsUrl('/apps/assistant/chat/check_session'), { params: { sessionId } })
			return response.data.messageTaskId === null
		} catch (error) {
			console.error('[assistant] could not check the answer to an approval', error)
			return false
		}
	}))
	return sentIds.filter((id, index) => isHandled[index])
}

/**
 * @return {Promise<Array>} the scheduled tasks: prompt, schedule and last run
 */
export async function fetchAssignments() {
	const response = await axios.get(generateOcsUrl('/apps/assistant/assignments'))
	return response.data.ocs.data.assignments
}

/**
 * @param {number} id ID of the scheduled task
 * @param {object} changes only the changed values
 * @return {Promise<object>} the updated scheduled task
 */
export async function updateAssignment(id, changes) {
	const response = await axios.patch(generateOcsUrl('/apps/assistant/assignments/{id}', { id }), changes)
	return response.data.ocs.data.assignment
}

/**
 * Deletes the scheduled task together with its results
 *
 * @param {number} id ID of the scheduled task
 * @param {number} sessionId its chat session
 */
export async function deleteAssignment(id, sessionId) {
	await axios.delete(generateOcsUrl('/apps/assistant/assignments/{id}', { id }))
	deletedSessionIds.add(sessionId)
	automationsState.sessions = automationsState.sessions?.filter(session => session.id !== sessionId) ?? null
}

/**
 * Generate the answer of the last run again, as a new run if the prompt was changed since
 *
 * @param {object} run the last run
 * @param {string} prompt the current prompt of the scheduled task
 */
export async function retryLastRun(run, prompt) {
	const sessionId = run.session.id
	// the server answers the last human message
	if (prompt.trim() !== run.prompt) {
		await axios.put(generateOcsUrl('/apps/assistant/chat/new_message'), { sessionId, role: 'human', content: prompt })
	}
	await axios.get(generateOcsUrl('/apps/assistant/chat/generate'), { params: { sessionId } })
}

/**
 * Loads the runs of one scheduled task page by page, newest first.
 * There is no list of runs on the server: each run starts with the prompt as a human message,
 * followed by the answers.
 */
export class RunLoader {
	constructor(session) {
		this.session = session
		this.messages = []
		this.cursor = 0
		this.allLoaded = false
		this.isGenerating = false
		this.pending = null
	}

	/**
	 * Load the next page. Calls during a request share it, otherwise both would move the cursor and skip a page.
	 *
	 * @return {Promise<void>}
	 */
	loadMore() {
		this.pending ??= this.fetchPage().finally(() => {
			this.pending = null
		})
		return this.pending
	}

	async fetchPage() {
		const response = await axios.get(generateOcsUrl('/apps/assistant/chat/messages'), {
			params: { sessionId: this.session.id, cursor: this.cursor, limit: MESSAGES_PER_REQUEST },
		})
		const isFirstPage = this.cursor === 0
		this.cursor += MESSAGES_PER_REQUEST
		const known = new Set(this.messages.map(message => message.id))
		this.messages.unshift(...response.data.filter(message => !known.has(message.id)))
		// the first message of a session is a system message, which the server leaves out
		this.allLoaded = response.data.length < MESSAGES_PER_REQUEST
		// without an answer the last run failed or is still working
		const lastMessage = this.messages[this.messages.length - 1]
		if (isFirstPage && lastMessage && (lastMessage.role === 'human' || isNotice(lastMessage))) {
			const check = await axios.get(generateOcsUrl('/apps/assistant/chat/check_session'), { params: { sessionId: this.session.id } })
			this.isGenerating = check.data.messageTaskId !== null
		}
	}

	get runs() {
		const runs = []
		for (const message of this.messages) {
			// an approval is stored as an empty human message, it continues the same run
			if (message.role === 'human') {
				if (message.content.trim() !== '') {
					runs.push({ id: message.id, timestamp: message.timestamp, prompt: message.content.trim(), content: '', hasAnswer: false })
				}
				continue
			}
			if (runs.length === 0) {
				if (!this.allLoaded) {
					// its start is on the next page
					continue
				}
				runs.push({ id: message.id, timestamp: message.timestamp, prompt: '', content: '', hasAnswer: false })
			}
			const run = runs[runs.length - 1]
			// a run that could not be started only has the notice about it,
			// one that was cancelled also has the answer that asked for the approval
			run.hasAnswer ||= !isNotice(message)
			run.content = message.content.trim() || run.content
		}
		return runs.map((run, index) => {
			const isLast = index === runs.length - 1
			let status = run.hasAnswer ? RUN_STATUS.done : RUN_STATUS.failed
			const isAnswered = this.session.id in automationsState.answers && hasPendingActions(this.session)
			if (isLast && (this.isGenerating || isAnswered)) {
				// comes first: the server keeps the actions while it works on the answer to them
				status = RUN_STATUS.running
			} else if (isLast && needsApproval(this.session)) {
				status = RUN_STATUS.approval
			}
			return { ...run, isLast, status, session: this.session }
		}).reverse()
	}
}

/**
 * The time on the clock in a time zone, as if it was UTC. Occurrences are calculated
 * with these times, because a rule like "daily at 7:30" follows the local clock.
 *
 * @param {number} timestamp in seconds
 * @param {string} timeZone name or offset
 * @return {number} in milliseconds
 */
function toWallClock(timestamp, timeZone) {
	const parts = {}
	new Intl.DateTimeFormat('en-US', {
		timeZone,
		hourCycle: 'h23',
		year: 'numeric',
		month: 'numeric',
		day: 'numeric',
		hour: 'numeric',
		minute: 'numeric',
		second: 'numeric',
	}).formatToParts(new Date(timestamp * 1000)).forEach(({ type, value }) => {
		parts[type] = parseInt(value, 10)
	})
	return Date.UTC(parts.year, parts.month - 1, parts.day, parts.hour, parts.minute, parts.second)
}

/**
 * @param {number} wallClock from toWallClock()
 * @return {ICAL.Time} the same time on the clock, without a time zone
 */
function toFloatingTime(wallClock) {
	const date = new Date(wallClock)
	return new ICAL.Time({
		year: date.getUTCFullYear(),
		month: date.getUTCMonth() + 1,
		day: date.getUTCDate(),
		hour: date.getUTCHours(),
		minute: date.getUTCMinutes(),
		second: date.getUTCSeconds(),
	})
}

const pad = (number) => String(number).padStart(2, '0')

/**
 * Parse a recurrence rule as tolerantly as the server, which stores it as it was written.
 * Without this, ICAL silently drops parts with a space in front of them.
 *
 * @param {string} recurrence the rule
 * @return {ICAL.Recur}
 */
function parseRule(recurrence) {
	const parts = recurrence.split(/\r?\n/)
		.map(line => line.trim())
		// the server ignores a start in the rule
		.filter(line => !/^DTSTART[:;]/i.test(line))
		.flatMap(line => line.replace(/^RRULE:/i, '').split(';'))
		.map(part => part.replace(/\s+/g, ''))
		.filter(part => part !== '' && !/^DTSTART=/i.test(part))
	return ICAL.Recur.fromString(parts.join(';'))
}

/**
 * Translate a recurrence rule into the choices of the form
 *
 * @param {object} assignment the scheduled task
 * @return {{repeat: string, time: string|null}} repeat is 'once', 'daily', 'weekdays', 'weekly-MO', 'monthly-5'
 * or 'custom' for rules that the form cannot express, those have no time
 */
export function parseSchedule(assignment) {
	const custom = { repeat: 'custom', time: null }
	try {
		const start = new Date(toWallClock(assignment.starts_at, assignment.timezone))
		const startTime = pad(start.getUTCHours()) + ':' + pad(start.getUTCMinutes())
		if (assignment.recurrence.trim() === '') {
			return { repeat: 'once', time: startTime }
		}
		const rule = parseRule(assignment.recurrence)
		const { BYDAY = [], BYMONTHDAY = [], BYHOUR = [start.getUTCHours()], BYMINUTE = [start.getUTCMinutes()], BYSECOND = [0], ...others } = rule.parts
		if (Object.keys(others).length > 0 || (rule.interval ?? 1) !== 1 || rule.count || rule.until
			|| BYHOUR.length !== 1 || BYMINUTE.length !== 1 || BYSECOND.length !== 1 || BYSECOND[0] !== 0) {
			return custom
		}
		const time = pad(BYHOUR[0]) + ':' + pad(BYMINUTE[0])
		const isWeekdays = BYDAY.length === 5 && WEEKDAYS.every(day => BYDAY.includes(day))
		if (['DAILY', 'WEEKLY'].includes(rule.freq) && BYMONTHDAY.length === 0) {
			if (isWeekdays) {
				return { repeat: 'weekdays', time }
			}
			if (BYDAY.length === 1 && ALL_DAYS.includes(BYDAY[0])) {
				return { repeat: 'weekly-' + BYDAY[0], time }
			}
			if (BYDAY.length === 0) {
				// ALL_DAYS starts with Monday, getUTCDay() with Sunday
				return { repeat: rule.freq === 'DAILY' ? 'daily' : 'weekly-' + ALL_DAYS[(start.getUTCDay() + 6) % 7], time }
			}
		}
		if (rule.freq === 'MONTHLY' && BYDAY.length === 0 && BYMONTHDAY.length <= 1) {
			return { repeat: 'monthly-' + (BYMONTHDAY[0] ?? start.getUTCDate()), time }
		}
	} catch (error) {
		console.debug('[assistant] unknown recurrence rule', assignment.recurrence, error)
	}
	return custom
}

/**
 * @param {string} repeat a value of parseSchedule(), except 'once' and 'custom'
 * @param {string} time for example "07:30"
 * @return {string} the recurrence rule
 */
export function buildRecurrence(repeat, time) {
	const [type, value] = repeat.split(/-(.*)/)
	const rule = {
		daily: 'FREQ=DAILY',
		weekdays: 'FREQ=WEEKLY;BYDAY=' + WEEKDAYS.join(','),
		weekly: 'FREQ=WEEKLY;BYDAY=' + value,
		monthly: 'FREQ=MONTHLY;BYMONTHDAY=' + value,
	}[type]
	const [hour, minute] = time.split(':').map(Number)
	return `${rule};BYHOUR=${hour};BYMINUTE=${minute};BYSECOND=0`
}

/**
 * @param {string} day for example "MO"
 * @return {string} for example "Monday"
 */
function getDayName(day) {
	// January 1st, 2024 was a Monday
	const date = new Date(Date.UTC(2024, 0, 1 + ALL_DAYS.indexOf(day)))
	return new Intl.DateTimeFormat(getCanonicalLocale(), { weekday: 'long', timeZone: 'UTC' }).format(date)
}

/**
 * @param {string} repeat a value of parseSchedule(), except 'custom'
 * @return {string}
 */
export function getRepeatLabel(repeat) {
	const [type, value] = repeat.split(/-(.*)/)
	switch (type) {
		case 'once':
			return t('assistant', 'Once')
		case 'daily':
			return t('assistant', 'Every day')
		case 'weekdays':
		// TRANSLATORS from Monday to Friday
			return t('assistant', 'Every weekday')
		case 'weekly':
		// TRANSLATORS {day} is the name of a day, for example "Every week on Monday"
			return t('assistant', 'Every week on {day}', { day: getDayName(value) })
		default:
			return t('assistant', 'Every month on day {day}', { day: value })
	}
}

/**
 * @param {string} current the repeat value in use
 * @return {string[]} the repeat values to choose from
 */
export function getRepeatChoices(current) {
	const choices = ['daily', 'weekdays', ...ALL_DAYS.map(day => 'weekly-' + day), 'monthly-1']
	return choices.includes(current) ? choices : [current, ...choices]
}

/**
 * Describe any recurrence rule, also those that the form cannot express
 *
 * @param {string} recurrence the rule
 * @return {string}
 */
export function describeRecurrence(recurrence) {
	if (!recurrence) {
		return ''
	}
	try {
		const rule = parseRule(recurrence)
		let byDay = rule.parts.BYDAY ?? []
		let bySetPosition = rule.parts.BYSETPOS?.[0] ?? null
		if (byDay.some(day => /\d/.test(day))) {
			// "1MO" is the first Monday, the formatter only knows that as a position
			const positions = new Set(byDay.map(day => parseInt(day, 10)))
			const [position] = positions
			if (positions.size > 1 || bySetPosition !== null || getTranslatedOrdinalNumber(position) === '') {
				return recurrence
			}
			bySetPosition = position
			byDay = byDay.map(day => day.slice(-2))
		}
		return formatRecurrenceRule({
			frequency: rule.freq,
			interval: rule.interval || 1,
			count: rule.count ?? null,
			until: rule.until ? new Date(rule.until) : null,
			byDay,
			byMonth: rule.parts.BYMONTH ?? [],
			byMonthDay: rule.parts.BYMONTHDAY ?? [],
			bySetPosition,
		}, getLanguage())
	} catch (error) {
		return recurrence
	}
}

/**
 * @param {object} assignment the scheduled task
 * @return {string} for example "Every weekday, 07:30"
 */
export function describeSchedule(assignment) {
	const { repeat, time } = parseSchedule(assignment)
	if (repeat === 'custom') {
		return describeRecurrence(assignment.recurrence)
	}
	const [hour, minute] = time.split(':').map(Number)
	const formattedTime = new Intl.DateTimeFormat(getCanonicalLocale(), { timeStyle: 'short', timeZone: 'UTC' })
		.format(new Date(Date.UTC(2024, 0, 1, hour, minute)))
	// TRANSLATORS for example "Every weekday, 07:30"
	return t('assistant', '{repeat}, {time}', { repeat: getRepeatLabel(repeat), time: formattedTime })
}

/**
 * The next run, calculated like on the server: the first occurrence after the last run
 *
 * @param {object} assignment the scheduled task
 * @return {{isDue: boolean, wallClock: number}|null} null if there is none or if it cannot be calculated
 */
export function getNextRun(assignment) {
	try {
		const now = toWallClock(Date.now() / 1000, assignment.timezone)
		const start = toWallClock(assignment.starts_at, assignment.timezone)
		const lastRun = assignment.last_run_at ? toWallClock(assignment.last_run_at, assignment.timezone) : null
		if (assignment.recurrence.trim() === '') {
			return lastRun === null ? { isDue: start <= now, wallClock: start } : null
		}
		const rule = parseRule(assignment.recurrence)
		if (rule.until?.isDate) {
			// a date without a time includes the whole day
			rule.until = new ICAL.Time({ year: rule.until.year, month: rule.until.month, day: rule.until.day, hour: 23, minute: 59, second: 59 })
		} else if (rule.until?.zone === ICAL.Timezone.utcTimezone) {
			rule.until = toFloatingTime(toWallClock(rule.until.toUnixTime(), assignment.timezone))
		}
		const iterator = rule.iterator(toFloatingTime(start))
		for (let i = 0; i < MAX_OCCURRENCES; i++) {
			const next = iterator.next()
			if (!next) {
				return null
			}
			const wallClock = Date.UTC(next.year, next.month - 1, next.day, next.hour, next.minute, next.second)
			if (wallClock >= start && (lastRun === null || wallClock > lastRun)) {
				return { isDue: wallClock <= now, wallClock }
			}
		}
	} catch (error) {
		console.debug('[assistant] could not calculate the next run', assignment.recurrence, error)
	}
	return null
}

/**
 * @param {number} time in milliseconds
 * @param {string|undefined} timeZone undefined for the time zone of the browser
 * @param {number} now in milliseconds, in the same time zone
 * @return {string} for example "today, 07:30"
 */
function formatDay(time, timeZone, now) {
	const locale = getCanonicalLocale()
	const getDate = (value) => new Intl.DateTimeFormat('en-CA', { timeZone, dateStyle: 'short' }).format(new Date(value))
	const days = Math.round((Date.parse(getDate(time)) - Date.parse(getDate(now))) / 86400000)
	const day = Math.abs(days) <= 1
		? new Intl.RelativeTimeFormat(getLanguage(), { numeric: 'auto' }).format(days, 'day')
		: new Intl.DateTimeFormat(locale, { timeZone, dateStyle: 'medium' }).format(new Date(time))
	const clock = new Intl.DateTimeFormat(locale, { timeZone, timeStyle: 'short' }).format(new Date(time))
	// TRANSLATORS for example "today, 07:30" or "Dec 29, 2026, 07:30"
	return t('assistant', '{day}, {time}', { day, time: clock })
}

/**
 * @param {number} timestamp in seconds
 * @return {string} for example "Today, 07:30"
 */
export function formatRunTime(timestamp) {
	const text = formatDay(timestamp * 1000, undefined, Date.now())
	return text.charAt(0).toLocaleUpperCase(getLanguage()) + text.slice(1)
}

/**
 * @param {object} assignment the scheduled task
 * @return {string} for example "Next run: tomorrow, 07:30", empty if unknown
 */
export function describeNextRun(assignment) {
	const next = getNextRun(assignment)
	if (next === null) {
		return ''
	}
	if (next.isDue) {
		return t('assistant', 'Runs in the next minutes')
	}
	const time = formatDay(next.wallClock, 'UTC', toWallClock(Date.now() / 1000, assignment.timezone))
	if (assignment.timezone !== Intl.DateTimeFormat().resolvedOptions().timeZone) {
		return t('assistant', 'Next run: {time} ({timezone})', { time, timezone: assignment.timezone })
	}
	return t('assistant', 'Next run: {time}', { time })
}
