<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="data-processing">
		<h3>{{ t('assistant', 'How your data is processed') }}</h3>
		<p class="data-processing__hint">
			{{ t('assistant', 'When you use an AI feature, what you enter (text, files or audio) is sent to the provider your administrator has chosen for it. Self-hosted providers process it on this server or on infrastructure your administrator runs. External services receive it over the internet.') }}
		</p>
		<p v-if="features.length === 0" class="data-processing__empty">
			{{ t('assistant', 'No AI features are available to you.') }}
		</p>
		<table v-else class="data-processing__table data-processing__table--features">
			<thead>
				<tr>
					<th scope="col">
						{{ t('assistant', 'Feature') }}
					</th>
					<th scope="col">
						{{ t('assistant', 'Provider') }}
					</th>
					<th scope="col">
						{{ t('assistant', 'Where it is processed') }}
					</th>
				</tr>
			</thead>
			<tbody>
				<tr v-for="feature in features" :key="feature.taskTypeId">
					<th scope="row">
						{{ feature.name }}
					</th>
					<td>
						{{ feature.provider }}
						<span v-if="feature.via.length > 0" class="data-processing__secondary">
							{{ t('assistant', 'using {providers}', { providers: feature.via.join(', ') }) }}
						</span>
					</td>
					<td>
						<span class="processing-location" :class="'processing-location--' + feature.location">
							<NcIconSvgWrapper :svg="locationIcons[feature.location]" :size="20" />
							<span>{{ locationLabels[feature.location] }}</span>
						</span>
						<span v-if="feature.hosts.length > 0" class="data-processing__secondary">
							{{ feature.hosts.join(', ') }}
						</span>
					</td>
				</tr>
			</tbody>
		</table>

		<h4>{{ t('assistant', 'Your recent AI tasks') }}</h4>
		<NcNoteCard v-if="recentTasks === null" type="error">
			{{ t('assistant', 'Failed to load your recent AI tasks') }}
		</NcNoteCard>
		<p v-else-if="recentTasks.length === 0" class="data-processing__empty">
			{{ t('assistant', 'No AI tasks yet') }}
		</p>
		<template v-else>
			<p class="data-processing__hint">
				{{ n('assistant', 'The last AI task that was run for you, by the assistant or by other apps.', 'The last {count} AI tasks that were run for you, by the assistant or by other apps.', recentTasks.length, { count: recentTasks.length }) }}
			</p>
			<table class="data-processing__table data-processing__table--tasks">
				<thead>
					<tr>
						<th scope="col">
							{{ t('assistant', 'Task') }}
						</th>
						<th scope="col">
							{{ t('assistant', 'Status') }}
						</th>
						<th scope="col">
							{{ t('assistant', 'Date') }}
						</th>
						<th scope="col">
							<span class="hidden-visually">{{ t('assistant', 'Result') }}</span>
						</th>
					</tr>
				</thead>
				<tbody>
					<tr v-for="task in recentTasks" :key="task.id">
						<th scope="row">
							{{ task.name }}
							<span class="data-processing__secondary">
								{{ task.app }}
							</span>
						</th>
						<td>
							<span class="task-status" :class="'task-status--' + getStatus(task.status).key">
								<NcIconSvgWrapper :svg="getStatus(task.status).icon" :size="20" />
								<span>{{ getStatus(task.status).label }}</span>
							</span>
						</td>
						<td>
							<NcDateTime v-if="task.scheduledAt"
								:timestamp="task.scheduledAt * 1000"
								:ignore-seconds="true" />
						</td>
						<td class="data-processing__action">
							<NcButton v-if="task.link"
								variant="tertiary"
								:href="task.link"
								:aria-label="t('assistant', 'Open the result of “{task}”', { task: task.name })">
								{{ t('assistant', 'Open') }}
							</NcButton>
						</td>
					</tr>
				</tbody>
			</table>
		</template>
	</div>
</template>

<script>
import CancelSymbol from '@material-symbols/svg-700/outlined/cancel.svg?raw'
import CheckCircleSymbol from '@material-symbols/svg-700/outlined/check_circle.svg?raw'
import DnsSymbol from '@material-symbols/svg-700/outlined/dns.svg?raw'
import ErrorSymbol from '@material-symbols/svg-700/outlined/error.svg?raw'
import HelpSymbol from '@material-symbols/svg-700/outlined/help.svg?raw'
import ProgressActivitySymbol from '@material-symbols/svg-700/outlined/progress_activity.svg?raw'
import PublicSymbol from '@material-symbols/svg-700/outlined/public.svg?raw'
import ScheduleSymbol from '@material-symbols/svg-700/outlined/schedule.svg?raw'

