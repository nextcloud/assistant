<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Service;

use OCP\IL10N;

/**
 * Shared data for agency actions: display names and icons for the sensitive
 * actions the Context Agent can request confirmation for, and the formatting
 * of the confirmation message posted to Talk.
 */
class AgencyActionService {

	/** @var array<string, array<string, array{title: string, icon: string}>> The action data, cached per language code */
	private array $actionDataCache = [];

	public function __construct(
		private IL10N $l10n,
	) {
	}

	/**
	 * The action data, translated with the given l10n:
	 * a background worker formats the Talk confirmations with the language
	 * of the human requester, not with its own one.
	 */
	private function getActionData(?IL10N $l10n = null): array {
		$l10n ??= $this->l10n;
		$languageCode = $l10n->getLanguageCode();
		if (!isset($this->actionDataCache[$languageCode])) {
			$this->actionDataCache[$languageCode] = $this->makeActionData($l10n);
		}
		return $this->actionDataCache[$languageCode];
	}

	/**
	 * The icon names must have an entry in the actionIcons map of
	 * src/components/ChattyLLM/AgencyAction.vue, otherwise the frontend
	 * falls back to the tools icon
	 */
	private function makeActionData(IL10N $l10n): array {
		return [
			// talk
			'send_message_to_conversation' => [
				'title' => $l10n->t('Send a message to a Talk conversation'),
				'icon' => 'Send',
			],
			'create_public_conversation' => [
				'title' => $l10n->t('Create a conversation'),
				'icon' => 'ChatPlus',
			],
			// mail
			'send_email' => [
				'title' => $l10n->t('Send an email'),
				'icon' => 'EmailPlus',
			],
			// calendar
			'schedule_event' => [
				'title' => $l10n->t('Schedule a calendar event'),
				'icon' => 'CalendarPlus',
			],
			'add_task' => [
				'title' => $l10n->t('Add a calendar task'),
				'icon' => 'CalendarCheck',
			],
			// deck
			'add_card' => [
				'title' => $l10n->t('Create a Deck card'),
				'icon' => 'CardPlus',
			],
			'upload_file' => [
				'title' => $l10n->t('Upload file'),
				'icon' => 'Upload',
			],
			'create_folder' => [
				'title' => $l10n->t('Create folder'),
				'icon' => 'FolderPlus',
			],
			'move_file' => [
				'title' => $l10n->t('Move file'),
				'icon' => 'FileMove',
			],
			'copy_file' => [
				'title' => $l10n->t('Copy file'),
				'icon' => 'FileCopy',
			],
			'delete_file' => [
				'title' => $l10n->t('Delete file'),
				'icon' => 'Delete',
			],
			'create_public_sharing_link' => [
				'title' => $l10n->t('Create a public link'),
				'icon' => 'ShareVariant',
			],
			'create_bookmark' => [
				'title' => $l10n->t('Create bookmark'),
				'icon' => 'BookmarkPlus',
			],
			'update_bookmark' => [
				'title' => $l10n->t('Update bookmark'),
				'icon' => 'BookmarkEdit',
			],
			'delete_bookmark' => [
				'title' => $l10n->t('Delete bookmark'),
				'icon' => 'BookmarkRemove',
			],
			'create_bookmark_folder' => [
				'title' => $l10n->t('Create bookmark folder'),
				'icon' => 'FolderPlus',
			],
			'create_circle' => [
				'title' => $l10n->t('Create team'),
				'icon' => 'AccountGroupPlus',
			],
			'add_member_to_circle' => [
				'title' => $l10n->t('Add member to team'),
				'icon' => 'AccountPlus',
			],
			'remove_member_from_circle' => [
				'title' => $l10n->t('Remove member from team'),
				'icon' => 'AccountRemove',
			],
			'update_circle' => [
				'title' => $l10n->t('Update team'),
				'icon' => 'AccountGroupEdit',
			],
			'delete_circle' => [
				'title' => $l10n->t('Delete team'),
				'icon' => 'AccountGroupRemove',
			],
			'share_with_circle' => [
				'title' => $l10n->t('Share with team'),
				'icon' => 'ShareVariant',
			],
			'create_form' => [
				'title' => $l10n->t('Create form'),
				'icon' => 'FormTextbox',
			],
			'add_question_to_form' => [
				'title' => $l10n->t('Add question to form'),
				'icon' => 'CommentPlus',
			],
			'delete_form' => [
				'title' => $l10n->t('Delete form'),
				'icon' => 'Delete',
			],
			'update_form_settings' => [
				'title' => $l10n->t('Update form settings'),
				'icon' => 'Cog',
			],
			'share_with_user' => [
				'title' => $l10n->t('Share with user'),
				'icon' => 'AccountShare',
			],
			'share_with_group' => [
				'title' => $l10n->t('Share with group'),
				'icon' => 'AccountGroup',
			],
			'update_share_permissions' => [
				'title' => $l10n->t('Update share permissions'),
				'icon' => 'LockOpen',
			],
			'delete_share' => [
				'title' => $l10n->t('Delete share'),
				'icon' => 'Delete',
			],
			// scheduled tasks
			'create_scheduled_task' => [
				'title' => $l10n->t('Create a scheduled task'),
				'icon' => 'CalendarPlus',
			],
			'update_scheduled_task' => [
				'title' => $l10n->t('Change a scheduled task'),
				'icon' => 'CalendarCheck',
			],
			'delete_scheduled_task' => [
				'title' => $l10n->t('Delete a scheduled task'),
				'icon' => 'Delete',
			],
			// calendar tasks
			'complete_task' => [
				'title' => $l10n->t('Mark a calendar task as done'),
				'icon' => 'CalendarCheck',
			],
			'update_task' => [
				'title' => $l10n->t('Change a calendar task'),
				'icon' => 'CalendarCheck',
			],
			'delete_task' => [
				'title' => $l10n->t('Delete a calendar task'),
				'icon' => 'Delete',
			],
			// deck
			'create_board' => [
				'title' => $l10n->t('Create a Deck board'),
				'icon' => 'CardPlus',
			],
			'share_board' => [
				'title' => $l10n->t('Share a Deck board'),
				'icon' => 'ShareVariant',
			],
			'unshare_board' => [
				'title' => $l10n->t('Stop sharing a Deck board'),
				'icon' => 'AccountRemove',
			],
			'create_stack' => [
				// TRANSLATORS A stack is a list of cards on a Deck board, e.g. "To do"
				'title' => $l10n->t('Create a stack'),
				'icon' => 'CardPlus',
			],
			'rename_stack' => [
				// TRANSLATORS A stack is a list of cards on a Deck board, e.g. "To do"
				'title' => $l10n->t('Rename a stack'),
				'icon' => 'FormTextbox',
			],
			'delete_stack' => [
				// TRANSLATORS A stack is a list of cards on a Deck board, e.g. "To do"
				'title' => $l10n->t('Delete a stack and its cards'),
				'icon' => 'Delete',
			],
			'update_card' => [
				'title' => $l10n->t('Change a Deck card'),
				'icon' => 'CardPlus',
			],
			'move_card' => [
				'title' => $l10n->t('Move a Deck card'),
				'icon' => 'FileMove',
			],
			'archive_card' => [
				'title' => $l10n->t('Archive a Deck card'),
				'icon' => 'FileMove',
			],
			'unarchive_card' => [
				'title' => $l10n->t('Bring back an archived Deck card'),
				'icon' => 'FileMove',
			],
			'delete_card' => [
				'title' => $l10n->t('Delete a Deck card'),
				'icon' => 'Delete',
			],
			'assign_card_to_user' => [
				'title' => $l10n->t('Assign a Deck card'),
				'icon' => 'AccountPlus',
			],
			'unassign_user_from_card' => [
				'title' => $l10n->t('Remove a person from a Deck card'),
				'icon' => 'AccountRemove',
			],
			'add_card_label' => [
				// TRANSLATORS A label is a colored tag on a card
				'title' => $l10n->t('Add a label to a Deck card'),
				'icon' => 'CardPlus',
			],
			'remove_card_label' => [
				// TRANSLATORS A label is a colored tag on a card
				'title' => $l10n->t('Remove a label from a Deck card'),
				'icon' => 'Delete',
			],
			'add_card_comment' => [
				'title' => $l10n->t('Comment on a Deck card'),
				'icon' => 'CommentPlus',
			],
			'update_card_comment' => [
				'title' => $l10n->t('Change a comment on a Deck card'),
				'icon' => 'CommentPlus',
			],
			'delete_card_comment' => [
				'title' => $l10n->t('Delete a comment on a Deck card'),
				'icon' => 'Delete',
			],
			// collectives
			'create_collective' => [
				// TRANSLATORS A collective is a shared knowledge base of the Collectives app
				'title' => $l10n->t('Create a collective'),
				'icon' => 'AccountGroupPlus',
			],
			'trash_collective' => [
				// TRANSLATORS A collective is a shared knowledge base of the Collectives app
				'title' => $l10n->t('Move a collective to the trash'),
				'icon' => 'Delete',
			],
			'create_page' => [
				// TRANSLATORS A page of the Collectives app
				'title' => $l10n->t('Create a page'),
				'icon' => 'FolderPlus',
			],
			'update_page_content' => [
				// TRANSLATORS A page of the Collectives app
				'title' => $l10n->t('Replace the content of a page'),
				'icon' => 'FormTextbox',
			],
			'rename_page' => [
				// TRANSLATORS A page of the Collectives app
				'title' => $l10n->t('Rename a page'),
				'icon' => 'FormTextbox',
			],
			'move_page' => [
				// TRANSLATORS A page of the Collectives app
				'title' => $l10n->t('Move a page'),
				'icon' => 'FileMove',
			],
			'set_page_emoji' => [
				// TRANSLATORS A page of the Collectives app
				'title' => $l10n->t('Change the emoji of a page'),
				'icon' => 'FormTextbox',
			],
			'trash_page' => [
				// TRANSLATORS A page of the Collectives app
				'title' => $l10n->t('Move a page to the trash'),
				'icon' => 'Delete',
			],
			'restore_page' => [
				// TRANSLATORS A page of the Collectives app
				'title' => $l10n->t('Restore a page from the trash'),
				'icon' => 'FileMove',
			],
			'delete_page_permanently' => [
				// TRANSLATORS A page of the Collectives app
				'title' => $l10n->t('Delete a page permanently'),
				'icon' => 'Delete',
			],
			// tables
			'create_table' => [
				// TRANSLATORS A table of the Tables app (rows and columns of data)
				'title' => $l10n->t('Create a table'),
				'icon' => 'FormTextbox',
			],
			'update_table' => [
				// TRANSLATORS A table of the Tables app (rows and columns of data)
				'title' => $l10n->t('Change a table'),
				'icon' => 'Cog',
			],
			'delete_table' => [
				'title' => $l10n->t('Delete a table and its rows'),
				'icon' => 'Delete',
			],
			'create_column' => [
				'title' => $l10n->t('Add a column to a table'),
				'icon' => 'FormTextbox',
			],
			'update_column' => [
				// TRANSLATORS A column of a table in the Tables app
				'title' => $l10n->t('Change a column'),
				'icon' => 'Cog',
			],
			'delete_column' => [
				'title' => $l10n->t('Delete a column and its content'),
				'icon' => 'Delete',
			],
			'create_row' => [
				'title' => $l10n->t('Add a row to a table'),
				'icon' => 'FormTextbox',
			],
			'update_row' => [
				// TRANSLATORS A row of a table in the Tables app
				'title' => $l10n->t('Change a row'),
				'icon' => 'FormTextbox',
			],
			'delete_row' => [
				// TRANSLATORS A row of a table in the Tables app
				'title' => $l10n->t('Delete a row'),
				'icon' => 'Delete',
			],
			// talk
			'reply_to_message' => [
				'title' => $l10n->t('Reply to a message in Talk'),
				'icon' => 'Send',
			],
			'add_reaction' => [
				'title' => $l10n->t('React to a message in Talk'),
				'icon' => 'CommentPlus',
			],
			'remove_reaction' => [
				'title' => $l10n->t('Remove a reaction in Talk'),
				'icon' => 'Delete',
			],
			'create_poll' => [
				'title' => $l10n->t('Create a poll in Talk'),
				'icon' => 'ChatPlus',
			],
			'vote_on_poll' => [
				'title' => $l10n->t('Vote in a poll in Talk'),
				'icon' => 'Send',
			],
			'close_poll' => [
				'title' => $l10n->t('Close a poll in Talk'),
				'icon' => 'Cog',
			],
			'share_file_to_conversation' => [
				'title' => $l10n->t('Share a file in a Talk conversation'),
				'icon' => 'ShareVariant',
			],
			// memories and skills
			'store_memory' => [
				// TRANSLATORS A memory is something the Assistant remembers about the user
				'title' => $l10n->t('Save a memory'),
				'icon' => 'Upload',
			],
			'delete_memory' => [
				'title' => $l10n->t('Delete a memory'),
				'icon' => 'Delete',
			],
			'delete_memory_folder' => [
				'title' => $l10n->t('Delete a folder of memories'),
				'icon' => 'Delete',
			],
			'store_skill' => [
				// TRANSLATORS A skill is a set of instructions the Assistant can follow
				'title' => $l10n->t('Save a skill'),
				'icon' => 'Upload',
			],
			// files, cookbook, openproject and zammad
			'convert_file' => [
				'title' => $l10n->t('Convert a file'),
				'icon' => 'FileCopy',
			],
			'create_recipe' => [
				'title' => $l10n->t('Create a recipe'),
				'icon' => 'FormTextbox',
			],
			'delete_recipe' => [
				'title' => $l10n->t('Delete a recipe'),
				'icon' => 'Delete',
			],
			'create_work_package' => [
				// TRANSLATORS A work package is a task in OpenProject
				'title' => $l10n->t('Create a work package in OpenProject'),
				'icon' => 'CardPlus',
			],
			'add_zammad_internal_note' => [
				'title' => $l10n->t('Add an internal note to a Zammad ticket'),
				'icon' => 'CommentPlus',
			],
			// slide decks
			'apply_brand_guidelines' => [
				'title' => $l10n->t('Apply brand guidelines to slide decks'),
				'icon' => 'FormTextbox',
			],
		];
	}

