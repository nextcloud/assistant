/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import './setup.js'
import assert from 'node:assert/strict'
import { test } from 'node:test'

const { default: axios } = await import('@nextcloud/axios')
const { automationsState, buildRecurrence, deleteAssignment, describeRecurrence, fetchAutomationSessions, getNextRun, needsApproval, parseSchedule, retryLastRun, RunLoader } = await import('../../src/automations.js')

const toTimestamp = (date) => Date.parse(date) / 1000

const assignment = (recurrence, values = {}) => ({
	recurrence,
	// a Thursday, 18:30 in Berlin
	starts_at: toTimestamp('2026-01-01T17:30:00Z'),
	last_run_at: 0,
	timezone: 'Europe/Berlin',
	...values,
})

test('parseSchedule() translates rules into the choices of the form', () => {
	const cases = [
		['', 'once', '18:30'],
		['FREQ=DAILY', 'daily', '18:30'],
		['FREQ=DAILY;BYHOUR=9;BYMINUTE=0', 'daily', '09:00'],
		['FREQ=WEEKLY;BYDAY=MO,TU,WE,TH,FR;BYHOUR=7;BYMINUTE=30;BYSECOND=0', 'weekdays', '07:30'],
		['FREQ=WEEKLY', 'weekly-TH', '18:30'],
		['FREQ=MONTHLY;BYMONTHDAY=29;BYHOUR=9;BYMINUTE=0', 'monthly-29', '09:00'],
		['FREQ=DAILY;INTERVAL=2', 'custom', null],
		['FREQ=WEEKLY;BYDAY=MO,WE;BYHOUR=9;BYMINUTE=0', 'custom', null],
		// the form would set the seconds to 0
		['FREQ=DAILY;BYHOUR=9;BYMINUTE=0;BYSECOND=30', 'custom', null],
		['not a rule', 'custom', null],
	]
	for (const [recurrence, repeat, time] of cases) {
		assert.deepEqual(parseSchedule(assignment(recurrence)), { repeat, time }, recurrence)
	}
})

test('parseSchedule() accepts rules as loosely written as the server does', () => {
	const cases = [
		['FREQ=DAILY; BYHOUR=9; BYMINUTE=0', 'daily', '09:00'],
		[' FREQ=DAILY ; BYHOUR = 9 ; BYMINUTE=00; ', 'daily', '09:00'],
		['RRULE:FREQ=DAILY;BYHOUR=9;BYMINUTE=0', 'daily', '09:00'],
		['DTSTART:20200101T000000Z\nRRULE:FREQ=DAILY;BYHOUR=9;BYMINUTE=0', 'daily', '09:00'],
		// the second weekday must not get lost, the form would remove it from the rule
		['FREQ=WEEKLY; BYDAY=MO, WE; BYHOUR=9; BYMINUTE=0', 'custom', null],
	]
	for (const [recurrence, repeat, time] of cases) {
		assert.deepEqual(parseSchedule(assignment(recurrence)), { repeat, time }, recurrence)
	}
})

test('buildRecurrence() writes rules that parseSchedule() reads', () => {
	for (const repeat of ['daily', 'weekdays', 'weekly-SU', 'monthly-1']) {
		assert.deepEqual(parseSchedule(assignment(buildRecurrence(repeat, '07:05'))), { repeat, time: '07:05' })
	}
})

test('getNextRun() finds the first occurrence after the last run', (context) => {
	context.mock.timers.enable({ apis: ['Date'], now: new Date('2026-01-10T12:00:00Z') })
	const rule = 'FREQ=DAILY; BYHOUR=9; BYMINUTE=0; BYSECOND=0'
	assert.deepEqual(
		getNextRun(assignment(rule, { last_run_at: toTimestamp('2026-01-10T08:00:10Z') })),
		{ isDue: false, wallClock: Date.UTC(2026, 0, 11, 9) },
	)
	assert.deepEqual(
		getNextRun(assignment(rule, { last_run_at: toTimestamp('2026-01-09T08:00:10Z') })),
		{ isDue: true, wallClock: Date.UTC(2026, 0, 10, 9) },
	)
	assert.equal(getNextRun(assignment('', { last_run_at: toTimestamp('2026-01-02T00:00:00Z') })), null)
})

test('getNextRun() compares UNTIL with the time in the time zone of the scheduled task', (context) => {
	context.mock.timers.enable({ apis: ['Date'], now: new Date('2026-01-01T12:00:00Z') })
	const start = { starts_at: toTimestamp('2026-01-01T08:00:00Z'), last_run_at: toTimestamp('2026-01-01T08:00:01Z') }
	const next = { isDue: false, wallClock: Date.UTC(2026, 0, 2, 9) }
	assert.deepEqual(getNextRun(assignment('FREQ=DAILY;UNTIL=20260102T083000Z', start)), next)
	assert.equal(getNextRun(assignment('FREQ=DAILY;UNTIL=20260102T073000Z', start)), null)
	// without a time the whole day is included
	assert.deepEqual(getNextRun(assignment('FREQ=DAILY;UNTIL=20260102', start)), next)
	assert.equal(getNextRun(assignment('FREQ=DAILY;UNTIL=20260101', start)), null)
})

test('describeRecurrence() keeps the position of a weekday', () => {
	assert.match(describeRecurrence('FREQ=MONTHLY;BYDAY=1MO'), /first Monday/)
	assert.match(describeRecurrence('FREQ=MONTHLY;BYDAY=-1FR'), /last Friday/)
	assert.equal(describeRecurrence('FREQ=MONTHLY;BYDAY=1MO,3MO'), 'FREQ=MONTHLY;BYDAY=1MO,3MO')
})

