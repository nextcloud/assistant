<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="results">
		<div v-if="loading" class="results__status">
			<NcLoadingIcon :size="30" />
			{{ t('assistant', 'Loading results…') }}
		</div>
		<NcEmptyContent v-else-if="failed" :name="t('assistant', 'The results could not be loaded')">
			<template #icon>
				<AlertCircleOutlineIcon />
			</template>
			<template #action>
				<NcButton @click="load">
					{{ t('assistant', 'Try again') }}
				</NcButton>
			</template>
		</NcEmptyContent>
		<NcEmptyContent v-else-if="visibleRuns.length === 0 && !incomplete"
			:name="t('assistant', 'No results yet')"
			:description="t('assistant', 'Results appear here after the first scheduled run.')">
			<template #icon>
				<TimerOutlineIcon />
			</template>
		</NcEmptyContent>
		<template v-else>
			<NcNoteCard v-if="incomplete" type="warning" class="results__incomplete">
				{{ t('assistant', 'Some results could not be loaded.') }}
				<NcButton @click="load">
					{{ t('assistant', 'Try again') }}
				</NcButton>
			</NcNoteCard>
			<ul class="results__list" :aria-label="t('assistant', 'Results')">
				<li v-for="run in visibleRuns" :key="run.id" class="run">
					<div class="run__header">
						<h3 class="run__title">
							<button type="button"
								class="run__open"
								:title="t('assistant', 'Show all results of this automation')"
								@click="$emit('open', run.session)">
								{{ getTitle(run.session) }}
							</button>
						</h3>
						<RunStatus :status="run.status" />
						<span class="run__time">{{ formatRunTime(run.timestamp) }}</span>
					</div>
					<div v-if="run.content !== ''"
						:id="'run-content-' + run.id"
						class="run__content"
						:class="{ 'run__content--short': isLong(run) && !expandedIds.includes(run.id) }">
						<NcRichText :text="run.content"
							:references="noReferences"
							use-markdown />
					</div>
					<p v-else class="run__content">
						{{ getFallbackText(run) }}
					</p>
					<div v-if="isLong(run) || run.status === 'approval' || canRetry(run)" class="run__actions">
						<NcButton v-if="run.status === 'approval'"
							variant="primary"
							:aria-label="t('assistant', 'Review {title}', { title: getTitle(run.session) })"
							@click="$emit('open', run.session)">
							{{ t('assistant', 'Review') }}
						</NcButton>
						<NcButton v-if="canRetry(run)"
							:aria-label="t('assistant', 'Run {title} again', { title: getTitle(run.session) })"
							:disabled="retryingIds.includes(run.id)"
							@click="retry(run)">
							<template #icon>
								<NcLoadingIcon v-if="retryingIds.includes(run.id)" :size="20" />
								<RefreshIcon v-else :size="20" />
							</template>
							{{ t('assistant', 'Run again') }}
						</NcButton>
						<NcButton v-if="isLong(run)"
							variant="tertiary"
							:aria-expanded="expandedIds.includes(run.id) ? 'true' : 'false'"
							:aria-controls="'run-content-' + run.id"
							@click="toggleExpanded(run)">
							{{ expandedIds.includes(run.id) ? t('assistant', 'Show less') : t('assistant', 'Show more') }}
						</NcButton>
					</div>
				</li>
			</ul>
			<NcButton v-if="hasMore"
				class="results__more"
				variant="tertiary"
				:disabled="loadingMore"
				@click="loadMore">
				<template v-if="loadingMore" #icon>
					<NcLoadingIcon :size="20" />
				</template>
				{{ t('assistant', 'Load more') }}
			</NcButton>
		</template>
	</div>
</template>

<script>
import AlertCircleOutlineIcon from 'vue-material-design-icons/AlertCircleOutline.vue'
import RefreshIcon from 'vue-material-design-icons/Refresh.vue'
import TimerOutlineIcon from 'vue-material-design-icons/TimerOutline.vue'

import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { NcRichText } from '@nextcloud/vue/components/NcRichText'

import RunStatus from './RunStatus.vue'

import { showError } from '@nextcloud/dialogs'
import { formatRunTime, needsApproval, retryLastRun, RUN_STATUS, RunLoader } from '../../automations.js'

const RUNS_PER_PAGE = 20
const PARALLEL_REQUESTS = 4

