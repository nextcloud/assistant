<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="talk-team-agents">
		<NcNoteCard type="info">
			{{ t('assistant', 'Team agents are dedicated Nextcloud user accounts with their own personality. Human users can invite them in Talk conversations, mention them and share items with them. Mentioning a team agent in a group conversation will cause it to reply in a private 1-1 Talk conversation between the team agent and the user. When a team agent is deleted, the related user can be deleted too.') }}
		</NcNoteCard>

		<ul class="talk-team-agents__list">
			<li v-for="teamAgent in teamAgents"
				:key="teamAgent.id"
				class="talk-team-agents__row">
				<NcAvatar :user="teamAgent.user_id"
					:hide-status="true"
					:disable-menu="true" />
				<div class="talk-team-agents__info">
					<span class="talk-team-agents__name">{{ teamAgent.display_name }}</span>
					<span class="talk-team-agents__uid">{{ teamAgent.user_id }}</span>
					<span v-if="teamAgent.status" class="talk-team-agents__status">{{ teamAgent.status }}</span>
					<span v-if="teamAgent.personality" class="talk-team-agents__personality">{{ teamAgent.personality }}</span>
				</div>
				<div class="talk-team-agents__actions">
					<NcButton variant="tertiary"
						:aria-label="t('assistant', 'Edit team agent')"
						@click="openEditModal(teamAgent)">
						<template #icon>
							<PencilIcon :size="16" />
						</template>
					</NcButton>
					<NcButton variant="tertiary"
						:aria-label="t('assistant', 'Delete team agent')"
						@click="onDeleteClicked(teamAgent)">
						<template #icon>
							<DeleteOutlineIcon :size="16" />
						</template>
					</NcButton>
				</div>
			</li>
			<li v-if="teamAgents.length === 0" class="talk-team-agents__empty">
				{{ t('assistant', 'No team agent configured yet') }}
			</li>
		</ul>

		<NcButton variant="secondary"
			@click="openCreateModal">
			<template #icon>
				<AccountPlusOutlineIcon :size="16" />
			</template>
			{{ t('assistant', 'Create a team agent') }}
		</NcButton>

		<!-- create modal -->
		<NcDialog v-if="showCreateModal"
			:name="t('assistant', 'Create a team agent')"
			size="normal"
			@closing="showCreateModal = false">
			<div class="talk-team-agents__form">
				<NcTextField v-model="newTeamAgent.name"
					:label="t('assistant', 'Team agent name')"
					:helper-text="t('assistant', 'The display name of the team agent\'s Nextcloud account, as it will appear in Talk')" />
				<NcTextField v-model="newTeamAgent.userId"
					:label="t('assistant', 'Account id')"
					:error="!teamAgentUserIdValid"
					:helper-text="t('assistant', 'The id of the team agent\'s Nextcloud account, created in the default database backend. Lowercase letters, digits, dot, dash, underscore and @ only.')" />
				<NcTextField v-model="newTeamAgent.status"
					:label="t('assistant', 'Status')"
					:maxlength="MAX_STATUS_LENGTH"
					:helper-text="t('assistant', 'Shown as the team agent\'s status message in Talk. Leave it empty to use the default status message. The team agent account always shows as online.')" />
				<NcRichContenteditable v-model="newTeamAgent.personality"
					class="text-field"
					:auto-complete="() => {}"
					:link-auto-complete="false"
					:aria-label="t('assistant', 'Team agent personality (system prompt)')"
					:placeholder="t('assistant', 'Describe the team agent\'s personality, tone, what it can do, in which language it should reply…')" />
				<NcCheckboxRadioSwitch v-model="newTeamAgent.restrictAccess" type="switch">
					{{ t('assistant', 'Restrict the use of this team agent to selected user accounts and groups') }}
				</NcCheckboxRadioSwitch>
				<template v-if="newTeamAgent.restrictAccess">
					<NcSelectUsers
						v-model="newTeamAgent.access"
						class="talk-team-agents__select"
						:multiple="true"
						:input-label="t('assistant', 'Allowed user accounts and groups')"
						:options="accessOptions"
						:loading="searchingAccess"
						@search="onSearchAccess" />
					<p class="talk-team-agents__access-hint">
						{{ newTeamAgent.access.length === 0
							? t('assistant', 'Nobody can use this team agent until you select at least one user account or group.')
							: t('assistant', 'Only the selected user accounts and groups can use this team agent.') }}
					</p>
				</template>
				<p v-else class="talk-team-agents__access-hint">
					{{ t('assistant', 'Every user can use this team agent.') }}
				</p>
			</div>
			<template #actions>
				<NcButton variant="secondary"
					:disabled="creating"
					@click="showCreateModal = false">
					{{ t('assistant', 'Cancel') }}
				</NcButton>
				<NcButton variant="primary"
					:disabled="creating || !newTeamAgent.name || !newTeamAgent.userId || !teamAgentUserIdValid"
					@click="createTeamAgent">
					{{ creating ? t('assistant', 'Creating…') : t('assistant', 'Create') }}
				</NcButton>
			</template>
		</NcDialog>

		<!-- edit modal -->
		<NcDialog v-if="showEditModal"
			:name="t('assistant', 'Edit team agent')"
			size="normal"
			@closing="showEditModal = false">
			<div class="talk-team-agents__form">
				<NcTextField v-model="editingTeamAgentData.display_name"
					:label="t('assistant', 'Team agent')"
					:readonly="true" />
				<NcRichContenteditable v-model="editingTeamAgentData.personality"
					class="text-field"
					:auto-complete="() => {}"
					:link-auto-complete="false"
					:aria-label="t('assistant', 'Team agent personality (system prompt)')"
					:placeholder="t('assistant', 'Describe the team agent\'s personality, tone, what it can do, in which language it should reply…')" />
				<NcTextField v-model="editingTeamAgentData.status"
					:label="t('assistant', 'Status')"
					:maxlength="MAX_STATUS_LENGTH"
					:helper-text="t('assistant', 'Shown as the team agent\'s status message. Leave it empty to use the default status message. The team agent account always shows as online.')" />
				<NcCheckboxRadioSwitch v-model="editingTeamAgentData.restrictAccess" type="switch">
					{{ t('assistant', 'Restrict the use of this team agent to selected user accounts and groups') }}
				</NcCheckboxRadioSwitch>
				<template v-if="editingTeamAgentData.restrictAccess">
					<NcSelectUsers
						v-model="editingTeamAgentData.access"
						class="talk-team-agents__select"
						:multiple="true"
						:input-label="t('assistant', 'Allowed user accounts and groups')"
						:options="accessOptions"
						:loading="searchingAccess"
						@search="onSearchAccess" />
					<p class="talk-team-agents__access-hint">
						{{ editingTeamAgentData.access.length === 0
							? t('assistant', 'Nobody can use this team agent until you select at least one user account or group.')
							: t('assistant', 'Only the selected user accounts and groups can use this team agent.') }}
					</p>
				</template>
				<p v-else class="talk-team-agents__access-hint">
					{{ t('assistant', 'Every user can use this team agent.') }}
				</p>
			</div>
			<template #actions>
				<NcButton variant="secondary"
					@click="showEditModal = false">
					{{ t('assistant', 'Cancel') }}
				</NcButton>
				<NcButton variant="primary"
					:disabled="saving"
					@click="saveTeamAgent">
					{{ saving ? t('assistant', 'Saving…') : t('assistant', 'Save') }}
				</NcButton>
			</template>
		</NcDialog>

		<!-- delete confirmation -->
		<NcDialog v-if="deletingTeamAgent"
			:name="t('assistant', 'Delete team agent')"
			size="normal"
			@closing="deletingTeamAgent = null">
			<p>
				{{ t('assistant', 'Delete the team agent "{teamAgentName}"?', { teamAgentName: deletingTeamAgent.display_name }) }}
			</p>
			<p>
				<NcCheckboxRadioSwitch v-model="alsoDeleteUser" type="switch">
					{{ t('assistant', 'Also delete the related Nextcloud account "{userId}"', { userId: deletingTeamAgent.user_id }) }}
				</NcCheckboxRadioSwitch>
			</p>
			<template #actions>
				<NcButton variant="secondary"
					@click="deletingTeamAgent = null">
					{{ t('assistant', 'Cancel') }}
				</NcButton>
				<NcButton variant="error"
					:disabled="saving"
					@click="deleteTeamAgent">
					{{ t('assistant', 'Delete') }}
				</NcButton>
			</template>
		</NcDialog>
	</div>
