/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Hand-written examples for the built-in task types, so users can see what a tool does
 * before trying it. The keys of `inputs` are input shape keys of the task type.
 *
 * @param {string} taskTypeId The task type ID
 * @return {{inputs: Object<string, string>, output: string}|null}
 */
export function getToolExample(taskTypeId) {
	switch (taskTypeId) {
		case 'core:text2text':
			return {
				inputs: { input: t('assistant', 'Write a short thank-you note to a colleague who helped me move offices') },
				output: t('assistant', 'Hi Sam, thanks a lot for helping me with the move last week. It made everything so much easier, so the next coffee is on me!'),
			}
		case 'core:text2text:summary':
			return {
				inputs: { input: t('assistant', 'The team met on Tuesday to plan the spring release. Design will deliver the new icons by March 3, testing starts one week later, and the release is planned for March 24 if no blockers come up.') },
				output: t('assistant', 'The spring release is planned for March 24, with the icons due on March 3 and testing starting a week later.'),
			}
		case 'core:text2text:proofread':
			return {
				// TRANSLATORS A sentence with two typical spelling mistakes in your language, to show what proofreading finds
				inputs: { input: t('assistant', 'Their going to send the report tomorow.') },
				// TRANSLATORS The corrections for the two spelling mistakes in the sentence before
				output: t('assistant', 'Replace "Their" with "They\'re" and "tomorow" with "tomorrow".'),
			}
		case 'core:contextwrite':
			return {
				inputs: {
					style_input: t('assistant', 'Friendly and short, like a note to the neighbours'),
					source_input: t('assistant', 'Party on Saturday from 8 pm, the music might be a bit loud'),
				},
				output: t('assistant', 'Hi neighbours! We are having a small party on Saturday from 8 pm. Sorry in advance if the music gets a bit loud!'),
			}
		case 'core:text2text:translate':
			return {
				inputs: { input: t('assistant', 'Could we move the meeting to Thursday?') },
				// TRANSLATORS The sentence "Could we move the meeting to Thursday?" in a different language than the one you translate into, for example German or English
				output: t('assistant', 'Können wir das Meeting auf Donnerstag verschieben?'),
			}
		case 'core:text2image':
			return {
				inputs: { input: t('assistant', 'A lighthouse at sunrise, soft watercolor') },
				output: t('assistant', 'A watercolor painting of a lighthouse in soft morning light'),
			}
		default:
			return null
	}
}