	public function getActionTitle(string $toolName, ?IL10N $l10n = null): ?string {
		return $this->getActionData($l10n)[$toolName]['title'] ?? null;
	}

	/**
	 * The title of an action for the user: a tool without a title of its own, such as a new one
	 * or one of an MCP server, gets a readable form of its technical name.
	 */
	public function getActionDisplayName(string $toolName, ?IL10N $l10n = null): string {
		return $this->getActionTitle($toolName, $l10n) ?? $this->prettifyToolName($toolName, $l10n ?? $this->l10n);
	}

	public function getActionIcon(string $toolName): ?string {
		return $this->getActionData()[$toolName]['icon'] ?? null;
	}

	/**
	 * Convert the pending actions JSON of a generation task output into a
	 * natural language confirmation message for Talk.
	 *
	 * Returns null when the actions JSON is empty or cannot be decoded;
	 * callers fall back to posting the raw string in that case.
	 */
	public function formatConfirmationMessage(string $pendingActions, ?IL10N $l10n = null): ?string {
		$l10n ??= $this->l10n;
		$actions = json_decode($pendingActions, true);
		if (!is_array($actions) || $actions === []) {
			return null;
		}

		$formattedActions = [];
		foreach ($actions as $action) {
			$formatted = $this->formatAction($action, $l10n);
			if ($formatted !== null) {
				$formattedActions[] = $formatted;
			}
		}
		if ($formattedActions === []) {
			return null;
		}

		$blocks = [];
		foreach ($formattedActions as $index => $action) {
			$lines = [];
			if ($action['title'] !== null) {
				$prefix = count($formattedActions) > 1 ? ($index + 1) . '. ' : '';
				$lines[] = $prefix . '**' . $action['title'] . '**';
			}
			$blocks[] = implode("\n", array_merge($lines, $action['paramLines']));
		}

		if (count($formattedActions) === 1) {
			return $l10n->t('I want to perform a sensitive action:') . "\n\n" . $blocks[0];
		}

		return $l10n->t('I want to perform the following sensitive actions:')
			. "\n\n" . implode("\n\n", $blocks);
	}

