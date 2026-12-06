<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcPopover class="memory-chip"
		popup-role="dialog"
		no-focus-trap
		@show="loadMemories">
		<template #trigger>
			<NcButton variant="tertiary"
				size="small"
				class="memory-chip__button">
				<template #icon>
					<NcIconSvgWrapper :svg="memorySvg" :size="20" />
				</template>
				{{ t('assistant', 'Saved to memory') }}
			</NcButton>
		</template>
		<div class="memory-chip__popover" role="region" :aria-label="t('assistant', 'Saved to memory')">
			<h3 class="memory-chip__title">
				{{ t('assistant', 'Saved to memory') }}
			</h3>
			<p class="memory-chip__description">
				{{ t('assistant', 'The assistant saved something to its memory while answering. It can use it in your future conversations.') }}
			</p>
			<NcLoadingIcon v-if="loading" :size="20" />
			<NcNoteCard v-else-if="error" type="error" :text="error" />
			<ul v-else-if="memories.length > 0" class="memory-chip__list">
				<li v-for="memory in memories" :key="memory.fileId" class="memory-chip__item">
					<NcIconSvgWrapper :svg="descriptionSvg" :size="20" class="memory-chip__item-icon" />
					<span class="memory-chip__item-name" :title="memory.path">{{ memory.path }}</span>
					<NcButton variant="tertiary"
						size="small"
						:href="getFileUrl(memory.fileId)"
						target="_blank"
						:aria-label="t('assistant', 'View or edit memory {name}', { name: memory.path })"
						:title="t('assistant', 'View or edit')">
						<template #icon>
							<NcIconSvgWrapper :svg="openInNewSvg" :size="20" />
						</template>
					</NcButton>
					<NcButton variant="tertiary"
						size="small"
						:disabled="deletingId === memory.fileId"
						:aria-label="t('assistant', 'Forget memory {name}', { name: memory.path })"
						:title="t('assistant', 'Forget')"
						@click="forget(memory)">
						<template #icon>
							<NcLoadingIcon v-if="deletingId === memory.fileId" :size="20" />
							<NcIconSvgWrapper v-else :svg="deleteSvg" :size="20" />
						</template>
					</NcButton>
				</li>
			</ul>
			<p v-else class="memory-chip__description">
				{{ t('assistant', 'This memory has been changed or deleted since.') }}
			</p>
			<NcButton v-if="folderId !== null"
				variant="secondary"
				size="small"
				wide
				:href="getFileUrl(folderId)"
				target="_blank">
				{{ t('assistant', 'Show all memories') }}
			</NcButton>
		</div>
	</NcPopover>
</template>

<script>
import DeleteSvg from '@material-symbols/svg-700/outlined/delete.svg?raw'
import DescriptionSvg from '@material-symbols/svg-700/outlined/description.svg?raw'
import MemorySvg from '@material-symbols/svg-700/outlined/memory.svg?raw'
import OpenInNewSvg from '@material-symbols/svg-700/outlined/open_in_new.svg?raw'

import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcPopover from '@nextcloud/vue/components/NcPopover'

import axios from '@nextcloud/axios'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { generateOcsUrl, generateUrl } from '@nextcloud/router'

export default {
	name: 'MemoryChip',

	components: {
		NcButton,
		NcIconSvgWrapper,
		NcLoadingIcon,
		NcNoteCard,
		NcPopover,
	},

	props: {
		/**
		 * Start of the chat turn in which the memory was saved, Unix timestamp
		 */
		since: {
			type: Number,
			required: true,
		},
		/**
		 * End of the chat turn, Unix timestamp
		 */
		until: {
			type: Number,
			required: true,
		},
	},

	data() {
		return {
			memories: [],
			folderId: null,
			loading: false,
			error: null,
			deletingId: null,
			deleteSvg: DeleteSvg,
			descriptionSvg: DescriptionSvg,
			memorySvg: MemorySvg,
			openInNewSvg: OpenInNewSvg,
		}
	},

	methods: {
		getFileUrl(fileId) {
			return generateUrl('/f/{fileId}', { fileId })
		},

		async loadMemories() {
			this.loading = true
			this.error = null
			try {
				const response = await axios.get(generateOcsUrl('/apps/assistant/chat/memories'), {
					params: { since: this.since, until: this.until },
				})
				this.memories = response.data.memories
				this.folderId = response.data.folderId
			} catch (error) {
				console.error('Failed to load the memories', error)
				this.error = error?.response?.data?.error ?? t('assistant', 'Failed to list the memories')
			} finally {
				this.loading = false
			}
		},

		async forget(memory) {
			this.deletingId = memory.fileId
			try {
				await axios.delete(generateOcsUrl('/apps/assistant/chat/memories/{fileId}', { fileId: memory.fileId }))
				this.memories = this.memories.filter(m => m.fileId !== memory.fileId)
				showSuccess(t('assistant', 'Memory deleted. You can restore it from the deleted files.'))
			} catch (error) {
				console.error('Failed to delete the memory', error)
				showError(error?.response?.data?.error ?? t('assistant', 'Failed to delete the memory'))
			} finally {
				this.deletingId = null
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.memory-chip {
	&__button {
		color: var(--color-text-maxcontrast);
	}

	&__popover {
		display: flex;
		flex-direction: column;
		gap: calc(var(--default-grid-baseline) * 2);
		width: min(calc(var(--default-grid-baseline) * 90), 90vw);
		padding: calc(var(--default-grid-baseline) * 3);
	}

	&__title {
		margin: 0;
		font-size: var(--default-font-size);
		font-weight: bold;
	}

	&__description {
		margin: 0;
		color: var(--color-text-maxcontrast);
	}

	&__list {
		display: flex;
		flex-direction: column;
		gap: var(--default-grid-baseline);
		margin: 0;
		padding: 0;
		list-style: none;
	}

	&__item {
		display: flex;
		align-items: center;
		gap: calc(var(--default-grid-baseline) * 2);
		padding-inline-start: calc(var(--default-grid-baseline) * 2);
		border-radius: var(--border-radius-element);
		background-color: var(--color-background-hover);
	}

	&__item-icon {
		flex-shrink: 0;
		color: var(--color-text-maxcontrast);
	}

	&__item-name {
		flex: 1 1 auto;
		min-width: 0;
		overflow: hidden;
		text-overflow: ellipsis;
		white-space: nowrap;
	}
}
</style>