</template>

<script>
import AccountPlusOutlineIcon from 'vue-material-design-icons/AccountPlusOutline.vue'
import DeleteOutlineIcon from 'vue-material-design-icons/DeleteOutline.vue'
import PencilIcon from 'vue-material-design-icons/Pencil.vue'

import NcAvatar from '@nextcloud/vue/components/NcAvatar'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcRichContenteditable from '@nextcloud/vue/components/NcRichContenteditable'
import NcSelectUsers from '@nextcloud/vue/components/NcSelectUsers'
import NcTextField from '@nextcloud/vue/components/NcTextField'

import axios from '@nextcloud/axios'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { addPasswordConfirmationInterceptors, PwdConfirmationMode } from '@nextcloud/password-confirmation'
import { generateOcsUrl } from '@nextcloud/router'

addPasswordConfirmationInterceptors(axios)

// mirrors TeamAgentStatusService::MAX_STATUS_MESSAGE_LENGTH
const MAX_STATUS_LENGTH = 80
// mirrors TeamAgentUserService::createTeamAgentUser()
const TEAM_AGENT_USER_ID_PATTERN = /^[a-z0-9_.\-@]+$/

const teamAgentsUrl = () => generateOcsUrl('/apps/assistant/api/v1/team-agents')
const teamAgentUrl = (id) => generateOcsUrl(`/apps/assistant/api/v1/team-agents/${id}`)

