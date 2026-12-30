<!--
  - SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcContent app-name="assistant">
		<NcAppContent>
			<div class="assistant-wrapper">
				<AssistantTextProcessingForm
					class="form"
					:selected-task-id="task.id"
					:inputs="task.input"
					:outputs="task.output"
					:selected-task-type-id="task.type"
					:loading="loading"
					:show-sync-task-running="showSyncTaskRunning"
					:task-position="taskPosition"
					:short-input="shortInput"
					:task-status="task.status"
					:scheduled-at="task.scheduledAt"
					:progress="progress"
					:expected-runtime="expectedRuntime"
					:started-at="startedAt"
					:completion-expected-at="completionExpectedAt"
					:is-notify-enabled="isNotifyEnabled"
					@sync-submit="onSyncSubmit"
					@try-again="onTryAgain"
					@load-task="onLoadTask"
					@new-task="onNewTask"
					@background-notify="onBackgroundNotify"
					@cancel-task="onCancel" />
			</div>
		</NcAppContent>
	</NcContent>
</template>

<script>
import NcContent from '@nextcloud/vue/components/NcContent'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'

import AssistantTextProcessingForm from '../components/AssistantTextProcessingForm.vue'

import { showError } from '@nextcloud/dialogs'
import { emit } from '@nextcloud/event-bus'
import { loadState } from '@nextcloud/initial-state'
import { listen } from '@nextcloud/notify_push'
import {
	cancelScheduling,
	cancelTask,
	cancelTaskPolling,
	cancelTaskPositionPolling,
	getTask,
	pollTask,
	pollTaskPosition,
	scheduleTask,
	setNotifyReady,
	TaskPollCancelledError,
} from '../assistant.js'
import { TASK_STATUS_STRING } from '../constants.js'

