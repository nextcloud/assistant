/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Icons and step labels for the tools the Context Agent reports in the "sources" of a chat message.
// The agent only reports the tool IDs (no arguments or results), so a step says what kind of
// action it is ("Read a file"), not on which item.
// The agent reports a tool as soon as the model asks for it: also when the user still has to confirm
// or declines the action, and when the tool fails. So the labels must not say that the action was done.

import AccountCircleSvg from '@material-symbols/svg-700/outlined/account_circle.svg?raw'
import AssignmentSvg from '@material-symbols/svg-700/outlined/assignment.svg?raw'
import BallotSvg from '@material-symbols/svg-700/outlined/ballot.svg?raw'
import BookmarkSvg from '@material-symbols/svg-700/outlined/bookmark.svg?raw'
import BuildSvg from '@material-symbols/svg-700/outlined/build.svg?raw'
import CalendarMonthSvg from '@material-symbols/svg-700/outlined/calendar_month.svg?raw'
import ContactsSvg from '@material-symbols/svg-700/outlined/contacts.svg?raw'
import ContentCopySvg from '@material-symbols/svg-700/outlined/content_copy.svg?raw'
import CreateNewFolderSvg from '@material-symbols/svg-700/outlined/create_new_folder.svg?raw'
import DeleteSvg from '@material-symbols/svg-700/outlined/delete.svg?raw'
import DescriptionSvg from '@material-symbols/svg-700/outlined/description.svg?raw'
import DirectionsSvg from '@material-symbols/svg-700/outlined/directions.svg?raw'
import DriveFileMoveSvg from '@material-symbols/svg-700/outlined/drive_file_move.svg?raw'
import EventSvg from '@material-symbols/svg-700/outlined/event.svg?raw'
import EventAvailableSvg from '@material-symbols/svg-700/outlined/event_available.svg?raw'
import EventRepeatSvg from '@material-symbols/svg-700/outlined/event_repeat.svg?raw'
import FolderOpenSvg from '@material-symbols/svg-700/outlined/folder_open.svg?raw'
import ForumSvg from '@material-symbols/svg-700/outlined/forum.svg?raw'
import GroupsSvg from '@material-symbols/svg-700/outlined/groups.svg?raw'
import HubSvg from '@material-symbols/svg-700/outlined/hub.svg?raw'
import ImageSvg from '@material-symbols/svg-700/outlined/image.svg?raw'
import LanguageSvg from '@material-symbols/svg-700/outlined/language.svg?raw'
import LightbulbSvg from '@material-symbols/svg-700/outlined/lightbulb.svg?raw'
import LinkSvg from '@material-symbols/svg-700/outlined/link.svg?raw'
import ListAltSvg from '@material-symbols/svg-700/outlined/list_alt.svg?raw'
import LocationOnSvg from '@material-symbols/svg-700/outlined/location_on.svg?raw'
import MailSvg from '@material-symbols/svg-700/outlined/mail.svg?raw'
import ManageSearchSvg from '@material-symbols/svg-700/outlined/manage_search.svg?raw'
import MapSvg from '@material-symbols/svg-700/outlined/map.svg?raw'
import MemorySvg from '@material-symbols/svg-700/outlined/memory.svg?raw'
import MenuBookSvg from '@material-symbols/svg-700/outlined/menu_book.svg?raw'
import NoteAddSvg from '@material-symbols/svg-700/outlined/note_add.svg?raw'
import PartlyCloudyDaySvg from '@material-symbols/svg-700/outlined/partly_cloudy_day.svg?raw'
import PersonSearchSvg from '@material-symbols/svg-700/outlined/person_search.svg?raw'
import RestaurantSvg from '@material-symbols/svg-700/outlined/restaurant.svg?raw'
import ScheduleSvg from '@material-symbols/svg-700/outlined/schedule.svg?raw'
import SearchSvg from '@material-symbols/svg-700/outlined/search.svg?raw'
import SendSvg from '@material-symbols/svg-700/outlined/send.svg?raw'
import ShareSvg from '@material-symbols/svg-700/outlined/share.svg?raw'
import SmartDisplaySvg from '@material-symbols/svg-700/outlined/smart_display.svg?raw'
import SpeechToTextSvg from '@material-symbols/svg-700/outlined/speech_to_text.svg?raw'
import TableSvg from '@material-symbols/svg-700/outlined/table.svg?raw'
import TaskAltSvg from '@material-symbols/svg-700/outlined/task_alt.svg?raw'
import TrainSvg from '@material-symbols/svg-700/outlined/train.svg?raw'
import TransformSvg from '@material-symbols/svg-700/outlined/transform.svg?raw'
import TravelExploreSvg from '@material-symbols/svg-700/outlined/travel_explore.svg?raw'
import UploadFileSvg from '@material-symbols/svg-700/outlined/upload_file.svg?raw'
import ViewKanbanSvg from '@material-symbols/svg-700/outlined/view_kanban.svg?raw'

