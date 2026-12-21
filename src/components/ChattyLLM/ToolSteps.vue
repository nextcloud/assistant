<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="tool-steps">
		<NcButton v-if="!streaming"
			class="tool-steps__toggle"
			variant="tertiary"
			alignment="start-reverse"
			size="small"
			:aria-expanded="expanded ? 'true' : 'false'"
			:aria-controls="listId"
			@click="expanded = !expanded">
			<template #icon>
				<NcIconSvgWrapper class="tool-steps__chevron"
					:class="{ 'tool-steps__chevron--open': expanded }"
					:svg="chevronSvg"
					:size="20" />
			</template>
			{{ n('assistant', 'Used %n tool', 'Used %n tools', steps.length) }}
		</NcButton>
		<ol v-show="expanded || streaming"
			:id="listId"
			class="tool-steps__list"
			:aria-label="t('assistant', 'Tools used for this answer')"
			:aria-live="streaming ? 'polite' : undefined">
			<li v-for="(step, index) in steps"
				:key="step.id"
				class="tool-steps__step"
				:class="{ 'tool-steps__step--current': isCurrent(index) }">
				<NcLoadingIcon v-if="isCurrent(index)"
					class="tool-steps__icon"
					:size="20"
					:name="t('assistant', 'In progress')" />
				<NcIconSvgWrapper v-else
					class="tool-steps__icon"
					inline
					:svg="step.icon"
					:size="20" />
				<span class="tool-steps__label">{{ step.label }}</span>
			</li>
		</ol>
	</div>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'

import ChevronRightSvg from '@material-symbols/svg-700/outlined/chevron_right.svg?raw'

import { getToolStep } from './toolSteps.js'

let instanceCount = 0

export default {
	name: 'ToolSteps',

	components: {
		NcButton,
		NcIconSvgWrapper,
		NcLoadingIcon,
	},

	props: {
		// tool IDs in the order the agent used them, repeated calls included
		sources: {
			type: Array,
			required: true,
		},
		informationSourceNames: {
			type: Object,
			default: null,
		},
		// the answer is still being generated: show all steps, no toggle
		streaming: {
			type: Boolean,
			default: false,
		},
		// the last step is still running
		inProgress: {
			type: Boolean,
			default: false,
		},
	},

	data() {
		return {
			expanded: false,
			listId: `tool-steps-${++instanceCount}`,
			chevronSvg: ChevronRightSvg,
		}
	},

	computed: {
		steps() {
			// different tools can have the same step label (several ways to look up a file)
			const labels = new Set()
			return this.sources
				.map((source) => getToolStep(source, this.informationSourceNames))
				.filter((step) => {
					if (labels.has(step.label)) {
						return false
					}
					labels.add(step.label)
					return true
				})
		},
		// the step of the tool called last, which can be an earlier step when a tool is called again
		currentLabel() {
			const lastSource = this.sources[this.sources.length - 1]
			return lastSource === undefined ? null : getToolStep(lastSource, this.informationSourceNames).label
		},
	},

	methods: {
		isCurrent(index) {
			return this.streaming && this.inProgress && this.steps[index].label === this.currentLabel
		},
	},
}
</script>

<style lang="scss" scoped>
.tool-steps {
	display: flex;
	flex-direction: column;
	align-items: flex-start;
	margin-bottom: calc(var(--default-grid-baseline) * 3);

	&__toggle {
		// align the text of the button with the text of the answer
		margin-inline-start: calc(var(--default-grid-baseline) * -3);
	}

	&__chevron {
		transition: transform var(--animation-quick);

		&--open {
			transform: rotate(90deg);
		}

		@media (prefers-reduced-motion: reduce) {
			transition: none;
		}
	}

	&__list {
		display: flex;
		flex-direction: column;
		gap: calc(var(--default-grid-baseline) * 2);
		margin: var(--default-grid-baseline) 0 0 0;
		padding-inline-start: calc(var(--default-grid-baseline) * 3);
		border-inline-start: 2px solid var(--color-border);
		list-style: none;
	}

	&__step {
		display: flex;
		align-items: center;
		gap: calc(var(--default-grid-baseline) * 2);
		color: var(--color-text-maxcontrast);

		&--current {
			color: var(--color-main-text);
		}
	}

	&__icon {
		flex-shrink: 0;
	}

	&__label {
		overflow-wrap: anywhere;
	}
}
</style>
