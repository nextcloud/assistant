<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="welcome-screen">
		<div class="welcome-screen__header">
			<NcAssistantIcon class="welcome-screen__icon" :size="64" />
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
			<li v-for="suggestion in visibleSuggestions"
				:key="suggestion.message">
				<button class="welcome-card"
					type="button"
					@click="$emit('select', suggestion.message)">
					<span class="welcome-card__icon">
						<NcIconSvgWrapper :svg="suggestion.icon" />
					</span>
					<span class="welcome-card__text">
						<span class="welcome-card__category">{{ suggestion.category }}</span>
						<span class="welcome-card__message">{{ suggestion.message }}</span>
					</span>
				</button>
			</li>
		</TransitionGroup>
		<NcButton v-if="suggestions.length > visibleCount"
			variant="tertiary"
			@click="showOtherSuggestions">
			<template #icon>
				<NcIconSvgWrapper :svg="refreshSvg" />
			</template>
			{{ t('assistant', 'Show other ideas') }}
		</NcButton>
	</div>
</template>

<script>
import CalendarClockSvg from '@material-symbols/svg-700/outlined/calendar_clock.svg?raw'
import ChecklistSvg from '@material-symbols/svg-700/outlined/checklist.svg?raw'
import DescriptionSvg from '@material-symbols/svg-700/outlined/description.svg?raw'
import EditNoteSvg from '@material-symbols/svg-700/outlined/edit_note.svg?raw'
import ExploreSvg from '@material-symbols/svg-700/outlined/explore.svg?raw'
import ImageSvg from '@material-symbols/svg-700/outlined/image.svg?raw'
import LightbulbSvg from '@material-symbols/svg-700/outlined/lightbulb.svg?raw'
import MailSvg from '@material-symbols/svg-700/outlined/mail.svg?raw'
import PartlyCloudyDaySvg from '@material-symbols/svg-700/outlined/partly_cloudy_day.svg?raw'
import RefreshSvg from '@material-symbols/svg-700/outlined/refresh.svg?raw'
import RouteSvg from '@material-symbols/svg-700/outlined/route.svg?raw'
import ScheduleSvg from '@material-symbols/svg-700/outlined/schedule.svg?raw'
import SchoolSvg from '@material-symbols/svg-700/outlined/school.svg?raw'
import ShareSvg from '@material-symbols/svg-700/outlined/share.svg?raw'
import SlideshowSvg from '@material-symbols/svg-700/outlined/slideshow.svg?raw'
import SpeechToTextSvg from '@material-symbols/svg-700/outlined/speech_to_text.svg?raw'
import SummarizeSvg from '@material-symbols/svg-700/outlined/summarize.svg?raw'
import TranslateSvg from '@material-symbols/svg-700/outlined/translate.svg?raw'
import ViewKanbanSvg from '@material-symbols/svg-700/outlined/view_kanban.svg?raw'

import NcAssistantIcon from '@nextcloud/vue/components/NcAssistantIcon'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'

import { getCurrentUser } from '@nextcloud/auth'

const VISIBLE_COUNT = 4

/**
 * Suggestions for a new conversation about attached files
 *
 * @return {Array<{category: string, icon: string, message: string}>}
 */
function getFileSuggestions() {
	return [
		{
			category: t('assistant', 'Attached file'),
			icon: DescriptionSvg,
			message: t('assistant', 'What is this document about?'),
		},
		{
			category: t('assistant', 'Attached file'),
			icon: SummarizeSvg,
			message: t('assistant', 'Summarize the key points'),
		},
		{
			category: t('assistant', 'Attached file'),
			icon: ChecklistSvg,
			message: t('assistant', 'List the action items'),
		},
	]
}

/**
 * Suggestions for the Context Agent, which can act in Nextcloud and other services
 *
 * @return {Array<{category: string, icon: string, message: string}>}
 */
function getAgencySuggestions() {
	return [
		{
			category: t('assistant', 'Calendar'),
			icon: CalendarClockSvg,
			message: t('assistant', 'Schedule an event for a Design meeting whenever I\'m free tomorrow'),
		},
		{
			category: t('assistant', 'Files'),
			icon: ShareSvg,
			message: t('assistant', 'Can you create a share link for me?'),
		},
		{
			category: t('assistant', 'Tasks'),
			icon: ViewKanbanSvg,
			message: t('assistant', 'Create a deck card in my Project board in the todo stack for creating the presentation'),
		},
		{
			category: t('assistant', 'Discover'),
			icon: ExploreSvg,
			message: t('assistant', 'Which actions can you do for me?'),
		},
		{
			category: t('assistant', 'Weather'),
			icon: PartlyCloudyDaySvg,
			message: t('assistant', 'What\'s the weather today?'),
		},
		{
			category: t('assistant', 'Travel'),
			icon: RouteSvg,
			message: t('assistant', 'Can you give me a route from Munich to Berlin using public transport?'),
		},
		{
			category: t('assistant', 'Scheduled tasks'),
			icon: ScheduleSvg,
			message: t('assistant', 'Create a scheduled task to send me the weather every morning'),
		},
		{
			category: t('assistant', 'Audio'),
			icon: SpeechToTextSvg,
			message: t('assistant', 'Transcribe a media file for me'),
		},
		{
			category: t('assistant', 'Presentations'),
			icon: SlideshowSvg,
			message: t('assistant', 'Generate a slide deck about the features of Nextcloud'),
		},
		{
			category: t('assistant', 'Images'),
			icon: ImageSvg,
			message: t('assistant', 'Generate an image of a puppy with a Nextcloud hat'),
		},
	]
}

