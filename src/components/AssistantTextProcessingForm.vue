<!--
  - SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcLoadingIcon v-if="loadingTaskTypes" />
	<NoProviderEmptyContent v-else-if="taskTypes.length === 0" />
	<div v-else
		class="assistant-form">
		<span v-if="showTitle" class="assistant-bubble">
			<NcAssistantIcon />
			<strong class="assistant-bubble__label">{{ t('assistant', 'Nextcloud Assistant') }}</strong>
		</span>
		<ChattyLLMInputForm ref="chat"
			class="assistant-form__page"
			:assignment-session="page === 'conversation' ? automationSession : null"
			:page="page"
			:chat-available="hasTaskType('chatty-llm')"
			:automations-available="hasTaskType('assignments')"
			:workshop-available="tools.length > 0"
			@open-chat="onOpenTaskType('chatty-llm')"
			@open-automations="onOpenAutomations(null)"
			@open-workshop="workshopOpen = true">
			<template v-if="page === 'tool'" #navigation>
				<NcAppNavigationCaption is-heading :name="selectedTaskType?.name ?? ''" />
				<NcAppNavigationList>
					<NcAppNavigationItem :name="t('assistant', 'New task')"
						@click.prevent="onHistoryNewTask">
						<template #icon>
							<PlusIcon :size="20" />
						</template>
					</NcAppNavigationItem>
				</NcAppNavigationList>
				<TaskList
					v-model:loading="historyLoading"
					:task-type="selectedTaskType"
					:selected-task-id="selectedTaskId"
					class="history--list"
					@try-again="onHistoryTryAgain"
					@load-task="onHistoryLoadTask"
					@task-deleted="onHistoryTaskDeleted" />
			</template>
			<AutomationsPage v-if="page === 'automations'"
				@create="onCreateAutomation"
				@open="onOpenAutomations" />
			<ToolWorkshop v-else-if="page === 'workshop'"
				:tools="tools"
				@select="onOpenTaskType" />
			<NcAppContent v-else-if="page === 'tool'" class="tool-page">
				<div class="tool-page__content" :class="{ 'tool-page__content--wide': isTranslate, 'tool-page__content--one-row': !endsWithShortField }">
					<NcButton class="tool-page__back"
						variant="tertiary"
						@click="workshopOpen = true">
						<template #icon>
							<ArrowLeftIcon :size="20" />
						</template>
						{{ t('assistant', 'Workshop') }}
					</NcButton>
					<div class="tool-page__header">
						<h2 class="tool-page__title">
							{{ selectedTaskType.name }}
						</h2>
						<NcPopover v-if="selectedTaskType.preferredProviderName">
							<template #trigger>
								<NcButton variant="tertiary"
									:aria-label="t('assistant', 'Provider name')">
									<template #icon>
										<InformationOutlineIcon :size="20" />
									</template>
								</NcButton>
							</template>
							<template #default>
								<div class="toolinfo_popover_inner">
									<strong>
										{{ t('assistant', 'Provider: {name}', { name: selectedTaskType.preferredProviderName }) }}
									</strong>
								</div>
							</template>
						</NcPopover>
					</div>
					<!-- the inputs belong to the running task, changes would be lost with its next update -->
					<component :is="isTranslate ? 'TranslateForm' : 'AssistantFormInputs'"
						:ref="isTranslate ? 'translateForm' : 'assistantFormInputs'"
						v-bind="formProps"
						:inert="showSyncTaskRunning"
						:inputs="myInputs"
						:show-advanced="showAdvanced"
						@update:inputs="onUpdateInputs"
						@submit="onSyncSubmit">
						<template #actions>
							<template v-for="action in formActions" :key="action">
								<NcButton v-if="action === 'submit'"
									ref="submitButton"
									variant="primary"
									class="submit-button"
									:disabled="!canSubmit || showSyncTaskRunning"
									:title="t('assistant', 'Launch a task')"
									@click="onSyncSubmit">
									{{ submitButtonLabel }}
								</NcButton>
								<div v-else-if="hasOptionalInputOutputShape" class="tool-page__more">
									<NcButton variant="tertiary"
										:aria-expanded="showAdvanced ? 'true' : 'false'"
										@click="showAdvanced = !showAdvanced">
										<template #icon>
											<ChevronUpIcon v-if="showAdvanced" :size="20" />
											<ChevronDownIcon v-else :size="20" />
										</template>
										{{ showAdvanced ? t('assistant', 'Fewer options') : t('assistant', 'More options') }}
									</NcButton>
								</div>
							</template>
						</template>
					</component>
					<section v-if="showSyncTaskRunning || (hasOutput && !isTranslate)"
						ref="result"
						class="tool-page__result"
						tabindex="-1"
						:aria-label="t('assistant', 'Result')">
						<RunningTask v-if="showSyncTaskRunning"
							:progress="progress"
							:task-position="taskPosition"
							:expected-runtime="expectedRuntime"
							:started-at="startedAt"
							:completion-expected-at="completionExpectedAt"
							:is-notify-enabled="isNotifyEnabled"
							:task-status="taskStatus"
							:scheduled-at="scheduledAt"
							:picture-count="hasOutput ? 0 : expectedPictureCount"
							@background-notify="$emit('background-notify', $event)"
							@cancel="$emit('cancel-task')" />
						<h3 v-else class="tool-page__result-title">
							{{ t('assistant', 'Result') }}
						</h3>
						<AssistantFormOutputs v-if="hasOutput && !isTranslate"
							v-model:outputs="myOutputs"
							:show-advanced="showAdvanced"
							:inputs="myInputs"
							:selected-task-type="selectedTaskType"
							:can-improve-output="canImproveOutput"
							@improve="onImprove">
							<template v-if="!showSyncTaskRunning" #actions>
								<NcButton variant="tertiary"
									:disabled="!canSubmit"
									:title="t('assistant', 'Launch this task again')"
									@click="onSyncSubmit">
									<template #icon>
										<RefreshIcon :size="20" />
									</template>
									{{ t('assistant', 'Try again') }}
								</NcButton>
							</template>
						</AssistantFormOutputs>
					</section>
					<div v-if="actionButtonsToShow.length > 0" class="tool-page__host-actions">
						<NcButton
							v-for="(b, i) in actionButtonsToShow"
							:key="i"
							:variant="b.variant ?? b.type ?? 'secondary'"
							:title="b.title"
							@click="onActionButtonClick(b)">
							{{ b.label }}
							<template v-if="b.iconSvg" #icon>
								<NcIconSvgWrapper :svg="b.iconSvg" />
							</template>
						</NcButton>
					</div>
				</div>
			</NcAppContent>
		</ChattyLLMInputForm>
	</div>
