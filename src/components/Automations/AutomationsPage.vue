<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcAppContent class="automations">
		<div class="automations__content">
			<div class="automations__header">
				<h2 class="automations__title">
					{{ t('assistant', 'Automations') }}
				</h2>
				<NcButton v-if="!isEmpty" @click="$emit('create')">
					<template #icon>
						<PlusIcon :size="20" />
					</template>
					{{ t('assistant', 'New automation') }}
				</NcButton>
			</div>
			<div v-if="loading" class="automations__status">
				<NcLoadingIcon :size="30" />
				{{ t('assistant', 'Loading automations…') }}
			</div>
			<NcEmptyContent v-else-if="failed" :name="t('assistant', 'The automations could not be loaded')">
				<template #icon>
					<AlertCircleOutlineIcon />
				</template>
				<template #action>
					<NcButton @click="load">
						{{ t('assistant', 'Try again') }}
					</NcButton>
				</template>
			</NcEmptyContent>
			<NcEmptyContent v-else-if="isEmpty"
				:name="t('assistant', 'No automations yet')"
				:description="t('assistant', 'The Assistant can do things for you on a schedule, for example a short briefing every morning. Describe what you need in a conversation.')">
				<template #icon>
					<LightningBoltOutlineIcon />
				</template>
				<template #action>
					<NcButton variant="primary" @click="$emit('create')">
						{{ t('assistant', 'New automation') }}
					</NcButton>
				</template>
			</NcEmptyContent>
			<template v-else>
				<div class="automations__tabs" role="tablist" :aria-label="t('assistant', 'Automations')">
					<button v-for="item in tabs"
						:id="'automations-tab-' + item.id"
						:key="item.id"
						type="button"
						role="tab"
						class="automations__tab"
						:aria-selected="tab === item.id ? 'true' : 'false'"
						:aria-controls="'automations-panel-' + item.id"
						:tabindex="tab === item.id ? 0 : -1"
						@click="tab = item.id"
						@keydown.left.prevent="switchTab"
						@keydown.right.prevent="switchTab">
						{{ item.label }}
					</button>
				</div>
				<div v-show="tab === 'results'"
					id="automations-panel-results"
					role="tabpanel"
					aria-labelledby="automations-tab-results">
					<AutomationResults :sessions="sessions"
						:assignments="assignments"
						:get-title="getTitle"
						@open="$emit('open', $event)" />
				</div>
				<div v-show="tab === 'scheduled'"
					id="automations-panel-scheduled"
					role="tabpanel"
					aria-labelledby="automations-tab-scheduled"
					class="scheduled"
					:class="{ 'scheduled--picked': isPicked }">
					<ul class="scheduled__list" :aria-label="t('assistant', 'Scheduled')">
						<li v-for="item in items" :key="item.assignment.id">
							<button type="button"
								class="scheduled__item"
								:aria-current="item === selectedItem ? 'true' : undefined"
								@click="pick(item)">
								<span class="scheduled__text">
									<span class="scheduled__name">{{ getTitle(item.session) }}</span>
									<span class="scheduled__when">{{ describeSchedule(item.assignment) }}</span>
								</span>
								<RunStatus v-if="needsApproval(item.session)" status="approval" />
							</button>
						</li>
					</ul>
					<div class="scheduled__editor">
						<NcButton class="scheduled__back" variant="tertiary" @click="isPicked = false">
							<template #icon>
								<ArrowLeftIcon :size="20" />
							</template>
							{{ t('assistant', 'All scheduled automations') }}
						</NcButton>
						<!-- unsaved changes stay while another automation is open -->
						<KeepAlive>
							<AutomationEditor v-if="selectedItem"
								:key="selectedItem.assignment.id"
								:assignment="selectedItem.assignment"
								:title="getTitle(selectedItem.session)"
								:needs-approval="needsApproval(selectedItem.session)"
								:saving="savingIds.includes(selectedItem.assignment.id)"
								@open="$emit('open', selectedItem.session)"
								@save="saveChanges(selectedItem.assignment.id, $event)"
								@delete="itemToDelete = selectedItem" />
						</KeepAlive>
					</div>
				</div>
			</template>
		</div>
		<NcDialog v-if="itemToDelete !== null"
			:name="t('assistant', 'Delete automation')"
			:message="t('assistant', 'Are you sure you want to delete the automation &quot;{title}&quot;? It will stop running and its results will be deleted.', { title: getTitle(itemToDelete.session) }, undefined, { escape: false })"
			@closing="itemToDelete = null">
			<template #actions>
				<NcButton :disabled="deleting" @click="itemToDelete = null">
					{{ t('assistant', 'Cancel') }}
				</NcButton>
				<NcButton variant="error" :disabled="deleting" @click="deleteItem">
					{{ t('assistant', 'Delete') }}
				</NcButton>
			</template>
		</NcDialog>
	</NcAppContent>
