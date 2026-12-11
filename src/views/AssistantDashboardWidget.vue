<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="assistant-widget">
		<form class="assistant-widget__ask" @submit.prevent="onAsk">
			<NcTextField v-model="question"
				:label="askLabel"
				:show-trailing-button="true"
				trailing-button-icon="arrowEnd"
				:trailing-button-label="t('assistant', 'Ask')"
				@trailing-button-click="onAsk" />
		</form>
		<NcLoadingIcon v-if="loading && results.length === 0"
			class="assistant-widget__loading"
			:size="44" />
		<NcEmptyContent v-else-if="error"
			class="assistant-widget__empty"
			:name="t('assistant', 'Could not load the results of your scheduled tasks')">
			<template #icon>
				<NcIconSvgWrapper :svg="TimerSymbol" />
			</template>
		</NcEmptyContent>
		<NcEmptyContent v-else-if="results.length === 0"
			class="assistant-widget__empty"
			:name="t('assistant', 'No scheduled tasks yet')"
			:description="t('assistant', 'The Assistant can prepare things for you on a schedule, for example a daily briefing with your meetings and the weather.')">
			<template #icon>
				<NcIconSvgWrapper :svg="TimerSymbol" />
			</template>
			<template #action>
				<NcButton v-if="agencyAvailable"
					variant="primary"
					@click="onCreateDailyBriefing">
					{{ t('assistant', 'Create a daily briefing') }}
				</NcButton>
				<NcButton v-else :href="scheduledTasksUrl">
					{{ t('assistant', 'Open scheduled tasks') }}
				</NcButton>
			</template>
		</NcEmptyContent>
		<ul v-else
			class="assistant-widget__results"
			:aria-label="t('assistant', 'Latest results of your scheduled tasks')">
			<li v-for="result in results" :key="result.link">
				<a class="result" :href="result.link">
					<span class="result__icon">
						<NcIconSvgWrapper :svg="TimerSymbol" :size="20" />
					</span>
					<span class="result__body">
						<span class="result__header">
							<span class="result__title">{{ result.title }}</span>
							<NcDateTime v-if="result.timestamp !== null"
								class="result__time"
								:timestamp="result.timestamp" />
						</span>
						<span class="result__excerpt">{{ result.excerpt }}</span>
					</span>
				</a>
			</li>
		</ul>
	</div>
</template>

<script>
import TimerSymbol from '@material-symbols/svg-700/outlined/timer.svg?raw'

import NcButton from '@nextcloud/vue/components/NcButton'
import NcDateTime from '@nextcloud/vue/components/NcDateTime'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcTextField from '@nextcloud/vue/components/NcTextField'

import axios from '@nextcloud/axios'
import { loadState } from '@nextcloud/initial-state'
import { generateOcsUrl, generateUrl } from '@nextcloud/router'

const WIDGET_ID = 'assistant'
const MAX_RESULTS = 5
// the results only change when a scheduled task runs
const RELOAD_INTERVAL = 5 * 60 * 1000

export default {
	name: 'AssistantDashboardWidget',

	components: {
		NcButton,
		NcDateTime,
		NcEmptyContent,
		NcIconSvgWrapper,
		NcLoadingIcon,
		NcTextField,
	},

	setup() {
		return { TimerSymbol }
	},

	data() {
		return {
			question: '',
			// { title: string, excerpt: string, link: string, timestamp: number|null }
			results: [],
			loading: true,
			error: false,
			reloadTimer: null,
			askLabel: t('assistant', 'Ask the Assistant…'),
			agencyAvailable: loadState('assistant', 'agency_available', false),
			scheduledTasksUrl: generateUrl('/apps/assistant/?isAssignment=true'),
		}
	},

	mounted() {
		this.fetchResults()
		this.reloadTimer = setInterval(this.fetchResults, RELOAD_INTERVAL)
	},

	beforeUnmount() {
		clearInterval(this.reloadTimer)
	},

	methods: {
		async fetchResults() {
			try {
				const response = await axios.get(generateOcsUrl('/apps/dashboard/api/v1/widget-items'), {
					params: { widgets: [WIDGET_ID], limit: MAX_RESULTS },
				})
				const items = response.data?.ocs?.data?.[WIDGET_ID] ?? []
				this.results = items.map(item => ({
					title: item.title,
					excerpt: item.subtitle,
					link: item.link,
					// the item's sinceId is the timestamp of the result
					timestamp: item.sinceId ? parseInt(item.sinceId, 10) * 1000 : null,
				}))
				this.error = false
			} catch (error) {
				console.error('[assistant] could not load the dashboard widget items', error)
				this.error = this.results.length === 0
			} finally {
				this.loading = false
			}
		},
		onAsk() {
			const question = this.question.trim()
			this.openChat(question, question !== '')
			this.question = ''
		},
		onCreateDailyBriefing() {
			this.openChat(t('assistant', 'Create a scheduled task that gives me a daily briefing every morning at 7:00 with my meetings of the day and the weather forecast'), false)
		},
		openChat(chatInput, sendChatInput) {
			if (!OCA.Assistant?.openAssistantForm) {
				window.location.href = generateUrl('/apps/assistant/')
				return
			}
			OCA.Assistant.openAssistantForm({
				appId: 'assistant',
				taskType: 'chatty-llm',
				chatInput,
				sendChatInput,
			}).catch((error) => {
				// rejected when the assistant is closed
				console.debug('[assistant] dashboard widget', error)
			}).finally(() => {
				// a conversation can create or change scheduled tasks
				this.fetchResults()
			})
		},
	},
}
</script>

<style lang="scss" scoped>
.assistant-widget {
	display: flex;
	flex-direction: column;
	gap: calc(2 * var(--default-grid-baseline));
	height: 100%;

	&__ask {
		padding: var(--default-grid-baseline) calc(2 * var(--default-grid-baseline)) 0;
	}

	&__loading,
	&__empty {
		flex: 1 1 auto;
	}

	&__results {
		flex: 1 1 auto;
		overflow-y: auto;
		margin: 0;
		// room for the focus ring of the first and last result
		padding: var(--default-grid-baseline);
		list-style: none;
	}
}

.result {
	display: flex;
	align-items: flex-start;
	gap: calc(3 * var(--default-grid-baseline));
	padding: calc(2 * var(--default-grid-baseline));
	border-radius: var(--border-radius-element);
	color: var(--color-main-text);

	&:hover {
		background-color: var(--color-background-hover);
	}

	&:focus-visible {
		outline: 2px solid var(--color-main-text);
		box-shadow: 0 0 0 4px var(--color-main-background);
	}

	&__icon {
		display: flex;
		align-items: center;
		justify-content: center;
		flex: 0 0 auto;
		width: var(--default-clickable-area);
		height: var(--default-clickable-area);
		border-radius: 50%;
		background-color: var(--color-primary-element-light);
		color: var(--color-primary-element-light-text);
	}

	&__body {
		display: flex;
		flex-direction: column;
		flex: 1 1 auto;
		min-width: 0;
	}

	&__header {
		display: flex;
		align-items: baseline;
		justify-content: space-between;
		gap: calc(2 * var(--default-grid-baseline));
	}

	&__title {
		overflow: hidden;
		font-weight: bold;
		text-overflow: ellipsis;
		white-space: nowrap;
	}

	&__time {
		flex: 0 0 auto;
		color: var(--color-text-maxcontrast);
		font-size: var(--font-size-small);
	}

	&__excerpt {
		display: -webkit-box;
		overflow: hidden;
		color: var(--color-text-maxcontrast);
		-webkit-line-clamp: 2;
		-webkit-box-orient: vertical;
	}
}
</style>