/**
 * Icons of tool groups, by the tool IDs of the group
 */
const GROUP_ICONS = [
	[FolderOpenSvg, ['find_text_in_file', 'get_file_tree', 'get_folder_tree', 'get_file_id_by_path', 'get_file_path_by_id']],
	[ShareSvg, ['list_shares', 'get_share_info', 'delete_share', 'share_with_user', 'share_with_group', 'share_with_circle', 'update_share_permissions']],
	[CalendarMonthSvg, ['list_calendars', 'search_calendar_events']],
	[TaskAltSvg, ['list_tasks', 'add_task', 'update_task', 'complete_task', 'delete_task']],
	[MailSvg, ['get_mail_account_list', 'get_mail_folder_list', 'list_mails', 'get_mail']],
	[ForumSvg, ['list_talk_conversations', 'list_messages_in_conversation', 'create_public_conversation', 'reply_to_message', 'add_reaction', 'remove_reaction', 'list_reactions', 'list_shared_items', 'list_shared_items_overview', 'share_file_to_conversation', 'list_threads', 'get_thread']],
	[BallotSvg, ['create_poll', 'close_poll', 'get_poll', 'vote_on_poll']],
	[ViewKanbanSvg, ['create_board', 'update_card', 'rename_stack', 'delete_stack', 'share_board', 'unshare_board', 'add_card', 'add_card_comment', 'add_card_label', 'archive_card', 'assign_card_to_user', 'create_stack', 'delete_card', 'delete_card_comment', 'list_board_cards', 'list_boards', 'list_card_comments', 'list_decks', 'move_card', 'remove_card_label', 'unarchive_card', 'unassign_user_from_card', 'update_card_comment']],
	[TableSvg, ['create_column', 'create_row', 'create_table', 'delete_column', 'delete_row', 'delete_table', 'list_columns', 'list_rows', 'list_tables', 'update_column', 'update_row', 'update_table']],
	[MenuBookSvg, ['create_collective', 'trash_collective', 'create_page', 'delete_page_permanently', 'get_page', 'get_page_content', 'list_collective_pages', 'list_collectives', 'list_page_trash', 'move_page', 'rename_page', 'restore_page', 'set_page_emoji', 'trash_page', 'update_page_content']],
	[GroupsSvg, ['add_member_to_circle', 'create_circle', 'delete_circle', 'get_circle_details', 'list_circle_members', 'list_circles', 'remove_member_from_circle', 'update_circle', 'list_user_groups']],
	[ListAltSvg, ['add_question_to_form', 'create_form', 'delete_form', 'get_form_details', 'get_form_responses', 'list_forms', 'update_form_settings']],
	[RestaurantSvg, ['create_recipe', 'delete_recipe', 'get_recipe_details', 'list_recipe_categories', 'list_recipes', 'search_recipes']],
	[BookmarkSvg, ['create_bookmark', 'create_bookmark_folder', 'delete_bookmark', 'list_bookmark_folders', 'list_bookmark_tags', 'list_bookmarks', 'search_bookmarks', 'update_bookmark']],
	[MemorySvg, ['delete_memory', 'delete_memory_folder', 'list_memory_tree', 'load_memory', 'search_memories', 'store_memory']],
	[LightbulbSvg, ['load_skill', 'store_skill']],
	[EventRepeatSvg, ['create_scheduled_task', 'delete_scheduled_task', 'list_scheduled_tasks', 'update_scheduled_task']],
	[AssignmentSvg, ['create_work_package', 'list_assignees', 'list_projects']],
	[ManageSearchSvg, ['ask_context_chat', 'search_context_chat', 'list_context_chat_providers']],
	[MapSvg, ['get_osm_link']],
	[LinkSvg, ['parse_nextcloud_url', 'create_public_sharing_link']],
]

