<!--
  - SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="running-task">
		<div class="running-task__row">
			<span class="running-task__status" role="status">
				<NcLoadingIcon :size="20" />
				{{ progressMessage }}
			</span>
			<div class="running-task__buttons">
				<NcButton
					variant="secondary"
					:pressed="isNotifyEnabled"
					:title="t('assistant', 'Get notified when the task finishes')"
					@update:pressed="$emit('background-notify', $event)">
					<template #icon>
						<BellRingOutlineIcon v-if="isNotifyEnabled" :size="20" />
						<BellOutlineIcon v-else :size="20" />
					</template>
					{{ t('assistant', 'Notify me') }}
				</NcButton>
				<NcButton
					variant="tertiary"
					:title="t('assistant', 'Cancel task')"
					@click="$emit('cancel')">
					{{ t('assistant', 'Cancel') }}
				</NcButton>
			</div>
		</div>
		<NcProgressBar v-if="speculativeProgress !== null"
			:value="speculativeProgress"
			:aria-label="t('assistant', 'Task progress')" />
		<p class="running-task__details">
			{{ details }}
		</p>
		<NcNoteCard v-if="taskStatus === TASK_STATUS_STRING.scheduled && tooLongForScheduling" show-alert type="warning">
			{{ t('assistant', 'This task is taking longer to start running than expected. Please contact your administrator to ensure that Assistant is correctly configured.') }}
		</NcNoteCard>
		<div v-if="pictureCount > 0" class="running-task__pictures" aria-hidden="true">
			<div v-for="n in pictureCount" :key="n" class="running-task__picture" />
		</div>
	</div>
</template>

<script>
import BellOutlineIcon from 'vue-material-design-icons/BellOutline.vue'
import BellRingOutlineIcon from 'vue-material-design-icons/BellRingOutline.vue'

import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcProgressBar from '@nextcloud/vue/components/NcProgressBar'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { TASK_STATUS_STRING } from '../constants.js'

/**
 * Convert a progress fraction (0..1) into a percentage, capped below 100
 * because a task that reached 100 % is finished and shows no progress anymore.
 * Returns null for values that cannot be displayed (null, NaN, Infinity).
 *
 * @param {number|null|undefined} fraction the progress reported by the backend
 * @return {number|null} the percentage or null
 */
function toProgressPercent(fraction) {
	if (!Number.isFinite(fraction)) {
		return null
	}
	return Math.min(Math.max(fraction, 0), 0.9999) * 100
}

export default {
	name: 'RunningTask',

	components: {
		NcButton,
		NcLoadingIcon,
		NcProgressBar,
		BellOutlineIcon,
		BellRingOutlineIcon,
		NcNoteCard,
	},

	props: {
		/** Number of pictures the task will create, shown as placeholders */
		pictureCount: {
			type: Number,
			default: 0,
		},
		/** Progress reported by the backend, a fraction between 0 and 1 */
		progress: {
			type: [Number, null],
			default: null,
		},
		taskPosition: {
			type: [Number, null],
			default: null,
		},
		expectedRuntime: {
			type: [Number, null],
			default: null,
		},
		isNotifyEnabled: {
			type: Boolean,
			default: false,
		},
		taskStatus: {
			type: [String, null],
			default: null,
		},
		scheduledAt: {
			type: [Number, null],
			default: null,
		},
		startedAt: {
			type: [Number, null],
			default: null,
		},
		completionExpectedAt: {
			type: [Number, null],
			default: null,
		},
	},

	emits: [
		'cancel',
		'background-notify',
	],

	data() {
		return {
			now: Date.now() / 1000,
			timer: null,
			speculativeProgress: toProgressPercent(this.progress),
		}
	},

	computed: {
		tooLongForScheduling() {
			return this.scheduledAt !== null && (this.scheduledAt + (60 * 5)) < this.now
		},
		TASK_STATUS_STRING() {
			return TASK_STATUS_STRING
		},
		progressPercent() {
			return toProgressPercent(this.progress)
		},
		formattedRuntime() {
			if (this.expectedRuntime === null) {
				return ''
			}
			if (this.expectedRuntime < 60) {
				return t('assistant', 'This may take a few seconds…')
			}
			return t('assistant', 'This may take a few minutes…')
		},
		formattedPosition() {
			if (this.taskPosition === null || this.taskStatus !== TASK_STATUS_STRING.scheduled) {
				return ''
			}
			return t('assistant', 'Task position: {position}', { position: this.taskPosition }) + '.'
		},
		details() {
			return [
				this.formattedRuntime,
				this.formattedPosition,
				t('assistant', 'You can leave this page, the task keeps running.'),
			].filter(Boolean).join(' ')
		},
		progressMessage() {
			if (this.taskStatus === TASK_STATUS_STRING.scheduled || this.taskStatus === null) {
				return t('assistant', 'Waiting to start…')
			}
			return t('assistant', 'Working on it…')
		},
	},

	watch: {
		progressPercent(percent) {
			// Progress reported by the backend takes precedence over the local estimate
			this.speculativeProgress = percent
		},
	},

	mounted() {
		// Need to use a timer to update the state for now otherwise the component won't re-render when the time changes
		this.timer = setInterval(() => {
			this.now = Date.now() / 1000
			this.updateProgressSpeculatively()
		}, 2000)
	},

	beforeUnmount() {
		if (this.timer) {
			clearInterval(this.timer)
		}
	},

	methods: {
		updateProgressSpeculatively() {
			if (this.progressPercent === null || !Number.isFinite(this.startedAt) || !Number.isFinite(this.completionExpectedAt)) {
				return
			}
			const total = this.completionExpectedAt - this.startedAt
			const elapsed = this.now - this.startedAt
			// The expected completion time can degenerate to the task start time or
			// even to before it after a long queue wait, so guard the division here
			if (total <= 0 || elapsed <= 0) {
				return
			}
			const newProgress = toProgressPercent(elapsed / total)
			if (newProgress > this.speculativeProgress) {
				this.speculativeProgress = newProgress
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.running-task {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 2);

	&__row,
	&__status,
	&__buttons {
		display: flex;
		align-items: center;
		gap: calc(var(--default-grid-baseline) * 2);
	}

	&__row {
		flex-wrap: wrap;
		justify-content: space-between;
	}

	&__details {
		color: var(--color-text-maxcontrast);
		font-size: var(--font-size-small, 13px);
	}

	&__pictures {
		display: flex;
		flex-wrap: wrap;
		gap: calc(var(--default-grid-baseline) * 2);
	}

	&__picture {
		flex: 1 1 240px;
		aspect-ratio: 4 / 3;
		border-radius: var(--border-radius-large);
		background-color: var(--color-background-dark);
	}
}
</style>
