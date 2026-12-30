<!--
  - SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<ul class="agency-actions">
		<!-- with a single action the facts above the list already say it all -->
		<AgencyAction v-for="action in actions"
			:key="action.id"
			:action="action"
			:show-facts="actions.length > 1" />
	</ul>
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
}
</script>

<style lang="scss" scoped>
.agency-actions {
	list-style: none;
	margin: 0;
	padding: 0;
}
</style>
