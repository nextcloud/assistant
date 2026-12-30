<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<!-- no close button: the assistant can access everything until the user chooses; after a failed
		save it can be closed, so the chat stays usable and the dialog comes back next time -->
	<NcDialog v-if="agentId !== null"
		:open="open"
		:name="t('assistant', 'Choose what your assistant can access')"
		size="normal"
		:no-close="!closable"
		@update:open="open = $event">
		<div class="scope-onboarding">
			<p id="scope-onboarding-description">
				{{ t('assistant', 'This applies to chat, scheduled tasks and connected MCP clients. You can change it at any time in the settings.') }}
			</p>
			<div role="radiogroup" aria-labelledby="scope-onboarding-description">
				<NcCheckboxRadioSwitch v-model="access"
					type="radio"
					value="everything"
					name="scope-onboarding-access">
					{{ t('assistant', 'Keep access to everything') }}
				</NcCheckboxRadioSwitch>
				<NcCheckboxRadioSwitch v-model="access"
					type="radio"
					value="chosen"
					name="scope-onboarding-access">
					{{ t('assistant', 'Only what I choose') }}
				</NcCheckboxRadioSwitch>
			</div>
			<div v-if="access === 'chosen'" class="scope-onboarding__chosen">
				<p>{{ limitedAccessHint }}</p>
				<fieldset>
					<legend>{{ t('assistant', 'Quick start') }}</legend>
					<NcCheckboxRadioSwitch v-model="files">
						{{ t('assistant', 'My files') }}
					</NcCheckboxRadioSwitch>
					<NcCheckboxRadioSwitch v-if="mailAvailable" v-model="mail">
						{{ t('assistant', 'My email') }}
					</NcCheckboxRadioSwitch>
					<NcCheckboxRadioSwitch v-model="calendars">
						{{ t('assistant', 'My calendars') }}
					</NcCheckboxRadioSwitch>
				</fieldset>
				<NcButton :href="settingsUrl" target="_blank">
					{{ t('assistant', 'Open scope settings') }}
				</NcButton>
			</div>
		</div>
		<template #actions>
			<NcButton variant="primary"
				:disabled="saving || access === ''"
				@click="onGetStarted">
				{{ t('assistant', 'Get started') }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'

import axios from '@nextcloud/axios'
import { showError } from '@nextcloud/dialogs'
import { loadState } from '@nextcloud/initial-state'
import { generateOcsUrl, generateUrl } from '@nextcloud/router'
import { getLimitedAccessHint } from '../../agentScope.js'

export default {
	name: 'AgentScopeOnboarding',

	components: {
		NcButton,
		NcCheckboxRadioSwitch,
		NcDialog,
	},

	data() {
		return {
			agentId: null,
			open: false,
			saving: false,
			closable: false,
			// 'everything' or 'chosen', empty until the user picks one
			access: '',
			files: true,
			mail: false,
			calendars: false,
			mailAvailable: loadState('assistant', 'agent_scope_mail_available', false),
			limitedAccessHint: getLimitedAccessHint(),
			settingsUrl: generateUrl('/settings/user/ai') + '#agent-scope',
		}
	},

	async mounted() {
		// the scope may be chosen in the settings, which open in another tab; added before
		// waiting for the agent, so that unmounting meanwhile removes it
		window.addEventListener('focus', this.onWindowFocus)
		try {
			const agent = await this.getAgent()
			this.agentId = agent.id
			this.open = agent.isUnrestricted === null
		} catch (error) {
			// without the agent there is no scope to choose, the chat still works
			console.error('Could not get the agent', error)
		}
	},

	beforeUnmount() {
		window.removeEventListener('focus', this.onWindowFocus)
	},

	methods: {
		async getAgent() {
			const response = await axios.get(generateOcsUrl('/apps/assistant/api/v1/agent'))
			return response.data.ocs.data.agent
		},

		async onWindowFocus() {
			if (!this.open || this.saving) {
				return
			}
			try {
				if ((await this.getAgent()).isUnrestricted !== null) {
					this.open = false
				}
			} catch (error) {
				console.error('Could not get the agent', error)
			}
		},

		getQuickStartEntries() {
			const entries = []
			if (this.files) {
				entries.push({ app: 'files' })
			}
			if (this.mail && this.mailAvailable) {
				entries.push({ app: 'mail' })
			}
			if (this.calendars) {
				entries.push({ app: 'calendar' })
			}
			return entries
		},

		async onGetStarted() {
			const choice = this.access === 'everything'
				? { isUnrestricted: true }
				: { isUnrestricted: false, entries: this.getQuickStartEntries() }
			this.saving = true
			try {
				// a choice made in the settings meanwhile is kept
				await axios.put(generateOcsUrl('/apps/assistant/api/v1/scope/{agentId}', { agentId: this.agentId }), { ...choice, onlyIfUnset: true })
				this.open = false
			} catch (error) {
				console.error('Could not set the scope', error)
				showError(error?.response?.data?.ocs?.data?.error ?? t('assistant', 'Could not set the scope'))
				this.closable = true
			} finally {
				this.saving = false
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.scope-onboarding {
	display: flex;
	flex-direction: column;
	align-items: flex-start;
	gap: 12px;
	padding-bottom: 8px;

	&__chosen {
		display: flex;
		flex-direction: column;
		align-items: flex-start;
		gap: 12px;
	}

	legend {
		font-weight: bold;
	}
}
</style>
