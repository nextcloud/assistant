<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcDialog :name="t('assistant', 'Create event')"
		:open="true"
		size="normal"
		@update:open="onUpdateOpen">
		<form id="assistant-event-form" class="answer-dialog" @submit.prevent="create">
			<NcTextField v-model="title"
				:label="t('assistant', 'Title')"
				:disabled="creating"
				:maxlength="255"
				required />
			<NcCheckboxRadioSwitch v-model="allDay" type="switch" :disabled="creating">
				{{ t('assistant', 'All day') }}
			</NcCheckboxRadioSwitch>
			<div class="answer-dialog__row">
				<NcDateTimePickerNative v-model="start"
					:type="allDay ? 'date' : 'datetime-local'"
					:label="allDay ? t('assistant', 'From') : t('assistant', 'Start')"
					:disabled="creating"
					class="answer-dialog__date"
					@update:model-value="onStartChange" />
				<NcDateTimePickerNative v-model="end"
					:type="allDay ? 'date' : 'datetime-local'"
					:label="allDay ? t('assistant', 'To') : t('assistant', 'End')"
					:min="start"
					:disabled="creating"
					class="answer-dialog__date" />
			</div>
			<NcSelect v-model="calendar"
				:input-label="t('assistant', 'Calendar')"
				:options="calendars"
				label="displayName"
				:loading="loadingCalendars"
				:disabled="creating"
				:placeholder="t('assistant', 'Choose a calendar')"
				:clearable="false" />
			<NcNoteCard v-if="loadError" type="error">
				{{ loadError }}
			</NcNoteCard>
			<NcNoteCard v-else-if="!datesValid" type="warning">
				{{ t('assistant', 'The end must be after the start') }}
			</NcNoteCard>
			<p class="answer-dialog__hint">
				{{ t('assistant', 'The answer is added as the event description.') }}
			</p>
		</form>
		<template #actions>
			<NcButton variant="tertiary"
				:disabled="creating"
				@click="$emit('close')">
				{{ t('assistant', 'Cancel') }}
			</NcButton>
			<NcButton variant="primary"
				type="submit"
				form="assistant-event-form"
				:disabled="!canCreate">
				<template v-if="creating" #icon>
					<NcLoadingIcon :size="20" />
				</template>
				{{ t('assistant', 'Create event') }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'

import { showError, showSuccess } from '@nextcloud/dialogs'
import { generateUrl } from '@nextcloud/router'

import { createCalendarEvent, fetchWritableCalendars } from './answerActions.js'

const HOUR = 60 * 60 * 1000

/**
 * @return {Date} The next full hour
 */
function nextFullHour() {
	const date = new Date(Date.now() + HOUR)
	date.setMinutes(0, 0, 0)
	return date
}

export default {
	name: 'CreateEventDialog',

	components: {
		NcButton,
		NcCheckboxRadioSwitch,
		NcDateTimePickerNative,
		NcDialog,
		NcLoadingIcon,
		NcNoteCard,
		NcSelect,
		NcTextField,
	},

	props: {
		initialTitle: {
			type: String,
			default: '',
		},
		description: {
			type: String,
			required: true,
		},
	},

	emits: ['close'],

	data() {
		const start = nextFullHour()
		return {
			title: this.initialTitle,
			allDay: false,
			start,
			end: new Date(start.getTime() + HOUR),
			calendars: [],
			calendar: null,
			loadingCalendars: true,
			loadError: null,
			creating: false,
		}
	},

	computed: {
		datesValid() {
			if (!this.start || !this.end) {
				return false
			}
			return this.allDay ? this.end >= this.start : this.end > this.start
		},
		canCreate() {
			return !this.creating && this.title.trim() !== '' && this.calendar !== null && this.datesValid
		},
	},

	async mounted() {
		try {
			this.calendars = await fetchWritableCalendars()
			this.calendar = this.calendars[0] ?? null
			if (this.calendars.length === 0) {
				this.loadError = t('assistant', 'You have no calendar to add an event to')
			}
		} catch (error) {
			console.error('fetchWritableCalendars error:', error)
			this.loadError = t('assistant', 'Could not load your calendars')
		} finally {
			this.loadingCalendars = false
		}
	},

	methods: {
		onUpdateOpen(open) {
			if (!open && !this.creating) {
				this.$emit('close')
			}
		},
		onStartChange(start) {
			// keep the duration when the start moves
			if (start && this.end && this.end <= start) {
				this.end = new Date(start.getTime() + (this.allDay ? 0 : HOUR))
			}
		},
		async create() {
			if (!this.canCreate) {
				return
			}
			this.creating = true
			try {
				// all-day events end on the day after the last day
				const end = this.allDay ? new Date(this.end.getFullYear(), this.end.getMonth(), this.end.getDate() + 1) : this.end
				await createCalendarEvent(this.calendar.url, {
					title: this.title.trim(),
					description: this.description,
					start: this.start,
					end,
					allDay: this.allDay,
				})
				const day = [this.start.getFullYear(), String(this.start.getMonth() + 1).padStart(2, '0'), String(this.start.getDate()).padStart(2, '0')].join('-')
				const url = generateUrl('/apps/calendar/timeGridDay/{day}', { day })
				showSuccess(t('assistant', 'Event created in "{calendar}". Click to open the calendar.', { calendar: this.calendar.displayName }), {
					onClick: () => window.open(url, '_blank', 'noopener'),
				})
				this.$emit('close')
			} catch (error) {
				console.error('createCalendarEvent error:', error)
				showError(t('assistant', 'Could not create the event'))
			} finally {
				this.creating = false
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.answer-dialog {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 3);
	padding-bottom: calc(var(--default-grid-baseline) * 2);

	&__row {
		display: flex;
		flex-wrap: wrap;
		gap: calc(var(--default-grid-baseline) * 3);
	}

	&__date {
		flex: 1 1 200px;
	}

	&__hint {
		color: var(--color-text-maxcontrast);
	}
}
</style>
