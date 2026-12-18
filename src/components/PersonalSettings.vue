<!--
  - SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div id="assistant_prefs" class="section">
		<h2>
			<AssistantIcon />
			{{ t('assistant', 'Nextcloud Assistant') }}
		</h2>
		<div id="assistant-content">
			<NcFormGroup :label="t('assistant', 'Select which features you want to enable')"
				:hide-label="true"
				class="switch-group">
				<NcFormBox>
					<NcFormBoxSwitch v-if="state.assistant_available"
						:model-value="state.assistant_enabled"
						@update:model-value="onCheckboxChanged($event, 'assistant_enabled')">
						{{ t('assistant', 'Nextcloud Assistant in header') }}
					</NcFormBoxSwitch>
					<NcFormBoxSwitch v-if="state.audio_chat_available"
						:model-value="state.autoplay_audio_chat"
						@update:model-value="onCheckboxChanged($event, 'autoplay_audio_chat')">
						{{ t('assistant', 'Auto-play audio chat responses') }}
					</NcFormBoxSwitch>
					<NcFormBoxSwitch v-if="state.free_prompt_picker_available"
						:model-value="state.free_prompt_picker_enabled"
						@update:model-value="onCheckboxChanged($event, 'free_prompt_picker_enabled')">
						{{ t('assistant', 'AI text generation in smart picker') }}
					</NcFormBoxSwitch>
					<NcFormBoxSwitch v-if="state.text_to_image_picker_available"
						:model-value="state.text_to_image_picker_enabled"
						@update:model-value="onCheckboxChanged($event, 'text_to_image_picker_enabled')">
						{{ t('assistant', 'AI image generation in smart picker') }}
					</NcFormBoxSwitch>
					<NcFormBoxSwitch v-if="state.text_to_sticker_picker_available"
						:model-value="state.text_to_sticker_picker_enabled"
						@update:model-value="onCheckboxChanged($event, 'text_to_sticker_picker_enabled')">
						{{ t('assistant', 'AI sticker generation in smart picker') }}
					</NcFormBoxSwitch>
					<NcFormBoxSwitch v-if="state.speech_to_text_picker_available"
						:model-value="state.speech_to_text_picker_enabled"
						@update:model-value="onCheckboxChanged($event, 'speech_to_text_picker_enabled')">
						{{ t('assistant', 'AI transcription in smart picker') }}
					</NcFormBoxSwitch>
				</NcFormBox>
			</NcFormGroup>
			<NcNoteCard v-if="noProvidersAvailable" type="warning">
				{{ t('assistant', 'No suitable providers are available. They must first be enabled by your administrator.') }}
			</NcNoteCard>
			<div v-else>
				<h3>{{ t('assistant', 'Configured backends') }}</h3>
				<p>{{ t('assistant', 'The following services are used as backends for Nextcloud Assistant:') }}</p>
				<div v-for="(taskNames, providerName) in providers" :key="providerName">
					<h5>
						{{ providerName }}
					</h5>
					{{ taskNames.join(', ') }}
				</div>
			</div>
			<div v-if="state.assistant_available && state.chat_personal_instructions_enabled" class="chat-instructions">
				<h3>{{ t('assistant', 'Custom instructions') }}</h3>
				<p>{{ t('assistant', 'Tell the assistant how to respond to you, for example which tone to use or what to know about you. These instructions are added to the instructions set by your administrator. Changes apply to new conversations and to the next run of your scheduled tasks.') }}</p>
				<NcTextArea id="common_personal_instructions"
					v-model="state.common_personal_instructions"
					class="chat-instructions__field"
					:label="t('assistant', 'Instructions for chat and scheduled tasks')"
					:maxlength="state.personal_instructions_max_length"
					resize="vertical"
					@update:model-value="delayedValueUpdate(state.common_personal_instructions, 'common_personal_instructions')" />
				<NcTextArea id="chat_personal_instructions"
					v-model="state.chat_personal_instructions"
					class="chat-instructions__field"
					:label="t('assistant', 'Instructions for chat only')"
					:maxlength="state.personal_instructions_max_length"
					resize="vertical"
					@update:model-value="delayedValueUpdate(state.chat_personal_instructions, 'chat_personal_instructions')" />
				<NcTextArea id="assignment_personal_instructions"
					v-model="state.assignment_personal_instructions"
					class="chat-instructions__field"
					:label="t('assistant', 'Instructions for scheduled tasks only')"
					:maxlength="state.personal_instructions_max_length"
					resize="vertical"
					@update:model-value="delayedValueUpdate(state.assignment_personal_instructions, 'assignment_personal_instructions')" />
			</div>
			<div class="data-folder">
				<h3>{{ t('assistant', 'Data folder') }}</h3>
				<p>{{ t('assistant', 'Where the assistant stores content it generates for you. Leave empty to use the name your administrator has set. Changing it does not move files that are already there.') }}</p>
				<NcTextField id="data_folder"
					v-model="state.data_folder"
					class="data-folder__field"
					:label="t('assistant', 'Folder name')"
					:placeholder="state.default_data_folder"
					@update:model-value="delayedValueUpdate(state.data_folder, 'data_folder')" />
			</div>
			<template v-if="agentContent">
				<div class="agent-content">
					<h3>{{ t('assistant', 'Skills') }}</h3>
					<p>{{ t('assistant', 'Instructions the assistant can follow in chat for specific tasks. Your skills are stored in your files and managed by the assistant.') }}</p>
					<NcNoteCard v-if="agentContent.skills === null" type="error">
						{{ t('assistant', 'Failed to load the skills') }}
					</NcNoteCard>
					<template v-else>
						<!-- only needed to tell the user's skills apart from the administrator's ones below -->
						<h4 v-if="agentContent.skills.global.length > 0">
							{{ t('assistant', 'Your skills') }}
						</h4>
						<p v-if="agentContent.skills.user.length === 0" class="agent-content__empty">
							{{ t('assistant', 'No skills yet') }}
						</p>
						<NcFormBox v-else>
							<NcFormBoxButton v-for="(skill, index) in agentContent.skills.user.slice(0, shown.userSkills)"
								:key="`user-${skill.name}-${index}`"
								:label="skill.name"
								:description="skill.description"
								:href="skill.fileId !== null ? getFileUrl(skill.fileId) : undefined"
								:target="skill.fileId !== null ? '_blank' : undefined">
								<template #icon>
									<LightbulbOutlineIcon />
								</template>
							</NcFormBoxButton>
						</NcFormBox>
						<ShowMoreButton :remaining="agentContent.skills.user.length - shown.userSkills"
							@click="showMore('userSkills')" />
						<NcButton v-if="agentContent.skillsFolderId !== null"
							variant="tertiary"
							:href="getFileUrl(agentContent.skillsFolderId)"
							target="_blank">
							<template #icon>
								<LightbulbOutlineIcon :size="20" />
							</template>
							{{ t('assistant', 'Skills folder') }}
						</NcButton>
						<template v-if="agentContent.skills.global.length > 0">
							<h4>{{ t('assistant', 'Provided by your administrator') }}</h4>
							<NcFormBox>
								<NcFormBoxButton v-for="(skill, index) in agentContent.skills.global.slice(0, shown.globalSkills)"
									:key="`global-${skill.name}-${index}`"
									:label="skill.name"
									:description="skill.description">
									<template #icon>
										<LightbulbOutlineIcon />
									</template>
								</NcFormBoxButton>
							</NcFormBox>
							<ShowMoreButton :remaining="agentContent.skills.global.length - shown.globalSkills"
								@click="showMore('globalSkills')" />
						</template>
					</template>
				</div>
				<div class="agent-content">
					<h3 ref="memoriesHeading" tabindex="-1">
						{{ t('assistant', 'Memories') }}
					</h3>
					<p>{{ t('assistant', 'What the assistant remembers about you across conversations. They are stored in your files and managed by the assistant.') }}</p>
					<NcNoteCard v-if="agentContent.memories === null" type="error">
						{{ t('assistant', 'Failed to load the memories') }}
					</NcNoteCard>
					<template v-else>
						<NcButton v-if="memoryPath !== ''"
							ref="memoryBackButton"
							variant="tertiary"
							:aria-label="t('assistant', '{path}, back to the parent folder', { path: memoryPath })"
							:disabled="loadingMemories"
							@click="loadMemories(memoryPath.split('/').slice(0, -1).join('/'), 0)">
							<template #icon>
								<ArrowLeftIcon :size="20" />
							</template>
							{{ memoryPath }}
						</NcButton>
						<p v-if="agentContent.memories.entries.length === 0" class="agent-content__empty">
							{{ memoryPath === '' ? t('assistant', 'No memories yet') : t('assistant', 'No memories in this folder') }}
						</p>
						<NcFormBox v-else ref="memoryList">
							<template v-for="memory in agentContent.memories.entries" :key="memory.fileId">
								<NcFormBoxButton v-if="memory.type === 'folder'"
									:label="memory.name"
									:disabled="loadingMemories"
									@click="loadMemories(memory.path, 0)">
									<template #icon>
										<FolderOutlineIcon />
									</template>
								</NcFormBoxButton>
								<NcFormBoxButton v-else
									:label="memory.name"
									:href="getFileUrl(memory.fileId)"
									target="_blank">
									<template #icon>
										<MemoryIcon />
									</template>
								</NcFormBoxButton>
							</template>
						</NcFormBox>
						<ShowMoreButton :remaining="agentContent.memories.total - agentContent.memories.entries.length"
							:disabled="loadingMemories"
							@click="loadMemories(memoryPath, agentContent.memories.entries.length)" />
					</template>
					<NcButton v-if="agentContent.memoriesFolderId !== null"
						variant="tertiary"
						:href="getFileUrl(agentContent.memoriesFolderId)"
						target="_blank">
						<template #icon>
							<MemoryIcon :size="20" />
						</template>
						{{ t('assistant', 'Memories folder') }}
					</NcButton>
				</div>
			</template>
			<McpServersSettings v-if="mcpServers" :initial-state="mcpServers" />
			<div v-if="contextAgentMcpUrl" class="context-agent-mcp">
				<h3>{{ t('assistant', 'Nextcloud MCP server') }}</h3>
				<p>{{ t('assistant', 'Other AI applications can use the tools of the assistant through this MCP server. Authenticate with an app password in the Authorization header, for example "Authorization: Bearer APP_PASSWORD".') }}</p>
				<NcTextField id="context_agent_mcp_url"
					:model-value="contextAgentMcpUrl"
					class="context-agent-mcp__field"
					:label="t('assistant', 'MCP server URL')"
					readonly
					show-trailing-button
					:trailing-button-label="mcpUrlCopied ? t('assistant', 'Copied') : t('assistant', 'Copy to clipboard')"
					@focus="$event.target.select()"
					@trailing-button-click="copyMcpUrl">
					<template #trailing-button-icon>
						<CheckIcon v-if="mcpUrlCopied" :size="20" />
						<ContentCopyIcon v-else :size="20" />
					</template>
				</NcTextField>
			</div>
			<div v-if="rememberedConversations.length > 0">
				<h3>{{ t('assistant', 'Remembered conversations') }}</h3>
				<p>{{ t('assistant', 'The following conversations are remembered by the Assistant Chat and will be taken into account for every new conversation:') }}</p>
				<NcFormBox>
					<NcFormBoxButton v-for="conversation in rememberedConversations.slice(0, shown.conversations)"
						:key="conversation.id"
						:label="conversation.title"
						:description="conversation.summary">
						<template #icon>
							<MemoryIcon />
						</template>
					</NcFormBoxButton>
				</NcFormBox>
				<ShowMoreButton :remaining="rememberedConversations.length - shown.conversations"
					@click="showMore('conversations')" />
			</div>
		</div>
	</div>
