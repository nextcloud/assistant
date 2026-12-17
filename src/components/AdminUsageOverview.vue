<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="usage">
		<h4 class="usage__heading">
			{{ t('assistant', 'Usage') }}
		</h4>
		<p class="usage__hint">
			{{ t('assistant', 'AI tasks of all users and apps. Use it to see whether tasks are picked up in time and how long the providers take.') }}
		</p>
		<NcRadioGroup v-model="period"
			class="usage__period"
			:label="t('assistant', 'Period')"
			hide-label>
			<NcRadioGroupButton value="7" :label="t('assistant', 'Last 7 days')" />
			<NcRadioGroupButton value="30" :label="t('assistant', 'Last 30 days')" />
		</NcRadioGroup>

		<NcLoadingIcon v-if="loading && stats === null" :size="32" class="usage__loading" />
		<NcNoteCard v-else-if="error" type="error">
			{{ t('assistant', 'Failed to load the usage of AI tasks') }}
		</NcNoteCard>
		<template v-else-if="stats !== null">
			<NcNoteCard v-for="taskType in withoutProvider"
				:key="'no-provider-' + taskType.taskTypeId"
				type="error">
				{{ n('assistant', '{count} "{taskType}" task is waiting, but no provider for this task type is installed and enabled. It will not be processed.', '{count} "{taskType}" tasks are waiting, but no provider for this task type is installed and enabled. They will not be processed.', taskType.waiting, { count: taskType.waiting, taskType: taskType.name }) }}
			</NcNoteCard>
			<NcNoteCard v-if="slowPickup.length > 0" type="warning">
				{{ t('assistant', 'Tasks wait long before a provider starts working on them: {taskTypes}. Users are then asked to contact you. Make sure that background workers for AI tasks are running.', { taskTypes: slowPickup.map(taskType => taskType.name).join(', ') }) }}
				<br>
				<a :href="pickupSpeedDocUrl" class="usage__link" target="_blank" rel="noopener noreferrer">
					{{ t('assistant', 'Improve AI task pickup speed') }}
					<NcIconSvgWrapper :svg="openInNewIcon" :size="16" />
				</a>
			</NcNoteCard>

			<p class="usage__summary">
				<span>{{ n('assistant', '{count} task', '{count} tasks', total.tasks, { count: formatNumber(total.tasks) }) }}</span>
				<span :class="{ 'usage__value--error': total.failed > 0 }">
					{{ n('assistant', '{count} failed', '{count} failed', total.failed, { count: formatNumber(total.failed) }) }}
				</span>
				<span>{{ n('assistant', '{count} waiting now', '{count} waiting now', total.waiting, { count: formatNumber(total.waiting) }) }}</span>
				<span>{{ n('assistant', '{count} running now', '{count} running now', total.running, { count: formatNumber(total.running) }) }}</span>
			</p>

			<p v-if="stats.taskTypes.length === 0" class="usage__hint">
				{{ t('assistant', 'No AI tasks in this period') }}
			</p>
			<div v-else class="usage__table-wrapper">
				<table class="usage__table">
					<thead>
						<tr>
							<th scope="col">
								{{ t('assistant', 'Task type') }}
							</th>
							<th scope="col" class="usage__number">
								{{ t('assistant', 'Successful') }}
							</th>
							<th scope="col" class="usage__number">
								{{ t('assistant', 'Failed') }}
							</th>
							<th scope="col" class="usage__number">
								{{ t('assistant', 'Waiting now') }}
							</th>
							<th scope="col" class="usage__number">
								{{ t('assistant', 'Average wait') }}
							</th>
							<th scope="col" class="usage__number">
								{{ t('assistant', 'Average runtime') }}
							</th>
						</tr>
					</thead>
					<tbody>
						<tr v-for="taskType in stats.taskTypes" :key="taskType.taskTypeId">
							<th scope="row">
								{{ taskType.name }}
								<span v-if="!taskType.hasProvider" class="usage__secondary">
									{{ t('assistant', 'No provider') }}
								</span>
							</th>
							<td class="usage__number">
								{{ formatNumber(taskType.successful) }}
							</td>
							<td class="usage__number" :class="{ 'usage__value--error': isFailureRateHigh(taskType) }">
								{{ formatNumber(taskType.failed) }}
								<span v-if="isFailureRateHigh(taskType)" class="usage__secondary">
									{{ t('assistant', '{percent} %', { percent: failureRate(taskType) }) }}
								</span>
							</td>
							<td class="usage__number" :class="{ 'usage__value--warning': isWaitingLong(taskType) }">
								{{ formatNumber(taskType.waiting) }}
								<span v-if="taskType.oldestWaitingAt" class="usage__secondary">
									<!-- TRANSLATORS Followed by a relative time, like "3 hours ago": the time the oldest waiting task was scheduled -->
									{{ t('assistant', 'oldest:') }}
									<NcDateTime :timestamp="taskType.oldestWaitingAt * 1000" :ignore-seconds="true" />
								</span>
							</td>
							<td class="usage__number" :class="{ 'usage__value--warning': isPickupSlow(taskType) }">
								{{ formatDuration(taskType.averagePickupSeconds) }}
							</td>
							<td class="usage__number">
								{{ formatDuration(taskType.averageRuntimeSeconds) }}
							</td>
						</tr>
					</tbody>
				</table>
			</div>
		</template>
	</div>
</template>