import NcButton from '@nextcloud/vue/components/NcButton'
import NcDateTime from '@nextcloud/vue/components/NcDateTime'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'

import { TASK_STATUS_INT } from '../constants.js'

export default {
	name: 'DataProcessingSettings',

	components: {
		NcButton,
		NcDateTime,
		NcIconSvgWrapper,
		NcNoteCard,
	},

	props: {
		/**
		 * The AI features of the user with their provider and where it processes data
		 */
		features: {
			type: Array,
			required: true,
		},
		/**
		 * The recent AI tasks of the user, null if they could not be loaded
		 */
		recentTasks: {
			type: [Array, null],
			default: null,
		},
	},

	data() {
		return {
			locationIcons: {
				local: DnsSymbol,
				external: PublicSymbol,
				unknown: HelpSymbol,
			},
			locationLabels: {
				local: t('assistant', 'Self-hosted'),
				external: t('assistant', 'External service'),
				unknown: t('assistant', 'Unknown'),
			},
		}
	},

	methods: {
		getStatus(status) {
			switch (status) {
				case TASK_STATUS_INT.successful:
					return { key: 'successful', icon: CheckCircleSymbol, label: t('assistant', 'Successful') }
				case TASK_STATUS_INT.failed:
					return { key: 'failed', icon: ErrorSymbol, label: t('assistant', 'Failed') }
				case TASK_STATUS_INT.cancelled:
					return { key: 'cancelled', icon: CancelSymbol, label: t('assistant', 'Cancelled') }
				case TASK_STATUS_INT.running:
					return { key: 'running', icon: ProgressActivitySymbol, label: t('assistant', 'Running') }
				case TASK_STATUS_INT.scheduled:
					return { key: 'scheduled', icon: ScheduleSymbol, label: t('assistant', 'Waiting') }
				default:
					return { key: 'unknown', icon: HelpSymbol, label: t('assistant', 'Unknown') }
			}
		},
	},
}
</script>

<style scoped lang="scss">
.data-processing {
	max-width: 800px;
	margin-top: calc(var(--default-grid-baseline) * 3);

	h4 {
		margin-top: calc(var(--default-grid-baseline) * 6);
	}

	&__hint,
	&__empty,
	&__secondary {
		color: var(--color-text-maxcontrast);
	}

	&__secondary {
		display: block;
		font-size: var(--font-size-small);
		font-weight: normal;
	}

	&__table {
		width: 100%;
		margin-top: calc(var(--default-grid-baseline) * 2);
		border-collapse: collapse;
		table-layout: fixed;

		th,
		td {
			padding: calc(var(--default-grid-baseline) * 2);
			padding-inline-start: 0;
			text-align: start;
			vertical-align: top;
			white-space: normal;
			overflow-wrap: anywhere;
			border-bottom: 1px solid var(--color-border);
		}

		thead th {
			color: var(--color-text-maxcontrast);
			font-weight: normal;
		}

		tbody th {
			font-weight: bold;
		}

		&--features thead th {
			&:nth-child(1) {
				width: 30%;
			}

			&:nth-child(3) {
				width: 30%;
			}
		}

		&--tasks thead th {
			&:nth-child(2) {
				width: 25%;
			}

			&:nth-child(3) {
				width: 20%;
			}

			&:nth-child(4) {
				width: 15%;
			}
		}
	}

	&__action {
		text-align: end;
		// the button brings its own spacing
		padding-block: 0 !important;
		vertical-align: middle !important;
	}
}

.processing-location,
.task-status {
	display: inline-flex;
	align-items: center;
	gap: var(--default-grid-baseline);
	font-weight: bold;
	overflow-wrap: normal;

	> span {
		min-width: 0;
	}
}

.processing-location--local,
.task-status--successful {
	color: var(--color-success-text);
}

.processing-location--external {
	color: var(--color-warning-text);
}

.task-status--failed {
	color: var(--color-error-text);
}

.processing-location--unknown,
.task-status--cancelled,
.task-status--scheduled,
.task-status--running,
.task-status--unknown {
	color: var(--color-text-maxcontrast);
}
</style>
