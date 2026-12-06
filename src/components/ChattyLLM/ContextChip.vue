<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="context-chip"
		:class="{ 'context-chip--unusable': status.usage === null }"
		role="group"
		:aria-label="t('assistant', 'Context of the current page')">
		<img v-if="iconUrl"
			class="context-chip__icon"
			:src="iconUrl"
			alt="">
		<NcIconSvgWrapper v-else
			class="context-chip__icon"
			:svg="iconSvg"
			:size="20" />
		<div class="context-chip__text">
			<span class="context-chip__title" :title="context.title">
				{{ context.title }}
			</span>
			<span class="context-chip__status">
				{{ statusText }}
			</span>
		</div>
		<NcButton class="context-chip__dismiss"
			:aria-label="t('assistant', 'Don\'t use this')"
			:title="t('assistant', 'Don\'t use this')"
			size="small"
			variant="tertiary"
			@click="$emit('dismiss')">
			<template #icon>
				<NcIconSvgWrapper :svg="closeSymbol" :size="20" />
			</template>
		</NcButton>
	</div>
</template>

<script>
import CloseSymbol from '@material-symbols/svg-700/outlined/close.svg?raw'

import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'

import { CONTEXT_USAGE, getContextIconSvg } from './pageContext.js'

export default {
	name: 'ContextChip',

	components: {
		NcButton,
		NcIconSvgWrapper,
	},

	props: {
		context: {
			type: Object,
			required: true,
		},
		/**
		 * { usage: string|null, used: boolean, reason: string }
		 */
		status: {
			type: Object,
			required: true,
		},
	},

	emits: ['dismiss'],

	data() {
		return {
			closeSymbol: CloseSymbol,
		}
	},

	computed: {
		iconUrl() {
			const icon = this.context.icon ?? ''
			return icon.startsWith('/') || icon.startsWith('https://') ? icon : null
		},
		iconSvg() {
			return getContextIconSvg(this.context)
		},
		statusText() {
			switch (this.status.usage) {
				case CONTEXT_USAGE.ATTACH:
					return this.status.used
						? t('assistant', 'Already attached in this conversation')
						: t('assistant', 'Attached to your next message')
				case CONTEXT_USAGE.NOTE:
					return this.status.used
						? t('assistant', 'Already mentioned in this conversation')
						: t('assistant', 'Mentioned in your next message')
				case CONTEXT_USAGE.QUOTE:
					return t('assistant', 'Quoted in your next message')
				default:
					return this.status.reason
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.context-chip {
	display: flex;
	align-items: center;
	gap: calc(var(--default-grid-baseline) * 2);
	padding: var(--default-grid-baseline) var(--default-grid-baseline) var(--default-grid-baseline) calc(var(--default-grid-baseline) * 2);
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-element);
	background-color: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);

	&--unusable {
		background-color: var(--color-background-hover);
		color: var(--color-text-maxcontrast);
	}

	&__icon {
		flex: 0 0 auto;
		width: 20px;
		height: 20px;
	}

	&__text {
		display: flex;
		flex-direction: column;
		flex: 1 1 auto;
		min-width: 0;
		line-height: 1.3;
	}

	&__title {
		font-weight: bold;
		overflow: hidden;
		text-overflow: ellipsis;
		white-space: nowrap;
	}

	&__status {
		font-size: var(--font-size-small);
		overflow: hidden;
		text-overflow: ellipsis;
		white-space: nowrap;
	}

	&__dismiss {
		flex: 0 0 auto;
		color: inherit;
	}
}
</style>
