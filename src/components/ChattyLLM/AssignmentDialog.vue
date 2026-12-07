<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcDialog :open="open"
		:name="isEdit ? t('assistant', 'Edit scheduled task') : t('assistant', 'New scheduled task')"
		:container="null"
		size="normal"
		close-on-click-outside
		@update:open="$emit('update:open', $event)">
		<form :id="formId" class="assignment-form" @submit.prevent="onSubmit">
			<div v-if="!isEdit" class="assignment-form__templates">
				<span class="assignment-form__label">{{ t('assistant', 'Start from a template') }}</span>
				<div class="assignment-form__template-list">
					<NcButton v-for="template in templates"
						:key="template.id"
						variant="secondary"
						size="small"
						@click="applyTemplate(template)">
						<template #icon>
							<NcIconSvgWrapper :svg="template.icon" :size="20" />
						</template>
						{{ template.title }}
					</NcButton>
				</div>
			</div>
			<NcTextField v-model="title"
				:label="t('assistant', 'Title')"
				:maxlength="maxTitleLength"
				required />
			<NcTextArea v-model="prompt"
				:label="t('assistant', 'Prompt')"
				:placeholder="t('assistant', 'What should the assistant do on every run?')"
				rows="4"
				resize="vertical"
				required />
			<NcSelect v-model="repeatOption"
				class="assignment-form__select"
				:input-label="t('assistant', 'Repeats')"
				:options="repeatOptions"
				:clearable="false"
				:searchable="false"
				label="label" />
			<div v-if="schedule.repeat !== REPEAT_CUSTOM" class="assignment-form__schedule">
				<NcSelect v-if="schedule.repeat === REPEAT_WEEKLY"
					v-model="weekdayOption"
					class="assignment-form__select"
					:input-label="t('assistant', 'Day')"
					:options="weekdayOptions"
					:clearable="false"
					:searchable="false"
					label="label" />
				<NcSelect v-if="schedule.repeat === REPEAT_MONTHLY"
					v-model="monthDayOption"
					class="assignment-form__select"
					:input-label="t('assistant', 'Day of the month')"
					:options="monthDayOptions"
					:clearable="false"
					:searchable="false"
					label="label" />
				<NcDateTimePickerNative v-model="time"
					class="assignment-form__time"
					type="time"
					:label="t('assistant', 'Time')" />
			</div>
			<p v-if="timezoneHint" class="assignment-form__hint">
				{{ timezoneHint }}
			</p>
			<NcCheckboxRadioSwitch v-model="notify" type="switch">
				{{ t('assistant', 'Notify on success') }}
			</NcCheckboxRadioSwitch>
			<NcNoteCard v-if="error" type="error" :text="error" />
		</form>
		<template #actions>
			<NcButton variant="tertiary" @click="$emit('update:open', false)">
				{{ t('assistant', 'Cancel') }}
			</NcButton>
			<NcButton variant="primary"
				type="submit"
				:form="formId"
				:disabled="!isValid || saving">
				<template v-if="saving" #icon>
					<NcLoadingIcon :size="20" />
				</template>
				{{ isEdit ? t('assistant', 'Save') : t('assistant', 'Create') }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<script>
import AlternateEmailSvg from '@material-symbols/svg-700/outlined/alternate_email.svg?raw'
import PartlyCloudyDaySvg from '@material-symbols/svg-700/outlined/partly_cloudy_day.svg?raw'
import TodaySvg from '@material-symbols/svg-700/outlined/today.svg?raw'

import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'

import axios from '@nextcloud/axios'
import { getDayNames, getFirstDay } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'

import {
	buildRecurrence,
	getBrowserTimezone,
	getDefaultSchedule,
	LAST_MONTH_DAY,
	MAX_MONTH_DAY,
	parseSchedule,
	REPEAT_CUSTOM,
	REPEAT_DAILY,
	REPEAT_MONTHLY,
	REPEAT_WEEKDAYS,
	REPEAT_WEEKLY,
	WEEKDAYS,
} from './assignmentSchedule.js'

// the length of the title column of the chat sessions
const MAX_TITLE_LENGTH = 256

/**
 * Templates that prefill the form
 *
 * @return {Array<{id: string, icon: string, title: string, prompt: string, schedule: object, notify: boolean}>}
 */
function getTemplates() {
	return [
		{
			id: 'monday-briefing',
			icon: TodaySvg,
			title: t('assistant', 'Monday briefing'),
			prompt: t('assistant', 'Give me a briefing for the week ahead: my calendar events, the tasks and cards that are due this week and the important emails I have not read yet.'),
			schedule: { repeat: REPEAT_WEEKLY, weekday: 'MO', hour: 8, minute: 0 },
			notify: true,
		},
		{
			id: 'daily-weather',
			icon: PartlyCloudyDaySvg,
			title: t('assistant', 'Daily weather'),
			prompt: t('assistant', 'What\'s the weather today? Tell me if I need an umbrella or a warm jacket.'),
			schedule: { repeat: REPEAT_DAILY, hour: 7, minute: 0 },
			notify: true,
		},
		{
			id: 'weekly-mentions',
			icon: AlternateEmailSvg,
			title: t('assistant', 'Weekly summary of my unread mentions'),
			prompt: t('assistant', 'Summarize the messages from this week in which I was mentioned in Talk and that I have not answered yet.'),
			schedule: { repeat: REPEAT_WEEKLY, weekday: 'FR', hour: 16, minute: 0 },
			notify: true,
		},
	]
}

export default {
	name: 'AssignmentDialog',

	components: {
		NcButton,
		NcCheckboxRadioSwitch,
		NcDateTimePickerNative,
		NcDialog,
		NcIconSvgWrapper,
		NcLoadingIcon,
		NcNoteCard,
		NcSelect,
		NcTextArea,
		NcTextField,
	},

	props: {
		open: {
			type: Boolean,
			default: false,
		},
		/**
		 * The assignment to edit, null to create a new one
		 */
		assignment: {
			type: Object,
			default: null,
		},
		/**
		 * The title of the assignment to edit, it is stored on its chat session
		 */
		assignmentTitle: {
			type: String,
			default: '',
		},
		/**
		 * The readable schedule of the assignment to edit, shown if the form can't show its rule
		 */
		scheduleText: {
			type: String,
			default: '',
		},
	},

	emits: ['update:open', 'saved'],

	data() {
		return {
			REPEAT_CUSTOM,
			REPEAT_MONTHLY,
			REPEAT_WEEKLY,
			formId: 'assignment-form-' + Math.random().toString(36).slice(2),
			maxTitleLength: MAX_TITLE_LENGTH,
			templates: getTemplates(),
			title: '',
			prompt: '',
			schedule: getDefaultSchedule(),
			// the schedule of the assignment to edit, as it was opened
			initialSchedule: null,
			notify: true,
			saving: false,
			error: null,
		}
	},

	computed: {
		isEdit() {
			return this.assignment !== null
		},

		timezone() {
			return this.assignment?.timezone ?? getBrowserTimezone()
		},

		timezoneHint() {
			if (this.timezone === getBrowserTimezone() || this.schedule.repeat === REPEAT_CUSTOM) {
				return null
			}
			return t('assistant', 'The time is in the timezone {timezone}', { timezone: this.timezone })
		},

		repeatOptions() {
			const options = [
				{ id: REPEAT_DAILY, label: t('assistant', 'Every day') },
				{ id: REPEAT_WEEKDAYS, label: t('assistant', 'Every weekday (Monday to Friday)') },
				{ id: REPEAT_WEEKLY, label: t('assistant', 'Every week') },
				{ id: REPEAT_MONTHLY, label: t('assistant', 'Every month') },
			]
			if (this.isEdit && this.initialSchedule?.repeat === REPEAT_CUSTOM) {
				options.push({
					id: REPEAT_CUSTOM,
					label: t('assistant', 'Keep the current schedule: {schedule}', { schedule: this.scheduleText || this.assignment.recurrence || t('assistant', 'Does not repeat') }),
				})
			}
			return options
		},

		repeatOption: {
			get() {
				return this.repeatOptions.find(option => option.id === this.schedule.repeat)
			},
			set(option) {
				this.schedule.repeat = option.id
			},
		},

		weekdayOptions() {
			const names = getDayNames()
			const firstDay = getFirstDay()
			return Array.from({ length: 7 }, (_, i) => {
				const day = (firstDay + i) % 7
				return { id: WEEKDAYS[day], label: names[day] }
			})
		},

		weekdayOption: {
			get() {
				return this.weekdayOptions.find(option => option.id === this.schedule.weekday)
			},
			set(option) {
				this.schedule.weekday = option.id
			},
		},

		monthDayOptions() {
			const options = Array.from({ length: MAX_MONTH_DAY }, (_, i) => ({ id: i + 1, label: String(i + 1) }))
			options.push({ id: LAST_MONTH_DAY, label: t('assistant', 'Last day of the month') })
			return options
		},

		monthDayOption: {
			get() {
				return this.monthDayOptions.find(option => option.id === this.schedule.monthDay)
			},
			set(option) {
				this.schedule.monthDay = option.id
			},
		},

		time: {
			get() {
				const date = new Date()
				date.setHours(this.schedule.hour, this.schedule.minute, 0, 0)
				return date
			},
			set(date) {
				// the time input can be cleared, keep the last time then
				if (date instanceof Date && !isNaN(date.getTime())) {
					this.schedule.hour = date.getHours()
					this.schedule.minute = date.getMinutes()
				}
			},
		},

		isValid() {
			return this.title.trim() !== ''
				&& this.title.trim().length <= MAX_TITLE_LENGTH
				&& this.prompt.trim() !== ''
		},
	},

	watch: {
		open: {
			immediate: true,
			handler(open) {
				if (open) {
					this.reset()
				}
			},
		},
	},

	methods: {
		reset() {
			this.error = null
			this.saving = false
			if (this.isEdit) {
				this.title = this.assignmentTitle
				this.prompt = this.assignment.prompt
				this.notify = this.assignment.notify
				this.initialSchedule = parseSchedule(this.assignment.recurrence, this.assignment.starts_at, this.assignment.timezone)
				this.schedule = { ...this.initialSchedule }
			} else {
				this.title = ''
				this.prompt = ''
				this.notify = true
				this.initialSchedule = null
				this.schedule = getDefaultSchedule()
			}
		},

		applyTemplate(template) {
			this.title = template.title
			this.prompt = template.prompt
			this.notify = template.notify
			this.schedule = { ...getDefaultSchedule(), ...template.schedule }
		},

		async onSubmit() {
			if (!this.isValid || this.saving) {
				return
			}
			this.saving = true
			this.error = null
			try {
				const result = this.isEdit ? await this.update() : await this.create()
				this.$emit('saved', result)
				this.$emit('update:open', false)
			} catch (error) {
				console.error('Error while saving the scheduled task:', error)
				this.error = error?.response?.data?.ocs?.data?.error
					?? error?.response?.data?.error
					?? t('assistant', 'The scheduled task could not be saved')
			} finally {
				this.saving = false
			}
		},

		async create() {
			const response = await axios.post(generateOcsUrl('/apps/assistant/assignments'), {
				title: this.title.trim(),
				prompt: this.prompt.trim(),
				startsAt: Math.floor(Date.now() / 1000),
				recurrence: buildRecurrence(this.schedule),
				timezone: this.timezone,
				notify: this.notify,
			})
			return { assignment: response.data.ocs.data.assignment, title: this.title.trim() }
		},

		async update() {
			const params = {
				prompt: this.prompt.trim(),
				notify: this.notify,
			}
			const recurrence = buildRecurrence(this.schedule)
			// a custom rule is kept as it is
			if (recurrence !== null) {
				params.recurrence = recurrence
			}
			const response = await axios.patch(generateOcsUrl(`/apps/assistant/assignments/${this.assignment.id}`), params)
			const assignment = response.data.ocs.data.assignment
			const title = this.title.trim()
			if (title !== this.assignmentTitle && assignment.session_id !== null) {
				await axios.patch(generateOcsUrl('/apps/assistant/chat/update_session'), {
					sessionId: assignment.session_id,
					title,
				})
			}
			return { assignment, title }
		},
	},
}
</script>

<style lang="scss" scoped>
.assignment-form {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 3);
	padding-bottom: calc(var(--default-grid-baseline) * 2);

	&__templates {
		display: flex;
		flex-direction: column;
		gap: var(--default-grid-baseline);
	}

	&__label {
		color: var(--color-text-maxcontrast);
	}

	&__template-list {
		display: flex;
		flex-wrap: wrap;
		gap: calc(var(--default-grid-baseline) * 2);
	}

	&__schedule {
		display: flex;
		flex-wrap: wrap;
		align-items: flex-end;
		gap: calc(var(--default-grid-baseline) * 2);
	}

	// NcSelect brings its own bottom margin
	& &__select {
		width: 100%;
		margin: 0;
	}

	&__schedule &__select {
		flex: 1 1 0;
		min-width: 0;
	}

	&__time {
		flex: 0 0 calc(var(--default-grid-baseline) * 40);
	}

	&__hint {
		margin: 0;
		color: var(--color-text-maxcontrast);
		font-size: var(--font-size-small);
	}
}
</style>
