<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="welcome-screen">
		<div class="welcome-screen__hero">
			<NcAssistantIcon class="welcome-screen__icon" :size="56" />
			<h2 class="welcome-screen__greeting">
				{{ greeting }}
			</h2>
			<p class="welcome-screen__subtitle">
				{{ t('assistant', 'What can I help you with today?') }}
			</p>
		</div>
		<ul class="welcome-screen__suggestions" :aria-label="t('assistant', 'Suggestions')">
			<li v-for="suggestion in visibleSuggestions" :key="suggestion.message">
				<button class="welcome-card"
					type="button"
					@click="$emit('select', suggestion.message)">
					<span class="welcome-card__icon" aria-hidden="true">
						<component :is="suggestion.icon" :size="20" />
					</span>
					<span class="welcome-card__text">
						<span class="welcome-card__category">{{ suggestion.category }}</span>
						<span class="welcome-card__message">{{ suggestion.message }}</span>
					</span>
				</button>
			</li>
		</ul>
		<NcButton v-if="suggestions.length > visibleCount"
			class="welcome-screen__more"
			variant="tertiary"
			@click="showOtherSuggestions">
			<template #icon>
				<RefreshIcon :size="20" />
			</template>
			{{ t('assistant', 'Show other ideas') }}
		</NcButton>
	</div>
</template>

<script>
import { markRaw } from 'vue'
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
 * @return {Array<{category: string, icon: object, message: string}>}
 */
function getAgencySuggestions() {
	return [
		{
			category: t('assistant', 'Calendar'),
			icon: CalendarClockOutlineIcon,
			message: t('assistant', 'Schedule an event for a Design meeting whenever I\'m free tomorrow'),
		},
		{
			category: t('assistant', 'Files'),
			icon: ShareVariantOutlineIcon,
			message: t('assistant', 'Can you create a share link for me?'),
		},
		{
			category: t('assistant', 'Tasks'),
			icon: CardTextOutlineIcon,
			message: t('assistant', 'Create a deck card in my Project board in the todo stack for creating the presentation'),
		},
		{
			category: t('assistant', 'Discover'),
			icon: CompassOutlineIcon,
			message: t('assistant', 'Which actions can you do for me?'),
		},
		{
			category: t('assistant', 'Weather'),
			icon: WeatherPartlyCloudyIcon,
			message: t('assistant', 'What\'s the weather today?'),
		},
		{
			category: t('assistant', 'Travel'),
			icon: MapMarkerPathIcon,
			message: t('assistant', 'Can you give me a route from Munich to Berlin using public transport?'),
		},
		{
			category: t('assistant', 'Scheduled tasks'),
			icon: TimerOutlineIcon,
			message: t('assistant', 'Create a scheduled task to send me the weather every morning '),
		},
		{
			category: t('assistant', 'Audio'),
			icon: WaveformIcon,
			message: t('assistant', 'Transcribe a media file for me'),
		},
		{
			category: t('assistant', 'Presentations'),
			icon: PresentationIcon,
			message: t('assistant', 'Generate a slide deck about the features of Nextcloud'),
		},
		{
			category: t('assistant', 'Images'),
			icon: ImageOutlineIcon,
			message: t('assistant', 'Generate an image of a puppy with a Nextcloud hat'),
		},
	]
}

/**
 * Suggestions for a plain chat model, which can only work with text
 *
 * @return {Array<{category: string, icon: object, message: string}>}
 */
function getChatSuggestions() {
	return [
		{
			category: t('assistant', 'Write'),
			icon: EmailOutlineIcon,
			message: t('assistant', 'Write a friendly email inviting my team to a project kickoff'),
		},
		{
			category: t('assistant', 'Brainstorm'),
			icon: LightbulbOnOutlineIcon,
			message: t('assistant', 'Give me ten name ideas for our internal newsletter'),
		},
		{
			category: t('assistant', 'Learn'),
			icon: SchoolOutlineIcon,
			message: t('assistant', 'Explain end-to-end encryption in simple terms'),
		},
		{
			category: t('assistant', 'Plan'),
			icon: FormatListChecksIcon,
			message: t('assistant', 'Plan the agenda for a two-day team offsite'),
		},
		{
			category: t('assistant', 'Improve'),
			icon: PencilOutlineIcon,
			message: t('assistant', 'Make this text sound more professional:'),
		},
		{
			category: t('assistant', 'Translate'),
			icon: TranslateIcon,
			message: t('assistant', 'Translate this text into French:'),
		},
	]
}

export default {
	name: 'WelcomeScreen',

	components: {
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
		},
	},
}
</script>

<style lang="scss" scoped>
.welcome-screen {
	display: flex;
	flex-direction: column;
	align-items: center;
	justify-content: center;
	gap: calc(var(--default-grid-baseline) * 6);
	min-height: 100%;
	padding: calc(var(--default-grid-baseline) * 6) calc(var(--default-grid-baseline) * 4);

	&__hero {
		display: flex;
		flex-direction: column;
		align-items: center;
		text-align: center;
		gap: calc(var(--default-grid-baseline) * 2);
	}

	&__greeting {
		margin: calc(var(--default-grid-baseline) * 2) 0 0 0;
		font-size: 28px;
		line-height: 1.25;
		font-weight: bold;
		// the gradient is only set in NC >= 32, otherwise the main text color is used
		background: var(--color-main-text);
		background-image: var(--color-element-assistant-icon);
		color: transparent;
		background-clip: text;
		-webkit-background-clip: text;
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
	}
}

.welcome-card {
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
	transition: background-color var(--animation-quick), border-color var(--animation-quick), box-shadow var(--animation-quick);

	&:hover {
		background-color: var(--color-background-hover);
		border-color: var(--color-border-dark);
		box-shadow: 0 2px 8px var(--color-box-shadow);
	}

	&:focus-visible {
		outline: 2px solid var(--color-main-text);
		outline-offset: 2px;
		box-shadow: 0 0 0 4px var(--color-main-background);
	}

	&__icon {
		display: flex;
		flex-shrink: 0;
		align-items: center;
		justify-content: center;
		width: 36px;
		height: 36px;
		border-radius: 50%;
		background-color: var(--color-primary-element-light);
		color: var(--color-primary-element-light-text);
	}

	&__text {
		display: flex;
		flex-direction: column;
		gap: 2px;
		min-width: 0;
	}

	&__category {
		font-size: var(--font-size-small, 13px);
		font-weight: bold;
		color: var(--color-text-maxcontrast);
	}

	&__message {
		line-height: 1.4;
	}
}
</style>