export default {
	name: 'AutomationResults',

	components: {
		AlertCircleOutlineIcon,
		NcButton,
		NcEmptyContent,
		NcLoadingIcon,
		NcNoteCard,
		NcRichText,
		RefreshIcon,
		RunStatus,
		TimerOutlineIcon,
	},

	props: {
		/** The chat sessions of the scheduled tasks */
		sessions: {
			type: Array,
			required: true,
		},
		assignments: {
			type: Array,
			required: true,
		},
		getTitle: {
			type: Function,
			required: true,
		},
	},

	emits: [
		'open',
	],

	data() {
		return {
			loaders: [],
			loading: true,
			loadingMore: false,
			// nothing could be loaded
			failed: false,
			// the results of some automations are missing or outdated
			incomplete: false,
			visibleCount: RUNS_PER_PAGE,
			expandedIds: [],
			retryingIds: [],
			// an empty list keeps NcRichText from looking up every link
			noReferences: [],
		}
	},

	computed: {
		// changes when a run was started, a run that fails does not change its session
		lastRunTimes() {
			return this.assignments.map(assignment => assignment.last_run_at).join()
		},
		// Loaded runs in the right order. Older ones of one automation can only be shown
		// once the others are loaded up to the same time.
		sortedRuns() {
			const runsPerLoader = this.loaders.map(loader => ({ loader, runs: loader.runs }))
			const loadedUntil = Math.max(0, ...runsPerLoader
				.filter(({ loader }) => !loader.allLoaded)
				.map(({ runs }) => runs.at(-1)?.timestamp ?? Infinity))
			return runsPerLoader
				.flatMap(({ runs }) => runs)
				.filter(run => run.timestamp >= loadedUntil || run.status === RUN_STATUS.approval)
				// what waits for the user comes first, however old it is
				.sort((a, b) => (b.status === RUN_STATUS.approval) - (a.status === RUN_STATUS.approval)
					|| b.timestamp - a.timestamp)
		},
		visibleRuns() {
			return this.sortedRuns.slice(0, this.visibleCount)
		},
		hasMore() {
			return this.sortedRuns.length > this.visibleCount || this.loaders.some(loader => !loader.allLoaded)
		},
	},

	watch: {
		sessions(sessions, oldSessions) {
			// they are fetched regularly, one request per automation is only worth it if there may be news
			if (JSON.stringify(sessions) !== JSON.stringify(oldSessions)
				|| this.failed || this.incomplete
				|| this.sortedRuns.some(run => run.status === RUN_STATUS.running)) {
				this.load()
			}
		},
		lastRunTimes() {
			this.load()
		},
	},

	created() {
		// not reactive, only the latest load may change what is shown
		this.loadId = 0
	},

	mounted() {
		this.load()
	},

	methods: {
		formatRunTime,

		async load() {
			const loadId = ++this.loadId
			// keeps what is shown while the results are updated
			this.loading = this.loaders.length === 0
			const loaders = this.sessions.map(session => new RunLoader(session))
			const failedLoaders = await this.loadAll(loaders)
			if (loadId !== this.loadId) {
				return
			}
			// one failed request must not hide the other results, nor the ones loaded before
			this.loaders = loaders
				.map(loader => failedLoaders.includes(loader)
					? this.loaders.find(oldLoader => oldLoader.session.id === loader.session.id)
					: loader)
				.filter(loader => loader !== undefined)
			this.failed = this.loaders.length === 0 && failedLoaders.length > 0
			const isPageFilled = await this.fillPage()
			if (loadId !== this.loadId) {
				return
			}
			this.incomplete = failedLoaders.length > 0 || !isPageFilled
			this.loading = false
		},

		/**
		 * @param {RunLoader[]} loaders the loaders that should load their next page
		 * @return {Promise<RunLoader[]>} the ones that could not load it
		 */
		async loadAll(loaders) {
			const queue = [...loaders]
			const failedLoaders = []
			await Promise.all(Array.from({ length: PARALLEL_REQUESTS }, async () => {
				while (queue.length > 0) {
					const loader = queue.shift()
					try {
						await loader.loadMore()
					} catch (error) {
						console.error('[assistant] could not load the results of a scheduled task', error)
						failedLoaders.push(loader)
					}
				}
			}))
			return failedLoaders
		},

		/**
		 * Load older messages until there are enough runs to show
		 *
		 * @return {Promise<boolean>} false if a request failed
		 */
		async fillPage() {
			// a run with many messages is only known once its start is loaded, one that waits for the user must not be missing
			const isMissing = (loader) => !loader.allLoaded && loader.runs.length === 0 && needsApproval(loader.session)
			while (this.loaders.some(isMissing)
				|| (this.sortedRuns.length < this.visibleCount && this.loaders.some(loader => !loader.allLoaded))) {
				// the ones that are loaded the least far back
				const unfinished = this.loaders.filter(loader => !loader.allLoaded)
				const oldest = (loader) => loader.runs.at(-1)?.timestamp ?? Infinity
				const newest = Math.max(...unfinished.map(oldest))
				const failedLoaders = await this.loadAll(unfinished.filter(loader => oldest(loader) === newest))
				if (failedLoaders.length > 0) {
					return false
				}
			}
			return true
		},

		async loadMore() {
			this.loadingMore = true
			this.visibleCount += RUNS_PER_PAGE
			if (!await this.fillPage()) {
				showError(t('assistant', 'The results could not be loaded'))
			}
			this.loadingMore = false
		},

		isLong(run) {
			return run.content.length > 600 || run.content.split('\n').length > 8
		},

		toggleExpanded(run) {
			this.expandedIds = this.expandedIds.includes(run.id)
				? this.expandedIds.filter(id => id !== run.id)
				: [...this.expandedIds, run.id]
		},

		getFallbackText(run) {
			return {
				[RUN_STATUS.approval]: t('assistant', 'The Assistant needs your approval before it continues.'),
				[RUN_STATUS.running]: t('assistant', 'The Assistant is working on it.'),
				[RUN_STATUS.failed]: t('assistant', 'There is no result for this run.'),
				[RUN_STATUS.done]: t('assistant', 'Finished without a text.'),
			}[run.status]
		},

		canRetry(run) {
			return run.isLast && run.status === RUN_STATUS.failed
		},

		async retry(run) {
			this.retryingIds = [...this.retryingIds, run.id]
			try {
				const assignment = this.assignments.find(assignment => assignment.id === run.session.assignment_id)
				await retryLastRun(run, assignment?.prompt ?? run.prompt)
				await this.load()
			} catch (error) {
				console.error('[assistant] could not run the scheduled task again', error)
				showError(t('assistant', 'The automation could not be started again'))
			} finally {
				this.retryingIds = this.retryingIds.filter(id => id !== run.id)
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.results {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 3);
	width: 100%;
	max-width: 728px;
	margin-inline: auto;

	&__status {
		display: flex;
		align-items: center;
		justify-content: center;
		gap: calc(var(--default-grid-baseline) * 2);
		padding: calc(var(--default-grid-baseline) * 8);
	}

	&__list {
		display: flex;
		flex-direction: column;
		gap: calc(var(--default-grid-baseline) * 3);
	}

	&__more {
		align-self: center;
	}
}

.run {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 2);
	padding: calc(var(--default-grid-baseline) * 3) calc(var(--default-grid-baseline) * 4);
	border: 1px solid var(--color-border-dark);
	border-radius: var(--border-radius-container);

	&__header {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: var(--default-grid-baseline) calc(var(--default-grid-baseline) * 3);
	}

	&__title {
		flex: 1 1 auto;
		min-width: 0;
		margin: 0;
		font-size: var(--default-font-size);
		line-height: var(--default-line-height);
	}

	&__time {
		color: var(--color-text-maxcontrast);
		font-size: var(--font-size-small, 13px);
	}

	&__content {
		margin: 0;
		overflow-wrap: anywhere;

		&--short {
			max-height: 180px;
			overflow: hidden;
			mask-image: linear-gradient(to bottom, #000 70%, transparent);
		}
	}

	&__actions {
		display: flex;
		flex-wrap: wrap;
		gap: calc(var(--default-grid-baseline) * 2);
	}
}

// more specific than the global button styles of the server
.run .run__title button.run__open {
	min-height: 0;
	margin: 0;
	padding: 0;
	border: 0;
	border-radius: var(--border-radius-small);
	background: none;
	color: var(--color-main-text);
	font-size: inherit;
	font-weight: bold;
	text-align: start;
	white-space: normal;
	cursor: pointer;

	&:hover {
		text-decoration: underline;
	}

	&:focus-visible {
		outline: 2px solid var(--color-main-text);
		outline-offset: 2px;
	}
}
</style>
