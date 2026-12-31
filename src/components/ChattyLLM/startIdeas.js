/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import EditNoteSvg from '@material-symbols/svg-700/outlined/edit_note.svg?raw'
import CalendarSvg from '@material-symbols/svg-700/outlined/calendar_month.svg?raw'
import ChecklistSvg from '@material-symbols/svg-700/outlined/checklist.svg?raw'
import DescriptionSvg from '@material-symbols/svg-700/outlined/description.svg?raw'
import ImageSvg from '@material-symbols/svg-700/outlined/image.svg?raw'
import LightbulbSvg from '@material-symbols/svg-700/outlined/lightbulb.svg?raw'
import LinkSvg from '@material-symbols/svg-700/outlined/link.svg?raw'
import MailSvg from '@material-symbols/svg-700/outlined/mail.svg?raw'
import NotificationsSvg from '@material-symbols/svg-700/outlined/notifications.svg?raw'
import RocketLaunchSvg from '@material-symbols/svg-700/outlined/rocket_launch.svg?raw'
import SchoolSvg from '@material-symbols/svg-700/outlined/school.svg?raw'
import TranslateSvg from '@material-symbols/svg-700/outlined/translate.svg?raw'

/**
 * The ideas on the start screen, in the order they are shown.
 * "label" is the text on the button, "message" is put into the input field.
 *
 * @param {boolean} agencyAvailable whether the Context Agent can act in Nextcloud and other services,
 * a plain chat model can only work with text
 * @return {Array<{icon: string, label: string, message: string}>}
 */
export function getStartIdeas(agencyAvailable) {
	if (agencyAvailable) {
		return [
			{
				icon: RocketLaunchSvg,
				label: t('assistant', 'Set up my personal Assistant'),
				message: t('assistant', 'Set up my personal Assistant. Ask me what I need help with, then suggest scheduled tasks that fit.'),
			},
			{
				icon: NotificationsSvg,
				label: t('assistant', 'What did I miss today?'),
				message: t('assistant', 'What did I miss today? Check my calendar, emails and Talk conversations.'),
			},
			{
				icon: CalendarSvg,
				label: t('assistant', 'Plan my week'),
				message: t('assistant', 'Help me plan my week. Look at my calendar and my open tasks.'),
			},
			{
				icon: DescriptionSvg,
				label: t('assistant', 'Summarize a document'),
				message: t('assistant', 'Summarize a document for me. Ask me which one.'),
			},
			{
				icon: LightbulbSvg,
				label: t('assistant', 'What can you do for me?'),
				message: t('assistant', 'What can you do for me?'),
			},
			{
				icon: LinkSvg,
				label: t('assistant', 'Create a share link'),
				message: t('assistant', 'Create a share link for a file. Ask me which one.'),
			},
			{
				icon: TranslateSvg,
				label: t('assistant', 'Translate a text'),
				message: t('assistant', 'Translate this text into French:'),
			},
			{
				icon: ImageSvg,
				label: t('assistant', 'Generate an image'),
				message: t('assistant', 'Generate an image of a puppy with a Nextcloud hat'),
			},
		]
	}
	return [
		{
			icon: MailSvg,
			label: t('assistant', 'Write an email'),
			message: t('assistant', 'Write a friendly email inviting my team to a project kickoff'),
		},
		{
			icon: LightbulbSvg,
			label: t('assistant', 'Collect ideas'),
			message: t('assistant', 'Give me ten name ideas for our internal newsletter'),
		},
		{
			icon: EditNoteSvg,
			label: t('assistant', 'Improve a text'),
			message: t('assistant', 'Make this text sound more professional:'),
		},
		{
			icon: TranslateSvg,
			label: t('assistant', 'Translate a text'),
			message: t('assistant', 'Translate this text into French:'),
		},
		{
			icon: ChecklistSvg,
			label: t('assistant', 'Plan an agenda'),
			message: t('assistant', 'Plan the agenda for a two-day team offsite'),
		},
		{
			icon: SchoolSvg,
			label: t('assistant', 'Explain a topic'),
			message: t('assistant', 'Explain end-to-end encryption in simple terms'),
		},
	]
}