</template>

<script>
import PlusIcon from 'vue-material-design-icons/Plus.vue'
import ArrowLeftIcon from 'vue-material-design-icons/ArrowLeft.vue'
import ChevronDownIcon from 'vue-material-design-icons/ChevronDown.vue'
import ChevronUpIcon from 'vue-material-design-icons/ChevronUp.vue'
import InformationOutlineIcon from 'vue-material-design-icons/InformationOutline.vue'
import RefreshIcon from 'vue-material-design-icons/Refresh.vue'

import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcAppNavigationCaption from '@nextcloud/vue/components/NcAppNavigationCaption'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcAppNavigationList from '@nextcloud/vue/components/NcAppNavigationList'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcAssistantIcon from '@nextcloud/vue/components/NcAssistantIcon'
import NcPopover from '@nextcloud/vue/components/NcPopover'

import AssistantFormInputs from './AssistantFormInputs.vue'
import AssistantFormOutputs from './AssistantFormOutputs.vue'
import AutomationsPage from './Automations/AutomationsPage.vue'
import ChattyLLMInputForm from './ChattyLLM/ChattyLLMInputForm.vue'
import NoProviderEmptyContent from './NoProviderEmptyContent.vue'
import RunningTask from './RunningTask.vue'
import TaskList from './TaskList.vue'
import TranslateForm from './Translate/TranslateForm.vue'
import ToolWorkshop from './ToolWorkshop.vue'

