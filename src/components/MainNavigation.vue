<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcAppNavigationList class="main-navigation" :aria-label="t('assistant', 'Assistant')">
		<NcAppNavigationItem v-if="chatAvailable"
			:name="t('assistant', 'New conversation')"
			:active="current === 'new'"
			@click.prevent="$emit('new-conversation')">
			<template #icon>
				<MessagePlusOutlineIcon :size="20" />
			</template>
		</NcAppNavigationItem>
		<NcAppNavigationItem v-if="automationsAvailable"
			:name="t('assistant', 'Automations')"
			:active="current === 'automations'"
			@click.prevent="$emit('open-automations')">
			<template #icon>
				<LightningBoltOutlineIcon :size="20" />
			</template>
		</NcAppNavigationItem>
		<NcAppNavigationItem v-if="workshopAvailable"
			:name="workshopLabel"
			:active="current === 'workshop'"
			@click.prevent="$emit('open-workshop')">
			<template #icon>
				<HammerScrewdriverIcon :size="20" />
			</template>
		</NcAppNavigationItem>
	</NcAppNavigationList>
</template>

<script>
import HammerScrewdriverIcon from 'vue-material-design-icons/HammerScrewdriver.vue'
import LightningBoltOutlineIcon from 'vue-material-design-icons/LightningBoltOutline.vue'
import MessagePlusOutlineIcon from 'vue-material-design-icons/MessagePlusOutline.vue'

import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcAppNavigationList from '@nextcloud/vue/components/NcAppNavigationList'

export default {
	name: 'MainNavigation',

	components: {
		HammerScrewdriverIcon,
		LightningBoltOutlineIcon,
		MessagePlusOutlineIcon,
		NcAppNavigationItem,
		NcAppNavigationList,
	},

	props: {
		/**
		 * The entry of the open page: 'new', 'automations' or 'workshop',
		 * null when an existing conversation is open
		 */
		current: {
			type: [String, null],
			default: null,
		},
		chatAvailable: {
			type: Boolean,
			default: true,
		},
		automationsAvailable: {
			type: Boolean,
			default: false,
		},
		workshopAvailable: {
			type: Boolean,
			default: false,
		},
	},

	emits: [
		'new-conversation',
		'open-automations',
		'open-workshop',
	],

	data() {
		return {
			// TRANSLATORS the page with all the tools for text, images, audio and files: a place to make things, not a training event
			workshopLabel: t('assistant', 'Workshop'),
		}
	},
}
</script>

<style lang="scss" scoped>
.main-navigation {
	flex: 0 0 auto;
	height: auto !important;
}
</style>
