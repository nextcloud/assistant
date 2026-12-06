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
		<TransitionGroup v-if="ready"
			tag="ul"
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
		<NcButton v-if="ready && suggestions.length > genericCount"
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
import ArticleSvg from '@material-symbols/svg-700/outlined/article.svg?raw'
import CalendarClockSvg from '@material-symbols/svg-700/outlined/calendar_clock.svg?raw'
import ChecklistSvg from '@material-symbols/svg-700/outlined/checklist.svg?raw'
import DescriptionSvg from '@material-symbols/svg-700/outlined/description.svg?raw'
import EditNoteSvg from '@material-symbols/svg-700/outlined/edit_note.svg?raw'
import EventUpcomingSvg from '@material-symbols/svg-700/outlined/event_upcoming.svg?raw'
import ExploreSvg from '@material-symbols/svg-700/outlined/explore.svg?raw'
import ForumSvg from '@material-symbols/svg-700/outlined/forum.svg?raw'
import ImageSvg from '@material-symbols/svg-700/outlined/image.svg?raw'
import LightbulbSvg from '@material-symbols/svg-700/outlined/lightbulb.svg?raw'
import MailSvg from '@material-symbols/svg-700/outlined/mail.svg?raw'
import ManageSearchSvg from '@material-symbols/svg-700/outlined/manage_search.svg?raw'
import PartlyCloudyDaySvg from '@material-symbols/svg-700/outlined/partly_cloudy_day.svg?raw'
import RefreshSvg from '@material-symbols/svg-700/outlined/refresh.svg?raw'
import RouteSvg from '@material-symbols/svg-700/outlined/route.svg?raw'
import ScheduleSvg from '@material-symbols/svg-700/outlined/schedule.svg?raw'
import SchoolSvg from '@material-symbols/svg-700/outlined/school.svg?raw'
import ShareSvg from '@material-symbols/svg-700/outlined/share.svg?raw'
import SlideshowSvg from '@material-symbols/svg-700/outlined/slideshow.svg?raw'
import SpeechToTextSvg from '@material-symbols/svg-700/outlined/speech_to_text.svg?raw'
import TableSvg from '@material-symbols/svg-700/outlined/table.svg?raw'
import TranslateSvg from '@material-symbols/svg-700/outlined/translate.svg?raw'
import ViewKanbanSvg from '@material-symbols/svg-700/outlined/view_kanban.svg?raw'

import NcAssistantIcon from '@nextcloud/vue/components/NcAssistantIcon'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'

import { getCurrentUser } from '@nextcloud/auth'
import { loadState } from '@nextcloud/initial-state'

import { getPersonalContext } from './personalSuggestions.js'

const VISIBLE_COUNT = 4
// at most this many cards are about the user's own data, the rest are general ideas
const MAX_PERSONAL_COUNT = 2
// how long to wait for the personal suggestions before showing the general ones
const PERSONAL_TIMEOUT = 1000

const SLIDE_DECK_TASK_TYPES = ['richdocuments:slide_deck_generation', 'slideprepper:slide_deck_generation']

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
			app: 'calendar',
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
			app: 'deck',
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
			message: t('assistant', 'Create a scheduled task to send me the weather every morning '),
		},
		{
			category: t('assistant', 'Audio'),
			icon: SpeechToTextSvg,
			message: t('assistant', 'Transcribe a media file for me'),
			taskTypes: ['core:audio2text'],
		},
		{
			category: t('assistant', 'Presentations'),
			icon: SlideshowSvg,
			message: t('assistant', 'Generate a slide deck about the features of Nextcloud'),
			taskTypes: SLIDE_DECK_TASK_TYPES,
		},
		{
			category: t('assistant', 'Images'),
			icon: ImageSvg,
			message: t('assistant', 'Generate an image of a puppy with a Nextcloud hat'),
			taskTypes: ['core:text2image'],
		},
		{
			category: t('assistant', 'Talk'),
			icon: ForumSvg,
			message: t('assistant', 'What did I miss in my Talk conversations today?'),
			app: 'spreed',
		},
		{
			category: t('assistant', 'Mail'),
			icon: MailSvg,
			message: t('assistant', 'Summarize the latest emails in my inbox'),
			app: 'mail',
		},
		{
			category: t('assistant', 'Tables'),
			icon: TableSvg,
			message: t('assistant', 'Create a table to keep track of my reading list'),
			app: 'tables',
		},
		{
			category: t('assistant', 'Search'),
			icon: ManageSearchSvg,
			message: t('assistant', 'What do my documents say about our travel policy?'),
			taskTypes: ['context_chat:context_chat'],
		},
		{
			category: t('assistant', 'Documents'),
			icon: ArticleSvg,
			message: t('assistant', 'Create a text document with a checklist for onboarding new colleagues'),
			taskTypes: ['richdocuments:text_to_text_document'],
		},
	]
}