</template>

<script>
import AssistantIcon from './icons/AssistantIcon.vue'
import McpServersSettings from './McpServersSettings.vue'
import ShowMoreButton from './ShowMoreButton.vue'

import NcButton from '@nextcloud/vue/components/NcButton'
import NcFormGroup from '@nextcloud/vue/components/NcFormGroup'
import NcFormBox from '@nextcloud/vue/components/NcFormBox'
import NcFormBoxSwitch from '@nextcloud/vue/components/NcFormBoxSwitch'
import NcFormBoxButton from '@nextcloud/vue/components/NcFormBoxButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'

import ArrowLeftIcon from 'vue-material-design-icons/ArrowLeft.vue'
import CheckIcon from 'vue-material-design-icons/Check.vue'
import ContentCopyIcon from 'vue-material-design-icons/ContentCopy.vue'
import FolderOutlineIcon from 'vue-material-design-icons/FolderOutline.vue'
import LightbulbOutlineIcon from 'vue-material-design-icons/LightbulbOutline.vue'
import MemoryIcon from 'vue-material-design-icons/Memory.vue'

import { loadState } from '@nextcloud/initial-state'
import { delay } from '../utils.js'
import { generateOcsUrl, generateUrl } from '@nextcloud/router'
import axios from '@nextcloud/axios'
import { showSuccess, showError } from '@nextcloud/dialogs'

