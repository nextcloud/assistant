<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcButton v-if="remaining > 0"
		variant="tertiary"
		:disabled="disabled"
		@click="$emit('click')">
		<template #icon>
			<ChevronDownIcon :size="20" />
		</template>
		{{ n('assistant', 'Show more ({count} left)', 'Show more ({count} left)', remaining, { count: remaining }) }}
	</NcButton>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'

import ChevronDownIcon from 'vue-material-design-icons/ChevronDown.vue'

export default {
	name: 'ShowMoreButton',

	components: {
		NcButton,
		ChevronDownIcon,
	},

	props: {
		remaining: {
			type: Number,
			required: true,
		},
		disabled: {
			type: Boolean,
			default: false,
		},
	},

	emits: ['click'],
}
</script>
