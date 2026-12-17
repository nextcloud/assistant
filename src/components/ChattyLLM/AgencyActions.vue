<!--
  - SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="agency-actions">
		<AgencyAction v-for="action in actions"
			:key="action.id"
			:action="action"
			class="action"
			@review-loading="onReviewLoading(action.id, $event)" />
	</div>
</template>

<script>
import AgencyAction from './AgencyAction.vue'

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
			const ids = new Set(actions.map((action) => action.id))
			const before = this.loadingActions.size
			for (const id of this.loadingActions) {
				if (!ids.has(id)) {
					this.loadingActions.delete(id)
				}
			}
			if (this.loadingActions.size !== before) {
				this.$emit('review-loading', this.loadingActions.size > 0)
			}
		},
	},

	methods: {
		onReviewLoading(actionId, loading) {
			if (loading) {
				this.loadingActions.add(actionId)
			} else {
				this.loadingActions.delete(actionId)
			}
			this.$emit('review-loading', this.loadingActions.size > 0)
		},
	},
}
</script>

<style lang="scss" scoped>
.agency-actions {
	display: flex;
	flex-wrap: wrap;
	align-items: stretch;
	gap: 8px;

	.action {
		max-width: 300px;
	}
}
</style>