/**
 * Icons and step labels of single tools, in a neutral form ("Delete a file", not "Deleted a file").
 * Tools without a label here show their name from the server (contextAgentToolSources).
 * The labels are functions so that they are translated when they are used.
 */
const TOOLS = {
	// files
	get_file_content: [DescriptionSvg, () => t('assistant', 'Read a file')],
	get_file_content_by_file_link: [DescriptionSvg, () => t('assistant', 'Read a linked file')],
	get_file_tree: [null, () => t('assistant', 'Look through your files')],
	get_folder_tree: [null, () => t('assistant', 'Look through your folders')],
	get_file_id_by_path: [null, () => t('assistant', 'Look up a file')],
	get_file_path_by_id: [null, () => t('assistant', 'Look up a file')],
	create_folder: [CreateNewFolderSvg, () => t('assistant', 'Create a folder')],
	copy_file: [ContentCopySvg, () => t('assistant', 'Copy a file')],
	move_file: [DriveFileMoveSvg, () => t('assistant', 'Move a file')],
	delete_file: [DeleteSvg, () => t('assistant', 'Delete a file')],
	upload_file: [UploadFileSvg, () => t('assistant', 'Save a file')],
	convert_file: [TransformSvg, () => t('assistant', 'Convert a file')],
	create_public_sharing_link: [null, () => t('assistant', 'Create a share link')],
	share_with_user: [null, () => t('assistant', 'Share with a user')],
	share_with_group: [null, () => t('assistant', 'Share with a group')],
	// calendar and tasks
	list_calendars: [null, () => t('assistant', 'Look at your calendars')],
	search_calendar_events: [null, () => t('assistant', 'Search calendar events')],
	find_free_time_slot_in_calendar: [EventAvailableSvg, () => t('assistant', 'Find a free time slot')],
	schedule_event: [EventSvg, () => t('assistant', 'Schedule an event')],
	list_tasks: [null, () => t('assistant', 'Look at your tasks')],
	add_task: [null, () => t('assistant', 'Add a task')],
	complete_task: [null, () => t('assistant', 'Complete a task')],
	// mail, contacts and users
	list_mails: [null, () => t('assistant', 'Read emails')],
	get_mail: [null, () => t('assistant', 'Read an email')],
	send_email: [SendSvg, () => t('assistant', 'Send an email')],
	find_person_in_contacts: [ContactsSvg, () => t('assistant', 'Look up a contact')],
	find_person_in_users: [PersonSearchSvg, () => t('assistant', 'Look up a user')],
	find_details_of_current_user: [AccountCircleSvg, () => t('assistant', 'Look up your profile')],
	// talk
	list_talk_conversations: [null, () => t('assistant', 'Look at your conversations')],
	list_messages_in_conversation: [null, () => t('assistant', 'Read chat messages')],
	send_message_to_conversation: [SendSvg, () => t('assistant', 'Send a chat message')],
	// deck
	list_boards: [null, () => t('assistant', 'Look at your Deck boards')],
	list_board_cards: [null, () => t('assistant', 'Look at Deck cards')],
	add_card: [null, () => t('assistant', 'Add a Deck card')],
	// collectives
	get_page_content: [null, () => t('assistant', 'Read a Collectives page')],
	// memories and skills
	load_memory: [null, () => t('assistant', 'Load a memory')],
	search_memories: [null, () => t('assistant', 'Search your memories')],
	store_memory: [null, () => t('assistant', 'Save a memory')],
	load_skill: [null, () => t('assistant', 'Load a skill')],
	store_skill: [null, () => t('assistant', 'Save a skill')],
	// context chat
	ask_context_chat: [null, () => t('assistant', 'Search your documents')],
	search_context_chat: [null, () => t('assistant', 'Search your documents')],
	// web and the world
	duckduckgo_results_json: [TravelExploreSvg, () => t('assistant', 'Search the web')],
	web_fetch: [LanguageSvg, () => t('assistant', 'Open a web page')],
	youtube_search: [SmartDisplaySvg, () => t('assistant', 'Search YouTube')],
	get_current_weather_for_coordinates: [PartlyCloudyDaySvg, () => t('assistant', 'Check the weather forecast')],
	get_coordinates_for_address: [LocationOnSvg, () => t('assistant', 'Look up an address')],
	get_osm_route: [DirectionsSvg, () => t('assistant', 'Plan a route')],
	get_public_transport_route_for_coordinates: [TrainSvg, () => t('assistant', 'Plan a public transport route')],
	get_current_datetime: [ScheduleSvg, () => t('assistant', 'Check the date and time')],
	// generation
	generate_image: [ImageSvg, () => t('assistant', 'Generate an image')],
	edit_image: [ImageSvg, () => t('assistant', 'Edit an image')],
	generate_document: [NoteAddSvg, () => t('assistant', 'Generate a document')],
	transcribe_file: [SpeechToTextSvg, () => t('assistant', 'Transcribe a file')],
}

