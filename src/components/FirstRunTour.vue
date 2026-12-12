<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div v-if="step"
		ref="bubble"
		:key="step.id"
		class="first-run-tour"
		:class="{ 'first-run-tour--above': placement.above }"
		:style="placement.style"
		role="dialog"
		aria-labelledby="assistant-tour-title"
		aria-describedby="assistant-tour-text"
		@keydown.esc.stop="finish">
		<span v-if="step.target"
			class="first-run-tour__arrow"
			:style="placement.arrowStyle" />
		<p class="first-run-tour__progress">
			{{ t('assistant', '{current} of {total}', { current: index + 1, total: steps.length }) }}
		</p>
		<h3 id="assistant-tour-title" class="first-run-tour__title">
			{{ step.title }}
		</h3>
		<p id="assistant-tour-text" class="first-run-tour__text">
			{{ step.text }}
		</p>
		<div class="first-run-tour__actions">
			<NcButton v-if="step.link"
				class="first-run-tour__link"
				variant="tertiary"
				size="small"
				:href="step.link.href"
				target="_blank">
				{{ step.link.text }}
			</NcButton>
			<NcButton v-if="!isLast"
				variant="tertiary"
				size="small"
				@click="finish">
				{{ t('assistant', 'Skip tour') }}
			</NcButton>
			<NcButton ref="next"
				variant="secondary"
				size="small"
				autofocus
				alignment="center-reverse"
				@click="next">
				<template v-if="!isLast" #icon>
					<NcIconSvgWrapper :svg="arrowSvg" directional />
				</template>
				{{ isLast ? t('assistant', 'Done') : t('assistant', 'Next') }}
			</NcButton>
		</div>
	</div>
</template>

<script>
import ArrowForwardSvg from '@material-symbols/svg-700/outlined/arrow_forward.svg?raw'

import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'

import axios from '@nextcloud/axios'
import { getCurrentUser } from '@nextcloud/auth'
import { loadState } from '@nextcloud/initial-state'
import { isRTL } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'

const MESSAGE_INPUT_SELECTOR = '.input-area [contenteditable]'
const MARGIN = 8
const GAP = 12

// the initial state only reflects the page load: remember a finished tour for later modals on the same page
let tourFinished = false

