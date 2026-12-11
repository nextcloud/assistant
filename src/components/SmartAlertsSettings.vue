<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="smart-alerts">
		<h3>{{ t('assistant', 'Smart alerts') }}</h3>
		<p>{{ t('assistant', 'Get a notification when a new or changed file in one of your folders matches what you describe. The assistant reads these files to check them, at most {max} times a day.', { max: maxChecksPerDay }) }}</p>
		<p v-if="!available" class="smart-alerts__hint">
			{{ t('assistant', 'No AI provider for text generation is available at the moment, so your alerts are not checked. You can still remove them.') }}
		</p>
		<p v-if="alerts.length === 0 && form === null" class="smart-alerts__hint">
			{{ t('assistant', 'No alerts yet') }}
		</p>
		<ul v-if="alerts.length > 0" class="smart-alerts__list">
			<li v-for="alert in alerts" :key="alert.id" class="smart-alerts__alert">
				<div class="smart-alerts__alert-text" :class="{ 'smart-alerts__alert-text--paused': !alert.enabled }">
					<span>{{ alert.condition }}</span>
					<span class="smart-alerts__hint">
						{{ describe(alert) }}
					</span>
				</div>
				<NcCheckboxRadioSwitch type="switch"
					:model-value="alert.enabled"
					:disabled="saving"
					:aria-label="t('assistant', 'Check files for “{condition}”', { condition: alert.condition }, undefined, plain)"
					@update:model-value="onToggle(alert, $event)" />
				<NcButton variant="tertiary"
					size="small"
					:aria-label="t('assistant', 'Remove alert “{condition}”', { condition: alert.condition }, undefined, plain)"
					:title="t('assistant', 'Remove')"
					:disabled="saving"
					@click="onDelete(alert)">
					<template #icon>
						<NcIconSvgWrapper class="smart-alerts__muted-icon" :svg="deleteSvg" :size="16" />
					</template>
				</NcButton>
			</li>
		</ul>

		<form v-if="form !== null" class="smart-alerts__form" @submit.prevent="onSave">
			<div class="smart-alerts__folder">
				<NcButton variant="secondary" :disabled="saving" @click="onPickFolder">
					<template #icon>
						<NcIconSvgWrapper :svg="folderSvg" :size="20" />
					</template>
					{{ form.folderPath === '' ? t('assistant', 'Choose folder') : t('assistant', 'Change folder') }}
				</NcButton>
				<span v-if="form.folderPath !== ''">{{ form.folderPath }}</span>
			</div>
			<NcTextField v-model="form.condition"
				:label="t('assistant', 'What do you want to know about?')"
				:placeholder="t('assistant', 'For example: contracts that mention a termination clause')"
				:disabled="saving"
				:maxlength="500"
				required />
			<NcTextField v-model="form.keywords"
				:label="t('assistant', 'Keywords (optional)')"
				:disabled="saving" />
			<p class="smart-alerts__hint">
				{{ t('assistant', 'Separate them with commas. Only files that contain one of them are checked, which saves AI use.') }}
			</p>
			<div class="smart-alerts__form-buttons">
				<NcButton variant="primary" type="submit" :disabled="saving || form.folderPath === '' || form.condition.trim() === ''">
					{{ t('assistant', 'Add alert') }}
				</NcButton>
				<NcButton variant="tertiary" :disabled="saving" @click="form = null">
					{{ t('assistant', 'Cancel') }}
				</NcButton>
			</div>
		</form>
		<NcButton v-else-if="available && alerts.length < maxAlerts"
			variant="tertiary"
			size="small"
			@click="form = { folderPath: '', condition: '', keywords: '' }">
			<template #icon>
				<NcIconSvgWrapper class="smart-alerts__muted-icon" :svg="addSvg" :size="16" />
			</template>
			{{ t('assistant', 'Add alert') }}
		</NcButton>
		<p v-else-if="available" class="smart-alerts__hint">
			{{ n('assistant', 'You can add at most {n} alert. Remove one to add another.', 'You can add at most {n} alerts. Remove one to add another.', maxAlerts, { n: maxAlerts }) }}
		</p>
	</div>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcTextField from '@nextcloud/vue/components/NcTextField'

import addSvg from '@material-symbols/svg-700/outlined/add.svg?raw'
import deleteSvg from '@material-symbols/svg-700/outlined/delete.svg?raw'
import folderSvg from '@material-symbols/svg-700/outlined/folder.svg?raw'

import axios from '@nextcloud/axios'
import { getFilePickerBuilder, showError, showSuccess } from '@nextcloud/dialogs'
import { generateOcsUrl } from '@nextcloud/router'

const ALERTS_URL = '/apps/assistant/api/v1/smart-alerts'

