<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<span class="run-status" :class="'run-status--' + status">
		<NcLoadingIcon v-if="status === 'running'" :size="18" />
		<component :is="icon" v-else :size="18" />
		<span :class="{ 'hidden-visually': iconOnly }">{{ label }}</span>
	</span>
</template>

<script>
import AlertCircleOutlineIcon from 'vue-material-design-icons/AlertCircleOutline.vue'
import CheckCircleOutlineIcon from 'vue-material-design-icons/CheckCircleOutline.vue'
import HandBackLeftOutlineIcon from 'vue-material-design-icons/HandBackLeftOutline.vue'

import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'

import { RUN_STATUS } from '../../automations.js'

export default {
	name: 'RunStatus',

	components: {
		NcLoadingIcon,
	},

	props: {
		/** One of RUN_STATUS */
		status: {
			type: String,
			required: true,
		},
		/** The text is only there for screen readers */
		iconOnly: {
			type: Boolean,
			default: false,
		},
	},

	computed: {
		icon() {
			return {
				[RUN_STATUS.approval]: HandBackLeftOutlineIcon,
				[RUN_STATUS.failed]: AlertCircleOutlineIcon,
			}[this.status] ?? CheckCircleOutlineIcon
		},
		label() {
			return {
				[RUN_STATUS.approval]: t('assistant', 'Needs your approval'),
				[RUN_STATUS.running]: t('assistant', 'Running'),
				[RUN_STATUS.failed]: t('assistant', 'Failed'),
				[RUN_STATUS.done]: t('assistant', 'Done'),
			}[this.status]
		},
	},
}
</script>

<style lang="scss" scoped>
.run-status {
	display: inline-flex;
	align-items: center;
	gap: var(--default-grid-baseline);
	font-size: var(--font-size-small, 13px);
	font-weight: 500;
	white-space: nowrap;

	&--approval {
		color: var(--color-warning-text);
	}

	&--failed {
		color: var(--color-error-text);
	}

	&--done {
		color: var(--color-success-text);
	}
}
</style>