const GROUP_ICON_SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24">'
	+ '<path fill="currentColor" d="M12,5A3.5,3.5 0 0,0 8.5,8.5A3.5,3.5 0 0,0 12,12A3.5,3.5 0 0,0 15.5,8.5A3.5,3.5 0 0,0 12,5M12,7A1.5,1.5 0 0,1 13.5,8.5A1.5,1.5 0 0,1 12,10A1.5,1.5 0 0,1 10.5,8.5A1.5,1.5 0 0,1 12,7M5.5,8A2.5,2.5 0 0,0 3,10.5C3,11.44 3.53,12.25 4.29,12.68C4.65,12.88 5.06,13 5.5,13C5.94,13 6.35,12.88 6.71,12.68C7.08,12.47 7.39,12.17 7.62,11.81C6.89,10.86 6.5,9.7 6.5,8.5C6.5,8.41 6.5,8.31 6.5,8.22C6.2,8.08 5.86,8 5.5,8M18.5,8C18.14,8 17.8,8.08 17.5,8.22C17.5,8.31 17.5,8.41 17.5,8.5C17.5,9.7 17.11,10.86 16.38,11.81C16.5,12 16.63,12.15 16.78,12.3C16.94,12.45 17.1,12.58 17.29,12.68C17.65,12.88 18.06,13 18.5,13C18.94,13 19.35,12.88 19.71,12.68C20.47,12.25 21,11.44 21,10.5A2.5,2.5 0 0,0 18.5,8M12,14C9.66,14 5,15.17 5,17.5V19H19V17.5C19,15.17 14.34,14 12,14M4.71,14.55C2.78,14.78 0,15.76 0,17.5V19H3V17.07C3,16.06 3.69,15.22 4.71,14.55M19.29,14.55C20.31,15.22 21,16.06 21,17.07V19H24V17.5C24,15.76 21.22,14.78 19.29,14.55M12,16C13.53,16 15.24,16.5 16.23,17H7.77C8.76,16.5 10.47,16 12,16Z" />'
	+ '</svg>'

