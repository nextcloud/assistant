<!--
  - SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<section class="agency-confirmation" :aria-label="title">
		<h3 class="agency-confirmation__title">
			{{ title }}
		</h3>
		<ul v-if="facts.length > 0"
			class="agency-confirmation__facts"
			:class="{
				'agency-confirmation__facts--warning': isWarning,
				'agency-confirmation__facts--pairs': facts.length === 4,
			}"
			:aria-label="t('assistant', 'What to know before you confirm')">
			<li v-for="fact in facts"
				:key="fact.id"
				class="agency-confirmation__fact">
				<component :is="fact.icon" :size="20" />
				<span>
					<strong>{{ fact.label }}</strong>
					<span class="agency-confirmation__fact-description">{{ fact.description }}</span>
				</span>
			</li>
		</ul>
		<AgencyActions :actions="actions"
			@review-loading="reviewLoading = $event" />
		<div class="agency-confirmation__footer">
			<!-- a scheduled task has no input field to adjust the request with -->
			<p v-if="isAssignment" class="agency-confirmation__hint">
				{{ t('assistant', 'Clicking "Cancel" ends this run. The next run starts as scheduled.') }}
			</p>
			<NcButton v-else
				class="agency-confirmation__change"
				variant="tertiary"
				:title="t('assistant', 'Write a new message to change what the Assistant should do')"
				@click="$emit('change-request')">
				{{ t('assistant', 'Change request') }}
				<template #icon>
					<PencilOutlineIcon :size="20" />
				</template>
			</NcButton>
			<div class="agency-confirmation__buttons">
				<NcButton variant="secondary"
					@click="$emit('reject')">
					{{ t('assistant', 'Cancel') }}
				</NcButton>
				<NcButton variant="primary"
					:disabled="reviewLoading"
					@click="$emit('confirm')">
					{{ confirmLabel }}
					<template #icon>
						<CheckIcon :size="20" />
					</template>
				</NcButton>
			</div>
		</div>
	</section>
</template>

<script>
import CheckIcon from 'vue-material-design-icons/Check.vue'
import PencilOutlineIcon from 'vue-material-design-icons/PencilOutline.vue'

import NcButton from '@nextcloud/vue/components/NcButton'

import AgencyActions from './AgencyActions.vue'

import { getFacts } from '../../agencyFacts.js'
import { describeFacts } from './agencyFactTexts.js'

export default {
	name: 'AgencyConfirmation',

	components: {
		AgencyActions,
		CheckIcon,
		NcButton,
		PencilOutlineIcon,
	},

	props: {
		actions: {
			type: Array,
			required: true,
		},
		isAssignment: {
			type: Boolean,
			default: false,
		},
	},

	emits: [
		'change-request',
		'confirm',
		'reject',
	],

	data: () => {
		return {
			// an action's reviewable content is still loading: approving
			// before it settles would bypass the content review
			reviewLoading: false,
		}
	},

	computed: {
		title() {
			return n('assistant', 'Confirm %n action?', 'Confirm %n actions?', this.actions.length)
		},

		confirmLabel() {
			return this.actions.length === 1
				? t('assistant', 'Confirm')
				: n('assistant', 'Confirm %n action', 'Confirm %n actions', this.actions.length)
		},

		facts() {
			return describeFacts(this.actions)
		},

		isWarning() {
			const { reach, loss, undo } = getFacts(this.actions)
			return loss !== null
				|| ['irreversible', 'unknown'].includes(undo?.state)
				|| reach?.state === 'unknown'
		},
	},
}
</script>

<style lang="scss" scoped>
.agency-confirmation {
	box-sizing: border-box;
	width: 100%;
	max-width: 700px;
	border: 1px solid var(--color-border-maxcontrast);
	border-radius: var(--border-radius-container, var(--border-radius-large));
	background-color: var(--color-main-background);
	// not hidden: that would keep the footer from sticking to the visible area
	overflow: clip;
	container-type: inline-size;
	animation: agency-confirmation-rise var(--animation-slow, 200ms) ease-out;

	&__title {
		margin: 0;
		padding: calc(var(--default-grid-baseline) * 3) calc(var(--default-grid-baseline) * 4);
		font-size: 1.1em;
		font-weight: bold;
	}

	&__facts {
		list-style: none;
		margin: 0;
		padding: calc(var(--default-grid-baseline) * 3) calc(var(--default-grid-baseline) * 4);
		display: grid;
		grid-template-columns: repeat(auto-fit, minmax(min(100%, 170px), 1fr));
		gap: calc(var(--default-grid-baseline) * 3) calc(var(--default-grid-baseline) * 4);
		background-color: var(--color-primary-element-light);
		color: var(--color-primary-element-light-text);

		// two rows of two rather than three and one that is left over
		&--pairs {
			grid-template-columns: repeat(auto-fit, minmax(min(100%, max(170px, 34%)), 1fr));
		}

		&--warning {
			background-color: var(--color-warning);
			color: var(--color-warning-text);
		}
	}

	&__fact {
		display: flex;
		align-items: flex-start;
		gap: calc(var(--default-grid-baseline) * 2);
		min-width: 0;

		strong {
			display: block;
		}

		// in line with the label, not with the middle of label and description
		> .material-design-icon {
			align-self: flex-start;
			margin-block-start: 1px;
		}
	}

	&__fact-description {
		display: block;
		font-size: var(--font-size-small, 13px);
	}

	// always in reach, also when the actions are longer than the visible area
	&__footer {
		position: sticky;
		// the padding of the chat area, below which the actions would show
		inset-block-end: -1em;
		background-color: var(--color-main-background);
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		justify-content: space-between;
		gap: calc(var(--default-grid-baseline) * 2);
		padding: calc(var(--default-grid-baseline) * 3) calc(var(--default-grid-baseline) * 4);
		border-top: 1px solid var(--color-border);
	}

	&__hint {
		flex: 1 1 200px;
		margin: 0;
		font-size: var(--font-size-small, 13px);
		color: var(--color-text-maxcontrast);
	}

	&__change {
		// line the icon up with the content above
		margin-inline-start: calc(var(--default-grid-baseline) * -2);
	}

	&__buttons {
		display: flex;
		flex-wrap: wrap;
		gap: calc(var(--default-grid-baseline) * 2);
		margin-inline-start: auto;
	}
}

// on a small screen the facts and the whole footer would cover the actions: the facts are
// shorter, and only the answer stays in reach
@container (max-width: 450px) {
	.agency-confirmation {
		// one line per fact, so the first action is in view as well
		&__facts {
			gap: calc(var(--default-grid-baseline) * 1.5);
		}

		&__fact strong,
		&__fact-description {
			display: inline;
		}

		&__fact strong {
			margin-inline-end: var(--default-grid-baseline);
		}

		&__footer {
			display: contents;
		}

		&__hint,
		&__change {
			margin: calc(var(--default-grid-baseline) * 2);
		}

		&__buttons {
			position: sticky;
			inset-block-end: -1em;
			justify-content: flex-end;
			padding: calc(var(--default-grid-baseline) * 2) calc(var(--default-grid-baseline) * 4);
			border-top: 1px solid var(--color-border);
			background-color: var(--color-main-background);
		}
	}
}

@keyframes agency-confirmation-rise {
	from {
		opacity: 0;
		transform: translateY(8px);
	}
}

@media (prefers-reduced-motion: reduce) {
	.agency-confirmation {
		animation: none;
	}
}
</style>
