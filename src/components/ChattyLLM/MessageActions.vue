<!--
  - SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="message-actions">
		<NcDateTime class="message-actions__time"
			:timestamp="timestamp * 1000"
			:ignore-seconds="true" />
		<NcButton
			variant="tertiary"
			:aria-label="t('assistant', 'Copy message')"
			:title="t('assistant', 'Copy message')"
			@click="$emit('copy', $event)">
			<template #icon>
				<ContentCopyIcon :size="20" />
			</template>
		</NcButton>
		<NcButton v-if="showChatAbout"
			variant="tertiary"
			:aria-label="t('assistant', 'Chat about this')"
			:title="t('assistant', 'Chat about this')"
			:disabled="chatAboutLoading"
			@click="$emit('chat-about', $event)">
			<template v-if="chatAboutLoading" #icon>
				<NcLoadingIcon :size="20" />
			</template>
			<template v-else #icon>
				<ChatQuestionOutlineIcon :size="20" />
			</template>
		</NcButton>
		<NcButton v-if="showRegenerate"
			variant="tertiary"
			:aria-label="t('assistant', 'Regenerate message')"
			:title="t('assistant', 'Regenerate message')"
			:disabled="regenerateLoading"
			@click="$emit('regenerate', $event)">
			<template v-if="regenerateLoading" #icon>
				<NcLoadingIcon :size="20" />
			</template>
			<template v-else #icon>
				<ReloadIcon :size="20" />
			</template>
		</NcButton>
		<NcButton
			variant="tertiary"
			:aria-label="t('assistant', 'Delete message')"
			:title="t('assistant', 'Delete message')"
			:disabled="regenerateLoading"
			@click="$emit('delete', $event)">
			<template v-if="deleteLoading" #icon>
				<NcLoadingIcon :size="20" />
			</template>
			<template v-else #icon>
				<TrashCanOutlineIcon :size="20" />
			</template>
		</NcButton>
	</div>
</template>

<script>
import ChatQuestionOutlineIcon from 'vue-material-design-icons/ChatQuestionOutline.vue'
import ReloadIcon from 'vue-material-design-icons/Reload.vue'
import TrashCanOutlineIcon from 'vue-material-design-icons/TrashCanOutline.vue'
import ContentCopyIcon from 'vue-material-design-icons/ContentCopy.vue'

import NcButton from '@nextcloud/vue/components/NcButton'
import NcDateTime from '@nextcloud/vue/components/NcDateTime'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'

export default {
	name: 'MessageActions',

	components: {
		ChatQuestionOutlineIcon,
		ContentCopyIcon,
		TrashCanOutlineIcon,
		ReloadIcon,
		NcButton,
		NcDateTime,
		NcLoadingIcon,
	},

	props: {
		showChatAbout: {
			type: Boolean,
			default: false,
		},
		chatAboutLoading: {
			type: Boolean,
			default: false,
		},
		// unix timestamp of the message in seconds
		timestamp: {
			type: Number,
			required: true,
		},
		showRegenerate: {
			type: Boolean,
			default: false,
		},
		regenerateLoading: {
			type: Boolean,
			default: false,
		},
		deleteLoading: {
			type: Boolean,
			default: false,
		},
	},

	emits: ['chat-about', 'copy', 'delete', 'regenerate'],
}
</script>

<style lang="scss" scoped>
.message-actions {
	display: flex;
	right: 0.5em;
	top: 0.5em;
	position: absolute;
	background-color: var(--color-main-background);
	border-radius: var(--border-radius-element);
	box-shadow: 0 0 4px 0 var(--color-box-shadow);
	height: var(--default-clickable-area);
	z-index: 1;
	float: right;
	align-items: center;

	&__time {
		padding-inline: calc(var(--default-grid-baseline) * 2) var(--default-grid-baseline);
		color: var(--color-text-maxcontrast);
		font-size: var(--font-size-small, 13px);
		white-space: nowrap;
	}
}
</style>
