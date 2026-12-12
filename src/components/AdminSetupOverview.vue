<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="setup-overview">
		<h4>{{ t('assistant', 'Setup overview') }}</h4>
		<p class="setup-overview__hint">
			{{ n('assistant', '{ready} of {total} feature is ready. Features need an app that provides the AI task they use; "Test" runs a short real task with the configured provider.', '{ready} of {total} features are ready. Features need an app that provides the AI task they use; "Test" runs a short real task with the configured provider.', features.length, { ready: readyCount, total: features.length }) }}
		</p>
		<table class="setup-overview__table">
			<thead>
				<tr>
					<th scope="col">
						{{ t('assistant', 'Feature') }}
					</th>
					<th scope="col">
						{{ t('assistant', 'Status') }}
					</th>
					<th scope="col">
						{{ t('assistant', 'Provider') }}
					</th>
					<th scope="col">
						<span class="hidden-visually">{{ t('assistant', 'Test') }}</span>
					</th>
				</tr>
			</thead>
			<tbody>
				<template v-for="feature in features" :key="feature.id">
					<tr :class="{ 'setup-overview__row--with-result': tests[feature.taskTypeId] }">
						<th scope="row">
							{{ getFeatureLabel(feature.id) }}
						</th>
						<td>
							<span class="feature-status" :class="'feature-status--' + feature.status">
								<NcIconSvgWrapper :svg="statusIcons[feature.status]" :size="20" />
								<span>{{ statusLabels[feature.status] }}</span>
							</span>
						</td>
						<td>
							<template v-if="feature.status === 'no_provider'">
								<span v-if="feature.requires" class="setup-overview__secondary">
									{{ t('assistant', 'Needs "{feature}" to work.', { feature: getFeatureLabel(feature.requires) }) }}
								</span>
								<span class="setup-overview__secondary">
									{{ t('assistant', 'Install one of these apps:') }}
								</span>
								<ul class="setup-overview__apps">
									<li v-for="app in feature.recommendedApps" :key="app.id">
										<a :href="getAppStoreUrl(app.id)"
											class="setup-overview__link"
											target="_blank"
											rel="noopener noreferrer">
											{{ app.name }}
											<NcIconSvgWrapper :svg="openInNewIcon" :size="16" />
										</a>
									</li>
								</ul>
							</template>
							<template v-else>
								{{ feature.provider }}
								<span v-if="feature.status === 'disabled'" class="setup-overview__secondary">
									{{ t('assistant', 'This task type is turned off in the task processing settings above.') }}
								</span>
							</template>
						</td>
						<td class="setup-overview__action">
							<NcButton v-if="feature.status === 'ready' && feature.testable"
								variant="secondary"
								:disabled="tests[feature.taskTypeId]?.state === 'running'"
								:aria-label="t('assistant', 'Test {feature}', { feature: getFeatureLabel(feature.id) })"
								@click="runTest(feature)">
								<template #icon>
									<NcLoadingIcon v-if="tests[feature.taskTypeId]?.state === 'running'" :size="20" />
									<NcIconSvgWrapper v-else :svg="playIcon" :size="20" />
								</template>
								{{ t('assistant', 'Test') }}
							</NcButton>
						</td>
					</tr>
					<tr v-if="tests[feature.taskTypeId]" class="setup-overview__result-row">
						<td colspan="4">
							<div class="test-result"
								:class="'test-result--' + tests[feature.taskTypeId].state"
								aria-live="polite">
								<template v-if="tests[feature.taskTypeId].state === 'running'">
									{{ t('assistant', 'Testing …') }}
								</template>
								<template v-else-if="tests[feature.taskTypeId].state === 'success'">
									<NcIconSvgWrapper :svg="statusIcons.ready" :size="20" />
									<span>
										<strong>{{ t('assistant', 'Worked in {seconds} s', { seconds: formatSeconds(tests[feature.taskTypeId].milliseconds) }) }}</strong>
										<span v-if="tests[feature.taskTypeId].text" class="test-result__output">
											{{ tests[feature.taskTypeId].text }}
										</span>
										<span v-else-if="tests[feature.taskTypeId].files > 0" class="test-result__output">
											{{ n('assistant', '{count} file generated', '{count} files generated', tests[feature.taskTypeId].files, { count: tests[feature.taskTypeId].files }) }}
										</span>
									</span>
								</template>
								<template v-else-if="tests[feature.taskTypeId].state === 'error'">
									<NcIconSvgWrapper :svg="statusIcons.no_provider" :size="20" />
									<span>
										<strong>{{ t('assistant', 'Failed after {seconds} s', { seconds: formatSeconds(tests[feature.taskTypeId].milliseconds) }) }}</strong>
										<span class="test-result__output">{{ tests[feature.taskTypeId].error || t('assistant', 'The provider did not give a reason.') }}</span>
									</span>
								</template>
								<template v-else-if="tests[feature.taskTypeId].state === 'timeout'">
									<NcIconSvgWrapper :svg="warningIcon" :size="20" />
									<span>
										<strong>{{ t('assistant', 'No answer after {seconds} s', { seconds: timeoutSeconds }) }}</strong>
										<span v-if="tests[feature.taskTypeId].lastStatus === 'scheduled'" class="test-result__output">
											{{ t('assistant', 'No provider picked up the task. Make sure that background workers for AI tasks are running.') }}
											<a :href="pickupSpeedDocUrl"
												class="setup-overview__link"
												target="_blank"
												rel="noopener noreferrer">
												{{ t('assistant', 'Improve AI task pickup speed') }}
												<NcIconSvgWrapper :svg="openInNewIcon" :size="16" />
											</a>
										</span>
										<span v-else class="test-result__output">
											{{ t('assistant', 'The provider was still working on the task. It may be overloaded or too slow for interactive use.') }}
										</span>
									</span>
								</template>
								<template v-else-if="tests[feature.taskTypeId].state === 'gone'">
									<NcIconSvgWrapper :svg="warningIcon" :size="20" />
									<span>
										<strong>{{ t('assistant', 'The test was cancelled, or its result was already reported elsewhere.') }}</strong>
									</span>
								</template>
							</div>
						</td>
					</tr>
				</template>
			</tbody>
		</table>
	</div>
