<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="welcome-screen">
		<div class="welcome-screen__hero">
			<div class="welcome-screen__icon" aria-hidden="true">
				<NcAssistantIcon :size="56" />
			</div>
			<h2 class="welcome-screen__greeting">
				{{ greeting }}
			</h2>
			<p class="welcome-screen__subtitle">
				{{ t('assistant', 'What can I help you with today?') }}
			</p>
		</div>
		<TransitionGroup tag="ul"
			name="welcome-card"
			class="welcome-screen__suggestions"
			:aria-label="t('assistant', 'Suggestions')">
			<li v-for="(suggestion, index) in visibleSuggestions"
				:key="round + '-' + suggestion.message"
				:style="{ '--index': index }">
				<button class="welcome-card"
					:class="'welcome-card--' + suggestion.color"
					type="button"
					@pointermove="onPointerMove"
					@click="$emit('select', suggestion.message)">
					<span class="welcome-card__icon" aria-hidden="true">
						<component :is="suggestion.icon" :size="20" />
					</span>
					<span class="welcome-card__text">
						<span class="welcome-card__category">{{ suggestion.category }}</span>
						<span class="welcome-card__message">{{ suggestion.message }}</span>
					</span>
					<ArrowRightIcon class="welcome-card__arrow" :size="20" aria-hidden="true" />
				</button>
			</li>
		</TransitionGroup>
		<NcButton v-if="suggestions.length > visibleCount"
			class="welcome-screen__more"
			:class="{ 'welcome-screen__more--spinning': spinning }"
			variant="tertiary"
			@click="showOtherSuggestions">
			<template #icon>
				<RefreshIcon :size="20" @animationend="spinning = false" />
			</template>
			{{ t('assistant', 'Show other ideas') }}
		</NcButton>
	</div>
</template>

<script>
import { markRaw } from 'vue'
import ArrowRightIcon from 'vue-material-design-icons/ArrowRight.vue'
import CalendarClockOutlineIcon from 'vue-material-design-icons/CalendarClockOutline.vue'
import CardTextOutlineIcon from 'vue-material-design-icons/CardTextOutline.vue'
import CompassOutlineIcon from 'vue-material-design-icons/CompassOutline.vue'
import EmailOutlineIcon from 'vue-material-design-icons/EmailOutline.vue'
import ImageOutlineIcon from 'vue-material-design-icons/ImageOutline.vue'
import LightbulbOnOutlineIcon from 'vue-material-design-icons/LightbulbOnOutline.vue'
import MapMarkerPathIcon from 'vue-material-design-icons/MapMarkerPath.vue'
import PencilOutlineIcon from 'vue-material-design-icons/PencilOutline.vue'
import PresentationIcon from 'vue-material-design-icons/Presentation.vue'
import RefreshIcon from 'vue-material-design-icons/Refresh.vue'
import SchoolOutlineIcon from 'vue-material-design-icons/SchoolOutline.vue'
import ShareVariantOutlineIcon from 'vue-material-design-icons/ShareVariantOutline.vue'
import TimerOutlineIcon from 'vue-material-design-icons/TimerOutline.vue'
import TranslateIcon from 'vue-material-design-icons/Translate.vue'
import WaveformIcon from 'vue-material-design-icons/Waveform.vue'
import WeatherPartlyCloudyIcon from 'vue-material-design-icons/WeatherPartlyCloudy.vue'
import FormatListChecksIcon from 'vue-material-design-icons/FormatListChecks.vue'

import NcAssistantIcon from '@nextcloud/vue/components/NcAssistantIcon'
import NcButton from '@nextcloud/vue/components/NcButton'

import { getCurrentUser } from '@nextcloud/auth'

const VISIBLE_COUNT = 4

/**
 * Suggestions for the Context Agent, which can act in Nextcloud and other services
 *
 * @return {Array<{category: string, color: string, icon: object, message: string}>}
 */