/**
 * Labels of the unified search tools ("search_<provider ID>") of known search providers
 */
const SEARCH_PROVIDER_LABELS = {
	files: () => t('assistant', 'Search files'),
	calendar: () => t('assistant', 'Search calendar events'),
	tasks: () => t('assistant', 'Search tasks'),
	contacts: () => t('assistant', 'Search contacts'),
	mail: () => t('assistant', 'Search emails'),
	'talk-conversations': () => t('assistant', 'Search chat conversations'),
	'talk-message': () => t('assistant', 'Search chat messages'),
	deck: () => t('assistant', 'Search Deck'),
}

const ICONS = {}
for (const [icon, toolIds] of GROUP_ICONS) {
	for (const toolId of toolIds) {
		ICONS[toolId] = icon
	}
}

/**
 * @param {string} toolId The tool ID, for example "some_new_tool"
 * @return {string} The tool ID as words, for example "Some new tool"
 */
function toWords(toolId) {
	const words = toolId.replace(/[_\s]+/g, ' ').trim()
	return words.charAt(0).toUpperCase() + words.slice(1)
}

/**
 * Get the icon and the label of a tool the agent used
 *
 * @param {string} toolId The tool ID as reported by the agent
 * @param {object} sourceNames The human-readable tool names from the server (tool ID -> name)
 * @return {{ id: string, icon: string, label: string }}
 */
export function getToolStep(toolId, sourceNames) {
	// own properties only: tool IDs such as "constructor" must not match inherited ones
	const groupIcon = Object.hasOwn(ICONS, toolId) ? ICONS[toolId] : null
	if (Object.hasOwn(TOOLS, toolId)) {
		const [icon, label] = TOOLS[toolId]
		return { id: toolId, icon: icon ?? groupIcon ?? BuildSvg, label: label() }
	}
	if (toolId.startsWith('mcp_')) {
		// tools of the MCP servers of a user are named "mcp_user_<server>__<tool>", the ones of the admin "mcp_<tool>"
		const userTool = /^mcp_user_(.+?)__(.+)$/.exec(toolId)
		const label = userTool
			? t('assistant', '{tool} (MCP server {server})', { tool: userTool[2], server: userTool[1] }, undefined, { escape: false })
			: t('assistant', '{tool} (MCP server)', { tool: toolId.substring('mcp_'.length) }, undefined, { escape: false })
		return { id: toolId, icon: HubSvg, label }
	}
	if (sourceNames && Object.hasOwn(sourceNames, toolId) && sourceNames[toolId]) {
		return { id: toolId, icon: groupIcon ?? BuildSvg, label: sourceNames[toolId] }
	}
	if (toolId.startsWith('search_')) {
		// unified search provider tools
		const provider = toolId.substring('search_'.length)
		const label = Object.hasOwn(SEARCH_PROVIDER_LABELS, provider)
			? SEARCH_PROVIDER_LABELS[provider]()
			: t('assistant', 'Search {provider}', { provider }, undefined, { escape: false })
		return { id: toolId, icon: SearchSvg, label }
	}
	// a tool this version does not know yet: show its technical name in a readable way
	return { id: toolId, icon: BuildSvg, label: toWords(toolId) }
}