/**
 * @param {object} context test context
 * @param {Array} messages all messages of the session, oldest first
 * @param {number|null} messageTaskId the task that generates an answer
 */
function mockServer(context, messages, messageTaskId = null) {
	context.mock.method(axios, 'get', async (url, { params }) => {
		if (url.endsWith('/check_session')) {
			return { data: { messageTaskId } }
		}
		const end = Math.max(0, messages.length - params.cursor)
		return { data: messages.slice(Math.max(0, end - params.limit), end) }
	})
}

const human = (id, content = 'prompt') => ({ id, role: 'human', content, timestamp: id, ocp_task_id: 0 })
const answer = (id, content = 'answer') => ({ id, role: 'assistant', content, timestamp: id, ocp_task_id: 1000 + id })
const notice = (id) => ({ id, role: 'assistant', content: 'notice', timestamp: id, ocp_task_id: 0 })

test('RunLoader does not skip messages when it is called twice at once', async (context) => {
	const messages = Array.from({ length: 70 }, (_, i) => i % 2 === 0 ? human(i + 1) : answer(i + 1))
	mockServer(context, messages)
	const loader = new RunLoader({ id: 1 })
	await loader.loadMore()
	await Promise.all([loader.loadMore(), loader.loadMore()])
	while (!loader.allLoaded) {
		await loader.loadMore()
	}
	assert.deepEqual(loader.messages.map(message => message.id), messages.map(message => message.id))
	assert.equal(loader.runs.length, 35)
})

test('RunLoader can be used again after a failed request', async (context) => {
	const loader = new RunLoader({ id: 1 })
	const get = context.mock.method(axios, 'get', async () => {
		throw new Error('offline')
	})
	await assert.rejects(loader.loadMore())
	get.mock.restore()
	mockServer(context, [human(1), answer(2)])
	await loader.loadMore()
	assert.equal(loader.runs.length, 1)
})

test('RunLoader knows the status of the runs', async (context) => {
	mockServer(context, [
		human(1),
		answer(2),
		// waited for an approval and was cancelled
		human(3),
		answer(4, ''),
		notice(5),
		// an approval is an empty message in the same run
		human(6),
		answer(7, ''),
		human(8, ''),
		answer(9),
		// no answer
		human(10),
		// could not be started
		human(11),
		notice(12),
	])
	const loader = new RunLoader({ id: 1 })
	await loader.loadMore()
	assert.deepEqual(loader.runs.map(run => run.status), ['failed', 'failed', 'done', 'done', 'done'])
})

test('RunLoader shows a run that is started again as running', async (context) => {
	mockServer(context, [human(1), notice(2)], 5)
	const loader = new RunLoader({ id: 1 })
	await loader.loadMore()
	assert.deepEqual(loader.runs.map(run => run.status), ['running'])
})

test('an answered approval does not wait again until the answer was handled', async (context) => {
	const session = { id: 5, agency_pending_actions: '{"tool": {}}' }
	let messageTaskId = 1
	let actions = session.agency_pending_actions
	context.mock.method(axios, 'get', async (url) => url.endsWith('/check_session')
		? { data: { messageTaskId } }
		: { data: [{ ...session, agency_pending_actions: actions }] })
	const isWaiting = async () => needsApproval((await fetchAutomationSessions())[0])

	assert.equal(await isWaiting(), true)
	// the task for the answer does not exist yet while the answer is being sent
	automationsState.answers[5] = true
	messageTaskId = null
	assert.equal(await isWaiting(), false)
	automationsState.answers[5] = false
	messageTaskId = 1
	assert.equal(await isWaiting(), false)
	// it failed, the server still has the actions
	messageTaskId = null
	assert.equal(await isWaiting(), true)
	// handled
	automationsState.answers[5] = false
	actions = null
	assert.equal(await isWaiting(), false)
	assert.deepEqual(automationsState.answers, {})
})

test('an older refresh does not forget the answer to another approval', async (context) => {
	const session = { id: 6, agency_pending_actions: '{"tool": {}}' }
	automationsState.answers[6] = false
	context.mock.method(axios, 'get', async (url) => {
		if (url.endsWith('/check_session')) {
			return { data: { messageTaskId: null } }
		}
		// answered while the list is loading
		automationsState.answers[6] = true
		return { data: [session] }
	})
	assert.equal(needsApproval((await fetchAutomationSessions())[0]), false)
	automationsState.answers = {}
})

test('fetchAutomationSessions() ignores a list from before a deletion', async (context) => {
	context.mock.method(axios, 'delete', async () => ({}))
	let respond
	context.mock.method(axios, 'get', () => new Promise(resolve => { respond = resolve }))
	const request = fetchAutomationSessions()
	while (!respond) {
		await new Promise(resolve => setImmediate(resolve))
	}
	await deleteAssignment(1, 11)
	respond({ data: [{ id: 11 }, { id: 12 }] })
	assert.deepEqual(await request, [{ id: 12 }])
})

test('retryLastRun() sends the prompt if it was changed since the run', async (context) => {
	const requests = []
	context.mock.method(axios, 'put', async (url, data) => requests.push(data))
	context.mock.method(axios, 'get', async (url, { params }) => requests.push(params))
	const run = { prompt: 'old', session: { id: 7 } }
	await retryLastRun(run, 'old ')
	assert.deepEqual(requests, [{ sessionId: 7 }])
	await retryLastRun(run, 'new')
	assert.deepEqual(requests.slice(1), [{ sessionId: 7, role: 'human', content: 'new' }, { sessionId: 7 }])
})