</template>

<script>
import BlockSymbol from '@material-symbols/svg-700/outlined/block.svg?raw'
import CheckCircleSymbol from '@material-symbols/svg-700/outlined/check_circle.svg?raw'
import ErrorSymbol from '@material-symbols/svg-700/outlined/error.svg?raw'
import OpenInNewSymbol from '@material-symbols/svg-700/outlined/open_in_new.svg?raw'
import PlayArrowSymbol from '@material-symbols/svg-700/outlined/play_arrow.svg?raw'
import WarningSymbol from '@material-symbols/svg-700/outlined/warning.svg?raw'

import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'

import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'

const TIMEOUT_SECONDS = 60
const POLL_INTERVAL_MS = 1000

export default {
	name: 'AdminSetupOverview',

	components: {
		NcButton,
		NcIconSvgWrapper,
		NcLoadingIcon,
	},

	props: {
		/**
		 * The assistant features with their status, see SetupOverviewService::getFeatures()
		 */
		features: {
			type: Array,
			required: true,
		},
	},

	data() {
		return {
			// test state per task type: { state, milliseconds, text, files, error, lastStatus, taskId }
			tests: {},
			timeoutSeconds: TIMEOUT_SECONDS,
			statusIcons: {
				ready: CheckCircleSymbol,
				no_provider: ErrorSymbol,
				disabled: BlockSymbol,
			},
			statusLabels: {
				ready: t('assistant', 'Ready'),
				no_provider: t('assistant', 'No provider'),
				disabled: t('assistant', 'Disabled'),
			},
			openInNewIcon: OpenInNewSymbol,
			playIcon: PlayArrowSymbol,
			warningIcon: WarningSymbol,
			pickupSpeedDocUrl: 'https://docs.nextcloud.com/server/latest/admin_manual/ai/overview.html#improve-ai-task-pickup-speed',
			unmounted: false,
		}
	},

	computed: {
		readyCount() {
			return this.features.filter(feature => feature.status === 'ready').length
		},
	},

	beforeUnmount() {
		this.unmounted = true
		for (const test of Object.values(this.tests)) {
			if (test.state === 'running' && test.taskId) {
				this.cancelTest(test.taskId)
			}
		}
	},

	methods: {
		getFeatureLabel(id) {
			switch (id) {
				case 'chat':
					return t('assistant', 'Chat with AI')
				case 'agent':
					return t('assistant', 'Actions in chat (Context Agent)')
				case 'text':
					return t('assistant', 'Text generation')
				case 'summary':
					return t('assistant', 'Summaries')
				case 'translate':
					return t('assistant', 'Translation')
				case 'image':
					return t('assistant', 'Image generation')
				case 'sticker':
					return t('assistant', 'Sticker generation')
				case 'transcription':
					return t('assistant', 'Audio transcription')
				case 'context_chat':
					return t('assistant', 'Questions about documents (Context Chat)')
				default:
					return id
			}
		},
		getAppStoreUrl(appId) {
			return 'https://apps.nextcloud.com/apps/' + encodeURIComponent(appId)
		},
		formatSeconds(milliseconds) {
			return (milliseconds / 1000).toLocaleString(undefined, { minimumFractionDigits: 1, maximumFractionDigits: 1 })
		},
		async runTest(feature) {
			const taskTypeId = feature.taskTypeId
			const start = Date.now()
			this.tests[taskTypeId] = { state: 'running' }
			let taskId
			try {
				const response = await axios.post(generateUrl('/apps/assistant/admin/setup/tests'), { taskTypeId })
				taskId = response.data.taskId
				this.tests[taskTypeId].taskId = taskId
			} catch (error) {
				console.error('Failed to start the test of ' + taskTypeId, error)
				this.tests[taskTypeId] = {
					state: 'error',
					milliseconds: Date.now() - start,
					error: this.getResponseError(error),
				}
				return
			}

			let lastStatus = 'scheduled'
			while (!this.unmounted && Date.now() - start < TIMEOUT_SECONDS * 1000) {
				await new Promise(resolve => setTimeout(resolve, POLL_INTERVAL_MS))
				try {
					const response = await axios.get(generateUrl('/apps/assistant/admin/setup/tests/{taskId}', { taskId }))
					const result = response.data
					lastStatus = result.status
					if (result.status === 'successful') {
						this.tests[taskTypeId] = { state: 'success', milliseconds: Date.now() - start, text: result.text, files: result.files }
						return
					}
					if (result.status === 'failed' || result.status === 'cancelled') {
						this.tests[taskTypeId] = { state: 'error', milliseconds: Date.now() - start, error: result.error }
						return
					}
				} catch (error) {
					if (error.response?.status === 404) {
						// the test was reported and deleted in another view, or cancelled
						this.tests[taskTypeId] = { state: 'gone', milliseconds: Date.now() - start }
						return
					}
					console.error('Failed to get the test result of ' + taskTypeId, error)
					this.tests[taskTypeId] = { state: 'error', milliseconds: Date.now() - start, error: this.getResponseError(error) }
					return
				}
			}
			if (this.unmounted) {
				return
			}
			this.cancelTest(taskId)
			this.tests[taskTypeId] = { state: 'timeout', lastStatus }
		},
		cancelTest(taskId) {
			axios.delete(generateUrl('/apps/assistant/admin/setup/tests/{taskId}', { taskId }))
				.catch(error => console.error('Failed to cancel the test task', error))
		},
		/**
		 * The server-provided error of a failed request, or a generic message when
		 * the response has no JSON error body, e.g. an HTML error page or no response
		 */
		getResponseError(error) {
			const data = error.response?.data
			if (data && typeof data === 'object' && typeof data.error === 'string') {
				return data.error
			}
			if (!data || typeof data !== 'object') {
				return t('assistant', 'The request to the server failed.')
			}
			return null
		},
	},
}
</script>