import { SHAPE_TYPE_NAMES, MAX_TEXT_INPUT_LENGTH, TASK_STATUS_STRING } from '../constants.js'

import axios from '@nextcloud/axios'
import { generateOcsUrl, generateUrl } from '@nextcloud/router'
import { showError } from '@nextcloud/dialogs'

import { saveLastSelectedTaskType } from '../assistant.js'
import { fetchAutomationSessions } from '../automations.js'
import { isTool } from '../workshopTools.js'

const TEXT2TEXT_TASK_TYPE_ID = 'core:text2text'
const TRANSLATE_TASK_TYPE_ID = 'core:text2text:translate'
const CHAT_TASK_TYPE_ID = 'chatty-llm'
const TEXT2TEXT_IMPROVE_TASK_TYPE_ID = 'core:text2text:improve'

export default {
	name: 'AssistantTextProcessingForm',
	components: {
		NoProviderEmptyContent,
		RunningTask,
		TaskList,
		TranslateForm,
		ToolWorkshop,
		NcButton,
		NcLoadingIcon,
		NcIconSvgWrapper,
		NcAppContent,
		NcAppNavigationCaption,
		NcAppNavigationItem,
		NcAppNavigationList,
		NcAssistantIcon,
		NcPopover,
		PlusIcon,
		ArrowLeftIcon,
		ChevronDownIcon,
		ChevronUpIcon,
		InformationOutlineIcon,
		RefreshIcon,
		AssistantFormInputs,
		AssistantFormOutputs,
		AutomationsPage,
		ChattyLLMInputForm,
	},
	provide() {
		return {
			providedCurrentTaskId: () => this.selectedTaskId,
			streaming: () => this.streaming,
			setRecording: (isRecording) => { this.isRecording = isRecording },
		}
	},
	props: {
		loading: {
			type: Boolean,
			default: false,
		},
		selectedTaskId: {
			type: [Number, null],
			default: null,
		},
		inputs: {
			type: Object,
			default: () => {},
		},
		outputs: {
			type: [Object, null],
			default: null,
		},
		selectedTaskTypeId: {
			type: [String, null],
			default: null,
		},
		showSyncTaskRunning: {
			type: Boolean,
			default: false,
		},
		taskPosition: {
			type: [Number, null],
			default: null,
		},
		progress: {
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
		actionButtons: {
			type: Array,
			default: () => [],
		},
		taskTypeIdList: {
			type: [Array, null],
			default: null,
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
		showTitle: {
			type: Boolean,
			default: false,
		},
	},
	emits: [
		'sync-submit',
		'action-button-clicked',
		'try-again',
		'load-task',
		'new-task',
		'cancel-task',
		'background-notify',
	],
	data() {
		const urlParams = new URLSearchParams(window.location.search)
		const urlIsAssignment = urlParams.get('isAssignment')
		const urlSessionId = urlParams.get('sessionId')
		// a session deep-link (chat notification) only makes sense in the chat view;
		// isAssignment links also carry a sessionId and must keep winning
		const urlSelectedTaskTypeId = urlIsAssignment !== null && urlIsAssignment !== '0' && urlIsAssignment !== 'false'
			? 'assignments'
			: (urlSessionId !== null ? CHAT_TASK_TYPE_ID : null)
		return {
			isRecording: false,
			myInputs: this.inputs,
			myOutputs: this.outputs,
			taskTypes: [],
			mySelectedTaskTypeId: urlSelectedTaskTypeId || this.selectedTaskTypeId || CHAT_TASK_TYPE_ID,
			loadingTaskTypes: false,
			// the overview of all tools is open, instead of the selected task type
			workshopOpen: false,
			// chat session of the scheduled task whose results are open, null for the overview
			automationSession: null,
			historyLoading: false,
			showAdvanced: false,
		}
	},
	computed: {
		selectedTaskType() {
			if (this.mySelectedTaskTypeId === null) {
				return null
			}
			const taskType = this.taskTypes.find(tt => tt.id === this.mySelectedTaskTypeId)
			if (taskType !== undefined && taskType) {
				return taskType
			}
			return null
		},
		sortedTaskTypes() {
			const filteredTaskTypes = this.taskTypeIdList !== null
				? this.taskTypes.slice().filter(t => this.taskTypeIdList.find(tt => tt === t.id))
				: this.taskTypes.slice()

			return filteredTaskTypes.sort((a, b) => {
				const prioA = a.priority
				const prioB = b.priority
				return prioA > prioB
					? 1
					: prioA < prioB
						? -1
						: 0
			})
		},
		tools() {
			return this.sortedTaskTypes.filter(isTool)
		},
		page() {
			if (this.workshopOpen) {
				return 'workshop'
			}
			if (this.mySelectedTaskTypeId === 'assignments' && this.automationSession === null) {
				return 'automations'
			}
			return ['chatty-llm', 'assignments'].includes(this.mySelectedTaskTypeId) ? 'conversation' : 'tool'
		},
		hasOptionalInputOutputShape() {
			const taskType = this.selectedTaskType
			console.debug('[assistant] selected taskType', taskType)
			console.debug('[assistant] selected taskType', Object.keys(taskType.optionalInputShape).length)
			console.debug('[assistant] selected taskType', Object.keys(taskType.optionalOutputShape).length)
			if (taskType) {
				return (taskType.optionalInputShape && Object.keys(taskType.optionalInputShape).length > 0)
					|| (taskType.optionalOutputShape && Object.keys(taskType.optionalOutputShape).length > 0)
			}
			return false
		},
		canSubmit() {
			const inputs = this.myInputs
			// the recorder can not be stopped anymore once the form is locked
			if (this.taskStatus === TASK_STATUS_STRING.running || this.isRecording) {
				return false
			}
			// otherwise, check that none of the properties of myInputs are empty
			console.debug('[assistant] canSubmit', inputs)
			if (Object.keys(inputs).length === 0) {
				return false
			}
			const taskType = this.selectedTaskType
			// check that all fields required by the task type are defined
			const optionalShape = taskType.optionalInputShape ?? {}
			const hasInvalidOptionalNumber = Object.keys(optionalShape).some(k => optionalShape[k].type === SHAPE_TYPE_NAMES.Number
				&& typeof inputs[k] === 'string'
				&& inputs[k].trim() !== '')
			return !hasInvalidOptionalNumber && Object.keys(taskType.inputShape).every(k => {
				if (inputs[k] === null || inputs[k] === undefined) {
					return false
				}
				const fieldType = taskType.inputShape[k].type
				const value = inputs[k]
				return ([SHAPE_TYPE_NAMES.Text, SHAPE_TYPE_NAMES.Enum].includes(fieldType)
					&& typeof value === 'string'
					&& !!value?.trim()
					// check that the input text is not too long for text fields
					&& (fieldType === SHAPE_TYPE_NAMES.Enum || value.trim().length <= MAX_TEXT_INPUT_LENGTH))
				|| ([
					SHAPE_TYPE_NAMES.Number,
					SHAPE_TYPE_NAMES.File,
					SHAPE_TYPE_NAMES.Image,
					SHAPE_TYPE_NAMES.Audio,
					SHAPE_TYPE_NAMES.Video,
				].includes(fieldType) && typeof value === 'number')
				|| (fieldType === SHAPE_TYPE_NAMES.ListOfTexts && typeof value === 'object' && !!value && value.every(v => {
					return typeof v === 'string'
						&& !!v?.trim()
						&& v.trim().length <= MAX_TEXT_INPUT_LENGTH
				}))
				|| (fieldType === SHAPE_TYPE_NAMES.ListOfNumbers && typeof value === 'object' && !!value && value.every(v => typeof v === 'number'))
				|| ([
					SHAPE_TYPE_NAMES.ListOfFiles,
					SHAPE_TYPE_NAMES.ListOfImages,
					SHAPE_TYPE_NAMES.ListOfAudios,
					SHAPE_TYPE_NAMES.ListOfVideos,
				].includes(fieldType) && typeof value === 'object' && !!value && value.every(v => typeof v === 'number'))
			})
		},
		isTranslate() {
			return this.mySelectedTaskTypeId === TRANSLATE_TASK_TYPE_ID
		},
		formProps() {
			return this.isTranslate
				? {
						translateTaskId: this.selectedTaskId,
						translateTaskType: this.selectedTaskType,
						outputs: this.myOutputs,
						'onUpdate:outputs': (outputs) => { this.myOutputs = outputs },
					}
				: {
						selectedTaskId: this.selectedTaskId,
						selectedTaskType: this.selectedTaskType,
					}
		},
		/**
		 * The submit button shares its row with a short last field, otherwise with the button for more options
		 */
		endsWithShortField() {
			const lastField = Object.values(this.selectedTaskType?.inputShape ?? {}).at(-1)
			return !this.isTranslate && [SHAPE_TYPE_NAMES.Enum, SHAPE_TYPE_NAMES.Number].includes(lastField?.type)
		},
		formActions() {
			return this.endsWithShortField ? ['submit', 'more'] : ['more', 'submit']
		},
		submitButtonLabel() {
			return this.selectedTaskType.id === TEXT2TEXT_TASK_TYPE_ID
				? t('assistant', 'Send request')
				: this.selectedTaskType.name
		},
		expectedPictureCount() {
			const types = Object.values(this.selectedTaskType?.outputShape ?? {}).map(field => field.type)
			if (types.includes(SHAPE_TYPE_NAMES.ListOfImages)) {
				return Math.min(Math.max(parseInt(this.myInputs?.numberOfImages) || 1, 1), 4)
			}
			return types.includes(SHAPE_TYPE_NAMES.Image) ? 1 : 0
		},
		hasOutput() {
			return this.myOutputs
				&& Object.keys(this.myOutputs).length > 0
				&& Object.values(this.myOutputs).every(v => v !== null)
		},
		formattedOutput() {
			if (this.mySelectedTaskTypeId === 'OCP\\TextToImage\\Task') {
				return window.location.protocol + '//' + window.location.host + generateUrl('/apps/assistant/i/{imageGenId}', { imageGenId: this.myOutput })
			}
			return this.myOutput.trim()
		},
		actionButtonsToShow() {
			return this.hasOutput ? this.actionButtons : []
		},
		improveTaskType() {
			const taskType = this.taskTypes.find(tt => tt.id === TEXT2TEXT_IMPROVE_TASK_TYPE_ID)
			if (taskType === undefined) {
				return null
			}
			if (this.taskTypeIdList !== null && !this.taskTypeIdList.includes(TEXT2TEXT_IMPROVE_TASK_TYPE_ID)) {
				return null
			}
			return taskType
		},
		canImproveOutput() {
			return this.hasOutput
				&& this.improveTaskType !== null
		},
		streaming() {
			return this.showSyncTaskRunning && this.myOutputs !== null
		},
	},
	watch: {
		outputs(newVal) {
			console.debug('update output in proc form', newVal)
			this.myOutputs = newVal
		},
		inputs(newVal) {
			this.myInputs = newVal
		},
		showSyncTaskRunning(running) {
			// the button that started the task is disabled now, so the keyboard focus moves to the result
			// and back to the button if there is none
			const hadFocus = document.activeElement?.closest(running ? '.tool-page' : '.tool-page__result')
			if (hadFocus) {
				this.$nextTick(() => {
					const target = this.$refs.result ?? this.$refs.submitButton?.[0]?.$el
					target?.focus({ preventScroll: true })
				})
			}
		},
		mySelectedTaskTypeId(newVal) {
			this.myOutputs = {}
		},
	},
	mounted() {
		this.getTaskTypes()
		this.openAutomationFromUrl()
		console.debug('[assistant] form\'s myoutputs', this.myOutputs)
	},
	methods: {
		onImprove(content) {
			if (!this.canImproveOutput) {
				return
			}
			this.$emit('new-task')
			this.mySelectedTaskTypeId = TEXT2TEXT_IMPROVE_TASK_TYPE_ID
			this.$nextTick(() => {
				this.$refs?.assistantFormInputs?.setDefaultValues(true)
				this.$nextTick(() => {
					this.myInputs = {
						...this.myInputs,
						input: content,
					}
				})
			})
		},
		// Parse the file if a fileId is passed as initial value to a text field
		parseTextFileInputs(taskType) {
			if (taskType === undefined || taskType === null) {
				return
			}
			Object.keys(this.myInputs).forEach(k => {
				if (taskType.inputShape[k]?.type === 'Text') {
					if (this.myInputs[k]?.fileId || this.myInputs[k]?.filePath) {
						const { filePath, fileId } = { fileId: this.myInputs[k]?.fileId, filePath: this.myInputs[k]?.filePath }
						this.myInputs[k] = ''
						this.parseFile({ fileId, filePath })
							.then(response => {
								if (response.data?.ocs?.data?.parsedText) {
									this.myInputs[k] = response.data?.ocs?.data?.parsedText
								}
							})
							.catch(error => {
								console.error(error)
								showError(t('assistant', 'Failed to parse some files'))
							})
					}
				}
			})
		},
		parseFile({ filePath, fileId }) {
			const url = generateOcsUrl('/apps/assistant/api/v1/parse-file')
			return axios.post(url, {
				filePath,
				fileId,
			})
		},
		getTaskTypes() {
			this.loadingTaskTypes = true
			axios.get(generateOcsUrl('/apps/assistant/api/v1/task-types'))
				.then((response) => {
					const taskTypes = response.data.ocs.data.types
					// check if selected task type is in the list, fallback to text2text
					const taskType = taskTypes.find(tt => tt.id === this.mySelectedTaskTypeId)
					if (taskType === undefined) {
						const text2textType = taskTypes.find(tt => tt.id === TEXT2TEXT_TASK_TYPE_ID)
						const chatType = taskTypes.find(tt => tt.id === CHAT_TASK_TYPE_ID)
						if (chatType) {
							this.mySelectedTaskTypeId = CHAT_TASK_TYPE_ID
						} else if (text2textType) {
							this.parseTextFileInputs(text2textType)
							this.mySelectedTaskTypeId = TEXT2TEXT_TASK_TYPE_ID
						} else if (taskTypes.length > 0) {
							this.mySelectedTaskTypeId = taskTypes[0]?.id
						} else {
							this.mySelectedTaskTypeId = null
						}
					} else {
						this.parseTextFileInputs(taskType)
					}

					// add placeholders
					taskTypes.forEach(tt => {
						if (tt.id === TEXT2TEXT_TASK_TYPE_ID && tt.inputShape.input) {
							tt.inputShape.input.placeholder = t('assistant', 'Generate a first draft for a blog post about privacy')
						} else if (tt.id === 'context_chat:context_chat' && tt.inputShape.prompt) {
							tt.inputShape.prompt.placeholder = t('assistant', 'What is the venue for the team retreat this quarter?')
						} else if (tt.id === 'core:text2text:summary' && tt.inputShape.input) {
							tt.inputShape.input.placeholder = t('assistant', 'Type or paste the text to summarize')
						} else if (tt.id === 'core:text2text:headline' && tt.inputShape.input) {
							tt.inputShape.input.placeholder = t('assistant', 'Type or paste the text to generate a headline for')
						} else if (tt.id === 'core:text2text:topics' && tt.inputShape.input) {
							tt.inputShape.input.placeholder = t('assistant', 'Type or paste the text to extract the topics from')
						} else if (tt.id === 'core:text2image' && tt.inputShape.input && tt.inputShape.numberOfImages) {
							tt.inputShape.input.placeholder = t('assistant', 'landscape trees forest peaceful')
							tt.inputShape.numberOfImages.placeholder = t('assistant', 'a number')
						} else if (tt.id === 'core:contextwrite' && tt.inputShape.source_input && tt.inputShape.style_input) {
							tt.inputShape.style_input.placeholder = t('assistant', 'Shakespeare or an example of the style')
							tt.inputShape.source_input.placeholder = t('assistant', 'A description of what you need or some original content')
						} else if (tt.id === 'core:text2text:translate') {
							if (!tt.inputShapeDefaults.origin_language) {
								tt.inputShapeDefaults.origin_language = tt.inputShapeEnumValues.origin_language[0].value
							}
							const defaultTargetLanguage = OCA.Assistant.last_target_language
							if (defaultTargetLanguage) {
								tt.inputShapeDefaults.target_language = defaultTargetLanguage
							}
						}
					})
					this.taskTypes = taskTypes
				})
				.catch((error) => {
					console.error(error)
				})
				.then(() => {
					this.loadingTaskTypes = false
				})
		},
		hasTaskType(id) {
			return this.sortedTaskTypes.some(taskType => taskType.id === id)
		},
		/**
		 * @param {object|null} session chat session of a scheduled task to show its results, null for the overview
		 */
		onOpenAutomations(session) {
			this.onOpenTaskType('assignments')
			this.automationSession = session
		},
		onCreateAutomation() {
			this.$refs.chat.startConversation(t('assistant', 'Set up a new scheduled task for me. Ask me what it should do and when it should run.'))
		},
		/**
		 * Notifications link to the results of one scheduled task
		 */
		async openAutomationFromUrl() {
			const urlParams = new URLSearchParams(window.location.search)
			const sessionId = parseInt(urlParams.get('sessionId'), 10)
			if (this.page !== 'automations' || !Number.isFinite(sessionId)) {
				return
			}
			try {
				const session = (await fetchAutomationSessions()).find(s => s.id === sessionId)
				if (session && this.page === 'automations') {
					this.automationSession = session
				}
			} catch (error) {
				console.error('[assistant] could not open the scheduled task', error)
			}
		},
		onOpenTaskType(id) {
			this.workshopOpen = false
			this.automationSession = null
			// coming back from the workshop to the same tool keeps what was typed
			if (id === this.mySelectedTaskTypeId) {
				return
			}
			this.mySelectedTaskTypeId = id
			this.onTaskTypeUserChange()
		},
		onTaskTypeUserChange() {
			this.$emit('new-task')

			const lastInput = this.myInputs?.input
				|| this.myInputs?.source_input // used in context write
				|| this.myInputs?.text // used in document generation

			if (typeof lastInput === 'string' || lastInput instanceof String) {
				OCA.Assistant.last_text_input = lastInput
			}

			this.$refs?.translateForm?.setDefaultValues(true)
			this.$refs?.assistantFormInputs?.setDefaultValues(true)

			// keep last prompt if it's a string and if the new task type has text input
			if (OCA.Assistant.last_text_input) {
				if (this.selectedTaskType?.inputShape?.input && this.selectedTaskType?.inputShape?.input.type === SHAPE_TYPE_NAMES.Text) {
					this.myInputs.input = OCA.Assistant.last_text_input
				}
				if (this.selectedTaskType?.inputShape?.source_input && this.selectedTaskType?.inputShape?.source_input.type === SHAPE_TYPE_NAMES.Text) {
					this.myInputs.source_input = OCA.Assistant.last_text_input
				}
				if (this.selectedTaskType?.inputShape?.text && this.selectedTaskType?.inputShape?.text.type === SHAPE_TYPE_NAMES.Text) {
					this.myInputs.text = OCA.Assistant.last_text_input
				}
			}
			saveLastSelectedTaskType(this.mySelectedTaskTypeId)
		},
		onUpdateInputs(inputs) {
			// a file that was still being read must not change the inputs of the running task
			if (!this.showSyncTaskRunning) {
				this.myInputs = inputs
			}
		},
		onSyncSubmit() {
			// Enter in a text field also gets here
			if (this.showSyncTaskRunning || !this.canSubmit) {
				return
			}
			console.debug('[assistant] in form submit ---------', this.myInputs)
			this.$emit('sync-submit', { inputs: this.myInputs, selectedTaskTypeId: this.mySelectedTaskTypeId })
		},
		onActionButtonClick(button) {
			console.debug('[assistant] action button clicked', button, this.myOutputs)
			this.$emit('action-button-clicked', { button, output: this.myOutputs })
		},
		onHistoryTryAgain(e) {
			this.$emit('try-again', e)
		},
		onHistoryLoadTask(e) {
			this.$emit('load-task', e)
		},
		onHistoryNewTask() {
			this.$emit('new-task')

			this.$refs?.translateForm?.setDefaultValues(true)
			this.$refs?.assistantFormInputs?.setDefaultValues(true)
		},
		onHistoryTaskDeleted(task) {
			// if the currently selected task is deleted, simulate a click on "new task"
			// this will stop the task status polling and display the form again
			if (task.id === this.selectedTaskId) {
				this.onHistoryNewTask()
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.assistant-form {
	//width: 100%;
	display: flex;
	flex-direction: column;
	align-items: center;
	justify-content: start;
	overflow: hidden;
	width: 100%;
	flex: 1 1 auto;
	height: 100%;
	min-height: 0;

	h2 {
		margin-top: 0;
	}

	&__page {
		flex: 1 1 auto;
		min-height: 0;
	}

	// scrolls like the list of conversations
	.history--list {
		flex: 1 1 0 !important;
		min-height: 240px;
		overflow: hidden auto;
	}

	.assistant-bubble {
		align-self: center;
		display: flex;
		align-items: center;
		// the dialog has its drag strip and its buttons in this row
		min-height: calc(var(--default-clickable-area) + 4px);
		padding: 2px 8px;
		&__label {
			// this is only effective if --color-element-assistant-icon is not set (in NC < 32)
			background: var(--color-main-text);
			background-image: var(--color-element-assistant-icon);
			color: transparent;
			background-clip: text;
		}
	}

	.history {
		width: 100%;
		display: flex;
		flex-direction: column;
		align-items: end;
		min-height: 0;

		&--title {
			width: 100%;
			display: flex;
			align-items: center;
			gap: 8px;
			margin-bottom: 4px;
			h3 {
				margin-top: 0px;
				margin-bottom: 0px;
			}
		}
	}

	.success-icon {
		color: var(--color-success);
	}
}

.tool-page {
	&__content {
		box-sizing: border-box;
		width: 100%;
		max-width: 760px;
		margin: 0 auto;
		// leaves room for the button that opens the navigation
		padding: calc(var(--default-clickable-area) + var(--default-grid-baseline) * 3) calc(var(--default-grid-baseline) * 4) calc(var(--default-grid-baseline) * 6);
		container-type: inline-size;

		&--wide {
			max-width: 936px;
		}
	}

	&__back {
		// lines the arrow up with the title below
		margin-inline-start: calc(var(--default-grid-baseline) * -3);
	}

	&__header {
		display: flex;
		align-items: center;
		gap: var(--default-grid-baseline);
		margin-block: calc(var(--default-grid-baseline) * 2) calc(var(--default-grid-baseline) * 5);
	}

	&__title {
		margin: 0;
		font-size: 22px;
		line-height: 34px;
	}

	&__more {
		flex: 1 1 100%;
		margin-block-start: calc(var(--default-grid-baseline) * -2);
		margin-inline-start: calc(var(--default-grid-baseline) * -3);
	}

	.submit-button {
		margin-inline-start: auto;
	}

	// no short field next to the submit button here, so the options go there
	&__content--one-row .tool-page__more {
		flex: 0 0 auto;
		margin-block-start: 0;
	}

	&__result {
		display: flex;
		flex-direction: column;
		gap: calc(var(--default-grid-baseline) * 3);
		margin-top: calc(var(--default-grid-baseline) * 5);
		padding: calc(var(--default-grid-baseline) * 4);
		border: 1px solid var(--color-border-dark);
		border-radius: var(--border-radius-container, var(--border-radius-large));

		&:focus:not(:focus-visible) {
			outline: none;
		}
	}

	&__result-title {
		margin: 0;
		font-size: inherit;
		font-weight: bold;
	}

	&__host-actions {
		display: flex;
		flex-wrap: wrap;
		justify-content: end;
		gap: calc(var(--default-grid-baseline) * 2);
		margin-top: calc(var(--default-grid-baseline) * 3);
	}
}
</style>

<style lang="scss">
.toolinfo_popover_inner {
	margin: 12px;
}
</style>
