<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -->
<template>
	<NcAppNavigationItem
		:active="active"
		:name="name"
		:title="name"
		:aria-description="name"
		:editable="false"
		@click="$emit('click')">
		<!-- Not using the #actions slot: it mounts its menu in the first #app-navigation-vue of the page,
		which belongs to the host app (below the modal) when the assistant is opened in a modal -->
		<template #counter>
			<NcCounterBubble v-if="matchCount !== null"
				:count="matchCount"
				:title="n('assistant', '%n matching message', '%n matching messages', matchCount)" />
			<NcActions v-model:open="menuOpen"
				class="conversation-actions"
				:class="{ 'conversation-actions--open': menuOpen }"
				:inline="organizable ? 0 : 1"
				variant="tertiary">
				<template v-if="organizable">
					<NcActionButton v-if="!session.is_archived"
						close-after-click
						:disabled="updating"
						@click="$emit('update', { is_pinned: !session.is_pinned })">
						<template #icon>
							<NcIconSvgWrapper :svg="session.is_pinned ? keepOffSymbol : keepSymbol" />
						</template>
						{{ session.is_pinned ? t('assistant', 'Unpin') : t('assistant', 'Pin') }}
					</NcActionButton>
					<NcActionButton close-after-click
						:disabled="updating"
						@click="$emit('update', { is_archived: !session.is_archived })">
						<template #icon>
							<NcIconSvgWrapper :svg="session.is_archived ? unarchiveSymbol : archiveSymbol" />
						</template>
						{{ session.is_archived ? t('assistant', 'Unarchive') : t('assistant', 'Archive') }}
					</NcActionButton>
				</template>
				<NcActionButton close-after-click @click="$emit('delete')">
					<template #icon>
						<TrashCanOutlineIcon v-if="!deleting" :size="20" />
						<NcLoadingIcon v-else :size="20" />
					</template>
					{{ t('assistant', 'Delete') }}
				</NcActionButton>
			</NcActions>
		</template>
	</NcAppNavigationItem>
</template>

<script>
import ArchiveSymbol from '@material-symbols/svg-700/outlined/archive.svg?raw'
import KeepSymbol from '@material-symbols/svg-700/outlined/keep.svg?raw'
import KeepOffSymbol from '@material-symbols/svg-700/outlined/keep_off.svg?raw'
import UnarchiveSymbol from '@material-symbols/svg-700/outlined/unarchive.svg?raw'
import TrashCanOutlineIcon from 'vue-material-design-icons/TrashCanOutline.vue'

import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcCounterBubble from '@nextcloud/vue/components/NcCounterBubble'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'

export default {
	name: 'ConversationListItem',

	components: {
		NcActionButton,
		NcActions,
		NcAppNavigationItem,
		NcCounterBubble,
		NcIconSvgWrapper,
		NcLoadingIcon,
		TrashCanOutlineIcon,
	},

	props: {
		// { id: number, title: string, timestamp: number, is_pinned: boolean, is_archived: boolean }
		session: {
			type: Object,
			required: true,
		},
		name: {
			type: String,
			required: true,
		},
		active: {
			type: Boolean,
			default: false,
		},
		// number of messages matching the search, null when not searching
		matchCount: {
			type: Number,
			default: null,
		},
		// whether the conversation can be pinned and archived
		organizable: {
			type: Boolean,
			default: true,
		},
		// whether a pin or archive request is running
		updating: {
			type: Boolean,
			default: false,
		},
		deleting: {
			type: Boolean,
			default: false,
		},
	},

	emits: [
		'click',
		'update',
		'delete',
	],

	data() {
		return {
			archiveSymbol: ArchiveSymbol,
			keepSymbol: KeepSymbol,
			keepOffSymbol: KeepOffSymbol,
			unarchiveSymbol: UnarchiveSymbol,
			menuOpen: false,
		}
	},
}
</script>

<style lang="scss" scoped>
:deep(.app-navigation-entry .app-navigation-entry__utils .app-navigation-entry__counter-wrapper) {
	margin-inline-end: 0;
}

// same behavior as the #actions slot: only visible when the item is active, hovered or focused
.conversation-actions {
	opacity: 0;
	pointer-events: none;
}

.app-navigation-entry.active .conversation-actions,
.app-navigation-entry:hover .conversation-actions,
.app-navigation-entry:focus-within .conversation-actions,
.conversation-actions--open {
	opacity: 1;
	pointer-events: auto;
}
</style>
