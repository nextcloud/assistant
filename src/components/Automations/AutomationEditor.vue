<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<section class="editor" :aria-labelledby="'automation-title-' + assignment.id">
		<div class="editor__header">
			<div class="editor__heading">
				<h3 :id="'automation-title-' + assignment.id" class="editor__title">
					{{ title }}
				</h3>
				<p v-if="nextRun !== ''" class="editor__next-run">
					{{ nextRun }}
				</p>
			</div>
			<NcActions :aria-label="t('assistant', 'Actions')" force-menu>
				<NcActionButton close-after-click @click="$emit('delete')">
					<template #icon>
						<TrashCanOutlineIcon :size="20" />
					</template>
					{{ t('assistant', 'Delete') }}
				</NcActionButton>
			</NcActions>
		</div>
		<form class="editor__form" @submit.prevent="save">
			<NcTextArea v-model="prompt"
				:label="t('assistant', 'What should the Assistant do?')"
				:error="promptIsEmpty"
				:helper-text="promptIsEmpty ? t('assistant', 'Describe what the Assistant should do.') : ''"
				resize="vertical"
				rows="5" />
			<div v-if="canEditSchedule" class="editor__schedule">
				<NcSelect v-model="repeat"
					class="editor__repeat"
					:input-label="t('assistant', 'Repeat')"
					:options="repeatOptions"
					:reduce="option => option.id"
					:clearable="false"
					:searchable="false" />
				<label class="editor__time">
					<span class="editor__time-label">{{ t('assistant', 'Time') }}</span>
					<input v-model="time" type="time" required>
				</label>
			</div>
			<p v-else class="editor__fixed-schedule">
				<strong>{{ t('assistant', 'Repeat') }}</strong>
				<span>{{ scheduleText }}</span>
				<span class="editor__hint">{{ t('assistant', 'This schedule can only be changed in a conversation with the Assistant.') }}</span>
			</p>
			<NcCheckboxRadioSwitch v-model="notify">
				{{ t('assistant', 'Notify me when it has finished') }}
			</NcCheckboxRadioSwitch>
			<div class="editor__footer">
				<NcButton :variant="needsApproval ? 'primary' : 'tertiary'" @click="$emit('open')">
					{{ needsApproval ? t('assistant', 'Review') : t('assistant', 'See all results') }}
				</NcButton>
				<NcButton v-if="isChanged"
					type="submit"
					:variant="needsApproval ? 'secondary' : 'primary'"
					:disabled="saving || promptIsEmpty || time === ''">
					<template v-if="saving" #icon>
						<NcLoadingIcon :size="20" />
					</template>
					{{ t('assistant', 'Save changes') }}
				</NcButton>
			</div>
		</form>
	</section>
</template>

<script>
import TrashCanOutlineIcon from 'vue-material-design-icons/TrashCanOutline.vue'

import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'

import { buildRecurrence, describeNextRun, describeSchedule, getRepeatChoices, getRepeatLabel, parseSchedule } from '../../automations.js'