/**
 * Suggestions about the user's own data, see personalSuggestions.js
 *
 * @param {object} context What getPersonalContext found
 * @param {object|null} context.recentDocument The most recently changed document
 * @param {object|null} context.upcomingEvent The next calendar event
 * @return {Array<{category: string, icon: string, message: string}>}
 */
function getPersonalSuggestions({ recentDocument, upcomingEvent }) {
	const suggestions = []
	if (upcomingEvent) {
		suggestions.push({
			category: upcomingEvent.when
				? t('assistant', 'Calendar · {when}', { when: upcomingEvent.when }, undefined, { escape: false })
				: t('assistant', 'Calendar'),
			icon: EventUpcomingSvg,
			message: t('assistant', 'Help me prepare for "{title}"', { title: upcomingEvent.title }, undefined, { escape: false }),
		})
	}
	if (recentDocument) {
		suggestions.push({
			category: t('assistant', 'Recently changed'),
			icon: DescriptionSvg,
			message: t('assistant', 'Summarize the file "{path}"', { path: recentDocument.path }, undefined, { escape: false }),
		})
	}
	return suggestions.slice(0, MAX_PERSONAL_COUNT)
}

/**
 * Whether the user can do what a suggestion asks for: the app it needs is
 * enabled and one of the task types it needs is available
 *
 * @param {object} suggestion The suggestion
 * @param {object|null} context The apps and task types of the user, from the initial state
 * @return {boolean}
 */
function isPossible(suggestion, context) {
	if (context === null) {
		return true
	}
	if (suggestion.app && !context.apps.includes(suggestion.app)) {
		return false
	}
	if (suggestion.taskTypes && !suggestion.taskTypes.some(taskType => context.taskTypes.includes(taskType))) {
		return false
	}
	return true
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
	},

	emits: ['select'],

	data() {
		const context = loadState('assistant', 'chat_suggestion_context', null)
		const suggestions = this.agencyAvailable
			? getAgencySuggestions().filter(suggestion => isPossible(suggestion, context))
			: getChatSuggestions()
		return {
			context,
			suggestions,
			personalSuggestions: [],
			ready: false,
			// start at a random suggestion so that returning users see different ideas
			offset: Math.floor(Math.random() * suggestions.length),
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

		genericCount() {
			return VISIBLE_COUNT - this.personalSuggestions.length
		},

		visibleSuggestions() {
			const count = Math.min(this.genericCount, this.suggestions.length)
			const generic = Array.from({ length: count }, (_, i) => this.suggestions[(this.offset + i) % this.suggestions.length])
			return [...this.personalSuggestions, ...generic]
		},
	},

	mounted() {
		this.loadPersonalSuggestions()
	},

	beforeUnmount() {
		clearTimeout(this.readyTimeout)
	},

	methods: {
		showOtherSuggestions() {
			this.offset = (this.offset + this.genericCount) % this.suggestions.length
		},

		async loadPersonalSuggestions() {
			const hasCalendar = this.context?.apps.includes('calendar') ?? false
			// only the agent can read files, a plain chat model only sees the prompt
			if (!this.agencyAvailable && !hasCalendar) {
				this.ready = true
				return
			}
			// don't let slow requests hold back the general suggestions
			this.readyTimeout = setTimeout(() => {
				this.ready = true
			}, PERSONAL_TIMEOUT)
			const personalContext = await getPersonalContext({
				recentDocument: this.agencyAvailable,
				upcomingEvent: hasCalendar,
			})
			this.personalSuggestions = getPersonalSuggestions(personalContext)
			clearTimeout(this.readyTimeout)
			this.ready = true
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