/**
 * A user or group allowed to access the team agent.
 * Groups are marked as no-user so the avatar is replaced by a group icon.
 */
const makeUserAccessEntry = (userId, displayName = null) => ({
	id: userId,
	displayName: displayName || userId,
	// the picker filters by display name and subname: without the id as
	// subname, an account could not be found by searching for its id
	subname: userId,
	user: userId,
	type: 'user',
})
const makeGroupAccessEntry = (groupId, displayName = null) => ({
	id: groupId,
	displayName: displayName || groupId,
	subname: groupId,
	isNoUser: true,
	iconSvg: GROUP_ICON_SVG,
	iconName: 'group',
	type: 'group',
})

export default {
	name: 'TalkTeamAgents',

	components: {
		AccountPlusOutlineIcon,
		DeleteOutlineIcon,
		NcAvatar,
		NcButton,
		NcCheckboxRadioSwitch,
		NcDialog,
		NcNoteCard,
		NcRichContenteditable,
		NcSelectUsers,
		NcTextField,
		PencilIcon,
	},

	props: {
		teamAgents: {
			type: Array,
			default: () => [],
		},
	},

	emits: ['team-agent-created', 'team-agent-updated', 'team-agent-deleted'],

	data() {
		return {
			showCreateModal: false,
			showEditModal: false,
			creating: false,
			saving: false,
			deletingTeamAgent: null,
			alsoDeleteUser: false,
			newTeamAgent: { name: '', userId: '', personality: '', status: '', restrictAccess: false, access: [] },
			editingTeamAgentData: { id: null, display_name: '', personality: '', status: '', restrictAccess: false, access: [] },
			accessOptions: [],
			searchingAccess: false,
			accessSearchTimeout: null,
			accessSearchId: 0,
		}
	},

	computed: {
		MAX_STATUS_LENGTH: () => MAX_STATUS_LENGTH,
		teamAgentUserIdValid() {
			return this.newTeamAgent.userId.trim() === '' || TEAM_AGENT_USER_ID_PATTERN.test(this.newTeamAgent.userId.trim())
		},
	},

	beforeUnmount() {
		clearTimeout(this.accessSearchTimeout)
	},

	methods: {
		/**
		 * Debounced search of the users and groups allowed to access the team agent,
		 * through the provisioning API (admin only).
		 * Each search run is numbered: when a newer search was started while
		 * this one was in flight, its results are dropped, so that an older
		 * slow query cannot overwrite the results of the latest one.
		 */
		onSearchAccess(query) {
			clearTimeout(this.accessSearchTimeout)
			if (!query) {
				this.accessSearchId++
				this.accessOptions = []
				// a pending search run must not leave the picker loading when
				// its result is dropped with the cleared query
				this.searchingAccess = false
				return
			}
			this.accessSearchTimeout = setTimeout(() => this.searchAccess(query), 200)
		},
		async searchAccess(query) {
			const searchId = ++this.accessSearchId
			this.searchingAccess = true
			try {
				const [usersResponse, groupsResponse] = await Promise.allSettled([
					axios.get(generateOcsUrl('cloud/users/details?limit=20&search={search}', { search: query })),
					axios.get(generateOcsUrl('cloud/groups/details?limit=20&search={search}', { search: query })),
				])
				if (searchId !== this.accessSearchId) {
					return
				}
				if (usersResponse.status === 'rejected') {
					console.error('Failed to search users', usersResponse.reason)
					showError(t('assistant', 'Failed to search users'))
				}
				if (groupsResponse.status === 'rejected') {
					console.error('Failed to search groups', groupsResponse.reason)
					showError(t('assistant', 'Failed to search groups'))
				}
				const users = Object.values(usersResponse.value?.data?.ocs?.data?.users ?? {})
					.map((user) => makeUserAccessEntry(user.id, user.displayname))
				const groups = (groupsResponse.value?.data?.ocs?.data?.groups ?? [])
					.map((group) => makeGroupAccessEntry(group.id, group.displayname))
				this.accessOptions = [...users, ...groups]
			} finally {
				if (searchId === this.accessSearchId) {
					this.searchingAccess = false
				}
			}
		},
		openCreateModal() {
			this.resetCreateModal()
			this.showCreateModal = true
		},
		openEditModal(teamAgent) {
			this.editingTeamAgentData = {
				id: teamAgent.id,
				display_name: teamAgent.display_name,
				personality: teamAgent.personality ?? '',
				// only the custom message is editable, the effective status
				// falls back to the default one when this is empty
				status: teamAgent.custom_status ?? '',
				restrictAccess: teamAgent.restricted ?? false,
				access: [
					...(teamAgent.access_users ?? []).map((userId) => makeUserAccessEntry(userId)),
					...(teamAgent.access_groups ?? []).map((groupId) => makeGroupAccessEntry(groupId)),
				],
			}
			this.showEditModal = true
			this.fetchAccessDisplayNames()
		},
		/**
		 * Resolve the display names of the users and groups selected in the edit
		 * dialog so the chips show the display name instead of the id.
		 * The resolved entries are merged by id into the current selection, so
		 * that entries added or removed while the names were loading are kept.
		 */
		async fetchAccessDisplayNames() {
			const entries = this.editingTeamAgentData.access
			const resolved = await Promise.all(entries.map(async (entry) => {
				try {
					if (entry.type === 'group') {
						const response = await axios.get(
							generateOcsUrl('cloud/groups/details?limit=20&search={search}', { search: entry.id }),
						)
						const found = (response.data.ocs.data.groups ?? [])
							.find((group) => group.id === entry.id)
						return makeGroupAccessEntry(entry.id, found?.displayname)
					}
					const response = await axios.get(generateOcsUrl('cloud/users/{userId}', { userId: entry.id }))
					return makeUserAccessEntry(entry.id, response.data.ocs.data.displayname)
				} catch (error) {
					console.error('Failed to load the display name of an allowed user or group', error)
					return entry
				}
			}))
			const resolvedByKey = new Map(resolved.map((entry) => [`${entry.type}:${entry.id}`, entry]))
			this.editingTeamAgentData.access = this.editingTeamAgentData.access
				.map((entry) => resolvedByKey.get(`${entry.type}:${entry.id}`) ?? entry)
		},
		accessUserIds(selectedEntries) {
			return (selectedEntries ?? [])
				.filter((entry) => entry.type !== 'group')
				.map((entry) => entry.id)
		},
		accessGroupIds(selectedEntries) {
			return (selectedEntries ?? [])
				.filter((entry) => entry.type === 'group')
				.map((entry) => entry.id)
		},
		async createTeamAgent() {
			this.creating = true
			try {
				const response = await axios.post(teamAgentsUrl(), {
					name: this.newTeamAgent.name,
					userId: this.newTeamAgent.userId,
					personality: this.newTeamAgent.personality,
					status: this.newTeamAgent.status,
					restrictAccess: this.newTeamAgent.restrictAccess,
					// without the restriction, an empty access list means that
					// every user can use the team agent: the stale selection of a
					// switched-off restriction must not be stored
					accessUsers: this.newTeamAgent.restrictAccess ? this.accessUserIds(this.newTeamAgent.access) : [],
					accessGroups: this.newTeamAgent.restrictAccess ? this.accessGroupIds(this.newTeamAgent.access) : [],
				}, { confirmPassword: PwdConfirmationMode.Lax })
				this.$emit('team-agent-created', response.data.ocs.data.team_agent)
				showSuccess(t('assistant', 'Team agent created'))
				this.resetCreateModal()
			} catch (error) {
				console.error('Failed to create team agent', error)
				showError(t('assistant', 'Failed to create the team agent')
					+ ': ' + (error.response?.data?.ocs?.data?.error ?? error.response?.data?.error ?? ''))
			} finally {
				this.creating = false
			}
		},
		resetCreateModal() {
			this.showCreateModal = false
			this.newTeamAgent = { name: '', userId: '', personality: '', status: '', restrictAccess: false, access: [] }
		},
		async saveTeamAgent() {
			this.saving = true
			try {
				const response = await axios.put(teamAgentUrl(this.editingTeamAgentData.id), {
					personality: this.editingTeamAgentData.personality,
					status: this.editingTeamAgentData.status,
					restrictAccess: this.editingTeamAgentData.restrictAccess,
					// without the restriction, an empty access list means that
					// every user can use the team agent: the stale selection of a
					// switched-off restriction must not be stored
					accessUsers: this.editingTeamAgentData.restrictAccess ? this.accessUserIds(this.editingTeamAgentData.access) : [],
					accessGroups: this.editingTeamAgentData.restrictAccess ? this.accessGroupIds(this.editingTeamAgentData.access) : [],
				}, { confirmPassword: PwdConfirmationMode.Lax })
				this.$emit('team-agent-updated', response.data.ocs.data.team_agent)
				showSuccess(t('assistant', 'Team agent saved'))
				this.showEditModal = false
			} catch (error) {
				console.error('Failed to save team agent', error)
				showError(t('assistant', 'Failed to update the team agent')
					+ ': ' + (error.response?.data?.ocs?.data?.error ?? error.response?.data?.error ?? ''))
			} finally {
				this.saving = false
			}
		},
		onDeleteClicked(teamAgent) {
			this.alsoDeleteUser = false
			this.deletingTeamAgent = teamAgent
		},
		async deleteTeamAgent() {
			this.saving = true
			const teamAgent = this.deletingTeamAgent
			try {
				await axios.delete(teamAgentUrl(teamAgent.id) + `?deleteUser=${this.alsoDeleteUser ? 1 : 0}`, { confirmPassword: PwdConfirmationMode.Lax })
				this.$emit('team-agent-deleted', teamAgent)
				showSuccess(t('assistant', 'Team agent deleted'))
				this.deletingTeamAgent = null
			} catch (error) {
				console.error('Failed to delete team agent', error)
				showError(t('assistant', 'Failed to delete the team agent')
					+ ': ' + (error.response?.data?.ocs?.data?.error ?? error.response?.data?.error ?? ''))
			} finally {
				this.saving = false
			}
		},
	},
}
</script>