export default {
	name: 'SmartAlertsSettings',

	components: {
		NcButton,
		NcCheckboxRadioSwitch,
		NcIconSvgWrapper,
		NcTextField,
	},

	props: {
		initialState: {
			type: Object,
			required: true,
		},
	},

	data() {
		return {
			available: this.initialState.available,
			alerts: this.initialState.alerts,
			maxAlerts: this.initialState.maxAlerts,
			maxChecksPerDay: this.initialState.maxChecksPerDay,
			// user content in translated strings is shown as text, so it must not be escaped
			plain: { escape: false, sanitize: false },
			// the alert being added, or null
			form: null,
			saving: false,
			addSvg,
			deleteSvg,
			folderSvg,
		}
	},

	methods: {
		/**
		 * The folder and the keywords of an alert, in one line
		 *
		 * @param {object} alert the alert
		 * @return {string}
		 */
		describe(alert) {
			const folder = alert.folderPath ?? t('assistant', 'Folder not found')
			const parts = alert.keywords.length > 0
				? [folder, t('assistant', 'Keywords: {keywords}', { keywords: alert.keywords.join(', ') }, undefined, this.plain)]
				: [folder]
			if (!alert.enabled) {
				parts.push(t('assistant', 'Paused'))
			}
			return parts.join(' · ')
		},
		async onPickFolder() {
			const picker = getFilePickerBuilder(t('assistant', 'Choose a folder to watch'))
				.setMultiSelect(false)
				.allowDirectories(true)
				.setMimeTypeFilter(['httpd/unix-directory'])
				.addButton({
					id: 'choose-smart-alert-folder',
					label: t('assistant', 'Select'),
					variant: 'primary',
					callback: (nodes) => {
						if (nodes?.[0]?.path) {
							this.form.folderPath = nodes[0].path
						}
					},
				})
				.build()
			try {
				await picker.pick()
			} catch (error) {
				// closed without choosing
			}
		},
		async onSave() {
			const keywords = this.form.keywords.split(',').map(keyword => keyword.trim()).filter(keyword => keyword !== '')
			const alert = await this.request('post', ALERTS_URL, {
				folderPath: this.form.folderPath,
				condition: this.form.condition,
				keywords,
			})
			if (alert) {
				this.alerts.push(alert)
				this.form = null
				showSuccess(t('assistant', 'Alert added'))
			}
		},
		async onToggle(alert, enabled) {
			const updated = await this.request('put', `${ALERTS_URL}/${alert.id}`, { enabled })
			if (updated) {
				this.alerts.splice(this.alerts.indexOf(alert), 1, updated)
			}
		},
		async onDelete(alert) {
			if (await this.request('delete', `${ALERTS_URL}/${alert.id}`) !== undefined) {
				this.alerts = this.alerts.filter(a => a.id !== alert.id)
				showSuccess(t('assistant', 'Alert removed'))
			}
		},
		/**
		 * Send a request to the smart alerts API
		 *
		 * @param {string} method HTTP method
		 * @param {string} path path below the OCS root
		 * @param {object|undefined} body request body
		 * @return {Promise<object|null|undefined>} the alert in the response, null if there is none, undefined on error
		 */
		async request(method, path, body = undefined) {
			this.saving = true
			try {
				const response = await axios({ method, url: generateOcsUrl(path), data: body })
				return response.data.ocs.data.alert ?? null
			} catch (error) {
				showError(error.response?.data?.ocs?.data?.error ?? t('assistant', 'Failed to save the alert'))
				return undefined
			} finally {
				this.saving = false
			}
		},
	},
}
</script>

<style scoped lang="scss">
.smart-alerts {
	max-width: 800px;
	margin-top: calc(var(--default-grid-baseline) * 3);

	&__hint {
		color: var(--color-text-maxcontrast);
	}

	&__list {
		margin-block: calc(var(--default-grid-baseline) * 2);
	}

	&__alert,
	&__folder,
	&__form-buttons {
		display: flex;
		align-items: center;
		gap: calc(var(--default-grid-baseline) * 2);
	}

	&__alert {
		padding-block: var(--default-grid-baseline);
	}

	&__alert-text {
		display: flex;
		flex-direction: column;
		flex: 1;
		min-width: 0;
		overflow-wrap: anywhere;

		&--paused > :first-child {
			color: var(--color-text-maxcontrast);
		}
	}

	// muted icons that get the full text color on hover and focus of their button
	&__muted-icon {
		color: var(--color-text-maxcontrast);
	}

	.button-vue:hover &__muted-icon,
	.button-vue:focus-visible &__muted-icon {
		color: var(--color-main-text);
	}

	// an indented side line instead of a box
	&__form {
		display: flex;
		flex-direction: column;
		gap: calc(var(--default-grid-baseline) * 2);
		margin-top: calc(var(--default-grid-baseline) * 2);
		padding-inline-start: calc(var(--default-grid-baseline) * 4);
		border-inline-start: 2px solid var(--color-border);
	}
}
</style>
