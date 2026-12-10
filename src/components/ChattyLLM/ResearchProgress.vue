<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div v-if="activeJobs.length > 0" class="research-progress">
		<div v-for="job in activeJobs"
			:key="job.id"
			class="research-progress__job">
			<ol class="research-progress__steps"
				role="status"
				:aria-label="t('assistant', 'Research progress')">
				<li v-for="step in getSteps(job)"
					:key="step.id"
					:class="'research-progress__step research-progress__step--' + step.state">
					<NcLoadingIcon v-if="step.state === 'current'" :size="16" />
					<NcIconSvgWrapper v-else
						:svg="step.state === 'done' ? checkSvg : circleSvg"
						:size="16" />
					{{ step.label }}
				</li>
			</ol>
			<NcButton variant="tertiary"
				size="small"
				:disabled="stoppingJobIds.includes(job.id)"
				@click="stop(job)">
				<template #icon>
					<NcIconSvgWrapper :svg="stopSvg" :size="16" />
				</template>
				{{ t('assistant', 'Stop') }}
			</NcButton>
		</div>
	</div>
</template>

<script>
import CheckSvg from '@material-symbols/svg-700/outlined/check.svg?raw'
import CircleSvg from '@material-symbols/svg-700/outlined/circle.svg?raw'
import StopSvg from '@material-symbols/svg-700/outlined/stop.svg?raw'

import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'

import axios from '@nextcloud/axios'
import { showError } from '@nextcloud/dialogs'
import { generateOcsUrl } from '@nextcloud/router'

const POLL_INTERVAL = 3000
const ACTIVE_STATUSES = ['scheduled', 'planning', 'searching', 'writing']

/**
 * Shows the steps of the running researches of a chat session and lets the user stop them
 */
export default {
	name: 'ResearchProgress',

	components: {
		NcButton,
		NcIconSvgWrapper,
		NcLoadingIcon,
	},

	props: {
		sessionId: {
			type: Number,
			required: true,
		},
	},

	emits: [
		// a research ended, its result was added to the chat
		'finished',
		// a chat message was added, e.g. the reply to a stop request
		'message',
	],

	data() {
		return {
			jobs: [],
			stoppingJobIds: [],
			pollTimer: null,
			// only the latest request updates the jobs
			pollRequest: 0,
			checkSvg: CheckSvg,
			circleSvg: CircleSvg,
			stopSvg: StopSvg,
		}
	},

	computed: {
		activeJobs() {
			return this.jobs.filter(job => ACTIVE_STATUSES.includes(job.status))
		},
	},

	watch: {
		sessionId: {
			immediate: true,
			handler() {
				this.jobs = []
				this.poll()
			},
		},
	},

	beforeUnmount() {
		clearTimeout(this.pollTimer)
	},

	methods: {
		/**
		 * Shows a research that was just started in this session
		 */
		track() {
			this.poll()
		},

		schedulePoll() {
			clearTimeout(this.pollTimer)
			this.pollTimer = setTimeout(this.poll, POLL_INTERVAL)
		},

		async poll() {
			clearTimeout(this.pollTimer)
			const request = ++this.pollRequest
			try {
				const response = await axios.get(generateOcsUrl('/apps/assistant/research'), { params: { sessionId: this.sessionId } })
				if (request !== this.pollRequest) {
					return
				}
				const jobs = response.data.ocs.data.jobs
				const ended = this.activeJobs.some(active => !ACTIVE_STATUSES.includes(jobs.find(job => job.id === active.id)?.status))
				this.jobs = jobs
				if (ended) {
					this.$emit('finished')
				}
			} catch (error) {
				console.error('Could not get the research progress', error)
			}
			if (this.activeJobs.length > 0) {
				this.schedulePoll()
			}
		},

		async stop(job) {
			this.stoppingJobIds.push(job.id)
			try {
				const response = await axios.post(generateOcsUrl(`/apps/assistant/research/${job.id}/stop`))
				const { job: stoppedJob, message } = response.data.ocs.data
				this.jobs = this.jobs.map(j => j.id === stoppedJob.id ? stoppedJob : j)
				if (message) {
					this.$emit('message', message)
				}
			} catch (error) {
				console.error('Could not stop the research', error)
				showError(t('assistant', 'Could not stop the research'))
			} finally {
				this.stoppingJobIds = this.stoppingJobIds.filter(id => id !== job.id)
			}
		},

		getSteps(job) {
			const order = ACTIVE_STATUSES.indexOf(job.status)
			const stateOf = (index) => order > index ? 'done' : order === index ? 'current' : 'pending'
			// a scheduled research waits for its first step
			const planState = order <= 1 ? 'current' : 'done'
			return [
				{
					id: 'plan',
					state: planState,
					label: planState === 'done'
						? n('assistant', 'Planned %n search', 'Planned %n searches', job.queries.length)
						: job.status === 'scheduled' ? t('assistant', 'Waiting to start…') : t('assistant', 'Planning…'),
				},
				{
					id: 'search',
					state: stateOf(2),
					label: {
						done: n('assistant', 'Searched your files, %n found', 'Searched your files, %n found', job.source_count),
						current: t('assistant', 'Searching your files…'),
						pending: t('assistant', 'Search your files'),
					}[stateOf(2)],
				},
				{
					id: 'write',
					state: stateOf(3),
					label: stateOf(3) === 'current' ? t('assistant', 'Writing the report…') : t('assistant', 'Write the report'),
				},
			]
		},
	},
}
</script>

<style lang="scss" scoped>
.research-progress {
	// lines up with the text of the chat messages
	padding-inline-start: calc(0.5em + 2.6em);
	padding-inline-end: 0.5em;

	&__job {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		justify-content: space-between;
		gap: var(--default-grid-baseline) calc(2 * var(--default-grid-baseline));
	}

	&__steps {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: var(--default-grid-baseline) calc(4 * var(--default-grid-baseline));
		margin: 0;
		padding: 0;
		list-style: none;
		font-size: var(--font-size-small);
	}

	&__step {
		display: flex;
		align-items: center;
		gap: var(--default-grid-baseline);

		&--done {
			color: var(--color-main-text);
		}

		&--current {
			color: var(--color-main-text);
			font-weight: bold;
		}

		&--pending {
			color: var(--color-text-maxcontrast);
		}
	}
}
</style>