<style scoped lang="scss">
.talk-team-agents {
	display: flex;
	flex-direction: column;
	gap: 8px;

	&__list {
		list-style: none;
		padding: 0;
		margin: 0;
	}

	&__row {
		display: flex;
		align-items: center;
		gap: 8px;
		padding: 8px 0;
		border-bottom: 1px solid var(--color-border);
	}

	&__info {
		display: flex;
		flex-direction: column;
		flex-grow: 1;
		min-width: 0;
	}

	&__name {
		font-weight: bold;
	}

	&__uid {
		color: var(--color-text-maxcontrast);
		font-size: 0.8em;
	}

	&__personality,
	&__status {
		font-size: 0.85em;
		white-space: nowrap;
		overflow: hidden;
		text-overflow: ellipsis;
		max-width: 500px;
	}

	&__status {
		color: var(--color-text-maxcontrast);
	}

	&__actions {
		display: flex;
		gap: 4px;
	}

	&__empty {
		color: var(--color-text-maxcontrast);
	}

	&__form {
		display: flex;
		flex-direction: column;
		gap: 12px;
		padding: 8px;
	}

	&__select {
		min-width: 300px;
	}

	&__access-hint {
		color: var(--color-text-maxcontrast);
		font-size: 0.85em;
	}
}
</style>