// how many more skills or conversations each "Show more" reveals
const REVEAL_STEP = 20

export default {
	name: 'PersonalSettings',

	components: {
		AssistantIcon,
		McpServersSettings,
		ShowMoreButton,
		NcButton,
		NcFormGroup,
		NcFormBox,
		NcFormBoxSwitch,
		NcFormBoxButton,
		NcNoteCard,
		NcTextArea,
		NcTextField,
		ArrowLeftIcon,
		CheckIcon,
		ContentCopyIcon,
		FolderOutlineIcon,
		LightbulbOutlineIcon,
		MemoryIcon,
	},

	props: [],

	data() {
		return {
			state: loadState('assistant', 'config'),
			providers: loadState('assistant', 'availableProviders'),
			rememberedConversations: loadState('assistant', 'rememberedSessions'),
			agentContent: loadState('assistant', 'agentContent', false),
			mcpServers: loadState('assistant', 'mcpServers', false),
			contextAgentMcpUrl: loadState('assistant', 'contextAgentMcpUrl', null),
			mcpUrlCopied: false,
			memoryPath: '',
			loadingMemories: false,
			shown: {
				userSkills: REVEAL_STEP,
				globalSkills: REVEAL_STEP,
				conversations: REVEAL_STEP,
			},
			optionsToSave: {},
		}
	},

	computed: {
		noProvidersAvailable() {
			return this.state.text_to_image_picker_available === false
				&& this.state.task_processing_available === false
				&& this.state.speech_to_text_picker_available === false
		},
	},

	watch: {
	},

	mounted() {
	},

	methods: {
		getFileUrl(fileId) {
			return generateUrl('/f/{fileId}', { fileId })
		},
		showMore(list) {
			this.shown[list] += REVEAL_STEP
		},
		async fetchMemoryPage(path, offset) {
			const response = await axios.get(generateOcsUrl('/apps/assistant/api/v1/memories'), {
				params: { path, offset },
			})
			return response.data.ocs.data
		},
		async loadMemories(path, offset) {
			this.loadingMemories = true
			let openedFolder = false
			let firstNewEntry = null
			try {
				let page = await this.fetchMemoryPage(path, offset)
				if (offset > 0) {
					// a new page that repeats loaded entries means they shifted, e.g. after a memory was overwritten
					const loadedIds = new Set(this.agentContent.memories.entries.map(memory => memory.fileId))
					if (page.total === this.agentContent.memories.total
						&& !page.entries.some(memory => loadedIds.has(memory.fileId))) {
						page.entries = [...this.agentContent.memories.entries, ...page.entries]
						firstNewEntry = offset
					} else {
						// the folder changed since the last page, so the offset no longer fits: start over
						page = await this.fetchMemoryPage(path, 0)
						firstNewEntry = 0
					}
				}
				this.agentContent.memories = page
				openedFolder = offset === 0
				this.memoryPath = path
			} catch (error) {
				console.error('Failed to load the memories', error)
				showError(t('assistant', 'Failed to load the memories'))
			} finally {
				this.loadingMemories = false
			}
			// the clicked folder, back or "Show more" button can be gone after loading, so focus would fall back to the page
			if (openedFolder) {
				await this.$nextTick()
				if (this.memoryPath !== '') {
					this.$refs.memoryBackButton?.$el?.focus()
				} else {
					this.$refs.memoriesHeading?.focus()
				}
			} else if (firstNewEntry !== null) {
				await this.$nextTick()
				this.$refs.memoryList?.$el?.querySelectorAll('a, button')[firstNewEntry]?.focus()
			}
		},
		async copyMcpUrl() {
			try {
				await navigator.clipboard.writeText(this.contextAgentMcpUrl)
			} catch (error) {
				// the clipboard API needs a secure context
				showError(t('assistant', 'Could not copy to clipboard'))
				return
			}
			this.mcpUrlCopied = true
			setTimeout(() => {
				this.mcpUrlCopied = false
			}, 2000)
		},
		delayedValueUpdate(newValue, key) {
			// delay() shares one timer, so a second edit within the delay cancels the
			// first callback: queue the value now rather than when the timer fires
			this.optionsToSave[key] = newValue
			delay(() => {
				const values = { ...this.optionsToSave }
				this.optionsToSave = {}
				this.saveOptions(values)
			}, 2000)
		},
		onCheckboxChanged(newValue, key) {
			this.state[key] = newValue
			this.saveOptions({ [key]: this.state[key] ? '1' : '0' })
		},
		saveOptions(values) {
			const req = {
				values,
			}
			const url = generateUrl('/apps/assistant/config')
			return axios.put(url, req)
				.then((response) => {
					showSuccess(t('assistant', 'Assistant options saved'))
				})
				.catch((error) => {
					showError(
						t('assistant', 'Failed to save assistant options')
						+ ': ' + error.response?.request?.responseText,
					)
				})
		},
	},
}
</script>

<style scoped lang="scss">
#assistant_prefs {
	#assistant-content {
		margin-left: 40px;
	}

	h2 {
		display: flex;
		align-items: center;
		justify-content: start;
		gap: 8px;
	}

	.line,
	.settings-hint {
		display: flex;
		align-items: center;
		margin-top: 12px;
		.icon {
			margin-right: 4px;
		}
	}

	.switch-group,
	.chat-instructions__field,
	.context-agent-mcp__field,
	.agent-content {
		max-width: 800px;
		margin-top: 12px;
	}

	.agent-content__empty {
		color: var(--color-text-maxcontrast);
	}

	.checkbox-text {
		display: flex;
		flex-direction: row;

		.icon {
			margin-right: 8px;
			margin-left: 24px;
		}
	}

	.line {
		> label {
			width: 300px;
			display: flex;
			align-items: center;
		}
		> input {
			width: 300px;
		}
	}
}
</style>