export default {
	name: 'AssistantPage',

	components: {
		AssistantTextProcessingForm,
		NcContent,
		NcAppContent,
	},

	props: {
	},

	data() {
		return {
			task: loadState('assistant', 'task'),
			showSyncTaskRunning: false,
			taskPosition: null,
			progress: null,
			loading: false,
			isNotifyEnabled: false,
			isListeningTo: {},
			isUnmounted: false,
		}
	},

	computed: {
		shortInput() {
			const input = this.task.input.input ?? this.task.input.sourceMaterial ?? ''
			if (typeof input === 'string') {
				if (input.length <= 200) {
					return input
				}
				return input.slice(0, 200) + '…'
			}
			return ''
		},
		expectedRuntime() {
			const expected = this.task.completionExpectedAt
			const scheduled = this.task.scheduledAt
			return (expected && scheduled) ? (expected - scheduled) : null
		},
		startedAt() {
			return this?.task?.startedAt
		},
		completionExpectedAt() {
			return this?.task?.completionExpectedAt
		},
	},

	beforeUnmount() {
		// @nextcloud/notify_push provides no way to unregister a listener: the push
		// handlers below become no-ops instead of touching a dead component
		this.isUnmounted = true
	},

	mounted() {
		console.debug('[assistant] task', this.task)
		// opened while the task still runs, e.g. from the "Open result" link right after it was scheduled
		if ([TASK_STATUS_STRING.scheduled, TASK_STATUS_STRING.running].includes(this.task.status)) {
			this.onLoadTask(this.task)
		}
	},

	methods: {
		onBackgroundNotify(enable) {
			if (this.task?.id) {
				setNotifyReady(this.task.id, enable).then(res => {
					this.isNotifyEnabled = enable
				})
			}
		},
		onCancel() {
			cancelScheduling()
			cancelTaskPolling()
			cancelTaskPositionPolling()
			if (this.task?.id) {
				setNotifyReady(this.task.id, false)
				cancelTask(this.task.id).then(res => {
					this.loading = false
					this.showSyncTaskRunning = false
					this.taskPosition = null
					this.task.id = null
					this.task.output = null
					this.task.status = null
				})
			} else {
				// if we ever end up in this state, this helps to recover
				this.loading = false
				this.showSyncTaskRunning = false
				this.taskPosition = null
				this.task.id = null
				this.task.output = null
				this.task.status = null
			}
		},
		listenToTaskNotifications(pushTaskId) {
			if (this.isListeningTo[pushTaskId]) {
				return true
			}
			// attempt to listen to push notifications to get the intermediate output
			const pushChannel = 'taskprocessing:task_id_' + pushTaskId
			const hasPush = listen(pushChannel, (type, body) => {
				if (this.isUnmounted) {
					return
				}
				if (pushTaskId === this.task.id) {
					console.debug('[assistant] received push notification', type, body)
					this.task.output = body ?? null
				} else {
					console.debug('[assistant] ignoring push notification for task', pushTaskId, 'the selected one is', this.task.id)
				}
			})
			if (hasPush) {
				this.isListeningTo[pushTaskId] = true
			}
			return hasPush
		},
		syncSubmit(inputs, taskTypeId, newTaskIdentifier = '') {
			cancelScheduling()
			this.loading = true
			this.showSyncTaskRunning = true
			this.taskPosition = null
			this.isNotifyEnabled = false
			this.progress = null
			this.task.completionExpectedAt = null
			this.task.startedAt = null
			this.task.scheduledAt = null
			this.task.input = inputs
			this.task.output = null
			this.task.type = taskTypeId
			const controller = new AbortController()
			window.assistantSchedulingAbortController = controller
			scheduleTask('assistant', this.task.identifier, taskTypeId, inputs, controller.signal)
				.then((response) => {
					if (window.assistantSchedulingAbortController !== controller) {
						return
					}
					cancelScheduling()
					console.debug('Assistant SYNC result', response.data?.ocs?.data)
					const task = response.data?.ocs?.data?.task
					this.task.id = task.id
					this.task.completionExpectedAt = task.completionExpectedAt
					this.task.startedAt = task.startedAt
					this.task.scheduledAt = task.scheduledAt

					const hasPush = this.listenToTaskNotifications(task.id)
					console.debug('[assistant] HAS PUSH', hasPush)

					pollTaskPosition(task.id, this).then(() => {
						console.debug('[assistant] pollTaskPosition finished', task.id)
					}).catch(error => {
						if (error instanceof TaskPollCancelledError) {
							return
						}
						console.debug('[assistant] pollPosition error', task.id, error.message)
					})
					pollTask(task.id, this, !hasPush, this.updateTask).then(finishedTask => {
						if (finishedTask.status === TASK_STATUS_STRING.successful) {
							this.task.output = finishedTask?.output
						} else if (finishedTask.status === TASK_STATUS_STRING.failed) {
							showError(t('assistant', 'Your task with ID {id} has failed', { id: finishedTask.id }))
							console.error('[assistant] Task failed', finishedTask)
							this.task.output = null
						}
						this.loading = false
						this.showSyncTaskRunning = false
						this.taskPosition = null
						// the position polling would stop on the next request but why not stopping it right now
						cancelTaskPositionPolling()
						emit('assistant:task:updated', finishedTask)
					}).catch(error => {
						if (error instanceof TaskPollCancelledError) {
							return
						}
						console.debug('[assistant] poll error', error)
						this.taskPosition = null
						cancelTaskPositionPolling()
						if (error.message === 'task-not-found') {
							this.loading = false
							this.showSyncTaskRunning = false
							this.isNotifyEnabled = false
							this.task.status = TASK_STATUS_STRING.unknown
							this.task.output = null
							this.task.id = null
							showError(t('assistant', 'The current Assistant task could not be found'))
						}
					})
				})
				.catch(error => {
					if (controller.signal.aborted) {
						return
					}
					if (window.assistantSchedulingAbortController === controller) {
						cancelScheduling()
					}
					this.loading = false
					this.showSyncTaskRunning = false
					this.taskPosition = null
					console.error('Assistant scheduling error', error?.response?.data?.ocs?.data?.message)
					showError(t('assistant', 'Assistant error') + ': ' + t('assistant', 'Something went wrong when scheduling the task'))
				})
				.then(() => {
				})
		},
		updateTask(task, _obj, updateOutput = true) {
			if (task.status === TASK_STATUS_STRING.running) {
				this.progress = Number.isFinite(task.progress) ? task.progress : null
			}
			this.task = updateOutput
				? task
				: {
						...task,
						output: this.task.output,
					}
		},
		onSyncSubmit(data) {
			this.syncSubmit(data.inputs, data.selectedTaskTypeId, this.task.identifier)
		},
		onTryAgain(task) {
			cancelScheduling()
			this.syncSubmit(task.input, task.type)
		},
		onLoadTask(task) {
			cancelScheduling()
			cancelTaskPolling()
			cancelTaskPositionPolling()
			this.showSyncTaskRunning = false
			this.taskPosition = null
			this.loading = false

			this.task.type = task.type
			this.task.input = task.input
			this.task.status = task.status
			this.task.output = task.status === TASK_STATUS_STRING.successful ? task.output : null
			this.task.id = task.id

			if ([TASK_STATUS_STRING.scheduled, TASK_STATUS_STRING.running].includes(task?.status)) {
				getTask(task.id).then(response => {
					if (task.id !== this.task.id) {
						console.debug('[assistant] ignoring stale getTask response for task', task.id, 'selected is', this.task.id)
						return
					}
					const updatedTask = response.data?.ocs?.data?.task

					if (![TASK_STATUS_STRING.scheduled, TASK_STATUS_STRING.running].includes(updatedTask?.status)) {
						this.task.input = updatedTask.input
						this.task.output = updatedTask.status === TASK_STATUS_STRING.successful ? updatedTask.output : null
						this.task.id = updatedTask.id
						this.task.status = updatedTask.status
						return
					}

					this.loading = true
					this.showSyncTaskRunning = true
					this.taskPosition = null
					this.progress = null
					this.task.completionExpectedAt = updatedTask.completionExpectedAt
					this.task.startedAt = updatedTask.startedAt
					this.task.scheduledAt = updatedTask.scheduledAt

					const hasPush = this.listenToTaskNotifications(task.id)

					pollTaskPosition(updatedTask.id, this).then(() => {
						console.debug('[assistant] pollTaskPosition finished', updatedTask.id)
					}).catch(error => {
						if (error instanceof TaskPollCancelledError) {
							return
						}
						console.debug('[assistant] pollPosition error', updatedTask.id, error.message)
					})
					pollTask(updatedTask.id, this, !hasPush, this.updateTask).then(finishedTask => {
						console.debug('pollTask.then', finishedTask)
						if (finishedTask.status === TASK_STATUS_STRING.successful) {
							this.task.output = finishedTask?.output
							this.task.id = finishedTask?.id
						} else if (finishedTask.status === TASK_STATUS_STRING.failed) {
							showError(t('assistant', 'Your task with ID {id} has failed', { id: finishedTask.id }))
							console.error('Assistant task failed', finishedTask)
							this.task.output = null
						}
						// resolve(finishedTask)
						this.loading = false
						this.showSyncTaskRunning = false
						this.taskPosition = null
						cancelTaskPositionPolling()
						emit('assistant:task:updated', finishedTask)
					}).catch(error => {
						if (error instanceof TaskPollCancelledError) {
							return
						}
						console.debug('Assistant poll error', error)
						this.taskPosition = null
						cancelTaskPositionPolling()
						if (error.message === 'task-not-found') {
							this.loading = false
							this.showSyncTaskRunning = false
							this.isNotifyEnabled = false
							this.task.status = TASK_STATUS_STRING.unknown
							this.task.output = null
							this.task.id = null
							showError(t('assistant', 'The current Assistant task could not be found'))
						}
					})
				}).catch(error => {
					console.error(error)
				})
			}
		},
		onNewTask() {
			cancelScheduling()
			cancelTaskPolling()
			cancelTaskPositionPolling()
			this.loading = false
			this.showSyncTaskRunning = false
			this.taskPosition = null
			this.isNotifyEnabled = false
			this.task.status = TASK_STATUS_STRING.unknown
			this.task.output = null
			this.task.id = null
		},
	},
}
</script>

<style scoped lang="scss">
.assistant-wrapper {
	height: 90%;
	display: flex;
	justify-content: center;
	margin: 24px 16px 16px 16px;
	.form {
		width: 100%;
		max-width: 1220px;
	}
}
</style>
