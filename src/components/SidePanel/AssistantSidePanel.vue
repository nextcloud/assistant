<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div ref="panel"
		class="assistant-side-panel"
		@keydown.esc="onEscape">
		<div v-if="!isMobile"
			class="assistant-side-panel__resize-handle"
			role="separator"
			tabindex="0"
			aria-orientation="vertical"
			:aria-label="t('assistant', 'Resize the Assistant panel')"
			:aria-valuenow="width"
			:aria-valuemin="minWidth"
			:aria-valuemax="maxWidth"
			@pointerdown="onResizeStart"
			@keydown="onResizeKeydown" />
		<h2 class="hidden-visually">
			{{ t('assistant', 'Nextcloud Assistant') }}
		</h2>
		<ChattyLLMInputForm ref="chat"
			class="assistant-side-panel__chat"
			:is-assignment="false"
			:compact="true"
			:initial-session-id="initialSessionId"
			:page-context="usedContext"
			@session-changed="onSessionChanged"
			@dismiss-context="onDismissContext">
			<template #compactActions>
				<NcButton :aria-label="t('assistant', 'Open full Assistant')"
					:title="t('assistant', 'Open full Assistant')"
					:href="fullAssistantUrl"
					variant="tertiary">
					<template #icon>
						<NcIconSvgWrapper :svg="openFullSymbol" :size="20" />
					</template>
				</NcButton>
				<NcButton ref="closeButton"
					:aria-label="t('assistant', 'Close the Assistant panel')"
					:title="t('assistant', 'Close')"
					variant="tertiary"
					@click="$emit('close')">
					<template #icon>
						<NcIconSvgWrapper :svg="closeSymbol" :size="20" />
					</template>
				</NcButton>
			</template>
		</ChattyLLMInputForm>
	</div>
</template>

<script>
import CloseSymbol from '@material-symbols/svg-700/outlined/close.svg?raw'
import OpenInFullSymbol from '@material-symbols/svg-700/outlined/open_in_full.svg?raw'

import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import { useIsMobile } from '@nextcloud/vue/composables/useIsMobile'

import ChattyLLMInputForm from '../ChattyLLM/ChattyLLMInputForm.vue'

import { generateUrl } from '@nextcloud/router'
import { watchPageContext } from '../../sidePanel/builtinContext.js'
import { requestAppContext } from '../../sidePanel/context.js'
import {
	PANEL_MIN_WIDTH,
	applyPanelWidth,
	clampPanelWidth,
	getMaxPanelWidth,
	getStoredSessionId,
	getStoredWidth,
	storeSessionId,
	storeWidth,
} from '../../sidePanel/state.js'

const RESIZE_STEP = 16

