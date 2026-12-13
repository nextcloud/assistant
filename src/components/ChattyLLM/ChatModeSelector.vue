<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcActions class="chat-mode-selector"
		:menu-name="currentMode.label"
		:aria-label="t('assistant', 'Mode: {mode}', { mode: currentMode.label })"
		:title="currentMode.description"
		:disabled="disabled"
		variant="tertiary">
		<template #icon>
			<NcIconSvgWrapper :svg="currentMode.icon" :size="20" />
		</template>
		<NcActionCaption :name="t('assistant', 'Who answers in this conversation')" />
		<NcActionButton v-for="mode in modes"
			:key="mode.id"
			type="radio"
			:model-value="modelValue"
			:value="mode.id"
			:description="mode.description"
			:close-after-click="true"
			@update:model-value="$emit('update:modelValue', $event)">
			<template #icon>
				<NcIconSvgWrapper :svg="mode.icon" :size="20" />
			</template>
			{{ mode.label }}
		</NcActionButton>
	</NcActions>
</template>

<script>
import ChatBubbleSymbol from '@material-symbols/svg-700/outlined/chat_bubble.svg?raw'
import SmartToySymbol from '@material-symbols/svg-700/outlined/smart_toy.svg?raw'

import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActionCaption from '@nextcloud/vue/components/NcActionCaption'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'

export const CHAT_MODE_AGENT = 'agent'
export const CHAT_MODE_CHAT = 'chat'

export default {
	name: 'ChatModeSelector',

	components: {
		NcActionButton,
		NcActionCaption,
		NcActions,
		NcIconSvgWrapper,
	},

	props: {
		/**
		 * The mode of the conversation: "agent" or "chat"
		 */
		modelValue: {
			type: String,
			default: CHAT_MODE_AGENT,
		},
		disabled: {
			type: Boolean,
			default: false,
		},
	},

	emits: [
		'update:modelValue',
	],

	data() {
		return {
			modes: [
				{
					id: CHAT_MODE_AGENT,
					// TRANSLATORS The Context Agent, which can act in Nextcloud for the user
					label: t('assistant', 'Agent'),
					description: t('assistant', 'Can act in Nextcloud for you, for example find files or create events. It asks before changing anything.'),
					icon: SmartToySymbol,
				},
				{
					id: CHAT_MODE_CHAT,
					// TRANSLATORS The plain chat model, which only answers and cannot act in Nextcloud
					label: t('assistant', 'Chat'),
					description: t('assistant', 'Answers faster, but cannot act in Nextcloud.'),
					icon: ChatBubbleSymbol,
				},
			],
		}
	},

	computed: {
		currentMode() {
			return this.modes.find(mode => mode.id === this.modelValue) ?? this.modes[0]
		},
	},
}
</script>