export default {
	name: 'AutomationEditor',

	components: {
		NcActionButton,
		NcActions,
		NcButton,
		NcCheckboxRadioSwitch,
		NcLoadingIcon,
		NcSelect,
		NcTextArea,
		TrashCanOutlineIcon,
	},

	props: {
		/** The scheduled task */
		assignment: {
			type: Object,
			required: true,
		},
		title: {
			type: String,
			required: true,
		},
		needsApproval: {
			type: Boolean,
			default: false,
		},
		/** Whether the changes are being saved */
		saving: {
			type: Boolean,
			default: false,
		},
	},

	emits: [
		'delete',
		'open',
		// with the changed values, the page saves them: this editor may be closed before that is done
		'save',
	],

	data() {
		const { repeat, time } = parseSchedule(this.assignment)
		return {
			prompt: this.assignment.prompt,
			repeat,
			time,
			notify: this.assignment.notify,
		}
	},

	computed: {
		savedSchedule() {
			return parseSchedule(this.assignment)
		},
		canEditSchedule() {
			// 'once' has a date, which the form does not have
			return !['custom', 'once'].includes(this.savedSchedule.repeat)
		},
		scheduleText() {
			return describeSchedule(this.assignment)
		},
		repeatOptions() {
			return getRepeatChoices(this.savedSchedule.repeat).map(id => ({ id, label: getRepeatLabel(id) }))
		},
		nextRun() {
			// the server skips all runs until then
			return this.needsApproval
				? t('assistant', 'The next runs wait until you have answered.')
				: describeNextRun(this.assignment)
		},
		promptIsEmpty() {
			return this.prompt.trim() === ''
		},
		changes() {
			const changes = {}
			if (this.prompt !== this.assignment.prompt) {
				changes.prompt = this.prompt
			}
			if (this.canEditSchedule && (this.repeat !== this.savedSchedule.repeat || this.time !== this.savedSchedule.time)) {
				changes.recurrence = this.time === '' ? '' : buildRecurrence(this.repeat, this.time)
			}
			if (this.notify !== this.assignment.notify) {
				changes.notify = this.notify
			}
			return changes
		},
		isChanged() {
			return Object.keys(this.changes).length > 0
		},
	},

	watch: {
		// after saving and when the page is refreshed: keep what the user is changing, update the rest
		assignment(assignment, oldAssignment) {
			if (this.prompt === oldAssignment.prompt) {
				this.prompt = assignment.prompt
			}
			if (this.notify === oldAssignment.notify) {
				this.notify = assignment.notify
			}
			const oldSchedule = parseSchedule(oldAssignment)
			if (this.repeat === oldSchedule.repeat && this.time === oldSchedule.time) {
				const { repeat, time } = parseSchedule(assignment)
				this.repeat = repeat
				this.time = time
			}
		},
	},

	methods: {
		save() {
			if (this.saving || !this.isChanged || this.promptIsEmpty || this.time === '') {
				return
			}
			this.$emit('save', this.changes)
		},
	},
}
</script>

<style lang="scss" scoped>
.editor {
	box-sizing: border-box;
	padding: calc(var(--default-grid-baseline) * 4);
	border: 1px solid var(--color-border-dark);
	border-radius: var(--border-radius-container);

	&__header {
		display: flex;
		align-items: flex-start;
		gap: calc(var(--default-grid-baseline) * 2);
	}

	&__heading {
		flex: 1 1 auto;
		min-width: 0;
	}

	&__title {
		margin: 0;
		font-size: 18px;
		line-height: 26px;
		overflow-wrap: anywhere;
	}

	&__next-run,
	&__hint {
		color: var(--color-text-maxcontrast);
		font-size: var(--font-size-small, 13px);
	}

	&__form {
		display: flex;
		flex-direction: column;
		gap: calc(var(--default-grid-baseline) * 4);
		margin-top: calc(var(--default-grid-baseline) * 4);
	}

	&__schedule {
		display: flex;
		flex-wrap: wrap;
		gap: calc(var(--default-grid-baseline) * 4) calc(var(--default-grid-baseline) * 3);
	}

	&__repeat {
		flex: 2 1 200px;
		min-width: 0 !important;
		margin: 0 !important;
	}

	&__time {
		position: relative;
		flex: 1 1 110px;

		input {
			box-sizing: border-box;
			width: 100%;
			height: var(--default-clickable-area);
			margin: 0;
		}
	}

	// on the border of the field, like the label of the select next to it
	&__time-label {
		position: absolute;
		inset-block-start: -9px;
		inset-inline-start: 8px;
		padding-inline: 4px;
		background-color: var(--color-main-background);
		color: var(--color-text-maxcontrast);
		font-size: 13px;
		line-height: 18px;
	}

	&__fixed-schedule {
		display: flex;
		flex-direction: column;
	}

	&__footer {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		justify-content: space-between;
		gap: calc(var(--default-grid-baseline) * 2);
		min-height: var(--default-clickable-area);
	}
}
</style>