<script>
import OpenInNewSymbol from '@material-symbols/svg-700/outlined/open_in_new.svg?raw'

import NcDateTime from '@nextcloud/vue/components/NcDateTime'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcRadioGroup from '@nextcloud/vue/components/NcRadioGroup'
import NcRadioGroupButton from '@nextcloud/vue/components/NcRadioGroupButton'

import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'

// same limit as the "Task Processing pickup speed" check of the server
const SLOW_PICKUP_SECONDS = 4 * 60
const HIGH_FAILURE_RATE = 0.1

export default {
	name: 'AdminUsageOverview',

	components: {
		NcDateTime,
		NcIconSvgWrapper,
		NcLoadingIcon,
		NcNoteCard,
		NcRadioGroup,
		NcRadioGroupButton,
	},

	data() {
		return {
			period: '7',
			stats: null,
			loading: false,
			error: false,
			openInNewIcon: OpenInNewSymbol,
			pickupSpeedDocUrl: 'https://docs.nextcloud.com/server/latest/admin_manual/ai/overview.html#improve-ai-task-pickup-speed',
		}
	},

	computed: {
		total() {
			const total = { tasks: 0, failed: 0, waiting: 0, running: 0 }
			for (const taskType of this.stats?.taskTypes ?? []) {
				total.tasks += taskType.successful + taskType.failed + taskType.cancelled
				total.failed += taskType.failed
				total.waiting += taskType.waiting
				total.running += taskType.running
			}
			return total
		},
		withoutProvider() {
			return (this.stats?.taskTypes ?? []).filter(taskType => !taskType.hasProvider && taskType.waiting > 0)
		},
		slowPickup() {
			return (this.stats?.taskTypes ?? []).filter(taskType => taskType.hasProvider && (this.isPickupSlow(taskType) || this.isWaitingLong(taskType)))
		},
	},

	watch: {
		period() {
			this.load()
		},
	},

	mounted() {
		this.load()
	},

	methods: {
		async load() {
			this.loading = true
			try {
				const response = await axios.get(generateUrl('/apps/assistant/admin/usage'), { params: { days: this.period } })
				this.stats = response.data
				this.error = false
			} catch (error) {
				console.error('Failed to load the usage of AI tasks', error)
				this.error = true
			} finally {
				this.loading = false
			}
		},
		isPickupSlow(taskType) {
			return (taskType.averagePickupSeconds ?? 0) > SLOW_PICKUP_SECONDS
		},
		isWaitingLong(taskType) {
			return taskType.oldestWaitingAt !== null
				&& Date.now() / 1000 - taskType.oldestWaitingAt > SLOW_PICKUP_SECONDS
		},
		failureRate(taskType) {
			const finished = taskType.successful + taskType.failed
			return finished === 0 ? 0 : Math.round(taskType.failed / finished * 100)
		},
		isFailureRateHigh(taskType) {
			return taskType.failed > 0 && this.failureRate(taskType) >= HIGH_FAILURE_RATE * 100
		},
		formatNumber(value) {
			return value.toLocaleString()
		},
		formatDuration(seconds) {
			if (seconds === null) {
				return '–'
			}
			if (seconds < 1) {
				return '< ' + t('assistant', '{seconds} s', { seconds: 1 })
			}
			if (seconds < 60) {
				return t('assistant', '{seconds} s', { seconds: Math.round(seconds) })
			}
			if (seconds < 3600) {
				return t('assistant', '{minutes} min', { minutes: Math.round(seconds / 60) })
			}
			return t('assistant', '{hours} h', { hours: Math.round(seconds / 360) / 10 })
		},
	},
}
</script>

<style scoped lang="scss">
.usage {
	margin-top: calc(var(--default-grid-baseline) * 4);

	&__heading {
		// keep the heading clear of the settings navigation toggle when it is scrolled to
		scroll-margin-top: calc(var(--default-clickable-area) + var(--default-grid-baseline) * 2);
	}

	&__hint,
	&__secondary {
		color: var(--color-text-maxcontrast);
	}

	&__secondary {
		display: block;
		font-size: var(--font-size-small);
		font-weight: normal;
	}

	&__period {
		margin-block: calc(var(--default-grid-baseline) * 2);
		max-width: 400px;
	}

	&__link {
		display: inline-flex;
		align-items: center;
		gap: var(--default-grid-baseline);
		text-decoration: underline;
	}

	&__loading {
		margin-top: calc(var(--default-grid-baseline) * 4);
	}

	&__summary {
		display: flex;
		flex-wrap: wrap;
		gap: calc(var(--default-grid-baseline) * 4);
		margin-block: calc(var(--default-grid-baseline) * 2);
		font-weight: bold;
	}

	&__table-wrapper {
		overflow-x: auto;
	}

	&__table {
		width: 100%;
		border-collapse: collapse;

		th,
		td {
			padding: calc(var(--default-grid-baseline) * 2);
			text-align: start;
			vertical-align: top;
			border-bottom: 1px solid var(--color-border);
		}

		th:first-child {
			padding-inline-start: 0;
		}

		thead th {
			color: var(--color-text-maxcontrast);
			font-weight: normal;
		}

		tbody th {
			font-weight: bold;
		}
	}

	&__table &__number {
		text-align: end;
	}

	&__table td#{&}__number {
		white-space: nowrap;
	}

	&__value--error {
		color: var(--color-error-text);
	}

	&__value--warning {
		color: var(--color-warning-text);
		font-weight: bold;
	}
}
</style>