/**
 * Suggestions for a plain chat model, which can only work with text
 *
 * @return {Array<{category: string, icon: string, message: string}>}
 */
function getChatSuggestions() {
	return [
		{
			category: t('assistant', 'Write'),
			icon: MailSvg,
			message: t('assistant', 'Write a friendly email inviting my team to a project kickoff'),
		},
		{
			category: t('assistant', 'Brainstorm'),
			icon: LightbulbSvg,
			message: t('assistant', 'Give me ten name ideas for our internal newsletter'),
		},
		{
			category: t('assistant', 'Learn'),
			icon: SchoolSvg,
			message: t('assistant', 'Explain end-to-end encryption in simple terms'),
		},
		{
			category: t('assistant', 'Plan'),
			icon: ChecklistSvg,
			message: t('assistant', 'Plan the agenda for a two-day team offsite'),
		},
		{
			category: t('assistant', 'Improve'),
			icon: EditNoteSvg,
			message: t('assistant', 'Make this text sound more professional:'),
		},
		{
			category: t('assistant', 'Translate'),
			icon: TranslateSvg,
			message: t('assistant', 'Translate this text into French:'),
		},
	]
}

export default {
	name: 'WelcomeScreen',

	components: {
		NcAssistantIcon,
		NcButton,
		NcIconSvgWrapper,
	},

	props: {
		agencyAvailable: {
			type: Boolean,
			default: false,
		},

		fileAttached: {
			type: Boolean,
			default: false,
		},
	},

	emits: ['select'],

	data() {
		if (this.fileAttached) {
			return {
				suggestions: getFileSuggestions(),
				offset: 0,
				visibleCount: VISIBLE_COUNT,
				refreshSvg: RefreshSvg,
			}
		}
		const suggestions = this.agencyAvailable ? getAgencySuggestions() : getChatSuggestions()
		return {
			suggestions,
			// start at a random suggestion so that returning users see different ideas
			offset: Math.floor(Math.random() * suggestions.length),
			visibleCount: VISIBLE_COUNT,
			refreshSvg: RefreshSvg,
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
// Layout and sizes follow NcEmptyContent, which this screen replaces,
// so it looks like the other empty states of Nextcloud
.welcome-screen {
	display: flex;
	flex-direction: column;
	align-items: center;
	gap: calc(var(--default-grid-baseline) * 6);
	min-height: 100%;
	padding: calc(var(--default-grid-baseline) * 4);

	// center vertically with auto margins: unlike justify-content: center,
	// they never push content out of reach above the top of the scroll area
	> :first-child {
		margin-top: auto;
	}

	> :last-child {
		margin-bottom: auto;
	}

	&__header {
		display: flex;
		flex-direction: column;
		align-items: center;
		text-align: center;
	}

	&__icon {
		margin-bottom: calc(var(--default-grid-baseline) * 4);
	}

	&__greeting {
		margin: 0 0 calc(var(--default-grid-baseline) * 2) 0;
		font-size: 20px;
		line-height: 30px;
		font-weight: var(--font-weight-heading, bold);
		color: var(--color-main-text);
	}

	&__subtitle {
		margin: 0;
		color: var(--color-text-maxcontrast);
	}

	&__suggestions {
		display: grid;
		grid-template-columns: repeat(auto-fit, minmax(calc(var(--default-grid-baseline) * 60), 1fr));
		gap: calc(var(--default-grid-baseline) * 2);
		width: 100%;
		max-width: calc(var(--default-grid-baseline) * 180);
		margin: 0;
		padding: 0;
		list-style: none;
	}
}

.welcome-card {
	display: flex;
	align-items: flex-start;
	gap: calc(var(--default-grid-baseline) * 3);
	width: 100%;
	height: 100%;
	min-height: var(--default-clickable-area);
	margin: 0;
	padding: calc(var(--default-grid-baseline) * 3);
	border: 1px solid var(--color-border);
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
		display: flex;
		flex-shrink: 0;
		align-items: center;
		justify-content: center;
		width: var(--default-clickable-area);
		height: var(--default-clickable-area);
		border-radius: var(--border-radius-element);
		background-color: var(--color-primary-element-light);
		color: var(--color-primary-element-light-text);
	}

	&__text {
		display: flex;
		flex-direction: column;
		min-width: 0;
	}

	&__category {
		font-size: var(--font-size-small);
		color: var(--color-text-maxcontrast);
	}
}

// the global button styles of the server use a selector with a higher specificity
// for hover and focus, so the states of the card need one as well
.welcome-screen .welcome-screen__suggestions button.welcome-card {
	&:hover,
	&:focus {
		border-color: var(--color-border);
		background-color: var(--color-main-background);
		outline: none;
	}

	&:hover {
		background-color: var(--color-background-hover);
	}

	// same focus ring as NcButton
	&:focus-visible {
		outline: 2px solid var(--color-main-text);
		box-shadow: 0 0 0 4px var(--color-main-background);
	}
}

.welcome-card-enter-active {
	transition: opacity var(--animation-slow) ease-in-out;
}

.welcome-card-enter-from {
	opacity: 0;
}

.welcome-card-leave-active {
	display: none;
}

@media (prefers-reduced-motion: reduce) {
	.welcome-card,
	.welcome-card-enter-active {
		transition: none;
	}
}
</style>
