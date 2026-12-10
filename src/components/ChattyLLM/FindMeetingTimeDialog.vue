<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcDialog :name="t('assistant', 'Find a meeting time')"
		size="normal"
		@update:open="$emit('close')">
		<form id="assistant-meeting-time-form" class="meeting-time__form" @submit.prevent="findSlots">
			<p class="meeting-time__hint">
				{{ t('assistant', 'Only free and busy times are checked. Nothing is sent until you choose a time.') }}
			</p>
			<NcSelectUsers v-model="attendees"
				:options="userOptions"
				:input-label="t('assistant', 'People')"
				:loading="searching"
				multiple
				@search="searchUsers" />
			<NcTextField v-model="title"
				:label="t('assistant', 'Title')"
				:placeholder="t('assistant', 'Meeting')" />
			<div class="meeting-time__row">
				<NcSelect v-model="duration"
					:options="durationOptions"
					:input-label="t('assistant', 'Duration')"
					:clearable="false" />
				<NcSelect v-model="range"
					:options="rangeOptions"
					:input-label="t('assistant', 'When')"
					:clearable="false" />
			</div>
		</form>
		<div v-if="loading || error || result" class="meeting-time__results" aria-live="polite">
			<NcLoadingIcon v-if="loading" :name="t('assistant', 'Checking availability…')" />
			<p v-else-if="error" class="meeting-time__hint meeting-time__hint--error">
				{{ error }}
			</p>
			<p v-else-if="result.slots.length === 0" class="meeting-time__hint">
				{{ t('assistant', 'There is no time when everyone is free. Try a shorter meeting or another week.') }}
			</p>
			<ul v-else>
				<li v-for="slot in result.slots" :key="slot.start" class="meeting-time__slot">
					<div class="meeting-time__slot-text">
						<span>{{ formatSlot(slot) }}</span>
						<span v-if="otherLocalTimes(slot)" class="meeting-time__hint">
							{{ otherLocalTimes(slot) }}
						</span>
						<span v-if="slot.outsideWorkingHours.length > 0" class="meeting-time__hint meeting-time__hint--warning">
							{{ t('assistant', 'Outside working hours for {names}', { names: participantNames(slot.outsideWorkingHours) }) }}
						</span>
					</div>
					<span v-if="slot.start === sentStart" class="meeting-time__sent">
						{{ t('assistant', 'Invitation sent') }}
						<a :href="calendarUrl(slot)">{{ t('assistant', 'Open Calendar') }}</a>
					</span>
					<NcButton v-else
						class="meeting-time__send"
						variant="tertiary"
						size="small"
						:disabled="sending || sentStart !== null"
						@click="sendInvitation(slot)">
						<template #icon>
							<NcIconSvgWrapper class="meeting-time__send-icon" :svg="sendSvg" :size="16" />
						</template>
						{{ t('assistant', 'Send invitation') }}
					</NcButton>
				</li>
			</ul>
		</div>
		<template #actions>
			<NcButton variant="primary"
				type="submit"
				form="assistant-meeting-time-form"
				:disabled="attendees.length === 0 || loading">
				{{ t('assistant', 'Find times') }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<script>
import SendSvg from '@material-symbols/svg-700/outlined/send.svg?raw'

import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcSelectUsers from '@nextcloud/vue/components/NcSelectUsers'
import NcTextField from '@nextcloud/vue/components/NcTextField'

import axios from '@nextcloud/axios'
import { getCurrentUser } from '@nextcloud/auth'
import { showError } from '@nextcloud/dialogs'
import { getCanonicalLocale, getFirstDay } from '@nextcloud/l10n'
import { generateOcsUrl, generateUrl } from '@nextcloud/router'

const DAY = 24 * 60 * 60 * 1000

export default {
	name: 'FindMeetingTimeDialog',

	components: {
		NcButton,
		NcDialog,
		NcIconSvgWrapper,
		NcLoadingIcon,
		NcSelect,
		NcSelectUsers,
		NcTextField,
	},

	emits: ['close'],

	data() {
		const durationOptions = [
			{ minutes: 30, label: t('assistant', '30 minutes') },
			{ minutes: 60, label: t('assistant', '1 hour') },
			{ minutes: 90, label: t('assistant', '1.5 hours') },
			{ minutes: 120, label: t('assistant', '2 hours') },
		]
		const rangeOptions = [
			{ id: 'this-week', label: t('assistant', 'This week') },
			{ id: 'next-week', label: t('assistant', 'Next week') },
			{ id: 'next-14-days', label: t('assistant', 'Next 14 days') },
		]
		return {
			sendSvg: SendSvg,
			attendees: [],
			userOptions: [],
			searching: false,
			lastSearch: '',
			title: '',
			durationOptions,
			duration: durationOptions[1],
			rangeOptions,
			range: rangeOptions[1],
			loading: false,
			error: null,
			result: null,
			sending: false,
			sentStart: null,
		}
	},

	watch: {
		// results only fit the people, duration and range they were found for
		attendees: 'clearResult',
		duration: 'clearResult',
		range: 'clearResult',
	},

	methods: {
		clearResult() {
			this.result = null
			this.error = null
		},

		async searchUsers(search) {
			this.lastSearch = search
			if (search === '') {
				return
			}
			this.searching = true
			try {
				const response = await axios.get(generateOcsUrl('core/autocomplete/get'), {
					params: { search, itemType: 'assistant', itemId: '', shareTypes: [0], limit: 10 },
				})
				if (search === this.lastSearch) {
					this.userOptions = response.data.ocs.data
						.filter(user => user.id !== getCurrentUser().uid)
						.map(user => ({ id: user.id, user: user.id, displayName: user.label, subname: user.subline }))
				}
			} catch (error) {
				console.error(error)
			} finally {
				this.searching = false
			}
		},

		getRange() {
			const now = new Date()
			const weekStart = new Date(now.getFullYear(), now.getMonth(), now.getDate() - (now.getDay() - getFirstDay() + 7) % 7)
			switch (this.range.id) {
				case 'this-week':
					return [now, new Date(weekStart.getTime() + 7 * DAY)]
				case 'next-week':
					return [new Date(weekStart.getTime() + 7 * DAY), new Date(weekStart.getTime() + 14 * DAY)]
				default:
					return [now, new Date(now.getTime() + 14 * DAY)]
			}
		},

		async findSlots() {
			if (this.attendees.length === 0 || this.loading) {
				return
			}
			const [start, end] = this.getRange()
			this.loading = true
			this.error = null
			this.result = null
			this.sentStart = null
			try {
				const response = await axios.get(generateOcsUrl('apps/assistant/api/v1/meeting-time/slots'), {
					params: {
						userIds: this.attendees.map(attendee => attendee.id),
						duration: this.duration.minutes,
						start: Math.floor(start.getTime() / 1000),
						end: Math.floor(end.getTime() / 1000),
					},
				})
				this.result = response.data.ocs.data
			} catch (error) {
				console.error(error)
				this.error = error.response?.data?.ocs?.data?.error ?? t('assistant', 'Could not check the availability')
			} finally {
				this.loading = false
			}
		},

		async sendInvitation(slot) {
			this.sending = true
			try {
				await axios.post(generateOcsUrl('apps/assistant/api/v1/meeting-time/event'), {
					userIds: this.attendees.map(attendee => attendee.id),
					start: slot.start,
					end: slot.end,
					title: this.title,
				})
				this.sentStart = slot.start
			} catch (error) {
				console.error(error)
				showError(error.response?.data?.ocs?.data?.error ?? t('assistant', 'Could not create the event'))
			} finally {
				this.sending = false
			}
		},

		formatTime(timestamp, timeZone, options) {
			return new Intl.DateTimeFormat(getCanonicalLocale(), { timeZone, ...options }).format(new Date(timestamp * 1000))
		},

		// slots are shown in the time zone of the current user, who comes first in the participants
		formatSlot(slot) {
			return new Intl.DateTimeFormat(getCanonicalLocale(), {
				timeZone: this.result.participants[0].timezone,
				weekday: 'short',
				month: 'short',
				day: 'numeric',
				hour: 'numeric',
				minute: '2-digit',
			}).formatRange(new Date(slot.start * 1000), new Date(slot.end * 1000))
		},

		otherLocalTimes(slot) {
			const [me, ...others] = this.result.participants
			const dayIn = timeZone => this.formatTime(slot.start, timeZone, { weekday: 'short' })
			const timeIn = timeZone => this.formatTime(slot.start, timeZone, { hour: 'numeric', minute: '2-digit' })
			return others
				.filter(participant => dayIn(participant.timezone) !== dayIn(me.timezone) || timeIn(participant.timezone) !== timeIn(me.timezone))
				.map(participant => t('assistant', '{name} {time}', {
					name: participant.displayName,
					time: dayIn(participant.timezone) === dayIn(me.timezone)
						? timeIn(participant.timezone)
						: dayIn(participant.timezone) + ' ' + timeIn(participant.timezone),
				}))
				.join(' · ')
		},

		participantNames(userIds) {
			return this.result.participants
				.filter(participant => userIds.includes(participant.userId))
				.map(participant => participant.userId === getCurrentUser().uid ? t('assistant', 'you') : participant.displayName)
				.join(', ')
		},

		calendarUrl(slot) {
			// the Calendar app expects the date as YYYY-MM-DD, which is the Canadian English format
			const date = new Intl.DateTimeFormat('en-CA', { timeZone: this.result.participants[0].timezone }).format(new Date(slot.start * 1000))
			return generateUrl('/apps/calendar/timeGridWeek/{date}', { date })
		},
	},
}
</script>

<style lang="scss" scoped>
.meeting-time {
	&__form {
		display: flex;
		flex-direction: column;
		gap: calc(2 * var(--default-grid-baseline));
	}

	&__row {
		display: flex;
		flex-wrap: wrap;
		gap: calc(2 * var(--default-grid-baseline));

		> * {
			flex: 1 1 200px;
		}
	}

	&__hint {
		color: var(--color-text-maxcontrast);

		&--error {
			color: var(--color-error-text);
		}

		&--warning {
			color: var(--color-warning-text);
		}
	}

	&__results {
		margin-top: calc(4 * var(--default-grid-baseline));
		padding-inline-start: calc(3 * var(--default-grid-baseline));
		border-inline-start: 2px solid var(--color-border);
	}

	&__slot {
		display: flex;
		align-items: center;
		justify-content: space-between;
		flex-wrap: wrap;
		gap: var(--default-grid-baseline) calc(2 * var(--default-grid-baseline));
		padding-block: var(--default-grid-baseline);
	}

	&__slot-text {
		display: flex;
		flex-direction: column;
		min-width: 0;
	}

	&__sent {
		display: flex;
		gap: calc(2 * var(--default-grid-baseline));
		color: var(--color-success-text);

		a {
			color: var(--color-main-text);
			text-decoration: underline;
		}
	}

	&__send-icon {
		color: var(--color-text-maxcontrast);
	}

	&__send:hover &__send-icon,
	&__send:focus-visible &__send-icon {
		color: var(--color-main-text);
	}
}
</style>
