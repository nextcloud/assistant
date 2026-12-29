<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcAppContent class="workshop">
		<div class="workshop__content">
			<h2 class="workshop__title">
				{{ title }}
			</h2>
			<p class="workshop__subtitle">
				{{ t('assistant', 'Tools for text, images, audio and files.') }}
			</p>
			<section v-for="group in groups"
				:key="group.id"
				:aria-labelledby="'workshop-group-' + group.id">
				<h3 :id="'workshop-group-' + group.id" class="workshop__group-title">
					{{ group.name }}
				</h3>
				<ul class="workshop__tools">
					<li v-for="tool in group.tools" :key="tool.id">
						<button class="workshop-tool"
							type="button"
							@click="$emit('select', tool.id)">
							<component :is="getToolIcon(tool)" class="workshop-tool__icon" :size="24" />
							<span class="workshop-tool__text">
								<span class="workshop-tool__name">{{ tool.name }}</span>
								<span v-if="tool.description"
									class="workshop-tool__description"
									:title="tool.description">
									{{ tool.description }}
								</span>
							</span>
						</button>
					</li>
				</ul>
			</section>
		</div>
	</NcAppContent>
</template>

<script>
import NcAppContent from '@nextcloud/vue/components/NcAppContent'

import { getToolIcon, groupTools } from '../workshopTools.js'

export default {
	name: 'ToolWorkshop',

	components: {
		NcAppContent,
	},

	props: {
		/** Task types of the tools, sorted by priority */
		tools: {
			type: Array,
			required: true,
		},
	},

	emits: ['select'],

	data() {
		return {
			// TRANSLATORS the page with all the tools for text, images, audio and files: a place to make things, not a training event
			title: t('assistant', 'Workshop'),
		}
	},

	computed: {
		groups() {
			return groupTools(this.tools)
		},
	},

	methods: {
		getToolIcon,
	},
}
</script>

<style lang="scss" scoped>
.workshop {
	&__content {
		box-sizing: border-box;
		width: 100%;
		max-width: 936px;
		margin: 0 auto;
		// leaves room for the button that opens the navigation
		padding: calc(var(--default-clickable-area) + var(--default-grid-baseline) * 3) calc(var(--default-grid-baseline) * 4) calc(var(--default-grid-baseline) * 6);
	}

	&__title {
		margin: 0;
		font-size: 22px;
		line-height: 30px;
	}

	&__subtitle {
		margin: 0;
		color: var(--color-text-maxcontrast);
	}

	&__group-title {
		margin: calc(var(--default-grid-baseline) * 5) 0 calc(var(--default-grid-baseline) * 2);
		font-size: var(--default-font-size);
		line-height: var(--default-line-height);
	}

	&__tools {
		display: grid;
		grid-template-columns: repeat(auto-fill, minmax(min(100%, 260px), 1fr));
		gap: calc(var(--default-grid-baseline) * 2);
		margin: 0;
		padding: 0;
		list-style: none;
	}
}

.workshop-tool {
	display: flex;
	align-items: center;
	gap: calc(var(--default-grid-baseline) * 3);
	width: 100%;
	height: 100%;
	min-height: 60px;
	margin: 0;
	padding: calc(var(--default-grid-baseline) * 2) calc(var(--default-grid-baseline) * 3);
	border: 1px solid var(--color-border-dark);
	border-radius: var(--border-radius-container);
	background-color: var(--color-main-background);
	color: var(--color-main-text);
	font-size: var(--default-font-size);
	font-weight: normal;
	text-align: start;
	white-space: normal;
	cursor: pointer;
	transition: background-color var(--animation-quick) ease-in-out;

	&__icon {
		flex-shrink: 0;
		color: var(--color-primary-element);
	}

	&__text {
		display: flex;
		flex-direction: column;
		min-width: 0;
	}

	&__name {
		font-weight: 500;
		overflow-wrap: anywhere;
	}

	&__description {
		display: -webkit-box;
		overflow: hidden;
		-webkit-box-orient: vertical;
		-webkit-line-clamp: 2;
		line-clamp: 2;
		color: var(--color-text-maxcontrast);
		font-size: var(--font-size-small, 13px);
		line-height: 1.4;
	}
}

// the global button styles of the server use a selector with a higher specificity
// for hover and focus, so the states of the tools need one as well
.workshop .workshop__tools button.workshop-tool {
	&:hover,
	&:focus {
		border-color: var(--color-border-dark);
		background-color: var(--color-main-background);
		color: var(--color-main-text);
		outline: none;
	}

	&:hover {
		background-color: var(--color-background-hover);
	}

	&:active {
		background-color: var(--color-background-dark);
	}

	// same focus ring as NcButton
	&:focus-visible {
		outline: 2px solid var(--color-main-text);
		box-shadow: 0 0 0 4px var(--color-main-background);
	}
}

@media (prefers-reduced-motion: reduce) {
	.workshop-tool {
		transition: none;
	}
}
</style>
