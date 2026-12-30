/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// What the user should know before confirming agent actions: who they reach, whether content is lost,
// whether they can be undone and how many items they touch. Context Agent reports this per action;
// properties that an action does not report (older backends) are left out rather than guessed.

/** From the smallest to the largest reach */
export const RADIUS_ORDER = ['self', 'individuals', 'group', 'external']

/**
 * Whether the backend could not check this property of the action and reports the worst case instead
 *
 * @param {object} action the pending action
 * @param {string} property the name of the property
 * @return {boolean}
 */
export function isUnchecked(action, property) {
	return Array.isArray(action?.unchecked) && action.unchecked.includes(property)
}

/**
 * @param {object} action the pending action
 * @return {string|null} one of RADIUS_ORDER, 'unknown' if it could not be checked, null if it is not reported
 */
export function getReach(action) {
	const radius = action?.impulse_radius
	if (radius === undefined || radius === null) {
		return null
	}
	if (isUnchecked(action, 'impulse_radius')) {
		return 'unknown'
	}
	// a value this version does not know is assumed to reach furthest
	return RADIUS_ORDER.includes(radius) ? radius : 'external'
}

/**
 * @param {object} action the pending action
 * @return {string|null} 'lost', 'unknown' if it could not be checked, null if nothing is lost
 */
export function getLoss(action) {
	if (!action?.destructive) {
		return null
	}
	return isUnchecked(action, 'destructive') ? 'unknown' : 'lost'
}

/**
 * @param {object} action the pending action
 * @return {string|null} 'irreversible', 'recoverable', 'unknown' if it could not be checked, null if it can simply be undone
 */
export function getUndo(action) {
	if (isUnchecked(action, 'reversibility')) {
		return 'unknown'
	}
	return ['irreversible', 'recoverable'].includes(action?.reversibility) ? action.reversibility : null
}

/**
 * The most serious state among the actions, and how many of them are in it
 *
 * @param {Array<object>} actions the pending actions
 * @param {(action: object) => string|null} getState returns the state of one action
 * @param {Array<string>} order the states, from the least to the most serious one
 * @return {{state: string, count: number}|null}
 */
function getMostSerious(actions, getState, order) {
	const states = actions.map(getState)
	const state = order.findLast((candidate) => states.includes(candidate))
	return state === undefined
		? null
		: { state, count: states.filter((other) => other === state).length }
}

/**
 * The facts about all pending actions together
 *
 * @param {Array<object>} actions the pending actions
 * @return {{reach: object|null, loss: object|null, undo: object|null, items: object|null}}
 */
export function getFacts(actions) {
	return {
		// an unknown reach could be anything short of the largest one
		reach: getMostSerious(actions, getReach, ['self', 'individuals', 'group', 'unknown', 'external']),
		loss: getMostSerious(actions, getLoss, ['unknown', 'lost']),
		undo: getMostSerious(actions, getUndo, ['recoverable', 'unknown', 'irreversible']),
		items: getItems(actions),
	}
}

/**
 * How many items the actions touch in total. The total is only exact if every action reports an exact
 * count: others stopped counting at a limit or come from older backends, so they are lower bounds.
 *
 * @param {Array<object>} actions the pending actions
 * @return {{count: number, exact: boolean}|null} null if there is nothing worth mentioning
 */
function getItems(actions) {
	const counted = actions.filter((action) => Number.isFinite(action?.item_count))
	const count = counted.reduce((sum, action) => sum + action.item_count, 0)
	const exact = counted.length === actions.length && counted.every((action) => action.item_count_exact === true)
	return count > 1 ? { count, exact } : null
}

// arguments that only identify something, and mean nothing to the user
const TECHNICAL_ARGUMENT = /(^|_)(ids?|uuid|uid|token|uri|etag)$/i

// arguments that only say where an item is, by the label that names the item
const PLACE_ARGUMENTS = { task: ['calendar_name'] }

/**
 * Split the arguments that are not shown yet, as a highlight or as the value of a label, into the ones to
 * show right away and the ones to show on request. Only what cannot change the user's decision may be left
 * for later: technical identifiers of items that are named by a label, where such an item is, and values
 * that are not set.
 * An empty text stays visible, as it may clear something.
 *
 * @param {object} args the arguments of the action
 * @param {Array<string>} highlighted the names of the arguments that are shown separately
 * @param {object|null} labels the names of the items the action touches
 * @return {{visible: object, more: object}}
 */
export function splitArguments(args, highlighted, labels) {
	const shown = new Set(Object.values(labels ?? {}).map((value) => JSON.stringify([value].flat())))
	const places = Object.keys(labels ?? {}).flatMap((name) => PLACE_ARGUMENTS[name] ?? [])
	const visible = {}
	const more = {}
	for (const [name, value] of Object.entries(args ?? {})) {
		if (highlighted.includes(name) || shown.has(JSON.stringify([value].flat()))) {
			continue
		}
		const canWait = value === null || places.includes(name) || (labels !== null && TECHNICAL_ARGUMENT.test(name))
		;(canWait ? more : visible)[name] = value
	}
	return { visible, more }
}