export default {
	name: 'FirstRunTour',

	components: {
		NcButton,
		NcIconSvgWrapper,
	},

	data() {
		return {
			arrowSvg: ArrowForwardSvg,
			steps: [],
			index: 0,
			placement: { above: false, style: {}, arrowStyle: {} },
		}
	},

	computed: {
		step() {
			return this.steps[this.index] ?? null
		},
		isLast() {
			return this.index === this.steps.length - 1
		},
	},

	watch: {
		async step(newStep) {
			this.resizeObserver?.disconnect()
			if (!newStep) {
				return
			}
			await this.$nextTick()
			if (!this.$refs.bubble) {
				return
			}
			this.place()
			this.resizeObserver.observe(this.$refs.bubble.offsetParent)
			if (newStep.target) {
				this.resizeObserver.observe(newStep.target)
			}
			this.$refs.next.$el.focus()
		},
	},

	mounted() {
		// the tour starts with the message input, so it only starts when the Assistant opens on the chat
		if (tourFinished || !loadState('assistant', 'show_tour', false)
			|| !this.$el.parentElement.querySelector(MESSAGE_INPUT_SELECTOR)) {
			return
		}
		this.resizeObserver = new ResizeObserver(() => this.place())
		this.steps = this.getSteps()
	},

	beforeUnmount() {
		this.resizeObserver?.disconnect()
	},

	methods: {
		/**
		 * The steps whose target is shown, so features this server lacks are skipped
		 */
		getSteps() {
			const container = this.$el.parentElement
			const steps = [
				{
					id: 'message',
					target: container.querySelector(MESSAGE_INPUT_SELECTOR),
					title: t('assistant', 'Ask anything'),
					text: t('assistant', 'Type a question or pick a suggestion.'),
				},
				{
					id: 'attach',
					target: container.querySelector('.input-area__attach'),
					title: t('assistant', 'Attach files'),
					text: t('assistant', 'Add documents or images from your device or from Nextcloud and ask about them.'),
				},
				{
					id: 'scheduled-tasks',
					target: container.querySelector('[data-category="assignments"]'),
					title: t('assistant', 'Let it work for you'),
					text: t('assistant', 'Scheduled tasks run on their own, for example to send you the weather every morning. Ask in chat to create one.'),
				},
			].filter(step => step.target)
			if (getCurrentUser()?.isAdmin) {
				steps.push({
					id: 'setup',
					target: null,
					title: t('assistant', 'Check the setup'),
					text: t('assistant', 'As an administrator, you choose the AI providers and which features are available.'),
					link: {
						href: generateUrl('/settings/admin/ai'),
						text: t('assistant', 'Open AI settings'),
					},
				})
			}
			return steps
		},
		/**
		 * Position the hint next to its target, relative to the closest positioned ancestor
		 */
		place() {
			const bubble = this.$refs.bubble
			if (!bubble) {
				return
			}
			const target = this.step.target
			if (target && !target.isConnected) {
				// the user left the view the hint points at
				this.next()
				return
			}
			const origin = bubble.offsetParent.getBoundingClientRect()
			const width = bubble.offsetWidth
			const height = bubble.offsetHeight
			if (!target) {
				this.placement = {
					above: false,
					style: {
						left: `${(origin.width - width) / 2}px`,
						top: `${(origin.height - height) / 2}px`,
					},
					arrowStyle: {},
				}
				return
			}
			const rect = target.getBoundingClientRect()
			const above = rect.top + rect.height / 2 - origin.top > origin.height / 2
			const rtl = isRTL()
			const start = rtl ? rect.right - width : rect.left
			const left = Math.min(Math.max(start - origin.left, MARGIN), origin.width - width - MARGIN)
			// point at the middle of small targets and near the start of wide ones like the input
			const pointerOffset = Math.min(rect.width / 2, 32)
			const pointerX = rtl ? rect.right - pointerOffset : rect.left + pointerOffset
			this.placement = {
				above,
				style: {
					left: `${left}px`,
					top: above
						? `${rect.top - origin.top - height - GAP}px`
						: `${rect.bottom - origin.top + GAP}px`,
				},
				arrowStyle: {
					left: `${Math.min(Math.max(pointerX - origin.left - left, 2 * GAP), width - 2 * GAP)}px`,
				},
			}
		},
		next() {
			if (this.isLast) {
				this.finish()
				return
			}
			this.index++
		},
		finish() {
			tourFinished = true
			this.steps = []
			this.$el.parentElement?.querySelector(MESSAGE_INPUT_SELECTOR)?.focus()
			axios.put(generateUrl('/apps/assistant/config'), { values: { tour_seen: '1' } })
				.catch((error) => {
					console.error('[assistant] Failed to save that the tour was seen', error)
				})
		},
	},
}
</script>

<style scoped lang="scss">
.first-run-tour {
	position: absolute;
	// above the app navigation
	z-index: 1900;
	width: min(340px, calc(100% - 2 * 8px));
	padding: calc(3 * var(--default-grid-baseline));
	border-radius: var(--border-radius-container);
	background-color: var(--color-main-background);
	color: var(--color-main-text);
	border: 1px solid var(--color-border);
	box-shadow: 0 2px 6px var(--color-box-shadow);
	animation: first-run-tour-fade var(--animation-quick) ease-out;

	@media (prefers-reduced-motion: reduce) {
		animation: none;
	}

	&__arrow {
		position: absolute;
		top: -7px;
		width: 12px;
		height: 12px;
		border: 1px solid var(--color-border);
		// rotated by 45deg, so only the top and left edges form the tip
		border-right-color: transparent;
		border-bottom-color: transparent;
		background-color: inherit;
		transform: translateX(-50%) rotate(45deg);
	}

	&--above &__arrow {
		top: auto;
		bottom: -7px;
		border-color: var(--color-border);
		border-top-color: transparent;
		border-left-color: transparent;
	}

	&__progress {
		color: var(--color-text-maxcontrast);
		font-size: var(--font-size-small);
	}

	&__title {
		margin: var(--default-grid-baseline) 0;
		font-size: var(--default-font-size);
		font-weight: bold;
	}

	&__link {
		margin-inline-end: auto;
	}

	&__actions {
		display: flex;
		flex-wrap: wrap;
		justify-content: flex-end;
		gap: var(--default-grid-baseline);
		margin-top: calc(2 * var(--default-grid-baseline));
	}
}

@keyframes first-run-tour-fade {
	from {
		opacity: 0;
	}
}
</style>