	/**
	 * @return array{title: ?string, paramLines: string[]}|null null when the action has neither a name nor arguments
	 */
	private function formatAction(mixed $action, IL10N $l10n): ?array {
		if (!is_array($action)) {
			return null;
		}
		$title = $this->getActionDisplayTitle($action, $l10n);
		$paramLines = [];
		foreach ($action['args'] ?? [] as $argName => $argValue) {
			$paramLines[] = '* ' . str_replace('_', ' ', (string)$argName) . ': ' . $this->formatParamValue($argValue);
		}
		if ($title === null && $paramLines === []) {
			return null;
		}
		return ['title' => $title, 'paramLines' => $paramLines];
	}

	private function getActionDisplayTitle(array $action, IL10N $l10n): ?string {
		$toolName = $action['name'] ?? '';
		if (!is_string($toolName) || $toolName === '') {
			return null;
		}
		return $this->getActionDisplayName($toolName, $l10n);
	}

	private function prettifyToolName(string $toolName, IL10N $l10n): string {
		if (str_starts_with($toolName, 'mcp_')) {
			// the tools of the users' own servers are named mcp_user_<server>__<tool>.
			// Always say that the tool is from an MCP server: it chooses the name, which could
			// otherwise pass for one of the actions above
			$name = preg_replace('/^mcp_(user_(?=.+__))?/', '', $toolName);
			return $l10n->t('MCP server: %1$s', [$this->toWords($name)]);
		}
		return $this->toWords($toolName);
	}

	private function toWords(string $toolName): string {
		$words = trim(preg_replace('/[_\s]+/', ' ', $toolName));
		return $words === '' ? $toolName : ucfirst($words);
	}

	private function formatParamValue(mixed $value): string {
		if (is_array($value)) {
			if (array_is_list($value) && array_reduce($value, fn ($ok, $v) => $ok && (is_string($v) || is_numeric($v)), true)) {
				// a plain list of values is rendered as a comma-separated list
				return implode(', ', array_map(fn ($v) => $this->formatParamValue($v), $value));
			}
			return json_encode($value) ?: '';
		}
		if (is_bool($value)) {
			return $value ? 'true' : 'false';
		}
		if ($value === null) {
			return '';
		}
		// newlines would break the single markdown list item structure
		return trim(str_replace(["\r", "\n"], ' ', (string)$value));
	}
}