<style scoped lang="scss">
.setup-overview {
	margin-bottom: calc(var(--default-grid-baseline) * 4);

	&__hint,
	&__secondary {
		color: var(--color-text-maxcontrast);
	}

	&__secondary {
		display: block;
		font-size: var(--font-size-small);
	}

	&__table {
		width: 100%;
		margin-top: calc(var(--default-grid-baseline) * 2);
		border-collapse: collapse;

		th,
		td {
			padding: calc(var(--default-grid-baseline) * 2);
			text-align: start;
			vertical-align: top;
			white-space: normal;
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

	&__row--with-result > * {
		border-bottom: none !important;
	}

	&__result-row td {
		padding-top: 0 !important;
		padding-inline-start: 0 !important;
	}

	&__apps {
		display: flex;
		flex-wrap: wrap;
		gap: 0 calc(var(--default-grid-baseline) * 4);
		margin: 0;
		padding: 0;
		list-style: none;
	}

	&__link {
		display: inline-flex;
		align-items: center;
		gap: var(--default-grid-baseline);
		text-decoration: underline;
	}

	&__action {
		text-align: end !important;
		// the button brings its own spacing
		padding-block: var(--default-grid-baseline) !important;
		vertical-align: middle !important;

		// keep the button label on the row's text line
		:deep(.button-vue) {
			vertical-align: baseline;
		}
	}
}

.feature-status {
	display: inline-flex;
	align-items: center;
	gap: var(--default-grid-baseline);
	font-weight: bold;
	white-space: nowrap;

	// the wrapper has a min-height that would center the text in a 34px box,
	// ~5px below the row's text line
	:deep(.icon-vue) {
		min-height: 0;
	}

	&--ready {
		color: var(--color-success-text);
	}

	&--no_provider {
		color: var(--color-error-text);
	}

	&--disabled {
		color: var(--color-text-maxcontrast);
	}
}

.test-result {
	display: flex;
	align-items: flex-start;
	gap: calc(var(--default-grid-baseline) * 2);
	padding: calc(var(--default-grid-baseline) * 2);
	border-radius: var(--border-radius-container);
	background-color: var(--color-background-hover);

	&--running {
		color: var(--color-text-maxcontrast);
	}

	&--success > :first-child {
		color: var(--color-success-text);
	}

	&--error > :first-child {
		color: var(--color-error-text);
	}

	&--gone > :first-child {
		color: var(--color-text-maxcontrast);
	}

	&--timeout > :first-child {
		color: var(--color-warning-text);
	}

	&__output {
		display: block;
		overflow-wrap: anywhere;
		white-space: pre-wrap;
	}
}
</style>
