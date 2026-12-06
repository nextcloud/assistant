<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<ul class="context-quick-actions"
		:aria-label="t('assistant', 'Suggestions for {title}', { title: context.title })">
		<li v-for="action in actions" :key="action.label">
			<NcButton class="context-quick-actions__action"
				alignment="start"
				variant="secondary"
				wide
				@click="$emit('select', action)">
				<template #icon>
					<NcIconSvgWrapper :svg="action.ask ? askSymbol : sparkSymbol" :size="20" />
				</template>
				{{ action.label }}
			</NcButton>
		</li>
	</ul>
</template>

<script>
import ChatSymbol from '@material-symbols/svg-700/outlined/chat.svg?raw'
import SummarizeSymbol from '@material-symbols/svg-700/outlined/summarize.svg?raw'

import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'

import { getContextQuickActions } from './pageContext.js'

export default {
	name: 'ContextQuickActions',

	components: {
		NcButton,
		NcIconSvgWrapper,
	},

	props: {
		context: {
			type: Object,
			required: true,
		},
	},

	emits: ['select'],

	data() {
		return {
			askSymbol: ChatSymbol,
			sparkSymbol: SummarizeSymbol,
		}
	},

	computed: {
		actions() {
			return getContextQuickActions(this.context)
		},
	},
}
</script>

<style lang="scss" scoped>
.context-quick-actions {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 2);
	width: min(100%, 360px);
	margin: 0 auto;
}
</style>