function getAgencySuggestions() {
	return [
		{
			category: t('assistant', 'Calendar'),
			color: 'blue',
			icon: CalendarClockOutlineIcon,
			message: t('assistant', 'Schedule an event for a Design meeting whenever I\'m free tomorrow'),
		},
		{
			category: t('assistant', 'Files'),
			color: 'teal',
			icon: ShareVariantOutlineIcon,
			message: t('assistant', 'Can you create a share link for me?'),
		},
		{
			category: t('assistant', 'Tasks'),
			color: 'orange',
			icon: CardTextOutlineIcon,
			message: t('assistant', 'Create a deck card in my Project board in the todo stack for creating the presentation'),
		},
		{
			category: t('assistant', 'Discover'),
			color: 'purple',
			icon: CompassOutlineIcon,
			message: t('assistant', 'Which actions can you do for me?'),
		},
		{
			category: t('assistant', 'Weather'),
			color: 'yellow',
			icon: WeatherPartlyCloudyIcon,
			message: t('assistant', 'What\'s the weather today?'),
		},
		{
			category: t('assistant', 'Travel'),
			color: 'green',
			icon: MapMarkerPathIcon,
			message: t('assistant', 'Can you give me a route from Munich to Berlin using public transport?'),
		},
		{
			category: t('assistant', 'Scheduled tasks'),
			color: 'pink',
			icon: TimerOutlineIcon,
			message: t('assistant', 'Create a scheduled task to send me the weather every morning '),
		},
		{
			category: t('assistant', 'Audio'),
			color: 'red',
			icon: WaveformIcon,
			message: t('assistant', 'Transcribe a media file for me'),
		},
		{
			category: t('assistant', 'Presentations'),
			color: 'orange',
			icon: PresentationIcon,
			message: t('assistant', 'Generate a slide deck about the features of Nextcloud'),
		},
		{
			category: t('assistant', 'Images'),
			color: 'purple',
			icon: ImageOutlineIcon,
			message: t('assistant', 'Generate an image of a puppy with a Nextcloud hat'),
		},
	]
}

/**
 * Suggestions for a plain chat model, which can only work with text
 *
 * @return {Array<{category: string, color: string, icon: object, message: string}>}
 */
function getChatSuggestions() {
	return [
		{
			category: t('assistant', 'Write'),
			color: 'blue',
			icon: EmailOutlineIcon,
			message: t('assistant', 'Write a friendly email inviting my team to a project kickoff'),
		},
		{
			category: t('assistant', 'Brainstorm'),
			color: 'yellow',
			icon: LightbulbOnOutlineIcon,
			message: t('assistant', 'Give me ten name ideas for our internal newsletter'),
		},
		{
			category: t('assistant', 'Learn'),
			color: 'green',
			icon: SchoolOutlineIcon,
			message: t('assistant', 'Explain end-to-end encryption in simple terms'),
		},
		{
			category: t('assistant', 'Plan'),
			color: 'teal',
			icon: FormatListChecksIcon,
			message: t('assistant', 'Plan the agenda for a two-day team offsite'),
		},
		{
			category: t('assistant', 'Improve'),
			color: 'pink',
			icon: PencilOutlineIcon,
			message: t('assistant', 'Make this text sound more professional:'),
		},
		{
			category: t('assistant', 'Translate'),
			color: 'purple',
			icon: TranslateIcon,
			message: t('assistant', 'Translate this text into French:'),
		},
	]
}

export default {
	name: 'WelcomeScreen',

	components: {
		ArrowRightIcon,
		NcAssistantIcon,
		NcButton,
		RefreshIcon,
	},

	props: {
		agencyAvailable: {
			type: Boolean,
			default: false,
		},
	},

	emits: ['select'],

	data() {
		const suggestions = (this.agencyAvailable ? getAgencySuggestions() : getChatSuggestions())
			.map(suggestion => ({ ...suggestion, icon: markRaw(suggestion.icon) }))
		return {
			suggestions,
			// start at a random suggestion so that returning users see different ideas
			offset: Math.floor(Math.random() * suggestions.length),
			visibleCount: VISIBLE_COUNT,
			// bumped on each shuffle so that the cards animate in again
			round: 0,
			spinning: false,
		}
	},

	computed: {
		greeting() {
			const user = getCurrentUser()
			const name = user?.displayName || user?.uid
			const hour = new Date().getHours()
			if (!name) {
				return t('assistant', 'Hello!')
			}
			if (hour >= 5 && hour < 12) {
				return t('assistant', 'Good morning, {name}', { name }, undefined, { escape: false })
			}
			if (hour >= 12 && hour < 18) {
				return t('assistant', 'Good afternoon, {name}', { name }, undefined, { escape: false })
			}
			return t('assistant', 'Good evening, {name}', { name }, undefined, { escape: false })
		},

		visibleSuggestions() {
			const count = Math.min(this.visibleCount, this.suggestions.length)
			return Array.from({ length: count }, (_, i) => this.suggestions[(this.offset + i) % this.suggestions.length])
		},
	},

	methods: {
		showOtherSuggestions() {
			this.offset = (this.offset + this.visibleCount) % this.suggestions.length
			this.round++
			this.spinning = true
		},

		/**
		 * Let the highlight of the card follow the pointer
		 *
		 * @param {PointerEvent} event the pointer event
		 */
		onPointerMove(event) {
			const card = event.currentTarget
			const rect = card.getBoundingClientRect()
			card.style.setProperty('--pointer-x', `${event.clientX - rect.left}px`)
			card.style.setProperty('--pointer-y', `${event.clientY - rect.top}px`)
		},
	},
}
</script>

