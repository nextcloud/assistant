/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { markRaw } from 'vue'

import AccountOutlineIcon from 'vue-material-design-icons/AccountOutline.vue'
import AccountMultipleOutlineIcon from 'vue-material-design-icons/AccountMultipleOutline.vue'
import AccountGroupOutlineIcon from 'vue-material-design-icons/AccountGroupOutline.vue'
import AccountQuestionOutlineIcon from 'vue-material-design-icons/AccountQuestionOutline.vue'
import DeleteAlertOutlineIcon from 'vue-material-design-icons/DeleteAlertOutline.vue'
import EarthIcon from 'vue-material-design-icons/Earth.vue'
import HelpCircleOutlineIcon from 'vue-material-design-icons/HelpCircleOutline.vue'
import RestoreIcon from 'vue-material-design-icons/Restore.vue'
import RestoreAlertIcon from 'vue-material-design-icons/RestoreAlert.vue'
import TallyMark5Icon from 'vue-material-design-icons/TallyMark5.vue'

import { getFacts, getLoss, getReach, getUndo } from '../../agencyFacts.js'

// How the facts about pending agent actions are shown: always an icon with a label, never an icon alone.
// The description is shown when all actions share the fact; otherwise their number is shown instead.
const texts = {
	reach: {
		self: {
			icon: markRaw(AccountOutlineIcon),
			// TRANSLATORS Who is affected by actions of the AI agent: nobody but the user
			label: t('assistant', 'Only you'),
			description: t('assistant', 'Nobody else is affected'),
		},
		individuals: {
			icon: markRaw(AccountMultipleOutlineIcon),
			// TRANSLATORS Who is affected by actions of the AI agent: specific other people
			label: t('assistant', 'Individuals'),
			description: t('assistant', 'Affects specific other people'),
		},
		group: {
			icon: markRaw(AccountGroupOutlineIcon),
			// TRANSLATORS Who is affected by actions of the AI agent: a group or team of people
			label: t('assistant', 'Group'),
			description: t('assistant', 'Affects a group or team of people'),
		},
		external: {
			icon: markRaw(EarthIcon),
			// TRANSLATORS Who is affected by actions of the AI agent: people or services outside of this Nextcloud instance
			label: t('assistant', 'Outside Nextcloud'),
			description: t('assistant', 'Reaches people or services outside'),
		},
		unknown: {
			icon: markRaw(AccountQuestionOutlineIcon),
			// TRANSLATORS It is not known who is affected by actions of the AI agent
			label: t('assistant', 'Reach unknown'),
			description: t('assistant', 'Could not check who is affected'),
		},
	},
	loss: {
		lost: {
			icon: markRaw(DeleteAlertOutlineIcon),
			// TRANSLATORS Actions of the AI agent may delete or overwrite content
			label: t('assistant', 'Content may be lost'),
			description: t('assistant', 'Something is deleted or overwritten'),
		},
		unknown: {
			icon: markRaw(HelpCircleOutlineIcon),
			// TRANSLATORS It is not known whether actions of the AI agent delete or overwrite content
			label: t('assistant', 'Loss unknown'),
			description: t('assistant', 'Could not check if content is lost'),
		},
	},
	undo: {
		irreversible: {
			icon: markRaw(RestoreAlertIcon),
			label: t('assistant', 'Cannot be undone'),
			description: t('assistant', 'This is final'),
		},
		recoverable: {
			icon: markRaw(RestoreIcon),
			label: t('assistant', 'Can be restored'),
			description: t('assistant', 'From the trash bin or a version history'),
		},
		unknown: {
			icon: markRaw(HelpCircleOutlineIcon),
			// TRANSLATORS It is not known whether actions of the AI agent can be undone
			label: t('assistant', 'Undo unknown'),
			description: t('assistant', 'Could not check if this can be undone'),
		},
	},
}

/**
 * @param {Array<object>} actions the pending actions
 * @return {Array<{id: string, icon: object, label: string, description: string}>} the facts about all of them together
 */
export function describeFacts(actions) {
	const { items, ...facts } = getFacts(actions)
	const described = Object.entries(facts)
		.filter(([, fact]) => fact !== null)
		.map(([id, { state, count }]) => ({
			id,
			...texts[id][state],
			...(count < actions.length && {
				// TRANSLATORS Below a fact like "Cannot be undone": to how many of the pending actions it applies, e.g. "1 of 3 actions"
				description: n('assistant', '%n of {total} actions', '%n of {total} actions', count, { total: actions.length }),
			}),
		}))
	if (items !== null) {
		described.push({
			id: 'items',
			icon: markRaw(TallyMark5Icon),
			label: items.exact
				? n('assistant', '%n item', '%n items', items.count)
				: n('assistant', 'At least %n item', 'At least %n items', items.count),
			// TRANSLATORS Below the number of items, e.g. "6 items"
			description: t('assistant', 'Affected in total'),
		})
	}
	return described
}

/**
 * @param {object} action the pending action
 * @return {Array<{id: string, icon: object, label: string}>} the facts about this action
 */
export function describeActionFacts(action) {
	return Object.entries({ reach: getReach(action), loss: getLoss(action), undo: getUndo(action) })
		.filter(([, state]) => state !== null)
		.map(([id, state]) => ({ id, ...texts[id][state] }))
}