export default {
	name: 'AssistantSidePanel',

	components: {
		ChattyLLMInputForm,
		NcButton,
		NcIconSvgWrapper,
	},

	provide() {
		return {
			providedCurrentTaskId: () => null,
			streaming: () => false,
		}
	},

	props: {
		/**
		 * Move the focus into the panel once it is ready (when the user opened it)
		 */
		autoFocus: {
			type: Boolean,
			default: true,
		},
	},

	emits: ['close'],

	setup() {
		return { isMobile: useIsMobile() }
	},

	data() {
		return {
			width: clampPanelWidth(getStoredWidth()),
			minWidth: PANEL_MIN_WIDTH,
			maxWidth: getMaxPanelWidth(),
			initialSessionId: getStoredSessionId(),
			sessionId: getStoredSessionId(),
			pageContext: null,
			// key of the context the user chose not to use, until the page context changes
			dismissedContextKey: null,
			contextWatcher: null,
			resizeStart: null,
			closeSymbol: CloseSymbol,
			openFullSymbol: OpenInFullSymbol,
		}
	},

	computed: {
		pageContextKey() {
			return this.pageContext ? JSON.stringify(this.pageContext) : null
		},
		usedContext() {
			return this.pageContextKey !== null && this.pageContextKey !== this.dismissedContextKey
				? this.pageContext
				: null
		},
		fullAssistantUrl() {
			return this.sessionId !== null
				? generateUrl('/apps/assistant/?sessionId={sessionId}', { sessionId: this.sessionId })
				: generateUrl('/apps/assistant/')
		},
	},

	mounted() {
		this.contextWatcher = watchPageContext((context) => {
			this.pageContext = context
		})
		// load-order safety: apps that announced their context before the panel was loaded do it again
		requestAppContext()
		if (this.autoFocus) {
			this.focus()
		}
	},

	beforeUnmount() {
		this.contextWatcher?.stop()
		this.stopResize()
	},

	methods: {
		focus() {
			this.$nextTick(() => {
				// the composer if it can take the focus already, the close button otherwise
				this.$refs.chat?.focusComposer()
				this.$nextTick(() => {
					if (!this.$refs.panel?.contains(document.activeElement)) {
						this.$refs.closeButton?.$el?.focus()
					}
				})
			})
		},

		onEscape(event) {
			// handled by an inner element, e.g. stopping a generation
			if (event.defaultPrevented) {
				return
			}
			// only the panel closes, not a modal of the page like the Viewer
			event.preventDefault()
			event.stopPropagation()
			this.$emit('close')
		},

		onSessionChanged(sessionId) {
			this.sessionId = sessionId
			storeSessionId(sessionId)
		},

		onDismissContext() {
			this.dismissedContextKey = this.pageContextKey
		},

		isRtl() {
			return window.getComputedStyle(this.$el).direction === 'rtl'
		},

		setWidth(width) {
			this.maxWidth = getMaxPanelWidth()
			this.width = clampPanelWidth(width)
			applyPanelWidth(this.width)
		},

		onResizeKeydown(event) {
			// the panel is at the end of the reading direction: moving the handle towards the start widens it
			const towardsStart = this.isRtl() ? 'ArrowRight' : 'ArrowLeft'
			const towardsEnd = this.isRtl() ? 'ArrowLeft' : 'ArrowRight'
			const steps = {
				[towardsStart]: this.width + RESIZE_STEP,
				[towardsEnd]: this.width - RESIZE_STEP,
				Home: PANEL_MIN_WIDTH,
				End: getMaxPanelWidth(),
			}
			if (!(event.key in steps)) {
				return
			}
			event.preventDefault()
			this.setWidth(steps[event.key])
			storeWidth(this.width)
		},

		onResizeStart(event) {
			if (event.button !== 0) {
				return
			}
			event.preventDefault()
			this.resizeStart = { x: event.clientX, width: this.width }
			document.body.classList.add('assistant-side-panel-resizing')
			window.addEventListener('pointermove', this.onResizeMove)
			window.addEventListener('pointerup', this.onResizeEnd)
			window.addEventListener('pointercancel', this.onResizeEnd)
		},

		onResizeMove(event) {
			if (this.resizeStart === null) {
				return
			}
			const delta = this.resizeStart.x - event.clientX
			this.setWidth(this.resizeStart.width + (this.isRtl() ? -delta : delta))
		},

		onResizeEnd() {
			if (this.resizeStart !== null) {
				storeWidth(this.width)
			}
			this.stopResize()
		},

		stopResize() {
			this.resizeStart = null
			document.body.classList.remove('assistant-side-panel-resizing')
			window.removeEventListener('pointermove', this.onResizeMove)
			window.removeEventListener('pointerup', this.onResizeEnd)
			window.removeEventListener('pointercancel', this.onResizeEnd)
		},
	},
}
</script>

<style lang="scss" scoped>
.assistant-side-panel {
	position: relative;
	display: flex;
	flex-direction: column;
	width: 100%;
	height: 100%;

	&__chat {
		flex: 1 1 auto;
		min-height: 0;
	}

	&__resize-handle {
		position: absolute;
		inset-block: 0;
		inset-inline-start: 0;
		z-index: 10;
		width: calc(var(--default-grid-baseline) * 2);
		cursor: col-resize;
		touch-action: none;

		&::after {
			content: '';
			position: absolute;
			inset-block: 0;
			inset-inline-start: 0;
			width: 2px;
			background-color: transparent;
			transition: background-color var(--animation-quick);
		}

		&:hover::after,
		&:focus-visible::after {
			background-color: var(--color-primary-element);
		}

		// a grip in the middle of the edge while hovered or focused with the keyboard
		&::before {
			content: '';
			position: absolute;
			top: calc(50% - var(--default-clickable-area) / 2);
			inset-inline-start: 2px;
			width: 4px;
			height: var(--default-clickable-area);
			border-radius: var(--border-radius-element);
			background-color: transparent;
		}

		&:hover::before,
		&:focus-visible::before {
			background-color: var(--color-primary-element);
		}

		&:focus-visible {
			outline: 2px solid var(--color-main-text);
			outline-offset: -2px;
			box-shadow: inset 0 0 0 4px var(--color-main-background);
		}

		@media (prefers-reduced-motion: reduce) {
			&::after {
				transition: none;
			}
		}
	}
}
</style>

<style lang="scss">
.assistant-side-panel__mount {
	display: flex;
	flex: 1 1 auto;
	min-width: 0;
}
</style>