<style lang="scss" scoped>
.welcome-screen {
	position: relative;
	display: flex;
	flex-direction: column;
	align-items: center;
	gap: calc(var(--default-grid-baseline) * 6);
	min-height: 100%;
	padding: calc(var(--default-grid-baseline) * 6) calc(var(--default-grid-baseline) * 4);

	// center vertically with auto margins: unlike justify-content: center,
	// they never push content out of reach above the top of the scroll area
	> :first-child {
		margin-top: auto;
	}

	> :last-child {
		margin-bottom: auto;
	}

	@media (max-height: 820px) {
		gap: calc(var(--default-grid-baseline) * 4);
		padding-top: calc(var(--default-grid-baseline) * 2);

		.welcome-screen__icon {
			width: 72px;
			height: 72px;
		}
	}

	&__hero {
		display: flex;
		flex-direction: column;
		align-items: center;
		text-align: center;
		gap: calc(var(--default-grid-baseline) * 2);
		animation: welcome-fade-up 500ms ease-out both;
	}

	&__icon {
		position: relative;
		display: flex;
		align-items: center;
		justify-content: center;
		width: 96px;
		height: 96px;
		animation: welcome-float 6s ease-in-out infinite;

		// soft glow in the assistant colors behind the sparkles
		&::before {
			content: '';
			position: absolute;
			inset: 8px;
			z-index: 0;
			border-radius: 50%;
			background: conic-gradient(from 0deg, #0082c9, #9b5cff, #e05dd8, #0082c9);
			filter: blur(26px);
			opacity: 0.35;
			animation: welcome-glow 8s linear infinite;
		}

		:deep(.material-design-icon) {
			position: relative;
			z-index: 1;
		}
	}

	&__greeting {
		margin: calc(var(--default-grid-baseline) * 2) 0 0 0;
		font-size: 30px;
		line-height: 1.25;
		font-weight: bold;
		// the gradient is only set in NC >= 32, otherwise the main text color is used
		background: var(--color-main-text);
		background-image: var(--color-element-assistant-icon);
		background-size: 200% auto;
		color: transparent;
		background-clip: text;
		-webkit-background-clip: text;
		animation: welcome-shimmer 6s ease-in-out infinite alternate;
	}

	&__subtitle {
		margin: 0;
		font-size: 18px;
		color: var(--color-text-maxcontrast);
	}

	&__suggestions {
		display: grid;
		grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
		gap: calc(var(--default-grid-baseline) * 3);
		width: 100%;
		max-width: 720px;
		margin: 0;
		padding: 0;
		list-style: none;
	}

	&__more {
		margin-top: calc(var(--default-grid-baseline) * -2);

		&--spinning :deep(.material-design-icon) {
			animation: welcome-spin 500ms ease-in-out;
		}
	}
}

.welcome-card {
	// the accent is mixed with the text color, which darkens it in light
	// themes and lightens it in dark themes, so it keeps enough contrast in both
	--accent-base: #0082c9;
	--accent: color-mix(in srgb, var(--accent-base) 72%, var(--color-main-text));
	--pointer-x: 50%;
	--pointer-y: 50%;
	position: relative;
	isolation: isolate;
	overflow: hidden;
	display: flex;
	align-items: flex-start;
	gap: calc(var(--default-grid-baseline) * 3);
	width: 100%;
	height: 100%;
	min-height: 0;
	margin: 0;
	padding: calc(var(--default-grid-baseline) * 4);
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-container-large, var(--border-radius-large));
	background-color: var(--color-main-background);
	color: var(--color-main-text);
	font-weight: normal;
	text-align: start;
	white-space: normal;
	cursor: pointer;
	transition: transform 200ms ease, border-color 200ms ease, box-shadow 200ms ease;

	// highlight that follows the pointer
	&::before {
		content: '';
		position: absolute;
		inset: 0;
		z-index: -1;
		background: radial-gradient(260px circle at var(--pointer-x) var(--pointer-y), color-mix(in srgb, var(--accent-base) 16%, transparent), transparent 70%);
		opacity: 0;
		transition: opacity 200ms ease;
	}

	&--blue { --accent-base: #2d7ff9; }
	&--teal { --accent-base: #0b9fb4; }
	&--green { --accent-base: #2ba84a; }
	&--yellow { --accent-base: #e0a400; }
	&--orange { --accent-base: #f0761a; }
	&--red { --accent-base: #e5484d; }
	&--pink { --accent-base: #d6409f; }
	&--purple { --accent-base: #8e4ec6; }

	&__icon {
		display: flex;
		flex-shrink: 0;
		align-items: center;
		justify-content: center;
		width: 40px;
		height: 40px;
		border-radius: 12px;
		background-color: color-mix(in srgb, var(--accent-base) 16%, transparent);
		color: var(--accent);
		transition: transform 250ms cubic-bezier(0.34, 1.56, 0.64, 1);
	}

	&__text {
		display: flex;
		flex: 1;
		flex-direction: column;
		gap: 2px;
		min-width: 0;
	}

	&__category {
		font-size: var(--font-size-small, 13px);
		font-weight: bold;
		color: var(--accent);
	}

	&__message {
		line-height: 1.4;
	}

	&__arrow {
		flex-shrink: 0;
		align-self: center;
		color: var(--accent);
		opacity: 0;
		transform: translateX(-6px);
		transition: opacity 200ms ease, transform 200ms ease;
	}
}

// the global button styles of the server use a selector with a higher specificity
// for hover and focus, so the interactive states need one as well
.welcome-screen .welcome-screen__suggestions button.welcome-card {
	&:hover,
	&:focus {
		border-color: var(--color-border);
		background-color: var(--color-main-background);
		outline: none;
	}

	&:hover,
	&:focus-visible {
		transform: translateY(-3px);
		border-color: color-mix(in srgb, var(--accent-base) 55%, var(--color-border));
		box-shadow: 0 8px 24px color-mix(in srgb, var(--accent-base) 18%, transparent);

		&::before {
			opacity: 1;
		}

		.welcome-card__icon {
			transform: scale(1.1) rotate(-6deg);
		}

		.welcome-card__arrow {
			opacity: 1;
			transform: translateX(0);
		}
	}

	&:active {
		transform: translateY(-1px) scale(0.98);
	}

	&:focus-visible {
		outline: 2px solid var(--color-main-text);
		outline-offset: 2px;
	}
}

// cards come in one after the other
.welcome-card-enter-active {
	transition: opacity 400ms ease-out, transform 400ms cubic-bezier(0.34, 1.4, 0.64, 1);
	transition-delay: calc(var(--index) * 70ms);
}

.welcome-card-enter-from {
	opacity: 0;
	transform: translateY(12px) scale(0.97);
}

.welcome-card-leave-active {
	display: none;
}

@keyframes welcome-fade-up {
	from {
		opacity: 0;
		transform: translateY(8px);
	}
}

@keyframes welcome-float {
	50% {
		transform: translateY(-6px);
	}
}

@keyframes welcome-glow {
	to {
		transform: rotate(360deg);
	}
}

@keyframes welcome-shimmer {
	to {
		background-position: 100% center;
	}
}

@keyframes welcome-spin {
	to {
		transform: rotate(360deg);
	}
}

@media (prefers-reduced-motion: reduce) {
	.welcome-screen__hero,
	.welcome-screen__icon,
	.welcome-screen__icon::before,
	.welcome-screen__greeting,
	.welcome-screen__more--spinning :deep(.material-design-icon) {
		animation: none;
	}

	.welcome-card,
	.welcome-card__icon,
	.welcome-card__arrow,
	.welcome-card-enter-active {
		transition: none;
	}

	.welcome-screen .welcome-screen__suggestions button.welcome-card {
		&:hover,
		&:focus-visible,
		&:active,
		&:hover .welcome-card__icon,
		&:focus-visible .welcome-card__icon {
			transform: none;
		}
	}
}
</style>
