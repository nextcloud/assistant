<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="welcome-screen">
		<NcAssistantIcon class="welcome-screen__icon" :size="40" />
		<ul ref="ideas"
			class="welcome-screen__ideas"
			:aria-label="t('assistant', 'Ideas to start with')">
			<li v-for="idea in visibleIdeas" :key="idea.label">
				<button class="welcome-idea"
					type="button"
					@click="$emit('select', idea.message)">
					<NcIconSvgWrapper class="welcome-idea__icon" :svg="idea.icon" :size="20" />
					<span class="welcome-idea__label">{{ idea.label }}</span>
				</button>
			</li>
		</ul>
		<NcButton v-if="hasMore"
			variant="tertiary"
			@click="showMore">
			<template #icon>
				<ChevronDownIcon :size="20" />
			</template>
			{{ t('assistant', 'Show more') }}
		</NcButton>
		<p v-else class="welcome-screen__end">
			{{ t('assistant', 'These are all ideas') }}
		</p>
	</div>
</template>

<script>
import ChevronDownIcon from 'vue-material-design-icons/ChevronDown.vue'

import NcAssistantIcon from '@nextcloud/vue/components/NcAssistantIcon'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'

import { getStartIdeas } from './startIdeas.js'

// number of ideas shown at first, and added with each click on "Show more"
const STEP = 2

export default {
	name: 'WelcomeScreen',

	components: {
		ChevronDownIcon,
		NcAssistantIcon,
		NcButton,
		NcIconSvgWrapper,
	},

	props: {
		agencyAvailable: {
			type: Boolean,
			default: false,
		},
	},

	emits: ['select'],

	data() {
		return {
			ideas: getStartIdeas(this.agencyAvailable),
			visibleCount: STEP,
		}
	},

	computed: {
		visibleIdeas() {
			return this.ideas.slice(0, this.visibleCount)
		},
		hasMore() {
			return this.visibleCount < this.ideas.length
		},
	},

	methods: {
		showMore() {
			const firstNew = this.visibleCount
			this.visibleCount += STEP
			// the button moves down and disappears in the end: continue at the first new idea
			this.$nextTick(() => {
				this.$refs.ideas?.querySelectorAll('button')[firstNew]?.focus()
			})
		},
	},
}
</script>

<style lang="scss" scoped>
.welcome-screen {
	display: flex;
	flex-direction: column;
	align-items: center;
	box-sizing: border-box;
	width: 100%;
	max-width: var(--assistant-column-width);
	// sits at the bottom, directly above the input field. An auto margin never pushes
	// content out of reach above the top of the scroll area, unlike justify-content: end
	margin: auto auto 0;

	&__icon {
		margin-bottom: calc(var(--default-grid-baseline) * 4);
	}

	&__ideas {
		display: grid;
		grid-template-columns: repeat(auto-fit, minmax(min(100%, 230px), 1fr));
		gap: calc(var(--default-grid-baseline) * 2);
		width: 100%;
		margin: 0 0 var(--default-grid-baseline);
		padding: 0;
		list-style: none;
	}

	&__end {
		display: flex;
		align-items: center;
		min-height: var(--default-clickable-area);
		margin: 0;
		color: var(--color-text-maxcontrast);
	}
}

.welcome-idea {
	display: flex;
	align-items: center;
	gap: calc(var(--default-grid-baseline) * 2);
	width: 100%;
	height: 100%;
	min-height: 48px;
	margin: 0;
	padding: calc(var(--default-grid-baseline) * 2) calc(var(--default-grid-baseline) * 3);
	border: 1px solid var(--color-primary-element);
	border-radius: 8px;
	background-color: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);
	font-size: var(--default-font-size);
	font-weight: 500;
	text-align: start;
	white-space: normal;
	cursor: pointer;
	transition: background-color var(--animation-quick) ease-in-out;

	&__icon {
		flex-shrink: 0;
		min-width: 20px !important;
		min-height: 20px !important;
		// the server fades icons in buttons
		opacity: 1 !important;

		:deep(svg) {
			display: block;
		}
		color: var(--color-primary-element);
	}
}

// the global button styles of the server use a selector with a higher specificity
// for hover and focus, so the states of the ideas need one as well
.welcome-screen .welcome-screen__ideas button.welcome-idea {
	&:hover,
	&:focus {
		border-color: var(--color-primary-element);
		background-color: var(--color-primary-element-light);
		color: var(--color-primary-element-light-text);
		outline: none;
	}

	&:hover,
	&:active {
		background-color: var(--color-primary-element-light-hover);
	}

	// same focus ring as NcButton
	&:focus-visible {
		outline: 2px solid var(--color-main-text);
		box-shadow: 0 0 0 4px var(--color-main-background);
	}
}

@media (prefers-reduced-motion: reduce) {
	.welcome-idea {
		transition: none;
	}
}
</style>