</template>

<script>
import AlertCircleOutlineIcon from 'vue-material-design-icons/AlertCircleOutline.vue'
import ArrowLeftIcon from 'vue-material-design-icons/ArrowLeft.vue'
import LightningBoltOutlineIcon from 'vue-material-design-icons/LightningBoltOutline.vue'
import PlusIcon from 'vue-material-design-icons/Plus.vue'

import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'

import AutomationEditor from './AutomationEditor.vue'
import AutomationResults from './AutomationResults.vue'
import RunStatus from './RunStatus.vue'

import { showError, showSuccess } from '@nextcloud/dialogs'
import { automationsState, deleteAssignment, describeSchedule, fetchAssignments, fetchAutomationSessions, needsApproval, updateAssignment } from '../../automations.js'

export default {
	name: 'AutomationsPage',

	components: {
		AlertCircleOutlineIcon,
		ArrowLeftIcon,
		AutomationEditor,
		AutomationResults,
		LightningBoltOutlineIcon,
		NcAppContent,
		NcButton,
		NcDialog,
		NcEmptyContent,
		NcLoadingIcon,
		PlusIcon,
		RunStatus,
	},

	emits: [
		// start a conversation that sets up a new scheduled task
		'create',
		// show all results of one scheduled task, with its chat session
		'open',
	],

	data() {
		return {
			automationsState,
			assignments: [],
			loading: true,
			failed: false,
			deleting: false,
			savingIds: [],
			// counts the changes made here: a list requested before one of them is outdated
			changeSeq: 0,
			// only the latest refresh counts
			refreshId: 0,
			itemToDelete: null,
			tab: 'results',
			tabs: [
				{ id: 'results', label: t('assistant', 'Results') },
				{ id: 'scheduled', label: t('assistant', 'Scheduled') },
			],
			selectedId: null,
			// on narrow pages, the list or the picked entry is visible, not both
			isPicked: false,
		}
	},

	computed: {
		sessions() {
			return this.automationsState.sessions ?? []
		},
		isEmpty() {
			return !this.loading && !this.failed && this.items.length === 0
		},
		items() {
			return this.assignments
				.map(assignment => ({
					assignment,
					session: this.sessions.find(session => session.assignment_id === assignment.id),
				}))
				.filter(item => item.session !== undefined)
		},
		selectedItem() {
			return this.items.find(item => item.assignment.id === this.selectedId)
		},
	},

	watch: {
		// the first one stays open when the order changes
		items: {
			handler(items) {
				if (this.selectedItem === undefined) {
					this.selectedId = items[0]?.assignment.id ?? null
				}
			},
			immediate: true,
		},
		// they are fetched regularly, the last runs and the schedules may have changed as well
		'automationsState.sessions': function() {
			if (!this.loading) {
				this.refreshAssignments()
			}
		},
	},

	mounted() {
		this.load()
	},

	methods: {
		describeSchedule,
		needsApproval,

		async load() {
			this.loading = true
			this.failed = false
			try {
				const [assignments] = await Promise.all([fetchAssignments(), fetchAutomationSessions()])
				this.assignments = assignments
			} catch (error) {
				console.error('[assistant] could not load the scheduled tasks', error)
				this.failed = true
			} finally {
				this.loading = false
			}
		},

		async refreshAssignments() {
			const changeSeq = this.changeSeq
			const refreshId = ++this.refreshId
			try {
				const assignments = await fetchAssignments()
				if (changeSeq === this.changeSeq && refreshId === this.refreshId && !this.loading) {
					this.assignments = assignments
				}
			} catch (error) {
				// what is shown stays until the next refresh
				console.error('[assistant] could not refresh the scheduled tasks', error)
			}
		},

		getTitle(session) {
			return session.title?.trim() || t('assistant', 'Untitled automation')
		},

		switchTab() {
			this.tab = this.tab === 'results' ? 'scheduled' : 'results'
			this.$nextTick(() => document.getElementById('automations-tab-' + this.tab)?.focus())
		},

		pick(item) {
			this.selectedId = item.assignment.id
			this.isPicked = true
		},

		async saveChanges(id, changes) {
			this.savingIds = [...this.savingIds, id]
			try {
				const assignment = await updateAssignment(id, changes)
				this.changeSeq++
				this.assignments = this.assignments.map(a => a.id === id ? assignment : a)
				showSuccess(t('assistant', 'Changes saved'))
			} catch (error) {
				console.error('[assistant] could not save the scheduled task', error)
				showError(t('assistant', 'The changes could not be saved'))
			} finally {
				this.savingIds = this.savingIds.filter(savingId => savingId !== id)
			}
		},

		async deleteItem() {
			const { assignment, session } = this.itemToDelete
			this.deleting = true
			try {
				await deleteAssignment(assignment.id, session.id)
				this.changeSeq++
				this.assignments = this.assignments.filter(a => a.id !== assignment.id)
				this.isPicked = false
			} catch (error) {
				console.error('[assistant] could not delete the scheduled task', error)
				showError(t('assistant', 'The automation could not be deleted'))
			} finally {
				this.deleting = false
				this.itemToDelete = null
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.automations {
	&__content {
		box-sizing: border-box;
		width: 100%;
		max-width: 936px;
		margin: 0 auto;
		// leaves room for the button that opens the navigation
		padding: calc(var(--default-clickable-area) + var(--default-grid-baseline) * 3) calc(var(--default-grid-baseline) * 4) calc(var(--default-grid-baseline) * 6);
		container-type: inline-size;
	}

	&__header {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		justify-content: space-between;
		gap: calc(var(--default-grid-baseline) * 2);
	}

	&__title {
		margin: 0;
		font-size: 22px;
		line-height: 34px;
	}

	&__status {
		display: flex;
		align-items: center;
		justify-content: center;
		gap: calc(var(--default-grid-baseline) * 2);
		padding: calc(var(--default-grid-baseline) * 8);
	}

	&__tabs {
		display: flex;
		gap: var(--default-grid-baseline);
		margin-block: calc(var(--default-grid-baseline) * 2) calc(var(--default-grid-baseline) * 4);
		border-bottom: 1px solid var(--color-border-dark);
	}
}

.scheduled {
	display: flex;
	align-items: flex-start;
	gap: calc(var(--default-grid-baseline) * 5);

	&__list {
		display: flex;
		flex: 1 1 0;
		flex-direction: column;
		gap: var(--default-grid-baseline);
		min-width: 0;
	}

	&__editor {
		flex: 2 1 0;
		min-width: 0;
	}

	&__back {
		display: none;
		margin-bottom: calc(var(--default-grid-baseline) * 2);
	}

	&__text {
		display: flex;
		flex: 1 1 130px;
		flex-direction: column;
		min-width: 0;
	}

	&__name {
		overflow-wrap: anywhere;
	}

	&__when {
		color: var(--color-text-maxcontrast);
		font-size: var(--font-size-small, 13px);
		font-weight: normal;
	}
}

@container (max-width: 640px) {
	.scheduled--picked .scheduled__list,
	.scheduled:not(.scheduled--picked) .scheduled__editor {
		display: none;
	}

	.scheduled__back {
		display: flex;
	}
}

// more specific than the global button styles of the server
.automations .automations__tabs button.automations__tab {
	min-height: 44px;
	margin: 0;
	padding: 0 calc(var(--default-grid-baseline) * 4);
	border: 0;
	border-radius: var(--border-radius-element) var(--border-radius-element) 0 0;
	background: none;
	color: var(--color-text-maxcontrast);
	font-weight: 500;
	cursor: pointer;

	&:hover {
		background-color: var(--color-background-hover);
	}

	&[aria-selected='true'] {
		box-shadow: inset 0 -3px 0 var(--color-primary-element);
		color: var(--color-main-text);
		font-weight: bold;
	}

	&:focus-visible {
		outline: 2px solid var(--color-main-text);
		outline-offset: -2px;
	}
}

.automations .scheduled__list button.scheduled__item {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 0 calc(var(--default-grid-baseline) * 2);
	width: 100%;
	min-height: 52px;
	margin: 0;
	padding: calc(var(--default-grid-baseline) * 1.5) calc(var(--default-grid-baseline) * 3);
	border: 0;
	border-radius: var(--border-radius-element);
	background: none;
	color: var(--color-main-text);
	font-weight: 500;
	text-align: start;
	white-space: normal;
	cursor: pointer;

	&:hover {
		background-color: var(--color-background-hover);
	}

	&[aria-current='true'] {
		background-color: var(--color-primary-element-light);
		box-shadow: inset 4px 0 0 var(--color-primary-element);
		color: var(--color-primary-element-light-text);
	}

	&:focus-visible {
		outline: 2px solid var(--color-main-text);
	}
}
</style>
