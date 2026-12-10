<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcDialog :name="t('assistant', 'Create Deck card')"
		:open="true"
		size="normal"
		@update:open="onUpdateOpen">
		<form id="assistant-deck-card-form" class="answer-dialog" @submit.prevent="create">
			<NcTextField v-model="title"
				:label="t('assistant', 'Title')"
				:disabled="creating"
				:maxlength="255"
				required />
			<NcSelect v-model="board"
				:input-label="t('assistant', 'Board')"
				:options="boards"
				label="title"
				:loading="loadingBoards"
				:disabled="creating"
				:placeholder="t('assistant', 'Choose a board')"
				:clearable="false" />
			<NcSelect v-model="stack"
				:input-label="t('assistant', 'List')"
				:options="stacks"
				label="title"
				:loading="loadingStacks"
				:disabled="creating || board === null"
				:placeholder="t('assistant', 'Choose a list')"
				:clearable="false" />
			<NcNoteCard v-if="loadError" type="error">
				{{ loadError }}
			</NcNoteCard>
			<p class="answer-dialog__hint">
				{{ t('assistant', 'The answer is added as the card description.') }}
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
				form="assistant-deck-card-form"
				:disabled="!canCreate">
				<template v-if="creating" #icon>
					<NcLoadingIcon :size="20" />
				</template>
				{{ t('assistant', 'Create card') }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'

import { showError, showSuccess } from '@nextcloud/dialogs'

import { createDeckCard, fetchDeckBoards, fetchDeckStacks } from './answerActions.js'

export default {
	name: 'CreateDeckCardDialog',

	components: {
		NcButton,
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
		return {
			title: this.initialTitle,
			boards: [],
			board: null,
			stacks: [],
			stack: null,
			loadingBoards: true,
			loadingStacks: false,
			loadError: null,
			creating: false,
		}
	},

	computed: {
		canCreate() {
			return !this.creating && this.title.trim() !== '' && this.board !== null && this.stack !== null
		},
	},

	watch: {
		board(board) {
			this.loadStacks(board)
		},
	},

	async mounted() {
		try {
			this.boards = await fetchDeckBoards()
			if (this.boards.length === 0) {
				this.loadError = t('assistant', 'You have no Deck board to add a card to')
			} else if (this.boards.length === 1) {
				this.board = this.boards[0]
			}
		} catch (error) {
			console.error('fetchDeckBoards error:', error)
			this.loadError = t('assistant', 'Could not load your Deck boards')
		} finally {
			this.loadingBoards = false
		}
	},

	methods: {
		onUpdateOpen(open) {
			if (!open && !this.creating) {
				this.$emit('close')
			}
		},
		async loadStacks(board) {
			this.stack = null
			this.stacks = []
			if (board === null) {
				return
			}
			this.loadingStacks = true
			try {
				const stacks = await fetchDeckStacks(board.id)
				// the board may have changed in the meantime
				if (this.board?.id === board.id) {
					this.stacks = stacks
					this.stack = stacks[0] ?? null
				}
			} catch (error) {
				console.error('fetchDeckStacks error:', error)
				this.loadError = t('assistant', 'Could not load the lists of this board')
			} finally {
				this.loadingStacks = false
			}
		},
		async create() {
			if (!this.canCreate) {
				return
			}
			this.creating = true
			try {
				const url = await createDeckCard(this.board.id, this.stack.id, this.title.trim(), this.description)
				showSuccess(t('assistant', 'Card created in "{board}". Click to open it.', { board: this.board.title }), {
					onClick: () => window.open(url, '_blank', 'noopener'),
				})
				this.$emit('close')
			} catch (error) {
				console.error('createDeckCard error:', error)
				showError(t('assistant', 'Could not create the card'))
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

	&__hint {
		color: var(--color-text-maxcontrast);
	}
}
</style>
