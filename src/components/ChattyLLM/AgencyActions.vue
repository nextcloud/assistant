<!--
  - SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<ul class="agency-actions">
		<!-- with a single action the facts above the list already say it all -->
		<AgencyAction v-for="action in actions"
			:key="actionKey(action)"
			:action="action"
			:show-facts="actions.length > 1"
			@review-loading="onReviewLoading(actionKey(action), $event)" />
	</ul>
</template>

<script>
import AgencyAction from './AgencyAction.vue'

// actions carry no id, so identity follows the object: a card receiving
// another action (e.g. on a session switch) is remounted instead of
// showing the previous action's fetched state
const actionIds = new WeakMap()
let nextActionId = 0

const actionKey = (action) => {
	let id = actionIds.get(action)
	if (id === undefined) {
		id = ++nextActionId
		actionIds.set(action, id)
	}
	return id
}

export default {
	name: 'AgencyActions',

	components: {
		AgencyAction,
	},

	props: {
		actions: {
			type: Array,
			required: true,
		},
	},

	emits: [
		// whether any action still has a reviewable content being fetched
		'review-loading',
	],

	data: () => {
		return {
			loadingActions: new Set(),
		}
	},

	watch: {
		// an action leaving the list while loading never emits its
		// completion: dropping its hold, or it disables confirm forever
		actions(actions) {
			const keys = new Set(actions.map(actionKey))
			const before = this.loadingActions.size
			for (const key of this.loadingActions) {
				if (!keys.has(key)) {
					this.loadingActions.delete(key)
				}
			}
			if (this.loadingActions.size !== before) {
				this.$emit('review-loading', this.loadingActions.size > 0)
			}
		},
	},

	methods: {
		actionKey,
		onReviewLoading(key, loading) {
			if (loading) {
				this.loadingActions.add(key)
			} else {
				this.loadingActions.delete(key)
			}
			this.$emit('review-loading', this.loadingActions.size > 0)
		},
	},
}
</script>

<style lang="scss" scoped>
.agency-actions {
	list-style: none;
	margin: 0;
	padding: 0;
}
</style>
