/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Converts between the simple schedules of the scheduled task form and the
// recurrence rules (RRULE) that the backend stores for assignments

export const REPEAT_DAILY = 'daily'
export const REPEAT_WEEKDAYS = 'weekdays'
export const REPEAT_WEEKLY = 'weekly'
export const REPEAT_MONTHLY = 'monthly'
// a rule the form can't show, e.g. one created in chat; it is kept as it is
export const REPEAT_CUSTOM = 'custom'

// RRULE weekdays, in the order of Date.getDay()
export const WEEKDAYS = ['SU', 'MO', 'TU', 'WE', 'TH', 'FR', 'SA']
const WORKDAYS = ['MO', 'TU', 'WE', 'TH', 'FR']
// later days don't exist in every month
export const MAX_MONTH_DAY = 28
export const LAST_MONTH_DAY = -1

/**
 * The browser's timezone, used for new scheduled tasks
 *
 * @return {string}
 */
export function getBrowserTimezone() {
	return Intl.DateTimeFormat().resolvedOptions().timeZone
}

/**
 * The local date and time of a timestamp in a timezone
 *
 * @param {number} timestamp Unix timestamp in seconds
 * @param {string} timezone IANA timezone name
 * @return {{weekday: string, monthDay: number, hour: number, minute: number}}
 */
function localParts(timestamp, timezone) {
	let parts
	try {
		parts = new Intl.DateTimeFormat('en-US', {
			timeZone: timezone,
			weekday: 'short',
			day: 'numeric',
			hour: 'numeric',
			minute: 'numeric',
			hourCycle: 'h23',
		}).formatToParts(new Date(timestamp * 1000))
	} catch (error) {
		// unknown timezone, e.g. an offset like "+0100"
		return localParts(timestamp, getBrowserTimezone())
	}
	const get = (type) => parts.find(part => part.type === type)?.value
	return {
		weekday: get('weekday').slice(0, 2).toUpperCase(),
		monthDay: parseInt(get('day'), 10),
		hour: parseInt(get('hour'), 10),
		minute: parseInt(get('minute'), 10),
	}
}

/**
 * A new schedule: every day at 8:00
 *
 * @return {{repeat: string, weekday: string, monthDay: number, hour: number, minute: number}}
 */
export function getDefaultSchedule() {
	return {
		repeat: REPEAT_DAILY,
		weekday: WEEKDAYS[new Date().getDay()],
		monthDay: Math.min(new Date().getDate(), MAX_MONTH_DAY),
		hour: 8,
		minute: 0,
	}
}

/**
 * Reads the schedule of an assignment. The time comes from BYHOUR and BYMINUTE,
 * or from the start of the assignment like the backend does without them.
 *
 * @param {string} recurrence The recurrence rule of the assignment
 * @param {number} startsAt The start of the assignment, Unix timestamp in seconds
 * @param {string} timezone The timezone of the assignment
 * @return {{repeat: string, weekday: string, monthDay: number, hour: number, minute: number}}
 */
export function parseSchedule(recurrence, startsAt, timezone) {
	const start = localParts(startsAt, timezone)
	const schedule = {
		...getDefaultSchedule(),
		repeat: REPEAT_CUSTOM,
		hour: start.hour,
		minute: start.minute,
	}

	const parts = {}
	for (const part of (recurrence ?? '').replace(/^RRULE:/i, '').split(';')) {
		if (part.trim() === '') {
			continue
		}
		const [name, value = ''] = part.split('=')
		parts[name.trim().toUpperCase()] = value.trim().toUpperCase()
	}
	const known = ['FREQ', 'INTERVAL', 'BYDAY', 'BYMONTHDAY', 'BYHOUR', 'BYMINUTE', 'BYSECOND']
	if (Object.keys(parts).some(name => !known.includes(name))
		|| (parts.INTERVAL !== undefined && parseInt(parts.INTERVAL, 10) !== 1)
		|| (parts.BYSECOND !== undefined && parseInt(parts.BYSECOND, 10) !== 0)) {
		return schedule
	}
	for (const name of ['BYHOUR', 'BYMINUTE']) {
		if (parts[name] !== undefined && !/^\d{1,2}$/.test(parts[name])) {
			return schedule
		}
	}
	if (parts.BYHOUR !== undefined) {
		schedule.hour = parseInt(parts.BYHOUR, 10)
	}
	if (parts.BYMINUTE !== undefined) {
		schedule.minute = parseInt(parts.BYMINUTE, 10)
	}

	const days = parts.BYDAY ? parts.BYDAY.split(',') : []
	const isWorkdays = days.length === WORKDAYS.length && WORKDAYS.every(day => days.includes(day))
	if (parts.FREQ === 'DAILY' && parts.BYMONTHDAY === undefined) {
		if (days.length === 0) {
			schedule.repeat = REPEAT_DAILY
		} else if (isWorkdays) {
			schedule.repeat = REPEAT_WEEKDAYS
		}
	} else if (parts.FREQ === 'WEEKLY' && parts.BYMONTHDAY === undefined) {
		if (isWorkdays) {
			schedule.repeat = REPEAT_WEEKDAYS
		} else if (days.length === 0) {
			schedule.repeat = REPEAT_WEEKLY
			schedule.weekday = start.weekday
		} else if (days.length === 1 && WEEKDAYS.includes(days[0])) {
			schedule.repeat = REPEAT_WEEKLY
			schedule.weekday = days[0]
		}
	} else if (parts.FREQ === 'MONTHLY' && days.length === 0) {
		const monthDay = parts.BYMONTHDAY === undefined ? start.monthDay : parseInt(parts.BYMONTHDAY, 10)
		if (/^-?\d+$/.test(parts.BYMONTHDAY ?? '0') && ((monthDay >= 1 && monthDay <= MAX_MONTH_DAY) || monthDay === LAST_MONTH_DAY)) {
			schedule.repeat = REPEAT_MONTHLY
			schedule.monthDay = monthDay
		}
	}
	return schedule
}

/**
 * The recurrence rule of a schedule, null for a custom schedule
 *
 * @param {{repeat: string, weekday: string, monthDay: number, hour: number, minute: number}} schedule The schedule
 * @return {string|null}
 */
export function buildRecurrence(schedule) {
	const time = `BYHOUR=${schedule.hour};BYMINUTE=${schedule.minute};BYSECOND=0`
	switch (schedule.repeat) {
		case REPEAT_DAILY:
			return `FREQ=DAILY;${time}`
		case REPEAT_WEEKDAYS:
			return `FREQ=WEEKLY;BYDAY=${WORKDAYS.join(',')};${time}`
		case REPEAT_WEEKLY:
			return `FREQ=WEEKLY;BYDAY=${schedule.weekday};${time}`
		case REPEAT_MONTHLY:
			return `FREQ=MONTHLY;BYMONTHDAY=${schedule.monthDay};${time}`
		default:
			return null
	}
}
